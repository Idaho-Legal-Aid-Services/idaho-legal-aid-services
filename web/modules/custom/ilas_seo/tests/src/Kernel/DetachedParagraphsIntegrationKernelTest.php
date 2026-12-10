<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_seo\Kernel;

use Drupal\ilas_seo\ContentHygiene\DetachedParagraphs;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\ilas_seo\Traits\SectionedPageTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\trash\Trash;
use PHPUnit\Framework\Attributes\Group;

/**
 * Detached-paragraph cleanup against the real Trash and Search API modules.
 *
 * Two properties the cleanup depends on are owned by other modules, so they
 * are tested with those modules installed rather than with stand-ins:
 * - Trash: paragraphs of a page in the trash must be kept, because restoring
 *   the page has to bring them back.
 * - Search API: deleting through the entity API is what removes the tracker
 *   row and the index rows. Removing a paragraph from its page removes
 *   neither.
 */
#[Group('ilas_seo')]
final class DetachedParagraphsIntegrationKernelTest extends KernelTestBase {

  use SectionedPageTestTrait;
  use UserCreationTrait;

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
    'node',
    'entity_reference_revisions',
    'paragraphs',
    'search_api',
    'search_api_db',
    'trash',
    'ilas_seo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['system', 'filter', 'node', 'paragraphs', 'search_api', 'trash']);
    // Track items directly; the batch is for interactive requests.
    $this->container->get('state')->set('search_api_use_tracking_batch', FALSE);

    $this->createSectionedPageModel();
    $this->setUpCurrentUser();
  }

  /**
   * Paragraphs of a page in the trash are reported, kept and restorable.
   */
  public function testParagraphsOfAPageInTheTrashAreKept(): void {
    $this->enableTrashForNodes();

    $item = $this->createItem('Custody forms');
    $section = $this->createSection([$item]);
    $trashed_page = $this->createPage('Custody', [$section]);

    $removed = $this->createItem('Removed from a live page');
    $live_section = $this->createSection([$this->createItem('Kept'), $removed]);
    $live_page = $this->createPage('Wills', [$live_section]);
    $this->removeItem($live_page, $live_section, $removed);

    // "Delete" in the user interface: the page goes to the trash.
    $trashed_page->delete();
    $this->assertNull(Node::load($trashed_page->id()), 'A page in the trash does not load normally.');

    $service = $this->service();
    $report = $service->report();

    $this->assertSame(
      [
        (int) $item->id() => DetachedParagraphs::HOST_IN_TRASH,
        (int) $section->id() => DetachedParagraphs::HOST_IN_TRASH,
        (int) $removed->id() => DetachedParagraphs::DETACHED,
      ],
      array_map(static fn (array $row): string => $row['status'], $report),
    );
    $this->assertSame('Its page is in the trash', $report[(int) $item->id()]['reason']);
    $this->assertSame(sprintf('node %d (in the trash)', $trashed_page->id()), $report[(int) $item->id()]['host']);

    $results = $service->delete([(int) $item->id(), (int) $section->id()]);
    $this->assertSame(['skipped', 'skipped'], array_column($results, 'result'));
    $this->assertStringContainsString('trash', $results[(int) $item->id()]['detail']);

    // The sweep with no grace period deletes the detached one only.
    $summary = $service->sweep(0, 10);
    $this->assertSame([(int) $removed->id()], array_keys($summary['results']));
    $this->assertNotNull($this->reloadParagraph($item));
    $this->assertNotNull($this->reloadParagraph($section));
    $this->assertNull($this->reloadParagraph($removed));

    // Restoring the page brings its content back as attached.
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $in_trash = $this->container->get('trash.manager')->executeInTrashContext('ignore', static fn () => $node_storage->load($trashed_page->id()));
    $this->assertNotNull($in_trash);
    Trash::restoreEntity($in_trash);

    $this->assertNotNull(Node::load($trashed_page->id()));
    $this->assertSame(DetachedParagraphs::ATTACHED, $service->status($this->reloadParagraph($item)));
    $this->assertSame([], $service->report());
  }

  /**
   * Removing from the page leaves the index entry; deleting removes it.
   */
  public function testDeletingRemovesTheSearchIndexEntries(): void {
    Server::create([
      'id' => 'database',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['min_chars' => 3, 'database' => 'default:default'],
    ])->save();
    $index = Index::create([
      'id' => 'faq_accordion',
      'name' => 'FAQ and accordion items',
      'status' => TRUE,
      'server' => 'database',
      'datasource_settings' => [
        'entity:paragraph' => [
          'bundles' => ['default' => FALSE, 'selected' => ['accordion_item']],
          'languages' => ['default' => TRUE, 'selected' => []],
        ],
      ],
      'tracker_settings' => ['default' => ['indexing_order' => 'fifo']],
      'field_settings' => [
        'accordion_title' => [
          'label' => 'Title',
          'datasource_id' => 'entity:paragraph',
          'property_path' => 'field_accordion_title',
          'type' => 'text',
        ],
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $index->save();

    $kept = $this->createItem('Volunteer Client Services Assistant');
    $removed = $this->createItem('Director of Finance');
    $section = $this->createSection([$kept, $removed]);
    $page = $this->createPage('Employment Opportunities', [$section]);
    $this->assertSame(2, $index->indexItems());

    $kept_item = 'entity:paragraph/' . $kept->id() . ':en';
    $removed_item = 'entity:paragraph/' . $removed->id() . ':en';
    $this->assertSame([1, 1, 1], $this->indexEntries($removed_item), 'Indexed while it is on the page.');

    $this->removeItem($page, $section, $removed);
    $index->indexItems();
    $this->assertSame([1, 1, 1], $this->indexEntries($removed_item), 'Removing a paragraph from its page leaves its index entry in place.');

    $results = $this->service()->delete([(int) $removed->id()]);
    $this->assertSame('deleted', $results[(int) $removed->id()]['result']);

    $this->assertSame([0, 0, 0], $this->indexEntries($removed_item), 'The tracker row and the index rows are gone.');
    $this->assertSame([1, 1, 1], $this->indexEntries($kept_item), 'The paragraph that stayed is still indexed.');
  }

  /**
   * Counts an item's tracker row, index row and (capped at 1) text rows.
   *
   * @return int[]
   *   Tracker rows, rows in the index table, and 1 when the fulltext table
   *   holds any word for the item.
   */
  private function indexEntries(string $item_id): array {
    $database = $this->container->get('database');
    $count = static fn (string $table): int => (int) $database->select($table, 't')
      ->condition('t.item_id', $item_id)
      ->countQuery()
      ->execute()
      ->fetchField();

    return [
      (int) $database->select('search_api_item', 't')
        ->condition('t.index_id', 'faq_accordion')
        ->condition('t.item_id', $item_id)
        ->countQuery()
        ->execute()
        ->fetchField(),
      $count('search_api_db_faq_accordion'),
      min(1, $count('search_api_db_faq_accordion_text')),
    ];
  }

  /**
   * Turns Trash on for pages, as it is on the site.
   */
  private function enableTrashForNodes(): void {
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    // Trash registers its storage handlers when the container is built.
    $this->container->get('kernel')->rebuildContainer();
  }

  /**
   * Returns the service from the current container.
   */
  private function service(): DetachedParagraphs {
    return $this->container->get('ilas_seo.detached_paragraphs');
  }

}
