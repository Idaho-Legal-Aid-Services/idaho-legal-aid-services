<?php

declare(strict_types=1);

namespace Drupal\Tests\ilas_site_assistant\Unit;

use Drupal\ilas_site_assistant\Service\QuickButtonPipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Rules of the quick-button pipeline, one rule per test.
 *
 * The end-to-end behaviour (real reply builders, real config, the
 * controller's exit) is covered by QuickButtonLifecycleTest.
 */
#[Group('ilas_site_assistant')]
final class QuickButtonPipelineTest extends TestCase {

  private const URLS = [
    'apply' => '/apply-for-help',
    'online_application' => 'https://example.com/intake',
    'hotline' => '/Legal-Advice-Line',
    'offices' => '/contact/offices',
    'donate' => '/donate',
    'feedback' => '/get-involved/feedback',
    'resources' => '/what-we-do/resources',
    'forms' => '/forms',
    'guides' => '/guides',
    'faq' => '/faq',
    'services' => '/services',
    'service_areas' => [
      'housing' => '/legal-help/housing',
      'family' => '/legal-help/family',
    ],
  ];

  private const TRIO = [
    ['label' => 'Call Hotline', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
    ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
    ['label' => 'Give Feedback', 'url' => '/get-involved/feedback', 'type' => 'feedback'],
  ];

  /**
   * Returns the labels of the final buttons for a reply.
   *
   * @return string[]
   *   Labels in display order.
   */
  private function labels(array $response, array $context = []): array {
    return array_column(QuickButtonPipeline::build($response, self::URLS, $context)['buttons'], 'label');
  }

  /**
   * The same label in two lists is shown once.
   */
  public function testExactDuplicateAcrossListsIsShownOnce(): void {
    $labels = $this->labels([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [
        ['label' => 'Legal Advice Line (Urgent)', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
        ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
        ['label' => 'Call 911 (if in danger)', 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => 'Housing Resources', 'url' => '/what-we-do/resources', 'type' => 'resources'],
      ],
      'actions' => self::TRIO,
    ]);

    $this->assertSame(
      ['Legal Advice Line (Urgent)', 'Apply for Help', 'Call 911 (if in danger)', 'Housing Resources'],
      $labels,
      'The reply keeps its own four links in their written order; the generic trio adds nothing new within the limit.'
    );
  }

  /**
   * Two labels for one destination are one button, with the reply's wording.
   */
  public function testDifferentLabelsForOneDestinationAreOneButton(): void {
    $labels = $this->labels([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline']],
      'actions' => [['label' => 'Call Hotline', 'url' => '/Legal-Advice-Line', 'type' => 'hotline']],
    ]);

    $this->assertSame(['Legal Advice Line'], $labels);
  }

  /**
   * A chip that asks for the page a link already opens is dropped.
   */
  public function testLinkWinsOverChipForTheSameAction(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'eligibility',
      'message' => 'm',
      'links' => [
        ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
        ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
        ['label' => 'Our Services', 'url' => '/services', 'type' => 'services'],
      ],
      'suggestions' => [
        ['label' => 'Our Services', 'action' => 'services_overview'],
        ['label' => 'Legal Advice Line', 'action' => 'legal_advice_line'],
      ],
    ], self::URLS);

    $this->assertSame(['Apply for Help', 'Legal Advice Line', 'Our Services'], array_column($result['buttons'], 'label'));
    $this->assertSame(['link', 'link', 'link'], array_column($result['buttons'], 'kind'));
  }

  /**
   * In a menu, the menu's own choice wins over a generic link.
   */
  public function testMenuChoiceWinsOverGenericAction(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'clarify_loop_break',
      'response_mode' => 'clarify',
      'message' => 'Choose one of these options.',
      'topic_suggestions' => [
        ['label' => 'Find forms', 'action' => 'forms', 'url' => '/forms'],
        ['label' => 'Find guides', 'action' => 'guides', 'url' => '/guides'],
        ['label' => 'Apply for help', 'action' => 'apply', 'url' => '/apply-for-help'],
        ['label' => 'Call Legal Advice Line', 'action' => 'hotline', 'url' => '/Legal-Advice-Line'],
      ],
      'actions' => self::TRIO,
    ], self::URLS);

    $this->assertSame(
      ['Find forms', 'Find guides', 'Apply for help', 'Call Legal Advice Line', 'Give Feedback'],
      array_column($result['buttons'], 'label')
    );
    $this->assertSame(['menu', 'menu', 'menu', 'menu', 'next'], array_column($result['buttons'], 'group'));
  }

  /**
   * URL spellings of one destination are recognised as one.
   */
  #[DataProvider('sameDestinationProvider')]
  public function testUrlSpellingsOfOneDestinationMatch(string $a, string $b): void {
    $this->assertSame(
      QuickButtonPipeline::actionIdForUrl($a, self::URLS),
      QuickButtonPipeline::actionIdForUrl($b, self::URLS)
    );
  }

  /**
   * @return array<string, array{string, string}>
   *   Pairs of URLs that lead to the same place.
   */
  public static function sameDestinationProvider(): array {
    return [
      'letter case' => ['/Legal-Advice-Line', '/legal-advice-line'],
      'trailing slash' => ['/apply-for-help', '/apply-for-help/'],
      'language prefix' => ['/apply-for-help', '/es/apply-for-help'],
      'absolute site URL' => ['/forms', 'https://www.idaholegalaid.org/forms'],
      'tracking parameter' => ['/forms', '/forms?utm_source=chat'],
      'phone formats' => ['tel:208-746-7541', 'tel:2087467541'],
      'phone country code' => ['tel:+1 (208) 746-7541', 'tel:2087467541'],
    ];
  }

  /**
   * Destinations that differ stay different.
   */
  #[DataProvider('differentDestinationProvider')]
  public function testDifferentDestinationsStayDistinct(string $a, string $b): void {
    $this->assertNotSame(
      QuickButtonPipeline::actionIdForUrl($a, self::URLS),
      QuickButtonPipeline::actionIdForUrl($b, self::URLS)
    );
  }

  /**
   * @return array<string, array{string, string}>
   *   Pairs of URLs that lead to different places.
   */
  public static function differentDestinationProvider(): array {
    return [
      'filtered list is not the list' => ['/forms', '/forms?topic=housing'],
      'page section is not the page' => ['/faq', '/faq#eviction'],
      'calling the line is not its page' => ['tel:208-746-7541', '/Legal-Advice-Line'],
      'online form is not the apply page' => ['https://example.com/intake', '/apply-for-help'],
      'another site with the same path' => ['/forms', 'https://courts.example.org/forms'],
    ];
  }

  /**
   * "Check Eligibility" is not "Apply for Help" although both lead to apply.
   */
  public function testEligibilityChipIsNotMergedWithApply(): void {
    $labels = $this->labels([
      'type' => 'faq',
      'message' => 'm',
      'suggestions' => [
        ['label' => 'Apply for Help', 'action' => 'apply_for_help'],
        ['label' => 'Check Eligibility', 'action' => 'eligibility'],
      ],
    ]);

    $this->assertSame(['Check Eligibility', 'Apply for Help'], $labels);
  }

  /**
   * Calling the advice line and reading about it are different actions.
   */
  public function testPhoneCallIsNotMergedWithHotlinePage(): void {
    $labels = $this->labels([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [
        ['label' => 'Call (208) 746-7541', 'url' => 'tel:208-746-7541', 'type' => 'hotline'],
        ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
      ],
    ]);

    $this->assertSame(['Call (208) 746-7541', 'Legal Advice Line'], $labels);
  }

  /**
   * Two menu choices that share a page are still two choices.
   */
  public function testMenuChoicesSharingAUrlStayDistinct(): void {
    $labels = $this->labels([
      'type' => 'forms_inventory',
      'response_mode' => 'clarify',
      'message' => 'm',
      'topic_suggestions' => [
        ['label' => 'Family & Custody', 'action' => 'forms_family', 'url' => '/legal-help/family'],
        ['label' => 'Safety & Protection Orders', 'action' => 'forms_safety', 'url' => '/legal-help/family'],
      ],
      'primary_action' => ['label' => 'Browse All Forms', 'url' => '/forms'],
    ]);

    $this->assertSame(['Family & Custody', 'Safety & Protection Orders', 'Browse All Forms'], $labels);
  }

  /**
   * Labels that differ only in case, spacing or punctuation are one button.
   */
  public function testSameLabelFromUnknownSourcesIsShownOnce(): void {
    $labels = $this->labels([
      'type' => 'refusal',
      'message' => 'm',
      'links' => [
        ['label' => 'Tenant Rights Guide', 'url' => '/guides/tenant-rights', 'type' => 'guides'],
        ['label' => 'tenant  rights guide.', 'url' => '/node/123', 'type' => 'guides'],
      ],
    ]);

    $this->assertSame(['Tenant Rights Guide'], $labels);
  }

  /**
   * Over the limit: feedback goes first, then general navigation.
   */
  public function testCapDropsFeedbackThenNavigation(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'topic',
      'message' => 'm',
      'suggestions' => [
        ['label' => 'Give Feedback', 'action' => 'feedback'],
        ['label' => 'Our Services', 'action' => 'services_overview'],
        ['label' => 'Find an Office', 'action' => 'offices_contact'],
        ['label' => 'Apply for Help', 'action' => 'apply_for_help'],
        ['label' => 'Eviction help', 'action' => 'topic_housing_eviction'],
        ['label' => 'Browse Resources', 'action' => 'resources'],
      ],
    ], self::URLS);

    $this->assertSame(
      ['Eviction help', 'Apply for Help', 'Our Services', 'Find an Office'],
      array_column($result['buttons'], 'label'),
      'Reply-specific first, then apply, then navigation; feedback and the last navigation chip are dropped.'
    );
    $capped = array_column(array_filter($result['trace'], static fn(array $t): bool => $t['decision'] === 'cap'), 'label');
    sort($capped);
    $this->assertSame(['Browse Resources', 'Give Feedback'], $capped);
  }

  /**
   * Emergency, crisis, advice-line and apply buttons survive the limit.
   */
  public function testSafetyAndAccessButtonsSurviveTheCap(): void {
    $labels = $this->labels([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [
        ['label' => 'Call 988 (Crisis Line)', 'url' => 'tel:988', 'type' => 'crisis'],
        ['label' => 'Call 911', 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => 'DV Hotline: 1-800-799-7233', 'url' => 'tel:1-800-799-7233', 'type' => 'dv_hotline'],
        ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
        ['label' => 'Find Guides', 'url' => '/guides', 'type' => 'guides'],
      ],
      'actions' => self::TRIO,
    ]);

    $this->assertSame(
      ['Call 988 (Crisis Line)', 'Call 911', 'DV Hotline: 1-800-799-7233', 'Legal Advice Line', 'Apply for Help'],
      $labels,
      'Five remain because none of them may be dropped; guides and feedback go.'
    );
  }

  /**
   * A menu keeps its choices and at most one extra button.
   */
  public function testMenuReplyAllowsOneExtraButton(): void {
    $labels = $this->labels([
      'type' => 'fallback',
      'response_mode' => 'clarify',
      'message' => 'Which of these?',
      'topic_suggestions' => [
        ['label' => 'Housing help', 'action' => 'topic_housing'],
        ['label' => 'Family help', 'action' => 'topic_family'],
      ],
      'actions' => [
        ['label' => 'Give Feedback', 'url' => '/get-involved/feedback', 'type' => 'feedback'],
        ['label' => 'Donate', 'url' => '/donate', 'type' => 'donate'],
      ],
    ]);

    $this->assertSame(['Housing help', 'Family help', 'Give Feedback'], $labels);
  }

  /**
   * A menu never shows more than its limit.
   */
  public function testMenuIsCapped(): void {
    $choices = [];
    for ($i = 1; $i <= 11; $i++) {
      $choices[] = ['label' => "Choice $i", 'action' => "choice_$i"];
    }
    $buttons = QuickButtonPipeline::build([
      'type' => 'fallback',
      'response_mode' => 'clarify',
      'message' => 'm',
      'topic_suggestions' => $choices,
    ], self::URLS)['buttons'];

    $this->assertCount(QuickButtonPipeline::MAX_MENU, $buttons);
    $this->assertSame('Choice 1', $buttons[0]['label']);
  }

  /**
   * A reply that asks a question shows its choices whatever its type.
   */
  public function testQuestionAlwaysShowsItsChoices(): void {
    $response = [
      'type' => 'navigation',
      'response_mode' => 'clarify',
      'message' => 'Would you like to check if you qualify or start an application?',
      // The reply also links its best guess; a choice is still a choice.
      'url' => '/apply-for-help',
      'topic_suggestions' => [
        ['label' => 'Check eligibility', 'action' => 'eligibility'],
        ['label' => 'Start application', 'action' => 'apply_for_help'],
      ],
    ];

    $this->assertSame(['Check eligibility', 'Start application'], $this->labels($response));
    $this->assertSame(
      ['Check eligibility', 'Start application'],
      $this->labels($response, ['just_used' => 'apply']),
      'A choice is not removed because the user clicked that action a moment ago.'
    );
  }

  /**
   * A chip repeating a card or tile the reply already shows is dropped.
   */
  public function testButtonRepeatingAShownCardIsDropped(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'apply_cta',
      'message' => 'm',
      'apply_methods' => [
        ['method' => 'phone', 'cta_label' => 'Call (208) 746-7541', 'cta_url' => 'tel:208-746-7541', 'secondary_label' => 'Legal Advice Line', 'secondary_url' => '/Legal-Advice-Line'],
        ['method' => 'in_person', 'cta_label' => 'Find an office', 'cta_url' => '/contact/offices'],
      ],
      'suggestions' => [
        ['label' => 'Legal Advice Line', 'action' => 'legal_advice_line'],
        ['label' => 'Find an Office', 'action' => 'offices_contact'],
        ['label' => 'Check Eligibility', 'action' => 'eligibility'],
      ],
    ], self::URLS);

    $this->assertSame(['Check Eligibility'], array_column($result['buttons'], 'label'));
    $this->assertSame(
      ['already_shown', 'already_shown', 'kept'],
      array_column($result['trace'], 'decision')
    );
  }

  /**
   * A service-area chip is dropped when its tile is already on screen.
   */
  public function testServiceAreaChipRepeatingATileIsDropped(): void {
    $labels = $this->labels([
      'type' => 'services_overview',
      'message' => 'm',
      'url' => '/services',
      'service_areas' => [['label' => 'Housing', 'url' => '/legal-help/housing']],
      'suggestions' => [
        ['label' => 'Apply for Help', 'action' => 'apply_for_help'],
        ['label' => 'Housing', 'action' => 'topic_housing'],
        ['label' => 'Family', 'action' => 'topic_family'],
      ],
    ]);

    $this->assertSame(['Family', 'Apply for Help'], $labels);
  }

  /**
   * The chip the user just clicked is not offered straight back.
   */
  public function testChipTheUserJustClickedIsNotOfferedBack(): void {
    $response = [
      'type' => 'faq',
      'message' => 'm',
      'suggestions' => [
        ['label' => 'Our Services', 'action' => 'services_overview'],
        ['label' => 'Check Eligibility', 'action' => 'eligibility'],
      ],
    ];
    // "topics" is the assistant page's Legal Topics tile.
    $just_used = QuickButtonPipeline::actionIdForIntent('topics', self::URLS);

    $this->assertSame(['Check Eligibility'], $this->labels($response, ['just_used' => $just_used]));
    $this->assertSame(['Check Eligibility', 'Our Services'], $this->labels($response));
  }

  /**
   * A direct link stays even when the user just clicked that action.
   */
  public function testLinkStaysAfterTheSameActionWasClicked(): void {
    $labels = $this->labels([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply']],
    ], ['just_used' => 'apply']);

    $this->assertSame(['Apply for Help'], $labels);
  }

  /**
   * Text-only suggestions are advice, not buttons; with a URL they are links.
   */
  public function testTextOnlySuggestionsAreNotDrawnAsBlankButtons(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Idaho State Bar Lawyer Referral', 'url' => 'https://isb.idaho.gov/ilrs/', 'type' => 'external']],
      'suggestions' => [
        ['text' => 'Contact the Idaho Public Defender if you cannot afford an attorney'],
        ['text' => 'Call the Idaho State Bar Lawyer Referral Service', 'url' => 'https://isb.idaho.gov/ilrs/'],
        ['text' => 'LawHelp.org can connect you with legal aid in your state', 'url' => 'https://www.lawhelp.org/'],
      ],
    ], self::URLS);

    $this->assertSame(
      ['Idaho State Bar Lawyer Referral', 'LawHelp.org can connect you with legal aid in your state'],
      array_column($result['buttons'], 'label')
    );
    foreach ($result['buttons'] as $button) {
      $this->assertNotSame('', $button['label']);
    }
  }

  /**
   * Chips that only repeat the fixed bar (Forms, Guides, FAQs) are not drawn.
   */
  public function testGenericNavigationChipsOnTheFixedBarAreNotRepeated(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'faq',
      'message' => 'I found some information that might help:',
      'suggestions' => [
        ['label' => 'Apply for Help', 'action' => 'apply_for_help'],
        ['label' => 'Find Forms', 'action' => 'forms_finder'],
        ['label' => 'Find Guides', 'action' => 'guides_finder'],
        ['label' => 'FAQs', 'action' => 'faq'],
      ],
    ], self::URLS);

    $this->assertSame(['Apply for Help'], array_column($result['buttons'], 'label'), 'Apply stays, once; the bar offers the rest.');
    $this->assertSame(
      ['kept', 'on_fixed_bar', 'on_fixed_bar', 'on_fixed_bar'],
      array_column($result['trace'], 'decision')
    );
  }

  /**
   * A topic-specific forms or guide chip is not the bar's general one.
   */
  public function testTopicSpecificFormsAndGuidesChipsStay(): void {
    $labels = $this->labels([
      'type' => 'topic',
      'message' => 'm',
      'suggestions' => [
        ['label' => 'Tenant Rights Guide', 'action' => 'guides_topic_housing_eviction'],
        ['label' => 'Eviction Forms', 'action' => 'forms_topic_housing_eviction'],
        ['label' => 'Find Forms', 'action' => 'forms_finder'],
      ],
    ]);

    $this->assertSame(['Tenant Rights Guide', 'Eviction Forms'], $labels);
  }

  /**
   * Direct links to forms and guides written for a reply are kept.
   */
  public function testLinksToFormsAndGuidesWrittenForAReplyStay(): void {
    $labels = $this->labels([
      'type' => 'refusal',
      'message' => 'm',
      'links' => [
        ['label' => 'Find Guides', 'url' => '/guides', 'type' => 'guides'],
        ['label' => 'Find Forms', 'url' => '/forms', 'type' => 'forms'],
        ['label' => 'Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
        ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
      ],
    ]);

    $this->assertSame(['Find Guides', 'Find Forms', 'Legal Advice Line', 'Apply for Help'], $labels);
  }

  /**
   * Links written for a reply are shown whatever the reply's type.
   *
   * A resources or navigation reply used to draw only its cards or page
   * link, so links a reply builder added for it never reached the screen.
   */
  public function testLinksWrittenForAReplyAreShownForEveryType(): void {
    $links = [
      ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
      ['label' => 'Call Legal Advice Line', 'url' => '/Legal-Advice-Line', 'type' => 'hotline'],
    ];

    foreach (['resources', 'navigation', 'topic', 'faq'] as $type) {
      $this->assertSame(
        ['Apply for Help', 'Call Legal Advice Line'],
        $this->labels(['type' => $type, 'message' => 'm', 'links' => $links]),
        "type $type"
      );
    }
  }

  /**
   * A link that repeats the reply's own page link is not drawn again.
   */
  public function testLinkRepeatingTheRepliesPageLinkIsDropped(): void {
    $labels = $this->labels([
      'type' => 'navigation',
      'message' => 'Here are some options:',
      'url' => '/legal-help/family',
      'cta' => 'View Family Resources',
      'links' => [
        ['label' => 'Browse Family Page', 'url' => '/legal-help/family', 'type' => 'services'],
        ['label' => 'Find Family Forms', 'url' => '/forms', 'type' => 'forms'],
        ['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply'],
      ],
    ]);

    $this->assertSame(['Find Family Forms', 'Apply for Help'], $labels);
  }

  /**
   * Built-but-undrawn lists stay undrawn: primary and secondary actions.
   */
  public function testPrimaryAndSecondaryActionsAreNotDrawn(): void {
    $labels = $this->labels([
      'type' => 'navigation',
      'message' => "Here's our housing legal help page.",
      'url' => '/legal-help/housing',
      'primary_action' => ['label' => 'Housing Legal Help', 'url' => '/legal-help/housing'],
      'secondary_actions' => [
        ['label' => 'Apply for Help', 'url' => '/apply-for-help'],
        ['label' => 'Call Legal Advice Line', 'url' => '/Legal-Advice-Line'],
      ],
    ]);

    $this->assertSame([], $labels);
  }

  /**
   * A topic reply shows the next steps written for it.
   *
   * "custody" used to get a reply whose four choices were built and never
   * drawn, leaving it with no buttons at all.
   */
  public function testTopicReplyShowsItsOwnChoices(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'topic',
      'response_mode' => 'topic',
      'message' => 'Information about custody and parenting time in Idaho.',
      'service_area_url' => '/legal-help/family',
      'topic_suggestions' => [
        ['label' => 'Find Custody forms', 'action' => 'forms_topic_family_custody'],
        ['label' => 'Read Custody guide', 'action' => 'guides_topic_family_custody'],
        ['label' => 'Apply for legal help', 'action' => 'apply_for_help'],
        ['label' => 'Call Legal Advice Line', 'action' => 'legal_advice_line'],
      ],
    ], self::URLS);

    $this->assertSame(
      ['Find Custody forms', 'Read Custody guide', 'Apply for legal help', 'Call Legal Advice Line'],
      array_column($result['buttons'], 'label')
    );
  }

  /**
   * Buttons without a label, a destination or a safe URL are never shown.
   */
  public function testInvalidButtonsAreDropped(): void {
    $result = QuickButtonPipeline::build([
      'type' => 'refusal',
      'message' => 'm',
      'links' => [
        ['label' => '', 'url' => '/forms'],
        ['label' => 'No destination', 'url' => ''],
        ['label' => 'Script', 'url' => 'javascript:alert(1)'],
        ['label' => 'Other host', 'url' => '//evil.example/x'],
        ['label' => 'Find Forms', 'url' => '/forms', 'type' => 'forms'],
      ],
    ], self::URLS);

    $this->assertSame(['Find Forms'], array_column($result['buttons'], 'label'));
    $this->assertSame(4, count(array_filter($result['trace'], static fn(array $t): bool => $t['decision'] === 'invalid')));
  }

  /**
   * Lists the widget does not draw for a reply type add no buttons.
   */
  public function testUndrawnListsAddNoButtons(): void {
    $labels = $this->labels([
      'type' => 'fallback',
      'response_mode' => 'clarify',
      'message' => 'Could you describe your legal issue?',
      'primary_action' => ['label' => 'Apply for Legal Help', 'url' => '/apply-for-help'],
      'secondary_actions' => [['label' => 'Find Forms', 'url' => '/forms']],
      'options' => [['label' => 'Housing', 'action' => 'topic_housing']],
    ]);

    $this->assertSame([], $labels, 'A clarifying question with no choices has no buttons; there is no minimum.');
  }

  /**
   * Payloads that are not assistant replies are left alone.
   */
  public function testNonReplyPayloadsAreUntouched(): void {
    $error = ['error' => 'You have reached the hourly limit.', 'type' => 'rate_limit', 'request_id' => 'x'];
    $this->assertSame($error, QuickButtonPipeline::finalize($error, self::URLS));

    $other = ['suggestions' => [['label' => 'Housing', 'action' => 'topic_housing']]];
    $this->assertSame($other, QuickButtonPipeline::finalize($other, self::URLS));
  }

  /**
   * A reply always gets a `buttons` list, the old lists stay as they were.
   */
  public function testFinalizeAddsButtonsAndKeepsOldLists(): void {
    $response = [
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply']],
      'actions' => self::TRIO,
    ];
    $final = QuickButtonPipeline::finalize($response, self::URLS);

    $this->assertSame($response['links'], $final['links']);
    $this->assertSame($response['actions'], $final['actions']);
    $this->assertSame(['Apply for Help', 'Call Hotline', 'Give Feedback'], array_column($final['buttons'], 'label'));
    $this->assertArrayNotHasKey('_debug', $final, 'The decision trace is only attached to an authorised debug reply.');

    $empty = QuickButtonPipeline::finalize(['type' => 'thanks', 'message' => 'You are welcome.'], self::URLS);
    $this->assertSame([], $empty['buttons']);
  }

  /**
   * The decision trace is attached only where a debug block already exists.
   */
  public function testTraceIsAttachedToAuthorisedDebugReplies(): void {
    $final = QuickButtonPipeline::finalize([
      'type' => 'escalation',
      'message' => 'm',
      'links' => [['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply']],
      'actions' => self::TRIO,
      '_debug' => ['intent_selected' => 'x'],
    ], self::URLS);

    $this->assertSame(
      [
        ['source' => 'links', 'id' => 'apply', 'label' => 'Apply for Help', 'kind' => 'link', 'decision' => 'kept'],
        ['source' => 'actions', 'id' => 'hotline', 'label' => 'Call Hotline', 'kind' => 'link', 'decision' => 'kept'],
        ['source' => 'actions', 'id' => 'apply', 'label' => 'Apply for Help', 'kind' => 'link', 'decision' => 'duplicate_of:apply'],
        ['source' => 'actions', 'id' => 'feedback', 'label' => 'Give Feedback', 'kind' => 'link', 'decision' => 'kept'],
      ],
      $final['_debug']['buttons']
    );
  }

  /**
   * Running the pipeline on its own output changes nothing.
   */
  public function testFinalizeIsIdempotent(): void {
    $once = QuickButtonPipeline::finalize([
      'type' => 'eligibility',
      'message' => 'm',
      'links' => [['label' => 'Apply for Help', 'url' => '/apply-for-help', 'type' => 'apply']],
      'suggestions' => [['label' => 'Our Services', 'action' => 'services_overview', 'selection' => ['button_id' => 'services_overview']]],
    ], self::URLS);

    $this->assertSame($once, QuickButtonPipeline::finalize($once, self::URLS));
  }

  /**
   * Chips keep the click metadata the widget sends back.
   */
  public function testChipKeepsItsSelectionMetadata(): void {
    $selection = ['button_id' => 'forms_family', 'label' => 'Family', 'parent_button_id' => 'forms', 'source' => 'response'];
    $buttons = QuickButtonPipeline::build([
      'type' => 'forms_inventory',
      'message' => 'm',
      'topic_suggestions' => [['label' => 'Family', 'action' => 'forms_family', 'selection' => $selection]],
    ], self::URLS)['buttons'];

    $this->assertSame(
      [['id' => 'intent:forms_family', 'label' => 'Family', 'kind' => 'ask', 'group' => 'menu', 'action' => 'forms_family', 'selection' => $selection]],
      $buttons
    );
  }

}
