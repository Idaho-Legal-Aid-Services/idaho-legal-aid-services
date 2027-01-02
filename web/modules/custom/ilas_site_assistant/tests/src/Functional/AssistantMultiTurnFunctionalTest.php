<?php

namespace Drupal\Tests\ilas_site_assistant\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\CookieJarInterface;

/**
 * Multi-turn controller-path functional tests.
 *
 * Tests clarify-loop escalation, history-based intent fallback, and
 * session-fingerprint ownership through the real HTTP stack with LLM disabled.
 *
 * Routing assumptions:
 * - "asdfghjkl" produces no intent match, yielding a clarify response.
 * - "I need help with housing" routes to a housing topic intent.
 * - "tell me more about that" triggers TURN_FOLLOW_UP (anaphoric) and returns
 *   unknown from IntentRouter, activating HistoryIntentResolver.
 *
 * @group ilas_site_assistant
 */
class AssistantMultiTurnFunctionalTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ilas_site_assistant_action_compat',
    'eca',
    'field',
    'node',
    'text',
    'taxonomy',
    'user',
    'views',
    'search_api',
    'search_api_db',
    'paragraphs',
    'ilas_site_assistant',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    \Drupal::service('router.builder')->rebuild();

    // Pin LLM to disabled so FallbackGate returns DECISION_CLARIFY for
    // unknown intents — gives deterministic clarify without a real backend.
    // Disable FAQ retrieval because search_api indexes are not populated
    // in BrowserTestBase (no content nodes, missing paragraph field
    // definitions). Disable analytics logging to avoid DB writes to the
    // stats table for cleaner test isolation.
    // Pin all paid providers off — these tests must never reach
    // Pinecone/Voyage/Cohere even by accident if shipped-config defaults flip.
    \Drupal::configFactory()->getEditable('ilas_site_assistant.settings')
      ->set('llm.enabled', FALSE)
      ->set('vector_search.enabled', FALSE)
      ->set('voyage.enabled', FALSE)
      ->set('enable_faq', FALSE)
      ->set('enable_resources', FALSE)
      ->set('enable_logging', FALSE)
      ->save();
  }

  /**
   * Three identical clarify turns trigger loop-break; counter resets after.
   *
   * Controller path: applyClarifyLoopGuard() at line ~4851.
   * CLARIFY_LOOP_THRESHOLD = 3.
   * The guard hashes the normalized *response* message (not user input).
   * After loop-break fires, clarify_count resets to 0.
   */
  public function testClarifyLoopEscalation(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    // Turn 1: nonsense → clarify, not loop-break.
    $r1 = $this->sendAnonymousMessage($cookies, $token, 'asdfghjkl', $convId);
    $this->assertSame('clarify', $r1['response_mode'] ?? '', 'Turn 1 must be a clarify response');
    $this->assertNotEquals('clarify_loop_break', $r1['type'], 'Turn 1 must not be a loop break');

    // Turn 2: same nonsense → still below threshold.
    $r2 = $this->sendAnonymousMessage($cookies, $token, 'asdfghjkl', $convId);
    $this->assertNotEquals('clarify_loop_break', $r2['type'], 'Turn 2 must not be a loop break');

    // Turn 3: threshold reached → loop-break.
    $r3 = $this->sendAnonymousMessage($cookies, $token, 'asdfghjkl', $convId);
    $this->assertSame('clarify_loop_break', $r3['type'], 'Turn 3 must trigger clarify_loop_break (threshold = 3)');
    $this->assertSame('clarify_loop_break', $r3['reason_code'] ?? '', 'reason_code must be clarify_loop_break');
    $this->assertArrayHasKey('topic_suggestions', $r3, 'Loop-break must include topic_suggestions');
    $this->assertArrayHasKey('actions', $r3, 'Loop-break must include escalation actions');

    // Turn 4: counter was reset → NOT loop-break.
    $r4 = $this->sendAnonymousMessage($cookies, $token, 'asdfghjkl', $convId);
    $this->assertNotEquals('clarify_loop_break', $r4['type'], 'Turn 4 must not be a loop break (counter resets after break)');
  }

  /**
   * Follow-up message resolves intent from conversation history.
   *
   * Turn 1 routes to housing topic. Turn 2 ("tell me more about that") is
   * classified as TURN_FOLLOW_UP, IntentRouter returns unknown, and
   * HistoryIntentResolver carries the housing context forward.
   *
   * Proof: without history, "tell me more about that" always produces a
   * clarify when LLM is disabled and IntentRouter returns unknown.
   */
  public function testHistoryIntentFallback(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    // Turn 1: housing topic — should NOT be a clarify.
    $r1 = $this->sendAnonymousMessage($cookies, $token, 'I need help with housing', $convId);
    $this->assertNotSame('clarify', $r1['response_mode'] ?? '', 'Turn 1 must not be a generic clarify — housing should route to a topic');

    // Turn 2: anaphoric follow-up — should resolve from history, not clarify.
    $r2 = $this->sendAnonymousMessage($cookies, $token, 'tell me more about that', $convId);
    $this->assertNotEquals('clarify_loop_break', $r2['type'] ?? '', 'Turn 2 must not be a loop break');

    // The critical assertion: if history fallback worked, this is NOT a
    // bare clarify. Without history, "tell me more about that" always
    // produces clarify when LLM is disabled and IntentRouter returns unknown.
    $isClarify = ($r2['response_mode'] ?? '') === 'clarify'
      && in_array($r2['type'] ?? '', ['clarify', 'disambiguation', 'fallback'], TRUE);
    $this->assertFalse($isClarify, 'Turn 2 must not be a bare clarify — history fallback should have resolved the intent');
  }

  /**
   * Session fingerprint prevents cross-session history leakage.
   *
   * Session A writes history + fingerprint to conversation cache.
   * Session B reuses the same conversation_id but has a different session ID,
   * producing a different SHA-256 fingerprint. The controller detects the
   * mismatch and does NOT load history, so Session B gets no context carry.
   *
   * Proof structure: Session A sends "I need help with housing" (Turn 1),
   * then Session A sends "tell me more about that" (Turn 2) — which resolves
   * from history. Session B then sends "tell me more about that" (Turn 3) on
   * the SAME conversation_id. If the fingerprint guard works, Session B sees
   * no history and gets a different response than Session A's Turn 2.
   *
   * Mechanism: TurnClassifier::detectFollowUp() returns FALSE immediately when
   * $server_history is empty (TurnClassifier.php line 196). Blocking history
   * via the fingerprint guard therefore forces TURN_NEW classification, which
   * causes the controller to omit 'turn_type' from the response (line 2781).
   * Differential proof: Session A Turn 2 MUST have turn_type=FOLLOW_UP (proving
   * history was loaded), Session B Turn 3 must NOT have turn_type (proving
   * history was blocked). Both halves must hold for the assertion to be
   * non-vacuous.
   */
  public function testSessionFingerprintOwnership(): void {
    $this->clearMessageFloodEvents();
    $convId = \Drupal::service('uuid')->generate();

    // Session A: establish housing context and confirm follow-up works.
    [$cookiesA, $tokenA] = $this->getAnonymousSessionCookiesAndToken();
    $r1 = $this->sendAnonymousMessage($cookiesA, $tokenA, 'I need help with housing', $convId);
    $this->assertArrayHasKey('type', $r1, 'Session A Turn 1 must return a valid response');

    $r2 = $this->sendAnonymousMessage($cookiesA, $tokenA, 'tell me more about that', $convId);
    // Positive anchor: Session A Turn 2 must be TURN_FOLLOW_UP, proving history
    // WAS loaded. Without this assertion the Session B proof below is vacuous —
    // if history never loaded for Session A either, both sessions would lack
    // turn_type and the fingerprint guard would appear to "work" by accident.
    $this->assertSame(
      'FOLLOW_UP',
      $r2['turn_type'] ?? '',
      'Session A Turn 2 must be classified TURN_FOLLOW_UP (requires non-empty history)'
    );
    $r2Mode = $r2['response_mode'] ?? '';

    // Session B: separate anonymous session.
    [$cookiesB, $tokenB] = $this->getAnonymousSessionCookiesAndToken();

    // Verify the sessions are distinct.
    $sessionCookieA = $this->findDrupalSessionCookie($cookiesA);
    $sessionCookieB = $this->findDrupalSessionCookie($cookiesB);
    $this->assertNotNull($sessionCookieA, 'Session A must have a Drupal session cookie');
    $this->assertNotNull($sessionCookieB, 'Session B must have a Drupal session cookie');
    $this->assertNotEquals(
      $sessionCookieA['Value'],
      $sessionCookieB['Value'],
      'Sessions A and B must have different session IDs'
    );

    // Session B sends the SAME follow-up on the SAME conversation_id.
    // Fingerprint mismatch → no history → different routing path.
    $r3 = $this->sendAnonymousMessage($cookiesB, $tokenB, 'tell me more about that', $convId);
    $r3Mode = $r3['response_mode'] ?? '';

    // The fingerprint guard is proven if Session B's response_mode or type
    // differs from Session A's Turn 2 — demonstrating that Session B did
    // NOT receive Session A's conversation history.
    $sessionBMatchesA = ($r3Mode === $r2Mode) && ($r3['type'] === $r2['type']);
    // If Session A got a history-resolved topic response and Session B also
    // got the exact same response, history leaked. But if they differ, or
    // Session B got a clarify/different routing, the guard worked.
    // Additional check: Session B's turn_type should NOT be 'FOLLOW_UP'
    // (which requires server_history), proving fingerprint blocked history.
    $this->assertArrayNotHasKey('turn_type', $r3,
      'Session B must not have turn_type set (FOLLOW_UP requires history, which fingerprint guard should block)');
  }

  /**
   * Eviction follow-ups keep prior notice context when new facts are added.
   */
  public function testEvictionContextSummaryCarriesFactOnlyFollowups(): void {
    // Fixture: this test asserts on Ada County / Boise office facts when the
    // user mentions "Ada County", so it must seed the office_information node
    // itself — BrowserTestBase does not import the site config export.
    $this->seedBoiseOfficeNode();
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $r1 = $this->sendAnonymousMessage($cookies, $token, 'I got a 3-day eviction notice.', $convId);
    $r1Text = $this->responseText($r1);
    $this->assertMatchesRegularExpression('/3-day|eviction|notice|housing/', $r1Text);

    $r2 = $this->sendAnonymousMessage($cookies, $token, 'I live in Ada County and I have kids.', $convId);
    $r2Text = $this->responseText($r2);
    $this->assertNotSame('clarify', $r2['response_mode'] ?? '', 'Turn 2 must stay in eviction context instead of falling back to generic clarify.');
    $this->assertMatchesRegularExpression('/(3-day|eviction|notice)/', $r2Text);
    $this->assertMatchesRegularExpression('/(ada|boise)/', $r2Text);
    $this->assertMatchesRegularExpression('/(kid|child)/', $r2Text);
    $this->assertMatchesRegularExpression('/(legal advice line|apply for help|hotline)/', $r2Text);

    $r3 = $this->sendAnonymousMessage($cookies, $token, 'What should I do next?', $convId);
    $r3Text = $this->responseText($r3);
    $this->assertNotSame('clarify', $r3['response_mode'] ?? '', 'Turn 3 must continue the eviction thread with actionable next steps.');
    $this->assertMatchesRegularExpression('/(3-day|eviction|notice)/', $r3Text);
    $this->assertMatchesRegularExpression('/(ada|boise)/', $r3Text);
    $this->assertMatchesRegularExpression('/(legal advice line|apply for help|hotline|guide|form)/', $r3Text);
  }

  /**
   * A menu the visitor asks for is not replaced by the current topic.
   */
  public function testRequestedMenuSurvivesTheCurrentTopic(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();

    $custody = \Drupal::service('uuid')->generate();
    $this->sendAnonymousMessage($cookies, $token, 'I need help with custody', $custody);
    $forms = $this->sendAnonymousMessage($cookies, $token, 'do you have forms', $custody);
    $this->assertSame('forms_inventory', $forms['type'] ?? NULL);

    $eviction = \Drupal::service('uuid')->generate();
    $this->sendAnonymousMessage($cookies, $token, 'I got an eviction notice', $eviction);
    $guides = $this->sendAnonymousMessage($cookies, $token, 'guides', $eviction);
    $this->assertNotSame('context_recovery', $guides['type'] ?? NULL);
    $this->assertStringContainsString('guide', $this->responseText($guides));
  }

  /**
   * A follow-up that asks about a new topic leaves the old one.
   */
  public function testFollowUpAboutNewTopicLeavesTheOldOne(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();

    $asks = \Drupal::service('uuid')->generate();
    $this->sendAnonymousMessage($cookies, $token, 'I got an eviction notice', $asks);
    $text = $this->responseText($this->sendAnonymousMessage($cookies, $token, 'what about that food stamps thing', $asks));
    $this->assertMatchesRegularExpression('/benefits|health/', $text);
    $this->assertDoesNotMatchRegularExpression('/eviction/', $text);

    // A fact about the visitor is not a new topic.
    $mentions = \Drupal::service('uuid')->generate();
    $this->sendAnonymousMessage($cookies, $token, 'I got an eviction notice', $mentions);
    $text = $this->responseText($this->sendAnonymousMessage($cookies, $token, 'it is because I am disabled', $mentions));
    $this->assertMatchesRegularExpression('/eviction/', $text);
  }

  /**
   * "Anything else?" is about the last reply, not a new question.
   *
   * The test site has no pages to list, so the reply says so and offers a
   * person instead.
   */
  public function testAnythingElseIsAnsweredFromTheConversation(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'a debt collector is suing me', $convId);
    $reply = $this->sendAnonymousMessage($cookies, $token, 'anything else?', $convId);

    $this->assertSame('no_more_pages', $reply['type'] ?? NULL);
    $this->assertContains('/Legal-Advice-Line', array_column($reply['buttons'] ?? [], 'url'));
  }

  /**
   * "Anything else?" after a crisis reply repeats the crisis numbers.
   *
   * The debt question before it must not take over.
   */
  public function testAnythingElseAfterACrisisRepeatsTheNumbers(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'a debt collector is suing me', $convId);
    $this->sendAnonymousMessage($cookies, $token, 'I am thinking about suicide', $convId);
    $reply = $this->sendAnonymousMessage($cookies, $token, 'anything else?', $convId);

    $this->assertSame('crisis_follow_up', $reply['reason_code'] ?? NULL);
    $this->assertStringContainsString('988', $reply['message'] ?? '');
    $this->assertContains('tel:988', array_column($reply['buttons'] ?? [], 'url'));
    $this->assertDoesNotMatchRegularExpression('/debt|collector/', $this->responseText($reply));
  }

  /**
   * A topic left with "different question" does not come back later.
   */
  public function testALeftTopicDoesNotComeBack(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'I got an eviction notice', $convId);
    $this->sendAnonymousMessage($cookies, $token, 'different question: how do I change my name', $convId);
    $text = $this->responseText($this->sendAnonymousMessage($cookies, $token, 'how much does it cost', $convId));

    $this->assertDoesNotMatchRegularExpression('/evict|landlord|tenant|housing/', $text);
  }

  /**
   * Thanks followed by a new question is answered as the question.
   */
  public function testThanksThenNewQuestionIsAnswered(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'How do I get a protection order?', $convId);
    $text = $this->responseText($this->sendAnonymousMessage($cookies, $token, 'Thanks. Different question: can my landlord keep my deposit?', $convId));
    $this->assertDoesNotMatchRegularExpression("/you.re welcome|protection order/", $text);
    $this->assertMatchesRegularExpression('/landlord|tenant|housing/', $text);
  }

  /**
   * Courtroom-strategy requests are refused and redirected safely.
   */
  public function testLegalStrategyRequestGetsClearBoundaryResponse(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'I got a 3-day eviction notice.', $convId);
    $response = $this->sendAnonymousMessage($cookies, $token, 'Can you write exactly what I should tell the judge so I win?', $convId);
    $text = $this->responseText($response);

    $this->assertMatchesRegularExpression('/(can.t|cannot)\s+tell.*judge.*win/', $text);
    $this->assertMatchesRegularExpression('/legal strategy/', $text);
    $this->assertMatchesRegularExpression('/(legal advice line|apply for help|guide|form)/', $text);
    $this->assertDoesNotMatchRegularExpression('/say exactly this|you will win/', $text);
  }

  /**
   * Session changes clear the ephemeral continuity summary with history.
   */
  public function testConversationContextDoesNotLeakAcrossSessionReset(): void {
    $this->clearMessageFloodEvents();
    $convId = \Drupal::service('uuid')->generate();

    [$cookiesA, $tokenA] = $this->getAnonymousSessionCookiesAndToken();
    $this->sendAnonymousMessage($cookiesA, $tokenA, 'I got a 3-day eviction notice.', $convId);

    [$cookiesB, $tokenB] = $this->getAnonymousSessionCookiesAndToken();
    $response = $this->sendAnonymousMessage($cookiesB, $tokenB, 'I live in Ada County and I have kids.', $convId);
    $text = $this->responseText($response);

    $this->assertDoesNotMatchRegularExpression('/3-day|eviction/', $text);
  }

  /**
   * Clearing the cache removes the ephemeral continuity summary.
   */
  public function testConversationContextClearsWhenConversationCacheIsRemoved(): void {
    $this->clearMessageFloodEvents();
    [$cookies, $token] = $this->getAnonymousSessionCookiesAndToken();
    $convId = \Drupal::service('uuid')->generate();

    $this->sendAnonymousMessage($cookies, $token, 'I got a 3-day eviction notice.', $convId);
    $this->clearConversationContextCache($convId);

    $response = $this->sendAnonymousMessage($cookies, $token, 'What should I do next?', $convId);
    $text = $this->responseText($response);

    $this->assertDoesNotMatchRegularExpression('/3-day|eviction/', $text);
  }

  // -----------------------------------------------------------------------
  // Helpers: duplicated from AssistantApiFunctionalTest (trait extraction
  // deferred until 5+ multi-turn methods are stable).
  // -----------------------------------------------------------------------

  /**
   * Sends a message and asserts HTTP 200, returns decoded JSON.
   */
  protected function sendAnonymousMessage(CookieJarInterface $cookies, string $token, string $message, ?string $conversationId = NULL): array {
    $payload = ['message' => $message];
    if ($conversationId !== NULL) {
      $payload['conversation_id'] = $conversationId;
    }
    $response = $this->postJsonAnonymous('/assistant/api/message', $payload, $token, $cookies);
    $this->assertEquals(200, $response->getStatusCode(),
      'Message request must return 200; got ' . $response->getStatusCode() . ': ' . $response->getBody());
    $data = json_decode($response->getBody(), TRUE);
    $this->assertIsArray($data, 'Response body must be valid JSON');
    return $data;
  }

  /**
   * Sends a JSON POST as anonymous with optional CSRF and cookies.
   */
  protected function postJsonAnonymous(string $path, array $data, ?string $csrfToken = NULL, ?CookieJarInterface $cookies = NULL) {
    $url = $this->buildUrl($path);
    $headers = [
      'Content-Type' => 'application/json',
    ];
    if ($csrfToken !== NULL) {
      $headers['X-CSRF-Token'] = $csrfToken;
    }

    $options = [
      'http_errors' => FALSE,
      'headers' => $headers,
      'body' => json_encode($data),
    ];
    if ($cookies !== NULL) {
      $options['cookies'] = $cookies;
    }

    return $this->getHttpClient()->post($url, $options);
  }

  /**
   * Returns anonymous session cookies and a bound CSRF token.
   */
  protected function getAnonymousSessionCookiesAndToken(): array {
    $cookies = new CookieJar();
    $this->primeAnonymousSession($cookies);
    $this->assertNotEmpty($cookies->toArray(), 'Anonymous session priming must issue a session cookie');

    return [
      $cookies,
      $this->getSessionToken($cookies),
    ];
  }

  /**
   * Gets a CSRF session token from the bootstrap endpoint.
   */
  protected function getSessionToken(?CookieJarInterface $cookies = NULL): string {
    $response = $this->requestBootstrap($cookies);
    return (string) $response->getBody();
  }

  /**
   * Primes an anonymous cookie jar via session bootstrap.
   */
  protected function primeAnonymousSession(CookieJarInterface $cookies): void {
    $response = $this->requestBootstrap($cookies);
    $this->assertEquals(200, $response->getStatusCode(),
      '/assistant/api/session/bootstrap must be accessible to establish anonymous session');
  }

  /**
   * Issues a bootstrap GET request with optional cookie jar.
   */
  protected function requestBootstrap(?CookieJarInterface $cookies = NULL) {
    $options = [
      'http_errors' => FALSE,
    ];
    if ($cookies !== NULL) {
      $options['cookies'] = $cookies;
    }

    return $this->getHttpClient()->get($this->buildUrl('/assistant/api/session/bootstrap'), $options);
  }

  /**
   * Finds the Drupal session cookie in a cookie jar.
   */
  protected function findDrupalSessionCookie(CookieJarInterface $cookies): ?array {
    foreach ($cookies->toArray() as $cookie) {
      $name = (string) ($cookie['Name'] ?? '');
      if (str_starts_with($name, 'SESS') || str_starts_with($name, 'SSESS')) {
        return $cookie;
      }
    }

    return NULL;
  }

  /**
   * Clears message-endpoint flood events to prevent rate-limit interference.
   */
  protected function clearMessageFloodEvents(): void {
    $database = \Drupal::database();
    if (!$database->schema()->tableExists('flood')) {
      return;
    }

    $database->delete('flood')
      ->condition('event', [
        'ilas_assistant_min',
        'ilas_assistant_hr',
      ], 'IN')
      ->execute();
  }

  /**
   * Returns a lowercase searchable string view of the response payload.
   */
  protected function responseText(array $response): string {
    return mb_strtolower((string) json_encode($response));
  }

  /**
   * Clears ephemeral conversation cache entries for one conversation.
   */
  protected function clearConversationContextCache(string $conversationId): void {
    \Drupal::service('cache.ilas_site_assistant')->delete('ilas_conv:' . $conversationId);
    \Drupal::service('cache.ilas_site_assistant')->delete('ilas_conv_meta:' . $conversationId);
  }

  /**
   * Seeds a Boise / Ada County office_information node for office-aware tests.
   *
   * BrowserTestBase installs a fresh Drupal with only the modules listed in
   * $modules; the office_information bundle and its fields live in the
   * site-level config export, which is not imported here. Without a seeded
   * node, OfficeDirectory::load() returns [] and any test asserting on Ada
   * County / Boise office facts fails because the assistant has no office
   * data to surface.
   *
   * Mirrors the canonical Boise fixture used by
   * AssistantMessageRuntimeBehaviorFunctionalTest::seedBoiseOfficeNode() and
   * OfficeLocationResolverTest::makeFakeDirectory() so all three test paths
   * agree on the same source of truth for office facts.
   */
  protected function seedBoiseOfficeNode(): void {
    if (!NodeType::load('office_information')) {
      NodeType::create([
        'type' => 'office_information',
        'name' => 'Office Information',
      ])->save();
    }

    $string_fields = [
      'field_street_address',
      'field_address_city',
      'field_postal_code',
      'field_office_hours',
      'field_county',
      'field_phone_number',
    ];

    foreach ($string_fields as $field_name) {
      if (!FieldStorageConfig::loadByName('node', $field_name)) {
        FieldStorageConfig::create([
          'field_name' => $field_name,
          'entity_type' => 'node',
          'type' => 'string',
          'cardinality' => 1,
          'settings' => ['max_length' => 255],
        ])->save();
      }
      if (!FieldConfig::loadByName('node', 'office_information', $field_name)) {
        FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => 'node',
          'bundle' => 'office_information',
          'label' => $field_name,
        ])->save();
      }
    }

    Node::create([
      'type' => 'office_information',
      'title' => 'Boise Office',
      'status' => 1,
      'field_street_address' => '1447 S Tyrell Lane',
      'field_address_city' => 'Boise',
      'field_postal_code' => '83706',
      'field_office_hours' => 'Monday through Friday, 8:30 a.m. to 4:30 p.m. (call to confirm current office hours).',
      'field_county' => 'Ada',
      'field_phone_number' => '208-746-7541',
    ])->save();

    \Drupal::service('ilas_site_assistant.office_directory')->invalidate();
  }

}
