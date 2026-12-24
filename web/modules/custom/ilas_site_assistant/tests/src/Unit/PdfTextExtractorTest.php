<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\ilas_site_assistant\Service\PassageSplitter;
use Drupal\ilas_site_assistant\Service\PdfTextExtractor;
use Drupal\ilas_site_assistant\Service\PdfTextUnavailableException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Reading a PDF page by page, and repeating a request that failed.
 */
#[Group('ilas_site_assistant')]
final class PdfTextExtractorTest extends TestCase {

  /**
   * What Solr's extract handler returns for a three-page PDF (Tika XHTML).
   */
  private const XHTML = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<html xmlns="http://www.w3.org/1999/xhtml">
<head><meta name="xmpTPg:NPages" content="3"/><title>Custody basics</title></head>
<body><div class="page"><p/>
<p>Custody Basics
</p>
<p>This guide explains legal custody &amp; physical custody in Idaho.
</p>
</div>
<div class="page"><p/>
<p>
</p>
</div>
<div class="page"><p/>
<p>A parenting plan says where the child lives and who decides what.
</p>
<p>3
</p>
</div>
</body></html>
XML;

  /**
   * Pages keep their numbers, an empty page included.
   */
  public function testPagesKeepTheirNumbers(): void {
    $pages = PdfTextExtractor::pagesFromXhtml(self::XHTML);

    $this->assertSame([1, 2, 3], array_keys($pages));
    $this->assertSame('', $pages[2]);
    $this->assertStringContainsString('<p>Custody Basics', $pages[1]);
    $this->assertStringNotContainsString('<div', $pages[1] . $pages[3]);
    $this->assertStringNotContainsString('</body>', $pages[3]);

    // The text reads as text once it is cut into passages.
    $first = implode(' ', PassageSplitter::split($pages[1]));
    $this->assertStringContainsString('legal custody & physical custody in Idaho.', $first);
  }

  /**
   * Text that is not the extract handler's output has no pages.
   */
  public function testNoPagesWithoutPageBlocks(): void {
    $this->assertSame([], PdfTextExtractor::pagesFromXhtml('<html><body><p>No page blocks here.</p></body></html>'));
    $this->assertSame([], PdfTextExtractor::pagesFromXhtml(''));
  }

  /**
   * A request that fails is sent again, three times at most.
   */
  public function testFailedRequestIsRepeated(): void {
    $extractor = $this->extractor([
      new \RuntimeException('502 Bad Gateway'),
      new \RuntimeException('502 Bad Gateway'),
      self::XHTML,
    ]);

    $this->assertCount(3, $extractor->pages('public://guide.pdf'));
    $this->assertSame(3, $extractor->requests);
  }

  /**
   * After three failures the caller is told, with the last failure attached.
   */
  public function testGivesUpAfterThreeFailures(): void {
    $failure = new \RuntimeException('502 Bad Gateway');
    $extractor = $this->extractor([$failure, $failure, $failure, self::XHTML]);

    try {
      $extractor->pages('public://guide.pdf');
      $this->fail('No exception after three failed attempts.');
    }
    catch (PdfTextUnavailableException $exception) {
      $this->assertSame($failure, $exception->getPrevious());
      $this->assertSame('The text of public://guide.pdf could not be extracted in 3 attempts (RuntimeException).', $exception->getMessage());
      $this->assertSame(PdfTextExtractor::ATTEMPTS, $extractor->requests);
    }
  }

  /**
   * A file that is not there is not sent at all.
   */
  public function testMissingFileIsNotSent(): void {
    $extractor = $this->extractor([self::XHTML], FALSE);

    $this->expectException(PdfTextUnavailableException::class);
    $this->expectExceptionMessage('The file public://gone.pdf is not on this server or cannot be read.');
    try {
      $extractor->pages('public://gone.pdf');
    }
    finally {
      $this->assertSame(0, $extractor->requests);
    }
  }

  /**
   * Builds an extractor whose requests give the listed answers in turn.
   *
   * @param array<int, string|\Throwable> $answers
   *   What each request returns or throws.
   * @param bool $file_exists
   *   Whether the file can be read.
   */
  private function extractor(array $answers, bool $file_exists = TRUE): CountingPdfTextExtractor {
    $file_system = $this->createStub(FileSystemInterface::class);
    $file_system->method('realpath')->willReturn($file_exists ? __FILE__ : FALSE);

    return new CountingPdfTextExtractor(
      $this->createStub(EntityTypeManagerInterface::class),
      $file_system,
      $this->createStub(ConfigFactoryInterface::class),
      new NullLogger(),
      $answers,
    );
  }

}

/**
 * Extractor whose requests give listed answers in turn and are counted.
 */
final class CountingPdfTextExtractor extends PdfTextExtractor {

  /**
   * Requests made.
   */
  public int $requests = 0;

  /**
   * Constructs the double.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\File\FileSystemInterface $file_system
   *   The file system.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param array<int, string|\Throwable> $answers
   *   What each request returns or throws.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, ConfigFactoryInterface $config_factory, LoggerInterface $logger, private array $answers) {
    parent::__construct($entity_type_manager, $file_system, $config_factory, $logger);
  }

  /**
   * {@inheritdoc}
   */
  protected function extractXhtml(string $path): string {
    $answer = $this->answers[$this->requests++];
    if ($answer instanceof \Throwable) {
      throw $answer;
    }
    return $answer;
  }

}
