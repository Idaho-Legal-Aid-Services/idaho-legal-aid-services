<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Remembers what the assistant's own replies showed.
 *
 * The conversation history kept what the visitor asked, not what the reply
 * offered, so "tell me about the second one" and "anything else?" had nothing
 * to refer to. Each saved turn now carries the titles and links of the pages
 * its reply listed. They are public pages: nothing the visitor typed is added,
 * and they expire with the conversation (30 minutes).
 *
 * Pure PHP with no Drupal dependencies.
 */
final class ReplyMemory {

  /**
   * How many listed pages are saved per reply.
   */
  public const MAX_SHOWN = 6;

  /**
   * How many turns are described to the language model.
   */
  public const CONTEXT_TURNS = 2;

  /**
   * How many of the visitor's questions are searched together at most.
   */
  private const CONTEXT_QUESTIONS = 3;

  /**
   * Longest message still read as pointing at a listed page.
   *
   * "The second one my landlord gave me was a three day notice" is a story,
   * not a choice.
   */
  private const POINTING_MAX_WORDS = 9;

  /**
   * Words for a position in the list; -1 is the last page.
   */
  private const POSITIONS = [
    'first' => 0,
    '1st' => 0,
    'second' => 1,
    '2nd' => 1,
    'third' => 2,
    '3rd' => 2,
    'fourth' => 3,
    '4th' => 3,
    'fifth' => 4,
    '5th' => 4,
    'sixth' => 5,
    '6th' => 5,
    'last' => -1,
  ];

  /**
   * The field in which each reply type has the pages the chat window lists.
   *
   * Other replies can carry results for their citations, but the visitor does
   * not see them, so they cannot be pointed at.
   */
  private const LISTED_IN = ['faq' => 'results', 'resources' => 'results', 'topic' => 'topic_pages'];

  /**
   * Most words that carry meaning in a message that leans on the last one.
   *
   * "How much can I ask for" has two. "My neighbor keeps parking in my
   * driveway" has four and stands on its own.
   */
  private const LEANING_MAX_WORDS = 3;

  /**
   * Intents of messages that got a safety reply or a refusal.
   *
   * Their words are never searched for and never sent to the language model
   * with a later message.
   */
  private const GUARDED_INTENTS = ['high_risk', 'urgent_safety', 'escalation', 'out_of_scope'];

  /**
   * Intents of messages that say nothing about the visitor's question.
   *
   * "Tell me more about the second one" is not what the conversation is about.
   */
  private const EMPTY_INTENTS = ['greeting', 'thanks', 'shown_page', 'more_pages', 'crisis_follow_up', 'ui_troubleshooting'];

  /**
   * Safety replies about someone in danger.
   *
   * The others are about a topic (an eviction, a scam) or are refusals.
   */
  private const CRISIS_CLASSES = [
    SafetyClassifier::CLASS_CRISIS,
    SafetyClassifier::CLASS_IMMEDIATE_DANGER,
    SafetyClassifier::CLASS_DV_EMERGENCY,
    SafetyClassifier::CLASS_CHILD_SAFETY,
    SafetyClassifier::CLASS_ELDER_ABUSE,
  ];

  /**
   * Returns the pages a reply lists, in the order the visitor sees them.
   *
   * @param array $response
   *   The finished reply.
   *
   * @return array<int, array{id: string, title: string, url: string}>
   *   Up to MAX_SHOWN pages that have both a title and a link.
   */
  public static function shownBy(array $response): array {
    $shown = [];
    $field = self::LISTED_IN[$response['type'] ?? ''] ?? NULL;
    if ($field === NULL) {
      return $shown;
    }
    foreach ((array) ($response[$field] ?? []) as $result) {
      if (!is_array($result)) {
        continue;
      }
      $title = trim(strip_tags((string) ($result['title'] ?? $result['question'] ?? '')));
      $url = trim((string) ($result['url'] ?? $result['source_url'] ?? ''));
      if ($title === '' || $url === '') {
        continue;
      }
      $shown[] = [
        'id' => (string) ($result['id'] ?? $result['paragraph_id'] ?? ''),
        'title' => mb_substr($title, 0, 160),
        'url' => $url,
      ];
      if (count($shown) === self::MAX_SHOWN) {
        break;
      }
    }

    return $shown;
  }

  /**
   * Returns the pages of the most recent reply that listed any.
   */
  public static function lastShown(array $history): array {
    foreach (array_reverse($history) as $turn) {
      if (is_array($turn) && !empty($turn['shown']) && is_array($turn['shown'])) {
        return array_values($turn['shown']);
      }
    }

    return [];
  }

