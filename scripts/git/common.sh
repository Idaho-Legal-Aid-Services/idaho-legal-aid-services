#!/usr/bin/env bash

GIT_HELPER_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ -z "${REPO_ROOT:-}" ]]; then
  if ! REPO_ROOT="$(git rev-parse --show-toplevel 2>/dev/null)"; then
    REPO_ROOT="$(cd "$GIT_HELPER_DIR/../.." && pwd)"
  fi
fi
DEFAULT_REMOTES=(origin github)

info() {
  printf '[info] %s\n' "$*"
}

ok() {
  printf '[ok] %s\n' "$*"
}

warn() {
  printf '[warn] %s\n' "$*" >&2
}

err() {
  printf '[error] %s\n' "$*" >&2
}

require_command() {
  local cmd="$1"

  if ! command -v "$cmd" >/dev/null 2>&1; then
    err "Required command not found: $cmd"
    exit 1
  fi
}

print_cmd() {
  local rendered=()
  local arg
  for arg in "$@"; do
    printf -v arg '%q' "$arg"
    rendered+=("$arg")
  done
  printf '[dry-run] %s\n' "${rendered[*]}"
}

ensure_named_branch() {
  local branch="${1:-}"

  if [[ -n "$branch" ]]; then
    echo "$branch"
    return 0
  fi

  branch="$(git -C "$REPO_ROOT" rev-parse --abbrev-ref HEAD)"
  if [[ "$branch" == "HEAD" ]]; then
    err "Detached HEAD detected. Pass --branch explicitly."
    exit 1
  fi

  echo "$branch"
}

require_local_branch() {
  local branch="$1"
  if ! git -C "$REPO_ROOT" show-ref --verify --quiet "refs/heads/$branch"; then
    err "Local branch '$branch' does not exist."
    exit 1
  fi
}

warn_if_worktree_dirty() {
  if [[ -n "$(git -C "$REPO_ROOT" status --porcelain)" ]]; then
    warn "Worktree has uncommitted changes."
  fi
}

fetch_remote() {
  local remote="$1"
  info "Fetching $remote..."
  git -C "$REPO_ROOT" fetch --prune "$remote"
}

remote_ref_exists() {
  local remote="$1"
  local branch="$2"
  git -C "$REPO_ROOT" show-ref --verify --quiet "refs/remotes/$remote/$branch"
}

describe_remote_status() {
  # Emit a 4-column tab-separated record:
  #   col1: status token — in-sync | local-ahead | remote-ahead | diverged | missing
  #   col2: remote_only commit count (commits remote has that local lacks)
  #   col3: local_only commit count (commits local has that remote lacks)
  #   col4: recovery command (non-empty for drift types; empty for in-sync and local-ahead)
  #
  # PIPE-06: 4th column = recovery command.
  # Backward-compat: existing 3-column consumers (IFS=$'\t' read -r STATUS C2 C3) silently
  # drop the 4th column; new consumers read all 4 columns for the recovery command.
  local remote="$1"
  local branch="$2"
  local raw=""
  local remote_only=""
  local local_only=""
  local status=""
  local recovery=""

  if ! remote_ref_exists "$remote" "$branch"; then
    recovery="git remote add $remote <url>; git fetch $remote"
    printf 'missing\t-\t-\t%s\n' "$recovery"
    return 0
  fi

  raw="$(git -C "$REPO_ROOT" rev-list --left-right --count "$remote/$branch...$branch")"
  read -r remote_only local_only <<< "$raw"

  if [[ "$remote_only" == "0" && "$local_only" == "0" ]]; then
    status="in-sync"
  elif [[ "$remote_only" == "0" ]]; then
    status="local-ahead"
  elif [[ "$local_only" == "0" ]]; then
    status="remote-ahead"
  else
    status="diverged"
  fi

  # PIPE-06: compute recovery command from (status, remote) pair.
  case "$status:$remote" in
    missing:*)
      recovery="git remote add $remote <url>; git fetch $remote" ;;
    remote-ahead:github)
      recovery="npm run git:sync-master" ;;
    remote-ahead:origin)
      recovery="npm run git:reconcile-origin" ;;
    diverged:github)
      recovery="git log --left-right --cherry-pick --oneline github/$branch...$branch; npm run git:sync-master" ;;
    diverged:origin)
      recovery="git log --left-right --cherry-pick --oneline origin/$branch...$branch; npm run git:reconcile-origin" ;;
    in-sync:*|local-ahead:*)
      recovery="" ;;
    *)
      recovery="(unknown drift type: $status)" ;;
  esac

  printf '%s\t%s\t%s\t%s\n' "$status" "$remote_only" "$local_only" "$recovery"
}

print_remote_status() {
  local remote="$1"
  local branch="$2"
  local status="$3"
  local remote_only="$4"
  local local_only="$5"

  case "$status" in
    in-sync)
      ok "$remote/$branch matches local $branch"
      ;;
    local-ahead)
      warn "$remote/$branch is behind local $branch by $local_only commit(s)"
      ;;
    remote-ahead)
      err "$remote/$branch is ahead of local $branch by $remote_only commit(s)"
      ;;
    diverged)
      err "$remote/$branch diverged from local $branch (remote_only=$remote_only local_only=$local_only)"
      ;;
    missing)
      warn "$remote/$branch does not exist on the remote"
      ;;
    *)
      err "Unknown status '$status' for $remote/$branch"
      exit 1
      ;;
  esac
}

