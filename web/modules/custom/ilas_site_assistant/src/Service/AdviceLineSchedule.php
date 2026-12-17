<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * When the Legal Advice Line takes calls, and whether it does right now.
 *
 * The hours are the ones published on the Legal Advice Line page and in the
 * schedule table on the Apply for Help page: Monday to Wednesday, 10:00 a.m.
 * to 1:30 p.m. Mountain time. Holidays are not known here; a reply built from
 * this class has to say so.
 */
final class AdviceLineSchedule {

  public const STATE_OPEN = 'open';
  public const STATE_OPENS_TODAY = 'opens_today';
  public const STATE_CLOSED = 'closed';

  /**
   * The line's own time zone (southern Idaho, Mountain time).
   */
  public const TIMEZONE = 'America/Boise';

  /**
   * Northern Idaho's time zone, shown beside the Mountain time.
   */
  public const PACIFIC_TIMEZONE = 'America/Los_Angeles';

  /**
   * ISO-8601 weekday numbers on which the line takes calls (1 = Monday).
   */
  public const DAYS = [1, 2, 3];

  public const OPENS = '10:00';
  public const CLOSES = '13:30';

  /**
   * Says whether the line is open at a moment, and when it next opens.
   *
   * @return array{state: string, opens: \DateTimeImmutable, closes: \DateTimeImmutable}
   *   state: open (opens/closes are today's), opens_today (not yet open
   *   today) or closed (opens/closes are the next day the line takes calls).
   */
  public function statusAt(\DateTimeInterface $now): array {
    $local = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone(self::TIMEZONE));
    [$open_hour, $open_minute] = array_map('intval', explode(':', self::OPENS));
    [$close_hour, $close_minute] = array_map('intval', explode(':', self::CLOSES));

    // Eight days: today, and far enough to reach the same weekday next week
    // when today's hours are already over.
    for ($offset = 0; $offset <= 7; $offset++) {
      $day = $offset === 0 ? $local : $local->modify('+' . $offset . ' day');
      if (!in_array((int) $day->format('N'), self::DAYS, TRUE)) {
        continue;
      }
      $opens = $day->setTime($open_hour, $open_minute);
      $closes = $day->setTime($close_hour, $close_minute);
      if ($offset > 0) {
        return ['state' => self::STATE_CLOSED, 'opens' => $opens, 'closes' => $closes];
      }
      if ($local < $opens) {
        return ['state' => self::STATE_OPENS_TODAY, 'opens' => $opens, 'closes' => $closes];
      }
      if ($local < $closes) {
        return ['state' => self::STATE_OPEN, 'opens' => $opens, 'closes' => $closes];
      }
    }

    throw new \LogicException('The advice line schedule lists no weekday.');
  }

  /**
   * Formats a moment as a clock time in a time zone, e.g. "1:30 p.m.".
   */
  public static function clock(\DateTimeInterface $moment, string $timezone): string {
    $local = \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone($timezone));
    return $local->format('g:i') . ($local->format('A') === 'AM' ? ' a.m.' : ' p.m.');
  }

  /**
   * The first and last weekday numbers of the week's hours.
   *
   * @return array{0: int, 1: int}
   *   ISO-8601 weekday numbers, 1 = Monday.
   */
  public static function dayRange(): array {
    return [min(self::DAYS), max(self::DAYS)];
  }

}
