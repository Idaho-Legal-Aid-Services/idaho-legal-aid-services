<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Takes identifiers out of a visitor's message so the rest can be answered.
 *
 * A message with a phone number or an email address in it used to be refused
 * whole. Now the identifier is removed and the question is answered, with a
 * line saying so (audit backlog B-004; wording approved by the site lead on
 * 17 December 2026).
 *
 * This is not PiiRedactor. That class cleans text before it is stored or
 * logged, where removing too much costs nothing. Here the text left over is
 * what gets routed, searched and answered, so only things that have the
 * shape of an identifier go: an email address, a phone number, a Social
 * Security or card number, a date of birth, a case or licence number, a
 * street address, a name given as "my name is ...", and a statement of the
 * visitor's own immigration status. Words alone never count
 * ("social security", "case number", "my name is on the lease"), and neither
 * do plain dates and amounts, which a question about a deadline or a debt
 * needs.
 */
final class PersonalDetailsRemover {

  /**
   * Phone numbers that belong to the organisation, digits only.
   *
   * A visitor who types the advice line's own number has shared nothing
   * about themselves.
   */
  private const OUR_NUMBERS = ['2087467541', '8663450106'];

  /**
   * Street words that are nothing else in ordinary English.
   */
  private const STREET = 'street|st|avenue|ave|road|rd|lane|ln|boulevard|blvd';

  /**
   * Street words that are also ordinary words: only after capitalised names.
   */
  private const STREET_AMBIGUOUS = 'Court|Ct|Way|Place|Pl|Drive|Dr|Circle|Cir|Loop|Trail';

