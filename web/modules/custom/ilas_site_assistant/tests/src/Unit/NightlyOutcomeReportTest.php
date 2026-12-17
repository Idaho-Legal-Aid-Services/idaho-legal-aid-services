<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the script that reports the nightly workflow's outcome as an issue.
 *
 * The weekly nightly workflow failed 35 times in a row in 2026 without
 * anyone being told. scripts/ci/report-nightly-outcome.sh opens an issue
 * on the first failure, comments on it for each later one and closes it
 * when a run passes. Here `gh` is replaced by a script that records what
 * it was asked to do.
 */
#[Group('ilas_site_assistant')]
final class NightlyOutcomeReportTest extends TestCase {

  /**
   * Directory holding the stand-in `gh` and what it recorded.
   */
  private string $dir = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->dir = sys_get_temp_dir() . '/nightly-outcome-' . bin2hex(random_bytes(6));
    mkdir($this->dir);
    $gh = <<<'BASH'
#!/usr/bin/env bash
echo "$*" >> "$GH_RECORD/calls"
if [[ "$1 $2" == "issue list" ]]; then
  [[ "${GH_LIST_FAILS:-}" == "1" ]] && exit 1
  printf '%s' "${GH_OPEN_ISSUE:-}"
  [[ -n "${GH_OPEN_ISSUE:-}" ]] && echo
  exit 0
fi
previous=""
for argument in "$@"; do
  if [[ "$previous" == "--body-file" ]]; then
    cp "$argument" "$GH_RECORD/body"
  fi
  previous="$argument"
done
exit 0
BASH;
    file_put_contents($this->dir . '/gh', $gh);
    chmod($this->dir . '/gh', 0755);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (['gh', 'calls', 'body'] as $file) {
      @unlink($this->dir . '/' . $file);
    }
    @rmdir($this->dir);
    parent::tearDown();
  }

  /**
   * Runs the script.
   *
   * @param string[] $results
   *   The "<job name>=<result>" arguments.
   * @param string $open_issue
   *   The number of the failure issue already open, or '' for none.
   * @param bool $list_fails
   *   TRUE makes the lookup of the open issue fail.
   *
   * @return array{status: int, calls: string[], body: string}
   *   Exit status, the gh calls made, and the issue text handed to gh.
   */
  private function report(array $results, string $open_issue = '', bool $list_fails = FALSE): array {
    $script = dirname(__DIR__, 7) . '/scripts/ci/report-nightly-outcome.sh';
    $command = 'export PATH=' . escapeshellarg($this->dir) . ':"$PATH"'
      . ' GH_RECORD=' . escapeshellarg($this->dir)
      . ' GH_OPEN_ISSUE=' . escapeshellarg($open_issue)
      . ' GH_LIST_FAILS=' . ($list_fails ? '1' : '0')
      . ' RUN_URL=https://example.test/run/1; bash ' . escapeshellarg($script);
    foreach ($results as $result) {
      $command .= ' ' . escapeshellarg($result);
    }
    $output = [];
    $status = 0;
    exec('bash -c ' . escapeshellarg($command) . ' 2>&1', $output, $status);
    $calls = is_file($this->dir . '/calls') ? file($this->dir . '/calls', FILE_IGNORE_NEW_LINES) : [];
    $body = is_file($this->dir . '/body') ? (string) file_get_contents($this->dir . '/body') : '';

    return ['status' => $status, 'calls' => $calls ?: [], 'body' => $body];
  }

  /**
   * Returns the recorded calls that start with the given words.
   *
   * @param string[] $calls
   *   The recorded calls.
   * @param string $start
   *   The first words of the call.
   *
   * @return string[]
   *   The matching calls.
   */
  private function callsStarting(array $calls, string $start): array {
    return array_values(array_filter($calls, static fn(string $call): bool => str_starts_with($call, $start)));
  }

  /**
   * The first failure opens an issue that names the job and the run.
   */
  public function testAFailedJobOpensAnIssue(): void {
    $run = $this->report(['Deterministic Runtime Matrix=success', 'Hosted Deep Quality=failure', 'Hosted Grounded Generation Quality=skipped']);

    $this->assertSame(0, $run['status']);
    $this->assertCount(1, $this->callsStarting($run['calls'], 'issue create --title Assistant nightly quality failing --label nightly-failure'));
    $this->assertSame([], $this->callsStarting($run['calls'], 'issue comment'));
    $this->assertStringContainsString('- Hosted Deep Quality: failure', $run['body']);
    $this->assertStringNotContainsString('Deterministic Runtime Matrix', $run['body']);
    $this->assertStringContainsString('- Run: https://example.test/run/1', $run['body']);
  }

  /**
   * A later failure comments on the open issue and opens no second one.
   */
  public function testALaterFailureCommentsOnTheOpenIssue(): void {
    $run = $this->report(['Deterministic Runtime Matrix=failure', 'Hosted Deep Quality=failure'], '41');

    $this->assertSame(0, $run['status']);
    $this->assertCount(1, $this->callsStarting($run['calls'], 'issue comment 41 --body-file'));
    $this->assertSame([], $this->callsStarting($run['calls'], 'issue create'));
    $this->assertStringContainsString('- Deterministic Runtime Matrix: failure', $run['body']);
  }

  /**
   * A cancelled job and a job with no result both count as not passed.
   */
  public function testCancelledAndMissingResultsAreNotAPass(): void {
    $run = $this->report(['Deterministic Runtime Matrix=cancelled', 'Hosted Deep Quality=']);

    $this->assertCount(1, $this->callsStarting($run['calls'], 'issue create'));
    $this->assertStringContainsString('- Deterministic Runtime Matrix: cancelled', $run['body']);
    $this->assertStringContainsString('- Hosted Deep Quality: ', $run['body']);
  }

  /**
   * A passing run closes the open issue.
   */
  public function testAPassingRunClosesTheOpenIssue(): void {
    $run = $this->report(['Deterministic Runtime Matrix=success', 'Hosted Deep Quality=success', 'Hosted Grounded Generation Quality=skipped'], '41');

    $this->assertSame(0, $run['status']);
    $this->assertSame(['issue close 41 --comment Passing again: https://example.test/run/1'], $this->callsStarting($run['calls'], 'issue close'));
    $this->assertSame([], $this->callsStarting($run['calls'], 'issue create'));
  }

  /**
   * A passing run with no open issue writes nothing.
   */
  public function testAPassingRunWithNoIssueWritesNothing(): void {
    $run = $this->report(['Deterministic Runtime Matrix=success', 'Hosted Deep Quality=success']);

    $this->assertSame(0, $run['status']);
    $this->assertCount(1, $run['calls']);
    $this->assertStringStartsWith('issue list --state open --label nightly-failure', $run['calls'][0]);
  }

  /**
   * The script fails when it cannot look up the open issue.
   */
  public function testAFailedLookupFailsTheScript(): void {
    $run = $this->report(['Hosted Deep Quality=failure'], '', TRUE);

    $this->assertNotSame(0, $run['status']);
    $this->assertSame([], $this->callsStarting($run['calls'], 'issue create'));
  }

  /**
   * Called with nothing, or with something that is not a pair, it refuses.
   */
  public function testBadArgumentsAreRefused(): void {
    $this->assertSame(2, $this->report([])['status']);
    $this->assertSame(2, $this->report(['Hosted Deep Quality'])['status']);
  }

  /**
   * The nightly workflow calls the script for scheduled runs only.
   */
  public function testTheWorkflowReportsEveryJobOfAScheduledRun(): void {
    $workflow = (string) file_get_contents(dirname(__DIR__, 7) . '/.github/workflows/assistant-nightly-quality.yml');
    $start = strpos($workflow, "\n  report-outcome:\n");
    $this->assertNotFalse($start);
    $job = substr($workflow, (int) $start);

    $this->assertStringContainsString("if: \${{ always() && github.event_name == 'schedule' }}", $job);
    $this->assertStringContainsString('issues: write', $job);
    foreach (['deterministic-runtime-matrix', 'hosted-deep-quality', 'hosted-generation-quality'] as $needed) {
      $this->assertStringContainsString('needs.' . $needed . '.result', $job);
    }
    // The jobs that install packages and run tests keep read-only access.
    $this->assertStringNotContainsString('issues: write', substr($workflow, 0, (int) $start));
  }

}
