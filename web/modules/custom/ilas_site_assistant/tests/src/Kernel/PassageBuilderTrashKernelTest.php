<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\trash\Trash;
use PHPUnit\Framework\Attributes\Group;

/**
 * A page in the trash is not a source: its passages go, and come back.
 *
 * The site uses the Trash module for pages, so "deleting" a page keeps the
 * page and marks it. SourceEligibility does not look at that mark; the
 * passage builder does.
 */
#[Group('ilas_site_assistant')]
final class PassageBuilderTrashKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'text',
    'language',
    'node',
    'entity_reference_revisions',
    'paragraphs',
    'trash',
    'ilas_site_assistant',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('assistant_passage');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node', 'trash']);

    NodeType::create(['type' => 'resource', 'name' => 'Resource'])->save();
    FieldStorageConfig::create(['field_name' => 'field_main_content', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'resource', 'field_name' => 'field_main_content', 'label' => 'Main content'])->save();

    // Switch Trash on for pages, as on the site.
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('kernel')->rebuildContainer();

    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', ['enforce' => TRUE, 'host_bundles' => ['resource'], 'host_uuids' => []])
      ->save();
  }

  /**
   * Trashing a page removes its passages; restoring it builds them again.
   */
  public function testTrashedPageHasNoPassages(): void {
    $page = Node::create([
      'type' => 'resource',
      'title' => 'Repairs',
      'status' => NodeInterface::PUBLISHED,
      'field_main_content' => ['value' => '<p>What to do when the landlord will not make repairs you asked for.</p>', 'format' => 'plain_text'],
    ]);
    $page->save();
    $nid = (int) $page->id();
    $this->assertSame(1, $this->rowCount($nid));

    $page->delete();

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $trashed = $this->container->get('trash.manager')->executeInTrashContext('inactive', static function () use ($storage, $nid) {
      $storage->resetCache([$nid]);
      return $storage->load($nid);
    });
    $this->assertInstanceOf(NodeInterface::class, $trashed, 'The page is kept, in the trash.');
    $this->assertTrue(Trash::entityIsDeleted($trashed));
    $this->assertSame(0, $this->rowCount($nid), 'A page in the trash has no passages.');

    // A rebuild must not bring them back while the page is in the trash.
    $totals = $this->container->get('ilas_site_assistant.passage_builder')->rebuildAll();
    $this->assertSame(0, $totals['passages']);

    Trash::restoreEntity($trashed);
    $this->assertSame(1, $this->rowCount($nid), 'A restored page gets its passages back.');
  }

  /**
   * Counts the stored passages of a page.
   */
  private function rowCount(int $nid): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('assistant_passage');
    $storage->resetCache();
    return count($storage->loadByProperties(['host_nid' => $nid]));
  }

}
