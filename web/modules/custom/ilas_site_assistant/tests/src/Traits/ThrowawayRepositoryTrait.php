<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Traits;

/**
 * For tests that build a git repository of their own.
 */
trait ThrowawayRepositoryTrait {

  /**
   * Makes git find the repository from the directory it runs in.
   *
   * Git hands a hook GIT_DIR when it runs in a linked worktree. Inherited by
   * a test, it sends "git config" and "git commit" to the real repository
   * instead of the throwaway one. Call this before the first git command.
   */
  protected function forgetGitHookEnvironment(): void {
    foreach (explode("\n", trim((string) shell_exec('git rev-parse --local-env-vars'))) as $name) {
      if ($name !== '') {
        putenv($name);
      }
    }
  }

}
