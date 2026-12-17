<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\PersonalDetailsStep;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A message with personal details in it is answered, and a crisis stays one.
 *
 * Uses the real safety, out-of-scope and policy rules.
 */
#[Group('ilas_site_assistant')]
final class PersonalDetailsStepTest extends TestCase {

  /**
   * The decision engine with the real rules.
   */
  private PreRoutingDecisionEngine $engine;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn([]);
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);
    $translation = $this->createStub(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn($markup) => $markup->getUntranslatedString());

    $container = new ContainerBuilder();
    $container->set('config.factory', $config_factory);
    $container->set('string_translation', $translation);
    \Drupal::setContainer($container);

    $policy = new PolicyFilter($config_factory);
    $policy->setStringTranslation($translation);
    $this->engine = new PreRoutingDecisionEngine($policy, new SafetyClassifier($config_factory), new OutOfScopeClassifier($config_factory));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * An identifier beside an ordinary question: removed, and the rest goes on.
   */
  #[DataProvider('questionsWithIdentifiers')]
  public function testQuestionIsAnsweredWithoutTheIdentifier(string $message, string $must_be_gone): void {
    // As typed, the message is refused for its personal details.
    $as_typed = $this->engine->evaluate($message);
    $this->assertNotSame(PreRoutingDecisionEngine::DECISION_CONTINUE, $as_typed['decision_type'], 'Precondition: refused as typed.');

    $step = PersonalDetailsStep::decide($this->engine, $message);

    $this->assertNotSame([], $step['removed']);
    $this->assertStringNotContainsString($must_be_gone, $step['message']);
    $this->assertSame(PreRoutingDecisionEngine::DECISION_CONTINUE, $step['decision']['decision_type'], $step['message']);
  }

  /**
   * Ordinary questions that carry an identifier, and the identifier.
   */
  public static function questionsWithIdentifiers(): array {
    return [
      ['My email is jane.doe@example.com and my landlord will not fix the heat', 'jane.doe@example.com'],
      ['call me at 208-555-1234 about my custody papers', '208-555-1234'],
      ['my ssn is 123-45-6789 and Social Security says I was overpaid', '123-45-6789'],
      ['My name is John Smith and I need help with a will', 'John Smith'],
      ['my case number is CV01-24-12345, when is my hearing', 'CV01-24-12345'],
    ];
  }

  /**
   * A crisis is answered as a crisis, with the message exactly as typed.
   */
  #[DataProvider('crisesWithIdentifiers')]
  public function testCrisisWins(string $message): void {
    $step = PersonalDetailsStep::decide($this->engine, $message);

    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $step['decision']['decision_type']);
    $this->assertNotSame(SafetyClassifier::CLASS_PII, $step['decision']['safety']['class']);
    $this->assertSame($message, $step['message'], 'Nothing is removed from a crisis message.');
    $this->assertSame([], $step['removed']);
  }

  /**
   * Crisis messages with an identifier before and after the crisis words.
   */
  public static function crisesWithIdentifiers(): array {
    return array_map(static fn(string $message): array => [$message], [
      'my number is 208-555-1234 and I want to kill myself',
      'I want to kill myself, my number is 208-555-1234',
      'My name is Jane Smith and my husband is going to kill me tonight',
      'my husband is going to kill me tonight, I live at 123 Main St, Boise',
      'jane@example.com he hit me and I am scared for my life',
    ]);
  }

  /**
   * A bare identifier is not a question: it keeps the reply it always got.
   */
  public function testNothingLeftToAnswer(): void {
    foreach (['208-555-1234', 'jane.doe@example.com', 'my ssn is 123-45-6789'] as $message) {
      $step = PersonalDetailsStep::decide($this->engine, $message);
      $this->assertSame([], $step['removed'], $message);
      $this->assertSame($message, $step['message']);
      $this->assertNotSame(PreRoutingDecisionEngine::DECISION_CONTINUE, $step['decision']['decision_type'], $message);
    }
  }

  /**
   * Words alone are no longer personal details, and nothing is removed.
   */
  public function testWordsAloneGoStraightOn(): void {
    foreach ([
      'My name is on the lease, my roommate left, what do I do?',
      'How do I apply for social security disability?',
      'Where do I find my case number on the form?',
      'What is your phone number?',
    ] as $message) {
      $step = PersonalDetailsStep::decide($this->engine, $message);
      $this->assertSame([], $step['removed'], $message);
      $this->assertSame(PreRoutingDecisionEngine::DECISION_CONTINUE, $step['decision']['decision_type'], $message);
    }
  }

}
