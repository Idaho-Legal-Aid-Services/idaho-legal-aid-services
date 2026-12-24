<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

/**
 * The sign-off that lets the assistant read a PDF.
 *
 * A PDF's text is searched only while a member of staff's sign-off is
 * current (rule approved by the site lead on 10 December 2026,
 * docs/codex_plans/pdf_passages_rule_plan.md, clauses 1 and 2):
 *
 * - the document is marked "may be quoted" and has a sign-off date;
 * - the sign-off is not older than VALID_MONTHS months;
 * - the document is published, is a PDF, and is in English or Spanish;
 * - staff have given the document a title. Most documents are named after
 *   their file ("custody-basics-guide.pdf"); such a name is not shown to
 *   visitors, so the PDF is not offered until a title has been typed (the
 *   site lead's decision of 17 December 2026).
 *
 * Everything else is "link only": the assistant may link to the document, as
 * it always could, and never reads it. Replacing the file ends the sign-off
 * (see ilas_site_assistant_media_presave()).
 */
final class PdfSignOff {

  public const USE_QUOTE = 'quote';
  public const USE_LINK = 'link';
  public const USE_NONE = 'none';

  public const FIELD_USE = 'field_assistant_use';
  public const FIELD_SIGNED_OFF = 'field_assistant_signed_off';
  public const FIELD_LANGUAGE = 'field_assistant_language';
  public const FIELD_FILE = 'field_media_document';

  public const BUNDLE = 'document';

  /**
   * How long a sign-off lasts.
   */
  public const VALID_MONTHS = 12;

  /**
   * Languages the assistant answers in.
   */
  public const LANGUAGES = ['en', 'es'];

  public const CURRENT = 'current';
  public const NOT_ALLOWED = 'not_allowed';
  public const NO_DATE = 'no_sign_off_date';
  public const LAPSED = 'sign_off_lapsed';
  public const NOT_A_PDF = 'not_a_pdf';
  public const UNPUBLISHED = 'unpublished';
  public const NO_LANGUAGE = 'no_language';
  public const NO_TITLE = 'needs_a_title';

  /**
   * Reads what the sign-off rule needs from a document.
   *
   * @return array{mid: int, title: string, published: bool, use: string, signed_off: string, language: string, uri: string, mime: string, file_uuid: string}
   *   Plain values; "use", "signed_off" and "language" are '' when not set.
   */
  public static function facts(MediaInterface $media): array {
    $value = static fn (string $field): string => $media->hasField($field) && !$media->get($field)->isEmpty()
      ? (string) $media->get($field)->value
      : '';
    $file = $media->hasField(self::FIELD_FILE) && !$media->get(self::FIELD_FILE)->isEmpty()
      ? $media->get(self::FIELD_FILE)->entity
      : NULL;

    return [
      'mid' => (int) $media->id(),
      'title' => (string) $media->label(),
      'published' => $media->bundle() === self::BUNDLE && $media->isPublished(),
      'use' => $value(self::FIELD_USE),
      'signed_off' => substr($value(self::FIELD_SIGNED_OFF), 0, 10),
      'language' => $value(self::FIELD_LANGUAGE),
      'uri' => $file instanceof FileInterface ? (string) $file->getFileUri() : '',
      'mime' => $file instanceof FileInterface ? (string) $file->getMimeType() : '',
      'file_uuid' => $file instanceof FileInterface ? (string) $file->uuid() : '',
    ];
  }

  /**
   * Says whether the assistant may read the document today, and if not, why.
   *
   * @param array<string, mixed> $facts
   *   From facts().
   * @param int $now
   *   The current time.
   *
   * @return string
   *   CURRENT, or the first reason the document is link only.
   */
  public static function verdict(array $facts, int $now): string {
    if (($facts['use'] ?? '') !== self::USE_QUOTE) {
      return self::NOT_ALLOWED;
    }
    if (empty($facts['published'])) {
      return self::UNPUBLISHED;
    }
    if (($facts['mime'] ?? '') !== 'application/pdf' || ($facts['uri'] ?? '') === '') {
      return self::NOT_A_PDF;
    }
    if (!in_array($facts['language'] ?? '', self::LANGUAGES, TRUE)) {
      return self::NO_LANGUAGE;
    }
    $lapses = self::lapsesOn((string) ($facts['signed_off'] ?? ''));
    if ($lapses === NULL) {
      return self::NO_DATE;
    }
    $today = gmdate('Y-m-d', $now);
    // A sign-off dated in the future is not one yet.
    if ($facts['signed_off'] > $today || $lapses <= $today) {
      return self::LAPSED;
    }
    if (!self::hasTypedTitle((string) ($facts['title'] ?? ''), (string) $facts['uri'])) {
      return self::NO_TITLE;
    }

    return self::CURRENT;
  }

  /**
   * Tells whether the assistant may read the document today.
   *
   * @param array<string, mixed> $facts
   *   From facts().
   * @param int $now
   *   The current time.
   */
  public static function isCurrent(array $facts, int $now): bool {
    return self::verdict($facts, $now) === self::CURRENT;
  }

  /**
   * Tells whether a document's name is a title someone typed.
   *
   * A name that is a file name ("custody-basics-guide.pdf", or the name of
   * the document's own file) is what the upload filled in, not a title.
   *
   * @param string $title
   *   The document's name.
   * @param string $uri
   *   The document's file.
   */
  public static function hasTypedTitle(string $title, string $uri): bool {
    $title = trim($title);
    if ($title === '' || preg_match('/\.[a-z0-9]{2,5}$/i', $title)) {
      return FALSE;
    }
    $file_name = pathinfo($uri, PATHINFO_FILENAME);

    return $file_name === '' || strcasecmp($title, $file_name) !== 0;
  }

  /**
   * Returns the first day a sign-off no longer counts.
   *
   * @param string $signed_off
   *   The sign-off date, YYYY-MM-DD.
   *
   * @return string|null
   *   YYYY-MM-DD, or NULL when the date is missing or not a date.
   */
  public static function lapsesOn(string $signed_off): ?string {
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $signed_off, new \DateTimeZone('UTC'));
    if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $signed_off) {
      return NULL;
    }

    return $date->modify('+' . self::VALID_MONTHS . ' months')->format('Y-m-d');
  }

}
