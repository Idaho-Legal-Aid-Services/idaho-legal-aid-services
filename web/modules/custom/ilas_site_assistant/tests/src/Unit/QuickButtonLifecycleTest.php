<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Flood\FloodInterface;
use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\AssistantFlowRunner;
use Drupal\ilas_site_assistant\Service\ConversationContextSummary;
use Drupal\ilas_site_assistant\Service\FallbackGate;
use Drupal\ilas_site_assistant\Service\FallbackTreeEvaluator;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\LlmEnhancer;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\OutOfScopeResponseTemplates;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\QuickButtonPipeline;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Drupal\ilas_site_assistant\Service\SelectionRegistry;
use Drupal\ilas_site_assistant\Service\SelectionStateStore;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use Drupal\Tests\ilas_site_assistant\Support\PassThroughTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require_once __DIR__ . '/controller_test_bootstrap.php';

/**
 * Follows quick buttons from the code that creates them to the final reply.
 *
 * The tests here do not hand-build button lists. They run the real reply
 * builders (every intent, every topic entry in top_intents.yml, every safety,
 * out-of-scope and policy template, every fallback level), send the result
 * through the controller's real exit, and check the rules a user can see:
 * no action twice, no label twice, a limited number, nothing unusable.
 *
 * Because the sweeps read their cases from the real code and config, a
 * button source added later is covered without editing this file.
 */
#[Group('ilas_site_assistant')]
final class QuickButtonLifecycleTest extends TestCase {

  /**
   * Action ids that may exceed the follow-up limit (see the pipeline).
   */
  private const ACCESS_IDS = ['apply', 'hotline', 'online_application'];

  private const SAFETY_TYPES = ['emergency', 'crisis', 'dv_hotline', 'child_protection'];

