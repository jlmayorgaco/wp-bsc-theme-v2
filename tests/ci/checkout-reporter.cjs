'use strict';

// A successful run must include the full guest checkout in both engines.
// Playwright normally permits skipped tests and missing projects.
const { basename } = require('node:path');

module.exports = class CheckoutReporter {
  onBegin(_config, suite) {
    this.tests = suite.allTests();
  }

  onEnd(result) {
    if (result.status !== 'passed') return;
    const required = {
      'checkout-review.spec.js': 8,
      'inline-cart.spec.js': 1,
      'checkout-analytics.spec.js': 13,
      'consent-commerce.spec.js': 12,
      'checkout-autofill.spec.js': 2,
      'checkout-phone.spec.js': 1,
      'wompi-mobile-open.spec.js': 6,
      'offer-window.spec.js': 3,
    };
    for (const engine of ['chromium', 'webkit']) {
      const tests = this.tests.filter(test => test.parent.project().use.browserName === engine);
      for (const [file, minimum] of Object.entries(required)) {
        const cases = tests.filter(test => basename(test.location.file) === file);
        if (cases.length < minimum || cases.some(test => test.results.length !== 1 || test.results[0].status !== 'passed')) {
          console.error(`Ensayo incompleto en ${engine} para ${file}.`);
          return { status: 'failed' };
        }
      }
    }
  }
};
