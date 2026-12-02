<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the static-analysis push gate and the CI-job parity check for real.
 *
 * GitHub requires the "PHP Static Analysis" check (composer phpcs, then
 * composer phpstan) on every pull request. Until December 2026 nothing local
 * ran either, so a publish could print PUBLISH-VERDICT PASS and then fail the
 * required check (PR #201, PR #219). The parity verifier could not see the
 * gap because it only compared gates already listed in gates.lock.json.
 *
 * Each test spawns bash against the real scripts. `composer` is replaced by a
 * shim on PATH that logs its arguments and fails on request, so the gate's
 * own control flow is what is exercised, without a two-minute PHPStan run.
 *
 * @see scripts/ci/publish-gates.lib.sh
 * @see scripts/ci/verify-gates-parity.sh
 */
#[Group('ilas_site_assistant')]
final class StaticAnalysisGateTest extends TestCase {

  /**
   * Scratch directory holding the composer shim and its call log.
   */
  private string $scratch = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!is_executable('/bin/bash') && !is_executable('/usr/bin/bash')) {
      self::markTestSkipped('bash not available on this host.');
    }
    $this->scratch = sys_get_temp_dir() . '/ilas-static-gate-' . bin2hex(random_bytes(6));
    mkdir($this->scratch . '/bin', 0700, TRUE);
    // The shim fails for the subcommand named in SHIM_FAIL, if any.
    file_put_contents($this->scratch . '/bin/composer', <<<'SH'
#!/usr/bin/env bash
echo "$1" >> "$SHIM_LOG"
if [[ "${SHIM_FAIL:-}" == "$1" ]]; then
  exit 7
fi
exit 0
SH);
    chmod($this->scratch . '/bin/composer', 0700);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->scratch !== '' && is_dir($this->scratch)) {
      foreach (['/bin/composer', '/calls.log', '/summary.txt', '/workflow.yml', '/pre-push.sh'] as $file) {
        if (is_file($this->scratch . $file)) {
          unlink($this->scratch . $file);
        }
      }
      rmdir($this->scratch . '/bin');
      rmdir($this->scratch);
    }
    parent::tearDown();
  }

  /**
   * Which changed files make the gate run.
   *
   * @param string[] $files
   *   The changed files of a push.
   */
  #[DataProvider('scopeCases')]
  public function testScopeDecision(array $files, bool $needs_analysis, string $why): void {
    $args = implode(' ', array_map('escapeshellarg', $files));
    $result = $this->runBash(<<<BASH
source scripts/ci/publish-gates.lib.sh
publish_gates_files_need_static_analysis $args
BASH);
    $this->assertSame($needs_analysis ? 0 : 1, $result['exit'], $why);
  }

  /**
   * Data provider for testScopeDecision().
   */
  public static function scopeCases(): array {
    return [
      'module php' => [['web/modules/custom/ilas_seo/ilas_seo.module'], TRUE, 'A .module file is analysed.'],
      'test class' => [['web/modules/custom/ilas_seo/tests/src/Functional/EmptyTopicPageNotFoundTest.php'], TRUE, 'Test classes are analysed; PR #219 failed on one.'],
      'theme php' => [['web/themes/custom/b5subtheme/b5subtheme.theme'], TRUE, 'The .theme file is PHP even though theme paths skip the phpunit gates.'],
      'mixed' => [['docs/a.md', 'web/modules/custom/ilas_seo/src/ErrorPage.php'], TRUE, 'One analysed file is enough.'],
      'baseline' => [['phpstan-baseline.neon'], TRUE, 'A stale baseline entry fails PHPStan.'],
      'phpcs config' => [['phpcs.xml.dist'], TRUE, 'A ruleset change can fail unchanged files.'],
      'dependencies' => [['composer.lock'], TRUE, 'A dependency change alters what PHPStan resolves.'],
      'unknown change set' => [[], TRUE, 'No file list means the range is unknown; run.'],
      'docs only' => [['docs/a.md', 'README.md'], FALSE, 'Docs are not analysed.'],
      'theme assets only' => [['web/themes/custom/b5subtheme/scss/_a.scss', 'web/themes/custom/b5subtheme/js/a.js', 'web/themes/custom/b5subtheme/templates/page/html.html.twig'], FALSE, 'SCSS, JS and Twig are not analysed.'],
      'config only' => [['config/views.view.forms.yml'], FALSE, 'Exported config is not analysed.'],
      'php outside analysed trees' => [['scripts/tool.php'], FALSE, 'Only custom modules and themes are analysed.'],
    ];
  }

  /**
   * A PHPStan failure stops the push, after phpcs has run.
   */
  public function testGateBlocksWhenPhpstanFails(): void {
    $result = $this->runGate("gate_static_analysis web/modules/custom/ilas_seo/ilas_seo.module", 'phpstan');

    $this->assertSame(7, $result['exit'], 'The gate must exit with PHPStan\'s own exit code.');
    $this->assertSame(['phpcs', 'phpstan'], $result['calls']);
    $this->assertStringContainsString('phase=static_analysis_phpcs exit_code=0', $result['summary']);
    $this->assertStringContainsString('phase=static_analysis_phpstan exit_code=7', $result['summary']);
    $this->assertStringContainsString('composer phpstan', $result['output'], 'The failure block names the reproducer.');
  }

  /**
   * A phpcs failure stops the push before PHPStan runs.
   */
  public function testGateBlocksWhenPhpcsFails(): void {
    $result = $this->runGate("gate_static_analysis web/modules/custom/ilas_seo/ilas_seo.module", 'phpcs');

    $this->assertSame(7, $result['exit']);
    $this->assertSame(['phpcs'], $result['calls']);
    $this->assertStringContainsString('phase=static_analysis_phpcs exit_code=7', $result['summary']);
  }

  /**
   * Both checks run, in CI's order, and the gate passes when they pass.
   */
  public function testGatePassesWhenBothPass(): void {
    $result = $this->runGate("gate_static_analysis web/themes/custom/b5subtheme/b5subtheme.theme", '');

    $this->assertSame(0, $result['exit'], $result['output']);
    $this->assertSame(['phpcs', 'phpstan'], $result['calls']);
  }

  /**
   * With no file list the gate runs rather than assuming the push is safe.
   */
  public function testGateRunsWhenChangeSetIsUnknown(): void {
    $result = $this->runGate("gate_static_analysis", 'phpstan');

    $this->assertSame(7, $result['exit']);
    $this->assertSame(['phpcs', 'phpstan'], $result['calls']);
  }

  /**
   * A push with no analysed files skips both checks and records why.
   */
  public function testGateSkipsWhenNoAnalysedFilesChanged(): void {
    // The shim would fail PHPStan if it were called.
    $result = $this->runGate("gate_static_analysis docs/a.md web/themes/custom/b5subtheme/scss/_a.scss", 'phpstan');

    $this->assertSame(0, $result['exit'], $result['output']);
    $this->assertSame([], $result['calls'], 'Neither check may run for a docs/SCSS-only push.');
    $this->assertStringContainsString('phase_skipped=static_analysis no-analysed-files-changed', $result['summary']);
  }

  /**
   * The real hook, local preflight, workflow and lockfile agree.
   */
  public function testParityIsCleanForTheRepository(): void {
    $this->requireJq();
    $result = $this->runBash('bash scripts/ci/verify-gates-parity.sh');
    $this->assertSame(0, $result['exit'], $result['output']);
  }

  /**
   * A CI job nobody has classified fails parity and is named.
   *
   * The check that would have exposed "PHP Static Analysis" having no local
   * counterpart.
   */
  public function testParityFailsForAnUnclassifiedCiJob(): void {
    $this->requireJq();
    $workflow = file_get_contents(self::repoRoot() . '/.github/workflows/quality-gate.yml');
    file_put_contents(
      $this->scratch . '/workflow.yml',
      $workflow . "\n  brand-new-job:\n    name: Brand New Required Check\n    runs-on: ubuntu-latest\n"
    );

    $result = $this->runBash(
      'bash scripts/ci/verify-gates-parity.sh',
      ['PARITY_WORKFLOW_OVERRIDE' => $this->scratch . '/workflow.yml']
    );

    $this->assertSame(1, $result['exit'], $result['output']);
    $this->assertStringContainsString("CI job 'Brand New Required Check'", $result['output']);
  }

  /**
   * Dropping the static-analysis gate from the hook fails parity.
   */
  public function testParityFailsWhenTheHookLosesTheGate(): void {
    $this->requireJq();
    $hook = file_get_contents(self::repoRoot() . '/scripts/ci/pre-push-strict.sh');
    $stripped = implode("\n", array_filter(
      explode("\n", $hook),
      static fn (string $line): bool => !str_contains($line, 'gate_static_analysis'),
    ));
    file_put_contents($this->scratch . '/pre-push.sh', $stripped);

    $result = $this->runBash(
      'bash scripts/ci/verify-gates-parity.sh',
      ['PARITY_PREPUSH_OVERRIDE' => $this->scratch . '/pre-push.sh']
    );

    $this->assertSame(1, $result['exit'], $result['output']);
    $this->assertStringContainsString("'static_analysis' (gate_static_analysis) is required in 'pre-push'", $result['output']);
  }

  /**
   * Runs one gate call with the composer shim first on PATH.
   *
   * The summary file is redirected so a test run inside a real gate run
   * cannot write a failing phase into that run's summary.
   *
   * @return array{exit: int, output: string, calls: string[], summary: string}
   *   Exit code, combined output, composer subcommands called, summary file.
   */
  private function runGate(string $call, string $fail): array {
    $summary = $this->scratch . '/summary.txt';
    $log = $this->scratch . '/calls.log';
    $result = $this->runBash(
      <<<BASH
source scripts/ci/publish-gates.lib.sh
ILAS_PUBLISH_GATES_SUMMARY_FILE="$summary"
: > "\$ILAS_PUBLISH_GATES_SUMMARY_FILE"
$call
BASH,
      ['SHIM_LOG' => $log, 'SHIM_FAIL' => $fail],
      TRUE
    );
    $result['calls'] = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $result['summary'] = is_file($summary) ? (string) file_get_contents($summary) : '';
    return $result;
  }

  /**
   * Runs a bash snippet in the repository root.
   *
   * @return array{exit: int, output: string}
   *   Exit code and combined stdout and stderr.
   */
  private function runBash(string $snippet, array $env = [], bool $shim = FALSE): array {
    $path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
    if ($shim) {
      $path = $this->scratch . '/bin:' . $path;
    }
    $proc = proc_open(
      ['bash', '-c', $snippet . ' 2>&1'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
      self::repoRoot(),
      ['PATH' => $path, 'HOME' => getenv('HOME') ?: '/tmp'] + $env
    );
    if (!is_resource($proc)) {
      self::fail('Failed to spawn bash subprocess.');
    }
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($proc), 'output' => $output];
  }

  /**
   * Skips the test where jq, which the parity verifier needs, is missing.
   */
  private function requireJq(): void {
    $result = $this->runBash('command -v jq');
    if ($result['exit'] !== 0) {
      self::markTestSkipped('jq not available on this host.');
    }
  }

  /**
   * Repository root resolved from this test's location.
   */
  private static function repoRoot(): string {
    // __DIR__ = <repo>/web/modules/custom/ilas_site_assistant/tests/src/Unit.
    return dirname(__DIR__, 7);
  }

}
