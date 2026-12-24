<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\node\NodeInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\SearchApiException;
use Psr\Log\LoggerInterface;

/**
 * Finds passages of approved pages for a question, by vector search.
 *
 * One query against the passage vector index. Each match is a passage row;
 * its page is checked again at query time (still published, still a source,
 * not in the trash), so a row that outlived its page is never served. Results
 * use the shape FAQ results have, so the widget, the reply cards and the
 * answer step need no change: "question" is the item's title, "answer" the
 * passage text, "url" the page link with the item's anchor.
 *
 * Off unless passage_retrieval.mode is "on" and vector search is enabled.
 * Any failure is reported as a degraded outcome; the caller then answers the
 * way it did before passages existed.
 */
class PassageRetriever {

  /**
   * Passage retrieval is not used.
   */
  public const MODE_OFF = 'off';

  /**
   * Passage retrieval answers first; the earlier path is the fallback.
   */
  public const MODE_ON = 'on';

  /**
   * Source class of passage results in the retrieval contract.
   */
  public const SOURCE_CLASS = 'passage_vector';

  /**
   * Matches fetched per result wanted.
   *
   * Parts of one long item, and the runs of a page's own text, share a link;
   * only the best match per link is kept.
   */
  public const OVERFETCH = 3;

  /**
   * A vector query slower than this puts passage retrieval into backoff.
   */
  public const MAX_VECTOR_MS = 3500;

  /**
   * How long passage retrieval stays off after a failure.
   */
  public const VECTOR_BACKOFF_SECONDS = 120;

  /**
   * Cache id of the backoff marker.
   */
  public const VECTOR_BACKOFF_CACHE_ID = 'ilas_site_assistant.vector_backoff.passages';

  /**
   * Lowest similarity a passage match may have, unless configured otherwise.
   *
   * Passages have their own floor (passage_retrieval.min_score): their
   * embedded text differs from the FAQ index's, and on the reviewed question
   * set no right passage scored below 0.23, while the FAQ floor of 0.25 cut
   * right passages off.
   */
  public const DEFAULT_MIN_SCORE = 0.20;

  /**
   * Embeddings engine and dimensions the index must use.
   */
  public const EXPECTED_EMBEDDINGS_ENGINE = 'ilas_voyage__voyage-law-2';
  public const EXPECTED_DIMENSIONS = 1024;

  /**
   * Fields of a page that name its subject, for citations.
   */
  private const TOPIC_FIELDS = ['field_topics', 'field_tags', 'field_service_areas', 'field_service_area'];

  /**
   * Host pages looked up during this request, keyed by node id.
   *
   * @var array<int, array<string, mixed>|false>
   */
  protected array $hosts = [];

  /**
   * Constructs a PassageRetriever.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected CacheBackendInterface $cache,
    protected RetrievalConfigurationService $retrievalConfiguration,
    protected SourceEligibility $sourceEligibility,
    protected LoggerInterface $logger,
    protected ?SourceGovernanceService $sourceGovernance = NULL,
    protected ?QuestionVector $questionVector = NULL,
  ) {}

  /**
   * Returns the configured mode: MODE_ON or MODE_OFF.
   */
  public function mode(): string {
    $mode = $this->configFactory->get('ilas_site_assistant.settings')->get('passage_retrieval.mode');
    return $mode === self::MODE_ON ? self::MODE_ON : self::MODE_OFF;
  }

  /**
   * Tells whether passage retrieval is switched on.
   *
   * It needs vector search: with vector search off, it is off too.
   */
  public function isEnabled(): bool {
    if ($this->mode() !== self::MODE_ON) {
      return FALSE;
    }
    return !empty($this->configFactory->get('ilas_site_assistant.settings')->get('vector_search.enabled'));
  }

