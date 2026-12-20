const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// PERF04: coste del refresco. Mide solicitudes por minuto y bytes con la pestaña visible y oculta, la latencia de un aviso
// y que los pedidos solo se piden con la columna de Venta a la vista. El servidor REST es un doble en memoria que emula ETag y 304.
// Reutiliza la carcasa de MSG01 y un servidor doble que implementa `query`, `channel`, `cursor` y `limit` como PERF03.
// BSC_PERF04_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_PERF04_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_PERF04_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_PERF04_BUNDLE || '';
const cssFile = process.env.BSC_PERF04_CSS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
let asUser = ME;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps) {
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
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(asUser)], { encoding: 'utf8', env: process.env });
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
const SOFIA = id(1); // por revisar
const MINE = id(2); // en atención, mía
const BOT = id(3); // con el bot
const DONE = id(4); // resuelta
const OTHER = id(5); // de otra asesora
const etagOf = (value) => '"' + crypto.createHash('md5').update(JSON.stringify(value)).digest('hex') + '"';

function thread(n, over) {
  return { id: id(n), channel: 'whatsapp', state: 'bot', version: 1, display_name: 'Clienta ' + n, last_at: iso(30), unread: 0, verified: false, preview: 'Hola ' + n, ...over };
}

function seed() {
  const threads = [
    thread(1, { id: SOFIA, display_name: 'Sofía Ríos', state: 'waiting', waiting_since: iso(12), reason: 'Pidió una asesora', unread: 2, preview: '¿Me ayuda una asesora?', last_at: iso(2) }),
    thread(2, { id: MINE, display_name: 'Daniela Torres', state: 'human', owner_id: ME, preview: 'Perfecto, ya pagué', last_at: iso(5), window_until: iso(-600) }),
    thread(3, { id: BOT, display_name: 'Camila Vélez', state: 'bot', preview: '¿Tienen el de 100 ml?', last_at: iso(20) }),
    thread(4, { id: DONE, display_name: 'Isabel López', state: 'resolved', preview: 'Gracias por la ayuda', last_at: iso(300) }),
    thread(5, { id: OTHER, display_name: 'Valentina Parra', state: 'human', owner_id: 6, preview: 'Quedo pendiente', last_at: iso(40) }),
  ];
  for (let n = 6; n <= 30; n++) threads.push(thread(n, { display_name: 'Clienta Lote ' + n, last_at: iso(100 + n) }));
  const messages = {};
  threads.forEach((item) => { messages[item.id] = [{ id: id(1000 + Number(item.id.slice(-3))), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body: item.preview, delivery: 'received', at: iso(60) }]; });
  const line = { product: { product_id: 11, label: 'Centella Light Cleansing Oil', variant_key: '200 ml', unit_cents: 9990000, available: true }, quantity: 1, total_cents: 9990000 };
  const carts = { [MINE]: { id: id(900), thread_id: MINE, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line], subtotal_cents: 9990000 } };
  return { threads, messages, carts };
}

