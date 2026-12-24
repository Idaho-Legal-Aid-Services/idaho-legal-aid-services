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
   * Vector search score (0 to 100) from which a match fits the question.
   *
   * Measured on 24 December 2026 with the settings of the hosted sites, on the
   * 135 labelled retrieval questions and 30 questions the site does not cover:
   * at 34, 89 of the 95 right FAQs that are found stay and 25 of the 30 are not
   * given a list. At 40 only 77 stay. The reranker's score separates worse: it
   * keeps the same 89 and lists something for 14 of the 30.
   */
  public const MIN_SCORE = 34.0;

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
   * @param bool $with_faqs
   *   FALSE when the FAQs were searched with this query already.
   *
   * @return array{items: array, rerank_meta: ?array}
   *   The pages, best first, and what the reranker reported.
   */
  public function search(string $query, int $limit = 3, array $exclude_urls = [], bool $with_faqs = TRUE): array {
    $query = trim($query);
    if ($query === '') {
      return ['items' => [], 'rerank_meta' => NULL];
    }

    // Ask for enough that something is left after leaving out shown pages.
    $fetch = $limit + min(count($exclude_urls), $limit);
    try {
      $config = $this->configFactory->get('ilas_site_assistant.settings');
      $results = [
        ...($with_faqs && $config->get('enable_faq') ? $this->faqIndex->search($query, $fetch) : []),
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
      $candidates[$url] = self::withListFields($item);
    }

    $candidates = array_values($candidates);
    $meta = NULL;
    if ($this->reranker && count($candidates) >= 2) {
      ['items' => $candidates, 'meta' => $meta] = $this->reranker->rerank($query, $candidates);
    }

    return [
      'items' => array_slice(array_values(array_filter($candidates, self::fits(...))), 0, $limit),
      'rerank_meta' => $meta,
    ];
  }

  /**
   * Whether a page is relevant enough to show.
   *
   * Matches found by their words alone have no score that can be compared, so
   * they are not enough here.
   */
  public static function fits(array $item): bool {
    return self::hasVectorScore($item) && (float) $item['score'] >= self::MIN_SCORE;
  }

  /**
   * Leaves out the matches whose score says they are about something else.
   *
   * When the vector search is down there are only matches by words. Nothing
   * can judge those, so they are all kept.
   */
  public static function withoutWeak(array $items): array {
    $items = array_values(array_filter($items, is_array(...)));

    return array_filter($items, self::hasVectorScore(...)) === [] ? $items : array_values(array_filter($items, self::fits(...)));
  }

  /**
   * Whether the vector search found and scored a match.
   */
  private static function hasVectorScore(array $item): bool {
    return str_ends_with((string) ($item['source_class'] ?? ''), '_vector') && is_numeric($item['score'] ?? NULL);
  }

  /**
   * Gives an FAQ entry the title and description a resource list draws.
   */
  private static function withListFields(array $item): array {
    $item['title'] = (string) ($item['title'] ?? $item['question'] ?? '');
    if (trim((string) ($item['description'] ?? '')) === '' && !empty($item['answer'])) {
      $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(PlainReplyText::withoutTags((string) $item['answer']), ENT_QUOTES | ENT_HTML5)));
      $item['description'] = mb_strlen($text) > self::DESCRIPTION_LENGTH
        ? rtrim(mb_substr($text, 0, self::DESCRIPTION_LENGTH)) . '…'
        : $text;
    }

    return $item;
  }

}
