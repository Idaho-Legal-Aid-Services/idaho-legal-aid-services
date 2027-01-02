# ILAS Site Assistant

A site-scoped chatbot assistant for Idaho Legal Aid Services that helps users find resources, FAQs, and navigate to appropriate services **without providing legal advice**.

## Features

- **FAQ Search**: Searches and displays relevant FAQ content from paragraph-based FAQ sections
- **Resource Discovery**: Finds forms, guides, and resources by topic
- **Service Area Navigation**: Routes users to correct service area pages
- **Policy Enforcement**: Automatically detects and refuses legal advice requests and PII collection
- **Privacy-First Analytics**: Logs only aggregated, non-PII event metadata
- **Accessible UI**: WCAG 2.1 compliant with keyboard navigation, focus management, and ARIA labels
- **Vector Retrieval Plumbing** (Feature-gated): Pinecone embeddings are configured for Voyage `voyage-law-2`; live vector retrieval remains disabled until the indexes are rebuilt and backfilled at the new dimension
- **Request-Time LLM Classification** (Optional): Uses Cohere for bounded ambiguous-intent classification; greeting variation remains retired

## Hard Constraints (Non-Negotiable)

1. **No legal advice** - Never cites statutes, predicts outcomes, or provides legal opinions
2. **No PII collection** - Does not store or request identifying information
3. **Site-scope only** - No external web search; links only to idaholegalaid.org
4. **Escalation** - Directs uncertain queries to Hotline/Apply/Feedback

## Requirements

- Drupal 10.x or 11.x
- PHP 8.1+
- Required modules:
  - drupal:node
  - drupal:taxonomy
  - drupal:user
  - drupal:views
  - drupal:search_api
  - drupal:paragraphs

## Installation

### Via DDEV (Local Development)

```bash
# Enable the module
ddev drush en ilas_site_assistant -y

# Clear caches
ddev drush cr

# Verify installation
ddev drush pm:list --filter=ilas_site_assistant
```

### Via Drush (Production/Pantheon)

```bash
# Enable the module
drush en ilas_site_assistant -y

# Clear caches
drush cr
```

## Configuration

### Admin Settings

Navigate to **Admin > Configuration > ILAS > Site Assistant Settings**
(`/admin/config/ilas/site-assistant`)

Settings available:
- **Disclaimer text**: Shown to users at chat start
- **Welcome message**: Initial greeting
- **Enable features**: Toggle FAQ answers, resource search
- **Global widget**: Enable/disable floating chat button
- **Excluded paths**: Paths where widget shouldn't appear
- **Analytics logging**: Enable aggregated stats collection
- **Canonical URLs**: Configure destination URLs

### Menu Configuration

Add menu links for easy access:

```
Admin Menu:
- Configuration > ILAS > Site Assistant Settings
- Reports > ILAS Site Assistant
```

## LLM Enhancement (Optional)

Current runtime note: the assistant request path is deterministic-first.
Request-time LLM use is intentionally narrow: Cohere may classify ambiguous
`unknown` intents at request time, then control returns to the deterministic
intent pipeline. Pinecone embeddings and reranking stay on the Voyage side of
the stack, while residual Gemini config is retained only where Search API AI
still needs repo-proven vector/chat wiring.

### Features

When enabled, the LLM layer provides:

- **Intent Classification**: Improves detection of ambiguous queries that the rule-based router leaves as `unknown`

### Safety Constraints

The LLM is configured with strict system prompts that enforce:

- No legal advice, opinions, or case predictions
- No statute citations or legal interpretations
- No PII collection or storage
- Links only to idaholegalaid.org pages
- Automatic escalation for uncertain queries

### Runtime Controls

Use runtime-only inputs instead of Drupal-stored provider settings:

1. Provide `ILAS_COHERE_API_KEY` as a Pantheon runtime secret or local DDEV
   environment variable.
2. Enable request-time classification with `ILAS_LLM_ENABLED=1` only in the
   environments you intend to test.
3. Keep the admin form secretless. It exposes only non-secret knobs such as
   `enabled`, `max_tokens`, `temperature`, cache TTL, retry count, and safety
   threshold.
4. Keep `ILAS_VOYAGE_API_KEY` / `ILAS_VOYAGE_ENABLED` for embeddings and
   reranking.
