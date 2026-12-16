<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Commands;

use Drupal\ilas_site_assistant\Service\PassageBuilder;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the assistant's passage store.
 */
final class PassageCommands extends DrushCommands {

  /**
   * Constructs a PassageCommands handler.
   */
  public function __construct(
    protected PassageBuilder $passageBuilder,
  ) {
    parent::__construct();
  }

  /**
   * Rebuild the passages of every approved page, or of one page.
   *
   * Rows are compared with the pages: only new, changed and no longer wanted
   * rows are written, so the command is safe to run at any time and a second
   * run reports nothing to do.
   *
   * @param array $options
   *   Command options.
   *
   * @command ilas:passages-rebuild
   * @aliases passages-rebuild
   * @option host Node id of one page to rebuild.
   * @option dry-run Report what would change without writing.
   * @usage ilas:passages-rebuild --dry-run
   *   Show how many passages would be created, changed and removed.
   * @usage ilas:passages-rebuild --host=123
   *   Rebuild the passages of page 123.
   */
  public function rebuild(array $options = ['host' => NULL, 'dry-run' => FALSE]): int {
    $host = $options['host'] ?? NULL;
    if ($host !== NULL && (!is_numeric($host) || (int) $host < 1)) {
      fwrite(STDERR, "--host must be a node id.\n");
      return 1;
    }
    $dry_run = (bool) ($options['dry-run'] ?? FALSE);

    try {
      $totals = $this->passageBuilder->rebuildAll($host === NULL ? NULL : (int) $host, $dry_run);
    }
    catch (\Throwable $throwable) {
      fwrite(STDERR, sprintf("Passage rebuild failed: %s\n", $throwable->getMessage()));
      return 1;
    }

    $this->output()->writeln((string) json_encode(['dry_run' => $dry_run] + $totals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return 0;
  }

}
