<?php

/**
 * SECURITY: Early Exit for Spam & Scrapers (Added Nov 30, 2025)
 * Prevents database exhaustion from facet spam and known bot patterns.
 * Placed at the top to exit before bootstrapping Drupal.
 */
// Block ALL facet parameters on search paths (the "kill switch").
// Faceted search is not enabled on this site (Facets module not installed),
// so any search request with f[...] parameters is bot traffic.
// Updated Dec 19, 2025: changed from blocking f[5]+ to blocking ALL facet
// params to address a botnet using 5-filter combinations.
// Updated Nov 20, 2026: the match now URL-decodes and lower-cases the query,
// because requests encoded as f%5b0%5d (lower case) were getting through.
// The decision lives in settings.search-guard.php so it can be tested.
require_once __DIR__ . '/settings.search-guard.php';
if (isset($_SERVER['REQUEST_URI']) && _ilas_is_facet_spam_request($_SERVER['REQUEST_URI'])) {
  header('HTTP/1.1 429 Too Many Requests');
  die('Error: Invalid search parameters.');
}

/**
 * SECURITY: Block direct access to core utility scripts (Added Feb 11, 2026).
 *
 * Prevents information disclosure from install.php / rebuild.php stack traces
 * and settings.php 200-OK responses. Must run before settings.pantheon.php.
 * Skips CLI so drush/terminus remain unaffected.
 */
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_NAME'])) {
  $blocked_scripts = [
    '/core/install.php',
    '/core/rebuild.php',
    '/sites/default/settings.php',
  ];
  foreach ($blocked_scripts as $script) {
    if (strpos($_SERVER['SCRIPT_NAME'], $script) === 0) {
      header('HTTP/1.1 403 Forbidden');
      die('Access denied.');
    }
  }
}

/**
 * SECURITY: Block core documentation files that disclose Drupal version (L-2).
 *
 * These text files are served as static assets by nginx/Apache before Drupal
 * bootstraps, so they must be blocked here in settings.php (early enough for
 * Pantheon's infrastructure). REQUEST_URI is used because SCRIPT_NAME always
 * points to index.php for routed requests.
 */
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_URI'])) {
  $request_path = strtok($_SERVER['REQUEST_URI'], '?');
  if (preg_match('#^/core/(CHANGELOG|COPYRIGHT|INSTALL|LICENSE|MAINTAINERS|UPDATE)\.txt$#i', $request_path)) {
    header('HTTP/1.1 404 Not Found');
    die('Not found.');
  }
}

/**
 * Load services definition file.
 */
$settings['container_yamls'][] = __DIR__ . '/services.yml';

// Canary guard. settings.php is loaded once per normal request, but
// `drush site:install` re-includes it after the installer kernel rebuilds.
// Without this guard the helper functions below redeclare and PHP fatals.
// function_exists() on the first helper short-circuits cleanly on a re-include
// (all helpers are declared together inside this block, so one canary covers
// the lot). Closes after _ilas_observability_settings().
if (!function_exists('_ilas_is_valid_proxy_address')) {

/**
 * Helper: validates a proxy IP or CIDR entry.
 *
 * @param string $candidate
 *   The IP/CIDR candidate.
 *
 * @return bool
 *   TRUE when the candidate is a valid IP or CIDR string.
 */
function _ilas_is_valid_proxy_address(string $candidate): bool {
  if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
    return TRUE;
  }

  if (!str_contains($candidate, '/')) {
    return FALSE;
  }

  [$ip, $prefix] = explode('/', $candidate, 2);
  if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
    return FALSE;
  }
  if (!ctype_digit($prefix)) {
    return FALSE;
  }

  $prefix = (int) $prefix;
  $max_prefix = str_contains($ip, ':') ? 128 : 32;
  return $prefix >= 0 && $prefix <= $max_prefix;
}

/**
 * Helper: parses the trusted-proxy environment contract.
 *
 * @param string|false $raw
 *   Raw `ILAS_TRUSTED_PROXY_ADDRESSES` value.
 *
 * @return array{valid: string[], invalid: string[]}
 *   Valid and invalid proxy-address entries.
 */
function _ilas_parse_trusted_proxy_addresses(string|false $raw): array {
  if ($raw === FALSE || trim($raw) === '') {
    return [
      'valid' => [],
      'invalid' => [],
    ];
  }

  $valid = [];
  $invalid = [];
  $entries = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];

  foreach ($entries as $entry) {
    if (_ilas_is_valid_proxy_address($entry)) {
      $valid[] = $entry;
    }
    else {
      $invalid[] = $entry;
    }
  }

  return [
    'valid' => array_values(array_unique($valid)),
    'invalid' => array_values(array_unique($invalid)),
  ];
}

/**
 * Helper: parses a runtime boolean toggle.
 *
 * @param string|false|null $raw
 *   Raw environment value.
 * @param bool $fallback
 *   Fallback when the value is absent or invalid.
 *
 * @return bool
 *   Parsed boolean value.
 */
function _ilas_read_boolean(string|false|null $raw, bool $fallback = FALSE): bool {
  if ($raw === FALSE || $raw === NULL) {
    return $fallback;
  }

  $normalized = mb_strtolower(trim($raw));
  if ($normalized === '') {
    return $fallback;
  }

  return match ($normalized) {
    '1', 'true', 'yes', 'on' => TRUE,
    '0', 'false', 'no', 'off' => FALSE,
    default => $fallback,
  };
}

/**
 * Helper: parses a runtime boolean toggle from a plain-text flag file.
 *
 * @param string $path
 *   Absolute or relative path to the flag file.
 * @param bool $fallback
 *   Fallback when the file is absent, unreadable, or invalid.
 *
 * @return bool
 *   Parsed boolean value.
 */
