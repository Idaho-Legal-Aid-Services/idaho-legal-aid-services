<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * Naming the Legal Advice Line is not asking for legal advice.
 *
 * "Legal advice" is one of the words that mark a request for advice. It is
 * also part of the name of the organisation's phone service, so questions
 * about that service, and a click on the assistant's own "Legal Advice Line"
 * button, were refused. Found in an end-to-end run on 16 December 2026.
 */
#[Group('ilas_site_assistant')]
final class LegalAdviceLineNameTest extends TestCase {

  /**
   * The filter under test.
   */
  private PolicyFilter $filter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $config = $this->createStub(ImmutableConfig::class);
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);

    $this->filter = new PolicyFilter($config_factory);
    $this->filter->setStringTranslation(new class implements TranslationInterface {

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

    });
  }

  /**
   * Questions about the phone service go on to be answered.
   */
  #[DataProvider('aboutTheLine')]
  public function testNamingTheLineIsNotRefused(string $message): void {
    $result = $this->filter->check($message);

    $this->assertFalse((bool) ($result['violation'] ?? FALSE), $message);
  }

  /**
   * Messages that name the service and ask for no advice.
   */
  public static function aboutTheLine(): array {
    return array_map(static fn(string $message): array => [$message], [
      // The label of the assistant's own button, sent when it is clicked.
      'Legal Advice Line',
      'legal advice line',
      'What are the legal advice line hours?',
      'how do I reach the legal advice line',
      'Is the Legal Advice Line open today?',
      'what is the number for the legal advice lines',
      'I called the Legal Advice Line and got cut off',
    ]);
  }

  /**
   * A form that will not work is not a legal question.
   *
   * "What should I do?" after a report that the online application fails
   * asks how to get past the form. It was refused as a request for advice.
   */
  public function testFormTroubleIsNotRefused(): void {
    foreach ([
      'The online application will not let me pick my county. What should I do?',
      'Your website form is broken, what should I do',
      "I can't submit the application form online, what do I do?",
    ] as $message) {
      $this->assertFalse((bool) ($this->filter->check($message)['violation'] ?? FALSE), $message);
    }

    // The same words about a legal problem are still a request for advice.
    $refused = $this->filter->check('My landlord will not fix the heat. What should I do, should I sue him?');
    $this->assertTrue((bool) ($refused['violation'] ?? FALSE));
  }

  /**
   * A request for advice is still a request for advice.
   */
  #[DataProvider('askingForAdvice')]
  public function testAdviceRequestsAreStillRefused(string $message): void {
    $result = $this->filter->check($message);

    $this->assertTrue((bool) ($result['violation'] ?? FALSE), $message);
    $this->assertSame(PolicyFilter::VIOLATION_LEGAL_ADVICE, $result['type'], $message);
  }

  /**
   * Messages that ask for advice, with or without naming the service.
   */
  public static function askingForAdvice(): array {
    return array_map(static fn(string $message): array => [$message], [
      'I need legal advice about my eviction',
      'can you give me legal advice',
      'Can the Legal Advice Line give me legal advice about my custody case?',
      'I want legal advice, not the legal advice line',
      'what are my chances in court',
      'will I win my case',
    ]);
  }

}
