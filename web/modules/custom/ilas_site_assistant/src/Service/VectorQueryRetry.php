<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\search_api\SearchApiException;

/**
 * Repeats a vector query once after a connection-level failure.
 *
 * A single dropped connection to the embedding or vector provider used to
 * switch vector search off for the whole backoff period. One immediate second
 * attempt absorbs that. A second failure, a slow failure, or any failure that
 * is not a connection failure is rethrown and handled as before.
 */
final class VectorQueryRetry {

  /**
   * Attempts made at most, the first one included.
   */
  public const MAX_ATTEMPTS = 2;

  /**
   * A first attempt that fails later than this is not repeated (milliseconds).
   *
   * Keeps a failed attempt plus its repeat inside the time a visitor waits for
   * one vector lookup.
   */
  public const RETRY_WITHIN_MS = 2000;

  /**
   * Pause before the second attempt, in microseconds.
   */
  public const PAUSE_MICROSECONDS = 100000;

  /**
   * Runs one vector query, repeating it once after a connection failure.
   *
   * @param callable $execute
   *   Runs one attempt and returns its result. It is called again for the
   *   second attempt, so it must not reuse an already executed query object.
   * @param callable|null $on_retry
   *   Called with the failure before the second attempt, for logging.
   * @param int $retry_within_ms
   *   A first attempt that fails later than this is not repeated.
   *
   * @return array{result: mixed, attempts: int, attempt_ms: int}
   *   The result, the attempts made and the duration of the last attempt.
   *
   * @throws \Throwable
   *   The failure, when it is not repeated or the second attempt fails too.
   */
  public static function run(callable $execute, ?callable $on_retry = NULL, int $retry_within_ms = self::RETRY_WITHIN_MS): array {
    $attempt = 0;
    while (TRUE) {
      $attempt++;
      $started = microtime(TRUE);
      try {
        $result = $execute();

        return [
          'result' => $result,
          'attempts' => $attempt,
          'attempt_ms' => (int) round((microtime(TRUE) - $started) * 1000),
        ];
      }
      catch (\Throwable $failure) {
        $failed_after_ms = (int) round((microtime(TRUE) - $started) * 1000);
        if ($attempt >= self::MAX_ATTEMPTS || $failed_after_ms > $retry_within_ms || !self::isConnectionFailure($failure)) {
          throw $failure;
        }
        if ($on_retry !== NULL) {
          $on_retry($failure);
        }
        usleep(self::PAUSE_MICROSECONDS);
      }
    }
  }

  /**
   * Whether a failure, or one it wraps, happened before any response arrived.
   *
   * Saloon (the vector store client) raises FatalRequestException and Guzzle
   * (the embedding client) raises ConnectException for a refused or reset
   * connection, a DNS failure or a timeout. An HTTP error response is not a
   * connection failure and is never repeated here.
   */
  public static function isConnectionFailure(\Throwable $failure): bool {
    $current = $failure;
    for ($depth = 0; $current !== NULL && $depth < 5; $depth++) {
      $class = get_class($current);
      if (str_contains($class, 'FatalRequestException') || str_contains($class, 'ConnectException')) {
        return TRUE;
      }
      $current = $current->getPrevious();
    }

    return FALSE;
  }

  /**
   * Names the kind of failure a vector search ended with, and its log level.
   *
   * A search backend error or a transport failure means a dependency did not
   * answer: vector search backs off and lexical results answer the visitor,
   * so it is logged as a warning. Anything else is logged as an error.
   *
   * The AI module wraps the HTTP client's exception in its own
   * AiBadRequestException. The transport failure is therefore looked for in
   * the chain of previous exceptions, not only in the outermost class; a
   * timed-out embedding call used to be reported as "unexpected" at error
   * level for that reason (Sentry PHP-D2).
   *
   * @return array{category: string, level: string}
   *   The category recorded on the outcome and the PSR-3 level to log at.
   */
  public static function describeFailure(\Throwable $failure): array {
    if ($failure instanceof SearchApiException) {
      return ['category' => 'search_api', 'level' => 'warning'];
    }

    if (str_contains(get_class($failure), 'GuzzleHttp') || self::isConnectionFailure($failure)) {
      return ['category' => 'http_transport', 'level' => 'warning'];
    }

    $message = $failure->getMessage();
    if (str_contains($message, 'not found') || str_contains($message, 'does not exist')) {
      return ['category' => 'index_not_found', 'level' => 'error'];
    }

    return ['category' => 'unexpected', 'level' => 'error'];
  }

}
