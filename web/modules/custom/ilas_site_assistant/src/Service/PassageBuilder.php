<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\State\StateInterface;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Builds the passage rows of a page and keeps the stored rows in line.
 *
 * Passages are built from the page downwards: the page must be one
 * SourceEligibility accepts, and only what its original-language version
 * references is read. So a paragraph that was removed from its page, a copy
 * owned by a translation, an unpublished item and a job posting can never
 * become a passage: nothing reaches them from an eligible page.
 *
 * Rows are compared by key and content hash. Building a page twice writes
 * nothing the second time; an edit rewrites only the rows whose text changed.
 */
class PassageBuilder {

  /**
   * Text fields of the page itself that are read, in this order.
   *
   * These are the formatted text fields the approved pages show and fill
   * (checked against the site's content on 2026-12-13): the main text of
   * resource, standard, legal-topic and get-involved pages, the description
   * of legal-content pages, and the donor text of donate pages.
   */
  public const NODE_TEXT_FIELDS = [
    'field_main_content',
    'field_legal_content_description',
    'field_donor_body',
  ];

  /**
   * Page text shorter than this is not a passage of its own.
   */
  public const MIN_PAGE_TEXT_WORDS = 8;

  /**
   * Upper bound on paragraph nesting, as a guard against reference loops.
   */
  private const MAX_DEPTH = 6;

  /**
   * Paragraph types that group other paragraphs.
   *
   * "anchors" says whether the page template writes an id on each child
   * (paragraph--accordion_section and paragraph--faq-smart-section do).
   */
  private const CONTAINERS = [
    'accordion_section' => ['title' => 'field_title', 'children' => 'field_accordion_items', 'anchors' => TRUE],
    'faq_smart_section' => ['title' => 'field_faq_section_title', 'children' => 'field_faq_items', 'anchors' => TRUE],
  ];

  /**
   * Paragraph types that are a passage of their own.
   *
   * "fallback" is the id prefix the template uses for an item without a
   * title; types without one are anchored only by their own anchor field.
   */
  private const ITEMS = [
    'accordion_item' => [
      'title' => 'field_accordion_title',
      'body' => 'field_accordion_body',
      'files' => 'field_accordion_file',
      'anchor' => 'field_anchor_id',
      'fallback' => 'item-',
    ],
    'faq_item' => [
      'title' => 'field_faq_question',
      'body' => 'field_faq_answer',
      'files' => NULL,
      'anchor' => 'field_anchor_id',
      'fallback' => 'faq-',
    ],
    'content_section' => [
      'title' => 'field_section_title',
      'body' => 'field_section_body',
      'files' => NULL,
      'anchor' => 'field_section_id',
      'fallback' => NULL,
    ],
  ];

  /**
   * Paragraph types whose short text is gathered into the page's own text.
   */
  private const PAGE_TEXT = [
    'topic_card' => ['title' => 'field_topic_title', 'body' => 'field_topic_description'],
    'external_resource' => ['title' => 'field_external_title', 'body' => 'field_external_description'],
  ];

  /**
   * Paragraph types that are never sources, with everything inside them.
   */
  private const NEVER = ['job_category'];

  /**
   * State key holding the hash of the source list the store was built for.
   */
  public const SOURCE_LIST_STATE_KEY = 'ilas_site_assistant.passages.source_list_hash';

  /**
   * Whether the passage table exists; NULL until first asked.
   */
  protected ?bool $tableExists = NULL;

  /**
   * Paragraph types met during the last build that no rule covers.
   *
   * @var array<string, int>
   */
  protected array $unmapped = [];

  /**
   * Constructs a PassageBuilder.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected SourceEligibility $sourceEligibility,
    protected Connection $database,
    protected StateInterface $state,
  ) {}

  /**
   * Tells whether passages may be written now.
   *
   * FALSE when the store is switched off (passage_store.enabled, on unless
   * set to false) or its table does not exist yet: between a code deploy and
   * the database update, and in tests that enable the module without
   * installing the entity type. Saving a page must work in both cases.
   */
  public function isStoreReady(): bool {
    $enabled = $this->configFactory->get('ilas_site_assistant.settings')->get('passage_store.enabled');
    if ($enabled !== NULL && !$enabled) {
      return FALSE;
    }
    if ($this->tableExists === NULL) {
      $this->tableExists = $this->entityTypeManager->hasDefinition('assistant_passage')
        && $this->database->schema()->tableExists('assistant_passage');
    }

    return $this->tableExists;
  }

