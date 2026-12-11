<?php

declare(strict_types=1);

namespace Drupal\ilas_seo\ContentHygiene;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\media\MediaInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\trash\TrashManagerInterface;

/**
 * Finds and deletes paragraphs that were removed from their page.
 *
 * The Paragraphs "Remove" button only drops the reference from the page. The
 * paragraph itself is never deleted and keeps naming the page as its parent,
 * so it stays in every index that takes paragraphs and can still be loaded by
 * id or UUID. Nothing in Drupal or entity_reference_revisions cleans it up
 * while an old revision of the page still references it, which on this site is
 * always. See docs/codex_audits/detached_paragraphs_audit.md.
 *
 * A paragraph is "detached" when, walking up from it, some parent no longer
 * references its child in the parent's current revision (in any language) or
 * in a pending draft. Paragraphs of a page that is in the trash are reported
 * separately and never deleted here: restoring the page must bring them back.
 *
 * Deletion goes through the entity API on purpose. The delete hooks are what
 * remove the Search API tracker row, the database index rows and the vectors;
 * deleting rows with SQL would leave all three behind.
 */
class DetachedParagraphs {

  /**
   * Still referenced by its page, through every level of nesting.
   */
  public const ATTACHED = 'attached';

  /**
   * No longer referenced by the page it names, or it names no page.
   */
  public const DETACHED = 'detached';

  /**
   * Belongs to a page that is in the trash.
   */
  public const HOST_IN_TRASH = 'host_in_trash';

  /**
   * State key: paragraph id => time the sweep first saw it detached.
   */
  public const STATE_FIRST_SEEN = 'ilas_seo.detached_paragraphs.first_seen';

  /**
   * State key: time of the last scheduled sweep.
   */
  public const STATE_LAST_SWEEP = 'ilas_seo.detached_paragraphs.last_sweep';

  /**
   * Seconds between scheduled sweeps.
   */
  private const SWEEP_INTERVAL = 604800;

  /**
   * Upper bound on paragraph nesting, as a guard against reference loops.
   */
  private const MAX_DEPTH = 8;

  /**
   * Paragraphs loaded per storage call while scanning.
   */
  private const SCAN_CHUNK = 100;

  /**
   * Field types whose values are included in the text export.
   */
  private const TEXT_FIELD_TYPES = [
    'string',
    'string_long',
    'text',
    'text_long',
    'text_with_summary',
    'list_string',
    'boolean',
    'datetime',
    'link',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly ?TrashManagerInterface $trashManager = NULL,
  ) {}

  /**
   * Returns ATTACHED, DETACHED or HOST_IN_TRASH for a paragraph.
   */
  public function status(ParagraphInterface $paragraph): string {
    return $this->trace($paragraph)['status'];
  }

  /**
   * Lists every paragraph that is not attached to a live page.
   *
   * Read-only: nothing is saved, deleted or recorded.
   *
   * @param int[]|null $ids
   *   Limit the scan to these paragraph ids, or NULL for every paragraph.
   *
   * @return array<int, array<string, mixed>>
   *   One row per detached or trashed-page paragraph, keyed by paragraph id.
   *   Keys: id, type, status, reason, host, label, created, first_seen,
   *   media, text.
   */
  public function report(?array $ids = NULL): array {
    $storage = $this->entityTypeManager->getStorage('paragraph');
    $first_seen = $this->firstSeen();
    $rows = [];

    foreach ($this->scan($ids) as $paragraph) {
      $trace = $this->trace($paragraph);
      if ($trace['status'] === self::ATTACHED) {
        continue;
      }
      $id = (int) $paragraph->id();
      $rows[$id] = [
        'id' => $id,
        'type' => $paragraph->bundle(),
        'status' => $trace['status'],
        'reason' => $trace['reason'],
        'host' => $this->describeHost($paragraph),
        'label' => $this->label($paragraph),
        'created' => date('Y-m-d', (int) $paragraph->get('created')->value),
        'first_seen' => isset($first_seen[$id]) ? date('Y-m-d', $first_seen[$id]) : '',
        'media' => [],
        'text' => $this->text($paragraph),
      ];
    }

    foreach ($storage->loadMultiple(array_keys($rows)) as $paragraph) {
      if ($paragraph instanceof ParagraphInterface) {
        $rows[(int) $paragraph->id()]['media'] = $this->mediaLeftBehind($paragraph);
      }
    }

    ksort($rows);

    return $rows;
  }

