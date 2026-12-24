/**
 * @file
 * js/premium-application.js: saving an application draft again updates it.
 *
 * The server updates a draft only for whoever holds its resume token. The form
 * has to keep the token it is given and send it with the next save; otherwise
 * every save would leave another draft behind and send another link.
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const read = (path) => readFileSync(resolve(here, path), 'utf8');
const script = read('../../../js/premium-application.js');
const jquery = read('../../../../../../core/assets/vendor/jquery/jquery.min.js');
const wizard = script.match(/WIZARD: '([^']+)'/)[1];

/**
 * Opens the form and answers its requests.
 *
 * @param {string} query
 *   The query string of the page.
 *
 * @return {object}
 *   A save() function and the bodies of the save requests made.
 */
function openForm(query = '') {
  const attributes = wizard.startsWith('#') ? `id="${wizard.slice(1)}"` : `class="${wizard.replace(/^\w*\./, '')}"`;
  const { window } = new JSDOM(
    `<!doctype html><body><div class="premium-application-page"><article>
      <form ${attributes}><input name="full_name" value="Pat Example"></form></article>
      <section class="save-resume-section"><div class="save-resume-form">
        <input id="save-resume-email"><button type="button" class="btn-send-resume-link">Send Link</button>
        <div class="save-resume-status"></div></div></section></div></body>`,
    { url: `https://idaholegalaid.org/eapplication${query}`, runScripts: 'outside-only' },
  );
  window.eval(jquery);
  window.Drupal = { behaviors: {}, t: (text) => text };
  window.drupalSettings = {};
  window.once = (id, selector, context) => Array.from(context.querySelectorAll(selector));
  window.scrollTo = () => {};
  const saves = [];
  window.jQuery.ajax = (request) => {
    if (request.url.endsWith('/token')) {
      request.success({ token: 'form-token', nonce: 'nonce' });
    }
    else if (request.url.endsWith('/draft/save')) {
      saves.push(JSON.parse(request.data));
      request.success({ success: true, message: 'Saved.', resume_token: 'b'.repeat(64) });
      request.complete();
    }
    else if (request.url.includes('/draft/')) {
      request.success({ success: true, form_data: { full_name: 'Pat Example' }, saved_at: 'today' });
    }
    return window.jQuery.Deferred().resolve({ jobs: [] });
  };
  window.eval(script);
  window.Drupal.behaviors.premiumApplicationWizard.attach(window.document, {});
  return {
    saves,
    save(email = 'pat@example.test') {
      window.document.querySelector('#save-resume-email').value = email;
      window.document.querySelector('.btn-send-resume-link').click();
    },
  };
}

test('the first save has no token and the second sends the one it was given', () => {
  const form = openForm();

  form.save();
  form.save();

  assert.deepEqual(form.saves.map((body) => body.resume_token), ['', 'b'.repeat(64)]);
  assert.equal(form.saves[0].email, 'pat@example.test');
  assert.equal(form.saves[0].form_token, 'form-token');
});

test('a draft opened from its link is updated, not copied, by the next save', () => {
  const form = openForm(`?resume=${'a'.repeat(64)}`);

  form.save();

  assert.equal(form.saves[0].resume_token, 'a'.repeat(64));
});
