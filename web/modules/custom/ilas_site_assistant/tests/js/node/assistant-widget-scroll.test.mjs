/**
 * @file
 * The chat window follows a visitor who sends a message.
 *
 * A reply taller than the window is shown from its top, so the end of the
 * conversation is out of view. The window took that for a visitor reading
 * older messages: the next question and its answer stayed hidden behind a
 * small "New messages" button.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget } from './_widget-harness.mjs';

const WINDOW_HEIGHT = 300;
const MESSAGE_HEIGHT = 400;

/**
 * Gives the message list a layout, which jsdom does not have: every message
 * is taller than the window.
 */
function addLayout({ window, document }) {
  const chat = document.querySelector('.assistant-chat');
  const messages = () => Array.from(chat.querySelectorAll('.chat-message'));
  let top = 0;
  Object.defineProperties(chat, {
    clientHeight: { get: () => WINDOW_HEIGHT },
    scrollHeight: { get: () => messages().length * MESSAGE_HEIGHT },
    scrollTop: {
      get: () => top,
      set: (value) => { top = Math.max(0, Math.min(value, chat.scrollHeight - WINDOW_HEIGHT)); },
    },
  });
  chat.getBoundingClientRect = () => ({ top: 0 });
  Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { get: () => MESSAGE_HEIGHT });
  window.HTMLElement.prototype.getBoundingClientRect = function () {
    return { top: messages().indexOf(this) * MESSAGE_HEIGHT - chat.scrollTop };
  };
  return {
    chat,
    jump: document.querySelector('.chat-jump-btn'),
    topOf: (message) => message.getBoundingClientRect().top,
    frame: () => new Promise((resolve) => { window.requestAnimationFrame(() => window.requestAnimationFrame(resolve)); }),
    scrollTo: (value) => { chat.scrollTop = value; chat.dispatchEvent(new window.Event('scroll')); },
  };
}

const REPLIES = [
  { type: 'faq', message: 'First answer', results: [] },
  { type: 'faq', message: 'Second answer', results: [] },
];

test('the answer to a second question is in view after a tall first answer', async () => {
  const widget = await loadWidget(REPLIES);
  const layout = addLayout(widget);

  const first = await widget.send('how do I get my deposit back');
  await layout.frame();
  assert.equal(layout.topOf(first), 0, 'a tall answer is shown from its top');

  const second = await widget.send('the second one');
  await layout.frame();
  assert.equal(layout.topOf(second), 0, 'the new answer is shown from its top');
  assert.equal(layout.jump.hidden, true, 'nothing new is out of view');
});

test('a visitor who scrolls up while waiting is not pulled down', async () => {
  const widget = await loadWidget(REPLIES);
  const layout = addLayout(widget);
  await widget.send('how do I get my deposit back');
  await layout.frame();

  // Hold the second answer back until the visitor has scrolled.
  const fetch = widget.window.fetch;
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  widget.window.fetch = (...args) => held.then(() => fetch(...args));

  const answer = widget.send('the second one');
  await layout.frame();
  layout.scrollTo(0);
  release();
  await answer;
  await layout.frame();

  assert.equal(layout.chat.scrollTop, 0, 'the visitor stays where they scrolled to');
  assert.equal(layout.jump.hidden, false, 'the button offers the new answer');
});
