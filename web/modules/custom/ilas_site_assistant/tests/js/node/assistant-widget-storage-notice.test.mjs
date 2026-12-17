/**
 * @file
 * The storage notice is the first thing in every conversation.
 *
 * Its wording comes from the server (StorageNotice.php, pinned there). These
 * tests cover where the widget puts it and that it is written as text.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget } from './_widget-harness.mjs';

const NOTICE = {
  text: "Please do not type personal details. What you type and Aila's replies are stored for 30 days after your last message.",
  privacyLabel: 'Read our privacy policy:',
  privacyPath: '/privacy-policy',
};

function noticeIn(document) {
  return document.querySelectorAll('.assistant-chat .assistant-storage-notice');
}

test('a new conversation starts with the notice, above the welcome message', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  const chat = document.querySelector('.assistant-chat');

  assert.equal(noticeIn(document).length, 1);
  const notice = chat.firstElementChild;
  assert.ok(notice.classList.contains('assistant-storage-notice'), 'the notice is the first thing in the chat');
  assert.equal(notice.getAttribute('role'), 'note');
  assert.ok(notice.nextElementSibling.classList.contains('chat-message--assistant'), 'the welcome message follows it');
  assert.equal(
    notice.textContent.replace(/\s+/g, ' ').trim(),
    NOTICE.text + ' Read our privacy policy: https://idaholegalaid.org/privacy-policy',
  );

  const link = notice.querySelector('a');
  assert.equal(link.getAttribute('href'), '/privacy-policy');
  assert.equal(link.textContent, 'https://idaholegalaid.org/privacy-policy');
});

test('the notice is not counted as one of the assistant\'s messages', async () => {
  const { document } = await loadWidget([], { settings: { storageNotice: NOTICE } });
  assert.equal(document.querySelectorAll('.chat-message--assistant').length, 1, 'only the welcome message');
  assert.equal(document.querySelectorAll('.assistant-storage-notice.chat-message').length, 0);
});

test('the notice is written as text, never as markup', async () => {
  const { document } = await loadWidget([], {
    settings: { storageNotice: { text: 'Stored <img src=x onerror=alert(1)> for 30 days.', privacyLabel: '<b>Read</b>', privacyPath: '/privacy-policy' } },
  });
  const notice = noticeIn(document)[0];
  assert.equal(notice.querySelectorAll('img, b').length, 0);
  assert.ok(notice.textContent.includes('<img src=x onerror=alert(1)>'));
});

test('only a path on this site becomes the link', async () => {
  for (const privacyPath of ['https://example.org/privacy', '//example.org/privacy', 'javascript:alert(1)', '/privacy-policy?next=//example.org', '']) {
    const { document } = await loadWidget([], { settings: { storageNotice: { ...NOTICE, privacyPath } } });
    const notice = noticeIn(document)[0];
    assert.ok(notice, `the notice text is still shown for ${JSON.stringify(privacyPath)}`);
    assert.equal(notice.querySelectorAll('a').length, 0, `no link for ${JSON.stringify(privacyPath)}`);
  }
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
