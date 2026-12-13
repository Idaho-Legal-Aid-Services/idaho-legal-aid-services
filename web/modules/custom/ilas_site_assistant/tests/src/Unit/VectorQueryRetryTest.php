<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\VectorQueryRetry;
use Drupal\search_api\Query\Query;
use Drupal\search_api\Query\QueryInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * One dropped connection must not switch vector search off.
 *
 * Before this, a single connection failure to the embedding or vector
 * provider put vector search into its 120-second backoff. The query is now
 * tried once more first; anything else still fails as before.
 */
#[Group('ilas_site_assistant')]
final class VectorQueryRetryTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    RunOnceQueryDouble::reset();
    parent::tearDown();
  }

  /**
   * A query that answers is run once.
   */
  public function testFirstAttemptThatAnswersIsNotRepeated(): void {
    $calls = 0;
    $run = VectorQueryRetry::run(static function () use (&$calls): string {
      $calls++;
      return 'results';
    });

    $this->assertSame(1, $calls);
    $this->assertSame('results', $run['result']);
    $this->assertSame(1, $run['attempts']);
  }

  /**
   * A connection failure is followed by one more attempt, whose result is used.
   */
  public function testConnectionFailureIsRepeatedOnce(): void {
    $calls = 0;
    $reported = [];
    $run = VectorQueryRetry::run(
      function () use (&$calls): string {
        $calls++;
        if ($calls === 1) {
          throw $this->connectionFailure();
        }
        return 'results';
      },
      static function (\Throwable $failure) use (&$reported): void {
        $reported[] = get_class($failure);
      },
    );

    $this->assertSame(2, $calls);
    $this->assertSame('results', $run['result']);
    $this->assertSame(2, $run['attempts']);
    $this->assertSame([ConnectException::class], $reported);
  }

  /**
   * A second connection failure is thrown to the caller, which backs off.
   */
  public function testSecondConnectionFailureIsThrown(): void {
    $calls = 0;
    try {
      VectorQueryRetry::run(function () use (&$calls): never {
        $calls++;
        throw $this->connectionFailure('attempt ' . $calls);
      });
      $this->fail('The second failure must reach the caller.');
    }
    catch (ConnectException $failure) {
      $this->assertSame('attempt 2', $failure->getMessage());
    }

    $this->assertSame(VectorQueryRetry::MAX_ATTEMPTS, $calls);
  }

  /**
   * A failure that is not a connection failure is never repeated.
   */
  public function testOtherFailuresAreNotRepeated(): void {
    $calls = 0;
    try {
      VectorQueryRetry::run(static function () use (&$calls): never {
        $calls++;
        throw new \RuntimeException('index not found');
      });
      $this->fail('The failure must reach the caller.');
    }
    catch (\RuntimeException $failure) {
      $this->assertSame('index not found', $failure->getMessage());
    }

    $this->assertSame(1, $calls);
  }

  /**
   * A connection failure that took too long is not repeated.
   */
  public function testSlowConnectionFailureIsNotRepeated(): void {
    $calls = 0;
    try {
      VectorQueryRetry::run(
        function () use (&$calls): never {
          $calls++;
          usleep(20000);
          throw $this->connectionFailure();
        },
        NULL,
        5,
      );
      $this->fail('The failure must reach the caller.');
    }
    catch (ConnectException) {
      // Expected: 20 ms is past the 5 ms allowed for a repeat in this test.
    }

    $this->assertSame(1, $calls);
  }

  /**
   * Both providers' connection failures are recognised, also when wrapped.
   */
  public function testConnectionFailuresAreRecognised(): void {
    $guzzle = $this->connectionFailure();

    $this->assertTrue(VectorQueryRetry::isConnectionFailure($guzzle));
    // The vector store client's failure is recognised by its class name.
    $this->assertTrue(VectorQueryRetry::isConnectionFailure(new StandInFatalRequestException('cURL error 56')));
    $this->assertTrue(VectorQueryRetry::isConnectionFailure(new \RuntimeException('wrapped', 0, $guzzle)));
    $this->assertFalse(VectorQueryRetry::isConnectionFailure(new \RuntimeException('HTTP 401')));
    $this->assertFalse(VectorQueryRetry::isConnectionFailure(new \LogicException('bug')));
  }

  /**
   * FAQ vector search repeats on a fresh copy of the query.
   *
   * A Search API query answers only its first execute() call; a repeat on the
   * same object would silently return the empty result of the failed run.
   */
  public function testFaqVectorQueryRepeatsOnItsOwnCopy(): void {
    $this->assertRunnerRepeatsOnItsOwnCopy(new VectorRetryFaqIndexDouble());
  }

  /**
   * Resource vector search repeats on a fresh copy of the query, too.
   */
  public function testResourceVectorQueryRepeatsOnItsOwnCopy(): void {
    $this->assertRunnerRepeatsOnItsOwnCopy(new VectorRetryResourceFinderDouble());
  }

  /**
   * Fails the first attempt and checks the repeat ran on a second copy.
   */
  private function assertRunnerRepeatsOnItsOwnCopy(VectorRetryFaqIndexDouble|VectorRetryResourceFinderDouble $service): void {
    $channel = $this->createMock(LoggerChannelInterface::class);
    $channel->expects($this->once())
      ->method('notice')
      ->with($this->stringContains('trying once more'));
    $factory = $this->createStub(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($channel);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $factory);
    \Drupal::setContainer($container);

    RunOnceQueryDouble::$script = [$this->connectionFailure(), 'results of the second attempt'];
    $template = new RunOnceQueryDouble();

    $run = $service->runVectorQuery($template);

    $this->assertSame('results of the second attempt', $run['result']);
    $this->assertSame(2, $run['attempts']);
    $this->assertCount(2, RunOnceQueryDouble::$executedObjects);
    $this->assertCount(2, array_unique(RunOnceQueryDouble::$executedObjects), 'Each attempt ran on its own copy.');
    $this->assertNotContains(spl_object_id($template), RunOnceQueryDouble::$executedObjects, 'The prepared query itself is never executed.');
    $this->assertFalse($template->hasExecuted());
  }

  /**
   * Builds the failure Guzzle raises when no response arrived.
   */
  private function connectionFailure(string $message = 'cURL error 56: Recv failure: Connection reset by peer'): ConnectException {
    return new ConnectException($message, new Request('POST', 'https://vectors.example.test/query'));
  }

}

