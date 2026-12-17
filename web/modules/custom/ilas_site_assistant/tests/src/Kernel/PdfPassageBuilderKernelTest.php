<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\ilas_site_assistant\Service\PdfPassageBuilder;
use Drupal\ilas_site_assistant\Service\PdfSignOff;
use Drupal\ilas_site_assistant\Service\PdfTextExtractor;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use PHPUnit\Framework\Attributes\Group;

/**
 * PDF passages on real documents, pages and sign-offs.
 *
 * Reading the PDF is replaced by a stand-in that returns fixed pages and
 * counts how often it was asked; everything else is the module's own code.
 */
#[Group('ilas_site_assistant')]
final class PdfPassageBuilderKernelTest extends KernelTestBase {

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
    'options',
    'datetime',
    'language',
    'path',
    'path_alias',
    'node',
    'media',
    'entity_reference_revisions',
    'paragraphs',
    'ilas_site_assistant',
  ];

  /**
   * The stand-in that "reads" PDFs.
   */
  private object $reader;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('node');
    $this->installEntitySchema('media');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('assistant_passage');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'system', 'image', 'file', 'media']);
    $this->createContentModel();
    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', ['enforce' => TRUE, 'host_bundles' => ['resource'], 'host_uuids' => []])
      ->save();

    $this->reader = new class() extends PdfTextExtractor {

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
          throw new \RuntimeException('502 Bad Gateway');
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
    $this->container->set('ilas_site_assistant.pdf_text_extractor', $this->reader);
  }

  /**
   * A signed-off PDF on an approved page gets passages with page numbers.
   */
  public function testSignedOffPdfGetsPassagesPerPage(): void {
    $media = $this->document('custody-basics-guide.pdf');
    $page = $this->pageWith('Custody', [$media]);

    $totals = $this->builder()->syncAll();

    $this->assertSame(1, $totals['extracted']);
    $rows = $this->rowsOf($media);
    $this->assertNotEmpty($rows);
    $by_page = [];
    foreach ($rows as $key => $row) {
      $by_page[(string) $row->get('locator')->value][] = $key;
      $this->assertSame(AssistantPassage::KIND_PDF, $row->get('kind')->value);
      $this->assertSame((int) $page->id(), $row->getHostNid());
      $this->assertSame('media', $row->get('source_type')->value);
      $this->assertSame((int) $media->id(), (int) $row->get('source_id')->value);
      $this->assertSame('Custody basics guide', $row->get('title')->value);
      $this->assertSame('en', $row->language()->getId());
      $this->assertStringEndsWith('/custody-basics-guide.pdf#page=' . ltrim((string) $row->get('locator')->value, 'p'), $row->getPassageUrl());
      $this->assertLessThanOrEqual(PdfPassageBuilder::MAX_WORDS, (int) $row->get('word_count')->value);
      $this->assertSame(strtotime($this->signedOffDay() . ' 00:00:00 UTC'), (int) $row->get('last_reviewed')->value);
    }
    // The cover is too short to be a passage, page three is empty, and the
    // long page four is cut into several.
    $this->assertSame(['p2', 'p4'], array_keys($by_page));
    $this->assertCount(1, $by_page['p2']);
    $this->assertGreaterThan(1, count($by_page['p4']));

    // A second run changes nothing and does not read the file again.
    $again = $this->builder()->syncAll();
    $this->assertSame(0, $again['created'] + $again['updated'] + $again['deleted'] + $again['extracted']);
    $this->assertSame(count($rows), $again['unchanged']);
    $this->assertCount(1, $this->reader->read);
  }

  /**
   * Saving the page leaves the PDF's passages; the PDF run leaves the page's.
   */
  public function testPagePassagesAndPdfPassagesDoNotRemoveEachOther(): void {
    $media = $this->document('custody-basics-guide.pdf');
    $page = $this->pageWith('Custody', [$media]);
    $this->builder()->syncAll();
    $pdf_rows = count($this->rowsOf($media));
    $web_rows = $this->countRows(AssistantPassage::KIND_WEB);
    $this->assertGreaterThan(0, $web_rows);

    $page->setTitle('Custody and visitation')->save();
    $this->assertCount($pdf_rows, $this->rowsOf($media));

    $this->builder()->syncAll();
    $this->assertSame($web_rows, $this->countRows(AssistantPassage::KIND_WEB));
  }

  /**
   * Without a current sign-off, or without an approved page, there are none.
   */
  public function testNoPassagesWithoutSignOffOrApprovedPage(): void {
    $link_only = $this->document('link-only.pdf', [PdfSignOff::FIELD_USE => PdfSignOff::USE_LINK]);
    $no_decision = $this->document('no-decision.pdf', [
      PdfSignOff::FIELD_USE => NULL,
      PdfSignOff::FIELD_SIGNED_OFF => NULL,
    ]);
    $lapsed = $this->document('lapsed.pdf', [PdfSignOff::FIELD_SIGNED_OFF => '2024-01-15']);
    $swahili = $this->document('swahili.pdf', [PdfSignOff::FIELD_LANGUAGE => NULL]);
    $unattached = $this->document('unattached.pdf');
    $on_draft = $this->document('on-draft-page.pdf');
    $on_job_page = $this->document('on-job-page.pdf');
    $in_hidden_item = $this->document('in-hidden-item.pdf');
    $good = $this->document('good.pdf');

    $this->pageWith('Mixed', [$link_only, $no_decision, $lapsed, $swahili, $good]);
    $this->pageWith('Draft', [$on_draft], FALSE);
    $this->pageWith('Jobs', [$on_job_page], TRUE, 'employment');
    $this->pageWith('Hidden item', [$in_hidden_item], TRUE, 'resource', FALSE);

    $totals = $this->builder()->syncAll();

    $this->assertSame(['public://2025-12/good.pdf'], $this->reader->read, 'Only the qualifying PDF is read.');
    $this->assertSame(1, $totals['documents_with_passages']);
    foreach ([$link_only, $no_decision, $lapsed, $swahili, $unattached, $on_draft, $on_job_page, $in_hidden_item] as $media) {
      $this->assertSame([], $this->rowsOf($media), $media->label());
    }
    $this->assertNotEmpty($this->rowsOf($good));
  }

  /**
   * When a PDF stops qualifying, its passages go.
   */
  public function testPassagesAreRemovedWhenThePdfStopsQualifying(): void {
    $withdrawn = $this->document('withdrawn.pdf');
    $page_gone = $this->document('page-gone.pdf');
    $deleted = $this->document('deleted.pdf');
    $kept = $this->document('kept.pdf');
    $this->pageWith('Stays', [$withdrawn, $deleted, $kept]);
    $leaving = $this->pageWith('Leaves', [$page_gone]);
    $this->builder()->syncAll();
    foreach ([$withdrawn, $page_gone, $deleted, $kept] as $media) {
      $this->assertNotEmpty($this->rowsOf($media), $media->label());
    }
    $deleted_id = (int) $deleted->id();

    $withdrawn->set(PdfSignOff::FIELD_USE, PdfSignOff::USE_NONE)->save();
    $leaving->setUnpublished()->save();
    $deleted->delete();
    $this->assertTrue((bool) $this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE), 'A change is noted for cron.');

    $this->builder()->syncIfDirty();

    $this->assertSame([], $this->rowsOf($withdrawn));
    $this->assertSame([], $this->rowsOf($page_gone));
    $this->assertSame([], $this->rowsOfId($deleted_id));
    $this->assertNotEmpty($this->rowsOf($kept));
    $this->assertNull($this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE), 'Nothing is left to do.');
  }

  /**
   * Replacing the file ends the sign-off, unless it is signed off anew.
   */
  public function testReplacingTheFileEndsTheSignOff(): void {
    $media = $this->document('tenant-guide.pdf');
    $this->pageWith('Renting', [$media]);
    $this->builder()->syncAll();
    $this->assertNotEmpty($this->rowsOf($media));

    // A new file, nothing else changed: back to link only.
    $media->set(PdfSignOff::FIELD_FILE, $this->file('tenant-guide-2027.pdf'))->save();
    $media = $this->reload($media);
    $this->assertSame(PdfSignOff::USE_LINK, $media->get(PdfSignOff::FIELD_USE)->value);
    $this->builder()->syncIfDirty();
    $this->assertSame([], $this->rowsOf($media));

    // A new file together with a new sign-off: read again, from the new file.
    $media->set(PdfSignOff::FIELD_USE, PdfSignOff::USE_QUOTE)->save();
    $this->builder()->syncAll();
    $media->set(PdfSignOff::FIELD_FILE, $this->file('tenant-guide-2028.pdf'))
      ->set(PdfSignOff::FIELD_SIGNED_OFF, gmdate('Y-m-d'))
      ->save();
    $media = $this->reload($media);
    $this->assertSame(PdfSignOff::USE_QUOTE, $media->get(PdfSignOff::FIELD_USE)->value);
    $this->builder()->syncIfDirty();
    $rows = $this->rowsOf($media);
    $this->assertNotEmpty($rows);
    $this->assertStringContainsString('tenant-guide-2028', reset($rows)->getText());
    $this->assertStringContainsString('/tenant-guide-2028.pdf#page=', reset($rows)->getPassageUrl());
  }

  /**
   * One unreadable PDF does not stop the others, and is tried again later.
   */
  public function testUnreadablePdfIsRetriedAndOthersAreBuilt(): void {
    $broken = $this->document('broken.pdf');
    $fine = $this->document('fine.pdf');
    $this->pageWith('Two guides', [$broken, $fine]);
    $this->reader->broken = ['public://2025-12/broken.pdf'];

    $totals = $this->builder()->syncIfDirty();

    $this->assertSame([(int) $broken->id() => \RuntimeException::class], $totals['failed']);
    $this->assertNotEmpty($this->rowsOf($fine));
    $this->assertSame([], $this->rowsOf($broken));
    $this->assertTrue((bool) $this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE), 'The failed PDF keeps the flag up.');

    $this->reader->broken = [];
    $this->builder()->syncIfDirty();
    $this->assertNotEmpty($this->rowsOf($broken));
    $this->assertNull($this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE));
  }

  /**
   * Cron reads a few PDFs per run and comes back for the rest.
   */
  public function testCronReadsOnlySomePdfsPerRun(): void {
    $documents = [];
    for ($number = 1; $number <= PdfPassageBuilder::CRON_EXTRACTIONS + 2; $number++) {
      $documents[] = $this->document('guide-' . $number . '.pdf');
    }
    $this->pageWith('Many guides', $documents);

    $first = $this->builder()->syncIfDirty();
    $this->assertSame(PdfPassageBuilder::CRON_EXTRACTIONS, $first['extracted']);
    $this->assertSame(2, $first['waiting']);
    $this->assertTrue((bool) $this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE));

    $second = $this->builder()->syncIfDirty();
    $this->assertSame(2, $second['extracted']);
    $this->assertSame(0, $second['waiting']);
    $this->assertNull($this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE));
    $this->assertCount(count($documents), $this->reader->read, 'Every PDF was read once.');
  }

  /**
   * A dry run reads nothing and writes nothing.
   */
  public function testDryRunReadsAndWritesNothing(): void {
    $media = $this->document('custody-basics-guide.pdf');
    $this->pageWith('Custody', [$media]);

    $totals = $this->builder()->syncAll(NULL, TRUE);

    $this->assertSame(1, $totals['waiting']);
    $this->assertSame([], $this->reader->read);
    $this->assertSame([], $this->rowsOf($media));
  }

  /**
   * The import writes the listed decisions and never undoes a later change.
   */
  public function testSignOffImportAndStatus(): void {
    $guide = $this->document('guide.pdf', [
      PdfSignOff::FIELD_USE => NULL,
      PdfSignOff::FIELD_SIGNED_OFF => NULL,
      PdfSignOff::FIELD_LANGUAGE => NULL,
      PdfSignOff::FIELD_YEAR => NULL,
    ]);
    $form = $this->document('form.pdf', [
      PdfSignOff::FIELD_USE => NULL,
      PdfSignOff::FIELD_SIGNED_OFF => NULL,
      PdfSignOff::FIELD_LANGUAGE => NULL,
      PdfSignOff::FIELD_YEAR => NULL,
    ]);
    $list = [
      'signed_off' => gmdate('Y-m-d'),
      'documents' => [
        ['uri' => 'public://2025-12/guide.pdf', 'use' => 'quote', 'language' => 'es', 'year' => 2022],
        ['uri' => 'public://2025-12/form.pdf', 'use' => 'link', 'language' => 'en', 'year' => NULL],
        ['uri' => 'public://2025-12/not-on-this-site.pdf', 'use' => 'quote', 'language' => 'en', 'year' => 2020],
        ['uri' => 'public://2025-12/odd.pdf', 'use' => 'maybe', 'language' => 'en', 'year' => 2020],
      ],
    ];
    $register = $this->container->get('ilas_site_assistant.pdf_sign_off_register');

    $dry = $register->import($list, TRUE);
    $this->assertSame(2, $dry['set']);
    $this->assertSame('', PdfSignOff::facts($this->reload($guide))['use'], 'A dry run writes nothing.');

    $report = $register->import($list);
    $this->assertSame([
      'listed' => 4,
      'set' => 2,
      'already_set' => 0,
      'unchanged' => 0,
      'not_found' => ['public://2025-12/not-on-this-site.pdf'],
      'invalid' => ['public://2025-12/odd.pdf'],
    ], $report);
    $facts = PdfSignOff::facts($this->reload($guide));
    $this->assertSame(['quote', gmdate('Y-m-d'), 'es', 2022], [
      $facts['use'],
      $facts['signed_off'],
      $facts['language'],
      $facts['year'],
    ]);
    $this->assertSame(PdfSignOff::USE_LINK, PdfSignOff::facts($this->reload($form))['use']);

    // Staff withdraw the guide on its edit form; the import does not undo it.
    $this->reload($guide)->set(PdfSignOff::FIELD_USE, PdfSignOff::USE_NONE)->save();
    $again = $register->import($list);
    $this->assertSame([0, 1, 1], [$again['set'], $again['already_set'], $again['unchanged']]);
    $this->assertSame(PdfSignOff::USE_NONE, PdfSignOff::facts($this->reload($guide))['use']);

    $this->document('lapsed.pdf', [PdfSignOff::FIELD_SIGNED_OFF => '2024-01-15']);
    $this->document('current.pdf');
    $status = $register->status();
    $this->assertSame([2, 1, 1, 1], [
      $status['may_be_quoted'],
      $status['current'],
      $status['link_only'],
      $status['not_used'],
    ]);
    $this->assertSame(PdfSignOff::LAPSED, $status['not_current'][0]['reason']);
    $this->assertSame('2025-01-15', $status['not_current'][0]['lapses_on']);
  }

  /**
   * The day the test documents were signed off: a week ago.
   */
  private function signedOffDay(): string {
    return gmdate('Y-m-d', time() - 7 * 86400);
  }

  /**
   * Returns the builder.
   */
  private function builder(): PdfPassageBuilder {
    return $this->container->get('ilas_site_assistant.pdf_passage_builder');
  }

  /**
   * Returns the passages of a document, keyed by passage key.
   *
   * @return array<string, \Drupal\ilas_site_assistant\Entity\AssistantPassage>
   *   The rows.
   */
  private function rowsOf(MediaInterface $media): array {
    return $this->rowsOfId((int) $media->id());
  }

  /**
   * Returns the passages of a document id.
   */
  private function rowsOfId(int $mid): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('assistant_passage');
    $storage->resetCache();
    $rows = [];
    foreach ($storage->loadByProperties(['kind' => AssistantPassage::KIND_PDF, 'source_id' => $mid]) as $row) {
      $rows[$row->getPassageKey()] = $row;
    }
    ksort($rows);

    return $rows;
  }

  /**
   * Counts the passages of one kind.
   */
  private function countRows(string $kind): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('assistant_passage')->getQuery()
      ->accessCheck(FALSE)
      ->condition('kind', $kind)
      ->count()
      ->execute();
  }

  /**
   * Loads a document afresh.
   */
  private function reload(MediaInterface $media): MediaInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache([$media->id()]);

    return $storage->load($media->id());
  }

  /**
   * Creates a PDF file entity (no file on disk is needed).
   */
  private function file(string $name, string $mime = 'application/pdf'): File {
    $file = File::create(['uri' => 'public://2025-12/' . $name, 'filename' => $name, 'filemime' => $mime, 'status' => 1]);
    $file->save();

    return $file;
  }

  /**
   * Creates a document, signed off a week ago unless told otherwise.
   *
   * @param string $name
   *   The file name; the document is named after it, as on the site.
   * @param array<string, mixed> $fields
   *   Field values that differ from a signed-off English guide.
   */
  private function document(string $name, array $fields = []): MediaInterface {
    $media = Media::create($fields + [
      'bundle' => 'document',
      'name' => $name,
      'status' => 1,
      PdfSignOff::FIELD_FILE => $this->file($name),
      PdfSignOff::FIELD_USE => PdfSignOff::USE_QUOTE,
      PdfSignOff::FIELD_SIGNED_OFF => $this->signedOffDay(),
      PdfSignOff::FIELD_LANGUAGE => 'en',
      PdfSignOff::FIELD_YEAR => 2021,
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
  private function pageWith(string $title, array $documents, bool $published = TRUE, string $type = 'resource', bool $items_published = TRUE): NodeInterface {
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
  private function createContentModel(): void {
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
      ['media', PdfSignOff::FIELD_YEAR, 'integer', [], 1, ['document']],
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
