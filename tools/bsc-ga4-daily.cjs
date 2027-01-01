'use strict';
// Read-only Google Analytics Data API. Reports aggregate event counts, never user or transaction identifiers.
const observations = [
  'view_promotion', 'select_promotion', 'search_no_results', 'back_in_stock_request',
  'search_result_select', 'search_suggestions_error', 'catalog_filter_apply', 'catalog_sort_change',
  'catalog_no_results', 'catalog_load_error', 'product_option_select', 'product_option_required',
  'cart_add_error', 'coupon_result',
];
const { spec, places } = require('../js/analytics-journey.js');
const journey = Object.keys(spec);
const events = [
  'page_view', 'view_item_list', 'select_item', 'view_item', 'add_to_cart', 'remove_from_cart', 'view_cart',
  'begin_checkout', 'add_shipping_info', 'add_payment_info', 'form_validated', 'checkout_accepted',
  'wompi_step', 'checkout_error', 'purchase', 'refund', 'whatsapp_click', ...observations, ...journey,
];
const checkoutErrorStages = [
  'form_validation', 'gateway_unavailable', 'city_load', 'shipping', 'order_review', 'order_submission',
  'wompi_timeout', 'wompi_load_error', 'wompi_unavailable', 'wompi_open_error',
];
const widgetStages = ['wompi_opening', 'wompi_waiting', 'wompi_web_checkout', 'wompi_closed',
  'wompi_return', 'wompi_check_status'];

function daysEnding(end, count = 7) {
  const day = new Date(end + 'T00:00:00Z');
  if (!/^\d{4}-\d\d-\d\d$/.test(end) || !Number.isFinite(day.valueOf()) || day.toISOString().slice(0, 10) !== end) {
    throw Error('La fecha final debe existir y usar AAAA-MM-DD.');
  }
  if (!Number.isInteger(count) || count < 1 || count > 90) throw Error('Usa entre 1 y 90 días.');
  return Array.from({ length: count }, (_, i) =>
    new Date(day.valueOf() - (count - i - 1) * 86400000).toISOString().slice(0, 10));
}

