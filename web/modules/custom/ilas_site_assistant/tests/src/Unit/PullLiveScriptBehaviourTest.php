<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs scripts/pull-live.sh against stand-ins for DDEV and Terminus.
 *
 * The script copies the live database into local DDEV. On 2026-12-03 it
 * refused to start against a running project: its preflight searched the text
 * of `ddev status` for the word "running", and DDEV v1.24 prints "OK" there.
 * Nothing ran the script, so nothing noticed.
 *
 * Here the real script runs in a temporary copy of the project layout, with a
 * fake `ddev` and a fake `terminus` that record every call. The fake
 * `ddev status` prints the table DDEV v1.24.7 prints, so a check that goes
 * back to reading that table fails the first test.
 */
#[Group('ilas_site_assistant')]
final class PullLiveScriptBehaviourTest extends TestCase {

  /**
   * Directory holding everything for one test.
   */
  private string $base;

  /**
   * The stand-in checkout the script runs from.
   */
  private string $work;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bash', 'python3'] as $command) {
      if (trim((string) shell_exec('command -v ' . $command)) === '') {
        $this->markTestSkipped($command . ' is required.');
      }
    }

    $this->base = sys_get_temp_dir() . '/ilas-pull-live-' . bin2hex(random_bytes(6));
    $this->work = $this->base . '/work';

    $this->write(
      $this->work . '/scripts/pull-live.sh',
      (string) file_get_contents(dirname(__DIR__, 7) . '/scripts/pull-live.sh'),
    );
    // The script reads its settings from a file beside it.
    $this->write(
      $this->work . '/scripts/pull-live.conf',
      'TERMINUS=' . escapeshellarg($this->base . '/bin/terminus') . "\nMIN_DISK_MB=1\n",
    );
    $this->write($this->work . '/.ddev/config.yaml', "database:\n    type: mariadb\n    version: \"10.6\"\n");

    foreach (['ddev' => $this->fakeDdev(), 'terminus' => $this->fakeTerminus()] as $name => $script) {
      $this->write($this->base . '/bin/' . $name, $script);
      chmod($this->base . '/bin/' . $name, 0755);
    }

    $this->scenario('status_table', $this->statusTableFromDdev124());
    $this->scenario('counts', "resource:39\nstandard_page:29\nusers:12\n");
    $this->ddevReports('running');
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
   * A running project is recognised although the status table says "OK".
   */
  public function testRunningProjectIsRecognisedWhateverTheStatusTableSays(): void {
    $this->assertStringNotContainsString(
      'running',
      $this->statusTableFromDdev124(),
      'The stand-in must print what DDEV v1.24 prints: no "running" anywhere in the table.',
    );

    [$status, $output] = $this->pullLive('--no-files --force');

    $this->assertSame(0, $status, $output);
    $this->assertStringContainsString('DDEV is running', $output);
    $this->assertStringContainsString('All content counts match', $output);

    $snapshot = $this->position('ddev snapshot');
    $download = $this->position('terminus backup:get idaho-legal-aid-services.live --element=db');
    $import = $this->position('ddev import-db');
    $updates = $this->position('ddev drush updatedb -y');
    $rebuild = $this->position('ddev drush cache:rebuild');
    $this->assertLessThan($download, $snapshot, 'The local database is snapshotted before anything is downloaded.');
    $this->assertLessThan($import, $download);
    $this->assertLessThan($updates, $import);
    $this->assertLessThan($rebuild, $updates);
  }

  /**
   * A stopped project stops the script before it changes anything.
   */
  public function testStoppedProjectStopsBeforeAnythingChanges(): void {
    $this->ddevReports('stopped');

    [$status, $output] = $this->pullLive('--no-files --force');

    $this->assertSame(1, $status, $output);
    $this->assertStringContainsString('DDEV project is not running (DDEV reports: stopped).', $output);
    $this->assertStringContainsString('ddev start', $output);
    $this->assertNothingWasChanged();
  }

  /**
   * Ways DDEV can fail to say what state the project is in.
   *
   * @return array<string, array{0: string|null}>
   *   What `ddev describe -j` prints, or NULL when the command itself fails.
   */
  public static function unreadableStatusProvider(): array {
    return [
      'describe fails' => [NULL],
      'not JSON' => ["Failed to describe project: could not connect to docker\n"],
      'JSON without a status' => ["{\"raw\": {\"name\": \"ilas-pantheon\"}}\n"],
    ];
  }

  /**
   * No readable status is treated as not running.
   */
  #[DataProvider('unreadableStatusProvider')]
  public function testUnreadableStatusStopsBeforeAnythingChanges(?string $describeOutput): void {
    if ($describeOutput === NULL) {
      $this->scenario('describe_fails', "1\n");
    }
    else {
      $this->scenario('describe_json', $describeOutput);
    }

    [$status, $output] = $this->pullLive('--no-files --force');

    $this->assertSame(1, $status, $output);
    $this->assertStringContainsString('DDEV project is not running (DDEV reports: no status).', $output);
    $this->assertNothingWasChanged();
  }

  /**
   * Live's old configuration export is not copied, and a local one is kept.
   *
   * Live's files folder holds sync/, a configuration export from 2025. Copied
   * into the local files folder on 2026-12-13, its robotstxt.settings.yml made
   * RobotsTxtCrawlerPolicyContractTest fail for every session on the checkout.
   */
  public function testFilesAreCopiedWithoutLivesConfigExport(): void {
    foreach (['tar', 'rsync'] as $command) {
      if (trim((string) shell_exec('command -v ' . $command)) === '') {
        $this->markTestSkipped($command . ' is required.');
      }
    }
    $live = $this->base . '/fake/live_files/files_live';
    $this->write($live . '/2026-12/guide.pdf', 'guide from live');
    $this->write($live . '/sync/robotstxt.settings.yml', 'stale export from live');
    $this->write($live . '/sync/system.site.yml', 'stale export from live');
    $this->write($live . '/media/sync/photo.jpg', 'a folder that merely shares the name');
    $local = $this->work . '/web/sites/default/files';
    $this->write($local . '/old-upload.txt', 'no longer on live');
    $this->write($local . '/sync/robotstxt.settings.yml', 'local export');

    [$status, $output] = $this->pullLive('--no-db --force');

    $this->assertSame(0, $status, $output);
    $this->assertSame('guide from live', file_get_contents($local . '/2026-12/guide.pdf'));
    $this->assertFileExists($local . '/media/sync/photo.jpg', 'Only the top-level sync folder is left out.');
    $this->assertFileDoesNotExist($local . '/old-upload.txt', 'Files that are gone from live are removed locally.');
    $this->assertSame('local export', file_get_contents($local . '/sync/robotstxt.settings.yml'), 'A local export is not replaced.');
    $this->assertFileDoesNotExist($local . '/sync/system.site.yml', "Live's export is not copied.");
    foreach ($this->calls() as $call) {
      $this->assertStringStartsNotWith('ddev import-db', $call, 'With --no-db the database is left alone.');
    }
  }

  /**
   * The stand-in for the ddev command.
   */
  private function fakeDdev(): string {
    return <<<'BASH'
#!/usr/bin/env bash
# Records the call, then answers from the scenario files in $FAKE.
printf 'ddev %s\n' "$*" >> "$FAKE/calls.log"
case "$1" in
  status) cat "$FAKE/status_table" ;;
  describe)
    if [[ -f "$FAKE/describe_fails" ]]; then
      echo "Failed to describe project" >&2
      exit 1
    fi
    cat "$FAKE/describe_json"
    ;;
  drush)
    if [[ "$2" == "ev" ]]; then
      cat "$FAKE/counts"
    fi
    ;;
