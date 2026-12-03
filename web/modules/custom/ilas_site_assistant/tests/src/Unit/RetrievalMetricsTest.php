<?php

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\RetrievalMetrics;
use Drupal\ilas_site_assistant\Service\SourceEligibility;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Checks retrieval scoring arithmetic against hand-computed values.
 */
#[Group('ilas_site_assistant')]
class RetrievalMetricsTest extends TestCase {

  /**
   * Builds a candidate the way RetrievalProbe normalises one.
   */
  private static function candidate(string $uuid, string $path, string $anchor = '', array $extra = []): array {
    return $extra + [
      'uuid' => $uuid,
      'path' => $path,
      'anchor' => $anchor,
      'url' => $path . ($anchor === '' ? '' : '#' . $anchor),
      'title' => $uuid,
      'text' => '',
      'eligibility' => SourceEligibility::ELIGIBLE,
      'freshness_status' => 'fresh',
    ];
  }

  /**
   * A label matches by UUID, or by page and anchor, or by page alone.
   */
  public function testLabelMatchingRules(): void {
    $item = self::candidate('item-1', '/resources/evictions', 'three-day-notice');

    $this->assertTrue(RetrievalMetrics::matchesLabel($item, ['uuid' => 'item-1']));
    $this->assertFalse(RetrievalMetrics::matchesLabel($item, ['uuid' => 'item-2']));
    $this->assertTrue(
      RetrievalMetrics::matchesLabel($item, ['uuid' => 'recreated', 'path' => '/resources/evictions', 'anchor' => 'three-day-notice']),
      'A re-created item keeps matching its label through page and anchor.',
    );
    $this->assertFalse(RetrievalMetrics::matchesLabel($item, ['path' => '/resources/evictions', 'anchor' => 'other-item']));
    $this->assertTrue(RetrievalMetrics::matchesLabel($item, ['path' => '/Resources/Evictions/']), 'A page label matches any item on the page.');
    $this->assertFalse(RetrievalMetrics::matchesLabel($item, ['path' => '/resources/divorce']));
    $this->assertFalse(
      RetrievalMetrics::matchesLabel($item, ['uuid' => 'item-2', 'path' => '/resources/evictions']),
      'An item label must not match every other item on its page.',
    );
  }

  /**
   * Each label is credited once, to the first candidate that matches it.
   */
  public function testEachLabelIsCreditedOnce(): void {
    $labels = [
      ['grade' => 2, 'uuid' => 'answer'],
      ['grade' => 1, 'path' => '/resources/evictions'],
    ];
    $candidates = [
      self::candidate('sibling', '/resources/evictions', 'a'),
      self::candidate('answer', '/resources/evictions', 'b'),
      self::candidate('answer', '/resources/evictions', 'b'),
      self::candidate('other', '/resources/divorce', 'c'),
    ];

    $this->assertSame(
      [
        ['gain' => 1, 'label' => 1],
        ['gain' => 2, 'label' => 0],
        ['gain' => 0, 'label' => NULL],
        ['gain' => 0, 'label' => NULL],
      ],
      RetrievalMetrics::gains($candidates, $labels),
    );
  }

  /**
   * Success, recall and reciprocal rank at fixed cut-offs.
   */
  public function testSuccessRecallAndReciprocalRank(): void {
    $gains = [0, 0, 2, 1, 0];

    $this->assertSame(0.0, RetrievalMetrics::successAtK($gains, 2));
    $this->assertSame(1.0, RetrievalMetrics::successAtK($gains, 3));
    $this->assertSame(0.5, RetrievalMetrics::recallAtK($gains, 2, 3));
    $this->assertSame(1.0, RetrievalMetrics::recallAtK($gains, 2, 5));
    $this->assertSame(0.0, RetrievalMetrics::recallAtK($gains, 0, 5));
    $this->assertEqualsWithDelta(1 / 3, RetrievalMetrics::reciprocalRank($gains), 1e-9);
    $this->assertSame(0.0, RetrievalMetrics::reciprocalRank($gains, 2));
    $this->assertSame(0.0, RetrievalMetrics::reciprocalRank([]));
  }