  private PassThroughTranslation $translation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->translation = new PassThroughTranslation();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->translation);
    $container->set('config.factory', $this->configFactory([]));
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Every intent, with and without search results, gives a clean button set.
   */
  #[DataProvider('intentProvider')]
  public function testEveryIntentReplyHasDistinctButtons(string $intent_type, bool $with_results): void {
    $controller = $this->buildController($with_results);
    $reply = $this->exitReply($controller, $this->processIntent($controller, $this->intentRecord($intent_type), 'I need help with my eviction notice'));

    $this->assertButtonRules($reply, "intent $intent_type" . ($with_results ? ' with results' : ' without results'));
  }

  /**
   * Every intent the reply builder or the controller knows, plus every entry
   * in the topic config, each with and without search results.
   *
   * @return array<string, array{string, bool}>
   *   Cases keyed by a readable name.
   */
  public static function intentProvider(): array {
    $types = array_merge(
      self::caseLabels(dirname(__DIR__, 3) . '/src/Service/ResponseBuilder.php', 'function buildFromIntent', 'function buildServiceAreaActions'),
      self::caseLabels(dirname(__DIR__, 3) . '/src/Controller/AssistantApiController.php', 'function processIntent', 'function enforcePostGenerationSafety'),
      (new TopIntentsPack())->getAllKeys(),
      ['unknown'],
    );
    $types = array_values(array_unique($types));
    sort($types);

    $cases = [];
    foreach ($types as $type) {
      $cases["$type, no results"] = [$type, FALSE];
      $cases["$type, results"] = [$type, TRUE];
    }
    return $cases;
  }

  /**
   * The sweep really reaches the code paths that used to repeat a button.
   *
   * Without this the sweep could pass while testing nothing: it shows that
   * the old lists, drawn the way the widget drew them, repeat a label for
   * replies the sweep covers, and that `buttons` does not.
   */
  public function testSweepCoversRepliesWhoseOldListsRepeatALabel(): void {
    $controller = $this->buildController(FALSE);
    $reply = $this->exitReply($controller, $this->processIntent($controller, $this->intentRecord('eligibility'), 'do I qualify'));

    $this->assertSame(
      ['legal advice line', 'our services'],
      $this->repeatedLabels($this->labelsDrawnFromOldLists($reply)),
      'The eligibility reply lists the advice line and services as links and again as chips.'
    );
    $this->assertSame(
      ['Apply for Help', 'Legal Advice Line', 'Our Services'],
      array_column($reply['buttons'], 'label')
    );
  }

  /**
   * Every safety reply, assembled the way the controller assembles it.
   */
  #[DataProvider('safetyClassProvider')]
  public function testEverySafetyReplyHasDistinctButtons(string $class): void {
    $templates = new SafetyResponseTemplates();
    $templates->setStringTranslation($this->translation);
    $controller = $this->buildController(FALSE);

    $safety_response = $templates->getResponse(['class' => $class, 'reason_code' => 'test_' . $class]);
    // Same assembly as the safety exit in AssistantApiController::message().
    $reply = $this->exitReply($controller, [
      'type' => $safety_response['type'],
      'escalation_type' => $class,
      'message' => $safety_response['message'],
      'links' => $safety_response['links'] ?? [],
      'actions' => $this->invoke($controller, 'getEscalationActions'),
      'reason_code' => 'test_' . $class,
    ]);

    $this->assertButtonRules($reply, "safety class $class");
    $this->assertSafetyContactsKept($safety_response['links'] ?? [], $reply, "safety class $class");
  }

  /**
   * @return array<string, array{string}>
   *   Every SafetyClassifier::CLASS_* value.
   */
  public static function safetyClassProvider(): array {
    $cases = [];
    foreach ((new \ReflectionClass(SafetyClassifier::class))->getConstants() as $name => $value) {
      if (str_starts_with($name, 'CLASS_') && is_string($value)) {
        $cases[$value] = [$value];
      }
    }
    return $cases;
  }

  /**
   * Every out-of-scope reply, with the classifier's own suggestions.
   */
  #[DataProvider('outOfScopeCategoryProvider')]
  public function testEveryOutOfScopeReplyHasDistinctButtons(string $category): void {
    $templates = new OutOfScopeResponseTemplates();
    $templates->setStringTranslation($this->translation);
    $classifier = new OutOfScopeClassifier();
    $controller = $this->buildController(FALSE);

    $oos_response = $templates->getResponse([
      'category' => $category,
      'reason_code' => 'oos_' . $category,
      'suggestions' => $this->invoke($classifier, 'getSuggestions', $category),
    ]);
    // Same assembly as the out-of-scope exit in AssistantApiController::message().
    $reply = $this->exitReply($controller, [
      'type' => $oos_response['type'],
      'response_mode' => $oos_response['response_mode'] ?? 'redirect',
      'message' => $oos_response['message'],
      'links' => $oos_response['links'] ?? [],
      'suggestions' => $oos_response['suggestions'] ?? [],
      'actions' => $this->invoke($controller, 'getEscalationActions'),
      'reason_code' => 'oos_' . $category,
    ]);

    $this->assertButtonRules($reply, "out-of-scope category $category");
  }

  /**
   * @return array<string, array{string}>
   *   Every OutOfScopeClassifier::CATEGORY_* value.
   */
  public static function outOfScopeCategoryProvider(): array {
    $cases = [];
    foreach ((new \ReflectionClass(OutOfScopeClassifier::class))->getConstants() as $name => $value) {
      if (str_starts_with($name, 'CATEGORY_') && is_string($value)) {
        $cases[$value] = [$value];
      }
    }
    return $cases;
  }

  /**
   * Policy replies for messages that trip each kind of policy check.
   */
  public function testPolicyRepliesHaveDistinctButtons(): void {
    $filter = new PolicyFilter($this->configFactory([]));
    $filter->setStringTranslation($this->translation);
    $controller = $this->buildController(FALSE);

    $messages = [
      'I want to kill myself',
      'My husband is beating me and I am in danger right now',
      'I was arrested for a DUI and need a criminal defense lawyer',
      'Should I sign this lease, what should I do?',
      'My social security number is 123-45-6789',
      'This is useless, I want to talk to a real person',
      'What should I say to the judge to win my case?',
    ];

    $seen_types = [];
    foreach ($messages as $message) {
      $result = $filter->check($message);
      if (empty($result['violation']) || empty($result['links'])) {
        continue;
      }
      $seen_types[$result['type']] = TRUE;
      // Same assembly as the policy exit in AssistantApiController::message().
      $reply = $this->exitReply($controller, [
        'type' => 'escalation',
        'escalation_type' => $result['type'],
        'message' => (string) ($result['response'] ?? ''),
        'links' => $result['links'],
        'actions' => $this->invoke($controller, 'getEscalationActions'),
        'reason_code' => 'policy_' . $result['type'],
      ]);
      $this->assertButtonRules($reply, "policy reply for: $message");
    }

    $this->assertGreaterThanOrEqual(3, count($seen_types), 'The messages should trip at least three kinds of policy reply.');
  }

  /**
   * All four levels of the "did not understand" ladder.
   */
  #[DataProvider('fallbackLevelProvider')]
  public function testEveryFallbackLevelHasDistinctButtons(int $level): void {
    $controller = $this->buildController(FALSE);
    $history = array_fill(0, $level - 1, ['role' => 'assistant', 'response_type' => 'fallback', 'intent' => 'unknown']);
    $fallback = FallbackTreeEvaluator::evaluateLevel('unknown', [], $history, new TopIntentsPack(), ilas_site_assistant_get_canonical_urls());

    // Same assembly as the end of AssistantApiController::processIntent().
    $response = [
      'type' => 'fallback',
      'message' => $fallback['message'],
      'primary_action' => $fallback['primary_action'],
      'links' => $fallback['links'],
      'actions' => $this->invoke($controller, 'getEscalationActions'),
    ];
    if (!empty($fallback['suggestions'])) {
      $response['suggestions'] = $fallback['suggestions'];
    }
    $reply = $this->exitReply($controller, $response);

    $this->assertButtonRules($reply, "fallback level $level (evaluator returned level {$fallback['level']})");
  }

  /**
   * @return array<string, array{int}>
   *   Ladder levels 1 to 4.
   */
  public static function fallbackLevelProvider(): array {
    return ['level 1' => [1], 'level 2' => [2], 'level 3' => [3], 'level 4' => [4]];
  }

  /**
   * The deepest ladder level used to draw two buttons twice.
   */
  public function testDeepFallbackNoLongerRepeatsApplyAndHotline(): void {
    $controller = $this->buildController(FALSE);
    $history = array_fill(0, 3, ['role' => 'assistant', 'response_type' => 'fallback', 'intent' => 'unknown']);
    $fallback = FallbackTreeEvaluator::evaluateLevel('unknown', [], $history, new TopIntentsPack(), ilas_site_assistant_get_canonical_urls());
    $this->assertNotEmpty($fallback['suggestions'], 'This case needs a ladder level that offers chips.');

    $reply = $this->exitReply($controller, [
      'type' => 'fallback',
      'message' => $fallback['message'],
      'links' => $fallback['links'],
      'actions' => $this->invoke($controller, 'getEscalationActions'),
      'suggestions' => $fallback['suggestions'],
    ]);

    $this->assertSame(
      ['apply for help', 'call hotline'],
      $this->repeatedLabels($this->labelsDrawnFromOldLists($reply)),
      'Drawn from the old lists, the trio and the chips both offer Apply and the hotline.'
    );
    $this->assertButtonRules($reply, 'deep fallback');
    $this->assertSame(['link', 'link'], array_column(array_slice($reply['buttons'], 0, 2), 'kind'), 'The direct links win over the chips.');
  }

  /**
   * The loop-break reply shows the choices its message promises.
   */
  public function testLoopBreakReplyShowsItsChoices(): void {
    $controller = $this->buildController(FALSE);
    // Same assembly as AssistantApiController::applyClarifyLoopGuard().
    $reply = $this->exitReply($controller, [
      'type' => 'clarify_loop_break',
      'response_mode' => 'clarify',
      'message' => 'Choose one of these options, or contact our Legal Advice Line for direct help.',
      'topic_suggestions' => $this->invoke($controller, 'getClarifyLoopBreakSuggestions'),
      'actions' => $this->invoke($controller, 'getEscalationActions'),
      'reason_code' => 'clarify_loop_break',
    ]);

    $this->assertSame(
      ['Find forms', 'Find guides', 'Apply for help', 'Call Legal Advice Line', 'Give Feedback'],
      array_column($reply['buttons'], 'label')
    );
    $this->assertButtonRules($reply, 'loop break');
  }

  /**
   * An ambiguous question keeps every choice and adds nothing generic.
   */
  public function testAmbiguousQuestionShowsOnlyItsChoices(): void {
    $controller = $this->buildController(FALSE);
    $intent = [
      'type' => 'disambiguation',
      'confidence' => 0.5,
      'question' => 'Are you asking about custody or about child support?',
      'options' => [
        ['label' => 'Custody', 'intent' => 'topic_family_custody'],
        ['label' => 'Child support', 'intent' => 'topic_family_child_support'],
        ['label' => 'Apply for legal help', 'intent' => 'apply_for_help'],
      ],
    ];
    $reply = $this->exitReply($controller, $this->processIntent($controller, $intent, 'custody or support'));

    $this->assertSame(['Custody', 'Child support', 'Apply for legal help'], array_column($reply['buttons'], 'label'));
    $this->assertSame(['menu', 'menu', 'menu'], array_column($reply['buttons'], 'group'));
    $this->assertButtonRules($reply, 'ambiguous question');
  }

  /**
   * A change of subject changes the buttons; nothing carries over.
   */
  public function testChangeOfIntentBetweenTurnsGivesEachTurnItsOwnButtons(): void {
    $controller = $this->buildController(FALSE);

    $first = $this->exitReply($controller, $this->processIntent($controller, $this->intentRecord('eligibility'), 'do I qualify'));
    $second = $this->exitReply($controller, $this->processIntent($controller, $this->intentRecord('forms_inventory'), 'show me forms'));
    $third = $this->exitReply($controller, $this->processIntent($controller, $this->intentRecord('eligibility'), 'do I qualify'));

    $this->assertButtonRules($first, 'turn 1');
    $this->assertButtonRules($second, 'turn 2');
    $this->assertNotSame(array_column($first['buttons'], 'id'), array_column($second['buttons'], 'id'));
    $this->assertSame($first['buttons'], $third['buttons'], 'The same reply gives the same buttons every time.');
  }

  /**
   * Replies recorded from the running site before this change.
   *
   * Each case states what the old lists drew twice (the reproduction) and
   * checks the final list no longer does.
   */
  #[DataProvider('recordedReplyProvider')]
  public function testRecordedRepliesNoLongerRepeatButtons(string $id, array $repeated_before, array $expected_labels): void {
    $recorded = $this->recordedReply($id);
    $this->assertSame(
      $repeated_before,
      $this->repeatedLabels($this->labelsDrawnFromOldLists($recorded)),
      "Reproduction: what the widget drew twice for '$id' before this change."
    );

    $controller = $this->buildController(FALSE);
    $reply = $this->exitReply($controller, $recorded);

    $this->assertSame($expected_labels, array_column($reply['buttons'], 'label'));
    $this->assertButtonRules($reply, "recorded reply $id");
  }

  /**
   * @return array<string, array{string, string[], string[]}>
   *   Fixture id, labels repeated before, labels expected now.
   */
  public static function recordedReplyProvider(): array {
    return [
      'eviction notice' => [
        'eviction_notice',
        ['apply for help'],
        ['Legal Advice Line (Urgent)', 'Apply for Help', 'Call 911 (if in danger)', 'Housing Resources'],
      ],
      'deadline today' => [
        'deadline_today',
        ['apply for help', 'call hotline'],
        ['Apply for Help', 'Call Hotline', 'Give Feedback'],
      ],
      'talk to a person' => [
        'talk_to_person',
        ['apply for help', 'give feedback'],
        ['Legal Advice Line', 'Give Feedback', 'Apply for Help'],
      ],
      'do I qualify' => [
        'eligibility',
        ['legal advice line', 'our services'],
        ['Apply for Help', 'Legal Advice Line', 'Our Services'],
      ],
      'out of scope: three blank chips and Apply twice' => [
        'out_of_scope',
        ['', 'apply for help'],
        ['Idaho State Bar Lawyer Referral', 'Our Services (Civil)', 'Apply for Help', 'Call Hotline'],
      ],
      'loop break: choices promised, none drawn' => [
        'loop_break',
        [],
        ['Find forms', 'Find guides', 'Apply for help', 'Call Legal Advice Line', 'Give Feedback'],
      ],
      'unclear message: a question with no choices has no buttons' => [
        'unclear_message',
        [],
        [],
      ],
      'apply: chips that repeat the method cards are dropped' => [
        'apply',
        [],
        ['Check Eligibility'],
      ],
      'services menu: six choices and one link' => [
        'services_menu',
        [],
        ['Housing', 'Family', 'Consumer', 'Seniors', 'Health & Benefits', 'Civil Rights', 'Apply for Help'],
      ],
      'general help: chips that only repeat the fixed bar are dropped' => [
        'general_help',
        [],
        ['Apply for Help'],
      ],
      'bare topic word: four choices built, none drawn before' => [
        'bare_topic',
        [],
        ['Find Custody forms', 'Read Custody guide', 'Apply for legal help', 'Call Legal Advice Line'],
      ],
    ];
  }

  /**
   * The eviction follow-up reply lists "Apply for Help" once.
   *
   * It used to be the primary action and a secondary action of the same
   * reply.
   */
  public function testEvictionFollowUpOffersApplyOnce(): void {
    $controller = $this->buildController(TRUE);
    $response = $this->invoke(
      $controller,
      'processIntent',
      ['type' => 'service_area', 'area' => 'housing', 'confidence' => 0.9],
      'What are my next steps?',
      [],
      'test-req-id',
      [['role' => 'assistant', 'intent' => 'service_area', 'area' => 'housing']],
      ['current_topic' => 'housing_eviction'],
    );

    $this->assertSame('resources', $response['type'], 'This case must reach the follow-up branch that shows deeper resources.');
    $this->assertStringContainsString('eviction notice', (string) $response['message']);

    $offered = array_merge([$response['primary_action']], $response['secondary_actions']);
    $apply = array_filter($offered, static fn(array $action): bool => ($action['url'] ?? '') === '/apply-for-help');
    $this->assertCount(1, $apply);
    $this->assertSame(['Apply for Help', 'Call Legal Advice Line'], array_map(static fn(array $action): string => (string) $action['label'], $offered));

    // And they are on screen. They used to sit only in two lists the widget
    // never draws: the reply said not to miss a court deadline and showed
    // no way to apply or call.
    $reply = $this->exitReply($controller, $response);
    $this->assertSame(['Apply for Help', 'Call Legal Advice Line'], array_column($reply['buttons'], 'label'));
    $this->assertSame(['link', 'link'], array_column($reply['buttons'], 'kind'));
    $this->assertButtonRules($reply, 'eviction follow-up');
  }

  /**
   * An urgent follow-up shows the call and apply buttons its message names.
   */
  public function testUrgentFollowUpShowsCallAndApply(): void {
    $controller = $this->buildController(TRUE);
    $response = $this->invoke(
      $controller,
      'processIntent',
      ['type' => 'service_area', 'area' => 'family', 'confidence' => 0.9],
      'My hearing is tomorrow',
      [],
      'test-req-id',
      [['role' => 'assistant', 'intent' => 'service_area', 'area' => 'family']],
      [],
    );

    $this->assertStringContainsString('call our Legal Advice Line right away or apply for help now', (string) $response['message']);
    $reply = $this->exitReply($controller, $response);
    $this->assertSame(['Call Legal Advice Line', 'Apply for Help'], array_column($reply['buttons'], 'label'));
    $this->assertButtonRules($reply, 'urgent follow-up');
  }

  /**
   * A follow-up that says "here are some options" shows them.
   *
   * With no resources to list, the reply offers four links. As a navigation
   * reply it used to draw only its page link, so the options were missing.
   */
  public function testFollowUpWithoutResourcesShowsItsOptions(): void {
    $controller = $this->buildController(FALSE);
    $response = $this->invoke(
      $controller,
      'processIntent',
      ['type' => 'service_area', 'area' => 'family', 'confidence' => 0.9],
      'tell me more',
      [],
      'test-req-id',
      [['role' => 'assistant', 'intent' => 'service_area', 'area' => 'family']],
      [],
    );

    $this->assertStringContainsString('Here are some options', (string) $response['message']);
    $this->assertSame([], $this->labelsDrawnFromOldLists($response), 'None of the four options was drawn before.');

    $response['url'] = '/legal-help/family';
    $reply = $this->exitReply($controller, $response);
    $this->assertSame(
      ['Find Family Forms', 'Apply for Help', 'Call Legal Advice Line'],
      array_column($reply['buttons'], 'label'),
      'The link to the area page is the reply\'s own page link already, so it is not repeated.'
    );
    $this->assertButtonRules($reply, 'follow-up without resources');
  }

  /**
   * The advice-line phone link is spelled one way everywhere.
   *
   * Two spellings (tel:208-746-7541 and tel:2087467541) made the same call
   * look like two destinations.
   */
  public function testAdviceLinePhoneLinkHasOneSpelling(): void {
    $spellings = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      if ($file->getExtension() !== 'php') {
        continue;
      }
      preg_match_all("/'(tel:[^']+)'/", (string) file_get_contents($file->getPathname()), $matches);
      foreach ($matches[1] as $link) {
        if (preg_replace('/\D+/', '', $link) === '2087467541') {
          $spellings[$link] = TRUE;
        }
      }
    }

    $this->assertSame(['tel:208-746-7541'], array_keys($spellings));
  }

  /**
   * The assistant page offers each fixed action once.
   *
   * "Apply for Help" and "Call Hotline" are tiles in its quick-actions grid.
   * A footer line used to link both a second time.
   */
  public function testAssistantPageOffersEachFixedActionOnce(): void {
    $module = dirname(__DIR__, 3);

    $controller = (string) file_get_contents($module . '/src/Controller/AssistantPageController.php');
    preg_match_all("/'action' => '([a-z_]+)'/", $controller, $matches);
    $this->assertSame(['forms', 'guides', 'faq', 'apply', 'hotline', 'topics'], $matches[1]);

    $twig = (string) file_get_contents($module . '/templates/assistant-page.html.twig');
    $this->assertStringNotContainsString('canonical_urls.apply', $twig);
    $this->assertStringNotContainsString('canonical_urls.hotline', $twig);
    $this->assertStringNotContainsString('footer-link', $twig);
  }

  /**
   * The widget's tests read real pipeline output, kept in step here.
   *
   * The widget test tests/js/node/assistant-widget-buttons.test.mjs draws the
   * replies in finalized_replies.json. This test fails when that file no
   * longer matches what the pipeline gives the recorded replies. To
   * regenerate it, run this test once with the environment variable
   * UPDATE_QUICK_BUTTON_FIXTURES=1 set.
   */
  public function testFinalizedFixtureMatchesThePipeline(): void {
    $dir = dirname(__DIR__, 2) . '/fixtures/quick_buttons';
    $recorded = json_decode((string) file_get_contents($dir . '/recorded_replies.json'), TRUE, 512, JSON_THROW_ON_ERROR);

    $expected = [
      '_about' => 'Each reply in recorded_replies.json after QuickButtonPipeline::finalize(), with the canonical URLs of tests/src/Unit/controller_test_bootstrap.php. Generated; QuickButtonLifecycleTest fails if it no longer matches the pipeline.',
      'replies' => [],
    ];
    foreach ($recorded['replies'] as $reply) {
      $expected['replies'][] = [
        'id' => $reply['id'],
        'input' => $reply['input'],
        'response' => QuickButtonPipeline::finalize($reply['response'], ilas_site_assistant_get_canonical_urls()),
      ];
    }

    if (getenv('UPDATE_QUICK_BUTTON_FIXTURES') === '1') {
      file_put_contents(
        $dir . '/finalized_replies.json',
        json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
      );
    }

    $this->assertSame(
      $expected,
      json_decode((string) file_get_contents($dir . '/finalized_replies.json'), TRUE, 512, JSON_THROW_ON_ERROR),
      'finalized_replies.json is out of date; see this test\'s comment for how to regenerate it.'
    );
  }

  /**
   * Before this change the loop-break reply drew no buttons at all.
   */
  public function testRecordedLoopBreakReplyDrewNothingBefore(): void {
    $recorded = $this->recordedReply('loop_break');

    $this->assertSame([], $this->labelsDrawnFromOldLists($recorded), 'The widget had no case for this reply type.');
    $this->assertStringContainsString('Choose one of these options', (string) $recorded['message']);
  }

  /**
   * The exit adds `buttons` to replies only, and still strips internal keys.
   */
  public function testExitFinalizesRepliesAndLeavesOtherPayloadsAlone(): void {
    $controller = $this->buildController(FALSE);

    $reply = $this->exitReply($controller, [
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply']],
      'actions' => $this->invoke($controller, 'getEscalationActions'),
      '_grounded' => TRUE,
    ]);
    $this->assertSame(['Apply for Help', 'Call Hotline', 'Give Feedback'], array_column($reply['buttons'], 'label'));
    $this->assertCount(3, $reply['actions'], 'The old lists are returned unchanged.');
    $this->assertArrayNotHasKey('_grounded', $reply);
    $this->assertArrayNotHasKey('_debug', $reply);

    $error = $this->exitReply($controller, ['error' => 'You have reached the hourly limit.', 'type' => 'rate_limit']);
    $this->assertArrayNotHasKey('buttons', $error);

    $suggest = $this->exitReply($controller, ['suggestions' => [['label' => 'Housing', 'action' => 'topic_housing']]]);
    $this->assertArrayNotHasKey('buttons', $suggest);
  }

  /**
   * The exit is the pipeline: both give the same list for the same reply.
   */
  public function testExitUsesThePipeline(): void {
    $controller = $this->buildController(FALSE);
    $recorded = $this->recordedReply('eviction_notice');

    $this->assertSame(
      QuickButtonPipeline::build($recorded, ilas_site_assistant_get_canonical_urls())['buttons'],
      $this->exitReply($controller, $recorded)['buttons']
    );
  }

  /**
   * An authorised debug reply says where each button came from and why.
   */
  public function testDebugReplyExplainsEveryButtonDecision(): void {
    $controller = $this->buildController(FALSE);
    $reply = $this->exitReply($controller, $this->recordedReply('eviction_notice') + ['_debug' => ['intent_selected' => 'x']]);

    $decisions = [];
    foreach ($reply['_debug']['buttons'] as $entry) {
      $this->assertSame(['source', 'id', 'label', 'kind', 'decision'], array_keys($entry));
      $decisions[$entry['source'] . ':' . $entry['label']] = $entry['decision'];
    }
    $this->assertSame('kept', $decisions['links:Apply for Help']);
    $this->assertSame('duplicate_of:apply', $decisions['actions:Apply for Help']);
    $this->assertSame('duplicate_of:hotline', $decisions['actions:Call Hotline']);
    $this->assertSame('cap', $decisions['actions:Give Feedback']);
  }

  /**
   * Conversation memory records what was offered, not what was only built.
   */
  public function testMemoryRecordsTheButtonsActuallyOffered(): void {
    $summary = new ConversationContextSummary();
    $built_not_shown = [
      'type' => 'fallback',
      'response_mode' => 'clarify',
      'message' => 'Could you describe your legal issue?',
      'primary_action' => ['label' => 'Apply for Legal Help', 'url' => '/apply-for-help'],
      'secondary_actions' => [['label' => 'Find Forms', 'url' => '/forms']],
    ];

    $before = $summary->summarizeTurn('hm', ['type' => 'clarify'], $built_not_shown, []);
    $this->assertSame(['apply', 'forms'], $before['last_offered_actions'], 'Without `buttons`, the older lists are read as before.');

    $finalized = QuickButtonPipeline::finalize($built_not_shown, ilas_site_assistant_get_canonical_urls());
    $after = $summary->summarizeTurn('hm', ['type' => 'clarify'], $finalized, ['last_offered_actions' => ['hotline']]);
    $this->assertSame(['hotline'], $after['last_offered_actions'], 'Nothing was offered this turn, so the earlier offer stands.');

    $offered = QuickButtonPipeline::finalize($this->recordedReply('eviction_notice'), ilas_site_assistant_get_canonical_urls());
    $with_buttons = $summary->summarizeTurn('eviction', ['type' => 'high_risk'], $offered, []);
    $this->assertSame(['hotline', 'apply', 'emergency', 'resources'], $with_buttons['last_offered_actions']);
  }

  /**
   * Checks the rules every final button list must meet.
   */
  private function assertButtonRules(array $reply, string $case): void {
    $this->assertArrayHasKey('buttons', $reply, "$case: a reply always carries a buttons list.");
    $this->assertIsList($reply['buttons'], "$case: buttons is a list.");

    $ids = [];
    $labels = [];
    $menu = 0;
    $droppable_next = 0;
    foreach ($reply['buttons'] as $button) {
      $this->assertNotSame('', trim((string) ($button['label'] ?? '')), "$case: a button has a label.");
      $this->assertContains($button['kind'] ?? NULL, ['link', 'ask'], "$case: a button is a link or a question.");
      $this->assertContains($button['group'] ?? NULL, ['menu', 'next'], "$case: a button is a menu choice or a follow-up.");

      if ($button['kind'] === 'link') {
        $this->assertMatchesRegularExpression('#^(/(?!/)|https?://|tel:|mailto:)#i', (string) ($button['url'] ?? ''), "$case: '{$button['label']}' has a usable URL.");
      }
      else {
        $this->assertNotSame('', (string) ($button['action'] ?? ''), "$case: '{$button['label']}' has an action to ask.");
      }

      $id = (string) $button['id'];
      $label = QuickButtonPipeline::labelKey((string) $button['label']);
      $this->assertArrayNotHasKey($id, $ids, "$case: action '$id' is offered twice ('{$button['label']}' and '" . ($ids[$id] ?? '') . "').");
      $this->assertArrayNotHasKey($label, $labels, "$case: label '{$button['label']}' appears twice.");
      $ids[$id] = (string) $button['label'];
      $labels[$label] = TRUE;

      if ($button['group'] === 'menu') {
        $menu++;
      }
      elseif (!$this->mayExceedTheLimit($button)) {
        $droppable_next++;
      }
    }

    $next = count($reply['buttons']) - $menu;
    $limit = $menu > 0 ? QuickButtonPipeline::MAX_NEXT_WITH_MENU : QuickButtonPipeline::MAX_NEXT;
    $this->assertLessThanOrEqual(QuickButtonPipeline::MAX_MENU, $menu, "$case: a menu has at most " . QuickButtonPipeline::MAX_MENU . ' choices.');
    if ($next > $limit) {
      $this->assertSame(0, $droppable_next, "$case: $next follow-up buttons exceed the limit of $limit, and $droppable_next of them are neither safety nor access buttons.");
    }
  }

  /**
   * Whether a button is a safety or access button (never dropped by the cap).
   */
  private function mayExceedTheLimit(array $button): bool {
    $id = (string) ($button['id'] ?? '');
    return in_array($id, self::ACCESS_IDS, TRUE)
      || str_starts_with($id, 'tel:')
      || in_array($button['type'] ?? '', self::SAFETY_TYPES, TRUE);
  }

  /**
   * Every emergency or crisis contact a safety template lists is still there.
   */
  private function assertSafetyContactsKept(array $template_links, array $reply, string $case): void {
    $urls = array_column($reply['buttons'], 'url');
    foreach ($template_links as $link) {
      $url = (string) ($link['url'] ?? '');
      if (str_starts_with($url, 'tel:') || in_array($link['type'] ?? '', self::SAFETY_TYPES, TRUE)) {
        $this->assertContains($url, $urls, "$case: '" . (string) $link['label'] . "' must never be dropped.");
      }
    }
  }

  /**
   * Returns the labels the widget drew from the old per-list fields.
   *
   * This mirrors the per-type drawing in renderAssistantResponse() of
   * js/assistant-widget.js as it was before the single `buttons` group: it is
   * how the reproductions state "this was on screen twice".
   *
   * @return string[]
   *   Lower-cased labels in drawing order; an empty string is a blank button.
   */
  private function labelsDrawnFromOldLists(array $reply): array {
    $type = (string) ($reply['type'] ?? '');
    $drawn = [];
    $add = static function (string $field) use (&$drawn, $reply): void {
      foreach ((array) ($reply[$field] ?? []) as $item) {
        if (is_array($item)) {
          $drawn[] = mb_strtolower(trim((string) ($item['label'] ?? '')));
        }
      }
    };

    $menu_drawn = FALSE;
    if ($type === 'escalation') {
      $add('links');
      $add('actions');
    }
    elseif (in_array($type, ['forms_inventory', 'guides_inventory', 'services_inventory', 'form_finder_clarify', 'guide_finder_clarify'], TRUE)) {
      $add('topic_suggestions');
      $menu_drawn = !empty($reply['topic_suggestions']);
      if (!empty($reply['primary_action']['url'])) {
        $drawn[] = mb_strtolower(trim((string) ($reply['primary_action']['label'] ?? '')));
      }
    }
    elseif ($type === 'fallback') {
      $add('topic_suggestions');
      $menu_drawn = !empty($reply['topic_suggestions']);
      $add('actions');
    }
    elseif (!in_array($type, ['faq', 'resources', 'navigation', 'apply_cta', 'topic', 'services_overview', 'greeting'], TRUE)) {
      $add('links');
    }
    if (!$menu_drawn) {
      $add('suggestions');
    }

    return $drawn;
  }

  /**
   * Returns the labels that appear more than once, sorted.
   *
   * @return string[]
   *   Repeated labels.
   */
  private function repeatedLabels(array $labels): array {
    $repeated = array_keys(array_filter(array_count_values($labels), static fn(int $count): bool => $count > 1));
    sort($repeated);
    return array_map('strval', $repeated);
  }

  /**
   * Loads one reply recorded from the running site before this change.
   */
  private function recordedReply(string $id): array {
    $path = dirname(__DIR__, 2) . '/fixtures/quick_buttons/recorded_replies.json';
    $data = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($data['replies'] as $reply) {
      if ($reply['id'] === $id) {
        return $reply['response'];
      }
    }
    $this->fail("No recorded reply '$id' in $path");
  }

  /**
   * Builds a plausible intent record for an intent type.
   */
  private function intentRecord(string $type): array {
    return [
      'type' => $type,
      'confidence' => 0.9,
      'area' => 'housing',
      'topic' => 'eviction',
      'risk_category' => 'high_risk_dv',
      'category' => 'criminal_defense',
      'question' => 'Which of these fits best?',
      'options' => [
        ['label' => 'Housing help', 'intent' => 'topic_housing'],
        ['label' => 'Find forms', 'intent' => 'forms_finder'],
      ],
      'page' => ['id' => 'faq_1', 'title' => 'Eviction notices', 'url' => '/faq#eviction'],
      'crisis' => ['class' => SafetyClassifier::CLASS_CRISIS, 'reason_code' => 'crisis_suicide'],
      'pages' => [['id' => 'faq_1', 'title' => 'Eviction notices', 'url' => '/faq#eviction']],
    ];
  }

  /**
   * Returns the `case '...'` labels between two markers in a source file.
   *
   * @return string[]
   *   Intent types the code handles.
   */
  private static function caseLabels(string $path, string $from, string $to): array {
    $source = (string) file_get_contents($path);
    $start = strpos($source, $from);
    $end = strpos($source, $to, (int) $start);
    if ($start === FALSE || $end === FALSE) {
      throw new \RuntimeException("Markers '$from' / '$to' not found in $path");
    }
    preg_match_all("/^\s*case '([a-z_]+)':/m", substr($source, $start, $end - $start), $matches);
    return $matches[1];
  }

  /**
   * Sends a reply through the controller's real exit and decodes the result.
   */
  private function exitReply(AssistantApiController $controller, array $response): array {
    $json = $this->invoke($controller, 'jsonResponse', $response);
    return json_decode((string) $json->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Runs the controller's reply builder for an intent.
   */
  private function processIntent(AssistantApiController $controller, array $intent, string $message): array {
    return $this->invoke($controller, 'processIntent', $intent, $message, [], 'test-req-id', [], []);
  }

  /**
   * Calls a non-public method.
   */
  private function invoke(object $object, string $method, mixed ...$args): mixed {
    $reflection = new \ReflectionMethod($object, $method);
    $reflection->setAccessible(TRUE);
    return $reflection->invoke($object, ...$args);
  }

  /**
   * Returns a config factory whose settings answer from the given values.
   */
  private function configFactory(array $values): ConfigFactoryInterface {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key = '') => $values[$key] ?? NULL);
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return $factory;
  }

  /**
   * Builds the controller with the real reply builder and topic config.
   *
   * @param bool $with_results
   *   Whether FAQ and resource search return a result.
   */
  private function buildController(bool $with_results): AssistantApiController {
    $faq = $this->createStub(FaqIndex::class);
    $faq->method('search')->willReturn($with_results ? [[
      'id' => 'faq:1',
      'question' => 'What is an eviction notice?',
      'answer' => 'A notice from your landlord.',
      'url' => '/faq#eviction-notice',
      'source_class' => 'faq_lexical',
    ],
    ] : []);

    $resource_results = $with_results ? [[
      'id' => 'node:42',
      'title' => 'Idaho Tenant Rights',
      'url' => '/legal-help/housing/tenant-rights',
      'source_class' => 'resource_lexical',
    ],
    ] : [];
    $resources = $this->createStub(ResourceFinder::class);
    $resources->method('findResources')->willReturn($resource_results);
    $resources->method('findForms')->willReturn($resource_results);
    $resources->method('findGuides')->willReturn($resource_results);

    $cache = $this->createStub(CacheBackendInterface::class);
    $pack = new TopIntentsPack();

    return new AssistantApiController(
      $this->configFactory([
        'enable_faq' => TRUE,
        'enable_resources' => TRUE,
        'enable_faq_resource_fallthrough' => TRUE,
        'enable_logging' => FALSE,
      ]),
      $this->createStub(IntentRouter::class),
      $faq,
      $resources,
      $this->createStub(PolicyFilter::class),
      $this->createStub(AnalyticsLogger::class),
      $this->createStub(LlmEnhancer::class),
      $this->createStub(FallbackGate::class),
      $this->createStub(FloodInterface::class),
      $cache,
      new NullLogger(),
      assistant_flow_runner: $this->createStub(AssistantFlowRunner::class),
      safety_response_templates: new SafetyResponseTemplates(),
      selection_registry: new SelectionRegistry($pack),
      selection_state_store: new SelectionStateStore($cache),
      top_intents_pack: $pack,
    );
  }

}
