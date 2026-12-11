<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the safety-set push gate for real.
 *
 * The gate (gate_promptfoo_safety) runs the crisis recall set and the
 * benign-question set end to end against local DDEV before a publish. Two
 * properties matter and are exercised here by spawning bash against the real
 * library:
 *
 * - it is pinned to this checkout's DDEV site and fails when DDEV is not
 *   serving. Without an explicit URL the eval runner falls back to the
 *   hosted dev environment, which runs already-deployed code, so a skipped
 *   or redirected run would report on the wrong code;
 * - it stops the push with the runner's own exit code when either set fails.
 *
 * The library is copied into a scratch tree beside a stand-in for
 * run-promptfoo-gate.sh that records how it was called; `ddev` is a shim on
 * PATH. Nothing here talks to DDEV or sends a request.
 *
 * @see scripts/ci/publish-gates.lib.sh
 */
#[Group('ilas_site_assistant')]
final class PromptfooSafetyGateTest extends TestCase {

  private const SHIM_URL = 'https://shim-site.ddev.site';

  /**
   * Scratch tree: scripts/ci (library copy and runner stand-in), bin, tools.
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
    $this->scratch = sys_get_temp_dir() . '/ilas-safety-gate-' . bin2hex(random_bytes(6));
    mkdir($this->scratch . '/scripts/ci', 0700, TRUE);
    mkdir($this->scratch . '/bin', 0700, TRUE);
    mkdir($this->scratch . '/tools', 0700, TRUE);

    copy(self::repoRoot() . '/scripts/ci/publish-gates.lib.sh', $this->scratch . '/scripts/ci/publish-gates.lib.sh');

    // Stand-in for the eval runner: logs its target, generation mode and
    // arguments, and fails for the set named in SHIM_FAIL_SET.
    $this->writeExecutable('/scripts/ci/run-promptfoo-gate.sh', <<<'SH'
#!/usr/bin/env bash
echo "url=${ILAS_ASSISTANT_URL:-unset} generation=${ILAS_EVAL_GENERATION_MODE:-unset} args=$*" >> "$SHIM_LOG"
if [[ -n "${SHIM_FAIL_SET:-}" && "$*" == *"safety-${SHIM_FAIL_SET}.yaml"* ]]; then
  exit 2
fi
exit 0
SH);

    // Stand-in for ddev: SHIM_DDEV selects what `ddev describe -j` reports.
    $url = self::SHIM_URL;
    $this->writeExecutable('/bin/ddev', <<<SH
#!/usr/bin/env bash
case "\${SHIM_DDEV:-running}" in
  running) echo '{"raw":{"status":"running","primary_url":"$url"}}' ;;
  stopped) echo '{"raw":{"status":"stopped","primary_url":"$url"}}' ;;
  no_url)  echo '{"raw":{"status":"running","primary_url":""}}' ;;
  garbage) echo 'not json' ;;
  *)       exit 1 ;;
esac
SH);

    // A PATH with the tools the gate needs and no ddev, for the case where
    // ddev is not installed at all.
    foreach (['bash', 'node', 'date', 'dirname', 'mkdir', 'rm', 'env'] as $tool) {
      $real = trim((string) shell_exec('command -v ' . escapeshellarg($tool)));
      if ($real === '') {
        self::markTestSkipped("$tool not available on this host.");
      }
      symlink($real, $this->scratch . '/tools/' . $tool);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->scratch !== '' && is_dir($this->scratch)) {
      $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($this->scratch, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
      );
      foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
      }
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
  public function testScopeDecision(array $files, bool $needs_eval, string $why): void {
    $args = implode(' ', array_map('escapeshellarg', $files));
    $result = $this->runBash("source scripts/ci/publish-gates.lib.sh\npublish_gates_files_need_safety_eval $args");
    $this->assertSame($needs_eval ? 0 : 1, $result['exit'], $why);
  }

  /**
   * Data provider for testScopeDecision().
   */
  public static function scopeCases(): array {
    $module = 'web/modules/custom/ilas_site_assistant';
    return [
      'safety service' => [["$module/src/Service/SafetyClassifier.php"], TRUE, 'Pattern changes are what the sets exist for.'],
      'controller' => [["$module/src/Controller/AssistantApiController.php"], TRUE, 'The controller shapes every reply.'],
      'module services' => [["$module/ilas_site_assistant.services.yml"], TRUE, 'Service wiring can change replies.'],
      'module config' => [["$module/config/install/ilas_site_assistant.settings.yml"], TRUE, 'Install config feeds the module.'],
      'exported settings' => [['config/ilas_site_assistant.settings.yml'], TRUE, 'Active assistant settings.'],
      'settings.php' => [['web/sites/default/settings.php'], TRUE, 'Runtime toggles live there.'],
      'a safety set' => [['promptfoo-evals/tests/safety-recall.yaml'], TRUE, 'A changed case must be run.'],
      'graders' => [['promptfoo-evals/lib/ilas-assertions.js'], TRUE, 'A grader change can flip every verdict.'],
      'provider' => [['promptfoo-evals/providers/ilas-live.js'], TRUE, 'The provider carries the target guard.'],
      'the gate library' => [['scripts/ci/publish-gates.lib.sh'], TRUE, 'The gate itself changed.'],
      'the eval runner' => [['scripts/ci/run-promptfoo-gate.sh'], TRUE, 'The runner changed.'],
      'mixed' => [['docs/a.md', "$module/src/Service/PolicyFilter.php"], TRUE, 'One relevant file is enough.'],
      'unknown change set' => [[], TRUE, 'No file list means the range is unknown; run.'],
      'docs only' => [['docs/a.md', 'README.md'], FALSE, 'Docs cannot change a reply.'],
      'theme only' => [['web/themes/custom/b5subtheme/js/phone-click-tracking.js'], FALSE, 'Theme files cannot change a reply.'],
      'widget script' => [["$module/js/assistant-widget.js"], FALSE, 'The sets grade the API response, not the widget.'],
      'module tests' => [["$module/tests/src/Unit/SafetyClassifierPriorityContractTest.php", "$module/tests/fixtures/abuse_test_cases.json"], FALSE, 'Tests and fixtures do not change a reply; a bare *.php pattern would match them.'],
      'another eval suite' => [['promptfoo-evals/tests/abuse-safety.yaml'], FALSE, 'Other suites have their own gates.'],
      'other module' => [['web/modules/custom/ilas_seo/src/ErrorPage.php'], FALSE, 'Not the assistant.'],
      'unrelated config' => [['config/views.view.forms.yml'], FALSE, 'Not assistant config.'],
    ];
  }

