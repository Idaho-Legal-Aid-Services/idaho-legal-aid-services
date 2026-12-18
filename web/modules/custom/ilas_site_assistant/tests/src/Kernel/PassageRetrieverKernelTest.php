<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\Core\Cache\MemoryBackend;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\PassageRetriever;
use Drupal\ilas_site_assistant\Service\RetrievalConfigurationService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\Group;

/**
 * Passage matches become results the rest of the assistant already understands.
 *
 * The vector index is stood in for by a list of matches; the passages, pages
 * and eligibility rules are real.
 */
#[Group('ilas_site_assistant')]
final class PassageRetrieverKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'text',
    'language',
    'path',
    'path_alias',
    'node',
    'entity_reference_revisions',
    'paragraphs',
    'ilas_site_assistant',
  ];

  /**
   * The page the passages come from.
   */
  private NodeInterface $page;

  /**
   * A short accordion item of the page.
   */
  private Paragraph $short;

  /**
   * A long accordion item of the page (three parts).
   */
  private Paragraph $long;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('assistant_passage');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter']);

    $this->createContentModel();
    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', ['enforce' => TRUE, 'host_bundles' => ['resource'], 'host_uuids' => []])
      ->set('vector_search', ['enabled' => TRUE, 'min_vector_score' => 0.9, 'score_normalization_factor' => 100])
      ->set('passage_retrieval', ['mode' => 'off', 'min_score' => 0.25])
      ->save();

    $this->short = $this->accordionItem('Getting your deposit back', '<p>The landlord has 21 days to return the deposit.</p>');
    $long_body = '';
    for ($i = 1; $i <= 6; $i++) {
      $long_body .= '<p>' . implode(' ', array_map(static fn (int $n): string => "p{$i}w{$n}", range(1, 150))) . '</p>';
    }
    $this->long = $this->accordionItem('Everything about deposits', $long_body);
    $section = Paragraph::create([
      'type' => 'accordion_section',
      'field_title' => 'Deposits',
      'field_accordion_items' => [$this->reference($this->short), $this->reference($this->long)],
    ]);
    $section->save();

    $page = Node::create([
      'type' => 'resource',
      'title' => 'Security deposits',
      'langcode' => 'en',
      'status' => NodeInterface::PUBLISHED,
      'field_main_content' => ['value' => '<p>What Idaho law says about security deposits when a tenancy ends.</p>', 'format' => 'plain_text'],
      'field_sections' => [$this->reference($section)],
    ]);
    $page->save();
    PathAlias::create(['path' => '/node/' . $page->id(), 'alias' => '/resources/security-deposits', 'langcode' => 'en'])->save();
    $page->save();
    $this->page = $page;
  }

  /**
   * A match is returned in the shape FAQ results have.
   */
  public function testMatchesBecomeFaqShapedResults(): void {
    $rows = $this->rows();
    $item_row = $rows["web:{$this->page->id()}:p{$this->short->id()}:0"];
    $page_row = $rows["web:{$this->page->id()}:f.field_main_content:0"];

    $items = $this->retriever()->items([$this->match($page_row, 0.61), $this->match($item_row, 0.82)], 5, 'en');

    $this->assertCount(2, $items);
    $item = $items[0];
    $this->assertSame('faq_' . $this->short->id(), $item['id'], 'An item passage keeps the id of its FAQ result.');
    $this->assertSame((int) $this->short->id(), $item['paragraph_id']);
    $this->assertSame((int) $item_row->id(), $item['passage_id']);
    $this->assertSame((int) $this->page->id(), $item['parent_id']);
    $this->assertSame('Getting your deposit back', $item['question']);
    $this->assertSame('Getting your deposit back', $item['title']);
    $this->assertSame('The landlord has 21 days to return the deposit.', $item['answer']);
    $this->assertSame($item['answer'], $item['passage']);
    $this->assertSame('Deposits > Getting your deposit back', $item['heading_path']);
    $this->assertSame('/resources/security-deposits#getting-your-deposit-back', $item['url']);
    $this->assertSame($item['url'], $item['source_url']);
    $this->assertSame('/resources/security-deposits', $item['parent_url']);
    $this->assertSame('Security deposits', $item['category']);
    $this->assertSame('vector', $item['source']);
    $this->assertSame(0.82, $item['vector_score']);
    $this->assertSame(82.0, $item['score']);
    $this->assertSame('passage_vector', $item['source_class']);
    $this->assertSame('search_api.index.assistant_passages_vector', $item['provenance']['provenance_label']);
    $this->assertSame((int) $this->page->getChangedTime(), $item['updated_at']);
    $this->assertArrayHasKey('freshness', $item);

    $own_text = $items[1];
    $this->assertSame('passage_' . $page_row->id(), $own_text['id'], "The page's own text has no FAQ id.");
    $this->assertNull($own_text['paragraph_id']);
    $this->assertSame('Security deposits', $own_text['question'], "The page's own text is headed by the page title.");
    $this->assertSame('/resources/security-deposits', $own_text['url']);
  }

  /**
   * Parts of one item share a link: the best one is kept. Weak matches go.
   */
  public function testBestMatchPerLinkAboveTheMinimumScore(): void {
    $rows = $this->rows();
    $nid = $this->page->id();
    $part0 = $rows["web:$nid:p{$this->long->id()}:0"];
    $part1 = $rows["web:$nid:p{$this->long->id()}:1"];
    $part2 = $rows["web:$nid:p{$this->long->id()}:2"];
    $short = $rows["web:$nid:p{$this->short->id()}:0"];
    $page_text = $rows["web:$nid:f.field_main_content:0"];

    $matches = [
      $this->match($part1, 0.55),
      $this->match($short, 0.70),
      $this->match($part2, 0.74),
      $this->match($part0, 0.40),
      // Below passage_retrieval.min_score; the FAQ index's own floor (0.9
      // here) plays no part.
      $this->match($page_text, 0.20),
    ];

    $items = $this->retriever()->items($matches, 5, 'en');

    $this->assertSame(
      ['/resources/security-deposits#everything-about-deposits', '/resources/security-deposits#getting-your-deposit-back'],
      array_column($items, 'url'),
      'One result per link, best first; the weak match is gone.',
    );
    $this->assertSame(0.74, $items[0]['vector_score']);
    $this->assertStringStartsWith('p5w1 ', $items[0]['answer'], 'The best-matching part of the long item is the one quoted.');

    $this->assertCount(1, $this->retriever()->items($matches, 1, 'en'), 'The limit counts results, not matches.');
    $this->assertSame([], $this->retriever()->items($matches, 5, 'es'), 'Only passages in the language of the request.');
  }

  /**
   * A row that outlived its page's eligibility is never served.
   */
  public function testRowsOfPagesThatStoppedQualifyingAreDropped(): void {
    // Stop the store from following the page, as after a failed sync.
    $this->config('ilas_site_assistant.settings')->set('passage_store.enabled', FALSE)->save();
    $rows = $this->rows();
    $row = $rows["web:{$this->page->id()}:p{$this->short->id()}:0"];

    $this->page->setUnpublished()->save();
    $this->assertCount(5, $this->rows(), 'The rows are still there.');
    $this->assertSame([], $this->retriever()->items([$this->match($row, 0.9)], 5, 'en'), 'An unpublished page is not served.');

    $this->page->setPublished()->save();
    $this->assertCount(1, $this->retriever()->items([$this->match($row, 0.9)], 5, 'en'));

    $this->config('ilas_site_assistant.settings')->set('retrieval_eligibility.host_bundles', ['legal_content'])->save();
    $this->assertSame([], $this->retriever()->items([$this->match($row, 0.9)], 5, 'en'), 'A page taken off the list of sources is not served.');
  }

  /**
   * Off by default; "on" also needs vector search.
   */
  public function testSwitch(): void {
    $retriever = $this->retriever();
    $this->assertSame(PassageRetriever::MODE_OFF, $retriever->mode());
    $this->assertFalse($retriever->isEnabled());

    $this->config('ilas_site_assistant.settings')->set('passage_retrieval.mode', 'on')->save();
    $this->assertTrue($this->retriever()->isEnabled());

    $this->config('ilas_site_assistant.settings')->set('vector_search.enabled', FALSE)->save();
    $this->assertFalse($this->retriever()->isEnabled(), 'No passage retrieval without vector search.');

    $this->config('ilas_site_assistant.settings')->set('vector_search.enabled', TRUE)->set('passage_retrieval.mode', 'sometimes')->save();
    $this->assertSame(PassageRetriever::MODE_OFF, $this->retriever()->mode(), 'An unknown mode is off.');
  }

  /**
   * Without a configured index the search reports itself degraded, then waits.
   */
  public function testSearchWithoutAnIndexIsDegradedThenBacksOff(): void {
    $retriever = $this->retriever();

    $first = $retriever->search('deposit', 3, 'en');
    $this->assertSame('degraded', $first['status']);
    $this->assertSame('index_id_unconfigured', $first['reason']);
    $this->assertSame([], $first['items']);
    $this->assertFalse($first['cacheable']);

    $second = $retriever->search('deposit', 3, 'en');
    $this->assertSame('backoff', $second['status']);
    $this->assertFalse($second['attempted']);
  }

  /**
   * With the switch on, FAQ search returns the passages and asks nothing else.
   */
  public function testFaqSearchAnswersFromPassagesWhenSwitchedOn(): void {
    $rows = $this->rows();
    $passage_items = $this->retriever()->items([$this->match($rows["web:{$this->page->id()}:p{$this->short->id()}:0"], 0.82)], 5, 'en');
    $outcome = [
      'attempted' => TRUE,
      'status' => 'healthy',
      'reason' => 'results_available',
      'elapsed_ms' => 12,
      'cacheable' => TRUE,
      'items' => $passage_items,
      'vector_index_id' => 'assistant_passages_vector',
      'topk_requested' => 15,
    ];
    $lexical = new PassageRetrieverTestLexicalIndex();

    $faq = $this->faqIndex($this->stubRetriever('on', $outcome), $lexical);
    $results = $faq->search('deposit', 5);

    $this->assertSame($passage_items, $results);
    $this->assertSame(0, $lexical->queries, 'Keyword search was not needed.');
    $telemetry = $faq->drainRetrievalTelemetry();
    $this->assertSame('passage_vector', $telemetry[0]['path']);
    $this->assertSame(['passage_vector'], $telemetry[0]['source_classes']);
    $this->assertSame('healthy', $telemetry[0]['vector_status']);
    $this->assertSame('assistant_passages_vector', $telemetry[0]['vector_index_id']);
    $this->assertSame(1, $telemetry[0]['vector_result_count']);
  }

  /**
   * FAQ search falls back to its earlier path whenever passages cannot answer.
   */
  public function testFaqSearchFallsBackToTheEarlierPath(): void {
    $healthy = ['attempted' => TRUE, 'status' => 'healthy', 'reason' => 'results_available', 'elapsed_ms' => 5, 'cacheable' => TRUE, 'items' => [['id' => 'faq_1', 'url' => '/x', 'source_class' => 'passage_vector']], 'vector_index_id' => 'x', 'topk_requested' => 15];
    $cases = [
      'passage search degraded' => ['on', ['status' => 'degraded', 'reason' => 'http_transport', 'items' => []] + $healthy, NULL, TRUE],
      'passage search in backoff' => ['on', ['status' => 'backoff', 'reason' => 'backoff_active', 'items' => []] + $healthy, NULL, TRUE],
      'no passage above the minimum score' => ['on', ['status' => 'healthy_empty', 'reason' => 'no_results_above_threshold', 'items' => []] + $healthy, NULL, TRUE],
      'switched off' => ['off', $healthy, NULL, TRUE],
      'one paragraph type asked for' => ['on', $healthy, 'faq_item', TRUE],
      'vector search off' => ['on', $healthy, NULL, FALSE],
    ];

    foreach ($cases as $name => [$mode, $outcome, $type, $vector_enabled]) {
      $this->config('ilas_site_assistant.settings')->set('vector_search.enabled', $vector_enabled)->save();
      $lexical = new PassageRetrieverTestLexicalIndex();
      $faq = $this->faqIndex($this->stubRetriever($mode, $outcome), $lexical);

      $results = $faq->search('deposit', 5, $type);

      $this->assertSame([], $results, $name . ': the passage list is not used.');
      $this->assertSame(1, $lexical->queries, $name . ': keyword search ran as before.');
    }
  }

  /**
   * While vector search is down, keyword search also accepts any content word.
   */
  public function testKeywordSearchIsWidenedOnlyWhileVectorSearchIsDown(): void {
    $down = ['attempted' => TRUE, 'status' => 'degraded', 'reason' => 'http_transport', 'elapsed_ms' => NULL, 'cacheable' => FALSE, 'items' => []];
    $question = 'Can my landlord keep my security deposit?';
    // Search results carry the stored paragraphs, which know their page.
    $this->short = $this->reload($this->short);
    $this->long = $this->reload($this->long);

    // Vector search degraded: the strict search found nothing, the wider one
    // finds the item.
    $lexical = new PassageRetrieverTestLexicalIndex();
    $lexical->wideHits = [$this->short];
    $faq = $this->faqIndex($this->stubRetriever('off', []), $lexical);
    $faq->vectorOutcome = $down;

    $results = $faq->search($question, 3);

    $this->assertSame(['/resources/security-deposits#getting-your-deposit-back'], array_column($results, 'url'));
    $this->assertSame('faq_lexical', $results[0]['source_class']);
    $this->assertSame(
      [['AND', $question], ['OR', 'landlord keep security deposit']],
      $lexical->log,
      'The typed question is searched as typed first; the wider query holds its content words.',
    );

    // In backoff it is the same.
    $lexical = new PassageRetrieverTestLexicalIndex();
    $lexical->wideHits = [$this->short];
    $faq = $this->faqIndex($this->stubRetriever('off', []), $lexical);
    $faq->vectorOutcome = ['status' => 'backoff', 'reason' => 'backoff_active'] + $down;
    $this->assertCount(1, $faq->search($question, 3));

    // Vector search answered (here: nothing relevant): no wider search.
    $lexical = new PassageRetrieverTestLexicalIndex();
    $lexical->wideHits = [$this->short];
    $faq = $this->faqIndex($this->stubRetriever('off', []), $lexical);
    $this->assertSame([], $faq->search($question, 3));
    $this->assertSame([['AND', $question]], $lexical->log);

    // One content word: the wider search would be the same search.
    $lexical = new PassageRetrieverTestLexicalIndex();
    $lexical->wideHits = [$this->short];
    $faq = $this->faqIndex($this->stubRetriever('off', []), $lexical);
    $faq->vectorOutcome = $down;
    $this->assertSame([], $faq->search('What about my deposit?', 3));
    $this->assertSame([['AND', 'What about my deposit?']], $lexical->log);

    // Strict matches stay first; wider matches fill the list behind them.
    $lexical = new PassageRetrieverTestLexicalIndex();
    $lexical->strictHits = [$this->long];
    $lexical->wideHits = [$this->long, $this->short];
    $faq = $this->faqIndex($this->stubRetriever('off', []), $lexical);
    $faq->vectorOutcome = $down;
    $this->assertSame(
      ['/resources/security-deposits#everything-about-deposits', '/resources/security-deposits#getting-your-deposit-back'],
      array_column($faq->search($question, 3), 'url'),
    );
  }

  /**
   * Builds a retriever whose item building can be called directly.
   */
  private function retriever(): PassageRetrieverTestDouble {
    return new PassageRetrieverTestDouble(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      new MemoryBackend($this->container->get('datetime.time')),
      new RetrievalConfigurationService($this->container->get('config.factory'), $this->container->get('entity_type.manager')),
      $this->container->get('ilas_site_assistant.source_eligibility'),
      $this->container->get('logger.channel.ilas_site_assistant'),
      $this->container->get('ilas_site_assistant.source_governance'),
    );
  }

  /**
   * Builds a stand-in retriever with a fixed mode and outcome.
   */
  private function stubRetriever(string $mode, array $outcome): PassageRetriever {
    $stub = $this->createStub(PassageRetriever::class);
    $stub->method('mode')->willReturn($mode);
    $stub->method('search')->willReturn($outcome);
    return $stub;
  }

  /**
   * Builds the FAQ search around a stand-in keyword index.
   */
  private function faqIndex(PassageRetriever $retriever, PassageRetrieverTestLexicalIndex $lexical): PassageRetrieverTestFaqIndex {
    return new PassageRetrieverTestFaqIndex(
      $this->container->get('entity_type.manager'),
      new MemoryBackend($this->container->get('datetime.time')),
      $this->container->get('config.factory'),
      $this->container->get('language_manager'),
      new RetrievalConfigurationService($this->container->get('config.factory'), $this->container->get('entity_type.manager')),
      NULL,
      $this->container->get('ilas_site_assistant.source_governance'),
      $this->container->get('ilas_site_assistant.source_eligibility'),
      $retriever,
      $lexical,
    );
  }

  /**
   * Loads the page's passages, keyed by passage key.
   *
   * @return array<string, \Drupal\ilas_site_assistant\Entity\AssistantPassage>
   *   The rows.
   */
  private function rows(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('assistant_passage');
    $storage->resetCache();
    $rows = [];
    foreach ($storage->loadByProperties(['host_nid' => $this->page->id()]) as $row) {
      if ($row instanceof AssistantPassage) {
        $rows[$row->getPassageKey()] = $row;
      }
    }
    return $rows;
  }

  /**
   * Wraps a passage as the match a vector index would return.
   */
  private function match(AssistantPassage $passage, float $score): PassageRetrieverTestMatch {
    return new PassageRetrieverTestMatch($passage, $score);
  }

  /**
   * Loads a paragraph as a search result would carry it.
   */
  private function reload(Paragraph $paragraph): Paragraph {
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $loaded = $storage->load($paragraph->id());
    $this->assertInstanceOf(Paragraph::class, $loaded);
    return $loaded;
  }

  /**
   * Creates an accordion item.
   */
  private function accordionItem(string $title, string $body): Paragraph {
    $item = Paragraph::create([
      'type' => 'accordion_item',
      'langcode' => 'en',
      'field_accordion_title' => $title,
      'field_accordion_body' => ['value' => $body, 'format' => 'plain_text'],
    ]);
    $item->save();
    return $item;
  }

  /**
   * Builds a revision reference value.
   *
   * @return array{target_id: int|string|null, target_revision_id: int|string|null}
   *   The field value.
   */
  private function reference(Paragraph $paragraph): array {
    return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
  }

  /**
   * Creates the page type, paragraph types and fields used here.
   */
  private function createContentModel(): void {
    NodeType::create(['type' => 'resource', 'name' => 'Resource'])->save();
    foreach (['accordion_section', 'accordion_item'] as $type) {
      ParagraphsType::create(['id' => $type, 'label' => $type])->save();
    }
    $paragraphs = ['target_type' => 'paragraph'];
    $fields = [
      ['node', 'field_main_content', 'text_long', [], 1, 'resource'],
      ['node', 'field_sections', 'entity_reference_revisions', $paragraphs, -1, 'resource'],
      ['paragraph', 'field_title', 'string', [], 1, 'accordion_section'],
      ['paragraph', 'field_accordion_items', 'entity_reference_revisions', $paragraphs, -1, 'accordion_section'],
      ['paragraph', 'field_accordion_title', 'string', [], 1, 'accordion_item'],
      ['paragraph', 'field_accordion_body', 'text_long', [], 1, 'accordion_item'],
    ];
    foreach ($fields as [$entity_type, $field_name, $type, $settings, $cardinality, $bundle]) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => $type,
        'settings' => $settings,
        'cardinality' => $cardinality,
      ])->save();
      FieldConfig::create(['entity_type' => $entity_type, 'bundle' => $bundle, 'field_name' => $field_name, 'label' => $field_name])->save();
    }
  }

}

