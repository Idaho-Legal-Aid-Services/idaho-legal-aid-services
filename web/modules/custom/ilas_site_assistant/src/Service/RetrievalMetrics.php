<?php

namespace Drupal\ilas_site_assistant\Service;

/**
 * Scores ranked retrieval candidates against a labelled query.
 *
 * Pure functions with no Drupal dependencies, so the arithmetic is covered by
 * plain unit tests. Used by the "ilas:retrieval-eval" Drush command.
 *
 * Vocabulary:
 * - A label names one relevant source for a query, with a grade: 2 for the
 *   item that answers the question, 1 for the right page.
 * - A candidate is one ranked retrieval result, normalised by RetrievalProbe.
 * - A gain is the grade a candidate earns at its rank. A label is credited
 *   once: a second candidate matching the same label earns nothing, so
 *   duplicate results cannot inflate a score.
 */
final class RetrievalMetrics {

  /**
   * Returns the gain earned at each rank, crediting each label once.
   *
   * @param array<int, array<string, mixed>> $candidates
   *   Ranked candidates with "uuid", "path" and "anchor" keys.
   * @param array<int, array<string, mixed>> $labels
   *   Labels with "grade" and any of "uuid", "path", "anchor".
   *
   * @return array<int, array{gain: int, label: int|null}>
   *   One entry per candidate, in rank order: the gain earned and the index
   *   of the label that earned it (NULL when nothing new was matched).
   */
  public static function gains(array $candidates, array $labels): array {
    $credited = [];
    $out = [];
    foreach (array_values($candidates) as $candidate) {
      $best_label = NULL;
      $best_grade = 0;
      foreach (array_values($labels) as $index => $label) {
        if (isset($credited[$index]) || !self::matchesLabel($candidate, $label)) {
          continue;
        }
        $grade = (int) ($label['grade'] ?? 0);
        if ($grade > $best_grade) {
          $best_grade = $grade;
          $best_label = $index;
        }
      }
      if ($best_label !== NULL) {
        $credited[$best_label] = TRUE;
      }
      $out[] = ['gain' => $best_grade, 'label' => $best_label];
    }
    return $out;
  }

  /**
   * Returns TRUE when a candidate is the source a label names.
   *
   * A label with a UUID matches that entity. A label with a path and an
   * anchor matches that item wherever its entity ID lives, so a label
   * survives the item being re-created. A label with only a path matches any
   * candidate on that page.
   */
  public static function matchesLabel(array $candidate, array $label): bool {
    $label_uuid = (string) ($label['uuid'] ?? '');
    if ($label_uuid !== '' && $label_uuid === (string) ($candidate['uuid'] ?? '')) {
      return TRUE;
    }

    $label_path = self::normalisePath((string) ($label['path'] ?? ''));
    if ($label_path === '' || $label_path !== self::normalisePath((string) ($candidate['path'] ?? ''))) {
      return FALSE;
    }

    $label_anchor = (string) ($label['anchor'] ?? '');
    if ($label_anchor === '') {
      // Page-level label. An item-level label that also carries a UUID must
      // not fall back to matching every item on its page.
      return $label_uuid === '';
    }
    return $label_anchor === (string) ($candidate['anchor'] ?? '');
  }

  /**
   * Returns 1.0 when any relevant source appears in the top k, else 0.0.
   *
   * @param int[] $gains
   *   Gain per rank.
   * @param int $k
   *   Cut-off rank.
   */
  public static function successAtK(array $gains, int $k): float {
    foreach (array_slice(array_values($gains), 0, max(0, $k)) as $gain) {
      if ($gain > 0) {
        return 1.0;
      }
    }
    return 0.0;
  }

  /**
   * Returns the share of labelled sources found in the top k.
   *
   * @param int[] $gains
   *   Gain per rank; each label is credited at most once.
   * @param int $label_count
   *   Number of labels for the query.
   * @param int $k
   *   Cut-off rank.
   */
  public static function recallAtK(array $gains, int $label_count, int $k): float {
    if ($label_count <= 0) {
      return 0.0;
    }
    $found = count(array_filter(array_slice(array_values($gains), 0, max(0, $k)), static fn(int $gain): bool => $gain > 0));
    return min(1.0, $found / $label_count);
  }

