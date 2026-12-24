<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media\MediaInterface;

/**
 * Records staff decisions on PDFs and reports where the sign-offs stand.
 *
 * The decisions themselves live on the documents (four fields, editable on
 * the document's edit form). This class writes a list of decisions to them
 * (the first list holds the 31 PDFs the site lead allowed on 10 December
 * 2026, data/pdf-sign-off-2026-12-10.json) and lists what needs attention.
 */
class PdfSignOffRegister {

  /**
   * Days before a sign-off lapses from which it is listed as "lapsing".
   */
  public const WARN_DAYS = 60;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Writes a list of decisions to the documents.
   *
   * A document that already carries a decision is left alone unless $force
   * is set, so running the import again never undoes what staff changed on
   * the edit form since.
   *
   * @param array{signed_off?: string, documents?: array<int, array<string, mixed>>} $list
   *   The decisions: a sign-off date and, per document, its file URI, "use"
   *   (quote, link or none) and language.
   * @param bool $dry_run
   *   Count without writing.
   * @param bool $force
   *   Also overwrite documents that already carry a decision.
   *
   * @return array{listed: int, set: int, already_set: int, unchanged: int, not_found: string[], invalid: string[]}
   *   What was (or would be) done.
   */
  public function import(array $list, bool $dry_run = FALSE, bool $force = FALSE): array {
    $report = ['listed' => 0, 'set' => 0, 'already_set' => 0, 'unchanged' => 0, 'not_found' => [], 'invalid' => []];
    $signed_off = (string) ($list['signed_off'] ?? '');
    if (PdfSignOff::lapsesOn($signed_off) === NULL) {
      throw new \InvalidArgumentException('The list has no valid sign-off date.');
    }

    foreach ((array) ($list['documents'] ?? []) as $entry) {
      $report['listed']++;
      $uri = (string) ($entry['uri'] ?? '');
      $use = (string) ($entry['use'] ?? '');
      $language = (string) ($entry['language'] ?? '');
      if ($uri === '' || !in_array($use, [PdfSignOff::USE_QUOTE, PdfSignOff::USE_LINK, PdfSignOff::USE_NONE], TRUE)) {
        $report['invalid'][] = $uri;
        continue;
      }
      $media = $this->documentForUri($uri);
      if (!$media instanceof MediaInterface || !$media->hasField(PdfSignOff::FIELD_USE)) {
        $report['not_found'][] = $uri;
        continue;
      }

      $wanted = [
        PdfSignOff::FIELD_USE => $use,
        PdfSignOff::FIELD_SIGNED_OFF => $signed_off,
        PdfSignOff::FIELD_LANGUAGE => in_array($language, PdfSignOff::LANGUAGES, TRUE) ? $language : NULL,
      ];
      $facts = PdfSignOff::facts($media);
      $current = [
        PdfSignOff::FIELD_USE => $facts['use'],
        PdfSignOff::FIELD_SIGNED_OFF => $facts['signed_off'],
        PdfSignOff::FIELD_LANGUAGE => $facts['language'] === '' ? NULL : $facts['language'],
      ];
      if ($current === $wanted) {
        $report['unchanged']++;
        continue;
      }
      if ($facts['use'] !== '' && !$force) {
        $report['already_set']++;
        continue;
      }
      $report['set']++;
      if (!$dry_run) {
        foreach ($wanted as $field => $value) {
          $media->set($field, $value);
        }
        // Guide pages print a document's changed date as "Last updated". A
        // decision about the assistant does not update the document, and a
        // syncing save leaves that date as it is.
        $media->setSyncing(TRUE);
        $media->save();
        $media->setSyncing(FALSE);
      }
    }

    return $report;
  }

  /**
   * Lists where the sign-offs stand.
   *
   * @return array{may_be_quoted: int, current: int, lapsing: array<int, array<string, mixed>>, not_current: array<int, array<string, mixed>>, link_only: int, not_used: int, no_decision: int}
   *   Counts, the documents whose sign-off lapses within WARN_DAYS days, and
   *   the documents marked "may be quoted" that the assistant does not read
   *   today, each with the reason.
   */
  public function status(): array {
    $now = $this->time->getCurrentTime();
    $soon = gmdate('Y-m-d', $now + self::WARN_DAYS * 86400);
    $status = [
      'may_be_quoted' => 0,
      'current' => 0,
      'lapsing' => [],
      'not_current' => [],
      'link_only' => 0,
      'not_used' => 0,
      'no_decision' => 0,
    ];

    $storage = $this->entityTypeManager->getStorage('media');
    $mids = $storage->getQuery()->accessCheck(FALSE)->condition('bundle', PdfSignOff::BUNDLE)->sort('mid')->execute();
    foreach (array_chunk(array_values($mids), 50) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $media) {
        $facts = PdfSignOff::facts($media);
        if ($facts['use'] !== PdfSignOff::USE_QUOTE) {
          $key = ['' => 'no_decision', PdfSignOff::USE_LINK => 'link_only', PdfSignOff::USE_NONE => 'not_used'][$facts['use']] ?? 'no_decision';
          $status[$key]++;
          continue;
        }
        $status['may_be_quoted']++;
        $verdict = PdfSignOff::verdict($facts, $now);
        $lapses = PdfSignOff::lapsesOn($facts['signed_off']);
        $row = [
          'mid' => $facts['mid'],
          'title' => $facts['title'],
          'signed_off' => $facts['signed_off'],
          'lapses_on' => $lapses,
        ];
        if ($verdict !== PdfSignOff::CURRENT) {
          $status['not_current'][] = $row + ['reason' => $verdict];
          continue;
        }
        $status['current']++;
        if ($lapses !== NULL && $lapses <= $soon) {
          $status['lapsing'][] = $row;
        }
      }
      $storage->resetCache($chunk);
    }

    return $status;
  }

  /**
   * Finds the document whose file is at a URI.
   */
  protected function documentForUri(string $uri): ?MediaInterface {
    $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
    if ($files === []) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('media');
    $mids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', PdfSignOff::BUNDLE)
      ->condition(PdfSignOff::FIELD_FILE . '.target_id', array_keys($files), 'IN')
      ->sort('mid')
      ->range(0, 1)
      ->execute();
    $media = $mids === [] ? NULL : $storage->load(reset($mids));

    return $media instanceof MediaInterface ? $media : NULL;
  }

}
