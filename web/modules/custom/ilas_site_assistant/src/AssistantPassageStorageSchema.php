<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the unique key and the page index to the assistant passage table.
 */
class AssistantPassageStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * {@inheritdoc}
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);

    $base_table = $this->storage->getBaseTable();
    if ($base_table && isset($schema[$base_table]['fields']['passage_key'], $schema[$base_table]['fields']['host_nid'])) {
      // One row per source position: a rebuild can never leave two rows for
      // the same piece of text.
      $schema[$base_table]['unique keys'] += [
        'assistant_passage__passage_key' => ['passage_key'],
      ];
      $schema[$base_table]['indexes'] += [
        'assistant_passage__host_nid' => ['host_nid'],
      ];
    }

    return $schema;
  }

}
