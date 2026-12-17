<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Kernel;

use Drupal\ilas_site_assistant\Entity\AssistantPassage;
use Drupal\ilas_site_assistant\Service\PassageRetriever;
use Drupal\ilas_site_assistant\Service\PdfGuideFinder;
use Drupal\ilas_site_assistant\Service\PdfSignOff;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\MediaInterface;
use Drupal\Tests\ilas_site_assistant\Traits\PdfPassageTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which PDFs are offered next to an answer.
 *
 * The documents, sign-offs, pages and passages are real; only the vector
 * search is replaced, by a list of passages with the scores the test gives
 * them. The numbers are the approved ones: at least 0.45, and no more than
 * 0.04 below the best page text.
 */
#[Group('ilas_site_assistant')]
final class PdfGuideFinderKernelTest extends KernelTestBase {

  use PdfPassageTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'file',
    'image',
    'text',
    'options',
    'datetime',
    'language',
    'path',
    'path_alias',
    'node',
    'media',
    'entity_reference_revisions',
    'paragraphs',
    'ilas_site_assistant',
  ];

  /**
   * Scores the stand-in search gives passages, keyed by passage id.
   *
   * @var array<int, float>
   */
  private array $scores = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'file', 'node', 'media', 'paragraph', 'path_alias', 'assistant_passage'] as $entity_type) {
      $this->installEntitySchema($entity_type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'system', 'image', 'file', 'media']);
    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->container->get('language_manager')->reset();
    $this->createContentModel();
    $this->config('ilas_site_assistant.settings')
      ->set('retrieval_eligibility', ['enforce' => TRUE, 'host_bundles' => ['resource'], 'host_uuids' => []])
      ->set('vector_search.enabled', TRUE)
      ->set('passage_retrieval.mode', 'on')
      ->set('pdf_passages', [
        'mode' => 'on',
        'extract_server' => 'pantheon_search',
        'min_score' => 0.45,
        'margin' => 0.04,
        'max_offers' => 2,
      ])
      ->save();
    $this->container->set('ilas_site_assistant.pdf_text_extractor', $this->fakePdfReader());
  }

  /**
   * A PDF is offered with its title, its page and a link to the page.
   */
  public function testOfferNamesThePdfItsPageAndYear(): void {
    $guide = $this->guide('custody-basics-guide.pdf');
    $this->score($guide, 'p4', 0.58);
    $this->score($guide, 'p2', 0.50);

    $offers = $this->finder()->find('how does custody work', 'en', 0.60);

    $this->assertCount(1, $offers, 'One passage per PDF: the best one.');
    $offer = $offers[0];
    $this->assertSame('Custody Basics Guide', $offer['title']);
    $this->assertSame('Custody Basics Guide (PDF, page 4)', $offer['label']);
    $this->assertSame(4, $offer['page']);
    $this->assertArrayNotHasKey('year', $offer);
    $this->assertSame('PDF', $offer['format']);
    $this->assertStringEndsWith('/custody-basics-guide.pdf#page=4', $offer['url']);
    $this->assertSame(PdfGuideFinder::SOURCE_CLASS, $offer['source_class']);
    $this->assertArrayNotHasKey('text', $offer, 'The text of the PDF is never part of the reply.');
    $this->assertStringNotContainsString('parenting plan', json_encode($offer));
  }

  /**
   * At least 0.45, and no more than 0.04 below the best page text.
   */
  public function testTheTwoNumbers(): void {
    $guide = $this->guide('custody-basics-guide.pdf');
    $cases = [
      // PDF score, best page-text score, offered.
      [0.44, 0.00, FALSE],
      [0.45, 0.00, TRUE],
      [0.45, 0.49, TRUE],
      [0.45, 0.50, FALSE],
      [0.56, 0.60, TRUE],
      [0.55, 0.60, FALSE],
      [0.70, 0.60, TRUE],
      [0.30, 0.20, FALSE],
    ];
    foreach ($cases as [$pdf_score, $page_text_score, $offered]) {
      $this->scores = [];
      $this->score($guide, 'p2', $pdf_score);
      $this->assertCount(
        $offered ? 1 : 0,
        $this->finder()->find('custody', 'en', $page_text_score),
        sprintf('PDF %.2f against page text %.2f', $pdf_score, $page_text_score),
      );
    }
  }

  /**
   * Two PDFs at most, best first.
   */
  public function testTwoPdfsAtMostBestFirst(): void {
    $scores = ['guide-a.pdf' => 0.52, 'guide-b.pdf' => 0.61, 'guide-c.pdf' => 0.57];
    foreach ($scores as $name => $score) {
      $this->score($this->guide($name), 'p2', $score);
    }

    $offers = $this->finder()->find('custody', 'en', 0.55);

    $this->assertSame(['Guide B', 'Guide C'], array_column($offers, 'title'));
  }

  /**
   * A question is offered PDFs in its own language only.
   */
  public function testOnlyPdfsInTheLanguageOfTheQuestion(): void {
    $english = $this->guide('tenant-guide.pdf');
    $spanish = $this->guide('guia-para-inquilinos.pdf', [PdfSignOff::FIELD_LANGUAGE => 'es']);
    $this->score($english, 'p2', 0.60);
    $this->score($spanish, 'p2', 0.62);

    $this->assertSame(['Tenant Guide'], array_column($this->finder()->find('repairs', 'en', 0.5), 'title'));
    $this->assertSame(['Guia Para Inquilinos'], array_column($this->finder()->find('reparaciones', 'es', 0.5), 'title'));
  }

  /**
   * The sign-off and the page are checked when the PDF is offered.
   *
   * The stored passages are still there in each case (cron has not run): a
   * PDF must drop out of replies the moment it stops qualifying.
   */
  public function testSignOffAndPageAreCheckedWhenOffering(): void {
    $withdrawn = $this->guide('withdrawn.pdf');
    $lapsed = $this->guide('lapsed.pdf');
    $replaced = $this->guide('replaced.pdf');
    $unpublished = $this->guide('unpublished.pdf');
    $page_gone = $this->guide('page-gone.pdf', [], 'Leaving page');
    $deleted = $this->guide('deleted.pdf');
    $untitled = $this->guide('untitled.pdf');
    $kept = $this->guide('kept.pdf');
    foreach ([$withdrawn, $lapsed, $replaced, $unpublished, $page_gone, $deleted, $untitled, $kept] as $media) {
      $this->score($media, 'p2', 0.60);
    }
    $this->assertCount(2, $this->finder()->find('custody', 'en', 0.5), 'All eight qualify to begin with.');
    $this->config('ilas_site_assistant.settings')->set('pdf_passages.max_offers', 10)->save();
    $this->assertCount(8, $this->finder()->find('custody', 'en', 0.5));

    $withdrawn->set(PdfSignOff::FIELD_USE, PdfSignOff::USE_LINK)->save();
    $lapsed->set(PdfSignOff::FIELD_SIGNED_OFF, '2024-01-15')->save();
    $replaced->set(PdfSignOff::FIELD_FILE, $this->file('replaced-new.pdf'))
      ->set(PdfSignOff::FIELD_SIGNED_OFF, gmdate('Y-m-d'))
      ->save();
    $unpublished->setUnpublished()->save();
    $hosts = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['title' => 'Leaving page']);
    reset($hosts)->setUnpublished()->save();
    $deleted->delete();
    $untitled->setName('untitled.pdf')->save();
    $this->assertSame(8, $this->countPdfDocumentsWithRows(), 'The stored passages are untouched.');

    $offers = $this->finder()->find('custody', 'en', 0.5);

    $this->assertSame(['Kept Guide'], array_column($offers, 'title'));
  }

  /**
   * Switched off, or without passage search, nothing is offered.
   */
  public function testSwitches(): void {
    $this->score($this->guide('custody-basics-guide.pdf'), 'p2', 0.80);
    $this->assertCount(1, $this->finder()->find('custody', 'en', 0.5));
    $this->assertSame([], $this->finder()->find('   ', 'en', 0.5), 'No question, no search.');

    foreach (['pdf_passages.mode' => 'off', 'passage_retrieval.mode' => 'off', 'vector_search.enabled' => FALSE] as $key => $value) {
      $settings = $this->config('ilas_site_assistant.settings');
      $before = $settings->get($key);
      $settings->set($key, $value)->save();
      $this->assertFalse($this->finder()->isEnabled(), $key);
      $this->assertSame([], $this->finder()->find('custody', 'en', 0.5), $key);
      $this->config('ilas_site_assistant.settings')->set($key, $before)->save();
    }
    $this->assertTrue($this->finder()->isEnabled());
  }

  /**
   * A failing search costs the offer, never the reply.
   */
  public function testSearchFailureGivesNoOffer(): void {
    $this->score($this->guide('custody-basics-guide.pdf'), 'p2', 0.80);
    $finder = $this->finder();
    $finder->failure = new \RuntimeException('Pinecone is down');

    $this->assertSame([], $finder->find('custody', 'en', 0.5));
  }

  /**
   * Page text in the index is never offered as a guide.
   */
  public function testPageTextIsNeverOfferedAsGuide(): void {
    $this->guide('custody-basics-guide.pdf');
    $storage = $this->container->get('entity_type.manager')->getStorage('assistant_passage');
    $web = $storage->loadByProperties(['kind' => AssistantPassage::KIND_WEB]);
    $this->assertNotEmpty($web);
    foreach ($web as $row) {
      $this->scores[(int) $row->id()] = 0.90;
    }

    $this->assertSame([], $this->finder()->find('custody', 'en', 0.5));
  }

  /**
   * Creates a signed-off guide on an approved page and builds its passages.
   */
  private function guide(string $name, array $fields = [], string $page_title = ''): MediaInterface {
    $media = $this->document($name, $fields);
    $this->pageWith($page_title !== '' ? $page_title : 'Page for ' . $name, [$media]);
    $this->container->get('ilas_site_assistant.pdf_passage_builder')->syncAll((int) $media->id());

    return $media;
  }

  /**
   * Gives a document's passages on one page a score in the stand-in search.
   */
  private function score(MediaInterface $media, string $locator, float $score): void {
    $rows = $this->container->get('entity_type.manager')->getStorage('assistant_passage')->loadByProperties([
      'kind' => AssistantPassage::KIND_PDF,
      'source_id' => (int) $media->id(),
      'locator' => $locator,
    ]);
    $this->assertNotEmpty($rows, $media->label() . ' ' . $locator);
    $this->scores[(int) reset($rows)->id()] = $score;
  }

  /**
   * Counts the documents that have PDF passages.
   */
  private function countPdfDocumentsWithRows(): int {
    $groups = $this->container->get('entity_type.manager')->getStorage('assistant_passage')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('kind', AssistantPassage::KIND_PDF)
      ->groupBy('source_id')
      ->execute();

    return count($groups);
  }

  /**
   * Builds the finder with the stand-in search.
   */
  private function finder(): PdfGuideFinderTestDouble {
    // A new request: nothing a previous lookup remembered is carried over.
    $this->container->get('entity_type.manager')->getStorage('media')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $retriever = new PassageRetriever(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      $this->container->get('cache.default'),
      $this->container->get('ilas_site_assistant.retrieval_configuration'),
      $this->container->get('ilas_site_assistant.source_eligibility'),
      $this->container->get('logger.channel.ilas_site_assistant'),
      $this->container->get('ilas_site_assistant.source_governance'),
    );
    $finder = new PdfGuideFinderTestDouble(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      $this->container->get('ilas_site_assistant.retrieval_configuration'),
      $retriever,
      $this->container->get('ilas_site_assistant.question_vector'),
      $this->container->get('ilas_site_assistant.source_governance'),
      $this->container->get('datetime.time'),
      $this->container->get('logger.channel.ilas_site_assistant'),
    );
    $finder->scores = $this->scores;

    return $finder;
  }

}

