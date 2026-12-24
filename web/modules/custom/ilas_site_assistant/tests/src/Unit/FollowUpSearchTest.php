<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\FollowUpSearch;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\VoyageReranker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tests the search for messages that depend on the conversation.
 */
#[CoversClass(FollowUpSearch::class)]
#[Group('ilas_site_assistant')]
final class FollowUpSearchTest extends TestCase {

  /**
   * The search score decides what is shown, the reranker only the order.
   */
  public function testTheSearchScoreDecidesAndTheRerankerOrders(): void {
    $reranker = $this->createStub(VoyageReranker::class);
    $reranker->method('rerank')->willReturnCallback(static fn(string $query, array $items): array => [
      'items' => array_map(static fn(array $item): array => ['voyage_score' => 0.9] + $item, array_reverse($items)),
      'meta' => ['applied' => TRUE],
    ]);
    $search = $this->search([], [$this->page('Evictions', '/evictions', 56), $this->page('Forms', '/forms', 34), $this->page('Pensions', '/pensions', 33.9)], $reranker);

    $found = $search->search('eviction how long do I have', 6);

    $this->assertSame(['/forms', '/evictions'], array_column($found['items'], 'url'));
    $this->assertSame(['applied' => TRUE], $found['rerank_meta']);
  }

  /**
   * The scores the hosted sites give for a short follow-up.
   *
   * Asked as "what does plaintiff mean", then "and defendant".
   */
  public function testAShortFollowUpFindsItsPages(): void {
    $found = $this->search([], [
      $this->page('Preparing for Trial - Plaintiff', '/plaintiff', 40.7),
      $this->page('Responding to a Lawsuit - Defendant', '/defendant', 36.8),
      $this->page('Housing Guide', '/housing', 25.4),
    ])->search('what does plaintiff mean and defendant');

    $this->assertSame(['/plaintiff', '/defendant'], array_column($found['items'], 'url'));
    $this->assertNull($found['rerank_meta']);
  }

  /**
   * A match by words alone does not carry a follow-up.
   */
  public function testAMatchByWordsAloneIsNotEnough(): void {
    $by_words = ['source_class' => 'resource_lexical'] + $this->page('Custody', '/custody', 35);

    $this->assertSame([], $this->search([], [$by_words])->search('custody')['items']);
  }

  /**
   * One page is not worth a reranker call, which needs two to compare.
   */
  public function testDoesNotRerankASinglePage(): void {
    $reranker = $this->createMock(VoyageReranker::class);
    $reranker->expects($this->never())->method('rerank');

    $found = $this->search([], [$this->page('Debt', '/debt', 60)], $reranker)->search('debt');

    $this->assertCount(1, $found['items']);
  }

  /**
   * Shown pages and duplicates are left out, and the limit is kept.
   */
  public function testLeavesOutShownPagesAndDuplicates(): void {
    $search = $this->search(
      [$this->faq('One', '/one', 90), $this->faq('Two', '/two', 90), $this->faq('No link', '', 90)],
      [$this->page('Two again', '/two', 90), $this->page('Three', '/three', 90), $this->page('Four', '/four', 90)],
    );

    $this->assertSame(['/two', '/three'], array_column($search->search('housing', 2, ['/one' => TRUE])['items'], 'url'));
  }

  /**
   * An FAQ entry gets the title and description a resource list draws.
   */
  public function testGivesFaqEntriesATitleAndDescription(): void {
    $item = $this->search([['answer' => '<p>First&nbsp;line.</p> ' . str_repeat('More text. ', 40)] + $this->faq('What is a plaintiff?', '/faq#p', 90)], [])
      ->search('plaintiff')['items'][0];

    $this->assertSame('What is a plaintiff?', $item['title']);
    $this->assertStringStartsWith('First line. More text.', $item['description']);
    $this->assertStringEndsWith('…', $item['description']);
    $this->assertLessThanOrEqual(161, mb_strlen($item['description']));
  }

  /**
   * A switched-off source is not searched.
   */
  public function testSearchesOnlySourcesThatAreOn(): void {
    $search = $this->search([$this->faq('FAQ', '/faq', 90)], [$this->page('Page', '/page', 90)], NULL, ['enable_faq' => FALSE]);

    $this->assertSame(['/page'], array_column($search->search('eviction')['items'], 'url'));
  }

  /**
   * A failed search is an empty one: the caller then offers next steps.
   */
  public function testAFailedSearchFindsNothing(): void {
    $faq = $this->createStub(FaqIndex::class);
    $faq->method('search')->willThrowException(new \RuntimeException('index down'));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');

    $search = new FollowUpSearch($this->config([]), $faq, $this->createStub(ResourceFinder::class), $logger);

    $this->assertSame(['items' => [], 'rerank_meta' => NULL], $search->search('eviction'));
  }

  /**
   * Nothing to search for finds nothing.
   */
  public function testAnEmptyQueryFindsNothing(): void {
    $this->assertSame([], $this->search([$this->faq('FAQ', '/faq', 90)], [])->search('  ')['items']);
  }

  /**
   * Builds the search on fixed results.
   */
  private function search(array $faqs, array $pages, ?VoyageReranker $reranker = NULL, array $settings = []): FollowUpSearch {
    $faq_index = $this->createStub(FaqIndex::class);
    $faq_index->method('search')->willReturn($faqs);
    $resource_finder = $this->createStub(ResourceFinder::class);
    $resource_finder->method('findResources')->willReturn($pages);

    return new FollowUpSearch($this->config($settings), $faq_index, $resource_finder, new NullLogger(), $reranker);
  }

  /**
   * Returns the assistant's settings with both sources on by default.
   */
  private function config(array $settings): ConfigFactoryInterface {
    $settings += ['enable_faq' => TRUE, 'enable_resources' => TRUE];
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key): mixed => $settings[$key] ?? NULL);
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);

    return $factory;
  }

  /**
   * An FAQ result as the index returns it.
   */
  private function faq(string $question, string $url, float $score): array {
    return ['id' => 'faq_1', 'question' => $question, 'answer' => 'An answer.', 'url' => $url, 'score' => $score, 'source_class' => 'passage_vector'];
  }

  /**
   * A page result as the finder returns it.
   */
  private function page(string $title, string $url, float $score): array {
    return ['id' => '9', 'title' => $title, 'description' => 'About it.', 'url' => $url, 'score' => $score, 'source_class' => 'resource_vector'];
  }

  /**
   * Weak matches are left out, unless the vector search found nothing at all.
   */
  public function testWeakMatchesAreLeftOut(): void {
    $by_words = ['url' => '/words', 'score' => NULL, 'source_class' => 'faq_lexical'];
    $scored = [
      ['url' => '/fits', 'score' => 34, 'source_class' => 'passage_vector'],
      ['url' => '/weak', 'score' => 33, 'source_class' => 'faq_vector', 'voyage_score' => 0.9],
    ];

    $this->assertSame(['/fits'], array_column(FollowUpSearch::withoutWeak([...$scored, $by_words]), 'url'));
    $this->assertSame([], FollowUpSearch::withoutWeak([$scored[1], $by_words]));
    $this->assertSame(['/words'], array_column(FollowUpSearch::withoutWeak([$by_words]), 'url'), 'The vector search is down.');
  }

}