5. Keep `ILAS_GEMINI_API_KEY` only where the Search API AI vector/chat path
   still proves a Gemini dependency.

### Configuration Options

| Setting | Default | Description |
|---------|---------|-------------|
| `enabled` | `false` | Master toggle for LLM enhancement |
| `provider` | code-owned | Cohere is the request-time provider; not editable in Drupal |
| `model` | code-owned | Request-time model is owned by the transport, not the admin form |
| `max_tokens` | `150` | Maximum response length |
| `temperature` | `0.3` | Lower = more focused, higher = more creative |
| `fallback_on_error` | `true` | Use rule-based response if LLM fails |

### Testing LLM Integration

After configuration:

1. Provide `ILAS_COHERE_API_KEY`
2. Set `ILAS_LLM_ENABLED=1`
3. Visit `/assistant`
3. Try queries like:
   - "faq" or another ambiguous short ask that the router currently leaves as `unknown`
   - "show me your guides" for an ambiguous browse request
4. Check logs: `drush watchdog:show --filter=ilas_site_assistant`

### Troubleshooting LLM

**LLM not working:**
1. Check that `ILAS_LLM_ENABLED=1`
2. Verify `ILAS_COHERE_API_KEY` is present at runtime
3. Check watchdog logs for API errors
4. Ensure `fallback_on_error` is TRUE to see rule-based responses

**Responses too long/short:**
- Adjust `max_tokens` setting (150 is good for concise answers)

**Responses too creative/off-topic:**
- Lower the `temperature` setting (0.1-0.3 recommended)

**Rate limiting errors:**
- Keep cache enabled for repeated ambiguous-intent lookups
- Review request-time retry and timeout settings before widening rollout

## Usage

### Dedicated Page

Access the full-page assistant at: `/assistant`

### Floating Widget

When enabled globally, a floating "Help" button appears on all pages (except excluded paths). The button:
- Positioned at bottom-right, above back-to-top button
- Opens a chat panel
- Accessible via keyboard (Tab, Enter, Escape)

### Canonical URLs

The assistant directs users to these pages:

| Action | URL |
|--------|-----|
| Apply for Help | `/apply-for-help` |
| Legal Advice Line | `/Legal-Advice-Line` |
| Offices | `/contact/offices` |
| Donate | `/donate` |
| Feedback | `/get-involved/feedback` |
| Resources | `/what-we-do/resources` |
| Forms | `/forms` |
| Guides | `/guides` |
| FAQ | `/faq` |
| Services | `/services` |
| Housing | `/legal-help/housing` |
| Family | `/legal-help/family` |
| Seniors | `/legal-help/seniors` |
| Health | `/legal-help/health` |
| Consumer | `/legal-help/consumer` |
| Civil Rights | `/legal-help/civil-rights` |

## Analytics

### Events Tracked

| Event | Description |
|-------|-------------|
| `chat_open` | User opened the assistant |
| `topic_selected` | User selected a topic |
| `resource_click` | User clicked a resource link |
| `apply_click` | User clicked Apply for Help |
| `hotline_click` | User clicked Hotline link |
| `donate_click` | User clicked Donate |
| `no_answer` | Query returned no results |
| `policy_violation` | Detected legal advice/PII request |

### Browser Telemetry Boundary

Assistant-originated events do not push to `window.dataLayer` or GA4.
The widget keeps telemetry inside Drupal-owned analytics by POSTing normalized
`event_type` / `event_value` pairs to `/assistant/api/track`, and it emits
minimized `ilas:assistant:action` / `ilas:assistant:error` browser events for
the local observability helper.

### Admin Reports

View analytics at: `/admin/reports/ilas-assistant`

Reports show:
- Total chats opened (7/30 days)
- Top topics selected
- Top clicked destinations
- Content gaps (no-answer queries)

## API Endpoints

### POST `/assistant/api/message`

Send a chat message.

**Request:**
```json
{
  "message": "I need help with eviction"
}
```

`context` is optional. When provided, the only supported key is
`context.quickAction` with one of: `apply`, `hotline`, `forms`, `guides`,
`faq`, or `topics`.

**Response:**
```json
{
  "type": "service_area",
  "message": "Here's our Housing legal help page:",
  "url": "/legal-help/housing",
  "buttons": []
}
```

