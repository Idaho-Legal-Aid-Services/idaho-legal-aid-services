<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Tests\ilas_site_assistant\Traits\ThrowawayRepositoryTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs the pre-push hook for a real push from a linked worktree.
 *
 * Git hands a hook GIT_DIR there. On 2027-01-02 the hook passed it on to its
 * gates, and the unit tests that build throwaway repositories wrote to the
 * config that every checkout of the real one shares. Here the real hook runs
 * with a stand-in gate library: each gate does what those tests do, "git
 * config" in a repository of its own.
 */
#[Group('ilas_site_assistant')]
final class PrePushHookWorktreeTest extends TestCase {

  use ThrowawayRepositoryTrait;

  /**
   * Directory holding everything for one test.
   */
  private string $base;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['git', 'bash'] as $command) {
      if (trim((string) shell_exec('command -v ' . $command)) === '') {
        $this->markTestSkipped($command . ' is required.');
      }
    }
    $this->forgetGitHookEnvironment();

    $this->base = sys_get_temp_dir() . '/ilas-pre-push-' . bin2hex(random_bytes(6));
    $this->write('main/scripts/git/common.sh', '');
    $this->write('main/scripts/ci/publish-gates.lib.sh', $this->gateLibrary());
    $this->write('hooks/pre-push', (string) file_get_contents(dirname(__DIR__, 7) . '/scripts/ci/pre-push-strict.sh'));
    chmod($this->base . '/hooks/pre-push', 0755);

    $this->shell('git init -q --bare backup.git && git init -q -b master main');
    $this->shell('git add -A && git -c user.name=Author -c user.email=author@example.test commit -q --no-verify -m initial', 'main');
    $this->shell('git config user.name Author && git config core.hooksPath ' . escapeshellarg($this->base . '/hooks') . ' && git remote add backup ../backup.git', 'main');
    $this->shell('git worktree add -q -b topic ../linked', 'main');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->base) && is_dir($this->base)) {
      shell_exec('rm -rf ' . escapeshellarg($this->base));
    }
    parent::tearDown();
  }

  /**
   * A push from a linked worktree leaves the shared repository alone.
   */
  public function testGatesCannotWriteToTheRepositoryBeingPushed(): void {
    $config = (string) file_get_contents($this->base . '/main/.git/config');

    [$status, $output] = $this->shell('ILAS_ASSISTANT_URL=https://site.test git push -q backup topic', 'linked');

    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('Strict pre-push gate PASSED.', $output);
    $this->assertStringContainsString('gate_vc_pure GIT_DIR=unset', $output);
    $this->assertStringNotContainsString($this->base . '/main/.git', $output);
    $this->assertSame($config, (string) file_get_contents($this->base . '/main/.git/config'));
    $this->assertSame(
      $this->shell('git rev-parse topic', 'main')[1],
      $this->shell('git rev-parse topic', 'backup.git')[1],
      'The branch reached the remote.',
    );
  }

  /**
   * A gate library whose gates use git the way the unit tests do.
   */
  private function gateLibrary(): string {
    return <<<'BASH'
publish_gates_init_run() { :; }
publish_gates_install_summary_trap() { :; }
publish_gates_record_skip() { :; }
publish_gates_record_drift() { :; }
publish_gates_files_are_push_safe() { return 1; }
_publish_gates_run_with_record() {
  echo "$1 GIT_DIR=${GIT_DIR:-unset}"
  local own
  own="$(mktemp -d)"
  (cd "$own" && git init -q && git config user.name Tester)
  rm -rf "$own"
}
BASH;
  }

  /**
   * Writes a file below the base directory.
   */
  private function write(string $path, string $contents): void {
    $full = $this->base . '/' . $path;
    if (!is_dir(dirname($full))) {
      mkdir(dirname($full), 0777, TRUE);
    }
    file_put_contents($full, $contents);
  }

  /**
   * Runs a shell command in a directory below the base directory.
   *
   * @return array{0: int, 1: string}
   *   The exit status and the combined output.
   */
  private function shell(string $command, string $directory = ''): array {
    $lines = [];
    $status = 0;
    exec('cd ' . escapeshellarg($this->base . '/' . $directory) . ' && { ' . $command . '; } 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
  }

}
