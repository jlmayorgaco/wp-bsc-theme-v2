const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// CAN06: el compositor y el hilo muestran qué se puede enviar por canal, qué se degradó y qué se bloqueó, con la matriz real de ChannelPolicy.
// La matriz de cada hilo la calcula PHP (ChannelPolicy::capabilities + InboxQueries::capability_view), no un duplicado en JavaScript.
// Reutiliza la carcasa y el servidor doble de APP02. Red lenta o rota: `gate()` retiene o aborta la petición antes del efecto.
// BSC_CAN06_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_CAN06_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_CAN06_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_CAN06_BUNDLE || '';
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

// ---- CAN06 ----
const reset = (state, threadId, rows) => {
  state.messages[threadId] = rows.map(([sequence, author, body, minutes, extra = {}]) => ({ id: id(5000 + sequence + threadId.length), thread_id: threadId, sequence, author, kind: 'text', body, delivery: author === 'customer' ? 'received' : 'delivered', at: iso(minutes), ...extra }));
  const item = state.threads.find((candidate) => candidate.id === threadId);
  item.version += 1;
};
const bubbles = (page) => page.locator('.bsc-conv__message');
// La matriz sale de las clases reales: la misma que proyecta la bandeja para cada hilo.
function matrix(channel, account, windowState, context = {}, policy = {}) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    $root = $argv[1];
    foreach (['Ports/Clock', 'Application/Data/InboundEvent', 'Ports/ChannelPolicy', 'Ports/ChannelCapabilities', 'Infrastructure/Meta/ChannelPolicy', 'Application/Inbox/InboxQueries'] as $f) require_once $root . '/src/' . $f . '.php';
    $clock = new class implements BSC\\Chat\\Ports\\Clock { public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-12-21T12:00:00Z'); } };
    $p = json_decode($argv[5], true);
    $policies = ['whatsapp' => ['wa-1' => ['version' => 'v1', 'window_seconds' => 86400, 'templates' => ['service' => ['seat_ready']]] + $p], 'instagram' => ['ig-1' => ['version' => 'v1', 'window_seconds' => 86400, 'templates' => [], 'human_agent_seconds' => 0] + $p]];
    $policy = new BSC\\Chat\\Infrastructure\\Meta\\ChannelPolicy($clock, $policies);
    $m = $policy->capabilities($argv[2], $argv[3], $argv[4], json_decode($argv[6], true));
    echo json_encode(BSC\\Chat\\Application\\Inbox\\InboxQueries::capability_view($m, $argv[2]), JSON_UNESCAPED_UNICODE);
  `;
  const result = spawnSync(php, ['-r', stub, plugin, channel, account, windowState, JSON.stringify(policy), JSON.stringify({ granted: true, ...context })], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
  return JSON.parse(result.stdout);
}

const withCaps = (state, threadId, caps, window) => {
  const item = state.threads.find((candidate) => candidate.id === threadId);
  item.capabilities = caps;
  if (window) item.window = window;
  item.version += 1;
};
const OPEN = { state: 'open', until: new Date(Date.now() + 6 * 3600000).toISOString() };
const details = (page) => page.locator('[data-capabilities]');
const rowOf = (page, format) => page.locator('[data-capabilities] li[data-format="' + format + '"]');

test.describe('CAN06 · capacidades por canal y degradación', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('WhatsApp con la ventana abierta: qué se puede enviar, qué se degrada y qué no sale, con su motivo', async ({ context, page }) => {
    const state = await serve(context);
    withCaps(state, MINE, matrix('whatsapp', 'wa-1', 'open'), OPEN);
    const external = [];
    page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) external.push(u); });
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
    const panel = details(page);
    await expect(panel).toHaveCount(1);
    await expect(panel).toHaveAttribute('data-outbound', 'yes');
    // Plegado por defecto: no empuja el compositor. Se abre con teclado.
    await expect(rowOf(page, 'text')).toBeHidden();
    await panel.locator('summary').focus();
    await page.keyboard.press('Enter');
    await expect(rowOf(page, 'text')).toBeVisible();
    await expect(rowOf(page, 'text')).toContainText('Disponible');
    await expect(rowOf(page, 'buttons')).toHaveAttribute('data-status', 'ok');
    await expect(rowOf(page, 'template')).toHaveAttribute('data-status', 'ok');
    // La lista nativa no se envía: se degrada, y el motivo está a la vista.
    await expect(rowOf(page, 'list')).toHaveAttribute('data-status', 'degraded');
    await expect(rowOf(page, 'list')).toContainText('se envía como lista numerada en texto');
    await expect(rowOf(page, 'list')).toContainText('Meta lo permite');
    // Un adjunto de salida sin alternativa queda bloqueado con motivo, no desaparece.
    await expect(rowOf(page, 'image_out')).toHaveAttribute('data-status', 'blocked');
    await expect(rowOf(page, 'image_out')).toContainText('No disponible');
    await expect(rowOf(page, 'image_out')).toContainText('BSC todavía no lo envía');
    // Los códigos internos nunca se muestran.
    expect(await panel.innerText()).not.toMatch(/not_sent_by_bsc|window_closed|unknown_policy/);
    // El estado se comunica con texto, no solo con color.
    for (const status of ['ok', 'degraded', 'blocked']) await expect(page.locator('[data-capabilities] li[data-status="' + status + '"]').first()).toContainText(/Disponible|Se degrada|No disponible/);
    expect(external).toEqual([]);
  });

  test('Instagram fuera de ventana: no sale ni el texto alternativo y la causa se explica', async ({ context, page }) => {
    const state = await serve(context);
    withCaps(state, CLOSED, matrix('instagram', 'ig-1', 'closed'), { state: 'closed', until: null });
    state.threads.find((item) => item.id === CLOSED).channel = 'instagram';
    await open(page, '#/conversaciones/' + CLOSED);
    await expect(page.locator('[data-state="window-closed"]')).toBeVisible();
    await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveCount(0);
    await expect(details(page)).toHaveAttribute('data-outbound', 'no');
    await details(page).locator('summary').click();
    await expect(rowOf(page, 'text')).toHaveAttribute('data-status', 'blocked');
    await expect(rowOf(page, 'text')).toContainText('La ventana de 24 horas está cerrada');
    await expect(rowOf(page, 'numbered_text')).toHaveAttribute('data-status', 'blocked');
    await expect(rowOf(page, 'template')).toContainText('Este canal no ofrece este formato');
    await expect(rowOf(page, 'voice_in')).toContainText('enlace temporal');
    // Se puede dejar una nota privada.
    await expect(page.getByRole('button', { name: 'Dejar una nota privada' })).toBeVisible();
  });

  test('con la ventana abierta pero sin permiso de salida, la matriz bloquea y ofrece la nota privada', async ({ context, page }) => {
    const state = await serve(context);
    withCaps(state, MINE, matrix('whatsapp', 'wa-1', 'open', { granted: false }), OPEN);
    await open(page, '#/conversaciones/' + MINE);
    const closed = page.locator('[data-state="window-closed"]');
    await expect(closed).toBeVisible();
    await expect(closed).toContainText('Este canal no permite enviar ahora.');
    await expect(closed).toContainText('Falta el permiso de salida');
    await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveCount(0);
    expect(state.effects || 0).toBe(0);
  });

  test('una cuenta sin botones degrada a lista numerada y el encabezado del hilo lo dice', async ({ context, page }) => {
    const state = await serve(context);
    withCaps(state, MINE, matrix('whatsapp', 'wa-1', 'open', {}, { capabilities: { buttons: false } }), OPEN);
    await open(page, '#/conversaciones/' + MINE);
    const summary = page.locator('[data-state="capability-summary"]');
    await expect(summary).toBeVisible();
    await expect(summary).toContainText('Botones de respuesta se envía como lista numerada en texto');
    await details(page).locator('summary').click();
    await expect(rowOf(page, 'buttons')).toHaveAttribute('data-status', 'degraded');
    await expect(rowOf(page, 'buttons')).toContainText('Esta cuenta no tiene habilitado este formato');
  });

  test('el hilo muestra los avisos de canal: qué no salió, la nota sin texto y lo que se degradó, sin marcas internas', async ({ context, page }) => {
    const state = await serve(context);
    withCaps(state, MINE, matrix('whatsapp', 'wa-1', 'open'), OPEN);
    reset(state, MINE, [
      [1, 'customer', 'Audio', 9, { kind: 'unsupported' }],
      [2, 'system', 'Sin acuse automático: La ventana de 24 horas está cerrada: solo se admiten plantillas aprobadas. [capability:blocked:window_closed]', 8, { kind: 'event', delivery: 'internal' }],
      [3, 'system', 'Nota de voz sin transcribir: se envió un único acuse y queda para una asesora [capability:voice_untranscribed:too_large]', 7, { kind: 'event', delivery: 'internal' }],
      [4, 'system', 'Botones enviados como lista numerada [capability:degraded:buttons:numbered_text]', 6, { kind: 'event', delivery: 'internal' }],
    ]);
    await open(page, '#/conversaciones/' + MINE);
    await expect(bubbles(page)).toHaveCount(4);
    await expect(page.locator('.bsc-conv__message[data-capability="blocked"]')).toContainText('Aviso de canal');
    await expect(page.locator('.bsc-conv__message[data-capability="blocked"]')).toContainText('Sin acuse automático');
    await expect(page.locator('.bsc-conv__message[data-capability="blocked"]')).toHaveAttribute('data-capability-reason', 'window_closed');
    await expect(page.locator('.bsc-conv__message[data-capability="voice_untranscribed"]')).toContainText('queda para una asesora');
    await expect(page.locator('.bsc-conv__message[data-capability="degraded"]')).toContainText('lista numerada');
    expect(await page.locator('.bsc-conv__thread').innerText()).not.toMatch(/\[capability:|\[[a-z_]+:[^\]]*\]/);
  });

  test('Instagram mide el texto en bytes: pasarse se bloquea con motivo y no envía nada', async ({ context, page }) => {
    const state = await serve(context);
    state.threads.find((item) => item.id === MINE).channel = 'instagram';
    withCaps(state, MINE, matrix('instagram', 'ig-1', 'open'), OPEN);
    await open(page, '#/conversaciones/' + MINE);
    const box = page.getByRole('textbox', { name: 'Respuesta al cliente' });
    await box.fill('á'.repeat(600));
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    const alert = page.locator('[data-state="capability-limit"]');
    await expect(alert).toBeVisible();
    await expect(alert).toContainText('hasta 1000 bytes');
    expect(writes(state, 'messages')).toHaveLength(0);
    // El texto sigue ahí y, acortado, sale.
    await expect(box).toHaveValue('á'.repeat(600));
    await box.fill('á'.repeat(400));
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect.poll(() => writes(state, 'messages').length).toBe(1);
    await expect(alert).toHaveCount(0);
  });

  test('un servidor sin matriz o con la matriz desconocida no rompe el compositor ni inventa capacidades', async ({ context, page }) => {
    const state = await serve(context);
    // MINE: servidor anterior, sin campo. LONG: la política no se pudo calcular.
    withCaps(state, LONG, { state: 'unknown', channel: 'whatsapp', version: null, outbound: false, review: true, window: 'unknown', reason: 'unknown_policy', formats: {} }, OPEN);
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
    await expect(details(page)).toHaveCount(0);
    await expect(page.locator('[data-state="capability-summary"]')).toHaveCount(0);
    await open(page, '#/conversaciones/' + LONG);
    await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
    await expect(details(page)).toHaveCount(0);
  });
});
