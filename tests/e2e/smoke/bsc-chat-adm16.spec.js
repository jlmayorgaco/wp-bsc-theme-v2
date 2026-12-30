const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Constructor de campañas dentro de la aplicación de Chat BSC en wp-admin (ADM16).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM16_SHOTS || '';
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
  const base = (n, name, state, segment, over = {}) => ({
    id: uid(n), name, channel: 'whatsapp', segment, body: 'Hola, tenemos algo para ti. Responde BAJA para no recibir más.', state, version: 1,
    send_at: '2027-02-0' + n + 'T15:00:00Z', built_at: null, audience_size: 0, created_at: '2026-12-01T10:00:00Z', updated_at: '2026-12-01T10:00:00Z', ...over,
  });
  const campaigns = [
    base(1, 'Reposición de verano', 'draft', { kind: 'lapsed', days: 60 }),
    base(2, 'Puntos por vencer', 'ready', { kind: 'points_expiring', days: 30 }, { version: 2, built_at: '2026-12-02T10:00:00Z', audience_size: 12 }),
    base(3, 'Compraron el sérum', 'scheduled', { kind: 'bought_product', days: 90, product_id: 77 }, { version: 3, built_at: '2026-12-02T10:00:00Z', audience_size: 40 }),
    base(4, 'Regreso a clases', 'completed', { kind: 'bought_category', days: 120, category_id: 9 }, { version: 4, built_at: '2026-11-02T10:00:00Z', audience_size: 25 }),
    base(5, 'Prueba descartada', 'cancelled', { kind: 'asked_not_bought', days: 14 }, { version: 2 }),
  ];
  const members = {
    [uid(2)]: { pending: 12 },
    [uid(3)]: { scheduled: 38, skipped: 2 },
    [uid(4)]: { sent: 24, blocked: 1 },
  };
  return { campaigns, members };
}

