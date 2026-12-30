const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// CNX07: estados de entrega y errores que permiten actuar (bolsa, enlace de pago, pedidos e historial), sobre la misma carcasa de wp-admin y el mismo servidor doble de APP02.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = process.env.BSC_CNX07_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
// BSC_CNX07_CSS apunta a un app.css compilado aparte; sin ella se usa el de assets/css.
const cssFile = process.env.BSC_CNX07_CSS || '';
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_CNX07_SHOTS || '';
// BSC_CNX07_BUNDLE apunta a un app.js compilado aparte (por ejemplo en el scratchpad); sin ella se usa el de assets/app.
const bundle = process.env.BSC_CNX07_BUNDLE || '';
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

const CATALOG = [
  { product_id: 11, label: 'Centella Light Cleansing Oil', variant_key: '200 ml', unit_cents: 9990000, available: true },
  { product_id: 12, label: 'Centella Ampoule Foam', variant_key: '125 ml', unit_cents: 6990000, available: true },
  { product_id: 13, label: 'Super Cica Toner', variant_key: '', unit_cents: 8900000, available: true },
];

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
    [SOFIA]: { id: id(902), thread_id: SOFIA, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line(13, 'Super Cica Toner', '', 8900000, 1)], subtotal_cents: 8900000 },
    [OTHER]: { id: id(903), thread_id: OTHER, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line(13, 'Super Cica Toner', '', 8900000, 1)], subtotal_cents: 8900000 },
    [MINE]: { id: id(900), thread_id: MINE, version: 1, status: 'quoted', currency: 'COP', delivery_cost: 'checkout', lines: [line(11, 'Centella Light Cleansing Oil', '200 ml', 9990000, 1), line(12, 'Centella Ampoule Foam', '125 ml', 6990000, 1)], subtotal_cents: 16980000 },
  };
  return { threads, messages, carts };
}