  /**
   * Rebuilds the store when the list of source pages has changed.
   *
   * The list is configuration, so it changes through a config import with no
   * page being saved. Cron calls this; a rebuild of all approved pages takes
   * a few seconds.
   *
   * @return array<string, mixed>|null
   *   Totals of the rebuild, or NULL when nothing had to be done.
   */
  public function rebuildIfSourceListChanged(): ?array {
    if (!$this->isStoreReady()) {
      return NULL;
    }

    $settings = $this->configFactory->get('ilas_site_assistant.settings')->get('retrieval_eligibility') ?? [];
    $bundles = array_map('strval', (array) ($settings['host_bundles'] ?? []));
    $uuids = array_map('strval', (array) ($settings['host_uuids'] ?? []));
    sort($bundles);
    sort($uuids);
    $hash = hash('sha256', (string) json_encode([$bundles, $uuids]));
    if ($this->state->get(self::SOURCE_LIST_STATE_KEY) === $hash) {
      return NULL;
    }

    $totals = $this->rebuildAll();
    $this->state->set(self::SOURCE_LIST_STATE_KEY, $hash);

    return $totals;
  }

  /**
   * Returns the paragraph types no rule covered since the last reset.
   *
   * @return array<string, int>
   *   Number of paragraphs skipped, by type.
   */
  public function unmappedTypes(): array {
    ksort($this->unmapped);
    return $this->unmapped;
  }

  /**
   * Forgets the paragraph types counted so far.
   */
  public function resetUnmappedTypes(): void {
    $this->unmapped = [];
  }

  /**
   * Builds the rows a page should have.
   *
   * @return array<string, array<string, mixed>>
   *   Row values keyed by passage key; empty when the page is not a source.
   */
  public function buildForHost(NodeInterface $node): array {
    $node = $node->getUntranslated();
    if ($node->isNew() || $this->isInTrash($node)) {
      return [];
    }
    if (!SourceEligibility::isEligible($this->sourceEligibility->nodeVerdict($node))) {
      return [];
    }

    $segments = [];
    foreach (self::NODE_TEXT_FIELDS as $field_name) {
      $html = $this->fieldHtml($node, $field_name);
      if ($html !== '') {
        $segments[] = $this->pageTextSegment('f.' . $field_name, $field_name, $html);
      }
    }
    foreach ($this->paragraphFields($node) as $field_name) {
      $page_text = [];
      foreach ($node->get($field_name)->referencedEntities() as $paragraph) {
        if ($paragraph instanceof ParagraphInterface) {
          $this->collect($paragraph, [], FALSE, $segments, $page_text, 0);
        }
      }
      if ($page_text !== []) {
        $segments[] = $this->pageTextSegment('g.' . $field_name, $field_name, implode('', $page_text));
      }
    }

    return $this->rows($node, $segments);
  }

  /**
   * Brings the stored rows of one page in line with the page.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int}
   *   What was (or with $dry_run would be) written.
   */
  public function syncHost(NodeInterface $node, bool $dry_run = FALSE): array {
    return $this->apply((int) $node->id(), $this->buildForHost($node), $dry_run);
  }

  /**
   * Removes the rows of a page that no longer exists.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int}
   *   What was (or with $dry_run would be) removed.
   */
  public function removeHost(int $nid, bool $dry_run = FALSE): array {
    return $this->apply($nid, [], $dry_run);
  }