// Servidor sintético de MKT01 con estado, versiones, idempotencia y permiso `bsc_chat_followup`.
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
    if (!allowed('bsc_chat_followup')) return json(403, {});
    const key = state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint;
    const fail = state.status[key];
    if (fail) {
      if (fail.once) delete state.status[key];
      return json(fail.status || fail, {});
    }
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (code, data) => {
      if (write) state.keys.set(call.key, { post: req.postData(), status: code, json: data });
      if (write && state.lose && endpoint.includes(state.lose)) { state.lose = null; return route.abort('failed'); }
      return json(code, data);
    };

    if (endpoint === 'campaigns' && verb === 'POST') {
      const allowedKeys = ['name', 'kind', 'days', 'product_id', 'category_id', 'body', 'send_at'];
      const at = Date.parse(body && body.send_at);
      const bad = !body || Object.keys(body).some((k) => !allowedKeys.includes(k))
        || typeof body.name !== 'string' || body.name.length < 1 || body.name.length > 80
        || !['bought_product', 'bought_category', 'lapsed', 'points_expiring', 'asked_not_bought'].includes(body.kind)
        || !Number.isInteger(body.days) || body.days < 1 || body.days > 730
        || (body.kind === 'bought_product') !== ('product_id' in body) || (body.kind === 'bought_category') !== ('category_id' in body)
        || typeof body.body !== 'string' || body.body.length < 1 || body.body.length > 1000 || !/BAJA/i.test(body.body)
        || !/(Z|[+-]\d\d:\d\d)$/.test(body.send_at || '') || Number.isNaN(at) || at <= Date.now() || at > Date.now() + 90 * 86400000;
      if (bad) return json(400, {});
      const created = { id: uid(100 + state.campaigns.length), name: body.name, channel: 'whatsapp', segment: { kind: body.kind, days: body.days, ...('product_id' in body ? { product_id: body.product_id } : {}), ...('category_id' in body ? { category_id: body.category_id } : {}) }, body: body.body, state: 'draft', version: 1, send_at: body.send_at, built_at: null, audience_size: 0, created_at: '2026-12-20T10:00:00Z', updated_at: '2026-12-20T10:00:00Z' };
      state.campaigns.unshift(created);
      return done(201, { ...created });
    }
    if (endpoint === 'campaigns' && verb === 'GET') {
      const want = url.searchParams.get('status');
      const limit = Number(url.searchParams.get('limit') || 25);
      if (limit < 1 || limit > 100 || (want && !['draft', 'ready', 'scheduled', 'completed', 'cancelled'].includes(want))) return json(400, {});
      return json(200, { items: state.campaigns.filter((c) => !want || c.state === want).slice(0, limit).map((c) => ({ ...c })) });
    }
    const m = endpoint.match(/^campaigns\/([0-9a-f-]+)(?:\/(audience|schedule|cancel))?$/);
    if (!m) return json(404, {});
    const item = state.campaigns.find((c) => c.id === m[1]);
    if (!item) return json(404, {});
    if (!m[2]) return json(200, { ...item, members: state.members[item.id] || {} });
    if (!body || !Number.isInteger(body.version) || Object.keys(body).length !== 1) return json(400, {});
    if (body.version !== item.version) return json(409, {});
    const touch = (changes) => Object.assign(item, changes, { version: item.version + 1, updated_at: '2026-12-20T10:00:00Z' });
    if (m[2] === 'audience') {
      if (!['draft', 'ready'].includes(item.state)) return json(409, {});
      touch({ state: 'ready', built_at: '2026-12-20T10:00:00Z', audience_size: state.size });
      state.members[item.id] = { pending: state.size };
      return done(200, { status: 'ready', size: state.size, truncated: false, campaign: { ...item } });
    }
    if (m[2] === 'schedule') {
      if (item.state !== 'ready') return json(409, {});
      touch({ state: 'scheduled' });
      state.members[item.id] = { scheduled: item.audience_size - 3, skipped: 3 };
      return done(200, { status: 'scheduled', scheduled: item.audience_size - 3, skipped: { permission_missing: 2, purchased: 1 }, due_at: item.send_at, campaign: { ...item } });
    }
    if (!['draft', 'ready', 'scheduled'].includes(item.state)) return json(409, {});
    const open = item.state === 'scheduled' ? item.audience_size : 0;
    touch({ state: 'cancelled' });
    state.members[item.id] = { cancelled: open };
    return done(200, { status: 'cancelled', cancelled_jobs: open, campaign: { ...item } });
  });
  return state;
}

const writes = (state, suffix) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint.endsWith(suffix));
const reads = (state) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === 'campaigns');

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

const bogota = (days) => new Date(Date.now() + days * 86400000).toLocaleDateString('en-CA', { timeZone: 'America/Bogota' });
const created = (state) => state.calls.filter((c) => c.method === 'POST' && c.endpoint === 'campaigns');

const recipeInput = (page, id) => page.locator('input[name="recipe"][value="' + id + '"]');

async function fill(page, { recipe = 'repurchase', date = bogota(10), name } = {}) {
  await recipeInput(page, recipe).check();
  if (name !== undefined) await page.locator('[data-name]').fill(name);
  await page.locator('[data-date]').fill(date);
}
async function toLimits(page, over = {}) {
  await fill(page, over);
  await page.locator('[data-next]').click();
  if (over.kind) await page.locator('[data-kind]').selectOption(over.kind);
  if (over.product !== false && !over.kind) await page.locator('[data-product]').fill('77');
  await page.locator('[data-next]').click();
  await page.locator('[data-next]').click();
  await expect(page.locator('[data-panel="limits"]')).toBeVisible();
}

