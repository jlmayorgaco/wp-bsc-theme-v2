const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// PERF02: dos asesoras con sesiones aisladas (un contexto de navegador cada una) contra un servidor REST doble con ETag/304 y alcance por
// `bsc_chat_assign`. Mide el pulso por asesora, la latencia de un aviso y de una entrada nueva (red normal y lenta), la pestaña oculta,
// la navegación sin duplicar el pulso y una hora simulada con el reloj de Playwright (sin timers acumulados).
// BSC_PERF02_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el versionado en assets/app (el que sirve producción).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_PERF02_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_PERF02_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_PERF02_BUNDLE || '';
const cssFile = process.env.BSC_PERF02_CSS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;

const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps, user = ME) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return (int) $GLOBALS["argv"][3]; }
    function admin_url($p = '') { return 'https://example.invalid/wp-admin/' . $p; }
    function rest_url($p) { return 'https://example.invalid/wp-json/' . $p; }
    function wp_create_nonce($a) { return 'fixture-nonce'; }
    function wp_login_url($r = '') { return 'https://example.invalid/wp-login.php?redirect_to=' . rawurlencode($r); }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(user)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// La configuración sale de la clase real; aquí solo se ajusta el modo (la simulación no es el modo de uso normal).
function withMode(html, mode) {
  return html.replace(/data-config="([^"]*)"/, (all, raw) => {
    const config = JSON.parse(raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>'));
    config.mode = mode;
    return 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '"';
  });
}

function adminPage(content, { folded = false, scripts = [], styles = [] } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css">${styles.map((s) => `<link rel="stylesheet" href="/theme/assets/css/${s}">`).join('')}</head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern ${folded ? 'folded' : ''}">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}


const crypto = require('node:crypto');

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const id = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
const SOFIA = id(1); // por revisar, sin responsable
const MINE = id(2); // en atención, de la asesora A
const BOT = id(3); // con el bot, sin responsable
const OTHER = id(5); // en atención, de la asesora A (la B no la ve)
const A = 5; // asesora A: puede asignar, ve toda la bandeja del equipo
const B = 7; // asesora B: sin `bsc_chat_assign`, ve solo lo suyo y lo que no tiene responsable
const CAPS = { [A]: ALL, [B]: ALL.filter((cap) => cap !== 'bsc_chat_assign') };
const SECRET_NAMES = ['Valentina Parra', 'Daniela Torres', 'Clienta Reservada'];
const etagOf = (value) => '"' + crypto.createHash('md5').update(JSON.stringify(value)).digest('hex') + '"';

function thread(n, over) {
  return { id: id(n), channel: 'whatsapp', state: 'bot', version: 1, display_name: 'Clienta ' + n, last_at: iso(30), unread: 0, verified: false, preview: 'Hola ' + n, ...over };
}

function seed() {
  const threads = [
    thread(1, { id: SOFIA, display_name: 'Sofía Ríos', state: 'waiting', waiting_since: iso(12), reason: 'Pidió una asesora', unread: 2, preview: '¿Me ayuda una asesora?', last_at: iso(2) }),
    thread(2, { id: MINE, display_name: 'Daniela Torres', state: 'human', owner_id: A, preview: 'Perfecto, ya pagué', last_at: iso(5), window_until: iso(-600) }),
    thread(3, { id: BOT, display_name: 'Camila Vélez', state: 'bot', preview: '¿Tienen el de 100 ml?', last_at: iso(20) }),
    thread(5, { id: OTHER, display_name: 'Valentina Parra', state: 'human', owner_id: A, preview: 'Quedo pendiente', last_at: iso(40) }),
  ];
  for (let n = 6; n <= 30; n++) threads.push(thread(n, { display_name: 'Clienta Lote ' + n, last_at: iso(100 + n) }));
  const messages = {};
  threads.forEach((item) => { messages[item.id] = [{ id: id(1000 + Number(item.id.slice(-3))), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body: item.preview, delivery: 'received', at: iso(60) }]; });
  const line = { product: { product_id: 11, label: 'Centella Light Cleansing Oil', variant_key: '200 ml', unit_cents: 9990000, available: true }, quantity: 1, total_cents: 9990000 };
  const carts = { [MINE]: { id: id(900), thread_id: MINE, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line], subtotal_cents: 9990000 } };
  return { threads, messages, carts };
}

