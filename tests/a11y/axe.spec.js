const { test, expect } = require('@playwright/test');
const { ROUTES, runAxe, formatViolations, gotoRoute } = require('./helpers/a11y-utils');

/**
 * Broad axe-core scan against a small allowlist of representative routes.
 *
 * Gate policy (v1):
 *   - serious + critical impact violations FAIL the build
 *   - moderate + minor are reported in the test output but do not block
 *
 * Routes are configurable via A11Y_ROUTE_* env vars. An empty value switches
 * the test for that route off. A gate accepts that skip only when the test is
 * listed, with its reason, in tests/a11y/expected-skips.json. A route that is
 * switched on and returns an error page or redirects elsewhere fails.
 */

const targets = [
  { name: 'home', path: ROUTES.home },
  { name: 'resources-by-service', path: ROUTES.resources },
  { name: 'assistant', path: ROUTES.assistant },
  { name: 'standard-content-page', path: ROUTES.standard },
];

// The setting that switches each target on. Not derivable from the name.
const ROUTE_SETTING = {
  home: 'HOME',
  'resources-by-service': 'RESOURCES',
  assistant: 'ASSISTANT',
  'standard-content-page': 'STANDARD',
};

for (const { name, path } of targets) {
  // The title carries no path, so it is the same whether the route is on or
  // off: tests/a11y/expected-skips.json names tests by title.
  test(`axe scan: ${name}`, async ({ page }, testInfo) => {
    testInfo.annotations.push({ type: 'route', description: path || 'off' });
    test.skip(!path, `Route for ${name} is switched off (A11Y_ROUTE_${ROUTE_SETTING[name]} is empty).`);

    await gotoRoute(page, path);

    const { results, blocking } = await runAxe(page);

    await testInfo.attach(`axe-${name}.json`, {
      body: JSON.stringify(results.violations, null, 2),
      contentType: 'application/json',
    });

    if (blocking.length > 0) {
      throw new Error(
        `axe found ${blocking.length} serious/critical violation(s) on ${path}:\n${formatViolations(blocking)}`,
      );
    }

    expect(blocking).toEqual([]);
  });
}
