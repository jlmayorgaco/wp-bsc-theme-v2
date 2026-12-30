'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { analyze } = require('../tools/bsc-conversion-analysis.cjs');
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/bsc-conversion-synthetic.json'), 'utf8'));

test('reports aggregate funnel, contribution, shipping threshold, Instagram consent and repurchase rates', () => {
  const report = analyze(fixture);
  assert.equal(report.observed.productPage.addToCartPerVisit, 0.08);
  assert.equal(report.observed.productPage.paidOrdersPerVisit, 0.035);
  assert.equal(report.observed.checkout.paidPerStart, 0.5);
  assert.equal(report.observed.combos.incrementalContributionCop, 336000);
  assert.equal(report.observed.complements.incrementalContributionCop, 204000);
  assert.equal(report.observed.freeShipping.cartsAtOrAboveThreshold, 9);
  assert.deepEqual(report.observed.freeShipping.scenarios.map(row => row.thresholdCop), [180000, 150000, 210000]);
  assert.equal(report.observed.freeShipping.scenarios.length, 3);
  assert.equal(report.observed.instagram.consentCoverage, 0.7);
  assert.equal(report.observed.repurchase.purchaseRate, 0.2);
  assert.equal(report.observed.repurchase.unsubscribeRate, 1 / 30);
  assert.equal(report.safeguards.recommendationActivationAllowed, false);
  assert.equal(report.safeguards.repurchaseContactAllowed, false);
  assert.match(report.limitations[0], /no establecen causalidad/);
});

test('uses null for zero denominators and rejects impossible funnel counts', () => {
  const empty = structuredClone(fixture);
  empty.productPage.visits = 0;
  empty.productPage.addToCart = 0;
  empty.productPage.paidOrders = 0;
  assert.equal(analyze(empty).observed.productPage.addToCartPerVisit, null);
  const invalid = structuredClone(fixture);
  invalid.checkout.paidOrders = invalid.checkout.starts + 1;
  assert.throws(() => analyze(invalid), /no puede exceder/);
});

test('validates shipping counts and margin inputs', () => {
  const invalid = structuredClone(fixture);
  invalid.shipping.minimumContributionRate = 1.1;
  assert.throws(() => analyze(invalid), /entre 0 y 1/);
  const fractional = structuredClone(fixture);
  fractional.shipping.carts[0].count = 1.5;
  assert.throws(() => analyze(fractional), /debe ser entero/);
});

test('contains aggregate output only and no customer identifiers or personal values', () => {
  const json = JSON.stringify(analyze(fixture));
  assert.doesNotMatch(json, /"(?:email|phone|customer_id|order_id|instagramUrl)"\s*:/i);
  assert.match(json, /fixture sintético/);
});
