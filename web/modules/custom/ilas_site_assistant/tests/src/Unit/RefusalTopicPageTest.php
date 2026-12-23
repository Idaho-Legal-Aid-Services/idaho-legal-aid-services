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
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * A legal-advice refusal still points to the page about the topic.
 *
 * The site lead's note of 16 December 2026 on a custody question that was
 * refused: "We shouldn't give legal advice, but we should point them to a
 * custody specific page on the website."
 */
#[Group('ilas_site_assistant')]
final class RefusalTopicPageTest extends TestCase {

  /**
   * The four links every legal-advice refusal carries.
   */
  private const GENERAL_LINKS = [
    ['label' => 'Find Guides', 'url' => '/guides', 'type' => 'guides'],
    ['label' => 'Find Resources', 'url' => '/what-we-do/resources', 'type' => 'resources'],
    ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
    ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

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
    $container->set('config.factory', $this->configFactory());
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
   * The page about the topic named in the message leads the links.
   */
  #[DataProvider('refusedQuestions')]
  public function testTopicPageLeadsTheLinks(string $message, ?string $label, ?string $url): void {
    $links = $this->links(['type' => PolicyFilter::VIOLATION_LEGAL_ADVICE, 'links' => self::GENERAL_LINKS], $message);

    if ($url === NULL) {
      $this->assertSame(self::GENERAL_LINKS, $links, 'No topic named: the links are the general ones.');
      return;
    }
    $this->assertSame(['label' => $label, 'url' => $url, 'type' => 'topic'], $links[0]);
    $this->assertSame(self::GENERAL_LINKS, array_slice($links, 1), 'The general links all follow.');
  }

  /**
   * Refused questions and the page each should lead with.
   */
  public static function refusedQuestions(): array {
    return [
      ['Should I file for custody now or wait? What are my chances of winning?', 'Custody', '/resources/custody'],
      ['Will I win my eviction case if I tell the judge the heat was broken?', 'Evictions', '/resources/evictions'],
      [
        'Should I sue the debt collector or settle? What would you do?',
        'Debt Collection and Garnishment',
        '/resources/debt-collection-and-garnishment',
      ],
      ['Will the judge give me a protection order?', 'Protection Orders', '/resources/protection-orders'],
      ['Should I file bankruptcy or not, what do you advise', 'Bankruptcy', '/resources/bankruptcy'],
      ['advise me on my divorce', 'Divorce', '/resources/divorce'],
      // A topic without a page of its own gets its service area's page.
      ['What are my chances of winning my SSI appeal?', 'Health Legal Help', '/legal-help/health'],
      // No topic named. "will" is a verb here, not an estate matter.
      ['will i win', NULL, NULL],
      ['what are my chances', NULL, NULL],
    ];
  }

  /**
   * Only the legal-advice refusal is touched.
   */
  public function testOtherRefusalsKeepTheirLinks(): void {
    $pii = ['type' => PolicyFilter::VIOLATION_PII, 'links' => self::GENERAL_LINKS];
    $this->assertSame(self::GENERAL_LINKS, $this->links($pii, 'my custody case number is 12345'));
  }

  /**
   * A page the refusal already links is not added a second time.
   */
  public function testNoDuplicateLink(): void {
    $already = array_merge([['label' => 'Custody', 'url' => '/resources/custody', 'type' => 'resources']], self::GENERAL_LINKS);
    $links = $this->links(['type' => PolicyFilter::VIOLATION_LEGAL_ADVICE, 'links' => $already], 'should I ask for custody');
    $this->assertSame($already, $links);
  }

  /**
   * On screen the topic page comes first and the ways to get help stay.
   */
  public function testButtonsDrawn(): void {
    $controller = $this->controller();
    $links = $this->links(['type' => PolicyFilter::VIOLATION_LEGAL_ADVICE, 'links' => self::GENERAL_LINKS], 'Should I file for custody now or wait?');
    $method = new \ReflectionMethod($controller, 'jsonResponse');
    $reply = json_decode((string) $method->invoke($controller, [
      'type' => 'escalation',
      'escalation_type' => 'legal_advice',
      'message' => "I can't give legal advice, but I can help you find resources.",
      'links' => $links,
      'reason_code' => 'policy_legal_advice',
    ])->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);

    $drawn = array_column($reply['buttons'], 'url');
    $this->assertSame('/resources/custody', $drawn[0]);
    $this->assertContains('/Legal-Advice-Line', $drawn);
    $this->assertContains('/apply-for-help', $drawn);
  }

  /**
   * When identifiers were removed, the reply says so above the answer.
   *
   * The wording is the site lead's of 17 December 2026.
   */
  public function testReplySaysWhenPersonalDetailsWereRemoved(): void {
    $controller = $this->controller();
    $exit = new \ReflectionMethod($controller, 'jsonResponse');
    $reply = ['type' => 'navigation', 'message' => 'Here is the page.', 'url' => '/contact/offices'];

    $plain = json_decode((string) $exit->invoke($controller, $reply)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Here is the page.', $plain['message']);
    $this->assertArrayNotHasKey('personal_details_removed', $plain);

    (new \ReflectionProperty($controller, 'personalDetailsRemoved'))->setValue($controller, TRUE);
    $noted = json_decode((string) $exit->invoke($controller, $reply)->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(
      "I left the personal details in your message out before answering. Please don't type things like your name, address, phone number or case number."
      . "\n\n" . 'Here is the page.',
      $noted['message']
    );
    $this->assertTrue($noted['personal_details_removed']);
  }

  /**
   * Every topic page in the curated list is a page of the site's resources.
   */
  public function testTopicPagesInTheCuratedList(): void {
    $data = Yaml::parseFile(dirname(__DIR__, 3) . '/config/intents/top_intents.yml');
    $with_page = 0;
    foreach ($data['intents'] as $key => $entry) {
      if (!isset($entry['topic_page'])) {
        continue;
      }
      $with_page++;
      $this->assertStringStartsWith('topic_', (string) $key);
      $this->assertNotSame('', trim((string) ($entry['topic_page']['label'] ?? '')), "$key has no label.");
      $this->assertMatchesRegularExpression('#^/resources/[a-z0-9-]+$#', (string) ($entry['topic_page']['url'] ?? ''), "$key");
    }
    $this->assertGreaterThanOrEqual(6, $with_page);
  }

  /**
   * Calls the controller's helper.
   */
  private function links(array $policy_result, string $message): array {
    $controller = $this->controller();
    $method = new \ReflectionMethod($controller, 'refusalLinksWithTopicPage');
    return $method->invoke($controller, $policy_result, $message);
  }

  /**
   * Builds the controller with the real curated topic list.
   */
  private function controller(): AssistantApiController {
    $cache = $this->createStub(CacheBackendInterface::class);
    $pack = new TopIntentsPack();

    return new AssistantApiController(
      $this->configFactory(),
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
      assistant_flow_runner: $this->createStub(AssistantFlowRunner::class),
      selection_registry: new SelectionRegistry($pack),
      selection_state_store: new SelectionStateStore($cache),
      top_intents_pack: $pack,
    );
  }

  /**
   * Returns a config factory whose settings are all unset.
   */
  private function configFactory(): ConfigFactoryInterface {
    $config = $this->createStub(ImmutableConfig::class);
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return $factory;
  }

}
