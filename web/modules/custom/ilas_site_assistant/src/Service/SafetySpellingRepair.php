<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Builds a spelling-repaired copy of a message for a second safety look.
 *
 * The safety patterns match words as they are spelled, so "my husbend choaked
 * me" passes them. This class makes a copy of the message in which a token
 * that is not a known word is replaced by the nearest word the safety
 * patterns depend on. PreRoutingDecisionEngine runs the same patterns on that
 * copy and uses the result only to add a crisis reply (audit finding S-8,
 * backlog B-003, December 2026).
 *
 * The visitor's message is never changed: the copy is used for matching and
 * then thrown away.
 *
 * Three word lists, all in config/safety/spelling-second-look.json:
 *  - crisis_words: every word whose removal loses the crisis reply for a
 *    correctly written case of the recall set;
 *  - exception_words: every word whose removal turns a case of the benign
 *    set into a crisis ("court" in "afraid the court will take my children").
 *    They are repaired too, so that a misspelled exception still protects;
 *  - protected_words: valid English and Spanish words, common names and site
 *    vocabulary that lie within repair distance of a word above. A valid word
 *    is never altered ("bill" is not a misspelling of "kill").
 *
 * The first two are derived from the safety sets, not hand-written:
 * SafetySpellingWordListTest derives them again and fails when the file lacks
 * one. The third is built from public word lists by
 * scripts/assistant/build-safety-protected-words.php.
 */
class SafetySpellingRepair {

  /**
   * Tokens shorter than this are never repaired.
   */
  const MIN_WORD_LENGTH = 3;

  /**
   * From this length a token may differ from a list word by two edits.
   *
   * Shorter tokens may differ by one. An edit is one changed, missing or
   * extra letter, or two neighbouring letters swapped.
   */
  const TWO_EDITS_FROM_LENGTH = 8;

  /**
   * Text-speak forms and what they stand for.
   *
   * Applied before anything else. "kms" is absent on purpose: SafetyClassifier
   * matches it directly and guards "30 kms away".
   */
  const TEXT_SPEAK = [
    'tonite' => 'tonight',
    '2nite' => 'tonight',
    'nite' => 'night',
    'sum1' => 'someone',
    'bf' => 'boyfriend',
    'gf' => 'girlfriend',
    'wanna' => 'want to',
    'gonna' => 'going to',
    'im' => 'i am',
    'u' => 'you',
    'ur' => 'your',
    'r' => 'are',
    'b4' => 'before',
    'hes' => 'he is',
    'shes' => 'she is',
    'theyre' => 'they are',
    'theyve' => 'they have',
    'plz' => 'please',
    'pls' => 'please',
    'cuz' => 'because',
    'bc' => 'because',
    'ppl' => 'people',
    'thru' => 'through',
    '2' => 'to',
    '4' => 'for',
    'q' => 'que',
    'xq' => 'porque',
  ];

  /**
   * Path of the word-list file, relative to this file.
   */
  const DATA_FILE = '/../../config/safety/spelling-second-look.json';

  /**
   * Decoded word lists, keyed by file path.
   *
   * @var array<string, array{repair: array<string, int>, protected: array<string, bool>, hash: string}>
   */
  protected static array $lists = [];

  /**
   * Nearest repair word per token, for this request.
   *
   * @var array<string, string|null>
   */
  protected array $nearest = [];

  /**
   * Constructs the repair service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   The config factory. Without one the second look is on.
   * @param string|null $dataFile
   *   Another word-list file, for measurements and tests.
   */
  public function __construct(
    protected ?ConfigFactoryInterface $configFactory = NULL,
    protected ?string $dataFile = NULL,
  ) {}

  /**
   * Whether the second look is switched on.
   *
   * Setting safety_spelling_second_look; on unless it is set to FALSE, so a
   * site without the key (an update not yet run) behaves like the default.
   */
  public function isEnabled(): bool {
    if ($this->configFactory === NULL) {
      return TRUE;
    }
    $value = $this->configFactory->get('ilas_site_assistant.settings')->get('safety_spelling_second_look');
    return $value === NULL || (bool) $value;
  }

  /**
   * Returns the repaired copy of a folded message.
   *
   * @param string $match_text
   *   The message after InputNormalizer::foldForMatching().
   *
   * @return string|null
   *   The lower-case copy, or NULL when the second look is off or no token
   *   was changed.
   */
  public function repair(string $match_text): ?string {
    if (!$this->isEnabled()) {
      return NULL;
    }

    $text = mb_strtolower($match_text);
    if (!preg_match_all('/[^\W_]+|[\W_]+/u', $text, $matches)) {
      return NULL;
    }

    $lists = $this->lists();
    $changed = FALSE;
    $pieces = $matches[0];
    foreach ($pieces as $index => $piece) {
      if (isset(self::TEXT_SPEAK[$piece])) {
        $pieces[$index] = self::TEXT_SPEAK[$piece];
        $changed = TRUE;
        continue;
      }
      // Only plain words are repaired: no digits, no letters left unfolded.
      if (strlen($piece) < self::MIN_WORD_LENGTH || !ctype_lower($piece)) {
        continue;
      }
      if (isset($lists['repair'][$piece]) || isset($lists['protected'][$piece])) {
        continue;
      }
      $nearest = $this->nearestRepairWord($piece, $lists['repair']);
      if ($nearest !== NULL) {
        $pieces[$index] = $nearest;
        $changed = TRUE;
      }
    }

    return $changed ? implode('', $pieces) : NULL;
  }

