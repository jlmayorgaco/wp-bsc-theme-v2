const { test } = require('node:test');
const assert = require('node:assert/strict');
const Reporter = require('./checkout-reporter.cjs');

function verify(cases) {
  const reporter = new Reporter();
  reporter.onBegin({}, { allTests: () => cases });
  return reporter.onEnd({ status: 'passed' })?.status ?? 'passed';
}

test('CI rejects a removed checkout case, a skipped test or a missing browser', () => {
  const cases = ['chromium', 'webkit'].flatMap(browserName =>
    [['checkout-review', 8], ['inline-cart', 1], ['checkout-analytics', 13], ['consent-commerce', 12],
      ['checkout-autofill', 2], ['checkout-phone', 1], ['wompi-mobile-open', 6], ['offer-window', 3]]
      .flatMap(([name, count]) => Array.from({ length: count }, () => ({
        parent: { project: () => ({ use: { browserName } }) },
        location: { file: name + '.spec.js' }, results: [{ status: 'passed' }],
      }))));
  assert.equal(verify(cases), 'passed');
  for (const file of new Set(cases.map(entry => entry.location.file))) {
    const removed = cases.find(entry => entry.location.file === file);
    assert.equal(verify(cases.filter(entry => entry !== removed)), 'failed', file);
  }
  assert.equal(verify(cases.filter(entry => entry.parent.project().use.browserName === 'webkit')), 'failed');
  cases.at(-1).results[0].status = 'skipped';
  assert.equal(verify(cases), 'failed');
});
