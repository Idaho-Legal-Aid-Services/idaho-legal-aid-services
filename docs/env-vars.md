# Environment Variables

This document is intentionally organized by where a value belongs. The biggest
source of confusion in this repo is mixing:

- Pantheon runtime secrets
- GitHub Actions secrets/variables
- Pantheon support inputs
- local-only DDEV values

## Pantheon Runtime Secrets

These are values the Drupal runtime or Pantheon Quicksilver hooks actually read
on hosted environments.

### Sentry

- `SENTRY_DSN`
  - Required backend Sentry DSN.
- `SENTRY_BROWSER_DSN`
  - Optional browser/frontend DSN.
  - If omitted, runtime falls back to `SENTRY_DSN`.
- `SENTRY_CRON_MONITOR_ID`
  - Optional Sentry cron monitor slug for Drupal cron.

### ILAS Site Assistant

- `ILAS_COHERE_API_KEY`
  - Runtime-only request-time Cohere API key for bounded ambiguous-intent
    classification.
- `ILAS_LLM_ENABLED`
  - Runtime-only rollout toggle for request-time assistant classification.
  - Honored on `local`, `dev`, `test`, and `live` when set truthy.
- `ILAS_LLM_GENERATION_ENABLED`
  - Runtime-only rollout toggle for grounded answer generation (Cohere writes
    a short cited answer from retrieved FAQ/resource content).
  - Honored on `local`, `dev`, `test`, and `live` when set truthy.
  - Has no effect on its own: it requires `ILAS_LLM_ENABLED=1` plus
    `ILAS_COHERE_API_KEY`. Stored config keeps `llm.generation.enabled` false
    and the admin checkbox stays disabled on live.
- `ILAS_ASSISTANT_DIAGNOSTICS_TOKEN`
  - Runtime-only machine-auth token for guarded assistant diagnostics metadata
    and private observability endpoints.
  - Required for a live assistant API proof request that returns sanitized
    `diagnostics.generation.*` metadata.
- `ILAS_GEMINI_API_KEY`
  - Optional runtime API key retained only for residual Search API AI paths
    that still prove a Gemini dependency.
  - The active Pinecone embeddings path no longer reads Gemini.
- `ILAS_PINECONE_API_KEY`
  - Required runtime Pinecone API key for vector index queries and refreshes.
- `ILAS_VECTOR_SEARCH_ENABLED`
  - Runtime-only rollout toggle for vector retrieval supplementation.
  - Truthy values are honored on `local`, `dev`, `test`, and `live`.
  - `live` remains runtime-only: stored Drupal config stays `false`, the admin
    form stays disabled on live, and rollout/rollback are secret +
    cache-clear driven.
  - On `dev` / `test`, `settings.php` also checks
    `private://ilas-vector-search-enabled.txt` whenever vector search is still
    effectively disabled, including the case where a site-level falsey secret
    masks an env-level enablement override.
- `ILAS_VOYAGE_API_KEY`
  - Runtime Voyage AI API key for Pinecone embeddings and second-stage
    reranking.
- `ILAS_VOYAGE_ENABLED`
  - Runtime-only rollout toggle for Voyage reranking.
  - Honored on `local`, `dev`, `test`, and `live` when set truthy.
- `ILAS_LEGALSERVER_ONLINE_APPLICATION_URL`
  - Required runtime-only LegalServer intake URL for assistant health checks.
  - Must be an absolute `https` URL and include the LegalServer `pid` and `h`
    query keys.
  - Required on Pantheon `dev`, `test`, and `live` if you want
    `checks.retrieval_configuration` to stay healthy across promotion.

## GitHub Actions Secrets and Variables

These are used by CI/release workflows, not by Drupal runtime.

### GitHub Actions secrets

- `SENTRY_AUTH_TOKEN`
  - Used for Sentry release creation and source-map upload.
- `GITGUARDIAN_API_KEY`
  - Used by the dedicated GitHub Actions `GitGuardian CI` workflow for
    `ggshield` secret scanning.
  - Prefer a GitGuardian service-account token when the workspace is on the
    Business plan; otherwise use a personal access token from the GitGuardian
    API section.

