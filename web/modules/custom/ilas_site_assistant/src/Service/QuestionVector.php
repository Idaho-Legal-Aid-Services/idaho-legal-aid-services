<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\search_api\IndexInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a question into its vector once per request.
 *
 * Page text and PDF text are searched with two queries on the same index.
 * Without this, each query would send the question to the embedding service
 * again. The vector is made the way the search backend makes it (same
 * provider, same model, read from the index's server), and handed to both
 * queries through the backend's "vector_input" option.
 */
class QuestionVector {

  /**
   * Vectors made in this request, keyed by engine and question.
   *
   * @var array<string, float[]>
   */
  private array $made = [];

  /**
   * Constructs the service.
   *
   * @param object|null $aiProviderManager
   *   The AI provider plugin manager (ai.provider), when the AI module is
   *   installed.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger.
   */
  public function __construct(
    protected ?object $aiProviderManager,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Returns the vector of a question for an index.
   *
   * @return float[]
   *   The vector, or an empty array when it could not be made; the caller
   *   then lets the search backend make it.
   */
  public function for(IndexInterface $index, string $question): array {
    $question = trim($question);
    if ($question === '' || $this->aiProviderManager === NULL || !class_exists(EmbeddingsInput::class)) {
      return [];
    }

    try {
      $engine = (string) ($index->getServerInstance()?->getBackendConfig()['embeddings_engine'] ?? '');
      if (!str_contains($engine, '__')) {
        return [];
      }
      $key = hash('sha256', $engine . "\n" . $question);
      if (!isset($this->made[$key])) {
        [$provider_id, $model_id] = explode('__', $engine, 2);
        $provider = $this->aiProviderManager->createInstance($provider_id);
        $vector = $provider->embeddings(new EmbeddingsInput($question, NULL), $model_id)->getNormalized();
        $this->made[$key] = is_array($vector) ? $vector : [];
      }

      return $this->made[$key];
    }
    catch (\Throwable $throwable) {
      $this->logger->notice('The question vector could not be made ahead of the search: @class', ['@class' => get_class($throwable)]);
      return [];
    }
  }

}
