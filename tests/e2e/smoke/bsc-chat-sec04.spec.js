const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// SEC04: al perder permisos durante la sesión se purga todo lo que la aplicación tiene en memoria (hilos, historial, bolsa,
// clienta, borradores, órdenes y la caché de `live`). Reutiliza la carcasa y el servidor doble de MSG01, con respuestas
// retenidas (`hold`) para probar lo que llega tarde.
// BSC_SEC04_BUNDLE y BSC_SEC04_CSS apuntan a un app.js y un app.css compilados aparte; sin ellos se usan los de assets.
// BSC_SEC04_SRC apunta al directorio app/src contra el que se prueba `live.js` (por defecto el del repositorio).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_SEC04_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_SEC04_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_SEC04_BUNDLE || '';
const cssFile = process.env.BSC_SEC04_CSS || '';
const srcDir = process.env.BSC_SEC04_SRC || path.resolve(__dirname, '../../../plugins/bsc-chat/app/src');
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
    const custom = state.bundle || bundle;
    if (custom && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(custom), contentType: 'text/javascript' });
    if (cssFile && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssFile), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const call = { endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], tab: req.headers()['x-tab'] || '', query: url.searchParams, time: Date.now() };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    if (req.method() === 'POST') {
      const held = (state.gates || []).find((g) => !g.used && g.match(call));
      if (held) { held.used = true; held.calls.push(call); await held.wait; if (held.fail) return route.abort('failed'); }
    }
    // La respuesta se calcula ahora y se entrega cuando se libera la retención: lo que llega tarde es lo que el servidor dijo antes.
    const json = async (status, data) => {
      const snap = data === undefined ? data : JSON.parse(JSON.stringify(data));
      const held = (state.holds || []).find((h) => !h.used && h.match(call));
      if (held) { held.used = true; held.calls.push(call); await held.wait; }
      if (state.block && state.block.match(call)) await state.block.wait;
      try { await route.fulfill({ status, json: snap }); } catch (error) { /* la página ya se cerró */ }
    };
    if (state.status && state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (state.status && state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'settings' && req.method() === 'GET') return json(200, { items: [{ version: 1, status: 'active', instructions: 'Instrucciones publicadas.', greeting: 'Hola', handoff: 'Te paso con una asesora.', mode: 'suggest', topics: ['catalog'], channels: ['whatsapp'], daily_limit_cents: 5000000, personality: { tone: 'close', emoji: 'moderate', after_hours: 'Gracias.', hours: { timezone: 'America/Bogota', weekly: { mon: [['09:00', '18:00']], tue: [], wed: [], thu: [], fri: [], sat: [], sun: [] } } }, created_at: new Date().toISOString() }] });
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


// ---- SEC04 ----
const A_SEND = 'Enviar respuesta';
const FORBIDDEN = 'Tu permiso de Chat BSC fue retirado.';
const VIEWPORTS = [[1366, 768], [390, 844]];

const gate = (state, match, { fail = false } = {}) => {
  let release;
  const g = { match, fail, used: false, calls: [], wait: new Promise((resolve) => { release = resolve; }), release: () => release() };
  (state.gates = state.gates || []).push(g);
  return g;
};
const bubble = (page, text) => page.locator('.bsc-conv__bubble', { hasText: text }).first();
const hold = (state, match) => {
  let release;
  const h = { match, used: false, calls: [], wait: new Promise((resolve) => { release = resolve; }), release: () => release() };
  (state.holds = state.holds || []).push(h);
  return h;
};
const replies = (state, threadId) => state.calls.filter((call) => call.method === 'POST' && call.endpoint === 'threads/' + threadId + '/messages');
const onThread = (state, from, threadId) => state.calls.slice(from).filter((call) => call.endpoint === 'threads/' + threadId || call.endpoint.startsWith('threads/' + threadId + '/'));
// La pestaña sale de la vista y vuelve (sin esperar: el tiempo fuera lo pone cada prueba).
const leave = (page) => page.evaluate(() => {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
  document.dispatchEvent(new Event('visibilitychange'));
});
const comeBack = (page) => page.evaluate(() => {
  delete document.visibilityState;
  document.dispatchEvent(new Event('visibilitychange'));
});
// Equivale a volver a una página desde la caché del navegador: obliga a consultar permisos.
const restore = (page) => page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
const nothingStored = async (page, ...texts) => {
  const saved = await page.evaluate(() => JSON.stringify({ session: Object.entries(window.sessionStorage), local: Object.entries(window.localStorage).filter(([key]) => !/lease/i.test(key)) }));
  texts.forEach((text) => expect(saved).not.toContain(text));
};
const track = (page) => {
  const external = [];
  page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) external.push(u); });
  return external;
};

