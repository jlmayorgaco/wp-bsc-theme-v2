'use strict';
// BSC-11/12. Read-only daily close. No state changes, recipients or notification transports.
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const path = require('node:path');

function shift(day, offset) {
  const t = Date.parse(day + 'T00:00:00Z');
  if (!/^20\d\d-\d\d-\d\d$/.test(day) || !Number.isFinite(t) || new Date(t).toISOString().slice(0, 10) !== day) {
    throw Error('Fecha inválida. Usa AAAA-MM-DD.');
  }
  return new Date(t + offset * 86400000).toISOString().slice(0, 10);
}

function fetchReport(name, from, to, page) {
  const args = ['-NoProfile', '-NoLogo', '-NonInteractive', '-File', path.join(__dirname, 'bsc-report.ps1'), name];
  if (from) args.push('-From', from, '-To', to);
  if (page) args.push('-Page', String(page));
  try {
    return JSON.parse(execFileSync('powershell.exe', args, {
      encoding: 'utf8', windowsHide: true, timeout: 65000, stdio: ['ignore', 'pipe', 'pipe'],
    }).replace(/^\uFEFF/, ''));
  } catch {
    throw Error('No se pudo leer el informe ' + name + '. Verifica BSC MCP y las fechas.');
  }
}

function checked(response, from, to) {
  if (response?.currency !== 'COP' || !['-05:00', 'America/Bogota'].includes(response.timezone)
      || response.from !== from || response.to !== to || !Number.isFinite(Date.parse(response.generated_at))) {
    throw Error('Corte incompatible. Revisa fechas, hora de Colombia y moneda.');
  }
  return response;
}

function count(value) {
  if (!Number.isSafeInteger(value) || value < 0) throw Error('Conteo ausente o inválido.');
  return value;
}

function sales(r) {
  if (!r.channels || typeof r.channels !== 'object' || !r.total) throw Error('Faltan totales por canal.');
  if (Object.values(r.channels).reduce((s, row) => s + count(row.paid_orders), 0) !== count(r.total.paid_orders)) {
    throw Error('Los canales no concilian con los cobros.');
  }
  const { paid_orders: paid, gross, refunds, net } = r.channels.web ?? { paid_orders: 0, gross: 0, refunds: 0, net: 0 };
  if (![gross, refunds, net].every(Number.isFinite) || gross < 0 || refunds < 0 || Math.abs(gross - refunds - net) > 0.01) {
    throw Error('Importes inconsistentes.');
  }
  return { paid: count(paid), gross, refunds, net, average_ticket: paid ? Math.round(gross / paid) : null };
}

function snapshot(day, query) {
  const receipts = checked(query('sales', day, day), day, day);
  const funnel = checked(query('funnel', day, day), day, day);
  const daily = funnel.daily?.[day];
  if (!funnel.web || typeof funnel.web !== 'object') throw Error('Falta el desglose web.');
  const orders = Object.values(funnel.web.outcome || {}).reduce((sum, row) => sum + count(row.created), 0);
  return {
    day, sales: sales(receipts), orders_created: orders,
    activity: daily ? {
      views: count(daily.view_item), additions: count(daily.add_to_cart), checkouts: count(daily.begin_checkout),
    } : null,
    as_of: [receipts.generated_at, funnel.generated_at],
  };
}

const states = ['matched_paid', 'approved_not_recorded', 'multiple_approved', 'mismatch', 'declined',
  'pending', 'voided', 'error', 'no_id', 'unknown'];
function reconcile(day, query) {
  const totals = Object.fromEntries(states.map(key => [key, 0]));
  let orders = 0, incomplete = 0, retries = 0;
  // Stay within the shared per-minute query budget. Never present a truncated sum.
  for (let page = 1; page <= 40; page++) {
    const r = checked(query('reconciliation', day, day, page), day, day);
    if (r.page !== page || r.scope !== 'known_web_order_transactions_only' ||
        states.reduce((s, key) => s + count(r.totals?.[key]), 0) !== count(r.orders)) {
      throw Error('Página de conciliación inconsistente.');
    }
    for (const key of states) totals[key] += r.totals[key];
    orders += r.orders;
    incomplete += count(r.incomplete);
    retries += count(r.retries);
    if (r.next_page === null) return { orders, totals, incomplete, retries };
    if (r.next_page !== page + 1) throw Error('Secuencia de páginas incorrecta.');
  }
  throw Error('La conciliación supera el límite diario de este cliente.');
}

