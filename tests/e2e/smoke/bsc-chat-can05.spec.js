const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// CAN05: recuperar mensajes, acuses y borradores al reconectar. Servidor doble con el contrato de GET /threads/{id}/messages?sync=
// (cursor opaco, solape de acuses, instantánea con hueco) y la carcasa de CAN03.
// BSC_CAN05_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_CAN05_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_CAN05_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_CAN05_BUNDLE || '';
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
  const state = { ...seed(), caps: ALL, calls: [], keys: new Map(), down: false, lose: null, mode: 'supervised', folded: false, delay: 0, window: 50, ...over };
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
  state.ack = (threadId, sequence, delivery) => { state.messages[threadId].find((message) => message.sequence === sequence).delivery = delivery; find(threadId).version += 1; };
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
      // Lo que el servidor sabe en el instante de la petición, aunque la respuesta se retenga (lecturas fuera de orden).
      const list = state.messages[threadId].map((message) => ({ ...message }));
      const sync = url.searchParams.get('sync');
      const held = (state.holds || []).find((h) => !h.used && h.match(call));
      if (held) { held.used = true; await held.wait; }
      if (sync) {
        const head = list.length ? list[list.length - 1].sequence : 0;
        const cursor = (n) => n + '.sig-' + threadId + '-' + asUser;
        const found = /^(\d+)\.sig-/.exec(sync);
        const valid = found && sync === cursor(Number(found[1])) && !state.expire;
        if (!valid || head - Number(found[1]) > 200) {
          const tail = list.slice(-state.window);
          return json(200, { items: tail, cursor: cursor(head), snapshot: true, ...(sync !== 'start' ? { gap: true } : {}), ...(list.length > tail.length ? { next_cursor: String(tail[0].sequence) } : {}) });
        }
        return json(200, { items: list.filter((message) => message.sequence > Number(found[1]) - 20), cursor: cursor(head), snapshot: false });
      }
      const all = list.filter((message) => !before || message.sequence < before);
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


const field = (page) => page.locator('.bsc-conv__form textarea');
const submit = (page) => page.locator('.bsc-conv__form button[type="submit"]');
const messages = (page) => page.locator('.bsc-conv__message');
const link = (page) => page.locator('[data-conv-link]');
const syncCalls = (state) => state.calls.filter((call) => call.method === 'GET' && call.endpoint.endsWith('/messages') && call.query.get('sync'));

// La red se corta de verdad para el servidor doble y para el navegador (navigator.onLine y sus eventos).
const goOffline = async (page, state) => {
  state.down = true;
  await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => false }); window.dispatchEvent(new Event('offline')); });
};
const goOnline = async (page, state) => {
  state.down = false;
  await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => true }); window.dispatchEvent(new Event('online')); });
};
const setVisible = (page, visible) => page.evaluate((value) => {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (value ? 'visible' : 'hidden') });
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => !value });
  document.dispatchEvent(new Event('visibilitychange'));
}, visible);

test.beforeEach(() => { asUser = ME; });