// Servidor sintético compartido por las dos asesoras (cada una en su contexto: localStorage, BroadcastChannel y cookies propios).
// Emula ETag / If-None-Match, el alcance por `bsc_chat_assign`, una latencia por asesora y cuenta cada solicitud con su asesora.
function createState(over = {}) {
  const state = { ...seed(), caps: { ...CAPS }, calls: [], foreign: [], down: { [A]: false, [B]: false }, latency: { [A]: 0, [B]: 0 }, inflight: new Map(), maxInflight: 0, serial: 0, ...over };
  const find = (threadId) => state.threads.find((item) => item.id === threadId);
  state.say = (threadId, body) => {
    const list = state.messages[threadId];
    const item = find(threadId);
    list.push({ id: id(2000 + list.length + (state.serial += 1)), thread_id: threadId, sequence: list.length + 1, author: 'customer', kind: 'text', body, delivery: 'received', at: new Date().toISOString() });
    item.version += 1;
    item.last_at = new Date().toISOString();
    item.preview = body;
    item.unread += 1;
  };
  // Entra una conversación nueva (la más reciente de la bandeja).
  state.arrive = (name, body, extra = {}) => {
    state.serial += 1;
    const item = thread(100 + state.serial, { display_name: name, state: 'waiting', waiting_since: new Date().toISOString(), reason: 'Pidió una asesora', unread: 1, preview: body, last_at: new Date().toISOString(), ...extra });
    state.threads.unshift(item);
    state.messages[item.id] = [{ id: id(3000 + state.serial), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body, delivery: 'received', at: new Date().toISOString() }];
    return item;
  };
  state.view = (user) => (state.caps[user].includes('bsc_chat_assign') ? state.threads : state.threads.filter((item) => !item.owner_id || item.owner_id === user));
  return state;
}

