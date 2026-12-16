<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Commands;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\ilas_site_assistant\Service\RetrievalMetrics;
use Drupal\ilas_site_assistant\Service\RetrievalProbe;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\Table;

/**
 * Drush commands that measure retrieval: one question, or a labelled set.
 *
 * Read-only with respect to site content and assistant state: no query cache,
 * no conversation, no governance observations. In "configured" mode on an
 * environment with vector search on, each question makes two embedding
 * requests; "lexical" mode makes none.
 */
final class RetrievalEvalCommands extends DrushCommands {

  /**
   * Where the labelled set lives, relative to the module.
   */
  private const DEFAULT_LABEL_SET = 'tests/fixtures/retrieval/retrieval-labels.v1.json';

  /**
   * Result lists scored for every query.
   */
  private const LISTS = ['combined', 'faq', 'resources'];

  /**
   * Metrics shown in the summary table and in comparisons.
   */
  private const HEADLINE_METRICS = [
    'success@1', 'success@3', 'eligible_success@1', 'eligible_success@3', 'recall@10', 'mrr@10', 'ndcg@5',
    'answer_in_passage@3', 'excluded_sources@3', 'stale_rate@3', 'zero_result',
  ];

  /**
   * Constructs a RetrievalEvalCommands handler.
   */
  public function __construct(
    protected RetrievalProbe $retrievalProbe,
    protected ModuleExtensionList $moduleExtensionList,
  ) {
    parent::__construct();
  }

  /**
   * Show what retrieval returns for one question, in rank order.
   *
   * @param string $query
   *   The question to run.
   * @param array $options
   *   Command options.
   *
   * @command ilas:retrieval-probe
   * @aliases retrieval-probe
   * @option k How many results to request from each search (1-50).
   * @option mode "configured" (as this environment runs), "lexical" (keyword search only), "passage" (passages first) or "no-passage" (without passages).
   * @option list Which list to show: combined, faq, resources or all.
   * @option format "table" or "json".
   * @usage ilas:retrieval-probe "how do I get my deposit back"
   *   Show the merged FAQ and resource results as a table.
   * @usage ilas:retrieval-probe "eviction notice" --mode=lexical --list=faq --format=json
   *   Print keyword-only FAQ results as JSON.
   */
  public function probe(string $query, array $options = ['k' => 10, 'mode' => RetrievalProbe::MODE_CONFIGURED, 'list' => 'combined', 'format' => 'table']): int {
    $mode = (string) $options['mode'];
    if (!in_array($mode, RetrievalProbe::modes(), TRUE)) {
      fwrite(STDERR, sprintf("Unknown mode \"%s\". Use one of: %s\n", $mode, implode(', ', RetrievalProbe::modes())));
      return 1;
    }
    $list = (string) $options['list'];
    if ($list !== 'all' && !in_array($list, self::LISTS, TRUE)) {
      fwrite(STDERR, sprintf("Unknown list \"%s\". Use one of: all, %s\n", $list, implode(', ', self::LISTS)));
      return 1;
    }

    $result = $this->retrievalProbe->probe($query, (int) $options['k'], $mode);
    if ($list !== 'all') {
      $result['lists'] = [$list => $result['lists'][$list]];
    }

    if ((string) $options['format'] === 'json') {
      $this->output()->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
      return 0;
    }

    $this->output()->writeln(sprintf('Query: %s   mode: %s   k: %d', $result['query'], $result['mode'], $result['k']));
    foreach ($result['lists'] as $name => $candidates) {
      $this->output()->writeln('');
      $this->output()->writeln(sprintf('%s (%d results)', $name, count($candidates)));
      $table = new Table($this->output());
      $table->setHeaders(['#', 'score', 'source', 'verdict', 'host', 'chars', 'title', 'url']);
      foreach ($candidates as $candidate) {
        $table->addRow([
          $candidate['rank'],
          $candidate['score'] ?? '-',
          $candidate['source'],
          $candidate['eligibility'],
          $candidate['host_bundle'] ?? '-',
          $candidate['text_source_chars'],
          mb_strimwidth((string) $candidate['title'], 0, 44, '…'),
          mb_strimwidth((string) $candidate['url'], 0, 70, '…'),
        ]);
      }
      $table->render();
    }
    foreach ($result['telemetry'] as $name => $rows) {
      foreach ($rows as $row) {
        $this->output()->writeln(sprintf('%s: %s', $name, (string) json_encode($row, JSON_UNESCAPED_SLASHES)));
      }
    }
    foreach ($result['errors'] as $name => $error) {
      $this->output()->writeln(sprintf('%s search failed: %s', $name, $error));
    }

    return 0;
  }