  /**
   * Searches the passages.
   *
   * @param string $query
   *   The question, as typed.
   * @param int $limit
   *   How many results to return.
   * @param string $langcode
   *   Language of the request; only passages in it are returned.
   *
   * @return array{attempted: bool, status: string, reason: string, elapsed_ms: int|null, cacheable: bool, items: array<int, array<string, mixed>>, vector_index_id: string|null, topk_requested: int}
   *   Outcome in the shape FaqIndex uses for its vector outcome. Status is
   *   "healthy" (items), "healthy_empty", "degraded" or "backoff".
   */
  public function search(string $query, int $limit, string $langcode): array {
    $limit = max(1, $limit);
    $fetch = $limit * self::OVERFETCH;
    $index_id = $this->retrievalConfiguration->getPassageVectorIndexId();

    $backoff_until = $this->backoffUntil();
    if ($backoff_until > time()) {
      return $this->outcome(FALSE, 'backoff', 'backoff_active', [], NULL, FALSE, $index_id, $fetch);
    }
    if ($index_id === NULL) {
      $this->logger->warning('Passage search skipped because no passage vector index is configured.');
      $this->activateBackoff();
      return $this->outcome(TRUE, 'degraded', 'index_id_unconfigured', [], NULL, FALSE, NULL, $fetch);
    }

    try {
      $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
      if (!$index instanceof IndexInterface || !$index->status()) {
        $this->logger->warning('Passage vector index @index is unavailable.', ['@index' => $index_id]);
        $this->activateBackoff();
        return $this->outcome(TRUE, 'degraded', 'index_unavailable', [], NULL, FALSE, $index_id, $fetch);
      }
      if (!$this->indexMatchesContract($index)) {
        $this->activateBackoff();
        return $this->outcome(TRUE, 'degraded', 'metric_validation_failed', [], NULL, FALSE, $index_id, $fetch);
      }

      $search_query = $index->query();
      $search_query->keys($query);
      $search_query->range(0, $fetch);
      $search_query->addCondition('search_api_language', $langcode);
      // Page text only. PDF text is in the same index and is searched
      // separately (PdfGuideFinder), so it can never take a place here.
      $search_query->addCondition('kind', AssistantPassage::KIND_WEB);
      if ($this->questionVector !== NULL && $this->pdfGuidesOn()) {
        // The PDF search asks with the same question: make its vector once.
        $vector = $this->questionVector->for($index, $query);
        if ($vector !== []) {
          $search_query->setOption('vector_input', $vector);
        }
      }

      $started = microtime(TRUE);
      $run = $this->executeVectorQuery($search_query);
      $elapsed_ms = (int) round((microtime(TRUE) - $started) * 1000);
      if ($run['attempt_ms'] > self::MAX_VECTOR_MS) {
        $this->activateBackoff();
        $this->logger->warning('Passage search exceeded @ms ms (threshold @thresh). Entering backoff.', [
          '@ms' => $elapsed_ms,
          '@thresh' => self::MAX_VECTOR_MS,
        ]);
        return $this->outcome(TRUE, 'degraded', 'latency_budget_exceeded', [], $elapsed_ms, FALSE, $index_id, $fetch);
      }

      $items = $this->buildItems($run['result']->getResultItems(), $limit, $langcode);

      return $this->outcome(
        TRUE,
        $items === [] ? 'healthy_empty' : 'healthy',
        $items === [] ? 'no_results_above_threshold' : 'results_available',
        $items,
        $elapsed_ms,
        TRUE,
        $index_id,
        $fetch,
      );
    }
    catch (\Exception $e) {
      $class = get_class($e);
      $category = 'unexpected';
      $level = 'error';
      if ($e instanceof SearchApiException) {
        $category = 'search_api';
        $level = 'warning';
      }
      elseif (VectorQueryRetry::isConnectionFailure($e) || str_contains($class, 'GuzzleHttp')) {
        $category = 'http_transport';
        $level = 'warning';
      }

      $this->activateBackoff();
      $this->logger->log($level, 'Passage search failed [@category]: @class @error_signature (backing off @seconds s)', [
        '@category' => $category,
        '@class' => $class,
        '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
        '@seconds' => self::VECTOR_BACKOFF_SECONDS,
      ]);

      return $this->outcome(TRUE, 'degraded', $category, [], NULL, FALSE, $index_id, $fetch);
    }
  }