  /**
   * Deletes the given paragraphs, each only if it is still detached.
   *
   * @param int[] $ids
   *   Paragraph ids.
   *
   * @return array<int, array{id: int, type: string, result: string, detail: string}>
   *   One row per id. Result is "deleted", "skipped" or "failed".
   */
  public function delete(array $ids): array {
    $storage = $this->entityTypeManager->getStorage('paragraph');
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $paragraphs = $storage->loadMultiple($ids);
    $results = [];

    foreach ($ids as $id) {
      if (!isset($paragraphs[$id])) {
        $results[$id] = ['id' => $id, 'type' => '', 'result' => 'skipped', 'detail' => 'No paragraph with this id.'];
      }
    }

    // Items inside a section go first, so that nothing depends on the queue
    // entity_reference_revisions fills when a containing paragraph is deleted.
    uasort($paragraphs, static function (ParagraphInterface $a, ParagraphInterface $b): int {
      $a_nested = $a->get('parent_type')->value === 'paragraph' ? 0 : 1;
      $b_nested = $b->get('parent_type')->value === 'paragraph' ? 0 : 1;
      return [$a_nested, (int) $a->id()] <=> [$b_nested, (int) $b->id()];
    });

    $logger = $this->loggerFactory->get('ilas_seo');
    foreach ($paragraphs as $paragraph) {
      $id = (int) $paragraph->id();
      $type = $paragraph->bundle();
      // Checked again here, immediately before the delete: the list the caller
      // worked from may be minutes or weeks old.
      $trace = $this->trace($paragraph);

      if ($trace['status'] !== self::DETACHED) {
        $detail = $trace['status'] === self::HOST_IN_TRASH
          ? 'Its page is in the trash; purge or restore the page instead.'
          : 'It is on a page now.';
        $results[$id] = ['id' => $id, 'type' => $type, 'result' => 'skipped', 'detail' => $detail];
        continue;
      }

      $context = [
        '@id' => $id,
        '@type' => $type,
        '@host' => $this->describeHost($paragraph),
        '@label' => $this->label($paragraph),
      ];
      try {
        $paragraph->delete();
        $results[$id] = ['id' => $id, 'type' => $type, 'result' => 'deleted', 'detail' => $trace['reason']];
        $logger->notice('Deleted detached paragraph @id (@type, "@label") formerly on @host.', $context);
      }
      catch (\Throwable $exception) {
        $results[$id] = ['id' => $id, 'type' => $type, 'result' => 'failed', 'detail' => $exception->getMessage()];
        $logger->error('Deleting detached paragraph @id (@type) failed: @message', $context + ['@message' => $exception->getMessage()]);
      }
    }

    ksort($results);

    return $results;
  }

  /**
   * Deletes paragraphs that have stayed detached for a grace period.
   *
   * A paragraph has no "changed" time, so the sweep records when it first saw
   * each one detached. Only paragraphs first seen at least $grace_days ago are
   * deleted, which keeps "revert to the previous version" working for recent
   * edits. Paragraphs that are attached again, or gone, are forgotten.
   *
   * @param int $grace_days
   *   Days a paragraph must have been seen detached before it is deleted.
   * @param int $limit
   *   Most paragraphs to delete in this call.
   *
   * @return array{detached: int, newly_seen: int, due: int, results: array<int, array{id: int, type: string, result: string, detail: string}>}
   *   What the sweep found and did.
   */
  public function sweep(int $grace_days, int $limit): array {
    $now = $this->time->getRequestTime();
    $known = $this->firstSeen();
    $first_seen = [];
    $newly_seen = 0;

    foreach ($this->scan() as $paragraph) {
      if ($this->status($paragraph) !== self::DETACHED) {
        continue;
      }
      $id = (int) $paragraph->id();
      if (!isset($known[$id])) {
        $newly_seen++;
      }
      $first_seen[$id] = $known[$id] ?? $now;
    }

    $cutoff = $now - max(0, $grace_days) * 86400;
    $due = array_keys(array_filter($first_seen, static fn (int $seen): bool => $seen <= $cutoff));
    sort($due);

    $results = $limit > 0 ? $this->delete(array_slice($due, 0, $limit)) : [];
    foreach ($results as $id => $result) {
      if ($result['result'] === 'deleted') {
        unset($first_seen[$id]);
      }
    }

    $this->state->set(self::STATE_FIRST_SEEN, $first_seen);

    return [
      'detached' => count($first_seen) + count(array_filter($results, static fn (array $r): bool => $r['result'] === 'deleted')),
      'newly_seen' => $newly_seen,
      'due' => count($due),
      'results' => $results,
    ];
  }

