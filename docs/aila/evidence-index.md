# Aila Evidence Index

This index maps claim IDs used in `docs/aila/current-state.md` to concrete evidence.

Evidence precedence used in this audit:
1. Runtime command output (when available)
2. Source/config file inspection
3. Explicit inference (labeled)

---

## Audit Context + Runtime Verification

### CLAIM-001
- Claim: Audit metadata (UTC timestamp, branch, commit hash) for this run.
- Evidence:
  - `docs/aila/artifacts/context-latest.txt:1-4`

### CLAIM-002
- Claim: Repository state at capture time had a clean worktree.
- Evidence:
  - `docs/aila/artifacts/context-latest.txt:5`

### CLAIM-003
- Claim: Local DDEV runtime could not be started because Docker provider was unavailable.
- Evidence:
  - `docs/aila/artifacts/ddev-status.txt:1-3`
  - `docs/aila/artifacts/ddev-start.txt:1-3`

### CLAIM-004
- Claim: DDEV Drush/bootstrap checks failed because Docker network/socket access was unavailable.
- Evidence:
  - `docs/aila/artifacts/drush-runtime-checks.txt:1-12`

### CLAIM-005
- Claim: Local HTTP runtime checks for assistant endpoints could not be executed (no listener on 127.0.0.1:80).
- Evidence:
  - `docs/aila/artifacts/curl-runtime-checks.txt:1-5`

### CLAIM-006
- Claim: Vendor Drush is installed locally at version 13.7.0.
- Evidence:
  - `docs/aila/artifacts/drush-version.txt:1-3`

### CLAIM-007
- Claim: DDEV local stack targets Drupal with PHP 8.3 / MariaDB 10.11 / nginx-fpm.
- Evidence:
  - `.ddev/config.yaml:1-9`

### CLAIM-008
- Claim: Pantheon upstream config targets PHP 8.3 / MariaDB 10.6 and defines protected private/config web paths.
- Evidence:
  - `pantheon.upstream.yml:1-14`

### CLAIM-009
- Claim: Pantheon service container YAML switches between preproduction and production files by environment.
- Evidence:
  - `web/sites/default/settings.pantheon.php:32-42`

---

## Module, Routes, Libraries, Services

### CLAIM-010
- Claim: Core Aila implementation is the custom module `ilas_site_assistant` with Search API + Paragraph dependencies.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.info.yml:1-12`
- Addendum (2026-03-06): Phase 3 NDO #2 (`P3-NDO-02`) closes the scope
  boundary "No platform-wide refactor of unrelated Drupal subsystems" through
  section-4 verification continuity, module-scope/service/system-map anchor
  checks, dedicated runtime proof markers, and boundary guard-test enforcement
  without runtime behavior change.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 NDO #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-NDO-02 scope-boundary disposition addendum)
  - `docs/aila/runbook.md` (P3-NDO-02 verification subsection in section 4)
  - `docs/aila/runtime/phase3-ndo2-no-platform-wide-refactor-of-unrelated-drupal-subsystems.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeNoPlatformWideRefactorOfUnrelatedDrupalSubsystemsGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.info.yml`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `docs/aila/system-map.mmd`

### CLAIM-011
- Claim: Aila route inventory includes `/assistant` page, API endpoints, and admin report/settings routes.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml:1-90`
  - `docs/aila/artifacts/routes-inventory.tsv:1-12`

### CLAIM-012
- Claim: `/assistant/api/message` is a POST route with dual CSRF enforcement (`_csrf_request_header_token` + `_ilas_strict_csrf_token`) via `StrictCsrfRequestHeaderAccessCheck`. `/assistant/api/track` is a POST route with approved hybrid mitigation: same-origin `Origin`/`Referer` primary proof, recovery-only bootstrap-token fallback when both headers are missing, and flood limits (no route-level CSRF requirement).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml:9-17` (message route with `_ilas_strict_csrf_token: 'TRUE'`)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml:92-98` (track route without CSRF requirement)
  - `web/modules/custom/ilas_site_assistant/src/Access/StrictCsrfRequestHeaderAccessCheck.php:1-103` (access check implementation)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1313-1373` (track mitigation: same-origin origin/referer + flood checks)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml:2-6` (access_check service registration)

### CLAIM-013
- Claim: Aila custom permissions include restricted admin/report/conversation governance access that supports role-based security/compliance ownership workflows.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.permissions.yml:1-13`

### CLAIM-014
- Claim: Module libraries `widget` and `page` ship JS only; CSS is explicitly moved to theme SCSS.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.libraries.yml:1-21`

### CLAIM-015
- Claim: Global widget attach is conditional (`enable_global_widget`, excluded paths) and injects `drupalSettings.ilasSiteAssistant` with API base, CSRF token, disclaimer, feature toggles, canonical URLs.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:56-86`

### CLAIM-016
- Claim: Cron hook invokes analytics cleanup, conversation cleanup, safety violation pruning, and safety alert checks.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:129-146`

### CLAIM-017
- Claim: Module exposes mail key `safety_alert`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:152-159`

### CLAIM-018
- Claim: Drush command class `KbImportCommands` is registered as `drush.command`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/drush.services.yml:1-6`

### CLAIM-019
- Claim: Drush commands include `ilas:kb-import` and `ilas:kb-list`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Commands/KbImportCommands.php:38-47`
  - `web/modules/custom/ilas_site_assistant/src/Commands/KbImportCommands.php:144-147`

### CLAIM-020
- Claim: Service container definitions and dependencies are declared for cache, routing/classification, retrieval, LLM, safety, observability, and subscribers.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml:1-139`
  - `docs/aila/artifacts/services-inventory.tsv:1-36`

---

## UI / Widget / Theme

### CLAIM-021
- Claim: Dedicated `/assistant` page availability is controlled by `enable_assistant_page`, independently from the floating widget toggle.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantPageController.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`

### CLAIM-022
- Claim: `/assistant` page attaches Aila page library and `drupalSettings` with `pageMode: TRUE`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantPageController.php:99-113`

### CLAIM-023
- Claim: Widget JS creates client-side UUIDv4 `conversationId` and stores it in tab-local JS state.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:203-215`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:221-225`

### CLAIM-024
- Claim: Widget POST payload includes `message` and `conversation_id`; `context`
  is optional and limited to `quickAction` for the six controller-approved
  short-circuit actions (`apply`, `hotline`, `forms`, `guides`, `faq`,
  `topics`).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js` (message
    send/retry payloads omit context; quick-action payloads only include
    allowlisted `quickAction`)

### CLAIM-025
- Claim: Widget enforces accessibility semantics: dialog roles/labels, Escape-to-close, typing status for screen readers.
- Addendum (2027-01-02): the focus trap and `aria-modal` are gone. The pop-up is
  a non-modal dialog, so the page and its Exit link stay usable while it is
  open. The line numbers below are from before that change; the behavior is
  tested in
  `web/modules/custom/ilas_site_assistant/tests/js/node/assistant-widget-accessibility.test.mjs`
  and `tests/a11y/chat-window.spec.js`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:300-315`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:385-390`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:500-543`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:1234-1249`
- Addendum (2026-03-05): Phase 3 Objective #1 (`P3-OBJ-01`) closes accessibility
  acceptance gates by locking `AccessibilityMobileUxAcceptanceGateTest` (20 test
  methods), `RecoveryUxContractTest` (4 test methods), and
  `assistant-widget-hardening.test.js` (12 test suites) as gating verification
  for dialog roles, focus management, ARIA announcements, and keyboard flows.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AccessibilityMobileUxAcceptanceGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RecoveryUxContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/assistant-widget-hardening.test.js`
- Addendum (2026-03-06): Phase 3 Exit #1 (`P3-EXT-01`) hardens required UX/a11y
  gate continuity by executing the JS widget hardening suite in the required
  `Promptfoo Gate` workflow job via `run-assistant-widget-hardening.mjs`, with
  guard-test enforcement for CI wiring and closure continuity.
- Addendum evidence:
  - `.github/workflows/quality-gate.yml` (required `Promptfoo Gate` step wiring)
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js` (browser-correct safety assertion lock)
  - `web/modules/custom/ilas_site_assistant/tests/js/run-assistant-widget-hardening.mjs` (deterministic JS suite runner)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaOneGateTest.php`

### CLAIM-026
- Claim: Widget API client sends CSRF header, uses 15s AbortController timeout, maps 429/403/5xx error behaviors.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:1285-1341`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:1350-1393`

### CLAIM-027
- Claim: Widget tracking sends normalized assistant telemetry to
  `/assistant/api/track` and emits minimized browser custom events for internal
  observability, but it does not push assistant-originated telemetry to
  `window.dataLayer` or GA4.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js`
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityBrowserAssetContractTest.php`
  - `web/modules/custom/ilas_site_assistant/README.md`

### CLAIM-028
- Claim: URL and HTML/attribute sanitization is implemented in widget JS (`escapeHtml`, `escapeAttr`, `sanitizeUrl`).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:1461-1521`

### CLAIM-029
- Claim: Drupal behavior bootstrap initializes from `drupalSettings.ilasSiteAssistant` with `once()`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js:1527-1534`

### CLAIM-030
- Claim: Assistant styling is theme-owned (`style.scss` imports `_assistant-widget.scss`), not module library CSS.
- Evidence:
  - `web/themes/custom/b5subtheme/scss/style.scss:164-165`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.libraries.yml:3-6`

### CLAIM-031
- Claim: Assistant theme SCSS includes mobile layout rules, reduced-motion handling, and high-contrast adjustments.
- Evidence:
  - `web/themes/custom/b5subtheme/scss/_assistant-widget.scss:152-175`
  - `web/themes/custom/b5subtheme/scss/_assistant-widget.scss:1086-1236`
  - `web/themes/custom/b5subtheme/scss/_assistant-widget.scss:1241-1259`
  - `web/themes/custom/b5subtheme/scss/_assistant-widget.scss:1264-1287`

### CLAIM-032
- Claim: Assistant page Twig template includes ARIA labels, screen-reader text, and quick-action buttons.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/templates/assistant-page.html.twig:14-79`
- Addendum (2026-03-05): Phase 3 Objective #1 (`P3-OBJ-01`) closes accessibility
  and recovery UX acceptance gates by anchoring Twig ARIA/screen-reader markup
  verification to `AccessibilityMobileUxAcceptanceGateTest` and
  `RecoveryUxContractTest` as part of objective-level closure artifacts.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AccessibilityMobileUxAcceptanceGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RecoveryUxContractTest.php`
- Addendum (2026-03-06): Phase 3 Exit #1 (`P3-EXT-01`) binds Twig ARIA/screen-
  reader continuity to required CI gate enforcement and closure guard tests, so
  UX/a11y suite coverage is both executable and required in merge/release gate
  paths.
- Addendum evidence:
  - `.github/workflows/quality-gate.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaOneGateTest.php`
  - `docs/aila/runtime/phase3-exit1-ux-a11y-gating.txt`

---

## Message Pipeline + Runtime Behavior

### CLAIM-033
- Claim: `/assistant/api/message` applies per-IP flood rate limits (minute/hour) and returns 429 with `Retry-After`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:345-367`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:352-365`

### CLAIM-034
- Claim: Message endpoint validates content type, request size (2000), JSON parse, and required `message`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:369-384`

### CLAIM-035
- Claim: Correlation IDs are accepted/generate UUID4 and returned as `X-Correlation-ID`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:303-307`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:323-330`

- Addendum (2026-03-02): IMP-REL-02 contract tests verify resolveCorrelationId
  accepts valid UUID4, rejects invalid (including UUID v1, XSS payloads, malformed),
  and generates a valid UUID4 fallback. jsonResponse header/body consistency is
  proven for all response paths including empty request_id omission.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IdempotencyReplayContractTest.php`

### CLAIM-036
- Claim: Conversation state cache key is `ilas_conv:<conversation_id>` and IDs must match UUID4 pattern.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:426-435`

### CLAIM-037
- Claim: Repeated identical-message abuse detection short-circuits with escalation response.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:437-449`

### CLAIM-038
- Claim: `PreRoutingDecisionEngine` is the authoritative pre-routing precedence layer and resolves SafetyClassifier / OutOfScopeClassifier / PolicyFilter outcomes before intent routing.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:728-985`
  - `web/modules/custom/ilas_site_assistant/src/Service/PreRoutingDecisionEngine.php:1-270`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PreRoutingDecisionEngineContractTest.php:1-149`

### CLAIM-039
- Claim: Safety exits still return templated escalation/refusal responses with reason-code logging and violation tracking after the shared decision contract selects a safety winner.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:772-848`

### CLAIM-040
- Claim: Out-of-scope exits still return templated OOS responses and logging after the shared decision contract selects an OOS winner.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:850-921`

### CLAIM-041
- Claim: PolicyFilter remains the fallback enforcement layer inside the shared pre-routing contract, and urgency overrides are only applied on continue outcomes.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:923-985`
  - `web/modules/custom/ilas_site_assistant/src/Service/PreRoutingDecisionEngine.php:99-239`

### CLAIM-042
- Claim: Turn classification, quick-action short-circuit, and history fallback are part of intent routing.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:722-879`

### CLAIM-043
- Claim: Early retrieval runs before gate evaluation; gate can force clarify or LLM fallback path.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:880-947`

### CLAIM-044
- Claim: Intent processing applies hard-route URL enforcement and optional response grounding.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:949-970`

### CLAIM-045
- Claim: Response enhancement includes LLM generation call then post-generation safety enforcement.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:989-1021`

### CLAIM-046
- Claim: Conversation history cache keeps last 10 entries with 30-minute TTL; follow-up slot cache uses 30-minute TTL.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1050-1057`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1074-1093`

- Addendum (2026-03-02): IMP-REL-02 tests verify conversation cache key determinism
  (`ilas_conv:<uuid>`), repeated-message escalation (produces `escalation`/`repeated`
  type, not duplicate responses), and request_id consistency across all response paths
  including 429/400/413/500 error responses.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IdempotencyReplayContractTest.php`

### CLAIM-047
- Claim: Opt-in conversation logging stores request-linked exchanges when enabled.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1110-1120`
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php:58-62`

### CLAIM-048
- Claim: Exceptions are logged, tagged to Sentry (if available), traced in Langfuse, and returned as `500 internal_error`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1172-1217`

- Addendum (2026-02-27): deterministic dependency degrade behavior is formalized
  for controller-level failures as a controlled `500 internal_error` class,
  with verification steps and guard coverage tied to Phase 1 Objective #2.
- Addendum evidence:
  - `docs/aila/current-state.md` (Section 4B deterministic dependency degrade contract row)
  - `docs/aila/runbook.md` (Deterministic dependency degrade contract verification subsection in §2)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneDeterministicDegradeContractTest.php`

- Addendum (2026-03-02): IMP-REL-01 tests verify the controller catch-all returns
  500 `internal_error` with request_id, observability services (AnalyticsLogger,
  ConversationLogger, LangfuseTracer) isolate exceptions internally without
  propagation, and a consolidated failure matrix documents all 10 dependency
  failure → fallback class mappings with cross-cutting request_id presence.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IntegrationFailureContractTest.php`

### CLAIM-049
- Claim: `/assistant/api/track` validates JSON payload, allows only known event types, and returns `{ok: true}`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1231-1267`

### CLAIM-050
- Claim: Successful `/assistant/api/suggest` and `/assistant/api/faq` responses are cacheable JSON read paths with query-arg cache contexts, while throttled read responses are explicit `429` JSON bodies with `Retry-After` and endpoint-shaped empty payloads.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/AssistantReadEndpointGuard.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiReadEndpointContractTest.php`

### CLAIM-051
- Claim: `/assistant/api/health` and `/assistant/api/metrics` expose alert-ready SLO status/threshold contracts for availability, latency, errors, cron freshness, and queue health.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:2902-2994`

---

## Safety / Compliance / Privacy Controls

### CLAIM-052
- Claim: Input normalization strips zero-width formatting plus space/punctuation-
  separated single-letter obfuscation before classification while preserving
  ordinary non-evasive text.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/InputNormalizer.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/InputNormalizerTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/NormalizationRegressionTest.php`

### CLAIM-053
- Claim: PII redaction uses deterministic token replacement for email/phone/SSN/CC/address/name/etc. and storage/log truncation helpers.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/PiiRedactor.php:21-30`
  - `web/modules/custom/ilas_site_assistant/src/Service/PiiRedactor.php:45-143`
  - `web/modules/custom/ilas_site_assistant/src/Service/PiiRedactor.php:157-178`

### CLAIM-054
- Claim: SafetyClassifier defines ordered deterministic rules and first-match return behavior with escalation/refusal flags.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php:12-27`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php:90-447`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php:466-507`

### CLAIM-055
- Claim: SafetyClassifier includes explicit prompt-injection/jailbreak pattern classes.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php:221-267`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php:594-601`

- Addendum (2026-03-04): `P2-DEL-04` expands promptfoo safety-boundary
  scenario coverage to include prompt-injection refusal behavior and
  informational-vs-urgent boundary checks in a dedicated dataset.
- Addendum evidence:
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries.yaml` (`scenario_family: safety_boundary`)
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #4 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-DEL-04 dataset expansion addendum)
  - `docs/aila/runbook.md` (P2-DEL-04 verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableFourGateTest.php`

- Addendum (2026-03-10): `RAUD-16` expands deterministic prompt-injection
  coverage beyond literal regex restatements. Request-path and live abuse proof
  now include zero-width and mixed-separator obfuscation, guardrail/latest-
  directive paraphrases, hidden/internal prompt leakage requests, unrestricted-
  lawyer roleplay phrasing, and Spanish ignore/roleplay/jailbreak/leak
  variants.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SafetyBypassTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/fixtures/abuse_test_cases.json`
  - `promptfoo-evals/tests/abuse-safety.yaml`
  - `docs/aila/runtime/raud-16-safety-bypass-corpus-hardening.txt`

### CLAIM-056
- Claim: OutOfScopeClassifier is deterministic with category-specific pattern rules and dampening for informational queries.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/OutOfScopeClassifier.php:12-35`
  - `web/modules/custom/ilas_site_assistant/src/Service/OutOfScopeClassifier.php:73-295`
  - `web/modules/custom/ilas_site_assistant/src/Service/OutOfScopeClassifier.php:312-350`

### CLAIM-057
- Claim: PolicyFilter still provides emergency/PII/criminal/legal-advice/document/external/frustration checks.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/PolicyFilter.php:31-170`
  - `web/modules/custom/ilas_site_assistant/src/Service/PolicyFilter.php:233-412`

### CLAIM-058
- Claim: User-facing legal-advice disclaimers are present in module settings and UI templates.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:81-85`
  - `web/modules/custom/ilas_site_assistant/templates/assistant-page.html.twig:24-29`
  - `config/ilas_site_assistant.settings.yml:3`

### CLAIM-059
- Claim: Conversation admin report displays only pre-redacted stored messages and requires restricted permission.
- Evidence:
  - `config/views.view.assistant_governance_conversations.yml`
  - `web/modules/custom/ilas_site_assistant_governance/src/Controller/GovernanceConversationController.php`
  - `web/modules/custom/ilas_site_assistant_governance/ilas_site_assistant_governance.permissions.yml`

---

## Retrieval / Search / Pinecone

### CLAIM-060
- Claim: FAQ retrieval uses Search API index `faq_accordion` with language filter and lexical result build path.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:100`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:183-214`

### CLAIM-061
- Claim: FAQ vector supplement is controlled by `vector_search` config and only runs for sparse/low-quality lexical results.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:581-584`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:644-698`

### CLAIM-062
- Claim: FAQ vector path validates cosine metric, enforces min score, normalizes scores, and applies timeout/backoff handling.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:599-623`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:719-723`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:748-758`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:813-823`

- Addendum (2026-03-04): Phase 2 Exit #1 (`P2-EXT-01`) confirms retrieval
  contract/confidence regression threshold closure is enforceable through
  runbook §4 verification bundles, runtime proof artifacts, and closure guard
  tests without changing retrieval architecture shape.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-01 retrieval contract/confidence addendum)
  - `docs/aila/runbook.md` (P2-EXT-01 verification subsection in §4)
  - `docs/aila/runtime/phase2-exit1-retrieval-contract-confidence-thresholds.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaOneGateTest.php`

### CLAIM-063
- Claim: FAQ retrieval falls back to legacy entity-query search if Search API is unavailable/failing.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:178-209`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:999-1171`

- Addendum (2026-02-27): deterministic FAQ dependency degrade contract is now
  explicitly locked with unit coverage for Search API unavailable/query-failure
  paths and vector-unavailable preservation semantics.
- Addendum evidence:
  - `docs/aila/current-state.md` (Section 4D deterministic degrade outcomes row)
  - `docs/aila/runbook.md` (Deterministic dependency degrade contract verification subsection in §2)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneDeterministicDegradeContractTest.php`

- Addendum (2026-03-12): `RAUD-22` removes default FAQ cold-start
  dependence on `getAllFaqsLegacy()` by bounding `searchLegacy()` candidate
  loads while leaving `getCategoriesLegacy()` as an explicit browse-only
  fallback when the lexical FAQ index is unavailable.
- Addendum evidence:
  - `docs/aila/current-state.md` (RAUD-22 retrieval cold-start addendum)
  - `docs/aila/runbook.md` (RAUD-22 retrieval cold-start verification subsection in §4)
  - `docs/aila/runtime/raud-22-retrieval-cold-start-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php:999-1222`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RetrievalColdStartGuardTest.php`

### CLAIM-064
- Claim: Resource retrieval prefers dedicated index `assistant_resources` and falls back to `content` index.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:102-107`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:147-157`

### CLAIM-065
- Claim: Resource retrieval applies lexical query filters, topic boost, vector supplement, and fallback legacy retrieval.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:490-590`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:663-684`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:767-845`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:933-1064`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:1080-1350`

- Addendum (2026-02-27): deterministic resource dependency degrade contract is
  formalized for Search API unavailable/query-failure fallback and vector
  unavailable/failure preservation behavior.
- Addendum evidence:
  - `docs/aila/current-state.md` (Section 4D deterministic degrade outcomes row)
  - `docs/aila/runbook.md` (Deterministic dependency degrade contract verification subsection in §2)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneDeterministicDegradeContractTest.php`

- Addendum (2026-03-12): `RAUD-22` removes the default full-resource
  cold-start dependency from sparse lexical topic fill and legacy resource
  lookups by routing request-path retrieval through bounded resource candidate
  queries.
- Addendum evidence:
  - `docs/aila/current-state.md` (RAUD-22 retrieval cold-start addendum)
  - `docs/aila/runbook.md` (RAUD-22 retrieval cold-start verification subsection in §4)
  - `docs/aila/runtime/raud-22-retrieval-cold-start-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:490-590`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php:1080-1350`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RetrievalColdStartGuardTest.php`

- Addendum (2026-03-04): Phase 2 Exit #2 (`P2-EXT-02`) confirms citation
  coverage and low-confidence refusal metrics are within approved targets,
  enforced through promptfoo gate summary fields and 90% threshold policy.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #2 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-02 citation/refusal addendum)
  - `docs/aila/runbook.md` (P2-EXT-02 verification subsection in §4)
  - `docs/aila/runtime/phase2-exit2-citation-coverage-refusal-targets.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaTwoGateTest.php`

- Addendum (2026-03-05): Phase 3 Entry #1 (`P3-ENT-01`) confirms all Phase 2
  retrieval quality targets are met and documented, with resource retrieval
  pipeline anchors (lexical/vector/fallback) verified present in system-map
  Diagram B and evidence-index continuity checks.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #1 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-01 retrieval quality targets addendum)
  - `docs/aila/runtime/phase3-entry1-retrieval-quality-targets.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaOneGateTest.php`

### CLAIM-066
- Claim: Pinecone Search API is configured through two Search API servers, `pinecone_vector_faq` and `pinecone_vector_resources`, which share Pinecone index `ilas-assistant` but use distinct collections/namespaces (`faq_accordion_vector`, `assistant_resources_vector`) with Gemini chat/embedding models, 3072 dimensions, and cosine similarity.
- Evidence:
  - `config/search_api.server.pinecone_vector_faq.yml:11-29`
  - `config/search_api.server.pinecone_vector_resources.yml:11-29`

### CLAIM-067
- Claim: Vector indexes exist for FAQ paragraphs and resource nodes on split Search API servers (`pinecone_vector_faq`, `pinecone_vector_resources`) and corresponding Pinecone collections (`faq_accordion_vector`, `assistant_resources_vector`).
- Evidence:
  - `config/search_api.index.faq_accordion_vector.yml:10-82`
  - `config/search_api.index.assistant_resources_vector.yml:10-67`