  /**
   * Returns the reciprocal rank of the first relevant source within k.
   *
   * @param int[] $gains
   *   Gain per rank.
   * @param int $k
   *   Cut-off rank.
   */
  public static function reciprocalRank(array $gains, int $k = 10): float {
    foreach (array_slice(array_values($gains), 0, max(0, $k)) as $index => $gain) {
      if ($gain > 0) {
        return 1.0 / ($index + 1);
      }
    }
    return 0.0;
  }

  /**
   * Returns normalised discounted cumulative gain at k.
   *
   * The ideal ranking is built from the labels, not from what was retrieved:
   * a result list that finds only a lower-graded source cannot score 1.0.
   *
   * @param int[] $gains
   *   Gain per rank.
   * @param int[] $label_grades
   *   The grade of every label for the query.
   * @param int $k
   *   Cut-off rank.
   */
  public static function ndcgAtK(array $gains, array $label_grades, int $k): float {
    $ideal = array_values(array_map('intval', $label_grades));
    rsort($ideal);
    $ideal_dcg = self::dcg(array_slice($ideal, 0, max(0, $k)));
    if ($ideal_dcg <= 0.0) {
      return 0.0;
    }
    return self::dcg(array_slice(array_values($gains), 0, max(0, $k))) / $ideal_dcg;
  }