  /**
   * Runs the scheduled sweep when it is switched on and a week has passed.
   *
   * Called from hook_cron(). Off by default: it is meant to be switched on
   * after the first, reviewed cleanup.
   */
  public function cron(): void {
    $settings = $this->configFactory->get('ilas_seo.settings')->get('detached_paragraphs') ?? [];
    if (empty($settings['sweep_enabled'])) {
      return;
    }

    $now = $this->time->getRequestTime();
    if ($now - (int) $this->state->get(self::STATE_LAST_SWEEP, 0) < self::SWEEP_INTERVAL) {
      return;
    }
    $this->state->set(self::STATE_LAST_SWEEP, $now);

    $summary = $this->sweep((int) ($settings['grace_days'] ?? 30), (int) ($settings['max_per_run'] ?? 10));
    $deleted = count(array_filter($summary['results'], static fn (array $r): bool => $r['result'] === 'deleted'));
    $failed = count(array_filter($summary['results'], static fn (array $r): bool => $r['result'] === 'failed'));

    $this->loggerFactory->get('ilas_seo')->notice('Detached paragraph sweep: @detached detached (@new new), @due past the grace period, @deleted deleted, @failed failed.', [
      '@detached' => $summary['detached'],
      '@new' => $summary['newly_seen'],
      '@due' => $summary['due'],
      '@deleted' => $deleted,
      '@failed' => $failed,
    ]);
  }

  /**
   * Returns when the sweep first saw each paragraph detached.
   *
   * @return array<int, int>
   *   Unix timestamps keyed by paragraph id.
   */
  public function firstSeen(): array {
    $stored = $this->state->get(self::STATE_FIRST_SEEN, []);
    $first_seen = [];
    foreach (is_array($stored) ? $stored : [] as $id => $seen) {
      $first_seen[(int) $id] = (int) $seen;
    }

    return $first_seen;
  }

  /**
   * Walks up from a paragraph and reports where the chain breaks, if it does.
   *
   * At every level both the current revision of the paragraph and, when there
   * is one, its pending draft revision are followed. A paragraph is detached
   * only if neither leads to a page: content that exists only in a draft
   * records its parent on the draft revision, not on the current one.
   *
   * @return array{status: string, reason: string}
   *   The status and a short reason for a reader. The reason is the one found
   *   for the current revision.
   */
  private function trace(ParagraphInterface $paragraph, int $depth = 0): array {
    // Deeper than any real layout, so probably a reference loop. Never delete
    // on a guess.
    if ($depth >= self::MAX_DEPTH) {
      return ['status' => self::ATTACHED, 'reason' => ''];
    }

    $detached = NULL;
    foreach ($this->currentAndLatestRevisions($paragraph) as $revision) {
      if (!$revision instanceof ParagraphInterface) {
        continue;
      }
      $result = $this->traceRevision($revision, $depth);
      if ($result['status'] !== self::DETACHED) {
        return $result;
      }
      $detached ??= $result;
    }

    return $detached ?? ['status' => self::ATTACHED, 'reason' => ''];
  }

  /**
   * Follows the parent recorded on one revision of a paragraph.
   *
   * @return array{status: string, reason: string}
   *   The status and reason.
   */
  private function traceRevision(ParagraphInterface $child, int $depth): array {
    $parent_type = (string) ($child->get('parent_type')->value ?? '');
    $parent_id = (string) ($child->get('parent_id')->value ?? '');
    $field_name = (string) ($child->get('parent_field_name')->value ?? '');

    if ($parent_type === '' || $parent_id === '' || $field_name === '') {
      return ['status' => self::DETACHED, 'reason' => 'No parent recorded'];
    }
    if (!$this->entityTypeManager->hasDefinition($parent_type)) {
      return ['status' => self::DETACHED, 'reason' => 'Parent type no longer exists'];
    }

    $parent = $this->entityTypeManager->getStorage($parent_type)->load($parent_id);
    if (!$parent instanceof ContentEntityInterface) {
      if ($this->isInTrash($parent_type, $parent_id)) {
        return ['status' => self::HOST_IN_TRASH, 'reason' => 'Its page is in the trash'];
      }
      return ['status' => self::DETACHED, 'reason' => 'Parent was deleted'];
    }

    if (!$this->references($parent, $field_name, $child)) {
      return [
        'status' => self::DETACHED,
        'reason' => 'Removed from its ' . ($parent instanceof ParagraphInterface ? 'section' : 'page'),
      ];
    }

    if (!$parent instanceof ParagraphInterface) {
      return ['status' => self::ATTACHED, 'reason' => ''];
    }

    $above = $this->trace($parent, $depth + 1);
    if ($above['status'] === self::DETACHED) {
      $above['reason'] = $above['reason'] === 'Removed from its page'
        ? 'Inside a section that was removed from its page'
        : 'Inside a detached section (' . lcfirst($above['reason']) . ')';
    }

    return $above;
  }

