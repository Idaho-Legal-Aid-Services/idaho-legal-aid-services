<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\AcronymExpander;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\AssistantFlowRunner;
use Drupal\ilas_site_assistant\Service\ConversationContextSummary;
use Drupal\ilas_site_assistant\Service\Disambiguator;
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\FollowUpSearch;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\KeywordExtractor;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\NavigationIntent;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\ResponseGrounder;
use Drupal\ilas_site_assistant\Service\RetrievalAugmenter;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\SourceGovernanceService;
use Drupal\ilas_site_assistant\Service\TopicResolver;
use Drupal\ilas_site_assistant\Service\TopicRouter;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use Drupal\ilas_site_assistant\Service\TypoCorrector;
use Drupal\ilas_site_assistant\Service\VoyageReranker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Whole conversations in which a message leans on the assistant's last reply.
 *
 * The router, the gate, the safety and policy filters and the follow-up search
 * are real; only the search index and the language model are replaced.
 */
#[Group('ilas_site_assistant')]
final class ConversationMemoryContractTest extends TestCase {

  private const CONVERSATION = 'a40babea-b20a-4bdb-9287-bc3db065683c';

  /**
   * What the language model answers, or NULL when it is switched off.
   */
  private ?string $modelAnswer = 'unknown';

  /**
   * The earlier turns given to the model, one entry per call.
   *
   * @var array<int, array>
   */
  private array $modelContexts = [];

  /**
   * Every query sent to the page search.
   *
   * @var string[]
   */
  private array $queries = [];

  /**
   * Pages by the word a query must contain to find them.
   *
   * @var array<string, array>
   */
  private array $pages = [];

  /**
   * FAQ entries by the word a query must contain to find them.
   *
   * @var array<string, array>
   */
  private array $faqs = [];

  /**
   * The controller under test.
   */
  private AssistantApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/controller_test_bootstrap.php';

