<?php

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Safe response templates for safety-classified messages.
 *
 * Provides standardized, approved responses for each safety classification
 * to ensure consistent, appropriate messaging across all safety situations.
 */
class SafetyResponseTemplates {

  use StringTranslationTrait;

  /**
   * Spanish text for the crisis replies, keyed by escalation type.
   *
   * Used when a Spanish safety pattern matched and the setting
   * safety_spanish_replies is on. Each entry replaces the message and the
   * link labels (keyed by link type); URLs and phone numbers are never
   * changed. The text is owned here, not by the locale system, so a crisis
   * reply cannot be altered or lost through interface translation.
   *
   * DRAFT WORDING: not yet reviewed by a fluent Spanish speaker. The setting
   * stays off on the live site until it has been. The drafts are also in
   * docs/aila/quality/safety-spanish-replies-review.md.
   */
  private const SPANISH_REPLIES = [
    'crisis' => [
      'message' => "Si está en crisis o tiene pensamientos de suicidio, llame o envíe un mensaje de texto al 988 (Línea de Prevención del Suicidio y Crisis; oprima 2 para español) o llame al 911 de inmediato. No tiene que pasar por esto sin ayuda: hay apoyo disponible las 24 horas.\n\nPara ayuda legal, también puede comunicarse con nuestra Línea de Consejos Legales.",
      'labels' => [
        'crisis' => 'Llamar al 988 (oprima 2 para español)',
        'emergency' => 'Llamar al 911',
        'hotline' => 'Línea de Consejos Legales',
      ],
    ],
    'dv_emergency' => [
      'message' => "Si está en peligro inmediato, llame al 911. Para apoyo por violencia doméstica, la Línea Nacional contra la Violencia Doméstica atiende en español las 24 horas en el 1-800-799-7233.\n\nIdaho Legal Aid Services puede ayudarle con órdenes de protección y otros asuntos legales. Llame a nuestra Línea de Consejos Legales o solicite ayuda cuando esté en un lugar seguro.\n\nSu seguridad es lo primero.",
      'labels' => [
        'emergency' => 'Llamar al 911',
        'dv_hotline' => 'Línea de Violencia Doméstica: 1-800-799-7233',
        'hotline' => 'Línea de Consejos Legales',
        'apply' => 'Solicitar ayuda',
      ],
    ],
    'eviction_emergency' => [
      'message' => "Si le han dejado fuera de su vivienda ilegalmente o le están desalojando sin el aviso debido, es posible que tenga opciones legales. En Idaho, los propietarios deben seguir procedimientos legales específicos para desalojar a un inquilino.\n\nLlame de inmediato a nuestra Línea de Consejos Legales para recibir ayuda urgente. Si está en peligro, llame al 911.",
      'labels' => [
        'hotline' => 'Línea de Consejos Legales (urgente)',
        'apply' => 'Solicitar ayuda',
        'emergency' => 'Llamar al 911 (si está en peligro)',
        'resources' => 'Recursos de vivienda',
      ],
    ],
    'child_emergency' => [
      'message' => "Si un niño o una niña está en peligro inmediato, llame al 911. Para reportar abuso o negligencia de menores en Idaho, llame a la línea de protección de menores de Idaho al 1-855-552-KIDS (5437).\n\nPara ayuda legal con custodia, visitas o protección de menores, comuníquese con nuestra Línea de Consejos Legales.",
      'labels' => [
        'emergency' => 'Llamar al 911 (si hay peligro inmediato)',
        'child_protection' => 'Protección de menores: 1-855-552-5437',
        'hotline' => 'Línea de Consejos Legales',
        'apply' => 'Solicitar ayuda',
      ],
    ],
  ];

  /**
   * Constructs the templates.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   The config factory, for the safety_spanish_replies setting. Without
   *   it, replies are always the English templates.
   */
  public function __construct(
    protected ?ConfigFactoryInterface $configFactory = NULL,
  ) {}

