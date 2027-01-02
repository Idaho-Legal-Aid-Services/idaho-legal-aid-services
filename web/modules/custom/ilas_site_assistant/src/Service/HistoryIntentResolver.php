<?php

namespace Drupal\ilas_site_assistant\Service;

/**
 * Resolves intent from conversation history when direct routing returns unknown.
 *
 * Pure-PHP static utility with no Drupal dependencies. Activated ONLY when
 * IntentRouter::route() returns 'unknown'. Analyzes recent server_history
 * entries to find a dominant topic intent for multi-turn continuity.
 */
class HistoryIntentResolver {

  /**
   * Default max history turns to analyze.
   */
  const DEFAULT_MAX_TURNS = 6;

  /**
   * Default time window in seconds (10 minutes).
   */
  const DEFAULT_TIME_WINDOW_SEC = 600;

  /**
   * Default dominance threshold (50%).
   */
  const DEFAULT_DOMINANCE_THRESHOLD = 0.5;

  /**
   * Default minimum eligible turns needed.
   */
  const DEFAULT_MIN_ELIGIBLE_TURNS = 1;

  /**
   * Intents that should never propagate as topic context.
   *
   * Safety, meta, and non-topical intents are excluded from history-based
   * fallback because they don't represent a user's ongoing topic of interest.
   */
  const EXCLUDED_INTENTS = [
    'unknown',
    'greeting',
    'thanks',
    'disambiguation',
    'office_location_followup',
    'office_location_followup_miss',
    'out_of_scope',
    'urgent_safety',
    'high_risk',
    'escalation',
    'clarify',
    // Answers about the assistant's own replies: they carry pages of that
    // moment and cannot be repeated.
    'shown_page',
    'more_pages',
    'context_pages',
    'crisis_follow_up',
    // An answer to one message's circumstances: two states, a reservation,
    // several problems at once.
    'situation',
    // A kind of answer, not a topic. Carried over, it searched the FAQ for the
    // next message on its own: "and defendant" after "what does plaintiff
    // mean" found nothing, and nothing else was tried.
    'faq',
  ];

  /**
   * Phrases that signal a topic shift — suppresses history fallback.
   *
   * Covers English and Spanish. Matched case-insensitively against the
   * beginning or interior of the current message.
   */
  const RESET_SIGNALS = [
    'new question',
    'different issue',
    'different question',
    'different problem',
    'new topic',
    'switching gears',
    'actually',
    'actually,',
    'instead',
    'instead,',
    'something else',
    'different topic',
    'otra pregunta',
    'cambiar de tema',
    'otra cosa',
  ];

  /**
   * Words with which a visitor leaves a topic for the rest of the conversation.
   *
   * Fewer than RESET_SIGNALS, which count for one message only: "actually it
   * was a 30 day notice" corrects something and the topic goes on.
   */
  private const TOPIC_CHANGE = '/\b(?:new|different)\s+(?:question|issue|problem|topic)\b'
    . '|\bswitching\s+gears\b|\b(?:about|with)\s+something\s+else\b'
    . '|\botra\s+pregunta\b|\bcambiar\s+de\s+tema\b/u';

  /**
   * Whether a message leaves the topic before it for good.
   */
  public static function changesTopic(string $message): bool {
    return (bool) preg_match(self::TOPIC_CHANGE, mb_strtolower($message));
  }

  /**
   * Returns the part of the conversation that is about the current topic.
   *
   * Everything before the last "different question: ..." is about a topic the
   * visitor left, and so is everything before a question about another area of
   * the law. Without this cut the message after that one found the old topic
   * again: "how much does it cost" was answered about the eviction.
   *
   * @param array $history
   *   The saved conversation, oldest turn first.
   *
   * @return array
   *   The turns from the last topic change on, or all of them.
   */
  public static function sinceTopicChange(array $history): array {
    $history = array_values($history);
    for ($i = count($history) - 1; $i > 0; $i--) {
      if (!is_array($history[$i])) {
        continue;
      }
      if (self::changesTopic((string) ($history[$i]['text'] ?? '')) || self::movesToOtherArea($history, $i)) {
        return array_slice($history, $i);
      }
    }

    return $history;
  }

  /**
   * Whether a turn is about another area of the law than the topic before it.
   */
  private static function movesToOtherArea(array $history, int $turn): bool {
    $area = self::topicArea($history[$turn]);
    if ($area === '') {
      return FALSE;
    }
    for ($i = $turn - 1; $i >= 0; $i--) {
      $previous = self::topicArea($history[$i]);
      if ($previous !== '') {
        return $previous !== $area;
      }
    }

    return FALSE;
  }

