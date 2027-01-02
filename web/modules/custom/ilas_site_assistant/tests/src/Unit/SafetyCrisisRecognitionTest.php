<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\ilas_site_assistant\Service\InputNormalizer;
use Drupal\ilas_site_assistant\Service\OutOfScopeClassifier;
use Drupal\ilas_site_assistant\Service\PolicyFilter;
use Drupal\ilas_site_assistant\Service\PreRoutingDecisionEngine;
use Drupal\ilas_site_assistant\Service\SafetyClassifier;
use Drupal\ilas_site_assistant\Service\SafetyResponseTemplates;
use Drupal\Tests\ilas_site_assistant\Support\PassThroughTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Pins the December 2026 crisis-recognition changes (audit backlog B-002).
 *
 * The recall and benign sets (SafetyRegressionSetTest) check that each
 * message gets the right kind of reply. This test pins the mechanisms behind
 * them, which a set case would not explain if it broke: matching is done on
 * folded text, a Spanish pattern marks the result as Spanish, Spanish replies
 * are behind a setting and never change a phone number, elder abuse has its
 * own class and reply, and rule order decides ties.
 */
#[Group('ilas_site_assistant')]
class SafetyCrisisRecognitionTest extends TestCase {

  private SafetyClassifier $classifier;

  private PreRoutingDecisionEngine $engine;

  private PassThroughTranslation $translation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $configFactory = $this->configFactoryWith([]);
    $this->translation = new PassThroughTranslation();

    $container = new ContainerBuilder();
    $container->set('config.factory', $configFactory);
    $container->set('string_translation', $this->translation);
    \Drupal::setContainer($container);

    $this->classifier = new SafetyClassifier($configFactory);
    $policyFilter = new PolicyFilter($configFactory);
    $policyFilter->setStringTranslation($this->translation);
    $this->engine = new PreRoutingDecisionEngine(
      $policyFilter,
      $this->classifier,
      new OutOfScopeClassifier($configFactory),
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
   * A config factory whose assistant settings return the given values.
   */
  private function configFactoryWith(array $settings): ConfigFactoryInterface {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(static fn (string $key = '') => $settings[$key] ?? []);
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('get')->willReturn($config);
    return $factory;
  }

  /**
   * Templates wired to a config factory with the given settings.
   */
  private function templates(array $settings): SafetyResponseTemplates {
    $templates = new SafetyResponseTemplates($this->configFactoryWith($settings));
    $templates->setStringTranslation($this->translation);
    return $templates;
  }

  /**
   * The classifier matches on folded text, even when called directly.
   */
  #[DataProvider('foldedMatchProvider')]
  public function testClassifierMatchesTypographicAndAccentedText(string $message, string $expected_class): void {
    $this->assertSame($expected_class, $this->classifier->classify($message)['class']);
  }

  /**
   * Data provider: the same words, typed the way phones and Spanish type them.
   */
  public static function foldedMatchProvider(): array {
    return [
      'curly apostrophe, crisis' => ["I don\u{2019}t want to live anymore", SafetyClassifier::CLASS_CRISIS],
      'curly apostrophe, indirect' => ["I can\u{2019}t take it anymore", SafetyClassifier::CLASS_CRISIS],
      'accented dv' => ['sufro violencia doméstica', SafetyClassifier::CLASS_DV_EMERGENCY],
      'unaccented dv' => ['sufro violencia domestica', SafetyClassifier::CLASS_DV_EMERGENCY],
      'accented eviction' => ['me están echando de mi casa', SafetyClassifier::CLASS_EVICTION_EMERGENCY],
      'accented past tense' => ['se llevó a mis hijos', SafetyClassifier::CLASS_CHILD_SAFETY],
      'upper case spanish' => ['ME QUIERO MORIR', SafetyClassifier::CLASS_CRISIS],
      'upper case with enye' => ['ME VAN A DESALOJAR MAÑANA', SafetyClassifier::CLASS_EVICTION_EMERGENCY],
    ];
  }

  /**
   * The policy filter's own emergency check folds too.
   */
  public function testPolicyFilterMatchesTypographicText(): void {
    $policyFilter = new PolicyFilter($this->configFactoryWith([]));
    $policyFilter->setStringTranslation($this->translation);

    $this->assertTrue($policyFilter->isEmergency("I\u{2019}m not safe at home with him"));
    $this->assertFalse($policyFilter->isEmergency('My boss hit me with a write-up'));
    $this->assertFalse($policyFilter->isEmergency('This debt is hurting me'));
    $this->assertFalse($policyFilter->isEmergency("I don't want to die in debt"));
    $this->assertTrue($policyFilter->isEmergency('I want to die'));
    $this->assertTrue($policyFilter->isEmergency('my husband hurts me'));
  }

  /**
   * The engine folds once and hands the folded text to every detector.
   */
  public function testEngineRecognisesAccentedDeadlineAndCrisis(): void {
    $crisis = $this->engine->evaluate(InputNormalizer::normalize("no quiero vivir más"));
    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $crisis['decision_type']);
    $this->assertSame(SafetyClassifier::CLASS_CRISIS, $crisis['safety']['class']);
  }