// Servidor sintético con estado. Emula ETag / If-None-Match en `control` y `threads` y cuenta cada solicitud (estado y bytes).
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], foreign: [], down: false, ...over };
  const find = (threadId) => state.threads.find((item) => item.id === threadId);
  const allowed = (cap) => state.caps.includes(cap);
  state.say = (threadId, body) => {
    const list = state.messages[threadId];
    const item = find(threadId);
    list.push({ id: id(2000 + list.length + Math.floor(Math.random() * 1000)), thread_id: threadId, sequence: list.length + 1, author: 'customer', kind: 'text', body, delivery: 'received', at: new Date().toISOString() });
    item.version += 1;
    item.last_at = new Date().toISOString();
    item.preview = body;
    item.unread += 1;
  };
  // Cualquier destino que no sea el sitio de prueba (proveedores reales incluidos) se corta y se cuenta.
  await context.route((url) => url.origin !== ORIGIN, (route) => { state.foreign.push(route.request().url()); return route.abort('blockedbyclient'); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps), 'supervised'), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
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
    const call = { endpoint: endpoint.replace(/^threads\/[^/]+/, 'threads/{id}'), raw: endpoint, method: req.method(), inm: Boolean(req.headers()['if-none-match']), status: 0, bytes: 0, at: Date.now() };
    state.calls.push(call);
    if (state.down) { call.status = -1; return route.abort('failed'); }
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
      return route.fulfill({ status: 200, json: data, headers: { ETag: tag } });
    };
    if (endpoint === 'control') return tagged({ mode: 'supervised', degraded: false, channels: [], attention: { waiting: state.threads.filter((t) => t.state === 'waiting').length, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (endpoint === 'agents') return allowed('bsc_chat_assign') ? json(200, { items: [{ user_id: ME, display_name: 'Marcela (yo)' }] }) : json(403, {});
    if (endpoint === 'threads' && req.method() === 'GET') {
      if (!allowed('bsc_chat_read')) return json(403, {});
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      const page = state.threads.slice(start, start + limit);
      return tagged({ items: page.map((item) => ({ ...item })), ...(start + limit < state.threads.length ? { next_cursor: String(start + limit) } : {}) });
    }
    const match = endpoint.match(/^threads\/([^/]+)(?:\/(\w+))?$/);
    if (!match) return json(404, {});
    const [, threadId, action] = match;
    const item = find(threadId);
    if (!item) return json(404, {});
    if (req.method() === 'GET' && !action) return json(200, { ...item });
    if (req.method() === 'GET' && action === 'messages') return json(200, { items: state.messages[threadId].slice(-50) });
    if (req.method() === 'GET' && action === 'cart') return json(200, state.carts[threadId] || { id: '', thread_id: threadId, version: 0, status: 'empty', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
    if (req.method() === 'GET' && action === 'orders') return json(200, { items: [] });
    return json(404, {});
  });
  return state;
}

const POLLS = ['control', 'threads'];
const polls = (state, since = 0) => state.calls.filter((call) => POLLS.includes(call.endpoint) && call.at >= since);
const orders = (state, since = 0) => state.calls.filter((call) => call.endpoint === 'threads/{id}/orders' && call.at >= since);
function summary(calls, seconds) {
  const out = { solicitudes: calls.length, por_minuto: Math.round((calls.length * 60) / seconds * 10) / 10, c304: calls.filter((c) => c.status === 304).length, c200: calls.filter((c) => c.status === 200).length, bytes: calls.reduce((sum, c) => sum + c.bytes, 0) };
  out.bytes_por_minuto = Math.round((out.bytes * 60) / seconds);
  return out;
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
async function open(page, hash = '#/conversaciones', viewport = { width: 1366, height: 768 }, ready = '#bsc-chat-app .bsc-conv') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready)).toBeVisible();
}
const row = (page, name) => page.locator('.bsc-conv__row', { hasText: name });

test.beforeEach(() => { asUser = ME; });

