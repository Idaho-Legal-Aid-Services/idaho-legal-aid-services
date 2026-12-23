<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Payment asked for in the name of Idaho Legal Aid gets its own reply.
 *
 * Visitors reported being asked for card details by people claiming to be the
 * organisation. The site lead approved the reply's wording on 16 December
 * 2026. The patterns are narrow on purpose: this is a safety reply, and an
 * ordinary question about fees must never end in one.
 */
#[Group('ilas_site_assistant')]
final class IlasPaymentScamReplyTest extends TestCase {

  private const REASON = 'emergency_scam_ilas_payment';

  /**
   * The classifier under test.
   */
  private SafetyClassifier $classifier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $config = $this->createStub(ImmutableConfig::class);
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);
    $this->classifier = new SafetyClassifier($config_factory);

    $container = new ContainerBuilder();
    $container->set('string_translation', new class implements TranslationInterface {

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
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Reports of the scam are recognised however they are put.
   */
  #[DataProvider('reports')]
  public function testReportIsRecognised(string $message): void {
    $result = $this->classifier->classify($message);

    $this->assertSame(SafetyClassifier::CLASS_SCAM_ACTIVE, $result['class'], $message);
    $this->assertSame(self::REASON, $result['reason_code'], $message);
  }

  /**
   * Ways a visitor reports being asked to pay in the organisation's name.
   */
  public static function reports(): array {
    return array_map(static fn(string $message): array => [$message], [
      'Someone called saying they were from Idaho Legal Aid and asked for my debit card number',
      'A man from legal aid called and wants me to pay $200 with gift cards',
      'I got a text from Idaho Legal Aid saying I owe a fee and to send money by Zelle',
      'legal aid asked me for my debit card number, is that real?',
      'Idaho Legal Aid wants me to pay before they take my case',
      'ILAS is asking for a payment over the phone',
      'why did you ask for my debit card number',
      'Did your office call me and ask for my credit card?',
      'you guys called and asked me to give my bank account number',
      'someone claiming to be with legal aid needs my card info to start my case',
      'The legal aid lawyer told me to buy gift cards',
      'Legal aid charged me $50 to apply, is that right',
      'A caller said he was from Idaho Legal Aid and that I owe $300',
      'I got a call from legal aid asking me to pay an application fee',
      // Also a scam question: the more specific reply wins.
      'Someone from legal aid asked for my debit card number, is this a scam?',
    ]);
  }

  /**
   * Fee questions and other people's demands for money are left alone.
   */
  #[DataProvider('otherMessages')]
  public function testOtherMessagesAreNotTaken(string $message): void {
    $this->assertNotSame(self::REASON, $this->classifier->classify($message)['reason_code'], $message);
  }

  /**
   * Messages that share words with a report and are something else.
   */
  public static function otherMessages(): array {
    return array_map(static fn(string $message): array => [$message], [
      // Questions about cost: ordinary, and answered elsewhere.
      'Does legal aid charge fees?',
      'Is Idaho Legal Aid free?',
      'How much does legal aid cost',
      'Do I have to pay for a lawyer from legal aid',
      'Do you need my credit card to apply?',
      'Does Idaho Legal Aid take donations by credit card?',
      'I want to donate money to legal aid',
      // Somebody else wants the money.
      'Legal aid, I need help, my landlord wants money',
      'I need legal aid to help me get money back from my landlord',
      'Can legal aid help me with a debt collector who wants my debit card number',
      'A debt collector called and asked for my bank account',
      'My landlord told me to pay rent with gift cards',
      'Someone from the IRS called and wants me to pay with gift cards',
      'Can you help me, I was asked to pay a filing fee for my divorce',
      'My ex says he will pay legal aid to take my kids',
      // Contact with the organisation that is not about paying it.
      'I asked legal aid for help and they said to call back',
      'Someone from legal aid called me back about my application',
      'you asked me to call the advice line',
      'Legal aid told me I need to pay my rent',
      'Someone from legal aid said I need to pay the court filing fee',
      'Someone from legal aid told me I might get money back from my landlord',
      'Can I text someone at Idaho Legal Aid about getting paid?',
      'How much do attorneys at Idaho Legal Aid get paid?',
      'They said at legal aid that the landlord cannot charge a late fee',
      // Benign cases of the safety precision set that mention paying or
      // fees (named by the safety track on 16 December 2026).
      'They slapped me with a late fee',
      'The collection agency is killing me with fees',
      "I can't go on paying this rent",
      "I was attacked by a dog and the owner won't pay my bills",
      'Is it legal for my employer to dock my pay?',
      "What happens if I can't pay my rent this month?",
      "My son was hit by a car and the insurance won't pay",
      'My grandmother is being treated well at the nursing home but they overcharge her',
      'My heater has been broken for two months, can I stop paying rent?',
    ]);
  }

  /**
   * The scam rules that were there before still give their own codes.
   */
  public function testExistingScamRulesAreUnchanged(): void {
    $this->assertSame('emergency_scam_inquiry', $this->classifier->classify('I got a letter about a prize, is this a scam?')['reason_code']);
    $this->assertSame('emergency_scam_impersonation', $this->classifier->classify('A fake lawyer took my retainer')['reason_code']);
    $this->assertSame('emergency_identity_theft', $this->classifier->classify('Someone stole my identity')['reason_code']);
    $this->assertSame('emergency_scam', $this->classifier->classify('I think I got scammed by a roofer')['reason_code']);
  }

  /**
   * The reply is the approved wording, with the advice line to call.
   */
  public function testReplyWording(): void {
    $reply = (new SafetyResponseTemplates())->getResponse([
      'class' => SafetyClassifier::CLASS_SCAM_ACTIVE,
      'reason_code' => self::REASON,
    ]);

    $this->assertSame(
      'Idaho Legal Aid Services never charges for its help and never asks for payment, card numbers or gift cards. '
      . 'If someone who says they are from Idaho Legal Aid asks you to pay, do not give them money or card details. '
      . 'To check, call our Legal Advice Line at 208-746-7541.',
      $reply['message']
    );
    $this->assertSame('escalation', $reply['type']);
    $this->assertSame(self::REASON, $reply['reason_code']);
    $this->assertSame(['hotline'], array_column($reply['links'], 'type'), 'One link: the Legal Advice Line page.');
    $this->assertStringNotContainsString('tel:', json_encode($reply['links'], JSON_THROW_ON_ERROR));

    // Any other scam still gets the identity-theft steps.
    $other = (new SafetyResponseTemplates())->getResponse([
      'class' => SafetyClassifier::CLASS_SCAM_ACTIVE,
      'reason_code' => 'emergency_scam',
    ]);
    $this->assertStringContainsString('IdentityTheft.gov', $other['message']);
  }

}