  /**
   * Rebuilds the rows of every page, or of one page.
   *
   * Visits every page that could be a source and every page that has rows
   * now, so rows of a page that stopped qualifying are removed.
   *
   * @param int|null $only_nid
   *   Limit the rebuild to this page.
   * @param bool $dry_run
   *   Report without writing.
   *
   * @return array{hosts: int, hosts_with_passages: int, passages: int, created: int, updated: int, deleted: int, unchanged: int, unmapped_types: array<string, int>}
   *   Totals of the run.
   */
  public function rebuildAll(?int $only_nid = NULL, bool $dry_run = FALSE): array {
    $this->resetUnmappedTypes();
    $node_storage = $this->entityTypeManager->getStorage('node');
    $totals = [
      'hosts' => 0,
      'hosts_with_passages' => 0,
      'passages' => 0,
      'created' => 0,
      'updated' => 0,
      'deleted' => 0,
      'unchanged' => 0,
    ];

    $nids = $only_nid !== NULL ? [$only_nid] : $this->candidateHostIds();
    foreach (array_chunk($nids, 20) as $chunk) {
      $nodes = $node_storage->loadMultiple($chunk);
      foreach ($chunk as $nid) {
        $node = $nodes[$nid] ?? NULL;
        $counts = $node instanceof NodeInterface
          ? $this->syncHost($node, $dry_run)
          : $this->removeHost((int) $nid, $dry_run);

        $kept = $counts['created'] + $counts['updated'] + $counts['unchanged'];
        $totals['hosts']++;
        $totals['hosts_with_passages'] += $kept > 0 ? 1 : 0;
        $totals['passages'] += $kept;
        foreach (['created', 'updated', 'deleted', 'unchanged'] as $key) {
          $totals[$key] += $counts[$key];
        }
      }
      // Keep memory flat over a full rebuild.
      $node_storage->resetCache($chunk);
      $this->entityTypeManager->getStorage('paragraph')->resetCache();
    }

    return $totals + ['unmapped_types' => $this->unmappedTypes()];
  }

  /**
   * Lists the pages a full rebuild has to visit.
   *
   * @return int[]
   *   Node ids: pages of a source type, pages listed by UUID, and pages that
   *   have rows now.
   */
  protected function candidateHostIds(): array {
    $settings = $this->configFactory->get('ilas_site_assistant.settings')->get('retrieval_eligibility') ?? [];
    $bundles = array_values(array_filter(array_map('strval', (array) ($settings['host_bundles'] ?? []))));
    $uuids = array_values(array_filter(array_map('strval', (array) ($settings['host_uuids'] ?? []))));
    $node_storage = $this->entityTypeManager->getStorage('node');

    $nids = [];
    if ($bundles !== []) {
      $nids += $node_storage->getQuery()->accessCheck(FALSE)->condition('type', $bundles, 'IN')->execute();
    }
    if ($uuids !== []) {
      $nids += $node_storage->getQuery()->accessCheck(FALSE)->condition('uuid', $uuids, 'IN')->execute();
    }
    $rows = $this->entityTypeManager->getStorage('assistant_passage')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->groupBy('host_nid')
      ->execute();
    foreach ($rows as $row) {
      $nids[] = $row['host_nid'];
    }

    $nids = array_values(array_unique(array_map('intval', $nids)));
    sort($nids);

    return $nids;
  }

  /**
   * Reads one paragraph into segments, walking into containers.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The paragraph, as referenced by the page or by its container.
   * @param string[] $path
   *   Titles of the containers above it.
   * @param bool $anchored
   *   Whether the container's template writes an id on this paragraph.
   * @param array<int, array<string, mixed>> $segments
   *   Segments collected so far; items are added here.
   * @param string[] $page_text
   *   HTML lines of short page text collected for the current page field.
   * @param int $depth
   *   Nesting depth.
   */
  private function collect(ParagraphInterface $paragraph, array $path, bool $anchored, array &$segments, array &$page_text, int $depth): void {
    $paragraph = $paragraph->getUntranslated();
    $bundle = $paragraph->bundle();
    if ($depth > self::MAX_DEPTH || !$paragraph->isPublished() || in_array($bundle, self::NEVER, TRUE)) {
      return;
    }

    if (isset(self::CONTAINERS[$bundle])) {
      $rule = self::CONTAINERS[$bundle];
      $title = $this->fieldText($paragraph, $rule['title']);
      $child_path = $title === '' ? $path : [...$path, $title];
      if ($paragraph->hasField($rule['children'])) {
        foreach ($paragraph->get($rule['children'])->referencedEntities() as $child) {
          if ($child instanceof ParagraphInterface) {
            $this->collect($child, $child_path, $rule['anchors'], $segments, $page_text, $depth + 1);
          }
        }
      }
      return;
    }

    if (isset(self::ITEMS[$bundle])) {
      $rule = self::ITEMS[$bundle];
      $title = $this->fieldText($paragraph, $rule['title']);
      $html = $this->fieldHtml($paragraph, $rule['body']);
      if ($html === '') {
        // An item without text that offers a document is still a place to
        // send a visitor: its passage is its title. An item with neither has
        // nothing to find.
        $offers_document = $rule['files'] !== NULL
          && $paragraph->hasField($rule['files'])
          && !$paragraph->get($rule['files'])->isEmpty();
        if ($title === '' || !$offers_document) {
          return;
        }
        $html = '<p>' . Html::escape($title) . '</p>';
      }

      $custom_anchor = $this->fieldText($paragraph, $rule['anchor']);
      $anchor = '';
      if ($rule['fallback'] !== NULL && $anchored) {
        $anchor = PassageAnchor::forItem($custom_anchor, $title, $rule['fallback'] . $paragraph->id());
      }
      elseif ($rule['fallback'] === NULL) {
        $anchor = $custom_anchor;
      }

      $segments[] = [
        'source' => 'p' . $paragraph->id(),
        'source_type' => 'paragraph',
        'source_id' => (int) $paragraph->id(),
        'source_uuid' => (string) $paragraph->uuid(),
        'source_field' => $rule['body'],
        'heading' => $title,
        'path' => $title === '' ? $path : [...$path, $title],
        'anchor' => $anchor,
        'html' => $html,
        'page_text' => FALSE,
      ];
      return;
    }

    if (isset(self::PAGE_TEXT[$bundle])) {
      $rule = self::PAGE_TEXT[$bundle];
      $title = $this->fieldText($paragraph, $rule['title']);
      $body = PassageSplitter::plainText($this->fieldHtml($paragraph, $rule['body']));
      $line = trim($title . ($title !== '' && $body !== '' ? ': ' : '') . str_replace("\n", ' ', $body));
      if ($line !== '') {
        $page_text[] = '<p>' . Html::escape($line) . '</p>';
      }
      return;
    }

    $this->unmapped[$bundle] = ($this->unmapped[$bundle] ?? 0) + 1;
  }

