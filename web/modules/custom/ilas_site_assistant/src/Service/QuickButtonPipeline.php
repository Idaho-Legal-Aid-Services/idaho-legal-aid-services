<?php

namespace Drupal\ilas_site_assistant\Service;

/**
 * Decides the one list of quick buttons an assistant reply shows.
 *
 * A reply carries several button lists that independent code fills in
 * (links, actions, suggestions, topic_suggestions, primary_action). Drawing
 * them one after another is what put "Apply for Help" on screen twice. This
 * class is the single place that turns those lists into the final `buttons`
 * list: it gives every candidate an action id, keeps one button per action,
 * orders and caps the result, and records why each candidate was kept or
 * dropped.
 *
 * It is pure: the same reply always gives the same list, and it needs no
 * Drupal services. The lists it reads are left in the reply unchanged.
 *
 * The controller calls finalize() from jsonResponse(), the one exit every
 * reply passes through, so no reply builder can skip it.
 */
final class QuickButtonPipeline {

  /**
   * Most follow-up buttons a reply shows. Safety and access buttons may
   * exceed it (see capNext()).
   */
  public const MAX_NEXT = 4;

  /**
   * Most choices a menu (a question with options) shows.
   */
  public const MAX_MENU = 8;

  /**
   * Most follow-up buttons shown next to a menu.
   */
  public const MAX_NEXT_WITH_MENU = 1;

  /**
   * Emergency and crisis contacts. Never dropped.
   */
  public const TIER_SAFETY = 0;

  /**
   * Ways to reach legal help: apply, the advice line. Never dropped by the cap.
   */
  public const TIER_ACCESS = 1;

  /**
   * Buttons specific to this reply: a topic, a service area, a referral.
   */
  public const TIER_CONTEXT = 2;

  /**
   * General site navigation: forms, guides, FAQs, services, offices.
   */
  public const TIER_NAVIGATION = 3;

  /**
   * Feedback and donations. Dropped first.
   */
  public const TIER_META = 4;

  /**
   * Chip intents that mean the same action as a canonical URL.
   *
   * Only intents listed here are treated as equal to a link. Any other
   * intent keeps its own identity, so "Check Eligibility" (eligibility) is
   * never merged with "Apply for Help" even though both lead to the apply
   * page.
   */
  private const INTENT_ACTIONS = [
    'apply' => 'apply',
    'apply_for_help' => 'apply',
    'hotline' => 'hotline',
    'legal_advice_line' => 'hotline',
    'offices' => 'offices',
    'offices_contact' => 'offices',
    'forms' => 'forms',
    'forms_finder' => 'forms',
    'forms_inventory' => 'forms',
    'guides' => 'guides',
    'guides_finder' => 'guides',
    'guides_inventory' => 'guides',
    'faq' => 'faq',
    'services' => 'services',
    'services_overview' => 'services',
    'topics' => 'services',
    'resources' => 'resources',
    'feedback' => 'feedback',
    'donate' => 'donate',
    'donations' => 'donate',
  ];

  private const ACCESS_IDS = ['apply', 'hotline', 'online_application'];

  private const NAVIGATION_IDS = ['forms', 'guides', 'faq', 'services', 'offices', 'resources'];

  private const META_IDS = ['feedback', 'donate'];

  /**
   * General navigation the fixed bar under every reply already offers.
   *
   * The widget's bar and the assistant page's grid always show Forms, Guides
   * and FAQs as buttons that ask the assistant. A follow-up chip that asks
   * the same thing a thumb's width above them adds nothing, so it is not
   * drawn. Two things are deliberately not on this list. Apply is on the bar
   * too, but a reply may still offer it once: over ten months the in-reply
   * Apply chip was used about a quarter as often as the bar's own button
   * (111 clicks against 411), so it earns its place. And the rule is about
   * chips only: a menu's own choices and direct links written for a reply
   * are kept.
   */
  private const FIXED_BAR_ACTIONS = ['forms', 'guides', 'faq'];

  /**
   * Link types the safety templates use for emergency and crisis contacts.
   */
  private const SAFETY_LINK_TYPES = ['emergency', 'crisis', 'dv_hotline', 'child_protection'];