  /**
   * Returns the links listed anywhere in the saved conversation.
   *
   * @return array<string, true>
   *   Links as keys.
   */
  public static function shownUrls(array $history): array {
    $urls = [];
    foreach ($history as $turn) {
      foreach ((array) (is_array($turn) ? ($turn['shown'] ?? []) : []) as $page) {
        if (is_array($page) && !empty($page['url'])) {
          $urls[(string) $page['url']] = TRUE;
        }
      }
    }

    return $urls;
  }

  /**
   * Returns the listed page a message points at by its place, or NULL.
   *
   * "The second one", "tell me more about the first link", "number 3".
   */
  public static function pageAskedFor(string $message, array $history): ?array {
    $shown = self::lastShown($history);
    $lower = mb_strtolower(trim($message));
    if ($shown === [] || count(preg_split('/\s+/u', $lower, -1, PREG_SPLIT_NO_EMPTY)) > self::POINTING_MAX_WORDS) {
      return NULL;
    }

    $position = NULL;
    $noun = '(?:one|link|result|article|page|guide|faq|resource|item|option)';
    $words = implode('|', array_keys(self::POSITIONS));
    if (preg_match('/\b(' . $words . ')\s+' . $noun . '\b(?!\s+(?:i|my|he|she|they|we)\b)/u', $lower, $match)
      || preg_match('/^(?:the\s+)?(' . $words . ')[.!?]*$/u', $lower, $match)) {
      $position = self::POSITIONS[$match[1]];
    }
    elseif (preg_match('/^(?:(?:show\s+me|open|tell\s+me\s+(?:more\s+)?about)\s+)?(?:number|no\.|#)\s*([1-6])[.!?]*$/u', $lower, $match)) {
      $position = (int) $match[1] - 1;
    }
    if ($position === NULL) {
      return NULL;
    }

    return $position === -1 ? $shown[array_key_last($shown)] : ($shown[$position] ?? NULL);
  }

  /**
   * Whether a message asks for more of what was just listed.
   *
   * "Anything else?", "show me more", "do you have any other guides". A whole
   * message only: "what else can I do about the order" is a question.
   */
  public static function asksForMore(string $message): bool {
    $lower = trim(mb_strtolower($message), " \t\n\r\0\x0B.!?");

    return (bool) preg_match(
      '/^(?:(?:ok|okay|and|is there|do you have|have you got|got)\s+)*'
      . '(?:(?:anything|what)\s+else(?:\s+(?:is there|do you have|have you got))?'
      . '|(?:show|give)\s+me\s+(?:some\s+)?(?:more|others?)(?:\s+(?:results?|links?|guides?|articles?|resources?|pages?|options?))?'
      . '|(?:any\s+)?(?:more|other)\s+(?:results?|links?|guides?|articles?|resources?|pages?|options?)'
      . '|more)$/u',
      $lower
    );
  }

  /**
   * Returns the turn to save after a crisis reply, or NULL for other replies.
   *
   * What the visitor wrote is left out: only the kind of reply is needed, and
   * it expires with the conversation.
   *
   * @param array $classification
   *   The SafetyClassifier result.
   * @param int $now
   *   The current time.
   */
  public static function crisisTurn(array $classification, int $now): ?array {
    $class = (string) ($classification['class'] ?? '');
    if (!in_array($class, self::CRISIS_CLASSES, TRUE)) {
      return NULL;
    }

    return [
      'role' => 'user',
      'text' => '',
      'intent' => 'urgent_safety',
      'route_source' => 'safety_exit',
      'timestamp' => $now,
      'response_type' => 'escalation',
      'safety_class' => $class,
      'reason_code' => (string) ($classification['reason_code'] ?? ''),
    ];
  }

  /**
   * Returns the crisis the last reply was about, or NULL.
   *
   * A "thanks" in between does not count. Anything else the visitor asked
   * does, and so does a reply that repeated the numbers already.
   *
   * @return array{class: string, reason_code: string}|null
   *   What SafetyResponseTemplates needs to know of the crisis.
   */
  public static function crisisJustBefore(array $history): ?array {
    foreach (array_reverse($history) as $turn) {
      if (is_array($turn) && in_array($turn['intent'] ?? '', ['greeting', 'thanks'], TRUE)) {
        continue;
      }
      $class = is_array($turn) ? (string) ($turn['safety_class'] ?? '') : '';
      return in_array($class, self::CRISIS_CLASSES, TRUE)
        ? ['class' => $class, 'reason_code' => (string) ($turn['reason_code'] ?? '')]
        : NULL;
    }

    return NULL;
  }