/**
 * The finder with the vector search replaced by scored passages.
 */
final class PdfGuideFinderTestDouble extends PdfGuideFinder {

  /**
   * Scores keyed by passage id.
   *
   * @var array<int, float>
   */
  public array $scores = [];

  /**
   * Thrown by the search when set.
   */
  public ?\Throwable $failure = NULL;

  /**
   * {@inheritdoc}
   */
  protected function matches(string $question): iterable {
    if ($this->failure !== NULL) {
      throw $this->failure;
    }
    arsort($this->scores);
    $storage = $this->entityTypeManager->getStorage('assistant_passage');
    $storage->resetCache();
    $matches = [];
    foreach ($this->scores as $id => $score) {
      $passage = $storage->load($id);
      if ($passage instanceof AssistantPassage) {
        $matches[] = new PdfGuideFinderTestMatch($passage, $score);
      }
    }

    return $matches;
  }

}

/**
 * One match of the stand-in search, shaped like a Search API result item.
 */
final class PdfGuideFinderTestMatch {

  public function __construct(
    private readonly AssistantPassage $passage,
    private readonly float $score,
  ) {}

  /**
   * Returns the similarity.
   */
  public function getScore(): float {
    return $this->score;
  }

  /**
   * Returns the wrapper Search API puts around the entity.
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
