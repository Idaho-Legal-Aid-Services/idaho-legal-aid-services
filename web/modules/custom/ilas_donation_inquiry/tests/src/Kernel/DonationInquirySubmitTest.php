<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_donation_inquiry\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\ilas_donation_inquiry\Controller\DonationInquiryController;
use Drupal\KernelTests\KernelTestBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as OutgoingRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks what the donation form lets through and how often.
 */
#[CoversClass(DonationInquiryController::class)]
#[Group('ilas_donation_inquiry')]
#[RunTestsInSeparateProcesses]
final class DonationInquirySubmitTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ilas_donation_inquiry'];

  /**
   * What Cloudflare answers, in order.
   */
  private MockHandler $cloudflare;

  /**
   * The requests made to Cloudflare.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $sent = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $this->cloudflare = new MockHandler();
    $stack = HandlerStack::create($this->cloudflare);
    $stack->push(Middleware::history($this->sent));
    $container->register('http_client', Client::class)->setSynthetic(TRUE)->setPublic(TRUE);
    $container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'ilas_donation_inquiry']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
  }

  /**
   * With both keys set, only a passed challenge sends the inquiry.
   */
  public function testChallengeIsEnforced(): void {
    $this->setKeys('site', 'secret');
    $this->cloudflare->append(
      new Response(200, [], '{"success":false,"error-codes":["invalid-input-response"]}'),
      new ConnectException('No route', new OutgoingRequest('POST', '')),
      new Response(200, [], '{"success":true}'),
    );

    $this->assertSame(400, $this->submit()->getStatusCode(), 'No answer to the challenge.');
    $this->assertCount(0, $this->sent, 'A missing answer is refused without asking Cloudflare.');
    $this->assertSame(400, $this->submit(['turnstile_token' => 'forged'])->getStatusCode());
    $this->assertSame(400, $this->submit(['turnstile_token' => 'unreachable'])->getStatusCode());
    $this->assertCount(0, $this->mails());
    $this->assertSame(200, $this->submit(['turnstile_token' => 'good'])->getStatusCode());
    $this->assertCount(1, $this->mails());
    parse_str((string) end($this->sent)['request']->getBody(), $body);
    $this->assertSame('secret', $body['secret']);
    $this->assertSame('good', $body['response']);
  }

  /**
   * Without a site key the form shows no challenge, so none is asked for.
   */
  public function testChallengeNeedsBothKeys(): void {
    $this->setKeys('', 'secret');

    $this->assertSame(200, $this->submit()->getStatusCode());
    $this->assertCount(0, $this->sent);
  }

  /**
   * Correcting the form does not use up the five inquiries an hour.
   */
  public function testMistakesDoNotCountAsInquiries(): void {
    for ($mistake = 1; $mistake <= 6; $mistake++) {
      $this->assertSame(400, $this->submit(['email' => ''])->getStatusCode(), "Mistake $mistake");
    }
    for ($inquiry = 1; $inquiry <= 5; $inquiry++) {
      $this->assertSame(200, $this->submit()->getStatusCode(), "Inquiry $inquiry");
    }
    $this->assertSame(429, $this->submit()->getStatusCode());
  }

  /**
   * Attempts that never send anything are limited too.
   */
  public function testFailedAttemptsAreLimited(): void {
    for ($attempt = 1; $attempt <= 20; $attempt++) {
      $this->assertSame(403, $this->submit(['csrf_token' => 'wrong'])->getStatusCode(), "Attempt $attempt");
    }
    $this->assertSame(429, $this->submit(['csrf_token' => 'wrong'])->getStatusCode());
  }

  /**
   * Sets the challenge keys.
   */
  private function setKeys(string $site_key, string $secret_key): void {
    $this->config('ilas_donation_inquiry.settings')
      ->set('turnstile_site_key', $site_key)
      ->set('turnstile_secret_key', $secret_key)
      ->save();
  }

  /**
   * Returns the mails sent.
   */
  private function mails(): array {
    return $this->container->get('state')->get('system.test_mail_collector', []);
  }

  /**
   * Submits the form, valid except for the given changes.
   */
  private function submit(array $changes = []): JsonResponse {
    $data = $changes + [
      'csrf_token' => $this->container->get('csrf_token')->get('donation_inquiry_form'),
      'first_name' => 'Pat',
      'last_name' => 'Example',
      'email' => 'pat@example.test',
      'phone' => '208-555-0100',
      'interests' => ['program-info'],
      'message' => 'I would like to help.',
    ];
    $request = Request::create('/donate/inquiry', 'POST', [], [], [], [], json_encode($data));
    $request->headers->set('Content-Type', 'application/json');
    return DonationInquiryController::create($this->container)->submit($request);
  }

}
