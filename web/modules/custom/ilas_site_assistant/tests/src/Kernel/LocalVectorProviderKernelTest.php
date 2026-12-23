<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\ilas_site_assistant\Plugin\VdbProvider\LocalVectorProvider;
use Drupal\ilas_site_assistant\Service\LocalVectorStore;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Item\FieldInterface;
use Drupal\search_api\Query\ConditionGroup;
use Drupal\search_api\Query\QueryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Drives the local vector database through the calls AI Search makes.
 *
 * The plugin is created by AI's own plugin manager with the real modules
 * enabled, so this also proves it is discovered and can be built.
 */
#[CoversClass(LocalVectorProvider::class)]
#[Group('ilas_site_assistant')]
final class LocalVectorProviderKernelTest extends KernelTestBase {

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
    'key',
    'ai',
    'ai_search',
    'ilas_site_assistant',
  ];

  /**
   * The settings of a search server that uses the provider.
   */
  private const SERVER = [
    'database' => 'ilas_local',
    'database_settings' => [
      'database_name' => 'unused',
      'collection' => 'faq_accordion_vector',
      'metric' => 'cosine_similarity',
    ],
    'embeddings_engine_configuration' => ['dimensions' => 3],
  ];

  /**
   * The provider under test.
   */
  private LocalVectorProvider $provider;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('ilas_site_assistant', [LocalVectorStore::TABLE]);
    $this->installConfig(['ilas_site_assistant']);
    $provider = $this->container->get('ai.vdb_provider')->createInstance('ilas_local');
    $this->assertInstanceOf(LocalVectorProvider::class, $provider);
    $this->provider = $provider;

    // Records shaped as AiVdbProviderClientBase::indexItems() builds them.
    $this->insert('entity:paragraph/1:en', 0, [1, 0, 0], 'faq_item', 'About eviction notices.');
    $this->insert('entity:paragraph/1:en', 1, [0.9, 0.1, 0], 'faq_item', 'More about eviction notices.');
    $this->insert('entity:paragraph/2:en', 0, [0, 1, 0], 'accordion_item', 'About custody.');
    $this->insert('entity:paragraph/3:es', 0, [0.6, 0.6, 0], 'accordion_item', 'Sobre desalojo.');
  }

  /**
   * The provider is usable as soon as its table exists.
   */
  public function testProviderIsOfferedAndReady(): void {
    $this->assertArrayHasKey('ilas_local', $this->container->get('ai.vdb_provider')->getDefinitions());
    $this->assertTrue($this->provider->ping());
    $this->assertTrue($this->provider->isSetup());
    $this->assertNotEmpty($this->provider->getConfig()->getRawData());
    $this->assertSame([], $this->provider->getCollections());
  }

  /**
   * A search returns what AI Search reads from each match.
   */
  public function testVectorSearchReturnsNormalisedMatches(): void {
    $matches = $this->provider->vectorSearch(
      collection_name: 'faq_accordion_vector',
      vector_input: [1, 0, 0],
      output_fields: ['id', 'drupal_entity_id', 'drupal_long_id', 'content'],
      query: $this->createStub(QueryInterface::class),
      filters: [],
      limit: 3,
    );

    $this->assertSame(
      ['entity:paragraph/1:en:0', 'entity:paragraph/1:en:1', 'entity:paragraph/3:es:0'],
      array_column($matches, 'id'),
    );
    $first = $matches[0];
    $this->assertEqualsWithDelta(1.0, $first['distance'], 1e-6);
    $this->assertSame('entity:paragraph/1:en', $first['drupal_entity_id']);
    $this->assertSame('entity:paragraph/1:en:0', $first['drupal_long_id']);
    $this->assertSame('About eviction notices.', $first['content']);
    $this->assertSame('faq_item', $first['paragraph_type']);
    $this->assertSame('faq_accordion_vector', $first['index_id']);
    $this->assertArrayNotHasKey('vector', $first);
  }

  /**
   * The offset AI Search adds on a repeat continues the same ranking.
   */
  public function testOffsetContinuesTheRanking(): void {
    $query = $this->createStub(QueryInterface::class);
    $page = fn (int $offset): array => array_column($this->provider->vectorSearch(
      collection_name: 'faq_accordion_vector',
      vector_input: [1, 0, 0],
      output_fields: ['id'],
      query: $query,
      filters: [],
      limit: 2,
      offset: $offset,
    ), 'id');

    $this->assertSame(['entity:paragraph/1:en:0', 'entity:paragraph/1:en:1'], $page(0));
    $this->assertSame(['entity:paragraph/3:es:0', 'entity:paragraph/2:en:0'], $page(2));
    $this->assertSame([], $page(4));
  }

  /**
   * Conditions on index fields filter; conditions on anything else do not.
   */
  public function testFiltersComeFromIndexFieldsOnly(): void {
    $group = new ConditionGroup('AND');
    $group->addCondition('paragraph_type', 'accordion_item');
    // The item's language is not a field of the index. Pinecone was never
    // given it either; the assistant drops other languages itself.
    $group->addCondition('search_api_language', 'en');

    $index = $this->createStub(IndexInterface::class);
    $index->method('getField')->willReturnCallback(
      fn (string $field): ?FieldInterface => $field === 'paragraph_type' ? $this->createStub(FieldInterface::class) : NULL,
    );
    $query = $this->createStub(QueryInterface::class);
    $query->method('getIndex')->willReturn($index);
    $query->method('getConditionGroup')->willReturn($group);

    $filters = $this->provider->prepareFilters($query);
    $this->assertSame([
      'conjunction' => 'AND',
      'conditions' => [
        ['field' => 'paragraph_type', 'operator' => '=', 'value' => 'accordion_item'],
      ],
    ], $filters);

    $matches = $this->provider->vectorSearch(
      collection_name: 'faq_accordion_vector',
      vector_input: [1, 0, 0],
      output_fields: ['id'],
      query: $query,
      filters: $filters,
      limit: 10,
    );
    $this->assertSame(['entity:paragraph/3:es:0', 'entity:paragraph/2:en:0'], array_column($matches, 'id'));

    $none = $this->createStub(QueryInterface::class);
    $none->method('getIndex')->willReturn($index);
    $none->method('getConditionGroup')->willReturn(new ConditionGroup('AND'));
    $this->assertSame([], $this->provider->prepareFilters($none));
  }

  /**
   * Re-indexing an item removes every chunk it had before.
   */
  public function testDeleteItemsRemovesEveryChunkOfTheItem(): void {
    $this->assertEqualsCanonicalizing(
      ['entity:paragraph/1:en:0', 'entity:paragraph/1:en:1'],
      $this->provider->getVdbIds('faq_accordion_vector', ['entity:paragraph/1:en']),
    );

    $this->provider->deleteItems(self::SERVER, ['entity:paragraph/1:en']);

    $this->assertSame([], $this->provider->getVdbIds('faq_accordion_vector', ['entity:paragraph/1:en']));
    $this->assertSame(2, $this->provider->getClient()->count('faq_accordion_vector'));
  }

  /**
   * Clearing an index empties its collection and no other.
   */
  public function testDeleteAllItemsEmptiesOnlyTheServersCollection(): void {
    $this->provider->insertIntoCollection('assistant_resources_vector', [
      'drupal_long_id' => 'entity:node/9:en:0',
      'drupal_entity_id' => 'entity:node/9:en',
      'vector' => [1, 0, 0],
    ]);

    $this->provider->deleteAllItems(self::SERVER);

    $this->assertSame(0, $this->provider->getClient()->count('faq_accordion_vector'));
    $this->assertSame(1, $this->provider->getClient()->count('assistant_resources_vector'));
  }

  /**
   * A record without a usable vector is skipped, not stored.
   */
  public function testUnusableVectorIsSkipped(): void {
    $this->provider->insertIntoCollection('faq_accordion_vector', [
      'drupal_long_id' => 'entity:paragraph/7:en:0',
      'drupal_entity_id' => 'entity:paragraph/7:en',
      'vector' => [],
    ]);

    $this->assertSame(4, $this->provider->getClient()->count('faq_accordion_vector'));
  }

  /**
   * Stores one chunk the way the indexing code does.
   */
  private function insert(string $item_id, int $chunk, array $vector, string $type, string $content): void {
    $this->provider->insertIntoCollection('faq_accordion_vector', [
      'drupal_long_id' => $item_id . ':' . $chunk,
      'drupal_entity_id' => $item_id,
      'vector' => $vector,
      'paragraph_type' => $type,
      'content' => $content,
      'server_id' => 'pinecone_vector_faq',
      'index_id' => 'faq_accordion_vector',
    ]);
  }

}
