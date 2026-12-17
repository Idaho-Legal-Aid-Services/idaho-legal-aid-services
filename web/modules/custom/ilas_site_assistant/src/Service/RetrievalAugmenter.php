<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Attaches retrieval results to template-only responses (retrieve-first).
 *
 * Navigation, topic, service-area, and escalation responses historically
 * carried no retrieval results, so grounding, citations, and the public
 * retrieval contract stayed empty even when the site had topical content.
 * This service runs retrieval for those response types and attaches results
 * WITHOUT replacing the template message — downstream grounding and contract
 * assembly then operate on real evidence.
 *
 * Behavior contract:
 * - Never replaces or rewrites 'message'; only adds 'results'.
 * - Fails open: any retrieval error returns the response unchanged.
 * - Config-gated by retrieve_first.enabled (instant kill-switch) and
 *   retrieve_first.intent_types.
 */
class RetrievalAugmenter {

  /**
   * Escalation classes eligible for supplemental retrieval.
   *
   * Refusal-style safety classes (wrongdoing, criminal, prompt injection,
   * PII, legal advice, document drafting) must never carry retrieval
   * supplements — refusals stay minimal by design. Only informational
   * emergencies where topical documents genuinely help the user are listed,
   * each with a curated retrieval query.
   */
  protected const ESCALATION_RETRIEVAL_QUERIES = [
    SafetyClassifier::CLASS_EVICTION_EMERGENCY => 'eviction notice tenant rights',
    SafetyClassifier::CLASS_DV_EMERGENCY => 'protection order domestic violence',
  ];

  /**
   * Response types that get results only when the question names a topic.
   *
   * These replies tell the visitor how to reach ILAS: how to apply, who
   * qualifies, the Legal Advice Line, the offices, the services overview,
   * the donation page. Without a topic the search query is the visitor's
   * sentence alone, and the search attaches whatever shares a word with it:
   * "How do I apply for help?" got Social Security, Medicaid and Personal
   * Safety. With a topic (the routed service area, a matched topic term, or
   * a legal topic named in the question, as in "how do I apply for
   * guardianship of my grandchild") the results are about that topic.
   * Without one, the reply cites its own page
   * (AssistantApiController::buildOwnPageCitation()).
   */
  protected const TOPIC_HINT_REQUIRED_TYPES = [
    'navigation',
    'apply_cta',
    'eligibility',
    'services',
    'services_overview',
    'office_location',
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected FaqIndex $faqIndex,
    protected ResourceFinder $resourceFinder,
    protected LoggerInterface $logger,
    protected ?TopIntentsPack $topIntentsPack = NULL,
  ) {
  }