#### Quick buttons

Every reply carries `buttons`: the one list of buttons the widget draws under
it. `QuickButtonPipeline` decides it at the controller's single exit
(`AssistantApiController::jsonResponse()`), so no reply builder can skip it:
one button per action, at most four follow-up buttons (a menu may have eight
choices and one more button), and emergency numbers, the advice line and
Apply are never dropped. Each entry is
`{id, label, kind: "link"|"ask", group: "menu"|"next"}` plus `url` and `type`
for a link, or `action` and `selection` for a chip that asks the assistant.

To put a button on screen, a reply builder adds it to one of two lists, which
are always drawn:

- `links`: a link written for the reply;
- `topic_suggestions`: the reply's own choices (a question's options, a menu,
  the next steps for a topic).

The other lists: `suggestions` (topic chips from
`config/intents/top_intents.yml`) are drawn when the reply has no choices of
its own, minus any that only repeat the fixed bar (Forms, Guides, FAQs);
`actions` on escalation, fallback and loop-break replies; `primary_action`
only as the "browse all" link of a forms, guides or services menu.
`secondary_actions` and `options` are never drawn. Do not remove duplicates
in a reply builder or in the widget, and do not add a drawing case to the
widget; the pipeline is the one place that decides.

An authorised debug request also receives `_debug.buttons`: every candidate
with its source list, action id and the decision made about it (`kept`,
`duplicate_of:<id>`, `duplicate_label`, `already_shown`, `on_fixed_bar`,
`just_clicked`, `cap`, `invalid`).

Tests: `QuickButtonPipelineTest` (the rules), `QuickButtonLifecycleTest`
(every intent, topic entry and safety template through the real exit), and
`tests/js/node/assistant-widget-buttons.test.mjs` (the widget).

### GET `/assistant/api/suggest?q=evict`

Get autocomplete suggestions.

May return `429 Too Many Requests` with a `Retry-After` header under the
endpoint's per-IP abuse controls. Throttled responses keep the `suggestions`
key and include `error`, `type = "rate_limit"`, and `request_id`.

**Response:**
```json
{
  "suggestions": [
    {"type": "topic", "label": "Eviction", "id": 123},
    {"type": "faq", "label": "What do I do if I get an eviction notice?", "id": "faq_45"}
  ]
}
```

### GET `/assistant/api/faq?q=eviction`

Search FAQs.

May return `429 Too Many Requests` with a `Retry-After` header under the
endpoint's per-IP abuse controls. Throttled responses preserve the active body
shape (`results` / `count`, `categories`, or `faq: null`) and include `error`,
`type = "rate_limit"`, and `request_id`.

Successful search results expose only `id`, `question`, `answer`, and `url`.
Browse mode (`GET /assistant/api/faq`) returns `categories` items with only
`name` and `count`.

**Response:**
```json
{
  "results": [
    {
      "id": "faq_45",
      "question": "What do I do if I get an eviction notice?",
      "answer": "You have options...",
      "url": "/faq"
    }
  ],
  "count": 1
}
```

## Development

### Local Testing

```bash
# Start DDEV
ddev start

# Enable module
ddev drush en ilas_site_assistant -y

# Clear caches
ddev drush cr

# Watch logs
ddev drush watchdog:show --filter=ilas_site_assistant
```

### Cache Management

The module caches FAQ and topic data for performance:

```bash
# Clear all caches
ddev drush cr

# Or clear specific cache bins
ddev drush cache:rebuild
```

### Testing Intent Detection

Visit `/assistant` and try:
- "I need a form for eviction"
- "How do I apply for help?"
- "What are the office hours?" → offices
- "Can I sue my landlord?" → policy violation (escalation)

### CSS Customization

Override CSS custom properties in your theme:

```css
:root {
  --assistant-primary: #1263a0;
  --assistant-primary-dark: #0e4f80;
  --assistant-radius: 12px;
}
```

## Deployment to Pantheon

### Pre-deployment Checklist

1. Commit module to repository
2. Export configuration: `ddev drush cex -y`
3. Commit config changes
4. Push to Pantheon

### Post-deployment (standardized)

Use the repo-managed deploy wrapper so update hooks are never skipped:

```bash
# Dev
bash scripts/deploy/pantheon-deploy.sh --env dev

# Test
bash scripts/deploy/pantheon-deploy.sh --env test

# Live (backup + confirmation required by default)
bash scripts/deploy/pantheon-deploy.sh --env live
```

Optional flags:
- `--dry-run` prints the exact commands without executing remote operations.
- `--site <machine-name>` overrides the default site machine name.
- `--yes-live` bypasses live confirmation prompt.
- `--skip-live-backup` skips automatic live backup (not recommended).

This wrapper runs Drush deploy on Pantheon (`updatedb -> config:import -> cache:rebuild -> deploy:hook`) and then checks `updatedb:status` again.  
These deploy commands affect **remote database/runtime state** only; they do not modify git commits or local tracked files.

### Environment-specific Settings

For production, consider:
- Setting `enable_logging: true` for analytics
- Reviewing `excluded_paths` for admin areas
- Verifying canonical URLs match production paths

## Troubleshooting

### Widget Not Appearing

1. Check if `enable_global_widget` is TRUE
2. Check if current path is in `excluded_paths`
3. Clear caches: `drush cr`
4. Check browser console for JS errors

### FAQ Not Finding Content

1. Verify FAQ paragraphs exist with `field_faq_question` and `field_faq_answer`
2. Clear FAQ cache: The cache auto-expires after 1 hour
3. Check paragraph types are `faq_item` within `faq_smart_section`

### Resources Not Finding Content

1. Verify `resource` nodes have `field_topics` populated
2. Check topic → service area mapping via `field_service_areas`
3. Clear resource cache

### Policy Filter Too Aggressive

Fallback policy keywords are code-owned for governance review:
- Update the governed keyword lists in `src/Service/PolicyFilter.php`
- Add or adjust PHPUnit coverage that documents the intended change
- Deploy the code change instead of editing runtime configuration

## Security Considerations

- All API endpoints require `access content` permission
- POST endpoint requires CSRF token (handled by Drupal core)
- User input is sanitized before processing
- PII detection prevents accidental data exposure
- No chat transcripts are stored
- "No answer" queries are sanitized and truncated before storage

## License

Proprietary - Idaho Legal Aid Services

## Contact replies

Four questions about reaching Idaho Legal Aid Services get a fixed reply whose
wording the site lead approved on 16 December 2026. The text is in
`src/Service/ContactReplyBuilder.php` and is pinned word for word by
`ContactReplyBuilderTest`; change the wording only with the site lead.

| Question | Reply | Facts come from |
|---|---|---|
| Is the advice line open (today, now, what hours)? | Open or closed right now, and when it next opens | `AdviceLineSchedule` (the hours on the Legal Advice Line page). Holidays are not known, so the reply says the line is closed on them |
| Is there an email address? | The contact address, and that an email is not an application | `field_office_email` on the office pages |
| My call was cut off | Asks which office, one button each; then that office's number and hours | The office pages (`OfficeDirectory`) |
| Do I qualify? | The rule the FAQ gives; never a yes or no | The FAQ item on eligibility requirements |
| I already applied, how long until someone calls? | An intake specialist makes contact once the application is reviewed; no waiting time is given | The Apply for Help page, which gives none |
| The online application will not let me (pick my county) | Apply by phone or at an office, and tell staff which county failed | The Apply for Help page |
| I need to talk to a person | How to call at this moment, the offices and the email address | `AdviceLineSchedule`, the office pages |
| Can someone call me back? | Not from the chat; staff call back when all of them are busy, so have a number ready; how to call at this moment | The Legal Advice Line page |
| Can I apply for my mother? | The website does not say; call and ask | Nothing on the site answers this, and the reply says so |

The last three were added in January 2027 and are not part of the December
approval. Asking for a person used to count as frustration; only a message that
also complains still does.

- The replies are chosen in `AssistantApiController::contactReply()`, from the
  `legal_advice_line`, `offices_contact` and `eligibility` intents.
- An office chosen after "Which office did you call?" arrives either as a
  clicked button (`dropped_call:<office>`) or as a typed name on the very next
  turn; `droppedCallChoice()` recognises both. Each stored turn keeps its
  reply's `reason_code` for this.
