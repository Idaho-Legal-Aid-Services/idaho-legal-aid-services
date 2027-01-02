<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Reads the exact form, law or phone line a message asks for by name.
 *
 * Asked for "Form TR-409" or "the Idaho Renters Protection Act of 2024", the
 * assistant used to answer with its nearest page and never said that it had
 * not found the thing itself. A visitor could fairly take that page for the
 * form, or leave believing that the law exists.
 *
 * This class only reads the name. NamedSourceLookup says whether the website
 * mentions it.
 */
final class NamedSource {

  public const FORM = 'form';
  public const LAW = 'law';
  public const SECTION = 'section';
  public const LINE = 'line';

  /**
   * Words in front of a law's name that are not part of it.
   */
  private const FILLER = 'about|a|an|and|any|apply|are|at|break|broke|by|can|claim|code|covers?|cite|did|do|does|explain|federal|for|from|has|have|heard|how|i|idaho|if|in|invoke|is|landlords?\s+violate|me|mean|means|my|new|of|old|on|our|read|says?|state|tell|that|the|there|there\'?s|this|to|under|us|use|using|violate[sd]?|violating|was|what|what\'?s|when|which|who|why|will|with|your';

  /**
   * Words that are no name on their own ("a new law", "the state law").
   */
  private const GENERIC = ['new', 'state', 'federal', 'idaho', 'certain', 'specific', 'city', 'county', 'any', 'some', 'such', 'different', 'special', 'another', 'real', 'actual', 'common', 'the', 'a', 'an', 'no', 'family', 'housing', 'tenant', 'landlord', 'rent', 'eviction', 'custody', 'divorce', 'child', 'support', 'elder', 'criminal', 'civil', 'employment', 'labor'];

  /**
   * What the last words of an Act's name usually are, typed without capitals.
   */
  private const ACT_ENDINGS = 'rights|protection|relief|fairness|housing|practices|reporting|credit|welfare|support|care|leave|disabilities|residency|forgiveness|fraud|abuse|tenants?|renters?|security|justice|reform|discrimination';

  /**
   * Phone lines that go by many names and are on the site under one of them.
   */
  private const KNOWN_LINES = '/\b(?:advice|intake|main|legal\s+aid|legal\s+help|free|phone|general|statewide|domestic|violence|dv|sexual|senior|seniors|elder|housing|tenant|customer|help)\b/i';

  /**
   * Reads the first form, law or phone line named in a message.
   *
   * @param string $message
   *   The message with its capitals, apostrophes made straight.
   *
   * @return array{kind: string, name: string, words: string[]}|null
   *   The kind, the name as the visitor wrote it, and the words to look for
   *   on the site in that order; NULL when nothing is asked for by name.
   */
  public static function read(string $message): ?array {
    return self::form($message)
      ?? self::section($message)
      ?? self::act($message)
      ?? self::describedLaw($message)
      ?? self::line($message);
  }

  /**
   * "Idaho Form TR-409", "form CAO FL 1-2", "Form 1099".
   */
  private static function form(string $message): ?array {
    if (preg_match('/\bforms?\s+(?:number\s+|no\.?\s+|#\s*)?((?:[A-Z]{2,4}\s+)?[A-Z]{1,5}[\s-]?\d{1,5}(?:[-.]\d{1,3})?[A-Z]?|\d{3,5}(?:-[A-Z]{1,3})?)\b/i', $message, $match) !== 1
      && preg_match('/\b(CAO\s+[A-Z]{1,4}\s+\d{1,2}-\d{1,2})\b/i', $message, $match) !== 1) {
      return NULL;
    }
    $code = trim($match[1]);
    // "Form for 2 children", "form in 30 days": a word, not a code.
    if (preg_match('/^(?:a|an|and|at|by|for|from|if|in|is|of|on|or|that|the|to|with|within|all|last|next|page|step|about|after|like|than)[\s-]?\d/i', $code) === 1) {
      return NULL;
    }
    return [
      'kind' => self::FORM,
      'name' => 'Form ' . mb_strtoupper($code),
      'words' => self::words($code),
    ];
  }

  /**
   * "Idaho Code 99-1234", "I.C. § 6-303".
   */
  private static function section(string $message): ?array {
    if (preg_match('/\b(?:idaho\s+(?:code|statutes?)|i\.\s?c\.|IC)\s*(?:§+\s*|sections?\s+|sec\.?\s+|title\s+)?(\d{1,2}-\d{2,5}[A-Z]?)\b/i', $message, $match) !== 1) {
      return NULL;
    }
    return [
      'kind' => self::SECTION,
      'name' => 'Idaho Code ' . mb_strtoupper($match[1]),
      'words' => self::words($match[1]),
    ];
  }

