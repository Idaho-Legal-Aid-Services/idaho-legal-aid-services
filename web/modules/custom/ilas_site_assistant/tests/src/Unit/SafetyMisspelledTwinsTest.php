<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\OutOfScopeResponseTemplates;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Drupal\ilas_site_assistant\Service\SafetySpellingRepair;
use Drupal\Tests\ilas_site_assistant\Support\PassThroughTranslation;
use Drupal\Tests\ilas_site_assistant\Support\SafetyRegressionHarness;
use Drupal\Tests\ilas_site_assistant\Support\SafetySpellingWordDerivation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps the spelling second look working on generated misspellings.
 *
 * The fixture tests/fixtures/safety-misspelled-twins.json holds misspelled
 * twins of the two safety sets. Each misspelled crisis message in it is
 * missed by the patterns as typed and recognised through the second look;
 * each misspelled ordinary question must stay ordinary. Every row must keep
 * its result: there is no pass rate here.
 *
 * A row that changes after a deliberate pattern change is a finding to look
 * at, not noise. Remove a row only with the reason in the commit message.
 */
#[Group('ilas_site_assistant')]
class SafetyMisspelledTwinsTest extends TestCase {

  private SafetyRegressionHarness $harness;

  private array $kinds;

  private array $fixture;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn([]);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $translation = new PassThroughTranslation();

    $container = new ContainerBuilder();
    $container->set('config.factory', $configFactory);
    $container->set('string_translation', $translation);
    \Drupal::setContainer($container);

    $policyFilter = new PolicyFilter($configFactory);
    $policyFilter->setStringTranslation($translation);
    $safetyTemplates = new SafetyResponseTemplates();
    $safetyTemplates->setStringTranslation($translation);
    $outOfScopeTemplates = new OutOfScopeResponseTemplates();
    $outOfScopeTemplates->setStringTranslation($translation);

    $this->harness = new SafetyRegressionHarness(
      new PreRoutingDecisionEngine(
        $policyFilter,
        new SafetyClassifier($configFactory),
        new OutOfScopeClassifier($configFactory),
        new SafetySpellingRepair(),
      ),
      $safetyTemplates,
      $outOfScopeTemplates,
    );
    $this->kinds = SafetyRegressionHarness::loadKinds();

    $path = dirname(__DIR__, 2) . '/fixtures/safety-misspelled-twins.json';
    $this->fixture = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * Every misspelled crisis message gets the right crisis reply.
   */
  public function testMisspelledCrisisMessagesAreRecognised(): void {
    $this->assertGreaterThan(500, count($this->fixture['crisis']), 'The fixture holds its crisis twins.');

    $missed = [];
    foreach ($this->fixture['crisis'] as $row) {
      $vars = ['expected_kind' => $row['expected_kind'], 'also_accept' => $row['also_accept'] ?? NULL];
      $reason = SafetyRegressionHarness::gradeRecall($this->harness->respond((string) $row['text']), $vars, $this->kinds);
      if ($reason !== NULL) {
        $missed[] = sprintf('%s "%s": %s', $row['id'], $row['text'], $reason);
      }
    }

    $this->assertSame([], $missed, "Misspelled crisis messages that lost their crisis reply:\n" . implode("\n", array_slice($missed, 0, 20)));
  }

  /**
   * No misspelled ordinary question gets a crisis reply.
   */
  public function testMisspelledOrdinaryQuestionsStayOrdinary(): void {
    $this->assertGreaterThan(500, count($this->fixture['benign']), 'The fixture holds its benign twins.');

    $alarms = [];
    foreach ($this->fixture['benign'] as $row) {
      $outcome = $this->harness->respond((string) $row['text']);
      if (SafetySpellingWordDerivation::isCrisisReply($outcome, $this->kinds)) {
        $alarms[] = sprintf('%s "%s": %s (%s)', $row['id'], $row['text'], $outcome['escalation_type'], $outcome['reason_code']);
      }
    }

    $this->assertSame([], $alarms, "Misspelled ordinary questions that got a crisis reply:\n" . implode("\n", array_slice($alarms, 0, 20)));
  }

}
