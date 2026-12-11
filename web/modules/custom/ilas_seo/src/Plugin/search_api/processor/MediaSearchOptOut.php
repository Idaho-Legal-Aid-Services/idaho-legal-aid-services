<?php

declare(strict_types=1);

namespace Drupal\ilas_seo\Plugin\search_api\processor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ilas_seo\ContentHygiene\SearchOptOut;
use Drupal\media\MediaInterface;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Processor\ProcessorPluginBase;

/**
 * Keeps media marked "Keep out of site search" out of an index.
 *
 * Every published media item is indexed in site search in its own right,
 * whether or not a page still uses it. A job posting PDF therefore stayed
 * findable after its posting was removed from the careers page
 * (docs/codex_audits/detached_paragraphs_audit.md, surface 5). Editors tick
 * the box on a temporary document; the document keeps working on its page and
 * by its link, and this processor keeps it out of the index.
 *
 * An item that was indexed before the box was ticked is removed the next time
 * it is indexed, because Search API deletes items a processor rejects.
 */
#[SearchApiProcessor(
  id: 'ilas_media_search_opt_out',
  label: new TranslatableMarkup('Media kept out of site search'),
  description: new TranslatableMarkup('Skips media whose "Keep out of site search" box is ticked.'),
  stages: [
    'alter_items' => 0,
  ],
)]
final class MediaSearchOptOut extends ProcessorPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function supportsIndex(IndexInterface $index) {
    foreach ($index->getDatasources() as $datasource) {
      if ($datasource->getEntityTypeId() === 'media') {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function alterIndexedItems(array &$items) {
    /** @var \Drupal\search_api\Item\ItemInterface $item */
    foreach ($items as $item_id => $item) {
      $object = $item->getOriginalObject()->getValue();
      if ($object instanceof MediaInterface && SearchOptOut::isOptedOut($object)) {
        unset($items[$item_id]);
      }
    }
  }

}
