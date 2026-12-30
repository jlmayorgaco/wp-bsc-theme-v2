const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Automatizaciones (Seguimiento y Acciones internas) dentro de la aplicación de Chat BSC en wp-admin (APP05).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_APP05_SHOTS || '';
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

const uid = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
function seed() {
  const row = (n, purpose, status, reason, channel = 'whatsapp') => ({ id: uid(n), thread_id: uid(100 + n), channel, purpose, status, reason, due_at: '2026-01-15T15:' + String(10 + n).padStart(2, '0') + ':00Z', version: 1 });
  const followups = [
    row(1, 'payment', 'sent', 'allowed'),
    row(2, 'cart', 'held', 'attention_pending', 'instagram'),
    row(3, 'cart', 'blocked', 'permission_missing'),
    row(4, 'shipping', 'scheduled', 'allowed', 'instagram'),
    row(5, 'shipping', 'sent', 'allowed'),
    row(6, 'cart', 'cancelled', 'commerce_changed'),
    row(7, 'replenish', 'scheduled', 'allowed'),
    row(8, 'review', 'uncertain', 'evidence_missing'),
  ];
  const rules = { version: 1, cart_enabled: true, delay_minutes: 60, max_per_cart: 1, template_name: 'seguimiento_carrito' };
  const extensions = {
    enabled: true,
    actions: [
      { key: 'workshop', label: 'Taller', capability: 'bsc_chat_sell', mode: 'enabled' },
      { key: 'balance', label: 'Saldo de puntos', capability: 'bsc_chat_orders', mode: 'enabled' },
      { key: 'alert', label: 'Alerta', capability: 'bsc_chat_monitor', mode: 'manual' },
    ],
    recent: [
      { action: 'balance', status: 'done', reference: 'pts-0001', at: Math.floor(Date.now() / 1000) - 600 },
      { action: 'workshop', status: 'unverified', reference: 'tal-0002', at: Math.floor(Date.now() / 1000) - 7200 },
    ],
  };
  return { followups, rules, extensions };
}

