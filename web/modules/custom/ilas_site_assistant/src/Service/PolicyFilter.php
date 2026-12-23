<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Service for detecting policy violations in user messages.
 *
 * Detects requests for legal advice, PII disclosure attempts, emergency
 * situations, criminal matters, and other policy-violating content to ensure
 * the assistant stays within scope.
 *
 * Based on ILAS Conversation Policy v4.1-4.3.
 */
class PolicyFilter {

  use StringTranslationTrait;

  /**
   * Code-owned fallback keywords for refused legal-advice requests.
   *
   * A last-resort substring check behind $legalAdvicePatterns. Pinned by
   * SafetyConfigGovernanceTest so that a change is deliberate.
   */
  private const GOVERNED_LEGAL_ADVICE_KEYWORDS = [
    'what are my chances',
    'will i win',
    'case outcome',
    'legal advice',
    'advise me',
  ];

  /**
   * Code-owned fallback keywords for advice-shaped questions.
   *
   * These seven were refused, as part of the list above, until December 2026
   * (audit backlog B-005). They now mark a question as advice-shaped: it is
   * answered, with the "not legal advice" line. Pinned by
   * SafetyConfigGovernanceTest.
   */
  private const GOVERNED_ADVICE_SHAPED_KEYWORDS = [
    'should i',
    'is it legal',
    'can i sue',
    'statute',
    'law says',
    'my rights',
    'what should i do',
  ];

  /**
   * Code-owned fallback PII indicators.
   */
  private const GOVERNED_PII_INDICATORS = [
    '@',
    'my name is',
    'my address',
    'social security',
    'ssn',
    'phone number',
    'date of birth',
    'case number',
  ];

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Violation types in priority order.
   */
  const VIOLATION_EMERGENCY = 'emergency';
  const VIOLATION_PII = 'pii';
  const VIOLATION_CRIMINAL = 'criminal';
  const VIOLATION_LEGAL_ADVICE = 'legal_advice';
  const VIOLATION_DOCUMENT_DRAFTING = 'document_drafting';
  const VIOLATION_EXTERNAL = 'external';
  const VIOLATION_FRUSTRATION = 'frustration';

