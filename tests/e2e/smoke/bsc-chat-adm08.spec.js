const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Automatizaciones dentro de la aplicación de Chat BSC en wp-admin (ADM08).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM08_SHOTS || '';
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
    function get_terms($a) { return array(); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Domain/Assistant/Playbook', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function adminPage(content, { scripts = [], styles = [] } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css">${styles.map((s) => `<link rel="stylesheet" href="/theme/assets/css/${s}">`).join('')}</head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}
const ADMIN = [...ALL];
// Texto del servidor con marcas HTML: debe verse como texto, nunca interpretarse.
const EVIL = '<img src=x onerror="window.__xss=1">';

const KEYS = [
  ['cart', 'Carrito abandonado', 60], ['payment_failed', 'Pago fallido', 30], ['repurchase', 'Recompra', 43200], ['not_bought', 'Preguntó y no compró', 1200],
  ['welcome', 'Bienvenida', 2880], ['reactivation', 'Reactivación', 129600], ['points_expiring', 'Puntos por vencer', 20160], ['birthday', 'Cumpleaños', 15],
  ['review', 'Reseña', 7200], ['restock', 'Reposición', 15], ['cod', 'Contraentrega', 30],
];
function seed() {
  return {
    version: 1,
    auto: Object.fromEntries(KEYS.map(([key, label, delay]) => [key, { label, enabled: false, delay_minutes: delay, template_name: null }])),
    templates: { bsc_cart_ok: 'approved', bsc_review_ok: 'approved', bsc_cart_wait: 'pending_meta', bsc_cart_no: 'rejected' },
    pending: { cart: 3, review: 5 },
    funnel: {},
  };
}
function view(state, key) {
  const a = state.auto[key];
  const st = a.template_name ? state.templates[a.template_name] || null : null;
  const missing = a.template_name === null ? ['template_missing'] : st === 'approved' ? [] : st === 'pending_meta' ? ['template_pending'] : st === 'rejected' ? ['template_rejected'] : ['template_not_found'];
  const f = state.funnel[key] || {};
  return {
    key, label: a.label, trigger: 'Disparador de ' + a.label.toLowerCase() + '.', channel: 'whatsapp', enabled: a.enabled, delay_minutes: a.delay_minutes, template_name: a.template_name,
    template_status: st, requires: true, can_enable: missing.length === 0, missing,
    funnel: { sent: f.sent ?? null, delivered: f.delivered ?? null, replies: f.replies ?? null, sales: f.sales ?? null },
  };
}

// Servidor sintético de ADM08 con estado, versión, idempotencia y permisos `bsc_chat_followup` (leer) y `bsc_chat_configure` (cambiar).
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], keys: new Map(), out: [], down: false, lose: null, delay: 0, status: {}, size: 17, ...over };
  const allowed = (cap) => state.caps.includes(cap);
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (code, body, type = 'text/html') => route.fulfill({ status: code, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(render(state.caps), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(404, 'Sin vista PHP.');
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
    const verb = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    const json = (code, data, headers) => { state.out.push(JSON.stringify(data)); return route.fulfill({ status: code, json: data, headers }); };
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const key = state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint;
    const fail = state.status[key];
    if (fail) {
      if (fail.once) delete state.status[key];
      return json(fail.status || fail, {});
    }
    const done = (code, data) => {
      state.keys.set(call.key, { post: req.postData(), status: code, json: data });
      return json(code, data);
    };
    if (endpoint === 'followups') return json(200, { items: [] });
    if (endpoint === 'rules') return json(200, { version: 1, cart_enabled: false, delay_minutes: 60, max_per_cart: 1 });
    if (verb === 'GET' && endpoint === 'automations') {
      if (!allowed('bsc_chat_followup')) return json(403, {});
      return json(200, { version: state.version, items: state.empty ? [] : KEYS.map(([key]) => view(state, key)) });
    }
    const m = endpoint.match(/^automations\/([a-z_]+)$/);
    if (m && verb === 'PUT') {
      if (!allowed('bsc_chat_configure')) return json(403, {});
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
      const a = state.auto[m[1]];
      if (!a) return json(404, {});
      const fields = ['enabled', 'delay_minutes', 'template_name'];
      const bad = !body || Object.keys(body).some((k) => k !== 'version' && !fields.includes(k)) || !Number.isInteger(body.version) || !fields.some((k) => k in body)
        || ('enabled' in body && typeof body.enabled !== 'boolean') || ('delay_minutes' in body && !(Number.isInteger(body.delay_minutes) && body.delay_minutes >= 15 && body.delay_minutes <= 129600))
        || ('template_name' in body && !/^[a-z0-9_]{1,128}$/.test(body.template_name));
      if (bad) return json(400, {});
      if (body.version !== state.version) return json(409, {});
      const next = { ...a, ...Object.fromEntries(fields.filter((k) => k in body).map((k) => [k, body[k]])) };
      const st = next.template_name ? state.templates[next.template_name] : null;
      if (next.enabled && st !== 'approved') return json(409, {});
      const cancelled = a.enabled && !next.enabled ? state.pending[m[1]] || 0 : 0;
      state.auto[m[1]] = next;
      state.pending[m[1]] = a.enabled && !next.enabled ? 0 : state.pending[m[1]];
      state.version += 1;
      return done(200, { version: state.version, item: { enabled: next.enabled, delay_minutes: next.delay_minutes, template_name: next.template_name }, cancelled });
    }
    return json(404, {});
  });
  return state;
}

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '[data-view="campaigns"]') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    // Los errores de red de recursos los decide el servidor doble; el resto sí cuenta.
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready).first()).toBeVisible();
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const status = (page) => page.locator('[data-status]').first();
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const hash = (page) => page.evaluate(() => window.location.hash);
const rows = (page) => page.locator('[data-list] tbody tr');
const row = (page, n) => page.locator('[data-id="' + uid(n) + '"]');

