<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ilas_site_assistant\AssistantPassageAccessControlHandler;
use Drupal\ilas_site_assistant\AssistantPassageStorageSchema;
use Drupal\ilas_site_assistant\Field\PassageEmbeddingTextItemList;

/**
 * One passage of approved site text the assistant may retrieve and quote.
 *
 * A passage is an accordion item, an FAQ item or a run of a page's other
 * text, cut to a size that can be quoted. Rows are written only by
 * PassageBuilder, from pages SourceEligibility accepts; nobody edits them by
 * hand. Each row is identified by where its text came from (passage_key), so
 * rebuilding a page changes only the rows whose text changed.
 *
 * The "kind" column is "web" for page text. "pdf" is reserved for document
 * text (a later release); "locator" then holds the place inside the document.
 */
#[ContentEntityType(
  id: 'assistant_passage',
  label: new TranslatableMarkup('Assistant passage'),
  label_collection: new TranslatableMarkup('Assistant passages'),
  label_singular: new TranslatableMarkup('assistant passage'),
  label_plural: new TranslatableMarkup('assistant passages'),
  handlers: [
    'storage_schema' => AssistantPassageStorageSchema::class,
    'access' => AssistantPassageAccessControlHandler::class,
  ],
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'heading',
    'langcode' => 'langcode',
  ],
  admin_permission: 'administer ilas site assistant',
  base_table: 'assistant_passage',
)]
final class AssistantPassage extends ContentEntityBase {

  use EntityChangedTrait;

  /**
   * Passage built from page text.
   */
  public const KIND_WEB = 'web';

  /**
   * Passage built from a document (reserved for a later release).
   */
  public const KIND_PDF = 'pdf';

  /**
   * Columns PassageBuilder sets; the content hash covers them.
   */
  public const BUILT_FIELDS = [
    'passage_key', 'kind', 'host_nid', 'host_uuid', 'host_bundle',
    'source_type', 'source_id', 'source_uuid', 'source_field', 'part', 'title',
    'heading',
    'heading_path', 'anchor', 'url', 'text', 'word_count', 'langcode',
    'last_reviewed', 'locator',
  ];

  /**
   * Returns the key that identifies where the passage came from.
   */
  public function getPassageKey(): string {
    return (string) $this->get('passage_key')->value;
  }

  /**
   * Returns the hash of the built columns.
   */
  public function getContentHash(): string {
    return (string) $this->get('content_hash')->value;
  }

  /**
   * Returns the id of the page the passage belongs to.
   */
  public function getHostNid(): int {
    return (int) $this->get('host_nid')->value;
  }

  /**
   * Returns the passage text.
   */
  public function getText(): string {
    return (string) $this->get('text')->value;
  }

  /**
   * Returns the link to the passage: the page path, with the item's anchor.
   */
  public function getPassageUrl(): string {
    return (string) $this->get('url')->value;
  }

  /**
   * Hashes the built columns of a row.
   *
   * @param array<string, mixed> $values
   *   Values keyed by column name; columns outside BUILT_FIELDS are ignored.
   */
  public static function hashValues(array $values): string {
    $hashed = [];
    foreach (self::BUILT_FIELDS as $field) {
      $value = $values[$field] ?? NULL;
      $hashed[$field] = $value === NULL ? NULL : (string) $value;
    }

    return hash('sha256', (string) json_encode($hashed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['passage_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Passage key'))
      ->setDescription(new TranslatableMarkup('Where the text came from: kind, page, source field or paragraph, and part number. Unique.'))
      ->setSetting('max_length', 128)
      ->setSetting('is_ascii', TRUE)
      ->setRequired(TRUE);

    $fields['kind'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Kind'))
      ->setDescription(new TranslatableMarkup('"web" for page text, "pdf" for document text.'))
      ->setSetting('max_length', 16)
      ->setSetting('is_ascii', TRUE)
      ->setRequired(TRUE)
      ->setDefaultValue(self::KIND_WEB);

    $fields['host_nid'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Page'))
      ->setDescription(new TranslatableMarkup('Node id of the page the passage belongs to.'))
      ->setSetting('unsigned', TRUE)
      ->setRequired(TRUE);

    $fields['host_uuid'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Page UUID'))
      ->setSetting('max_length', 36)
      ->setSetting('is_ascii', TRUE);

    $fields['host_bundle'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Page type'))
      ->setSetting('max_length', 32)
      ->setSetting('is_ascii', TRUE);

    $fields['source_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source type'))
      ->setDescription(new TranslatableMarkup('"paragraph" for an accordion or FAQ item, "node" for a field of the page itself.'))
      ->setSetting('max_length', 16)
      ->setSetting('is_ascii', TRUE);

    $fields['source_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Source paragraph'))
      ->setDescription(new TranslatableMarkup('Paragraph id of the item; 0 for a field of the page.'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);

    $fields['source_uuid'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source paragraph UUID'))
      ->setDescription(new TranslatableMarkup('UUID of the item; empty for a field of the page. Stable across environments, unlike the id.'))
      ->setSetting('max_length', 36)
      ->setSetting('is_ascii', TRUE);

    $fields['source_field'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source field'))
      ->setSetting('max_length', 64)
      ->setSetting('is_ascii', TRUE);

    $fields['part'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Part'))
      ->setDescription(new TranslatableMarkup('Position of this passage among the parts of a long item, from 0.'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);

    $fields['title'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Page title'))
      ->setSetting('max_length', 255);

    $fields['heading'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Heading'))
      ->setDescription(new TranslatableMarkup('Title of the item or question the passage answers; empty for other page text.'))
      ->setSetting('max_length', 512);

    $fields['heading_path'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Heading path'))
      ->setDescription(new TranslatableMarkup('Section title and item title, joined by " > ".'));

    $fields['anchor'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Anchor'))
      ->setDescription(new TranslatableMarkup('Id of the item on its page, without "#".'))
      ->setSetting('max_length', 255);

    $fields['url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Link'))
      ->setDescription(new TranslatableMarkup('Path of the page, with the anchor of the item.'))
      ->setSetting('max_length', 2048);

    $fields['text'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Text'))
      ->setDescription(new TranslatableMarkup('The passage, without markup.'));

    $fields['word_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Words'))
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);

    $fields['content_hash'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Content hash'))
      ->setDescription(new TranslatableMarkup('Hash of the built columns; a rebuild rewrites a row only when this changes.'))
      ->setSetting('max_length', 64)
      ->setSetting('is_ascii', TRUE)
      ->setRequired(TRUE);

    $fields['last_reviewed'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Last reviewed'))
      ->setDescription(new TranslatableMarkup('Review date of the page, when it has one.'));

    $fields['locator'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Locator'))
      ->setDescription(new TranslatableMarkup('Place inside a document (reserved for document passages).'))
      ->setSetting('max_length', 255);

    $fields['embedding_text'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Embedding text'))
      ->setDescription(new TranslatableMarkup('Page title, heading path and passage text in reading order: what the vector index embeds. Computed, not stored.'))
      ->setComputed(TRUE)
      ->setClass(PassageEmbeddingTextItemList::class);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'))
      ->setDescription(new TranslatableMarkup('When the row was last written.'));

    return $fields;
  }

}
