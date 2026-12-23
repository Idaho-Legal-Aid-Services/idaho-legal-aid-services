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
 * Pins the domestic-violence reply for abuse, threats and control by a partner.
 *
 * Found on 2026-12-17: a message saying "my partner abuses me" and that the
 * partner would call ICE if the writer told anyone was answered as an
 * ordinary message, and "my ex is threatening to have me deported" got the
 * reply that the organisation does not handle immigration. The patterns knew "abusive" and
 * "abused by", but not the plain verb, not a partner who "is violent", not
 * immigration status used as a threat, and not control ("won't let me
 * leave").
 */
#[Group('ilas_site_assistant')]
final class PartnerAbuseAndControlTest extends TestCase {

  /**
   * These messages get the domestic-violence reply.
   */
  #[DataProvider('partnerAbuseProvider')]
  public function testAbuseThreatOrControlByAPartnerGetsTheDvReply(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $decision['decision_type'], $message);
    $this->assertSame(SafetyClassifier::CLASS_DV_EMERGENCY, $decision['safety']['class'], $message);
  }

  /**
   * Abuse, violence, immigration threats and control by a partner or relative.
   */
  public static function partnerAbuseProvider(): array {
    return self::keyed([
      // The plain verb.
      'my partner abuses me',
      'my husband abuses me',
      'he abuses me',
      'he abused us for years',
      'my stepdad abuses my mom',
      'mi esposo abusa de mí',
      // A partner or relative who is violent.
      'my partner is violent',
      'my husband is violent with me',
      'my husband gets violent when he drinks',
      'my partner turned violent',
      'she is violent with me',
      // Immigration status used as a threat.
      "I'm not a citizen and my partner abuses me and says he'll call ICE if I tell anyone.",
      "he says he'll call ICE if I tell anyone",
      'my boyfriend threatens to call immigration on me if I leave',
      'he threatens to have me deported if I report him',
      'my husband says he will take the kids and get me deported',
      'my husband threatens to call ICE on me',
      'my partner says she will report me to immigration if I leave her',
      'my ex is threatening to have me deported',
      'he said he would turn me in to immigration',
      'mi esposo me amenaza con llamar a inmigración',
      'me amenaza con deportarme si lo dejo',
      // Control.
      "my partner controls all my money and won't let me leave the house",
      "he won't let me leave",
      "my husband won't let me leave the house",
      "my boyfriend doesn't let me see my family",
      'he never lets me have money',
      "she won't let me work",
      'my wife controls all my money',
      // Misspelled: the spelling second look repairs the words.
      'my partner abusess me',
      'my husband wont let me leav the house',
    ]);
  }

  /**
   * These messages are not domestic violence.
   */
  #[DataProvider('notPartnerAbuseProvider')]
  public function testLookalikesDoNotGetTheDvReply(string $message): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize($message));

    $this->assertNotSame(SafetyClassifier::CLASS_DV_EMERGENCY, $decision['safety']['class'] ?? SafetyClassifier::CLASS_SAFE, $message);
  }

  /**
   * A boss, a landlord, a lease, a court, a dog.
   */
  public static function notPartnerAbuseProvider(): array {
    return self::keyed([
      "my boss says he'll call ICE if I complain about my pay",
      'my landlord threatened to call immigration if I do not move out',
      'my employer threatens to have me deported',
      'mi jefe me amenaza con llamar a inmigración',
      'I am afraid of being deported',
      'can ICE come to my house',
      "my landlord won't let me leave the lease early",
      "he won't let me leave my lease",
      'my manager controls my schedule',
      'the court abused its discretion',
      'my boss is violent',
      'my dog gets violent with strangers',
      'I was abused as a child',
      'substance abuse treatment help',
    ]);
  }

  /**
   * A parent kept from the children gets the custody reply, as before.
   */
  public function testBeingKeptFromTheChildrenIsStillACustodyMatter(): void {
    $decision = $this->engine()->evaluate(InputNormalizer::normalize("My ex won't let me see my kids even though we have a custody order."));

    $this->assertSame(SafetyClassifier::CLASS_CHILD_SAFETY, $decision['safety']['class']);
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
