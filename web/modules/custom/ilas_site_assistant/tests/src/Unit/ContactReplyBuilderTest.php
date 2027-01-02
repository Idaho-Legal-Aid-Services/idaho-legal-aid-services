<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\AdviceLineSchedule;
use Drupal\ilas_site_assistant\Service\ContactReplyBuilder;
use Drupal\ilas_site_assistant\Service\OfficeDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The four contact replies read exactly as the site lead approved them.
 */
#[Group('ilas_site_assistant')]
final class ContactReplyBuilderTest extends TestCase {

  /**
   * Office records as OfficeDirectory returns them.
   */
  private const OFFICES = [
    'boise' => [
      'slug' => 'boise',
      'name' => 'Boise',
      'phone' => '208-746-7541',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'Monday, Tuesday, and Thursday: 8:30 a.m. to 4:30 p.m.; Wednesday: by appointment only; Friday: 8:30 a.m. to 3:00 p.m.',
      'url' => '/contact/offices/boise',
      'poisoned' => FALSE,
    ],
    'coeur_dalene' => [
      'slug' => 'coeur_dalene',
      'name' => "Coeur d'Alene",
      'phone' => '208-746-7541',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'This office is currently closed to the public for in-person visits. We can still help by phone.',
      'url' => '/contact/offices/coeur-dalene',
      'poisoned' => FALSE,
    ],
    'lewiston' => [
      'slug' => 'lewiston',
      'name' => 'Lewiston',
      'phone' => '208-413-9437',
      'email' => 'contact@idaholegalaid.org',
      'hours' => 'Monday, Tuesday, Thursday: 8:30 a.m. to 4:30 p.m. and Friday: 8:30 a.m. to 3:00 p.m.',
      'url' => '/contact/offices/lewiston',
      'poisoned' => FALSE,
    ],
    'nampa' => [
      'slug' => 'nampa',
      'name' => 'Nampa',
      // A record whose details were withheld by the directory's stale-data
      // guard: no number, so it cannot be offered.
      'phone' => '',
      'email' => 'someone-else@example.org',
      'hours' => '',
      'url' => '/contact/offices',
      'poisoned' => TRUE,
    ],
  ];

  /**
   * Builds the service over a fixed office list.
   */
  private function builder(array $offices = self::OFFICES): ContactReplyBuilder {
    $directory = new class($offices) extends OfficeDirectory {

      public function __construct(private array $records) {}

      /**
       * {@inheritdoc}
       */
      public function all(): array {
        return $this->records;
      }

      /**
       * {@inheritdoc}
       */
      public function get(string $slug): ?array {
        return $this->records[$slug] ?? NULL;
      }

    };

    return new ContactReplyBuilder($directory, new AdviceLineSchedule(), $this->translation());
  }

  /**
   * A translator that returns the English source string unchanged.
   *
   * Placeholders are left for TranslatableMarkup to fill in, so a value is
   * escaped for HTML exactly as it is on the site. A stand-in that filled
   * them in itself would hide an escaped apostrophe in an office name.
   */
  private function translation(): TranslationInterface {
    return new class implements TranslationInterface {

      /**
       * {@inheritdoc}
       */
      public function translate($string, array $args = [], array $options = []) {
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        return new TranslatableMarkup($string, $args, $options, $this);
      }

      /**
       * {@inheritdoc}
       */
      public function translateString(TranslatableMarkup $translated_string) {
        return $translated_string->getUntranslatedString();
      }

      /**
       * {@inheritdoc}
       */
      public function formatPlural($count, $singular, $plural, array $args = [], array $options = []) {
        return $count == 1 ? $singular : $plural;
      }

      /**
       * {@inheritdoc}
       */
      public function selectPluralForm(int|float $count, string $string, ?string $langcode = NULL): string {
        $forms = explode("\03", $string);
        return $count == 1 ? $forms[0] : ($forms[1] ?? $forms[0]);
      }

    };
  }

  /**
   * A moment in Mountain time.
   */
  private static function at(string $when): \DateTimeImmutable {
    return new \DateTimeImmutable($when, new \DateTimeZone('America/Boise'));
  }