  /**
   * Whether the parent still references the child paragraph.
   *
   * Looks at every language of the parent's current revision, and at its
   * latest revision when that is a pending draft, so content that only a draft
   * uses is never treated as removed.
   */
  private function references(ContentEntityInterface $parent, string $field_name, ParagraphInterface $child): bool {
    if (!$parent->hasField($field_name)) {
      return FALSE;
    }

    $child_id = (int) $child->id();
    foreach ($this->currentAndLatestRevisions($parent) as $revision) {
      foreach (array_keys($revision->getTranslationLanguages()) as $langcode) {
        foreach ($revision->getTranslation($langcode)->get($field_name) as $item) {
          if ((int) ($item->target_id ?? 0) === $child_id) {
            return TRUE;
          }
        }
      }
    }

    return FALSE;
  }

  /**
   * Returns the entity, plus its latest revision when that is a newer draft.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface[]
   *   One or two revisions of the entity.
   */
  private function currentAndLatestRevisions(ContentEntityInterface $entity): array {
    $revisions = [$entity];
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());

    if (!$entity instanceof RevisionableInterface || !$storage instanceof RevisionableStorageInterface || !$entity->getEntityType()->isRevisionable()) {
      return $revisions;
    }

    // Looked up every time rather than remembered: a remembered id would miss
    // a draft saved between two calls in the same process.
    $latest_id = $storage->getLatestRevisionId($entity->id());
    if ($latest_id !== NULL && (int) $latest_id !== (int) $entity->getRevisionId()) {
      $latest = $storage->loadRevision($latest_id);
      if ($latest instanceof ContentEntityInterface) {
        $revisions[] = $latest;
      }
    }