/**
 * Stand-in for the vector store client's connection failure.
 *
 * The real class (Saloon's FatalRequestException) needs a pending request to
 * construct; the retry recognises it by the class name.
 */
final class StandInFatalRequestException extends \RuntimeException {
}

/**
 * A Search API query that, like the real one, answers only its first run.
 */
final class RunOnceQueryDouble extends Query {

  /**
   * What successive executions do: a Throwable is thrown, anything else is returned.
   *
   * @var array<int, mixed>
   */
  public static array $script = [];

  /**
   * Object ids of the query copies that were executed.
   *
   * @var int[]
   */
  public static array $executedObjects = [];

  /**
   * Skips the real constructor, which needs an index.
   */
  public function __construct() {
  }

  /**
   * A copy of the double has nothing to deep-copy.
   */
  public function __clone() {
  }

  /**
   * {@inheritdoc}
   */
  public function execute() {
    if ($this->executed) {
      return 'stale empty results';
    }
    $this->executed = TRUE;
    self::$executedObjects[] = spl_object_id($this);
    $step = array_shift(self::$script);
    if ($step instanceof \Throwable) {
      throw $step;
    }

    return $step;
  }

  /**
   * Clears the shared script and log between tests.
   */
  public static function reset(): void {
    self::$script = [];
    self::$executedObjects = [];
  }

}

/**
 * Exposes the FAQ vector query runner without the service's dependencies.
 */
final class VectorRetryFaqIndexDouble extends FaqIndex {

  /**
   * Skips the real constructor; the runner needs none of its services.
   */
  public function __construct() {
  }

  /**
   * Runs one prepared vector query the way searchVector() does.
   *
   * @return array{result: mixed, attempts: int, attempt_ms: int}
   *   The retry outcome.
   */
  public function runVectorQuery(QueryInterface $search_query): array {
    return $this->executeVectorQuery($search_query);
  }

}

/**
 * Exposes the resource vector query runner without the service's dependencies.
 */
final class VectorRetryResourceFinderDouble extends ResourceFinder {

  /**
   * Skips the real constructor; the runner needs none of its services.
   */
  public function __construct() {
  }

  /**
   * Runs one prepared vector query the way the resource vector search does.
   *
   * @return array{result: mixed, attempts: int, attempt_ms: int}
   *   The retry outcome.
   */
  public function runVectorQuery(QueryInterface $search_query): array {
    return $this->executeVectorQuery($search_query);
  }

}
