<?php

declare(strict_types=1);

namespace Drupal\ilas_seo\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\ilas_seo\ContentHygiene\DetachedParagraphs;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for paragraphs that were removed from their page.
 *
 * The list command changes nothing and is the dry run for the delete command.
 */
final class DetachedParagraphCommands extends DrushCommands {

  public function __construct(
    private readonly DetachedParagraphs $detachedParagraphs,
  ) {
    parent::__construct();
  }

  /**
   * Lists paragraphs removed from their page but never deleted. Changes nothing.
   *
   * Also lists paragraphs of pages that are in the trash (status
   * "host_in_trash"). Those are never deleted by ilas:detached-paragraphs-delete;
   * purge or restore the page instead.
   *
   * @param array $options
   *   Command options.
   *
   * @option ids
   *   Comma-separated paragraph ids to check, instead of every paragraph.
   *
   * @command ilas:detached-paragraphs
   * @aliases ilas-detached
   * @usage drush ilas:detached-paragraphs
   *   Table of every detached paragraph.
   * @usage drush ilas:detached-paragraphs --format=json --fields=id,type,status,reason,host,label,created,first_seen,media,text
   *   Full export, including each paragraph's text, for staff review.
   * @field-labels
   *   id: Id
   *   type: Type
   *   status: Status
   *   reason: Why
   *   host: Page it names
   *   label: Label
   *   created: Created
   *   first_seen: First seen detached
   *   media: Documents
   *   text: Text
   * @default-fields id,type,status,reason,host,label,media
   */
  public function listDetached(array $options = ['ids' => self::REQ, 'format' => 'table']): RowsOfFields {
    $rows = $this->detachedParagraphs->report($this->parseIds($options['ids'] ?? NULL));
    $json = in_array($options['format'] ?? 'table', ['json', 'yaml', 'var_export', 'php'], TRUE);

    foreach ($rows as &$row) {
      if (!$json) {
        $row['media'] = implode("\n", $row['media']);
      }
    }
    unset($row);

    $detached = count(array_filter($rows, static fn (array $row): bool => $row['status'] === DetachedParagraphs::DETACHED));
    $this->logger()->notice(sprintf(
      '%d detached, %d on a page in the trash. Nothing was changed.',
      $detached,
      count($rows) - $detached,
    ));

    return new RowsOfFields($rows);
  }

  /**
   * Deletes detached paragraphs. Each is checked again before it is deleted.
   *
   * Run ilas:detached-paragraphs first; it shows exactly what this would
   * delete. Deleting cannot be undone except from a database backup. Old
   * revisions of a page stop showing a deleted paragraph.
   *
   * Accordion and FAQ items are removed from the search indexes as part of the
   * delete, which calls the vector database, so work in small batches.
   *
   * @param array $options
   *   Command options.
   *
   * @option ids
   *   Comma-separated paragraph ids to delete.
   * @option all
   *   Delete every detached paragraph (up to --limit).
   * @option older-than-days
   *   Delete only paragraphs first seen detached at least this many days ago.
   *   This is the rule the scheduled sweep uses, and like the sweep it records
   *   the paragraphs it sees detached for the first time.
   * @option limit
   *   Most paragraphs to delete in this run. Default 10.
   *
   * @command ilas:detached-paragraphs-delete
   * @usage drush ilas:detached-paragraphs-delete --ids=1436,1469
   *   Delete two paragraphs, if they are still detached.
   * @usage drush ilas:detached-paragraphs-delete --all --limit=10
   *   Delete the next ten detached paragraphs.
   * @usage drush ilas:detached-paragraphs-delete --older-than-days=30
   *   Run the scheduled sweep by hand.
   */
  public function deleteDetached(array $options = ['ids' => self::REQ, 'all' => FALSE, 'older-than-days' => self::REQ, 'limit' => 10]): int {
    $ids = $this->parseIds($options['ids'] ?? NULL);
    $all = !empty($options['all']);
    $older_than = $options['older-than-days'] ?? NULL;
    $limit = max(0, (int) $options['limit']);

    $chosen = (int) ($ids !== NULL) + (int) $all + (int) ($older_than !== NULL);
    if ($chosen !== 1) {
      $this->logger()->error('Give exactly one of --ids, --all or --older-than-days. Run ilas:detached-paragraphs first to see what would be deleted.');
      return self::EXIT_FAILURE;
    }
    if ($limit === 0) {
      $this->logger()->error('--limit must be at least 1.');
      return self::EXIT_FAILURE;
    }

    if ($older_than !== NULL) {
      if (!is_numeric($older_than) || (int) $older_than < 0) {
        $this->logger()->error('--older-than-days must be a number of days, 0 or more.');
        return self::EXIT_FAILURE;
      }
      if (!$this->io()->confirm(sprintf('Delete up to %d paragraphs that have been detached for at least %d days? This cannot be undone.', $limit, (int) $older_than), FALSE)) {
        return self::EXIT_FAILURE;
      }
      $summary = $this->detachedParagraphs->sweep((int) $older_than, $limit);
      $this->logger()->notice(sprintf(
        '%d detached (%d seen for the first time), %d past the grace period.',
        $summary['detached'],
        $summary['newly_seen'],
        $summary['due'],
      ));
      return $this->printResults($summary['results'], max(0, $summary['due'] - count($summary['results'])));
    }

    $candidates = array_keys(array_filter(
      $this->detachedParagraphs->report($ids),
      static fn (array $row): bool => $row['status'] === DetachedParagraphs::DETACHED,
    ));
    // Ids that were asked for by number but are not detached go through as
    // well, so that the result table says why each one was skipped.
    $targets = $ids ?? $candidates;
    $batch = array_slice($targets, 0, $limit);

    if ($batch === []) {
      $this->logger()->notice('Nothing to delete.');
      return self::EXIT_SUCCESS;
    }
    if (!$this->io()->confirm(sprintf('Delete %d of %d paragraphs (%s)? This cannot be undone.', count($batch), count($targets), implode(', ', $batch)), FALSE)) {
      return self::EXIT_FAILURE;
    }

    return $this->printResults($this->detachedParagraphs->delete($batch), count($targets) - count($batch));
  }

  /**
   * Prints one row per paragraph and returns the exit code.
   *
   * @param array<int, array{id: int, type: string, result: string, detail: string}> $results
   *   Results from the service.
   * @param int $remaining
   *   Paragraphs left for another run.
   */
  private function printResults(array $results, int $remaining): int {
    $this->io()->table(['Id', 'Type', 'Result', 'Detail'], array_map('array_values', $results));

    $counts = array_count_values(array_column($results, 'result')) + ['deleted' => 0, 'skipped' => 0, 'failed' => 0];
    $this->logger()->notice(sprintf(
      '%d deleted, %d skipped, %d failed.%s',
      $counts['deleted'],
      $counts['skipped'],
      $counts['failed'],
      $remaining > 0 ? sprintf(' %d left for another run.', $remaining) : '',
    ));

    return $counts['failed'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Parses a comma-separated id list.
   *
   * @return int[]|null
   *   The ids, or NULL when the option was not given.
   */
  private function parseIds(mixed $value): ?array {
    if (!is_string($value) || trim($value) === '') {
      return NULL;
    }

    $ids = [];
    foreach (explode(',', $value) as $part) {
      $part = trim($part);
      if ($part !== '' && ctype_digit($part)) {
        $ids[] = (int) $part;
      }
    }

    return array_values(array_unique($ids));
  }

}
