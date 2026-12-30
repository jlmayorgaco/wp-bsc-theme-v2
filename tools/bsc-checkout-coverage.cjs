'use strict';
// BSC-09. Compare daily totals only. Do not join orders to browser activity.
const { runDaily, daysEnding, checkoutErrorStages: stages, widgetStages } = require('./bsc-ga4-daily.cjs');
const { closeDay, compare, delivery } = require('./bsc-daily-close.cjs');

const outcomes = ['matched_paid', 'approved_not_recorded', 'multiple_approved', 'mismatch',
  'declined', 'pending', 'voided', 'error', 'no_id', 'unknown'];

function count(value) {
  if (!Number.isSafeInteger(value) || value < 0) throw Error('Conteo inválido o ausente.');
  return value;
}

function attribution(breakdown, day) {
  if (!breakdown) return null;
  if (breakdown.date_range?.start !== day || breakdown.date_range?.end !== day) {
    throw Error('Las dimensiones deben corresponder al mismo día.');
  }
  const result = {};
  for (const key of ['device', 'browser', 'source', 'channel', 'instagram_campaign', 'items']) {
    const group = breakdown[key];
    const rows = key === 'items' ? group?.items : key === 'instagram_campaign' ? group?.variants : group?.segments;
    const valid = ['available', 'partial', 'no_data'].includes(group?.coverage) && Array.isArray(rows);
    const status = valid ? group.coverage : 'unavailable';
    let observed = null;
    if (valid && status !== 'no_data') {
      for (const row of rows) {
        if (['not_set', 'Unassigned'].includes(row.segment)) continue;
        const value = key === 'items' ? row.units?.itemsPurchased : row.counts?.purchase;
        if (value != null) observed = count((observed ?? 0) + count(value));
      }
    }
    result[key] = { status, observed, excluded_rows: valid ? count(group.excluded_rows ?? 0) : null };
  }
  return result;
}

function coverage(analytics, close) {
  const [day] = daysEnding(close.day, 1);
  const entries = analytics.daily.filter(row => row.date === day);
  if (entries.length !== 1) throw Error('Se necesita un corte de GA4 para la fecha de cierre.');
  const { counts, checkout_errors_by_stage: detail, widget_by_stage: steps, stages_partial: partial } = entries[0];
  const quality = entries[0].coverage ?? 'available';
  if (!['available', 'partial', 'no_data', 'incompatible'].includes(quality)) throw Error('Cobertura GA4 desconocida.');
  const missing = quality === 'no_data';
  const deliveryStatus = close.ga4_comparison?.delivery_status;
  const total = count(counts.checkout_error);
  if (detail != null && (typeof detail !== 'object' || Array.isArray(detail)
      || Object.keys(detail).some(key => !stages.includes(key)))) throw Error('Etapa de error desconocida.');
  const found = stages.filter(key => Object.hasOwn(detail ?? {}, key));
  const classified = found.length ? count(found.reduce((sum, key) => sum + count(detail[key]), 0)) : null;
  const status = classified === null ? 'unavailable' : classified > total ? 'inconsistent'
    : classified < total || partial ? 'partial' : 'complete';
  const widgetTotal = count(counts.wompi_step);
  if (steps != null && (typeof steps !== 'object' || Array.isArray(steps)
      || Object.keys(steps).some(key => !widgetStages.includes(key)))) throw Error('Paso de Wompi desconocido.');
  const widget = Object.fromEntries(widgetStages.filter(key => Object.hasOwn(steps ?? {}, key))
    .map(key => [key, count(steps[key])]));
  const classifiedSteps = count(Object.values(widget).reduce((sum, n) => sum + n, 0));
  const provider = close.wompi;
  let wompi = null;
  if (provider) {
    const totals = Object.fromEntries(outcomes.map(key => [key, count(provider.totals[key])]));
    if (Object.values(totals).reduce((a, b) => a + b, 0) !== count(provider.orders)) {
      throw Error('Los resultados de Wompi no coinciden con el número de pedidos.');
    }
    const attempts = provider.attempts;
    const known = attempts ? count(['APPROVED', 'DECLINED', 'PENDING', 'VOIDED', 'ERROR']
      .reduce((n, key) => n + count(attempts[key]), 0)) : null;
    wompi = { orders: provider.orders, totals, incomplete: count(provider.incomplete), retries: count(provider.retries),
      known_transactions: known, linked_attempts: attempts ? count(attempts.payment_link) : null };
  }
  return {
    day, partial_day: close.partial_day, ga4_warnings: analytics.notes?.length ?? 0,
    ga4_coverage: quality,
    browser_events: Object.fromEntries(['page_view', 'view_item_list', 'select_item', 'view_item', 'add_to_cart',
      'view_cart', 'begin_checkout', 'add_shipping_info', 'add_payment_info', 'form_validated', 'checkout_accepted']
      .map(name => [name, missing || counts[name] == null ? null : count(counts[name])])),
    checkout_starts: compare(counts.begin_checkout, close.web.activity?.checkouts, quality),
    orders_created: compare(counts.checkout_accepted, close.web.orders_created, quality),
    web_payments: compare(counts.purchase, close.web.sales.paid, quality),
    server_delivery: delivery(close.web.ga4_delivery, close.web.sales.paid),
    delivery_status: ['aligned', 'different', 'processing', 'no_server_delivery'].includes(deliveryStatus) ? deliveryStatus : 'unavailable',
    attribution: attribution(analytics.breakdown, day),
    checkout_errors: {
      total: missing ? null : total, status, classified,
      unclassified: classified === null || classified > total ? null : total - classified,
      stages: classified === null ? null : Object.fromEntries(found.map(key => [key, detail[key]])),
    },
    widget_events: missing ? null : widgetTotal, widget_stages: Object.keys(widget).length ? widget : null,
    widget_coverage: !Object.keys(widget).length ? 'unavailable' : classifiedSteps > widgetTotal ? 'inconsistent'
      : classifiedSteps < widgetTotal || partial ? 'partial' : 'complete',
    wompi,
    scope: [
      'GA4 cuenta eventos observados con permiso. El servidor cuenta inicios, pedidos por creación y pagos web por fecha de pago.',
      'Las etapas de error describen el navegador. Una etapa ausente no demuestra que no hubiera errores.',
      'Wompi agrupa pedidos por creación y transacciones conocidas. Un intento del módulo no equivale a un cobro.',
      'La aceptación HTTP no acredita la recepción en GA4. Los totales por dimensión no prueban continuidad individual.',
      'Productos cuenta unidades. Campaña cubre solo las dos variantes configuradas de Instagram. Las demás dimensiones cuentan eventos de compra.',
      'Las diferencias no identifican personas ni atribuyen un fallo. Revisar la cobertura y los avisos de GA4 antes de interpretar el día.',
    ],
  };
}

async function run(day) {
  daysEnding(day, 1);
  const analytics = await runDaily([day, '1', '--segments']);
  const close = closeDay({ day, analytics });
  return coverage(analytics, close);
}

if (require.main === module) {
  run(process.argv[2]).then(result => console.log(JSON.stringify(result, null, 2))).catch(() => {
    console.error('No se pudo comparar el checkout. Comprueba fecha AAAA-MM-DD, GA4 y los informes de tienda.');
    process.exitCode = 1;
  });
}
module.exports = { coverage, run };
