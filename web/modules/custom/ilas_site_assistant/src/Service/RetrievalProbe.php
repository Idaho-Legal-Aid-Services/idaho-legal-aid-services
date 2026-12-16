<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ilas_site_assistant\Service\Probe\ProbeFaqIndex;
use Drupal\ilas_site_assistant\Service\Probe\ProbeResourceFinder;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Runs a question through retrieval and reports what came back, in order.
 *
 * Measurement only. The assistant's API returns at most three results, after
 * intent routing has chosen which search to run, so it cannot show how deep
 * the right source sits or whether retrieval (as opposed to routing) is at
 * fault. This service calls the same two retrieval services the assistant
 * uses, at any depth, without the query cache, and labels every result with
 * a stable identity and an eligibility verdict.
 */
class RetrievalProbe {

  /**
   * Retrieval as configured for this environment (vector on or off).
   */
  public const MODE_CONFIGURED = 'configured';

  /**
   * Keyword retrieval only; deterministic, no external calls.
   */
  public const MODE_LEXICAL = 'lexical';

  /**
   * Passage retrieval answers first, whatever the site's setting says.
   */
  public const MODE_PASSAGE = 'passage';

  /**
   * FAQ and resource retrieval without passages, whatever the setting says.
   */
  public const MODE_NO_PASSAGE = 'no-passage';

  /**
   * Constructs a RetrievalProbe object.
   */
  public function __construct(
    protected ProbeFaqIndex $faqIndex,
    protected ProbeResourceFinder $resourceFinder,
    protected SourceEligibility $eligibility,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the supported modes.
   *
   * @return string[]
   *   Mode names.
   */
  public static function modes(): array {
    return [self::MODE_CONFIGURED, self::MODE_LEXICAL, self::MODE_PASSAGE, self::MODE_NO_PASSAGE];
  }

  /**
   * Runs one question through FAQ and resource retrieval.
   *
   * @param string $query
   *   The question.
   * @param int $k
   *   How many results to request from each search.
   * @param string $mode
   *   One of the MODE_* constants.
   *
   * @return array<string, mixed>
   *   - query, k, mode
   *   - lists: "faq", "resources" and "combined", each a ranked list of
   *     normalised candidates. "combined" is FAQ results followed by resource
   *     results with repeated URLs removed, which is the order the assistant
   *     uses when it merges the two.
   *   - telemetry: what each search reported about itself.
   *   - degraded: searches that fell back from their configured backend.
   *   - timing_ms: wall time per search.
   */
  public function probe(string $query, int $k = 10, string $mode = self::MODE_CONFIGURED): array {
    $k = max(1, min(50, $k));
    $lexical_only = $mode === self::MODE_LEXICAL;
    $this->faqIndex->setVectorDisabled($lexical_only);
    $this->resourceFinder->setVectorDisabled($lexical_only);
    // "passage" and "no-passage" compare the two paths on one environment;
    // every other mode follows the site's setting.
    $this->faqIndex->setPassageRetrieval(match ($mode) {
      self::MODE_PASSAGE => TRUE,
      self::MODE_NO_PASSAGE => FALSE,
      default => NULL,
    });

    $errors = [];
    $timing = [];

    $started = microtime(TRUE);
    try {
      $faq_items = array_values((array) $this->faqIndex->search($query, $k));
    }
    catch (\Throwable $throwable) {
      $faq_items = [];
      $errors['faq'] = get_class($throwable);
    }
    $timing['faq'] = (int) round((microtime(TRUE) - $started) * 1000);

    $started = microtime(TRUE);
    try {
      $resource_items = array_values((array) $this->resourceFinder->findResources($query, $k));
    }
    catch (\Throwable $throwable) {
      $resource_items = [];
      $errors['resources'] = get_class($throwable);
    }
    $timing['resources'] = (int) round((microtime(TRUE) - $started) * 1000);

    $faq = $this->normaliseList($faq_items, 'faq');
    $resources = $this->normaliseList($resource_items, 'resources');
    $telemetry = [
      'faq' => $this->summariseTelemetry($this->faqIndex->drainRetrievalTelemetry()),
      'resources' => $this->summariseTelemetry($this->resourceFinder->drainRetrievalTelemetry()),
    ];

    return [
      'query' => $query,
      'k' => $k,
      'mode' => in_array($mode, self::modes(), TRUE) ? $mode : self::MODE_CONFIGURED,
      'lists' => [
        'faq' => $faq,
        'resources' => $resources,
        'combined' => $this->combine($faq, $resources, $k),
      ],
      'telemetry' => $telemetry,
      'degraded' => $this->degradedSearches($telemetry),
      'timing_ms' => $timing,
      'errors' => $errors,
    ];
  }

  /**
   * Lists the searches that ran without their full configured backend.
   *
   * A vector request that fails makes the search fall back to keyword
   * results; a measurement taken that way understates retrieval.
   *
   * @param array<string, array<int, array<string, mixed>>> $telemetry
   *   Compact telemetry rows per search.
   *
   * @return array<string, string>
   *   Search name => reason, for each degraded search.
   */
  private function degradedSearches(array $telemetry): array {
    $degraded = [];
    foreach ($telemetry as $name => $rows) {
      foreach ($rows as $row) {
        $reason = (string) ($row['degraded_reason'] ?? '');
        $status = (string) ($row['vector_status'] ?? '');
        if ($reason !== '' || in_array($status, ['degraded', 'backoff'], TRUE)) {
          $degraded[$name] = $reason !== '' ? $reason : $status;
        }
      }
    }
    return $degraded;
  }

  /**
   * Normalises raw result items into ranked candidates.
   *
   * @param array<int, mixed> $items
   *   Result items from FaqIndex or ResourceFinder.
   * @param string $corpus
   *   "faq" or "resources".
   *
   * @return array<int, array<string, mixed>>
   *   Ranked candidates.
   */
  private function normaliseList(array $items, string $corpus): array {
    $candidates = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $candidate = $this->normalise($item, $corpus);
      $candidate['rank'] = count($candidates) + 1;
      $candidates[] = $candidate;
    }
    return $candidates;
  }

