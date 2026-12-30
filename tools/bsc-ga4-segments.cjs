'use strict';
// Read-only GA4 aggregate segments. Never request user, transaction, or URL dimensions.
const events = [
  'page_view', 'view_item', 'add_to_cart', 'begin_checkout', 'form_validated',
  'checkout_accepted', 'wompi_step', 'checkout_error', 'purchase',
];
const campaignVariants = ['compacta', 'habitual'];
const campaignValues = {
  sessionManualSource: 'instagram',
  sessionManualMedium: 'social',
  sessionManualCampaignName: 'bsc_ficha',
};
const dimensionAllow = {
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
  defaultChannelGroup: new Map([
    ...['Direct', 'Organic Search', 'Paid Search', 'Organic Social', 'Paid Social', 'Referral', 'Email',
      'Display', 'Video', 'Affiliates', 'Organic Shopping', 'Paid Shopping', 'Cross-network', 'SMS', 'Mobile Push'].map(value => [value.toLowerCase(), value]),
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
  return data?.metadata?.subjectToThresholding || data?.metadata?.dataLossFromOtherRow
    || data?.metadata?.samplingMetadatas?.length ? 'partial' : 'available';
}

function validRows(data, dimensionNames) {
  return data?.dimensionHeaders?.map(d => d.name).join() === dimensionNames.join()
    && data?.metricHeaders?.map(d => d.name).join() === 'eventCount'
    && Array.isArray(data.rows ?? []) && (data.rowCount ?? 0) === (data.rows?.length ?? 0);
}

function aggregateRows(data, dimension, _days, { eventsAllowed = events, allowedValues = dimensionAllow[dimension] } = {}) {
  if (!validRows(data, [dimension, 'eventName'])) throw Error('La respuesta agregada de GA4 tiene columnas inesperadas.');
  if (!data.rows.length) return { coverage: metadataState(data) === 'partial' ? 'partial' : 'no_data', segments: [], excluded_rows: 0 };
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
  const segments = Array.from(grouped, ([segment, counts]) => ({
    segment,
    counts: partial ? counts : counts,
  }));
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
  const allowedEvents = ['page_view', 'view_item', 'add_to_cart', 'begin_checkout', 'form_validated', 'checkout_accepted', 'wompi_step', 'checkout_error', 'purchase'];
  const dimensions = ['sessionManualAdContent', 'eventName'];
  if (!validRows(data, dimensions)) throw Error('La respuesta agregada de campaña de GA4 tiene columnas inesperadas.');
  if (!data.rows.length) {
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
  if (typeof value !== 'string' || value.length > 50 || !/^[A-Za-z][A-Za-z0-9._-]{0,49}$/.test(value)) return false;
  return !/^(?:ORD(?:ER)?|TXN?|PAY|USER|CUS(?:TOMER)?|CLIENT|INVOICE)/i.test(value)
    && !/^(?:[A-F0-9]{24,}|\d{8,})$/i.test(value);
}

function aggregateItems(data) {
  const itemEvents = ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'];
  if (!validRows(data, ['itemId', 'eventName'])) throw Error('La respuesta agregada de producto de GA4 tiene columnas inesperadas.');
  if (!data.rows.length) return { coverage: metadataState(data) === 'partial' ? 'partial' : 'no_data', items: [], excluded_rows: 0 };
  const grouped = new Map();
  let excluded = 0;
  for (const row of data.rows) {
    const itemId = row.dimensionValues?.[0]?.value;
    const event = row.dimensionValues?.[1]?.value;
    const value = safeCount(row.metricValues?.[0]?.value);
    if (!safeItemId(itemId) || !itemEvents.includes(event) || value === null) {
      excluded++;
      continue;
    }
    if (!grouped.has(itemId)) grouped.set(itemId, Object.fromEntries(itemEvents.map(name => [name, 0])));
    grouped.get(itemId)[event] += value;
  }
  const partial = metadataState(data) === 'partial';
  if (partial) {
    for (const [itemId, counts] of grouped) {
      for (const event of itemEvents) {
        if (!data.rows.some(row => row.dimensionValues?.[0]?.value === itemId && row.dimensionValues?.[1]?.value === event
          && safeItemId(itemId) && safeCount(row.metricValues?.[0]?.value) !== null)) counts[event] = null;
      }
    }
  }
  return { coverage: partial ? 'partial' : (grouped.size ? 'available' : 'no_data'), items: Array.from(grouped, ([item_id, counts]) => ({ item_id, counts })), excluded_rows: excluded };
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
  const [device, browser, channel, campaignResult, itemResult] = await Promise.all([
    oneDimension('deviceCategory'), oneDimension('browser'), oneDimension('defaultChannelGroup'),
    query('instagram campaign', {
      dimensions: [{ name: 'sessionManualAdContent' }, { name: 'eventName' }],
      dimensionFilter: { andGroup: { expressions: [
        ...Object.entries(campaignValues).map(([fieldName, value]) => ({ filter: { fieldName, stringFilter: { value, matchType: 'EXACT', caseSensitive: false } } })),
        { filter: { fieldName: 'sessionManualAdContent', inListFilter: { values: campaignVariants, caseSensitive: true } } },
        { filter: { fieldName: 'eventName', inListFilter: { values: events, caseSensitive: true } } },
      ] } },
    }),
    query('item id', {
      dimensions: [{ name: 'itemId' }, { name: 'eventName' }],
      dimensionFilter: { filter: { fieldName: 'eventName', inListFilter: { values: ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'], caseSensitive: true } } },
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
    ...[device, browser, channel].map(report => report.coverage), campaign.coverage, items.coverage,
  ];
  const notes = [];
  notes.push('Solo incluye eventos que GA4 recibió; ausencia de fila no mide visitas sin consentimiento ni pérdida de etiqueta.');
  if ([device, browser, channel, campaign, items].some(report => report.coverage === 'partial')) {
    notes.push('GA4 indica umbral, agrupación u otro recorte; los conteos ausentes se conservan como null.');
  }
  if (campaign.coverage === 'no_data') notes.push('No hay cobertura observada para las dos variantes exactas de la campaña Instagram solicitada.');
  if (items.coverage === 'no_data') notes.push('No hay itemId de producto público elegible en el período.');
  if (metadata.includes('unavailable')) notes.push('Una o más dimensiones no estuvieron disponibles; consulta sus estados de cobertura.');
  return { date_range: { start: startDate, end: endDate }, device, browser, channel, instagram_campaign: campaign, items, notes };
}

module.exports = { daysEnding, readSegments, aggregateRows, aggregateInstagram, aggregateItems, safeItemId };