function _ilas_read_boolean_file(string $path, bool $fallback = FALSE): bool {
  $path = trim($path);
  if ($path === '' || !is_readable($path)) {
    return $fallback;
  }

  $contents = file_get_contents($path);
  if ($contents === FALSE) {
    return $fallback;
  }

  return _ilas_read_boolean($contents, $fallback);
}

/**
 * Returns the raw Pantheon environment name when available.
 */
function _ilas_raw_pantheon_environment(): string|false {
  if (defined('PANTHEON_ENVIRONMENT') && PANTHEON_ENVIRONMENT !== '') {
    return PANTHEON_ENVIRONMENT;
  }

  return getenv('PANTHEON_ENVIRONMENT');
}

/**
 * Returns the normalized observability environment name.
 */
function _ilas_observability_environment_name(): string {
  $pantheon_env = _ilas_raw_pantheon_environment();
  if ($pantheon_env === FALSE || trim($pantheon_env) === '') {
    return 'local';
  }

  $normalized = mb_strtolower(trim($pantheon_env));
  return match ($normalized) {
    'dev' => 'pantheon-dev',
    'test' => 'pantheon-test',
    'live' => 'pantheon-live',
    default => 'pantheon-multidev-' . trim((string) preg_replace('/[^a-z0-9-]+/', '-', $normalized), '-'),
  };
}

/**
 * Returns the Pantheon multidev name when applicable.
 */
function _ilas_observability_multidev_name(): ?string {
  $pantheon_env = _ilas_raw_pantheon_environment();
  if ($pantheon_env === FALSE) {
    return NULL;
  }

  $normalized = mb_strtolower(trim($pantheon_env));
  if ($normalized === '' || in_array($normalized, ['dev', 'test', 'live'], TRUE)) {
    return NULL;
  }

  return $normalized;
}

/**
 * Returns the primary release identifier for observability.
 */
function _ilas_observability_release(): ?string {
  $pantheon_deploy = getenv('PANTHEON_DEPLOYMENT_IDENTIFIER');
  if ($pantheon_deploy !== FALSE && $pantheon_deploy !== '') {
    return $pantheon_deploy;
  }

  foreach (['ILAS_OBSERVABILITY_RELEASE', 'GITHUB_SHA', 'SOURCE_VERSION', 'GIT_COMMIT'] as $candidate) {
    $value = getenv($candidate);
    if ($value !== FALSE && $value !== '') {
      return $value;
    }
  }

  return NULL;
}

/**
 * Returns a git SHA, when one is explicitly available.
 */
function _ilas_observability_git_sha(): ?string {
  foreach (['GITHUB_SHA', 'SOURCE_VERSION', 'GIT_COMMIT'] as $candidate) {
    $value = getenv($candidate);
    if ($value !== FALSE && trim($value) !== '') {
      return mb_substr(trim($value), 0, 40);
    }
  }

  return NULL;
}

/**
 * Returns the normalized Sentry sample rate for the current environment.
 */
function _ilas_observability_sentry_sample_rate(string $kind): float {
  $environment = _ilas_observability_environment_name();

  return match ($kind) {
    'php_traces' => match ($environment) {
      'local' => 1.0,
      'pantheon-dev' => 0.5,
      'pantheon-test' => 0.25,
      'pantheon-live' => 0.10,
      default => 0.25,
    },
    'browser_traces' => match ($environment) {
      'local' => 1.0,
      'pantheon-dev' => 0.25,
      'pantheon-test' => 0.10,
      'pantheon-live' => 0.02,
      default => 0.05,
    },
    'replay_session' => match ($environment) {
      'local' => 0.0,
      'pantheon-dev', 'pantheon-test' => 0.05,
      'pantheon-live' => 0.01,
      default => 0.02,
    },
    'replay_error' => match ($environment) {
      'pantheon-live' => 0.25,
      'local' => 0.0,
      default => 1.0,
    },
    default => 0.0,
  };
}

/**
 * Returns the canonical site name tag for observability.
 */
function _ilas_observability_site_name(): string {
  foreach (['PANTHEON_SITE_NAME', 'DDEV_SITENAME'] as $candidate) {
    $value = getenv($candidate);
    if ($value !== FALSE && trim($value) !== '') {
      return trim($value);
    }
  }

  return 'local';
}

/**
 * Returns the canonical site ID tag for observability.
 */
function _ilas_observability_site_id(): ?string {
  $value = getenv('PANTHEON_SITE_ID');
  return ($value !== FALSE && trim($value) !== '') ? trim($value) : NULL;
}

/**
 * Returns the canonical (public) base URL that SEO output must advertise.
 *
 * Consumed by Drupal\ilas_seo\CanonicalHost to pin canonical, shortlink,
 * hreflang, og:url and JSON-LD values to a known host, so that requests
 * arriving through the Pantheon platform domain do not emit self-referencing
 * SEO metadata. This does not redirect anything.
 *
 * Live advertises the production apex. Other Pantheon environments advertise
 * their own platform hostname, so their canonicals stay self-consistent and
 * can never be mistaken for production. Off Pantheon (DDEV, local, CI) this
 * returns an empty string and every consumer no-ops, preserving today's
 * Host-derived behaviour exactly.
 *
 * ILAS_CANONICAL_BASE_URL overrides the derivation. It exists so the rewrite
 * can be proven to fire on Dev before Live is touched: set it to the apex on
 * Dev, confirm Dev pages emit apex canonicals, then unset it. Setting it to an
 * unparseable value (for example "-") is also the instant, deploy-free kill
 * switch for the whole feature.
 */