// Servidor sintético con estado. Todo cuelga del contexto, así varias pestañas comparten servidor.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], keys: new Map(), catalog: CATALOG, orders: {}, ownerOnly: false, down: false, lose: null, mode: 'supervised', folded: false, delay: 0, ...over };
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
  // BOL01: el hilo deja de ser visible para esta persona (reasignado): la lista lo omite y sus lecturas responden 404.
  // El canal acusa el último enlace enviado: el estado de entrega cambia y la versión avanza para que la vista relea.
  state.ack = (threadId, delivery) => { const list = state.messages[threadId].filter((message) => message.kind === 'link'); list[list.length - 1].delivery = delivery; find(threadId).version += 1; find(threadId).last_at = new Date().toISOString(); };
  state.hide = (threadId) => { state.threads = state.threads.filter((item) => item.id !== threadId); };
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
    const json = (status, data) => route.fulfill({ status, json: data });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (state.status && state.status[endpoint] && (state.status[endpoint].method || req.method()) === req.method()) return route.fulfill({ status: state.status[endpoint].code || state.status[endpoint], json: state.status[endpoint].body || {}, headers: state.status[endpoint].headers || {} });
    if (endpoint === 'agents') return allowed('bsc_chat_assign') ? json(200, { items: [{ user_id: ME, display_name: 'Marcela (yo)' }, { user_id: 6, display_name: 'Camila Asesora' }] }) : json(403, {});
    if (endpoint === 'threads' && req.method() === 'GET') {
      if (!allowed('bsc_chat_read')) return json(403, {});
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      const page = state.threads.slice(start, start + limit);
      return json(200, { items: page.map((item) => ({ ...item })), ...(start + limit < state.threads.length ? { next_cursor: String(start + limit) } : {}) });
    }
    if (endpoint === 'products') {
      if (!allowed('bsc_chat_sell')) return json(403, {});
      const term = (url.searchParams.get('query') || '').toLowerCase();
      return json(200, { items: state.catalog.filter((offer) => offer.label.toLowerCase().includes(term)) });
    }
    const match = endpoint.match(/^threads\/([^/]+)(?:\/([\w/]+))?$/);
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
    const mine = item.state === 'human' && item.owner_id === ME;
    if (req.method() === 'GET' && action === 'cart') {
      if (!allowed('bsc_chat_sell') || (state.ownerOnly && !mine)) return json(403, {});
      // SEC01: un hilo propio sin bolsa responde 200 vacía con versión 0; el 404 queda para lo inaccesible.
      return json(200, state.carts[threadId] || { id: '', thread_id: threadId, version: 0, status: 'empty', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
    }
    if (req.method() === 'GET' && action === 'orders') {
      return allowed('bsc_chat_orders') ? json(200, { items: state.orders[threadId] || [] }) : json(403, {});
    }
    if (['cart', 'cart/link', 'cart/share'].includes(action) && req.method() !== 'GET') {
      if (!allowed('bsc_chat_sell') || !mine) return json(403, {});
      if (state.cut === action) { state.cut = null; return route.abort('failed'); }
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
      const cart = state.carts[threadId];
      if (body.version !== item.version || (cart && body.cart_version !== cart.version) || (!cart && body.cart_version !== 0)) return json(409, {});
      let status = 200;
      let result;
      state.effects = state.effects || {};
      state.effects[action] = (state.effects[action] || 0) + 1;
      if (action === 'cart') {
        const lines = body.lines.map((wire) => {
          const offer = state.catalog.find((entry) => entry.product_id === wire.product_id);
          return { product: { ...offer }, quantity: wire.quantity, total_cents: offer.unit_cents * wire.quantity };
        });
        state.carts[threadId] = { ...(cart || { id: id(901), thread_id: threadId, status: 'quoted', currency: 'COP', delivery_cost: 'checkout' }), version: (cart ? cart.version : 0) + 1, lines, subtotal_cents: lines.reduce((sum, line) => sum + line.total_cents, 0) };
        result = state.carts[threadId];
      } else if (action === 'cart/link') {
        status = 201;
        state.link = { link_id: 'link-' + item.version, cart_version: cart.version, expires_at: new Date(Date.now() + 15 * 60000).toISOString(), display_host: 'bsc.local' };
        item.version += 1;
        result = state.link;
      } else {
        if (!state.link || body.link_id !== state.link.link_id) return json(409, {});
        status = 202;
        const list = state.messages[threadId];
        result = { id: id(4000 + list.length), thread_id: threadId, sequence: list.length + 1, author: 'agent', actor_name: 'Marcela', kind: 'link', body: state.link.link_id, delivery: 'pending', at: new Date().toISOString() };
        list.push(result);
        item.version += 1;
        item.last_at = result.at;
      }
      state.keys.set(call.key, { post: req.postData(), status, json: result });
      if (state.lose === action) { state.lose = null; return route.abort('failed'); }
      return json(status, result);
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

// api-fetch convierte PUT en POST con la cabecera de sustitución: así llega al servidor.
const effective = (call) => (call.method === 'POST' ? 'POST' : call.method);
const sale = (state, action) => state.calls.filter((call) => call.method === 'POST' && call.endpoint.endsWith('/' + action) && call.endpoint.startsWith('threads/'));
const saves = (state) => sale(state, 'cart').filter((call) => call.body && call.body.lines);
const problems = new WeakMap();
async function open(page, hash = '#/conversaciones', viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-conv') {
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

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const detail = (page) => page.locator('.bsc-conv__detail');
const qty = (page) => page.locator('[data-line] [data-qty]');
const more = (page, name) => page.getByRole('button', { name: 'Agregar una unidad de ' + name });


const dialog = (page) => page.locator('[data-state="link-confirm"]');
const status = (page) => detail(page).locator('[data-state="link-status"]');
const shares = (state) => sale(state, 'share');
const messageReads = (state) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE + '/messages' && call.query.get('limit') === '20');

async function prepared(page) {
  await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
  await expect(dialog(page)).toBeVisible();
}

test.describe('Estados de entrega y errores que permiten actuar (CNX07)', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('un 202 al compartir dice «En cola» hasta el acuse; entonces pasa a «Entregado»', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('a la cola');
    await expect(detail(page).locator('[data-state="cart-notice"]')).not.toContainText('a la clienta');
    await expect(status(page).locator('[data-link-delivery]')).toContainText('En cola');
    await expect(status(page).locator('[data-link-delivery]')).toHaveAttribute('data-link-delivery', 'pending');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Enlace de compra' }).locator('[data-delivery]')).toContainText('En cola');
    await expect(page.locator('.bsc-conv__message [data-state="queued"]')).toHaveCount(1);
    await shot(page, info, 'cnx07-1440-en-cola');
    // El acuse llega: se relee y cambia a Entregado.
    state.ack(MINE, 'delivered');
    state.say(MINE, 'customer', 'Gracias, ya lo vi');
    await expect(status(page).locator('[data-link-delivery]')).toHaveText('Entregado', { timeout: 6000 });
    expect(shares(state)).toHaveLength(1);
    expect(state.effects['cart/share']).toBe(1);
  });

  test('un envío fallido o por confirmar dice qué hacer y no se reenvía solo', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    state.ack(MINE, 'uncertain');
    state.say(MINE, 'customer', '¿Llegó?');
    await expect(status(page).locator('[data-state="link-uncertain"]')).toContainText('Confirma con la clienta', { timeout: 6000 });
    state.ack(MINE, 'failed');
    state.say(MINE, 'customer', '¿Hola?');
    await expect(status(page).locator('[data-state="link-failed"]')).toContainText('No se reenvía solo', { timeout: 6000 });
    await expect(status(page).locator('[data-link-delivery]')).toHaveText('Falló el envío');
    await expect(page.locator('.bsc-conv__message [data-state="failed"]')).toHaveCount(1);
    expect(shares(state)).toHaveLength(1);
  });

  test('corte DESPUÉS de aplicar: se consulta antes de repetir, no se repite el envío y se conserva la clave', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    state.lose = 'cart/share';
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se confirmó si el enlace salió');
    const firstKey = shares(state)[0].key;
    expect(firstKey).toMatch(UUID);
    const reads = messageReads(state).length;
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    // Consultó el historial antes de decidir y, al ver el enlace ya aplicado, no volvió a enviar.
    expect(messageReads(state).length).toBeGreaterThan(reads);
    expect(shares(state)).toHaveLength(1);
    expect(state.effects['cart/share']).toBe(1);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Enlace de compra' })).toHaveCount(1);
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('a la cola');
  });

  test('corte ANTES de aplicar: consulta, ve que no salió y repite con la MISMA clave una sola vez', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    state.cut = 'cart/share';
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se confirmó si el enlace salió');
    expect(state.effects && state.effects['cart/share']).toBeFalsy();
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    const calls = shares(state);
    expect(calls).toHaveLength(2);
    expect(calls[1].key).toBe(calls[0].key);
    expect(state.effects['cart/share']).toBe(1);
    // La consulta ocurrió entre los dos intentos.
    const order = state.calls.filter((call) => call === calls[0] || call === calls[1] || (call.method === 'GET' && call.endpoint === 'threads/' + MINE + '/messages' && call.time > calls[0].time && call.time < calls[1].time));
    expect(order.length).toBe(3);
  });

  test('si la consulta tras el corte también falla no se reenvía y se pide comprobar otra vez', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    state.lose = 'cart/share';
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se confirmó');
    state.down = true;
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se pudo comprobar');
    expect(shares(state)).toHaveLength(1);
    state.down = false;
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    expect(shares(state)).toHaveLength(1);
    expect(state.effects['cart/share']).toBe(1);
  });

  test('un enlace AJENO durante el corte no se toma por el propio: el nuestro se repite con la misma clave', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    state.cut = 'cart/share';
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se confirmó si el enlace salió');
    // Otra persona (o un reenvío) manda un enlace distinto mientras tanto.
    const list = state.messages[MINE];
    list.push({ id: id(5000), thread_id: MINE, sequence: list.length + 1, author: 'agent', actor_name: 'Camila', kind: 'link', body: 'link-ajeno', delivery: 'pending', at: new Date().toISOString() });
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    const calls = shares(state);
    expect(calls).toHaveLength(2);
    expect(calls[1].key).toBe(calls[0].key);
    expect(state.effects['cart/share']).toBe(1);
    expect(list.filter((message) => message.kind === 'link' && message.body === state.link.link_id)).toHaveLength(1);
  });

  test('503 al compartir: resultado incierto, reintento con la misma clave', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await prepared(page);
    state.status = { ['threads/' + MINE + '/cart/share']: { code: 503, method: 'POST' } };
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog(page).locator('[data-state="link-error"]')).toContainText('No se confirmó si el enlace salió');
    state.status = null;
    await dialog(page).getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(status(page)).toBeVisible();
    const calls = shares(state);
    expect(calls).toHaveLength(2);
    expect(calls[1].key).toBe(calls[0].key);
    expect(state.effects['cart/share']).toBe(1);
  });

  test('429 respeta Retry-After: acciones bloqueadas durante la espera y reintento con la misma clave', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    state.status = { ['threads/' + MINE + '/cart/link']: { code: 429, method: 'POST', headers: { 'Retry-After': '3' } } };
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    await expect(detail(page).locator('[data-state="cart-alert"]')).toContainText('demasiadas solicitudes');
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeDisabled();
    state.status = null;
    // Pasada la espera vuelve a poder actuar, con la misma clave.
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeEnabled({ timeout: 6000 });
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    await expect(dialog(page)).toBeVisible();
    const calls = sale(state, 'link');
    expect(calls).toHaveLength(2);
    expect(calls[1].key).toBe(calls[0].key);
    expect(calls[1].time - calls[0].time).toBeGreaterThanOrEqual(2500);
    expect(state.effects['cart/link']).toBe(1);
  });

  test('401 conserva lo editado y la clave; 403 borra lo local y bloquea; 409 relee y conserva', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await more(page, 'Centella Light Cleansing Oil').click();
    // 401: el borrador sigue y el mismo botón reintenta con la misma clave.
    state.status = { ['threads/' + MINE + '/cart']: { code: 401, method: 'POST' } };
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-alert"]')).toContainText('sesión caducó');
    await expect(qty(page).first()).toHaveText('2');
    state.status = null;
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('Bolsa guardada');
    expect(saves(state)).toHaveLength(2);
    expect(saves(state)[1].key).toBe(saves(state)[0].key);
    // 409: se conserva lo que se escribió y se pide guardar otra vez.
    await more(page, 'Centella Light Cleansing Oil').click();
    state.status = { ['threads/' + MINE + '/cart']: { code: 409, method: 'POST' } };
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-alert"]')).toContainText('Se conservó lo que escribiste');
    await expect(qty(page).first()).toHaveText('3');
    state.status = null;
    // 403: se borra el borrador y la bolsa queda de solo lectura.
    state.status = { ['threads/' + MINE + '/cart']: { code: 403, method: 'POST' } };
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-alert"]')).toContainText('Ya no puedes actuar');
    await expect(detail(page).locator('[data-state="locked"]')).toBeVisible();
    await expect(detail(page).getByRole('button', { name: /Guardar cambios|Preparar enlace/ })).toHaveCount(0);
    await expect(detail(page).getByText('Estimado, sin guardar.')).toHaveCount(0);
  });

  test('404 en una escritura retira el chat y vuelve a la lista', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    state.hide(MINE);
    state.status = { ['threads/' + MINE + '/cart/link']: { code: 404, method: 'POST' } };
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    await expect(page.locator('[data-id="' + MINE + '"]')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
    await expect(detail(page).locator('[data-line]')).toHaveCount(0);
  });

  test('los pedidos con error no se confunden con «sin pedidos»: avisan, conservan lo último y permiten reintentar', async ({ context, page }) => {
    const state = await serve(context, { orders: { [MINE]: [] } });
    state.status = { ['threads/' + MINE + '/orders']: { code: 503, method: 'GET' } };
    await open(page, '#/conversaciones/' + MINE);
    const box = detail(page).locator('[data-state="orders-error"]');
    await expect(box).toContainText('No se pudieron consultar los pedidos');
    await expect(box).toContainText('no significa que no haya pedido');
    await expect(detail(page).locator('[data-state="orders-empty"]')).toHaveCount(0);
    state.orders[MINE] = [{ number: '4021', payment: 'paid', state: 'processing' }];
    state.status = null;
    // Recuperación por teclado: foco en «Reintentar» y Enter.
    await box.getByRole('button', { name: 'Reintentar' }).focus();
    await page.keyboard.press('Enter');
    await expect(detail(page).locator('[data-state="orders"]')).toContainText('#4021');
    await expect(box).toHaveCount(0);
    // Un fallo posterior conserva el último pedido y avisa que no se pudo actualizar.
    state.status = { ['threads/' + MINE + '/orders']: { code: 503, method: 'GET' } };
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(detail(page).locator('[data-state="orders"]')).toContainText('#4021');
  });

  test('pedidos: 429 pide esperar sin saturar y 403 explica que ya no hay permiso', async ({ context, page }) => {
    const state = await serve(context, { orders: { [MINE]: [] } });
    state.status = { ['threads/' + MINE + '/orders']: { code: 429, method: 'GET', headers: { 'Retry-After': '60' } } };
    await open(page, '#/conversaciones/' + MINE);
    const box = detail(page).locator('[data-state="orders-error"]');
    await expect(box).toContainText('demasiadas solicitudes');
    await expect(box.getByRole('button', { name: 'Reintentar' })).toBeDisabled();
    const reads = state.calls.filter((call) => call.endpoint === 'threads/' + MINE + '/orders').length;
    expect(reads).toBe(1);
    state.status = { ['threads/' + MINE + '/orders']: { code: 403, method: 'GET' } };
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-state="orders-forbidden"]')).toContainText('Ya no tienes permiso');
    await expect(detail(page).locator('[data-state="orders-empty"], [data-state="orders"]')).toHaveCount(0);
  });

  for (const [name, size] of [['1366', { width: 1366, height: 768 }], ['390', { width: 390, height: 844 }]]) {
    test('viewport ' + name + ': navegación nativa, teclado y recuperación tras error, sin llamadas externas', async ({ context, page }, info) => {
      const state = await serve(context, { orders: { [MINE]: [] } });
      const outside = [];
      page.on('request', (request) => { if (/^https?:/.test(request.url()) && new URL(request.url()).origin !== ORIGIN) outside.push(request.url()); });
      state.status = { ['threads/' + MINE + '/orders']: { code: 503, method: 'GET' } };
      await open(page, '#/conversaciones/' + MINE + '/carrito', size);
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (size.width > 782) await expect(page.locator('#adminmenu .wp-has-current-submenu .wp-menu-name')).toBeVisible();
      const box = detail(page).locator('[data-state="orders-error"]');
      await expect(box).toBeVisible();
      await shot(page, info, 'cnx07-' + name + '-error-pedidos');
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
      const retry = box.getByRole('button', { name: 'Reintentar' });
      const rect = await retry.boundingBox();
      expect(rect.height).toBeGreaterThanOrEqual(43.5);
      state.status = null;
      state.orders[MINE] = [{ number: '4021', payment: 'pending', state: 'pending' }];
      await retry.focus();
      await expect(retry).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(detail(page).locator('[data-state="orders"]')).toContainText('#4021');
      // El enlace y su confirmación se operan con teclado hasta el estado «En cola».
      await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).focus();
      await page.keyboard.press('Enter');
      await expect(dialog(page)).toBeVisible();
      await expect(dialog(page).getByRole('heading', { name: 'Confirmar envío del enlace' })).toBeFocused();
      await dialog(page).getByRole('button', { name: 'Enviar enlace' }).focus();
      await page.keyboard.press('Enter');
      await expect(status(page).locator('[data-link-delivery]')).toContainText('En cola');
      await shot(page, info, 'cnx07-' + name + '-en-cola');
      expect(outside).toEqual([]);
    });
  }
});
