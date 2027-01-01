'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { daysEnding, report, readDaily } = require('../tools/bsc-ga4-daily.cjs');
const days = daysEnding('2026-01-01', 2);
const base = { property: '12345', token: 'fake-token', end: days[1], count: 2 };
const fixture = (...entries) => ({
  dimensionHeaders: [{ name: 'date' }, { name: 'eventName' }], metricHeaders: [{ name: 'eventCount' }],
  rowCount: entries.length, rows: entries.map(([name, total]) => ({
    dimensionValues: [{ value: '20251231' }, { value: name }], metricValues: [{ value: String(total) }],
  })),
});
const stageFixture = (...entries) => ({
  dimensionHeaders: [{ name: 'date' }, { name: 'eventName' }, { name: 'customEvent:checkout_stage' }],
  metricHeaders: [{ name: 'eventCount' }], rowCount: entries.length,
  rows: entries.map(([stage, total]) => ({
    dimensionValues: [{ value: '20251231' }, { value: 'checkout_error' }, { value: stage }],
    metricValues: [{ value: String(total) }],
  })),
});

test('calendar ranges and validation', () => {
  assert.deepEqual(days, ['2025-12-31', '2026-01-01']);
  assert.throws(() => daysEnding('2026-02-30'));
  assert.throws(() => daysEnding(days[0], 91));
});
test('read only allowlisted metrics and dates with redirects disabled', async () => {
  const output = await readDaily({ ...base, request: async (url, options) => {
    assert.equal(url, 'https://analyticsdata.googleapis.com/v1beta/properties/12345:runReport');
    assert.equal(options.redirect, 'error');
    const data = JSON.parse(options.body);
    assert.deepEqual(data.dateRanges, [{ startDate: days[0], endDate: days[1] }]);
    if (data.dimensions.length === 2) {
      assert.deepEqual(data.dimensions.map(d => d.name), ['date', 'eventName']);
      const requestedEvents = data.dimensionFilter.filter.inListFilter.values;
      assert.ok(['form_validated', 'checkout_accepted', 'wompi_step'].every(name => requestedEvents.includes(name)));
    } else {
      assert.deepEqual(data.dimensions.map(d => d.name), ['date', 'eventName', 'customEvent:checkout_stage']);
      assert.deepEqual(data.dimensionFilter.andGroup.expressions[1].filter.fieldName, 'customEvent:checkout_stage');
      assert.ok(data.dimensionFilter.andGroup.expressions[1].filter.inListFilter.values.includes('wompi_timeout'));
    }
    assert.doesNotMatch(options.body, /fake-token|transactionId|clientId|pageLocation/);
    return { ok: true, json: async () => data.dimensions.length === 2 ? fixture(['page_view', 150]) : stageFixture() };
  } });
  assert.match(output.daily[0].checks.join(), /sin actividad comercial/);
  assert.match(output.daily[1].checks.join(), /Sin vistas/);
  assert.equal(output.daily[0].counts.page_view, 150);
  assert.doesNotMatch(JSON.stringify(output), /fake-token/);
});
test('distinguish sale, checkout error, thresholds and missing response', () => {
  const data = fixture(['page_view', 33], ['begin_checkout', 2], ['checkout_error', 1]);
  data.metadata = { subjectToThresholding: true };
  const results = report(data, days);
  assert.equal(results.notes.length, 2);
  assert.ok(results.notes.some(note => /no entregó un desglose utilizable/.test(note)));
  assert.equal(results.daily[0].checks.length, 3);
  assert.deepEqual(report(fixture(['page_view', 5], ['purchase', 1]), days).daily[0].checks, []);
  assert.throws(() => report({ ...data, rowCount: 30 }, days));
  assert.throws(() => report(fixture(['unknown', 5]), days));
  assert.throws(() => report(fixture(['page_view', -1]), days));
});
test('aggregate funnel diagnoses each browser and payment boundary without personal dimensions', () => {
  const results = report(fixture(
    ['begin_checkout', 8], ['form_validated', 5], ['checkout_accepted', 4], ['wompi_step', 3],
  ), days);
  const day = results.daily[0];
  assert.deepEqual(day.counts, {
    page_view: 0, view_item_list: 0, select_item: 0, view_item: 0, add_to_cart: 0, remove_from_cart: 0,
    view_cart: 0, begin_checkout: 8, add_shipping_info: 0, add_payment_info: 0, form_validated: 5,
    checkout_accepted: 4, wompi_step: 3, checkout_error: 0, purchase: 0, refund: 0, whatsapp_click: 0,
    view_promotion: 0, select_promotion: 0, search_no_results: 0, back_in_stock_request: 0,
    search_result_select: 0, search_suggestions_error: 0, catalog_filter_apply: 0, catalog_sort_change: 0,
    catalog_no_results: 0, catalog_load_error: 0, product_option_select: 0, product_option_required: 0,
    cart_add_error: 0, coupon_result: 0,
    cta_visible: 0, cta_click: 0, cart_feedback: 0, checkout_section: 0, shipping_quote: 0,
    action_timing: 0, ui_friction: 0, section_visible: 0, step_duration: 0, web_vital: 0,
    nav_select: 0, search_submit: 0, search_response: 0, product_details_open: 0, cart_quantity_change: 0,
    checkout_field_error: 0, checkout_retry: 0, wompi_load: 0, wompi_action: 0, checkout_resume: 0,
  });
  assert.ok(day.checks.some(check => /más inicios de checkout que validaciones/.test(check)));
  assert.ok(day.checks.some(check => /más validaciones que aceptaciones/.test(check)));
  assert.doesNotMatch(JSON.stringify(results), /transaction_id|client_id|email|phone/);

  const paymentDrop = report(fixture(['checkout_accepted', 2]), days).daily[0];
  assert.equal(paymentDrop.counts.checkout_accepted, 2);
  assert.equal(paymentDrop.counts.wompi_step, 0);
});
test('checkout error stage breakdown accepts only allowlisted aggregate codes', () => {
  const results = report(fixture(['checkout_error', 4]), days, stageFixture(['city_load', 2], ['wompi_timeout', 2]));
  assert.deepEqual(results.daily[0].checkout_errors_by_stage, { city_load: 2, wompi_timeout: 2 });
  assert.equal(results.notes.some(note => /no entregó un desglose utilizable/.test(note)), false);
  assert.throws(() => report(fixture(['checkout_error', 4]), days, stageFixture(['free_text', 4])));
});
test('daily stage coverage keeps missing, partial and contradictory data distinct', () => {
  const aggregate = fixture(['checkout_error', 4]);
  const [partial, missing] = report(aggregate, days, stageFixture(['shipping', 2], ['order_review', 1])).daily;
  assert.deepEqual(partial.checkout_error_coverage, { classified: 3, unclassified: 1 });
  assert.equal(missing.checkout_errors_by_stage, null);
  assert.deepEqual(missing.checkout_error_coverage, { classified: null, unclassified: null });
  const mismatch = report(aggregate, days, stageFixture(['shipping', 5])).daily[0];
  assert.equal(mismatch.checkout_error_coverage.unclassified, null);
  assert.match(mismatch.checks.join(), /supera/);
});
test('stage detail falls back when the custom dimension is missing or has no data', async () => {
  const run = async stageResponse => readDaily({ ...base, request: async (_url, options) => {
    const body = JSON.parse(options.body);
    if (body.dimensions.length === 2) return { ok: true, json: async () => fixture(['checkout_error', 4]) };
    return stageResponse;
  } });
  const missing = await run({ ok: false, status: 400, json: async () => ({ error: { message: 'internal detail must not be emitted' } }) });
  assert.equal(missing.daily[0].counts.checkout_error, 4);
  assert.equal(missing.daily[0].checkout_errors_by_stage, null);
  assert.ok(missing.notes.some(note => /no entregó un desglose utilizable/.test(note)));
  assert.doesNotMatch(JSON.stringify(missing), /internal detail/);

  const empty = await run({ ok: true, json: async () => stageFixture() });
  assert.equal(empty.daily[0].counts.checkout_error, 4);
  assert.equal(empty.daily[0].checkout_errors_by_stage, null);
  assert.ok(empty.notes.some(note => /no entregó un desglose utilizable/.test(note)));
});
test('separate widget actions from errors and mark truncated or incompatible days', () => {
  const data = fixture(['wompi_step', 4], ['checkout_error', 1]);
  const detail = stageFixture(['wompi_timeout', 1], ['wompi_opening', 3], ['wompi_closed', 1]);
  for (const row of detail.rows.slice(1)) row.dimensionValues[1].value = 'wompi_step';
  detail.metadata = { subjectToThresholding: true };
  const [full, missing] = report(data, days, detail).daily;
  assert.equal(full.coverage, 'available');
  assert.equal(full.stages_partial, true);
  assert.equal(missing.coverage, 'no_data');
  assert.deepEqual(full.widget_by_stage, { wompi_opening: 3, wompi_closed: 1 });
  assert.deepEqual(full.checkout_errors_by_stage, { wompi_timeout: 1 });
  assert.equal(report({ ...data, metadata: { timeZone: 'UTC' } }, days).daily[0].coverage, 'incompatible');
  assert.equal(report({ ...data, metadata: { dataLossFromOtherRow: true } }, days).daily[0].coverage, 'partial');
  detail.rows[0].dimensionValues[1].value = 'wompi_step';
  assert.throws(() => report(data, days, detail));
});
test('no external request with invalid configuration, never print server bodies or tokens', async () => {
  const request = async () => { throw Error('fake-token'); };
  await assert.rejects(readDaily({ ...base, request, property: '123/other' }), /numérico/);
  await assert.rejects(readDaily({ ...base, request, token: '' }), /OAuth/);
  await assert.rejects(readDaily({ ...base, request }), /no respondió/);
  await assert.rejects(readDaily({ ...base, request: async () => ({ ok: false, status: 403, body: 'fake-token' }) }), /^Error: Google Analytics respondió HTTP 403\. Revisa API, acceso y vigencia de OAuth\.$/);
});
