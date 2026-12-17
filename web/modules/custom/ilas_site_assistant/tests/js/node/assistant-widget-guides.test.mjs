/**
 * @file
 * assistant-widget.js: the PDFs offered next to an answer.
 *
 * The server decides which PDFs are offered and writes their labels
 * (PdfGuideFinder.php). These tests cover what the widget does with them:
 * a block of its own under the answer, the label as text, the link to the
 * page of the PDF, and nothing at all when there is nothing to offer.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { replyFor } from './_widget-harness.mjs';

const FAQ_REPLY = {
  type: 'faq',
  message: 'I found some information that might help:',
  results: [
    { id: 'faq_1', question: 'Custody basics', answer: 'A parenting plan says where the child lives.', url: '/resources/custody#custody-basics', score: 60 },
  ],
};

const GUIDES = [
  { title: 'Custody basics guide', label: 'Custody basics guide (PDF, page 4, 2021)', url: '/sites/default/files/2025-12/custody-basics-guide.pdf#page=4', format: 'PDF', page: 4, year: 2021, language: 'en' },
  { title: 'Custody court process', label: 'Custody court process (PDF, page 2, 2022)', url: '/sites/default/files/2025-12/custody-court-process.pdf#page=2', format: 'PDF', page: 2, year: 2022, language: 'en' },
];

test('offered PDFs are a block of their own under the answer', async () => {
  const reply = await replyFor({ ...FAQ_REPLY, guides: GUIDES, guides_label: 'Also in these guides:' });

  const block = reply.querySelector('.assistant-guides');
  assert.ok(block, 'the guides block is drawn');
  assert.equal(block.querySelector('.assistant-sources__label').textContent, 'Also in these guides:');
  const links = [...block.querySelectorAll('a')];
  assert.deepEqual(links.map((link) => link.textContent), GUIDES.map((guide) => guide.label));
  assert.deepEqual(links.map((link) => link.getAttribute('href')), GUIDES.map((guide) => guide.url));

  // The page-text results are still there, and the PDFs are not among them.
  const results = reply.querySelector('.faq-results');
  assert.ok(results);
  assert.equal(results.querySelectorAll('a[href*=".pdf"]').length, 0);
  assert.ok(results.compareDocumentPosition(block) & 4, 'the guides come after the results');
});

test('a reply without PDFs has no guides block', async () => {
  for (const extra of [{}, { guides: [] }, { guides: null }, { guides: 'x' }]) {
    const reply = await replyFor({ ...FAQ_REPLY, ...extra });
    assert.equal(reply.querySelector('.assistant-guides'), null);
  }
});

test('a guide label is written as text and an unsafe link is not followed', async () => {
  const reply = await replyFor({
    ...FAQ_REPLY,
    guides: [
      { label: '<img src=x onerror=alert(1)> guide (PDF, page 1)', url: '/sites/default/files/a.pdf#page=1' },
      { label: 'Bad link (PDF, page 1)', url: 'javascript:alert(1)' },
      { label: '', url: '/sites/default/files/no-label.pdf' },
      { label: 'No link (PDF)' },
    ],
    guides_label: 'Also in these guides:',
  });

  const block = reply.querySelector('.assistant-guides');
  assert.equal(block.querySelector('img'), null);
  const links = [...block.querySelectorAll('a')];
  assert.equal(links.length, 2, 'entries without a label or a link are left out');
  assert.equal(links[0].textContent, '<img src=x onerror=alert(1)> guide (PDF, page 1)');
  assert.ok(!/^javascript:/i.test(links[1].getAttribute('href')));
});

test('the block has a label even when the server sends none', async () => {
  const reply = await replyFor({ ...FAQ_REPLY, guides: GUIDES.slice(0, 1) });

  assert.equal(reply.querySelector('.assistant-guides .assistant-sources__label').textContent, 'Also in these guides:');
});

test('a search that found nothing can still offer a guide', async () => {
  const reply = await replyFor({
    type: 'faq',
    message: "I couldn't find an answer to that on our site.",
    results: [],
    guides: GUIDES.slice(0, 1),
    guides_label: 'This guide may cover it:',
  });

  const block = reply.querySelector('.assistant-guides');
  assert.equal(block.querySelector('.assistant-sources__label').textContent, 'This guide may cover it:');
  assert.equal(block.querySelectorAll('a').length, 1);
});
