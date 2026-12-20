const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const os = require('node:os');
const fs = require('node:fs');
const path = require('node:path');

// UX06: una entrada en BSC y navegación por tareas. Arnés de MSG01 (carcasa de wp-admin con las hojas reales, página PHP real de
// App::render, REST sintético con estado). El bundle y el CSS se compilan en una carpeta temporal (BSC_UX06_OUT o la del sistema) y se
// sirven en lugar de assets/: no se escribe en el árbol versionado. Datos inventados; ninguna petición sale de example.invalid.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const theme = path.resolve(__dirname, '../../..');
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
let asUser = ME;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

let bundleDir = '';
test.beforeAll(async () => {
  const { build } = require('../../../tools/build-bsc-chat-app.cjs');
  const files = await build();
  bundleDir = fs.mkdtempSync(path.join(process.env.BSC_UX06_OUT || os.tmpdir(), 'bsc-ux06-'));
  fs.writeFileSync(path.join(bundleDir, 'app.js'), files['plugins/bsc-chat/assets/app/app.js']);
  const sass = require(path.join(theme, 'node_modules/sass'));
  fs.writeFileSync(path.join(bundleDir, 'app.css'), sass.compile(path.join(theme, 'sass/plugins/bsc-chat/assets/css/app.scss')).css);
});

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

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const id = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
const SOFIA = id(1); // por revisar
const MINE = id(2); // en atención, mía
const BOT = id(3); // con el bot
const DONE = id(4); // resuelta
const OTHER = id(5); // en atención, de otra asesora
const IG = id(6); // Instagram con el bot
const CLOSED = id(7); // mía, fuera de ventana
const LONG = id(8); // mía, historial largo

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
    thread(6, { id: IG, display_name: 'Mateo García', channel: 'instagram', state: 'bot', preview: 'Estoy buscando un protector', last_at: iso(15) }),
    thread(7, { id: CLOSED, display_name: 'Andrea Luna', state: 'human', owner_id: ME, preview: 'Gracias', last_at: iso(1500), window_until: iso(60) }),
    thread(8, { id: LONG, display_name: 'María José Gil', state: 'human', owner_id: ME, preview: 'Mensaje 60', last_at: iso(10), window_until: iso(-600) }),
  ];
  const messages = {};
  const add = (threadId, author, body, minutes, extra = {}) => {
    const list = messages[threadId] = messages[threadId] || [];
    list.push({ id: id(1000 + Object.values(messages).flat().length), thread_id: threadId, sequence: list.length + 1, author, kind: 'text', body, delivery: author === 'customer' ? 'received' : 'delivered', at: iso(minutes), ...extra });
  };
  add(SOFIA, 'customer', '¡Hola! Vi el aceite de centella. ¿Con qué lo puedo combinar?', 8);
  add(SOFIA, 'bot', '¡Hola, Sofía! Después del aceite va la espuma. ¿Te muestro los dos?', 7);
  add(SOFIA, 'customer', '¿Me ayuda una asesora?', 2);
  add(MINE, 'customer', 'Quiero pagar el pedido', 9);
  add(MINE, 'agent', 'Claro, te envío el enlace de pago.', 7, { actor_name: 'Marcela', delivery: 'uncertain' });
  add(MINE, 'customer', 'Perfecto, ya pagué', 5);
  add(BOT, 'customer', '¿Tienen el de 100 ml?', 20);
  add(DONE, 'customer', 'Gracias por la ayuda', 300);
  add(OTHER, 'customer', 'Quedo pendiente', 40);
  add(IG, 'customer', 'Estoy buscando un protector', 15);
  add(CLOSED, 'customer', 'Gracias', 1500);
  for (let n = 1; n <= 60; n++) add(LONG, n % 2 ? 'customer' : 'agent', 'Mensaje ' + n, 120 - n, n % 2 ? {} : { actor_name: 'Marcela' });
  const line = (product, label, variant, unit, quantity) => ({ product: { product_id: product, label, variant_key: variant, unit_cents: unit, available: true }, quantity, total_cents: unit * quantity });
  const carts = {
    [MINE]: { id: id(900), thread_id: MINE, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line(11, 'Centella Light Cleansing Oil', '200 ml', 9990000, 1), line(12, 'Centella Ampoule Foam', '125 ml', 6990000, 1)], subtotal_cents: 16980000 },
  };
  return { threads, messages, carts };
}

