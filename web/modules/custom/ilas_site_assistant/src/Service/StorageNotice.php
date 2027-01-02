<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * What a visitor is told before the first message about what is stored.
 *
 * The site lead approved this wording on 16 December 2026:
 *
 * "Aila is an automated assistant, not a person. It gives general
 * information, not legal advice. Please do not type personal details such as
 * your name, address, phone number or case number. What you type and Aila's
 * replies are stored for 30 days after your last message. A question Aila
 * could not answer may be kept longer, without personal details, until staff
 * have reviewed it. Read our privacy policy:
 * https://idaholegalaid.org/privacy-policy"
 *
 * Its first two sentences are the line above the chat (the setting
 * `disclaimer_text`, always visible). The rest is shown at the top of each
 * conversation and comes from here.
 *
 * In the small pop-up chat the whole notice filled most of the chat area and
 * pushed the greeting out of view. The site lead decided on 16 December 2026
 * that the pop-up shows the sentence about personal details and a "What is
 * stored?" control that opens the remaining sentences and the privacy
 * policy's address; the full assistant page always shows all of it.
 *
 * The sentences about the Exit and Clear chat buttons came with those buttons
 * in January 2027 and are not part of the wording above. They stand between
 * what is stored and the privacy policy's address.
 */
final class StorageNotice {

  use StringTranslationTrait;

  /**
   * How long conversation text is kept after the last message.
   *
   * The governance module does the keeping and the deleting; its
   * ConversationRetentionKernelTest fails if the two numbers part ways.
   */
  public const RETENTION_DAYS = 30;

  /**
   * The line above the chat: what Aila is.
   */
  public const BANNER = 'Aila is an automated assistant, not a person. It gives general information, not legal advice.';

  /**
   * The site's privacy policy page.
   */
  public const PRIVACY_POLICY_PATH = '/privacy-policy';

  public function __construct(TranslationInterface $string_translation) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * The sentence every visitor sees before typing: no personal details.
   */
  public function lead(): string {
    return PlainReplyText::decode($this->t('Please do not type personal details such as your name, address, phone number or case number.'));
  }

  /**
   * The sentences about what is stored and for how long.
   */
  public function more(): string {
    return PlainReplyText::decode($this->t("What you type and Aila's replies are stored for @days days after your last message. A question Aila could not answer may be kept longer, without personal details, until staff have reviewed it.", [
      '@days' => self::RETENTION_DAYS,
    ]));
  }

  /**
   * The sentences about the Exit and Clear chat buttons.
   *
   * They say what the buttons cannot do as well: someone who shares a device
   * must not think that either one hides the visit.
   */
  public function controls(): string {
    return PlainReplyText::decode($this->t('The Exit and Clear chat buttons remove the chat from this browser tab. They do not erase your browser history or our stored copy.'));
  }

  /**
   * The words on the control that opens the rest of the notice in the pop-up.
   */
  public function moreLabel(): string {
    return PlainReplyText::decode($this->t('What is stored?'));
  }

  /**
   * The words before the privacy policy's address.
   */
  public function privacyLabel(): string {
    return PlainReplyText::decode($this->t('Read our privacy policy:'));
  }

  /**
   * The notice as the widget receives it.
   *
   * @return array{lead: string, more: string, controls: string, moreLabel: string, privacyLabel: string, privacyPath: string}
   *   The widget writes the page's full address after the label, as a link.
   */
  public function toSettings(): array {
    return [
      'lead' => $this->lead(),
      'more' => $this->more(),
      'controls' => $this->controls(),
      'moreLabel' => $this->moreLabel(),
      'privacyLabel' => $this->privacyLabel(),
      'privacyPath' => self::PRIVACY_POLICY_PATH,
    ];
  }

}
