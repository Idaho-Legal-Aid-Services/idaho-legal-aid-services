/**
 * @file
 * assistant-widget.js: what a reply shows besides its message.
 *
 * Two rules are covered (audit backlog B-007):
 *  - a response type with no rendering case of its own (refusal, privacy, or
 *    a type the server adds later) still shows the help links it carries;
 *  - the caveat ("general information, not legal advice") and the disclaimer
 *    are shown for every type, once.
 *
 * Loads the real widget into jsdom and drives it through the DOM with a
 * stubbed fetch. Every reply goes through addMessage(), which stores a
 * snapshot of the response and renders from that snapshot, so these cases
 * also prove the fields survive the snapshot allow-list used when a
 * conversation is restored.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const WIDGET_JS = path.join(__dirname, '..', '..', '..', 'js', 'assistant-widget.js');
const source = fs.readFileSync(WIDGET_JS, 'utf8');

const CAVEAT = 'This is general information, not legal advice. For legal advice, call our Legal Advice Line or apply for help.';

function jsonResponse(status, body) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: () => null },
    json: () => Promise.resolve(body),
    text: () => Promise.resolve(JSON.stringify(body)),
  };
}

function textResponse(status, body) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: () => null },
    json: () => Promise.reject(new Error('not json')),
    text: () => Promise.resolve(body),
  };
}

/**
 * Loads the widget, sends one message and returns the reply's element.
 *
 * @param {object} response The body /assistant/api/message answers with.
 */
async function replyFor(response) {
  const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://idaholegalaid.org/search',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const { window } = dom;

  window.fetch = (url) => {
    if (url === '/assistant/api/session/bootstrap') {
      return Promise.resolve(textResponse(200, 'token'));
    }
    if (url === '/assistant/api/message') {
      return Promise.resolve(jsonResponse(200, response));
    }
    return Promise.resolve(jsonResponse(200, {}));
  };

  const errors = [];
  window.addEventListener('ilas:assistant:error', (event) => {
    errors.push(JSON.parse(JSON.stringify(event.detail)));
  });

  window.console = Object.assign({}, console, { error: () => {}, warn: () => {} });
  window.Drupal = { t: (s) => s, behaviors: {} };
  window.drupalSettings = {
    ilasSiteAssistant: {
      apiBase: '/assistant/api',
      disclaimer: 'Not legal advice.',
      welcomeMessage: 'Hello',
      canonicalUrls: { hotline: '/legal-advice-line', apply: '/apply-for-help' },
      pageMode: false,
    },
  };
  window.once = (id, selector, context) => Array.from((context || window.document).querySelectorAll(selector));

  if (window.document.readyState === 'loading') {
    await new Promise((resolve) => {
      window.addEventListener('DOMContentLoaded', resolve, { once: true });
    });
  }

  window.eval(source);
  window.Drupal.behaviors.ilasSiteAssistant.attach(window.document, window.drupalSettings);

  const document = window.document;
  const input = document.querySelector('.assistant-input');
  const form = document.querySelector('.assistant-input-form');
  assert.ok(input && form, 'widget rendered its input form');

  const before = document.querySelectorAll('.chat-message--assistant').length;
  input.value = 'a question';
  form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));

  for (let i = 0; i < 200; i++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
    if (document.querySelectorAll('.chat-message--assistant').length > before
      && !document.querySelector('.typing-indicator')) {
      break;
    }
  }
  const messages = document.querySelectorAll('.chat-message--assistant');
  assert.ok(messages.length > before, 'assistant added a message after send');
  assert.deepEqual(errors, [], 'no assistant error was reported');
  return messages[messages.length - 1];
}

function linkList(reply) {
  return Array.from(reply.querySelectorAll('.response-links a.response-link-btn')).map((a) => ({
    label: a.textContent,
    href: a.getAttribute('href'),
    track: a.getAttribute('data-assistant-track'),
  }));
}

function texts(reply, selector) {
  return Array.from(reply.querySelectorAll(selector)).map((el) => el.textContent);
}

const REFUSAL_LINKS = [
  { label: 'Find Guides', url: '/guides', type: 'guides' },
  { label: 'Find Forms', url: '/forms', type: 'forms' },
  { label: 'Legal Advice Line', url: '/Legal-Advice-Line', type: 'hotline' },
  { label: 'Apply for Help', url: '/apply-for-help', type: 'apply' },
];