  private const SAFETY_IDS = ['tel:911', 'tel:988'];

  /**
   * Reply types whose topic_suggestions are a menu of choices.
   */
  private const MENU_TYPES = [
    'forms_inventory',
    'guides_inventory',
    'services_inventory',
    'form_finder_clarify',
    'guide_finder_clarify',
  ];

  /**
   * Reply types whose main content is cards, tiles or a single page link.
   */
  private const CONTENT_TYPES = [
    'faq',
    'resources',
    'navigation',
    'apply_cta',
    'topic',
    'services_overview',
    'greeting',
  ];

  /**
   * Language path prefixes of the site, ignored when comparing URLs.
   */
  private const LANGUAGE_PREFIXES = ['es', 'sw', 'nl'];

  /**
   * Hosts treated as this site when a URL is absolute.
   */
  private const SITE_HOSTS = ['idaholegalaid.org'];

  /**
   * Query parameters that do not change where a URL leads.
   */
  private const TRACKING_PARAMS = ['gclid', 'fbclid', 'msclkid'];

  /**
   * Adds the final `buttons` list to a reply.
   *
   * A payload that is not an assistant reply (an error, a rate-limit notice,
   * another endpoint's data) is returned unchanged.
   *
   * @param array $response
   *   The reply as built by the controller.
   * @param array $canonical_urls
   *   The site's canonical URLs (ilas_site_assistant_get_canonical_urls()).
   * @param array $context
   *   Optional. 'just_used': the action id of the button the user clicked to
   *   send this turn (see actionIdForIntent()).
   *
   * @return array
   *   The reply with `buttons`. When the reply carries the authorised
   *   `_debug` block, `_debug.buttons` lists every candidate and the decision
   *   made about it.
   */
  public static function finalize(array $response, array $canonical_urls, array $context = []): array {
    if (!self::appliesTo($response)) {
      return $response;
    }

    $result = self::build($response, $canonical_urls, $context);
    $response['buttons'] = $result['buttons'];
    if (isset($response['_debug']) && is_array($response['_debug'])) {
      $response['_debug']['buttons'] = $result['trace'];
    }

    return $response;
  }

  /**
   * Whether a payload is an assistant reply that can carry buttons.
   */
  public static function appliesTo(array $response): bool {
    $type = $response['type'] ?? NULL;
    return is_string($type) && $type !== '' && array_key_exists('message', $response);
  }

  /**
   * Builds the final button list and the decision trace for a reply.
   *
   * @return array{buttons: array<int, array<string, mixed>>, trace: array<int, array<string, string>>}
   *   'buttons' is what the user sees, in order. 'trace' has one entry per
   *   candidate: source list, action id, label, kind and decision.
   */
  public static function build(array $response, array $canonical_urls, array $context = []): array {
    $catalog = self::catalog($canonical_urls);
    $shown = self::shownDestinations($response, $catalog);
    $just_used = (string) ($context['just_used'] ?? '');

    $kept = [];
    $trace = [];
    $ids = [];
    $labels = [];

    foreach (self::collect($response, $catalog) as $candidate) {
      $decision = 'kept';
      $label_key = self::labelKey($candidate['label']);

      // A question's own choices are never removed for being familiar: the
      // two rules below apply to follow-up buttons only.
      $is_follow_up = $candidate['group'] === 'next';

      if (!self::isValid($candidate)) {
        $decision = 'invalid';
      }
      elseif ($is_follow_up && $candidate['kind'] === 'ask' && $just_used !== '' && $candidate['id'] === $just_used) {
        // A chip that would ask again what the user just asked by clicking.
        $decision = 'just_clicked';
      }
      elseif ($is_follow_up && isset($shown[$candidate['id']]) && $candidate['tier'] !== self::TIER_SAFETY) {
        // The reply already shows this destination as a card, tile or link.
        $decision = 'already_shown';
      }
      elseif ($is_follow_up && $candidate['kind'] === 'ask' && in_array($candidate['id'], self::FIXED_BAR_ACTIONS, TRUE)) {
        // The fixed bar offers this same question already.
        $decision = 'on_fixed_bar';
      }
      elseif (isset($ids[$candidate['id']])) {
        $decision = 'duplicate_of:' . $candidate['id'];
      }
      elseif (isset($labels[$label_key])) {
        $decision = 'duplicate_label';
      }

      $trace[] = self::traceEntry($candidate, $decision);
      if ($decision !== 'kept') {
        continue;
      }

      $ids[$candidate['id']] = TRUE;
      $labels[$label_key] = TRUE;
      $candidate['trace_index'] = count($trace) - 1;
      $kept[] = $candidate;
    }

    $menu = array_values(array_filter($kept, static fn(array $c): bool => $c['group'] === 'menu'));
    $next = array_values(array_filter($kept, static fn(array $c): bool => $c['group'] === 'next'));

    foreach (array_splice($menu, self::MAX_MENU) as $dropped) {
      $trace[$dropped['trace_index']]['decision'] = 'cap';
    }

    $next = self::orderNext($next);
    $next = self::capNext($next, $menu === [] ? self::MAX_NEXT : self::MAX_NEXT_WITH_MENU, $trace);

    return [
      'buttons' => array_map([self::class, 'publicButton'], array_merge($menu, $next)),
      'trace' => $trace,
    ];
  }

