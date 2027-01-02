<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Finds the separate problems in a message that describes more than one.
 *
 * "I lost my job, I'm behind on rent and my ex is threatening to take the
 * kids" used to be answered as whichever of the three the router met first,
 * and the other two were never mentioned.
 *
 * A message counts only when the visitor says that two or more things are
 * happening to them, in different areas of law. A single question that
 * touches two areas ("How does divorce affect my credit card debt?") is one
 * question and is left to ordinary routing.
 */
final class SeveralProblems {

  /**
   * Problems people state about themselves.
   *
   * In order of how little time they usually leave: the first one found is
   * the one to start with. `area` keeps two signs of the same problem from
   * counting twice.
   * `search` is what the pages for it are looked up with: each was tried
   * against the site's pages.
   */
  private const PROBLEMS = [
    'eviction' => [
      'area' => 'housing',
      'topic' => 'topic_housing_eviction',
      'search' => 'eviction',
      'pattern' => '/\b(?:\d{1,2}|three|five|seven|ten|thirty)[\s-]*days?\s+(?:\w+\s+)?notice\b|\b(?:eviction|notice\s+to\s+(?:quit|vacate|leave|pay))\b|\b(?:evicting|evict)\s+(?:me|us)\b|\b(?:being|getting|got|been)\s+evicted\b|\bkick(?:ed|ing)?\s+(?:me|us)\s+out\b|\bpaper\s+that\s+says\s+\d+\s+days\b/i',
    ],
    'lawsuit' => [
      'area' => 'debt',
      'topic' => 'topic_consumer_debt_collection',
      'search' => 'debt collection',
      'pattern' => '/\b(?:is|are|\'s|\'re)\s+(?:now\s+|also\s+)?suing\s+(?:me|us)\b|\b(?:i|we)(?:\'?m|\'?re|\s+am|\s+are|\s+was|\s+were|\s+got)?\s+(?:being\s+|getting\s+)?sued\b|\b(?:debt\s+)?(?:collector|collection\s+agency|hospital|bank)\b.{0,20}\b(?:sued|lawsuit|took\s+me\s+to\s+court)\b/i',
    ],
    'garnishment' => [
      'area' => 'debt',
      'topic' => 'topic_consumer_debt_collection',
      'search' => 'wage garnishment',
      'pattern' => '/\b(?:garnish(?:ed|ing)?|garnishment)\b/i',
    ],
    'losing_children' => [
      'area' => 'family',
      'topic' => 'topic_family_custody',
      'search' => 'custody',
      'pattern' => '/\b(?:tak(?:e|es|en|ing)|took|keep(?:s|ing)?|kept|withholding|won\'?t\s+(?:let\s+me\s+see|give\s+back|return))\b.{0,20}\b(?:kids?|children|child|son|daughter|baby|babies|custody)\b|\b(?:need|want|get|fight(?:ing)?\s+for|los(?:e|ing))\s+(?:full\s+|sole\s+|joint\s+)?custody\b/i',
    ],
    'rent' => [
      'area' => 'housing',
      'topic' => 'topic_housing_eviction',
      'search' => 'behind on rent',
      'pattern' => '/\b(?:behind|late|short)\s+(?:on|with)\s+(?:my\s+|our\s+|the\s+)?rent\b|\b(?:can\'?t|cannot|can\s+not|couldn\'?t|unable\s+to)\s+(?:pay|afford|make)\s+(?:my\s+|our\s+|the\s+)?rent\b|\bowe\b.{0,15}\brent\b/i',
    ],
    'foreclosure' => [
      'area' => 'housing',
      'topic' => 'topic_housing_foreclosure',
      'search' => 'foreclosure',
      'pattern' => '/\b(?:foreclos(?:e|ed|ing|ure)|behind\s+on\s+(?:my\s+|our\s+|the\s+)?(?:mortgage|house\s+payments?))\b/i',
    ],
    'home_sold' => [
      'area' => 'housing',
      'topic' => 'topic_housing_landlord_tenant',
      'search' => 'landlord selling the property',
      'pattern' => '/\b(?:landlord|owner|he|she|they)\b.{0,30}\b(?:selling|sold|sell)\s+(?:the|my|our)\s+(?:building|house|home|place|apartment|property|trailer|park)\b/i',
    ],
    'repairs' => [
      'area' => 'housing',
      'topic' => 'topic_housing_landlord_tenant',
      'search' => 'landlord repairs',
      'pattern' => '/\b(?:landlord|he|she|they|manager)\s+(?:won\'?t|will\s+not|refuses?\s+to|never|hasn\'?t|has\s+not|didn\'?t)\s+(?:\w+\s+)?fix(?:ed)?\b|\b(?:mold|no\s+heat|no\s+hot\s+water|bed\s*bugs|floor\s+is\s+rott(?:ed|ing))\b/i',
    ],
    'job' => [
      'area' => 'work',
      'topic' => 'topic_employment',
      'search' => 'unemployment',
      'pattern' => '/\b(?:lost|losing)\s+(?:my|our|his|her)\s+(?:job|jobs|work|position)\b|\b(?:got|was|were|been)\s+(?:fired|laid\s+off|let\s+go)\b|\bhours\s+(?:got|were|have\s+been)\s+cut\b/i',
    ],
    'wages' => [
      'area' => 'wages',
      'topic' => 'topic_employment',
      'search' => 'wage claim',
      'pattern' => '/\b(?:boss|employer|job|company)\s+(?:won\'?t|didn\'?t|hasn\'?t|never|refuses?\s+to)\s+pa(?:y|id)\s+me\b|\b(?:unpaid|stolen)\s+wages\b/i',
    ],
    'repossession' => [
      'area' => 'debt',
      'topic' => 'topic_consumer',
      'search' => 'car repossession',
      'pattern' => '/\b(?:repossess(?:ed|ion|ing)?|repo\'?(?:e?d)|tow(?:ed|ing)\s+my\s+(?:car|truck))\b/i',
    ],
    'divorce' => [
      'area' => 'family',
      'topic' => 'topic_family_divorce',
      'search' => 'divorce',
      'pattern' => '/\b(?:need|want|get|getting|filing|file|filed|help\s+with|going\s+through|in\s+the\s+middle\s+of)\s+(?:for\s+|(?:a|my|the)\s+)*divorce\b|\bdivorcing\s+(?:my|me)\b|\b(?:husband|wife|spouse|he|she)\s+(?:wants|filed\s+for|is\s+filing\s+for)\s+(?:a\s+)?divorce\b/i',
    ],
    'child_support' => [
      'area' => 'family',
      'topic' => 'topic_family_child_support',
      'search' => 'child support',
      'pattern' => '/\b(?:can\'?t|cannot|can\s+not|couldn\'?t|unable\s+to|behind\s+on|owe|owes|won\'?t|stopped|not|doesn\'?t|never)\s+(?:\w+\s+){0,2}child\s+support\b/i',
    ],
    'debts_in_my_name' => [
      'area' => 'debt',
      'topic' => 'topic_consumer',
      'search' => 'fraud',
      'pattern' => '/\b(?:credit\s+cards?|loans?|debts?|bills?|accounts?)\s+(?:\w+\s+){0,2}in\s+my\s+name\b|\bopened\b.{0,30}\bin\s+my\s+name\b/i',
    ],
    'unknown_loan' => [
      'area' => 'scam',
      'topic' => 'topic_consumer',
      'search' => 'predatory loans',
      'pattern' => '/\b(?:loan|debt|account|bill)\s+(?:that\s+)?i\s+(?:have\s+|\'ve\s+)?never\s+(?:heard\s+of|took\s+out|opened|signed)\b|\bi\s+must\s+sign\b|\breverse\s+mortgage\b/i',
    ],
    'deed' => [
      'area' => 'deed',
      'topic' => 'topic_seniors',
      'search' => 'estate planning',
      'pattern' => '/\b(?:add|put|sign)\b.{0,20}\b(?:deed|title)\b(?:\s+(?:to|of)\s+(?:my|the)\s+(?:house|home))?|\bsign\s+over\s+(?:my|the)\s+(?:house|home|property)\b/i',
    ],
    'benefits' => [
      'area' => 'benefits',
      'topic' => 'topic_health',
      'search' => 'appeal benefits',
      'pattern' => '/\b(?:lost|cut(?:\s+off)?|denied|stopped|stole|took|terminated|reduced)\s+(?:my\s+|our\s+)?(?:food\s*stamps?|snap|ebt|medicaid|ssi|ssdi|disability|unemployment|benefits?)\b|\b(?:food\s*stamps?|snap|ebt|medicaid|ssi|ssdi|disability|unemployment|benefits?)\s+(?:card\s+)?(?:was|were|got|been|is|are)\s+(?:\w+\s+)?(?:cut|denied|stopped|stolen|terminated|reduced|at\s+his)\b/i',
    ],
  ];

