const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX08: Inicio prioriza el trabajo pendiente. La cola sale del servidor (control.attention, ya filtrada por visibilidad),
// el siguiente chat es el más antiguo en espera con desempate estable y abrirlo no lo toma. Servidor doble en memoria.
// BSC_UX08_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX08_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_UX08_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX08_BUNDLE || '';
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
    if (endpoint === 'control') {
      state.controlCalls = (state.controlCalls || 0) + 1;
      if (state.controlFail) return route.abort('failed');
      if (state.controlStatus) return json(state.controlStatus, {});
      if (state.controlDown) return json(500, {});
      const seen = state.threads.filter((item) => item.owner_id === undefined || item.owner_id === ME || allowed('bsc_chat_assign'));
      const waitingList = seen.filter((item) => item.state === 'waiting').sort((a, b) => String(a.waiting_since).localeCompare(String(b.waiting_since)) || a.id.localeCompare(b.id));
      const attention = state.attention === undefined ? {
        waiting: waitingList.length,
        oldest_seconds: waitingList.length ? Math.max(0, Math.round((Date.now() - Date.parse(waitingList[0].waiting_since)) / 1000)) : null,
        with_agent: seen.filter((item) => item.state === 'human' && item.owner_id !== undefined).length,
      } : state.attention;
      const alerts = attention === null ? [{ code: 'attention_unavailable', severity: 'warning', channel: null, target: null }] : (state.alerts || []);
      return json(200, { mode: state.mode, degraded: false, channels: [], attention, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts, can_pause: false, ...(state.paymentsReview === undefined ? {} : { payments_review: state.paymentsReview }) });
    }
    if (state.status && state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'agents') return allowed('bsc_chat_assign') ? json(200, { items: [{ user_id: ME, display_name: 'Marcela (yo)' }, { user_id: 6, display_name: 'Camila Asesora' }] }) : json(403, {});
    if (endpoint === 'threads' && req.method() === 'GET') {
      if (!allowed('bsc_chat_read')) return json(403, {});
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      const wanted = url.searchParams.get('state');
      state.listCalls = (state.listCalls || []).concat([{ state: wanted, limit }]);
      if (state.listFail) return route.abort('failed');
      const visible = state.threads.filter((item) => (item.owner_id === undefined || item.owner_id === ME || allowed('bsc_chat_assign')) && (!wanted || item.state === wanted));
      if (wanted === 'waiting') visible.sort((a, b) => String(a.waiting_since).localeCompare(String(b.waiting_since)) || a.id.localeCompare(b.id));
      const page = visible.slice(start, start + limit);
      return json(200, { items: page.map((item) => ({ ...item })), ...(start + limit < visible.length ? { next_cursor: String(start + limit) } : {}) });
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

// ---- UX08 ----
const home = (page) => page.locator('[data-view="home"]');
const pending = (page) => page.locator('[data-pending]');
const queue = (page) => page.locator('.bsc-app__queue');
const WAIT_A = id(21);
const WAIT_B = id(22);
const WAIT_C = id(23);
const HIDDEN = id(24);
// Dos esperas con la MISMA hora (A y B, A con id menor) y una más reciente (C). Un hilo de otra asesora no es visible.
function queueSeed(over = {}) {
  const base = seed();
  const same = iso(30);
  base.threads = [
    thread(1, { id: WAIT_B, display_name: 'Beatriz Mora', state: 'waiting', waiting_since: same, reason: 'Pidió una asesora' }),
    thread(2, { id: WAIT_C, display_name: 'Carla Soto', state: 'waiting', waiting_since: iso(5), reason: 'Cambio de dirección' }),
    thread(3, { id: WAIT_A, display_name: 'Ana Gil', state: 'waiting', waiting_since: same, reason: 'Pidió una asesora' }),
    thread(4, { id: HIDDEN, display_name: 'Clienta Ajena Secreta', state: 'human', owner_id: 6, preview: 'No debe verse' }),
    thread(5, { id: MINE, display_name: 'Daniela Torres', state: 'human', owner_id: ME }),
  ];
  base.messages = {};
  base.threads.forEach((item) => { base.messages[item.id] = [{ id: id(7000 + Number(item.id.slice(-3))), thread_id: item.id, sequence: 1, author: 'customer', kind: 'text', body: 'Hola ' + item.display_name, delivery: 'received', at: iso(20) }]; });
  return { ...base, ...over };
}
const noAssign = ALL.filter((cap) => cap !== 'bsc_chat_assign');

test.beforeEach(() => { asUser = ME; });

test.describe('UX08 · Inicio prioriza el trabajo pendiente', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('la cifra de Inicio y la de la cabecera son la misma cola autorizada; el siguiente chat es el más antiguo con desempate estable y abrirlo no lo toma', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), caps: noAssign });
    const external = [];
    page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) external.push(u); });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="waiting"]')).toContainText('3 chats en espera');
    await expect(queue(page)).toContainText('3 en espera');
    await expect(home(page).locator('.bsc-app__facts')).toContainText('3');
    // La cola no cuenta ni nombra hilos ajenos: la asesora sin permiso de asignar no ve el de otra persona.
    await expect(home(page)).not.toContainText('Clienta Ajena Secreta');
    const next = pending(page).locator('[data-next-chat]');
    await expect(next).toHaveText('Ver el siguiente chat');
    // Empate de hora entre A y B: gana el identificador menor, siempre el mismo.
    await expect(next).toHaveAttribute('href', '#/conversaciones/' + WAIT_A);
    expect(state.listCalls.every((call) => call.state === 'waiting' && call.limit === 1)).toBe(true);

    await next.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Ana Gil');
    await expect.poll(() => hash(page)).toBe('#/conversaciones/' + WAIT_A);
    // Abrir no toma: ninguna escritura y el chat sigue en espera.
    expect(state.calls.filter((call) => call.method === 'POST' && call.endpoint.endsWith('/take'))).toHaveLength(0);
    expect(state.threads.find((item) => item.id === WAIT_A).state).toBe('waiting');

    // Atrás regresa a Inicio con su cola intacta.
    await page.goBack();
    await expect(pending(page).locator('[data-queue="waiting"]')).toContainText('3 chats en espera');
    expect(external).toEqual([]);
  });

  test('otra toma reconcilia el contador y el siguiente chat sin recargar', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), caps: noAssign });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-next-chat]')).toHaveAttribute('href', '#/conversaciones/' + WAIT_A);
    state.steal(WAIT_A, 6);
    await expect(pending(page).locator('[data-queue="waiting"]')).toContainText('2 chats en espera');
    await expect(queue(page)).toContainText('2 en espera');
    await expect(pending(page).locator('[data-next-chat]')).toHaveAttribute('href', '#/conversaciones/' + WAIT_B);
    state.steal(WAIT_B, 6);
    state.steal(WAIT_C, 6);
    await expect(pending(page).locator('[data-queue="zero"]')).toHaveText('No hay chats en espera');
    await expect(pending(page).locator('[data-next-chat]')).toHaveCount(0);
  });

  test('lo que reporta control es lo que se ve: 13 en espera aunque la oficina esté cerrada', async ({ context, page }) => {
    // Oficina cerrada: la cola no cambia de significado, sigue siendo la del servidor.
    await serve(context, { ...queueSeed(), caps: noAssign, attention: { waiting: 13, oldest_seconds: 5400, with_agent: 2 } });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="waiting"]')).toContainText('13 chats en espera · el más antiguo, 1 h 30 min');
    await expect(queue(page)).toContainText('13 en espera');
    await expect(home(page).locator('[data-alerts-empty]')).toHaveText('Sin avisos de canales ni de gasto.');
    await expect(home(page)).not.toContainText('Nada pendiente');
  });

  test('PAGO01: «Pagos por revisar: N» se ve en Inicio con su siguiente paso', async ({ context, page }) => {
    await serve(context, { ...queueSeed(), alerts: [{ code: 'payments_review', severity: 'warning', channel: null, target: null }], paymentsReview: 3 });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    const alert = home(page).locator('.bsc-app__alert');
    await expect(alert).toHaveCount(1);
    await expect(alert).toContainText('Pagos por revisar: 3.');
    await expect(alert).toContainText('Revisa las notas privadas de esos pedidos en WooCommerce');
    await expect(home(page).locator('[data-alerts-empty]')).toHaveCount(0);
  });

  test('cero real dice que no hay chats en espera; sin datos o con fallo nunca se convierte en «Nada pendiente»', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), threads: [], messages: {}, caps: noAssign });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="zero"]')).toHaveText('No hay chats en espera');
    await expect(home(page).locator('[data-alerts-empty]')).toHaveText('Nada pendiente.');
    await expect(queue(page)).toContainText('0 en espera');

    // La fuente de la cola falla: el servidor devuelve attention nulo con su alerta.
    state.attention = null;
    await expect(pending(page).locator('[data-queue="unknown"]')).toHaveText('Sin datos de la cola');
    await expect(queue(page)).toHaveText('Cola sin datos');
    await expect(home(page)).not.toContainText('Nada pendiente');
    await expect(home(page)).not.toContainText('No hay chats en espera');
    await expect(pending(page).locator('[data-next-chat]')).toHaveCount(0);

    // Se recupera y vuelve la cifra real.
    state.attention = undefined;
    await expect(pending(page).locator('[data-queue="zero"]')).toBeVisible();
  });

  test('si la lectura se cae después de mostrar datos, no afirma cero ni ofrece un enlace viejo; reintentar recupera', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), threads: [], messages: {}, caps: noAssign });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="zero"]')).toBeVisible();
    state.controlDown = true;
    await expect(pending(page).locator('[data-queue="unconfirmed"]')).toHaveText('Sin confirmar');
    await expect(home(page)).toContainText('No se pudo actualizar');
    await expect(home(page)).not.toContainText('Nada pendiente');
    await expect(home(page)).not.toContainText('No hay chats en espera');
    state.controlDown = false;
    await home(page).getByRole('button', { name: 'Reintentar' }).first().click();
    await expect(pending(page).locator('[data-queue="zero"]')).toBeVisible();
  });

  test('si falla la búsqueda del siguiente chat, lo dice y se recupera con Reintentar sin perder la cifra', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), caps: noAssign });
    state.listFail = true;
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="waiting"]')).toContainText('3 chats en espera');
    await expect(pending(page).locator('[data-next-state="error"]')).toContainText('No se pudo buscar el siguiente chat');
    await expect(pending(page).locator('[data-next-chat]')).toHaveCount(0);
    state.listFail = false;
    await pending(page).getByRole('button', { name: 'Reintentar' }).click();
    await expect(pending(page).locator('[data-next-chat]')).toHaveAttribute('href', '#/conversaciones/' + WAIT_A);
  });

  test('con cero casos y modo simulado invita a practicar con datos ficticios; sin simulación, no', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), threads: [], messages: {}, caps: noAssign, mode: 'simulation' });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-practice]')).toContainText('practicar con datos ficticios');
    await pending(page).locator('[data-practice] a').click();
    await expect(page.locator('[data-demo-start]')).toBeVisible();
    // Sin métricas inventadas: la cifra es la del servidor (0), no una de la demostración.
    await page.goBack();
    await expect(queue(page)).toContainText('0 en espera');
    expect(state.calls.some((call) => call.endpoint === 'control')).toBe(true);
  });

  test('sin simulación, cero casos no ofrece práctica', async ({ context, page }) => {
    await serve(context, { ...queueSeed(), threads: [], messages: {}, caps: noAssign, mode: 'supervised' });
    await open(page, '#/inicio', { width: 1366, height: 768 }, '[data-view="home"]');
    await expect(pending(page).locator('[data-queue="zero"]')).toBeVisible();
    await expect(pending(page).locator('[data-practice]')).toHaveCount(0);
  });

  test('los filtros y la búsqueda de Conversaciones se conservan al abrir el siguiente chat desde Inicio y volver con Atrás', async ({ context, page }) => {
    await serve(context, { ...queueSeed(), caps: noAssign });
    await open(page, '#/conversaciones');
    await page.getByPlaceholder('Buscar conversación').fill('Ana');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('whatsapp');
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('Ana');
    await page.evaluate(() => { window.location.hash = '#/inicio'; });
    await expect(pending(page).locator('[data-next-chat]')).toBeVisible();
    await pending(page).locator('[data-next-chat]').click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Ana Gil');
    await page.goBack();
    await expect(pending(page)).toBeVisible();
    await page.goBack();
    await expect(page.locator('.bsc-conv')).toBeVisible();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('Ana');
    await expect(page.getByRole('combobox', { name: 'Canal' })).toHaveValue('whatsapp');
  });

  test('un 403 de control purga los filtros y la búsqueda: al volver quedan vacíos (SEC04)', async ({ context, page }) => {
    const state = await serve(context, { ...queueSeed(), caps: noAssign });
    await open(page, '#/conversaciones');
    await page.getByPlaceholder('Buscar conversación').fill('Ana');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('whatsapp');
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('Ana');
    // Sin recargar la página: el 403 de control dispara la purga de SEC04 en la misma sesión de memoria.
    const before = state.controlCalls;
    state.controlStatus = 403;
    await expect.poll(() => state.controlCalls - before, { timeout: 10000 }).toBeGreaterThanOrEqual(1);
    await page.waitForTimeout(500);
    state.controlStatus = 0;
    await page.evaluate(() => { window.location.hash = '#/inicio'; });
    await page.waitForTimeout(300);
    await page.evaluate(() => { window.location.hash = '#/conversaciones'; });
    await expect(page.locator('.bsc-conv')).toBeVisible();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('');
    await expect(page.getByRole('combobox', { name: 'Canal' })).toHaveValue('');
  });

  for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
    test('en ' + viewport.width + ' × ' + viewport.height + ' el menú nativo, el teclado y el enlace siguen disponibles', async ({ context, page }) => {
      await serve(context, { ...queueSeed(), caps: noAssign });
      await open(page, '#/inicio', viewport, '[data-view="home"]');
      await expect(page.locator('#adminmenumain')).toBeAttached();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      const next = pending(page).locator('[data-next-chat]');
      await expect(next).toBeVisible();
      const box = await next.boundingBox();
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(viewport.width + 1);
      // Sin desbordamiento horizontal de la vista.
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
      // Por teclado se llega al enlace y se abre el hilo.
      await page.locator('.bsc-app__title').focus();
      for (let n = 0; n < 40 && !(await next.evaluate((node) => node === document.activeElement)); n++) await page.keyboard.press('Tab');
      await expect(next).toBeFocused();
      await page.keyboard.press('Enter');
      await expect.poll(() => hash(page)).toBe('#/conversaciones/' + WAIT_A);
    });
  }
});
