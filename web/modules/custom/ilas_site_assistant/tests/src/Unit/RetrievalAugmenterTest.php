<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\FaqIndex;
use Drupal\ilas_site_assistant\Service\ResourceFinder;
use Drupal\ilas_site_assistant\Service\RetrievalAugmenter;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit tests for the retrieve-first RetrievalAugmenter service.
 */
#[Group('ilas_site_assistant')]
final class RetrievalAugmenterTest extends TestCase {

  /**
   * Default retrieve_first settings used by most cases.
   */
  private const DEFAULT_SETTINGS = [
    'enabled' => TRUE,
    'max_results' => 3,
    'intent_types' => self::CONFIGURED_TYPES,
  ];

  /**
   * The types both settings files list.
   */
  private const CONFIGURED_TYPES = [
    'navigation',
    'topic',
    'service_area',
    'eligibility',
    'apply_cta',
    'services',
    'services_overview',
    'escalation',
    'high_risk',
    'office_location',
  ];

  /**
   * Reply types about reaching ILAS: searched for only with a topic.
   */
  private const REACHING_ILAS_TYPES = [
    'navigation',
    'apply_cta',
    'eligibility',
    'services',
    'services_overview',
    'office_location',
  ];

  /**
   * Builds an augmenter with the given settings and resource results.
   */
  private function buildAugmenter(
    ?array $settings = self::DEFAULT_SETTINGS,
    array $resource_results = [],
    ?\Throwable $resource_exception = NULL,
    ?string $degraded_reason = NULL,
  ): RetrievalAugmenter {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('retrieve_first')->willReturn($settings);

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->with('ilas_site_assistant.settings')->willReturn($config);

    $faq_index = $this->createMock(FaqIndex::class);

    $resource_finder = $this->createMock(ResourceFinder::class);
    if ($resource_exception !== NULL) {
      $resource_finder->method('findResources')->willThrowException($resource_exception);
    }
    else {
      $resource_finder->method('findResources')->willReturn($resource_results);
    }
    $resource_finder->method('getLastRetrievalDegradedReason')->willReturn($degraded_reason);

    return new RetrievalAugmenter($config_factory, $faq_index, $resource_finder, new NullLogger(), new TopIntentsPack());
  }

  /**
   * Builds a resource-style result item.
   */
  private static function resourceItem(string $id, string $url, string $title = 'Resource'): array {
    return [
      'id' => $id,
      'title' => $title,
      'url' => $url,
      'type' => 'resource',
      'source' => 'document_media',
      'source_class' => 'resource_lexical',
      'score' => 100,
    ];
  }

  /**
   * Augmentation is skipped when the kill-switch is off.
   */
  public function testAppliesFalseWhenDisabled(): void {
    $augmenter = $this->buildAugmenter(['enabled' => FALSE] + self::DEFAULT_SETTINGS);
    $this->assertFalse($augmenter->applies(['type' => 'topic']));
  }

  /**
   * Missing retrieve_first config disables augmentation.
   */
  public function testAppliesFalseWhenConfigMissing(): void {
    $augmenter = $this->buildAugmenter(NULL);
    $this->assertFalse($augmenter->applies(['type' => 'topic']));
  }

  /**
   * Responses that already carry results are never re-augmented.
   */
  public function testAppliesFalseWhenResultsAlreadyPresent(): void {
    $augmenter = $this->buildAugmenter();
    $this->assertFalse($augmenter->applies([
      'type' => 'topic',
      'results' => [self::resourceItem('1', 'https://example.org/a')],
    ]));
  }

  /**
   * Retrieval-backed response types stay out of scope.
   */
  public function testAppliesFalseForUnlistedType(): void {
    $augmenter = $this->buildAugmenter();
    $this->assertFalse($augmenter->applies(['type' => 'faq']));
    $this->assertFalse($augmenter->applies(['type' => 'resources']));
    $this->assertFalse($augmenter->applies([]));
  }

  /**
   * Configured template-only types are eligible.
   */
  public function testAppliesTrueForConfiguredTemplateTypes(): void {
    $augmenter = $this->buildAugmenter();
    foreach (['topic', 'service_area', 'escalation', 'high_risk'] as $type) {
      $this->assertTrue($augmenter->applies(['type' => $type]), "Type {$type} must be eligible");
    }
  }