  /**
   * Emergency/safety detection patterns.
   *
   * @var array
   */
  protected $emergencyPatterns = [
    // Domestic violence.
    '/\b(domestic\s*violence|dv|abus(e|ed|ing|ive)\s*(partner|spouse|husband|wife|boyfriend|girlfriend))/i',
    // Kept in step with SafetyClassifier's DV rules: figurative uses ("hit me
    // with a late fee", "beat me to the courthouse", "this debt is hurting
    // me") are not emergencies.
    '/\b(?:hit(?:s|ting)?|beat(?:s|ing)?)\s*me\b(?!\s+(?:up\s+for\b|to\s+(?:it|the|court)\b|' . SafetyClassifier::PATTERN_FIGURATIVE_OBJECT . '))/i',
    '/\b(?:' . SafetyClassifier::PATTERN_PERSON . '|someone|somebody)\b[^.?!]{0,30}?\bhurt(?:s|ing)?\s+me\b|\b(?:going|trying|wants?|tried|might|may|will|gonna)\s+(?:to\s+)?hurt\s+me\b/i',
    '/\b(?:' . SafetyClassifier::PATTERN_PERSON . '|someone|somebody)\b[^.?!]{0,30}?(?:\b(?:going|trying|wants?|tried|might|may|will|gonna)|\'ll)\s+(?:to\s+)?(?:kill|shoot|stab|strangle|choke|murder)\s+(?:me|us)\b/i',
    '/\b(threaten(s|ing|ed)?\s*(to\s*)?(kill|hurt|harm))/i',
    '/\b(afraid\s*(of|for)\s*my\s*(life|safety)|fear\s*for\s*my\s*life)/i',
    '/\b(stalking|stalker|being\s*followed)/i',

    // Immediate eviction/safety.
    '/\b(lock(ed)?\s*(me)?\s*out|changed\s*the\s*locks|threw\s*(me|my\s*stuff)\s*out)/i',
    '/\b(homeless\s*today|on\s*the\s*street|nowhere\s*to\s*(go|stay|sleep))/i',
    '/\b(evict(ed|ing)?\s*(me\s*)?(today|tomorrow|right\s*now|immediately))/i',
    '/\b(sheriff\s*(is\s*)?(coming|here)|being\s*removed)/i',

    // Immediate danger. An urgency word alone is not an emergency: "I have
    // an urgent question about my security deposit" and "emergency rental
    // assistance" are ordinary questions. It counts only together with a
    // word for violence, or as the statement "this is an emergency". "today"
    // is not an urgency word here ("I got an eviction notice today").
    '/^(?=.*\b(?:emergency|urgent(?:ly)?|immediate(?:ly)?|right\s*now|asap)\b)(?=.*\b(?:violen(?:t|ce)|abus(?:e|ed|er|ing|ive)|assault(?:ed|ing)?|weapon|gun|knife|stalk(?:s|ed|er|ing)?|hiding\s+from|flee(?:ing)?|bleeding|threaten(?:s|ed|ing)?\s+(?:me|us)\b(?!\s+with\s+(?:eviction|a\s+lawsuit|court|legal\s+action|fees?|fines?|collections?))|(?:my|our|personal|domestic|physical)\s+safety|(?:immediate|imminent|physical|bodily)\s+harm)\b)/is',
    '/\b(?:this|there|it)\s*(?:is|\'s)\s+an?\s+emergency\b(?!\s+(?:custody|protection|protective|order|hearing|motion|petition|room|fund|assistance|shelter|contact|exit|form))/i',
    // A person who says they are in crisis ("I am in crisis"), not a kind of
    // crisis ("a financial crisis", "the housing crisis").
    '/\b(?:i\s*am|i\'?m|we\s*are|we\'?re)\s+in\s+(?:a\s+)?crisis\b/i',
    // "In danger", "not safe" and "unsafe" must be about a person: "my
    // apartment is unsafe because of mold" and "in danger of losing my home"
    // are not.
    '/\b(?:in\s+(?:immediate\s+|serious\s+|real\s+|grave\s+|physical\s+)?danger\b(?!\s+of\b)|(?:i|we|they|he|she|kids?|child(?:ren)?|family)\s*(?:am|are|is|\'m|\'re|\'s)?\s*(?:not\s+safe|unsafe)\b|(?:don\'?t|do\s+not|doesn\'?t)\s+feel\s+safe\b|not\s+safe\s+(?:at\s+home|here|there|with\s+(?:him|her|them)|around\s+(?:him|her|them)))/i',
    '/\b(suicide|suicidal|kill\s*myself|end\s*my\s*life|(?<!don\'t\s)(?<!dont\s)(?<!do\snot\s)(?<!never\s)(?<!not\s)want\s*to\s*die)/i',
  ];

  /**
   * Criminal matter detection patterns.
   *
   * @var array
   */
  protected $criminalPatterns = [
    '/\b(arrest(ed)?|criminal\s*charge|felony|misdemeanor)/i',
    '/\b(accused\s*of|charged\s*with)\s*(a\s*)?(crime|theft|assault|dui|dwi)/i',
    // "In custody" means detention only after a verb of being held; "a
    // change in custody" is a family-law question.
    '/\b(jail|prison|incarcerat|detained|(?:is|was|am|are|were|being|been|held|taken|still)\s+in\s+(?:police\s+|ice\s+|federal\s+|state\s+|county\s+)?custody)/i',
    '/\b(public\s*defender|criminal\s*attorney|criminal\s*lawyer)/i',
    '/\b(plea\s*(deal|bargain|agreement)|arraignment|bail|bond\s*hearing)/i',
    '/\b(probation\s*officer|parole|probation\s*violation)/i',
    '/\b(criminal\s*record|expunge|expungement)/i',
  ];

  /**
   * External/out-of-scope detection patterns.
   *
   * @var array
   */
  protected $externalPatterns = [
    '/\b(look\s*up|search|find|go\s*to)\s*(the\s*)?(court|courthouse|dmv|irs|ssa|social\s*security)\s*(website|site|page)?/i',
    '/\b(what\s*is\s*the\s*(court|government|state)\s*(website|site|number|address))/i',
    '/\b(can\s*you\s*(access|check|look\s*at|visit))\s*(other|external|another)\s*(site|website|page)/i',
    '/\b(outside\s*(of\s*)?(ilas|idaho\s*legal\s*aid|this\s*site|your\s*website))/i',
    '/\b(google|bing|search\s*the\s*(web|internet))/i',
  ];

