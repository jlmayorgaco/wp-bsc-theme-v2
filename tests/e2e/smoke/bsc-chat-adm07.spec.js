const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Campañas (lista y ciclo de vida) dentro de la aplicación de Chat BSC en wp-admin (ADM07).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM07_SHOTS || '';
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

test.describe('Campañas en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('Campañas vive en #/campanas sin recargar, con el foco en el título y la entrada en la navegación', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/inicio', undefined, '.bsc-app__view, .bsc-app__state');
    await page.evaluate(() => { window.__marca = 'viva'; });
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.getByRole('link', { name: 'Campañas', exact: true }).click();
    expect(await hash(page)).toBe('#/campanas');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page).toHaveTitle(/^Campañas ‹ Chat BSC/);
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await page.goBack();
    expect(await hash(page)).toBe('#/inicio');
  });

  test('sin el permiso de seguimiento, la sección no se ofrece y la ruta directa dice que no hay acceso', async ({ context, page }) => {
    const state = await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, '#/inicio', undefined, '.bsc-app__view, .bsc-app__state');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Campañas', exact: true })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await page.evaluate(() => { window.location.hash = '#/campanas'; });
    await expect(page.getByText('No tienes permiso para ver esta sección.')).toBeVisible();
    expect(reads(state)).toHaveLength(0);
  });

  test('la lista muestra nombre, segmento, estado, canal, audiencia y próxima salida, con las acciones de cada estado', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await expect(rows(page)).toHaveCount(5);
    expect(reads(state)[0].query.get('limit')).toBe('50');
    expect(reads(state)[0].query.has('status')).toBe(false);
    await expect(row(page, 1)).toContainText('Reposición de verano');
    await expect(row(page, 1)).toContainText('Sin comprar · 60 días');
    await expect(row(page, 1)).toContainText('Borrador');
    await expect(row(page, 1)).toContainText('WhatsApp');
    await expect(row(page, 1)).toContainText('Sin armar');
    await expect(row(page, 2)).toContainText('Lista para programar');
    await expect(row(page, 2)).toContainText('12 personas');
    await expect(row(page, 3)).toContainText('Programada');
    await expect(row(page, 3)).toContainText('40 personas');
    await expect(row(page, 3)).toContainText('feb');
    await expect(row(page, 4)).toContainText('Terminada');
    await expect(row(page, 5)).toContainText('Cancelada');
    // Un estado cerrado no tiene más acciones que el detalle, y ninguna se ofrece sin que el contrato la exponga.
    await expect(row(page, 1).locator('button')).toHaveCount(3);
    for (const flag of ['data-detail', 'data-audience', 'data-cancel']) await expect(row(page, 1).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await expect(row(page, 2).locator('button')).toHaveCount(4);
    for (const flag of ['data-detail', 'data-audience', 'data-schedule', 'data-cancel']) await expect(row(page, 2).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await expect(row(page, 3).locator('button')).toHaveCount(2);
    for (const flag of ['data-detail', 'data-cancel']) await expect(row(page, 3).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await expect(row(page, 4).locator('button')).toHaveCount(1);
    for (const flag of ['data-detail']) await expect(row(page, 4).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await expect(row(page, 5).locator('button')).toHaveCount(1);
    for (const flag of ['data-detail']) await expect(row(page, 5).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await expect(page.getByRole('button', { name: /Pausar|Reanudar|Duplicar|Archivar|Editar/ })).toHaveCount(0);
    await expect(row(page, 5).locator('td[data-label="Próxima salida"]')).toHaveText('—');
    await shot(page, info, 'adm07-1440-lista');
    expect(await overflow(page)).toBe(0);
  });

  test('el estado se pide al servidor y un filtro sin resultados lo dice', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await page.locator('[data-state-filter]').selectOption('scheduled');
    await expect(rows(page)).toHaveCount(1);
    expect(reads(state).at(-1).query.get('status')).toBe('scheduled');
    state.campaigns.splice(0, state.campaigns.length);
    await page.locator('[data-state-filter]').selectOption('draft');
    await expect(page.getByText('No hay campañas con este estado.')).toBeVisible();
    await expect(page.locator('[data-builder-link]')).toHaveCount(0);
  });

  test('armar la audiencia envía versión y clave, deja la campaña lista y el estado persiste al recargar', async ({ context, page }) => {
    const state = await serve(context, { delay: 120 });
    await open(page, '#/campanas', undefined, '[data-list]');
    await row(page, 1).locator('[data-audience]').dblclick();
    await expect(status(page)).toHaveText('Audiencia armada: 17 personas.');
    const sent = writes(state, '/audience');
    expect(sent).toHaveLength(1);
    expect(sent[0].body).toEqual({ version: 1 });
    expect(sent[0].key).toMatch(UUID);
    expect(sent[0].nonce).toBe('fixture-nonce');
    await expect(row(page, 1)).toContainText('Lista para programar');
    await expect(row(page, 1)).toContainText('17 personas');
    await page.reload();
    await expect(row(page, 1)).toContainText('Lista para programar');
  });

  test('programar pide confirmación, dice cuántas quedaron fuera y persiste tras recargar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await row(page, 2).locator('[data-schedule]').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.locator('[data-keep]')).toBeFocused();
    await expect(page.getByRole('dialog')).toContainText('12 personas');
    await shot(page, info, 'adm07-1440-programar');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row(page, 2).locator('[data-schedule]')).toBeFocused();
    expect(writes(state, '/schedule')).toHaveLength(0);
    await row(page, 2).locator('[data-schedule]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toHaveText('Campaña programada: 9 personas. Quedaron fuera: 2 sin autorización vigente, 1 compraron después.');
    expect(writes(state, '/schedule')[0].body).toEqual({ version: 2 });
    await expect(row(page, 2)).toContainText('Programada');
    await expect(row(page, 2).locator('button')).toHaveCount(2);
    for (const flag of ['data-detail', 'data-cancel']) await expect(row(page, 2).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await page.reload();
    await expect(row(page, 2)).toContainText('Programada');
  });

  test('cancelar una campaña programada pide confirmación, no se repite con doble clic y persiste', async ({ context, page }) => {
    const state = await serve(context, { delay: 120 });
    await open(page, '#/campanas', undefined, '[data-list]');
    await row(page, 3).locator('[data-cancel]').click();
    await expect(page.locator('[data-keep]')).toBeFocused();
    await page.locator('[data-keep]').click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    expect(writes(state, '/cancel')).toHaveLength(0);
    await row(page, 3).locator('[data-cancel]').click();
    await page.locator('[data-confirm-go]').dblclick();
    await expect(status(page)).toHaveText('Campaña cancelada. Los envíos pendientes no saldrán (40 contactos cancelados).');
    const sent = writes(state, '/cancel');
    expect(sent).toHaveLength(1);
    expect(sent[0].body).toEqual({ version: 3 });
    await expect(row(page, 3)).toContainText('Cancelada');
    await expect(row(page, 3).locator('button')).toHaveCount(1);
    for (const flag of ['data-detail']) await expect(row(page, 3).locator('[' + flag + ']')).toHaveAccessibleName(/.+/);
    await page.reload();
    await expect(row(page, 3)).toContainText('Cancelada');
  });

  test('un 503 reintenta con la misma clave y una respuesta perdida no repite el efecto', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    state.status['POST campaigns/' + uid(1) + '/audience'] = { status: 503, once: true };
    await row(page, 1).locator('[data-audience]').click();
    await expect(page.locator('[data-error]')).toContainText('No se pudo completar la acción. Puedes reintentar.');
    await page.locator('[data-retry]').click();
    await expect(status(page)).toHaveText('Audiencia armada: 17 personas.');
    const first = writes(state, '/audience');
    expect(first).toHaveLength(2);
    expect(first[1].key).toBe(first[0].key);
    // Respuesta perdida: el servidor aplicó, el cliente no la vio; repetir con la misma clave devuelve lo mismo.
    state.lose = '/cancel';
    await row(page, 3).locator('[data-cancel]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(page.locator('[data-error]')).toBeVisible();
    await page.locator('[data-retry]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toContainText('Campaña cancelada.');
    const cancels = writes(state, '/cancel');
    expect(cancels).toHaveLength(2);
    expect(cancels[1].key).toBe(cancels[0].key);
    expect(state.campaigns.find((c) => c.id === uid(3)).version).toBe(4);
  });

  test('un 409 recupera la lista vigente y avisa', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    state.campaigns.find((c) => c.id === uid(2)).version = 9;
    await row(page, 2).locator('[data-cancel]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(status(page)).toContainText('La campaña cambió mientras la mirabas.');
    await expect(row(page, 2)).toContainText('Lista para programar');
    // Ahora que la lista trae la versión nueva, la acción sale.
    await row(page, 2).locator('[data-cancel]').click();
    await page.locator('[data-confirm-go]').click();
    await expect(row(page, 2)).toContainText('Cancelada');
  });

  test('un 404 de la lista (rutas sin conectar) muestra el error con «Reintentar» y se recupera', async ({ context, page }, info) => {
    const state = await serve(context);
    state.status.campaigns = { status: 404 };
    await open(page, '#/campanas', undefined, '[data-error]');
    await expect(page.locator('[data-error]')).toContainText('No se pudieron cargar las campañas. Puedes reintentar.');
    await expect(page.locator('[data-list]')).toHaveCount(0);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await shot(page, info, 'adm07-1440-error-404');
    await page.locator('[data-retry]').click();
    await expect(page.locator('[data-error]')).toBeVisible();
    delete state.status.campaigns;
    await page.locator('[data-retry]').focus();
    await page.keyboard.press('Enter');
    await expect(rows(page)).toHaveCount(5);
    await expect(page.locator('[data-error]')).toHaveCount(0);
  });

  test('sin red: error recuperable; permiso retirado y sesión vencida retiran los datos', async ({ context, page }) => {
    const state = await serve(context);
    state.down = true;
    await open(page, '#/campanas', undefined, '[data-error]');
    state.down = false;
    await page.locator('[data-retry]').click();
    await expect(rows(page)).toHaveCount(5);
    state.status.campaigns = { status: 403 };
    await page.locator('[data-state-filter]').selectOption('draft');
    await expect(page.getByText('Tu permiso de seguimiento fue retirado.')).toBeVisible();
    await expect(page.locator('[data-list]')).toHaveCount(0);
    state.status.campaigns = { status: 401 };
    await open(page, '#/campanas', undefined, '.bsc-app__state');
    await expect(page.getByText('Sesión vencida')).toBeVisible();
  });

  test('sin campañas, la lista lo explica y ofrece el constructor', async ({ context, page }, info) => {
    await serve(context, { campaigns: [] });
    await open(page, '#/campanas', undefined, '[data-empty]');
    await expect(page.locator('[data-empty]')).toContainText('Todavía no hay campañas.');
    await page.locator('[data-builder-link]').click();
    expect(await hash(page)).toBe('#/campanas/nueva');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Nueva campaña');
    await expect(page.locator('[data-form]')).toBeVisible();
    await shot(page, info, 'adm07-1440-vacio-constructor');
    await page.locator('[data-back]').click();
    expect(await hash(page)).toBe('#/campanas');
  });

  test('el detalle abre con el conteo de la audiencia, devuelve el foco y se cierra con Escape', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/campanas', undefined, '[data-list]');
    await row(page, 3).locator('[data-detail]').click();
    await expect(page.getByRole('dialog')).toContainText('Compraron el sérum');
    await expect(page.locator('[data-close]')).toBeFocused();
    await expect(page.locator('[data-members]')).toContainText('Programadas');
    await expect(page.locator('[data-members]')).toContainText('38');
    await expect(page.locator('[data-members]')).toContainText('Fuera');
    await shot(page, info, 'adm07-1440-detalle');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(row(page, 3).locator('[data-detail]')).toBeFocused();
    state.status['campaigns/' + uid(4)] = { status: 503 };
    await row(page, 4).locator('[data-detail]').click();
    await expect(page.locator('[data-detail-error]')).toBeVisible();
  });

  test('un texto con marcas HTML del servidor se ve como texto', async ({ context, page }) => {
    const state = await serve(context);
    state.campaigns[0].name = EVIL;
    state.campaigns[0].body = EVIL;
    state.campaigns[0].segment = { kind: EVIL, days: 3 };
    state.campaigns[0].channel = EVIL;
    state.campaigns[0].state = EVIL;
    await open(page, '#/campanas', undefined, '[data-list]');
    await row(page, 1).locator('[data-detail]').click();
    await expect(page.getByRole('dialog')).toContainText('<img src=x');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-view] img')).toHaveCount(0);
    await expect(row(page, 1)).toContainText('Segmento desconocido');
    await expect(row(page, 1)).toContainText('Canal desconocido');
  });

  test('en 390 px no hay desborde, las filas son tarjetas y se captura', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/campanas', { width: 390, height: 844 }, '[data-list]');
    expect(await overflow(page)).toBe(0);
    await expect(row(page, 2).locator('[data-schedule]')).toBeVisible();
    const box = await row(page, 2).locator('[data-schedule]').boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(32);
    await shot(page, info, 'adm07-390-lista');
    await row(page, 2).locator('[data-schedule]').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    expect(await overflow(page)).toBe(0);
    await shot(page, info, 'adm07-390-programar');
  });
});
