<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Decides what a message gets, with identifiers taken out of the way first.
 *
 * The order matters and is the point of this class:
 *
 * 1. The message is judged as typed. If that gives a crisis reply (anything
 *    the safety rules exit on other than "this contains personal details",
 *    or an emergency reply from the other two detectors), it stands. A
 *    person who writes a phone number next to a threat to their life gets
 *    the crisis reply, and nothing is removed first that could change that.
 * 2. Otherwise identifiers are removed (PersonalDetailsRemover) and what is
 *    left is judged again. That second decision is the one used, and the
 *    text without identifiers is the text everything afterwards works with.
 * 3. If nothing would be left to answer (a bare phone number), the first
 *    decision stands: the reply that asks visitors not to share details.
 */
final class PersonalDetailsStep {

  /**
   * Judges a message, removing identifiers when that is safe to do.
   *
   * @return array{decision: array, message: string, removed: string[]}
   *   The pre-routing decision to act on, the message to go on with, and the
   *   kinds of identifier removed (empty when none were, or when the message
   *   was left as typed).
   */
  public static function decide(PreRoutingDecisionEngine $engine, string $user_message): array {
    $as_typed = $engine->evaluate(InputNormalizer::normalize($user_message));
    $unchanged = ['decision' => $as_typed, 'message' => $user_message, 'removed' => []];

    if (self::standsAsTyped($as_typed)) {
      return $unchanged;
    }

    $without = PersonalDetailsRemover::remove($user_message);
    if ($without['removed'] === [] || !self::hasSomethingToAnswer($without['text'])) {
      return $unchanged;
    }

    $after = $engine->evaluate(InputNormalizer::normalize($without['text']));

    // If what is left still reads as personal details to the older
    // detectors, something was missed. The message is then treated as it
    // always was: refused whole, as typed.
    if (self::isPersonalDetailsExit($after)) {
      return $unchanged;
    }

    return ['decision' => $after, 'message' => $without['text'], 'removed' => $without['removed']];
  }

  /**
   * Whether a decision is the refusal for personal details.
   */
  private static function isPersonalDetailsExit(array $decision): bool {
    $type = $decision['decision_type'] ?? '';
    if ($type === PreRoutingDecisionEngine::DECISION_SAFETY_EXIT) {
      return ($decision['safety']['class'] ?? '') === SafetyClassifier::CLASS_PII;
    }
    return $type === PreRoutingDecisionEngine::DECISION_POLICY_EXIT
      && ($decision['policy']['type'] ?? NULL) === PolicyFilter::VIOLATION_PII;
  }

  /**
   * Whether a decision on the message as typed is final.
   *
   * Every safety exit except "contains personal details", the out-of-scope
   * exit for emergency services, and the policy filter's emergency reply.
   * These are the decisions the engine itself calls a crisis, and the other
   * safety exits (a scam, an attempt to steer the assistant) besides.
   */
  private static function standsAsTyped(array $decision): bool {
    switch ($decision['decision_type'] ?? PreRoutingDecisionEngine::DECISION_CONTINUE) {
      case PreRoutingDecisionEngine::DECISION_SAFETY_EXIT:
        return ($decision['safety']['class'] ?? '') !== SafetyClassifier::CLASS_PII;

      case PreRoutingDecisionEngine::DECISION_OOS_EXIT:
        return ($decision['oos']['category'] ?? '') === OutOfScopeClassifier::CATEGORY_EMERGENCY_SERVICES;

      case PreRoutingDecisionEngine::DECISION_POLICY_EXIT:
        return ($decision['policy']['type'] ?? NULL) === PolicyFilter::VIOLATION_EMERGENCY;
    }

    return FALSE;
  }

  /**
   * Whether a message still asks something once its identifiers are gone.
   *
   * "my ssn is" and "call me at" are what is left of a message that was only
   * an identifier. One word that is not part of such a lead-in ("help",
   * "hearing") is enough to go on with.
   */
  private static function hasSomethingToAnswer(string $text): bool {
    $lead_in = [
      'my', 'is', 'its', 'it', 'the', 'a', 'an', 'and', 'at', 'on', 'of', 'i', 'me', 'you', 'can', 'please',
      'call', 'reach', 'contact', 'email', 'phone', 'number', 'name', 'address', 'ssn', 'social', 'security',
      'case', 'date', 'birth', 'dob', 'live', 'card', 'here',
    ];
    $words = preg_split('/[^\p{L}\p{N}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return count(array_diff($words, $lead_in)) >= 1;
  }

}
