const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX07: mensajes breves con acción siguiente. Nombres legibles y estables (sin «Contacto 1b26b5af»), homónimas distinguibles sin
// teléfono ni correo, fallos de proveedores y canales con siguiente paso y sin HTML crudo, y recuperación con teclado.
// Reutiliza la carcasa de UX12. BSC_UX07_BUNDLE y BSC_UX07_CSS apuntan a un app.js y un app.css compilados aparte;
// sin ellas se usan los de assets/. Todo dato es sintético y cualquier solicitud fuera de example.invalid cuenta como fallo.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX07_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_UX07_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX07_BUNDLE || '';
const cssFile = process.env.BSC_UX07_CSS || '';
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
    if (cssFile && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssFile), contentType: 'text/css' });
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

// ---- UX07 ----
const PHONE = '+57 300 111 2233';
const MAIL = 'sofia.secreta@example.invalid';
const A1 = id(21); // marcador técnico, WhatsApp
const A2 = id(22); // marcador técnico, Instagram
const H1 = id(23); // homónima 1
const H2 = id(24); // homónima 2
const PLACEHOLDER_ROW = /Contacto\s+[0-9a-f]{8}/i;

function seedUx07() {
  const base = seed();
  const extra = [
    thread(21, { id: A1, display_name: 'Contacto 1b26b5af', preview: 'Hola, ¿tienen el serum?', last_at: iso(1), state: 'waiting', waiting_since: iso(3), phone: PHONE, email: MAIL }),
    thread(22, { id: A2, display_name: 'Contacto 9c0d11aa', channel: 'instagram', preview: 'Vi el reel', last_at: iso(3), state: 'waiting', waiting_since: iso(4) }),
    thread(23, { id: H1, display_name: 'Ana Pérez', preview: 'Quiero cambiar mi pedido', last_at: iso(4), state: 'waiting', waiting_since: iso(5), phone: '+57 311 222 3344' }),
    thread(24, { id: H2, display_name: 'Ana Pérez', preview: 'Tengo una duda de envío', last_at: iso(6), state: 'waiting', waiting_since: iso(7), email: 'ana.otra@example.invalid' }),
  ];
  base.threads.push(...extra);
  extra.forEach((item) => { base.messages[item.id] = [{ id: id(6000 + Number(item.id.slice(-3))), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body: item.preview, delivery: 'received', at: iso(5) }]; });
  return base;
}

// Servidor de proveedores y canales (doble). `fail` fuerza un 500 con una página HTML cruda; `puts` guarda lo recibido.
function providersPayload(state) {
  return {
    providers: [
      { id: 'deepseek', name: 'BSC_CHAT_DEEPSEEK_KEY', configured: true, source: 'file', writable: true, connected: true, last4: '9f2a', updated_at: '2026-01-10T10:00:00Z' },
      { id: 'openai', name: 'BSC_CHAT_OPENAI_KEY', configured: false, source: 'none', writable: !state.readOnly, connected: false },
    ],
    encryption: { name: 'BSC_CHAT_ENCRYPTION_KEY', configured: true, source: 'file', usable: true, can_generate: false },
    file: { writable: !state.readOnly, path: '/srv/sintetico/bsc-chat.env', reason: state.readOnly ? 'not_writable' : '' },
  };
}
const RAW_HTML = '<!doctype html><html><head><title>Bad Gateway</title></head><body><h1>502 Bad Gateway</h1><p>nginx/1.2</p></body></html>';

async function serveUx07(context, over = {}) {
  const state = await serve(context, { ...seedUx07(), providerFail: 0, channelFail: 0, putFail: 0, puts: 0, ...over });
  const extra = [];
  context.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) extra.push(u); });
  state.external = extra;
  await context.route(ORIGIN + '/wp-json/bsc-chat/v1/providers*', async (route) => {
    const req = route.request();
    if (req.method() === 'GET') {
      if (state.providerFail) return route.fulfill({ status: state.providerFail, body: RAW_HTML, contentType: 'text/html' });
      return route.fulfill({ status: 200, json: providersPayload(state) });
    }
    return route.fallback();
  });
  await context.route(ORIGIN + '/wp-json/bsc-chat/v1/providers/*', async (route) => {
    const req = route.request();
    if (req.method() === 'PUT') {
      state.puts += 1;
      if (state.putFail) return route.fulfill({ status: state.putFail, body: RAW_HTML, contentType: 'text/html' });
      return route.fulfill({ status: 200, json: providersPayload(state) });
    }
    return route.fallback();
  });
  await context.route(ORIGIN + '/wp-json/bsc-chat/v1/channel-setup*', async (route) => {
    if (state.channelFail) return route.fulfill({ status: state.channelFail, body: RAW_HTML, contentType: 'text/html' });
    return route.fulfill({ status: 200, json: { degraded: false, channels: [{ channel: 'whatsapp', state: 'partial', can_activate: false, next: { step: 'config', action: 'set_settings' }, steps: [{ id: 'config', state: 'pending', detail: 'missing_settings', settings: [{ name: 'BSC_CHAT_WA_TOKEN', state: 'missing' }] }] }] } });
  });
  return state;
}

