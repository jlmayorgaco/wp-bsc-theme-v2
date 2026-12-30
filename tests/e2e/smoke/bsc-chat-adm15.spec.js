const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Calendario de campañas dentro de la aplicación de Chat BSC en wp-admin (ADM15).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM15_SHOTS || '';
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

/** Sustituye `calendar` en los datos de arranque de la página real: las fechas se calculan en el servidor (ADM15.php); aquí se fijan respecto de hoy. */
function inject(html, calendar) {
  return html.replace(/data-config="([^"]*)"/, (match, raw) => {
    const text = raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
    const config = JSON.parse(text);
    config.calendar = calendar;
    return 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;') + '"';
  });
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

const uid = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
function seed() {
  const base = (n, name, state, segment, over = {}) => ({
    id: uid(n), name, channel: 'whatsapp', segment, body: 'Hola, tenemos algo para ti. Responde BAJA para no recibir más.', state, version: 1,
    send_at: '2027-02-0' + n + 'T15:00:00Z', built_at: null, audience_size: 0, created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-01T10:00:00Z', ...over,
  });
  const campaigns = [
    base(1, 'Reposición de verano', 'draft', { kind: 'lapsed', days: 60 }),
    base(2, 'Puntos por vencer', 'ready', { kind: 'points_expiring', days: 30 }, { version: 2, built_at: '2026-12-02T10:00:00Z', audience_size: 12 }),
    base(3, 'Compraron el sérum', 'scheduled', { kind: 'bought_product', days: 90, product_id: 77 }, { version: 3, built_at: '2026-12-02T10:00:00Z', audience_size: 40 }),
    base(4, 'Regreso a clases', 'completed', { kind: 'bought_category', days: 120, category_id: 9 }, { version: 4, built_at: '2026-11-02T10:00:00Z', audience_size: 25 }),
    base(5, 'Prueba descartada', 'cancelled', { kind: 'asked_not_bought', days: 14 }, { version: 2 }),
  ];
  const members = {
    [uid(2)]: { pending: 12 },
    [uid(3)]: { scheduled: 38, skipped: 2 },
    [uid(4)]: { sent: 24, blocked: 1 },
  };
  return { campaigns, members };
}

