<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\Utility;
use Psr\Log\LoggerInterface;

/**
 * Finds indexed items whose vectors are missing and has them indexed again.
 *
 * When an embedding request fails or times out while an item is being
 * indexed, AI Search logs "Failed to embed chunk", skips that chunk and still
 * marks the item as indexed. The item is then missing from vector search, in
 * part or whole, until someone edits it. This compares what the tracker says
 * was indexed with what is stored, and marks the short items as changed so
 * the next indexing run does them again.
 */
class VectorChunkAudit {

  /**
   * State key: how often each short item has been queued again.
   */
  public const STATE_ATTEMPTS = 'ilas_site_assistant.vector_chunk_audit.attempts';

  /**
   * An item is queued again this many times before it is left alone.
   *
   * An item that never embeds (rather than one that met a timeout) would
   * otherwise cost embedding requests on every cron run for ever.
   */
  public const MAX_ATTEMPTS = 5;

  /**
   * Constructs the audit.
   */
  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RetrievalConfigurationService $retrievalConfiguration,
    protected StateInterface $state,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Lists the vector indexes the assistant uses.
   *
   * @return string[]
   *   Search API index ids.
   */
  public function managedIndexIds(): array {
    return array_values(array_unique(array_filter([
      $this->retrievalConfiguration->getFaqVectorIndexId(),
      $this->retrievalConfiguration->getResourceVectorIndexId(),
      $this->retrievalConfiguration->getPassageVectorIndexId(),
    ])));
  }

  /**
   * Lists the items of an index that have fewer vectors than chunks.
   *
   * Only items the tracker counts as indexed are looked at; an item still
   * being indexed in slices is short on purpose.
   *
   * @param string $index_id
   *   The Search API index id.
   * @param int $limit
   *   The most items to return.
   *
   * @return array<int, array{item_id: string, expected: int|null, stored: int}>
   *   The short items. Empty when the index does not keep its vectors in the
   *   site database, where there is nothing to compare with.
   */
  public function shortItems(string $index_id, int $limit = 200): array {
    $collection = $this->localCollection($index_id);
    if ($collection === NULL || !$this->tablesExist()) {
      return [];
    }

    $query = $this->database->select('search_api_item', 'sai');
    $query->leftJoin(LocalVectorStore::TABLE, 'v', 'v.entity_id = sai.item_id AND v.collection = :collection', [
      ':collection' => $collection,
    ]);
    $query->fields('sai', ['item_id', 'total_chunks']);
    $query->addExpression('COUNT(v.id)', 'stored');
    $query->condition('sai.index_id', $index_id);
    // 0 is TrackerPluginBase::STATUS_INDEXED.
    $query->condition('sai.status', 0);
    $query->groupBy('sai.item_id');
    $query->groupBy('sai.total_chunks');
    // An item whose text makes no chunk at all (total 0) is complete with no
    // vectors. An item with no recorded total should have at least one.
    $query->having('(sai.total_chunks IS NOT NULL AND COUNT(v.id) < sai.total_chunks) OR (sai.total_chunks IS NULL AND COUNT(v.id) = 0)');
    $query->orderBy('sai.item_id');
    $query->range(0, max(1, $limit));

    $items = [];
    foreach ($query->execute() as $row) {
      $items[] = [
        'item_id' => (string) $row->item_id,
        'expected' => $row->total_chunks === NULL ? NULL : (int) $row->total_chunks,
        'stored' => (int) $row->stored,
      ];
    }
    return $items;
  }

