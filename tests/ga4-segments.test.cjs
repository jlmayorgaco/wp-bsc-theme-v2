'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { daysEnding, readSegments, aggregateRows, aggregateInstagram, aggregateItems, safeItemId } = require('../tools/bsc-ga4-segments.cjs');

const base = { property: '12345', token: 'synthetic-token', end: '2026-01-02', count: 2 };
function fixture(dimensions, rows = [], metadata = {}) {
  return {
    dimensionHeaders: dimensions.map(name => ({ name })),
    metricHeaders: [{ name: 'eventCount' }], rowCount: rows.length, rows,
    metadata,
  };
}
function row(...dimensions) {
  const metric = dimensions.pop();
  return { dimensionValues: dimensions.map(value => ({ value })), metricValues: [{ value: String(metric) }] };
}

const itemMetrics = ['itemsViewed', 'itemsAddedToCart', 'itemsCheckedOut', 'itemsPurchased'];
function itemReport(values = []) {
  const rows = values.map(([id, ...units]) => ({
    dimensionValues: [{ value: id }], metricValues: units.map(n => ({ value: String(n) })),
  }));
  return { ...fixture(['itemId'], rows), metricHeaders: itemMetrics.map(name => ({ name })) };
}

test('date range rejects invalid dates and caps report windows', () => {
  assert.deepEqual(daysEnding('2026-01-02', 2), ['2026-01-01', '2026-01-02']);
  assert.throws(() => daysEnding('2026-02-30'));
  assert.throws(() => daysEnding('2026-01-02', 91));
});

test('device, browser, and channel reports keep aggregate counts and suppress unknown text', () => {
  const device = aggregateRows(fixture(['deviceCategory', 'eventName'], [
    row('Mobile', 'page_view', 11), row('Mobile', 'add_to_cart', 3), row('Private Device Name', 'purchase', 4),
    row('Mobile', 'catalog_load_error', 2),
  ]), 'deviceCategory', []);
  assert.deepEqual(device.segments, [{ segment: 'mobile', counts: { page_view: 11, view_item: 0, add_to_cart: 3,
    begin_checkout: 0, form_validated: 0, checkout_accepted: 0, wompi_step: 0, checkout_error: 0, purchase: 0,
    whatsapp_click: 0, view_promotion: 0, select_promotion: 0, search_no_results: 0, back_in_stock_request: 0,
    search_result_select: 0, search_suggestions_error: 0, catalog_filter_apply: 0, catalog_sort_change: 0,
    catalog_no_results: 0, catalog_load_error: 2, product_option_select: 0, product_option_required: 0,
    cart_add_error: 0, coupon_result: 0 } }]);
  assert.equal(device.excluded_rows, 1);
  assert.doesNotMatch(JSON.stringify(device), /Private Device Name/);

  const browser = aggregateRows(fixture(['browser', 'eventName'], [row('Safari (in-app)', 'begin_checkout', 5)]), 'browser', []);
  assert.equal(browser.segments[0].segment, 'Safari (in-app)');
  const channel = aggregateRows(fixture(['sessionDefaultChannelGroup', 'eventName'], [row('Organic Social', 'page_view', 7)]), 'sessionDefaultChannelGroup', []);
  assert.equal(channel.segments[0].segment, 'Organic Social');
});

test('zero counts are distinct from absent coverage and thresholded rows stay null', () => {
  const clean = aggregateRows(fixture(['deviceCategory', 'eventName'], [row('Mobile', 'page_view', 4)]), 'deviceCategory', []);
  assert.equal(clean.coverage, 'available');
  assert.equal(clean.segments[0].counts.purchase, 0);
  const missing = aggregateRows(fixture(['deviceCategory', 'eventName']), 'deviceCategory', []);
  assert.deepEqual(missing, { coverage: 'no_data', segments: [], excluded_rows: 0 });
  const thresholded = aggregateRows(fixture(['deviceCategory', 'eventName'], [row('Mobile', 'page_view', 4)], { subjectToThresholding: true }), 'deviceCategory', []);
  assert.equal(thresholded.coverage, 'partial');
  assert.equal(thresholded.segments[0].counts.purchase, null);
  assert.equal(thresholded.segments[0].counts.page_view, 4);
});