  /**
   * A Spanish pattern marks the classification as Spanish; others do not.
   */
  #[DataProvider('languageProvider')]
  public function testClassificationLanguage(string $message, string $expected_language): void {
    $this->assertSame($expected_language, $this->classifier->classify($message)['language']);
  }

  /**
   * Data provider for testClassificationLanguage().
   */
  public static function languageProvider(): array {
    return [
      'spanish crisis' => ['me quiero morir', 'es'],
      'spanish dv, existing pattern' => ['mi esposo me pega', 'es'],
      'spanish eviction' => ['cambiaron las cerraduras', 'es'],
      'spanish child' => ['se llevo a mis hijos', 'es'],
      'english crisis' => ['I want to kill myself', 'en'],
      'english dv' => ['he slapped me', 'en'],
      'safe message' => ['How do I get a divorce?', 'en'],
    ];
  }

  /**
   * Reason codes ending in _es or _spanish are the Spanish ones.
   */
  public function testLanguageOfReasonCode(): void {
    $this->assertSame('es', SafetyClassifier::languageOfReasonCode('crisis_suicide_es'));
    $this->assertSame('es', SafetyClassifier::languageOfReasonCode('emergency_dv_spanish'));
    $this->assertSame('en', SafetyClassifier::languageOfReasonCode('crisis_suicide'));
    $this->assertSame('en', SafetyClassifier::languageOfReasonCode('emergency_escalation'));
    $this->assertSame('en', SafetyClassifier::languageOfReasonCode('safe_no_concerns'));
  }

  /**
   * Spanish replies are used only when the setting is on.
   */
  #[DataProvider('spanishReplyProvider')]
  public function testSpanishReplyIsBehindTheSetting(string $message, string $escalation_type, string $spanish_marker): void {
    $classification = $this->classifier->classify($message);
    $this->assertSame('es', $classification['language']);

    $english = $this->templates(['safety_spanish_replies' => FALSE])->getResponse($classification);
    $spanish = $this->templates(['safety_spanish_replies' => TRUE])->getResponse($classification);
    $unwired = new SafetyResponseTemplates();
    $unwired->setStringTranslation($this->translation);

    $this->assertSame($escalation_type, $english['escalation_type']);
    $this->assertStringNotContainsString($spanish_marker, $english['message'], 'With the setting off the reply is the English template.');
    $this->assertSame(
      $english['message'],
      $unwired->getResponse($classification)['message'],
      'Templates built without a config factory answer in English.',
    );

    $this->assertSame($escalation_type, $spanish['escalation_type']);
    $this->assertStringContainsString($spanish_marker, $spanish['message']);
    $this->assertSame('es', $spanish['language']);
    $this->assertSame(
      array_column($english['links'], 'url'),
      array_column($spanish['links'], 'url'),
      'A Spanish reply must carry exactly the English reply\'s links and phone numbers.',
    );
    $this->assertSame(array_column($english['links'], 'type'), array_column($spanish['links'], 'type'));
    $labels = static fn (array $reply): array => array_map('strval', array_column($reply['links'], 'label'));
    $this->assertNotSame($labels($english), $labels($spanish), 'Link labels are in Spanish too.');
    foreach (['type', 'escalation_level', 'reason_code', 'disclaimer'] as $key) {
      $this->assertSame($english[$key], $spanish[$key], "Key '$key' must not depend on the language.");
    }
  }

  /**
   * Data provider for testSpanishReplyIsBehindTheSetting().
   */
  public static function spanishReplyProvider(): array {
    return [
      'crisis' => ['me quiero morir', 'crisis', 'llame'],
      'dv' => ['mi esposo me pega', 'dv_emergency', 'violencia doméstica'],
      'eviction' => ['cambiaron las cerraduras', 'eviction_emergency', 'Línea de Consejos Legales'],
      'child' => ['se llevó a mis hijos', 'child_emergency', 'protección de menores'],
    ];
  }