function _ilas_canonical_base_url(): string {
  $override = getenv('ILAS_CANONICAL_BASE_URL');
  if ($override !== FALSE && trim($override) !== '') {
    return trim($override);
  }

  $pantheon_env = _ilas_raw_pantheon_environment();
  if ($pantheon_env === FALSE || trim($pantheon_env) === '') {
    return '';
  }

  $env = mb_strtolower(trim($pantheon_env));
  if ($env === 'live') {
    return 'https://idaholegalaid.org';
  }

  $site = getenv('PANTHEON_SITE_NAME');
  $site = ($site !== FALSE && trim($site) !== '')
    ? trim($site)
    : 'idaho-legal-aid-services';

  // Dev, Test and every multidev.
  return 'https://' . $env . '-' . $site . '.pantheonsite.io';
}

/**
 * Returns shared observability settings for runtime consumers.
 */
function _ilas_observability_settings(): array {
  return [
    'environment' => _ilas_observability_environment_name(),
    'pantheon_env' => _ilas_raw_pantheon_environment() ?: '',
    'multidev_name' => _ilas_observability_multidev_name() ?? '',
    'release' => _ilas_observability_release() ?? '',
    'git_sha' => _ilas_observability_git_sha() ?? '',
    'site_name' => _ilas_observability_site_name(),
    'site_id' => _ilas_observability_site_id() ?? '',
    'sentry' => [
      'browser' => [
        'replay_session_sample_rate' => _ilas_observability_sentry_sample_rate('replay_session'),
        'replay_on_error_sample_rate' => _ilas_observability_sentry_sample_rate('replay_error'),
      ],
    ],
  ];
}

}
// End canary guard for _ilas_* helper bundle.

/**
 * Include the Pantheon-specific settings file.
 *
 * n.b. The settings.pantheon.php file makes some changes
 * that affect all environments that this site
 * exists in.  Always include this file, even in
 * a local development environment, to ensure that
 * the site settings remain consistent.
 */
include __DIR__ . "/settings.pantheon.php";

/**
 * Permissions-Policy header.
 *
 * Restricts browser features not needed by this site. Uses the modern
 * Permissions-Policy format (not the deprecated Feature-Policy).
 * SecKit's feature_policy setting is intentionally left disabled because
 * it sends the deprecated Feature-Policy header name.
 *
 * See: Finding M-13 in security audit (Feb 2026).
 */
if (PHP_SAPI !== 'cli') {
  header('Permissions-Policy: attribution-reporting=(self "https://www.google-analytics.com" "https://analytics.google.com" "https://www.googletagmanager.com" "https://www.google.com" "https://www.googleadservices.com" "https://googleads.g.doubleclick.net"), camera=(), microphone=(), geolocation=(), payment=(), usb=(), bluetooth=(), accelerometer=(), gyroscope=(), magnetometer=()');
}

/**
 * Google Analytics (GA4) tracking ID for Google tag (gtag.js).
 * Only enable this on the live Pantheon environment.
 */
if (isset($_ENV['PANTHEON_ENVIRONMENT']) && $_ENV['PANTHEON_ENVIRONMENT'] === 'live') {
  $settings['google_tag_id'] = 'G-QYT2ZNY442';

  // Production rate limits for the chatbot API (per IP).
  $config['ilas_site_assistant.settings']['rate_limit_per_minute'] = 15;
  $config['ilas_site_assistant.settings']['rate_limit_per_hour'] = 120;

  // Hard live guard: never allow assistant response debug metadata on live.
  $settings['ilas_site_assistant_debug_metadata_force_disable'] = TRUE;
}

/**
 * Dev-only: raise the assistant hourly cap so the weekly hosted eval suite
 * (~485 serial requests, paced to the per-minute limit) can complete.
 * Live keeps 15/min + 120/hr via its own override above.
 */
if (isset($_ENV['PANTHEON_ENVIRONMENT']) && $_ENV['PANTHEON_ENVIRONMENT'] === 'dev') {
  $config['ilas_site_assistant.settings']['rate_limit_per_hour'] = 600;

  // Dev-only: run with request-time LLM generation enabled so the hosted
  // eval suites grade the intended production configuration. The Cohere
  // runtime key is already provisioned on dev (ILAS_COHERE_API_KEY).
  // Live remains opt-in via the ILAS_LLM_ENABLED runtime secret above.
  $config['ilas_site_assistant.settings']['llm']['enabled'] = TRUE;
}

/**
 * Canonical base URL for emitted SEO metadata.
 *
 * Read by Drupal\ilas_seo\CanonicalHost via Settings::get(). An empty value
 * disables the rewrite entirely, which is the default off Pantheon.
 *
 * This lives in $settings rather than in a config object on purpose: changing
 * it is a code deploy, and a Pantheon deploy flushes caches, so no consumer
 * needs to declare a cache dependency on it. If it is ever relocated to
 * configuration, every consumer must then add addCacheableDependency().
 */
$settings['ilas_canonical_base_url'] = _ilas_canonical_base_url();

/**
 * Skipping permissions hardening will make scaffolding
 * work better, but will also raise a warning when you
 * install Drupal.
 *
 * https://www.drupal.org/project/drupal/issues/3091285
 */
// $settings['skip_permissions_hardening'] = TRUE;


/**
 * Helper: retrieve a secret value.
 *
 * On Pantheon: uses pantheon_get_secret() (natively available on the platform).
 *   Secrets MUST be type "runtime", scope "web".
 * Locally (DDEV): falls back to getenv(), so you can set values in .ddev/.env.
 *
 * @param string $name
 *   The secret name (same key used in Pantheon Dashboard and in .ddev/.env).
 *
 * @return string|false
 *   The secret value, or FALSE if not set.
 */
