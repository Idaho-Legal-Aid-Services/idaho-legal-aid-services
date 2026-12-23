<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\ilas_site_assistant\Service\LocalVectorStore;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the local vector store against a real database table.
 */
#[CoversClass(LocalVectorStore::class)]
#[Group('ilas_site_assistant')]
final class LocalVectorStoreKernelTest extends KernelTestBase {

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
   * The store under test.
   */
  private LocalVectorStore $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('ilas_site_assistant', [LocalVectorStore::TABLE]);
    $this->store = $this->container->get('ilas_site_assistant.local_vector_store');

    // Three directions in a plane, plus one row in another collection.
    $this->store->upsert('faq', 'entity:paragraph/1:en:0', 'entity:paragraph/1:en', [1, 0, 0], ['drupal_entity_id' => 'entity:paragraph/1:en', 'paragraph_type' => 'faq_item']);
    $this->store->upsert('faq', 'entity:paragraph/1:en:1', 'entity:paragraph/1:en', [0.9, 0.1, 0], ['drupal_entity_id' => 'entity:paragraph/1:en', 'paragraph_type' => 'faq_item']);
    $this->store->upsert('faq', 'entity:paragraph/2:en:0', 'entity:paragraph/2:en', [0, 1, 0], ['drupal_entity_id' => 'entity:paragraph/2:en', 'paragraph_type' => 'accordion_item']);
    $this->store->upsert('faq', 'entity:paragraph/3:en:0', 'entity:paragraph/3:en', [0.5, 0.5, 0], ['drupal_entity_id' => 'entity:paragraph/3:en', 'paragraph_type' => 'accordion_item']);
    $this->store->upsert('resources', 'entity:node/9:en:0', 'entity:node/9:en', [1, 0, 0], ['drupal_entity_id' => 'entity:node/9:en']);
  }

  /**
   * The nearest rows of one collection come back best first.
   */
  public function testSearchReturnsNearestOfTheCollection(): void {
    $rows = $this->store->search('faq', [1, 0, 0], [], 10);

    $this->assertSame([
      'entity:paragraph/1:en:0',
      'entity:paragraph/1:en:1',
      'entity:paragraph/3:en:0',
      'entity:paragraph/2:en:0',
    ], array_column($rows, 'id'));
    $this->assertEqualsWithDelta(1.0, $rows[0]['score'], 1e-6);
    $this->assertEqualsWithDelta(0.9 / sqrt(0.82), $rows[1]['score'], 1e-6);
    $this->assertEqualsWithDelta(M_SQRT1_2, $rows[2]['score'], 1e-6);
    $this->assertEqualsWithDelta(0.0, $rows[3]['score'], 1e-6);
    $this->assertSame('faq_item', $rows[0]['metadata']['paragraph_type']);
  }

  /**
   * Limit and offset cut the same ranking, so pages never overlap.
   */
  public function testLimitAndOffset(): void {
    $first = $this->store->search('faq', [1, 0, 0], [], 2);
    $second = $this->store->search('faq', [1, 0, 0], [], 2, 2);
    $beyond = $this->store->search('faq', [1, 0, 0], [], 2, 4);

    $this->assertSame(['entity:paragraph/1:en:0', 'entity:paragraph/1:en:1'], array_column($first, 'id'));
    $this->assertSame(['entity:paragraph/3:en:0', 'entity:paragraph/2:en:0'], array_column($second, 'id'));
    $this->assertSame([], $beyond);
    $this->assertSame([], $this->store->search('faq', [1, 0, 0], [], 0));
  }

  /**
   * A filter leaves out rows before they are ranked.
   */
  public function testFilterIsApplied(): void {
    $filter = [
      'conjunction' => 'AND',
      'conditions' => [
        ['field' => 'paragraph_type', 'operator' => '=', 'value' => 'accordion_item'],
      ],
    ];
    $rows = $this->store->search('faq', [1, 0, 0], $filter, 10);

    $this->assertSame(['entity:paragraph/3:en:0', 'entity:paragraph/2:en:0'], array_column($rows, 'id'));
  }

  /**
   * Storing a row again replaces it, and a search sees the change at once.
   */
  public function testUpsertReplacesAndRankingIsNotStale(): void {
    $this->assertSame('entity:paragraph/1:en:0', $this->store->search('faq', [0, 1, 0], [], 1, 3)[0]['id']);

    $this->store->upsert('faq', 'entity:paragraph/1:en:0', 'entity:paragraph/1:en', [0, 1, 0], ['drupal_entity_id' => 'entity:paragraph/1:en']);

    $this->assertSame(4, $this->store->count('faq'));
    $top = $this->store->search('faq', [0, 1, 0], [], 2);
    $this->assertEqualsWithDelta(1.0, $top[0]['score'], 1e-6);
    $this->assertEqualsWithDelta(1.0, $top[1]['score'], 1e-6);
    $this->assertSame(['entity:paragraph/1:en:0', 'entity:paragraph/2:en:0'], array_column($top, 'id'));
  }

  /**
   * A vector of another size is neither matched nor an error.
   */
  public function testOtherDimensionsAreLeftOut(): void {
    $this->assertTrue($this->store->upsert('faq', 'entity:paragraph/4:en:0', 'entity:paragraph/4:en', [1, 0], []));
    $this->assertFalse($this->store->upsert('faq', 'entity:paragraph/5:en:0', 'entity:paragraph/5:en', [0, 0, 0], []));

    $this->assertCount(4, $this->store->search('faq', [1, 0, 0], [], 10));
    $this->assertSame(['entity:paragraph/4:en:0'], array_column($this->store->search('faq', [1, 0], [], 10), 'id'));
  }

  /**
   * Every chunk of an item is found by the item's id, and only its own.
   */
  public function testChunksAreFoundAndDeletedByItem(): void {
    $this->store->upsert('faq', 'entity:paragraph/12:en:0', 'entity:paragraph/12:en', [0, 0, 1], []);

    $ids = $this->store->idsOfEntities('faq', ['entity:paragraph/1:en', 'entity:paragraph/404:en']);
    sort($ids);
    $this->assertSame(['entity:paragraph/1:en:0', 'entity:paragraph/1:en:1'], $ids);
    $this->assertSame([], $this->store->idsOfEntities('faq', []));

    $this->store->deleteIds('faq', $ids);
    $this->assertSame(3, $this->store->count('faq'));
    $this->assertSame(1, $this->store->count('resources'));
    $this->assertNotContains('entity:paragraph/1:en:0', array_column($this->store->search('faq', [1, 0, 0], [], 10), 'id'));
  }

  /**
   * Clearing one collection leaves the others alone.
   */
  public function testDeleteCollection(): void {
    $this->assertSame(['faq', 'resources'], $this->store->collections());

    $this->store->deleteCollection('faq');

    $this->assertSame(0, $this->store->count('faq'));
    $this->assertSame([], $this->store->search('faq', [1, 0, 0], [], 10));
    $this->assertSame(['resources'], $this->store->collections());
    $this->assertCount(1, $this->store->search('resources', [1, 0, 0], [], 10));
  }

  /**
   * A full-size collection is searched within the assistant's time budget.
   */
  public function testTwoThousandFullSizeVectors(): void {
    mt_srand(20261222);
    $random = static function (): array {
      $vector = [];
      for ($i = 0; $i < 1024; $i++) {
        $vector[] = mt_rand(-1000, 1000) / 1000;
      }
      return $vector;
    };
    $target = $random();
    for ($row = 0; $row < 2000; $row++) {
      $this->store->upsert('big', 'entity:paragraph/' . $row . ':en:0', 'entity:paragraph/' . $row . ':en', $row === 1234 ? $target : $random(), ['row' => $row]);
    }

    $started = microtime(TRUE);
    $rows = $this->store->search('big', $target, [], 5);
    $elapsed = microtime(TRUE) - $started;

    $this->assertSame('entity:paragraph/1234:en:0', $rows[0]['id']);
    $this->assertEqualsWithDelta(1.0, $rows[0]['score'], 1e-5);
    $this->assertLessThan(0.5, $rows[1]['score']);
    $this->assertSame(1234, $rows[0]['metadata']['row']);
    // The assistant gives a vector search two seconds; on a slow test runner
    // this collection takes a small fraction of that.
    $this->assertLessThan(2.0, $elapsed, sprintf('Search took %.3f s', $elapsed));
  }

}