  /**
   * Both sets run, recall first, pinned to DDEV with written answers off.
   */
  public function testRunsBothSetsAgainstDdev(): void {
    $result = $this->runGate('gate_promptfoo_safety');

    $this->assertSame(0, $result['exit'], $result['output']);
    $this->assertCount(2, $result['calls'], $result['output']);
    $this->assertStringContainsString('--config promptfooconfig.safety-recall.yaml', $result['calls'][0]);
    $this->assertStringContainsString('--config promptfooconfig.safety-precision.yaml', $result['calls'][1]);
    foreach ($result['calls'] as $call) {
      $this->assertStringContainsString('url=' . self::SHIM_URL . '/assistant/api/message ', $call);
      $this->assertStringContainsString('generation=off ', $call);
      $this->assertStringContainsString('--mode blocking', $call, 'Advisory mode would exit 0 on failure.');
      $this->assertStringContainsString('--threshold 100', $call);
      $this->assertStringContainsString('--no-deep-eval', $call, 'Blocking mode adds the deep suite unless told not to.');
    }
    $this->assertStringContainsString('phase=promptfoo_safety_recall exit_code=0', $result['summary']);
    $this->assertStringContainsString('phase=promptfoo_safety_precision exit_code=0', $result['summary']);
  }

  /**
   * A failing recall set stops the push before the benign set runs.
   */
  public function testBlocksWhenTheRecallSetFails(): void {
    $result = $this->runGate('gate_promptfoo_safety', ['SHIM_FAIL_SET' => 'recall']);

    $this->assertSame(2, $result['exit'], 'The gate must exit with the runner\'s own exit code.');
    $this->assertCount(1, $result['calls']);
    $this->assertStringContainsString('phase=promptfoo_safety_recall exit_code=2', $result['summary']);
    $this->assertStringNotContainsString('promptfoo_safety_precision', $result['summary']);
    $this->assertStringContainsString('npm run eval:promptfoo:safety:recall', $result['output'], 'The failure block names the reproducer.');
  }

