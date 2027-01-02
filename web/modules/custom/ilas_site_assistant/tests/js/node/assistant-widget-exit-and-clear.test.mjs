/**
 * @file
 * Leaving the chat: exit links, "Clear chat", and danger replies.
 *
 * Someone may share a device with the person they are asking about. These
 * tests cover what stays in the tab after an exit link or "Clear chat", and
 * that the chat does not open by itself after a reply about danger. The exit
 * link's own work (leaving the page) is in the theme: quick-exit.test.mjs.
 */

import { describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget } from './_widget-harness.mjs';

const KEY = 'ilas_assistant_state';
const ANSWER = { type: 'faq', message: 'An answer.', buttons: [] };
const danger = (type) => ({ type: 'escalation', escalation_type: type, message: 'Call 911.', buttons: [] });

function stored(window) {
  const raw = window.sessionStorage.getItem(KEY);
  return raw === null ? null : JSON.parse(raw);
}

function press(window, element) {
  element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
}

/** What quick-exit.js does to the page before it leaves. */
function exit(window) {
  window.document.dispatchEvent(new window.CustomEvent('ilas:quick-exit'));
  window.sessionStorage.clear();
}

/** The browser brings the page back from memory. */
function comeBack(window) {
  const event = new window.Event('pageshow');
  Object.defineProperty(event, 'persisted', { value: true });
  window.dispatchEvent(event);
}

function panel(document) {
  return document.querySelector('#assistant-panel');
}

function openChat(window) {
  press(window, window.document.querySelector('#assistant-toggle'));
  assert.equal(panel(window.document).hidden, false, 'the chat is open');
}

