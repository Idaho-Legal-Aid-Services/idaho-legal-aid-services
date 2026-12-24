/**
 * @file
 * assistant-widget.js: paragraphs in a reply, and the pages under a topic.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { replyFor } from './_widget-harness.mjs';

test('paragraphs and line breaks of a reply are kept', async () => {
  const reply = await replyFor({
    type: 'office_location',
    message: 'Here are the details for the Boise office:\n\nAddress: 1447 S. Tyrell Lane\nPhone: 208-746-7541',
  });
  const paragraphs = [...reply.querySelectorAll('.message-content > p, p')];

  assert.equal(paragraphs[0].textContent, 'Here are the details for the Boise office:');
  assert.equal(paragraphs[1].querySelectorAll('br').length, 1);
  assert.equal(paragraphs[1].textContent, 'Address: 1447 S. Tyrell LanePhone: 208-746-7541');
});

test('text of a reply is never read as markup', async () => {
  const reply = await replyFor({ type: 'text', message: 'One\n\n<img src=x onerror=alert(1)>' });

  assert.equal(reply.querySelector('img'), null);
  assert.match(reply.textContent, /<img src=x/);
});

test('a topic lists its pages under the answer', async () => {
  const reply = await replyFor({
    type: 'topic',
    message: 'Information about divorce in Idaho.',
    results: [{ question: 'Only cited', url: '/faq#cited' }],
    topic_pages: [{ title: 'Divorce Forms', url: '/divorce/forms', description: 'Court forms.' }],
    buttons: [],
  });
  const links = [...reply.querySelectorAll('.resource-results a')];

  assert.deepEqual(links.map((link) => link.getAttribute('href')), ['/divorce/forms']);
  assert.match(reply.textContent, /Pages about this:/);
  assert.doesNotMatch(reply.textContent, /Best match|Only cited/);
});

test('a topic without pages shows no empty list', async () => {
  const reply = await replyFor({ type: 'topic', message: 'Information about divorce in Idaho.', topic_pages: [], buttons: [] });

  assert.equal(reply.querySelector('.resource-results'), null);
  assert.doesNotMatch(reply.textContent, /Pages about this/);
});
