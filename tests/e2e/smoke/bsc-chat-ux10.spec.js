const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX10: atajos, filtro personal y siguiente pendiente de Conversaciones. Reutiliza la carcasa de MSG01/UX12 (WordPress mínimo,
// servidor REST doble en memoria, datos sintéticos). BSC_UX10_BUNDLE y BSC_UX10_CSS apuntan a una compilación aparte;
// sin ellas se usan los de assets/. Cero solicitudes a proveedores reales: lo que no sea ORIGIN se registra y se exige vacío.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX10_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_UX10_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX10_BUNDLE || '';
const cssFile = process.env.BSC_UX10_CSS || '';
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
    if (cssFile && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssFile), contentType: 'text/css' });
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


// ---- UX10 ----
const MINE_KEY = 'bsc-chat:filter:' + ME;
const WAIT2 = id(9);
const searchBox = (page) => page.getByPlaceholder('Buscar conversación');
const rowsList = (page) => page.locator('.bsc-conv__list .bsc-conv__row');
const title = (page) => page.locator('.bsc-conv__thread h2').first();
const stored = (page) => page.evaluate((key) => window.localStorage.getItem(key), MINE_KEY);
const isolated = (page) => {
  const external = [];
  page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) external.push(u); });
  return external;
};
// Orden visible de la semilla (7 filas; «Resueltas» está plegada): Sofía, Daniela, María José, Andrea, Valentina, Mateo, Camila.
const ORDER = ['Sofía Ríos', 'Daniela Torres', 'María José Gil', 'Andrea Luna', 'Valentina Parra', 'Mateo García', 'Camila Vélez'];
const opened = async (page, name) => { await expect(title(page)).toHaveText(name); await expect(title(page)).toBeFocused(); };

test.beforeEach(() => { asUser = ME; });