test.beforeEach(() => { asUser = ME; });

// ---------------------------------------------------------------------------------------------------------------------
// live.js: la purga descarta lo que estaba en vuelo y lo leído. Se prueba la fuente real, sin navegador.
// ---------------------------------------------------------------------------------------------------------------------
function loadLive() {
  const esbuild = require('esbuild');
  const stub = { name: 'stub-wp', setup(build) {
    build.onResolve({ filter: /^@wordpress\// }, (args) => ({ path: args.path, namespace: 'stub-wp' }));
    build.onLoad({ filter: /.*/, namespace: 'stub-wp' }, () => ({ contents: 'export default function apiFetch() {}', loader: 'js' }));
  } };
  return esbuild.build({ stdin: { contents: "export * from './live.js'; export * from './api.js';", resolveDir: srcDir, loader: 'js' }, bundle: true, format: 'cjs', platform: 'node', write: false, plugins: [stub], logLevel: 'silent' }).then((result) => {
    const module = { exports: {} };
    new Function('module', 'exports', 'require', result.outputFiles[0].text)(module, module.exports, require);
    return module.exports;
  });
}

function fakeWindow() {
  const store = new Map();
  return {
    document: { visibilityState: 'visible', addEventListener() {}, removeEventListener() {} },
    localStorage: { getItem: (key) => (store.has(key) ? store.get(key) : null), setItem: (key, value) => store.set(key, String(value)), removeItem: (key) => store.delete(key) },
    setTimeout, clearTimeout, AbortController, BroadcastChannel: undefined, addEventListener() {}, removeEventListener() {},
  };
}
const later = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const deferred = () => { let resolve; const promise = new Promise((done) => { resolve = done; }); return { promise, resolve }; };

test.describe('SEC04 · live.js', () => {
  test('purge descarta la lectura en vuelo y olvida el ETag', async () => {
    const { createLive } = await loadLive();
    const first = deferred();
    const seen = [];
    const calls = [];
    const client = { conditional: (route, options) => { calls.push({ route, etag: options.etag }); return calls.length === 1 ? first.promise : Promise.resolve({ notModified: false, data: { items: [{ id: 'nuevo' }] }, etag: 'E2' }); } };
    const live = createLive({ client, win: fakeWindow() });
    const unsubscribe = live.subscribe('inbox', (event) => seen.push(event));
    await later(30);
    expect(calls).toHaveLength(1);
    live.purge();
    first.resolve({ notModified: false, data: { items: [{ id: 'viejo' }] }, etag: 'E1' });
    await later(30);
    expect(seen).toEqual([]);
    // La siguiente lectura sale sin ETag (no se aprovecha un 304 de lo purgado) y su dato sí se entrega.
    await later(2700);
    expect(calls[1].etag).toBe('');
    expect(seen.map((event) => event.type)).toEqual(['data']);
    expect(seen[0].data.items[0].id).toBe('nuevo');
    unsubscribe();
    live.destroy();
  });

  test('un 403 en cualquier tema descarta lo que otro tema tenía en vuelo; un 401 no', async () => {
    const { createLive, ApiError } = await loadLive();
    for (const [status, delivered] of [[403, false], [401, true]]) {
      const inbox = deferred();
      const seen = [];
      const client = { conditional: (route) => (route === 'control' ? Promise.reject(new ApiError(status)) : inbox.promise) };
      const live = createLive({ client, win: fakeWindow() });
      const stop = [live.subscribe('inbox', (event) => seen.push(['inbox', event.type])), live.subscribe('control', (event) => seen.push(['control', event.type]))];
      await later(40);
      inbox.resolve({ notModified: false, data: { items: [{ id: 'a' }] }, etag: 'E' });
      await later(40);
      expect(seen.some(([topic, type]) => topic === 'control' && type === 'error')).toBe(true);
      expect(seen.some(([topic, type]) => topic === 'inbox' && type === 'data')).toBe(delivered);
      stop.forEach((fn) => fn());
      live.destroy();
    }
  });
});


// Carcasa mínima de la aplicación que permite volver a dibujar `Shell` con otra identidad, sin recargar.
async function harness() {
  const esbuild = require('esbuild');
  const stub = { name: 'wp', setup(build) {
    build.onResolve({ filter: /^@wordpress\// }, (args) => ({ path: args.path.slice(11), namespace: 'wp-global' }));
    build.onLoad({ filter: /.*/, namespace: 'wp-global' }, (args) => ({ contents: 'module.exports = window.wp.' + ({ element: 'element', 'api-fetch': 'apiFetch' }[args.path]) + ';', loader: 'js' }));
  } };
  const built = await esbuild.build({
    stdin: {
      resolveDir: srcDir, loader: 'jsx', contents: `
      import { createElement, createRoot, render } from '@wordpress/element';
      import { createClient } from './api.js';
      import { createLive } from './live.js';
      import { Shell } from './shell/Shell.jsx';
      import { Home } from './sections/home/Home.jsx';
      import { Inbox } from './sections/conversations/Inbox.jsx';
      import { Assistant } from './sections/assistant/Assistant.jsx';
      const mount = document.getElementById('bsc-chat-app');
      const config = JSON.parse(mount.getAttribute('data-config'));
      const client = createClient({ restUrl: config.restUrl, nonce: config.nonce });
      const live = createLive({ client });
      const views = { '/inicio': Home, '/conversaciones': Inbox, '/asistente/personalidad': Assistant };
      window.__purges = 0;
      window.__live = live;
      const purge = live.purge;
      live.purge = () => { window.__purges += 1; return purge(); };
      mount.replaceChildren();
      const root = createRoot ? createRoot(mount) : null;
      const draw = (userId) => { const tree = createElement(Shell, { config: { ...config, userId }, client, live, views }); if (root) root.render(tree); else render(tree, mount); };
      window.__draw = draw;
      draw(config.userId);` },
    bundle: true, format: 'iife', write: false, jsx: 'transform', jsxFactory: 'createElement', jsxFragment: 'Fragment', plugins: [stub], logLevel: 'silent',
    define: { 'process.env.NODE_ENV': '"production"' },
  });
  const dir = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'sec04-'));
  const file = path.join(dir, 'harness.js');
  fs.writeFileSync(file, built.outputFiles[0].text);
  return { dir, file };
}

// ---------------------------------------------------------------------------------------------------------------------
// Integración: la aplicación real con el servidor doble.
// ---------------------------------------------------------------------------------------------------------------------
test.describe('SEC04 · purga al perder permisos', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  for (const [width, height] of VIEWPORTS) {
    test('un 403 seguido de una respuesta vieja no repinta ni sondea; al volver el acceso se lee todo de nuevo (' + width + ' × ' + height + ')', async ({ context, page }) => {
      const state = await serve(context);
      const external = track(page);
      await open(page, '#/conversaciones/' + MINE, { width, height });
      await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      await expect(page.locator('#adminmenuwrap')).toBeAttached();
      const box = page.getByLabel('Respuesta al cliente');
      await box.fill('Borrador que no debe sobrevivir');
      // Llega un mensaje: la página relee el historial y esa lectura queda retenida en la red.
      const late = hold(state, (call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE + '/messages');
      state.say(MINE, 'customer', 'Texto viejo que se retira');
      await expect.poll(() => late.calls.length, { timeout: 10000 }).toBe(1);
      // Se retira el permiso.
      state.status = { threads: 403 };
      await expect(page.getByText(FORBIDDEN).first()).toBeVisible({ timeout: 10000 });
      await expect(page.getByText('Daniela Torres')).toHaveCount(0);
      await expect(box).toHaveCount(0);
      // El permiso vuelve y el servidor ya no tiene ese mensaje; la respuesta vieja llega ahora.
      state.status = {};
      state.messages[MINE] = state.messages[MINE].filter((message) => message.body !== 'Texto viejo que se retira');
      state.threads.find((item) => item.id === MINE).preview = 'Perfecto, ya pagué';
      late.release();
      const quiet = state.calls.length;
      await page.waitForTimeout(2500);
      expect(onThread(state, quiet, MINE)).toEqual([]);
      expect(state.calls.slice(quiet).filter((call) => call.endpoint === 'threads')).toEqual([]);
      await expect(page.getByText(FORBIDDEN).first()).toBeVisible();
      await expect(page.getByText('Texto viejo que se retira')).toHaveCount(0);
      // La persona vuelve: se comprueba el permiso y el hilo se abre desde cero.
      const before = state.calls.length;
      await restore(page);
      await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
      await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
      await expect(page.getByText('Texto viejo que se retira')).toHaveCount(0);
      await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
      const reread = onThread(state, before, MINE).map((call) => call.endpoint);
      expect(reread).toContain('threads/' + MINE + '/messages');
      expect(reread).toContain('threads/' + MINE + '/cart');
      await nothingStored(page, 'Borrador que no debe sobrevivir', 'Texto viejo');
      // Recuperación con teclado: el chat sigue siendo usable.
      await page.getByLabel('Respuesta al cliente').focus();
      await page.keyboard.type('Respuesta tras recuperar');
      await page.keyboard.press('Control+Enter');
      await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
      expect(replies(state, MINE).map((call) => call.body.text)).toEqual(['Respuesta tras recuperar']);
      expect(external).toEqual([]);
    });
  }

  for (const [width, height] of VIEWPORTS) {
    test('la pestaña que vuelve consulta permisos antes de mostrar el texto y otra asesora puede retomar el hilo (' + width + ' × ' + height + ')', async ({ context, page }) => {
      const state = await serve(context);
      const external = track(page);
      await open(page, '#/conversaciones/' + MINE, { width, height });
      await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
      const box = page.getByLabel('Respuesta al cliente');
      await box.fill('Borrador privado de Marcela');
      // Un rato fuera: otra asesora autorizada toma el hilo.
      await leave(page);
      state.steal(MINE, 6);
      await page.waitForTimeout(5400);
      const check = hold(state, (call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE);
      const mark = state.calls.length;
      await comeBack(page);
      await expect(page.locator('[data-state="verifying"]')).toBeVisible();
      await expect.poll(() => check.calls.length).toBe(1);
      // Mientras se consulta no hay texto de la clienta, ni historial, ni borrador, ni bolsa.
      const shown = await page.locator('#bsc-chat-app').innerText();
      for (const secret of ['Daniela Torres', 'Perfecto, ya pagué', 'Claro, te envío el enlace de pago', 'Centella Light Cleansing Oil', 'Quiero pagar el pedido']) expect(shown).not.toContain(secret);
      await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
      expect(await page.locator('#bsc-chat-app textarea').count()).toBe(0);
      check.release();
      await expect(page.locator('[data-state="verifying"]')).toHaveCount(0);
      await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
      expect(onThread(state, mark, MINE).some((call) => call.endpoint === 'threads/' + MINE)).toBe(true);
      expect(replies(state, MINE)).toHaveLength(0);
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(external).toEqual([]);
    });
  }

  test('con el permiso retirado mientras estaba fuera, el texto no llega a mostrarse y el borrador no sobrevive', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    await page.getByLabel('Respuesta al cliente').fill('Borrador de quien pierde el acceso');
    await leave(page);
    await page.waitForTimeout(5400);
    state.status = { ['threads/' + MINE]: 403, threads: 403 };
    const check = hold(state, (call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE);
    // Registra todo texto de la clienta que llegue al DOM entre el regreso y el veredicto.
    await page.evaluate(() => {
      window.__leaks = [];
      new MutationObserver(() => { const text = document.querySelector('#bsc-chat-app').innerText; if (/Daniela Torres|Perfecto, ya pagué/.test(text)) window.__leaks.push(text); }).observe(document.querySelector('#bsc-chat-app'), { childList: true, subtree: true, characterData: true });
    });
    await comeBack(page);
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible({ timeout: 10000 });
    expect(await page.evaluate(() => window.__leaks)).toEqual([]);
    check.release();
    await nothingStored(page, 'Borrador de quien pierde');
    // Vuelve el permiso: nada del borrador ni de la lectura anterior reaparece.
    state.status = {};
    await restore(page);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
  });

  test('una ausencia corta no consulta de más y el texto sigue visible; una sesión vencida conserva y avisa', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    const box = page.getByLabel('Respuesta al cliente');
    await box.fill('Borrador conservado');
    await leave(page);
    await page.waitForTimeout(600);
    const mark = state.calls.length;
    await comeBack(page);
    await expect(page.locator('[data-state="verifying"]')).toHaveCount(0);
    await expect(box).toHaveValue('Borrador conservado');
    expect(state.calls.slice(mark).filter((call) => call.endpoint === 'threads/' + MINE)).toEqual([]);
    // 401: no se purga nada; se avisa y el texto sigue en pantalla.
    state.status = { threads: 401 };
    await expect(page.locator('.bsc-conv__session')).toBeVisible({ timeout: 10000 });
    await expect(box).toHaveValue('Borrador conservado');
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    await expect(page.getByText(FORBIDDEN)).toHaveCount(0);
    // Al volver con la sesión aún vencida, la comprobación termina sin borrar el trabajo.
    await leave(page);
    await page.waitForTimeout(5400);
    await comeBack(page);
    await expect(page.locator('[data-state="verifying"]')).toHaveCount(0, { timeout: 10000 });
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Borrador conservado');
    await expect(page.locator('.bsc-conv__session')).toBeVisible();
  });

  test('un 403 de una orden en vuelo no pinta su respuesta tardía ni deja la orden para reutilizar', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    const slow = gate(state, (call) => call.endpoint === 'threads/' + MINE + '/messages');
    await page.getByLabel('Respuesta al cliente').fill('Texto en vuelo');
    await page.getByRole('button', { name: A_SEND }).click();
    await expect.poll(() => replies(state, MINE).length).toBe(1);
    state.status = { threads: 403 };
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible({ timeout: 10000 });
    state.status = {};
    slow.release();
    await page.waitForTimeout(800);
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible();
    await restore(page);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
    await page.getByLabel('Respuesta al cliente').fill('Texto en vuelo');
    await page.getByRole('button', { name: A_SEND }).click();
    await expect.poll(() => replies(state, MINE).length).toBe(2);
    const [first, second] = replies(state, MINE);
    expect(second.key).not.toBe(first.key);
  });

  test('cerrar la sesión desde la barra de WordPress descarta todo y detiene las consultas', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    await page.getByLabel('Respuesta al cliente').fill('Borrador antes de salir');
    await page.evaluate(() => {
      const link = document.createElement('a');
      link.id = 'salir';
      link.href = '/wp-login.php?action=logout&_wpnonce=abc';
      link.textContent = 'Cerrar sesión';
      link.addEventListener('click', (event) => event.preventDefault());
      document.querySelector('#wpadminbar .quicklinks').appendChild(link);
    });
    await page.locator('#salir').click();
    await expect(page.getByRole('heading', { name: 'Sesión cerrada' })).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    expect(await page.locator('#bsc-chat-app').innerText()).not.toContain('Daniela Torres');
    const quiet = state.calls.length;
    await page.waitForTimeout(2600);
    expect(state.calls.slice(quiet)).toEqual([]);
    await nothingStored(page, 'Borrador antes de salir');
  });

  test('un enlace que no cierra la sesión no purga nada', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await page.getByLabel('Respuesta al cliente').fill('Sigue aquí');
    await page.evaluate(() => {
      const link = document.createElement('a');
      link.id = 'perfil';
      link.href = '/wp-admin/profile.php?action=logout-not';
      link.textContent = 'Perfil';
      link.addEventListener('click', (event) => event.preventDefault());
      document.querySelector('#wpadminbar .quicklinks').appendChild(link);
    });
    await page.locator('#perfil').click();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Sigue aquí');
  });

  test('cambiar de persona en la misma pantalla descarta borradores, lectura y caché de la anterior', async ({ context, page }) => {
    const { dir, file } = await harness();
    try {
      const state = await serve(context, { bundle: file });
      await open(page, '#/conversaciones/' + MINE);
      await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
      await page.getByLabel('Respuesta al cliente').fill('Borrador de la persona 5');
      await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
      await page.getByRole('textbox', { name: 'Nota privada' }).fill('Nota de la persona 5');
      expect(await page.evaluate(() => window.__purges)).toBe(0);
      // Entra la persona 6, que ahora atiende el hilo: no ve nada de lo escrito por la 5 y todo se lee de nuevo.
      state.threads.find((item) => item.id === MINE).owner_id = 6;
      const mark = state.calls.length;
      await page.evaluate(() => window.__draw(6));
      await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
      await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
      await expect(page.getByRole('textbox', { name: 'Nota privada' })).toHaveValue('');
      expect(await page.evaluate(() => window.__purges)).toBeGreaterThanOrEqual(1);
      const reread = onThread(state, mark, MINE).map((call) => call.endpoint);
      expect(reread).toContain('threads/' + MINE + '/messages');
      await nothingStored(page, 'Borrador de la persona 5', 'Nota de la persona 5');
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  });

  test('el formulario sin guardar del Asistente no pasa a otra persona ni sobrevive a un 403 de control', async ({ context, page }) => {
    const { dir, file } = await harness();
    try {
      const state = await serve(context, { bundle: file });
      await open(page, '#/asistente/personalidad', { width: 1440, height: 900 }, '#bsc-chat-app .bsc-asst');
      const field = page.locator('[data-field="greeting"]');
      await expect(field).toHaveValue('Hola');
      await field.fill('Instrucciones sin guardar de la persona 5');
      // Se sale de la sección y se vuelve: el formulario se recupera (comportamiento previo, misma persona).
      await page.evaluate(() => { window.location.hash = '#/conversaciones'; });
      await expect(page.locator('#bsc-chat-app .bsc-conv')).toBeVisible();
      await page.evaluate(() => { window.location.hash = '#/asistente/personalidad'; });
      await expect(page.locator('[data-field="greeting"]')).toHaveValue('Instrucciones sin guardar de la persona 5');
      // Entra otra persona: ve lo publicado, no lo que la anterior no guardó.
      await page.evaluate(() => window.__draw(6));
      await expect(page.locator('[data-field="greeting"]')).toHaveValue('Hola');
      await expect(page.getByText('Cambios sin guardar recuperados')).toHaveCount(0);
      // Lo mismo con un 403 de control.
      await page.locator('[data-field="greeting"]').fill('Otro texto sin guardar');
      await page.evaluate(() => { window.location.hash = '#/conversaciones'; });
      await expect(page.locator('#bsc-chat-app .bsc-conv')).toBeVisible();
      state.status = { control: 403 };
      await expect.poll(() => page.evaluate(() => window.__purges), { timeout: 10000 }).toBeGreaterThanOrEqual(2);
      state.status = {};
      await page.evaluate(() => { window.location.hash = '#/asistente/personalidad'; });
      await expect(page.locator('[data-field="greeting"]')).toHaveValue('Hola');
      await expect(page.getByText('Cambios sin guardar recuperados')).toHaveCount(0);
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  });

  test('una purga que llega desde otra pestaña vacía las vistas de esta', async ({ context, page }) => {
    const { dir, file } = await harness();
    try {
      const state = await serve(context, { bundle: file });
      await open(page, '#/conversaciones/' + MINE);
      await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
      await page.getByLabel('Respuesta al cliente').fill('Borrador de la pestaña A');
      const other = await context.newPage();
      await open(other, '#/conversaciones');
      const mark = state.calls.length;
      await other.evaluate(() => window.__live.purge());
      await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('');
      await expect.poll(() => onThread(state, mark, MINE).some((call) => call.endpoint === 'threads/' + MINE + '/messages')).toBe(true);
      await nothingStored(page, 'Borrador de la pestaña A');
    } finally {
      fs.rmSync(dir, { recursive: true, force: true });
    }
  });

  test('si la comprobación de permisos no termina, se avisa con «Reintentar» y no se muestra ningún dato', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    await page.getByLabel('Respuesta al cliente').fill('Borrador en espera');
    await leave(page);
    await page.waitForTimeout(5400);
    const check = hold(state, (call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE);
    await comeBack(page);
    await expect(page.locator('[data-state="verify-stalled"]')).toBeVisible({ timeout: 14000 });
    await expect(page.locator('[data-state="verify-stalled"]').getByRole('button', { name: 'Reintentar' })).toBeVisible();
    const shown = await page.locator('#bsc-chat-app').innerText();
    for (const secret of ['Daniela Torres', 'Perfecto, ya pagué', 'Quiero pagar el pedido']) expect(shown).not.toContain(secret);
    expect(await page.locator('#bsc-chat-app textarea').count()).toBe(0);
    await page.locator('[data-state="verify-stalled"]').getByRole('button', { name: 'Reintentar' }).click();
    await expect(page.locator('[data-state="verify-stalled"]')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Borrador en espera');
    check.release();
  });

  test('un 403 en la pestaña A purga la vista y el borrador de la pestaña B por el canal real, sin dejar datos de la clienta', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubble(page, 'Perfecto, ya pagué')).toBeVisible();
    const b = await context.newPage();
    await b.setExtraHTTPHeaders({ 'x-tab': 'B' });
    await open(b, '#/conversaciones/' + MINE);
    await expect(bubble(b, 'Perfecto, ya pagué')).toBeVisible();
    await b.getByLabel('Respuesta al cliente').fill('Borrador de la pestaña B');
    // Lo que B vuelva a pedir queda retenido: así se ve lo que la purga dejó, sin la relectura legítima.
    let release;
    state.block = { match: (call) => call.tab === 'B' && call.method === 'GET' && call.endpoint.startsWith('threads'), wait: new Promise((resolve) => { release = resolve; }) };
    // El 403 nace en A (una orden, no una lectura de `live`): B solo puede enterarse por el aviso de purga.
    state.status = { ['threads/' + MINE + '/messages']: 403 };
    await page.getByLabel('Respuesta al cliente').fill('Texto de A');
    await page.getByRole('button', { name: A_SEND }).click();
    await expect(page.getByText(FORBIDDEN).first()).toBeVisible({ timeout: 10000 });
    await expect(b.locator('.bsc-conv__thread h2')).not.toHaveText('Daniela Torres', { timeout: 10000 });
    await expect(b.getByLabel('Respuesta al cliente')).toHaveCount(0);
    expect(await b.locator('#bsc-chat-app textarea').count()).toBe(0);
    const shown = await b.locator('#bsc-chat-app').innerText();
    for (const secret of ['Daniela Torres', 'Perfecto, ya pagué', 'Quiero pagar el pedido', 'Centella Light Cleansing Oil', 'María José Gil', 'Sofía Ríos']) expect(shown).not.toContain(secret);
    await nothingStored(b, 'Borrador de la pestaña B');
    // Se libera la lectura: B vuelve a abrir el hilo desde cero y el borrador no reaparece.
    state.status = {};
    release();
    await expect(b.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(b.getByLabel('Respuesta al cliente')).toHaveValue('');
  });
});