// Servidor sintético con estado. Todo cuelga del contexto, así varias pestañas comparten servidor.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], keys: new Map(), down: false, lose: null, mode: 'supervised', folded: false, delay: 0, ...over };
  const find = (threadId) => state.threads.find((item) => item.id === threadId);
  const allowed = (cap) => state.caps.includes(cap);
  state.say = (threadId, author, body, extra = {}) => {
    const list = state.messages[threadId];
    const item = find(threadId);
    list.push({ id: id(2000 + list.length + Math.floor(Math.random() * 1000)), thread_id: threadId, sequence: list.length + 1, author, kind: 'text', body, delivery: author === 'customer' ? 'received' : 'delivered', at: new Date().toISOString(), ...extra });
    item.version += 1;
    item.last_at = new Date().toISOString();
    item.preview = body;
    if (author === 'customer') item.unread += 1;
  };
  state.steal = (threadId, owner = 6) => { const item = find(threadId); item.state = 'human'; item.owner_id = owner; item.version += 1; };
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps), state.mode), { folded: state.folded, styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>'));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(path.join(bundleDir, 'app.js')), contentType: 'text/javascript' });
    if (url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(path.join(bundleDir, 'app.css')), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const call = { endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams, time: Date.now() };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    if (req.method() === 'POST') {
      const held = (state.gates || []).find((g) => !g.used && g.match(call));
      if (held) { held.used = true; held.calls.push(call); await held.wait; if (held.fail) return route.abort('failed'); }
    }
    const json = (status, data) => route.fulfill({ status, json: data });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (state.status && state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'agents') return allowed('bsc_chat_assign') ? json(200, { items: [{ user_id: ME, display_name: 'Marcela (yo)' }, { user_id: 6, display_name: 'Camila Asesora' }] }) : json(403, {});
    if (endpoint === 'threads' && req.method() === 'GET') {
      if (!allowed('bsc_chat_read')) return json(403, {});
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      const page = state.threads.slice(start, start + limit);
      return json(200, { items: page.map((item) => ({ ...item })), ...(start + limit < state.threads.length ? { next_cursor: String(start + limit) } : {}) });
    }
    const match = endpoint.match(/^threads\/([^/]+)(?:\/(\w+))?$/);
    if (!match) return json(404, {});
    const [, threadId, action] = match;
    const item = find(threadId);
    if (!item) return json(404, {});
    if (req.method() === 'GET' && !action) return json(200, { ...item });
    if (req.method() === 'GET' && action === 'messages') {
      const before = Number(url.searchParams.get('before') || 0);
      const limit = Number(url.searchParams.get('limit') || 50);
      const all = state.messages[threadId].filter((message) => !before || message.sequence < before);
      const items = all.slice(-limit);
      return json(200, { items, ...(all.length > items.length ? { next_cursor: String(items[0].sequence) } : {}) });
    }
    if (req.method() === 'GET' && action === 'cart') {
      if (!allowed('bsc_chat_sell')) return json(403, {});
      // SEC01: un hilo propio sin bolsa responde 200 vacía con versión 0 (el 404 es de lo inaccesible).
      return json(200, state.carts[threadId] || { id: '', thread_id: threadId, version: 0, status: 'empty', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
    }
    // Escrituras: permiso, idempotencia, versión y efecto.
    const need = { read: 'bsc_chat_read', take: 'bsc_chat_reply', messages: 'bsc_chat_reply', resume: 'bsc_chat_reply', resolve: 'bsc_chat_reply', notes: 'bsc_chat_notes', assign: 'bsc_chat_assign' }[action];
    if (!need || !allowed(need)) return json(403, {});
    const replay = state.keys.get(call.key);
    if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    if (action === 'read') { item.unread = 0; return json(200, { ...item }); }
    if (body.version !== item.version) return json(409, {});
    let status = 200;
    let result;
    if (action === 'take') {
      if (!['waiting', 'bot'].includes(item.state)) return json(409, {});
      Object.assign(item, { state: 'human', owner_id: ME, unread: 0, version: item.version + 1 });
      result = { ...item };
    } else if (action === 'messages' || action === 'notes') {
      const list = state.messages[threadId];
      result = { id: id(3000 + list.length), thread_id: threadId, sequence: list.length + 1, author: 'agent', actor_name: 'Marcela', kind: action === 'notes' ? 'note' : 'text', body: body.text, delivery: action === 'notes' ? 'internal' : 'pending', at: new Date().toISOString() };
      if (action === 'messages') { list.push(result); item.preview = body.text; item.last_at = result.at; }
      item.version += 1;
      status = action === 'notes' ? 201 : 202;
      state.effects = (state.effects || 0) + 1;
    } else if (action === 'resume') {
      Object.assign(item, { state: 'bot', version: item.version + 1 });
      delete item.owner_id;
      result = { ...item };
    } else if (action === 'resolve') {
      Object.assign(item, { state: 'resolved', version: item.version + 1 });
      result = { ...item };
    } else if (action === 'assign') {
      Object.assign(item, { owner_id: body.assignee_id, version: item.version + 1 });
      result = { ...item };
    }
    state.keys.set(call.key, { post: req.postData(), status, json: result });
    // La respuesta se pierde después de que el servidor aplicó el efecto.
    if (state.lose === action) { state.lose = null; return route.abort('failed'); }
    return json(status, result);
  });
  return state;
}

const writes = (state, action) => state.calls.filter((call) => call.method === 'POST' && call.endpoint.endsWith('/' + action));

const problems = new WeakMap();
async function open(page, hash = '#/conversaciones', viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-conv') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    // Los errores de red de recursos (404 de «sin bolsa», fallos provocados) los decide el servidor doble; el resto sí cuenta.
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready)).toBeVisible();
}


