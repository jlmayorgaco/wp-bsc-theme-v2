const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Reportes de campañas y atención dentro de la aplicación de Chat BSC en wp-admin (BI11).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_BI11_SHOTS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return ${ME}; }
    function admin_url($p = '') { return 'https://example.invalid/wp-admin/' . $p; }
    function rest_url($p) { return 'https://example.invalid/wp-json/' . $p; }
    function wp_create_nonce($a) { return 'fixture-nonce'; }
    function wp_login_url($r = '') { return 'https://example.invalid/wp-login.php?redirect_to=' . rawurlencode($r); }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function get_terms($a) { return array(); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Domain/Assistant/Playbook', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function adminPage(content, { scripts = [], styles = [] } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css">${styles.map((s) => `<link rel="stylesheet" href="/theme/assets/css/${s}">`).join('')}</head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}
const ADMIN = [...ALL];
// Texto del servidor con marcas HTML: debe verse como texto, nunca interpretarse.
const EVIL = '<img src=x onerror="window.__xss=1">';

const CHATS = { whatsapp: 530, instagram: 310 };
const period = (over = {}) => ({ from: '2026-11-02', until: '2026-11-30', timezone: 'America/Bogota', days: 28, partial: false, complete_until: '2026-11-30 05:00:00.000000', ...over });
const fresh = (over = {}) => ({ as_of: '2026-12-20 15:00:00.000000', newest_fact_at: '2026-12-20 14:00:00.000000', lag_seconds: 3600, stale: false, ...over });
const wrap = (kind, data, over = {}) => ({ kind, period: period(), channels: ['instagram', 'whatsapp'], policy: { min_group: 5 }, freshness: fresh(), data, ...over });
const cell = (key, n, over = {}) => ({ key, n, suppressed: false, reason: null, ...over });
const sum = (channels) => channels.reduce((total, key) => total + CHATS[key], 0);

function service(channels) {
  const metric = (p50, p90) => ({
    total: { n: sum(channels), suppressed: false, samples: sum(channels), pending: 0, invalid: 0, p50_ms: p50, p90_ms: p90, percentile_reason: null },
    by_channel: channels.map((key) => ({ ...cell(key, CHATS[key]), samples: CHATS[key], pending: 0, invalid: 0, p50_ms: p50, p90_ms: p90, percentile_reason: null })),
    by_purpose: [{ ...cell('purchase', sum(channels) - 20), samples: sum(channels) - 20, p50_ms: p50, p90_ms: p90, percentile_reason: null }, { ...cell('support', 20, { n: null, suppressed: true, reason: 'small_group' }), samples: null, p50_ms: null, p90_ms: null, percentile_reason: 'small_group' }],
  });
  return wrap('service', { metrics: { first_useful: metric(60000, 600000), bot: metric(5000, 20000), handoff: metric(120000, 900000), resolution: metric(3600000, 7200000) } }, { channels });
}
function hours(channels) {
  const n = sum(channels);
  return wrap('hours', {
    denominators: { days: 28, weekday_days: [{ key: 'd1', days: 4 }], partial_weeks: false, complete_until: '2026-11-30 05:00:00.000000' },
    starts: { total: { n, suppressed: false }, by_channel: [], by_hour: [{ ...cell('h10', 120), per_day_milli: 4286 }, { ...cell('h15', null, { suppressed: true, reason: 'small_group' }), per_day_milli: null }], by_weekday: [{ ...cell('d1', 200), days: 4, per_day_milli: 50000 }, { ...cell('d7', 12), days: 4, per_day_milli: 3000 }] },
    payments: { total: { n: Math.round(n / 4), suppressed: false }, by_hour: [{ ...cell('h15', 30), per_day_milli: 1071 }], by_weekday: [] },
  }, { channels });
}
function products(channels) {
  return wrap('products', {
    skus: [
      { sku: 'v101', suppressed: false, sold_units: 7, refunded_units: 1, net_units: 6, asked: 3, missed: 0, money: [{ currency: 'COP', net_minor: 5000000 }, { currency: 'USD', net_minor: 5000 }] },
      { sku: 'p22', suppressed: true, sold_units: null, refunded_units: null, net_units: null, asked: null, missed: null, money: [] },
    ],
    totals: { events: 26, suppressed: false, money: [{ currency: 'COP', net_minor: 17400000, net_units: 23 }] },
  }, { channels });
}
function comments(channels) {
  return wrap('comments', {
    created: { total: { n: 13, suppressed: false }, by_channel: channels.map((key) => cell(key, key === 'whatsapp' ? 7 : 6)), by_topic: [cell('price', 5), cell('stock', null, { suppressed: true, reason: 'small_group' })] },
    replies: [cell('team', 6), cell('public', 4)],
    deleted: { total: { n: 8, suppressed: false }, by_channel: channels.map((key) => cell(key, 4)) },
  }, { channels });
}
function campaigns() {
  const ad = (id, camp, spend, orders, net, roas, reason, extra = {}) => ({ ad_id: id, campaign_id: camp, currency: 'COP', spend_minor: spend, orders, paid_minor: net, refunded_minor: net === null ? null : 0, net_minor: net, roas_milli: roas, roas_reason: reason, assists: 0, first_source: orders, channels: ['whatsapp'], suppressed: false, ...extra });
  return wrap('campaigns', {
    ads: [ad('444', 'c444', 10000000, 7, 70000000, 7000, null), ad('555', 'c555', null, 6, 30000000, null, 'no_data'), ad('111', 'c111', 20000000, null, null, null, 'suppressed', { suppressed: true })],
    campaigns: [],
    totals: [{ currency: 'COP', spend_minor: 30000000, linked_net_minor: 100000000, linked_orders: 13, basis_spend_minor: 10000000, basis_net_minor: 70000000, net_without_basis_minor: 30000000, ads_without_spend: 1, roas_milli: 7000, suppressed: false }, { currency: 'USD', spend_minor: 5000, linked_net_minor: 20000, linked_orders: 6, basis_spend_minor: 5000, basis_net_minor: 20000, net_without_basis_minor: 0, ads_without_spend: 0, roas_milli: 4000, suppressed: false }],
    unattributed: { orders: 9, reasons: [], net_by_currency: {}, suppressed: false },
    provisional: true,
    method: { model: 'linked', window_days: 7, grace_days: 3, comparison: 'meta_apart', attributed: 19, orders: 28, coverage_pct: 68 },
  }, { channels: ['instagram', 'whatsapp'] });
}
const BUILD = { service, hours, products, comments, campaigns };
function seed() {
  return { override: {}, exports: [] };
}

// Servidor sintético de BI10 (GET reports/{kind} y reports/{kind}/export) con permisos bsc_chat_monitor y bsc_chat_configure.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], keys: new Map(), out: [], down: false, lose: null, delay: 0, status: {}, size: 17, ...over };
  const allowed = (cap) => state.caps.includes(cap);
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (code, body, type = 'text/html') => route.fulfill({ status: code, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(render(state.caps), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(404, 'Sin vista PHP.');
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const verb = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    const json = (code, data, headers) => { state.out.push(JSON.stringify(data)); return route.fulfill({ status: code, json: data, headers }); };
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const key = state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint;
    const fail = state.status[key] || state.status[endpoint.split('?')[0]];
    if (fail) {
      if (fail.once) delete state.status[state.status[key] ? key : endpoint.split('?')[0]];
      return json(fail.status || fail, {});
    }
    const m = endpoint.match(/^reports\/([a-z]+)(\/export)?$/);
    if (m && verb === 'GET') {
      const kind = m[1];
      if (!BUILD[kind]) return json(404, {});
      if (!allowed(m[2] ? 'bsc_chat_configure' : 'bsc_chat_monitor')) return json(403, {});
      const from = url.searchParams.get('from');
      const until = url.searchParams.get('until');
      const channel = url.searchParams.get('channel');
      const day = /^\d{4}-\d{2}-\d{2}$/;
      if (!day.test(from || '') || !day.test(until || '') || (channel && !['whatsapp', 'instagram'].includes(channel)) || (channel && kind === 'campaigns')) return json(400, {});
      const channels = channel ? [channel] : ['instagram', 'whatsapp'];
      const report = state.override[kind] ? state.override[kind](channels) : BUILD[kind](channels);
      if (m[2]) {
        const rows = ['kind,from,until,path,value', kind + ',' + from + ',' + until + ',data.total,' + (report.data.metrics ? report.data.metrics.first_useful.total.n : 0)];
        state.exports.push(kind);
        return json(200, { filename: 'bsc-report-' + kind + '-' + from + '-' + until + '.csv', content_type: 'text/csv; charset=utf-8', rows: rows.length - 1, csv: rows.join('\r\n') + '\r\n' });
      }
      return json(200, { ...report, period: { ...report.period, from, until } });
    }
    return json(404, {});
  });
  return state;
}

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '[data-view="campaigns"]') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    // Los errores de red de recursos los decide el servidor doble; el resto sí cuenta.
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready).first()).toBeVisible();
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const status = (page) => page.locator('[data-status]').first();
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const hash = (page) => page.evaluate(() => window.location.hash);
const rows = (page) => page.locator('[data-list] tbody tr');
const row = (page, n) => page.locator('[data-id="' + uid(n) + '"]');

