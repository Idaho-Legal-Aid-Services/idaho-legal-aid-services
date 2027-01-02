<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Replies to questions about reaching Idaho Legal Aid Services.
 *
 * The wording of every reply here was approved by the site lead on
 * 16 December 2026, unless its method says otherwise. Facts come from the
 * site itself: advice line hours from AdviceLineSchedule, office numbers,
 * hours and the contact address from the office pages (OfficeDirectory), the
 * eligibility rule from the FAQ item "What are Idaho Legal Aid Services'
 * eligibility requirements?".
 *
 * Each method returns the message and the page it rests on. Buttons and
 * links are added where the reply is assembled.
 *
 * Without an office directory the replies that need office details (email
 * address, number after a dropped call) are not given; the advice line and
 * eligibility replies do not depend on it.
 */
class ContactReplyBuilder {

  use StringTranslationTrait;

  /**
   * The choice offered beside the offices after a dropped call.
   */
  public const ADVICE_LINE_CHOICE = 'legal_advice_line';

  /**
   * What a choice button's action starts with: "dropped_call:lewiston".
   */
  public const CHOICE_PREFIX = 'dropped_call:';

  public const REASON_ADVICE_LINE_OPEN = 'advice_line_open_now';
  public const REASON_EMAIL = 'contact_email';
  public const REASON_DROPPED_CALL_ASK = 'dropped_call_ask';
  public const REASON_DROPPED_CALL_ANSWER = 'dropped_call_answer';
  public const REASON_APPLICATION_STATUS = 'application_status';
  public const REASON_APPLICATION_TROUBLE = 'application_form_trouble';
  public const REASON_CHAT_OFF = 'chat_turned_off';
  public const REASON_HOURS = 'our_hours';
  public const REASON_PERSON = 'talk_to_a_person';
  public const REASON_CALL_BACK = 'call_back';
  public const REASON_FOR_SOMEONE_ELSE = 'apply_for_someone_else';

  /**
   * Ways to ask when Idaho Legal Aid Services can be called or visited.
   *
   * Each one is matched against the start of the message, after its opening
   * words ("hi", "and", "do you know"), so that hours in a visitor's own story
   * ("my hours got cut", "my hearing is in 24 hours") are never taken for one.
   */
  private const HOURS_QUESTIONS = [
    // "Hours?", "office hours", "your hours of operation".
    '(what about |how about )?((your|the) )?((office|business|opening|operating|phone|call|calling|working) )?hours( of operation)?( (and|or) .{1,30}| please| today)?$',
    // "What are your hours", "when are your office hours".
    '(what|whats|whatre|when|which) (are |r |is )?(your|the|ur) (\\w+ )?hours\\b',
    // "What hours are you open", "what days can I call".
    '(what|which) (hours|days|times?) (are|r|is|do|can|should) (you|u|i|we|the office|your office)\\b',
    // "When are you open", "how late is the office open".
    '(when|what time|how late|how early|until when|til when) (are|r|is|do|does|will) (you|u|you guys|yall|the office|your office|your offices|legal aid) (\\w+ )?(open|opens|close|closes|closed)\\b',
    // "Are you open on Friday"; not "are you open to taking my case".
    '(are|r|is) (you|u|you guys|yall|(the|your) (\\w+ ){0,2}office|legal aid) (still |even |ever )?(open|closed)\\b(?! to\\b)',
    // "Do you have weekend hours".
    '(do|does) (you|u|you guys|yall|the office|your office|legal aid) (have|keep) (\\w+ )?(weekend|evening|office|saturday|sunday) hours\\b',
    // "When can I call"; "when can I call the police" does not end here.
    '(when|what time) (can|should|could|do) i call( (you|you guys|the office|legal aid|in))?$',
  ];

  /**
   * A visitor who has applied and asks when they will hear.
   */
  public const REQUEST_APPLICATION_STATUS = 'application_status';

  /**
   * A visitor whom the online application will not let through.
   */
  public const REQUEST_APPLICATION_TROUBLE = 'application_form_trouble';

  /**
   * A visitor who wants to talk to a person instead of the chat.
   */
  public const REQUEST_PERSON = 'talk_to_a_person';
  public const REQUEST_CALL_BACK = 'call_back';

  /**
   * A visitor who wants to apply for somebody else.
   */
  public const REQUEST_FOR_SOMEONE_ELSE = 'apply_for_someone_else';

