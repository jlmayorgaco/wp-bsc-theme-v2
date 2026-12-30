'use strict';
// Read-only GA4 aggregate segments. Never request user, transaction, or URL dimensions.
const { observations } = require('./bsc-ga4-daily.cjs');
const campaignEvents = [
  'page_view', 'view_item', 'add_to_cart', 'begin_checkout', 'form_validated',
  'checkout_accepted', 'wompi_step', 'checkout_error', 'purchase',
];
const events = [...campaignEvents, 'whatsapp_click', ...observations];
const campaignVariants = ['compacta', 'habitual'];
const campaignValues = {
  sessionManualSource: 'instagram',
  sessionManualMedium: 'social',
  sessionManualCampaignName: 'bsc_ficha',
};
const dimensionAllow = {
  sessionSource: new Map([
    ['(direct)', 'direct'], ['(not set)', 'not_set'], ['google', 'google'], ['bing', 'bing'],
    ['instagram', 'instagram'], ['ig', 'instagram'], ['instagram.com', 'instagram'], ['l.instagram.com', 'instagram'],
    ['facebook', 'facebook'], ['facebook.com', 'facebook'], ['l.facebook.com', 'facebook'], ['fb', 'facebook'],
    ['whatsapp', 'whatsapp'], ['wa.me', 'whatsapp'], ['tiktok', 'tiktok'], ['tiktok.com', 'tiktok'],
  ]),
  deviceCategory: new Map([
    ['desktop', 'desktop'], ['mobile', 'mobile'], ['tablet', 'tablet'], ['smart tv', 'smart_tv'],
    ['(not set)', 'not_set'],
  ]),
  browser: new Map([
    ['chrome', 'Chrome'], ['safari', 'Safari'], ['safari (in-app)', 'Safari (in-app)'],
    ['android webview', 'Android Webview'], ['samsung internet', 'Samsung Internet'],
    ['edge', 'Edge'], ['firefox', 'Firefox'], ['opera', 'Opera'], ['android browser', 'Android Browser'],
    ['internet explorer', 'Internet Explorer'], ['(not set)', 'not_set'],
  ]),
  sessionDefaultChannelGroup: new Map([
    ...['Direct', 'Organic Search', 'Paid Search', 'Organic Social', 'Paid Social', 'Referral', 'Email',
      'Display', 'Video', 'Unassigned', 'Paid Video', 'Organic Video', 'Audio', 'Paid Other', 'Affiliates', 'Organic Shopping', 'Paid Shopping', 'Cross-network', 'SMS', 'Mobile Push'].map(value => [value.toLowerCase(), value]),
    ['(not set)', 'not_set'],
  ]),
};

function daysEnding(end, count = 7) {
  const day = new Date(end + 'T00:00:00Z');
  if (!/^\d{4}-\d\d-\d\d$/.test(end) || !Number.isFinite(day.valueOf()) || day.toISOString().slice(0, 10) !== end) {
    throw Error('La fecha final debe existir y usar AAAA-MM-DD.');
  }
  if (!Number.isInteger(count) || count < 1 || count > 90) throw Error('Usa entre 1 y 90 días.');
  return [new Date(day.valueOf() - (count - 1) * 86400000).toISOString().slice(0, 10), end];
}

function safeCount(value) {
  return /^\d+$/.test(value || '') && Number.isSafeInteger(Number(value)) ? Number(value) : null;
}

function metadataState(data) {
  return (data?.metadata?.timeZone && data.metadata.timeZone !== 'America/Bogota')
    || data?.metadata?.dataTruncationReasons?.length || data?.metadata?.subjectToThresholding || data?.metadata?.dataLossFromOtherRow
    || data?.metadata?.samplingMetadatas?.length ? 'partial' : 'available';
}

function validRows(data, dimensionNames, metricNames = ['eventCount']) {
  return data?.dimensionHeaders?.map(d => d.name).join() === dimensionNames.join()
    && data?.metricHeaders?.map(d => d.name).join() === metricNames.join()
    && Array.isArray(data.rows ?? []) && (data.rowCount ?? 0) === (data.rows?.length ?? 0);
}

