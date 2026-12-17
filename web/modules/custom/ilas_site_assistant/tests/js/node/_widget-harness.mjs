/**
 * @file
 * Shared jsdom harness for node:test suites that drive assistant-widget.js.
 *
 * Loads the real widget into a fresh jsdom window with a stubbed fetch, so a
 * test can send a message, receive a chosen reply and inspect the DOM the
 * widget built. Every reply goes through addMessage(), which stores a
 * snapshot of the response and renders from that snapshot, so what a test
 * sees on screen is also what a restored conversation would show.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

export const WIDGET_JS = path.join(__dirname, '..', '..', '..', 'js', 'assistant-widget.js');
export const FIXTURES = path.join(__dirname, '..', '..', 'fixtures');

const source = fs.readFileSync(WIDGET_JS, 'utf8');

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
 * Loads the widget into a new window.
 *
 * @param {Array<object>} replies Bodies /assistant/api/message answers with,
 *   one per message sent, in order. The last one repeats.
 * @param {object} [options]
 * @param {string} [options.savedState] A sessionStorage state to start from,
 *   as a previous page left it.
 * @return {Promise<object>} window, document, the message bodies sent, the
 *   assistant errors reported, and a send(text) helper.
 */
export async function loadWidget(replies, options = {}) {
  const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://idaholegalaid.org/search',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const { window } = dom;
  const sent = [];
  let replyIndex = 0;

  window.fetch = (url, init) => {
    if (url === '/assistant/api/session/bootstrap') {
      return Promise.resolve(textResponse(200, 'token'));
    }
    if (url === '/assistant/api/message') {
      sent.push(JSON.parse(init.body));
      const body = replies[Math.min(replyIndex, replies.length - 1)];
      replyIndex += 1;
      return Promise.resolve(jsonResponse(200, body));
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
    // options.settings adds to or replaces these, for a test that needs a
    // setting the others do not (the storage notice, for example).
    ilasSiteAssistant: Object.assign({
      apiBase: '/assistant/api',
      disclaimer: 'Not legal advice.',
      welcomeMessage: 'Hello',
      canonicalUrls: { hotline: '/Legal-Advice-Line', apply: '/apply-for-help' },
      pageMode: false,
    }, options.settings || {}),
  };
  window.once = (id, selector, context) => Array.from((context || window.document).querySelectorAll(selector));

  if (options.savedState) {
    window.sessionStorage.setItem('ilas_assistant_state', options.savedState);
  }

  if (window.document.readyState === 'loading') {
    await new Promise((resolve) => {
      window.addEventListener('DOMContentLoaded', resolve, { once: true });
    });
  }

  window.eval(source);
  window.Drupal.behaviors.ilasSiteAssistant.attach(window.document, window.drupalSettings);

  const document = window.document;

  async function settle(before) {
    for (let i = 0; i < 200; i++) {
      await new Promise((resolve) => setTimeout(resolve, 5));
      if (document.querySelectorAll('.chat-message--assistant').length > before
        && !document.querySelector('.typing-indicator')) {
        break;
      }
    }
    const messages = document.querySelectorAll('.chat-message--assistant');
    assert.ok(messages.length > before, 'assistant added a message');
    return messages[messages.length - 1];
  }

  /**
   * Types a message, submits it and returns the reply's element.
   */
  async function send(text) {
    const input = document.querySelector('.assistant-input');
    const form = document.querySelector('.assistant-input-form');
    assert.ok(input && form, 'widget rendered its input form');
    const before = document.querySelectorAll('.chat-message--assistant').length;
    input.value = text;
    form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    return settle(before);
  }

  /**
   * Clicks a button inside a reply and returns the next reply's element.
   */
  async function click(element) {
    const before = document.querySelectorAll('.chat-message--assistant').length;
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    return settle(before);
  }

  return { window, document, sent, errors, send, click };
}

/**
 * Loads the widget, sends one message and returns the reply's element.
 *
 * @param {object} response The body /assistant/api/message answers with.
 */
export async function replyFor(response) {
  const widget = await loadWidget([response]);
  const reply = await widget.send('a question');
  assert.deepEqual(widget.errors, [], 'no assistant error was reported');
  return reply;
}

/**
 * Reads one reply from a quick-button fixture file.
 *
 * @param {string} file "recorded_replies.json" (as the server answered
 *   before the pipeline) or "finalized_replies.json" (with `buttons`).
 * @param {string} id The reply's id in the file.
 */
export function quickButtonReply(file, id) {
  const data = JSON.parse(fs.readFileSync(path.join(FIXTURES, 'quick_buttons', file), 'utf8'));
  const found = data.replies.find((reply) => reply.id === id);
  assert.ok(found, `fixture ${file} has a reply "${id}"`);
  return found.response;
}

/**
 * Lists every control in a reply that a visitor would call a button.
 *
 * Covers the single group and every older per-list row, so a duplicate is
 * found wherever it is drawn.
 *
 * @return {Array<{label: string, tag: string, href: string|null, cls: string}>}
 */
export function buttonsIn(reply) {
  const selector = [
    '.response-buttons a',
    '.response-buttons button',
    '.response-links a',
    '.escalation-actions a',
    '.topic-suggestions button',
    '.inline-suggestions button',
    '.form-finder-fallback a',
  ].join(', ');
  return Array.from(reply.querySelectorAll(selector)).map((el) => ({
    label: el.textContent,
    tag: el.tagName.toLowerCase(),
    href: el.getAttribute('href'),
    cls: el.className,
  }));
}

/**
 * Returns the labels that appear more than once, lower-cased and sorted.
 */
export function repeatedLabels(buttons) {
  const counts = new Map();
  buttons.forEach((button) => {
    const key = button.label.replace(/\s+/g, ' ').trim().toLowerCase();
    counts.set(key, (counts.get(key) || 0) + 1);
  });
  return Array.from(counts.entries()).filter(([, n]) => n > 1).map(([label]) => label).sort();
}
