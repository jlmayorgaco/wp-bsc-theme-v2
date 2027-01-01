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

// Only aggregate delivery diagnostics from BSC MCP. An HTTP acknowledgement
// does not establish that an event was processed or attributed in GA4.
function delivery(source, paid) {
  if (!source) return null;
  const names = ['accepted', 'unconfirmed', 'no_context', 'ineligible', 'unverified',
    'no_consent', 'revoked', 'no_receipt', 'no_client', 'no_stream', 'storage_error'];
  const result = {};
  for (const event of ['purchase', 'refund']) {
    const row = source[event];
    if (!row || !names.every(key => Number.isSafeInteger(row[key]) && row[key] >= 0)) return null;
    result[event] = Object.fromEntries(names.map(key => [key, row[key]]));
  }
  return Object.values(result.purchase).reduce((sum, n) => sum + n, 0) === paid ? result : null;
}

function snapshot(day, query) {
  const receipts = checked(query('sales', day, day), day, day);
  const funnel = checked(query('funnel', day, day), day, day);
  const daily = funnel.daily?.[day];
  if (!funnel.web || typeof funnel.web !== 'object') throw Error('Falta el desglose web.');
  const orders = Object.values(funnel.web.outcome || {}).reduce((sum, row) => sum + count(row.created), 0);
  const web = sales(receipts);
  return {
    day, sales: web, orders_created: orders, ga4_delivery: delivery(receipts.ga4_delivery, web.paid),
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
  let attempts = Object.fromEntries(['APPROVED', 'DECLINED', 'PENDING', 'VOIDED', 'ERROR',
    'unavailable', 'mismatch', 'payment_link'].map(key => [key, 0]));
  let orders = 0, incomplete = 0, retries = 0;
  // Stay within the shared per-minute query budget. Never present a truncated sum.
  for (let page = 1; page <= 40; page++) {
    const r = checked(query('reconciliation', day, day, page), day, day);
    if (r.page !== page || r.scope !== 'known_web_order_transactions_only' ||
        states.reduce((s, key) => s + count(r.totals?.[key]), 0) !== count(r.orders)) {
      throw Error('Página de conciliación inconsistente.');
    }
    for (const key of states) totals[key] += r.totals[key];
    if (!r.attempts) attempts = null;
    if (attempts) {
      for (const key of Object.keys(attempts)) attempts[key] = count(attempts[key] + count(r.attempts[key]));
    }
    orders += r.orders;
    incomplete += count(r.incomplete);
    retries += count(r.retries);
    if (r.next_page === null) return { orders, totals, attempts, incomplete, retries };
    if (r.next_page !== page + 1) throw Error('Secuencia de páginas incorrecta.');
  }
  throw Error('La conciliación supera el límite diario de este cliente.');
}

// These are investigation thresholds, never a diagnosis or an instruction to contact a buyer.
function alerts(today, prior, check, previous = null, ga = null, partial = false, comparison = null) {
  const active = new Set();
  const activity = today.activity;
  if (!activity && !partial) active.add('activity_missing');
  else if (activity && !partial) {
    if (activity.checkouts >= 10 && !today.orders_created) active.add('checkouts_without_order');
    if (prior.activity?.views >= 100 && activity.views < prior.activity.views * 0.3) active.add('view_drop');
    if (activity.views >= 100 && !activity.additions) active.add('no_additions');
  }
  const usable = ga && (!comparison || comparison.coverage === 'available');
  if (ga && !usable && !partial) active.add('analytics_incomplete');
  if (usable && !partial) {
    if (ga.begin_checkout >= 10 && ga.checkout_error >= 5) active.add('checkout_errors');
    if (ga.begin_checkout >= 10 && !ga.form_validated) active.add('no_form_validations');
    if (ga.form_validated >= 5 && !ga.checkout_accepted) active.add('no_order_acceptances');
    if (ga.checkout_accepted >= 5 && !ga.wompi_step) active.add('no_widget_signals');
    if (comparison?.delivery_status === 'different') active.add('purchase_delivery_gap');
  }
  const sent = today.ga4_delivery?.purchase;
  // A missing receipt or client blocks server delivery even with consent. Neither
  // implies a failed payment, and explicit opt-outs should never trigger this alert.
  if (!partial && sent && (sent.no_context || sent.no_receipt || sent.no_client
      || sent.unverified || sent.unconfirmed || sent.no_stream || sent.storage_error)) {
    active.add('delivery_unverified');
  }
  if (!check || check.incomplete || check.totals.unknown) active.add('provider_incomplete');
  if (check) {
    const t = check.totals;
    if (t.approved_not_recorded || t.multiple_approved || t.mismatch || t.voided) active.add('payment_review');
    if (check.orders >= 5 && t.no_id / check.orders >= 0.6) active.add('many_without_id');
    if (check.orders >= 5 && t.declined + t.error >= check.orders * 0.5) active.add('payment_failures');
  }
  if (previous && (previous.day !== today.day || !Array.isArray(previous.alerts?.active)
      || !Array.isArray(previous.alerts.unobserved ?? []))) {
    throw Error('El corte anterior debe corresponder a la misma fecha.');
  }
  // Missing evidence suspends resolution across repeated reports, even when
  // several successive reads fail. Do not echo arbitrary keys from a file.
  const observable = {
    activity_missing: true, view_drop: activity && prior.activity,
    checkouts_without_order: activity, no_additions: activity,
    analytics_incomplete: ga, checkout_errors: usable, no_form_validations: usable,
    no_order_acceptances: usable, no_widget_signals: usable,
    purchase_delivery_gap: comparison?.delivery_status === 'aligned', delivery_unverified: sent,
    provider_incomplete: true, payment_review: !active.has('provider_incomplete'),
    many_without_id: !active.has('provider_incomplete'), payment_failures: !active.has('provider_incomplete'),
  };
  const last = new Set([...(previous?.alerts?.active ?? []), ...(previous?.alerts?.unobserved ?? [])]
    .filter(key => typeof key === 'string' && Object.hasOwn(observable, key)));
  const inactive = [...last].filter(key => !active.has(key));
  const resolved = inactive.filter(key => !partial && observable[key]);
  return {
    active: [...active], new: [...active].filter(key => !last.has(key)), resolved,
    unobserved: inactive.filter(key => !resolved.includes(key)),
    notifications_sent: 0,
  };
}

function compare(events, server, coverage) {
  return {
    events: coverage === 'no_data' ? null : count(events), server: server == null ? null : count(server),
    difference: server == null || coverage !== 'available' ? null : events - server,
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
    const coverage = entries[0].coverage ?? (Object.values(ga).some(Boolean) ? 'available' : 'no_data');
    if (!['available', 'partial', 'no_data', 'incompatible'].includes(coverage)) throw Error('Cobertura GA4 desconocida.');
    const accepted = today.ga4_delivery?.purchase.accepted ?? null;
    const deliveryStatus = accepted == null || coverage !== 'available' ? 'unavailable'
      : day > shift(current, -3) ? 'processing'
      : accepted === 0 ? 'no_server_delivery' : accepted === ga.purchase ? 'aligned' : 'different';
    comparison = {
      coverage, delivery_status: deliveryStatus, http_accepted: accepted,
      checkout_starts: compare(ga.begin_checkout, today.activity?.checkouts, coverage),
      orders_created: compare(ga.checkout_accepted, today.orders_created, coverage),
      web_payments: compare(ga.purchase, today.sales.paid, coverage),
      errors_classified: classified == null ? null : count(classified),
      errors_unclassified: classified == null || classified > ga.checkout_error ? null : ga.checkout_error - classified,
    };
  }
  let wompi = null;
  try { wompi = reconcile(day, query); } catch { /* Report missing coverage rather than zero payments. */ }
  return {
    day, generated_at: status.generated_at, currency: 'COP', partial_day: day === current,
    web: today, previous_week: prior, net_change: today.sales.net - prior.sales.net,
    checkout_volume: day === current ? 'partial' : !today.activity ? 'unavailable' : today.activity.checkouts < 10 ? 'low' : 'sufficient',
    month_to_date: { start, ...month, gap: goal ? Math.max(0, goal - month.net) : null },
    wompi, ga4: ga, ga4_comparison: comparison, alerts: alerts(today, prior, wompi, previous, ga, day === current, comparison),
    coverage: 'Actividad agregada, no sesiones. Cobros por fecha de pago, devoluciones por fecha propia. Wompi por creación del pedido y solo IDs conocidos. No incluye enlaces independientes.',
  };
}

if (require.main === module) {
  try {
    const [day, goal, previous] = process.argv.slice(2);
    const read = file => file ? JSON.parse(readFileSync(file, 'utf8').replace(/^\uFEFF/, '')) : null;
    console.log(JSON.stringify(closeDay({
      day, goal: goal && goal !== '-' ? Number(goal) : undefined, previous: read(previous), analytics: read(process.env.BSC_GA4_DAILY_FILE),
    }), null, 2));
  } catch (error) {
    console.error(error instanceof SyntaxError ? 'Informe anterior inválido.' : error.message);
    process.exitCode = 1;
  }
}
module.exports = { closeDay, reconcile, alerts, shift, fetchReport, checked, sales, compare, delivery };