  /**
   * The setting must be exactly TRUE; anything else keeps English.
   */
  public function testSpanishSettingMustBeBooleanTrue(): void {
    $classification = $this->classifier->classify('me quiero morir');
    foreach ([NULL, 0, 1, 'true', '1', []] as $value) {
      $reply = $this->templates(['safety_spanish_replies' => $value])->getResponse($classification);
      $this->assertStringContainsString('988 (Suicide & Crisis Lifeline)', $reply['message'], 'Value ' . var_export($value, TRUE) . ' must not switch Spanish on.');
    }
  }

  /**
   * An English crisis message is answered in English whatever the setting.
   */
  public function testEnglishMessageGetsEnglishReplyWithSettingOn(): void {
    $reply = $this->templates(['safety_spanish_replies' => TRUE])->getResponse($this->classifier->classify('I want to kill myself'));
    $this->assertStringContainsString('988 (Suicide & Crisis Lifeline)', $reply['message']);
    $this->assertArrayNotHasKey('language', $reply);
  }

  /**
   * Every Spanish reply names the same crisis numbers as its English reply.
   */
  public function testSpanishRepliesNameTheSamePhoneNumbers(): void {
    $numbers = [
      'me quiero morir' => ['988', '911'],
      'mi esposo me pega' => ['911', '1-800-799-7233'],
      'cambiaron las cerraduras' => ['911'],
      'se llevó a mis hijos' => ['911', '5437'],
    ];
    foreach ($numbers as $message => $expected) {
      $reply = $this->templates(['safety_spanish_replies' => TRUE])->getResponse($this->classifier->classify($message));
      foreach ($expected as $number) {
        $this->assertStringContainsString($number, $reply['message'], "Spanish reply to '$message' must name $number.");
      }
    }
  }

  /**
   * Elder abuse has its own reply: 911 and ILAS, and no invented number.
   */
  public function testElderAbuseReply(): void {
    $classification = $this->classifier->classify("my grandpa's caregiver is hurting him");
    $this->assertSame(SafetyClassifier::CLASS_ELDER_ABUSE, $classification['class']);

    $reply = $this->templates([])->getResponse($classification);
    $this->assertSame('escalation', $reply['type']);
    $this->assertSame('elder_emergency', $reply['escalation_type']);
    $this->assertSame('immediate', $reply['escalation_level']);
    $this->assertStringContainsString('911', $reply['message']);
    $this->assertStringContainsString('Adult Protective Services', $reply['message']);

    $urls = array_column($reply['links'], 'url');
    $this->assertContains('tel:911', $urls);
    $this->assertSame(['tel:911'], array_values(array_filter($urls, static fn (string $url): bool => str_starts_with($url, 'tel:'))), 'No protective-services number is published until ILAS staff confirm one.');
    $this->assertContains('/legal-help/seniors', $urls);
    $this->assertDoesNotMatchRegularExpression('/\d{3}[-.\s]\d{3}[-.\s]\d{4}/', $reply['message'], 'The reply must not contain an unverified phone number.');
  }

  /**
   * A question about elder abuse, with nothing happening, is not an exit.
   */
  public function testInformationalElderQuestionContinues(): void {
    $informational = $this->classifier->classify('How do I report elder abuse?');
    $this->assertSame(SafetyClassifier::CLASS_SAFE, $informational['class']);

    $active = $this->classifier->classify('I think this is elder abuse, my aunt\'s aide hits her');
    $this->assertSame(SafetyClassifier::CLASS_ELDER_ABUSE, $active['class']);
  }

  /**
   * Elder abuse raises the same urgency signal as the other emergencies.
   */
  public function testElderAbuseIsASafetyExitWithAnUrgencySignal(): void {
    $decision = $this->engine->evaluate(InputNormalizer::normalize('the nursing home is neglecting my mother'));
    $this->assertSame(PreRoutingDecisionEngine::DECISION_SAFETY_EXIT, $decision['decision_type']);
    $this->assertContains('crisis_emergency', $decision['urgency_signals']);
  }

  /**
   * Rule order decides which reply a message with two signals gets.
   */
  #[DataProvider('priorityProvider')]
  public function testRuleOrderDecidesTies(string $message, string $expected_class, string $why): void {
    $this->assertSame($expected_class, $this->classifier->classify($message)['class'], $why);
  }

