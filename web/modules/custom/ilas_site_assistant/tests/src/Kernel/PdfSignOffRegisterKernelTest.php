<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\ilas_site_assistant\Service\PdfPassageBuilder;
use Drupal\ilas_site_assistant\Service\PdfSignOff;
use Drupal\ilas_site_assistant\Service\PdfSignOffRegister;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\Tests\ilas_site_assistant\Traits\PdfPassageTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Importing the staff decisions on PDFs.
 */
#[Group('ilas_site_assistant')]
final class PdfSignOffRegisterKernelTest extends KernelTestBase {

  use PdfPassageTestTrait;

  /**
   * When the document was last really updated: 18 December 2025.
   */
  private const UPDATED = 1766084400;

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
  }

  /**
   * The import records the decision and leaves the public date alone.
   *
   * The guide pages print the changed date as "Last updated". The import of
   * 23 December 2026 moved it to that day on 31 documents.
   */
  public function testImportKeepsTheLastUpdatedDate(): void {
    $media = $this->undecidedDocument('custody-basics-guide.pdf');

    $report = $this->import($media, PdfSignOff::USE_QUOTE);

    $this->assertSame(1, $report['set']);
    $media = $this->reload($media);
    $facts = PdfSignOff::facts($media);
    $this->assertSame([PdfSignOff::USE_QUOTE, '2026-12-10', 'en'], [$facts['use'], $facts['signed_off'], $facts['language']]);
    $this->assertSame(self::UPDATED, (int) $media->getChangedTime());
    $this->assertTrue((bool) $this->container->get('state')->get(PdfPassageBuilder::DIRTY_STATE), 'Cron still learns that a sign-off changed.');

    // Overwriting a decision keeps the date too.
    $report = $this->import($media, PdfSignOff::USE_LINK, TRUE);
    $this->assertSame(1, $report['set']);
    $media = $this->reload($media);
    $this->assertSame(PdfSignOff::USE_LINK, PdfSignOff::facts($media)['use']);
    $this->assertSame(self::UPDATED, (int) $media->getChangedTime());
  }

  /**
   * An edit by staff still counts as an update.
   */
  public function testAnEditStillMovesTheDate(): void {
    $media = $this->undecidedDocument('custody-basics-guide.pdf');
    $this->import($media, PdfSignOff::USE_QUOTE);

    $media = $this->reload($media);
    $media->setName('Custody Basics')->save();

    $this->assertGreaterThan(self::UPDATED, (int) $this->reload($media)->getChangedTime());
  }

  /**
   * A decision staff already recorded is not overwritten, and a trial run
   * writes nothing.
   */
  public function testExistingDecisionsAndTrialRunsAreLeftAlone(): void {
    $decided = $this->document('decided.pdf', [PdfSignOff::FIELD_USE => PdfSignOff::USE_NONE]);
    $this->assertSame(1, $this->import($decided, PdfSignOff::USE_QUOTE)['already_set']);
    $this->assertSame(PdfSignOff::USE_NONE, PdfSignOff::facts($this->reload($decided))['use']);

    $undecided = $this->undecidedDocument('undecided.pdf');
    $this->assertSame(1, $this->signOffs()->import($this->listFor($undecided, PdfSignOff::USE_QUOTE), TRUE)['set']);
    $this->assertSame('', PdfSignOff::facts($this->reload($undecided))['use']);
  }

  /**
   * A document without a decision, last updated on self::UPDATED.
   */
  private function undecidedDocument(string $file): MediaInterface {
    $media = $this->document($file, [
      PdfSignOff::FIELD_USE => NULL,
      PdfSignOff::FIELD_SIGNED_OFF => NULL,
      PdfSignOff::FIELD_LANGUAGE => NULL,
      'changed' => self::UPDATED,
    ]);
    $media = $this->reload($media);
    $this->assertSame(self::UPDATED, (int) $media->getChangedTime());
    $this->container->get('state')->delete(PdfPassageBuilder::DIRTY_STATE);

    return $media;
  }

  /**
   * Imports one decision.
   */
  private function import(MediaInterface $media, string $use, bool $force = FALSE): array {
    return $this->signOffs()->import($this->listFor($media, $use), FALSE, $force);
  }

  /**
   * A list with one decision, in the format of the shipped file.
   */
  private function listFor(MediaInterface $media, string $use): array {
    return [
      'signed_off' => '2026-12-10',
      'documents' => [
        ['uri' => PdfSignOff::facts($media)['uri'], 'use' => $use, 'language' => 'en'],
      ],
    ];
  }

  /**
   * The document as it is stored.
   */
  private function reload(MediaInterface $media): MediaInterface {
    $this->container->get('entity_type.manager')->getStorage('media')->resetCache([$media->id()]);
    $stored = Media::load($media->id());
    $this->assertInstanceOf(MediaInterface::class, $stored);

    return $stored;
  }

  /**
   * The import service.
   */
  private function signOffs(): PdfSignOffRegister {
    return $this->container->get('ilas_site_assistant.pdf_sign_off_register');
  }

}
