/**
 * @file
 * The storage notice is the first thing in every conversation.
 *
 * Its wording comes from the server (StorageNotice.php, pinned there). These
 * tests cover where the widget puts it, that it is written as text, and that
 * the pop-up shows the sentence about personal details first and opens the
 * rest on request (the site lead's decision of 16 December 2026).
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget } from './_widget-harness.mjs';

const NOTICE = {
  lead: 'Please do not type personal details such as your name, address, phone number or case number.',
  more: "What you type and Aila's replies are stored for 30 days after your last message.",
  controls: 'The Exit and Clear chat buttons remove the chat from this browser tab.',
  moreLabel: 'What is stored?',
  privacyLabel: 'Read our privacy policy:',
  privacyPath: '/privacy-policy',
};

function noticeIn(document) {
  return document.querySelectorAll('.assistant-chat .assistant-storage-notice');
}

function flat(text) {
  return text.replace(/\s+/g, ' ').trim();
}

function click(window, element) {
  element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
}

test('a new conversation starts with the notice, above the welcome message', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  const chat = document.querySelector('.assistant-chat');

  assert.equal(noticeIn(document).length, 1);
  const notice = chat.firstElementChild;
  assert.ok(notice.classList.contains('assistant-storage-notice'), 'the notice is the first thing in the chat');
  assert.equal(notice.getAttribute('role'), 'note');
  assert.ok(notice.nextElementSibling.classList.contains('chat-message--assistant'), 'the welcome message follows it');
});

test('the pop-up shows the sentence about personal details and keeps the rest closed', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  const notice = noticeIn(document)[0];
  const toggle = notice.querySelector('button.assistant-storage-notice__toggle');
  const rest = notice.querySelector('.assistant-storage-notice__more');

  assert.ok(flat(notice.textContent).startsWith(NOTICE.lead));
  assert.equal(toggle.textContent, 'What is stored?');
  assert.equal(toggle.getAttribute('type'), 'button');
  assert.equal(toggle.getAttribute('aria-expanded'), 'false');
  assert.equal(toggle.getAttribute('aria-controls'), rest.id);
  assert.equal(rest.hidden, true, 'the storage sentences are closed until asked for');
});

test('"What is stored?" opens the rest in place, and closes it again', async () => {
  const { window, document, sent } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  const notice = noticeIn(document)[0];
  const toggle = notice.querySelector('button.assistant-storage-notice__toggle');
  const rest = notice.querySelector('.assistant-storage-notice__more');
  const before = sent.length;

  click(window, toggle);
  assert.equal(rest.hidden, false);
  assert.equal(toggle.getAttribute('aria-expanded'), 'true');
  assert.equal(flat(rest.textContent), NOTICE.more + ' ' + NOTICE.controls + ' Read our privacy policy: https://idaholegalaid.org/privacy-policy');
  const link = rest.querySelector('a');
  assert.equal(link.getAttribute('href'), '/privacy-policy');
  assert.equal(link.textContent, 'https://idaholegalaid.org/privacy-policy');

  click(window, toggle);
  assert.equal(rest.hidden, true);
  assert.equal(toggle.getAttribute('aria-expanded'), 'false');

  assert.equal(sent.length, before, 'opening the notice is not a question to the assistant');
  assert.equal(document.querySelectorAll('.chat-message--user').length, 0);
});

test('the notice is not counted as one of the assistant\'s messages', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  assert.equal(document.querySelectorAll('.chat-message--assistant').length, 1, 'only the welcome message');
  assert.equal(document.querySelectorAll('.assistant-storage-notice.chat-message').length, 0);
});

test('the notice is written as text, never as markup', async () => {
  const { document } = await loadWidget([], {
    settings: {
      storageNotice: {
        lead: 'Do not type <img src=x onerror=alert(1)> details.',
        more: 'Stored <script>alert(2)</script> for 30 days.',
        moreLabel: '<b>What</b>',
        privacyLabel: '<i>Read</i>',
        privacyPath: '/privacy-policy',
      },
    },
  });
  const notice = noticeIn(document)[0];
  assert.equal(notice.querySelectorAll('img, b, i:not(.fas), script').length, 0);
  assert.ok(notice.textContent.includes('<img src=x onerror=alert(1)>'));
  assert.ok(notice.textContent.includes('<script>alert(2)</script>'));
});

test('only a path on this site becomes the link', async () => {
  for (const privacyPath of ['https://example.org/privacy', '//example.org/privacy', 'javascript:alert(1)', '/privacy-policy?next=//example.org', '']) {
    const { document } = await loadWidget([], { settings: { storageNotice: { ...NOTICE, privacyPath } } });
    const notice = noticeIn(document)[0];
    assert.ok(notice, `the notice is still shown for ${JSON.stringify(privacyPath)}`);
    assert.equal(notice.querySelectorAll('a').length, 0, `no link for ${JSON.stringify(privacyPath)}`);
  }
});

test('with nothing more to show there is no control to open it', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: { lead: NOTICE.lead, more: '', privacyPath: '' } } });
  const notice = noticeIn(document)[0];
  assert.equal(flat(notice.textContent), NOTICE.lead);
  assert.equal(notice.querySelectorAll('button').length, 0);
});

test('without a notice from the server nothing is added', async () => {
  const { document } = await loadWidget([]);
  assert.equal(noticeIn(document).length, 0);
  assert.equal(document.querySelectorAll('.chat-message--assistant').length, 1);
});

test('a restored conversation still has the notice above its first message', async () => {
  const reply = { type: 'navigation', message: 'Here is the page.', url: '/contact/offices', buttons: [] };
  const first = await loadWidget([reply], { settings: { storageNotice: NOTICE } });
  await first.send('where are your offices');
  const saved = first.window.sessionStorage.getItem('ilas_assistant_state');
  assert.ok(saved, 'the conversation was saved');

  const { document } = await loadWidget([reply], { settings: { storageNotice: NOTICE }, savedState: saved });
  const chat = document.querySelector('.assistant-chat');

  assert.equal(noticeIn(document).length, 1, 'shown once, not once more for every restored message');
  assert.ok(chat.firstElementChild.classList.contains('assistant-storage-notice'));
  assert.ok(chat.querySelectorAll('.chat-message').length >= 2, 'the earlier messages are back');
});
