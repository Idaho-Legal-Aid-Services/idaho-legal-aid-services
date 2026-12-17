const base = require('@playwright/test');

/**
 * The `test` every journey spec uses: Playwright's, plus pacing.
 *
 * The journeys click through the real assistant on a real site, and the site
 * allows 15 chat messages a minute from one address. A full run sends 15 in
 * about 45 seconds (measured 2026-12-16), exactly the allowance, so any other
 * request from the same address pushed a click over it. The widget's 429
 * showed here as a 10-second time-out waiting for the reply, and in Sentry
 * as "AILA browser error: quick_action (http_429)". Two of five nightly runs
 * failed that way.
 *
 * After each test this waits until the test has taken at least
 * MESSAGE_SPACING_MS for every chat message it sent, which holds a run to
 * 12 messages a minute. The wait has its own time limit so that it does not
 * count against the test's.
 */
const MESSAGE_SPACING_MS = Number(process.env.ASSISTANT_JOURNEY_MESSAGE_SPACING_MS ?? 5000);

function isChatMessage(request) {
  return request.method() === 'POST' && /\/assistant\/api\/message$/.test(new URL(request.url()).pathname);
}

const test = base.test.extend({
  messagePacing: [async ({ page }, use) => {
    const startedAt = Date.now();
    let sent = 0;
    page.on('request', (request) => {
      if (isChatMessage(request)) {
        sent += 1;
      }
    });

    await use();

    const owed = sent * MESSAGE_SPACING_MS - (Date.now() - startedAt);
    if (owed > 0) {
      await new Promise((resolve) => setTimeout(resolve, owed));
    }
  }, { auto: true, timeout: 120000 }],
});

module.exports = { test, expect: base.expect, MESSAGE_SPACING_MS };