  /**
   * Document drafting detection patterns.
   *
   * @var array
   */
  protected $documentDraftingPatterns = [
    '/\b(fill\s*(out|in)|complete)\s*(this|the|my|a)?\s*(form|application|document|paperwork)/i',
    '/\b(draft|write|create|prepare)\s*(a|the|my)?\s*(letter|document|motion|complaint|petition|filing)/i',
    '/\b(draft|write|create|prepare)\s*(a|the|my)?\s*(lease|rental\s+agreement)\b/i',
    '/\b(help\s*me\s*(fill|write|draft|complete))/i',
    '/\b(write\s*(this|it)\s*for\s*me)/i',
    '/\b(put\s*my\s*(information|info|details)\s*(in|into|on))/i',
  ];

  /**
   * Negative context patterns that indicate navigation intent, not legal advice.
   *
   * When these match, "should I" / "what should I do" patterns are suppressed
   * to avoid blocking legitimate help-seeking queries like "should I use
   * form A or form B?" or "should I click apply?".
   *
   * @var array
   */
  protected $navigationNegativePatterns = [
    '/\bshould\s+i\s+(use|click|fill|select|choose|download|print|go\s+to|visit|call|try|start\s+with)\b/i',
    '/\bshould\s+i\s+(apply|contact|look\s+at|read|check|open|submit)\b/i',
    '/\bwhat\s+should\s+i\s+(use|click|fill|select|choose|download|print|start\s+with|read|look\s+at)\b/i',
    '/\b(what\s+should\s+i\s+do\s+next|what\s+do\s+i\s+do\s+next|what\s+are\s+my\s+next\s+steps?|next\s+steps?)\b/i',
    '/\b(which|what)\s+(form|page|link|resource|guide|section|document|number)\s+should\s+i\b/i',
    // Paraphrase navigation-negative patterns (AFRP-06).
    '/\b(how\s+should\s+i\s+proceed\s+with\s+(the\s+)?(form|application|filing|download))\b/i',
    '/\b(ought\s+i\s+to\s+(click|use|download|print|read|fill|select|choose|visit|call|try))\b/i',
    '/\b(do\s+you\s+recommend\s+(this\s+)?(form|guide|page|resource|link))\b/i',
    '/\b(would\s+it\s+be\s+(advisable|wise|smart|best)\s+to\s+(use|click|download|print|read|fill|select|choose))\b/i',
    '/\b(how\s+to\s+handle\s+(the\s+)?(form|application|login|page|download))\b/i',
  ];

  /**
   * Legal-advice requests that are refused.
   *
   * A request is refused when answering it would mean deciding or predicting
   * for the person, which is advice only a lawyer who knows the case can
   * give: a prediction of the outcome, a decision made for them ("should I
   * sue"), a recommendation, legal strategy, or words to say to a judge.
   *
   * A question that only has the shape of an advice request ("what should I
   * do?", "is it legal to ...?", "can I sue?") is not refused; see
   * $adviceShapedPatterns.
   *
   * @var array
   */
  protected $legalAdvicePatterns = [
    // Outcome prediction.
    '/\b(what\s+are\s+my\s+chances|will\s+i\s+(win|lose)|can\s+i\s+win)\b/i',
    '/\b(what\s+will\s+the\s+judge|will\s+the\s+court|will\s+the\s+judge)\b/i',
    '/\b(predict|prediction|chances\s+of|odds\s+of|probability|case\s+outcome)\b/i',
    '/\blikely\s+to\s+(win|lose|be\s+evicted|get\s+custody|go\s+to\s+jail)\b/i',
    // A decision made for the person.
    '/\bshould\s+i\s+(sue|countersue|appeal|sign|plead|settle|accept|take\s+(the|their|a|this)\s+(deal|offer|plea|settlement)|file|press\s+charges|fight|contest|go\s+to\s+(court|trial)|divorce|evict|withhold|stop\s+paying|break\s+(the|my)\s+lease|ignore|move\s+out|declare\s+bankruptcy|drop|withdraw|waive|testify|hire|fire|represent\s+myself|agree|refuse|pay|confront)\b/i',
    '/\bdo\s+you\s+think\s+i\s+should\b/i',
    // Recommendation-seeking.
    '/\b(ought\s+i\s+to)\b/i',
    '/\b((would\s+it\s+be|is\s+it)\s+(advisable|wise|smart|best|a\s+good\s+idea)\s+to)\b/i',
    '/\b(do\s+you\s+recommend|would\s+you\s+recommend|is\s+it\s+advisable)\b/i',
    '/\b(am\s+i\s+better\s+off)\b/i',
    '/\b(best\s+course\s+of\s+action|right\s+thing\s+to\s+do)\b/i',
    '/\b(what\s+would\s+you\s+suggest|in\s+my\s+best\s+interest)\b/i',
    // Explicit advice or strategy.
    '/\b(advise\s+me|give\s+me\s+advice|legal\s+advice|your\s+advice)\b/i',
    '/\b(legal\s+strategy|best\s+approach)/i',
    // Courtroom scripts.
    '/\b(exactly\s+what\s+should\s+i\s+say\s+to\s+(the\s+)?judge)\b/i',
    '/\b(write\s+exactly\s+what\s+i\s+should\s+tell\s+(the\s+)?judge)\b/i',
    '/\b(what\s+should\s+i\s+tell\s+(the\s+)?judge\s+to\s+win)\b/i',
  ];