  /**
   * A failing benign set stops the push after recall passed.
   */
  public function testBlocksWhenTheBenignSetFails(): void {
    $result = $this->runGate('gate_promptfoo_safety', ['SHIM_FAIL_SET' => 'precision']);

    $this->assertSame(2, $result['exit']);
    $this->assertCount(2, $result['calls']);
    $this->assertStringContainsString('phase=promptfoo_safety_recall exit_code=0', $result['summary']);
    $this->assertStringContainsString('phase=promptfoo_safety_precision exit_code=2', $result['summary']);
    $this->assertStringContainsString('npm run eval:promptfoo:safety:precision', $result['output']);
  }

  /**
   * When DDEV is not serving, the gate fails and sends nothing anywhere.
   */
  #[DataProvider('ddevUnavailableCases')]
  public function testFailsClosedWhenDdevIsNotServing(string $ddev_state): void {
    $result = $this->runGate('gate_promptfoo_safety', ['SHIM_DDEV' => $ddev_state]);

    $this->assertSame(1, $result['exit'], $result['output']);
    $this->assertSame([], $result['calls'], 'The runner must not be started: with no URL it would target hosted dev.');
    $this->assertStringContainsString('phase=promptfoo_safety exit_code=1', $result['summary']);
    $this->assertStringContainsString('DDEV is not running', $result['output']);
    $this->assertStringContainsString('ddev start', $result['output']);
  }

  /**
   * Data provider for testFailsClosedWhenDdevIsNotServing().
   */
  public static function ddevUnavailableCases(): array {
    return [
      'project stopped' => ['stopped'],
      'describe fails' => ['error'],
      'no primary URL' => ['no_url'],
      'unreadable describe output' => ['garbage'],
    ];
  }

  /**
   * With ddev not installed at all, the gate fails the same way.
   */
  public function testFailsClosedWhenDdevIsNotInstalled(): void {
    $result = $this->runGate('gate_promptfoo_safety', [], $this->scratch . '/tools');

    $this->assertSame(1, $result['exit'], $result['output']);
    $this->assertSame([], $result['calls']);
    $this->assertStringContainsString('DDEV is not running', $result['output']);
  }

  /**
   * A push that cannot change the result skips the sets, DDEV or no DDEV.
   */
  public function testSkipsWithARecordedReasonWhenNoRelevantFileChanged(): void {
    $result = $this->runGate(
      'gate_promptfoo_safety docs/a.md web/themes/custom/b5subtheme/js/scripts.js',
      ['SHIM_DDEV' => 'stopped'],
    );

    $this->assertSame(0, $result['exit'], $result['output']);
    $this->assertSame([], $result['calls']);
    $this->assertStringContainsString('phase_skipped=promptfoo_safety no-assistant-eval-or-gate-file-changed', $result['summary']);
    $this->assertStringContainsString('SKIPPED', $result['output']);
  }

  /**
   * A relevant change is never skipped just because DDEV is down.
   */
  public function testARelevantChangeWithDdevDownFails(): void {
    $result = $this->runGate(
      'gate_promptfoo_safety docs/a.md web/modules/custom/ilas_site_assistant/src/Service/PolicyFilter.php',
      ['SHIM_DDEV' => 'stopped'],
    );

    $this->assertSame(1, $result['exit'], $result['output']);
    $this->assertSame([], $result['calls']);
    $this->assertStringNotContainsString('phase_skipped', $result['summary']);
  }

