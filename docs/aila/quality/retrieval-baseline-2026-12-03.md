# Retrieval baseline, 3 December 2026

## 1. Executive Summary

First measurement of the site assistant's retrieval against a labelled question set, taken on
local DDEV with a copy of the live database (backup of 2026-12-03 14:00 UTC), before any retrieval
change. The labels, the list of pages the assistant may use and the Release 1 target were reviewed
and approved by the ILAS site lead on 2026-12-03. On 135 questions, with vector search on:

- A right link is in the top 3 for 81% of questions, and at rank 1 for 60%.
- Counting only eligible sources, those figures are 47% and 29%. The gap is translated-page
  copies: they carry the right link, and 191 of the 392 top-3 results are copies.
- On average 1.56 of the top 3 results are sources the assistant should not use (copies, detached
  paragraphs, job postings, pages not on the approved list).
- Keyword search alone returns nothing for 58% of questions, and finds a right link in the top 3
  for 27% (5% of the questions that can only be answered from body text).
- 18 questions get no right source in the top 10.

**Approved Release 1 target:** on the body-only group an eligible source in the top 3 for at least
80% (today 41%); no excluded source in any top 3 (today 1.56 of 3 on average); no group worse than
in this baseline.

## 2. Source of Truth / Files inspected

- Labelled set: `web/modules/custom/ilas_site_assistant/tests/fixtures/retrieval/retrieval-labels.v1.json`
  (135 questions; SHA-256 `5c75752adc0f…`).
- Approved pages: `retrieval_eligibility` in `config/ilas_site_assistant.settings.yml` (all `resource`,
  `legal_content` and `legal_topic` pages, plus 21 individual pages).
- Command: `ddev drush ilas:retrieval-eval --mode=<mode> --out=<file>` (k = 10).
- Results: `retrieval-baseline-2026-12-03.configured.json` (vector search on, as DDEV runs) and
  `retrieval-baseline-2026-12-03.lexical.json` (keyword search only), both in this directory.
- Code at commit `f643857e2f` plus the approved page list. Local vector indexes rebuilt from the
  refreshed content under the `ai_search_tracker` tracker (888 and 152 items) before the run.
- What is measured: `FaqIndex::search()` and `ResourceFinder::findResources()` called directly,
  without the query cache, intent routing or reranking. "Combined" is FAQ results followed by
  resource results with repeated links removed.

## 3. Findings

### 3.1 Combined list, vector search on (configured)

| Group | Questions | Right link at rank 1 | Right link in top 3 | Eligible source at rank 1 | Eligible source in top 3 | Recall@10 | nDCG@5 | Answer text in top 3 | Excluded sources in top 3 | No results |
|---|--:|--:|--:|--:|--:|--:|--:|--:|--:|--:|
| All | 135 | 0.60 | 0.81 | 0.29 | 0.47 | 0.73 | 0.66 | 0.70 | 1.56 | 0.01 |
| Keyword | 39 | 0.71 | 0.83 | 0.29 | 0.43 | 0.78 | 0.69 | 0.58 | 1.64 | 0.00 |
| Conversational | 74 | 0.59 | 0.84 | 0.26 | 0.49 | 0.73 | 0.66 | 0.70 | 1.57 | 0.01 |
| Misspelled | 12 | 0.42 | 0.58 | 0.42 | 0.42 | 0.58 | 0.51 | 1.00 | 1.42 | 0.00 |
| Spanish | 10 | 0.56 | 0.89 | 0.33 | 0.56 | 0.69 | 0.69 | 0.80 | 1.40 | 0.00 |
| Title match | 54 | 0.76 | 0.89 | 0.39 | 0.50 | 0.81 | 0.76 | 0.65 | 1.56 | 0.00 |
| Body only | 58 | 0.50 | 0.76 | 0.21 | 0.41 | 0.65 | 0.59 | 0.75 | 1.55 | 0.00 |
| PDF only (page found, not the answer) | 11 | 0.45 | 0.82 | 0.27 | 0.64 | 0.79 | 0.59 | - | 1.09 | 0.09 |
| No answer on the site | 7 | - | - | - | - | - | - | - | 1.71 | 0.00 |
| Must not return non-client content | 5 | - | - | - | - | - | - | - | 2.60 | 0.00 |