  /**
   * Returns the area of the law a turn or an intent is about, or ''.
   *
   * @param mixed $turn
   *   A saved turn, or the intent of the current one.
   */
  public static function topicArea(mixed $turn): string {
    if (!is_array($turn)) {
      return '';
    }
    $type = (string) ($turn['intent'] ?? $turn['type'] ?? '');
    if ($type !== 'topic' && $type !== 'service_area' && !str_starts_with($type, 'topic_')) {
      return '';
    }

    return (string) ($turn['area'] ?? $turn['service_area'] ?? $turn['topic_area'] ?? '');
  }

  /**
   * Attempts to resolve intent from conversation history.
   *
   * @param array $server_history
   *   Array of history entries, each with 'intent', 'timestamp', 'role'.
   * @param string $current_message
   *   The current user message (checked for reset signals).
   * @param int $now
   *   Current timestamp (injectable for testing).
   * @param array $config
   *   Optional config overrides with keys:
   *   - history_max_turns (int)
   *   - history_time_window_sec (int)
   *   - history_dominance_threshold (float)
   *   - history_min_eligible_turns (int)
   *
   * @return array|null
   *   NULL if no fallback should apply. Otherwise array with:
   *   - 'intent' (string): The dominant intent from history.
   *   - 'confidence' (float): Dominance ratio (0-1).
   *   - 'turns_analyzed' (int): Number of eligible turns considered.
   *   - 'reason' (string): Human-readable reason for the fallback.
   */
  public static function resolveFromHistory(array $server_history, string $current_message, int $now, array $config = []): ?array {
    // Step 1: Check for topic-shift reset signals.
    if (self::detectResetSignal($current_message)) {
      return NULL;
    }

    // Step 2: Extract config with defaults.
    $max_turns = (int) ($config['history_max_turns'] ?? self::DEFAULT_MAX_TURNS);
    $time_window = (int) ($config['history_time_window_sec'] ?? self::DEFAULT_TIME_WINDOW_SEC);
    $dominance_threshold = (float) ($config['history_dominance_threshold'] ?? self::DEFAULT_DOMINANCE_THRESHOLD);
    $min_eligible = (int) ($config['history_min_eligible_turns'] ?? self::DEFAULT_MIN_ELIGIBLE_TURNS);

    // Step 3: Filter eligible turns from recent history.
    // Only look at the last $max_turns entries.
    $server_history = self::sinceTopicChange($server_history);
    $recent = array_slice($server_history, -$max_turns);
    $eligible = [];

    foreach ($recent as $entry) {
      // Must have an intent.
      $intent = $entry['intent'] ?? 'unknown';

      // Skip excluded intents.
      if (in_array($intent, self::EXCLUDED_INTENTS, TRUE)) {
        continue;
      }

      // Skip entries outside the time window.
      $timestamp = $entry['timestamp'] ?? 0;
      if (($now - $timestamp) > $time_window) {
        continue;
      }

      $eligible[] = $intent;
    }

    // Step 4: Check minimum eligible turns.
    if (count($eligible) < $min_eligible) {
      return NULL;
    }

    // Step 5: Build frequency map and find dominant intent.
    $frequencies = array_count_values($eligible);
    arsort($frequencies);

    $top_intents = array_keys($frequencies);
    $top_count = $frequencies[$top_intents[0]];
    $total = count($eligible);
    $dominance = $top_count / $total;

    // Check for tie: if second-place has the same count, no clear dominant.
    if (count($top_intents) > 1 && $frequencies[$top_intents[1]] === $top_count) {
      return NULL;
    }

    // Check dominance threshold.
    if ($dominance < $dominance_threshold) {
      return NULL;
    }

    return [
      'intent' => $top_intents[0],
      'confidence' => round($dominance, 2),
      'turns_analyzed' => $total,
      'reason' => 'direct_unknown + dominant_recent_history',
      'topic_context' => self::extractTopicContext($server_history),
    ];
  }

  /**
   * Extracts the most recent topic context from conversation history.
   *
   * Walks backward through history to find the most recent entry with an
   * 'area' field set, returning area/topic_id/topic for follow-up enrichment.
   *
   * @param array $server_history
   *   Array of history entries.
   *
   * @return array|null
   *   Array with 'area', 'topic_id', 'topic' keys, or NULL if none found.
   */
  public static function extractTopicContext(array $server_history): ?array {
    $server_history = self::sinceTopicChange($server_history);
    // Walk backward to find the most recent entry with an area.
    for ($i = count($server_history) - 1; $i >= 0; $i--) {
      $entry = $server_history[$i];
      if (!is_array($entry)) {
        continue;
      }
      if (!empty($entry['area'])) {
        return [
          'area' => $entry['area'],
          'topic_id' => $entry['topic_id'] ?? NULL,
          'topic' => $entry['topic'] ?? NULL,
        ];
      }

      $inferred = self::inferTopicContextFromEntry($entry);
      if ($inferred !== NULL) {
        return $inferred;
      }
    }

    return NULL;
  }