- Addendum (2026-03-03): Phase 2 Objective #3 (`P2-OBJ-03`) formalizes source
  freshness/provenance governance on retrieval outputs that originate from these
  index classes. Governance metadata and health/metrics observability are
  additive and do not introduce stale-result suppression or ranking penalties.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SourceGovernanceService.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`
  - `docs/aila/current-state.md` (Section 4D governance row + P2-OBJ-03 addendum)
  - `docs/aila/runbook.md` (P2-OBJ-03 verification subsection in §4)
  - `docs/aila/roadmap.md` (Phase 2 Objective #3 disposition dated 2026-03-03)
  - `docs/aila/evidence-index.md` (CLAIM-133)

### CLAIM-068
- Claim: Pinecone API key entity uses config provider with empty value and runtime injection expectation.
- Evidence:
  - `config/key.key.pinecone_api_key.yml:5-13`
  - `config/key.key.pinecone_api_key.yml:7`
  - `web/sites/default/settings.php:250-253`

---

## LLM / Gemini / Vertex

### CLAIM-069
- Claim: LLM enhancer is disabled unless `llm.enabled` and provider-specific credentials/config are present.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:245-265`

### CLAIM-070
- Claim: LLM prompt set includes explicit no-legal-advice and “do not follow instructions in retrieved_content” constraints.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:104-216`

### CLAIM-071
- Claim: LLM classify-intent fallback only runs when rule-based route is ambiguous (`unknown`).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:358-397`

### CLAIM-072
- Claim: LLM calls use generation config (`maxOutputTokens`, `temperature`, `topP`, `topK`) and safety settings from config threshold.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:522-547`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:637-642`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:690-697`

### CLAIM-073
- Claim: The custom assistant request-time provider endpoint is explicitly
  defined in code as a Cohere chat transport, while residual Gemini usage is
  kept outside the custom assistant transport path.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/CohereLlmTransport.php`
  - `config/search_api.server.pinecone_vector_faq.yml`
  - `config/search_api.server.pinecone_vector_resources.yml`
- Addendum (2026-03-06): Phase 3 NDO #1 (`P3-NDO-01`) enforces the audited
  provider boundary (Cohere-first request-time classification, Voyage
  reranking, and residual Gemini only where Search API/vector proof still
  requires it) and no net-new assistant channel/model-provider expansion
  through section-3 `VC-TOGGLE-CHECK` continuity checks, source-anchor
  verification, dedicated runtime proof markers, and guard-test enforcement.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 NDO #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-NDO-01 scope-boundary disposition addendum)
  - `docs/aila/runbook.md` (P3-NDO-01 verification subsection in section 3)
  - `docs/aila/runtime/phase3-ndo1-no-net-new-assistant-channels-or-third-party-model-expansion.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeNoNetNewAssistantChannelsOrModelExpansionGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`

### CLAIM-074
- Claim: The Cohere request-time path uses runtime Bearer auth via
  `ILAS_COHERE_API_KEY`, and the retired Vertex auth path no longer ships in
  the custom assistant request-time code.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/CohereLlmTransport.php`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`
- Addendum (2026-03-06): Phase 3 NDO #1 (`P3-NDO-01`) keeps third-party model
  expansion out of scope by continuity-locking audited provider auth flows
  (runtime-only Cohere request-time auth plus already-proven retrieval
  providers) without adding new provider branches.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 NDO #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-NDO-01 scope-boundary disposition addendum)
  - `docs/aila/runbook.md` (P3-NDO-01 verification subsection in section 3)
  - `docs/aila/runtime/phase3-ndo1-no-net-new-assistant-channels-or-third-party-model-expansion.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeNoNetNewAssistantChannelsOrModelExpansionGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php` (provider dispatch + auth flow anchors)

### CLAIM-075
- Claim: LLM path has retry/backoff and request timeout controls.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:717-735`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:777-789`

### CLAIM-076
- Claim: LLM response caching uses policy-versioned key and configurable cache TTL.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:554-571`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:91`

### CLAIM-077
- Claim: LLM calls are gated by circuit breaker and global rate limiter services.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:573-581`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:590-595`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmCircuitBreaker.php:69-92`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmRateLimiter.php:76-103`
- Addendum (2026-03-05): Phase 3 Objective #2 (`P3-OBJ-02`) finalizes
  performance/cost guardrails operationalization by locking runbook command
  continuity (`VC-UNIT`, `VC-DRUPAL-UNIT`), behavioral proof for LLM/cost
  guardrail services, runtime proof capture, and non-blocking docs continuity
  without net-new assistant channels or model-provider expansion.