  /**
   * Returns the action id a chip intent stands for.
   *
   * @param string $intent
   *   An intent key or quick-action token ("apply_for_help", "forms", ...).
   * @param array $canonical_urls
   *   The site's canonical URLs.
   *
   * @return string
   *   A catalog action id ("apply"), a service area ("service_area:housing")
   *   or the intent's own id ("intent:eligibility"). Empty for an empty
   *   intent.
   */
  public static function actionIdForIntent(string $intent, array $canonical_urls): string {
    $intent = strtolower(trim($intent));
    if ($intent === '') {
      return '';
    }
    if (isset(self::INTENT_ACTIONS[$intent])) {
      return self::INTENT_ACTIONS[$intent];
    }
    if (str_starts_with($intent, 'topic_')) {
      $area = substr($intent, 6);
      if (isset($canonical_urls['service_areas'][$area])) {
        return 'service_area:' . $area;
      }
    }
    return 'intent:' . $intent;
  }

  /**
   * Returns the action id a URL stands for.
   *
   * @return string
   *   A catalog action id when the URL is one of the canonical URLs, else an
   *   id made from the normalised URL. Empty for an empty URL.
   */
  public static function actionIdForUrl(string $url, array $canonical_urls): string {
    return self::idForUrl($url, self::catalog($canonical_urls));
  }