  /**
   * Describes a run of the page's own text.
   *
   * @return array<string, mixed>
   *   A segment.
   */
  private function pageTextSegment(string $source, string $field_name, string $html): array {
    return [
      'source' => $source,
      'source_type' => 'node',
      'source_id' => 0,
      'source_uuid' => '',
      'source_field' => $field_name,
      'heading' => '',
      'path' => [],
      'anchor' => '',
      'html' => $html,
      'page_text' => TRUE,
    ];
  }

  /**
   * Turns a page's segments into row values.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The page, in its original language.
   * @param array<int, array<string, mixed>> $segments
   *   Segments from buildForHost().
   *
   * @return array<string, array<string, mixed>>
   *   Row values keyed by passage key.
   */
  private function rows(NodeInterface $node, array $segments): array {
    $nid = (int) $node->id();
    $page_url = $node->toUrl()->toString();
    $shared = [
      'kind' => AssistantPassage::KIND_WEB,
      'host_nid' => $nid,
      'host_uuid' => (string) $node->uuid(),
      'host_bundle' => $node->bundle(),
      'title' => (string) $node->getTitle(),
      'langcode' => $node->language()->getId(),
      'last_reviewed' => SourceGovernanceService::resolveEntityReviewedAt($node),
      'locator' => NULL,
    ];

    $rows = [];
    $has_page_text = FALSE;
    foreach ($segments as $segment) {
      $parts = PassageSplitter::split($segment['html']);
      if ($segment['page_text']) {
        // Page text too short to answer anything is left out; the page is
        // still findable through the passage made from its title below.
        $parts = array_values(array_filter($parts, static fn (string $part): bool => PassageSplitter::countWords($part) >= self::MIN_PAGE_TEXT_WORDS));
        $has_page_text = $has_page_text || $parts !== [];
      }
      foreach ($parts as $number => $text) {
        $rows += $this->row($shared, $page_url, $segment, $number, $text);
      }
    }

    if (!$has_page_text && $shared['title'] !== '') {
      // A page whose text is all inside items still gets one passage of its
      // own, so the page itself can be found.
      $rows += $this->row($shared, $page_url, $this->pageTextSegment('page', '', ''), 0, $shared['title']);
    }

    return $rows;
  }

  /**
   * Builds the values of one row.
   *
   * @return array<string, array<string, mixed>>
   *   The row, keyed by its passage key.
   */
  private function row(array $shared, string $page_url, array $segment, int $number, string $text): array {
    $key = sprintf('%s:%d:%s:%d', $shared['kind'], $shared['host_nid'], $segment['source'], $number);
    $values = $shared + [
      'passage_key' => $key,
      'source_type' => $segment['source_type'],
      'source_id' => $segment['source_id'],
      'source_uuid' => $segment['source_uuid'],
      'source_field' => $segment['source_field'],
      'part' => $number,
      'heading' => mb_substr($segment['heading'], 0, 512),
      'heading_path' => implode(' > ', $segment['path']),
      'anchor' => mb_substr($segment['anchor'], 0, 255),
      'url' => $page_url . ($segment['anchor'] !== '' ? '#' . $segment['anchor'] : ''),
      'text' => $text,
      'word_count' => PassageSplitter::countWords($text),
    ];
    $values['content_hash'] = AssistantPassage::hashValues($values);

    return [$key => $values];
  }