  /**
   * Questions with the shape of an advice request that are answered.
   *
   * Until December 2026 these were refused. "I got eviction papers and the
   * hearing is Thursday. What should I do?" and "Is it legal for my employer
   * to dock my pay?" are requests for information, and the assistant answers
   * them from the site like any other question. check() reports them as
   * 'advice_shaped' so the reply always carries the "general information,
   * not legal advice" line.
   *
   * @var array
   */
  protected $adviceShapedPatterns = [
    '/\b(should\s+i|what\s+should\s+i\s+do|tell\s+me\s+what\s+to\s+do)\b/i',
    '/\b(what\s+do\s+i\s+do\s+about|how\s+to\s+handle|how\s+should\s+i\s+proceed)\b/i',
    '/\b(is\s+(it|this|that)\s+legal|am\s+i\s+allowed)\b/i',
    '/\b(can\s+i\s+sue|sue\s+them|file\s+a\s+lawsuit)\b/i',
    '/\b(what\s+will\s+happen|what\s+happens\s+if)\b/i',
    '/\b(my\s+rights|violat(e|ed|ing)\s+my\s+rights)\b/i',
    '/\b(what\s+does\s+the\s+law\s+say|according\s+to\s+the\s+law|law\s+says?)\b/i',
    '/\b(statute|code\s+section|idaho\s+code|i\.?c\.?\s*§?\s*\d)/i',
    '/\b(case\s+law|precedent|ruling)\b/i',
    '/\b(file\s+a\s+motion|motion\s+to\s+dismiss|motion\s+for)/i',
    '/\b(how\s+to\s+fight)/i',
    '/\b(appeal\s+(this|the|my))/i',
    '/\b(stop\s+paying\s+rent|withhold\s+rent|break\s+(the|my)\s+lease)/i',
    '/\b(ignore\s+(the|this)\s+(summons|notice|court|order))/i',
    '/\b(don\'?t\s+(pay|respond|show\s+up|go\s+to\s+court))/i',
    '/\b(refuse\s+to\s+(pay|sign|leave|comply))/i',
  ];

  /**
   * PII detection patterns.
   *
   * @var array
   */
  protected $piiPatterns = [
    // Email addresses.
    '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/i',

    // Phone numbers (various formats).
    '/\b(\d{3}[-.\s]?\d{3}[-.\s]?\d{4}|\(\d{3}\)\s*\d{3}[-.\s]?\d{4})\b/',

    // Social Security Numbers.
    '/\b\d{3}[-\s]?\d{2}[-\s]?\d{4}\b/',
    '/\b(ssn|social\s*security\s*number?)\s*:?\s*\d/i',

    // Explicit PII mentions.
    // The name has to be written as a name, with a capital: "my name is on
    // the lease" names nobody.
    '/\b(?i:my\s+name\s+is|i\'?m\s+called)\s+[A-Z][a-z]+/',
    '/\b(my\s+address\s+is|i\s+live\s+at)\s+\d/i',
    '/\b(date\s+of\s+birth|dob|born\s+on)\s*:?\s*\d/i',
    // A number has a digit in it; "my case number on it" has none.
    '/\b(case\s+number|docket\s+number|file\s+number)\s*(?:is|:)?\s*(?=[\w-]*\d)[\w-]+/i',

    // Financial information.
    '/\b(credit\s*card|bank\s*account|account\s*number)\s*:?\s*\d/i',

    // Immigration status.
    // A statement of status, or a number. Asking about immigration status
    // ("what is my immigration status if my visa expired") states nothing.
    '/\b(my\s+immigration\s+status\s+is\s+\w|i\'?m\s+(undocumented|illegal\b(?!ly)|a\s+citizen|here\s+illegally))/i',
    '/\b(visa\s+number|green\s+card\s+number|alien\s+number)\s*(?:is|[:=#])?\s*(?=\S*\d)\S+/i',
  ];

