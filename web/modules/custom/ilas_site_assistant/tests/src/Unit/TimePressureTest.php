<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\TimePressure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tells a visitor's own date from a question about dates.
 */
#[CoversClass(TimePressure::class)]
#[Group('ilas_site_assistant')]
class TimePressureTest extends TestCase {

  /**
   * The kind of time pressure each message describes.
   */
  #[DataProvider('messages')]
  public function testReadsTheKind(string $message, ?string $expected): void {
    $now = new \DateTimeImmutable('2027-01-02 09:00', new \DateTimeZone('America/Boise'));
    $this->assertSame($expected, TimePressure::read($message, $now), $message);
  }

  /**
   * Messages and the kind of time pressure in each.
   */
  public static function messages(): iterable {
    $by_kind = [
      TimePressure::ORDERED_OUT => [
        'The judge already ordered me evicted yesterday. How long until the sheriff comes and can I stop it?',
        'the court gave me until friday to move out',
        'I lost my eviction case and have to leave',
      ],
      TimePressure::MISSED_COURT => [
        'I missed my court date for custody yesterday.',
        'I missed my hearing because the bus was late',
        'they got a default judgment against me',
      ],
      TimePressure::COURT_SOON => [
        'I have court tomorrow morning for my eviction and no lawyer. Help.',
        'my eviction hearing is friday',
        'I have to be in court on Monday at 9',
        'tomorrow is my court date and I have no ride',
        'theres a court paper for the 14th',
        'My court date is January 14',
        'my hearing is on 1/20',
        'How do I prepare for a hearing next week',
        'tengo corte mañana',
      ],
      TimePressure::MISSED_DEADLINE => [
        'I missed the deadline to appeal my food stamps',
        'my deadline passed',
      ],
      TimePressure::SERVED => [
        "I was served 19 days ago with a lawsuit and haven't done anything.",
        'I got served yesterday',
        'a man handed me court papers this morning',
      ],
      TimePressure::DEADLINE => [
        'My unemployment appeal deadline is today. What do I do?',
        "The notice says I have 20 days to request a hearing about my benefits and it's day 18.",
        'I have 2 days left to appeal',
        'today is the last day to appeal',
      ],
    ];
    $ordinary = [
      // Questions about dates, courts and papers in general.
      'What happens if I miss my court date?',
      'What is the deadline to answer an eviction summons?',
      'what is a default judgment',
      'Is the court open Monday?',
      'What are the court hours on Friday',
      'Do I have to go to court for a divorce?',
      'I was served with divorce papers. How long do I have to respond?',
      // Not a day in court, or not the visitor's.
      'I got a court order today',
      'I had court on Monday and the judge gave him custody',
      'I missed work for a court hearing',
      'my ex has court tomorrow',
      'My ex was served last week',
      'I served my landlord a notice',
      'I was served in the military',
      'The judge told my tenant to move out',
      'court was cancelled today',
      // Far off.
      'My court date is 6/14',
      'I have a custody hearing in June',
      // Rent falls due too.
      "My rent is due Friday and I can't pay",
      // The word "court" next to something else that is tomorrow.
      'I have a doctor appointment tomorrow and court stuff to figure out',
    ];

    foreach ($by_kind as $kind => $messages) {
      foreach ($messages as $message) {
        yield $message => [$message, $kind];
      }
    }
    foreach ($ordinary as $message) {
      yield $message => [$message, NULL];
    }
  }

  /**
   * A written date counts for the coming month, across the new year too.
   */
  public function testWrittenDateIsMeasuredFromToday(): void {
    $zone = new \DateTimeZone('America/Boise');
    $message = 'My court date is January 14';
    $this->assertSame(TimePressure::COURT_SOON, TimePressure::read($message, new \DateTimeImmutable('2026-12-20', $zone)));
    $this->assertNull(TimePressure::read($message, new \DateTimeImmutable('2026-11-01', $zone)));
    $this->assertNull(TimePressure::read($message, new \DateTimeImmutable('2027-01-15', $zone)));
    $this->assertSame(TimePressure::COURT_SOON, TimePressure::read($message, new \DateTimeImmutable('2027-01-14 23:00', $zone)));
  }

  /**
   * Papers that carry a date, whatever the visitor asks about them.
   */
  public function testCourtPapers(): void {
    foreach ([
      'I was served with divorce papers. How long do I have to respond?',
      'I got a summons from a debt collector saying I owe $3,200. What do I do?',
      'I was given a summons',
    ] as $message) {
      $this->assertTrue(TimePressure::hasCourtPapers($message), $message);
    }
    foreach ([
      'How do I serve court papers?',
      'My ex was served last week',
      'What is a summons?',
      'I need divorce forms',
    ] as $message) {
      $this->assertFalse(TimePressure::hasCourtPapers($message), $message);
    }
  }

  /**
   * A question about not going to court is told from everything near it.
   */
  public function testAsksAboutMissingCourt(): void {
    foreach ([
      'What happens if I miss my court date?',
      "what if I don't show up for my eviction hearing",
      "I can't make it to my hearing",
      'if i cant go to court what do i do',
      "We won't be able to attend the custody hearing",
    ] as $message) {
      $this->assertTrue(TimePressure::asksAboutMissingCourt($message), $message);
    }
    foreach ([
      'What happens if my landlord misses the court date?',
      "I can't get to the court website",
      "I can't make my rent and court fees",
      'Do I have to go to court for a divorce?',
      "If I don't go to work I lose my job",
      "I can't afford court",
    ] as $message) {
      $this->assertFalse(TimePressure::asksAboutMissingCourt($message), $message);
    }
  }

}
