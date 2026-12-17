<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

/**
 * Decides what a message gets, with identifiers taken out of the way first.
 *
 * The order matters and is the point of this class:
 *
 * 1. The message is judged as typed. If that gives a crisis reply (anything
 *    the safety rules exit on other than "this contains personal details"),
 *    it stands. A person who writes a phone number next to a threat to their
 *    life gets the crisis reply, and nothing is removed first that could
 *    change that.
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

    $is_crisis = ($as_typed['decision_type'] ?? '') === PreRoutingDecisionEngine::DECISION_SAFETY_EXIT
      && ($as_typed['safety']['class'] ?? '') !== SafetyClassifier::CLASS_PII;
    if ($is_crisis) {
      return $unchanged;
    }

    $without = PersonalDetailsRemover::remove($user_message);
    if ($without['removed'] === [] || !self::hasSomethingToAnswer($without['text'])) {
      return $unchanged;
    }

    return [
      'decision' => $engine->evaluate(InputNormalizer::normalize($without['text'])),
      'message' => $without['text'],
      'removed' => $without['removed'],
    ];
  }

  /**
   * Whether a message still asks something once its identifiers are gone.
   *
   * "my ssn is" and "call me at" are what is left of a message that was only
   * an identifier. Two words that are not part of such a lead-in ("when ...
   * hearing") make a question.
   */
  private static function hasSomethingToAnswer(string $text): bool {
    $lead_in = [
      'my', 'is', 'its', 'it', 'the', 'a', 'an', 'and', 'at', 'on', 'of', 'i', 'me', 'you', 'can', 'please',
      'call', 'reach', 'contact', 'email', 'phone', 'number', 'name', 'address', 'ssn', 'social', 'security',
      'case', 'date', 'birth', 'dob', 'live', 'card', 'here',
    ];
    $words = preg_split('/[^\p{L}\p{N}\']+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return count(array_diff($words, $lead_in)) >= 2;
  }

}
