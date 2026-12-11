<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_seo\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ilas_seo\ContentHygiene\SearchOptOut;
use Drupal\ilas_seo\Plugin\search_api\processor\MediaSearchOptOut;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Documents marked "Keep out of site search" stay out of the search index.
 *
 * The site-search indexes take every published media item on its own, so a
 * job posting PDF stayed findable after its posting was removed. Editors now
 * tick a box on temporary documents. These tests index real media with the
 * real Search API database backend and the processor enabled, the way the
 * content and content_solr indexes are configured.
 */
#[Group('ilas_seo')]
final class MediaSearchOptOutKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'search_api',
    'search_api_db',
    'ilas_seo',
  ];

  /**
   * The index under test.
   */
  private IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['system', 'field', 'image', 'file', 'media', 'search_api']);
    $this->container->get('state')->set('search_api_use_tracking_batch', FALSE);
    $this->setUpCurrentUser();

    // Documents carry the checkbox; images do not.
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    FieldStorageConfig::create([
      'field_name' => SearchOptOut::FIELD,
      'entity_type' => 'media',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => SearchOptOut::FIELD,
      'entity_type' => 'media',
      'bundle' => 'document',
      'label' => 'Keep out of site search',
    ])->save();

    Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['min_chars' => 3, 'database' => 'default:default'],
    ])->save();
    $this->index = Index::create([
      'id' => 'content',
      'name' => 'Content',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => [
        'entity:media' => [
          'bundles' => ['default' => TRUE, 'selected' => []],
          'languages' => ['default' => TRUE, 'selected' => []],
        ],
      ],
      'processor_settings' => [
        'entity_status' => [],
        'ilas_media_search_opt_out' => [],
      ],
      'tracker_settings' => ['default' => ['indexing_order' => 'fifo']],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'datasource_id' => 'entity:media',
          'property_path' => 'name',
          'type' => 'text',
        ],
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $this->index->save();
  }

  /**
   * A ticked document is never indexed; other media are.
   */
  public function testTickedDocumentIsNotIndexed(): void {
    $guide = $this->createMedia('document', 'tenant-rights-guide.pdf');
    $posting = $this->createMedia('document', 'staff-attorney-posting.pdf', TRUE);
    $photo = $this->createMedia('image', 'office.jpg');

    $this->index->indexItems();

    $this->assertTrue($this->isIndexed($guide), 'A document without the tick is searchable.');
    $this->assertFalse($this->isIndexed($posting), 'A ticked document is kept out of the index.');
    $this->assertTrue($this->isIndexed($photo), 'Media types without the checkbox are unaffected.');
  }

  /**
   * Ticking the box on a searchable document removes it; unticking restores it.
   */
  public function testTickingTheBoxRemovesAnIndexedDocument(): void {
    $posting = $this->createMedia('document', 'office-manager-posting.pdf');
    $other = $this->createMedia('document', 'application-form.pdf');
    $this->index->indexItems();
    $this->assertTrue($this->isIndexed($posting));

    $posting->set(SearchOptOut::FIELD, TRUE)->save();
    $this->index->indexItems();

    $this->assertFalse($this->isIndexed($posting), 'Removed at the next index run after the box is ticked.');
    $this->assertTrue($this->isIndexed($other), 'Other documents stay searchable.');

    $posting->set(SearchOptOut::FIELD, FALSE)->save();
    $this->index->indexItems();

    $this->assertTrue($this->isIndexed($posting), 'Unticking the box makes the document searchable again.');
  }

  /**
   * The processor is offered only for indexes that contain media.
   */
  public function testProcessorIsOfferedOnlyForIndexesWithMedia(): void {
    $this->assertTrue(MediaSearchOptOut::supportsIndex($this->index));

    $users_only = Index::create([
      'id' => 'users',
      'name' => 'Users',
      'datasource_settings' => ['entity:user' => []],
    ]);
    $this->assertFalse(MediaSearchOptOut::supportsIndex($users_only));
  }

  /**
   * Creates a published media item.
   */
  private function createMedia(string $bundle, string $name, bool $keep_out_of_search = FALSE): Media {
    $values = ['bundle' => $bundle, 'name' => $name, 'status' => 1];
    if ($bundle === 'document') {
      $values[SearchOptOut::FIELD] = $keep_out_of_search;
    }
    $media = Media::create($values);
    $media->save();

    return $media;
  }

  /**
   * Whether the index holds a row for the media item.
   */
  private function isIndexed(Media $media): bool {
    $rows = $this->container->get('database')->select('search_api_db_content', 't')
      ->condition('t.item_id', 'entity:media/' . $media->id() . ':en')
      ->countQuery()
      ->execute()
      ->fetchField();

    return (int) $rows === 1;
  }

}
