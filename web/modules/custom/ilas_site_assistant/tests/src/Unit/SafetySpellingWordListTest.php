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
 * Keeps the spelling second look's word lists in step with the safety sets.
 *
 * The file config/safety/spelling-second-look.json holds three lists. Two are
 * derived from the safety sets and one is built from dictionaries for exactly
 * those two, so each can go stale:
 *  - a pattern or a set case changes, and a word the patterns now depend on
 *    is missing from the repair words: its misspellings are no longer
 *    repaired;
 *  - the repair words change, and the protected words were built for the old
 *    ones: a valid word next to a new repair word is no longer protected.
 * Both fail here, with the command that brings the file up to date.
 */
#[Group('ilas_site_assistant')]
class SafetySpellingWordListTest extends TestCase {

  private const UPDATE_REPAIR_WORDS = 'ILAS_SAFETY_SPELLING_WRITE_LISTS=1 vendor/bin/phpunit -c phpunit.pure.xml --filter SafetySpellingWordListTest';

  private const UPDATE_PROTECTED_WORDS = 'php scripts/assistant/build-safety-protected-words.php (its header lists the word lists it needs)';

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * The shipped repair words are exactly the ones the sets give today.
   */
  public function testRepairWordsAreDerivedFromTheSafetySets(): void {
    $derived = SafetySpellingWordDerivation::derive($this->harnessWithoutSecondLook(), SafetyRegressionHarness::loadKinds());

    if (getenv('ILAS_SAFETY_SPELLING_WRITE_LISTS') === '1') {
      $lists = $this->lists();
      $lists['crisis_words'] = $derived['crisis_words'];
      $lists['exception_words'] = $derived['exception_words'];
      file_put_contents(self::path(), json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    }

    $lists = $this->lists();
    $message = "The repair words in config/safety/spelling-second-look.json are not what the safety sets give.\nUpdate them: " . self::UPDATE_REPAIR_WORDS . "\nThen rebuild the protected words: " . self::UPDATE_PROTECTED_WORDS;
    $this->assertSame($derived['crisis_words'], $lists['crisis_words'], $message);
    $this->assertSame($derived['exception_words'], $lists['exception_words'], $message);
    $this->assertGreaterThan(200, count($lists['crisis_words']));
    $this->assertContains('court', $lists['exception_words'], 'The benign set still yields its exception words.');
  }

  /**
   * The protected words were built for the repair words in the file.
   */
  public function testProtectedWordsWereBuiltForTheseRepairWords(): void {
    $lists = $this->lists();
    $repair = array_merge($lists['crisis_words'], $lists['exception_words']);

    $this->assertSame(
      SafetySpellingRepair::hashOfWords($repair),
      $lists['protected_words_built_for'],
      "The repair words changed after the protected words were built, so valid words near a new repair word are not protected.\nRebuild them: " . self::UPDATE_PROTECTED_WORDS,
    );
  }

  /**
   * Every word is folded the way the second look reads a message.
   */
  public function testListsAreFoldedSortedAndDisjoint(): void {
    $lists = $this->lists();

    foreach (['crisis_words', 'exception_words', 'protected_words'] as $key) {
      $words = $lists[$key];
      $sorted = $words;
      sort($sorted, SORT_STRING);
      $this->assertSame($sorted, $words, "$key is sorted.");
      $this->assertSame(array_values(array_unique($words)), $words, "$key has no duplicate.");
      foreach ($words as $word) {
        $this->assertTrue(ctype_lower($word) && strlen($word) >= SafetySpellingRepair::MIN_WORD_LENGTH, "$key: \"$word\" is lower-case ASCII and long enough to be repaired.");
      }
    }

    $repair = array_merge($lists['crisis_words'], $lists['exception_words']);
    $this->assertSame([], array_values(array_intersect($lists['protected_words'], $repair)), 'A repair word is not also a protected word.');
    foreach (SafetySpellingWordDerivation::FUNCTION_WORDS as $word) {
      $this->assertNotContains($word, $repair, "Function word \"$word\" is not a repair word.");
    }
  }

  /**
   * A protected word is a valid word that would otherwise be repaired.
   *
   * The build keeps a dictionary word only when it is within repair distance
   * of a repair word. A word that is not would never be altered, so its
   * presence would mean the file was edited by hand or built with other
   * rules.
   */
  public function testEveryProtectedWordIsWithinRepairDistance(): void {
    $lists = $this->lists();
    $by_length = [];
    foreach (array_merge($lists['crisis_words'], $lists['exception_words']) as $word) {
      $by_length[strlen($word)][] = $word;
    }

    $this->assertGreaterThan(1000, count($lists['protected_words']));
    $stray = [];
    foreach ($lists['protected_words'] as $word) {
      $length = strlen($word);
      $limit = SafetySpellingRepair::allowedEdits($length);
      for ($other = $length - $limit; $other <= $length + $limit; $other++) {
        foreach ($by_length[$other] ?? [] as $repair_word) {
          if (levenshtein($word, $repair_word) <= 2 * $limit && SafetySpellingRepair::distance($word, $repair_word, $limit) <= $limit) {
            continue 3;
          }
        }
      }
      $stray[] = $word;
    }
    $this->assertSame([], $stray, 'Protected words that no repair could reach.');

    // The reason the list exists: everyday words one letter from a crisis word.
    foreach (['bill', 'hill', 'beets'] as $word) {
      $this->assertContains($word, $lists['protected_words']);
    }
  }

  /**
   * The word-list file, decoded.
   */
  private function lists(): array {
    return json_decode((string) file_get_contents(self::path()), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Path of the word-list file.
   */
  private static function path(): string {
    return SafetyRegressionHarness::repoRoot() . '/web/modules/custom/ilas_site_assistant/config/safety/spelling-second-look.json';
  }

  /**
   * The safety chain with no second look: what the patterns do on their own.
   */
  private function harnessWithoutSecondLook(): SafetyRegressionHarness {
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

    return new SafetyRegressionHarness(
      new PreRoutingDecisionEngine(
        $policyFilter,
        new SafetyClassifier($configFactory),
        new OutOfScopeClassifier($configFactory),
      ),
      $safetyTemplates,
      $outOfScopeTemplates,
    );
  }

}
