<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the passage rows of signed-off PDFs in line with the documents.
 *
 * A PDF has rows only while both hold (rule of 10 December 2026, clause 1):
 * its sign-off is current (PdfSignOff), and it is attached to at least one
 * item SourceEligibility accepts on a page it accepts. When either stops
 * being true the rows are removed; the PDF is then what it always was, a
 * link.
 *
 * Rows are of kind "pdf", one or more per page of the document, with the
 * page number in "locator" and in the link (#page=N). Reading a PDF is slow
 * and can fail, so text is extracted only when a document has no rows yet or
 * its file changed, and only from a Drush command or cron.
 */
class PdfPassageBuilder {

  /**
   * Set when something changed that may add or remove PDF rows.
   */
  public const DIRTY_STATE = 'ilas_site_assistant.pdf_passages_dirty';

  /**
   * Passage size for PDF text: the size the rule's numbers were measured at.
   */
  public const MAX_WORDS = 240;
  public const TARGET_WORDS = 200;

  /**
   * A shorter piece of a page (a page number, a running title) is left out.
   */
  public const MIN_WORDS = 8;

  /**
   * How many PDFs one cron run may read.
   */
  public const CRON_EXTRACTIONS = 3;

  /**
   * Paragraph fields that can hold a document, found once per request.
   *
   * @var string[]|null
   */
  private ?array $mediaFields = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected SourceEligibility $sourceEligibility,
    protected PassageBuilder $passageBuilder,
    protected PdfTextExtractor $extractor,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Tells whether PDF rows can be written on this site.
   */
  public function isReady(): bool {
    return $this->passageBuilder->isStoreReady()
      && $this->entityTypeManager->hasDefinition('media')
      && isset($this->entityFieldManager->getFieldStorageDefinitions('media')[PdfSignOff::FIELD_USE]);
  }

  /**
   * Notes that PDF rows may be out of date; cron brings them in line.
   */
  public function markDirty(): void {
    $this->state->set(self::DIRTY_STATE, TRUE);
  }

  /**
   * Brings the rows in line when something was noted as changed.
   *
   * @return array<string, mixed>|null
   *   The totals of the run, or NULL when there was nothing to do.
   */
  public function syncIfDirty(): ?array {
    if (!$this->state->get(self::DIRTY_STATE) || !$this->isReady()) {
      return NULL;
    }
    $totals = $this->syncAll(NULL, FALSE, FALSE, self::CRON_EXTRACTIONS);
    // Documents still waiting to be read keep the flag up for the next run.
    if ($totals['waiting'] === 0 && $totals['failed'] === []) {
      $this->state->delete(self::DIRTY_STATE);
    }

    return $totals;
  }

  /**
   * Brings the rows of every signed-off PDF, or of one, in line.
   *
   * Visits every document marked "may be quoted" and every document that has
   * rows now, so the rows of a document that stopped qualifying are removed.
   *
   * @param int|null $only_mid
   *   Limit the run to this document.
   * @param bool $dry_run
   *   Report without writing (documents that would have to be read are
   *   counted as waiting and are not read).
   * @param bool $extract
   *   Read every qualifying document again, even when its file is unchanged.
   * @param int|null $max_extractions
   *   Read at most this many documents; the rest are counted as waiting.
   *
   * @return array{documents: int, documents_with_passages: int, passages: int, created: int, updated: int, deleted: int, unchanged: int, extracted: int, waiting: int, failed: array<int, string>}
   *   Totals of the run.
   */
  public function syncAll(?int $only_mid = NULL, bool $dry_run = FALSE, bool $extract = FALSE, ?int $max_extractions = NULL): array {
    $totals = [
      'documents' => 0,
      'documents_with_passages' => 0,
      'passages' => 0,
      'created' => 0,
      'updated' => 0,
      'deleted' => 0,
      'unchanged' => 0,
      'extracted' => 0,
      'waiting' => 0,
      'failed' => [],
    ];
    $media_storage = $this->entityTypeManager->getStorage('media');
    $mids = $only_mid !== NULL ? [$only_mid] : $this->candidateMediaIds();

    foreach ($mids as $mid) {
      $media = $media_storage->load($mid);
      $totals['documents']++;
      if (!$media instanceof MediaInterface) {
        $counts = $this->removeMedia((int) $mid, $dry_run);
      }
      else {
        $may_read = !$dry_run && ($max_extractions === NULL || $totals['extracted'] < $max_extractions);
        try {
          $counts = $this->syncMedia($media, $dry_run, $extract, $may_read);
        }
        catch (\Throwable $throwable) {
          // One unreadable PDF must not stop the others. Its rows stay as
          // they are until it can be read.
          $reason = $throwable instanceof PdfTextUnavailableException ? $throwable->getMessage() : get_class($throwable);
          $totals['failed'][(int) $mid] = $reason;
          $this->logger->warning('PDF passages could not be built for document @mid: @reason', [
            '@mid' => $mid,
            '@reason' => $reason,
          ]);
          continue;
        }
      }
      $kept = $counts['created'] + $counts['updated'] + $counts['unchanged'];
      $totals['documents_with_passages'] += $kept > 0 ? 1 : 0;
      $totals['passages'] += $kept;
      $totals['extracted'] += empty($counts['extracted']) ? 0 : 1;
      $totals['waiting'] += empty($counts['waiting']) ? 0 : 1;
      foreach (['created', 'updated', 'deleted', 'unchanged'] as $key) {
        $totals[$key] += $counts[$key];
      }
    }

    return $totals;
  }

  /**
   * Brings the rows of one document in line with the document.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The document.
   * @param bool $dry_run
   *   Count without writing.
   * @param bool $extract
   *   Read the file again even when it has not changed.
   * @param bool $may_read
   *   Whether the file may be read in this call.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int, extracted: bool, waiting: bool}
   *   What was (or would be) written; "waiting" when the document needs
   *   reading and was not read.
   */
  public function syncMedia(MediaInterface $media, bool $dry_run = FALSE, bool $extract = FALSE, bool $may_read = TRUE): array {
    $mid = (int) $media->id();
    $facts = PdfSignOff::facts($media);
    $host = PdfSignOff::isCurrent($facts, $this->time->getCurrentTime()) ? $this->hostFor($media) : NULL;
    if (!$host instanceof NodeInterface) {
      return $this->apply($mid, [], $dry_run) + ['extracted' => FALSE, 'waiting' => FALSE];
    }

    $stored = $this->stored($mid);
    $same_file = $stored !== [];
    foreach ($stored as $row) {
      $same_file = $same_file && (string) $row->get('source_uuid')->value === $facts['file_uuid'];
    }

    if ($same_file && !$extract) {
      // The text is already here; only the facts around it may have changed
      // (the page it hangs on, the title, the sign-off date).
      $pieces = [];
      foreach ($stored as $row) {
        $pieces[] = [
          'page' => (int) ltrim((string) $row->get('locator')->value, 'p'),
          'part' => (int) $row->get('part')->value,
          'text' => $row->getText(),
        ];
      }
      return $this->apply($mid, $this->rows($facts, $host, $pieces), $dry_run) + [
        'extracted' => FALSE,
        'waiting' => FALSE,
      ];
    }

    if (!$may_read) {
      // Text of a file that is no longer the document's file is not kept.
      $counts = $same_file ? $this->unchanged($stored) : $this->apply($mid, [], $dry_run);
      return $counts + ['extracted' => FALSE, 'waiting' => TRUE];
    }

    $pieces = [];
    foreach ($this->extractor->pages($facts['uri']) as $page => $html) {
      $part = 0;
      foreach (PassageSplitter::split($html, self::MAX_WORDS, self::TARGET_WORDS) as $text) {
        if (PassageSplitter::countWords($text) < self::MIN_WORDS) {
          continue;
        }
        $pieces[] = ['page' => (int) $page, 'part' => $part++, 'text' => $text];
      }
    }

    return $this->apply($mid, $this->rows($facts, $host, $pieces), $dry_run) + ['extracted' => TRUE, 'waiting' => FALSE];
  }

  /**
   * Removes the rows of a document.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int, extracted: bool, waiting: bool}
   *   What was (or with $dry_run would be) removed.
   */
  public function removeMedia(int $mid, bool $dry_run = FALSE): array {
    return $this->apply($mid, [], $dry_run) + ['extracted' => FALSE, 'waiting' => FALSE];
  }

  /**
   * Finds the page a document is offered from.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The approved page with the lowest id that carries the document in an
   *   approved item, or NULL when there is none.
   */
  public function hostFor(MediaInterface $media): ?NodeInterface {
    $paragraph_storage = $this->entityTypeManager->getStorage('paragraph');
    $hosts = [];
    foreach ($this->mediaFields() as $field_name) {
      $ids = $paragraph_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition($field_name . '.target_id', $media->id())
        ->execute();
      foreach ($paragraph_storage->loadMultiple($ids) as $paragraph) {
        if (!$paragraph instanceof ParagraphInterface || $this->sourceEligibility->paragraphVerdict($paragraph) !== SourceEligibility::ELIGIBLE) {
          continue;
        }
        $parent = $paragraph;
        for ($depth = 0; $depth < 8 && $parent instanceof ParagraphInterface; $depth++) {
          $parent = $parent->getParentEntity();
        }
        if ($parent instanceof NodeInterface && $this->sourceEligibility->nodeVerdict($parent) === SourceEligibility::ELIGIBLE) {
          $hosts[(int) $parent->id()] = $parent;
        }
      }
    }
    if ($hosts === []) {
      return NULL;
    }
    ksort($hosts);

    return reset($hosts);
  }

  /**
   * Lists the documents a full run has to visit.
   *
   * @return int[]
   *   Media ids: documents marked "may be quoted" and documents with rows.
   */
  protected function candidateMediaIds(): array {
    $mids = $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', PdfSignOff::BUNDLE)
      ->condition(PdfSignOff::FIELD_USE, PdfSignOff::USE_QUOTE)
      ->execute();
    $mids = array_map('intval', array_values($mids));

    $with_rows = $this->entityTypeManager->getStorage('assistant_passage')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('kind', AssistantPassage::KIND_PDF)
      ->groupBy('source_id')
      ->execute();
    foreach ($with_rows as $group) {
      $mids[] = (int) $group['source_id'];
    }
    $mids = array_values(array_unique($mids));
    sort($mids);

    return $mids;
  }

  /**
   * Lists the paragraph fields that can hold a media item.
   *
   * @return string[]
   *   Field names.
   */
  protected function mediaFields(): array {
    if ($this->mediaFields === NULL) {
      $this->mediaFields = [];
      foreach ($this->entityFieldManager->getFieldStorageDefinitions('paragraph') as $name => $definition) {
        if ($definition->getType() === 'entity_reference' && $definition->getSetting('target_type') === 'media' && !$definition->isBaseField()) {
          $this->mediaFields[] = $name;
        }
      }
      sort($this->mediaFields);
    }

    return $this->mediaFields;
  }

  /**
   * Builds the rows of a document.
   *
   * @param array<string, mixed> $facts
   *   From PdfSignOff::facts().
   * @param \Drupal\node\NodeInterface $host
   *   The page the document is offered from.
   * @param array<int, array{page: int, part: int, text: string}> $pieces
   *   The document's text, cut to passage size.
   *
   * @return array<string, array<string, mixed>>
   *   Row values keyed by passage key.
   */
  private function rows(array $facts, NodeInterface $host, array $pieces): array {
    $file_url = $this->fileUrlGenerator->generateString($facts['uri']);
    $title = trim($facts['title']);
    $rows = [];
    foreach ($pieces as $piece) {
      $key = sprintf('%s:%d:p%d:%d', AssistantPassage::KIND_PDF, $facts['mid'], $piece['page'], $piece['part']);
      $values = [
        'passage_key' => $key,
        'kind' => AssistantPassage::KIND_PDF,
        'host_nid' => (int) $host->id(),
        'host_uuid' => (string) $host->uuid(),
        'host_bundle' => $host->bundle(),
        'source_type' => 'media',
        'source_id' => $facts['mid'],
        'source_uuid' => $facts['file_uuid'],
        'source_field' => PdfSignOff::FIELD_FILE,
        'part' => $piece['part'],
        'title' => mb_substr($title, 0, 255),
        'heading' => '',
        'heading_path' => '',
        'anchor' => 'page=' . $piece['page'],
        'url' => $file_url . '#page=' . $piece['page'],
        'text' => $piece['text'],
        'word_count' => PassageSplitter::countWords($piece['text']),
        'langcode' => $facts['language'],
        'last_reviewed' => strtotime($facts['signed_off'] . ' 00:00:00 UTC') ?: NULL,
        'locator' => 'p' . $piece['page'],
      ];
      $values['content_hash'] = AssistantPassage::hashValues($values);
      $rows[$key] = $values;
    }

    return $rows;
  }

  /**
   * Loads the rows of a document.
   *
   * @return array<string, \Drupal\ilas_site_assistant\Entity\AssistantPassage>
   *   Rows keyed by passage key.
   */
  private function stored(int $mid): array {
    $stored = [];
    $rows = $this->entityTypeManager->getStorage('assistant_passage')->loadByProperties([
      'kind' => AssistantPassage::KIND_PDF,
      'source_id' => $mid,
    ]);
    foreach ($rows as $row) {
      if ($row instanceof AssistantPassage) {
        $stored[$row->getPassageKey()] = $row;
      }
    }

    return $stored;
  }

  /**
   * Counts rows left as they are.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int}
   *   Counts.
   */
  private function unchanged(array $stored): array {
    return ['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => count($stored)];
  }

  /**
   * Writes the difference between a document's stored rows and wanted rows.
   *
   * @return array{created: int, updated: int, deleted: int, unchanged: int}
   *   What was (or would be) written.
   */
  private function apply(int $mid, array $wanted, bool $dry_run): array {
    $storage = $this->entityTypeManager->getStorage('assistant_passage');
    $stored = $this->stored($mid);
    $counts = $this->unchanged([]);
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

}
