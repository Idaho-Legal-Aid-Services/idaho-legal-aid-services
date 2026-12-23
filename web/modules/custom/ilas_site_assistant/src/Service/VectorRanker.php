<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * The arithmetic of the local vector store, with no storage of its own.
 *
 * Vectors are kept as packed 32-bit floats, scaled to length 1, so the cosine
 * similarity of two of them is their dot product.
 */
final class VectorRanker {

  /**
   * Packs a vector for storage, scaled to length 1.
   *
   * @param array $vector
   *   The numbers of the vector.
   *
   * @return string
   *   Little-endian 32-bit floats, four bytes per number. Empty when the
   *   vector is empty, holds a non-number, or has no length.
   */
  public static function pack(array $vector): string {
    $values = [];
    $sum = 0.0;
    foreach ($vector as $value) {
      if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
        return '';
      }
      $value = (float) $value;
      $values[] = $value;
      $sum += $value * $value;
    }
    if ($values === [] || $sum <= 0.0 || !is_finite($sum)) {
      return '';
    }
    $length = sqrt($sum);
    foreach ($values as $index => $value) {
      $values[$index] = $value / $length;
    }
    return pack('g*', ...$values);
  }

  /**
   * Returns the numbers of a packed vector, keyed from 1.
   *
   * @param string $packed
   *   A vector as returned by pack().
   *
   * @return array<int, float>
   *   The numbers, or an empty array when the bytes are not a whole vector.
   */
  public static function unpack(string $packed): array {
    if ($packed === '' || strlen($packed) % 4 !== 0) {
      return [];
    }
    $values = unpack('g*', $packed);
    return is_array($values) ? $values : [];
  }

  /**
   * Returns the cosine similarity of two packed vectors.
   *
   * @param array<int, float> $question
   *   The unpacked question vector.
   * @param string $packed
   *   A stored vector.
   *
   * @return float|null
   *   The similarity, or NULL when the two do not have the same size.
   */
  public static function similarity(array $question, string $packed): ?float {
    $stored = self::unpack($packed);
    if ($stored === [] || count($stored) !== count($question)) {
      return NULL;
    }
    $sum = 0.0;
    foreach ($stored as $index => $value) {
      $sum += $value * $question[$index];
    }
    return $sum;
  }

  /**
   * Orders scored rows best first; equal scores are ordered by id.
   *
   * @param array<string, float> $scores
   *   Scores keyed by row id.
   *
   * @return array<string, float>
   *   The same scores, best first.
   */
  public static function rank(array $scores): array {
    uksort($scores, static function ($a, $b) use ($scores): int {
      return [$scores[$b], (string) $a] <=> [$scores[$a], (string) $b];
    });
    return $scores;
  }

  /**
   * Says whether a row's metadata passes a filter.
   *
   * @param array $metadata
   *   The metadata stored with a row.
   * @param array $filter
   *   Either a group, ['conjunction' => 'AND'|'OR', 'conditions' => [...]],
   *   or one condition, ['field' => ..., 'operator' => ..., 'value' => ...].
   *   An empty filter passes every row.
   *
   * @return bool
   *   TRUE when the row passes.
   */
  public static function matches(array $metadata, array $filter): bool {
    if ($filter === []) {
      return TRUE;
    }
    if (isset($filter['conditions'])) {
      $any = ($filter['conjunction'] ?? 'AND') === 'OR';
      if ($filter['conditions'] === []) {
        return TRUE;
      }
      foreach ($filter['conditions'] as $condition) {
        $passes = self::matches($metadata, (array) $condition);
        if ($any && $passes) {
          return TRUE;
        }
        if (!$any && !$passes) {
          return FALSE;
        }
      }
      return !$any;
    }

    $field = (string) ($filter['field'] ?? '');
    $operator = (string) ($filter['operator'] ?? '=');
    $wanted = $filter['value'] ?? NULL;
    $has_value = array_key_exists($field, $metadata) && $metadata[$field] !== NULL;
    $stored = $has_value ? $metadata[$field] : NULL;
    $stored_list = is_array($stored) ? array_values($stored) : ($has_value ? [$stored] : []);
    $wanted_list = is_array($wanted) ? array_values($wanted) : [$wanted];

    switch ($operator) {
      case '=':
      case 'IN':
        return self::overlap($stored_list, $wanted_list);

      case '<>':
      case '!=':
      case 'NOT IN':
        return !self::overlap($stored_list, $wanted_list);

      case '>':
      case '>=':
      case '<':
      case '<=':
        if (!$has_value || is_array($stored) || is_array($wanted) || !is_numeric($stored) || !is_numeric($wanted)) {
          return FALSE;
        }
        $left = (float) $stored;
        $right = (float) $wanted;
        if ($operator === '>') {
          return $left > $right;
        }
        if ($operator === '>=') {
          return $left >= $right;
        }
        return $operator === '<' ? $left < $right : $left <= $right;
    }
    // An operator this store does not know filters nothing out, which is what
    // the Pinecone provider did with one.
    return TRUE;
  }

  /**
   * Says whether two lists share a value, comparing numbers as numbers.
   */
  private static function overlap(array $stored, array $wanted): bool {
    foreach ($stored as $left) {
      foreach ($wanted as $right) {
        if (self::same($left, $right)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Compares two scalar values the way stored metadata needs.
   */
  private static function same(mixed $left, mixed $right): bool {
    if (is_bool($left) || is_bool($right)) {
      return (bool) $left === (bool) $right;
    }
    if (is_numeric($left) && is_numeric($right)) {
      return (float) $left === (float) $right;
    }
    if (!is_scalar($left) || !is_scalar($right)) {
      return FALSE;
    }
    return (string) $left === (string) $right;
  }

}