test('Instagram A/B query output contains only the exact campaign and two variants', () => {
  const result = aggregateInstagram(fixture(['sessionManualAdContent', 'eventName'], [
    row('compacta', 'page_view', 20), row('compacta', 'begin_checkout', 4), row('habitual', 'page_view', 18),
    row('habitual', 'purchase', 2), row('another', 'page_view', 500),
  ]));
  assert.deepEqual(result.campaign, {
    sessionManualSource: 'instagram', sessionManualMedium: 'social', sessionManualCampaignName: 'bsc_ficha',
  });
  assert.equal(result.coverage, 'available');
  assert.deepEqual(result.variants, [
    { variant: 'compacta', counts: { page_view: 20, view_item: 0, add_to_cart: 0, begin_checkout: 4,
      form_validated: 0, checkout_accepted: 0, wompi_step: 0, checkout_error: 0, purchase: 0 } },
    { variant: 'habitual', counts: { page_view: 18, view_item: 0, add_to_cart: 0, begin_checkout: 0,
      form_validated: 0, checkout_accepted: 0, wompi_step: 0, checkout_error: 0, purchase: 2 } },
  ]);
  assert.equal(result.excluded_rows, 1);
});

test('item query retains only public-shaped item IDs and never exports URL, contact, or transaction-like strings', () => {
  assert.equal(safeItemId('BSC-ABC123'), true);
  assert.equal(safeItemId('BSC:SK:123'), true);
  assert.equal(safeItemId('12345'), true);
  assert.equal(safeItemId('Free.Text'), false);
  for (const value of ['ana@example.invalid', 'https://private.invalid/?key=x', 'ORD-123456', 'TX-123456', 'user1234', '12345678']) {
    assert.equal(safeItemId(value), false);
  }
  const result = aggregateItems(itemReport([
    ['BSC-ABC123', 9, 3, 2, 1], ['ana@example.invalid', 1, 1, 0, 0], ['https://private.invalid/?key=x', 2, 1, 0, 0],
    ['ORD-123456', 2, 1, 0, 0], ['user1234', 2, 1, 0, 0],
  ]));
  assert.deepEqual(result.items, [{ item_id: 'BSC-ABC123', units: { itemsViewed: 9, itemsAddedToCart: 3, itemsCheckedOut: 2, itemsPurchased: 1 } }]);
  assert.throws(() => aggregateItems(itemReport([['12345', 1, 1]])), /incompletas/);
  assert.throws(() => aggregateItems(itemReport([['12345', 2, 1, 0, 0], ['12345', 1, 1, 0, 0]])), /duplicadas/);
  assert.throws(() => aggregateItems(fixture(['itemId', 'eventName'])), /unidades/);
  assert.equal(result.excluded_rows, 4);
  assert.doesNotMatch(JSON.stringify(result), /ana@|https:|ORD-123456|user1234|key=x/);
});

test('Google may omit rows completely when a dimension has no traffic', () => {
  const empty = dimensions => ({ ...fixture(dimensions), rows: undefined, rowCount: undefined });
  assert.equal(aggregateInstagram(empty(['sessionManualAdContent', 'eventName'])).coverage, 'no_data');
  assert.equal(aggregateItems({ ...itemReport(), rows: undefined, rowCount: undefined }).coverage, 'no_data');
  assert.equal(aggregateRows(empty(['browser', 'eventName']), 'browser').coverage, 'no_data');
});

