<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Plugin\VdbProvider;

use Drupal\ai\Attribute\AiVdbProvider;
use Drupal\ai\Base\AiVdbProviderClientBase;
use Drupal\ai\Enum\VdbSimilarityMetrics;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ilas_site_assistant\Service\LocalVectorStore;
use Drupal\key\KeyRepositoryInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\QueryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Vector database kept in the site's own database.
 *
 * AI Search works through this plugin exactly as it does through an outside
 * vector database: it hands over the chunks to store and asks for the nearest
 * ones to a question. The work is done by LocalVectorStore.
 */
#[AiVdbProvider(
  id: 'ilas_local',
  label: new TranslatableMarkup('Site database (ILAS assistant)'),
)]
final class LocalVectorProvider extends AiVdbProviderClientBase {

  /**
   * Constructs the provider.
   */
  public function __construct(
    string $plugin_id,
    mixed $plugin_definition,
    ConfigFactoryInterface $config_factory,
    KeyRepositoryInterface $key_repository,
    EventDispatcherInterface $event_dispatcher,
    EntityFieldManagerInterface $entity_field_manager,
    MessengerInterface $messenger,
    private LocalVectorStore $store,
  ) {
    parent::__construct(
      $plugin_id,
      $plugin_definition,
      $config_factory,
      $key_repository,
      $event_dispatcher,
      $entity_field_manager,
      $messenger,
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): AiVdbProviderClientBase|static {
    return new self(
      $plugin_id,
      $plugin_definition,
      $container->get('config.factory'),
      $container->get('key.repository'),
      $container->get('event_dispatcher'),
      $container->get('entity_field.manager'),
      $container->get('messenger'),
      $container->get('ilas_site_assistant.local_vector_store'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getClient(): LocalVectorStore {
    return $this->store;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    // The store needs no settings of its own. AI Search only asks for a
    // config object that is not empty before it lets a server use a provider.
    return $this->configFactory->get('ilas_site_assistant.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function ping(): bool {
    try {
      return $this->store->isReady();
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isSetup(): bool {
    return $this->ping();
  }

  /**
   * {@inheritdoc}
   */
  public function getCollections(string $database = 'default'): array {
    // No collection is ever "taken": a server may be pointed at a collection
    // that already holds rows, as happens whenever config is imported.
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function createCollection(
    string $collection_name,
    int $dimension,
    VdbSimilarityMetrics $metric_type = VdbSimilarityMetrics::CosineSimilarity,
    string $database = 'default',
  ): void {
    // A collection exists as soon as it holds a row.
  }

  /**
   * {@inheritdoc}
   */
  public function dropCollection(
    string $collection_name,
    string $database = 'default',
  ): void {
    $this->store->deleteCollection($collection_name);
  }

  /**
   * {@inheritdoc}
   */
  public function insertIntoCollection(
    string $collection_name,
    array $data,
    string $database = 'default',
  ): void {
    $vector = is_array($data['vector'] ?? NULL) ? $data['vector'] : [];
    $metadata = $data;
    unset($metadata['vector']);
    $stored = $this->store->upsert(
      $collection_name,
      (string) ($data['drupal_long_id'] ?? ''),
      (string) ($data['drupal_entity_id'] ?? ''),
      $vector,
      $metadata,
    );
    if (!$stored) {
      $this->getLogger('ilas_site_assistant')->warning('A chunk of @item was not stored in @collection: its vector is empty or not numeric.', [
        '@item' => (string) ($data['drupal_entity_id'] ?? ''),
        '@collection' => $collection_name,
      ]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteFromCollection(
    string $collection_name,
    array $ids,
    string $database = 'default',
  ): void {
    $this->store->deleteIds($collection_name, $ids);
  }

  /**
   * {@inheritdoc}
   */
  public function getVdbIds(
    string $collection_name,
    array $drupalIds,
    string $database = 'default',
  ): array {
    return $this->store->idsOfEntities($collection_name, $drupalIds);
  }

  /**
   * {@inheritdoc}
   */
  public function prepareFilters(QueryInterface $query): mixed {
    $filter = $this->groupFilter($query->getIndex(), $query->getConditionGroup());
    return $filter['conditions'] === [] ? [] : $filter;
  }

  /**
   * Turns a condition group into a filter the store understands.
   */
  private function groupFilter(IndexInterface $index, ConditionGroupInterface $group): array {
    $conditions = [];
    foreach ($group->getConditions() as $condition) {
      if ($condition instanceof ConditionGroupInterface) {
        $nested = $this->groupFilter($index, $condition);
        if ($nested['conditions'] !== []) {
          $conditions[] = $nested;
        }
        continue;
      }
      // Only fields of the index are stored with a row. Conditions on
      // anything else, such as the item's language, are left to the caller,
      // as they were with Pinecone.
      if ($index->getField($condition->getField()) === NULL) {
        continue;
      }
      $conditions[] = [
        'field' => $condition->getField(),
        'operator' => (string) $condition->getOperator(),
        'value' => $condition->getValue(),
      ];
    }
    return [
      'conjunction' => strtoupper((string) $group->getConjunction()) === 'OR' ? 'OR' : 'AND',
      'conditions' => $conditions,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function querySearch(
    string $collection_name,
    array $output_fields,
    mixed $filters = [],
    int $limit = 10,
    int $offset = 0,
    string $database = 'default',
  ): array {
    // A search without a question vector has nothing to rank by.
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function vectorSearch(
    string $collection_name,
    array $vector_input,
    array $output_fields,
    QueryInterface $query,
    mixed $filters = [],
    int $limit = 10,
    int $offset = 0,
    string $database = 'default',
  ): array {
    if ($vector_input === []) {
      return [];
    }
    $rows = $this->store->search(
      $collection_name,
      $vector_input,
      is_array($filters) ? $filters : [],
      $limit,
      $offset,
    );
    $results = [];
    foreach ($rows as $row) {
      $results[] = $row['metadata'] + [
        'distance' => $row['score'],
        'id' => $row['id'],
      ];
    }
    return $results;
  }

  /**
   * {@inheritdoc}
   */
  public function viewIndexSettings(array $database_settings): array {
    $collection = (string) ($database_settings['collection'] ?? '');
    return [
      'stored' => [
        'label' => $this->t('Stored vectors'),
        'info' => $this->t('@count in the collection "@collection" of this site\'s database.', [
          '@count' => $collection === '' || !$this->ping() ? 0 : $this->store->count($collection),
          '@collection' => $collection,
        ]),
        'status' => $this->ping() ? 'success' : 'error',
      ],
    ];
  }

}