esac
BASH;
  }

  /**
   * The stand-in for the terminus command.
   */
  private function fakeTerminus(): string {
    return <<<'BASH'
#!/usr/bin/env bash
# Records the call, then answers as Pantheon would for a healthy site.
printf 'terminus %s\n' "$*" >> "$FAKE/calls.log"
case "$1" in
  auth:whoami) echo "tester@example.test" ;;
  backup:get)
    for argument in "$@"; do
      if [[ "$argument" == --to=* ]]; then
        if [[ " $* " == *" --element=files "* ]]; then
          tar -czf "${argument#--to=}" -C "$FAKE/live_files" files_live
        else
          echo "database dump" > "${argument#--to=}"
        fi
      fi
    done
    ;;
  drush) cat "$FAKE/counts" ;;
esac
BASH;
  }

  /**
   * What `ddev status` prints for a running project on DDEV v1.24.7.
   */
  private function statusTableFromDdev124(): string {
    return <<<'TABLE'
┌──────────────────────────────────────────────────────────────────────────┐
│ Project: ilas-pantheon ~/idaho-legal-aid-services https://ilas-pantheon.ddev.site │
│ Docker platform: wsl2-docker-ce                                          │
│ Router: traefik                                                          │
├──────────────┬──────┬────────────────────────────────┬───────────────────┤
│ SERVICE      │ STAT │ URL/PORT                       │ INFO              │
├──────────────┼──────┼────────────────────────────────┼───────────────────┤
│ web          │ OK   │ https://ilas-pantheon.ddev.site │ drupal11 PHP 8.3  │
│ db           │ OK   │ InDocker: db:3306              │ mariadb:10.6      │
└──────────────┴──────┴────────────────────────────────┴───────────────────┘

TABLE;
  }

  /**
   * Sets the project state the fake `ddev describe -j` reports.
   */
  private function ddevReports(string $state): void {
    $this->scenario('describe_json', (string) json_encode([
      'raw' => ['status' => $state, 'primary_url' => 'https://ilas-pantheon.ddev.site'],
    ]) . "\n");
  }

  /**
   * Writes a file, creating its directory.
   */
  private function write(string $path, string $contents): void {
    if (!is_dir(dirname($path))) {
      mkdir(dirname($path), 0777, TRUE);
    }
    file_put_contents($path, $contents);
  }

  /**
   * Sets one scenario file read by the fake commands.
   */
  private function scenario(string $name, string $contents): void {
    $this->write($this->base . '/fake/' . $name, $contents);
  }

  /**
   * Runs the pull command from the stand-in checkout.
   *
   * @return array{0: int, 1: string}
   *   The exit status and the combined output.
   */
  private function pullLive(string $arguments): array {
    $command = 'cd ' . escapeshellarg($this->work)
      . ' && env PATH=' . escapeshellarg($this->base . '/bin:' . getenv('PATH'))
      . ' FAKE=' . escapeshellarg($this->base . '/fake')
      . ' bash scripts/pull-live.sh ' . $arguments . ' 2>&1';
    $lines = [];
    $status = 0;
    exec($command, $lines, $status);

    return [$status, implode("\n", $lines)];
  }

  /**
   * Returns the ddev and terminus calls made so far, one per entry.
   *
   * @return string[]
   *   The calls, in order.
   */
  private function calls(): array {
    $log = $this->base . '/fake/calls.log';
    $calls = is_file($log) ? explode("\n", (string) file_get_contents($log)) : [];

    return array_values(array_filter($calls, static fn (string $call): bool => $call !== ''));
  }

  /**
   * Returns the position of the first call that starts with the given text.
   */
  private function position(string $prefix): int {
    foreach ($this->calls() as $index => $call) {
      if (str_starts_with($call, $prefix)) {
        return $index;
      }
    }
    $this->fail("No call starts with '{$prefix}'. Calls:\n" . implode("\n", $this->calls()));
  }

  /**
   * Asserts that no snapshot, download, import or update was attempted.
   */
  private function assertNothingWasChanged(): void {
    foreach ($this->calls() as $call) {
      foreach (['ddev snapshot', 'terminus backup:', 'ddev import-db', 'ddev drush'] as $changing) {
        $this->assertStringStartsNotWith($changing, $call, 'A project that is not running must be left untouched.');
      }
    }
  }

}