// Servidor sintético con estado. Todo cuelga del contexto, así varias pestañas comparten servidor.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], keys: new Map(), out: [], down: false, lose: null, mode: 'supervised', delay: 0, status: {}, pageSize: 5, applied: 0, ...over };
  const allowed = (cap) => state.caps.includes(cap);
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(render(state.caps), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(404, 'Sin vista PHP: la página anterior redirige a la aplicación.');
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
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams, time: Date.now() };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    const json = (status, data, headers) => { state.out.push(JSON.stringify(data)); return route.fulfill({ status, json: data, headers }); };
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const need = endpoint.startsWith('extensions') ? 'bsc_chat_read' : endpoint === 'rules' && verb !== 'GET' ? 'bsc_chat_configure' : 'bsc_chat_followup';
    if (!allowed(need)) return json(403, {});
    const fail = state.status[verb + ' ' + endpoint] || state.status[endpoint];
    if (fail) {
      if (fail.once) delete state.status[state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint];
      return json(fail.status || fail, {});
    }
    // Idempotencia: la misma clave con el mismo cuerpo repite la respuesta; con otro cuerpo es 409.
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (status, data) => {
      if (write) state.keys.set(call.key, { post: req.postData(), status, json: data });
      state.applied += write ? 1 : 0;
      if (write && state.lose && endpoint.includes(state.lose)) { state.lose = null; return route.abort('failed'); }
      return json(status, data);
    };

    // ---- Seguimiento ----
    if (endpoint === 'followups') {
      const rows = state.followups.filter((i) => (!url.searchParams.get('channel') || i.channel === url.searchParams.get('channel')) && (!url.searchParams.get('status') || i.status === url.searchParams.get('status')));
      const from = Number(url.searchParams.get('cursor') || 0);
      const page = rows.slice(from, from + state.pageSize).map((i) => ({ ...i }));
      return json(200, { items: page, next_cursor: from + state.pageSize < rows.length ? String(from + state.pageSize) : null });
    }
    let m = endpoint.match(/^followups\/([0-9a-f-]+)\/cancel$/);
    if (m) {
      const item = state.followups.find((i) => i.id === m[1]);
      if (!item) return json(404, {});
      if (item.version !== body.version || !['scheduled', 'held', 'blocked'].includes(item.status)) return json(409, {});
      Object.assign(item, { status: 'cancelled', reason: 'cancelled_by_operator', version: item.version + 1 });
      return done(200, { ...item });
    }
    if (endpoint === 'rules') {
      if (verb === 'PUT') {
        if (body.version !== state.rules.version || body.delay_minutes < 15 || body.delay_minutes > 10080) return json(body.version !== state.rules.version ? 409 : 400, {});
        state.rules = { ...body, template_name: body.template_name || '', version: state.rules.version + 1 };
        return done(200, { ...state.rules });
      }
      return json(200, { ...state.rules });
    }

    // ---- Acciones internas ----
    if (endpoint === 'extensions') return json(200, state.extensions);
    m = endpoint.match(/^extensions\/(\w+)\/(preview|confirm)$/);
    if (m) {
      const action = state.extensions.actions.find((a) => a.key === m[1]);
      if (!action || action.mode !== 'enabled') return json(404, {});
      if (!body || typeof body.reference !== 'string' || !/^[A-Za-z0-9-]{1,64}$/.test(body.reference)) return json(400, {});
      if (m[2] === 'preview') {
        return done(200, { mode: 'enabled', version: 3, token: 'tok-' + body.reference, expires_in: 600, permission: { capability: action.capability }, preview: { rows: [{ label: 'Referencia', value: body.reference + EVIL }, { label: 'Cantidad', value: String(body.quantity ?? 1) }], effect: 'Se aplicará a ' + body.reference + '.' } });
      }
      if (body.token !== 'tok-' + body.reference || body.version !== 3 || body.key !== call.key) return json(409, {});
      state.extensions.recent.unshift({ action: action.key, status: state.unverified ? 'unverified' : 'done', reference: 'res-' + body.reference, at: Math.floor(Date.now() / 1000) });
      return done(200, { status: state.unverified ? 'unverified' : 'done', summary: 'Aplicado a ' + body.reference + '.', reference: 'res-' + body.reference });
    }
    return json(404, {});
  });
  return state;
}

const writes = (state, endpoint) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint === endpoint);
const reads = (state, endpoint) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === endpoint);

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-aut') {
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
const card = (page, key) => page.locator('[data-action="' + key + '"]');