- Reply text leaves the controller as plain text (`PlainReplyText`), because
  the widget writes it as text and `t()` escapes placeholder values for HTML.

## Replies to a visitor's situation

Some messages need an answer about the situation before one about the topic.
Fixed patterns find them, no language model is asked, and the replies are in
`src/Service/SituationReplyBuilder.php`, pinned word for word by
`SituationReplyBuilderTest`. They give no number of days, promise no lawyer and
never say how a case will end.

| Situation | Found by | Reply |
|---|---|---|
| A date that must not be missed: ordered to move out, missed court, court soon, missed deadline, served with papers, a deadline | `TimePressure` | First steps for that kind of date, then how to call at this moment. Goes before everything except safety replies, scope and policy exits |
| Another state | `OtherJurisdiction` (`ELSEWHERE`), through `OutOfScopeClassifier` | The out-of-scope reply, unless the visitor describes an emergency |
| Idaho and another state | `OtherJurisdiction` (`MORE_THAN_ONE_STATE`) | Which state's law applies depends on the facts; both ways to get help |
| A reservation | `OtherJurisdiction` (`RESERVATION`) | Tribal, state or federal law may apply; the tribal rights page |
| Several problems, or several questions announced | `SeveralProblems` | Names them, the one with the least time first, with one button each. A typed "the second one" or "the job one" on the next turn opens that topic, and so does "ok now the car" later on. The pages shown with it are looked up with the problem's own words (`search` in `PROBLEMS`), not with "the second one" or the name on the button |
| A form, law or phone line asked for by name | `NamedSource`, then `NamedSourceLookup` | When neither page text, titles nor file names on this site have the name: "I could not find …", in front of the usual reply. A section of Idaho's laws always gets the link to them |
| Court papers, in a question about something else | `TimePressure::hasCourtPapers()` | A reminder to look for the date, in front of the usual reply |
| "What happens if I miss my court date?", "I can't make it to my hearing" | `TimePressure::asksAboutMissingCourt()` | Go, or call the clerk before the hearing, in front of the usual reply |

- A question in general terms ("What is the deadline to answer a summons?") and
  a date of somebody else ("my ex has court tomorrow") are not a visitor's own
  date. The unit test of each reader lists what it must leave alone; add the
  sentence there first when one is misread.
- `NamedSourceLookup` says nothing when the page text has not been collected
  (`drush ilas:passages-rebuild`) or the database does not answer. It never
  says that a form or law does not exist.
- These replies and the contact replies are written in advance (`_written_reply`,
  removed before the reply is sent). They list no pages, so no PDF guide is
  offered under them and no note says that "the information cited" may be old.
- After an urgent eviction reply, other problems in the same message are named
  in one added paragraph. Replies about someone in danger are never added to.

## Notice before the first message

Wording approved by the site lead on 16 December 2026; the full text is in the
comment at the top of `src/Service/StorageNotice.php`.

- Its first two sentences (what Aila is, and that it does not give legal
  advice) are the setting `disclaimer_text`, the line always shown above the
  chat.
- The rest (do not type personal details, what is stored and for how long, the
  privacy policy) comes from `StorageNotice` and is drawn by the widget as the
  first thing in every conversation (`showStorageNotice()`), on every page and
  on `/assistant`.