  /**
   * Subjects named in a list of questions, where no problem is stated yet.
   */
  private const SUBJECTS = [
    'landlord' => ['topic_housing_landlord_tenant', '/\b(?:landlord|lease|rent|apartment|housing|eviction)\b/i'],
    'job' => ['topic_employment', '/\b(?:job|work|boss|employer|unemployment)\b/i'],
    'car' => ['topic_consumer', '/\b(?:car|truck|debts?|loans?|credit|collector)\b/i'],
    'children' => ['topic_family_custody', '/\b(?:custody|kids|children|visitation)\b/i'],
    'divorce' => ['topic_family_divorce', '/\bdivorce\b/i'],
    'benefits' => ['topic_health', '/\b(?:food\s*stamps?|medicaid|ssi|ssdi|disability|benefits)\b/i'],
    'wills' => ['topic_seniors', '/\b(?:will|power\s+of\s+attorney|probate)\b/i'],
  ];

  /**
   * What to look up instead of a subject's own word.
   *
   * These words alone find pages on something else: "job" and "will" found
   * "Contempt", "car" found "Caregiving".
   */
  private const SUBJECT_SEARCH = [
    'apartment' => 'landlord and tenant',
    'housing' => 'landlord and tenant',
    'rent' => 'landlord and tenant',
    'job' => 'employment',
    'work' => 'employment',
    'boss' => 'employment',
    'employer' => 'employment',
    'car' => 'car loans',
    'truck' => 'car loans',
    'collector' => 'debt collection',
    'kids' => 'custody',
    'children' => 'custody',
    'visitation' => 'custody',
    'benefits' => 'health benefits',
    'will' => 'wills',
  ];