const card = (page, key) => page.locator('[data-automation="' + key + '"]');
const toggle = (page, key) => card(page, key).locator('[data-switch]');
const puts = (state) => state.calls.filter((call) => call.method === 'PUT');
const gridPath = '#/automatizaciones/seguimiento/automatizaciones';
const READER = ADMIN.filter((cap) => cap !== 'bsc_chat_configure');
const on = (state, key, template) => { state.auto[key].enabled = true; state.auto[key].template_name = template; };

test.describe('Automatizaciones en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('se llega desde Seguimiento, el foco va al título y se puede volver', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/automatizaciones/seguimiento', undefined, '[data-view="followups"]');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await page.locator('[data-to-automations]').click();
    expect(await hash(page)).toBe(gridPath);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Automatizaciones');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page.locator('[data-grid]')).toBeVisible();
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await shot(page, info, 'adm08-1440-tarjetas');
    await page.locator('[data-to-followups]').click();
    await expect(page.locator('[data-view="followups"]')).toBeVisible();
  });

  test('once tarjetas, en orden, todas apagadas, con espera, canal, plantilla y embudo', async ({ context, page }) => {
    await serve(context);
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(page.locator('[data-automation]')).toHaveCount(11);
    const keys = await page.locator('[data-automation]').evaluateAll((nodes) => nodes.map((n) => n.getAttribute('data-automation')));
    expect(keys).toEqual(KEYS.map(([key]) => key));
    for (const [key, label, delay] of KEYS) {
      await expect(card(page, key).locator('h2')).toHaveText(label);
      await expect(card(page, key)).toHaveAttribute('data-enabled', 'false');
      await expect(toggle(page, key)).toHaveAttribute('aria-checked', 'false');
      await expect(card(page, key).locator('[data-state-text]')).toHaveText('Apagada');
      await expect(card(page, key).locator('[data-template-text]')).toHaveText('Sin plantilla');
      await expect(card(page, key)).toContainText('WhatsApp');
      expect(delay).toBeGreaterThanOrEqual(15);
    }
    await expect(card(page, 'cart').locator('[data-wait]')).toHaveText('1 hora');
    await expect(card(page, 'repurchase').locator('[data-wait]')).toHaveText('30 días');
    await expect(card(page, 'birthday').locator('[data-wait]')).toHaveText('15 minutos');
    await expect(page.locator('[data-intro]')).toContainText('Todas arrancan apagadas');
  });

  test('sin plantilla aprobada no se enciende: no se envía nada y la tarjeta dice qué falta', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(card(page, 'cart').locator('[data-why]')).toContainText('Falta elegir una plantilla aprobada.');
    await expect(toggle(page, 'cart')).toHaveAttribute('aria-describedby', 'bsc-aut-auto-cart-why');
    await toggle(page, 'cart').click();
    await expect(status(page)).toContainText('Carrito abandonado no se puede encender: falta elegir una plantilla aprobada.');
    expect(puts(state)).toHaveLength(0);
    await expect(toggle(page, 'cart')).toHaveAttribute('aria-checked', 'false');
    await shot(page, info, 'adm08-1440-sin-plantilla');
  });

  test('plantilla en espera o rechazada: lo dice y tampoco se enciende', async ({ context, page }) => {
    const state = await serve(context);
    state.auto.cart.template_name = 'bsc_cart_wait';
    state.auto.review.template_name = 'bsc_cart_no';
    state.auto.cod.template_name = 'bsc_no_existe';
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(card(page, 'cart').locator('[data-why]')).toContainText('La plantilla espera la aprobación de Meta.');
    await expect(card(page, 'cart').locator('[data-template-text]')).toContainText('bsc_cart_wait · En espera de Meta');
    await expect(card(page, 'review').locator('[data-why]')).toContainText('Meta rechazó la plantilla.');
    await expect(card(page, 'review').locator('[data-template-text]')).toContainText('Rechazada');
    await expect(card(page, 'cod').locator('[data-why]')).toContainText('La plantilla elegida no está registrada.');
    await toggle(page, 'review').click();
    await expect(status(page)).toContainText('Meta rechazó la plantilla');
    expect(puts(state)).toHaveLength(0);
  });

  test('con plantilla aprobada se enciende con una sola escritura (versión, clave y nonce) y queda activa', async ({ context, page }, info) => {
    const state = await serve(context, { delay: 100 });
    await open(page, gridPath, undefined, '[data-grid]');
    await card(page, 'cart').locator('[data-template]').fill('bsc_cart_ok');
    await card(page, 'cart').locator('[data-delay]').selectOption('120');
    await toggle(page, 'cart').dblclick();
    await expect(status(page)).toHaveText('Carrito abandonado quedó encendida para casos nuevos.');
    const sent = puts(state);
    expect(sent).toHaveLength(1);
    expect(sent[0].endpoint).toBe('automations/cart');
    expect(sent[0].body).toEqual({ version: 1, enabled: true, template_name: 'bsc_cart_ok', delay_minutes: 120 });
    expect(sent[0].key).toMatch(UUID);
    expect(sent[0].nonce).toBe('fixture-nonce');
    await expect(card(page, 'cart')).toHaveAttribute('data-enabled', 'true');
    await expect(toggle(page, 'cart')).toHaveAttribute('aria-checked', 'true');
    await expect(card(page, 'cart').locator('[data-state-text]')).toHaveText('Encendida');
    await expect(card(page, 'cart').locator('[data-wait]')).toHaveText('2 horas');
    await expect(card(page, 'cart').locator('[data-template-text]')).toContainText('bsc_cart_ok · Aprobada');
    await expect(card(page, 'cart').locator('[data-why]')).toHaveCount(0);
    await expect(card(page, 'review')).toHaveAttribute('data-enabled', 'false');
    await shot(page, info, 'adm08-1440-encendida');
  });

  test('guardar la plantilla primero y encender después también funciona; el botón solo vive con cambios', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(card(page, 'review').locator('[data-save]')).toBeDisabled();
    await card(page, 'review').locator('[data-template]').fill('bsc_review_ok');
    await expect(card(page, 'review').locator('[data-save]')).toBeEnabled();
    await card(page, 'review').locator('[data-save]').click();
    await expect(status(page)).toHaveText('Cambios guardados en Reseña.');
    expect(puts(state)[0].body).toEqual({ version: 1, template_name: 'bsc_review_ok' });
    await expect(card(page, 'review').locator('[data-why]')).toHaveCount(0);
    await expect(card(page, 'review').locator('[data-save]')).toBeDisabled();
    await toggle(page, 'review').click();
    await expect(card(page, 'review')).toHaveAttribute('data-enabled', 'true');
    expect(puts(state)[1].body).toEqual({ version: 2, enabled: true });
  });

  test('un nombre de plantilla inválido se explica y no se envía', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, gridPath, undefined, '[data-grid]');
    await card(page, 'cart').locator('[data-template]').fill('Mala Plantilla');
    await expect(card(page, 'cart').locator('[data-name-bad]')).toContainText('minúsculas');
    await expect(card(page, 'cart').locator('[data-template]')).toHaveAttribute('aria-invalid', 'true');
    await expect(card(page, 'cart').locator('[data-save]')).toBeDisabled();
    expect(puts(state)).toHaveLength(0);
  });

  test('apagar pide confirmación (foco en «Dejarla encendida», Escape no hace nada) y cancela lo agendado', async ({ context, page }, info) => {
    const state = await serve(context, { delay: 100 });
    on(state, 'cart', 'bsc_cart_ok');
    await open(page, gridPath, undefined, '[data-grid]');
    await toggle(page, 'cart').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.locator('[data-keep]')).toBeFocused();
    await expect(page.locator('#bsc-auto-confirm')).toHaveText('¿Apagar Carrito abandonado?');
    await shot(page, info, 'adm08-1440-apagar');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(toggle(page, 'cart')).toBeFocused();
    expect(puts(state)).toHaveLength(0);
    await toggle(page, 'cart').click();
    await page.locator('[data-confirm-go]').dblclick();
    await expect(status(page)).toHaveText('Carrito abandonado quedó apagada. Se cancelaron 3 mensajes agendados.');
    expect(puts(state)).toHaveLength(1);
    expect(puts(state)[0].body).toEqual({ version: 1, enabled: false });
    await expect(card(page, 'cart')).toHaveAttribute('data-enabled', 'false');
    await expect(card(page, 'review')).toHaveAttribute('data-enabled', 'false');
    expect(state.pending.cart).toBe(0);
  });

  test('apagar con un solo mensaje agendado lo dice en singular', async ({ context, page }) => {
    const state = await serve(context);
    on(state, 'review', 'bsc_review_ok');
    state.pending.review = 1;
    await open(page, gridPath, undefined, '[data-grid]');
    await toggle(page, 'review').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toContainText('Se canceló 1 mensaje agendado.');
  });

  test('con teclado: el interruptor se alcanza con Tab y se activa con Espacio', async ({ context, page }) => {
    const state = await serve(context);
    state.auto.cart.template_name = 'bsc_cart_ok';
    await open(page, gridPath, undefined, '[data-grid]');
    await toggle(page, 'cart').focus();
    await expect(toggle(page, 'cart')).toBeFocused();
    expect(await toggle(page, 'cart').evaluate((node) => node.getAttribute('role'))).toBe('switch');
    await page.keyboard.press('Space');
    await expect(card(page, 'cart')).toHaveAttribute('data-enabled', 'true');
    await expect(toggle(page, 'cart')).toBeFocused();
  });

  test('un 409 (la plantilla dejó de estar aprobada) recupera el estado y explica; un 503 permite reintentar', async ({ context, page }) => {
    const state = await serve(context);
    state.auto.cart.template_name = 'bsc_cart_ok';
    await open(page, gridPath, undefined, '[data-grid]');
    state.templates.bsc_cart_ok = 'rejected';
    await toggle(page, 'cart').click();
    await expect(status(page)).toContainText('Esto cambió o falta algo');
    await expect(card(page, 'cart').locator('[data-why]')).toContainText('Meta rechazó la plantilla.');
    await expect(card(page, 'cart')).toHaveAttribute('data-enabled', 'false');
    state.templates.bsc_cart_ok = 'approved';
    await page.reload();
    await expect(page.locator('[data-grid]')).toBeVisible();
    state.status['PUT automations/cart'] = { status: 503, once: true };
    await toggle(page, 'cart').click();
    await expect(status(page)).toHaveText('No se pudo guardar el cambio. Puedes reintentar.');
    await toggle(page, 'cart').click();
    await expect(card(page, 'cart')).toHaveAttribute('data-enabled', 'true');
    const sent = puts(state).filter((call) => call.body.enabled === true);
    expect(sent.at(-1).key).toBe(sent.at(-2).key);
  });

  test('el embudo: un dato ausente es «Sin dato», un cero real es 0', async ({ context, page }, info) => {
    const state = await serve(context);
    state.funnel = { cart: { sent: 120, delivered: 0, replies: null, sales: 7 }, review: { sent: 40, delivered: 38 } };
    on(state, 'cart', 'bsc_cart_ok');
    await open(page, gridPath, undefined, '[data-grid]');
    const step = (key, name) => card(page, key).locator('[data-step="' + name + '"]');
    await expect(step('cart', 'sent').locator('strong')).toHaveText('120');
    await expect(step('cart', 'delivered').locator('strong')).toHaveText('0');
    await expect(step('cart', 'delivered')).toHaveAttribute('data-missing', 'false');
    await expect(step('cart', 'replies').locator('strong')).toHaveText('Sin dato');
    await expect(step('cart', 'replies')).toHaveAttribute('data-missing', 'true');
    await expect(step('cart', 'sales').locator('strong')).toHaveText('7');
    await expect(step('review', 'replies').locator('strong')).toHaveText('Sin dato');
    for (const name of ['sent', 'delivered', 'replies', 'sales']) await expect(step('cod', name).locator('strong')).toHaveText('Sin dato');
    await expect(card(page, 'cart').locator('[data-funnel] li')).toHaveCount(4);
    await shot(page, info, 'adm08-1440-embudo');
  });

  test('vacío, error recuperable y ruta no conectada', async ({ context, page }) => {
    const state = await serve(context, { empty: true });
    await open(page, gridPath, undefined, '[data-empty]');
    await expect(page.locator('[data-empty]')).toContainText('no tiene automatizaciones');
    state.empty = false;
    state.status.automations = { status: 503, once: true };
    await open(page, gridPath, undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('No se pudieron cargar las automatizaciones');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-grid]')).toBeVisible();
    await expect(page.locator('[data-error]')).toHaveCount(0);
    state.status.automations = { status: 404 };
    await open(page, gridPath, undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('todavía no tiene activas las automatizaciones');
    await expect(page.locator('[data-retry]')).toBeVisible();
    await expect(page.locator('[data-grid]')).toHaveCount(0);
  });

  test('permiso retirado y sesión vencida retiran las tarjetas', async ({ context, page }) => {
    const state = await serve(context);
    state.status.automations = { status: 403 };
    await open(page, gridPath, undefined, '[data-view="automations"]');
    await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
    await expect(page.locator('[data-grid]')).toHaveCount(0);
    state.status.automations = { status: 401 };
    await open(page, gridPath, undefined, '.bsc-app__state');
    await expect(page.getByText('Sesión vencida')).toBeVisible();
  });

  test('sin permiso para configurar: solo lectura, sin controles de edición y sin escrituras', async ({ context, page }) => {
    const state = await serve(context, { caps: READER });
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(page.locator('[data-readonly]')).toBeVisible();
    await expect(page.locator('[data-delay]')).toHaveCount(0);
    await expect(page.locator('[data-template]')).toHaveCount(0);
    await expect(toggle(page, 'cart')).toHaveAttribute('aria-disabled', 'true');
    await toggle(page, 'cart').click({ force: true });
    await expect(status(page)).toHaveText('Solo quien configura puede encender o apagar automatizaciones.');
    expect(puts(state)).toHaveLength(0);
  });

  test('un texto del servidor con marcas HTML se ve como texto', async ({ context, page }) => {
    const state = await serve(context);
    state.auto.cart.label = EVIL;
    state.auto.cart.template_name = 'bsc_inventada';
    await open(page, gridPath, undefined, '[data-grid]');
    await expect(card(page, 'cart').locator('h2')).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-grid] img')).toHaveCount(0);
  });

  test('en 390 px no hay desborde y las tarjetas se apilan', async ({ context, page }, info) => {
    const state = await serve(context);
    on(state, 'cart', 'bsc_cart_ok');
    state.funnel = { cart: { sent: 120, delivered: 110, replies: 30, sales: 7 } };
    await open(page, gridPath, { width: 390, height: 844 }, '[data-grid]');
    expect(await overflow(page)).toBe(0);
    const boxes = await page.locator('[data-automation]').evaluateAll((nodes) => nodes.slice(0, 2).map((n) => n.getBoundingClientRect().x));
    expect(boxes[0]).toBe(boxes[1]);
    await shot(page, info, 'adm08-390-tarjetas');
    await open(page, '#/automatizaciones/seguimiento', { width: 390, height: 844 }, '[data-view="followups"]');
    expect(await overflow(page)).toBe(0);
  });
});
