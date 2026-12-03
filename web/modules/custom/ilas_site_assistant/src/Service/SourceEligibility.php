<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Decides whether a piece of site content may be an assistant source.
 *
 * Retrieval indexes hold every published FAQ and accordion paragraph. Most of
 * those rows are not what the assistant should quote:
 * - each translated version of a page owns its own copies of the page's
 *   accordion items, stored as English and often older than the current page;
 * - job postings are built from the same paragraph type as legal accordions;
 * - a paragraph removed from a page keeps pointing at that page;
 * - donor, board and policy pages use the same paragraph types.
 *
 * The verdict is computed from the host page downwards: a paragraph is only
 * eligible when the page's original-language version still references it,
 * through every level of nesting.
 */
class SourceEligibility {

  /**
   * The content may be used as an assistant source.
   */
  public const ELIGIBLE = 'eligible';

  /**
   * Referenced only by a translated version of its page.
   */
  public const TRANSLATION_CLONE = 'translation_clone';

  /**
   * No longer referenced by the page it points at, or it has no page.
   */
  public const DETACHED = 'detached';

  /**
   * The page, a containing section or the item itself is unpublished.
   */
  public const HOST_UNPUBLISHED = 'host_unpublished';

  /**
   * The page is not on the list of client-facing sources.
   */
  public const HOST_NOT_ALLOWED = 'host_not_allowed';

  /**
   * The content is a job posting.
   */
  public const JOB_POSTING = 'job_posting';

  /**
   * Node bundles that only ever hold job postings.
   */
  private const JOB_HOST_BUNDLES = ['employment', 'employment_application'];

  /**
   * Paragraph bundles that group job postings.
   */
  private const JOB_PARAGRAPH_BUNDLES = ['job_category'];

  /**
   * Upper bound on paragraph nesting, as a guard against reference loops.
   */
  private const MAX_DEPTH = 8;

  /**
   * Constructs a SourceEligibility object.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns TRUE when a verdict allows the content to be used.
   */
  public static function isEligible(string $verdict): bool {
    return $verdict === self::ELIGIBLE;
  }

  /**
   * Returns the verdict for a paragraph (FAQ item, accordion item, section).
   */
  public function paragraphVerdict(ParagraphInterface $paragraph): string {
    $child = $paragraph;
    $is_job = FALSE;
    $published = TRUE;

    for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
      if (!$child->isPublished()) {
        $published = FALSE;
      }
      if (in_array($child->bundle(), self::JOB_PARAGRAPH_BUNDLES, TRUE)) {
        $is_job = TRUE;
      }

      $parent = $child->getParentEntity();
      if (!$parent instanceof ContentEntityInterface) {
        return self::DETACHED;
      }

      $field_name = (string) ($child->get('parent_field_name')->value ?? '');
      $referencing_langcodes = $this->referencingLangcodes($parent, $field_name, $child);
      if ($referencing_langcodes === []) {
        return self::DETACHED;
      }

      if ($parent instanceof NodeInterface) {
        if ($is_job || in_array($parent->bundle(), self::JOB_HOST_BUNDLES, TRUE)) {
          return self::JOB_POSTING;
        }
        $original_langcode = $parent->getUntranslated()->language()->getId();
        if (!in_array($original_langcode, $referencing_langcodes, TRUE)) {
          return self::TRANSLATION_CLONE;
        }
        if (!$published) {
          return self::HOST_UNPUBLISHED;
        }
        return $this->nodeVerdict($parent);
      }

      if (!$parent instanceof ParagraphInterface) {
        // Paragraphs hosted by anything other than a page (blocks, terms) are
        // not client-facing legal content.
        return self::HOST_NOT_ALLOWED;
      }

      $child = $parent;
    }

    return self::DETACHED;
  }

  /**
   * Returns the verdict for a page used directly as a source.
   */
  public function nodeVerdict(NodeInterface $node): string {
    if (in_array($node->bundle(), self::JOB_HOST_BUNDLES, TRUE)) {
      return self::JOB_POSTING;
    }
    if (!$node->getUntranslated()->isPublished()) {
      return self::HOST_UNPUBLISHED;
    }

    $settings = $this->configFactory->get('ilas_site_assistant.settings')->get('retrieval_eligibility') ?? [];
    $bundles = array_map('strval', (array) ($settings['host_bundles'] ?? []));
    $uuids = array_map('strval', (array) ($settings['host_uuids'] ?? []));

    if (in_array($node->bundle(), $bundles, TRUE) || in_array((string) $node->uuid(), $uuids, TRUE)) {
      return self::ELIGIBLE;
    }

    return self::HOST_NOT_ALLOWED;
  }

  /**
   * Lists the parent translations whose field still references the child.
   *
   * @return string[]
   *   Language codes of the parent translations that reference the child. For
   *   a field that is not translatable this is every translation or none.
   */
  private function referencingLangcodes(ContentEntityInterface $parent, string $field_name, ParagraphInterface $child): array {
    if ($field_name === '' || !$parent->hasField($field_name)) {
      return [];
    }

    $child_id = (int) $child->id();
    $langcodes = [];
    foreach (array_keys($parent->getTranslationLanguages()) as $langcode) {
      foreach ($parent->getTranslation($langcode)->get($field_name) as $item) {
        if ((int) ($item->target_id ?? 0) === $child_id) {
          $langcodes[] = (string) $langcode;
          break;
        }
      }
    }

    return $langcodes;
  }

}