    return $revisions;
  }

  /**
   * Whether an entity that does not load normally is sitting in the trash.
   */
  private function isInTrash(string $entity_type_id, string $id): bool {
    if ($this->trashManager === NULL || !$this->trashManager->isEntityTypeEnabled($entity_type_id)) {
      return FALSE;
    }

    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $trashed = $this->trashManager->executeInTrashContext('ignore', static fn () => $storage->load($id));

    return $trashed !== NULL;
  }

  /**
   * Yields paragraphs in id order without holding them all in memory.
   *
   * @param int[]|null $ids
   *   Limit to these ids, or NULL for every paragraph.
   *
   * @return \Generator<int, \Drupal\paragraphs\ParagraphInterface>
   *   The paragraphs.
   */
  private function scan(?array $ids = NULL): \Generator {
    $storage = $this->entityTypeManager->getStorage('paragraph');

    if ($ids === NULL) {
      $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id')->execute();
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sort($ids);

    foreach (array_chunk($ids, self::SCAN_CHUNK) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $paragraph) {
        if ($paragraph instanceof ParagraphInterface) {
          yield $paragraph;
        }
      }
    }
  }

  /**
   * Names the page a paragraph says it belongs to, following stored parents.
   *
   * This follows the recorded parent pointers without checking them, because
   * its purpose is to tell a reader where a detached paragraph used to be.
   */
  private function describeHost(ParagraphInterface $paragraph): string {
    $child = $paragraph;

    for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
      $parent_type = (string) ($child->get('parent_type')->value ?? '');
      $parent_id = (string) ($child->get('parent_id')->value ?? '');
      if ($parent_type === '' || $parent_id === '') {
        return $depth === 0 ? 'none recorded' : 'unknown';
      }
      if (!$this->entityTypeManager->hasDefinition($parent_type)) {
        return sprintf('%s %s (type no longer exists)', $parent_type, $parent_id);
      }

      $parent = $this->entityTypeManager->getStorage($parent_type)->load($parent_id);
      if ($parent instanceof ParagraphInterface) {
        $child = $parent;
        continue;
      }
      if ($parent instanceof ContentEntityInterface) {
        return sprintf('%s (%s %s)', (string) $parent->label(), $parent_type, $parent_id);
      }

      return sprintf('%s %s (%s)', $parent_type, $parent_id, $this->isInTrash($parent_type, $parent_id) ? 'in the trash' : 'deleted');
    }

    return 'unknown';
  }

  /**
   * Returns a short label for a paragraph.
   */
  private function label(ParagraphInterface $paragraph): string {
    $fallback = '';

    foreach ($paragraph->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField() || !in_array($definition->getType(), ['string', 'string_long'], TRUE)) {
        continue;
      }
      $value = trim((string) ($paragraph->get($field_name)->value ?? ''));
      if ($value === '') {
        continue;
      }
      if (preg_match('/(title|question|name|heading)/', $field_name) === 1) {
        return Unicode::truncate($value, 80, TRUE, TRUE);
      }
      if ($fallback === '') {
        $fallback = $value;
      }
    }

    return Unicode::truncate($fallback, 80, TRUE, TRUE);
  }

  /**
   * Returns the paragraph's own field values as plain text, one per line.
   *
   * This is what gets exported for staff before a cleanup.
   */
  private function text(ParagraphInterface $paragraph): string {
    $lines = [];

    foreach ($paragraph->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField() || !in_array($definition->getType(), self::TEXT_FIELD_TYPES, TRUE)) {
        continue;
      }
      $values = [];
      foreach ($paragraph->get($field_name) as $item) {
        $raw = match ($definition->getType()) {
          'link' => trim(($item->title ?? '') . ' ' . ($item->uri ?? '')),
          'boolean' => empty($item->value) ? 'no' : 'yes',
          default => (string) ($item->value ?? ''),
        };
        $plain = trim((string) preg_replace('/\s+/u', ' ', Html::decodeEntities(strip_tags(str_replace(['</p>', '</li>', '<br>', '<br />'], ' ', $raw)))));
        if ($plain !== '') {
          $values[] = $plain;
        }
      }
      if ($values !== []) {
        $lines[] = (string) $definition->getLabel() . ': ' . implode(' | ', $values);
      }
    }

    return implode("\n", $lines);
  }

  /**
   * Lists documents a detached paragraph references and who else uses them.
   *
   * Deleting a paragraph does not delete the media it points at, and media is
   * indexed in site search in its own right. A document that nothing else
   * references is therefore left behind, still findable and downloadable.
   * This only reports; staff decide what happens to a document.
   *
   * @return string[]
   *   One line per referenced media item.
   */
  private function mediaLeftBehind(ParagraphInterface $paragraph): array {
    if (!$this->entityTypeManager->hasDefinition('media')) {
      return [];
    }

    $lines = [];
    $media_storage = $this->entityTypeManager->getStorage('media');

    foreach ($paragraph->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'entity_reference' || $definition->getSetting('target_type') !== 'media') {
        continue;
      }
      foreach ($paragraph->get($field_name) as $item) {
        $media_id = (int) ($item->target_id ?? 0);
        if ($media_id === 0) {
          continue;
        }
        $media = $media_storage->load($media_id);
        // A reference to a document that was already deleted leaves nothing
        // behind to decide on.
        if ($media === NULL) {
          continue;
        }
        $uses = $this->otherUses($media_id);
        $lines[] = sprintf(
          '%d %s (%s; %s)',
          $media_id,
          (string) $media->label(),
          $uses === [] ? 'nothing else uses it' : 'also used by ' . implode(', ', $uses),
          $this->searchState($media),
        );
      }
    }

    return $lines;
  }

  /**
   * Says whether a document can still be found in site search.
   *
   * Site search takes every published media item unless its "Keep out of
   * site search" box is ticked.
   */
  private function searchState(EntityInterface $media): string {
    if ($media instanceof EntityPublishedInterface && !$media->isPublished()) {
      return 'unpublished';
    }
    if ($media instanceof MediaInterface && SearchOptOut::isOptedOut($media)) {
      return 'kept out of site search';
    }

    return 'in site search';
  }

  /**
   * Finds current content that references a media item through a field.
   *
   * A paragraph that is itself detached does not count as a use: a document
   * that only removed paragraphs reference is still left behind. Links typed
   * into body text are not seen.
   *
   * @return string[]
   *   "entity_type id" strings.
   */
  private function otherUses(int $media_id): array {
    $uses = [];

    foreach ($this->entityFieldManager->getFieldMapByFieldType('entity_reference') as $entity_type_id => $fields) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      foreach (array_keys($fields) as $field_name) {
        if (!isset($storage_definitions[$field_name]) || $storage_definitions[$field_name]->getSetting('target_type') !== 'media') {
          continue;
        }
        $storage = $this->entityTypeManager->getStorage($entity_type_id);
        $ids = $storage->getQuery()
          ->accessCheck(FALSE)
          ->condition($field_name, $media_id)
          ->execute();
        foreach ($ids as $id) {
          if ($entity_type_id === 'paragraph') {
            $user = $storage->load($id);
            if (!$user instanceof ParagraphInterface || $this->status($user) === self::DETACHED) {
              continue;
            }
          }
          $uses[] = $entity_type_id . ' ' . $id;
        }
      }
    }

    return array_values(array_unique($uses));
  }

}
