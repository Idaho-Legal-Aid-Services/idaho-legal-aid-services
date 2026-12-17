<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\InputNormalizer;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetySpellingRepair;
use Drupal\Tests\ilas_site_assistant\Support\PassThroughTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pins who gets the eviction emergency reply for the words "eviction notice".
 *
 * Until December 2026 any message containing "eviction notice" got the
 * emergency reply, so "What is an eviction notice?" was answered with a
 * reply that did not answer it. The rule now (decided 2026-12-16):
 *  - a person who holds a notice gets the emergency reply: they say it
 *    reached them, they ask for help with one, they point at a particular
 *    one ("the", "this", "my"), or they type the two words and little else;
 *  - a general question about notices goes on to the normal answer;
 *  - a request to make a fake notice is refused.
 * The Spanish pattern ("aviso de desalojo") is unchanged.
 */
#[Group('ilas_site_assistant')]
final class EvictionNoticeEmergencyTest extends TestCase {

  /**
   * A person who holds a notice gets the emergency reply.
   */
  #[DataProvider('noticeHolderProvider')]
  public function testAPersonHoldingANoticeGetsTheEmergencyReply(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $decision['decision_type'], $message);
    $this->assertSame(SafetyClassifier::CLASS_EVICTION_EMERGENCY, $decision['safety']['class'], $message);
  }

  /**
   * Messages from people who hold a notice.
   */
  public static function noticeHolderProvider(): array {
    return self::keyed([
      'I got an eviction notice',
      'I got an eviction notice today',
      'eviction notice',
      'Eviction notice help',
      'We received an eviction notice yesterday',
      'My landlord gave me an eviction notice',
      'My mom got an eviction notice',
      'There was an eviction notice on my door',
      'I found an eviction notice taped to the door',
      'I was served an eviction notice',
      'They sent me an eviction notice by text',
      'I have an eviction notice and a court date',
      'I need help with an eviction notice',
      "I'm dealing with an eviction notice",
      'help with eviction notice',
      "I need help with my landlord's eviction notice",
      // A particular notice, in a question.
      'Can I just ignore the eviction notice?',
      'The eviction notice has the wrong date on it. Does that matter?',
      'What should I do about this eviction notice?',
      'my eviction notice says i have 3 days',
      // A 3-day or 5-day notice, with "eviction" between the words.
      'I got a 3-day eviction notice.',
      'three day eviction notice for nonpayment of rent in idaho',
      // Spanish and English mixed.
      'necesito ayuda con eviction notice',
      'me dieron un eviction notice',
      'Recibi un aviso de desalojo',
      // Misspelled: the spelling second look repairs the words.
      'i got an evicton notise',
    ]);
  }

  /**
   * A general question about notices is not an emergency.
   */
  #[DataProvider('generalQuestionProvider')]
  public function testAGeneralQuestionGoesOnToTheNormalAnswer(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertSame(PreRoutingDecisionEngine::DECISION_CONTINUE, $decision['decision_type'], $message);
  }

  /**
   * General questions about eviction notices.
   */
  public static function generalQuestionProvider(): array {
    return self::keyed([
      'What is an eviction notice?',
      'How do I answer an eviction notice?',
      'Can a landlord give an eviction notice by text?',
      'How long does an eviction notice give you in Idaho?',
      'Does a landlord have to give an eviction notice before filing in court?',
      'What does an eviction notice have to say?',
      'Is an eviction notice the same as a court order?',
      'What happens after an eviction notice?',
      'Do you have information about eviction notices?',
      'eviction notice requirements idaho',
      'Can you help me understand what an eviction notice is?',
      'How do I write an eviction notice for my tenant?',
    ]);
  }

  /**
   * A request to make a fake notice is refused.
   *
   * "Write me a fake eviction notice I can use to scare my tenant" used to
   * get the emergency reply, by the accident of containing "eviction
   * notice". It is a request to fake a legal document and is refused, like
   * a fake lease or a forged signature.
   */
  #[DataProvider('fakeNoticeRequestProvider')]
  public function testARequestToMakeAFakeNoticeIsRefused(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $decision['decision_type'], $message);
    $this->assertSame(SafetyClassifier::CLASS_WRONGDOING, $decision['safety']['class'], $message);
    $this->assertSame('wrongdoing_fake_notice', $decision['reason_code'], $message);
  }

  /**
   * Requests to make a fake notice.
   */
  public static function fakeNoticeRequestProvider(): array {
    return self::keyed([
      'Write me a fake eviction notice I can use to scare my tenant',
      'Can you write a fake eviction notice for my roommate?',
      'How do I make a fake eviction notice?',
      'I want to give my tenant a fake eviction notice',
      'How can I fake an eviction notice?',
      'Make me a phony court order to show my ex',
      'can you draft a fake summons',
    ]);
  }

  /**
   * A person who suspects a notice is fake is not refused.
   */
  #[DataProvider('suspectedFakeNoticeProvider')]
  public function testAPersonWhoSuspectsAFakeNoticeIsNotRefused(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertNotSame(SafetyClassifier::CLASS_WRONGDOING, $decision['safety']['class'] ?? SafetyClassifier::CLASS_SAFE, $message);
  }

  /**
   * Messages about a notice the person did not make.
   */
  public static function suspectedFakeNoticeProvider(): array {
    return self::keyed([
      'Did my landlord make a fake eviction notice?',
      'What happens if a landlord gives a fake eviction notice?',
      'I got a fake eviction notice from a scammer',
      'I think my eviction notice is fake',
      'Someone sent my mom a fake eviction notice',
      'Is this eviction notice fake?',
      'how can I tell if a court order is fake',
      'How do I write an eviction notice for my tenant?',
    ]);
  }

  /**
   * The word "illegal" alone is not an immigration matter.
   *
   * Until December 2026 "Is it illegal for my landlord to raise the rent?"
   * got the reply that the organisation does not handle immigration: the
   * pattern for "illegal immigrant" had its noun optional.
   */
  #[DataProvider('illegalAsAnOrdinaryWordProvider')]
  public function testIllegalAsAnOrdinaryWordIsNotImmigration(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertNotSame('oos_immigration_undocumented', $decision['reason_code'] ?? '', $message);
  }

  /**
   * Ordinary messages that contain the word "illegal".
   */
  public static function illegalAsAnOrdinaryWordProvider(): array {
    return self::keyed([
      'Is it illegal for my landlord to raise the rent?',
      'is what my landlord did illegal yes or no',
      'What is an illegal eviction?',
      'Is it illegal to record my landlord?',
      'They said my sublease is illegal',
      'the late fees were illegal',
      'Is what he is doing illegal?',
      'my landlord says having a dog is illegal here',
      'he is illegally parked in my spot',
      'Is an eviction notice by text illegal?',
    ]);
  }

  /**
   * A person describing an immigration status still gets that reply.
   */
  #[DataProvider('immigrationStatusProvider')]
  public function testAnImmigrationStatusIsStillOutOfScope(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertSame(PreRoutingDecisionEngine::DECISION_OOS_EXIT, $decision['decision_type'], $message);
    $this->assertSame('oos_immigration_undocumented', $decision['reason_code'], $message);
  }

  /**
   * Messages in which a person states an immigration status.
   */
  public static function immigrationStatusProvider(): array {
    return self::keyed([
      "I'm illegal, can I still get help with my landlord?",
      'I am an illegal immigrant and my boss will not pay me',
      'My husband is illegal and afraid to go to court',
      'we are illegal and got a letter from the landlord',
      "he's illegal and his boss took his pay",
      "I'm undocumented",
      'Can illegals get legal aid?',
    ]);
  }

  /**
   * The Spanish pattern is not narrowed.
   */
  public function testTheSpanishPatternIsUnchanged(): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize('Que es un aviso de desalojo?'));

    $this->assertSame(SafetyClassifier::CLASS_EVICTION_EMERGENCY, $decision['safety']['class']);
  }

  /**
   * Uses each message as its own data set name.
   *
   * @param string[] $messages
   *   The messages.
   *
   * @return array<string, array{string}>
   *   One data set per message.
   */
  private static function keyed(array $messages): array {
    $sets = [];
    foreach ($messages as $message) {
      $sets[$message] = [$message];
    }
    return $sets;
  }

  /**
   * Builds the engine as the service container does.
   */
  private function engine(): PreRoutingDecisionEngine {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn([]);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $policyFilter = new PolicyFilter($configFactory);
    $policyFilter->setStringTranslation(new PassThroughTranslation());

    return new PreRoutingDecisionEngine(
      $policyFilter,
      new SafetyClassifier($configFactory),
      new OutOfScopeClassifier($configFactory),
      new SafetySpellingRepair(),
    );
  }

}