async function attach(context, state, user) {
  const allowed = (cap) => state.caps[user].includes(cap);
  // Cualquier destino que no sea el sitio de prueba (proveedores reales incluidos) se corta y se cuenta.
  await context.route((url) => url.origin !== ORIGIN, (route) => { state.foreign.push(route.request().url()); return route.abort('blockedbyclient'); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps[user], user), 'supervised'), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>'));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (bundle && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundle), contentType: 'text/javascript' });
    if (cssFile && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssFile), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const call = { user, endpoint: endpoint.replace(/^threads\/[^/]+/, 'threads/{id}'), method: req.method(), inm: Boolean(req.headers()['if-none-match']), status: 0, bytes: 0, at: Date.now(), text: '' };
    state.calls.push(call);
    if (state.down[user]) { call.status = -1; return route.abort('failed'); }
    // Red lenta: la solicitud espera su latencia antes de responder. Se vigila que nunca haya dos pulsos del mismo tema a la vez.
    const key = user + ':' + call.endpoint;
    state.inflight.set(key, (state.inflight.get(key) || 0) + 1);
    if (['control', 'threads'].includes(call.endpoint)) state.maxInflight = Math.max(state.maxInflight, state.inflight.get(key));
    if (state.latency[user]) await sleep(state.latency[user]);
    state.inflight.set(key, state.inflight.get(key) - 1);
    const json = (status, data) => {
      call.status = status;
      call.bytes = JSON.stringify(data).length;
      return route.fulfill({ status, json: data });
    };
    // Lectura privada con etiqueta: 304 sin cuerpo si coincide con If-None-Match.
    const tagged = (data) => {
      const tag = etagOf(data);
      if (req.headers()['if-none-match'] === tag) { call.status = 304; return route.fulfill({ status: 304, headers: { ETag: tag } }); }
      call.status = 200;
      call.bytes = JSON.stringify(data).length;
      call.text = JSON.stringify(data);
      return route.fulfill({ status: 200, json: data, headers: { ETag: tag } });
    };
    const waiting = state.view(user).filter((t) => t.state === 'waiting').length;
    if (endpoint === 'control') return tagged({ mode: 'supervised', degraded: false, channels: [], attention: { waiting, oldest_seconds: waiting ? 60 : null, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (endpoint === 'agents') return allowed('bsc_chat_assign') ? json(200, { items: [{ user_id: A, display_name: 'Marcela (asesora A)' }] }) : json(403, {});
    if (endpoint === 'threads' && req.method() === 'GET') {
      if (!allowed('bsc_chat_read')) return json(403, {});
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      const visible = state.view(user);
      const page = visible.slice(start, start + limit);
      return tagged({ items: page.map((item) => ({ ...item })), ...(start + limit < visible.length ? { next_cursor: String(start + limit) } : {}) });
    }
    const match = endpoint.match(/^threads\/([^/]+)(?:\/(\w+))?$/);
    if (!match) return json(404, {});
    const [, threadId, action] = match;
    const item = state.view(user).find((t) => t.id === threadId); // un hilo ajeno es un 404 uniforme (SEC01)
    if (!item) return json(404, {});
    if (req.method() === 'GET' && !action) return json(200, { ...item });
    if (req.method() === 'GET' && action === 'messages') return json(200, { items: state.messages[threadId].slice(-50) });
    if (req.method() === 'GET' && action === 'cart') return json(200, state.carts[threadId] || { id: '', thread_id: threadId, version: 0, status: 'empty', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
    if (req.method() === 'GET' && action === 'orders') return json(200, { items: [] });
    return json(404, {});
  });
}

// Una asesora = un contexto de navegador propio (sin almacenamiento ni canal compartido con la otra).
async function advisor(browser, state, user, viewport = { width: 1366, height: 768 }) {
  const context = await browser.newContext({ viewport });
  await attach(context, state, user);
  const page = await context.newPage();
  return { context, page, user };
}

const POLLS = ['control', 'threads'];
const polls = (state, user, since = 0, until = Infinity) => state.calls.filter((call) => call.user === user && POLLS.includes(call.endpoint) && call.at >= since && call.at < until);
function summary(calls, seconds) {
  const out = { solicitudes: calls.length, por_minuto: Math.round((calls.length * 60) / seconds * 10) / 10, c304: calls.filter((c) => c.status === 304).length, c200: calls.filter((c) => c.status === 200).length, bytes: calls.reduce((sum, c) => sum + c.bytes, 0) };
  out.bytes_por_minuto = Math.round((out.bytes * 60) / seconds);
  return out;
}
function percentiles(values) {
  const sorted = [...values].sort((x, y) => x - y);
  return { muestras: values, p50: sorted[Math.floor(sorted.length / 2)], p95: sorted[Math.ceil(0.95 * sorted.length) - 1], max: sorted[sorted.length - 1] };
}
const report = (label, value) => { test.info().annotations.push({ type: label, description: JSON.stringify(value) }); process.stdout.write('MEDIDA ' + label + ' ' + JSON.stringify(value) + '\n'); };
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Simula una pestaña en segundo plano o a la vista (visibilityState + evento).
const visibility = (page, value) => page.evaluate((v) => {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => v });
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => v === 'hidden' });
  document.dispatchEvent(new Event('visibilitychange'));
}, value);

const problems = new WeakMap();
async function open(page, hash = '#/conversaciones', viewport = null, ready = '#bsc-chat-app .bsc-conv') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  if (viewport) await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready)).toBeVisible();
}
const row = (page, name) => page.locator('.bsc-conv__row', { hasText: name });

// Tiempo hasta que `name` muestra `text` en la lista de cada asesora, medido desde el cambio en el servidor.
async function awaitAll(sent, pairs, text, timeout = 12000) {
  return Promise.all(pairs.map(async ({ page, name }) => {
    await expect(row(page, name)).toContainText(text, { timeout });
    return Date.now() - sent;
  }));
}
async function noLeak(state, page) {
  const html = await page.locator('#bsc-chat-app').innerText();
  SECRET_NAMES.forEach((name) => expect(html, 'la asesora B no ve «' + name + '»').not.toContain(name));
  state.calls.filter((c) => c.user === B).forEach((c) => SECRET_NAMES.forEach((name) => expect(c.text, 'respuesta a B sin «' + name + '»').not.toContain(name)));
}