const READER = ADMIN.filter((cap) => cap !== 'bsc_chat_configure');
const gets = (state, kind) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'reports/' + kind);
const tab = (page, kind) => page.locator('[data-kind="' + kind + '"]');
const cellOf = (page, selector) => page.locator(selector);
const gap = (page, code) => page.locator('[data-gap="' + code + '"]');
const radio = (page, value) => page.locator('input[name="channel"][value="' + value + '"]');
const reportPath = '#/reportes';

test.describe('Reportes de campañas y atención en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('la pestaña Reportes existe y abre Campañas por defecto, con el foco en el título', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/inicio', undefined, '[data-view="home"], .bsc-app__view');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.locator('.bsc-conv__options a[href="#/reportes"]').click();
    expect(await hash(page)).toBe(reportPath);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await expect(page.locator('[data-report="campaigns"]')).toBeVisible();
    expect(gets(state, 'campaigns')).toHaveLength(1);
    await shot(page, info, 'bi11-1440-campanas');
  });

  test('campañas: gasto, neto, ROAS y cobertura por moneda; el gasto ausente es «Sin dato», no 0', async ({ context, page }) => {
    await serve(context);
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await expect(page.locator('[data-metric="coverage"] .bsc-rep__value')).toContainText('68 %');
    const cop = page.locator('[data-currency="COP"]');
    await expect(cop.locator('[data-metric="spend"]')).toContainText(/300\.000/);
    await expect(cop.locator('[data-metric="net"]')).toContainText(/1\.000\.000/);
    await expect(cop.locator('[data-metric="roas"]')).toContainText('7,00×');
    await expect(page.locator('[data-currency="USD"] [data-metric="roas"]')).toContainText('4,00×');
    await expect(page.locator('[data-no-spend]')).toContainText('1 anuncio sin gasto registrado');
    const ad = (id, field) => page.locator('[data-ad="' + id + '"] [data-cell="' + field + '"]');
    await expect(ad('555', 'spend')).toContainText('Sin dato');
    await expect(ad('555', 'spend')).toContainText('Sin gasto registrado');
    await expect(ad('555', 'roas')).toContainText('Sin dato');
    await expect(ad('111', 'orders')).toHaveText('Oculto');
    await expect(ad('111', 'roas')).toHaveText('Oculto');
    await expect(ad('444', 'roas')).toContainText('7,00×');
    await page.locator('[data-context] summary').click();
    for (const code of ['spend_missing', 'provisional']) await expect(gap(page, code)).toBeVisible();
    await expect(page.locator('[data-note="spend_apart"]')).toBeVisible();
    await expect(page.locator('[data-channel-note]')).toBeVisible();
    await expect(radio(page, 'whatsapp')).toHaveCount(0);
  });

  test('WhatsApp, Instagram y total en Atención: cada vista pide su canal y la suma da 840 chats', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'service').click();
    await expect(page.locator('[data-report="service"]')).toBeVisible();
    const first = (name) => page.locator('[data-table="first_useful"] [data-row="first_useful-' + name + '"] td').first();
    await expect(first('total')).toContainText('840');
    await radio(page, 'whatsapp').check();
    await expect(page.locator('[data-report="service"]')).toHaveAttribute('data-view-channel', 'whatsapp');
    await expect(first('total')).toContainText('530');
    await radio(page, 'instagram').check();
    await expect(page.locator('[data-report="service"]')).toHaveAttribute('data-view-channel', 'instagram');
    await expect(first('total')).toContainText('310');
    await radio(page, 'total').check();
    await expect(first('total')).toContainText('840');
    const calls = gets(state, 'service').map((call) => call.query.get('channel'));
    expect(calls).toEqual([null, 'whatsapp', 'instagram', null]);
    await expect(page.locator('[data-table="first_useful"] [data-row="first_useful-total"] td').nth(1)).toContainText('1 min');
    await expect(page.locator('[data-table="first_useful"] [data-row="first_useful-total"] td').nth(2)).toContainText('10 min');
    await expect(page.locator('[data-table="resolution"] [data-row="resolution-total"] td').nth(2)).toContainText('2 h');
    await shot(page, info, 'bi11-1440-atencion');
  });

  test('atención: un grupo pequeño es «Oculto» y pocas muestras dejan el P90 en «Sin dato»', async ({ context, page }) => {
    const state = await serve(context);
    state.override.service = (channels) => {
      const report = service(channels);
      report.data.metrics.first_useful.total = { n: 4, suppressed: false, samples: 4, pending: 0, invalid: 0, p50_ms: null, p90_ms: null, percentile_reason: 'few_samples' };
      return report;
    };
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'service').click();
    const total = page.locator('[data-table="first_useful"] [data-row="first_useful-total"]');
    await expect(total.locator('td').nth(2)).toContainText('Sin dato');
    await expect(total.locator('td').nth(2)).toContainText('Pocas muestras');
    const support = page.locator('[data-table="resolution"] [data-row="resolution-p-support"]');
    await expect(support.locator('td').first()).toHaveText('Oculto');
    await expect(support.locator('td').nth(2)).toHaveText('Oculto');
    await page.locator('[data-context] summary').click();
    await expect(page.locator('[data-note="percentiles"]')).toBeVisible();
  });

  test('comentarios: no son chats y se dice; día y hora y productos muestran sus tablas', async ({ context, page }, info) => {
    await serve(context);
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'comments').click();
    await expect(page.locator('[data-note="comments_are_not_chats"]')).toContainText('Los comentarios no son chats');
    await expect(page.locator('[data-row="created-total"] td')).toContainText('13');
    await expect(page.locator('[data-row="topic-stock"] td')).toHaveText('Oculto');
    await expect(page.locator('[data-row="reply-team"] td')).toContainText('6');
    await shot(page, info, 'bi11-1440-comentarios');
    await tab(page, 'hours').click();
    await expect(page.locator('[data-block="starts"] [data-total]')).toContainText('840');
    await expect(page.locator('[data-table="starts-weekday"] [data-key="d1"] th')).toHaveText('Lunes');
    await expect(page.locator('[data-table="starts-hour"] [data-key="h10"] th')).toHaveText('10:00');
    await expect(page.locator('[data-table="starts-hour"] [data-key="h15"] td').first()).toHaveText('Oculto');
    await expect(page.locator('[data-table="payments-hour"] [data-key="h15"] td').first()).toContainText('30');
    await expect(page.locator('[data-denominator]')).toContainText('28');
    await tab(page, 'products').click();
    await expect(page.locator('[data-sku="v101"] [data-label="Neto"]')).toContainText(/50\.000/);
    await expect(page.locator('[data-sku="v101"] [data-label="Neto"]')).toContainText(/US\$|USD/);
    await expect(page.locator('[data-sku="p22"] td').first()).toHaveText('Oculto');
    await page.locator('[data-context] summary').click();
    await expect(page.locator('[data-note="lines_not_chats"]')).toBeVisible();
  });

  test('sin hechos, atraso, suprimido y sin datos se dicen y no se pintan como cero', async ({ context, page }) => {
    const state = await serve(context);
    state.override.comments = (channels) => {
      const report = comments(channels);
      report.freshness = fresh({ newest_fact_at: null, lag_seconds: null, stale: true });
      report.data.created.total = { n: null, suppressed: true };
      return report;
    };
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'comments').click();
    await expect(gap(page, 'no_facts')).toContainText('no están disponibles (no son cero)');
    await expect(page.locator('[data-row="created-total"] td')).toHaveText('Oculto');
    await expect(page.locator('[data-fresh]')).toContainText('Sin hechos asentados');
    state.override.comments = (channels) => {
      const report = comments(channels);
      report.freshness = fresh({ stale: true, lag_seconds: 900000, newest_fact_at: '2026-12-09 14:00:00.000000' });
      report.period.partial = true;
      return report;
    };
    await tab(page, 'products').click();
    await tab(page, 'comments').click();
    await expect(gap(page, 'stale')).toContainText('sincronización va atrasada');
    await page.locator('[data-context] summary').click();
    await expect(gap(page, 'partial_period')).toBeVisible();
    await expect(page.locator('[data-fresh]')).toContainText('2026-12-09 14:00 UTC');
  });

  test('un servidor que manda el bloque panel manda sus vacíos y aclaraciones', async ({ context, page }) => {
    const state = await serve(context);
    state.override.comments = (channels) => ({ ...comments(channels), panel: { view: 'total', unit: 'comments', notes: ['comments_are_not_chats'], gaps: ['no_data', 'suppressed'] } });
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'comments').click();
    await page.locator('[data-context] summary').click();
    await expect(gap(page, 'no_data')).toBeVisible();
    await expect(gap(page, 'suppressed')).toBeVisible();
    await expect(page.locator('[data-note]')).toHaveCount(1);
  });

  test('cambiar de filtros cancela la carga anterior: solo vale la última respuesta', async ({ context, page }) => {
    const state = await serve(context, { delay: 400 });
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'service').click();
    await radio(page, 'whatsapp').check();
    await radio(page, 'instagram').check();
    await expect(page.locator('[data-report="service"]')).toHaveAttribute('data-view-channel', 'instagram');
    await expect(page.locator('[data-table="first_useful"] [data-row="first_useful-total"] td').first()).toContainText('310');
    await expect(page.locator('[data-report]')).toHaveCount(1);
    expect(gets(state, 'service').length).toBeGreaterThanOrEqual(2);
  });

  test('el período se valida antes de pedir: invertido, más de 92 días y futuro no se envían', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10);
    await page.locator('[data-custom]').click();
    const set = async (from, until) => {
      await page.locator('[data-from]').fill(from);
      await page.locator('[data-until]').fill(until);
    };
    const asked = (from, until) => gets(state, 'campaigns').some((call) => call.query.get('from') === from && call.query.get('until') === until);
    await set('2026-12-10', '2026-12-01');
    await expect(page.locator('[data-period-error]')).toContainText('posterior');
    await expect(page.locator('[data-report]')).toHaveCount(0);
    await set('2026-01-01', '2026-06-01');
    await expect(page.locator('[data-period-error]')).toContainText('hasta 92 días');
    await set(day(-10), day(4));
    await expect(page.locator('[data-period-error]')).toContainText('mañana');
    expect(asked('2026-12-10', '2026-12-01') || asked('2026-01-01', '2026-06-01') || asked(day(-10), day(4))).toBe(false);
    await page.locator('[data-preset="7"]').click();
    await expect(page.locator('[data-period-error]')).toHaveCount(0);
    await expect(page.locator('[data-report="campaigns"]')).toBeVisible();
  });

  test('exportar CSV agregado solo con permiso de configurar y sin datos personales', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'service').click();
    await expect(page.locator('[data-report="service"]')).toBeVisible();
    const download = page.waitForEvent('download');
    await page.locator('[data-export]').click();
    const file = await download;
    expect(file.suggestedFilename()).toMatch(/^bsc-report-service-.*\.csv$/);
    const text = fs.readFileSync(await file.path(), 'utf8');
    expect(text).toContain('kind,from,until,path,value');
    expect(text).toContain('data.total,840');
    expect(/@|\+57/.test(text)).toBe(false);
    await expect(status(page)).toContainText('Exportación lista');
    expect(state.exports).toEqual(['service']);
  });

  test('sin permiso para configurar no hay botón de exportar', async ({ context, page }) => {
    await serve(context, { caps: READER });
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await expect(page.locator('[data-export]')).toHaveCount(0);
  });

  test('error recuperable, ruta no conectada, período rechazado y vacío', async ({ context, page }) => {
    const state = await serve(context);
    state.status['reports/campaigns'] = { status: 503, once: true };
    await open(page, reportPath, undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('No se pudo cargar el reporte');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-report="campaigns"]')).toBeVisible();
    await expect(page.locator('[data-error]')).toHaveCount(0);
    state.status['reports/campaigns'] = { status: 404 };
    await open(page, reportPath, undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('todavía no tiene activos los reportes');
    await expect(page.locator('[data-retry]')).toBeVisible();
    await expect(page.locator('[data-report]')).toHaveCount(0);
    state.status['reports/campaigns'] = { status: 400 };
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-error]')).toContainText('no aceptó este período');
    delete state.status['reports/campaigns'];
    state.override.campaigns = () => wrap('campaigns', { ads: [], campaigns: [], totals: [], unattributed: { orders: 0, reasons: [], net_by_currency: {}, suppressed: false }, provisional: false, method: { model: 'linked', window_days: 7, grace_days: 3, comparison: 'meta_apart', attributed: 0, orders: 0, coverage_pct: null } });
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-empty]')).toContainText('No hay anuncios');
    await expect(page.locator('[data-context]')).not.toHaveAttribute('open', '');
    await expect(page.locator('[data-gap]:visible')).toHaveCount(0);
    await page.locator('[data-context] summary').click();
    await expect(page.locator('[data-metric="coverage"] .bsc-rep__value')).toContainText('Sin dato');
    await expect(page.locator('[data-metric="coverage"]')).toHaveAttribute('data-missing', 'true');
  });

  test('permiso retirado y sesión vencida retiran el reporte', async ({ context, page }) => {
    const state = await serve(context);
    state.status['reports/campaigns'] = { status: 403 };
    await open(page, reportPath, undefined, '[data-view="reports"]');
    await expect(page.getByText('Tu permiso de reportes fue retirado.')).toBeVisible();
    await expect(page.locator('[data-report]')).toHaveCount(0);
    state.status['reports/campaigns'] = { status: 401 };
    await open(page, reportPath, undefined, '.bsc-app__state');
    await expect(page.getByText('Sesión vencida')).toBeVisible();
  });

  test('sin el permiso de monitoreo la pestaña no se ofrece', async ({ context, page }) => {
    await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '.bsc-app__view');
    await expect(page.locator('a[href="#/reportes"]')).toHaveCount(0);
  });

  test('un texto del servidor con marcas HTML se ve como texto', async ({ context, page }) => {
    const state = await serve(context);
    state.override.products = (channels) => {
      const report = products(channels);
      report.data.skus[0].sku = EVIL;
      return report;
    };
    await open(page, reportPath, undefined, '[data-report="campaigns"]');
    await tab(page, 'products').click();
    await expect(page.locator('[data-table="skus"]')).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-table="skus"] img')).toHaveCount(0);
  });

  test('en 390 y 320 px las tablas se leen sin desborde; en 1536 también', async ({ context, page }, info) => {
    await serve(context);
    await open(page, reportPath, { width: 390, height: 844 }, '[data-report="campaigns"]');
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'bi11-390-campanas');
    await page.getByRole('combobox', { name: 'Informe' }).selectOption('service');
    await expect(page.locator('[data-report="service"]')).toBeVisible();
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'bi11-390-atencion');
    await open(page, reportPath, { width: 320, height: 700 }, '[data-report="campaigns"]');
    expect(await overflow(page)).toBe(0);
    await page.getByRole('combobox', { name: 'Informe' }).selectOption('hours');
    await expect(page.locator('[data-report="hours"]')).toBeVisible();
    expect(await overflow(page)).toBe(0);
    await open(page, reportPath, { width: 1536, height: 900 }, '[data-report="campaigns"]');
    expect(await overflow(page)).toBe(0);
  });
});
