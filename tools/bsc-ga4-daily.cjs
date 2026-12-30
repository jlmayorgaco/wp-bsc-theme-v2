'use strict';
// Read-only Google Analytics Data API. Reports aggregate event counts, never user or transaction identifiers.
const events = [
  'page_view', 'view_item_list', 'select_item', 'view_item', 'add_to_cart', 'remove_from_cart', 'view_cart',
  'begin_checkout', 'add_shipping_info', 'add_payment_info', 'form_validated', 'checkout_accepted',
  'wompi_step', 'checkout_error', 'purchase', 'refund', 'whatsapp_click',
];

function daysEnding(end, count = 7) {
  const day = new Date(end + 'T00:00:00Z');
  if (!/^\d{4}-\d\d-\d\d$/.test(end) || !Number.isFinite(day.valueOf()) || day.toISOString().slice(0, 10) !== end) {
    throw Error('La fecha final debe existir y usar AAAA-MM-DD.');
  }
  if (!Number.isInteger(count) || count < 1 || count > 90) throw Error('Usa entre 1 y 90 días.');
  return Array.from({ length: count }, (_, i) =>
    new Date(day.valueOf() - (count - i - 1) * 86400000).toISOString().slice(0, 10));
}

function report(data, days) {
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
  const notes = [];
  notes.push('checkout_error se cuenta de forma agregada por nombre de evento; este reporte no desglosa el parámetro checkout_stage.');
  if (data.metadata?.subjectToThresholding || data.metadata?.dataLossFromOtherRow || data.metadata?.samplingMetadatas?.length) {
    notes.push('Google indica umbrales, agrupación o muestreo. La cobertura puede ser parcial.');
  }
  if (data.metadata?.timeZone && data.metadata.timeZone !== 'America/Bogota') {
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
    if (counts.checkout_accepted > counts.wompi_step) checks.push('Conteo diario: hay más pedidos aceptados que pasos de Wompi. Revisar medios de pago y consentimiento.');
    if (counts.wompi_step > counts.purchase) checks.push('Conteo diario: hay más pasos de Wompi que compras observadas. Contrastar estado del proveedor y pago en WooCommerce.');
    if (counts.checkout_error) checks.push('Revisar errores al enviar pedidos y estados de Wompi.');
    return { date, counts, checks };
  });
  return { notes, daily };
}

async function readDaily({ property, token, end, count, request = fetch }) {
  if (!/^[1-9]\d{0,18}$/.test(property || '')) throw Error('Configura BSC_GA4_PROPERTY_ID con el ID numérico.');
  if (!token || /\s/.test(token)) throw Error('Falta un token OAuth de lectura en BSC_GA4_ACCESS_TOKEN.');
  const days = daysEnding(end, count);
  let response;
  try {
    response = await request('https://analyticsdata.googleapis.com/v1beta/properties/' + property + ':runReport', {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(25000),
      headers: { Authorization: 'Bearer ' + token, 'Content-Type': 'application/json' },
      body: JSON.stringify({
        dateRanges: [{ startDate: days[0], endDate: days.at(-1) }],
        dimensions: [{ name: 'date' }, { name: 'eventName' }], metrics: [{ name: 'eventCount' }],
        dimensionFilter: { filter: { fieldName: 'eventName', inListFilter: { values: events, caseSensitive: true } } },
        limit: '2000',
      }),
    });
  } catch {
    throw Error('Google Analytics no respondió. Verifica la conexión.');
  }
  if (!response.ok) throw Error('Google Analytics respondió HTTP ' + response.status + '. Revisa API, acceso y vigencia de OAuth.');
  let data;
  try { data = await response.json(); } catch { throw Error('Respuesta de Google no legible.'); }
  return report(data, days);
}

if (require.main === module) {
  // Allow two full days after the report closes before comparing it with cash receipts.
  const defaultEnd = new Date(Date.now() - (3 * 24 + 5) * 3600000).toISOString().slice(0, 10);
  readDaily({
    property: process.env.BSC_GA4_PROPERTY_ID, token: process.env.BSC_GA4_ACCESS_TOKEN,
    end: process.argv[2] || defaultEnd, count: Number(process.argv[3] || 7),
  }).then(result => console.log(JSON.stringify(result, null, 2))).catch(error => {
    console.error(error.message);
    process.exitCode = 1;
  });
}

module.exports = { daysEnding, report, readDaily };