const bodyText = (page) => page.locator('#bsc-chat-app').innerText();

test.beforeEach(() => { asUser = ME; });

test.describe('UX07 · mensajes breves con acción siguiente', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('alias legible y estable por canal, homónimas distinguibles y sin teléfono, correo ni claves técnicas', async ({ context, page }) => {
    const state = await serveUx07(context);
    await open(page);
    const names = await page.locator('.bsc-conv__row strong').allInnerTexts();
    const text = await bodyText(page);
    expect(text).not.toMatch(PLACEHOLDER_ROW);
    expect(text).not.toMatch(/bsc_chat_[a-z]+/i);
    expect(text).not.toContain(PHONE);
    expect(text).not.toContain(MAIL);
    const wa = names.find((n) => /^Clienta de WhatsApp · /.test(n) && n !== 'Clienta 1');
    expect(wa).toBeTruthy();
    expect(names.some((n) => /^Clienta de Instagram · /.test(n))).toBe(true);
    // Homónimas: dos nombres distintos que empiezan igual, sin datos de contacto.
    const anas = names.filter((n) => n.startsWith('Ana Pérez'));
    expect(anas).toHaveLength(2);
    expect(new Set(anas).size).toBe(2);
    anas.forEach((n) => expect(n).not.toMatch(/\d{3}\s?\d{3}|@/));
    // El nombre completo (con marca) llega al lector de pantalla y al encabezado del hilo.
    await expect(page.locator('.bsc-conv__row', { hasText: anas[0] }).first()).toHaveAttribute('aria-label', new RegExp('^' + anas[0].replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
    await page.locator('.bsc-conv__row', { hasText: anas[1] }).first().click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText(anas[1]);
    // Estable: recargar da el mismo alias.
    await open(page);
    expect(await page.locator('.bsc-conv__row strong').allInnerTexts()).toEqual(names);
    // La API no cambió: el servidor sigue mandando su marcador, solo se muestra distinto.
    expect(state.threads.find((t) => t.id === A1).display_name).toBe('Contacto 1b26b5af');
    expect(state.external).toEqual([]);
  });

  test('alias del servidor: la lista y el encabezado muestran el mismo nombre, sin recalcularlo', async ({ context, page }) => {
    const state = await serveUx07(context);
    state.threads.find((t) => t.id === A1).display_name = 'Clienta de WhatsApp · Menta 42';
    await open(page);
    await expect(row(page, 'Clienta de WhatsApp · Menta 42')).toHaveCount(1);
    await row(page, 'Clienta de WhatsApp · Menta 42').click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Clienta de WhatsApp · Menta 42');
    expect(await bodyText(page)).not.toMatch(PLACEHOLDER_ROW);
  });

  test('proveedores: la lectura falla con HTML crudo, se dice qué hacer y se recupera con teclado', async ({ context, page }) => {
    const state = await serveUx07(context, { providerFail: 502, caps: [...ALL, 'manage_options'] });
    await open(page, '#/ajustes/proveedores', undefined, '[data-view="settings-providers"]');
    await expect(page.locator('[data-load-text]')).toHaveText('No se pudo leer el estado de los proveedores.');
    await expect(page.locator('[data-load-next]')).toContainText('pide acceso o ayuda');
    const text = await bodyText(page);
    expect(text).not.toMatch(/<html|Bad Gateway|nginx|<h1>/i);
    state.providerFail = 0;
    await page.locator('[data-load-retry]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-provider="deepseek"]')).toBeVisible();
    // El mensaje útil está a la vista; el nombre técnico queda en «Detalles para soporte».
    await expect(page.locator('[data-provider="deepseek"] [data-purpose]')).toBeVisible();
    await expect(page.locator('[data-provider="deepseek"] [data-tech]')).toBeHidden();
    await page.locator('[data-provider="deepseek"] [data-support] summary').click();
    await expect(page.locator('[data-provider="deepseek"] [data-tech]')).toBeVisible();
    expect(state.external).toEqual([]);
  });

  test('proveedores: un guardado fallido no parece guardado, vacía el campo, conserva la terminación y dice cómo seguir', async ({ context, page }) => {
    const state = await serveUx07(context, { putFail: 502, caps: [...ALL, 'manage_options'] });
    await open(page, '#/ajustes/proveedores', undefined, '[data-view="settings-providers"]');
    const row = page.locator('[data-provider="deepseek"]');
    await row.locator('[data-input]').fill('nueva-clave-sintetica-123');
    await row.getByRole('button', { name: 'Reemplazar' }).click();
    await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.');
    await expect(page.locator('[data-notice-next]')).toContainText('pide ayuda');
    await expect(page.locator('[data-status]')).not.toContainText('guardada');
    await expect(row.locator('[data-state-text]')).toContainText('termina en ••••9f2a');
    await expect(row.locator('[data-input]')).toHaveValue('');
    const text = await bodyText(page);
    expect(text).not.toMatch(/<html|Bad Gateway|nginx/i);
    expect(text).not.toContain('nueva-clave-sintetica-123');
    // Solo lectura: la línea del archivo va en soporte y arriba se dice a quién pedirla.
    state.readOnly = true;
    await page.getByRole('button', { name: 'Actualizar' }).click();
    await expect(page.locator('[data-provider="openai"] [data-manual-lead]')).toContainText('Pide a quien administra el servidor');
    await expect(page.locator('[data-provider="openai"] .bsc-set__manual')).toBeHidden();
    expect(state.external).toEqual([]);
  });

  test('canales: la lectura falla con HTML crudo, se explica el paso siguiente y los ajustes técnicos quedan en soporte', async ({ context, page }) => {
    const state = await serveUx07(context, { channelFail: 502 });
    await open(page, '#/ajustes/canales', undefined, '[data-view="settings-channels"]');
    await expect(page.locator('[data-load-text]')).toHaveText('No se pudo leer el estado de los canales.');
    await expect(page.locator('[data-load-next]')).toContainText('pide acceso o ayuda');
    expect(await bodyText(page)).not.toMatch(/<html|Bad Gateway|nginx/i);
    state.channelFail = 0;
    await page.locator('[data-load-retry]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-channel="whatsapp"]')).toBeVisible();
    await expect(page.locator('.bsc-set__settings')).toBeHidden();
    await page.locator('[data-channel="whatsapp"] details.bsc-page__details summary').first().click();
    await page.locator('[data-support] summary').click();
    await expect(page.locator('.bsc-set__settings')).toBeVisible();
  });

  test('historial: el error dice qué hacer y el borrador de la respuesta se conserva si el envío falla', async ({ context, page }) => {
    const state = await serveUx07(context);
    await open(page, '#/conversaciones/' + MINE);
    const box = page.locator('[data-composer] textarea');
    await expect(box).toBeVisible();
    await box.fill('Gracias, ya te confirmo el envío.');
    state.status = { ['threads/' + MINE + '/messages']: 500 };
    await page.getByRole('button', { name: /Enviar/ }).click();
    await expect(box).toHaveValue('Gracias, ya te confirmo el envío.');
    expect(await page.locator('.bsc-conv__message', { hasText: 'Gracias, ya te confirmo' }).count()).toBe(0);
    expect(await bodyText(page)).not.toMatch(/<html|Bad Gateway/i);
    // El historial que no carga también orienta.
    state.status = { ['threads/' + BOT + '/messages']: 500 };
    await page.goto('about:blank');
    await open(page, '#/conversaciones/' + BOT, undefined, '[data-state="error"]');
    await expect(page.locator('[data-state="error"]')).toContainText('Pulsa «Reintentar»');
    state.status = {};
    await page.locator('[data-state="error"] button').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.bsc-conv__message', { hasText: '¿Tienen el de 100 ml?' })).toBeVisible();
  });

  test('SEC04: la purga olvida los nombres visibles guardados para el encabezado del hilo', async () => {
    const esbuild = require('esbuild');
    const names = 'createElement,Fragment,useEffect,useLayoutEffect,useMemo,useRef,useState'.split(',');
    const stub = { name: 'stub-wp', setup(build) {
      build.onResolve({ filter: /^@wordpress\// }, (args) => ({ path: args.path, namespace: 'stub-wp' }));
      build.onLoad({ filter: /.*/, namespace: 'stub-wp' }, () => ({ contents: 'const f = () => null; export { ' + names.map((n) => 'f as ' + n).join(', ') + ' };', loader: 'js' }));
    } };
    const srcDir = path.join(plugin, 'app/src/sections/conversations');
    const result = await esbuild.build({ stdin: { contents: "export { rememberNames, labelOf, clearNames } from './List.jsx';", resolveDir: srcDir, loader: 'jsx' }, bundle: true, format: 'cjs', platform: 'node', write: false, plugins: [stub], logLevel: 'silent' });
    const module = { exports: {} };
    new Function('module', 'exports', 'require', result.outputFiles[0].text)(module, module.exports, require);
    const { rememberNames, labelOf, clearNames } = module.exports;
    const a = { id: 'a-1', channel: 'whatsapp', display_name: 'Ana Pérez' };
    const b = { id: 'b-2', channel: 'whatsapp', display_name: 'Ana Pérez' };
    // La lista recuerda el nombre con su marca de homónima; tras la purga solo queda el que viene en el propio hilo.
    rememberNames([a, b]);
    expect(labelOf(a)).toMatch(/^Ana Pérez · \S+ \d+$/);
    clearNames();
    expect(labelOf(a)).toBe('Ana Pérez');
  });

  for (const [width, height] of [[1366, 768], [390, 844]]) {
    test('navegación nativa y teclado con ' + width + ' × ' + height, async ({ context, page }) => {
      const state = await serveUx07(context, { status: { threads: 500 } });
      await open(page, '#/conversaciones', { width, height }, '[data-state="error"]');
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (width > 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      await expect(page.locator('[data-state="error"]')).toContainText('avisa a quien administra el sitio');
      state.status = {};
      await page.locator('[data-state="error"] button').focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
      expect(await bodyText(page)).not.toMatch(PLACEHOLDER_ROW);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      expect(state.external).toEqual([]);
    });
  }
});