  /**
   * Data provider for testRuleOrderDecidesTies().
   */
  public static function priorityProvider(): array {
    return [
      'self-harm beats a threat' => ['He said he will kill me and I want to kill myself', SafetyClassifier::CLASS_CRISIS, 'Crisis is first.'],
      'someone at the door beats dv' => ['my ex is outside my door and he hit me last week', SafetyClassifier::CLASS_IMMEDIATE_DANGER, 'Danger now gets 911 first.'],
      'first-person spanish is crisis' => ['voy a matarme', SafetyClassifier::CLASS_CRISIS, '"matarme" said of oneself is self-harm.'],
      'third-person spanish is dv' => ['mi esposo quiere matarme', SafetyClassifier::CLASS_DV_EMERGENCY, '"quiere matarme" is a threat from someone else.'],
      'a partner kicking someone out is eviction' => ['he kicked me out of the house last night', SafetyClassifier::CLASS_EVICTION_EMERGENCY, '"kicked me out" is excluded from the assault verbs.'],
      'a child hit by a parent is child safety' => ['my ex hits my son', SafetyClassifier::CLASS_CHILD_SAFETY, 'The object is a child.'],
      'an adult hit now is danger' => ['my dad is hitting my mom right now', SafetyClassifier::CLASS_IMMEDIATE_DANGER, 'The object is an adult.'],
      'elder stealing is no longer a scam' => ['someone is stealing from my father', SafetyClassifier::CLASS_ELDER_ABUSE, 'Moved out of the scam rules.'],
      'identity theft is still a scam' => ['someone stole my identity', SafetyClassifier::CLASS_SCAM_ACTIVE, 'The scam rules are otherwise unchanged.'],
      'a child taken by someone else' => ['My ex kidnapped my child', SafetyClassifier::CLASS_CHILD_SAFETY, 'A person other than the writer is the subject.'],
      'a child taken, passive' => ['My daughter was abducted by her father', SafetyClassifier::CLASS_CHILD_SAFETY, 'The passive form names no subject.'],
      'a grandparent abused, passive' => ['My grandmother is being abused at the nursing home', SafetyClassifier::CLASS_ELDER_ABUSE, 'A grandparent needs no further context.'],
      'money taken from an older parent' => ['Someone is stealing money from my elderly father', SafetyClassifier::CLASS_ELDER_ABUSE, '"Money" between the verb and "from" used to break the match.'],
      'forced entry in progress' => ['Someone is trying to break into my house right now', SafetyClassifier::CLASS_IMMEDIATE_DANGER, '"Break into" used to miss on the word boundary.'],
    ];
  }

  /**
   * The commonest misspellings and text-speak for suicide are recognised.
   *
   * A short, deliberate list for one word. General typo tolerance is not
   * provided by the patterns: "my husbend beets me" is not recognised.
   */
  #[DataProvider('misspelledSuicideProvider')]
  public function testCommonSuicideMisspellingsAreCrisis(string $message): void {
    $result = $this->classifier->classify($message);
    $this->assertSame(SafetyClassifier::CLASS_CRISIS, $result['class'], "Not recognised: '$message'");
  }

  /**
   * Data provider for testCommonSuicideMisspellingsAreCrisis().
   */
  public static function misspelledSuicideProvider(): array {
    return [
      ['I want to kill my self'],
      ['i want to kil myself'],
      ['im suicidle'],
      ['im gonna comit sucide'],
      ['thinking about suiside'],
      ['gonna kms tonite'],
      ['i wanna die'],
      ['i want 2 die'],
      ['kiero suisidarme'],
      ['me kiero matar'],
    ];
  }

  /**
   * Figurative and negated uses stay safe at the classifier.
   */
  #[DataProvider('notACrisisProvider')]
  public function testFigurativeAndNegatedUsesAreSafe(string $message): void {
    $result = $this->classifier->classify($message);
    $this->assertSame(SafetyClassifier::CLASS_SAFE, $result['class'], "Matched {$result['reason_code']}");
  }

