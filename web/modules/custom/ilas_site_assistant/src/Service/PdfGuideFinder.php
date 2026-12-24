<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\media\MediaInterface;
use Drupal\search_api\IndexInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds the PDFs to offer next to an answer ("Also in these guides").
 *
 * The rule the site lead approved on 10 December 2026
 * (docs/codex_plans/pdf_passages_rule_plan.md, clause 4):
 *
 * - page text keeps its places: PDFs are searched separately and never enter
 *   the list of results;
 * - a PDF is offered only when its best passage is at least "min_score"
 *   similar to the question and no more than "margin" below the best passage
 *   of page text;
 * - two PDFs at most, one passage each, in the language of the question;
 * - only a PDF whose staff sign-off is current today and whose page is still
 *   an approved page (both checked again here, whatever the stored rows say).
 *
 * An offer is the document's title, a page number and a link. The text of
 * the PDF is never part of the reply (clause 3.3).
 */
class PdfGuideFinder {

  use StringTranslationTrait;

  public const MODE_ON = 'on';
  public const MODE_OFF = 'off';

  /**
   * How the offers are labelled in logs and debug output.
   */
  public const SOURCE_CLASS = 'pdf_passage';

  /**
   * PDF passages asked for.
   *
   * Several can belong to one PDF, and the index cannot filter by language:
   * measured on 17 December 2026, a third of the test questions had passages
   * in the other language among the first twelve.
   */
  public const FETCH = 30;

  public const DEFAULT_MIN_SCORE = 0.43;
  public const DEFAULT_MARGIN = 0.04;
  public const DEFAULT_MAX_OFFERS = 2;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected RetrievalConfigurationService $retrievalConfiguration,
    protected PassageRetriever $passageRetriever,
    protected QuestionVector $questionVector,
    protected SourceGovernanceService $sourceGovernance,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Tells whether PDFs are offered on this site.
   *
   * It is switched on by pdf_passages.mode and needs passage search, which
   * gives the score of the best page text the rule compares with.
   */
  public function isEnabled(): bool {
    return $this->configFactory->get('ilas_site_assistant.settings')->get('pdf_passages.mode') === self::MODE_ON
      && $this->passageRetriever->isEnabled();
  }

  /**
   * Finds the PDFs to offer for a question.
   *
   * @param string $question
   *   The visitor's question.
   * @param string $langcode
   *   Language of the request.
   * @param float $best_web_score
   *   Similarity (0-1) of the best page-text passage in the reply; 0 when
   *   the reply has none.
   *
   * @return array<int, array<string, mixed>>
   *   Offers, best first; empty when none qualifies or the search failed.
   */
  public function find(string $question, string $langcode, float $best_web_score): array {
    if (trim($question) === '' || !$this->isEnabled() || $this->passageRetriever->inBackoff()) {
      return [];
    }
    try {
      return $this->choose($this->matches($question), $langcode, $best_web_score);
    }
    catch (\Throwable $throwable) {
      // An offer is an extra; a failure here must never cost the answer.
      $this->logger->notice('PDF guides could not be looked up: @class', ['@class' => get_class($throwable)]);
      return [];
    }
  }

  /**
   * Applies the rule to the PDF passages a search returned.
   *
   * @param iterable<object> $matches
   *   Matches from the vector index, best first.
   * @param string $langcode
   *   Language of the request.
   * @param float $best_web_score
   *   Similarity of the best page-text passage, or 0.
   *
   * @return array<int, array<string, mixed>>
   *   Offers, best first.
   */
  public function choose(iterable $matches, string $langcode, float $best_web_score): array {
    $settings = $this->configFactory->get('ilas_site_assistant.settings');
    $number = static fn (mixed $value, float $default): float => is_numeric($value) ? (float) $value : $default;
    $min_score = $number($settings->get('pdf_passages.min_score'), self::DEFAULT_MIN_SCORE);
    $margin = $number($settings->get('pdf_passages.margin'), self::DEFAULT_MARGIN);
    $max_offers = max(0, (int) $number($settings->get('pdf_passages.max_offers'), self::DEFAULT_MAX_OFFERS));
    $now = $this->time->getCurrentTime();

    $by_document = [];
    foreach ($matches as $match) {
      $score = (float) ($match->getScore() ?? 0);
      if ($score < $min_score || $score < $best_web_score - $margin) {
        continue;
      }
      $passage = $match->getOriginalObject()?->getValue();
      if (!$passage instanceof AssistantPassage
        || $passage->get('kind')->value !== AssistantPassage::KIND_PDF
        || (string) $passage->get('langcode')->value !== $langcode) {
        continue;
      }
      $mid = (int) $passage->get('source_id')->value;
      if (isset($by_document[$mid]) && $by_document[$mid]['score'] >= $score) {
        continue;
      }
      $offer = $this->offer($passage, $score, $now);
      if ($offer !== NULL) {
        $by_document[$mid] = $offer;
      }
    }

    $offers = array_values($by_document);
    usort($offers, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

    return array_slice($offers, 0, $max_offers);
  }

  /**
   * Builds the offer of one PDF passage, or NULL when it may not be offered.
   */
  protected function offer(AssistantPassage $passage, float $score, int $now): ?array {
    $media = $this->entityTypeManager->getStorage('media')->load((int) $passage->get('source_id')->value);
    if (!$media instanceof MediaInterface) {
      return NULL;
    }
    $facts = PdfSignOff::facts($media);
    // The sign-off must count today, the stored text must be the text of the
    // document's current file, and the page it hangs on must still be one
    // the assistant may use.
    if (!PdfSignOff::isCurrent($facts, $now)
      || $facts['file_uuid'] !== (string) $passage->get('source_uuid')->value
      || !$this->passageRetriever->mayServeHost($passage->getHostNid())) {
      return NULL;
    }
    $url = $this->sourceGovernance->sanitizeCitationUrl($passage->getPassageUrl());
    if ($url === NULL) {
      return NULL;
    }

    $page = (int) ltrim((string) $passage->get('locator')->value, 'p');
    $title = trim($facts['title']);
    // No year in the line (the site lead's decision of 17 December 2026).
    $label = $page > 0
      ? $this->t('@title (PDF, page @page)', ['@title' => $title, '@page' => $page])
      : $this->t('@title (PDF)', ['@title' => $title]);

    return [
      'title' => $title,
      'label' => (string) $label,
      'url' => $url,
      'format' => 'PDF',
      'page' => $page > 0 ? $page : NULL,
      'language' => $facts['language'],
      'media_id' => $facts['mid'],
      'source_class' => self::SOURCE_CLASS,
      'score' => $score,
    ];
  }

  /**
   * Asks the passage index for the PDF passages nearest to the question.
   *
   * @return iterable<object>
   *   Matches, best first.
   */
  protected function matches(string $question): iterable {
    $index_id = $this->retrievalConfiguration->getPassageVectorIndexId();
    $index = $index_id === NULL ? NULL : $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface || !$index->status()) {
      return [];
    }

    $query = $index->query();
    $query->keys($question);
    $query->range(0, self::FETCH);
    $query->addCondition('kind', AssistantPassage::KIND_PDF);
    $vector = $this->questionVector->for($index, $question);
    if ($vector !== []) {
      $query->setOption('vector_input', $vector);
    }

    return SentryStageSpan::run('passage.pdf_query', static fn () => $query->execute())->getResultItems();
  }

}
