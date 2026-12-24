<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Searches the site for a message that depends on the conversation.
 *
 * "How long do I have" after an eviction notice found a Social Security
 * appeal page, because only those words were searched. The caller adds the
 * topic to the query; this class searches FAQ entries and resource pages with
 * it, puts them in order of relevance and drops the ones that do not fit. A
 * reply built on nothing relevant is worse than offering the next steps, so an
 * empty list is a normal answer.
 */
class FollowUpSearch {

  /**
   * Reranker score (0 to 1) that is enough on its own.
   *
   * Measured on 24 December 2026 with 66 messages: pages about something else
   * mostly stayed under 0.35.
   */
  public const MIN_RERANK_SCORE = 0.40;

  /**
   * Search score (0 to 100) that is enough with some support of the reranker.
   *
   * The reranker scores vague questions low: for "eviction how long do I have"
   * the eviction pages got 0.26 to 0.31, but 45 to 56 here. In the same
   * measurement pages about something else stayed under 40. The reranker needs
   * two pages and can be unavailable; then this score decides alone.
   */
  public const MIN_SEARCH_SCORE = 45.0;

  /**
   * Reranker score below which a high search score does not count.
   */
  public const MIN_RERANK_SUPPORT = 0.25;

  /**
   * Longest description copied from an FAQ entry.
   */
  private const DESCRIPTION_LENGTH = 160;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected FaqIndex $faqIndex,
    protected ResourceFinder $resourceFinder,
    protected LoggerInterface $logger,
    protected ?VoyageReranker $reranker = NULL,
  ) {
  }

  /**
   * Finds the pages that fit a query.
   *
   * @param string $query
   *   The visitor's words together with the topic or question they lean on.
   * @param int $limit
   *   Most pages to return.
   * @param array<string, true> $exclude_urls
   *   Links that were already shown, as keys.
   *
   * @return array{items: array, rerank_meta: ?array}
   *   The pages, best first, and what the reranker reported.
   */
  public function search(string $query, int $limit = 3, array $exclude_urls = []): array {
    $query = trim($query);
    if ($query === '') {
      return ['items' => [], 'rerank_meta' => NULL];
    }

    // Ask for enough that something is left after leaving out shown pages.
    $fetch = $limit + min(count($exclude_urls), $limit);
    try {
      $config = $this->configFactory->get('ilas_site_assistant.settings');
      $results = [
        ...($config->get('enable_faq') ? $this->faqIndex->search($query, $fetch) : []),
        ...($config->get('enable_resources') ? $this->resourceFinder->findResources($query, $fetch) : []),
      ];
    }
    catch (\Throwable $e) {
      // The caller then answers as if nothing was found: with next steps.
      $this->logger->warning('Follow-up search failed: @class @error_signature', [
        '@class' => get_class($e),
        '@error_signature' => ObservabilityPayloadMinimizer::exceptionSignature($e),
      ]);
      return ['items' => [], 'rerank_meta' => NULL];
    }

    $candidates = [];
    foreach ($results as $item) {
      $url = is_array($item) ? (string) ($item['url'] ?? '') : '';
      if ($url === '' || isset($exclude_urls[$url]) || isset($candidates[$url])) {
        continue;
      }
      $candidates[$url] = $this->withListFields($item);
    }

    $candidates = array_values($candidates);
    $meta = NULL;
    if ($this->reranker && count($candidates) >= 2) {
      ['items' => $candidates, 'meta' => $meta] = $this->reranker->rerank($query, $candidates);
    }

    return [
      'items' => array_slice(array_values(array_filter($candidates, $this->fits(...))), 0, $limit),
      'rerank_meta' => $meta,
    ];
  }

  /**
   * Whether a page is relevant enough to show.
   */
  protected function fits(array $item): bool {
    $found = (float) ($item['score'] ?? 0) >= self::MIN_SEARCH_SCORE;
    if (!is_numeric($item['voyage_score'] ?? NULL)) {
      return $found;
    }

    $relevance = (float) $item['voyage_score'];
    return $relevance >= self::MIN_RERANK_SCORE || ($found && $relevance >= self::MIN_RERANK_SUPPORT);
  }

  /**
   * Gives an FAQ entry the title and description a resource list draws.
   */
  protected function withListFields(array $item): array {
    $item['title'] = (string) ($item['title'] ?? $item['question'] ?? '');
    if (trim((string) ($item['description'] ?? '')) === '' && !empty($item['answer'])) {
      $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $item['answer']), ENT_QUOTES | ENT_HTML5)));
      $item['description'] = mb_strlen($text) > self::DESCRIPTION_LENGTH
        ? rtrim(mb_substr($text, 0, self::DESCRIPTION_LENGTH)) . '…'
        : $text;
    }

    return $item;
  }

}
