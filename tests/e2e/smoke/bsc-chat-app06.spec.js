const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Bolsa y enlace de pago dentro de Conversaciones (APP06), sobre la misma carcasa de wp-admin y el mismo servidor doble de APP02.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_APP06_SHOTS || '';
// BSC_BOL01_BUNDLE apunta a un app.js compilado aparte (por ejemplo en el scratchpad); sin ella se usa el de assets/app.
const bundle = process.env.BSC_BOL01_BUNDLE || '';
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
    if (state.status && state.status[endpoint] && (state.status[endpoint].method || req.method()) === req.method()) return json(state.status[endpoint].code || state.status[endpoint], state.status[endpoint].body || {});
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
        result = { id: id(4000 + list.length), thread_id: threadId, sequence: list.length + 1, author: 'agent', actor_name: 'Marcela', kind: 'link', body: '', delivery: 'pending', at: new Date().toISOString() };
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

test.describe('Bolsa y enlace de pago en Conversaciones', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  // Simula transporte que ya recibió la petición e ignora AbortSignal. Se libera
  // justo después de que se pinte la otra bolsa, sin depender de tiempos de red.
  async function delayNextRead(page, suffix, status, data) {
    await page.evaluate(({ suffix, status, data }) => {
      const original = window.fetch;
      window.fetch = function (input, init) {
        const url = new URL(input.url || input, location.href);
        if (url.pathname.endsWith(suffix) && (init?.method || 'GET') === 'GET') {
          window.fetch = original;
          return new Promise((resolve) => {
            window.releaseCartRead = () => resolve(new Response(JSON.stringify(data), {
              status, headers: { 'Content-Type': 'application/json' },
            }));
          });
        }
        return original.apply(this, arguments);
      };
    }, { suffix, status, data });
  }

  async function releaseRead(page) {
    await page.evaluate(async () => {
      window.releaseCartRead();
      await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
  }

  for (const status of [200, 403, 404]) {
    test('una lectura tardía ' + status + ' de otra clienta no cambia ni bloquea la venta activa', async ({ context, page }) => {
      const state = await serve(context);
      state.carts[LONG] = { ...state.carts[SOFIA], thread_id: LONG, id: id(904) };
      await open(page, '#/conversaciones/' + MINE);
      await expect(detail(page).locator('[data-line]')).toHaveCount(2);
      await delayNextRead(page, '/threads/' + MINE + '/cart', status, state.carts[MINE]);
      await detail(page).getByRole('button', { name: '← Volver al chat' }).click();
      await page.getByRole('button', { name: 'Bolsa', exact: true }).click();
      await page.waitForFunction(() => Boolean(window.releaseCartRead));
      await page.locator('[data-id="' + LONG + '"]').click();
      await expect(detail(page)).toContainText('Super Cica Toner');
      await releaseRead(page);
      expect(await detail(page).locator('[data-subtotal]').allTextContents()).toEqual(['$89.000']);
      await more(page, 'Super Cica Toner').click();
      await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
      await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('Bolsa guardada');
      expect(saves(state)).toHaveLength(1);
      expect(saves(state)[0].endpoint).toBe('threads/' + LONG + '/cart');
      expect(saves(state)[0].body.lines.map((line) => [line.product_id, line.quantity])).toEqual([[13, 2]]);
      expect(state.carts[MINE].version).toBe(1);
    });
  }

  test('la lectura más reciente del mismo hilo gana aunque la anterior termine después', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    await delayNextRead(page, '/threads/' + MINE + '/cart', 200, state.carts[MINE]);
    await detail(page).getByRole('button', { name: '← Volver al chat' }).click();
    await page.getByRole('button', { name: 'Bolsa', exact: true }).click();
    await page.waitForFunction(() => Boolean(window.releaseCartRead));
    state.carts[MINE] = { ...state.carts[SOFIA], id: state.carts[MINE].id, thread_id: MINE, version: 2 };
    state.say(MINE, 'customer', 'Actualicé la bolsa');
    await expect(detail(page)).toContainText('Super Cica Toner');
    await releaseRead(page);
    expect(await detail(page).locator('[data-subtotal]').allTextContents()).toEqual(['$89.000']);
  });

  test('si la API devuelve una bolsa de otro hilo la venta se bloquea hasta releer', async ({ context, page }) => {
    const state = await serve(context);
    state.carts[LONG] = state.carts[MINE];
    await open(page, '#/conversaciones/' + LONG);
    await expect(detail(page).getByRole('alert')).toContainText('No se pudo consultar la bolsa');
    await expect(detail(page).locator('[data-line], [data-action="prepare"]')).toHaveCount(0);
    state.carts[LONG] = { ...state.carts[SOFIA], thread_id: LONG, id: id(904) };
    await detail(page).getByRole('button', { name: 'Reintentar' }).click();
    await expect(detail(page)).toContainText('Super Cica Toner');
    expect(saves(state)).toHaveLength(0);
  });

  test('salir y volver al mismo chat invalida la escritura que aún esperaba validar la titularidad', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await more(page, 'Centella Light Cleansing Oil').click();
    await delayNextRead(page, '/threads/' + MINE, 200, state.threads.find((t) => t.id === MINE));
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await page.waitForFunction(() => Boolean(window.releaseCartRead));
    await page.locator('[data-id="' + LONG + '"]').click();
    await expect(detail(page)).toContainText('No hay productos asociados');
    await page.locator('[data-id="' + MINE + '"]').click();
    await expect(detail(page)).toContainText('Centella Light Cleansing Oil');
    await releaseRead(page);
    expect(saves(state)).toHaveLength(0);
    expect(state.carts[MINE].version).toBe(1);
  });

  test('sin tomar el chat la bolsa es de solo lectura y dice por qué', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(detail(page).locator('[data-line]')).toHaveCount(1);
    await expect(detail(page)).toContainText('Super Cica Toner');
    await expect(detail(page)).toContainText('$89.000');
    await expect(detail(page).locator('[data-state="locked"]')).toContainText('Toma el chat para editar la bolsa');
    await expect(detail(page).getByRole('button', { name: /Agregar una unidad|Guardar|Preparar enlace/ })).toHaveCount(0);
    await expect(detail(page).getByText('Envío · Por calcular')).toBeVisible();
    await shot(page, info, 'app06-1440-solo-lectura');
    // Chat de otra asesora: lectura con otro motivo.
    await open(page, '#/conversaciones/' + OTHER);
    await expect(detail(page).locator('[data-state="locked"]')).toContainText('Este chat lo atiende otra persona');
    await expect(detail(page).getByRole('button', { name: /Preparar enlace/ })).toHaveCount(0);
    expect(sale(state, 'cart')).toHaveLength(0);
    // Chat resuelto.
    state.carts[DONE] = { ...state.carts[SOFIA], thread_id: DONE };
    await open(page, '#/conversaciones/' + DONE);
    await expect(detail(page).locator('[data-state="locked"]')).toContainText('resuelto');
  });

  test('el servidor que niega la bolsa antes de tomar el chat: se ve el motivo y, al tomarlo, aparece la bolsa', async ({ context, page }) => {
    await serve(context, { ownerOnly: true });
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(detail(page).locator('[data-state="cart-forbidden"]')).toContainText('No puedes ver la bolsa de este chat');
    await expect(detail(page).locator('[data-state="locked"]')).toContainText('Toma el chat');
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(detail(page).locator('[data-line]')).toHaveCount(1, { timeout: 5000 });
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeEnabled();
  });

  test('sin permiso de vender: solo lectura con el motivo y ninguna llamada de venta', async ({ context, page }) => {
    const state = await serve(context, { caps: ['bsc_chat_read', 'bsc_chat_reply'] });
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page)).toContainText('Sin acceso al detalle de venta');
    await expect(detail(page).locator('[data-state="locked"]')).toContainText('no tiene permiso de vender');
    expect(state.calls.filter((call) => /cart|products|orders/.test(call.endpoint))).toHaveLength(0);
  });

  test('toma el chat, edita, guarda, prepara y envía: cada paso una sola vez aunque haya doble clic', async ({ context, page }, info) => {
    const state = await serve(context, { orders: { [MINE]: [{ number: '4021', payment: 'pending', state: 'pending' }] } });
    state.carts[MINE].lines.forEach((line) => { line.product.sku = ''; });
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    await expect(detail(page).locator('[data-state="locked"]')).toHaveCount(0);
    await expect(detail(page)).toContainText('$169.800');
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeEnabled();
    await shot(page, info, 'app06-1440-bolsa-editable');
    // Edita: suma una unidad (sin guardar no se puede preparar).
    await more(page, 'Centella Light Cleansing Oil').click();
    await expect(page.locator('[data-subtotal]')).toHaveText('$269.700');
    await expect(detail(page)).toContainText('Estimado, sin guardar');
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeDisabled();
    await expect(detail(page).locator('[data-state="prepare-hint"]')).toContainText('Guarda los cambios');
    await shot(page, info, 'app06-1440-sin-guardar');
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).dblclick();
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('Bolsa guardada');
    expect(saves(state)).toHaveLength(1);
    expect(saves(state)[0].body.lines).toEqual([{ product_id: 11, quantity: 2, variant_key: '200 ml' }, { product_id: 12, quantity: 1, variant_key: '125 ml' }]);
    expect(JSON.stringify(saves(state)[0].body)).not.toMatch(/cents|unit/);
    expect(saves(state)[0].key).toMatch(UUID);
    await expect(page.locator('[data-subtotal]')).toHaveText('$269.700');
    // Prepara: confirmación con destinataria, canal, resumen y caducidad.
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).dblclick();
    const dialog = page.locator('[data-state="link-confirm"]');
    await expect(dialog).toBeVisible();
    expect(sale(state, 'link')).toHaveLength(1);
    expect(sale(state, 'share')).toHaveLength(0);
    await expect(dialog).toContainText('Daniela Torres');
    await expect(dialog).toContainText('WhatsApp');
    await expect(dialog).toContainText('2 × Centella Light Cleansing Oil');
    await expect(dialog).toContainText('$269.700');
    await expect(dialog.locator('[data-link-expiry]')).not.toHaveText('');
    await expect(dialog).toContainText('Sin cambios de precio');
    await shot(page, info, 'app06-1440-confirmar');
    // Escape cierra sin enviar y se puede reabrir.
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    expect(sale(state, 'share')).toHaveLength(0);
    await detail(page).getByRole('button', { name: 'Revisar y enviar enlace' }).click();
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Enviar enlace' }).dblclick();
    await expect(detail(page).locator('[data-state="link-status"]')).toBeVisible();
    expect(sale(state, 'share')).toHaveLength(1);
    expect(sale(state, 'link')).toHaveLength(1);
    expect(sale(state, 'share')[0].body.link_id).toBe(state.link.link_id);
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('Enlace enviado');
    await expect(detail(page).locator('[data-link-delivery]')).toContainText('Pendiente');
    await expect(page.locator('.bsc-conv__message', { hasText: 'Enlace de compra' })).toHaveCount(1);
    await expect(detail(page).locator('[data-state="orders"]')).toContainText('#4021');
    await expect(detail(page).locator('[data-state="orders"]')).toContainText('Pago pendiente');
    await shot(page, info, 'app06-1440-enlace-enviado');
    expect(state.effects['cart/share']).toBe(1);
  });

  test('catálogo: busca y agrega un producto; el cuerpo del guardado no lleva importes', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await detail(page).getByLabel('Buscar producto').fill('cica');
    await detail(page).getByRole('button', { name: 'Buscar' }).click();
    await expect(detail(page).locator('[data-offer]')).toHaveCount(1);
    await detail(page).getByRole('button', { name: 'Agregar', exact: true }).click();
    await expect(detail(page).locator('[data-line]')).toHaveCount(3);
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-notice"]')).toBeVisible();
    expect(saves(state)[0].body.lines.map((line) => line.product_id)).toEqual([11, 12, 13]);
    await detail(page).getByLabel('Buscar producto').fill('nada');
    await detail(page).getByRole('button', { name: 'Buscar' }).click();
    await expect(detail(page)).toContainText('Sin resultados');
  });

  test('BOL01: sin tomar el chat el buscador queda desactivado con su explicación y no consulta el catálogo', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(detail(page).locator('[data-line]')).toHaveCount(1);
    await expect(detail(page).getByLabel('Buscar producto')).toBeDisabled();
    await expect(detail(page).getByRole('button', { name: 'Buscar' })).toBeDisabled();
    await expect(detail(page).locator('[data-state="catalog-locked"]')).toContainText('Toma el chat para editar la bolsa');
    await expect(detail(page).getByLabel('Buscar producto')).toHaveAccessibleDescription(/desactivado/);
    expect(state.calls.filter((call) => call.endpoint === 'products')).toHaveLength(0);
    await page.getByRole('button', { name: 'Tomar chat' }).click();
    await expect(detail(page).getByLabel('Buscar producto')).toBeEnabled();
    await expect(detail(page).locator('[data-state="catalog-locked"]')).toHaveCount(0);
  });

  test('BOL01: en un chat de otra asesora el buscador también queda desactivado', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones/' + OTHER);
    await expect(detail(page).getByLabel('Buscar producto')).toBeDisabled();
    await expect(detail(page).locator('[data-state="catalog-locked"]')).toContainText('lo atiende otra persona');
  });

  const cartReads = (state, threadId) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'threads/' + threadId + '/cart');

  test('BOL01: una bolsa vacía no se relee cada 10 s; una con productos sí', async ({ context, page }) => {
    await page.clock.install();
    const state = await serve(context);
    await open(page, '#/conversaciones/' + LONG);
    await expect(detail(page)).toContainText('No hay productos asociados');
    const empty = cartReads(state, LONG).length;
    await page.clock.runFor(35000);
    expect(cartReads(state, LONG).length).toBe(empty);
    expect(state.calls.some((call) => call.endpoint === 'threads/' + LONG + '/cart' && call.status === 404)).toBe(false);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    const full = cartReads(state, MINE).length;
    await page.clock.runFor(12000);
    await expect.poll(() => cartReads(state, MINE).length).toBeGreaterThan(full);
  });

  test('BOL01: tras un 500 transitorio la bolsa conserva datos, avisa y el sondeo la actualiza', async ({ context, page }) => {
    await page.clock.install();
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    let hits = 0;
    await page.route('**/threads/' + MINE + '/cart*', (route) => {
      if (route.request().method() !== 'GET') return route.fallback();
      hits += 1;
      if (hits === 1) return route.fulfill({ status: 500, json: {} });
      return route.fallback();
    });
    state.carts[MINE] = { ...state.carts[MINE], version: 2, lines: state.carts[MINE].lines.map((line) => ({ ...line, product: { ...line.product, unit_cents: line.product.unit_cents + 100000 }, total_cents: (line.product.unit_cents + 100000) * line.quantity })), subtotal_cents: state.carts[MINE].subtotal_cents + 200000 };
    await page.clock.runFor(10500);
    await expect(detail(page).locator('[data-state="cart-stale-read"]')).toBeVisible();
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    await page.clock.runFor(10500);
    await expect(detail(page).locator('[data-state="cart-stale-read"]')).toHaveCount(0);
    expect(hits).toBeGreaterThanOrEqual(2);
    await expect(detail(page).locator('[data-subtotal]')).toHaveText('$171.800');
  });

  test('BOL01: con el panel de la bolsa oculto o sin acceso no se relee la bolsa', async ({ context, page }) => {
    await page.clock.install();
    const state = await serve(context, { ownerOnly: true });
    await open(page, '#/conversaciones/' + SOFIA);
    await expect(detail(page).locator('[data-state="cart-forbidden"]')).toBeVisible();
    const before = cartReads(state, SOFIA).length;
    await page.clock.runFor(35000);
    expect(cartReads(state, SOFIA).length).toBe(before);
  });

  // Tres lecturas de la bolsa en vuelo (A, B, A) que terminan en otro orden y con errores: la cabecera conserva lo de A.
  for (const order of [[2, 1, 0], [1, 0, 2]]) {
    test('BOL01: A → B → A con tres lecturas invertidas (' + order.join(',') + ') y un error conserva productos y subtotal de A', async ({ context, page }) => {
      const state = await serve(context);
      state.carts[LONG] = { ...state.carts[SOFIA], thread_id: LONG, id: id(904), version: 1 };
      await open(page, '#/conversaciones');
      await page.evaluate(() => {
        const original = window.fetch;
        window.held = [];
        window.fetch = function (input, init) {
          const url = new URL(input.url || input, location.href);
          if (/\/threads\/[^/]+\/cart$/.test(url.pathname) && (init?.method || 'GET') === 'GET') {
            return new Promise((resolve) => window.held.push({ path: url.pathname, resolve }));
          }
          return original.apply(this, arguments);
        };
      });
      const visits = [MINE, LONG, MINE];
      for (let n = 0; n < visits.length; n++) {
        await page.locator('[data-id="' + visits[n] + '"]').click();
        await page.waitForFunction((count) => window.held.length >= count, n + 1);
      }
      await page.waitForTimeout(150);
      const bodies = { [MINE]: state.carts[MINE], [LONG]: state.carts[LONG] };
      for (const index of order) {
        const failing = index === 0 || (order[0] === 1 && index === 1);
        await page.evaluate(({ index, failing, bodies }) => {
          const entry = window.held[index];
          const thread = entry.path.split('/')[entry.path.split('/').length - 2];
          entry.resolve(failing
            ? new Response('{}', { status: 500, headers: { 'Content-Type': 'application/json' } })
            : new Response(JSON.stringify(bodies[thread]), { status: 200, headers: { 'Content-Type': 'application/json' } }));
          return new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        }, { index, failing, bodies });
      }
      await expect(detail(page)).toContainText('Centella Light Cleansing Oil');
      await expect(detail(page)).toContainText('Centella Ampoule Foam');
      expect(await detail(page).locator('[data-subtotal]').allTextContents()).toEqual(['$169.800']);
      await expect(detail(page)).not.toContainText('Super Cica Toner');
      await expect(detail(page).locator('[data-state="error"]')).toHaveCount(0);
    });
  }

  test('BOL01: si el servidor deja de mostrar el hilo (reasignado) se retira de la lista, del historial y de la bolsa', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    await expect(page.locator('[data-id="' + MINE + '"]')).toBeVisible();
    state.hide(MINE);
    await expect(page.locator('.bsc-conv__thread [data-state="gone"]')).toContainText('ya no está disponible', { timeout: 8000 });
    await expect(page.locator('[data-id="' + MINE + '"]')).toHaveCount(0);
    await expect(page.locator('.bsc-conv__thread')).not.toContainText('Perfecto, ya pagué');
    await expect(detail(page).locator('[data-line]')).toHaveCount(0);
    await expect(detail(page)).not.toContainText('Centella');
  });

  test('SEC03/BOL01: un 422 bsc_chat_window_closed refresca el hilo, avisa que la ventana cerró y conserva el borrador', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    state.status = { ['threads/' + MINE + '/messages']: { code: 422, method: 'POST', body: { code: 'bsc_chat_window_closed', message: 'cerrada' } } };
    const box = page.getByLabel('Respuesta al cliente');
    await box.fill('Hola, ¿sigues ahí?');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.locator('.bsc-conv [role="alert"]').filter({ hasText: 'ventana de respuesta' })).toBeVisible();
    await expect(page.locator('.bsc-conv')).not.toContainText('No se confirmó el envío');
    await expect(box).toHaveValue('Hola, ¿sigues ahí?');
    expect(state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'threads/' + MINE).length).toBeGreaterThan(1);
  });

  test('BOL01: un 404 al releer el hilo abierto lo retira aunque la lista siga paginada', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    state.status = { ['threads/' + MINE + '/messages']: 404 };
    state.say(MINE, 'customer', 'Otro mensaje');
    await expect(page.locator('.bsc-conv__thread [data-state="gone"]')).toBeVisible({ timeout: 8000 });
    await expect(page.locator('.bsc-conv__thread')).not.toContainText('Perfecto, ya pagué');
  });

  test('conflicto de versión al guardar: se conserva lo editado, se avisa y el segundo intento guarda', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await more(page, 'Centella Ampoule Foam').click();
    await more(page, 'Centella Ampoule Foam').click();
    await expect(qty(page).nth(1)).toHaveText('3');
    // Otra persona cambia la bolsa y el servidor sube su versión.
    state.carts[MINE].version = 2;
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-alert"]')).toContainText('Se conservó lo que escribiste');
    await expect(qty(page).nth(1)).toHaveText('3');
    expect(state.effects ? state.effects.cart || 0 : 0).toBe(0); // el rechazo no tuvo efecto
    expect(saves(state)).toHaveLength(1);
    expect(state.carts[MINE].lines[1].quantity).toBe(1);
    await detail(page).getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(detail(page).locator('[data-state="cart-notice"]')).toContainText('Bolsa guardada');
    expect(state.carts[MINE].lines[1].quantity).toBe(3);
    expect(state.carts[MINE].version).toBe(3);
  });

  test('un cambio de precio bloquea preparar el enlace hasta confirmar el nuevo total', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    const cart = state.carts[MINE];
    cart.lines[0].product.unit_cents = 10990000;
    cart.lines[0].total_cents = 10990000;
    cart.subtotal_cents = 17980000;
    cart.version = 2;
    state.say(MINE, 'customer', '¿Sigue el precio?');
    await expect(detail(page).locator('[data-state="price-changed"]')).toBeVisible({ timeout: 4000 });
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeDisabled();
    await expect(detail(page).locator('[data-state="prepare-hint"]')).toContainText('Confirma el nuevo total');
    await detail(page).getByRole('button', { name: 'Confirmar nuevo total' }).click();
    await expect(detail(page).getByRole('button', { name: 'Preparar enlace de pago' })).toBeEnabled();
    expect(sale(state, 'link')).toHaveLength(0);
  });

  test('respuesta perdida al enviar: el reintento usa la misma clave y el efecto ocurre una vez', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    const dialog = page.locator('[data-state="link-confirm"]');
    await expect(dialog).toBeVisible();
    state.lose = 'cart/share';
    await dialog.getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(dialog.locator('[data-state="link-error"]')).toContainText('No se confirmó');
    await dialog.getByRole('button', { name: 'Enviar enlace' }).click();
    await expect(detail(page).locator('[data-state="link-status"]')).toBeVisible();
    const calls = sale(state, 'share');
    expect(calls).toHaveLength(2);
    expect(calls[1].key).toBe(calls[0].key);
    expect(state.effects['cart/share']).toBe(1);
    await expect(page.locator('.bsc-conv__message', { hasText: 'Enlace de compra' })).toHaveCount(1);
  });

  test('si el servidor retira la titularidad al preparar: 403 bloquea ese chat y no se cae la vista', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/conversaciones/' + MINE);
    state.steal(MINE);
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    await expect(detail(page).locator('[data-state="locked"]')).toBeVisible({ timeout: 5000 });
    await expect(detail(page).getByRole('button', { name: /Preparar enlace/ })).toHaveCount(0);
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
  });

  test('teléfono 390 px: bolsa y confirmación sin desbordamiento y con objetivos de 44 px', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/conversaciones/' + MINE + '/carrito', { width: 390, height: 844 });
    await expect(detail(page).locator('[data-line]')).toHaveCount(2);
    const small = await page.evaluate(() => [...document.querySelectorAll('.bsc-conv__detail button, .bsc-conv__detail input')].filter((node) => node.getBoundingClientRect().width > 0 && (node.getBoundingClientRect().height < 43.5 || node.getBoundingClientRect().width < 43.5)).map((node) => node.textContent.trim() || node.getAttribute('aria-label')));
    expect(small).toEqual([]);
    await shot(page, info, 'app06-390-bolsa');
    await detail(page).getByRole('button', { name: 'Preparar enlace de pago' }).click();
    const dialog = page.locator('[data-state="link-confirm"]');
    await expect(dialog).toBeVisible();
    const box = await dialog.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(390.5);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    await shot(page, info, 'app06-390-confirmar');
  });
});
