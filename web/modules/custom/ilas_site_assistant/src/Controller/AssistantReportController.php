<?php

namespace Drupal\ilas_site_assistant\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use Drupal\ilas_site_assistant\Service\ObservabilityPayloadMinimizer;
use Drupal\ilas_site_assistant\Service\QueueHealthMonitor;
use Drupal\ilas_site_assistant\Service\RuntimeTruthSnapshotBuilder;
use Drupal\ilas_site_assistant\Service\SloDefinitions;
use Drupal\ilas_site_assistant\Service\SourceGovernanceService;
use Drupal\ilas_site_assistant\Service\TopicResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Controller for Site Assistant admin reports.
 */
class AssistantReportController extends ControllerBase {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * The topic resolver.
   *
   * @var \Drupal\ilas_site_assistant\Service\TopicResolver
   */
  protected $topicResolver;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The runtime truth snapshot builder.
   *
   * @var \Drupal\ilas_site_assistant\Service\RuntimeTruthSnapshotBuilder
   */
  protected RuntimeTruthSnapshotBuilder $snapshotBuilder;

  /**
   * The queue health monitor.
   *
   * @var \Drupal\ilas_site_assistant\Service\QueueHealthMonitor
   */
  protected QueueHealthMonitor $queueHealthMonitor;

  /**
   * The SLO definitions service.
   *
   * @var \Drupal\ilas_site_assistant\Service\SloDefinitions
   */
  protected SloDefinitions $sloDefinitions;

  /**
   * The source governance service (freshness policy).
   *
   * @var \Drupal\ilas_site_assistant\Service\SourceGovernanceService|null
   */
  protected ?SourceGovernanceService $sourceGovernance;

  /**
   * Node bundles the assistant can cite, keyed to their governance class.
   *
   * Resource nodes are cited directly; the others host FAQ/accordion
   * paragraphs whose citations inherit the host node's freshness.
   */
  protected const REVIEWABLE_BUNDLES = [
    'resource' => 'resource_lexical',
    'standard_page' => 'faq_lexical',
    'legal_content' => 'faq_lexical',
    'get_involved' => 'faq_lexical',
    'donate' => 'faq_lexical',
  ];

  /**
   * Upper bound on nodes loaded for the review queue.
   */
  protected const REVIEW_QUEUE_LIMIT = 500;