// Servidor sintético de MKT01 con estado, versiones, idempotencia y permiso `bsc_chat_followup`.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], keys: new Map(), out: [], down: false, lose: null, delay: 0, status: {}, size: 17, ...over };
  const allowed = (cap) => state.caps.includes(cap);
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (code, body, type = 'text/html') => route.fulfill({ status: code, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(inject(render(state.caps), state.calendar), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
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
    if (!allowed('bsc_chat_followup')) return json(403, {});
    const key = state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint;
    const fail = state.status[key];
    if (fail) {
      if (fail.once) delete state.status[key];
      return json(fail.status || fail, {});
    }
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (code, data) => {
      if (write) state.keys.set(call.key, { post: req.postData(), status: code, json: data });
      if (write && state.lose && endpoint.includes(state.lose)) { state.lose = null; return route.abort('failed'); }
      return json(code, data);
    };

    if (endpoint === 'rules' && verb === 'GET') return json(200, { version: 1, cart_enabled: true, delay_minutes: 60, max_per_cart: 1, template_name: 'x' });
    if (endpoint === 'campaigns' && verb === 'POST') {
      const allowedKeys = ['name', 'kind', 'days', 'product_id', 'category_id', 'body', 'send_at'];
      const at = Date.parse(body && body.send_at);
      const bad = !body || Object.keys(body).some((k) => !allowedKeys.includes(k))
        || typeof body.name !== 'string' || body.name.length < 1 || body.name.length > 80
        || !['bought_product', 'bought_category', 'lapsed', 'points_expiring', 'asked_not_bought'].includes(body.kind)
        || !Number.isInteger(body.days) || body.days < 1 || body.days > 730
        || (body.kind === 'bought_product') !== ('product_id' in body) || (body.kind === 'bought_category') !== ('category_id' in body)
        || typeof body.body !== 'string' || body.body.length < 1 || body.body.length > 1000 || !/BAJA/i.test(body.body)
        || !/(Z|[+-]\d\d:\d\d)$/.test(body.send_at || '') || Number.isNaN(at) || at <= Date.now() || at > Date.now() + 90 * 86400000;
      if (bad) return json(400, {});
      const created = { id: uid(100 + state.campaigns.length), name: body.name, channel: 'whatsapp', segment: { kind: body.kind, days: body.days, ...('product_id' in body ? { product_id: body.product_id } : {}), ...('category_id' in body ? { category_id: body.category_id } : {}) }, body: body.body, state: 'draft', version: 1, send_at: body.send_at, built_at: null, audience_size: 0, created_at: '2026-12-20T10:00:00Z', updated_at: '2026-12-20T10:00:00Z' };
      state.campaigns.unshift(created);
      return done(201, { ...created });
    }
    if (endpoint === 'campaigns' && verb === 'GET') {
      const want = url.searchParams.get('status');
      const limit = Number(url.searchParams.get('limit') || 25);
      if (limit < 1 || limit > 100 || (want && !['draft', 'ready', 'scheduled', 'completed', 'cancelled'].includes(want))) return json(400, {});
      return json(200, { items: state.campaigns.filter((c) => !want || c.state === want).slice(0, limit).map((c) => ({ ...c })) });
    }
    const m = endpoint.match(/^campaigns\/([0-9a-f-]+)(?:\/(audience|schedule|cancel))?$/);
    if (!m) return json(404, {});
    const item = state.campaigns.find((c) => c.id === m[1]);
    if (!item) return json(404, {});
    if (!m[2]) return json(200, { ...item, members: state.members[item.id] || {} });
    if (!body || !Number.isInteger(body.version) || Object.keys(body).length !== 1) return json(400, {});
    if (body.version !== item.version) return json(409, {});
    const touch = (changes) => Object.assign(item, changes, { version: item.version + 1, updated_at: '2026-12-20T10:00:00Z' });
    if (m[2] === 'audience') {
      if (!['draft', 'ready'].includes(item.state)) return json(409, {});
      touch({ state: 'ready', built_at: '2026-12-20T10:00:00Z', audience_size: state.size });
      state.members[item.id] = { pending: state.size };
      return done(200, { status: 'ready', size: state.size, truncated: false, campaign: { ...item } });
    }
    if (m[2] === 'schedule') {
      if (item.state !== 'ready') return json(409, {});
      touch({ state: 'scheduled' });
      state.members[item.id] = { scheduled: item.audience_size - 3, skipped: 3 };
      return done(200, { status: 'scheduled', scheduled: item.audience_size - 3, skipped: { permission_missing: 2, purchased: 1 }, due_at: item.send_at, campaign: { ...item } });
    }
    if (!['draft', 'ready', 'scheduled'].includes(item.state)) return json(409, {});
    const open = item.state === 'scheduled' ? item.audience_size : 0;
    touch({ state: 'cancelled' });
    state.members[item.id] = { cancelled: open };
    return done(200, { status: 'cancelled', cancelled_jobs: open, campaign: { ...item } });
  });
  return state;
}

const writes = (state, suffix) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint.endsWith(suffix));
const reads = (state) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'campaigns');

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

const ymdOf = (offset) => new Date(Date.now() + offset * 86400000).toLocaleDateString('en-CA', { timeZone: 'America/Bogota' });
const at = (offset) => ymdOf(offset) + 'T15:00:00Z';

function calendarFixture() {
  const mk = (key, name, offset, lead = 14) => ({
    key, name, kind: 'commercial', year: Number(ymdOf(offset).slice(0, 4)), date: ymdOf(offset), lead_days: lead,
    prepare_from: ymdOf(offset - lead), send_day: ymdOf(offset - 2), segment: { kind: 'lapsed', days: 180 },
    body: 'Hola, se acerca ' + name + '. Tenemos algo para ti. Si no quieres recibir más mensajes, responde BAJA.',
  });
  return {
    available: true, reason: 'ok', years: [Number(ymdOf(0).slice(0, 4)), Number(ymdOf(0).slice(0, 4)) + 1],
    dates: [mk('dia_madre', 'Día de la Madre', 10), mk('halloween', 'Halloween', 40, 10), mk('san_valentin', 'San Valentín', 5), mk('dia_mujer', 'Día de la Mujer', -3)],
    holidays: { [ymdOf(2)]: 'Festivo de ensayo' }, pending: [{ key: 'dia_sin_iva', name: 'Día sin IVA', reason: 'Lo fija el Gobierno.' }],
  };
}
function campaignsFixture() {
  const base = (n, name, state, segment, offset) => ({
    id: uid(n), name, channel: 'whatsapp', segment, body: 'Hola. Responde BAJA.', state, version: 1, send_at: at(offset),
    built_at: '2026-12-02T10:00:00Z', audience_size: 10, created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-01T10:00:00Z',
  });
  return [
    base(1, 'San Valentín ' + ymdOf(5).slice(0, 4), 'scheduled', { kind: 'lapsed', days: 90 }, 5),
    base(2, 'Reposición de verano', 'scheduled', { kind: 'lapsed', days: 60 }, 12),
    base(3, 'Reactivación', 'ready', { kind: 'lapsed', days: 90 }, 12),
    base(4, 'Puntos por vencer', 'ready', { kind: 'points_expiring', days: 30 }, 12),
    base(5, 'Cancelada de ensayo', 'cancelled', { kind: 'lapsed', days: 30 }, 12),
  ];
}
const go = (context, over = {}) => serve(context, { calendar: calendarFixture(), campaigns: campaignsFixture(), ...over });

