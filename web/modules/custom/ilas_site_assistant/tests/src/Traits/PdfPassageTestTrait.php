<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Traits;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\ilas_site_assistant\Service\PdfSignOff;
use Drupal\ilas_site_assistant\Service\PdfTextExtractor;
use Drupal\ilas_site_assistant\Service\PdfTextUnavailableException;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;

/**
 * Documents, sign-offs and pages for the PDF passage tests.
 *
 * The content model is the site's: a "document" media type whose file sits
 * in field_media_document, attached to accordion items on resource pages.
 */
trait PdfPassageTestTrait {

  /**
   * Builds a stand-in that "reads" PDFs: fixed pages, and a record of calls.
   */
  protected function fakePdfReader(): PdfTextExtractor {
    return new class() extends PdfTextExtractor {

      /**
       * Files read, in order.
       *
       * @var string[]
       */
      public array $read = [];

      /**
       * Files that cannot be read.
       *
       * @var string[]
       */
      public array $broken = [];

      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      public function pages(string $uri): array {
        $this->read[] = $uri;
        if (in_array($uri, $this->broken, TRUE)) {
          throw new PdfTextUnavailableException('The text of ' . $uri . ' could not be extracted in 3 attempts (HttpException).');
        }
        $name = basename($uri, '.pdf');
        return [
          1 => '<p>' . $name . ' cover</p>',
          2 => '<p>Page two of ' . $name . ' explains how a parenting plan is written and what a judge looks at.</p>',
          3 => '',
          4 => '<p>Page four of ' . $name . ' lists the forms a parent files and where to take them in the county.</p><p>' . str_repeat('More detail on filing and serving the other parent. ', 60) . '</p>',
        ];
      }

    };
  }

  /**
   * The day the test documents were signed off: a week ago.
   */
  protected function signedOffDay(): string {
    return gmdate('Y-m-d', time() - 7 * 86400);
  }

  /**
   * Loads a document afresh.
   */
  protected function reload(MediaInterface $media): MediaInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache([$media->id()]);

    return $storage->load($media->id());
  }

  /**
   * Creates a PDF file entity (no file on disk is needed).
   */
  protected function file(string $name, string $mime = 'application/pdf'): File {
    $file = File::create(['uri' => 'public://2025-12/' . $name, 'filename' => $name, 'filemime' => $mime, 'status' => 1]);
    $file->save();

    return $file;
  }

  /**
   * Makes the title staff would type for a file.
   *
   * "custody-basics-guide.pdf" becomes "Custody Basics Guide"; a one-word
   * file name gets "Guide" added, because a title that is just the file name
   * does not count as typed.
   */
  protected function typedTitle(string $file_name): string {
    $title = ucwords(str_replace('-', ' ', basename($file_name, '.pdf')));

    return str_contains($title, ' ') ? $title : $title . ' Guide';
  }

  /**
   * Creates a document, signed off a week ago unless told otherwise.
   *
   * @param string $name
   *   The file name. The document gets a typed title made from it
   *   ("custody-basics-guide.pdf" becomes "Custody Basics Guide").
   * @param array<string, mixed> $fields
   *   Field values that differ from a signed-off English guide.
   */
  protected function document(string $name, array $fields = []): MediaInterface {
    $media = Media::create($fields + [
      'bundle' => 'document',
      'name' => $this->typedTitle($name),
      'status' => 1,
      PdfSignOff::FIELD_FILE => $this->file($name),
      PdfSignOff::FIELD_USE => PdfSignOff::USE_QUOTE,
      PdfSignOff::FIELD_SIGNED_OFF => $this->signedOffDay(),
      PdfSignOff::FIELD_LANGUAGE => 'en',
    ]);
    $media->save();

    return $media;
  }

  /**
   * Creates a page with one accordion item per document.
   *
   * @param string $title
   *   Page title.
   * @param \Drupal\media\MediaInterface[] $documents
   *   Documents to attach.
   * @param bool $published
   *   Whether the page is published.
   * @param string $type
   *   The page's content type.
   * @param bool $items_published
   *   Whether the items that carry the documents are published.
   */
  protected function pageWith(string $title, array $documents, bool $published = TRUE, string $type = 'resource', bool $items_published = TRUE): NodeInterface {
    $items = [];
    foreach ($documents as $document) {
      $item = Paragraph::create([
        'type' => 'accordion_item',
        'langcode' => 'en',
        'status' => $items_published,
        'field_accordion_title' => 'Guide: ' . $document->label(),
        'field_accordion_body' => [
          'value' => '<p>What the guide named ' . $document->label() . ' covers, in a sentence long enough to be a passage of its own.</p>',
          'format' => 'plain_text',
        ],
        'field_accordion_file' => ['target_id' => $document->id()],
      ]);
      $item->save();
      $items[] = ['target_id' => $item->id(), 'target_revision_id' => $item->getRevisionId()];
    }
    $section = Paragraph::create([
      'type' => 'accordion_section',
      'langcode' => 'en',
      'field_title' => 'Guides',
      'field_accordion_items' => $items,
    ]);
    $section->save();
    $page = Node::create([
      'type' => $type,
      'title' => $title,
      'langcode' => 'en',
      'status' => $published ? Node::PUBLISHED : Node::NOT_PUBLISHED,
      'field_sections' => [['target_id' => $section->id(), 'target_revision_id' => $section->getRevisionId()]],
    ]);
    $page->save();

    return $page;
  }

  /**
   * Creates the content types and fields the tests use.
   */
  protected function createContentModel(): void {
    foreach (['resource', 'employment'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    foreach (['accordion_section', 'accordion_item'] as $type) {
      ParagraphsType::create(['id' => $type, 'label' => $type])->save();
    }
    MediaType::create([
      'id' => 'document',
      'label' => 'Document',
      'source' => 'file',
      'source_configuration' => ['source_field' => PdfSignOff::FIELD_FILE],
    ])->save();

    $paragraphs = ['target_type' => 'paragraph'];
    $uses = ['quote' => 'May be quoted', 'link' => 'Link only', 'none' => 'Do not use'];
    $fields = [
      ['node', 'field_sections', 'entity_reference_revisions', $paragraphs, -1, ['resource', 'employment']],
      ['paragraph', 'field_title', 'string', [], 1, ['accordion_section']],
      ['paragraph', 'field_accordion_items', 'entity_reference_revisions', $paragraphs, -1, ['accordion_section']],
      ['paragraph', 'field_accordion_title', 'string', [], 1, ['accordion_item']],
      ['paragraph', 'field_accordion_body', 'text_long', [], 1, ['accordion_item']],
      ['paragraph', 'field_accordion_file', 'entity_reference', ['target_type' => 'media'], 1, ['accordion_item']],
      ['media', PdfSignOff::FIELD_FILE, 'file', [], 1, ['document']],
      ['media', PdfSignOff::FIELD_USE, 'list_string', ['allowed_values' => $uses], 1, ['document']],
      ['media', PdfSignOff::FIELD_SIGNED_OFF, 'datetime', ['datetime_type' => 'date'], 1, ['document']],
      [
        'media',
        PdfSignOff::FIELD_LANGUAGE,
        'list_string',
        ['allowed_values' => ['en' => 'English', 'es' => 'Spanish']],
        1,
        ['document'],
      ],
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