  /**
   * Normalises a label for comparison: case, spacing and punctuation ignored.
   */
  public static function labelKey(string $label): string {
    $key = mb_strtolower($label);
    $key = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $key) ?? $key;
    return trim($key);
  }

  /**
   * Maps normalised canonical URLs to action ids.
   *
   * @return array<string, string>
   *   Normalised URL => action id.
   */
  private static function catalog(array $canonical_urls): array {
    $catalog = [];
    foreach ($canonical_urls as $key => $url) {
      if ($key === 'service_areas' && is_array($url)) {
        foreach ($url as $area => $area_url) {
          $normalised = self::normaliseUrl(self::text($area_url));
          if ($normalised !== '') {
            $catalog[$normalised] ??= 'service_area:' . $area;
          }
        }
        continue;
      }
      $normalised = self::normaliseUrl(self::text($url));
      if ($normalised !== '' && is_string($key)) {
        $catalog[$normalised] ??= $key;
      }
    }
    return $catalog;
  }

  /**
   * Returns the action id for a URL, given the catalog.
   */
  private static function idForUrl(string $url, array $catalog): string {
    $normalised = self::normaliseUrl($url);
    if ($normalised === '') {
      return '';
    }
    if (isset($catalog[$normalised])) {
      return $catalog[$normalised];
    }
    return str_starts_with($normalised, 'tel:') ? $normalised : 'url:' . $normalised;
  }

  /**
   * Reduces a URL to the form used to compare destinations.
   *
   * Ignored: letter case, a trailing slash, the site's own host, a language
   * prefix (/es/...), and tracking parameters. Kept: any other query string
   * and the fragment, because /forms?topic=housing is not /forms. Phone
   * links are compared by digits, so tel:208-746-7541 equals tel:2087467541.
   */
  private static function normaliseUrl(string $url): string {
    $url = trim($url);
    if ($url === '' || $url === '#') {
      return '';
    }

    if (preg_match('/^tel:/i', $url)) {
      $digits = preg_replace('/\D+/', '', substr($url, 4)) ?? '';
      if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
      }
      return $digits === '' ? '' : 'tel:' . $digits;
    }
    if (preg_match('/^mailto:/i', $url)) {
      return strtolower($url);
    }

    $parts = parse_url($url);
    if ($parts === FALSE) {
      return '';
    }

    $host = strtolower((string) ($parts['host'] ?? ''));
    if (str_starts_with($host, 'www.')) {
      $host = substr($host, 4);
    }
    if (in_array($host, self::SITE_HOSTS, TRUE)) {
      $host = '';
    }

    $path = strtolower((string) ($parts['path'] ?? ''));
    if ($host === '') {
      $path = '/' . ltrim($path, '/');
      foreach (self::LANGUAGE_PREFIXES as $prefix) {
        if ($path === '/' . $prefix || str_starts_with($path, '/' . $prefix . '/')) {
          $path = substr($path, strlen($prefix) + 1);
          $path = $path === '' ? '/' : $path;
          break;
        }
      }
    }
    if ($path !== '/') {
      $path = rtrim($path, '/');
    }

    $query = '';
    if (!empty($parts['query'])) {
      parse_str($parts['query'], $params);
      foreach (array_keys($params) as $name) {
        $lower = strtolower((string) $name);
        if (str_starts_with($lower, 'utm_') || in_array($lower, self::TRACKING_PARAMS, TRUE)) {
          unset($params[$name]);
        }
      }
      ksort($params);
      $query = http_build_query($params);
    }

    $normalised = $host . $path;
    if ($query !== '') {
      $normalised .= '?' . $query;
    }
    if (!empty($parts['fragment'])) {
      $normalised .= '#' . strtolower((string) $parts['fragment']);
    }
    return $normalised;
  }

  /**
   * Lists the reply's button lists in the order they are considered.
   *
   * The first list to offer an action wins, so the order is from most to
   * least specific: a menu's own choices, then links written for this reply,
   * then the generic escalation actions, then topic chips.
   *
   * @return string[]
   *   Field names.
   */
  private static function sourcesFor(array $response): array {
    $type = (string) ($response['type'] ?? '');
    // A reply's own choices are always shown, whatever its type: the options
    // of a question, a menu of categories, or the next steps written for a
    // topic. The controller adds the generic topic chips (`suggestions`)
    // only when a reply has no choices of its own, so the two never mix.
    $has_menu = self::hasItems($response, 'topic_suggestions');

    $sources = [];
    if ($has_menu) {
      $sources[] = 'topic_suggestions';
    }

    // Links written for a reply are always shown too. A reply builder that
    // wants a button on screen puts it here; `primary_action` and
    // `secondary_actions` are not read (see below for the one exception).
    $sources[] = 'links';

    // A menu's "browse all" link is the only primary_action that is drawn.
    if (in_array($type, self::MENU_TYPES, TRUE)) {
      $sources[] = 'primary_action';
    }

    // The generic trio (hotline, apply, feedback) on replies that carry it.
    if (in_array($type, ['escalation', 'fallback', 'clarify_loop_break'], TRUE)) {
      $sources[] = 'actions';
    }

    if (!$has_menu) {
      $sources[] = 'suggestions';
    }

    return $sources;
  }

  /**
   * Turns the reply's button lists into candidates.
   *
   * @return array<int, array<string, mixed>>
   *   Candidates in consideration order.
   */
  private static function collect(array $response, array $catalog): array {
    $candidates = [];

    foreach (self::sourcesFor($response) as $source) {
      $items = $response[$source] ?? NULL;
      if (!is_array($items)) {
        continue;
      }
      if ($source === 'primary_action') {
        $items = [$items];
      }
      $group = $source === 'topic_suggestions' ? 'menu' : 'next';

      foreach ($items as $item) {
        if (!is_array($item)) {
          continue;
        }
        $candidates[] = in_array($source, ['suggestions', 'topic_suggestions'], TRUE)
          ? self::chipCandidate($item, $source, $group, $catalog)
          : self::linkCandidate($item, $source, $group, $catalog);
      }
    }

    return $candidates;
  }

  /**
   * Builds a candidate from a link-shaped item: {label, url, type?}.
   */
  private static function linkCandidate(array $item, string $source, string $group, array $catalog): array {
    $url = self::text($item['url'] ?? '');
    $type = self::text($item['type'] ?? '');
    if ($type === '' && $source === 'primary_action') {
      $type = 'resource';
    }
    $id = self::idForUrl($url, $catalog);

    return [
      'source' => $source,
      'group' => $group,
      'kind' => 'link',
      'id' => $id,
      'label' => trim(self::text($item['label'] ?? $item['text'] ?? '')),
      'url' => $url,
      'type' => $type,
      'tier' => self::tierFor($id, $type),
    ];
  }

  /**
   * Builds a candidate from a chip-shaped item: {label, action, selection?}.
   *
   * Out-of-scope replies send {text, url?} instead. With a URL that is a
   * link; without one it is plain advice the message already states, and it
   * is dropped as invalid.
   */
  private static function chipCandidate(array $item, string $source, string $group, array $catalog): array {
    $action = self::text($item['action'] ?? '');
    $selection = is_array($item['selection'] ?? NULL) ? $item['selection'] : NULL;
    $button_id = self::text($selection['button_id'] ?? '');

    if ($action === '' && $button_id === '') {
      $candidate = self::linkCandidate($item, $source, $group, $catalog);
      if ($candidate['type'] === '') {
        $candidate['type'] = 'external';
      }
      return $candidate;
    }

    // Identity comes from the intent, never the chip's URL: two menu choices
    // may point at the same page and still be different choices.
    $canonical_urls = ['service_areas' => self::serviceAreasIn($catalog)];
    $id = self::actionIdForIntent($action !== '' ? $action : $button_id, $canonical_urls);

    $candidate = [
      'source' => $source,
      'group' => $group,
      'kind' => 'ask',
      'id' => $id,
      'label' => trim(self::text($item['label'] ?? '')),
      'action' => $action !== '' ? $action : $button_id,
      'tier' => self::tierFor($id, ''),
    ];
    if ($selection !== NULL) {
      $candidate['selection'] = $selection;
    }
    return $candidate;
  }

  /**
   * Returns the service-area keys known to the catalog.
   *
   * @return array<string, bool>
   *   Area key => TRUE, in the shape actionIdForIntent() reads.
   */
  private static function serviceAreasIn(array $catalog): array {
    $areas = [];
    foreach ($catalog as $id) {
      if (str_starts_with($id, 'service_area:')) {
        $areas[substr($id, 13)] = TRUE;
      }
    }
    return $areas;
  }

  /**
   * Returns action ids the reply already shows outside the button group.
   *
   * These are the cards, tiles and page links the widget draws from other
   * fields. A button that repeats one of them adds nothing.
   *
   * @return array<string, bool>
   *   Action id => TRUE.
   */
  private static function shownDestinations(array $response, array $catalog): array {
    $urls = [];
    switch ((string) ($response['type'] ?? '')) {
      case 'navigation':
        $urls[] = $response['url'] ?? '';
        break;

      case 'topic':
        $urls[] = $response['service_area_url'] ?? '';
        break;

      case 'services_overview':
        $urls[] = $response['url'] ?? '';
        foreach ((array) ($response['service_areas'] ?? []) as $area) {
          $urls[] = is_array($area) ? ($area['url'] ?? '') : '';
        }
        break;

      case 'apply_cta':
        foreach ((array) ($response['apply_methods'] ?? []) as $method) {
          if (is_array($method)) {
            $urls[] = $method['cta_url'] ?? '';
            $urls[] = $method['secondary_url'] ?? '';
          }
        }
        break;
    }

    $shown = [];
    foreach ($urls as $url) {
      $id = self::idForUrl(self::text($url), $catalog);
      if ($id !== '') {
        $shown[$id] = TRUE;
      }
    }
    return $shown;
  }

  /**
   * Ranks an action: lower is more important, and is dropped later.
   */
  private static function tierFor(string $id, string $type): int {
    if (in_array($type, self::SAFETY_LINK_TYPES, TRUE) || in_array($id, self::SAFETY_IDS, TRUE)) {
      return self::TIER_SAFETY;
    }
    // Any other phone link is a direct way to reach help.
    if (in_array($id, self::ACCESS_IDS, TRUE) || str_starts_with($id, 'tel:')) {
      return self::TIER_ACCESS;
    }
    if (in_array($id, self::NAVIGATION_IDS, TRUE)) {
      return self::TIER_NAVIGATION;
    }
    if (in_array($id, self::META_IDS, TRUE)) {
      return self::TIER_META;
    }
    return self::TIER_CONTEXT;
  }

  /**
   * Whether a candidate can be shown at all.
   */
  private static function isValid(array $candidate): bool {
    if ($candidate['label'] === '' || $candidate['id'] === '') {
      return FALSE;
    }
    if ($candidate['kind'] === 'ask') {
      return ($candidate['action'] ?? '') !== '';
    }
    $url = (string) ($candidate['url'] ?? '');
    return (bool) preg_match('#^(/(?!/)|https?://|tel:|mailto:)#i', $url);
  }

  /**
   * Orders follow-up buttons.
   *
   * Links written for this reply keep their authored order and come first:
   * the safety templates were reviewed in that order. Everything else
   * follows by purpose: safety, then reply-specific, then apply and the
   * advice line, then general navigation, then feedback.
   */
  private static function orderNext(array $next): array {
    $rank = [
      self::TIER_SAFETY => 0,
      self::TIER_CONTEXT => 1,
      self::TIER_ACCESS => 2,
      self::TIER_NAVIGATION => 3,
      self::TIER_META => 4,
    ];

    $authored = [];
    $rest = [];
    foreach ($next as $position => $candidate) {
      if ($candidate['source'] === 'links') {
        $authored[] = $candidate;
      }
      else {
        $rest[] = [$rank[$candidate['tier']], $position, $candidate];
      }
    }
    usort($rest, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    return array_merge($authored, array_column($rest, 2));
  }

  /**
   * Applies the follow-up limit.
   *
   * Drops feedback and donations first, then general navigation, then
   * reply-specific buttons, each from the end. Safety and access buttons are
   * never dropped, so a safety reply may exceed the limit.
   */
  private static function capNext(array $next, int $limit, array &$trace): array {
    foreach ([self::TIER_META, self::TIER_NAVIGATION, self::TIER_CONTEXT] as $tier) {
      for ($i = count($next) - 1; $i >= 0 && count($next) > $limit; $i--) {
        if ($next[$i]['tier'] === $tier) {
          $trace[$next[$i]['trace_index']]['decision'] = 'cap';
          array_splice($next, $i, 1);
        }
      }
    }
    return $next;
  }

  /**
   * Returns the public shape of a button.
   */
  private static function publicButton(array $candidate): array {
    $button = [
      'id' => $candidate['id'],
      'label' => $candidate['label'],
      'kind' => $candidate['kind'],
      'group' => $candidate['group'],
    ];
    if ($candidate['kind'] === 'link') {
      $button['url'] = $candidate['url'];
      $button['type'] = $candidate['type'] !== '' ? $candidate['type'] : 'link';
    }
    else {
      $button['action'] = $candidate['action'];
      if (isset($candidate['selection'])) {
        $button['selection'] = $candidate['selection'];
      }
    }
    return $button;
  }

  /**
   * Returns one decision-trace entry. Labels are fixed system text.
   */
  private static function traceEntry(array $candidate, string $decision): array {
    return [
      'source' => $candidate['source'],
      'id' => $candidate['id'],
      'label' => $candidate['label'],
      'kind' => $candidate['kind'],
      'decision' => $decision,
    ];
  }

  /**
   * Whether a reply field is a non-empty list.
   */
  private static function hasItems(array $response, string $field): bool {
    return is_array($response[$field] ?? NULL) && $response[$field] !== [];
  }

  /**
   * Casts a label or URL to text. Labels are often translation objects.
   */
  private static function text(mixed $value): string {
    if (is_string($value)) {
      return $value;
    }
    if (is_scalar($value) || $value instanceof \Stringable) {
      return (string) $value;
    }
    return '';
  }

}