function aggregateRows(data, dimension, _days, { eventsAllowed = events, allowedValues = dimensionAllow[dimension] } = {}) {
  if (!validRows(data, [dimension, 'eventName'])) throw Error('La respuesta agregada de GA4 tiene columnas inesperadas.');
  if (!data.rows?.length) return { coverage: metadataState(data) === 'partial' ? 'partial' : 'no_data', segments: [], excluded_rows: 0 };
  const grouped = new Map();
  let excluded = 0;
  for (const row of data.rows) {
    const raw = row.dimensionValues?.[0]?.value;
    const event = row.dimensionValues?.[1]?.value;
    const value = safeCount(row.metricValues?.[0]?.value);
    const key = allowedValues?.get(String(raw || '').toLowerCase());
    if (!key || !eventsAllowed.includes(event) || value === null) {
      excluded++;
      continue;
    }
    if (!grouped.has(key)) grouped.set(key, Object.fromEntries(eventsAllowed.map(name => [name, 0])));
    grouped.get(key)[event] += value;
  }
  const partial = metadataState(data) === 'partial';
  const segments = Array.from(grouped, ([segment, counts]) => ({ segment, counts }));
  // GA4 omits zero rows. A clean nonempty report implies zero only within that report; thresholded/partial reports do not.
  if (partial) {
    for (const entry of segments) {
      for (const event of eventsAllowed) {
        if (!data.rows.some(row => allowedValues.get(String(row.dimensionValues?.[0]?.value || '').toLowerCase()) === entry.segment
          && row.dimensionValues?.[1]?.value === event)) entry.counts[event] = null;
      }
    }
  }
  return { coverage: partial ? 'partial' : (segments.length ? 'available' : 'no_data'), segments, excluded_rows: excluded };
}

function aggregateInstagram(data) {
  const allowedEvents = campaignEvents;
  const dimensions = ['sessionManualAdContent', 'eventName'];
  if (!validRows(data, dimensions)) throw Error('La respuesta agregada de campaña de GA4 tiene columnas inesperadas.');
  if (!data.rows?.length) {
    const partial = metadataState(data) === 'partial';
    return {
      coverage: partial ? 'partial' : 'no_data', campaign: campaignValues,
      variants: partial ? campaignVariants.map(variant => ({ variant, counts: Object.fromEntries(allowedEvents.map(event => [event, null])) })) : [],
    };
  }
  const byVariant = new Map(campaignVariants.map(variant => [variant, Object.fromEntries(allowedEvents.map(event => [event, 0]))]));
  let excluded = 0;
  for (const row of data.rows) {
    const variant = row.dimensionValues?.[0]?.value;
    const event = row.dimensionValues?.[1]?.value;
    const value = safeCount(row.metricValues?.[0]?.value);
    if (!campaignVariants.includes(variant) || !allowedEvents.includes(event) || value === null) {
      excluded++;
      continue;
    }
    byVariant.get(variant)[event] += value;
  }
  const partial = metadataState(data) === 'partial';
  const hasAcceptedRow = data.rows.some(row => campaignVariants.includes(row.dimensionValues?.[0]?.value)
    && allowedEvents.includes(row.dimensionValues?.[1]?.value) && safeCount(row.metricValues?.[0]?.value) !== null);
  if (!hasAcceptedRow) return { coverage: 'no_data', campaign: campaignValues, variants: [], excluded_rows: excluded };
  const variants = Array.from(byVariant, ([variant, counts]) => ({
    variant,
    counts: partial ? Object.fromEntries(allowedEvents.map(event => [event,
      data.rows.some(row => row.dimensionValues?.[0]?.value === variant && row.dimensionValues?.[1]?.value === event
        && safeCount(row.metricValues?.[0]?.value) !== null) ? counts[event] : null])) : counts,
  }));
  return { coverage: partial ? 'partial' : 'available', campaign: campaignValues, variants, excluded_rows: excluded };
}

function safeItemId(value) {
  // Storefront sends a catalog SKU or a WooCommerce product ID. Drop arbitrary labels.
  return typeof value === 'string' && /^(?:BSC:[A-Z0-9_-]{1,12}:\d{1,6}|BSC-[A-Z0-9_-]{1,30}|[1-9]\d{0,5})$/i.test(value);
}

// GA4 item reports count units, not occurrences of a web event. Never mix the two.
const itemMetrics = ['itemsViewed', 'itemsAddedToCart', 'itemsCheckedOut', 'itemsPurchased'];

function aggregateItems(data) {
  if (!validRows(data, ['itemId'], itemMetrics)) throw Error('Las columnas de producto no corresponden a unidades de GA4.');
  const items = [];
  let excluded = 0;
  const seen = new Set();
  for (const row of data.rows || []) {
    const id = row.dimensionValues?.[0]?.value;
    if (!safeItemId(id)) { excluded++; continue; }
    const values = row.metricValues?.map(m => safeCount(m.value));
    if (seen.has(id) || values?.length !== itemMetrics.length || values.includes(null)) {
      throw Error('El desglose de producto contiene filas duplicadas o incompletas.');
    }
    seen.add(id);
    items.push({ item_id: id, units: Object.fromEntries(itemMetrics.map((metric, i) => [metric, values[i]])) });
  }
  const coverage = metadataState(data) === 'partial' ? 'partial' : (items.length ? 'available' : 'no_data');
  return { coverage, items, excluded_rows: excluded };
}

