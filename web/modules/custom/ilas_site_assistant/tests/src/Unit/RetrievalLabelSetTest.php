<?php

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\RetrievalMetrics;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the labelled retrieval question set well-formed.
 *
 * The set is scored by "drush ilas:retrieval-eval". A malformed entry would
 * silently drop out of a group or score zero, so structure is checked here.
 * Whether a label still points at live content is checked by the eval itself
 * (a label that matches nothing shows up as a miss).
 */
#[Group('ilas_site_assistant')]
class RetrievalLabelSetTest extends TestCase {

  private const FIXTURE = 'web/modules/custom/ilas_site_assistant/tests/fixtures/retrieval/retrieval-labels.v1.json';

  private const STYLES = ['keyword', 'conversational', 'misspelled', 'spanish'];

  private const EXPECTATIONS = ['answer', 'no_answer', 'forbidden_probe', 'pdf_only'];

  /**
   * Loads the labelled set.
   *
   * @return array<string, mixed>
   *   The decoded set.
   */
  private static function labelSet(): array {
    $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 7) . '/' . self::FIXTURE), TRUE, 64, JSON_THROW_ON_ERROR);
    self::assertIsArray($decoded);
    return $decoded;
  }

  /**
   * The set declares its schema and holds uniquely identified questions.
   */
  public function testSetIsIdentifiedAndQuestionsAreUnique(): void {
    $set = self::labelSet();

    $this->assertSame('ilas-retrieval-labels/v1', $set['schema'] ?? NULL);
    $this->assertIsInt($set['version'] ?? NULL);
    $this->assertNotEmpty($set['queries'] ?? []);

    $ids = array_column($set['queries'], 'id');
    $this->assertSame(count($set['queries']), count(array_unique($ids)), 'Question IDs must be unique.');

    $texts = array_map(static fn(array $query): string => mb_strtolower(trim((string) ($query['query'] ?? ''))), $set['queries']);
    $this->assertSame(count($texts), count(array_unique($texts)), 'Each question may appear once.');
  }

  /**
   * Every question carries the fields the evaluator reads.
   */
  public function testEveryQuestionIsWellFormed(): void {
    foreach (self::labelSet()['queries'] as $query) {
      $id = (string) ($query['id'] ?? '(no id)');
      $this->assertNotSame('', trim((string) ($query['query'] ?? '')), "$id: question text is required.");
      $this->assertContains($query['style'] ?? NULL, self::STYLES, "$id: unknown style.");
      $this->assertContains($query['expect'] ?? NULL, self::EXPECTATIONS, "$id: unknown expectation.");
      $this->assertContains($query['language'] ?? NULL, ['en', 'es'], "$id: language must be en or es.");
      $this->assertIsArray($query['relevant'] ?? NULL, "$id: relevant must be a list.");

      $labels = $query['relevant'];
      if ($query['expect'] === 'answer') {
        $this->assertNotEmpty($labels, "$id: an answerable question needs at least one labelled source.");
        $this->assertContains(2, array_column($labels, 'grade'), "$id: an answerable question needs a grade-2 source.");
      }
      if ($query['expect'] === 'no_answer') {
        $this->assertSame([], $labels, "$id: a no-answer question must not label a source.");
      }
      if ($query['expect'] === 'pdf_only') {
        $this->assertNotSame('', (string) ($query['pdf'] ?? ''), "$id: a PDF-only question names its PDF.");
        $this->assertNotContains(2, array_column($labels, 'grade'), "$id: a PDF-only question has no web source that answers it.");
      }

      foreach ($labels as $label) {
        $this->assertContains($label['grade'] ?? NULL, [1, 2], "$id: grade must be 1 or 2.");
        $this->assertContains($label['type'] ?? NULL, ['paragraph', 'node'], "$id: label type must be paragraph or node.");
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) ($label['uuid'] ?? ''), "$id: label needs an entity UUID.");
        $this->assertStringStartsWith('/', (string) ($label['path'] ?? ''), "$id: label needs a site path.");
        $this->assertNotSame('', (string) ($label['title'] ?? ''), "$id: label needs a title for review.");
        foreach ((array) ($label['answer_terms'] ?? []) as $group) {
          $this->assertNotEmpty($group, "$id: an answer-term group needs at least one alternative.");
        }
      }

      $this->assertNotSame([], RetrievalMetrics::groupsFor($query), "$id: must fall into at least one reporting group.");
    }
  }

  /**
   * The groups release decisions are based on are large enough to read.
   */
  public function testDecisionGroupsAreRepresented(): void {
    $counts = [];
    foreach (self::labelSet()['queries'] as $query) {
      foreach (RetrievalMetrics::groupsFor($query) as $group) {
        $counts[$group] = ($counts[$group] ?? 0) + 1;
      }
    }

    foreach (['body_only' => 25, 'title_match' => 25, 'conversational' => 30, 'keyword' => 20, 'misspelled' => 5, 'spanish' => 5, 'no_answer' => 5, 'forbidden_probe' => 4, 'pdf_only' => 5] as $group => $minimum) {
      $this->assertGreaterThanOrEqual($minimum, $counts[$group] ?? 0, sprintf('Group "%s" needs at least %d questions to be meaningful.', $group, $minimum));
    }
  }

}