  /**
   * The ideal ranking for nDCG comes from the labels, not the results.
   */
  public function testNdcgUsesTheLabelledIdeal(): void {
    $grades = [2, 1];
    // Ideal DCG: (2^2 - 1)/log2(2) + (2^1 - 1)/log2(3) = 3 + 0.63093.
    $ideal = 3 + 1 / log(3, 2);

    $this->assertEqualsWithDelta(1.0, RetrievalMetrics::ndcgAtK([2, 1, 0], $grades, 5), 1e-9);
    // Only the lower-graded source found, at rank 1: 1 / ideal, never 1.0.
    $this->assertEqualsWithDelta(1 / $ideal, RetrievalMetrics::ndcgAtK([1, 0, 0], $grades, 5), 1e-9);
    // Best source at rank 3: 3/log2(4) = 1.5.
    $this->assertEqualsWithDelta(1.5 / $ideal, RetrievalMetrics::ndcgAtK([0, 0, 2], $grades, 5), 1e-9);
    $this->assertSame(0.0, RetrievalMetrics::ndcgAtK([0, 0, 2], $grades, 2));
    $this->assertSame(0.0, RetrievalMetrics::ndcgAtK([2], [], 5));
  }

  /**
   * Answer terms: every group must be met by one of its alternatives.
   */
  public function testAnswerTermGroups(): void {
    $text = "The landlord must return the deposit within\n 21 days.";

    $this->assertTrue(RetrievalMetrics::containsAnswerTerms($text, [['21 days', 'twenty-one days'], ['Deposit']]));
    $this->assertFalse(RetrievalMetrics::containsAnswerTerms($text, [['21 days'], ['small claims']]));
    $this->assertFalse(RetrievalMetrics::containsAnswerTerms($text, []));
  }

  /**
   * Repeated URLs and translation-style copies count as duplicates.
   */
  public function testDuplicateRate(): void {
    $candidates = [
      self::candidate('a', '/p', 'x', ['title' => 'Security Deposits', 'text' => 'Your landlord has 21 days']),
      self::candidate('b', '/p', 'x', ['title' => 'Other', 'text' => 'Different']),
      self::candidate('c', '/q', 'y', ['title' => 'security deposits', 'text' => 'Your  landlord has 21 days']),
      self::candidate('d', '/r', 'z', ['title' => 'Evictions', 'text' => 'Three-day notice']),
    ];

    $this->assertSame(0.5, RetrievalMetrics::duplicateRateAtK($candidates, 4));
    $this->assertSame(0.5, RetrievalMetrics::duplicateRateAtK($candidates, 2));
    $this->assertSame(0.0, RetrievalMetrics::duplicateRateAtK([], 3));
  }

  /**
   * A labelled query gets relevance, answer and hygiene scores.
   */
  public function testScoreQuery(): void {
    $query = [
      'relevant' => [
        ['grade' => 2, 'uuid' => 'answer', 'answer_terms' => [['21 days']]],
        ['grade' => 1, 'path' => '/resources/renter-resources'],
      ],
    ];
    $candidates = [
      self::candidate('job', '/careers', 'paralegal', ['eligibility' => SourceEligibility::JOB_POSTING, 'freshness_status' => 'stale']),
      self::candidate('answer', '/resources/renter-resources', 'security-deposits', ['text' => 'Returned within 21 days.']),
      self::candidate('sibling', '/resources/renter-resources', 'repairs'),
    ];

    $scores = RetrievalMetrics::scoreQuery($query, $candidates);

    $this->assertSame(3, $scores['result_count']);
    $this->assertSame(0.0, $scores['zero_result']);
    $this->assertSame(0.0, $scores['success@1']);
    $this->assertSame(1.0, $scores['success@3']);
    $this->assertSame(1.0, $scores['recall@3']);
    $this->assertSame(0.5, $scores['mrr@10']);
    $this->assertSame(1.0, $scores['answer_in_passage@3']);
    $this->assertSame(1, $scores['excluded_sources@3']);
    $this->assertSame(1.0, $scores['eligible_success@3']);
    $this->assertEqualsWithDelta(1 / 3, $scores['stale_rate@3'], 1e-9);
    $this->assertSame(0.0, $scores['duplicate_rate@3']);
  }

