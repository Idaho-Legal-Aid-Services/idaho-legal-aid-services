#!/usr/bin/env bash
# Local mirror of GitHub's static-analysis + widget-hardening jobs.
#
# Runs phpcs, PHPStan and the node suites on their own, for a quick loop while
# fixing a finding. Since 2026-12 the strict pre-push hook and
# publish-gate-local.sh run the same checks themselves (gate_static_analysis
# and gate_node_suites in scripts/ci/publish-gates.lib.sh), so running this
# before a push is no longer required.
#
# The slow a11y suite keeps its own command (gate:a11y-local): a fresh DDEV
# install in every pre-push would make iteration painful.
#
# Total runtime: ~30s-2min depending on cache state.
#
# Related entry points:
#   npm run gate:publish-local   — deploy-bound test gates (PHPUnit, etc.)
#   npm run gate:github-local    — this script (phpcs + phpstan + widget)
#   npm run gate:a11y-local      — local DDEV a11y suite (~10 min, requires DDEV)

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
cd "$REPO_ROOT"

echo "=== gate:github-local: mirrors GitHub static-analysis + widget-hardening ==="
echo "[note] Catches PHPCS/PHPStan/widget regressions before push, not after."
echo ""

run_step() {
  local label="$1"
  shift
  echo "--- ${label} ---"
  if "$@"; then
    echo "[pass] ${label}"
    echo ""
  else
    local rc=$?
    echo ""
    echo "=== gate:github-local: FAIL at ${label} (exit ${rc}) ==="
    echo "Reproducer: $*"
    exit "$rc"
  fi
}

run_step "composer phpcs" composer phpcs
run_step "composer phpstan" composer phpstan
run_step "widget hardening (P3-EXT-01)" \
  node web/modules/custom/ilas_site_assistant/tests/js/run-assistant-widget-hardening.mjs
run_step "widget grounded-generation sources (TOVR-18)" \
  node web/modules/custom/ilas_site_assistant/tests/js/run-assistant-widget-generation-sources.mjs
run_step "browser observability node tests" \
  npm run --silent test:assistant:js

echo "=== gate:github-local: PASS ==="
