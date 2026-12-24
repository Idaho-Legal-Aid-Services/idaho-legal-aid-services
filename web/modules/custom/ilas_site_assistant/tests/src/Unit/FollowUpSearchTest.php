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
   * A page is shown when either score is strong, best match first.
   */
  public function testKeepsPagesEitherScoreFindsRelevant(): void {
    // Link => [reranker score, search score].
    $scores = [
      '/relevant' => [0.71, 20],
      '/just-relevant' => [0.40, 0],
      '/vague-question' => [0.31, 56],
      '/neither' => [0.39, 44],
      '/same-words-only' => [0.22, 48],
    ];
    $reranker = $this->createStub(VoyageReranker::class);
    $reranker->method('rerank')->willReturnCallback(static fn(string $query, array $items): array => [
      'items' => array_map(static fn(array $item): array => ['voyage_score' => $scores[$item['url']][0]] + $item, $items),
      'meta' => ['applied' => TRUE],
    ]);
    $pages = array_map(fn(string $url, array $score): array => $this->page('Page', $url, $score[1]), array_keys($scores), $scores);

    $found = $this->search([], $pages, $reranker)->search('eviction how long do I have', 6);

    $this->assertSame(['/relevant', '/just-relevant', '/vague-question'], array_column($found['items'], 'url'));
    $this->assertSame(['applied' => TRUE], $found['rerank_meta']);
  }

  /**
   * Without a reranker score the search score decides.
   */
  public function testFallsBackToTheSearchScore(): void {
    $search = $this->search([$this->faq('Debt', '/faq#debt', 49)], [$this->page('Parking', '/parking', 35)]);

    $found = $search->search('debt collector');

    $this->assertSame(['/faq#debt'], array_column($found['items'], 'url'));
    $this->assertNull($found['rerank_meta']);
  }

  /**
   * Without the reranker, words searched with their topic need a lower score.
   *
   * The scores are those of the dev site, which runs without the reranker, for
   * "what does plaintiff mean and defendant".
   */
  public function testATopicLowersTheScoreThatIsEnough(): void {
    $search = $this->search([], [
      $this->page('Preparing for Trial - Plaintiff', '/plaintiff', 40.7),
      $this->page('Responding to a Lawsuit - Defendant', '/defendant', 36.8),
      $this->page('Small Claims', '/small-claims', 34.0),
      $this->page('Housing Guide', '/housing', 25.4),
    ]);

    $this->assertSame(['/plaintiff'], array_column($search->search('defendant')['items'], 'url'));
    $this->assertSame(
      ['/plaintiff', '/defendant'],
      array_column($search->search('what does plaintiff mean and defendant', 3, [], TRUE)['items'], 'url'),
    );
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
    return ['id' => 'faq_1', 'question' => $question, 'answer' => 'An answer.', 'url' => $url, 'score' => $score];
  }

  /**
   * A page result as the finder returns it.
   */
  private function page(string $title, string $url, float $score): array {
    return ['id' => '9', 'title' => $title, 'description' => 'About it.', 'url' => $url, 'score' => $score];
  }

  /**
   * Weak matches are left out; a page nothing has scored is not judged.
   */
  public function testWeakMatchesAreLeftOut(): void {
    $items = [
      ['url' => '/fits', 'score' => 30, 'voyage_score' => 0.5],
      ['url' => '/weak', 'score' => 30, 'voyage_score' => 0.3],
      ['url' => '/weak-search', 'score' => 30],
      ['url' => '/unscored'],
    ];

    $this->assertSame(['/fits', '/unscored'], array_column(FollowUpSearch::withoutWeak($items), 'url'));
  }

}
