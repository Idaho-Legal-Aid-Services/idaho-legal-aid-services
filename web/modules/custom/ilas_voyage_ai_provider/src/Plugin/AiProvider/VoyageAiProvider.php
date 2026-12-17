<?php

declare(strict_types=1);

namespace Drupal\ilas_voyage_ai_provider\Plugin\AiProvider;

use Drupal\Component\Serialization\Json;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;

/**
 * Plugin implementation of the 'ilas_voyage' provider.
 */
#[AiProvider(
  id: 'ilas_voyage',
  label: new TranslatableMarkup('Voyage AI'),
)]
final class VoyageAiProvider extends AiProviderClientBase implements EmbeddingsInterface {

  /**
   * Voyage embeddings endpoint.
   */
  private const API_ENDPOINT = 'https://api.voyageai.com/v1/embeddings';

  /**
   * Supported Voyage embeddings model.
   */
  private const MODEL_ID = 'voyage-law-2';

  /**
   * Supported Voyage embeddings model label.
   */
  private const MODEL_LABEL = 'Voyage Law 2';

  /**
   * Supported max input size in tokens.
   */
  private const MAX_INPUT_TOKENS = 16000;

  /**
   * Fixed vector size for voyage-law-2.
   */
  private const VECTOR_SIZE = 1024;

  /**
   * Seconds allowed for one embeddings call when no setting says otherwise.
   *
   * Without a value of its own the call inherits the AI module's 60 s
   * request timeout. On 2026-12-16 one stalled response held a visitor's
   * assistant request for that full minute, while the widget gives up after
   * 15 s (Sentry PHP-D1). Live calls in the 30 days before: 223 calls,
   * P50 249 ms, P95 462 ms, P99 511 ms, so 3 s is about six times P99.
   */
  private const DEFAULT_REQUEST_TIMEOUT = 3.0;

  /**
   * Seconds allowed to open the connection when no setting says otherwise.
   */
  private const DEFAULT_CONNECT_TIMEOUT = 2.0;

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    if ($operation_type !== NULL && $operation_type !== 'embeddings') {
      return [];
    }

    return [
      self::MODEL_ID => self::MODEL_LABEL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    if (!$this->getConfig()->get('api_key')) {
      return FALSE;
    }

    if ($operation_type !== NULL) {
      return in_array($operation_type, $this->getSupportedOperationTypes(), TRUE);
    }

    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['embeddings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
    // Search API AI uses the configured Key entity rather than runtime auth.
  }

  /**
   * {@inheritdoc}
   */
  public function embeddings(string|EmbeddingsInput $input, string $model_id, array $tags = []): EmbeddingsOutput {
    if ($input instanceof EmbeddingsInput) {
      $input = $input->getPrompt();
    }

    $response = $this->httpClient->request('POST', self::API_ENDPOINT, [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->loadApiKey(),
        'Content-Type' => 'application/json',
      ],
      'json' => [
        'model' => $model_id,
        'input' => [$input],
      ] + $this->configuration,
      'timeout' => $this->timeoutSetting('request_timeout', self::DEFAULT_REQUEST_TIMEOUT),
      'connect_timeout' => $this->timeoutSetting('connect_timeout', self::DEFAULT_CONNECT_TIMEOUT),
    ]);

    $payload = Json::decode((string) $response->getBody());
    if (!is_array($payload)) {
      throw new AiResponseErrorException('Voyage embeddings response was not valid JSON.');
    }

    $embedding = $payload['data'][0]['embedding'] ?? $payload['embeddings'][0] ?? NULL;
    if (!is_array($embedding)) {
      throw new AiResponseErrorException('Voyage embeddings response did not contain an embedding vector.');
    }

    return new EmbeddingsOutput($embedding, $payload, [
      'model_id' => $model_id,
      'tags' => $tags,
    ]);
  }

  /**
   * Reads a timeout in seconds from this module's settings.
   *
   * @param string $key
   *   The key in ilas_voyage_ai_provider.settings.
   * @param float $default
   *   The value used when the setting is missing or not a positive number,
   *   which is the case until the configuration has been imported.
   */
  private function timeoutSetting(string $key, float $default): float {
    $value = $this->getConfig()->get($key);

    return is_numeric($value) && (float) $value > 0 ? (float) $value : $default;
  }

  /**
   * {@inheritdoc}
   */
  public function maxEmbeddingsInput($model_id = ''): int {
    return self::MAX_INPUT_TOKENS;
  }

  /**
   * {@inheritdoc}
   */
  public function embeddingsVectorSize(string $model_id): int {
    return self::VECTOR_SIZE;
  }

  /**
   * {@inheritdoc}
   */
  public function getSetupData(): array {
    return [
      'key_config_name' => 'api_key',
      'default_models' => [
        'embeddings' => self::MODEL_ID,
      ],
    ];
  }

}