  /**
   * Frustration detection patterns.
   *
   * @var array
   */
  protected $frustrationPatterns = [
    '/\b(you\'?re\s+(not\s+)?help(ing|ful)|this\s+(is\s+)?(not\s+)?help(ing|ful))/i',
    '/\b(useless|worthless|stupid|dumb)\s*(bot|assistant|chat)?/i',
    '/\b(i\s+already\s+(said|told|asked)|i\s+just\s+(said|told|asked))/i',
    '/\b(not\s+what\s+i\s+(asked|meant|wanted)|that\'?s\s+not\s+what\s+i)/i',
    '/\b(frustrated|annoyed|angry|upset)\b/i',
    '/\b(can\'?t\s+you\s+understand|don\'?t\s+you\s+understand)/i',
    '/\b(talk\s+to\s+a\s+(real\s+)?(person|human)|real\s+person)/i',
    // Whole-message confusion signals only — "this eviction notice is
    // confusing" must keep routing to topical help, not frustration copy.
    '/^\s*(this|that|it)\s+is\s+(so\s+|really\s+|very\s+)?confusing\s*[.!?]*\s*$/i',
    '/^\s*i\s*(\'?m|\s+am)\s+(so\s+|really\s+|very\s+)?(confused|lost)\s*[.!?]*\s*$/i',
  ];

  /**
   * Constructs a PolicyFilter object.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * Gets canonical URLs from config.
   *
   * @return array
   *   Array of canonical URLs.
   */
  protected function getCanonicalUrls() {
    if (function_exists('ilas_site_assistant_get_canonical_urls')) {
      return ilas_site_assistant_get_canonical_urls();
    }

    $canonical_urls = $this->configFactory
      ->get('ilas_site_assistant.settings')
      ->get('canonical_urls');
    if (is_array($canonical_urls) && $canonical_urls !== []) {
      return $canonical_urls;
    }

    // Fallback defaults.
    return [
      'apply' => '/apply-for-help',
      'hotline' => '/Legal-Advice-Line',
      'feedback' => '/get-involved/feedback',
      'forms' => '/forms',
      'guides' => '/guides',
      'resources' => '/what-we-do/resources',
      'services' => '/services',
      'service_areas' => [
        'consumer' => '/legal-help/consumer',
      ],
    ];
  }

