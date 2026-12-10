<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_seo\Traits;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;

/**
 * Builds the page, section, item layout the site uses for accordions.
 *
 * A page lists accordion sections in field_sections; a section lists
 * accordion items in field_accordion_items. Both are paragraph reference
 * fields, as on the real resource, standard and careers pages.
 */
trait SectionedPageTestTrait {

  /**
   * Creates the bundles and fields.
   */
  protected function createSectionedPageModel(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'accordion_section', 'label' => 'Accordion section'])->save();
    ParagraphsType::create(['id' => 'accordion_item', 'label' => 'Accordion item'])->save();

    $this->createParagraphReferenceField('node', 'page', 'field_sections');
    $this->createParagraphReferenceField('paragraph', 'accordion_section', 'field_accordion_items');

    FieldStorageConfig::create([
      'field_name' => 'field_accordion_title',
      'entity_type' => 'paragraph',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_accordion_title',
      'entity_type' => 'paragraph',
      'bundle' => 'accordion_item',
      'label' => 'Title',
    ])->save();
  }

  /**
   * Creates a paragraph reference field on one bundle.
   */
  protected function createParagraphReferenceField(string $entity_type, string $bundle, string $field_name): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $field_name,
      'settings' => ['handler' => 'default:paragraph'],
    ])->save();
  }

  /**
   * Creates an accordion item.
   */
  protected function createItem(string $title): Paragraph {
    $item = Paragraph::create(['type' => 'accordion_item', 'field_accordion_title' => $title]);
    $item->save();

    return $item;
  }

  /**
   * Creates an accordion section that lists the given items.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph[] $items
   *   The items.
   */
  protected function createSection(array $items): Paragraph {
    $section = Paragraph::create(['type' => 'accordion_section', 'field_accordion_items' => $items]);
    $section->save();

    return $section;
  }

  /**
   * Creates a published page that lists the given sections.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph[] $sections
   *   The sections.
   */
  protected function createPage(string $title, array $sections): NodeInterface {
    $page = Node::create([
      'type' => 'page',
      'title' => $title,
      'status' => 1,
      'field_sections' => $sections,
    ]);
    $page->save();

    return $page;
  }

  /**
   * Removes an item from its section and saves the page, as an editor does.
   *
   * The Paragraphs widget drops the reference and saves the page with a new
   * revision. It never deletes or re-saves the removed paragraph, so the
   * paragraph keeps naming the section as its parent.
   */
  protected function removeItem(NodeInterface $page, Paragraph $section, Paragraph $removed): void {
    $remaining = array_values(array_filter(
      $section->get('field_accordion_items')->referencedEntities(),
      static fn (Paragraph $item): bool => $item->id() !== $removed->id(),
    ));
    $section->set('field_accordion_items', $remaining);
    $section->setNeedsSave(TRUE);

    $sections = [];
    foreach ($page->get('field_sections')->referencedEntities() as $current) {
      $sections[] = $current->id() === $section->id() ? $section : $current;
    }
    $page->set('field_sections', $sections);
    $page->setNewRevision(TRUE);
    $page->save();
  }

  /**
   * Removes a section from the page and saves the page.
   */
  protected function removeSection(NodeInterface $page, Paragraph $removed): void {
    $remaining = array_values(array_filter(
      $page->get('field_sections')->referencedEntities(),
      static fn (Paragraph $section): bool => $section->id() !== $removed->id(),
    ));
    $page->set('field_sections', $remaining);
    $page->setNewRevision(TRUE);
    $page->save();
  }

  /**
   * Reloads a paragraph from storage, or returns NULL when it is gone.
   */
  protected function reloadParagraph(Paragraph $paragraph): ?Paragraph {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $reloaded = $storage->load($paragraph->id());

    return $reloaded instanceof Paragraph ? $reloaded : NULL;
  }

}
