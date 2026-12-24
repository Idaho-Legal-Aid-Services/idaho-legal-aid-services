<?php

declare(strict_types=1);

namespace Drupal\Tests\employment_application\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\employment_application\Controller\EmploymentApplicationController;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Knowing an applicant's email address gives no hold over their draft.
 *
 * SaveDraft() used to look an existing draft up by email and overwrite it, so
 * anyone who knew the address could destroy the draft. An update now needs the
 * draft's own resume token and the matching email.
 *
 * @group employment_application
 */
#[RunTestsInSeparateProcesses]
final class DraftOwnershipTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'employment_application'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The controller fetches symfony_mailer_lite.mailer in create(); provide a
    // no-op stub so the test does not depend on the mail stack. Draft email
    // sending is wrapped in try/catch in the controller regardless.
    $definition = new Definition(StubDraftMailer::class);
    $definition->setPublic(TRUE);
    $container->setDefinition('symfony_mailer_lite.mailer', $definition);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('employment_application', ['employment_application_drafts']);
    $this->installConfig(['system']);
  }

  /**
   * A second actor using the same email must not overwrite the first draft.
   */
  public function testSecondActorCannotOverwriteByEmail(): void {
    $email = 'victim@example.test';
    $database = $this->container->get('database');

    $tokenA = $this->saveDraft($email, ['full_name' => 'Owner A']);
    $tokenB = $this->saveDraft($email, ['full_name' => 'Attacker B']);

    // Two independent drafts, two distinct tokens — no overwrite.
    $this->assertNotEmpty($tokenA);
    $this->assertNotEmpty($tokenB);
    $this->assertNotSame($tokenA, $tokenB);

    $count = (int) $database->select('employment_application_drafts', 'd')
      ->condition('email', $email)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(2, $count);

    // Owner A's data is intact.
    $this->assertSame('Owner A', $this->loadFormData($tokenA)['full_name']);
    $this->assertSame('Attacker B', $this->loadFormData($tokenB)['full_name']);
  }

  /**
   * However often others save under an address, the owner's draft stays.
   */
  public function testManySavesUnderAnAddressKeepTheOwnersDraft(): void {
    $owner = $this->saveDraft('victim@example.test', ['full_name' => 'Owner']);
    for ($save = 1; $save <= 9; $save++) {
      $this->saveDraft('victim@example.test', ['full_name' => "Stranger $save"]);
    }

    $this->assertSame('Owner', $this->loadFormData($owner)['full_name']);
  }

  /**
   * Resume tokens cannot be tried without limit from one address.
   */
  public function testDraftLoadsAreLimited(): void {
    $token = $this->saveDraft('owner@example.test', ['full_name' => 'Owner']);
    $controller = EmploymentApplicationController::create($this->container);
    $load = fn (string $token): int => $controller
      ->loadDraft($token, Request::create('/employment-application/draft/' . $token))
      ->getStatusCode();

    $this->assertSame(200, $load($token));
    for ($attempt = 2; $attempt <= 30; $attempt++) {
      $this->assertSame(404, $load(str_repeat('0', 64)), "Attempt $attempt");
    }
    $this->assertSame(429, $load($token));
  }

  /**
   * Every route of the application form answers only its own method.
   */
  public function testRoutesAreLimitedToTheirMethod(): void {
    $expected = [
      'submit' => ['POST'],
      'token' => ['GET'],
      'jobs' => ['GET'],
      'job' => ['GET'],
      'status_update' => ['POST'],
      'draft_save' => ['POST'],
      'draft_load' => ['GET'],
    ];
    $routes = $this->container->get('router.route_provider');
    foreach ($expected as $name => $methods) {
      $this->assertSame($methods, $routes->getRouteByName('employment_application.' . $name)->getMethods(), $name);
    }
  }

  /**
   * Presenting the matching token updates that draft in place (no duplicate).
   */
  public function testOwnerCanUpdateWithToken(): void {
    $email = 'owner@example.test';
    $database = $this->container->get('database');

    $token = $this->saveDraft($email, ['full_name' => 'First']);
    $sameToken = $this->saveDraft($email, ['full_name' => 'Edited'], $token);

    $this->assertSame($token, $sameToken);
    $count = (int) $database->select('employment_application_drafts', 'd')
      ->condition('email', $email)
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(1, $count);
    $this->assertSame('Edited', $this->loadFormData($token)['full_name']);
  }

  /**
   * A token that belongs to a different email cannot be used to update.
   */
  public function testTokenFromDifferentEmailCannotUpdate(): void {
    $tokenOwner = $this->saveDraft('a@example.test', ['full_name' => 'A']);
    // Attacker knows the token but submits under a different email: a new
    // draft must be created, not an update of the owner's row.
    $tokenAttacker = $this->saveDraft('b@example.test', ['full_name' => 'B'], $tokenOwner);

    $this->assertNotSame($tokenOwner, $tokenAttacker);
    $this->assertSame('A', $this->loadFormData($tokenOwner)['full_name']);
  }

  /**
   * Invokes the real controller saveDraft() with a valid CSRF token.
   */
  private function saveDraft(string $email, array $formData, ?string $resumeToken = NULL): string {
    $controller = EmploymentApplicationController::create($this->container);
    $payload = [
      'email' => $email,
      'form_token' => $this->container->get('csrf_token')->get('employment_application_form'),
      'form_data' => $formData,
    ];
    if ($resumeToken !== NULL) {
      $payload['resume_token'] = $resumeToken;
    }
    $request = Request::create('/employment-application/draft/save', 'POST', [], [], [], [], json_encode($payload));
    $request->headers->set('Content-Type', 'application/json');
    $request->setSession($this->container->get('session'));

    $response = $controller->saveDraft($request);
    $data = json_decode($response->getContent(), TRUE);
    $this->assertTrue($data['success'] ?? FALSE, 'saveDraft reported success: ' . $response->getContent());
    return $data['resume_token'];
  }

  /**
   * Loads and decodes a draft's stored form_data by resume token.
   */
  private function loadFormData(string $token): array {
    $row = $this->container->get('database')->select('employment_application_drafts', 'd')
      ->fields('d', ['form_data'])
      ->condition('resume_token', $token)
      ->execute()
      ->fetchObject();
    $this->assertIsObject($row, 'The draft is still stored.');
    return json_decode($row->form_data, TRUE);
  }

}

/**
 * Minimal no-op stand-in for the symfony_mailer_lite.mailer service.
 */
final class StubDraftMailer implements MailerInterface {

  /**
   * {@inheritdoc}
   */
  public function send(RawMessage $message, ?Envelope $envelope = NULL): void {}

}