if (!function_exists('_ilas_get_secret')) {
function _ilas_get_secret(string $name) {
  // Pantheon runtime secrets (type: runtime, scope: web).
  if (function_exists('pantheon_get_secret')) {
    $val = pantheon_get_secret($name);
    if ($val !== FALSE && $val !== '') {
      return $val;
    }
  }
  // Local / DDEV fallback: read from environment variable.
  return getenv($name);
}
}

/**
 * Reverse-proxy trust contract for request identity and flood controls.
 *
 * This stays fail-closed by default: forwarded headers are only trusted when
 * operators explicitly provide a proxy allowlist through the
 * `ILAS_TRUSTED_PROXY_ADDRESSES` secret (Pantheon: type "runtime", scope
 * "web"; locally: env var in .ddev/.env). Read through _ilas_get_secret()
 * like every other secret — a raw getenv() here silently ignored runtime-type
 * secrets, which left reverse-proxy trust unset on Pantheon for months
 * (RAUD-08; Sentry PHP-5H).
 */
$ilas_trusted_proxy_contract = _ilas_parse_trusted_proxy_addresses(_ilas_get_secret('ILAS_TRUSTED_PROXY_ADDRESSES'));
$settings['ilas_trusted_proxy_addresses'] = $ilas_trusted_proxy_contract['valid'];
$settings['ilas_trusted_proxy_addresses_invalid'] = $ilas_trusted_proxy_contract['invalid'];
if ($ilas_trusted_proxy_contract['valid'] !== []) {
  $settings['reverse_proxy'] = TRUE;
  $settings['reverse_proxy_addresses'] = $ilas_trusted_proxy_contract['valid'];
  $settings['reverse_proxy_trusted_headers'] =
    \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_FOR |
    \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_HOST |
    \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PORT |
    \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PROTO |
    \Symfony\Component\HttpFoundation\Request::HEADER_FORWARDED;
}

/**
 * SMTP password override.
 *
 * On Pantheon: type "runtime", scope "web", key "SMTP_PASSWORD".
 * Locally (DDEV): add SMTP_PASSWORD=<value> to .ddev/.env, then ddev restart.
 */
$smtp_pass = _ilas_get_secret('SMTP_PASSWORD');
if ($smtp_pass) {
  $config['symfony_mailer_lite.symfony_mailer_lite_transport.smtp']['configuration']['pass'] = $smtp_pass;
}

/**
 * Cloudflare Turnstile keys override.
 *
 * The Turnstile module stores its site key and secret key inside the Key
 * module's config entity "cloudflare_turnstile_keys". The config provider is
 * "config", which reads from key_provider_settings.key_value (a JSON string).
 * By overriding that JSON at runtime, `drush cim` cannot wipe the keys.
 *
 * On Pantheon: type "runtime", scope "web":
 *   TURNSTILE_SITE_KEY
 *   TURNSTILE_SECRET_KEY
 * Locally (DDEV): add to .ddev/.env, then ddev restart.
 */
$turnstile_site_key   = _ilas_get_secret('TURNSTILE_SITE_KEY');
$turnstile_secret_key = _ilas_get_secret('TURNSTILE_SECRET_KEY');
if ($turnstile_site_key || $turnstile_secret_key) {
  $config['key.key.cloudflare_turnstile_keys']['key_provider_settings']['key_value'] = json_encode([
    'site_key'   => $turnstile_site_key ?: '',
    'secret_key' => $turnstile_secret_key ?: '',
  ]);
  // The donation inquiry form shows and enforces the same challenge, wherever
  // both keys exist.
  $config['ilas_donation_inquiry.settings']['turnstile_site_key'] = $turnstile_site_key ?: '';
  $config['ilas_donation_inquiry.settings']['turnstile_secret_key'] = $turnstile_secret_key ?: '';
}

/**
 * TMGMT Google Translate API key override.
 *
 * On Pantheon: type "runtime", scope "web", key "TMGMT_GOOGLE_API_KEY".
 * Locally (DDEV): add TMGMT_GOOGLE_API_KEY=<value> to .ddev/.env, then ddev restart.
 */
$tmgmt_google_key = _ilas_get_secret('TMGMT_GOOGLE_API_KEY');
if ($tmgmt_google_key) {
  $config['tmgmt.translator.google']['settings']['api_key'] = $tmgmt_google_key;
}

/**
 * ILAS Site Assistant Cohere API key override.
 *
 * On Pantheon: type "runtime", scope "web", key "ILAS_COHERE_API_KEY".
 * Locally (DDEV): add ILAS_COHERE_API_KEY=<value> to .ddev/.env, then
 * ddev restart.
 */
$ilas_cohere_key = _ilas_get_secret('ILAS_COHERE_API_KEY');
if ($ilas_cohere_key) {
  $settings['ilas_cohere_api_key'] = $ilas_cohere_key;
}

/**
 * Residual Gemini API key override for Search API / vector integrations that
 * still resolve the exported runtime key entity.
 *
 * On Pantheon: type "runtime", scope "web", key "ILAS_GEMINI_API_KEY".
 * Locally (DDEV): add ILAS_GEMINI_API_KEY=<value> to .ddev/.env, then ddev restart.
 */
$ilas_gemini_key = _ilas_get_secret('ILAS_GEMINI_API_KEY');
if ($ilas_gemini_key) {
  $settings['ilas_gemini_api_key'] = $ilas_gemini_key;
}