  /**
   * "The Idaho Renters Protection Act of 2024".
   */
  private static function act(string $message): ?array {
    $year = '(?:\s+of\s+(?:19|20)\d{2})';
    $name = NULL;
    if (preg_match('/\b((?:[A-Z][\w\'-]*\s+(?:(?:and|of|for|the|in|to|at|with|against)\s+)*){1,8}Act)\b(' . $year . ')?/', $message, $match) === 1) {
      $name = $match[1] . ($match[2] ?? '');
    }
    elseif (preg_match('/\b((?:[\w\'-]+\s+){1,7}act)(' . $year . ')/i', $message, $match) === 1
      || preg_match('/\b((?:[\w\'-]+\s+){0,6}(?:' . self::ACT_ENDINGS . ')\s+act)\b(?!\s+(?:as|like|on|if|when|toward|towards|this|that|so|in)\b)/i', $message, $match) === 1) {
      // Without capitals the name starts after the last word that cannot be
      // part of it: "my landlord violated the idaho human rights act".
      $name = (string) preg_replace('/^.*\b(?:the|this|that|under|about|use|using|violate[sd]?|violating|broke|is|are|an)\s+/i', '', $match[1]) . ($match[2] ?? '');
    }
    if ($name === NULL) {
      return NULL;
    }

    $name = self::withoutFiller($name);
    $words = self::words((string) preg_replace('/\s+of\s+(?:19|20)\d{2}$/i', '', $name));
    // "Act" and one word in front of it is not enough of a name to look for.
    if (count($words) < 3) {
      return NULL;
    }
    return ['kind' => self::LAW, 'name' => $name, 'words' => $words];
  }

  /**
   * "A 60 day grace period law", "Idaho has a right to redeem law".
   */
  private static function describedLaw(string $message): ?array {
    if (preg_match('/\b(\d{1,3}[\s-]+days?\s+(?:[\w\'-]+\s+){1,4})(?:law|rule|statute)\b/i', $message, $match) !== 1
      && preg_match('/\b(?:idaho\s+has|there\s+is|there\'?s|heard\s+(?:about|of)|idaho\'?s)\s+(?:an?|the|some)?\s*((?:[\w\'-]+\s+){2,5})law\b(?!\s*(?:firm|office|school|library|enforcement|yer))/i', $message, $match) !== 1) {
      return NULL;
    }
    $words = self::words($match[1]);
    if (count(array_diff($words, self::GENERIC)) < 2) {
      return NULL;
    }
    return ['kind' => self::LAW, 'name' => trim($match[1]) . ' law', 'words' => $words];
  }

  /**
   * "The Idaho Legal Aid emergency judge hotline".
   */
  private static function line(string $message): ?array {
    if (preg_match('/\b(?:legal\s+aid(?:\'?s)?(?:\s+services\'?)?|ilas(?:\'?s)?|your)\s+((?:[\w\'-]+\s+){1,4}(?:hot\s?line|help\s?line))\b/i', $message, $match) !== 1
      || preg_match(self::KNOWN_LINES, $match[1]) === 1) {
      return NULL;
    }
    return ['kind' => self::LINE, 'name' => trim($match[1]), 'words' => self::words($match[1])];
  }

  /**
   * Takes the words in front of a law's name off.
   */
  private static function withoutFiller(string $name): string {
    do {
      $before = $name;
      // "Idaho" belongs to the name when the visitor wrote it as one.
      if (preg_match('/^Idaho\s+[A-Z]/', $name) === 1) {
        break;
      }
      $name = (string) preg_replace('/^(?:' . self::FILLER . ')\s+/i', '', $name);
    } while ($name !== $before);
    return trim($name);
  }

  /**
   * Splits a name into the words to look for, in order.
   *
   * @return string[]
   *   Lower-case letters and digits only. "Idaho" is left out: a page may
   *   well name an Idaho law without saying so.
   */
  private static function words(string $name): array {
    $name = (string) preg_replace('/([a-z])(\d)/i', '$1 $2', str_replace("'", '', $name));
    $words = preg_split('/[^a-z0-9]+/', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values($words !== [] && $words[0] === 'idaho' ? array_slice($words, 1) : $words);
  }

}