const row = (page, name) => page.locator('.bsc-conv__row', { hasText: name });
const panelsNow = (page) => page.evaluate(() => ['.bsc-conv__list', '.bsc-conv__thread', '.bsc-conv__detail'].filter((selector) => {
  const node = document.querySelector(selector);
  return node && node.getBoundingClientRect().width > 0 && getComputedStyle(node).display !== 'none';
}));
const visiblePanels = async (page, expected) => { await expect.poll(() => panelsNow(page), { timeout: 5000 }).toEqual(expected); return expected; };
const hash = (page) => page.evaluate(() => window.location.hash);



// ---- UX06 ----
const stored = (page) => page.evaluate(() => JSON.stringify({ session: Object.entries(window.sessionStorage), local: Object.entries(window.localStorage).filter(([key]) => !/^bsc-chat-lease/.test(key)) }));
const SECTIONS = [
  ['Inicio', '#/inicio', 'Centro de control'],
  ['Conversaciones', '#/conversaciones', 'Conversaciones'],
  ['Campañas', '#/campanas', 'Campañas'],
  ['Automatizaciones', '#/automatizaciones/seguimiento', null],
  ['Asistente', '#/asistente/personalidad', null],
  ['Informes', '#/reportes', null],
  ['Equipo', '#/equipo/horarios', null],
  ['Ajustes', '#/ajustes/canales', null],
];
const menuButton = (page) => page.getByRole('button', { name: 'Más secciones de Chat BSC' });
const heading = (page) => page.locator('#bsc-chat-app h1').first();
// Cualquier petición que no sea del sitio de pruebas sería un proveedor real: no debe existir ninguna.
const watchExternal = (page) => {
  const list = [];
  page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) list.push(u); });
  return list;
};
const endpoints = (state) => [...new Set(state.calls.map((call) => call.endpoint.split('?')[0].replace(/^threads\/[^/]+/, 'threads/:id')))];

