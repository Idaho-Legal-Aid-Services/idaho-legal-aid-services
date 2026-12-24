<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\AssistantFlowRunner;
use Drupal\ilas_site_assistant\Service\ContactReplyBuilder;
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\OfficeDirectory;
use Drupal\ilas_site_assistant\Service\OfficeLocationResolver;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * The four contact replies, from the visitor's message to what is shown.
 *
 * The wording itself is pinned in ContactReplyBuilderTest. This test covers
 * which message gets which reply, which buttons are drawn with it, and that
 * the reply leaves the controller as plain text.
 */
#[Group('ilas_site_assistant')]
final class ContactRepliesContractTest extends TestCase {

  /**
   * Office records as OfficeDirectory returns them.
   */
  private const OFFICES = [
    'boise' => [
      'slug' => 'boise',
      'name' => 'Boise',
      'address' => '1447 S. Tyrell Lane, Boise 83706',
      'phone' => '208-746-7541',
      'phone_secondary' => '',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'Monday, Tuesday, and Thursday: 8:30 a.m. to 4:30 p.m.; Friday: 8:30 a.m. to 3:00 p.m.',
      'url' => '/contact/offices/boise',
      'poisoned' => FALSE,
    ],
    'coeur_dalene' => [
      'slug' => 'coeur_dalene',
      'name' => "Coeur d'Alene",
      'address' => "610 W. Hubbard Avenue, Suite 219, Coeur d'Alene 83814",
      'phone' => '208-746-7541',
      'phone_secondary' => '',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'This office is currently closed to the public for in-person visits.',
      'url' => '/contact/offices/coeur-dalene',
      'poisoned' => FALSE,
    ],
    'lewiston' => [
      'slug' => 'lewiston',
      'name' => 'Lewiston',
      'address' => '2230 3rd Avenue North, Lewiston 83501',
      'phone' => '208-413-9437',
      'phone_secondary' => '',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'Monday, Tuesday, Thursday: 8:30 a.m. to 4:30 p.m. and Friday: 8:30 a.m. to 3:00 p.m.',
      'url' => '/contact/offices/lewiston',
      'poisoned' => FALSE,
    ],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $container = new ContainerBuilder();
    $container->set('string_translation', $this->translation());
    $container->set('config.factory', $this->configFactory([]));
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
   * The question "Is the advice line open today?" is answered from the clock.
   */
  public function testAdviceLineOpenNow(): void {
    // Tuesday 15 December 2026, 11:20 Mountain time: open.
    $open = $this->reply('legal_advice_line', 'Is the advice line open today?', '2026-12-15 11:20');
    $this->assertStringStartsWith('Yes, the Legal Advice Line is open right now. It takes calls until 1:30 p.m. Mountain time', $open['message']);
    $this->assertStringEndsWith('The line is closed on holidays.', $open['message']);
    $this->assertSame(ContactReplyBuilder::REASON_ADVICE_LINE_OPEN, $open['reason_code']);
    $this->assertContains('tel:2087467541', $this->buttonUrls($open), 'While the line is open the number can be called from the reply.');

    // Thursday: closed until Monday.
    $closed = $this->reply('legal_advice_line', 'Is the advice line open today?', '2026-12-17 11:20');
    $this->assertStringStartsWith('The Legal Advice Line is closed right now. It next opens Monday at 10:00 a.m. Mountain time', $closed['message']);
    $this->assertNotContains('tel:2087467541', $this->buttonUrls($closed), 'A number that is not answered is not offered as a button.');
    $this->assertContains('Apply for Help', $this->buttonLabels($closed));

    // Asked by way of the offices intent, the answer is the same.
    $by_offices = $this->reply('offices_contact', 'What hours can I call the legal advice line?', '2026-12-17 11:20');
    $this->assertSame($closed['message'], $by_offices['message']);
  }

  /**
   * A message about the advice line that asks nothing about time is unchanged.
   */
  public function testAdviceLineWithoutTimeQuestionKeepsItsReply(): void {
    $reply = $this->reply('legal_advice_line', 'legal advice line', '2026-12-15 11:20');

    $this->assertStringStartsWith('Our Legal Advice Line can help', $reply['message']);
    $this->assertNotSame(ContactReplyBuilder::REASON_ADVICE_LINE_OPEN, $reply['reason_code'] ?? NULL);
  }

  /**
   * "What are your hours?" gets the line's hours and a choice of offices.
   */
  public function testHours(): void {
    $intent = ['type' => 'offices_contact', 'source' => 'hours_request'];
    $reply = $this->reply($intent, 'What are your hours?');

    $this->assertSame(ContactReplyBuilder::REASON_HOURS, $reply['reason_code']);
    $this->assertStringStartsWith('The Legal Advice Line takes calls Monday to Wednesday', $reply['message']);
    foreach (['Boise office', "Coeur d'Alene office", 'Lewiston office'] as $office) {
      $this->assertContains($office, $this->buttonLabels($reply));
    }
    $this->assertContains('tel:2087467541', $this->buttonUrls($reply));

    // A click sends the button's label; a named office gets its details.
    $boise = $this->reply($intent, 'Boise office');
    $this->assertSame('office_location', $boise['type']);
    $this->assertStringContainsString('Hours: Monday, Tuesday, and Thursday: 8:30 a.m. to 4:30 p.m.', $boise['message']);

    $calls = $this->reply($intent, 'what are your phone hours');
    $this->assertStringNotContainsString('office', $calls['message']);
  }

  /**
   * Which messages are answered with our hours.
   */
  public function testWhichTurnIsAboutOurHours(): void {
    $controller = $this->controller();
    $asked = [['text' => 'hours', 'reason_code' => ContactReplyBuilder::REASON_HOURS]];
    $other = [['text' => 'I got an eviction notice', 'reason_code' => 'intent_pack_topic_housing_eviction']];

    $this->assertTrue($this->invoke($controller, 'isAboutOurHours', 'what are your hours', []));
    $this->assertTrue($this->invoke($controller, 'isAboutOurHours', 'Boise', $asked));
    $this->assertFalse($this->invoke($controller, 'isAboutOurHours', 'Boise', $other));
    $this->assertFalse($this->invoke($controller, 'isAboutOurHours', 'my landlord in Boise locked me out of my house', $asked));
    $this->assertFalse($this->invoke($controller, 'isAboutOurHours', 'My hours got cut', []));
  }

  /**
   * The question "Is there an email address?" gets the office pages' address.
   */
  public function testEmail(): void {
    $reply = $this->reply('offices_contact', 'Is there an email address where I can send questions?');

    $this->assertStringStartsWith('Yes. You can email Idaho Legal Aid Services at contact@idaholegalaid.org.', $reply['message']);
    $this->assertStringContainsString('An email is not an application for legal help.', $reply['message']);
    $this->assertSame(ContactReplyBuilder::REASON_EMAIL, $reply['reason_code']);
    $this->assertContains('mailto:contact@idaholegalaid.org', $this->buttonUrls($reply));

    // Someone who says they already wrote is not told "Yes. You can email".
    $already = $this->reply('offices_contact', 'I emailed your office last week and heard nothing');
    $this->assertStringNotContainsString('You can email', $already['message']);
  }

  /**
   * After a dropped call the assistant asks which office, one button each.
   */
  public function testDroppedCallAsksWhichOffice(): void {
    $reply = $this->reply('offices_contact', 'I got disconnected during my phone call with your office. How do I get a call back?');

    $this->assertSame('Sorry your call was cut off. Which office did you call?', $reply['message']);
    $this->assertSame(ContactReplyBuilder::REASON_DROPPED_CALL_ASK, $reply['reason_code']);

    $choices = [];
    foreach ($reply['buttons'] as $button) {
      if (str_starts_with((string) ($button['action'] ?? ''), ContactReplyBuilder::CHOICE_PREFIX)) {
        $choices[$button['action']] = $button['label'];
      }
    }
    $this->assertSame(
      [
        'dropped_call:boise' => 'Boise',
        'dropped_call:coeur_dalene' => "Coeur d'Alene",
        'dropped_call:lewiston' => 'Lewiston',
        'dropped_call:legal_advice_line' => 'Legal Advice Line',
      ],
      $choices
    );
  }

  /**
   * The office chosen is answered with its own number, as plain text.
   */
  public function testDroppedCallAnswer(): void {
    $lewiston = $this->reply(['type' => 'offices_contact', 'dropped_call_choice' => 'lewiston'], 'Lewiston');
    $this->assertStringStartsWith('Please call the Lewiston office again at (208) 413-9437.', $lewiston['message']);
    $this->assertStringEndsWith('This chat cannot arrange a call back.', $lewiston['message']);
    $this->assertSame(ContactReplyBuilder::REASON_DROPPED_CALL_ANSWER, $lewiston['reason_code']);
    $this->assertContains('tel:2084139437', $this->buttonUrls($lewiston));

    $coeur_dalene = $this->reply(['type' => 'offices_contact', 'dropped_call_choice' => 'coeur_dalene'], "Coeur d'Alene");
    $this->assertStringStartsWith("Please call the Coeur d'Alene office again at (208) 746-7541.", $coeur_dalene['message']);

    $line = $this->reply(['type' => 'offices_contact', 'dropped_call_choice' => ContactReplyBuilder::ADVICE_LINE_CHOICE], 'Legal Advice Line');
    $this->assertStringStartsWith('Please call the Legal Advice Line again at 208-746-7541.', $line['message']);

    // A choice that is no office falls back to the general offices reply.
    $unknown = $this->reply(['type' => 'offices_contact', 'dropped_call_choice' => 'spokane'], 'Spokane');
    $this->assertStringStartsWith('Find an office near you', $unknown['message']);
  }

  /**
   * A clicked choice, or a typed one right after the question, is recognised.
   */
  public function testWhichTurnIsAnAnswerToTheQuestion(): void {
    $controller = $this->controller();
    $asked = [[
      'role' => 'user',
      'text' => 'my call got cut off',
      'reason_code' => ContactReplyBuilder::REASON_DROPPED_CALL_ASK,
    ],
    ];
    $other = [['role' => 'user', 'text' => 'where are your offices', 'reason_code' => 'intent_offices']];
    $clicked = ['selection' => ['button_id' => 'dropped_call:boise', 'label' => 'Boise', 'source' => 'widget_fallback']];

    $choice = fn(array $context, string $message, array $history): ?string
      => $this->invoke($controller, 'droppedCallChoice', $context, $message, $history);

    $this->assertSame('boise', $choice($clicked, 'Boise', []), 'A clicked choice needs no history.');
    $this->assertSame('lewiston', $choice([], 'Lewiston', $asked));
    $this->assertSame('lewiston', $choice([], 'the lewiston one', $asked));
    $this->assertSame(ContactReplyBuilder::ADVICE_LINE_CHOICE, $choice([], 'it was the advice line', $asked));

    $this->assertNull($choice([], 'Lewiston', $other), 'An office name typed at any other time is an ordinary message.');
    $this->assertNull($choice([], 'Lewiston', []));
    $this->assertNull($choice([], 'I do not remember', $asked));
    $registered = ['button_id' => 'legal_advice_line', 'label' => 'Legal Advice Line', 'source' => 'selection'];
    $this->assertNull($choice(['selection' => $registered], 'Legal Advice Line', []));
  }

  /**
   * The two questions about an application get their replies and links.
   */
  public function testApplicationReplies(): void {
    $status = $this->reply(
      ['type' => 'legal_advice_line', 'application_request' => ContactReplyBuilder::REQUEST_APPLICATION_STATUS],
      'I already applied. How long until someone calls me?'
    );
    $this->assertStringStartsWith('Thank you for applying. Once your application has been reviewed, an intake specialist will contact you.', $status['message']);
    $this->assertSame(ContactReplyBuilder::REASON_APPLICATION_STATUS, $status['reason_code']);
    $this->assertContains('tel:2087467541', $this->buttonUrls($status));
    $this->assertNotContains('Apply for Help', $this->buttonLabels($status), 'They have applied already.');

    $trouble = $this->reply(
      ['type' => 'legal_advice_line', 'application_request' => ContactReplyBuilder::REQUEST_APPLICATION_TROUBLE],
      'The online application will not let me pick my county. What should I do?'
    );
    $this->assertStringStartsWith('Sorry the online application is giving you trouble. You can apply by phone instead: call 208-746-7541', $trouble['message']);
    $this->assertSame(ContactReplyBuilder::REASON_APPLICATION_TROUBLE, $trouble['reason_code']);
    $this->assertContains('tel:2087467541', $this->buttonUrls($trouble));

    // Without that marker the advice line intent keeps its own reply.
    $plain = $this->reply('legal_advice_line', 'legal advice line');
    $this->assertStringStartsWith('Our Legal Advice Line can help', $plain['message']);
  }

  /**
   * The question "Do I qualify?" gets the approved reply and its links.
   */
  public function testEligibility(): void {
    $reply = $this->reply('eligibility', 'I make $16 an hour working full time. Do I qualify?');

    $this->assertStringStartsWith("I can't tell you from this chat whether you qualify. That is decided when you apply.", $reply['message']);
    $this->assertStringContainsString('at or below 125% of the federal poverty level', $reply['message']);
    $this->assertArrayNotHasKey('caveat', $reply);
    $this->assertContains('Apply for Help', $this->buttonLabels($reply));
  }

  /**
   * The existing office reply reads "Coeur d'Alene", not its HTML entity.
   */
  public function testOfficeDetailsLeaveAsPlainText(): void {
    $reply = $this->reply('offices_contact', "What are the hours of the Coeur d'Alene office?");

    $this->assertSame('office_location', $reply['type']);
    $this->assertStringStartsWith("Here are the details for the Coeur d'Alene office:", $reply['message']);
    $this->assertStringNotContainsString('&#039;', json_encode($reply, JSON_THROW_ON_ERROR));
  }

  /**
   * Builds a reply for an intent and sends it through the controller's exit.
   *
   * @param string|array $intent
   *   An intent type, or a whole intent record.
   * @param string $message
   *   The visitor's message.
   * @param string $at
   *   The moment the reply is written for, in Mountain time.
   */
  private function reply(string|array $intent, string $message, string $at = '2026-12-15 11:20'): array {
    $controller = $this->controller($at);
    $intent = (is_array($intent) ? $intent : ['type' => $intent]) + ['confidence' => 0.9];
    $response = $this->invoke($controller, 'processIntent', $intent, $message, [], 'test-req-id', [], []);
    $json = $this->invoke($controller, 'jsonResponse', $response);
    return json_decode((string) $json->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * The URLs of the buttons a reply draws.
   *
   * @return string[]
   *   One entry for each link button.
   */
  private function buttonUrls(array $reply): array {
    return array_values(array_filter(array_map(static fn(array $button): string => (string) ($button['url'] ?? ''), $reply['buttons'] ?? [])));
  }

  /**
   * The labels of the buttons a reply draws.
   *
   * @return string[]
   *   One entry for each button.
   */
  private function buttonLabels(array $reply): array {
    return array_map(static fn(array $button): string => (string) ($button['label'] ?? ''), $reply['buttons'] ?? []);
  }

  /**
   * Calls a non-public method.
   */
  private function invoke(object $object, string $method, mixed ...$args): mixed {
    $reflection = new \ReflectionMethod($object, $method);
    return $reflection->invoke($object, ...$args);
  }

  /**
   * Builds the controller over a fixed office list and a fixed clock.
   */
  private function controller(string $at = '2026-12-15 11:20'): AssistantApiController {
    $directory = new class(self::OFFICES) extends OfficeDirectory {

      public function __construct(private array $records) {}

      /**
       * {@inheritdoc}
       */
      public function all(): array {
        return $this->records;
      }

      /**
       * {@inheritdoc}
       */
      public function get(string $slug): ?array {
        return $this->records[$slug] ?? NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function assertNoStaleTokens(string $message, string $context = 'response'): bool {
        return $this->detectStaleTokens($message) === [];
      }

    };

    $flow_runner = $this->createStub(AssistantFlowRunner::class);
    $flow_runner->method('getOfficeLocationResolver')->willReturn(new OfficeLocationResolver($directory));

    $cache = $this->createStub(CacheBackendInterface::class);
    $pack = new TopIntentsPack();

    $controller = new class(
      $this->configFactory(['enable_faq' => TRUE, 'enable_resources' => TRUE, 'enable_logging' => FALSE]),
      $this->createStub(IntentRouter::class),
      $this->createStub(FaqIndex::class),
      $this->createStub(ResourceFinder::class),
      $this->createStub(PolicyFilter::class),
      $this->createStub(AnalyticsLogger::class),
      $this->createStub(LlmEnhancer::class),
      $this->createStub(FallbackGate::class),
      $this->createStub(FloodInterface::class),
      $cache,
      new NullLogger(),
      assistant_flow_runner: $flow_runner,
      selection_registry: new SelectionRegistry($pack),
      selection_state_store: new SelectionStateStore($cache),
      top_intents_pack: $pack,
      office_directory: $directory,
    ) extends AssistantApiController {

      /**
       * The moment replies are written for.
       */
      public \DateTimeImmutable $moment;

      /**
       * {@inheritdoc}
       */
      protected function currentMoment(): \DateTimeImmutable {
        return $this->moment;
      }

    };
    $controller->moment = new \DateTimeImmutable($at, new \DateTimeZone('America/Boise'));

    return $controller;
  }

  /**
   * Returns a config factory whose settings answer from the given values.
   */
  private function configFactory(array $values): ConfigFactoryInterface {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key = '') => $values[$key] ?? NULL);
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return $factory;
  }

  /**
   * A translator that returns the English source string unchanged.
   *
   * Placeholders are left for TranslatableMarkup to fill in, so values are
   * escaped for HTML exactly as they are on the site.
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