# Lists the checks of a pull request that did not pass.
#
# Reads the JSON of `gh pr view <n> --json statusCheckRollup` on stdin and
# prints one "name: outcome" line for every check that is not a success, a
# skip or neutral, including one that is still running. Prints nothing when
# every check passed.
#
# `gh pr checks --watch` cannot be used for this decision: gh 2.45 shows a
# cancelled job as "fail" but still exits 0, so a job cancelled at its time
# limit let a pull request through on 2026-11-20.
#
# With --jobs it prints, for the same checks, one line of five fields
# separated by the unit separator (0x1f): name, outcome, Actions run id,
# Actions job id, details URL. The two ids are empty for a check that is not
# a GitHub Actions job. describe_failed_checks reads that form.
checks_not_passed() {
  php -r '
    $jobs = ($argv[1] ?? "") === "--jobs";
    $data = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($data) || !isset($data["statusCheckRollup"]) || !is_array($data["statusCheckRollup"])) {
      echo $jobs
        ? implode("\x1f", ["(could not read the checks of the pull request)", "unknown", "", "", ""])
        : "(could not read the checks of the pull request)", PHP_EOL;
      exit(0);
    }
    foreach ($data["statusCheckRollup"] as $check) {
      $name = (string) ($check["name"] ?? $check["context"] ?? "unnamed check");
      if (isset($check["state"]) && !isset($check["conclusion"])) {
        // A commit status rather than a check run.
        $outcome = strtoupper((string) $check["state"]);
        $passed = $outcome === "SUCCESS";
      }
      else {
        $status = strtoupper((string) ($check["status"] ?? ""));
        $outcome = strtoupper((string) ($check["conclusion"] ?? ""));
        if ($status !== "COMPLETED" || $outcome === "") {
          $outcome = $status === "" ? "UNKNOWN" : $status;
          $passed = false;
        }
        else {
          $passed = in_array($outcome, ["SUCCESS", "SKIPPED", "NEUTRAL"], true);
        }
      }
      if (!$passed && $jobs) {
        $url = (string) ($check["detailsUrl"] ?? $check["targetUrl"] ?? "");
        $ids = ["", ""];
        if (preg_match("#/actions/runs/([0-9]+)/job/([0-9]+)#", $url, $found)) {
          $ids = [$found[1], $found[2]];
        }
        echo implode("\x1f", [$name, strtolower($outcome), $ids[0], $ids[1], $url]), PHP_EOL;
      }
      elseif (!$passed) {
        echo $name, ": ", strtolower($outcome), PHP_EOL;
      }
    }
  ' -- "${1:-}"
}

# Prints the step at which a GitHub Actions job stopped.
#
# Reads the JSON of `gh api repos/{owner}/{repo}/actions/jobs/<job id>` on
# stdin and prints one phrase: the first step that failed, was cancelled or
# timed out; failing that, the step still running; failing that, that no
# step is recorded.
first_failed_step() {
  php -r '
    $job = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($job) || !isset($job["steps"]) || !is_array($job["steps"])) {
      echo "the failed step could not be read", PHP_EOL;
      exit(0);
    }
    $running = "";
    foreach ($job["steps"] as $step) {
      $label = "step " . (int) ($step["number"] ?? 0) . " \"" . (string) ($step["name"] ?? "unnamed") . "\"";
      $conclusion = strtolower((string) ($step["conclusion"] ?? ""));
      if (in_array($conclusion, ["failure", "cancelled", "timed_out"], true)) {
        echo "stopped at ", $label, PHP_EOL;
        exit(0);
      }
      if ($running === "" && strtolower((string) ($step["status"] ?? "")) === "in_progress") {
        $running = $label;
      }
    }
    echo $running !== "" ? "still running " . $running : "no failed step is recorded", PHP_EOL;
  '
}

# Says which step each failed check stopped at and how to run it again.
#
# Takes the JSON of `gh pr view <n> --json statusCheckRollup` as its one
# argument. Prints one indented line per check that did not pass, with the
# failed step for a GitHub Actions job, and then the exact command that runs
# the failed jobs of each run again. A failure in a step before the tests
# (setting up DDEV, pulling an image) reads differently from a failed test
# step, which is the point: the list alone does not say which it was.
#
# This only describes. Whether a pull request may merge is decided by
# checks_not_passed.
describe_failed_checks() {
  local rollup_json="${1:-}"
  local name="" outcome="" run_id="" job_id="" url="" job_json="" step=""
  local -a run_ids=()

  while IFS=$'\x1f' read -r name outcome run_id job_id url; do
    [[ -n "$name" ]] || continue
    if [[ -n "$job_id" ]]; then
      job_json="$(gh api "repos/{owner}/{repo}/actions/jobs/$job_id" 2>/dev/null || true)"
      step="$(printf '%s' "$job_json" | first_failed_step)"
      printf '  %s: %s, %s\n' "$name" "$outcome" "$step"
      run_ids+=("$run_id")
    elif [[ -n "$url" ]]; then
      printf '  %s: %s (not a GitHub Actions job; see %s)\n' "$name" "$outcome" "$url"
    else
      printf '  %s: %s\n' "$name" "$outcome"
    fi
  done < <(printf '%s' "$rollup_json" | checks_not_passed --jobs)

  if (( ${#run_ids[@]} > 0 )); then
    printf 'Run the failed jobs again with:\n'
    printf '%s\n' "${run_ids[@]}" | sort -u | sed 's/^/  gh run rerun /; s/$/ --failed/'
  fi
}
