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
 * 16 December 2026. Facts come from the site itself: advice line hours from
 * AdviceLineSchedule, office numbers, hours and the contact address from the
 * office pages (OfficeDirectory), the eligibility rule from the FAQ item
 * "What are Idaho Legal Aid Services' eligibility requirements?".
 *
 * Each method returns the message and the page it rests on. Buttons and
 * links are added where the reply is assembled.
 */
class ContactReplyBuilder {

  use StringTranslationTrait;

  /**
   * The choice offered beside the offices after a dropped call.
   */
  public const ADVICE_LINE_CHOICE = 'legal_advice_line';

  public const ADVICE_LINE_URL = '/Legal-Advice-Line';
  public const OFFICES_URL = '/contact/offices';
  public const FAQ_URL = '/faq';

  public function __construct(
    protected OfficeDirectory $offices,
    protected AdviceLineSchedule $schedule,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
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
   * @return array{message: string, choices: array<int, array{id: string, label: string}>, source_url: string}
   *   The question, one choice for each office with a published number plus
   *   the Legal Advice Line, and the offices page.
   */
  public function droppedCallAsk(): array {
    $choices = [];
    foreach ($this->offices->all() as $slug => $office) {
      if (!empty($office['poisoned']) || ($office['phone'] ?? '') === '') {
        continue;
      }
      $choices[] = ['id' => (string) $slug, 'label' => (string) $office['name']];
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

    $office = $this->offices->get($choice);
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
    foreach ($this->offices->all() as $office) {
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