// These are investigation thresholds, never a diagnosis or an instruction to contact a buyer.
function alerts(today, prior, check, previous = null, ga = null, partial = false) {
  const active = new Set();
  const activity = today.activity;
  if (!activity && !partial) active.add('activity_missing');
  else if (activity && !partial) {
    if (activity.checkouts >= 10 && !today.orders_created) active.add('checkouts_without_order');
    if (prior.activity?.views >= 100 && activity.views < prior.activity.views * 0.3) active.add('view_drop');
    if (activity.views >= 100 && !activity.additions) active.add('no_additions');
  }
  if (ga && !partial) {
    if (ga.begin_checkout >= 10 && ga.checkout_error >= 5) active.add('checkout_errors');
    if (ga.checkout_accepted >= 5 && !ga.wompi_step) active.add('no_widget_signals');
  }
  if (!check || check.incomplete || check.totals.unknown) active.add('provider_incomplete');
  if (check) {
    const t = check.totals;
    if (t.approved_not_recorded || t.multiple_approved || t.mismatch || t.voided) active.add('payment_review');
    if (check.orders >= 5 && t.no_id / check.orders >= 0.6) active.add('many_without_id');
    if (check.orders >= 5 && t.declined + t.error >= check.orders * 0.5) active.add('payment_failures');
  }
  if (previous && (previous.day !== today.day || !Array.isArray(previous.alerts?.active))) {
    throw Error('El corte anterior debe corresponder a la misma fecha.');
  }
  const last = new Set(previous?.alerts?.active || []);
  const resolved = [...last].filter(key => !partial && !active.has(key) &&
    (ga || !['checkout_errors', 'no_widget_signals'].includes(key)) &&
    (activity || !['view_drop', 'checkouts_without_order', 'no_additions'].includes(key)) &&
    (!active.has('provider_incomplete') || !['payment_review', 'many_without_id', 'payment_failures'].includes(key)));
  return {
    active: [...active], new: [...active].filter(key => !last.has(key)), resolved,
    notifications_sent: 0,
  };
}

function closeDay({ query = fetchReport, day, goal, previous, analytics } = {}) {
  const status = query('status');
  if (!status.read_only || !['-05:00', 'America/Bogota'].includes(status.timezone) || status.currency !== 'COP') {
    throw Error('Se requiere la tienda colombiana en modo de solo lectura.');
  }
  const current = status.generated_at.slice(0, 10);
  day ||= shift(current, -1);
  if (shift(day, 0) > current) throw Error('No se permiten cortes futuros.');
  if (goal != null && (!Number.isSafeInteger(goal) || goal <= 0)) throw Error('Meta en COP inválida.');
  const today = snapshot(day, query);
  const prior = snapshot(shift(day, -7), query);
  const start = day.slice(0, 8) + '01';
  const month = sales(checked(query('sales', start, day), start, day));
  let ga = null;
  let comparison = null;
  if (analytics) {
    const entries = analytics.daily?.filter(row => row.date === day);
    if (entries?.length !== 1) throw Error('El informe GA4 debe contener un único registro para el día.');
    const names = ['begin_checkout', 'form_validated', 'checkout_accepted', 'wompi_step', 'checkout_error', 'purchase'];
    ga = Object.fromEntries(names.map(name => [name, count(entries[0].counts?.[name])]));
    // Separate event counts from server observations. No attempt to join people or orders.
    const classified = entries[0].checkout_error_coverage?.classified;
    const compare = (events, server) => ({ events, server, difference: server == null ? null : events - server });
    comparison = {
      checkout_starts: compare(ga.begin_checkout, today.activity?.checkouts ?? null),
      orders_created: compare(ga.checkout_accepted, today.orders_created),
      web_payments: compare(ga.purchase, today.sales.paid),
      errors_classified: classified == null ? null : count(classified),
      errors_unclassified: classified == null || classified > ga.checkout_error ? null : ga.checkout_error - classified,
    };
  }
  let wompi = null;
  try { wompi = reconcile(day, query); } catch { /* Report missing coverage rather than zero payments. */ }
  return {
    day, generated_at: status.generated_at, currency: 'COP', partial_day: day === current,
    web: today, previous_week: prior, net_change: today.sales.net - prior.sales.net,
    month_to_date: { start, ...month, gap: goal ? Math.max(0, goal - month.net) : null },
    wompi, ga4: ga, ga4_comparison: comparison, alerts: alerts(today, prior, wompi, previous, ga, day === current),
    coverage: 'Actividad agregada, no sesiones. Cobros por fecha de pago, devoluciones por fecha propia. Wompi por creación del pedido y solo IDs conocidos. No incluye enlaces independientes.',
  };
}

if (require.main === module) {
  try {
    const [day, goal, previous] = process.argv.slice(2);
    const read = file => file ? JSON.parse(readFileSync(file, 'utf8').replace(/^\uFEFF/, '')) : null;
    console.log(JSON.stringify(closeDay({
      day, goal: goal ? Number(goal) : undefined, previous: read(previous), analytics: read(process.env.BSC_GA4_DAILY_FILE),
    }), null, 2));
  } catch (error) {
    console.error(error instanceof SyntaxError ? 'Informe anterior inválido.' : error.message);
    process.exitCode = 1;
  }
}
module.exports = { closeDay, reconcile, alerts, shift, fetchReport, checked, sales };
