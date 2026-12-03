<?php

namespace Drupal\ilas_site_assistant\Service\Probe;

use Drupal\ilas_site_assistant\Service\ResourceFinder;

/**
 * Resource retrieval as the assistant runs it, for measurement only.
 *
 * Wired with a null cache so a measurement never reads or writes the query
 * cache or the cross-request vector backoff flag, and able to switch the
 * vector supplement off so keyword retrieval can be scored on its own.
 */
class ProbeResourceFinder extends ResourceFinder {

  /**
   * Whether the vector supplement is switched off for this instance.
   */
  private bool $vectorDisabled = FALSE;

  /**
   * Switches the vector supplement off or back to the configured state.
   */
  public function setVectorDisabled(bool $disabled): void {
    $this->vectorDisabled = $disabled;
  }

  /**
   * {@inheritdoc}
   */
  protected function getVectorSearchConfig(): array {
    $config = parent::getVectorSearchConfig();
    if ($this->vectorDisabled) {
      $config['enabled'] = FALSE;
    }
    return $config;
  }

}