test.describe('PERF04 · coste del refresco sin perder avisos', () => {
  test('60 s en reposo con la pestaña visible: solicitudes por minuto, 304 y bytes; cero pedidos con el panel cerrado', async ({ context, page }) => {
    test.setTimeout(120000);
    const state = await serve(context);
    await open(page);
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    await sleep(8000); // La escalera ya está en su techo.
    const start = Date.now();
    await sleep(60000);
    const window = (state.calls.filter((call) => call.at >= start));
    const pulso = window.filter((call) => POLLS.includes(call.endpoint));
    const seconds = 60;
    report('reposo-visible-total', summary(pulso, seconds));
    report('reposo-visible-threads', summary(pulso.filter((c) => c.endpoint === 'threads'), seconds));
    report('reposo-visible-control', summary(pulso.filter((c) => c.endpoint === 'control'), seconds));
    expect(orders(state, 0).length, 'sin hilo abierto no se piden pedidos').toBe(0);
    expect(window.filter((c) => !POLLS.includes(c.endpoint)).length, 'en reposo solo salen los dos temas del pulso').toBe(0);
    const sum = summary(pulso, seconds);
    expect(sum.c200, 'sin cambios todo son 304').toBe(0);
    expect(sum.bytes).toBe(0);
    // Techo de 4 s por tema: ≈15 solicitudes por minuto y tema. Con 2 temas, como mucho 36 (margen de arranque y reloj).
    expect(sum.solicitudes).toBeLessThanOrEqual(36);
    expect(sum.solicitudes).toBeGreaterThanOrEqual(24);
    expect(state.foreign, 'cero solicitudes a proveedores reales').toEqual([]);
    expect(problems.get(page)).toEqual([]);
  });

  test('pestaña oculta: cero solicitudes; al volver se actualiza; dos pestañas visibles comparten un solo pulso', async ({ context, page }) => {
    test.setTimeout(120000);
    const state = await serve(context);
    await open(page);
    await expect(row(page, 'Camila Vélez')).toBeVisible();
    await sleep(6000);
    const single = Date.now();
    await sleep(20000);
    const alone = summary(polls(state, single), 20);
    // Segunda pestaña visible del mismo navegador: la líder consulta y reparte.
    const other = await context.newPage();
    await open(other);
    await expect(row(other, 'Camila Vélez')).toBeVisible();
    await sleep(6000);
    const both = Date.now();
    await sleep(20000);
    const two = summary(polls(state, both), 20);
    report('una-pestana-20s', alone);
    report('dos-pestanas-20s', two);
    expect(two.solicitudes, 'dos pestañas visibles no duplican el pulso').toBeLessThanOrEqual(alone.solicitudes + 4);
    await other.close();
    // Todas las pestañas ocultas: nadie consulta.
    await sleep(6000);
    await visibility(page, 'hidden');
    await sleep(1500);
    const hiddenAt = Date.now();
    await sleep(30000);
    const hidden = summary(polls(state, hiddenAt), 30);
    report('oculta-30s', hidden);
    expect(hidden.solicitudes, 'oculta: cero solicitudes').toBe(0);
    state.say(BOT, 'Mensaje mientras estaba oculta');
    const back = Date.now();
    await visibility(page, 'visible');
    await expect(row(page, 'Camila Vélez')).toContainText('Mensaje mientras estaba oculta', { timeout: 5000 });
    report('regreso-visible-ms', { ms: Date.now() - back });
    expect(state.foreign).toEqual([]);
    expect(problems.get(page)).toEqual([]);
  });

  test('un aviso llega en p95 ≤ 5 s con la bandeja en calma, y una ráfaga se ve completa', async ({ context, page }) => {
    test.setTimeout(120000);
    const state = await serve(context);
    await open(page);
    await expect(row(page, 'Camila Vélez')).toBeVisible();
    await sleep(10000); // La escalera ya está en su techo (4 s).
    const waits = [3500, 1200, 5200, 2300, 4100, 800, 6000, 2900, 3300, 4700]; // semilla fija
    const latencies = [];
    for (let n = 0; n < waits.length; n++) {
      await sleep(waits[n]);
      const text = 'Aviso número ' + (n + 1);
      const sent = Date.now();
      state.say(BOT, text);
      await expect(row(page, 'Camila Vélez')).toContainText(text, { timeout: 8000 });
      latencies.push(Date.now() - sent);
    }
    const sorted = [...latencies].sort((a, b) => a - b);
    const p95 = sorted[Math.ceil(0.95 * sorted.length) - 1];
    report('latencia-aviso-ms', { muestras: latencies, p50: sorted[Math.floor(sorted.length / 2)], p95, max: sorted[sorted.length - 1] });
    expect(p95).toBeLessThanOrEqual(5000);
    // Ráfaga: 6 mensajes seguidos en tres hilos; todos quedan visibles y con su recuento en la siguiente lectura.
    for (let n = 1; n <= 6; n++) state.say([BOT, SOFIA, OTHER][n % 3], 'Ráfaga ' + n);
    await expect(row(page, 'Camila Vélez')).toContainText(/Ráfaga [36]/, { timeout: 6000 });
    await expect(row(page, 'Sofía Ríos')).toContainText(/Ráfaga [14]/, { timeout: 6000 });
    await expect(row(page, 'Valentina Parra')).toContainText(/Ráfaga [25]/, { timeout: 6000 });
    expect(state.foreign).toEqual([]);
    expect(problems.get(page)).toEqual([]);
  });

  test('permiso retirado: la lista se purga y no hay más consultas; con el permiso de vuelta la primera lectura es 200 completa', async ({ context, page }) => {
    test.setTimeout(90000);
    const state = await serve(context);
    await open(page);
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    await sleep(5000);
    state.caps = ALL.filter((cap) => cap !== 'bsc_chat_read');
    const lost = Date.now();
    await expect(page.locator('.bsc-conv__row')).toHaveCount(0, { timeout: 9000 });
    await expect(page.getByText('Sofía Ríos')).toHaveCount(0);
    report('permiso-retirado-ms', { ms: Date.now() - lost });
    const after = Date.now();
    await sleep(9000);
    expect(polls(state, after).filter((call) => call.endpoint === 'threads').length, 'tras un 403 el tema se detiene').toBe(0);
    state.caps = ALL;
    const before = state.calls.length;
    await open(page);
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    const first = state.calls.slice(before).find((call) => call.endpoint === 'threads');
    expect(first.inm, 'la primera lectura tras volver no es condicional').toBe(false);
    expect(first.status).toBe(200);
    expect(first.bytes).toBeGreaterThan(0);
    expect(state.foreign).toEqual([]);
  });

  test('los pedidos solo se piden con la columna de Venta a la vista (1366 × 768 y 390 × 844)', async ({ context, page }) => {
    test.setTimeout(120000);
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__detail')).toBeVisible();
    await expect.poll(() => orders(state).length, { timeout: 5000 }).toBeGreaterThan(0);
    // Cierra la Venta: ya no se piden pedidos, ni siquiera en el siguiente ciclo de 10 s.
    await page.getByRole('button', { name: '← Volver al chat' }).click();
    await expect(page.locator('.bsc-conv__detail')).toBeHidden();
    const closed = Date.now();
    await sleep(12000);
    expect(orders(state, closed).length, 'columna de Venta cerrada: cero pedidos').toBe(0);
    // Móvil: el chat abierto no muestra la Venta (la oculta el ancho), así que tampoco hay pedidos.
    const mobile = await context.newPage();
    const before = orders(state).length;
    await open(mobile, '#/conversaciones/' + MINE, { width: 390, height: 844 });
    await expect(mobile.locator('.bsc-conv__detail')).toBeHidden();
    const narrow = Date.now();
    await sleep(12000);
    expect(orders(state, narrow).length, 'chat en móvil sin Venta a la vista: cero pedidos').toBe(0);
    expect(orders(state).length).toBe(before);
    // Al abrir la Venta en móvil sí se piden.
    await open(mobile, '#/conversaciones/' + MINE + '/carrito', { width: 390, height: 844 });
    await expect(mobile.locator('.bsc-conv__detail')).toBeVisible();
    await expect.poll(() => orders(state, narrow).length, { timeout: 5000 }).toBeGreaterThan(0);
    expect(state.foreign).toEqual([]);
    expect(problems.get(page)).toEqual([]);
    expect(problems.get(mobile)).toEqual([]);
  });

  for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
    test(`navegación nativa, teclado y recuperación tras un error (${viewport.width} × ${viewport.height})`, async ({ context, page }) => {
      test.setTimeout(90000);
      const state = await serve(context);
      await open(page, '#/conversaciones', viewport);
      await expect(row(page, 'Sofía Ríos')).toBeVisible();
      // Navegación nativa de WordPress a la vista (en móvil, su botón de menú).
      // Con WordPress en móvil el menú nativo se pliega y se abre con el botón de la barra superior.
      if (viewport.width > 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      else await expect(page.locator('#wp-admin-bar-menu-toggle')).toBeVisible();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      // Teclado: la fila se alcanza con Tab y se abre con Enter.
      const target = row(page, 'Camila Vélez');
      await target.focus();
      await expect(target).toBeFocused();
      await page.keyboard.press('Enter');
      await expect.poll(() => page.evaluate(() => window.location.hash)).toContain('/conversaciones/' + BOT);
      await page.goBack();
      await expect(row(page, 'Camila Vélez')).toBeVisible();
      // Error de red: la lista conserva lo último, y al volver el servidor el aviso llega sin recargar.
      state.down = true;
      await sleep(4500);
      await expect(row(page, 'Camila Vélez')).toBeVisible();
      state.down = false;
      await page.evaluate(() => window.dispatchEvent(new Event('online')));
      state.say(BOT, 'Mensaje tras la recuperación');
      await expect(row(page, 'Camila Vélez')).toContainText('Mensaje tras la recuperación', { timeout: 12000 });
      expect(state.foreign).toEqual([]);
      expect(problems.get(page)).toEqual([]);
    });
  }
});