  /**
   * Normalises one result item.
   *
   * @return array<string, mixed>
   *   The candidate.
   */
  private function normalise(array $item, string $corpus): array {
    $entity = $this->loadEntity($item, $corpus);
    $url = (string) ($item['url'] ?? '');
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $anchor = (string) (parse_url($url, PHP_URL_FRAGMENT) ?? '');
    $host = $this->hostNode($entity);
    $answer_text = $this->textForAnswerStep($item);

    return [
      'rank' => 0,
      'corpus' => $corpus,
      'id' => (string) ($item['id'] ?? ''),
      'entity_type' => $entity ? $entity->getEntityTypeId() : NULL,
      'entity_id' => $entity ? (string) $entity->id() : NULL,
      'uuid' => $entity ? (string) $entity->uuid() : NULL,
      'key' => $entity ? $entity->getEntityTypeId() . ':' . $entity->uuid() : NULL,
      'title' => (string) ($item['question'] ?? $item['title'] ?? ''),
      'url' => $url,
      'path' => $path,
      'anchor' => $anchor,
      'source' => (string) ($item['source'] ?? ''),
      'source_class' => (string) ($item['source_class'] ?? ''),
      'score' => isset($item['score']) ? round((float) $item['score'], 4) : NULL,
      'vector_score' => isset($item['vector_score']) ? round((float) $item['vector_score'], 4) : NULL,
      'eligibility' => $this->verdict($entity),
      'host_nid' => $host ? (string) $host->id() : NULL,
      'host_bundle' => $host ? $host->bundle() : NULL,
      'freshness_status' => (string) ($item['freshness']['status'] ?? ''),
      'text' => $answer_text['text'],
      'text_source_chars' => $answer_text['source_chars'],
    ];
  }

