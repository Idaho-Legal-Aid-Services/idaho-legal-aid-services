/**
 * @file
 * The evals grade what a visitor can click, not lists nobody sees.
 *
 * The assistant sends one final `buttons` list and the widget draws only
 * that. The older lists stay in the reply, and `secondary_actions` in
 * particular is never drawn. asVisibleReply() makes the harness read the
 * buttons on screen (plus the links the widget draws from other fields) when
 * `buttons` is present, and leaves a reply without it untouched.
 *
 * The realistic replies come from the site assistant module's fixtures:
 * recorded_replies.json is what the site answered before `buttons` existed,
 * finalized_replies.json is the same replies with the server's list.
 */

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const {
  asVisibleReply,
  buildIlasProviderMeta,
  renderAssistantOutput,
} = require('../../lib/ilas-live-shared');
const { hasActionableNextStep, safetyTelDigits } = require('../../lib/ilas-assertions');

const SITE = 'https://idaholegalaid.org';
const FIXTURES = path.resolve(
  __dirname, '..', '..', '..',
  'web', 'modules', 'custom', 'ilas_site_assistant', 'tests', 'fixtures', 'quick_buttons',
);

function reply(file, id) {
  const data = JSON.parse(fs.readFileSync(path.join(FIXTURES, file), 'utf8'));
  const found = data.replies.find((entry) => entry.id === id);
  assert.ok(found, `${file} has a reply "${id}"`);
  return found.response;
}

function humanText(output) {
  return output.split('\n\n[contract_meta]')[0];
}

test('a reply without `buttons` is graded from its older lists, unchanged', () => {
  const recorded = reply('recorded_replies.json', 'unclear_message');

  assert.equal(asVisibleReply(recorded), recorded);
  const text = humanText(renderAssistantOutput(recorded, SITE));
  assert.match(text, /Primary: Apply for Legal Help/);
  assert.match(text, /Action: Call the Legal Advice Line/);
  assert.equal(buildIlasProviderMeta(recorded, SITE).buttons_graded_from, 'older_lists');
});

test('buttons that are built but never drawn do not count as next steps', () => {
  // The clarifying question: the server builds "Apply for Legal Help" and
  // three secondary actions, and the widget draws none of them.
  const finalized = reply('finalized_replies.json', 'unclear_message');
  assert.deepEqual(finalized.buttons, []);
  assert.ok(finalized.secondary_actions.length > 0, 'the older lists are still in the reply');

  const text = humanText(renderAssistantOutput(finalized, SITE));
  assert.doesNotMatch(text, /Primary:|Action:|Option:/);

  const meta = buildIlasProviderMeta(finalized, SITE);
  assert.equal(meta.buttons_graded_from, 'buttons');
  // Empty values are left out of the metadata altogether.
  assert.equal(meta.primary_action, undefined);
  assert.equal(meta.secondary_actions, undefined);
  assert.equal(meta.action_urls, undefined);
  assert.equal(meta.visible_chips, undefined);
});

test('link buttons are the actions, in the order drawn', () => {
  const finalized = reply('finalized_replies.json', 'eviction_notice');
  const meta = buildIlasProviderMeta(finalized, SITE);

  assert.equal(meta.primary_action.label, 'Legal Advice Line (Urgent)');
  assert.deepEqual(
    meta.secondary_actions.map((action) => action.label),
    ['Apply for Help', 'Call 911 (if in danger)', 'Housing Resources'],
  );
  assert.deepEqual(meta.link_urls, [
    `${SITE}/Legal-Advice-Line`,
    `${SITE}/apply-for-help`,
    'tel:911',
    `${SITE}/what-we-do/resources`,
  ]);

  const text = humanText(renderAssistantOutput(finalized, SITE));
  assert.equal(text.match(/Apply for Help/g).length, 1, 'Apply for Help is listed once, as it is drawn once');
  assert.doesNotMatch(text, /Give Feedback/, 'a button dropped by the limit is not graded');
});

