# CI reliability: the Docker Hub failures of 16 December and what to change

Findings, the site lead's decisions of 16 December, and what has been built and validated
since (section 8).

## 1. Executive Summary

- **Which limit was it?** Neither the standard pull limit nor one bad address. It was Docker's
  login service refusing anonymous clients during an outage that GitHub declared at 21:05 UTC
  ("errors doing Docker downloads using Actions Runners"). It cleared by 21:37 UTC; the third
  attempt passed and #227 is green.
- **Docker Hub authentication would not have helped** and is not recommended: the abuse limit
  applies to authenticated users too, hosted runners are already exempt from the standard limit,
  and a login step cannot cover the scanner image, which is pulled before any step runs.
- **No retry would have bridged it either.** The outage lasted about 27 minutes. Retry is worth
  having only as small insurance against short blips.
- **This was the first registry failure** in the readable history: 32 failed runs (81 job logs)
  since September, none with a registry problem.
- **What will be done** (section 4): the required accessibility gate stops skipping pages that
  fail; `finish.sh` names the failed step; missing time limits are added; the DDEV version is
  pinned in CI. The nightly failures are investigated first, not changed. The GitGuardian and
  Solr changes are deferred with conditions. DDEV retries are dropped.
- **Built since (section 8):** all of the above plus three decisions of the same evening on the
  nightly findings: the nightly's journeys job runs on Ubuntu 24.04, the daily journeys
  workflow fails when it has no site address, and a failed nightly opens an issue.
- **Standing constraints:** every branch protection, required check, piece of security coverage
  and production deployment procedure stays as it is. Each change is delivered with its
  validation results written down.

## 2. Source of Truth / Files inspected

- Workflows: all six in `.github/workflows/`; `.github/dependabot.yml`.
- DDEV: `.ddev/config.yaml`, `.ddev/docker-compose.redis.yaml`, `.ddev/docker-compose.solr.yaml`.
- Scripts: `scripts/ci/setup-a11y-local.sh`, `scripts/ci/gates.lock.json`,
  `scripts/git/finish.sh`, `scripts/git/common.sh` (`checks_not_passed`),
  `scripts/ci/publish-failure-summary.sh`.
- Site and tests: `web/sites/default/settings.redis.php`, `tests/a11y/helpers/a11y-utils.js`,
  `tests/a11y/axe.spec.js`, `tests/a11y/impact-card.spec.js`.