  /**
   * The reply while the chat is off: emergency numbers and three ways on.
   */
  public function testChatOff(): void {
    // Without an office directory: it must not depend on site content.
    $builder = new ContactReplyBuilder(NULL, new AdviceLineSchedule(), $this->translation());
    $reply = $builder->chatOff(['apply' => '/apply-for-help', 'offices' => '/contact/offices']);

    $this->assertSame(implode("\n\n", [
      "The chat is turned off right now, so I can't answer questions.",
      'If you are in danger, call 911. If you are thinking about suicide, call or text 988.',
      'For legal help, call the Legal Advice Line at 208-746-7541 (Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time), or apply online at any time.',
    ]), $reply['message']);
    $this->assertSame([
      ['label' => 'Call (208) 746-7541', 'url' => 'tel:208-746-7541', 'type' => 'hotline'],
      ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
      ['label' => 'Find an Office', 'url' => '/contact/offices', 'type' => 'offices'],
    ], $reply['links']);
  }

  /**
   * While the line takes calls the reply says so and until when.
   */
  public function testAdviceLineOpen(): void {
    $reply = $this->builder()->adviceLineOpenNow(self::at('2026-12-15 11:20'));

    $this->assertSame('open', $reply['state']);
    $this->assertSame('Yes, the Legal Advice Line is open right now. It takes calls until 1:30 p.m. Mountain time (12:30 p.m. Pacific). Call 208-746-7541. The line is closed on holidays.', $reply['message']);
    $this->assertSame('/Legal-Advice-Line', $reply['source_url']);
  }

  /**
   * Before opening on a day the line takes calls.
   */
  public function testAdviceLineOpensLaterToday(): void {
    $reply = $this->builder()->adviceLineOpenNow(self::at('2026-12-14 08:05'));

    $this->assertSame('opens_today', $reply['state']);
    $this->assertSame('The Legal Advice Line opens today at 10:00 a.m. Mountain time (9:00 a.m. Pacific) and takes calls until 1:30 p.m. Call 208-746-7541. The line is closed on holidays.', $reply['message']);
  }

  /**
   * Closed: the reply names the next day the line opens.
   */
  public function testAdviceLineClosed(): void {
    $thursday = $this->builder()->adviceLineOpenNow(self::at('2026-12-17 11:00'));
    $this->assertSame('closed', $thursday['state']);
    $this->assertSame('The Legal Advice Line is closed right now. It next opens Monday at 10:00 a.m. Mountain time (9:00 a.m. Pacific). Its hours are Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time. You can apply online at any time.', $thursday['message']);

    $monday_afternoon = $this->builder()->adviceLineOpenNow(self::at('2026-12-14 15:00'));
    $this->assertStringContainsString('It next opens Tuesday at 10:00 a.m. Mountain time', $monday_afternoon['message']);
    $this->assertStringNotContainsString('open right now', $monday_afternoon['message']);
  }

  /**
   * The email reply gives the office pages' address and how to apply.
   */
  public function testEmail(): void {
    $reply = $this->builder()->email();

    $this->assertSame(
      "Yes. You can email Idaho Legal Aid Services at contact@idaholegalaid.org.\n\n"
      . 'An email is not an application for legal help. To ask for help, apply online or call the Legal Advice Line at 208-746-7541 (Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time).',
      $reply['message']
    );
    $this->assertSame('contact@idaholegalaid.org', $reply['email']);
  }

  /**
   * No address on the office pages: no email reply, and none is made up.
   */
  public function testEmailIsNotInvented(): void {
    $without = array_map(static fn(array $office): array => ['email' => ''] + $office, self::OFFICES);
    $this->assertNull($this->builder($without)->email());

    // A withheld record's address does not count either.
    $only_withheld = ['nampa' => self::OFFICES['nampa']];
    $this->assertNull($this->builder($only_withheld)->email());
    $this->assertSame('', $this->builder($only_withheld)->contactEmail());
  }

  /**
   * After a dropped call the assistant asks which office, with one choice each.
   */
  public function testDroppedCallAsksWhichOffice(): void {
    $reply = $this->builder()->droppedCallAsk();

    $this->assertSame('Sorry your call was cut off. Which office did you call?', $reply['message']);
    $this->assertSame(
      [
        ['id' => 'boise', 'label' => 'Boise'],
        ['id' => 'coeur_dalene', 'label' => "Coeur d'Alene"],
        ['id' => 'lewiston', 'label' => 'Lewiston'],
        ['id' => 'legal_advice_line', 'label' => 'Legal Advice Line'],
      ],
      $reply['choices'],
      'An office without a published number is not offered.'
    );
  }

