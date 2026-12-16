<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Component\Utility\Html;

/**
 * Cuts the text of one page item into passages.
 *
 * An item (an accordion item, an FAQ answer, a page's main text) of up to
 * MAX_WORDS words stays one passage. A longer one is cut between its blocks
 * (paragraphs, list items, table rows) into parts of about TARGET_WORDS words.
 * Text is never rewritten: every word of the item appears once, in order, and
 * a heading inside the text stays with the block that follows it.
 */
final class PassageSplitter {

  /**
   * An item of up to this many words is one passage.
   */
  public const MAX_WORDS = 450;

  /**
   * Parts of a longer item hold about this many words.
   */
  public const TARGET_WORDS = 350;

  /**
   * A last part shorter than this joins the part before it when that fits.
   */
  public const MIN_TAIL_WORDS = 40;

  /**
   * Elements whose content is never passage text.
   */
  private const SKIPPED = [
    'script', 'style', 'noscript', 'template', 'svg', 'form', 'button',
    'select', 'textarea', 'iframe', 'object', 'audio', 'video',
  ];

  /**
   * Elements that start and end a block of text.
   */
  private const BLOCKS = [
    'p', 'div', 'li', 'ul', 'ol', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody',
    'tfoot', 'tr', 'caption', 'blockquote', 'pre', 'section', 'article',
    'aside', 'header', 'footer', 'figure', 'figcaption', 'address', 'details',
    'summary', 'hr', 'br',
  ];

  /**
   * Heading elements.
   */
  private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

  /**
   * Table cells: kept on their row's line, separated by a space.
   */
  private const CELLS = ['td', 'th'];

  /**
   * Cuts an item's HTML into passage texts.
   *
   * @param string $html
   *   The item's text as HTML. Escape plain text before passing it.
   * @param int $max_words
   *   Largest item kept whole.
   * @param int $target_words
   *   Size aimed at for the parts of a longer item.
   *
   * @return string[]
   *   Plain-text passages in reading order, blocks separated by a line break.
   *   Empty when the item has no text.
   */
  public static function split(string $html, int $max_words = self::MAX_WORDS, int $target_words = self::TARGET_WORDS): array {
    $blocks = self::blocks($html);
    if ($blocks === []) {
      return [];
    }

    $target_words = max(1, min($target_words, $max_words));
    $texts = array_column($blocks, 'text');
    if (self::countWords(implode(' ', $texts)) <= $max_words) {
      return [implode("\n", $texts)];
    }

    $parts = [];
    $current = [];
    $current_words = 0;
    $flush = static function () use (&$parts, &$current, &$current_words): void {
      if ($current !== []) {
        $parts[] = implode("\n", $current);
      }
      $current = [];
      $current_words = 0;
    };

    foreach (self::units($blocks) as $unit) {
      $words = self::countWords($unit);
      if ($words > $target_words) {
        // One block longer than a part: cut it between sentences. Its last
        // piece stays open so short blocks after it can join it.
        foreach (self::cutLongText($unit, $target_words) as $piece) {
          $flush();
          $current = [$piece];
          $current_words = self::countWords($piece);
        }
        continue;
      }
      if ($current !== [] && $current_words + $words > $target_words) {
        $flush();
      }
      $current[] = $unit;
      $current_words += $words;
    }
    $flush();

    return self::mergeShortTail($parts, $max_words);
  }

  /**
   * Returns an item's text without markup, blocks separated by a line break.
   */
  public static function plainText(string $html): string {
    return implode("\n", array_column(self::blocks($html), 'text'));
  }

  /**
   * Counts the words of a text.
   */
  public static function countWords(string $text): int {
    return (int) preg_match_all('/\S+/u', $text);
  }

  /**
   * Reads HTML into its blocks of text.
   *
   * @return array<int, array{text: string, heading: bool}>
   *   The non-empty blocks in reading order.
   */
  public static function blocks(string $html): array {
    if (trim($html) === '') {
      return [];
    }

    $body = Html::load($html)->getElementsByTagName('body')->item(0);
    if (!$body instanceof \DOMNode) {
      return [];
    }

    $blocks = [];
    $buffer = '';
    $close = static function (bool $heading) use (&$blocks, &$buffer): void {
      $text = self::normalize($buffer);
      $buffer = '';
      if ($text !== '') {
        $blocks[] = ['text' => $text, 'heading' => $heading];
      }
    };
    self::walk($body, $buffer, $close);
    $close(FALSE);

    return $blocks;
  }