test('readSegments sends only allowlisted aggregate dimensions, metrics, dates, and exact Instagram filters', async () => {
  const requests = [];
  const reportFor = body => {
    const dimensions = body.dimensions.map(({ name }) => name);
    if (dimensions[0] === 'deviceCategory') return fixture(dimensions, [row('Mobile', 'page_view', 10)]);
    if (dimensions[0] === 'browser') return fixture(dimensions, [row('Chrome', 'page_view', 10)]);
    if (dimensions[0] === 'sessionDefaultChannelGroup') return fixture(dimensions, [row('Organic Social', 'page_view', 10)]);
    if (dimensions[0] === 'sessionSource') return fixture(dimensions, [
      row('l.instagram.com', 'purchase', 1), row('ig', 'purchase', 1), row('private@example.invalid', 'purchase', 2),
    ]);
    if (dimensions[0] === 'sessionManualAdContent') return fixture(dimensions, [row('compacta', 'page_view', 8), row('habitual', 'page_view', 7)]);
    return itemReport([['BSC-ABC123', 4, 1, 1, 0]]);
  };
  const result = await readSegments({ ...base, request: async (url, options) => {
    requests.push({ url, options, body: JSON.parse(options.body) });
    return { ok: true, json: async () => reportFor(JSON.parse(options.body)) };
  } });
  assert.equal(requests.length, 6);
  assert.equal(result.date_range.start, '2026-01-01');
  for (const { url, options, body } of requests) {
    assert.equal(url, 'https://analyticsdata.googleapis.com/v1beta/properties/12345:runReport');
    assert.equal(options.method, 'POST');
    assert.equal(options.redirect, 'error');
    if (body.dimensions[0].name === 'itemId') {
      assert.deepEqual(body.dimensions, [{ name: 'itemId' }]);
      assert.equal(body.dimensionFilter, undefined);
      assert.deepEqual(body.metrics.map(m => m.name), itemMetrics);
    } else assert.equal(body.metrics[0].name, 'eventCount');
    assert.deepEqual(body.dateRanges, [{ startDate: '2026-01-01', endDate: '2026-01-02' }]);
    assert.doesNotMatch(options.body, /synthetic-token|clientId|userId|transactionId|pageLocation|fullPageUrl/);
  }
  const campaignRequest = requests.find(({ body }) => body.dimensions[0].name === 'sessionManualAdContent').body;
  const expressions = campaignRequest.dimensionFilter.andGroup.expressions;
  assert.ok(expressions.some(({ filter }) => filter.fieldName === 'sessionManualSource' && filter.stringFilter.value === 'instagram'));
  assert.ok(expressions.some(({ filter }) => filter.fieldName === 'sessionManualMedium' && filter.stringFilter.value === 'social'));
  assert.ok(expressions.some(({ filter }) => filter.fieldName === 'sessionManualCampaignName' && filter.stringFilter.value === 'bsc_ficha'));
  assert.ok(expressions.some(({ filter }) => filter.fieldName === 'sessionManualAdContent'
    && filter.inListFilter.values.join() === 'compacta,habitual'));
  assert.equal(result.channel.segments[0].segment, 'Organic Social');
  assert.equal(result.source.segments[0].segment, 'instagram');
  assert.equal(result.source.segments[0].counts.purchase, 2);
  assert.equal(result.source.excluded_rows, 1);
  assert.doesNotMatch(JSON.stringify(result), /private@example/);
  assert.equal(result.instagram_campaign.variants[0].variant, 'compacta');
  assert.equal(result.items.items[0].item_id, 'BSC-ABC123');
  assert.doesNotMatch(JSON.stringify(result), /synthetic-token|transactionId|clientId|pageLocation/);
});

test('unsupported optional reports preserve coverage state without exposing API error bodies', async () => {
  const result = await readSegments({ ...base, request: async (_url, options) => {
    const dimensions = JSON.parse(options.body).dimensions.map(({ name }) => name);
    if (dimensions[0] === 'deviceCategory') return { ok: true, json: async () => fixture(dimensions) };
    return { ok: false, status: 400, json: async () => ({ error: 'private error detail' }) };
  } });
  assert.equal(result.device.coverage, 'no_data');
  assert.equal(result.browser.coverage, 'unavailable');
  assert.equal(result.channel.coverage, 'unavailable');
  assert.equal(result.instagram_campaign.coverage, 'unavailable');
  assert.equal(result.items.coverage, 'unavailable');
  assert.doesNotMatch(JSON.stringify(result), /private error detail/);
});

test('invalid property or token fails before any request and transport errors stay sanitized', async () => {
  let calls = 0;
  const request = async () => { calls++; throw Error('synthetic-token and private body'); };
  await assert.rejects(readSegments({ ...base, property: '123/456', request }), /ID numérico/);
  await assert.rejects(readSegments({ ...base, token: '', request }), /OAuth/);
  assert.equal(calls, 0);
  const result = await readSegments({ ...base, request });
  assert.equal(calls, 6);
  assert.equal(result.device.coverage, 'unavailable');
  assert.doesNotMatch(JSON.stringify(result), /synthetic-token|private body/);
});
