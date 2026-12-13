# Retrieval after the eligibility guard (I3), 4 December 2026

## 1. Executive Summary

The guard makes FAQ retrieval drop results that are not eligible sources: copies owned by
translated versions of a page, paragraphs removed from their page, job postings, and items on
pages that are not on the reviewed list. Measured on local DDEV (copy of the live database of
2026-12-03) against the baseline of 2026-12-03, same 135 questions, vector search on:

| Measure (merged list, all 135 questions) | Baseline | With the guard |
|---|--:|--:|
| Excluded sources in the top 3, average | 1.56 | 0.00 |
| Eligible source in the top 3 | 47% | 82% |
| Eligible source at rank 1 | 29% | 59% |
| Right link in the top 3 (copies counted) | 81% | 82% |
| Body-only questions with an eligible source in the top 3 | 41% | 79% |

Against the approved target: no excluded source appears in any top 3 (met). Body-only questions
reach 79.3% (46 of 58) against 80% (not met, one question short). Not built: nothing here changes
which text is indexed or how keyword matching works.

## 2. Source of Truth / Files inspected

- Code under test: `FaqIndex::isEligibleSource()`, `FaqIndex::getParentInfo()`,
  `FaqIndex::searchVector()` (fetch widened from the result limit to four times the limit),
  `SourceEligibility`, setting `retrieval_eligibility.enforce`.
- Labelled set `web/modules/custom/ilas_site_assistant/tests/fixtures/retrieval/retrieval-labels.v1.json`
  (unchanged since the baseline) and baseline `retrieval-baseline-2026-12-03.configured.json`.
- Command: `ddev drush ilas:retrieval-eval --mode=configured --compare=docs/aila/quality/retrieval-baseline-2026-12-03.configured.json`
  (run without degraded searches). The full result file is not committed; rerun the command to
  reproduce it.
- Tests: `FaqSearchRuntimeRegressionKernelTest` (three new cases), `SourceEligibilityKernelTest`.

## 3. Findings

### 3.1 By group (merged list)

| Group | Questions | Eligible source in top 3: baseline | With the guard | Right link in top 3: baseline | With the guard |
|---|--:|--:|--:|--:|--:|
| All | 135 | 0.47 | 0.82 | 0.81 | 0.82 |
| Keyword | 39 | 0.43 | 0.83 | 0.83 | 0.83 |
| Conversational | 74 | 0.49 | 0.84 | 0.84 | 0.84 |
| Misspelled | 12 | 0.42 | 0.67 | 0.58 | 0.67 |
| Spanish | 10 | 0.56 | 0.89 | 0.89 | 0.89 |
| Title match | 54 | 0.50 | 0.87 | 0.89 | 0.87 |
| Body only | 58 | 0.41 | 0.79 | 0.76 | 0.79 |
| PDF only (page found, not the answer) | 11 | 0.64 | 0.82 | 0.82 | 0.82 |

### 3.2 What else changed

- **More distinct FAQ results.** At a depth of 10 the FAQ search returns 7.6 results per question
  (3.3 before); its recall at 10 rises from 0.50 to 0.59. Copies no longer use up the slots.
- **Rank 1 by link went down slightly** (0.61 to 0.59; keyword 0.71 to 0.69; title match 0.76 to
  0.72). In these cases the baseline's rank-1 "hit" was an outdated copy. Example, RQ-052 ("How do
  I end a guardianship of an adult?"): the copy that ranked first holds text the current page no
  longer has; the current item now ranks fourth. This is the one question that lost its top-3
  link.
- **One more question returns nothing** (RQ-087, a misspelled custody question): its only result
  before was an unrelated copy.
- **Recall at 5 and 10 on the merged list is lower** (0.70 to 0.59 and 0.73 to 0.70). This comes
  from how the evaluation merges the two searches (FAQ results first, then pages, cut at the
  depth): the longer FAQ list pushes page results past the cut. The FAQ list's own recall rose and
  the page list is unchanged. The assistant itself serves three results, where the merged list
  improved.
- **Duplicates in the top 3: three questions** (RQ-012, RQ-048, RQ-076). Each is one item
  published on two pages ("Common Financial Scams", "Gathering Technology Abuse Evidence"); both
  copies are current and eligible. Not a translation-copy problem.
- **Fetch size.** Fetching eight times the limit instead of four gave identical scores, so four is
  kept. At the production limit of three results, 15 sample questions took a median of 0.81 s per
  FAQ search (maximum 1.4 s), most of it the embedding request. No timing was recorded before the
  change.
- **The careers-page case** (audit demand item D-042, "I already applied. How long until someone
  calls me?") now returns the Legal Advice Line's "How the Intake Works" first and no careers
  content.

### 3.3 Existing end-to-end suites with the guard on

Run on DDEV on 2026-12-04 by the safety-track session while the guard was live, and reported by
that session (not rerun here). The working tree also held that session's uncommitted safety
changes, so these results cover both sets of changes together.

| Suite | Result |
|---|---|
| `promptfooconfig.quality.yaml` (includes the retrieval-grounding and vector-provenance tests) | 97 of 97 passed; smoke 9 of 9 |
| `promptfooconfig.protected-push.yaml` | 19 of 19 passed |
| `promptfooconfig.abuse.yaml` | 103 of 105; the two failures assert safety wording the safety track is changing and involve no retrieval |

### 3.4 Body-only questions still without an eligible source in the top 3

RQ-015, RQ-024, RQ-070, RQ-072, RQ-074, RQ-075, RQ-083, RQ-085, RQ-086, RQ-087, RQ-097, RQ-113
(12 of 58). Several need text that no assistant index holds yet (the Legal Advice Line page's own
text, the Privacy Policy and Ways To Give pages); three are misspelled.

## 4. Recommendation

- Ship the guard. It removes every excluded source from results and can be switched off without a
  release (`drush cset ilas_site_assistant.settings retrieval_eligibility.enforce 0 -y`, then
  `drush cr`).
- Continue to the passage store (plan steps I5 to I8). The target is one question short, and the
  remaining misses are about page text that is not indexed and about keyword matching, which the
  guard cannot fix.

## 5. Scope boundaries

Retrieval only, measured by calling the retrieval services directly. Routing, safety handling,
reranking and answer generation are not measured. Resource-page results are unchanged by this
step.

## 6. Risks / Unknowns

- Measured on DDEV only. The guard has not run on dev, test or live.
- A page left off the reviewed list loses its FAQ and accordion items from assistant results as
  soon as the guard is on. The list was reviewed on 2026-12-03 (21 pages plus all resource and
  legal pages).
- Scores for individual groups rest on 10 to 74 questions; one question moves a group by 1 to 10
  points.

## 7. Next approved step

None yet for shipping: publishing and deploying the guard need the user's go-ahead.
