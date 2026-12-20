const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Resultados de campaña dentro de la aplicación de Chat BSC en wp-admin (ADM17).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM17_SHOTS || '';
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
      return json(fail.status || fail, fail.code ? { code: fail.code, message: 'x' } : {});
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
    const res = endpoint.match(/^campaigns\/([0-9a-f-]+)\/results$/);
    if (res) return state.results && state.results[res[1]] ? json(200, state.results[res[1]]) : json(404, {});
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

const group = (over) => ({ size: 400, sent: 390, buyers: 40, orders: 44, revenue: 220000000, conversion: 0.1, revenue_per_person: 550000, ...over });
const results = (over = {}) => ({
  campaign: uid(4),
  groups: { treatment: group({}), control: group({ size: 100, sent: 0, buyers: 5, orders: 5, revenue: 20000000, conversion: 0.05, revenue_per_person: 200000 }) },
  lift: { conversion_points: 0.05, conversion_relative: 1, revenue_per_person: 350000 },
  z: 2.1, significant: true, reason: 'ok', contaminated: false, ignored: { invalid: 0, outside: 1, window: 2, repeated: 0 }, ...over,
});
const withResults = (state, id, data) => { state.results = { ...(state.results || {}), [id]: data }; };
const metric = (page, id) => page.locator('[data-metric="' + id + '"]');
const group2 = (page, id) => page.locator('[data-group="' + id + '"]');
const go = (context, over = {}) => serve(context, { results: { [uid(4)]: results() }, ...over });