- Run logs: Quality Gate run 49905635693 and GitGuardian run 49905635687 (three attempts each);
  healthy run 49159238264 (pull request #226); every failed or cancelled run of the three
  Docker-using workflows since 1 September whose logs still exist.
- Outside sources: Docker Hub usage and troubleshooting docs; GitHub Actions limits docs; GitHub's
  status incident of 16 December; the pinned `GitGuardian/ggshield` action and its v1.52.2
  release; `ddev/github-action-setup-ddev` v1.12.1; registry probes of ghcr.io and
  mirror.gcr.io.

## 3. Findings

### 3.1 Which limit

| Error text in the logs, attempts 1 and 2 | Count | What it is |
|---|--:|---|
| "You have reached your pull rate limit" | 0 | Standard pull limit |
| `auth.docker.io/token: 429 Too Many Requests` | 57 | Login service refusing the token request |
| "too many failed login attempts for username or IP address" | 20 | Login lockout, by address |

- 9 runners in 7 regions, on AWS and Azure, all anonymous. No image pull succeeded in any
  failed job. That rules out a single throttled address.
- Docker's docs: the abuse limit is a bare 429, applies to every account level, and
  authentication does not exempt from it. Their advice is retry with back-off.

### 3.2 Inventory: everything in CI that depends on Docker Hub

| Workflow | Job | Required? | What it pulls |
|---|---|---|---|
| `quality-gate.yml` | Accessibility Gate (local DDEV) | Yes | 7 images |
| `quality-gate.yml` | SEO Functional Tests (DDEV) | No | 7 images |
| `quality-gate.yml` | Kernel Tests (DDEV) | No | 7 images |
| `quality-gate.yml` | Assistant PR Quality Gate | No | 7 images |
| `assistant-nightly-quality.yml` | Deterministic Runtime Matrix (weekly) | No | 7 images |
| `gitguardian-ci.yml` | GitGuardian CI Scan | Yes | 1 image, pulled before any step |

- The 7 images: `ddev-webserver`, `ddev-dbserver-mariadb-10.6`, `ddev-traefik-router`,
  `ddev-utilities`, `ddev-xhgui`, `redis:7`, `solr:9`.
- The other 13 jobs across the six workflows use no containers. There is no `services:`,
  `container:` or `docker://` in our own files.
- Related outside dependencies found on the way: the DDEV setup action downloads and runs
  `ddev.com/install.sh` at run time and installs the latest DDEV (v1.25.6 in CI, v1.24.7
  locally); the scanner image is pinned by a tag, not a digest.

### 3.3 Redundant pulls

- One pull request makes 29 anonymous pulls (4 jobs x 7, plus the scanner), about 22 of them
  inside the same 30 seconds. Every re-run repeats them.
- **Solr is not used by any CI job** (inferred from config; to be proven by a run). Dropping it
  in CI saves 4 pulls per pull request plus Solr's build and start time.
- **Redis must stay.** `settings.redis.php` switches the site to Redis whenever the `redis` host
  exists, so the required accessibility gate tests the site with Redis, as on Pantheon.
- The jobs cannot be merged back together: they were split on 13 December to stay inside the
  20-minute limit.

### 3.4 Other registries for DDEV

None is officially supported. `ghcr.io/ddev/*` refuses anonymous pulls, `ddev config global`
has no registry setting, and Google's mirror served the `latest` tags but returned 429 for the
pinned versions.

### 3.5 GitGuardian without Docker Hub

- The action only runs `ggshield secret scan -v ci`. Detection happens on GitGuardian's side,
  so the same version with the same inputs gives the same scan.
- GitGuardian publishes a standalone Linux build of each release on github.com, with a
  SHA-256 (`ggshield-1.52.2-x86_64-unknown-linux-gnu.tar.gz`). The scanner image is not on
  ghcr.io.

| | Docker action (today) | PyPI install | Standalone build (preferred, deferred) |
|---|---|---|---|
| Pinned by | Commit of `action.yml`; image by mutable tag | Hash of every package | One SHA-256 |
| Depends on | Docker Hub | PyPI, about two dozen packages | github.com only |
| Kept current by | Dependabot | Dependabot, with alerts we could not fix | Manual two-value bump |

### 3.6 Telling infrastructure failures from test failures

- In CI nothing marks a failure as infrastructure. Today all five looked like any red check.
- Locally, `finish.sh` says "re-run a cancelled or flaky job" but not which step failed.

### 3.7 Reliability problems found that are not about Docker

- **The required accessibility gate skips instead of failing.** `gotoIfPresent()` returns false
  on HTTP 400 or above and both specs then call `test.skip`. Today's passing run: 9 passed,
  3 skipped of 12 (local DDEV); 3 passed, 1 skipped of 4 (axe-core). Nothing checks which were
  skipped or why.
- **The weekly nightly workflow has never passed in its recorded history**: 35 of 35 runs failed
  since 10 May (the first count of 20 was an undercount). Section 3.8 has the causes.
  A permanently red check hid a real defect for three months.
- `Assistant PR Quality Gate` and the nightly DDEV job have no time limit (default 6 hours).

### 3.8 The nightly workflow's failures (investigated 16 December, read-only, nothing changed)

`assistant-nightly-quality.yml`, weekly, Sundays 10:00 UTC. Every failure is in the job
"Hosted Deep Quality", whose steps run in order: deep evals, retrieval smoke, Playwright
journeys. A failed step hides the ones after it.

| Period | Runs | Step that failed | Cause |
|---|--:|---|---|
| 10 May to 13 Sep | 21 | Deep evals (where step data survives) | Logs have expired; not established |
| 20 Sep to 1 Nov | 6 | Playwright journeys, 3 to 5 of 11 tests | A defect in the chat widget (below), plus one or two reply time-outs in some runs |
| 25 Oct, 8 Nov | 2 | Deep evals | One connection error in the 9-case smoke; one case of 173 failed. One-offs, not identified further. On 8 Nov the DDEV job also failed: the DDEV installer download returned 504 |
| 15 Nov to 13 Dec | 5 | Playwright journeys, at browser install | `ubuntu-latest` became Ubuntu 26.04; Playwright 1.59.1 has no Chromium for it |

- **The defect the journeys were reporting.** Three tests fail every time they run
  (`forms-discovery.journey.spec.js:17` and `:139`, `ui-regression.journey.spec.js:50`), and
  failed against dev on 16 December (8 passed, 3 failed). In the widget, "Browse guides" then
  "Family & Custody" gives a reply with text only: no button and no link. The server sent six
  choices and a link; the released widget's `case 'topic'` in `assistant-widget.js` draws
  neither. The quick-buttons session reports two causes (a controller step, since commit
  `0c86804d55` of 10 July, that turned the clicked choice into a `topic` reply; and the widget
  not drawing a `topic` reply's choices), both fixed in its commit `e0b0fd36c6`, with all 11
  journeys passing on DDEV. That report is the other session's; a run against dev after its
  release confirms it.
- **The runner.** Three other Playwright jobs were pinned to `ubuntu-24.04` in October with a
  comment naming this problem; the nightly's job was missed. Playwright 1.66.0, the latest on
  16 December, has builds for Ubuntu 26.04.
- **A second workflow that looks healthy and tests nothing.** `assistant-playwright.yml` (daily)
  is green in 100 of its last 100 runs. In all 30 runs checked, its install and test steps were
  skipped: the variable `ILAS_PLAYWRIGHT_BASE_URL` is not set, and the workflow then prints a
  warning and passes.
- **Nobody is told.** A failed nightly opens no issue and sends nothing; the daily site smoke
  does open an issue.

Recommendations, none approved yet: confirm the widget fix against dev after the quick-buttons
release; run the nightly's Hosted Deep Quality job on `ubuntu-24.04` like the other three, and
upgrade Playwright later as its own change (it changes the browser under the required
accessibility gate); make the daily workflow either run against dev and fail when it has no
address, or remove it; open an issue when the nightly fails.

## 4. Decisions on the recommendations (site lead, 16 December)

### A. Release #227, now

1. Merge #227 and deploy to dev and test, as for the safety release (safety sets against dev
   and test, alignment check before each promotion).
2. **Before live:** list the 4 skipped accessibility tests of #227's passing run with their
   reasons (3 in "Accessibility Gate (local DDEV)", 1 in "Accessibility Gate (axe-core)"), from
   the Playwright report in the job artifacts, and compare them with #226's run (49159238264).
3. If the same tests are skipped for the same reasons and no reason is a page error ("returned
   HTTP error or could not be loaded", "unavailable"), continue to live. Otherwise stop and
   report.

### B. Priority 1, after the releases already queued behind #227

**First pull request: the accessibility gate.**
- A page that returns an error, an unexpected redirect, or an unexpected skip fails the job.
- Every skip that happens today either runs or is on an explicit list with its reason; a skip
  not on the list fails.
- Files: `tests/a11y/helpers/a11y-utils.js` (`gotoIfPresent()`), `tests/a11y/axe.spec.js`,
  `tests/a11y/impact-card.spec.js`, the two accessibility jobs in
  `.github/workflows/quality-gate.yml`.
- Validation to record: a route pointed at a 404, a route that redirects, and a new unlisted
  skip each fail the job; a normal run executes the same tests as today plus any that now run.

**Second pull request, separate commits.**
1. `finish.sh` names the first failed step of each failed check and prints the exact re-run
   command. Files: `scripts/git/common.sh` (beside `checks_not_passed`), `scripts/git/finish.sh`.
   Validation: unit test on the job data of #227's failed attempt; one real run.
2. Time limits on the jobs without one (`Assistant PR Quality Gate`, the nightly DDEV job),
   set from their duration history. Validation: the history and the margin chosen.
3. Pin the DDEV version in CI to the one now passing (v1.25.6, the tag on the images pulled
   today), through the setup action's `version` input in the five DDEV jobs. Deliver with it:
   how to match that version locally (local machines run v1.24.7), and what the shared DDEV
   and the other sessions need when it changes.
4. The updated audit, `docs/codex_audits/ci_registry_reliability_audit.md`: these findings, the
   decisions, the deferred items with their conditions, the dropped item with the reason, and
   the validation results of every change.

**Investigate only: the nightly workflow's 20 consecutive failures.** Findings and
recommendations first; no change to `assistant-nightly-quality.yml` before a go-ahead.

### C. Deferred, conditions recorded in the audit

| Item | Condition before it may be done |
|---|---|
| GitGuardian scan from the standalone build | Prove on a real run that a documented synthetic secret fails the check, and that a scanner failure (bad key, download or checksum failure, scanner error) fails the check. The test secret stays out of the repository |
| No Solr in CI | Prove that search and assistant behaviour are unchanged, not only that test counts match |

### D. Dropped

**DDEV start retries.** Reasons to record: the only registry failure in the readable history
lasted about 27 minutes, which no bounded retry bridges; 81 job logs since September show no
short registry blip a retry would have absorbed; a retry would add waiting and moving parts to
the setup of a required gate for no measured benefit. Re-running the failed jobs by hand, with
`finish.sh` now naming the failed step, covers the case.

### E. Still not recommended

| Option | Why not |
|---|---|
| Docker Hub authentication | Does not lift the abuse limit or an outage; cannot cover the scanner pull; adds a token in two secret stores |
| Another registry or a mirror | None official for DDEV; the mirror failed on pinned tags |
| Merging the DDEV jobs | Undoes the split that keeps them inside 20 minutes |
| A workflow that re-runs failures automatically | Needs write permission on Actions; outages outlast any sensible wait |
| Caching the DDEV images | Only worth its upkeep if registry outages recur |

## 5. Scope boundaries

- CI workflows and their helper scripts only. No change to site code, config, Pantheon or
  branch protection.
- No new secret, service, registry or permission.
- Local DDEV on developers' machines is unchanged.
- Not part of pull request #227 or its deploy.
- Branch protection, the list of required checks, secret scanning coverage and the production
  deployment procedure are not changed by any item.

## 6. Risks / Unknowns

- The reasons for today's four accessibility skips are not yet known. They are listed before
  the live deploy (section 4 A) and again when the gate is changed.
- Pinning DDEV means manual bumps: Dependabot cannot update the action's `version` input.
  Local machines on v1.24.7 differ from CI until they are upgraded.
- The nightly workflow's failures are unexplained until investigated.
- The Docker outage could recur. The response stays: re-run the failed jobs, merge only when
  every check is green.

## 7. Next approved step

Order set by the site lead on 16 December, after pull request #228 (quick buttons) went live:

1. The retrieval track's visible-fixes release (pull request #229).
2. Then, in the gap before passage search: the first pull request (change 1 below; merged as
   #230 on 17 December), the second (changes 2 to 8 and this document) with one Pantheon push
   and dev, test and live in turn, then the contrast fix for the assistant page, then the
   safety change through test.
3. After the second pull request is merged: set the repository variable
   `ILAS_PLAYWRIGHT_BASE_URL` to the dev address, so the daily journeys run.
4. Later, as its own pull request: upgrade Playwright from 1.59.1 (1.66.0 supports Ubuntu 26.04)
   and remove the Ubuntu 24.04 pins.

Not approved: the GitGuardian change and the Solr change (deferred with conditions), DDEV
retries (dropped), and anything that alters branch protection, required checks, security
coverage or the production deployment procedure.

## 8. What was built, and the validation results (16 December)

The first pull request is change 1; the second is changes 2 to 8 and this document.

| # | Change |
|--:|---|
| 1 | Accessibility gates fail on error pages, redirects and unlisted skips |
| 2 | `git:finish` names the step each failed check stopped at |
| 3 | Time limits: Assistant PR Quality Gate 25 min, nightly DDEV job 15 min |
| 4 | DDEV pinned to 1.25.6 in the five jobs that install it |
| 5 | Nightly journeys job runs on Ubuntu 24.04 |
| 6 | Daily journeys workflow fails when it has no site address |
| 7 | A failed nightly opens, updates and closes a GitHub issue |
| 8 | The journeys pace themselves under the site's per-minute limit |

### 8.1 Accessibility gates (first pull request)

- `gotoRoute()` replaces `gotoIfPresent()`: no response, HTTP 400 or above, or ending on another
  host or path fails the test. `tests/a11y/expected-skips.json` lists, per gate, the tests that
  may skip, with reasons. A reporter fails a run whose skips differ from the list in either
  direction, and fails in CI when the gate is not named. The hosted gate fails with no address.
- The four skips of today, all kept and now listed:

| Gate | Test | Reason |
|---|---|---|
| Local DDEV (required) | axe scan: resources-by-service | The site built in CI holds only the seeded home page |
| Local DDEV (required) | axe scan: standard-content-page | Same |
| Local DDEV (required) | axe scan: assistant | `/assistant` fails colour contrast (serious): the disclaimer, the footer text, the Legal Advice Line link |
| Hosted (axe-core) | axe scan: assistant | Same contrast failure |

- With every route switched on, 13 of 14 tests pass on dev and on the local site; only the
  assistant scan fails. No route redirects.

| Validation | Result |
|---|---|
| Self-test (`npm run test:a11y:selftest`, real suite and browser against a local fixture site) | 9 of 9: a 404, a redirect, an unlisted skip, a stale list entry, a removed test, an unknown gate and an unnamed gate in CI each fail; the healthy case passes |
| Hosted gate as CI runs it, against dev | 3 passed, 1 listed skip, exit 0 (same counts as #227) |
| Local gate's routes and specs, against the local site | 9 passed, 3 listed skips, exit 0 (same counts as #227) |
| Dev, route set to a missing page | Fails: "returned HTTP 404" |
| Dev, route set to `/user` (redirects to the login page) | Fails: "ended at ... /user/login" |
| Dev, one more route switched off than listed | Fails: "skipped but not listed" |
| Impact-card route pointed at a page without cards | Fails: 5 unlisted skips (before: 8 skips, green) |
| `npm run test:fast`, gate manifest parity | Pass |

Run for real on GitHub's runners as pull request #230 (merged 17 December, `db7a22a89a`, all
14 checks green). Read from the job logs, not only the outcomes:

| Job | What it did |
|---|---|
| Accessibility Gate (local DDEV), required | Self-test 9 of 9; then 9 tests ran, 3 skipped, all 3 on the list |
| Accessibility Gate (axe-core) | 3 tests ran against dev, 1 skipped, on the list |

Not yet executed for real: `npm run gate:a11y-local` end to end (it rebuilds the shared local
site).

Found on the way, not changed: `tests/a11y/resources-tabs.spec.js` (2 tests, passing on dev)
runs in no CI job; the hosted gate runs on pull requests against dev, which has not received
the pull request, so it says nothing about the change under review; the `/assistant` contrast
failure is site CSS and needs its own go-ahead; the nightly's Hosted Deep Quality job has the
same "no address, warn and pass" branch as the two fixed here, and no time limit (its full
length is unknown because it has never run to the end).

### 8.2 `git:finish` names the failed step

- `describe_failed_checks` in `scripts/git/common.sh`; the merge decision is still
  `checks_not_passed`, unchanged.

| Validation | Result |
|---|---|
| Real run, #227 as it stands (all green), real `gh` | Prints nothing |
| Real run, the job ids of #227's failed first attempt, real `gh` | Names "Set up DDEV" (three jobs) and "Build Drupal site from this commit", and prints `gh run rerun 49905635693 --failed` |
| `FailedCheckStepsTest` (7 tests, recorded data of that attempt, stand-in `gh`) | Pass; includes "Pull gitguardian/ggshield:v1.52.2" for the scanner and a check that is not an Actions job |
| `PullRequestChecksGuardTest` (existing merge guard) | Pass, unchanged |

Not yet executed for real: `npm run git:finish` itself reaching the new lines, which needs a
pull request with a failed check at the moment it is run.

### 8.3 Time limits

| Job | History | Limit |
|---|---|--:|
| Assistant PR Quality Gate | 34 runs that reached an end: 10 to 12 minutes | 25 min |
| Nightly Deterministic Runtime Matrix | 33 passing runs: 3 to 5 minutes | 15 min |

Validation: the history above; both workflows parse. First real run: the pull request, and for
the nightly job the next Sunday run or a manual run.

### 8.4 DDEV pin, and matching it locally

- CI: `version: '1.25.6'` on the setup action in the five DDEV jobs. 1.25.6 is the release the
  passing checks of #227 used (the images pulled carry that tag). Raise it by hand in those five
  places; Dependabot cannot.
- Local machines run 1.24.7, installed from DDEV's apt repository, which now offers 1.25.6. To
  match CI, when no session is using the local site:
  `ddev poweroff`, `sudo apt-get update`, `sudo apt-get install ddev=1.25.6`,
  `sudo apt-mark hold ddev`, `ddev start`. The database volume is kept. `apt-mark hold` stops
  an ordinary system upgrade from moving it again; `sudo apt-mark unhold ddev` releases it.
- Not yet executed for real: the pin on GitHub's runners (the pull request is the first run of
  four of the five jobs; the nightly job needs its Sunday run or a manual run).

### 8.5 Nightly and daily workflows

| Validation | Result |
|---|---|
| Journeys against dev, 16 December, before #228 | 8 passed, 3 failed: the widget defect, fixed by pull request #228 |
| `NightlyOutcomeReportTest` (8 tests, stand-in `gh` recording calls) | Pass: first failure opens an issue; a later one comments; cancelled or missing results count as failures; a passing run closes the issue; a failed lookup fails the script |
| `QualityGateEnforcementContractTest` | Updated: it had asserted the "Skipping full assistant Playwright journeys" text, that is, the silent pass |

Not yet executed for real: the nightly on Ubuntu 24.04, the reporting job (scheduled runs only)
and the daily workflow with its address set.

### 8.6 Why journeys timed out, and the pacing (change 8)

- **Cause, established on 16 December.** The site allows 15 chat messages a minute from one
  address. One full run of the 11 journeys sends exactly 15 in 43 seconds (counted from the
  run's traces). Any other request from the same address pushes a click over the limit; the
  widget gets HTTP 429, the test waits 10 seconds for a reply that never comes, and the widget
  reports "AILA browser error: quick_action (http_429)" to Sentry. Two such Sentry events on
  dev matched the two timed-out tests of one run to the second. Two of the five nightly runs
  that reached the journeys failed the same way.
- **Fix.** The journey specs take `test` from `journeys/journey-test.js`, which waits after
  each test until it has taken 5 seconds for every chat message it sent.

| Validation | Result |
|---|---|
| Journeys against dev with #228, unpaced, three runs | 9 of 11 (two reply time-outs), then 11 of 11 twice |
| One traced run, unpaced | 15 chat messages in 43 s; 15 inside one minute |
| One traced run, paced | 15 chat messages in 79 s; at most 12 inside any minute; 11 of 11; 1.4 min |

- The repository variable for the daily workflow was set on 16 December and removed the same
  evening, when the cause above was found: unpaced, the daily run would have been flaky and
  would have sent false browser errors to Sentry. It is set again once change 8 is merged.
- Not yet executed for real: a paced run from a GitHub runner.

Sources: [Docker Hub usage and limits](https://docs.docker.com/docker-hub/usage/),
[Docker Hub pull limits](https://docs.docker.com/docker-hub/usage/pulls/),
[Troubleshoot Docker Hub](https://docs.docker.com/docker-hub/troubleshoot/),
[GitHub Actions limits](https://docs.github.com/en/enterprise-server@3.20/actions/reference/limits),
[GitHub community discussion 130794](https://github.com/orgs/community/discussions/130794),
[GitLab issue 363513](https://gitlab.com/gitlab-org/gitlab/-/issues/363513),
[ggshield](https://github.com/GitGuardian/ggshield),
[ggshield Docker image docs](https://docs.gitguardian.com/ggshield-docs/integrations/docker/docker_image),
[setup-ddev action](https://github.com/ddev/github-action-setup-ddev),
[DDEV offline usage](https://docs.ddev.com/en/stable/users/usage/offline/).