test.describe('CAN05 · recuperar al reconectar', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('una respuesta que el servidor aplicó pero cuya confirmación se perdió se confirma con su clave y sale una sola vez', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    state.lose = 'messages';
    await field(page).fill('Te confirmo el envío');
    await submit(page).click();
    await expect(page.locator('.bsc-conv__error')).toContainText('No se confirmó el envío');
    expect(state.effects).toBe(1);
    await expect(field(page)).toHaveValue('Te confirmo el envío');
    // La red se cae y vuelve: se confirma sola con la misma clave, sin pedir otra pulsación y sin duplicar.
    await goOffline(page, state);
    await expect(link(page)).toHaveAttribute('data-conv-link', 'offline');
    await goOnline(page, state);
    await expect(field(page)).toHaveValue('');
    await expect(messages(page)).toHaveCount(4);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Te confirmo el envío' })).toHaveCount(1);
    expect(state.effects).toBe(1);
    const sent = writes(state, 'messages');
    expect(sent.length).toBe(2);
    expect(sent[0].key).toMatch(UUID);
    expect(sent[1].key).toBe(sent[0].key);
    await expect(link(page)).toHaveCount(0);
  });

  test('sin conexión desde el inicio: aviso visible y accesible, texto conservado y una sola salida al volver', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    // La región existe antes del aviso, para que los lectores de pantalla lo anuncien.
    const region = page.locator('[data-conv-link-region]');
    await expect(region).toHaveAttribute('role', 'status');
    await expect(region).toHaveAttribute('aria-live', 'polite');
    await goOffline(page, state);
    await field(page).fill('Mensaje hecho sin red');
    await submit(page).click();
    await expect(link(page)).toContainText('Sin conexión');
    await expect(field(page)).toHaveValue('Mensaje hecho sin red');
    expect(state.effects || 0).toBe(0);
    await goOnline(page, state);
    await expect(messages(page)).toHaveCount(4);
    await expect(field(page)).toHaveValue('');
    expect(state.effects).toBe(1);
    expect(new Set(writes(state, 'messages').map((call) => call.key)).size).toBe(1);
    await expect(link(page)).toHaveCount(0);
  });

  test('otra asesora tomó el hilo mientras no había conexión: el borrador no sale', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await goOffline(page, state);
    await field(page).fill('Respuesta tardía');
    await submit(page).click();
    await expect(link(page)).toContainText('Sin conexión');
    state.steal(MINE, 6);
    const before = writes(state, 'messages').length;
    await goOnline(page, state);
    await expect(page.locator('.bsc-conv__thread')).toContainText('Otra asesora tomó este chat primero');
    await expect(link(page)).toHaveCount(0);
    expect(state.effects || 0).toBe(0);
    expect(writes(state, 'messages').length).toBe(before);
    await expect(messages(page)).toHaveCount(3);
  });

  // El hilo abierto queda fuera de la primera página de la bandeja (50): la lista en vivo no lo trae y su estado guardado puede ser viejo.
  const pastFirstPage = () => {
    const base = seed();
    base.threads = [...Array.from({ length: 55 }, (_, n) => thread(100 + n, { id: id(100 + n), display_name: 'Relleno ' + n, state: 'bot', last_at: iso(900 + n) })), ...base.threads];
    return base;
  };
  const threadReads = (state, since) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE && call.time >= since);

  test('hilo fuera de la primera página: antes de reenviar se pide su estado actual y si otra persona lo tomó no sale', async ({ context, page }) => {
    const state = await serve(context, pastFirstPage());
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await goOffline(page, state);
    await field(page).fill('Respuesta que ya no me toca');
    await submit(page).click();
    await expect(link(page)).toContainText('Sin conexión');
    state.steal(MINE, 6);
    const before = writes(state, 'messages').length;
    const since = Date.now();
    await goOnline(page, state);
    await expect.poll(() => threadReads(state, since).length, { timeout: 8000 }).toBeGreaterThan(0);
    await expect(link(page)).toHaveCount(0);
    await page.waitForTimeout(500);
    expect(writes(state, 'messages').length).toBe(before);
    expect(state.effects || 0).toBe(0);
    await expect(page.locator('.bsc-conv__thread')).toContainText('Otra asesora tomó este chat primero');
  });

  test('hilo fuera de la primera página que sigue siendo mío: se confirma con su clave tras pedir su estado', async ({ context, page }) => {
    const state = await serve(context, pastFirstPage());
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await goOffline(page, state);
    await field(page).fill('Sigue siendo mi chat');
    await submit(page).click();
    await expect(link(page)).toContainText('Sin conexión');
    const since = Date.now();
    await goOnline(page, state);
    await expect(messages(page)).toHaveCount(4);
    expect(threadReads(state, since).length).toBeGreaterThan(0);
    expect(state.effects).toBe(1);
    expect(new Set(writes(state, 'messages').map((call) => call.key)).size).toBe(1);
  });

  test('pestaña oculta: al volver recupera lo nuevo por cursor, sin duplicar, y refresca el acuse', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Claro, te envío el enlace de pago.' }).locator('.bsc-conv__time')).toHaveClass(/bsc-conv__time--uncertain/);
    expect(syncCalls(state).map((call) => call.query.get('sync'))).toEqual(['start']);
    await setVisible(page, false);
    state.say(MINE, 'customer', 'Llegó con la pestaña oculta');
    state.ack(MINE, 2, 'read');
    await setVisible(page, true);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Llegó con la pestaña oculta' })).toHaveCount(1);
    await expect(messages(page)).toHaveCount(4);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Claro, te envío el enlace de pago.' }).locator('.bsc-conv__time')).not.toHaveClass(/bsc-conv__time--uncertain/);
    expect(syncCalls(state).some((call) => /^\d+\.sig-/.test(call.query.get('sync')))).toBe(true);
  });

  test('lecturas fuera de orden: la respuesta lenta no pisa a la nueva ni baja un acuse', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    let release;
    const hold = { used: false, wait: new Promise((resolve) => { release = resolve; }), match: (call) => call.endpoint.endsWith('/messages') && /^\d+\.sig-/.test(call.query.get('sync') || '') };
    state.holds = [hold];
    state.say(MINE, 'customer', 'Primera novedad');
    await expect.poll(() => hold.used, { timeout: 8000 }).toBe(true);
    state.say(MINE, 'customer', 'Segunda novedad');
    state.ack(MINE, 2, 'read');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Segunda novedad' })).toHaveCount(1, { timeout: 8000 });
    await expect(messages(page)).toHaveCount(5);
    release();
    await page.waitForTimeout(800);
    await expect(messages(page)).toHaveCount(5);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Segunda novedad' })).toHaveCount(1);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Claro, te envío el enlace de pago.' }).locator('.bsc-conv__time')).not.toHaveClass(/bsc-conv__time--uncertain/);
  });

  test('cursor vencido: se rehace desde el registro propio y se indica lo que falta', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await expect(page.locator('[data-conv-gap]')).toHaveCount(0);
    state.expire = true;
    state.window = 2;
    state.say(MINE, 'customer', 'Después del hueco');
    await expect(page.locator('[data-conv-gap]')).toContainText('Faltan mensajes intermedios');
    await expect(page.locator('[data-conv-gap]')).toContainText('no los entrega de nuevo');
    await expect(messages(page)).toHaveCount(2);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Después del hueco' })).toHaveCount(1);
  });

  test('permiso retirado durante la recuperación: se purgan la vista y el borrador', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(messages(page)).toHaveCount(3);
    await goOffline(page, state);
    await field(page).fill('Borrador privado de la clienta');
    await submit(page).click();
    await expect(link(page)).toContainText('Sin conexión');
    state.threads.splice(state.threads.findIndex((item) => item.id === MINE), 1);
    await goOnline(page, state);
    await expect(field(page)).toHaveCount(0);
    await expect(messages(page)).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText('Borrador privado de la clienta');
    await expect(page.locator('body')).not.toContainText('Daniela Torres');
    expect(state.effects || 0).toBe(0);
  });

  test('las reglas del cliente: acuses sin retroceso, hueco que sustituye y purga de cursores por sesión', async () => {
    const esbuild = require('esbuild');
    const built = esbuild.buildSync({ entryPoints: [path.resolve(plugin, 'app/src/sections/conversations/store.js')], bundle: true, format: 'cjs', write: false, platform: 'node', logLevel: 'silent' });
    const mod = { exports: {} };
    new Function('module', 'exports', built.outputFiles[0].text)(mod, mod.exports);
    const { mergeMessages, settleDelivery, applySync, createSession, purgeSession, purgeThreadDrafts, linkState } = mod.exports;
    const m = (sequence, delivery, extra = {}) => ({ id: 'm' + sequence, sequence, author: 'agent', kind: 'text', body: 'x' + sequence, delivery, ...extra });
    // Acuses en orden inverso y eco repetido: converge al mismo historial sin duplicar ni retroceder.
    const forward = mergeMessages(mergeMessages([m(1, 'pending')], [m(1, 'accepted')]), [m(1, 'delivered'), m(1, 'read')]);
    const reverse = mergeMessages(mergeMessages([m(1, 'read')], [m(1, 'delivered')]), [m(1, 'accepted'), m(1, 'pending'), m(1, 'accepted')]);
    expect(forward).toHaveLength(1);
    expect(forward[0].delivery).toBe('read');
    expect(reverse[0].delivery).toBe('read');
    // Un fallo tardío no baja una entrega confirmada; una incertidumbre sí sustituye a una espera.
    expect(settleDelivery(m(1, 'delivered'), m(1, 'failed')).delivery).toBe('delivered');
    expect(settleDelivery(m(1, 'failed'), m(1, 'uncertain')).delivery).toBe('failed');
    expect(settleDelivery(m(1, 'in_flight'), m(1, 'uncertain')).delivery).toBe('uncertain');
    expect(settleDelivery(m(1, 'uncertain'), m(1, 'accepted')).delivery).toBe('accepted');
    // Fuera de orden por secuencia: ascendente y sin duplicados; las notas nunca entran.
    expect(mergeMessages([m(3, 'accepted'), m(1, 'received')], [m(2, 'accepted'), m(3, 'delivered'), m(4, 'internal', { kind: 'note' })]).map((x) => x.sequence + ':' + x.delivery)).toEqual(['1:received', '2:accepted', '3:delivered']);
    // Sin hueco se une; con hueco se sustituye y se pagina desde lo recuperado.
    expect(applySync([m(1, 'received')], { items: [m(2, 'received')] })).toMatchObject({ gap: false, next: undefined });
    expect(applySync([m(1, 'received')], { items: [m(5, 'received')], gap: true, next_cursor: '5' }).items.map((x) => x.sequence)).toEqual([5]);
    expect(linkState(false, false)).toBe('offline');
    expect(linkState(true, true)).toBe('reconnecting');
    expect(linkState(true, false)).toBe('');
    // Borradores, claves y cursores son de la persona: la purga los borra y otra sesión no hereda nada.
    const mine = createSession(5);
    mine.drafts.set('t1:reply', 'texto'); mine.pending.set('t1:reply', { key: 'k' }); mine.sync.set('t1', '60.firma'); mine.sync.set('t2', '3.firma');
    purgeThreadDrafts(mine, 't1');
    expect(mine.sync.has('t1')).toBe(false);
    expect(mine.sync.has('t2')).toBe(true);
    expect(mine.drafts.size + mine.pending.size).toBe(0);
    mine.drafts.set('t2:reply', 'otro');
    purgeSession(mine);
    expect(mine.sync.size + mine.drafts.size + mine.pending.size).toBe(0);
    const other = createSession(6);
    expect(other.sync.size + other.drafts.size + other.pending.size).toBe(0);
    const anonymous = createSession(0);
    anonymous.sync.set('t1', 'x');
    expect(anonymous.sync.size).toBe(0);
  });
});
