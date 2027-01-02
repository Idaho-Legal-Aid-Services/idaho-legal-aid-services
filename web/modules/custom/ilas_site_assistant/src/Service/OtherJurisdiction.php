<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Tells whether a message is about law or courts other than Idaho's.
 *
 * Three situations need three different answers:
 *
 * - The visitor lives elsewhere, or asks about another state's law. Idaho
 *   Legal Aid Services cannot help; another legal aid organisation can.
 * - Idaho and another state are both involved ("My custody case is in Utah
 *   but I live in Idaho now"). Turning that visitor away is wrong, and so is
 *   answering as if only Idaho's courts mattered.
 * - The matter arises on a reservation, where tribal, state or federal law
 *   may apply.
 *
 * Naming another state is not enough for any of them. A parent asking to
 * travel to Oregon, a father who lives in Utah and a tenant who moved here
 * from California all have Idaho questions.
 */
final class OtherJurisdiction {

  /**
   * The visitor lives elsewhere or asks about another state's law.
   */
  public const ELSEWHERE = 'elsewhere';

  /**
   * Idaho and another state are both involved, or may be.
   */
  public const MORE_THAN_ONE_STATE = 'more_than_one_state';

  /**
   * The matter arises on a reservation or in a tribal court.
   */
  public const RESERVATION = 'reservation';

  public const REASON_LIVES_ELSEWHERE = 'oos_location_other';
  public const REASON_NOT_IDAHO = 'oos_location_not_idaho';
  public const REASON_OTHER_STATE_LAW = 'oos_location_other_state_law';
  public const REASON_ANOTHER_COUNTRY = 'oos_location_international';

  /**
   * Every state but Idaho, and the District of Columbia.
   *
   * A name that is part of an Idaho place ("Washington County"), a street or
   * a building is not a state.
   */
  private const STATE = '(?:alabama|alaska|arizona|arkansas|california|colorado|connecticut|delaware|florida|georgia|hawaii|illinois|indiana|iowa|kansas|kentucky|louisiana|maine|maryland|massachusetts|michigan|minnesota|mississippi|missouri|montana|nebraska|nevada|new\s+hampshire|new\s+jersey|new\s+mexico|new\s+york|north\s+carolina|north\s+dakota|ohio|oklahoma|oregon|pennsylvania|rhode\s+island|south\s+carolina|south\s+dakota|tennessee|texas|utah|vermont|west\s+virginia|virginia|washington|wisconsin|wyoming|district\s+of\s+columbia)(?!\s+(?:county|co\.|street|st\b|avenue|ave\b|blvd|boulevard|road|rd\b|lane|drive|way\b|school|elementary|park\b|apartments?|mutual|trail|federal))(?:\s+state\b)?';

  /**
   * Towns across the state line whose residents write to an Idaho office.
   *
   * Only read after words that say where the visitor lives.
   */
  private const TOWN = '(?:spokane(?:\s+valley)?|clarkston|pullman|cheney|kennewick|pasco|walla\s+walla|tri-?cities|yakima|seattle|tacoma|portland|ontario|nyssa|la\s+grande|baker\s+city|pendleton|hermiston|eugene|ogden|salt\s+lake(?:\s+city)?|provo|missoula|kalispell|bozeman|billings|helena|elko|reno|las\s+vegas|jackson\s+hole|cheyenne|los\s+angeles|san\s+(?:francisco|diego)|sacramento|denver|phoenix)';

  /**
   * "Spokane, WA". Read from the text as typed: capitals are the only clue.
   *
   * OR is left out. It is also a word, and the towns above cover the cases
   * that matter.
   */
  private const ABBREVIATION = '/\b(?:live|living|reside|staying|am|moved|I\'?m|i\'?m|im)\b.{0,12}\b(?:in|to|from|near)\s+[A-Za-z.\' ]{3,25},?\s+(?:WA|MT|UT|NV|WY|CA|AZ|CO|TX|NM|FL|NY)\b/';

  /**
   * Another state, not by name.
   */
  private const UNNAMED_STATE = '(?:another|a\s+different|an?\s+other|some\s+other)\s+state';

  private const COUNTRY = '(?:canada|mexico|the\s+uk|uk|england|australia|germany|india|china|the\s+philippines|philippines|another\s+country|a\s+different\s+country)';

  /**
   * "I live", "we are now living", "I'm currently": where the writer is.
   *
   * The subject has to stand next to the verb, so that "my ex lives in
   * Oregon" and "my landlord is in Utah" do not count.
   */
  private const I_AM = '\b(?:i|we)\s*(?:\'?m|\'?re|\s+am|\s+are)?\s*(?:(?:now|currently|still|just|also|actually|both|do)\s+)*(?:(?:live|living|reside|residing|stay|staying|located|based|residents?)\s+)?(?:(?:right\s+now|now|currently|here|over|up|down)\s+)*';

  private const I_MOVED = '\b(?:i|we)(?:\'?ve|\'?d|\s+have|\s+had)?\s+(?:(?:just|recently|already|since|then|both)\s+)*(?:moved|relocated)\s+(?:(?:back|here|out|over|up|down)\s+)*to\s+';

  /**
   * Proceedings, homes and jobs that are in one state or another.
   *
   * People are left out. A landlord who lives in Utah rents out a house in
   * Idaho, and a husband in Texas can be divorced here.
   */
  private const MATTER = '(?:court|judge|orders?|decree|judge?ment|ruling|cases?|custody|divorced?|child\s+support|paternity|guardianship|parenting\s+plan|lawsuit|sued|summons|hearing|warrant|evicted|eviction|lease|apartment|garnish\w*|probate|estate|job|worked|work)';

  /**
   * Papers that come from one state's courts.
   */
  private const PAPER = '(?:court|judge|orders?|papers|paperwork|decree|judge?ment|ruling|cases?|custody|child\s+support|lawsuit|summons|warrant)';

  /**
   * Up to four words between a matter and its state, none of them a person.
   */
  private const GAP = '(?:\s+(?!(?:husband|wife|spouse|ex|mom|mother|dad|father|son|daughter|kids?|children|child|boyfriend|girlfriend|partner|manager|owner|landlord|parents?|family)\b)[\w\'-]+){0,4}';

  /**
   * Idaho places people name instead of saying "Idaho".
   */
  private const IDAHO_PLACE = '(?:boise|meridian|nampa|caldwell|emmett|eagle|kuna|mccall|mountain\s+home|garden\s+city|pocatello|chubbuck|blackfoot|american\s+falls|soda\s+springs|preston|twin\s+falls|jerome|burley|rupert|hailey|ketchum|gooding|lewiston|moscow|orofino|grangeville|coeur\s+d\W*alene|cda|sandpoint|post\s+falls|kellogg|bonners\s+ferry|hayden|rexburg|driggs|rigby|weiser|payette|fruitland|(?:ada|canyon|kootenai|bonner|boundary|shoshone|latah|nez\s+perce|bannock|bonneville|madison|bingham|cassia|minidoka|blaine|elmore|gem|owyhee|washington|payette|franklin|teton|fremont|jefferson|lemhi|custer|butte|clearwater|lewis|benewah)\s+county)';

  /**
   * Reads which of the three situations a message describes, if any.
   *
   * @param string $message
   *   The message, folded for matching but with its capitals.
   *
   * @return array{kind: string, reason: string}|null
   *   The situation, and a reason code for the log; NULL for an ordinary
   *   Idaho question.
   */
  public static function read(string $message): ?array {
    // The organisation's own name and its Idaho office towns are not a
    // statement about where the problem is.
    $text = (string) preg_replace('/\bidaho\s+legal\s+(?:aid|services)(?:\s+services)?\b/i', 'legal aid', $message);

    if (self::isAboutReservation($text)) {
      return ['kind' => self::RESERVATION, 'reason' => self::RESERVATION];
    }

    $names_idaho = self::namesIdaho($text);
    $lives_elsewhere = self::livesElsewhere($text);

    if ($lives_elsewhere !== NULL) {
      return $names_idaho
        ? ['kind' => self::MORE_THAN_ONE_STATE, 'reason' => self::MORE_THAN_ONE_STATE]
        : ['kind' => self::ELSEWHERE, 'reason' => $lives_elsewhere];
    }

    if (self::involvesAnotherState($text)) {
      return ['kind' => self::MORE_THAN_ONE_STATE, 'reason' => self::MORE_THAN_ONE_STATE];
    }

    if (self::asksAboutOtherStatesLaw($text)) {
      return $names_idaho
        ? ['kind' => self::MORE_THAN_ONE_STATE, 'reason' => self::MORE_THAN_ONE_STATE]
        : ['kind' => self::ELSEWHERE, 'reason' => self::REASON_OTHER_STATE_LAW];
    }

    return NULL;
  }

  /**
   * Whether a message names Idaho or a place in it.
   */
  private static function namesIdaho(string $text): bool {
    // "I am not in Idaho" says where the visitor is not.
    $text = (string) preg_replace('/\b(?:not\s+(?:\w+\s+)?(?:in|from|an?)|don\'?t\s+live\s+in|do\s+not\s+live\s+in|outside(?:\s+of)?|left|leaving)\s+idaho\b/i', '', $text);
    return preg_match('/\bidaho(?:an)?\b|\b' . self::IDAHO_PLACE . '\b/i', $text) === 1;
  }

  /**
   * Whether the visitor says that they live outside Idaho.
   *
   * @return string|null
   *   The reason code, or NULL.
   */
  private static function livesElsewhere(string $text): ?string {
    $near = '(?:in|near|outside)\s+(?:the\s+state\s+of\s+)?';
    $place = '(?:' . self::STATE . '|' . self::TOWN . '|' . self::UNNAMED_STATE . ')\b';

    // "I'm from Oregon but I live in Boise" is an Idaho visitor, and so is
    // "I'm from Oregon" with an Idaho court case; "from" on its own is how
    // many people say where they live.
    if (preg_match('/' . self::I_AM . 'from\s+(?:the\s+state\s+of\s+)?' . $place . '/i', $text) === 1
      && !self::namesIdaho($text)) {
      return self::REASON_LIVES_ELSEWHERE;
    }
    if (preg_match('/' . self::I_AM . $near . $place . '/i', $text) === 1
      || preg_match('/' . self::I_AM . '(?:out\s+of|out-of-)\s*state\b/i', $text) === 1
      || preg_match('/' . self::I_MOVED . '(?:' . $place . '|out\s+of\s+state\b)/i', $text) === 1
      || preg_match(self::ABBREVIATION, $text) === 1) {
      return self::REASON_LIVES_ELSEWHERE;
    }

    if (preg_match('/' . self::I_AM . '(?:not\s+(?:\w+\s+)?(?:in|from)|outside(?:\s+of)?)\s+idaho\b/i', $text) === 1
      || preg_match('/\b(?:i|we)\s+(?:don\'?t|do\s+not|no\s+longer)\s+(?:actually\s+|currently\s+)?live\s+in\s+idaho\b/i', $text) === 1
      || preg_match('/^\W*(?:not\s+(?:in|from)|outside(?:\s+of)?)\s+idaho\b/i', $text) === 1) {
      return self::REASON_NOT_IDAHO;
    }

    // "From Mexico" says where somebody was born, not where they live.
    if (preg_match('/' . self::I_AM . '(?:in\s+' . self::COUNTRY . '|outside\s+(?:of\s+)?(?:the\s+)?(?:us|usa|u\.s\.|united\s+states))\b/i', $text) === 1
      || preg_match('/' . self::I_MOVED . self::COUNTRY . '\b/i', $text) === 1) {
      return self::REASON_ANOTHER_COUNTRY;
    }

    return NULL;
  }

  /**
   * Whether another state's court, order, home or job is part of the matter.
   */
  private static function involvesAnotherState(string $text): bool {
    $state = '(?:' . self::STATE . '|' . self::UNNAMED_STATE . '|other\s+states?)';

    $signs = [
      // "Which state do I file in"; not "which state agency".
      '/\b(?:which|what)\s+state(?:\'?s)?\b(?!\s+(?:agency|office|offices|department|program|programs|forms?|benefits?|website|assistance|are\s+you))(?=.*\b(?:file|filed|files|go|court|courts|law|laws|case|divorce|custody|move|moved|handle|handles|jurisdiction|do\s+i|should\s+i)\b)/i',
      '/\b(?:two|both|different|multiple|separate)\s+states\b|\bmore\s+than\s+one\s+state\b|\b(?:across|over)\s+state\s+lines?\b|\binterstate\b/i',
      // "An order from a Washington court", "my Oregon divorce decree".
      '/\b' . $state . '(?:\'s)?\s+(?:\w+\s+)?(?:court|courts|judge|order|orders|decree|judgment|judgement|custody|divorce|child\s+support|parenting\s+plan|case|eviction|lawsuit|warrant)\b/i',
      '/\bout[\s-]of[\s-]state\s+(?:\w+\s+)?(?:court|order|orders|decree|judgment|judgement|custody|divorce|child\s+support|case|lawsuit|warrant|landlord|employer)\b/i',
      // "My custody case is in Utah", "I got divorced in Texas".
      '/\b' . self::MATTER . '\b' . self::GAP . '\s+(?:in|out\s+of)\s+(?:the\s+state\s+of\s+)?' . $state . '\b/i',
      '/\b' . self::PAPER . '\b' . self::GAP . '\s+from\s+(?:the\s+state\s+of\s+|an?\s+)?' . $state . '\b/i',
      '/\b' . self::PAPER . '\b' . self::GAP . '\s+(?:from\s+)?out\s+of\s+state\b(?!\s+with)/i',
      // "My ex lives in Oregon, where do I file".
      '/(?=.*\b(?:lives?|living|moved|relocated|is|are)\s+(?:now\s+)?(?:in|to)\s+' . $state . '\b)(?=.*\b(?:where|which\s+court|what\s+court)\s+(?:do|should|can|would|must)\s+(?:i|we)\s+(?:file|go|start|open)\b)/i',
    ];

    foreach ($signs as $sign) {
      if (preg_match($sign, $text) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether the question is about another state's law or its legal aid.
   */
  private static function asksAboutOtherStatesLaw(string $text): bool {
    $help = '(?:laws?|statutes?|codes?|rights?|rules?|legal\s+(?:aid|help|services|assistance)|lawyers?|attorneys?|tenants?|renters?)';

    return preg_match('/\b' . self::STATE . '(?:\'s)?\s+(?:\w+\s+)?' . $help . '\b/i', $text) === 1
      || preg_match('/\b' . $help . '\b(?:\s+\w+){0,3}\s+(?:in|of|for|under)\s+(?:the\s+state\s+of\s+)?(?:' . self::STATE . '|' . self::UNNAMED_STATE . ')\b/i', $text) === 1
      || preg_match('/\bin\s+' . self::STATE . '\s+for\s+(?:\w+\s+)?' . $help . '\b/i', $text) === 1;
  }

  /**
   * Whether the matter arises on a reservation or in a tribal court.
   */
  private static function isAboutReservation(string $text): bool {
    if (preg_match('/\btribal\s+(?:court|courts|law|laws|police|land|housing|judge|jurisdiction|trust)\b/i', $text) === 1) {
      return TRUE;
    }
    if (preg_match('/\b(?:hotel|motel|restaurant|table|flight|dinner|campground|campsite|cancel|make|made|booking)\b/i', $text) === 1) {
      return FALSE;
    }
    return preg_match('/\b(?:on|off|in|at|from|near)\s+(?:an?\s+|the\s+|our\s+|my\s+)?(?:[\w\'-]+\s+){0,4}(?:reservation|rez)\b|\b(?:indian|native|tribal)\s+reservation\b|\breservation\s+(?:land|housing)\b/i', $text) === 1;
  }

}