async function readSegments({ property, token, end, count = 7, request = fetch }) {
  if (!/^[1-9]\d{0,18}$/.test(property || '')) throw Error('Configura BSC_GA4_PROPERTY_ID con el ID numérico.');
  if (!token || /\s/.test(token)) throw Error('Falta un token OAuth de lectura en BSC_GA4_ACCESS_TOKEN.');
  const [startDate, endDate] = daysEnding(end, count);
  const endpoint = 'https://analyticsdata.googleapis.com/v1beta/properties/' + property + ':runReport';
  const headers = { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' };
  const common = { dateRanges: [{ startDate, endDate }], metrics: [{ name: 'eventCount' }], limit: '2000' };
  async function query(name, body) {
    try {
      const response = await request(endpoint, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(25000), headers,
        body: JSON.stringify({ ...common, ...body }),
      });
      if (!response.ok) return { error: 'unavailable' };
      const data = await response.json();
      return data && typeof data === 'object' ? { data } : { error: 'unavailable' };
    } catch {
      return { error: 'unavailable' };
    }
  }
  async function oneDimension(dimension) {
    const result = await query(dimension, {
      dimensions: [{ name: dimension }, { name: 'eventName' }],
      dimensionFilter: { filter: { fieldName: 'eventName', inListFilter: { values: events, caseSensitive: true } } },
    });
    if (result.error) return { coverage: 'unavailable', segments: [] };
    try { return aggregateRows(result.data, dimension, [startDate, endDate]); }
    catch { return { coverage: 'unavailable', segments: [] }; }
  }
  const [device, browser, channel, source, campaignResult, itemResult] = await Promise.all([
    oneDimension('deviceCategory'), oneDimension('browser'), oneDimension('sessionDefaultChannelGroup'), oneDimension('sessionSource'),
    query('instagram campaign', {
      dimensions: [{ name: 'sessionManualAdContent' }, { name: 'eventName' }],
      dimensionFilter: { andGroup: { expressions: [
        ...Object.entries(campaignValues).map(([fieldName, value]) => ({ filter: { fieldName, stringFilter: { value, matchType: 'EXACT', caseSensitive: false } } })),
        { filter: { fieldName: 'sessionManualAdContent', inListFilter: { values: campaignVariants, caseSensitive: true } } },
        { filter: { fieldName: 'eventName', inListFilter: { values: campaignEvents, caseSensitive: true } } },
      ] } },
    }),
    query('item id', {
      limit: '10000',
      dimensions: [{ name: 'itemId' }], metrics: itemMetrics.map(name => ({ name })),
    }),
  ]);
  let campaign = { coverage: 'unavailable', campaign: campaignValues, variants: [] };
  if (campaignResult.data) {
    try { campaign = aggregateInstagram(campaignResult.data); } catch { /* Optional segment */ }
  }
  let items = { coverage: 'unavailable', items: [] };
  if (itemResult.data) {
    try { items = aggregateItems(itemResult.data); } catch { /* Optional segment */ }
  }
  const metadata = [
    ...[device, browser, channel, source].map(report => report.coverage), campaign.coverage, items.coverage,
  ];
  const notes = ['El canal corresponde a la sesión. El desglose por producto cuenta unidades y no eventos.'];
  notes.push('Solo incluye eventos recibidos por GA4. La falta de una fila puede deberse al consentimiento o a la etiqueta.');
  if (metadata.includes('partial')) {
    notes.push('GA4 indica umbral, agrupación u otro recorte; los conteos ausentes se conservan como null.');
  }
  if (campaign.coverage === 'no_data') notes.push('No hay cobertura observada para las dos variantes exactas de la campaña Instagram solicitada.');
  if (items.coverage === 'no_data') notes.push('No hay unidades observadas para identificadores de catálogo admitidos en el período.');
  if (metadata.includes('unavailable')) notes.push('Una o más dimensiones no estuvieron disponibles; consulta sus estados de cobertura.');
  return { date_range: { start: startDate, end: endDate }, device, browser, channel, source, instagram_campaign: campaign, items, notes };
}

module.exports = { daysEnding, readSegments, aggregateRows, aggregateInstagram, aggregateItems, safeItemId };
