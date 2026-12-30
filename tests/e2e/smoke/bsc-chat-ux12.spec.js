const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX12: la búsqueda de Conversaciones consulta al servidor (nombre del contacto, canal, cursor), con espera y cancelación.
// Reutiliza la carcasa de MSG01 y un servidor doble que implementa `query`, `channel`, `cursor` y `limit` como PERF03.
// BSC_UX12_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX12_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_UX12_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX12_BUNDLE || '';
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
    if (bundle && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundle), contentType: 'text/javascript' });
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

// ---- UX12 ----
// Servidor doble de la búsqueda de PERF03: `query` (solo nombre visible), `channel`, `cursor` y `limit`, en el orden del arreglo.
const T51 = id(51);
function bulk() {
  const base = seed();
  const filler = (n, over) => thread(n, { id: id(n), display_name: 'Clienta Lote ' + n, preview: 'Hola ' + n, last_at: iso(100 + n), ...over });
  const extra = [];
  for (let n = 9; n <= 50; n++) extra.push(filler(n));
  extra.push(filler(51, { id: T51, display_name: 'Alias Lucero Web', channel: 'web', state: 'bot', preview: 'Consulta por la tienda' }));
  for (let n = 52; n <= 71; n++) extra.push(filler(n, { display_name: 'Alias Lucero Whats ' + n }));
  for (let n = 72; n <= 101; n++) extra.push(filler(n));
  base.threads.push(...extra);
  extra.forEach((item) => { base.messages[item.id] = [{ id: id(5000 + Number(item.id.slice(-3))), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body: 'Hola ' + item.display_name + ' texto secreto zafiro', delivery: 'received', at: iso(100) }]; });
  return base;
}
const norm = (value) => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

async function serveSearch(context, over = {}) {
  const state = await serve(context, { ...bulk(), ...over });
  state.holds = [];
  state.searchStatus = 0;
  // Atiende `threads` con filtros; lo demás (hilo, mensajes, bolsa) lo resuelve `serve`.
  await context.route(ORIGIN + '/wp-json/bsc-chat/v1/threads*', async (route) => {
    const url = new URL(route.request().url());
    const q = url.searchParams.get('query');
    const ch = url.searchParams.get('channel');
    const st = url.searchParams.get('state');
    if (!q && !ch && !st) return route.fallback();
    const mine = state.calls.length;
    state.searches = state.searches || [];
    const call = { query: q, channel: ch, state: st, cursor: url.searchParams.get('cursor'), limit: Number(url.searchParams.get('limit')), at: Date.now() };
    state.searches.push(call);
    const hold = state.holds.find((h) => !h.used && h.match(call));
    if (hold) { hold.used = true; await hold.wait; }
    try {
      if (state.searchStatus) return await route.fulfill({ status: state.searchStatus, json: {} });
      const all = state.threads.filter((item) => (!ch || item.channel === ch) && (!st || item.state === st) && (!q || norm(item.display_name).includes(norm(q))));
      const start = Number(call.cursor || 0);
      const page = all.slice(start, start + call.limit);
      return await route.fulfill({ status: 200, json: { items: page.map((item) => ({ ...item })), ...(start + call.limit < all.length ? { next_cursor: String(start + call.limit) } : {}) } });
    } catch (error) { /* la página canceló la petición antes de la respuesta */ }
    return undefined;
  });
  return state;
}
const hold = (state, match) => {
  let release;
  const h = { match, used: false, wait: new Promise((resolve) => { release = resolve; }), release: () => release() };
  state.holds.push(h);
  return h;
};
const searchBox = (page) => page.getByPlaceholder('Buscar conversación');
// 50 hilos en la primera página; el resuelto (DONE) está en el grupo plegado «Resueltas».
const VISIBLE = 49;
const rowsTop = (page) => page.evaluate(() => document.querySelector('[data-rows]').scrollTop);

test.beforeEach(() => { asUser = ME; });