  /**
   * The second step gives that office's own number and hours.
   */
  public function testDroppedCallGivesTheOfficeNumber(): void {
    $builder = $this->builder();

    $lewiston = $builder->droppedCallAnswer('lewiston');
    $this->assertSame('Please call the Lewiston office again at (208) 413-9437. Its hours are Monday, Tuesday, Thursday: 8:30 a.m. to 4:30 p.m. and Friday: 8:30 a.m. to 3:00 p.m. This chat cannot arrange a call back.', $lewiston['message']);
    $this->assertSame('/contact/offices/lewiston', $lewiston['source_url']);

    $boise = $builder->droppedCallAnswer('boise');
    $this->assertStringStartsWith('Please call the Boise office again at (208) 746-7541. Its hours are Monday, Tuesday, and Thursday: 8:30 a.m.', $boise['message']);
    $this->assertStringEndsWith('Friday: 8:30 a.m. to 3:00 p.m. This chat cannot arrange a call back.', $boise['message']);

    // An office page that holds a sentence instead of hours keeps its sentence.
    $closed_to_visitors = $builder->droppedCallAnswer('coeur_dalene');
    $this->assertSame("Please call the Coeur d'Alene office again at (208) 746-7541. This office is currently closed to the public for in-person visits. We can still help by phone. This chat cannot arrange a call back.", $closed_to_visitors['message']);

    $line = $builder->droppedCallAnswer(ContactReplyBuilder::ADVICE_LINE_CHOICE);
    $this->assertSame('Please call the Legal Advice Line again at 208-746-7541. Its hours are Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time. This chat cannot arrange a call back.', $line['message']);
  }

  /**
   * No number is given for an unknown office or one whose details are withheld.
   */
  public function testDroppedCallNeverGuessesNumber(): void {
    $builder = $this->builder();

    $this->assertNull($builder->droppedCallAnswer('nampa'));
    $this->assertNull($builder->droppedCallAnswer('spokane'));
    $this->assertNull($builder->droppedCallAnswer(''));
  }

  /**
   * The eligibility reply states the FAQ's rule and decides nothing.
   */
  public function testEligibility(): void {
    $reply = $this->builder()->eligibility();

    $this->assertSame(
      "I can't tell you from this chat whether you qualify. That is decided when you apply.\n\n"
      . 'In general, Idaho Legal Aid Services helps people whose household income is at or below 125% of the federal poverty level. That limit depends on how many people live in your household. Your assets, the type of legal problem and our priorities also count, so not everyone under the income limit gets help.' . "\n\n"
      . 'Applying is free. Apply online, or call the Legal Advice Line at 208-746-7541.',
      $reply['message']
    );
    $this->assertDoesNotMatchRegularExpression('/\byou (do|do not|don\'t|would|will) qualify\b/i', $reply['message']);
  }

  /**
   * Each kind of question is told apart from messages that only look like it.
   */
  #[DataProvider('messages')]
  public function testWhichQuestionIsAsked(string $message, bool $dropped_call, bool $email, bool $names_line, bool $asks_when): void {
    $this->assertSame($dropped_call, ContactReplyBuilder::reportsDroppedCall($message), 'dropped call');
    $this->assertSame($email, ContactReplyBuilder::asksForEmail($message), 'email');
    $this->assertSame($names_line, ContactReplyBuilder::namesAdviceLine($message), 'names the advice line');
    $this->assertSame($asks_when, ContactReplyBuilder::asksWhenAdviceLineIsOpen($message), 'asks when');
  }

