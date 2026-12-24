<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\ilas_site_assistant\Service\AcronymExpander;
use Drupal\ilas_site_assistant\Service\Disambiguator;
use Drupal\ilas_site_assistant\Service\IntentRouter;
use Drupal\ilas_site_assistant\Service\KeywordExtractor;
use Drupal\ilas_site_assistant\Service\NavigationIntent;
use Drupal\ilas_site_assistant\Service\TopicResolver;
use Drupal\ilas_site_assistant\Service\TopicRouter;
use Drupal\ilas_site_assistant\Service\TopIntentsPack;
use Drupal\ilas_site_assistant\Service\TypoCorrector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Routes whole sentences through the shipped synonym, phrase and typo files.
 *
 * The other router tests replace KeywordExtractor with a stub, so a rewrite
 * rule that sends ordinary sentences to the wrong topic passes them all.
 */
#[Group('ilas_site_assistant')]
final class IntentRouterRealExtractionTest extends TestCase {

  /**
   * The router under test, with every collaborator real.
   */
  private IntentRouter $router;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($this->createStub(ImmutableConfig::class));

    $translation = $this->createStub(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(
      static fn($markup) => $markup->getUntranslatedString()
    );

    $modulePath = dirname(__DIR__, 3);
    $moduleList = new class($modulePath) {

      public function __construct(private string $modulePath) {}

      /**
       * Returns the module directory.
       */
      public function getPath(string $module): string {
        return $this->modulePath;
      }

    };

    $container = new ContainerBuilder();
    $container->set('string_translation', $translation);
    $container->set('config.factory', $configFactory);
    $container->set('extension.list.module', $moduleList);
    \Drupal::setContainer($container);

    $topicRouter = new TopicRouter();
    $acronyms = new AcronymExpander(NULL);

    $this->router = new IntentRouter(
      $configFactory,
      $this->topicResolver(),
      new KeywordExtractor(new NullBackend('test'), $acronyms, new TypoCorrector(NULL, $topicRouter, $acronyms)),
      $topicRouter,
      NavigationIntent::fromYaml($modulePath . '/config/routing/navigation_pages.yml'),
      new Disambiguator(),
      new TopIntentsPack(NULL),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  /**
   * The verb "will" says nothing about a visitor's topic.
   */
  #[DataProvider('willAsVerbProvider')]
  public function testWillAsVerbDoesNotMeanProbate(string $message): void {
    $this->assertNotSame('seniors', $this->routeArea($message), "'$message' has nothing to do with wills");
  }

  /**
   * Sentences that use "will" as a verb.
   */
  public static function willAsVerbProvider(): array {
    return [
      ['my boss says he will call ICE if I ask for my pay'],
      ['my ex will not return my car'],
      ['will this cost me anything'],
      ['they said they will shut off my power tomorrow'],
      ['a friend will drive me to the hearing'],
      ['I will lose my job if I go'],
    ];
  }

  /**
   * The word "about" is not a question about ILAS.
   */
  #[DataProvider('aboutProvider')]
  public function testAboutIsNotAlwaysAboutUs(string $message, bool $about_us): void {
    $this->assertSame($about_us, ($this->router->route($message)['type'] ?? '') === 'meta_what_do_you_do', $message);
  }

  /**
   * Messages with "about", and whether they ask who ILAS is.
   */
  public static function aboutProvider(): array {
    return [
      ['what about that', FALSE],
      ['tell me more about that', FALSE],
      ['what about those mediation programs', FALSE],
      ['I have a question about my neighbor', FALSE],
      ['about us', TRUE],
      ['tell me about you', TRUE],
      ['who are you', TRUE],
    ];
  }

  /**
   * A will as a document still reaches the Seniors area.
   */
  #[DataProvider('willAsDocumentProvider')]
  public function testWillAsDocumentReachesSeniors(string $message): void {
    $this->assertSame('seniors', $this->routeArea($message), "'$message' asks about a will");
  }

  /**
   * Sentences about a will, the document.
   */
  public static function willAsDocumentProvider(): array {
    return [
      ['how do I make a will'],
      ['My mother needs help with her will'],
      ['I need a will'],
      ['my dad left a last will and testament'],
      ['do I need a living will'],
      ['my mom died without a will'],
      ['My father is dying and has no will'],
      ["my grandmother's will was never filed"],
      ['who gets the house if there was no will'],
      ['I want to change my will'],
      ['how do I write my will'],
    ];
  }

  /**
   * A topic name inside another word is not that topic.
   */
  #[DataProvider('topicNameInsideWordProvider')]
  public function testTopicNameInsideAnotherWordIsNotThatTopic(string $message): void {
    $this->assertNotSame('topic', $this->router->route($message)['type'] ?? NULL, "'$message' names no topic");
  }

  /**
   * Sentences with SSI, POA or SNAP inside an ordinary word.
   */
  public static function topicNameInsideWordProvider(): array {
    return [
      ['is it possible to do this online'],
      ['do I need permission for that'],
      ['some of my papers are missing'],
      ['the snapshot they gave me is wrong'],
    ];
  }

  /**
   * Topic names and their endings still resolve.
   */
  #[DataProvider('topicNameProvider')]
  public function testTopicNameResolves(string $text, string $topic): void {
    $this->assertSame($topic, $this->topicResolver()->resolveFromText($text)['name'] ?? NULL);
  }

  /**
   * Texts that name a topic.
   */
  public static function topicNameProvider(): array {
    return [
      ['they cut off my ssi.', 'SSI'],
      ['SSI', 'SSI'],
      ['is a POA enough?', 'POA'],
      ['two evictions on my record', 'Eviction'],
      ['guardianships', 'Guardianship'],
    ];
  }

  /**
   * A correctly spelled sentence goes to its own area.
   */
  #[DataProvider('correctlySpelledProvider')]
  public function testCorrectlySpelledSentenceKeepsItsArea(string $message, string $area): void {
    $this->assertSame($area, $this->routeArea($message));
  }

  /**
   * Sentences whose words used to be "corrected" into another topic.
   */
  public static function correctlySpelledProvider(): array {
    return [
      ["My heater is not working and my landlord won't fix it", 'housing'],
      ['My heater is not working', 'housing'],
      ['theres black mold all over my bathroom and my kids keep getting sick', 'housing'],
      ['can they really just fire me for anything', 'civil_rights'],
      ['my mom is elderly and lives alone, would it help for her situation', 'seniors'],
      ['im getting harassed by debt collectors on my personal credit cards', 'consumer'],
      ['I got a letter with my case number on it, what does it mean?', ''],
      ['I am afraid my husband is going to kidnap our daughter', ''],
      ['my kids would be better off without me', ''],
      ['they gave me nothing', ''],
    ];
  }

  /**
   * A question that opens with thanks is answered as the question.
   */
  #[DataProvider('thanksThenRequestProvider')]
  public function testThanksThenRequestIsRoutedAsTheRequest(string $message, string $request): void {
    $actual = $this->router->route($message);
    $expected = $this->router->route($request);

    $this->assertNotSame('thanks', $actual['type'] ?? NULL);
    $this->assertSame($expected['type'] ?? NULL, $actual['type'] ?? NULL);
    $this->assertSame($expected['area'] ?? NULL, $actual['area'] ?? NULL);
  }

  /**
   * Messages that thank, then ask, and the part that asks.
   */
  public static function thanksThenRequestProvider(): array {
    return [
      ['Thanks, can my landlord evict me?', 'can my landlord evict me?'],
      ['Thanks. Different question: can my landlord keep my deposit?', 'Different question: can my landlord keep my deposit?'],
      ['thank you. how do i apply', 'how do i apply'],
      ['thanks but i need a divorce', 'but i need a divorce'],
      ['thanks for the info, where is your office', 'where is your office'],
      ['Thank you! My landlord changed the locks', 'My landlord changed the locks'],
      ['gracias. necesito un abogado', 'necesito un abogado'],
    ];
  }

  /**
   * Thanks with nothing but a courtesy after it is still thanks.
   */
  #[DataProvider('onlyThanksProvider')]
  public function testOnlyThanksStaysThanks(string $message): void {
    $this->assertSame('thanks', $this->router->route($message)['type'] ?? NULL);
  }

  /**
   * Messages that only thank.
   */
  public static function onlyThanksProvider(): array {
    return [
      ['thanks'],
      ['Thank yoiu'],
      ['ok thanks'],
      ['thank you so much for your help'],
      ['thanks, that helps'],
      ['thanks my friend'],
      ["thanks, I'm all set"],
      ['thanks they were very helpful'],
      ['gracias you guys are really helpful'],
      ['muchas gracias por la informacion'],
      ['gracias, me ayudaron mucho'],
    ];
  }

  /**
   * Returns the service area a message is routed to, or '' when there is none.
   */
  private function routeArea(string $message): string {
    return (string) ($this->router->route($message)['area'] ?? '');
  }

  /**
   * Builds a topic resolver over a few of the site's real topic names.
   */
  private function topicResolver(): TopicResolver {
    $topics = [];
    foreach (['Eviction', 'SSI', 'POA', 'SNAP', 'Wills', 'Guardianship'] as $id => $name) {
      $topics[$id + 1] = [
        'id' => $id + 1,
        'name' => $name,
        'name_lower' => strtolower($name),
        'service_areas' => [],
        'service_area_urls' => [],
      ];
    }

    $cache = new MemoryBackend(new Time());
    $cache->set(TopicResolver::CACHE_ID, $topics);

    $resolver = (new \ReflectionClass(TopicResolver::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(TopicResolver::class, 'cache'))->setValue($resolver, $cache);
    return $resolver;
  }

}
