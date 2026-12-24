/**
 * @file
 * assistant-widget.js: links that leave the site, and proof for feedback.
 */

import test from 'node:test';
import assert from 'node:assert/strict';

import { loadWidget, replyFor } from './_widget-harness.mjs';

const FAQ_REPLY = {
  type: 'faq',
  message: 'I found some information that might help:',
  results: [{ id: 'faq_1', question: 'Custody basics', answer: 'A parenting plan.', url: '/resources/custody', score: 60 }],
};

test('another site written as a relative path is not linked', async () => {
  const urls = ['//evil.example/x', '/\\evil.example/x', '/\t/evil.example/x', '/\n/evil.example/x'];
  const reply = await replyFor({
    ...FAQ_REPLY,
    guides: [...urls, '/es/resources/custody?x=1#forms'].map((url, i) => ({ label: `Guide ${i}`, url })),
  });

  const hrefs = [...reply.querySelectorAll('.assistant-guides a')].map((link) => link.getAttribute('href'));
  assert.deepEqual(hrefs, ['#', '#', '#', '#', '/es/resources/custody?x=1#forms']);
});

/**
 * Gives feedback on a reply and returns the tracking requests made.
 *
 * @param {Array<number>} statuses
 *   What the server answers to feedback, in order.
 */
async function feedbackRequests(statuses) {
  const widget = await loadWidget([FAQ_REPLY]);
  const reply = await widget.send('a question');
  const tracked = [];
  const original = widget.window.fetch;
  widget.window.fetch = (url, init) => {
    if (url === '/assistant/api/session/bootstrap') {
      return Promise.resolve({ ok: true, status: 200, headers: { get: () => null }, text: () => Promise.resolve('fresh-token') });
    }
    if (url !== '/assistant/api/track') {
      return original(url, init);
    }
    const event = JSON.parse(init.body);
    if (!event.event_type.startsWith('feedback_')) {
      return original(url, init);
    }
    tracked.push(new Map(Object.entries(init.headers || {})).get('X-CSRF-Token'));
    const status = statuses[Math.min(tracked.length, statuses.length) - 1];
    const body = status === 200 ? { ok: true } : { error: 'Forbidden', error_code: 'track_feedback_csrf_required' };
    return Promise.resolve({
      ok: status === 200,
      status,
      headers: { get: () => null },
      json: () => Promise.resolve(body),
      text: () => Promise.resolve(JSON.stringify(body)),
    });
  };
  reply.querySelector('.feedback-btn--helpful').click();
  await new Promise((resolve) => setTimeout(resolve, 100));
  return tracked;
}

test('feedback sends the session token', async () => {
  assert.deepEqual(await feedbackRequests([200]), ['token']);
});

test('feedback refused for an old token is sent once more with a new one', async () => {
  assert.deepEqual(await feedbackRequests([403, 403]), ['token', 'fresh-token']);
});
