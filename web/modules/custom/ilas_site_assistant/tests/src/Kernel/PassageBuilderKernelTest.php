<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\ilas_site_assistant\Service\PassageBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\Group;

/**
 * Passages are built from approved pages downwards, and only from them.
 *
 * Uses real pages and paragraphs: a resource page with an accordion section,
 * an FAQ section, topic cards, an unpublished item, a job category and a
 * translation that owns its own copies.
 */
#[Group('ilas_site_assistant')]
final class PassageBuilderKernelTest extends KernelTestBase {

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
    'path',
    'path_alias',
    'node',
    'entity_reference_revisions',
    'paragraphs',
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
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('assistant_passage');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter']);

    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->container->get('language_manager')->reset();

    $this->createContentModel();
    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', [
        'enforce' => TRUE,
        'host_bundles' => ['resource'],
        'host_uuids' => [],
      ])
      ->save();
  }

  /**
   * Saving an approved page writes its passages, with the page's own anchors.
   */
  public function testSavedPageGetsItemAndPageTextPassages(): void {
    $notice = $this->accordionItem('Notice - what it says', '<p>The notice must give <strong>3 days</strong> to pay.</p><ul><li>It names the amount.</li></ul>');
    $custom = $this->accordionItem('Where to file', '<p>File at the county courthouse.</p>', 'filing');
    $hidden = $this->accordionItem('Draft item', '<p>Unpublished wording that must stay out.</p>', '', FALSE);
    $empty = $this->accordionItem('Forms', '');
    $document_only = $this->paragraph('accordion_item', [
      'field_accordion_title' => 'Eviction answer form',
      'field_accordion_file' => ['target_id' => 1],
    ]);
    $question = $this->faqItem('Can I be evicted in winter?', '<p>Yes. Idaho has no winter rule.</p>');
    $job = $this->accordionItem('Staff Attorney', '<p>We are hiring a staff attorney in Boise.</p>');

    $page = $this->page('resource', 'Evictions', '/resources/evictions', [
      'field_main_content' => ['value' => '<p>This page explains how an eviction works in Idaho and what a tenant can do.</p>', 'format' => 'plain_text'],
      'field_sections' => [
        $this->section('accordion_section', 'field_title', 'Before court', 'field_accordion_items', [$notice, $custom, $hidden, $empty, $document_only]),
        $this->section('faq_smart_section', 'field_faq_section_title', 'Questions', 'field_faq_items', [$question]),
        $this->section('job_category', 'field_category_name', 'Open positions', 'field_category_jobs', [$job]),
        $this->paragraph('quick_fact', ['field_stat_label' => 'Clients helped']),
      ],
      'field_topic_cards' => [
        $this->paragraph('topic_card', ['field_topic_title' => 'Housing', 'field_topic_description' => 'Evictions, repairs and deposits for renters.']),
        $this->paragraph('topic_card', ['field_topic_title' => 'Family', 'field_topic_description' => 'Divorce, custody and protection orders.']),
      ],
    ]);

    $rows = $this->rowsOf($page);
    $nid = (int) $page->id();

    $this->assertSame($this->sorted([
      "web:$nid:f.field_main_content:0",
      "web:$nid:g.field_topic_cards:0",
      "web:$nid:p{$custom->id()}:0",
      "web:$nid:p{$notice->id()}:0",
      "web:$nid:p{$question->id()}:0",
      "web:$nid:p{$document_only->id()}:0",
    ]), $this->sorted(array_keys($rows)));

    $row = $rows["web:$nid:p{$notice->id()}:0"];
    $this->assertSame('Evictions', $row->get('title')->value);
    $this->assertSame('Notice - what it says', $row->get('heading')->value);
    $this->assertSame('Before court > Notice - what it says', $row->get('heading_path')->value);
    // The page template keeps the run of hyphens; so must the link.
    $this->assertSame('notice---what-it-says', $row->get('anchor')->value);
    $this->assertSame('/resources/evictions#notice---what-it-says', $row->getPassageUrl());
    $this->assertSame("The notice must give 3 days to pay.\nIt names the amount.", $row->getText());
    $this->assertSame(12, (int) $row->get('word_count')->value);
    $this->assertSame('web', $row->get('kind')->value);
    $this->assertSame('paragraph', $row->get('source_type')->value);
    $this->assertSame((int) $notice->id(), (int) $row->get('source_id')->value);
    $this->assertSame((string) $notice->uuid(), $row->get('source_uuid')->value);
    $this->assertSame((string) $page->uuid(), $row->get('host_uuid')->value);
    $this->assertSame('resource', $row->get('host_bundle')->value);
    $this->assertSame('en', $row->language()->getId());

    $this->assertSame('/resources/evictions#filing', $rows["web:$nid:p{$custom->id()}:0"]->getPassageUrl(), "The editor's own anchor wins.");
    $this->assertSame('/resources/evictions#can-i-be-evicted-in-winter', $rows["web:$nid:p{$question->id()}:0"]->getPassageUrl());
    $this->assertSame('Questions > Can I be evicted in winter?', $rows["web:$nid:p{$question->id()}:0"]->get('heading_path')->value);

    // An item that only offers a document is found by its title; an item
    // with neither text nor document ("Forms") has no passage.
    $document_row = $rows["web:$nid:p{$document_only->id()}:0"];
    $this->assertSame('Eviction answer form', $document_row->getText());
    $this->assertSame('/resources/evictions#eviction-answer-form', $document_row->getPassageUrl());

    $page_text = $rows["web:$nid:f.field_main_content:0"];
    $this->assertSame('', (string) $page_text->get('source_uuid')->value);
    $this->assertSame('/resources/evictions', $page_text->getPassageUrl());
    $this->assertSame('', (string) $page_text->get('anchor')->value);
    $this->assertSame("Housing: Evictions, repairs and deposits for renters.\nFamily: Divorce, custody and protection orders.", $rows["web:$nid:g.field_topic_cards:0"]->getText());

    $everything = implode("\n", array_map(static fn (AssistantPassage $r): string => $r->getText(), $rows));
    $this->assertStringNotContainsString('Unpublished wording', $everything);
    $this->assertStringNotContainsString('staff attorney', $everything);
    // The counter runs across builds (a full rebuild reports the total), so
    // count one build of this page.
    $this->builder()->resetUnmappedTypes();
    $this->builder()->buildForHost($page);
    $this->assertSame(['quick_fact' => 1], $this->builder()->unmappedTypes(), 'A paragraph type without a rule is counted, not guessed at.');
  }

  /**
   * A second build writes nothing; an edit rewrites only what changed.
   */
  public function testRebuildWritesOnlyWhatChanged(): void {
    $first = $this->accordionItem('First', '<p>First answer, as written at the start.</p>');
    $second = $this->accordionItem('Second', '<p>Second answer, never edited in this test.</p>');
    $section = $this->section('accordion_section', 'field_title', 'Topics', 'field_accordion_items', [$first, $second]);
    $page = $this->page('resource', 'Deposits', '/resources/deposits', ['field_sections' => [$section]]);

    // Two items and the passage made from the title.
    $this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 3], $this->builder()->syncHost($page));
    $changed_before = $this->changedTimes($page);

    $first->set('field_accordion_body', ['value' => '<p>First answer, corrected.</p>', 'format' => 'plain_text'])->save();
    $page = $this->reloadNode($page);
    $page->save();
    $rows = $this->rowsOf($page);
    $this->assertSame('First answer, corrected.', $rows["web:{$page->id()}:p{$first->id()}:0"]->getText());
    $this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 3], $this->builder()->syncHost($page));
    $changed_after = $this->changedTimes($page);
    $this->assertSame(
      $changed_before["web:{$page->id()}:p{$second->id()}:0"],
      $changed_after["web:{$page->id()}:p{$second->id()}:0"],
      'The untouched item was not rewritten.',
    );

    // Taking an item off the page removes its passage.
    $section->set('field_accordion_items', [$this->reference($second)])->save();
    $page = $this->reloadNode($page);
    $page->save();
    $this->assertArrayNotHasKey("web:{$page->id()}:p{$first->id()}:0", $this->rowsOf($page));
    $this->assertCount(2, $this->rowsOf($page));
  }

  /**
   * A long item becomes numbered parts that share the item's anchor.
   */
  public function testLongItemBecomesParts(): void {
    $paragraphs = '';
    for ($i = 1; $i <= 6; $i++) {
      $paragraphs .= '<p>' . implode(' ', array_map(static fn (int $n): string => "p{$i}w{$n}", range(1, 150))) . '</p>';
    }
    $long = $this->accordionItem('Everything about notices', $paragraphs);
    $page = $this->page('resource', 'Notices', '/resources/notices', [
      'field_sections' => [$this->section('accordion_section', 'field_title', 'Guide', 'field_accordion_items', [$long])],
    ]);

    $rows = $this->rowsOf($page);
    $parts = array_filter($rows, static fn (AssistantPassage $row): bool => (int) $row->get('source_id')->value === (int) $long->id());

    // 900 words in blocks of 150: two blocks to a part.
    $this->assertCount(3, $parts);
    foreach ([0, 1, 2] as $number) {
      $row = $rows["web:{$page->id()}:p{$long->id()}:$number"];
      $this->assertSame($number, (int) $row->get('part')->value);
      $this->assertSame(300, (int) $row->get('word_count')->value);
      $this->assertSame('/resources/notices#everything-about-notices', $row->getPassageUrl());
    }
  }

  /**
   * Pages that are not sources get no passages, and lose the ones they had.
   */
  public function testOnlySourcePagesHavePassages(): void {
    $item = static fn (PassageBuilderKernelTest $test, string $title): array => [
      'field_sections' => [$test->section('accordion_section', 'field_title', 'Section', 'field_accordion_items', [
        $test->accordionItem($title, '<p>Text of ' . $title . ' that could be quoted.</p>'),
      ]),
      ],
    ];

    $careers = $this->page('employment', 'Careers', '/careers', $item($this, 'Paralegal'));
    $unlisted = $this->page('standard_page', 'Board of directors', '/about/board', $item($this, 'Members'));
    $listed = $this->page('standard_page', 'Senior legal hotline', '/hotline', $item($this, 'Hours'));
    $draft = $this->page('resource', 'Unfinished guide', '/resources/unfinished', $item($this, 'Outline'), FALSE);
    $live = $this->page('resource', 'Repairs', '/resources/repairs', $item($this, 'Heat'));

    $this->assertCount(0, $this->rowsOf($careers), 'Job postings are never sources.');
    $this->assertCount(0, $this->rowsOf($unlisted), 'A page type that is not a source type needs to be listed.');
    $this->assertCount(0, $this->rowsOf($listed), 'Not listed yet.');
    $this->assertCount(0, $this->rowsOf($draft), 'Unpublished pages are not sources.');
    $this->assertCount(2, $this->rowsOf($live));

    // Listing a page changes configuration, not the page: the cron check
    // notices and rebuilds.
    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility.host_uuids', [(string) $listed->uuid()])
      ->save();
    $totals = $this->builder()->rebuildIfSourceListChanged();
    $this->assertNotNull($totals);
    $this->assertCount(2, $this->rowsOf($listed));
    $this->assertNull($this->builder()->rebuildIfSourceListChanged(), 'Nothing to do until the list changes again.');

    // Unpublishing a page removes its passages on save.
    $live->setUnpublished()->save();
    $this->assertCount(0, $this->rowsOf($live));

    // Deleting a page removes its passages.
    $listed_id = (int) $listed->id();
    $listed->delete();
    $this->assertCount(0, $this->storage()->loadByProperties(['host_nid' => $listed_id]));
  }

  /**
   * A translation's own copies of the items never become passages.
   */
  public function testTranslationCopiesAreNotRead(): void {
    $current = $this->accordionItem('Deposit refund', '<p>Current wording: 21 days.</p>');
    $copy = $this->accordionItem('Deposit refund', '<p>Older wording: 30 days.</p>');
    $page = $this->page('resource', 'Deposits', '/resources/deposits', [
      'field_sections' => [$this->section('accordion_section', 'field_title', 'Money', 'field_accordion_items', [$current])],
    ]);
    $page->addTranslation('es', [
      'title' => 'Depositos',
      'field_sections' => [$this->section('accordion_section', 'field_title', 'Dinero', 'field_accordion_items', [$copy])],
    ])->save();

    $rows = $this->rowsOf($page);

    $this->assertCount(2, $rows);
    $this->assertSame('Current wording: 21 days.', $rows["web:{$page->id()}:p{$current->id()}:0"]->getText());
    $this->assertArrayNotHasKey("web:{$page->id()}:p{$copy->id()}:0", $rows);
    foreach ($rows as $row) {
      $this->assertSame('Deposits', $row->get('title')->value);
      $this->assertSame('en', $row->language()->getId());
    }
  }

  /**
   * A full rebuild visits every source page and removes leftovers.
   */
  public function testFullRebuildRemovesLeftoverRows(): void {
    $page = $this->page('resource', 'Repairs', '/resources/repairs', [
      'field_main_content' => ['value' => '<p>What to do when the landlord will not make repairs you asked for.</p>', 'format' => 'plain_text'],
    ]);
    // A row whose page is gone, as a failed delete would leave behind.
    $this->storage()->create([
      'passage_key' => 'web:9999:f.field_main_content:0',
      'kind' => 'web',
      'host_nid' => 9999,
      'text' => 'Left behind.',
      'content_hash' => 'x',
    ])->save();
    // Empty the store for the real page, as on a site that has just been updated.
    $this->storage()->delete($this->rowsOf($page));

    $dry = $this->builder()->rebuildAll(NULL, TRUE);
    $this->assertSame(1, $dry['created']);
    $this->assertSame(1, $dry['deleted']);
    $this->assertCount(0, $this->rowsOf($page), 'A dry run writes nothing.');
    $this->assertCount(1, $this->storage()->loadByProperties(['host_nid' => 9999]));

    $totals = $this->builder()->rebuildAll();
    $this->assertSame(2, $totals['hosts']);
    $this->assertSame(1, $totals['hosts_with_passages']);
    $this->assertSame(1, $totals['passages']);
    $this->assertSame(1, $totals['created']);
    $this->assertSame(1, $totals['deleted']);
    $this->assertCount(1, $this->rowsOf($page));
    $this->assertCount(0, $this->storage()->loadByProperties(['host_nid' => 9999]));

    $again = $this->builder()->rebuildAll();
    $this->assertSame([0, 0, 0, 1], [$again['created'], $again['updated'], $again['deleted'], $again['unchanged']]);
  }

  /**
   * Every listed text field of the page becomes page text, in its own rows.
   */
  public function testEachListedPageFieldIsRead(): void {
    $page = $this->page('resource', 'Guardianship', '/resources/guardianship', [
      'field_main_content' => ['value' => '<p>A guardian makes decisions for a person who cannot make them alone.</p>', 'format' => 'plain_text'],
      'field_legal_content_description' => ['value' => '<p>This guide explains when a court appoints a guardian in Idaho.</p>', 'format' => 'plain_text'],
    ]);

    $rows = $this->rowsOf($page);
    $nid = (int) $page->id();

    $this->assertSame($this->sorted(["web:$nid:f.field_main_content:0", "web:$nid:f.field_legal_content_description:0"]), $this->sorted(array_keys($rows)));
    $this->assertSame('This guide explains when a court appoints a guardian in Idaho.', $rows["web:$nid:f.field_legal_content_description:0"]->getText());
    $this->assertSame('node', $rows["web:$nid:f.field_legal_content_description:0"]->get('source_type')->value);
    $this->assertSame('field_legal_content_description', $rows["web:$nid:f.field_legal_content_description:0"]->get('source_field')->value);
  }

  /**
   * The store can be switched off without a release.
   */
  public function testSwitchedOffStoreIsNotWritten(): void {
    $this->config('ilas_site_assistant.settings')->set('passage_store.enabled', FALSE)->save();

    $page = $this->page('resource', 'Repairs', '/resources/repairs', [
      'field_main_content' => ['value' => '<p>What to do when the landlord will not make repairs you asked for.</p>', 'format' => 'plain_text'],
    ]);

    $this->assertFalse($this->builder()->isStoreReady());
    $this->assertCount(0, $this->rowsOf($page));
  }

  /**
   * Returns the builder service.
   */
  private function builder(): PassageBuilder {
    return $this->container->get('ilas_site_assistant.passage_builder');
  }

  /**
   * Returns the passage storage.
   */
  private function storage(): object {
    return $this->container->get('entity_type.manager')->getStorage('assistant_passage');
  }

  /**
   * Loads the stored passages of a page, keyed by passage key.
   *
   * @return array<string, \Drupal\ilas_site_assistant\Entity\AssistantPassage>
   *   The rows.
   */
  private function rowsOf(NodeInterface $page): array {
    $this->storage()->resetCache();
    $rows = [];
    foreach ($this->storage()->loadByProperties(['host_nid' => $page->id()]) as $row) {
      $rows[$row->getPassageKey()] = $row;
    }

    return $rows;
  }

  /**
   * Returns each row's last-written time, keyed by passage key.
   *
   * @return array<string, int>
   *   Changed times.
   */
  private function changedTimes(NodeInterface $page): array {
    return array_map(static fn (AssistantPassage $row): int => (int) $row->getChangedTime(), $this->rowsOf($page));
  }

  /**
   * Sorts a list of strings.
   *
   * @param string[] $values
   *   The values.
   *
   * @return string[]
   *   The values, sorted.
   */
  private function sorted(array $values): array {
    sort($values);
    return $values;
  }

  /**
   * Loads a fresh copy of a page.
   */
  private function reloadNode(NodeInterface $page): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$page->id()]);
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $loaded = $storage->load($page->id());
    $this->assertInstanceOf(NodeInterface::class, $loaded);
    return $loaded;
  }

  /**
   * Creates a page with an alias.
   *
   * @param string $type
   *   The page type.
   * @param string $title
   *   The title.
   * @param string $alias
   *   The path.
   * @param array<string, mixed> $fields
   *   Field values; paragraph fields take Paragraph objects.
   * @param bool $published
   *   Whether the page is published.
   */
  private function page(string $type, string $title, string $alias, array $fields, bool $published = TRUE): NodeInterface {
    foreach ($fields as $name => $value) {
      if (is_array($value) && $value !== [] && reset($value) instanceof Paragraph) {
        $fields[$name] = array_map(fn (Paragraph $paragraph): array => $this->reference($paragraph), $value);
      }
    }
    $page = Node::create([
      'type' => $type,
      'title' => $title,
      'langcode' => 'en',
      'status' => $published ? Node::PUBLISHED : Node::NOT_PUBLISHED,
    ] + $fields);
    // The alias has to exist before the save that builds the passages.
    $page->save();
    PathAlias::create(['path' => '/node/' . $page->id(), 'alias' => $alias, 'langcode' => 'en'])->save();
    $page->save();

    return $page;
  }

  /**
   * Creates a paragraph that groups other paragraphs.
   *
   * @param string $type
   *   The paragraph type.
   * @param string $title_field
   *   The title field.
   * @param string $title
   *   The title.
   * @param string $children_field
   *   The field holding the children.
   * @param \Drupal\paragraphs\Entity\Paragraph[] $children
   *   The children.
   */
  public function section(string $type, string $title_field, string $title, string $children_field, array $children): Paragraph {
    return $this->paragraph($type, [
      $title_field => $title,
      $children_field => array_map(fn (Paragraph $child): array => $this->reference($child), $children),
    ]);
  }

  /**
   * Creates an accordion item.
   */
  public function accordionItem(string $title, string $body, string $anchor = '', bool $published = TRUE): Paragraph {
    return $this->paragraph('accordion_item', [
      'field_accordion_title' => $title,
      'field_accordion_body' => $body === '' ? [] : ['value' => $body, 'format' => 'plain_text'],
      'field_anchor_id' => $anchor,
      'status' => $published,
    ]);
  }

  /**
   * Creates an FAQ item.
   */
  private function faqItem(string $question, string $answer): Paragraph {
    return $this->paragraph('faq_item', [
      'field_faq_question' => $question,
      'field_faq_answer' => ['value' => $answer, 'format' => 'plain_text'],
    ]);
  }

  /**
   * Creates and saves a paragraph.
   *
   * @param string $type
   *   The paragraph type.
   * @param array<string, mixed> $values
   *   Field values.
   */
  private function paragraph(string $type, array $values): Paragraph {
    $paragraph = Paragraph::create(['type' => $type, 'langcode' => 'en'] + $values);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Builds a revision reference value.
   *
   * @return array{target_id: int|string|null, target_revision_id: int|string|null}
   *   The field value.
   */
  private function reference(Paragraph $paragraph): array {
    return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
  }

  /**
   * Creates the page types, paragraph types and fields the builder reads.
   */
  private function createContentModel(): void {
    foreach (['resource', 'standard_page', 'employment'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    $paragraph_types = ['accordion_section', 'accordion_item', 'faq_smart_section', 'faq_item', 'job_category', 'topic_card', 'quick_fact'];
    foreach ($paragraph_types as $type) {
      ParagraphsType::create(['id' => $type, 'label' => $type])->save();
    }

    $paragraphs = ['target_type' => 'paragraph'];
    $fields = [
      // Entity type, field, type, storage settings, cardinality, bundles.
      ['node', 'field_main_content', 'text_long', [], 1, ['resource', 'standard_page', 'employment']],
      ['node', 'field_legal_content_description', 'text_long', [], 1, ['resource']],
      ['node', 'field_sections', 'entity_reference_revisions', $paragraphs, -1, ['resource', 'standard_page', 'employment']],
      ['node', 'field_topic_cards', 'entity_reference_revisions', $paragraphs, -1, ['resource']],
      ['paragraph', 'field_title', 'string', [], 1, ['accordion_section']],
      ['paragraph', 'field_accordion_items', 'entity_reference_revisions', $paragraphs, -1, ['accordion_section']],
      ['paragraph', 'field_accordion_title', 'string', [], 1, ['accordion_item']],
      ['paragraph', 'field_accordion_body', 'text_long', [], 1, ['accordion_item']],
      // On the site this points at a document; any reference will do here.
      ['paragraph', 'field_accordion_file', 'entity_reference', ['target_type' => 'user'], 1, ['accordion_item']],
      ['paragraph', 'field_anchor_id', 'string', [], 1, ['accordion_item', 'faq_item']],
      ['paragraph', 'field_faq_section_title', 'string', [], 1, ['faq_smart_section']],
      ['paragraph', 'field_faq_items', 'entity_reference_revisions', $paragraphs, -1, ['faq_smart_section']],
      ['paragraph', 'field_faq_question', 'string', [], 1, ['faq_item']],
      ['paragraph', 'field_faq_answer', 'text_long', [], 1, ['faq_item']],
      ['paragraph', 'field_category_name', 'string', [], 1, ['job_category']],
      ['paragraph', 'field_category_jobs', 'entity_reference_revisions', $paragraphs, -1, ['job_category']],
      ['paragraph', 'field_topic_title', 'string', [], 1, ['topic_card']],
      ['paragraph', 'field_topic_description', 'string_long', [], 1, ['topic_card']],
      ['paragraph', 'field_stat_label', 'string', [], 1, ['quick_fact']],
    ];
    foreach ($fields as [$entity_type, $field_name, $type, $settings, $cardinality, $bundles]) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => $type,
        'settings' => $settings,
        'cardinality' => $cardinality,
      ])->save();
      foreach ($bundles as $bundle) {
        FieldConfig::create([
          'entity_type' => $entity_type,
          'bundle' => $bundle,
          'field_name' => $field_name,
          'label' => $field_name,
        ])->save();
      }
    }
  }

}
