<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Database\Connection;
use Psr\Log\LoggerInterface;

/**
 * Says whether the website mentions a form, law or phone line by its name.
 *
 * It looks for the exact words, in order, in the page and PDF text the
 * assistant searches, and in the titles and file names of what is published.
 * Nothing is inferred from similar names: that is what made the assistant
 * hand over its nearest page without saying that the thing asked for was
 * not there.
 */
class NamedSourceLookup {

  /**
   * Numbers that pages write as words.
   */
  private const NUMBERS = [
    '3' => 'three',
    '5' => 'five',
    '7' => 'seven',
    '10' => 'ten',
    '14' => 'fourteen',
    '15' => 'fifteen',
    '20' => 'twenty',
    '21' => 'twenty[^a-z0-9]?one',
    '30' => 'thirty',
    '45' => 'forty[^a-z0-9]?five',
    '60' => 'sixty',
    '90' => 'ninety',
  ];

  public function __construct(
    protected Connection $database,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Reads what a message asks for by name and is not on the website.
   *
   * @param string $message
   *   The visitor's message, with its capitals.
   *
   * @return array{kind: string, name: string, words: string[]}|null
   *   The named form, law or phone line; NULL when nothing is asked for by
   *   name, when the site mentions it, and when that cannot be told.
   */
  public function missing(string $message): ?array {
    $source = NamedSource::read($message);
    if ($source === NULL || $source['words'] === []) {
      return NULL;
    }
    return $this->isOnSite($source) === FALSE ? $source : NULL;
  }

  /**
   * Whether the site mentions a named source.
   *
   * @param array{kind: string, name: string, words: string[]} $source
   *   What NamedSource read.
   *
   * @return bool|null
   *   NULL when it cannot be told: the text has not been collected yet, or
   *   the database did not answer. The reply then says nothing about it.
   */
  protected function isOnSite(array $source): ?bool {
    $pattern = self::pattern($source['words'], $source['kind']);
    try {
      if (!$this->hasPageText()) {
        return NULL;
      }
      if ($this->matches('assistant_passage', ['text', 'title', 'heading'], $pattern)
        || $this->matches('node_field_data', ['title'], $pattern, TRUE)) {
        return TRUE;
      }
      // Files are published forms and guides: their names carry the number.
      return $source['kind'] === NamedSource::FORM
        && ($this->matches('media_field_data', ['name'], $pattern, TRUE)
          || $this->matches('file_managed', ['filename'], $pattern, TRUE));
    }
    catch (\Throwable $throwable) {
      $this->logger->notice('A named source could not be looked up: @class', ['@class' => get_class($throwable)]);
      return NULL;
    }
  }

  /**
   * Whether the text of the site's pages has been collected.
   */
  protected function hasPageText(): bool {
    return $this->database->schema()->tableExists('assistant_passage')
      && (bool) $this->database->select('assistant_passage', 'p')
        ->fields('p', ['id'])
        ->condition('kind', 'web')
        ->range(0, 1)
        ->execute()
        ->fetchField();
  }

  /**
   * Whether any row of a table matches the pattern in one of its columns.
   */
  protected function matches(string $table, array $columns, string $pattern, bool $published_only = FALSE): bool {
    if (!$this->database->schema()->tableExists($table)) {
      return FALSE;
    }
    $query = $this->database->select($table, 't');
    $query->addExpression('1');
    $any = $query->orConditionGroup();
    foreach ($columns as $column) {
      // Headings are often empty, and SQLite's REGEXP does not accept NULL.
      $any->condition($query->andConditionGroup()->isNotNull($column)->condition($column, $pattern, 'REGEXP'));
    }
    $query->condition($any);
    if ($published_only) {
      $query->condition('status', 1);
    }
    return (bool) $query->range(0, 1)->execute()->fetchField();
  }

  /**
   * The words of a name, in order, with punctuation or a space between them.
   *
   * The words hold letters and digits only, so nothing in them can be read
   * as part of the pattern.
   */
  public static function pattern(array $words, string $kind): string {
    // "TR-409" is written "TR 409", "TR409" and "tr_409" in file names.
    $gap = $kind === NamedSource::FORM || $kind === NamedSource::SECTION ? '[^a-z0-9]{0,3}' : '[^a-z0-9]{1,3}';
    $parts = array_map(static function (string $word): string {
      if (isset(self::NUMBERS[$word])) {
        return '(' . $word . '|' . self::NUMBERS[$word] . ')';
      }
      // "Renters' Protection" and "Renter's Protection" are one name.
      return preg_match('/^[a-z]{3,}s$/', $word) === 1 ? substr($word, 0, -1) . '[^a-z0-9]?s' : $word;
    }, $words);

    return '(^|[^a-z0-9])' . implode($gap, $parts) . '([^a-z0-9]|$)';
  }

}