function report(data, days, stageData = null) {
  if (data?.dimensionHeaders?.map(d => d.name).join() !== 'date,eventName'
    || data?.metricHeaders?.map(d => d.name).join() !== 'eventCount'
    || !Array.isArray(data.rows ?? []) || (data.rowCount ?? 0) !== (data.rows?.length ?? 0)) {
    throw Error('La respuesta de Google está incompleta o tiene otras columnas.');
  }
  const byDay = new Map(days.map(date => [date, Object.fromEntries(events.map(name => [name, 0]))]));
  for (const row of data.rows ?? []) {
    const [date, event] = row.dimensionValues.map(d => d.value);
    const key = date.replace(/^(\d{4})(\d{2})(\d{2})$/, '$1-$2-$3');
    const value = row.metricValues[0].value;
    if (!byDay.has(key) || !events.includes(event) || !/^\d+$/.test(value) || !Number.isSafeInteger(Number(value))) {
      throw Error('Datos de evento inesperados. Revisa la consulta.');
    }
    byDay.get(key)[event] += Number(value);
  }
  const errorsByDay = new Map(days.map(date => [date, {}]));
  const widgetByDay = new Map(days.map(date => [date, {}]));
  let hasStageBreakdown = false;
  if (stageData) {
    if (stageData?.dimensionHeaders?.map(d => d.name).join() !== 'date,eventName,customEvent:checkout_stage'
      || stageData?.metricHeaders?.map(d => d.name).join() !== 'eventCount'
      || !Array.isArray(stageData.rows ?? []) || (stageData.rowCount ?? 0) !== (stageData.rows?.length ?? 0)) {
      throw Error('La respuesta de etapas de error de Google está incompleta o tiene otras columnas.');
    }
    for (const row of stageData.rows ?? []) {
      const [date, event, stage] = row.dimensionValues.map(d => d.value);
      const key = date.replace(/^(\d{4})(\d{2})(\d{2})$/, '$1-$2-$3');
      const value = row.metricValues[0].value;
      const isError = event === 'checkout_error' && checkoutErrorStages.includes(stage);
      const isWidget = event === 'wompi_step' && widgetStages.includes(stage);
      if (!errorsByDay.has(key) || !(isError || isWidget)
        || !/^\d+$/.test(value) || !Number.isSafeInteger(Number(value))) {
        throw Error('Datos de etapa de error inesperados. Revisa la consulta.');
      }
      const detail = (isError ? errorsByDay : widgetByDay).get(key);
      detail[stage] = (detail[stage] || 0) + Number(value);
      if (isError) hasStageBreakdown = true;
    }
  }
  const notes = [];
  if (!hasStageBreakdown) notes.push('checkout_error se cuenta de forma agregada; GA4 no entregó un desglose utilizable por checkout_stage.');
  const partial = meta => Boolean(meta?.subjectToThresholding || meta?.dataLossFromOtherRow
    || meta?.samplingMetadatas?.length || meta?.dataTruncationReasons?.length);
  const wrongZone = meta => Boolean(meta?.timeZone && meta.timeZone !== 'America/Bogota');
  if (partial(data.metadata) || partial(stageData?.metadata)) {
    notes.push('Google indica umbrales, agrupación o muestreo. La cobertura puede ser parcial.');
  }
  if (wrongZone(data.metadata) || wrongZone(stageData?.metadata)) {
    notes.push('Revisa la zona horaria de la propiedad antes de comparar con pedidos en Colombia.');
  }
  const daily = Array.from(byDay, ([date, counts]) => {
    const checks = [];
    if (!counts.page_view) checks.push('Sin vistas registradas. Revisar tráfico, etiquetas y consentimiento.');
    if (counts.page_view && !counts.view_item && !counts.view_item_list && !counts.add_to_cart && !counts.begin_checkout && !counts.purchase) {
      checks.push('Vistas sin actividad comercial registrada. Comprobar con una visita consentida.');
    }
    if (counts.begin_checkout && !counts.purchase) checks.push('Inicio de pago sin compra observada ese día. Contrastar con WooCommerce.');
    if (counts.begin_checkout > counts.form_validated) checks.push('Conteo diario: hay más inicios de checkout que validaciones locales. Revisar consentimiento y errores del formulario.');
    if (counts.form_validated > counts.checkout_accepted) checks.push('Conteo diario: hay más validaciones que aceptaciones de WooCommerce. Contrastar errores y pedidos creados.');
    if (counts.checkout_error) checks.push('Revisar errores al enviar pedidos y estados de Wompi.');
    const stages = errorsByDay.get(date);
    const detail = Object.keys(stages).length ? stages : null;
    const classified = detail ? Object.values(detail).reduce((sum, value) => sum + value, 0) : null;
    const remaining = classified === null || classified > counts.checkout_error ? null : counts.checkout_error - classified;
    if (classified > counts.checkout_error) checks.push('El desglose supera al total de errores. Repetir ambas lecturas del día.');
    if (remaining > 0) checks.push('Hay errores sin etapa identificada. La cobertura es parcial.');
    const coverage = wrongZone(data.metadata) ? 'incompatible' : partial(data.metadata) ? 'partial'
      : Object.values(counts).some(Boolean) ? 'available' : 'no_data';
    const steps = widgetByDay.get(date);
    return { date, counts, coverage, stages_partial: partial(stageData?.metadata) || wrongZone(stageData?.metadata),
      widget_by_stage: Object.keys(steps).length ? steps : null, checkout_errors_by_stage: detail,
      checkout_error_coverage: { classified, unclassified: remaining }, checks };
  });
  return { notes, daily };
}