  /**
   * Applications that are somebody else's: benefits, jobs, courts.
   *
   * A message that names one of these is about that application, not about
   * an application for legal help, and is left to ordinary routing.
   */
  private const OTHER_APPLICATIONS = '/\\b(ssi|ssdi|social\\s+security|disability|medicaid|medicare|snap|food\\s*stamps?|ebt|tanf|unemployment|benefits?|section\\s*8|voucher|housing\\s+authority|citizenship|visa|green\\s*card|passport|immigration|job|jobs|position|employment|hired|hiring|resume|internship|career|loan|mortgage|credit|apartment|rental|lease|school|college|license|permit|court|waiver)\\b/i';

  /**
   * Words that say what a visitor wants to talk about.
   */
  private const NAMES_A_PROBLEM = '/\b(?:about|regarding|because|complain\w*|evict\w*|divorce|custody|landlord|rent|debt|benefits?|court|judge|police|kids|children|abus\w*|hurt\w*|suicid\w*|emergency)\b/';

  public const ADVICE_LINE_URL = '/Legal-Advice-Line';
  public const OFFICES_URL = '/contact/offices';
  public const FAQ_URL = '/faq';
  public const APPLY_URL = '/apply-for-help';

  public function __construct(
    protected ?OfficeDirectory $offices,
    protected AdviceLineSchedule $schedule,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Whether a message about the advice line asks when it can be called.
   *
   * "Is the advice line open today?", "what are the hotline hours", "can I
   * call now". Only meaningful once the message is known to be about the
   * advice line.
   */
  public static function asksWhenAdviceLineIsOpen(string $message): bool {
    return preg_match('/\b(open|opens|closed?|closes|hours?|today|tonight|tomorrow|now|when|what\s+time|weekends?|(mon|tues|wednes|thurs|fri|satur|sun)day)\b/i', $message) === 1;
  }

  /**
   * Whether a message names the advice line.
   */
  public static function namesAdviceLine(string $message): bool {
    return preg_match('/\b(advice\s*line|hot\s*line|help\s*line|intake\s*line)\b/i', $message) === 1;
  }

  /**
   * Whether a message asks for the organisation's own hours.
   *
   * Hours of a court, an agency or an employer are somebody else's.
   */
  public static function asksForHours(string $message): bool {
    $text = str_replace(["'", '’'], '', mb_strtolower($message));
    $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    if (str_word_count($text) > 14
      || preg_match('/\b(courts?|courthouse|clerks?|judges?|dmv|food (bank|pantry)|shelters?|clinics?|hospitals?|library|social security|medicaid|housing authority|sheriff|police|cops|landlord|boss|employer|shifts?|store|school)\b/', $text) === 1) {
      return FALSE;
    }

    $text = (string) preg_replace('/^((hi|hello|hey|ok|okay|thanks|thank you|and|so|but|also|please|there|can you tell me|could you tell me|tell me|do you know|i need to know|i want to know) )+/', '', $text);
    return preg_match('/^(' . implode('|', self::HOURS_QUESTIONS) . ')/', $text) === 1;
  }

  /**
   * Whether a question about hours is only about calling.
   *
   * "Hours and phone number" asks for more than that.
   */
  public static function asksAboutCalling(string $message): bool {
    return self::namesAdviceLine($message) || preg_match('/\b((phone|telephone|call|calling)\s+hours|i\s+call)\b/i', $message) === 1;
  }

  /**
   * Whether a message asks for an email address to write to.
   *
   * A report of an email already sent is not a request for the address.
   */
  public static function asksForEmail(string $message): bool {
    if (preg_match('/\be-?mails?\b/i', $message) !== 1) {
      return FALSE;
    }
    return preg_match('/\b(e-?mailed|(i|we)\s+(already\s+)?sent)\b/i', $message) !== 1;
  }

  /**
   * Whether a message says a phone call with the organisation was cut off.
   *
   * This is asked of every message, before it is routed, so it has to be
   * sure. "Cut off" and "disconnected" are also what happens to power, to
   * benefits and to a phone line, and a call that dropped may have been with
   * a landlord. A message that names one of those is left to ordinary
   * routing unless it plainly says the call was with the organisation.
   */
  public static function reportsDroppedCall(string $message): bool {
    $with_us = '(?:you|them|legal\s+aid|ilas|your\s+\w+|the\s+(?:(?:legal\s+)?advice\s+line|hot\s*line|intake\s+line|office|\w+\s+office))';

    // The call itself, optionally with whom it was: "my call got cut off",
    // "my call to your office was dropped", "the line went dead".
    $the_call_dropped = [
      '/\b(?:phone\s*)?call\s+(?:(?:to|with|from)\s+' . $with_us . '\s+)?(?:just\s+|was\s+|got\s+|has\s+been\s+)?(?:cut\s*off|dropped|lost|disconnected)\b/i',
      '/\bthe\s+line\s+(?:just\s+|went\s+|got\s+)?(?:dropped|dead|cut\s*out)\b/i',
      '/\blost\s+(?:the|my)\s+(?:call|connection)\b/i',
    ];
    foreach ($the_call_dropped as $pattern) {
      if (preg_match($pattern, $message) === 1) {
        return TRUE;
      }
    }

    $names_us = preg_match('/\b(?:you|your\s+(?:office|staff|people)|legal\s+aid|ilas|advice\s*line|hot\s*line|intake|receptionist)\b/i', $message) === 1;
    $something_else = preg_match('/\b(?:power|electric\w*|gas|water|utilit\w+|internet|cable|shut\s*-?off|bills?|benefits?|medicaid|snap|food\s*stamps|insurance|service|landlord|collector|court|clerk|judge|police|company|bank|agency|doctor|school|employer|boss|social\s+security|irs)\b/i', $message) === 1;
    if ($something_else && !$names_us) {
      return FALSE;
    }

    if (preg_match('/\b(?:we|i)\s+(?:got|were|was)\s+(?:cut\s*off|disconnected)\b(?!\s+(?:from|of)\b)/i', $message) === 1) {
      return TRUE;
    }
    if (preg_match('/\bdisconnect(?:ed|ion)?\b/i', $message) === 1
      && preg_match('/\b(?:call(?:ed|s|ing)?|phone|line|talking|speaking|on\s+hold)\b/i', $message) === 1) {
      return TRUE;
    }
    return $names_us && preg_match('/\bhung\s*up\b/i', $message) === 1;
  }

  /**
   * Which question about applying for legal help a message asks, if any.
   *
   * Asked of every message before it is routed, so it has to be sure: the
   * message must be about the organisation's own application, and not name
   * a benefit, a job or anything else people apply for.
   *
   * @return string|null
   *   One of the REQUEST_ constants, or NULL.
   */
  public static function applicationRequest(string $message): ?string {
    if (self::asksForPerson($message)) {
      return self::REQUEST_PERSON;
    }
    if (preg_match(self::OTHER_APPLICATIONS, $message) === 1) {
      return NULL;
    }
    if (self::appliesForSomeoneElse($message)) {
      return self::REQUEST_FOR_SOMEONE_ELSE;
    }

    // The online application does not work for them.
    $names_the_form = preg_match('/\\b(online\\s+(application|intake|form)|apply(ing)?\\s+online|application\\s+form|intake\\s+form|your\\s+(application|form|website|site))\\b/i', $message) === 1;
    $says_it_fails = preg_match('/\\b(won\'?t|will\\s+not|wouldn\'?t|doesn\'?t|does\\s+not|didn\'?t|can\'?t|cannot|could\\s*n\'?t|unable|not\\s+(working|loading|letting|accepting)|error|broken|stuck|froze|frozen|crash(ed|es)?|keeps?\\s+(failing|rejecting))\\b/i', $message) === 1;
    if ($names_the_form && $says_it_fails) {
      return self::REQUEST_APPLICATION_TROUBLE;
    }

    // They have applied and ask when they will hear.
    $has_applied = preg_match('/\\b((already|just)\\s+(applied|submitted|filled\\s+(it\\s+)?out|sent\\s+(it\\s+)?in)|applied\\s+(online|already|yesterday|today|last\\s+\\w+|\\w+\\s+(days?|weeks?)\\s+ago|for\\s+(legal\\s+)?help)|submitted\\s+(my|an|the)\\s+application|my\\s+application)\\b/i', $message) === 1;
    $asks_when = preg_match('/\\b(how\\s+long|when\\s+(will|do|does|can|should)|how\\s+soon|status|hear(d)?\\s+(back|anything|from)|(call|contact|get\\s+back\\s+to)\\s+me|still\\s+waiting|waiting|no\\s+one\\s+(has\\s+)?(called|contacted)|nobody\\s+(has\\s+)?(called|contacted)|what\\s+happens\\s+(next|now))\\b/i', $message) === 1;
    if ($has_applied && $asks_when) {
      return self::REQUEST_APPLICATION_STATUS;
    }

    return self::asksForCallBack($message) ? self::REQUEST_CALL_BACK : NULL;
  }

  /**
   * Whether a message asks Idaho Legal Aid Services to call the visitor.
   *
   * As with a request for a person, a message that also says what the problem
   * is gets the page about it, which offers the advice line too.
   */
  protected static function asksForCallBack(string $message): bool {
    $text = trim((string) preg_replace('/[^\p{L}\p{N}\']+/u', ' ', mb_strtolower($message)));
    if (str_word_count($text) > 20 || preg_match(self::NAMES_A_PROBLEM, $text) === 1) {
      return FALSE;
    }
    $us = '(?:someone|somebody|anyone|anybody|you|u|you\s+guys|one\s+of\s+you|an?\s+(?:real\s+)?(?:person|lawyer|attorney)|legal\s+aid)';
    foreach ([
      '/\b(?:can|could|will|would)\s+' . $us . '\s+(?:please\s+|just\s+)?(?:call|phone)\s+me\b/u',
      '/\b(?:want|need|have|get|like)\s+' . $us . '\s+to\s+(?:call|phone)\s+me\b/u',
      '/^(?:(?:hi|hello|please|just)\s+)*(?:call|phone)\s+me(?:\s+(?:back|at|please|today|tonight|tomorrow|now|later|when|asap|after|before|on)\b|$)/u',
      '/\b(?:request|schedule|get|want|need|have|arrange|set\s+up)\s+an?\s+(?:call\s*back|return\s+call)\b(?!\s+from\s+(?:my|his|her|the)\b)/u',
      '/\bdo\s+(?:you|you\s+guys)\s+(?:call|phone)\s+(?:people\s+|us\s+|me\s+)?back\b/u',
    ] as $pattern) {
      if (preg_match($pattern, $text) === 1) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a message asks to talk to a person, and nothing else.
   *
   * A message that also says what the problem is ("can I talk to a real
   * person about my eviction") is left to ordinary routing, which offers the
   * advice line with the page about it. So is one that asks for a lawyer.
   */
  public static function asksForPerson(string $message): bool {
    $text = trim((string) preg_replace('/[^\p{L}\p{N}\']+/u', ' ', mb_strtolower($message)));
    if (str_word_count($text) > 16) {
      return FALSE;
    }
    $a_person = '(?:an?\s+|some\s+)?(?:(?:real|live|actual|human)\s+)*(?:person|human|human being|people|someone|somebody|representative|operator|staff|staff member|agent)';
    $text = (string) preg_replace('/ about (?:my|this|a|an|the|some) (?:legal )?(?:problem|issue|case|situation|question|matter)s?\b/', '', $text);
    if (preg_match(self::NAMES_A_PROBLEM, $text) === 1 || preg_match('/\bwill\b/', $text) === 1) {
      return FALSE;
    }
    return preg_match('/\b(?:talk|speak|chat|talking|speaking)\s+(?:to|with)\s+' . $a_person . '\b(?!\s+(?:who|that|else))/u', $text) === 1
      || preg_match('/^(?:(?:are|r)\s+(?:you|u)|is\s+this|am\s+i\s+(?:talking|speaking|chatting)\s+(?:to|with))\s+' . $a_person . '$/u', $text) === 1
      || preg_match('/^(?:how\s+(?:do|can)\s+i\s+(?:reach|get|contact)|i\s+(?:want|need)|get\s+me|give\s+me|connect\s+me\s+(?:to|with))\s+' . $a_person . '(?:\s+(?:please|now|there))?$/u', $text) === 1;
  }

  /**
   * Whether a message asks how to apply for legal help for somebody else.
   */
  protected static function appliesForSomeoneElse(string $message): bool {
    $someone = '(?:someone\s+else|somebody\s+else|another\s+person|a\s+(?:friend|relative|family\s+member|neighbou?r|client)|(?:my|our)\s+(?:\w+\s+){0,2}(?:mom|mother|dad|father|parents?|grand\w+|brother|sister|son|daughter|aunt|uncle|friend|neighbou?r|husband|wife|partner|cousin|client|in-?laws?|niece|nephew))';
    // An eviction in the family, then "can I apply for them?": the question is
    // the last words, whatever the problem is.
    if (preg_match('/\b(?:can|could|may|do|how)\s+(?:i|we)\s+(?:\w+\s+)?(?:apply|fill\s+(?:it|this)\s+out|sign\s+up|ask\s+for\s+help)\s+(?:\w+\s+)?(?:for|on\s+behalf\s+of)\s+(?:him|her|them|someone\s+else|somebody\s+else)\W*$/i', $message) === 1) {
      return TRUE;
    }
    return preg_match('/\b(?:apply|applying|application|fill\s+(?:it\s+|this\s+)?out|sign\s+up|ask\s+for\s+help|get\s+(?:legal\s+)?help)\b.{0,30}\b(?:on\s+behalf\s+of|for|in\s+place\s+of)\s+' . $someone . '\b/i', $message) === 1
      && preg_match('/\b(?:can|could|may|how|do|does|is\s+it|am\s+i|allowed|possible|want|need|trying)\b/i', $message) === 1
      && preg_match('/\b(?:guardian\w*|conservator\w*|custody|divorce|protection\s+order|restraining|evict\w*|lawsuit|power\s+of\s+attorney|poa|adopt\w*)\b/i', $message) !== 1;
  }

  /**
   * The choice a clicked button stands for, if it is one of these choices.
   *
   * @return string|null
   *   An office slug or ADVICE_LINE_CHOICE; NULL for any other button.
   */
  public static function choiceFromButtonId(string $button_id): ?string {
    if (!str_starts_with($button_id, self::CHOICE_PREFIX)) {
      return NULL;
    }
    $choice = substr($button_id, strlen(self::CHOICE_PREFIX));
    return preg_match('/^[a-z0-9_]{1,64}$/', $choice) === 1 ? $choice : NULL;
  }

  /**
   * Answers "Is the advice line open today?".
   *
   * @return array{message: string, state: string, source_url: string}
   *   The message, the schedule state it was written for, and its page.
   */
  public function adviceLineOpenNow(\DateTimeInterface $now): array {
    $status = $this->schedule->statusAt($now);
    $args = [
      '@opens' => AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::TIMEZONE),
      '@opens_pacific' => AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::PACIFIC_TIMEZONE),
      '@closes' => AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::TIMEZONE),
      '@closes_pacific' => AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::PACIFIC_TIMEZONE),
      '@phone' => $this->adviceLinePhone(),
      '@day' => $this->dayName((int) $status['opens']->format('N')),
      '@hours' => $this->adviceLineHours(),
    ];

    // A clock time ends in a full stop ("1:30 p.m."), which also ends the
    // sentence it closes: "until @closes Call" is not a typing mistake.
    $message = match ($status['state']) {
      AdviceLineSchedule::STATE_OPEN => $this->t('Yes, the Legal Advice Line is open right now. It takes calls until @closes Mountain time (@closes_pacific Pacific). Call @phone. The line is closed on holidays.', $args),
      AdviceLineSchedule::STATE_OPENS_TODAY => $this->t('The Legal Advice Line opens today at @opens Mountain time (@opens_pacific Pacific) and takes calls until @closes Call @phone. The line is closed on holidays.', $args),
      default => $this->t('The Legal Advice Line is closed right now. It next opens @day at @opens Mountain time (@opens_pacific Pacific). Its hours are @hours. You can apply online at any time.', $args),
    };

    return [
      'message' => self::plain($message),
      'state' => $status['state'],
      'source_url' => self::ADVICE_LINE_URL,
    ];
  }

