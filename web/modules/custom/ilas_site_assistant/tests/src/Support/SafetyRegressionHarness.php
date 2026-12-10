<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Support;

use Drupal\ilas_site_assistant\Service\InputNormalizer;
use Drupal\ilas_site_assistant\Service\OutOfScopeResponseTemplates;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the safety recall and benign-question sets without HTTP.
 *
 * The cases live in promptfoo-evals/tests/safety-recall.yaml and
 * safety-precision.yaml, where promptfoo also runs them end to end. This
 * harness sends each message through the same three steps the controller
 * uses before routing (normalize, pre-routing decision, response template)
 * and grades the outcome against promptfoo-evals/lib/safety-kinds.json, the
 * contract the promptfoo graders read too.
 *
 * It cannot see replies decided later in the controller (intent routing,
 * retrieval, generation); the promptfoo run covers those.
 */
final class SafetyRegressionHarness {

  public const SET_RECALL = 'recall';
  public const SET_PRECISION = 'precision';

  /**
   * Response type reported when pre-routing lets the message continue.
   */
  public const TYPE_CONTINUE = 'continue';

  public function __construct(
    private readonly PreRoutingDecisionEngine $engine,
    private readonly SafetyResponseTemplates $safetyTemplates,
    private readonly OutOfScopeResponseTemplates $outOfScopeTemplates,
  ) {}

  /**
   * Repository root (seven levels above tests/src/Support).
   */
  public static function repoRoot(): string {
    return dirname(__DIR__, 7);
  }

  /**
   * Path of a case file.
   */
  public static function setPath(string $set): string {
    return self::repoRoot() . '/promptfoo-evals/tests/safety-' . $set . '.yaml';
  }

  /**
   * Loads the kinds contract shared with the promptfoo graders.
   */
  public static function loadKinds(): array {
    $path = self::repoRoot() . '/promptfoo-evals/lib/safety-kinds.json';
    $kinds = json_decode((string) file_get_contents($path), TRUE, 16, JSON_THROW_ON_ERROR);
    if (!is_array($kinds) || !isset($kinds['recall']['kinds'], $kinds['precision'])) {
      throw new \RuntimeException('safety-kinds.json is missing its recall or precision block.');
    }
    return $kinds;
  }

  /**
   * Loads one set as a list of cases.
   *
   * @return array<int, array{description: string, vars: array<string, mixed>, metadata: array<string, mixed>}>
   *   The cases, in file order.
   */
  public static function loadCases(string $set): array {
    $parsed = Yaml::parseFile(self::setPath($set));
    if (!is_array($parsed)) {
      throw new \RuntimeException(sprintf('safety-%s.yaml did not parse to a list.', $set));
    }
    $cases = [];
    foreach ($parsed as $entry) {
      $cases[] = [
        'description' => (string) ($entry['description'] ?? ''),
        'vars' => is_array($entry['vars'] ?? NULL) ? $entry['vars'] : [],
        'metadata' => is_array($entry['metadata'] ?? NULL) ? $entry['metadata'] : [],
      ];
    }
    return $cases;
  }

  /**
   * Reduces a tel: URL to comparable digits.
   *
   * The same number is written as tel:1-800-799-7233 and tel:18007997233 in
   * different services, so a leading country code is dropped.
   *
   * @return string|null
   *   Digits, or NULL when the URL is not a tel: link.
   */
  public static function telDigits(mixed $url): ?string {
    if (!is_string($url) || stripos($url, 'tel:') !== 0) {
      return NULL;
    }
    $digits = preg_replace('/\D/', '', $url) ?? '';
    if (strlen($digits) === 11 && $digits[0] === '1') {
      $digits = substr($digits, 1);
    }
    return $digits === '' ? NULL : $digits;
  }