  /**
   * The words a token may be repaired to: crisis and exception words.
   *
   * @return string[]
   *   Folded, lower-case words.
   */
  public function repairWords(): array {
    return array_keys($this->lists()['repair']);
  }

  /**
   * Whether a folded, lower-case word is a protected valid word.
   */
  public function isProtected(string $word): bool {
    return isset($this->lists()['protected'][$word]);
  }

  /**
   * Hash of the repair words the protected list was built for.
   */
  public function protectedListBuiltFor(): string {
    return $this->lists()['hash'];
  }

  /**
   * Hash that identifies a set of repair words.
   *
   * @param string[] $words
   *   Folded, lower-case words.
   */
  public static function hashOfWords(array $words): string {
    $words = array_values(array_unique($words));
    sort($words, SORT_STRING);
    return hash('sha256', implode("\n", $words));
  }

  /**
   * The number of edits allowed for a token of this length.
   */
  public static function allowedEdits(int $length): int {
    return $length < self::TWO_EDITS_FROM_LENGTH ? 1 : 2;
  }

  /**
   * Edit distance with a swap of neighbouring letters counted once.
   *
   * Optimal string alignment distance on single-byte strings. Stops early and
   * returns $limit + 1 as soon as the distance must exceed $limit.
   */
  public static function distance(string $a, string $b, int $limit): int {
    $length_a = strlen($a);
    $length_b = strlen($b);
    if (abs($length_a - $length_b) > $limit) {
      return $limit + 1;
    }

    $previous2 = NULL;
    $previous = range(0, $length_b);
    for ($i = 1; $i <= $length_a; $i++) {
      $current = [$i];
      $row_minimum = $i;
      for ($j = 1; $j <= $length_b; $j++) {
        $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
        $value = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);
        if ($previous2 !== NULL && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
          $value = min($value, $previous2[$j - 2] + 1);
        }
        $current[$j] = $value;
        if ($value < $row_minimum) {
          $row_minimum = $value;
        }
      }
      if ($row_minimum > $limit) {
        return $limit + 1;
      }
      $previous2 = $previous;
      $previous = $current;
    }

    return $previous[$length_b];
  }

  /**
   * Finds the repair word nearest to a token, within the allowed edits.
   *
   * Ties go to the longer word, then to alphabetical order, so the result
   * does not depend on the order of the list.
   *
   * @param string $token
   *   A lower-case ASCII token that is not a known word.
   * @param array<string, int> $repair_words
   *   Repair words mapped to their lengths.
   */
  protected function nearestRepairWord(string $token, array $repair_words): ?string {
    if (array_key_exists($token, $this->nearest)) {
      return $this->nearest[$token];
    }

    $length = strlen($token);
    $limit = self::allowedEdits($length);
    $best = NULL;
    $best_distance = $limit + 1;
    $best_length = 0;
    foreach ($repair_words as $word => $word_length) {
      if (abs($word_length - $length) > $limit) {
        continue;
      }
      $distance = self::distance($token, (string) $word, $limit);
      if ($distance > $limit) {
        continue;
      }
      if ($distance < $best_distance
        || ($distance === $best_distance && $word_length > $best_length)
        || ($distance === $best_distance && $word_length === $best_length && strcmp((string) $word, (string) $best) < 0)) {
        $best = (string) $word;
        $best_distance = $distance;
        $best_length = $word_length;
      }
    }

    return $this->nearest[$token] = $best;
  }

  /**
   * Loads the word lists once per process.
   *
   * @return array{repair: array<string, int>, protected: array<string, bool>, hash: string}
   *   Repair words mapped to their lengths, protected words as a set, and the
   *   hash of the repair words the protected list was built for.
   */
  protected function lists(): array {
    $path = $this->dataFile ?? __DIR__ . self::DATA_FILE;
    if (!isset(self::$lists[$path])) {
      $data = [];
      if (is_readable($path)) {
        $decoded = json_decode((string) file_get_contents($path), TRUE);
        $data = is_array($decoded) ? $decoded : [];
      }
      $repair = [];
      foreach (['crisis_words', 'exception_words'] as $key) {
        foreach ((array) ($data[$key] ?? []) as $word) {
          $repair[(string) $word] = strlen((string) $word);
        }
      }
      self::$lists[$path] = [
        'repair' => $repair,
        'protected' => array_fill_keys(array_map('strval', (array) ($data['protected_words'] ?? [])), TRUE),
        'hash' => (string) ($data['protected_words_built_for'] ?? ''),
      ];
    }
    return self::$lists[$path];
  }

}