/**
 * ILAS Site Assistant LegalServer intake URL override.
 *
 * On Pantheon: type "runtime", scope "web", key
 * "ILAS_LEGALSERVER_ONLINE_APPLICATION_URL".
 * Locally (DDEV): add ILAS_LEGALSERVER_ONLINE_APPLICATION_URL=<value> to
 * .ddev/.env, then ddev restart.
 */
$ilas_legalserver_online_application_url = _ilas_get_secret('ILAS_LEGALSERVER_ONLINE_APPLICATION_URL');
if ($ilas_legalserver_online_application_url) {
  $settings['ilas_site_assistant_legalserver_online_application_url'] = $ilas_legalserver_online_application_url;
}

/**
 * Langfuse observability API keys and rollout toggle.
 *
 * On Pantheon: type "runtime", scope "web":
 *   LANGFUSE_PUBLIC_KEY
 *   LANGFUSE_SECRET_KEY
 *   ILAS_LANGFUSE_ENABLED (optional override)
 *
 * Langfuse exports are live-only by default when credentials are present.
 * ILAS_LANGFUSE_ENABLED=1 explicitly enables non-live diagnostic exports;
 * ILAS_LANGFUSE_ENABLED=0 disables exports everywhere as a kill switch.
 *
 * Locally (DDEV): add to .ddev/.env, then ddev restart.
 */
$langfuse_pk = _ilas_get_secret('LANGFUSE_PUBLIC_KEY');
$langfuse_sk = _ilas_get_secret('LANGFUSE_SECRET_KEY');
$langfuse_environment = _ilas_raw_pantheon_environment();
$langfuse_environment = $langfuse_environment !== FALSE
  ? mb_strtolower(trim($langfuse_environment))
  : 'local';
// Outside live, a dedicated key pair is used when one is provided, so
// synthetic traces from test and dev can be kept apart from production
// traces (and revoked) without touching live's credentials. Its presence
// alone does not enable export; the toggle below still decides that.
if ($langfuse_environment !== 'live') {
  $langfuse_test_pk = _ilas_get_secret('LANGFUSE_TEST_PUBLIC_KEY');
  $langfuse_test_sk = _ilas_get_secret('LANGFUSE_TEST_SECRET_KEY');
  if ($langfuse_test_pk && $langfuse_test_sk) {
    $langfuse_pk = $langfuse_test_pk;
    $langfuse_sk = $langfuse_test_sk;
  }
}
$langfuse_enabled_raw = _ilas_get_secret('ILAS_LANGFUSE_ENABLED');
$langfuse_enabled = _ilas_read_boolean($langfuse_enabled_raw, $langfuse_environment === 'live');
$langfuse_toggle_set = is_string($langfuse_enabled_raw) && trim($langfuse_enabled_raw) !== '';
$settings['ilas_langfuse_override_channel'] = $langfuse_toggle_set
  ? 'settings.php runtime toggle ILAS_LANGFUSE_ENABLED -> getenv/pantheon_get_secret'
  : 'settings.php live-only default + runtime secrets';
if ($langfuse_enabled && $langfuse_pk && $langfuse_sk) {
  $config['ilas_site_assistant.settings']['langfuse']['enabled'] = TRUE;
  $config['ilas_site_assistant.settings']['langfuse']['public_key'] = $langfuse_pk;
  $config['ilas_site_assistant.settings']['langfuse']['secret_key'] = $langfuse_sk;
}
$config['ilas_site_assistant.settings']['langfuse']['environment'] = _ilas_observability_environment_name();

/**
 * Pinecone API key for AI Search vector database.
 * Key entity "pinecone_api_key" (config provider, empty default).
 *
 * On Pantheon: type "runtime", scope "web", key "ILAS_PINECONE_API_KEY".
 * Locally (DDEV): add ILAS_PINECONE_API_KEY=<value> to .ddev/.env, then ddev restart.
 */
$pinecone_key = _ilas_get_secret('ILAS_PINECONE_API_KEY');
if ($pinecone_key) {
  $config['key.key.pinecone_api_key']['key_provider_settings']['key_value'] = $pinecone_key;
}

/**
 * Per-environment vector collections.
 *
 * The assistant's search vectors are kept in each environment's own database
 * (table ilas_assistant_vector, vector database "ilas_local"), so one
 * environment can never read another's. The collection names below still get
 * an "-<env>" suffix outside live. That mattered while every environment
 * shared one Pinecone index, and it is kept so that pointing the servers back
 * at Pinecone stays a config change.
 *
 * To fill or rebuild an environment's collections:
 *   drush ilas:vector-backfill faq_vector --clear-first --until-complete
 *   drush ilas:vector-backfill resource_vector --clear-first --until-complete
 *   drush ilas:passages-rebuild
 *   drush ilas:vector-backfill passage_vector --clear-first --until-complete
 * Verify the effective value with
 *   drush config:get search_api.server.pinecone_vector_faq backend_config.database_settings.collection --include-overridden
 */
$ilas_vector_namespace_env = _ilas_raw_pantheon_environment();
if ($ilas_vector_namespace_env === FALSE || $ilas_vector_namespace_env === '') {
  $ilas_vector_namespace_env = getenv('IS_DDEV_PROJECT') === 'true' ? 'ddev' : '';
}
$ilas_vector_namespace_env = mb_strtolower(trim((string) $ilas_vector_namespace_env));
if ($ilas_vector_namespace_env !== '' && $ilas_vector_namespace_env !== 'live') {
  $ilas_vector_namespace_suffix = '-' . trim(preg_replace('/[^a-z0-9-]+/', '-', $ilas_vector_namespace_env), '-');
  $config['search_api.server.pinecone_vector_faq']['backend_config']['database_settings']['collection'] = 'faq_accordion_vector' . $ilas_vector_namespace_suffix;
  $config['search_api.server.pinecone_vector_resources']['backend_config']['database_settings']['collection'] = 'assistant_resources_vector' . $ilas_vector_namespace_suffix;
  $config['search_api.server.pinecone_vector_passages']['backend_config']['database_settings']['collection'] = 'assistant_passages_vector' . $ilas_vector_namespace_suffix;
}
unset($ilas_vector_namespace_env, $ilas_vector_namespace_suffix);

