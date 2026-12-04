#!/usr/bin/env bash
# Every fast test suite, in one command: npm run test:fast
#
# Run this after any change to custom code instead of choosing tests by name.
# Roughly a third of the assistant module's unit tests read a source file as
# text (file_get_contents + assertStringContainsString), so the tests a change
# can break are not discoverable from the name of the file being changed. The
# suites below take well under a minute together; the only other place they
# all run is the publish gate.
#
# What runs (both defined in scripts/ci/publish-gates.lib.sh, so this list
# cannot drift from the publish gate):
#   - gate_vc_pure      phpunit.pure.xml + the custom-unit testsuite
#   - gate_node_suites  widget hardening, generation sources, browser JS tests
#
# Needs no DDEV and no network.
#
# Usage:
#   scripts/ci/test-fast.sh            run the suites
#   scripts/ci/test-fast.sh --staged   run them only when the files staged for
#                                      commit include custom code (used by the
#                                      pre-commit hook)
#
# ILAS_SKIP_FAST_TESTS=1 skips the --staged run, for the case where another
# session's unfinished work in the shared checkout is what fails. The suites
# test the working tree, not the staged snapshot.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
cd "$REPO_ROOT"

# Paths whose changes the fast suites cover.
FAST_TEST_PATHS='^(web/modules/custom/|web/themes/custom/b5subtheme/(js|tests)/|scripts/smoke/|scripts/ci/test-fast\.sh$|scripts/ci/publish-gates\.lib\.sh$|phpunit(\.pure)?\.xml$)'

MODE="${1:-}"
case "$MODE" in
  "") ;;
  --staged)
    if [[ "${ILAS_SKIP_FAST_TESTS:-}" == "1" ]]; then
      echo "test:fast SKIPPED (ILAS_SKIP_FAST_TESTS=1). Run 'npm run test:fast' before publishing."
      exit 0
    fi
    staged="$(git diff --cached --name-only --diff-filter=ACMRD 2>/dev/null || true)"
    if ! grep -Eq "$FAST_TEST_PATHS" <<<"$staged"; then
      echo "test:fast: no custom code staged; fast suites not needed."
      exit 0
    fi
    echo "test:fast: custom code staged; running the fast suites before the commit."
    ;;
  *)
    echo "Usage: scripts/ci/test-fast.sh [--staged]" >&2
    exit 2
    ;;
esac

# Inside a git hook GIT_DIR and GIT_INDEX_FILE point at this checkout. Several
# unit tests build throwaway repositories and run "git add" in them; with those
# variables inherited they would write to the real index.
if local_env="$(git rev-parse --local-env-vars 2>/dev/null)"; then
  # shellcheck disable=SC2086  # word splitting is the point: one name per word
  unset $local_env
fi

# shellcheck source=./publish-gates.lib.sh
source "$REPO_ROOT/scripts/ci/publish-gates.lib.sh"

# Private artifact directory. The library's default is shared with the publish
# gate, which another session may be running in this checkout right now;
# initialising a run there would delete its junit files mid-run.
FAST_TMP="$(mktemp -d "${TMPDIR:-/tmp}/ilas-test-fast.XXXXXX")"
trap 'rm -rf "$FAST_TMP"' EXIT
# shellcheck disable=SC2034  # read by the gate functions in the sourced library
ILAS_PUBLISH_GATES_OUTPUT_DIR="$FAST_TMP"
ILAS_PUBLISH_GATES_SUMMARY_FILE="$FAST_TMP/phpunit-summary.txt"
ILAS_PUBLISH_GATES_JUNIT_DIR="$FAST_TMP/junit"
publish_gates_init_run "test-fast"

started=$SECONDS
# Each gate prints a FAIL block and exits non-zero on its first failing suite.
gate_vc_pure
gate_node_suites

echo ""
echo "test:fast PASS ($((SECONDS - started))s): phpunit pure + custom-unit, node suites"
