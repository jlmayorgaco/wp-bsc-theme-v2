const test = require('node:test');
const assert = require('node:assert/strict');
const { closeDay } = require('../tools/bsc-daily-close.cjs');
const day = '2026-03-01';
function fixture({ missing = false, offline = false, low = false, paid = false } = {}) {
  return (name, from, to, page) => {
    const base = { from, to, currency: 'COP', timezone: 'America/Bogota', generated_at: '2026-03-02T01:00:00-05:00' };
    if (name === 'status') return { ...base, read_only: true };
    if (name === 'sales') return { ...base, total: { paid_orders: 3 }, channels: {
      web: { paid_orders: 2, gross: 100000, refunds: 15000, net: 85000 },
      showroom: { paid_orders: 1, gross: 50000, refunds: 0, net: 50000 },
    } };
    if (name === 'funnel') return { ...base, web: [], daily: missing ? [] : {
      [from]: { view_item: low ? 3 : 120, add_to_cart: 1, begin_checkout: low ? 1 : 11 },
    } };
    assert.equal(name, 'reconciliation');
    if (offline) throw Error('provider error');
    return { ...base, scope: 'known_web_order_transactions_only', orders: 1,
      page, next_page: page === 1 ? 2 : null, incomplete: 0, retries: 0, totals: {
        matched_paid: Number(paid || page === 2), approved_not_recorded: Number(!paid && page === 1),
        multiple_approved: 0, mismatch: 0, voided: 0, unknown: 0, no_id: 0, declined: 0, error: 0, pending: 0,
      } };
  };
}
test('previous full Colombia day, store excluded, refunds and separate reference week', () => {
  const r = closeDay({ query: fixture(), goal: 100000 });
  assert.equal(r.day, day);
  assert.equal(r.previous_week.day, '2026-02-22');
  assert.equal(r.month_to_date.gap, 15000);
  assert.equal(r.web.sales.average_ticket, 50000);
  assert.equal(r.wompi.orders, 2);
  assert.deepEqual(r.alerts.new, ['checkouts_without_order', 'payment_review']);
  assert.equal(r.alerts.notifications_sent, 0);
});
test('repeat, suppression, recovery and low volume', () => {
  const previous = closeDay({ query: fixture() });
  assert.deepEqual(closeDay({ query: fixture(), previous }).alerts.new, []);
  const now = closeDay({ query: fixture({ paid: true, low: true }), previous });
  assert.deepEqual(now.alerts.active, []);
  assert.deepEqual(now.alerts.resolved, previous.alerts.active);
});
test('missing reports never become zero activity or a resolved payment', () => {
  const previous = closeDay({ query: fixture() });
  const r = closeDay({ query: fixture({ missing: true, offline: true }), previous });
  assert.equal(r.wompi, null);
  assert.equal(r.web.activity, null);
  assert.deepEqual(r.alerts.active, ['activity_missing', 'provider_incomplete']);
  assert.deepEqual(r.alerts.resolved, []);
});
test('a repeated provider page never leaks a partial sum', () => {
  const query = fixture();
  const r = closeDay({ query: (...args) => {
    const data = query(...args);
    if (args[0] === 'reconciliation') data.next_page = 1;
    return data;
  } });
  assert.equal(r.wompi, null);
  assert.ok(r.alerts.active.includes('provider_incomplete'));
});
test('optional GA4 snapshot uses only known counters and does not treat missing data as zero', () => {
  const counts = { begin_checkout: 12, form_validated: 10, checkout_accepted: 7, wompi_step: 0,
    checkout_error: 5, purchase: 1, secret: 'private' };
  const analytics = { daily: [{ date: day, counts }] };
  const r = closeDay({ query: fixture(), analytics });
  assert.ok(r.alerts.new.includes('checkout_errors') && r.alerts.new.includes('no_widget_signals'));
  assert.equal(JSON.stringify(r).includes('private'), false);
  assert.deepEqual(r.ga4_comparison.web_payments, { events: 1, server: 2, difference: -1 });
  assert.equal(r.ga4_comparison.errors_classified, null);
  analytics.daily[0].checkout_error_coverage = { classified: 3, ignored: 'private' };
  const compared = closeDay({ query: fixture({ missing: true }), analytics }).ga4_comparison;
  assert.deepEqual(compared.checkout_starts, { events: 12, server: null, difference: null });
  assert.equal(compared.errors_unclassified, 2);
  assert.equal(JSON.stringify(compared).includes('private'), false);
  assert.equal(closeDay({ query: fixture() }).ga4_comparison, null);
  assert.throws(() => closeDay({ query: fixture(), analytics: { daily: [] } }));
  const partial = closeDay({ query: fixture({ paid: true }), day: '2026-03-02' });
  assert.ok(partial.partial_day);
  assert.deepEqual(partial.alerts.new, []);
});
test('wrong currency, malformed totals, future date and invalid targets stop a close', () => {
  const query = fixture();
  for (const options of [{ day: '2026-02-29' }, { day: '2026-03-03' }, { goal: -1 }]) {
    assert.throws(() => closeDay({ query, ...options }));
  }
  assert.throws(() => closeDay({ query: (...args) => ({ ...query(...args), currency: 'USD' }) }));
  assert.throws(() => closeDay({ query: (...args) => ({ ...query(...args), total: { paid_orders: 2 } }) }));
});