  /**
   * Returns the text the answer step would be given for a result today.
   *
   * Mirrors GroundedAnswerGenerator::buildDocuments(): FAQ results pass their
   * answer, resource results their description, each cut to
   * llm.generation.snippet_chars. Keep the two in step.
   *
   * @return array{text: string, source_chars: int}
   *   The text passed on, and the length of the field it was cut from.
   */
  private function textForAnswerStep(array $item): array {
    $is_faq = array_key_exists('question', $item) || array_key_exists('answer', $item);
    $body = $is_faq
      ? (string) ($item['answer'] ?? $item['full_answer'] ?? $item['answer_snippet'] ?? '')
      : (string) ($item['description'] ?? $item['snippet'] ?? $item['summary'] ?? '');
    $limit = max(200, (int) ($this->configFactory->get('ilas_site_assistant.settings')->get('llm.generation.snippet_chars') ?? 1200));

    return [
      'text' => mb_substr($body, 0, $limit),
      'source_chars' => mb_strlen($body),
    ];
  }

  /**
   * Loads the entity behind a result item.
   */
  private function loadEntity(array $item, string $corpus): ?EntityInterface {
    try {
      if ($corpus === 'faq') {
        $id = (int) ($item['paragraph_id'] ?? 0);
        if ($id > 0) {
          return $this->entityTypeManager->getStorage('paragraph')->load($id);
        }
        // A passage of a page's own text has no paragraph: it stands for the
        // page.
        $page_id = ($item['source_class'] ?? '') === PassageRetriever::SOURCE_CLASS ? (int) ($item['parent_id'] ?? 0) : 0;
        return $page_id > 0 ? $this->entityTypeManager->getStorage('node')->load($page_id) : NULL;
      }
      $id = (int) ($item['id'] ?? 0);
      if ($id <= 0) {
        return NULL;
      }
      $entity_type = ($item['source'] ?? '') === 'document_media' ? 'media' : 'node';
      return $this->entityTypeManager->getStorage($entity_type)->load($id);
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * Returns the eligibility verdict for a result's entity.
   */
  private function verdict(?EntityInterface $entity): string {
    if ($entity instanceof ParagraphInterface) {
      return $this->eligibility->paragraphVerdict($entity);
    }
    if ($entity instanceof NodeInterface) {
      return $this->eligibility->nodeVerdict($entity);
    }
    if ($entity !== NULL && $entity->getEntityTypeId() === 'media') {
      // Document media are matched by title only today; their text is not
      // served, so they are outside the page rules.
      return SourceEligibility::ELIGIBLE;
    }
    return SourceEligibility::DETACHED;
  }

  /**
   * Returns the page that hosts an entity, if any.
   */
  private function hostNode(?EntityInterface $entity): ?NodeInterface {
    if ($entity instanceof NodeInterface) {
      return $entity;
    }
    $current = $entity;
    for ($depth = 0; $depth < 8 && $current instanceof ParagraphInterface; $depth++) {
      $current = $current->getParentEntity();
    }
    return $current instanceof NodeInterface ? $current : NULL;
  }

  /**
   * Merges FAQ and resource candidates the way the assistant orders them.
   *
   * @return array<int, array<string, mixed>>
   *   FAQ candidates, then resource candidates, without repeated URLs.
   */
  private function combine(array $faq, array $resources, int $k): array {
    $seen = [];
    $combined = [];
    foreach (array_merge($faq, $resources) as $candidate) {
      $dedupe_key = $candidate['url'] !== '' ? $candidate['url'] : $candidate['corpus'] . ':' . $candidate['id'];
      if (isset($seen[$dedupe_key])) {
        continue;
      }
      $seen[$dedupe_key] = TRUE;
      $candidate['rank'] = count($combined) + 1;
      $combined[] = $candidate;
      if (count($combined) >= $k) {
        break;
      }
    }
    return $combined;
  }

  /**
   * Keeps the fields of retrieval telemetry that explain a result list.
   *
   * @param array<int, array<string, mixed>> $rows
   *   Telemetry rows drained from a retrieval service.
   *
   * @return array<int, array<string, mixed>>
   *   Compact rows.
   */
  private function summariseTelemetry(array $rows): array {
    $keep = [
      'operation', 'lexical_result_count', 'vector_result_count', 'result_count',
      'vector_enabled_effective', 'vector_attempted', 'vector_status', 'vector_reason',
      'degraded_reason', 'source_classes', 'cache_hit', 'retrieval_path',
    ];
    $out = [];
    foreach ($rows as $row) {
      if (is_array($row)) {
        $out[] = array_intersect_key($row, array_flip($keep));
      }
    }
    return $out;
  }

}
