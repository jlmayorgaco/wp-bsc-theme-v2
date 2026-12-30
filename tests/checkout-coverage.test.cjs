'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {coverage} = require('../tools/bsc-checkout-coverage.cjs');

const day = '2026-12-27';
const close = {
  day, partial_day:false, web:{ activity:{checkouts:12}, orders_created:6, sales:{paid:2} },
  wompi:{ orders:4, incomplete:1, retries:1, totals:{
    matched_paid:1, approved_not_recorded:0, multiple_approved:0, mismatch:0, declined:1,
    pending:1, voided:0, error:0, no_id:1, unknown:0,
  }, orders_detail:['private-fixture'] },
};
const metrics = detail => ({
  daily:[{ date:day, counts:{begin_checkout:9, checkout_accepted:5, purchase:1, checkout_error:4, wompi_step:7},
    checkout_errors_by_stage:detail, customer:'private-fixture' }],
  notes:['private-fixture'],
});

test('compara eventos, pedidos y pagos de un solo día sin deducir pagos de la apertura', () => {
  const row = coverage(metrics({city_load:1, shipping:1, wompi_timeout:2}), close);
  assert.deepEqual(row.checkout_starts, {events:9, server:12, difference:-3});
  assert.equal(row.orders_created.difference,-1);
  assert.equal(row.web_payments.server,2);
  assert.equal(row.widget_events,7);
  assert.equal(row.wompi.totals.matched_paid,1);
  assert.equal(row.wompi.totals.declined,1);
  assert.equal(row.wompi.incomplete,1);
  assert.equal(row.checkout_errors.status,'complete');
  assert.equal(row.checkout_errors.unclassified,0);
  assert.doesNotMatch(JSON.stringify(row),/private-fixture/);
});

test('sin desglose, servidor o proveedor no se presentan ceros', () => {
  const row = coverage(metrics(null), {...close,web:{...close.web, activity:null},wompi:null});
  assert.equal(row.checkout_starts.difference,null);
  assert.equal(row.wompi,null);
  assert.equal(row.checkout_errors.status,'unavailable');
  assert.equal(row.checkout_errors.stages,null);
  assert.equal(row.checkout_errors.unclassified,null);
});
test('errores sin clasificar y conteos incompatibles no se confunden', () => {
  const partial = coverage(metrics({order_submission:1,order_review:1}), close);
  assert.equal(partial.checkout_errors.status,'partial');
  assert.equal(partial.checkout_errors.unclassified,2);
  const bad = coverage(metrics({form_validation:5}), close);
  assert.equal(bad.checkout_errors.status,'inconsistent');
  assert.equal(bad.checkout_errors.unclassified,null);
});
test('rechaza datos libres, cortes ambiguos y totales del proveedor sin conciliar', () => {
  for (const value of [{account:1},{wompi_timeout:-1},{order_review:'1'},['invalid']]) {
    assert.throws(()=>coverage(metrics(value),close));
  }
  const m = metrics({});
  assert.throws(()=>coverage({...m,daily:[...m.daily,...m.daily]}, close));
  assert.throws(()=>coverage(m, {...close,day:'2026-12-26'}));
  assert.throws(()=>coverage(m, {...close,wompi:{...close.wompi,orders:3}}));
});

test('el intento del navegador, la transacción y el abono conservan sus fuentes', () => {
  const m = metrics(null);
  m.daily[0].widget_by_stage = { wompi_opening: 2, wompi_return: 1 };
  const attempts = { APPROVED: 1, DECLINED: 2, ERROR: 0, PENDING: 1, VOIDED: 0, payment_link: 1 };
  const report = coverage(m, { ...close, wompi: { ...close.wompi, attempts } });
  assert.equal(report.widget_coverage, 'partial');
  assert.equal(report.widget_stages.wompi_opening, 2);
  assert.equal(report.wompi.known_transactions, 4);
  assert.equal(report.wompi.linked_attempts, 1);
  assert.equal(report.web_payments.server, 2);
  m.daily[0].widget_by_stage = { wompi_check_status: 8 };
  assert.equal(coverage(m, close).widget_coverage, 'inconsistent');
  m.daily[0].widget_by_stage = { APPROVED: 1 };
  assert.throws(() => coverage(m, close));
});

test('solo compara dimensiones de un día, sin exponer etiquetas ni sumar unidades como compras', () => {
  const m = metrics(null);
  m.breakdown = {
    date_range: { start: day, end: day },
    device: { coverage: 'available', segments: [{ segment: 'mobile', counts: { purchase: 1 } },
      { segment: 'not_set', counts: { purchase: 5 } }] },
    items: { coverage: 'available', items: [{ item_id: 'private-fixture', units: { itemsPurchased: 4 } }] },
    browser: { coverage: 'partial', segments: [{ segment: 'Safari', counts: { purchase: null } }] },
    instagram_campaign: { coverage: 'no_data', variants: [] },
  };
  const r = coverage(m, close);
  assert.equal(r.attribution.device.observed, 1);
  assert.equal(r.attribution.items.observed, 4);
  assert.equal(r.attribution.browser.observed, null);
  assert.equal(r.attribution.instagram_campaign.observed, null);
  assert.equal(r.attribution.source.status, 'unavailable');
  assert.doesNotMatch(JSON.stringify(r), /private-fixture/);
  m.daily[0].coverage = 'no_data';
  assert.deepEqual(coverage(m, close).web_payments, { events: null, server: 2, difference: null });
  m.breakdown.date_range.start = '2026-12-26';
  assert.throws(() => coverage(m, close));
});