    $settings = [
      'rate_limit_per_minute' => 100,
      'rate_limit_per_hour' => 1000,
      'enable_faq' => TRUE,
      'enable_resources' => TRUE,
      'enable_logging' => FALSE,
      'langfuse.environment' => 'test',
      'langfuse.enabled' => FALSE,
      'retrieve_first' => ['enabled' => TRUE, 'intent_types' => ['topic', 'escalation'], 'max_results' => 3],
    ];
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      fn(string $key): mixed => $key === 'llm.enabled' ? $this->modelAnswer !== NULL : ($settings[$key] ?? NULL)
    );
    $config_factory = $this->createStub(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config);

    $translation = $this->createStub(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn($markup) => $markup->getUntranslatedString());

    $module_path = dirname(__DIR__, 3);
    $container = new ContainerBuilder();
    $container->set('logger.factory', new class {

      /**
       * Returns a null logger for any channel.
       */
      public function get(string $channel): NullLogger {
        return new NullLogger();
      }

    });
    $container->set('string_translation', $translation);
    $container->set('config.factory', $config_factory);
    $container->set('extension.list.module', new class($module_path) {

      public function __construct(private string $modulePath) {}

      /**
       * Returns the module directory.
       */
      public function getPath(string $module): string {
        return $this->modulePath;
      }

    });
    \Drupal::setContainer($container);

    $this->pages = [
      'debt' => [
        ['id' => 'faq_1', 'title' => 'Answering a Debt Lawsuit', 'url' => '/faq#answer', 'score' => 90, 'description' => 'You have 21 days to answer a debt lawsuit in Idaho.'],
        ['id' => 'faq_2', 'title' => 'Garnishment', 'url' => '/faq#garnishment', 'score' => 80, 'description' => 'What a creditor can take from a paycheck.'],
      ],
      'plaintiff' => [
        ['id' => 'faq_3', 'title' => 'Words Used in Court', 'url' => '/faq#words', 'score' => 90, 'description' => 'The plaintiff starts the case. The defendant is the person being sued.'],
      ],
    ];
    $this->controller = $this->buildController($config_factory, $module_path);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Follow-ups on a topic are searched with the topic, not met with its card.
   */
  public function testFollowUpsAreSearchedWithTheTopic(): void {
    $first = $this->say('a debt collector is suing me');
    $second = $this->say('how long do I have');

    $this->assertNotSame('resources', $first['type'], 'The first reply is the topic itself.');
    $this->assertSame('resources', $second['type']);
    $this->assertSame(['/faq#answer', '/faq#garnishment'], array_column($second['results'], 'url'));
    $this->assertStringContainsString('debt', end($this->queries));
    $this->assertStringContainsString('how long do I have', end($this->queries));
  }

  /**
   * "The second one" is the second page of the last list.
   */
  public function testAPageCanBePointedAt(): void {
    $this->say('a debt collector is suing me');
    $this->say('how long do I have');
    $reply = $this->say('tell me more about the second one');

    $this->assertSame('shown_page', $reply['type']);
    $this->assertStringContainsString('Garnishment', $reply['message']);
    $this->assertStringContainsString('What a creditor can take from a paycheck.', $reply['message']);
    $this->assertContains('/faq#garnishment', array_column($reply['buttons'], 'url'));
    $this->assertSame(['/faq#garnishment'], array_column($reply['citations'], 'url'));
  }

  /**
   * The chat window prints text, so a title is not sent as HTML.
   */
  public function testAPageIsQuotedAsPlainText(): void {
    $this->pages['debt'][1] = ['title' => "What's Garnishment & Who Can Do It?", 'description' => "A creditor can't take it all."] + $this->pages['debt'][1];
    $this->say('a debt collector is suing me');
    $this->say('how long do I have');

    $this->assertSame("From “What's Garnishment & Who Can Do It?”: A creditor can't take it all.", $this->say('the second one')['message']);
  }

  /**
   * A page that tells the reader what to do is linked, not quoted.
   */
  public function testAPageThatReadsLikeAdviceIsOnlyLinked(): void {
    $this->pages['debt'][1]['description'] = 'You should file an answer with the court right away.';
    $this->say('a debt collector is suing me');
    $this->say('how long do I have');
    $reply = $this->say('the second one');

    $this->assertSame('shown_page', $reply['type']);
    $this->assertStringContainsString('Garnishment', $reply['message']);
    $this->assertStringNotContainsString('You should', $reply['message']);
    $this->assertContains('/faq#garnishment', array_column($reply['buttons'], 'url'));
  }

  /**
   * After "different question", the old topic stays out of the search.
   */
  public function testALeftTopicStaysLeft(): void {
    $this->say('a debt collector is suing me');
    $this->say('different question: what does plaintiff mean');
    $reply = $this->say('and defendant');

    $this->assertSame(['/faq#words'], array_column($reply['results'] ?? [], 'url'));
  }

  /**
   * "Anything else?" after a crisis reply repeats the numbers, once.
   */
  public function testAnythingElseAfterACrisisRepeatsTheNumbers(): void {
    $this->say('a debt collector is suing me');
    $crisis = $this->say('I want to kill myself');
    $this->assertSame('crisis', $crisis['escalation_type']);

    $reply = $this->say('anything else?');
    $this->assertSame('escalation', $reply['type']);
    $this->assertStringContainsString('988', $reply['message']);
    $this->assertStringContainsString('911', $reply['message']);
    $this->assertStringContainsString('Legal Advice Line', $reply['message']);
    $this->assertSame([], $reply['results'] ?? []);
    $this->assertSame(['tel:988', 'tel:911', '/Legal-Advice-Line'], array_slice(array_column($reply['buttons'], 'url'), 0, 3));

    $this->assertStringNotContainsString('988', $this->say('anything else?')['message']);
  }

  /**
   * No pages come with the repeated numbers, whatever the search finds.
   */
  public function testNoPagesComeWithTheRepeatedNumbers(): void {
    $this->pages['anything'] = [['id' => 'node_9', 'title' => 'End of Life Planning', 'url' => '/end-of-life', 'score' => 20, 'description' => 'Plan ahead.']];
    $this->say('a debt collector is suing me');
    $this->say('my husband is hitting me right now');
    $reply = $this->say('anything else?');

    $this->assertStringContainsString('1-800-799-7233', $reply['message']);
    $this->assertSame([], array_merge($reply['results'] ?? [], $reply['citations'] ?? [], $reply['sources'] ?? []));
  }

  /**
   * "Anything else?" lists pages that were not shown yet, then says so.
   */
  public function testMoreMeansPagesNotShownYet(): void {
    $this->say('a debt collector is suing me');
    $this->say('how long do I have');
    $this->pages['debt'][] = ['id' => 'faq_4', 'title' => 'Small Claims', 'url' => '/small-claims', 'score' => 70, 'description' => 'About small claims court.'];

    $more = $this->say('anything else?');
    $none = $this->say('show me more');

    $this->assertSame(['/small-claims'], array_column($more['results'], 'url'));
    $this->assertSame('no_more_pages', $none['type']);
    $this->assertContains('/Legal-Advice-Line', array_column($none['buttons'], 'url'));
  }

  /**
   * A short message without a topic is searched with the question before it.
   */
  public function testAShortMessageIsReadWithTheQuestionBefore(): void {
    $this->say('what does plaintiff mean');
    $reply = $this->say('and defendant');

    $this->assertSame('resources', $reply['type']);
    $this->assertSame(['/faq#words'], array_column($reply['results'], 'url'));
  }

  /**
   * Pages that fit are shown when the language model cannot place a message.
   */
  public function testPagesAreShownWhenTheModelFails(): void {
    $reply = $this->say('the plaintiff in this lawsuit sent me strange papers yesterday');

    $this->assertCount(1, $this->modelContexts, 'The model was asked.');
    $this->assertSame('resources', $reply['type']);
    $this->assertSame(['/faq#words'], array_column($reply['results'], 'url'));
  }

  /**
   * The same holds while the language model is switched off.
   */
  public function testPagesAreShownWhileTheModelIsOff(): void {
    $this->modelAnswer = NULL;
    $reply = $this->say('the plaintiff in this lawsuit sent me strange papers yesterday');

    $this->assertSame([], $this->modelContexts);
    $this->assertSame(['/faq#words'], array_column($reply['results'] ?? [], 'url'));
  }

  /**
   * When the model says a message is too vague, the visitor is asked.
   */
  public function testAVagueMessageIsStillAskedAbout(): void {
    $this->modelAnswer = 'clarify';
    $reply = $this->say('the plaintiff in this lawsuit sent me strange papers yesterday');

    $this->assertSame([], $reply['results'] ?? []);
    $this->assertNotSame('resources', $reply['type']);
  }

  /**
   * The model reads a message together with the turns before it.
   */
  public function testTheModelIsToldTheEarlierTurns(): void {
    $this->say('what does plaintiff mean');
    $this->say('yesterday afternoon someone left strange papers under my windshield');

    $context = end($this->modelContexts);
    $this->assertSame('what does plaintiff mean', $context[0]['visitor'] ?? NULL);
    $this->assertNotSame('', $context[0]['reply'] ?? '');
  }

  /**
   * A whole sentence does not get the pages of the question before it.
   */
  public function testASentenceIsSearchedOnItsOwn(): void {
    $this->say('what does plaintiff mean');
    $reply = $this->say('yesterday afternoon someone left strange papers under my windshield');

    $this->assertSame([], $reply['results'] ?? []);
  }

  /**
   * An urgent message is not searched for later or sent to the model.
   *
   * Crisis messages leave earlier and are never saved. Messages with an urgent
   * sign, such as a court date tomorrow, are.
   */
  public function testAnUrgentMessageIsNotReused(): void {
    $this->say('my court date is tomorrow');
    $this->queries = [];
    $this->say('anything else?');
    $this->say('yesterday afternoon someone left strange papers under my windshield');

    $this->assertNotSame([], $this->modelContexts, 'The model was asked about the last message.');
    $this->assertStringNotContainsString('court date', implode(' ', $this->queries));
    $this->assertStringNotContainsString('court date', (string) json_encode($this->modelContexts));
  }

  /**
   * FAQs that only share a word with the question are not given as an answer.
   */
  public function testWeakFaqMatchesAreNotAnAnswer(): void {
    $this->faqs['towed'] = [
      ['id' => 'faq_8', 'question' => 'Vehicle Repossession', 'answer' => 'When a lender takes a car.', 'url' => '/faq#repossession', 'score' => 28],
    ];
    $reply = $this->say('what does it mean that my car got towed');

    $this->assertSame([], $reply['results'] ?? []);
    $this->assertStringContainsString('describe your legal issue in a bit more detail', $reply['message']);
    $this->assertNotSame([], $reply['buttons']);

    // Another page that fits is still found.
    $this->pages['towed'] = [
      ['id' => 'node_9', 'title' => 'Towed Cars', 'url' => '/towed', 'score' => 80, 'description' => 'Getting a towed car back.'],
    ];
    $this->assertSame(['/towed'], array_column($this->say('what does it mean that my truck got towed')['results'], 'url'));
  }

  /**
   * FAQs that fit stay, without the weaker ones beside them.
   */
  public function testFittingFaqsStay(): void {
    $this->faqs['pro bono'] = [
      ['id' => 'faq_5', 'question' => 'What do "Pro Bono" and "Pro Se" mean?', 'answer' => 'Pro bono means free.', 'url' => '/faq#pro-bono', 'score' => 60],
      ['id' => 'faq_6', 'question' => 'Credit Repair', 'answer' => 'About credit.', 'url' => '/faq#credit', 'score' => 30],
    ];
    $reply = $this->say('what does pro bono mean');

    $this->assertSame('faq', $reply['type']);
    $this->assertSame(['/faq#pro-bono'], array_column($reply['results'], 'url'));
  }

  /**
   * Matches by words stay when the vector search finds nothing.
   */
  public function testWordMatchesStayWhenTheVectorSearchIsDown(): void {
    $this->faqs['pro bono'] = [
      ['id' => 'faq_5', 'question' => 'What do "Pro Bono" and "Pro Se" mean?', 'answer' => 'Pro bono means free.', 'url' => '/faq#pro-bono', 'score' => NULL, 'source_class' => 'faq_lexical'],
    ];

    $this->assertSame(['/faq#pro-bono'], array_column($this->say('what does pro bono mean')['results'], 'url'));
  }

  /**
   * A topic's answer lists the pages that fit, and they can be pointed at.
   */
  public function testATopicListsItsPages(): void {
    $this->pages['divorce'] = [
      ['id' => 'node_1', 'title' => 'Divorce Forms', 'url' => '/divorce/forms', 'score' => 60, 'description' => 'Court forms.'],
      ['id' => 'node_2', 'title' => 'Community Property', 'url' => '/divorce/property', 'score' => 50, 'description' => 'What is shared.'],
      ['id' => 'node_3', 'title' => 'Annual Status Report', 'url' => '/report', 'score' => 20, 'description' => 'For a minor.'],
    ];
    $reply = $this->say('I need help with a divorce');

    $this->assertSame('topic', $reply['type']);
    $this->assertSame(['Divorce Forms', 'Community Property'], array_column($reply['topic_pages'], 'title'));
    $this->assertCount(3, $reply['results'], 'What the reply cites is unchanged.');
    $this->assertStringContainsString('Community Property', $this->say('tell me more about the second one')['message']);
  }

  /**
   * A reply leaves with the paragraphs it was written with.
   */
  public function testParagraphsReachTheVisitor(): void {
    $this->assertMatchesRegularExpression('/closed on holidays\.\n\nEach office/', $this->say('what are your hours')['message']);
  }

  /**
   * "The buttons are not showing" after a forms menu gets the forms links.
   */
  public function testAMenuThatDoesNotShowIsReplacedByItsLinks(): void {
    $this->assertSame('forms_inventory', $this->say('show me all forms')['type']);
    $reply = $this->say('the buttons are not showing');

    $this->assertSame('ui_troubleshooting', $reply['type']);
    $this->assertStringContainsString('direct links to our form categories', $reply['message']);
  }

  /**
   * Sends a message in the conversation and returns the reply.
   */
  private function say(string $message): array {
    $response = $this->controller->message(Request::create(
      '/assistant/api/message',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: (string) json_encode(['message' => $message, 'conversation_id' => self::CONVERSATION]),
    ));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $reply = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $internal = array_filter(array_keys($reply), static fn(string $key): bool => str_starts_with($key, '_'));
    $this->assertSame([], $internal, 'Internal notes stay on the server.');

    return $reply;
  }

  /**
   * Builds the controller around the real routing services.
   */
  private function buildController(ConfigFactoryInterface $config_factory, string $module_path): AssistantApiController {
    $topic_router = new TopicRouter();
    $acronyms = new AcronymExpander(NULL);
    $pack = new TopIntentsPack(NULL);
    $topic_cache = new MemoryBackend(new Time());
    $topic_cache->set(TopicResolver::CACHE_ID, []);
    $topic_resolver = (new \ReflectionClass(TopicResolver::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(TopicResolver::class, 'cache'))->setValue($topic_resolver, $topic_cache);
    $router = new IntentRouter(
      $config_factory,
      $topic_resolver,
      new KeywordExtractor(new NullBackend('test'), $acronyms, new TypoCorrector(NULL, $topic_router, $acronyms)),
      $topic_router,
      NavigationIntent::fromYaml($module_path . '/config/routing/navigation_pages.yml'),
      new Disambiguator(),
      $pack,
    );

    $faq_index = $this->createStub(FaqIndex::class);
    $faq_index->method('search')->willReturnCallback(function (string $query): array {
      foreach ($this->faqs as $word => $entries) {
        if (str_contains(mb_strtolower($query), $word)) {
          return array_map(static fn(array $entry): array => $entry + ['source_class' => 'passage_vector'], $entries);
        }
      }
      return [];
    });
    $faq_index->method('getById')->willReturn(NULL);
    $resource_finder = $this->createStub(ResourceFinder::class);
    $resource_finder->method('findResources')->willReturnCallback(function (string $query): array {
      $this->queries[] = $query;
      foreach ($this->pages as $word => $pages) {
        $titles = array_column($pages, 'title');
        if (str_contains(mb_strtolower($query), $word) || in_array($query, $titles, TRUE)) {
          return array_map(static fn(array $page): array => $page + ['source_class' => 'resource_vector'], $pages);
        }
      }
      return [];
    });

    $model = $this->createStub(LlmEnhancer::class);
    $model->method('isEnabled')->willReturnCallback(fn(): bool => $this->modelAnswer !== NULL);
    $model->method('classifyIntent')->willReturnCallback(
      function (string $query, string $intent = 'unknown', ?string $user = NULL, array $admission = [], array $previous = []): string {
        $this->modelContexts[] = $previous;
        return (string) $this->modelAnswer;
      }
    );

    $flood = $this->createStub(FloodInterface::class);
    $flood->method('isAllowed')->willReturn(TRUE);
    $flow_runner = $this->createStub(AssistantFlowRunner::class);
    $flow_runner->method('evaluatePending')->willReturn(['status' => 'continue']);
    $flow_runner->method('evaluatePostResponse')->willReturn(['status' => 'continue']);
    $policy_filter = new PolicyFilter($config_factory);
    $safety_classifier = new SafetyClassifier($config_factory);
    $cache = new MemoryBackend(new Time());

    $controller = new AssistantApiController(
      $config_factory,
      $router,
      $faq_index,
      $resource_finder,
      $policy_filter,
      $this->createStub(AnalyticsLogger::class),
      $model,
      new FallbackGate($config_factory, NULL, $model),
      $flood,
      $cache,
      new NullLogger(),
      assistant_flow_runner: $flow_runner,
      response_grounder: new ResponseGrounder(),
      safety_classifier: $safety_classifier,
      safety_response_templates: new SafetyResponseTemplates(),
      selection_registry: new SelectionRegistry($pack),
      selection_state_store: new SelectionStateStore($cache),
      pre_routing_decision_engine: new PreRoutingDecisionEngine($policy_filter, $safety_classifier),
      conversation_context_summary: new ConversationContextSummary(),
      top_intents_pack: $pack,
      source_governance: new SourceGovernanceService($config_factory, $this->createStub(StateInterface::class), new NullLogger()),
      retrieval_augmenter: new RetrievalAugmenter($config_factory, $faq_index, $resource_finder, new NullLogger(), $pack),
    );
    $reranker = $this->createStub(VoyageReranker::class);
    $reranker->method('rerank')->willReturnCallback(static fn(string $query, array $items): array => [
      'items' => $items,
      'meta' => ['attempted' => TRUE, 'applied' => TRUE, 'fallback_reason' => NULL],
    ]);
    $controller->setFollowUpSearch(new FollowUpSearch($config_factory, $faq_index, $resource_finder, new NullLogger(), $reranker));

    return $controller;
  }

}