  /**
   * Turns search matches into result items: best match per link, best first.
   *
   * @param iterable<\Drupal\search_api\Item\ItemInterface> $result_items
   *   Matches from the vector index, best first.
   * @param int $limit
   *   How many results to return.
   * @param string $langcode
   *   Language of the request.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  protected function buildItems(iterable $result_items, int $limit, string $langcode): array {
    $settings = $this->configFactory->get('ilas_site_assistant.settings');
    $configured_min = $settings->get('passage_retrieval.min_score');
    $min_score = is_numeric($configured_min) ? (float) $configured_min : self::DEFAULT_MIN_SCORE;
    $normalization = (float) ($settings->get('vector_search.score_normalization_factor') ?? 100);

    $by_url = [];
    foreach ($result_items as $result_item) {
      try {
        $raw_score = (float) ($result_item->getScore() ?? 0);
        if ($raw_score < $min_score) {
          continue;
        }
        $passage = $result_item->getOriginalObject()->getValue();
        if (!$passage instanceof AssistantPassage || $passage->get('kind')->value !== AssistantPassage::KIND_WEB) {
          continue;
        }
        $item = $this->buildItem($passage, $raw_score, $normalization, $langcode);
        if ($item === NULL) {
          continue;
        }
        $url = (string) $item['url'];
        if (!isset($by_url[$url]) || $item['vector_score'] > $by_url[$url]['vector_score']) {
          $by_url[$url] = $item;
        }
      }
      catch (\Exception $e) {
        // A match that cannot be loaded is skipped, like a missing FAQ item.
        continue;
      }
    }

    $items = array_values($by_url);
    usort($items, static fn (array $a, array $b): int => $b['vector_score'] <=> $a['vector_score']);

    return array_slice($items, 0, $limit);
  }

  /**
   * Builds the result item of one passage, or NULL when it may not be served.
   */
  protected function buildItem(AssistantPassage $passage, float $raw_score, float $normalization, string $langcode): ?array {
    if ($passage->language()->getId() !== $langcode) {
      return NULL;
    }
    $host = $this->host($passage->getHostNid());
    if ($host === NULL) {
      return NULL;
    }

    $url = $passage->getPassageUrl();
    if ($url === '') {
      return NULL;
    }
    $parent_url = (string) strtok($url, '#');
    $page_title = (string) $passage->get('title')->value;
    $heading = (string) $passage->get('heading')->value;
    $label = $heading !== '' ? $heading : $page_title;
    $text = $passage->getText();
    $source_id = (int) $passage->get('source_id')->value;

    $item = [
      // An item passage keeps the id its FAQ result has, so /assistant/api/faq
      // lookups, feedback and analytics see the same item as before.
      'id' => $source_id > 0 ? 'faq_' . $source_id : 'passage_' . $passage->id(),
      'passage_id' => (int) $passage->id(),
      'paragraph_id' => $source_id > 0 ? $source_id : NULL,
      'parent_id' => $passage->getHostNid(),
      'type' => 'passage',
      'question' => $label,
      'title' => $label,
      'answer' => $text,
      'answer_snippet' => self::truncate($text, 200),
      'passage' => $text,
      'heading_path' => (string) $passage->get('heading_path')->value,
      'anchor' => (string) $passage->get('anchor')->value,
      'category' => $page_title,
      'topics' => $host['topics'],
      'parent_url' => $parent_url,
      'url' => $url,
      'source_url' => $url,
      'updated_at' => $host['changed'],
      'reviewed_at' => $host['reviewed_at'],
      'last_reviewed' => $host['reviewed_at'],
      'source' => 'vector',
      'score' => $raw_score * $normalization,
      'vector_score' => $raw_score,
    ];

    if ($this->sourceGovernance) {
      $item = $this->sourceGovernance->annotateResult($item, self::SOURCE_CLASS);
    }
    else {
      $item['source_class'] = self::SOURCE_CLASS;
    }

    return $item;
  }

  /**
   * Tells whether a page may be a source right now.
   *
   * @param int $nid
   *   The page.
   */
  public function mayServeHost(int $nid): bool {
    return $this->host($nid) !== NULL;
  }

  /**
   * Tells whether passage search is resting after a failure.
   */
  public function inBackoff(): bool {
    return $this->backoffUntil() > time();
  }

  /**
   * Tells whether PDFs are offered next to answers on this site.
   */
  protected function pdfGuidesOn(): bool {
    return $this->configFactory->get('ilas_site_assistant.settings')->get('pdf_passages.mode') === PdfGuideFinder::MODE_ON;
  }

  /**
   * Looks up a passage's page and checks that it may still be a source.
   *
   * @return array{changed: int|null, reviewed_at: int|null, topics: string[]}|null
   *   Facts about the page, or NULL when the page is gone, unpublished, in
   *   the trash or no longer on the list of sources.
   */
  protected function host(int $nid): ?array {
    if (!array_key_exists($nid, $this->hosts)) {
      $this->hosts[$nid] = FALSE;
      $node = $nid > 0 ? $this->entityTypeManager->getStorage('node')->load($nid) : NULL;
      if ($node instanceof NodeInterface) {
        $node = $node->getUntranslated();
        if (!$this->isInTrash($node) && SourceEligibility::isEligible($this->sourceEligibility->nodeVerdict($node))) {
          $this->hosts[$nid] = [
            'changed' => (int) $node->getChangedTime(),
            'reviewed_at' => SourceGovernanceService::resolveEntityReviewedAt($node),
            'topics' => $this->topics($node),
          ];
        }
      }
    }

    return $this->hosts[$nid] ?: NULL;
  }

  /**
   * Collects the names of a page's topic and service-area terms.
   *
   * @return string[]
   *   Lower-case term names.
   */
  protected function topics(NodeInterface $node): array {
    $topics = [];
    foreach (self::TOPIC_FIELDS as $field) {
      try {
        if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
          continue;
        }
        $list = $node->get($field);
        if (!method_exists($list, 'referencedEntities')) {
          continue;
        }
        foreach ($list->referencedEntities() as $term) {
          if (method_exists($term, 'getName')) {
            $topics[] = strtolower((string) $term->getName());
          }
        }
      }
      catch (\Throwable $e) {
        // Topics are best effort; they never decide whether a result is kept.
      }
    }