  /**
   * Returns TRUE when text satisfies every group of answer terms.
   *
   * @param string $text
   *   The text a result would hand to the answer step.
   * @param array<int, string[]|string> $answer_terms
   *   Groups of alternatives: every group must be satisfied, by any one of
   *   its alternatives. Matching ignores case and collapses whitespace.
   */
  public static function containsAnswerTerms(string $text, array $answer_terms): bool {
    if ($answer_terms === []) {
      return FALSE;
    }
    $haystack = self::normaliseText($text);
    foreach ($answer_terms as $group) {
      $satisfied = FALSE;
      foreach ((array) $group as $alternative) {
        $needle = self::normaliseText((string) $alternative);
        if ($needle !== '' && str_contains($haystack, $needle)) {
          $satisfied = TRUE;
          break;
        }
      }
      if (!$satisfied) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Returns the share of the top k that repeats an earlier result.
   *
   * Two results repeat each other when they share a URL, or a title and the
   * same opening text (the shape of a translation copy).
   *
   * @param array<int, array<string, mixed>> $candidates
   *   Ranked candidates.
   * @param int $k
   *   Cut-off rank.
   */
  public static function duplicateRateAtK(array $candidates, int $k): float {
    $top = array_slice(array_values($candidates), 0, max(0, $k));
    if ($top === []) {
      return 0.0;
    }
    $seen = [];
    $duplicates = 0;
    foreach ($top as $candidate) {
      $keys = [];
      $url = (string) ($candidate['url'] ?? '');
      if ($url !== '') {
        $keys[] = 'url:' . $url;
      }
      $title = self::normaliseText((string) ($candidate['title'] ?? ''));
      if ($title !== '') {
        $keys[] = 'text:' . $title . '|' . mb_substr(self::normaliseText((string) ($candidate['text'] ?? '')), 0, 120);
      }
      $is_duplicate = FALSE;
      foreach ($keys as $key) {
        if (isset($seen[$key])) {
          $is_duplicate = TRUE;
        }
        $seen[$key] = TRUE;
      }
      if ($is_duplicate) {
        $duplicates++;
      }
    }
    return $duplicates / count($top);
  }

  /**
   * Scores one labelled query against one ranked candidate list.
   *
   * @param array<string, mixed> $query
   *   A labelled query with a "relevant" list of labels.
   * @param array<int, array<string, mixed>> $candidates
   *   Ranked candidates.
   *
   * @return array<string, float|int|null>
   *   Metric name => value. Relevance metrics are NULL for queries that have
   *   no labelled source (no-answer and forbidden-source probes).
   */
  public static function scoreQuery(array $query, array $candidates): array {
    $labels = array_values((array) ($query['relevant'] ?? []));
    $candidates = array_values($candidates);
    $scores = [
      'result_count' => count($candidates),
      'zero_result' => $candidates === [] ? 1.0 : 0.0,
      'duplicate_rate@3' => self::duplicateRateAtK($candidates, 3),
      'duplicate_rate@10' => self::duplicateRateAtK($candidates, 10),
      'excluded_sources@3' => self::countExcluded($candidates, 3),
      'excluded_sources@10' => self::countExcluded($candidates, 10),
      'stale_rate@3' => self::staleRateAtK($candidates, 3),
    ];

    if ($labels === []) {
      return $scores + array_fill_keys([
        'success@1', 'success@3', 'success@5', 'success@10',
        'eligible_success@1', 'eligible_success@3',
        'recall@3', 'recall@5', 'recall@10', 'mrr@10', 'ndcg@5', 'answer_in_passage@3',
      ], NULL);
    }

    $gains = array_column(self::gains($candidates, $labels), 'gain');
    $grades = array_map(static fn(array $label): int => (int) ($label['grade'] ?? 0), $labels);
    foreach ([1, 3, 5, 10] as $k) {
      $scores["success@$k"] = self::successAtK($gains, $k);
    }
    // The same question, crediting only results that are eligible sources. A
    // translation copy shares its page link with the current item, so it earns
    // credit above; here it holds its rank but earns nothing.
    $eligible_gains = array_column(self::gains(array_map(
      static fn(array $candidate): array => self::isExcluded($candidate) ? ['uuid' => '', 'path' => '', 'anchor' => ''] : $candidate,
      $candidates,
    ), $labels), 'gain');
    foreach ([1, 3] as $k) {
      $scores["eligible_success@$k"] = self::successAtK($eligible_gains, $k);
    }
    foreach ([3, 5, 10] as $k) {
      $scores["recall@$k"] = self::recallAtK($gains, count($labels), $k);
    }
    $scores['mrr@10'] = self::reciprocalRank($gains, 10);
    $scores['ndcg@5'] = self::ndcgAtK($gains, $grades, 5);
    $scores['answer_in_passage@3'] = self::answerInPassageAtK($labels, $candidates, 3);

    return $scores;
  }

  /**
   * Averages per-query scores, overall and per group.
   *
   * @param array<int, array{groups: string[], scores: array<string, float|int|null>}> $rows
   *   One row per query.
   *
   * @return array<string, array<string, float|int>>
   *   Group name ("all" first) => metric => mean, plus "queries" => count.
   *   NULL scores are left out of the mean of that metric.
   */
  public static function aggregate(array $rows): array {
    $buckets = ['all' => []];
    foreach ($rows as $row) {
      $buckets['all'][] = $row['scores'];
      foreach ($row['groups'] as $group) {
        $buckets[$group][] = $row['scores'];
      }
    }

    $out = [];
    foreach ($buckets as $group => $score_rows) {
      $summary = ['queries' => count($score_rows)];
      $metrics = [];
      foreach ($score_rows as $scores) {
        foreach ($scores as $metric => $value) {
          if ($value !== NULL) {
            $metrics[$metric][] = (float) $value;
          }
        }
      }
      foreach ($metrics as $metric => $values) {
        $summary[$metric] = round(array_sum($values) / count($values), 4);
      }
      $out[$group] = $summary;
    }
    return $out;
  }

  /**
   * Returns the groups a labelled query is reported under.
   *
   * Groups are derived, not hand-set, so they cannot drift from the labels:
   * - the query's "style" (keyword, conversational, misspelled, spanish);
   * - its "expect" value when that is not "answer" (no_answer,
   *   forbidden_probe, pdf_only);
   * - for answerable queries, "title_match" when a meaningful query word
   *   appears in a labelled source's title or path, otherwise "body_only":
   *   the questions that can only be answered by matching body text.
   *
   * @param array<string, mixed> $query
   *   A labelled query.
   *
   * @return string[]
   *   Group names.
   */
  public static function groupsFor(array $query): array {
    $groups = [];
    $style = (string) ($query['style'] ?? '');
    if ($style !== '') {
      $groups[] = $style;
    }

    $expect = (string) ($query['expect'] ?? 'answer');
    if ($expect !== 'answer') {
      $groups[] = $expect;
      return $groups;
    }

    $labels = array_values((array) ($query['relevant'] ?? []));
    if ($labels === []) {
      return $groups;
    }

    $source_words = [];
    foreach ($labels as $label) {
      $path_words = str_replace(['/', '-', '_'], ' ', (string) ($label['path'] ?? '') . ' ' . (string) ($label['anchor'] ?? ''));
      $source_words = array_merge($source_words, self::stems((string) ($label['title'] ?? '') . ' ' . $path_words));
    }
    $groups[] = self::sharesStem(self::stems((string) ($query['query'] ?? '')), $source_words) ? 'title_match' : 'body_only';

    return $groups;
  }

  /**
   * Reduces text to lower-case word stems, without common function words.
   *
   * @return string[]
   *   Distinct stems of three or more characters.
   */
  private static function stems(string $text): array {
    static $stop = [
      'the', 'and', 'for', 'are', 'was', 'were', 'with', 'that', 'this', 'from', 'have', 'has', 'had',
      'how', 'what', 'when', 'where', 'who', 'why', 'can', 'could', 'should', 'would', 'will', 'does',
      'did', 'not', 'you', 'your', 'our', 'out', 'get', 'got', 'about', 'into', 'they', 'them', 'their',
      'there', 'any', 'all', 'but', 'his', 'her', 'she', 'him', 'its', 'been', 'being', 'than', 'then',
      'need', 'want', 'help', 'idaho', 'legal', 'information', 'resources', 'resource', 'por', 'que',
      'como', 'para', 'una', 'uno', 'los', 'las', 'del', 'con', 'mis', 'puedo',
    ];
    $stems = [];
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $word) {
      if (mb_strlen($word) < 3 || in_array($word, $stop, TRUE)) {
        continue;
      }
      foreach (['ies' => 'y', 'ing' => '', 'ed' => '', 'es' => '', 's' => ''] as $suffix => $replacement) {
        if (mb_strlen($word) > mb_strlen($suffix) + 3 && str_ends_with($word, $suffix)) {
          $word = mb_substr($word, 0, -mb_strlen($suffix)) . $replacement;
          break;
        }
      }
      $stems[$word] = TRUE;
    }
    return array_keys($stems);
  }

  /**
   * Returns TRUE when two stem lists share a word or a five-letter prefix.
   *
   * The prefix rule joins word families the suffix stripping leaves apart
   * ("evict" and "eviction", "guardian" and "guardianship").
   *
   * @param string[] $left
   *   Stems.
   * @param string[] $right
   *   Stems.
   */
  private static function sharesStem(array $left, array $right): bool {
    foreach ($left as $a) {
      foreach ($right as $b) {
        if ($a === $b) {
          return TRUE;
        }
        if (mb_strlen($a) >= 5 && mb_strlen($b) >= 5 && mb_substr($a, 0, 5) === mb_substr($b, 0, 5)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Returns 1.0 when a top-k result's text holds a labelled answer.
   *
   * @return float|null
   *   NULL when no label defines answer terms.
   */
  private static function answerInPassageAtK(array $labels, array $candidates, int $k): ?float {
    $term_sets = array_values(array_filter(array_map(
      static fn(array $label): array => (array) ($label['answer_terms'] ?? []),
      $labels,
    )));
    if ($term_sets === []) {
      return NULL;
    }
    foreach (array_slice($candidates, 0, max(0, $k)) as $candidate) {
      foreach ($term_sets as $terms) {
        if (self::containsAnswerTerms((string) ($candidate['text'] ?? ''), $terms)) {
          return 1.0;
        }
      }
    }
    return 0.0;
  }

  /**
   * Counts top-k results that are not eligible assistant sources.
   */
  private static function countExcluded(array $candidates, int $k): int {
    $count = 0;
    foreach (array_slice($candidates, 0, max(0, $k)) as $candidate) {
      if (self::isExcluded($candidate)) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Returns TRUE when a candidate is not an eligible assistant source.
   */
  private static function isExcluded(array $candidate): bool {
    return (string) ($candidate['eligibility'] ?? SourceEligibility::ELIGIBLE) !== SourceEligibility::ELIGIBLE;
  }

  /**
   * Returns the share of the top k whose source is past its review window.
   */
  private static function staleRateAtK(array $candidates, int $k): float {
    $top = array_slice($candidates, 0, max(0, $k));
    if ($top === []) {
      return 0.0;
    }
    $stale = count(array_filter($top, static fn(array $candidate): bool => (string) ($candidate['freshness_status'] ?? '') === 'stale'));
    return $stale / count($top);
  }

  /**
   * Discounted cumulative gain with exponential gain.
   *
   * @param int[] $gains
   *   Gain per rank.
   */
  private static function dcg(array $gains): float {
    $dcg = 0.0;
    foreach (array_values($gains) as $index => $gain) {
      $dcg += ((2 ** max(0, (int) $gain)) - 1) / log($index + 2, 2);
    }
    return $dcg;
  }

  /**
   * Lower-cases a path and drops a trailing slash.
   */
  private static function normalisePath(string $path): string {
    $path = mb_strtolower(trim($path));
    return $path === '/' ? $path : rtrim($path, '/');
  }

  /**
   * Lower-cases text and collapses whitespace.
   */
  private static function normaliseText(string $text): string {
    return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
  }

}
