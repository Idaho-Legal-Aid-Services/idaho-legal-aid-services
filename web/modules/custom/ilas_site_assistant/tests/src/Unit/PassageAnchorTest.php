<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\PassageAnchor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A passage link must open the item the passage came from.
 *
 * The anchor has to be the id the page template writes. The expectations here
 * are the template's rule (paragraph--accordion_section.html.twig and
 * paragraph--faq-smart-section.html.twig), spelled out case by case.
 */
#[Group('ilas_site_assistant')]
final class PassageAnchorTest extends TestCase {

  /**
   * Titles become anchors the way the template makes them.
   */
  #[DataProvider('titles')]
  public function testAnchorFromTitleFollowsTheTemplate(string $title, string $expected): void {
    $this->assertSame($expected, PassageAnchor::fromTitle($title));
  }

  /**
   * Titles and the anchors the page template writes for them.
   *
   * @return array<string, array{string, string}>
   *   Title and expected anchor.
   */
  public static function titles(): array {
    return [
      'plain question' => ['What is an eviction?', 'what-is-an-eviction'],
      'punctuation removed' => ['Can my landlord\'s "agent" (manager) evict me, too?', 'can-my-landlords-agent-manager-evict-me-too'],
      'slash becomes a hyphen' => ['Custody/Visitation', 'custody-visitation'],
      // The template does not collapse runs of hyphens; the assistant's older
      // rule did, and its link missed these items.
      'hyphen runs are kept' => ['Eviction - what to expect', 'eviction---what-to-expect'],
      'double space is kept as two hyphens' => ['Rent  increases', 'rent--increases'],
      'ampersand is kept' => ['Rights & duties', 'rights-&-duties'],
      'number and section sign kept' => ['3-day notice: Idaho Code § 6-303', '3-day-notice-idaho-code-§-6-303'],
      'accented capitals are lowered' => ['¿QUÉ ES UN DESALOJO?', '¿qué-es-un-desalojo'],
      'outer hyphens trimmed' => [' - Notices - ', 'notices'],
      'only punctuation' => ['?!', ''],
    ];
  }

  /**
   * A long title is cut to 80 characters, then trimmed, as in the template.
   */
  public function testLongTitleIsCutToEightyCharacters(): void {
    // 79 characters, then a space (the 80th, a hyphen after replacement), then
    // more text: the cut leaves a trailing hyphen, which is trimmed.
    $title = str_repeat('a', 79) . ' and more words after the cut';
    $this->assertSame(str_repeat('a', 79), PassageAnchor::fromTitle($title));

    // Characters are counted, not bytes.
    $accented = str_repeat('é', 90);
    $this->assertSame(str_repeat('é', 80), PassageAnchor::fromTitle($accented));
  }

  /**
   * The editor's own anchor wins; an empty one does not.
   */
  public function testCustomAnchorTakesPrecedence(): void {
    $this->assertSame('security-deposits', PassageAnchor::forItem('security-deposits', 'Getting your deposit back', 'item-12'));
    $this->assertSame('getting-your-deposit-back', PassageAnchor::forItem('', 'Getting your deposit back', 'item-12'));
    $this->assertSame('getting-your-deposit-back', PassageAnchor::forItem(NULL, 'Getting your deposit back', 'item-12'));
    // The template's "if" treats "0" as not set.
    $this->assertSame('getting-your-deposit-back', PassageAnchor::forItem('0', 'Getting your deposit back', 'item-12'));
    // A custom anchor is used exactly as typed.
    $this->assertSame('Deposit_FAQ', PassageAnchor::forItem('Deposit_FAQ', 'Getting your deposit back', 'item-12'));
  }

  /**
   * An item without a title gets the template's fallback id.
   */
  public function testItemWithoutTitleUsesTheFallback(): void {
    $this->assertSame('item-12', PassageAnchor::forItem(NULL, NULL, 'item-12'));
    $this->assertSame('faq-345', PassageAnchor::forItem('', '', 'faq-345'));
  }

}
