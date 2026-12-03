/**
 * @file
 * assistant-widget.js: a visitor whose browser does not return the session
 * cookie (PHP-CQ / PHP-CR, 2026-12-02).
 *
 * Loads the real widget into jsdom and drives it through the DOM with a
 * stubbed fetch. The server contract being simulated: bootstrap answers 200
 * with a token, and /message answers 403 csrf_expired when the request has a
 * token but no session cookie.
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

const HOTLINE_URL = '/legal-advice-line';
const APPLY_URL = '/apply-for-help';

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
 * Loads the widget in widget mode.
 *
 * @param {Array<object>} messageResponses Responses for successive POSTs to
 *   /assistant/api/message, in order.
 */
async function loadWidget(messageResponses) {
  const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://idaholegalaid.org/search',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const { window } = dom;

  const calls = [];
  const queue = messageResponses.slice();
  window.fetch = (url, options) => {
    const method = (options && options.method) || 'GET';
    calls.push(method + ' ' + url);
    if (url === '/assistant/api/session/bootstrap') {
      return Promise.resolve(textResponse(200, 'token-' + calls.length));
    }
    if (url === '/assistant/api/message') {
      return Promise.resolve(queue.shift());
    }
    // /track and anything else.
    return Promise.resolve(jsonResponse(200, {}));
  };

  const errors = [];
  window.addEventListener('ilas:assistant:error', (event) => {
    errors.push(JSON.parse(JSON.stringify(event.detail)));
  });

  window.console = Object.assign({}, console, { error: () => {} });
  window.Drupal = { t: (s) => s, behaviors: {} };
  window.drupalSettings = {
    ilasSiteAssistant: {
      apiBase: '/assistant/api',
      disclaimer: 'Not legal advice.',
      welcomeMessage: 'Hello',
      canonicalUrls: { hotline: HOTLINE_URL, apply: APPLY_URL },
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

  return { window, calls, errors };
}

/** Types a message, submits the form and waits for the chat to settle. */
async function send(window, text) {
  const document = window.document;
  const input = document.querySelector('.assistant-input');
  const form = document.querySelector('.assistant-input-form');
  assert.ok(input && form, 'widget rendered its input form');

  const before = document.querySelectorAll('.chat-message--assistant').length;
  input.value = text;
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
  return messages[messages.length - 1];
}

const DENIED_NO_SESSION = () => jsonResponse(403, { error: true, error_code: 'csrf_expired', message: 'Session expired' });

describe('assistant-widget.js when the session cookie never comes back', () => {
  test('a denial that survives a fresh bootstrap is reported as cookies_blocked', async () => {
    const { window, calls, errors } = await loadWidget([DENIED_NO_SESSION(), DENIED_NO_SESSION()]);
    const last = await send(window, 'I need a form');

    assert.deepEqual(
      calls.filter((c) => !c.includes('/track')),
      [
        'GET /assistant/api/session/bootstrap',
        'POST /assistant/api/message',
        'GET /assistant/api/session/bootstrap',
        'POST /assistant/api/message',
      ],
      'one silent retry with a fresh token, then stop',
    );

    assert.equal(errors.length, 1);
    assert.equal(errors[0].errorCode, 'cookies_blocked');
    assert.equal(errors[0].status, 403);
    assert.equal(errors[0].feature, 'message_send');

    const recovery = last.querySelector('.recovery-message');
    assert.ok(recovery, 'recovery message rendered');
    assert.equal(recovery.getAttribute('role'), 'alert');
    assert.match(recovery.querySelector('.recovery-text').textContent, /blocking cookies/);
    assert.doesNotMatch(recovery.textContent, /Refresh page|expired/);

    // Refreshing cannot fix a blocked cookie, so neither button is offered.
    assert.equal(recovery.querySelector('.recovery-btn--refresh'), null);
    assert.equal(recovery.querySelector('.recovery-btn--retry'), null);

    const links = Array.from(recovery.querySelectorAll('a.escalation-btn'));
    assert.deepEqual(links.map((a) => a.getAttribute('href')), [HOTLINE_URL, APPLY_URL]);
    assert.deepEqual(links.map((a) => a.textContent), ['Call the hotline', 'Apply for help']);
  });

  test('a second blocked attempt focuses the newest message, not the first', async () => {
    const { window } = await loadWidget([
      DENIED_NO_SESSION(), DENIED_NO_SESSION(), DENIED_NO_SESSION(), DENIED_NO_SESSION(),
    ]);
    const document = window.document;
    const settle = () => new Promise((resolve) => setTimeout(resolve, 250));

    const first = await send(window, 'first try');
    await settle();
    assert.ok(first.querySelector('.recovery-message').contains(document.activeElement));

    document.querySelector('.assistant-input').focus();
    const second = await send(window, 'second try');
    await settle();

    assert.notEqual(second, first);
    assert.equal(document.querySelectorAll('.recovery-message').length, 2);
    assert.equal(
      document.activeElement,
      second.querySelector('.recovery-message a.escalation-btn'),
      'focus is on the first link of the newest recovery message',
    );
  });

  test('the legacy session_expired alias is classified the same way', async () => {
    const denied = () => jsonResponse(403, { error: true, error_code: 'session_expired' });
    const { window, errors } = await loadWidget([denied(), denied()]);
    const last = await send(window, 'hello');

    assert.equal(errors[0].errorCode, 'cookies_blocked');
    assert.ok(last.querySelector('.recovery-message a.escalation-btn'));
  });

  test('a genuinely expired session recovers on the silent retry', async () => {
    const { window, calls, errors } = await loadWidget([
      DENIED_NO_SESSION(),
      jsonResponse(200, { type: 'faq', message: 'Here is what I found.' }),
    ]);
    const last = await send(window, 'I need a form');

    assert.equal(calls.filter((c) => c === 'POST /assistant/api/message').length, 2);
    assert.equal(errors.length, 0, 'no error is reported when the retry succeeds');
    assert.equal(last.querySelector('.recovery-message'), null);
  });

  test('a token rejected for a session that did arrive keeps retry and refresh', async () => {
    const invalid = () => jsonResponse(403, { error: true, error_code: 'csrf_invalid' });
    const { window, errors } = await loadWidget([invalid(), invalid()]);
    const last = await send(window, 'hello');

    assert.equal(errors[0].errorCode, 'csrf_invalid');
    const recovery = last.querySelector('.recovery-message');
    assert.ok(recovery.querySelector('.recovery-btn--retry'));
    assert.ok(recovery.querySelector('.recovery-btn--refresh'));
    assert.equal(recovery.querySelector('a.escalation-btn'), null);
  });
});
