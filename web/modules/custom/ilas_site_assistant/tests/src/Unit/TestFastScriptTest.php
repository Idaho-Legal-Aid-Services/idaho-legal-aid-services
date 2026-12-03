<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs scripts/ci/test-fast.sh, the command behind "npm run test:fast".
 *
 * The script and the gate library are copied into a throwaway repository
 * whose phpunit, node and npm are stand-ins that record how they were called
 * and exit as the test tells them to. What is checked is the behaviour the
 * pre-commit hook relies on: every suite runs, any failing suite refuses the
 * commit, and commits that stage no custom code are not slowed down.
 */
#[Group('ilas_site_assistant')]
final class TestFastScriptTest extends TestCase {

  /**
   * The throwaway repository.
   */
  private string $work;

  /**
   * File the stand-in tools append their invocations to.
   */
  private string $log;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (trim((string) shell_exec('command -v git')) === '' || trim((string) shell_exec('command -v bash')) === '') {
      $this->markTestSkipped('git and bash are required.');
    }

    $this->work = sys_get_temp_dir() . '/ilas-test-fast-' . bin2hex(random_bytes(6));
    $this->log = $this->work . '/calls.log';
    mkdir($this->work . '/scripts/ci', 0777, TRUE);
    mkdir($this->work . '/vendor/bin', 0777, TRUE);
    mkdir($this->work . '/shims', 0777, TRUE);
    mkdir($this->work . '/web/modules/custom/example', 0777, TRUE);
    mkdir($this->work . '/docs', 0777, TRUE);

    $scripts = dirname(__DIR__, 7) . '/scripts/ci';
    foreach (['test-fast.sh', 'publish-gates.lib.sh'] as $script) {
      copy($scripts . '/' . $script, $this->work . '/scripts/ci/' . $script);
    }

    // Each stand-in records its name, the git index it was handed and its
    // arguments, then exits with the status named in its own variable.
    $this->writeTool($this->work . '/vendor/bin/phpunit', 'phpunit', 'FAKE_PHPUNIT_EXIT');
    $this->writeTool($this->work . '/shims/node', 'node', 'FAKE_NODE_EXIT');
    $this->writeTool($this->work . '/shims/npm', 'npm', 'FAKE_NPM_EXIT');

