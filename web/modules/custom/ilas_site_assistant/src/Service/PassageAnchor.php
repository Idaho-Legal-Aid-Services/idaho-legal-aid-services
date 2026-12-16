<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Works out the page anchor of an accordion or FAQ item.
 *
 * The anchor is the id the page template writes on the item, so a link to
 * "page#anchor" opens that item. The rule mirrors
 * paragraph--accordion_section.html.twig and
 * paragraph--faq-smart-section.html.twig in the theme: the editor's own anchor
 * (field_anchor_id) when set, otherwise one made from the item's title.
 *
 * FaqIndex::generateAnchorSlug() is an older copy of this rule that also
 * collapses runs of hyphens, which the template does not do; for a title such
 * as "Eviction - what to expect" the two differ and the older link misses the
 * item. Passages use this class.
 */
final class PassageAnchor {

  /**
   * The template cuts a title-made anchor to this many characters.
   */
  public const MAX_LENGTH = 80;

  /**
   * Characters the template turns into hyphens or removes.
   */
  private const REPLACEMENTS = [
    ' ' => '-',
    '/' => '-',
    "'" => '',
    '"' => '',
    '?' => '',
    ':' => '',
    '(' => '',
    ')' => '',
    ',' => '',
    '.' => '',
    '!' => '',
  ];

  /**
   * Returns the anchor the page template gives an item.
   *
   * @param string|null $custom_anchor
   *   The item's field_anchor_id value, if it has one.
   * @param string|null $title
   *   The item's title or question.
   * @param string $fallback
   *   What the template uses when the item has no title: "item-<id>" for an
   *   accordion item, "faq-<id>" for an FAQ item.
   *
   * @return string
   *   The anchor without the leading "#"; empty when the template would write
   *   an empty id.
   */
  public static function forItem(?string $custom_anchor, ?string $title, string $fallback): string {
    // Twig's "if custom_anchor": an empty string and "0" count as not set.
    if ($custom_anchor !== NULL && $custom_anchor !== '' && $custom_anchor !== '0') {
      return $custom_anchor;
    }

    // Twig's default filter replaces only a missing or empty value.
    return self::fromTitle($title === NULL || $title === '' ? $fallback : $title);
  }

  /**
   * Makes an anchor from a title the way the page template does.
   *
   * Lower case, spaces and slashes to hyphens, the characters ' " ? : ( ) , .
   * and ! removed, cut to 80 characters, hyphens trimmed from both ends. Runs
   * of hyphens are kept, as in the template.
   */
  public static function fromTitle(string $title): string {
    $anchor = mb_strtolower($title, 'UTF-8');
    $anchor = strtr($anchor, self::REPLACEMENTS);
    $anchor = mb_substr($anchor, 0, self::MAX_LENGTH, 'UTF-8');

    return trim($anchor, '-');
  }

}