test.describe('UX10 · atajos, filtro propio y siguiente pendiente', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('el teclado recorre la cola, abre, y Esc vuelve a la misma fila', async ({ context, page }) => {
    await serve(context);
    const external = isolated(page);
    await open(page);
    await expect(rowsList(page)).toHaveCount(7);
    await row(page, ORDER[0]).focus();
    await page.keyboard.press('ArrowDown');
    await expect(row(page, ORDER[1])).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(row(page, ORDER[2])).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await expect(row(page, ORDER[1])).toBeFocused();
    await page.keyboard.press('End');
    await expect(row(page, ORDER[6])).toBeFocused();
    await page.keyboard.press('ArrowDown'); // en el extremo no sale ni da la vuelta
    await expect(row(page, ORDER[6])).toBeFocused();
    await page.keyboard.press('Home');
    await expect(row(page, ORDER[0])).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect.poll(() => hash(page)).toContain(MINE);
    await opened(page, 'Daniela Torres');

    // Alt+↓ / Alt+↑ cambian de conversación y dejan el foco en el título.
    await page.keyboard.press('Alt+ArrowDown');
    await expect.poll(() => hash(page)).toContain(LONG);
    await opened(page, 'María José Gil');
    await page.keyboard.press('Alt+ArrowUp');
    await opened(page, 'Daniela Torres');

    // Esc: a la lista, con el foco en la misma fila; sin recargar ni perder los filtros.
    await page.keyboard.press('Escape');
    await expect.poll(() => hash(page)).toBe('#/conversaciones');
    await expect(row(page, 'Daniela Torres')).toBeFocused();
    expect(external).toEqual([]);
  });

  test('escribir en un campo nunca dispara un atajo', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(title(page)).toHaveText('Daniela Torres');
    const box = page.locator('.bsc-conv__form textarea').first();
    await expect(box).toBeVisible();
    await box.click();
    await page.keyboard.type('jk n/ ?');
    await page.keyboard.press('Alt+ArrowDown');
    await page.keyboard.press('Alt+ArrowUp');
    await page.keyboard.press('Escape');
    await expect(box).toHaveValue('jk n/ ?');
    await expect(box).toBeFocused();
    expect(await hash(page)).toContain(MINE);

    // También en la búsqueda y en los selectores de la lista.
    await searchBox(page).click();
    await page.keyboard.type('dan');
    await page.keyboard.press('Alt+ArrowDown');
    await page.keyboard.press('Alt+ArrowUp');
    await expect(searchBox(page)).toHaveValue('dan');
    expect(await hash(page)).toContain(MINE);
    await page.keyboard.press('Escape'); // en un campo de búsqueda Esc solo lo vacía el navegador; no sale de la conversación
    await page.waitForTimeout(200);
    expect(await hash(page)).toContain(MINE);
    await page.getByRole('combobox', { name: 'Canal' }).focus();
    await page.keyboard.press('Escape');
    await page.keyboard.press('Alt+ArrowUp');
    expect(await hash(page)).toContain(MINE);

    // Con Ctrl, Meta o Mayús (atajos del navegador o del lector) tampoco actúa, ni con la fila en foco.
    await row(page, 'Daniela Torres').focus();
    await page.keyboard.press('Control+ArrowDown');
    await page.keyboard.press('Shift+ArrowDown');
    await expect(row(page, 'Daniela Torres')).toBeFocused();
    await page.keyboard.press('Control+Alt+ArrowDown');
    expect(await hash(page)).toContain(MINE);
  });

  test('Esc cierra primero el panel abierto y no saca de la conversación', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(title(page)).toHaveText('Daniela Torres');
    const trigger = page.getByRole('button', { name: 'Acciones de la conversación' });
    await trigger.click();
    await expect(page.locator('.bsc-conv__options')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.bsc-conv__options')).toHaveCount(0);
    await page.waitForTimeout(200);
    expect(await hash(page)).toContain(MINE);
    await trigger.click();
    await page.locator('.bsc-conv__options').getByRole('button', { name: 'Resolver' }).click();
    await expect(page.locator('.bsc-conv__panel')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('.bsc-conv__panel')).toHaveCount(0);
    await page.waitForTimeout(200);
    expect(await hash(page)).toContain(MINE);
    await expect(title(page)).toHaveText('Daniela Torres');
    // Con todo cerrado, Esc sí vuelve a la lista.
    await title(page).focus();
    await page.keyboard.press('Escape');
    await expect.poll(() => hash(page)).toBe('#/conversaciones');
  });

  test('«Siguiente pendiente» abre el siguiente chat por revisar sin tomarlo', async ({ context, page }) => {
    const state = await serve(context);
    state.threads.push(thread(9, { id: WAIT2, display_name: 'Paula Mejía', state: 'waiting', waiting_since: iso(3), unread: 1, preview: 'Necesito ayuda', last_at: iso(3) }));
    state.messages[WAIT2] = [{ id: id(7009), thread_id: WAIT2, sequence: 1, author: 'customer', kind: 'text', body: 'Necesito ayuda', delivery: 'received', at: iso(3) }];
    await open(page);
    await row(page, 'Sofía Ríos').click();
    await expect(title(page)).toHaveText('Sofía Ríos');
    await page.getByRole('button', { name: 'Siguiente pendiente' }).click();
    await expect(title(page)).toHaveText('Paula Mejía');
    await expect(title(page)).toBeFocused();
    // Es la última de la cola: no hay botón, y nada se tomó ni se envió.
    await expect(page.getByRole('button', { name: 'Siguiente pendiente' })).toHaveCount(0);
    expect(writes(state, 'take')).toHaveLength(0);
    expect(writes(state, 'messages')).toHaveLength(0);
    expect(state.threads.find((item) => item.id === WAIT2).state).toBe('waiting');
  });

  test('«Siguiente pendiente» sale de la lista que se ve: con un filtro activo nunca abre un chat oculto', async ({ context, page }) => {
    const state = await serve(context);
    // Una segunda por revisar, en Instagram: queda fuera de cualquier filtro de WhatsApp o de búsqueda por «sofia».
    state.threads.push(thread(9, { id: WAIT2, display_name: 'Paula Mejía', channel: 'instagram', state: 'waiting', waiting_since: iso(3), unread: 1, preview: 'Necesito ayuda', last_at: iso(3) }));
    state.messages[WAIT2] = [{ id: id(7009), thread_id: WAIT2, sequence: 1, author: 'customer', kind: 'text', body: 'Necesito ayuda', delivery: 'received', at: iso(3) }];
    await open(page);
    // Sin filtro, el botón existe y llevaría a Paula.
    await row(page, 'Sofía Ríos').click();
    await expect(page.getByRole('button', { name: 'Siguiente pendiente' })).toBeVisible();
    // Con canal WhatsApp, Paula no se ve: no hay a dónde ir.
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('whatsapp');
    await expect(row(page, 'Paula Mejía')).toHaveCount(0);
    await expect(title(page)).toHaveText('Sofía Ríos');
    await expect(page.getByRole('button', { name: 'Siguiente pendiente' })).toHaveCount(0);
    // Igual con una búsqueda por nombre.
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('');
    await searchBox(page).fill('sofia');
    await expect(rowsList(page)).toHaveCount(1);
    await expect(page.getByRole('button', { name: 'Siguiente pendiente' })).toHaveCount(0);
    // Con un filtro que sí la incluye, el botón vuelve y abre solo lo visible.
    await searchBox(page).fill('');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('instagram');
    await expect(row(page, 'Paula Mejía')).toBeVisible();
    await page.getByRole('button', { name: 'Siguiente pendiente' }).click();
    await expect(title(page)).toHaveText('Paula Mejía');
    expect(writes(state, 'take')).toHaveLength(0);
  });

  test('la vista previa no muestra notas ni chats de otro equipo', async ({ context, page }) => {
    const state = await serve(context);
    state.threads.find((item) => item.id === BOT).preview = 'Nota interna: clienta sensible';
    state.threads.find((item) => item.id === BOT).preview_type = 'note';
    state.threads.find((item) => item.id === IG).preview = 'Privado del equipo';
    state.threads.find((item) => item.id === IG).preview_visibility = 'private';
    // Sin permiso de asignar no se ve el trabajo de otra asesora.
    state.caps = ALL.filter((cap) => cap !== 'bsc_chat_assign');
    await open(page);
    await expect(row(page, 'Camila Vélez')).toBeVisible();
    await expect(page.locator('.bsc-conv__list')).not.toContainText('Nota interna');
    await expect(page.locator('.bsc-conv__list')).not.toContainText('Privado del equipo');
    await expect(row(page, 'Valentina Parra')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__list')).not.toContainText('Quedo pendiente');
    // Tampoco por teclado: la fila ajena no está en el recorrido.
    await row(page, 'Sofía Ríos').focus();
    await page.keyboard.press('Alt+ArrowDown');
    await expect.poll(() => hash(page)).toContain(SOFIA);
    for (let i = 0; i < 8; i++) await page.keyboard.press('Alt+ArrowDown');
    expect(await hash(page)).not.toContain(OTHER);
  });

  test('el filtro propio guarda solo canal y estado, se reutiliza, se olvida y se borra al perder el permiso', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    await expect(page.locator('[data-mine]')).toHaveCount(0);
    await searchBox(page).fill('mateo');
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('instagram');
    await page.getByLabel('Estado').selectOption('bot');
    await page.getByRole('button', { name: 'Guardar como mi filtro' }).click();
    expect(JSON.parse(await stored(page))).toEqual({ v: 1, channel: 'instagram', state: 'bot' });
    expect(await stored(page)).not.toMatch(/mateo/i);

    // Recargar: la sesión en memoria se pierde, el filtro propio no se aplica solo y se ofrece.
    await open(page);
    await expect(searchBox(page)).toHaveValue('');
    await expect(rowsList(page)).toHaveCount(7);
    await page.getByRole('button', { name: /Usar mi filtro/ }).click();
    await expect(page.getByRole('combobox', { name: 'Canal' })).toHaveValue('instagram');
    await expect(page.getByLabel('Estado')).toHaveValue('bot');
    await expect(rowsList(page)).toHaveCount(1);
    await expect(row(page, 'Mateo García')).toBeVisible();
    await expect(page.getByRole('button', { name: /Usar mi filtro/ })).toHaveCount(0);

    await page.getByRole('button', { name: 'Olvidar mi filtro' }).click();
    expect(await stored(page)).toBeNull();
    await expect(page.locator('[data-mine-forget]')).toHaveCount(0);

    // Permiso retirado (403): se purga todo, también el filtro guardado.
    await page.getByRole('button', { name: 'Guardar como mi filtro' }).click();
    expect(await stored(page)).not.toBeNull();
    state.status = { threads: 403 };
    await expect(page.locator('[data-state="forbidden"], .bsc-app__notice--forbidden').first()).toBeVisible({ timeout: 8000 });
    expect(await stored(page)).toBeNull();
  });

  const BAD = [
    ['no es JSON', 'esto no es json'],
    ['canal desconocido', JSON.stringify({ v: 1, channel: '<img src=x>', state: 'bot' })],
    ['estado desconocido', JSON.stringify({ v: 1, channel: 'web', state: 'zzz' })],
    ['trae texto buscado', JSON.stringify({ v: 1, channel: 'web', state: '', term: 'Sofía Ríos' })],
    ['versión ajena', JSON.stringify({ v: 2, channel: 'web', state: '' })],
    ['vacío', JSON.stringify({ v: 1, channel: '', state: '' })],
    ['es una lista', '["web","bot"]'],
  ];
  for (const [name, value] of BAD) {
    test('filtro corrupto (' + name + ') se descarta y la lista sigue completa', async ({ context, page }) => {
      await serve(context);
      await page.addInitScript(([key, raw]) => { try { window.localStorage.setItem(key, raw); } catch (error) { /* about:blank */ } }, [MINE_KEY, value]);
      await open(page);
      await expect(rowsList(page)).toHaveCount(7);
      await expect(page.locator('[data-mine]')).toHaveCount(0);
      await expect(page.getByRole('combobox', { name: 'Canal' })).toHaveValue('');
      expect(await stored(page)).toBeNull();
    });
  }

  test('cerrar la sesión desde la barra de WordPress borra el filtro propio', async ({ context, page }) => {
    await serve(context);
    await open(page);
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('web');
    await page.getByRole('button', { name: 'Guardar como mi filtro' }).click();
    expect(await stored(page)).not.toBeNull();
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
    expect(await stored(page)).toBeNull();
  });

  test('purgeSession borra el filtro propio de la sesión de la tienda (cierre, otra persona, otra pestaña), no el de la demostración', async () => {
    // store.js importa ../assistant/stepDrafts.js (UX09): se copian los dos a un temporal ESM con la misma estructura.
    const root = path.join(require('node:os').tmpdir(), 'bsc-ux10-store-' + process.pid);
    for (const dir of ['conversations', 'assistant']) fs.mkdirSync(path.join(root, dir), { recursive: true });
    fs.writeFileSync(path.join(root, 'package.json'), '{"type":"module"}');
    fs.copyFileSync(path.join(plugin, 'app/src/sections/assistant/stepDrafts.js'), path.join(root, 'assistant/stepDrafts.js'));
    const copy = path.join(root, 'conversations/store.js');
    fs.copyFileSync(path.join(plugin, 'app/src/sections/conversations/store.js'), copy);
    const store = await new Function('url', 'return import(url)')(require('node:url').pathToFileURL(copy).href);
    const data = new Map();
    globalThis.window = { localStorage: { getItem: (k) => (data.has(k) ? data.get(k) : null), setItem: (k, v) => data.set(k, String(v)), removeItem: (k) => data.delete(k) } };
    try {
      expect(store.writeMine(7, { term: 'Sofía', channel: 'web', state: 'bot' })).toEqual({ channel: 'web', state: 'bot' });
      expect(JSON.parse(data.get('bsc-chat:filter:7'))).toEqual({ v: 1, channel: 'web', state: 'bot' });
      expect(store.readMine(8)).toBeNull();
      store.purgeSession(store.createSession(7, true)); // demostración: no es la persona
      expect(store.readMine(7)).toEqual({ channel: 'web', state: 'bot' });
      store.purgeSession(store.createSession(0)); // sin identidad válida
      expect(store.readMine(7)).not.toBeNull();
      store.purgeSession(store.createSession(7));
      expect(data.has('bsc-chat:filter:7')).toBe(false);
      // Corrupto: se descarta al leer.
      data.set('bsc-chat:filter:7', '{"v":1,"channel":"web","state":"x"}');
      expect(store.readMine(7)).toBeNull();
      expect(data.has('bsc-chat:filter:7')).toBe(false);
      expect(store.cleanFilters({ term: 5, channel: 'zzz', state: 'bot' })).toEqual({ term: '', channel: '', state: 'bot' });
    } finally {
      delete globalThis.window;
      fs.rmSync(root, { recursive: true, force: true });
    }
  });

  test('en la demostración no se lee ni se guarda el filtro propio y el real queda intacto', async ({ context, page }) => {
    const state = await serve(context, { mode: 'simulation' });
    const keys = () => page.evaluate(() => Object.keys(window.localStorage).filter((key) => key.startsWith('bsc-chat:filter:')).sort());
    await open(page);
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('web');
    await page.getByRole('button', { name: 'Guardar como mi filtro' }).click();
    const real = await stored(page);
    expect(JSON.parse(real)).toEqual({ v: 1, channel: 'web', state: '' });
    const before = await keys();

    await open(page);
    await page.locator('[data-demo-start]').click();
    await expect(page.locator('[data-demo-bar]')).toContainText('Simulación');
    // No se lee: no se ofrece el filtro real ni «Olvidar».
    await expect(page.locator('[data-mine-use], [data-mine-forget]')).toHaveCount(0);
    // No se guarda: el botón está desactivado y dice por qué.
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('whatsapp');
    await page.getByLabel('Estado').selectOption('human');
    const save = page.getByRole('button', { name: 'Guardar como mi filtro' });
    await expect(save).toBeDisabled();
    await expect(page.locator('[data-mine-off]')).toContainText('En la demostración no se guarda');
    await save.click({ force: true }).catch(() => {});
    expect(await keys()).toEqual(before);
    expect(await stored(page)).toBe(real);

    // Salir (la demostración local vive en la vista): nada nuevo en disco y el filtro real sigue ahí.
    await open(page);
    expect(await keys()).toEqual(before);
    expect(await stored(page)).toBe(real);
    await expect(page.getByRole('button', { name: /Usar mi filtro \(Web\)/ })).toBeVisible();
  });

  test('otra persona no recibe el filtro guardado de la anterior', async ({ context, page }) => {
    await serve(context);
    await page.addInitScript(([key, raw]) => { try { if (!window.localStorage.getItem(key)) window.localStorage.setItem(key, raw); } catch (error) { /* about:blank */ } }, [MINE_KEY, JSON.stringify({ v: 1, channel: 'web', state: '' })]);
    asUser = 9;
    await open(page);
    await expect(page.locator('[data-mine]')).toHaveCount(0);
    expect(await stored(page)).not.toBeNull(); // sigue ahí, para su dueña
  });

  for (const [width, height] of [[1366, 768], [390, 844]]) {
    test('teclado, atajos documentados y recuperación con ' + width + ' × ' + height, async ({ context, page }) => {
      const state = await serve(context);
      state.threads.push(thread(9, { id: WAIT2, display_name: 'Paula Mejía', state: 'waiting', waiting_since: iso(3), preview: 'Necesito ayuda', last_at: iso(3) }));
      state.messages[WAIT2] = [{ id: id(7009), thread_id: WAIT2, sequence: 1, author: 'customer', kind: 'text', body: 'Necesito ayuda', delivery: 'received', at: iso(3) }];
      const external = isolated(page);
      await open(page, '#/conversaciones', { width, height });
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (width > 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();

      // Filtro propio: los botones se ven y pasan de línea si no caben.
      await page.getByRole('combobox', { name: 'Canal' }).selectOption('whatsapp');
      await page.getByLabel('Estado').selectOption('human');
      await page.getByRole('button', { name: 'Guardar como mi filtro' }).click();
      await page.getByRole('combobox', { name: 'Canal' }).selectOption('');
      await page.getByLabel('Estado').selectOption('');
      await expect(page.getByRole('button', { name: /Usar mi filtro/ })).toBeVisible();
      if (process.env.BSC_UX10_SHOTS) await page.screenshot({ path: path.join(process.env.BSC_UX10_SHOTS, 'filtro-' + width + '.png') });
      expect(await page.evaluate(() => { const box = document.querySelector('[data-mine]').getBoundingClientRect(); return box.right <= document.querySelector('.bsc-conv__list').getBoundingClientRect().right + 1; })).toBe(true);
      await page.getByRole('button', { name: 'Olvidar mi filtro' }).click();

      // Los atajos están documentados y se abren con teclado.
      const summary = page.locator('[data-shortcuts] summary');
      await summary.focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-shortcuts]')).toHaveAttribute('open', '');
      await expect(page.locator('[data-shortcuts]')).toContainText('ningún atajo actúa');
      if (process.env.BSC_UX10_SHOTS) await page.screenshot({ path: path.join(process.env.BSC_UX10_SHOTS, 'atajos-' + width + '.png') });
      await page.keyboard.press('Enter');

      // Un fallo al cargar el historial se recupera solo con teclado: Esc a la lista y reabrir.
      state.status = { ['threads/' + MINE + '/messages']: 500 };
      await row(page, 'Daniela Torres').focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-state="error"]')).toBeVisible();
      await expect(title(page)).toBeFocused();
      state.status = {};
      await page.keyboard.press('Escape');
      await expect(row(page, 'Daniela Torres')).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(page.locator('.bsc-conv__history .bsc-conv__message, .bsc-conv__history [data-sequence]').first()).toBeVisible();

      // El botón de siguiente pendiente (si hay cola) queda dentro de la pantalla.
      await page.keyboard.press('Escape');
      await expect.poll(() => hash(page)).toBe('#/conversaciones');
      await expect(row(page, 'Daniela Torres')).toBeFocused();
      await row(page, 'Sofía Ríos').focus();
      await page.keyboard.press('Enter');
      await expect(title(page)).toHaveText('Sofía Ríos');
      await expect(page.getByRole('button', { name: 'Siguiente pendiente' })).toBeVisible();
      if (process.env.BSC_UX10_SHOTS) await page.screenshot({ path: path.join(process.env.BSC_UX10_SHOTS, 'hilo-' + width + '.png') });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(external).toEqual([]);
    });
  }
});