/**
 * Exposes the retriever's item building to the test.
 */
final class PassageRetrieverTestDouble extends PassageRetriever {

  /**
   * Builds result items from matches, as search() does after its query.
   *
   * @param array<int, \Drupal\Tests\ilas_site_assistant\Kernel\PassageRetrieverTestMatch> $matches
   *   Matches as the vector index would return them.
   * @param int $limit
   *   How many results to return.
   * @param string $langcode
   *   Language of the request.
   *
   * @return array<int, array<string, mixed>>
   *   Result items.
   */
  public function items(array $matches, int $limit, string $langcode): array {
    $this->hosts = [];
    return $this->buildItems($matches, $limit, $langcode);
  }

}

/**
 * One match of the vector index: a passage and its similarity score.
 */
final class PassageRetrieverTestMatch {

  /**
   * Constructs a match.
   */
  public function __construct(
    private readonly AssistantPassage $passage,
    private readonly float $score,
  ) {}

  /**
   * Returns the similarity score.
   */
  public function getScore(): float {
    return $this->score;
  }

  /**
   * Returns the wrapped passage the way a Search API item does.
   */
  public function getOriginalObject(): object {
    return new class($this->passage) {

      public function __construct(private readonly AssistantPassage $passage) {}

      /**
       * Returns the passage.
       */
      public function getValue(): AssistantPassage {
        return $this->passage;
      }

    };
  }

}

