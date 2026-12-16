<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * The text of a passage as the vector index embeds it.
 *
 * Page title, then the heading path, then the passage text, in reading
 * order, separated by blank lines. Computed, so it can never disagree with
 * the stored columns.
 */
final class PassageEmbeddingTextItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $passage = $this->getEntity();
    $parts = [];
    foreach (['title', 'heading_path', 'text'] as $field_name) {
      $value = trim((string) $passage->get($field_name)->value);
      if ($value !== '') {
        $parts[] = $value;
      }
    }
    $this->list[0] = $this->createItem(0, implode("\n\n", $parts));
  }

}
