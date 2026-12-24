<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\PlainReplyText;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Reply text reaches the visitor as text, not as HTML entities.
 */
#[Group('ilas_site_assistant')]
final class PlainReplyTextTest extends TestCase {

  /**
   * Page content keeps a space between its paragraphs, and none inside words.
   */
  public function testPageContentKeepsParagraphsApart(): void {
    $text = PlainReplyText::withoutTags("<p>Visit the office directly.</p><p>Idaho Legal Aid has a <strong>guide</strong>.</p><ul><li>One</li><li>Two</li></ul>Three<br>Four");

    $this->assertSame('Visit the office directly. Idaho Legal Aid has a guide. One Two Three Four', trim((string) preg_replace('/\s+/', ' ', $text)));
  }

  /**
   * An office name or a topic label put into a reply by t() reads normally.
   */
  public function testNamesAndLabelsReadNormally(): void {
    $message = new TranslatableMarkup('Here are the details for the @office office:', ['@office' => "Coeur d'Alene"], [], $this->translation());
    $this->assertSame('Here are the details for the Coeur d&#039;Alene office:', (string) $message, 'This is what t() gives.');

    $this->assertSame("Here are the details for the Coeur d'Alene office:", PlainReplyText::decode($message));
    $this->assertSame('family & custody', PlainReplyText::decode('family &amp; custody'));
    $this->assertSame('the "Small Claims" guide', PlainReplyText::decode('the &quot;Small Claims&quot; guide'));
    $this->assertSame('Nothing to change here.', PlainReplyText::decode('Nothing to change here.'));
  }

  /**
   * Text a visitor typed can never come out of this step as a tag.
   */
  public function testAngleBracketsStayEscaped(): void {
    $typed = '<img src=x onerror=alert(1)>';
    $message = new TranslatableMarkup('I could not find "@topic".', ['@topic' => $typed], [], $this->translation());

    $plain = PlainReplyText::decode($message);

    $this->assertStringNotContainsString('<', $plain);
    $this->assertStringNotContainsString('>', $plain);
    $this->assertSame('I could not find "&lt;img src=x onerror=alert(1)&gt;".', $plain);

    // An entity the visitor typed themselves comes back as they typed it.
    $entity = new TranslatableMarkup('@topic', ['@topic' => '&lt;b&gt;'], [], $this->translation());
    $this->assertSame('&lt;b&gt;', PlainReplyText::decode($entity));
  }

  /**
   * Every text value in a reply is covered, wherever it sits.
   */
  public function testWholeReply(): void {
    $reply = PlainReplyText::decodeAll([
      'type' => 'office_location',
      'message' => new TranslatableMarkup('@office office', ['@office' => "Coeur d'Alene"], [], $this->translation()),
      'office' => ['name' => "Coeur d'Alene", 'address' => 'Coeur d&#039;Alene 83814'],
      'topic_suggestions' => [
        ['label' => 'Family &amp; Custody', 'action' => 'topic_family'],
      ],
      'links' => [
        [
          'label' => new TranslatableMarkup('Call @phone', ['@phone' => '(208) 746-7541'], [], $this->translation()),
          'url' => 'tel:2087467541',
        ],
      ],
      'confidence' => 0.9,
      'retrieval_attempted' => FALSE,
      'url' => NULL,
      '_debug' => ['raw' => 'Coeur d&#039;Alene'],
    ]);

    $this->assertSame("Coeur d'Alene office", $reply['message']);
    $this->assertSame("Coeur d'Alene 83814", $reply['office']['address']);
    $this->assertSame('Family & Custody', $reply['topic_suggestions'][0]['label']);
    $this->assertSame('Call (208) 746-7541', $reply['links'][0]['label']);
    $this->assertSame(0.9, $reply['confidence']);
    $this->assertFalse($reply['retrieval_attempted']);
    $this->assertNull($reply['url']);
    $this->assertSame('Coeur d&#039;Alene', $reply['_debug']['raw'], 'Debug output is not touched.');
  }

  /**
   * A translator that returns the English source string unchanged.
   *
   * Placeholders are left for TranslatableMarkup to fill in, so values are
   * escaped exactly as they are on the site.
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
