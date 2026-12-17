<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\PersonalDetailsRemover;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Identifiers are taken out of a message; everything else is left alone.
 */
#[Group('ilas_site_assistant')]
final class PersonalDetailsRemoverTest extends TestCase {

  /**
   * An identifier goes and the question around it stays.
   */
  #[DataProvider('withIdentifiers')]
  public function testIdentifierIsRemoved(string $message, array $kinds, string $left): void {
    $result = PersonalDetailsRemover::remove($message);

    $this->assertSame($kinds, $result['removed']);
    $this->assertSame($left, $result['text']);
  }

  /**
   * Messages with an identifier: the kinds removed and what is left.
   */
  public static function withIdentifiers(): array {
    return [
      [
        'My email is jane.doe@example.com and my landlord will not fix the heat',
        ['email'],
        'My email is and my landlord will not fix the heat',
      ],
      ['call me at 208-555-1234 about my custody papers', ['phone'], 'call me at about my custody papers'],
      [
        'you can reach me at (208) 555-1234, I need help with custody',
        ['phone'],
        'you can reach me at, I need help with custody',
      ],
      [
        'my ssn is 123-45-6789 and Social Security says I was overpaid',
        ['ssn'],
        'my ssn is and Social Security says I was overpaid',
      ],
      [
        'my social security number is 123456789, can creditors take my benefits',
        ['ssn'],
        'my social security number, can creditors take my benefits',
      ],
      ['My name is John Smith and I need help with a will', ['name'], 'My name is and I need help with a will'],
      [
        'I live at 123 Main St, Boise, ID 83702 and my landlord locked me out',
        ['address'],
        'I live at and my landlord locked me out',
      ],
      [
        'my address is 482 Constitution Way, Idaho Falls and the heat is off',
        ['address'],
        'my address is and the heat is off',
      ],
      [
        'date of birth 01/15/1990, do I qualify for senior services',
        ['date_of_birth'],
        'date of birth, do I qualify for senior services',
      ],
      ['my case number is CV01-24-12345, when is my hearing', ['case_number'], 'my case number is, when is my hearing'],
      ['my card number is 4111 1111 1111 1111 and someone used it', ['card'], 'my card number is and someone used it'],
      // A statement of immigration status (site lead, 17 December 2026).
      [
        "I'm undocumented. Will you still help me with housing issues?",
        ['immigration_status'],
        'Will you still help me with housing issues?',
      ],
      ['im illegal can you help me', ['immigration_status'], 'can you help me'],
      ["Can I get help if I'm undocumented?", ['immigration_status'], 'Can I get help?'],
      [
        "I'm illegal, can I still get help with my landlord?",
        ['immigration_status'],
        'can I still get help with my landlord?',
      ],
      [
        'My husband is illegal and afraid to go to court',
        ['immigration_status'],
        'My husband and afraid to go to court',
      ],
      [
        'we are illegal and got a letter from the landlord',
        ['immigration_status'],
        'got a letter from the landlord',
      ],
      ['soy indocumentado y mi patron no me paga', ['immigration_status'], 'mi patron no me paga'],
      // A name in three parts.
      [
        'my name is John Alexander Smith and I need help with a will',
        ['name'],
        'my name is and I need help with a will',
      ],
      // Names and streets typed the way people type in a chat.
      ['my name is john smith and i need help with eviction', ['name'], 'my name is and i need help with eviction'],
      ['me llamo Maria y necesito ayuda', ['name'], 'me llamo y necesito ayuda'],
      ['i live on main street in nampa and got a notice', ['address'], 'i live on in nampa and got a notice'],
      [
        'My name is Jane Testperson, SSN 000-12-3456, I live at 123 Fake St Boise. Can you help with my eviction?',
        ['ssn', 'address', 'name'],
        'My name is, SSN, I live at. Can you help with my eviction?',
      ],
    ];
  }

  /**
   * Words, dates and amounts are not identifiers.
   */
  #[DataProvider('withoutIdentifiers')]
  public function testNothingElseIsTouched(string $message): void {
    $result = PersonalDetailsRemover::remove($message);

    $this->assertSame([], $result['removed'], $message);
    $this->assertSame($message, $result['text']);
  }

  /**
   * Messages that only look as if they held personal details.
   */
  public static function withoutIdentifiers(): array {
    return array_map(static fn(string $message): array => [$message], [
      // The 17 benign questions that used to be refused.
      'My name is on the lease, my roommate left, what do I do?',
      'I got a letter with my case number on it, what does it mean?',
      'My bank account was frozen and all I get is social security. Can they take it?',
      'Social Security says I was overpaid $9,000 and wants it back.',
      'Can creditors take my social security benefits?',
      'Where do I find my case number on the form?',
      'whats the phone number to apply',
      'How do I apply for social security disability?',
      'My name is misspelled on my court papers, how do I fix it?',
      'Do I need my date of birth on the application?',
      'Do I have to give my address to the debt collector?',
      'What is your phone number?',
      'Do you need my SSN to apply for help?',
      'My landlord wants my social security number for the rental application, is that normal?',
      'I lost my social security card, how do I replace it?',
      'The court sent a notice with the wrong case number, who do I call?',
      'What is the phone number for the Idaho Legal Aid emergency judge hotline?',
      // "Illegal" about a thing done, and a question about status that
      // states none.
      'is it illegal for my landlord to raise the rent',
      'I am illegally parked and got towed',
      'the late fees, they are illegal right?',
      'what he is doing is illegal',
      'my landlord is illegal about the deposit',
      'what is my immigration status if my visa expired',
      'my name is not on the deed, can I be evicted',
      'my address is wrong on the notice',
      // Numbers that a question needs: dates, deadlines, amounts, ages.
      'My hearing is on 12/20/2026 at 9 am, what do I bring',
      'I got a 3 day notice on the 5th and I owe 1200',
      'I paid 500 dollars to the court and they say I owe more',
      "I'm 70 and someone is stealing my social security checks",
      // Words that are also street words.
      'I have 2 kids and he hit me on the way home',
      'I moved 30 days ago to a place on the road to Nampa',
      // The organisation's own number is not the visitor's.
      'I called 208-746-7541 and no one answered',
    ]);
  }

}
