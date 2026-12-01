<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\ilas_site_assistant\EventSubscriber\LexiconOverridesConfigSubscriber;
use Drupal\ilas_site_assistant\Service\LexiconOverrides;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves staff lexicon overrides survive a real configuration import.
 *
 * The module is enabled for real, so this also covers the services.yml wiring
 * and checks the settings against the module's config schema.
 */
#[CoversClass(LexiconOverridesConfigSubscriber::class)]
#[Group('ilas_site_assistant')]
final class LexiconOverridesConfigImportTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'node',
    'taxonomy',
    'views',
    'entity_reference_revisions',
    'paragraphs',
    'search_api',
    'search_api_db',
    'ilas_site_assistant',
  ];

  private const STAFF_OVERRIDES = [
    'typos' => [['misspelling' => 'evicton', 'canonical' => 'eviction']],
    'topic_aliases' => [['phrase' => 'kicked out of my apartment', 'topic_intent' => 'topic_housing_eviction']],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
  }

  /**
   * A deploy-style import keeps live overrides and still imports the rest.
   */
  public function testImportKeepsActiveOverridesAndImportsOtherKeys(): void {
    $this->config(LexiconOverrides::CONFIG_NAME)
      ->set('enable_faq', FALSE)
      ->set(LexiconOverrides::CONFIG_KEY, self::STAFF_OVERRIDES)
      ->save();

    // The sync directory as the repository ships it: empty overrides, plus a
    // changed sibling key that the deploy is meant to apply.
    $sync = $this->container->get('config.storage.sync');
    $this->copyConfig($this->container->get('config.storage'), $sync);
    $shipped = $sync->read(LexiconOverrides::CONFIG_NAME);
    $shipped['enable_faq'] = TRUE;
    $shipped[LexiconOverrides::CONFIG_KEY] = ['typos' => [], 'topic_aliases' => []];
    $sync->write(LexiconOverrides::CONFIG_NAME, $shipped);

    $this->importThroughTransformer();

    $settings = $this->config(LexiconOverrides::CONFIG_NAME);
    $this->assertSame(self::STAFF_OVERRIDES, $settings->get(LexiconOverrides::CONFIG_KEY));
    $this->assertTrue($settings->get('enable_faq'));
  }

  /**
   * The first import onto a site without the settings takes the shipped value.
   */
  public function testFirstImportTakesShippedValue(): void {
    $sync = $this->container->get('config.storage.sync');
    $this->copyConfig($this->container->get('config.storage'), $sync);
    $sync->write(LexiconOverrides::CONFIG_NAME, [
      'enable_faq' => TRUE,
      LexiconOverrides::CONFIG_KEY => ['typos' => [], 'topic_aliases' => []],
    ]);

    $this->importThroughTransformer();

    $this->assertSame(
      ['typos' => [], 'topic_aliases' => []],
      $this->config(LexiconOverrides::CONFIG_NAME)->get(LexiconOverrides::CONFIG_KEY),
    );
  }

  /**
   * Exporting never writes staff phrases, and leaves other keys alone.
   */
  public function testExportWritesEmptyOverrides(): void {
    $this->config(LexiconOverrides::CONFIG_NAME)
      ->set('enable_faq', TRUE)
      ->set(LexiconOverrides::CONFIG_KEY, self::STAFF_OVERRIDES)
      ->save();

    $exported = $this->container->get('config.storage.export')->read(LexiconOverrides::CONFIG_NAME);

    $this->assertSame(['typos' => [], 'topic_aliases' => []], $exported[LexiconOverrides::CONFIG_KEY]);
    $this->assertTrue($exported['enable_faq']);
    $this->assertSame(
      self::STAFF_OVERRIDES,
      $this->config(LexiconOverrides::CONFIG_NAME)->get(LexiconOverrides::CONFIG_KEY),
      'Exporting must not change the site.',
    );
  }

  /**
   * Imports the sync directory the way `drush config:import` does.
   */
  private function importThroughTransformer(): void {
    $sync = $this->container->get('config.storage.sync');
    $transformed = $this->container->get('config.import_transformer')->transform($sync);
    $this->copyConfig($transformed, $sync);
    $this->configImporter()->import();
  }

}