/**
 * ILAS Site Assistant vector-search rollout toggle.
 *
 * Runtime-only toggle. Sync config remains disabled-by-default so enablement
 * can be staged per environment without changing exported config. Pantheon
 * environments use the runtime secret; dev/test may also use a private flag
 * file when secrets do not propagate to the PHP runtime.
 */
$ilas_vector_search_raw = _ilas_get_secret('ILAS_VECTOR_SEARCH_ENABLED');
$ilas_vector_search_enabled = _ilas_read_boolean($ilas_vector_search_raw);
$ilas_vector_search_override_channel = NULL;
$ilas_vector_search_environment = _ilas_raw_pantheon_environment();
$ilas_vector_search_environment = $ilas_vector_search_environment !== FALSE
  ? mb_strtolower(trim($ilas_vector_search_environment))
  : 'local';

/**
 * ILAS Site Assistant request-time LLM rollout toggle.
 *
 * Runtime-only toggle. Exported config remains conservative. Hosted
 * environments opt in by providing ILAS_LLM_ENABLED together with the Cohere
 * runtime secret.
 */
$ilas_llm_enabled_raw = _ilas_get_secret('ILAS_LLM_ENABLED');
if (
  _ilas_read_boolean($ilas_llm_enabled_raw)
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['llm']['enabled'] = TRUE;
  $settings['ilas_llm_override_channel'] = 'settings.php runtime toggle ILAS_LLM_ENABLED -> getenv/pantheon_get_secret';
}

/**
 * ILAS Site Assistant grounded answer generation rollout toggle (TOVR-18).
 *
 * Runtime-only toggle. Exported config keeps llm.generation.enabled FALSE.
 * Hosted environments opt in by providing ILAS_LLM_GENERATION_ENABLED; it has
 * no effect unless ILAS_LLM_ENABLED and the Cohere runtime key are also set.
 */
$ilas_llm_generation_enabled_raw = _ilas_get_secret('ILAS_LLM_GENERATION_ENABLED');
if (
  _ilas_read_boolean($ilas_llm_generation_enabled_raw)
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['llm']['generation']['enabled'] = TRUE;
  $settings['ilas_llm_generation_override_channel'] = 'settings.php runtime toggle ILAS_LLM_GENERATION_ENABLED -> getenv/pantheon_get_secret';
}

/**
 * ILAS Site Assistant Spanish crisis replies (audit backlog B-002).
 *
 * Exported config keeps safety_spanish_replies FALSE. The Spanish wording is
 * a draft until a fluent speaker has reviewed it, so it is switched on here
 * for local, dev and test only. Live opts in after sign-off by setting
 * ILAS_SAFETY_SPANISH_REPLIES=1; the same variable set to 0 switches it off
 * in any environment. With it off, a Spanish crisis message still gets the
 * crisis reply, in English, with the same phone numbers.
 */
$ilas_safety_spanish_replies = in_array($ilas_vector_search_environment, ['local', 'dev', 'test'], TRUE);
$ilas_safety_spanish_replies = _ilas_read_boolean(_ilas_get_secret('ILAS_SAFETY_SPANISH_REPLIES'), $ilas_safety_spanish_replies);
if ($ilas_safety_spanish_replies) {
  $config['ilas_site_assistant.settings']['safety_spanish_replies'] = TRUE;
}

if (
  !$ilas_vector_search_enabled &&
  in_array($ilas_vector_search_environment, ['dev', 'test'], TRUE) &&
  !empty($settings['file_private_path']) &&
  is_string($settings['file_private_path'])
) {
  $ilas_vector_search_flag_path = rtrim($settings['file_private_path'], '/')
    . '/ilas-vector-search-enabled.txt';
  if (_ilas_read_boolean_file($ilas_vector_search_flag_path)) {
    $ilas_vector_search_enabled = TRUE;
    $ilas_vector_search_override_channel = 'settings.php runtime toggle -> private flag file';
  }
}

if ($ilas_vector_search_enabled && $ilas_vector_search_override_channel === NULL) {
  $ilas_vector_search_override_channel = 'settings.php runtime toggle -> getenv/pantheon_get_secret';
}

if (
  $ilas_vector_search_enabled
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['vector_search']['enabled'] = TRUE;
  $settings['ilas_vector_search_override_channel'] = $ilas_vector_search_override_channel;
}

/**
 * ILAS Site Assistant passage retrieval rollout toggle.
 *
 * Exported config keeps passage_retrieval.mode "off". An environment opts in
 * with ILAS_PASSAGE_RETRIEVAL_MODE=on; "off" there switches it off whatever
 * the config says. Passage retrieval also needs vector search to be on.
 */
$ilas_passage_retrieval_mode = mb_strtolower(trim((string) _ilas_get_secret('ILAS_PASSAGE_RETRIEVAL_MODE')));
if (
  in_array($ilas_passage_retrieval_mode, ['on', 'off'], TRUE)
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['passage_retrieval']['mode'] = $ilas_passage_retrieval_mode;
  $settings['ilas_passage_retrieval_override_channel'] = 'settings.php runtime toggle ILAS_PASSAGE_RETRIEVAL_MODE -> getenv/pantheon_get_secret';
}

