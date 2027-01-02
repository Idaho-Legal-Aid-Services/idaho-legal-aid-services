<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\ReplyMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests what the assistant remembers of its own replies.
 */
#[CoversClass(ReplyMemory::class)]
#[Group('ilas_site_assistant')]
final class ReplyMemoryTest extends TestCase {

  /**
   * A conversation whose first reply listed three pages.
   */
  private function history(): array {
    return [
      [
        'text' => 'a debt collector is calling me',
        'response_type' => 'topic',
        'shown' => [
          ['id' => 'faq_1', 'title' => 'Debt Collectors', 'url' => '/faq#debt'],
          ['id' => 'faq_2', 'title' => 'Garnishment', 'url' => '/faq#garnishment'],
          ['id' => 'node_3', 'title' => 'Small Claims', 'url' => '/small-claims'],
        ],
      ],
      ['text' => 'ok', 'response_type' => 'thanks', 'shown' => []],
    ];
  }

  /**
   * Only the public title, link and id of a listed page are kept.
   */
  public function testKeepsOnlyThePublicPartsOfListedPages(): void {
    $shown = ReplyMemory::shownBy([
      'type' => 'faq',
      'message' => 'I found some FAQs that might help:',
      'results' => [
        ['id' => 'faq_1', 'question' => '<b>Debt</b> Collectors', 'url' => '/faq#debt', 'answer' => 'Long text', 'score' => 91],
        ['id' => 'faq_2', 'title' => 'No link'],
        'not a result',
        ['paragraph_id' => 7, 'title' => 'Garnishment', 'source_url' => '/faq#garnishment'],
      ],
    ]);

    $this->assertSame([
      ['id' => 'faq_1', 'title' => 'Debt Collectors', 'url' => '/faq#debt'],
      ['id' => '7', 'title' => 'Garnishment', 'url' => '/faq#garnishment'],
    ], $shown);
    $this->assertSame([], ReplyMemory::shownBy(['type' => 'greeting', 'message' => 'Hi there!']));

    $many = array_map(static fn(int $i): array => ['title' => "Page $i", 'url' => "/p$i"], range(1, 9));
    $this->assertCount(ReplyMemory::MAX_SHOWN, ReplyMemory::shownBy(['type' => 'resources', 'results' => $many]));
    // A topic reply carries results for its citations but does not draw them.
    // A topic reply cites its results and lists its own pages.
    $this->assertSame([], ReplyMemory::shownBy(['type' => 'topic', 'results' => $many]));
    $this->assertCount(1, ReplyMemory::shownBy(['type' => 'topic', 'results' => $many, 'topic_pages' => [$many[0]]]));
  }

  /**
   * A place in the list means the page the visitor saw there.
   */
  #[DataProvider('pointingMessages')]
  public function testFindsThePagePointedAt(string $message, ?string $title): void {
    $this->assertSame($title, ReplyMemory::pageAskedFor($message, $this->history())['title'] ?? NULL);
  }

  /**
   * Messages and the page each one means.
   */
  public static function pointingMessages(): array {
    return [
      ['the second one', 'Garnishment'],
      ['Tell me more about the first link', 'Debt Collectors'],
      ['can you explain the 3rd one?', 'Small Claims'],
      ['the last one', 'Small Claims'],
      ['second', 'Garnishment'],
      ['number 2', 'Garnishment'],
      ['#1', 'Debt Collectors'],
      // Not on the list.
      ['the fifth one', NULL],
      ['number 9', NULL],
      // Facts about the visitor's own case.
      ['the first one I got was a three day notice', NULL],
      ['the second one my landlord sent', NULL],
      ['this is my second eviction', NULL],
      ['my first hearing is on Monday', NULL],
      ['he was late the last month and the second one was never paid at all', NULL],
      ['how do I answer a debt lawsuit', NULL],
    ];
  }

  /**
   * Without a list there is nothing to point at.
   */
  public function testPointsAtNothingWithoutAList(): void {
    $this->assertNull(ReplyMemory::pageAskedFor('the second one', []));
    $this->assertNull(ReplyMemory::pageAskedFor('the second one', [['text' => 'hi', 'response_type' => 'greeting']]));
  }

  /**
   * A bare request for more is told apart from a question.
   */
  #[DataProvider('moreMessages')]
  public function testRecognizesRequestsForMore(string $message, bool $expected): void {
    $this->assertSame($expected, ReplyMemory::asksForMore($message));
  }

