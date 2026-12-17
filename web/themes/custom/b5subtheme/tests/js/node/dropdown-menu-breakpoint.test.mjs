/**
 * @file
 * js/dropdown-menu.js: the listener that closes open menus when the viewport
 * crosses the desktop breakpoint.
 *
 * Safari before 14 gives a media query list only the older addListener().
 * Calling addEventListener() there threw a TypeError inside the Drupal
 * behavior (Sentry PHP-CW).
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(here, '../../../js/dropdown-menu.js'), 'utf8');

/**
 * Loads the script and attaches the behavior with a given media query list.
 *
 * @param {object} mediaQueryList
 *   What window.matchMedia() returns.
 *
 * @return {object}
 *   The jsdom window.
 */
function attachWith(mediaQueryList) {
  const dom = new JSDOM(
    '<!doctype html><html><body><nav class="centered-logo-navbar">'
      + '<div class="dropdown show"><a class="dropdown-toggle" aria-expanded="true" href="#">Topics</a></div>'
      + '</nav></body></html>',
    { url: 'https://idaholegalaid.org/', runScripts: 'outside-only' },
  );
  const { window } = dom;
  const seen = new Set();

  window.Drupal = { behaviors: {} };
  // Core's once(): hand each element to a given id a single time.
  window.once = (id, selector, context) => Array.from((context || window.document).querySelectorAll(selector))
    .filter((el) => {
      const key = `${id}:${selector}`;
      if (seen.has(key)) {
        return false;
      }
      seen.add(key);
      return true;
    });
  window.matchMedia = (query) => {
    assert.equal(query, '(min-width: 1200px)');
    return mediaQueryList;
  };

  window.eval(source);
  window.Drupal.behaviors.dropdownMenu.attach(window.document, {});

  return window;
}

function openToggles(window) {
  return window.document.querySelectorAll('.dropdown-toggle[aria-expanded="true"]').length;
}

test('listens with addEventListener where the browser has it', () => {
  const registered = [];
  const window = attachWith({
    addEventListener: (type, handler) => registered.push({ type, handler }),
    addListener: () => assert.fail('the older method must not be used when the current one exists'),
  });

  assert.equal(registered.length, 1);
  assert.equal(registered[0].type, 'change');

  assert.equal(openToggles(window), 1);
  registered[0].handler();
  assert.equal(openToggles(window), 0, 'crossing the breakpoint closes the open menu');
});

test('falls back to addListener on Safari before 14', () => {
  const registered = [];
  // No addEventListener at all, as on Safari 13.
  const window = attachWith({
    addListener: (handler) => registered.push(handler),
  });

  assert.equal(registered.length, 1, 'the breakpoint listener is registered through addListener');

  assert.equal(openToggles(window), 1);
  registered[0]();
  assert.equal(openToggles(window), 0, 'crossing the breakpoint closes the open menu');
});

test('attaches without error when the browser offers neither method', () => {
  assert.doesNotThrow(() => attachWith({}));
});
