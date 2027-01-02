<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Controller\AssistantApiController;
use Drupal\ilas_site_assistant\Service\AnalyticsLogger;
use Drupal\ilas_site_assistant\Service\PdfGuideFinder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * When a reply gets the "Also in these guides" block, and what is in it.
 */
#[Group('ilas_site_assistant')]
final class PdfGuidesInReplyTest extends TestCase {

  /**
   * What the finder returns for one PDF.
   */
  private const OFFER = [
    'title' => 'Custody basics guide',
    'label' => 'Custody basics guide (PDF, page 4)',
    'url' => '/sites/default/files/2025-12/custody-basics-guide.pdf#page=4',
    'format' => 'PDF',
    'page' => 4,
    'language' => 'en',
    'media_id' => 313,
    'source_class' => 'pdf_passage',
    'score' => 0.58,
  ];

  /**
   * Calls made to the finder: question, language, best page-text score.
   *
   * @var array<int, array{0: string, 1: string, 2: float}>
   */
  private array $asked = [];

  /**
   * Events counted for the admin report.
   *
   * @var array<int, array{0: string, 1: string}>
   */
  private array $counted = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/controller_test_bootstrap.php';
  }

  /**
   * A reply that searched page text gets the PDFs the finder offers.
   */
  public function testReplyThatSearchedPageTextGetsTheGuides(): void {
    $results = [
      ['id' => 'faq_1', 'source_class' => 'passage_vector', 'vector_score' => 0.50, 'url' => '/resources/custody#a'],
      ['id' => 'faq_2', 'source_class' => 'passage_vector', 'vector_score' => 0.62, 'url' => '/resources/custody#b'],
      ['id' => 'res_3', 'source_class' => 'resource_lexical', 'score' => 99, 'url' => '/resources/divorce'],
    ];

    $reply = $this->reply(['type' => 'faq', 'message' => 'I found this:', 'results' => $results], [self::OFFER]);

    $this->assertSame([['how does custody work', 'en', 0.62]], $this->asked, 'Asked once, with the best page-text score.');
    $this->assertSame('Also in these guides:', $reply['guides_label']);
    $this->assertSame([
      [
        'title' => 'Custody basics guide',
        'label' => 'Custody basics guide (PDF, page 4)',
        'url' => '/sites/default/files/2025-12/custody-basics-guide.pdf#page=4',
        'format' => 'PDF',
        'page' => 4,
        'language' => 'en',
      ],
    ], $reply['guides'], 'Only what the visitor needs: no score, no ids.');
    $this->assertSame($results, $reply['results'], 'The PDFs never enter the results.');
    $this->assertSame('I found this:', $reply['message']);
    $this->assertSame([['pdf_guide_offered', '1']], $this->counted);
  }

  /**
   * A search that found nothing may still point to a guide.
   */
  public function testSearchThatFoundNothingMayPointToGuide(): void {
    $one = $this->reply(['type' => 'faq', 'message' => 'Nothing found.', 'results' => []], [self::OFFER]);
    $this->assertSame([['how does custody work', 'en', 0.0]], $this->asked);
    $this->assertSame('This guide may cover it:', $one['guides_label']);

    $two = $this->reply(['type' => 'resources', 'message' => 'Nothing found.', 'results' => []], [
      self::OFFER,
      ['title' => 'Other'] + self::OFFER,
    ]);
    $this->assertSame('These guides may cover it:', $two['guides_label']);
    $this->assertCount(2, $two['guides']);
  }

  /**
   * Other replies are left alone, and the finder is not even asked.
   */
  public function testOtherRepliesAreLeftAlone(): void {
    $untouched = [
      'no results and not a search' => ['type' => 'navigation', 'message' => 'Here is the page.', 'results' => []],
      'a refusal' => ['type' => 'refusal', 'message' => 'I can not give legal advice.'],
      'results from the earlier search only' => [
        'type' => 'faq',
        'message' => 'I found this:',
        'results' => [['id' => 'faq_1', 'source_class' => 'faq_vector', 'vector_score' => 0.9]],
      ],
      'a reply written in advance' => [
        'type' => 'navigation',
        'message' => 'More than one state may be involved here.',
        'results' => [['id' => 'faq_1', 'source_class' => 'passage_vector', 'vector_score' => 0.9]],
        '_written_reply' => TRUE,
      ],
      'resource cards only' => [
        'type' => 'resources',
        'message' => 'Resources:',
        'results' => [['id' => 'res_1', 'source_class' => 'resource_lexical', 'score' => 80]],
      ],
    ];
    foreach ($untouched as $name => $response) {
      $this->assertSame($response, $this->reply($response, [self::OFFER]), $name);
      $this->assertSame([], $this->asked, $name);
    }
    $this->assertSame([], $this->counted);
  }

  /**
   * Nothing to offer, switched off, or not installed: the reply is unchanged.
   */
  public function testNothingToOfferLeavesTheReplyUnchanged(): void {
    $response = [
      'type' => 'faq',
      'message' => 'I found this:',
      'results' => [['id' => 'faq_1', 'source_class' => 'passage_vector', 'vector_score' => 0.7]],
    ];

    $this->assertSame($response, $this->reply($response, []));
    $this->assertCount(1, $this->asked);

    $this->assertSame($response, $this->reply($response, [self::OFFER], FALSE), 'Switched off.');
    $this->assertSame([], $this->asked);

    $this->assertSame($response, $this->reply($response, NULL), 'No finder.');
    $this->assertSame([], $this->counted);
  }

  /**
   * Runs the controller's step on a reply.
   *
   * @param array $response
   *   The reply so far.
   * @param array<int, array<string, mixed>>|null $offers
   *   What the finder offers; NULL for a controller without a finder.
   * @param bool $enabled
   *   Whether offering PDFs is switched on.
   */
  private function reply(array $response, ?array $offers, bool $enabled = TRUE): array {
    $this->asked = [];
    $finder = NULL;
    if ($offers !== NULL) {
      $finder = $this->createStub(PdfGuideFinder::class);
      $finder->method('isEnabled')->willReturn($enabled);
      $finder->method('find')->willReturnCallback(function (string $question, string $langcode, float $best) use ($offers): array {
        $this->asked[] = [$question, $langcode, $best];
        return $offers;
      });
    }
    $analytics = $this->createStub(AnalyticsLogger::class);
    $analytics->method('log')->willReturnCallback(function (string $type, string $value = ''): void {
      $this->counted[] = [$type, $value];
    });
    $languages = $this->createStub(LanguageManagerInterface::class);
    $languages->method('getCurrentLanguage')->willReturn(new Language(['id' => 'en']));
    $translation = new class implements TranslationInterface {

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

    $class = new \ReflectionClass(AssistantApiController::class);
    $controller = $class->newInstanceWithoutConstructor();
    $controller->setPdfGuideFinder($finder);
    $controller->setStringTranslation($translation);
    foreach (['analyticsLogger' => $analytics, 'languageManager' => $languages] as $property => $value) {
      $class->getProperty($property)->setValue($controller, $value);
    }

    return $class->getMethod('withPdfGuides')->invoke($controller, $response, 'how does custody work');
  }

}
