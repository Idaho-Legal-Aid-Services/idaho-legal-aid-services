<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Makes reply text read as text.
 *
 * Replies are built with t(), which escapes placeholder values for HTML, but
 * the widget and the assistant page write every reply field to the page as
 * text. Without this step a visitor sees "Coeur d&#039;Alene" and
 * "family &amp; custody".
 *
 * Only apostrophes, quotation marks and ampersands are turned back. "&lt;"
 * and "&gt;" stay as they are, so this step can never produce a tag from
 * text a visitor typed, whatever a later reader does with the reply.
 */
final class PlainReplyText {

  /**
   * The entities turned back into their characters.
   */
  private const CHARACTERS = [
    '&#039;' => "'",
    '&#39;' => "'",
    '&apos;' => "'",
    '&quot;' => '"',
    '&amp;' => '&',
  ];

  /**
   * Returns one piece of reply text as plain text.
   */
  public static function decode(\Stringable|string $text): string {
    $text = (string) $text;
    return str_contains($text, '&') ? strtr($text, self::CHARACTERS) : $text;
  }

  /**
   * Returns a reply with every text value in it as plain text.
   *
   * Translated strings (objects) become strings on the way. Debug output,
   * under "_debug", is left exactly as it is.
   */
  public static function decodeAll(array $reply): array {
    foreach ($reply as $key => $value) {
      if ($key === '_debug') {
        continue;
      }
      if (is_array($value)) {
        $reply[$key] = self::decodeAll($value);
      }
      elseif (is_string($value) || $value instanceof \Stringable) {
        $reply[$key] = self::decode($value);
      }
    }
    return $reply;
  }

}