/** Lleva el mes visible al de una fecha, con los botones. */
async function showMonthOf(page, ymd) {
  const diff = (Number(ymd.slice(0, 4)) - Number(ymdOf(0).slice(0, 4))) * 12 + Number(ymd.slice(5, 7)) - Number(ymdOf(0).slice(5, 7));
  for (let i = 0; i < Math.abs(diff); i += 1) await page.locator(diff > 0 ? '[data-next]' : '[data-prev]').click();
}
const day = (page, offset) => page.locator('[data-day="' + ymdOf(offset) + '"]');
const created = (state) => state.calls.filter((c) => c.method === 'POST' && c.endpoint === 'campaigns');

test.describe('Calendario de campañas en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('se llega desde la lista, el foco va al título y el mes actual trae hoy marcado', async ({ context, page }, info) => {
    await go(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await page.locator('[data-calendar-link]').click();
    expect(await hash(page)).toBe('#/campanas/calendario');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Calendario de campañas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page.locator('[data-month]')).toHaveText(/\d{4}/);
    await expect(day(page, 0)).toHaveAttribute('aria-current', 'date');
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await expect(page.locator('[data-summary]')).toContainText('fecha');
    await shot(page, info, 'adm15-1440-calendario');
    await page.locator('[data-to-list]').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
  });

  test('una fecha próxima sin campaña avisa y lleva al constructor con su receta de temporada', async ({ context, page }, info) => {
    const state = await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-warnings]')).toBeVisible();
    await expect(page.locator('[data-warning]')).toHaveCount(1);
    await expect(page.locator('[data-warning="dia_madre"]')).toContainText('todavía no tiene campaña');
    await expect(page.locator('[data-warning="dia_madre"]')).toContainText('14 días de anticipación');
    await showMonthOf(page, ymdOf(10));
    await expect(page.locator('[data-commercial="dia_madre"]')).toHaveAttribute('data-warn', 'true');
    await expect(page.locator('[data-commercial="dia_madre"] [data-alert]')).toHaveText('Falta campaña');
    await shot(page, info, 'adm15-1440-aviso');
    await page.locator('[data-prepare="dia_madre"]').click();
    expect(await hash(page)).toBe('#/campanas/nueva?temporada=dia_madre&fecha=' + ymdOf(10));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Nueva campaña');
    await expect(page.locator('[data-season]')).toContainText('Receta de temporada: Día de la Madre');
    await expect(page.locator('[data-name]')).toHaveValue('Día de la Madre ' + ymdOf(10).slice(0, 4));
    await expect(page.locator('[data-date]')).toHaveValue(ymdOf(8));
    await expect(page.locator('[data-time]')).toHaveValue('09:00');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-kind]')).toHaveValue('lapsed');
    await expect(page.locator('[data-days]')).toHaveValue('180');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-body]')).toHaveValue(/se acerca Día de la Madre.*BAJA/);
    await page.locator('[data-next]').click();
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-created]')).toBeVisible();
    const posts = created(state);
    expect(posts).toHaveLength(1);
    expect(posts[0].body).toMatchObject({ name: 'Día de la Madre ' + ymdOf(10).slice(0, 4), kind: 'lapsed', days: 180 });
    expect(posts[0].body.send_at).toBe(ymdOf(8) + 'T09:00:00-05:00');
  });

  test('con la campaña creada el aviso desaparece y la fecha dice «Con campaña»', async ({ context, page }) => {
    const state = await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    state.campaigns.push({ ...campaignsFixture()[0], id: uid(9), name: 'Día de la Madre ' + ymdOf(10).slice(0, 4), state: 'draft', send_at: at(8) });
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-warnings]')).toHaveCount(0);
    await showMonthOf(page, ymdOf(10));
    await expect(page.locator('[data-commercial="dia_madre"] [data-covered]')).toHaveText('Con campaña');
    await expect(page.locator('[data-season-link="dia_madre"]')).toHaveCount(0);
  });

  test('fechas fuera de ventana ofrecen preparar sin alarmar; las pasadas y las cubiertas no', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await showMonthOf(page, ymdOf(40));
    await expect(page.locator('[data-commercial="halloween"]')).toHaveAttribute('data-warn', 'false');
    await expect(page.locator('[data-season-link="halloween"]')).toBeVisible();
    await page.locator('[data-today]').click();
    await showMonthOf(page, ymdOf(5));
    await expect(page.locator('[data-commercial="san_valentin"] [data-covered]')).toBeVisible();
    await expect(page.locator('[data-season-link="san_valentin"]')).toHaveCount(0);
    await page.locator('[data-today]').click();
    await showMonthOf(page, ymdOf(-3));
    await expect(page.locator('[data-commercial="dia_mujer"]')).toBeVisible();
    await expect(page.locator('[data-season-link="dia_mujer"]')).toHaveCount(0);
    await expect(page.locator('[data-commercial="dia_mujer"] [data-alert]')).toHaveCount(0);
  });

  test('dos campañas el mismo día para la misma audiencia muestran la advertencia de solapamiento', async ({ context, page }, info) => {
    await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-overlaps]')).toContainText('Reposición de verano y Reactivación van a la misma audiencia el mismo día');
    await expect(page.locator('[data-overlap]')).toHaveCount(1);
    await expect(page.locator('[data-overlaps]')).toContainText('una promoción cada 7 días');
    await showMonthOf(page, ymdOf(12));
    const cell = day(page, 12);
    await expect(cell.locator('[data-clash-note]')).toHaveText('Solapamiento: misma audiencia este día.');
    await expect(cell.locator('[data-campaign="' + uid(2) + '"]')).toHaveAttribute('data-clash', 'true');
    await expect(cell.locator('[data-campaign="' + uid(3) + '"]')).toHaveAttribute('data-clash', 'true');
    // Otra audiencia el mismo día y una cancelada no cuentan.
    await expect(cell.locator('[data-campaign="' + uid(4) + '"]')).not.toHaveAttribute('data-clash', 'true');
    await expect(cell.locator('[data-campaign="' + uid(5) + '"]')).toHaveCount(0);
    await shot(page, info, 'adm15-1440-solapamiento');
  });

  test('sin solapamiento no hay advertencia', async ({ context, page }) => {
    const campaigns = campaignsFixture().filter((c) => c.id !== uid(3));
    await go(context, { campaigns });
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-overlaps]')).toHaveCount(0);
    await expect(page.locator('[data-clash-note]')).toHaveCount(0);
  });

  test('las campañas, los festivos y la automatización activa aparecen en su día', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-automation]')).toContainText('seguimiento de carrito a los 60 minutos');
    await showMonthOf(page, ymdOf(2));
    await expect(day(page, 2).locator('[data-holiday]')).toHaveText('Festivo: Festivo de ensayo');
    await page.locator('[data-today]').click();
    await showMonthOf(page, ymdOf(5));
    const mine = day(page, 5).locator('[data-campaign="' + uid(1) + '"]');
    await expect(mine).toContainText('San Valentín');
    await expect(mine).toContainText('Programada');
    await expect(mine.locator('a')).toHaveAttribute('href', '#/campanas/' + uid(1));
  });

  test('el mes cambia con teclado y botones, Hoy regresa y los extremos se desactivan', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    const first = await page.locator('[data-month]').textContent();
    await page.locator('[data-next]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-month]')).not.toHaveText(first);
    await expect(page.locator('[data-next]')).toBeFocused();
    await expect(page.locator('[data-summary]')).toContainText('.');
    await page.locator('[data-prev]').click();
    await expect(page.locator('[data-month]')).toHaveText(first);
    for (let i = 0; i < 40 && await page.locator('[data-next]').isEnabled(); i += 1) await page.locator('[data-next]').click();
    await expect(page.locator('[data-next]')).toBeDisabled();
    await expect(page.locator('[data-month]')).toHaveText(/diciembre/i);
    await page.locator('[data-today]').click();
    await expect(page.locator('[data-month]')).toHaveText(first);
    for (let i = 0; i < 40 && await page.locator('[data-prev]').isEnabled(); i += 1) await page.locator('[data-prev]').click();
    await expect(page.locator('[data-prev]')).toBeDisabled();
    await expect(page.locator('[data-month]')).toHaveText(/enero/i);
  });

  test('un mes sin nada lo dice', async ({ context, page }) => {
    await go(context, { campaigns: [], calendar: { available: true, reason: 'ok', years: [Number(ymdOf(0).slice(0, 4)), Number(ymdOf(0).slice(0, 4)) + 1], dates: [], holidays: {}, pending: [] } });
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-month-empty]')).toHaveText('No hay campañas ni fechas comerciales en este mes.');
    await expect(page.locator('[data-warnings]')).toHaveCount(0);
  });

  test('sin permiso de configurar no hay fechas comerciales y se dice; con el calendario roto se ofrece recargar', async ({ context, page }) => {
    const state = await go(context, { calendar: { available: false, reason: 'forbidden', years: [], dates: [], holidays: {}, pending: [] } });
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-calendar-off="forbidden"]')).toContainText('quien puede configurar');
    await expect(page.locator('[data-warnings]')).toHaveCount(0);
    await expect(page.locator('[data-reload]')).toHaveCount(0);
    await showMonthOf(page, ymdOf(5));
    await expect(day(page, 5).locator('[data-campaign]')).toHaveCount(1);
    state.calendar = { available: false, reason: 'invalid', years: [], dates: [], holidays: {}, pending: [] };
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-calendar-off="invalid"]')).toContainText('No se pudo cargar el calendario comercial');
    await expect(page.locator('[data-reload]')).toBeVisible();
  });

  test('un 404 de las campañas muestra el error con «Reintentar», no afirma «sin campaña» y se recupera', async ({ context, page }, info) => {
    const state = await go(context);
    state.status.campaigns = { status: 404 };
    await open(page, '#/campanas/calendario', undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('No se pudieron cargar las campañas. Puedes reintentar.');
    await expect(page.locator('[data-warnings]')).toHaveCount(0);
    await expect(page.locator('[data-season-link]')).toHaveCount(0);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Calendario de campañas');
    await shot(page, info, 'adm15-1440-error-404');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-error]')).toBeVisible();
    delete state.status.campaigns;
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-error]')).toHaveCount(0);
    await expect(page.locator('[data-warnings]')).toBeVisible();
  });

  test('si no se pueden leer las automatizaciones, se dice sin bloquear el calendario', async ({ context, page }) => {
    const state = await go(context);
    state.status.rules = { status: 500 };
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await expect(page.locator('[data-automation-off]')).toHaveText('No se pudieron leer las automatizaciones.');
    await expect(page.locator('[data-warnings]')).toBeVisible();
  });

  test('permiso retirado y sesión vencida retiran el calendario; sin permiso la ruta no abre', async ({ context, page }) => {
    const state = await go(context);
    state.status.campaigns = { status: 403 };
    await open(page, '#/campanas/calendario', undefined, '[data-calendar-view]');
    await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
    await expect(page.locator('[data-grid]')).toHaveCount(0);
    state.status.campaigns = { status: 401 };
    await open(page, '#/campanas/calendario', undefined, '.bsc-app__state');
    await expect(page.getByText('Sesión vencida')).toBeVisible();
    await go(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '.bsc-app__view, .bsc-app__state');
    await page.evaluate(() => { window.location.hash = '#/campanas/calendario'; });
    await expect(page.getByText('No tienes permiso para ver esta sección.')).toBeVisible();
  });

  test('un texto del servidor con marcas HTML se ve como texto', async ({ context, page }) => {
    const state = await go(context);
    state.campaigns[0].name = EVIL;
    state.calendar.holidays[ymdOf(0)] = EVIL;
    await open(page, '#/campanas/calendario', undefined, '[data-grid]');
    await showMonthOf(page, ymdOf(5));
    await expect(day(page, 5)).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-view] img')).toHaveCount(0);
  });

  test('en 390 px es una lista por fecha: sin desborde, solo días con algo y la fecha escrita', async ({ context, page }, info) => {
    await go(context);
    await open(page, '#/campanas/calendario', { width: 390, height: 844 }, '[data-grid]');
    expect(await overflow(page)).toBe(0);
    await showMonthOf(page, ymdOf(12));
    expect(await overflow(page)).toBe(0);
    const empty = page.locator('[data-day][data-empty="true"]').first();
    if (await empty.count()) await expect(empty).toBeHidden();
    const cell = day(page, 12);
    await expect(cell).toBeVisible();
    await expect(cell.locator('.bsc-cal__long')).toBeVisible();
    await expect(cell.locator('.bsc-cal__num')).toBeHidden();
    await expect(page.locator('.bsc-cal__head').first()).toBeHidden();
    await shot(page, info, 'adm15-390-calendario');
    await page.locator('[data-today]').click();
    await expect(page.locator('[data-warning="dia_madre"] [data-prepare]')).toBeVisible();
    const box = await page.locator('[data-prepare]').first().boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(32);
    await shot(page, info, 'adm15-390-aviso');
  });
});
