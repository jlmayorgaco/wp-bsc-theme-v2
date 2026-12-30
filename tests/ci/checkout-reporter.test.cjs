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
    [['checkout-review', 8], ['inline-cart', 1], ['checkout-analytics', 13], ['consent-commerce', 11]]
      .flatMap(([name, count]) => Array.from({ length: count }, () => ({
        parent: { project: () => ({ use: { browserName } }) },
        location: { file: name + '.spec.js' }, results: [{ status: 'passed' }],
      }))));
  assert.equal(verify(cases), 'passed');
  assert.equal(verify(cases.slice(1)), 'failed');
  assert.equal(verify(cases.slice(33)), 'failed');
  cases.at(-1).results[0].status = 'skipped';
  assert.equal(verify(cases), 'failed');
});