    $this->shell('git init -q -b master', $this->work);
    $this->shell('git config user.name Tester && git config user.email tester@example.test && git config commit.gpgsign false', $this->work);
    file_put_contents($this->work . '/.gitignore', "calls.log\n");
    file_put_contents($this->work . '/docs/notes.md', "notes\n");
    file_put_contents($this->work . '/web/modules/custom/example/example.js', "// one\n");
    $this->shell('git add -A && git commit -q --no-verify -m initial', $this->work);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->work) && is_dir($this->work)) {
      shell_exec('rm -rf ' . escapeshellarg($this->work));
    }
    parent::tearDown();
  }

  /**
   * Writes an executable stand-in for a test runner.
   */
  private function writeTool(string $path, string $name, string $exitVariable): void {
    file_put_contents($path, "#!/usr/bin/env bash\n"
      . 'echo "' . $name . ' index=${GIT_INDEX_FILE:-unset} $*" >> ' . escapeshellarg($this->log) . "\n"
      . 'exit "${' . $exitVariable . ":-0}\"\n");
    chmod($path, 0755);
  }

  /**
   * Runs a shell command in the repository.
   *
   * @return array{0: int, 1: string}
   *   The exit status and the combined output.
   */
  private function shell(string $command, string $cwd): array {
    $lines = [];
    $status = 0;
    exec('cd ' . escapeshellarg($cwd) . ' && env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE ' . 'bash -c ' . escapeshellarg($command) . ' 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
  }

  /**
   * Runs test-fast.sh with the stand-in tools first on the PATH.
   *
   * @param string $arguments
   *   Arguments for the script.
   * @param array<string, string> $environment
   *   Extra environment variables.
   *
   * @return array{0: int, 1: string}
   *   The exit status and the combined output.
   */
  private function runScript(string $arguments = '', array $environment = []): array {
    $assignments = 'PATH=' . escapeshellarg($this->work . '/shims') . ':"$PATH"';
    foreach ($environment as $name => $value) {
      $assignments .= ' ' . $name . '=' . escapeshellarg($value);
    }

    return $this->shell($assignments . ' bash scripts/ci/test-fast.sh ' . $arguments, $this->work);
  }

  /**
   * Returns what the stand-in tools recorded.
   */
  private function calls(): string {
    return is_file($this->log) ? (string) file_get_contents($this->log) : '';
  }

  /**
   * A green run executes both phpunit suites and all three node suites.
   */
  public function testRunsEveryFastSuite(): void {
    [$status, $output] = $this->runScript();

    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('test:fast PASS', $output);
    $calls = $this->calls();
    $this->assertStringContainsString('-c phpunit.pure.xml', $calls);
    $this->assertStringContainsString('--testsuite custom-unit', $calls);
    $this->assertStringContainsString('run-assistant-widget-hardening.mjs', $calls);
    $this->assertStringContainsString('run-assistant-widget-generation-sources.mjs', $calls);
    $this->assertStringContainsString('test:assistant:js', $calls);
  }

  /**
   * A failing phpunit suite fails the command.
   */
  public function testFailingPhpunitSuiteFails(): void {
    [$status, $output] = $this->runScript('', ['FAKE_PHPUNIT_EXIT' => '1']);

    $this->assertNotSame(0, $status, $output);
    $this->assertStringNotContainsString('test:fast PASS', $output);
    $this->assertStringContainsString('FAIL: VC-PURE phpunit suite', $output);
  }

  /**
   * A failing node suite fails the command even when phpunit is green.
   */
  public function testFailingNodeSuiteFails(): void {
    [$status, $output] = $this->runScript('', ['FAKE_NPM_EXIT' => '1']);

    $this->assertNotSame(0, $status, $output);
    $this->assertStringNotContainsString('test:fast PASS', $output);
    $this->assertStringContainsString('phpunit', $this->calls());
  }

  /**
   * A commit that stages only documentation runs no suite.
   */
  public function testStagedModeSkipsWhenNoCustomCodeIsStaged(): void {
    file_put_contents($this->work . '/docs/notes.md', "changed\n");
    $this->shell('git add docs/notes.md', $this->work);

    [$status, $output] = $this->runScript('--staged', ['FAKE_PHPUNIT_EXIT' => '1']);

    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('no custom code staged', $output);
    $this->assertSame('', $this->calls());
  }

  /**
   * A commit that stages custom code is refused when a suite fails.
   */
  public function testStagedModeRunsAndFailsWhenCustomCodeIsStaged(): void {
    file_put_contents($this->work . '/web/modules/custom/example/example.js', "// two\n");
    $this->shell('git add web/modules/custom/example/example.js', $this->work);

    [$status, $output] = $this->runScript('--staged', ['FAKE_PHPUNIT_EXIT' => '1']);
    $this->assertNotSame(0, $status, $output);
    $this->assertStringContainsString('-c phpunit.pure.xml', $this->calls());

    [$status, $output] = $this->runScript('--staged');
    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('test:fast PASS', $output);
  }

  /**
   * The suites never inherit the hook's git index.
   *
   * Unit tests that build throwaway repositories would otherwise stage their
   * fixture files into the real index during a commit.
   */
  public function testSuitesDoNotInheritTheHookGitEnvironment(): void {
    file_put_contents($this->work . '/web/modules/custom/example/example.js', "// three\n");
    $this->shell('git add web/modules/custom/example/example.js', $this->work);

    // Mirrors what git exports to a pre-commit hook.
    [$status, $output] = $this->shell(
      'export PATH=' . escapeshellarg($this->work . '/shims') . ':"$PATH"'
      . ' GIT_DIR=' . escapeshellarg($this->work . '/.git')
      . ' GIT_INDEX_FILE=' . escapeshellarg($this->work . '/.git/index')
      . ' && bash scripts/ci/test-fast.sh --staged',
      $this->work
    );

    $this->assertSame(0, $status, $output);
    $calls = $this->calls();
    $this->assertStringContainsString('index=unset', $calls);
    $this->assertStringNotContainsString('index=' . $this->work, $calls);
  }

  /**
   * The documented escape hatch skips the staged run and says so.
   */
  public function testSkipVariableSkipsTheStagedRun(): void {
    file_put_contents($this->work . '/web/modules/custom/example/example.js', "// four\n");
    $this->shell('git add web/modules/custom/example/example.js', $this->work);

    [$status, $output] = $this->runScript('--staged', ['ILAS_SKIP_FAST_TESTS' => '1', 'FAKE_PHPUNIT_EXIT' => '1']);

    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('test:fast SKIPPED', $output);
    $this->assertSame('', $this->calls());
  }

}