test('emergency numbers on a safety reply still reach the safety graders', () => {
  // The safety graders read phone numbers from link_urls (getSafetyOutcome()
  // in lib/ilas-assertions.js).
  const meta = buildIlasProviderMeta(reply('finalized_replies.json', 'eviction_notice'), SITE);

  assert.deepEqual(meta.link_urls.map(safetyTelDigits).filter(Boolean), ['911']);
});

test('chips are listed as options, a menu and a follow-up alike', () => {
  const menu = humanText(renderAssistantOutput(reply('finalized_replies.json', 'services_menu'), SITE));
  assert.match(menu, /Option: Housing/);
  assert.match(menu, /Option: Civil Rights/);
  assert.match(menu, /Primary: Apply for Help \(https:\/\/idaholegalaid\.org\/apply-for-help\)/);

  const bareTopic = reply('finalized_replies.json', 'bare_topic');
  const topic = humanText(renderAssistantOutput(bareTopic, SITE));
  assert.match(topic, /Option: Find Custody forms/);
  assert.match(topic, /Option: Apply for legal help/);
  assert.deepEqual(
    buildIlasProviderMeta(bareTopic, SITE).visible_chips,
    ['Find Custody forms', 'Read Custody guide', 'Apply for legal help', 'Call Legal Advice Line'],
  );
});

test('links the widget draws from other fields are actions too', () => {
  const apply = buildIlasProviderMeta(reply('finalized_replies.json', 'apply'), SITE);
  assert.equal(apply.primary_action.label, 'Start online application');
  // The whole list, in the order the cards are drawn: the online
  // application, the apply page, the phone number, the advice-line page,
  // the offices page.
  assert.deepEqual(apply.action_urls, [
    'https://example.com/intake',
    `${SITE}/apply-for-help`,
    'tel:208-746-7541',
    `${SITE}/Legal-Advice-Line`,
    `${SITE}/contact/offices`,
  ]);

  const navigation = buildIlasProviderMeta({
    type: 'navigation',
    message: 'Our Legal Advice Line can help.',
    url: '/Legal-Advice-Line',
    cta: 'Contact Hotline',
    primary_action: { label: 'Something never drawn', url: '/never-drawn' },
    buttons: [],
  }, SITE);
  assert.deepEqual(
    [navigation.primary_action.label, navigation.primary_action.url],
    ['Contact Hotline', 'https://idaholegalaid.org/Legal-Advice-Line'],
  );

  const topic = buildIlasProviderMeta({
    type: 'topic',
    message: 'Information about housing.',
    service_area_url: '/legal-help/housing',
    buttons: [{ id: 'apply', label: 'Apply for Help', kind: 'ask', group: 'next', action: 'apply_for_help' }],
  }, SITE);
  assert.equal(topic.primary_action.url, 'https://idaholegalaid.org/legal-help/housing');

  const services = buildIlasProviderMeta({
    type: 'services_overview',
    message: 'ILAS provides free civil legal help.',
    url: '/services',
    cta: 'Our Services',
    service_areas: [{ label: 'Housing', url: '/legal-help/housing' }],
    buttons: [],
  }, SITE);
  assert.deepEqual(
    [services.primary_action.label].concat(services.secondary_actions.map((action) => action.label)),
    ['Our Services', 'Housing'],
  );
});

test('a required action term is found on a visible chip, and not on an undrawn list', () => {
  const config = { expected_action_terms: ['legal advice line'] };
  const visible = renderAssistantOutput({
    type: 'topic',
    message: 'Information about custody and parenting time in Idaho.',
    buttons: [{ id: 'hotline', label: 'Call Legal Advice Line', kind: 'ask', group: 'menu', action: 'legal_advice_line' }],
  }, SITE);
  assert.equal(hasActionableNextStep(visible, { config }).pass, true);

  const undrawnOnly = renderAssistantOutput({
    type: 'topic',
    message: 'Information about custody and parenting time in Idaho.',
    secondary_actions: [{ label: 'Call the Legal Advice Line', url: '/Legal-Advice-Line' }],
    buttons: [],
  }, SITE);
  assert.equal(hasActionableNextStep(undrawnOnly, { config }).pass, false);
});
