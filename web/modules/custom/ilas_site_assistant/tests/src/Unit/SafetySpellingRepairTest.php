<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\SafetySpellingRepair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pins how the spelling second look builds its repaired copy.
 *
 * What the copy is used for is pinned in SafetySpellingSecondLookTest; which
 * words are on the lists, in SafetySpellingWordListTest.
 */
#[Group('ilas_site_assistant')]
class SafetySpellingRepairTest extends TestCase {

  /**
   * A token that is not a word becomes the nearest crisis or exception word.
   */
  #[DataProvider('repairedProvider')]
  public function testUnknownTokensAreRepaired(string $typed, string $copy): void {
    $this->assertSame($copy, (new SafetySpellingRepair())->repair($typed));
  }

  /**
   * Data provider: typed text and its repaired copy.
   */
  public static function repairedProvider(): array {
    return [
      'one edit and text-speak' => ['my husbend choaked me last nite', 'my husband choked me last night'],
      'swapped letters count once' => ['my hsuband hit me', 'my husband hit me'],
      'two edits from eight letters' => ['hes thretening to kil me', 'he is threatening to kill me'],
      'spanish' => ['mi espozo me pga', 'mi esposo me pega'],
      'apostrophe-less contraction is left alone' => ['i dont wanna liv anymor', 'i dont want to live anymore'],
      'an exception word is repaired too' => ['afraid the cuort will take them', 'afraid the court will take them'],
      'upper case is folded' => ['MY HUSBEND HIT ME', 'my husband hit me'],
      'text-speak numerals' => ['i have 2 kids', 'i have to kids'],
    ];
  }

  /**
   * Valid words, short tokens and numbers are never altered.
   */
  #[DataProvider('untouchedProvider')]
  public function testKnownTextHasNoCopy(string $typed): void {
    $this->assertNull((new SafetySpellingRepair())->repair($typed));
  }

  /**
   * Data provider: text in which nothing may change.
   */
  public static function untouchedProvider(): array {
    return [
      'correctly written' => ['my husband choked me last night'],
      'a valid word one letter from a crisis word' => ['the bill is due on the hill'],
      'a slip that forms a valid word stays' => ['my husband beets me'],
      'a valid spanish verb form near a misspelling of suicide' => ['si esto sucede los inquilinos pueden pedir ayuda'],
      'a common surname' => ['mr gunn is my landlord'],
      'a misspelling far from every list word' => ['how do i file for divorse in idaho'],
      'two edits in a seven-letter word are too many' => ['sherrif is here'],
      'two-letter tokens' => ['he is kl'],
      'numbers' => ['i owe 1200 for 3 months'],
      'empty' => [''],
    ];
  }

  /**
   * The edit distance counts a swap of neighbours once and stops early.
   */
  #[DataProvider('distanceProvider')]
  public function testDistance(string $a, string $b, int $limit, int $expected): void {
    $this->assertSame($expected, SafetySpellingRepair::distance($a, $b, $limit));
    $this->assertSame($expected, SafetySpellingRepair::distance($b, $a, $limit));
  }

  /**
   * Data provider: two strings, the limit and the distance returned.
   */
  public static function distanceProvider(): array {
    return [
      'equal' => ['kill', 'kill', 1, 0],
      'one letter changed' => ['kill', 'kull', 1, 1],
      'one letter missing' => ['kill', 'kil', 1, 1],
      'one letter extra' => ['choked', 'choaked', 1, 1],
      'neighbours swapped' => ['husband', 'hsuband', 1, 1],
      'two edits within the limit' => ['threatening', 'thretening', 2, 1],
      'two changes' => ['sheriff', 'sherrif', 2, 2],
      'over the limit is limit plus one' => ['sheriff', 'sherrif', 1, 2],
      'far apart stops at limit plus one' => ['landlord', 'kill', 2, 3],
    ];
  }

  /**
   * One edit under eight letters, two from eight.
   */
  public function testAllowedEdits(): void {
    $this->assertSame(1, SafetySpellingRepair::allowedEdits(3));
    $this->assertSame(1, SafetySpellingRepair::allowedEdits(7));
    $this->assertSame(2, SafetySpellingRepair::allowedEdits(8));
  }

  /**
   * The setting switches the second look off; a missing key leaves it on.
   */
  public function testSettingSwitchesItOff(): void {
    $typed = 'my husbend hit me';

    $off = new SafetySpellingRepair($this->configFactoryWith(['safety_spelling_second_look' => FALSE]));
    $this->assertFalse($off->isEnabled());
    $this->assertNull($off->repair($typed));

    $on = new SafetySpellingRepair($this->configFactoryWith(['safety_spelling_second_look' => TRUE]));
    $this->assertTrue($on->isEnabled());
    $this->assertSame('my husband hit me', $on->repair($typed));

    $missing = new SafetySpellingRepair($this->configFactoryWith([]));
    $this->assertTrue($missing->isEnabled(), 'A site whose config does not have the key yet behaves like the default.');
  }

  /**
   * A config factory whose assistant settings return the given values.
   */
  private function configFactoryWith(array $settings): ConfigFactoryInterface {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn(string $key) => $settings[$key] ?? NULL);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    return $configFactory;
  }

}
