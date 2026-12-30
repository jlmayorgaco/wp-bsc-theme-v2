'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { analyze, prioritize } = require('../tools/bsc-conversion-analysis.cjs');
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/bsc-conversion-synthetic.json'), 'utf8'));
const funnelPage = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/bsc-funnel-page-synthetic.json'), 'utf8'));
const inventoryPage = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/bsc-inventory-page-synthetic.json'), 'utf8'));
const urls = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/bsc-product-urls-synthetic.json'), 'utf8'));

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
  const paidShippingCart = report.observed.freeShipping.byZone[0];
  assert.equal(paidShippingCart.contributionCop, (160000 + 8000 - 88000 - 14000) * 8);
  assert.equal(paidShippingCart.thresholdScenarios[0].contributionCop, paidShippingCart.contributionCop);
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

test('prioritizes high-view in-stock products with few added units and adds UTM only from a supplied public URL', () => {
  const report = prioritize([funnelPage], [inventoryPage], { urls });
  assert.deepEqual(report.prioritization.map(row => row.id), [101]);
  assert.equal(report.prioritization[0].addedUnits, 3);
  assert.equal(report.prioritization[0].addedUnitsPerViewEvent, 0.025);
  assert.match(report.prioritization[0].instagramUrl, /^https:\/\/bubblesskincare\.com\/product\/producto-sintetico-prioritario\//);
  assert.match(report.prioritization[0].instagramUrl, /utm_source=instagram/);
  assert.match(report.prioritization[0].basis, /no son sesiones/);
  assert.equal(report.coverage.omittedWithoutAvailableStock, 1);
  assert.equal(report.coverage.omittedWithoutFunnelMeasures, 1);
});

test('allows added units to exceed views without calling either a session or click rate', () => {
  const report = prioritize([funnelPage], [inventoryPage], { urls, maxUnitsPerView: 2 });
  const product = report.prioritization.find(row => row.id === 104);
  assert.equal(product.addedUnits, 160);
  assert.equal(product.addedUnitsPerViewEvent, 1.6);
  assert.match(report.limitations[0], /no sesiones, clics/);
});

test('duplicate shipping thresholds do not duplicate totals and missing costs cannot pass the margin floor', () => {
  const duplicated = structuredClone(fixture);
  duplicated.shipping.candidateThresholdsCop.push(duplicated.shipping.freeThresholdCop);
  const report = analyze(duplicated);
  assert.equal(report.observed.freeShipping.scenarios.length, 3);
  assert.deepEqual(report.observed.freeShipping, analyze(fixture).observed.freeShipping);
  const missingCost = structuredClone(fixture);
  missingCost.shipping.carts[0].carrierCostCop = null;
  assert.throws(() => analyze(missingCost), /debe ser un número finito/);
});

test('CLI accepts UTF-8 BOM, page lists and individual page files together', t => {
  const tmp = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'bsc-pages-'));
  const file = path.join(tmp, 'pages.json');
  t.after(() => { fs.unlinkSync(file); fs.rmdirSync(tmp); });
  fs.writeFileSync(file, '\uFEFF' + JSON.stringify([funnelPage]));
  const result = require('node:child_process').execFileSync(process.execPath, [
    require.resolve('../tools/bsc-conversion-analysis.cjs'), 'prioritize',
    '--funnel', file, '--inventory', path.join(__dirname, 'fixtures/bsc-inventory-page-synthetic.json'),
  ], { encoding: 'utf8' });
  assert.deepEqual(JSON.parse(result), prioritize([funnelPage], [inventoryPage]));
});

test('requires complete paginated pages and consistent period/currency/timezone snapshots', () => {
  const missingPage = structuredClone(funnelPage);
  missingPage.matched = 51;
  missingPage.next_page = 2;
  assert.throws(() => prioritize([missingPage], [inventoryPage]), /incompleta/);
  const firstPage = { ...structuredClone(funnelPage), matched: 51, next_page: 2, items: Array.from({ length: 50 }, (_, i) => ({ id: i + 200, views: 10, added_units: 1 })) };
  const secondPage = { ...structuredClone(funnelPage), page: 2, matched: 51, next_page: null, items: [{ id: 250, views: 1, added_units: 0 }], from: '2026-11-02' };
  assert.throws(() => prioritize([firstPage, secondPage], [inventoryPage]), /compartir periodo/);
  const staleInventory = structuredClone(inventoryPage);
  staleInventory.timezone = 'America/Bogota';
  assert.throws(() => prioritize([funnelPage], [staleInventory]), /Timezone y moneda/);
});

test('omits absent URLs and rejects URLs outside the public BSC product path', () => {
  const noMap = prioritize([funnelPage], [inventoryPage]);
  assert.equal(noMap.prioritization[0].instagramUrl, null);
  assert.throws(() => prioritize([funnelPage], [inventoryPage], { urls: { '101': 'https://evil.example/product/fake/' } }), /pública de producto BSC/);
  assert.throws(() => prioritize([funnelPage], [inventoryPage], { campaign: 'customer@example.com' }), /slug simple/);
});