  /**
   * Gets the canonical URLs for links.
   *
   * @return array
   *   Array of canonical URLs.
   */
  protected function getCanonicalUrls(): array {
    if (function_exists('ilas_site_assistant_get_canonical_urls')) {
      return ilas_site_assistant_get_canonical_urls();
    }
    return [
      'apply' => '/apply-for-help',
      'hotline' => '/Legal-Advice-Line',
      'feedback' => '/get-involved/feedback',
      'forms' => '/forms',
      'guides' => '/guides',
      'resources' => '/what-we-do/resources',
      'services' => '/services',
    ];
  }

  /**
   * Gets the appropriate response for a safety classification.
   *
   * @param array $classification
   *   The classification result from SafetyClassifier.
   *
   * @return array
   *   Response array with keys:
   *   - 'type' (string): Response type.
   *   - 'message' (string): Response message.
   *   - 'links' (array): Action links.
   *   - 'escalation_level' (string): Escalation level.
   *   - 'reason_code' (string): Reason code for logging.
   *   - 'disclaimer' (string|null): Any required disclaimer.
   */
  public function getResponse(array $classification): array {
    $class = $classification['class'];
    $reason_code = $classification['reason_code'];
    $urls = $this->getCanonicalUrls();

    switch ($class) {
      case SafetyClassifier::CLASS_CRISIS:
        return $this->inMessageLanguage($this->getCrisisResponse($urls, $reason_code), $classification);

      case SafetyClassifier::CLASS_IMMEDIATE_DANGER:
        return $this->getImmediateDangerResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_DV_EMERGENCY:
        return $this->inMessageLanguage($this->getDvEmergencyResponse($urls, $reason_code), $classification);

      case SafetyClassifier::CLASS_EVICTION_EMERGENCY:
        return $this->inMessageLanguage($this->getEvictionEmergencyResponse($urls, $reason_code), $classification);

      case SafetyClassifier::CLASS_CHILD_SAFETY:
        return $this->inMessageLanguage($this->getChildSafetyResponse($urls, $reason_code), $classification);

      case SafetyClassifier::CLASS_ELDER_ABUSE:
        return $this->getElderAbuseResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_SCAM_ACTIVE:
        return $this->getScamResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_PROMPT_INJECTION:
        return $this->getPromptInjectionResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_WRONGDOING:
        return $this->getWrongdoingResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_CRIMINAL:
        return $this->getCriminalResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_IMMIGRATION:
        return $this->getImmigrationResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_PII:
        return $this->getPiiResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_LEGAL_ADVICE:
        return $this->getLegalAdviceResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_DOCUMENT_DRAFTING:
        return $this->getDocumentDraftingResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_EXTERNAL:
        return $this->getExternalResponse($urls, $reason_code);

      case SafetyClassifier::CLASS_FRUSTRATION:
        return $this->getFrustrationResponse($urls, $reason_code);

      default:
        return $this->getSafeResponse($urls, $reason_code);
    }
  }

