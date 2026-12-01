<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\EventSubscriber;

use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Config\StorageTransformEvent;
use Drupal\ilas_site_assistant\Service\LexiconOverrides;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps staff-entered lexicon overrides out of configuration sync.
 *
 * Typo fixes and topic aliases are added on the live site from the gap review
 * screen and the assistant settings form. They live inside
 * ilas_site_assistant.settings, which is exported, so without this every
 * config import (each deploy) would replace them with the empty exported value.
 *
 * On import the site's current value of the key wins. On export the key is
 * written empty, so exporting a local copy never commits staff phrases.
 */
final class LexiconOverridesConfigSubscriber implements EventSubscriberInterface {

  /**
   * The value written to the sync directory.
   */
  private const EXPORTED_VALUE = ['typos' => [], 'topic_aliases' => []];

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    private readonly StorageInterface $activeStorage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::STORAGE_TRANSFORM_IMPORT => 'onImportTransform',
      ConfigEvents::STORAGE_TRANSFORM_EXPORT => 'onExportTransform',
    ];
  }

  /**
   * Carries the site's current overrides into the configuration to import.
   */
  public function onImportTransform(StorageTransformEvent $event): void {
    $incoming_storage = $event->getStorage();
    $incoming = $incoming_storage->read(LexiconOverrides::CONFIG_NAME);
    $active = $this->activeStorage->read(LexiconOverrides::CONFIG_NAME);

    // Nothing to keep on a first import, and nothing to do when the import
    // does not carry the settings at all.
    if (!is_array($incoming) || !is_array($active) || !array_key_exists(LexiconOverrides::CONFIG_KEY, $active)) {
      return;
    }

    $incoming[LexiconOverrides::CONFIG_KEY] = $active[LexiconOverrides::CONFIG_KEY];
    $incoming_storage->write(LexiconOverrides::CONFIG_NAME, $incoming);
  }

  /**
   * Exports the overrides as empty.
   */
  public function onExportTransform(StorageTransformEvent $event): void {
    $outgoing_storage = $event->getStorage();
    $outgoing = $outgoing_storage->read(LexiconOverrides::CONFIG_NAME);
    if (!is_array($outgoing) || !array_key_exists(LexiconOverrides::CONFIG_KEY, $outgoing)) {
      return;
    }

    $outgoing[LexiconOverrides::CONFIG_KEY] = self::EXPORTED_VALUE;
    $outgoing_storage->write(LexiconOverrides::CONFIG_NAME, $outgoing);
  }

}
