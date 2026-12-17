<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\AdviceLineSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The advice line is open Monday to Wednesday, 10:00 to 1:30 Mountain time.
 */
#[Group('ilas_site_assistant')]
final class AdviceLineScheduleTest extends TestCase {

  /**
   * Open, not yet open, and closed are told apart at the edges of the hours.
   */
  #[DataProvider('moments')]
  public function testStateAndNextOpening(string $now, string $state, string $opens): void {
    $status = (new AdviceLineSchedule())->statusAt(new \DateTimeImmutable($now, new \DateTimeZone('America/Boise')));

    $this->assertSame($state, $status['state']);
    $this->assertSame($opens, $status['opens']->format('l Y-m-d H:i'));
    $this->assertSame('13:30', $status['closes']->format('H:i'));
    $this->assertSame($status['opens']->format('Y-m-d'), $status['closes']->format('Y-m-d'));
  }

  /**
   * Moments in Mountain time; 14 December 2026 is a Monday.
   */
  public static function moments(): array {
    return [
      'Monday before opening' => ['2026-12-14 08:15', 'opens_today', 'Monday 2026-12-14 10:00'],
      'Monday one minute before opening' => ['2026-12-14 09:59', 'opens_today', 'Monday 2026-12-14 10:00'],
      'Monday at opening' => ['2026-12-14 10:00', 'open', 'Monday 2026-12-14 10:00'],
      'Tuesday midday' => ['2026-12-15 12:00', 'open', 'Tuesday 2026-12-15 10:00'],
      'Wednesday last minute' => ['2026-12-16 13:29', 'open', 'Wednesday 2026-12-16 10:00'],
      'Monday at closing' => ['2026-12-14 13:30', 'closed', 'Tuesday 2026-12-15 10:00'],
      'Tuesday evening' => ['2026-12-15 19:00', 'closed', 'Wednesday 2026-12-16 10:00'],
      'Wednesday afternoon' => ['2026-12-16 16:33', 'closed', 'Monday 2026-12-21 10:00'],
      'Thursday' => ['2026-12-17 11:00', 'closed', 'Monday 2026-12-21 10:00'],
      'Friday' => ['2026-12-18 11:00', 'closed', 'Monday 2026-12-21 10:00'],
      'Saturday' => ['2026-12-19 11:00', 'closed', 'Monday 2026-12-21 10:00'],
      'Sunday night' => ['2026-12-20 23:59', 'closed', 'Monday 2026-12-21 10:00'],
    ];
  }

  /**
   * The server's clock is not in Mountain time; the visitor's answer is.
   */
  public function testTheMomentIsReadInMountainTime(): void {
    $schedule = new AdviceLineSchedule();

    // 17:30 UTC on Monday 14 December is 10:30 in Boise: open.
    $this->assertSame('open', $schedule->statusAt(new \DateTimeImmutable('2026-12-14 17:30', new \DateTimeZone('UTC')))['state']);
    // 16:30 UTC is 9:30 in Boise: not yet.
    $this->assertSame('opens_today', $schedule->statusAt(new \DateTimeImmutable('2026-12-14 16:30', new \DateTimeZone('UTC')))['state']);
    // In summer Boise is six hours behind UTC: 16:30 UTC is 10:30. Open.
    $this->assertSame('open', $schedule->statusAt(new \DateTimeImmutable('2026-07-13 16:30', new \DateTimeZone('UTC')))['state']);
    // 02:00 UTC on Tuesday is still Monday evening in Boise: next is Tuesday.
    $late = $schedule->statusAt(new \DateTimeImmutable('2026-12-15 02:00', new \DateTimeZone('UTC')));
    $this->assertSame('closed', $late['state']);
    $this->assertSame('Tuesday 2026-12-15', $late['opens']->format('l Y-m-d'));
  }

  /**
   * Clock times read as the site writes them, in both of Idaho's time zones.
   */
  public function testClockTimes(): void {
    $status = (new AdviceLineSchedule())->statusAt(new \DateTimeImmutable('2026-12-14 11:00', new \DateTimeZone('America/Boise')));

    $this->assertSame('10:00 a.m.', AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::TIMEZONE));
    $this->assertSame('1:30 p.m.', AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::TIMEZONE));
    $this->assertSame('9:00 a.m.', AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::PACIFIC_TIMEZONE));
    $this->assertSame('12:30 p.m.', AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::PACIFIC_TIMEZONE));
    $this->assertSame([1, 3], AdviceLineSchedule::dayRange());
  }

  /**
   * Older replies that spell the hours out agree with the schedule.
   *
   * Three replies and one constant still carry the hours as text. If the
   * schedule changes, this names the lines to change with it.
   */
  public function testHoursWrittenOutElsewhereAgree(): void {
    $zone = new \DateTimeZone(AdviceLineSchedule::TIMEZONE);
    $opens = AdviceLineSchedule::clock(new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::OPENS, $zone), AdviceLineSchedule::TIMEZONE);
    $closes = AdviceLineSchedule::clock(new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::CLOSES, $zone), AdviceLineSchedule::TIMEZONE);

    $module = dirname(__DIR__, 3);
    $found = 0;
    foreach (['/src/Controller/AssistantApiController.php', '/src/Service/ResponseGrounder.php'] as $file) {
      foreach (file($module . $file) as $number => $line) {
        if (preg_match('/Monday\s*[\x{2013}-]\s*Wednesday/u', $line) !== 1) {
          continue;
        }
        $found++;
        $where = $file . ':' . ($number + 1);
        $this->assertStringContainsString($opens, $line, "Opening time at $where");
        $this->assertStringContainsString($closes, $line, "Closing time at $where");
      }
    }
    $this->assertGreaterThanOrEqual(1, $found, 'The written-out hours were not found where this test looks for them.');
  }

}