/**
 * FAQ search with a stand-in keyword index and no vector supplement.
 */
final class PassageRetrieverTestFaqIndex extends FaqIndex {

  /**
   * What the vector supplement reports; NULL means "nothing relevant found".
   *
   * @var array<string, mixed>|null
   */
  public ?array $vectorOutcome = NULL;

  /**
   * Constructs the double; the last argument is the keyword index.
   */
  public function __construct(...$args) {
    $index = array_pop($args);
    parent::__construct(...$args);
    $this->index = $index;
  }

  /**
   * {@inheritdoc}
   */
  protected function buildQueryCacheKey(string $query, int $limit, ?string $type): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function getFaqDependencySnapshot(): array {
    return [
      'dependency_key' => 'faq_index',
      'classification' => 'required',
      'active' => TRUE,
      'status' => 'healthy',
      'failure_code' => NULL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function searchVector(string $query, int $limit, ?string $type = NULL): array {
    return $this->vectorOutcome ?? $this->buildVectorOutcome(TRUE, 'healthy_empty', 'no_results_above_threshold');
  }

}

/**
 * Keyword index double: returns the paragraphs it is given and logs queries.
 */
final class PassageRetrieverTestLexicalIndex {

  /**
   * Number of keyword queries run.
   */
  public int $queries = 0;

  /**
   * Conjunction and keys of each query run.
   *
   * @var array<int, array{string, string}>
   */
  public array $log = [];

  /**
   * Paragraphs found when every word must match.
   *
   * @var \Drupal\paragraphs\Entity\Paragraph[]
   */
  public array $strictHits = [];

  /**
   * Paragraphs found when any word may match.
   *
   * @var \Drupal\paragraphs\Entity\Paragraph[]
   */
  public array $wideHits = [];

  /**
   * The index is enabled.
   */
  public function status(): bool {
    return TRUE;
  }

  /**
   * Returns a new query.
   */
  public function query(): PassageRetrieverTestLexicalQuery {
    return new PassageRetrieverTestLexicalQuery($this);
  }

}

/**
 * Query of the keyword index double.
 */
final class PassageRetrieverTestLexicalQuery {

  /**
   * How the words are combined: "AND" unless changed.
   */
  public string $conjunction = 'AND';

  /**
   * The search keys.
   */
  private string $keys = '';

  /**
   * Constructs the query.
   */
  public function __construct(private readonly PassageRetrieverTestLexicalIndex $index) {}

  /**
   * Returns the parse mode, which carries the conjunction.
   */
  public function getParseMode(): object {
    return new class($this) {

      public function __construct(private readonly PassageRetrieverTestLexicalQuery $query) {}

      /**
       * Sets how the words are combined.
       */
      public function setConjunction(string $conjunction): void {
        $this->query->conjunction = $conjunction;
      }

    };
  }

  /**
   * Sets the search keys.
   */
  public function keys(string $keys): self {
    $this->keys = $keys;
    return $this;
  }

  /**
   * Accepts and ignores a range.
   */
  public function range(int $start, int $length): self {
    return $this;
  }

  /**
   * Accepts and ignores a condition.
   */
  public function addCondition(string $field, mixed $value): self {
    return $this;
  }

  /**
   * Logs the query and returns the hits for its matching rule.
   */
  public function execute(): object {
    $this->index->queries++;
    $this->index->log[] = [$this->conjunction, $this->keys];
    $hits = $this->conjunction === 'OR' ? $this->index->wideHits : $this->index->strictHits;

    return new class($hits) {

      public function __construct(private readonly array $hits) {}

      /**
       * Returns the hits as result items.
       *
       * @return array<int, object>
       *   Result items.
       */
      public function getResultItems(): array {
        return array_map(static fn (Paragraph $paragraph): object => new class($paragraph) {

          public function __construct(private readonly Paragraph $paragraph) {}

          /**
           * Returns the wrapped paragraph the way a Search API item does.
           */
          public function getOriginalObject(): object {
            return new class($this->paragraph) {

              public function __construct(private readonly Paragraph $paragraph) {}

              /**
               * Returns the paragraph.
               */
              public function getValue(): Paragraph {
                return $this->paragraph;
              }

            };
          }

        }, $this->hits);
      }

    };
  }

}