  /**
   * Longest answer still read as choosing one of the offered topics.
   */
  private const CHOICE_MAX_WORDS = 8;

  /**
   * Finds the separate problems in a message.
   *
   * @param string $message
   *   The message, folded for matching.
   *
   * @return array{listed: bool, problems: array<string, string>}|null
   *   The problems found, each with the topic page that covers it, the one
   *   with the least time first. `listed` is TRUE when the visitor announced
   *   several questions without describing a problem. NULL when the message
   *   is about one thing.
   */
  public static function read(string $message): ?array {
    $problems = [];
    $areas = [];
    foreach (self::PROBLEMS as $name => $problem) {
      if (preg_match($problem['pattern'], $message) !== 1) {
        continue;
      }
      $area = $problem['area'];
      // Rent is why the notice came: one housing problem, not two. Repairs
      // and a sale are their own problems but not a second area.
      if (isset($areas[$area]) && in_array($name, ['rent', 'garnishment'], TRUE)) {
        continue;
      }
      $areas[$area] = TRUE;
      $problems[$name] = $problem['topic'];
    }

    // Losing a job is why the rent is late: the rent is the legal problem.
    $lost_job_only = isset($areas['work']) && array_diff(array_keys($areas), ['work', 'housing']) === [];

    if (count($areas) >= 2 && !$lost_job_only && self::isStatement($message)) {
      return ['listed' => FALSE, 'problems' => $problems];
    }

    if (self::announcesSeveral($message)) {
      $subjects = [];
      foreach (self::SUBJECTS as $name => [$topic, $pattern]) {
        if (preg_match($pattern, $message) === 1) {
          $subjects[$name] = $topic;
        }
      }
      if (count($subjects) >= 2) {
        return ['listed' => TRUE, 'problems' => $subjects];
      }
    }

    return NULL;
  }

  /**
   * Names every problem a message states, whatever their areas.
   *
   * @return string[]
   *   Names of problems, the one with the least time first.
   */
  public static function all(string $message): array {
    return array_keys(array_filter(self::PROBLEMS, static fn(array $problem): bool => preg_match($problem['pattern'], $message) === 1));
  }

  /**
   * Gives the words to look up each offered topic's pages with.
   *
   * "The second one" finds nothing of use, and neither does the name of a
   * whole area of law when the visitor wrote about a repossessed car.
   *
   * @param string $message
   *   The message that stated the problems, folded for matching.
   *
   * @return array<string, string>
   *   Search words by topic. Only words of this class or of its patterns,
   *   nothing else from the message. Empty when it is about one thing.
   */
  public static function searchWords(string $message): array {
    $read = self::read($message);
    $words = [];
    foreach ($read['problems'] ?? [] as $name => $topic) {
      if (!$read['listed']) {
        $words[$topic] ??= self::PROBLEMS[$name]['search'];
      }
      elseif (preg_match(self::SUBJECTS[$name][1], $message, $match) === 1) {
        $word = mb_strtolower($match[0]);
        $words[$topic] ??= self::SUBJECT_SEARCH[$word] ?? $word;
      }
    }
    return $words;
  }