/**
 * ILAS Site Assistant: PDFs offered next to an answer.
 *
 * Exported config keeps pdf_passages.mode "off". An environment opts in with
 * ILAS_PDF_PASSAGES_MODE=on; "off" there switches it off whatever the config
 * says. PDFs are offered only where passage retrieval is on as well.
 */
$ilas_pdf_passages_mode = mb_strtolower(trim((string) _ilas_get_secret('ILAS_PDF_PASSAGES_MODE')));
if (
  in_array($ilas_pdf_passages_mode, ['on', 'off'], TRUE)
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['pdf_passages']['mode'] = $ilas_pdf_passages_mode;
  $settings['ilas_pdf_passages_override_channel'] = 'settings.php runtime toggle ILAS_PDF_PASSAGES_MODE -> getenv/pantheon_get_secret';
}

/**
 * Voyage AI reranking API key.
 *
 * On Pantheon: type "runtime", scope "web", key "ILAS_VOYAGE_API_KEY".
 * Locally (DDEV): add ILAS_VOYAGE_API_KEY=<value> to .ddev/.env, then ddev restart.
 */
$voyage_key = _ilas_get_secret('ILAS_VOYAGE_API_KEY');
if ($voyage_key) {
  $settings['ilas_voyage_api_key'] = $voyage_key;
}

/**
 * Voyage AI reranking rollout toggle.
 *
 * Runtime-only toggle. Disabled by default in config and enabled only when
 * ILAS_VOYAGE_ENABLED resolves truthy for an approved environment.
 */
$voyage_enabled_raw = _ilas_get_secret('ILAS_VOYAGE_ENABLED');
if (
  _ilas_read_boolean($voyage_enabled_raw)
  && in_array($ilas_vector_search_environment, ['local', 'dev', 'test', 'live'], TRUE)
) {
  $config['ilas_site_assistant.settings']['voyage']['enabled'] = TRUE;
}

/**
 * Sentry error tracking via drupal/raven.
 *
 * On Pantheon: type "runtime", scope "web", key "SENTRY_DSN".
 * Locally (DDEV): add SENTRY_DSN=<value> to .ddev/.env, then ddev restart.
 */
$observability_environment = _ilas_observability_environment_name();
$observability_release = _ilas_observability_release();
$observability_git_sha = _ilas_observability_git_sha();
$observability_site_name = _ilas_observability_site_name();
$observability_site_id = _ilas_observability_site_id();
$observability_pantheon_env = _ilas_raw_pantheon_environment() ?: '';
$observability_multidev = _ilas_observability_multidev_name() ?? '';
$public_site_url = getenv('PUBLIC_SITE_URL') ?: '';
$sentry_browser_dsn = _ilas_get_secret('SENTRY_BROWSER_DSN');
$sentry_dsn = _ilas_get_secret('SENTRY_DSN');
$sentry_public_dsn = $sentry_browser_dsn ?: $sentry_dsn;
$sentry_browser_enabled = $sentry_public_dsn !== FALSE && $sentry_public_dsn !== '';
$trace_targets_frontend = [
  '^/assistant(?:/|$)',
  '^/assistant/api(?:/|$)',
];
$trace_targets_backend = [];
if ($public_site_url !== '') {
  $site_host = parse_url($public_site_url, PHP_URL_HOST);
  if (is_string($site_host) && $site_host !== '') {
    $escaped_host = preg_quote($site_host, '/');
    $trace_targets_frontend[] = '^https?://' . $escaped_host . '(?:/|$)';
    $trace_targets_backend[] = '^https?://' . $escaped_host . '(?:/|$)';
  }
}
// Local development stays out of Sentry: drush eval typos, DDEV host
// resolution failures, etc. polluted the shared project (Sentry audit
// 2026-07-07). Set ILAS_SENTRY_FORCE_LOCAL=1 in .ddev/.env to opt back in
// when testing the Sentry integration itself.
$sentry_enabled = $sentry_dsn
  && ($observability_environment !== 'local' || getenv('ILAS_SENTRY_FORCE_LOCAL') === '1');
if ($sentry_enabled) {
  $config['raven.settings']['client_key'] = $sentry_dsn;
  $config['raven.settings']['public_dsn'] = $sentry_public_dsn;
  $config['raven.settings']['environment'] = $observability_environment;
  $config['raven.settings']['release'] = $observability_release;
  $config['raven.settings']['request_tracing'] = TRUE;
  $config['raven.settings']['traces_sample_rate'] = _ilas_observability_sentry_sample_rate('php_traces');
  $config['raven.settings']['browser_traces_sample_rate'] = $sentry_browser_enabled ? _ilas_observability_sentry_sample_rate('browser_traces') : NULL;
  $config['raven.settings']['javascript_error_handler'] = $sentry_browser_enabled;
  $config['raven.settings']['auto_session_tracking'] = $sentry_browser_enabled;
  $config['raven.settings']['send_client_reports'] = $sentry_browser_enabled;
  $config['raven.settings']['show_report_dialog'] = $observability_environment !== 'pantheon-live';
  $config['raven.settings']['drush_error_handler'] = TRUE;
  $config['raven.settings']['drush_tracing'] = TRUE;
  $config['raven.settings']['cli_enable_logs'] = TRUE;
  $config['raven.settings']['trace_propagation_targets_frontend'] = array_values(array_unique($trace_targets_frontend));
  $config['raven.settings']['trace_propagation_targets_backend'] = array_values(array_unique($trace_targets_backend));
  $config['raven.settings']['log_levels'] = [
    'emergency' => TRUE,
    'alert' => TRUE,
    'critical' => TRUE,
    'error' => TRUE,
    'warning' => ($observability_environment !== 'local'),
    'notice' => FALSE,
    'info' => FALSE,
    'debug' => FALSE,
  ];
  $config['raven.settings']['logs_log_levels'] = $config['raven.settings']['log_levels'];
  // 403s are not sent to Sentry, for the same reason 404s are not
  // (redirect_404 suppress_404): on a public site they are almost entirely
  // anonymous requests for /admin and other protected paths, which is access
  // control working. Core logs every one to the 'access denied' channel at
  // warning, and Sentry grouped them all into one permanently open issue
  // (PHP-8J). They remain in Drupal's own log.
  $config['raven.settings']['ignored_channels'] = ['access denied'];
  // CSP violation reports are NOT routed to Sentry (reversal of the PHP-12
  // decision): browsers POST them straight to Sentry's security endpoint,
  // bypassing all before_send scrubbing (client IPs stored), and they consumed
  // ~97% of event quota — 121k of 125k lifetime events, mostly the Cloudflare
  // RUM beacon before it was CSP-allowlisted (Sentry audit 2026-07-07).
  // seckit's own report-uri is blank, so no CSP reports are emitted at all.
  $config['raven.settings']['seckit_set_report_uri'] = FALSE;
}

