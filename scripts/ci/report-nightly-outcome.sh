#!/usr/bin/env bash

# Opens, updates or closes the GitHub issue that says the weekly assistant
# nightly workflow is failing.
#
# The workflow failed 35 times in a row between 2026-05 and 2026-12 and
# nobody was told. For three of those months it was reporting a real defect
# in the chat widget. This is the same pattern the daily site smoke uses:
# one issue per failing streak, a comment for each later failure, and the
# issue closed by the first run that passes.
#
# Usage:
#   report-nightly-outcome.sh "<job name>=<result>" ["<job name>=<result>" ...]
#
# <result> is the job's result as GitHub reports it. "success" and "skipped"
# pass; anything else, including an empty value, counts as not passed.
#
# Environment:
#   GH_TOKEN, GH_REPO   for gh
#   RUN_URL             link to the workflow run, written into the issue

set -euo pipefail

TITLE="Assistant nightly quality failing"
LABEL="nightly-failure"

if (( $# == 0 )); then
  echo "usage: report-nightly-outcome.sh \"<job name>=<result>\" ..." >&2
  exit 2
fi

failed=()
for pair in "$@"; do
  if [[ "$pair" != *=* ]]; then
    echo "Not a \"<job name>=<result>\" pair: $pair" >&2
    exit 2
  fi
  case "${pair##*=}" in
    success | skipped) ;;
    *) failed+=("$pair") ;;
  esac
done

existing="$(gh issue list --state open --label "$LABEL" --search "in:title \"$TITLE\"" --json number --jq '.[0].number // empty')"

if (( ${#failed[@]} == 0 )); then
  if [[ -n "$existing" ]]; then
    gh issue close "$existing" --comment "Passing again: ${RUN_URL:-}"
    echo "Closed issue #$existing: the nightly passes again."
  else
    echo "The nightly passed and no failure issue is open."
  fi
  exit 0
fi

body="$(mktemp)"
trap 'rm -f "$body"' EXIT
{
  echo "The weekly assistant nightly workflow did not pass."
  echo ""
  echo "- Run: ${RUN_URL:-}"
  echo ""
  echo "Jobs that did not pass:"
  for pair in "${failed[@]}"; do
    echo "- ${pair%%=*}: ${pair##*=}"
  done
  echo ""
  echo "The run page shows the step each job stopped at. A step before the"
  echo "tests (installing a browser, setting up DDEV) points at the runner;"
  echo "a failed test step points at the site or the tests."
} > "$body"

if [[ -n "$existing" ]]; then
  gh issue comment "$existing" --body-file "$body"
  echo "Commented on issue #$existing."
else
  gh label create "$LABEL" --color B60205 \
    --description "The weekly assistant nightly workflow failed" --force
  gh issue create --title "$TITLE" --label "$LABEL" --body-file "$body"
fi
