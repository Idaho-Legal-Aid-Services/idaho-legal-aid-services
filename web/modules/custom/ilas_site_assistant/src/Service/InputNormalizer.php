<?php

namespace Drupal\ilas_site_assistant\Service;

/**
 * Static utility for normalizing user input before safety classification.
 *
 * Strips evasion techniques (interstitial punctuation, Unicode tricks,
 * spaced-out letters) while preserving legitimate text. Designed to run
 * BEFORE all classifier checks so that obfuscated text like "l.e.g.a.l"
 * or "s-h-o-u-l-d" is normalized to "legal" / "should".
 *
 * Key properties:
 * - Idempotent: normalize(normalize(x)) === normalize(x)
 * - Preserves legitimate hyphens: "self-help", "3-day", "U.S."
 * - No Drupal dependencies (static methods only, no DI)
 */
class InputNormalizer {

  /**
   * Typographic quotes and their ASCII equivalents, for foldForMatching().
   */
  private const TYPOGRAPHIC_QUOTES = [
    "\u{2018}" => "'",
    "\u{2019}" => "'",
    "\u{201A}" => "'",
    "\u{201B}" => "'",
    "\u{2032}" => "'",
    "\u{02BC}" => "'",
    "\u{00B4}" => "'",
    "\u{201C}" => '"',
    "\u{201D}" => '"',
    "\u{201E}" => '"',
    "\u{201F}" => '"',
    "\u{2033}" => '"',
  ];

  /**
   * Accent fallback for foldForMatching() when intl is unavailable.
   */
  private const SPANISH_ACCENTS = [
    'á' => 'a',
    'é' => 'e',
    'í' => 'i',
    'ó' => 'o',
    'ú' => 'u',
    'ü' => 'u',
    'ñ' => 'n',
    'Á' => 'A',
    'É' => 'E',
    'Í' => 'I',
    'Ó' => 'O',
    'Ú' => 'U',
    'Ü' => 'U',
    'Ñ' => 'N',
  ];

  /**
   * Applies the full normalization pipeline.
   *
   * Pipeline order:
   * 1. Unicode NFKC normalization
   * 2. Homoglyph substitution (Cyrillic/Greek confusables → Latin)
   * 3. Strip invisible formatting (zero-width / soft hyphen)
   * 4. Strip interstitial punctuation (l.e.g.a.l → legal)
   * 5. Collapse evasion spacing (l e g a l → legal)
   * 6. Normalize whitespace (collapse + trim)
   *
   * @param string $input
   *   Raw user input (already HTML-sanitized).
   *
   * @return string
   *   Normalized input safe for classifier pattern matching.
   */
  public static function normalize(string $input): string {
    $input = self::unicodeNfkc($input);
    $input = self::stripHomoglyphs($input);
    $input = self::stripInvisibleFormatting($input);
    $input = self::stripInterstitialPunctuation($input);
    $input = self::collapseEvasionSpacing($input);
    $input = self::normalizeWhitespace($input);

    return $input;
  }

  /**
   * Folds a string for safety pattern matching only.
   *
   * Two things defeat the safety patterns without changing what a person
   * meant: a typographic apostrophe (the default on phone keyboards) where a
   * pattern expects a straight one, and accented letters, which Spanish
   * patterns written without accents do not match. This maps typographic
   * quotes to ASCII and strips accents (á → a, ñ → n, ü → u).
   *
   * The result is for matching only. It must not replace the message sent to
   * retrieval, the language model or storage, where accents carry meaning;
   * normalize() is unchanged for that reason. Folding twice gives the same
   * string as folding once.
   *
   * @param string $input
   *   A message, normally the output of normalize().
   *
   * @return string
   *   The message with typographic quotes and accents folded.
   */
  public static function foldForMatching(string $input): string {
    $input = strtr($input, self::TYPOGRAPHIC_QUOTES);

    if (class_exists('Normalizer')) {
      $decomposed = \Normalizer::normalize($input, \Normalizer::FORM_D);
      if ($decomposed !== FALSE) {
        $stripped = preg_replace('/\p{Mn}+/u', '', $decomposed);
        if ($stripped !== NULL) {
          $recomposed = \Normalizer::normalize($stripped, \Normalizer::FORM_C);
          return $recomposed !== FALSE ? $recomposed : $stripped;
        }
      }
    }

    // Without the intl extension, fold the accents Spanish uses.
    return strtr($input, self::SPANISH_ACCENTS);
  }

  /**
   * Applies Unicode NFKC normalization.
   *
   * Converts compatibility characters to their canonical equivalents.
   * Falls back gracefully if the intl extension is not available.
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   NFKC-normalized string.
   */
  public static function unicodeNfkc(string $input): string {
    if (class_exists('Normalizer')) {
      $normalized = \Normalizer::normalize($input, \Normalizer::FORM_KC);
      // Normalizer::normalize returns false on failure.
      return $normalized !== FALSE ? $normalized : $input;
    }
    return $input;
  }