  /**
   * Says how to reach the advice line at this moment.
   *
   * Wording not yet approved by the site lead (January 2027).
   */
  public function callNow(\DateTimeInterface $now): string {
    $status = $this->schedule->statusAt($now);
    $args = [
      '@opens' => AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::TIMEZONE),
      '@opens_pacific' => AdviceLineSchedule::clock($status['opens'], AdviceLineSchedule::PACIFIC_TIMEZONE),
      '@closes' => AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::TIMEZONE),
      '@closes_pacific' => AdviceLineSchedule::clock($status['closes'], AdviceLineSchedule::PACIFIC_TIMEZONE),
      '@phone' => $this->adviceLinePhone(),
      '@day' => $this->dayName((int) $status['opens']->format('N')),
    ];

    return self::plain(match ($status['state']) {
      AdviceLineSchedule::STATE_OPEN => $this->t('Call the Legal Advice Line now at @phone. It takes calls until @closes Mountain time (@closes_pacific Pacific), except on holidays. You can also apply online.', $args),
      AdviceLineSchedule::STATE_OPENS_TODAY => $this->t('The Legal Advice Line opens today at @opens Mountain time (@opens_pacific Pacific), except on holidays. Call @phone when it opens, or apply online now.', $args),
      default => $this->t('The Legal Advice Line is closed right now. It next opens @day at @opens Mountain time (@opens_pacific Pacific), except on holidays. The number is @phone. You can apply online now.', $args),
    });
  }

  /**
   * Answers "I need to talk to a person".
   *
   * Wording not yet approved by the site lead (January 2027).
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function person(\DateTimeInterface $now): array {
    $email = $this->contactEmail();
    return [
      'message' => implode("\n\n", [
        self::plain($this->t('I am an automated assistant, so you will need to call or write to reach a person.')),
        $this->callNow($now),
        self::plain($email === ''
          ? $this->t('You can also contact the office nearest you.')
          : $this->t('You can also contact the office nearest you, or email @email.', ['@email' => $email])),
      ]),
      'source_url' => self::ADVICE_LINE_URL,
    ];
  }

  /**
   * Answers "Can someone call me back?".
   *
   * That staff call back when all of them are busy is what the Legal Advice
   * Line page says. Wording not yet approved by the site lead (January 2027).
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function callBack(\DateTimeInterface $now): array {
    return [
      'message' => implode("\n\n", [
        self::plain($this->t("I can't set up a call from this chat.")),
        self::plain($this->t('When you call the Legal Advice Line, staff try to take your call right away. If they are all busy, someone will call you back. Have a number ready where they can reach you.')),
        $this->callNow($now),
      ]),
      'source_url' => self::ADVICE_LINE_URL,
    ];
  }

  /**
   * Answers "Can I apply on behalf of my elderly mother?".
   *
   * The site does not say how this works, so the reply does not either.
   * Wording not yet approved by the site lead (January 2027).
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function forSomeoneElse(): array {
    return [
      'message' => self::plain($this->t('Our website does not say how to apply for someone else, so please ask us. Call the Legal Advice Line at @phone (@hours) and say who you are calling for.', [
        '@phone' => $this->adviceLinePhone(),
        '@hours' => $this->adviceLineHours(),
      ])),
      'source_url' => self::ADVICE_LINE_URL,
    ];
  }

  /**
   * Answers "What are your hours?".
   *
   * The advice line and the offices keep different hours, and so does each
   * office, so the reply gives the line's hours and points to the offices.
   *
   * @param bool $calls_only
   *   TRUE when the question is only about calling.
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function hours(bool $calls_only = FALSE): array {
    $message = self::plain($this->t('The Legal Advice Line takes calls @hours. Call @phone. The line is closed on holidays.', [
      '@hours' => $this->adviceLineHours(),
      '@phone' => $this->adviceLinePhone(),
    ]));
    if ($calls_only) {
      return ['message' => $message, 'source_url' => self::ADVICE_LINE_URL];
    }

    return [
      'message' => $message . "\n\n" . self::plain($this->t('Each office has its own hours. You can find them on the page of the office.')),
      'source_url' => self::OFFICES_URL,
    ];
  }

  /**
   * Answers "Is there an email address where I can send questions?".
   *
   * @return array{message: string, email: string, source_url: string}|null
   *   NULL when no office page carries a contact address: the assistant then
   *   keeps its general offices reply instead of naming an address.
   */
  public function email(): ?array {
    $email = $this->contactEmail();
    if ($email === '') {
      return NULL;
    }

    $paragraphs = [
      self::plain($this->t('Yes. You can email Idaho Legal Aid Services at @email.', ['@email' => $email])),
      self::plain($this->t('An email is not an application for legal help. To ask for help, apply online or call the Legal Advice Line at @phone (@hours).', [
        '@phone' => $this->adviceLinePhone(),
        '@hours' => $this->adviceLineHours(),
      ])),
    ];

    return [
      'message' => implode("\n\n", $paragraphs),
      'email' => $email,
      'source_url' => self::OFFICES_URL,
    ];
  }

  /**
   * Answers a dropped call, first step: asks which office was called.
   *
   * @return array{message: string, choices: array<int, array{id: string, label: string}>, source_url: string}|null
   *   The question, one choice for each office with a published number plus
   *   the Legal Advice Line, and the offices page. NULL when no office can
   *   be offered: there is then nothing to choose between.
   */
  public function droppedCallAsk(): ?array {
    $choices = [];
    foreach ($this->offices?->all() ?? [] as $slug => $office) {
      if (!empty($office['poisoned']) || ($office['phone'] ?? '') === '') {
        continue;
      }
      $choices[] = ['id' => (string) $slug, 'label' => (string) $office['name']];
    }
    if ($choices === []) {
      return NULL;
    }
    $choices[] = ['id' => self::ADVICE_LINE_CHOICE, 'label' => self::plain($this->t('Legal Advice Line'))];

    return [
      'message' => self::plain($this->t('Sorry your call was cut off. Which office did you call?')),
      'choices' => $choices,
      'source_url' => self::OFFICES_URL,
    ];
  }

  /**
   * Second step after a dropped call: the number to call again.
   *
   * @param string $choice
   *   An office slug from OfficeDirectory, or ADVICE_LINE_CHOICE.
   *
   * @return array{message: string, phone: string, source_url: string}|null
   *   NULL when the choice is not an office with a published number.
   */
  public function droppedCallAnswer(string $choice): ?array {
    $no_call_back = self::plain($this->t('This chat cannot arrange a call back.'));

    if ($choice === self::ADVICE_LINE_CHOICE) {
      $phone = $this->adviceLinePhone();
      return [
        'message' => implode(' ', [
          self::plain($this->t('Please call the Legal Advice Line again at @phone.', ['@phone' => $phone])),
          self::plain($this->t('Its hours are @hours.', ['@hours' => $this->adviceLineHours()])),
          $no_call_back,
        ]),
        'phone' => $phone,
        'source_url' => self::ADVICE_LINE_URL,
      ];
    }

    $office = $this->offices?->get($choice);
    if ($office === NULL || !empty($office['poisoned']) || ($office['phone'] ?? '') === '') {
      return NULL;
    }

    $phone = self::displayPhone((string) $office['phone']);
    $sentences = [
      self::plain($this->t('Please call the @office office again at @phone.', [
        '@office' => $office['name'],
        '@phone' => $phone,
      ])),
    ];
    $hours = rtrim(trim((string) ($office['hours'] ?? '')), '.');
    if ($hours !== '') {
      // Office pages hold either a list of days and times or a full sentence
      // (an office closed to visitors, for example). Only the first reads
      // correctly after "Its hours are".
      $sentences[] = preg_match('/^(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/i', $hours) === 1
        ? self::plain($this->t('Its hours are @hours.', ['@hours' => $hours]))
        : $hours . '.';
    }
    $sentences[] = $no_call_back;

    return [
      'message' => implode(' ', $sentences),
      'phone' => $phone,
      'source_url' => (string) ($office['url'] ?? self::OFFICES_URL),
    ];
  }

  /**
   * Answers "I already applied. How long until someone calls me?".
   *
   * The site says an intake specialist makes contact once the application
   * has been reviewed and gives no waiting time, so this gives none.
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function applicationStatus(): array {
    $paragraphs = [
      self::plain($this->t('Thank you for applying. Once your application has been reviewed, an intake specialist will contact you. This chat cannot see your application or say how long that will take.')),
      self::plain($this->t('If your problem is urgent, or you want to check on your application, call the Legal Advice Line at @phone (@hours).', [
        '@phone' => $this->adviceLinePhone(),
        '@hours' => $this->adviceLineHours(),
      ])),
    ];

    return [
      'message' => implode("\n\n", $paragraphs),
      'source_url' => self::APPLY_URL,
    ];
  }

  /**
   * Answers "The online application will not let me pick my county".
   *
   * @return array{message: string, source_url: string}
   *   The message and the page it rests on.
   */
  public function applicationTrouble(): array {
    [$first, $last] = AdviceLineSchedule::dayRange();
    $zone = new \DateTimeZone(AdviceLineSchedule::TIMEZONE);
    $opens = new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::OPENS, $zone);
    $closes = new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::CLOSES, $zone);

    $paragraphs = [
      self::plain($this->t('Sorry the online application is giving you trouble. You can apply by phone instead: call @phone, @first to @last, @opens to @closes Mountain time, or visit your local office.', [
        '@phone' => $this->adviceLinePhone(),
        '@first' => $this->dayName($first),
        '@last' => $this->dayName($last),
        '@opens' => AdviceLineSchedule::clock($opens, AdviceLineSchedule::TIMEZONE),
        '@closes' => AdviceLineSchedule::clock($closes, AdviceLineSchedule::TIMEZONE),
      ])),
      self::plain($this->t('Please tell the person you speak to which county you could not pick, so we can fix the form.')),
    ];

    return [
      'message' => implode("\n\n", $paragraphs),
      'source_url' => self::APPLY_URL,
    ];
  }

  /**
   * Answers "Do I qualify?".
   *
   * States the rule the FAQ gives and never tells a visitor that they do or
   * do not qualify: that is decided when they apply.
   *
   * @return array{message: string, source_url: string}
   *   The message and the FAQ page it rests on.
   */
  public function eligibility(): array {
    $paragraphs = [
      self::plain($this->t("I can't tell you from this chat whether you qualify. That is decided when you apply.")),
      self::plain($this->t('In general, Idaho Legal Aid Services helps people whose household income is at or below 125% of the federal poverty level. That limit depends on how many people live in your household. Your assets, the type of legal problem and our priorities also count, so not everyone under the income limit gets help.')),
      self::plain($this->t('Applying is free. Apply online, or call the Legal Advice Line at @phone.', ['@phone' => $this->adviceLinePhone()])),
    ];

    return [
      'message' => implode("\n\n", $paragraphs),
      'source_url' => self::FAQ_URL,
    ];
  }

  /**
   * The contact address the office pages share.
   *
   * Offices may in time list different addresses; the one most of them carry
   * is the organisation's general address.
   */
  public function contactEmail(): string {
    $counts = [];
    foreach ($this->offices?->all() ?? [] as $office) {
      $email = mb_strtolower(trim((string) ($office['email'] ?? '')));
      if ($email !== '' && empty($office['poisoned'])) {
        $counts[$email] = ($counts[$email] ?? 0) + 1;
      }
    }
    if ($counts === []) {
      return '';
    }
    arsort($counts);
    return (string) array_key_first($counts);
  }

  /**
   * The one reply given while the chat is turned off (AssistantSwitch).
   *
   * It is the same for every message, because the message is not read. That
   * is why it always names the emergency numbers. Wording approved by the
   * site lead on 24 December 2026.
   *
   * @param array $urls
   *   The site's canonical URLs.
   *
   * @return array{message: string, links: array<int, array{label: string, url: string, type: string}>}
   *   The message and the buttons under it.
   */
  public function chatOff(array $urls): array {
    $paragraphs = [
      self::plain($this->t('The chat is turned off right now, so I can\'t answer questions.')),
      self::plain($this->t('If you are in danger, call 911. If you are thinking about suicide, call or text 988.')),
      self::plain($this->t('For legal help, call the Legal Advice Line at @phone (@hours), or apply online at any time.', [
        '@phone' => $this->adviceLinePhone(),
        '@hours' => $this->adviceLineHours(),
      ])),
    ];

    return [
      'message' => implode("\n\n", $paragraphs),
      'links' => [
        [
          'label' => self::plain($this->t('Call @phone', ['@phone' => self::displayPhone($this->adviceLinePhone())])),
          'url' => 'tel:' . $this->adviceLinePhone(),
          'type' => 'hotline',
        ],
        [
          'label' => self::plain($this->t('Apply for Help')),
          'url' => (string) ($urls['apply'] ?? self::APPLY_URL),
          'type' => 'apply',
        ],
        [
          'label' => self::plain($this->t('Find an Office')),
          'url' => (string) ($urls['offices'] ?? self::OFFICES_URL),
          'type' => 'offices',
        ],
      ],
    ];
  }

  /**
   * The advice line's number, written 208-746-7541.
   */
  public function adviceLinePhone(): string {
    $digits = preg_replace('/\D+/', '', (string) ResponseGrounder::OFFICIAL_CONTACTS['hotline']['number']) ?? '';
    return sprintf('%s-%s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 4));
  }

  /**
   * The advice line's hours in words.
   */
  public function adviceLineHours(): string {
    [$first, $last] = AdviceLineSchedule::dayRange();
    $zone = new \DateTimeZone(AdviceLineSchedule::TIMEZONE);
    // Any date serves: only the clock times are read from it.
    $opens = new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::OPENS, $zone);
    $closes = new \DateTimeImmutable('2026-01-05 ' . AdviceLineSchedule::CLOSES, $zone);

    return self::plain($this->t('@first to @last, @opens to @closes Mountain time', [
      '@first' => $this->dayName($first),
      '@last' => $this->dayName($last),
      '@opens' => AdviceLineSchedule::clock($opens, AdviceLineSchedule::TIMEZONE),
      '@closes' => AdviceLineSchedule::clock($closes, AdviceLineSchedule::TIMEZONE),
    ]));
  }

  /**
   * Writes a directory number (208-413-9437) as (208) 413-9437.
   */
  public static function displayPhone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) !== 10) {
      return $phone;
    }
    return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 4));
  }

  /**
   * Returns a translated sentence as plain text.
   *
   * Placeholder values are escaped for HTML by t() ("Coeur d&#039;Alene"),
   * and the assistant's messages are written to the page as text, not as
   * HTML, so a visitor would see the entity itself.
   */
  protected static function plain(\Stringable|string $markup): string {
    return Html::decodeEntities((string) $markup);
  }

  /**
   * The name of an ISO-8601 weekday (1 = Monday).
   */
  protected function dayName(int $day): string {
    return self::plain(match ($day) {
      1 => $this->t('Monday'),
      2 => $this->t('Tuesday'),
      3 => $this->t('Wednesday'),
      4 => $this->t('Thursday'),
      5 => $this->t('Friday'),
      6 => $this->t('Saturday'),
      default => $this->t('Sunday'),
    });
  }

}
