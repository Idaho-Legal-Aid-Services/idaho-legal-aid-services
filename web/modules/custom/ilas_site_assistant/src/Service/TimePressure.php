<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Tells whether a message is about a date the visitor must not miss.
 *
 * "Call us right away" was the whole answer to every deadline, and only to
 * messages that used the word. Somebody with court tomorrow, somebody served
 * three weeks ago and somebody who missed court yesterday need different
 * first sentences, so this says which of them is writing.
 *
 * Questions about deadlines in general ("What is the deadline to answer an
 * eviction summons?") are left to the site's own pages.
 */
final class TimePressure {

  /**
   * A judge has already ordered the visitor to move out.
   */
  public const ORDERED_OUT = 'ordered_out';

  /**
   * The visitor missed a court date, or lost because they did not answer.
   */
  public const MISSED_COURT = 'missed_court';

  /**
   * The visitor has to be in court soon.
   */
  public const COURT_SOON = 'court_soon';

  /**
   * The visitor let a deadline go by.
   */
  public const MISSED_DEADLINE = 'missed_deadline';

  /**
   * The visitor was served with court papers.
   */
  public const SERVED = 'served';

  /**
   * Something has to be filed or answered soon.
   */
  public const DEADLINE = 'deadline';

  /**
   * How far ahead a court date with a day and month still counts as soon.
   */
  private const SOON_DAYS = 31;

  private const SOON = '(?:' . InformationalRiskHeuristics::DEADLINE_DAY . '|' . InformationalRiskHeuristics::DEADLINE_WITHIN . '|next\s+week|first\s+thing|in\s+the\s+morning)';

  private const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

  private const MONTH = '(?:jan|feb|mar|apr|may|june?|july?|aug|sept?|oct|nov|dec)(?:uary|ruary|ch|il|ust|ember|tember|ober)?\.?';

  /**
   * "I", "we", "I just", "we have": the writer, next to the verb.
   */
  private const I_HAVE = '\b(?:i|we)(?:\'?ve|\s+have|\s+had)?\s+(?:(?:just|already|also|completely|totally|accidentally|only)\s+)*';

  /**
   * A court appearance, but not the building, its office or its papers.
   */
  private const COURT = '(?:court|hearings?|trial|mediation|arraignment)\b(?!\s+(?:open|opens|closed?|closes|clerks?|house|forms?|fees?|hours|records?|orders?|ordered|papers?|paperwork|system|website|holidays?|assistance))(?:\s+(?:date|hearing|appearance|case))?';

  /**
   * Court dates, deadlines and papers that were not read as anything else.
   */
  private const DEADLINE_PATTERNS = [
    '/\b(deadline\s*(is\s*)?' . self::SOON . '|due\s*' . InformationalRiskHeuristics::DEADLINE_DAY . ')\b/i',
    '/\bdeadline\b(?:\s+\w+){0,5}\s+(?:is\s+)?' . self::SOON . '\b/i',
    '/\b' . self::SOON . '\b.{0,20}\b(?:deadline|last\s+day\s+to)\b/i',
    '/\bsame[-\s]day\s+(hearing|court\s+date|deadline)\b/i',
    '/\b(must\s*respond|have\s*to\s*respond|need\s*to\s*respond|respond\s*by|respond\s*in\s*(24|48|72)\s*hours?|one\s*day\s*to\s*(answer|respond))\b/i',
    '/\b(file\s*by\s*' . InformationalRiskHeuristics::DEADLINE_DAY . '|have\s*to\s*file\s*by|need\s*to\s*file\s*by|paperwork\s*by\s*' . InformationalRiskHeuristics::DEADLINE_DAY . ')\b/i',
    // "It's day 18", "day 18 of 20", "two days left to appeal".
    '/\b(?:it\'?s|it\s+is|today\s+is|now|on)\s+(?:already\s+)?day\s+(?:\d{1,3}|[a-z]+teen|twenty|thirty)\b|\bday\s+\d{1,3}\s+(?:out\s+)?of\s+\d{1,3}\b/i',
    '/\b(?:\d{1,2}|one|two|three|four|five|a\s+few|a\s+couple(?:\s+of)?)\s+(?:more\s+)?(?:hours?|days?)\s+(?:left\s+|remaining\s+)?to\s+(?:appeal|answer|respond|file|object|request|ask\s+for)\b.{0,40}\b(?:left|today|already|now)\b|\b(?:\d{1,2}|one|two|three|four|five|a\s+few|a\s+couple(?:\s+of)?)\s+(?:hours?|days?)\s+left\s+to\b/i',
    '/\b(fecha\s*limite\s*(hoy|manana|mañana|viernes|lunes)|vence\s*(hoy|manana|mañana|viernes|lunes)|tengo\s*que\s*responder)\b/i',
  ];

  /**
   * Spanish and mixed court dates.
   */
  private const SPANISH_COURT = [
    '/\b(fecha\s*de\s*corte\s*(de\s*\w+\s*)?(hoy|manana|mañana)|tengo\s*(una\s*)?(corte|audiencia)\s*(de\s*\w+\s*)?(hoy|manana|mañana)|audiencia\s*(de\s*\w+\s*)?(hoy|manana|mañana))\b/iu',
    '/\b(corte\s*date\s*(manana|mañana|hoy)?|court\s*date\s*(manana|mañana)|court\s*manana)\b/i',
  ];

  /**
   * Reads which kind of time pressure a message describes, if any.
   *
   * @param string $message
   *   The message, folded for matching.
   * @param \DateTimeInterface|null $now
   *   The moment to measure a written date from; now when left out.
   *
   * @return string|null
   *   One of this class's constants, or NULL.
   */
  public static function read(string $message, ?\DateTimeInterface $now = NULL): ?string {
    if (self::matchesAny($message, [
      // "The judge already ordered me evicted", "the court said we have to
      // move out", "I lost my eviction case".
      '/\b(?:judge|court|magistrate)\s+(?:(?:has|had|have|just|already|then|also)\s+)*(?:ordered|ruled|said|says|told|signed|granted|decided|gave|is\s+giving)\b(?!.{0,30}\b(?:tenants?|roommates?|him|her|them)\b).{0,30}\b(?:me|us|we|i|my)\b.{0,25}\b(?:evict(?:ed|ion)?|move\s+out|moved\s+out|vacate|get\s+out|leave|be\s+out|out\s+of\s+(?:my|our|the)\s+(?:home|house|apartment|trailer|place))\b/i',
      '/' . self::I_HAVE . 'lost\s+(?:the|my|our)\s+eviction\b/i',
      '/\bwrit\s+of\s+(?:restitution|possession)\b.{0,40}\b(?:me|us|my|our)\b|\b(?:my|our|me|us)\b.{0,40}\bwrit\s+of\s+(?:restitution|possession)\b/i',
    ])) {
      return self::ORDERED_OUT;
    }

    if (self::matchesAny($message, [
      '/' . self::I_HAVE . '(?:missed|forgot(?:ten)?(?:\s+about)?|slept\s+through|(?:did\s*n\'?t|did\s+not|could\s*n\'?t|could\s+not)\s+(?:make\s+it\s+to|make|go\s+to|show\s+up\s+(?:to|for|at)|get\s+to|attend))\s+(?:(?!work\b|school\b|rent\b)\w+\s+){0,3}' . self::COURT . '\b/i',
      '/\bdefault\s+(?:judge?ment|order|divorce)\b.{0,40}\b(?:against\s+(?:me|us)|entered|was\s+(?:filed|granted))\b|' . self::I_HAVE . '(?:got|have|received)\s+a\s+default\s+judge?ment\b/i',
    ])) {
      return self::MISSED_COURT;
    }

    if (self::hasCourtSoon($message, $now ?? new \DateTimeImmutable('now'))) {
      return InformationalRiskHeuristics::isPurelyInformationalDeadlineQuery($message) ? NULL : self::COURT_SOON;
    }

    if (self::matchesAny($message, [
      '/' . self::I_HAVE . 'missed\s+(?:(?!work\b|school\b|rent\b)\w+\s+){0,3}deadline\b/i',
      '/\b(?:my|the|our|appeal|filing)\s+deadline\b(?:\s+\w+){0,4}\s+(?:already\s+)?(?:passed|expired|was\s+(?:yesterday|last))\b/i',
    ])) {
      return self::MISSED_DEADLINE;
    }

    $informational = InformationalRiskHeuristics::isPurelyInformationalDeadlineQuery($message);
    if (!$informational && self::wasServed($message)) {
      return self::SERVED;
    }

    // Rent, bills and payments fall due too, and are a different problem.
    if (!$informational
      && preg_match('/\b(?:rent|payments?|bills?|mortgage|loans?|money|deposit|fees?|utilit\w+)\b(?:\s+\w+){0,3}\s+due\b/i', $message) !== 1
      && self::matchesAny($message, self::DEADLINE_PATTERNS)) {
      return self::DEADLINE;
    }

    return NULL;
  }

  /**
   * Whether the visitor says that court papers reached them.
   *
   * Weaker than SERVED: "I got a summons from a debt collector, what do I
   * do" is answered from the site's pages, with a reminder that such papers
   * carry a date.
   */
  public static function hasCourtPapers(string $message): bool {
    return self::wasServed($message)
      || preg_match('/' . self::I_HAVE . '(?:got|received|been\s+given|was\s+given|were\s+given|have)\s+(?:\w+\s+){0,3}(?:summons|court\s+papers|(?:divorce|custody|lawsuit|legal)\s+papers)\b/i', $message) === 1;
  }

  /**
   * Whether the visitor asks about not going to court, with no date given.
   *
   * "What happens if I miss my court date?", "I can't make it to my hearing".
   * Nothing has gone wrong yet, so it is an ordinary question with one thing
   * to be said first. A court date soon is read by read() before this.
   */
  public static function asksAboutMissingCourt(string $message): bool {
    $not_going = '(?:(?:go|get|make\s+it)\s+to|make|attend|be\s+(?:at|in)|show\s+up\s+(?:to|for|at|in))';
    return preg_match('/\b(?:(?:if|when)\s+(?:i|we)\s+(?:miss|(?:do\s*n\'?t|do\s+not|ca\s*n\'?t|cannot|can\s+not)\s+' . $not_going . ')|(?:i|we)\s+(?:ca\s*n\'?t|cannot|can\s+not|(?:wo\s*n\'?t|will\s+not)\s+be\s+able\s+to)\s+' . $not_going . ')\s+(?:(?!work\b|school\b|rent\b)\w+\s+){0,3}' . self::COURT . '\b/i', $message) === 1;
  }

  /**
   * Whether the visitor was served with papers.
   */
  private static function wasServed(string $message): bool {
    // Somebody else was served, or the visitor served the papers.
    if (preg_match('/\b(?:he|she|they|ex|husband|wife|spouse|father|mother|dad|mom|landlord|tenant|boyfriend|girlfriend|partner|brother|sister|son|daughter|other\s+(?:party|side|parent))(?:\s+(?:was|were|got|has|hasn\'?t|have|haven\'?t|had|been|never|not|just))+\s+served\b/i', $message) === 1) {
      return FALSE;
    }
    return self::matchesAny($message, [
      '/\b(?:i|we)(?:\'?ve|\s+have)?\s+(?:(?:just|was|were|got|been|already|recently|finally|also)\s+)+served\b(?!\s+(?:in|on\s+a\s+jury|time|food|dinner|lunch|drinks|alcohol))/i',
      '/\b(?:served\s*(?:me\s+)?(?:with\s*)?(?:papers|summons)|got\s*served|answer\s*(?:the\s*)?(?:lawsuit|complaint)|respond\s*to\s*(?:the\s*)?(?:lawsuit|summons|complaint))\b/i',
      '/\b(?:served|handed|gave)\s+(?:me|us)\s+(?:with\s+)?(?:\w+\s+){0,3}(?:papers|summons|lawsuit)\b/i',
    ]);
  }

  /**
   * Whether the visitor has to be in court soon.
   */
  private static function hasCourtSoon(string $message, \DateTimeInterface $now): bool {
    if (self::matchesAny($message, self::SPANISH_COURT)) {
      return TRUE;
    }

    // A date in the past, or somebody asking when the building is open.
    if (preg_match('/\b(?:had|went\s+to|was\s+in|were\s+in|been\s+to|back\s+from|after|since)\s+(?:\w+\s+){0,2}(?:court|hearing|trial)\b|\b(?:court|hearing|trial)\s+(?:date\s+|hearing\s+)?(?:was|went)\b/i', $message) === 1
      || preg_match('/\b(?:is|are|will)\s+(?:the\s+)?(?:\w+\s+)?(?:courts?|courthouse)\s+(?:be\s+)?(?:open|closed)\b/i', $message) === 1) {
      return FALSE;
    }

    // Nor is somebody else's date, or a filing deadline, a day in court.
    if (preg_match('/\b(?:he|she|they|ex|husband|wife|spouse|boyfriend|girlfriend|brother|sister|friend|neighbou?r)\s+(?:has|have|is|got|goes)\s+(?:\w+\s+){0,2}(?:court|hearing|trial)\b/i', $message) === 1) {
      return FALSE;
    }

    $near = '(?:\s+(?!(?:was|were|did|deadline)\b)[\w\'-]+){0,4}';
    if (self::matchesAny($message, [
      '/\b' . self::COURT . $near . '\s+' . self::SOON . '\b/i',
      '/\b' . self::SOON . '\b(?:\s+(?!(?:was|were|did|and|but)\b)[\w\'-]+){0,5}\s+' . self::COURT . '\b(?!\s+(?:deadline|stuff))/i',
    ])) {
      return TRUE;
    }

    // A written date: "court paper for the 14th", "hearing on January 14".
    $appearance = '\b(?:court|hearing|trial|mediation)\b(?:\s+(?:date|hearing|appearance|papers?|case))?' . $near . '\s+(?:for|on|is|set\s+for)\s+(?:for\s+|on\s+)?';
    if (preg_match('/' . $appearance . 'the\s+(?:[1-9]|[12]\d|3[01])(?:st|nd|rd|th)\b(?!\s+(?:floor|district|judicial))/i', $message) === 1) {
      return TRUE;
    }
    if (preg_match('/' . $appearance . '(' . self::MONTH . ')\s+(?:the\s+)?(\d{1,2})(?:st|nd|rd|th)?\b/i', $message, $date) === 1) {
      $month = array_search(mb_strtolower(substr($date[1], 0, 3)), self::MONTHS, TRUE);
      return $month !== FALSE && self::isSoon($month + 1, (int) $date[2], $now);
    }
    if (preg_match('#' . str_replace('#', '\#', $appearance) . '(\d{1,2})/(\d{1,2})(?:/\d{2,4})?\b#i', $message, $date) === 1) {
      return self::isSoon((int) $date[1], (int) $date[2], $now);
    }

    return FALSE;
  }

  /**
   * Whether a day of the year falls within the coming weeks.
   */
  private static function isSoon(int $month, int $day, \DateTimeInterface $now): bool {
    $today = \DateTimeImmutable::createFromInterface($now)
      ->setTimezone(new \DateTimeZone(AdviceLineSchedule::TIMEZONE))
      ->setTime(0, 0);
    foreach ([0, 1] as $years) {
      $year = (int) $today->format('Y') + $years;
      if (!checkdate($month, $day, $year)) {
        continue;
      }
      $days = (int) $today->diff($today->setDate($year, $month, $day))->format('%r%a');
      if ($days >= 0) {
        return $days <= self::SOON_DAYS;
      }
    }
    return FALSE;
  }

  /**
   * Returns TRUE when any pattern matches.
   */
  private static function matchesAny(string $message, array $patterns): bool {
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $message) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