async function readDaily({ property, token, end, count, request = fetch }) {
  if (!/^[1-9]\d{0,18}$/.test(property || '')) throw Error('Configura BSC_GA4_PROPERTY_ID con el ID numérico.');
  if (!token || /\s/.test(token)) throw Error('Falta un token OAuth de lectura en BSC_GA4_ACCESS_TOKEN.');
  const days = daysEnding(end, count);
  let response;
  const baseBody = {
    dateRanges: [{ startDate: days[0], endDate: days.at(-1) }],
    dimensions: [{ name: 'date' }, { name: 'eventName' }], metrics: [{ name: 'eventCount' }],
    dimensionFilter: { filter: { fieldName: 'eventName', inListFilter: { values: events, caseSensitive: true } } },
    limit: String(Math.max(events.length, checkoutErrorStages.length) * days.length),
  };
  try {
    response = await request('https://analyticsdata.googleapis.com/v1beta/properties/' + property + ':runReport', {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(25000),
      headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' },
      body: JSON.stringify(baseBody),
    });
  } catch {
    throw Error('Google Analytics no respondió. Verifica la conexión.');
  }
  if (!response.ok) throw Error('Google Analytics respondió HTTP ' + response.status + '. Revisa API, acceso y vigencia de OAuth.');
  let data;
  try { data = await response.json(); } catch { throw Error('Respuesta de Google no legible.'); }
  let stageData = null;
  try {
    const stageResponse = await request('https://analyticsdata.googleapis.com/v1beta/properties/' + property + ':runReport', {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(25000),
      headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' },
      body: JSON.stringify({
        ...baseBody,
        dimensions: [{ name: 'date' }, { name: 'eventName' }, { name: 'customEvent:checkout_stage' }],
        dimensionFilter: { andGroup: { expressions: [
          { filter: { fieldName: 'eventName', inListFilter: { values: ['checkout_error', 'wompi_step'], caseSensitive: true } } },
          { filter: { fieldName: 'customEvent:checkout_stage', inListFilter: { values: [...checkoutErrorStages, ...widgetStages], caseSensitive: true } } },
        ] } },
      }),
    });
    if (stageResponse.ok) {
      const candidate = await stageResponse.json();
      if (Array.isArray(candidate.rows) && candidate.rows.length) stageData = candidate;
    }
    // A missing/unregistered custom dimension is an optional diagnostic gap; keep the aggregate report usable.
  } catch { /* Optional stage detail must never block the aggregate funnel. */ }
  return report(data, days, stageData);
}

async function runDaily(args = process.argv.slice(2), env = process.env) {
  // Allow two full days after the report closes before comparing it with cash receipts.
  const defaultEnd = new Date(Date.now() - (3 * 24 + 5) * 3600000).toISOString().slice(0, 10);
  const end = args[0] || defaultEnd;
  const count = Number(args[1] || 7);
  daysEnding(end, count);
  if (args.length > 3 || (args[2] && args[2] !== '--segments')) throw Error('Uso: fecha final, días y --segments opcional.');
  const auth = env.BSC_GA4_PROPERTY_ID || env.BSC_GA4_ACCESS_TOKEN
    ? { property: env.BSC_GA4_PROPERTY_ID, token: env.BSC_GA4_ACCESS_TOKEN }
    : await require('./bsc-ga4-connect.cjs').session();
  const daily = await readDaily({ ...auth, end, count });
  if (args[2] === '--segments') {
    const { readSegments } = require('./bsc-ga4-segments.cjs');
    daily.breakdown = await readSegments({ ...auth, end, count });
  }
  return daily;
}

module.exports = { daysEnding, report, readDaily, runDaily, observations, journey, spec, places, checkoutErrorStages, widgetStages };

if (require.main === module) {
  runDaily().then(result => console.log(JSON.stringify(result, null, 2))).catch(error => {
    console.error(error.message);
    process.exitCode = 1;
  });
}
