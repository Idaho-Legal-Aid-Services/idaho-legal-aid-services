<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\VectorRanker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks the arithmetic and the filters of the local vector store.
 */
#[CoversClass(VectorRanker::class)]
#[Group('ilas_site_assistant')]
final class VectorRankerTest extends TestCase {

  /**
   * A packed vector has length 1 and four bytes per number.
   */
  public function testPackScalesToUnitLength(): void {
    $packed = VectorRanker::pack([3, 4]);
    $this->assertSame(8, strlen($packed));
    $values = VectorRanker::unpack($packed);
    $this->assertEqualsWithDelta(0.6, $values[1], 1e-6);
    $this->assertEqualsWithDelta(0.8, $values[2], 1e-6);
  }

  /**
   * Vectors that cannot be compared are refused, not stored as zeros.
   */
  public function testUnusableVectorsPackToNothing(): void {
    $this->assertSame('', VectorRanker::pack([]));
    $this->assertSame('', VectorRanker::pack([0, 0, 0]));
    $this->assertSame('', VectorRanker::pack([1, 'two', 3]));
    $this->assertSame('', VectorRanker::pack([1, NULL]));
    $this->assertSame([], VectorRanker::unpack('abc'));
  }

  /**
   * The similarity is the cosine, whatever the length of the inputs.
   */
  public function testSimilarityIsTheCosine(): void {
    $question = VectorRanker::unpack(VectorRanker::pack([1, 0]));
    $this->assertEqualsWithDelta(1.0, VectorRanker::similarity($question, VectorRanker::pack([250, 0])), 1e-6);
    $this->assertEqualsWithDelta(0.0, VectorRanker::similarity($question, VectorRanker::pack([0, 7])), 1e-6);
    $this->assertEqualsWithDelta(-1.0, VectorRanker::similarity($question, VectorRanker::pack([-2, 0])), 1e-6);
    $this->assertEqualsWithDelta(M_SQRT1_2, VectorRanker::similarity($question, VectorRanker::pack([5, 5])), 1e-6);
  }

  /**
   * A vector of another size is not compared at all.
   */
  public function testSimilarityRefusesAnotherSize(): void {
    $question = VectorRanker::unpack(VectorRanker::pack([1, 0]));
    $this->assertNull(VectorRanker::similarity($question, VectorRanker::pack([1, 0, 0])));
    $this->assertNull(VectorRanker::similarity($question, ''));
  }

  /**
   * The best score comes first and equal scores keep a fixed order.
   */
  public function testRankIsBestFirstAndStable(): void {
    $ranked = VectorRanker::rank(['b' => 0.5, 'd' => 0.9, 'a' => 0.5, 'c' => 0.1]);
    $this->assertSame(['d', 'a', 'b', 'c'], array_keys($ranked));
    $this->assertSame(0.9, $ranked['d']);
  }

  /**
   * Filters behave as the assistant's searches need them to.
   */
  #[DataProvider('filterCases')]
  public function testMatches(array $metadata, array $filter, bool $expected): void {
    $this->assertSame($expected, VectorRanker::matches($metadata, $filter));
  }

  /**
   * Cases for testMatches().
   */
  public static function filterCases(): array {
    $faq = ['paragraph_type' => 'faq_item', 'host_nid' => 42, 'field_topics' => ['12', '15']];
    $condition = static fn (string $field, string $operator, mixed $value): array => [
      'field' => $field,
      'operator' => $operator,
      'value' => $value,
    ];
    return [
      'no filter' => [$faq, [], TRUE],
      'empty group' => [$faq, ['conjunction' => 'AND', 'conditions' => []], TRUE],
      'equal string' => [$faq, $condition('paragraph_type', '=', 'faq_item'), TRUE],
      'unequal string' => [$faq, $condition('paragraph_type', '=', 'accordion_item'), FALSE],
      'number stored, text asked' => [$faq, $condition('host_nid', '=', '42'), TRUE],
      'not equal' => [$faq, $condition('paragraph_type', '<>', 'accordion_item'), TRUE],
      'not equal, same' => [$faq, $condition('paragraph_type', '!=', 'faq_item'), FALSE],
      'in list' => [$faq, $condition('paragraph_type', 'IN', ['x', 'faq_item']), TRUE],
      'not in list' => [$faq, $condition('paragraph_type', 'NOT IN', ['x', 'faq_item']), FALSE],
      'many values, one asked' => [$faq, $condition('field_topics', '=', 15), TRUE],
      'many values, none shared' => [$faq, $condition('field_topics', 'IN', ['1', '2']), FALSE],
      'missing field, equal' => [$faq, $condition('kind', '=', 'pdf'), FALSE],
      'missing field, not equal' => [$faq, $condition('kind', '<>', 'pdf'), TRUE],
      'greater' => [$faq, $condition('host_nid', '>', 41), TRUE],
      'greater or equal, not' => [$faq, $condition('host_nid', '>=', 43), FALSE],
      'less, text stored' => [$faq, $condition('paragraph_type', '<', 5), FALSE],
      'and group' => [
        $faq,
        [
          'conjunction' => 'AND',
          'conditions' => [
            $condition('paragraph_type', '=', 'faq_item'),
            $condition('host_nid', '=', 7),
          ],
        ],
        FALSE,
      ],
      'or group' => [
        $faq,
        [
          'conjunction' => 'OR',
          'conditions' => [
            $condition('paragraph_type', '=', 'accordion_item'),
            $condition('host_nid', '=', 42),
          ],
        ],
        TRUE,
      ],
      'nested group' => [
        $faq,
        [
          'conjunction' => 'AND',
          'conditions' => [
            $condition('host_nid', '=', 42),
            [
              'conjunction' => 'OR',
              'conditions' => [
                $condition('paragraph_type', '=', 'accordion_item'),
                $condition('paragraph_type', '=', 'nothing'),
              ],
            ],
          ],
        ],
        FALSE,
      ],
    ];
  }

}