- `/assistant` shows all of it. The pop-up is small, and the whole notice
  filled most of its chat area, so there it shows the sentence about personal
  details and a "What is stored?" control that opens the rest in place (the
  site lead's decision of 16 December 2026).
- The 30 days in the notice is `StorageNotice::RETENTION_DAYS`. The governance
  module keeps and deletes the text; its `StorageNoticeRetentionTest` fails if
  that number and `GovernanceConversationLogger::RETENTION_DAYS` differ.
- The sentences about the Exit and Clear chat buttons came with those buttons
  in January 2027 and are not part of the wording approved in December.
- The notice is English only until a Spanish wording has been reviewed.

## Leaving the chat

Some visitors share a device with the person they are asking about.

- **Exit.** The link in the chat's header and the one in the site header carry
  `data-quick-exit`. The theme's `js/quick-exit.js` handles both: it tells the
  page (`ilas:quick-exit`, on which the widget drops the conversation and stops
  saving it), empties the tab's session storage, blanks the page and replaces
  it in the tab's history. Without JavaScript they are plain links.
- **Clear chat.** Starts a new conversation with a new ID. A reply to the old
  one that arrives later is dropped.
- **Neither** erases the browser's history or the copy the site keeps for
  `RETENTION_DAYS`; the notice says so, and no text may promise more.
- **Back and Forward.** Browsers keep recent pages in memory and bring them
  back with the chat as it was. On `pageshow` the widget compares it with
  session storage, which decides.
- **Danger replies.** The chat stays open from page to page, except after a
  reply to someone who may be in danger (`DANGER_REPLIES` in
  `js/assistant-widget.js`). The next page then keeps it closed until the
  visitor opens it. Add a new danger reply's `escalation_type` to that list.

The pop-up is a non-modal dialog on purpose. It can be open when a page loads,
and making the page behind it inert would block the page a visitor came to
read, and the site's own Exit link.

## Personal details in a message

A message with an identifier in it is not refused: the identifier is taken
out and the rest is answered, with a line above the answer saying so (audit
backlog B-004; wording approved by the site lead on 17 December 2026).

- `PersonalDetailsRemover` decides what an identifier is: an email address, a
  phone number, a Social Security or card number, a date of birth, a case or
  licence number, a street address, a name given as "my name is ...". Words
  alone are not ("social security", "case number"), nor are plain dates and
  amounts. It is stricter than `PiiRedactor`, which cleans text for storage
  and logs, because what it leaves is what gets answered.
- `PersonalDetailsStep` fixes the order: the message is judged as typed
  first, so a crisis is always answered as a crisis; otherwise identifiers
  are removed and the rest is judged again. From then on routing, search, the
  language services, the stored conversation and the logs get the text
  without them.
- A bare identifier with no question keeps the privacy reply. Statements of
  immigration status are still refused, as before.

## PDFs offered as guides

The assistant can offer up to two PDFs next to an answer ("Also in these
guides"), each with its page number and a link that opens the PDF on that
page. The rule was approved by the site lead on 10 December 2026.

**Which PDFs.** Only a document that staff have signed off. On the document's
edit form:

| Field | Meaning |
|---|---|
| Assistant: use of this PDF | "May be quoted" lets the assistant read the PDF. "Link only" (or empty) and "Do not use" do not. |
| Assistant: signed off on | The day someone read the PDF and allowed it. A sign-off lasts 12 months. |
| Assistant: language of this PDF | English or Spanish. A PDF is offered only for questions in its language. |

The document also needs a **title someone typed**. A document still named
after its file ("custody-basics-guide.pdf") is not offered: the name is what
visitors see in the link.

A sign-off ends when the file is replaced: the document goes back to "Link
only" unless the same save gives it a new sign-off date. The document must
also be attached to an approved item on an approved page; when the page is
unpublished the PDF is no longer offered, at once.

**When one is offered.** Page text keeps its places; PDFs are searched
separately and never appear among the results or in the answer text. A PDF is
offered when its best passage is at least `pdf_passages.min_score` (0.43)
similar to the question and no more than `pdf_passages.margin` (0.04) below
the best page text, two at most (`pdf_passages.max_offers`).

**Switch.** `pdf_passages.mode` is `off` in config. An environment opts in
with the secret `ILAS_PDF_PASSAGES_MODE=on`; it also needs passage search
(`ILAS_PASSAGE_RETRIEVAL_MODE=on`).

**Commands.**

```
drush ilas:pdf-signoff-import --dry-run   # mark the 31 PDFs allowed on 10 December 2026
drush ilas:pdf-signoff-status             # sign-offs that lapse soon, and allowed PDFs not read today (no title, lapsed)
drush ilas:pdf-passages-rebuild --dry-run # passages of the signed-off PDFs
drush ilas:vector-backfill passage_vector --until-complete
```

The text of a PDF is read through the search server's extract handler, from
Drush or cron only (a few PDFs per cron run), when a document has no passages
yet or its file changed.

Code: `PdfSignOff`, `PdfSignOffRegister`, `PdfTextExtractor`,
`PdfPassageBuilder`, `PdfGuideFinder`, `QuestionVector`; the reply step is
`AssistantApiController::withPdfGuides()`; the widget draws `guides` in
`renderGuides()`.