  /**
   * A reply about reaching ILAS gets results only when it is about a topic.
   *
   * "Call the Legal Advice Line", "Our offices" or "How to apply" has no
   * topic, so the search would run on the visitor's sentence alone and
   * attach whatever shares a word with it.
   */
  public function testReplyAboutReachingIlasNeedsATopic(): void {
    $augmenter = $this->buildAugmenter();

    foreach (self::REACHING_ILAS_TYPES as $type) {
      $reply = ['type' => $type];

      $this->assertFalse($augmenter->applies($reply), "$type: no intent, no topic");
      $this->assertFalse($augmenter->applies($reply, ['type' => 'hotline']), "$type: an intent without a topic");
      $this->assertFalse($augmenter->applies($reply, ['type' => 'offices', 'area' => '  ', 'matched_synonym' => '']), "$type: blank hints are no topic");

      $this->assertTrue($augmenter->applies($reply, ['area' => 'housing']), "$type: a service area is a topic");
      $this->assertTrue($augmenter->applies($reply, ['matched_synonym' => 'tenant rights']), "$type: a matched topic term is a topic");
      $this->assertTrue($augmenter->applies($reply + ['topic' => ['name' => 'Eviction']]), "$type: the reply's own topic");
      $this->assertTrue($augmenter->applies($reply + ['topic_name' => 'Custody']), "$type: the reply's topic name");
    }
  }

  /**
   * A legal topic named in the question is a topic, whatever the reply.
   *
   * "How do I apply for guardianship of my grandchild" is answered with the
   * apply reply and "Where is your divorce guide?" with a page link; both
   * questions are about a legal topic, and the search is run on it.
   */
  #[DataProvider('questionsNamingATopic')]
  public function testQuestionNamingALegalTopicIsSearchedFor(string $type, string $question, string $term): void {
    $augmenter = $this->buildAugmenter(resource_results: [self::resourceItem('1', 'https://example.org/a')]);

    $this->assertTrue($augmenter->applies(['type' => $type], ['type' => 'apply_for_help'], $question));

    $query = (new \ReflectionMethod($augmenter, 'buildTopicalQuery'))->invoke($augmenter, ['type' => $type], ['type' => 'apply_for_help'], $question);
    $this->assertStringContainsStringIgnoringCase($term, $query);
  }

  /**
   * Questions that name a legal topic: reply type, question, topic term.
   */
  public static function questionsNamingATopic(): array {
    return [
      'apply for guardianship' => ['apply_cta', 'how do i apply for guardianship of my grandchild in idaho', 'guardianship'],
      'divorce guide' => ['navigation', 'Where is your divorce guide?', 'divorce'],
      'qualify, eviction' => ['eligibility', 'Do I qualify for help with my eviction?', 'eviction'],
    ];
  }

  /**
   * A question about reaching ILAS that names no legal topic is not searched.
   *
   * The apply reply once carried Social Security, Medicaid and Personal
   * Safety as its sources: the search ran on "how do I apply for help".
   */
  #[DataProvider('questionsNamingNoTopic')]
  public function testQuestionNamingNoLegalTopicIsNotSearchedFor(string $type, string $question): void {
    $augmenter = $this->buildAugmenter();

    $this->assertFalse($augmenter->applies(['type' => $type], ['type' => 'apply_for_help'], $question), $question);
  }

  /**
   * Questions about reaching ILAS: reply type and question.
   */
  public static function questionsNamingNoTopic(): array {
    return [
      'apply' => ['apply_cta', 'How do I apply for help?'],
      'qualify' => ['eligibility', 'Do I qualify?'],
      'advice line number' => ['navigation', 'What is the Legal Advice Line number?'],
      'advice line hours' => ['navigation', 'What are the hours for the Legal Advice Line?'],
      'offices' => ['navigation', 'Where are your offices?'],
      'one office' => ['office_location', 'What is the Boise office address?'],
      'donate' => ['navigation', 'How can I donate?'],
      'about' => ['services_overview', 'Tell me about Idaho Legal Aid'],
      'email' => ['navigation', 'What is your email address?'],
      'dropped call' => ['navigation', 'I called and got disconnected'],
    ];
  }

  /**
   * Both settings files list the same types, and the rule is in code.
   */
  public function testSettingsFilesListTheSameTypes(): void {
    $module = dirname(__DIR__, 3);
    $files = [
      'install config' => $module . '/config/install/ilas_site_assistant.settings.yml',
      'exported site config' => dirname($module, 4) . '/config/ilas_site_assistant.settings.yml',
    ];
    foreach ($files as $name => $path) {
      $settings = Yaml::parseFile($path);
      $this->assertSame(self::CONFIGURED_TYPES, $settings['retrieve_first']['intent_types'] ?? NULL, "retrieve_first.intent_types in the $name");
    }

    $topic_only = (new \ReflectionClassConstant(RetrievalAugmenter::class, 'TOPIC_HINT_REQUIRED_TYPES'))->getValue();
    $this->assertEqualsCanonicalizing(self::REACHING_ILAS_TYPES, $topic_only);
  }