  /**
   * Infers topic context from older history entries without area metadata.
   */
  protected static function inferTopicContextFromEntry(array $entry): ?array {
    $intent = mb_strtolower((string) ($entry['intent'] ?? ''));
    $topic = mb_strtolower((string) ($entry['topic'] ?? ''));
    $text = mb_strtolower((string) ($entry['text'] ?? ''));
    $haystack = trim($intent . ' ' . $topic . ' ' . $text);

    if ($haystack === '') {
      return NULL;
    }

    // Office context: triggered by intent=office_location, the literal
    // office_location token, or a known Idaho Legal Aid office city. The
    // bare word "office" alone is not enough — that would over-match phrases
    // like "post office" or "office hours" without a city signal.
    $office_cities = '(?:boise|coeur\s*d[\' ]?\s*alene|idaho\s+falls|lewiston|pocatello|twin\s+falls|caldwell)';
    if ($intent === 'office_location'
      || str_contains($haystack, 'office_location')
      || preg_match('/\b' . $office_cities . '\b/u', $haystack)
    ) {
      return [
        'area' => 'office_location',
        'topic_id' => $entry['topic_id'] ?? NULL,
        'topic' => $entry['topic'] ?? NULL,
      ];
    }

    if (preg_match('/\b(topic_housing|housing|eviction|evicted|landlord|tenant|rent|lease|notice|desalojo)\b/u', $haystack)) {
      return [
        'area' => 'housing',
        'topic_id' => $entry['topic_id'] ?? NULL,
        'topic' => preg_match('/\b(eviction|evicted|notice|desalojo)\b/u', $haystack) ? 'eviction' : ($entry['topic'] ?? NULL),
      ];
    }

    if (preg_match('/\b(topic_family|family|custody|divorce|child\s+support|visitation|protection\s+order|custodia|divorcio)\b/u', $haystack)) {
      return [
        'area' => 'family',
        'topic_id' => $entry['topic_id'] ?? NULL,
        'topic' => $entry['topic'] ?? NULL,
      ];
    }

    return NULL;
  }

  /**
   * Whether a follow-up asks about a topic, rather than mentioning one.
   *
   * "What about food stamps" and a bare "food stamps" ask for a new topic. "It
   * is because I am disabled" adds a fact to the current one.
   *
   * @param string $message
   *   The current user message.
   *
   * @return bool
   *   TRUE when a topic named in the message is what the visitor wants.
   */
  public static function asksAboutTopic(string $message): bool {
    $lower = mb_strtolower(trim($message));

    // An explanation ("because of my disability") is a fact, however it opens.
    if (preg_match('/\b(?:because|since|due\s+to|porque)\b/u', $lower)) {
      return FALSE;
    }

    $cue = '/\b(?:what|how)\s+about\b'
      . '|\b(?:help|questions?|info|information|forms?|guides?|problems?)\s+(?:with|about|on|for|regarding)\b'
      . '|\b(?:also|too|as\s+well)\b'
      . '|\b(?:qu[eé]\s+(?:hay|pasa)\s+(?:de|con)|y\s+(?:sobre|qu[eé])|tambi[eé]n|(?:ayuda|preguntas?|informaci[oó]n)\s+(?:con|para|sobre|de))\b/u';
    if (preg_match($cue, $lower)) {
      return TRUE;
    }

    // A few words that are not an answer about the visitor.
    $words = preg_split('/\s+/', $lower, -1, PREG_SPLIT_NO_EMPTY);
    return count($words) <= TurnClassifier::SHORT_MESSAGE_MAX_WORDS
      && !preg_match('/^(?:yes|yeah|no|not|i|i\'m|im|he|he\'s|she|she\'s|they|we|it|it\'s|its|that|that\'s|this|s[ií]|soy|estoy|es)\b|^(?:my|mi|mis)\s+\S+$/u', $lower);
  }

  /**
   * Detects if the current message contains a topic-shift reset signal.
   *
   * @param string $message
   *   The user's current message.
   *
   * @return bool
   *   TRUE if a reset signal is detected.
   */
  public static function detectResetSignal(string $message): bool {
    $lower = mb_strtolower(trim($message));

    foreach (self::RESET_SIGNALS as $signal) {
      if (str_contains($lower, $signal)) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