function pause(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * Makes the next reply wait until release() is called.
 */
function holdReplies(window) {
  const answer = window.fetch;
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  window.fetch = (url, init) => (url === '/assistant/api/message'
    ? gate.then(() => answer(url, init))
    : answer(url, init));
  return () => { window.fetch = answer; release(); };
}

function submit(window, text) {
  window.document.querySelector('.assistant-input').value = text;
  window.document.querySelector('.assistant-input-form')
    .dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
}

describe('exit links', () => {
  test('the chat has an exit link that works without JavaScript', async () => {
    const { document } = await loadWidget([ANSWER]);
    const link = document.querySelector('.assistant-panel-header a[data-quick-exit]');
    assert.ok(link, 'the header has an exit link');
    assert.equal(link.getAttribute('href'), 'https://www.google.com/');
    assert.match(link.textContent, /Exit site/);
    assert.equal(link.getAttribute('aria-label'), 'Exit site securely');
  });

  test('an exit empties the chat and keeps it out of storage', async () => {
    const { window, document, send } = await loadWidget([ANSWER]);
    openChat(window);
    await send('my private question');
    assert.match(window.sessionStorage.getItem(KEY), /my private question/);

    exit(window);
    assert.equal(stored(window), null);
    assert.doesNotMatch(document.querySelector('.assistant-chat').textContent, /my private question/);

    // What the page may still do before the browser has left it.
    press(window, document.querySelector('.panel-close-btn'));
    assert.equal(stored(window), null, 'closing the chat does not write it back');
  });

  test('a reply that is on its way when the visitor leaves is not stored', async () => {
    const { window, document } = await loadWidget([ANSWER]);
    openChat(window);
    const release = holdReplies(window);
    submit(window, 'my private question');
    await pause(20);

    exit(window);
    release();
    await pause(50);
    assert.equal(stored(window), null);
    assert.doesNotMatch(document.querySelector('.assistant-chat').textContent, /An answer/);
  });

  test('an earlier page that comes back from memory has lost the chat as well', async () => {
    const { window, document, send } = await loadWidget([ANSWER]);
    openChat(window);
    await send('my private question');

    // The visitor went on to another page and left from there.
    window.sessionStorage.clear();
    comeBack(window);

    const text = document.querySelector('.assistant-chat').textContent;
    assert.doesNotMatch(text, /my private question/);
    assert.match(text, /Hello/, 'the chat starts over');
    assert.equal(panel(document).hidden, true, 'and it is closed');

    await send('a new question');
    assert.equal(stored(window).messages.length, 3, 'the new conversation is stored as usual');
  });
});

describe('coming back to an earlier page', () => {
  test('shows what was said on later pages', async () => {
    const { window, document, send } = await loadWidget([ANSWER]);
    openChat(window);
    await send('first question');

    const later = stored(window);
    later.messages.push({ role: 'user', kind: 'text', text: 'second question' });
    window.sessionStorage.setItem(KEY, JSON.stringify(later));
    comeBack(window);

    const text = document.querySelector('.assistant-chat').textContent;
    assert.match(text, /first question[\s\S]*second question/);
    assert.equal(text.match(/first question/g).length, 1, 'nothing is shown twice');
    assert.equal(stored(window).conversationId, later.conversationId);
    assert.equal(panel(document).hidden, false, 'an open chat stays open');
  });

  test('leaves an unchanged chat alone', async () => {
    const { window, document, send } = await loadWidget([ANSWER]);
    openChat(window);
    const reply = await send('first question');
    comeBack(window);
    assert.ok(document.contains(reply), 'the messages were not drawn again');
  });
});

describe('Clear chat', () => {
  test('is offered once there is something to clear', async () => {
    const { document, send } = await loadWidget([ANSWER]);
    const button = document.querySelector('.assistant-clear-btn');
    assert.equal(button.tagName, 'BUTTON');
    assert.equal(button.hidden, true);
    await send('a question');
    assert.equal(button.hidden, false);
  });

  test('is offered for a conversation from an earlier page', async () => {
    const first = await loadWidget([ANSWER]);
    await first.send('a question');
    const { document } = await loadWidget([ANSWER], { savedState: first.window.sessionStorage.getItem(KEY) });
    assert.equal(document.querySelector('.assistant-clear-btn').hidden, false);
  });

  test('starts a new conversation with nothing of the old one', async () => {
    const notice = { lead: 'No personal details.', more: '', privacyPath: '' };
    const { window, document, sent, send } = await loadWidget([ANSWER], { settings: { storageNotice: notice } });
    openChat(window);
    await send('my private question');
    const before = stored(window);
    document.querySelector('.assistant-input').value = 'half a sentence';

    press(window, document.querySelector('.assistant-clear-btn'));

    const chat = document.querySelector('.assistant-chat');
    assert.doesNotMatch(chat.textContent, /my private question|An answer/);
    assert.equal(chat.querySelectorAll('.assistant-storage-notice').length, 1);
    assert.equal(chat.querySelectorAll('.chat-message').length, 1, 'only the greeting');
    assert.match(chat.querySelector('.assistant-clear-status').textContent, /Chat cleared/);
    assert.equal(document.querySelector('.assistant-input').value, '');
    assert.equal(document.querySelector('.assistant-clear-btn').hidden, true);

    const after = stored(window);
    assert.notEqual(after.conversationId, before.conversationId);
    assert.equal(after.messages.length, 1);
    assert.equal(after.lastResponseRequestId, null);

    await send('something else');
    assert.equal(sent.at(-1).conversation_id, after.conversationId, 'the server sees a new conversation');
  });

  test('drops a reply to the old conversation and lets the visitor go on', async () => {
    const { window, document, send } = await loadWidget([ANSWER]);
    openChat(window);
    await send('first question');
    const release = holdReplies(window);
    submit(window, 'second question');
    await pause(20);

    press(window, document.querySelector('.assistant-clear-btn'));
    assert.equal(document.querySelector('.assistant-send-btn').disabled, false, 'a new question can be sent at once');
    release();
    await pause(50);
    assert.equal(document.querySelectorAll('.chat-message').length, 1, 'only the greeting');
  });
});

describe('after a reply about danger', () => {
  async function nextPage(reply) {
    const first = await loadWidget([reply]);
    openChat(first.window);
    await first.send('something happened');
    assert.equal(stored(first.window).isOpen, true);
    return loadWidget([ANSWER], { savedState: first.window.sessionStorage.getItem(KEY) });
  }

  test('the chat stays open from page to page after any other reply', async () => {
    const replies = [ANSWER, danger('eviction_emergency'), danger('scam_emergency'), danger('legal_advice')];
    for (const reply of replies) {
      const { document } = await nextPage(reply);
      assert.equal(panel(document).hidden, false, reply.escalation_type || reply.type);
    }
  });

  test('the next page keeps it closed, with the conversation in it', async () => {
    const types = [
      'crisis', 'emergency', 'emergency_services', 'dv_emergency', 'high_risk_dv', 'child_emergency', 'elder_emergency',
    ];
    for (const type of types) {
      const { document } = await nextPage(danger(type));
      assert.equal(panel(document).hidden, true, type);
      assert.match(document.querySelector('.assistant-chat').textContent, /something happened[\s\S]*Call 911/);
    }
  });

  test('a page that comes back from memory closes it', async () => {
    const { window, document, send } = await loadWidget([danger('dv_emergency')]);
    openChat(window);
    await send('something happened');
    comeBack(window);
    assert.equal(panel(document).hidden, true);
  });
});
