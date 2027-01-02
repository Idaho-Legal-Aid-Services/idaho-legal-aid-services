<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\AdviceLineSchedule;
use Drupal\ilas_site_assistant\Service\ContactReplyBuilder;
use Drupal\ilas_site_assistant\Service\NamedSource;
use Drupal\ilas_site_assistant\Service\OtherJurisdiction;
use Drupal\ilas_site_assistant\Service\SeveralProblems;
use Drupal\ilas_site_assistant\Service\SituationReplyBuilder;
use Drupal\ilas_site_assistant\Service\TimePressure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The replies to a visitor's situation, word for word.
 */
#[CoversClass(SituationReplyBuilder::class)]
#[Group('ilas_site_assistant')]
class SituationReplyBuilderTest extends TestCase {

  private const CLOSED = 'The Legal Advice Line is closed right now. It next opens Monday at 10:00 a.m. Mountain time (9:00 a.m. Pacific), except on holidays. The number is 208-746-7541. You can apply online now.';
  private const NOT_A_FILING = 'Calling us or applying does not change your court date or your deadline.';
  private const HOURS = '(Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time)';

  /**
   * A translator that returns the English source string unchanged.
   */
  private function translation(): TranslationInterface {
    $translation = $this->createStub(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn(TranslatableMarkup $markup): string => $markup->getUntranslatedString());
    return $translation;
  }

  /**
   * Builds the service without an office list.
   */
  private function builder(): SituationReplyBuilder {
    return new SituationReplyBuilder(new ContactReplyBuilder(NULL, new AdviceLineSchedule(), $this->translation()), $this->translation());
  }

  /**
   * A moment in Mountain time; a Saturday when left out.
   */
  private static function at(string $when = '2027-01-02 09:00'): \DateTimeImmutable {
    return new \DateTimeImmutable($when, new \DateTimeZone('America/Boise'));
  }

  /**
   * Which situation a message describes, several problems first.
   */
  public function testReadsTheSituation(): void {
    $this->assertSame(OtherJurisdiction::MORE_THAN_ONE_STATE, SituationReplyBuilder::read('My custody case is in Utah but I live in Idaho now. Which state do I go to?'));
    $this->assertSame(OtherJurisdiction::RESERVATION, SituationReplyBuilder::read('I live on the Nez Perce reservation. Does Idaho eviction law apply to me?'));
    $this->assertSame(SituationReplyBuilder::SEVERAL_PROBLEMS, SituationReplyBuilder::read('Need help with divorce and also my husband put all the credit cards in my name'));
    // Another state alone is out of scope, which is decided before this.
    $this->assertNull(SituationReplyBuilder::read('What are tenant rights in California?'));
    $this->assertNull(SituationReplyBuilder::read('How do I get custody of my son'));
  }

  /**
   * Each kind of date has its own first steps.
   */
  #[DataProvider('dates')]
  public function testTimePressure(string $kind, array $first): void {
    $this->assertSame(
      implode("\n\n", [...$first, self::CLOSED, self::NOT_A_FILING]),
      $this->builder()->timePressure($kind, self::at()),
    );
  }

  /**
   * The kinds of time pressure and what each reply starts with.
   */
  public static function dates(): iterable {
    yield [TimePressure::ORDERED_OUT, [
      "There may be very little time. I can't tell you when the sheriff will come or whether the eviction can be stopped. That depends on your case.",
      "Read the judge's order for a move-out date. If you do not have a copy, ask the court clerk for one.",
    ],
    ];
    yield [TimePressure::MISSED_COURT, [
      'Call the court clerk right away. Ask what happened in your case and whether there is a new court date.',
      'A judge can sometimes look at a case again after a missed court date. That depends on the case and on how soon you act.',
    ],
    ];
    yield [TimePressure::COURT_SOON, [
      'Go to court on your court date, even if you do not have a lawyer. If you are not there, the judge can decide without you.',
      'Bring every paper you have about the case. If something will keep you from getting there, call the court clerk before the hearing.',
    ],
    ];
    yield [TimePressure::MISSED_DEADLINE, [
      'Act right away, even though the deadline has passed. Ask the court or agency that set it whether it can still accept your papers. Sometimes it can. That depends on the reason and on how late they are.',
    ],
    ];
    yield [TimePressure::SERVED, [
      'Court papers usually give you a set time to answer. If you do not answer in time, the court can decide without you.',
      'Look on the papers for the date or the number of days, and do not put it off.',
    ],
    ];
    yield [TimePressure::DEADLINE, [
      'Do not let the deadline pass. Send or file what the notice or letter asks for before then. Keep a copy, and proof of the day you sent it.',
    ],
    ];
  }

  /**
   * The advice line is described as it is at that moment.
   */
  public function testTimePressureSaysWhetherTheLineIsOpen(): void {
    $open = $this->builder()->timePressure(TimePressure::DEADLINE, self::at('2027-01-04 11:00'));
    $this->assertStringContainsString("\n\nCall the Legal Advice Line now at 208-746-7541. It takes calls until 1:30 p.m. Mountain time (12:30 p.m. Pacific), except on holidays. You can also apply online.\n\n", $open);
    $early = $this->builder()->timePressure(TimePressure::DEADLINE, self::at('2027-01-04 08:00'));
    $this->assertStringContainsString("\n\nThe Legal Advice Line opens today at 10:00 a.m. Mountain time (9:00 a.m. Pacific), except on holidays. Call 208-746-7541 when it opens, or apply online now.\n\n", $early);
  }

