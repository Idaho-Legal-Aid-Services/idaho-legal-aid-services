const base = require('@playwright/test');

/**
 * The `test` every journey spec uses: Playwright's, plus pacing and a wake-up.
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

/**
 * How long a sleeping site may take to answer its first request.
 *
 * Pantheon puts an idle dev site to sleep, and the first request that reaches
 * PHP then takes about 12 seconds (dev's access log, 2026-12-25 to
 * 2027-01-01). When the home page came from Pantheon's cache, that request was
 * the chat's session token, and the first test ran out of its 10 seconds
 * before "help" was sent: five of eight daily runs. So the site is woken once
 * before the first test, and the tests keep their own limits.
 */
const WAKE_TIMEOUT_MS = 60000;
const WAKE_PATH = '/assistant/api/session/bootstrap';

function isChatMessage(request) {
  return request.method() === 'POST' && /\/assistant\/api\/message$/.test(new URL(request.url()).pathname);
}

const test = base.test.extend({
  siteAwake: [async ({ playwright }, use, workerInfo) => {
    const { baseURL, ignoreHTTPSErrors } = workerInfo.project.use;
    const api = await playwright.request.newContext({ baseURL, ignoreHTTPSErrors });
    try {
      const startedAt = Date.now();
      const response = await api.get(WAKE_PATH, { timeout: WAKE_TIMEOUT_MS });
      if (!response.ok()) {
        throw new Error(`The site is not ready for the journeys: ${WAKE_PATH} answered ${response.status()}.`);
      }
      console.log(`[journeys] the site answered its first request in ${((Date.now() - startedAt) / 1000).toFixed(1)}s`);
    } finally {
      await api.dispose();
    }

    await use();
  }, { scope: 'worker', auto: true, timeout: WAKE_TIMEOUT_MS + 5000 }],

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
