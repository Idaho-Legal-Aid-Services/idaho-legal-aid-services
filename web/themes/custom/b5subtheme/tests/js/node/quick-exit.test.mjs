import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const themeRoot = resolve(here, '../../..');
const repoRoot = resolve(themeRoot, '../../../..');
const source = readFileSync(resolve(themeRoot, 'js/quick-exit.js'), 'utf8');

/**
 * Runs the script against a stub page and records, in order, what it does.
 *
 * @param {object} [options]
 *   brokenListener: something on the page throws when it hears of the exit.
 *   blockedStorage: reading sessionStorage throws, as with blocked cookies.
 */
function load({ brokenListener = false, blockedStorage = false } = {}) {
  const steps = [];
  const onDocument = [];
  const onWindow = [];
  const style = {};

  const window = {
    addEventListener: (type, handler) => onWindow.push({ type, handler }),
    location: { replace: (url) => steps.push(`replace ${url}`) },
    // Not touched by the script; a call would show up as a step.
    localStorage: { clear: () => steps.push('clear localStorage') },
  };
  Object.defineProperty(window, 'sessionStorage', {
    get: () => {
      if (blockedStorage) {
        throw new Error('SecurityError');
      }
      return { clear: () => steps.push('clear sessionStorage') };
    },
  });
  const document = {
    documentElement: { style },
    addEventListener: (type, handler, options) => onDocument.push({ type, handler, options }),
    dispatchEvent: (event) => {
      steps.push(`event ${event.type}`);
      if (brokenListener) {
        throw new Error('broken listener');
      }
    },
  };
  function CustomEvent(type) {
    this.type = type;
  }
  vm.runInNewContext(source, { window, document, CustomEvent });

  const click = (target, init = {}) => {
    let prevented = false;
    const event = { ...init, target, preventDefault: () => { prevented = true; } };
    onDocument.filter((l) => l.type === 'click').forEach((l) => l.handler(event));
    return prevented;
  };
  const pageshow = (persisted) => onWindow
    .filter((l) => l.type === 'pageshow')
    .forEach((l) => l.handler({ persisted }));

  return { steps, style, onDocument, click, pageshow };
}

function inside(isExitLink) {
  return {
    closest: (selector) => {
      assert.equal(selector, '[data-quick-exit]');
      return isExitLink ? {} : null;
    },
  };
}

const ALL_STEPS = ['event ilas:quick-exit', 'clear sessionStorage', 'replace https://www.google.com/'];

test('an exit link tells the page, empties the tab\'s storage and replaces the page', () => {
  const page = load();
  assert.equal(page.click(inside(true)), true, 'the link itself is not followed');
  assert.deepEqual(page.steps, ALL_STEPS);
  assert.equal(page.style.visibility, 'hidden', 'the page is blank while the next one loads');
});

test('a click that would open a new tab leaves this page too', () => {
  const page = load();
  assert.equal(page.click(inside(true), { ctrlKey: true }), true);
  assert.deepEqual(page.steps, ALL_STEPS);
});

test('the listener runs in the capture phase, before anything can stop the click', () => {
  const { onDocument } = load();
  assert.equal(onDocument.length, 1);
  assert.equal(onDocument[0].options, true);
});

test('any other click is left alone', () => {
  const page = load();
  assert.equal(page.click(inside(false)), false);
  assert.equal(page.click({}), false, 'a target without closest(), such as the document');
  assert.deepEqual(page.steps, []);
  assert.equal(page.style.visibility, undefined);
});

test('nothing that fails on the way keeps the visitor on the page', () => {
  const broken = load({ brokenListener: true });
  broken.click(inside(true));
  assert.deepEqual(broken.steps, ALL_STEPS);

  const blocked = load({ blockedStorage: true });
  blocked.click(inside(true));
  assert.deepEqual(blocked.steps, ['event ilas:quick-exit', 'replace https://www.google.com/']);
});

test('a page the browser brings back from memory is visible again', () => {
  const page = load();
  page.click(inside(true));
  page.pageshow(false);
  assert.equal(page.style.visibility, 'hidden');
  page.pageshow(true);
  assert.equal(page.style.visibility, '');
});

test('the script is loaded on every page, and the header and the chat have an exit link', () => {
  const libraries = readFileSync(resolve(themeRoot, 'b5subtheme.libraries.yml'), 'utf8');
  const globalScripts = libraries.split(/\n(?=\S)/).find((block) => block.startsWith('custom-scripts:'));
  assert.match(globalScripts, /js\/quick-exit\.js/);
  assert.match(readFileSync(resolve(themeRoot, 'b5subtheme.info.yml'), 'utf8'), /- b5subtheme\/custom-scripts/);

  // Each link works without JavaScript, and goes where the script goes.
  const header = readFileSync(resolve(themeRoot, 'templates/page/page.html.twig'), 'utf8');
  assert.match(header, /<a href="https:\/\/www\.google\.com\/"[^>]*\bdata-quick-exit\b/);
  const widget = readFileSync(resolve(repoRoot, 'web/modules/custom/ilas_site_assistant/js/assistant-widget.js'), 'utf8');
  assert.match(widget, /EXIT_URL = 'https:\/\/www\.google\.com\/'/);
  assert.match(widget, /\bdata-quick-exit\b/);
});
