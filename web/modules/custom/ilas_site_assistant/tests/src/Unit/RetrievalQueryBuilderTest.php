<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\RetrievalQueryBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The wider keyword query drops function words and nothing that carries meaning.
 */
#[Group('ilas_site_assistant')]
final class RetrievalQueryBuilderTest extends TestCase {

  /**
   * Function words go; the words that say what is asked stay, in order.
   */
  public function testFunctionWordsAreLeftOut(): void {
    $this->assertSame(
      ['landlord', 'keep', 'security', 'deposit'],
      RetrievalQueryBuilder::contentWords('Can my landlord keep my security deposit?'),
    );
    $this->assertSame(['evicted'], RetrievalQueryBuilder::contentWords('I am getting evicted'));
    $this->assertSame([], RetrievalQueryBuilder::contentWords('what do I do'));
    $this->assertSame([], RetrievalQueryBuilder::contentWords('   '));
  }

  /**
   * Negations, numbers, amounts and acronyms are never dropped or changed.
   */
  public function testMeaningCarryingWordsAreKept(): void {
    $this->assertSame(
      ['landlord', 'not', 'returned', 'deposit', '21', 'days'],
      RetrievalQueryBuilder::contentWords('My landlord has not returned the deposit after 21 days.'),
    );
    $this->assertSame(
      ['evicted', 'without', 'notice'],
      RetrievalQueryBuilder::contentWords('Can I be evicted without notice?'),
    );
    $this->assertSame(
      ['owe', '$1,500', 'never', 'signed', 'lease'],
      RetrievalQueryBuilder::contentWords('I owe $1,500 but never signed a lease'),
    );
    $this->assertSame(
      ['ssi', 'ssdi', 'no', 'income'],
      RetrievalQueryBuilder::contentWords('SSI or SSDI with no income?'),
    );
    $this->assertSame(
      ["can't", 'pay', '50%', 'rent'],
      RetrievalQueryBuilder::contentWords("I can't pay 50% of the rent"),
    );
  }

  /**
   * A repeated word is searched once; Spanish words pass through untouched.
   */
  public function testRepeatedWordsAndOtherLanguages(): void {
    $this->assertSame(['rent', 'late', 'fee'], RetrievalQueryBuilder::contentWords('rent late fee rent'));
    $this->assertSame(
      ['puedo', 'ser', 'desalojado', 'sin', 'aviso'],
      RetrievalQueryBuilder::contentWords('¿Puedo ser desalojado sin aviso?'),
    );
  }

}
