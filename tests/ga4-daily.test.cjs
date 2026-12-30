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
    assert.deepEqual(data.dimensions.map(d => d.name), ['date', 'eventName']);
    assert.doesNotMatch(options.body, /fake-token|transactionId|clientId|pageLocation/);
    return { ok: true, json: async () => fixture(['page_view', 150]) };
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
  assert.equal(results.notes.length, 1);
  assert.equal(results.daily[0].checks.length, 2);
  assert.deepEqual(report(fixture(['page_view', 5], ['purchase', 1]), days).daily[0].checks, []);
  assert.throws(() => report({ ...data, rowCount: 30 }, days));
  assert.throws(() => report(fixture(['unknown', 5]), days));
  assert.throws(() => report(fixture(['page_view', -1]), days));
});
test('no external request with invalid configuration, never print server bodies or tokens', async () => {
  const request = async () => { throw Error('fake-token'); };
  await assert.rejects(readDaily({ ...base, request, property: '123/other' }), /numérico/);
  await assert.rejects(readDaily({ ...base, request, token: '' }), /OAuth/);
  await assert.rejects(readDaily({ ...base, request }), /no respondió/);
  await assert.rejects(readDaily({ ...base, request: async () => ({ ok: false, status: 403, body: 'fake-token' }) }), /^Error: Google Analytics respondió HTTP 403\. Revisa API, acceso y vigencia de OAuth\.$/);
});