test.describe('PERF02 · latencia y caché con dos asesoras', () => {
  test('dos asesoras en calma: pulso por asesora y p95 de un aviso y de una entrada nueva ≤ 5 s, sin exponer chat ajeno', async ({ browser }) => {
    test.setTimeout(240000);
    const state = createState();
    const a = await advisor(browser, state, A);
    const b = await advisor(browser, state, B);
    await Promise.all([open(a.page), open(b.page)]);
    await expect(row(a.page, 'Camila Vélez')).toBeVisible();
    await expect(row(b.page, 'Camila Vélez')).toBeVisible();
    await expect(row(a.page, 'Valentina Parra')).toBeVisible();
    await expect(row(b.page, 'Valentina Parra')).toHaveCount(0);
    await sleep(10000); // La escalera ya está en su techo (4 s).
    const from = Date.now();
    await sleep(30000);
    const to = Date.now();
    const pulseA = summary(polls(state, A, from, to), 30);
    const pulseB = summary(polls(state, B, from, to), 30);
    report('calma-30s-asesora-A', pulseA);
    report('calma-30s-asesora-B', pulseB);
    expect(pulseA.c200 + pulseB.c200, 'en calma todo son 304').toBe(0);
    expect(pulseA.solicitudes).toBeLessThanOrEqual(20);
    expect(pulseB.solicitudes).toBeLessThanOrEqual(20);
    // Avisos: un mensaje nuevo en un hilo sin responsable llega a las dos. Semilla fija de esperas.
    const waits = [3500, 1200, 5200, 2300, 4100, 800, 6000, 2900, 3300, 4700];
    const lat = { A: [], B: [] };
    for (let n = 0; n < waits.length; n++) {
      await sleep(waits[n]);
      const text = 'Aviso número ' + (n + 1);
      const sent = Date.now();
      state.say(BOT, text);
      const [ta, tb] = await awaitAll(sent, [{ page: a.page, name: 'Camila Vélez' }, { page: b.page, name: 'Camila Vélez' }], text);
      lat.A.push(ta);
      lat.B.push(tb);
    }
    report('aviso-asesora-A-ms', percentiles(lat.A));
    report('aviso-asesora-B-ms', percentiles(lat.B));
    expect(percentiles(lat.A).p95).toBeLessThanOrEqual(5000);
    expect(percentiles(lat.B).p95).toBeLessThanOrEqual(5000);
    // Entradas nuevas: una conversación sin responsable llega a las dos; una ya asignada a la asesora A llega solo a A.
    const entry = { A: [], B: [] };
    for (let n = 0; n < 5; n++) {
      await sleep([2600, 4400, 900, 5800, 3100][n]);
      const name = 'Clienta Nueva ' + (n + 1);
      const sent = Date.now();
      state.arrive(name, 'Hola, necesito ayuda ' + (n + 1));
      const [ta, tb] = await awaitAll(sent, [{ page: a.page, name }, { page: b.page, name }], 'necesito ayuda');
      entry.A.push(ta);
      entry.B.push(tb);
    }
    report('entrada-nueva-asesora-A-ms', percentiles(entry.A));
    report('entrada-nueva-asesora-B-ms', percentiles(entry.B));
    expect(percentiles(entry.A).p95).toBeLessThanOrEqual(5000);
    expect(percentiles(entry.B).p95).toBeLessThanOrEqual(5000);
    state.arrive('Clienta Reservada', 'Solo para la asesora A', { state: 'human', owner_id: A });
    await expect(row(a.page, 'Clienta Reservada')).toBeVisible({ timeout: 8000 });
    await sleep(9000);
    await noLeak(state, b.page);
    await expect(row(b.page, 'Clienta Nueva 5')).toBeVisible();
    expect(state.maxInflight, 'nunca dos pulsos del mismo tema a la vez').toBeLessThanOrEqual(1);
    expect(state.foreign, 'cero solicitudes a proveedores reales').toEqual([]);
    expect(problems.get(a.page)).toEqual([]);
    expect(problems.get(b.page)).toEqual([]);
    await a.context.close();
    await b.context.close();
  });

  test('red lenta (700 ms y 1,8 s por solicitud): el aviso llega y no se apilan pulsos', async ({ browser }) => {
    test.setTimeout(240000);
    const state = createState();
    const a = await advisor(browser, state, A);
    const b = await advisor(browser, state, B);
    await Promise.all([open(a.page), open(b.page)]);
    await expect(row(b.page, 'Camila Vélez')).toBeVisible();
    for (const latency of [700, 1800]) {
      state.latency[A] = latency;
      state.latency[B] = latency;
      await sleep(12000 + latency); // La escalera ya está en su techo con esta latencia.
      const lat = [];
      for (const wait of [3100, 900, 4300, 2200, 5100, 1700]) {
        await sleep(wait);
        const text = `Aviso ${latency} ms (${wait})`;
        const sent = Date.now();
        state.say(BOT, text);
        const [, tb] = await awaitAll(sent, [{ page: a.page, name: 'Camila Vélez' }, { page: b.page, name: 'Camila Vélez' }], text, 15000);
        lat.push(tb);
      }
      const stats = percentiles(lat);
      report('red-lenta-' + latency + 'ms-aviso-asesora-B', stats);
      // Modelo: espera de 4 s tras la respuesta anterior + ida y vuelta (dos veces la latencia de una lectura).
      expect(stats.p95, 'aviso con ' + latency + ' ms: no supera el techo del modelo').toBeLessThanOrEqual(4000 + 2 * latency + 800);
      report('red-lenta-' + latency + 'ms-cumple-5s', { cumple: stats.p95 <= 5000, p95: stats.p95 });
    }
    expect(state.maxInflight, 'con red lenta nunca dos pulsos del mismo tema a la vez').toBeLessThanOrEqual(1);
    expect(state.foreign).toEqual([]);
    expect(problems.get(a.page)).toEqual([]);
    expect(problems.get(b.page)).toEqual([]);
    await a.context.close();
    await b.context.close();
  });

  test('pestaña oculta de la asesora B: cero solicitudes suyas mientras A sigue; al volver, la entrada nueva aparece', async ({ browser }) => {
    test.setTimeout(150000);
    const state = createState();
    const a = await advisor(browser, state, A);
    const b = await advisor(browser, state, B);
    await Promise.all([open(a.page), open(b.page)]);
    await expect(row(b.page, 'Camila Vélez')).toBeVisible();
    await sleep(8000);
    await visibility(b.page, 'hidden');
    await sleep(1500);
    const hiddenAt = Date.now();
    await sleep(2000);
    const sent = Date.now();
    state.arrive('Clienta Nueva H', 'Llegó con la pestaña oculta');
    const [ta] = await awaitAll(sent, [{ page: a.page, name: 'Clienta Nueva H' }], 'pestaña oculta');
    await sleep(28000);
    const until = Date.now();
    const pulseB = summary(polls(state, B, hiddenAt, until), (until - hiddenAt) / 1000);
    const pulseA = summary(polls(state, A, hiddenAt, until), (until - hiddenAt) / 1000);
    report('B-oculta', pulseB);
    report('A-visible-mientras-B-oculta', pulseA);
    report('A-ve-la-entrada-ms', { ms: ta });
    expect(pulseB.solicitudes, 'B oculta: cero solicitudes').toBe(0);
    expect(pulseA.solicitudes, 'A visible sigue con su pulso').toBeGreaterThan(8);
    await expect(row(b.page, 'Clienta Nueva H')).toHaveCount(0);
    const back = Date.now();
    await visibility(b.page, 'visible');
    await expect(row(b.page, 'Clienta Nueva H')).toBeVisible({ timeout: 5000 });
    report('B-regreso-visible-ms', { ms: Date.now() - back });
    // Ambas ocultas: el servidor no recibe ningún pulso.
    await visibility(a.page, 'hidden');
    await visibility(b.page, 'hidden');
    await sleep(1500);
    const both = Date.now();
    await sleep(25000);
    report('ambas-ocultas-25s', { solicitudes: polls(state, A, both).length + polls(state, B, both).length });
    expect(polls(state, A, both).length + polls(state, B, both).length).toBe(0);
    expect(state.foreign).toEqual([]);
    expect(problems.get(a.page)).toEqual([]);
    expect(problems.get(b.page)).toEqual([]);
    await a.context.close();
    await b.context.close();
  });

  test('navegar no duplica el pulso: abrir y cerrar chats y una segunda pestaña de la misma asesora comparten una sola líder', async ({ browser }) => {
    test.setTimeout(150000);
    const state = createState();
    const a = await advisor(browser, state, A);
    await open(a.page);
    await expect(row(a.page, 'Camila Vélez')).toBeVisible();
    await sleep(10000);
    const idleFrom = Date.now();
    await sleep(24000);
    const idle = summary(polls(state, A, idleFrom), 24);
    // Navegación sin recarga: abre y cierra chats.
    const navFrom = Date.now();
    for (let n = 0; n < 4; n++) {
      await row(a.page, 'Camila Vélez').click();
      await expect.poll(() => a.page.evaluate(() => window.location.hash)).toContain('/conversaciones/' + BOT);
      await sleep(2500);
      await a.page.goBack();
      await expect(row(a.page, 'Sofía Ríos')).toBeVisible();
      await sleep(2500);
    }
    const navSeconds = (Date.now() - navFrom) / 1000;
    const nav = summary(polls(state, A, navFrom), navSeconds);
    report('A-reposo-24s', idle);
    report('A-navegando', nav);
    // Misma cadencia por minuto (con el margen de la escalera, que vuelve a 2 s tras cada actividad de la persona).
    expect(nav.por_minuto, 'navegar no multiplica el pulso').toBeLessThanOrEqual(idle.por_minuto * 2 + 6);
    expect(state.maxInflight).toBeLessThanOrEqual(1);
    // Segunda pestaña de la misma asesora: la líder consulta y reparte.
    const second = await a.context.newPage();
    await open(second);
    await expect(row(second, 'Camila Vélez')).toBeVisible();
    await sleep(8000);
    const twoFrom = Date.now();
    await sleep(24000);
    const two = summary(polls(state, A, twoFrom), 24);
    report('A-dos-pestanas-24s', two);
    expect(two.solicitudes, 'dos pestañas visibles no duplican el pulso').toBeLessThanOrEqual(idle.solicitudes + 4);
    expect(state.maxInflight).toBeLessThanOrEqual(1);
    expect(state.foreign).toEqual([]);
    expect(problems.get(a.page)).toEqual([]);
    expect(problems.get(second)).toEqual([]);
    await a.context.close();
  });

  test('una hora simulada: sin timers acumulados, 0 solicitudes con la pestaña oculta y sin pulsos apilados', async ({ browser }) => {
    test.setTimeout(300000);
    const state = createState();
    const context = await browser.newContext({ viewport: { width: 1366, height: 768 } });
    await attach(context, state, A);
    const page = await context.newPage();
    await page.clock.install({ time: new Date() });
    await open(page);
    await expect(row(page, 'Camila Vélez')).toBeVisible();
    // Cuenta los timers vivos creados desde ahora (los de la carga no cuentan: solo importa el crecimiento).
    await page.evaluate(() => {
      const live = new Set();
      const intervals = new Set();
      const [st, ct, si, ci] = [window.setTimeout, window.clearTimeout, window.setInterval, window.clearInterval];
      window.setTimeout = function (fn, ms, ...rest) {
        let handle;
        const wrapped = typeof fn === 'function' ? (...args) => { live.delete(handle); return fn(...args); } : fn;
        handle = st.call(window, wrapped, ms, ...rest);
        live.add(handle);
        return handle;
      };
      window.clearTimeout = function (handle) { live.delete(handle); return ct.call(window, handle); };
      window.setInterval = function (fn, ms, ...rest) { const handle = si.call(window, fn, ms, ...rest); intervals.add(handle); return handle; };
      window.clearInterval = function (handle) { intervals.delete(handle); return ci.call(window, handle); };
      window.__timers = () => ({ timeouts: live.size, intervals: intervals.size });
    });
    const timers = () => page.evaluate(() => window.__timers());
    const clockNow = () => page.evaluate(() => Date.now());
    const startClock = await clockNow();
    const samples = [];
    let hiddenFrom = 0;
    let hiddenTo = 0;
    for (let step = 0; step <= 900; step++) {
      if (step === 300) { hiddenFrom = Date.now(); await visibility(page, 'hidden'); }
      if (step === 450) state.say(BOT, 'Mensaje de la media hora'); // llega mientras la pestaña está oculta
      if (step === 600) { hiddenTo = Date.now(); await visibility(page, 'visible'); }
      if (step > 0) { await page.clock.runFor(4000); await sleep(35); }
      if (step % 150 === 0) samples.push({ minuto: Math.floor((step * 4) / 60), ...(await timers()), solicitudes: polls(state, A).length });
      if (step === 610) await expect(row(page, 'Camila Vélez')).toContainText('Mensaje de la media hora', { timeout: 6000 });
    }
    const simulated = Math.round(((await clockNow()) - startClock) / 1000);
    report('hora-simulada-muestras', samples);
    report('hora-simulada-duracion', { simulado_s: simulated });
    const all = polls(state, A);
    const hiddenPolls = polls(state, A, hiddenFrom + 1000, hiddenTo);
    report('hora-simulada-solicitudes', { total: all.length, control: all.filter((c) => c.endpoint === 'control').length, threads: all.filter((c) => c.endpoint === 'threads').length, c200: all.filter((c) => c.status === 200).length, con_pestana_oculta: hiddenPolls.length });
    // La primera muestra se toma justo tras instalar el contador (aún sin los timers de la carga): la base es la segunda.
    const first = samples[1];
    const last = samples[samples.length - 1];
    expect(simulated, 'se simuló al menos una hora').toBeGreaterThanOrEqual(3600);
    expect(last.timeouts - first.timeouts, 'los timers vivos no crecen durante la hora').toBeLessThanOrEqual(2);
    expect(Math.max(...samples.map((s) => s.timeouts)), 'techo absoluto de timers vivos').toBeLessThanOrEqual(6);
    expect(last.intervals - first.intervals, 'sin intervalos acumulados').toBeLessThanOrEqual(1);
    expect(hiddenPolls.length, 'con la pestaña oculta 20 min simulados no hay solicitudes').toBe(0);
    // Hora completa a 4 s por tema: ≈ 900 por tema. El tope cubre el arranque a 2 s.
    expect(all.length).toBeLessThanOrEqual(2 * 900 + 40);
    expect(state.maxInflight).toBeLessThanOrEqual(1);
    expect(state.foreign).toEqual([]);
    expect(problems.get(page)).toEqual([]);
    await context.close();
  });

  for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
    test(`asesora B: navegación nativa, teclado, recuperación tras un error y permiso retirado sin afectar a A (${viewport.width} × ${viewport.height})`, async ({ browser }) => {
      test.setTimeout(150000);
      const state = createState();
      const a = await advisor(browser, state, A);
      const b = await advisor(browser, state, B, viewport);
      await Promise.all([open(a.page), open(b.page)]);
      await expect(row(b.page, 'Sofía Ríos')).toBeVisible();
      if (viewport.width > 782) await expect(b.page.locator('#adminmenuwrap')).toBeVisible();
      else await expect(b.page.locator('#wp-admin-bar-menu-toggle')).toBeVisible();
      await expect(b.page.locator('#wpadminbar')).toBeVisible();
      await noLeak(state, b.page);
      // Teclado: la fila se alcanza con foco y se abre con Enter.
      const target = row(b.page, 'Camila Vélez');
      await target.focus();
      await expect(target).toBeFocused();
      await b.page.keyboard.press('Enter');
      await expect.poll(() => b.page.evaluate(() => window.location.hash)).toContain('/conversaciones/' + BOT);
      await b.page.goBack();
      await expect(row(b.page, 'Camila Vélez')).toBeVisible();
      // Un hilo ajeno por URL directa no se abre ni revela nada (404 uniforme).
      await open(b.page, '#/conversaciones/' + MINE);
      await sleep(2500);
      expect(await b.page.locator('#bsc-chat-app').innerText()).not.toContain('Daniela Torres');
      await open(b.page);
      await expect(row(b.page, 'Camila Vélez')).toBeVisible();
      // Error de red: la lista conserva lo último, y al volver el servidor el aviso llega sin recargar.
      state.down[B] = true;
      await sleep(4500);
      await expect(row(b.page, 'Camila Vélez')).toBeVisible();
      state.down[B] = false;
      await b.page.evaluate(() => window.dispatchEvent(new Event('online')));
      const sent = Date.now();
      state.say(BOT, 'Mensaje tras la recuperación');
      await expect(row(b.page, 'Camila Vélez')).toContainText('Mensaje tras la recuperación', { timeout: 12000 });
      report('recuperacion-B-ms-' + viewport.width, { ms: Date.now() - sent });
      // Permiso retirado a B: su lista se purga y se detiene; A sigue recibiendo avisos.
      state.caps[B] = state.caps[B].filter((cap) => cap !== 'bsc_chat_read');
      await expect(b.page.locator('.bsc-conv__row')).toHaveCount(0, { timeout: 9000 });
      await expect(b.page.getByText('Camila Vélez')).toHaveCount(0);
      const after = Date.now();
      state.say(BOT, 'Después de retirar a B');
      await expect(row(a.page, 'Camila Vélez')).toContainText('Después de retirar a B', { timeout: 8000 });
      await sleep(6000);
      expect(polls(state, B, after).filter((call) => call.endpoint === 'threads').length, 'tras el 403 el tema de B se detiene').toBe(0);
      expect(state.foreign).toEqual([]);
      expect(problems.get(a.page)).toEqual([]);
      await a.context.close();
      await b.context.close();
    });
  }
});
