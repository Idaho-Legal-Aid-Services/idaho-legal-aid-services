<?php

namespace Drupal\ilas_site_assistant\Service\Probe;

use Drupal\ilas_site_assistant\Service\FaqIndex;

/**
 * FAQ retrieval as the assistant runs it, for measurement only.
 *
 * Wired with a null cache so a measurement never reads or writes the query
 * cache or the cross-request vector backoff flag, and able to switch the
 * vector supplement off so keyword retrieval can be scored on its own.
 */
class ProbeFaqIndex extends FaqIndex {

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
   * Passage retrieval for this instance: NULL follows the site's setting.
   */
  private ?bool $passageForced = NULL;

  /**
   * Forces passage retrieval on or off, or (NULL) back to the site's setting.
   */
  public function setPassageRetrieval(?bool $forced): void {
    $this->passageForced = $forced;
  }

  /**
   * {@inheritdoc}
   */
  protected function passageRetrievalActive(): bool {
    if ($this->passageForced === NULL) {
      return parent::passageRetrievalActive();
    }

    return $this->passageForced
      && $this->passageRetriever !== NULL
      && !empty($this->getVectorSearchConfig()['enabled']);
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