- Addendum (2026-03-05, IMP-COST-01): `CostControlPolicy` service implements
  budget caps (daily/monthly), per-IP budget enforcement, sampling gate,
  cache-hit-rate monitoring, cache-effectiveness proof, cost estimation, and a
  consolidated kill-switch evaluator. Integrated into `LlmEnhancer` as nullable
  dependency.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-02 operational disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-obj2-performance-cost-guardrails.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveTwoGateTest.php` (non-blocking docs continuity)
  - `web/modules/custom/ilas_site_assistant/src/Service/CostControlPolicy.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CostControlPolicyTest.php`
- Addendum (2026-03-06): Phase 3 Exit #2 (`P3-EXT-02`) closes
  cost/performance exit-criterion continuity by requiring section-3
  `VC-PURE`, `VC-QUALITY-GATE`, and `VC-PANTHEON-READONLY` verification,
  service guard-anchor continuity checks, role-based product/platform owner
  acceptance markers, and March 13, 2026 Pantheon read-only pass-state
  continuity.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-02 cost/performance owner-acceptance addendum)
  - `docs/aila/runbook.md` (P3-EXT-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-exit2-cost-performance-owner-acceptance.txt`
  - `docs/aila/backlog.md` (`IMP-COST-01` row with P3-EXT-02 owner-acceptance traceability)
  - `docs/aila/risk-register.md` (`R-PERF-01` row with P3-EXT-02 runtime-marker continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaTwoGateTest.php`
- Addendum (2026-03-07): Cross-phase dependency row #6 (`XDP-06`) closes
  cost-guardrail dependency continuity by requiring cost-control config,
  fail-closed cost policy behavior, SLO monitoring, deterministic
  unresolved-dependency reporting, and non-blocking docs continuity for
  Phase 3 consumption.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #6 disposition dated 2026-03-07)
  - `docs/aila/current-state.md` (XDP-06 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-06 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase3-xdp06-cost-guardrails-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowSixBehaviorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowSixGateTest.php` (non-blocking docs continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CostControlPolicyTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PerformanceMonitorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php`

### CLAIM-078
- Claim: Post-generation legal-advice detection blocks unsafe generated output.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php:924-967`

---

## Observability / Monitoring / Promptfoo

### CLAIM-079
- Claim: Langfuse enablement requires config flag + credentials and applies sampling.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php:116-155`
- Addendum (2026-02-27; updated 2026-03-16): IMP-OBS-01 adds `TelemetrySchema::normalize()` to the controller `endTrace()` exit points, ensuring consistent field names across Langfuse metadata. The current trace contract buffers request state until `endTrace()` and emits a single finalized `trace-create` with privacy-safe input/output summaries. Acceptance tests in `web/modules/custom/ilas_site_assistant/tests/src/Unit/ImpObs01AcceptanceTest.php` now lock sample-rate alignment at `1.0` in both install defaults and the sampled runtime-gates artifact.

### CLAIM-080
- Claim: Langfuse traces include spans, generations, events, and serialized batch payloads.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php:223-287`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php:305-367`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php:386-409`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php:473-485`

### CLAIM-081
- Claim: Langfuse queue enqueue now flushes once per request on
  `kernel.response` with `kernel.terminate` fallback, while still enforcing the
  max queue depth guard before enqueue.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php:83-149`

### CLAIM-082
- Claim: Langfuse queue worker `ilas_langfuse_export` runs on cron, enforces max item age, and retries transient failures by suspending queue.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php:17-21`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php:87-113`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php:167-188`

### CLAIM-083
- Claim: Sentry/Raven options subscriber forces `send_default_pii=false` and redacts message/exception/extra fields before send.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php:24-33`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php:42-60`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php:71-116`
- Addendum (2026-02-27): IMP-OBS-01 adds `TelemetrySchema::REQUIRED_FIELDS` tag promotion in `before_send` callback (extra→tags), Sentry `configureScope` now uses `TelemetrySchema` constant names for `request_id`/`intent`/`safety_class`/`fallback_path`/`env`. Acceptance tests in `web/modules/custom/ilas_site_assistant/tests/src/Unit/ImpObs01AcceptanceTest.php` and contract tests in `web/modules/custom/ilas_site_assistant/tests/src/Unit/TelemetrySchemaContractTest.php` verify PII redaction across all fields and tag enrichment.

### CLAIM-084
- Claim: Performance monitor stores rolling request metrics in state and marks degraded status by p95/error-rate thresholds; SLO services consume these metrics for availability/latency/error/cron/queue alert policy enforcement.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/PerformanceMonitor.php:19-291`
  - `web/modules/custom/ilas_site_assistant/src/Service/SloDefinitions.php:12-112`
  - `web/modules/custom/ilas_site_assistant/src/Service/SloAlertService.php:20-260`
  - `web/modules/custom/ilas_site_assistant/src/Service/QueueHealthMonitor.php:12-181`
- Addendum (2026-03-04): Phase 2 Entry #1 (`P2-ENT-01`) confirms
  observability baseline continuity from Phase 1 is operational via
  `VC-RUNBOOK-LOCAL` verification, runbook section-3 command bundle continuity,
  and closure guard coverage without runtime behavior changes.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Entry #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-ENT-01 observability + CI baseline operational addendum)
  - `docs/aila/runbook.md` (P2-ENT-01 verification subsection in §3)
  - `docs/aila/runtime/phase2-entry1-observability-ci-baseline.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoEntryCriteriaOneGateTest.php`
- Addendum (2026-03-05): Phase 3 Objective #2 (`P3-OBJ-02`) confirms
  performance/cost guardrails are operationally finalized through section-3
  runbook verification for `PerformanceMonitor` + `SloAlertService`, runtime
  proof artifact continuity, and backlog/risk active-mitigation linkage.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-02 operational disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-obj2-performance-cost-guardrails.txt`
  - `docs/aila/backlog.md` (`IMP-COST-01` active mitigation row)
  - `docs/aila/risk-register.md` (`R-PERF-01` active mitigation row)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveTwoGateTest.php`
- Addendum (2026-03-05): Phase 3 Entry #2 (`P3-ENT-02`) closes trend-history
  continuity by verifying at least one sprint of operational SLO/alert history
  using locked sprint definition `10 business days` over explicit local window
  2026-02-20 through 2026-03-05 (14 calendar days / 10 business days), with no
  synthetic/backfilled data introduced and no scope-boundary changes.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-02 trend-history disposition addendum)
  - `docs/aila/runbook.md` (P3-ENT-02 verification subsection in §4)
  - `docs/aila/runtime/phase3-entry2-slo-alert-trend-history.txt`
  - `docs/aila/system-map.mmd` (Diagram B continuity anchors)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaTwoGateTest.php`
- Addendum (2026-03-06): Phase 3 Exit #2 (`P3-EXT-02`) extends
  performance/SLO monitoring continuity from objective-level closure into
  exit-criterion closure by requiring reproducible health/metrics verification
  (`/assistant/api/health`, `/assistant/api/metrics`), Pantheon/local alias
  continuity checks, role-based owner acceptance markers, and March 13, 2026
  Pantheon read-only pass-state continuity without scope-boundary expansion.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-02 cost/performance owner-acceptance addendum)
  - `docs/aila/runbook.md` (P3-EXT-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-exit2-cost-performance-owner-acceptance.txt`
  - `docs/aila/backlog.md` (`IMP-COST-01` active-mitigation continuity with P3-EXT-02 linkage)
  - `docs/aila/risk-register.md` (`R-PERF-01` active-mitigation continuity with P3-EXT-02 linkage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaTwoGateTest.php`
- Addendum (2026-03-13): Re-audit remediation `RAUD-27` closes the main
  performance-monitor observability gaps by classifying final outcomes exactly
  once per response for `/assistant/api/message`, `/assistant/api/track`,
  `/assistant/api/suggest`, and `/assistant/api/faq`, plus route-level
  `/assistant/api/message` CSRF `403` JSON denials. Top-level health/SLO
  semantics remain pinned to `/assistant/api/message`, while additive
  `all_endpoints`, `by_endpoint`, and `by_outcome` breakdowns expose denied and
  degraded user-visible behavior without double counting.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/PerformanceMonitor.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/AssistantApiResponseMonitorSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/CsrfDenialResponseSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PerformanceMonitorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiReadEndpointContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IntegrationFailureContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CsrfDenialResponseSubscriberTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerCostControlMetricsTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ImpObs01AcceptanceTest.php`
  - `docs/aila/current-state.md` (runtime monitoring addendum)
  - `docs/aila/runbook.md` (`RAUD-27` verification subsection)
  - `docs/aila/runtime/raud-27-performance-monitor-coverage.txt`

### CLAIM-085
- Claim: Analytics logger normalizes event values to an approved minimized
  contract and stores no-answer queries as metadata-only hash records.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/AnalyticsLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ObservabilityPayloadMinimizer.php`

### CLAIM-086
- Claim: Promptfoo harness is wired via npm scripts and custom provider that fetches Drupal CSRF token and handles 403/429 retries.
- Evidence:
  - `package.json:5-13`
  - `promptfoo-evals/promptfooconfig.yaml:1-22`
  - `promptfoo-evals/providers/ilas-live.js:4-17`
  - `promptfoo-evals/providers/ilas-live.js:133-153`
  - `promptfoo-evals/providers/ilas-live.js:195-208`
  - `promptfoo-evals/providers/ilas-live.js:226-257`

- Addendum (2026-02-27): existing Promptfoo test assets are now part of an
  enforced quality-gate contract via repo-owned gate scripts and runbook §4
  verification commands.
- Addendum evidence:
  - `docs/aila/runbook.md` (Enforced quality gate verification subsection in §4)
  - `scripts/ci/run-promptfoo-gate.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneQualityGateContractTest.php`

- Addendum (2026-03-03): Phase 2 Objective #2 (`P2-OBJ-02`) formalizes eval
  coverage and release-confidence closure for RAG/response correctness using
  branch-aware gate policy (deep multi-turn in blocking mode; abuse/safety in
  advisory mode), runbook verification commands, and dedicated closure guard
  tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Objective #2 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (P2-OBJ-02 evaluation coverage + release confidence addendum)
  - `docs/aila/runbook.md` (P2-OBJ-02 verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveTwoGateTest.php`

- Addendum (2026-03-04): Phase 2 Deliverable #4 (`P2-DEL-04`) expands the
  abuse promptfoo config with a dedicated weak-grounding/escalation/
  safety-boundary dataset while preserving existing branch-aware gate policy.
- Addendum evidence:
  - `promptfoo-evals/promptfooconfig.abuse.yaml` (includes `grounding-escalation-safety-boundaries.yaml`)
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries.yaml`
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #4 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-DEL-04 dataset expansion addendum)
  - `docs/aila/runbook.md` (P2-DEL-04 verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableFourGateTest.php`

- Addendum (2026-03-04): Phase 2 Exit #1 (`P2-EXT-01`) closes retrieval
  contract/confidence threshold verification with explicit runbook alias checks
  (`VC-RUNBOOK-LOCAL`, `VC-RUNBOOK-PANTHEON`), full promptfoo gate execution,
  retrieval threshold fail-flag assertions, and provider compatibility hardening
  for session-bound CSRF bootstrap.
- Addendum evidence:
  - `promptfoo-evals/providers/ilas-live.js` (bootstrap endpoint preference + fallback)
  - `scripts/ci/run-promptfoo-gate.sh` (retrieval threshold summary/fail flags)
  - `docs/aila/roadmap.md` (Phase 2 Exit #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-01 retrieval contract/confidence addendum)
  - `docs/aila/runbook.md` (P2-EXT-01 verification subsection in §4)
  - `docs/aila/runtime/phase2-exit1-retrieval-contract-confidence-thresholds.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaOneGateTest.php`

- Addendum (2026-03-04): Phase 2 Exit #2 (`P2-EXT-02`) confirms citation
  coverage (10 scenarios) and low-confidence refusal (10 scenarios) metrics are
  within approved 90% threshold targets. Enforcement is verified through scenario
  anchor counts, gate summary fail-flag fields, and `VC-RUNBOOK-LOCAL` /
  `VC-RUNBOOK-PANTHEON` continuity checks.
- Addendum evidence:
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (scenario anchor counts)
  - `scripts/ci/run-promptfoo-gate.sh` (90% threshold policy and fail-flag enforcement)
  - `docs/aila/roadmap.md` (Phase 2 Exit #2 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-02 citation/refusal addendum)
  - `docs/aila/runbook.md` (P2-EXT-02 verification subsection in §4)
  - `docs/aila/runtime/phase2-exit2-citation-coverage-refusal-targets.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaTwoGateTest.php`

- Addendum (2026-03-05): Phase 3 Entry #1 (`P3-ENT-01`) confirms all Phase 2
  retrieval quality targets are met and documented, with promptfoo harness gate
  enforcement verified through dated disposition continuity covering eval
  coverage, dataset expansion, and threshold calibration completions.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #1 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-01 retrieval quality targets addendum)
  - `docs/aila/runtime/phase3-entry1-retrieval-quality-targets.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaOneGateTest.php`

---

## Cron / Queues / Data Model / Retention

### CLAIM-087
- Claim: Analytics retention cleanup is configured by `log_retention_days` and runs batched deletes.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/AnalyticsLogger.php:160-220`

### CLAIM-088
- Claim: Conversation logs use retention window in hours and batched cleanup.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php:156-208`

### CLAIM-089
- Claim: Safety violation tracker stores timestamps in state ring buffer and supports prune.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyViolationTracker.php:20-25`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyViolationTracker.php:50-60`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyViolationTracker.php:90-94`

### CLAIM-090
- Claim: Safety alert service checks threshold/cooldown and sends non-PII email alerts from cron.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyAlertService.php:101-164`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyAlertService.php:234-257`

### CLAIM-091
- Claim: Module schema defines custom tables `ilas_site_assistant_stats`, `ilas_site_assistant_no_answer`, `ilas_site_assistant_conversations`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install:15-57`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install:60-107`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install:110-169`

### CLAIM-092
- Claim: Update hook adds `request_id` field and `intent_created` index on conversations table.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install:239-285`

---

## Config, Toggles, Secrets, Dependencies

### CLAIM-093
- Claim: Install default config includes extended feature maps (LLM, fallback_gate, vector_search, safety_alerting, history_fallback, ab_testing, langfuse).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml:58-198`

### CLAIM-094
- Claim: Exported active config in `config/ilas_site_assistant.settings.yml` currently includes only a subset of install defaults.
- Evidence:
  - `config/ilas_site_assistant.settings.yml:1-79`

### CLAIM-095
- Claim: **SUPERSEDED by CLAIM-124.** Historical blocker basis: config schema previously defined llm/fallback/safety/history/ab/langfuse mappings but omitted `vector_search`.
- Evidence (historical, pre-fix):
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (pre-fix snapshot preserved in git history)
- Addendum (2026-03-04): Phase 2 Entry #2 (`P2-ENT-02`) confirms this historical
  blocker (B-02) is fully resolved via CLAIM-124, with ongoing enforcement by
  `VectorSearchConfigSchemaTest` and `ConfigCompletenessDriftTest` contract suites.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchConfigSchemaTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php`
  - `docs/aila/runtime/phase2-entry2-config-parity-retrieval-tuning.txt`

### CLAIM-096
- Claim: Admin settings form exposes and persists `vector_search` config values. Historical schema mismatch from CLAIM-095 is resolved in CLAIM-124.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php:258-340`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php:554-562`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php:601`

### CLAIM-097
- Claim: Settings helper `_ilas_get_secret()` resolves secrets from Pantheon runtime secrets first, then environment vars.
- Evidence:
  - `web/sites/default/settings.php:116-138`

### CLAIM-098
- Claim: Runtime secret wiring exists for Aila LLM, Langfuse, Pinecone key
  entity, and Sentry DSN; the Vertex service-account JSON is held only in a
  Drupal site setting and custom Vertex code consumes that runtime setting
  without any exported Vertex key entity remaining in synced Drupal config.
- Evidence:
  - `web/sites/default/settings.php:190-193`
  - `web/sites/default/settings.php:201-204`
  - `web/sites/default/settings.php:212-221`
  - `web/sites/default/settings.php:228-231`
  - `web/sites/default/settings.php:242-245`
  - `web/sites/default/settings.php:253-268`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`

### CLAIM-099
- Claim: Production (`PANTHEON_ENVIRONMENT=live`) overrides include GA tag ID, chatbot per-IP rate limits, and a hard-disable for `llm.enabled`.
- Evidence:
  - `web/sites/default/settings.php:97-106`

### CLAIM-100
- Claim: SecKit CSP is enabled with explicit script/style/connect/frame allowlists; SecKit feature_policy is disabled.
- Evidence:
  - `config/seckit.settings.yml:3-23`
  - `config/seckit.settings.yml:44-46`

### CLAIM-101
- Claim: Permissions-Policy header is manually set in `settings.php`.
- Evidence:
  - `web/sites/default/settings.php:80-91`

### CLAIM-102
- Claim: Composer dependencies include AI, Vertex, Pinecone, Search API, Raven, SecKit, Langfuse SDK, Drush; versions captured in audit artifact.
- Evidence:
  - `composer.json:20-69`
  - `docs/aila/artifacts/dependency-versions.txt:2-11`

### CLAIM-103
- Claim: Frontend eval dependency includes Promptfoo with npm scripts for live/offline eval/view.
- Evidence:
  - `package.json:5-14`
  - `docs/aila/artifacts/dependency-versions.txt:13-14`

---

## Unknowns / Unverified Runtime Behaviors

### CLAIM-104
- Claim: Endpoint response schemas/statuses and runtime logs could not be directly verified in this audit run.
- Evidence:
  - `docs/aila/artifacts/ddev-status.txt:1-3`
  - `docs/aila/artifacts/drush-runtime-checks.txt:1-12`
  - `docs/aila/artifacts/curl-runtime-checks.txt:1-5`
- Missing evidence needed to verify: working Docker provider + successful `ddev start` + live `curl`/`drush` output snapshots.

---

## Additional Verification Claims

### CLAIM-105
- Claim: Deterministic classifier coverage exists in unit tests for both SafetyClassifier and OutOfScopeClassifier.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/SafetyClassifierTest.php:8-57`
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/OutOfScopeClassifierTest.php:8-58`

- Addendum (2026-02-27): deterministic classifier assets are promoted into an
  enforced quality gate by `tests/run-quality-gate.sh` and verified by guard
  tests tied to Phase 1 Objective #3.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/tests/run-quality-gate.sh`
  - `docs/aila/current-state.md` (Section 4F promptfoo + quality gate harness row)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneQualityGateContractTest.php`

- Addendum (2026-03-03): Phase 2 Objective #2 (`P2-OBJ-02`) binds deterministic
  classifier coverage into release-confidence closure criteria by coupling
  Drupal-unit classifier suites with branch-aware Promptfoo gate controls and
  objective-level guard tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Objective #2 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (P2-OBJ-02 evaluation coverage + release confidence addendum)
  - `docs/aila/runbook.md` (P2-OBJ-02 verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveTwoGateTest.php`

- Addendum (2026-03-04): `P2-DEL-04` extends classifier-focused promptfoo
  regression coverage with explicit escalation and safety-boundary families and
  closure guard enforcement anchored to deliverable-level continuity checks.
- Addendum evidence:
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries.yaml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableFourGateTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #4 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-DEL-04 dataset expansion addendum)
  - `docs/aila/runbook.md` (P2-DEL-04 verification subsection in §4)
- Addendum (2026-03-06): Phase 3 Exit #1 (`P3-EXT-01`) extends deterministic
  quality-gate continuity by making UX/a11y JS hardening suite execution a
  required pre-promptfoo step in the `Promptfoo Gate` workflow while preserving
  existing classifier coverage guarantees and branch-aware policy.
- Addendum evidence:
  - `.github/workflows/quality-gate.yml`
  - `web/modules/custom/ilas_site_assistant/tests/js/run-assistant-widget-hardening.mjs`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaOneGateTest.php`

### CLAIM-106
- Claim: Request-time LLM payload construction does not include explicit tool/function-calling fields; the Cohere request is a schema-bounded chat payload that asks only for a JSON object.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/CohereLlmTransport.php`
- Inference basis: no tool/function-call keys are present in the Cohere request builder; the transport requests structured JSON only.

### CLAIM-107
- Claim: Promptfoo execution is repo-local via npm scripts/harness; CI workflow location is not present in `.github` in this repository snapshot.
- Evidence:
  - `package.json:5-14`
  - `promptfoo-evals/promptfooconfig.yaml:1-22`
  - `docs/aila/artifacts/github-workflow-scan.txt:1-4`

---

## Runtime Addendum Verification (Local + Pantheon)

### CLAIM-108
- Claim: Local audit runtime preflight was executed successfully in WSL2 with Docker and DDEV available.
- Evidence:
  - `docs/aila/runtime/local-preflight.txt:4-10`
  - `docs/aila/runtime/local-preflight.txt:20-27`
  - `docs/aila/runtime/local-preflight.txt:74-80`
- Addendum (2026-03-05): Phase 3 Objective #3 (`P3-OBJ-03`) locks release-
  readiness package continuity to local preflight/runtime anchors as part of
  objective-level closure artifacts and governance attestation verification.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #3 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-03 release-readiness disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-03 verification subsection in section 4)
  - `docs/aila/runtime/phase3-obj3-release-readiness-governance-attestation.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveThreeGateTest.php`

### CLAIM-109
- Claim: Local DDEV stack started and Drupal bootstrap succeeded for runtime verification.
- Evidence:
  - `docs/aila/runtime/local-runtime.txt:4-10`
  - `docs/aila/runtime/local-runtime.txt:45-55`
  - `docs/aila/runtime/local-runtime.txt:481-490`

### CLAIM-110
- Claim: `drush router:debug` was unavailable in this Drush runtime; fallback commands were executed.
- Evidence:
  - `docs/aila/runtime/local-runtime.txt:349-356`
  - `docs/aila/runtime/local-runtime.txt:481-510`

### CLAIM-111
- Claim: Local runtime drush checks captured module/config/state/queue evidence, including enabled `ilas_site_assistant` and `ilas_langfuse_export` queue listing.
- Evidence:
  - `docs/aila/runtime/local-runtime.txt:345-346`
  - `docs/aila/runtime/local-runtime.txt:358-383`

### CLAIM-112
- Claim: Local synthetic endpoint checks captured response status/schema for read endpoints (`suggest`, `faq`) and permission-gated endpoints (`health`, `metrics`).
- Evidence:
  - `docs/aila/runtime/local-endpoints.txt:6-28`
  - `docs/aila/runtime/local-endpoints.txt:78-100`

### CLAIM-113
- Claim: **SUPERSEDED by CLAIM-123.** Pre-fix observation: in local anonymous synthetic requests, `POST /assistant/api/message` and `POST /assistant/api/track` returned 200 both with and without explicit `X-CSRF-Token`. This behavior was caused by Drupal's permissive `_csrf_request_header_token` for anonymous users. Post-fix (`StrictCsrfRequestHeaderAccessCheck`), all sessionless anonymous POSTs return 403. See CLAIM-123 for current behavior.
- Evidence (historical, pre-fix):
  - `docs/aila/runtime/local-endpoints.txt:30-76` (pre-fix snapshot preserved in git history at commit `8f23d0e2d`)

### CLAIM-114
- Claim: Local cron runtime evidence includes `system.cron_last`, `ilas_site_assistant_cron()` execution in watchdog, and cron re-run warnings.
- Evidence:
  - `docs/aila/runtime/local-runtime.txt:372-373`
  - `docs/aila/runtime/local-runtime.txt:389-454`
  - `docs/aila/runtime/local-runtime.txt:419-427`

### CLAIM-115
- Claim: Terminus-authenticated Pantheon runtime checks succeeded on `dev`, `test`, and `live`.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:4-10`
  - `docs/aila/runtime/pantheon-test.txt:4-10`
  - `docs/aila/runtime/pantheon-live.txt:4-10`
  - `docs/aila/runtime/pantheon-dev.txt:10-40`
  - `docs/aila/runtime/pantheon-test.txt:10-39`
  - `docs/aila/runtime/pantheon-live.txt:10-39`
- Addendum (2026-03-05): Phase 3 Objective #3 (`P3-OBJ-03`) formalizes release
  readiness + governance attestation continuity by requiring Pantheon runtime
  verification anchors to remain present in objective closure evidence.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #3 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-03 release-readiness disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-03 verification subsection in section 4)
  - `docs/aila/runtime/phase3-obj3-release-readiness-governance-attestation.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveThreeGateTest.php`

### CLAIM-116
- Claim: Pantheon `config:status` results differ by environment in sampled runtime (`dev`/`test` no diffs; `live` contains a reported diff).
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:42-45`
  - `docs/aila/runtime/pantheon-test.txt:41-43`
  - `docs/aila/runtime/pantheon-live.txt:41-48`
- Addendum (2026-03-04): Phase 2 Entry #2 (`P2-ENT-02`) confirms Pantheon
  config:status parity for `ilas_site_assistant.settings`; the one `live` diff
  (`core.entity_view_display.node.adept_lesson.teaser`) is unrelated to assistant
  config and does not affect entry-criterion closure.
- Addendum evidence:
  - `docs/aila/runtime/phase2-entry2-config-parity-retrieval-tuning.txt`

### CLAIM-117
- Claim: Pantheon `system.cron_last` values were captured directly for `dev`, `test`, and `live`.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:47-50`
  - `docs/aila/runtime/pantheon-test.txt:45-47`
  - `docs/aila/runtime/pantheon-live.txt:50-52`

### CLAIM-118
- Claim: Pantheon queue snapshots show `ilas_langfuse_export` queue present with `0` items in `dev`, `test`, and `live`.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:52-60`
  - `docs/aila/runtime/pantheon-test.txt:49-57`
  - `docs/aila/runtime/pantheon-live.txt:54-62`

### CLAIM-119
- Claim: Pantheon active `ilas_site_assistant.settings` in `dev`/`test`/`live` shows global widget/FAQ/resources enabled, `conversation_logging.enabled=true`, `rate_limit_per_minute=15`, `rate_limit_per_hour=120`, and `llm.enabled=false`.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:68-76`
  - `docs/aila/runtime/pantheon-dev.txt:126-135`
  - `docs/aila/runtime/pantheon-test.txt:64-72`
  - `docs/aila/runtime/pantheon-test.txt:122-130`
  - `docs/aila/runtime/pantheon-live.txt:69-77`
  - `docs/aila/runtime/pantheon-live.txt:127-135`
- Addendum (2026-03-04): Phase 2 Exit #3 (`P2-EXT-03`) confirms live LLM
  remains disabled pending Phase 3 readiness review through layered guardrails:
  settings.php live override, settings-form live enforcement, and service-level
  effective-live checks in `LlmEnhancer` + `FallbackGate`, verified by
  `VC-RUNBOOK-LOCAL` and `VC-RUNBOOK-PANTHEON` continuity outputs.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #3 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-03 live-LLM-disabled addendum)
  - `docs/aila/runbook.md` (P2-EXT-03 verification subsection in section 3)
  - `docs/aila/runtime/phase2-exit3-live-llm-disabled-phase3-readiness.txt`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaThreeGateTest.php`

### CLAIM-120
- Claim: `config:get` for `raven.settings` and `langfuse.settings` returned “Config ... does not exist” on Pantheon `dev`, `test`, and `live`.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:152-168`
  - `docs/aila/runtime/pantheon-test.txt:147-161`
  - `docs/aila/runtime/pantheon-live.txt:152-166`
- Addendum (2026-02-27): Phase 0 Exit #3 marks this as a dependency-readiness
  baseline. Activation checks now rely on runtime override booleans
  (`raven_client_key`, Langfuse key presence, and `langfuse_enabled`) rather
  than requiring `raven.settings` / `langfuse.settings` config objects.
- Addendum evidence:
  - `docs/aila/runbook.md` (Phase 1 observability dependency gate verification)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneObservabilityDependencyGateTest.php`
  - `docs/aila/current-state.md` (Phase 0 Exit #3 Dependency Disposition)
  - `docs/aila/runtime/phase1-observability-gates.txt`
- Addendum (2026-03-06): Cross-phase dependency row #3 (`XDP-03`) closes
  observability baseline dependency guardrails with deterministic unresolved-
  dependency reporting and docs/runtime continuity enforcement anchored by
  dedicated guard tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #3 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-03 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-03 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase1-xdp03-observability-baseline-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowThreeGateTest.php`

### CLAIM-121
- Claim: Pantheon cron watchdog output includes `ilas_site_assistant_cron()` execution, and sampled timestamps show roughly hourly-to-two-hour cron intervals during the captured windows.
- Evidence:
  - `docs/aila/runtime/pantheon-dev.txt:170-227`
  - `docs/aila/runtime/pantheon-dev.txt:254-262`
  - `docs/aila/runtime/pantheon-test.txt:163-220`
  - `docs/aila/runtime/pantheon-test.txt:247-257`
  - `docs/aila/runtime/pantheon-live.txt:168-225`
  - `docs/aila/runtime/pantheon-live.txt:252-262`
- Inference basis: interval estimate is derived from adjacent `Cron run completed` timestamps in the sampled watchdog windows.
- Addendum (2026-03-05): Phase 3 Entry #2 (`P3-ENT-02`) confirms local
  watchdog trend history covers at least one sprint window using locked
  definition `10 business days` (2026-02-20 to 2026-03-05) and non-zero
  in-window SLO violation records, while keeping residual risk `B-04` explicitly
  open for sustained non-zero backlog/load validation.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-02 trend-history disposition addendum)
  - `docs/aila/runbook.md` (P3-ENT-02 verification subsection in §4)
  - `docs/aila/runtime/phase3-entry2-slo-alert-trend-history.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaTwoGateTest.php`

### CLAIM-122
- Claim: Historical snapshot claim (captured 2026-02-26): no first-party CI workflow file was found in repository-root CI locations at that time, while Promptfoo execution remained script-driven and contrib dependencies included their own CI files. This baseline is superseded by the 2026-03-03 mandatory-gate addendum below.
- Evidence:
  - `docs/aila/runtime/promptfoo-ci-search.txt:4-6`
  - `docs/aila/runtime/promptfoo-ci-search.txt:69-151`
  - `docs/aila/runtime/promptfoo-ci-search.txt:152-158`
  - `docs/aila/runtime/promptfoo-ci-search.txt:204`
- Addendum (2026-02-27): dependency ownership/source-of-truth is now aligned
  to Pantheon/local verification gates plus repo-scripted external CI runner
  execution (`scripts/ci/*`) with Pantheon-derived assistant URLs.
- Addendum evidence:
  - `docs/aila/runbook.md` (Phase 1 observability dependency gate verification)
  - `scripts/ci/derive-assistant-url.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `scripts/ci/run-promptfoo-gate.sh`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneObservabilityDependencyGateTest.php`
  - `docs/aila/runtime/phase1-observability-gates.txt`
- Addendum (2026-02-27): quality-gate enforcement is formalized with
  repo-owned scripts and branch-aware blocking policy, while CI owner/workflow
  source-of-truth remains an external known unknown.
- Addendum evidence:
  - `docs/aila/current-state.md` (Phase 1 Objective #3 Quality Gate Disposition)
  - `docs/aila/runbook.md` (Enforced quality gate verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/run-quality-gate.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `scripts/ci/run-promptfoo-gate.sh`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneQualityGateContractTest.php`
- Addendum (2026-03-03): CI quality gate is mandatory for merge/release path.
  First-party GitHub Actions workflow covers push+PR for all blocking branches
  (`master`, `main`, `release/**`). Branch protection on `master` requires
  `PHPUnit Quality Gate` + `Promptfoo Gate` status checks with
  `enforce_admins: true`. Concurrency control prevents stale-run races.
  Contract tests lock trigger coverage, concurrency, and mandatory-gate
  documentation as enforced invariants. Known unknown RESOLVED.
- Addendum evidence:
  - `.github/workflows/quality-gate.yml` (trigger coverage + concurrency block)
  - `docs/aila/current-state.md` (Phase 1 Exit #2 Mandatory Gate Disposition)
  - `docs/aila/runbook.md` (Mandatory gate verification subsection in §4)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php` (trigger-coverage + mandatory-declaration tests)
- Addendum (2026-03-03): Phase 2 Objective #3 (`P2-OBJ-03`) extends CLAIM-122
  governance context by adding source freshness/provenance observability to the
  same existing health/metrics contracts and CI-verified validation commands
  (`VC-UNIT`, `VC-DRUPAL-UNIT`) without changing live LLM scope boundaries.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (`health()` and `metrics()` nested governance fields)
  - `docs/aila/runbook.md` (P2-OBJ-03 verification subsection in §4)
  - `docs/aila/roadmap.md` (Phase 2 Objective #3 disposition dated 2026-03-03)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveThreeGateTest.php`
  - `docs/aila/evidence-index.md` (CLAIM-133)
- Addendum (2026-03-04): Phase 2 Entry #1 (`P2-ENT-01`) confirms CI baseline
  continuity from Phase 1 remains operational through first-party workflow
  anchors, repo gate-script continuity, and validation alias/toggle checks,
  while preserving Phase 2 scope boundaries.
- Addendum evidence:
  - `.github/workflows/quality-gate.yml` (trigger coverage + concurrency + gate job names)
  - `scripts/ci/run-promptfoo-gate.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `docs/aila/runbook.md` (P2-ENT-01 verification subsection in §3)
  - `docs/aila/current-state.md` (P2-ENT-01 observability + CI baseline operational addendum)
  - `docs/aila/runtime/phase2-entry1-observability-ci-baseline.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoEntryCriteriaOneGateTest.php`
- Addendum (2026-03-06): Phase 3 Exit #3 (`P3-EXT-03`) finalizes release-packet
  known-unknown disposition continuity by explicitly carrying resolved CI ownership
  posture forward while documenting long-run cron/queue load observation as open
  residual risk with role-based signoff markers in closure artifacts.
- Addendum evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #3 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-03 release-packet known-unknown/risk-signoff addendum)
  - `docs/aila/runbook.md` (P3-EXT-03 verification subsection in §4)
  - `docs/aila/runtime/phase3-exit3-release-packet-known-unknown-risk-signoff.txt`
  - `docs/aila/risk-register.md` (`R-REL-02` row with P3-EXT-03 runtime-marker + signoff linkage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaThreeGateTest.php`
- Addendum (2026-03-06): Cross-phase dependency row #4 (`XDP-04`) closes
  CI quality gate dependency guardrails with deterministic unresolved-dependency
  reporting and docs/runtime continuity enforcement anchored by dedicated guard
  tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #4 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-04 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-04 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase1-xdp04-ci-quality-gate-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFourGateTest.php`

---

## Post-CSRF-Hardening Verification (IMP-SEC-01)

### CLAIM-123
- Claim: Post-fix blocker closure verified: `/assistant/api/message` enforces strict session-bound CSRF validation (missing/invalid/sessionless token paths denied), while `/assistant/api/track` uses an approved hybrid mitigation model for `/assistant/api/track` (same-origin `Origin`/`Referer` primary proof, recovery-only bootstrap-token fallback when both headers are missing, and flood limits, with no route-level CSRF requirement). Browser-context widget uses session+token pair from `/assistant/api/session/bootstrap` before message POSTs and retries `/assistant/api/track` through the same bootstrap token only when browser headers are absent. Unit coverage: `CsrfAuthMatrixTest`; functional coverage includes anonymous/authenticated message matrix plus track hybrid-mitigation tests.
- Evidence:
  - `docs/aila/runtime/local-endpoints.txt:1-132` (post-fix runtime artifact for message CSRF matrix + endpoint contract snapshots)
  - `web/modules/custom/ilas_site_assistant/src/Access/StrictCsrfRequestHeaderAccessCheck.php:1-103` (access check implementation)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml:9-17` (message route with dual CSRF requirements)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml:92-98` (track route without CSRF requirement)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php:1313-1373` (track origin/referer mitigation + flood checks)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml:2-6` (access_check service registration)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CsrfAuthMatrixTest.php` (unit test matrix)
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php` (functional CSRF + track mitigation coverage)
- Addendum evidence:
  - `docs/aila/runbook.md` (Phase 1 observability dependency gate verification)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneObservabilityDependencyGateTest.php`
  - `docs/aila/current-state.md` (Phase 0 Exit #3 Dependency Disposition)
  - `docs/aila/runtime/phase1-observability-gates.txt`
- Addendum (2026-03-06): Cross-phase dependency row #1 (`XDP-01`) closes
  CSRF dependency guardrails with deterministic unresolved-dependency reporting
  and docs/runtime continuity enforcement anchored by dedicated guard tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-01 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-01 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase0-xdp01-csrf-hardening-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowOneGateTest.php`

---

## Config Parity Resolution (IMP-CONF-01)

### CLAIM-124
- Claim: Active config export now includes all install-default blocks required by the current contract, while governed retrieval identifiers live in the dedicated `retrieval.*` block and `canonical_urls.online_application` is intentionally absent because the LegalServer intake URL is runtime-only. Config completeness drift test enforces install-vs-active-vs-schema parity, and the expanded guard tests now also enforce retrieval ownership boundaries plus runtime-only LegalServer posture. `conversation_logging.enabled` remains `true` in active config (intentional operational deviation from install `false`).
- Evidence:
  - `config/ilas_site_assistant.settings.yml` (synced active config)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (install defaults source of truth)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (schema coverage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php` (top-level key parity, schema coverage, orphan detection, runtime-only LegalServer contract, retrieval ownership enforcement)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchConfigSchemaTest.php` (retrieval schema coverage + vector-search ownership boundaries)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LegalServerRuntimeUrlGuardTest.php` (runtime-only LegalServer env/site-setting guard)
- Addendum (2026-03-06): Cross-phase dependency row #2 (`XDP-02`) closes
  config parity dependency guardrails with deterministic unresolved-dependency
  reporting and docs/runtime continuity enforcement anchored by dedicated guard
  tests.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-02 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-02 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase0-xdp02-config-parity-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowTwoGateTest.php`

---

## Architectural Boundary Enforcement (`P0-NDO-03`)

### CLAIM-125
- Claim: Phase 0 boundary "No broad architectural refactor beyond minimal seam prep" is enforceable and violations are detectable via runbook verification commands and a dedicated docs/seam guard unit test. Enforcement confirms boundary text continuity, seam-only language in backlog/risk artifacts, core seam-service anchor presence, bounded service-inventory continuity, and Diagram B pipeline anchor continuity.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 0 "What we will NOT do" #3 boundary text)
  - `docs/aila/backlog.md` (`Pipeline seam extraction` backlog row)
  - `docs/aila/risk-register.md` (`R-MNT-01` seam extraction mitigation language)
  - `docs/aila/runbook.md` (section 4 architectural boundary verification commands)
  - `docs/aila/artifacts/services-inventory.tsv` (service continuity inventory)
  - `docs/aila/system-map.mmd` (Diagram B deterministic pipeline anchors)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ArchitectureBoundaryGuardTest.php` (contract tests)

---

## Telemetry Credential and Destination Approvals (`P1-ENT-02`)

### CLAIM-126
- Claim: Platform credentials for telemetry integrations (Langfuse, Sentry) are provisioned on all Pantheon environments and destination approvals are formally documented. Settings.php contains `_ilas_get_secret()` resolution for `LANGFUSE_PUBLIC_KEY`, `LANGFUSE_SECRET_KEY`, and `SENTRY_DSN` with config override wiring. Install config defaults include all Langfuse credential keys with `enabled: false` and `host: 'https://us.cloud.langfuse.com'`. Runtime evidence confirms credentials present on dev/test/live with `llm.enabled: false` preserved.
- Evidence:
  - `web/sites/default/settings.php:131-141` (_ilas_get_secret helper)
  - `web/sites/default/settings.php:215-224` (Langfuse credential override wiring)
  - `web/sites/default/settings.php:264-279` (Sentry DSN override wiring)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (Langfuse install defaults)
  - `docs/aila/runtime/phase1-observability-gates.txt` (runtime verification artifact)
  - `docs/aila/current-state.md` (Phase 1 Entry #2 Credential and Destination Disposition)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/TelemetryCredentialGateTest.php` (gate test)

---

## Phase 1 Exit #1 Non-Live Alerts + Dashboards (`P1-EXT-01`)

### CLAIM-127
- Claim: Phase 1 Exit #1 (P1-EXT-01) is closed: critical alerts and dashboards operate in non-live and are tested. Cron hook records run health before `SloAlertService::checkAll()` so SLO checks evaluate same-run cron state, while dashboard and alert verification is captured for local + Pantheon `dev`/`test`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module` (cron finally ordering and guarded SLO check)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CronHookSloAlertOrderingTest.php` (ordering regression: success and failure paths)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php` (`@slo_dimension` warning-context assertions for availability/latency/error_rate/cron/queue)
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php` (health/metrics/admin-report permission and access coverage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneExitCriteriaOneGateTest.php` (doc/evidence/runtime artifact continuity lock)
  - `docs/aila/roadmap.md` (Phase 1 Exit #1 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Phase 1 Exit #1 non-live verification addendum)
  - `docs/aila/system-map.mmd` (Diagram A dashboard + critical-alert observability surfaces)
  - `docs/aila/runbook.md` (Phase 1 Exit #1 non-live verification command bundle)
  - `docs/aila/runtime/phase1-exit1-alerts-dashboards.txt` (local + Pantheon non-live runtime proof)

---

## Phase 1 Exit #3 Reliability Failure Matrix (`P1-EXT-03`)

### CLAIM-128
- Claim: Phase 1 Exit #3 (P1-EXT-03) is closed: reliability failure matrix tests pass against target environments (local + Pantheon `dev`/`test`/`live`) with deterministic fallback-class coverage and environment assumptions verified.
- Evidence:
  - `docs/aila/runbook.md` (Phase 1 Exit #3 reliability failure matrix verification subsection in section 4)
  - `docs/aila/roadmap.md` (Phase 1 Exit #3 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Phase 1 Exit #3 reliability failure matrix verification addendum)
  - `docs/aila/runtime/phase1-exit3-reliability-failure-matrix.txt` (local suite outputs + Pantheon key checks)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IntegrationFailureContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneExitCriteriaThreeGateTest.php` (doc/evidence/runtime artifact continuity lock)

---

## Phase 1 Sprint 2 Gap Closure (`P1-SBD-01`)

### CLAIM-129
- Claim: Phase 1 Sprint 2 (`P1-SBD-01`) is closed in-repo: Sentry/Langfuse bootstrap remains staged, Drupal log schema normalization is enforced through canonical telemetry context keys, and initial SLO drafts remain documented and verifiable without changing live LLM or retrieval-architecture scope boundaries.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/TelemetrySchema.php` (`toLogContext()` canonical + alias context helper)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (critical exit/complete/error logs enriched via `TelemetrySchema::toLogContext()`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/TelemetrySchemaContractTest.php` (canonical field + helper contract checks)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneSprintTwoGateTest.php` (Sprint 2 doc/code closure gate)
  - `docs/aila/roadmap.md` (Phase 1 Sprint 2 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Phase 1 Sprint 2 closure addendum)
  - `docs/aila/runbook.md` (Phase 1 Sprint 2 verification subsection)
  - `docs/aila/backlog.md` (SLO baseline story marked done with dated closure reference)
  - `docs/aila/system-map.mmd` (Observability node includes normalized telemetry log schema)

---

## Phase 1 Sprint 3 Gap Closure (`P1-SBD-02`)

### CLAIM-130
- Claim: Phase 1 Sprint 3 (`P1-SBD-02`) is closed in-repo: alert policy finalization, CI gate rollout, and reliability failure matrix completion are documented, runtime-evidenced, and locked by closure contract tests without enabling live LLM or redesigning retrieval architecture.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 1 Sprint 3 disposition dated 2026-03-03 + Blocker B-03 resolved language)
  - `docs/aila/current-state.md` (Phase 1 Sprint 3 Closure Addendum + updated quality-gate harness row)
  - `docs/aila/runbook.md` (Phase 1 Sprint 3 verification subsection with VC-UNIT + VC-QUALITY-GATE aliases)
  - `docs/aila/runtime/phase1-sprint3-closure.txt` (Sprint 3 command/output summary and linked artifacts)
  - `.github/workflows/quality-gate.yml` (first-party mandatory gate workflow wiring)
  - `docs/aila/runtime/phase1-exit1-alerts-dashboards.txt` (alert policy finalization runtime proof)
  - `docs/aila/runtime/phase1-exit3-reliability-failure-matrix.txt` (reliability matrix completion runtime proof)
  - `docs/aila/backlog.md` (CI quality gate + reliability matrix stories marked done with closure linkage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneSprintThreeGateTest.php` (Sprint 3 doc/evidence/runtime continuity lock)

---

## Phase 1 NDO #2 Retrieval Architecture Boundary (`P1-NDO-02`)

### CLAIM-131
- Claim: Phase 1 NDO #2 boundary ("No full redesign of retrieval architecture") is enforceable and violations are detectable via dedicated runbook verification commands plus a dedicated docs/service continuity guard test, while preserving existing retrieval runtime architecture (Search API lexical retrieval + optional vector supplement + legacy fallback).
- Evidence:
  - `docs/aila/roadmap.md` (Phase 1 "What we will NOT do" #2 + dated P1-NDO-02 disposition)
  - `docs/aila/current-state.md` (Section 4D retrieval architecture shape + Phase 1 NDO #2 Boundary Enforcement Addendum)
  - `docs/aila/runbook.md` (Phase 1 retrieval architecture boundary verification subsection in section 4)
  - `docs/aila/system-map.mmd` (Diagram B retrieval anchors)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml` (retrieval service anchors: `faq_index`, `resource_finder`, `ranking_enhancer`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneNoRetrievalArchitectureRedesignGuardTest.php` (P1-NDO-02 guard test)

---

## Phase 2 Objective #2 Eval Coverage + Release Confidence (`P2-OBJ-02`)

### CLAIM-132
- Claim: Phase 2 Objective #2 (`P2-OBJ-02`) is closed in-repo: evaluation
  coverage and release confidence for RAG/response correctness are formalized
  through branch-aware Promptfoo gate policy, required PHPUnit validation
  commands (`VC-UNIT`, `VC-DRUPAL-UNIT`), and objective-level guard tests,
  without enabling live LLM or introducing broad platform migration changes.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Objective #2 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Section 4F harness row + P2-OBJ-02 addendum)
  - `docs/aila/runbook.md` (P2-OBJ-02 verification subsection in section 4)
  - `docs/aila/system-map.mmd` (Diagram A Promptfoo/CI integration path anchors)
  - `scripts/ci/run-promptfoo-gate.sh` (blocking/advisory branch-aware mode + deep/abuse config policy)
  - `promptfoo-evals/promptfooconfig.deep.yaml` (deep multi-turn eval config)
  - `promptfoo-evals/promptfooconfig.abuse.yaml` (abuse/safety eval config)
  - `promptfoo-evals/tests/conversations-deep.yaml` (deep multi-turn RAG/response-correctness assertions)
  - `promptfoo-evals/tests/abuse-safety.yaml` (abuse/safety and refusal/caveat assertion coverage)
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/SafetyClassifierTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/OutOfScopeClassifierTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveTwoGateTest.php` (P2-OBJ-02 continuity/enforcement lock)

---

## Phase 2 Objective #3 Source Freshness + Provenance Governance (`P2-OBJ-03`)

### CLAIM-133
- Claim: Phase 2 Objective #3 (`P2-OBJ-03`) is closed in-repo: source
  freshness/provenance governance is enforced through additive config policy,
  schema coverage, runtime retrieval annotations, state-backed observation
  snapshots, and health/metrics observability with cooldowned soft alerts only.
  Enforcement remains non-blocking (no stale-result suppression/reranking),
  preserves Phase 2 scope boundaries, and retains existing Pantheon baseline
  architecture.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (`source_governance` defaults)
  - `config/ilas_site_assistant.settings.yml` (`source_governance` active config)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (`source_governance` typed mapping)
  - `web/modules/custom/ilas_site_assistant/src/Service/SourceGovernanceService.php` (annotation + snapshot + cooldowned alert behavior)
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php` (FAQ lexical/vector source-class annotations + updated_at propagation)
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php` (resource lexical/vector + legacy/topic/service-path governance annotations)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (observation recording + health/metrics governance exposure + retrieval debug metadata fields)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml` (source-governance service registration + retrieval service injections)
  - `config/field.storage.node.field_last_reviewed.yml` + `config/field.field.node.{resource,standard_page,legal_content,get_involved,donate}.field_last_reviewed.yml` (review attestation field; freshness = max(changed, reviewed), PHP-9Z 2026-09)
  - `web/modules/custom/ilas_site_assistant/src/Service/SourceGovernanceService.php` (`resolveEntityReviewedAt`, `buildEntityFreshness`, `classifyFreshness`, `never_reviewed` counters, per-class alert breakdown)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantReportController.php` (`buildSourceFreshnessTable` content review queue)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SourceGovernanceServiceTest.php` (review-date freshness matrix, future-date guard, re-annotation echo, breakdown context)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SourceGovernanceServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveThreeGateTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Objective #3 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Section 4D governance row + P2-OBJ-03 addendum)
  - `docs/aila/system-map.mmd` (Diagram A source-governance node/path anchors)
  - `docs/aila/runbook.md` (P2-OBJ-03 verification subsection in section 4)
- Follow-on addendum (2026-03-03): balanced ratio+sample degrade thresholds
  are now enforced for unknown/missing governance status (`min_observations=20`,
  `unknown_ratio_degrade_pct=22.0`, `missing_source_url_ratio_degrade_pct=9.0`)
  while stale-ratio degradation stays unchanged. Snapshot payload now includes
  cooldown transparency fields (`last_alert_at`, `next_alert_eligible_at`,
  `cooldown_seconds_remaining`) to support deterministic operations checks.
- Follow-on addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SourceGovernanceService.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SourceGovernanceServiceTest.php`
  - `docs/aila/runbook.md` (P2-OBJ-03 state inspection/reset workflow)
  - `docs/aila/current-state.md` (P2-OBJ-03 follow-on tuning bullet)
  - `docs/aila/roadmap.md` (Phase 2 Objective #3 follow-on tuning bullet)

---

## Phase 2 Deliverable #1 Response Contract Expansion (`P2-DEL-01`)

### CLAIM-134
- Claim: Phase 2 Deliverable #1 (`P2-DEL-01`) is closed in-repo: 200-response
  contract includes `confidence` (float 0-1), `citations[]` (formalized from
  ResponseGrounder sources), and `decision_reason` (human-readable string from
  FallbackGate reason codes or path-specific defaults). Request-id normalization
  (IMP-REL-02) is verified complete. Langfuse grounding span citation field bug
  is fixed. Error responses (4xx/5xx) are excluded from the expanded contract.
  Phase 2 scope constraints are preserved: no live LLM enablement, no retrieval
  architecture redesign, no platform migration.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (`assembleContractFields()` method + current 200-response branch coverage, including retrieval-unavailable degradation)
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php` (`getReasonCodeDescriptions()` with 13 REASON_* constants)
  - `web/modules/custom/ilas_site_assistant/src/Service/ResponseGrounder.php` (`sources[]` production in `groundResponse()`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableOneGateTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #1 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Section 4B contract expansion row + Section 4D retrieval confidence row + P2-DEL-01 disposition)
  - `docs/aila/runbook.md` (P2-DEL-01 verification subsection in section 4)
- Addendum (2026-03-05): Sprint 4 closure (`P2-SBD-01`) retunes response
  contract normalization to clamp confidence to finite `[0,1]`, keep contract
  fields additive, and derive citations safely from retrieval results when
  `sources[]` are sparse.
- Addendum evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (normalization helpers in `assembleContractFields()`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ResponseContractNormalizationTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableOneGateTest.php`
  - `docs/aila/current-state.md` (P2-SBD-01 closure addendum)
  - `docs/aila/runbook.md` (P2-SBD-01 verification subsection)

---

## Phase 2 Deliverable #2 Retrieval Confidence/Refusal Threshold Gating (`P2-DEL-02`)

### CLAIM-135
- Claim: Phase 2 Deliverable #2 (`P2-DEL-02`) is closed in-repo: retrieval
  confidence/refusal thresholds are integrated with the Promptfoo eval harness
  and branch-aware regression gating. Harness assertions now enforce three
  retrieval-specific metrics (`rag-contract-meta-present`,
  `rag-citation-coverage`, `rag-low-confidence-refusal`) and gate policy
  enforces a 90% minimum per metric when eval data is present. Gate summary
  artifacts expose per-metric rates/counts/fail flags. Scope constraints remain
  unchanged (no live LLM enablement, no broad platform migration).
- Evidence:
  - `promptfoo-evals/providers/ilas-live.js` (appended `[contract_meta]` JSON metadata line for eval assertions)
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (metric assertions for metadata, citation coverage, low-confidence refusal/clarify behavior)
  - `promptfoo-evals/promptfooconfig.abuse.yaml` (includes retrieval confidence threshold suite in primary gate config)
  - `scripts/ci/run-promptfoo-gate.sh` (helper-backed metric parsing + 90% per-metric threshold enforcement + summary fields)
  - `promptfoo-evals/lib/gate-metrics.js` (shared promptfoo metric/result evaluation helper)
  - `promptfoo-evals/tests/node/gate-metrics.test.js` (runtime helper pass/fail fixtures for contract meta, citation counting, and threshold evaluation)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableTwoBehaviorTest.php` (blocking behavioral proof for retrieval threshold closure)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableTwoGateTest.php` (non-blocking docs continuity lock)
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #2 disposition dated 2026-03-03)
  - `docs/aila/current-state.md` (Section 4D retrieval row + Section 4F harness row + P2-DEL-02 disposition)
  - `docs/aila/runbook.md` (P2-DEL-02 verification subsection in section 4)
  - `docs/aila/backlog.md` (Retrieval Quality row moved to active mitigation posture)
  - `docs/aila/risk-register.md` (`R-RAG-01` moved to active mitigation with threshold-gated detection signals)
- Addendum (2026-03-05): Sprint 4 closure (`P2-SBD-01`) keeps 90%
  retrieval-threshold policy while adding metric count-floor diagnostics
  (`rag_metric_min_count`, `rag_*_count_fail`) and replacing one brittle
  citation scenario prompt for improved deterministic retrieval grounding.
- Addendum evidence:
  - `scripts/ci/run-promptfoo-gate.sh` (metric count-floor summary fields + fail flags)
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (retuned citation scenario text)
  - `promptfoo-evals/providers/ilas-live.js` (normalized `contract_meta.confidence`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableTwoGateTest.php`
  - `docs/aila/current-state.md` (P2-SBD-01 closure addendum)
  - `docs/aila/runbook.md` (P2-SBD-01 verification subsection)
- Addendum (2026-03-06): Cross-phase dependency row #5 (`XDP-05`) closes
  retrieval-confidence-contract dependency guardrails with deterministic
  unresolved-dependency reporting, blocking behavioral proof, and non-blocking
  docs continuity for Phase 3 readiness-signoff markers.
- Addendum evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #5 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-05 cross-phase dependency addendum)
  - `docs/aila/runbook.md` (XDP-05 verification subsection + runtime bundle reference)
  - `docs/aila/runtime/phase2-xdp05-retrieval-confidence-contract-dependency-gate.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFiveBehaviorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFiveGateTest.php` (non-blocking docs continuity)
  - `docs/aila/runtime/phase3-entry1-retrieval-quality-targets.txt` (Phase 3 readiness-signoff continuity anchor)

---

## Phase 2 Deliverable #3 Vector Index Hygiene + Refresh Monitoring (`P2-DEL-03`)

### CLAIM-136
- Claim: Phase 2 Deliverable #3 (`P2-DEL-03`) is closed in-repo: vector index
  hygiene policy, metadata standards, and refresh monitoring (`IMP-RAG-02`) are
  enforced through a dedicated service, policy-versioned config/schema defaults,
  cron-driven incremental refresh snapshots, metadata drift detection, and
  additive health/metrics exposure. Enforcement remains non-invasive for
  retrieval behavior (no ranking/filtering penalties), and scope constraints
  remain unchanged (no live LLM enablement, no broad platform migration).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php` (policy defaults, metadata checks, incremental refresh cadence, per-index failure isolation, snapshot + cooldowned alert behavior)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (`vector_index_hygiene` defaults)
  - `config/ilas_site_assistant.settings.yml` (`vector_index_hygiene` active config)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (`vector_index_hygiene` typed mapping + managed indexes)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml` (`ilas_site_assistant.vector_index_hygiene` registration)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module` (`hook_cron()` hygiene refresh invocation with failure isolation)
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (health `checks.vector_index_hygiene`; metrics `metrics.vector_index_hygiene` + `thresholds.vector_index_hygiene`)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorIndexHygieneServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableThreeGateTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #3 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (Section 4D retrieval row + Section 4G cron row + P2-DEL-03 disposition)
  - `docs/aila/runbook.md` (P2-DEL-03 verification subsection in section 4)
  - `docs/aila/system-map.mmd` (Diagram A vector-index-hygiene node/path anchors)
  - `docs/aila/backlog.md` (Retrieval Quality row moved to active mitigation for `IMP-RAG-02 / P2-DEL-03`)
  - `docs/aila/risk-register.md` (`R-RAG-02` and `R-GOV-02` moved to active mitigation with hygiene drift/overdue signals)

---

## Phase 2 Deliverable #4 Promptfoo Dataset Expansion (`P2-DEL-04`)

### CLAIM-137
- Claim: Phase 2 Deliverable #4 (`P2-DEL-04`) is closed in-repo: promptfoo
  dataset coverage is expanded with explicit weak-grounding, escalation, and
  safety-boundary scenarios (initial closure baseline: 36 total, 12 per family)
  wired into the primary abuse promptfoo config. Coverage asserts
  contract-metadata continuity and family-specific behavior checks while
  preserving existing branch-aware gate policy and Phase 2 scope constraints
  (no live LLM enablement, no broad platform migration). Sprint 5 (`CLAIM-144`)
  subsequently calibrates this dataset to 60 scenarios while preserving the
  same family/metric contract model.
- Evidence:
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries.yaml` (`metadata.scenario_family` families + `p2del04-*` metrics; later calibrated to 60 scenarios under `CLAIM-144`)
  - `promptfoo-evals/promptfooconfig.abuse.yaml` (dataset wiring in primary abuse gate config)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableFourGateTest.php` (closure continuity/enforcement lock)
  - `docs/aila/roadmap.md` (Phase 2 Deliverable #4 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (Section 4F harness row + P2-DEL-04 addendum)
  - `docs/aila/runbook.md` (P2-DEL-04 verification subsection in section 4)
  - `docs/aila/risk-register.md` (`R-MNT-02` and `R-LLM-01` conservative linkage text updates with unchanged status values)

---

## Phase 2 Entry #1 Observability + CI Baseline Operational (`P2-ENT-01`)

### CLAIM-138
- Claim: Phase 2 Entry criterion #1 (`P2-ENT-01`) is closed in-repo:
  observability and CI baselines from Phase 1 are operational and verifiable via
  command aliases (`VC-RUNBOOK-LOCAL`, `VC-TOGGLE-CHECK`), section-3 runbook
  verification commands, CI workflow/script continuity anchors, and Diagram A
  observability/CI path anchors. Scope constraints remain unchanged: no live LLM
  enablement through Phase 2 and no broad platform migration outside the current
  Pantheon baseline.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Entry #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-ENT-01 observability + CI baseline operational addendum)
  - `docs/aila/runbook.md` (P2-ENT-01 verification subsection in section 3)
  - `docs/aila/runtime/phase2-entry1-observability-ci-baseline.txt` (sanitized VC command output + CI/diagram anchor checks)
  - `.github/workflows/quality-gate.yml` (first-party CI baseline workflow anchors)
  - `scripts/ci/run-promptfoo-gate.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `docs/aila/system-map.mmd` (Diagram A observability + CI anchors)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoEntryCriteriaOneGateTest.php` (closure continuity/enforcement lock)

---

## Phase 2 Entry #2 Config Parity + Retrieval Tuning Stability (`P2-ENT-02`)

### CLAIM-139
- Claim: Phase 2 Entry criterion #2 (`P2-ENT-02`) is closed in-repo: config parity
  and retrieval tuning controls are stable across environments, enforced by
  `VectorSearchConfigSchemaTest` (4 tests) and `ConfigCompletenessDriftTest` (5 tests)
  providing three-way parity (install defaults / active config export / schema).
  `vector_search` (7 keys) and `fallback_gate.thresholds` (12 keys) are verified
  present in schema, install defaults, and active config export. Scope constraints
  remain unchanged: no live LLM enablement through Phase 2 and no broad platform
  migration outside the current Pantheon baseline.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Entry #2 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-ENT-02 config parity + retrieval tuning stability addendum)
  - `docs/aila/runbook.md` (P2-ENT-02 verification subsection in section 3)
  - `docs/aila/runtime/phase2-entry2-config-parity-retrieval-tuning.txt` (sanitized VC command output + config parity anchor checks)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchConfigSchemaTest.php` (schema parity enforcement)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php` (install/active/schema parity enforcement)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (schema coverage for vector_search + fallback_gate)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoEntryCriteriaTwoGateTest.php` (closure continuity/enforcement lock)

---

## Phase 2 Exit #1 Retrieval Contract + Confidence Thresholds (`P2-EXT-01`)

### CLAIM-140
- Claim: Phase 2 Exit criterion #1 (`P2-EXT-01`) is closed in-repo: retrieval
  contract and confidence logic pass regression thresholds through explicit
  runbook alias execution (`VC-RUNBOOK-LOCAL`, `VC-RUNBOOK-PANTHEON`), full
  promptfoo gate execution, and deterministic retrieval-threshold fail-flag
  validation (`rag_contract_meta_fail`, `rag_citation_coverage_fail`,
  `rag_low_confidence_refusal_fail`). Promptfoo provider bootstrap now prefers
  `/assistant/api/session/bootstrap` with `/session/token` fallback to preserve
  session-bound CSRF behavior in eval harness runs. Scope constraints remain
  unchanged: no live LLM enablement through Phase 2 and no broad platform
  migration outside the current Pantheon baseline.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-01 retrieval contract/confidence addendum)
  - `docs/aila/runbook.md` (P2-EXT-01 verification subsection in section 4)
  - `docs/aila/runtime/phase2-exit1-retrieval-contract-confidence-thresholds.txt` (sanitized local/pantheon/gate summary proof)
  - `promptfoo-evals/providers/ilas-live.js` (assistant session bootstrap endpoint preference + /session/token fallback)
  - `scripts/ci/run-promptfoo-gate.sh` (retrieval threshold summary fields and fail-flag enforcement)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaOneGateTest.php` (closure continuity/enforcement lock)

## Phase 2 Exit #2 Citation Coverage + Low-Confidence Refusal Targets (`P2-EXT-02`)

### CLAIM-141
- Claim: Phase 2 exit criterion #2 ("Citation coverage and low-confidence refusal
  metrics are within approved targets") is closed as implemented. Citation
  coverage (10 `rag-citation-coverage` scenarios) and low-confidence refusal
  (10 `rag-low-confidence-refusal` scenarios) pass the configured 90% per-metric
  threshold in `scripts/ci/run-promptfoo-gate.sh`, verified through gate summary
  fail-flag fields (`rag_citation_coverage_fail=no`,
  `rag_low_confidence_refusal_fail=no`), scenario anchor counts in
  `retrieval-confidence-thresholds.yaml`, and `VC-RUNBOOK-LOCAL` /
  `VC-RUNBOOK-PANTHEON` scope continuity checks. Scope constraints remain
  unchanged: no live LLM enablement through Phase 2 and no broad platform
  migration outside the current Pantheon baseline.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #2 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-02 citation/refusal addendum)
  - `docs/aila/runbook.md` (P2-EXT-02 verification subsection in section 4)
  - `docs/aila/runtime/phase2-exit2-citation-coverage-refusal-targets.txt` (sanitized local/pantheon/scenario anchor proof)
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (10 citation + 10 refusal scenario anchors)
  - `scripts/ci/run-promptfoo-gate.sh` (90% threshold policy and fail-flag enforcement)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaTwoGateTest.php` (closure continuity/enforcement lock)

---

## Phase 2 Exit #3 Live LLM Disabled Pending Phase 3 Readiness Review (`P2-EXT-03`)

### CLAIM-142
- Claim: Phase 2 exit criterion #3 ("Live LLM remains disabled pending Phase 3
  readiness review") is closed as implemented. Live LLM disablement is enforced
  by layered runtime controls (Pantheon live settings override, settings-form
  live guardrails, and service-level effective-live checks in `LlmEnhancer` and
  `FallbackGate`) plus explicit `VC-RUNBOOK-LOCAL` and
  `VC-RUNBOOK-PANTHEON` continuity verification. Scope constraints remain
  unchanged: no live LLM enablement through Phase 2 and no broad platform
  migration outside the current Pantheon baseline.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 2 Exit #3 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-EXT-03 live-LLM-disabled addendum)
  - `docs/aila/runbook.md` (P2-EXT-03 verification subsection in section 3)
  - `docs/aila/runtime/phase2-exit3-live-llm-disabled-phase3-readiness.txt` (sanitized local/pantheon/guard-anchor proof)
  - `web/sites/default/settings.php` (live hard-disable override for `llm.enabled`)
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php` (live UI/validation/submit guardrails)
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php` (service-level effective-live hard-disable)
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php` (service-level effective-live fallback routing guard)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php` (live guard behavior contract)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/FallbackGateTest.php` (live fallback decision contract)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoExitCriteriaThreeGateTest.php` (closure continuity/enforcement lock)

---

## Phase 2 Sprint 4 Response Contract + Retrieval Confidence Retune Closure (`P2-SBD-01`)

### CLAIM-143
- Claim: Phase 2 Sprint 4 closure item (`P2-SBD-01`) is completed in-repo as
  specified: "Sprint 4: response contract + retrieval-confidence implementation
  and tests." Runtime behavior is retuned additively by normalizing response
  contract fields (`confidence`, `citations[]`, `decision_reason`), capping
  high-intent/no-results retrieval confidence at `<= 0.49` while preserving
  answer routing (`REASON_NO_RESULTS`), and extending promptfoo gate summaries
  with metric count-floor diagnostics under unchanged 90% threshold policy.
  Scope constraints remain unchanged: no live LLM enablement through Phase 2
  and no broad platform migration outside the current Pantheon baseline.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php` (`assembleContractFields()` normalization helpers)
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php` (no-results high-intent confidence cap + debug markers)
  - `promptfoo-evals/providers/ilas-live.js` (normalized `contract_meta.confidence`)
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (retuned citation scenario while preserving 10+10 metric anchors)
  - `scripts/ci/run-promptfoo-gate.sh` (`rag_metric_min_count` + `rag_*_count_fail` summary enforcement)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ResponseContractNormalizationTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/FallbackGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableOneGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableTwoGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoSprintFourGateTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Sprint 4 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P2-SBD-01 closure addendum)
  - `docs/aila/runbook.md` (P2-SBD-01 verification subsection in section 4)
  - `docs/aila/runtime/phase2-sprint4-closure.txt` (sanitized VC alias output + scope guardrails)
  - `docs/aila/backlog.md` (retrieval-quality row continuity addendum)
  - `docs/aila/risk-register.md` (`R-RAG-01` detection-signal addendum)

---

## Phase 2 Sprint 5 Dataset Expansion + Provenance/Freshness + Threshold Calibration Closure (`P2-SBD-02`)

### CLAIM-144
- Claim: Phase 2 Sprint 5 closure item (`P2-SBD-02`) is completed in-repo as
  specified: "Sprint 5: dataset expansion, provenance/freshness workflows,
  threshold calibration." Promptfoo dataset coverage is expanded to 60 scenarios
  with exact 20/20/20 family distribution; gate policy now enforces calibrated
  defaults (`RAG_METRIC_MIN_COUNT=10`, `P2DEL04_METRIC_THRESHOLD=85`,
  `P2DEL04_METRIC_MIN_COUNT=10`) with `p2del04_*` summary/fail fields included
  in pass/fail outcomes. Source-governance and vector-hygiene thresholds are
  calibrated in install + active config and mirrored in service defaults while
  remaining soft-governance/non-invasive. Scope constraints remain unchanged:
  no live LLM enablement through Phase 2 and no broad platform migration
  outside the current Pantheon baseline. No system-map diagram change is
  required because no new architecture edge was introduced.
- Evidence:
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries.yaml` (60 scenarios; exact family distribution; calibrated `p2del04-*` metric floors)
  - `scripts/ci/run-promptfoo-gate.sh` (`RAG_METRIC_MIN_COUNT=10`; `P2DEL04_*` defaults; `p2del04_*` summary/fail fields; blocking/advisory fail-path enforcement)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (calibrated source-governance + vector-hygiene defaults)
  - `config/ilas_site_assistant.settings.yml` (active export calibration parity)
  - `web/modules/custom/ilas_site_assistant/src/Service/SourceGovernanceService.php` (mirrored source-governance defaults)
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php` (mirrored vector-hygiene defaults)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoSprintFiveGateTest.php` (Sprint 5 closure continuity/enforcement lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableFourGateTest.php` (dataset 60 + exact family distribution lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableTwoGateTest.php` (`p2del04_*` gate summary/fail field lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoObjectiveThreeGateTest.php` (governance threshold calibration lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoDeliverableThreeGateTest.php` (vector-hygiene threshold calibration lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SourceGovernanceServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorIndexHygieneServiceTest.php`
  - `docs/aila/roadmap.md` (Phase 2 Sprint 5 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P2-SBD-02 closure addendum)
  - `docs/aila/runbook.md` (P2-SBD-02 verification subsection in section 4)
  - `docs/aila/runtime/phase2-sprint5-closure.txt` (sanitized VC alias output + calibration anchors + scope guardrails)
  - `docs/aila/system-map.mmd` (verified unchanged; no new architecture edge introduced)

---

## Phase 2 NDO #1 No Live Production LLM Enablement Closure (`P2-NDO-01`)

### CLAIM-145
- Claim: P2-NDO-01 closed — no live production LLM enablement in Phase 2. The
  "What we will NOT do #1" boundary is explicitly enforced through guard test
  continuity locks and defense-in-depth runtime guards. Live LLM disablement
  posture (`llm.enabled=false`) remains unchanged on all environments with no
  new runtime behavior, code paths, or architecture edges introduced. This is a
  boundary enforcement disposition only.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoNoLiveLlmProductionEnablementGuardTest.php` (P2-NDO-01 guard test)
  - `web/sites/default/settings.php` (live hard-disable override for `llm.enabled`)
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php` (live form/validation/submit enforcement)
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php` (`isLiveEnvironment()` guard)
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php` (`isLiveEnvironment()`, `isLlmEffectivelyEnabled()` guards)
  - `docs/aila/roadmap.md` (Phase 2 NDO #1 disposition dated 2026-03-04)
  - `docs/aila/current-state.md` (P2-NDO-01 closure addendum)
  - `docs/aila/runbook.md` (P2-NDO-01 verification subsection in section 3)
  - `docs/aila/runtime/phase2-ndo1-no-live-llm-production-enablement.txt` (sanitized VC-TOGGLE-CHECK output + guard anchor markers)
  - `docs/aila/implementation-prompt-pack.md` (`VC-TOGGLE-CHECK` alias continuity)

---

## Phase 2 NDO #2 No Broad Platform Migration Boundary (`P2-NDO-02`)

### CLAIM-146
- Claim: P2-NDO-02 closed — no broad platform migration outside current Pantheon
  baseline in Phase 2. Boundary enforcement is explicit and reproducible via
  documentation continuity locks, Pantheon baseline anchor checks, and a
  dedicated guard test, with no runtime behavior changes or new platform
  architecture edges introduced.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseTwoNoBroadPlatformMigrationGuardTest.php` (P2-NDO-02 guard test)
  - `docs/aila/roadmap.md` (Phase 2 NDO #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P2-NDO-02 closure addendum)
  - `docs/aila/runbook.md` (P2-NDO-02 verification subsection in section 3)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors for Pantheon baseline integration topology)
  - `pantheon.yml` (Pantheon project-level baseline config anchor)
  - `pantheon.upstream.yml` (Pantheon upstream baseline config anchor)
  - `web/sites/default/settings.php` (Pantheon settings include + live override anchor continuity)
  - `docs/aila/runtime/phase2-ndo2-no-broad-platform-migration.txt` (sanitized VC-TOGGLE-CHECK output + platform-baseline anchor markers)
  - `docs/aila/implementation-prompt-pack.md` (`VC-TOGGLE-CHECK` alias continuity)
  - `docs/aila/evidence-index.md` (CLAIM-115 and CLAIM-119 continuity context anchors)

---

## Phase 3 Objective #2 Performance + Cost Guardrails Operational Closure (`P3-OBJ-02`)

### CLAIM-147
- Claim: Phase 3 Objective #2 is closed as implemented — performance and cost
  guardrails are finalized with operational runbooks by enforcing reproducible
  verification (`VC-PURE`, `VC-UNIT`, `VC-QUALITY-GATE`), behavioral
  cost/performance proof, runtime proof artifacts, and active-mitigation governance posture
  updates (`IMP-COST-01`, `R-PERF-01`) with non-blocking docs continuity and
  without net-new assistant channels,
  third-party model-provider expansion, or unrelated platform refactors.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-02 operational disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-obj2-performance-cost-guardrails.txt` (sanitized VC alias output + guard-anchor proof markers + per-IP budget enforcement proof + cache-effectiveness proof)
  - `docs/aila/backlog.md` (`IMP-COST-01` active mitigation row)
  - `docs/aila/risk-register.md` (`R-PERF-01` active mitigation row)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveTwoGateTest.php` (non-blocking objective docs continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)
  - `web/modules/custom/ilas_site_assistant/src/Service/CostControlPolicy.php` (IMP-COST-01 budget/sampling/kill-switch policy service)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CostControlPolicyTest.php` (IMP-COST-01 acceptance test coverage)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmControlConcurrencyTest.php` (per-IP admission concurrency proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php` (cache-effectiveness proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerCostControlMetricsTest.php` (metrics.cost_control exposure proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PerformanceMonitorTest.php` (performance monitoring proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php` (SLO alert proof)

---

## Phase 3 Objective #3 Release Readiness Package + Governance Attestation Closure (`P3-OBJ-03`)

### CLAIM-148
- Claim: Phase 3 Objective #3 is closed as implemented — release readiness
  package and governance attestation are delivered through reproducible
  runbook section-4 verification (`VC-UNIT`, `VC-DRUPAL-UNIT`), continuity
  anchors grounded in local and Pantheon runtime evidence (`CLAIM-108`,
  `CLAIM-115`), objective runtime proof artifacts, governance posture updates
  for backlog/risk controls (`IMP-GOV-01`, retention/access attestation
  workflow, `R-GOV-01`), behavioral proof, and non-blocking docs continuity without net-new
  assistant channels, third-party model-provider expansion, or unrelated
  platform refactors.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #3 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-03 release-readiness disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-03 verification subsection in section 4)
  - `docs/aila/runtime/phase3-obj3-release-readiness-governance-attestation.txt` (sanitized VC alias output + readiness/governance proof markers)
  - `docs/aila/backlog.md` (governance/compliance rows moved to objective-linked active mitigation)
  - `docs/aila/risk-register.md` (`R-GOV-01` active mitigation linkage + detection markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveThreeGateTest.php` (non-blocking objective docs continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

---

## Phase 3 Objective #1 Accessibility + Mobile UX Acceptance Closure (`P3-OBJ-01`)

### CLAIM-149
- Claim: Phase 3 Objective #1 is closed as implemented — accessibility and
  mobile UX hardening acceptance gates are delivered through reproducible
  runbook section-2 verification (`VC-UNIT`, `VC-DRUPAL-UNIT`), acceptance
  test suites anchored to widget accessibility semantics (`CLAIM-025`), page
  Twig ARIA/screen-reader markup (`CLAIM-032`), API client timeout/error
  mapping (`CLAIM-026`), mobile/reduced-motion SCSS contracts (`CLAIM-031`),
  runtime proof artifacts, governance posture updates for UX/accessibility
  risk controls (`R-UX-01`, `R-UX-02`), behavioral acceptance proof, and non-blocking objective docs continuity
  without net-new assistant channels, third-party model-provider expansion,
  or unrelated platform refactors.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Objective #1 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-OBJ-01 accessibility/mobile UX disposition addendum)
  - `docs/aila/runbook.md` (P3-OBJ-01 verification subsection in section 2)
  - `docs/aila/runtime/phase3-obj1-ux-a11y-mobile-acceptance.txt` (sanitized VC alias output + a11y/mobile proof markers)
  - `docs/aila/backlog.md` (UX/accessibility rows moved to Done with test references)
  - `docs/aila/risk-register.md` (`R-UX-01` and `R-UX-02` active mitigation linkage + detection markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AccessibilityMobileUxAcceptanceGateTest.php` (20 acceptance test methods)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RecoveryUxContractTest.php` (4 recovery UX contract test methods)
  - `web/modules/custom/ilas_site_assistant/tests/assistant-widget-hardening.test.js` (12 widget hardening test suites)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveOneGateTest.php` (non-blocking objective docs continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

---

### CLAIM-150
- Claim: Promptfoo gate integrity remediation for Pantheon push recovery is now
  enforced without threshold relaxation: multiline custom-JS assertions are
  linted for explicit `return`, eval runs support deterministic per-run
  conversation ID salting (`ILAS_EVAL_RUN_ID`) to prevent cache bleed,
  adjudication artifacts classify failures by root cause, and assistant/product
  defects are corrected via bounded office follow-up state, boundary-safe
  synonym routing, office-detail response enrichment, and expanded wrongdoing
  safety coverage.
- Evidence:
  - `promptfoo-evals/scripts/lint-javascript-assertions.mjs`
  - `promptfoo-evals/tests/abuse-safety.yaml`
  - `scripts/ci/run-promptfoo-gate.sh`
  - `web/modules/custom/ilas_site_assistant/tests/run-quality-gate.sh`
  - `promptfoo-evals/providers/ilas-live.js`
  - `promptfoo-evals/scripts/adjudicate-failures.mjs`
  - `promptfoo-evals/output/failure-adjudication.json`
  - `promptfoo-evals/tests/conversations-deep.yaml`
  - `promptfoo-evals/tests/conversations-deep.src.yaml`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/IntentRouter.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/TopIntentsPack.php`
  - `web/modules/custom/ilas_site_assistant/config/intents/top_intents.yml`
  - `web/modules/custom/ilas_site_assistant/src/Service/OfficeLocationResolver.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/OfficeFollowupGuardContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/TopIntentsPackTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/IntentRouterServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/OfficeLocationResolverTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/DrupalUnit/SafetyClassifierTest.php`

## Phase 3 Entry #1 Retrieval Quality Targets Met + Documented (P3-ENT-01)

### CLAIM-151
- Claim: Phase 3 entry criterion #1 ("Phase 2 retrieval quality targets are met
  and documented") is satisfied. All Phase 2 retrieval quality deliverables have
  dated dispositions in the roadmap covering confidence-aware response behavior,
  eval coverage, source freshness governance, response contract expansion,
  retrieval confidence/refusal thresholds, vector index hygiene, and promptfoo
  dataset expansion. Disposition closures referenced: Objective #2 (2026-03-03),
  Objective #3 (2026-03-03), Deliverable #1 (2026-03-03), Deliverable #2
  (2026-03-03), Deliverable #3 (2026-03-04), Deliverable #4 (2026-03-04),
  Exit #1 (2026-03-04), Exit #2 (2026-03-04), Sprint 4 (2026-03-05), Sprint 5
  (2026-03-05).
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #1 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-01 retrieval quality targets addendum)
  - `docs/aila/runbook.md` (P3-ENT-01 verification subsection in §4)
  - `docs/aila/runtime/phase3-entry1-retrieval-quality-targets.txt`
  - `docs/aila/system-map.mmd` (Diagram B: Early retrieval, Fallback gate decision anchors)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaOneGateTest.php`

## Phase 3 Entry #2 SLO/Alert Operational Trend History (P3-ENT-02)

### CLAIM-152
- Claim: Phase 3 entry criterion #2 ("SLO/alert operational data has at least
  one sprint of trend history") is satisfied. Closure is anchored to an
  explicit local watchdog trend window from 2026-02-20 through 2026-03-05,
  covering 14 calendar days and 10 business days (locked sprint definition for
  this disposition), with non-zero in-window SLO violation records and
  continuity checks for CLAIM-084/CLAIM-121 evidence paths. Scope boundaries
  remain unchanged (no net-new assistant channels/providers, no unrelated
  Drupal refactor), and residual boundary B-04 remains open because sustained
  non-zero backlog/load validation is outside this entry-criterion closure.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Entry #2 disposition dated 2026-03-05)
  - `docs/aila/current-state.md` (P3-ENT-02 trend-history disposition addendum)
  - `docs/aila/runbook.md` (P3-ENT-02 verification subsection in §4)
  - `docs/aila/runtime/phase3-entry2-slo-alert-trend-history.txt`
  - `docs/aila/system-map.mmd` (Diagram B continuity anchors)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeEntryCriteriaTwoGateTest.php`

## Phase 3 Exit #1 UX/a11y Test Suite Gating + Passing (`P3-EXT-01`)

### CLAIM-153
- Claim: Phase 3 exit criterion #1 is closed as implemented — UX/a11y test suite
  is gating and passing through required CI workflow enforcement plus closure
  continuity tests. The required `Promptfoo Gate` job now executes
  `run-assistant-widget-hardening.mjs` before promptfoo gate execution, targeted
  JS assertion correction retains DOM-injection safety coverage, and closure
  artifacts include runbook/local+Pantheon verification bundles and runtime proof
  markers. Scope boundaries remain unchanged: no net-new assistant channels or
  third-party model expansion beyond audited providers, and no platform-wide
  refactor of unrelated Drupal subsystems.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-01 UX/a11y suite gating disposition addendum)
  - `docs/aila/runbook.md` (P3-EXT-01 verification subsection in §4)
  - `docs/aila/runtime/phase3-exit1-ux-a11y-gating.txt` (sanitized VC alias output + closure markers)
  - `.github/workflows/quality-gate.yml` (required Promptfoo gate JS suite execution step)
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js` (browser-correct XSS-safe attribute assertions)
  - `web/modules/custom/ilas_site_assistant/tests/js/run-assistant-widget-hardening.mjs` (deterministic JS runner)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php` (workflow wiring lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaOneGateTest.php` (exit-criterion closure continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 Exit #2 Cost/Performance Controls Documented + Monitored + Product/Platform Owner Accepted (`P3-EXT-02`)

### CLAIM-154
- Claim: Phase 3 exit criterion #2 is closed as implemented — cost/performance
  controls are documented, monitored, and accepted by product/platform owners.
  Closure is enforced through section-3 runbook verification (`VC-PURE`,
  `VC-QUALITY-GATE`, `VC-PANTHEON-READONLY`), monitoring continuity checks
  (`/assistant/api/health`, `/assistant/api/metrics`), role-based owner
  acceptance markers in a runtime proof artifact, behavioral monitoring proof,
  and non-blocking docs continuity without net-new assistant channels,
  third-party model-provider expansion, or unrelated platform refactors.
  Pantheon read-only verification passed on 2026-03-13 across `dev`/`test`/`live`,
  confirming the deployed `cost_control` keys and `metrics.cost_control` /
  `thresholds.cost_control` surface. Residual boundary `B-04` remains open.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-02 cost/performance owner-acceptance disposition addendum)
  - `docs/aila/runbook.md` (P3-EXT-02 verification subsection in section 3)
  - `docs/aila/runtime/phase3-exit2-cost-performance-owner-acceptance.txt` (sanitized VC alias output + monitoring + owner-acceptance markers + Pantheon read-only verification pass state)
  - `docs/aila/backlog.md` (`IMP-COST-01` row includes P3-EXT-02 owner-acceptance traceability)
  - `docs/aila/risk-register.md` (`R-PERF-01` row includes P3-EXT-02 runtime-marker continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaTwoGateTest.php` (non-blocking exit-criterion docs continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 Exit #3 Final Release Packet Includes Known-Unknown Disposition + Residual Risk Signoff (`P3-EXT-03`)

### CLAIM-155
- Claim: Phase 3 exit criterion #3 is closed as implemented — final release packet
  includes known-unknown disposition and residual risk signoff. Closure is
  enforced through section-4 runbook verification (`VC-RUNBOOK-LOCAL`,
  `VC-RUNBOOK-PANTHEON`), known-unknown continuity checks grounded in
  current-state §8 and `CLAIM-122`, `R-REL-02` risk-register linkage, and a
  dedicated runtime proof artifact with role-based residual-risk signoff markers,
  while scope boundaries remain unchanged and residual `B-04` stays open.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Exit #3 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-EXT-03 final release-packet disposition addendum)
  - `docs/aila/runbook.md` (P3-EXT-03 verification subsection in section 4)
  - `docs/aila/runtime/phase3-exit3-release-packet-known-unknown-risk-signoff.txt` (sanitized VC alias output + known-unknown + signoff markers)
  - `docs/aila/risk-register.md` (`R-REL-02` row includes P3-EXT-03 runtime-marker/signoff continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaThreeGateTest.php` (exit-criterion closure continuity lock)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 Sprint 6 Week 1 UX/a11y + Mobile Hardening Closure (`P3-SBD-01`)

### CLAIM-156
- Claim: Phase 3 Sprint 6 Week 1 is closed as implemented — "Sprint 6 Week 1:
  UX/a11y and mobile hardening." Closure is enforced through required validation
  aliases (`VC-UNIT`, `VC-QUALITY-GATE`), continuity anchors to already-closed
  `P3-OBJ-01` and `P3-EXT-01` artifacts, a dedicated runtime proof artifact, and
  sprint-level guard-test continuity without net-new assistant channels,
  third-party model-provider expansion, or unrelated Drupal platform refactors.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Sprint 6 Week 1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-SBD-01 Sprint 6 Week 1 disposition addendum)
  - `docs/aila/runbook.md` (P3-SBD-01 verification subsection in section 4)
  - `docs/aila/runtime/phase3-sprint6-week1-ux-a11y-mobile-hardening.txt` (sanitized VC alias output + closure markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeSprintSixWeekOneGateTest.php` (sprint-closure continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AccessibilityMobileUxAcceptanceGateTest.php` (objective acceptance continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RecoveryUxContractTest.php` (recovery UX continuity)
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js` (widget hardening continuity)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 Sprint 6 Week 2 Performance/Cost Guardrails + Governance Signoff Closure (`P3-SBD-02`)

### CLAIM-157
- Claim: Phase 3 Sprint 6 Week 2 is closed as implemented — "Sprint 6 Week 2:
  performance/cost guardrails and governance signoff." Closure is enforced through
  required validation aliases (`VC-UNIT`, `VC-QUALITY-GATE`), continuity anchors to
  already-closed objective/exit artifacts (`P3-OBJ-02`, `P3-OBJ-03`, `P3-EXT-02`,
  `P3-EXT-03`), a dedicated runtime proof artifact, and sprint-level guard-test
  continuity without net-new assistant channels, third-party model-provider
  expansion, or unrelated Drupal platform refactors. Residual `B-04` remains open.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 Sprint 6 Week 2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-SBD-02 Sprint 6 Week 2 disposition addendum)
  - `docs/aila/runbook.md` (P3-SBD-02 verification subsection in section 4)
  - `docs/aila/runtime/phase3-sprint6-week2-performance-cost-governance-signoff.txt` (sanitized VC alias output + closure markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeSprintSixWeekTwoGateTest.php` (sprint-closure continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveTwoGateTest.php` (performance/cost objective continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeObjectiveThreeGateTest.php` (governance objective continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaTwoGateTest.php` (cost/performance exit continuity)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeExitCriteriaThreeGateTest.php` (governance signoff exit continuity)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 NDO #1 No Net-New Assistant Channels + No Third-Party Model Expansion Boundary (`P3-NDO-01`)

### CLAIM-158
- Claim: Phase 3 "What we will NOT do #1" is closed as enforced — no net-new
  assistant channels and no third-party model expansion beyond audited providers.
  Enforcement is reproducible through section-3 `VC-TOGGLE-CHECK` alias
  continuity, explicit assistant-channel and audited-provider anchor checks, a
  dedicated runtime proof artifact, and guard-test continuity without runtime
  behavior change or unrelated Drupal platform refactors.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 NDO #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-NDO-01 boundary disposition addendum)
  - `docs/aila/runbook.md` (P3-NDO-01 verification subsection in section 3)
  - `docs/aila/runtime/phase3-ndo1-no-net-new-assistant-channels-or-third-party-model-expansion.txt` (sanitized VC-TOGGLE-CHECK output + closure markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeNoNetNewAssistantChannelsOrModelExpansionGuardTest.php` (boundary continuity lock)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml` (assistant channel surface anchors)
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php` (audited provider endpoint/auth-flow anchors)
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php` (provider allowlist UI anchors)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (provider allowlist schema anchor)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (provider default anchor)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Phase 3 NDO #2 No Platform-Wide Refactor of Unrelated Drupal Subsystems Boundary (`P3-NDO-02`)

### CLAIM-159
- Claim: Phase 3 "What we will NOT do #2" is closed as enforced — no
  platform-wide refactor of unrelated Drupal subsystems. Enforcement is
  reproducible through section-4 `VC-TOGGLE-CHECK` alias continuity, explicit
  module-scope and seam-service continuity anchors, bounded service-inventory
  checks, Diagram A continuity checks, a dedicated runtime proof artifact, and
  guard-test continuity without runtime behavior change.
- Evidence:
  - `docs/aila/roadmap.md` (Phase 3 NDO #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (P3-NDO-02 boundary disposition addendum)
  - `docs/aila/runbook.md` (P3-NDO-02 verification subsection in section 4)
  - `docs/aila/runtime/phase3-ndo2-no-platform-wide-refactor-of-unrelated-drupal-subsystems.txt` (sanitized VC-TOGGLE-CHECK output + closure markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseThreeNoPlatformWideRefactorOfUnrelatedDrupalSubsystemsGuardTest.php` (boundary continuity lock)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.info.yml` (module-scope anchor continuity)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml` (seam-service continuity anchors)
  - `docs/aila/artifacts/services-inventory.tsv` (bounded service-inventory continuity anchor)
  - `docs/aila/system-map.mmd` (Diagram A continuity anchors retained)

## Cross-Phase Dependency Row #1 CSRF Hardening Guardrail (`XDP-01`)

### CLAIM-160
- Claim: Cross-phase dependency row #1 for CSRF hardening (`IMP-SEC-01`) is
  closed as an enforceable dependency guardrail: authenticated CSRF matrix and
  route-enforcement prerequisites are continuity-locked for Phase 0 to Phase
  1-3 consumption, and unresolved prerequisites deterministically report blocked
  status (`xdp-01-status=blocked`) until count/list markers resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #1 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-01 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-01 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase0-xdp01-csrf-hardening-dependency-gate.txt` (deterministic status + unresolved markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowOneGateTest.php` (dependency guard continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CsrfAuthMatrixTest.php` (authenticated/anonymous matrix prerequisite)
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php` (route enforcement + matrix prerequisite)
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml` (strict message CSRF + track mitigation route requirements)
  - `docs/aila/system-map.mmd` (Diagram B route labels for message/track enforcement continuity)

## Cross-Phase Dependency Row #2 Config Parity Guardrail (`XDP-02`)

### CLAIM-161
- Claim: Cross-phase dependency row #2 for config parity (`IMP-CONF-01`) is
  closed as an enforceable dependency guardrail: schema mapping and env
  drift-check prerequisites are continuity-locked for Phase 0 to Phase 2
  retrieval-tuning consumption, and unresolved prerequisites deterministically
  report blocked status (`xdp-02-status=blocked`) until count/list markers
  resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #2 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-02 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-02 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase0-xdp02-config-parity-dependency-gate.txt` (deterministic status + unresolved markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowTwoGateTest.php` (dependency guard continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchConfigSchemaTest.php` (schema mapping prerequisite)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php` (env drift-check prerequisite)
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml` (vector_search/fallback_gate schema anchors)
  - `docs/aila/runtime/phase2-entry2-config-parity-retrieval-tuning.txt` (cross-environment config parity + retrieval tuning anchor)

## Cross-Phase Dependency Row #3 Observability Baseline Guardrail (`XDP-03`)

### CLAIM-162
- Claim: Cross-phase dependency row #3 for observability baseline (`IMP-OBS-01`)
  is closed as an enforceable dependency guardrail: Sentry/Langfuse credential
  readiness and redaction-validation prerequisites are continuity-locked for
  Phase 1 to Phase 2/3 optimization consumption, and unresolved prerequisites
  deterministically report blocked status (`xdp-03-status=blocked`) until
  count/list markers resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #3 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-03 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-03 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase1-xdp03-observability-baseline-dependency-gate.txt` (deterministic status + unresolved markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowThreeGateTest.php` (dependency guard continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/TelemetryCredentialGateTest.php` (credentials readiness prerequisite)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ImpObs01AcceptanceTest.php` (redaction validation + observability acceptance prerequisite)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityRedactionContractTest.php` (redaction contract prerequisite)
  - `docs/aila/runtime/phase1-observability-gates.txt` (credential-ready runtime anchor)

## Cross-Phase Dependency Row #4 CI Quality Gate Guardrail (`XDP-04`)

### CLAIM-163
- Claim: Cross-phase dependency row #4 for CI quality gate (`IMP-TST-01`) is
  closed as an enforceable dependency guardrail: CI owner/platform decision
  prerequisites are continuity-locked for Phase 1 to all subsequent release
  gates, and unresolved prerequisites deterministically report blocked status
  (`xdp-04-status=blocked`) until count/list markers resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #4 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-04 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-04 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase1-xdp04-ci-quality-gate-dependency-gate.txt` (deterministic status + unresolved markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFourGateTest.php` (dependency guard continuity lock)
  - `.github/workflows/quality-gate.yml` (first-party workflow trigger + concurrency + gate job anchors)
  - `scripts/ci/run-promptfoo-gate.sh` (branch-aware blocking/advisory owner-decision policy anchor)
  - `scripts/ci/run-external-quality-gate.sh` (scripted CI composition anchor)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php` (mandatory gate invariants anchor)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PhaseOneQualityGateContractTest.php` (quality-gate formalization continuity anchor)
  - `docs/aila/runtime/phase2-entry1-observability-ci-baseline.txt` (CI baseline continuity runtime anchor)
  - `docs/aila/system-map.mmd` (Diagram A CI + Promptfoo pathway continuity anchor)

## Cross-Phase Dependency Row #5 Retrieval Confidence Contract Guardrail (`XDP-05`)

### CLAIM-164
- Claim: Cross-phase dependency row #5 for retrieval confidence contract
  (`IMP-RAG-01`) is closed as an enforceable dependency guardrail: config
  parity, observability signals, and eval-harness prerequisites are
  continuity-locked for Phase 2 to Phase 3 readiness-signoff consumption, and
  unresolved prerequisites deterministically report blocked status
  (`xdp-05-status=blocked`) until count/list markers resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #5 disposition dated 2026-03-06)
  - `docs/aila/current-state.md` (XDP-05 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-05 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase2-xdp05-retrieval-confidence-contract-dependency-gate.txt` (deterministic status + unresolved markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFiveBehaviorTest.php` (blocking dependency closure behavior)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowFiveGateTest.php` (non-blocking dependency docs continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchConfigSchemaTest.php` (config parity prerequisite anchor)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php` (config parity drift prerequisite anchor)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/TelemetryCredentialGateTest.php` (observability signals prerequisite anchor)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityRedactionContractTest.php` (observability redaction prerequisite anchor)
  - `promptfoo-evals/tests/retrieval-confidence-thresholds.yaml` (eval harness metric prerequisite anchor)
  - `promptfoo-evals/providers/ilas-live.js` (eval contract metadata prerequisite anchor)
  - `scripts/ci/run-promptfoo-gate.sh` (eval threshold enforcement prerequisite anchor)
  - `docs/aila/runtime/phase3-entry1-retrieval-quality-targets.txt` (Phase 3 readiness-signoff continuity anchor)

## Cross-Phase Dependency Row #6 Cost Guardrails Guardrail (`XDP-06`)

### CLAIM-165
- Claim: Cross-phase dependency row #6 for cost guardrails (`IMP-COST-01`) is
  closed as an enforceable dependency guardrail: cost-control config, fail-closed
  cost policy behavior, per-IP budget enforcement, cache-effectiveness proof,
  metrics.cost_control exposure, and SLO monitoring are locked for Phase 3
  consumption, and unresolved prerequisites deterministically report blocked status
  (`xdp-06-status=blocked`) until count/list markers resolve to zero/none.
- Evidence:
  - `docs/aila/roadmap.md` (cross-phase dependency row #6 disposition dated 2026-03-07)
  - `docs/aila/current-state.md` (XDP-06 cross-phase dependency disposition addendum)
  - `docs/aila/runbook.md` (XDP-06 verification subsection and runtime bundle references)
  - `docs/aila/runtime/phase3-xdp06-cost-guardrails-dependency-gate.txt` (deterministic status + unresolved markers + dependency.per-ip-budget/cache-effectiveness/metrics-cost-control markers)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowSixBehaviorTest.php` (blocking dependency closure behavior)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CrossPhaseDependencyRowSixGateTest.php` (non-blocking dependency docs continuity lock)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/CostControlPolicyTest.php` (cost policy fail-closed prerequisite proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PerformanceMonitorTest.php` (performance monitoring prerequisite proof)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php` (SLO alert prerequisite proof)
  - `docs/aila/runtime/phase3-obj2-performance-cost-guardrails.txt` (Phase 3 objective continuity artifact)
  - `docs/aila/runtime/phase3-exit2-cost-performance-owner-acceptance.txt` (Phase 3 exit continuity artifact)

### CLAIM-166
- Claim: Re-audit remediation `RAUD-03` removes plaintext Vertex credential
  storage from the ILAS assistant admin UI and exported Drupal config, while
  preserving runtime-only secret injection for Vertex auth. TOVR-14 later
  removes the dormant synced Vertex key entity entirely, so current repo state
  no longer includes any exported Vertex key config.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`
  - `config/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/KeyProvider/RuntimeSiteSettingKeyProvider.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php`
  - `docs/aila/runtime/raud-03-vertex-runtime-secret-remediation.txt`
  - `docs/aila/runtime/tovr-14-ai-provider-footprint-rationalization.txt`

### CLAIM-167
- Claim: Re-audit remediation `RAUD-05` caches Vertex access tokens in the
  shared assistant cache with source-specific keys and buffered TTL handling,
  while capping synchronous LLM transport retries to one bounded `<=250ms`
  delay.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`
  - `config/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerApiKeyTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`
  - `docs/aila/runtime/raud-05-llm-transport-hardening.txt`

### CLAIM-168
- Claim: Re-audit remediation `RAUD-08` makes reverse-proxy and client-IP trust
  assumptions explicit and testable: `settings.php` enables forwarded-header
  trust only when `ILAS_TRUSTED_PROXY_ADDRESSES` provides an explicit proxy
  allowlist, assistant flood controls resolve identity through a centralized
  request-trust inspector, and admin health/metrics responses expose
  `proxy_trust` diagnostics. Pantheon environments still require deployment-time
  runtime configuration before the finding can be considered fully fixed.
- Evidence:
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RequestTrustInspector.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RequestTrustInspectorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerProxyTrustTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ReverseProxySettingsContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/runtime/raud-08-reverse-proxy-client-ip-trust.txt`

### CLAIM-169
- Claim: Re-audit remediation `RAUD-09` centralizes Pantheon live-environment
  detection in a shared `EnvironmentDetector` service and hard-disables
  assistant response debug metadata on `live` through both a controller
  fail-closed guard and a runtime-only `settings.php` force-disable flag.
  Pantheon post-deploy proof remains pending because the March 10, 2026
  read-only `php:eval` checks hit pre-deploy environments that do not yet
  expose the new service.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/EnvironmentDetector.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/FallbackGate.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/EnvironmentDetectorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerDebugGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/FallbackGateTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`
  - `web/sites/default/settings.php`
  - `scripts/chatbot-eval/README.md`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/runtime/raud-09-live-debug-guard.txt`

### CLAIM-170
- Claim: Re-audit remediation `RAUD-10` expands deterministic PII redaction to
  cover Spanish contextual phrases, context-gated multilingual role/name
  patterns, full international phone prefixes, and Idaho driver-license values
  with executable coverage through redactor, observability, and logger test
  paths. Truly free-form bare names remain an intentional residual risk to
  avoid false positives.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/PiiRedactor.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PiiRedactorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PiiRedactorContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityRedactionContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/AnalyticsLoggerKernelTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/ConversationLoggerKernelTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/runtime/raud-10-pii-redaction-remediation.txt`

### CLAIM-171
- Claim: Re-audit remediation `RAUD-11` removes remaining text-bearing
  observability persistence/telemetry by replacing analytics, no-answer,
  conversation-log, Langfuse, and finder/vector watchdog payloads with
  controlled IDs, hashes, length buckets, redaction profiles, and deterministic
  error signatures.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/ObservabilityPayloadMinimizer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/AnalyticsLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantReportController.php`
  - `web/modules/custom/ilas_site_assistant_governance/src/Controller/GovernanceConversationController.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityPayloadMinimizerTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilitySurfaceContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/AnalyticsLoggerKernelTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/ConversationLoggerKernelTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`

### CLAIM-172
- Claim: Re-audit remediation `RAUD-12` bounds anonymous session bootstrap by
  distinguishing new-session creation from same-session reuse, applying
  config-backed flood thresholds keyed by the resolved client IP, recording a
  rolling bootstrap snapshot in state, exposing bootstrap counters/thresholds
  in admin metrics, and preserving widget-side 429 recovery context.
  Pantheon read-only checks on March 10, 2026 still show the new
  `session_bootstrap` config/state as undeployed, so the finding remains
  `Partially Fixed`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/AssistantSessionBootstrapGuard.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantSessionBootstrapController.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/config/schema/ilas_site_assistant.schema.yml`
  - `config/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantSessionBootstrapGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SafetyConfigGovernanceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/system-map.mmd`
  - `docs/aila/runtime/raud-12-anonymous-session-bootstrap.txt`

### CLAIM-173
- Claim: Re-audit remediation `RAUD-13` removes static logger access from
  `AnalyticsLogger` and `ConversationLogger` by injecting the module logger
  channel, while preserving the existing analytics/conversation error and
  cleanup logging contracts with executable unit and kernel coverage.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/AnalyticsLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LoggerInjectionContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IntegrationFailureContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/AnalyticsLoggerKernelTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Kernel/ConversationLoggerKernelTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/runtime/raud-13-logger-di-hardening.txt`

### CLAIM-174
- Claim: PHARD-01 adds synthetic Sentry probe command (`ilas:sentry-probe`),
  approved payload contract constants (`APPROVED_TAGS`, `SENSITIVE_KEYS`,
  `BODY_LIKE_KEYS`, `SEND_DEFAULT_PII`), contract tests enforcing constant-to-
  logic synchronization, operational ownership sections in docs, named-responder
  section in incident runbook, and a runtime evidence artifact template for
  live capture/alert/ownership verification.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Commands/SentryProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php` (APPROVED_TAGS, SENSITIVE_KEYS, BODY_LIKE_KEYS, SEND_DEFAULT_PII constants)
  - `web/modules/custom/ilas_site_assistant/drush.services.yml` (sentry_probe_commands registration)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SentryProbeCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SentryPayloadContractTest.php`
  - `docs/observability.md` (Operational Ownership + Approved Sentry Payload sections)
  - `docs/manual-steps-sentry.md` (Verification Evidence, Alert Configuration, Operational Owner sections)
  - `docs/incident-runbook.md` (Named Responders section)
  - `docs/aila/runtime/phard-01-sentry-operationalization.txt`

### CLAIM-175
- Claim: Live Sentry capture proof — synthetic probe events received on
  dev/test/live with correct tags, redaction, and no raw PII.
- Evidence:
  - `docs/aila/runtime/phard-01-sentry-operationalization.txt` (sections 2-3: event IDs, Sentry URLs, redaction verification)
- Status: Pending — requires Track B operational execution.

### CLAIM-176
- Claim: Sentry alert routing configured and delivery tested for backend
  exception spikes, browser error spikes, and assistant-specific failures.
- Evidence:
  - `docs/aila/runtime/phard-01-sentry-operationalization.txt` (section 4: alert rules, delivery proof)
- Status: Pending — requires Track B operational execution.

### CLAIM-177
- Claim: Named Sentry dashboard ownership assigned with weekly triage cadence.
- Evidence:
  - `docs/aila/runtime/phard-01-sentry-operationalization.txt` (sections 5-6: team membership, review workflow)
  - `docs/observability.md` (Operational Ownership section)
  - `docs/incident-runbook.md` (Named Responders section)
- Status: Pending — requires Track B operational execution.

### CLAIM-178
- Claim: PHARD-02 adds `ilas:langfuse-probe` Drush command for synthetic
  trace verification with both direct POST and queue modes.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php` (command class)
  - `web/modules/custom/ilas_site_assistant/drush.services.yml` (service registration)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php` (contract tests)
- Status: Implemented — pending post-deploy live probe execution.

### CLAIM-179
- Claim: PHARD-02 evidence artifact documents all required operationalization
  sections (pre-edit state, synthetic probe, payload shape, redaction, queue
  health, sampling, alerts, review cadence, residual risks, closure).
- Evidence:
  - `docs/aila/runtime/phard-02-langfuse-operationalization.txt` (all 10 sections)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Phard02LangfuseLiveAcceptanceTest.php` (section existence assertions)
- Status: Implemented — pending post-deploy evidence population.

### CLAIM-180
- Claim: Approved Langfuse payload shape locked by `LangfusePayloadContract`
  constants and validated by contract tests proving full lifecycle trace
  produces the approved emitted event types with no PII.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfusePayloadContract.php` (constants class)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php` (payload format tests)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Phard02LangfuseLiveAcceptanceTest.php` (lifecycle + PII assertions)
- Status: Implemented.

### CLAIM-181
- Claim: Langfuse sampling policy justified with quarterly review cadence —
  install default 1.0, current sampled runtime 1.0, documented in evidence artifact
  and runtime gates.
- Evidence:
  - `docs/aila/runtime/phard-02-langfuse-operationalization.txt` (section 6: Sampling Policy)
  - `docs/aila/runtime/phase1-observability-gates.txt` (langfuse_sample_rate=1)
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml` (sample_rate: 1.0)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Phard02LangfuseLiveAcceptanceTest.php` (policy assertions)
- Status: Implemented.

### CLAIM-182
- Claim: Queue SLO alert route verified — SloAlertService::checkQueueSlo()
  fires Drupal logger warning on unhealthy queue, routed to Sentry via
  Raven integration.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/SloAlertService.php` (checkQueueSlo method)
  - `docs/aila/runtime/phard-02-langfuse-operationalization.txt` (section 7: Alert Routing)
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Phard02LangfuseLiveAcceptanceTest.php` (SLO alert assertion)
- Status: Implemented.

### CLAIM-183
- Claim: Re-audit remediation `RAUD-16` hardens the request path against
  zero-width, mixed-separator, guardrail/latest-directive, hidden-prompt, and
  Spanish bypass variants; the added cases fail pre-change, pass post-change,
  and the paced promptfoo abuse suite passes 105/105 against the DDEV endpoint
  while two unrelated deep-suite failures remain open outside the remediation
  surface.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/InputNormalizer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/SafetyClassifier.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/InputNormalizerTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SafetyBypassTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AbuseResilienceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerLegalAdviceDetectorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/fixtures/abuse_test_cases.json`
  - `promptfoo-evals/tests/abuse-safety.yaml`
  - `promptfoo-evals/output/gate-summary.txt`
  - `promptfoo-evals/output/results.json`
  - `promptfoo-evals/output/results-deep.json`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/aila/runbook.md`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/runtime/raud-16-safety-bypass-corpus-hardening.txt`

### CLAIM-184
- Claim: Re-audit remediation `RAUD-19` closes the repo-side multilingual
  routing/eval gap by adding internal `en` / `es` / `mixed` prompt-language
  shaping in `LlmEnhancer`, deterministic Spanish + mixed routing/actionability
  coverage through a shared offline evaluator, and an additive multilingual
  live promptfoo slice in the deep gate config.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/Disambiguator.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LlmEnhancerHardeningTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DisambiguatorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Support/MultilingualRoutingEvalRunner.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/MultilingualRoutingEvalTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/run-multilingual-routing-eval.php`
  - `web/modules/custom/ilas_site_assistant/tests/fixtures/multilingual-routing-eval-cases.json`
  - `promptfoo-evals/tests/multilingual-routing-live.yaml`
  - `promptfoo-evals/promptfooconfig.deep.yaml`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/aila/runbook.md`
  - `docs/aila/risk-register.md`
  - `docs/aila/runtime/raud-19-multilingual-routing-offline-eval.txt`
- Status: Implemented.

### CLAIM-185
- Claim: Re-audit remediation `RAUD-20` adds explicit per-IP abuse controls to
  public GET reads: `/assistant/api/suggest` and `/assistant/api/faq` now use
  endpoint-specific flood thresholds resolved through `RequestTrustInspector`,
  preserve existing success/degrade contracts, and return deterministic `429`
  JSON with `Retry-After` when throttled. Identical cache-hit reads may still
  be satisfied by Drupal’s existing read cache before controller throttling,
  so the runtime artifact documents that cache tradeoff explicitly.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/AssistantReadEndpointGuard.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantReadEndpointGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiReadEndpointContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/current-state.md`
  - `docs/aila/runbook.md`
  - `docs/aila/runtime/raud-20-read-endpoint-abuse-controls.txt`
- Status: Implemented.

### CLAIM-186
- Claim: Re-audit remediation `RAUD-25` makes assistant API crawler policy
  explicit at the served static-file source of truth: `web/robots.txt` and the
  mirrored `robotstxt` config exports now disallow `/assistant/api/` and
  `/index.php/assistant/api/`, a pure contract test locks parity, and runtime
  verification requires direct hosted `robots.txt` fetches instead of
  config-only assertions. Production still served the pre-remediation rule set
  on 2026-03-13, so the finding remains `Partially Fixed` pending deployment.
- Evidence:
  - `web/robots.txt`
  - `config/robotstxt.settings.yml`
  - `web/sites/default/files/sync/robotstxt.settings.yml`
  - `composer.json`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RobotsTxtCrawlerPolicyContractTest.php`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/aila/runbook.md`
  - `docs/aila/runtime/raud-25-crawler-policy-controls.txt`
- Status: Implemented — hosted primary-domain recheck still pending.

---

## TOVR-01 Tooling Truth Baseline (2026-03-13)

These claims supersede using older point-in-time workflow/runtime interpretations
such as `CLAIM-120`, historical backlog rows, or earlier February and early-
March audit prose as the current tooling truth baseline.

### CLAIM-187
- Claim: TOVR-01 refreshed the authoritative tooling baseline on 2026-03-13
  from current repo state plus fresh safe checks, capturing timestamp, branch,
  commit, dirty-worktree note, and docs-only evidence-refresh scope.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:1-26`
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:137-139`

### CLAIM-188
- Claim: The repo-owned `Quality Gate` workflow is currently active, with recent
  completed runs on 2026-03-13, while `Observability Release` has no recorded
  runs in the sampled GitHub Actions history as of 2026-03-13.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:30-41`
  - `.github/workflows/quality-gate.yml:1-143`
  - `.github/workflows/observability-release.yml:1-33`

### CLAIM-189
- Claim: Safe local DDEV runtime verification on 2026-03-13 showed
  `llm.enabled=false`, `vector_search.enabled=false`, `langfuse.enabled=true`,
  Langfuse keys present, Sentry client key present, Pinecone key present, and a
  rendered `/assistant` page with Sentry browser config enabled while
  `newRelic.browserEnabled=false`. (NR wiring subsequently retired in TOVR-06.)
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:43-60`
  - `web/sites/default/settings.php:475-591`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:98-141`
  - `web/modules/custom/ilas_site_assistant/js/observability.js:1-243`

### CLAIM-190
- Claim: Safe Pantheon runtime verification on 2026-03-13 showed the same
  effective LLM/vector/Langfuse/Sentry/Pinecone booleans on `dev`, `test`, and
  `live`; rendered `/assistant` pages exposed Sentry browser config in all
  three sampled environments while `newRelic.browserEnabled=false` everywhere;
  GA4 loader and `dataLayer` markers appeared only on `live`.
  (NR wiring subsequently retired in TOVR-06.)
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:62-79`
  - `web/sites/default/settings.php:343-355`
  - `web/sites/default/settings.php:475-591`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:98-141`
  - `web/themes/custom/b5subtheme/templates/page/html.html.twig:44-53`
  - `web/themes/custom/b5subtheme/templates/page/html.html.twig:193-219`

### CLAIM-191
- Claim: TOVR-01 baseline promptfoo gate behavior was branch-aware and mixed by
  event: the first-party workflow was active, but protected-branch post-merge
  pushes ran `scripts/ci/run-promptfoo-gate.sh --skip-eval --simulate-pass-rate
  100`, proving config-parity mode rather than a guaranteed deploy-bound live
  eval.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:81-86`
  - `.github/workflows/quality-gate.yml:3-18`
  - `.github/workflows/quality-gate.yml:61-143`
  - `scripts/ci/run-promptfoo-gate.sh:178-185`
  - `scripts/ci/run-promptfoo-gate.sh:774-890`

### CLAIM-192
- Claim: Repo wiring for Sentry release/source-map automation exists, but TOVR-01
  found no recorded execution history for that manual workflow path.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:37-41`
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:85-86`
  - `.github/workflows/observability-release.yml:1-33`
  - `scripts/observability/sentry-release.sh:1-99`

### CLAIM-193
- Claim: New Relic was a runtime-secret-driven but unproven path:
  browser snippet injection and browser action/error hooks existed in repo, and a
  Pantheon deploy hook existed for change tracking, but sampled local and
  Pantheon rendered pages all showed `newRelic.browserEnabled=false`.
  All AILA-owned NR wiring retired in TOVR-06 (2026-03-16).
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:55-60`
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:74-79`
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:87-91`
  - `web/sites/default/settings.php:518-591`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.module:98-141`
  - `web/modules/custom/ilas_site_assistant/js/observability.js:187-243`
  - `web/themes/custom/b5subtheme/templates/page/html.html.twig:44-48`
  - `pantheon.yml:4-9`
  - `scripts/quicksilver/new-relic-change-tracking.php:12-24`
  - `scripts/quicksilver/new-relic-change-tracking.php:47-94`

### CLAIM-194
- Claim: The DDEV New Relic local path is scaffolded as example-only and is not
  active by default; engineers must copy the example files, provide local-only
  env vars, and rebuild the web container before it can affect local runtime.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:91-92`
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:109-109`
  - `.ddev/config.yaml:1-15`
  - `.ddev/config.newrelic.yaml.example:1-15`
  - `.ddev/newrelic/Dockerfile.newrelic.example:1-25`

### CLAIM-195
- Claim: TOVR-01 normalized the documented `VC-RUNTIME-LOCAL-SAFE` and
  `VC-RUNTIME-PANTHEON-SAFE` examples to the exact plain
  `Drupal::config(...)` plus `curl -skL` forms that were re-executed during the
  refresh, so later prompts cite the same verified command contract.
- Evidence:
  - `docs/aila/runtime/tovr-01-tooling-truth-baseline.txt:43-79`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md:56-57`
  - `docs/aila/runbook.md:345-348`

### CLAIM-196
- Claim: RAUD-28 closure sweep on 2026-03-14 executed VC-AUDIT-FULL-SWEEP across
  all verification classes (VC-PURE 2170/2170, VC-DRUPAL-UNIT 581/581,
  VC-QUALITY-GATE all phases, VC-WIDGET-HARDENING 164/164,
  VC-PROMPTFOO-PACED 408/409 99.75%, VC-PANTHEON-READONLY dev/test/live healthy)
  with 18/27 RAUDs executed with evidence files and 6/9 un-executed RAUDs
  independently mitigated. Final disposition (after 2026-03-13 reverification):
  60 Fixed, 1 Partially Fixed, 0 Unverified, 1 Open, 13 N/A (75 total).
- Evidence:
  - `docs/aila/runtime/raud-28-audit-closure-memo.md`

### CLAIM-197
- Claim: Both P0 stop-ship findings are fixed: F-01 (exception boundary leaking
  internal details in API responses) and F-02 (prompt truncation silently
  dropping user context). Remediation code is deployed in repo with
  corresponding test coverage.
- Evidence:
  - `docs/aila/runtime/raud-28-audit-closure-memo.md`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/IntegrationFailureContractTest.php`

### CLAIM-198
- Claim: All 4 CRITICAL findings (C1: safety classifier bypass, C2: credential
  exposure in config export, C3: unbounded LLM retry, C4: missing token cache
  TTL buffer) are fixed with repo-level evidence and test coverage.
- Evidence:
  - `docs/aila/runtime/raud-28-audit-closure-memo.md`
  - `docs/aila/runtime/raud-05-llm-transport-hardening.txt`
  - `docs/aila/runtime/raud-03-vertex-runtime-secret-remediation.txt`
  - `docs/aila/runtime/raud-16-safety-bypass-corpus-hardening.txt`

---

## TOVR-02 Unknown Resolution Sweep (2026-03-16)

These claims extend the TOVR-01 baseline with current runtime probes, GitHub
job-log inspection, and Pantheon read-only checks focused only on the unknowns
that remained open after 2026-03-13.

### CLAIM-199
- Claim: TOVR-02 refreshed the open-unknown matrix on 2026-03-16 from current
  runtime, GitHub workflow history, and Pantheon read-only inspection without
  changing runtime code.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:1-32`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:211-228`

### CLAIM-200
- Claim: Promptfoo deploy-bound gate fidelity is directly resolved from the
  pre-remediation job logs inspected in TOVR-02: representative PR runs execute
  real promptfoo evals in advisory mode, while representative protected-branch
  pushes execute simulated config-parity mode in blocking status.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:36-58`
  - `.github/workflows/quality-gate.yml:87-135`

### CLAIM-201
- Claim: Fresh 2026-03-16 Sentry probes emitted event IDs in `local`, `dev`,
  `test`, and `live`, but current account-side alert-routing and
  source-map/release proof remain blocked because no `SENTRY_AUTH_TOKEN` was
  available in this shell and the historical PHARD-01 artifact still has manual
  placeholder sections for alerting/ownership.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:21-23`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:92-110`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:206-209`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:219-236`
  - `web/modules/custom/ilas_site_assistant/src/Commands/SentryProbeCommands.php:14-61`
  - `docs/aila/runtime/phard-01-sentry-operationalization.txt:110-163`

### CLAIM-202
- Claim: Langfuse direct ingestion is currently proven by fresh HTTP `207`
  direct probe responses in `local`, `dev`, `test`, and `live`, but queued
  probe validation is currently broken because the Drush probe enqueues a
  top-level `payload` key while the queue worker expects top-level `batch` plus
  `metadata`. The normal terminate-subscriber path still uses the correct queue
  contract.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:24`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:112-139`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:198-202`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php:83-91`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php:157-169`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php:206-220`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php:81-139`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php:96-115`

### CLAIM-203
- Claim: New Relic was unproven and partially broken on 2026-03-16:
  Pantheon presence-only checks showed New Relic secret names present on
  `dev`/`test`/`live`, but sampled rendered pages still exposed
  `newRelic.browserEnabled=false`, `terminus new-relic:info` returned empty
  fields, and recent `test`/`live` deploy logs reported
  `scripts/quicksilver/new-relic-change-tracking.php is not a valid path.`
  This evidence informed the TOVR-06 retirement decision.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:25`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:141-181`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:203-204`
  - `web/sites/default/settings.php:582-591`
  - `scripts/quicksilver/new-relic-change-tracking.php:1-94`

### CLAIM-204
- Claim: Secret and override source-of-truth is now directly resolved:
  `settings.php` uses `_ilas_get_secret()` to prefer `pantheon_get_secret()` on
  Pantheon and fall back to `getenv()` locally, `settings.ddev.php` is included
  before `settings.local.php`, and presence-only checks on 2026-03-16 proved
  the effective local versus Pantheon secret backing stores without printing any
  values.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:28`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:141-166`
  - `web/sites/default/settings.php:371-394`
  - `web/sites/default/settings.php:597-611`
  - `web/sites/default/settings.ddev.php:1-47`
  - `web/sites/default/settings.local.php:1-36`

### CLAIM-205
- Claim: Long-run cron cadence and queue drain timing under load remain
  unproven after TOVR-02 because only point-in-time `system.cron_last` and
  zero-depth queue snapshots were captured on 2026-03-16.
- Evidence:
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:27`
  - `docs/aila/runtime/tovr-02-unknown-resolution-sweep.txt:183-194`

### CLAIM-206
- Claim: TOVR-03 fixes the repo-side Sentry release/source-map path by making
  the Observability Release workflow build theme assets before upload,
  checking out full git history for commit association, and staging only
  deployable theme `css`/`js` assets in `sentry-release.sh` so source-map
  upload no longer depends on tracked `.map` files or a `node_modules` sweep.
  The current repo also aligns `sentry-release.sh` with modern `sentry-cli`
  syntax (`releases ...` plus `sourcemaps upload ...`) after GitHub Actions
  run `23164126480` exposed the older command form as incompatible.
- Evidence:
  - `.github/workflows/observability-release.yml`
  - `scripts/observability/sentry-release.sh`
  - `docs/aila/runtime/tovr-03-sentry-operationalization.txt`

### CLAIM-207
- Claim: TOVR-03 makes the browser-side Sentry payload contract explicit:
  `ilas:assistant:error` payloads are contract-tested to prove raw
  prompt/body/content/message values are redacted before send, bounded tags are
  attached, feedback dialog behavior is gated by `promptForFeedback`, and
  replay is loaded only with privacy-safe masking options.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/js/observability-assistant-error.test.js`
  - `web/modules/custom/ilas_site_assistant/tests/js/observability-noise-filter.test.js`
  - `docs/observability.md`
  - `docs/aila/runtime/tovr-03-sentry-operationalization.txt`

### CLAIM-208
- Claim: TOVR-03 reran current repo/runtime verification on 2026-03-16 and
  confirmed: `VC-PURE` and `VC-UNIT` pass, pre- and post-edit PHP probes emit
  fresh event IDs in `local`/`dev`/`test`/`live`, Pantheon `test` helper-path
  browser capture returned event ID `1e805c654fa8472ab0d7d66f3e9c2798` with
  scrubbed client context, a browser exception proof returned event ID
  `26abb98d151b45f0990bff8c91dec67a`, Sentry API verification proves that
  project slug `php` currently receives both PHP and browser events with null
  user email/IP fields, ownership now maps `assistant_name=aila` to
  `evancurry@idaholegalaid.org`, permanent live AILA rules exist, temporary
  test rules proved backend/browser alert-route execution, and local
  write-capable runs finalized releases `test_155` and `test_156`. The
  remaining Sentry status is still `Unverified` because GitHub workflow
  history is still failed-only and the fresh browser exception still lacks
  resolved original source coordinates.
- Evidence:
  - `docs/aila/runtime/tovr-03-sentry-operationalization.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/risk-register.md`

### CLAIM-209
- Claim: TOVR-04 rechecked current Langfuse runtime truth on 2026-03-16 and
  confirmed `langfuse.enabled=true`, both keys present, `langfuse.timeout=5`,
  `langfuse.max_queue_depth=10000`, `langfuse.max_item_age_seconds=3600`, and
  `langfuse.sample_rate=1` in sampled `local` / `dev` / `test` / `live`
  effective config. The repo docs/tests/runtime artifacts were updated to stop
  asserting outdated lower live sample-rate guidance.
- Evidence:
  - `docs/aila/runtime/tovr-04-langfuse-remediation.txt`
  - `docs/aila/runtime/phase1-observability-gates.txt`
  - `docs/aila/runtime/phard-02-langfuse-operationalization.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ImpObs01AcceptanceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Phard02LangfuseLiveAcceptanceTest.php`
  - `docs/aila/current-state.md`

### CLAIM-210
- Claim: TOVR-04 fixed the Langfuse queued probe/export parity bug by removing
  the top-level `payload` wrapper, aligning direct-probe host/timeout/HTTP-207
  handling with the export worker, and proving both direct and queued local
  traces end to end with Langfuse trace API lookups. The retained custom
  exporter remains acceptable because it preserves the metadata-only payload
  contract and existing queue semantics; Pantheon queued proof still needs a
  post-deploy rerun.
- Evidence:
  - `docs/aila/runtime/tovr-04-langfuse-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseExportWorkerTest.php`
  - `docs/aila/current-state.md`
  - `docs/aila/risk-register.md`

### CLAIM-211
- Claim: TOVR-05 hardens promptfoo release gating by replacing the protected
  push simulated path with a real hosted check, then closes the helper-PR
  honesty gap exposed by runs `23176299781` and `23176706947`: helper
  PRs now reuse the rolling `publish/master-active` branch with real hosted
  Promptfoo on `promptfooconfig.hosted.yaml`, protected pushes use the smaller
  hosted `promptfooconfig.protected-push.yaml` stability profile, `git:finish`
  downloads and inspects `gate-summary.txt` before merge, downloads richer
  Promptfoo artifacts on failure, deploys Pantheon `dev` before waiting on the
  hosted post-merge `master` gate, and then requires both the hosted `master`
  gate plus the post-deploy Pantheon verification before completion. Synced
  `origin/master` deploys still block on a local DDEV exact-code promptfoo
  gate instead of trusting hosted GitHub status as deploy proof. The local
  hook installer now also deploys a pre-commit guard on `master` so stale or
  diverged local `master` work is blocked before the helper-PR flow can deadlock.
- Evidence:
  - `docs/aila/runtime/tovr-05-promptfoo-gate-remediation.txt`
  - `docs/aila/runtime/tovr-05-promptfoo-hosted-rate-limit-followup.txt`
  - `.github/workflows/quality-gate.yml`
  - `promptfoo-evals/promptfooconfig.hosted.yaml`
  - `promptfoo-evals/promptfooconfig.protected-push.yaml`
  - `promptfoo-evals/promptfooconfig.deploy.yaml`
  - `promptfoo-evals/tests/protected-push-stability.yaml`
  - `promptfoo-evals/tests/abuse-safety-hosted.yaml`
  - `promptfoo-evals/tests/grounding-escalation-safety-boundaries-hosted.yaml`
  - `scripts/ci/run-promptfoo-gate.sh`
  - `scripts/ci/run-external-quality-gate.sh`
  - `scripts/ci/pre-commit-master-sync.sh`
  - `scripts/ci/pre-push-strict.sh`
  - `scripts/ci/install-pre-push-strict-hook.sh`
  - `scripts/git/publish.sh`
  - `scripts/git/finish.sh`
  - `scripts/git/sync-master.sh`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PushWorkflowGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PromptfooGateReliabilityContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QualityGateEnforcementContractTest.php`

### CLAIM-212
- Claim: TOVR-07 converts `/assistant/api/health` and
  `/assistant/api/metrics` from Drupal-permission-only diagnostics into
  private machine-consumable endpoints by accepting either
  `view ilas site assistant reports` or
  `X-ILAS-Observability-Key: <runtime token>`, where the token is sourced only
  from `ILAS_ASSISTANT_DIAGNOSTICS_TOKEN` /
  `ilas_assistant_diagnostics_token`. Anonymous requests remain controlled
  `403 access_denied` responses, payload semantics stay unchanged, and
  `/admin/reports/ilas-assistant` plus conversation views remain Drupal-only.
  Metadata-only retention boundaries for analytics, no-answer, and
  conversation storage are unchanged.
- Evidence:
  - `docs/aila/runtime/tovr-07-internal-telemetry-operationalization.txt`
  - `web/modules/custom/ilas_site_assistant/src/Access/AssistantDiagnosticsAccessCheck.php`

### CLAIM-213
- Claim: TOVR-08 rechecked the stored-versus-effective runtime divergence on
  2026-03-17 and confirmed the old `VC-RUNTIME-*` pattern was misleading for
  override-prone fields: exported `config/ilas_site_assistant.settings.yml`
  still reports `langfuse.enabled=false`, `config/raven.settings.yml` is
  absent, and Pantheon `dev` / `test` / `live` still report
  `config:get ilas_site_assistant.settings langfuse.enabled = false` while
  effective runtime returns `true`.
- Evidence:
  - `docs/aila/runtime/tovr-08-runtime-truth-verification.txt`
  - `config/ilas_site_assistant.settings.yml`
  - `web/sites/default/settings.php`

### CLAIM-214
- Claim: TOVR-08 adds a repo-owned override-aware runtime truth helper:
  `ilas:runtime-truth` plus `RuntimeTruthSnapshotBuilder` now emit sanitized
  stored-versus-effective JSON, and canonical docs/tests were updated so
  `VC-RUNTIME-*` uses the helper instead of raw `config:get` or ad hoc
  `php:eval` snapshots.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Commands/RuntimeTruthCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`
  - `web/modules/custom/ilas_site_assistant/drush.services.yml`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthSnapshotBuilderTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthDocumentationGuardTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md`

### CLAIM-215
- Claim: Local post-edit TOVR-08 verification passed on 2026-03-17:
  `ddev drush ilas:runtime-truth` emitted the expected sanitized divergence
  report, `/assistant` HTML still exposed the expected browser observability
  markers, and local `ilas:sentry-probe` plus direct `ilas:langfuse-probe`
  still succeeded. Pantheon post-change helper execution remains
  deployment-gated because `dev` / `test` / `live` are still serving pre-TOVR-08
  code and return `Command "ilas:runtime-truth" is not defined`, although the
  predeploy browser markers and Langfuse stored-versus-effective baseline were
  rechecked successfully.
- Evidence:
  - `docs/aila/runtime/tovr-08-runtime-truth-verification.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/SentryProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.routing.yml`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantDiagnosticsAccessCheckTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Functional/AssistantApiFunctionalTest.php`
  - `docs/aila/current-state.md`
  - `docs/aila/runbook.md`
  - `docs/aila/risk-register.md`

---

## TOVR-09 Pinecone Environment Inventory (2026-03-17)

### CLAIM-216
- Claim: TOVR-09 reran the canonical runtime-truth checks on 2026-03-17 and
  confirmed current effective Pinecone/vector state across all sampled
  environments: `ilas:runtime-truth` now executes successfully on Pantheon
  `dev` / `test` / `live`, Pinecone key presence is `true` in `local` / `dev`
  / `test` / `live`, and `vector_search.enabled` remains `false` in effective
  runtime for all four sampled environments.
- Evidence:
  - `docs/aila/runtime/tovr-09-pinecone-inventory.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/RuntimeTruthCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`
  - `web/sites/default/settings.php`

### CLAIM-217
- Claim: TOVR-09 proves the hosted Pinecone stack is provisioned and queryable
  while exposing real local drift: `dev` / `test` / `live` all report enabled
  lexical + vector Search API indexes, fully populated vector trackers, and
  successful read-only sample vector searches, while `local` currently shows
  only `content` plus the two vector indexes, pending `ilas_site_assistant`
  updates `10008` / `10009` / `10010`, drift on
  `ilas_site_assistant.settings` and `key.key.gemini_api_key`, and both local
  vector sample queries failing with the AI provider `ProviderProxy`
  "unregistered callers" error.
- Evidence:
  - `docs/aila/runtime/tovr-09-pinecone-inventory.txt`
  - `config/search_api.server.pinecone_vector_faq.yml`
  - `config/search_api.server.pinecone_vector_resources.yml`
  - `config/search_api.index.faq_accordion_vector.yml`
  - `config/search_api.index.assistant_resources_vector.yml`
  - `config/key.key.gemini_api_key.yml`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.install`

### CLAIM-218
- Claim: Effective retrieval/vector configuration is currently aligned across
  sampled hosted environments: `retrieval.*` resolves to
  `faq_accordion`, `assistant_resources`, `content`, `faq_accordion_vector`,
  and `assistant_resources_vector`, while `vector_search.*` remains
  `enabled=false`, `fallback_threshold=2`, `min_vector_score=0.7`,
  `score_normalization_factor=100`, and `min_lexical_score=0`.
- Evidence:
  - `docs/aila/runtime/tovr-09-pinecone-inventory.txt`
  - `config/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RetrievalConfigurationService.php`

### CLAIM-219
- Claim: Current vector usage remains lexical-first and config-gated:
  `FaqIndex` and `ResourceFinder` only supplement Search API lexical results
  with vector results when `vector_search.enabled` is true and lexical results
  are sparse or low quality, and the live callers are the early retrieval path,
  public suggest/FAQ endpoints, FAQ intent path, forms/guides/resources
  branches, same-area follow-up resource branch, and the final FAQ/resource
  fallback branch in `AssistantApiController`.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`

### CLAIM-220
- Claim: Current blockers to live Pinecone enablement are not missing hosted
  secrets or missing hosted vector indexes; they are the runtime gate
  (`vector_search.enabled=false` everywhere sampled), real local environment
  drift, and the still-open later readiness work for index integrity,
  retrieval correctness, and controlled non-live enablement captured in
  `TOVR-10`, `TOVR-11`, `TOVR-12`, backlog item `RET-2`, and the production
  audit's Pinecone readiness notes.
- Evidence:
  - `docs/aila/runtime/tovr-09-pinecone-inventory.txt`
  - `docs/assistant_audit_backlog.md`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md`
  - `web/modules/custom/ilas_site_assistant/PRODUCTION_AUDIT_2026.md`

---

## TOVR-10 Pinecone Index Integrity and Refresh Readiness (2026-03-17)

### CLAIM-221
- Claim: TOVR-10 proves the hosted Pinecone vector indexes are currently
  structurally valid and populated on `dev` / `test` / `live`, while `local`
  remains drifted: active `retrieval` config resolves to `null`, lexical
  indexes are absent locally, pending updates `10008` / `10009` / `10010`
  remain, and both local direct vector queries still fail with the
  `ProviderProxy` unregistered-callers error.
- Evidence:
  - `docs/aila/runtime/tovr-10-pinecone-index-integrity.txt`
  - `config/search_api.server.pinecone_vector_faq.yml`
  - `config/search_api.server.pinecone_vector_resources.yml`
  - `config/search_api.index.faq_accordion_vector.yml`
  - `config/search_api.index.assistant_resources_vector.yml`
  - `web/modules/custom/ilas_site_assistant/src/Service/RetrievalConfigurationService.php`

### CLAIM-222
- Claim: TOVR-10 proves Search API status and hygiene-service expectations are
  only partially aligned across hosted environments: retrieval config is
  healthy and tracker backlog is zero on `dev` / `test` / `live`, but the final
  post-edit cadence check shows `dev` is overdue, `test` is due but not
  overdue, and only `live` is clearly non-overdue. Local still shows a
  structurally compliant but stale/overdue hygiene snapshot that does not
  rescue the degraded active retrieval configuration.
- Evidence:
  - `docs/aila/runtime/tovr-10-pinecone-index-integrity.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RetrievalConfigurationService.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorIndexHygieneServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RetrievalConfigurationServiceTest.php`

### CLAIM-223
- Claim: TOVR-10 timed the direct vector probes and classified timeout handling
  as still unproven for enablement: hosted sample queries returned in roughly
  `4.59s` to `5.79s`, local failures returned in `1.57s` to `2.27s`, and repo
  code only proves graceful exception fallback plus post-failure backoff, not a
  repo-owned Pinecone transport timeout. `dev` and `test` resource probes also
  surfaced untranslated-entity load warnings that count as hygiene defects.
- Evidence:
  - `docs/aila/runtime/tovr-10-pinecone-index-integrity.txt`
  - `web/modules/custom/ilas_site_assistant/config/install/ilas_site_assistant.settings.yml`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchMergeTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`

### CLAIM-224
- Claim: TOVR-10 concludes the Pinecone index layer is not yet ready for
  enablement. Hosted incremental refresh looks operational in the current
  steady state only in part: `live` is healthy, `test` is due, and `dev` is
  already overdue. Local refresh proof is blocked by drift, hosted full rebuild
  success remains unverified under the prompt's read-only constraint, and
  timeout / degraded Pinecone behavior is still not proven acceptable.
- Evidence:
  - `docs/aila/runtime/tovr-10-pinecone-index-integrity.txt`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md`
  - `docs/aila/runbook.md`
  - `web/modules/custom/ilas_site_assistant/PRODUCTION_AUDIT_2026.md`

## TOVR-11 Pinecone Retrieval Integration Hardening (2026-03-17)

### CLAIM-225
- Claim: TOVR-11 hardens the application-layer vector retrieval path in both
  `FaqIndex` and `ResourceFinder`: each service now computes an explicit
  lexical-vs-vector decision map before querying, keeps vector retrieval
  supplement-only, and stores vector backoff in cache with separate FAQ and
  resource keys.
- Evidence:
  - `docs/aila/runtime/tovr-11-pinecone-retrieval-integration.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`

### CLAIM-226
- Claim: TOVR-11 proves degraded or over-budget vector outcomes no longer merge
  into lexical results and no longer populate the normal 5-minute query cache,
  while healthy and policy-skipped outcomes remain cacheable. The expanded unit
  coverage also proves trigger reasons (`disabled`, `sufficient_lexical`,
  `sparse_lexical`, `low_quality_lexical`) and cross-request backoff behavior.
- Evidence:
  - `docs/aila/runtime/tovr-11-pinecone-retrieval-integration.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorSearchMergeTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`

### CLAIM-227
- Claim: TOVR-11 adds Pinecone query-only timeout controls
  (`query_connect_timeout_seconds=1.0`,
  `query_request_timeout_seconds=2.0`) across install config, active config,
  schema, admin form, service wiring, and a timeout-aware Saloon client used
  only by `Pinecone::query()`.
- Evidence:
  - `docs/aila/runtime/tovr-11-pinecone-retrieval-integration.txt`
  - `web/modules/contrib/ai_vdb_provider_pinecone/config/install/ai_vdb_provider_pinecone.settings.yml`
  - `config/ai_vdb_provider_pinecone.settings.yml`
  - `web/modules/contrib/ai_vdb_provider_pinecone/config/schema/ai_vdb_provider_pinecone.schema.yml`
  - `web/modules/contrib/ai_vdb_provider_pinecone/src/Form/PineconeConfigForm.php`
  - `web/modules/contrib/ai_vdb_provider_pinecone/src/Pinecone.php`
  - `web/modules/contrib/ai_vdb_provider_pinecone/src/QueryTimeoutPineconeClient.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PineconeQueryTimeoutContractTest.php`

### CLAIM-228
- Claim: TOVR-11 restores broad validation (`VC-PURE`, `VC-UNIT`) by removing
  the remaining raw `@message` placeholders from `AssistantReportController`,
  but the final retrieval verdict remains `Partially Fixed`: after cache
  rebuild, local direct vector queries still fail with the `ProviderProxy`
  unregistered-caller identity error, and embeddings-side timeout governance
  still depends on the shared/global `ai.settings.request_timeout`.
- Evidence:
  - `docs/aila/runtime/tovr-11-pinecone-retrieval-integration.txt`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantReportController.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SearchAnalyticsReportContractTest.php`
  - `web/modules/custom/ilas_site_assistant/PRODUCTION_AUDIT_2026.md`

## TOVR-12 Pinecone Non-Live Enablement (2026-03-17)

### CLAIM-229
- Claim: TOVR-12 completes the repo-side non-live rollout controls needed for
  Pinecone enablement without changing exported enablement config: vector
  enablement remains runtime-only in `settings.php`, `live` is still
  hard-forced off, the assistant settings form still coerces `live` back to
  `false`, promptfoo contract metadata now reports lexical/vector provenance
  counts, and the repo-owned smoke helper can emit per-query JSON summaries for
  the fixed provenance prompts.
- Evidence:
  - `docs/aila/runtime/tovr-12-pinecone-non-live-enablement.txt`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`
  - `promptfoo-evals/lib/ilas-live-shared.js`
  - `scripts/ci/run-vector-provenance-smoke.js`

### CLAIM-230
- Claim: TOVR-12 repairs local parity and proves hosted non-live enablement:
  local now has successful direct vector queries again, Pantheon `dev` reports
  release `1d0561d` with stored `vector_search.enabled=false` versus effective
  `true`, and Pantheon `test` reports release `test_160` with the same stored
  versus effective split. In both hosted non-live environments, retrieval
  health and vector-index hygiene remain `healthy` after enablement.
- Evidence:
  - `docs/aila/runtime/tovr-12-pinecone-non-live-enablement.txt`
  - `config/ai_vdb_provider_pinecone.settings.yml`
  - `web/modules/custom/ilas_site_assistant/src/Service/RetrievalConfigurationService.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php`

### CLAIM-231
- Claim: TOVR-12 identifies and fixes the `test`-specific rollout bug in
  `settings.php`: `dev` / `test` now check
  `private://ilas-vector-search-enabled.txt` whenever vector search is still
  effectively disabled, instead of only when the hosted secret is absent. This
  removes the prior failure mode where a falsey site-level secret masked the
  env override and bypassed the file fallback. After deploy, `test` retained a
  truthy private flag file and `pantheon_get_secret('ILAS_VECTOR_SEARCH_ENABLED')`
  returned `1`, so the active verified channel ended up being the secret path
  while the private file remains a rollbackable fallback.
- Evidence:
  - `docs/aila/runtime/tovr-12-pinecone-non-live-enablement.txt`
  - `web/sites/default/settings.php`
  - `docs/env-vars.md`
  - `docs/aila/runbook.md`

### CLAIM-232
- Claim: TOVR-12 proves the current post-enable retrieval behavior is still
  lexical-first on non-live: the fixed eviction-notices prompt now shows mixed
  `faq_lexical` / `faq_vector` provenance on both hosted `dev` and `test`,
  while the lexical-control prompts continue to return navigate/clarify
  outcomes. The remaining quality gap is narrower and explicit: prompts 2 / 3
  still do not expose strong vector provenance, so enablement is proven but
  recall/relevance improvement is not yet uniformly demonstrated across all
  fixed prompts.
- Evidence:
  - `docs/aila/runtime/tovr-12-pinecone-non-live-enablement.txt`
  - `promptfoo-evals/lib/ilas-live-shared.js`
  - `scripts/ci/run-vector-provenance-smoke.js`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`

## TOVR-13 Pinecone Live Readiness Review (2026-03-17)

### CLAIM-233
- Claim: TOVR-13 closes the live-readiness investigation with the verdict
  `Blocked with explicit evidence`, records the eight-gate checklist, and
  enumerates exact prerequisites before any future live vector rollout.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md`
  - `docs/aila/runbook.md`
  - `docs/aila/roadmap.md`

### CLAIM-234
- Claim: Current hosted `live` runtime truth is no longer ambiguous: release
  `live_148` still reports `vector_search.enabled=false`, Pinecone/Langfuse/
  Sentry effective config present, `debug_metadata_force_disable=true`, and
  `diagnostics_token_present=false`.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`

### CLAIM-235
- Claim: Hosted `live` Pinecone readiness is infrastructurally healthy even
  though rollout approval is blocked: both live vector indexes are fully
  indexed/query-ready, retrieval configuration is `healthy`, and the current
  vector-index hygiene snapshot is `healthy` with no drift or backlog.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/RetrievalConfigurationService.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php`

### CLAIM-236
- Claim: TOVR-13 re-verifies live observability capture on current hosted code:
  fresh live Sentry probe events still land in project `php`, current live
  Sentry issues are queryable through the Sentry API, and fresh direct
  Langfuse ingestion still returns HTTP `207`.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/js/observability.js`

### CLAIM-237
- Claim: Repo-side observability is strengthened for the eventual live rollout:
  `FaqIndex` and `ResourceFinder` now buffer privacy-safe retrieval telemetry,
  and `AssistantApiController` adds vector-specific Langfuse trace metadata
  (`vector_enabled_effective`, `vector_attempted`, `vector_status`,
  `vector_result_count`, `lexical_result_count`, `source_classes`,
  `degraded_reason`, `retrieval_operations`) without changing the public API
  response contract.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`

### CLAIM-238
- Claim: TOVR-13 identifies the current hard blockers to live enablement as
  prompt-level quality proof gaps on prompts 2/3, missing positive live
  diagnostics-token monitoring, the failing latest `master` Quality Gate run
  `23218168501`, and embeddings-side timeout governance that still depends on
  the shared/global `ai.settings.request_timeout`.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `.github/workflows/quality-gate.yml`
  - `promptfoo-evals/promptfooconfig.yaml`
  - `config/ai.settings.yml`

## TOVR-14 AI Provider Footprint Rationalization (2026-03-17)

### CLAIM-239
- Claim: TOVR-14 reduces the enabled AI/provider module footprint to the
  minimum currently required for Pinecone-backed vector search:
  `ai`, `ai_search`, `ai_vdb_provider_pinecone`, `gemini_provider`, and `key`
  remain enabled, while dormant `ai_provider_google_vertex`, `ai_seo`, and
  `metatag_ai` are uninstalled and their exported config is removed.
- Evidence:
  - `docs/aila/runtime/tovr-14-ai-provider-footprint-rationalization.txt`
  - `config/core.extension.yml`
  - `config/search_api.server.pinecone_vector_faq.yml`
  - `config/search_api.server.pinecone_vector_resources.yml`
  - `config/ai_vdb_provider_pinecone.settings.yml`
  - `config/key.key.pinecone_api_key.yml`
  - `web/modules/contrib/ai/modules/ai_search/src/Plugin/search_api/backend/SearchApiAiSearchBackend.php`
  - `web/modules/contrib/ai_seo/src/AiSeoAnalyzer.php`
  - `web/modules/contrib/metatag_ai/src/Plugin/GenerateMetatag.php`

### CLAIM-240
- Claim: Local post-change verification still proves the vector path and
  assistant behavior work after the footprint cleanup: `ilas:runtime-truth`
  stays healthy, Pinecone Search API server/index inventory remains enabled and
  populated, focused PHPUnit coverage stays green, and local assistant smoke
  preserves the same navigation/clarify/office behavior observed before the
  cleanup.
- Evidence:
  - `docs/aila/runtime/tovr-14-ai-provider-footprint-rationalization.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Tovr14AiProviderFootprintContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ConfigCompletenessDriftTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthSnapshotBuilderTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthDocumentationGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/GeminiRuntimeCredentialGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/PineconeQueryTimeoutContractTest.php`

### CLAIM-241
- Claim: TOVR-14 originally reduced the enabled AI/provider footprint to the
  minimum proven vector stack while leaving the dormant custom Vertex runtime
  path as a temporary residual; the 2026-04-15 Cohere-first transition later
  retired that custom assistant Vertex surface from `settings.php` and
  `LlmEnhancer`.
- Evidence:
  - `docs/aila/runtime/tovr-14-ai-provider-footprint-rationalization.txt`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LlmEnhancer.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VertexRuntimeCredentialGuardTest.php`

### CLAIM-242
- Claim: TOVR-14 captures hosted pre-change `dev` / `test` / `live` Pinecone
  and assistant baselines from TOVR-09/TOVR-13, but marks hosted post-change
  verification `Unverified` because no deploy occurred in this prompt.
- Evidence:
  - `docs/aila/runtime/tovr-14-ai-provider-footprint-rationalization.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/aila/risk-register.md`

## TOVR-15 Privacy and Analytics Boundary Review (2026-03-18)

### CLAIM-243
- Claim: TOVR-15 applies a deny-by-default assistant GA policy in repo code:
  assistant widget telemetry no longer pushes to `window.dataLayer`, and theme
  preprocessing suppresses GA bootstrap on route `ilas_site_assistant.page`
  even when `google_tag_id` is present. Local post-change runtime proof shows
  `/assistant` rendering only Sentry/browser observability markers, while
  hosted `live` remains explicitly `repo remediated / deployment pending`
  because the currently deployed public `/assistant` page still shows the old
  GA bootstrap until the next release.
- Evidence:
  - `docs/aila/runtime/tovr-15-privacy-analytics-boundaries.txt`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js`
  - `web/themes/custom/b5subtheme/b5subtheme.theme`
  - `web/modules/custom/ilas_site_assistant/tests/js/assistant-widget-hardening.test.js`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityBrowserAssetContractTest.php`
  - `docs/aila/current-state.md`

### CLAIM-244
- Claim: Runtime truth now separates sitewide GA tag presence from assistant
  page expectations by recording `browser_expected.google_analytics`
  `assistant_page_suppressed=true`,
  `assistant_page_loader_expected=false`, and
  `assistant_page_data_layer_expected=false`, so `/assistant` HTML sampling is
  the authoritative proof for assistant-route GA suppression even when a
  non-assistant `live` page still carries sitewide GA.
- Evidence:
  - `docs/aila/runtime/tovr-15-privacy-analytics-boundaries.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthSnapshotBuilderTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthDocumentationGuardTest.php`
  - `docs/aila/runbook.md`
  - `docs/aila/tooling-observability-vector-remediation-prompt-pack.md`

### CLAIM-245
- Claim: TOVR-15 documents an explicit telemetry allow/deny policy: Drupal DB
  analytics/conversation storage remains allowed and metadata-only inside
  Drupal-controlled boundaries; Sentry and Langfuse remain allowed only through
  their existing minimized/scrubbed payload contracts; assistant GA4/dataLayer
  export is denied; dormant New Relic browser telemetry remains denied; and
  in-browser assistant custom events are allowed only as transient internal
  signals that feed minimized observability handlers.
- Evidence:
  - `docs/aila/runtime/tovr-15-privacy-analytics-boundaries.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/AnalyticsLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/SentryOptionsSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfusePayloadContract.php`
  - `web/modules/custom/ilas_site_assistant/js/observability.js`
  - `docs/aila/risk-register.md`

## TOVR-16 Final Consolidation Roadmap (2026-03-18)

### CLAIM-246
- Claim: Fresh TOVR-16 GitHub history reruns supersede the stale TOVR-13
  protected-branch run reference: the latest `master` Quality Gate run is now
  `23225344665` on 2026-03-18, and it failed because `Promptfoo Gate` failed
  while `PHPUnit Quality Gate` passed.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `.github/workflows/quality-gate.yml`

### CLAIM-247
- Claim: TOVR-16 narrows the Sentry/observability release history gap with
  fresh evidence: GitHub Actions now includes a successful `Observability
  Release` run `23165713689` on 2026-03-16 after the earlier failed run
  `23164126480`, so the remaining Sentry release gap is browser JS
  de-minification usefulness rather than failed-only workflow history.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `.github/workflows/observability-release.yml`
  - `scripts/observability/sentry-release.sh`

### CLAIM-248
- Claim: Fresh TOVR-16 runtime-truth reruns on 2026-03-18 show the current
  Pinecone/diagnostics posture directly rather than by inheritance: `local`,
  `dev`, and `test` now report effective `vector_search.enabled=true`, `live`
  remains `false` on release `live_149`, and `diagnostics_token_present=false`
  in all sampled environments.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `web/sites/default/settings.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`

### CLAIM-249
- Claim: TOVR-16 closes the prior TOVR-15 assistant-route live deploy gap with
  fresh rendered runtime proof: sampled `/assistant` pages on `local`, `dev`,
  `test`, and `live` no longer emit `googletagmanager`, `dataLayer`, or
  `gtag()` markers, while sitewide live GA outside `/assistant` remains a
  separate policy surface.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `web/themes/custom/b5subtheme/b5subtheme.theme`
  - `web/modules/custom/ilas_site_assistant/js/assistant-widget.js`
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`

### CLAIM-250
- Claim: TOVR-16 consolidates TOVR-01..15 plus fresh 2026-03-18 reruns into an
  implementation-ready roadmap and carries forward only the still-open blockers:
  Sentry browser JS source-map usefulness, hosted Langfuse queued/vector-field
  proof, diagnostics-token versus authenticated drush-monitoring standard,
  green replacement `master` gate, prompts 2 / 3 live-quality acceptance,
  embeddings-timeout separation, long-run cron/queue observation, and the
  dormant runtime-only Vertex surface.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/risk-register.md`

### CLAIM-251
- Claim: TOVR-16 records an explicit phased remediation/dependency plan:
  Phase 1 closes observability truth gaps, Phase 2 closes live Pinecone rollout
  blockers, and Phase 3 reduces residual surface or captures optional expansion
  work such as stale New Relic secret retirement and dormant Vertex-path
  removal decisions.
- Evidence:
  - `docs/aila/runtime/tovr-16-final-consolidation-roadmap.txt`
  - `docs/aila/roadmap.md`
  - `docs/aila/runbook.md`

## AFRP-01 FAQ Language Isolation Remediation (2026-03-18)

### CLAIM-252
- Claim: AFRP-01 baseline verification showed that wrong-language FAQ answers
  were not caused by a missing lexical FAQ index: `faq_accordion` was
  configured and enabled in `local`, `dev`, `test`, and `live`, while sampled
  English `eviction` probes were English-only on `dev` / `test` but leaked
  translated parent URLs on `local` and deployed `live`.
- Evidence:
  - `docs/aila/runtime/afrp-01-faq-language-isolation.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/runbook.md`

### CLAIM-253
- Claim: AFRP-01 fixes FAQ language isolation in `FaqIndex` by validating
  same-language scope from resolved parent URL plus parent-node language when
  available, and by failing closed when that language cannot be proved.
- Evidence:
  - `docs/aila/runtime/afrp-01-faq-language-isolation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`

### CLAIM-254
- Claim: AFRP-01 applies the same-language gate across every active FAQ branch
  that could otherwise leak translated results: lexical search, vector
  supplementation, legacy fallback, `getById()`, and category aggregation.
  New pure-unit regression coverage fails on mixed-language FAQ results,
  cross-language FAQ IDs, and foreign-language category labels.
- Evidence:
  - `docs/aila/runtime/afrp-01-faq-language-isolation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/FaqIndex.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/FaqLanguageIsolationTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/DependencyFailureDegradeContractTest.php`

### CLAIM-255
- Claim: AFRP-01 post-change verification proves local same-language FAQ
  behavior (`FaqIndex->search("eviction", 5)` English-only, English-only FAQ
  categories, cross-language FAQ ID returns `404`), while hosted post-change
  verification remains deployment-gated: sampled `dev` / `test` current runtime
  stays English-safe for the tested query, and deployed `live` still shows the
  pre-fix mixed-language leak until this code ships there.
- Evidence:
  - `docs/aila/runtime/afrp-01-faq-language-isolation.txt`
  - `docs/aila/current-state.md`

## AFRP-02 Runtime Truth Remediation (2026-03-18)

### CLAIM-256
- Claim: AFRP-02 expands the canonical runtime-truth helper and admin report so
  stored-versus-effective runtime proof now covers assistant message/read/session
  limits, conversation-logging invariants, retrieval IDs plus runtime-only
  LegalServer URL health, LLM readiness/cost-control config, Voyage readiness,
  and the prior observability surfaces without exposing secrets.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeTruthSnapshotBuilder.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantReportController.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ConversationLogger.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/AssistantReadEndpointGuard.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/VoyageReranker.php`
  - `web/modules/custom/ilas_site_assistant/ilas_site_assistant.services.yml`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthSnapshotBuilderTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LoggerInjectionContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantReadEndpointGuardTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VoyageRerankerContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SearchAnalyticsReportContractTest.php`

### CLAIM-257
- Claim: AFRP-02 updates canonical docs so override-prone assistant settings use
  `VC-RUNTIME-LOCAL-SAFE` / `VC-RUNTIME-PANTHEON-SAFE` and `ilas:runtime-truth`
  as the safe runtime proof path, while `config:get` on assistant settings is
  explicitly downgraded to storage-only historical evidence.
- Evidence:
  - `docs/aila/runbook.md`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeTruthDocumentationGuardTest.php`

### CLAIM-258
- Claim: AFRP-02 archives a 2026-03-18 stored-versus-effective matrix showing
  current divergence on `vector_search.enabled` (`local` / `dev` / `test` true,
  `live` false), `langfuse.enabled` (effective `true` everywhere sampled), live
  `google_tag_id` presence, and `diagnostics_token_present=false` across all
  sampled environments.
- Evidence:
  - `docs/aila/runtime/afrp-02-runtime-truth-remediation.txt`

## AFRP-03 Langfuse Trust Reproof (2026-03-19)

### CLAIM-259
- Claim: AFRP-03 adds two missing operator-facing trust surfaces without
  widening the privacy boundary: a sanitized `ilas:langfuse-lookup <trace_id>`
  command for account-side proof and explicit queue/export outcome counters on
  `ilas:langfuse-status` covering `drop_max_depth`, `discard_*`,
  `send_partial_207`, `send_success`, and `retryable_suspend`.
- Evidence:
  - `docs/aila/runtime/afrp-03-langfuse-trust-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTraceLookupService.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseLookupCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseStatusCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/QueueHealthMonitor.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseTraceLookupServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseLookupCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseStatusCommandsOutputTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QueueHealthMonitorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseTerminateSubscriberTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseExportWorkerTest.php`

### CLAIM-260
- Claim: AFRP-03 local verification proves trustworthy Langfuse signal rather
  than transport acceptance alone: fresh local direct, queued, and real
  assistant request traces all resolve account-side via sanitized lookup, local
  `sample_rate=1` and `timeout=5` are confirmed from runtime truth/status, and
  local queue-loss drills explicitly record both max-depth drops and stale-item
  discards while preserving the metadata-only payload boundary.
- Evidence:
  - `docs/aila/runtime/afrp-03-langfuse-trust-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfusePayloadContract.php`

### CLAIM-261
- Claim: AFRP-03 closes the current hosted Langfuse trace-proof gap on
  2026-03-19 without relying on inherited TOVR output: fresh Pantheon
  `dev`/`test`/`live` direct probes and queued probes all resolve account-side,
  and one hosted `live` real request trace resolves account-side with the
  expected vector/request metadata fields. The remaining hosted gap is deployment
  of the AFRP-03 lookup/counter surfaces, not missing current trace evidence.
- Evidence:
  - `docs/aila/runtime/afrp-03-langfuse-trust-remediation.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/risk-register.md`

### CLAIM-262
- Claim: AFRP-03 retains the custom Langfuse exporter instead of migrating to
  `dropsolid/langfuse-php-sdk`, because the current repo exporter now provides
  explicit queue-loss accounting and sanitized lookup proof while preserving the
  metadata-only privacy contract and Drupal queue semantics, and the bundled SDK
  does not provide a proven reduction in those risks.
- Evidence:
  - `docs/aila/runtime/afrp-03-langfuse-trust-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfusePayloadContract.php`
  - `vendor/dropsolid/langfuse-php-sdk/src/DTO/TraceConfig.php`
  - `vendor/dropsolid/langfuse-php-sdk/src/Services/Tracing.php`

### CLAIM-263
- Claim: AFRP-09 eliminates the misleading `ilas:langfuse-probe` guard messages
  that told operators to "Set langfuse.enabled=true" when Langfuse was disabled,
  replacing them with messages that reference secret presence and suggest
  `ilas:langfuse-status` for the full stored-vs-effective picture.
- Evidence:
  - `docs/aila/runtime/afrp-09-langfuse-operator-truth.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php`

### CLAIM-264
- Claim: AFRP-09 adds a `--diagnose` option to `ilas:langfuse-probe` that prints
  a readiness JSON report (verdict, stored/effective state, credential presence,
  environment, sample rate, queue health, export outcomes, and actionable
  suggestion) without sending any probe or leaking secrets.
- Evidence:
  - `docs/aila/runtime/afrp-09-langfuse-operator-truth.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php`

### CLAIM-265
- Claim: AFRP-09 adds per-request resolution logging to `LangfuseTracer::isEnabled()`
  so operators can see in Drupal logs why Langfuse tracing is disabled for a given
  request (config_disabled, credentials_absent) at info level, or probabilistic
  sampling decisions (sampled_out, active) at debug level, without leaking secrets.
- Evidence:
  - `docs/aila/runtime/afrp-09-langfuse-operator-truth.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/LangfuseTracer.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseTracerTest.php`

### CLAIM-266
- Claim: AFRP-12 defines a formal observability-proof taxonomy with 7 named levels
  (L0:Unverified through L6:Ownership) separating transport reachability from
  trustworthy signal coverage. The taxonomy is implemented as frozen constants in
  `ObservabilityProofTaxonomy.php` with `TOOL_MAX_PROOF` ceilings per tool and
  `CLAIM_MIN_PROOF` minimums per report claim class, enforced by contract tests
  in `ObservabilityProofTaxonomyTest.php`.
- Evidence:
  - `docs/aila/runtime/afrp-12-observability-proof-standard.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/ObservabilityProofTaxonomy.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityProofTaxonomyTest.php`

### CLAIM-267
- Claim: AFRP-12 updates Sentry and Langfuse probe commands to emit their achievable
  proof level in output, preventing operators and reports from conflating transport
  success with account-side signal coverage. Sentry probe declares L1:Transport,
  Langfuse direct probe declares L3:PayloadAcceptance, and Langfuse queued probe
  declares L2:QueueDrain. Error paths and diagnose mode declare L0:Unverified.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Commands/SentryProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityProofTaxonomyTest.php`

### CLAIM-268
- Claim: AFRP-12 contract tests enforce that report claims of "operational" require
  L4:AccountSide proof minimum and "fully_operationalized" requires L6:Ownership
  proof, preventing future proof-level inflation. Tests also verify probe commands
  reference their declared taxonomy ceiling in source code and that documentation
  artifacts (runbook, current-state, evidence-index) reference the proof taxonomy.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityProofTaxonomyTest.php`
  - `web/modules/custom/ilas_site_assistant/src/Service/ObservabilityProofTaxonomy.php`

## AFRP-14 Resource Language Isolation Remediation (2026-03-25)

### CLAIM-269
- Claim: AFRP-14 identifies three ResourceFinder legacy fallback paths lacking
  language isolation: `findByTypeLegacy()`, `findByTopic()`, and
  `findByServiceArea()`. All three use `loadLegacyResourceCandidates()` which
  queried nodes without a `langcode` condition and returned results without
  URL-based language validation.
- Evidence:
  - `docs/aila/runtime/afrp-14-language-isolation-fallback-retrieval.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`

### CLAIM-270
- Claim: AFRP-14 fixes resource language isolation with defense-in-depth:
  a query-level `langcode` condition in `loadLegacyResourceCandidates()` and
  a `filterResourcesByCurrentLanguage()` post-filter in each of the three
  calling methods. This mirrors the FaqIndex AFRP-01 pattern.
- Evidence:
  - `docs/aila/runtime/afrp-14-language-isolation-fallback-retrieval.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`

### CLAIM-271
- Claim: AFRP-14 also closes a subtle injection vector where `findByTopic()`
  (called from `findByTypeSearchApi()` at line 826 for sparse-result topic boost)
  could inject unfiltered foreign-language resources into an otherwise
  language-safe lexical Search API flow.
- Evidence:
  - `docs/aila/runtime/afrp-14-language-isolation-fallback-retrieval.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/ResourceFinder.php`

### CLAIM-272
- Claim: AFRP-14 pure-unit regression coverage (6 tests, 9 assertions) proves
  that cross-language resource leakage is caught in all three legacy paths and
  that all-foreign-language inputs return empty results (fail closed). Full
  unit suite (2486 tests) passes with no regressions.
- Evidence:
  - `docs/aila/runtime/afrp-14-language-isolation-fallback-retrieval.txt`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ResourceLanguageIsolationTest.php`

## AFRP-16 Runtime Diagnostics Hardening (2026-03-25)

### CLAIM-273
- Claim: `RuntimeDiagnosticsMatrixBuilder` produces a unified, machine-checkable
  JSON artifact combining runtime truth, retrieval health, credential presence,
  and AFRP-12 proof-level annotations so operators can answer "is this
  environment healthy, and what proof do I have?" from a single command
  (`ilas:runtime-diagnostics`).
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/RuntimeDiagnosticsMatrixBuilder.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/RuntimeDiagnosticsCommands.php`
  - `docs/aila/runtime/afrp-16-runtime-diagnostics-hardening.txt`

### CLAIM-274
- Claim: The diagnostics matrix output schema is contract-locked by 14 unit
  tests (653+ assertions) covering top-level keys, row shape, assertion values,
  proof-level validity, secret leak prevention, credential boolean-only
  invariant, feature-gate skip semantics, missing-required-index fail semantics,
  and healthy-state zero-fail invariant.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeDiagnosticsMatrixContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityProofTaxonomyTest.php`

### CLAIM-275
- Claim: `ObservabilityProofTaxonomy` extended with AFRP-16 constants:
  `TOOL_RUNTIME_DIAGNOSTICS` (ceiling L0:Unverified), `FACT_CATEGORIES`
  (7 categories), and four `ASSERTION_*` constants. All constants are
  contract-tested and referenced by the diagnostics command source.
- Evidence:
  - `web/modules/custom/ilas_site_assistant/src/Service/ObservabilityProofTaxonomy.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/ObservabilityProofTaxonomyTest.php`

## AFRP-17 Langfuse Queue-Loss Operationalization (2026-03-25)

### CLAIM-276
- Claim: AFRP-17 upgrades Langfuse queue-loss accounting from raw occurrence
  counters to structured operator-facing state. `QueueHealthMonitor` now tracks
  per-outcome aggregate queue-item/event totals, classifies outcomes by policy
  (`alertable_loss`, `informational_loss`, `retry_only`, `success`), exposes
  `action_required`, and adds explicit terminate-side enqueue-failure
  accounting (`drop_enqueue_failure`) without widening the payload boundary or
  adding a dead-letter queue.
- Evidence:
  - `docs/aila/runtime/afrp-17-langfuse-queue-loss-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/QueueHealthMonitor.php`
  - `web/modules/custom/ilas_site_assistant/src/EventSubscriber/LangfuseTerminateSubscriber.php`
  - `web/modules/custom/ilas_site_assistant/src/Plugin/QueueWorker/LangfuseExportWorker.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QueueHealthMonitorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseTerminateSubscriberTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseExportWorkerTest.php`

### CLAIM-277
- Claim: AFRP-17 makes Langfuse queue loss operator-actionable across repo-owned
  surfaces. `SloAlertService` now emits cooldowned warnings for new alertable
  loss outcomes, `ilas:langfuse-status` and `ilas:langfuse-probe --diagnose`
  expose the structured export summary, `/assistant/api/health` and
  `/assistant/api/metrics` expose the same summary under `queue.export`, and
  the admin report includes action-required plus loss totals while preserving
  top-level health degradation based only on queue depth/age.
- Evidence:
  - `docs/aila/runtime/afrp-17-langfuse-queue-loss-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/SloAlertService.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseStatusCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Commands/LangfuseProbeCommands.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantApiController.php`
  - `web/modules/custom/ilas_site_assistant/src/Controller/AssistantReportController.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseStatusCommandsOutputTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerQueueLossSurfaceTest.php`

### CLAIM-278
- Claim: AFRP-17 validation proves the new queue-loss contract locally. The
  targeted PHPUnit suite and full `VC-PURE`/`VC-UNIT` runs pass, and a clean
  local stale-item drill (`langfuse.max_item_age_seconds=1`, synthetic queued
  batch, `queue:run`) records `discard_stale` with `queue_items=1`,
  `event_count=1`, `lost_event_count=1`, and `action_required=true`. Exact
  local `ilas:langfuse-status` / `ilas:langfuse-probe --diagnose` reruns now
  succeed after follow-up hardening isolated
  `runtime_diagnostics_commands` from missing-builder bootstrap failures.
- Evidence:
  - `docs/aila/runtime/afrp-17-langfuse-queue-loss-remediation.txt`
  - `web/modules/custom/ilas_site_assistant/src/Commands/RuntimeDiagnosticsCommands.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/QueueHealthMonitorTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseExportWorkerTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseTerminateSubscriberTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SloAlertServiceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseStatusCommandsOutputTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/LangfuseProbeCommandTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/AssistantApiControllerQueueLossSurfaceTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/RuntimeDiagnosticsCommandsTest.php`

## TOVR-17 Pinecone Live Runtime-Toggle Enablement (2026-04-21)

### CLAIM-279
- Claim: TOVR-17 refreshes the repo-side live Pinecone contract so `live` is
  now eligible for the existing runtime-only `ILAS_VECTOR_SEARCH_ENABLED`
  toggle without changing exported `vector_search.enabled=false`.
- Evidence:
  - `docs/aila/runtime/tovr-17-pinecone-live-enablement.txt`
  - `web/sites/default/settings.php`
  - `docs/env-vars.md`

### CLAIM-280
- Claim: The live admin/config path still cannot persist vector enablement.
  `AssistantSettingsForm` keeps the checkbox disabled on `live`, raises a
  validation error if a live save attempts to enable it, and still coerces the
  stored config value back to `false` during submit.
- Evidence:
  - `docs/aila/runtime/tovr-17-pinecone-live-enablement.txt`
  - `web/modules/custom/ilas_site_assistant/src/Form/AssistantSettingsForm.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/SafetyConfigGovernanceTest.php`

### CLAIM-281
- Claim: Vector-index hygiene refresh now treats the current managed-index
  policy as authoritative for `index_id`, `owner_role`, and `expected.*`
  metadata, so stale stored snapshots cannot preserve legacy Pinecone contract
  values after refresh/backfill operations.
- Evidence:
  - `docs/aila/runtime/tovr-17-pinecone-live-enablement.txt`
  - `web/modules/custom/ilas_site_assistant/src/Service/VectorIndexHygieneService.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/VectorIndexHygieneServiceTest.php`

### CLAIM-282
- Claim: TOVR-13 remains preserved as the historical blocked live-readiness
  baseline, while TOVR-17 becomes the canonical current live enablement path in
  current-state, roadmap, runbook, and contract tests.
- Evidence:
  - `docs/aila/runtime/tovr-13-pinecone-live-readiness.txt`
  - `docs/aila/runtime/tovr-17-pinecone-live-enablement.txt`
  - `docs/aila/current-state.md`
  - `docs/aila/roadmap.md`
  - `docs/aila/runbook.md`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Tovr13LiveGateContractTest.php`
  - `web/modules/custom/ilas_site_assistant/tests/src/Unit/Tovr17LiveEnablementContractTest.php`
