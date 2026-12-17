<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\State\StateInterface;
use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\AssistantFlowRunner;
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\OfficeDirectory;
use Drupal\ilas_site_assistant\Service\OfficeLocationResolver;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\ResponseBuilder;
use Drupal\ilas_site_assistant\Service\RetrievalAugmenter;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\SourceGovernanceService;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use Drupal\Tests\ilas_site_assistant\Support\PassThroughTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * A reply about reaching ILAS cites the page it is about, and only that.
 *
 * How to apply, who qualifies, the Legal Advice Line, the offices, one
 * office's details, the services overview and the donation page are written
 * text about one page of the site. They used to be given the top three search
 * results for the visitor's sentence as their sources: "How do I apply for
 * help?" cited Social Security, Medicaid and Personal Safety, and because
 * those pages were old the visitor was shown an out-of-date notice under a
 * reply that cited nothing on screen (site lead's review, 16 December 2026).
 *
 * The replies here come from the real reply builder, with no search results,
 * and go through the same refusal check and citation step as a live reply.
 */
#[Group('ilas_site_assistant')]
final class OwnPageCitationTest extends TestCase {

  /**
   * The gate decision when a search found nothing.
   */
  private const NO_RESULTS_GATE = [
    'confidence' => 0.49,
    'reason_code' => FallbackGate::REASON_NO_RESULTS,
  ];

  private const BOISE = [
    'slug' => 'boise',
    'name' => 'Boise',
    'address' => '1447 S. Tyrell Lane, Boise 83706',
    'phone' => '208-746-7541',
    'phone_secondary' => '',
    'email' => 'contact@idaholegalaid.org',
    'hours' => 'Monday, Tuesday, and Thursday: 8:30 a.m. to 4:30 p.m.; Friday: 8:30 a.m. to 3:00 p.m.',
    'url' => '/contact/offices/boise',
    'poisoned' => FALSE,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $container = new ContainerBuilder();
    $container->set('string_translation', new PassThroughTranslation());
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
   * Each reply cites the page its main button opens, and is not refused.
   */
  #[DataProvider('repliesAboutReachingIlas')]
  public function testReplyCitesItsOwnPage(string $intent, string $message, string $type, string $page): void {
    $page = ilas_site_assistant_get_canonical_urls()[$page] ?? $page;
    $controller = $this->controller();
    $reply = $this->reply($controller, $intent, $message);

    $this->assertSame($type, $reply['type'], "Reply type for \"$message\"");
    $this->assertArrayNotHasKey('results', $reply, 'The reply builder attaches no search results');
    $this->assertSame($page, $reply['primary_action']['url'] ?? NULL, 'The main button opens the page the reply is about');

    $after = $this->invoke($controller, 'applyGroundingRefusal', $reply, self::NO_RESULTS_GATE, $message, 'req-1');
    $this->assertSame($type, $after['type'], 'A reply about reaching ILAS is not refused for having no search results');
    $this->assertSame($reply['message'], $after['message']);

    $contract = $this->invoke($controller, 'assembleContractFields', $after, self::NO_RESULTS_GATE, 'normal');
    $this->assertSame([
      [
        'title' => (string) $reply['primary_action']['label'],
        'url' => $page,
        'source' => 'own_page',
        'supported' => TRUE,
      ],
    ], $contract['citations']);
  }

  /**
   * The replies, as intent, message, reply type and the page they are about.
   *
   * The page is a key of the canonical URL list, or a path.
   *
   * @return array<string, array{string, string, string, string}>
   *   Cases keyed by a readable name.
   */
  public static function repliesAboutReachingIlas(): array {
    return [
      'how to apply' => ['apply', 'How do I apply for help?', 'apply_cta', 'apply'],
      'who qualifies' => ['eligibility', 'Do I qualify?', 'eligibility', 'apply'],
      'the advice line' => ['hotline', 'How do I reach the Legal Advice Line?', 'navigation', 'hotline'],
      'the offices' => ['offices', 'Where are your offices?', 'navigation', 'offices'],
      'one office' => ['offices', 'What is the Boise office address?', 'office_location', 'offices'],
      'services overview' => ['services', 'Tell me about Idaho Legal Aid', 'services_overview', 'services'],
      'donating' => ['donate', 'How can I donate?', 'navigation', 'donate'],
    ];
  }

  /**
   * Search results, when a reply has them, are its citations.
   *
   * A navigation reply about a topic still receives results, and then cites
   * those and not its own page a second time.
   */
  public function testReplyWithSearchResultsCitesThose(): void {
    $controller = $this->controller();
    $reply = $this->reply($controller, 'hotline', 'How do I reach the Legal Advice Line?');
    $reply['results'] = [
      [
        'id' => 'node:42',
        'title' => 'Tips for a Productive Call',
        'url' => '/legal-advice-line/tips',
        'source_class' => 'resource_lexical',
      ],
    ];

    $contract = $this->invoke($controller, 'assembleContractFields', $reply, NULL, 'normal');

    $this->assertSame(['/legal-advice-line/tips'], array_column($contract['citations'], 'url'));
    $this->assertNotContains('own_page', array_column($contract['citations'], 'source'));
  }

  /**
   * An answer that is not about one page is still refused with nothing to cite.
   */
  public function testAnAnswerFromSearchWithNothingToCiteIsStillRefused(): void {
    $controller = $this->controller();
    $reply = [
      'type' => 'faq',
      'message' => 'Here is what I found.',
      'primary_action' => ['label' => 'Browse FAQs', 'url' => $this->canonical('faq')],
      'reason_code' => 'faq_no_match',
    ];

    $after = $this->invoke($controller, 'applyGroundingRefusal', $reply, self::NO_RESULTS_GATE, 'what is a writ', 'req-1');

    $this->assertSame('clarify_no_grounding', $after['type']);
  }

  /**
   * The own-page list and the search list name different replies.
   *
   * A type in both would be searched for first and never reach its own page,
   * which is how the unrelated sources came about. `navigation` is the one
   * shared type, and the augmenter searches for it only when it has a topic.
   */
  public function testOwnPageTypesAreNotSearchedFor(): void {
    $own_page_types = (new \ReflectionClassConstant(AssistantApiController::class, 'OWN_PAGE_CITATION_TYPES'))->getValue();
    $topic_only_types = (new \ReflectionClassConstant(RetrievalAugmenter::class, 'TOPIC_HINT_REQUIRED_TYPES'))->getValue();
    $module = dirname(__DIR__, 3);

    foreach ([
      $module . '/config/install/ilas_site_assistant.settings.yml',
      dirname($module, 4) . '/config/ilas_site_assistant.settings.yml',
    ] as $path) {
      $searched = Yaml::parseFile($path)['retrieve_first']['intent_types'];
      $in_both = array_values(array_intersect($own_page_types, $searched));
      $this->assertSame([], array_values(array_diff($in_both, $topic_only_types)), "$path searches for a reply that cites its own page");
    }
  }

  /**
   * The main button leaves the site: the reply's own URL is cited instead.
   */
  public function testReplyWhoseButtonLeavesTheSiteCitesItsOwnUrl(): void {
    $contract = $this->invoke($this->controller(), 'assembleContractFields', [
      'type' => 'apply_cta',
      'message' => 'You can apply online, by phone or in person.',
      'primary_action' => ['label' => 'Start online application', 'url' => 'https://example.com/intake'],
      'url' => $this->canonical('apply'),
      'cta' => 'Apply for Help',
    ], NULL, 'normal');

    $this->assertSame([
      [
        'title' => 'Apply for Help',
        'url' => $this->canonical('apply'),
        'source' => 'own_page',
        'supported' => TRUE,
      ],
    ], $contract['citations']);
  }

  /**
   * A clarifying question states nothing, so it cites nothing.
   *
   * "What are the hours for the Legal Advice Line?" was answered with "How
   * would you like to reach us?" and cited a page under the title of its
   * placeholder button, "Best Match".
   */
  public function testClarifyingQuestionCitesNothing(): void {
    $contract = $this->invoke($this->controller(), 'assembleContractFields', [
      'type' => 'navigation',
      'response_mode' => 'clarify',
      'message' => 'How would you like to reach us?',
      'primary_action' => ['label' => 'Best Match', 'url' => $this->canonical('hotline')],
      'url' => $this->canonical('hotline'),
      'reason_code' => 'clarification_needed',
    ], NULL, 'normal');

    $this->assertSame([], $contract['citations']);
  }

  /**
   * Builds a reply the way a live request does, without search results.
   *
   * The reply builder, then the step that points a page-bound reply's main
   * button at its canonical page (AssistantApiController::message()).
   */
  private function reply(AssistantApiController $controller, string $intent_type, string $message): array {
    $intent = ['type' => $intent_type, 'confidence' => 0.9];
    $reply = $this->invoke($controller, 'processIntent', $intent, $message, [], 'req-1', [], []);
    $builder = new ResponseBuilder(ilas_site_assistant_get_canonical_urls(), new TopIntentsPack());
    return $builder->enforceHardRouteUrlWithOverrideIntent($reply, $intent, NULL);
  }

  /**
   * Returns a canonical URL from the test fixtures.
   */
  private function canonical(string $key): string {
    return (string) ilas_site_assistant_get_canonical_urls()[$key];
  }

  /**
   * Calls a non-public controller method.
   */
  private function invoke(AssistantApiController $controller, string $method, mixed ...$args): array {
    $reflection = new \ReflectionMethod(AssistantApiController::class, $method);
    $reflection->setAccessible(TRUE);
    $result = $reflection->invoke($controller, ...$args);
    $this->assertIsArray($result);
    return $result;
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
   * Builds the controller with the real reply builder and one office.
   */
  private function controller(): AssistantApiController {
    $directory = new class(['boise' => self::BOISE]) extends OfficeDirectory {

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

    return new AssistantApiController(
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
      source_governance: new SourceGovernanceService(
        $this->configFactory([]),
        $this->createStub(StateInterface::class),
        new NullLogger(),
      ),
    );
  }

}