    return array_values(array_unique($topics));
  }

  /**
   * Tells whether the page is in the trash (soft-deleted by the Trash module).
   */
  protected function isInTrash(NodeInterface $node): bool {
    $definition = $node->getFieldDefinition('deleted');
    if ($definition === NULL || $definition->getFieldStorageDefinition()->getProvider() !== 'trash') {
      return FALSE;
    }

    return !$node->get('deleted')->isEmpty();
  }

  /**
   * Checks metric, embeddings engine and dimensions of the index's server.
   */
  protected function indexMatchesContract(IndexInterface $index): bool {
    try {
      $server = $index->getServerInstance();
      if (!$server) {
        return FALSE;
      }
      $backend = $server->getBackendConfig();
      $metric = (string) ($backend['database_settings']['metric'] ?? '');
      $engine = (string) ($backend['embeddings_engine'] ?? '');
      $dimensions = isset($backend['embeddings_engine_configuration']['dimensions'])
        ? (int) $backend['embeddings_engine_configuration']['dimensions']
        : NULL;
      if ($metric !== 'cosine_similarity' || $engine !== self::EXPECTED_EMBEDDINGS_ENGINE || $dimensions !== self::EXPECTED_DIMENSIONS) {
        $this->logger->warning('Passage vector index does not match the expected backend: metric @metric, engine @engine, dimensions @dimensions.', [
          '@metric' => $metric,
          '@engine' => $engine,
          '@dimensions' => $dimensions === NULL ? 'missing' : (string) $dimensions,
        ]);
        return FALSE;
      }
      return TRUE;
    }
    catch (\Exception $e) {
      $this->logger->warning('Could not validate the passage vector backend: @class @error_signature', [
        '@class' => get_class($e),
        '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
      ]);
      return FALSE;
    }
  }

  /**
   * Runs the vector query, repeating it once after a connection failure.
   *
   * @return array{result: mixed, attempts: int, attempt_ms: int}
   *   The result set, the attempts made and the duration of the last attempt.
   */
  protected function executeVectorQuery(QueryInterface $search_query): array {
    return VectorQueryRetry::run(
      static fn () => SentryStageSpan::run('passage.vector_query', static fn () => (clone $search_query)->execute()),
      function (\Throwable $failure): void {
        $this->logger->notice('Passage search attempt failed: @class @error_signature (trying once more)', [
          '@class' => get_class($failure),
          '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($failure),
        ]);
      },
    );
  }

  /**
   * Returns the time until which passage retrieval is in backoff, or 0.
   */
  protected function backoffUntil(): int {
    $cached = $this->cache->get(self::VECTOR_BACKOFF_CACHE_ID);
    if (!$cached) {
      return 0;
    }
    $until = (int) ($cached->data ?? 0);
    if ($until <= time()) {
      $this->cache->delete(self::VECTOR_BACKOFF_CACHE_ID);
      return 0;
    }

    return $until;
  }

  /**
   * Puts passage retrieval into backoff.
   */
  protected function activateBackoff(): void {
    $until = time() + self::VECTOR_BACKOFF_SECONDS;
    $this->cache->set(self::VECTOR_BACKOFF_CACHE_ID, $until, $until, ['config:ilas_site_assistant.settings']);
  }

  /**
   * Builds an outcome.
   *
   * @return array{attempted: bool, status: string, reason: string, elapsed_ms: int|null, cacheable: bool, items: array<int, array<string, mixed>>, vector_index_id: string|null, topk_requested: int}
   *   The outcome.
   */
  protected function outcome(bool $attempted, string $status, string $reason, array $items, ?int $elapsed_ms, bool $cacheable, ?string $index_id, int $fetch): array {
    return [
      'attempted' => $attempted,
      'status' => $status,
      'reason' => $reason,
      'elapsed_ms' => $elapsed_ms,
      'cacheable' => $cacheable,
      'items' => $items,
      'vector_index_id' => $index_id,
      'topk_requested' => $fetch,
    ];
  }

  /**
   * Cuts a text to a length at a word boundary.
   */
  protected static function truncate(string $text, int $length): string {
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($text) <= $length) {
      return $text;
    }
    $cut = mb_substr($text, 0, $length);
    $space = mb_strrpos($cut, ' ');
    if ($space !== FALSE && $space > $length * 0.6) {
      $cut = mb_substr($cut, 0, $space);
    }

    return rtrim($cut, " ,;:.") . '...';
  }

}