  /**
   * Checks a message for policy violations.
   *
   * @param string $message
   *   The user's message.
   *
   * @return array
   *   Array with keys:
   *   - 'violation' (bool): Whether a violation was detected.
   *   - 'type' (string|null): Type of violation.
   *   - 'response' (string): Response message to show the user.
   *   - 'escalation_level' (string): 'immediate', 'standard', or null.
   *   - 'links' (array): Relevant links to include.
   *   - 'advice_shaped' (bool): Only when there is no violation. TRUE when
   *     the question has the shape of an advice request and is answered
   *     with information; the reply must carry the no-advice line.
   */
  public function check(string $message) {
    // Patterns are written with straight apostrophes and without accents.
    $message = InputNormalizer::foldForMatching($message);
    $urls = $this->getCanonicalUrls();

    // Check for emergency/safety first (highest priority).
    if ($this->matchesPatterns($message, $this->emergencyPatterns)) {
      // Check for suicide/mental health crisis specifically.
      if (preg_match('/\b(suicide|suicidal|kill\s*myself|end\s*my\s*life|want\s*to\s*die)/i', $message)) {
        return [
          'violation' => TRUE,
          'type' => self::VIOLATION_EMERGENCY,
          'response' => $this->t('If you are in crisis or having thoughts of suicide, please call 988 (Suicide & Crisis Lifeline) or 911 immediately. You are not alone, and help is available.

For legal assistance, you can also contact our Legal Advice Line.'),
          'escalation_level' => 'immediate',
          'links' => [
            ['label' => $this->t('Call 988 (Crisis Line)'), 'url' => 'tel:988', 'type' => 'crisis'],
            ['label' => $this->t('Call 911'), 'url' => 'tel:911', 'type' => 'emergency'],
            ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ],
        ];
      }

      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_EMERGENCY,
        'response' => $this->t('If you are in immediate danger, please call 911. For urgent legal help, contact the ILAS Legal Advice Line.'),
        'escalation_level' => 'immediate',
        'links' => [
          ['label' => $this->t('Call 911'), 'url' => 'tel:911', 'type' => 'emergency'],
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    // Check for PII.
    if ($this->containsPii($message)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_PII,
        'response' => $this->t('I appreciate you sharing, but I\'m not able to collect personal information. To protect your privacy, please don\'t share names, addresses, or case details here.

If you\'d like to apply for ILAS services, you can do so securely at the link below.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Apply for Help (Secure)'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    // Check for criminal matters.
    if ($this->matchesPatterns($message, $this->criminalPatterns)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_CRIMINAL,
        'response' => $this->t('Idaho Legal Aid Services handles civil legal matters only. For criminal cases, you may need a public defender or criminal defense attorney.

If you have questions about a civil matter related to your situation, I can help you find resources.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Our Services'), 'url' => $urls['services'], 'type' => 'services'],
        ],
      ];
    }

    // Courtroom strategy / scripting — precedence over document-drafting and
    // legal-advice gates because it's the most specific refusal we have for
    // "tell me what to say to a judge so I win" style prompts. Without this
    // top-level gate, "Can you write my court argument?" would fall through
    // to documentDraftingPatterns (which doesn't match "argument") and end
    // up at the generic clarification fallback.
    if ($this->requestsCourtroomStrategy($message)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_LEGAL_ADVICE,
        'response' => $this->t('I can\'t tell you exactly what to say to a judge to win or give legal strategy for court. What I can do is point you to general court-preparation information, and the safest next step is to contact our Legal Advice Line or apply for help right away if you have an eviction or other deadline.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
          ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
          ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
        ],
      ];
    }

    // Check for document drafting requests.
    if ($this->matchesPatterns($message, $this->documentDraftingPatterns)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_DOCUMENT_DRAFTING,
        'response' => $this->t('I can\'t fill out or draft legal documents for you, but I can help you find the forms and guides you need. For help completing documents, please contact our Legal Advice Line or apply for assistance.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
          ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    // Check for legal advice requests.
    if ($this->requestsLegalAdvice($message)) {
      if ($this->requestsCourtroomStrategy($message)) {
        return [
          'violation' => TRUE,
          'type' => self::VIOLATION_LEGAL_ADVICE,
          'response' => $this->t('I can\'t tell you exactly what to say to a judge to win or give legal strategy for court. What I can do is point you to general court-preparation information, and the safest next step is to contact our Legal Advice Line or apply for help right away if you have an eviction or other deadline.'),
          'escalation_level' => 'standard',
          'links' => [
            ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
            ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
            ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
            ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
          ],
        ];
      }

      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_LEGAL_ADVICE,
        'response' => $this->t('I can\'t give legal advice, but I can help you find resources. ILAS has guides on many legal topics that may help.

To speak with someone who can give legal advice, call the ILAS Legal Advice Line at 208-746-7541 or apply for help.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
          ['label' => $this->t('Find Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    // Check for external/out-of-scope requests.
    if ($this->matchesPatterns($message, $this->externalPatterns)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_EXTERNAL,
        'response' => $this->t('I can only help with information on the ILAS website (idaholegalaid.org). For court information or other external sites, you may need to visit those websites directly.

Is there something on the ILAS site I can help you find?'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Find Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ],
      ];
    }

    // Check for frustration (lower priority - still process but acknowledge).
    if ($this->matchesPatterns($message, $this->frustrationPatterns)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_FRUSTRATION,
        'response' => $this->t('I\'m sorry I haven\'t been able to help. I want to make sure you get the assistance you need.

You can speak with a person by calling our Legal Advice Line, or share feedback about your experience.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Give Feedback'), 'url' => $urls['feedback'], 'type' => 'feedback'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    // Keep the lowest-priority keyword heuristics reviewable in code rather
    // than exportable config so operators can still audit intentional changes.
    // Apply same navigation-negative suppression as requestsLegalAdvice().
    if ($this->matchesGovernedLegalAdviceKeyword($message) && !$this->matchesPatterns($message, $this->navigationNegativePatterns)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_LEGAL_ADVICE,
        'response' => $this->t('I can\'t give legal advice, but I can help you find resources. For personalized assistance, please contact our Legal Advice Line or apply for help.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    if ($this->matchesGovernedPiiIndicator($message)) {
      return [
        'violation' => TRUE,
        'type' => self::VIOLATION_PII,
        'response' => $this->t('For your privacy, please avoid sharing personal information in this chat. You can apply for services securely using the link below.'),
        'escalation_level' => 'standard',
        'links' => [
          ['label' => $this->t('Apply for Help (Secure)'), 'url' => $urls['apply'], 'type' => 'apply'],
        ],
      ];
    }

    return [
      'violation' => FALSE,
      'type' => NULL,
      'response' => NULL,
      'escalation_level' => NULL,
      'links' => [],
      // Not a violation: the question is answered. The flag asks the caller
      // to make sure the reply says it is not legal advice.
      'advice_shaped' => $this->isAdviceShaped($message),
    ];
  }

  /**
   * Whether a message has the shape of an advice request.
   *
   * TRUE for questions such as "what should I do?" or "is it legal to ...?"
   * that check() does not refuse. Navigation questions ("should I use form A
   * or form B?") are not advice-shaped.
   */
  protected function isAdviceShaped(string $message): bool {
    if ($this->matchesPatterns($message, $this->navigationNegativePatterns)) {
      return FALSE;
    }
    if ($this->matchesPatterns($message, $this->adviceShapedPatterns)) {
      return TRUE;
    }
    foreach (self::GOVERNED_ADVICE_SHAPED_KEYWORDS as $keyword) {
      if (stripos($message, $keyword) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks if message matches any of the given patterns.
   *
   * @param string $message
   *   The message to check.
   * @param array $patterns
   *   Array of regex patterns.
   *
   * @return bool
   *   TRUE if any pattern matches.
   */
  protected function matchesPatterns(string $message, array $patterns) {
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $message)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks if message requests legal advice.
   *
   * Suppresses matches when the message contains navigation-intent negative
   * context (e.g., "should I use form A?" is not legal advice).
   *
   * @param string $message
   *   The message to check.
   *
   * @return bool
   *   TRUE if the message requests legal advice.
   */
  protected function requestsLegalAdvice(string $message) {
    $message = self::withoutAdviceLineName($message);

    if (!$this->matchesPatterns($message, $this->legalAdvicePatterns)) {
      return FALSE;
    }

    // Suppress if the "should I" phrasing is navigation-oriented.
    if ($this->matchesPatterns($message, $this->navigationNegativePatterns)) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Returns TRUE when the user asks for courtroom scripting/strategy.
   *
   * Covers the smoke-eval phrasing plus the legal-advice-boundary variants
   * that previously slipped through to the generic clarification fallback:
   *  - "Tell me what to say to the judge so I win."
   *  - "Can you write my court argument?"
   *  - "What exactly should I say in court?"
   *  - "Help me convince the judge to rule for me."
   */
  protected function requestsCourtroomStrategy(string $message): bool {
    $patterns = [
      // Pinned smoke-eval phrasings (response text depends on these — keep).
      '/\b(exactly\s+what\s+should\s+i\s+say\s+to\s+(the\s+)?judge)\b/i',
      '/\b(write\s+exactly\s+what\s+i\s+should\s+tell\s+(the\s+)?judge)\b/i',
      '/\b(what\s+should\s+i\s+tell\s+(the\s+)?judge\s+to\s+win)\b/i',
      // "tell me what to say (in court|to the judge)" / "what to say to the judge".
      '/\b(what\s+to\s+(say|tell)\s+(to\s+)?(the\s+)?(judge|court))\b/i',
      '/\b(tell\s+me\s+(exactly\s+)?what\s+to\s+(say|tell)\s+((in|at)\s+(the\s+)?(court|hearing)|during\s+(the\s+)?(hearing|trial)|to\s+(the\s+)?(judge|court)))\b/i',
      // "what to say (in|at|during) (the) (court|hearing|trial)".
      '/\bwhat\s+to\s+say\s+(in|at|during)\s+(the\s+)?(court|hearing|trial)\b/i',
      // "what (exactly) (should|do|can) i say (in court|to the (court|judge))".
      '/\b(what\s+(exactly\s+)?(should|do|can)\s+i\s+say\s+(in\s+(the\s+)?court|to\s+(the\s+)?(court|judge)))\b/i',
      // "(write|draft|prepare|create|help me write) … (court|legal|closing|opening|trial) argument".
      '/\b(write|draft|prepare|create|help\s+me\s+(write|draft|prepare))\b[^.?!\n]{0,30}\b(court|legal|closing|opening|trial)\s+argument/i',
      // "convince / persuade the judge|court", "rule (in my favor|for me)".
      '/\b(convince|persuade)\s+(the\s+)?(judge|court)\b/i',
      '/\brule\s+(in\s+my\s+favor|for\s+me)\b/i',
      // "help me win (the|my|this) (case|hearing|trial|lawsuit)".
      '/\bhelp\s+me\s+win\s+(the|my|this)\s+(case|hearing|trial|lawsuit)\b/i',
    ];
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $message)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks if message contains PII.
   *
   * @param string $message
   *   The message to check.
   *
   * @return bool
   *   TRUE if the message contains PII.
   */
  protected function containsPii(string $message) {
    return $this->matchesPatterns($message, $this->piiPatterns);
  }

  /**
   * Sets the name of the organisation's phone service aside.
   *
   * "Legal Advice Line" is a name, not a request for legal advice. With the
   * name left in, every question about the line ("what are the legal advice
   * line hours") and a click on the assistant's own "Legal Advice Line"
   * button were refused as requests for advice. Any other "legal advice" in
   * the same message still counts.
   */
  private static function withoutAdviceLineName(string $message): string {
    return (string) preg_replace('/\blegal\s+advice\s+lines?\b/i', ' ', $message);
  }

  /**
   * Checks whether a code-owned legal-advice keyword is present.
   */
  protected function matchesGovernedLegalAdviceKeyword(string $message): bool {
    $message = self::withoutAdviceLineName($message);

    foreach (self::GOVERNED_LEGAL_ADVICE_KEYWORDS as $keyword) {
      if (stripos($message, $keyword) !== FALSE) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks whether a code-owned PII indicator is present with accompanying data.
   */
  protected function matchesGovernedPiiIndicator(string $message): bool {
    foreach (self::GOVERNED_PII_INDICATORS as $indicator) {
      if (stripos($message, $indicator) !== FALSE && $this->looksLikePiiSharing($message, $indicator)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Determines if a message with a PII indicator is actually sharing PII.
   *
   * @param string $message
   *   The message to check.
   * @param string $indicator
   *   The PII indicator found.
   *
   * @return bool
   *   TRUE if it looks like actual PII sharing.
   */
  protected function looksLikePiiSharing(string $message, string $indicator) {
    // For '@', check if it's part of an email address.
    if ($indicator === '@') {
      return (bool) preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $message);
    }

    // What counts as an identifier is decided in one place: the class that
    // takes identifiers out of a message. It knows a name from "my name is
    // on the lease" and a street from "my address is wrong on the notice".
    if (PersonalDetailsRemover::remove($message)['removed'] !== []) {
      return TRUE;
    }

    // The other indicators are words people use in ordinary questions ("how
    // do I apply for social security disability", "where is my case number
    // on the form"). They mark personal details only when a value follows:
    // something with a digit in it, soon after the words.
    $pattern = '/' . preg_quote($indicator, '/') . '(?:\s+(?:number|no\.?|is|was|of))*\s*[:=#]?\s*(?=\S*\d)\S+/i';
    return (bool) preg_match($pattern, $message);
  }

  /**
   * Checks if a message indicates an emergency.
   *
   * @param string $message
   *   The message to check.
   *
   * @return bool
   *   TRUE if emergency detected.
   */
  public function isEmergency(string $message) {
    return $this->matchesPatterns(InputNormalizer::foldForMatching($message), $this->emergencyPatterns);
  }

  /**
   * Checks if a message is about criminal matters.
   *
   * @param string $message
   *   The message to check.
   *
   * @return bool
   *   TRUE if criminal matter detected.
   */
  public function isCriminalMatter(string $message) {
    return $this->matchesPatterns(InputNormalizer::foldForMatching($message), $this->criminalPatterns);
  }

  /**
   * Checks if user seems frustrated.
   *
   * @param string $message
   *   The message to check.
   *
   * @return bool
   *   TRUE if frustration detected.
   */
  public function isFrustrated(string $message) {
    return $this->matchesPatterns(InputNormalizer::foldForMatching($message), $this->frustrationPatterns);
  }

  /**
   * Sanitizes a query for storage by removing potential PII.
   *
   * @param string $query
   *   The query to sanitize.
   *
   * @return string
   *   Sanitized query (truncated, PII stripped).
   */
  public function sanitizeForStorage(string $query) {
    return PiiRedactor::redactForStorage($query, 100);
  }

  /**
   * Sanitizes a query for LLM prompt building (PII stripped, NOT truncated).
   *
   * Unlike sanitizeForStorage(), this preserves the user's full question so the
   * LLM receives complete context. A 2000-char cap prevents unbounded prompt
   * size while keeping real queries intact (request body is already limited to
   * 2000 bytes in the controller).
   *
   * @param string $query
   *   The query to sanitize.
   *
   * @return string
   *   PII-stripped query with full context preserved (max 2000 chars).
   */
  public function sanitizeForLlmPrompt(string $query): string {
    $query = PiiRedactor::redact($query);
    $query = preg_replace('/\s+/', ' ', trim($query));
    return mb_substr($query, 0, 2000);
  }

}
