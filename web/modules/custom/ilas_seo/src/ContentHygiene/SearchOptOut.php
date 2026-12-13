<?php

declare(strict_types=1);

namespace Drupal\ilas_seo\ContentHygiene;

use Drupal\media\MediaInterface;

/**
 * The "Keep out of site search" checkbox on media.
 *
 * Editors tick it on temporary documents such as job posting PDFs. The
 * document keeps working on its page and by its link; it is only left out of
 * site search. This class is the one place that names the field and reads it,
 * and it has no dependency on Search API so that any code can ask.
 */
final class SearchOptOut {

  /**
   * The boolean field editors tick on a media item.
   */
  public const FIELD = 'field_exclude_from_search';

  /**
   * Whether a media item is marked to stay out of site search.
   */
  public static function isOptedOut(MediaInterface $media): bool {
    return $media->hasField(self::FIELD) && (bool) $media->get(self::FIELD)->value;
  }

}
