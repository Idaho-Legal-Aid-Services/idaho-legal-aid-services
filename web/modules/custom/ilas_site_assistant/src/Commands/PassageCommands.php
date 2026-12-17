<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Commands;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\ilas_site_assistant\Service\PassageBuilder;
use Drupal\ilas_site_assistant\Service\PdfPassageBuilder;
use Drupal\ilas_site_assistant\Service\PdfSignOffRegister;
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
    protected PdfPassageBuilder $pdfPassageBuilder,
    protected PdfSignOffRegister $pdfSignOffRegister,
    protected ModuleExtensionList $moduleList,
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

  /**
   * Rebuild the passages of the signed-off PDFs, or of one document.
   *
   * A PDF has passages only while its staff sign-off is current and it is
   * attached to an approved item on an approved page. A file is read (through
   * the search server's extract handler) only when the document has no
   * passages yet or its file changed; --extract reads every one again.
   *
   * @param array $options
   *   Command options.
   *
   * @command ilas:pdf-passages-rebuild
   * @aliases pdf-passages-rebuild
   * @option media Media id of one document to rebuild.
   * @option dry-run Report what would change without reading or writing.
   * @option extract Read every qualifying PDF again.
   * @usage ilas:pdf-passages-rebuild --dry-run
   *   Show how many PDF passages would be created, changed and removed.
   */
  public function rebuildPdf(array $options = ['media' => NULL, 'dry-run' => FALSE, 'extract' => FALSE]): int {
    $media = $options['media'] ?? NULL;
    if ($media !== NULL && (!is_numeric($media) || (int) $media < 1)) {
      fwrite(STDERR, "--media must be a media id.\n");
      return 1;
    }
    if (!$this->pdfPassageBuilder->isReady()) {
      fwrite(STDERR, "The passage store or the sign-off fields are not installed on this site yet.\n");
      return 1;
    }
    $dry_run = (bool) ($options['dry-run'] ?? FALSE);

    $totals = $this->pdfPassageBuilder->syncAll($media === NULL ? NULL : (int) $media, $dry_run, (bool) ($options['extract'] ?? FALSE));
    $this->output()->writeln((string) json_encode(['dry_run' => $dry_run] + $totals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $totals['failed'] === [] ? 0 : 1;
  }

  /**
   * Write a list of staff decisions on PDFs to the documents.
   *
   * Without --file it writes the site lead's review of 10 December 2026,
   * which ships with the module. A document that already carries a decision
   * is left alone unless --force is given.
   *
   * @param array $options
   *   Command options.
   *
   * @command ilas:pdf-signoff-import
   * @aliases pdf-signoff-import
   * @option file Path of a decisions file (JSON) to use instead.
   * @option dry-run Report what would be set without writing.
   * @option force Also overwrite documents that already carry a decision.
   * @usage ilas:pdf-signoff-import --dry-run
   *   Show how many documents would get a decision.
   */
  public function importSignOff(array $options = ['file' => NULL, 'dry-run' => FALSE, 'force' => FALSE]): int {
    $file = $options['file'] ?? NULL;
    $path = is_string($file) && $file !== ''
      ? $file
      : $this->moduleList->getPath('ilas_site_assistant') . '/data/pdf-sign-off-2026-12-10.json';
    $list = is_readable($path) ? json_decode((string) file_get_contents($path), TRUE) : NULL;
    if (!is_array($list)) {
      fwrite(STDERR, sprintf("The decisions file %s cannot be read.\n", $path));
      return 1;
    }
    $dry_run = (bool) ($options['dry-run'] ?? FALSE);

    try {
      $report = $this->pdfSignOffRegister->import($list, $dry_run, (bool) ($options['force'] ?? FALSE));
    }
    catch (\Throwable $throwable) {
      fwrite(STDERR, sprintf("Sign-off import failed: %s\n", $throwable->getMessage()));
      return 1;
    }
    if (!$dry_run && $report['set'] > 0) {
      $this->pdfPassageBuilder->markDirty();
    }
    $this->output()->writeln((string) json_encode(['dry_run' => $dry_run] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return 0;
  }

  /**
   * Show where the PDF sign-offs stand.
   *
   * Lists the documents whose sign-off lapses soon and the documents marked
   * "may be quoted" that the assistant does not read today, with the reason.
   *
   * @command ilas:pdf-signoff-status
   * @aliases pdf-signoff-status
   */
  public function signOffStatus(): int {
    $this->output()->writeln((string) json_encode($this->pdfSignOffRegister->status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return 0;
  }

}
