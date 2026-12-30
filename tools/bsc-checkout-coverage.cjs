'use strict';
// BSC-09. Compare daily totals only. Do not join orders to browser activity.
const { runDaily, daysEnding } = require('./bsc-ga4-daily.cjs');
const { closeDay } = require('./bsc-daily-close.cjs');

const stages = ['form_validation', 'city_load', 'shipping', 'order_review', 'order_submission',
  'gateway_unavailable', 'wompi_load_error', 'wompi_unavailable', 'wompi_open_error', 'wompi_timeout'];
const outcomes = ['matched_paid', 'approved_not_recorded', 'multiple_approved', 'mismatch',
  'declined', 'pending', 'voided', 'error', 'no_id', 'unknown'];

function count(value) {
  if (!Number.isSafeInteger(value) || value < 0) throw Error('Conteo inválido o ausente.');
  return value;
}

function coverage(analytics, close) {
  const [day] = daysEnding(close.day, 1);
  const entries = analytics.daily.filter(row => row.date === day);
  if (entries.length !== 1) throw Error('Se necesita un corte de GA4 para la fecha de cierre.');
  const { counts, checkout_errors_by_stage: detail } = entries[0];
  const total = count(counts.checkout_error);
  if (detail != null && (typeof detail !== 'object' || Array.isArray(detail)
      || Object.keys(detail).some(key => !stages.includes(key)))) throw Error('Etapa de error desconocida.');
  const found = stages.filter(key => Object.hasOwn(detail ?? {}, key));
  const classified = found.length ? count(found.reduce((sum, key) => sum + count(detail[key]), 0)) : null;
  const status = classified === null ? 'unavailable' : classified > total ? 'inconsistent'
    : classified < total ? 'partial' : 'complete';
  const compare = (name, server) => {
    const events = count(counts[name]);
    return { events, server: server == null ? null : count(server), difference: server == null ? null : events - server };
  };
  const provider = close.wompi;
  let wompi = null;
  if (provider) {
    const totals = Object.fromEntries(outcomes.map(key => [key, count(provider.totals[key])]));
    if (Object.values(totals).reduce((a, b) => a + b, 0) !== count(provider.orders)) {
      throw Error('Los resultados de Wompi no coinciden con el número de pedidos.');
    }
    wompi = { orders: provider.orders, totals, incomplete: count(provider.incomplete), retries: count(provider.retries) };
  }
  return {
    day, partial_day: close.partial_day, ga4_warnings: analytics.notes?.length ?? 0,
    checkout_starts: compare('begin_checkout', close.web.activity?.checkouts),
    orders_created: compare('checkout_accepted', close.web.orders_created),
    web_payments: compare('purchase', close.web.sales.paid),
    checkout_errors: {
      total, status, classified,
      unclassified: classified === null || classified > total ? null : total - classified,
      stages: classified === null ? null : Object.fromEntries(found.map(key => [key, detail[key]])),
    },
    widget_events: count(counts.wompi_step), wompi,
    scope: [
      'GA4 cuenta eventos observados con permiso. El servidor cuenta inicios, pedidos por creación y pagos web por fecha de pago.',
      'Las etapas de error describen el navegador. Una etapa ausente no demuestra que no hubiera errores.',
      'Wompi agrupa pedidos por creación y transacciones conocidas. Un intento del módulo no equivale a un cobro.',
      'Las diferencias no identifican personas ni atribuyen un fallo. Revisar la cobertura y los avisos de GA4 antes de interpretar el día.',
    ],
  };
}

async function run(day) {
  daysEnding(day, 1);
  const analytics = await runDaily([day, '1']);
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