  /**
   * Constructs an AssistantReportController object.
   */
  public function __construct(
    Connection $database,
    DateFormatterInterface $date_formatter,
    TopicResolver $topic_resolver,
    ConfigFactoryInterface $config_factory,
    RuntimeTruthSnapshotBuilder $snapshot_builder,
    QueueHealthMonitor $queue_health_monitor,
    SloDefinitions $slo_definitions,
    ?SourceGovernanceService $source_governance = NULL,
    protected ?AssistantSwitch $assistantSwitch = NULL,
  ) {
    $this->database = $database;
    $this->dateFormatter = $date_formatter;
    $this->topicResolver = $topic_resolver;
    $this->configFactory = $config_factory;
    $this->snapshotBuilder = $snapshot_builder;
    $this->queueHealthMonitor = $queue_health_monitor;
    $this->sloDefinitions = $slo_definitions;
    $this->sourceGovernance = $source_governance;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('date.formatter'),
      $container->get('ilas_site_assistant.topic_resolver'),
      $container->get('config.factory'),
      $container->get('ilas_site_assistant.runtime_truth_snapshot_builder'),
      $container->get('ilas_site_assistant.queue_health_monitor'),
      $container->get('ilas_site_assistant.slo_definitions'),
      $container->has('ilas_site_assistant.source_governance')
        ? $container->get('ilas_site_assistant.source_governance')
        : NULL,
      $container->get('ilas_site_assistant.switch'),
    );
  }

  /**
   * Renders the admin report page.
   *
   * @return array
   *   A render array.
   */
  public function report() {
    $build = [];

    if ($this->assistantSwitch?->isOff()) {
      $build['chat_off'] = [
        '#theme' => 'status_messages',
        '#weight' => -30,
        '#message_list' => ['warning' => [$this->t('The chat is turned off. Every visitor gets the same fixed reply.')]],
        '#status_headings' => ['warning' => $this->t('Warning message')],
      ];
    }
    if ($this->assistantSwitch && $this->currentUser()->hasPermission('administer ilas site assistant')) {
      $build['switch_link'] = [
        '#type' => 'link',
        '#title' => $this->t('On/off switch, alert emails and incident steps'),
        '#weight' => -20,
        '#url' => Url::fromRoute('ilas_site_assistant.admin.switch'),
        '#prefix' => '<p>',
        '#suffix' => '</p>',
      ];
    }
    // The state of the switch is not in configuration, so no cache tag
    // says when it changes.
    $build['#cache']['max-age'] = 0;

    // Summary stats.
    $build['summary'] = [
      '#type' => 'details',
      '#title' => $this->t('Summary Statistics'),
      '#open' => TRUE,
    ];

    $build['summary']['table'] = $this->buildSummaryTable();

    // Top topics.
    $build['topics'] = [
      '#type' => 'details',
      '#title' => $this->t('Top Topics Selected'),
      '#open' => TRUE,
    ];

    $build['topics']['table'] = $this->buildTopTopicsTable();

    // Top destinations.
    $build['destinations'] = [
      '#type' => 'details',
      '#title' => $this->t('Top Resource Links Clicked'),
      '#open' => TRUE,
    ];

    $build['destinations']['table'] = $this->buildTopDestinationsTable();

    // Quality signals.
    $build['quality'] = [
      '#type' => 'details',
      '#title' => $this->t('Quality Signals'),
      '#open' => TRUE,
    ];

    $build['quality']['description'] = [
      '#markup' => '<p>' . $this->t('Failure-mode event counts. Rising trends indicate retrieval, safety, or grounding degradation.') . '</p>',
    ];

    $build['quality']['table'] = $this->buildQualitySignalsTable();

    // User feedback.
    $build['feedback'] = [
      '#type' => 'details',
      '#title' => $this->t('User Feedback'),
      '#open' => TRUE,
    ];

    $build['feedback']['summary'] = $this->buildFeedbackSummaryTable();
    $build['feedback']['breakdown'] = $this->buildFeedbackBreakdownTable();

    // Runtime truth status.
    $build['runtime_truth_status'] = [
      '#type' => 'details',
      '#title' => $this->t('Runtime Truth Status'),
      '#open' => TRUE,
      '#weight' => -10,
    ];

    $build['runtime_truth_status']['content'] = $this->buildRuntimeTruthStatusSection();

    // Source freshness review queue (PHP-9Z): the work list behind the
    // stale-ratio alert. Content ops attests currency with the "Last
    // reviewed" field instead of making cosmetic edits.
    $build['source_freshness'] = [
      '#type' => 'details',
      '#title' => $this->t('Source freshness (content review queue)'),
      '#open' => TRUE,
      '#weight' => -5,
    ];
    $build['source_freshness']['description'] = [
      '#markup' => '<p>' . $this->t('Pages the assistant can cite, per language. A page is <em>stale</em> when neither an edit nor a review attestation is newer than the freshness window. To attest that a page is still accurate, open it, set <strong>Last reviewed</strong> in the Content review sidebar, and <strong>publish</strong> (a draft revision is invisible to the assistant). Set it separately on each translation. Do not make cosmetic edits to reset the clock.') . '</p>',
    ];
    $build['source_freshness']['table'] = $this->buildSourceFreshnessTable();

    // Review loop.
    $build['review_loop'] = [
      '#type' => 'details',
      '#title' => $this->t('Review Loop'),
      '#open' => TRUE,
    ];

    $build['review_loop']['content'] = $this->buildReviewLoopSection();

    return $build;
  }

  /**
   * Builds the source freshness review-queue table.
   *
   * One row per published translation of each citable node, stale first.
   *
   * @return array
   *   Render array (summary paragraph + table).
   */
  protected function buildSourceFreshnessTable(): array {
    if (!$this->sourceGovernance) {
      return ['#markup' => '<p>' . $this->t('Source governance service unavailable.') . '</p>'];
    }

    $now = time();
    $rows = [];
    $stale_count = 0;
    $never_reviewed_count = 0;

    try {
      $storage = $this->entityTypeManager()->getStorage('node');
      $nids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', array_keys(self::REVIEWABLE_BUNDLES), 'IN')
        ->condition('status', 1)
        ->sort('changed', 'ASC')
        ->range(0, self::REVIEW_QUEUE_LIMIT)
        ->execute();
      $nodes = $nids ? $storage->loadMultiple($nids) : [];
    }
    catch (\Throwable $e) {
      return ['#markup' => '<p>' . $this->t('Review queue unavailable: @error', ['@error' => ObservabilityPayloadMinimizer::exceptionSignature($e)]) . '</p>'];
    }

    foreach ($nodes as $node) {
      $bundle = $node->bundle();
      $max_age_days = $this->sourceGovernance->getMaxAgeDays(self::REVIEWABLE_BUNDLES[$bundle] ?? 'resource_lexical');

      foreach ($node->getTranslationLanguages() as $langcode => $language) {
        $translation = $node->getTranslation($langcode);
        if (!$translation->isPublished()) {
          continue;
        }
        $freshness = SourceGovernanceService::buildEntityFreshness($translation);
        $classification = SourceGovernanceService::classifyFreshness(
          $freshness['updated_at'],
          $freshness['reviewed_at'],
          $max_age_days,
          $now
        );

        $raw_review = NULL;
        if ($translation->hasField(SourceGovernanceService::REVIEW_FIELD) && !$translation->get(SourceGovernanceService::REVIEW_FIELD)->isEmpty()) {
          $raw_review = (string) ($translation->get(SourceGovernanceService::REVIEW_FIELD)->first()->getValue()['value'] ?? '');
        }
        if ($freshness['reviewed_at'] !== NULL) {
          $reviewed_label = $this->dateFormatter->format($freshness['reviewed_at'], 'custom', 'Y-m-d');
        }
        elseif ($raw_review !== NULL && $raw_review !== '') {
          $reviewed_label = $this->t('@date (future or invalid, ignored)', ['@date' => substr($raw_review, 0, 10)]);
        }
        else {
          $reviewed_label = $this->t('never');
          $never_reviewed_count++;
        }

        $is_stale = $classification['status'] === 'stale';
        if ($is_stale) {
          $stale_count++;
        }

        $rows[] = [
          'data' => [
            $translation->toLink($translation->label())->toString(),
            $bundle,
            $langcode,
            $freshness['updated_at'] ? $this->dateFormatter->format($freshness['updated_at'], 'custom', 'Y-m-d') : '—',
            $reviewed_label,
            $classification['age_days'] ?? '—',
            $classification['status'],
            $classification['basis'],
            $translation->toLink($this->t('Edit'), 'edit-form')->toString(),
          ],
          'class' => $is_stale ? ['color-error'] : [],
          '_sort' => [$is_stale ? 0 : 1, -(int) ($classification['age_days'] ?? 0)],
        ];
      }
    }

    usort($rows, static fn(array $a, array $b) => $a['_sort'] <=> $b['_sort']);
    foreach ($rows as &$row) {
      unset($row['_sort']);
    }
    unset($row);

    return [
      'summary' => [
        '#markup' => '<p><strong>' . $this->t('@stale stale of @total; @never never reviewed (window @days days).', [
          '@stale' => $stale_count,
          '@total' => count($rows),
          '@never' => $never_reviewed_count,
          '@days' => $this->sourceGovernance->getMaxAgeDays('resource_lexical'),
        ]) . '</strong></p>',
      ],
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Title'),
          $this->t('Type'),
          $this->t('Lang'),
          $this->t('Changed'),
          $this->t('Last reviewed'),
          $this->t('Age (days)'),
          $this->t('Status'),
          $this->t('Basis'),
          $this->t('Actions'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No citable published content found.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Builds the summary statistics table.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildSummaryTable() {
    $header = [
      $this->t('Metric'),
      $this->t('Last 7 Days'),
      $this->t('Last 30 Days'),
      $this->t('All Time'),
    ];

    $rows = [];

    // Chat opens.
    $rows[] = [
      $this->t('Chats Opened'),
      $this->getEventCount('chat_open', 7),
      $this->getEventCount('chat_open', 30),
      $this->getEventCount('chat_open', NULL),
    ];

    // Topics selected.
    $rows[] = [
      $this->t('Topics Selected'),
      $this->getEventCount('topic_selected', 7),
      $this->getEventCount('topic_selected', 30),
      $this->getEventCount('topic_selected', NULL),
    ];

    // Resource clicks.
    $rows[] = [
      $this->t('Resource Clicks'),
      $this->getEventCount('resource_click', 7),
      $this->getEventCount('resource_click', 30),
      $this->getEventCount('resource_click', NULL),
    ];

    // Apply clicks.
    $rows[] = [
      $this->t('Apply Clicks'),
      $this->getEventCount('apply_click', 7),
      $this->getEventCount('apply_click', 30),
      $this->getEventCount('apply_click', NULL),
    ];

    // Hotline clicks.
    $rows[] = [
      $this->t('Hotline Clicks'),
      $this->getEventCount('hotline_click', 7),
      $this->getEventCount('hotline_click', 30),
      $this->getEventCount('hotline_click', NULL),
    ];

    // No-answer queries.
    $rows[] = [
      $this->t('No-Answer Queries'),
      $this->getEventCount('no_answer', 7),
      $this->getEventCount('no_answer', 30),
      $this->getEventCount('no_answer', NULL),
    ];

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No data available yet.'),
    ];
  }

  /**
   * Builds the top topics table.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildTopTopicsTable() {
    $header = [
      $this->t('Topic'),
      $this->t('Count'),
    ];

    $query = $this->database->select('ilas_site_assistant_stats', 's')
      ->fields('s', ['event_value'])
      ->condition('event_type', 'topic_selected')
      ->groupBy('event_value')
      ->orderBy('total', 'DESC')
      ->range(0, 10);
    $query->addExpression('SUM(count)', 'total');

    $results = $query->execute()->fetchAll();
    $topics = $this->topicResolver->getAllTopics();

    $rows = [];
    foreach ($results as $row) {
      $label = $this->t('(unknown)');
      if ($row->event_value !== '' && isset($topics[(int) $row->event_value]['name'])) {
        $label = $topics[(int) $row->event_value]['name'] . ' (' . $row->event_value . ')';
      }
      elseif ($row->event_value !== '') {
        $label = $row->event_value;
      }

      $rows[] = [
        $label,
        $row->total,
      ];
    }

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No topic data available yet.'),
    ];
  }

  /**
   * Builds the top destinations table.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildTopDestinationsTable() {
    $header = [
      $this->t('URL Path'),
      $this->t('Count'),
    ];

    $query = $this->database->select('ilas_site_assistant_stats', 's')
      ->fields('s', ['event_value'])
      ->condition('event_type', 'resource_click')
      ->groupBy('event_value')
      ->orderBy('total', 'DESC')
      ->range(0, 10);
    $query->addExpression('SUM(count)', 'total');

    $results = $query->execute()->fetchAll();

    $rows = [];
    foreach ($results as $row) {
      $rows[] = [
        $row->event_value ?: $this->t('(unknown)'),
        $row->total,
      ];
    }

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No destination data available yet.'),
    ];
  }

  /**
   * Gets the count for an event type within a date range.
   *
   * @param string $event_type
   *   The event type.
   * @param int|null $days
   *   Number of days to look back, or NULL for all time.
   *
   * @return int
   *   The count.
   */
  protected function getEventCount(string $event_type, ?int $days) {
    $query = $this->database->select('ilas_site_assistant_stats', 's')
      ->condition('event_type', $event_type);
    $query->addExpression('SUM(count)', 'total');

    if ($days !== NULL) {
      $start_date = date('Y-m-d', strtotime("-{$days} days"));
      $query->condition('date', $start_date, '>=');
    }

    $result = $query->execute()->fetchField();
    return (int) $result;
  }

  /**
   * Builds the quality signals table.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildQualitySignalsTable() {
    $header = [
      $this->t('Signal'),
      $this->t('Last 7 Days'),
      $this->t('Last 30 Days'),
      $this->t('All Time'),
    ];

    $signals = [
      'no_answer' => $this->t('No-Answer Queries'),
      'generic_answer' => $this->t('Generic Answers'),
      'grounding_refusal' => $this->t('Grounding Refusals'),
      'safety_violation' => $this->t('Safety Violations'),
      'out_of_scope' => $this->t('Out-of-Scope'),
      'policy_violation' => $this->t('Policy Violations'),
      'repeated_message' => $this->t('Same Message Repeated'),
      'chat_off' => $this->t('Messages While the Chat Was Off'),
      'post_gen_safety_review_flag' => $this->t('Post-Gen: Review Flag'),
      'post_gen_safety_weak_grounding' => $this->t('Post-Gen: Weak Grounding'),
      'post_gen_stale_citations' => $this->t('Post-Gen: Stale Citations'),
    ];

    $rows = [];
    foreach ($signals as $event_type => $label) {
      $rows[] = [
        $label,
        $this->getEventCount($event_type, 7),
        $this->getEventCount($event_type, 30),
        $this->getEventCount($event_type, NULL),
      ];
    }

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No quality signal data available yet.'),
    ];
  }

  /**
   * Builds the feedback summary table.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildFeedbackSummaryTable() {
    $header = [
      $this->t('Metric'),
      $this->t('Last 7 Days'),
      $this->t('Last 30 Days'),
      $this->t('All Time'),
    ];

    $rows = [];

    $rows[] = [
      $this->t('Helpful'),
      $this->getEventCount('feedback_helpful', 7),
      $this->getEventCount('feedback_helpful', 30),
      $this->getEventCount('feedback_helpful', NULL),
    ];

    $rows[] = [
      $this->t('Not Helpful'),
      $this->getEventCount('feedback_not_helpful', 7),
      $this->getEventCount('feedback_not_helpful', 30),
      $this->getEventCount('feedback_not_helpful', NULL),
    ];

    // Satisfaction rate.
    $helpful_all = $this->getEventCount('feedback_helpful', NULL);
    $not_helpful_all = $this->getEventCount('feedback_not_helpful', NULL);
    $total_all = $helpful_all + $not_helpful_all;

    $helpful_7 = $this->getEventCount('feedback_helpful', 7);
    $not_helpful_7 = $this->getEventCount('feedback_not_helpful', 7);
    $total_7 = $helpful_7 + $not_helpful_7;

    $helpful_30 = $this->getEventCount('feedback_helpful', 30);
    $not_helpful_30 = $this->getEventCount('feedback_not_helpful', 30);
    $total_30 = $helpful_30 + $not_helpful_30;

    $rows[] = [
      $this->t('Satisfaction Rate'),
      $total_7 > 0 ? round($helpful_7 / $total_7 * 100) . '%' : $this->t('N/A'),
      $total_30 > 0 ? round($helpful_30 / $total_30 * 100) . '%' : $this->t('N/A'),
      $total_all > 0 ? round($helpful_all / $total_all * 100) . '%' : $this->t('N/A'),
    ];

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No feedback data available yet.'),
    ];
  }

  /**
   * Builds a feedback breakdown table by response type.
   *
   * @return array
   *   Render array for the table.
   */
  protected function buildFeedbackBreakdownTable() {
    $header = [
      $this->t('Response Type'),
      $this->t('Helpful'),
      $this->t('Not Helpful'),
      $this->t('Satisfaction'),
    ];

    // Gather helpful counts by response type.
    $helpful_query = $this->database->select('ilas_site_assistant_stats', 's')
      ->fields('s', ['event_value'])
      ->condition('event_type', 'feedback_helpful')
      ->groupBy('event_value');
    $helpful_query->addExpression('SUM(count)', 'total');
    $helpful_results = $helpful_query->execute()->fetchAllKeyed();

    // Gather not-helpful counts by response type.
    $not_helpful_query = $this->database->select('ilas_site_assistant_stats', 's')
      ->fields('s', ['event_value'])
      ->condition('event_type', 'feedback_not_helpful')
      ->groupBy('event_value');
    $not_helpful_query->addExpression('SUM(count)', 'total');
    $not_helpful_results = $not_helpful_query->execute()->fetchAllKeyed();

    // Merge and sort by total feedback volume.
    $response_types = array_unique(array_merge(array_keys($helpful_results), array_keys($not_helpful_results)));
    $merged = [];
    foreach ($response_types as $type) {
      $h = (int) ($helpful_results[$type] ?? 0);
      $nh = (int) ($not_helpful_results[$type] ?? 0);
      $merged[$type] = ['helpful' => $h, 'not_helpful' => $nh, 'total' => $h + $nh];
    }
    uasort($merged, function ($a, $b) {
      return $b['total'] - $a['total'];
    });

    $rows = [];
    $count = 0;
    foreach ($merged as $type => $data) {
      if ($count >= 10) {
        break;
      }
      $satisfaction = $data['total'] > 0 ? round($data['helpful'] / $data['total'] * 100) . '%' : $this->t('N/A');
      $rows[] = [
        $type ?: $this->t('(unknown)'),
        $data['helpful'],
        $data['not_helpful'],
        $satisfaction,
      ];
      $count++;
    }

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No per-type feedback data available yet.'),
    ];
  }

  /**
   * Builds the runtime-truth status section.
   *
   * Surfaces the effective runtime state of stored-versus-effective assistant
   * settings so admins can distinguish export state from live runtime behavior
   * without needing Drush access or exposing secrets.
   *
   * @return array
   *   Render array with runtime truth status.
   */
  protected function buildRuntimeTruthStatusSection() {
    $build = [];

    try {
      $snapshot = $this->snapshotBuilder->buildSnapshot();
    }
    catch (\Throwable $e) {
      $build['error'] = [
        '#markup' => '<p>' . $this->t('Unable to build runtime truth snapshot: @class @error_signature', [
          '@class' => get_class($e),
          '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
        ]) . '</p>',
      ];
      return $build;
    }

    $build['description'] = [
      '#markup' => '<p>' . $this->t('Effective runtime state as seen by the application. Stored config may differ because <code>settings.php</code>, runtime secrets, and service-level invariants can change behavior after export. Use <code>drush ilas:runtime-truth</code> for the full machine-readable snapshot.') . '</p>',
    ];

    $stored = $snapshot['exported_storage'] ?? [];
    $effective = $snapshot['effective_runtime'] ?? [];
    $runtimeSiteSettings = $snapshot['runtime_site_settings'] ?? [];
    $overrideChannels = $snapshot['override_channels'] ?? [];

    $header = [
      $this->t('Setting'),
      $this->t('Stored Config'),
      $this->t('Effective Runtime'),
      $this->t('Source of Truth'),
    ];

    $coreRows = [
      $this->buildStatusRow($this->t('Message Rate Limit / Minute'), $stored['rate_limit_per_minute'] ?? NULL, $effective['rate_limit_per_minute'] ?? NULL, $overrideChannels['rate_limit_per_minute'] ?? 'config export'),
      $this->buildStatusRow($this->t('Message Rate Limit / Hour'), $stored['rate_limit_per_hour'] ?? NULL, $effective['rate_limit_per_hour'] ?? NULL, $overrideChannels['rate_limit_per_hour'] ?? 'config export'),
      $this->buildStatusRow($this->t('Session Bootstrap / Minute'), $stored['session_bootstrap']['rate_limit_per_minute'] ?? NULL, $effective['session_bootstrap']['rate_limit_per_minute'] ?? NULL, $overrideChannels['session_bootstrap.rate_limit_per_minute'] ?? 'config export'),
      $this->buildStatusRow($this->t('Session Bootstrap / Hour'), $stored['session_bootstrap']['rate_limit_per_hour'] ?? NULL, $effective['session_bootstrap']['rate_limit_per_hour'] ?? NULL, $overrideChannels['session_bootstrap.rate_limit_per_hour'] ?? 'config export'),
      $this->buildStatusRow($this->t('Session Bootstrap Window (Hours)'), $stored['session_bootstrap']['observation_window_hours'] ?? NULL, $effective['session_bootstrap']['observation_window_hours'] ?? NULL, $overrideChannels['session_bootstrap.observation_window_hours'] ?? 'config export'),
      $this->buildStatusRow($this->t('Suggest Limit / Minute'), $stored['read_endpoint_rate_limits']['suggest']['rate_limit_per_minute'] ?? NULL, $effective['read_endpoint_rate_limits']['suggest']['rate_limit_per_minute'] ?? NULL, $overrideChannels['read_endpoint_rate_limits.suggest.rate_limit_per_minute'] ?? 'config export'),
      $this->buildStatusRow($this->t('Suggest Limit / Hour'), $stored['read_endpoint_rate_limits']['suggest']['rate_limit_per_hour'] ?? NULL, $effective['read_endpoint_rate_limits']['suggest']['rate_limit_per_hour'] ?? NULL, $overrideChannels['read_endpoint_rate_limits.suggest.rate_limit_per_hour'] ?? 'config export'),
      $this->buildStatusRow($this->t('FAQ Limit / Minute'), $stored['read_endpoint_rate_limits']['faq']['rate_limit_per_minute'] ?? NULL, $effective['read_endpoint_rate_limits']['faq']['rate_limit_per_minute'] ?? NULL, $overrideChannels['read_endpoint_rate_limits.faq.rate_limit_per_minute'] ?? 'config export'),
      $this->buildStatusRow($this->t('FAQ Limit / Hour'), $stored['read_endpoint_rate_limits']['faq']['rate_limit_per_hour'] ?? NULL, $effective['read_endpoint_rate_limits']['faq']['rate_limit_per_hour'] ?? NULL, $overrideChannels['read_endpoint_rate_limits.faq.rate_limit_per_hour'] ?? 'config export'),
      $this->buildStatusRow($this->t('Conversation Logging Enabled'), $stored['conversation_logging']['enabled'] ?? NULL, $effective['conversation_logging']['enabled'] ?? NULL, $overrideChannels['conversation_logging.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('Conversation Retention (Hours)'), $stored['conversation_logging']['retention_hours'] ?? NULL, $effective['conversation_logging']['retention_hours'] ?? NULL, $overrideChannels['conversation_logging.retention_hours'] ?? 'config export'),
      $this->buildStatusRow($this->t('Conversation Logging Redacts PII'), $stored['conversation_logging']['redact_pii'] ?? NULL, $effective['conversation_logging']['redact_pii'] ?? NULL, $overrideChannels['conversation_logging.redact_pii'] ?? 'config export'),
      $this->buildStatusRow($this->t('Conversation User Notice'), $stored['conversation_logging']['show_user_notice'] ?? NULL, $effective['conversation_logging']['show_user_notice'] ?? NULL, $overrideChannels['conversation_logging.show_user_notice'] ?? 'config export'),
      $this->buildStatusRow($this->t('LLM Enabled'), $stored['llm']['enabled'] ?? NULL, $effective['llm']['enabled'] ?? NULL, $overrideChannels['llm.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('LLM Runtime Ready'), $stored['llm']['runtime_ready'] ?? NULL, $effective['llm']['runtime_ready'] ?? NULL, $overrideChannels['llm.runtime_ready'] ?? 'config export'),
      $this->buildStatusRow($this->t('LLM Grounded Generation Enabled'), $stored['llm']['generation_enabled'] ?? NULL, $effective['llm']['generation_enabled'] ?? NULL, $overrideChannels['llm.generation.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('LLM Grounded Generation Runtime Ready'), $stored['llm']['generation_runtime_ready'] ?? NULL, $effective['llm']['generation_runtime_ready'] ?? NULL, $overrideChannels['llm.generation.runtime_ready'] ?? 'config export'),
      $this->buildStatusRow($this->t('Assistant Request-Time LLM Retired'), $stored['llm']['request_time_retired'] ?? NULL, $effective['llm']['request_time_retired'] ?? NULL, $overrideChannels['llm.request_time_retired'] ?? 'Assistant request-time LLM retirement contract'),
      $this->buildStatusRow($this->t('Assistant Google Generation Reachable'), $stored['llm']['google_generation_reachable'] ?? NULL, $effective['llm']['google_generation_reachable'] ?? NULL, $overrideChannels['llm.google_generation_reachable'] ?? 'Assistant request-time LLM retirement contract'),
      $this->buildStatusRow($this->t('Vector Search Enabled'), $stored['vector_search']['enabled'] ?? NULL, $effective['vector_search']['enabled'] ?? NULL, $overrideChannels['vector_search.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('Embeddings Provider'), $stored['embeddings']['provider_id'] ?? NULL, $effective['embeddings']['provider_id'] ?? NULL, $overrideChannels['embeddings.provider_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Embeddings Model'), $stored['embeddings']['model_id'] ?? NULL, $effective['embeddings']['model_id'] ?? NULL, $overrideChannels['embeddings.model_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Embeddings API Key Present'), $stored['embeddings']['api_key_present'] ?? NULL, $effective['embeddings']['api_key_present'] ?? NULL, $overrideChannels['embeddings.api_key_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Embeddings Runtime Ready'), $stored['embeddings']['runtime_ready'] ?? NULL, $effective['embeddings']['runtime_ready'] ?? NULL, $overrideChannels['embeddings.runtime_ready'] ?? 'config export'),
      $this->buildStatusRow($this->t('Voyage Enabled'), $stored['voyage']['enabled'] ?? NULL, $effective['voyage']['enabled'] ?? NULL, $overrideChannels['voyage.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('Voyage Runtime Ready'), $stored['voyage']['runtime_ready'] ?? NULL, $effective['voyage']['runtime_ready'] ?? NULL, $overrideChannels['voyage.runtime_ready'] ?? 'config export'),
      $this->buildStatusRow($this->t('Voyage Model'), $stored['voyage']['rerank_model'] ?? NULL, $effective['voyage']['rerank_model'] ?? NULL, $overrideChannels['voyage.rerank_model'] ?? 'config export'),
      $this->buildStatusRow($this->t('Voyage API Timeout'), $stored['voyage']['api_timeout'] ?? NULL, $effective['voyage']['api_timeout'] ?? NULL, $overrideChannels['voyage.api_timeout'] ?? 'config export'),
      $this->buildStatusRow($this->t('Voyage API Key Present'), $stored['voyage']['api_key_present'] ?? NULL, $effective['voyage']['api_key_present'] ?? NULL, $overrideChannels['voyage.api_key_present'] ?? 'config export'),
    ];

    $build['core_heading'] = [
      '#markup' => '<h4>' . $this->t('Core Assistant Controls') . '</h4>',
    ];
    $build['core_table'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $coreRows,
    ];

    $retrievalRows = [
      $this->buildStatusRow($this->t('FAQ Index ID'), $stored['retrieval']['faq_index_id'] ?? NULL, $effective['retrieval']['faq_index_id'] ?? NULL, $overrideChannels['retrieval.faq_index_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Resource Index ID'), $stored['retrieval']['resource_index_id'] ?? NULL, $effective['retrieval']['resource_index_id'] ?? NULL, $overrideChannels['retrieval.resource_index_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Resource Fallback Index ID'), $stored['retrieval']['resource_fallback_index_id'] ?? NULL, $effective['retrieval']['resource_fallback_index_id'] ?? NULL, $overrideChannels['retrieval.resource_fallback_index_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('FAQ Vector Index ID'), $stored['retrieval']['faq_vector_index_id'] ?? NULL, $effective['retrieval']['faq_vector_index_id'] ?? NULL, $overrideChannels['retrieval.faq_vector_index_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Resource Vector Index ID'), $stored['retrieval']['resource_vector_index_id'] ?? NULL, $effective['retrieval']['resource_vector_index_id'] ?? NULL, $overrideChannels['retrieval.resource_vector_index_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Service Area URL Health'), $stored['retrieval']['service_area_urls']['status'] ?? NULL, $effective['retrieval']['service_area_urls']['status'] ?? NULL, $overrideChannels['retrieval.service_area_urls.status'] ?? 'config export'),
      $this->buildStatusRow($this->t('LegalServer URL Present'), $stored['retrieval']['legalserver_online_application_url']['present'] ?? NULL, $effective['retrieval']['legalserver_online_application_url']['present'] ?? NULL, $overrideChannels['retrieval.legalserver_online_application_url.present'] ?? 'config export'),
      $this->buildStatusRow($this->t('LegalServer URL Uses HTTPS'), $stored['retrieval']['legalserver_online_application_url']['https'] ?? NULL, $effective['retrieval']['legalserver_online_application_url']['https'] ?? NULL, $overrideChannels['retrieval.legalserver_online_application_url.status'] ?? 'config export'),
      $this->buildStatusRow($this->t('LegalServer URL Has pid'), $stored['retrieval']['legalserver_online_application_url']['required_query_keys']['pid'] ?? NULL, $effective['retrieval']['legalserver_online_application_url']['required_query_keys']['pid'] ?? NULL, $overrideChannels['retrieval.legalserver_online_application_url.status'] ?? 'config export'),
      $this->buildStatusRow($this->t('LegalServer URL Has h'), $stored['retrieval']['legalserver_online_application_url']['required_query_keys']['h'] ?? NULL, $effective['retrieval']['legalserver_online_application_url']['required_query_keys']['h'] ?? NULL, $overrideChannels['retrieval.legalserver_online_application_url.status'] ?? 'config export'),
      $this->buildStatusRow($this->t('LegalServer URL Health'), $stored['retrieval']['legalserver_online_application_url']['status'] ?? NULL, $effective['retrieval']['legalserver_online_application_url']['status'] ?? NULL, $overrideChannels['retrieval.legalserver_online_application_url.status'] ?? 'config export'),
      $this->buildStatusRow($this->t('Retrieval Health'), $stored['retrieval']['health']['status'] ?? NULL, $effective['retrieval']['health']['status'] ?? NULL, $overrideChannels['retrieval.health.status'] ?? 'config export'),
    ];

    $build['retrieval_heading'] = [
      '#markup' => '<h4>' . $this->t('Retrieval and Runtime-only URL Status') . '</h4>',
    ];
    $build['retrieval_table'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $retrievalRows,
    ];

    $observabilityRows = [
      $this->buildStatusRow($this->t('Langfuse Enabled'), $stored['langfuse']['enabled'] ?? NULL, $effective['langfuse']['enabled'] ?? NULL, $overrideChannels['langfuse.enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Public Key Present'), $stored['langfuse']['public_key_present'] ?? NULL, $effective['langfuse']['public_key_present'] ?? NULL, $overrideChannels['langfuse.public_key_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Secret Key Present'), $stored['langfuse']['secret_key_present'] ?? NULL, $effective['langfuse']['secret_key_present'] ?? NULL, $overrideChannels['langfuse.secret_key_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Environment'), $stored['langfuse']['environment'] ?? NULL, $effective['langfuse']['environment'] ?? NULL, $overrideChannels['langfuse.environment'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Sample Rate'), $stored['langfuse']['sample_rate'] ?? NULL, $effective['langfuse']['sample_rate'] ?? NULL, $overrideChannels['langfuse.sample_rate'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Redacted Preview Enabled'), $stored['langfuse']['redacted_preview_enabled'] ?? NULL, $effective['langfuse']['redacted_preview_enabled'] ?? NULL, $overrideChannels['langfuse.redacted_preview_enabled'] ?? 'config export'),
      $this->buildStatusRow($this->t('Langfuse Redacted Preview Max Chars'), $stored['langfuse']['redacted_preview_max_chars'] ?? NULL, $effective['langfuse']['redacted_preview_max_chars'] ?? NULL, $overrideChannels['langfuse.redacted_preview_max_chars'] ?? 'config export'),
      $this->buildStatusRow($this->t('Sentry PHP DSN Present'), $stored['sentry']['client_key_present'] ?? NULL, $effective['sentry']['client_key_present'] ?? NULL, $overrideChannels['raven.settings.client_key_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Sentry Browser DSN Present'), $stored['sentry']['public_dsn_present'] ?? NULL, $effective['sentry']['public_dsn_present'] ?? NULL, $overrideChannels['raven.settings.public_dsn_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Sentry Environment'), $stored['sentry']['environment'] ?? NULL, $effective['sentry']['environment'] ?? NULL, $overrideChannels['raven.settings.environment'] ?? 'config export'),
      $this->buildStatusRow($this->t('Sentry Release'), $stored['sentry']['release'] ?? NULL, $effective['sentry']['release'] ?? NULL, $overrideChannels['raven.settings.release'] ?? 'config export'),
      $this->buildStatusRow($this->t('Sentry Browser Enabled'), $this->t('(runtime-only)'), $effective['sentry']['browser_enabled'] ?? NULL, $this->t('Rendered /assistant + runtime config')),
      $this->buildStatusRow($this->t('Sentry Report Dialog'), $this->t('(runtime-only)'), $effective['sentry']['show_report_dialog'] ?? NULL, $this->t('Rendered /assistant + runtime config')),
      $this->buildStatusRow($this->t('Pinecone Key Present'), $stored['pinecone']['key_present'] ?? NULL, $effective['pinecone']['key_present'] ?? NULL, $overrideChannels['key.key.pinecone_api_key.key_present'] ?? 'config export'),
      $this->buildStatusRow($this->t('Pinecone Runtime Ready'), $stored['pinecone']['runtime_ready'] ?? NULL, $effective['pinecone']['runtime_ready'] ?? NULL, $overrideChannels['pinecone.runtime_ready'] ?? 'config export'),
      $this->buildStatusRow($this->t('Google Tag Present'), $stored['google_analytics']['tag_present'] ?? NULL, $effective['google_analytics']['tag_present'] ?? NULL, $overrideChannels['google_tag_id'] ?? 'config export'),
      $this->buildStatusRow($this->t('Diagnostics Token Present'), $this->t('(runtime-only)'), $runtimeSiteSettings['diagnostics_token_present'] ?? NULL, $overrideChannels['ilas_assistant_diagnostics_token'] ?? 'runtime site setting'),
      $this->buildStatusRow($this->t('Debug Metadata Force Disable'), $this->t('(runtime-only)'), $runtimeSiteSettings['debug_metadata_force_disable'] ?? NULL, $overrideChannels['ilas_site_assistant_debug_metadata_force_disable'] ?? 'runtime site setting'),
    ];

    $build['observability_heading'] = [
      '#markup' => '<h4>' . $this->t('Observability and Integration Status') . '</h4>',
    ];
    $build['observability_table'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $observabilityRows,
    ];

    // Queue health.
    try {
      $queueHealth = $this->queueHealthMonitor->getQueueHealthStatus($this->sloDefinitions);
      $queueExport = $this->queueHealthMonitor->getExportOutcomeSummary();
      $queueRows = [];
      $queueRows[] = [
        $this->t('Queue Status'),
        htmlspecialchars($queueHealth['status'] ?? 'unknown', ENT_QUOTES, 'UTF-8'),
      ];
      $queueRows[] = [
        $this->t('Queue Depth'),
        (string) ($queueHealth['depth'] ?? 0),
      ];
      $queueRows[] = [
        $this->t('Utilization'),
        ($queueHealth['utilization_pct'] ?? 0) . '%',
      ];
      $queueRows[] = [
        $this->t('Max Depth (SLO)'),
        (string) ($queueHealth['max_depth'] ?? 0),
      ];

      if ($queueHealth['oldest_item_age_seconds'] !== NULL) {
        $queueRows[] = [
          $this->t('Oldest Item Age'),
          $this->t('@seconds seconds', ['@seconds' => $queueHealth['oldest_item_age_seconds']]),
        ];
      }

      $queueRows[] = [
        $this->t('Action Required'),
        $this->formatBool((bool) ($queueExport['action_required'] ?? FALSE)),
      ];

      $alertableTotals = $queueExport['alertable_loss_totals'] ?? [];
      $informationalTotals = $queueExport['informational_loss_totals'] ?? [];
      $queueRows[] = [
        $this->t('Alertable Loss Totals'),
        $this->t('@batches batches / @events events / @occurrences outcomes', [
          '@batches' => (int) ($alertableTotals['queue_items'] ?? 0),
          '@events' => (int) ($alertableTotals['event_count'] ?? 0),
          '@occurrences' => (int) ($alertableTotals['occurrences'] ?? 0),
        ]),
      ];
      $queueRows[] = [
        $this->t('Informational Loss Totals'),
        $this->t('@batches batches / @events events / @occurrences outcomes', [
          '@batches' => (int) ($informationalTotals['queue_items'] ?? 0),
          '@events' => (int) ($informationalTotals['event_count'] ?? 0),
          '@occurrences' => (int) ($informationalTotals['occurrences'] ?? 0),
        ]),
      ];

      $lastOutcome = $queueExport['last_outcome'] ?? NULL;
      if (is_array($lastOutcome) && !empty($lastOutcome['outcome'])) {
        $recordedAt = isset($lastOutcome['recorded_at'])
          ? $this->dateFormatter->format((int) $lastOutcome['recorded_at'], 'short')
          : (string) $this->t('Unknown');
        $queueRows[] = [
          $this->t('Last Loss/Outcome'),
          $this->t('@outcome at @time', [
            '@outcome' => (string) $lastOutcome['outcome'],
            '@time' => $recordedAt,
          ]),
        ];
      }

      $build['queue_heading'] = [
        '#markup' => '<h4>' . $this->t('Langfuse Export Queue') . '</h4>',
      ];

      $build['queue_table'] = [
        '#type' => 'table',
        '#header' => [$this->t('Metric'), $this->t('Value')],
        '#rows' => $queueRows,
      ];
    }
    catch (\Throwable $e) {
      $build['queue_error'] = [
        '#markup' => '<p>' . $this->t('Unable to read queue health: @class @error_signature', [
          '@class' => get_class($e),
          '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
        ]) . '</p>',
      ];
    }

    // Divergences.
    $divergences = $snapshot['divergences'] ?? [];
    if (!empty($divergences)) {
      $divHeader = [
        $this->t('Field'),
        $this->t('Stored Value'),
        $this->t('Effective Value'),
        $this->t('Authoritative Source'),
      ];

      $divRows = [];
      foreach ($divergences as $divergence) {
        $divRows[] = [
          htmlspecialchars($divergence['field'] ?? '', ENT_QUOTES, 'UTF-8'),
          $this->formatDivergenceValue($divergence['stored_value'] ?? NULL),
          $this->formatDivergenceValue($divergence['effective_value'] ?? NULL),
          htmlspecialchars($divergence['authoritative_source'] ?? '', ENT_QUOTES, 'UTF-8'),
        ];
      }

      $build['divergences_heading'] = [
        '#markup' => '<h4>' . $this->t('Config Divergences (Stored vs Effective)') . '</h4>',
      ];

      $build['divergences_description'] = [
        '#markup' => '<p>' . $this->t('These divergences are expected when <code>settings.php</code> runtime overrides are active. The effective value is the authoritative runtime state.') . '</p>',
      ];

      $build['divergences_table'] = [
        '#type' => 'table',
        '#header' => $divHeader,
        '#rows' => $divRows,
      ];
    }

    return $build;
  }

  /**
   * Builds one runtime-truth table row.
   */
  protected function buildStatusRow(string|\Stringable $label, mixed $stored, mixed $effective, string|\Stringable $source): array {
    return [
      htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8'),
      $this->formatDivergenceValue($stored),
      $this->formatDivergenceValue($effective),
      htmlspecialchars((string) $source, ENT_QUOTES, 'UTF-8'),
    ];
  }

  /**
   * Formats a boolean value for display.
   *
   * @param bool $value
   *   The boolean value.
   *
   * @return string
   *   'Yes' or 'No'.
   */
  protected function formatBool(bool $value): string {
    return $value ? (string) $this->t('Yes') : (string) $this->t('No');
  }

  /**
   * Formats a divergence value for display.
   *
   * @param mixed $value
   *   The value to format.
   *
   * @return string
   *   The formatted value.
   */
  protected function formatDivergenceValue(mixed $value): string {
    if (is_bool($value)) {
      return $this->formatBool($value);
    }
    if (is_string($value)) {
      return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
    if (is_numeric($value)) {
      return (string) $value;
    }
    return (string) $this->t('(empty)');
  }

  /**
   * Builds the review loop ownership section.
   *
   * @return array
   *   Render array with review loop info.
   */
  protected function buildReviewLoopSection() {
    $config = $this->configFactory->get('ilas_site_assistant.settings');
    $review = $config->get('review_loop') ?? [];

    $owner = $review['owner_role'] ?? $this->t('Not assigned');
    $cadence = $review['cadence'] ?? $this->t('Not defined');
    $scope = $review['scope'] ?? [];
    $escalation = $review['escalation_path'] ?? $this->t('Not defined');
    $artifact = $review['artifact_location'] ?? $this->t('Not defined');

    $scope_html = '';
    if (!empty($scope)) {
      $scope_html = '<ul>';
      foreach ($scope as $item) {
        $scope_html .= '<li>' . htmlspecialchars($item, ENT_QUOTES, 'UTF-8') . '</li>';
      }
      $scope_html .= '</ul>';
    }

    $html = '<dl>';
    $html .= '<dt><strong>' . $this->t('Owner Role') . '</strong></dt>';
    $html .= '<dd>' . htmlspecialchars((string) $owner, ENT_QUOTES, 'UTF-8') . '</dd>';
    $html .= '<dt><strong>' . $this->t('Review Cadence') . '</strong></dt>';
    $html .= '<dd>' . htmlspecialchars((string) $cadence, ENT_QUOTES, 'UTF-8') . '</dd>';
    $html .= '<dt><strong>' . $this->t('Review Scope') . '</strong></dt>';
    $html .= '<dd>' . ($scope_html ?: $this->t('Not defined')) . '</dd>';
    $html .= '<dt><strong>' . $this->t('Escalation Path') . '</strong></dt>';
    $html .= '<dd>' . htmlspecialchars((string) $escalation, ENT_QUOTES, 'UTF-8') . '</dd>';
    $html .= '<dt><strong>' . $this->t('Follow-Up Artifacts') . '</strong></dt>';
    $html .= '<dd><code>' . htmlspecialchars((string) $artifact, ENT_QUOTES, 'UTF-8') . '</code></dd>';
    $html .= '</dl>';

    return [
      '#markup' => $html,
    ];
  }

}
