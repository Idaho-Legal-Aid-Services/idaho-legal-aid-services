<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\PdfSignOff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The sign-off rule: which PDFs the assistant may read today.
 */
#[Group('ilas_site_assistant')]
final class PdfSignOffTest extends TestCase {

  /**
   * A document signed off on 10 December 2026, as the first 31 were.
   */
  private const SIGNED_OFF = [
    'mid' => 313,
    'title' => 'custody-basics-guide.pdf',
    'published' => TRUE,
    'use' => PdfSignOff::USE_QUOTE,
    'signed_off' => '2026-12-10',
    'language' => 'en',
    'year' => 2021,
    'uri' => 'public://2025-12/custody-basics-guide.pdf',
    'mime' => 'application/pdf',
    'file_uuid' => 'a-file',
  ];

  /**
   * A sign-off counts from its day for twelve months, and not a day longer.
   */
  #[DataProvider('days')]
  public function testSignOffLastsTwelveMonths(string $today, string $expected): void {
    $this->assertSame($expected, PdfSignOff::verdict(self::SIGNED_OFF, strtotime($today . ' 12:00:00 UTC')));
  }

  /**
   * Days around the sign-off of 10 December 2026.
   */
  public static function days(): array {
    return [
      'the day before the sign-off' => ['2026-12-09', PdfSignOff::LAPSED],
      'the day of the sign-off' => ['2026-12-10', PdfSignOff::CURRENT],
      'eleven months on' => ['2027-11-10', PdfSignOff::CURRENT],
      'the last day' => ['2027-12-09', PdfSignOff::CURRENT],
      'twelve months on' => ['2027-12-10', PdfSignOff::LAPSED],
      'two years on' => ['2028-12-10', PdfSignOff::LAPSED],
    ];
  }

  /**
   * Everything else is link only, with the reason.
   */
  #[DataProvider('notCurrent')]
  public function testAnythingElseIsLinkOnly(array $change, string $expected): void {
    $facts = $change + self::SIGNED_OFF;
    $now = strtotime('2026-12-17 12:00:00 UTC');

    $this->assertSame($expected, PdfSignOff::verdict($facts, $now));
    $this->assertFalse(PdfSignOff::isCurrent($facts, $now));
  }

  /**
   * One fact changed at a time.
   */
  public static function notCurrent(): array {
    return [
      'no decision' => [['use' => ''], PdfSignOff::NOT_ALLOWED],
      'link only' => [['use' => PdfSignOff::USE_LINK], PdfSignOff::NOT_ALLOWED],
      'not to be used' => [['use' => PdfSignOff::USE_NONE], PdfSignOff::NOT_ALLOWED],
      'unpublished' => [['published' => FALSE], PdfSignOff::UNPUBLISHED],
      'a Word file' => [['mime' => 'application/msword'], PdfSignOff::NOT_A_PDF],
      'no file' => [['uri' => '', 'mime' => ''], PdfSignOff::NOT_A_PDF],
      'no language' => [['language' => ''], PdfSignOff::NO_LANGUAGE],
      'a language the assistant does not answer in' => [['language' => 'sw'], PdfSignOff::NO_LANGUAGE],
      'no date' => [['signed_off' => ''], PdfSignOff::NO_DATE],
      'not a date' => [['signed_off' => '2026-13-45'], PdfSignOff::NO_DATE],
    ];
  }

  /**
   * The document signed off as it stands is current.
   */
  public function testSignedOffDocumentIsCurrent(): void {
    $this->assertTrue(PdfSignOff::isCurrent(self::SIGNED_OFF, strtotime('2026-12-17 12:00:00 UTC')));
    $this->assertSame('2027-12-10', PdfSignOff::lapsesOn('2026-12-10'));
    $this->assertNull(PdfSignOff::lapsesOn(''));
  }

  /**
   * A file name becomes a title a visitor can read; a typed name is kept.
   */
  public function testReadableTitle(): void {
    $this->assertSame('Custody basics guide', PdfSignOff::readableTitle('custody-basics-guide.pdf'));
    $this->assertSame('Senior legal guidebook 2019', PdfSignOff::readableTitle('senior_legal-guidebook  2019.PDF'));
    $this->assertSame('Idaho Senior Legal Guidebook', PdfSignOff::readableTitle('Idaho Senior Legal Guidebook'));
    $this->assertSame('.pdf', PdfSignOff::readableTitle('.pdf'));
  }

}