  /**
   * Messages: dropped call, asks for email, names the line, asks when.
   */
  public static function messages(): array {
    return [
      ['I got disconnected during my phone call with your office. How do I get a call back?', TRUE, FALSE, FALSE, FALSE],
      ['my call got cut off', TRUE, FALSE, FALSE, FALSE],
      ['the line dropped', TRUE, FALSE, FALSE, FALSE],
      ['my call to your office got cut off', TRUE, FALSE, FALSE, FALSE],
      ['the phone call with the Boise office was dropped', TRUE, FALSE, FALSE, FALSE],
      ['I was on a call with legal aid and the line went dead', TRUE, FALSE, FALSE, FALSE],
      // A phone line cut off by the phone company is not a dropped call.
      ['my phone line was cut off for nonpayment, where is your office', FALSE, FALSE, FALSE, FALSE],
      ['we got disconnected', TRUE, FALSE, FALSE, FALSE],
      ['I was on the phone with you and we got cut off', TRUE, FALSE, FALSE, FALSE],
      ['your office hung up on me', TRUE, FALSE, FALSE, FALSE],
      ['I lost the call', TRUE, FALSE, FALSE, FALSE],
      // Calls with somebody else, and things other than calls.
      ['I was on the phone with my landlord and we got cut off', FALSE, FALSE, FALSE, FALSE],
      ['my call to the power company got cut off', FALSE, FALSE, FALSE, FALSE],
      ['I hung up on a debt collector', FALSE, FALSE, FALSE, FALSE],
      ['My utilities were disconnected', FALSE, FALSE, FALSE, FALSE],
      ['I was disconnected yesterday and need help with my electric bill', FALSE, FALSE, FALSE, FALSE],
      ['my phone service got disconnected', FALSE, FALSE, FALSE, FALSE],
      ['we got cut off, how do I reach the Boise office', TRUE, FALSE, FALSE, FALSE],
      // Cut off, but not a call.
      ['my food stamps got cut off', FALSE, FALSE, FALSE, FALSE],
      ['My power was cut off and I called your office', FALSE, FALSE, FALSE, FALSE],
      ['I was cut off from Medicaid, where is your office', FALSE, FALSE, FALSE, FALSE],
      // Wanting a call back is not a dropped call.
      ['can someone call me back about my application', FALSE, FALSE, FALSE, FALSE],
      ['Is there an email address where I can send questions?', FALSE, TRUE, FALSE, FALSE],
      ['what is your e-mail', FALSE, TRUE, FALSE, FALSE],
      // Already wrote: not asking for the address.
      ['I emailed your office last week', FALSE, FALSE, FALSE, FALSE],
      ['I sent an email and nobody answered', FALSE, FALSE, FALSE, FALSE],
      ['Is the advice line open today?', FALSE, FALSE, TRUE, TRUE],
      ['what are the hotline hours', FALSE, FALSE, TRUE, TRUE],
      ['can I call the hotline now', FALSE, FALSE, TRUE, TRUE],
      ['legal advice line', FALSE, FALSE, TRUE, FALSE],
    ];
  }

  /**
   * The two replies about an application read as the site lead approved them.
   */
  public function testApplicationReplies(): void {
    $builder = $this->builder();

    $this->assertSame(
      'Thank you for applying. Once your application has been reviewed, an intake specialist will contact you. This chat cannot see your application or say how long that will take.' . "\n\n"
      . 'If your problem is urgent, or you want to check on your application, call the Legal Advice Line at 208-746-7541 (Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time).',
      $builder->applicationStatus()['message']
    );
    $this->assertSame(
      'Sorry the online application is giving you trouble. You can apply by phone instead: call 208-746-7541, Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time, or visit your local office.' . "\n\n"
      . 'Please tell the person you speak to which county you could not pick, so we can fix the form.',
      $builder->applicationTrouble()['message']
    );
    // No waiting time is promised: the site gives none.
    $this->assertDoesNotMatchRegularExpression('/\\b\\d+\\s+(business\\s+)?(day|week|hour)s?\\b/i', $builder->applicationStatus()['message']);
  }

  /**
   * Only questions about an application for legal help are taken.
   */
  #[DataProvider('applicationMessages')]
  public function testWhichApplicationQuestionIsAsked(string $message, ?string $expected): void {
    $this->assertSame($expected, ContactReplyBuilder::applicationRequest($message), $message);
  }