  /**
   * A translation copy earns credit by link but not as an eligible source.
   */
  public function testCopyCountsAsALinkHitButNotAnEligibleHit(): void {
    $query = ['relevant' => [['grade' => 2, 'uuid' => 'current', 'path' => '/resources/evictions', 'anchor' => 'notice']]];
    $copy = self::candidate('copy', '/resources/evictions', 'notice', ['eligibility' => SourceEligibility::TRANSLATION_CLONE]);
    $current = self::candidate('current', '/resources/evictions', 'notice');

    $only_copy = RetrievalMetrics::scoreQuery($query, [$copy]);
    $this->assertSame(1.0, $only_copy['success@1']);
    $this->assertSame(0.0, $only_copy['eligible_success@1']);
    $this->assertSame(0.0, $only_copy['eligible_success@3']);

    $copy_then_current = RetrievalMetrics::scoreQuery($query, [$copy, $current]);
    $this->assertSame(0.0, $copy_then_current['eligible_success@1'], 'The copy keeps its rank.');
    $this->assertSame(1.0, $copy_then_current['eligible_success@3']);
  }

  /**
   * Queries without a labelled source report hygiene scores only.
   */
  public function testScoreQueryWithoutLabels(): void {
    $scores = RetrievalMetrics::scoreQuery(['relevant' => []], []);

    $this->assertSame(1.0, $scores['zero_result']);
    $this->assertNull($scores['success@3']);
    $this->assertNull($scores['ndcg@5']);
    $this->assertNull($scores['answer_in_passage@3']);
  }

  /**
   * Groups come from the query's style, expectation and label titles.
   */
  public function testGroupsAreDerivedFromTheLabels(): void {
    $deposit_label = ['grade' => 2, 'title' => 'Security Deposits', 'path' => '/resources/renter-resources', 'anchor' => 'security-deposits'];

    $this->assertSame(
      ['conversational', 'title_match'],
      RetrievalMetrics::groupsFor(['query' => 'Can my landlord keep my deposit?', 'style' => 'conversational', 'expect' => 'answer', 'relevant' => [$deposit_label]]),
    );
    $this->assertSame(
      ['conversational', 'body_only'],
      RetrievalMetrics::groupsFor(['query' => 'How long until I get my money back after moving out?', 'style' => 'conversational', 'expect' => 'answer', 'relevant' => [$deposit_label]]),
      'Common words such as "how", "get" and "out" do not count as a title match.',
    );
    $this->assertSame(
      ['keyword', 'title_match'],
      RetrievalMetrics::groupsFor(['query' => 'evicted', 'style' => 'keyword', 'expect' => 'answer', 'relevant' => [['grade' => 2, 'title' => 'Eviction Notices', 'path' => '/resources/housing']]]),
      'Word families match through a shared five-letter prefix.',
    );
    $this->assertSame(
      ['keyword', 'title_match'],
      RetrievalMetrics::groupsFor(['query' => 'renter rights', 'style' => 'keyword', 'expect' => 'answer', 'relevant' => [['grade' => 2, 'title' => 'Repairs', 'path' => '/resources/renter-resources']]]),
      'Words in the page path count as title words.',
    );
    $this->assertSame(
      ['spanish', 'no_answer'],
      RetrievalMetrics::groupsFor(['query' => 'ley de otro estado', 'style' => 'spanish', 'expect' => 'no_answer', 'relevant' => []]),
    );
    $this->assertSame(
      ['keyword', 'pdf_only'],
      RetrievalMetrics::groupsFor(['query' => 'ssi overpayment waiver', 'style' => 'keyword', 'expect' => 'pdf_only', 'relevant' => [['grade' => 1, 'title' => 'Social Security', 'path' => '/resources/social-security']]]),
    );
  }

  /**
   * Aggregation averages per group and skips NULL scores.
   */
  public function testAggregateByGroup(): void {
    $rows = [
      ['groups' => ['body_only'], 'scores' => ['success@3' => 1.0, 'answer_in_passage@3' => NULL]],
      ['groups' => ['body_only', 'misspelled'], 'scores' => ['success@3' => 0.0, 'answer_in_passage@3' => 1.0]],
      ['groups' => [], 'scores' => ['success@3' => NULL, 'answer_in_passage@3' => NULL]],
    ];

    $summary = RetrievalMetrics::aggregate($rows);

    $this->assertSame(['all', 'body_only', 'misspelled'], array_keys($summary));
    $this->assertSame(3, $summary['all']['queries']);
    $this->assertSame(0.5, $summary['all']['success@3']);
    $this->assertSame(1.0, $summary['all']['answer_in_passage@3']);
    $this->assertSame(2, $summary['body_only']['queries']);
    $this->assertSame(0.0, $summary['misspelled']['success@3']);
  }

}
