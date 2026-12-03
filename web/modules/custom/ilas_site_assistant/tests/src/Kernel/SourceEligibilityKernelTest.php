<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ilas_site_assistant\Service\SourceEligibility;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests source eligibility verdicts against real pages and paragraphs.
 *
 * The fixtures mirror the live content model: a page references accordion
 * sections, each section references accordion items, and every translated
 * version of a page owns its own section with its own copies of the items.
 */
#[Group('ilas_site_assistant')]
final class SourceEligibilityKernelTest extends KernelTestBase {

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
   * The service under test.
   */
  private SourceEligibility $eligibility;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);

    foreach (['resource', 'standard_page', 'employment'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    foreach (['accordion_section', 'accordion_item', 'job_category'] as $type) {
      ParagraphsType::create(['id' => $type, 'label' => $type])->save();
    }
    $this->createReferenceField('node', ['resource', 'standard_page', 'employment'], 'field_sections');
    $this->createReferenceField('paragraph', ['accordion_section'], 'field_accordion_items');
    $this->createReferenceField('paragraph', ['job_category'], 'field_category_jobs');

    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->container->get('language_manager')->reset();

    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', [
        'host_bundles' => ['resource'],
        'host_uuids' => [],
      ])
      ->save();

    $this->eligibility = $this->container->get('ilas_site_assistant.source_eligibility');
  }

  /**
   * An item on the original-language version of an allowed page is eligible.
   */
  public function testItemOnCurrentEnglishPageIsEligible(): void {
    $item = $this->createItem();
    $this->createPage('resource', [$this->createSection([$item])]);

    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->paragraphVerdict($this->reload($item)));
  }

  /**
   * The copy owned by a translated version of the page is not eligible.
   */
  public function testCopyOnTranslatedPageVersionIsAClone(): void {
    $original = $this->createItem();
    $copy = $this->createItem();
    $page = $this->createPage('resource', [$this->createSection([$original])]);
    $page->addTranslation('es', [
      'title' => 'Pagina',
      'field_sections' => [$this->reference($this->createSection([$copy], 'es'))],
    ])->save();

    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->paragraphVerdict($this->reload($original)));
    $this->assertSame(SourceEligibility::TRANSLATION_CLONE, $this->eligibility->paragraphVerdict($this->reload($copy)));
  }

  /**
   * An item removed from its section, or a section removed from its page.
   */
  public function testRemovedItemAndRemovedSectionAreDetached(): void {
    $removed_item = $this->createItem();
    $kept_item = $this->createItem();
    $section = $this->createSection([$removed_item, $kept_item]);
    $this->createPage('resource', [$section]);
    $section = $this->reload($section);
    $section->set('field_accordion_items', [$this->reference($kept_item)])->save();

    $orphan_section_item = $this->createItem();
    $orphan_section = $this->createSection([$orphan_section_item]);
    $page = $this->createPage('resource', [$orphan_section]);
    $page->set('field_sections', [])->save();

    $never_attached = $this->createItem();

    $this->assertSame(SourceEligibility::DETACHED, $this->eligibility->paragraphVerdict($this->reload($removed_item)));
    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->paragraphVerdict($this->reload($kept_item)));
    $this->assertSame(SourceEligibility::DETACHED, $this->eligibility->paragraphVerdict($this->reload($orphan_section_item)));
    $this->assertSame(SourceEligibility::DETACHED, $this->eligibility->paragraphVerdict($this->reload($never_attached)));
  }

  /**
   * Job postings are excluded whether marked by page type or by grouping.
   */
  public function testJobPostingsAreExcluded(): void {
    $on_careers_page = $this->createItem();
    $this->createPage('employment', [$this->createSection([$on_careers_page])]);

    $in_job_category = $this->createItem();
    $category = Paragraph::create([
      'type' => 'job_category',
      'field_category_jobs' => [$this->reference($in_job_category)],
    ]);
    $category->save();
    $this->createPage('resource', [$category]);

    $this->assertSame(SourceEligibility::JOB_POSTING, $this->eligibility->paragraphVerdict($this->reload($on_careers_page)));
    $this->assertSame(SourceEligibility::JOB_POSTING, $this->eligibility->paragraphVerdict($this->reload($in_job_category)));
  }

  /**
   * Unpublished pages, sections and items are excluded.
   */
  public function testUnpublishedPageSectionOrItemIsExcluded(): void {
    $on_unpublished_page = $this->createItem();
    $this->createPage('resource', [$this->createSection([$on_unpublished_page])], published: FALSE);

    $in_unpublished_section = $this->createItem();
    $section = $this->createSection([$in_unpublished_section]);
    $this->createPage('resource', [$section]);
    $this->reload($section)->setUnpublished()->save();

    $unpublished_item = $this->createItem();
    $this->createPage('resource', [$this->createSection([$unpublished_item])]);
    $this->reload($unpublished_item)->setUnpublished()->save();

    foreach ([$on_unpublished_page, $in_unpublished_section, $unpublished_item] as $item) {
      $this->assertSame(SourceEligibility::HOST_UNPUBLISHED, $this->eligibility->paragraphVerdict($this->reload($item)));
    }
  }

  /**
   * Pages outside the allowed types need an explicit entry by UUID.
   */
  public function testPagesOutsideAllowedTypesNeedAnExplicitEntry(): void {
    $item = $this->createItem();
    $page = $this->createPage('standard_page', [$this->createSection([$item])]);

    $this->assertSame(SourceEligibility::HOST_NOT_ALLOWED, $this->eligibility->paragraphVerdict($this->reload($item)));
    $this->assertSame(SourceEligibility::HOST_NOT_ALLOWED, $this->eligibility->nodeVerdict($page));

    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility.host_uuids', [$page->uuid()])
      ->save();

    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->paragraphVerdict($this->reload($item)));
    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->nodeVerdict($page));
    $this->assertTrue(SourceEligibility::isEligible(SourceEligibility::ELIGIBLE));
    $this->assertFalse(SourceEligibility::isEligible(SourceEligibility::HOST_NOT_ALLOWED));
  }

  /**
   * Pages used directly as sources follow the same rules.
   */
  public function testPageVerdicts(): void {
    $this->assertSame(SourceEligibility::ELIGIBLE, $this->eligibility->nodeVerdict($this->createPage('resource', [])));
    $this->assertSame(SourceEligibility::HOST_UNPUBLISHED, $this->eligibility->nodeVerdict($this->createPage('resource', [], published: FALSE)));
    $this->assertSame(SourceEligibility::JOB_POSTING, $this->eligibility->nodeVerdict($this->createPage('employment', [])));
  }

  /**
   * Creates an accordion item.
   */
  private function createItem(): ParagraphInterface {
    $item = Paragraph::create(['type' => 'accordion_item', 'langcode' => 'en']);
    $item->save();
    return $item;
  }

  /**
   * Creates an accordion section holding the given items.
   *
   * @param \Drupal\paragraphs\ParagraphInterface[] $items
   *   The items.
   * @param string $langcode
   *   The section language; translated page versions own sections in their
   *   own language.
   */
  private function createSection(array $items, string $langcode = 'en'): ParagraphInterface {
    $section = Paragraph::create([
      'type' => 'accordion_section',
      'langcode' => $langcode,
      'field_accordion_items' => array_map(fn(ParagraphInterface $item): array => $this->reference($item), $items),
    ]);
    $section->save();
    return $section;
  }

  /**
   * Creates a page holding the given top-level paragraphs.
   *
   * @param string $bundle
   *   The node type.
   * @param \Drupal\paragraphs\ParagraphInterface[] $sections
   *   The top-level paragraphs.
   * @param bool $published
   *   Whether the page is published.
   */
  private function createPage(string $bundle, array $sections, bool $published = TRUE): NodeInterface {
    $page = Node::create([
      'type' => $bundle,
      'title' => 'Page',
      'langcode' => 'en',
      'status' => $published ? NodeInterface::PUBLISHED : NodeInterface::NOT_PUBLISHED,
      'field_sections' => array_map(fn(ParagraphInterface $section): array => $this->reference($section), $sections),
    ]);
    $page->save();
    return $page;
  }

  /**
   * Builds a revision reference value.
   *
   * @return array{target_id: int|string|null, target_revision_id: int|string|null}
   *   The field value.
   */
  private function reference(ParagraphInterface $paragraph): array {
    return [
      'target_id' => $paragraph->id(),
      'target_revision_id' => $paragraph->getRevisionId(),
    ];
  }

  /**
   * Loads a paragraph as retrieval would, with its stored parent pointers.
   */
  private function reload(ParagraphInterface $paragraph): ParagraphInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $loaded = $storage->load($paragraph->id());
    $this->assertInstanceOf(ParagraphInterface::class, $loaded);
    return $loaded;
  }

  /**
   * Creates an unlimited paragraph reference field on the given bundles.
   *
   * @param string $entity_type
   *   The host entity type.
   * @param string[] $bundles
   *   The host bundles.
   * @param string $field_name
   *   The field name.
   */
  private function createReferenceField(string $entity_type, array $bundles, string $field_name): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1,
    ])->save();
    foreach ($bundles as $bundle) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'bundle' => $bundle,
        'label' => $field_name,
        'translatable' => TRUE,
      ])->save();
    }
  }

}
