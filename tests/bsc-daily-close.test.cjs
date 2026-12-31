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
  assert.equal(now.checkout_volume, 'low');
  assert.deepEqual(now.alerts.active, []);
  assert.deepEqual(now.alerts.resolved, previous.alerts.active);
});
test('missing reports never become zero activity or a resolved payment', () => {
  const previous = closeDay({ query: fixture() });
  const r = closeDay({ query: fixture({ missing: true, offline: true }), previous });
  assert.equal(r.wompi, null);
  assert.equal(r.web.activity, null);
  assert.equal(r.checkout_volume, 'unavailable');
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

function observed({ coverage = 'available', begin = 10, valid = 0, accepted = 0, purchase = 0 } = {}) {
  return { daily: [{ date: day, coverage, counts: {
    begin_checkout: begin, form_validated: valid, checkout_accepted: accepted, wompi_step: 0, checkout_error: 0, purchase,
  } }] };
}

test('low volume, validation, order acceptance and GA4 outages have distinct outcomes', () => {
  const query = fixture({ low: true, paid: true });
  const close = options => closeDay({ query, analytics: observed(options) }).alerts.active;
  assert.deepEqual(close({ begin: 9 }), []);
  assert.deepEqual(close(), ['no_form_validations']);
  assert.deepEqual(close({ valid: 5 }), ['no_order_acceptances']);
  assert.deepEqual(close({ valid: 5, accepted: 5 }), ['no_widget_signals']);
  for (const coverage of ['no_data', 'partial', 'incompatible']) {
    const r = closeDay({ query, analytics: observed({ coverage }) });
    assert.deepEqual(r.alerts.active, ['analytics_incomplete']);
    assert.equal(r.ga4_comparison.web_payments.difference, null);
    if (coverage === 'no_data') assert.equal(r.ga4_comparison.web_payments.events, null);
  }
  assert.throws(() => close({ coverage: 'private' }));
});

test('uncertain alerts survive multiple outages without a second opening or false recovery', () => {
  const original = closeDay({ query: fixture(), analytics: observed() });
  const unavailable = fixture({ offline: true, missing: true });
  const first = closeDay({ query: unavailable, previous: original });
  const second = closeDay({ query: unavailable, previous: first });
  assert.deepEqual(second.alerts.unobserved, original.alerts.active);
  assert.deepEqual(second.alerts.new, []);
  assert.deepEqual(second.alerts.resolved, []);
  second.alerts.unobserved.push('private@example.invalid');
  const back = closeDay({ query: fixture(), analytics: observed(), previous: second });
  assert.deepEqual(back.alerts.new, []);
  assert.doesNotMatch(JSON.stringify(back), /private@example/);
  const healthy = closeDay({ query: fixture({ paid: true, low: true }), analytics: observed({ begin: 1 }), previous: second });
  assert.ok(original.alerts.active.every(key => healthy.alerts.resolved.includes(key)));
});

test('compare accepted HTTP deliveries only after processing, independently of consent and sales', () => {
  const base = fixture({ low: true, paid: true });
  const empty = { accepted: 0, unconfirmed: 0, no_context: 0, ineligible: 0, unverified: 0,
    no_consent: 0, revoked: 0, no_receipt: 0, no_client: 0, no_stream: 0, storage_error: 0 };
  const purchase = { ...empty, accepted: 1, no_consent: 1, email: 'private@example.invalid' };
  const query = (...args) => ({ ...base(...args), generated_at: '2026-03-04T08:00:00-05:00',
    ga4_delivery: { purchase, refund: { ...empty, revoked: 1 } } });
  const analytics = observed({ begin: 1 });
  const r = closeDay({ day, query, analytics });
  assert.equal(r.web.ga4_delivery.refund.revoked, 1);
  assert.equal(r.ga4_comparison.http_accepted, 1);
  assert.deepEqual(r.alerts.new, ['purchase_delivery_gap']);
  assert.doesNotMatch(JSON.stringify(r), /private@example/);
  const aligned = closeDay({ day, query, analytics: observed({ begin: 1, purchase: 1 }), previous: r });
  assert.deepEqual(aligned.alerts.resolved, ['purchase_delivery_gap']);
  assert.equal(aligned.ga4_comparison.web_payments.difference, -1);
  const recent = closeDay({ day, query: (...args) => ({ ...query(...args), generated_at: '2026-03-03T23:59:59-05:00' }), analytics });
  assert.equal(recent.ga4_comparison.delivery_status, 'processing');
  assert.deepEqual(recent.alerts.new, []);
  purchase.accepted = 0;
  assert.equal(closeDay({ day, query, analytics }).web.ga4_delivery, null);
  purchase.revoked = 1;
  assert.equal(closeDay({ day, query, analytics }).ga4_comparison.delivery_status, 'no_server_delivery');
  assert.deepEqual(closeDay({ day, query, analytics }).alerts.new, []);
  purchase.revoked = 0;
  for (const reason of ['no_context', 'no_receipt', 'no_client', 'no_stream', 'storage_error', 'unconfirmed', 'unverified']) {
    purchase[reason] = 1;
    const gap = closeDay({ day, query, analytics });
    assert.deepEqual(gap.alerts.new, ['delivery_unverified'], reason);
    assert.deepEqual(closeDay({ day, query, analytics, previous: gap }).alerts.new, []);
    assert.equal(gap.wompi.totals.matched_paid, 2);
    purchase[reason] = 0;
  }
  purchase.no_consent = 2;
  assert.deepEqual(closeDay({ day, query, analytics }).alerts.new, []);
});

test('known attempts, payment links and unique orders are distinct across reconciliation pages', () => {
  const base = fixture();
  const query = (...args) => ({ ...base(...args), attempts: { APPROVED: 1, DECLINED: 1, PENDING: 0,
    VOIDED: 0, ERROR: 0, unavailable: 0, mismatch: 0, payment_link: 1, free_text: 'private' } });
  const r = closeDay({ query }).wompi;
  assert.equal(r.orders, 2);
  assert.equal(r.attempts.APPROVED, 2);
  assert.equal(r.attempts.DECLINED, 2);
  assert.equal(r.attempts.payment_link, 2);
  assert.doesNotMatch(JSON.stringify(r), /private/);
  assert.equal(closeDay({ query: (...args) => args[3] === 2 ? base(...args) : query(...args) }).wompi.attempts, null);
});