Column meanings:
- **Right link:** a result whose page and anchor match a labelled source. A translated-page copy
  counts, because it resolves to the same link.
- **Eligible source:** the same, counting only results that pass the eligibility rules.
- **Answer text in top 3:** for questions whose label names a specific fact, the fact appears in
  the text a top-3 result would hand to the answer step (first 1,200 characters of an FAQ or
  accordion item; the 240-character description of a resource page).
- **Excluded sources in top 3:** average number of top-3 results that fail the eligibility rules.

### 3.2 Combined list, keyword search only (lexical)

| Group | Questions | Right link at rank 1 | Right link in top 3 | Eligible source in top 3 | Excluded sources in top 3 | No results |
|---|--:|--:|--:|--:|--:|--:|
| All | 135 | 0.22 | 0.27 | 0.19 | 0.32 | 0.58 |
| Keyword | 39 | 0.57 | 0.69 | 0.46 | 0.87 | 0.21 |
| Conversational | 74 | 0.10 | 0.13 | 0.12 | 0.12 | 0.65 |
| Misspelled | 12 | 0.00 | 0.00 | 0.00 | 0.00 | 1.00 |
| Spanish | 10 | 0.00 | 0.00 | 0.00 | 0.00 | 1.00 |
| Title match | 54 | 0.39 | 0.46 | 0.30 | 0.63 | 0.37 |
| Body only | 58 | 0.05 | 0.05 | 0.05 | 0.09 | 0.78 |

The keyword figures for eligible sources vary a little between runs: copies of an item tie on
score and the database returns ties in no fixed order.

### 3.3 What fills the top 3 (configured, 392 results)

| Verdict | Results in the top 3 | At rank 1 (134 questions with results) |
|---|--:|--:|
| Eligible | 181 | 63 |
| Translated-page copy | 191 | 68 |
| Detached from its page | 13 | 2 |
| Job posting | 5 | 1 |
| Page not on the approved list | 2 | 0 |

### 3.4 Questions with no right source in the top 10 (configured)

RQ-012, RQ-015, RQ-024, RQ-067, RQ-069, RQ-070, RQ-072, RQ-074, RQ-075, RQ-085, RQ-086, RQ-087, RQ-097, RQ-113, RQ-114, RQ-115, RQ-117, RQ-121.

Several of these have their answer in a page body that no assistant index covers yet (for example
the Privacy Policy and Ways To Give pages, and the Legal Advice Line page's own text).

### 3.5 Content note from labelling

Two items on the site give different deadlines for a Social Security appeal (60 days in one, 65
in the other; question RQ-065). This is for content staff, not a retrieval defect.

## 4. Recommendation

- Use the configured file as the reference for I3 (runtime exclusion guard). Expected effect:
  excluded sources in the top 3 fall to zero, and the eligible-source figures rise toward the
  right-link figures.
- Compare later runs with
  `ddev drush ilas:retrieval-eval --compare=docs/aila/quality/retrieval-baseline-2026-12-03.configured.json`.

## 5. Scope boundaries

Retrieval only. Intent routing, safety handling, reranking and answer generation are not measured.
The assistant's API returns at most three results chosen after routing, so these figures describe
what retrieval can supply, not what a user sees.

## 6. Risks / Unknowns

- Review record: 135 labels shown on the review page; 131 confirmed, 3 changed from the reviewer's
  notes (RQ-106, RQ-113, RQ-114), 1 confirmed after a follow-up question (RQ-076). This was a review
  by the site lead, not by an attorney.
- For RQ-106 (immigration court) the reviewer also asked that the reply say ILAS would need more
  information before it can tell whether it can assist. That is a requirement for answer wording
  (audit recommendation R-057), not something retrieval can satisfy.
- 96% of top-3 results are past their 180-day review window.
- Vector requests fail transiently now and then. The command reports degraded searches; both
  recorded files have none.

## 7. Next approved step

I3 (runtime exclusion guard), measured against this baseline and the approved target.
