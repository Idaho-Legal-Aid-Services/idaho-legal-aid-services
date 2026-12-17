<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the helper that says which step each failed check stopped at.
 *
 * On 2026-12-16 five checks of a pull request failed twice because GitHub's
 * runners could not reach Docker Hub. git:finish listed the five names and
 * nothing else, so a registry outage read the same as five broken tests.
 * describe_failed_checks() names the step each job stopped at and prints
 * the command that runs the failed jobs again.
 *
 * The fixtures are the real job data of that first attempt (tests/fixtures/
 * pr-checks), trimmed to the fields the helper reads, with one failed check
 * added that is not a GitHub Actions job. `gh` is replaced by a script that
 * serves those files, so the helper itself runs unchanged.
 */
#[Group('ilas_site_assistant')]
final class FailedCheckStepsTest extends TestCase {

  /**
   * Directory holding the stand-in `gh`.
   */
  private string $binDir = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->binDir = sys_get_temp_dir() . '/failed-check-steps-' . bin2hex(random_bytes(6));
    mkdir($this->binDir);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    @unlink($this->binDir . '/gh');
    @rmdir($this->binDir);
    parent::tearDown();
  }

  /**
   * Repository root.
   */
  private function root(): string {
    return dirname(__DIR__, 7);
  }

  /**
   * Directory of the recorded job data.
   */
  private function fixtures(): string {
    return dirname(__DIR__, 2) . '/fixtures/pr-checks';
  }

  /**
   * Installs a stand-in `gh` that answers job lookups from the fixtures.
   *
   * @param bool $working
   *   FALSE makes every call fail, as when GitHub cannot be reached.
   */
  private function installGh(bool $working): void {
    $script = "#!/usr/bin/env bash\n";
    if ($working) {
      $script .= 'if [[ "$1" == "api" && "$2" =~ ^repos/\{owner\}/\{repo\}/actions/jobs/([0-9]+)$ ]]; then' . "\n"
        . '  file=' . escapeshellarg($this->fixtures()) . '"/job-${BASH_REMATCH[1]}.json"' . "\n"
        . '  [[ -f "$file" ]] && cat "$file" && exit 0' . "\n"
        . "fi\n";
    }
    $script .= "exit 1\n";
    file_put_contents($this->binDir . '/gh', $script);
    chmod($this->binDir . '/gh', 0755);
  }

  /**
   * Runs one helper from scripts/git/common.sh.
   *
   * @param string $call
   *   The shell call, reading $INPUT where it needs the JSON.
   * @param string $input
   *   The JSON handed to the call.
   *
   * @return string[]
   *   The lines printed.
   */
  private function shell(string $call, string $input): array {
    $command = 'export PATH=' . escapeshellarg($this->binDir) . ':"$PATH"; '
      . 'INPUT=' . escapeshellarg($input) . '; '
      . 'source ' . escapeshellarg($this->root() . '/scripts/git/common.sh') . ' && ' . $call;
    $lines = [];
    $status = 0;
    exec('bash -c ' . escapeshellarg($command) . ' 2>&1', $lines, $status);
    $this->assertSame(0, $status, implode("\n", $lines));

    return $lines;
  }

  /**
   * The recorded checks of the failed attempt.
   */
  private function failedAttempt(): string {
    return (string) file_get_contents($this->fixtures() . '/rollup-failed-attempt.json');
  }

  /**
   * Every failed check is named with the step it stopped at.
   */
  public function testFailedAttemptNamesTheStepOfEveryFailedCheck(): void {
    $this->installGh(TRUE);

    $this->assertSame([
      '  Accessibility Gate (local DDEV): failure, stopped at step 7 "Build Drupal site from this commit"',
      '  SEO Functional Tests (DDEV): failure, stopped at step 3 "Set up DDEV"',
      '  Kernel Tests (DDEV): failure, stopped at step 3 "Set up DDEV"',
      '  Assistant PR Quality Gate: failure, stopped at step 7 "Set up DDEV for functional API behavior tests"',
      '  GitGuardian CI Scan: failure, stopped at step 2 "Pull gitguardian/ggshield:v1.52.2"',
      '  CodeQL: failure (not a GitHub Actions job; see https://github.com/example/site/runs/153804848455)',
      'Run the failed jobs again with:',
      '  gh run rerun 49905635687 --failed',
      '  gh run rerun 49905635693 --failed',
    ], $this->shell('describe_failed_checks "$INPUT"', $this->failedAttempt()));
  }

  /**
   * A check is still listed when its job cannot be read.
   */
  public function testAnUnreadableJobIsStillListed(): void {
    $this->installGh(FALSE);

    $lines = $this->shell('describe_failed_checks "$INPUT"', $this->failedAttempt());

    $this->assertContains('  Kernel Tests (DDEV): failure, the failed step could not be read', $lines);
    $this->assertContains('  gh run rerun 49905635693 --failed', $lines);
  }

  /**
   * Nothing is printed when every check passed.
   */
  public function testPassedChecksPrintNothing(): void {
    $this->installGh(TRUE);
    $rollup = json_decode($this->failedAttempt(), TRUE);
    foreach ($rollup['statusCheckRollup'] as &$check) {
      if ($check['conclusion'] === 'FAILURE') {
        $check['conclusion'] = 'SUCCESS';
      }
    }
    unset($check);

    $this->assertSame([], $this->shell('describe_failed_checks "$INPUT"', (string) json_encode($rollup)));
  }

  /**
   * Output that is not the checks of a pull request says so.
   */
  public function testUnreadableChecksAreNotAPass(): void {
    $this->installGh(TRUE);

    $this->assertSame(
      ['  (could not read the checks of the pull request): unknown'],
      $this->shell('describe_failed_checks "$INPUT"', 'not json'),
    );
  }

  /**
   * A cancelled step and a step still running are both named.
   */
  public function testCancelledAndRunningStepsAreNamed(): void {
    $cancelled = (string) json_encode([
      'steps' => [
        ['number' => 1, 'name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success'],
        ['number' => 2, 'name' => 'Run the kernel suite', 'status' => 'completed', 'conclusion' => 'cancelled'],
        ['number' => 3, 'name' => 'Upload artifacts', 'status' => 'completed', 'conclusion' => 'failure'],
      ],
    ]);
    $running = (string) json_encode([
      'steps' => [
        ['number' => 1, 'name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success'],
        ['number' => 2, 'name' => 'Run tests', 'status' => 'in_progress', 'conclusion' => NULL],
      ],
    ]);
    $clean = (string) json_encode([
      'steps' => [
        ['number' => 1, 'name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success'],
      ],
    ]);

    $step = 'printf %s "$INPUT" | first_failed_step';
    $this->assertSame(['stopped at step 2 "Run the kernel suite"'], $this->shell($step, $cancelled));
    $this->assertSame(['still running step 2 "Run tests"'], $this->shell($step, $running));
    $this->assertSame(['no failed step is recorded'], $this->shell($step, $clean));
    $this->assertSame(['the failed step could not be read'], $this->shell($step, ''));
  }

  /**
   * The plain list that decides the merge is unchanged by the new form.
   */
  public function testTheDecisionListIsUnchanged(): void {
    $this->installGh(TRUE);

    $this->assertSame([
      'Accessibility Gate (local DDEV): failure',
      'SEO Functional Tests (DDEV): failure',
      'Kernel Tests (DDEV): failure',
      'Assistant PR Quality Gate: failure',
      'GitGuardian CI Scan: failure',
      'CodeQL: failure',
    ], $this->shell('printf %s "$INPUT" | checks_not_passed', $this->failedAttempt()));
  }

  /**
   * The finish command describes the failed checks on both ways out.
   */
  public function testFinishDescribesTheFailedChecksBeforeItStops(): void {
    $finish = (string) file_get_contents($this->root() . '/scripts/git/finish.sh');
    $merge = strpos($finish, 'gh pr merge "$pr_number"');

    $this->assertNotFalse($merge);
    $this->assertSame(2, substr_count(substr($finish, 0, $merge), 'describe_failed_checks "$(gh pr view "$pr_number" --json statusCheckRollup'));
  }

}
