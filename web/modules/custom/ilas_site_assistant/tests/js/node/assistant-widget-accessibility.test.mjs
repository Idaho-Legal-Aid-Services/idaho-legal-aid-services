/**
 * @file
 * The chat for people who use a keyboard or a screen reader.
 *
 * The pop-up is a non-modal dialog: the page behind it stays usable, and the
 * chat never takes the focus away from someone who is in the page.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget } from './_widget-harness.mjs';

const ANSWER = { type: 'faq', message: 'An answer.', buttons: [] };

function press(window, element) {
  element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
}

function escape(window) {
  window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
}

/** Loads the widget next to a link in the page, and opens it. */
async function openWithPage(replies = [ANSWER], options = {}) {
  const widget = await loadWidget(replies, options);
  const { window, document } = widget;
  const link = document.createElement('a');
  link.href = '/somewhere';
  document.body.prepend(link);
  press(window, document.querySelector('#assistant-toggle'));
  // The widget moves the focus 100 ms after it opens.
  await new Promise((resolve) => setTimeout(resolve, 130));
  return { ...widget, link, input: document.querySelector('.assistant-input') };
}

test('the question box has a label', async () => {
  const { document } = await loadWidget([ANSWER]);
  const input = document.querySelector('.assistant-panel .assistant-input');
  assert.equal(input.labels.length, 1);
  assert.equal(input.labels[0].textContent, 'Type your question');
});

test('the chat is a dialog that does not claim to block the page', async () => {
  const { document } = await loadWidget([ANSWER]);
  const panel = document.querySelector('#assistant-panel');
  assert.equal(panel.getAttribute('role'), 'dialog');
  assert.equal(panel.getAttribute('aria-label'), 'Aila Chat');
  assert.equal(panel.hasAttribute('aria-modal'), false);
});

test('Tab is never held inside the chat', async () => {
  const { window, document } = await openWithPage();
  const controls = document.querySelectorAll('.assistant-panel a, .assistant-panel button, .assistant-panel input');
  controls.forEach((control) => {
    for (const shiftKey of [false, true]) {
      const tab = new window.KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true });
      control.focus();
      assert.equal(control.dispatchEvent(tab), true, control.className);
    }
  });
});

test('the focus stays in the question box while a reply is on its way', async () => {
  const { document, input, send } = await openWithPage();
  assert.equal(document.activeElement, input);
  const reply = send('a question');
  assert.ok(document.querySelector('#typing-indicator'), 'the reply is on its way');
  assert.equal(input.disabled, false);
  assert.equal(document.activeElement, input);
  await reply;
  assert.equal(document.activeElement, input);
});

test('a reply does not take the focus from the page', async () => {
  const { document, link, send } = await openWithPage();
  const reply = send('a question');
  link.focus();
  await reply;
  assert.equal(document.activeElement, link);
});

test('screen readers hear once that Aila is typing', async () => {
  const { document, send } = await openWithPage();
  const reply = send('a question');
  const typing = document.querySelector('[role="log"] #typing-indicator');
  assert.equal(typing.textContent.trim(), 'Aila is typing');
  // A live region inside the log would be read a second time.
  assert.equal(typing.hasAttribute('role'), false);
  assert.equal(typing.querySelector('.typing-indicator').getAttribute('aria-hidden'), 'true');
  await reply;
});

test('Escape closes the chat and puts the focus on its button', async () => {
  const { window, document } = await openWithPage();
  escape(window);
  assert.equal(document.querySelector('#assistant-panel').hidden, true);
  assert.equal(document.activeElement.id, 'assistant-toggle');
});

test('Escape from the page closes the chat and leaves the focus there', async () => {
  const { window, document, link } = await openWithPage();
  link.focus();
  escape(window);
  assert.equal(document.querySelector('#assistant-panel').hidden, true);
  assert.equal(document.activeElement, link);
});

test('a chat that is still open on the next page does not take the focus', async () => {
  const first = await openWithPage();
  await first.send('a question');
  const savedState = first.window.sessionStorage.getItem('ilas_assistant_state');
  const { document } = await loadWidget([ANSWER], { savedState });
  await new Promise((resolve) => setTimeout(resolve, 130));
  assert.equal(document.querySelector('#assistant-panel').hidden, false);
  assert.equal(document.activeElement, document.body);
});

test('where the chat covers the page, moving on to the page closes it', async () => {
  const { document, link, input } = await openWithPage();
  link.focus();
  assert.equal(document.querySelector('#assistant-panel').hidden, false, 'on a tall screen both are in view');

  // The stylesheet hides the round button when the chat covers the page.
  document.querySelector('#assistant-toggle').style.display = 'none';
  input.focus();
  link.focus();
  assert.equal(document.querySelector('#assistant-panel').hidden, true);
  assert.equal(document.activeElement, link);
});