  /**
   * Messages, and whether each only asks for more.
   */
  public static function moreMessages(): array {
    return [
      ['anything else?', TRUE],
      ['What else do you have', TRUE],
      ['show me more', TRUE],
      ['show me more guides', TRUE],
      ['do you have any other links?', TRUE],
      ['more', TRUE],
      ['ok anything else', TRUE],
      ['what else can I do if he ignores the order', FALSE],
      ['anything else I should bring to court', FALSE],
      ['I need more time to move out', FALSE],
      ['more than two weeks', FALSE],
      ['guides', FALSE],
    ];
  }

  /**
   * Every link of the saved conversation counts as shown.
   */
  public function testCollectsEveryLinkShown(): void {
    $history = $this->history();
    $history[] = ['text' => 'more', 'shown' => [['id' => 'x', 'title' => 'New', 'url' => '/new']]];

    $this->assertSame(['/faq#debt', '/faq#garnishment', '/small-claims', '/new'], array_keys(ReplyMemory::shownUrls($history)));
    $this->assertSame([], ReplyMemory::shownUrls([['text' => 'older entry without the key'], 'broken']));
  }

  /**
   * The model is told the last two turns, oldest first.
   */
  public function testDescribesTheLastTwoTurnsForTheModel(): void {
    $history = array_merge([['text' => 'hello', 'response_type' => 'greeting']], $this->history());

    $this->assertSame([
      ['visitor' => 'a debt collector is calling me', 'reply' => 'listed these pages: Debt Collectors; Garnishment; Small Claims'],
      ['visitor' => 'ok', 'reply' => 'kind of reply: thanks'],
    ], ReplyMemory::contextForModel($history));
    $this->assertSame([], ReplyMemory::contextForModel([]));
  }

  /**
   * A few words lean on the question before; a sentence stands on its own.
   */
  #[DataProvider('leaningMessages')]
  public function testTellsShortMessagesFromQuestions(string $message, bool $expected): void {
    $this->assertSame($expected, ReplyMemory::leansOnContext($message));
  }

  /**
   * Messages, and whether each needs the one before it to be searched.
   */
  public static function leaningMessages(): array {
    return [
      ['how long do I have', TRUE],
      ['and defendant', TRUE],
      ['how much can I ask for', TRUE],
      ['my neighbor keeps parking in my driveway', FALSE],
      ['my landlord kept my security deposit after I moved', FALSE],
    ];
  }

  /**
   * A follow-up is searched with the topic, or with the question before it.
   */
  public function testCollectsWhatTheConversationIsAbout(): void {
    $now = 1000000;
    $turn = static fn(string $text, array $more = []): array => ['text' => $text, 'timestamp' => $now - 60] + $more;

    $topic = [$turn('they gave me a notice', ['intent' => 'topic_housing_eviction', 'area' => 'housing']), $turn('ok', ['intent' => 'thanks'])];
    $this->assertSame('eviction', ReplyMemory::contextText($topic, $now));

    $questions = [$turn('my cousin sold his old truck last week'), $turn('what does plaintiff in a lawsuit papers mean'), $turn('and defendant')];
    $this->assertSame('what does plaintiff in a lawsuit papers mean and defendant', ReplyMemory::contextText($questions, $now));

    // Asking about the list does not change what the conversation is about.
    $asks = [$turn('how do I get my security deposit back')];
    foreach (range(1, 4) as $i) {
      $asks[] = $turn('tell me more about the second one please', ['intent' => $i % 2 ? 'shown_page' : 'more_pages']);
    }
    $this->assertSame('how do I get my security deposit back', ReplyMemory::contextText($asks, $now));

    $this->assertSame('', ReplyMemory::contextText($topic, $now + 3600), 'An old conversation is not carried on.');
    $this->assertSame('', ReplyMemory::contextText([], $now));
  }

  /**
   * The words of a message that got a safety reply are not used again.
   */
  public function testWordsOfASafetyTurnAreNotReused(): void {
    $now = 1000000;
    foreach ([['intent' => 'high_risk'], ['intent' => 'urgent_safety'], ['intent' => 'out_of_scope'], ['intent' => 'faq', 'route_source' => 'safety_exit']] as $marks) {
      $history = [['text' => 'he hurt me again last night', 'timestamp' => $now - 60, 'response_type' => 'escalation'] + $marks];
      $this->assertSame('', ReplyMemory::contextText($history, $now));
      $this->assertSame([], ReplyMemory::contextForModel($history));
    }
  }