  /**
   * Returns the start of a page's text, ending at a full sentence.
   */
  public static function excerpt(string $text, int $length = 600): string {
    $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(PlainReplyText::withoutTags($text), ENT_QUOTES | ENT_HTML5)));
    if (mb_strlen($text) <= $length) {
      return $text;
    }

    $start = mb_substr($text, 0, $length);
    // The last sentence end that leaves a useful amount of text.
    if (preg_match('/^.{120,}[.!?](?=\s)/us', $start, $match)) {
      return $match[0];
    }

    return rtrim((string) preg_replace('/\s+\S*$/u', '', $start)) . '…';
  }

  /**
   * Whether a message is too short to be searched without the one before it.
   */
  public static function leansOnContext(string $message): bool {
    return count(RetrievalQueryBuilder::contentWords($message)) <= self::LEANING_MAX_WORDS;
  }

  /**
   * Returns the words the conversation is about, for use in a search.
   *
   * The topic when one is known ("eviction", "debt collection"), otherwise
   * the visitor's last questions, back to one that stands on its own.
   *
   * @param array $history
   *   The saved conversation.
   * @param int $now
   *   The current time.
   *
   * @return string
   *   The words, or '' when nothing recent is known.
   */
  public static function contextText(array $history, int $now): string {
    $last = end($history);
    if (!is_array($last) || $now - (int) ($last['timestamp'] ?? 0) > TurnClassifier::FOLLOW_UP_TIME_WINDOW) {
      return '';
    }

    $history = HistoryIntentResolver::sinceTopicChange($history);
    $topic = self::topicWords($history);
    if ($topic !== '') {
      return $topic;
    }

    $questions = [];
    foreach (array_reverse($history) as $turn) {
      $text = is_array($turn) ? trim((string) ($turn['text'] ?? '')) : '';
      if ($text === '' || self::isGuarded($turn) || in_array($turn['intent'] ?? '', self::EMPTY_INTENTS, TRUE)) {
        continue;
      }
      array_unshift($questions, $text);
      if (!self::leansOnContext($text) || count($questions) === self::CONTEXT_QUESTIONS) {
        break;
      }
    }

    return implode(' ', $questions);
  }

  /**
   * Returns the legal topic of the most recent turn that had one, or ''.
   */
  public static function topicWords(array $history): string {
    foreach (array_reverse($history) as $turn) {
      if (!is_array($turn)) {
        continue;
      }
      $words = self::topicOf($turn);
      if ($words !== '') {
        return $words;
      }
    }

    return '';
  }

  /**
   * Returns the legal topic of one turn or intent in words, or ''.
   *
   * The narrow topic when it is known, otherwise the service area.
   */
  public static function topicOf(array $turn): string {
    $topic = trim((string) ($turn['topic'] ?? ''));
    if ($topic === '' && preg_match(
      '/^topic_(?:housing|family|consumer|seniors|health|benefits|civil_rights|employment)_(\w+)$/',
      (string) ($turn['intent'] ?? $turn['type'] ?? ''),
      $match
    )) {
      $topic = $match[1];
    }
    if ($topic === '') {
      $area = (string) ($turn['area'] ?? '');
      $topic = $area === 'office_location' ? '' : $area;
    }

    return mb_strtolower(trim(str_replace('_', ' ', $topic)));
  }

  /**
   * Describes the last turns for the language model that sorts messages.
   *
   * @param array $history
   *   The saved conversation. Its messages had personal details removed
   *   before they were saved.
   *
   * @return array<int, array{visitor: string, reply: string}>
   *   Up to CONTEXT_TURNS turns, oldest first.
   */
  public static function contextForModel(array $history): array {
    $turns = [];
    foreach (array_slice(HistoryIntentResolver::sinceTopicChange($history), -self::CONTEXT_TURNS) as $turn) {
      $visitor = is_array($turn) ? trim((string) ($turn['text'] ?? '')) : '';
      if ($visitor === '' || self::isGuarded($turn)) {
        continue;
      }
      $titles = array_column(array_slice((array) ($turn['shown'] ?? []), 0, 3), 'title');
      $turns[] = [
        'visitor' => $visitor,
        'reply' => $titles !== []
          ? 'listed these pages: ' . implode('; ', $titles)
          : 'kind of reply: ' . ((string) ($turn['response_type'] ?? '') ?: 'unknown'),
      ];
    }

    return $turns;
  }

  /**
   * Whether a turn's own words must not be used again.
   */
  private static function isGuarded(array $turn): bool {
    return in_array($turn['intent'] ?? '', self::GUARDED_INTENTS, TRUE)
      || ($turn['route_source'] ?? '') === 'safety_exit';
  }

}