  /**
   * Reads which of the offered topics a short answer chooses.
   *
   * "The job one" or "the second" after "Which one do you want to start
   * with?".
   *
   * @param string $message
   *   The message, folded for matching.
   * @param string[] $topics
   *   The topics offered, in the order the visitor saw them.
   *
   * @return string|null
   *   One of the topics, or NULL when the message does not choose exactly one.
   */
  public static function choice(string $message, array $topics): ?string {
    if ($topics === [] || str_word_count($message) > self::CHOICE_MAX_WORDS) {
      return NULL;
    }
    if (preg_match('/^\W*(?:(?:let\'?s|i\s+(?:want|would\s+like)|ok(?:ay)?,?|now|next|and|then|what\s+about|how\s+about|start|begin|do|to|with|go|the|my)\s+)*(first|1st|second|2nd|third|3rd|last)(?:\s+(?:one|question|problem|thing))?(?:\s+(?:please|first))?\W*$/i', $message, $match) === 1) {
      $position = ['first' => 0, '1st' => 0, 'second' => 1, '2nd' => 1, 'third' => 2, '3rd' => 2, 'last' => count($topics) - 1][mb_strtolower($match[1])];
      return $topics[$position] ?? NULL;
    }

    $named = [];
    foreach ([...array_values(self::SUBJECTS), ...array_map(static fn(array $problem): array => [$problem['topic'], $problem['pattern']], array_values(self::PROBLEMS))] as [$topic, $pattern]) {
      if (preg_match($pattern, $message) === 1) {
        $named[] = $topic;
      }
    }
    $area = static fn(string $topic): string => explode('_', $topic)[1] ?? '';
    $areas = array_unique(array_intersect(array_map($area, $named), array_map($area, $topics)));
    if (count($areas) !== 1) {
      return NULL;
    }
    // "The rent" names the eviction that was offered: the same area of law.
    $chosen = array_unique(array_intersect($topics, $named))
      ?: array_unique(array_filter($topics, static fn(string $topic): bool => $area($topic) === reset($areas)));
    return count($chosen) === 1 ? (string) reset($chosen) : NULL;
  }

  /**
   * Whether a short message goes on to another of the offered topics.
   *
   * "Ok now the car", "what about my job". A message that asks for a form, a
   * phone number or anything else of its own is not one of these.
   */
  public static function movesOn(string $message): bool {
    return preg_match('/^\W*(?:ok(?:ay)?|now|next|then|and|also|thanks?(?:\s+you)?|what\s+about|how\s+about|back\s+to|moving\s+on|let\'?s)\b/i', $message) === 1
      && preg_match('/\b(?:forms?|guides?|apply|hours?|offices?|phone|number|call|lawyers?|attorneys?|deadline|file|how\s+(?:do|can|long|much|many))\b/i', $message) !== 1;
  }

  /**
   * Whether the visitor says what is happening, rather than asking one thing.
   *
   * "Can I get custody if I'm being evicted?" names two areas in a single
   * question. Two problems need two statements: a comma, a full stop or an
   * "and" between them, and enough words to hold both.
   */
  private static function isStatement(string $message): bool {
    if (preg_match('/\b(?:i|we|my|our|me)\b/i', $message) !== 1 || str_word_count($message) < 8) {
      return FALSE;
    }
    $opens_as_question = preg_match('/^\W*(?:how|what|when|where|who|which|why|can|could|do|does|did|is|are|will|would|should|if)\b/i', $message) === 1;
    $sentences = count(array_filter(preg_split('/[.!?]+/', $message) ?: [], static fn(string $part): bool => str_word_count($part) > 2));
    if ($opens_as_question && $sentences < 2) {
      return FALSE;
    }
    return preg_match('/,|\band\b|\balso\b|\bplus\b|[.;]/i', $message) === 1;
  }

  /**
   * Whether the visitor says that they have several questions.
   */
  private static function announcesSeveral(string $message): bool {
    return preg_match('/\b(?:(?:a\s+)?few|(?:a\s+)?couple(?:\s+of)?|two|three|four|several|multiple|lots\s+of|a\s+lot\s+of)\s+(?:\w+\s+)?(?:questions?|problems?|issues?|things?|situations?|legal\s+issues?)\b/i', $message) === 1
      || preg_match('/\bfirst\b.*\b(?:second|secondly|another|next|also)\b/i', $message) === 1;
  }

}
