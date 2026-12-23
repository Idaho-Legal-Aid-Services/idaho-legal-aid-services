<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ilas_site_assistant\Service\LocalVectorStore;
use Drupal\ilas_site_assistant\Service\VectorChunkAudit;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Checks the search for items that lost vectors against real tables.
 *
 * The tracker table and the vector table are the real ones; the index entity
 * is a double, so the test can see which items are queued again.
 */
#[CoversClass(VectorChunkAudit::class)]
#[Group('ilas_site_assistant')]
final class VectorChunkAuditKernelTest extends KernelTestBase {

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

  /**
   * Items the index double was asked to queue, keyed by datasource.
   *
   * @var array<string, string[]>
   */
  private array $queued = [];

  /**
   * The vector database the index double's server reports.
   */
  private string $database = 'ilas_local';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('ilas_site_assistant', [LocalVectorStore::TABLE]);
    // The module's own settings name the three vector indexes.
    $this->installConfig(['ilas_site_assistant']);
    // The two columns AI Search adds to the tracker table when it is
    // installed.
    $schema = $this->container->get('database')->schema();
    $schema->addField('search_api_item', 'total_chunks', ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE, 'default' => NULL]);
    $schema->addField('search_api_item', 'processed_chunks', ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE, 'default' => 0]);

    // Whole: three chunks expected, three stored.
    $this->track('entity:paragraph/1:en', 3);
    $this->store('entity:paragraph/1:en', 3);
    // One chunk lost to a timeout.
    $this->track('entity:paragraph/2:en', 3);
    $this->store('entity:paragraph/2:en', 2);
    // Its only chunk lost.
    $this->track('entity:paragraph/3:en', 1);
    // Text that makes no chunk at all: complete with nothing stored.
    $this->track('entity:paragraph/4:en', 0);
    // Indexed before chunk counts were recorded, nothing stored.
    $this->track('entity:paragraph/5:en', NULL);
    // Indexed before chunk counts were recorded, something stored.
    $this->track('entity:paragraph/6:en', NULL);
    $this->store('entity:paragraph/6:en', 1);
    // Still being indexed in slices: not judged yet.
    $this->track('entity:paragraph/7:en', 40, 1);
    $this->store('entity:paragraph/7:en', 25);
    // Another index, and the same item id in another collection.
    $this->track('entity:paragraph/3:en', 1, 0, 'assistant_resources_vector');
    $this->store('entity:paragraph/3:en', 1, 'assistant_resources_vector');
  }

  /**
   * Only indexed items with fewer vectors than chunks are listed.
   */
  public function testShortItemsAreFound(): void {
    $this->assertSame([
      ['item_id' => 'entity:paragraph/2:en', 'expected' => 3, 'stored' => 2],
      ['item_id' => 'entity:paragraph/3:en', 'expected' => 1, 'stored' => 0],
      ['item_id' => 'entity:paragraph/5:en', 'expected' => NULL, 'stored' => 0],
    ], $this->audit()->shortItems('faq_accordion_vector'));
  }

  /**
   * The short items are marked changed, by datasource, and counted.
   */
  public function testShortItemsAreQueuedAgain(): void {
    $report = $this->audit()->requeue('faq_accordion_vector');

    $this->assertSame(['index_id' => 'faq_accordion_vector', 'short' => 3, 'requeued' => 3, 'given_up' => 0], $report);
    $this->assertSame(['entity:paragraph' => ['2:en', '3:en', '5:en']], $this->queued);
  }

  /**
   * An item that never becomes whole is left alone after five attempts.
   */
  public function testAnItemIsNotQueuedForEver(): void {
    $audit = $this->audit();
    for ($run = 1; $run <= VectorChunkAudit::MAX_ATTEMPTS; $run++) {
      $this->assertSame(3, $audit->requeue('faq_accordion_vector')['requeued'], "Run $run");
    }
    $this->queued = [];

    $report = $audit->requeue('faq_accordion_vector');

    $this->assertSame(['index_id' => 'faq_accordion_vector', 'short' => 3, 'requeued' => 0, 'given_up' => 3], $report);
    $this->assertSame([], $this->queued);
  }

  /**
   * An item that became whole starts from nothing if it goes short again.
   */
  public function testAttemptsAreForgottenOnceAnItemIsWhole(): void {
    $audit = $this->audit();
    for ($run = 1; $run <= VectorChunkAudit::MAX_ATTEMPTS; $run++) {
      $audit->requeue('faq_accordion_vector');
    }
    // Item 3 is indexed properly; then loses its chunk again later.
    $this->store('entity:paragraph/3:en', 1);
    $this->assertSame(2, $audit->requeue('faq_accordion_vector')['given_up']);
    $this->container->get('database')->delete(LocalVectorStore::TABLE)
      ->condition('collection', 'faq_accordion_vector')
      ->condition('entity_id', 'entity:paragraph/3:en')
      ->execute();
    $this->queued = [];

    $report = $audit->requeue('faq_accordion_vector');

    $this->assertSame(1, $report['requeued']);
    $this->assertSame(['entity:paragraph' => ['3:en']], $this->queued);
  }

  /**
   * An index kept in another vector database is not judged at all.
   */
  public function testAnotherVectorDatabaseIsLeftAlone(): void {
    $this->database = 'pinecone';

    $this->assertSame([], $this->audit()->shortItems('faq_accordion_vector'));
    $this->assertSame(0, $this->audit()->requeue('faq_accordion_vector')['requeued']);
    $this->assertSame([], $this->queued);
  }

  /**
   * Every vector index the assistant uses is checked.
   */
  public function testEveryManagedIndexIsChecked(): void {
    $reports = $this->audit()->requeueAll();

    $this->assertSame(['faq_accordion_vector', 'assistant_resources_vector', 'assistant_passages_vector'], array_keys($reports));
    $this->assertSame(3, $reports['faq_accordion_vector']['requeued']);
    $this->assertSame(0, $reports['assistant_resources_vector']['short']);
    $this->assertSame(0, $reports['assistant_passages_vector']['short']);
  }

  /**
   * Builds the audit over the real database and an index double.
   */
  private function audit(): VectorChunkAudit {
    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(fn (string $id): IndexInterface => $this->indexDouble($id));
    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);

    return new VectorChunkAudit(
      $this->container->get('database'),
      $entity_type_manager,
      $this->container->get('ilas_site_assistant.retrieval_configuration'),
      $this->container->get('state'),
      new NullLogger(),
    );
  }

  /**
   * Builds an index whose server keeps its vectors in a collection of its id.
   */
  private function indexDouble(string $index_id): IndexInterface {
    $server = $this->createStub(ServerInterface::class);
    $server->method('getBackendConfig')->willReturn([
      'database' => $this->database,
      'database_settings' => ['collection' => $index_id],
    ]);
    $index = $this->createStub(IndexInterface::class);
    $index->method('status')->willReturn(TRUE);
    $index->method('getServerInstanceIfAvailable')->willReturn($server);
    $index->method('trackItemsUpdated')->willReturnCallback(function (string $datasource_id, array $ids): void {
      $this->queued[$datasource_id] = array_merge($this->queued[$datasource_id] ?? [], $ids);
    });
    return $index;
  }

  /**
   * Adds a row to the tracker table.
   */
  private function track(string $item_id, ?int $total_chunks, int $status = 0, string $index_id = 'faq_accordion_vector'): void {
    $this->container->get('database')->insert('search_api_item')
      ->fields([
        'index_id' => $index_id,
        'datasource' => 'entity:paragraph',
        'item_id' => $item_id,
        'changed' => 1,
        'status' => $status,
        'total_chunks' => $total_chunks,
        'processed_chunks' => $status === 0 ? (int) $total_chunks : 25,
      ])
      ->execute();
  }

  /**
   * Stores a number of chunks of an item.
   */
  private function store(string $item_id, int $chunks, string $collection = 'faq_accordion_vector'): void {
    $store = $this->container->get('ilas_site_assistant.local_vector_store');
    for ($chunk = 0; $chunk < $chunks; $chunk++) {
      $store->upsert($collection, $item_id . ':' . $chunk, $item_id, [1, 0, 0], []);
    }
  }

}