  /**
   * The narrow topic wins over the service area.
   */
  public function testNamesTheNarrowestTopic(): void {
    $this->assertSame('debt collection', ReplyMemory::topicOf(['topic' => 'debt_collection', 'area' => 'consumer']));
    $this->assertSame('eviction', ReplyMemory::topicOf(['type' => 'topic_housing_eviction', 'area' => 'housing']));
    $this->assertSame('housing', ReplyMemory::topicOf(['type' => 'topic_housing', 'area' => 'housing']));
    $this->assertSame('', ReplyMemory::topicOf(['type' => 'faq']));
    $this->assertSame('', ReplyMemory::topicOf(['type' => 'offices', 'area' => 'office_location']));
  }

  /**
   * A long page is cut at the end of a sentence.
   */
  public function testCutsAnExcerptAtASentence(): void {
    $this->assertSame('Short & clear.', ReplyMemory::excerpt("<p>Short &amp;\n clear.</p>"));

    $sentence = str_repeat('word ', 30) . 'end.';
    $this->assertSame($sentence . ' ' . $sentence, ReplyMemory::excerpt(implode(' ', array_fill(0, 5, $sentence)), 400));
    $this->assertStringEndsWith('word…', ReplyMemory::excerpt(str_repeat('word ', 200), 300));
  }

  /**
   * After "different question", only the new question gives the words.
   */
  public function testALeftTopicIsNotSearchedFor(): void {
    $now = 1000000;
    $history = [
      ['text' => 'I got an eviction notice', 'intent' => 'topic_housing_eviction', 'topic' => 'eviction', 'area' => 'housing', 'timestamp' => $now - 90, 'response_type' => 'topic'],
      ['text' => 'different question: how do I change my name', 'intent' => 'context_pages', 'timestamp' => $now - 30, 'response_type' => 'resources'],
    ];

    $this->assertSame('different question: how do I change my name', ReplyMemory::contextText($history, $now));
    $this->assertCount(1, ReplyMemory::contextForModel($history));
  }

  /**
   * "Anything else?" right after a crisis reply is about the crisis.
   */
  public function testRemembersACrisisReply(): void {
    $now = 1000000;
    $divorce = ['text' => 'I want a divorce', 'intent' => 'topic_family_divorce', 'area' => 'family', 'timestamp' => $now - 90];
    $crisis = ReplyMemory::crisisTurn(['class' => 'crisis', 'reason_code' => 'crisis_suicide'], $now - 60);
    $thanks = ['text' => 'thanks', 'intent' => 'thanks', 'timestamp' => $now - 30];
    $repeated = ['text' => 'anything else?', 'intent' => 'crisis_follow_up', 'timestamp' => $now - 20];

    $expected = ['class' => 'crisis', 'reason_code' => 'crisis_suicide'];
    $this->assertSame($expected, ReplyMemory::crisisJustBefore([$divorce, $crisis]));
    $this->assertSame($expected, ReplyMemory::crisisJustBefore([$divorce, $crisis, $thanks]));

    $this->assertNull(ReplyMemory::crisisJustBefore([]));
    $this->assertNull(ReplyMemory::crisisJustBefore([$divorce]));
    $this->assertNull(ReplyMemory::crisisJustBefore([$crisis, $divorce]), 'The visitor went on with another question.');
    $this->assertNull(ReplyMemory::crisisJustBefore([$divorce, $crisis, $repeated]), 'The numbers were repeated already.');
    $this->assertSame('divorce', ReplyMemory::contextText([$divorce, $crisis, $repeated], $now));
  }

  /**
   * What the visitor wrote in a crisis is not saved.
   */
  public function testACrisisTurnHasNoWords(): void {
    foreach (['crisis', 'immediate_danger', 'dv_emergency', 'child_safety', 'elder_abuse'] as $class) {
      $turn = ReplyMemory::crisisTurn(['class' => $class, 'reason_code' => 'x'], 5);
      $this->assertSame('', $turn['text']);
      $this->assertSame([], ReplyMemory::contextForModel([$turn]));
    }
    foreach (['eviction_emergency', 'scam_active', 'prompt_injection', 'legal_advice'] as $class) {
      $this->assertNull(ReplyMemory::crisisTurn(['class' => $class, 'reason_code' => 'x'], 5));
    }
  }

}
