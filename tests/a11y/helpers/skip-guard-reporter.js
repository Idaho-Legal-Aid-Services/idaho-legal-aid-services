const fs = require('node:fs');
const path = require('node:path');

const DEFAULT_LIST = path.join(__dirname, '..', 'expected-skips.json');

/**
 * Fails an accessibility gate when the tests it skipped are not exactly the
 * tests it is allowed to skip.
 *
 * A skipped test reports as green, so without this check a page that stops
 * being tested looks the same as a page that passes. The allowed skips, each
 * with its reason, are in tests/a11y/expected-skips.json under the name of
 * the gate; A11Y_GATE names the gate for a run.
 *
 * For a named gate the run fails when:
 *   - a test was skipped that the list does not name;
 *   - the list names a test that ran (remove the entry: it is tested now);
 *   - the list names a test that was not part of the run (renamed or
 *     removed: correct the entry).
 *
 * Without A11Y_GATE the skips are printed and nothing is enforced, so a
 * single spec can still be run by hand. In CI a missing A11Y_GATE fails:
 * a gate that forgets to name itself would otherwise enforce nothing.
 */
class SkipGuardReporter {
  constructor(options = {}) {
    this.gate = String(process.env.A11Y_GATE || '').trim();
    this.listFile = process.env.A11Y_EXPECTED_SKIPS_FILE || options.listFile || DEFAULT_LIST;
    this.skipped = new Map();
    this.ran = new Set();
  }

  static keyOf(test) {
    // titlePath(): ['', project, file, ...describe blocks, test title].
    const parts = test.titlePath().slice(3);
    return `${path.basename(test.location.file)} › ${parts.join(' › ')}`;
  }

  onTestEnd(test, result) {
    const key = SkipGuardReporter.keyOf(test);
    if (result.status === 'skipped') {
      const notes = [...(result.annotations || []), ...(test.annotations || [])];
      const note = notes.find((entry) => entry.type === 'skip' || entry.type === 'fixme');
      this.skipped.set(key, (note && note.description) || 'no reason given');
      return;
    }
    this.ran.add(key);
  }

  loadAllowed() {
    const data = JSON.parse(fs.readFileSync(this.listFile, 'utf8'));
    const entries = data[this.gate];
    if (!Array.isArray(entries)) {
      throw new Error(`${this.listFile} has no list for the gate "${this.gate}".`);
    }
    const allowed = new Map();
    for (const entry of entries) {
      if (!entry || typeof entry.test !== 'string' || typeof entry.reason !== 'string' || entry.reason.trim() === '') {
        throw new Error(`${this.listFile}: every entry for "${this.gate}" needs a "test" and a "reason".`);
      }
      allowed.set(entry.test, entry.reason);
    }
    return allowed;
  }

  onEnd() {
    const say = (line) => process.stderr.write(`${line}\n`);

    if (!this.gate) {
      if (process.env.CI) {
        say('');
        say('[a11y skip guard] FAILED: A11Y_GATE is not set, so skipped tests were not checked.');
        say('  Name the gate (A11Y_GATE=local or A11Y_GATE=hosted) in the step that runs the tests.');
        return { status: 'failed' };
      }
      if (this.skipped.size > 0) {
        say('');
        say(`[a11y skip guard] ${this.skipped.size} test(s) skipped (not enforced: A11Y_GATE is not set):`);
        for (const [key, reason] of this.skipped) {
          say(`  - ${key}: ${reason}`);
        }
      }
      return undefined;
    }

    let allowed;
    try {
      allowed = this.loadAllowed();
    } catch (error) {
      say('');
      say(`[a11y skip guard] FAILED: ${error.message}`);
      return { status: 'failed' };
    }

    const problems = [];
    for (const [key, reason] of this.skipped) {
      if (!allowed.has(key)) {
        problems.push(`skipped but not listed: ${key}\n      skip reason given by the test: ${reason}`);
      }
    }
    for (const key of allowed.keys()) {
      if (this.skipped.has(key)) {
        continue;
      }
      if (this.ran.has(key)) {
        problems.push(`listed as skipped but it ran: ${key}\n      remove it from the list, it is tested now`);
      } else {
        problems.push(`listed as skipped but not part of this run: ${key}\n      renamed or removed? correct the list`);
      }
    }

    say('');
    say(`[a11y skip guard] gate "${this.gate}": ${this.ran.size} test(s) ran, ${this.skipped.size} skipped.`);
    for (const [key, reason] of this.skipped) {
      if (allowed.has(key)) {
        say(`  - listed skip: ${key}\n      ${allowed.get(key)}`);
      }
    }
    if (problems.length === 0) {
      say('[a11y skip guard] OK: every skipped test is on the list with its reason.');
      return undefined;
    }

    say(`[a11y skip guard] FAILED: ${problems.length} problem(s) with ${path.relative(process.cwd(), this.listFile)}:`);
    for (const problem of problems) {
      say(`  - ${problem}`);
    }
    return { status: 'failed' };
  }

  printsToStdio() {
    return false;
  }
}

module.exports = SkipGuardReporter;