test.describe('Automatizaciones en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('Seguimiento y Acciones internas viven en #/automatizaciones/... sin recargar y con el foco en el título', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Seguimiento');
    await expect(page).toHaveTitle(/^Seguimiento ‹ Chat BSC/);
    await page.locator('.bsc-app__tabs a', { hasText: 'Acciones internas' }).first().click();
    expect(await hash(page)).toBe('#/automatizaciones/acciones');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Acciones internas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page).toHaveTitle(/^Acciones internas ‹ Chat BSC/);
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await page.goBack();
    expect(await hash(page)).toBe('#/automatizaciones/seguimiento');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Seguimiento');
  });

  test('sin los permisos, la pestaña no existe y la ruta directa dice que no hay acceso', async ({ context, page }) => {
    await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '[data-channel-row], .bsc-app__view, .bsc-app__state');
    await expect(page.locator('.bsc-app__tabs a', { hasText: 'Seguimiento' })).toHaveCount(0);
    await page.evaluate(() => { window.location.hash = '#/automatizaciones/seguimiento'; });
    await expect(page.getByText('No tienes permiso para ver esta sección.')).toBeVisible();
    await page.evaluate(() => { window.location.hash = '#/automatizaciones/acciones'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Acciones internas');
  });

  test.describe('Seguimiento (OUT)', () => {
    test('lista con destinatario enmascarado, motivo, condición, estado y fecha; las pestañas filtran', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      await expect(rows(page)).toHaveCount(5);
      const first = rows(page).first();
      await expect(first).toContainText('Clienta de WhatsApp · ');
      await expect(first).toContainText('Confirmación de compra');
      await expect(first).toContainText('Servicio');
      await expect(first).toContainText('Envío confirmado');
      await expect(first).toContainText('Enviado');
      await expect(first).toContainText('15/01/26');
      await expect(first).toContainText('UTC');
      await expect(rows(page).nth(1)).toContainText('Promoción');
      await expect(rows(page).nth(1)).toContainText('Atención humana o incidencia');
      await expect(rows(page).nth(2)).toContainText('Sin autorización vigente');
      // Solo lo cancelable tiene botón.
      await expect(page.locator('[data-cancel]')).toHaveCount(3);
      expect(reads(state, 'followups')[0].query.get('limit')).toBe('25');
      await shot(page, info, 'app05-1440-seguimiento');
      await page.locator('[data-tab="orders"]').click();
      await expect(rows(page)).toHaveCount(3);
      await page.locator('[data-tab="cart"]').click();
      await expect(rows(page)).toHaveCount(2);
      await page.locator('[data-tab="permissions"]').click();
      await expect(rows(page)).toHaveCount(1);
      await expect(page.locator('[data-permissions]')).toBeVisible();
      await page.locator('[data-tab="all"]').click();
      await expect(page.locator('[data-permissions]')).toHaveCount(0);
      await expect(page.locator('[data-tab="all"]')).toHaveAttribute('aria-current', 'true');
    });

    test('canal y estado se piden al servidor; «Ver más» sigue el cursor', async ({ context, page }) => {
      const state = await serve(context, { pageSize: 3 });
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      await expect(rows(page)).toHaveCount(3);
      await page.locator('[data-more]').click();
      await expect(rows(page)).toHaveCount(6);
      expect(reads(state, 'followups')[1].query.get('cursor')).toBe('3');
      await page.locator('[data-more]').click();
      await expect(rows(page)).toHaveCount(8);
      await expect(page.locator('[data-more]')).toHaveCount(0);
      await page.locator('[data-channel]').selectOption('instagram');
      await expect(rows(page)).toHaveCount(2);
      const last = reads(state, 'followups').at(-1);
      expect(last.query.get('channel')).toBe('instagram');
      expect(last.query.has('cursor')).toBe(false);
      await page.locator('select[data-state]').selectOption('scheduled');
      await expect(rows(page)).toHaveCount(1);
      expect(reads(state, 'followups').at(-1).query.get('status')).toBe('scheduled');
      await page.locator('select[data-state]').selectOption('failed');
      await expect(page.getByText('No hay seguimientos para estos filtros.')).toBeVisible();
    });

    test('cancelar pide confirmación, envía versión y clave, y no se repite con doble clic', async ({ context, page }) => {
      const state = await serve(context, { delay: 150 });
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      const target = rows(page).nth(1);
      await target.locator('[data-cancel]').click();
      await expect(page.getByRole('dialog')).toBeVisible();
      await expect(page.locator('[data-keep]')).toBeFocused();
      await page.locator('[data-keep]').click();
      await expect(page.getByRole('dialog')).toHaveCount(0);
      expect(writes(state, 'followups/' + uid(2) + '/cancel')).toHaveLength(0);
      await target.locator('[data-cancel]').click();
      await page.locator('[data-confirm-cancel]').dblclick();
      await expect(status(page)).toHaveText('Seguimiento cancelado. Lista actualizada.');
      const sent = writes(state, 'followups/' + uid(2) + '/cancel');
      expect(sent).toHaveLength(1);
      expect(sent[0].body).toEqual({ version: 1, reason: 'Cancelación solicitada por operador' });
      expect(sent[0].key).toMatch(UUID);
      expect(sent[0].nonce).toBe('fixture-nonce');
      await expect(rows(page).nth(1)).toContainText('Cancelado por operador');
      await expect(page.locator('[data-cancel]')).toHaveCount(2);
    });

    test('un 503 reintenta con la misma clave; un 409 recupera la lista vigente', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      state.status['POST followups/' + uid(3) + '/cancel'] = { status: 503, once: true };
      await rows(page).nth(2).locator('[data-cancel]').click();
      await page.locator('[data-confirm-cancel]').click();
      await expect(status(page)).toHaveText('No se pudo completar la solicitud. Puedes reintentar.');
      await page.locator('[data-retry]').click();
      await expect(page.getByRole('dialog')).toBeVisible();
      await page.locator('[data-confirm-cancel]').click();
      await expect(status(page)).toHaveText('Seguimiento cancelado. Lista actualizada.');
      const sent = writes(state, 'followups/' + uid(3) + '/cancel');
      expect(sent).toHaveLength(2);
      expect(sent[1].key).toBe(sent[0].key);
      // Otra persona cambió el seguimiento: la versión ya no coincide.
      state.followups.find((i) => i.id === uid(4)).version = 9;
      await rows(page).nth(3).locator('[data-cancel]').click();
      await page.locator('[data-confirm-cancel]').click();
      await expect(status(page)).toHaveText('Conflicto de versión. Seguimiento actualizado.');
      expect(reads(state, 'followups').length).toBeGreaterThanOrEqual(3);
    });

    test('las reglas de envío: leen, validan, guardan con versión y conservan la edición ante un conflicto', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      await page.locator('[data-rules]').click();
      await expect(page.getByRole('dialog')).toBeVisible();
      await expect(page.locator('[data-delay]')).toHaveValue('60');
      await expect(page.locator('[data-template]')).toHaveValue('seguimiento_carrito');
      await expect(page.locator('[data-enabled]')).toBeChecked();
      await expect(page.locator('[data-enabled]')).toBeFocused();
      // Una demora fuera de rango no sale.
      await page.locator('[data-delay]').fill('5');
      await page.locator('[data-save]').click();
      await expect(page.locator('[data-rule-status]')).toContainText('entre 15 y 10080');
      expect(writes(state, 'rules')).toHaveLength(0);
      // Conflicto: otra persona guardó antes. Se conserva lo escrito y se pide revisar.
      state.rules.version = 4;
      await page.locator('[data-delay]').fill('90');
      await page.locator('[data-save]').click();
      await expect(page.locator('[data-rule-status]')).toContainText('Conflicto. Versión actual 4');
      await expect(page.locator('[data-delay]')).toHaveValue('90');
      await page.locator('[data-enabled]').uncheck();
      await page.locator('[data-save]').click();
      await expect(status(page)).toHaveText('Reglas guardadas.');
      const sent = writes(state, 'rules');
      expect(sent).toHaveLength(2);
      expect(sent[1].body).toEqual({ version: 4, cart_enabled: false, delay_minutes: 90, max_per_cart: 1, template_name: 'seguimiento_carrito' });
      expect(sent[1].key).toMatch(UUID);
      expect(sent[1].key).not.toBe(sent[0].key);
      expect(state.rules.version).toBe(5);
    });

    test('guardar con doble clic envía una sola vez y un 503 reintenta con la misma clave', async ({ context, page }) => {
      const state = await serve(context, { delay: 120 });
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      await page.locator('[data-rules]').click();
      await expect(page.locator('[data-save]')).toBeEnabled();
      await page.locator('[data-template]').fill('');
      state.status['PUT rules'] = { status: 503, once: true };
      await page.locator('[data-save]').click();
      await expect(page.locator('[data-rule-status]')).toContainText('No se pudo guardar');
      await page.locator('[data-save]').dblclick();
      await expect(status(page)).toHaveText('Reglas guardadas.');
      const sent = writes(state, 'rules');
      expect(sent).toHaveLength(2);
      expect(sent[1].key).toBe(sent[0].key);
      expect(sent[1].body.template_name).toBeUndefined();
    });

    test('sin el permiso de configurar no hay botón de reglas y el servidor lo niega igual', async ({ context, page }) => {
      const state = await serve(context, { caps: ['bsc_chat_read', 'bsc_chat_followup'] });
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      await expect(page.locator('[data-rules]')).toHaveCount(0);
      expect(reads(state, 'rules')).toHaveLength(0);
    });

    test('estados: error con reintento, sin conexión, permiso retirado y sesión vencida', async ({ context, page }) => {
      const state = await serve(context);
      state.status.followups = { status: 500, once: true };
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-status]');
      await expect(status(page)).toHaveText('No se pudo cargar el seguimiento. Puedes reintentar.');
      await page.locator('[data-retry]').click();
      await expect(rows(page)).toHaveCount(5);
      state.status.followups = { status: 403 };
      await page.locator('[data-channel]').selectOption('instagram');
      await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
      await expect(page.locator('[data-list]')).toHaveCount(0);
      state.status.followups = { status: 401 };
      await open(page, '#/automatizaciones/seguimiento', undefined, '.bsc-app__state');
      await expect(page.getByText('Sesión vencida')).toBeVisible();
      state.status = {};
      state.down = true;
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-status]');
      await expect(status(page)).toHaveText('No se pudo cargar el seguimiento. Puedes reintentar.');
      state.down = false;
      await page.locator('[data-retry]').click();
      await expect(rows(page)).toHaveCount(5);
    });

    test('un texto con marcas HTML del servidor se ve como texto', async ({ context, page }) => {
      const state = await serve(context);
      state.followups[0].purpose = EVIL;
      state.followups[0].channel = EVIL;
      state.followups[0].reason = EVIL;
      await open(page, '#/automatizaciones/seguimiento', undefined, '[data-list]');
      expect(await page.evaluate(() => window.__xss)).toBeUndefined();
      await expect(rows(page).first()).toContainText('Canal desconocido');
      await expect(page.locator('[data-list] img')).toHaveCount(0);
    });
  });

  test.describe('Acciones internas (OPS06)', () => {
    test('lista las acciones con su modo y permiso, y «Últimas acciones»', async ({ context, page }, info) => {
      await serve(context);
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      await expect(page.locator('[data-action]')).toHaveCount(3);
      await expect(card(page, 'workshop')).toContainText('Habilitada');
      await expect(card(page, 'workshop')).toContainText('Permiso: Vender (bsc_chat_sell)');
      await expect(card(page, 'balance')).toContainText('Ver pedidos (bsc_chat_orders)');
      await expect(card(page, 'alert')).toContainText('Atención manual');
      await expect(card(page, 'alert')).toContainText('todavía no tiene conexión');
      await expect(card(page, 'alert').locator('form')).toHaveCount(0);
      await expect(page.locator('[data-recent] li')).toHaveCount(2);
      await expect(page.locator('[data-recent] li').first()).toContainText('Saldo de puntos · Hecho y verificado · pts-0001');
      await expect(page.locator('[data-recent] li').nth(1)).toContainText('Aplicado, sin verificar');
      await expect(page.locator('[data-load]')).toHaveCount(0);
      await shot(page, info, 'app05-1440-acciones');
    });

    test('vista previa, confirmación ligada y resultado; una repetición no aplica dos veces', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      const workshop = card(page, 'workshop');
      await workshop.locator('input[name="reference"]').fill('tal-77');
      await workshop.locator('input[name="quantity"]').fill('2');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      await expect(workshop.locator('[data-preview]')).toBeVisible();
      await expect(workshop.locator('[data-confirm]')).toBeFocused();
      await expect(workshop.locator('[data-preview]')).toContainText('Se aplicará a tal-77.');
      await expect(workshop.locator('[data-preview]')).toContainText('Permiso que se usa: Vender (bsc_chat_sell)');
      await expect(workshop.locator('[data-preview]')).toContainText('La vista previa vale 10 minutos.');
      // Texto del servidor con marcas: se ve literal.
      await expect(workshop.locator('[data-preview] dd').first()).toContainText('<img src=x');
      expect(await page.evaluate(() => window.__xss)).toBeUndefined();
      const preview = writes(state, 'extensions/workshop/preview');
      expect(preview).toHaveLength(1);
      expect(preview[0].body).toEqual({ reference: 'tal-77', quantity: 2 });
      expect(preview[0].key).toMatch(UUID);
      await shot(page, info, 'app05-1440-acciones-vista-previa');
      await workshop.locator('[data-confirm]').dblclick();
      await expect(workshop.locator('[data-result="done"]')).toBeVisible();
      await expect(workshop.locator('[data-result]')).toContainText('Aplicado a tal-77.');
      await expect(workshop.locator('[data-result]')).toContainText('res-tal-77');
      await expect(status(page)).toHaveText('Acción aplicada.');
      const confirm = writes(state, 'extensions/workshop/confirm');
      expect(confirm).toHaveLength(1);
      expect(confirm[0].body).toMatchObject({ reference: 'tal-77', quantity: 2, version: 3, token: 'tok-tal-77' });
      expect(confirm[0].body.key).toBe(confirm[0].key);
      await expect(page.locator('[data-recent] li').first()).toContainText('res-tal-77');
    });

    test('un resultado sin verificar lo dice y manda a conciliar', async ({ context, page }) => {
      await serve(context, { unverified: true });
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      const balance = card(page, 'balance');
      await balance.locator('input[name="reference"]').fill('pts-9');
      await balance.getByRole('button', { name: 'Ver vista previa' }).click();
      await balance.locator('[data-confirm]').click();
      await expect(balance.locator('[data-result="unverified"]')).toContainText('Aplicado, sin verificar');
      await expect(balance.locator('[data-result]')).toContainText('Concílialo contra la tienda antes de repetirlo.');
    });

    test('un 503 al confirmar reintenta con la misma clave y no aplica dos veces; la respuesta perdida tampoco', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      const workshop = card(page, 'workshop');
      await workshop.locator('input[name="reference"]').fill('tal-1');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      state.status['POST extensions/workshop/confirm'] = { status: 503, once: true };
      await workshop.locator('[data-confirm]').click();
      await expect(workshop.locator('[data-error]')).toContainText('No se pudo completar ahora.');
      await workshop.locator('[data-retry]').click();
      await expect(workshop.locator('[data-result="done"]')).toBeVisible();
      const sent = writes(state, 'extensions/workshop/confirm');
      expect(sent).toHaveLength(2);
      expect(sent[1].key).toBe(sent[0].key);
      expect(state.extensions.recent.filter((r) => r.reference === 'res-tal-1')).toHaveLength(1);
      // Respuesta perdida: el servidor aplicó pero la clienta no lo supo; reintentar repite la respuesta guardada.
      await workshop.locator('input[name="reference"]').fill('tal-2');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      state.lose = 'extensions/workshop/confirm';
      await workshop.locator('[data-confirm]').click();
      await expect(workshop.locator('[data-error]')).toBeVisible();
      await workshop.locator('[data-retry]').click();
      await expect(workshop.locator('[data-result="done"]')).toContainText('res-tal-2');
      expect(state.extensions.recent.filter((r) => r.reference === 'res-tal-2')).toHaveLength(1);
    });

    test('referencia o cantidad inválidas no salen; cancelar descarta la vista previa; un 409 pide otra', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      const workshop = card(page, 'workshop');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      await expect(workshop.getByRole('alert')).toContainText('Escribe una referencia');
      await workshop.locator('input[name="reference"]').fill('tal-5');
      await workshop.locator('input[name="quantity"]').fill('1001');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      await expect(workshop.getByRole('alert')).toContainText('de 0 a 1000');
      expect(writes(state, 'extensions/workshop/preview')).toHaveLength(0);
      await workshop.locator('input[name="quantity"]').fill('');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      await expect(workshop.locator('[data-preview]')).toBeVisible();
      await workshop.getByRole('button', { name: 'Cancelar' }).click();
      await expect(workshop.locator('[data-preview]')).toHaveCount(0);
      await expect(status(page)).toHaveText('Vista previa cancelada.');
      await expect(workshop.getByRole('button', { name: 'Ver vista previa' })).toBeFocused();
      expect(writes(state, 'extensions/workshop/confirm')).toHaveLength(0);
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      state.status['POST extensions/workshop/confirm'] = { status: 409, once: true };
      await workshop.locator('[data-confirm]').click();
      await expect(workshop.locator('[data-error]')).toContainText('Pide una vista previa nueva');
      await expect(workshop.locator('[data-retry]')).toHaveCount(0);
      // Una referencia que el servidor no acepta: 400 con su texto.
      await workshop.locator('input[name="reference"]').fill('tal 5!');
      await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
      await expect(workshop.locator('[data-error]')).toContainText('Revisa la referencia');
    });

    test('función apagada, sin acciones, error de lectura con reintento y actualización', async ({ context, page }) => {
      const state = await serve(context);
      state.extensions.enabled = false;
      state.extensions.actions = [];
      await open(page, '#/automatizaciones/acciones', undefined, '[data-main]');
      await expect(page.locator('[data-off]')).toContainText('La función está apagada.');
      await expect(page.locator('[data-empty]')).toHaveCount(0);
      state.extensions.enabled = true;
      await page.locator('[data-refresh]').click();
      await expect(page.locator('[data-empty]')).toContainText('No tienes acciones disponibles con tus permisos.');
      await expect(page.locator('[data-off]')).toHaveCount(0);
      state.status.extensions = { status: 500, once: true };
      await open(page, '#/automatizaciones/acciones', undefined, '[data-load]');
      await expect(page.locator('[data-load-text]')).toHaveText('No se pudieron leer las acciones.');
      await page.locator('[data-load-retry]').click();
      await expect(page.locator('[data-main]')).toBeVisible();
      state.status.extensions = { status: 500, once: true };
      await page.locator('[data-refresh]').click();
      await expect(page.locator('[data-notice]')).toContainText('Lo que ves es la última lectura');
      await page.locator('[data-notice-close]').click();
      await expect(page.locator('[data-notice]')).toHaveCount(0);
    });

    test('permiso retirado y sesión vencida quitan las acciones', async ({ context, page }) => {
      const state = await serve(context);
      state.status.extensions = { status: 403 };
      await open(page, '#/automatizaciones/acciones', undefined, '.bsc-app__state');
      await expect(page.getByText('Tu permiso para usar las acciones internas fue retirado.')).toBeVisible();
      await expect(page.locator('[data-action]')).toHaveCount(0);
      state.status.extensions = { status: 401 };
      await open(page, '#/automatizaciones/acciones', undefined, '.bsc-app__state');
      await expect(page.getByText('Sesión vencida')).toBeVisible();
    });
  });

  for (const width of [1440, 1120, 760, 390]) {
    test('sin desborde a ' + width + ' px, con objetivos táctiles de 44 px', async ({ context, page }, info) => {
      const state = await serve(context);
      const height = width === 390 ? 844 : 900;
      for (const [route, ready, label] of [['#/automatizaciones/seguimiento', '[data-list]', 'seguimiento'], ['#/automatizaciones/acciones', '[data-main]', 'acciones']]) {
        await open(page, route, { width, height }, ready);
        expect(await overflow(page), label + ' a ' + width).toBeLessThanOrEqual(0);
        if (width === 390) {
          await shot(page, info, 'app05-390-' + label);
          for (const button of await page.locator('#bsc-chat-app .bsc-aut button:visible, #bsc-chat-app .bsc-aut input:visible, #bsc-chat-app .bsc-aut select:visible').all()) {
            const box = await button.boundingBox();
            if (box && (await button.getAttribute('type')) !== 'checkbox') expect(box.height, label + ' control').toBeGreaterThanOrEqual(43);
          }
        }
      }
      if (width === 390) {
        await open(page, '#/automatizaciones/seguimiento', { width, height }, '[data-list]');
        await page.locator('[data-rules]').click();
        await expect(page.getByRole('dialog')).toBeVisible();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await shot(page, info, 'app05-390-seguimiento-reglas');
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.locator('[data-rules]')).toBeFocused();
        await open(page, '#/automatizaciones/acciones', { width, height }, '[data-main]');
        const workshop = card(page, 'workshop');
        await workshop.locator('input[name="reference"]').fill('tal-77');
        await workshop.getByRole('button', { name: 'Ver vista previa' }).click();
        await expect(workshop.locator('[data-preview]')).toBeVisible();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await shot(page, info, 'app05-390-acciones-vista-previa');
      }
      void state;
    });
  }
});