// Only monitor cron on production-like environments. Pantheon dev cron is
// traffic-dependent and runs sporadically — monitoring it generates constant
// missed check-in noise with no operational signal.
$sentry_cron_monitor_id = _ilas_get_secret('SENTRY_CRON_MONITOR_ID');
if ($sentry_cron_monitor_id && in_array($observability_environment ?? '', ['pantheon-live', 'pantheon-test'], TRUE)) {
  $config['raven.settings']['cron_monitor_id'] = $sentry_cron_monitor_id;
}

// Pin the Search API Solr site hash on Pantheon.
//
// search_api_solr stamps every Solr document with this hash and, when it is
// not set here, keeps it in Drupal state, which lives in the database. A
// database clone therefore replaced an environment's hash with the source
// environment's, while its Solr core still held documents under the old one;
// results with a foreign hash are dropped, so site search on dev and test
// returned nothing (found 2026-11-18). With the hash in settings a clone can
// no longer change it. The value is the one live has always used, so live's
// existing documents stay valid. Local development keeps its own hash.
if (_ilas_raw_pantheon_environment()) {
  $settings['search_api_solr.site_hash'] = '5vu4cl';
}

// The weekly vendor contract check sends one real request to each outside API
// (Langfuse, Cohere, Voyage, Pinecone) and logs an error for any that no
// longer accepts it. It runs from cron on live only, where the provider keys
// are; `drush ilas:vendor-contract-check` runs it anywhere on demand.
if (_ilas_observability_environment_name() === 'pantheon-live') {
  $config['ilas_site_assistant.settings']['vendor_contract_check']['enabled'] = TRUE;
}

// The source-governance stale-ratio alert asks content ops to review sources.
// That review happens on live only; dev and test hold an unreviewed copy of
// live content and are queried by eval traffic, so the alert there is always
// firing and never actionable (Sentry PHP-AR). Outside live it is logged at
// notice instead of warning. The threshold itself is unchanged everywhere.
if (_ilas_observability_environment_name() !== 'pantheon-live') {
  $config['ilas_site_assistant.settings']['source_governance']['stale_ratio_alert_enabled'] = FALSE;
}

$settings['ilas_observability'] = _ilas_observability_settings();
$settings['ilas_observability']['pantheon_site_name'] = $observability_site_name;
$settings['ilas_observability']['pantheon_site_id'] = $observability_site_id ?? '';
$settings['ilas_observability']['pantheon_environment'] = $observability_pantheon_env;
$settings['ilas_observability']['multidev_name'] = $observability_multidev;
$settings['ilas_observability']['release'] = $observability_release ?? '';
$settings['ilas_observability']['git_sha'] = $observability_git_sha ?? '';
$settings['ilas_observability']['public_site_url'] = $public_site_url;

/**
 * Assistant diagnostics token for private machine-auth health/metrics access.
 *
 * On Pantheon: type "runtime", scope "web", key
 * "ILAS_ASSISTANT_DIAGNOSTICS_TOKEN".
 * Locally (DDEV): add ILAS_ASSISTANT_DIAGNOSTICS_TOKEN=<value> to .ddev/.env,
 * then ddev restart.
 */
$ilas_assistant_diagnostics_token = _ilas_get_secret('ILAS_ASSISTANT_DIAGNOSTICS_TOKEN');
if ($ilas_assistant_diagnostics_token) {
  $settings['ilas_assistant_diagnostics_token'] = $ilas_assistant_diagnostics_token;
}

/**
 * Redis object cache (Pantheon Object Cache add-on / DDEV redis service).
 * No-ops when no Redis service is reachable, so CI and plain checkouts
 * stay on the database cache backend.
 */
include __DIR__ . '/settings.redis.php';

/**
 * Solr search per-environment connector overrides.
 */
include __DIR__ . '/settings.solr.php';

/**
 * Include DDEV settings if present.
 * Safe: this file doesn't exist on Pantheon.
 */
$ddev_settings = __DIR__ . '/settings.ddev.php';
if (is_readable($ddev_settings)) {
  require $ddev_settings;
}

/**
 * Include local settings LAST so it can override DDEV.
 */
$local_settings = __DIR__ . '/settings.local.php';
if (file_exists($local_settings)) {
  include $local_settings;
}

// Include settings required for Redis cache.
if ((file_exists(__DIR__ . '/settings.ddev.redis.php') && getenv('IS_DDEV_PROJECT') == 'true')) {
  include __DIR__ . '/settings.ddev.redis.php';
}