  /**
   * Augmentation attaches results without replacing the message.
   */
  public function testAugmentAttachesResultsWithoutTouchingMessage(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [self::resourceItem('r1', 'https://idaholegalaid.org/legal-help/health', 'SSI Benefits Guide')],
    );
    $response = [
      'type' => 'navigation',
      'message' => "Here's our health legal help page.",
    ];
    $augmented = $augmenter->augment($response, ['type' => 'navigation'], 'I need help with SSI benefits.');

    $this->assertSame("Here's our health legal help page.", $augmented['message']);
    $this->assertTrue($augmented['retrieval_supplemented']);
    $this->assertCount(1, $augmented['results']);
    $this->assertSame('SSI Benefits Guide', $augmented['results'][0]['title']);
  }

  /**
   * FAQ and resource results merge deduplicated and capped.
   */
  public function testAugmentMergesFaqAndResourcesDeduplicatedAndCapped(): void {
    $resources = [
      self::resourceItem('r1', 'https://idaholegalaid.org/a'),
      self::resourceItem('r2', 'https://idaholegalaid.org/b'),
      self::resourceItem('r3', 'https://idaholegalaid.org/c'),
    ];
    $faq = [
      ['id' => 'faq_1', 'title' => 'FAQ one', 'url' => 'https://idaholegalaid.org/a', 'source_class' => 'faq_lexical'],
      ['id' => 'faq_2', 'title' => 'FAQ two', 'url' => 'https://idaholegalaid.org/faq-two', 'source_class' => 'faq_lexical'],
    ];
    $augmenter = $this->buildAugmenter(self::DEFAULT_SETTINGS, $resources);
    $augmented = $augmenter->augment(
      ['type' => 'topic', 'message' => 'Topic page.'],
      ['type' => 'topic'],
      'Where can I read about eviction?',
      $faq,
    );

    // FAQ leads (non-resource query); duplicate URL /a dropped; capped at 3.
    $this->assertCount(3, $augmented['results']);
    $this->assertSame('faq_1', $augmented['results'][0]['id']);
    $this->assertSame('faq_2', $augmented['results'][1]['id']);
    $this->assertSame('r2', $augmented['results'][2]['id']);
  }

  /**
   * Document-style queries put resource results first.
   */
  public function testAugmentResourceLeadingForDocumentQueries(): void {
    $resources = [self::resourceItem('r1', 'https://idaholegalaid.org/forms/custody')];
    $faq = [['id' => 'faq_1', 'title' => 'FAQ', 'url' => 'https://idaholegalaid.org/faq', 'source_class' => 'faq_lexical']];
    $augmenter = $this->buildAugmenter(self::DEFAULT_SETTINGS, $resources);
    $augmented = $augmenter->augment(
      ['type' => 'disambiguation', 'message' => 'Which topic?'],
      ['type' => 'disambiguation'],
      'I need custody forms.',
      $faq,
    );

    $this->assertSame('r1', $augmented['results'][0]['id']);
    $this->assertSame('faq_1', $augmented['results'][1]['id']);
  }

  /**
   * Zero-match retrieval still records a provable attempt.
   */
  public function testAugmentRecordsAttemptEvenWithoutMatches(): void {
    $augmenter = $this->buildAugmenter(self::DEFAULT_SETTINGS, []);
    $response = ['type' => 'navigation', 'message' => 'Nav.'];
    $augmented = $augmenter->augment($response, ['type' => 'navigation'], 'anything at all');

    $this->assertArrayNotHasKey('results', $augmented);
    $this->assertArrayNotHasKey('retrieval_supplemented', $augmented);
    // Retrieval ran — the attempt must be provable even with zero matches.
    $this->assertTrue($augmented['retrieval_attempted']);
    // A healthy retrieval that found nothing is a content gap, not an outage.
    $this->assertArrayNotHasKey('_retrieval_degraded', $augmented);
  }

  /**
   * ResourceFinder swallows its own failures; its reason must be carried.
   */
  public function testEmptyResultsFromDegradedRetrievalAreFlagged(): void {
    $augmenter = $this->buildAugmenter(self::DEFAULT_SETTINGS, [], NULL, 'lexical_search_failed');
    $augmented = $augmenter->augment(['type' => 'topic', 'message' => 'Topic.'], ['type' => 'topic_housing'], 'rent help');

    $this->assertSame('lexical_search_failed', $augmented['_retrieval_degraded']);
    $this->assertArrayNotHasKey('results', $augmented);
  }

  /**
   * A degraded retrieval that still found results needs no flag.
   */
  public function testDegradedRetrievalWithResultsIsNotFlagged(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [self::resourceItem('r1', '/resources/a')],
      NULL,
      'vector_backoff_active',
    );
    $augmented = $augmenter->augment(['type' => 'topic', 'message' => 'Topic.'], ['type' => 'topic_housing'], 'rent help');

    $this->assertCount(1, $augmented['results']);
    $this->assertArrayNotHasKey('_retrieval_degraded', $augmented);
  }

  /**
   * Retrieval exceptions fail open, flagged so a refusal can name the cause.
   */
  public function testAugmentFailsOpenOnRetrievalException(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [],
      new \RuntimeException('index unavailable'),
    );
    $response = ['type' => 'service_area', 'message' => 'Area page.'];
    $augmented = $augmenter->augment($response, ['type' => 'service_area', 'area' => 'housing'], 'I am behind on my mortgage.');

    $this->assertSame($response + ['_retrieval_degraded' => \RuntimeException::class], $augmented);
  }

  /**
   * Refusal-style safety classes get no escalation retrieval.
   */
  public function testEscalationQueryForRefusalClassIsNull(): void {
    $augmenter = $this->buildAugmenter();
    $this->assertNull($augmenter->escalationQueryFor([
      'class' => 'dv_emergency',
      'requires_refusal' => TRUE,
    ]));
  }

  /**
   * Non-emergency classes get no escalation retrieval.
   */
  public function testEscalationQueryForNonEmergencyClassIsNull(): void {
    $augmenter = $this->buildAugmenter();
    $this->assertNull($augmenter->escalationQueryFor([
      'class' => 'wrongdoing',
      'requires_refusal' => FALSE,
    ]));
  }

  /**
   * Informational emergencies map to curated retrieval queries.
   */
  public function testEscalationQueryForEmergencyClasses(): void {
    $augmenter = $this->buildAugmenter();
    $this->assertSame(
      'eviction notice tenant rights',
      $augmenter->escalationQueryFor(['class' => 'eviction_emergency', 'requires_refusal' => FALSE]),
    );
    $this->assertSame(
      'protection order domestic violence',
      $augmenter->escalationQueryFor(['class' => 'dv_emergency', 'requires_refusal' => FALSE]),
    );
  }

  /**
   * Escalation retrieval honors the intent_types config.
   */
  public function testEscalationQueryDisabledWhenEscalationTypeNotConfigured(): void {
    $settings = self::DEFAULT_SETTINGS;
    $settings['intent_types'] = ['navigation', 'topic'];
    $augmenter = $this->buildAugmenter($settings);
    $this->assertNull($augmenter->escalationQueryFor(['class' => 'dv_emergency', 'requires_refusal' => FALSE]));
  }

  /**
   * Escalation augmentation is additive to safety copy.
   */
  public function testAugmentEscalationAttachesResultsAdditively(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [self::resourceItem('r1', 'https://idaholegalaid.org/protection-order', 'Protection Order Guide')],
    );
    $response_data = [
      'type' => 'escalation',
      'message' => 'If you are in danger, call 911.',
      'actions' => [['label' => 'Call 911', 'url' => 'tel:911']],
    ];
    $augmented = $augmenter->augmentEscalation($response_data, [
      'class' => 'dv_emergency',
      'requires_refusal' => FALSE,
    ]);

    $this->assertSame('If you are in danger, call 911.', $augmented['message']);
    $this->assertSame($response_data['actions'], $augmented['actions']);
    $this->assertCount(1, $augmented['results']);
    $this->assertTrue($augmented['retrieval_supplemented']);
  }

  /**
   * Refusals pass through escalation augmentation unchanged.
   */
  public function testAugmentEscalationLeavesRefusalUntouched(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [self::resourceItem('r1', 'https://idaholegalaid.org/x')],
    );
    $response_data = ['type' => 'refusal', 'message' => 'I cannot help with that.'];
    $augmented = $augmenter->augmentEscalation($response_data, [
      'class' => 'wrongdoing',
      'requires_refusal' => TRUE,
    ]);

    $this->assertSame($response_data, $augmented);
  }

  /**
   * Escalation augmentation fails open on retrieval errors.
   */
  public function testAugmentEscalationFailsOpenOnException(): void {
    $augmenter = $this->buildAugmenter(
      self::DEFAULT_SETTINGS,
      [],
      new \RuntimeException('pinecone timeout'),
    );
    $response_data = ['type' => 'escalation', 'message' => 'Urgent help copy.'];
    $augmented = $augmenter->augmentEscalation($response_data, [
      'class' => 'eviction_emergency',
      'requires_refusal' => FALSE,
    ]);

    $this->assertSame($response_data, $augmented);
  }

}