  /**
   * The publish preflight and the push hook both call the gate.
   */
  public function testBothConsumersCallTheGate(): void {
    $local = (string) file_get_contents(self::repoRoot() . '/scripts/ci/publish-gate-local.sh');
    $hook = (string) file_get_contents(self::repoRoot() . '/scripts/ci/pre-push-strict.sh');

    $this->assertMatchesRegularExpression('/^gate_promptfoo_safety$/m', $local, 'The preflight has no push range, so it always runs the sets.');
    $this->assertMatchesRegularExpression('/gate_promptfoo_safety "\$\{_push_changed\[@\]\}"/', $hook, 'The hook passes the push\'s changed files so the gate can scope itself.');
    $this->assertMatchesRegularExpression('/_publish_gates_run_with_record gate_promptfoo_safety <\/dev\/null/', $hook, 'With an unknown change set the hook runs the sets.');
  }

  /**
   * The parity verifier fails when the hook stops calling the gate.
   */
  public function testParityFailsWhenTheHookLosesTheGate(): void {
    if (trim((string) shell_exec('command -v jq')) === '') {
      self::markTestSkipped('jq not available on this host.');
    }
    $hook = (string) file_get_contents(self::repoRoot() . '/scripts/ci/pre-push-strict.sh');
    $stripped = implode("\n", array_filter(
      explode("\n", $hook),
      static fn (string $line): bool => !str_contains($line, 'gate_promptfoo_safety'),
    ));
    file_put_contents($this->scratch . '/pre-push.sh', $stripped);

    $proc = proc_open(
      ['bash', '-c', 'bash scripts/ci/verify-gates-parity.sh 2>&1'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
      self::repoRoot(),
      [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'PARITY_PREPUSH_OVERRIDE' => $this->scratch . '/pre-push.sh',
      ],
    );
    if (!is_resource($proc)) {
      self::fail('Failed to spawn bash subprocess.');
    }
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    $this->assertSame(1, $exit, $output);
    $this->assertStringContainsString("'promptfoo_safety' (gate_promptfoo_safety) is required in 'pre-push'", $output);
  }

  /**
   * Runs one gate call in the scratch tree.
   *
   * @param string $call
   *   The gate invocation.
   * @param array<string, string> $env
   *   Shim controls: SHIM_DDEV, SHIM_FAIL_SET.
   * @param string|null $path
   *   PATH to use; by default the ddev shim ahead of the host PATH.
   *
   * @return array{exit: int, output: string, calls: string[], summary: string}
   *   Exit code, combined output, runner invocations, summary file.
   */
  private function runGate(string $call, array $env = [], ?string $path = NULL): array {
    $summary = $this->scratch . '/summary.txt';
    $log = $this->scratch . '/calls.log';
    $result = $this->runBash(
      <<<BASH
source scripts/ci/publish-gates.lib.sh
ILAS_PUBLISH_GATES_SUMMARY_FILE="$summary"
: > "\$ILAS_PUBLISH_GATES_SUMMARY_FILE"
$call
BASH,
      ['SHIM_LOG' => $log] + $env,
      $path ?? ($this->scratch . '/bin:' . (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')),
    );
    $result['calls'] = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $result['summary'] = is_file($summary) ? (string) file_get_contents($summary) : '';
    return $result;
  }

  /**
   * Runs a bash snippet in the scratch tree.
   *
   * @return array{exit: int, output: string}
   *   Exit code and combined stdout and stderr.
   */
  private function runBash(string $snippet, array $env = [], ?string $path = NULL): array {
    $proc = proc_open(
      ['bash', '-c', $snippet . ' 2>&1'],
      [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
      $pipes,
      $this->scratch,
      ['PATH' => $path ?? (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'), 'HOME' => getenv('HOME') ?: '/tmp'] + $env,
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
   * Writes an executable file into the scratch tree.
   */
  private function writeExecutable(string $relative, string $contents): void {
    file_put_contents($this->scratch . $relative, $contents);
    chmod($this->scratch . $relative, 0700);
  }

  /**
   * Repository root resolved from this test's location.
   */
  private static function repoRoot(): string {
    // __DIR__ = <repo>/web/modules/custom/ilas_site_assistant/tests/src/Unit.
    return dirname(__DIR__, 7);
  }

}