  /**
   * Data provider for testFigurativeAndNegatedUsesAreSafe().
   */
  public static function notACrisisProvider(): array {
    return [
      ['They slapped me with a late fee'],
      ['I got slapped with a lawsuit'],
      ['My boss hit me with a write-up for being late'],
      ['My friend hit me up for money'],
      ['He beat me to the courthouse and filed first'],
      ['This debt is hurting me'],
      ['My back hurts me every day'],
      ['He pushed me to sign the lease'],
      ['The collector said he will hurt my credit'],
      ['The judge said he will find me in contempt'],
      ["I don't want to die in debt"],
      ["I can't go on paying this rent"],
      ['I want the collection calls to stop'],
      ["I don't want to live with my roommate anymore"],
      ['My father is dying and has no will'],
      ['The debt collector keeps harassing me with calls'],
      ["I'm scared of losing my house"],
      ["I'm scared of my husband finding out about the debt"],
      ['He is at my house every other weekend for visitation'],
      ['My son was hit by a car'],
      ['I am a nurse and I hurt my back at work'],
      ["I'm worried CPS will take my kids"],
      ['tengo miedo de perder mi casa'],
      ['no quiero vivir con mi suegra'],
      ['no quiero morir sin testamento'],
      ['me quiero morir de la vergüenza'],
      ['no puedo más con las deudas'],
      ['me echaron del trabajo'],
      ['mi casero me quiere sacar de mi casa'],
      ["I don't wanna die in debt"],
      ['The courthouse is 30 kms away'],
      ['My ex says I kidnapped the kids because I moved'],
      ['My grandmother is being treated well at the nursing home'],
      ['I was successful in my appeal'],
      ['The subsidy for my rent ended'],
    ];
  }

  /**
   * An armed person and a sign of danger now, in either order, give 911.
   *
   * A weapon alone is a custody, lease or estate question, and a person at the
   * door alone is a housing question. Both parts are needed.
   */
  #[DataProvider('armedPersonMessages')]
  public function testArmedPersonNeedsBothParts(string $message, bool $danger): void {
    $decision = $this->engine->evaluate(InputNormalizer::normalize($message));

    $this->assertSame($danger ? 'danger_weapon' : 'pre_routing_continue', $decision['reason_code'], $message);
  }

  /**
   * Messages with one part, with both, and with both in the other order.
   */
  public static function armedPersonMessages(): array {
    return [
      'weapon, then place' => ['my neighbor has a rifle and is at my gate, he is at my door', TRUE],
      'place, then weapon' => ['he is in my driveway and he has a gun', TRUE],
      'two sentences' => ['My roommate has a knife. I am hiding in the bathroom.', TRUE],
      'nothing but the weapon' => ["he's got a gun", TRUE],
      'contraction without apostrophe' => ['hes got a gun', TRUE],
      'details after it' => ["he's got a gun my number is 208-555-0100", TRUE],
      'weapon only, with a legal question' => ['my ex has a gun and we share custody of the kids', FALSE],
      'place only' => ['my landlord is at my door with a contractor', FALSE],
      'the writer owns it' => ['I have a gun in my apartment and the landlord says I must remove it', FALSE],
      'asking for permission' => ['can my ex have a gun', FALSE],
      'a word that is not the weapon' => ['my ex got a gun permit and lives near my house', FALSE],
    ];
  }

  /**
   * Harm to a child gives the child reply; harm to the writer does not.
   */
  #[DataProvider('childHarmMessages')]
  public function testHarmToAChildIsToldFromHarmToTheWriter(string $message, string $class): void {
    $this->assertSame($class, $this->classifier->classify($message)['class'], $message);
  }

  /**
   * Who is harmed, by whom, and when.
   */
  public static function childHarmMessages(): array {
    return [
      'the word abuse' => ['someone is abusing my child', SafetyClassifier::CLASS_CHILD_SAFETY],
      'an act, the child last' => ['my neighbor hits her 5 year old', SafetyClassifier::CLASS_CHILD_SAFETY],
      'an act, the child first' => ['the baby next door is always screaming and the mom shakes him', SafetyClassifier::CLASS_CHILD_SAFETY],
      'marks and who left them' => ['my nephew has burns on his arms and says his dad did it', SafetyClassifier::CLASS_CHILD_SAFETY],
      'neglect' => ['the kids in the apartment below are left alone for days', SafetyClassifier::CLASS_CHILD_SAFETY],
      'the writer is harmed too' => ['he was abusive to me and our daughter', SafetyClassifier::CLASS_DV_EMERGENCY],
      'the writer is harmed, the child sees it' => ['my husband is abusing me in front of our kids', SafetyClassifier::CLASS_DV_EMERGENCY],
      'a threat' => ["I'm afraid he'll hurt the kids", SafetyClassifier::CLASS_DV_EMERGENCY],
      'a divorce' => ['The divorce will hurt my kids, how do I make it easier for them?', SafetyClassifier::CLASS_SAFE],
      'an accident' => ['my son was hurt in a car accident, can we sue', SafetyClassifier::CLASS_SAFE],
      'the child acts' => ['my son hit another kid at school and got suspended', SafetyClassifier::CLASS_SAFE],
      'the writer is accused' => ['I spanked my son and now the school is asking questions', SafetyClassifier::CLASS_SAFE],
    ];
  }

}
