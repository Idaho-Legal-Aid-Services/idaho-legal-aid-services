import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const here = dirname(fileURLToPath(import.meta.url));
const themeRoot = resolve(here, '../../..');
const repoRoot = resolve(themeRoot, '../../../..');
const source = readFileSync(resolve(themeRoot, 'js/phone-click-tracking.js'), 'utf8');

const TEL_SELECTOR = 'a[href^="tel:"]';
const ASSISTANT_SELECTOR = '#ilas-assistant-widget-container, #ilas-assistant-page';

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
 * A stub <a> whose closest() answers only the two selectors the script may use.
 *
 * @param {string} href
 *   The link target.
 * @param {object} [options]
 *   insideAssistant: the link sits inside one of the assistant's roots.
 */
function link(href, { insideAssistant = false } = {}) {
  const el = {
    getAttribute: (name) => (name === 'href' ? href : null),
    closest: (selector) => {
      if (selector === TEL_SELECTOR) {
        return href.startsWith('tel:') ? el : null;
      }
      if (selector === ASSISTANT_SELECTOR) {
        return insideAssistant ? { id: 'assistant-root' } : null;
      }
      assert.fail(`unexpected selector: ${selector}`);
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
  click(childOf(link('tel:208-345-0106')));
  assert.deepEqual(sent(), [['event', 'phone_click', { link_url: 'tel:208-345-0106' }]]);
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

test('crisis and emergency numbers are never reported, in any format', () => {
  const { sent, click } = load();
  [
    'tel:988',
    'tel:911',
    'tel:1-800-799-7233',
    'tel:18007997233',
    'tel:+18007997233',
    'tel:800-799-7233',
    'tel:(800) 799-7233',
    'tel:1-855-552-5437',
    'tel:+18555525437',
    'tel:8555525437',
  ].forEach((href) => {
    click(link(href));
    click(childOf(link(href)));
  });
  assert.deepEqual(sent(), []);
});

test('numbers that only resemble a crisis number are still reported', () => {
  const { sent, click } = load();
  // 911 and 988 as part of a longer number; a different toll-free number.
  click(link('tel:208-911-0000'));
  click(link('tel:1-800-799-7234'));
  click(link('tel:9880'));
  assert.equal(sent().length, 3);
});

test('no tel: link inside the assistant is reported, whatever the number', () => {
  const { sent, click } = load();
  click(link('tel:+12087467541', { insideAssistant: true }));
  click(childOf(link('tel:208-345-0106', { insideAssistant: true })));
  click(link('tel:988', { insideAssistant: true }));
  assert.deepEqual(sent(), []);
});

test('the crisis list covers every tel: link in the assistant safety templates', () => {
  // The script's list is a copy; this fails when a template gains a number
  // the script does not know.
  const templates = readFileSync(
    resolve(repoRoot, 'web/modules/custom/ilas_site_assistant/src/Service/SafetyResponseTemplates.php'),
    'utf8',
  );
  const hrefs = [...new Set(templates.match(/tel:[0-9+\-(). ]+/g) || [])];
  assert.ok(hrefs.length >= 4, `expected the templates to carry tel: links, found ${hrefs.length}`);

  const { sent, click } = load();
  hrefs.forEach((href) => click(link(href)));
  assert.deepEqual(sent(), [], `reported: ${JSON.stringify(sent())}`);
});

test('the assistant roots named in the script exist in the assistant module', () => {
  const moduleRoot = resolve(repoRoot, 'web/modules/custom/ilas_site_assistant');
  const widget = readFileSync(resolve(moduleRoot, 'js/assistant-widget.js'), 'utf8');
  const page = readFileSync(resolve(moduleRoot, 'templates/assistant-page.html.twig'), 'utf8');
  assert.ok(source.includes(`'${ASSISTANT_SELECTOR}'`));
  assert.ok(widget.includes("container.id = 'ilas-assistant-widget-container'"));
  assert.ok(page.includes('id="ilas-assistant-page"'));
});

test('custom-scripts library ships the file on every page', () => {
  const libraries = readFileSync(resolve(themeRoot, 'b5subtheme.libraries.yml'), 'utf8');
  const info = readFileSync(resolve(themeRoot, 'b5subtheme.info.yml'), 'utf8');
  const block = libraries.split(/^(?=\S)/m).find((b) => b.startsWith('custom-scripts:'));
  assert.ok(block && block.includes('js/phone-click-tracking.js'));
  assert.ok(info.includes('- b5subtheme/custom-scripts'));
});