  /**
   * Whether the response should receive retrieve-first augmentation.
   *
   * @param array $response
   *   The intent-processed response.
   * @param array $intent
   *   The routed intent (source of the topic hint).
   * @param string $user_message
   *   The visitor's question (a legal topic named in it is a topic hint).
   *
   * @return bool
   *   TRUE when augmentation is enabled, the response type is configured,
   *   no retrieval results are attached yet, and a type that needs a topic
   *   has one.
   */
  public function applies(array $response, array $intent = [], string $user_message = ''): bool {
    $settings = $this->getSettings();
    if (empty($settings['enabled'])) {
      return FALSE;
    }
    if (!empty($response['results'])) {
      return FALSE;
    }
    $types = $settings['intent_types'] ?? [];
    $type = $response['type'] ?? '';
    if (!is_array($types) || !in_array($type, $types, TRUE)) {
      return FALSE;
    }
    if (in_array($type, self::TOPIC_HINT_REQUIRED_TYPES, TRUE) && $this->topicHint($response, $intent, $user_message) === NULL) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Attaches retrieval results to a template-only response.
   *
   * @param array $response
   *   The intent-processed response (results empty).
   * @param array $intent
   *   The routed intent (used for topical query hints).
   * @param string $user_message
   *   The raw user message (query fallback).
   * @param array $early_retrieval
   *   FAQ hits from the gate's early retrieval pass, reused to avoid a
   *   duplicate FAQ query.
   *
   * @return array
   *   The response with 'results' and 'retrieval_supplemented' attached,
   *   or unchanged on failure / no matches.
   */
  public function augment(array $response, array $intent, string $user_message, array $early_retrieval = []): array {
    try {
      $settings = $this->getSettings();
      $max_results = max(1, (int) ($settings['max_results'] ?? 3));
      $query = $this->buildTopicalQuery($response, $intent, $user_message);
      if ($query === '') {
        return $response;
      }

      $resources = $this->resourceFinder->findResources($query, $max_results);
      // Retrieval genuinely ran — record the attempt even when it found
      // nothing, so meta.retrieval.attempted reflects reality.
      $response['retrieval_attempted'] = TRUE;
      $merged = $this->mergeResults($early_retrieval, $resources, $max_results, $user_message);
      if ($merged === []) {
        // ResourceFinder fails open to an empty list; carry its reason so an
        // outage is not mistaken for a content gap (internal flag, stripped
        // by the controller).
        $degraded_reason = $this->resourceFinder->getLastRetrievalDegradedReason();
        if ($degraded_reason !== NULL) {
          $response['_retrieval_degraded'] = $degraded_reason;
        }
        return $response;
      }

      $response['results'] = $merged;
      $response['retrieval_supplemented'] = TRUE;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Retrieve-first augmentation failed (@type): @class @error_signature', [
        '@type' => $response['type'] ?? 'unknown',
        '@class' => get_class($e),
        '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
      ]);
      // Internal flag (stripped by the controller): lets the grounding
      // refusal tell a retrieval failure apart from a genuine content gap.
      $response['_retrieval_degraded'] = get_class($e);
    }
    return $response;
  }

  /**
   * Returns the curated retrieval query for an escalation safety class.
   *
   * @param array $safety_classification
   *   The safety classification array (class, requires_refusal, ...).
   *
   * @return string|null
   *   The retrieval query, or NULL when the class is refusal-style or not
   *   eligible for supplemental retrieval.
   */
  public function escalationQueryFor(array $safety_classification): ?string {
    if (!empty($safety_classification['requires_refusal'])) {
      return NULL;
    }
    $settings = $this->getSettings();
    if (empty($settings['enabled']) || !in_array('escalation', $settings['intent_types'] ?? [], TRUE)) {
      return NULL;
    }
    $class = (string) ($safety_classification['class'] ?? '');
    return self::ESCALATION_RETRIEVAL_QUERIES[$class] ?? NULL;
  }

  /**
   * Attaches retrieval results to a safety-escalation response.
   *
   * Safety copy always wins: the message, actions, and safety metadata are
   * never touched; results are appended additively and any failure returns
   * the response unchanged.
   */
  public function augmentEscalation(array $response_data, array $safety_classification): array {
    $query = $this->escalationQueryFor($safety_classification);
    if ($query === NULL || !empty($response_data['results'])) {
      return $response_data;
    }
    try {
      $settings = $this->getSettings();
      $max_results = max(1, (int) ($settings['max_results'] ?? 3));
      $results = $this->resourceFinder->findResources($query, $max_results);
      $response_data['retrieval_attempted'] = TRUE;
      if ($results === []) {
        return $response_data;
      }
      $response_data['results'] = array_slice(array_values($results), 0, $max_results);
      $response_data['retrieval_supplemented'] = TRUE;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Escalation retrieval augmentation failed (@safety_class): @class @error_signature', [
        '@safety_class' => $safety_classification['class'] ?? 'unknown',
        '@class' => get_class($e),
        '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
      ]);
    }
    return $response_data;
  }

  /**
   * Builds the retrieval query, preferring topical hints over raw input.
   */
  protected function buildTopicalQuery(array $response, array $intent, string $user_message): string {
    $hint = $this->topicHint($response, $intent, $user_message);
    $message = trim($user_message);
    if ($hint === NULL) {
      return $message;
    }
    // Combine the hint with the user message so retrieval sees both the
    // resolved topic and the user's own phrasing.
    if ($message !== '' && mb_stripos($message, $hint) === FALSE) {
      return $hint . ' ' . $message;
    }
    return $message !== '' ? $message : $hint;
  }

  /**
   * Returns the topic the reply is about, or NULL when it has none.
   *
   * A matched topic term, the reply's topic, the routed service area, or a
   * legal topic named in the visitor's question.
   */
  protected function topicHint(array $response, array $intent, string $user_message = ''): ?string {
    $hints = [
      $intent['matched_synonym'] ?? NULL,
      $response['topic']['name'] ?? NULL,
      $response['topic_name'] ?? NULL,
      isset($intent['area']) ? str_replace('_', ' ', (string) $intent['area']) : NULL,
    ];
    foreach ($hints as $hint) {
      if (is_string($hint) && trim($hint) !== '') {
        return trim($hint);
      }
    }
    return $this->topicNamedIn($user_message);
  }

  /**
   * Returns the legal topic term a question names, or NULL.
   *
   * The term is a synonym of one of the topic entries (`topic_*`) in the
   * Top Intents pack: "guardianship", "divorce", "eviction". Entries about
   * reaching ILAS (apply, eligibility, donations, services) are not topics.
   * The longest matching term wins, so "eviction notice" beats "notice".
   */
  protected function topicNamedIn(string $user_message): ?string {
    $message = mb_strtolower(trim($user_message));
    if ($this->topIntentsPack === NULL || $message === '') {
      return NULL;
    }
    $named = NULL;
    foreach ($this->topIntentsPack->getAllKeys() as $key) {
      if (!str_starts_with((string) $key, 'topic_')) {
        continue;
      }
      foreach ($this->topIntentsPack->findMatchingSynonyms((string) $key, $message) as $term) {
        if ($named === NULL || mb_strlen($term) > mb_strlen($named)) {
          $named = $term;
        }
      }
    }
    return $named;
  }

  /**
   * Merges FAQ and resource results, capped at the configured maximum.
   *
   * Resource results lead when the user asked for a document-like thing
   * (forms, guides, packets); FAQ results lead otherwise. Duplicate URLs
   * are dropped.
   */
  protected function mergeResults(array $faq_results, array $resource_results, int $max_results, string $user_message): array {
    $resource_leading = (bool) preg_match('/\b(form|forms|packet|guide|guides|document|pdf|resource|resources)\b/i', $user_message);
    $ordered = $resource_leading
      ? array_merge(array_values($resource_results), array_values($faq_results))
      : array_merge(array_values($faq_results), array_values($resource_results));

    $merged = [];
    $seen_urls = [];
    foreach ($ordered as $item) {
      if (!is_array($item)) {
        continue;
      }
      $url = (string) ($item['url'] ?? '');
      $dedupe_key = $url !== '' ? $url : (string) ($item['id'] ?? count($merged));
      if (isset($seen_urls[$dedupe_key])) {
        continue;
      }
      $seen_urls[$dedupe_key] = TRUE;
      $merged[] = $item;
      if (count($merged) >= $max_results) {
        break;
      }
    }
    return $merged;
  }

  /**
   * Returns the retrieve_first settings block.
   */
  protected function getSettings(): array {
    $settings = $this->configFactory->get('ilas_site_assistant.settings')->get('retrieve_first');
    return is_array($settings) ? $settings : [];
  }

}
