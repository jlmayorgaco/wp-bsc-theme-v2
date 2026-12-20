const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Conversaciones dentro de la aplicación de Chat BSC en wp-admin (APP02).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_APP02_SHOTS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return ${ME}; }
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
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps)], { encoding: 'utf8', env: process.env });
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

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const row = (page, name) => page.locator('.bsc-conv__row', { hasText: name });
const panelsNow = (page) => page.evaluate(() => ['.bsc-conv__list', '.bsc-conv__thread', '.bsc-conv__detail'].filter((selector) => {
  const node = document.querySelector(selector);
  return node && node.getBoundingClientRect().width > 0 && getComputedStyle(node).display !== 'none';
}));
const visiblePanels = async (page, expected) => { await expect.poll(() => panelsNow(page), { timeout: 5000 }).toEqual(expected); return expected; };
const hash = (page) => page.evaluate(() => window.location.hash);

test.describe('Conversaciones en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('lista agrupada con búsqueda y filtro por canal', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conversaciones');
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    for (const label of ['Por revisar', 'Mis chats', 'Equipo', 'Con el bot', 'Resueltas']) await expect(page.locator('.bsc-conv__group-toggle', { hasText: label })).toBeVisible();
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toContainText('1');
    await expect(page.locator('.bsc-conv__group-toggle[data-group="mine"]')).toContainText('3');
    // Resueltas empieza plegado.
    await expect(row(page, 'Isabel López')).toHaveCount(0);
    await page.locator('.bsc-conv__group-toggle[data-group="resolved"]').click();
    await expect(row(page, 'Isabel López')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toContainText('¿Me ayuda una asesora?');
    await expect(row(page, 'Sofía Ríos')).toHaveAttribute('aria-label', /Sofía Ríos, WhatsApp, Por revisar, .*Sin leer/);
    // Búsqueda sin tildes y sin mayúsculas.
    await page.getByPlaceholder('Buscar conversación').fill('SOFIA');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    // Sin coincidencias: se mantiene el término y se ofrece limpiar.
    await page.getByPlaceholder('Buscar conversación').fill('zzz');
    await expect(page.getByText('No hay coincidencias.')).toBeVisible();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('zzz');
    await shot(page, info, 'app02-1440-sin-coincidencias');
    await page.getByRole('button', { name: 'Limpiar filtros' }).click();
    await expect(page.getByPlaceholder('Buscar conversación')).toHaveValue('');
    await expect(page.getByPlaceholder('Buscar conversación')).toBeFocused();
    // Canal.
    await page.getByRole('combobox', { name: 'Canal' }).selectOption('instagram');
    await expect(page.locator('.bsc-conv__row')).toHaveCount(1);
    await expect(row(page, 'Mateo García')).toBeVisible();
    // Pocas llamadas de red al abrir: la lista y nada más (control es de la cabecera).
    expect(state.calls.filter((call) => call.endpoint === 'threads').length).toBeGreaterThanOrEqual(1);
    expect(state.calls.every((call) => call.nonce === 'fixture-nonce')).toBe(true);
  });

  test('la bandeja mantiene WordPress, abre el siguiente chat y permite ampliar el hilo', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '', { width: 1366, height: 768 });
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await expect(page.locator('#wpadminbar')).toBeVisible();
    await expect(page.locator('#wpbody-content .wrap #bsc-chat-app')).toBeVisible();
    await expect(page.locator('.bsc-conv__detail')).toBeHidden();
    await expect(page.getByRole('combobox', { name: 'Canal' }).locator('option[value="web"]')).toHaveText('Web');
    await page.getByRole('button', { name: 'Ver el siguiente chat' }).click();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Sofía Ríos');
    expect(writes(state, 'take')).toHaveLength(0);
    await row(page, 'Daniela Torres').click();
    const draft = page.getByLabel('Respuesta al cliente');
    await draft.fill('Conservar al plegar la bolsa');
    const thread = page.locator('.bsc-conv__thread');
    const width = (await thread.boundingBox()).width;
    await page.getByRole('button', { name: '← Volver al chat' }).click();
    await expect(page.locator('.bsc-conv__detail')).toBeHidden();
    expect((await thread.boundingBox()).width).toBeGreaterThan(width);
    await page.getByRole('button', { name: 'Bolsa' }).click();
    await expect(page.locator('.bsc-conv__detail')).toBeVisible();
    await expect(draft).toHaveValue('Conservar al plegar la bolsa');
    const menu = page.getByRole('button', { name: 'Acciones de la conversación' });
    await menu.click();
    await page.keyboard.press('Escape');
    await expect(menu).toBeFocused();
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.getByRole('link', { name: 'Asistente', exact: true }).click();
    await expect(page).toHaveURL(/#\/asistente\//);
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await page.goBack();
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(draft).toHaveValue('Conservar al plegar la bolsa');
  });

  test('con envío incierto cabe el editor dentro del área de wp-admin', async ({ context, page }) => {
    const state = await serve(context);
    for (const [width, height, mode] of [[1366, 768, 'supervised'], [390, 844, 'supervised'], [320, 640, 'simulation'], [390, 570, 'simulation']]) {
      state.mode = mode;
      await open(page, '#/conversaciones/' + MINE, { width, height });
      await expect(page.locator('[data-delivery="uncertain"]')).toBeVisible();
      const send = page.getByRole('button', { name: 'Enviar respuesta' });
      await expect(send).toBeInViewport({ ratio: 1 });
      const box = await send.boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.y + box.height).toBeLessThanOrEqual(height);
      const history = await page.locator('[data-history]').boundingBox();
      if (height >= 768) expect(history.height).toBeGreaterThanOrEqual(height * 0.45);
      expect(await page.evaluate(() => window.scrollY)).toBe(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }
  });

  test('bandeja vacía: solo queda el acceso a resueltas', async ({ context, page }) => {
    await serve(context, { threads: [thread(4, { id: DONE, display_name: 'Isabel López', state: 'resolved' })], messages: { [DONE]: [] } });
    await open(page);
    await expect(page.getByText('No hay conversaciones pendientes.')).toBeVisible();
    await expect(page.locator('.bsc-conv__group-toggle[data-group="resolved"]')).toBeVisible();
    await page.locator('.bsc-conv__group-toggle[data-group="resolved"]').click();
    await expect(row(page, 'Isabel López')).toBeVisible();
  });

  test('abre un hilo sin recargar, con mensajes, autor, hora y estado de entrega', async ({ context, page }, info) => {
    await serve(context);
    await open(page);
    await page.evaluate(() => { window.__marca = 'viva'; });
    await row(page, 'Daniela Torres').click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
    await expect(page.locator('.bsc-conv__message')).toHaveCount(3);
    await expect(page.locator('.bsc-conv__message--out .bsc-conv__time')).toContainText('Marcela · ');
    await expect(page.locator('.bsc-conv__message--out .bsc-conv__time')).toContainText('Por confirmar · Revisa antes de reenviar');
    await expect(page.locator('.bsc-conv__day').first()).toHaveText('Hoy');
    // Entrega incierta: aviso y ninguna reenvío automático.
    await expect(page.locator('[data-state="uncertain"]')).toContainText('no se vuelve a enviar solo');
    // Bolsa a la derecha con la compra.
    await expect(page.locator('.bsc-conv__detail')).toContainText('Centella Light Cleansing Oil');
    await expect(page.locator('.bsc-conv__detail')).toContainText('$169.800');
    // Se marca como leído lo que se ve al final.
    await expect(row(page, 'Daniela Torres')).toHaveAttribute('aria-current', 'true');
    await shot(page, info, 'app02-1440-hilo');
    // Enlace directo.
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    // Hilo inexistente.
    await open(page, '#/conversaciones/' + id(99));
    await expect(page.locator('[data-state="gone"]')).toContainText('ya no está disponible');
    await page.getByRole('button', { name: 'Volver a la lista' }).click();
    expect(await hash(page)).toBe('#/conversaciones');
  });

  test('responde con clave de idempotencia y reutiliza la clave si la respuesta se perdió', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    const box = page.getByLabel('Respuesta al cliente');
    await box.fill('Ya te confirmo el envío.');
    state.lose = 'messages';
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('No se confirmó el envío. Tu texto sigue aquí')).toBeVisible();
    await expect(box).toHaveValue('Ya te confirmo el envío.');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Ya te confirmo el envío.' })).toHaveCount(1);
    await expect(box).toHaveValue('');
    const sent = writes(state, 'messages');
    expect(sent).toHaveLength(2);
    expect(sent[0].key).toMatch(UUID);
    expect(sent[1].key).toBe(sent[0].key);
    expect(sent[1].body).toEqual(sent[0].body);
    expect(sent[0].body).toEqual({ version: 1, text: 'Ya te confirmo el envío.' });
    expect(state.effects).toBe(1);
    // Otro texto, otra clave.
    await box.fill('Segundo mensaje');
    await box.press('Control+Enter');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Segundo mensaje' })).toHaveCount(1);
    expect(writes(state, 'messages')[2].key).not.toBe(sent[0].key);
    expect(writes(state, 'messages')[2].body.version).toBeGreaterThan(1);
  });

  test('nota privada: otro fondo, otro botón, otra ruta; el borrador queda separado por modo', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    const reply = page.getByLabel('Respuesta al cliente');
    await reply.fill('borrador de respuesta');
    await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Guardar nota privada' })).toBeVisible();
    const note = page.getByLabel('Nota privada', { exact: true });
    await expect(note).toHaveValue('');
    const background = await page.locator('.bsc-conv__form').evaluate((node) => getComputedStyle(node).backgroundColor);
    expect(background).not.toBe('rgba(0, 0, 0, 0)');
    expect(background).not.toBe('rgb(255, 255, 255)');
    await note.fill('La clienta pidió envío a Cali');
    await shot(page, info, 'app02-1440-nota');
    await page.getByRole('button', { name: 'Guardar nota privada' }).click();
    await expect(note).toHaveValue('');
    expect(writes(state, 'notes')).toHaveLength(1);
    expect(writes(state, 'notes')[0].body).toMatchObject({ text: 'La clienta pidió envío a Cali' });
    // La nota no entra en el historial del cliente.
    await expect(page.locator('.bsc-conv__message', { hasText: 'Cali' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Respuesta', exact: true }).click();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('borrador de respuesta');
    // El borrador sobrevive a cambiar de chat.
    await row(page, 'Andrea Luna').click();
    await row(page, 'Daniela Torres').click();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('borrador de respuesta');
  });

  test('tomar el chat, devolver al bot, transferir y resolver', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    await row(page, 'Sofía Ríos').click();
    await expect(page.locator('.bsc-conv__reason')).toContainText('Pidió una asesora');
    await expect(page.locator('.bsc-conv__reason')).toContainText('Esperando hace 12 min');
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    expect(writes(state, 'take')).toHaveLength(1);
    expect(writes(state, 'take')[0].body).toEqual({ version: 1 });
    expect(writes(state, 'take')[0].key).toMatch(UUID);
    await expect(page.locator('.bsc-conv__group-toggle[data-group="mine"]')).toContainText('4');
    // Transferir.
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="assign"]').click();
    await page.getByLabel('Asesora responsable').selectOption('6');
    await page.getByRole('button', { name: 'Confirmar traspaso' }).click();
    await expect(page.getByText(/Atiende Camila Asesora/)).toBeVisible();
    expect(writes(state, 'assign')[0].body).toMatchObject({ assignee_id: 6 });
    // Devolver al bot desde un chat propio.
    await row(page, 'Daniela Torres').click();
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resume"]').click();
    await expect(page.getByText('¿Devolver la conversación al bot?')).toBeVisible();
    await page.getByRole('button', { name: 'Cancelar' }).click();
    await expect(page.getByText('¿Devolver la conversación al bot?')).toHaveCount(0);
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resume"]').click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toBeVisible();
    expect(writes(state, 'resume')).toHaveLength(1);
    // Resolver.
    await row(page, 'María José Gil').click();
    await page.getByRole('button', { name: 'Acciones de la conversación' }).click();
    await page.locator('[data-action="resolve"]').click();
    await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
    await expect(page.getByText('Conversación resuelta')).toBeVisible();
    expect(writes(state, 'resolve')).toHaveLength(1);
  });

  test('dos asesoras toman el hilo: gana la primera, el envío se cierra y el borrador se conserva', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + SOFIA);
    await page.getByRole('button', { name: 'Tomar chat' }).waitFor();
    state.steal(SOFIA);
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(page.locator('[data-state="taken"]')).toContainText('Atiende Camila Asesora');
    await expect(page.getByText('Otra asesora tomó este chat primero')).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__thread h2')).toBeVisible();
    await shot(page, info, 'app02-1440-dos-asesoras');
    // Con el envío cerrado, otra asesora puede ser ajena sin que esto cambie el historial.
    await expect(page.locator('.bsc-conv__message')).toHaveCount(3);
  });

  test('fuera de ventana: bloquea el texto libre, explica el motivo y deja la nota privada', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/conversaciones/' + CLOSED);
    await expect(page.locator('[data-state="window-closed"]')).toContainText('La ventana de respuesta de 24 horas está cerrada');
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await shot(page, info, 'app02-1440-fuera-de-ventana');
    await page.getByRole('button', { name: 'Dejar una nota privada' }).click();
    await expect(page.getByLabel('Nota privada', { exact: true })).toBeVisible();
  });

  test('sin red: avisa, conserva el borrador y reintenta sin duplicar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await page.getByLabel('Respuesta al cliente').fill('Mensaje con la red caída');
    state.down = true;
    await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => false }); window.dispatchEvent(new Event('offline')); });
    await expect(page.locator('[data-banner="offline"]')).toBeVisible();
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('Sin conexión. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.')).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('Mensaje con la red caída');
    await shot(page, info, 'app02-1440-sin-red');
    state.down = false;
    await page.evaluate(() => { Object.defineProperty(window.navigator, 'onLine', { configurable: true, get: () => true }); window.dispatchEvent(new Event('online')); });
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Mensaje con la red caída' })).toHaveCount(1);
    expect(state.effects).toBe(1);
  });

  test('tiempo real: mensaje nuevo y cambio de asignación en 3 s o menos, sin recargar y sin mover la lectura', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + LONG);
    await page.evaluate(() => { window.__marca = 'viva'; });
    await expect(page.locator('.bsc-conv__message')).toHaveCount(50);
    // La persona lee más arriba.
    const history = page.locator('[data-history]');
    await history.evaluate((node) => { node.scrollTop = 40; });
    const before = await history.evaluate((node) => node.scrollTop);
    state.say(LONG, 'customer', 'Mensaje nuevo en vivo');
    const started = Date.now();
    await expect(page.getByRole('button', { name: /Saltar al último/ })).toBeVisible({ timeout: 3000 });
    expect(Date.now() - started).toBeLessThanOrEqual(3200);
    expect(await history.evaluate((node) => node.scrollTop)).toBe(before);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await shot(page, info, 'app02-1440-mensaje-nuevo');
    await page.getByRole('button', { name: /Saltar al último/ }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Mensaje nuevo en vivo' })).toBeInViewport();
    await expect(page.getByRole('button', { name: /Saltar al último/ })).toHaveCount(0);
    // Pegada al final, la vista sigue el último mensaje.
    state.say(LONG, 'customer', 'Otro más');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Otro más' })).toBeInViewport({ timeout: 3500 });
    // Cambio de asignación en la lista.
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toContainText('1');
    state.steal(SOFIA);
    await expect(page.locator('.bsc-conv__group-toggle[data-group="waiting"]')).toHaveCount(0, { timeout: 3500 });
    await expect(page.locator('.bsc-conv__group-toggle[data-group="team"]')).toContainText('2');
    // Hilo abierto cuya asignación cambia: se anuncia y se cierra el envío.
    state.steal(LONG);
    await expect(page.locator('[data-state="taken"]')).toBeVisible({ timeout: 3500 });
    await expect(page.locator('[data-conv-status]')).toContainText('La conversación cambió');
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
  });

  test('cambio de precio y falta de stock en la bolsa: marca la línea y pide confirmar el total', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('.bsc-conv__detail')).toContainText('$169.800');
    await expect(page.locator('[data-state="price-changed"]')).toHaveCount(0);
    const cart = state.carts[MINE];
    cart.lines[0].product.unit_cents = 10990000;
    cart.lines[0].total_cents = 10990000;
    cart.lines[1].product.available = false;
    cart.subtotal_cents = 17980000;
    cart.version = 2;
    state.say(MINE, 'customer', '¿Sigue el mismo precio?');
    await expect(page.locator('[data-state="price-changed"]')).toBeVisible({ timeout: 4000 });
    await expect(page.locator('[data-line="11:"]')).toContainText('Cambió el precio');
    await expect(page.locator('[data-line="11:"]')).toContainText('antes $99.900');
    await expect(page.locator('[data-line="12:"]')).toContainText('Sin stock');
    await shot(page, info, 'app02-1440-cambio-de-precio');
    await page.getByRole('button', { name: 'Confirmar nuevo total' }).click();
    await expect(page.locator('[data-state="price-changed"]')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__detail')).toContainText('$179.800');
  });

  test('un 403 al leer la bolsa es de ese chat: no retira el permiso de toda la vista', async ({ context, page }) => {
    const state = await serve(context, { status: { ['threads/' + MINE + '/cart']: 403 } });
    state.threads.find((item) => item.id === SOFIA).reason = 'action_or_classification_unavailable';
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('[data-state="cart-forbidden"]')).toContainText('No puedes ver la bolsa de este chat');
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    // Un código del servidor no se muestra tal cual.
    await row(page, 'Sofía Ríos').click();
    await expect(page.locator('.bsc-conv__reason')).toContainText('Necesita atención de una asesora');
    await expect(page.locator('.bsc-conv__reason')).not.toContainText('action_or_classification_unavailable');
  });

  test('Atrás y Adelante recorren lista → chat → bolsa sin recargar', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones', { width: 390, height: 844 });
    await page.evaluate(() => { window.__marca = 'viva'; });
    await visiblePanels(page, ['.bsc-conv__list']);
    await row(page, 'Daniela Torres').click();
    await visiblePanels(page, ['.bsc-conv__thread']);
    await page.getByRole('button', { name: 'Bolsa' }).click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE + '/carrito');
    await visiblePanels(page, ['.bsc-conv__detail']);
    // Atrás del navegador y Atrás de la aplicación suben un nivel.
    await page.goBack();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    await visiblePanels(page, ['.bsc-conv__thread']);
    await page.goForward();
    await visiblePanels(page, ['.bsc-conv__detail']);
    await page.getByRole('button', { name: '← Volver al chat' }).click();
    expect(await hash(page)).toBe('#/conversaciones/' + MINE);
    await page.getByRole('button', { name: '← Volver', exact: true }).click();
    expect(await hash(page)).toBe('#/conversaciones');
    await visiblePanels(page, ['.bsc-conv__list']);
    await expect(row(page, 'Daniela Torres')).toBeFocused();
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    // Abrir en otra pestaña directamente en el chat y volver con Atrás de la aplicación (sin historial previo).
    await open(page, '#/conversaciones/' + MINE, { width: 390, height: 844 });
    await page.getByRole('button', { name: '← Volver', exact: true }).click();
    expect(await hash(page)).toBe('#/conversaciones');
  });

  test('distribución según el ancho del contenedor, con el lateral expandido y plegado', async ({ context, page }, info) => {
    const state = await serve(context);
    const cases = [
      [1440, false, 3], [1440, true, 3], [1120, false, 2], [1120, true, 2], [1400, false, 3], [1100, false, 2], [760, false, 1], [390, false, 1],
    ];
    for (const [width, folded, panels] of cases) {
      state.folded = folded;
      await open(page, '#/conversaciones/' + MINE, { width, height: width < 800 ? 844 : 900 });
      await expect(page.locator('.bsc-conv__message').first()).toBeVisible();
      const seen = await panelsNow(page);
      expect(seen.length, `${width}px${folded ? ' plegado' : ''}: ${seen.join(', ')}`).toBe(panels);
      const over = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
      expect(over[0], `desborda a ${width}px`).toBeLessThanOrEqual(over[1]);
      if (!folded) await shot(page, info, `app02-${width}-hilo`);
      else await shot(page, info, `app02-${width}-hilo-plegado`);
    }
    // Capturas de la lista y de la bolsa en móvil.
    await open(page, '#/conversaciones', { width: 390, height: 844 });
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    await shot(page, info, 'app02-390-lista');
    await open(page, '#/conversaciones/' + MINE + '/carrito', { width: 390, height: 844 });
    await expect(page.locator('.bsc-conv__detail')).toContainText('Centella');
    await shot(page, info, 'app02-390-carrito');
    await open(page, '#/conversaciones/' + MINE + '/carrito', { width: 760, height: 900 });
    await shot(page, info, 'app02-760-carrito');
  });

  test('el foco del h1 al navegar con ratón no dibuja recuadro (con teclado sí) y la lista no roba el foco entre chats', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/inicio', undefined, '#bsc-chat-app h1');
    await page.getByRole('link', { name: 'Conversaciones', exact: true }).first().click();
    const h1 = page.getByRole('heading', { level: 1 });
    await expect(h1).toHaveText('Conversaciones');
    await expect(h1).toBeFocused();
    const style = await h1.evaluate((node) => { const s = getComputedStyle(node); return { width: s.outlineWidth, style: s.outlineStyle, shadow: s.boxShadow }; });
    // UX01: el foco que se mueve solo no dibuja recuadro; el lector de pantalla lo sigue recibiendo.
    expect(style.style).toBe('none');
    expect(style.shadow).toBe('none');
    // Con teclado (Enter sobre el enlace) el foco visible se conserva.
    await page.getByRole('link', { name: 'Inicio', exact: true }).first().focus();
    await page.keyboard.press('Enter');
    await expect(h1).toHaveText('Centro de control');
    await expect(h1).toBeFocused();
    expect(await h1.evaluate((node) => getComputedStyle(node).outlineStyle)).toBe('solid');
    await page.getByRole('link', { name: 'Conversaciones', exact: true }).first().click();
    await expect(h1).toHaveText('Conversaciones');
    await row(page, 'Daniela Torres').click();
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
    await row(page, 'Camila Vélez').click();
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
  });

  test('permisos: sin responder no hay editor; sin vender no hay bolsa; sin notas no hay nota', async ({ context, page }) => {
    const state = await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.locator('[data-state="taken"]')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__detail')).toContainText('Sin acceso al detalle de venta');
    expect(state.calls.filter((call) => call.endpoint.endsWith('/cart'))).toHaveLength(0);
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(page.getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
    state.caps = ['bsc_chat_read', 'bsc_chat_reply'];
    await open(page, '#/conversaciones/' + MINE);
    await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Nota privada' })).toHaveCount(0);
    await expect(page.locator('[data-action="assign"]')).toHaveCount(0);
    // Un permiso retirado a mitad de camino cierra la vista con el motivo.
    state.caps = ['bsc_chat_read'];
    await page.getByLabel('Respuesta al cliente').fill('texto');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('Tu permiso de Chat BSC fue retirado.')).toBeVisible();
  });

  test('sesión vencida y fallo del servidor en la lista', async ({ context, page }) => {
    const state = await serve(context, { status: { threads: 500 } });
    await open(page);
    await expect(page.getByText('No se pudieron cargar las conversaciones.')).toBeVisible();
    state.status = {};
    await page.getByRole('button', { name: 'Reintentar' }).click();
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    state.status = { threads: 401 };
    await row(page, 'Daniela Torres').click();
    await page.getByLabel('Respuesta al cliente').fill('texto');
    await expect(page.getByText('Sesión vencida')).toBeVisible({ timeout: 4000 });
    await expect(page.getByLabel('Respuesta al cliente')).toHaveValue('texto');
  });

  test('modo simulado: «Abrir demostración» abre datos ficticios y nada sale de la página', async ({ context, page }, info) => {
    const state = await serve(context, { mode: 'simulation' });
    await open(page);
    await expect(page.locator('[data-demo-bar]')).toContainText('Modo simulado · Sin conexión a canales externos');
    const before = state.calls.length;
    await page.getByRole('button', { name: 'Abrir demostración' }).click();
    await expect(page.locator('[data-demo-bar]')).toContainText('Simulación · Los mensajes no se envían');
    await expect(row(page, 'Sofía Ríos')).toBeVisible();
    await expect(row(page, 'Sofía Ríos')).toContainText('¿Me ayuda una asesora?');
    await row(page, 'Sofía Ríos').click();
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await page.getByLabel('Respuesta al cliente').fill('Hola desde la demostración');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv__message', { hasText: 'Hola desde la demostración' })).toHaveCount(1);
    await shot(page, info, 'app02-1440-demostracion');
    // Ninguna escritura llegó al servidor.
    expect(state.calls.slice(before).filter((call) => call.method !== 'GET' || call.endpoint.startsWith('threads/' + 'demo'))).toHaveLength(0);
    expect(state.calls.filter((call) => call.method === 'POST')).toHaveLength(0);
  });
});