  /**
   * Collects text below a node, closing a block at every block boundary.
   *
   * @param \DOMNode $node
   *   The node whose children are read.
   * @param string $buffer
   *   Text of the block being read.
   * @param callable $close
   *   Ends the block being read; its argument says whether it is a heading.
   */
  private static function walk(\DOMNode $node, string &$buffer, callable $close): void {
    foreach ($node->childNodes as $child) {
      if ($child instanceof \DOMText) {
        $buffer .= $child->nodeValue;
        continue;
      }
      if (!$child instanceof \DOMElement) {
        // Comments and processing instructions.
        continue;
      }

      $tag = strtolower($child->nodeName);
      if (in_array($tag, self::SKIPPED, TRUE)) {
        continue;
      }
      if (in_array($tag, self::HEADINGS, TRUE)) {
        $close(FALSE);
        self::walk($child, $buffer, $close);
        $close(TRUE);
        continue;
      }
      if (in_array($tag, self::BLOCKS, TRUE)) {
        $close(FALSE);
        self::walk($child, $buffer, $close);
        $close(FALSE);
        continue;
      }

      self::walk($child, $buffer, $close);
      if (in_array($tag, self::CELLS, TRUE)) {
        $buffer .= ' ';
      }
    }
  }

  /**
   * Joins each heading to the block after it.
   *
   * @param array<int, array{text: string, heading: bool}> $blocks
   *   Blocks from blocks().
   *
   * @return string[]
   *   The units a part is filled with.
   */
  private static function units(array $blocks): array {
    $units = [];
    $headings = [];
    foreach ($blocks as $block) {
      if ($block['heading']) {
        $headings[] = $block['text'];
        continue;
      }
      $units[] = implode("\n", [...$headings, $block['text']]);
      $headings = [];
    }
    if ($headings !== []) {
      // Headings with nothing after them.
      $units[] = implode("\n", $headings);
    }

    return $units;
  }

  /**
   * Cuts one long block between sentences, or between words if it must.
   *
   * @return string[]
   *   Pieces of at most $target_words words.
   */
  private static function cutLongText(string $text, int $target_words): array {
    $sentences = preg_split('/(?<=[.!?;:])\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];

    $pieces = [];
    $current = [];
    $current_words = 0;
    foreach ($sentences as $sentence) {
      $words = preg_split('/\s+/u', $sentence, -1, PREG_SPLIT_NO_EMPTY) ?: [];
      if (count($words) > $target_words) {
        if ($current !== []) {
          $pieces[] = implode(' ', $current);
          $current = [];
          $current_words = 0;
        }
        foreach (array_chunk($words, $target_words) as $chunk) {
          $pieces[] = implode(' ', $chunk);
        }
        continue;
      }
      if ($current !== [] && $current_words + count($words) > $target_words) {
        $pieces[] = implode(' ', $current);
        $current = [];
        $current_words = 0;
      }
      $current[] = $sentence;
      $current_words += count($words);
    }
    if ($current !== []) {
      $pieces[] = implode(' ', $current);
    }

    return $pieces;
  }

  /**
   * Joins a very short last part to the part before it when the sum fits.
   *
   * @param string[] $parts
   *   The parts of one item.
   * @param int $max_words
   *   Largest passage allowed.
   *
   * @return string[]
   *   The parts, possibly one fewer.
   */
  private static function mergeShortTail(array $parts, int $max_words): array {
    $count = count($parts);
    if ($count < 2) {
      return $parts;
    }

    $tail_words = self::countWords($parts[$count - 1]);
    if ($tail_words >= self::MIN_TAIL_WORDS) {
      return $parts;
    }
    if (self::countWords($parts[$count - 2]) + $tail_words > $max_words) {
      return $parts;
    }

    $tail = array_pop($parts);
    $parts[$count - 2] .= "\n" . $tail;

    return $parts;
  }

  /**
   * Collapses white space, including non-breaking spaces, and trims.
   */
  private static function normalize(string $text): string {
    $text = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], [' ', '', ''], $text);

    return trim((string) preg_replace('/\s+/u', ' ', $text));
  }

}
