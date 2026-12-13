<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_seo\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ilas_seo\ContentHygiene\DetachedParagraphs;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\ilas_seo\Traits\SectionedPageTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Finding and deleting paragraphs that were removed from their page.
 *
 * Every test builds a real page with nested paragraphs and removes content
 * the way the Paragraphs widget does: the reference is dropped and the page is
 * saved, while the removed paragraph is left untouched in storage.
 *
 * The deletion rules matter more than the detection rules here, because the
 * same code runs unattended from cron once the sweep is switched on. The cases
 * that must never be deleted (content used only by a translation, content used
 * only by a pending draft, content that is on the page) each have a test.
 */
#[Group('ilas_seo')]
final class DetachedParagraphsKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use SectionedPageTestTrait;
  use UserCreationTrait;

  private const DAY = 86400;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'image',
    'text',
    'language',
    'node',
    'media',
    'entity_reference_revisions',
    'paragraphs',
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
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'filter', 'node', 'paragraphs', 'language', 'field', 'image', 'file', 'media']);

    $this->createSectionedPageModel();
    $this->setUpCurrentUser();
  }

  /**
   * Everything on a page is attached and the report is empty.
   */
  public function testContentOnThePageIsAttached(): void {
    $first = $this->createItem('What is a will?');
    $second = $this->createItem('Who needs one?');
    $section = $this->createSection([$first, $second]);
    $this->createPage('Wills', [$section]);

    foreach ([$first, $second, $section] as $paragraph) {
      $this->assertSame(DetachedParagraphs::ATTACHED, $this->service()->status($this->reloadParagraph($paragraph)));
    }
    $this->assertSame([], $this->service()->report());
  }

  /**
   * An item removed from its section is detached; its neighbour is not.
   */
  public function testItemRemovedFromItsSectionIsDetached(): void {
    $kept = $this->createItem('Staff Attorney - Boise');
    $removed = $this->createItem('Staff Attorney - Twin Falls');
    $section = $this->createSection([$kept, $removed]);
    $page = $this->createPage('Employment Opportunities', [$section]);

    $this->removeItem($page, $section, $removed);

    $stored = $this->reloadParagraph($removed);
    $this->assertNotNull($stored, 'Removing an item from the page does not delete it.');
    $this->assertSame((string) $section->id(), (string) $stored->get('parent_id')->value, 'The removed item still names its section.');

    $report = $this->service()->report();
    $this->assertSame([(int) $removed->id()], array_keys($report));

    $row = $report[(int) $removed->id()];
    $this->assertSame(DetachedParagraphs::DETACHED, $row['status']);
    $this->assertSame('Removed from its section', $row['reason']);
    $this->assertSame('Staff Attorney - Twin Falls', $row['label']);
    $this->assertSame(sprintf('Employment Opportunities (node %d)', $page->id()), $row['host']);
    $this->assertSame('Title: Staff Attorney - Twin Falls', $row['text']);
    $this->assertSame('', $row['first_seen'], 'Listing does not record anything.');
    $this->assertSame([], $this->container->get('state')->get(DetachedParagraphs::STATE_FIRST_SEEN, []));
  }

  /**
   * A removed section takes the items inside it with it.
   */
  public function testItemsInsideARemovedSectionAreDetached(): void {
    $inner = $this->createItem('Idaho Falls');
    $removed_section = $this->createSection([$inner]);
    $kept_item = $this->createItem('Boise');
    $kept_section = $this->createSection([$kept_item]);
    $page = $this->createPage('Offices', [$kept_section, $removed_section]);

    $this->removeSection($page, $removed_section);

    $report = $this->service()->report();
    $this->assertSame([(int) $inner->id(), (int) $removed_section->id()], array_keys($report));
    $this->assertSame('Inside a section that was removed from its page', $report[(int) $inner->id()]['reason']);
    $this->assertSame('Removed from its page', $report[(int) $removed_section->id()]['reason']);
    $this->assertSame(DetachedParagraphs::ATTACHED, $this->service()->status($this->reloadParagraph($kept_item)));
  }

  /**
   * Paragraphs with no parent, or whose parent is gone, are detached.
   */
  public function testParagraphWithoutAParentIsDetached(): void {
    $stray = $this->createItem('Never placed on a page');

    $orphan = $this->createItem('Left behind');
    $section = $this->createSection([$orphan]);
    $section->delete();

    $report = $this->service()->report();
    $this->assertSame('No parent recorded', $report[(int) $stray->id()]['reason']);
    $this->assertSame('Parent was deleted', $report[(int) $orphan->id()]['reason']);
  }

  /**
   * Content that only a translation of the page uses stays attached.
   *
   * Each language version of a page owns its own copies of the page's
   * sections, so most accordion items on the site are referenced by a
   * translation only.
   */
  public function testContentUsedOnlyByATranslationIsAttached(): void {
    ConfigurableLanguage::createFromLangcode('es')->save();

    $english_item = $this->createItem('What is a will?');
    $english_section = $this->createSection([$english_item]);
    $spanish_item = $this->createItem('What is a will? (copy on the Spanish page)');
    $spanish_section = $this->createSection([$spanish_item]);

    $page = $this->createPage('Wills', [$english_section]);
    $page->addTranslation('es', ['title' => 'Testamentos', 'field_sections' => [$spanish_section]]);
    $page->save();

    $this->assertSame([], $this->service()->report(), 'Neither language version has anything detached.');

    // Removing the English section must not touch the Spanish copies.
    $this->removeSection($page, $english_section);

    $report = $this->service()->report();
    $this->assertSame([(int) $english_item->id(), (int) $english_section->id()], array_keys($report));
    $this->assertSame(DetachedParagraphs::ATTACHED, $this->service()->status($this->reloadParagraph($spanish_item)));
    $this->assertSame(DetachedParagraphs::ATTACHED, $this->service()->status($this->reloadParagraph($spanish_section)));
  }

  /**
   * Content added in a pending draft of the page stays attached.
   *
   * New paragraphs are handed to the page unsaved, as the widget does, so
   * their first revision records the page as parent.
   */
  public function testContentAddedInAPendingDraftIsAttached(): void {
    $published_section = $this->createSection([$this->createItem('Published item')]);
    $page = $this->createPage('Events', [$published_section]);

    $draft_item = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => 'Item added in a draft']);
    $draft_section = Paragraph::create(['type' => 'accordion_section', 'field_accordion_items' => [$draft_item]]);
    $page->set('field_sections', [$published_section, $draft_section]);
    $page->setNewRevision(TRUE);
    $page->isDefaultRevision(FALSE);
    $page->save();

    $this->assertSame([], $this->service()->report());
    $results = $this->service()->delete([(int) $draft_item->id(), (int) $draft_section->id()]);
    $this->assertSame(['skipped', 'skipped'], array_column($results, 'result'));
    $this->assertNotNull($this->reloadParagraph($draft_item));
  }

  /**
   * Existing paragraphs that only a pending draft links to stay attached.
   *
   * These were saved before the draft used them, so their current revision
   * records no parent; only the revision the draft created does.
   */
  public function testExistingContentLinkedOnlyByAPendingDraftIsAttached(): void {
    $published_section = $this->createSection([$this->createItem('Published item')]);
    $page = $this->createPage('Events', [$published_section]);

    $draft_item = $this->createItem('Item added in a draft');
    $draft_section = $this->createSection([$draft_item]);
    $page->set('field_sections', [$published_section, $draft_section]);
    $page->setNewRevision(TRUE);
    $page->isDefaultRevision(FALSE);
    $page->save();

    $current = $this->container->get('entity_type.manager')->getStorage('node')->load($page->id());
    $this->assertCount(1, $current->get('field_sections'), 'The published version does not list the draft section.');

    $this->assertSame([], $this->service()->report());
    $results = $this->service()->delete([(int) $draft_item->id(), (int) $draft_section->id()]);
    $this->assertSame(['skipped', 'skipped'], array_column($results, 'result'));
    $this->assertNotNull($this->reloadParagraph($draft_item));
  }

  /**
   * Delete removes detached paragraphs and refuses everything else.
   */
  public function testDeleteRemovesOnlyWhatIsStillDetached(): void {
    $kept = $this->createItem('Kept');
    $removed = $this->createItem('Removed');
    $section = $this->createSection([$kept, $removed]);
    $page = $this->createPage('Careers', [$section]);
    $this->removeItem($page, $section, $removed);

    $results = $this->service()->delete([(int) $removed->id(), (int) $kept->id(), 99999]);

    $this->assertSame('deleted', $results[(int) $removed->id()]['result']);
    $this->assertSame('skipped', $results[(int) $kept->id()]['result']);
    $this->assertSame('It is on a page now.', $results[(int) $kept->id()]['detail']);
    $this->assertSame('skipped', $results[99999]['result']);

    $this->assertNull($this->reloadParagraph($removed));
    $this->assertNotNull($this->reloadParagraph($kept));
    $this->assertNotNull($this->reloadParagraph($section));
  }

  /**
   * A removed section and the items inside it can be deleted in one call.
   */
  public function testDeleteHandlesASectionTogetherWithItsItems(): void {
    $inner = $this->createItem('Inner');
    $removed_section = $this->createSection([$inner]);
    $page = $this->createPage('Careers', [$this->createSection([$this->createItem('Stays')]), $removed_section]);
    $this->removeSection($page, $removed_section);

    $results = $this->service()->delete([(int) $removed_section->id(), (int) $inner->id()]);

    $this->assertSame(['deleted', 'deleted'], array_column($results, 'result'));
    $this->assertNull($this->reloadParagraph($inner));
    $this->assertNull($this->reloadParagraph($removed_section));
    $this->assertSame([], $this->service()->report());
  }

  /**
   * An old revision of the page still loads, and can be reverted to.
   *
   * After the delete, the old revision's field rows point at a paragraph that
   * no longer exists. The old revision must show the page without that item
   * rather than fail, and reverting to it must save.
   */
  public function testOldPageRevisionSurvivesTheDelete(): void {
    $kept = $this->createItem('Kept');
    $removed = $this->createItem('Removed');
    $section = $this->createSection([$kept, $removed]);
    $page = $this->createPage('Careers', [$section]);
    $old_revision_id = $page->getRevisionId();

    $this->removeItem($page, $section, $removed);
    $this->assertSame('deleted', $this->service()->delete([(int) $removed->id()])[(int) $removed->id()]['result']);

    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node_storage->resetCache();
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();

    $old = $node_storage->loadRevision($old_revision_id);
    $this->assertInstanceOf(NodeInterface::class, $old);
    $this->assertSame(['Kept'], $this->itemTitles($old), 'The old revision shows what is left.');

    // Revert: save the old revision as the new current one.
    $old->setNewRevision(TRUE);
    $old->isDefaultRevision(TRUE);
    $old->save();

    $node_storage->resetCache();
    $current = $node_storage->load($page->id());
    $this->assertSame(['Kept'], $this->itemTitles($current), 'The reverted page shows what is left.');
    $this->assertSame(DetachedParagraphs::ATTACHED, $this->service()->status($this->reloadParagraph($kept)));
    $this->assertSame([], $this->service()->report());
  }

  /**
   * The sweep deletes only after the grace period, and forgets re-attached items.
   */
  public function testSweepWaitsForTheGracePeriod(): void {
    $start = 1800000000;
    $state = $this->container->get('state');

    $removed = $this->createItem('Removed');
    $restored = $this->createItem('Removed, then put back');
    $section = $this->createSection([$this->createItem('Kept'), $removed, $restored]);
    $page = $this->createPage('Careers', [$section]);
    $this->removeItem($page, $section, $removed);
    $this->removeItem($page, $section, $restored);

    $first = $this->service($start)->sweep(30, 10);
    $this->assertSame(2, $first['detached']);
    $this->assertSame(2, $first['newly_seen']);
    $this->assertSame(0, $first['due']);
    $this->assertSame([], $first['results']);
    $this->assertSame(
      [(int) $removed->id() => $start, (int) $restored->id() => $start],
      $state->get(DetachedParagraphs::STATE_FIRST_SEEN),
    );

    // An editor puts one of them back.
    $section = $this->reloadParagraph($section);
    $section->set('field_accordion_items', array_merge($section->get('field_accordion_items')->referencedEntities(), [$this->reloadParagraph($restored)]));
    $section->setNeedsSave(TRUE);
    $page = $this->container->get('entity_type.manager')->getStorage('node')->load($page->id());
    $page->set('field_sections', [$section]);
    $page->setNewRevision(TRUE);
    $page->save();

    $early = $this->service($start + 29 * self::DAY)->sweep(30, 10);
    $this->assertSame([], $early['results'], 'Nothing is deleted before the grace period ends.');
    $this->assertSame(0, $early['newly_seen']);
    $this->assertSame([(int) $removed->id() => $start], $state->get(DetachedParagraphs::STATE_FIRST_SEEN), 'The item that was put back is forgotten.');

    $late = $this->service($start + 30 * self::DAY)->sweep(30, 10);
    $this->assertSame(1, $late['due']);
    $this->assertSame('deleted', $late['results'][(int) $removed->id()]['result']);
    $this->assertNull($this->reloadParagraph($removed));
    $this->assertNotNull($this->reloadParagraph($restored));
    $this->assertSame([], $state->get(DetachedParagraphs::STATE_FIRST_SEEN));
  }

  /**
   * The sweep deletes no more than its limit and leaves the rest for later.
   */
  public function testSweepRespectsItsLimit(): void {
    $start = 1800000000;
    $items = [$this->createItem('One'), $this->createItem('Two'), $this->createItem('Three')];
    $section = $this->createSection($items);
    $page = $this->createPage('Careers', [$section, $this->createSection([$this->createItem('Kept')])]);
    $this->removeSection($page, $section);

    $this->service($start)->sweep(30, 10);
    $summary = $this->service($start + 31 * self::DAY)->sweep(30, 2);

    $this->assertSame(4, $summary['due']);
    $this->assertCount(2, array_filter($summary['results'], static fn (array $r): bool => $r['result'] === 'deleted'));
    $this->assertCount(2, $this->container->get('state')->get(DetachedParagraphs::STATE_FIRST_SEEN), 'The rest are still on the list.');
  }

  /**
   * Cron does nothing until the sweep is switched on, then runs weekly.
   */
  public function testCronRunsOnlyWhenSwitchedOnAndOnlyWeekly(): void {
    $start = 1800000000;
    $state = $this->container->get('state');
    $first = $this->createItem('First');
    $section = $this->createSection([$first, $this->createItem('Kept')]);
    $page = $this->createPage('Careers', [$section]);
    $this->removeItem($page, $section, $first);

    // Not configured at all: the shipped default is off.
    $this->service($start)->cron();
    $this->assertNull($state->get(DetachedParagraphs::STATE_FIRST_SEEN));
    $this->assertNotNull($this->reloadParagraph($first));

    $this->installConfig(['ilas_seo']);
    $this->service($start)->cron();
    $this->assertNull($state->get(DetachedParagraphs::STATE_FIRST_SEEN), 'The installed default is off as well.');

    $this->config('ilas_seo.settings')
      ->set('detached_paragraphs.sweep_enabled', TRUE)
      ->set('detached_paragraphs.grace_days', 30)
      ->save();

    $this->service($start)->cron();
    $this->assertSame([(int) $first->id() => $start], $state->get(DetachedParagraphs::STATE_FIRST_SEEN), 'The first run only records.');
    $this->assertNotNull($this->reloadParagraph($first));

    // A second cron run the next day is too soon, even with a new candidate.
    $second = $this->createItem('Second');
    $this->service($start + self::DAY)->cron();
    $this->assertArrayNotHasKey((int) $second->id(), $state->get(DetachedParagraphs::STATE_FIRST_SEEN));

    $this->service($start + 7 * self::DAY)->cron();
    $this->assertArrayHasKey((int) $second->id(), $state->get(DetachedParagraphs::STATE_FIRST_SEEN));
    $this->assertNotNull($this->reloadParagraph($first), 'Seven days is inside the grace period.');

    $this->service($start + 35 * self::DAY)->cron();
    $this->assertNull($this->reloadParagraph($first), 'Deleted once the grace period has passed.');
    $this->assertNotNull($this->reloadParagraph($second), 'Seen 28 days ago, so not yet.');
  }

  /**
   * The report names documents that nothing else would reference.
   */
  public function testReportNamesDocumentsLeftBehind(): void {
    $media_type = $this->createMediaType('file', ['id' => 'document']);
    FieldStorageConfig::create([
      'field_name' => 'field_accordion_file',
      'entity_type' => 'paragraph',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'media'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_accordion_file',
      'entity_type' => 'paragraph',
      'bundle' => 'accordion_item',
      'label' => 'File',
    ])->save();

    $only_here = Media::create(['bundle' => $media_type->id(), 'name' => 'mflu-staff-attorney-posting.pdf']);
    $only_here->save();
    $shared = Media::create(['bundle' => $media_type->id(), 'name' => 'application-form.pdf']);
    $shared->save();

    $kept = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => 'Open posting', 'field_accordion_file' => $shared]);
    $kept->save();
    $removed = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => 'Closed posting', 'field_accordion_file' => $only_here]);
    $removed->save();
    $reposted = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => 'Closed posting, posted again and closed again', 'field_accordion_file' => $only_here]);
    $reposted->save();
    $removed_too = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => 'Closed posting, same form', 'field_accordion_file' => $shared]);
    $removed_too->save();

    $section = $this->createSection([$kept, $removed, $reposted, $removed_too]);
    $page = $this->createPage('Careers', [$section]);
    $this->removeItem($page, $section, $removed);
    $this->removeItem($page, $this->reloadParagraph($section), $reposted);
    $this->removeItem($page, $this->reloadParagraph($section), $removed_too);

    $report = $this->service()->report();

    // Two removed postings share one PDF. Neither counts as a use of it.
    $left_behind = [sprintf('%d mflu-staff-attorney-posting.pdf (nothing else uses it; in site search)', $only_here->id())];
    $this->assertSame($left_behind, $report[(int) $removed->id()]['media']);
    $this->assertSame($left_behind, $report[(int) $reposted->id()]['media']);
    $this->assertSame(
      $left_behind,
      $this->service()->report([(int) $removed->id()])[(int) $removed->id()]['media'],
      'Listing one paragraph by id gives the same answer as the full list.',
    );
    $this->assertSame(
      [sprintf('%d application-form.pdf (also used by paragraph %d; in site search)', $shared->id(), $kept->id())],
      $report[(int) $removed_too->id()]['media'],
    );

    // An unpublished document is reported as such: it is already out of
    // site search.
    $only_here->setUnpublished()->save();
    $this->assertSame(
      [sprintf('%d mflu-staff-attorney-posting.pdf (nothing else uses it; unpublished)', $only_here->id())],
      $this->service()->report()[(int) $removed->id()]['media'],
    );

    // Deleting the paragraph leaves the document alone; staff decide on it.
    $this->service()->delete([(int) $removed->id()]);
    $this->assertNotNull(Media::load($only_here->id()));

    // Once staff delete the document, the other removed posting that pointed
    // at it has nothing left behind to report.
    Media::load($only_here->id())->delete();
    $this->assertSame([], $this->service()->report()[(int) $reposted->id()]['media']);
  }

  /**
   * Returns the service, optionally with the clock set.
   */
  private function service(?int $now = NULL): DetachedParagraphs {
    if ($now === NULL) {
      return $this->container->get('ilas_seo.detached_paragraphs');
    }

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now);

    return new DetachedParagraphs(
      $this->container->get('entity_type.manager'),
      $this->container->get('entity_field.manager'),
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $time,
      $this->container->get('logger.factory'),
    );
  }

  /**
   * Returns the titles of the items a page revision shows.
   *
   * Uses referencedEntities(), which is what the formatter and the structured
   * data builder use, so a reference to a deleted paragraph is skipped.
   *
   * @return string[]
   *   Item titles in page order.
   */
  private function itemTitles(NodeInterface $page): array {
    $titles = [];
    foreach ($page->get('field_sections')->referencedEntities() as $section) {
      foreach ($section->get('field_accordion_items')->referencedEntities() as $item) {
        $titles[] = (string) $item->get('field_accordion_title')->value;
      }
    }

    return $titles;
  }

}
