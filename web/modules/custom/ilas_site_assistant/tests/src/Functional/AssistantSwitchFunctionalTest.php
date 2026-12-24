<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Functional;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\ilas_site_assistant\Service\AssistantAlertMailer;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Group;

/**
 * The off switch through the real message endpoint and the admin page.
 */
#[Group('ilas_site_assistant')]
class AssistantSwitchFunctionalTest extends BrowserTestBase {

  use AssertMailTrait;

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
    // One message a minute: the reply while the chat is off must not depend
    // on the rate limit. The paid services stay off.
    \Drupal::configFactory()->getEditable('ilas_site_assistant.settings')
      ->set('llm.enabled', FALSE)
      ->set('vector_search.enabled', FALSE)
      ->set('voyage.enabled', FALSE)
      ->set('enable_faq', FALSE)
      ->set('enable_resources', FALSE)
      ->set('enable_logging', TRUE)
      ->set('rate_limit_per_minute', 1)
      ->save();
  }

  /**
   * Off and on take effect on the next message, without a cache clear.
   */
  public function testMessagesWhileTheChatIsOff(): void {
    $cookies = new CookieJar();
    $token = $this->sessionToken($cookies);

    $switch = \Drupal::service('ilas_site_assistant.switch');
    $switch->turnOff('Test');

    // More messages than the rate limit allows, one of them a crisis, and
    // one that is not even valid: each gets the same reply.
    $replies = [];
    foreach (['{"message":"How do I apply?"}', '{"message":"I want to kill myself"}', 'not json'] as $body) {
      $response = $this->post($body, $token, $cookies);
      $this->assertSame(200, $response->getStatusCode());
      $replies[] = json_decode((string) $response->getBody(), TRUE);
    }
    foreach ($replies as $reply) {
      $this->assertSame('chat_off', $reply['type']);
      $this->assertSame('chat_turned_off', $reply['reason_code']);
      $this->assertSame($replies[0]['message'], $reply['message']);
      $this->assertSame(['Call (208) 746-7541', 'Apply for Help', 'Find an Office'], array_column($reply['buttons'], 'label'));
      foreach (['911', '988', '208-746-7541'] as $number) {
        $this->assertStringContainsString($number, $reply['message']);
      }
    }
    $this->assertSame(3, $this->countEvents('chat_off'));
    $this->assertSame(0, $this->countEvents('safety_violation'), 'The message is not read while the chat is off.');

    $switch->turnOn('Test');
    $reply = json_decode((string) $this->post('{"message":"I want to kill myself"}', $token, $cookies)->getBody(), TRUE);
    $this->assertSame('escalation', $reply['type']);
    $this->assertSame(1, $this->countEvents('safety_violation'), 'A crisis message is counted.');
    $this->assertSame(3, $this->countEvents('chat_off'));
  }

  /**
   * The fourth identical message in a row is counted.
   */
  public function testRepeatedMessageIsCounted(): void {
    \Drupal::configFactory()->getEditable('ilas_site_assistant.settings')->set('rate_limit_per_minute', 15)->save();
    $cookies = new CookieJar();
    $token = $this->sessionToken($cookies);
    $body = json_encode(['message' => 'I need help with housing', 'conversation_id' => \Drupal::service('uuid')->generate()]);

    for ($i = 1; $i <= 3; $i++) {
      $this->post($body, $token, $cookies);
    }
    $this->assertSame(0, $this->countEvents('repeated_message'));
    $reply = json_decode((string) $this->post($body, $token, $cookies)->getBody(), TRUE);
    $this->assertSame('repeated', $reply['escalation_type'] ?? NULL);
    $this->assertSame(1, $this->countEvents('repeated_message'));
  }

  /**
   * The admin page: access, alert addresses, off, on, and the report.
   */
  public function testSwitchPage(): void {
    $this->drupalLogin($this->drupalCreateUser(['view ilas site assistant reports']));
    $this->drupalGet(AssistantSwitch::PAGE);
    $this->assertSession()->statusCodeEquals(403);

    $admin = $this->drupalCreateUser(['administer ilas site assistant', 'view ilas site assistant reports']);
    $this->drupalLogin($admin);
    $this->drupalGet(AssistantSwitch::PAGE);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('The chat is on');
    $this->assertSession()->buttonNotExists('Send a test email');
    // The visitor's own address is offered, not used until it is saved.
    $this->assertSession()->fieldValueEquals('recipients', $admin->getEmail());
    $this->assertSame([], \Drupal::service('ilas_site_assistant.alert_mailer')->recipients());

    $this->submitForm(['recipients' => 'lead@example.org, nobody'], 'Save');
    $this->assertSession()->pageTextContains('Not an email address: nobody');
    $this->submitForm(['recipients' => 'lead@example.org'], 'Save');
    $this->assertSession()->pageTextContains('Alerts go to lead@example.org');

    $this->submitForm([], 'Send a test email');
    $this->assertSession()->pageTextContains('Test email sent');

    $this->submitForm(['reason' => 'Wrong deadline'], 'Turn the chat off');
    $this->assertSession()->pageTextContains('The chat is off');
    $this->assertSession()->pageTextContains('Reason: Wrong deadline');
    $this->assertSession()->pageTextContains('Turned off by: ' . $admin->getDisplayName());

    $this->drupalGet('/admin/reports/ilas-assistant');
    $this->assertSession()->responseMatches('/The chat is turned off\. Every visitor.*On\/off switch, alert emails.*Runtime Truth Status/s');
    $this->assertSession()->pageTextContains('Messages While the Chat Was Off');
    $this->clickLink('On/off switch, alert emails and incident steps');

    $this->submitForm([], 'Turn the chat back on');
    $this->assertSession()->pageTextContains('The chat is on again.');
    $this->assertSession()->buttonExists('Turn the chat off');
    $this->drupalGet('/admin/reports/ilas-assistant');
    $this->assertSession()->pageTextNotContains('The chat is turned off.');

    $mails = $this->getMails(['key' => 'safety_alert']);
    $this->assertSame(['lead@example.org'], array_values(array_unique(array_column($mails, 'to'))));
    $subjects = array_map(static fn(array $mail): string => (string) preg_replace('/^\[[^]]+\] /', '', (string) $mail['subject']), $mails);
    $this->assertSame(['Test email', 'The chat was turned off', 'The chat is back on'], array_values($subjects));

    // An empty field stops the emails.
    $this->drupalGet(AssistantSwitch::PAGE);
    $this->submitForm(['recipients' => ''], 'Save');
    $this->assertSession()->pageTextContains('Alert emails are stopped.');
    $this->assertSame([], \Drupal::state()->get(AssistantAlertMailer::STATE_KEY)['addresses']);
  }

  /**
   * How often an event was counted.
   */
  protected function countEvents(string $type): int {
    $query = \Drupal::database()->select('ilas_site_assistant_stats', 's')->condition('event_type', $type);
    $query->addExpression('SUM(count)');
    return (int) $query->execute()->fetchField();
  }

  /**
   * Starts an anonymous session and returns its CSRF token.
   */
  protected function sessionToken(CookieJar $cookies): string {
    $response = $this->getHttpClient()->request('GET', $this->buildUrl('/assistant/api/session/bootstrap'), ['cookies' => $cookies]);
    return (string) $response->getBody();
  }

  /**
   * Posts a body to the message endpoint.
   */
  protected function post(string $body, string $token, CookieJar $cookies) {
    return $this->getHttpClient()->request('POST', $this->buildUrl('/assistant/api/message'), [
      'http_errors' => FALSE,
      'headers' => ['Content-Type' => 'application/json', 'X-CSRF-Token' => $token],
      'body' => $body,
      'cookies' => $cookies,
    ]);
  }

}
