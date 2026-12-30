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
