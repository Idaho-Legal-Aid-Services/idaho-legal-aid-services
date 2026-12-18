<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Builds the wider keyword query used while vector search is down.
 *
 * Normal keyword search needs every word of a question to match, which finds
 * little for a whole sentence; vector search carries retrieval. When vector
 * search cannot answer, the keyword query is repeated with only the words
 * that carry meaning, any of which may match.
 *
 * The typed question is never changed: this is an extra query beside it.
 * Negations, numbers, amounts and acronyms are kept; only function words are
 * left out.
 */
final class RetrievalQueryBuilder {

  /**
   * Function words left out of the wider query.
   *
   * The list measured in the retrieval study of December 2026. It holds no
   * negation: "no", "not", "without" and their kin decide what a legal
   * question means.
   */
  private const STOP_WORDS = [
    'a', 'an', 'and', 'are', 'as', 'at', 'be', 'been', 'but', 'by', 'can', 'could', 'did', 'do', 'does', 'for', 'from',
    'had', 'has', 'have', 'how', 'i', 'if', 'in', 'into', 'is', 'it', 'its', 'me', 'my', 'of', 'on', 'or', 'our', 'she',
    'he', 'so', 'than', 'that', 'the', 'their', 'them', 'then', 'there', 'these', 'they', 'this', 'to', 'was', 'we',
    'were', 'what', 'when', 'where', 'which', 'who', 'whom', 'why', 'will', 'with', 'would', 'you', 'your', 'am', 'im',
    "i'm", 'any', 'some', 'just', 'about', 'after', 'before', 'again', 'also', 'get', 'got', 'getting', 'going', 'want',
    'need', 'please',
  ];

  /**
   * Returns the words of a question that carry meaning, in order.
   *
   * @return string[]
   *   Lower-case words without surrounding punctuation; repeated words once.
   */
  public static function contentWords(string $query): array {
    $words = [];
    foreach (preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
      // Trim punctuation around the word; keep "$" in front and "%" behind.
      $word = (string) preg_replace('/^[^\w$]+|[^\w%]+$/u', '', $raw);
      $word = mb_strtolower($word, 'UTF-8');
      if ($word === '' || in_array($word, self::STOP_WORDS, TRUE)) {
        continue;
      }
      $words[$word] = $word;
    }

    return array_values($words);
  }

}