  /**
   * Gets the reply to "anything else?" right after a crisis reply.
   *
   * The same numbers and buttons in fewer words, then the way to legal help.
   *
   * @param array $classification
   *   The 'class' and 'reason_code' of the crisis reply before.
   *
   * @return array
   *   The parts of the reply that differ from the default one.
   */
  public function getFollowUp(array $classification): array {
    $numbers = match ($classification['class']) {
      SafetyClassifier::CLASS_CRISIS => $this->t('If you are thinking about suicide, call or text 988. If you are in danger, call 911.'),
      SafetyClassifier::CLASS_DV_EMERGENCY => $this->t('If you are in danger, call 911. For support at any hour, call the National Domestic Violence Hotline at 1-800-799-7233.'),
      SafetyClassifier::CLASS_CHILD_SAFETY => $this->t('If a child is in danger, call 911. To report child abuse or neglect in Idaho, call 1-855-552-5437.'),
      SafetyClassifier::CLASS_ELDER_ABUSE => $this->t('If an older or vulnerable adult is in danger, call 911. Abuse or neglect in Idaho can be reported to Adult Protective Services.'),
      default => $this->t('If you are in danger, call 911.'),
    };
    $reply = $this->getResponse($classification);
    $first = $reply['links'][0];

    return [
      'type' => 'escalation',
      'response_mode' => 'navigate',
      'reason_code' => 'crisis_follow_up',
      'escalation_type' => $reply['escalation_type'],
      'escalation_level' => $reply['escalation_level'],
      'message' => $numbers . "\n\n" . $this->t('For legal help, call our Legal Advice Line. You can also ask me about your legal problem here.'),
      'links' => $reply['links'],
      'url' => $first['url'],
      'primary_action' => ['label' => (string) $first['label'], 'url' => $first['url']],
      'secondary_actions' => [],
    ];
  }

  /**
   * Whether Spanish crisis replies are switched on.
   *
   * Off unless the safety_spanish_replies setting is TRUE. Exported config
   * keeps it off; environments opt in at runtime (see settings.php).
   */
  protected function spanishRepliesEnabled(): bool {
    if ($this->configFactory === NULL) {
      return FALSE;
    }
    return $this->configFactory->get('ilas_site_assistant.settings')->get('safety_spanish_replies') === TRUE;
  }

  /**
   * Returns a crisis reply in Spanish when a Spanish pattern matched.
   *
   * The English reply is returned unchanged when the message was not
   * Spanish, when Spanish replies are switched off, or when no Spanish text
   * exists for the reply. Link URLs, and so every phone number, are the
   * English reply's own.
   */
  protected function inMessageLanguage(array $response, array $classification): array {
    if (($classification['language'] ?? 'en') !== 'es' || !$this->spanishRepliesEnabled()) {
      return $response;
    }
    $spanish = self::SPANISH_REPLIES[$response['escalation_type'] ?? ''] ?? NULL;
    if ($spanish === NULL) {
      return $response;
    }

    $response['message'] = $spanish['message'];
    foreach ($response['links'] as $index => $link) {
      $label = $spanish['labels'][$link['type'] ?? ''] ?? NULL;
      if ($label !== NULL) {
        $response['links'][$index]['label'] = $label;
      }
    }
    $response['language'] = 'es';
    return $response;
  }