  /**
   * Removes identifiers from a message.
   *
   * @return array{text: string, removed: string[]}
   *   The message without them, and the kinds removed (for counting; never
   *   the values).
   */
  public static function remove(string $message): array {
    $removed = [];
    $text = $message;

    $take = static function (string $kind, string $pattern, string $replacement = '') use (&$text, &$removed): void {
      $result = preg_replace($pattern, $replacement, $text, -1, $count);
      if ($result !== NULL && $count > 0) {
        $text = $result;
        $removed[$kind] = TRUE;
      }
    };

    $take('email', '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/');

    // Social Security numbers: 123-45-6789, 123 45 6789, or nine digits after
    // the words.
    $take('ssn', '/\b\d{3}-\d{2}-\d{4}\b/');
    $take('ssn', '/\b\d{3}\s\d{2}\s\d{4}\b/');
    $take('ssn', '/\b(ssn|social\s*security(?:\s*number)?)(\s*(?:is|[:=#])?\s*)\d{9}\b/i', '$1');

    // Card numbers: 13 to 19 digits that pass the card check.
    $text = (string) preg_replace_callback('/\b(?:\d[ \-]?){12,18}\d\b/', static function (array $match) use (&$removed): string {
      $digits = (string) preg_replace('/\D/', '', $match[0]);
      if (self::passesCardCheck($digits)) {
        $removed['card'] = TRUE;
        return '';
      }
      return $match[0];
    }, $text);

    // Phone numbers, except the organisation's own.
    $text = (string) preg_replace_callback(
      '/(?<!\d)(?:\+?1[-.\s]?)?(?:\(\d{3}\)\s*|\d{3}[-.\s]?)\d{3}[-.\s]?\d{4}(?!\d)/',
      static function (array $match) use (&$removed): string {
        $digits = substr((string) preg_replace('/\D/', '', $match[0]), -10);
        if (in_array($digits, self::OUR_NUMBERS, TRUE)) {
          return $match[0];
        }
        $removed['phone'] = TRUE;
        return '';
      },
      $text
    );

    // A date of birth: the words, then a date. Other dates stay.
    $take('date_of_birth', '/\b(born(?:\s+on)?|dob|date\s+of\s+birth|fecha\s+de\s+nacimiento)(\s*(?:is|[:=])?\s*)\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}/iu', '$1');

    // Court case numbers: Idaho's own form, or a number after the words.
    $take('case_number', '/\b(?:CV|DR|CR|JV|MH|SP)\d{0,2}-\d{2,4}-\d{2,8}\b/i');
    $take('case_number', '/\b((?:case|docket|file)\s+(?:number|no\.?|#))(\s*(?:is|[:=])?\s*)(?=[\w\-]*\d)[\w\-]+/i', '$1');

    // A driver's licence number after the words.
    $take('licence_number', '/\b((?:driver\'?s?\s+)?licen[sc]e\s+(?:number|no\.?|#))(\s*(?:is|[:=])?\s*)(?=[\w\-]*\d)[\w\-]+/i', '$1');

    // A street address: after "my address is" or "I live at", or a house
    // number with a street name.
    $take('address', '/\b(my\s+address\s+is|i\s+live\s+at|mi\s+direcci(?:o|\x{F3})n\s+es|vivo\s+en)\s+\d{1,5}(?!\s+(?:with|and|my|the|a|an|home|in|on|years?|months?)\b)(?:\s+[\w.#\-]+){1,6}?(?:,\s*(?:[A-Za-z.]+\s*){1,3}?)*?(?:\s*\d{5}(?:-\d{4})?)?(?=\s+(?:and|but|so|because|y|pero)\b|\s*[.!?\n]|\s*$)/iu', '$1');
    $take('address', '/\b\d{1,5}\s+(?!(?:days?|weeks?|months?|years?|dollars?|kids?|children|people|times|hours?|miles?|percent)\b)(?:[A-Za-z0-9.]+\s+){1,3}(?:' . self::STREET . ')\b\.?(?:,?\s+(?:apt|apartment|unit|suite|ste|#)\.?\s*[\w\-]+)?/i');
    $take('address', '/\b\d{1,5}\s+(?:[NSEW]\.?\s+)?(?:[A-Z][A-Za-z0-9.]*\s+){1,3}(?:' . self::STREET_AMBIGUOUS . ')\b\.?(?:,?\s+(?:apt|apartment|unit|suite|ste|#)\.?\s*[\w\-]+)?/');

    // A street named after "my address is" or "I live at/on", with no house
    // number: "my address is elm street".
    $take('address', '/\b(my\s+address\s+is|i\s+live\s+(?:at|on))\s+(?:[A-Za-z0-9.]+\s+){1,3}(?:' . self::STREET . '|court|ct|way|place|pl|drive|dr)\b\.?/i', '$1');

    // A name the visitor gives as their own: the word after "my name is",
    // a second one when it reads as a surname, and a third when it is
    // written with a capital ("John Alexander Smith"). People type names
    // without capitals, so a capital is not required for the first two; "my
    // name is on the lease" and "my name is misspelled" are told apart by the
    // word itself.
    $not_a_name = 'on|in|at|not|no|the|a|an|also|still|only|listed|spelled|spelt|misspelled|mispelled|wrong|incorrect|different|missing|written|printed|being|used|getting|already|now|what|there|here|shown|showing|removed|off|and|or|but|so|my|i|we|it|is|was|to|for|from|with';
    $text = (string) preg_replace_callback(
      '/\b((?i:my\s+name\s+is|my\s+name\'?s|i\s+am\s+called|i\'?m\s+called|me\s+llamo|mi\s+nombre\s+es))\s+(?!(?i:' . $not_a_name . ')\b)([\p{L}][\p{L}\p{M}\'\-]+)(\s+(?!(?i:' . $not_a_name . '|can|need|have|am|who|how|please|que|y)\b)[\p{L}][\p{L}\p{M}\'\-]+)?(\s+\p{Lu}[\p{L}\p{M}\'\-]+)?/u',
      static function (array $match) use (&$removed): string {
        $removed['name'] = TRUE;
        return $match[1];
      },
      $text
    );

    // A statement of the visitor's own immigration status. The site lead's
    // decision of 17 December 2026: take the statement out and answer the
    // rest, so that it is not stored or sent on and the person is not turned
    // away for having said it.
    $take('immigration_status', '/\b(?:i\'?m|i\s+am|we\'?re|we\s+are|estoy|soy)\s+(?:an?\s+)?(?:undocumented|illegal(?:\s+(?:immigrant|alien))?|here\s+illegally|not\s+(?:a\s+)?(?:legal|documented|citizen)|a\s+(?:u\.?s\.?\s+)?citizen|indocumentad[oa]|ilegal|sin\s+papeles)\b(?!\s+(?:parked|eviction|lockout))/iu');
    $take('immigration_status', '/\b(?:i|we)\s+(?:have\s+no|don\'?t\s+have|do\s+not\s+have)\s+(?:papers|legal\s+status|documents)\b/i');
    $take('immigration_status', '/\bmy\s+immigration\s+status\s+is\s+[\w\-]+/i');

    // The same said of someone close: "my husband is illegal and afraid to go
    // to court". The person stays in the sentence, the status goes. After a
    // bare pronoun the word "illegal" alone is left: "they are illegal" is as
    // often said of fees.
    $family = '(?:my\s+)?(?:husband|wife|spouse|partner|boyfriend|girlfriend|fianc[e\x{E9}]e?|son|daughter|kids?|child(?:ren)?|mom|mother|dad|father|parents?|brother|sister|family|roommate|friend)';
    $status = '(?:an?\s+)?(?:undocumented|here\s+illegally|not\s+(?:a\s+)?(?:legal|documented|citizens?)|indocumentad[oa]s?|sin\s+papeles)';
    $take('immigration_status', '/\b(' . $family . ')\s+(?:is|are|es|son)\s+(?:' . $status . '|(?:an?\s+)?illegal(?:\s+(?:immigrants?|aliens?))?)\b(?!\s+(?:parked|eviction|lockout))/iu', '$1');
    $take('immigration_status', '/\b(he|she|they)(?:\s+(?:is|are)|\'s|\'re)\s+' . $status . '\b/iu', '$1');

    if ($removed === []) {
      return ['text' => $message, 'removed' => []];
    }

    // Tidy what the removals left behind.
    $text = (string) preg_replace('/[ \t]{2,}/', ' ', $text);
    $text = (string) preg_replace('/\s+([,.!?;:])/', '$1', $text);
    $text = trim((string) preg_replace('/^[\s,;:.]+/', '', $text));
    // A removal can leave a word hanging: "Can I get help if?" or a sentence
    // that now starts with "and".
    $text = (string) preg_replace('/\s+(?:if|because|since|although|though|as|that|when|and|but)\s*(?=[?.!,]|$)/i', '', $text);
    $text = trim((string) preg_replace('/^(?:and|but|so|because|y|pero)\b[\s,]*/i', '', $text));

    return ['text' => $text, 'removed' => array_keys($removed)];
  }

  /**
   * Whether a string of digits is a plausible card number (Luhn check).
   */
  private static function passesCardCheck(string $digits): bool {
    $length = strlen($digits);
    if ($length < 13 || $length > 19) {
      return FALSE;
    }
    $sum = 0;
    $parity = $length % 2;
    for ($i = 0; $i < $length; $i++) {
      $digit = (int) $digits[$i];
      if ($i % 2 === $parity) {
        $digit *= 2;
        if ($digit > 9) {
          $digit -= 9;
        }
      }
      $sum += $digit;
    }
    return $sum % 10 === 0;
  }

}
