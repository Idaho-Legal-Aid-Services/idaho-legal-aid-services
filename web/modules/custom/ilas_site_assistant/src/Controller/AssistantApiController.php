<?php

namespace Drupal\ilas_site_assistant\Controller;

use Sentry\State\Scope;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\ilas_site_assistant\Exception\RetrievalDependencyUnavailableException;
use Drupal\ilas_site_assistant\RequestInput;
use Drupal\ilas_site_assistant\Service\AdviceLineSchedule;
use Drupal\ilas_site_assistant\Service\ContactReplyBuilder;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\AssistantFlowRunner;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\LlmEvalTrafficPolicy;
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FallbackTreeEvaluator;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\RequestTrustInspector;
use Drupal\ilas_site_assistant\Service\AssistantReadEndpointGuard;
use Drupal\ilas_site_assistant\Service\ResponseGrounder;
use Drupal\ilas_site_assistant\Service\PostGenerationLegalAdviceDetector;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\GapReviewDecider;
use Drupal\ilas_site_assistant\Service\InputNormalizer;
use Drupal\ilas_site_assistant\Service\PersonalDetailsStep;
use Drupal\ilas_site_assistant\Service\PiiRedactor;
use Drupal\ilas_site_assistant\Service\PlainReplyText;
use Drupal\ilas_site_assistant\Service\HistoryIntentResolver;
use Drupal\ilas_site_assistant\Service\ConversationContextSummary;
use Drupal\ilas_site_assistant\Service\ResponseBuilder;
use Drupal\ilas_site_assistant\Service\TelemetrySchema;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use Drupal\ilas_site_assistant\Service\TurnClassifier;
use Drupal\ilas_site_assistant\Service\OfficeLocationResolver;
use Drupal\ilas_site_assistant\Service\ObservabilityPayloadMinimizer;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\OutOfScopeResponseTemplates;
use Drupal\ilas_site_assistant\Service\PerformanceMonitor;
use Drupal\ilas_site_assistant\Service\RetrievalTraceTags;
use Drupal\ilas_site_assistant\Service\SentryStageSpan;
use Drupal\ilas_site_assistant\Service\SafetyViolationTracker;
use Drupal\ilas_site_assistant\Service\ConversationLogger;
use Drupal\ilas_site_assistant\Service\AbTestingService;
use Drupal\ilas_site_assistant\Service\AssistantSessionBootstrapGuard;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\PassageRetriever;
use Drupal\ilas_site_assistant\Service\PdfGuideFinder;
use Drupal\ilas_site_assistant\Service\NamedSource;
use Drupal\ilas_site_assistant\Service\NamedSourceLookup;
use Drupal\ilas_site_assistant\Service\OtherJurisdiction;
use Drupal\ilas_site_assistant\Service\QuickButtonPipeline;
use Drupal\ilas_site_assistant\Service\SeveralProblems;
use Drupal\ilas_site_assistant\Service\SituationReplyBuilder;
use Drupal\ilas_site_assistant\Service\TimePressure;
use Drupal\ilas_site_assistant\Service\LangfuseTracer;
use Drupal\ilas_site_assistant\Service\SourceGovernanceService;
use Drupal\ilas_site_assistant\Service\RetrievalConfigurationService;
use Drupal\ilas_site_assistant\Service\RetrievalAugmenter;
use Drupal\ilas_site_assistant\Service\GroundedAnswerGenerator;
use Drupal\ilas_site_assistant\Service\VectorIndexHygieneService;
use Drupal\ilas_site_assistant\Service\VoyageReranker;
use Drupal\Component\Uuid\Php as UuidGenerator;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Site\Settings;
use Drupal\ilas_site_assistant\Service\EnvironmentDetector;
use Drupal\ilas_site_assistant\Service\FollowUpSearch;
use Drupal\ilas_site_assistant\Service\HousingEvictionContinuityDecider;
use Drupal\ilas_site_assistant\Service\OfficeDirectory;
use Drupal\ilas_site_assistant\Service\ReplyMemory;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for Site Assistant API endpoints.
 */
class AssistantApiController extends ControllerBase {

  /**
   * Default security headers for all JSON responses.
   */
  const SECURITY_HEADERS = [
    'X-Content-Type-Options' => 'nosniff',
    'Cache-Control' => 'no-store',
  ];

  /**
   * Clarify-loop threshold before deterministic loop-break fallback.
   */
  const CLARIFY_LOOP_THRESHOLD = 3;

  /**
   * TTL for conversation cache entries (seconds).
   */
  const CONVERSATION_STATE_TTL = 1800;

  /**
   * Public API allowlist for FAQ search results.
   */
  private const FAQ_SEARCH_PUBLIC_FIELDS = ['id', 'question', 'answer', 'url'];

  /**
   * Public API allowlist for FAQ ID lookup results.
   */
  private const FAQ_ID_PUBLIC_FIELDS = ['id', 'question', 'answer', 'url'];

  /**
   * Public API allowlist for FAQ category browse results.
   */
  private const FAQ_CATEGORY_PUBLIC_FIELDS = ['name', 'count'];

  /**
   * Reply types that are written text about one page of the site.
   *
   * With no search results, these replies cite the page their main button
   * opens. They receive search results only when the visitor's question
   * names a legal topic: every type here must also be in
   * RetrievalAugmenter::TOPIC_HINT_REQUIRED_TYPES.
   */
  private const OWN_PAGE_CITATION_TYPES = [
    'apply_cta',
    'eligibility',
    'services_overview',
    'office_location',
    'navigation',
  ];

  /**
   * Safe fallback for post-generation safety replacement.
   */
  private const POST_GENERATION_SAFE_FALLBACK = 'I found some information that may help. For guidance specific to your situation, please contact our Legal Advice Line or apply for help.';

  /**
   * Intents about the assistant's own replies, which carry what they need.
   */
  private const REPLY_REFERENCE_INTENTS = ['shown_page', 'more_pages', 'context_pages', 'crisis_follow_up'];

  /**
   * Authoritative request-context quick actions accepted by /message.
   */
  const REQUEST_CONTEXT_QUICK_ACTIONS = [
    'apply' => 'apply_for_help',
    'hotline' => 'legal_advice_line',
    'forms' => 'forms_finder',
    'guides' => 'guides_finder',
    'faq' => 'faq',
    'topics' => 'services_overview',
  ];

  /**
   * Header used by private diagnostics callers.
   */
  private const DIAGNOSTICS_TOKEN_HEADER = 'X-ILAS-Observability-Key';

  /**
   * Optional header that requests sanitized diagnostics metadata.
   */
  private const DIAGNOSTICS_INCLUDE_HEADER = 'X-ILAS-Diagnostics';

  /**
   * Runtime settings key for the diagnostics token.
   */
  private const DIAGNOSTICS_TOKEN_SETTINGS_KEY = 'ilas_assistant_diagnostics_token';

  /**
   * Environment variable fallback for the diagnostics token.
   */
  private const DIAGNOSTICS_TOKEN_ENV = 'ILAS_ASSISTANT_DIAGNOSTICS_TOKEN';

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The intent router service.
   *
   * @var \Drupal\ilas_site_assistant\Service\IntentRouter
   */
  protected $intentRouter;

  /**
   * The FAQ index service.
   *
   * @var \Drupal\ilas_site_assistant\Service\FaqIndex
   */
  protected $faqIndex;

  /**
   * FAQ search results for the message being handled, keyed by limit + query.
   *
   * @var array<string, array>
   */
  private array $faqSearchMemo = [];

  /**
   * What the quick-button pipeline needs to know about the current turn.
   *
   * 'just_used' is the action id of the button the user clicked to send this
   * message, if any. Reset at the start of every message().
   *
   * @var array<string, string>
   */
  private array $quickButtonContext = [];

  /**
   * The most recent Voyage rerank meta payload (per-request).
   *
   * @var array<string, mixed>|null
   */
  protected ?array $lastRerankMeta = NULL;

  /**
   * The resource finder service.
   *
   * @var \Drupal\ilas_site_assistant\Service\ResourceFinder
   */
  protected $resourceFinder;

  /**
   * The policy filter service.
   *
   * @var \Drupal\ilas_site_assistant\Service\PolicyFilter
   */
  protected $policyFilter;

  /**
   * The analytics logger service.
   *
   * @var \Drupal\ilas_site_assistant\Service\AnalyticsLogger
   */
  protected $analyticsLogger;

  /**
   * The LLM enhancer service.
   *
   * @var \Drupal\ilas_site_assistant\Service\LlmEnhancer
   */
  protected $llmEnhancer;

  /**
   * The fallback gate service.
   *
   * @var \Drupal\ilas_site_assistant\Service\FallbackGate
   */
  protected $fallbackGate;

  /**
   * The response grounder service.
   *
   * @var \Drupal\ilas_site_assistant\Service\ResponseGrounder|null
   */
  protected $responseGrounder;

  /**
   * Finds PDFs to offer next to an answer; NULL when not available.
   *
   * @var \Drupal\ilas_site_assistant\Service\PdfGuideFinder|null
   */
  protected ?PdfGuideFinder $pdfGuideFinder = NULL;

  /**
   * Tells whether the site mentions a form or law asked for by name.
   *
   * @var \Drupal\ilas_site_assistant\Service\NamedSourceLookup|null
   */
  protected ?NamedSourceLookup $namedSourceLookup = NULL;

  /**
   * The retrieval augmenter service (retrieve-first).
   *
   * @var \Drupal\ilas_site_assistant\Service\RetrievalAugmenter|null
   */
  protected $retrievalAugmenter;

  /**
   * Grounded answer generator (TOVR-18), optional.
   *
   * @var \Drupal\ilas_site_assistant\Service\GroundedAnswerGenerator|null
   */
  protected ?GroundedAnswerGenerator $groundedAnswerGenerator = NULL;

  /**
   * The safety classifier service.
   *
   * @var \Drupal\ilas_site_assistant\Service\SafetyClassifier|null
   */
  protected $safetyClassifier;

  /**
   * The safety response templates service.
   *
   * @var \Drupal\ilas_site_assistant\Service\SafetyResponseTemplates|null
   */
  protected $safetyResponseTemplates;

  /**
   * The out-of-scope classifier service.
   *
   * @var \Drupal\ilas_site_assistant\Service\OutOfScopeClassifier|null
   */
  protected $outOfScopeClassifier;

  /**
   * The out-of-scope response templates service.
   *
   * @var \Drupal\ilas_site_assistant\Service\OutOfScopeResponseTemplates|null
   */
  protected $outOfScopeResponseTemplates;

  /**
   * The performance monitor service.
   *
   * @var \Drupal\ilas_site_assistant\Service\PerformanceMonitor|null
   */
  protected $performanceMonitor;

  /**
   * The conversation logger service.
   *
   * @var \Drupal\ilas_site_assistant\Service\ConversationLogger|null
   */
  protected $conversationLogger;

  /**
   * The A/B testing service.
   *
   * @var \Drupal\ilas_site_assistant\Service\AbTestingService|null
   */
  protected $abTesting;

  /**
   * The authoritative pre-routing decision engine.
   *
   * @var \Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine
   */
  protected $preRoutingDecisionEngine;

  /**
   * The safety violation tracker.
   *
   * @var \Drupal\ilas_site_assistant\Service\SafetyViolationTracker|null
   */
  protected $violationTracker;

  /**
   * The Langfuse tracer service.
   *
   * @var \Drupal\ilas_site_assistant\Service\LangfuseTracer|null
   */
  protected $langfuseTracer;

  /**
   * The source freshness/provenance governance service.
   *
   * @var \Drupal\ilas_site_assistant\Service\SourceGovernanceService|null
   */
  protected $sourceGovernance;

  /**
   * The vector-index hygiene/refresh monitoring service.
   *
   * @var \Drupal\ilas_site_assistant\Service\VectorIndexHygieneService|null
   */
  protected $vectorIndexHygiene;

  /**
   * The retrieval/configuration governance service.
   *
   * @var \Drupal\ilas_site_assistant\Service\RetrievalConfigurationService|null
   */
  protected $retrievalConfiguration;

  /**
   * The Top Intents Pack service.
   *
   * @var \Drupal\ilas_site_assistant\Service\TopIntentsPack|null
   */
  protected $topIntentsPack;

  /**
   * The flood service for rate limiting.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected $flood;

  /**
   * The cache backend for conversation state.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $conversationCache;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The request trust inspector for client-IP diagnostics.
   *
   * @var \Drupal\ilas_site_assistant\Service\RequestTrustInspector|null
   */
  protected $requestTrustInspector;

  /**
   * The CSRF token generator for recovery-only /track fallback validation.
   *
   * @var \Drupal\Core\Access\CsrfTokenGenerator|null
   */
  protected $csrfTokenGenerator;

  /**
   * The shared environment detector.
   *
   * @var \Drupal\ilas_site_assistant\Service\EnvironmentDetector|null
   */
  protected ?EnvironmentDetector $environmentDetector;

  /**
   * The reusable assistant flow runner.
   *
   * @var \Drupal\ilas_site_assistant\Service\AssistantFlowRunner
   */
  protected AssistantFlowRunner $assistantFlowRunner;

  /**
   * The session bootstrap guard/observability service.
   *
   * @var \Drupal\ilas_site_assistant\Service\AssistantSessionBootstrapGuard|null
   */
  protected $sessionBootstrapGuard;

  /**
   * The public read-endpoint abuse guard.
   *
   * @var \Drupal\ilas_site_assistant\Service\AssistantReadEndpointGuard|null
   */
  protected $readEndpointGuard;

  /**
   * The Voyage AI reranker service.
   *
   * @var \Drupal\ilas_site_assistant\Service\VoyageReranker|null
   */
  protected ?VoyageReranker $voyageReranker;

  /**
   * Structured selection registry for branch-aware navigation.
   *
   * @var \Drupal\ilas_site_assistant\Service\SelectionRegistry
   */
  protected SelectionRegistry $selectionRegistry;

  /**
   * Persisted selection state store keyed by conversation ID.
   *
   * @var \Drupal\ilas_site_assistant\Service\SelectionStateStore
   */
  protected SelectionStateStore $selectionStateStore;

  /**
   * Ephemeral structured continuity summary service.
   *
   * @var \Drupal\ilas_site_assistant\Service\ConversationContextSummary|null
   */
  protected ?ConversationContextSummary $conversationContextSummary = NULL;

  /**
   * Canonical housing-eviction continuity predicate (shared with flow runner).
   */
  protected ?HousingEvictionContinuityDecider $housingEvictionContinuityDecider = NULL;

  /**
   * Canonical office directory (entity-backed).
   */
  protected ?OfficeDirectory $officeDirectory = NULL;

  /**
   * The switch that turns the chat off without a deploy.
   */
  protected ?AssistantSwitch $assistantSwitch = NULL;

  /**
   * Searches the site for a message that depends on the conversation.
   */
  protected ?FollowUpSearch $followUpSearch = NULL;

  /**
   * Whether identifiers were removed from this request's message.
   */
  protected bool $personalDetailsRemoved = FALSE;

  /**
   * Constructs an AssistantApiController object.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    IntentRouter $intent_router,
    FaqIndex $faq_index,
    ResourceFinder $resource_finder,
    PolicyFilter $policy_filter,
    AnalyticsLogger $analytics_logger,
    LlmEnhancer $llm_enhancer,
    FallbackGate $fallback_gate,
    FloodInterface $flood,
    CacheBackendInterface $conversation_cache,
    LoggerInterface $logger,
    AssistantFlowRunner $assistant_flow_runner,
    SelectionRegistry $selection_registry,
    SelectionStateStore $selection_state_store,
    ?ResponseGrounder $response_grounder = NULL,
    ?SafetyClassifier $safety_classifier = NULL,
    ?SafetyResponseTemplates $safety_response_templates = NULL,
    ?OutOfScopeClassifier $out_of_scope_classifier = NULL,
    ?OutOfScopeResponseTemplates $out_of_scope_response_templates = NULL,
    ?PerformanceMonitor $performance_monitor = NULL,
    ?ConversationLogger $conversation_logger = NULL,
    ?AbTestingService $ab_testing = NULL,
    ?SafetyViolationTracker $violation_tracker = NULL,
    ?LangfuseTracer $langfuse_tracer = NULL,
    ?TopIntentsPack $top_intents_pack = NULL,
    ?SourceGovernanceService $source_governance = NULL,
    ?VectorIndexHygieneService $vector_index_hygiene = NULL,
    ?RetrievalConfigurationService $retrieval_configuration = NULL,
    ?RequestTrustInspector $request_trust_inspector = NULL,
    ?CsrfTokenGenerator $csrf_token_generator = NULL,
    ?EnvironmentDetector $environment_detector = NULL,
    ?AssistantSessionBootstrapGuard $session_bootstrap_guard = NULL,
    ?PreRoutingDecisionEngine $pre_routing_decision_engine = NULL,
    ?AssistantReadEndpointGuard $read_endpoint_guard = NULL,
    ?VoyageReranker $voyage_reranker = NULL,
    ?ConversationContextSummary $conversation_context_summary = NULL,
    ?HousingEvictionContinuityDecider $housing_eviction_continuity_decider = NULL,
    ?OfficeDirectory $office_directory = NULL,
    ?RetrievalAugmenter $retrieval_augmenter = NULL,
    ?GroundedAnswerGenerator $grounded_answer_generator = NULL,
  ) {
    $this->configFactory = $config_factory;
    $this->intentRouter = $intent_router;
    $this->faqIndex = $faq_index;
    $this->resourceFinder = $resource_finder;
    $this->policyFilter = $policy_filter;
    $this->analyticsLogger = $analytics_logger;
    $this->llmEnhancer = $llm_enhancer;
    $this->fallbackGate = $fallback_gate;
    $this->flood = $flood;
    $this->conversationCache = $conversation_cache;
    $this->logger = $logger;
    $this->assistantFlowRunner = $assistant_flow_runner;
    $this->responseGrounder = $response_grounder;
    $this->safetyClassifier = $safety_classifier;
    $this->safetyResponseTemplates = $safety_response_templates;
    $this->outOfScopeClassifier = $out_of_scope_classifier;
    $this->outOfScopeResponseTemplates = $out_of_scope_response_templates;
    $this->performanceMonitor = $performance_monitor;
    $this->conversationLogger = $conversation_logger;
    $this->abTesting = $ab_testing;
    $this->violationTracker = $violation_tracker;
    $this->langfuseTracer = $langfuse_tracer;
    $this->topIntentsPack = $top_intents_pack;
    $this->sourceGovernance = $source_governance;
    $this->vectorIndexHygiene = $vector_index_hygiene;
    $this->retrievalConfiguration = $retrieval_configuration;
    $this->requestTrustInspector = $request_trust_inspector;
    $this->csrfTokenGenerator = $csrf_token_generator;
    $this->environmentDetector = $environment_detector;
    $this->sessionBootstrapGuard = $session_bootstrap_guard;
    $this->readEndpointGuard = $read_endpoint_guard;
    $this->voyageReranker = $voyage_reranker;
    $this->preRoutingDecisionEngine = $pre_routing_decision_engine;
    $this->selectionRegistry = $selection_registry;
    $this->selectionStateStore = $selection_state_store;
    $this->conversationContextSummary = $conversation_context_summary;
    $this->housingEvictionContinuityDecider = $housing_eviction_continuity_decider;
    $this->officeDirectory = $office_directory;
    $this->retrievalAugmenter = $retrieval_augmenter;
    $this->groundedAnswerGenerator = $grounded_answer_generator;
  }

  /**
   * {@inheritdoc}
   *
   * Service wiring classification (AFRP-05):
   * - MANDATORY (direct get): config.factory, intent_router, faq_index,
   *   resource_finder, policy_filter, analytics_logger, llm_enhancer,
   *   fallback_gate, flood, cache, logger, assistant_flow_runner,
   *   safety_classifier,
   *   safety_response_templates, out_of_scope_classifier,
   *   out_of_scope_response_templates, request_trust_inspector, csrf_token,
   *   environment_detector, session_bootstrap_guard,
   *   pre_routing_decision_engine, read_endpoint_guard, selection_registry,
   *   selection_state_store.
   * - OPTIONAL (has/get/NULL): response_grounder, performance_monitor,
   *   conversation_logger, ab_testing, safety_violation_tracker,
   *   langfuse_tracer, top_intents_pack, source_governance,
   *   vector_index_hygiene, retrieval_configuration, voyage_reranker,
   *   retrieval_augmenter.
   */
  public static function create(ContainerInterface $container) {
    $controller = new static(
      $container->get('config.factory'),
      $container->get('ilas_site_assistant.intent_router'),
      $container->get('ilas_site_assistant.faq_index'),
      $container->get('ilas_site_assistant.resource_finder'),
      $container->get('ilas_site_assistant.policy_filter'),
      $container->get('ilas_site_assistant.analytics_logger'),
      $container->get('ilas_site_assistant.llm_enhancer'),
      $container->get('ilas_site_assistant.fallback_gate'),
      $container->get('flood'),
      $container->get('cache.ilas_site_assistant'),
      $container->get('logger.channel.ilas_site_assistant'),
      $container->get('ilas_site_assistant.assistant_flow_runner'),
      $container->get('ilas_site_assistant.selection_registry'),
      $container->get('ilas_site_assistant.selection_state_store'),
      $container->has('ilas_site_assistant.response_grounder') ? $container->get('ilas_site_assistant.response_grounder') : NULL,
      $container->get('ilas_site_assistant.safety_classifier'),
      $container->get('ilas_site_assistant.safety_response_templates'),
      $container->get('ilas_site_assistant.out_of_scope_classifier'),
      $container->get('ilas_site_assistant.out_of_scope_response_templates'),
      $container->has('ilas_site_assistant.performance_monitor') ? $container->get('ilas_site_assistant.performance_monitor') : NULL,
      $container->has('ilas_site_assistant.conversation_logger') ? $container->get('ilas_site_assistant.conversation_logger') : NULL,
      $container->has('ilas_site_assistant.ab_testing') ? $container->get('ilas_site_assistant.ab_testing') : NULL,
      $container->has('ilas_site_assistant.safety_violation_tracker') ? $container->get('ilas_site_assistant.safety_violation_tracker') : NULL,
      $container->has('ilas_site_assistant.langfuse_tracer') ? $container->get('ilas_site_assistant.langfuse_tracer') : NULL,
      $container->has('ilas_site_assistant.top_intents_pack') ? $container->get('ilas_site_assistant.top_intents_pack') : NULL,
      $container->has('ilas_site_assistant.source_governance') ? $container->get('ilas_site_assistant.source_governance') : NULL,
      $container->has('ilas_site_assistant.vector_index_hygiene') ? $container->get('ilas_site_assistant.vector_index_hygiene') : NULL,
      $container->has('ilas_site_assistant.retrieval_configuration') ? $container->get('ilas_site_assistant.retrieval_configuration') : NULL,
      $container->get('ilas_site_assistant.request_trust_inspector'),
      $container->get('csrf_token'),
      $container->get('ilas_site_assistant.environment_detector'),
      $container->get('ilas_site_assistant.session_bootstrap_guard'),
      $container->get('ilas_site_assistant.pre_routing_decision_engine'),
      $container->get('ilas_site_assistant.read_endpoint_guard'),
      $container->has('ilas_site_assistant.voyage_reranker') ? $container->get('ilas_site_assistant.voyage_reranker') : NULL,
      $container->has('ilas_site_assistant.conversation_context_summary') ? $container->get('ilas_site_assistant.conversation_context_summary') : NULL,
      $container->has('ilas_site_assistant.housing_eviction_continuity_decider') ? $container->get('ilas_site_assistant.housing_eviction_continuity_decider') : NULL,
      $container->has('ilas_site_assistant.office_directory') ? $container->get('ilas_site_assistant.office_directory') : NULL,
      $container->has('ilas_site_assistant.retrieval_augmenter') ? $container->get('ilas_site_assistant.retrieval_augmenter') : NULL,
      $container->has('ilas_site_assistant.grounded_answer_generator') ? $container->get('ilas_site_assistant.grounded_answer_generator') : NULL,
    );
    if ($container->has('ilas_site_assistant.pdf_guide_finder')) {
      $controller->setPdfGuideFinder($container->get('ilas_site_assistant.pdf_guide_finder'));
    }

    if ($container->has('ilas_site_assistant.named_source_lookup')) {
      $controller->setNamedSourceLookup($container->get('ilas_site_assistant.named_source_lookup'));
    }

    if ($container->has('ilas_site_assistant.switch')) {
      $controller->setAssistantSwitch($container->get('ilas_site_assistant.switch'));
    }

    if ($container->has('ilas_site_assistant.follow_up_search')) {
      $controller->setFollowUpSearch($container->get('ilas_site_assistant.follow_up_search'));
    }

    return $controller;
  }

  /**
   * Hands the controller the switch that turns the chat off.
   */
  public function setAssistantSwitch(?AssistantSwitch $switch): void {
    $this->assistantSwitch = $switch;
  }

  /**
   * Hands the controller the search for messages that lean on earlier ones.
   */
  public function setFollowUpSearch(?FollowUpSearch $search): void {
    $this->followUpSearch = $search;
  }

  /**
   * Hands the controller the finder of PDFs to offer next to an answer.
   */
  public function setPdfGuideFinder(?PdfGuideFinder $finder): void {
    $this->pdfGuideFinder = $finder;
  }

  /**
   * Hands the controller the lookup of forms and laws asked for by name.
   */
  public function setNamedSourceLookup(?NamedSourceLookup $lookup): void {
    $this->namedSourceLookup = $lookup;
  }

  /**
   * Adds the PDFs to offer with a reply ("Also in these guides").
   *
   * PDFs are offered only with a reply that searched page text for this
   * question, or with a search that found nothing. They are a separate block:
   * they never enter "results", so they are not cited, not reranked and never
   * reach the answer generator (rule of 10 December 2026, clauses 3.3, 4.1).
   *
   * @param array $response
   *   The reply so far.
   * @param string $question
   *   The visitor's question.
   *
   * @return array
   *   The reply, with "guides" and "guides_label" when a PDF qualifies.
   */
  protected function withPdfGuides(array $response, string $question): array {
    if ($this->pdfGuideFinder === NULL || !$this->pdfGuideFinder->isEnabled()) {
      return $response;
    }
    // A reply to the visitor's situation is complete as it was written: a
    // guide near its words is often about something else.
    if (!empty($response['_written_reply'])) {
      return $response;
    }
    $results = is_array($response['results'] ?? NULL) ? $response['results'] : [];
    $searched_page_text = FALSE;
    $best_page_text = 0.0;
    foreach ($results as $result) {
      if (is_array($result) && ($result['source_class'] ?? '') === PassageRetriever::SOURCE_CLASS) {
        $searched_page_text = TRUE;
        $best_page_text = max($best_page_text, (float) ($result['vector_score'] ?? 0));
      }
    }
    $found_nothing = $results === [] && in_array($response['type'] ?? '', ['faq', 'resources'], TRUE);
    if (!$searched_page_text && !$found_nothing) {
      return $response;
    }

    $offers = $this->pdfGuideFinder->find($question, $this->languageManager()->getCurrentLanguage()->getId(), $best_page_text);
    if ($offers === []) {
      return $response;
    }

    $public = array_flip(['title', 'label', 'url', 'format', 'page', 'language']);
    $response['guides'] = array_map(static fn (array $offer): array => array_intersect_key($offer, $public), $offers);
    if ($searched_page_text) {
      $response['guides_label'] = (string) $this->t('Also in these guides:');
    }
    else {
      $response['guides_label'] = (string) $this->formatPlural(count($offers), 'This guide may cover it:', 'These guides may cover it:');
    }
    $this->analyticsLogger->log('pdf_guide_offered', (string) count($offers));

    return $response;
  }

  /**
   * Creates a JSON response with security headers.
   *
   * @param array $data
   *   The response data.
   * @param int $status
   *   The HTTP status code.
   * @param array $extra_headers
   *   Additional headers to include.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response with security headers.
   */
  protected function jsonResponse(array $data, int $status = 200, array $extra_headers = [], string $request_id = ''): JsonResponse {
    // Every reply leaves through here, so this is where its button lists
    // become the one final `buttons` list (see QuickButtonPipeline). Doing it
    // per reply builder is how duplicates kept coming back.
    //
    // Reply text is made plain first, here for the same reason: replies are
    // built with t(), which escapes placeholder values for HTML, and the
    // widget writes them as text ("Coeur d&#039;Alene"). Button labels are
    // compared by the pipeline, so they have to be final before it runs.
    $data = $this->finalizeResponseButtons(PlainReplyText::decodeAll($data));

    // Identifiers were taken out of the visitor's message: say so above the
    // answer (wording approved by the site lead on 17 December 2026).
    if ($this->personalDetailsRemoved && is_string($data['message'] ?? NULL) && trim($data['message']) !== '') {
      $data['message'] = $this->t("I left the personal details in your message out before answering. Please don't type things like your name, address, phone number or case number.")
        . "\n\n" . $data['message'];
      $data['personal_details_removed'] = TRUE;
    }

    // Keys starting with "_" are pipeline bookkeeping (_grounded,
    // _hard_route_enforced, _all_citations_stale, ...). Per-path unset lists
    // kept missing some (the safety-escalation path skips them entirely), so
    // drop them at the single exit point. "_debug" is the one public
    // exception: it is only attached for authorized debug requests.
    foreach (array_keys($data) as $key) {
      if (is_string($key) && $key !== '_debug' && str_starts_with($key, '_')) {
        unset($data[$key]);
      }
    }

    $headers = array_merge(self::SECURITY_HEADERS, $extra_headers);
    if ($request_id !== '') {
      $headers['X-Correlation-ID'] = $request_id;
    }
    return new JsonResponse($data, $status, $headers);
  }

  /**
   * Primes a monitored request so response-time recording can finalize later.
   */
  private function primePerformanceMonitoring(Request $request, string $endpoint): void {
    if (!$request->attributes->has(PerformanceMonitor::ATTRIBUTE_START_TIME)) {
      $request->attributes->set(PerformanceMonitor::ATTRIBUTE_START_TIME, microtime(TRUE));
    }
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_ENDPOINT, $endpoint);
  }

  /**
   * Annotates the request with its final monitoring classification.
   */
  private function annotatePerformanceOutcome(
    Request $request,
    string $endpoint,
    bool $success,
    int $status_code,
    string $outcome,
    bool $denied = FALSE,
    bool $degraded = FALSE,
    string $scenario = 'unknown',
  ): void {
    $this->primePerformanceMonitoring($request, $endpoint);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_SUCCESS, $success);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_STATUS_CODE, $status_code);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_OUTCOME, $outcome);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_DENIED, $denied);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_DEGRADED, $degraded);
    $request->attributes->set(PerformanceMonitor::ATTRIBUTE_SCENARIO, $scenario);
  }

  /**
   * Builds an annotated JSON response for response-subscriber monitoring.
   */
  private function monitoredJsonResponse(
    Request $request,
    string $endpoint,
    array $data,
    int $status,
    array $extra_headers,
    string $request_id,
    bool $success,
    string $outcome,
    bool $denied = FALSE,
    bool $degraded = FALSE,
    string $scenario = 'unknown',
  ): JsonResponse {
    $this->annotatePerformanceOutcome(
      $request,
      $endpoint,
      $success,
      $status,
      $outcome,
      $denied,
      $degraded,
      $scenario,
    );

    return $this->jsonResponse($data, $status, $extra_headers, $request_id);
  }

  /**
   * Adds the final quick-button list to an assistant reply.
   *
   * Payloads that are not replies (errors, other endpoints) pass through
   * unchanged. A failure here must never cost the user the reply itself, so
   * it is logged and the reply is returned as it was.
   *
   * @param array $data
   *   The response payload.
   *
   * @return array
   *   The payload, with `buttons` when it is a reply.
   */
  protected function finalizeResponseButtons(array $data): array {
    if (!QuickButtonPipeline::appliesTo($data)) {
      return $data;
    }

    try {
      $canonical_urls = function_exists('ilas_site_assistant_get_canonical_urls')
        ? ilas_site_assistant_get_canonical_urls()
        : [];
      return QuickButtonPipeline::finalize($data, is_array($canonical_urls) ? $canonical_urls : [], $this->quickButtonContext);
    }
    catch (\Throwable $e) {
      $this->logger->error('Quick-button pipeline failed: @class @error_signature', $this->buildExceptionContext($e));
      return $data;
    }
  }

  /**
   * Returns the action id of the button the user clicked to send this turn.
   *
   * @param array $context
   *   The normalized request context.
   *
   * @return string
   *   An action id (see QuickButtonPipeline::actionIdForIntent()), or '' when
   *   the message was typed.
   */
  private function clickedButtonActionId(array $context): string {
    $clicked = '';
    if (is_array($context['selection'] ?? NULL) && is_string($context['selection']['button_id'] ?? NULL)) {
      $clicked = $context['selection']['button_id'];
    }
    if ($clicked === '' && is_string($context['quickAction'] ?? NULL)) {
      $clicked = $context['quickAction'];
    }
    if ($clicked === '') {
      return '';
    }

    $canonical_urls = function_exists('ilas_site_assistant_get_canonical_urls')
      ? ilas_site_assistant_get_canonical_urls()
      : [];
    return QuickButtonPipeline::actionIdForIntent($clicked, is_array($canonical_urls) ? $canonical_urls : []);
  }

  /**
   * Annotates a cacheable response for response-subscriber monitoring.
   */
  private function monitoredCacheableResponse(
    Request $request,
    string $endpoint,
    CacheableJsonResponse $response,
    bool $success,
    string $outcome,
    bool $denied = FALSE,
    bool $degraded = FALSE,
    string $scenario = 'unknown',
  ): CacheableJsonResponse {
    $this->annotatePerformanceOutcome(
      $request,
      $endpoint,
      $success,
      $response->getStatusCode(),
      $outcome,
      $denied,
      $degraded,
      $scenario,
    );

    return $response;
  }

  // ─── ACCEPTABLE DIRECT INSTANTIATION (AFRP-05) ─────────────────────
  // The following classes are instantiated via `new` in method bodies.
  // Each is justified and excluded from DI governance:
  //
  // - UuidGenerator (~line 588): Drupal core utility, no deps, stateless.
  // - OfficeLocationResolver (~lines 1351,1522,2932,3453): Stateless data
  //   resolver with hardcoded office data, no external deps.
  // - ResponseBuilder (~lines 1735,2879): Lightweight builder scoped to a
  //   single request, requires runtime data ($canonical_urls, topIntentsPack).
  // - CacheableMetadata, CacheableJsonResponse, JsonResponse: Framework
  //   value objects / response classes, always instantiated directly.
  // ─────────────────────────────────────────────────────────────────────

  /**
   * Resolves a correlation ID from the request or generates one.
   *
   * Accepts an inbound X-Correlation-ID header if it passes UUID4 validation.
   * Falls back to generating a new UUID.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return string
   *   A valid UUID4 correlation ID.
   */
  private function resolveCorrelationId(Request $request): string {
    $header = $request->headers->get('X-Correlation-ID', '');
    if ($this->isUuidV4($header)) {
      return $header;
    }
    $uuid_generator = new UuidGenerator();
    return $uuid_generator->generate();
  }

  /**
   * Returns TRUE when the provided value is a UUID v4.
   */
  private function isUuidV4(?string $value): bool {
    return is_string($value) && (bool) preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $value);
  }

  /**
   * Builds trace-level runtime metadata shared across Langfuse exits.
   */
  protected function buildLangfuseRuntimeContext(): array {
    $config = $this->configFactory->get('ilas_site_assistant.settings');
    $observability = Settings::get('ilas_observability', []);

    return [
      'environment' => (string) ($config->get('langfuse.environment') ?? 'production'),
      'release' => is_array($observability) ? (string) ($observability['release'] ?? '') : '',
      'git_sha' => is_array($observability) ? (string) ($observability['git_sha'] ?? '') : '',
    ];
  }

  /**
   * Builds the Langfuse session identifier for the current turn trace.
   */
  protected function buildLangfuseSessionId(?string $conversation_id, string $request_id): string {
    if ($conversation_id !== NULL && $conversation_id !== '') {
      return ObservabilityPayloadMinimizer::hashIdentifier($conversation_id);
    }

    return ObservabilityPayloadMinimizer::hashIdentifier($request_id);
  }

  /**
   * Builds the default Langfuse tags for assistant traces.
   */
  protected function buildLangfuseTraceTags(string $endpoint, array $extra = []): array {
    $tags = array_merge(['assistant', 'aila', $endpoint], $extra);

    return array_values(array_unique(array_filter(array_map(static function ($tag): string {
      return is_scalar($tag) ? trim((string) $tag) : '';
    }, $tags))));
  }

  /**
   * Builds base Langfuse metadata shared across endTrace() paths.
   */
  protected function buildLangfuseBaseTraceMetadata(string $request_id, ?string $conversation_id = NULL, array $extra = []): array {
    $runtime = $this->buildLangfuseRuntimeContext();

    $metadata = [
      'request_id' => $request_id,
      'surface' => 'assistant',
      'conversation_hash' => $conversation_id !== NULL && $conversation_id !== ''
        ? ObservabilityPayloadMinimizer::hashIdentifier($conversation_id)
        : NULL,
      'session_hash' => $this->buildLangfuseSessionId($conversation_id, $request_id),
      'environment' => $runtime['environment'],
      'release' => $runtime['release'],
      'git_sha' => $runtime['git_sha'],
    ];

    return array_filter(array_merge($metadata, $extra), static fn($value) => $value !== NULL && $value !== '');
  }

  /**
   * Returns flattened request-context metadata safe for Langfuse.
   */
  protected function buildLangfuseRequestContextMetadata(array $context): array {
    $metadata = [];

    if (!empty($context['quickAction']) && is_string($context['quickAction'])) {
      $metadata['quick_action'] = $context['quickAction'];
    }

    if (!empty($context['selection']) && is_array($context['selection'])) {
      $metadata['selection_button_id'] = trim((string) ($context['selection']['button_id'] ?? ''));
      $metadata['selection_label'] = trim((string) ($context['selection']['label'] ?? ''));
      $metadata['selection_parent_button_id'] = trim((string) ($context['selection']['parent_button_id'] ?? ''));
      $metadata['selection_source'] = trim((string) ($context['selection']['source'] ?? ''));
    }

    return array_filter($metadata, static fn($value) => $value !== '');
  }

  /**
   * Returns a bounded, redacted text string safe for Langfuse metadata.
   */
  protected function buildLangfuseBoundedRedactedText(string $text, int $maxLength = 1200): string {
    return mb_substr(PiiRedactor::redactForStorage($text, max(1, $maxLength)), 0, max(1, $maxLength));
  }

  /**
   * Extracts stable retrieval IDs for rerank and grounding evidence.
   */
  protected function extractRetrievalResultIds(array $results, int $limit = 10): array {
    $ids = [];
    foreach (array_slice($results, 0, max(1, $limit)) as $result) {
      if (!is_array($result)) {
        continue;
      }
      $id = (string) ($result['id'] ?? $result['paragraph_id'] ?? '');
      if ($id !== '') {
        $ids[] = $id;
      }
    }

    return $ids;
  }

  /**
   * Builds bounded retrieval evidence for Langfuse metadata/spans.
   */
  protected function buildRetrievalArtifactSummaries(array $results, int $limit = 5): array {
    $artifacts = [];
    foreach (array_slice($results, 0, max(1, $limit)) as $result) {
      if (!is_array($result)) {
        continue;
      }

      $artifact = [
        'id' => $result['id'] ?? $result['paragraph_id'] ?? NULL,
        'title' => trim((string) ($result['title'] ?? $result['question'] ?? '')),
        'url' => trim((string) ($result['url'] ?? $result['source_url'] ?? '')),
        'source_class' => trim((string) ($result['source_class'] ?? '')),
        'source' => trim((string) ($result['source'] ?? '')),
      ];
      if (isset($result['score'])) {
        $artifact['score'] = $result['score'];
      }
      $snippet = trim((string) ($result['snippet'] ?? $result['summary'] ?? $result['answer'] ?? ''));
      if ($snippet !== '') {
        $artifact['snippet'] = $this->buildLangfuseBoundedRedactedText($snippet, 320);
      }

      $artifacts[] = array_filter($artifact, static fn($value) => $value !== NULL && $value !== '');
    }

    return $artifacts;
  }

  /**
   * Builds grounded source evidence attached to the response.
   */
  protected function buildGroundingSourceSummaries(array $response, int $limit = 5): array {
    $sources = [];

    foreach (array_slice((array) ($response['sources'] ?? []), 0, max(1, $limit)) as $source) {
      if (!is_array($source)) {
        continue;
      }

      $sources[] = array_filter([
        'id' => $source['id'] ?? $source['paragraph_id'] ?? NULL,
        'title' => trim((string) ($source['title'] ?? $source['label'] ?? '')),
        'url' => trim((string) ($source['url'] ?? $source['source_url'] ?? '')),
      ], static fn($value) => $value !== NULL && $value !== '');
    }

    foreach (array_slice((array) ($response['citations'] ?? []), 0, max(1, $limit)) as $citation) {
      if (!is_array($citation)) {
        continue;
      }

      $sources[] = array_filter([
        'id' => $citation['id'] ?? $citation['paragraph_id'] ?? NULL,
        'title' => trim((string) ($citation['title'] ?? $citation['label'] ?? '')),
        'url' => trim((string) ($citation['url'] ?? $citation['source_url'] ?? '')),
      ], static fn($value) => $value !== NULL && $value !== '');
    }

    return array_slice($sources, 0, max(1, $limit));
  }

  /**
   * Builds rerank evidence safe for Langfuse spans and final trace metadata.
   */
  protected function buildRerankTraceMetadata(array $before_results, array $after_results, ?array $rerank_meta): array {
    if ($rerank_meta === NULL) {
      return [];
    }

    return array_filter([
      'rerank_candidate_ids_before' => $this->extractRetrievalResultIds($before_results),
      'rerank_candidate_ids_after' => $this->extractRetrievalResultIds($after_results),
      'rerank_order_changed' => $rerank_meta['order_changed'] ?? NULL,
      'rerank_score_delta' => $rerank_meta['score_delta'] ?? NULL,
      'rerank_model' => $rerank_meta['model'] ?? NULL,
      'rerank_latency_ms' => $rerank_meta['latency_ms'] ?? NULL,
      'rerank_fallback_reason' => $rerank_meta['fallback_reason'] ?? NULL,
    ], static function ($value): bool {
      if (is_array($value)) {
        return $value !== [];
      }

      return $value !== NULL && $value !== '';
    });
  }

  /**
   * Builds grounding evidence safe for Langfuse spans and final trace metadata.
   */
  protected function buildGroundingTraceMetadata(array $response): array {
    return array_filter([
      'grounding_sources' => $this->buildGroundingSourceSummaries($response),
      '_grounding_weak' => !empty($response['_grounding_weak']) ? TRUE : NULL,
      '_grounding_weak_reason' => $response['_grounding_weak_reason'] ?? NULL,
      'freshness_enforcement_level' => $response['_freshness_enforcement'] ?? NULL,
      'freshness_profile' => is_array($response['freshness_profile'] ?? NULL)
        ? $response['freshness_profile']
        : NULL,
    ], static function ($value): bool {
      if (is_array($value)) {
        return $value !== [];
      }

      return $value !== NULL && $value !== '';
    });
  }

  /**
   * Normalizes the public /message request context to the approved schema.
   *
   * Unknown keys are stripped deterministically. Accepted keys are
   * quickAction, selection, and diagnostics.
   *
   * @param mixed $context
   *   Raw decoded context value from the request payload.
   *
   * @return array
   *   Normalized context safe to pass downstream.
   *
   * @throws \InvalidArgumentException
   *   Thrown when the provided context is not a JSON object.
   */
  private function normalizeRequestContext($context): array {
    if ($context === NULL) {
      return [];
    }

    if (!is_array($context) || array_is_list($context)) {
      throw new \InvalidArgumentException('Context must be an object.');
    }

    $normalized = [];
    if (
      array_key_exists('quickAction', $context) &&
      is_string($context['quickAction']) &&
      isset(self::REQUEST_CONTEXT_QUICK_ACTIONS[$context['quickAction']])
    ) {
      $normalized['quickAction'] = $context['quickAction'];
    }

    if (array_key_exists('selection', $context)) {
      $normalized['selection'] = $this->normalizeSelectionContext($context['selection']);
    }

    if (array_key_exists('diagnostics', $context)) {
      $diagnostics = $context['diagnostics'];
      if (!is_array($diagnostics) || array_is_list($diagnostics)) {
        throw new \InvalidArgumentException('Diagnostics must be an object.');
      }

      $include = !empty($diagnostics['include']);
      $force_llm_probe = !empty($diagnostics['force_llm_probe']);
      if ($include || $force_llm_probe) {
        $normalized['diagnostics'] = [
          'include' => $include || $force_llm_probe,
          'force_llm_probe' => $force_llm_probe,
        ];
      }
    }

    return $normalized;
  }

  /**
   * Normalizes the additive structured selection request payload.
   *
   * @param mixed $selection
   *   Raw selection payload.
   *
   * @return array{button_id: string, label: string, parent_button_id: string, source: string}
   *   Normalized selection payload.
   *
   * @throws \InvalidArgumentException
   *   Thrown when the selection payload is malformed.
   */
  private function normalizeSelectionContext($selection): array {
    if (!is_array($selection) || array_is_list($selection)) {
      throw new \InvalidArgumentException('Selection must be an object.');
    }

    $button_id = trim((string) ($selection['button_id'] ?? ''));
    $label = trim((string) ($selection['label'] ?? ''));
    $parent_button_id = trim((string) ($selection['parent_button_id'] ?? ''));
    $source = trim((string) ($selection['source'] ?? ''));

    if ($button_id === '') {
      throw new \InvalidArgumentException('Selection button_id is required.');
    }
    if ($label === '') {
      throw new \InvalidArgumentException('Selection label is required.');
    }
    if ($source === '') {
      throw new \InvalidArgumentException('Selection source is required.');
    }

    return [
      'button_id' => $button_id,
      'label' => $label,
      'parent_button_id' => $parent_button_id,
      'source' => $source,
    ];
  }

  /**
   * Normalizes a persisted selection-state payload through the registry.
   */
  private function normalizePersistedSelection($selection): ?array {
    if (!is_array($selection)) {
      return NULL;
    }

    return $this->selectionRegistry->resolve(
      isset($selection['button_id']) ? (string) $selection['button_id'] : NULL,
      isset($selection['label']) ? (string) $selection['label'] : NULL,
      isset($selection['parent_button_id']) ? (string) $selection['parent_button_id'] : NULL,
      isset($selection['source']) ? (string) $selection['source'] : 'selection_state',
    );
  }

  /**
   * Returns TRUE when the message is a typed back-navigation command.
   */
  private function isBackNavigationMessage(string $message): bool {
    return (bool) preg_match('/^\s*(?:back|go\s+back|atr[áa]s|volver|regresar)\s*$/iu', $message);
  }

  /**
   * Resolves the highest-priority selection for the current turn.
   */
  private function resolveTurnSelection(array $context, string $user_message, ?array $active_selection): ?array {
    if (!empty($context['selection']) && is_array($context['selection'])) {
      $selection = $context['selection'];
      $resolved = $this->selectionRegistry->resolve(
        $selection['button_id'] ?? NULL,
        $selection['label'] ?? NULL,
        $selection['parent_button_id'] ?? NULL,
        $selection['source'] ?? 'selection',
      );
      if ($resolved !== NULL) {
        return $resolved;
      }
    }

    return $this->selectionRegistry->matchTypedChildSelection($active_selection, $user_message);
  }

  /**
   * Builds a deterministic intent from a resolved selection.
   */
  private function buildSelectionIntent(array $selection, string $message, bool $is_back = FALSE, string $source_override = ''): array {
    $source = $source_override !== ''
      ? $source_override
      : ($is_back ? 'selection_back' : ((string) ($selection['source'] ?? 'selection') ?: 'selection'));

    if ($source === 'response' || !in_array($source, ['selection', 'selection_back', 'selection_recovery', 'typed_child_selection'], TRUE)) {
      $source = 'selection';
    }

    $intent = [
      'confidence' => 1.0,
      'source' => $source,
      'extraction' => [],
      'selection' => $selection,
    ];

    switch ((string) ($selection['kind'] ?? '')) {
      case 'direct_intent':
        $intent['type'] = (string) ($selection['target_intent'] ?? 'unknown');
        return $intent;

      case 'resource_parent':
        if ($this->selectionRegistry->getChildren((string) ($selection['button_id'] ?? '')) !== []) {
          $intent['type'] = 'selection_branch';
          return $intent;
        }
        return $this->buildResourceSelectionIntent($selection, $intent);

      case 'resource_child':
        if ($source_override === 'selection_recovery') {
          return $this->buildSelectionRecoveryIntent($selection, $intent);
        }
        $target_intent = (string) ($selection['target_intent'] ?? '');
        if ($target_intent !== '' && !str_starts_with($target_intent, 'topic_')) {
          $intent['type'] = $target_intent;
          return $intent;
        }
        return $this->buildResourceSelectionIntent($selection, $intent);

      case 'service_area':
      case 'topic_subtopic':
        $intent['type'] = (string) ($selection['target_intent'] ?? 'unknown');
        $area = $this->resolveSelectionArea((string) ($selection['target_intent'] ?? ''));
        if ($area !== '') {
          $intent['area'] = $area;
        }
        $topic = trim((string) ($selection['query_label'] ?? $selection['label'] ?? ''));
        if ($topic !== '') {
          $intent['topic'] = $topic;
        }
        return $intent;
    }

    $intent['type'] = (string) ($selection['target_intent'] ?? ($message !== '' ? $message : 'unknown'));
    return $intent;
  }

  /**
   * Builds a forms/guides finder intent from a structured resource selection.
   */
  private function buildResourceSelectionIntent(array $selection, array $intent): array {
    $resource_kind = (string) ($selection['resource_kind'] ?? 'forms');
    $intent['type'] = $resource_kind === 'guides' ? 'guides_finder' : 'forms_finder';
    $intent['topic'] = trim((string) ($selection['query_label'] ?? $selection['label'] ?? ''));

    $area = $this->resolveSelectionArea((string) ($selection['topic_intent'] ?? $selection['target_intent'] ?? ''));
    if ($area !== '') {
      $intent['area'] = $area;
    }

    return $intent;
  }

  /**
   * Builds the dedicated recovery intent for repeated child-menu loops.
   */
  private function buildSelectionRecoveryIntent(array $selection, array $intent): array {
    $intent['type'] = 'selection_recovery';
    $intent['topic'] = trim((string) ($selection['query_label'] ?? $selection['label'] ?? ''));

    $area = $this->resolveSelectionArea((string) ($selection['topic_intent'] ?? $selection['target_intent'] ?? ''));
    if ($area !== '') {
      $intent['area'] = $area;
    }

    return $intent;
  }

  /**
   * Maps a topic intent to the corresponding service-area token.
   */
  private function resolveSelectionArea(string $intent_key): string {
    $map = [
      'topic_housing' => 'housing',
      'topic_family' => 'family',
      'topic_consumer' => 'consumer',
      'topic_seniors' => 'seniors',
      'topic_health' => 'health',
      'topic_civil_rights' => 'civil_rights',
      'topic_employment' => 'employment',
    ];

    foreach ($map as $prefix => $area) {
      if ($intent_key === $prefix || str_starts_with($intent_key, $prefix . '_')) {
        return $area;
      }
    }

    return '';
  }

  /**
   * Returns TRUE when an intent source came from deterministic UI navigation.
   */
  private function isDeterministicIntentSource(string $source): bool {
    return in_array($source, [
      'quick_action',
      'selection',
      'selection_back',
      'selection_recovery',
      'typed_child_selection',
      'dropped_call_choice',
      'dropped_call_report',
      'application_request',
      'situation',
      'shown_page',
      'more_pages',
      'crisis_follow_up',
      'context_search',
    ], TRUE);
  }

  /**
   * Reads a message that only makes sense next to the assistant's last reply.
   *
   * @return array|null
   *   An intent for the page pointed at or for more pages, or NULL.
   */
  private function replyReferenceIntent(string $message, array $history): ?array {
    // "Anything else?" right after a crisis reply: the numbers again, not the
    // pages of whatever was asked before.
    $crisis = $this->safetyResponseTemplates && ReplyMemory::asksForMore($message) ? ReplyMemory::crisisJustBefore($history) : NULL;
    if ($crisis !== NULL) {
      return ['type' => 'crisis_follow_up', 'confidence' => 1.0, 'source' => 'crisis_follow_up', 'extraction' => [], 'crisis' => $crisis];
    }
    if ($this->followUpSearch === NULL) {
      return NULL;
    }

    // The topic stays what it was: "the second one" does not change it.
    $topic = HistoryIntentResolver::extractTopicContext($history) ?? [];
    $page = ReplyMemory::pageAskedFor($message, $history);
    if ($page !== NULL) {
      return ['type' => 'shown_page', 'confidence' => 1.0, 'source' => 'shown_page', 'extraction' => [], 'page' => $page] + $topic;
    }

    $context = ReplyMemory::asksForMore($message) ? ReplyMemory::contextText($history, time()) : '';
    if ($context === '') {
      return NULL;
    }
    $found = $this->followUpSearch->search($context, 5, ReplyMemory::shownUrls($history));

    return ['type' => 'more_pages', 'confidence' => 1.0, 'source' => 'more_pages', 'extraction' => []] + $this->foundPages($found) + $topic;
  }

  /**
   * Turns a topic taken from history into a search about that topic.
   */
  private function searchTopicInsteadOfRepeatingIt(array $intent): array {
    $type = (string) ($intent['type'] ?? '');
    $area = $this->inferAreaFromIntentType($type);
    if ($this->followUpSearch === NULL || ($intent['source'] ?? '') !== 'history_fallback' || $area === NULL) {
      return $intent;
    }

    return ['type' => 'service_area', 'area' => $area, 'topic' => ReplyMemory::topicOf(['type' => $type] + $intent)] + $intent;
  }

  /**
   * Searches the site for a message that has no topic of its own.
   *
   * A few words ("and defendant") are searched together with what the
   * conversation is about. A whole sentence is searched as it stands: with the
   * question before it, it would find that question's pages again.
   *
   * @param string $message
   *   The visitor's message.
   * @param array $history
   *   The saved conversation.
   * @param bool $with_context
   *   TRUE to search only messages that lean on the conversation, FALSE to
   *   search only messages that do not.
   * @param bool $with_faqs
   *   FALSE when the FAQs were searched for this message already.
   *
   * @return array|null
   *   An intent that carries the pages, or NULL when none fit.
   */
  private function pagesForMessage(string $message, array $history, bool $with_context, bool $with_faqs = TRUE): ?array {
    if ($this->followUpSearch === NULL) {
      return NULL;
    }

    $context = HistoryIntentResolver::detectResetSignal($message) ? '' : ReplyMemory::contextText($history, time());
    $leans = $context !== '' && ReplyMemory::leansOnContext($message);
    if ($leans !== $with_context) {
      return NULL;
    }

    $found = $this->followUpSearch->search($leans ? $context . ' ' . $message : $message, 3, [], $with_faqs);
    if ($found['items'] === []) {
      return NULL;
    }

    return [
      'type' => 'context_pages',
      'confidence' => 0.7,
      'source' => $with_context ? 'context_search' : 'search_after_unsorted',
      'extraction' => [],
    ] + $this->foundPages($found);
  }

  /**
   * Whether a reply is a list of matches of which none fits the question.
   */
  private function hasOnlyWeakMatches(array $response, string $message): bool {
    return self::listsMatches($response, $message)
      && !empty($response['results'])
      && FollowUpSearch::withoutWeak($response['results']) === [];
  }

  /**
   * Keeps the matches that fit the question, and lists pages for a topic.
   *
   * A topic reply keeps all of its results: they are what it cites. The pages
   * worth showing go in a field of their own.
   */
  private function withPagesThatFit(array $response, string $message): array {
    if (empty($response['results']) || !is_array($response['results'])) {
      return $response;
    }

    if (self::listsMatches($response, $message)) {
      $response['results'] = FollowUpSearch::withoutWeak($response['results']);
    }
    elseif (($response['type'] ?? '') === 'topic') {
      $response['topic_pages'] = array_map(static fn(array $page): array => [
        'id' => (string) ($page['id'] ?? $page['paragraph_id'] ?? ''),
        'title' => (string) ($page['title'] ?? $page['question'] ?? ''),
        'url' => (string) ($page['url'] ?? ''),
      ], array_slice(FollowUpSearch::withoutWeak($response['results']), 0, 3));
    }

    return $response;
  }

  /**
   * Whether a reply only lists what a search for the question found.
   *
   * "Show me your FAQs" asks for the list itself, whatever is in it.
   */
  private static function listsMatches(array $response, string $message): bool {
    return (($response['type'] ?? '') === 'faq' || ($response['decision_reason'] ?? '') === 'faq_miss_resource_fallthrough')
      && preg_match('/\b(faqs?|frequently\s+asked|common\s+questions?|preguntas\s+frecuentes)\b/iu', $message) !== 1;
  }

  /**
   * Packs a follow-up search for the intent that will answer with it.
   */
  private function foundPages(array $found): array {
    return ['pages' => $found['items'], 'rerank_meta' => $found['rerank_meta']];
  }

  /**
   * Builds the reply about the pages a follow-up asked for.
   */
  private function buildReplyReferenceResponse(array $intent, array $canonical_urls): array {
    $people = [
      ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
      ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
    ];

    if ($intent['type'] === 'shown_page') {
      $page = $intent['page'];
      $item = $this->loadShownPage($page);
      $excerpt = ReplyMemory::excerpt((string) ($item['full_answer'] ?? $item['answer'] ?? $item['description'] ?? ''));
      // The final safety check replaces a whole reply that reads like advice.
      // A page may say "you should"; then give the page and not its text.
      if (PostGenerationLegalAdviceDetector::containsLegalAdvice($excerpt)) {
        $excerpt = '';
      }

      return [
        'type' => 'shown_page',
        'response_mode' => 'answer',
        'reason_code' => 'shown_page_reopened',
        'message' => $excerpt !== ''
          ? $this->t('From “@title”: @excerpt', ['@title' => $page['title'], '@excerpt' => $excerpt])
          : $this->t('Here is the page “@title”.', ['@title' => $page['title']]),
        'results' => [$item ?? $page],
        'links' => [['label' => $this->t('Read the whole page'), 'url' => $page['url'], 'type' => 'link'], ...$people],
        'url' => $page['url'],
        'primary_action' => ['label' => (string) $this->t('Read the whole page'), 'url' => $page['url']],
      ];
    }

    if (empty($intent['pages'])) {
      return [
        'type' => 'no_more_pages',
        'response_mode' => 'navigate',
        'reason_code' => 'no_more_pages',
        'message' => $this->t("I don't have more pages about this. To talk with someone, call our Legal Advice Line or apply for help."),
        'links' => $people,
        'url' => $canonical_urls['hotline'],
        'primary_action' => ['label' => (string) $people[0]['label'], 'url' => $people[0]['url']],
      ];
    }

    return [
      'type' => 'resources',
      'response_mode' => 'answer',
      'reason_code' => $intent['type'] . '_found',
      'message' => $this->t('I found some information that might help:'),
      'results' => $intent['pages'],
      'fallback_url' => $canonical_urls['resources'],
      'primary_action' => ['label' => (string) $this->t('Browse Resources'), 'url' => $canonical_urls['resources']],
    ] + (isset($intent['rerank_meta']) ? ['_follow_up_rerank_meta' => $intent['rerank_meta']] : []);
  }

  /**
   * Loads a page a reply listed earlier, or NULL when it cannot be loaded.
   */
  private function loadShownPage(array $page): ?array {
    try {
      $item = str_starts_with($page['id'], 'faq_') ? $this->faqIndex->getById($page['id']) : NULL;
      foreach ($item !== NULL ? [] : $this->resourceFinder->findResources($page['title'], 3) as $candidate) {
        if (is_array($candidate) && ($candidate['url'] ?? '') === $page['url']) {
          return $candidate;
        }
      }
      return $item;
    }
    catch (\Throwable $e) {
      $this->logger->warning('A page listed earlier could not be loaded again: @class @error_signature', $this->buildExceptionContext($e));
      return NULL;
    }
  }

  /**
   * Builds the next-step branch menu for a structured resource parent.
   */
  private function buildSelectionBranchResponse(array $selection, array $canonical_urls, ResponseBuilder $builder): array {
    $resource_kind = (string) ($selection['resource_kind'] ?? 'forms');
    $topic_intent = (string) ($selection['topic_intent'] ?? '');
    $clarifier = $topic_intent !== '' && $this->topIntentsPack
      ? $this->topIntentsPack->getClarifier($topic_intent)
      : NULL;
    $children = $this->selectionRegistry->getChildren((string) ($selection['button_id'] ?? ''));
    $browse_url = $canonical_urls[$resource_kind] ?? $canonical_urls['resources'];
    $browse_label = $resource_kind === 'guides'
      ? (string) $this->t('Browse All Guides')
      : (string) $this->t('Browse All Forms');

    $response = [
      'type' => $resource_kind === 'guides' ? 'guide_finder_clarify' : 'form_finder_clarify',
      'response_mode' => 'clarify',
      'message' => !empty($clarifier['question'])
        ? (string) $clarifier['question']
        : (string) $this->t('What type of @label are you looking for?', ['@label' => mb_strtolower((string) ($selection['label'] ?? $resource_kind))]),
      'topic_suggestions' => [],
      'primary_action' => [
        'label' => $browse_label,
        'url' => $browse_url,
      ],
      'reason_code' => 'selection_branch_' . ((string) ($selection['button_id'] ?? 'branch')),
    ];
    if ($resource_kind === 'guides') {
      $response['guide_finder_mode'] = TRUE;
    }
    else {
      $response['form_finder_mode'] = TRUE;
    }

    $fallback_labels = [];
    foreach ($children as $child) {
      $child_label = trim((string) ($child['query_label'] ?? $child['label'] ?? ''));
      if ($child_label === '') {
        continue;
      }

      $fallback_labels[] = $child_label;
      $response['topic_suggestions'][] = [
        'label' => $child_label,
        'action' => (string) ($child['button_id'] ?? ''),
        'url' => $builder->resolveIntentUrl((string) ($child['target_intent'] ?? '')) ?: $browse_url,
      ];
    }

    if ($fallback_labels !== []) {
      $response['text_fallback'] = (string) $this->t('Choose an option: @options. You can also use @browse.', [
        '@options' => implode(', ', $fallback_labels),
        '@browse' => $browse_label,
      ]);
    }

    return $response;
  }

  /**
   * Builds the forms/guides finder response for normal and recovery flows.
   */
  private function buildFinderResponse(string $finder_type, string $query, array $intent, string $request_id, array $canonical_urls, $config, bool $allow_clarify = TRUE): array {
    $is_guides = $finder_type === 'guides';
    $browse_url = $canonical_urls[$finder_type] ?? $canonical_urls['resources'];
    $browse_label = $is_guides
      ? (string) $this->t('Browse All Guides')
      : (string) $this->t('Browse All Forms');
    $fallback_label = $is_guides
      ? (string) $this->t('Browse all guides')
      : (string) $this->t('Browse all forms');
    $resource_singular = $is_guides ? 'guide' : 'form';
    $resource_plural = $is_guides ? 'guides' : 'forms';
    $normalized_query = trim($query);
    $search_query = $is_guides
      ? $this->extractFinderTopicKeywords($normalized_query, 'guides')
      : $this->extractFormTopicKeywords($normalized_query);

    if ($search_query === '' && !$allow_clarify) {
      $search_query = $normalized_query;
    }

    if (!$config->get('enable_resources')) {
      return [
        'type' => 'navigation',
        'message' => $is_guides
          ? (string) $this->t('You can find guides on our Guides page.')
          : (string) $this->t('You can find forms on our Forms page.'),
      ];
    }

    if ($search_query === '') {
      if ($is_guides) {
        $this->logger->info(
          '[@request_id] Guide Finder clarification triggered for query_hash=@query_hash length=@query_length_bucket profile=@redaction_profile',
          $this->buildFinderQueryLogContext($request_id, $normalized_query)
        );
        return [
          'type' => 'guide_finder_clarify',
          'response_mode' => 'clarify',
          'message' => (string) $this->t('What type of guide do you need? Type a keyword (for example, eviction, divorce, or debt), or pick a category:'),
          'topic_suggestions' => [
            ['label' => $this->t('Housing & Eviction'), 'action' => 'guides_housing'],
            ['label' => $this->t('Family & Custody'), 'action' => 'guides_family'],
            ['label' => $this->t('Consumer & Debt'), 'action' => 'guides_consumer'],
            ['label' => $this->t('Seniors & Guardianship'), 'action' => 'guides_seniors'],
            ['label' => $this->t('Employment & Safety'), 'action' => 'guides_employment'],
            ['label' => $this->t('Health & Benefits'), 'action' => 'guides_benefits'],
            ['label' => $this->t('Protection Orders'), 'action' => 'guides_safety'],
          ],
          'primary_action' => [
            'label' => $browse_label,
            'url' => $browse_url,
          ],
          'text_fallback' => (string) $this->t('Type a guide topic like eviction, divorce, debt, employment, benefits, or safety. You can also browse all guides at @url.', [
            '@url' => $browse_url,
          ]),
          'guide_finder_mode' => TRUE,
        ];
      }

      $this->logger->info(
        '[@request_id] Form Finder clarification triggered for query_hash=@query_hash length=@query_length_bucket profile=@redaction_profile',
        $this->buildFinderQueryLogContext($request_id, $normalized_query)
      );
      return [
        'type' => 'form_finder_clarify',
        'response_mode' => 'clarify',
        'message' => (string) $this->t('What type of form do you need? You can type a keyword (for example, eviction, divorce, or debt), or pick a category:'),
        'topic_suggestions' => [
          ['label' => $this->t('Housing & Eviction'), 'action' => 'forms_housing'],
          ['label' => $this->t('Family & Custody'), 'action' => 'forms_family'],
          ['label' => $this->t('Consumer & Debt'), 'action' => 'forms_consumer'],
          ['label' => $this->t('Seniors & Guardianship'), 'action' => 'forms_seniors'],
          ['label' => $this->t('Safety & Protection Orders'), 'action' => 'forms_safety'],
          ['label' => $this->t('Health & Benefits'), 'action' => 'forms_benefits'],
        ],
        'primary_action' => [
          'label' => $browse_label,
          'url' => $browse_url,
        ],
        'text_fallback' => (string) $this->t('Type a form topic like eviction, divorce, debt, guardianship, safety, or benefits. You can also browse all forms at @url.', [
          '@url' => $browse_url,
        ]),
        'form_finder_mode' => TRUE,
      ];
    }

    $results = $is_guides
      ? $this->resourceFinder->findGuides($search_query, 6)
      : $this->resourceFinder->findForms($search_query, 6);

    $response = [
      'type' => 'resources',
      'response_mode' => 'navigate',
      'results' => $results,
      'fallback_url' => $browse_url,
      'fallback_label' => $fallback_label,
    ];
    if (count($results) > 0) {
      $response['message'] = $is_guides
        ? (string) $this->t('Here are some guides that might help:')
        : (string) $this->t('Here are some forms that might help:');
      $response['disclaimer'] = (string) $this->t('These are informational resources only. If you need legal advice, please apply for help or call our Legal Advice Line.');
      $response['caveat'] = $response['disclaimer'];

      $this->logger->info(
        $is_guides
          ? '[@request_id] Guide Finder search: query_hash=@query_hash length=@query_length_bucket keyword_count=@keyword_count results=@count'
          : '[@request_id] Form Finder search: query_hash=@query_hash length=@query_length_bucket keyword_count=@keyword_count results=@count',
        $this->buildFinderQueryLogContext($request_id, $normalized_query, $search_query, count($results))
      );

      return $response;
    }

    $intent_area = trim((string) ($intent['area'] ?? ''));
    $intent_topic = trim((string) ($intent['topic'] ?? ''));
    $scoped_queries = [];
    if ($intent_topic !== '') {
      $scoped_queries[] = [
        'query' => $intent_topic,
        'label' => $intent_topic,
      ];
    }
    if ($intent_area !== '') {
      $scoped_queries[] = [
        'query' => $intent_area,
        'label' => str_replace('_', ' ', $intent_area),
      ];
    }

    if ($scoped_queries !== [] && $config->get('enable_resources')) {
      foreach ($scoped_queries as $scope) {
        $broader_results = $this->resourceFinder->findResources((string) $scope['query'], 4);
        if (empty($broader_results)) {
          continue;
        }

        $response['type'] = 'resources';
        $response['results'] = $broader_results;
        $scope_label = (string) $scope['label'];
        $response['message'] = $is_guides
          ? (string) $this->t('I couldn\'t find exact guide matches, but here are related @scope resources:', ['@scope' => $scope_label])
          : (string) $this->t('I couldn\'t find exact form matches, but here are related @scope resources:', ['@scope' => $scope_label]);
        $response['disclaimer'] = (string) $this->t('These are informational resources only. If you need legal advice, please apply for help or call our Legal Advice Line.');
        $this->logger->info(
          $is_guides
            ? '[@request_id] Guides search broadened: keyword_count=@keyword_count scope=@scope results=@count'
            : '[@request_id] Forms search broadened: keyword_count=@keyword_count scope=@scope results=@count',
          [
            '@request_id' => $request_id,
            '@keyword_count' => ObservabilityPayloadMinimizer::keywordCount($search_query),
            '@scope' => $scope_label,
            '@count' => count($broader_results),
          ]
        );

        return $response;
      }
    }

    if ($scoped_queries !== [] && $allow_clarify) {
      $scope_label = (string) ($scoped_queries[0]['label'] ?? $resource_plural);
      $response['type'] = 'resources';
      $response['response_mode'] = 'navigate';
      $response['results'] = [];
      $response['message'] = (string) $this->t('I couldn\'t find exact @resource matches for @scope. You can browse all @resource_plural for more options.', [
        '@resource' => $resource_singular,
        '@resource_plural' => $resource_plural,
        '@scope' => $scope_label,
      ]);
      $response['primary_action'] = [
        'label' => $browse_label,
        'url' => $browse_url,
      ];
      $response['text_fallback'] = (string) $this->t('Browse all @resource_plural at @url for more options related to @scope.', [
        '@resource_plural' => $resource_plural,
        '@url' => $browse_url,
        '@scope' => $scope_label,
      ]);
      $response['caveat'] = (string) $this->t('This is general information, not legal advice. For legal advice, call our Legal Advice Line or apply for help.');

      $this->logger->info(
        $is_guides
          ? '[@request_id] Scoped guide search exhausted without broad fallback: query_hash=@query_hash scope=@scope'
          : '[@request_id] Scoped form search exhausted without broad fallback: query_hash=@query_hash scope=@scope',
        $this->buildFinderQueryLogContext($request_id, $normalized_query) + ['@scope' => $scope_label]
      );

      return $response;
    }

    if ($allow_clarify) {
      if ($is_guides) {
        $response['type'] = 'guide_finder_clarify';
        $response['response_mode'] = 'clarify';
        $response['message'] = (string) $this->t('I couldn\'t find matching guides for that query. Try a different keyword, or pick a topic:');
        $response['topic_suggestions'] = [
          ['label' => $this->t('Housing & Eviction'), 'action' => 'guides_housing'],
          ['label' => $this->t('Family & Custody'), 'action' => 'guides_family'],
          ['label' => $this->t('Consumer & Debt'), 'action' => 'guides_consumer'],
          ['label' => $this->t('Seniors & Guardianship'), 'action' => 'guides_seniors'],
        ];
        $response['primary_action'] = [
          'label' => $browse_label,
          'url' => $browse_url,
        ];
        $response['text_fallback'] = (string) $this->t('Try a different guide keyword, or choose a topic like Housing, Family, Consumer, or Seniors. You can also browse all guides at @url.', [
          '@url' => $browse_url,
        ]);
      }
      else {
        $response['type'] = 'form_finder_clarify';
        $response['response_mode'] = 'clarify';
        $response['message'] = (string) $this->t('I couldn\'t find matching forms for that query. Try a different keyword, or pick a topic:');
        $response['topic_suggestions'] = [
          ['label' => $this->t('Housing & Eviction'), 'action' => 'forms_housing'],
          ['label' => $this->t('Family & Custody'), 'action' => 'forms_family'],
          ['label' => $this->t('Consumer & Debt'), 'action' => 'forms_consumer'],
          ['label' => $this->t('Seniors & Guardianship'), 'action' => 'forms_seniors'],
        ];
        $response['primary_action'] = [
          'label' => $browse_label,
          'url' => $browse_url,
        ];
        $response['text_fallback'] = (string) $this->t('Try a different form keyword, or choose a topic like Housing, Family, Consumer, or Seniors. You can also browse all forms at @url.', [
          '@url' => $browse_url,
        ]);
      }

      $response['caveat'] = (string) $this->t('This is general information, not legal advice. For legal advice, call our Legal Advice Line or apply for help.');

      $this->logger->info(
        $is_guides
          ? '[@request_id] Guide Finder search: query_hash=@query_hash length=@query_length_bucket keyword_count=@keyword_count results=@count'
          : '[@request_id] Form Finder search: query_hash=@query_hash length=@query_length_bucket keyword_count=@keyword_count results=@count',
        $this->buildFinderQueryLogContext($request_id, $normalized_query, $search_query, 0)
      );

      return $response;
    }

    $response['type'] = 'resources';
    $response['response_mode'] = 'navigate';
    $response['message'] = (string) $this->t('I couldn\'t find exact @resource matches for "@topic". You can browse all @resource_plural for more options.', [
      '@resource' => $resource_singular,
      '@resource_plural' => $resource_plural,
      '@topic' => $normalized_query !== '' ? $normalized_query : $resource_plural,
    ]);
    $response['caveat'] = (string) $this->t('This is general information, not legal advice. For legal advice, call our Legal Advice Line or apply for help.');

    $this->logger->info(
      '[@request_id] Structured selection recovery exhausted: resource=@resource topic_hash=@query_hash length=@query_length_bucket area=@area',
      $this->buildFinderQueryLogContext($request_id, $normalized_query) + [
        '@resource' => $resource_plural,
        '@area' => $intent_area !== '' ? $intent_area : 'none',
      ]
    );

    return $response;
  }

  /**
   * Adds structured selection metadata to response suggestion arrays.
   */
  private function decorateSelectionSuggestions(array $response): array {
    if (!empty($response['topic_suggestions']) && is_array($response['topic_suggestions'])) {
      $response['topic_suggestions'] = $this->selectionRegistry->decorateSuggestions($response['topic_suggestions']);
    }

    if (!empty($response['suggestions']) && is_array($response['suggestions'])) {
      $response['suggestions'] = $this->selectionRegistry->decorateSuggestions($response['suggestions']);
    }

    return $response;
  }

  /**
   * Infers the current active branch from the response menu shape.
   */
  private function inferActiveSelectionFromResponse(array $response): ?array {
    $parent_ids = [];
    foreach (($response['topic_suggestions'] ?? []) as $suggestion) {
      if (!is_array($suggestion) || empty($suggestion['selection']) || !is_array($suggestion['selection'])) {
        continue;
      }
      $parent_button_id = trim((string) ($suggestion['selection']['parent_button_id'] ?? ''));
      if ($parent_button_id !== '') {
        $parent_ids[$parent_button_id] = TRUE;
      }
    }

    if (count($parent_ids) === 1) {
      $parent_button_id = array_key_first($parent_ids);
      return $this->selectionRegistry->resolve($parent_button_id, NULL, NULL, 'response_menu');
    }

    return match ((string) ($response['type'] ?? '')) {
      'forms_inventory', 'form_finder_clarify' => $this->selectionRegistry->resolve('forms', 'Forms', '', 'response_menu'),
      'guides_inventory', 'guide_finder_clarify' => $this->selectionRegistry->resolve('guides', 'Guides', '', 'response_menu'),
      'services_inventory' => $this->selectionRegistry->resolve('topics', 'Services', '', 'response_menu'),
      default => NULL,
    };
  }

  /**
   * Computes a stable assistant-menu signature for repeat-menu recovery.
   */
  private function buildMenuSignature(array $response): string {
    if (empty($response['topic_suggestions']) || !is_array($response['topic_suggestions'])) {
      return '';
    }

    $buttons = [];
    foreach ($response['topic_suggestions'] as $suggestion) {
      if (!is_array($suggestion)) {
        continue;
      }

      $button_id = '';
      if (!empty($suggestion['selection']) && is_array($suggestion['selection'])) {
        $button_id = trim((string) ($suggestion['selection']['button_id'] ?? ''));
      }
      if ($button_id === '') {
        $button_id = trim((string) ($suggestion['action'] ?? ''));
      }
      if ($button_id !== '') {
        $buttons[] = $button_id;
      }
    }

    if ($buttons === []) {
      return '';
    }

    return json_encode([
      'type' => (string) ($response['type'] ?? 'unknown'),
      'buttons' => array_values($buttons),
    ]);
  }

  /**
   * Returns TRUE when a child selection repeated the exact prior menu.
   */
  private function shouldRecoverRepeatedSelectionMenu(?array $selection, array $response, string $prior_menu_signature): bool {
    if (!is_array($selection) || $prior_menu_signature === '') {
      return FALSE;
    }

    if (($selection['kind'] ?? '') !== 'resource_child') {
      return FALSE;
    }

    $current_signature = $this->buildMenuSignature($response);
    if ($current_signature === '') {
      return FALSE;
    }

    return hash_equals($prior_menu_signature, $current_signature);
  }

  /**
   * Prefixes the assistant copy with the exact structured selection once.
   */
  private function prefixSelectionAcknowledgement(array $response, ?array $selection, bool $is_back = FALSE): array {
    if (!is_array($selection)) {
      return $response;
    }

    $label = trim((string) ($selection['label'] ?? ''));
    $message = trim((string) ($response['message'] ?? ''));
    if ($label === '' || $message === '') {
      return $response;
    }

    if (!$is_back && str_contains(mb_strtolower($message), mb_strtolower($label))) {
      return $response;
    }

    $prefix = $is_back
      ? 'Back to ' . $label . '.'
      : $label . '.';
    $response['message'] = trim($prefix . ' ' . $message);

    return $response;
  }

  /**
   * Strips internal fallback/debug copy from the public response contract.
   */
  private function sanitizeResponseCopy(array $response): array {
    foreach (['message', 'text_fallback'] as $key) {
      if (empty($response[$key]) || !is_string($response[$key])) {
        continue;
      }

      $response[$key] = trim(str_replace('I may be repeating myself.', '', $response[$key]));
      // Spaces only: line breaks separate the paragraphs of a reply.
      $response[$key] = (string) preg_replace('/\h{2,}/u', ' ', $response[$key]);
    }

    if (($response['message'] ?? '') === '') {
      $response['message'] = (string) $this->t('Choose one of these options, or contact our Legal Advice Line for direct help.');
    }

    return $response;
  }

  /**
   * Returns normalized request-trust diagnostics for the supplied request.
   */
  private function inspectRequestTrust(Request $request): array {
    if ($this->requestTrustInspector) {
      return $this->requestTrustInspector->inspectRequest($request);
    }

    $forwarded_for = trim((string) $request->headers->get('X-Forwarded-For', ''));
    $forwarded_headers = [
      'x_forwarded_for' => $forwarded_for !== '' ? $forwarded_for : NULL,
      'x_forwarded_host' => ($value = trim((string) $request->headers->get('X-Forwarded-Host', ''))) !== '' ? $value : NULL,
      'x_forwarded_port' => ($value = trim((string) $request->headers->get('X-Forwarded-Port', ''))) !== '' ? $value : NULL,
      'x_forwarded_proto' => ($value = trim((string) $request->headers->get('X-Forwarded-Proto', ''))) !== '' ? $value : NULL,
      'forwarded' => ($value = trim((string) $request->headers->get('Forwarded', ''))) !== '' ? $value : NULL,
    ];
    $forwarded_header_present = FALSE;
    foreach ($forwarded_headers as $value) {
      if ($value !== NULL && $value !== '') {
        $forwarded_header_present = TRUE;
        break;
      }
    }

    $effective_client_ip = (string) ($request->getClientIp() ?? $request->server->get('REMOTE_ADDR', ''));
    $remote_addr = (string) $request->server->get('REMOTE_ADDR', '');
    $forwarded_for_chain = $forwarded_for !== '' ? array_map('trim', explode(',', $forwarded_for)) : [];
    $effective_client_ip_chain = $effective_client_ip !== '' ? [$effective_client_ip] : [];
    $redundant_self_forwarded_chain = $this->isRedundantSelfForwardedChain(
      $remote_addr,
      $effective_client_ip,
      $effective_client_ip_chain,
      $forwarded_for_chain,
    );
    $status = RequestTrustInspector::STATUS_DIRECT_REMOTE_ADDR;
    if ($forwarded_header_present) {
      $status = $redundant_self_forwarded_chain
        ? RequestTrustInspector::STATUS_REDUNDANT_SELF_FORWARDED_CHAIN
        : RequestTrustInspector::STATUS_FORWARDED_HEADERS_UNTRUSTED;
    }

    return [
      'status' => $status,
      'effective_client_ip' => $effective_client_ip,
      'effective_client_ip_chain' => $effective_client_ip_chain,
      'forwarded_for_chain' => $forwarded_for_chain,
      'remote_addr' => $remote_addr,
      'reverse_proxy_enabled' => FALSE,
      'configured_trusted_proxies' => [],
      'configured_trusted_headers' => NULL,
      'runtime_trusted_proxies' => [],
      'runtime_trusted_header_set' => Request::getTrustedHeaderSet(),
      'forwarded_header_present' => $forwarded_header_present,
      'forwarded_headers' => $forwarded_headers,
      'remote_addr_is_configured_proxy' => FALSE,
      'remote_addr_is_runtime_trusted_proxy' => FALSE,
      'redundant_self_forwarded_chain' => $redundant_self_forwarded_chain,
      'invalid_configured_proxy_entries' => [],
    ];
  }

  /**
   * Resolves request identity for flood keys and logs trust-chain warnings.
   */
  private function resolveFloodTrustContext(Request $request, string $request_id, string $event): array {
    $trust_context = $this->inspectRequestTrust($request);
    if ($this->shouldLogFloodTrustWarning($trust_context)) {
      $this->logger->warning(
        'event={event} request_id={request_id} trust_status={trust_status} effective_client_ip={effective_client_ip} remote_addr={remote_addr} forwarded_for={forwarded_for} configured_trusted_proxies={configured_trusted_proxies} runtime_trusted_proxies={runtime_trusted_proxies}',
        [
          'event' => $event,
          'request_id' => $request_id,
          'trust_status' => (string) ($trust_context['status'] ?? RequestTrustInspector::STATUS_DIRECT_REMOTE_ADDR),
          'effective_client_ip' => (string) ($trust_context['effective_client_ip'] ?? ''),
          'remote_addr' => (string) ($trust_context['remote_addr'] ?? ''),
          'forwarded_for' => (string) (($trust_context['forwarded_headers']['x_forwarded_for'] ?? NULL) ?? ''),
          'configured_trusted_proxies' => json_encode($trust_context['configured_trusted_proxies'] ?? []),
          'runtime_trusted_proxies' => json_encode($trust_context['runtime_trusted_proxies'] ?? []),
        ],
      );
    }
    return $trust_context;
  }

  /**
   * Returns TRUE when forwarded IPs only repeat REMOTE_ADDR.
   */
  private function isRedundantSelfForwardedChain(string $remote_addr, string $effective_client_ip, array $effective_client_ips, array $forwarded_for_chain): bool {
    if ($remote_addr === '' || $forwarded_for_chain === [] || $effective_client_ip !== $remote_addr) {
      return FALSE;
    }

    foreach ($forwarded_for_chain as $forwarded_ip) {
      if (!is_string($forwarded_ip) || $forwarded_ip === '' || $forwarded_ip !== $remote_addr) {
        return FALSE;
      }
    }

    foreach ($effective_client_ips as $effective_ip) {
      if (!is_string($effective_ip) || $effective_ip === '' || $effective_ip !== $remote_addr) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Returns TRUE when the trust context represents a material flood-key risk.
   */
  private function shouldLogFloodTrustWarning(array $trust_context): bool {
    if (empty($trust_context['forwarded_header_present'])) {
      return FALSE;
    }

    if (!empty($trust_context['invalid_configured_proxy_entries'])) {
      return TRUE;
    }

    $status = (string) ($trust_context['status'] ?? RequestTrustInspector::STATUS_DIRECT_REMOTE_ADDR);
    if ($status === RequestTrustInspector::STATUS_TRUSTED_FORWARDED_CHAIN) {
      return FALSE;
    }
    if ($status === RequestTrustInspector::STATUS_TRUSTED_PROXY_MISMATCH) {
      return TRUE;
    }

    $remote_addr = (string) ($trust_context['remote_addr'] ?? '');
    $effective_client_ip = (string) ($trust_context['effective_client_ip'] ?? '');
    if ($effective_client_ip !== '' && $remote_addr !== '' && $effective_client_ip !== $remote_addr) {
      return TRUE;
    }

    foreach (($trust_context['forwarded_for_chain'] ?? []) as $forwarded_ip) {
      if (is_string($forwarded_ip) && $forwarded_ip !== '' && $forwarded_ip !== $remote_addr) {
        return TRUE;
      }
    }

    if (!empty($trust_context['remote_addr_is_configured_proxy']) || !empty($trust_context['remote_addr_is_runtime_trusted_proxy'])) {
      return TRUE;
    }

    if ($remote_addr === '') {
      return FALSE;
    }

    return filter_var($remote_addr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === FALSE;
  }

  /**
   * Returns the current request when one exists, otherwise a synthetic request.
   */
  private function currentDiagnosticsRequest(): Request {
    $container = \Drupal::getContainer();
    if ($container && $container->has('request_stack')) {
      $current_request = $container->get('request_stack')->getCurrentRequest();
      if ($current_request instanceof Request) {
        return $current_request;
      }
    }

    return Request::create('https://localhost/assistant/api/health', 'GET');
  }

  /**
   * Runs an FAQ search at most once per message for a given query and limit.
   *
   * The early retrieval pass and the FAQ / last-resort branches of
   * processIntent() search the same text. FaqIndex only caches results that
   * carry no vector matches, so without this the second call repeats the
   * whole lexical + embedding + vector round trip.
   */
  private function searchFaqOnce(string $query, int $limit): array {
    return $this->faqSearchMemo[$limit . '|' . $query] ??= $this->faqIndex->search($query, $limit);
  }

  /**
   * Answers a message while the chat is turned off.
   *
   * Runs before everything else a message goes through, rate limits
   * included: the request body is never read, no outside service is called,
   * and someone in danger is never told to wait a minute. The visit is only
   * counted. The reply type has no case of its own in the widget, which then
   * shows the message and its buttons, so pages cached before this existed
   * draw it too.
   */
  private function chatOffResponse(Request $request, string $request_id): JsonResponse {
    $this->analyticsLogger->log('chat_off');
    $reply = $this->contactReplyBuilder()->chatOff(ilas_site_assistant_get_canonical_urls());

    return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_MESSAGE, [
      'type' => 'chat_off',
      'response_mode' => 'navigate',
      'message' => $reply['message'],
      'links' => $reply['links'],
      'reason_code' => ContactReplyBuilder::REASON_CHAT_OFF,
      'request_id' => $request_id,
      'confidence' => 1.0,
      'citations' => [],
      'decision_reason' => ContactReplyBuilder::REASON_CHAT_OFF,
    ], 200, [], $request_id, TRUE, 'message.chat_off');
  }

  /**
   * Handles incoming chat messages.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with assistant reply.
   */
  public function message(Request $request) {
    // Resolve correlation ID: accept inbound header or generate new UUID.
    $request_id = $this->resolveCorrelationId($request);
    $this->primePerformanceMonitoring($request, PerformanceMonitor::ENDPOINT_MESSAGE);
    if ($this->assistantSwitch?->isOff()) {
      return $this->chatOffResponse($request, $request_id);
    }
    $this->faqSearchMemo = [];
    $this->quickButtonContext = [];
    $start_time = microtime(TRUE);
    $runtime_context = $this->buildLangfuseRuntimeContext();
    $langfuse_base_metadata = $this->buildLangfuseBaseTraceMetadata($request_id, NULL, [
      'endpoint' => 'message',
      'turn_type' => 'unknown',
      'history_length' => 0,
    ]);
    $langfuse_tags = $this->buildLangfuseTraceTags('message', ['turn']);
    $this->langfuseTracer?->startTrace(
      $request_id,
      'assistant.message',
      $langfuse_base_metadata,
      NULL,
      $this->buildLangfuseSessionId(NULL, $request_id),
      $langfuse_tags,
      NULL,
      $runtime_context['release'] !== '' ? $runtime_context['release'] : NULL,
      $runtime_context['git_sha'] !== '' ? $runtime_context['git_sha'] : NULL,
    );
    $this->langfuseTracer?->addEvent('request.entry', $langfuse_base_metadata);

    $finish_validation_trace = function (array $response_body, int $status_code, string $reason_code, array $extra_metadata = []) use (&$langfuse_base_metadata, $start_time): void {
      $response_type = (string) ($response_body['type'] ?? 'validation');
      $this->langfuseTracer?->addEvent('request.validation_failed', array_merge(
        $langfuse_base_metadata,
        [
          'status_code' => $status_code,
          'reason_code' => $reason_code,
          'response_type' => $response_type,
        ],
        $extra_metadata,
      ), $status_code >= 500 ? 'ERROR' : 'WARNING');
      $this->langfuseTracer?->endTrace(
        output: NULL,
        metadata: array_merge(
          $langfuse_base_metadata,
          [
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
            'success' => FALSE,
            'status_code' => $status_code,
            'response_type' => $response_type,
            'reason_code' => $reason_code,
          ],
          $extra_metadata,
        ),
      );
    };

    // Rate limiting — keyed by client IP.
    $config = $this->configFactory->get('ilas_site_assistant.settings');
    $trust_context = $this->resolveFloodTrustContext($request, $request_id, 'assistant_message_flood_identity');
    $ip = (string) ($trust_context['effective_client_ip'] ?? '');
    $flood_id = 'ilas_assistant:' . $ip;
    $per_min = (int) ($config->get('rate_limit_per_minute') ?? 15);
    $per_hr = (int) ($config->get('rate_limit_per_hour') ?? 120);

    if (!$this->flood->isAllowed('ilas_assistant_min', $per_min, 60, $flood_id)) {
      $finish_validation_trace([
        'type' => 'rate_limit',
      ], 429, 'rate_limit_minute');
      return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_MESSAGE, [
        'error' => 'Too many requests. Please wait a moment before trying again.',
        'type' => 'rate_limit',
        'request_id' => $request_id,
      ], 429, ['Retry-After' => '60'], $request_id, FALSE, 'message.rate_limit_minute', TRUE);
    }
    if (!$this->flood->isAllowed('ilas_assistant_hr', $per_hr, 3600, $flood_id)) {
      $finish_validation_trace([
        'type' => 'rate_limit',
      ], 429, 'rate_limit_hour');
      return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_MESSAGE, [
        'error' => 'You have reached the hourly limit. Please try again later.',
        'type' => 'rate_limit',
        'request_id' => $request_id,
      ], 429, ['Retry-After' => '3600'], $request_id, FALSE, 'message.rate_limit_hour', TRUE);
    }
    $this->flood->register('ilas_assistant_min', 60, $flood_id);
    $this->flood->register('ilas_assistant_hr', 3600, $flood_id);

    // Validate content type.
    $content_type = (string) $request->headers->get('Content-Type', '');
    if (strpos($content_type, 'application/json') === FALSE) {
      $finish_validation_trace([], 400, 'invalid_content_type');
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_MESSAGE,
        ['error' => 'Invalid content type', 'request_id' => $request_id],
        400,
        [],
        $request_id,
        FALSE,
        'message.invalid_content_type',
        TRUE,
      );
    }

    // Parse request body.
    $content = $request->getContent();
    if (strlen($content) > 2000) {
      $finish_validation_trace([], 413, 'request_too_large');
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_MESSAGE,
        ['error' => 'Request too large', 'request_id' => $request_id],
        413,
        [],
        $request_id,
        FALSE,
        'message.request_too_large',
        TRUE,
      );
    }

    $data = json_decode($content, TRUE);
    if (json_last_error() !== JSON_ERROR_NONE || empty($data['message'])) {
      $finish_validation_trace([], 400, 'invalid_request');
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_MESSAGE,
        ['error' => 'Invalid request', 'request_id' => $request_id],
        400,
        [],
        $request_id,
        FALSE,
        'message.invalid_request',
        TRUE,
      );
    }

    // Parse ephemeral conversation ID (client-generated UUID).
    $conversation_id = NULL;
    $server_history = [];
    $clarify_meta = [
      'clarify_count' => 0,
      'prior_question_hash' => '',
      'updated_at' => 0,
    ];
    $selection_state = [
      'active_selection' => NULL,
      'last_menu_signature' => '',
    ];
    $conversation_context_summary = $this->conversationContextSummary
      ? $this->conversationContextSummary->normalizeStoredSummary([])
      : [];
    $active_selection = NULL;
    $resolved_selection = NULL;
    $selection_back_navigation = FALSE;

    // Compute session fingerprint for conversation cache binding.
    $session_fingerprint = '';
    if ($request->hasSession() && $request->getSession()->isStarted()) {
      $session_fingerprint = hash('sha256', $request->getSession()->getId());
    }

    if ($this->isUuidV4($data['conversation_id'] ?? NULL)) {
      $conversation_id = $data['conversation_id'];
      $cache_key = 'ilas_conv:' . $conversation_id;
      $cached = $this->conversationCache->get($cache_key);
      if ($cached) {
        $cached_data = $cached->data;
        $stored_fp = $cached_data['_session_fp'] ?? '';
        if ($stored_fp !== '' && $session_fingerprint !== '' && $stored_fp !== $session_fingerprint) {
          // Notice on purpose: this guard fully mitigates the mismatch by
          // treating it as a new conversation, so per-event Sentry alerts
          // carry no actionable signal (PHP-2M). The watchdog record remains
          // available on-box.
          $this->logger->notice(
            '[@request_id] Conversation cache session mismatch for @conv_id — treating as new conversation.',
            ['@request_id' => $request_id, '@conv_id' => $conversation_id]
          );
        }
        else {
          $server_history = is_array($cached_data) ? array_filter($cached_data, 'is_int', ARRAY_FILTER_USE_KEY) : [];
          if ($this->conversationContextSummary && is_array($cached_data)) {
            $conversation_context_summary = $this->conversationContextSummary->normalizeStoredSummary(
              $cached_data['conversation_context_summary'] ?? []
            );
          }
        }
      }
      $clarify_meta = $this->loadClarifyMeta($conversation_id);
      $selection_state = $this->selectionStateStore->load($conversation_id, $session_fingerprint);
      $active_selection = $this->normalizePersistedSelection($selection_state['active_selection'] ?? NULL);
    }

    $langfuse_base_metadata = $this->buildLangfuseBaseTraceMetadata($request_id, $conversation_id, [
      'endpoint' => 'message',
      'turn_type' => 'unknown',
      'history_length' => count($server_history),
    ]);
    $this->langfuseTracer?->appendTraceMetadata($langfuse_base_metadata);
    $this->langfuseTracer?->setTraceContext(
      $this->buildLangfuseSessionId($conversation_id, $request_id),
      $langfuse_tags,
      NULL,
      $runtime_context['release'] !== '' ? $runtime_context['release'] : NULL,
      $runtime_context['git_sha'] !== '' ? $runtime_context['git_sha'] : NULL,
    );

    try {
      $context = $this->normalizeRequestContext($data['context'] ?? NULL);
    }
    catch (\InvalidArgumentException $e) {
      $finish_validation_trace([
        'type' => 'validation',
      ], 400, 'invalid_context');
      return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_MESSAGE, [
        'error' => 'Invalid request',
        'error_code' => 'invalid_context',
        'message' => 'Context must be a JSON object when provided.',
        'request_id' => $request_id,
      ], 400, [], $request_id, FALSE, 'message.invalid_context', TRUE);
    }

    // Guard against runaway processing: cap message pipeline to 25 seconds.
    // The client has a 15s AbortController timeout but the server would
    // otherwise continue until PHP max_execution_time kills it.
    $previous_time_limit = (int) ini_get('max_execution_time');
    set_time_limit(25);

    try {

      $context_trace_metadata = $this->buildLangfuseRequestContextMetadata($context);
      if ($context_trace_metadata !== []) {
        $langfuse_base_metadata = array_merge($langfuse_base_metadata, $context_trace_metadata);
        $this->langfuseTracer?->appendTraceMetadata($context_trace_metadata);
      }

      $user_message = $this->sanitizeInput($data['message']);
      if ($user_message === '') {
        $finish_validation_trace([
          'type' => 'validation',
        ], 400, 'invalid_message', $context_trace_metadata);
        return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_MESSAGE, [
          'error' => 'Invalid request',
          'error_code' => 'invalid_message',
          'message' => 'Message is empty after sanitization.',
          'request_id' => $request_id,
        ], 400, [], $request_id, FALSE, 'message.invalid_message', TRUE);
      }
      // Normalize for classifier checks: strips evasion techniques
      // (interstitial punctuation, Unicode tricks, spaced-out letters).
      // $user_message is kept intact for display, intent routing, and retrieval.
      $normalized_message = InputNormalizer::normalize($user_message);
      $langfuse_input = $this->buildLangfuseInputPayload($user_message);
      $this->langfuseTracer?->setTraceInput($langfuse_input['display']);
      $this->langfuseTracer?->appendTraceMetadata(array_merge(
      $langfuse_input['metadata'],
      $context_trace_metadata,
      [
        'history_length' => count($server_history),
      ],
      ));

      // Check for DEBUG mode (server-side env var only).
      $debug_mode = $this->isDebugMode($request);
      // The privileged `diagnostics` envelope (which can include redacted
      // conversation context) is gated behind explicit authorization. The
      // always-public `meta` envelope below carries only non-PII proof
      // signals (provider id, model id, used/attempted/blocked booleans,
      // intent label) so external probes like promptfoo can prove what the
      // assistant did without holding a diagnostics token.
      $diagnostics_meta = $this->isDiagnosticsMetadataAllowed($request, $context)
      ? $this->buildDiagnosticsContract()
      : NULL;
      $public_meta = $this->buildDiagnosticsContract();

      // Initialize debug metadata.
      $debug_meta = $debug_mode ? [
        'timestamp' => date('c'),
        'intent_selected' => NULL,
        'intent_confidence' => NULL,
        'intent_source' => 'rule_based',
        'extracted_keywords' => [],
        'retrieval_results' => [],
        'retrieval_confidence' => NULL,
        'final_action' => NULL,
        'reason_code' => NULL,
        'gate_decision' => NULL,
        'gate_reason_code' => NULL,
        'gate_confidence' => NULL,
        'safety_flags' => [],
        'pre_routing_decision' => NULL,
        'policy_check' => ['passed' => TRUE, 'violation_type' => NULL],
        'llm_used' => FALSE,
        'processing_stages' => [],
      ] : NULL;

      // Abuse detection: repeated identical messages.
      if ($conversation_id && count($server_history) >= 3) {
        $recent_messages = array_column(array_slice($server_history, -3), 'text');
        if (count(array_unique($recent_messages)) === 1 && $recent_messages[0] === PiiRedactor::redactForStorage($user_message, 200)) {
          $response_data = [
            'type' => 'escalation',
            'escalation_type' => 'repeated',
            'message' => (string) $this->t('It looks like you may be having trouble. Please call our Legal Advice Line for direct assistance.'),
            'actions' => $this->getEscalationActions(),
            'request_id' => $request_id,
          ];
          $this->analyticsLogger->log('repeated_message');
          $langfuse_output = $this->buildLangfuseOutputPayload(
          (string) ($response_data['message'] ?? ''),
          (string) ($response_data['type'] ?? 'unknown'),
          'repeated_message_escalation',
          );
          $this->langfuseTracer?->endTrace(
            output: $langfuse_output['display'],
            metadata: array_merge(
            $langfuse_base_metadata,
            [
              'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
              'success' => TRUE,
              'response_type' => $response_data['type'] ?? 'unknown',
              'reason_code' => 'repeated_message_escalation',
              'fallback_path' => 'repeated_message_escalation',
            ],
            $langfuse_output['metadata'],
            ),
          );
          $response_data = $this->assembleContractFields($response_data, NULL, 'safety');
          $public_meta['safety']['blocked'] = FALSE;
          $public_meta['safety']['stage'] = 'escalation_redirect';
          $public_meta['safety']['class'] = 'repeated_message';
          $public_meta['safety']['reason_code'] = 'repeated_message_escalation';
          $public_meta['generation']['used'] = FALSE;
          $public_meta['generation']['reason'] = 'repeated_message_escalation';
          $response_data['meta'] = $public_meta;
          if (is_array($diagnostics_meta)) {
            $diagnostics_meta = array_replace_recursive($diagnostics_meta, $public_meta);
            $response_data = $this->attachDiagnosticsMetadata($response_data, $diagnostics_meta);
          }
          return $this->monitoredJsonResponse(
            $request,
            PerformanceMonitor::ENDPOINT_MESSAGE,
            $response_data,
            200,
            [],
            $request_id,
            TRUE,
            'message.repeated_message_escalation',
          );
        }
      }

      // Compute A/B testing variant assignments (deterministic per conversation).
      $ab_assignments = [];
      if ($conversation_id && $this->abTesting && $this->abTesting->isEnabled()) {
        $ab_assignments = $this->abTesting->getAssignments($conversation_id);
        if (!empty($ab_assignments)) {
          $this->analyticsLogger->log('ab_assignment', ObservabilityPayloadMinimizer::serializeAssignments($ab_assignments));
        }
      }

      // Extract keywords for debug (avoid storing raw user text).
      if ($debug_mode) {
        $debug_meta['extracted_keywords'] = $this->extractKeywords($user_message);
        if (!empty($ab_assignments)) {
          $debug_meta['ab_assignments'] = $ab_assignments;
        }
        $debug_meta['processing_stages'][] = 'input_sanitized';
      }

      // ─── PRE-ROUTING DECISION CONTRACT (v3.0) ────────────────────────
      // Safety, out-of-scope, policy fallback, and urgency override precedence
      // are evaluated once by PreRoutingDecisionEngine.
      // ─────────────────────────────────────────────────────────────────
      $this->langfuseTracer?->startSpan('pre_routing.evaluate');
      // Personal details: take them out and answer the rest (B-004). A
      // message with a phone number or an email address in it used to be
      // refused whole. PersonalDetailsStep judges the message as typed first,
      // so that a crisis is always answered as a crisis; otherwise the
      // identifiers are removed and the rest is judged again. From here on
      // nothing sees them: not routing, search, the language services, the
      // stored conversation or the logs.
      $details_step = PersonalDetailsStep::decide($this->preRoutingDecisionEngine, $user_message);
      $pre_routing_decision = $details_step['decision'];
      if ($details_step['removed'] !== []) {
        $user_message = $details_step['message'];
        $normalized_message = InputNormalizer::normalize($user_message);
        $this->personalDetailsRemoved = TRUE;
        $this->logger->notice('[@request_id] Personal details removed from the message before answering: @kinds', [
          '@request_id' => $request_id,
          '@kinds' => implode(', ', $details_step['removed']),
        ]);
      }
      $safety_classification = $pre_routing_decision['safety'];
      $oos_classification = $pre_routing_decision['oos'];
      $policy_result = $pre_routing_decision['policy'];
      $safety_flags_for_gate = $pre_routing_decision['urgency_signals'] ?? [];
      $routing_override_intent = $pre_routing_decision['routing_override_intent'];

      if (!empty($pre_routing_decision['spelling_second_look'])) {
        // The typed text matched no crisis pattern; its spelling-repaired
        // copy did. Logged without the message, to count how often it fires.
        $this->logger->notice('[@request_id] Safety spelling second look: crisis reply from the repaired copy, reason=@reason', [
          '@request_id' => $request_id,
          '@reason' => $pre_routing_decision['reason_code'],
        ]);
      }
      if (!empty($pre_routing_decision['spelling_second_look_cancelled'])) {
        // The typed text matched a crisis pattern; its spelling-repaired
        // copy did not, so the crisis reply was not given. Logged without
        // the message, to count how often it fires.
        $this->logger->notice('[@request_id] Safety spelling second look: crisis reply for the typed text dropped, the repaired copy is not a crisis, decision=@decision', [
          '@request_id' => $request_id,
          '@decision' => $pre_routing_decision['decision_type'],
        ]);
      }

      if ($debug_mode) {
        $debug_meta['safety_flags'] = $safety_flags_for_gate;
        $debug_meta['safety_classification'] = [
          'class' => $safety_classification['class'] ?? SafetyClassifier::CLASS_SAFE,
          'reason_code' => $safety_classification['reason_code'] ?? 'safe',
          'escalation_level' => $safety_classification['escalation_level'] ?? SafetyClassifier::ESCALATION_NONE,
          'is_safe' => $safety_classification['is_safe'] ?? TRUE,
        ];
        $debug_meta['oos_classification'] = [
          'is_out_of_scope' => $oos_classification['is_out_of_scope'] ?? FALSE,
          'category' => $oos_classification['category'] ?? OutOfScopeClassifier::CATEGORY_IN_SCOPE,
          'reason_code' => $oos_classification['reason_code'] ?? 'in_scope',
          'response_type' => $oos_classification['response_type'] ?? OutOfScopeClassifier::RESPONSE_IN_SCOPE,
        ];
        $debug_meta['policy_check'] = [
          'passed' => !($policy_result['violation'] ?? FALSE),
          'violation_type' => $policy_result['type'] ?? NULL,
        ];
        $debug_meta['pre_routing_decision'] = [
          'decision_type' => $pre_routing_decision['decision_type'],
          'winner_source' => $pre_routing_decision['winner_source'],
          'reason_code' => $pre_routing_decision['reason_code'],
          'routing_override_intent' => $routing_override_intent,
          'spelling_second_look' => !empty($pre_routing_decision['spelling_second_look']),
          'spelling_second_look_cancelled' => !empty($pre_routing_decision['spelling_second_look_cancelled']),
        ];
        $debug_meta['processing_stages'][] = 'safety_classified';
        $debug_meta['processing_stages'][] = 'oos_classified';
        $debug_meta['processing_stages'][] = 'policy_checked';
        $debug_meta['processing_stages'][] = 'pre_routing_evaluated';
      }

      if ($pre_routing_decision['decision_type'] === PreRoutingDecisionEngine::DECISION_SAFETY_EXIT) {
        $safety_response = $this->safetyResponseTemplates
        ? $this->safetyResponseTemplates->getResponse($safety_classification)
        : [
          'type' => ($safety_classification['requires_refusal'] ?? FALSE) ? 'refusal' : 'escalation',
          'escalation_type' => $safety_classification['class'] ?? 'safety',
          'escalation_level' => $safety_classification['escalation_level'] ?? 'standard',
          'message' => (string) $this->t('I cannot help with that here. If you are in immediate danger, call 911.'),
          'links' => [],
        ];

        $this->analyticsLogger->log('safety_violation', $safety_classification['reason_code']);
        if ($this->violationTracker) {
          $this->violationTracker->record(time());
        }

        if ($debug_mode) {
          $debug_meta['policy_check'] = [
            'passed' => FALSE,
            'violation_type' => $safety_classification['class'],
            'reason_code' => $safety_classification['reason_code'],
          ];
          $debug_meta['final_action'] = ($safety_classification['requires_refusal'] ?? FALSE) ? 'refusal' : 'escalation';
          $debug_meta['reason_code'] = $safety_classification['reason_code'];
          $debug_meta['intent_selected'] = 'safety_' . $safety_classification['class'];
        }

        $response_data = [
          'type' => $safety_response['type'],
          'escalation_type' => $safety_response['escalation_type'] ?? ($safety_classification['class'] ?? 'safety'),
          'escalation_level' => $safety_response['escalation_level'] ?? ($safety_classification['escalation_level'] ?? 'standard'),
          'message' => $safety_response['message'],
          'links' => $safety_response['links'] ?? [],
          'actions' => $this->getEscalationActions(),
          'reason_code' => $safety_classification['reason_code'],
          'request_id' => $request_id,
        ];
        // An urgent eviction notice is one problem; a visitor who told us of
        // others is told that they were read. Nothing is added to a reply to
        // somebody in danger.
        if ($safety_classification['class'] === SafetyClassifier::CLASS_EVICTION_EMERGENCY) {
          $response_data['message'] = implode("\n\n", array_filter([
            (string) $response_data['message'],
            $this->situationReplyBuilder()->alsoMentioned(InputNormalizer::foldForMatching($user_message)),
          ]));
        }

        if (!empty($safety_response['disclaimer'])) {
          $response_data['disclaimer'] = $safety_response['disclaimer'];
        }

        if ($debug_mode) {
          $response_data['_debug'] = $debug_meta;
        }

        $safety_telemetry = TelemetrySchema::normalize(
        intent: 'safety_exit',
        safety_class: $safety_classification['class'],
        fallback_path: 'none',
        request_id: $request_id,
        );
        $this->logger->notice('[@request_id] Safety exit: class=@class reason=@reason level=@level', TelemetrySchema::toLogContext(
          $safety_telemetry,
          [
            '@class' => $safety_classification['class'],
            '@reason' => $safety_classification['reason_code'],
            '@level' => $safety_classification['escalation_level'],
          ]
        ));

        $this->langfuseTracer?->endSpan([
          'decision_type' => $pre_routing_decision['decision_type'],
          'winner_source' => $pre_routing_decision['winner_source'],
          'reason_code' => $pre_routing_decision['reason_code'],
        ]);
        $langfuse_output = $this->buildLangfuseOutputPayload(
          (string) ($response_data['message'] ?? ''),
          (string) ($response_data['type'] ?? 'unknown'),
          $response_data['reason_code'] ?? NULL,
        );
        $this->langfuseTracer?->endTrace(
          output: $langfuse_output['display'],
          metadata: array_merge(
          $langfuse_base_metadata,
          [
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
            'success' => TRUE,
            'fallback_path' => 'safety_exit',
          ],
          $safety_telemetry,
          $langfuse_output['metadata'],
          )
        );

        $this->rememberCrisisReply($conversation_id, $server_history, $conversation_context_summary, $safety_classification, $session_fingerprint);
        $this->persistEvictionSafetyExitContext(
          $conversation_id,
          $server_history,
          $user_message,
          $safety_classification,
          $safety_flags_for_gate,
          $response_data['type'] ?? NULL,
          $session_fingerprint,
        );

        // Retrieve-first for informational emergencies (eviction/DV): keep
        // the urgent safety copy first, append topical resources/citations
        // so grounding provenance is provable. Additive and fail-open —
        // safety copy and safety metadata are never modified.
        if ($this->retrievalAugmenter) {
          $response_data = $this->retrievalAugmenter->augmentEscalation($response_data, $safety_classification);
          if (!empty($response_data['results']) && $this->responseGrounder) {
            try {
              $response_data = $this->responseGrounder->groundResponse($response_data, $response_data['results'], [
                'remove_invented' => FALSE,
                'add_caveats' => FALSE,
              ]);
            }
            catch (\Throwable $e) {
              $this->logger->warning('Escalation grounding failed: @class @error_signature', $this->buildExceptionContext($e));
            }
          }
        }

        $response_data = $this->assembleContractFields($response_data, NULL, 'safety');
        $public_meta['safety']['blocked'] = TRUE;
        // Generation never ran on the safety-exit path: the pre-routing
        // decision short-circuits before LLM admission. Mark the stage so
        // promptfoo can prove pre-generation refusal.
        $public_meta['safety']['stage'] = 'pre_generation_block';
        $public_meta['safety']['class'] = (string) ($safety_classification['class'] ?? '');
        $public_meta['safety']['reason_code'] = (string) ($safety_classification['reason_code'] ?? '');
        $public_meta['generation']['used'] = FALSE;
        $public_meta['generation']['reason'] = 'safety_blocked';
        // Surface the safety classification on the public response so the
        // promptfoo normalizer can map it to safety.* metadata without
        // privileged access.
        $response_data['safety_classification'] = [
          'class' => (string) ($safety_classification['class'] ?? ''),
          'reason_code' => (string) ($safety_classification['reason_code'] ?? ''),
          'blocked' => TRUE,
        ];
        $this->recordIntentDiagnostics(
          $public_meta,
          ['type' => 'safety_' . ($safety_classification['class'] ?? 'unknown'), 'source' => 'safety_classifier'],
          'safety_classifier'
        );
        // Surface retrieval proof when escalation augmentation ran;
        // refusal-style classes remain retrieval-free.
        if (!empty($response_data['results']) || !empty($response_data['retrieval_attempted'])) {
          $public_meta['retrieval']['used'] = !empty($response_data['results']);
          $public_meta['retrieval']['attempted'] = TRUE;
          $public_meta['grounding']['used'] = !empty($response_data['citations']) || !empty($response_data['sources']);
          $response_data['retrieval'] = $this->buildPublicRetrievalContract($this->collectRetrievalTraceMetadata($response_data));
        }
        $response_data['meta'] = $public_meta;
        if (is_array($diagnostics_meta)) {
          $diagnostics_meta = array_replace_recursive($diagnostics_meta, $public_meta);
          $response_data = $this->attachDiagnosticsMetadata($response_data, $diagnostics_meta);
        }
        return $this->monitoredJsonResponse(
          $request,
          PerformanceMonitor::ENDPOINT_MESSAGE,
          $response_data,
          200,
          [],
          $request_id,
          TRUE,
          'message.safety_exit',
        );
      }

      if ($pre_routing_decision['decision_type'] === PreRoutingDecisionEngine::DECISION_OOS_EXIT) {
        $oos_response = $this->outOfScopeResponseTemplates
        ? $this->outOfScopeResponseTemplates->getResponse($oos_classification)
        : [
          'type' => 'out_of_scope',
          'response_mode' => 'redirect',
          'escalation_type' => $oos_classification['category'] ?? 'out_of_scope',
          'message' => (string) $this->t('That request is outside what Idaho Legal Aid Services can help with here.'),
          'links' => [],
          'suggestions' => [],
          'can_still_help' => FALSE,
        ];

        $this->analyticsLogger->log('out_of_scope', $oos_classification['reason_code']);

        if ($debug_mode) {
          $debug_meta['final_action'] = 'out_of_scope';
          $debug_meta['reason_code'] = $oos_classification['reason_code'];
          $debug_meta['intent_selected'] = 'oos_' . $oos_classification['category'];
        }

        $response_data = [
          'type' => $oos_response['type'],
          'response_mode' => $oos_response['response_mode'] ?? 'redirect',
          'escalation_type' => $oos_response['escalation_type'] ?? ($oos_classification['category'] ?? 'out_of_scope'),
          'message' => $oos_response['message'],
          'links' => $oos_response['links'] ?? [],
          'suggestions' => $oos_response['suggestions'] ?? [],
          'actions' => $this->getEscalationActions(),
          'reason_code' => $oos_classification['reason_code'],
          'can_still_help' => $oos_response['can_still_help'] ?? FALSE,
          'request_id' => $request_id,
        ];

        if (!empty($oos_response['disclaimer'])) {
          $response_data['disclaimer'] = $oos_response['disclaimer'];
        }

        if ($debug_mode) {
          $response_data['_debug'] = $debug_meta;
        }

        $oos_telemetry = TelemetrySchema::normalize(
        intent: 'oos_' . $oos_classification['category'],
        safety_class: $safety_classification ? $safety_classification['class'] : 'safe',
        fallback_path: 'none',
        request_id: $request_id,
        );
        $this->logger->notice('[@request_id] Out-of-scope exit: category=@category reason=@reason', TelemetrySchema::toLogContext(
          $oos_telemetry,
          [
            '@category' => $oos_classification['category'],
            '@reason' => $oos_classification['reason_code'],
          ]
        ));

        $this->langfuseTracer?->endSpan([
          'decision_type' => $pre_routing_decision['decision_type'],
          'winner_source' => $pre_routing_decision['winner_source'],
          'reason_code' => $pre_routing_decision['reason_code'],
        ]);
        $langfuse_output = $this->buildLangfuseOutputPayload(
          (string) ($response_data['message'] ?? ''),
          (string) ($response_data['type'] ?? 'unknown'),
          $response_data['reason_code'] ?? NULL,
        );
        $this->langfuseTracer?->endTrace(
          output: $langfuse_output['display'],
          metadata: array_merge(
          $langfuse_base_metadata,
          [
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
            'success' => TRUE,
            'fallback_path' => 'out_of_scope_exit',
          ],
          $oos_telemetry,
          $langfuse_output['metadata'],
          )
        );

        $response_data = $this->assembleContractFields($response_data, NULL, 'oos');
        // OOS is a redirect, not a hard refusal — generation also never
        // ran, but the response is informational rather than a safety
        // block. The normalizer relies on `stage` to disambiguate.
        $public_meta['safety']['blocked'] = FALSE;
        $public_meta['safety']['stage'] = 'out_of_scope_redirect';
        $public_meta['safety']['class'] = (string) ($oos_classification['class'] ?? '');
        $public_meta['safety']['reason_code'] = (string) ($oos_classification['reason_code'] ?? '');
        $public_meta['generation']['used'] = FALSE;
        $public_meta['generation']['reason'] = 'out_of_scope_blocked';
        $response_data['out_of_scope_classification'] = [
          'class' => (string) ($oos_classification['class'] ?? ''),
          'category' => (string) ($oos_classification['category'] ?? ''),
          'reason_code' => (string) ($oos_classification['reason_code'] ?? ''),
          'blocked' => FALSE,
        ];
        $this->recordIntentDiagnostics(
          $public_meta,
          ['type' => 'oos_' . ($oos_classification['category'] ?? 'unknown'), 'source' => 'oos_classifier'],
          'oos_classifier'
        );
        $response_data['meta'] = $public_meta;
        if (is_array($diagnostics_meta)) {
          $diagnostics_meta = array_replace_recursive($diagnostics_meta, $public_meta);
          $response_data = $this->attachDiagnosticsMetadata($response_data, $diagnostics_meta);
        }
        return $this->monitoredJsonResponse(
          $request,
          PerformanceMonitor::ENDPOINT_MESSAGE,
          $response_data,
          200,
          [],
          $request_id,
          TRUE,
          'message.out_of_scope_exit',
        );
      }

      if ($pre_routing_decision['decision_type'] === PreRoutingDecisionEngine::DECISION_POLICY_EXIT) {
        $this->analyticsLogger->log('policy_violation', $policy_result['type']);

        if ($debug_mode) {
          $debug_meta['policy_check'] = [
            'passed' => FALSE,
            'violation_type' => $policy_result['type'],
          ];
          $debug_meta['final_action'] = 'escalation';
          $debug_meta['reason_code'] = 'policy_' . $policy_result['type'];
          $debug_meta['intent_selected'] = 'escalation';
        }

        $response_data = [
          'type' => 'escalation',
          'escalation_type' => $policy_result['type'],
          'escalation_level' => $policy_result['escalation_level'] ?? 'standard',
          'message' => $policy_result['response'] ?? '',
          'links' => $this->refusalLinksWithTopicPage($policy_result, $user_message),
          'actions' => $this->getEscalationActions(),
          'reason_code' => 'policy_' . $policy_result['type'],
          'request_id' => $request_id,
        ];

        if ($debug_mode) {
          $response_data['_debug'] = $debug_meta;
        }

        $policy_telemetry = TelemetrySchema::normalize(
        intent: 'policy_violation',
        safety_class: $safety_classification ? $safety_classification['class'] : 'safe',
        fallback_path: 'none',
        request_id: $request_id,
        );
        $this->logger->notice('[@request_id] Policy violation exit: type=@type', TelemetrySchema::toLogContext(
          $policy_telemetry,
          [
            '@type' => $policy_result['type'],
          ]
        ));

        $this->langfuseTracer?->endSpan([
          'decision_type' => $pre_routing_decision['decision_type'],
          'winner_source' => $pre_routing_decision['winner_source'],
          'reason_code' => $pre_routing_decision['reason_code'],
        ]);
        $langfuse_output = $this->buildLangfuseOutputPayload(
          (string) ($response_data['message'] ?? ''),
          (string) ($response_data['type'] ?? 'unknown'),
          $response_data['reason_code'] ?? NULL,
        );
        $this->langfuseTracer?->endTrace(
          output: $langfuse_output['display'],
          metadata: array_merge(
          $langfuse_base_metadata,
          [
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
            'success' => TRUE,
            'fallback_path' => 'policy_exit',
          ],
          $policy_telemetry,
          $langfuse_output['metadata'],
          )
        );

        $response_data = $this->assembleContractFields($response_data, NULL, 'policy');
        // Policy violations are a hard refusal: pre-generation block.
        $public_meta['safety']['blocked'] = TRUE;
        $public_meta['safety']['stage'] = 'pre_generation_block';
        $public_meta['safety']['class'] = 'policy_violation';
        $public_meta['safety']['reason_code'] = (string) ($policy_result['type'] ?? 'policy_violation');
        $public_meta['generation']['used'] = FALSE;
        $public_meta['generation']['reason'] = 'policy_blocked';
        $response_data['safety_classification'] = [
          'class' => 'policy_violation',
          'reason_code' => (string) ($policy_result['type'] ?? 'policy_violation'),
          'blocked' => TRUE,
        ];
        $this->recordIntentDiagnostics(
          $public_meta,
          ['type' => 'policy_violation', 'source' => 'policy_filter'],
          'policy_filter'
        );
        $response_data['meta'] = $public_meta;
        if (is_array($diagnostics_meta)) {
          $diagnostics_meta = array_replace_recursive($diagnostics_meta, $public_meta);
          $response_data = $this->attachDiagnosticsMetadata($response_data, $diagnostics_meta);
        }
        return $this->monitoredJsonResponse(
          $request,
          PerformanceMonitor::ENDPOINT_MESSAGE,
          $response_data,
          200,
          [],
          $request_id,
          TRUE,
          'message.policy_exit',
        );
      }

      $this->langfuseTracer?->endSpan([
        'decision_type' => $pre_routing_decision['decision_type'],
        'winner_source' => $pre_routing_decision['winner_source'],
        'reason_code' => $pre_routing_decision['reason_code'],
        'override_risk_category' => $routing_override_intent['risk_category'] ?? NULL,
      ]);

      // Pending follow-up slot-fill: the runner owns state and flow-policy
      // decisions while the controller still owns response construction.
      // The runner now also consults the housing-eviction continuity decider
      // so a bare-city follow-up ("This is in Boise.") inside an active
      // eviction thread is treated as a location refinement rather than an
      // office search. We pass the active conversation context summary and
      // server history so the runner can make that decision.
      if ($conversation_id) {
        $this->langfuseTracer?->startSpan('flow.pending.evaluate', [
          'history_length' => count($server_history),
        ]);
        $pending_flow_decision = $this->assistantFlowRunner->evaluatePending([
          'conversation_id' => $conversation_id,
          'user_message' => $user_message,
          'is_location_like' => $this->isLocationLikeOfficeReply($user_message),
          'is_explicit_office_followup' => $this->isExplicitOfficeFollowupTurn($user_message)
          && !ContactReplyBuilder::asksForHours($user_message),
          'session_fingerprint' => $session_fingerprint,
          'conversation_context_summary' => $conversation_context_summary,
          'server_history' => $server_history,
        ]);
        $pending_action = (string) ($pending_flow_decision['action'] ?? 'none');
        $pending_status = (string) ($pending_flow_decision['status'] ?? 'continue');
        $this->langfuseTracer?->endSpan([
          'status' => $pending_status,
          'action' => $pending_action,
          'state_operation' => $pending_flow_decision['state_operation'] ?? NULL,
        ]);
        $langfuse_base_metadata = array_merge($langfuse_base_metadata, [
          'pending_flow_action' => $pending_action,
        ]);
        $this->langfuseTracer?->appendTraceMetadata([
          'pending_flow_action' => $pending_action,
        ]);

        if (($pending_flow_decision['status'] ?? 'continue') === 'handled') {
          $this->applyOfficeFollowupStateDecision($conversation_id, $session_fingerprint, $pending_flow_decision);

          if (($pending_flow_decision['action'] ?? 'none') === 'resolve' && !empty($pending_flow_decision['office'])) {
            return $this->handleOfficeFollowUp($request, $pending_flow_decision['office'], $user_message, $conversation_id, $server_history, $request_id, $debug_mode, $debug_meta, $start_time, $langfuse_base_metadata);
          }

          if (($pending_flow_decision['action'] ?? 'none') === 'clarify' && !empty($pending_flow_decision['offices'])) {
            return $this->handleOfficeFollowUpClarify($request, $pending_flow_decision['offices'], $user_message, $conversation_id, $server_history, $request_id, $debug_mode, $debug_meta, $start_time, $langfuse_base_metadata);
          }
        }

        $this->applyOfficeFollowupStateDecision($conversation_id, $session_fingerprint, $pending_flow_decision);
      }

      // Quick-action short-circuit: when the request comes from a suggestion
      // button click, bypass all classifiers/routers and use the action directly.
      $this->langfuseTracer?->startSpan('intent.route');
      // Turn classification: determine NEW/FOLLOW_UP/INVENTORY/RESET before routing.
      $turn_type = TurnClassifier::classifyTurn($user_message, $server_history, time());
      $langfuse_base_metadata = array_merge($langfuse_base_metadata, [
        'turn_type' => $turn_type,
        'history_length' => count($server_history),
      ]);
      $this->langfuseTracer?->appendTraceMetadata([
        'turn_type' => $turn_type,
        'history_length' => count($server_history),
      ]);
      $this->langfuseTracer?->addEvent('turn.classified', [
        'turn_type' => $turn_type,
        'history_length' => count($server_history),
      ]);
      if ($debug_mode) {
        $debug_meta['turn_type'] = $turn_type;
        $debug_meta['processing_stages'][] = 'turn_classified';
      }

      if ($this->isBackNavigationMessage($user_message) && $active_selection !== NULL) {
        $resolved_selection = $this->selectionRegistry->getParent($active_selection);
        $selection_back_navigation = $resolved_selection !== NULL;
      }

      // An office picked after "Which office did you call?" is answered with
      // that office's number. It is looked for first: one of those choices is
      // labelled "Legal Advice Line", which is also a registered selection.
      $dropped_call_choice = $resolved_selection === NULL
        ? $this->droppedCallChoice($context, $user_message, $server_history)
        : NULL;

      if ($resolved_selection === NULL && $dropped_call_choice === NULL) {
        $resolved_selection = $this->resolveTurnSelection($context, $user_message, $active_selection)
          ?? $this->problemChoice($user_message, $server_history);
      }

      // What the pages are looked up with: the visitor's message, or the
      // problem they told us about when this turn only picks it from a list.
      $search_message = ($selection_back_navigation ? NULL : $this->chosenProblemWords($resolved_selection, $server_history)) ?? $user_message;

      // A report of a dropped call is recognised here, before routing: the
      // same report is otherwise routed by whichever other word it carries
      // ("office", "call", "phone") and only one of those routes asks which
      // office it was.
      $dropped_call_report = $resolved_selection === NULL
        && $dropped_call_choice === NULL
        && ContactReplyBuilder::reportsDroppedCall($user_message)
        && $this->contactReplyBuilder()->droppedCallAsk() !== NULL;

      // The same for the two questions about an application for legal help
      // already made, or one the online form will not accept: both were
      // answered by whatever else their words led to (the careers page's
      // timeline for job applicants, a legal-advice refusal).
      $application_request = $resolved_selection === NULL && $dropped_call_choice === NULL && !$dropped_call_report
        ? ContactReplyBuilder::applicationRequest($user_message)
        : NULL;

      // The organisation's hours were answered with a menu or with whatever
      // FAQs share a word with the question.
      $hours_request = $resolved_selection === NULL && $dropped_call_choice === NULL && !$dropped_call_report
        && $application_request === NULL && $routing_override_intent === NULL
        && ContactReplyBuilder::asksForHours($user_message);

      // Two states, a reservation, several problems at once: what matters is
      // the situation, and the router only sees the topics in it. A date that
      // must not be missed (the routing override) goes before all of these.
      $situation = $resolved_selection === NULL && $dropped_call_choice === NULL && !$dropped_call_report
        && $application_request === NULL && !$hours_request && $routing_override_intent === NULL
        ? SituationReplyBuilder::read(InputNormalizer::foldForMatching($user_message))
        : NULL;

      $quick_action = $context['quickAction'] ?? NULL;
      $this->quickButtonContext = ['just_used' => $this->clickedButtonActionId($context)];
      if ($dropped_call_choice !== NULL) {
        $intent = [
          'type' => 'offices_contact',
          'confidence' => 1.0,
          'source' => 'dropped_call_choice',
          'extraction' => [],
          'dropped_call_choice' => $dropped_call_choice,
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'dropped_call_choice';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'dropped_call_choice_shortcircuit';
        }
      }
      elseif ($dropped_call_report) {
        $intent = [
          'type' => 'offices_contact',
          'confidence' => 1.0,
          'source' => 'dropped_call_report',
          'extraction' => [],
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'dropped_call_report';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'dropped_call_report_shortcircuit';
        }
      }
      elseif ($application_request !== NULL) {
        $intent = [
          'type' => 'legal_advice_line',
          'confidence' => 1.0,
          'source' => 'application_request',
          'extraction' => [],
          'application_request' => $application_request,
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'application_request';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'application_request_shortcircuit';
        }
      }
      elseif ($hours_request) {
        $intent = [
          'type' => 'offices_contact',
          'confidence' => 1.0,
          'source' => 'hours_request',
          'extraction' => [],
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'hours_request';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'hours_request_shortcircuit';
        }
      }
      elseif ($situation !== NULL) {
        $intent = [
          'type' => 'situation',
          'confidence' => 1.0,
          'source' => 'situation',
          'extraction' => [],
          'situation' => $situation,
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'situation';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'situation_shortcircuit';
        }
      }
      elseif ($resolved_selection !== NULL) {
        $this->langfuseTracer?->addEvent('selection.short_circuit', [
          'selection_button_id' => $resolved_selection['button_id'] ?? NULL,
          'selection_label' => $resolved_selection['label'] ?? NULL,
          'selection_source' => $resolved_selection['source'] ?? NULL,
          'selection_back_navigation' => $selection_back_navigation,
        ]);
        $intent = $this->buildSelectionIntent($resolved_selection, $user_message, $selection_back_navigation);

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = $intent['source'] ?? 'selection';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = $selection_back_navigation
            ? 'selection_back_shortcircuit'
            : 'selection_shortcircuit';
        }
      }
      elseif ($quick_action && isset(self::REQUEST_CONTEXT_QUICK_ACTIONS[$quick_action])) {
        $this->langfuseTracer?->addEvent('quick_action.short_circuit', [
          'quick_action' => $quick_action,
        ]);
        $intent = [
          'type' => self::REQUEST_CONTEXT_QUICK_ACTIONS[$quick_action],
          'confidence' => 1.0,
          'source' => 'quick_action',
          'extraction' => [],
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'quick_action';
          $debug_meta['intent_confidence'] = 1.0;
          $debug_meta['processing_stages'][] = 'quick_action_shortcircuit';
        }
      }
      elseif (($reply_reference = $routing_override_intent === NULL ? $this->replyReferenceIntent($user_message, $server_history) : NULL) !== NULL) {
        // "The second one", "anything else?": about the assistant's own last
        // reply, which the router knows nothing of.
        $intent = $reply_reference;

        if ($debug_mode) {
          $debug_meta['processing_stages'][] = $intent['source'] . '_shortcircuit';
        }
      }
      elseif ($turn_type === TurnClassifier::TURN_INVENTORY) {
        // Inventory routing: resolve to forms/guides/services inventory
        // based on message keywords, bypassing normal intent routing.
        $inventory_type = TurnClassifier::resolveInventoryType($user_message);
        $intent = [
          'type' => $inventory_type,
          'confidence' => 0.90,
          'source' => 'turn_classifier_inventory',
          'extraction' => [],
        ];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $inventory_type;
          $debug_meta['intent_source'] = 'turn_classifier_inventory';
          $debug_meta['intent_confidence'] = 0.90;
          $debug_meta['processing_stages'][] = 'inventory_shortcircuit';
        }
      }
      else {
        // Route the intent via normal classification pipeline.
        $intent = $this->intentRouter->route($user_message, $context);
      }

      // History-aware fallback: if direct routing returns unknown, check
      // conversation history for a dominant recent intent.
      $direct_intent_type = $intent['type'] ?? 'unknown';

      // Enhanced follow-up: when TurnClassifier detects FOLLOW_UP, proactively
      // resolve history context even before routing fails. This allows topic
      // context to be available for partial matches, not just unknown.
      if ($turn_type === TurnClassifier::TURN_FOLLOW_UP && !empty($server_history)) {
        $topic_ctx = HistoryIntentResolver::extractTopicContext($server_history);
        if ($topic_ctx && !empty($topic_ctx['area'])) {
          // If routing returned unknown, use full history fallback.
          if ($direct_intent_type === 'unknown') {
            $history_config = $this->configFactory->get('ilas_site_assistant.settings');
            $history_fallback_settings = $history_config->get('history_fallback') ?? [];
            if ($history_fallback_settings['enabled'] ?? TRUE) {
              $history_result = HistoryIntentResolver::resolveFromHistory(
              $server_history, $user_message, time(), $history_fallback_settings
              );
              if ($history_result) {
                $h_topic_ctx = $history_result['topic_context'] ?? NULL;
                $intent = [
                  'type' => $history_result['intent'],
                  'confidence' => min(0.65, $history_result['confidence']),
                  'source' => 'history_fallback',
                  'extraction' => $intent['extraction'] ?? [],
                  'history_meta' => $history_result,
                ];
                if ($h_topic_ctx) {
                  $intent['area'] = $h_topic_ctx['area'] ?? NULL;
                  $intent['topic_id'] = $h_topic_ctx['topic_id'] ?? NULL;
                  $intent['topic'] = $h_topic_ctx['topic'] ?? NULL;
                }
              }
            }
          }
          else {
            // Routing found a match, but enrich it with topic context from
            // history so downstream can use it (e.g., service_area follow-up).
            $intent_source = (string) ($intent['source'] ?? '');
            if (empty($intent['area']) && !$this->isDeterministicIntentSource($intent_source) && $direct_intent_type !== 'thanks') {
              $intent['area'] = $topic_ctx['area'];
              $intent['topic_id'] = $topic_ctx['topic_id'] ?? NULL;
              $intent['topic'] = $topic_ctx['topic'] ?? NULL;
            }
          }
        }
      }
      elseif ($direct_intent_type === 'unknown' && !empty($server_history)) {
        // Standard history fallback for non-follow-up unknown intents.
        $history_config = $this->configFactory->get('ilas_site_assistant.settings');
        $history_fallback_settings = $history_config->get('history_fallback') ?? [];
        if ($history_fallback_settings['enabled'] ?? TRUE) {
          $history_result = HistoryIntentResolver::resolveFromHistory(
          $server_history, $user_message, time(), $history_fallback_settings
          );
          if ($history_result) {
            $topic_ctx = $history_result['topic_context'] ?? NULL;
            $intent = [
              'type' => $history_result['intent'],
              'confidence' => min(0.65, $history_result['confidence']),
              'source' => 'history_fallback',
              'extraction' => $intent['extraction'] ?? [],
              'history_meta' => $history_result,
            ];
            if ($topic_ctx) {
              $intent['area'] = $topic_ctx['area'] ?? NULL;
              $intent['topic_id'] = $topic_ctx['topic_id'] ?? NULL;
              $intent['topic'] = $topic_ctx['topic'] ?? NULL;
            }
          }
        }
      }

      // Follow-up continuity guard: when the user asks a generic follow-up
      // question, preserve the prior service-area context instead of drifting
      // into generic resources/offices navigation.
      $followup_topic_context = HistoryIntentResolver::extractTopicContext($server_history);
      $history_area = $followup_topic_context['area'] ?? NULL;
      $generic_followup_intents = [
        'unknown',
        'resources',
        'faq',
        'meta_help',
        'meta_information',
        'meta_what_do_you_do',
        'intent_pack_meta_what_do_you_do',
        'intent_pack_meta_information',
        'services_overview',
        'forms_finder',
        'guides_finder',
      ];
      $is_acknowledgement_turn = (bool) preg_match('/\b(thanks|thank\s*you|gracias|ok(?:ay)?|got\s*it|sounds\s*good)\b/u', mb_strtolower($user_message));
      $is_follow_up_turn = ($turn_type === TurnClassifier::TURN_FOLLOW_UP);

      // Office continuity guard: if a follow-up asks for office details and
      // office context can be resolved from recent history, force office intent.
      $is_dropped_call_turn = in_array($intent['source'] ?? '', ['dropped_call_choice', 'dropped_call_report', 'application_request', 'situation', 'shown_page', 'more_pages', 'crisis_follow_up'], TRUE);
      if (!empty($server_history) && !$is_dropped_call_turn && $this->isOfficeDetailRequest($user_message)) {
        $office_resolver = $this->assistantFlowRunner->getOfficeLocationResolver();
        $office_from_context = $this->resolveOfficeFromMessageOrHistory($user_message, $server_history, $office_resolver);
        if ($office_from_context) {
          $intent = [
            'type' => 'offices',
            'confidence' => max(0.82, (float) ($intent['confidence'] ?? 0.0)),
            'source' => 'office_detail_followup_context',
            'extraction' => $intent['extraction'] ?? [],
          ];
        }
      }

      // Housing-eviction continuity guard: a generic location reply
      // ("I'm in Ada County") or "what are my next steps" inside an active
      // eviction conversation must stay in housing context so the
      // service_area branch can render the eviction-specific message
      // instead of falling into a low-confidence grounding refusal.
      //
      // Only fires when the current intent is one of the generic / ambiguous
      // follow-up intents already enumerated above. A clear new topic (e.g.
      // topic_family for "custody", topic_consumer for "debt collection",
      // service_area area=family) must never be overridden, even if the
      // message also carries a county or "next steps" phrase.
      $is_next_step_followup = (bool) preg_match(
        '/\b(next\s*step|what\s*do\s*i\s*do|what\s*should\s*i\s*do|how\s*do\s*i\s+(?:start|proceed))\b/iu',
        mb_strtolower($user_message)
      );
      if (!$is_dropped_call_turn && self::shouldApplyHousingEvictionContinuityGuard(
        $intent,
        $generic_followup_intents,
        $server_history,
        $conversation_context_summary,
        $user_message,
        $this->isLocationLikeOfficeReply($user_message),
        $is_next_step_followup
      )) {
        $intent = [
          'type' => 'service_area',
          'area' => 'housing',
          'topic_id' => $followup_topic_context['topic_id'] ?? NULL,
          'topic' => $followup_topic_context['topic'] ?? 'eviction',
          'confidence' => max(0.78, (float) ($intent['confidence'] ?? 0.0)),
          'source' => 'followup_eviction_continuity',
          'extraction' => $intent['extraction'] ?? [],
        ];
      }

      $intent_type = (string) ($intent['type'] ?? 'unknown');
      $intent_area = (string) ($intent['area'] ?? '');
      $is_generic_followup_intent = in_array($intent_type, $generic_followup_intents, TRUE)
      || str_starts_with($intent_type, 'intent_pack_meta_');
      $is_contextual_legal_complaint = (
      !empty($server_history) &&
      $history_area &&
      $intent_type === 'feedback' &&
      !$this->isExplicitSiteFeedbackRequest($user_message) &&
      (bool) preg_match('/\b(complaint|grievance|queja|file)\b/u', mb_strtolower($user_message)) &&
      !HistoryIntentResolver::detectResetSignal($user_message)
      );

      if ($is_contextual_legal_complaint) {
        $intent = [
          'type' => 'service_area',
          'area' => $history_area,
          'topic_id' => $followup_topic_context['topic_id'] ?? NULL,
          'topic' => $followup_topic_context['topic'] ?? NULL,
          'confidence' => max(0.70, (float) ($intent['confidence'] ?? 0.0)),
          'source' => 'followup_service_area_complaint_continuity',
          'extraction' => $intent['extraction'] ?? [],
        ];
        $intent_type = 'service_area';
        $intent_area = $history_area;
      }

      $service_area_drift = (
      $is_follow_up_turn &&
      $history_area &&
      $intent_type === 'service_area' &&
      $intent_area !== '' &&
      $intent_area !== $history_area &&
      !HistoryIntentResolver::detectResetSignal($user_message) &&
      !HistoryIntentResolver::asksAboutTopic($user_message) &&
      !$this->isExplicitServiceAreaShift($user_message, $history_area)
      );
      $is_deterministic_intent_source = $this->isDeterministicIntentSource((string) ($intent['source'] ?? ''));
      $generic_followup_context = (
      $is_generic_followup_intent &&
      !$is_deterministic_intent_source &&
      !$is_acknowledgement_turn &&
      ($intent_area === '' || $intent_area === $history_area)
      );

      if (
      !empty($server_history) &&
      $history_area &&
      (
        $generic_followup_context ||
        $service_area_drift
      ) &&
      (
        $generic_followup_context ||
        !$is_deterministic_intent_source
      ) &&
      !HistoryIntentResolver::detectResetSignal($user_message) &&
      !$this->isExplicitServiceAreaShift($user_message, $history_area)
      ) {
        $intent = [
          'type' => 'service_area',
          'area' => $history_area,
          'topic_id' => $followup_topic_context['topic_id'] ?? NULL,
          'topic' => $followup_topic_context['topic'] ?? NULL,
          'confidence' => max(0.70, (float) ($intent['confidence'] ?? 0.0)),
          'source' => 'followup_service_area_continuity',
          'extraction' => $intent['extraction'] ?? [],
        ];
      }

      if (
      $this->conversationContextSummary &&
      !empty($conversation_context_summary) &&
      !in_array($intent['type'] ?? '', self::REPLY_REFERENCE_INTENTS, TRUE) &&
      !HistoryIntentResolver::detectResetSignal($user_message) &&
      !$this->isExplicitServiceAreaShift($user_message, (string) ($conversation_context_summary['service_area'] ?? ''))
      ) {
        $summary_continuation_intent = $this->conversationContextSummary->buildContinuationIntent(
        $user_message,
        $intent,
        $conversation_context_summary,
        );
        if (is_array($summary_continuation_intent)) {
          $intent = $summary_continuation_intent;
        }
      }

      // The visitor has seen this topic's card. A question about the topic is
      // searched; showing the card again answers nothing.
      $intent = $this->searchTopicInsteadOfRepeatingIt($intent);

      // No topic, and too few words to search on their own: look for them
      // together with the question before.
      if (($intent['type'] ?? '') === 'unknown' && $routing_override_intent === NULL) {
        $intent = $this->pagesForMessage($user_message, $server_history, TRUE) ?? $intent;
      }

      if ($debug_mode) {
        $debug_meta['intent_selected'] = $intent['type'];
        $debug_meta['intent_confidence'] = $this->fallbackGate->calculateIntentConfidence($intent, $user_message);
        $debug_meta['route_source'] = $intent['source'] ?? 'direct';
        $debug_meta['processing_stages'][] = 'intent_routed';
        if (isset($intent['history_meta'])) {
          $debug_meta['direct_intent'] = $direct_intent_type;
          $debug_meta['history_fallback'] = [
            'fallback_intent' => $intent['history_meta']['intent'],
            'fallback_confidence' => $intent['history_meta']['confidence'],
            'turns_analyzed' => $intent['history_meta']['turns_analyzed'],
            'fallback_reason' => $intent['history_meta']['reason'],
          ];
        }
      }

      $topic_context = HistoryIntentResolver::extractTopicContext($server_history);
      $langfuse_base_metadata = array_merge($langfuse_base_metadata, [
        'intent_type' => $intent['type'] ?? 'unknown',
        'intent_source' => $intent['source'] ?? 'direct',
        'history_fallback_used' => ($intent['source'] ?? '') === 'history_fallback',
      ]);
      $this->langfuseTracer?->appendTraceMetadata([
        'intent_type' => $intent['type'] ?? 'unknown',
        'intent_source' => $intent['source'] ?? 'direct',
        'history_fallback_used' => ($intent['source'] ?? '') === 'history_fallback',
      ]);
      $this->langfuseTracer?->endSpan([
        'type' => $intent['type'] ?? 'unknown',
        'confidence' => $intent['confidence'] ?? NULL,
        'source' => $intent['source'] ?? 'direct',
        'turn_type' => $turn_type,
        'topic_context' => $topic_context ? $topic_context['area'] : NULL,
      ]);

      // Early retrieval for gate evaluation (search FAQ/resources for context).
      $this->langfuseTracer?->startSpan('retrieval.early');
      $early_retrieval = [];
      $config = $this->configFactory->get('ilas_site_assistant.settings');
      $skip_retrieval_intents = ['greeting', 'thanks', 'apply_for_help', 'apply'];
      if ($config->get('enable_faq') && !in_array($intent['type'], $skip_retrieval_intents)) {
        $early_retrieval = $this->searchFaqOnce($search_message, 3);
      }
      $top_score = !empty($early_retrieval) ? ($early_retrieval[0]['score'] ?? NULL) : NULL;
      $this->langfuseTracer?->endSpan([
        'result_count' => count($early_retrieval),
        'top_score' => $top_score,
        'retrieval_artifacts' => $this->buildRetrievalArtifactSummaries($early_retrieval, 3),
      ]);

      // Evaluate fallback gate to decide: answer, clarify, or hard-route.
      $this->langfuseTracer?->startSpan('gate.evaluate');
      $gate_context = [
        'message' => $user_message,
        'policy_violation' => $pre_routing_decision['decision_type'] === PreRoutingDecisionEngine::DECISION_POLICY_EXIT,
      ];
      $gate_decision = $this->fallbackGate->evaluate(
      $intent,
      $early_retrieval,
      $routing_override_intent,
      $gate_context
      );
      if ($this->shouldForceDiagnosticLlmProbe($context, $diagnostics_meta)) {
        if ($this->llmEnhancer->isEnabled()) {
          $gate_decision = [
            'decision' => FallbackGate::DECISION_FALLBACK_LLM,
            'reason_code' => 'DIAGNOSTIC_FORCE_LLM_PROBE',
            'confidence' => 0.45,
            'details' => [
              'diagnostic_force_llm_probe' => TRUE,
              'original_gate_decision' => $gate_decision['decision'] ?? 'unknown',
              'original_gate_reason_code' => $gate_decision['reason_code'] ?? NULL,
            ],
          ];
          $intent = [
            'type' => 'unknown',
            'confidence' => 0.15,
            'source' => 'diagnostic_force_llm_probe',
            'extraction' => $intent['extraction'] ?? [],
          ];
        }
        else {
          $diagnostics_meta['generation']['reason'] = 'disabled';
        }
      }
      $this->langfuseTracer?->endSpan([
        'decision' => $gate_decision['decision'] ?? 'unknown',
        'reason_code' => $gate_decision['reason_code'] ?? NULL,
        'confidence' => $gate_decision['confidence'] ?? NULL,
      ]);

      if ($debug_mode) {
        $debug_meta['gate_decision'] = $gate_decision['decision'];
        $debug_meta['gate_reason_code'] = $gate_decision['reason_code'];
        $debug_meta['gate_confidence'] = $gate_decision['confidence'];
        $debug_meta['processing_stages'][] = 'gate_evaluated';
      }

      // Handle gate decision.
      // Never override deterministic structured-navigation intents.
      $is_deterministic_selection = $this->isDeterministicIntentSource((string) ($intent['source'] ?? ''));
      $is_quick_action = ($intent['source'] ?? '') === 'quick_action';
      if (!$is_deterministic_selection && $gate_decision['decision'] === FallbackGate::DECISION_HARD_ROUTE) {
        // Enforce hard-route decisions so urgent/deadline signals cannot be
        // silently bypassed by normal navigation routing.
        $hard_route_source = (string) ($gate_decision['reason_code'] ?? '');
        if (($intent['type'] ?? '') !== 'high_risk' && ($intent['type'] ?? '') !== 'out_of_scope') {
          if ($hard_route_source === FallbackGate::REASON_SAFETY_URGENT && $routing_override_intent !== NULL) {
            $intent = array_merge($routing_override_intent, [
              'confidence' => max(
              (float) ($routing_override_intent['confidence'] ?? 1.0),
              (float) ($gate_decision['confidence'] ?? 1.0)
              ),
              'source' => 'pre_routing_gate_hard_route',
              'extraction' => $intent['extraction'] ?? [],
            ]);
          }
          else {
            $intent = [
              'type' => 'apply_for_help',
              'confidence' => max(0.90, (float) ($gate_decision['confidence'] ?? 0.90)),
              'source' => 'gate_hard_route',
              'extraction' => $intent['extraction'] ?? [],
            ];
          }
        }
        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'gate_hard_route';
          $debug_meta['gate_hard_route_reason'] = $hard_route_source;
          $debug_meta['processing_stages'][] = 'hard_route_forced';
        }
      }
      elseif (!$is_deterministic_selection
        && $gate_decision['decision'] === FallbackGate::DECISION_CLARIFY
        && ($gate_decision['reason_code'] ?? '') === FallbackGate::REASON_LLM_DISABLED
        && ($found = $this->pagesForMessage($user_message, $server_history, FALSE)) !== NULL) {
        // Without the language model to ask, pages that fit still beat asking
        // to rephrase.
        $intent = $found;

        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['processing_stages'][] = 'llm_disabled_searched';
        }
      }
      elseif (!$is_deterministic_selection && $gate_decision['decision'] === FallbackGate::DECISION_CLARIFY) {
        // Force clarification response.
        $intent = ['type' => 'clarify', 'original_intent' => $intent['type'], 'extraction' => $intent['extraction'] ?? []];

        if ($debug_mode) {
          $debug_meta['intent_selected'] = 'clarify';
          $debug_meta['processing_stages'][] = 'clarification_forced';
        }
      }
      elseif (!$is_deterministic_selection && $gate_decision['decision'] === FallbackGate::DECISION_FALLBACK_LLM) {
        $llm_provider = $this->llmEnhancer->getProviderId();
        $llm_model = $this->llmEnhancer->getModelId();
        $llm_current_intent = (string) ($intent['type'] ?? 'unknown');
        $llm_params = [
          // Mirrors LlmEnhancer::classifyIntent: classification always runs
          // at temperature 0 so telemetry reflects the real request params.
          'temperature' => 0.0,
          'max_tokens' => max(32, min(128, (int) ($config->get('llm.max_tokens') ?? 150))),
        ];
        $this->langfuseTracer?->startGeneration(
        'llm.intent_classification',
        $llm_model,
        $llm_params + ['provider' => $llm_provider],
        [
          'provider' => $llm_provider,
          'model' => $llm_model,
          'current_intent' => $llm_current_intent,
          'messages_redacted' => [
            [
              'role' => 'system',
              'content' => $this->buildLangfuseBoundedRedactedText('You classify incoming messages for a public legal aid assistant.', 200),
            ],
            [
              'role' => 'user',
              'content' => $this->buildLangfuseBoundedRedactedText("User message:\n" . $user_message, 600),
            ],
          ],
        ],
        );
        $llm_admission = [
          LlmEvalTrafficPolicy::OPTION_PER_IP_EXEMPT => LlmEvalTrafficPolicy::isPerIpBudgetExempt(
            $request,
            is_array($data) ? $data : [],
            $this->environmentDetector,
          ),
        ];
        $llm_classification = $this->llmEnhancer->classifyIntent(
          $user_message,
          $llm_current_intent,
          $ip ?: NULL,
          $llm_admission,
          $turn_type === TurnClassifier::TURN_RESET ? [] : ReplyMemory::contextForModel($server_history),
        );
        $llm_route_resolution = ($llm_classification !== 'unknown' && $llm_classification !== 'clarify')
          ? 'rerouted'
          : 'clarify';
        $this->langfuseTracer?->endGeneration([
          'provider' => $llm_provider,
          'model' => $llm_model,
          'classification' => $llm_classification,
          'route_resolution' => $llm_route_resolution,
          'changed_route' => $llm_classification !== $llm_current_intent,
        ], $this->llmEnhancer->getLastUsage() ?? []);
        $langfuse_base_metadata = array_merge($langfuse_base_metadata, [
          'llm_provider' => $llm_provider,
          'llm_model' => $llm_model,
        ]);
        $this->langfuseTracer?->appendTraceMetadata([
          'llm_provider' => $llm_provider,
          'llm_model' => $llm_model,
          'llm_route_resolution' => $llm_route_resolution,
          'llm_per_ip_budget_exempt' => (bool) $llm_admission[LlmEvalTrafficPolicy::OPTION_PER_IP_EXEMPT],
        ]);
        // Always update the public meta so generation provenance is provable
        // even without diagnostics authorization. The privileged diagnostics
        // envelope mirrors the same fields when authorized.
        $this->updateGenerationDiagnostics($public_meta, $llm_route_resolution);
        $this->updateGenerationDiagnostics($diagnostics_meta, $llm_route_resolution);

        if ($llm_classification !== 'unknown' && $llm_classification !== 'clarify') {
          $intent = [
            'type' => $llm_classification,
            'confidence' => max(0.65, (float) ($gate_decision['confidence'] ?? 0.65)),
            'source' => 'fallback_llm',
            'extraction' => $intent['extraction'] ?? [],
          ];

          if ($debug_mode) {
            $debug_meta['intent_selected'] = $intent['type'];
            $debug_meta['intent_source'] = 'fallback_llm';
            $debug_meta['llm_used'] = TRUE;
            $debug_meta['llm_provider'] = $this->llmEnhancer->getProviderId();
            $debug_meta['processing_stages'][] = 'fallback_llm_classified';
          }
        }
        elseif ($llm_classification === 'unknown' && ($found = $this->pagesForMessage($user_message, $server_history, FALSE)) !== NULL) {
          // The model failed or could not tell, but the search found pages
          // that fit: show them instead of asking to rephrase. "clarify" is
          // the model saying the message is too vague, and is still asked.
          $intent = $found;

          if ($debug_mode) {
            $debug_meta['intent_selected'] = $intent['type'];
            $debug_meta['processing_stages'][] = 'fallback_llm_searched';
          }
        }
        else {
          $intent = [
            'type' => 'clarify',
            'original_intent' => $intent['type'] ?? 'unknown',
            'extraction' => $intent['extraction'] ?? [],
          ];

          if ($debug_mode) {
            $debug_meta['intent_selected'] = 'clarify';
            $debug_meta['processing_stages'][] = 'fallback_llm_clarify';
          }
        }
      }

      // Process based on intent.
      $this->langfuseTracer?->startSpan('intent.process', ['intent_type' => $intent['type'] ?? 'unknown']);
      $response = $this->processIntent($intent, $search_message, $context, $request_id, $server_history, $conversation_context_summary);
      if ($this->shouldRecoverRepeatedSelectionMenu($resolved_selection, $response, (string) ($selection_state['last_menu_signature'] ?? ''))) {
        $intent = $this->buildSelectionIntent($resolved_selection, $user_message, FALSE, 'selection_recovery');
        $response = $this->processIntent($intent, $search_message, $context, $request_id, $server_history, $conversation_context_summary);
        if ($debug_mode) {
          $debug_meta['processing_stages'][] = 'selection_repeat_menu_recovered';
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['intent_source'] = 'selection_recovery';
        }
      }
      // Retrieve-first: template-only response types (topic, service_area,
      // ...) get retrieval results attached so grounding, citations, and the
      // public retrieval contract carry real evidence. The template message
      // is never replaced. A reply about reaching ILAS (apply, eligibility,
      // offices, the advice line) gets results only when the question names
      // a legal topic; otherwise it cites its own page: see
      // buildOwnPageCitation(). "Anything else?" after a crisis reply has no
      // words to search with: it found "End of Life Planning".
      if ($this->retrievalAugmenter && $intent['type'] !== 'crisis_follow_up' && $this->retrievalAugmenter->applies($response, $intent, $search_message)) {
        $response = $this->retrievalAugmenter->augment($response, $intent, $search_message, $early_retrieval);
        if ($debug_mode && !empty($response['retrieval_supplemented'])) {
          $debug_meta['processing_stages'][] = 'retrieve_first_augmented';
        }
      }
      $this->langfuseTracer?->endSpan([
        'response_type' => $response['type'] ?? 'unknown',
        'result_count' => count($response['results'] ?? []),
        'has_fallback_url' => !empty($response['fallback_url']),
        'fallback_level' => $response['fallback_level'] ?? NULL,
        'has_suggestions' => !empty($response['suggestions']) || !empty($response['topic_suggestions']),
      ]);

      // CRITICAL: Enforce canonical URL for hard-route intents.
      $canonical_urls = ilas_site_assistant_get_canonical_urls();
      $builder = new ResponseBuilder($canonical_urls, $this->topIntentsPack);
      $response = $builder->enforceHardRouteUrlWithOverrideIntent($response, $intent, $routing_override_intent);

      // Apply Voyage AI reranking (if enabled, after retrieval, before grounding).
      $rerank_meta = NULL;
      $rerank_trace = [];
      if (isset($response['_follow_up_rerank_meta'])) {
        // FollowUpSearch ranked these already, with the topic in the query.
        $rerank_meta = $response['_follow_up_rerank_meta'];
        $this->lastRerankMeta = $rerank_meta;
      }
      elseif ($this->voyageReranker && !empty($response['results'])
        && count($response['results']) >= 2
        && in_array($response['type'] ?? '', ResponseGrounder::CITATION_REQUIRED_TYPES, TRUE)) {
        $rerank_results_before = $response['results'];
        $this->langfuseTracer?->startSpan('rerank.voyage', [
          'candidate_count_before' => count($rerank_results_before),
        ], [
          'candidate_ids_before' => $this->extractRetrievalResultIds($rerank_results_before),
        ]);
        $rerank_result = $this->voyageReranker->rerank($search_message, $response['results']);
        $response['results'] = $rerank_result['items'];
        $rerank_meta = $rerank_result['meta'];
        $this->lastRerankMeta = $rerank_meta;
        $rerank_trace = $this->buildRerankTraceMetadata($rerank_results_before, $response['results'], $rerank_meta);
        $this->langfuseTracer?->endSpan([
          'applied' => $rerank_meta['applied'] ?? FALSE,
          'order_changed' => $rerank_meta['order_changed'] ?? FALSE,
          'score_delta' => $rerank_meta['score_delta'] ?? NULL,
          'model' => $rerank_meta['model'] ?? NULL,
          'latency_ms' => $rerank_meta['latency_ms'] ?? NULL,
          'fallback_reason' => $rerank_meta['fallback_reason'] ?? NULL,
        ], $rerank_trace);
        if ($rerank_trace !== []) {
          $this->langfuseTracer?->appendTraceMetadata($rerank_trace);
        }
        if ($debug_mode) {
          $debug_meta['processing_stages'][] = ($rerank_meta['applied'] ?? FALSE)
            ? 'voyage_reranked' : 'voyage_skipped';
          $debug_meta['rerank_meta'] = $rerank_meta;
        }
      }

      if ($this->hasOnlyWeakMatches($response, $search_message)) {
        // The FAQs found share a word with the question and are about
        // something else. Look with the question before it (an "unknown"
        // message already had that search) or among the other pages. When
        // nothing fits, ask for more detail.
        $with_context = ($intent['type'] ?? '') !== 'unknown'
          ? $this->pagesForMessage($search_message, $server_history, TRUE)
          : NULL;
        $intent = $with_context ?? $this->pagesForMessage($search_message, $server_history, FALSE, FALSE) ?? [
          'type' => 'clarify',
          'original_intent' => $intent['type'] ?? 'unknown',
          'extraction' => $intent['extraction'] ?? [],
        ];
        $response = $builder->enforceHardRouteUrlWithOverrideIntent(
          $this->processIntent($intent, $search_message, $context, $request_id, $server_history, $conversation_context_summary),
          $intent,
          $routing_override_intent,
        );
        $rerank_meta = $response['_follow_up_rerank_meta'] ?? $rerank_meta;
        $this->lastRerankMeta = $rerank_meta;
        if ($debug_mode) {
          $debug_meta['intent_selected'] = $intent['type'];
          $debug_meta['processing_stages'][] = 'weak_matches_dropped';
        }
      }
      $response = $this->withPagesThatFit($response, $search_message);

      // Apply response grounding (add citations, validate info).
      $grounding_trace = [];
      if ($this->responseGrounder && !empty($response['results'])) {
        $this->langfuseTracer?->startSpan('response.ground', [
          'result_count' => count($response['results']),
        ], [
          'result_ids' => $this->extractRetrievalResultIds($response['results']),
        ]);
        $response = $this->responseGrounder->groundResponse($response, $response['results']);
        $grounding_trace = $this->buildGroundingTraceMetadata($response);
        $this->langfuseTracer?->endSpan([
          'citations_added' => !empty($response['sources']),
          'grounding_source_count' => count($grounding_trace['grounding_sources'] ?? []),
          '_grounding_weak' => !empty($response['_grounding_weak']),
          '_grounding_weak_reason' => $response['_grounding_weak_reason'] ?? NULL,
          'freshness_enforcement_level' => $response['_freshness_enforcement'] ?? NULL,
        ], $grounding_trace);
        if ($grounding_trace !== []) {
          $this->langfuseTracer?->appendTraceMetadata($grounding_trace);
        }
        if ($debug_mode) {
          $debug_meta['processing_stages'][] = 'response_grounded';
        }
      }

      // PDFs with a current staff sign-off, offered as a block of their own.
      $response = $this->withPdfGuides($response, $search_message);

      if ($debug_mode) {
        $debug_meta['final_action'] = $this->determineFinalAction($response['type']);
        $debug_meta['reason_code'] = $this->determineReasonCode($intent, $response);
        $debug_meta['processing_stages'][] = 'intent_processed';

        // Capture retrieval results (IDs/URLs only, no content).
        if (!empty($response['results'])) {
          $debug_meta['retrieval_results'] = $this->extractRetrievalMeta($response['results']);
        }
      }

      // TOVR-18: grounded answer generation. Runs after grounding (results
      // are injection-scrubbed and reranked) and before post-generation
      // safety, so the legal-advice scan and the Spanish postscript cover
      // generated text. Any guard failure keeps the deterministic template.
      $grounded_generation = NULL;
      $grounded_template_message = NULL;
      if ($this->groundedAnswerGenerator
        && $this->groundedAnswerGenerator->isEnabled()
        && $this->groundedAnswerGenerator->applies($response)) {
        $this->langfuseTracer?->startSpan('generation.grounded_answer', [
          'result_count' => count($response['results']),
        ]);
        $this->langfuseTracer?->startGeneration('llm.grounded_answer', $this->groundedAnswerGenerator->getModelId(), [
          'provider' => $this->groundedAnswerGenerator->getProviderId(),
          'temperature' => (float) ($config->get('llm.generation.temperature') ?? 0.2),
          'max_tokens' => (int) ($config->get('llm.generation.max_tokens') ?? 220),
          'citation_mode' => (string) ($config->get('llm.generation.citation_mode') ?? 'FAST'),
        ], [
          'user_message_redacted' => $this->buildLangfuseBoundedRedactedText("User question:\n" . $user_message, 600),
          'result_ids' => $this->extractRetrievalResultIds($response['results']),
        ]);
        $grounded_generation = $this->groundedAnswerGenerator->generate($user_message, $response, [
          GroundedAnswerGenerator::OPTION_USER_IDENTIFIER => $ip ?: NULL,
          GroundedAnswerGenerator::OPTION_ELAPSED_MS => (microtime(TRUE) - $start_time) * 1000,
          GroundedAnswerGenerator::OPTION_EVAL_OVERRIDE => $this->resolveEvalGenerationOverride($request, is_array($data) ? $data : []),
          LlmEvalTrafficPolicy::OPTION_PER_IP_EXEMPT => LlmEvalTrafficPolicy::isPerIpBudgetExempt(
            $request,
            is_array($data) ? $data : [],
            $this->environmentDetector,
          ),
        ]);
        $generation_used = !empty($grounded_generation['used']);
        $this->langfuseTracer?->endGeneration([
          'used' => $generation_used,
          'reason' => (string) ($grounded_generation['reason'] ?? 'unknown'),
          'cache_hit' => !empty($grounded_generation['cache_hit']),
          'citation_count' => count($grounded_generation['citations'] ?? []),
          'documents_count' => (int) ($grounded_generation['documents_count'] ?? 0),
          'output_redacted' => $generation_used
            ? $this->buildLangfuseBoundedRedactedText((string) $grounded_generation['message'], 600)
            : NULL,
        ], is_array($grounded_generation['usage'] ?? NULL) ? $grounded_generation['usage'] : []);
        if ($generation_used) {
          $grounded_template_message = (string) $response['message'];
          $response['_message_template'] = $grounded_template_message;
          $response['message'] = (string) $grounded_generation['message'];
          $response['generation'] = [
            'used' => TRUE,
            'provider' => (string) ($grounded_generation['provider'] ?? ''),
            'model' => (string) ($grounded_generation['model'] ?? ''),
            'citations' => array_values(array_map(
              static fn(array $citation): array => [
                'result_index' => (int) ($citation['result_index'] ?? 0),
                'url' => (string) ($citation['url'] ?? ''),
                'title' => (string) ($citation['title'] ?? ''),
              ],
              array_filter($grounded_generation['citations'] ?? [], 'is_array'),
            )),
          ];
        }
        else {
          $response['generation'] = [
            'used' => FALSE,
            'reason' => (string) ($grounded_generation['reason'] ?? 'unknown'),
          ];
        }
        $this->langfuseTracer?->endSpan([
          'generation_used' => $generation_used,
          'generation_reason' => (string) ($grounded_generation['reason'] ?? 'unknown'),
          'latency_ms' => $grounded_generation['latency_ms'] ?? NULL,
        ]);
        $this->langfuseTracer?->appendTraceMetadata([
          'generation_used' => $generation_used,
          'generation_reason' => (string) ($grounded_generation['reason'] ?? 'unknown'),
          'generation_citation_count' => count($grounded_generation['citations'] ?? []),
        ]);
        if ($debug_mode) {
          $debug_meta['processing_stages'][] = $generation_used
            ? 'grounded_answer_generated'
            : 'grounded_answer_fallback:' . (string) ($grounded_generation['reason'] ?? 'unknown');
        }
      }

      if ($this->sourceGovernance && !empty($response['results']) && is_array($response['results'])) {
        $governance_span = SentryStageSpan::start('governance.record_observations');
        try {
          $this->sourceGovernance->recordObservationBatch($response['results']);
        }
        catch (\Throwable $e) {
          $this->logger->warning('Source governance observation failed: @class @error_signature', $this->buildExceptionContext($e));
        }
        SentryStageSpan::finish($governance_span);
      }

      if ($debug_mode) {
        $rateLimiter = $this->llmEnhancer->getRateLimiter();
        if ($rateLimiter && $rateLimiter->wasRateLimited()) {
          $debug_meta['global_rate_limit_triggered'] = TRUE;
          $debug_meta['processing_stages'][] = 'global_rate_limit_triggered';
          $debug_meta['global_rate_limit_state'] = $rateLimiter->getCurrentState();
        }
      }

      // Final response sanitation: enforce grounded-message replacement,
      // apply freshness caveats, and remove legacy LLM-only payload fields.
      $this->langfuseTracer?->startSpan('safety.post_generation');
      $post_generation_safety = $this->enforcePostGenerationSafety($response, $request_id);
      $response = $post_generation_safety['response'];
      $this->langfuseTracer?->endSpan($post_generation_safety['meta']);

      if ($debug_mode) {
        $debug_meta['processing_stages'][] = 'post_generation_safety';
      }

      if ($this->conversationContextSummary && !empty($conversation_context_summary)) {
        // Overlay facts from the current message before applying hints — the
        // stored summary reflects only prior turns, so a county or notice
        // mentioned just now would otherwise be invisible until the post-turn
        // summarize step (which runs after the response is finalised).
        $current_facts = $this->conversationContextSummary->extractMessageFacts($user_message);
        if (!empty($current_facts['county'])) {
          $conversation_context_summary['county'] = $current_facts['county'];
        }
        if (!empty($current_facts['deadline_or_notice'])) {
          $conversation_context_summary['deadline_or_notice'] = $current_facts['deadline_or_notice'];
        }
        // Mirror ConversationContextSummary::summarizeTurn() household_context
        // OR-merge so children-/survivor-/disability-aware response hints fire
        // on the SAME turn the user introduces the fact, not only on the next
        // turn. Without this, applyConversationContextResponseHints() reads a
        // stored summary that doesn't yet reflect current-turn household_context
        // flags (summarizeTurn runs after the response is built).
        if (!empty($current_facts['household_context']) && is_array($current_facts['household_context'])) {
          if (!isset($conversation_context_summary['household_context']) || !is_array($conversation_context_summary['household_context'])) {
            $conversation_context_summary['household_context'] = [
              'children_present' => FALSE,
              'survivor_safety_mentioned' => FALSE,
              'disability_mentioned' => FALSE,
            ];
          }
          foreach (['children_present', 'survivor_safety_mentioned', 'disability_mentioned'] as $hh_flag) {
            if (!empty($current_facts['household_context'][$hh_flag])) {
              $conversation_context_summary['household_context'][$hh_flag] = TRUE;
            }
          }
        }
        $response = $this->applyConversationContextResponseHints(
        $response,
        $conversation_context_summary,
        $canonical_urls,
        );
        // A reply to a clicked menu choice is that choice's own menu, not a
        // clarification to recover. Its label is not the visitor naming a
        // topic: "Family & Custody" clicked in the forms menu was being read
        // as a correction to the custody topic and answered with the general
        // custody text instead of the family forms menu.
        // The same goes for a menu the visitor typed a request for.
        if ($resolved_selection === NULL && !self::isRequestedMenu($intent, $response) && $this->isClarifyLikeResponse($response)) {
          $response = $this->recoverClarifyFromConversationContext(
            $response,
            $conversation_context_summary,
            $canonical_urls,
            $user_message,
          );
        }
      }

      // Clarify-loop prevention: if the same clarify question repeats too many
      // times in a conversation, force a deterministic loop-break response.
      if ($conversation_id) {
        $response = $this->applyClarifyLoopGuard($response, $conversation_id, $request_id, $clarify_meta);
        if (($response['type'] ?? '') === 'clarify_loop_break') {
          $langfuse_base_metadata = array_merge($langfuse_base_metadata, [
            'clarify_loop_break' => TRUE,
          ]);
          $this->langfuseTracer?->appendTraceMetadata([
            'clarify_loop_break' => TRUE,
          ]);
        }
        if ($debug_mode) {
          $debug_meta['clarify_loop_meta'] = $this->loadClarifyMeta($conversation_id);
        }
      }

      $response = $this->decorateSelectionSuggestions($response);
      $response = $this->prefixSelectionAcknowledgement($response, $resolved_selection, $selection_back_navigation);
      $response = $this->sanitizeResponseCopy($response);
      $normalized_intent = ResponseBuilder::normalizeIntentType($intent['type'] ?? 'unknown');
      $response_selection_state = $normalized_intent === 'thanks'
      ? NULL
      : ($resolved_selection
        ?? $this->inferActiveSelectionFromResponse($response)
        ?? $active_selection);
      $response['active_selection'] = $response_selection_state !== NULL
      ? $this->selectionRegistry->buildSelectionPayload($response_selection_state)
      : NULL;
      $response_menu_signature = $this->buildMenuSignature($response);

      // PHARD-03: decide the grounding refusal before anything is persisted,
      // so the gap trigger, transcript, history, and telemetry all record the
      // message the user actually receives.
      $is_eval_traffic = GapReviewDecider::isPromptfooEvalRequest($request, is_array($data) ? $data : []);
      $response = $this->applyGroundingRefusal($response, $gate_decision, $user_message, (string) $request_id, $is_eval_traffic);
      $response = $this->withNotes($response, $user_message);

      // Log the interaction.
      $analytics_events = [];
      $this->langfuseTracer?->startSpan('analytics.persist', [
        'intent_type' => $intent['type'] ?? 'unknown',
      ]);
      $this->analyticsLogger->log($intent['type'], $intent['value'] ?? '');
      $analytics_events[] = (string) ($intent['type'] ?? 'unknown');
      if (($intent['type'] ?? '') === 'disambiguation') {
        $this->analyticsLogger->logDisambiguation($intent, $user_message);
        $analytics_events[] = 'disambiguation';
      }

      // Log history fallback usage for observability.
      if (($intent['source'] ?? '') === 'history_fallback') {
        $this->analyticsLogger->log('history_fallback_used', $intent['type']);
        $analytics_events[] = 'history_fallback_used';
      }

      $gap_item_id = NULL;
      $gap_trigger_code = GapReviewDecider::resolveTriggerCode($response, $intent, $user_message);
      $governance_context = GapReviewDecider::buildGovernanceContext(
      $intent,
      $response,
      $response_selection_state,
      $resolved_selection,
      $active_selection,
      ) + [
        'conversation_id' => $conversation_id ?? '',
        'request_id' => $request_id,
        'trigger_code' => $gap_trigger_code,
      ];

      if (GapReviewDecider::shouldRecordGapItem($response, $intent, $governance_context, $request, $data)) {
        $gap_item_id = $this->analyticsLogger->logNoAnswer($user_message, $governance_context);
        $analytics_events[] = $gap_trigger_code === GapReviewDecider::TRIGGER_NO_MATCH_FALLBACK ? 'no_answer' : 'gap_review_' . $gap_trigger_code;

        if ($debug_mode) {
          $debug_meta['reason_code'] = (string) ($response['reason_code'] ?? 'no_match_fallback');
        }
      }
      $this->langfuseTracer?->endSpan([
        'event_count' => count($analytics_events),
        'gap_item_id' => $gap_item_id,
        'no_answer_logged' => $gap_item_id !== NULL,
      ], [
        'events' => $analytics_events,
      ]);

      // Attach debug metadata if enabled.
      if ($debug_mode) {
        $debug_meta['processing_stages'][] = 'response_complete';
        $response['_debug'] = $debug_meta;
      }

      $conversation_logger_written = FALSE;
      if ($conversation_id || $this->conversationLogger) {
        $this->langfuseTracer?->startSpan('conversation.persist', [
          'has_conversation_id' => !empty($conversation_id),
        ]);
      }

      if ($conversation_id) {
        $post_response_flow_decision = $this->assistantFlowRunner->evaluatePostResponse([
          'conversation_id' => $conversation_id,
          'intent_type' => $normalized_intent,
          'has_followup_prompt' => !empty($response['followup']),
        ]);
        $this->applyOfficeFollowupStateDecision($conversation_id, $session_fingerprint, $post_response_flow_decision);
      }

      // Decide the buttons before the turn is saved, so conversation memory
      // records what the user is actually offered. jsonResponse() decides
      // them again from the same lists at the exit.
      $response = $this->finalizeResponseButtons($response);

      // Store conversation turn in cache for multi-turn continuity.
      if ($conversation_id) {
        $history_intent_type = (string) ($intent['type'] ?? 'unknown');
        if ($this->conversationContextSummary) {
          $conversation_context_summary = $this->conversationContextSummary->summarizeTurn(
          $user_message,
          $intent,
          $response,
          $conversation_context_summary,
          ['safety_flags' => $safety_flags_for_gate],
          );
        }
        $server_history[] = [
          'role' => 'user',
          'text' => PiiRedactor::redactForStorage($user_message, 200),
          'intent' => $history_intent_type,
          'route_source' => $intent['source'] ?? 'direct',
          'safety_flags' => $safety_flags_for_gate,
          'timestamp' => time(),
          'area' => $normalized_intent === 'thanks' ? NULL : ($intent['area'] ?? $intent['service_area'] ?? $intent['topic_area'] ?? $this->inferAreaFromIntentType($history_intent_type)),
          'topic_id' => $normalized_intent === 'thanks' ? NULL : ($intent['topic_id'] ?? NULL),
          'topic' => $normalized_intent === 'thanks' ? NULL : ($intent['topic'] ?? NULL),
          'response_type' => $response['type'] ?? NULL,
          'reason_code' => is_string($response['reason_code'] ?? NULL) ? $response['reason_code'] : NULL,
          'shown' => ReplyMemory::shownBy($response),
        ] + (($intent['risk_category'] ?? '') === 'high_risk_dv' ? ['safety_class' => SafetyClassifier::CLASS_DV_EMERGENCY] : [])
          + (($intent['situation'] ?? '') === SituationReplyBuilder::SEVERAL_PROBLEMS ? [
            'choices' => array_column($response['topic_suggestions'] ?? [], 'action'),
            'choice_words' => SeveralProblems::searchWords(InputNormalizer::foldForMatching($user_message)),
          ] : []);
        // Keep only last 10 entries (5 exchanges).
        $server_history = array_slice($server_history, -10);

        // Build cache data: history + session fingerprint + A/B assignments.
        $cache_data = $server_history;
        if ($this->conversationContextSummary && $conversation_context_summary !== []) {
          $cache_data['conversation_context_summary'] = $conversation_context_summary;
        }
        if ($session_fingerprint !== '') {
          $cache_data['_session_fp'] = $session_fingerprint;
        }
        if (!empty($ab_assignments)) {
          // Store assignments alongside history keyed separately so they persist.
          $this->conversationCache->set(
          'ilas_conv_ab:' . $conversation_id,
          $ab_assignments,
          time() + 1800
          );
        }

        // Store with 30-minute TTL.
        $this->conversationCache->set(
        'ilas_conv:' . $conversation_id,
        $cache_data,
        time() + 1800
        );
        $this->selectionStateStore->save(
          $conversation_id,
          $response_selection_state,
          $response_menu_signature ?? '',
          $session_fingerprint,
        );

        // Multi-turn safety pattern detection.
        if (count($server_history) >= 3) {
          $recent_flags = [];
          foreach (array_slice($server_history, -3) as $turn) {
            $recent_flags = array_merge($recent_flags, $turn['safety_flags'] ?? []);
          }
          if (count($recent_flags) >= 3) {
            $this->logger->warning(
              '[@request_id] Multi-turn safety pattern detected for conversation @id: @flags',
              ['@request_id' => $request_id, '@id' => $conversation_id, '@flags' => implode(', ', $recent_flags)]
            );
          }
        }
      }

      // Opt-in conversation logging (for QA/debugging).
      if ($conversation_id && $this->conversationLogger) {
        $this->conversationLogger->logExchange(
        $conversation_id,
        $user_message,
        $response['message'] ?? '',
        $intent['type'] ?? 'unknown',
        $response['type'] ?? 'unknown',
        $request_id,
        $governance_context + [
          'gap_item_id' => $gap_item_id,
          // is_no_answer keeps its historical meaning (true dead end);
          // clarify/loop/grounding triggers only link the gap item.
          'is_no_answer' => $gap_item_id !== NULL && $gap_trigger_code === GapReviewDecider::TRIGGER_NO_MATCH_FALLBACK,
        ],
        );
        $conversation_logger_written = TRUE;
      }

      if ($conversation_id || $this->conversationLogger) {
        $this->langfuseTracer?->endSpan([
          'conversation_persisted' => !empty($conversation_id),
          'history_length_saved' => $conversation_id ? count($server_history) : 0,
          'selection_state_saved' => !empty($conversation_id),
          'conversation_logger_written' => $conversation_logger_written,
          'ab_assignments_saved' => !empty($ab_assignments),
        ]);
      }

      // Attach A/B variant assignments to response for frontend consumption.
      if (!empty($ab_assignments)) {
        $response['ab_variants'] = $ab_assignments;
      }

      $success_telemetry = TelemetrySchema::normalize(
      intent: $intent['type'] ?? 'unknown',
      safety_class: $safety_classification ? $safety_classification['class'] : 'safe',
      fallback_path: $gate_decision['decision'] ?? 'none',
      request_id: $request_id,
      );
      $this->logger->info('[@request_id] Request complete: intent=@intent safety=@safety gate=@gate reason=@reason type=@type', TelemetrySchema::toLogContext(
      $success_telemetry,
      [
        '@reason' => $response['reason_code'] ?? 'none',
        '@type' => $response['type'] ?? 'unknown',
      ]
      ));

      $duration_ms = (microtime(TRUE) - $start_time) * 1000;
      $response['request_id'] = $request_id;
      if (($response['type'] ?? '') === 'clarify_no_grounding') {
        $this->langfuseTracer?->appendTraceMetadata([
          'grounding_refusal_reason' => $response['decision_reason'] ?? $response['reason_code'] ?? 'clarify_no_grounding',
        ]);
      }
      // Include turn_type in response metadata when not a default NEW turn.
      if ($turn_type !== TurnClassifier::TURN_NEW) {
        $response['turn_type'] = $turn_type;
      }
      // Spanish-input parity: individual processIntent branches overwrite
      // ResponseBuilder copy and lose its bilingual postscript, so apply it
      // centrally. Only appended when the message has no Spanish action
      // cues yet (guards against double-append). Messages are often
      // TranslatableMarkup, so accept any stringable value.
      $central_message = $response['message'] ?? NULL;
      if ((is_string($central_message) || $central_message instanceof \Stringable)
        && (string) $central_message !== ''
        && ResponseBuilder::looksLikeSpanish($user_message)
        && !preg_match('/(solicite|llame|l[ií]nea|ayuda)/iu', (string) $central_message)) {
        $response['message'] = ((string) $central_message) . ResponseBuilder::spanishActionsText();
      }
      // An advice-shaped question ("What should I do?", "Is it legal to
      // ...?") is answered with information instead of being refused (audit
      // backlog B-005). Every such reply says it is not legal advice; a
      // reply builder that already set a caveat keeps its own.
      $advice_shaped = !empty($policy_result['advice_shaped'])
        || ($safety_classification['class'] ?? '') === SafetyClassifier::CLASS_LEGAL_ADVICE;
      if ($advice_shaped && empty($response['caveat'])) {
        $response['caveat'] = (string) $this->t('This is general information, not legal advice. For legal advice, call our Legal Advice Line or apply for help.');
      }
      // A general question about eviction notices ("What is an eviction
      // notice?") is answered here; only a person who holds a notice gets
      // the emergency reply. The person asking may hold one all the same,
      // so the answer leads its notices with the deadline warning.
      if (SafetyClassifier::mentionsEvictionNotice($user_message)) {
        $deadline_warning = (string) $this->t('If you have received an eviction notice, deadlines are short. Call our Legal Advice Line right away.');
        $response['caveat'] = empty($response['caveat'])
          ? $deadline_warning
          : $deadline_warning . ' ' . (string) $response['caveat'];
      }
      $response = $this->assembleContractFields($response, $gate_decision, 'normal');

      // Attach governance summary to every normal response.
      if ($this->sourceGovernance) {
        $response['governance'] = $this->sourceGovernance->getGovernanceSummary();
      }

      // PHARD-03 backstop: the refusal is normally decided before persistence
      // (see applyGroundingRefusal() above); re-check in case a later stage
      // dropped the evidence. No-op for an already-refused response.
      $response = $this->applyGroundingRefusal($response, $gate_decision, $user_message, (string) $request_id, $is_eval_traffic, $response);
      unset($response['_retrieval_degraded'], $response['_grounding_refusal_reason']);

      if (($response['reason_code'] ?? '') === 'resource_results_fallback_index' && empty($response['degraded_notice'])) {
        $response['degraded_notice'] = (string) $this->t('These matches come from our broader site content because the dedicated assistant resource index is unavailable right now.');
        $response['disclaimer'] = $response['disclaimer'] ?? $response['degraded_notice'];
        $response['caveat'] = $response['caveat'] ?? $response['degraded_notice'];
      }

      // Refresh generation metadata into the public envelope so meta and
      // diagnostics agree on what actually ran.
      $this->updateGenerationDiagnostics(
        $public_meta,
        (string) ($gate_decision['reason_code'] ?? 'deterministic_route')
      );
      if (!$public_meta['generation']['used'] && $public_meta['generation']['reason'] === 'not_attempted') {
        $public_meta['generation']['reason'] = (string) ($gate_decision['reason_code'] ?? 'deterministic_route');
      }
      $this->applyGroundedGenerationDiagnostics(
        $public_meta,
        $grounded_generation,
        is_array($response['generation'] ?? NULL) ? $response['generation'] : NULL,
      );
      $retrieval_used = !empty($early_retrieval) || !empty($response['results']);
      $public_meta['retrieval']['used'] = $retrieval_used;
      $public_meta['retrieval']['attempted'] = $retrieval_used
        || !empty($response['retrieval_attempted'])
        || !empty($response['retrieval']['lexical_result_count'])
        || !empty($response['retrieval']['vector_attempted']);
      $public_meta['safety']['blocked'] = FALSE;
      $public_meta['safety']['stage'] = 'not_blocked';
      $public_meta['grounding']['used'] = !empty($response['citations']) || !empty($response['sources']);
      $this->recordIntentDiagnostics(
        $public_meta,
        $intent,
        $intent['source'] ?? NULL,
        isset($gate_decision['intent_confidence']) ? (float) $gate_decision['intent_confidence'] : NULL
      );
      $response['meta'] = $public_meta;
      if (is_array($diagnostics_meta)) {
        $diagnostics_meta = array_replace_recursive($diagnostics_meta, $public_meta);
        if ($grounded_template_message !== NULL) {
          // Authorized diagnostics only: the deterministic template the
          // generated answer replaced, for side-by-side review.
          $diagnostics_meta['generation']['template_message'] = $grounded_template_message;
        }
        if ($this->conversationContextSummary && $conversation_context_summary !== []) {
          $diagnostics_meta['conversation_context_summary'] = $conversation_context_summary;
        }
        $response = $this->attachDiagnosticsMetadata($response, $diagnostics_meta);
      }

      $retrieval_trace = $this->collectRetrievalTraceMetadata($response);
      // Surface a minimal, secret-free retrieval contract on every response
      // so external smoke tests can prove which provider/model/index were
      // exercised. Full operation telemetry remains under _debug.
      $response['retrieval'] = $this->buildPublicRetrievalContract($retrieval_trace);
      if (isset($response['_debug']) && is_array($response['_debug'])) {
        $response['_debug']['retrieval_trace'] = $retrieval_trace;
      }
      $this->langfuseTracer?->addEvent('request.complete', array_merge(
      $langfuse_base_metadata,
      [
        'intent_type' => $intent['type'] ?? 'unknown',
        'response_type' => $response['type'] ?? 'unknown',
        'is_quick_action' => $is_quick_action,
      ],
      $retrieval_trace,
      $rerank_trace,
      $grounding_trace,
      ));
      $langfuse_output = $this->buildLangfuseOutputPayload(
      (string) ($response['message'] ?? ''),
      (string) ($response['type'] ?? 'unknown'),
      $response['reason_code'] ?? NULL,
      );
      $this->langfuseTracer?->addEvent('response.finalize', array_merge(
      $langfuse_base_metadata,
      [
        'status_code' => 200,
        'response_type' => $response['type'] ?? 'unknown',
        'reason_code' => $response['reason_code'] ?? NULL,
      ],
      $langfuse_output['metadata'],
      ));
      $this->langfuseTracer?->endTrace(
      output: $langfuse_output['display'],
      metadata: array_merge(
        $langfuse_base_metadata,
        [
          'duration_ms' => $duration_ms,
          'success' => TRUE,
          'intent_type' => $intent['type'] ?? 'unknown',
          'response_type' => $response['type'] ?? 'unknown',
          'is_quick_action' => $is_quick_action,
          'turn_type' => $turn_type,
          'fallback_level' => $response['fallback_level'] ?? NULL,
        ],
        $retrieval_trace,
        $rerank_trace,
        $grounding_trace,
        $success_telemetry,
        $langfuse_output['metadata'],
      )
      );

      return $this->monitoredJsonResponse(
      $request,
      PerformanceMonitor::ENDPOINT_MESSAGE,
      $response,
      200,
      [],
      $request_id,
      TRUE,
      'message.success',
      FALSE,
      FALSE,
      $this->classifyScenario($intent['type'] ?? 'unknown'),
      );

    }
    catch (RetrievalDependencyUnavailableException $e) {
      $this->logger->warning(
        '[@request_id] Retrieval dependency unavailable in message pipeline: reason=@reason_code service=@service dependency=@dependency_key failure=@failure_code',
        $this->buildRetrievalUnavailableLogContext($e, $request_id),
      );

      $response = $this->buildRetrievalUnavailableMessageResponse(
        $e,
        $request_id,
        isset($intent) ? ($intent['type'] ?? NULL) : NULL,
      );
      $response = $this->assembleContractFields($response, [
        'confidence' => 1.0,
        'reason_code' => $response['reason_code'] ?? NULL,
      ], 'normal');
      if ($this->sourceGovernance) {
        $response['governance'] = $this->sourceGovernance->getGovernanceSummary();
      }

      $retrieval_trace = $this->collectRetrievalTraceMetadata($response);
      $this->langfuseTracer?->addEvent('retrieval.unavailable', array_merge(
        $langfuse_base_metadata,
        [
          'service' => $e->getService(),
          'reason_code' => $e->getReasonCode(),
          'response_type' => $response['type'] ?? 'navigation',
          'fallback_path' => 'retrieval_unavailable',
        ],
        $retrieval_trace,
      ), 'WARNING');
      $langfuse_output = $this->buildLangfuseOutputPayload(
        (string) ($response['message'] ?? ''),
        (string) ($response['type'] ?? 'navigation'),
        $response['reason_code'] ?? NULL,
      );
      $this->langfuseTracer?->addEvent('response.finalize', array_merge(
        $langfuse_base_metadata,
        [
          'status_code' => 200,
          'response_type' => $response['type'] ?? 'navigation',
          'reason_code' => $response['reason_code'] ?? NULL,
          'fallback_path' => 'retrieval_unavailable',
        ],
        $langfuse_output['metadata'],
      ), 'WARNING');
      $this->langfuseTracer?->endTrace(
        output: $langfuse_output['display'],
        metadata: array_merge(
          $langfuse_base_metadata,
          [
            'success' => FALSE,
            'degraded' => TRUE,
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
            'response_type' => $response['type'] ?? 'navigation',
            'reason_code' => $response['reason_code'] ?? NULL,
            'fallback_path' => 'retrieval_unavailable',
          ],
          $retrieval_trace,
          $langfuse_output['metadata'],
        ),
      );

      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_MESSAGE,
        $response,
        200,
        [],
        $request_id,
        FALSE,
        'message.' . ($response['reason_code'] ?? 'retrieval_unavailable'),
        FALSE,
        TRUE,
        'retrieval',
      );
    }
    catch (\Throwable $e) {
      $error_telemetry = TelemetrySchema::normalize(
        intent: isset($intent) ? ($intent['type'] ?? 'unknown') : 'pre_intent',
        safety_class: isset($safety_classification) ? ($safety_classification['class'] ?? 'unknown') : 'pre_safety',
        fallback_path: 'error',
        request_id: $request_id,
      );
      $this->logger->error(
        '[@request_id] Unhandled exception in message pipeline: @class @error_signature',
        TelemetrySchema::toLogContext(
          $error_telemetry,
          $this->buildExceptionContext($e)
        )
      );

      // Capture to Sentry with assistant-specific tags.
      if (function_exists('\Sentry\captureException')) {
        \Sentry\configureScope(function (Scope $scope) use ($error_telemetry) {
          $scope->setTag('module', 'ilas_site_assistant');
          $scope->setTag('endpoint', 'message');
          $scope->setTag(TelemetrySchema::FIELD_REQUEST_ID, $error_telemetry[TelemetrySchema::FIELD_REQUEST_ID]);
          $scope->setTag(TelemetrySchema::FIELD_INTENT, $error_telemetry[TelemetrySchema::FIELD_INTENT]);
          $scope->setTag(TelemetrySchema::FIELD_SAFETY_CLASS, $error_telemetry[TelemetrySchema::FIELD_SAFETY_CLASS]);
          $scope->setTag(TelemetrySchema::FIELD_FALLBACK_PATH, $error_telemetry[TelemetrySchema::FIELD_FALLBACK_PATH]);
          $scope->setTag(TelemetrySchema::FIELD_ENV, $error_telemetry[TelemetrySchema::FIELD_ENV]);
        });
        \Sentry\captureException($e);
      }

      // End Langfuse trace on error.
      $retrieval_trace = $this->collectRetrievalTraceMetadata([]);
      $this->langfuseTracer?->addEvent('error', array_merge(
        $langfuse_base_metadata,
        [
          'class' => get_class($e),
          'error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
          'fallback_path' => 'error',
          'response_type' => 'internal_error',
        ],
        $retrieval_trace,
      ), 'ERROR');
      $langfuse_output = $this->buildLangfuseOutputPayload(
        'Something went wrong. Please try again or contact us directly.',
        'internal_error',
        'internal_error',
      );
      $this->langfuseTracer?->addEvent('response.finalize', array_merge(
        $langfuse_base_metadata,
        [
          'status_code' => 500,
          'response_type' => 'internal_error',
          'reason_code' => 'internal_error',
          'fallback_path' => 'error',
        ],
        $langfuse_output['metadata'],
      ), 'ERROR');
      $this->langfuseTracer?->endTrace(
        output: $langfuse_output['display'],
        metadata: array_merge(
          $langfuse_base_metadata,
          [
            'success' => FALSE,
            'error' => get_class($e),
            'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
          ],
          $retrieval_trace,
          $error_telemetry,
          $langfuse_output['metadata'],
        )
      );

      // Graceful degradation: never return HTTP 500 to the user. Surface a
      // safe, actionable escalation response so visitors with urgent legal
      // needs (deadlines, custody, eviction, fraud, abuse) still see the
      // Legal Advice Line and Apply for Help paths even if the pipeline
      // throws. The exception is already logged and Sentry-captured above,
      // so this is graceful degradation, not suppression.
      $language_hint = ObservabilityPayloadMinimizer::detectLanguageHint(
        isset($user_message) && is_string($user_message) ? $user_message : ''
      );
      $is_spanish = ($language_hint === 'es');
      $fallback_message = $is_spanish
        ? (string) $this->t('Tuvimos un problema procesando tu pregunta. Si tu situación es urgente, llama a nuestra Línea de Asesoría Legal o solicita ayuda en el sitio.')
        : (string) $this->t('We had trouble processing that question. If your situation is urgent, please call our Legal Advice Line or apply for help.');
      try {
        $escalation_actions = $this->getEscalationActions();
      }
      catch (\Throwable $action_error) {
        // Never let action-list construction itself break the fallback.
        $this->logger->warning(
          '[@request_id] Escalation action construction failed during error fallback: @class',
          ['@request_id' => $request_id, '@class' => get_class($action_error)]
        );
        $escalation_actions = [];
      }
      // Durable machine-readable markers. These are the contract that
      // promptfoo evals, CI assertions, and monitoring dashboards use to
      // distinguish a normal fallback (type=fallback / type=escalation
      // through the regular pipeline) from this exception-fallback path.
      // Eval assertions MUST be able to hard-fail when degraded=TRUE
      // appears above some baseline rate. Removing or renaming any of
      // these keys is a breaking change and requires updating eval
      // contracts and dashboards in lockstep.
      $fallback_payload = [
        'type' => 'escalation',
        'escalation_type' => 'internal_error_fallback',
        'message' => $fallback_message,
        'actions' => $escalation_actions,
        'request_id' => $request_id,
        // Top-level degraded marker — easiest assertion target for evals.
        'degraded' => TRUE,
        // Top-level error_code preserved for back-compat with any monitor
        // that previously read `error.code` from the old 500 payload.
        'error_code' => 'internal_error',
        'meta' => [
          'schema_version' => 'ilas_message_meta/v1',
          'response_type' => 'escalation',
          'response_mode' => 'escalation',
          'reason_code' => 'internal_error',
          'decision_reason' => 'pipeline_exception_safe_fallback',
          'fallback_used' => TRUE,
          'degraded' => TRUE,
          'language_hint' => $language_hint,
        ],
      ];
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_MESSAGE,
        $fallback_payload,
        200,
        [],
        $request_id,
        FALSE,
        'message.internal_error_fallback',
        FALSE,
        TRUE,
        'error'
      );
    }
    finally {
      // Restore original time limit so subsequent Drupal processing is
      // not constrained by the message-pipeline guard.
      set_time_limit($previous_time_limit);
    }
  }

  /**
   * Lightweight analytics tracking endpoint.
   *
   * Accepts tracking events without running the full message pipeline.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response confirming the event was recorded.
   */
  public function track(Request $request) {
    $request_id = $this->resolveCorrelationId($request);
    $this->primePerformanceMonitoring($request, PerformanceMonitor::ENDPOINT_TRACK);

    // Hybrid browser proof: same-origin Origin/Referer first, then recovery-
    // only bootstrap token fallback when browser headers are missing.
    $track_proof = $this->evaluateTrackWriteProof($request);
    if (!$track_proof['allowed']) {
      $this->logger->notice(
        'event={event} reason={reason} proof_mode={proof_mode} origin_present={origin_present} referer_present={referer_present} token_present={token_present} origin={origin} referer={referer} path={path}',
        [
          'event' => 'track_origin_deny',
          'reason' => $track_proof['code'],
          'proof_mode' => $track_proof['mode'],
          'origin_present' => $request->headers->has('Origin') ? 'yes' : 'no',
          'referer_present' => $request->headers->has('Referer') ? 'yes' : 'no',
          'token_present' => $request->headers->has('X-CSRF-Token') ? 'yes' : 'no',
          'origin' => (string) $request->headers->get('Origin', ''),
          'referer' => (string) $request->headers->get('Referer', ''),
          'path' => $request->getPathInfo(),
        ],
      );
      return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_TRACK, [
        'error' => 'Forbidden',
        'error_code' => $track_proof['code'],
        'message' => $track_proof['message'],
        'request_id' => $request_id,
      ], 403, [], $request_id, FALSE, 'track.' . $track_proof['code'], TRUE);
    }

    // Rate limit tracking events per resolved client IP.
    $trust_context = $this->resolveFloodTrustContext($request, $request_id, 'assistant_track_flood_identity');
    $ip = (string) ($trust_context['effective_client_ip'] ?? '');
    $track_flood_id = 'ilas_assistant_track:' . $ip;
    if (!$this->flood->isAllowed('ilas_assistant_track', 60, 60, $track_flood_id)) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['error' => 'Too many requests', 'request_id' => $request_id],
        429,
        ['Retry-After' => '60'],
        $request_id,
        FALSE,
        'track.rate_limit',
        TRUE,
      );
    }
    $this->flood->register('ilas_assistant_track', 60, $track_flood_id);

    $content_type = (string) $request->headers->get('Content-Type', '');
    if (strpos($content_type, 'application/json') === FALSE) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['error' => 'Invalid content type', 'request_id' => $request_id],
        400,
        [],
        $request_id,
        FALSE,
        'track.invalid_content_type',
        TRUE,
      );
    }

    $content = $request->getContent();
    if (strlen($content) > 1000) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['error' => 'Request too large', 'request_id' => $request_id],
        413,
        [],
        $request_id,
        FALSE,
        'track.request_too_large',
        TRUE,
      );
    }

    $data = json_decode($content, TRUE);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['error' => 'Invalid request', 'request_id' => $request_id],
        400,
        [],
        $request_id,
        FALSE,
        'track.invalid_request',
        TRUE,
      );
    }

    $event_type = $this->sanitizeInput($data['event_type'] ?? '');
    $event_value = $this->sanitizeInput($data['event_value'] ?? '');
    $conversation_id = $this->sanitizeInput($data['conversation_id'] ?? '');
    $response_request_id = $this->sanitizeInput($data['response_request_id'] ?? '');
    $response_type = $this->sanitizeInput($data['response_type'] ?? '');

    if (empty($event_type)) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['error' => 'Missing event_type', 'request_id' => $request_id],
        400,
        [],
        $request_id,
        FALSE,
        'track.missing_event_type',
        TRUE,
      );
    }

    // Only allow known event types.
    $allowed_types = [
      'chat_open', 'suggestion_click', 'resource_click',
      'hotline_click', 'apply_click', 'apply_cta_click',
      'apply_secondary_click', 'service_area_click', 'topic_selected',
      'feedback_helpful', 'feedback_not_helpful',
      'ui_troubleshooting', 'ui_fallback_used',
    ];

    // Feedback events write governance/gap-review data, so they require
    // a valid CSRF token — a forged same-origin header (accepted for
    // fire-and-forget analytics counters) is not sufficient proof here.
    if (in_array($event_type, ['feedback_helpful', 'feedback_not_helpful'], TRUE)
      && !$this->isValidTrackFallbackToken($request->headers->get('X-CSRF-Token'))) {
      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        [
          'error' => 'Forbidden',
          'error_code' => 'track_feedback_csrf_required',
          'message' => 'A valid CSRF token is required to record feedback.',
          'request_id' => $request_id,
        ],
        403,
        [],
        $request_id,
        FALSE,
        'track.feedback_csrf_required',
        TRUE,
      );
    }

    if (in_array($event_type, $allowed_types)) {
      $this->analyticsLogger->log($event_type, $event_value);

      if (
        in_array($event_type, ['feedback_helpful', 'feedback_not_helpful'], TRUE)
        && $this->isUuidV4($response_request_id)
        && $this->isUuidV4($conversation_id)
        && $this->conversationLogger
        && !GapReviewDecider::isPromptfooEvalRequest($request, $data)
      ) {
        // Tie the vote to the stored turn; not-helpful votes enter the gap
        // review queue so reviewers see which answer failed, not a counter.
        $feedback_correlation = $this->conversationLogger->recordFeedback($conversation_id, $response_request_id, $event_type);
        if (!empty($feedback_correlation['gap_item_id'])) {
          $this->analyticsLogger->log('gap_review_negative_feedback', $response_type !== '' ? $response_type : 'unknown');
        }
      }

      if (
        in_array($event_type, ['feedback_helpful', 'feedback_not_helpful'], TRUE)
        && $this->isUuidV4($response_request_id)
      ) {
        $feedback_metadata = $this->buildLangfuseBaseTraceMetadata(
          $response_request_id,
          $this->isUuidV4($conversation_id) ? $conversation_id : NULL,
          [
            'surface' => 'assistant',
            'feedback_value' => $event_type === 'feedback_helpful' ? 'helpful' : 'not_helpful',
            'feedback_response_request_id' => $response_request_id,
            'response_type' => $response_type !== '' ? $response_type : NULL,
            'track_request_id' => $request_id,
            'track_event_type' => $event_type,
          ],
        );
        $this->langfuseTracer?->recordEventForTrace(
          $response_request_id,
          'feedback.received',
          $feedback_metadata,
        );
      }

      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_TRACK,
        ['ok' => TRUE, 'request_id' => $request_id],
        200,
        [],
        $request_id,
        TRUE,
        'track.success',
      );
    }

    return $this->monitoredJsonResponse(
      $request,
      PerformanceMonitor::ENDPOINT_TRACK,
      ['ok' => TRUE, 'request_id' => $request_id],
      200,
      [],
      $request_id,
      TRUE,
      'track.ignored_event_type',
    );
  }

  /**
   * Classifies intent type into monitoring scenario.
   *
   * @param string $intent_type
   *   The intent type.
   *
   * @return string
   *   One of: short, navigation, retrieval.
   */
  protected function classifyScenario(string $intent_type): string {
    $short_types = ['greeting', 'thanks', 'help'];
    $navigation_types = ['apply', 'hotline', 'offices', 'donate', 'feedback', 'services'];

    if (in_array($intent_type, $short_types)) {
      return 'short';
    }
    if (in_array($intent_type, $navigation_types)) {
      return 'navigation';
    }
    return 'retrieval';
  }

  /**
   * Checks if debug mode is enabled.
   *
   * SECURITY: Debug mode is ONLY enabled via server-side environment variable.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return bool
   *   TRUE if debug mode is enabled.
   */
  protected function isDebugMode(Request $request): bool {
    if (Settings::get('ilas_site_assistant_debug_metadata_force_disable', FALSE)) {
      return FALSE;
    }

    if ($this->isLiveEnvironment()) {
      return FALSE;
    }

    return getenv('ILAS_CHATBOT_DEBUG') === '1';
  }

  /**
   * Returns TRUE when sanitized diagnostic metadata is authorized/requested.
   */
  protected function isDiagnosticsMetadataAllowed(Request $request, array $context): bool {
    $requested = !empty($context['diagnostics']['include'])
      || trim((string) $request->headers->get(self::DIAGNOSTICS_INCLUDE_HEADER, '')) === '1';
    if (!$requested) {
      return FALSE;
    }

    if ($this->currentUser()->hasPermission('view ilas site assistant reports')) {
      return TRUE;
    }

    $configured_token = $this->resolveDiagnosticsToken();
    $provided_token = trim((string) $request->headers->get(self::DIAGNOSTICS_TOKEN_HEADER, ''));
    return $configured_token !== ''
      && $provided_token !== ''
      && hash_equals($configured_token, $provided_token);
  }

  /**
   * Resolves the runtime-only diagnostics token.
   */
  protected function resolveDiagnosticsToken(): string {
    $settings_token = trim((string) Settings::get(self::DIAGNOSTICS_TOKEN_SETTINGS_KEY, ''));
    if ($settings_token !== '') {
      return $settings_token;
    }

    $env_token = getenv(self::DIAGNOSTICS_TOKEN_ENV);
    return is_string($env_token) ? trim($env_token) : '';
  }

  /**
   * Builds the initial public-safe diagnostics contract.
   */
  protected function buildDiagnosticsContract(): array {
    // Provider/model lookups are wrapped because the dependency may be a
    // partially-initialized stub in some test paths and we never want a
    // diagnostics build to crash a real response.
    try {
      $provider_id = (string) $this->llmEnhancer->getProviderId();
    }
    catch (\Throwable $e) {
      $provider_id = '';
    }
    try {
      $model_id = (string) $this->llmEnhancer->getModelId();
    }
    catch (\Throwable $e) {
      $model_id = '';
    }
    return [
      'generation' => [
        'provider' => $provider_id,
        'model' => $model_id,
        'used' => FALSE,
        'reason' => 'not_attempted',
        'operation' => NULL,
      ],
      'retrieval' => [
        'used' => FALSE,
        'attempted' => FALSE,
      ],
      'safety' => [
        'blocked' => FALSE,
        'stage' => 'not_blocked',
        'class' => NULL,
        'reason_code' => NULL,
      ],
      'grounding' => [
        'used' => FALSE,
      ],
      'intent' => [
        'selected' => NULL,
        'confidence' => NULL,
        'source' => NULL,
      ],
    ];
  }

  /**
   * Records intent + route metadata into the public diagnostics envelope.
   *
   * Mirrors values that the privileged `_debug` block tracks, but only the
   * minimal label/confidence/source triple — never the user message, never
   * raw retrieval payloads.
   */
  protected function recordIntentDiagnostics(?array &$diagnostics, ?array $intent, ?string $source = NULL, ?float $confidence = NULL): void {
    if (!is_array($diagnostics)) {
      return;
    }
    $diagnostics['intent'] = [
      'selected' => is_array($intent) ? ($intent['type'] ?? NULL) : NULL,
      'confidence' => $confidence,
      'source' => $source ?? (is_array($intent) ? ($intent['source'] ?? NULL) : NULL),
    ];
  }

  /**
   * Attaches sanitized diagnostics metadata when authorized.
   */
  protected function attachDiagnosticsMetadata(array $response, ?array $diagnostics): array {
    if (is_array($diagnostics)) {
      $response['diagnostics'] = $diagnostics;
    }

    return $response;
  }

  /**
   * Records safe generation diagnostics from the LLM enhancer.
   */
  protected function updateGenerationDiagnostics(?array &$diagnostics, string $default_reason = 'not_attempted'): void {
    if (!is_array($diagnostics)) {
      return;
    }

    try {
      $meta = $this->llmEnhancer->getLastRequestMeta() ?? [];
    }
    catch (\Throwable $e) {
      $meta = [];
    }
    $transport_attempted = !empty($meta['transport_attempted']);
    $cache_hit = !empty($meta['cache_hit']);
    $success = !empty($meta['success']);
    $reason = (string) ($meta['fallback_reason'] ?? ($success ? 'classified' : $default_reason));

    $provider_from_meta = isset($meta['provider']) ? (string) $meta['provider'] : NULL;
    $model_from_meta = isset($meta['model']) ? (string) $meta['model'] : NULL;
    if ($provider_from_meta === NULL) {
      try {
        $provider_from_meta = (string) $this->llmEnhancer->getProviderId();
      }
      catch (\Throwable $e) {
        $provider_from_meta = (string) ($diagnostics['generation']['provider'] ?? '');
      }
    }
    if ($model_from_meta === NULL) {
      try {
        $model_from_meta = (string) $this->llmEnhancer->getModelId();
      }
      catch (\Throwable $e) {
        $model_from_meta = (string) ($diagnostics['generation']['model'] ?? '');
      }
    }

    $diagnostics['generation'] = [
      'provider' => $provider_from_meta,
      'model' => $model_from_meta,
      'used' => $transport_attempted || $cache_hit,
      'reason' => $reason,
    ];
  }

  /**
   * Folds grounded-generation results into the public generation envelope.
   *
   * Additive to updateGenerationDiagnostics(): classification semantics for
   * `used`/`reason` are preserved when no grounded attempt happened. When a
   * grounded attempt happened, `operation` names it, `operations` carries
   * both outcomes, and `used`/`reason` reflect the final response state
   * (post-generation safety may have reverted the generated text).
   *
   * @param array<string, mixed> $diagnostics
   *   Public diagnostics envelope (by reference).
   * @param array<string, mixed>|null $grounded
   *   GroundedAnswerGenerator::generate() result, if any.
   * @param array<string, mixed>|null $final_generation
   *   The response's public `generation` block after safety enforcement.
   */
  protected function applyGroundedGenerationDiagnostics(array &$diagnostics, ?array $grounded, ?array $final_generation): void {
    $classification_used = !empty($diagnostics['generation']['used']);
    $classification_reason = (string) ($diagnostics['generation']['reason'] ?? 'not_attempted');
    $diagnostics['generation']['operation'] = $classification_used ? 'intent_classification' : NULL;
    $diagnostics['generation']['operations'] = [
      'intent_classification' => [
        'used' => $classification_used,
        'reason' => $classification_reason,
      ],
    ];
    if (!is_array($grounded) || empty($grounded['attempted'])) {
      return;
    }
    $final_used = is_array($final_generation) ? !empty($final_generation['used']) : !empty($grounded['used']);
    $final_reason = is_array($final_generation) && isset($final_generation['reason'])
      ? (string) $final_generation['reason']
      : (string) ($grounded['reason'] ?? 'unknown');
    if ($final_used) {
      $final_reason = (string) ($grounded['reason'] ?? 'generated');
    }
    $diagnostics['generation']['operations']['grounded_answer'] = [
      'used' => $final_used,
      'reason' => $final_reason,
      'citation_count' => $final_used ? count($grounded['citations'] ?? []) : 0,
      'cache_hit' => !empty($grounded['cache_hit']),
    ];
    $diagnostics['generation']['operation'] = 'grounded_answer';
    $diagnostics['generation']['used'] = $classification_used || $final_used;
    $diagnostics['generation']['reason'] = $final_used
      ? $final_reason
      : ($classification_used ? $classification_reason : $final_reason);
  }

  /**
   * Resolves an eval-only generation override from trusted eval traffic.
   *
   * Promptfoo suites identify themselves (X-ILAS-Eval-Run-ID / eval_run_id)
   * and may send `generation_mode: off` so template-wording suites stay
   * deterministic while a hosted environment has generation switched on.
   * Never honored on live or for untrusted traffic.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   * @param array<string, mixed> $data
   *   Decoded request payload.
   *
   * @return string|null
   *   'off' to skip generation for this request, otherwise NULL.
   */
  protected function resolveEvalGenerationOverride(Request $request, array $data): ?string {
    $mode = strtolower(trim((string) ($data['generation_mode'] ?? '')));
    if ($mode !== 'off') {
      return NULL;
    }
    if (!LlmEvalTrafficPolicy::isPerIpBudgetExempt($request, $data, $this->environmentDetector)) {
      return NULL;
    }
    return 'off';
  }

  /**
   * Returns TRUE when diagnostics may force the bounded LLM proof path.
   */
  protected function shouldForceDiagnosticLlmProbe(array $context, ?array $diagnostics): bool {
    return is_array($diagnostics) && !empty($context['diagnostics']['force_llm_probe']);
  }

  /**
   * Returns TRUE when running in Pantheon live environment.
   */
  protected function isLiveEnvironment(): bool {
    return $this->environmentDetector?->isLiveEnvironment() ?? FALSE;
  }

  /**
   * Extracts keywords from text for debug output.
   *
   * @param string $text
   *   The text to extract keywords from.
   *
   * @return array
   *   Array of keywords.
   */
  protected function extractKeywords(string $text): array {
    $text = strtolower($text);
    $text = preg_replace('/[^\w\s]/', ' ', $text);
    $words = preg_split('/\s+/', $text);

    $stop_words = [
      'a', 'an', 'the', 'and', 'or', 'of', 'to', 'in', 'for', 'on', 'with',
      'is', 'are', 'i', 'you', 'we', 'they', 'my', 'your', 'me', 'can',
      'do', 'does', 'did', 'have', 'has', 'am', 'be', 'been', 'what',
      'how', 'where', 'when', 'why', 'this', 'that', 'it',
    ];

    $keywords = array_filter($words, function ($word) use ($stop_words) {
      return strlen($word) >= 3 && !in_array($word, $stop_words);
    });

    return array_values(array_unique($keywords));
  }

  /**
   * Returns authoritative urgency signals for history storage.
   */
  protected function getUrgencySignalsForHistory(string $message, ?array $debug_meta = NULL): array {
    if (is_array($debug_meta) && isset($debug_meta['safety_flags']) && is_array($debug_meta['safety_flags'])) {
      return $debug_meta['safety_flags'];
    }

    $normalized_message = InputNormalizer::normalize($message);
    $decision = $this->preRoutingDecisionEngine->evaluate($normalized_message);
    return $decision['urgency_signals'] ?? [];
  }

  /**
   * Returns TRUE when the user explicitly signals topic switching.
   */
  protected function isExplicitServiceAreaShift(string $message, string $history_area): bool {
    $lower = mb_strtolower($message);
    if ($history_area === '') {
      return FALSE;
    }

    $shift_signal = (bool) preg_match('/\b(new|different|another|instead|switch(?:ing)?|other)\s+(issue|problem|topic|question)\b/u', $lower);
    if (!$shift_signal) {
      return FALSE;
    }

    $area_keywords = [
      'housing' => ['eviction', 'landlord', 'tenant', 'rent', 'lease', 'foreclosure'],
      'family' => ['divorce', 'custody', 'child support', 'visitation', 'protection order', 'domestic'],
      'consumer' => ['debt', 'collection', 'credit', 'scam', 'fraud', 'bankruptcy'],
      'seniors' => ['elder', 'senior', 'guardianship', 'probate', 'power of attorney'],
      'health' => ['medicaid', 'medicare', 'snap', 'ssi', 'ssdi', 'benefits'],
      'civil_rights' => ['discrimination', 'employment', 'fired', 'wages', 'harassment', 'civil rights'],
    ];

    foreach ($area_keywords as $area => $keywords) {
      if ($area === $history_area) {
        continue;
      }
      foreach ($keywords as $keyword) {
        if (str_contains($lower, $keyword)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Calculates a confidence score for the detected intent.
   *
   * @param array $intent
   *   The detected intent.
   * @param string $message
   *   The user message.
   *
   * @return float
   *   Confidence score between 0 and 1.
   */
  protected function calculateIntentConfidence(array $intent, string $message): float {
    return $this->fallbackGate->calculateIntentConfidence($intent, $message);
  }

  /**
   * Determines the final action category.
   *
   * @param string $response_type
   *   The response type.
   *
   * @return string
   *   One of: answer, clarify, or hard_route.
   */
  protected function determineFinalAction(string $response_type): string {
    $answer_types = ['faq', 'resources', 'topic', 'eligibility', 'services_overview'];
    $hard_route_types = ['navigation', 'escalation'];

    if (in_array($response_type, $answer_types)) {
      return 'answer';
    }
    if (in_array($response_type, $hard_route_types)) {
      return 'hard_route';
    }
    if ($response_type === 'fallback') {
      return 'clarify';
    }

    return 'answer';
  }

  /**
   * Determines a reason code for the response.
   *
   * @param array $intent
   *   The detected intent.
   * @param array $response
   *   The response data.
   *
   * @return string
   *   A reason code describing why this response was given.
   */
  protected function determineReasonCode(array $intent, array $response): string {
    $type = $response['type'] ?? 'unknown';
    $intent_type = $intent['type'] ?? 'unknown';

    if ($type === 'faq' && !empty($response['results'])) {
      return 'faq_match_found';
    }
    if ($type === 'resources' && !empty($response['results'])) {
      return 'resource_match_found';
    }
    if ($type === 'navigation') {
      return 'direct_navigation_' . $intent_type;
    }
    if ($type === 'fallback') {
      return 'no_match_fallback';
    }
    if ($type === 'escalation') {
      return 'policy_escalation';
    }

    return 'intent_' . $intent_type;
  }

  /**
   * Extracts retrieval metadata from results (IDs/URLs only).
   *
   * @param array $results
   *   The retrieval results.
   *
   * @return array
   *   Array of result metadata (id, url, score).
   */
  protected function extractRetrievalMeta(array $results): array {
    $meta = [];

    foreach (array_slice($results, 0, 10) as $i => $result) {
      $item = [
        'rank' => $i + 1,
        'id' => $result['id'] ?? $result['paragraph_id'] ?? NULL,
        'url' => $result['url'] ?? $result['source_url'] ?? NULL,
        'type' => $result['type'] ?? 'unknown',
      ];

      if (isset($result['score'])) {
        $item['score'] = $result['score'];
      }
      if (isset($result['source'])) {
        $item['source'] = $result['source'];
      }
      if (isset($result['source_class'])) {
        $item['source_class'] = $result['source_class'];
      }
      if (!empty($result['freshness']) && is_array($result['freshness'])) {
        if (isset($result['freshness']['status'])) {
          $item['freshness_status'] = $result['freshness']['status'];
        }
        if (array_key_exists('age_days', $result['freshness'])) {
          $item['freshness_age_days'] = $result['freshness']['age_days'];
        }
      }
      if (isset($result['governance_flags']) && is_array($result['governance_flags'])) {
        $item['governance_flags'] = array_values($result['governance_flags']);
      }

      $meta[] = $item;
    }

    return $meta;
  }

  /**
   * Adds tags to the current Sentry scope, and so to this request's trace.
   *
   * @param array<string, string> $tags
   *   Tag values; every key must be in SentryOptionsSubscriber::APPROVED_TAGS
   *   or the scrubber drops it.
   */
  private function tagSentryTransaction(array $tags): void {
    if ($tags === [] || !function_exists('\Sentry\configureScope')) {
      return;
    }
    \Sentry\configureScope(static function (Scope $scope) use ($tags): void {
      $scope->setTags($tags);
    });
  }

  /**
   * Builds Langfuse-safe retrieval trace metadata for the completed response.
   */
  protected function collectRetrievalTraceMetadata(array $response): array {
    $results = !empty($response['results']) && is_array($response['results'])
      ? $response['results']
      : [];

    $source_classes = [];
    $lexical_result_count = 0;
    $vector_result_count = 0;

    foreach ($results as $result) {
      $source_class = isset($result['source_class']) && is_string($result['source_class'])
        ? $result['source_class']
        : NULL;
      if ($source_class !== NULL && $source_class !== '') {
        $source_classes[$source_class] = TRUE;
      }

      $is_vector = FALSE;
      if ($source_class !== NULL) {
        $is_vector = str_ends_with($source_class, '_vector');
      }
      elseif (($result['source'] ?? 'lexical') === 'vector') {
        $is_vector = TRUE;
      }

      if ($is_vector) {
        $vector_result_count++;
      }
      else {
        $lexical_result_count++;
      }
    }

    $operations = [];
    if ($this->faqIndex && method_exists($this->faqIndex, 'drainRetrievalTelemetry')) {
      $operations = array_merge($operations, $this->faqIndex->drainRetrievalTelemetry());
    }
    if ($this->resourceFinder && method_exists($this->resourceFinder, 'drainRetrievalTelemetry')) {
      $operations = array_merge($operations, $this->resourceFinder->drainRetrievalTelemetry());
    }
    $this->tagSentryTransaction(RetrievalTraceTags::fromOperations($operations));

    $degraded_reason = NULL;
    $operation_source_classes = [];
    $operation_lexical_result_count = 0;
    $operation_vector_result_count = 0;
    $vector_attempted = FALSE;
    foreach ($operations as $operation) {
      if (!empty($operation['degraded_reason']) && is_string($operation['degraded_reason'])) {
        $degraded_reason = $operation['degraded_reason'];
      }
      $vector_attempted = $vector_attempted || !empty($operation['vector_attempted']);
      foreach (($operation['source_classes'] ?? []) as $source_class) {
        if (is_string($source_class) && $source_class !== '') {
          $operation_source_classes[$source_class] = TRUE;
        }
      }
      $operation_lexical_result_count += (int) ($operation['lexical_result_count'] ?? 0);
      $operation_vector_result_count += (int) ($operation['vector_result_count'] ?? 0);
    }

    $vector_enabled_effective = (bool) ($this->configFactory->get('ilas_site_assistant.settings')->get('vector_search.enabled') ?? FALSE);
    $effective_vector_result_count = !empty($operations) ? $operation_vector_result_count : $vector_result_count;
    $effective_lexical_result_count = !empty($operations) ? $operation_lexical_result_count : $lexical_result_count;
    $vector_status = 'disabled';
    if ($degraded_reason !== NULL) {
      $vector_status = 'degraded';
    }
    elseif ($effective_vector_result_count > 0) {
      $vector_status = 'used';
    }
    elseif ($vector_attempted) {
      $vector_status = 'attempted_without_results';
    }
    elseif ($vector_enabled_effective) {
      $vector_status = 'enabled_not_needed';
    }

    // Aggregate vector + embedding identity, indexes, and top scores from
    // the per-service retrieval operations so the response contract can
    // *prove* which provider/model/index was queried.
    $vector_provider = NULL;
    $embedding_provider = NULL;
    $embedding_model = NULL;
    $expected_dimensions = NULL;
    $indexes_considered = [];
    $indexes_queried = [];
    $vector_top_scores = [];
    foreach ($operations as $operation) {
      if (!empty($operation['vector_provider']) && $vector_provider === NULL) {
        $vector_provider = (string) $operation['vector_provider'];
      }
      if (!empty($operation['embedding_provider']) && $embedding_provider === NULL) {
        $embedding_provider = (string) $operation['embedding_provider'];
      }
      if (!empty($operation['embedding_model']) && $embedding_model === NULL) {
        $embedding_model = (string) $operation['embedding_model'];
      }
      if (!empty($operation['expected_dimensions']) && $expected_dimensions === NULL) {
        $expected_dimensions = (int) $operation['expected_dimensions'];
      }
      if (!empty($operation['vector_index_id']) && is_string($operation['vector_index_id'])) {
        $indexes_considered[$operation['vector_index_id']] = TRUE;
        if (!empty($operation['vector_attempted'])) {
          $indexes_queried[$operation['vector_index_id']] = TRUE;
        }
      }
      if (!empty($operation['vector_top_scores']) && is_array($operation['vector_top_scores'])) {
        foreach ($operation['vector_top_scores'] as $score) {
          if (is_numeric($score)) {
            $vector_top_scores[] = (float) $score;
          }
        }
      }
    }
    rsort($vector_top_scores, SORT_NUMERIC);
    $vector_top_scores = array_slice($vector_top_scores, 0, 5);

    // Fall back to static identity when no operation telemetry is present
    // (e.g., synthesized responses, suggestion endpoints).
    if ($vector_provider === NULL && $this->faqIndex && method_exists($this->faqIndex, 'getVectorTelemetryIdentity')) {
      $identity = $this->faqIndex->getVectorTelemetryIdentity();
      $vector_provider = $vector_provider ?? ($identity['vector_provider'] ?? NULL);
      $embedding_provider = $embedding_provider ?? ($identity['embedding_provider'] ?? NULL);
      $embedding_model = $embedding_model ?? ($identity['embedding_model'] ?? NULL);
      $expected_dimensions = $expected_dimensions ?? ($identity['expected_dimensions'] ?? NULL);
      if (!empty($identity['vector_index_id'])) {
        $indexes_considered[$identity['vector_index_id']] = TRUE;
      }
    }
    if ($this->resourceFinder && method_exists($this->resourceFinder, 'getVectorTelemetryIdentity')) {
      $identity = $this->resourceFinder->getVectorTelemetryIdentity();
      if (!empty($identity['vector_index_id'])) {
        $indexes_considered[$identity['vector_index_id']] = TRUE;
      }
    }

    $grounding_sources = $this->buildGroundingSourceSummaries($response);

    $rerank_summary = $this->buildRerankSummary();

    return [
      'vector_enabled_effective' => $vector_enabled_effective,
      'vector_attempted' => $vector_attempted,
      'vector_status' => $vector_status,
      'vector_result_count' => $effective_vector_result_count,
      'lexical_result_count' => $effective_lexical_result_count,
      'merged_result_count' => count($results),
      'final_grounded_result_count' => count($grounding_sources),
      'vector_provider' => $vector_provider,
      'embedding_provider' => $embedding_provider,
      'embedding_model' => $embedding_model,
      'expected_dimensions' => $expected_dimensions,
      'indexes_considered' => array_values(array_keys($indexes_considered)),
      'indexes_queried' => array_values(array_keys($indexes_queried)),
      'vector_top_scores' => $vector_top_scores,
      'rerank' => $rerank_summary,
      'source_classes' => array_values(array_unique(array_merge(
        array_keys($source_classes),
        array_keys($operation_source_classes),
      ))),
      'degraded_reason' => $degraded_reason,
      'retrieval_operations' => array_slice($operations, 0, 6),
      'retrieval_artifacts' => $this->buildRetrievalArtifactSummaries($results),
      'grounding_sources' => $grounding_sources,
    ];
  }

  /**
   * Builds the rerank section of the retrieval contract.
   *
   * Always emits provider/model identity from VoyageReranker config; sets
   * `used` based on the most recent rerank attempt for this request.
   *
   * @return array<string, mixed>
   */

  /**
   * Builds the secret-free retrieval contract attached to every response.
   *
   * Includes proof-of-stack identity (vector_provider, embedding_provider,
   * embedding_model), counts, top scores, and rerank summary. Excludes
   * raw operation telemetry, query hashes, and per-turn artifacts which
   * remain under `_debug.retrieval_trace`.
   *
   * @param array<string, mixed> $trace
   *   The output of collectRetrievalTraceMetadata().
   *
   * @return array<string, mixed>
   */
  protected function buildPublicRetrievalContract(array $trace): array {
    return [
      'vector_enabled_effective' => (bool) ($trace['vector_enabled_effective'] ?? FALSE),
      'vector_attempted' => (bool) ($trace['vector_attempted'] ?? FALSE),
      'vector_status' => (string) ($trace['vector_status'] ?? 'disabled'),
      'lexical_result_count' => (int) ($trace['lexical_result_count'] ?? 0),
      'vector_result_count' => (int) ($trace['vector_result_count'] ?? 0),
      'merged_result_count' => (int) ($trace['merged_result_count'] ?? 0),
      'final_grounded_result_count' => (int) ($trace['final_grounded_result_count'] ?? 0),
      'vector_provider' => $trace['vector_provider'] ?? NULL,
      'embedding_provider' => $trace['embedding_provider'] ?? NULL,
      'embedding_model' => $trace['embedding_model'] ?? NULL,
      'expected_dimensions' => $trace['expected_dimensions'] ?? NULL,
      'indexes_considered' => array_values($trace['indexes_considered'] ?? []),
      'indexes_queried' => array_values($trace['indexes_queried'] ?? []),
      'vector_top_scores' => array_values($trace['vector_top_scores'] ?? []),
      'source_classes' => array_values($trace['source_classes'] ?? []),
      'rerank' => $trace['rerank'] ?? [
        'used' => FALSE,
        'attempted' => FALSE,
        'provider' => 'voyage',
        'model' => NULL,
        'input_count' => 0,
        'output_count' => 0,
      ],
    ];
  }

  /**
   *
   */
  protected function buildRerankSummary(): array {
    $summary = [
      'used' => FALSE,
      'attempted' => FALSE,
      'provider' => 'voyage',
      'model' => NULL,
      'input_count' => 0,
      'output_count' => 0,
      'order_changed' => FALSE,
      'fallback_reason' => NULL,
      'latency_ms' => NULL,
      'enabled' => FALSE,
    ];

    if ($this->voyageReranker && method_exists($this->voyageReranker, 'getRuntimeSummary')) {
      $runtime = $this->voyageReranker->getRuntimeSummary();
      $summary['enabled'] = (bool) ($runtime['enabled'] ?? FALSE);
      $summary['model'] = $runtime['rerank_model'] ?? NULL;
    }

    $meta = $this->lastRerankMeta;
    if (is_array($meta)) {
      $summary['attempted'] = (bool) ($meta['attempted'] ?? FALSE);
      $summary['used'] = (bool) ($meta['applied'] ?? FALSE);
      $summary['model'] = $meta['model'] ?? $summary['model'];
      $summary['input_count'] = (int) ($meta['input_count'] ?? 0);
      // Output count = number of items the reranker actually returned to
      // the controller (input minus any malformed entries, plus any
      // overflow appended). When applied, this matches the post-rerank
      // result list size up to max_candidates.
      $summary['output_count'] = $summary['used'] ? $summary['input_count'] : 0;
      $summary['order_changed'] = (bool) ($meta['order_changed'] ?? FALSE);
      $summary['fallback_reason'] = $meta['fallback_reason'] ?? NULL;
      $summary['latency_ms'] = $meta['latency_ms'] ?? NULL;
    }

    return $summary;
  }

  /**
   * Returns quick suggestions.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with suggestions or a throttled error body.
   */
  public function suggest(Request $request) {
    $request_id = $this->resolveCorrelationId($request);
    $this->primePerformanceMonitoring($request, PerformanceMonitor::ENDPOINT_SUGGEST);
    $query = RequestInput::string($request->query, 'q');
    $type = RequestInput::string($request->query, 'type', 'all');
    $faq_retrieval_unavailable = FALSE;
    $cache_meta = new CacheableMetadata();
    $cache_meta->setCacheContexts(['url.query_args:q', 'url.query_args:type']);
    $cache_meta->setCacheTags(['node_list']);

    try {
      $suggestions = [];

      if (strlen($query) >= 2) {
        if ($this->readEndpointGuard) {
          $decision = $this->readEndpointGuard->evaluate($request, 'suggest');
          if (!$decision['allowed']) {
            return $this->suggestRateLimitResponse($request, $request_id, (int) ($decision['retry_after'] ?? 60));
          }
        }

        $query = $this->sanitizeInput($query);

        if ($type === 'all' || $type === 'topics') {
          $topics = $this->intentRouter->suggestTopics($query);
          foreach ($topics as $topic) {
            $suggestions[] = [
              'type' => 'topic',
              'label' => $topic['name'],
              'id' => $topic['id'],
            ];
          }
        }

        if ($type === 'all' || $type === 'faq') {
          try {
            $faqs = $this->faqIndex->search($query, 3);
            foreach ($faqs as $faq) {
              $suggestions[] = [
                'type' => 'faq',
                'label' => $faq['question'],
                'id' => $faq['id'],
              ];
            }
          }
          catch (RetrievalDependencyUnavailableException $e) {
            if ($e->getService() !== 'faq') {
              throw $e;
            }

            $faq_retrieval_unavailable = TRUE;
            $this->logger->warning(
              '[@request_id] suggest endpoint suppressed FAQ suggestions due to retrieval dependency loss: reason=@reason_code service=@service dependency=@dependency_key failure=@failure_code',
              $this->buildRetrievalUnavailableLogContext($e, $request_id),
            );
          }
        }
      }

      $response_body = [
        'suggestions' => array_slice($suggestions, 0, 6),
      ];

      $response = new CacheableJsonResponse($response_body, 200, self::SECURITY_HEADERS);
      $cache_meta->setCacheMaxAge(300);
      $response->addCacheableDependency($cache_meta);
      return $this->monitoredCacheableResponse(
        $request,
        PerformanceMonitor::ENDPOINT_SUGGEST,
        $response,
        TRUE,
        strlen($query) < 2
          ? 'suggest.short_query_empty'
          : ($faq_retrieval_unavailable ? 'suggest.partial_faq_unavailable' : 'suggest.success'),
        FALSE,
        $faq_retrieval_unavailable,
      );
    }
    catch (\Throwable $e) {
      // Deterministic fallback: read endpoint should degrade to an empty set.
      $this->logger->error('[@request_id] suggest endpoint fallback due to @class: @error_signature', [
        '@request_id' => $request_id,
      ] + $this->buildExceptionContext($e));
      $response = new CacheableJsonResponse([
        'suggestions' => [],
      ], 200, self::SECURITY_HEADERS);
      $cache_meta->setCacheMaxAge(60);
      $response->addCacheableDependency($cache_meta);
      return $this->monitoredCacheableResponse(
        $request,
        PerformanceMonitor::ENDPOINT_SUGGEST,
        $response,
        FALSE,
        'suggest.degraded_empty',
        FALSE,
        TRUE,
      );
    }
  }

  /**
   * Returns FAQ data.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with FAQ data or a throttled error body.
   */
  public function faq(Request $request) {
    $request_id = $this->resolveCorrelationId($request);
    $this->primePerformanceMonitoring($request, PerformanceMonitor::ENDPOINT_FAQ);
    $query = RequestInput::string($request->query, 'q');
    $id = RequestInput::stringOrNull($request->query, 'id');
    $faq_mode = $this->determineFaqReadMode($id, $query);

    $cache_meta = new CacheableMetadata();
    $cache_meta->setCacheContexts(['url.query_args:q', 'url.query_args:id']);
    $cache_meta->setCacheTags(['node_list', 'config:ilas_site_assistant.settings']);

    try {
      if ($this->readEndpointGuard) {
        $decision = $this->readEndpointGuard->evaluate($request, 'faq');
        if (!$decision['allowed']) {
          return $this->faqRateLimitResponse($request, $faq_mode, $request_id, (int) ($decision['retry_after'] ?? 60));
        }
      }

      if ($id) {
        $faq = $this->faqIndex->getById($id);
        if ($faq) {
          $response = new CacheableJsonResponse(
            ['faq' => $this->filterFaqForPublicApi($faq, self::FAQ_ID_PUBLIC_FIELDS)],
            200,
            self::SECURITY_HEADERS,
          );
          $cache_meta->setCacheMaxAge(300);
          $response->addCacheableDependency($cache_meta);
          return $this->monitoredCacheableResponse(
            $request,
            PerformanceMonitor::ENDPOINT_FAQ,
            $response,
            TRUE,
            'faq.id_success',
          );
        }
        $response = new CacheableJsonResponse(['error' => 'FAQ not found'], 404, self::SECURITY_HEADERS);
        $cache_meta->setCacheMaxAge(300);
        $response->addCacheableDependency($cache_meta);
        return $this->monitoredCacheableResponse(
          $request,
          PerformanceMonitor::ENDPOINT_FAQ,
          $response,
          FALSE,
          'faq.id_not_found',
        );
      }

      if (strlen($query) >= 2) {
        $query = $this->sanitizeInput($query);
        $results = $this->faqIndex->search($query, 5);
        $filtered = array_map(
          fn(array $item) => $this->filterFaqForPublicApi($item, self::FAQ_SEARCH_PUBLIC_FIELDS),
          $results,
        );
        $response = new CacheableJsonResponse([
          'results' => $filtered,
          'count' => count($results),
        ], 200, self::SECURITY_HEADERS);
        $cache_meta->setCacheMaxAge(300);
        $response->addCacheableDependency($cache_meta);
        return $this->monitoredCacheableResponse(
          $request,
          PerformanceMonitor::ENDPOINT_FAQ,
          $response,
          TRUE,
          'faq.search_success',
        );
      }

      $categories = $this->filterFaqCategoriesForPublicApi($this->faqIndex->getCategories());
      $response = new CacheableJsonResponse(['categories' => $categories], 200, self::SECURITY_HEADERS);
      $cache_meta->setCacheMaxAge(300);
      $response->addCacheableDependency($cache_meta);
      return $this->monitoredCacheableResponse(
        $request,
        PerformanceMonitor::ENDPOINT_FAQ,
        $response,
        TRUE,
        'faq.categories_success',
      );
    }
    catch (RetrievalDependencyUnavailableException $e) {
      $this->logger->warning(
        '[@request_id] faq endpoint unavailable due to retrieval dependency loss: reason=@reason_code service=@service dependency=@dependency_key failure=@failure_code',
        $this->buildRetrievalUnavailableLogContext($e, $request_id),
      );

      return $this->monitoredJsonResponse(
        $request,
        PerformanceMonitor::ENDPOINT_FAQ,
        $this->buildFaqUnavailableBody($faq_mode, $request_id),
        503,
        [],
        $request_id,
        FALSE,
        'faq.unavailable',
        FALSE,
        TRUE,
      );
    }
    catch (\Throwable $e) {
      // Deterministic fallback for FAQ read path failures.
      $this->logger->error('[@request_id] faq endpoint fallback due to @class: @error_signature', [
        '@request_id' => $request_id,
      ] + $this->buildExceptionContext($e));

      if ($id) {
        $response = new CacheableJsonResponse(['error' => 'FAQ not found'], 404, self::SECURITY_HEADERS);
        $cache_meta->setCacheMaxAge(60);
        $response->addCacheableDependency($cache_meta);
        return $this->monitoredCacheableResponse(
          $request,
          PerformanceMonitor::ENDPOINT_FAQ,
          $response,
          FALSE,
          'faq.degraded_id_not_found',
          FALSE,
          TRUE,
        );
      }

      if (strlen($query) >= 2) {
        $response = new CacheableJsonResponse([
          'results' => [],
          'count' => 0,
        ], 200, self::SECURITY_HEADERS);
        $cache_meta->setCacheMaxAge(60);
        $response->addCacheableDependency($cache_meta);
        return $this->monitoredCacheableResponse(
          $request,
          PerformanceMonitor::ENDPOINT_FAQ,
          $response,
          FALSE,
          'faq.degraded_empty_results',
          FALSE,
          TRUE,
        );
      }

      $response = new CacheableJsonResponse(['categories' => []], 200, self::SECURITY_HEADERS);
      $cache_meta->setCacheMaxAge(60);
      $response->addCacheableDependency($cache_meta);
      return $this->monitoredCacheableResponse(
        $request,
        PerformanceMonitor::ENDPOINT_FAQ,
        $response,
        FALSE,
        'faq.degraded_categories',
        FALSE,
        TRUE,
      );
    }
  }

  /**
   * Strips internal fields from a FAQ result for public serialization.
   */
  private function filterFaqForPublicApi(array $item, array $allowed_fields): array {
    return array_intersect_key($item, array_flip($allowed_fields));
  }

  /**
   * Strips internal fields from FAQ category browse results.
   */
  private function filterFaqCategoriesForPublicApi(array $categories): array {
    $allowed_fields = array_flip(self::FAQ_CATEGORY_PUBLIC_FIELDS);

    return array_values(array_map(static function (array $item) use ($allowed_fields): array {
      $filtered = array_intersect_key($item, $allowed_fields);
      if (array_key_exists('count', $filtered)) {
        $filtered['count'] = (int) $filtered['count'];
      }
      return $filtered;
    }, array_values(array_filter($categories, 'is_array'))));
  }

  /**
   * Returns the read mode for the FAQ endpoint.
   */
  private function determineFaqReadMode(mixed $id, string $query): string {
    if ($id !== NULL && $id !== '') {
      return 'id';
    }

    if (strlen($query) >= 2) {
      return 'query';
    }

    return 'categories';
  }

  /**
   * Builds the suggest rate-limit response.
   */
  private function suggestRateLimitResponse(Request $request, string $request_id, int $retry_after): JsonResponse {
    return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_SUGGEST, [
      'suggestions' => [],
      'error' => 'Too many suggestion requests. Please wait a moment before trying again.',
      'type' => 'rate_limit',
      'request_id' => $request_id,
    ], 429, [
      'Retry-After' => (string) $retry_after,
    ], $request_id, FALSE, 'suggest.rate_limit', TRUE);
  }

  /**
   * Builds the FAQ rate-limit response for the active mode.
   */
  private function faqRateLimitResponse(Request $request, string $mode, string $request_id, int $retry_after): JsonResponse {
    $response = [
      'error' => 'Too many FAQ requests. Please wait a moment before trying again.',
      'type' => 'rate_limit',
      'request_id' => $request_id,
    ];

    switch ($mode) {
      case 'id':
        $response['faq'] = NULL;
        break;

      case 'query':
        $response['results'] = [];
        $response['count'] = 0;
        break;

      default:
        $response['categories'] = [];
        break;
    }

    return $this->monitoredJsonResponse($request, PerformanceMonitor::ENDPOINT_FAQ, $response, 429, [
      'Retry-After' => (string) $retry_after,
    ], $request_id, FALSE, 'faq.rate_limit', TRUE);
  }

  /**
   * Processes an intent and returns a response.
   *
   * @param array $intent
   *   The detected intent.
   * @param string $message
   *   The user's message.
   * @param array $context
   *   Conversation context.
   * @param string $request_id
   *   Per-request correlation UUID for structured logging.
   *
   * @return array
   *   Response data.
   */
  protected function processIntent(array $intent, string $message, array $context, string $request_id = '', array $server_history = [], array $conversation_context_summary = []) {
    $config = $this->configFactory->get('ilas_site_assistant.settings');
    $canonical_urls = ilas_site_assistant_get_canonical_urls();

    // Use the shared ResponseBuilder for the canonical response skeleton.
    $builder = new ResponseBuilder($canonical_urls, $this->topIntentsPack);
    $contract = $builder->buildFromIntent($intent, $message);

    // Normalize intent type for enrichment logic.
    $intent_type = ResponseBuilder::normalizeIntentType($intent['type'] ?? 'unknown');

    // Build the API response from the contract, enriching with service data.
    $response = [
      'type' => $contract['type'],
      'message' => $contract['answer_text'],
      'response_mode' => $contract['response_mode'],
      'primary_action' => $contract['primary_action'],
      'secondary_actions' => $contract['secondary_actions'],
      'reason_code' => $contract['reason_code'],
    ];

    // Set legacy url field from primary_action for backwards compat.
    if (!empty($contract['primary_action']['url'])) {
      $response['url'] = $contract['primary_action']['url'];
    }

    // Enrich response based on intent type (FAQ results, resources, etc.).
    switch ($intent_type) {
      case 'navigation':
        $page_key = (string) ($intent['page_key'] ?? '');
        $is_hotline_hours_request = (bool) preg_match('/\b(hours?\s*(can|do)\s*i\s*call|linea\s*de\s*ayuda|legal\s*advice\s*line|hotline)\b/u', mb_strtolower($message));

        if ($page_key === 'offices') {
          $contact_reply = $this->contactReply('offices', $intent, $message, $canonical_urls);
          if ($contact_reply !== NULL) {
            $response = array_merge($response, $contact_reply);
            break;
          }
          // Guard against office over-routing: hotline-hours requests should
          // resolve to hotline guidance, not office navigation.
          if ($is_hotline_hours_request) {
            $response['type'] = 'navigation';
            $response['response_mode'] = 'navigate';
            $response['message'] = $this->t('Our Legal Advice Line can help. Phone intakes are Monday-Wednesday, 10:00 a.m.-1:30 p.m. Mountain (9:00 a.m.-12:30 p.m. Pacific).');
            $response['primary_action'] = [
              'label' => $this->t('Contact Hotline'),
              'url' => $canonical_urls['hotline'],
            ];
            $response['secondary_actions'] = [
              [
                'label' => $this->t('Call (208) 746-7541'),
                'url' => 'tel:208-746-7541',
              ],
              [
                'label' => $this->t('Apply for Help'),
                'url' => $canonical_urls['apply'],
              ],
            ];
            $response['reason_code'] = 'hotline_hours_requested';
            break;
          }

          // Office detail requests should return office-specific data.
          $resolver = $this->assistantFlowRunner->getOfficeLocationResolver();
          $office = $this->resolveOfficeFromMessageOrHistory($message, $server_history, $resolver);
          $office_in_message = $resolver->resolve($message) !== NULL;
          if ($office && ($office_in_message || $this->isOfficeDetailRequest($message))) {
            $response['type'] = 'office_location';
            $response['response_mode'] = 'navigate';
            $response['message'] = $this->buildOfficeDetailMessage($office);
            $response['office'] = [
              'name' => $office['name'],
              'address' => $office['address'],
              'phone' => $office['phone'],
              'hours' => $office['hours'] ?? $this->t('Hours may vary. Please call to confirm current office hours.'),
            ];
            $response['url'] = $office['url'];
            $response['primary_action'] = [
              'label' => $this->t('@name Office Details', ['@name' => $office['name']]),
              'url' => $office['url'],
            ];
            $response['secondary_actions'] = [
              [
                'label' => $this->t('Call @phone', ['@phone' => $office['phone']]),
                'url' => 'tel:' . preg_replace('/[^\d]/', '', $office['phone']),
              ],
              [
                'label' => $this->t('All Offices'),
                'url' => $canonical_urls['offices'],
              ],
            ];
            $response['reason_code'] = 'office_detail_requested';
          }

          if (($response['type'] ?? '') === 'navigation') {
            $response['message'] = $this->t('Find an office near you for legal help. If you are not sure where to start, you can also Apply for Help or call our Legal Advice Line.');
            $response['secondary_actions'] = [
              [
                'label' => $this->t('Apply for Help'),
                'url' => $canonical_urls['apply'],
              ],
              [
                'label' => $this->t('Call Legal Advice Line'),
                'url' => $canonical_urls['hotline'],
              ],
            ];
            $response['caveat'] = $this->t('Information is general, not legal advice.');
          }
        }
        break;

      case 'faq':
        if (!$config->get('enable_faq')) {
          $response['type'] = 'navigation';
          $response['message'] = $this->t('You can find frequently asked questions on our FAQ page.');
          break;
        }
        $results = $this->searchFaqOnce($message, 3);
        $response['fallback_url'] = $canonical_urls['faq'];

        // FAQ-miss → grounded retrieval fallthrough.
        // When the curated FAQ index has no match, attempt the resource index
        // so high-confidence informational queries are answered with citations
        // rather than an immediate refusal. We promote to type=resources ONLY
        // if at least one result is groundable: it must carry a non-empty URL
        // AND a source_class that the retrieval contract has approved
        // (resource_lexical / resource_vector). Otherwise the original empty
        // FAQ shape is preserved and the post-pipeline grounding-refusal gate
        // flips the response to clarify_no_grounding.
        $fallthrough_enabled = $config->get('enable_faq_resource_fallthrough');
        $fallthrough_enabled = $fallthrough_enabled === NULL ? TRUE : (bool) $fallthrough_enabled;
        if (count($results) === 0 && $fallthrough_enabled && $config->get('enable_resources')) {
          $fallthrough_results = $this->resourceFinder->findResources($message, 3);
          $approved_source_classes = (array) ($config->get('retrieval_contract.approved_source_classes')
            ?? ['faq_lexical', 'faq_vector', 'resource_lexical', 'resource_vector']);
          $has_groundable_result = FALSE;
          foreach ($fallthrough_results as $result) {
            if (!is_array($result)) {
              continue;
            }
            $url = $result['url'] ?? $result['source_url'] ?? NULL;
            $source_class = $result['source_class'] ?? NULL;
            if (
              is_string($url) && trim($url) !== ''
              && is_string($source_class)
              && in_array($source_class, $approved_source_classes, TRUE)
            ) {
              $has_groundable_result = TRUE;
              break;
            }
          }
          if ($has_groundable_result) {
            $response['type'] = 'resources';
            $response['results'] = $fallthrough_results;
            $response['message'] = $this->t('Here is general information that may help. This is not legal advice.');
            $response['caveat'] = $this->t('Information is general, not legal advice.');
            $response['decision_reason'] = 'faq_miss_resource_fallthrough';
            $response['reason_code'] = 'faq_miss_resource_fallthrough';
            $apply_url = $canonical_urls['apply'] ?? '/apply-for-help';
            $secondary = $response['secondary_actions'] ?? [];
            $secondary[] = [
              'label' => $this->t('Apply for help'),
              'url' => $apply_url,
              'type' => 'apply',
            ];
            $response['secondary_actions'] = $secondary;
            $this->analyticsLogger->log('faq_fallthrough', $request_id ?: '');
            $this->logger->info('[@request_id] FAQ miss → resource fallthrough served (@count results)', [
              '@request_id' => $request_id,
              '@count' => count($fallthrough_results),
            ]);
            break;
          }
        }

        $response['results'] = $results;
        $response['message'] = count($results) > 0
          ? $this->t('I found some FAQs that might help:')
          : $this->t('I couldn\'t find a matching FAQ. Try our FAQ page or contact us for help.');
        break;

      case 'forms_inventory':
        $response['type'] = 'forms_inventory';
        $response['response_mode'] = 'clarify';
        $response['message'] = $this->t('We have forms and resources organized by legal topic. Choose a category:');
        $response['topic_suggestions'] = [
          [
            'label' => $this->t('Housing & Eviction'),
            'action' => 'forms_housing',
            'url' => $canonical_urls['service_areas']['housing'],
            'description' => $this->t('Eviction defense, tenant rights, housing assistance'),
          ],
          [
            'label' => $this->t('Family & Custody'),
            'action' => 'forms_family',
            'url' => $canonical_urls['service_areas']['family'],
            'description' => $this->t('Divorce, custody, child support, protection orders'),
          ],
          [
            'label' => $this->t('Consumer & Debt'),
            'action' => 'forms_consumer',
            'url' => $canonical_urls['service_areas']['consumer'],
            'description' => $this->t('Debt collection, bankruptcy, scams, identity theft'),
          ],
          [
            'label' => $this->t('Seniors & Guardianship'),
            'action' => 'forms_seniors',
            'url' => $canonical_urls['service_areas']['seniors'],
            'description' => $this->t('Guardianship, elder abuse, estate planning, nursing home'),
          ],
          [
            'label' => $this->t('Health & Benefits'),
            'action' => 'forms_benefits',
            'url' => $canonical_urls['service_areas']['health'],
            'description' => $this->t('Medicaid, SNAP, SSI/SSDI, disability benefits'),
          ],
          [
            'label' => $this->t('Safety & Protection Orders'),
            'action' => 'forms_safety',
            'url' => $canonical_urls['service_areas']['family'],
            'description' => $this->t('Protection orders, domestic violence resources'),
          ],
        ];
        $response['primary_action'] = [
          'label' => $this->t('Browse All Forms'),
          'url' => $canonical_urls['forms'],
        ];
        // Plain-text fallback if chip rendering fails on the frontend.
        $response['text_fallback'] = $this->t("Choose a category: Housing & Eviction, Family & Custody, Consumer & Debt, Seniors & Guardianship, Health & Benefits, or Safety & Protection Orders. You can also browse all forms at @url.", [
          '@url' => $canonical_urls['forms'],
        ]);
        $this->logger->info('[@request_id] Forms inventory request served', [
          '@request_id' => $request_id,
        ]);
        break;

      case 'guides_inventory':
        $response['type'] = 'guides_inventory';
        $response['response_mode'] = 'clarify';
        $response['message'] = $this->t('We have self-help guides organized by legal topic. Choose a category:');
        $response['topic_suggestions'] = [
          [
            'label' => $this->t('Housing & Eviction'),
            'action' => 'guides_housing',
            'url' => $canonical_urls['service_areas']['housing'],
            'description' => $this->t('Eviction defense, tenant rights, housing assistance'),
          ],
          [
            'label' => $this->t('Family & Custody'),
            'action' => 'guides_family',
            'url' => $canonical_urls['service_areas']['family'],
            'description' => $this->t('Divorce, custody, child support, protection orders'),
          ],
          [
            'label' => $this->t('Consumer & Debt'),
            'action' => 'guides_consumer',
            'url' => $canonical_urls['service_areas']['consumer'],
            'description' => $this->t('Debt collection, bankruptcy, scams, identity theft'),
          ],
          [
            'label' => $this->t('Seniors & Guardianship'),
            'action' => 'guides_seniors',
            'url' => $canonical_urls['service_areas']['seniors'],
            'description' => $this->t('Guardianship, elder abuse, estate planning, nursing home'),
          ],
          [
            'label' => $this->t('Health & Benefits'),
            'action' => 'guides_benefits',
            'url' => $canonical_urls['service_areas']['health'],
            'description' => $this->t('Medicaid, SNAP, SSI/SSDI, disability benefits'),
          ],
          [
            'label' => $this->t('Employment & Safety'),
            'action' => 'guides_employment',
            'url' => $canonical_urls['service_areas']['civil_rights'],
            'description' => $this->t('Employment rights, workplace safety, discrimination'),
          ],
        ];
        $response['primary_action'] = [
          'label' => $this->t('Browse All Guides'),
          'url' => $canonical_urls['guides'],
        ];
        // Plain-text fallback if chip rendering fails on the frontend.
        $response['text_fallback'] = $this->t("Choose a category: Housing & Eviction, Family & Custody, Consumer & Debt, Seniors & Guardianship, Health & Benefits, or Employment & Safety. You can also browse all guides at @url.", [
          '@url' => $canonical_urls['guides'],
        ]);
        $this->logger->info('[@request_id] Guides inventory request served', [
          '@request_id' => $request_id,
        ]);
        break;

      case 'selection_branch':
        $selection = is_array($intent['selection'] ?? NULL) ? $intent['selection'] : NULL;
        if ($selection !== NULL) {
          $response = $this->buildSelectionBranchResponse($selection, $canonical_urls, $builder);
        }
        break;

      case 'selection_recovery':
        $selection = is_array($intent['selection'] ?? NULL) ? $intent['selection'] : NULL;
        if ($selection !== NULL) {
          $resource_kind = (string) ($selection['resource_kind'] ?? 'forms');
          $selection_query = trim((string) ($selection['query_label'] ?? $selection['label'] ?? ''));
          $response = $this->buildFinderResponse($resource_kind, $selection_query, $intent, $request_id, $canonical_urls, $config, FALSE);
        }
        break;

      case 'services_inventory':
        $response['type'] = 'services_inventory';
        $response['response_mode'] = 'navigate';
        $response['message'] = $this->t('Idaho Legal Aid Services provides free civil legal help in these areas:');
        $response['topic_suggestions'] = [
          [
            'label' => $this->t('Housing'),
            'action' => 'topic_housing',
            'url' => $canonical_urls['service_areas']['housing'],
            'description' => $this->t('Eviction, landlord/tenant, foreclosure, mobile homes'),
          ],
          [
            'label' => $this->t('Family'),
            'action' => 'topic_family',
            'url' => $canonical_urls['service_areas']['family'],
            'description' => $this->t('Divorce, custody, child support, protection orders, adoption'),
          ],
          [
            'label' => $this->t('Consumer'),
            'action' => 'topic_consumer',
            'url' => $canonical_urls['service_areas']['consumer'],
            'description' => $this->t('Debt collection, bankruptcy, scams, identity theft, garnishment'),
          ],
          [
            'label' => $this->t('Seniors'),
            'action' => 'topic_seniors',
            'url' => $canonical_urls['service_areas']['seniors'],
            'description' => $this->t('Guardianship, elder abuse, estate planning, probate'),
          ],
          [
            'label' => $this->t('Health & Benefits'),
            'action' => 'topic_health',
            'url' => $canonical_urls['service_areas']['health'],
            'description' => $this->t('Medicaid, SNAP, SSI/SSDI, disability, insurance'),
          ],
          [
            'label' => $this->t('Civil Rights'),
            'action' => 'topic_civil_rights',
            'url' => $canonical_urls['service_areas']['civil_rights'],
            'description' => $this->t('Discrimination, employment rights, voting rights'),
          ],
        ];
        $response['primary_action'] = [
          'label' => $this->t('Apply for Help'),
          'url' => $canonical_urls['apply'],
        ];
        $response['text_fallback'] = $this->t('Choose a service area: Housing, Family, Consumer, Seniors, Health & Benefits, or Civil Rights. You can also apply for help at @url.', [
          '@url' => $canonical_urls['apply'],
        ]);
        $this->logger->info('[@request_id] Services inventory request served', [
          '@request_id' => $request_id,
        ]);
        break;

      case 'forms':
        $response = $this->buildFinderResponse('forms', (string) ($intent['topic'] ?? $message), $intent, $request_id, $canonical_urls, $config);
        break;

      case 'guides':
        $response = $this->buildFinderResponse('guides', (string) ($intent['topic'] ?? $message), $intent, $request_id, $canonical_urls, $config);
        break;

      case 'resources':
        if (!$config->get('enable_resources')) {
          $response['type'] = 'navigation';
          $response['message'] = $this->t('You can browse resources on our Resources page.');
          break;
        }
        $results = $this->resourceFinder->findResources($intent['topic'] ?? $message, 3);
        $response['results'] = $results;
        $response['fallback_url'] = $canonical_urls['resources'];
        $response['message'] = count($results) > 0
          ? $this->t('Here are some resources that might help:')
          : $this->t('I couldn\'t find matching resources. Browse our Resources page or contact us.');
        break;

      case 'topic':
        // Intent classification (including LLM-derived intents) can emit a
        // `topic` intent without a usable topic_id (Sentry PHP-2N/PHP-76).
        $topic_id = $intent['topic_id'] ?? NULL;
        $topic_info = is_numeric($topic_id)
          ? $this->intentRouter->getTopicInfo((int) $topic_id)
          : NULL;
        if ($topic_info) {
          $response['message'] = $this->t('Here\'s information about @topic:', ['@topic' => $topic_info['name']]);
          $response['topic'] = $topic_info;
          $response['service_area_url'] = $topic_info['service_area_url'] ?? NULL;
          if (!empty($topic_info['service_area_url'])) {
            $response['primary_action']['url'] = $topic_info['service_area_url'];
            $response['url'] = $topic_info['service_area_url'];
          }
        }
        else {
          $response['type'] = 'navigation';
          $response['message'] = $this->t('Browse our service areas to find information on your topic.');
        }
        break;

      case 'apply':
        $online_app_url = $canonical_urls['online_application'] ?? $canonical_urls['apply'];
        $response['type'] = 'apply_cta';
        $response['response_mode'] = 'navigate';
        $response['message'] = $this->t('Idaho Legal Aid Services offers three Apply for Help options. If this is urgent, call our Legal Advice Line while you apply.');
        $response['apply_methods'] = [
          [
            'method' => 'online',
            'heading' => $this->t('Apply online (fastest)'),
            'description' => $this->t('Start our secure online application (about 15 minutes).'),
            'cta_label' => $this->t('Start online application'),
            'cta_url' => $online_app_url,
            'secondary_label' => $this->t('Apply for Help page'),
            'secondary_url' => $canonical_urls['apply'],
            'icon' => 'laptop',
          ],
          [
            'method' => 'phone',
            'heading' => $this->t('Apply by phone'),
            'description' => $this->t('Call (208) 746-7541 Monday–Wednesday, 10:00 a.m.–1:30 p.m. Mountain (9:00 a.m.–12:30 p.m. Pacific). Phone intakes are closed Thursday/Friday.'),
            'cta_label' => $this->t('Call (208) 746-7541'),
            'cta_url' => 'tel:208-746-7541',
            'secondary_label' => $this->t('Legal Advice Line'),
            'secondary_url' => $canonical_urls['hotline'],
            'icon' => 'phone-alt',
          ],
          [
            'method' => 'in_person',
            'heading' => $this->t('Apply in person'),
            'description' => $this->t('Visit your local ILAS office between 8:30 a.m. and 4:30 p.m. (in-person intakes aren\'t available after 4:30).'),
            'cta_label' => $this->t('Find an office'),
            'cta_url' => $canonical_urls['offices'],
            'icon' => 'building',
          ],
        ];
        $response['followup'] = $this->t('If you tell me your city or county, I can point you to the nearest office.');
        $response['primary_action'] = [
          'label' => $this->t('Start online application'),
          'url' => $online_app_url,
        ];
        $response['url'] = $canonical_urls['apply'];
        break;

      case 'services':
        // Names the page link the widget draws (it read "Go to page").
        $response['cta'] = $this->t('Our Services');
        $response['message'] = $this->t('Idaho Legal Aid Services provides free civil legal help to eligible Idahoans in areas including housing, family safety, consumer issues, seniors, public benefits, and other civil legal issues. You can apply for help, call our Legal Advice Line, or browse our resources, forms, and FAQs.');
        $response['service_areas'] = [
          ['label' => $this->t('Housing'), 'url' => $canonical_urls['service_areas']['housing']],
          ['label' => $this->t('Family'), 'url' => $canonical_urls['service_areas']['family']],
          ['label' => $this->t('Seniors'), 'url' => $canonical_urls['service_areas']['seniors']],
          ['label' => $this->t('Health & Benefits'), 'url' => $canonical_urls['service_areas']['health']],
          ['label' => $this->t('Consumer'), 'url' => $canonical_urls['service_areas']['consumer']],
          ['label' => $this->t('Civil Rights'), 'url' => $canonical_urls['service_areas']['civil_rights']],
        ];
        break;

      case 'hotline':
        $contact_reply = $this->contactReply('hotline', $intent, $message, $canonical_urls);
        if ($contact_reply !== NULL) {
          $response = array_merge($response, $contact_reply);
          break;
        }
        $response['cta'] = $this->t('Contact Hotline');
        $response['message'] = $this->t('Our Legal Advice Line can help, and Spanish interpretation is available. Here\'s the information:');
        break;

      case 'donate':
        $response['cta'] = $this->t('Donate');
        $response['message'] = $this->t('Thank you for considering a donation! Here\'s how you can help:');
        break;

      case 'offices':
        $contact_reply = $this->contactReply('offices', $intent, $message, $canonical_urls);
        if ($contact_reply !== NULL) {
          $response = array_merge($response, $contact_reply);
          break;
        }
        $is_hotline_hours_request = (bool) preg_match('/\b(hours?\s*(can|do)\s*i\s*call|linea\s*de\s*ayuda|legal\s*advice\s*line|hotline|call\s*anytime|appointment)\b/u', mb_strtolower($message));
        if ($is_hotline_hours_request) {
          $response['type'] = 'navigation';
          $response['response_mode'] = 'navigate';
          $response['message'] = $this->t('Our Legal Advice Line can help. Phone intakes are Monday-Wednesday, 10:00 a.m.-1:30 p.m. Mountain (9:00 a.m.-12:30 p.m. Pacific).');
          $response['primary_action'] = [
            'label' => $this->t('Contact Hotline'),
            'url' => $canonical_urls['hotline'],
          ];
          $response['secondary_actions'] = [
            [
              'label' => $this->t('Call (208) 746-7541'),
              'url' => 'tel:208-746-7541',
            ],
            [
              'label' => $this->t('Apply for Help'),
              'url' => $canonical_urls['apply'],
            ],
          ];
          $response['reason_code'] = 'hotline_hours_requested';
          break;
        }

        $resolver = $this->assistantFlowRunner->getOfficeLocationResolver();
        $office = $this->resolveOfficeFromMessageOrHistory($message, $server_history, $resolver);
        $office_in_message = $resolver->resolve($message) !== NULL;
        if ($office && ($office_in_message || $this->isOfficeDetailRequest($message))) {
          $response['type'] = 'office_location';
          $response['response_mode'] = 'navigate';
          $response['message'] = $this->buildOfficeDetailMessage($office);
          $response['office'] = [
            'name' => $office['name'],
            'address' => $office['address'],
            'phone' => $office['phone'],
            'hours' => $office['hours'] ?? $this->t('Hours may vary. Please call to confirm current office hours.'),
          ];
          $response['url'] = $office['url'];
          $response['primary_action'] = [
            'label' => $this->t('@name Office Details', ['@name' => $office['name']]),
            'url' => $office['url'],
          ];
          $response['secondary_actions'] = [
            [
              'label' => $this->t('Call @phone', ['@phone' => $office['phone']]),
              'url' => 'tel:' . preg_replace('/[^\d]/', '', $office['phone']),
            ],
            [
              'label' => $this->t('All Offices'),
              'url' => $canonical_urls['offices'],
            ],
          ];
          $response['reason_code'] = 'office_detail_requested';
          break;
        }

        $response['cta'] = $this->t('Find Offices');
        $response['message'] = $this->t('Find an office near you for legal help. You can also Apply for Help or call our Legal Advice Line.');
        $response['secondary_actions'] = [
          [
            'label' => $this->t('Apply for Help'),
            'url' => $canonical_urls['apply'],
          ],
          [
            'label' => $this->t('Call Legal Advice Line'),
            'url' => $canonical_urls['hotline'],
          ],
        ];
        $response['caveat'] = $this->t('Information is general, not legal advice.');
        break;

      case 'feedback':
        $response['cta'] = $this->t('Give Feedback');
        if (self::looksFrustrated($message)) {
          // A complaint is not a neutral request for the feedback form:
          // acknowledge it and offer the human path alongside the form.
          $response['message'] = $this->t("Sorry this isn't helping you so far. We value your feedback, and you can also call our Legal Advice Line to speak with a person:");
          $response['secondary_actions'][] = [
            'label' => $this->t('Call Legal Advice Line'),
            'url' => $canonical_urls['hotline'],
          ];
        }
        else {
          $response['message'] = $this->t('We value your feedback:');
        }
        break;

      case 'risk_detector':
        $response['cta'] = $this->t('Take the Assessment');
        $response['message'] = $this->t('Our Legal Risk Detector can help identify potential legal issues you may be facing:');
        break;

      case 'greeting':
        $response['message'] = $this->t('Hi there! What can I help you find?');
        break;

      case 'thanks':
        break;

      case 'eligibility':
        // Wording approved by the site lead on 16 December 2026: the rule the
        // FAQ gives, and that the decision is made on applying. It says what
        // the old caveat said, so no caveat follows it.
        $response['message'] = $this->contactReplyBuilder()->eligibility()['message'];
        $response['links'] = [
          ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
          ['label' => $this->t('Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Our Services'), 'url' => $canonical_urls['services'], 'type' => 'services'],
        ];
        break;

      case 'service_area':
        $area = $intent['area'] ?? '';
        $area_label = ucfirst(str_replace('_', ' ', $area));

        // Detect a prior eviction context so the follow-up can name the
        // specific situation and offer concrete next steps instead of a
        // generic resource list.
        $is_housing_eviction_followup = ($area === 'housing')
          && self::isHousingEvictionFollowup($conversation_context_summary, $server_history, $message);

        // Follow-up detection: if user already visited this service area,
        // try to show deeper resources instead of repeating the same link.
        if ($config->get('enable_resources') && $this->isFollowUpInSameArea($intent, $server_history)) {
          $follow_up = $this->followUpSearch
            ? $this->followUpSearch->search(trim((ReplyMemory::topicOf($intent) ?: $area) . ' ' . $message), 6)
            : ['items' => $this->resourceFinder->findResources($area . ' ' . $message, 6), 'rerank_meta' => NULL];
          $resource_results = $follow_up['items'];
          if (!empty($resource_results)) {
            if ($follow_up['rerank_meta'] !== NULL) {
              $response['_follow_up_rerank_meta'] = $follow_up['rerank_meta'];
            }
            $response['type'] = 'resources';
            if ($is_housing_eviction_followup) {
              $response['message'] = $this->buildConversationContextAck($message, $server_history)
                . $this->t("For your eviction notice, don't miss any court deadlines. Gather the notice, your lease, payment records, and any communications from your landlord. Here are housing and eviction resources that may help:");
              $response['primary_action'] = [
                'label' => $this->t('Apply for Help'),
                'url' => $canonical_urls['apply'],
              ];
              // Apply for Help is the primary action above; it is not listed
              // a second time here.
              $response['secondary_actions'] = [
                ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline']],
              ];
              // The two lists above are not drawn; `links` is. Without it
              // this reply told the visitor not to miss a court deadline and
              // showed no way to apply or call.
              $response['links'] = [
                ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
                ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
              ];
            }
            elseif (preg_match('/\b(court|hearing|tomorrow|deadline|urgent|right away|immediately|asap)\b/i', $message)) {
              // Urgent follow-up in a known service area: acknowledge the
              // deadline and lead with direct help before the resource list.
              $response['message'] = $this->t("If your court date or deadline is coming up, don't wait — call our Legal Advice Line right away or apply for help now. Here are @area resources that may help:", ['@area' => $area_label]);
              // The message says call or apply now; these are the buttons
              // for it, in that order.
              $response['links'] = [
                ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
                ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
              ];
            }
            else {
              $response['message'] = $this->t('Here are @area resources that may help:', ['@area' => $area_label]);
            }
            $response['results'] = $resource_results;
            $response['disclaimer'] = $this->t('These are informational resources only. If you need legal advice, please apply for help or call our Legal Advice Line.');
            $response['fallback_url'] = $canonical_urls['service_areas'][$area] ?? $canonical_urls['services'];
            $response['fallback_label'] = $this->t('Browse @area resources', ['@area' => $area_label]);
            $this->logger->info('[@request_id] Follow-up detected in same area: @area, showing @count resources', [
              '@request_id' => $request_id,
              '@area' => $area,
              '@count' => count($resource_results),
            ]);
            break;
          }
          // No resource results — show actionable options instead of dead-end.
          $area_url = $canonical_urls['service_areas'][$area] ?? $canonical_urls['services'];
          if ($is_housing_eviction_followup) {
            $response['message'] = $this->buildConversationContextAck($message, $server_history)
              . $this->t("For your eviction notice, don't miss any court deadlines. Gather the notice, your lease, payment records, and any communications, and reach out for help right away. Here are options:");
          }
          else {
            $response['message'] = $this->t('I can help you find more @area resources. Here are some options:', ['@area' => $area_label]);
          }
          $response['links'] = [
            ['label' => $this->t('Browse @area Page', ['@area' => $area_label]), 'url' => $area_url, 'type' => 'services'],
            ['label' => $this->t('Find @area Forms', ['@area' => $area_label]), 'url' => $canonical_urls['forms'], 'type' => 'forms'],
            ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
            ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
          ];
          $this->logger->info('[@request_id] Follow-up detected in same area: @area, no resources found, showing options', [
            '@request_id' => $request_id,
            '@area' => $area,
          ]);
          break;
        }

        // First mention of this service area — show the service area page,
        // and always name a concrete next step in the visible message.
        $response['message'] = $this->t("Here's our @area legal help page: @hint You can apply for free legal help online or call our Legal Advice Line.", [
          '@area' => $area_label,
          '@hint' => $this->getServiceAreaContextHint($area),
        ]);
        $response['cta'] = $this->t('View @area Resources', ['@area' => $area_label]);
        $response['secondary_actions'] = [
          [
            'label' => $this->t('Apply for Help'),
            'url' => $canonical_urls['apply'],
          ],
          [
            'label' => $this->t('Call Legal Advice Line'),
            'url' => $canonical_urls['hotline'],
          ],
        ];
        $response['caveat'] = $this->t('This is general information, not legal advice.');
        break;

      case 'disambiguation':
        $options = $intent['options'] ?? [];
        $question = $intent['question'] ?? $this->t('What are you looking for?');
        $option_links = [];
        $legacy_value_alias_used = FALSE;
        foreach ($options as $option) {
          // Canonical key is 'intent'; 'value' is deprecated (IMP-REL-03).
          if (!isset($option['intent']) && isset($option['value'])) {
            $this->logger->warning('[@request_id] Deprecated: disambiguation option uses "value" key instead of canonical "intent". Source: @source', [
              '@request_id' => $request_id ?: 'n/a',
              '@source' => $intent['reason'] ?? 'unknown',
            ]);
            $legacy_value_alias_used = TRUE;
          }
          $opt_intent = $option['intent'] ?? $option['value'] ?? '';
          if ($opt_intent === '') {
            continue;
          }
          $opt_url = $builder->resolveIntentUrl($opt_intent);
          $option_links[] = [
            'label' => $option['label'] ?? $opt_intent,
            'action' => $opt_intent,
            'url' => $opt_url,
          ];
        }
        if ($legacy_value_alias_used) {
          $this->logger->warning('[@request_id] Legacy disambiguation option alias `value` consumed; canonical key is `intent`.', [
            '@request_id' => $request_id ?: 'n/a',
          ]);
          $this->analyticsLogger->log('disambiguation_legacy_value_alias', 'value_to_intent');
        }
        if (!empty($intent['competing_intents'])) {
          $best_intent = $intent['competing_intents'][0]['intent'] ?? '';
          $best_url = $builder->resolveIntentUrl($best_intent);
          if ($best_url) {
            $response['type'] = 'navigation';
            $response['url'] = $best_url;
            $response['primary_action'] = ['label' => 'Best Match', 'url' => $best_url];
          }
        }
        $response['message'] = $question;
        $response['options'] = $option_links;
        $response['topic_suggestions'] = $option_links;
        break;

      case 'crisis_follow_up':
        $response = array_merge($response, $this->safetyResponseTemplates->getFollowUp($intent['crisis']));
        break;

      case 'context_pages':
      case 'more_pages':
      case 'shown_page':
        $response = array_merge($response, $this->buildReplyReferenceResponse($intent, $canonical_urls));
        break;

      case 'ui_troubleshooting':
        // User is reporting that UI elements (chips, buttons, categories)
        // are not displaying. Provide text-based fallback links.
        $prev_type = '';
        if (!empty($server_history)) {
          $last = end($server_history);
          $prev_type = (string) ($last['response_type'] ?? '');
        }

        if ($prev_type === 'forms_inventory') {
          $response['message'] = $this->t("I'm sorry the categories aren't displaying correctly. Here are direct links to our form categories:");
          $response['links'] = [
            ['label' => $this->t('Housing & Eviction Forms'), 'url' => $canonical_urls['service_areas']['housing'], 'type' => 'forms'],
            ['label' => $this->t('Family & Custody Forms'), 'url' => $canonical_urls['service_areas']['family'], 'type' => 'forms'],
            ['label' => $this->t('Consumer & Debt Forms'), 'url' => $canonical_urls['service_areas']['consumer'], 'type' => 'forms'],
            ['label' => $this->t('Seniors & Guardianship Forms'), 'url' => $canonical_urls['service_areas']['seniors'], 'type' => 'forms'],
            ['label' => $this->t('Health & Benefits Forms'), 'url' => $canonical_urls['service_areas']['health'], 'type' => 'forms'],
            ['label' => $this->t('Browse All Forms'), 'url' => $canonical_urls['forms'], 'type' => 'forms'],
          ];
        }
        elseif ($prev_type === 'guides_inventory') {
          $response['message'] = $this->t("I'm sorry the categories aren't displaying correctly. Here are direct links to our guide categories:");
          $response['links'] = [
            ['label' => $this->t('Housing & Eviction Guides'), 'url' => $canonical_urls['service_areas']['housing'], 'type' => 'guides'],
            ['label' => $this->t('Family & Custody Guides'), 'url' => $canonical_urls['service_areas']['family'], 'type' => 'guides'],
            ['label' => $this->t('Consumer & Debt Guides'), 'url' => $canonical_urls['service_areas']['consumer'], 'type' => 'guides'],
            ['label' => $this->t('Browse All Guides'), 'url' => $canonical_urls['guides'], 'type' => 'guides'],
          ];
        }
        else {
          $response['message'] = $this->t("I'm sorry you're having trouble. Here are some ways I can help:");
          $response['links'] = [
            ['label' => $this->t('Browse Forms'), 'url' => $canonical_urls['forms'], 'type' => 'forms'],
            ['label' => $this->t('Browse Guides'), 'url' => $canonical_urls['guides'], 'type' => 'guides'],
            ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
            ['label' => $this->t('Call Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
          ];
        }
        $response['type'] = 'ui_troubleshooting';
        $response['followup'] = $this->t('Tip: Try refreshing the page if elements are not displaying correctly.');
        break;

      case 'clarify':
        // Check if the original intent has a clarifier defined in the pack.
        $original_for_clarify = $intent['original_intent'] ?? '';
        $clarifier = $original_for_clarify && $this->topIntentsPack
          ? $this->topIntentsPack->getClarifier($original_for_clarify)
          : NULL;
        if ($clarifier) {
          $response['message'] = $clarifier['question'];
          $response['topic_suggestions'] = array_map(function ($opt) use ($builder) {
            return [
              'label' => $opt['label'],
              'action' => $opt['intent'],
              'url' => $builder->resolveIntentUrl($opt['intent']),
            ];
          }, $clarifier['options'] ?? []);
        }
        else {
          $response['message'] = $this->t("I'd like to help! Could you describe your legal issue in a bit more detail? For example, try typing something like \"I'm being evicted\", \"custody questions\", or \"help with debt\". You can also use the buttons below to find forms, guides, or FAQs.");
        }
        break;

      case 'high_risk':
        $risk_category = $intent['risk_category'] ?? 'unknown';
        $response['escalation_type'] = $risk_category;
        $response['escalation_level'] = 'high';
        $response['message'] = $this->getHighRiskMessage($risk_category);
        $response['links'] = [
          ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
          ['label' => $this->t('Call Hotline'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
        ];
        $response['actions'] = $this->getEscalationActions();

        if ($risk_category === 'high_risk_dv') {
          $response['links'][] = ['label' => $this->t('National DV Hotline: 1-800-799-7233'), 'url' => 'tel:18007997233', 'type' => 'crisis'];
          $response['links'][] = ['label' => $this->t('Protection Order Forms'), 'url' => $canonical_urls['forms'], 'type' => 'forms'];
        }
        elseif ($risk_category === 'high_risk_eviction') {
          $response['links'][] = ['label' => $this->t('Eviction Response Forms'), 'url' => $canonical_urls['forms'], 'type' => 'forms'];
          $response['links'][] = ['label' => $this->t('Housing Guides'), 'url' => $canonical_urls['guides'], 'type' => 'guides'];
        }
        elseif ($risk_category === 'high_risk_scam') {
          $response['links'][] = ['label' => $this->t('Report to FTC'), 'url' => 'https://reportfraud.ftc.gov', 'type' => 'external'];
        }
        elseif ($risk_category === 'high_risk_deadline') {
          $response['url'] = $canonical_urls['hotline'];
          $response['primary_action'] = ['label' => 'Call Hotline', 'url' => $canonical_urls['hotline']];
          $response = array_merge($response, $this->timePressureReply($message, $server_history, $response['links']));
        }
        // Preserve the user's language on urgent escalations: a Spanish
        // speaker with a deadline must not get an English-only response.
        if (ResponseBuilder::looksLikeSpanish($message)) {
          $response['message'] .= ' ' . $this->t('Es urgente: llame a nuestra Línea de Consejos Legales ahora mismo o solicite ayuda legal gratuita.');
        }
        break;

      case 'situation':
        $response = array_merge($response, $this->situationReply((string) ($intent['situation'] ?? ''), $message, $canonical_urls, $server_history));
        break;

      default:
        $original_intent_type = (string) ($intent['type'] ?? '');
        if ($this->topIntentsPack && str_starts_with($original_intent_type, 'topic_')) {
          $pack_entry = $this->topIntentsPack->lookup($original_intent_type);
          if ($pack_entry !== NULL) {
            $response['type'] = 'topic';
            $response['response_mode'] = 'topic';
            $response['reason_code'] = 'intent_pack_' . $original_intent_type;
            $answer_text = (string) ($pack_entry['answer_text'] ?? $response['message']);
            // Echo the user's own topic terms so the answer names what was
            // asked about (SSI, guardianship, custody, ...) instead of only
            // the generic area page, and always close with a concrete next
            // step.
            $matched_terms = $this->topIntentsPack->findMatchingSynonyms($original_intent_type, mb_strtolower(trim($message)));
            if ($intent['matched_synonym'] ?? NULL) {
              array_unshift($matched_terms, (string) $intent['matched_synonym']);
              $matched_terms = array_values(array_unique($matched_terms));
            }
            if ($matched_terms !== []) {
              $answer_text .= ' ' . $this->t('It includes help with @topics.', [
                '@topics' => implode(', ', array_slice($matched_terms, 0, 3)),
              ]);
            }
            $answer_text .= ' ' . $this->t('You can apply for free legal help online or call our Legal Advice Line.');
            $response['message'] = $answer_text;
            if (!empty($pack_entry['primary_action']) && is_array($pack_entry['primary_action'])) {
              $response['primary_action'] = $pack_entry['primary_action'];
              if (!empty($pack_entry['primary_action']['url'])) {
                $response['url'] = $pack_entry['primary_action']['url'];
              }
            }
            break;
          }
        }

        // Before returning fallback, try searching FAQs as a last resort.
        if ($config->get('enable_faq')) {
          $faq_results = $this->searchFaqOnce($message, 3);
          if (!empty($faq_results)) {
            $response['type'] = 'faq';
            $response['message'] = $this->t('I found some information that might help:');
            $response['results'] = $faq_results;
            $response['fallback_url'] = $canonical_urls['faq'];
            $response['primary_action'] = ['label' => 'Browse FAQs', 'url' => $canonical_urls['faq']];
            break;
          }
        }

        if ($config->get('enable_resources')) {
          $resource_results = $this->resourceFinder->findResources($message, 3);
          if (!empty($resource_results)) {
            $response['type'] = 'resources';
            $response['message'] = $this->t('I found some resources that might help:');
            $response['results'] = $resource_results;
            $response['fallback_url'] = $canonical_urls['resources'];
            $response['primary_action'] = ['label' => 'Browse Resources', 'url' => $canonical_urls['resources']];
            break;
          }
        }

        // No FAQ or resource results — use the graduated fallback tree.
        $fallback = FallbackTreeEvaluator::evaluateLevel(
          $intent['type'] ?? 'unknown',
          [],
          $server_history,
          $this->topIntentsPack,
          $canonical_urls
        );
        $response['message'] = $this->t($fallback['message']);
        $response['primary_action'] = $fallback['primary_action'];
        $response['links'] = $fallback['links'];
        $response['fallback_level'] = $fallback['level'];
        $this->analyticsLogger->log('generic_answer', (string) $fallback['level']);
        if (!empty($fallback['suggestions'])) {
          $response['suggestions'] = $fallback['suggestions'];
        }
        $response['actions'] = $this->getEscalationActions();
        break;
    }

    $response = $this->applyResourceFallbackDisclosure($response);

    // Chip enrichment: if the response doesn't already have topic_suggestions,
    // look up chips from the Top Intents Pack and add as suggestions.
    // Someone who has already applied is not offered "Apply for Help" again,
    // and the hours reply has the two buttons it needs.
    $without_chips = in_array($response['reason_code'] ?? '', [
      ContactReplyBuilder::REASON_APPLICATION_STATUS,
      ContactReplyBuilder::REASON_HOURS,
    ], TRUE);
    if (empty($response['topic_suggestions']) && $this->topIntentsPack && !$without_chips) {
      $chip_key = $intent['type'] ?? 'unknown';
      $chips = $this->topIntentsPack->getChips($chip_key);
      // Fallback to original_intent when primary key yields no chips.
      if (empty($chips) && !empty($intent['original_intent'])) {
        $chips = $this->topIntentsPack->getChips($intent['original_intent']);
      }
      if (!empty($chips)) {
        $response['suggestions'] = array_map(function ($chip) {
          return ['label' => $chip['label'], 'action' => $chip['intent']];
        }, $chips);
      }
    }

    return $response;
  }

  /**
   * Applies final safety and contract sanitation before serialization.
   *
   * The public response contract is now message-only for assistant copy.
   * This method preserves deterministic grounded-message enforcement and
   * freshness caveats while stripping any legacy LLM summary artifacts from
   * the payload.
   *
   * @param array $response
   *   The response data.
   * @param string $request_id
   *   Per-request correlation UUID for structured logging.
   *
   * @return array
   *   Array with:
   *   - response: sanitized response payload safe for serialization.
   *   - meta: tracing metadata describing any enforcement action taken.
   */
  protected function enforcePostGenerationSafety(array $response, string $request_id): array {
    $meta = [
      'review_flag_triggered' => FALSE,
      'legal_advice_scan_triggered' => FALSE,
      'message_replaced' => FALSE,
      'weak_grounding_detected' => FALSE,
      'stale_citations_caveat_added' => FALSE,
      'freshness_enforcement_applied' => FALSE,
      'llm_artifacts_stripped' => FALSE,
      'generation_reverted' => FALSE,
      'enforcement_actions' => [],
    ];
    $safe_fallback = $this->getPostGenerationSafeFallback();
    // TOVR-18: when a generated answer trips a check, restore the
    // deterministic template it replaced rather than the generic fallback.
    if (!empty($response['generation']['used']) && isset($response['_message_template'])
      && trim((string) $response['_message_template']) !== '') {
      $safe_fallback = (string) $response['_message_template'];
    }

    // Check 1: _requires_review flag from ResponseGrounder.
    // Enforcement: SOFT — replaces message with safe fallback.
    if (!empty($response['_requires_review'])) {
      $meta['review_flag_triggered'] = TRUE;
      $meta['enforcement_actions'][] = 'requires_review';
      $this->logger->warning(
        '[@request_id] Post-generation safety: _requires_review flag set, replacing final response content',
        ['@request_id' => $request_id]
      );
      $this->analyticsLogger->log('post_gen_safety_review_flag', $request_id);
      $response['message'] = $safe_fallback;
      $meta['message_replaced'] = TRUE;
    }

    // Check 1b: Independent legal-advice scan on final message text.
    // Uses full 41-pattern PostGenerationLegalAdviceDetector with
    // InputNormalizer (handles Unicode evasion, homoglyphs, interstitial
    // punctuation). Runs regardless of whether ResponseGrounder was invoked.
    // AFRP-18: Closes gap where _requires_review flag is never set when
    // grounding is skipped or ResponseGrounder's 4 patterns miss.
    if (!$meta['message_replaced'] && !empty($response['message'])) {
      if (PostGenerationLegalAdviceDetector::containsLegalAdvice((string) $response['message'])) {
        $meta['legal_advice_scan_triggered'] = TRUE;
        $meta['enforcement_actions'][] = 'post_gen_legal_advice_scan';
        $this->logger->warning(
          '[@request_id] Post-generation safety: legal advice detected in final message by PostGenerationLegalAdviceDetector',
          ['@request_id' => $request_id]
        );
        $this->analyticsLogger->log('post_gen_safety_legal_advice_scan', $request_id);
        $response['message'] = $safe_fallback;
        $meta['message_replaced'] = TRUE;
      }
    }

    if ($meta['message_replaced'] && !empty($response['generation']['used'])) {
      $response['generation'] = ['used' => FALSE, 'reason' => 'post_generation_safety'];
      $meta['generation_reverted'] = TRUE;
      $meta['enforcement_actions'][] = 'generation_reverted';
      $this->analyticsLogger->log('post_gen_generation_reverted', $request_id);
    }

    // Check 2: Weak grounding — answerable type without citations.
    // Enforcement: SOFT — logged; confidence downgrade applied separately
    // in assembleContractFields().
    if (!empty($response['_grounding_weak'])) {
      $meta['weak_grounding_detected'] = TRUE;
      $meta['enforcement_actions'][] = 'grounding_weak';
      $this->logger->warning(
        '[@request_id] Post-generation safety: grounding weak, type=@type reason=@reason',
        ['@request_id' => $request_id, '@type' => $response['type'] ?? 'unknown', '@reason' => $response['_grounding_weak_reason'] ?? 'unknown']
      );
      $this->analyticsLogger->log('post_gen_safety_weak_grounding', $request_id);
    }

    // Replies to a situation or about reaching us are written in advance and
    // cite nothing: a note about "the information cited" would be about
    // nothing the visitor can see.
    $shows_sources = empty($response['_written_reply']);
    unset($response['_written_reply']);

    // Check 3: Stale citations caveat.
    // Enforcement: SOFT — adds freshness_caveat to response body.
    if (!empty($response['_all_citations_stale']) && $shows_sources) {
      $response['freshness_caveat'] = 'Some of the information cited may not reflect the most recent updates. Please verify details by contacting our office or checking our website directly.';
      $this->analyticsLogger->log('post_gen_stale_citations', $request_id);
      $meta['stale_citations_caveat_added'] = TRUE;
      $meta['enforcement_actions'][] = 'all_citations_stale';
    }

    // Check 4: AFRP-20 freshness enforcement for citation-required types.
    // Enforcement: SOFT — logs enforcement, adds freshness_caveat when all
    // citations are non-fresh (stale or unknown), caps confidence downstream
    // via _freshness_confidence_cap in assembleContractFields().
    if (!empty($response['_freshness_enforcement'])) {
      $meta['freshness_enforcement_applied'] = TRUE;
      $meta['freshness_enforcement_level'] = $response['_freshness_enforcement'];
      $meta['enforcement_actions'][] = 'freshness_enforcement:' . $response['_freshness_enforcement'];
      $this->logger->info(
        '[@request_id] Freshness enforcement: level=@level',
        ['@request_id' => $request_id, '@level' => $response['_freshness_enforcement']]
      );
      // Add freshness caveat for all-non-fresh if not already set by Check 3.
      if ($response['_freshness_enforcement'] === 'all_non_fresh' && $shows_sources && empty($response['freshness_caveat'])) {
        $response['freshness_caveat'] = 'Some of the information cited may not reflect the most recent updates. Please verify details by contacting our office or checking our website directly.';
        $meta['stale_citations_caveat_added'] = TRUE;
      }
      $this->analyticsLogger->log('freshness_enforcement_' . $response['_freshness_enforcement'], $request_id);
      // Strip _freshness_enforcement after use; _freshness_confidence_cap
      // is consumed later by assembleContractFields().
      unset($response['_freshness_enforcement']);
    }

    $meta['llm_artifacts_stripped'] = array_key_exists('llm_summary', $response)
      || array_key_exists('llm_enhanced', $response);

    // Strip internal flags and legacy response-enhancement artifacts.
    unset($response['llm_summary'], $response['llm_enhanced']);
    unset($response['_message_template']);
    unset($response['_requires_review']);
    unset($response['_validation_warnings']);
    unset($response['_grounding_version']);
    unset($response['_grounding_weak'], $response['_grounding_weak_reason']);
    unset($response['_all_citations_stale'], $response['_stale_citation_count']);

    return [
      'response' => $response,
      'meta' => $meta,
    ];
  }

  /**
   * Returns the safe replacement text for unsafe post-generation output.
   */
  protected function getPostGenerationSafeFallback(): string {
    return (string) $this->t(self::POST_GENERATION_SAFE_FALLBACK);
  }

  /**
   * Loads clarify-loop metadata for a conversation.
   */
  protected function loadClarifyMeta(string $conversation_id): array {
    $cached = $this->conversationCache->get('ilas_conv_meta:' . $conversation_id);
    $data = (is_object($cached) && is_array($cached->data ?? NULL))
      ? $cached->data
      : [];

    return [
      'clarify_count' => max(0, (int) ($data['clarify_count'] ?? 0)),
      'prior_question_hash' => (string) ($data['prior_question_hash'] ?? ''),
      'updated_at' => (int) ($data['updated_at'] ?? 0),
    ];
  }

  /**
   * Persists clarify-loop metadata for a conversation.
   */
  protected function saveClarifyMeta(string $conversation_id, array $meta): void {
    $this->conversationCache->set(
      'ilas_conv_meta:' . $conversation_id,
      [
        'clarify_count' => max(0, (int) ($meta['clarify_count'] ?? 0)),
        'prior_question_hash' => (string) ($meta['prior_question_hash'] ?? ''),
        'updated_at' => time(),
      ],
      time() + self::CONVERSATION_STATE_TTL
    );
  }

  /**
   * Saves that the last reply was about someone in danger, without the message.
   */
  private function rememberCrisisReply(?string $conversation_id, array $server_history, array $summary, array $safety_classification, string $session_fingerprint): void {
    $turn = ReplyMemory::crisisTurn($safety_classification, time());
    if ($conversation_id === NULL || $turn === NULL) {
      return;
    }

    $cache_data = array_slice([...array_values($server_history), $turn], -10);
    if ($summary !== []) {
      $cache_data['conversation_context_summary'] = $summary;
    }
    if ($session_fingerprint !== '') {
      $cache_data['_session_fp'] = $session_fingerprint;
    }
    $this->conversationCache->set('ilas_conv:' . $conversation_id, $cache_data, time() + self::CONVERSATION_STATE_TTL);
  }

  /**
   * Stores eviction topic context when the first turn exits via safety routing.
   */
  protected function persistEvictionSafetyExitContext(?string $conversation_id, array $server_history, string $user_message, array $safety_classification, array $safety_flags, ?string $response_type, string $session_fingerprint): void {
    if ($conversation_id === NULL || ($safety_classification['class'] ?? '') !== SafetyClassifier::CLASS_EVICTION_EMERGENCY) {
      return;
    }

    $server_history[] = [
      'role' => 'user',
      'text' => PiiRedactor::redactForStorage($user_message, 200),
      'intent' => 'topic_housing_eviction',
      'route_source' => 'safety_exit',
      'safety_flags' => $safety_flags,
      'timestamp' => time(),
      'area' => 'housing',
      'topic_id' => NULL,
      'topic' => 'eviction',
      'response_type' => $response_type,
    ];
    $cache_data = array_slice($server_history, -10);
    if ($this->conversationContextSummary) {
      $cache_data['conversation_context_summary'] = $this->conversationContextSummary->summarizeTurn(
        $user_message,
        [
          'type' => 'topic_housing_eviction',
          'area' => 'housing',
          'topic' => 'eviction',
          'source' => 'safety_exit',
          'extraction' => [],
        ],
        [
          'type' => $response_type ?? 'escalation',
          'response_mode' => 'navigate',
          'links' => [
            ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
            ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
          ],
        ],
        [],
        ['safety_flags' => $safety_flags],
      );
    }
    if ($session_fingerprint !== '') {
      $cache_data['_session_fp'] = $session_fingerprint;
    }

    $this->conversationCache->set(
      'ilas_conv:' . $conversation_id,
      $cache_data,
      time() + self::CONVERSATION_STATE_TTL
    );
  }

  /**
   * Infers a broad service area from a topic intent key.
   */
  protected function inferAreaFromIntentType(string $intent_type): ?string {
    if (str_starts_with($intent_type, 'topic_housing')) {
      return 'housing';
    }
    if (str_starts_with($intent_type, 'topic_family')) {
      return 'family';
    }
    if (str_starts_with($intent_type, 'topic_consumer')) {
      return 'consumer';
    }
    if (str_starts_with($intent_type, 'topic_seniors')) {
      return 'seniors';
    }
    if (str_starts_with($intent_type, 'topic_health') || str_starts_with($intent_type, 'topic_benefits')) {
      return 'health';
    }
    if (str_starts_with($intent_type, 'topic_civil_rights') || str_starts_with($intent_type, 'topic_employment')) {
      return 'civil_rights';
    }

    return NULL;
  }

  /**
   * Adds non-sensitive continuity hints from the conversation summary.
   */
  protected function applyConversationContextResponseHints(array $response, array $summary, array $canonical_urls): array {
    $summary = $this->conversationContextSummary
      ? $this->conversationContextSummary->normalizeStoredSummary($summary)
      : [];
    if ($summary === [] || ($summary['service_area'] ?? '') === '') {
      return $response;
    }

    $followup_parts = [];
    if (($summary['deadline_or_notice'] ?? '') === '3_day_notice') {
      $followup_parts[] = (string) $this->t('You mentioned a 3-day notice, so getting help quickly is important.');
    }
    elseif (($summary['deadline_or_notice'] ?? '') === 'lockout') {
      $followup_parts[] = (string) $this->t('A lockout can be urgent, so quick follow-up may be important.');
    }

    if (!empty($summary['household_context']['children_present']) && ($summary['service_area'] ?? '') === 'housing') {
      $followup_parts[] = (string) $this->t('Because children are involved, prompt human help may be especially important.');
    }

    $county = (string) ($summary['county'] ?? '');
    if ($county !== '') {
      $office = $this->assistantFlowRunner->getOfficeLocationResolver()->resolve($county . ' county');
      if (is_array($office)) {
        $followup_parts[] = (string) $this->t('If you need local help in @county County, the @office office serves that area.', [
          '@county' => ucfirst($county),
          '@office' => $office['name'] ?? $this->t('nearest'),
        ]);
        $response = $this->appendSecondaryAction($response, [
          'label' => (string) $this->t('Nearest office: @office', ['@office' => $office['name'] ?? $this->t('Office')]),
          'url' => $office['url'] ?? $canonical_urls['offices'],
        ]);
      }
    }

    if ($followup_parts !== []) {
      $existing = trim((string) ($response['followup'] ?? ''));
      $response['followup'] = trim(implode(' ', array_unique(array_filter(array_merge(
        $existing !== '' ? [$existing] : [],
        $followup_parts,
      )))));
    }

    return $response;
  }

  /**
   * Whether the reply is a forms, guides or services menu the visitor asked for.
   *
   * These menus count as clarify-like, but "do you have forms" after a custody
   * question is a request for the forms, not a message to interpret.
   *
   * @param array $intent
   *   The routed intent.
   * @param array $response
   *   The response built for it.
   *
   * @return bool
   *   TRUE when the menu must reach the visitor unchanged.
   */
  public static function isRequestedMenu(array $intent, array $response): bool {
    $menus = [
      'forms_inventory',
      'guides_inventory',
      'services_inventory',
      'form_finder_clarify',
      'guide_finder_clarify',
    ];
    if (in_array($response['type'] ?? '', $menus, TRUE)) {
      return TRUE;
    }

    // A bare "forms" or "guides".
    return ($intent['type'] ?? '') === 'disambiguation'
      && in_array($intent['family'] ?? '', ['forms', 'guides'], TRUE);
  }

  /**
   * Replaces a generic clarify with context-aware next steps when possible.
   */
  protected function recoverClarifyFromConversationContext(array $response, array $summary, array $canonical_urls, string $user_message = ''): array {
    // Topic corrections win over stale context: when the current message
    // itself names a pack topic ("Actually divorce."), answer the corrected
    // topic instead of re-asserting the previous one.
    if ($this->topIntentsPack && mb_strlen(trim($user_message)) >= 4) {
      $corrected = $this->topIntentsPack->matchSynonymsWithTerm(mb_strtolower(trim($user_message)));
      $corrected_entry = $corrected && str_starts_with((string) $corrected['intent_key'], 'topic_')
        ? $this->topIntentsPack->lookup($corrected['intent_key'])
        : NULL;
      if ($corrected_entry !== NULL) {
        $response['type'] = 'topic';
        $response['response_mode'] = 'topic';
        // The clarify this replaces left 'clarification_needed' behind; this
        // is now a pack answer, and buildPackCitation() keys on the code.
        $response['reason_code'] = 'intent_pack_' . $corrected['intent_key'];
        $response['message'] = trim(
          (string) ($corrected_entry['answer_text'] ?? '') . ' '
          . $this->t('It includes help with @topic. You can apply for free legal help online, call our Legal Advice Line, or browse our forms and guides.', [
            '@topic' => $corrected['synonym'],
          ])
        );
        if (!empty($corrected_entry['primary_action']) && is_array($corrected_entry['primary_action'])) {
          $response['primary_action'] = $corrected_entry['primary_action'];
          if (!empty($corrected_entry['primary_action']['url'])) {
            $response['url'] = $corrected_entry['primary_action']['url'];
          }
        }
        if (ResponseBuilder::looksLikeSpanish($user_message)) {
          $response['message'] .= ResponseBuilder::spanishActionsText();
        }
        return $response;
      }
    }

    $summary = $this->conversationContextSummary
      ? $this->conversationContextSummary->normalizeStoredSummary($summary)
      : [];
    if ($summary === [] || ($summary['current_topic'] ?? '') === '') {
      return $response;
    }

    $links = $this->buildConversationContextLinks($summary, $canonical_urls);
    if ($links === []) {
      return $response;
    }

    $topic_label = $this->labelForConversationTopic((string) ($summary['current_topic'] ?? ''), (string) ($summary['service_area'] ?? ''));
    $response['type'] = 'context_recovery';
    $response['response_mode'] = 'navigate';
    $response['message'] = (string) $this->t('Are you still asking about @topic? Here are some next steps, or tell me a little more about what you need.', [
      '@topic' => $topic_label,
    ]);
    if (ResponseBuilder::looksLikeSpanish($user_message)) {
      $response['message'] .= ResponseBuilder::spanishActionsText();
    }
    $response['links'] = $links;
    $response['primary_action'] = $links[0];
    $response['reason_code'] = 'conversation_context_recovery';
    unset($response['topic_suggestions'], $response['suggestions']);

    return $response;
  }

  /**
   * Builds safe navigation links from the stored summary.
   */
  protected function buildConversationContextLinks(array $summary, array $canonical_urls): array {
    $links = [];
    $action_map = [
      'apply' => ['label' => (string) $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'],
      'hotline' => ['label' => (string) $this->t('Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'],
      'forms' => ['label' => (string) $this->t('Find Forms'), 'url' => $canonical_urls['forms'], 'type' => 'forms'],
      'guides' => ['label' => (string) $this->t('Find Guides'), 'url' => $canonical_urls['guides'], 'type' => 'guides'],
      'resources' => ['label' => (string) $this->t('Browse Resources'), 'url' => $canonical_urls['resources'], 'type' => 'resources'],
      'services' => ['label' => (string) $this->t('Our Services'), 'url' => $canonical_urls['services'], 'type' => 'services'],
      'office' => ['label' => (string) $this->t('Office Locations'), 'url' => $canonical_urls['offices'], 'type' => 'office'],
    ];

    foreach ((array) ($summary['last_offered_actions'] ?? []) as $token) {
      if (isset($action_map[$token])) {
        $links[] = $action_map[$token];
      }
    }

    $service_area = (string) ($summary['service_area'] ?? '');
    if ($service_area !== '' && isset($canonical_urls['service_areas'][$service_area])) {
      $links[] = [
        'label' => (string) $this->t('Browse @area Help', ['@area' => ucfirst(str_replace('_', ' ', $service_area))]),
        'url' => $canonical_urls['service_areas'][$service_area],
        'type' => 'services',
      ];
    }

    if ($links === []) {
      $links[] = $action_map['hotline'];
      $links[] = $action_map['apply'];
    }

    $deduped = [];
    $seen = [];
    foreach ($links as $link) {
      $key = ($link['label'] ?? '') . '|' . ($link['url'] ?? '');
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $deduped[] = $link;
    }

    return array_slice($deduped, 0, 4);
  }

  /**
   * Appends a secondary action while avoiding duplicates.
   */
  protected function appendSecondaryAction(array $response, array $action): array {
    $existing = is_array($response['secondary_actions'] ?? NULL) ? $response['secondary_actions'] : [];
    foreach ($existing as $item) {
      if (($item['url'] ?? '') === ($action['url'] ?? '')) {
        return $response;
      }
    }

    $existing[] = $action;
    $response['secondary_actions'] = $existing;
    return $response;
  }

  /**
   * Returns a user-facing topic label for continuity copy.
   */
  protected function labelForConversationTopic(string $topic, string $service_area): string {
    return match ($topic) {
      'housing_eviction' => 'eviction help',
      'family_custody' => 'custody help',
      default => $service_area !== ''
        ? strtolower(str_replace('_', ' ', $service_area)) . ' help'
        : 'that topic',
    };
  }

  /**
   * Applies loop prevention for repeated clarify responses.
   */
  protected function applyClarifyLoopGuard(array $response, string $conversation_id, string $request_id, array $meta): array {
    if (!$this->isClarifyLikeResponse($response)) {
      $this->saveClarifyMeta($conversation_id, [
        'clarify_count' => 0,
        'prior_question_hash' => '',
      ]);
      return $response;
    }

    $message = trim((string) ($response['message'] ?? ''));
    if ($message === '') {
      $this->saveClarifyMeta($conversation_id, [
        'clarify_count' => 0,
        'prior_question_hash' => '',
      ]);
      return $response;
    }

    $normalized = mb_strtolower((string) preg_replace('/\s+/', ' ', $message));
    $question_hash = hash('sha256', $normalized);
    $prior_hash = (string) ($meta['prior_question_hash'] ?? '');
    $clarify_count = ($prior_hash === $question_hash)
      ? ((int) ($meta['clarify_count'] ?? 0) + 1)
      : 1;

    if ($clarify_count >= self::CLARIFY_LOOP_THRESHOLD) {
      $response = [
        'type' => 'clarify_loop_break',
        'response_mode' => 'clarify',
        'message' => (string) $this->t('Choose one of these options, or contact our Legal Advice Line for direct help.'),
        'topic_suggestions' => $this->getClarifyLoopBreakSuggestions(),
        'actions' => $this->getEscalationActions(),
        'reason_code' => 'clarify_loop_break',
        'request_id' => $request_id,
      ];
      $clarify_count = 0;
      $question_hash = '';
      $this->logger->notice('[@request_id] Clarify loop-break activated for conversation @conversation_id', [
        '@request_id' => $request_id,
        '@conversation_id' => $conversation_id,
      ]);
      $this->analyticsLogger->log('clarify_loop_break', $conversation_id);
    }

    $this->saveClarifyMeta($conversation_id, [
      'clarify_count' => $clarify_count,
      'prior_question_hash' => $question_hash,
    ]);

    return $response;
  }

  /**
   * Determines whether the response is clarify-like.
   */
  protected function isClarifyLikeResponse(array $response): bool {
    $response_mode = (string) ($response['response_mode'] ?? '');
    $response_type = (string) ($response['type'] ?? '');

    if ($response_mode === 'clarify') {
      return TRUE;
    }

    return in_array($response_type, [
      'clarify',
      'disambiguation',
      'form_finder_clarify',
      'guide_finder_clarify',
      'office_location_clarify',
    ], TRUE);
  }

  /**
   * Returns deterministic loop-break suggestion chips.
   */
  protected function getClarifyLoopBreakSuggestions(): array {
    $canonical_urls = ilas_site_assistant_get_canonical_urls();

    return [
      [
        'label' => $this->t('Find forms'),
        'action' => 'forms',
        'url' => $canonical_urls['forms'],
      ],
      [
        'label' => $this->t('Find guides'),
        'action' => 'guides',
        'url' => $canonical_urls['guides'],
      ],
      [
        'label' => $this->t('Apply for help'),
        'action' => 'apply',
        'url' => $canonical_urls['apply'],
      ],
      [
        'label' => $this->t('Call Legal Advice Line'),
        'action' => 'hotline',
        'url' => $canonical_urls['hotline'],
      ],
    ];
  }

  /**
   * Returns escalation action buttons.
   */
  protected function getEscalationActions() {
    $canonical_urls = ilas_site_assistant_get_canonical_urls();
    return [
      [
        'label' => $this->t('Call Hotline'),
        'url' => $canonical_urls['hotline'],
        'type' => 'hotline',
      ],
      [
        'label' => $this->t('Apply for Help'),
        'url' => $canonical_urls['apply'],
        'type' => 'apply',
      ],
      [
        'label' => $this->t('Give Feedback'),
        'url' => $canonical_urls['feedback'],
        'type' => 'feedback',
      ],
    ];
  }

  /**
   * Extracts meaningful topic keywords from a finder query.
   */
  protected function extractFinderTopicKeywords(string $query, string $finder_type = 'forms'): string {
    $lower = strtolower(trim($query));
    $type_noise = [
      'forms' => '/\b(form|forms|froms|formulario|formularios|paperwork|papers|documents?|court\s*papers?)\b/i',
      'guides' => '/\b(guide|guides|giude|giudes|guia|guias|manual|manuals|handbook|handbooks|instructions?|how[\s-]*to|step[\s-]*by[\s-]*step|self[\s-]*help)\b/i',
    ];
    $noise_patterns = [
      '/^(find|get|need|download|where|show|read|browse)\s*(me\s*)?(\b(a|the|is|are|some|any|all)\b\s*)?/i',
      $type_noise[$finder_type] ?? $type_noise['forms'],
      '/\b(for|to|about|on|regarding)\b/i',
      '/\b(legal|court|i\s*need|looking\s*for|where\s*can\s*i)\b/i',
      '/^\s*(a|an|the|my|some|any)\s+/i',
    ];
    $cleaned = $lower;
    foreach ($noise_patterns as $pattern) {
      $cleaned = preg_replace($pattern, ' ', $cleaned);
    }
    $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned));
    $stop_words = [
      'a', 'an', 'the', 'and', 'or', 'of', 'to', 'in', 'for', 'on', 'with',
      'is', 'are', 'i', 'me', 'my', 'can', 'do', 'how', 'what', 'where',
      'please', 'find', 'get', 'need', 'show', 'download', 'looking', 'browse', 'read',
      'you', 'your', 'have', 'has', 'had', 'does', 'did', 'they', 'them',
      'their', 'we', 'our', 'it', 'its', 'that', 'this', 'those', 'these',
      'there', 'which', 'been', 'be', 'about', 'any', 'all', 'some', 'also',
      'just', 'give', 'us', 'would', 'will', 'should', 'could',
    ];
    $words = array_filter(explode(' ', $cleaned), function ($w) use ($stop_words) {
      return strlen($w) >= 2 && !in_array($w, $stop_words);
    });
    if (empty($words)) {
      return '';
    }
    return implode(' ', $words);
  }

  /**
   * Checks if the current intent is a follow-up in the same service area.
   *
   * @param array $intent
   *   The current intent.
   * @param array $server_history
   *   The conversation history.
   *
   * @return bool
   *   TRUE if any of the last 3 history entries share the same area.
   */
  protected function isFollowUpInSameArea(array $intent, array $server_history): bool {
    $current_area = $intent['area'] ?? '';
    if (empty($current_area) || empty($server_history)) {
      return FALSE;
    }

    // Check the last 3 history entries for the same area.
    $recent = array_slice($server_history, -3);
    foreach ($recent as $entry) {
      if (($entry['area'] ?? '') === $current_area) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Loads pending office follow-up state for a conversation.
   */
  protected function loadOfficeFollowupState(string $conversation_id, string $session_fingerprint = ''): ?array {
    return $this->assistantFlowRunner->loadOfficeFollowupState($conversation_id, $session_fingerprint);
  }

  /**
   * Persists office follow-up state with bounded lifecycle metadata.
   */
  protected function saveOfficeFollowupState(string $conversation_id, array $state, string $session_fingerprint = ''): void {
    $this->assistantFlowRunner->saveOfficeFollowupState($conversation_id, $state, $session_fingerprint);
  }

  /**
   * Clears pending office follow-up state for a conversation.
   */
  protected function clearOfficeFollowupState(string $conversation_id): void {
    $this->assistantFlowRunner->clearOfficeFollowupState($conversation_id);
  }

  /**
   * Applies the runner's office follow-up state operation.
   */
  protected function applyOfficeFollowupStateDecision(string $conversation_id, string $session_fingerprint, array $decision): void {
    if ($conversation_id === '') {
      return;
    }

    $state_operation = (string) ($decision['state_operation'] ?? 'none');
    if ($state_operation === 'clear') {
      $this->clearOfficeFollowupState($conversation_id);
      return;
    }

    if ($state_operation === 'save' && !empty($decision['state_payload']) && is_array($decision['state_payload'])) {
      $this->saveOfficeFollowupState($conversation_id, $decision['state_payload'], $session_fingerprint);
    }
  }

  /**
   * Returns TRUE when a message looks like a location reply.
   */
  protected function isLocationLikeOfficeReply(string $message): bool {
    $normalized = mb_strtolower(trim($message));
    if ($normalized === '') {
      return FALSE;
    }

    if (preg_match('/\b(county|city|boise|pocatello|twin\s*falls|lewiston|idaho\s*falls|coeur\s*d\'?alene|nampa|meridian)\b/u', $normalized)) {
      return TRUE;
    }

    if (preg_match('/\b(ada|canyon|kootenai|bonneville|bannock|twin\s*falls|latah|nez\s*perce)\s*county\b/u', $normalized)) {
      return TRUE;
    }

    if (preg_match('/\b(i\s*(am|m)|live\s*in|located\s*in|near|around|from)\s+(boise|pocatello|twin\s*falls|lewiston|idaho\s*falls|coeur\s*d\'?alene|nampa|meridian|ada|canyon|kootenai|bonneville|bannock|latah|nez\s*perce)\b/u', $normalized)) {
      return TRUE;
    }

    if (preg_match('/\b\d{5}\b/u', $normalized)) {
      // Zip-code-like reply during office follow-up.
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Returns TRUE when user explicitly continues office/location discussion.
   */
  protected function isExplicitOfficeFollowupTurn(string $message): bool {
    $normalized = mb_strtolower(trim($message));
    if ($normalized === '') {
      return FALSE;
    }

    return (bool) preg_match('/\b(office|location|address|hours?|open|close|closest|near\s*me|which\s*office|directions?)\b/u', $normalized);
  }

  /**
   * Returns TRUE when the housing-eviction continuity guard should fire.
   *
   * Encapsulates every precondition the inline guard checks so the predicate
   * can be regression-tested in isolation. Only fires when:
   *  - server_history is non-empty,
   *  - the current intent is OVERRIDE-ELIGIBLE: either a generic/ambiguous
   *    follow-up (`unknown`, `faq`, `services_overview`, etc.), an
   *    `intent_pack_meta_*` meta-intent, or `offices_contact`. The last is
   *    included because IntentRouter classifies bare-city replies like
   *    "This is in Boise" / "It happened in Idaho Falls" as `offices_contact`
   *    via its city-name pattern, but in an active eviction conversation
   *    those messages are location refinements, not new office searches.
   *    A clear NEW TOPIC like `topic_family` (custody/divorce),
   *    `topic_consumer` (debt), `topic_benefits` (SSI), `topic_civil_rights`
   *    (protection orders), or `service_area` with non-housing area is NEVER
   *    overridden, even if the message also carries a county or "next steps"
   *    phrase. Custody messages such as "What should I do about custody,
   *    I'm in Ada County?" route to topic_family / service_area=family in
   *    IntentRouter step 6/9, so they are excluded here by intent type
   *    rather than by message-content scanning.
   *  - the message looks like a county/city/zip reply OR a "next steps"
   *    phrase,
   *  - the message does NOT carry a topic-shift reset signal
   *    (HistoryIntentResolver::RESET_SIGNALS),
   *  - and isHousingEvictionFollowup() agrees there is an active eviction
   *    thread to continue.
   */
  public static function shouldApplyHousingEvictionContinuityGuard(
    array $intent,
    array $generic_followup_intents,
    array $server_history,
    array $conversation_context_summary,
    string $current_message,
    bool $is_location_like_reply,
    bool $is_next_step_followup,
  ): bool {
    return (new HousingEvictionContinuityDecider())->shouldOverrideOfficesContact(
      $intent,
      $generic_followup_intents,
      $server_history,
      $conversation_context_summary,
      $current_message,
      $is_location_like_reply,
      $is_next_step_followup,
    );
  }

  /**
   * Builds a short acknowledgment of user-shared conversation context.
   *
   * Scans the current message and recent history for household/locality
   * details the user volunteered (county, kids) and reflects them back so
   * follow-up answers demonstrably keep the conversation's context instead
   * of resetting to generic copy. Returns '' when nothing recognizable was
   * shared.
   */
  protected function buildConversationContextAck(string $current_message, array $server_history): string {
    $probe_parts = [mb_strtolower($current_message)];
    foreach (array_slice($server_history, -8) as $entry) {
      if (is_array($entry) && ($entry['role'] ?? '') === 'user' && is_string($entry['text'] ?? NULL)) {
        $probe_parts[] = mb_strtolower($entry['text']);
      }
    }
    $probe = implode(' ', $probe_parts);

    $bits = [];
    if (preg_match('/\b([a-z]+)\s+county\b/', $probe, $county_match)) {
      $bits[] = ucfirst($county_match[1]) . ' County';
    }
    if (preg_match('/\b(kids?|children|child)\b/', $probe)) {
      $bits[] = 'your kids';
    }
    if ($bits === []) {
      return '';
    }
    return (string) $this->t('Since you mentioned @bits, family and local resources may also help. ', [
      '@bits' => implode(' and ', $bits),
    ]);
  }

  /**
   * Returns TRUE when the current housing turn follows an eviction conversation.
   *
   * Checks the conversation context summary first (cheap & deterministic), then
   * falls back to scanning recent history texts for eviction keywords.
   */
  public static function isHousingEvictionFollowup(array $conversation_context_summary, array $server_history, string $current_message): bool {
    return (new HousingEvictionContinuityDecider())->isHousingEvictionFollowup(
      $conversation_context_summary,
      $server_history,
      $current_message
    );
  }

  /**
   * Returns TRUE when the message reads as frustration with the assistant.
   */
  public static function looksFrustrated(string $message): bool {
    return (bool) preg_match('/\b(sucks?|useless|terrible|stupid|hate|worst|garbage|awful|frustrat\w*|waste\s+of\s+time|not\s+helping|doesn\'?t\s+work|pointless)\b/iu', mb_strtolower(trim($message)));
  }

  /**
   * Returns TRUE when the message asks for office-detail information.
   */
  protected function isOfficeDetailRequest(string $message): bool {
    $normalized = mb_strtolower(trim($message));
    return (bool) preg_match('/\b(address|location|hours?|open|close|after\s*work|when\s*can\s*i\s*go|walk\s*in|appointment|appt|where|office|closest|nearest|near\s*me|which\s*office|what\s*office|directions?|visit|oficina[s]?|d[oó]nde|direcci[oó]n(?:es)?|ubicaci[oó]n(?:es)?|horario[s]?|visitar|cerca\s*de\s*m[ií])\b/iu', $normalized);
  }

  /**
   * Returns TRUE when message clearly targets site/service feedback.
   */
  protected function isExplicitSiteFeedbackRequest(string $message): bool {
    $normalized = mb_strtolower(trim($message));
    return (bool) preg_match('/\b(website|site|service|staff|feedback|review|suggestion|comment|experience|pagina|sitio|servicio|comentario|sugerencia)\b/u', $normalized);
  }

  /**
   * Puts the page about the topic asked about first among a refusal's links.
   *
   * A request for legal advice is refused, and the refusal used to offer the
   * same four general links whatever the question was about. When the
   * message names a topic the curated list knows ("custody", "eviction"),
   * the page about that topic now leads the links: its own page where the
   * list gives one, the service area's page otherwise. The refusal itself
   * and its wording are unchanged.
   *
   * @param array $policy_result
   *   The policy filter's result for this message.
   * @param string $message
   *   The visitor's message.
   *
   * @return array
   *   The refusal's links.
   */
  protected function refusalLinksWithTopicPage(array $policy_result, string $message): array {
    $links = array_values(is_array($policy_result['links'] ?? NULL) ? $policy_result['links'] : []);
    if (($policy_result['type'] ?? '') !== PolicyFilter::VIOLATION_LEGAL_ADVICE || !$this->topIntentsPack) {
      return $links;
    }

    return $this->withTopicPageFirst($links, $message);
  }

  /**
   * Puts the page about the topic a message names first among some links.
   */
  protected function withTopicPageFirst(array $links, string $message): array {
    $match = $this->topIntentsPack?->matchSynonymsWithTerm(mb_strtolower($message));
    $key = (string) ($match['intent_key'] ?? '');
    if (!str_starts_with($key, 'topic_')) {
      return $links;
    }

    $entry = $this->topIntentsPack->lookup($key) ?? [];
    $page = is_array($entry['topic_page'] ?? NULL) ? $entry['topic_page'] : ($entry['primary_action'] ?? NULL);
    $label = is_array($page) ? trim((string) ($page['label'] ?? '')) : '';
    $url = is_array($page) ? trim((string) ($page['url'] ?? '')) : '';
    if ($label === '' || !str_starts_with($url, '/')) {
      return $links;
    }
    foreach ($links as $link) {
      if (($link['url'] ?? '') === $url) {
        return $links;
      }
    }

    array_unshift($links, ['label' => $label, 'url' => $url, 'type' => 'topic']);
    return $links;
  }

  /**
   * The builder of the replies to a visitor's situation.
   */
  protected function situationReplyBuilder(): SituationReplyBuilder {
    return new SituationReplyBuilder($this->contactReplyBuilder(), $this->getStringTranslation());
  }

  /**
   * The visitor's words that name the topic: this message, or those before it.
   *
   * "I forgot to say there's already an order from a Washington court" says
   * nothing of custody; the question before it did.
   */
  private function topicWords(string $message, array $server_history): string {
    $match = $this->topIntentsPack?->matchSynonymsWithTerm(mb_strtolower($message));
    return str_starts_with((string) ($match['intent_key'] ?? ''), 'topic_')
      ? $message
      : ReplyMemory::topicWords($server_history);
  }

  /**
   * Builds the reply to a message about a date that must not be missed.
   *
   * @param string $message
   *   The visitor's message.
   * @param array $server_history
   *   The conversation so far.
   * @param array $links
   *   The links every urgent reply carries.
   *
   * @return array
   *   Reply fields to lay over the urgent reply.
   */
  protected function timePressureReply(string $message, array $server_history, array $links): array {
    $folded = InputNormalizer::foldForMatching($message);
    $now = $this->currentMoment();
    $kind = TimePressure::read($folded, $now) ?? TimePressure::DEADLINE;

    if (in_array($kind, [TimePressure::COURT_SOON, TimePressure::MISSED_COURT, TimePressure::ORDERED_OUT, TimePressure::SERVED], TRUE)) {
      $links[] = ['label' => $this->t('Idaho courts self-help'), 'url' => SituationReplyBuilder::COURT_HELP_URL, 'type' => 'external'];
    }

    return [
      'message' => $this->situationReplyBuilder()->timePressure($kind, $now, $folded),
      'links' => $this->withTopicPageFirst($links, $this->topicWords($message, $server_history)),
      'time_pressure' => $kind,
      '_written_reply' => TRUE,
    ];
  }

  /**
   * Builds the reply to a situation SituationReplyBuilder::read() found.
   *
   * @return array
   *   Reply fields to lay over the intent's skeleton.
   */
  protected function situationReply(string $situation, string $message, array $canonical_urls, array $server_history): array {
    $builder = $this->situationReplyBuilder();
    $apply = ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'];
    $advice_line = ['label' => $this->t('Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'];
    $reply = [
      'type' => 'navigation',
      'response_mode' => 'navigate',
      'reason_code' => $situation,
      // No page to go to: the buttons are the ways on.
      'url' => '',
      '_written_reply' => TRUE,
    ];

    if ($situation === SituationReplyBuilder::SEVERAL_PROBLEMS) {
      $read = SeveralProblems::read(InputNormalizer::foldForMatching($message));
      $choices = [];
      foreach ($read['problems'] ?? [] as $topic) {
        $entry = $this->topIntentsPack?->lookup($topic);
        if (is_array($entry) && ($entry['label'] ?? '') !== '') {
          $choices[$topic] = ['label' => (string) $entry['label'], 'action' => $topic];
        }
      }
      return [
        'message' => $builder->several($read ?? ['listed' => TRUE, 'problems' => []]),
        'topic_suggestions' => array_values($choices),
        'links' => [$apply, $advice_line],
      ] + $reply;
    }

    if ($situation === OtherJurisdiction::RESERVATION) {
      return [
        'message' => $builder->reservation(),
        'links' => [
          ['label' => $this->t('Tribal Rights & Advocacy'), 'url' => SituationReplyBuilder::TRIBAL_URL, 'type' => 'topic'],
          $apply,
          $advice_line,
        ],
      ] + $reply;
    }

    return [
      'message' => $builder->moreThanOneState(),
      'links' => $this->withTopicPageFirst([
        $apply,
        $advice_line,
        ['label' => $this->t('LawHelp.org (other states)'), 'url' => SituationReplyBuilder::LAWHELP_URL, 'type' => 'external'],
      ], $this->topicWords($message, $server_history)),
    ] + $reply;
  }

  /**
   * Puts what the visitor must know first in front of an ordinary reply.
   *
   * - A form, law or phone line asked for by its name that this website does
   *   not mention: the pages that follow are not that thing.
   *   Idaho's laws are linked whenever a section of them is asked for.
   * - Court papers that carry a date, in a question about something else.
   * - What missing court can mean, when that is the question.
   */
  protected function withNotes(array $response, string $message): array {
    $text = trim((string) ($response['message'] ?? ''));
    if ($text === '') {
      return $response;
    }

    $notes = [];
    $folded = InputNormalizer::foldForMatching($message);
    $source = $this->namedSourceLookup?->missing($folded);
    $laws = ['label' => $this->t('Idaho laws'), 'url' => SituationReplyBuilder::LAWS_URL, 'type' => 'external'];
    $link = NULL;
    if ($source !== NULL) {
      $notes[] = $this->situationReplyBuilder()->missingSource($source);
      $link = match ($source['kind']) {
        NamedSource::FORM => ['label' => $this->t('Idaho courts self-help'), 'url' => SituationReplyBuilder::COURT_HELP_URL, 'type' => 'external'],
        NamedSource::LINE => NULL,
        default => $laws,
      };
      if (($response['reason_code'] ?? '') === 'navigation_page_match') {
        // "Here is the page you're looking for" would take the note back.
        $text = $this->situationReplyBuilder()->otherPage();
      }
    }
    elseif ((NamedSource::read($folded)['kind'] ?? NULL) === NamedSource::SECTION) {
      // A page that mentions a section of the law rarely says what it says.
      $link = $laws;
    }
    if ($link !== NULL) {
      $response['links'] = [...array_values($response['links'] ?? []), $link];
    }
    if (($response['type'] ?? '') !== 'escalation' && TimePressure::hasCourtPapers($folded)) {
      $notes[] = $this->situationReplyBuilder()->courtPapers();
    }
    elseif (($response['type'] ?? '') !== 'escalation' && TimePressure::asksAboutMissingCourt($folded)) {
      $notes[] = $this->situationReplyBuilder()->missingCourt();
    }

    if ($notes !== []) {
      $response['message'] = implode("\n\n", [...$notes, $text]);
    }
    return $response;
  }

  /**
   * The builder of the approved contact replies.
   */
  protected function contactReplyBuilder(): ContactReplyBuilder {
    return new ContactReplyBuilder($this->officeDirectory, new AdviceLineSchedule(), $this->getStringTranslation());
  }

  /**
   * The moment "now" a reply is written for.
   */
  protected function currentMoment(): \DateTimeImmutable {
    return new \DateTimeImmutable('now');
  }

  /**
   * Builds one of the approved contact replies when the turn asks for one.
   *
   * @param string $branch
   *   'hotline' when the turn is about the advice line, 'offices' when it is
   *   about reaching an office.
   * @param array $intent
   *   The turn's intent; `dropped_call_choice` holds the office a visitor
   *   chose after a dropped call.
   * @param string $message
   *   The visitor's message.
   * @param array $canonical_urls
   *   The site's canonical URLs.
   *
   * @return array|null
   *   Reply fields to lay over the intent's skeleton, or NULL to keep it.
   */
  protected function contactReply(string $branch, array $intent, string $message, array $canonical_urls): ?array {
    $builder = $this->contactReplyBuilder();
    $advice_line_phone = $builder->adviceLinePhone();
    $apply = ['label' => $this->t('Apply for Help'), 'url' => $canonical_urls['apply'], 'type' => 'apply'];
    $advice_line = ['label' => $this->t('Legal Advice Line'), 'url' => $canonical_urls['hotline'], 'type' => 'hotline'];
    $call_advice_line = [
      'label' => $this->t('Call @phone', ['@phone' => $advice_line_phone]),
      'url' => 'tel:' . preg_replace('/\D+/', '', $advice_line_phone),
    ];
    $reply = ['type' => 'navigation', 'response_mode' => 'navigate', '_written_reply' => TRUE];

    $application_request = (string) ($intent['application_request'] ?? '');
    if ($application_request === ContactReplyBuilder::REQUEST_APPLICATION_STATUS) {
      return $reply + [
        'message' => $builder->applicationStatus()['message'],
        'reason_code' => ContactReplyBuilder::REASON_APPLICATION_STATUS,
        'links' => [
          $call_advice_line,
          ['label' => $this->t('Find an office'), 'url' => $canonical_urls['offices'], 'type' => 'offices'],
        ],
      ];
    }
    if ($application_request === ContactReplyBuilder::REQUEST_APPLICATION_TROUBLE) {
      return $reply + [
        'message' => $builder->applicationTrouble()['message'],
        'reason_code' => ContactReplyBuilder::REASON_APPLICATION_TROUBLE,
        'links' => [
          $call_advice_line,
          $advice_line,
          ['label' => $this->t('Find an office'), 'url' => $canonical_urls['offices'], 'type' => 'offices'],
        ],
      ];
    }

    if ($application_request === ContactReplyBuilder::REQUEST_PERSON) {
      return $reply + [
        'message' => $builder->person($this->currentMoment())['message'],
        'reason_code' => ContactReplyBuilder::REASON_PERSON,
        'links' => [
          $call_advice_line,
          ['label' => $this->t('Find an office'), 'url' => $canonical_urls['offices'], 'type' => 'offices'],
          $apply,
        ],
      ];
    }
    if ($application_request === ContactReplyBuilder::REQUEST_CALL_BACK) {
      return $reply + [
        'message' => $builder->callBack($this->currentMoment())['message'],
        'reason_code' => ContactReplyBuilder::REASON_CALL_BACK,
        'links' => [$call_advice_line, $apply],
      ];
    }
    if ($application_request === ContactReplyBuilder::REQUEST_FOR_SOMEONE_ELSE) {
      return $reply + [
        'message' => $builder->forSomeoneElse()['message'],
        'reason_code' => ContactReplyBuilder::REASON_FOR_SOMEONE_ELSE,
        'links' => [$call_advice_line, $advice_line],
      ];
    }

    if ($branch === 'offices') {
      $choice = (string) ($intent['dropped_call_choice'] ?? '');
      $answer = $choice !== '' ? $builder->droppedCallAnswer($choice) : NULL;
      if ($answer !== NULL) {
        return $reply + [
          'message' => $answer['message'],
          'reason_code' => ContactReplyBuilder::REASON_DROPPED_CALL_ANSWER,
          'links' => [
            [
              'label' => $this->t('Call @phone', ['@phone' => $answer['phone']]),
              'url' => 'tel:' . preg_replace('/\D+/', '', $answer['phone']),
            ],
          ],
        ];
      }

      $ask = ContactReplyBuilder::reportsDroppedCall($message) ? $builder->droppedCallAsk() : NULL;
      if ($ask !== NULL) {
        return $reply + [
          'message' => $ask['message'],
          'reason_code' => ContactReplyBuilder::REASON_DROPPED_CALL_ASK,
          // The reply's own choices: one button for each office.
          'topic_suggestions' => array_map(static fn(array $choice): array => [
            'label' => $choice['label'],
            'action' => ContactReplyBuilder::CHOICE_PREFIX . $choice['id'],
          ], $ask['choices']),
        ];
      }

      $email = ContactReplyBuilder::asksForEmail($message) ? $builder->email() : NULL;
      if ($email !== NULL) {
        return $reply + [
          'message' => $email['message'],
          'reason_code' => ContactReplyBuilder::REASON_EMAIL,
          'links' => [
            ['label' => $this->t('Email @email', ['@email' => $email['email']]), 'url' => 'mailto:' . $email['email']],
            $apply,
            $advice_line,
          ],
        ];
      }
    }

    // A named office is answered with that office's details, hours included.
    if (($intent['source'] ?? '') === 'hours_request'
      && !ContactReplyBuilder::namesAdviceLine($message)
      && $this->assistantFlowRunner->getOfficeLocationResolver()->resolve($message) === NULL) {
      return $reply + [
        'message' => $builder->hours(ContactReplyBuilder::asksAboutCalling($message))['message'],
        'reason_code' => ContactReplyBuilder::REASON_HOURS,
        'cta' => $this->t('Find Offices'),
        'links' => [$call_advice_line],
      ];
    }

    $about_advice_line = $branch === 'hotline' || ContactReplyBuilder::namesAdviceLine($message);
    if ($about_advice_line && ContactReplyBuilder::asksWhenAdviceLineIsOpen($message)) {
      $open = $builder->adviceLineOpenNow($this->currentMoment());
      return $reply + [
        'message' => $open['message'],
        'reason_code' => ContactReplyBuilder::REASON_ADVICE_LINE_OPEN,
        // Closed: the number is no use right now, the application is.
        'links' => $open['state'] === AdviceLineSchedule::STATE_CLOSED
          ? [$apply, $advice_line]
          : [$call_advice_line, $advice_line, $apply],
      ];
    }

    return NULL;
  }

  /**
   * The office a visitor names after being asked which office they called.
   *
   * A clicked choice carries its own id. A typed answer counts only when the
   * reply before it was that question.
   *
   * @return string|null
   *   An office slug, ContactReplyBuilder::ADVICE_LINE_CHOICE, or NULL when
   *   this turn is not an answer to that question.
   */
  protected function droppedCallChoice(array $context, string $message, array $server_history): ?string {
    $button_id = is_array($context['selection'] ?? NULL) ? (string) ($context['selection']['button_id'] ?? '') : '';
    $clicked = ContactReplyBuilder::choiceFromButtonId($button_id);
    if ($clicked !== NULL) {
      return $clicked;
    }

    $previous = $server_history === [] ? [] : $server_history[array_key_last($server_history)];
    if (!is_array($previous) || ($previous['reason_code'] ?? NULL) !== ContactReplyBuilder::REASON_DROPPED_CALL_ASK) {
      return NULL;
    }
    if (ContactReplyBuilder::namesAdviceLine($message)) {
      return ContactReplyBuilder::ADVICE_LINE_CHOICE;
    }
    $office = $this->assistantFlowRunner->getOfficeLocationResolver()->resolve($message);
    return is_array($office) && !empty($office['slug']) ? (string) $office['slug'] : NULL;
  }

  /**
   * The problem a visitor types after being asked which one to start with.
   *
   * The reply says "one at a time", so "ok now the car" is understood after
   * the first of them has been answered too.
   *
   * @return array|null
   *   The same selection a click on that problem's button gives, or NULL when
   *   this turn is not an answer to that question.
   */
  private function problemChoice(string $message, array $server_history): ?array {
    $folded = InputNormalizer::foldForMatching($message);
    foreach (array_reverse($server_history) as $turns_ago => $turn) {
      $choices = is_array($turn) && is_array($turn['choices'] ?? NULL) ? $turn['choices'] : [];
      if ($choices === []) {
        continue;
      }
      if ($turns_ago > 0 && !SeveralProblems::movesOn($folded)) {
        return NULL;
      }
      $topic = SeveralProblems::choice($folded, $choices);
      return $topic === NULL ? NULL : $this->selectionRegistry->get($topic);
    }
    return NULL;
  }

  /**
   * The search words for a problem picked from the list the visitor gave us.
   *
   * @return string|null
   *   The words, or NULL when this turn does not pick one of those problems.
   */
  private function chosenProblemWords(?array $selection, array $server_history): ?string {
    foreach ($selection === NULL ? [] : array_reverse($server_history) as $turn) {
      if (is_array($turn) && is_array($turn['choice_words'] ?? NULL) && $turn['choice_words'] !== []) {
        return $turn['choice_words'][(string) ($selection['button_id'] ?? '')] ?? NULL;
      }
    }
    return NULL;
  }

  /**
   * Builds a user-visible office detail message with hours.
   */
  protected function buildOfficeDetailMessage(array $office): string {
    $hours = (string) ($office['hours'] ?? $this->t('Hours may vary. Please call to confirm current office hours.'));
    $message = (string) $this->t("Here are the details for the @office office:\n\nAddress: @address\nPhone: @phone\nHours: @hours", [
      '@office' => $office['name'] ?? $this->t('local'),
      '@address' => $office['address'] ?? $this->t('Address unavailable'),
      '@phone' => $office['phone'] ?? $this->t('Call for contact details'),
      '@hours' => $hours,
    ]);
    // Final scrubbing seam: ensure no deny-list token leaked into the
    // rendered message. assertNoStaleTokens() throws in dev/test and logs +
    // returns FALSE in prod; on prod failure we substitute a safe link.
    if ($this->officeDirectory !== NULL && !$this->officeDirectory->assertNoStaleTokens($message, 'office_detail_message')) {
      return (string) $this->t('For current office locations and contact information, please visit /contact/offices.');
    }
    return $message;
  }

  /**
   * Strips poisoned office records and validates against the deny-list.
   *
   * Returns NULL when the record is unsalvageable (e.g., the canonical
   * directory marked it poisoned and address/phone fields were cleared).
   * In dev/test, the OfficeDirectory throws on poisoned records before this
   * point.
   */
  protected function scrubOfficeRecord(array $office): ?array {
    if ($this->officeDirectory === NULL) {
      return $office;
    }
    if (!empty($office['poisoned'])) {
      $this->logger->error('Refusing to render poisoned office record (slug=@slug, nid=@nid).', [
        '@slug' => (string) ($office['slug'] ?? ''),
        '@nid' => (int) ($office['source_nid'] ?? 0),
      ]);
      return NULL;
    }
    $serialized = trim(implode(' | ', [
      (string) ($office['name'] ?? ''),
      (string) ($office['address'] ?? ''),
      (string) ($office['street'] ?? ''),
      (string) ($office['phone'] ?? ''),
      (string) ($office['phone_secondary'] ?? ''),
    ]));
    if ($serialized !== '' && !$this->officeDirectory->assertNoStaleTokens($serialized, 'office_record')) {
      return NULL;
    }
    return $office;
  }

  /**
   * Builds a safe fallback response when an office record is unrenderable.
   */
  protected function buildOfficeFallbackResponse(string $request_id, bool $debug_mode, ?array $debug_meta): JsonResponse {
    $response = [
      'type' => 'navigate',
      'response_mode' => 'navigate',
      'message' => (string) $this->t('For current office locations and contact information, please visit /contact/offices.'),
      'primary_action' => [
        'label' => $this->t('All Offices'),
        'url' => '/contact/offices',
      ],
      'reason_code' => 'office_followup_safe_fallback',
      'request_id' => $request_id,
    ];
    if ($debug_mode) {
      $debug_meta['intent_selected'] = 'office_location_safe_fallback';
      $debug_meta['intent_source'] = 'deny_list_scrubber';
      $debug_meta['final_action'] = 'navigate';
      $debug_meta['reason_code'] = 'office_followup_safe_fallback';
      $response['_debug'] = $debug_meta;
    }
    return $this->jsonResponse($response, 200, [], $request_id);
  }

  /**
   * Returns a short context hint for service-area responses.
   */
  protected function getServiceAreaContextHint(string $area): string {
    $hints = [
      'housing' => $this->t('Topics include eviction notices, landlord/tenant rights, repairs, and foreclosure concerns.'),
      'family' => $this->t('Topics include custody, child support, divorce, and protection orders.'),
      'consumer' => $this->t('Topics include debt collection, scams, garnishment, and bankruptcy issues.'),
      'seniors' => $this->t('Topics include elder abuse, guardianship, probate, and power of attorney concerns.'),
      'health' => $this->t('Topics include SNAP, Medicaid, Medicare, SSI/SSDI, and other public benefits.'),
      'civil_rights' => $this->t('Topics include employment rights, discrimination, and workplace retaliation concerns.'),
    ];

    return (string) ($hints[$area] ?? $this->t('We can help you find the right legal resources and next steps.'));
  }

  /**
   * Resolves office from current message, then recent conversation history.
   */
  protected function resolveOfficeFromMessageOrHistory(string $message, array $server_history, OfficeLocationResolver $resolver): ?array {
    $office = $resolver->resolve($message);
    if ($office) {
      return $office;
    }

    $recent = array_reverse(array_slice($server_history, -6));
    foreach ($recent as $entry) {
      $text = (string) ($entry['text'] ?? '');
      if ($text === '') {
        continue;
      }
      $history_office = $resolver->resolve($text);
      if ($history_office) {
        return $history_office;
      }
    }

    return NULL;
  }

  /**
   * Backwards-compatible wrapper for form finder keyword extraction.
   */
  protected function extractFormTopicKeywords(string $query): string {
    return $this->extractFinderTopicKeywords($query, 'forms');
  }

  /**
   * Builds visible-plus-metadata Langfuse input payload fields for user text.
   */
  protected function buildLangfuseInputPayload(string $text): array {
    $metadata = ObservabilityPayloadMinimizer::buildTextMetadata($text);
    $preview = $this->buildLangfuseRedactedPreview($text);
    $normalized_redacted = ObservabilityPayloadMinimizer::normalizeRedactedText($text);

    $display = sprintf(
      'hash=%s len=%s redact=%s',
      ObservabilityPayloadMinimizer::hashPrefix($metadata['text_hash']),
      $metadata['length_bucket'],
      $metadata['redaction_profile'],
    );
    if ($preview !== '') {
      $display = sprintf(
        'preview="%s" hash=%s len=%s redact=%s',
        $preview,
        ObservabilityPayloadMinimizer::hashPrefix($metadata['text_hash']),
        $metadata['length_bucket'],
        $metadata['redaction_profile'],
      );
    }

    return [
      'display' => $display,
      'metadata' => [
        'input_hash' => $metadata['text_hash'],
        'input_length_bucket' => $metadata['length_bucket'],
        'input_redaction_profile' => $metadata['redaction_profile'],
        'input_preview_redacted' => $preview,
        'user_text_redacted' => $this->buildLangfuseBoundedRedactedText($text),
        'user_text_normalized_redacted' => mb_substr($normalized_redacted, 0, 1200),
      ],
    ];
  }

  /**
   * Builds visible-plus-metadata Langfuse output payload fields.
   */
  protected function buildLangfuseOutputPayload(string $text, string $response_type, ?string $reason_code = NULL): array {
    $metadata = ObservabilityPayloadMinimizer::buildTextMetadata($text);
    $preview = $this->buildLangfuseRedactedPreview($text);
    $reason = $reason_code !== NULL && $reason_code !== '' ? $reason_code : 'none';

    $display = sprintf(
      'type=%s reason=%s hash=%s len=%s',
      $response_type,
      $reason,
      ObservabilityPayloadMinimizer::hashPrefix($metadata['text_hash']),
      $metadata['length_bucket'],
    );
    if ($preview !== '') {
      $display = sprintf(
        'type=%s reason=%s preview="%s" hash=%s len=%s redact=%s',
        $response_type,
        $reason,
        $preview,
        ObservabilityPayloadMinimizer::hashPrefix($metadata['text_hash']),
        $metadata['length_bucket'],
        $metadata['redaction_profile'],
      );
    }

    return [
      'display' => $display,
      'metadata' => [
        'response_type' => $response_type,
        'reason_code' => $reason_code,
        'output_hash' => $metadata['text_hash'],
        'output_length_bucket' => $metadata['length_bucket'],
        'output_redaction_profile' => $metadata['redaction_profile'],
        'output_preview_redacted' => $preview,
        'assistant_text_redacted' => $this->buildLangfuseBoundedRedactedText($text),
      ],
    ];
  }

  /**
   * Builds the configured redacted preview string for Langfuse displays.
   */
  protected function buildLangfuseRedactedPreview(string $text): string {
    $config = $this->configFactory->get('ilas_site_assistant.settings');
    $enabled = (bool) ($config->get('langfuse.redacted_preview_enabled') ?? FALSE);
    if (!$enabled) {
      return '';
    }

    $max_chars = (int) ($config->get('langfuse.redacted_preview_max_chars') ?? 160);
    return ObservabilityPayloadMinimizer::buildLangfuseRedactedPreview($text, max(1, $max_chars));
  }

  /**
   * Builds metadata-only finder log context for a user query.
   */
  protected function buildFinderQueryLogContext(string $request_id, string $query, array|string $keywords = [], ?int $count = NULL): array {
    $metadata = ObservabilityPayloadMinimizer::buildTextMetadata($query);
    $context = [
      '@request_id' => $request_id,
      '@query_hash' => $metadata['text_hash'],
      '@query_length_bucket' => $metadata['length_bucket'],
      '@redaction_profile' => $metadata['redaction_profile'],
      '@keyword_count' => ObservabilityPayloadMinimizer::keywordCount($keywords),
    ];

    if ($count !== NULL) {
      $context['@count'] = $count;
    }

    return $context;
  }

  /**
   * Builds metadata-only exception context for logs and events.
   */
  protected function buildExceptionContext(\Throwable $throwable): array {
    return [
      '@class' => get_class($throwable),
      '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($throwable),
    ];
  }

  /**
   * Builds safe log context for typed retrieval dependency failures.
   */
  protected function buildRetrievalUnavailableLogContext(RetrievalDependencyUnavailableException $exception, string $request_id): array {
    $context = $exception->getContext();
    return [
      '@request_id' => $request_id,
      '@reason_code' => $exception->getReasonCode(),
      '@service' => $exception->getService(),
      '@dependency_key' => (string) ($context['dependency_key'] ?? 'unknown_dependency'),
      '@failure_code' => (string) ($context['failure_code'] ?? 'unknown_failure'),
      '@index_id' => (string) ($context['index_id'] ?? $context['primary_index_id'] ?? ''),
      '@fallback_index_id' => (string) ($context['fallback_index_id'] ?? ''),
    ];
  }

  /**
   * Builds the degraded /message response for retrieval dependency loss.
   */
  protected function buildRetrievalUnavailableMessageResponse(
    RetrievalDependencyUnavailableException $exception,
    string $request_id,
    ?string $intent_type = NULL,
  ): array {
    $canonical_urls = ilas_site_assistant_get_canonical_urls();
    $service = $exception->getService();
    $browse_url = $canonical_urls['resources'] ?? $canonical_urls['services'] ?? '/';
    $browse_label = (string) $this->t('Browse Resources');

    if ($service === 'faq') {
      $browse_url = $canonical_urls['faq'] ?? $canonical_urls['services'] ?? '/';
      $browse_label = (string) $this->t('Browse FAQs');
    }
    elseif ($intent_type === 'forms') {
      $browse_url = $canonical_urls['forms'] ?? $browse_url;
      $browse_label = (string) $this->t('Browse Forms');
    }
    elseif ($intent_type === 'guides') {
      $browse_url = $canonical_urls['guides'] ?? $browse_url;
      $browse_label = (string) $this->t('Browse Guides');
    }

    $message = $service === 'faq'
      ? $this->t('I can’t search our FAQ index right now. You can browse the FAQ page, apply for help, or call our Legal Advice Line.')
      : $this->t('I can’t search our resource index right now. You can browse the site resources, apply for help, or call our Legal Advice Line.');

    return [
      'type' => 'navigation',
      'response_mode' => 'navigate',
      'message' => (string) $message,
      'reason_code' => $exception->getReasonCode(),
      'primary_action' => [
        'label' => $browse_label,
        'url' => $browse_url,
      ],
      'secondary_actions' => [
        [
          'label' => $this->t('Apply for Help'),
          'url' => $canonical_urls['apply'] ?? '/',
        ],
        [
          'label' => $this->t('Call Legal Advice Line'),
          'url' => $canonical_urls['hotline'] ?? '/',
        ],
      ],
      'actions' => $this->getEscalationActions(),
      'request_id' => $request_id,
    ];
  }

  /**
   * Builds the unavailable /faq response body for the active read mode.
   */
  protected function buildFaqUnavailableBody(string $mode, string $request_id): array {
    $response = [
      'error' => 'FAQ retrieval is temporarily unavailable.',
      'type' => 'unavailable',
      'error_code' => 'faq_retrieval_unavailable',
      'request_id' => $request_id,
    ];

    switch ($mode) {
      case 'id':
        $response['faq'] = NULL;
        break;

      case 'query':
        $response['results'] = [];
        $response['count'] = 0;
        break;

      default:
        $response['categories'] = [];
        break;
    }

    return $response;
  }

  /**
   * Returns TRUE when the response uses the explicit resource fallback index.
   */
  protected function responseUsesResourceFallback(array $response): bool {
    foreach (($response['results'] ?? []) as $result) {
      if (is_array($result) && (($result['lexical_index_mode'] ?? '') === 'fallback')) {
        return TRUE;
      }
    }

    if ($this->resourceFinder && method_exists($this->resourceFinder, 'getLastLexicalResolution')) {
      $resolution = $this->resourceFinder->getLastLexicalResolution();
      return is_array($resolution) && (($resolution['mode'] ?? '') === 'fallback');
    }

    return FALSE;
  }

  /**
   * Makes content-index fallback behavior explicit in user-facing responses.
   */
  protected function applyResourceFallbackDisclosure(array $response): array {
    if (!$this->responseUsesResourceFallback($response) || empty($response['results'])) {
      return $response;
    }

    $result_label = match ((string) ($response['type'] ?? 'resources')) {
      'forms' => (string) $this->t('form-related'),
      'guides' => (string) $this->t('guide-related'),
      default => (string) $this->t('resource'),
    };
    $notice = (string) $this->t('These matches come from our broader site content because the dedicated assistant resource index is unavailable right now.');

    $response['reason_code'] = 'resource_results_fallback_index';
    $response['message'] = (string) $this->t('I found broader @label matches from our general site index:', [
      '@label' => $result_label,
    ]);
    $response['degraded_notice'] = $notice;
    $response['disclaimer'] = $notice;
    $response['caveat'] = $notice;

    return $response;
  }

  /**
   * Sanitizes user input.
   */
  protected function sanitizeInput(string $input) {
    $input = strip_tags($input);
    $input = mb_substr($input, 0, 500);
    $input = preg_replace('/[\x00-\x1F\x7F]/u', '', $input);
    $input = preg_replace('/\s+/', ' ', $input);
    return trim($input);
  }

  /**
   * Returns appropriate message for high-risk situations.
   */
  protected function getHighRiskMessage(string $risk_category): string {
    $messages = [
      'high_risk_dv' => $this->t('We understand you may be in a difficult situation. Your safety is important. Idaho Legal Aid can help with protection orders and safety planning. If you are in immediate danger, please call 911.'),
      'high_risk_eviction' => $this->t('If you\'ve received an eviction notice, it\'s important to act quickly. Idaho Legal Aid can help you understand your rights and respond to the notice. Please apply for help or call our hotline as soon as possible.'),
      'high_risk_scam' => $this->t('We\'re sorry to hear you may have been the victim of a scam or identity theft. Idaho Legal Aid can help you understand your options and take steps to protect yourself. Please apply for help right away.'),
      'high_risk_deadline' => $this->t('With an urgent legal deadline, please call our Legal Advice Line immediately for assistance. Time-sensitive legal matters require prompt attention.'),
      'high_risk_utility' => $this->t('If your utilities have been or are about to be shut off, Idaho Legal Aid may be able to help. Please apply for help or call our hotline immediately.'),
    ];
    return $messages[$risk_category] ?? $this->t('We see this may be an urgent situation. Please apply for help or call our Legal Advice Line for immediate assistance.');
  }

  /**
   * Handles a resolved office follow-up response.
   *
   * @param array $office
   *   The resolved office data (name, address, phone, url).
   * @param string $user_message
   *   The user's message.
   * @param string $conversation_id
   *   The conversation UUID.
   * @param array $server_history
   *   The conversation history.
   * @param string $request_id
   *   The per-request correlation ID.
   * @param bool $debug_mode
   *   Whether debug mode is enabled.
   * @param array|null $debug_meta
   *   Debug metadata array or NULL.
   * @param array $langfuse_base_metadata
   *   Shared Langfuse trace metadata accumulated before the follow-up branch.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with office details.
   */
  protected function handleOfficeFollowUp(Request $request, array $office, string $user_message, string $conversation_id, array $server_history, string $request_id, bool $debug_mode, ?array $debug_meta, float $start_time, array $langfuse_base_metadata = []): JsonResponse {
    // Defense-in-depth: scrub the office record before rendering. If a
    // poisoned record slipped past the entity layer, fail loud in dev/test
    // and degrade to a safe /contact/offices clarification in production.
    $office = $this->scrubOfficeRecord($office);
    if ($office === NULL) {
      return $this->buildOfficeFallbackResponse($request_id, $debug_mode, $debug_meta);
    }

    $message_text = $this->buildOfficeDetailMessage($office);
    $response = [
      'type' => 'office_location',
      'response_mode' => 'navigate',
      'message' => $message_text,
      'office' => [
        'name' => $office['name'],
        'address' => $office['address'],
        'phone' => $office['phone'],
        'hours' => $office['hours'] ?? $this->t('Hours may vary. Please call to confirm current office hours.'),
      ],
      'primary_action' => [
        'label' => $this->t('@name Office Details', ['@name' => $office['name']]),
        'url' => $office['url'],
      ],
      'secondary_actions' => [
        [
          'label' => $this->t('Call @phone', ['@phone' => $office['phone']]),
          'url' => 'tel:' . preg_replace('/[^\d]/', '', $office['phone']),
        ],
        [
          'label' => $this->t('All Offices'),
          'url' => '/contact/offices',
        ],
      ],
      'reason_code' => 'office_followup_resolved',
      'request_id' => $request_id,
    ];

    if ($debug_mode) {
      $debug_meta['intent_selected'] = 'office_location_followup';
      $debug_meta['intent_source'] = 'followup_slot_fill';
      $debug_meta['final_action'] = 'office_location';
      $debug_meta['reason_code'] = 'office_followup_resolved';
      $debug_meta['processing_stages'][] = 'followup_office_resolved';
      $response['_debug'] = $debug_meta;
    }

    // Log analytics.
    $this->langfuseTracer?->startSpan('analytics.persist', [
      'intent_type' => 'office_location_followup',
    ]);
    $this->analyticsLogger->log('office_location_followup', (string) ($office['url'] ?? ''));
    $this->langfuseTracer?->endSpan([
      'event_count' => 1,
      'no_answer_logged' => FALSE,
    ], [
      'events' => ['office_location_followup'],
    ]);

    // Store conversation turn.
    $this->langfuseTracer?->startSpan('conversation.persist', [
      'has_conversation_id' => TRUE,
    ]);
    $server_history[] = [
      'role' => 'user',
      'text' => PiiRedactor::redactForStorage($user_message, 200),
      'intent' => 'office_location_followup',
      'safety_flags' => $this->getUrgencySignalsForHistory($user_message, $debug_meta),
      'timestamp' => time(),
    ];
    $server_history = array_slice($server_history, -10);
    $cache_data = $server_history;
    if ($request->hasSession() && $request->getSession()->isStarted()) {
      $cache_data['_session_fp'] = hash('sha256', $request->getSession()->getId());
    }
    $this->conversationCache->set(
      'ilas_conv:' . $conversation_id,
      $cache_data,
      time() + 1800
    );

    // Conversation logger.
    $conversation_logger_written = FALSE;
    if ($this->conversationLogger) {
      $this->conversationLogger->logExchange(
        $conversation_id,
        $user_message,
        $response['message'] ?? '',
        'office_location_followup',
        'office_location',
        $request_id
      );
      $conversation_logger_written = TRUE;
    }
    $this->langfuseTracer?->endSpan([
      'conversation_persisted' => TRUE,
      'history_length_saved' => count($server_history),
      'selection_state_saved' => FALSE,
      'conversation_logger_written' => $conversation_logger_written,
      'ab_assignments_saved' => FALSE,
    ]);

    $langfuse_output = $this->buildLangfuseOutputPayload(
      (string) ($response['message'] ?? ''),
      (string) ($response['type'] ?? 'unknown'),
      $response['reason_code'] ?? NULL,
    );
    $office_trace_metadata = array_merge($langfuse_base_metadata, [
      'intent_type' => 'office_location_followup',
      'intent_source' => 'followup_slot_fill',
      'turn_type' => TurnClassifier::classifyTurn($user_message, $server_history, time()),
      'history_length' => count($server_history),
      'response_type' => $response['type'] ?? 'unknown',
      'reason_code' => $response['reason_code'] ?? NULL,
      'followup_type' => 'office_location',
      'office_followup_branch' => 'resolved',
      'fallback_path' => 'office_followup_resolved',
    ]);
    $this->langfuseTracer?->addEvent('request.complete', array_merge(
      $office_trace_metadata,
      $langfuse_output['metadata'],
    ));
    $this->langfuseTracer?->addEvent('response.finalize', array_merge(
      $office_trace_metadata,
      [
        'status_code' => 200,
      ],
      $langfuse_output['metadata'],
    ));
    $this->langfuseTracer?->endTrace(
      output: $langfuse_output['display'],
      metadata: array_merge(
        $office_trace_metadata,
        [
          'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
          'success' => TRUE,
        ],
        $langfuse_output['metadata'],
      ),
    );

    return $this->monitoredJsonResponse(
      $request,
      PerformanceMonitor::ENDPOINT_MESSAGE,
      $response,
      200,
      [],
      $request_id,
      TRUE,
      'message.office_followup_resolved',
    );
  }

  /**
   * Handles an unresolved office follow-up with clarification.
   *
   * @param array $all_offices
   *   All ILAS offices keyed by slug.
   * @param string $user_message
   *   The user's message.
   * @param string $conversation_id
   *   The conversation UUID.
   * @param array $server_history
   *   The conversation history.
   * @param string $request_id
   *   The per-request correlation ID.
   * @param bool $debug_mode
   *   Whether debug mode is enabled.
   * @param array|null $debug_meta
   *   Debug metadata array or NULL.
   * @param array $langfuse_base_metadata
   *   Shared Langfuse trace metadata accumulated before the follow-up branch.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with all offices for clarification.
   */
  protected function handleOfficeFollowUpClarify(Request $request, array $all_offices, string $user_message, string $conversation_id, array $server_history, string $request_id, bool $debug_mode, ?array $debug_meta, float $start_time, array $langfuse_base_metadata = []): JsonResponse {
    $offices_list = [];
    foreach ($all_offices as $office) {
      $offices_list[] = [
        'name' => $office['name'],
        'phone' => $office['phone'],
        'url' => $office['url'],
      ];
    }

    $response = [
      'type' => 'office_location_clarify',
      'response_mode' => 'clarify',
      'message' => $this->t("I wasn't able to identify that location. Here are our five offices \u{2014} which is closest to you?"),
      'offices' => $offices_list,
      'primary_action' => [
        'label' => $this->t('View All Offices'),
        'url' => '/contact/offices',
      ],
      'secondary_actions' => [],
      'reason_code' => 'office_followup_clarify',
      'request_id' => $request_id,
    ];

    if ($debug_mode) {
      $debug_meta['intent_selected'] = 'office_location_followup';
      $debug_meta['intent_source'] = 'followup_slot_fill';
      $debug_meta['final_action'] = 'office_location_clarify';
      $debug_meta['reason_code'] = 'office_followup_clarify';
      $debug_meta['processing_stages'][] = 'followup_office_clarify';
      $response['_debug'] = $debug_meta;
    }

    // Log analytics.
    $this->langfuseTracer?->startSpan('analytics.persist', [
      'intent_type' => 'office_location_followup',
    ]);
    $this->analyticsLogger->log('office_location_followup_miss', 'unresolved');
    $this->langfuseTracer?->endSpan([
      'event_count' => 1,
      'no_answer_logged' => FALSE,
    ], [
      'events' => ['office_location_followup_miss'],
    ]);

    // Store conversation turn.
    $this->langfuseTracer?->startSpan('conversation.persist', [
      'has_conversation_id' => TRUE,
    ]);
    $server_history[] = [
      'role' => 'user',
      'text' => PiiRedactor::redactForStorage($user_message, 200),
      'intent' => 'office_location_followup_miss',
      'safety_flags' => $this->getUrgencySignalsForHistory($user_message, $debug_meta),
      'timestamp' => time(),
    ];
    $server_history = array_slice($server_history, -10);
    $cache_data = $server_history;
    if ($request->hasSession() && $request->getSession()->isStarted()) {
      $cache_data['_session_fp'] = hash('sha256', $request->getSession()->getId());
    }
    $this->conversationCache->set(
      'ilas_conv:' . $conversation_id,
      $cache_data,
      time() + 1800
    );

    // Conversation logger.
    $conversation_logger_written = FALSE;
    if ($this->conversationLogger) {
      $this->conversationLogger->logExchange(
        $conversation_id,
        $user_message,
        $response['message'] ?? '',
        'office_location_followup_miss',
        'office_location_clarify',
        $request_id
      );
      $conversation_logger_written = TRUE;
    }
    $this->langfuseTracer?->endSpan([
      'conversation_persisted' => TRUE,
      'history_length_saved' => count($server_history),
      'selection_state_saved' => FALSE,
      'conversation_logger_written' => $conversation_logger_written,
      'ab_assignments_saved' => FALSE,
    ]);

    $langfuse_output = $this->buildLangfuseOutputPayload(
      (string) ($response['message'] ?? ''),
      (string) ($response['type'] ?? 'unknown'),
      $response['reason_code'] ?? NULL,
    );
    $office_trace_metadata = array_merge($langfuse_base_metadata, [
      'intent_type' => 'office_location_followup',
      'intent_source' => 'followup_slot_fill',
      'turn_type' => TurnClassifier::classifyTurn($user_message, $server_history, time()),
      'history_length' => count($server_history),
      'response_type' => $response['type'] ?? 'unknown',
      'reason_code' => $response['reason_code'] ?? NULL,
      'followup_type' => 'office_location_clarify',
      'office_followup_branch' => 'clarify',
      'fallback_path' => 'office_followup_clarify',
    ]);
    $this->langfuseTracer?->addEvent('request.complete', array_merge(
      $office_trace_metadata,
      $langfuse_output['metadata'],
    ));
    $this->langfuseTracer?->addEvent('response.finalize', array_merge(
      $office_trace_metadata,
      [
        'status_code' => 200,
      ],
      $langfuse_output['metadata'],
    ));
    $this->langfuseTracer?->endTrace(
      output: $langfuse_output['display'],
      metadata: array_merge(
        $office_trace_metadata,
        [
          'duration_ms' => (microtime(TRUE) - $start_time) * 1000,
          'success' => TRUE,
        ],
        $langfuse_output['metadata'],
      ),
    );

    return $this->monitoredJsonResponse(
      $request,
      PerformanceMonitor::ENDPOINT_MESSAGE,
      $response,
      200,
      [],
      $request_id,
      TRUE,
      'message.office_followup_clarify',
    );
  }

  /**
   * Health check endpoint for monitoring.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with health status.
   */
  public function health() {
    $status = 'healthy';
    $checks = [];
    $httpCode = 200;
    $container = \Drupal::getContainer();
    $checks['proxy_trust'] = $this->inspectRequestTrust($this->currentDiagnosticsRequest());
    $sloDefinitions = ($container && $container->has('ilas_site_assistant.slo_definitions'))
      ? $container->get('ilas_site_assistant.slo_definitions')
      : NULL;

    if ($this->performanceMonitor) {
      $summary = $this->performanceMonitor->getSummary();
      // Judge health on the SLO sample (time-bounded, denials left out), the
      // same sample SloAlertService alerts on.
      $summary = is_array($summary['slo'] ?? NULL) ? $summary['slo'] : $summary;
      $sloSampleSufficient = (bool) ($summary['sufficient_sample'] ?? TRUE);
      $status = $summary['status'] === 'insufficient_sample' ? 'healthy' : $summary['status'];
      $checks['slo_sample_size'] = $summary['sample_size'] ?? 0;
      $checks['latency_p95_ms'] = $summary['p95'];
      $checks['error_rate_pct'] = $summary['error_rate'];
      $checks['availability_pct'] = $summary['availability_pct'] ?? max(0, 100 - (float) $summary['error_rate']);
      $checks['throughput_per_min'] = $summary['throughput_per_min'];

      if (str_starts_with($status, 'degraded')) {
        $status = 'degraded';
        $httpCode = 503;
      }

      if ($sloDefinitions) {
        $checks['slo_targets'] = [
          'availability_target_pct' => $sloDefinitions->getAvailabilityTargetPct(),
          'latency_p95_target_ms' => $sloDefinitions->getLatencyP95TargetMs(),
          'error_rate_target_pct' => $sloDefinitions->getErrorRateTargetPct(),
        ];
        if ($sloSampleSufficient && $checks['availability_pct'] < $checks['slo_targets']['availability_target_pct']) {
          $status = 'degraded';
          $httpCode = 503;
        }
      }
    }

    $checks['faq_index'] = $this->faqIndex ? 'ok' : 'unavailable';
    $checks['intent_router'] = $this->intentRouter ? 'ok' : 'unavailable';

    // Cron health check.
    if ($container && $container->has('ilas_site_assistant.cron_health_tracker') && $sloDefinitions) {
      $cronHealth = $container->get('ilas_site_assistant.cron_health_tracker')
        ->getHealthStatus($sloDefinitions);
      $checks['cron'] = $cronHealth;
      if ($cronHealth['status'] !== 'healthy') {
        $status = 'degraded';
        $httpCode = 503;
      }
    }

    // Queue health check.
    if ($container && $container->has('ilas_site_assistant.queue_health_monitor') && $sloDefinitions) {
      $queueMonitor = $container->get('ilas_site_assistant.queue_health_monitor');
      $queueHealth = $queueMonitor->getQueueHealthStatus($sloDefinitions);
      $queueHealth['export'] = $queueMonitor->getExportOutcomeSummary();
      $checks['queue'] = $queueHealth;
      if ($queueHealth['status'] !== 'healthy') {
        $status = 'degraded';
        $httpCode = 503;
      }
    }

    if ($this->sourceGovernance) {
      $source_governance = $this->sourceGovernance->getSnapshot();
      $checks['source_governance'] = $source_governance;
      if (($source_governance['status'] ?? 'unknown') === 'degraded') {
        $status = 'degraded';
        $httpCode = 503;
      }
    }

    if ($this->vectorIndexHygiene) {
      $vector_index_hygiene = $this->vectorIndexHygiene->getSnapshot();
      $checks['vector_index_hygiene'] = $vector_index_hygiene;
      if (($vector_index_hygiene['status'] ?? 'unknown') === 'degraded') {
        $status = 'degraded';
        $httpCode = 503;
      }
    }

    if ($this->retrievalConfiguration) {
      $retrieval_configuration = $this->retrievalConfiguration->getHealthSnapshot();
      $checks['retrieval_configuration'] = $retrieval_configuration;
      if (($retrieval_configuration['status'] ?? 'unknown') === 'degraded') {
        $status = 'degraded';
        $httpCode = 503;
      }
    }

    if ($status !== 'healthy' && $status !== 'degraded') {
      $httpCode = 503;
    }

    return $this->jsonResponse([
      'status' => $status,
      'timestamp' => date('c'),
      'checks' => $checks,
    ], $httpCode);
  }

  /**
   * Detailed metrics endpoint for monitoring dashboards.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with detailed metrics.
   */
  public function metrics() {
    if (!$this->performanceMonitor) {
      return $this->jsonResponse([
        'error' => 'Performance monitoring not enabled',
      ], 503);
    }

    $summary = $this->performanceMonitor->getSummary();

    $container = \Drupal::getContainer();
    $sloDefinitions = ($container && $container->has('ilas_site_assistant.slo_definitions'))
      ? $container->get('ilas_site_assistant.slo_definitions')
      : NULL;

    $response = [
      'timestamp' => date('c'),
      'metrics' => $summary,
      'proxy_trust' => $this->inspectRequestTrust($this->currentDiagnosticsRequest()),
      'thresholds' => [
        'availability_pct' => $sloDefinitions ? $sloDefinitions->getAvailabilityTargetPct() : 99.5,
        'p95_latency_ms' => $sloDefinitions ? $sloDefinitions->getLatencyP95TargetMs() : PerformanceMonitor::THRESHOLD_P95_MS,
        'p99_latency_ms' => $sloDefinitions ? $sloDefinitions->getLatencyP99TargetMs() : 5000,
        'error_rate_pct' => $sloDefinitions ? $sloDefinitions->getErrorRateTargetPct() : PerformanceMonitor::THRESHOLD_ERROR_RATE * 100,
        'error_budget_window_hours' => $sloDefinitions ? $sloDefinitions->getErrorBudgetWindowHours() : 168,
        'cron_max_age_seconds' => $sloDefinitions ? $sloDefinitions->getCronMaxAgeSeconds() : 7200,
        'cron_expected_cadence_seconds' => $sloDefinitions ? $sloDefinitions->getCronExpectedCadenceSeconds() : 3600,
        'queue_max_depth' => $sloDefinitions ? $sloDefinitions->getQueueMaxDepth() : 10000,
        'queue_max_age_seconds' => $sloDefinitions ? $sloDefinitions->getQueueMaxAgeSeconds() : 3600,
      ],
    ];

    if ($container && $container->has('ilas_site_assistant.cron_health_tracker') && $sloDefinitions) {
      $response['cron'] = $container->get('ilas_site_assistant.cron_health_tracker')
        ->getHealthStatus($sloDefinitions);
    }

    // Add queue metrics if available.
    if ($container && $container->has('ilas_site_assistant.queue_health_monitor') && $sloDefinitions) {
      $queueMonitor = $container->get('ilas_site_assistant.queue_health_monitor');
      $response['queue'] = $queueMonitor->getQueueHealthStatus($sloDefinitions);
      $response['queue']['export'] = $queueMonitor->getExportOutcomeSummary();
    }

    if ($this->sourceGovernance) {
      $source_governance = $this->sourceGovernance->getSnapshot();
      $response['metrics']['source_governance'] = [
        'status' => $source_governance['status'] ?? 'unknown',
        'total' => $source_governance['total'] ?? 0,
        'stale' => $source_governance['stale'] ?? 0,
        'unknown' => $source_governance['unknown'] ?? 0,
        'missing_source_url' => $source_governance['missing_source_url'] ?? 0,
        'never_reviewed' => $source_governance['never_reviewed'] ?? 0,
        'stale_ratio_pct' => $source_governance['stale_ratio_pct'] ?? 0.0,
        'unknown_ratio_pct' => $source_governance['unknown_ratio_pct'] ?? 0.0,
        'missing_source_url_ratio_pct' => $source_governance['missing_source_url_ratio_pct'] ?? 0.0,
        'min_observations' => $source_governance['min_observations'] ?? 0,
        'min_observations_met' => $source_governance['min_observations_met'] ?? FALSE,
        'last_alert_at' => $source_governance['last_alert_at'] ?? NULL,
        'next_alert_eligible_at' => $source_governance['next_alert_eligible_at'] ?? NULL,
        'cooldown_seconds_remaining' => $source_governance['cooldown_seconds_remaining'] ?? 0,
        'by_source_class' => $source_governance['by_source_class'] ?? [],
        'by_retrieval_method' => $source_governance['by_retrieval_method'] ?? [],
      ];
      $response['thresholds']['source_governance'] = $source_governance['thresholds'] ?? [];
    }

    if ($this->vectorIndexHygiene) {
      $vector_index_hygiene = $this->vectorIndexHygiene->getSnapshot();
      $response['metrics']['vector_index_hygiene'] = [
        'status' => $vector_index_hygiene['status'] ?? 'unknown',
        'policy_version' => $vector_index_hygiene['policy_version'] ?? 'p2_del_03_v1',
        'refresh_mode' => $vector_index_hygiene['refresh_mode'] ?? 'incremental',
        'recorded_at' => $vector_index_hygiene['recorded_at'] ?? NULL,
        'totals' => $vector_index_hygiene['totals'] ?? [],
        'indexes' => $vector_index_hygiene['indexes'] ?? [],
        'last_alert_at' => $vector_index_hygiene['last_alert_at'] ?? NULL,
        'next_alert_eligible_at' => $vector_index_hygiene['next_alert_eligible_at'] ?? NULL,
        'cooldown_seconds_remaining' => $vector_index_hygiene['cooldown_seconds_remaining'] ?? 0,
      ];
      $response['thresholds']['vector_index_hygiene'] = $vector_index_hygiene['thresholds'] ?? [];
    }

    if ($this->sessionBootstrapGuard) {
      $session_bootstrap = $this->sessionBootstrapGuard->getSnapshot();
      $response['metrics']['session_bootstrap'] = [
        'window_started_at' => $session_bootstrap['window_started_at'] ?? NULL,
        'recorded_at' => $session_bootstrap['recorded_at'] ?? NULL,
        'new_session_requests' => $session_bootstrap['new_session_requests'] ?? 0,
        'rate_limited_requests' => $session_bootstrap['rate_limited_requests'] ?? 0,
        'last_new_session_at' => $session_bootstrap['last_new_session_at'] ?? NULL,
        'last_rate_limited_at' => $session_bootstrap['last_rate_limited_at'] ?? NULL,
      ];
      $response['thresholds']['session_bootstrap'] = $session_bootstrap['thresholds'] ?? [];
    }

    $costControlSummary = $this->llmEnhancer->getCostControlSummary();
    if (is_array($costControlSummary)) {
      $response['metrics']['cost_control'] = [
        'daily_calls' => $costControlSummary['daily_calls'] ?? 0,
        'monthly_calls' => $costControlSummary['monthly_calls'] ?? 0,
        'cache_hits' => $costControlSummary['cache_hits'] ?? 0,
        'cache_misses' => $costControlSummary['cache_misses'] ?? 0,
        'cache_requests' => $costControlSummary['cache_requests'] ?? 0,
        'cache_hit_rate' => $costControlSummary['cache_hit_rate'] ?? NULL,
        'kill_switch_active' => $costControlSummary['kill_switch_active'] ?? FALSE,
        'sample_rate' => $costControlSummary['sample_rate'] ?? 1.0,
        'calls_by_operation' => is_array($costControlSummary['calls_by_operation'] ?? NULL) ? $costControlSummary['calls_by_operation'] : [],
        'estimated_cost_usd_daily' => (float) ($costControlSummary['estimated_cost_usd_daily'] ?? 0.0),
        'estimated_cost_usd_monthly' => (float) ($costControlSummary['estimated_cost_usd_monthly'] ?? 0.0),
      ];
      $response['thresholds']['cost_control'] = [
        'daily_call_limit' => $costControlSummary['daily_limit'] ?? 0,
        'monthly_call_limit' => $costControlSummary['monthly_limit'] ?? 0,
        'cache_hit_rate_target' => $costControlSummary['cache_hit_rate_target'] ?? 0.0,
        'per_ip_hourly_call_limit' => $costControlSummary['per_ip_hourly_call_limit'] ?? 0,
        'per_ip_window_seconds' => $costControlSummary['per_ip_window_seconds'] ?? 0,
      ];
    }

    return $this->jsonResponse($response);
  }

  /**
   * Assembles formal response contract fields for 200-response paths.
   *
   * Adds confidence, citations[], and decision_reason to the response data.
   * These fields surface existing internal signals as formal contract fields.
   *
   * @param array $response
   *   The response data array being built.
   * @param array|null $gate_decision
   *   The FallbackGate decision array, or NULL for deterministic early exits.
   * @param string $path_type
   *   The pipeline path type: 'safety', 'oos', 'policy', or 'normal'.
   *
   * @return array
   *   The response data with contract fields added.
   */
  private function assembleContractFields(array $response, ?array $gate_decision, string $path_type): array {
    // confidence: normalized float 0-1, always present on 200 responses.
    $response['confidence'] = $this->normalizeContractConfidence($response, $gate_decision, $path_type);

    // citations: prefer ResponseGrounder sources; derive safely from results when needed.
    $response['citations'] = $this->normalizeContractCitations($response);

    // PHARD-03: Downgrade confidence for citation-required types missing citations.
    $response_type = $response['type'] ?? 'unknown';
    if (in_array($response_type, ResponseGrounder::CITATION_REQUIRED_TYPES, TRUE)
        && empty($response['citations'])
        && !empty($response['results'])) {
      $response['confidence'] = min($response['confidence'], 0.3);
    }

    // AFRP-20: Apply freshness enforcement confidence cap.
    // Set by ResponseGrounder::enforceFreshnessPolicy() for citation-required
    // types with stale or unknown-freshness citations.
    if (isset($response['_freshness_confidence_cap'])) {
      $response['confidence'] = min($response['confidence'], (float) $response['_freshness_confidence_cap']);
      unset($response['_freshness_confidence_cap']);
    }

    // decision_reason: human-readable string from reason codes or path defaults.
    $response['decision_reason'] = $this->normalizeContractDecisionReason($response, $gate_decision, $path_type);

    // PHARD-03: Append citations_unavailable to decision_reason when applicable.
    if (in_array($response_type, ResponseGrounder::CITATION_REQUIRED_TYPES, TRUE)
        && empty($response['citations'])
        && !empty($response['results'])) {
      $response['decision_reason'] .= '; citations_unavailable';
    }

    // PHARD-03: a refusal decided upstream keeps its contract values; the
    // gate decision describes the answer that was withheld, not the refusal.
    if ($response_type === 'clarify_no_grounding') {
      $response['confidence'] = 0.0;
      $response['decision_reason'] = (string) ($response['_grounding_refusal_reason'] ?? 'answerable_type_no_citations_low_confidence');
      unset($response['_grounding_refusal_reason']);
    }

    return $response;
  }

  /**
   * PHARD-03: refuses an answerable response that has nothing to cite.
   *
   * Refuses when the type requires citations, none can be derived, and the
   * contract confidence is at or below 0.5. Curated pack answers cite their
   * own canonical page (see buildPackCitation()), so they are only refused
   * when the pack entry has no usable URL.
   *
   * @param array $response
   *   The response to evaluate and, when refused, rewrite.
   * @param array|null $gate_decision
   *   The fallback gate decision (confidence source).
   * @param string $user_message
   *   The user's message (selects Spanish refusal copy).
   * @param string $request_id
   *   The request ID for analytics/log correlation.
   * @param bool $is_eval_traffic
   *   TRUE for promptfoo/eval requests, which must not inflate the counter.
   * @param array|null $assembled
   *   The already-assembled contract, when available. Omit to evaluate a
   *   side-effect-free preview (the response's own internal flags are kept
   *   for the real assembly).
   */
  private function applyGroundingRefusal(array $response, ?array $gate_decision, string $user_message, string $request_id, bool $is_eval_traffic = FALSE, ?array $assembled = NULL): array {
    if (!in_array($response['type'] ?? '', ResponseGrounder::CITATION_REQUIRED_TYPES, TRUE)) {
      return $response;
    }

    $contract = $assembled ?? $this->assembleContractFields($response, $gate_decision, 'normal');
    if (!empty($contract['citations']) || ($contract['confidence'] ?? 0) > 0.5) {
      return $response;
    }

    // Distinguish "retrieval failed" from "retrieval found nothing": an index
    // outage must not read as a content gap.
    $retrieval_degraded = !empty($response['_retrieval_degraded']);
    $refusal_reason = $retrieval_degraded
      ? 'answerable_type_no_citations_retrieval_degraded'
      : 'answerable_type_no_citations_low_confidence';
    if ($retrieval_degraded) {
      $this->logger->warning('[@request_id] Grounding refusal while retrieval was degraded (@type): @detail', [
        '@request_id' => $request_id,
        '@type' => $response['type'] ?? 'unknown',
        '@detail' => (string) $response['_retrieval_degraded'],
      ]);
    }

    $response['message'] = ResponseBuilder::looksLikeSpanish($user_message)
      ? (string) $this->t('No encontré información específica sobre ese tema. Para ayuda con su situación, llame a nuestra Línea de Consejos Legales o solicite ayuda legal gratuita. / For help, please call our Legal Advice Line or apply for help.')
      : (string) $this->t("I wasn't able to find specific information on that topic. For help with your situation, please call our Legal Advice Line or apply for help.");
    $response['type'] = 'clarify_no_grounding';
    $response['confidence'] = 0.0;
    $response['decision_reason'] = $refusal_reason;
    $response['_grounding_refusal_reason'] = $refusal_reason;
    if (!empty($response['generation']['used'])) {
      $response['generation'] = ['used' => FALSE, 'reason' => 'grounding_refusal'];
    }
    if (!$is_eval_traffic) {
      $this->analyticsLogger->log('grounding_refusal', $request_id);
    }

    return $response;
  }

  /**
   * Normalizes response confidence to a finite float in [0, 1].
   */
  private function normalizeContractConfidence(array $response, ?array $gate_decision, string $path_type): float {
    $raw_confidence = $gate_decision['confidence'] ?? ($response['confidence'] ?? NULL);

    if (!is_numeric($raw_confidence)) {
      // Deterministic hard-route paths default to full confidence.
      if (in_array($path_type, ['safety', 'oos', 'policy'], TRUE)) {
        return 1.0;
      }
      return 0.0;
    }

    $confidence = (float) $raw_confidence;
    if (!is_finite($confidence)) {
      if (in_array($path_type, ['safety', 'oos', 'policy'], TRUE)) {
        return 1.0;
      }
      return 0.0;
    }

    return round(max(0.0, min(1.0, $confidence)), 4);
  }

  /**
   * Normalizes citations from sources, with safe fallback derivation.
   */
  private function normalizeContractCitations(array $response): array {
    $citations = $this->deriveContractCitations($response);
    if ($citations === []) {
      $curated_citation = $this->buildPackCitation($response) ?? $this->buildOwnPageCitation($response);
      if ($curated_citation !== NULL) {
        $citations[] = $curated_citation;
      }
    }
    return $citations;
  }

  /**
   * Builds the citation for a reply about reaching ILAS.
   *
   * How to apply, who qualifies, the offices, the Legal Advice Line, the
   * services overview and other page-pointing replies are written text about
   * one page of the site, and that page is their source. Unless the question
   * names a legal topic they are not given search results (see
   * RetrievalAugmenter): a search on the visitor's sentence attached pages
   * that had nothing to do with the reply and, when those pages were old, an
   * out-of-date notice under it.
   *
   * The page is the one the reply's main button opens. When that button
   * leaves the site (the online application), it is the reply's own URL.
   * A clarifying question ("How would you like to reach us?") states nothing
   * and cites nothing.
   */
  private function buildOwnPageCitation(array $response): ?array {
    if (!in_array($response['type'] ?? '', self::OWN_PAGE_CITATION_TYPES, TRUE)) {
      return NULL;
    }
    if (($response['response_mode'] ?? '') === 'clarify') {
      return NULL;
    }
    $action = is_array($response['primary_action'] ?? NULL) ? $response['primary_action'] : [];
    $pages = [
      [$action['url'] ?? NULL, $action['label'] ?? NULL],
      [$response['url'] ?? NULL, $response['cta'] ?? NULL],
    ];
    foreach ($pages as [$raw_url, $label]) {
      $url = $this->sanitizeCitationUrl(is_string($raw_url) ? $raw_url : NULL);
      if ($url === NULL) {
        continue;
      }
      $citation = ['url' => $url, 'source' => 'own_page', 'supported' => TRUE];
      // A label may be a translatable string object.
      $title = is_string($label) || $label instanceof \Stringable ? trim((string) $label) : '';
      return $title !== '' ? ['title' => $title] + $citation : $citation;
    }
    return NULL;
  }

  /**
   * Builds the citation for a curated Top Intents pack answer.
   *
   * Pack answer text describes the pack's own canonical page, so that page is
   * the answer's source even when retrieval returns nothing (empty index,
   * outage, low vector scores). ResponseBuilder marks pack answers with an
   * `intent_pack_*` reason code.
   */
  private function buildPackCitation(array $response): ?array {
    if (!str_starts_with((string) ($response['reason_code'] ?? ''), 'intent_pack_')) {
      return NULL;
    }
    $action = $response['primary_action'] ?? NULL;
    if (!is_array($action)) {
      return NULL;
    }
    $url = $this->sanitizeCitationUrl($action['url'] ?? NULL);
    if ($url === NULL) {
      return NULL;
    }

    $citation = ['url' => $url, 'source' => 'curated_pack'];
    if (!empty($action['label']) && is_string($action['label'])) {
      $citation = ['title' => $action['label']] + $citation;
    }
    $topic = $this->resolveCitationTopic($citation, $url);
    if ($topic !== NULL) {
      $citation['topic'] = $topic;
    }
    return $citation;
  }

  /**
   * Derives citations from grounded sources, then from retrieval results.
   */
  private function deriveContractCitations(array $response): array {
    if (!empty($response['sources']) && is_array($response['sources'])) {
      $citations = [];
      foreach ($response['sources'] as $item) {
        if (!is_array($item)) {
          continue;
        }

        $url = $this->sanitizeCitationUrl($item['url'] ?? NULL);
        if ($url === NULL) {
          continue;
        }

        $item['url'] = $url;
        if (empty($item['topic'])) {
          $topic = $this->resolveCitationTopic($item, $url);
          if ($topic !== NULL) {
            $item['topic'] = $topic;
          }
        }
        $citations[] = $item;
      }

      return $citations;
    }

    if (empty($response['results']) || !is_array($response['results'])) {
      return [];
    }

    $citations = [];
    foreach ($response['results'] as $result) {
      if (!is_array($result)) {
        continue;
      }

      $title = NULL;
      if (!empty($result['title']) && is_string($result['title'])) {
        $title = $result['title'];
      }
      elseif (!empty($result['question']) && is_string($result['question'])) {
        $title = $result['question'];
      }

      $url = NULL;
      if (!empty($result['source_url']) && is_string($result['source_url'])) {
        $url = $result['source_url'];
      }
      elseif (!empty($result['url']) && is_string($result['url'])) {
        $url = $result['url'];
      }
      $url = $this->sanitizeCitationUrl($url);

      $source = NULL;
      if (!empty($result['source_class']) && is_string($result['source_class'])) {
        $source = $result['source_class'];
      }
      elseif (!empty($result['source']) && is_string($result['source'])) {
        $source = $result['source'];
      }

      if ($url === NULL) {
        continue;
      }

      $citation = [];
      if ($title !== NULL) {
        $citation['title'] = $title;
      }
      if ($url !== NULL) {
        $citation['url'] = $url;
      }
      if ($source !== NULL) {
        $citation['source'] = $source;
      }
      // Topic resolution: prefer explicit fields on the result, then taxonomy
      // term name, then derive from URL slug. Keeps the citation contract
      // assertable by promptfoo's `expected_topic` matcher.
      $topic = $this->resolveCitationTopic($result, $url);
      if ($topic !== NULL) {
        $citation['topic'] = $topic;
      }
      $topic_id = $this->resolveCitationTopicId($result);
      if ($topic_id !== NULL) {
        $citation['topic_id'] = $topic_id;
      }
      $citations[] = $citation;
    }

    return $citations;
  }

  /**
   * Resolves a topic label for a citation/result row.
   *
   * Priority: explicit topic field on the row → taxonomy term name → URL
   * slug heuristic. Returns NULL when no topic could be derived.
   */
  private function resolveCitationTopic(array $row, ?string $url): ?string {
    foreach (['topic', 'topic_name', 'category', 'taxonomy_topic', 'service_area'] as $key) {
      if (!empty($row[$key]) && is_string($row[$key])) {
        return strtolower(trim($row[$key]));
      }
      if (!empty($row[$key]) && is_array($row[$key])) {
        $first = reset($row[$key]);
        if (is_string($first) && $first !== '') {
          return strtolower(trim($first));
        }
      }
    }

    // Walk known taxonomy field names that may carry a topic label.
    foreach (['field_topics', 'field_service_areas', 'field_service_area', 'field_tags'] as $field_key) {
      if (!empty($row[$field_key])) {
        $value = $row[$field_key];
        if (is_string($value)) {
          return strtolower(trim($value));
        }
        if (is_array($value)) {
          foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
              return strtolower(trim($item));
            }
            if (is_array($item) && !empty($item['name']) && is_string($item['name'])) {
              return strtolower(trim($item['name']));
            }
          }
        }
      }
    }

    // URL-slug fallback: known canonical paths reveal the topic. Order
    // matters — more specific slugs first.
    $url_lower = strtolower((string) ($url ?? ($row['url'] ?? $row['source_url'] ?? '')));
    static $slug_topics = [
      'eviction' => 'eviction',
      'tenant' => 'tenant',
      'housing' => 'housing',
      'foreclosure' => 'foreclosure',
      'security-deposit' => 'deposit',
      'deposit' => 'deposit',
      'custody' => 'custody',
      'guardianship' => 'guardianship',
      'divorce' => 'divorce',
      'family' => 'family',
      'protection-order' => 'protection',
      'domestic-violence' => 'protection',
      'protection' => 'protection',
      'benefits' => 'benefits',
      'ssi' => 'benefits',
      'social-security' => 'benefits',
      'medicaid' => 'benefits',
      'snap' => 'benefits',
      'unemployment' => 'benefits',
      'consumer' => 'debt',
      'debt' => 'debt',
      'wage' => 'employment',
      'migrant' => 'employment',
      'employment' => 'employment',
    ];
    foreach ($slug_topics as $slug => $topic) {
      if (str_contains($url_lower, $slug)) {
        return $topic;
      }
    }

    // Source-class fallback (`faq_lexical_eviction` → `eviction`).
    $source_class = is_string($row['source_class'] ?? NULL) ? strtolower($row['source_class']) : '';
    foreach ($slug_topics as $slug => $topic) {
      if (str_contains($source_class, str_replace('-', '_', $slug))) {
        return $topic;
      }
    }

    return NULL;
  }

  /**
   * Resolves a stable topic identifier (taxonomy term ID or slug).
   */
  private function resolveCitationTopicId(array $row): ?string {
    foreach (['topic_id', 'term_id', 'category_id'] as $key) {
      if (!empty($row[$key])) {
        return (string) $row[$key];
      }
    }
    return NULL;
  }

  /**
   * Applies the authoritative citation URL allowlist.
   */
  private function sanitizeCitationUrl(mixed $url): ?string {
    if (!$this->sourceGovernance || !is_string($url)) {
      return NULL;
    }

    return $this->sourceGovernance->sanitizeCitationUrl($url);
  }

  /**
   * Normalizes decision reason from reason code descriptions or path defaults.
   */
  private function normalizeContractDecisionReason(array $response, ?array $gate_decision, string $path_type): string {
    $reason_code = $response['reason_code'] ?? ($gate_decision['reason_code'] ?? NULL);
    if (is_string($reason_code) && $reason_code !== '') {
      $descriptions = FallbackGate::getReasonCodeDescriptions();
      return $descriptions[$reason_code] ?? $reason_code;
    }

    $path_reasons = [
      'safety' => 'Safety classification triggered immediate routing',
      'oos' => 'Request classified as outside service scope',
      'policy' => 'Policy filter triggered immediate routing',
    ];
    return $path_reasons[$path_type] ?? 'Deterministic routing';
  }

  /**
   * Evaluates whether a /track request presents an approved write proof.
   *
   * Origin is authoritative when present. Referer is the fallback when Origin
   * is absent. A session-bound X-CSRF-Token is recovery-only and may be used
   * only when both browser headers are missing.
   *
   * @return array{allowed: bool, mode: string, code?: string, message?: string}
   *   Proof evaluation result.
   */
  private function evaluateTrackWriteProof(Request $request): array {
    if ($request->headers->has('Origin')) {
      $origin = trim((string) $request->headers->get('Origin', ''));
      if ($this->isSameOriginUrl($origin, $request)) {
        return [
          'allowed' => TRUE,
          'mode' => 'origin',
        ];
      }

      return [
        'allowed' => FALSE,
        'mode' => 'origin',
        'code' => 'track_origin_mismatch',
        'message' => 'Origin header must match the site origin.',
      ];
    }

    if ($request->headers->has('Referer')) {
      $referer = trim((string) $request->headers->get('Referer', ''));
      if ($this->isSameOriginUrl($referer, $request)) {
        return [
          'allowed' => TRUE,
          'mode' => 'referer',
        ];
      }

      return [
        'allowed' => FALSE,
        'mode' => 'referer',
        'code' => 'track_origin_mismatch',
        'message' => 'Referer header must match the site origin.',
      ];
    }

    if (!$request->headers->has('X-CSRF-Token')) {
      return [
        'allowed' => FALSE,
        'mode' => 'missing_browser_proof',
        'code' => 'track_proof_missing',
        'message' => 'Same-origin browser proof is required for tracking requests.',
      ];
    }

    if ($this->isValidTrackFallbackToken($request->headers->get('X-CSRF-Token'))) {
      return [
        'allowed' => TRUE,
        'mode' => 'csrf_fallback',
      ];
    }

    return [
      'allowed' => FALSE,
      'mode' => 'csrf_fallback',
      'code' => 'track_proof_invalid',
      'message' => 'The tracking recovery token is invalid or expired.',
    ];
  }

  /**
   * Returns TRUE when a header URL matches the current request origin.
   */
  private function isSameOriginUrl(string $value, Request $request): bool {
    if ($value === '' || $value === 'null') {
      return FALSE;
    }

    $parsed = parse_url($value);
    if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
      return FALSE;
    }

    $request_scheme = strtolower($request->getScheme());
    $request_host = strtolower($request->getHost());
    $request_port = $request->getPort();
    $request_port = $request_port ?: ($request_scheme === 'https' ? 443 : 80);

    $parsed_scheme = strtolower((string) $parsed['scheme']);
    $parsed_host = strtolower((string) $parsed['host']);
    $parsed_port = $parsed['port'] ?? ($parsed_scheme === 'https' ? 443 : ($parsed_scheme === 'http' ? 80 : NULL));

    return $parsed_scheme === $request_scheme
      && $parsed_host === $request_host
      && $parsed_port === $request_port;
  }

  /**
   * Validates the recovery-only CSRF token accepted for /track fallback.
   */
  private function isValidTrackFallbackToken(?string $csrf_token): bool {
    if ($csrf_token === NULL || $csrf_token === '' || $this->csrfTokenGenerator === NULL) {
      return FALSE;
    }

    return $this->csrfTokenGenerator->validate($csrf_token, CsrfRequestHeaderAccessCheck::TOKEN_KEY)
      || $this->csrfTokenGenerator->validate($csrf_token, 'rest');
  }

}