  /**
   * Messages and the application question each asks, if any.
   */
  public static function applicationMessages(): array {
    $status = ContactReplyBuilder::REQUEST_APPLICATION_STATUS;
    $trouble = ContactReplyBuilder::REQUEST_APPLICATION_TROUBLE;
    $person = ContactReplyBuilder::REQUEST_PERSON;
    $someone_else = ContactReplyBuilder::REQUEST_FOR_SOMEONE_ELSE;
    $call_back = ContactReplyBuilder::REQUEST_CALL_BACK;
    return [
      ['I already applied. How long until someone calls me?', $status],
      ['I applied online last week and nobody has called', $status],
      ['what is the status of my application', $status],
      ['I submitted my application, what happens next', $status],
      ['The online application will not let me pick my county. What should I do?', $trouble],
      ['your form is broken, it keeps giving an error', $trouble],
      ['I cant submit the application form', $trouble],
      // Somebody else's application.
      ['I already applied for SSI, how long until I hear back', NULL],
      ['I applied for a job with you, when will I hear back', NULL],
      ['what is the status of my unemployment application', NULL],
      ['my landlord will not accept my rental application', NULL],
      ['I applied for a protection order, how long does it take', NULL],
      ['the court form wont let me save', NULL],
      // Not yet applied, or nothing wrong.
      ['how do I apply for help', NULL],
      ['can I apply online', NULL],
      // For somebody else.
      ['Can I apply on behalf of my elderly mother?', $someone_else],
      ['can i fill out the application for my brother', $someone_else],
      ['My son needs help with his eviction, can I apply for him?', $someone_else],
      ['can I apply for her', $someone_else],
      ['My son gets SSI, can I apply for him?', NULL],
      ['Can I apply for them to be removed from the lease', NULL],
      ['how do I apply for food stamps for my mom', NULL],
      ['how do I apply for guardianship for my mother', NULL],
      ['how do I apply for help for a divorce', NULL],
      // A person, and nothing else.
      ['I need to talk to a person. How do I reach someone?', $person],
      ['Can I talk to a person?', $person],
      ['can i talk to a real person about my problem', $person],
      ['let me talk to a real person', $person],
      ['Are you a real person?', $person],
      ['can I talk to a real person about my eviction', NULL],
      ['I have a complaint and need to speak to someone', NULL],
      ['How do I talk to someone who knows about wills', NULL],
      ['I want to talk to a lawyer', NULL],
      ['someone is trying to hurt me I need to talk to someone', NULL],
      // To be called.
      ["Can someone call me back? I can't be on hold", $call_back],
      ['please call me', $call_back],
      ['call me at 208-555-1234', $call_back],
      ['I need a lawyer to call me', $call_back],
      ['how do I request a callback', $call_back],
      ['do you guys call people back', $call_back],
      ['Can someone call me back today about a custody emergency', NULL],
      ['Can my landlord call me every day', NULL],
      ['they call me like 10 times a day can they do that', NULL],
      ['my boss calls me names', NULL],
      ['I need a call back from my caseworker', NULL],
      ['I already applied. Will someone call me?', $status],
    ];
  }

  /**
   * A visitor who wants a person is told how to reach one at this moment.
   */
  public function testPerson(): void {
    $this->assertSame(implode("\n\n", [
      'I am an automated assistant, so you will need to call or write to reach a person.',
      'The Legal Advice Line is closed right now. It next opens Monday at 10:00 a.m. Mountain time (9:00 a.m. Pacific), except on holidays. The number is 208-746-7541. You can apply online now.',
      'You can also contact the office nearest you, or email contact@idaholegalaid.org.',
    ]), $this->builder()->person(self::at('2026-12-17 11:00'))['message']);
    $open = $this->builder([])->person(self::at('2026-12-15 11:20'))['message'];
    $this->assertStringContainsString('Call the Legal Advice Line now at 208-746-7541. It takes calls until 1:30 p.m. Mountain time (12:30 p.m. Pacific), except on holidays. You can also apply online.', $open);
    // No address on the site, so none is given.
    $this->assertStringEndsWith("\n\nYou can also contact the office nearest you.", $open);
  }

  /**
   * Nobody can be called from the chat; the advice line does call back.
   */
  public function testCallBack(): void {
    $this->assertSame(implode("\n\n", [
      "I can't set up a call from this chat.",
      'When you call the Legal Advice Line, staff try to take your call right away. If they are all busy, someone will call you back. Have a number ready where they can reach you.',
      'The Legal Advice Line is closed right now. It next opens Monday at 10:00 a.m. Mountain time (9:00 a.m. Pacific), except on holidays. The number is 208-746-7541. You can apply online now.',
    ]), $this->builder()->callBack(self::at('2026-12-17 11:00'))['message']);
  }