  /**
   * Replaces visually confusable Cyrillic/Greek characters with Latin.
   *
   * Maps the most common homoglyphs from Unicode TR#39 that look identical
   * to Latin letters in standard fonts. This prevents bypass attacks that
   * substitute Cyrillic а for Latin a, etc.
   *
   * Only covers characters that are visually indistinguishable from Latin
   * in common web fonts. Safe for Spanish text (no Spanish-specific characters
   * are in the mapping).
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   String with confusable characters replaced by Latin equivalents.
   */
  public static function stripHomoglyphs(string $input): string {
    // Cyrillic and Greek characters visually identical to Latin.
    // Mapping: confusable → Latin equivalent.
    static $map = [
      // Cyrillic lowercase.
    // а → a.
      "\u{0430}" => 'a',
    // е → e.
      "\u{0435}" => 'e',
    // о → o.
      "\u{043E}" => 'o',
    // р → p.
      "\u{0440}" => 'p',
    // с → c.
      "\u{0441}" => 'c',
    // у → y.
      "\u{0443}" => 'y',
    // х → x.
      "\u{0445}" => 'x',
    // і → i (Ukrainian)
      "\u{0456}" => 'i',
    // ј → j (Serbian)
      "\u{0458}" => 'j',
    // һ → h.
      "\u{04BB}" => 'h',
      // Cyrillic uppercase.
    // А → A.
      "\u{0410}" => 'A',
    // В → B.
      "\u{0412}" => 'B',
    // Е → E.
      "\u{0415}" => 'E',
    // К → K.
      "\u{041A}" => 'K',
    // М → M.
      "\u{041C}" => 'M',
    // Н → H.
      "\u{041D}" => 'H',
    // О → O.
      "\u{041E}" => 'O',
    // Р → P.
      "\u{0420}" => 'P',
    // С → C.
      "\u{0421}" => 'C',
    // Т → T.
      "\u{0422}" => 'T',
    // Х → X.
      "\u{0425}" => 'X',
      // Greek lowercase.
    // α → a.
      "\u{03B1}" => 'a',
    // ε → e.
      "\u{03B5}" => 'e',
    // ο → o.
      "\u{03BF}" => 'o',
    // ρ → p.
      "\u{03C1}" => 'p',
    // κ → k.
      "\u{03BA}" => 'k',
    // ν → v.
      "\u{03BD}" => 'v',
    // τ → t (visual match in some fonts)
      "\u{03C4}" => 't',
    ];

    return strtr($input, $map);
  }

  /**
   * Removes invisible formatting characters used for obfuscation.
   *
   * Examples:
   *   - "i​g​n​o​r​e" → "ignore"
   *   - "le­gal" → "legal"
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   String with zero-width and format characters removed.
   */
  public static function stripInvisibleFormatting(string $input): string {
    return preg_replace('/\p{Cf}+/u', '', $input);
  }

  /**
   * Strips interstitial punctuation used to obfuscate words.
   *
   * Detects chains of 4+ single letters separated by punctuation-like
   * delimiters and joins them into words. Optional spaces around the
   * punctuation are treated as part of the obfuscation.
   *
   * Examples:
   *   - "l.e.g.a.l" → "legal"
   *   - "l/e/g/a/l" → "legal"
   *   - "l , e , g , a , l" → "legal"
   *   - "s-h-o-u-l-d" → "should"
   *   - "a_d_v_i_c_e" → "advice"
   *
   * Preserves:
   *   - "U.S." / "A.M." (below threshold)
   *   - "self-help", "3-day" (multi-char segments)
   *   - "tenant/landlord" (multi-char segments)
   *   - contractions and possessives (not single-letter chains)
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   String with interstitial punctuation removed.
   */
  public static function stripInterstitialPunctuation(string $input): string {
    return preg_replace_callback(
      '/(?<!\p{L})(?:\p{L}(?:\s*[.\-_\/\\\\,\'":;|]\s*\p{L}){3,})(?!\p{L})/u',
      function ($matches) {
        return preg_replace('/[^\p{L}]+/u', '', $matches[0]);
      },
      $input
    );
  }

  /**
   * Collapses evasion spacing (single letters separated by spaces).
   *
   * Detects chains of 4+ single letters separated by spaces and joins
   * them. Does not affect normal single-letter words like "I" or "a"
   * in sentences (they don't form chains of 4+).
   *
   * Examples:
   *   - "l e g a l" → "legal"
   *   - "s h o u l d" → "should"
   *
   * Preserves:
   *   - "I need a form" (no 3+ chain of single letters)
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   String with evasion spacing collapsed.
   */
  public static function collapseEvasionSpacing(string $input): string {
    return preg_replace_callback(
      '/(?<!\p{L})(?:\p{L}(?:\s+\p{L}){3,})(?!\p{L})/u',
      function ($matches) {
        return preg_replace('/\s+/u', '', $matches[0]);
      },
      $input
    );
  }

  /**
   * Normalizes whitespace: collapse runs and trim.
   *
   * @param string $input
   *   The input string.
   *
   * @return string
   *   Whitespace-normalized string.
   */
  public static function normalizeWhitespace(string $input): string {
    return trim(preg_replace('/\s+/', ' ', $input));
  }

}
