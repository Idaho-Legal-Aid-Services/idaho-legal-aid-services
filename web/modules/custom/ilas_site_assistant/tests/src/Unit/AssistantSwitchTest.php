<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\ilas_site_assistant\Service\AssistantAlertMailer;
use Drupal\ilas_site_assistant\Service\AssistantSwitch;
use Drupal\ilas_site_assistant\Service\EnvironmentDetector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the chat's off switch and the emails about it.
 */
#[CoversClass(AssistantSwitch::class)]
#[CoversClass(AssistantAlertMailer::class)]
#[Group('ilas_site_assistant')]
final class AssistantSwitchTest extends TestCase {

  /**
   * What is stored in state.
   */
  private array $storage = [];

  /**
   * The emails sent, as [address, subject, body].
   */
  private array $mail = [];

  /**
   * What the mail system answers; an exception is thrown instead.
   */
  private bool|\Throwable $mailResult = TRUE;

  /**
   * The current time.
   */
  private int $now = 1798000000;

  /**
   * The requests links are built from; empty, as in a cron run.
   */
  private RequestStack $requests;

  /**
   * The Pantheon environment name before the test.
   */
  private string|false $environment;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requests = new RequestStack();
    $this->environment = getenv('PANTHEON_ENVIRONMENT');
    putenv('PANTHEON_ENVIRONMENT=live');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv($this->environment === FALSE ? 'PANTHEON_ENVIRONMENT' : 'PANTHEON_ENVIRONMENT=' . $this->environment);
    parent::tearDown();
  }

  /**
   * An in-memory state service.
   */
  private function state(): StateInterface {
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnCallback(fn($key, $default = NULL) => $this->storage[$key] ?? $default);
    $state->method('set')->willReturnCallback(function ($key, $value): void {
      $this->storage[$key] = $value;
    });
    $state->method('delete')->willReturnCallback(function ($key): void {
      unset($this->storage[$key]);
    });
    return $state;
  }

  /**
   * A mailer that records what it sends.
   */
  private function mailer(): AssistantAlertMailer {
    $manager = $this->createStub(MailManagerInterface::class);
    $manager->method('mail')->willReturnCallback(function ($module, $key, $to, $langcode, $params): array {
      if ($this->mailResult instanceof \Throwable) {
        throw $this->mailResult;
      }
      $this->mail[] = [$to, $params['subject'], $params['body']];
      return ['result' => $this->mailResult];
    });
    return new AssistantAlertMailer($manager, $this->state(), new EnvironmentDetector(), new NullLogger(), $this->requests);
  }

  /**
   * The switch under test.
   */
  private function switch(): AssistantSwitch {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn() => $this->now);
    return new AssistantSwitch($this->state(), $time, $this->mailer(), new NullLogger());
  }

  /**
   * Off, then on again, with an email each time.
   */
  public function testOffAndOn(): void {
    $this->mailer()->saveRecipients(['lead@example.org']);
    $switch = $this->switch();
    $this->assertFalse($switch->isOff());

    $this->assertTrue($switch->turnOff('Site lead', '  Wrong deadline given  '));
    $this->assertTrue($switch->isOff());
    $this->assertSame(['since' => $this->now, 'by' => 'Site lead', 'reason' => 'Wrong deadline given'], $switch->offRecord());

    $this->assertTrue($switch->turnOn('Site lead'));
    $this->assertFalse($switch->isOff());
    $this->assertNull($switch->offRecord());

    $this->assertSame(['[Aila] The chat was turned off', '[Aila] The chat is back on'], array_column($this->mail, 1));
    $this->assertStringContainsString('Wrong deadline given', $this->mail[0][2]);
    $this->assertStringContainsString(AssistantSwitch::PAGE, $this->mail[0][2]);
  }

  /**
   * Turning it off twice keeps who did it first, and emails once.
   */
  public function testSecondOffChangesNothing(): void {
    $this->mailer()->saveRecipients(['lead@example.org']);
    $switch = $this->switch();
    $switch->turnOff('First', 'one');
    $this->now += 60;
    $this->assertFalse($switch->turnOff('Second', 'two'));
    $this->assertSame('First', $switch->offRecord()['by']);
    $this->assertCount(1, $this->mail);
    $this->assertTrue($switch->turnOn('First'));
    $this->assertFalse($switch->turnOn('First'));
    $this->assertCount(2, $this->mail);
  }

  /**
   * The switch works when the mail system does not.
   */
  public function testMailFailureDoesNotStopTheSwitch(): void {
    $this->mailer()->saveRecipients(['lead@example.org']);
    $this->mailResult = new \RuntimeException('SMTP down');
    $switch = $this->switch();
    $this->assertTrue($switch->turnOff('Site lead'));
    $this->assertTrue($switch->isOff());
  }

  /**
   * A value written by hand in state turns the chat off too.
   */
  public function testHandWrittenValueMeansOff(): void {
    $this->storage[AssistantSwitch::STATE_KEY] = '1';
    $this->assertTrue($this->switch()->isOff());
    $this->assertSame(['since' => 0, 'by' => '', 'reason' => ''], $this->switch()->offRecord());
  }

  /**
   * One reminder a day while it is off, none while it is on.
   */
  public function testDailyReminder(): void {
    $this->mailer()->saveRecipients(['lead@example.org']);
    $switch = $this->switch();
    $switch->remindIfStillOff();
    $this->assertSame([], $this->mail);

    $switch->turnOff('Site lead');
    $this->now += AssistantSwitch::REMINDER_INTERVAL - 1;
    $switch->remindIfStillOff();
    $this->assertCount(1, $this->mail, 'Only the notice that it was turned off.');

    $this->now += 1;
    // Not accepted for sending: tried again on the next cron run.
    $this->mailResult = FALSE;
    $switch->remindIfStillOff();
    $this->mailResult = TRUE;
    $switch->remindIfStillOff();
    $switch->remindIfStillOff();
    $this->assertSame([
      '[Aila] The chat was turned off',
      '[Aila] The chat is still turned off',
      '[Aila] The chat is still turned off',
    ], array_column($this->mail, 1), 'The refused one and the one that went out; not a third.');
    $this->assertTrue($switch->isOff());
  }

  /**
   * Addresses saved on live are not used on a copy of its database.
   */
  public function testAddressesStayWithTheirEnvironment(): void {
    $this->mailer()->saveRecipients(['lead@example.org', 'second@example.org']);
    $this->assertSame(['lead@example.org', 'second@example.org'], $this->mailer()->recipients());
    $this->assertSame(2, $this->mailer()->send('Test', 'Body'));

    putenv('PANTHEON_ENVIRONMENT=dev');
    $this->assertSame([], $this->mailer()->recipients());
    $this->assertSame(0, $this->mailer()->send('Test', 'Body'));

    $this->mailer()->saveRecipients(['tester@example.org']);
    $this->mailer()->send('Test', 'Body');
    $this->assertSame(['tester@example.org', '[Aila on dev] Test', 'Body'], end($this->mail));
  }

  /**
   * Emails link to the site when its address is known.
   */
  public function testLinks(): void {
    $this->assertSame('/admin/x', $this->mailer()->link('/admin/x'));
    $this->requests->push(Request::create('http://default/'));
    $this->assertSame('/admin/x', $this->mailer()->link('/admin/x'), 'Drush without a site address.');
    $this->requests->push(Request::create('https://example.org/some/page?x=1'));
    $this->assertSame('https://example.org/admin/x', $this->mailer()->link('/admin/x'));
  }

  /**
   * Lists are split on commas, semicolons and spaces, each address once.
   */
  public function testParse(): void {
    $this->assertSame(
      ['valid' => ['a@example.org', 'b@example.org'], 'invalid' => ['nobody']],
      AssistantAlertMailer::parse(" a@example.org; b@example.org,nobody a@example.org\n"),
    );
    $this->assertSame(['valid' => [], 'invalid' => []], AssistantAlertMailer::parse('  '));
  }

}