  /**
   * Writes the difference between the stored rows of a page and the wanted rows.
   *
   * @param int $nid
   *   The page.
   * @param array<string, array<string, mixed>> $wanted
   *   Row values keyed by passage key.
   * @param bool $dry_run
   *   Count without writing.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int}
   *   What was (or would be) written.
   */
  private function apply(int $nid, array $wanted, bool $dry_run): array {
    $storage = $this->entityTypeManager->getStorage('assistant_passage');
    $stored = [];
    // Only page text: the rows of a PDF attached to the page belong to
    // PdfPassageBuilder and are not this page's to remove.
    foreach ($storage->loadByProperties(['host_nid' => $nid, 'kind' => AssistantPassage::KIND_WEB]) as $row) {
      if ($row instanceof AssistantPassage) {
        $stored[$row->getPassageKey()] = $row;
      }
    }

    $counts = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0];
    foreach ($wanted as $key => $values) {
      $row = $stored[$key] ?? NULL;
      if ($row === NULL) {
        $counts['created']++;
        if (!$dry_run) {
          $storage->create($values)->save();
        }
        continue;
      }
      if ($row->getContentHash() === $values['content_hash']) {
        $counts['unchanged']++;
        continue;
      }
      $counts['updated']++;
      if (!$dry_run) {
        foreach ($values as $field_name => $value) {
          $row->set($field_name, $value);
        }
        $row->save();
      }
    }

    $stale = array_diff_key($stored, $wanted);
    $counts['deleted'] = count($stale);
    if (!$dry_run && $stale !== []) {
      $storage->delete($stale);
    }

    return $counts;
  }

  /**
   * Lists the page's fields that reference paragraphs.
   *
   * @return string[]
   *   Field names, in a stable order.
   */
  private function paragraphFields(NodeInterface $node): array {
    $names = [];
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'entity_reference_revisions'
        && $definition->getFieldStorageDefinition()->getSetting('target_type') === 'paragraph') {
        $names[] = (string) $name;
      }
    }
    sort($names);

    return $names;
  }

  /**
   * Returns a text field's value as HTML; plain text fields are escaped.
   */
  private function fieldHtml(FieldableEntityInterface $entity, string $field_name): string {
    if (!$entity->hasField($field_name) || $entity->get($field_name)->isEmpty()) {
      return '';
    }

    $formatted = in_array($entity->getFieldDefinition($field_name)?->getType(), ['text', 'text_long', 'text_with_summary'], TRUE);
    $html = '';
    foreach ($entity->get($field_name) as $item) {
      $value = (string) ($item->value ?? '');
      if (trim($value) === '') {
        continue;
      }
      $html .= $formatted ? $value : '<p>' . Html::escape($value) . '</p>';
    }

    return $html;
  }

  /**
   * Returns a short field's value as plain text on one line.
   */
  private function fieldText(FieldableEntityInterface $entity, string $field_name): string {
    if (!$entity->hasField($field_name) || $entity->get($field_name)->isEmpty()) {
      return '';
    }

    $value = (string) ($entity->get($field_name)->value ?? '');
    $formatted = in_array($entity->getFieldDefinition($field_name)?->getType(), ['text', 'text_long', 'text_with_summary'], TRUE);
    if ($formatted) {
      $value = str_replace("\n", ' ', PassageSplitter::plainText($value));
    }

    return trim((string) preg_replace('/\s+/u', ' ', $value));
  }

  /**
   * Tells whether the page is in the trash (soft-deleted by the Trash module).
   *
   * Mirrors \Drupal\trash\Trash::entityIsDeleted() without requiring the
   * module.
   */
  private function isInTrash(NodeInterface $node): bool {
    $definition = $node->getFieldDefinition('deleted');
    if ($definition === NULL || $definition->getFieldStorageDefinition()->getProvider() !== 'trash') {
      return FALSE;
    }

    return !$node->get('deleted')->isEmpty();
  }

}