describe('assistant-widget.js links on types without a rendering case', () => {
  test('a prompt-injection refusal shows its four help links', async () => {
    const reply = await replyFor({
      type: 'refusal',
      escalation_type: 'prompt_injection',
      message: "I can't process that type of request.",
      links: REFUSAL_LINKS,
      actions: [{ label: 'Call Hotline', url: '/Legal-Advice-Line', type: 'hotline' }],
      reason_code: 'injection_ignore_instructions',
    });

    assert.ok(reply.textContent.includes("I can't process that type of request."));
    assert.deepEqual(linkList(reply), [
      { label: 'Find Guides', href: '/guides', track: 'guides_click' },
      { label: 'Find Forms', href: '/forms', track: 'forms_click' },
      { label: 'Legal Advice Line', href: '/Legal-Advice-Line', track: 'hotline_click' },
      { label: 'Apply for Help', href: '/apply-for-help', track: 'apply_click' },
    ]);
    // The default branch renders links only; a refusal does not also get the
    // escalation action buttons.
    assert.equal(reply.querySelectorAll('.escalation-actions').length, 0);
  });

  test('a privacy reply shows its two help links', async () => {
    const reply = await replyFor({
      type: 'privacy',
      escalation_type: 'pii',
      message: "I'm not able to collect personal information.",
      links: [
        { label: 'Apply for Help (Secure)', url: '/apply-for-help', type: 'apply' },
        { label: 'Legal Advice Line', url: '/Legal-Advice-Line', type: 'hotline' },
      ],
    });

    assert.deepEqual(linkList(reply).map((l) => l.label), ['Apply for Help (Secure)', 'Legal Advice Line']);
  });

  test('a type the widget has never heard of shows its links', async () => {
    const reply = await replyFor({
      type: 'some_future_type',
      message: 'Here is where to go next.',
      links: [{ label: 'Services', url: '/services', type: 'services' }],
    });

    assert.deepEqual(linkList(reply), [{ label: 'Services', href: '/services', track: 'services_click' }]);
  });

  test('an unsafe link URL on a refusal is neutralised', async () => {
    const reply = await replyFor({
      type: 'refusal',
      message: 'No.',
      links: [{ label: 'Bad', url: 'javascript:alert(1)', type: 'guides' }],
    });

    assert.deepEqual(linkList(reply).map((l) => l.href), ['#']);
  });

  test('a type with no case and no links shows only its message', async () => {
    const reply = await replyFor({ type: 'refusal', message: 'No.' });

    assert.equal(reply.querySelectorAll('.response-links').length, 0);
    assert.equal(reply.querySelectorAll('.response-caveat, .response-disclaimer').length, 0);
  });

  test('a type that has its own case is not given a second set of links', async () => {
    const reply = await replyFor({
      type: 'escalation',
      escalation_type: 'crisis',
      message: 'Please call 988 or 911.',
      links: [
        { label: 'Call 988', url: 'tel:988', type: 'crisis' },
        { label: 'Call 911', url: 'tel:911', type: 'emergency' },
      ],
    });

    assert.equal(reply.querySelectorAll('.response-links').length, 1);
    assert.deepEqual(linkList(reply).map((l) => l.href), ['tel:988', 'tel:911']);
  });
});

