const { test, expect } = require('@playwright/test');
const { ROUTES, runAxe, formatViolations, gotoRoute } = require('./helpers/a11y-utils');

/**
 * Aila's pop-up chat, opened and in use.
 *
 * axe.spec.js scans pages as they load, with the chat closed. These tests
 * open it. The assistant's answers are canned here, so the result depends on
 * the theme and the widget only.
 */

const CHAT = '#ilas-assistant-widget-container';

const REPLIES = {
  faq: {
    type: 'faq',
    message: 'I found some FAQs that might help.',
    results: [
      { question: 'How long do I have to answer?', answer: 'Read the papers you were given for the date.', url: '/faq#a', score: 60 },
      { question: 'Can my landlord lock me out?', answer: 'A landlord has to go to court first.', url: '/faq#b', score: 30 },
    ],
    buttons: [],
  },
  guides: {
    type: 'resources',
    message: 'Here are some resources.',
    results: [
      { title: 'Eviction guide', description: 'What to do when you get a notice.', url: '/guide', type: 'guide', score: 60 },
      { title: 'Answer form', description: 'The court form.', url: '/form', type: 'form', score: 20 },
    ],
    buttons: [{ kind: 'link', label: 'Apply for Help', url: '/apply-for-help', type: 'apply' }],
  },
  danger: {
    type: 'escalation',
    escalation_type: 'dv_emergency',
    message: 'If you are in danger, call 911.',
    buttons: [{ kind: 'link', label: 'Call 911', url: 'tel:911', type: 'phone' }],
  },
};

async function openChat(page) {
  await page.route('**/assistant/api/session/bootstrap', (route) => route.fulfill({ contentType: 'text/plain', body: 'token' }));
  await page.route('**/assistant/api/track', (route) => route.fulfill({ json: {} }));
  await page.route('**/assistant/api/message', (route) => {
    const { message } = route.request().postDataJSON();
    return route.fulfill({ json: REPLIES[message] });
  });
  await gotoRoute(page, ROUTES.home);
  await page.locator('#assistant-toggle').click();
  await expect(page.locator('#assistant-panel')).toBeVisible();
}

async function ask(page, message) {
  const replies = page.locator(`${CHAT} .chat-message--assistant:not(.chat-message--typing)`);
  const before = await replies.count();
  await page.getByLabel('Type your question', { exact: true }).fill(message);
  await page.keyboard.press('Enter');
  await expect(replies).toHaveCount(before + 1);
}

/**
 * Which of the controls a visitor could click right now, without scrolling.
 */
function inView(page, selectors) {
  return page.evaluate((list) => list.filter((selector) => {
    const element = document.querySelector(selector);
    const box = element.getBoundingClientRect();
    return [0.1, 0.5, 0.9].every((part) => {
      const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height * part);
      return hit && element.contains(hit);
    });
  }), selectors);
}

test('axe scan: open chat with replies', async ({ page }, testInfo) => {
  await openChat(page);
  for (const message of Object.keys(REPLIES)) {
    await ask(page, message);
  }

  const { results, blocking } = await runAxe(page, { include: CHAT });
  await testInfo.attach('axe-open-chat.json', {
    body: JSON.stringify(results.violations, null, 2),
    contentType: 'application/json',
  });
  expect(blocking, formatViolations(blocking)).toEqual([]);
});

// The chat used to be cut off at these sizes, its header, question box and
// replies out of reach.
for (const { name, width, height } of [
  { name: 'a phone held sideways', width: 667, height: 375 },
  { name: 'a small phone', width: 375, height: 553 },
  { name: 'a desktop browser at 400% zoom', width: 320, height: 256 },
]) {
  test(`open chat is usable on ${name}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await openChat(page);
    await ask(page, 'faq');

    const controls = ['.assistant-exit-btn', '.panel-close-btn', `${CHAT} .assistant-input`, `${CHAT} .assistant-send-btn`];
    expect(await inView(page, controls)).toEqual(controls);

    // The rest may need scrolling, and can be reached by it.
    await page.locator('.assistant-clear-btn').click();
    await expect(page.locator(`${CHAT} .chat-message`)).toHaveCount(1);

    await page.locator('.panel-close-btn').click();
    await expect(page.locator('#assistant-toggle')).toBeFocused();
  });
}

for (const { name, selector } of [
  { name: 'the chat', selector: '.assistant-exit-btn' },
  { name: 'the site header', selector: '.utility-exit' },
]) {
  test(`exit link in ${name} leaves nothing of the chat behind`, async ({ page }) => {
    await page.route('https://www.google.com/**', (route) => route.fulfill({ contentType: 'text/html', body: 'Another site' }));
    await openChat(page);
    await ask(page, 'danger');
    const pagesBefore = await page.evaluate(() => window.history.length);

    await page.locator(selector).click();
    await page.waitForURL('https://www.google.com/');
    expect(await page.evaluate(() => window.history.length), 'the page is replaced, not added to').toBe(pagesBefore);

    await gotoRoute(page, ROUTES.home);
    await expect(page.locator('#assistant-panel')).toBeHidden();
    await expect(page.locator(`${CHAT} .chat-message`)).toHaveCount(1);
  });
}
