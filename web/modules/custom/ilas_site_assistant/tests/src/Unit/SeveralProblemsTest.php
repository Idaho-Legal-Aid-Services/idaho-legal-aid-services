<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\SeveralProblems;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Finds separate problems, and leaves single questions alone.
 */
#[CoversClass(SeveralProblems::class)]
#[Group('ilas_site_assistant')]
class SeveralProblemsTest extends TestCase {

  /**
   * The problems in a message, the one with the least time first.
   */
  #[DataProvider('several')]
  public function testFindsEachProblem(string $message, array $problems, bool $listed = FALSE): void {
    $read = SeveralProblems::read($message);
    $this->assertNotNull($read, $message);
    $this->assertSame($problems, array_keys($read['problems']));
    $this->assertSame($listed, $read['listed']);
  }

  /**
   * Messages that describe more than one problem.
   */
  public static function several(): iterable {
    yield ["I lost my job last month, now I'm behind on rent and got a 3 day notice, and my ex is threatening to take the kids because I can't pay child support.", ['eviction', 'losing_children', 'job', 'child_support']];
    yield ["I'm 70, a collector is suing me over a hospital bill, and my landlord just told me he's selling the building.", ['lawsuit', 'home_sold']];
    yield ["My car got repossessed, they say I still owe $6000, and now my wages are being garnished and I can't pay rent.", ['garnishment', 'rent', 'repossession']];
    yield ['Need help with divorce and also my husband put all the credit cards in my name', ['divorce', 'debts_in_my_name']];
    yield ["I need help with a divorce. Also I'm being sued by a credit card company.", ['lawsuit', 'divorce']];
    yield ["My ex stopped paying child support and now I can't pay my rent", ['rent', 'child_support']];
    yield ['hi so i have a question well a few questions first is about my landlord and second is about a job thing and third i dont know if you do this but my car', ['landlord', 'job', 'car'], TRUE];
    yield ['I have several issues, my landlord and my food stamps', ['landlord', 'benefits'], TRUE];
  }

  /**
   * One question, or one problem told with its cause, is not several.
   */
  #[DataProvider('single')]
  public function testOneThingIsNotSeveral(string $message): void {
    $this->assertNull(SeveralProblems::read($message), $message);
  }

  /**
   * Messages about one thing.
   */
  public static function single(): iterable {
    foreach ([
      'How does divorce affect my credit card debt?',
      "Can I get custody if I'm being evicted?",
      'Can I get food stamps while on unemployment?',
      "My landlord won't fix the heat and is evicting me",
      "I'm getting a divorce and want custody of my kids",
      "I lost my job and can't pay rent",
      "I got a 3 day notice because I'm behind on rent",
      "My husband wants a divorce and he took the kids to his mom's",
      'I have a few questions about custody',
      'he took my kids',
      "My boyfriend beat me up, I left, now I'm staying in my car with my baby and my food stamps card is at his place.",
    ] as $message) {
      yield $message => [$message];
    }
  }

  /**
   * A short answer picks one of the topics that were offered.
   */
  #[DataProvider('choices')]
  public function testChoice(string $message, ?string $expected): void {
    $this->assertSame($expected, SeveralProblems::choice($message, [
      'topic_consumer_debt_collection',
      'topic_housing_eviction',
      'topic_family_divorce',
    ]), $message);
  }

  /**
   * Answers to "Which one do you want to start with?".
   */
  public static function choices(): iterable {
    yield ['the second one', 'topic_housing_eviction'];
    yield ['first', 'topic_consumer_debt_collection'];
    yield ["let's start with the last one please", 'topic_family_divorce'];
    yield ['ok now the second one', 'topic_housing_eviction'];
    yield ['ok now the divorce', 'topic_family_divorce'];
    yield ['divorce', 'topic_family_divorce'];
    // The rent is why there is an eviction: the same area of law.
    yield ['start with the rent', 'topic_housing_eviction'];
    yield ['my landlord', 'topic_housing_eviction'];
    yield ['the first time he hit me', NULL];
    yield ['thanks', NULL];
    yield ['what about my job', NULL];
    yield ['the divorce and the rent', NULL];
    yield ['I also wanted to ask whether you help people with a divorce', NULL];
  }

  /**
   * Later in the conversation only a message that goes on counts.
   */
  public function testMovesOn(): void {
    foreach (['ok now the car', 'what about my job', 'Next, the divorce', 'thank you. the car?', "let's do the eviction", 'and the rent'] as $message) {
      $this->assertTrue(SeveralProblems::movesOn($message), $message);
    }
    foreach (['the car dealer lied', 'eviction', 'what about eviction forms', 'ok how do I apply', 'and your phone number', 'how about a lawyer for the divorce'] as $message) {
      $this->assertFalse(SeveralProblems::movesOn($message), $message);
    }
  }

  /**
   * Each offered topic comes with words that find its pages.
   */
  public function testSearchWords(): void {
    $this->assertSame([
      'topic_housing_eviction' => 'eviction',
      'topic_employment' => 'wage claim',
      'topic_consumer' => 'car repossession',
    ], SeveralProblems::searchWords("I'm being evicted, my car was repossessed and my boss won't pay me"));
    // Two problems under one topic: the one with the least time.
    $this->assertSame([
      'topic_employment' => 'unemployment',
      'topic_consumer' => 'car repossession',
    ], SeveralProblems::searchWords("I got fired, my boss never paid me and my car got repossessed"));
    // Only announced: the word the visitor used for it.
    $this->assertSame([
      'topic_housing_landlord_tenant' => 'landlord',
      'topic_health' => 'food stamps',
    ], SeveralProblems::searchWords('I have several issues, my landlord and my food stamps'));
    // Unless that word alone finds pages on something else.
    $this->assertSame([
      'topic_housing_landlord_tenant' => 'landlord',
      'topic_employment' => 'employment',
    ], SeveralProblems::searchWords('a few questions first is about my landlord and second is about a job thing'));
    $this->assertSame([], SeveralProblems::searchWords('How do I get custody?'));
  }

  /**
   * Without an offer there is nothing to choose from.
   */
  public function testNothingOffered(): void {
    $this->assertNull(SeveralProblems::choice('the first one', []));
    $this->assertNull(SeveralProblems::choice('the third one', ['topic_consumer', 'topic_housing']));
  }

}