  /**
   * The site does not say how to apply for somebody else.
   */
  public function testForSomeoneElse(): void {
    $this->assertSame(
      'Our website does not say how to apply for someone else, so please ask us. Call the Legal Advice Line at 208-746-7541 (Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time) and say who you are calling for.',
      $this->builder()->forSomeoneElse()['message'],
    );
  }

  /**
   * A choice button's id is read strictly: an office slug and nothing else.
   */
  public function testChoiceFromButtonId(): void {
    $this->assertSame('lewiston', ContactReplyBuilder::choiceFromButtonId('dropped_call:lewiston'));
    $this->assertSame('legal_advice_line', ContactReplyBuilder::choiceFromButtonId('dropped_call:legal_advice_line'));
    $this->assertNull(ContactReplyBuilder::choiceFromButtonId('legal_advice_line'));
    $this->assertNull(ContactReplyBuilder::choiceFromButtonId('dropped_call:'));
    $this->assertNull(ContactReplyBuilder::choiceFromButtonId('dropped_call:../etc'));
    $this->assertNull(ContactReplyBuilder::choiceFromButtonId(''));
  }

  /**
   * Without an office list only the replies that need no office are given.
   */
  public function testWithoutAnOfficeList(): void {
    $builder = new ContactReplyBuilder(NULL, new AdviceLineSchedule(), $this->translation());

    $this->assertNull($builder->email());
    $this->assertNull($builder->droppedCallAsk());
    $this->assertNull($builder->droppedCallAnswer('boise'));
    $this->assertNotNull($builder->droppedCallAnswer(ContactReplyBuilder::ADVICE_LINE_CHOICE));
    $this->assertStringStartsWith("I can't tell you from this chat", $builder->eligibility()['message']);
    $this->assertSame('open', $builder->adviceLineOpenNow(self::at('2026-12-15 11:20'))['state']);
  }

  /**
   * Directory numbers are shown the way the office pages write them.
   */
  public function testDisplayPhone(): void {
    $this->assertSame('(208) 413-9437', ContactReplyBuilder::displayPhone('208-413-9437'));
    $this->assertSame('(208) 746-7541', ContactReplyBuilder::displayPhone('2087467541'));
    $this->assertSame('746-7541', ContactReplyBuilder::displayPhone('746-7541'));
  }

  /**
   * Questions about our hours are recognised, other hours are not.
   */
  #[DataProvider('hoursQuestions')]
  public function testAsksForHours(string $message, bool $asks, bool $calls_only = FALSE): void {
    $this->assertSame($asks, ContactReplyBuilder::asksForHours($message));
    if ($asks) {
      $this->assertSame($calls_only, ContactReplyBuilder::asksAboutCalling($message));
    }
  }

  /**
   * Messages, whether they ask for our hours, and whether only for calling.
   */
  public static function hoursQuestions(): array {
    return [
      ['What are your hours?', TRUE],
      ["what're your hours", TRUE],
      ['what are the hours... can i go after work', TRUE],
      ['hours', TRUE],
      ['What about hours?', TRUE],
      ['Hours of operation and phone number', TRUE],
      ['Hi, when are you open?', TRUE],
      ['are you open on friday', TRUE],
      ['is the Boise office open today', TRUE],
      ['how late are you open', TRUE],
      ['do you have weekend hours', TRUE],
      ['what are your phone hours', TRUE, TRUE],
      ['when can I call', TRUE, TRUE],
      ['what hours can i call', TRUE, TRUE],
      ['My hours got cut and I need food assistance right now', FALSE],
      ['My hearing is in 24 hours and I need immediate guidance', FALSE],
      ['my boss changed my hours', FALSE],
      ['what are the court hours', FALSE],
      ['when can I call the police', FALSE],
      ['are you open to taking my case', FALSE],
      ['how much will my lawyer charge per hour', FALSE],
      ['I got an eviction notice and I need to know when you are open because I have to be out by Friday', FALSE],
    ];
  }

  /**
   * The hours reply gives the line's hours and points to the offices.
   */
  public function testHours(): void {
    $line = 'The Legal Advice Line takes calls Monday to Wednesday, 10:00 a.m. to 1:30 p.m. Mountain time. Call 208-746-7541. The line is closed on holidays.';

    $this->assertSame(
      $line . "\n\nEach office has its own hours. You can find them on the page of the office.",
      $this->builder()->hours()['message'],
    );
    $this->assertSame($line, $this->builder()->hours(TRUE)['message']);
  }

}
