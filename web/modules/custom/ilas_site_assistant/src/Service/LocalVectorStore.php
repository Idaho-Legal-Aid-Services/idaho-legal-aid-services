<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Database\Connection;

/**
 * Keeps the assistant's search vectors in the site's own database.
 *
 * Each collection holds a few hundred to a few thousand rows, so a search
 * reads every vector of the collection and compares it with the question in
 * PHP. That returns the exact nearest matches, needs no outside service and
 * has no monthly allowance to run out.
 */
class LocalVectorStore {

  /**
   * The table the vectors are kept in.
   */
  public const TABLE = 'ilas_assistant_vector';

  /**
   * Rankings worked out earlier in this request, keyed by search.
   *
   * The search backend asks again with a larger count when its own filtering
   * leaves it short. Those repeats reuse the ranking instead of reading the
   * collection again.
   *
   * @var array<string, array<string, float>>
   */
  protected array $rankings = [];

  /**
   * Constructs the store.
   */
  public function __construct(protected Connection $database) {}

  /**
   * Says whether the table exists.
   */
  public function isReady(): bool {
    return $this->database->schema()->tableExists(self::TABLE);
  }

  /**
   * Adds a vector, or replaces the one with the same id.
   *
   * @param string $collection
   *   The collection.
   * @param string $id
   *   The id of the row, one per chunk of an item.
   * @param string $entity_id
   *   The Search API id of the item the chunk belongs to.
   * @param array $vector
   *   The numbers of the vector.
   * @param array $metadata
   *   What to return with the row when it matches.
   *
   * @return bool
   *   FALSE when the vector is unusable and nothing was stored.
   */
  public function upsert(string $collection, string $id, string $entity_id, array $vector, array $metadata): bool {
    $packed = VectorRanker::pack($vector);
    if ($packed === '' || $collection === '' || $id === '') {
      return FALSE;
    }
    $this->database->merge(self::TABLE)
      ->keys(['collection' => $collection, 'id' => $id])
      ->fields([
        'entity_id' => $entity_id,
        'dimensions' => intdiv(strlen($packed), 4),
        'vector' => $packed,
        'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
      ])
      ->execute();
    $this->rankings = [];
    return TRUE;
  }

  /**
   * Returns the row ids stored for the given items.
   *
   * @param string $collection
   *   The collection.
   * @param array $entity_ids
   *   Search API item ids.
   *
   * @return string[]
   *   The ids of every chunk of those items.
   */
  public function idsOfEntities(string $collection, array $entity_ids): array {
    $entity_ids = array_values(array_filter(array_map('strval', $entity_ids), static fn (string $id): bool => $id !== ''));
    if ($entity_ids === []) {
      return [];
    }
    $ids = [];
    foreach (array_chunk($entity_ids, 500) as $chunk) {
      $found = $this->database->select(self::TABLE, 'v')
        ->fields('v', ['id'])
        ->condition('collection', $collection)
        ->condition('entity_id', $chunk, 'IN')
        ->execute()
        ->fetchCol();
      $ids = array_merge($ids, $found);
    }
    return array_values(array_unique($ids));
  }

  /**
   * Deletes rows by id.
   */
  public function deleteIds(string $collection, array $ids): void {
    $ids = array_values(array_filter(array_map('strval', $ids), static fn (string $id): bool => $id !== ''));
    foreach (array_chunk($ids, 500) as $chunk) {
      $this->database->delete(self::TABLE)
        ->condition('collection', $collection)
        ->condition('id', $chunk, 'IN')
        ->execute();
    }
    $this->rankings = [];
  }

  /**
   * Deletes every row of a collection.
   */
  public function deleteCollection(string $collection): void {
    $this->database->delete(self::TABLE)
      ->condition('collection', $collection)
      ->execute();
    $this->rankings = [];
  }

  /**
   * Counts the rows of a collection.
   */
  public function count(string $collection): int {
    return (int) $this->database->select(self::TABLE, 'v')
      ->condition('collection', $collection)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Lists the collections that hold at least one row.
   *
   * @return string[]
   *   Collection names.
   */
  public function collections(): array {
    return $this->database->select(self::TABLE, 'v')
      ->fields('v', ['collection'])
      ->distinct()
      ->orderBy('collection')
      ->execute()
      ->fetchCol();
  }

  /**
   * Returns the rows nearest to a question vector, best first.
   *
   * @param string $collection
   *   The collection.
   * @param array $vector
   *   The question vector.
   * @param array $filter
   *   A filter as VectorRanker::matches() takes it; empty for none.
   * @param int $limit
   *   The most rows to return.
   * @param int $offset
   *   How many of the best rows to leave out first.
   *
   * @return array<int, array{id: string, score: float, metadata: array}>
   *   The matching rows.
   */
  public function search(string $collection, array $vector, array $filter, int $limit, int $offset = 0): array {
    if ($limit <= 0) {
      return [];
    }
    $packed = VectorRanker::pack($vector);
    if ($packed === '') {
      return [];
    }
    $key = hash('sha256', $collection . "\0" . $packed . "\0" . serialize($filter));
    if (!isset($this->rankings[$key])) {
      $this->rankings[$key] = $this->rankCollection($collection, $packed, $filter);
    }
    $wanted = array_slice($this->rankings[$key], max(0, $offset), $limit, TRUE);
    if ($wanted === []) {
      return [];
    }

    $metadata = $this->database->select(self::TABLE, 'v')
      ->fields('v', ['id', 'metadata'])
      ->condition('collection', $collection)
      ->condition('id', array_map('strval', array_keys($wanted)), 'IN')
      ->execute()
      ->fetchAllKeyed();

    $rows = [];
    foreach ($wanted as $id => $score) {
      $id = (string) $id;
      $rows[] = [
        'id' => $id,
        'score' => $score,
        'metadata' => $this->decode($metadata[$id] ?? NULL),
      ];
    }
    return $rows;
  }

  /**
   * Scores every row of a collection against a question, best first.
   *
   * @return array<string, float>
   *   Scores keyed by row id.
   */
  protected function rankCollection(string $collection, string $packed_question, array $filter): array {
    $question = VectorRanker::unpack($packed_question);
    $fields = $filter === [] ? ['id', 'vector'] : ['id', 'vector', 'metadata'];
    $result = $this->database->select(self::TABLE, 'v')
      ->fields('v', $fields)
      ->condition('collection', $collection)
      ->condition('dimensions', count($question))
      ->execute();

    $scores = [];
    foreach ($result as $row) {
      if ($filter !== [] && !VectorRanker::matches($this->decode($row->metadata ?? NULL), $filter)) {
        continue;
      }
      $stored = is_resource($row->vector) ? (string) stream_get_contents($row->vector) : (string) $row->vector;
      $score = VectorRanker::similarity($question, $stored);
      if ($score !== NULL) {
        $scores[(string) $row->id] = $score;
      }
    }
    return VectorRanker::rank($scores);
  }

  /**
   * Decodes stored metadata.
   */
  protected function decode(mixed $json): array {
    if (is_resource($json)) {
      $json = stream_get_contents($json);
    }
    if (!is_string($json) || $json === '') {
      return [];
    }
    $decoded = json_decode($json, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

}