  /**
   * Score retrieval against the labelled question set.
   *
   * @param array $options
   *   Command options.
   *
   * @command ilas:retrieval-eval
   * @aliases retrieval-eval
   * @option set Path to the labelled set (JSON). Defaults to the module fixture. Relative paths start at the project root.
   * @option k How many results to request from each search (1-50).
   * @option mode "configured" (as this environment runs), "lexical" (keyword search only), "passage" (passages first) or "no-passage" (without passages).
   * @option out Write full results (JSON) to this path.
   * @option compare Path to earlier results (JSON) to show changes against.
   * @option limit Only run the first N questions.
   * @usage ilas:retrieval-eval --mode=lexical --out=docs/codex_validations/retrieval_baseline_v1.lexical.json
   *   Record a keyword-only baseline.
   * @usage ilas:retrieval-eval --compare=docs/codex_validations/retrieval_baseline_v1.json
   *   Score the current code and show the change from the baseline.
   */
  public function evaluate(array $options = ['set' => NULL, 'k' => 10, 'mode' => RetrievalProbe::MODE_CONFIGURED, 'out' => NULL, 'compare' => NULL, 'limit' => 0]): int {
    $mode = (string) $options['mode'];
    if (!in_array($mode, RetrievalProbe::modes(), TRUE)) {
      fwrite(STDERR, sprintf("Unknown mode \"%s\". Use one of: %s\n", $mode, implode(', ', RetrievalProbe::modes())));
      return 1;
    }

    $set_path = $options['set'] !== NULL
      ? $this->resolvePath((string) $options['set'])
      : DRUPAL_ROOT . '/' . $this->moduleExtensionList->getPath('ilas_site_assistant') . '/' . self::DEFAULT_LABEL_SET;
    $set = $this->readJson($set_path);
    if ($set === NULL || !is_array($set['queries'] ?? NULL)) {
      fwrite(STDERR, sprintf("Could not read a labelled set with a \"queries\" list from %s\n", $set_path));
      return 1;
    }

    $queries = array_values($set['queries']);
    $limit = (int) $options['limit'];
    if ($limit > 0) {
      $queries = array_slice($queries, 0, $limit);
    }
    $k = (int) $options['k'];

    $rows = array_fill_keys(self::LISTS, []);
    $per_query = [];
    $errors = 0;
    $degraded = 0;
    foreach ($queries as $query) {
      $text = trim((string) ($query['query'] ?? ''));
      if ($text === '') {
        continue;
      }
      $groups = RetrievalMetrics::groupsFor($query);
      $result = $this->retrievalProbe->probe($text, $k, $mode);
      $errors += count($result['errors']);
      $degraded += count($result['degraded']);

      $scores = [];
      foreach (self::LISTS as $list) {
        $scores[$list] = RetrievalMetrics::scoreQuery($query, $result['lists'][$list]);
        $rows[$list][] = ['groups' => $groups, 'scores' => $scores[$list]];
      }

      $labels = array_values((array) ($query['relevant'] ?? []));
      $gains = RetrievalMetrics::gains($result['lists']['combined'], $labels);
      $top = [];
      foreach (array_slice($result['lists']['combined'], 0, 5) as $index => $candidate) {
        $top[] = [
          'rank' => $candidate['rank'],
          'gain' => $gains[$index]['gain'] ?? 0,
          'key' => $candidate['key'],
          'url' => $candidate['url'],
          'title' => $candidate['title'],
          'source' => $candidate['source'],
          'eligibility' => $candidate['eligibility'],
        ];
      }
      $per_query[] = [
        'id' => (string) ($query['id'] ?? ''),
        'query' => $text,
        'groups' => $groups,
        // Per-question detail is kept for the combined list only; the other
        // lists are in the summary. This keeps a recorded baseline reviewable.
        'scores' => $scores['combined'],
        'top' => $top,
        'errors' => $result['errors'],
        'degraded' => $result['degraded'],
      ];
    }

    $summary = [];
    foreach (self::LISTS as $list) {
      $summary[$list] = RetrievalMetrics::aggregate($rows[$list]);
    }

    $report = [
      'schema' => 'ilas-retrieval-eval/v1',
      'generated_at' => gmdate('c'),
      'environment' => getenv('PANTHEON_ENVIRONMENT') ?: (getenv('IS_DDEV_PROJECT') === 'true' ? 'ddev' : 'unknown'),
      'mode' => $mode,
      'k' => $k,
      'label_set' => [
        'path' => str_starts_with($set_path, dirname(DRUPAL_ROOT) . '/') ? substr($set_path, strlen(dirname(DRUPAL_ROOT)) + 1) : $set_path,
        'version' => $set['version'] ?? NULL,
        'sha256' => hash('sha256', (string) file_get_contents($set_path)),
        'queries_scored' => count($per_query),
      ],
      'search_errors' => $errors,
      'degraded_searches' => $degraded,
      'summary' => $summary,
      'queries' => $per_query,
    ];

    $this->renderSummary($summary['combined'], sprintf('Combined list, %d questions, mode %s, k %d', count($per_query), $mode, $k));
    if ($errors > 0) {
      $this->output()->writeln(sprintf('WARNING: %d search calls failed; scores for those questions are zero.', $errors));
    }
    if ($degraded > 0) {
      $this->output()->writeln(sprintf('WARNING: %d searches fell back from their configured backend (for example a failed vector request). Rerun before treating these numbers as a baseline.', $degraded));
    }

    if ($options['compare'] !== NULL) {
      $earlier = $this->readJson($this->resolvePath((string) $options['compare']));
      if ($earlier === NULL || !is_array($earlier['summary']['combined'] ?? NULL)) {
        fwrite(STDERR, sprintf("Could not read earlier results from %s\n", (string) $options['compare']));
        return 1;
      }
      $this->renderComparison($earlier, $report);
    }

    if ($options['out'] !== NULL) {
      $out_path = $this->resolvePath((string) $options['out']);
      $written = file_put_contents($out_path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
      if ($written === FALSE) {
        fwrite(STDERR, sprintf("Could not write results to %s\n", $out_path));
        return 1;
      }
      $this->output()->writeln(sprintf('Results written to %s', $out_path));
    }

    return 0;
  }

  /**
   * Prints one summary table: a row per group, a column per metric.
   *
   * @param array<string, array<string, float|int>> $summary
   *   Group => metric => value.
   * @param string $title
   *   Table caption.
   */
  private function renderSummary(array $summary, string $title): void {
    $this->output()->writeln($title);
    $table = new Table($this->output());
    $table->setHeaders(array_merge(['group', 'n'], self::HEADLINE_METRICS));
    foreach ($summary as $group => $values) {
      $row = [$group, $values['queries'] ?? 0];
      foreach (self::HEADLINE_METRICS as $metric) {
        $row[] = isset($values[$metric]) ? number_format((float) $values[$metric], 3) : '-';
      }
      $table->addRow($row);
    }
    $table->render();
  }

  /**
   * Prints the change in headline metrics against earlier results.
   */
  private function renderComparison(array $earlier, array $current): void {
    if (($earlier['label_set']['sha256'] ?? '') !== ($current['label_set']['sha256'] ?? '')) {
      $this->output()->writeln('NOTE: the labelled set differs from the one the earlier results used; changes below mix label and retrieval differences.');
    }
    $this->output()->writeln(sprintf('Change against %s results of %s (mode %s)', (string) ($earlier['environment'] ?? '?'), (string) ($earlier['generated_at'] ?? '?'), (string) ($earlier['mode'] ?? '?')));
    $table = new Table($this->output());
    $table->setHeaders(array_merge(['group'], self::HEADLINE_METRICS));
    foreach ($current['summary']['combined'] as $group => $values) {
      $before = $earlier['summary']['combined'][$group] ?? NULL;
      if (!is_array($before)) {
        continue;
      }
      $row = [$group];
      foreach (self::HEADLINE_METRICS as $metric) {
        if (!isset($values[$metric], $before[$metric])) {
          $row[] = '-';
          continue;
        }
        $delta = (float) $values[$metric] - (float) $before[$metric];
        $row[] = abs($delta) < 0.0005 ? '0' : sprintf('%+.3f', $delta);
      }
      $table->addRow($row);
    }
    $table->render();
  }

  /**
   * Resolves a path option: absolute as given, otherwise from the project root.
   *
   * Drush runs from the web root, so a path such as "docs/aila/quality/x.json"
   * would otherwise land in the wrong directory.
   */
  private function resolvePath(string $path): string {
    return str_starts_with($path, '/') ? $path : dirname(DRUPAL_ROOT) . '/' . $path;
  }

  /**
   * Reads and decodes a JSON file.
   *
   * @return array<string, mixed>|null
   *   The decoded content, or NULL when the file is missing or not an object.
   */
  private function readJson(string $path): ?array {
    if (!is_file($path) || !is_readable($path)) {
      return NULL;
    }
    $decoded = json_decode((string) file_get_contents($path), TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

}
