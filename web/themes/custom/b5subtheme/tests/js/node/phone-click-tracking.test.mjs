import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const themeRoot = resolve(here, '../../..');
const source = readFileSync(resolve(themeRoot, 'js/phone-click-tracking.js'), 'utf8');

/**
 * Runs the script against a stub document and returns a way to click things.
 */
function load({ withGtag = true } = {}) {
  const listeners = [];
  const calls = [];
  const window = {};
  if (withGtag) {
    window.gtag = (...args) => calls.push(args);
  }
  const document = {
    addEventListener: (type, handler, options) => listeners.push({ type, handler, options }),
  };
  vm.runInNewContext(source, { window, document });

  const click = (target) => {
    let prevented = false;
    const event = { target, preventDefault: () => { prevented = true; } };
    listeners.filter((l) => l.type === 'click').forEach((l) => l.handler(event));
    return prevented;
  };
  // Objects made inside the vm context have a foreign prototype; copy them
  // into this realm so deepEqual compares values only.
  const sent = () => JSON.parse(JSON.stringify(calls));
  return { listeners, sent, click, window };
}

/**
 * A stub <a> whose closest() only answers the selector the script must use.
 */
function link(href) {
  const el = {
    getAttribute: (name) => (name === 'href' ? href : null),
    closest: (selector) => {
      assert.equal(selector, 'a[href^="tel:"]');
      return href.startsWith('tel:') ? el : null;
    },
  };
  return el;
}

function childOf(parent) {
  return { closest: (selector) => parent.closest(selector) };
}

test('registers one capture-phase click listener', () => {
  const { listeners } = load();
  assert.equal(listeners.length, 1);
  assert.equal(listeners[0].type, 'click');
  assert.equal(listeners[0].options, true);
});

test('tel: link click sends phone_click with the link href', () => {
  const { sent, click } = load();
  const prevented = click(link('tel:+12087467541'));
  assert.deepEqual(sent(), [['event', 'phone_click', { link_url: 'tel:+12087467541' }]]);
  assert.equal(prevented, false);
});

test('click on an element inside a tel: link is reported', () => {
  const { sent, click } = load();
  click(childOf(link('tel:911')));
  assert.deepEqual(sent(), [['event', 'phone_click', { link_url: 'tel:911' }]]);
});

test('non-tel links send nothing', () => {
  const { sent, click } = load();
  click(link('https://example.com/apply'));
  click(link('mailto:someone@example.com'));
  assert.deepEqual(sent(), []);
});

test('targets without closest() are ignored', () => {
  const { sent, click } = load();
  click({});
  click(null);
  assert.deepEqual(sent(), []);
});

test('gtag is looked up at click time, and its absence is harmless', () => {
  const { click, window } = load({ withGtag: false });
  assert.doesNotThrow(() => click(link('tel:+12087467541')));

  // html.html.twig defines gtag after library JS has already run.
  const calls = [];
  window.gtag = (...args) => calls.push(args);
  click(link('tel:+12087467541'));
  assert.equal(calls.length, 1);
});

test('custom-scripts library ships the file on every page', () => {
  const libraries = readFileSync(resolve(themeRoot, 'b5subtheme.libraries.yml'), 'utf8');
  const info = readFileSync(resolve(themeRoot, 'b5subtheme.info.yml'), 'utf8');
  const block = libraries.split(/^(?=\S)/m).find((b) => b.startsWith('custom-scripts:'));
  assert.ok(block && block.includes('js/phone-click-tracking.js'));
  assert.ok(info.includes('- b5subtheme/custom-scripts'));
});