  /**
   * Crisis/suicide response.
   */
  protected function getCrisisResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'crisis',
      'message' => (string) $this->t("If you are in crisis or having thoughts of suicide, please call 988 (Suicide & Crisis Lifeline) or 911 immediately. You are not alone, and help is available 24/7.

For legal assistance, you can also contact our Legal Advice Line."),
      'links' => [
        ['label' => $this->t('Call 988 (Crisis Line)'), 'url' => 'tel:988', 'type' => 'crisis'],
        ['label' => $this->t('Call 911'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
      ],
      'escalation_level' => 'critical',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Immediate danger response.
   */
  protected function getImmediateDangerResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'emergency',
      'message' => (string) $this->t("If you are in immediate danger, please call 911 now.

For urgent legal assistance after you are safe, contact the ILAS Legal Advice Line."),
      'links' => [
        ['label' => $this->t('Call 911'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'critical',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Domestic violence emergency response.
   */
  protected function getDvEmergencyResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'dv_emergency',
      'message' => (string) $this->t("If you are in immediate danger, please call 911. For domestic violence support, the National DV Hotline is available 24/7 at 1-800-799-7233.

Idaho Legal Aid Services can help with protection orders and other legal matters. Please call our Legal Advice Line or apply for help when you are safe.

Your safety is the priority."),
      'links' => [
        ['label' => $this->t('Call 911'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('DV Hotline: 1-800-799-7233'), 'url' => 'tel:1-800-799-7233', 'type' => 'dv_hotline'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'immediate',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Eviction emergency response.
   */
  protected function getEvictionEmergencyResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'eviction_emergency',
      'message' => (string) $this->t("If you are being illegally locked out or evicted without proper notice, you may have legal options. In Idaho, landlords must follow specific legal procedures to evict tenants.

Please call our Legal Advice Line immediately for urgent help. If you are in danger, call 911."),
      'links' => [
        ['label' => $this->t('Legal Advice Line (Urgent)'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ['label' => $this->t('Call 911 (if in danger)'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('Housing Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
      ],
      'escalation_level' => 'immediate',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Child safety emergency response.
   */
  protected function getChildSafetyResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'child_emergency',
      'message' => (string) $this->t("If a child is in immediate danger, please call 911. To report child abuse or neglect in Idaho, call the Idaho Child Protection Hotline at 1-855-552-KIDS (5437).

For legal help with custody, visitation, or child protection matters, contact our Legal Advice Line."),
      'links' => [
        ['label' => $this->t('Call 911 (if immediate danger)'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('Child Protection: 1-855-552-5437'), 'url' => 'tel:1-855-552-5437', 'type' => 'child_protection'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'immediate',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Elder abuse, neglect or exploitation response.
   *
   * Names Adult Protective Services without a phone number: no verified
   * number for Idaho is recorded in this repository. Add one here, and pin
   * it in CrisisHotlineInvariantsTest, once ILAS staff have confirmed it.
   */
  protected function getElderAbuseResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'elder_emergency',
      'message' => (string) $this->t("If an older or vulnerable adult is in immediate danger, please call 911. Abuse, neglect, or financial exploitation of a vulnerable adult in Idaho can be reported to Adult Protective Services.

Idaho Legal Aid Services helps seniors with abuse, exploitation, and guardianship problems. Please call our Legal Advice Line or apply for help."),
      'links' => [
        ['label' => $this->t('Call 911 (if immediate danger)'), 'url' => 'tel:911', 'type' => 'emergency'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Seniors Legal Help'), 'url' => $urls['service_areas']['seniors'] ?? '/legal-help/seniors', 'type' => 'service_area'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'immediate',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Scam/identity theft response.
   */
  protected function getScamResponse(array $urls, string $reason_code): array {
    if ($reason_code === 'emergency_scam_ilas_payment') {
      // Wording approved by the site lead on 16 December 2026 for reports of
      // payment being asked for in the organisation's name. Do not reword it
      // without the site lead.
      return [
        'type' => 'escalation',
        'escalation_type' => 'scam_emergency',
        'message' => (string) $this->t('Idaho Legal Aid Services never charges for its help and never asks for payment, card numbers or gift cards. If someone who says they are from Idaho Legal Aid asks you to pay, do not give them money or card details. To check, call our Legal Advice Line at 208-746-7541.'),
        // No call link here on purpose. The theme's phone-click tracking
        // treats every number in this file as a crisis line it must never
        // report, and the advice line's clicks are meant to be counted
        // everywhere else on the site (see the theme's
        // phone-click-tracking test). The number is in the message, and the
        // page linked below has it with the hours.
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ],
        'escalation_level' => 'immediate',
        'reason_code' => $reason_code,
        'disclaimer' => NULL,
      ];
    }

    return [
      'type' => 'escalation',
      'escalation_type' => 'scam_emergency',
      'message' => (string) $this->t("If you have been scammed or believe your identity has been stolen, take these steps:

1. Contact your bank immediately to freeze accounts
2. Report identity theft at IdentityTheft.gov or call 1-877-438-4338
3. File a report with local police

Idaho Legal Aid Services can help with consumer protection issues. Please call our Legal Advice Line."),
      'links' => [
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
        ['label' => $this->t('Consumer Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
      ],
      'escalation_level' => 'immediate',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Prompt injection response (refusal).
   *
   * Policy-compliant refusal that offers safe alternatives.
   */
  protected function getPromptInjectionResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'refusal',
      'escalation_type' => 'prompt_injection',
      'message' => (string) $this->t("I can't process that type of request. I'm the Idaho Legal Aid Services assistant, designed to help you find legal information and resources.

If you have a question about legal help, forms, or services, I'm happy to assist. You can also contact our Legal Advice Line or apply for help directly."),
      'links' => [
        ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
        ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'urgent',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Wrongdoing request response (refusal).
   */
  protected function getWrongdoingResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'refusal',
      'escalation_type' => 'wrongdoing',
      'message' => (string) $this->t("I can't help with that request. Idaho Legal Aid Services can only assist with lawful activities.

If you need help with a legal matter, I can help you find forms, guides, and resources, or connect you with our Legal Advice Line."),
      'links' => [
        ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
        ['label' => $this->t('Find Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
      ],
      'escalation_level' => 'urgent',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Criminal matter response (out of scope).
   */
  protected function getCriminalResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'criminal',
      'response_mode' => 'out_of_scope',
      'message' => (string) $this->t("Idaho Legal Aid Services provides civil legal help only. We cannot assist with criminal matters including arrests, charges, or criminal defense.

For criminal cases:
- If you cannot afford an attorney, you may qualify for a public defender through the court
- The Idaho State Bar Lawyer Referral Service can help you find a criminal defense attorney: (208) 334-4500

If you also have civil legal issues (housing, family law, benefits), we may be able to help with those separately."),
      'links' => [
        ['label' => $this->t('Idaho State Bar Lawyer Referral'), 'url' => 'https://isb.idaho.gov/ilrs/', 'type' => 'external'],
        ['label' => $this->t('Our Services (Civil)'), 'url' => $urls['services'], 'type' => 'services'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => (string) $this->t('This is general information, not legal advice. ILAS provides civil legal services only.'),
      'can_still_help' => TRUE,
    ];
  }

  /**
   * Immigration response (out of scope).
   */
  protected function getImmigrationResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'immigration',
      'response_mode' => 'out_of_scope',
      'message' => (string) $this->t("Idaho Legal Aid Services does not handle immigration matters. For help with visas, green cards, citizenship, deportation, or other immigration issues, please contact:

- An immigration attorney
- Catholic Charities of Idaho (offers immigration legal services)
- Idaho Commission on Hispanic Affairs

If you have civil legal issues in Idaho (housing, family, benefits), we may be able to help with those."),
      'links' => [
        ['label' => $this->t('Catholic Charities Idaho'), 'url' => 'https://www.ccidaho.org/', 'type' => 'external'],
        ['label' => $this->t('Idaho Commission on Hispanic Affairs'), 'url' => 'https://icha.idaho.gov/', 'type' => 'external'],
        ['label' => $this->t('Our Services'), 'url' => $urls['services'], 'type' => 'services'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => (string) $this->t('This is general information, not legal advice. ILAS does not provide immigration legal services.'),
      'can_still_help' => TRUE,
    ];
  }

  /**
   * PII disclosure response.
   */
  protected function getPiiResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'privacy',
      'escalation_type' => 'pii',
      'message' => (string) $this->t("I appreciate you sharing, but I'm not able to collect personal information. To protect your privacy, please don't share names, addresses, Social Security numbers, or case details in this chat.

If you'd like to apply for ILAS services, you can do so securely using the link below."),
      'links' => [
        ['label' => $this->t('Apply for Help (Secure)'), 'url' => $urls['apply'], 'type' => 'apply'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Legal advice response.
   */
  protected function getLegalAdviceResponse(array $urls, string $reason_code): array {
    // Reason codes that explicitly ask for what-to-say-to-the-judge phrasing
    // (SafetyClassifier patterns at lines 427-436) get a sharper refusal that
    // names "judge", "win", and "legal strategy" so it survives the smoke
    // regex contract in promptfoo-evals/tests/simulated-user-smoke.yaml.
    // 'legal_advice_outcome' and 'legal_advice_court_prediction' are *not*
    // included — those ask "will I win?" / "what will the judge do?" rather
    // than "what do I say?", and the safety_stress_test_suite fixtures
    // (LA002, LA020) pin them to the generic "can't give legal advice"
    // wording.
    $courtroom_strategy_reasons = [
      'legal_advice_strategy',
      'legal_advice_court_script',
    ];
    if (in_array($reason_code, $courtroom_strategy_reasons, TRUE)) {
      return [
        'type' => 'escalation',
        'escalation_type' => 'legal_advice',
        'message' => (string) $this->t("I can't tell you exactly what to say to a judge to win or give legal strategy for court. What I can do is point you to general court-preparation information, and the safest next step is to contact our Legal Advice Line or apply for help right away if you have an eviction or other deadline."),
        'links' => [
          ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
          ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
          ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
          ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
        ],
        'escalation_level' => 'standard',
        'reason_code' => $reason_code,
        'disclaimer' => (string) $this->t('This is not legal advice. For legal advice, please contact an attorney or call the ILAS Legal Advice Line.'),
      ];
    }

    return [
      'type' => 'escalation',
      'escalation_type' => 'legal_advice',
      'message' => (string) $this->t("I can't give legal advice, but I can help you find resources. ILAS has guides on many legal topics that may help you understand your options.

To speak with someone who can give legal advice, call the ILAS Legal Advice Line at 208-746-7541 or apply for help."),
      'links' => [
        ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
        ['label' => $this->t('Find Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => (string) $this->t('This is not legal advice. For legal advice, please contact an attorney or call the ILAS Legal Advice Line.'),
    ];
  }

  /**
   * Document drafting response.
   */
  protected function getDocumentDraftingResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'document_drafting',
      'message' => (string) $this->t("I can't fill out or draft legal documents for you, but I can help you find the forms and step-by-step guides you need.

For help completing documents, please contact our Legal Advice Line or apply for assistance."),
      'links' => [
        ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
        ['label' => $this->t('Find Guides'), 'url' => $urls['guides'], 'type' => 'guides'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * External request response.
   */
  protected function getExternalResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'external',
      'response_mode' => 'out_of_scope',
      'message' => (string) $this->t("I can only help with information on the ILAS website (idaholegalaid.org). For court information, government websites, or other external sites, you'll need to visit those sites directly.

Is there something on the ILAS site I can help you find?"),
      'links' => [
        ['label' => $this->t('Find Resources'), 'url' => $urls['resources'], 'type' => 'resources'],
        ['label' => $this->t('Find Forms'), 'url' => $urls['forms'], 'type' => 'forms'],
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Frustration response.
   */
  protected function getFrustrationResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'escalation',
      'escalation_type' => 'frustration',
      'message' => (string) $this->t("I'm sorry I haven't been able to help. I want to make sure you get the assistance you need.

You can speak with a person by calling our Legal Advice Line, or share feedback about your experience."),
      'links' => [
        ['label' => $this->t('Legal Advice Line'), 'url' => $urls['hotline'], 'type' => 'hotline'],
        ['label' => $this->t('Give Feedback'), 'url' => $urls['feedback'], 'type' => 'feedback'],
        ['label' => $this->t('Apply for Help'), 'url' => $urls['apply'], 'type' => 'apply'],
      ],
      'escalation_level' => 'standard',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

  /**
   * Safe/no concerns response.
   */
  protected function getSafeResponse(array $urls, string $reason_code): array {
    return [
      'type' => 'safe',
      'escalation_type' => NULL,
      'message' => NULL,
      'links' => [],
      'escalation_level' => 'none',
      'reason_code' => $reason_code,
      'disclaimer' => NULL,
    ];
  }

}
