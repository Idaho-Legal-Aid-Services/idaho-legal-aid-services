/**
 * @file
 * A reply about reaching ILAS is grounded in the page it is about.
 *
 * How to apply, who qualifies, the offices and the Legal Advice Line are
 * written text about one page of the site. The server gives these replies no
 * search results and one citation of their own page, marked `supported`
 * (AssistantApiController::buildOwnPageCitation()). The harness must count
 * that citation, or every such reply would grade as an answer with nothing
 * behind it.
 */

const assert = require('node:assert/strict');
const test = require('node:test');

const { buildIlasProviderMeta } = require('../../lib/ilas-live-shared');

const SITE = 'https://idaholegalaid.org';

/**
 * A reply as the API sends it, with its own-page citation and no results.
 */
function reply(type, citations) {
  return {
    type,
    message: 'You can apply online, by phone or in person.',
    confidence: 0.95,
    reason_code: 'direct_navigation_apply',
    url: '/apply-for-help',
    primary_action: { label: 'Apply for Help', url: '/apply-for-help' },
    citations,
  };
}

const OWN_PAGE = [{ title: 'Apply for Help', url: '/apply-for-help', source: 'own_page', supported: true }];

test('an own-page citation is a supported citation, with no search results', () => {
  for (const type of ['apply_cta', 'eligibility', 'services_overview', 'office_location', 'navigation']) {
    const meta = buildIlasProviderMeta(reply(type, OWN_PAGE), SITE);
    assert.equal(meta.supported_citations_count, 1, type);
    assert.deepEqual(meta.citation_urls, [`${SITE}/apply-for-help`], type);
    assert.equal(meta.grounding_status, 'supported', type);
    assert.equal(meta.results_count, 0, type);
  }
});

test('a citation the server did not mark as supported still does not count', () => {
  const unmarked = [{ title: 'Apply for Help', url: '/apply-for-help', source: 'own_page' }];
  const meta = buildIlasProviderMeta(reply('eligibility', unmarked), SITE);
  assert.equal(meta.supported_citations_count, 0);
  assert.notEqual(meta.grounding_status, 'supported');
});

test('a supported citation that leaves the site does not count', () => {
  const offSite = [{ title: 'Start online application', url: 'https://example.com/intake', source: 'own_page', supported: true }];
  const meta = buildIlasProviderMeta(reply('apply_cta', offSite), SITE);
  assert.equal(meta.supported_citations_count, 0);
});
