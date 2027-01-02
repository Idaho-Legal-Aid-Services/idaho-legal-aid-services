<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Replies to a visitor's situation rather than to the topic they name.
 *
 * A court date tomorrow, a case in two states, three problems at once: each
 * of these used to be answered with the page of whichever topic was matched.
 *
 * The replies say what is usually true and what depends on the facts. They
 * name no number of days, promise no lawyer and never say how a case will
 * end. They always give a way to reach a person, worded for whether the
 * Legal Advice Line is open at that moment.
 */
class SituationReplyBuilder {

  use StringTranslationTrait;

  public const SEVERAL_PROBLEMS = 'several_problems';

  public const TRIBAL_URL = '/tribal-rights-advocacy';
  public const COURT_HELP_URL = 'https://courtselfhelp.idaho.gov/';
  public const LAWS_URL = 'https://legislature.idaho.gov/statutesrules/';
  public const LAWHELP_URL = 'https://www.lawhelp.org/';

  public function __construct(
    protected ContactReplyBuilder $contact,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Reads which situation, other than a date, a message describes.
   *
   * @param string $message
   *   The message, folded for matching.
   *
   * @return string|null
   *   OtherJurisdiction::MORE_THAN_ONE_STATE, OtherJurisdiction::RESERVATION,
   *   self::SEVERAL_PROBLEMS, or NULL for an ordinary question.
   */
  public static function read(string $message): ?string {
    // Several problems first: that reply names all of them, and the one in
    // another state is then asked about on its own.
    if (SeveralProblems::read($message) !== NULL) {
      return self::SEVERAL_PROBLEMS;
    }
    $place = OtherJurisdiction::read($message)['kind'] ?? NULL;
    return $place === OtherJurisdiction::ELSEWHERE ? NULL : $place;
  }

  /**
   * Answers a message about a date that must not be missed.
   *
   * @param string $kind
   *   One of the TimePressure constants.
   * @param \DateTimeInterface $now
   *   The moment the reply is written for.
   * @param string $message
   *   The visitor's message, folded: a second problem in it is named too.
   */
  public function timePressure(string $kind, \DateTimeInterface $now, string $message = ''): string {
    $paragraphs = match ($kind) {
      TimePressure::ORDERED_OUT => [
        $this->t("There may be very little time. I can't tell you when the sheriff will come or whether the eviction can be stopped. That depends on your case."),
        $this->t("Read the judge's order for a move-out date. If you do not have a copy, ask the court clerk for one."),
      ],
      TimePressure::MISSED_COURT => [
        $this->t('Call the court clerk right away. Ask what happened in your case and whether there is a new court date.'),
        $this->t('A judge can sometimes look at a case again after a missed court date. That depends on the case and on how soon you act.'),
      ],
      TimePressure::COURT_SOON => [
        $this->t('Go to court on your court date, even if you do not have a lawyer. If you are not there, the judge can decide without you.'),
        $this->t('Bring every paper you have about the case. If something will keep you from getting there, call the court clerk before the hearing.'),
      ],
      TimePressure::MISSED_DEADLINE => [
        $this->t('Act right away, even though the deadline has passed. Ask the court or agency that set it whether it can still accept your papers. Sometimes it can. That depends on the reason and on how late they are.'),
      ],
      TimePressure::SERVED => [
        $this->t('Court papers usually give you a set time to answer. If you do not answer in time, the court can decide without you.'),
        $this->t('Look on the papers for the date or the number of days, and do not put it off.'),
      ],
      default => [
        $this->t('Do not let the deadline pass. Send or file what the notice or letter asks for before then. Keep a copy, and proof of the day you sent it.'),
      ],
    };

    $paragraphs[] = $this->contact->callNow($now);

    $others = $this->otherProblems($message);
    if ($others !== []) {
      $paragraphs[] = $this->t('You also told me about @problems. Tell the person you speak to about that too.', [
        '@problems' => $this->joined($others),
      ]);
    }
    $place = OtherJurisdiction::read($message)['kind'] ?? NULL;
    if ($place === OtherJurisdiction::ELSEWHERE || $place === OtherJurisdiction::MORE_THAN_ONE_STATE) {
      $paragraphs[] = $this->t('If the case is in another state, LawHelp.org can point you to legal aid there.');
    }
    $paragraphs[] = $this->t('Calling us or applying does not change your court date or your deadline.');

    return self::text($paragraphs);
  }

  /**
   * Names the other problems in a message that got an urgent reply.
   *
   * It follows the urgent reply, whose own words are left as they are.
   *
   * @return string
   *   One sentence pair, or '' when the message is about one thing.
   */
  public function alsoMentioned(string $message): string {
    if (SeveralProblems::read($message) === NULL) {
      return '';
    }
    $others = $this->otherProblems($message);
    return $others === [] ? '' : self::plain($this->t('You also told me about @problems. Tell the person you speak to about that too.', [
      '@problems' => $this->joined($others),
    ]));
  }

  /**
   * Answers a matter that Idaho and another state may both be part of.
   */
  public function moreThanOneState(): string {
    return self::text([
      $this->t("More than one state may be involved here. Which state's court and laws apply depends on the facts, so it is worth asking a lawyer before you file anything."),
      $this->t('If you live in Idaho or have a case here, you can ask us. Call the Legal Advice Line at @phone (@hours) or apply online.', $this->contactDetails()),
      $this->t('For a case in another state, LawHelp.org can point you to legal aid there.'),
    ]);
  }

  /**
   * Answers a matter that arises on a reservation.
   */
  public function reservation(): string {
    return self::text([
      $this->t("On a reservation, tribal, state or federal law may apply. Which one depends on the facts, so I can't tell you from this chat."),
      $this->t('Idaho Legal Aid Services has a page about tribal rights and advocacy. You can also ask us: call the Legal Advice Line at @phone (@hours) or apply online.', $this->contactDetails()),
    ]);
  }

  /**
   * Answers a message that describes several problems.
   *
   * @param array{listed: bool, problems: array<string, string>} $read
   *   What SeveralProblems found.
   */
  public function several(array $read): string {
    if ($read['listed']) {
      return self::text([
        $this->t("Let's take your questions one at a time. Which one do you want to start with?"),
      ]);
    }

    $names = array_keys($read['problems']);
    $paragraphs = [
      $this->t('You told me about more than one problem: @problems.', ['@problems' => $this->joined($names)]),
    ];
    $first = match ($names[0] ?? '') {
      'eviction' => $this->t('Start with the eviction. A notice usually gives you only a few days.'),
      'lawsuit' => $this->t('Start with the lawsuit. Court papers usually give you a set time to answer. If you do not answer in time, the court can decide without you.'),
      default => NULL,
    };
    if ($first !== NULL) {
      $paragraphs[] = $first;
    }
    if (array_intersect(['deed', 'unknown_loan'], $names) !== []) {
      $paragraphs[] = $this->t('Do not sign anything or add anyone to a deed until you have talked to a lawyer.');
    }
    $paragraphs[] = $this->t('Choose one below and we can go through them one at a time.');
    $paragraphs[] = $this->t('When you call the Legal Advice Line at @phone (@hours) or apply online, tell us about all of them.', $this->contactDetails());

    return self::text($paragraphs);
  }

  /**
   * Says that a form, law or phone line asked for by name was not found.
   *
   * It goes in front of the reply the message gets anyway. It does not say
   * that the thing does not exist: only that this website does not name it.
   *
   * @param array{kind: string, name: string, words: string[]} $source
   *   What NamedSourceLookup::missing() returned.
   */
  public function missingSource(array $source): string {
    $name = ['@name' => $source['name']];
    return self::text([
      match ($source['kind']) {
        NamedSource::FORM => $this->t('I could not find “@name” on this website. Check the number with the person who told you about it. The Idaho courts keep their own forms at courtselfhelp.idaho.gov.', $name),
        NamedSource::LINE => $this->t('I could not find “@name” on this website.', $name),
        NamedSource::SECTION => $this->t("I could not find “@name” on this website, so I can't tell you what it says or whether it applies to you. Check the number. Idaho's laws are at legislature.idaho.gov.", $name),
        default => $this->t("I could not find “@name” on this website, so I can't tell you what it says or whether it applies to you. It may be a federal law, or go by another name. Idaho's laws are at legislature.idaho.gov.", $name),
      },
    ]);
  }

  /**
   * Introduces the nearest page after saying that something was not found.
   */
  public function otherPage(): string {
    return self::text([$this->t('This page may help instead:')]);
  }

  /**
   * Reminds a visitor with court papers that they carry a date.
   *
   * It goes in front of the reply about the topic of the papers.
   */
  public function courtPapers(): string {
    return self::text([
      $this->t('Look on your court papers for the date or the number of days you have to answer. If you do not answer in time, the court can decide without you.'),
    ]);
  }

  /**
   * Answers "What happens if I miss my court date?".
   *
   * It goes in front of the pages found for the question.
   */
  public function missingCourt(): string {
    return self::text([
      $this->t('Go to court on your court date, even if you do not have a lawyer. If you are not there, the judge can decide without you.'),
      $this->t('If something will keep you from getting there, call the court clerk before the hearing.'),
    ]);
  }

  /**
   * The problems in a message that are not the one with the date.
   *
   * @return string[]
   *   Names of SeveralProblems.
   */
  protected function otherProblems(string $message): array {
    $found = SeveralProblems::all($message);
    // The date is the eviction's, or the lawsuit's: that is the first
    // problem, and how late the rent is belongs to it.
    array_shift($found);
    return array_values(array_diff($found, ['rent', 'garnishment', 'job']));
  }

  /**
   * Names problems in a sentence: "the eviction, your car and your job".
   *
   * @param string[] $problems
   *   Names of SeveralProblems.
   */
  protected function joined(array $problems): string {
    $labels = array_values(array_unique(array_map(fn(string $problem): string => self::plain(match ($problem) {
      'eviction' => $this->t('the eviction'),
      'lawsuit' => $this->t('the lawsuit'),
      'garnishment' => $this->t('money being taken from your pay'),
      'losing_children' => $this->t('your children'),
      'rent' => $this->t('your rent'),
      'foreclosure' => $this->t('your mortgage'),
      'home_sold' => $this->t('your home being sold'),
      'repairs' => $this->t('repairs to your home'),
      'job' => $this->t('your job'),
      'wages' => $this->t('pay you are owed'),
      'repossession' => $this->t('your car'),
      'divorce' => $this->t('your divorce'),
      'child_support' => $this->t('child support'),
      'debts_in_my_name' => $this->t('debts in your name'),
      'unknown_loan' => $this->t('a loan you do not know about'),
      'deed' => $this->t('the deed to your home'),
      default => $this->t('your benefits'),
    }), $problems)));

    $last = array_pop($labels);
    return $labels === [] ? (string) $last : self::plain($this->t('@first and @last', [
      '@first' => implode(', ', $labels),
      '@last' => $last,
    ]));
  }

  /**
   * The advice line's number and hours, as placeholders.
   */
  protected function contactDetails(): array {
    return ['@phone' => $this->contact->adviceLinePhone(), '@hours' => $this->contact->adviceLineHours()];
  }

  /**
   * Puts paragraphs together as plain text.
   */
  protected static function text(array $paragraphs): string {
    return implode("\n\n", array_map(self::plain(...), $paragraphs));
  }

  /**
   * Returns a translated sentence without the escaping t() adds for HTML.
   */
  protected static function plain(\Stringable|string $markup): string {
    return Html::decodeEntities((string) $markup);
  }

}
