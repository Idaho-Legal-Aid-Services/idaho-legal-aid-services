<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\NamedSource;
use Drupal\ilas_site_assistant\Service\NamedSourceLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Reads the exact form, law or phone line a visitor asks for.
 */
#[CoversClass(NamedSource::class)]
#[CoversClass(NamedSourceLookup::class)]
#[Group('ilas_site_assistant')]
class NamedSourceTest extends TestCase {

  /**
   * The kind and name of what each message asks for.
   */
  #[DataProvider('named')]
  public function testReadsTheName(string $message, string $kind, string $name): void {
    $source = NamedSource::read($message);
    $this->assertNotNull($source, $message);
    $this->assertSame([$kind, $name], [$source['kind'], $source['name']]);
  }

  /**
   * Messages that ask for something by its name.
   */
  public static function named(): iterable {
    yield ['Where can I download Idaho Form TR-409 the Tenant Rent Forgiveness Petition?', NamedSource::FORM, 'Form TR-409'];
    yield ['I need form CAO FL 1-2', NamedSource::FORM, 'Form CAO FL 1-2'];
    yield ['Where is form 1099', NamedSource::FORM, 'Form 1099'];
    yield ['Can I file a Motion for Automatic Debt Erasure under Idaho Code 99-1234?', NamedSource::SECTION, 'Idaho Code 99-1234'];
    yield ['What is I.C. 6-303', NamedSource::SECTION, 'Idaho Code 6-303'];
    yield ['How do I use the Idaho Renters Protection Act of 2024 to cancel my eviction?', NamedSource::LAW, 'Idaho Renters Protection Act of 2024'];
    yield ['what is the fair debt collection practices act', NamedSource::LAW, 'fair debt collection practices act'];
    yield ['my landlord violated the idaho human rights act', NamedSource::LAW, 'human rights act'];
    yield ['I heard Idaho has a 60 day grace period law for rent. How do I claim it?', NamedSource::LAW, '60 day grace period law'];
    yield ['What is the phone number for the Idaho Legal Aid emergency judge hotline?', NamedSource::LINE, 'emergency judge hotline'];
  }

  /**
   * Ordinary words that look like a name are left alone.
   */
  #[DataProvider('unnamed')]
  public function testLeavesOrdinaryWordsAlone(string $message): void {
    $this->assertNull(NamedSource::read($message), $message);
  }

  /**
   * Messages that ask for nothing by name.
   */
  public static function unnamed(): iterable {
    foreach ([
      'Can my brother act as my representative at the hearing?',
      "how should my landlord's tenant act when they move",
      'do i need the form for 2 children',
      'i filled out the form in 30 days',
      'I need the forms 2 file for divorce',
      'What does Idaho Code say about landlord entry without notice?',
      'Is there a new law about rent?',
      'Does the Act apply to me',
      'whats the number for your domestic violence hotline',
      'How do I reach the hotline?',
    ] as $message) {
      yield $message => [$message];
    }
  }

  /**
   * The pattern finds the name as pages and file names write it.
   */
  #[DataProvider('spellings')]
  public function testPatternFindsTheNameOnThePage(string $message, string $page, bool $found): void {
    $source = NamedSource::read($message);
    $this->assertNotNull($source, $message);
    $pattern = '/' . NamedSourceLookup::pattern($source['words'], $source['kind']) . '/i';
    $this->assertSame($found, preg_match($pattern, $page) === 1, $pattern . ' in ' . $page);
  }

  /**
   * A question, the text of a page, and whether the page names the thing.
   */
  public static function spellings(): iterable {
    yield ['I need form TR-409', 'tr_409_petition.pdf', TRUE];
    yield ['I need form TR-409', 'Use form TR409 for this.', TRUE];
    yield ['I need form TR-409', 'TR-4091', FALSE];
    yield ['What is Idaho Code 6-303', 'See Idaho Code § 6-303(2).', TRUE];
    yield ['What is Idaho Code 6-303', 'Idaho Code 6-3030 or 16-303', FALSE];
    yield ['How do I use the Idaho Renters Protection Act', "The Renters' Protection Act of 2024", TRUE];
    yield ['How do I use the Idaho Renters Protection Act', 'protection for renters under the act', FALSE];
    yield ['is there a 3 day notice law', 'a three-day notice to pay rent', TRUE];
  }

}