test.beforeEach(() => { asUser = ME; });

test.describe('UX06 · una entrada en BSC y navegación por tareas', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('las ocho secciones se recorren desde Secciones, sin recargar, con el lateral de WP y una sola cabecera', async ({ context, page }) => {
    const state = await serve(context);
    const external = watchExternal(page);
    await open(page, '#/inicio', { width: 1366, height: 768 }, '#bsc-chat-app h1');
    await page.evaluate(() => { window.__sinRecarga = document.querySelector('.bsc-app__bar'); });
    for (const [name, target] of SECTIONS) {
      await menuButton(page).click();
      const link = page.locator('.bsc-conv__options').getByRole('link', { name, exact: true });
      await expect(link).toBeVisible();
      await link.click();
      await expect(menuButton(page)).toHaveAttribute('aria-expanded', 'false');
      await expect.poll(() => hash(page)).toContain('#/' + target.split('/')[1]);
      await expect(heading(page)).toBeVisible();
      await menuButton(page).click();
      await expect(page.locator('.bsc-conv__options').getByRole('link', { name, exact: true })).toHaveAttribute('aria-current', 'page');
      await page.keyboard.press('Escape');
      await expect(menuButton(page)).toBeFocused();
      await expect(page.locator('.bsc-conv__options')).toHaveCount(0);
      await expect(page.locator('#adminmenuwrap')).toBeVisible();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(await page.evaluate(() => window.__sinRecarga === document.querySelector('.bsc-app__bar'))).toBe(true);
      expect(await page.locator('.bsc-app__bar').count()).toBe(1);
      expect(await page.locator('nav.bsc-app__tabs').count()).toBeLessThanOrEqual(1);
    }
    // Ninguna sección repite la entrada de BSC en el menú nativo: Chat BSC es una sola.
    await expect(page.locator('#adminmenu .wp-submenu a', { hasText: 'Chat BSC' })).toHaveCount(1);
    expect(external).toEqual([]);
  });

  test('acceso directo: Conversaciones desde el resto del panel e Inicio desde la bandeja; Atrás y Adelante lo siguen', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/asistente/conocimiento', { width: 1366, height: 768 }, '#bsc-chat-app h1');
    const shortcut = page.locator('.bsc-conv__home');
    await expect(shortcut).toHaveText('Conversaciones');
    await expect(shortcut).toHaveAttribute('href', '#/conversaciones');
    await shortcut.click();
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
    await expect(page.locator('.bsc-conv__home')).toHaveText('Inicio');
    await page.locator('.bsc-conv__home').click();
    await expect(heading(page)).toHaveText('Centro de control');
    await page.goBack();
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
    await page.goBack();
    await expect(heading(page)).toHaveText('Conocimiento del asistente');
    await page.goForward();
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
  });

  test('enlace profundo de Informes: abre, sobrevive a recargar y a Atrás, y conserva el lateral', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/reportes/productos', { width: 1366, height: 768 }, '#bsc-chat-app h1');
    await expect(heading(page)).toBeVisible();
    await menuButton(page).click();
    await expect(page.locator('.bsc-conv__options').getByRole('link', { name: 'Informes', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.keyboard.press('Escape');
    await page.reload();
    await expect(heading(page)).toBeVisible();
    expect(await hash(page)).toBe('#/reportes/productos');
    await page.evaluate(() => { location.hash = '#/reportes/horas'; });
    await expect.poll(() => hash(page)).toBe('#/reportes/horas');
    await page.goBack();
    await expect.poll(() => hash(page)).toBe('#/reportes/productos');
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(state.calls.every((call) => !/^threads/.test(call.endpoint))).toBe(true);
  });

  test('de un hilo a Ajustes y de vuelta con Atrás: el mismo hilo y el borrador siguen ahí, sin recarga', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE, { width: 1366, height: 768 });
    await page.evaluate(() => { window.__sinRecarga = 1; });
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await page.getByLabel('Respuesta al cliente').fill('Borrador de UX06');
    await menuButton(page).click();
    await page.locator('.bsc-conv__options').getByRole('link', { name: 'Ajustes', exact: true }).click();
    await expect.poll(() => hash(page)).toBe('#/ajustes/canales');
    await expect(heading(page)).toBeVisible();
    await expect(page.locator('.bsc-conv__thread')).toHaveCount(0);
    await page.goBack();
    await expect.poll(() => hash(page)).toBe('#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.locator('.bsc-conv__row[aria-current="true"], .bsc-conv__row[aria-selected="true"], .bsc-conv__row[aria-current="page"]')).toContainText('Daniela Torres');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Borrador de UX06');
    expect(await page.evaluate(() => window.__sinRecarga)).toBe(1);
    expect(writes(state, 'messages')).toHaveLength(0);
    // Hacia adelante y atrás otra vez: nada se envía ni se pierde.
    await page.goForward();
    await expect.poll(() => hash(page)).toBe('#/ajustes/canales');
    await page.goBack();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Borrador de UX06');
    expect(await stored(page)).not.toContain('Borrador');
  });

  test('rol limitado: solo ve sus secciones y una URL profunda sin permiso no monta ni pide datos protegidos', async ({ context, page }) => {
    const state = await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/ajustes/proveedores', { width: 1366, height: 768 }, '#bsc-chat-app h1');
    await expect(heading(page)).toHaveText('Sin acceso');
    await expect(page.locator('[data-state="forbidden"]')).toContainText('No tienes permiso para ver esta sección.');
    // Ofrece un destino permitido y llega a él.
    const way = page.locator('[data-state="forbidden"] a');
    await expect(way).toHaveCount(1);
    expect(endpoints(state).filter((name) => name !== 'control')).toEqual([]);
    await menuButton(page).click();
    for (const hidden of ['Asistente', 'Ajustes', 'Campañas', 'Equipo', 'Informes']) await expect(page.locator('.bsc-conv__options').getByRole('link', { name: hidden, exact: true })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await way.click();
    await expect(heading(page)).toBeVisible();
    // La misma URL en una sección que no existe tampoco monta nada.
    await page.evaluate(() => { location.hash = '#/reportes/productos'; });
    await expect(heading(page)).toHaveText('Sin acceso');
    expect(endpoints(state).filter((name) => !['control', 'threads', 'threads/:id', 'threads/:id/messages', 'threads/:id/read', 'agents'].includes(name))).toEqual([]);
  });

  test('un rol sin Inicio ni Conversaciones recibe igualmente un destino permitido, también si la ruta no existe', async ({ context, page }) => {
    for (const [caps, section] of [[['bsc_chat_followup'], 'Campañas'], [['bsc_chat_monitor'], 'Informes']]) {
      const state = await serve(context, { caps });
      await open(page, '#/conversaciones/' + MINE, { width: 1366, height: 768 }, '#bsc-chat-app h1');
      await expect(heading(page)).toHaveText('Sin acceso');
      expect(endpoints(state).filter((item) => item !== 'control')).toEqual([]);
      const way = page.locator('[data-state="forbidden"] a');
      await expect(way).toHaveCount(1);
      await expect(way).toHaveText('Ir a ' + section);
      await page.evaluate(() => { location.hash = '#/no-existe'; });
      await expect(heading(page)).toHaveText('No encontramos esta sección');
      await expect(page.locator('[data-state="empty"] a')).toHaveText('Ir a ' + section);
      await page.locator('[data-state="empty"] a').click();
      await expect(heading(page)).not.toHaveText(/Sin acceso|No encontramos/);
      // Con una sola sección autorizada no hay menú que abrir; con varias, la activa se marca.
      if (section === 'Informes') await expect(menuButton(page)).toHaveCount(0);
      else {
        await menuButton(page).click();
        await expect(page.locator('.bsc-conv__options a[aria-current="page"]')).toHaveText(section);
        await page.keyboard.press('Escape');
      }
      expect(endpoints(state).filter((item) => !/^(control|threads|campaigns|reports)/.test(item))).toEqual([]);
      await context.unrouteAll({ behavior: 'wait' });
    }
  });

  for (const [width, height, label] of [[1366, 768, 'escritorio'], [390, 844, 'móvil']]) {
    test(`${label} ${width} × ${height}: navegación nativa visible, teclado completo y sin desbordes ni peticiones externas`, async ({ context, page }) => {
      await serve(context);
      const external = watchExternal(page);
      await open(page, '#/inicio', { width, height }, '#bsc-chat-app h1');
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (width > 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      else await expect(page.locator('#wp-admin-bar-menu-toggle')).toBeVisible();
      // Teclado: Tab llega al botón Secciones, Enter lo abre, Tab recorre los destinos y Enter navega sin recargar.
      await page.evaluate(() => { window.__sinRecarga = 1; });
      await menuButton(page).focus();
      await page.keyboard.press('Enter');
      await expect(menuButton(page)).toHaveAttribute('aria-expanded', 'true');
      await page.keyboard.press('Tab');
      await expect(page.locator('.bsc-conv__options a').first()).toBeFocused();
      const box = await page.locator('.bsc-conv__options a').first().boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(40);
      await page.keyboard.press('Escape');
      await expect(menuButton(page)).toBeFocused();
      await expect(menuButton(page)).toHaveAttribute('aria-expanded', 'false');
      await page.keyboard.press('Enter');
      await page.locator('.bsc-conv__options').getByRole('link', { name: 'Equipo', exact: true }).focus();
      await page.keyboard.press('Enter');
      await expect.poll(() => hash(page)).toContain('#/equipo');
      // Al cambiar de sección el foco pasa al título de la vista (lector de pantalla), no queda en el menú.
      await expect(heading(page)).toBeFocused();
      expect(await page.evaluate(() => window.__sinRecarga)).toBe(1);
      for (const hashValue of ['#/conversaciones', '#/asistente/conocimiento', '#/reportes', '#/ajustes/canales']) {
        await page.evaluate((value) => { location.hash = value; }, hashValue);
        await expect(heading(page)).toBeVisible();
        const over = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
        expect(over[0], 'desborda en ' + hashValue).toBeLessThanOrEqual(over[1]);
      }
      expect(external).toEqual([]);
    });
  }

  test('un error de una sección se recupera sin recargar y la navegación sigue operativa', async ({ context, page }) => {
    const state = await serve(context, { status: { team: 503 } });
    await open(page, '#/equipo/horarios', { width: 1366, height: 768 }, '#bsc-chat-app h1');
    await page.evaluate(() => { window.__sinRecarga = 1; });
    const retry = page.getByRole('button', { name: 'Reintentar' });
    await expect(retry).toBeVisible();
    const before = state.calls.filter((call) => call.endpoint === 'team').length;
    await retry.click();
    await expect.poll(() => state.calls.filter((call) => call.endpoint === 'team').length).toBeGreaterThan(before);
    // Con la sección en error, Secciones sigue funcionando y otra vista no hereda el error.
    await menuButton(page).click();
    await page.locator('.bsc-conv__options').getByRole('link', { name: 'Inicio', exact: true }).click();
    await expect(heading(page)).toHaveText('Centro de control');
    await expect(page.getByRole('button', { name: 'Reintentar' })).toHaveCount(0);
    await page.goBack();
    await expect(page.getByRole('button', { name: 'Reintentar' })).toBeVisible();
    expect(await page.evaluate(() => window.__sinRecarga)).toBe(1);
  });
});
