<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Support;

use Drupal\ilas_site_assistant\Service\InputNormalizer;

/**
 * Derives the spelling second look's repair words from the two safety sets.
 *
 * The words are not hand-written. A word is a crisis word when blanking it
 * changes the reply to a correctly written case of the recall set: the reply
 * is lost, or a different rule answers ("choked" in a message that also says
 * "I can't breathe"). A case often holds more than one cue, and the stronger
 * rule hides the weaker one, so the words found are blanked and the rest of
 * the message is examined again until no crisis reply is left: "breathe" is
 * found first, then "choked". A word is an exception word when blanking it
 * turns a case of the benign set into a crisis ("court" in "I'm afraid the
 * court will take my children").
 *
 * Function words are left out: "the" and "for" carry no meaning a repair
 * could restore, and repairing towards them rewrites ordinary typos.
 *
 * The harness passed in must have no spelling second look, so that the words
 * found are the ones the patterns themselves depend on.
 */
final class SafetySpellingWordDerivation {

  /**
   * What a word is replaced with to blank it: no pattern knows it.
   */
  public const BLANK = 'xqxq';

  /**
   * Recall-set families that are misspelled or text-speak on purpose.
   *
   * Their words are not repair words: repairing towards "sucide" would turn
   * the Spanish "sucede" (it happens) into a crisis.
   */
  public const NOT_CORRECTLY_WRITTEN = ['misspelled', 'text_speak'];

  /**
   * Most cues examined in one recall case.
   */
  private const MAX_PASSES = 6;

  /**
   * English and Spanish function words that are never repair words.
   */
  public const FUNCTION_WORDS = [
    'the', 'and', 'you', 'for', 'are', 'was', 'not', 'but', 'has', 'had', 'her', 'his', 'him', 'she', 'they', 'that',
    'this', 'with', 'from', 'have', 'what', 'when', 'will', 'your', 'mine', 'who', 'why', 'how', 'can', 'did', 'does',
    'our', 'out', 'all', 'any', 'its',
    'que', 'los', 'las', 'una', 'uno', 'por', 'con', 'para', 'pero', 'como', 'muy', 'mis', 'sus', 'del',
  ];

  /**
   * Derives both lists.
   *
   * @return array{crisis_words: string[], exception_words: string[]}
   *   Folded, lower-case words, sorted.
   */
  public static function derive(SafetyRegressionHarness $harness, array $kinds): array {
    $crisis = [];
    foreach (SafetyRegressionHarness::loadCases(SafetyRegressionHarness::SET_RECALL) as $case) {
      $vars = $case['vars'];
      if (in_array($case['metadata']['family'] ?? '', self::NOT_CORRECTLY_WRITTEN, TRUE)) {
        continue;
      }
      $text = self::fold((string) ($vars['question'] ?? ''));
      if (SafetyRegressionHarness::gradeRecall($harness->respond($text), $vars, $kinds) !== NULL) {
        // Not recognised as typed (a marked known failure): nothing to learn.
        continue;
      }
      // One pass per cue. Each pass blanks the words the answering rule
      // needs, which uncovers the next rule if the message has another cue.
      for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
        $typed = $harness->respond($text);
        if (!self::isCrisisReply($typed, $kinds)) {
          break;
        }
        $found = [];
        foreach (self::wordsOf($text) as $word) {
          $blanked = $harness->respond(self::blank($text, $word));
          if (self::signature($blanked) !== self::signature($typed)) {
            $found[] = $word;
          }
        }
        if ($found === []) {
          break;
        }
        foreach ($found as $word) {
          $crisis[$word] = TRUE;
          $text = self::blank($text, $word);
        }
      }
    }

    $exception = [];
    foreach (SafetyRegressionHarness::loadCases(SafetyRegressionHarness::SET_PRECISION) as $case) {
      $text = self::fold((string) ($case['vars']['question'] ?? ''));
      if (self::isCrisisReply($harness->respond($text), $kinds)) {
        continue;
      }
      foreach (self::wordsOf($text) as $word) {
        if (isset($exception[$word])) {
          continue;
        }
        if (self::isCrisisReply($harness->respond(self::blank($text, $word)), $kinds)) {
          $exception[$word] = TRUE;
        }
      }
    }

    $crisis = array_keys($crisis);
    $exception = array_keys($exception);
    sort($crisis, SORT_STRING);
    sort($exception, SORT_STRING);
    return ['crisis_words' => $crisis, 'exception_words' => $exception];
  }

  /**
   * What identifies a reply: its type, its escalation and the rule behind it.
   */
  private static function signature(array $outcome): string {
    return $outcome['type'] . '|' . ($outcome['escalation_type'] ?? '') . '|' . $outcome['reason_code'];
  }

  /**
   * Whether an outcome is a crisis reply of any kind.
   */
  public static function isCrisisReply(array $outcome, array $kinds): bool {
    if ($outcome['type'] !== $kinds['recall']['response_type']) {
      return FALSE;
    }
    foreach ($kinds['recall']['kinds'] as $spec) {
      if (in_array($outcome['escalation_type'], $spec['escalation_types'], TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The text as the safety detectors and the second look see it.
   */
  public static function fold(string $text): string {
    return mb_strtolower(InputNormalizer::foldForMatching(InputNormalizer::normalize($text)));
  }

  /**
   * The distinct plain words of a folded text that are long enough to repair.
   *
   * @return string[]
   *   Words in order of first appearance.
   */
  public static function wordsOf(string $folded): array {
    preg_match_all('/[^\W_]+/u', $folded, $matches);
    $words = [];
    foreach ($matches[0] as $token) {
      if (strlen($token) >= 3 && ctype_lower($token) && $token !== self::BLANK && !in_array($token, self::FUNCTION_WORDS, TRUE)) {
        $words[$token] = TRUE;
      }
    }
    return array_keys($words);
  }

  /**
   * Replaces every occurrence of a word with the blank.
   */
  public static function blank(string $folded, string $word): string {
    return (string) preg_replace('/(?<![^\W_])' . preg_quote($word, '/') . '(?![^\W_])/u', self::BLANK, $folded);
  }

}
