<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\PassageSplitter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Passages hold every word of an item once, in order, in sensible pieces.
 */
#[Group('ilas_site_assistant')]
final class PassageSplitterTest extends TestCase {

  /**
   * An item within the limit is one passage, one line per block.
   */
  public function testShortItemIsOnePassage(): void {
    $html = '<p>You have <strong>21 days</strong> to answer.</p><ul><li>File a written answer.</li><li>Pay the fee or ask for a waiver.</li></ul>';

    $this->assertSame(
      ["You have 21 days to answer.\nFile a written answer.\nPay the fee or ask for a waiver."],
      PassageSplitter::split($html),
    );
  }

  /**
   * Markup, scripts and odd white space do not reach the passage.
   */
  public function testTextIsCleaned(): void {
    $html = "<div>\n  <p>Rent&nbsp;is due&#8203; on the 1st &amp; late after the 5th.</p>\n"
      . '<script>alert("x")</script><style>p{color:red}</style><!-- note -->'
      . '<p>Call <a href="tel:+12085550100">208-555-0100</a><br>Monday to Friday</p></div>';

    $this->assertSame(
      "Rent is due on the 1st & late after the 5th.\nCall 208-555-0100\nMonday to Friday",
      PassageSplitter::plainText($html),
    );
  }

  /**
   * A table row is one line, its cells separated by a space.
   */
  public function testTableRowsStayTogether(): void {
    $html = '<table><tr><th>Household size</th><th>Monthly income</th></tr><tr><td>1</td><td>$1,632</td></tr></table>';

    $this->assertSame("Household size Monthly income\n1 $1,632", PassageSplitter::plainText($html));
  }

  /**
   * An item with no text gives no passage.
   */
  public function testEmptyItemGivesNothing(): void {
    $this->assertSame([], PassageSplitter::split(''));
    $this->assertSame([], PassageSplitter::split('<p>&nbsp;</p><div><br></div>'));
  }

  /**
   * A long item is cut between blocks, without losing or repeating a word.
   */
  public function testLongItemIsCutBetweenBlocks(): void {
    $paragraphs = [];
    for ($i = 1; $i <= 8; $i++) {
      $paragraphs[] = $this->words("p{$i}w", 120);
    }
    $html = '<p>' . implode('</p><p>', $paragraphs) . '</p>';

    $parts = PassageSplitter::split($html);

    // 960 words in blocks of 120: two blocks fill 240, a third would pass 350.
    $this->assertCount(4, $parts);
    foreach ($parts as $part) {
      $this->assertSame(240, PassageSplitter::countWords($part));
      $this->assertCount(2, explode("\n", $part), 'A part ends at a block boundary.');
    }
    $this->assertSame(
      preg_split('/\s+/', implode(' ', $paragraphs)),
      preg_split('/\s+/', implode(' ', $parts)),
      'Every word once, in order.',
    );
  }

  /**
   * A heading inside the text opens the part its block is in.
   */
  public function testHeadingStaysWithTheBlockAfterIt(): void {
    $html = '<p>' . $this->words('a', 300) . '</p>'
      . '<h3>What the notice must say</h3>'
      . '<p>' . $this->words('b', 200) . '</p>';

    $parts = PassageSplitter::split($html);

    $this->assertCount(2, $parts);
    $this->assertStringNotContainsString('What the notice must say', $parts[0]);
    $this->assertStringStartsWith("What the notice must say\nb1 ", $parts[1]);
  }

  /**
   * One block longer than a part is cut between sentences.
   */
  public function testVeryLongBlockIsCutBetweenSentences(): void {
    $sentences = [];
    for ($i = 1; $i <= 10; $i++) {
      $sentences[] = $this->words("s{$i}w", 99) . ' end' . $i . '.';
    }
    $html = '<p>' . implode(' ', $sentences) . '</p>';

    $parts = PassageSplitter::split($html);

    // Ten sentences of 100 words: three fit a part of 350.
    $this->assertSame([300, 300, 300, 100], array_map(PassageSplitter::countWords(...), $parts));
    foreach ($parts as $part) {
      $this->assertMatchesRegularExpression('/ end\d+\.$/', $part, 'A part ends at a sentence end.');
    }
    $this->assertSame(implode(' ', $sentences), implode(' ', $parts));
  }

  /**
   * Text without sentence ends is still cut, between words.
   */
  public function testBlockWithoutSentencesIsCutBetweenWords(): void {
    $text = $this->words('w', 800);

    $parts = PassageSplitter::split('<p>' . $text . '</p>');

    $this->assertSame([350, 350, 100], array_map(PassageSplitter::countWords(...), $parts));
    $this->assertSame($text, implode(' ', $parts));
  }

  /**
   * A few words left over join the part before them.
   */
  public function testShortTailJoinsThePartBeforeIt(): void {
    $html = '<p>' . $this->words('a', 340) . '</p>'
      . '<p>' . $this->words('b', 100) . '</p>'
      . '<p>' . $this->words('c', 330) . '</p>'
      . '<p>Call us to apply.</p>';

    $parts = PassageSplitter::split($html);

    // 340 | 100 + 330 would pass 350, so 100 | 330 | 4: the last four words
    // join the 330.
    $this->assertSame([340, 100, 334], array_map(PassageSplitter::countWords(...), $parts));
    $this->assertStringEndsWith("\nCall us to apply.", $parts[2]);
  }

  /**
   * An item just over the limit is two parts, not one oversized passage.
   */
  public function testLimitIsRespected(): void {
    $at_limit = '<p>' . $this->words('a', 225) . '</p><p>' . $this->words('b', 225) . '</p>';
    $over_limit = '<p>' . $this->words('a', 225) . '</p><p>' . $this->words('b', 226) . '</p>';

    $this->assertCount(1, PassageSplitter::split($at_limit));
    $this->assertSame([225, 226], array_map(PassageSplitter::countWords(...), PassageSplitter::split($over_limit)));
  }

  /**
   * Builds numbered words, so order and completeness can be checked.
   */
  private function words(string $prefix, int $count): string {
    $words = [];
    for ($i = 1; $i <= $count; $i++) {
      $words[] = $prefix . $i;
    }

    return implode(' ', $words);
  }

}