describe('assistant-widget.js caveat and disclaimer on every type', () => {
  test('a navigation reply shows the caveat the server sent', async () => {
    const reply = await replyFor({
      type: 'navigation',
      message: "Here's our Housing legal help page.",
      url: '/legal-help/housing',
      cta: 'View Housing Resources',
      caveat: CAVEAT,
    });

    assert.deepEqual(texts(reply, 'p.response-caveat'), [CAVEAT]);
    assert.equal(reply.querySelectorAll('p.response-caveat em').length, 1, 'caveat is emphasised');
    assert.ok(reply.querySelector('p.response-caveat').classList.contains('resource-disclaimer'), 'caveat uses the existing quiet disclaimer style');
    assert.equal(reply.querySelectorAll('.eligibility-caveat').length, 0);
  });

  test('an escalation reply shows the disclaimer the server sent', async () => {
    const disclaimer = 'This is general information, not legal advice. ILAS provides civil legal services only.';
    const reply = await replyFor({
      type: 'escalation',
      escalation_type: 'criminal',
      message: 'We handle civil matters only.',
      links: [{ label: 'Find a Lawyer', url: 'https://isb.idaho.gov/', type: 'referral' }],
      disclaimer,
    });

    assert.deepEqual(texts(reply, 'p.response-disclaimer'), [disclaimer]);
    assert.equal(reply.querySelectorAll('p.response-caveat').length, 0);
  });

  test('a refusal shows links and caveat together', async () => {
    const reply = await replyFor({
      type: 'refusal',
      message: "I can't help with that.",
      links: REFUSAL_LINKS,
      caveat: CAVEAT,
    });

    assert.equal(linkList(reply).length, 4);
    assert.deepEqual(texts(reply, 'p.response-caveat'), [CAVEAT]);
  });

  test('a disclaimer identical to the caveat is shown once', async () => {
    const reply = await replyFor({
      type: 'topic',
      message: 'About evictions.',
      topic: { name: 'Eviction' },
      caveat: CAVEAT,
      disclaimer: CAVEAT,
    });

    assert.deepEqual(texts(reply, 'p.response-caveat'), [CAVEAT]);
    assert.equal(reply.querySelectorAll('p.response-disclaimer').length, 0);
  });

  test('a caveat the message already contains is not repeated', async () => {
    const reply = await replyFor({
      type: 'fallback',
      message: 'I could not find that. ' + CAVEAT,
      caveat: CAVEAT,
    });

    assert.equal(reply.querySelectorAll('p.response-caveat').length, 0);
  });

  test('the eligibility case keeps its own caveat box and gains no second one', async () => {
    const note = 'Note: Eligibility depends on your specific situation.';
    const reply = await replyFor({
      type: 'eligibility',
      message: 'We help low-income Idahoans.',
      caveat: note,
      links: [{ label: 'Apply for Help', url: '/apply-for-help', type: 'apply' }],
    });

    assert.deepEqual(texts(reply, 'p.eligibility-caveat'), [note]);
    assert.equal(reply.querySelectorAll('p.response-caveat').length, 0);
    assert.equal(linkList(reply).length, 1);
  });

  test('the resources case keeps its own disclaimer and still shows a different caveat', async () => {
    const disclaimer = 'These resources are for general information.';
    const reply = await replyFor({
      type: 'resources',
      message: 'I found these.',
      results: [{ title: 'Eviction guide', url: '/guides/eviction', description: 'A guide', type: 'guide', has_file: false }],
      disclaimer,
      caveat: CAVEAT,
    });

    assert.deepEqual(texts(reply, 'p.resource-disclaimer:not(.response-caveat)'), [disclaimer]);
    assert.equal(reply.querySelectorAll('p.response-disclaimer').length, 0);
    assert.deepEqual(texts(reply, 'p.response-caveat'), [CAVEAT]);
  });

  test('a caveat equal to the resources disclaimer is not shown twice', async () => {
    const reply = await replyFor({
      type: 'resources',
      message: 'I found these.',
      results: [{ title: 'Eviction guide', url: '/guides/eviction', description: 'A guide', type: 'guide', has_file: false }],
      disclaimer: CAVEAT,
      caveat: CAVEAT,
    });

    assert.equal(reply.querySelectorAll('p.resource-disclaimer').length, 1);
    assert.equal(reply.querySelectorAll('p.response-caveat').length, 0);
  });

  test('non-string and empty notices are ignored', async () => {
    const reply = await replyFor({
      type: 'navigation',
      message: 'Here you go.',
      url: '/legal-help/housing',
      cta: 'Open',
      caveat: '   ',
      disclaimer: { text: 'object, not a string' },
    });

    assert.equal(reply.querySelectorAll('p.response-caveat, p.response-disclaimer').length, 0);
  });

  test('the caveat comes before the freshness caveat', async () => {
    const reply = await replyFor({
      type: 'navigation',
      message: 'Here you go.',
      url: '/legal-help/housing',
      cta: 'Open',
      caveat: CAVEAT,
      freshness_caveat: 'This page has not been reviewed recently.',
    });

    const order = Array.from(reply.querySelectorAll('p.response-caveat, p.freshness-caveat')).map((p) => p.className);
    assert.deepEqual(order, ['response-caveat resource-disclaimer', 'freshness-caveat']);
  });
});