test.describe('UX12 · buscar en toda la bandeja autorizada', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('el hilo 51 (fuera de la primera página) se encuentra por alias y canal Web; al limpiar vuelve la posición', async ({ context, page }) => {
    const state = await serveSearch(context);
    const external = [];
    page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) external.push(u); });
    await open(page);
    await expect(page.locator('.bsc-conv__row')).toHaveCount(VISIBLE);
    await expect(row(page, 'Alias Lucero Web')).toHaveCount(0);
    await page.locator('[data-rows]').evaluate((el) => { el.scrollTop = 600; });
    await expect.poll(() => rowsTop(page)).toBeGreaterThan(300);
    const before = await rowsTop(page);

    await searchBox(page).fill('lucero');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(21);
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('web');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    await expect(row(page, 'Alias Lucero Web')).toBeVisible();
    await expect.poll(() => state.searches[state.searches.length - 1]).toMatchObject({ query: 'lucero', channel: 'web', cursor: null });

    // La selección se conserva: se abre el hilo hallado y la lista sigue mostrándolo marcado.
    await row(page, 'Alias Lucero Web').click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Alias Lucero Web');
    await expect(row(page, 'Alias Lucero Web')).toHaveAttribute('aria-current', 'true');
    await expect(searchBox(page)).toHaveValue('lucero');

    // Limpiar: la lista de antes, en el mismo punto.
    await searchBox(page).fill('');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(50);
    await expect.poll(() => rowsTop(page)).toBe(before);
    expect(external).toEqual([]);
  });

  test('explica qué campos busca y no encuentra texto de mensajes', async ({ context, page }) => {
    const state = await serveSearch(context);
    await open(page);
    await expect(searchBox(page)).toHaveAccessibleDescription(/solo en el nombre del contacto, no en el texto de los mensajes/);
    await searchBox(page).fill('zafiro');
    await expect(page.locator('[data-state="empty"]')).toContainText('No hay coincidencias. Se busca solo en el nombre del contacto, no en el texto de los mensajes.');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(0);
    expect(state.searches.at(-1).query).toBe('zafiro');
  });

  test('espera a que se deje de escribir y una consulta vieja no pisa a la nueva', async ({ context, page }) => {
    const state = await serveSearch(context);
    await open(page);
    await searchBox(page).pressSequentially('lucero', { delay: 20 });
    await expect(page.locator('.bsc-conv__row')).toHaveCount(21);
    expect(state.searches.map((call) => call.query)).toEqual(['lucero']);

    // «alias» queda retenida; «lote» responde antes y su resultado no se pisa cuando «alias» por fin llega.
    const slow = hold(state, (call) => call.query === 'alias');
    await searchBox(page).fill('alias');
    await expect.poll(() => state.searches.filter((call) => call.query === 'alias').length).toBe(1);
    await searchBox(page).fill('lote');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(50);
    slow.release();
    await page.waitForTimeout(400);
    await expect(page.locator('.bsc-conv__row')).toHaveCount(50);
    await expect(row(page, 'Alias Lucero')).toHaveCount(0);
  });

  test('pagina con el cursor del servidor y los resultados no retiran hilos de la lista viva (BOL01)', async ({ context, page }) => {
    const state = await serveSearch(context);
    await open(page);
    await searchBox(page).fill('lote');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(50);
    await page.getByRole('button', { name: 'Cargar más conversaciones' }).click();
    await expect(page.locator('.bsc-conv__row')).toHaveCount(72);
    expect(state.searches.at(-1)).toMatchObject({ query: 'lote', cursor: '50' });
    await expect(page.getByRole('button', { name: 'Cargar más conversaciones' })).toHaveCount(0);
    // La sondea de la lista viva sigue su curso (cada 2 s) y no toca los resultados.
    const polls = state.calls.filter((call) => call.endpoint === 'threads' && !call.query.get('query')).length;
    await expect.poll(() => state.calls.filter((call) => call.endpoint === 'threads' && !call.query.get('query')).length, { timeout: 8000 }).toBeGreaterThanOrEqual(polls + 1);
    await expect(page.locator('.bsc-conv__row')).toHaveCount(72);
    // Al limpiar queda la lista de 50, sin las filas de la segunda página de resultados.
    await searchBox(page).fill('');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(VISIBLE);
  });

  test('el estado viaja con el texto y el canal y el resultado respeta los tres', async ({ context, page }) => {
    const state = await serveSearch(context);
    await open(page);
    await page.getByLabel('Estado').selectOption('human');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(4);
    await expect.poll(() => state.searches.at(-1)).toMatchObject({ query: null, channel: null, state: 'human' });
    await searchBox(page).fill('daniela');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    await expect(row(page, 'Daniela Torres')).toBeVisible();
    await expect.poll(() => state.searches.at(-1)).toMatchObject({ query: 'daniela', state: 'human' });
    await page.getByLabel('Estado').selectOption('resolved');
    await expect(page.locator('[data-state="empty"]')).toContainText('No hay coincidencias.');
    await expect.poll(() => state.searches.at(-1)).toMatchObject({ query: 'daniela', state: 'resolved' });
    await page.getByLabel('Estado').selectOption('human');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('instagram');
    await expect(page.locator('[data-state="empty"]')).toBeVisible();
    await expect.poll(() => state.searches.at(-1)).toMatchObject({ query: 'daniela', channel: 'instagram', state: 'human' });
  });

  test('cero resultados, fallo con reintento y permiso retirado se distinguen', async ({ context, page }) => {
    const state = await serveSearch(context);
    await open(page);
    await searchBox(page).fill('zzz');
    await expect(page.locator('[data-state="empty"]')).toContainText('No hay coincidencias.');
    await expect(page.getByRole('button', { name: 'Limpiar filtros' })).toBeVisible();

    state.searchStatus = 500;
    await searchBox(page).fill('lucero');
    await expect(page.locator('[data-state="search-error"]')).toContainText('No se pudo buscar. Tus conversaciones no se han perdido; limpia los filtros para verlas.');
    await expect(page.locator('[data-state="empty"]')).toHaveCount(0);
    state.searchStatus = 0;
    await page.getByRole('button', { name: 'Reintentar búsqueda' }).click();
    await expect(page.locator('.bsc-conv__row')).toHaveCount(21);

    // 403: se purga todo (SEC04), también el texto buscado, y no se vuelve a preguntar.
    state.searchStatus = 403;
    await searchBox(page).fill('lote');
    await expect(page.locator('[data-state="forbidden"], .bsc-app__notice--forbidden').first()).toBeVisible();
    await expect(page.locator('.bsc-conv__row')).toHaveCount(0);
    await expect(page.getByText('Alias Lucero')).toHaveCount(0);
    const seen = state.searches.length;
    await page.waitForTimeout(1200);
    expect(state.searches.length).toBe(seen);
  });

  for (const [width, height] of [[1366, 768], [390, 844]]) {
    test('teclado y navegación nativa con ' + width + ' × ' + height, async ({ context, page }) => {
      const state = await serveSearch(context);
      await open(page, '#/conversaciones', { width, height });
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (width > 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      await searchBox(page).focus();
      await page.keyboard.type('lucero');
      await expect(page.locator('.bsc-conv__row')).toHaveCount(21);
      // Falla y se recupera solo con teclado.
      state.searchStatus = 500;
      await page.keyboard.press('Control+A');
      await page.keyboard.type('alias');
      await expect(page.locator('[data-state="search-error"]')).toBeVisible();
      state.searchStatus = 0;
      await page.getByRole('button', { name: 'Reintentar búsqueda' }).focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('.bsc-conv__row')).toHaveCount(21);
      // Del cuadro a la primera fila, y Enter abre el hilo.
      await searchBox(page).focus();
      for (let i = 0; i < 4 && !(await page.locator('.bsc-conv__row:focus').count()); i++) await page.keyboard.press('Tab');
      await expect(page.locator('.bsc-conv__row').first()).toBeFocused();
      await page.keyboard.press('Enter');
      await expect.poll(() => hash(page)).toMatch(/^#\/conversaciones\/00000000-/);
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
  }

  test('funciones puras: parámetros, refinado, páginas y retiro', async () => {
    // store.js es ESM sin dependencias: se copia como .mjs a un temporal para importarlo desde CommonJS.
    // store.js importa ../assistant/stepDrafts.js (UX09): se copian los dos a un temporal ESM con la misma estructura.
    const root = path.join(require('node:os').tmpdir(), 'bsc-ux12-store-' + process.pid);
    for (const dir of ['conversations', 'assistant']) fs.mkdirSync(path.join(root, dir), { recursive: true });
    fs.writeFileSync(path.join(root, 'package.json'), '{"type":"module"}');
    fs.copyFileSync(path.join(plugin, 'app/src/sections/assistant/stepDrafts.js'), path.join(root, 'assistant/stepDrafts.js'));
    const copy = path.join(root, 'conversations/store.js');
    fs.copyFileSync(path.join(plugin, 'app/src/sections/conversations/store.js'), copy);
    const href = require('node:url').pathToFileURL(copy).href;
    const store = await new Function('url', 'return import(url)')(href);
    expect(store.isSearching({ term: '  ', channel: '' })).toBe(false);
    expect(store.isSearching({ term: ' a ', channel: '' })).toBe(true);
    expect(store.isSearching({ term: '', channel: 'web' })).toBe(true);
    expect(store.searchParams({ term: '  Ana  ', channel: 'web' })).toEqual({ query: 'Ana', channel: 'web', state: '' });
    expect(store.searchParams({ term: 'x'.repeat(200), channel: '' }).query).toHaveLength(128);
    const a = { id: 'a', channel: 'web', display_name: 'Sofía', version: 2 };
    const b = { id: 'b', channel: 'whatsapp', display_name: 'Sofía', version: 1 };
    expect(store.refineResults([a, b], { term: 'sofia', channel: 'web' })).toEqual([a]);
    expect(store.refineResults([a, b], { term: 'luz', channel: '' })).toEqual([]);
    expect(store.appendResults([a], [a, b]).map((t) => t.id)).toEqual(['a', 'b']);
    expect(store.overlayResults([a], { a: { ...a, version: 3, unread: 0 } })[0].version).toBe(3);
    expect(store.overlayResults([a], { a: { ...a, version: 1 } })[0].version).toBe(2);
    const empty = store.emptySearch();
    expect(store.dropSearchItem({ ...empty, items: [a, b] }, 'a').items).toEqual([b]);
    // BOL01: una primera página filtrada NO se concilia como lista completa: se usa `reconcileThreads` solo con la lista viva.
    const current = { a, b };
    expect(Object.keys(store.reconcileThreads(current, [a], false))).toEqual(['a', 'b']);
  });
});