  /**
   * Marks the short items of an index as changed, so they are indexed again.
   *
   * @param string $index_id
   *   The Search API index id.
   * @param int $limit
   *   The most items to queue in one call.
   *
   * @return array{index_id: string, short: int, requeued: int, given_up: int}
   *   What was found and done.
   */
  public function requeue(string $index_id, int $limit = 50): array {
    $report = ['index_id' => $index_id, 'short' => 0, 'requeued' => 0, 'given_up' => 0];
    $short = $this->shortItems($index_id, $limit);
    $attempts = $this->attempts();
    $prefix = $index_id . '|';

    // Forget items that are whole again.
    $still_short = array_flip(array_map(static fn (array $item): string => $prefix . $item['item_id'], $short));
    foreach (array_keys($attempts) as $key) {
      if (str_starts_with((string) $key, $prefix) && !isset($still_short[$key])) {
        unset($attempts[$key]);
      }
    }

    $report['short'] = count($short);
    if ($short === []) {
      $this->state->set(self::STATE_ATTEMPTS, $attempts);
      return $report;
    }

    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface || !$index->status()) {
      $this->state->set(self::STATE_ATTEMPTS, $attempts);
      return $report;
    }

    $by_datasource = [];
    foreach ($short as $item) {
      $key = $prefix . $item['item_id'];
      $tried = (int) ($attempts[$key] ?? 0);
      if ($tried >= self::MAX_ATTEMPTS) {
        $report['given_up']++;
        continue;
      }
      [$datasource_id, $raw_id] = Utility::splitCombinedId($item['item_id']);
      if ($datasource_id === NULL || $raw_id === '') {
        continue;
      }
      $attempts[$key] = $tried + 1;
      $by_datasource[$datasource_id][] = $raw_id;
      if ($attempts[$key] === self::MAX_ATTEMPTS) {
        $this->logger->error('Vector index @index: item @item is still short of vectors (@stored of @expected) and is being queued for the last time.', [
          '@index' => $index_id,
          '@item' => $item['item_id'],
          '@stored' => $item['stored'],
          '@expected' => $item['expected'] ?? 'unknown',
        ]);
      }
    }

    foreach ($by_datasource as $datasource_id => $raw_ids) {
      $index->trackItemsUpdated($datasource_id, $raw_ids);
      $report['requeued'] += count($raw_ids);
    }
    $this->state->set(self::STATE_ATTEMPTS, $attempts);

    if ($report['requeued'] > 0) {
      $this->logger->warning('Vector index @index: @count indexed item(s) had fewer vectors than chunks and were queued for indexing again.', [
        '@index' => $index_id,
        '@count' => $report['requeued'],
      ]);
    }
    return $report;
  }

  /**
   * Runs requeue() for every vector index the assistant uses.
   *
   * @return array<string, array{index_id: string, short: int, requeued: int, given_up: int}>
   *   The report of each index, keyed by index id.
   */
  public function requeueAll(int $limit = 50): array {
    $reports = [];
    foreach ($this->managedIndexIds() as $index_id) {
      $reports[$index_id] = $this->requeue($index_id, $limit);
    }
    return $reports;
  }

  /**
   * Returns the collection of an index kept in the site database.
   *
   * @return string|null
   *   The collection name, or NULL when the index is missing or keeps its
   *   vectors somewhere else.
   */
  protected function localCollection(string $index_id): ?string {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface) {
      return NULL;
    }
    $server = $index->getServerInstanceIfAvailable();
    if ($server === NULL) {
      return NULL;
    }
    $backend = $server->getBackendConfig();
    if (($backend['database'] ?? '') !== 'ilas_local') {
      return NULL;
    }
    $collection = (string) ($backend['database_settings']['collection'] ?? '');
    return $collection === '' ? NULL : $collection;
  }

  /**
   * Says whether both tables the comparison reads exist.
   */
  protected function tablesExist(): bool {
    $schema = $this->database->schema();
    return $schema->tableExists('search_api_item')
      && $schema->tableExists(LocalVectorStore::TABLE)
      && $schema->fieldExists('search_api_item', 'total_chunks');
  }

  /**
   * Returns the recorded attempts.
   *
   * @return array<string, int>
   *   Attempts keyed by "<index id>|<item id>".
   */
  protected function attempts(): array {
    $attempts = $this->state->get(self::STATE_ATTEMPTS, []);
    return is_array($attempts) ? $attempts : [];
  }

}
