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
 * `disclaimer_text`, always visible). The rest is shown once, at the top of
 * each conversation, and comes from here.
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
   * The sentences about personal details and storage.
   */
  public function text(): string {
    return PlainReplyText::decode($this->t("Please do not type personal details such as your name, address, phone number or case number. What you type and Aila's replies are stored for @days days after your last message. A question Aila could not answer may be kept longer, without personal details, until staff have reviewed it.", [
      '@days' => self::RETENTION_DAYS,
    ]));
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
   * @return array{text: string, privacyLabel: string, privacyPath: string}
   *   The widget writes the page's full address after the label, as a link.
   */
  public function toSettings(): array {
    return [
      'text' => $this->text(),
      'privacyLabel' => $this->privacyLabel(),
      'privacyPath' => self::PRIVACY_POLICY_PATH,
    ];
  }

}