  /**
   * A second problem, and another state, are mentioned after the first steps.
   */
  public function testTimePressureNamesTheRest(): void {
    $reply = $this->builder()->timePressure(TimePressure::COURT_SOON, self::at(), 'I have court tomorrow for my eviction and my ex took my kids');
    $this->assertStringContainsString("\n\nYou also told me about your children. Tell the person you speak to about that too.\n\n" . self::NOT_A_FILING, $reply);
    $elsewhere = $this->builder()->timePressure(TimePressure::COURT_SOON, self::at(), 'I have court in Oregon tomorrow');
    $this->assertStringContainsString("\n\nIf the case is in another state, LawHelp.org can point you to legal aid there.\n\n", $elsewhere);
  }

  /**
   * Another problem follows an urgent reply only when there is one.
   */
  public function testAlsoMentioned(): void {
    $this->assertSame(
      'You also told me about your children and child support. Tell the person you speak to about that too.',
      $this->builder()->alsoMentioned("I lost my job last month, now I'm behind on rent and got a 3 day notice, and my ex is threatening to take the kids because I can't pay child support."),
    );
    $this->assertSame('', $this->builder()->alsoMentioned("I got a 3 day notice because I'm behind on rent"));
  }

  /**
   * Two states, and a reservation.
   */
  public function testPlaces(): void {
    $this->assertSame(implode("\n\n", [
      "More than one state may be involved here. Which state's court and laws apply depends on the facts, so it is worth asking a lawyer before you file anything.",
      'If you live in Idaho or have a case here, you can ask us. Call the Legal Advice Line at 208-746-7541 ' . self::HOURS . ' or apply online.',
      'For a case in another state, LawHelp.org can point you to legal aid there.',
    ]), $this->builder()->moreThanOneState());
    $this->assertSame(implode("\n\n", [
      "On a reservation, tribal, state or federal law may apply. Which one depends on the facts, so I can't tell you from this chat.",
      'Idaho Legal Aid Services has a page about tribal rights and advocacy. You can also ask us: call the Legal Advice Line at 208-746-7541 ' . self::HOURS . ' or apply online.',
    ]), $this->builder()->reservation());
  }

  /**
   * Several problems are named, the most urgent first.
   */
  public function testSeveral(): void {
    $last = 'When you call the Legal Advice Line at 208-746-7541 ' . self::HOURS . ' or apply online, tell us about all of them.';
    $this->assertSame(implode("\n\n", [
      'You told me about more than one problem: the lawsuit and your home being sold.',
      'Start with the lawsuit. Court papers usually give you a set time to answer. If you do not answer in time, the court can decide without you.',
      'Choose one below and we can go through them one at a time.',
      $last,
    ]), $this->several("I'm 70, a collector is suing me over a hospital bill, and my landlord just told me he's selling the building."));
    $this->assertSame(implode("\n\n", [
      'You told me about more than one problem: a loan you do not know about and the deed to your home.',
      'Do not sign anything or add anyone to a deed until you have talked to a lawyer.',
      'Choose one below and we can go through them one at a time.',
      $last,
    ]), $this->several('I get letters about a loan I never heard of, and my nephew wants me to add him to the deed'));
    $this->assertSame(
      "Let's take your questions one at a time. Which one do you want to start with?",
      $this->several('I have several issues, my landlord and my food stamps'),
    );
  }

  /**
   * The reply to a message with several problems.
   */
  private function several(string $message): string {
    $read = SeveralProblems::read($message);
    $this->assertNotNull($read, $message);
    return $this->builder()->several($read);
  }

  /**
   * A name that is not on the site is never said not to exist.
   */
  #[DataProvider('missing')]
  public function testMissingSource(string $message, string $expected): void {
    $source = NamedSource::read($message);
    $this->assertNotNull($source);
    $this->assertSame($expected, $this->builder()->missingSource($source));
    $this->assertDoesNotMatchRegularExpression('/\b(?:does not exist|no such|fake)\b/i', $expected);
  }

  /**
   * Questions and what is said when the site does not name the thing.
   */
  public static function missing(): iterable {
    yield ['Where is Form TR-409', 'I could not find “Form TR-409” on this website. Check the number with the person who told you about it. The Idaho courts keep their own forms at courtselfhelp.idaho.gov.'];
    yield ['How do I use the Idaho Renters Protection Act of 2024?', "I could not find “Idaho Renters Protection Act of 2024” on this website, so I can't tell you what it says or whether it applies to you. It may be a federal law, or go by another name. Idaho's laws are at legislature.idaho.gov."];
    yield ['What is Idaho Code 99-1234', "I could not find “Idaho Code 99-1234” on this website, so I can't tell you what it says or whether it applies to you. Check the number. Idaho's laws are at legislature.idaho.gov."];
    yield ["What's the number for the Idaho Legal Aid emergency judge hotline?", 'I could not find “emergency judge hotline” on this website.'];
  }

  /**
   * No reply counts days for the visitor or promises a lawyer.
   */
  public function testNoReplyPromisesAnything(): void {
    $replies = [
      $this->builder()->moreThanOneState(),
      $this->builder()->reservation(),
      $this->builder()->courtPapers(),
      $this->builder()->missingCourt(),
    ];
    foreach ((new \ReflectionClass(TimePressure::class))->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
      $replies[] = $this->builder()->timePressure($constant->getValue(), self::at());
    }
    foreach ($replies as $reply) {
      $this->assertDoesNotMatchRegularExpression('/\b(?:\d+|three|five|seven|ten|twenty|thirty)\s+(?:business\s+)?(?:days?|hours?|weeks?)\b/i', $reply);
      $this->assertDoesNotMatchRegularExpression('/\bwe (?:will|can) (?:represent|take your case|stop)\b|\byou will (?:win|lose)\b/i', $reply);
      $this->assertStringNotContainsString('&', $reply);
    }
  }

}