test.describe('Resultados de campaña en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('se llega desde la lista, el foco va al título y Volver recarga la lista', async ({ context, page }, info) => {
    await go(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await row(page, 4).locator('[data-results]').click();
    expect(await hash(page)).toBe('#/campanas/' + uid(4));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Resultados de campaña');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page.locator('[data-summary] h2')).toHaveText('Regreso a clases');
    await expect(page.locator('[data-state-text]')).toHaveText('Terminada');
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await shot(page, info, 'adm17-1440-resultados');
    await page.locator('[data-to-list]').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(rows(page)).toHaveCount(5);
    await open(page, '#/campanas/' + uid(4), undefined, '[data-summary]');
  });

  test('envío: lo que informa el servidor se cuenta; lo que no tiene fuente dice «Sin dato», nunca cero', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/' + uid(4), undefined, '[data-summary]');
    await expect(metric(page, 'audience').locator('strong')).toHaveText('25');
    await expect(metric(page, 'sent').locator('strong')).toHaveText('24');
    await expect(metric(page, 'blocked').locator('strong')).toHaveText('1');
    // Estados que el servidor no trae no se dibujan.
    for (const key of ['pending', 'scheduled', 'skipped', 'cancelled']) await expect(metric(page, key)).toHaveCount(0);
    for (const key of ['delivered', 'read', 'replies', 'optouts']) {
      await expect(metric(page, key)).toHaveAttribute('data-missing', 'true');
      await expect(metric(page, key).locator('strong')).toHaveText('Sin dato');
    }
    await expect(metric(page, 'delivered')).toContainText('todavía no informa las entregas');
    await expect(metric(page, 'cost').locator('strong')).toHaveText('Sin dato');
    await expect(metric(page, 'roas').locator('strong')).toHaveText('Sin dato');
    // Ninguna métrica ausente muestra un número.
    const missing = await page.locator('[data-metric][data-missing="true"] strong').allInnerTexts();
    expect(missing.length).toBeGreaterThanOrEqual(6);
    expect(missing.every((text) => text === 'Sin dato')).toBe(true);
  });

  test('con ventas en ambos grupos muestra la diferencia frente al control y su significancia', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(group2(page, 'treatment')).toContainText('400');
    await expect(group2(page, 'treatment')).toContainText('390');
    await expect(group2(page, 'treatment')).toContainText(/2\.200\.000/);
    await expect(group2(page, 'treatment')).toContainText(/10,0\s?%/);
    await expect(group2(page, 'control')).toContainText('100');
    await expect(group2(page, 'control')).toContainText(/5,0\s?%/);
    await expect(group2(page, 'control')).toContainText(/200\.000/);
    await expect(metric(page, 'lift-conversion').locator('strong')).toHaveText(/\+5,0 puntos/);
    await expect(metric(page, 'lift-relative').locator('strong')).toHaveText(/\+100,0\s?%/);
    await expect(metric(page, 'lift-revenue').locator('strong')).toContainText(/\+\$?\s?3\.500/);
    await expect(page.locator('[data-verdict]')).toHaveAttribute('data-verdict', 'significant');
    await expect(page.locator('[data-verdict]')).toContainText('significativa (95 %)');
    await expect(page.locator('[data-ignored]')).toContainText('1 de personas fuera de la audiencia, 2 fuera de la ventana');
  });

  test('una muestra pequeña se marca «No concluyente» y las cifras siguen visibles', async ({ context, page }, info) => {
    const state = await go(context);
    withResults(state, uid(4), results({ groups: { treatment: group({ size: 12, sent: 12, buyers: 3, orders: 3, revenue: 9000000, conversion: 0.25, revenue_per_person: 750000 }), control: group({ size: 4, sent: 0, buyers: 0, orders: 0, revenue: 0, conversion: 0, revenue_per_person: 0 }) }, lift: { conversion_points: 0.25, conversion_relative: null, revenue_per_person: 750000 }, z: null, significant: null, reason: 'sample_too_small' }));
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(page.locator('[data-verdict]')).toHaveAttribute('data-verdict', 'inconclusive');
    await expect(page.locator('[data-verdict]')).toContainText('No concluyente: la muestra es pequeña (menos de 30 personas por grupo)');
    await expect(group2(page, 'treatment')).toContainText('12');
    // Un cero real se dibuja como 0; una base ausente no.
    await expect(group2(page, 'control')).toContainText('0');
    await expect(metric(page, 'lift-relative').locator('strong')).toHaveText('Sin dato');
    await expect(metric(page, 'lift-relative')).toContainText('El control no tuvo compras');
    await shot(page, info, 'adm17-1440-no-concluyente');
  });

  test('un grupo de control contaminado no es concluyente aunque la muestra sea grande', async ({ context, page }) => {
    const state = await go(context);
    withResults(state, uid(4), results({ contaminated: true, reason: 'control_contaminated', significant: null }));
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(page.locator('[data-verdict]')).toContainText('el grupo de control recibió el mensaje');
    await expect(page.locator('[data-verdict]')).toHaveAttribute('data-verdict', 'inconclusive');
  });

  test('sin diferencia significativa lo dice; una cifra ausente en un grupo no se dibuja como cero', async ({ context, page }) => {
    const state = await go(context);
    withResults(state, uid(4), results({ significant: false, groups: { treatment: group({ conversion: null, revenue: null, revenue_per_person: null }), control: group({ size: 100 }) }, lift: { conversion_points: null, conversion_relative: null, revenue_per_person: null } }));
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(page.locator('[data-verdict]')).toContainText('No hay una diferencia significativa');
    await expect(group2(page, 'treatment').locator('td[data-label="Conversión"]')).toHaveText('Sin dato');
    await expect(group2(page, 'treatment').locator('td[data-label="Ingresos"]')).toHaveText('Sin dato');
    await expect(metric(page, 'lift-conversion').locator('strong')).toHaveText('Sin dato');
    await expect(metric(page, 'lift-revenue').locator('strong')).toHaveText('Sin dato');
  });

  test('el costo y el retorno aparecen solo si el servidor los trae', async ({ context, page }) => {
    const state = await go(context);
    withResults(state, uid(4), results({ cost_minor: 15000000, roas_milli: 2500 }));
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(metric(page, 'cost').locator('strong')).toContainText(/150\.000/);
    await expect(metric(page, 'roas').locator('strong')).toContainText('2,5 veces el costo');
    withResults(state, uid(4), results({ cost_minor: null, roas_milli: null }));
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results]');
    await expect(metric(page, 'cost').locator('strong')).toHaveText('Sin dato');
  });

  test('una campaña sin audiencia armada y sin personas por estado dice «Sin dato»', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/' + uid(1), undefined, '[data-summary]');
    await expect(page.locator('[data-state-text]')).toHaveText('Borrador');
    await expect(metric(page, 'audience').locator('strong')).toHaveText('Sin dato');
    await expect(metric(page, 'audience')).toContainText('todavía no se armó');
    await expect(page.locator('[data-no-members]')).toBeVisible();
    await expect(page.locator('[data-metric]:not([data-missing="true"])')).toHaveCount(0);
  });

  test('un 404 de los resultados (ruta sin conectar) lo dice con «Reintentar» y el envío sigue visible', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/campanas/' + uid(4), undefined, '[data-summary]');
    await expect(page.locator('[data-results-error]')).toContainText('todavía no entrega los resultados frente al grupo de control');
    await expect(page.locator('[data-results]')).toHaveCount(0);
    await expect(metric(page, 'sent').locator('strong')).toHaveText('24');
    await shot(page, info, 'adm17-1440-error-404');
    await page.locator('[data-retry-results]').click();
    await expect(page.locator('[data-results-error]')).toBeVisible();
    withResults(state, uid(4), results());
    await page.locator('[data-retry-results]').click();
    await expect(page.locator('[data-results]')).toBeVisible();
    await expect(page.locator('[data-results-error]')).toHaveCount(0);
  });

  test('una campaña inexistente y un error del servidor se explican; este último con «Reintentar»', async ({ context, page }) => {
    const state = await go(context);
    await open(page, '#/campanas/00000000-0000-4000-8000-000000009999', undefined, '[data-missing-campaign]');
    await expect(page.locator('[data-missing-campaign]')).toContainText('No se encontró esta campaña en este equipo');
    await expect(page.locator('[data-missing-campaign] [data-retry]')).toBeVisible();
    state.status['campaigns/' + uid(4)] = { status: 500, once: true };
    await open(page, '#/campanas/' + uid(4), undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('No se pudo cargar la campaña');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-summary]')).toBeVisible();
    await expect(page.locator('[data-error]')).toHaveCount(0);
  });

  test('pausar no existe y la pantalla lo dice; detener cancela con confirmación, versión y clave, y no se repite', async ({ context, page }, info) => {
    const state = await go(context, { delay: 120 });
    await open(page, '#/campanas/' + uid(3), undefined, '[data-summary]');
    await expect(page.locator('[data-pause-note]')).toContainText('Pausar no está disponible');
    await expect(page.getByRole('button', { name: /^Pausar|Reanudar/ })).toHaveCount(0);
    await page.locator('[data-stop]').click();
    await expect(page.locator('[data-keep]')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('[data-stop]')).toBeFocused();
    expect(writes(state, '/cancel')).toHaveLength(0);
    await page.locator('[data-stop]').click();
    await page.locator('[data-confirm-go]').dblclick();
    await expect(status(page)).toHaveText('Campaña detenida. Los envíos pendientes no saldrán (40 contactos cancelados).');
    const sent = writes(state, '/cancel');
    expect(sent).toHaveLength(1);
    expect(sent[0].body).toEqual({ version: 3 });
    expect(sent[0].key).toMatch(UUID);
    expect(sent[0].nonce).toBe('fixture-nonce');
    await expect(page.locator('[data-state-text]')).toHaveText('Cancelada');
    await expect(page.locator('[data-stop]')).toHaveCount(0);
    await expect(page.locator('[data-stop-off]')).toContainText('ya está cancelada');
    await shot(page, info, 'adm17-1440-detenida');
  });

  test('detener: un 409 recupera el estado y un 503 avisa sin perder la pantalla', async ({ context, page }) => {
    const state = await go(context);
    await open(page, '#/campanas/' + uid(2), undefined, '[data-summary]');
    state.status['POST campaigns/' + uid(2) + '/cancel'] = { status: 503, once: true };
    await page.locator('[data-stop]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toHaveText('No se pudo detener la campaña. Puedes reintentar.');
    await expect(page.locator('[data-stop]')).toBeVisible();
    state.campaigns.find((c) => c.id === uid(2)).version = 9;
    await page.locator('[data-stop]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toContainText('La campaña cambió mientras la mirabas.');
    await page.locator('[data-stop]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(page.locator('[data-state-text]')).toHaveText('Cancelada');
    const sent = writes(state, '/cancel');
    expect(sent[1].body).toEqual({ version: 2 });
    expect(sent[2].body).toEqual({ version: 9 });
  });

  test('terminadas y canceladas no ofrecen detener', async ({ context, page }) => {
    await go(context);
    await open(page, '#/campanas/' + uid(4), undefined, '[data-summary]');
    await expect(page.locator('[data-stop]')).toHaveCount(0);
    await expect(page.locator('[data-stop-off]')).toContainText('ya está terminada');
    await open(page, '#/campanas/' + uid(5), undefined, '[data-summary]');
    await expect(page.locator('[data-stop]')).toHaveCount(0);
  });

  test('permiso retirado y sesión vencida retiran los resultados; sin permiso la ruta no abre', async ({ context, page }) => {
    const state = await go(context);
    state.status['campaigns/' + uid(4)] = { status: 403 };
    await open(page, '#/campanas/' + uid(4), undefined, '[data-results-view]');
    await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
    await expect(page.locator('[data-summary]')).toHaveCount(0);
    state.status['campaigns/' + uid(4)] = { status: 401 };
    await open(page, '#/campanas/' + uid(4), undefined, '.bsc-app__state');
    await expect(page.getByText('Sesión vencida')).toBeVisible();
    await go(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '.bsc-app__view, .bsc-app__state');
    await page.evaluate((id) => { window.location.hash = '#/campanas/' + id; }, uid(4));
    await expect(page.getByText('No tienes permiso para ver esta sección.')).toBeVisible();
  });

  test('un texto del servidor con marcas HTML se ve como texto', async ({ context, page }) => {
    const state = await go(context);
    state.campaigns.find((c) => c.id === uid(4)).name = EVIL;
    state.campaigns.find((c) => c.id === uid(4)).segment = { kind: EVIL, days: 3 };
    state.campaigns.find((c) => c.id === uid(4)).channel = EVIL;
    await open(page, '#/campanas/' + uid(4), undefined, '[data-summary]');
    await expect(page.locator('[data-summary] h2')).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-view] img')).toHaveCount(0);
    await expect(page.locator('[data-summary]')).toContainText('Segmento desconocido');
    await expect(page.locator('[data-summary]')).toContainText('Canal desconocido');
  });

  test('en 390 px no hay desborde y la comparación se lee como tarjetas', async ({ context, page }, info) => {
    await go(context);
    await open(page, '#/campanas/' + uid(4), { width: 390, height: 844 }, '[data-results]');
    expect(await overflow(page)).toBe(0);
    await expect(group2(page, 'treatment').locator('td').first()).toBeVisible();
    await shot(page, info, 'adm17-390-resultados');
    await open(page, '#/campanas/' + uid(3), { width: 390, height: 844 }, '[data-summary]');
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'adm17-390-sin-resultados');
  });
});
