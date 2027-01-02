<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\StorageNotice;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The notice before the first message reads as the site lead approved it.
 */
#[Group('ilas_site_assistant')]
final class StorageNoticeTest extends TestCase {

  /**
   * The approved wording, 16 December 2026.
   */
  private const APPROVED = "Aila is an automated assistant, not a person. It gives general information, not legal advice. "
    . "Please do not type personal details such as your name, address, phone number or case number. "
    . "What you type and Aila's replies are stored for 30 days after your last message. "
    . "A question Aila could not answer may be kept longer, without personal details, until staff have reviewed it. "
    . "Read our privacy policy: https://idaholegalaid.org/privacy-policy";

  /**
   * The line above the chat and the notice below it make the approved text.
   */
  public function testWording(): void {
    $notice = (new StorageNotice($this->translation()))->toSettings();

    // The widget writes the page's own address after the label; on the live
    // site that is the address in the approved wording.
    $shown = StorageNotice::BANNER . ' ' . $notice['lead'] . ' ' . $notice['more'] . ' ' . $notice['privacyLabel'] . ' https://idaholegalaid.org' . $notice['privacyPath'];

    $this->assertSame(self::APPROVED, $shown);
    $this->assertStringNotContainsString('&#039;', $notice['more'], "The apostrophe in \"Aila's\" is not an HTML entity.");
    // The sentence the pop-up always shows is the one about personal details.
    $this->assertSame('Please do not type personal details such as your name, address, phone number or case number.', $notice['lead']);
    $this->assertSame('What is stored?', $notice['moreLabel']);
    $this->assertSame(30, StorageNotice::RETENTION_DAYS);
  }

  /**
   * The sentences about the buttons promise no more than the buttons do.
   *
   * Exit and Clear chat empty this browser tab. They reach neither the
   * browser's history nor the text the site keeps for RETENTION_DAYS.
   */
  public function testControlsWording(): void {
    $notice = (new StorageNotice($this->translation()))->toSettings();

    $this->assertSame('The Exit and Clear chat buttons remove the chat from this browser tab. They do not erase your browser history or our stored copy.', $notice['controls']);
  }

  /**
   * Both settings files carry the line above the chat, word for word.
   */
  public function testTheLineAboveTheChatIsTheApprovedOne(): void {
    $repo = dirname(__DIR__, 7);
    $module = dirname(__DIR__, 3);

    $files = [
      $repo . '/config/ilas_site_assistant.settings.yml',
      $module . '/config/install/ilas_site_assistant.settings.yml',
    ];
    foreach ($files as $file) {
      $settings = Yaml::parseFile($file);
      $this->assertSame(StorageNotice::BANNER, $settings['disclaimer_text'], $file);
    }
  }

  /**
   * A translator that returns the English source string unchanged.
   */
  private function translation(): TranslationInterface {
    return new class implements TranslationInterface {

      /**
       * {@inheritdoc}
       */
      public function translate($string, array $args = [], array $options = []) {
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        return new TranslatableMarkup($string, $args, $options, $this);
      }

      /**
       * {@inheritdoc}
       */
      public function translateString(TranslatableMarkup $translated_string) {
        return $translated_string->getUntranslatedString();
      }

      /**
       * {@inheritdoc}
       */
      public function formatPlural($count, $singular, $plural, array $args = [], array $options = []) {
        return $count == 1 ? $singular : $plural;
      }

      /**
       * {@inheritdoc}
       */
      public function selectPluralForm(int|float $count, string $string, ?string $langcode = NULL): string {
        $forms = explode("\03", $string);
        return $count == 1 ? $forms[0] : ($forms[1] ?? $forms[0]);
      }

    };
  }

}