test.describe('Constructor de campañas en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('se llega desde la lista, el foco va al título y Volver recarga la lista con el foco en su título', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await page.locator('[data-new]').click();
    expect(await hash(page)).toBe('#/campanas/nueva');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Nueva campaña');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page.locator('[data-step="1"]')).toHaveAttribute('aria-current', 'step');
    const before = reads(state).length;
    await page.locator('[data-back]').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(rows(page)).toHaveCount(5);
    expect(reads(state).length).toBeGreaterThan(before);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    // La ruta directa también abre el constructor.
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
  });

  test('recompra completa: receta, borrador, audiencia, programar; queda en la lista con su audiencia', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await shot(page, info, 'adm16-1440-paso1');
    await fill(page);
    await expect(page.locator('[data-name]')).toHaveValue('Recompra');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-focus]')).toBeFocused();
    await expect(page.locator('[data-kind]')).toHaveValue('bought_product');
    await expect(page.locator('[data-days]')).toHaveValue('60');
    await page.locator('[data-product]').fill('77');
    await shot(page, info, 'adm16-1440-paso2');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-body]')).toHaveValue(/BAJA/);
    await expect(page.locator('[data-count]')).toContainText('de 1000');
    await expect(page.locator('[data-preview]')).toContainText('Hola, ya pasó un tiempo');
    await shot(page, info, 'adm16-1440-paso3');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-review]')).toContainText('Recompra');
    await expect(page.locator('[data-review]')).toContainText('Compraron un producto · 60 días');
    await shot(page, info, 'adm16-1440-paso4');
    await page.locator('[data-create]').dblclick();
    await expect(page.locator('[data-created]')).toBeVisible();
    await expect(page.locator('[data-created] [data-focus]')).toBeFocused();
    const posts = created(state);
    expect(posts).toHaveLength(1);
    expect(posts[0].body).toMatchObject({ name: 'Recompra', kind: 'bought_product', days: 60, product_id: 77 });
    expect(posts[0].body.send_at).toMatch(/T10:00:00-05:00$/);
    expect(posts[0].key).toMatch(UUID);
    expect(posts[0].nonce).toBe('fixture-nonce');
    await expect(page.locator('[data-state-text]')).toHaveText('Borrador');
    await expect(page.locator('[data-schedule]')).toHaveCount(0);
    await page.locator('[data-audience]').click();
    await expect(status(page)).toHaveText('Audiencia armada: 17 personas.');
    await expect(page.locator('[data-state-text]')).toHaveText('Lista para programar');
    await page.locator('[data-schedule]').click();
    await expect(page.locator('[data-keep]')).toBeFocused();
    await page.locator('[data-confirm-go]').dblclick();
    await expect(status(page)).toHaveText('Campaña programada: 14 personas. Quedaron fuera: 2 sin autorización vigente, 1 compraron después.');
    expect(writes(state, '/schedule')).toHaveLength(1);
    await expect(page.locator('[data-state-text]')).toHaveText('Programada');
    await shot(page, info, 'adm16-1440-creada');
    await page.locator('[data-to-list]').click();
    await expect(rows(page)).toHaveCount(6);
    const mine = rows(page).first();
    await expect(mine).toContainText('Recompra');
    await expect(mine).toContainText('Programada');
    await expect(mine).toContainText('17 personas');
  });

  test('cada paso valida sus campos, dice qué falta y pone el foco en el primero', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-name"]')).toHaveText('Escribe un nombre para la campaña.');
    await expect(page.locator('#bsc-cmp-name')).toBeFocused();
    await expect(page.locator('#bsc-cmp-name')).toHaveAttribute('aria-invalid', 'true');
    await page.locator('[data-name]').fill('Prueba');
    await page.locator('[data-date]').fill(bogota(-1));
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-date"]')).toHaveText('La salida no puede estar en el pasado.');
    await page.locator('[data-date]').fill(bogota(120));
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-date"]')).toHaveText('La salida no puede ser a más de 90 días.');
    await page.locator('[data-date]').fill(bogota(5));
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-panel="who"]')).toBeVisible();
    await page.locator('[data-kind]').selectOption('bought_product');
    await page.locator('[data-days]').fill('0');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-days"]')).toBeVisible();
    await expect(page.locator('[data-error-for="bsc-cmp-productId"]')).toHaveText('Escribe el número del producto.');
    await page.locator('[data-days]').fill('30');
    await page.locator('[data-product]').fill('9');
    await page.locator('[data-kind]').selectOption('bought_category');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-categoryId"]')).toBeVisible();
    await page.locator('[data-category]').fill('4');
    await page.locator('[data-next]').click();
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-body"]')).toHaveText('Escribe el mensaje.');
    await page.locator('[data-body]').fill('Hola, mira esto');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-error-for="bsc-cmp-body"]')).toContainText('palabra BAJA');
    await page.locator('[data-body]').fill('Hola. Escribe baja para salir.');
    await page.locator('[data-next]').click();
    await expect(page.locator('[data-panel="limits"]')).toBeVisible();
    // «Anterior» conserva lo escrito.
    await page.locator('[data-prev]').click();
    await expect(page.locator('[data-body]')).toHaveValue('Hola. Escribe baja para salir.');
    expect(created(state)).toHaveLength(0);
  });

  test('Instagram no se puede elegir y se explica; WhatsApp es el único canal', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await fill(page);
    await page.locator('[data-next]').click();
    const instagram = page.getByRole('radio', { name: 'Instagram' });
    await expect(instagram).toBeDisabled();
    await expect(instagram).not.toBeChecked();
    await expect(page.getByRole('radio', { name: 'WhatsApp' })).toBeChecked();
    await expect(instagram).toHaveAccessibleDescription(/24 horas/);
    await expect(page.locator('[data-instagram]')).toContainText('fuera de esa ventana');
  });

  test('los límites dicen qué aplica y qué no está disponible, sin botones de prueba ni costo inventado', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await expect(page.locator('[data-limits] li[data-applies="true"]')).toHaveCount(3);
    await expect(page.locator('[data-limits] li[data-applies="false"]')).toHaveCount(4);
    await expect(page.locator('[data-limits]')).toContainText('Una promoción por persona cada 7 días');
    await expect(page.locator('[data-limits]')).toContainText('Costo estimado No disponible');
    await expect(page.getByRole('button', { name: /prueba|costo/i })).toHaveCount(0);
    await expect(page.locator('[data-limits]')).not.toContainText('$');
    await shot(page, info, 'adm16-1440-limites');
  });

  test('una audiencia de cero bloquea programar y lo explica', async ({ context, page }, info) => {
    const state = await serve(context, { size: 0 });
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await page.locator('[data-audience]').click();
    await expect(page.locator('[data-zero]')).toContainText('Audiencia de cero');
    await expect(page.locator('[data-schedule]')).toBeDisabled();
    await expect(page.locator('[data-schedule]')).toHaveAccessibleDescription(/al menos una persona/);
    await page.locator('[data-schedule]').click({ force: true });
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(writes(state, '/schedule')).toHaveLength(0);
    await shot(page, info, 'adm16-1440-audiencia-cero');
  });

  test('un 404 al crear (rutas sin conectar) muestra el error con «Reintentar» y y se recupera', async ({ context, page }, info) => {
    const state = await serve(context);
    state.status['POST campaigns'] = { status: 404, once: true };
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-error]')).toContainText('todavía no ofrece las campañas');
    await expect(page.locator('[data-panel="limits"]')).toBeVisible();
    await shot(page, info, 'adm16-1440-error-404');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-created]')).toBeVisible();
    const posts = created(state);
    expect(posts).toHaveLength(2);
    expect(state.campaigns.filter((c) => c.name === 'Recompra')).toHaveLength(1);
  });

  test('un 503 al crear reintenta con la misma clave y la respuesta perdida no duplica el borrador', async ({ context, page }) => {
    const state = await serve(context);
    state.status['POST campaigns'] = { status: 503, once: true };
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-error]')).toContainText('No se pudo completar la acción');
    state.lose = 'campaigns';
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-error]')).toBeVisible();
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-created]')).toBeVisible();
    const posts = created(state);
    expect(posts).toHaveLength(3);
    expect(posts[1].key).toBe(posts[0].key);
    expect(posts[2].key).toBe(posts[0].key);
    expect(state.campaigns.filter((c) => c.name === 'Recompra')).toHaveLength(1);
  });

  test('un 400 del servidor se explica y no ofrece reintentar; lo escrito se conserva', async ({ context, page }) => {
    const state = await serve(context);
    state.status['POST campaigns'] = { status: 400, once: true };
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-error]')).toContainText('El servidor rechazó la campaña');
    await expect(page.locator('[data-retry]')).toHaveCount(0);
    await page.locator('[data-prev]').click();
    await expect(page.locator('[data-body]')).toHaveValue(/BAJA/);
  });

  test('un 503 al armar la audiencia reintenta con la misma clave; un 409 recupera el estado', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    const id = state.campaigns[0].id;
    state.status['POST campaigns/' + id + '/audience'] = { status: 503, once: true };
    await page.locator('[data-audience]').click();
    await expect(page.locator('[data-error]')).toContainText('no se hizo ningún cambio');
    await page.locator('[data-retry]').click();
    await expect(status(page)).toHaveText('Audiencia armada: 17 personas.');
    const sent = writes(state, '/audience');
    expect(sent).toHaveLength(2);
    expect(sent[1].key).toBe(sent[0].key);
    // Otra persona cambió la campaña: la versión ya no coincide.
    state.campaigns[0].version = 9;
    await page.locator('[data-audience]').click();
    await expect(status(page)).toContainText('La campaña cambió mientras la preparabas.');
    await page.locator('[data-audience]').click();
    await expect(status(page)).toHaveText('Audiencia armada: 17 personas.');
  });

  test('permiso retirado y sesión vencida retiran el constructor; sin permiso la ruta directa no abre', async ({ context, page }) => {
    const state = await serve(context);
    state.status['POST campaigns'] = { status: 403 };
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
    await expect(page.locator('[data-form]')).toHaveCount(0);
    state.status['POST campaigns'] = { status: 401 };
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    await expect(page.getByText('Sesión vencida')).toBeVisible();
    await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '.bsc-app__view, .bsc-app__state');
    await page.evaluate(() => { window.location.hash = '#/campanas/nueva'; });
    await expect(page.getByText('No tienes permiso para ver esta sección.')).toBeVisible();
  });

  test('un texto del servidor con marcas HTML se ve como texto', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await toLimits(page);
    await page.locator('[data-create]').click();
    state.campaigns[0].name = EVIL;
    await page.locator('[data-audience]').click();
    await expect(page.locator('[data-created] h2')).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-view] img')).toHaveCount(0);
  });

  test('con teclado: receta con flechas, Enter avanza y el foco queda en el título del paso', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/campanas/nueva', undefined, '[data-form]');
    await recipeInput(page, 'repurchase').focus();
    await page.keyboard.press('ArrowDown');
    await expect(recipeInput(page, 'lapsed')).toBeChecked();
    await page.locator('[data-date]').fill(bogota(3));
    await page.locator('[data-next]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-panel="who"] [data-focus]')).toBeFocused();
    await expect(page.locator('[data-kind]')).toHaveValue('lapsed');
    await page.locator('[data-next]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-panel="message"] [data-focus]')).toBeFocused();
  });

  test('en 390 px no hay desborde en ningún paso', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/campanas/nueva', { width: 390, height: 844 }, '[data-form]');
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'adm16-390-paso1');
    await fill(page);
    await page.locator('[data-next]').click();
    await page.locator('[data-product]').fill('77');
    expect(await overflow(page)).toBe(0);
    await page.locator('[data-next]').click();
    expect(await overflow(page)).toBe(0);
    await page.locator('[data-next]').click();
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'adm16-390-limites');
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-created]')).toBeVisible();
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'adm16-390-creada');
  });
});