### GitHub Actions variables

- `SENTRY_ORG_SLUG`
- `SENTRY_PROJECT_SLUG_BROWSER`

## Pantheon Support / Account-Side Inputs

These values are needed for operator workflows, but Drupal does not read them
at runtime on Pantheon.

### Reference-only Sentry values

- `SENTRY_ORG_SLUG`
- `SENTRY_PROJECT_SLUG_PHP`
- `SENTRY_PROJECT_SLUG_BROWSER`

These may be written in docs because they are not credentials, but do not put
DSNs or auth tokens in committed files.

## Environment / Metadata

These are either provided by Pantheon automatically or used as safe metadata.

- `PUBLIC_SITE_URL`
- `PANTHEON_SITE_NAME`
- `PANTHEON_SITE_ID`
- `PANTHEON_ENVIRONMENT`
- `PANTHEON_DEPLOYMENT_IDENTIFIER`
- `GITHUB_SHA`
- `SOURCE_VERSION`

### `ILAS_CANONICAL_BASE_URL` (optional override)

Overrides the canonical base URL that emitted SEO metadata advertises —
canonical, shortlink, hreflang alternates, `og:url`, social images and the
JSON-LD graph. It does **not** redirect anything.

Normally leave it unset. `_ilas_canonical_base_url()` in
`web/sites/default/settings.php` derives the right value per environment: the
production apex on Live, the environment's own platform hostname on Dev, Test
and multidevs, and an empty string (feature disabled) off Pantheon.

Two legitimate uses:

- **Pre-Live verification, timeboxed.** Set it to `https://idaholegalaid.org`
  on Dev to prove the rewrite fires, then **unset it**. Leaving it set makes
  Dev advertise production canonicals.
- **Kill switch.** Set it to an unparseable value such as `-` to disable the
  rewrite instantly with no deploy; `CanonicalHost::normalizeBase()` returns an
  empty string and every consumer no-ops.

## Local DDEV

Use local-only files for local values. Do not commit real credentials.

- Use `.ddev/.env` or `.ddev/.env.local`
- Start from `.ddev/.env.example`
- Put `ILAS_COHERE_API_KEY`, `ILAS_GEMINI_API_KEY`, and
  `ILAS_PINECONE_API_KEY` only in local env
  files, never in committed config.
- Put `ILAS_VOYAGE_API_KEY` only in local env files, never in committed
  config.
- Keep `ILAS_LLM_ENABLED=0` by default and only set it to `1` when
  intentionally verifying request-time Cohere rollout behavior.
- Keep `ILAS_LLM_GENERATION_ENABLED=0` by default and only set it to `1`
  (together with `ILAS_LLM_ENABLED=1`) when intentionally verifying grounded
  answer generation.
- Keep `ILAS_VECTOR_SEARCH_ENABLED=0` by default and only set it to `1` when
  intentionally verifying vector rollout behavior.
- To check the assistant's answers, search the way the hosted sites do:
  `ILAS_VECTOR_SEARCH_ENABLED=1` and `ILAS_VOYAGE_ENABLED=0` in the local env
  file. `.ddev/config.yaml` already switches page-text search and PDF offers on
  (`ILAS_PASSAGE_RETRIEVAL_MODE`, `ILAS_PDF_PASSAGES_MODE`). With the reranker
  on, a limit can look right locally and be wrong on the hosted sites.
- Set `ILAS_LOCAL_BROWSER_OBSERVABILITY=1` only if you intentionally want local
  browser injection when the corresponding secrets exist

## Hosted Pantheon Rules

- Prefer Pantheon runtime secrets for hosted credentials.
- Do not commit DSNs, auth tokens, API keys, license keys, or browser snippets.
- Pantheon release tagging comes from `PANTHEON_DEPLOYMENT_IDENTIFIER`.
- `SENTRY_AUTH_TOKEN` belongs in GitHub Actions, not Pantheon runtime, unless
  you have a very specific operational reason outside this repo's normal flow.
