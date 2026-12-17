/**
 * Runs the real accessibility suite (tests/a11y/axe.spec.js, the real
 * Playwright config, a real browser) against a small local site, and proves
 * that the cases a gate must not let through do fail:
 *
 *   - a route that returns an error page;
 *   - a route that redirects to another page;
 *   - a skipped test that is not on the list of allowed skips;
 *   - a list entry for a test that in fact ran;
 *   - a CI run that does not name its gate.
 *
 * Run with: npm run test:a11y:selftest  (needs Playwright's Chromium).
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const playwrightCli = path.join(repoRoot, 'node_modules', '@playwright', 'test', 'cli.js');

const PAGE = `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Accessible test page</title></head>
<body><main><h1>Accessible test page</h1><p>Plain text with full contrast.</p></main></body>
</html>`;

let server;
let baseUrl;
let workDir;

before(async () => {
  server = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/missing') {
      response.writeHead(404, { 'Content-Type': 'text/html' });
      response.end(PAGE.replace('Accessible test page', 'Page not found'));
      return;
    }
    if (url.pathname === '/moved') {
      response.writeHead(302, { Location: '/page-a' });
      response.end();
      return;
    }
    if (url.pathname === '/with-slash') {
      response.writeHead(301, { Location: '/with-slash/' });
      response.end();
      return;
    }
    response.writeHead(200, { 'Content-Type': 'text/html' });
    response.end(PAGE);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  baseUrl = `http://127.0.0.1:${server.address().port}`;
  workDir = fs.mkdtempSync(path.join(os.tmpdir(), 'a11y-selftest-'));
});

after(async () => {
  await new Promise((resolve) => server.close(resolve));
  fs.rmSync(workDir, { recursive: true, force: true });
});

const ASSISTANT_SKIP = {
  test: 'axe.spec.js › axe scan: assistant',
  reason: 'Self-test entry.',
};

/**
 * Runs axe.spec.js once. `routes` overrides the four route settings, `list`
 * is the allowed-skips list for the gate named "selftest".
 */
function runGate({ routes = {}, list = [ASSISTANT_SKIP], gate = 'selftest', ci = false } = {}) {
  const listFile = path.join(workDir, `list-${Math.random().toString(16).slice(2)}.json`);
  fs.writeFileSync(listFile, JSON.stringify({ selftest: list }));

  const env = { ...process.env };
  delete env.CI;
  delete env.A11Y_GATE;
  Object.assign(env, {
    FORCE_COLOR: '0',
    PLAYWRIGHT_BASE_URL: baseUrl,
    A11Y_EXPECTED_SKIPS_FILE: listFile,
    A11Y_ROUTE_HOME: '/page-a',
    A11Y_ROUTE_RESOURCES: '/page-b',
    A11Y_ROUTE_ASSISTANT: '',
    A11Y_ROUTE_STANDARD: '/page-c',
    // Keep the HTML report of a self-test run out of the real report folder.
    PLAYWRIGHT_HTML_OUTPUT_DIR: path.join(workDir, 'report'),
    ...routes,
  });
  if (gate) {
    env.A11Y_GATE = gate;
  }
  if (ci) {
    env.CI = '1';
  }

  // Not spawnSync: the test site above runs in this process and has to keep
  // answering while Playwright runs.
  return new Promise((resolve, reject) => {
    const child = spawn(
      process.execPath,
      [playwrightCli, 'test', '--config=playwright.a11y.config.js', '--output', path.join(workDir, 'results'), 'tests/a11y/axe.spec.js'],
      { cwd: repoRoot, env, stdio: ['ignore', 'pipe', 'pipe'] },
    );
    let output = '';
    child.stdout.on('data', (chunk) => { output += chunk; });
    child.stderr.on('data', (chunk) => { output += chunk; });
    const timer = setTimeout(() => child.kill('SIGKILL'), 120000);
    child.on('error', reject);
    child.on('close', (code) => {
      clearTimeout(timer);
      resolve({ code, output });
    });
  });
}

test('a healthy site with the one listed skip passes', async () => {
  const run = await runGate({ routes: { A11Y_ROUTE_HOME: '/with-slash' } });
  assert.equal(run.code, 0, run.output);
  assert.match(run.output, /3 passed/);
  assert.match(run.output, /1 skipped/);
  assert.match(run.output, /OK: every skipped test is on the list/);
});

test('a route that returns an error page fails', async () => {
  const run = await runGate({ routes: { A11Y_ROUTE_STANDARD: '/missing' } });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /Route \/missing returned HTTP 404/);
  assert.match(run.output, /1 failed/);
});

test('a route that redirects to another page fails', async () => {
  const run = await runGate({ routes: { A11Y_ROUTE_STANDARD: '/moved' } });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /Route \/moved ended at 127\.0\.0\.1\/page-a instead of 127\.0\.0\.1\/moved/);
});

test('a skipped test that is not on the list fails', async () => {
  const run = await runGate({ routes: { A11Y_ROUTE_RESOURCES: '' } });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /skipped but not listed: axe\.spec\.js › axe scan: resources-by-service\n/);
  assert.doesNotMatch(run.output, /\d+ failed/, 'no test failed; the skip itself is the failure');
});

test('a list entry for a test that ran fails', async () => {
  const run = await runGate({ routes: { A11Y_ROUTE_ASSISTANT: '/page-d' } });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /listed as skipped but it ran: axe\.spec\.js › axe scan: assistant\n/);
});

test('a list entry for a test that no longer exists fails', async () => {
  const run = await runGate({
    list: [ASSISTANT_SKIP, { test: 'axe.spec.js › axe scan: a page that was removed', reason: 'Self-test entry.' }],
  });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /listed as skipped but not part of this run: axe\.spec\.js › axe scan: a page that was removed/);
});

test('a gate with no list of its own fails', async () => {
  const run = await runGate({ gate: 'no-such-gate' });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /has no list for the gate "no-such-gate"/);
});

test('in CI a run that does not name its gate fails', async () => {
  const run = await runGate({ gate: '', ci: true });
  assert.notEqual(run.code, 0, run.output);
  assert.match(run.output, /A11Y_GATE is not set/);
});

test('outside CI a run with no gate named reports its skips and passes', async () => {
  const run = await runGate({ gate: '' });
  assert.equal(run.code, 0, run.output);
  assert.match(run.output, /1 test\(s\) skipped \(not enforced: A11Y_GATE is not set\)/);
});