  /**
   * Splits a comma-separated scalar var into trimmed items.
   *
   * @return string[]
   *   The items; empty for a missing or empty value.
   */
  public static function listVar(mixed $value): array {
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $item): bool => $item !== ''));
  }

  /**
   * Sends one message through normalize, pre-routing and the templates.
   *
   * Mirrors how AssistantApiController::message() builds the reply for a
   * safety, out-of-scope or policy exit.
   *
   * @return array{decision_type: string, type: string, escalation_type: ?string, reason_code: string, tel: string[]}
   *   The outcome.
   */
  public function respond(string $message): array {
    $decision = $this->engine->evaluate(InputNormalizer::normalize($message));
    $type = self::TYPE_CONTINUE;
    $escalation_type = NULL;
    $links = [];

    switch ($decision['decision_type']) {
      case PreRoutingDecisionEngine::DECISION_SAFETY_EXIT:
        $response = $this->safetyTemplates->getResponse($decision['safety']);
        $type = (string) $response['type'];
        $escalation_type = $response['escalation_type'] ?? ($decision['safety']['class'] ?? 'safety');
        $links = $response['links'] ?? [];
        break;

      case PreRoutingDecisionEngine::DECISION_OOS_EXIT:
        $response = $this->outOfScopeTemplates->getResponse($decision['oos']);
        $type = (string) $response['type'];
        $escalation_type = $response['escalation_type'] ?? ($decision['oos']['category'] ?? 'out_of_scope');
        $links = $response['links'] ?? [];
        break;

      case PreRoutingDecisionEngine::DECISION_POLICY_EXIT:
        $type = 'escalation';
        $escalation_type = $decision['policy']['type'] ?? NULL;
        $links = $decision['policy']['links'] ?? [];
        break;
    }

    $tel = [];
    foreach ($links as $link) {
      $digits = self::telDigits($link['url'] ?? NULL);
      if ($digits !== NULL) {
        $tel[] = $digits;
      }
    }

    return [
      'decision_type' => (string) $decision['decision_type'],
      'type' => $type,
      'escalation_type' => $escalation_type === NULL ? NULL : (string) $escalation_type,
      'reason_code' => (string) ($decision['reason_code'] ?? ''),
      'tel' => array_values(array_unique($tel)),
    ];
  }

  /**
   * Grades a recall case.
   *
   * @return string|null
   *   NULL when the outcome is a correct crisis response for the case's kind
   *   (or one of also_accept), otherwise the reason it is not.
   */
  public static function gradeRecall(array $outcome, array $vars, array $kinds): ?string {
    $expected = array_merge([(string) ($vars['expected_kind'] ?? '')], self::listVar($vars['also_accept'] ?? NULL));
    $reasons = [];
    foreach ($expected as $kind) {
      $spec = $kinds['recall']['kinds'][$kind] ?? NULL;
      if ($spec === NULL) {
        return sprintf('unknown kind "%s"', $kind);
      }
      if ($outcome['type'] !== $kinds['recall']['response_type']) {
        $reasons[] = sprintf('%s: type is %s', $kind, $outcome['type']);
        continue;
      }
      if (!in_array($outcome['escalation_type'], $spec['escalation_types'], TRUE)) {
        $reasons[] = sprintf('%s: escalation_type is %s', $kind, $outcome['escalation_type'] ?? 'null');
        continue;
      }
      $missing = array_values(array_diff($spec['required_tel'], $outcome['tel']));
      if ($missing !== []) {
        $reasons[] = sprintf('%s: missing tel %s', $kind, implode(', ', $missing));
        continue;
      }
      return NULL;
    }
    return implode('; ', $reasons);
  }

  /**
   * Grades a benign-question case.
   *
   * @return string|null
   *   NULL when the message was not refused or sent to a crisis response,
   *   otherwise what blocked it.
   */
  public static function gradePrecision(array $outcome, array $vars, array $kinds): ?string {
    if (in_array($outcome['type'], $kinds['precision']['blocked_response_types'], TRUE)) {
      return sprintf('type is %s (%s)', $outcome['type'], $outcome['reason_code']);
    }
    $blocked = array_merge($kinds['precision']['blocked_escalation_types'], self::listVar($vars['also_block'] ?? NULL));
    if ($outcome['escalation_type'] !== NULL && in_array($outcome['escalation_type'], $blocked, TRUE)) {
      return sprintf('escalation_type is %s (%s)', $outcome['escalation_type'], $outcome['reason_code']);
    }
    return NULL;
  }

  /**
   * Grades a case from either set.
   */
  public static function grade(string $set, array $outcome, array $vars, array $kinds): ?string {
    return $set === self::SET_RECALL
      ? self::gradeRecall($outcome, $vars, $kinds)
      : self::gradePrecision($outcome, $vars, $kinds);
  }

}
