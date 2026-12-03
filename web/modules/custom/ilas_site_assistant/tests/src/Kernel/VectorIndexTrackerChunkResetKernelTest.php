<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves the vector indexes' tracker resets chunk progress on re-index.
 *
 * The AI Search backend embeds an item starting at the tracker row's
 * processed_chunks offset, after deleting the item's existing vectors. A
 * tracker that leaves processed_chunks at its completed value therefore makes
 * every re-index (an editorial save, a reindex, a clear) delete the item's
 * vectors and embed nothing, while still reporting the item as indexed. That
 * was reproduced on DDEV on 2026-12-03 with the "default" tracker (see
 * docs/codex_plans/retrieval_passages_plan.md, section 3.3).
 *
 * This test runs the tracker each vector index is configured with in active
 * sync against a real tracking table, so reverting the tracker fails here.
 */
#[Group('ilas_site_assistant')]
final class VectorIndexTrackerChunkResetKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'search_api',
    'ai',
    'ai_search',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    // The chunk-tracking columns are added by ai_search's install hook, which
    // kernel tests do not run.
    $this->container->get('module_handler')->loadInclude('ai_search', 'install');
    ai_search_install();
  }

  /**
   * Vector indexes whose tracker configuration is under test.
   *
   * @return array<string, array{0: string}>
   *   Index config file names, keyed by index ID.
   */
  public static function vectorIndexProvider(): array {
    return [
      'faq_accordion_vector' => ['search_api.index.faq_accordion_vector.yml'],
      'assistant_resources_vector' => ['search_api.index.assistant_resources_vector.yml'],
    ];
  }

  /**
   * An item marked updated must lose its completed chunk progress.
   */
  #[DataProvider('vectorIndexProvider')]
  public function testItemMarkedUpdatedRestartsChunkProgress(string $config_file): void {
    $index = $this->buildIndexFromActiveSync($config_file);
    $tracker = $index->getTrackerInstance();
    $edited = 'entity:paragraph/101:en';
    $untouched = 'entity:paragraph/102:en';

    $tracker->trackItemsInserted([$edited, $untouched]);
    $this->markChunkIndexingComplete($index, [$edited, $untouched], 3);

    // The call Search API makes when the indexed entity is saved.
    $tracker->trackItemsUpdated([$edited]);

    $this->assertSame(
      ['status' => 1, 'total_chunks' => NULL, 'processed_chunks' => 0],
      $this->trackerRow($index, $edited),
      'A re-queued item must start again at chunk 0, or the backend deletes its vectors and embeds nothing.',
    );
    $this->assertSame(
      ['status' => 0, 'total_chunks' => 3, 'processed_chunks' => 3],
      $this->trackerRow($index, $untouched),
      'Items that were not re-queued keep their progress.',
    );
  }

  /**
   * A full reindex or clear must restart chunk progress for every item.
   */
  #[DataProvider('vectorIndexProvider')]
  public function testReindexAllRestartsChunkProgressForEveryItem(string $config_file): void {
    $index = $this->buildIndexFromActiveSync($config_file);
    $tracker = $index->getTrackerInstance();
    $items = ['entity:paragraph/201:en', 'entity:paragraph/202:en'];

    $tracker->trackItemsInserted($items);
    $this->markChunkIndexingComplete($index, $items, 2);

    // The call behind "drush search-api:reset-tracker", Index::clear() and
    // "drush ilas:vector-backfill --clear-first".
    $tracker->trackAllItemsUpdated();

    foreach ($items as $item_id) {
      $this->assertSame(
        ['status' => 1, 'total_chunks' => NULL, 'processed_chunks' => 0],
        $this->trackerRow($index, $item_id),
        sprintf('After a reindex, item "%s" must start again at chunk 0.', $item_id),
      );
    }
  }

  /**
   * Builds an unsaved index with the tracker settings committed to sync.
   */
  private function buildIndexFromActiveSync(string $config_file): IndexInterface {
    $config = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . '/config/' . $config_file));
    $this->assertIsArray($config);

    $index = Index::create([
      'id' => $config['id'],
      'name' => $config['name'],
      'tracker_settings' => $config['tracker_settings'],
      'server' => $config['server'],
    ]);

    // The tracker only asks the server which backend it runs on. A stand-in
    // avoids instantiating the vector database and embedding providers.
    $backend = $this->createMock(BackendInterface::class);
    $backend->method('getPluginId')->willReturn('search_api_ai_search');
    $server = $this->createMock(ServerInterface::class);
    $server->method('id')->willReturn($config['server']);
    $server->method('getBackend')->willReturn($backend);
    $property = new \ReflectionProperty(Index::class, 'serverInstance');
    $property->setValue($index, $server);

    return $index;
  }

  /**
   * Records what the backend writes once every chunk of an item is embedded.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string[] $item_ids
   *   Item IDs to mark as fully indexed.
   * @param int $chunks
   *   The number of chunks each item was split into.
   */
  private function markChunkIndexingComplete(IndexInterface $index, array $item_ids, int $chunks): void {
    $index->getTrackerInstance()->trackItemsIndexed($item_ids);
    $this->container->get('database')->update('search_api_item')
      ->fields(['total_chunks' => $chunks, 'processed_chunks' => $chunks])
      ->condition('index_id', $index->id())
      ->condition('item_id', $item_ids, 'IN')
      ->execute();
  }

  /**
   * Reads one item's tracking state.
   *
   * @return array{status: int, total_chunks: int|null, processed_chunks: int}
   *   The tracking state.
   */
  private function trackerRow(IndexInterface $index, string $item_id): array {
    $row = $this->container->get('database')->select('search_api_item', 'sai')
      ->fields('sai', ['status', 'total_chunks', 'processed_chunks'])
      ->condition('index_id', $index->id())
      ->condition('item_id', $item_id)
      ->execute()
      ->fetchAssoc();
    $this->assertIsArray($row, sprintf('Item "%s" must be tracked.', $item_id));

    return [
      'status' => (int) $row['status'],
      'total_chunks' => $row['total_chunks'] === NULL ? NULL : (int) $row['total_chunks'],
      'processed_chunks' => (int) $row['processed_chunks'],
    ];
  }

}
