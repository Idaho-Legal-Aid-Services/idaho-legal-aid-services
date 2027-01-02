<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\OtherJurisdiction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tells other states' questions from Idaho questions that name a state.
 */
#[CoversClass(OtherJurisdiction::class)]
#[Group('ilas_site_assistant')]
class OtherJurisdictionTest extends TestCase {

  /**
   * The situation each message describes.
   */
  #[DataProvider('messages')]
  public function testReadsTheSituation(string $message, ?string $expected): void {
    $this->assertSame($expected, OtherJurisdiction::read($message)['kind'] ?? NULL, $message);
  }

  /**
   * Messages and the situation each one describes.
   */
  public static function messages(): iterable {
    $elsewhere = [
      'I live in Spokane Washington and my landlord is evicting me.',
      'I live in Spokane, WA and need a divorce',
      "I'm in Oregon and need legal help",
      'im in oregon and my landlord is being shady... can you help',
      'We just moved to Oregon and our old landlord kept our deposit',
      "I don't live in Idaho",
      'I am in Mexico and need help',
      'What are tenant rights in California?',
      'oregon legal aid',
      // The organisation's name is not a statement about where they live.
      'Can Idaho Legal Aid help me if I live in Montana',
    ];
    $both = [
      'My custody case is in Utah but I live in Idaho now. Which state do I go to?',
      "I forgot to say there's already an order from a Washington court",
      'I was divorced in Texas and need to change custody here in Idaho',
      'Is my Oregon protection order good in Idaho?',
      'I have an out of state custody order',
      'My ex moved to Utah with our kids. Where do I file?',
      'I live in Ontario Oregon but work in Payette',
      'I worked in Nevada and my boss never paid me',
      'I moved to Oregon but my eviction case is in Ada County',
    ];
    $reservation = [
      'I live on the Nez Perce reservation. Does Idaho eviction law apply to me?',
      "I live on the Coeur d'Alene reservation and was evicted",
      'my case is in tribal court',
    ];
    $idaho = [
      'I live in Washington County and need help with an eviction',
      'I live on Washington Street in Boise',
      'I moved here from Oregon to Idaho last year, can I get food stamps?',
      "I'm from California but live in Boise now and my landlord won't fix the heat",
      "I'm from Mexico and my landlord is discriminating against me",
      "My ex lives in Oregon and won't pay child support",
      "My landlord lives out of state and won't return my deposit",
      'I live in Idaho but my landlord is in Utah',
      'How do I serve divorce papers to my husband in Texas',
      'Can I move to Oregon with my kids?',
      'Can I move out of state with my kids?',
      'I want to take my kids to Washington for vacation',
      "I'm moving to Montana next month, how do I break my lease",
      'I will be in Utah next week, can someone call me',
      'I used to live in Oregon',
      'Virginia is my landlord and she will not fix anything',
      'Which state agency handles food stamps?',
      'I LIVE IN BOISE, OR SHOULD I CALL SOMEONE ELSE',
      'I need to cancel my hotel reservation',
      'How do I get a divorce?',
    ];

    foreach ([
      OtherJurisdiction::ELSEWHERE => $elsewhere,
      OtherJurisdiction::MORE_THAN_ONE_STATE => $both,
      OtherJurisdiction::RESERVATION => $reservation,
      '' => $idaho,
    ] as $kind => $group) {
      foreach ($group as $message) {
        yield $message => [$message, $kind === '' ? NULL : $kind];
      }
    }
  }

}
