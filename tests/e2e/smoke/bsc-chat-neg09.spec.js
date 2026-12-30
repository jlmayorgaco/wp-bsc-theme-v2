const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Demanda perdida y objeciones dentro de la aplicación de Chat BSC en wp-admin (NEG09).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_NEG09_SHOTS || '';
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
// Servidor sintético de NEG09: GET demand/lost y GET demand/objections, con permiso bsc_chat_monitor.
const day = (text) => Date.parse(text + 'T00:00:00Z');
const iso = (ms) => new Date(ms).toISOString().slice(0, 10);
function windows(from, until, days) {
  const out = [];
  for (let start = day(from); start < day(until); start += days * 86400000) out.push([iso(start), iso(Math.min(start + days * 86400000, day(until)))]);
  return out;
}
const when = (from, until) => ({ from, until, timezone: 'America/Bogota' });
// Cada posición tiene un caso distinto: 0 sin datos, 1 con ocultos, 2 cero real, 3 suprimido, el resto normal; el último, muestra pequeña.
function lostPeriod(index, last, [from, until], channel, sku = 'p100') {
  const base = { period: { ...when(from, until), days: 7, partial: false }, channels: channel ? [channel] : ['instagram', 'whatsapp'], freshness: { newest_fact_at: '2026-12-20 14:00:00.000000', stale: false }, hidden: 0, lower_bound: false, small: false };
  const items = (list) => list.map(([id, missed, asked], i, all) => ({ sku: id, missed, asked, share_milli: Math.round((1000 * missed) / all.reduce((t, r) => t + r[1], 0)) }));
  if (index === 0) return { ...base, status: 'no_data', total: null, items: [] };
  if (index === 2) return { ...base, status: 'none_missed', total: 0, items: [] };
  if (index === 3) return { ...base, status: 'suppressed', total: null, hidden: 2, items: [] };
  if (index === last && last > 3) return { ...base, status: 'ok', total: 4, small: true, items: items([[sku, 3, 1], ['v301', 1, 0]]) };
  const factor = channel === 'whatsapp' ? 1 : 2;
  return { ...base, status: 'ok', total: 23 * factor, hidden: index === 1 ? 2 : 0, lower_bound: index === 1, items: items([[sku, 14 * factor, 6], ['p200', 9 * factor, 2]]) };
}
function objectionPeriod(index, last, [from, until]) {
  const base = { period: when(from, until), episodes: 80, immature: 4, rejected: 0, small: false };
  if (index === 0) return { ...base, status: 'no_data', episodes: 0, topics: [] };
  if (index === 2) return { ...base, status: 'no_labels', episodes: 12, topics: [] };
  const topics = [
    { topic: 'price', episodes: 17, converted: 5, converted_milli: 294, hidden_versions: 0 },
    { topic: 'shipping', episodes: 12, converted: 6, converted_milli: 500, hidden_versions: 0 },
    { topic: 'stock', episodes: null, converted: null, converted_milli: null, hidden_versions: 2 },
  ];
  if (index === last && last > 3) return { ...base, status: 'ok', small: true, rejected: 1, topics };
  return { ...base, status: 'ok', topics: topics.map((t) => (t.episodes === null ? t : { ...t, episodes: t.episodes + 30, converted: t.converted + 10 })) };
}

async function serve(context, over = {}) {
  const state = { caps: ADMIN, calls: [], status: {}, delay: 0, sku: 'p100', ...over };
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
    const call = { endpoint, method: (req.headers()['x-http-method-override'] || req.method()).toUpperCase(), query: url.searchParams };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    const json = (code, data) => route.fulfill({ status: code, json: data });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const fail = state.status[endpoint];
    if (fail) {
      if (fail.once) delete state.status[endpoint];
      return json(fail.status || fail, {});
    }
    if (endpoint === 'demand/lost' || endpoint === 'demand/objections') {
      if (!state.caps.includes('bsc_chat_monitor')) return json(403, {});
      const from = url.searchParams.get('from');
      const until = url.searchParams.get('until');
      const days = Number(url.searchParams.get('days'));
      const channel = url.searchParams.get('channel');
      const ok = /^\d{4}-\d{2}-\d{2}$/.test(from || '') && /^\d{4}-\d{2}-\d{2}$/.test(until || '') && days >= 1 && days <= 92 && day(until) > day(from) && (!channel || (endpoint === 'demand/lost' && ['whatsapp', 'instagram'].includes(channel)));
      if (!ok) return json(400, {});
      const list = windows(from, until, days);
      const last = list.length - 1;
      return json(200, { periods: list.map((w, i) => (endpoint === 'demand/lost' ? lostPeriod(i, last, w, channel, state.sku) : objectionPeriod(i, last, w))) });
    }
    return json(404, {});
  });
  return state;
}

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '[data-view="demand"]') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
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

const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const hash = (page) => page.evaluate(() => window.location.hash);
const asked = (state, endpoint) => state.calls.filter((call) => call.endpoint === endpoint);
const periodRow = (page, index) => page.locator('[data-table="periods"] tbody tr').nth(index);
const demandPath = '#/reportes/demanda';
// 35 días con períodos de 7: cinco períodos (0 sin datos, 1 con ocultos, 2 cero real/sin etiquetas, 3 suprimido, 4 muestra pequeña).

test.describe('Demanda perdida y objeciones en la aplicación de Chat BSC', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('Reportes enlaza a la pantalla y esta abre con el título enfocado y una sola petición por parte', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/reportes', undefined, '[data-to-demand]');
    await page.locator('[data-to-demand]').click();
    expect(await hash(page)).toBe(demandPath);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Demanda perdida y objeciones');
    await expect(page.locator('[data-report="demand"]')).toBeVisible();
    expect(asked(state, 'demand/lost')).toHaveLength(1);
    expect(asked(state, 'demand/objections')).toHaveLength(1);
    const query = asked(state, 'demand/lost')[0].query;
    expect(query.get('days')).toBe('7');
    expect(query.has('channel')).toBe(false);
    await page.locator('[data-back]').click();
    expect(await hash(page)).toBe('#/reportes');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campañas');
    await shot(page, info, 'neg09-1440-reportes-enlace');
  });

  test('varias consultas por un producto agotado salen agrupadas con su cuenta', async ({ context, page }, info) => {
    await serve(context);
    await open(page, demandPath);
    await expect(page.locator('[data-table="periods"]')).toBeVisible();
    await page.locator('[data-pick="1"]').click();
    const lost = page.locator('[data-table="lost"] [data-sku="p100"]');
    await expect(lost.locator('th')).toHaveText('Producto 100');
    await expect(lost.locator('td').nth(0)).toContainText('28');
    await expect(lost.locator('td').nth(1)).toContainText('6');
    await expect(page.locator('[data-table="lost"] [data-sku="p200"] td').first()).toContainText('18');
    await expect(page.locator('[data-table="lost"] tbody tr')).toHaveCount(2);
    await expect(page.locator('[data-table="lost"] caption')).toContainText('chats distintos, no mensajes');
    await shot(page, info, 'neg09-1440-demanda');
  });

  test('un período sin datos es «Sin dato» y nunca 0; el cero real sí es 0; lo suprimido es «Oculto»', async ({ context, page }) => {
    await serve(context);
    await open(page, demandPath);
    await expect(periodRow(page, 0).locator('td').nth(0)).toContainText('Sin dato');
    await expect(periodRow(page, 0).locator('td').nth(0)).not.toHaveText(/^0$/);
    await expect(periodRow(page, 0).locator('td').nth(1)).toContainText('Sin dato');
    await expect(periodRow(page, 2).locator('td').nth(0).locator('.bsc-rep__value')).toHaveText('0');
    await expect(periodRow(page, 2).locator('td').nth(0).locator('.bsc-rep__value')).toHaveAttribute('data-missing', 'false');
    await expect(periodRow(page, 3).locator('td').nth(0)).toContainText('Oculto');
    await page.locator('[data-pick="0"]').click();
    await expect(page.locator('[data-detail="lost"] [data-gap="no_data"]')).toBeVisible();
    await expect(page.locator('[data-detail="lost"] table')).toHaveCount(0);
    await page.locator('[data-pick="2"]').click();
    await expect(page.locator('[data-detail="lost"] [data-gap="none_missed"]')).toBeVisible();
    await expect(page.locator('[data-detail="objections"] [data-gap="no_labels"]')).toBeVisible();
    await page.locator('[data-pick="3"]').click();
    await expect(page.locator('[data-detail="lost"] [data-gap="suppressed"]')).toBeVisible();
  });

  test('con productos ocultos el total es «N o más» y se avisa; una muestra pequeña se indica', async ({ context, page }) => {
    await serve(context);
    await open(page, demandPath);
    await expect(periodRow(page, 1).locator('td').nth(0)).toContainText('46 o más');
    await page.locator('[data-pick="1"]').click();
    await expect(page.locator('[data-detail="lost"] [data-note="hidden"]')).toContainText('2 producto(s)');
    await expect(periodRow(page, 4).locator('[data-small]').first()).toContainText('muestra pequeña');
    await page.locator('[data-pick="4"]').click();
    await expect(page.locator('[data-detail="lost"] [data-note="small"]')).toBeVisible();
    await expect(page.locator('[data-detail="objections"] [data-note="small"]')).toBeVisible();
    await expect(page.locator('[data-detail="objections"] [data-note="rejected"]')).toContainText('1 etiqueta');
  });

  test('objeciones por tema: conteo, pedidos y proporción; el tema con versión oculta es «Oculto»', async ({ context, page }, info) => {
    await serve(context);
    await open(page, demandPath);
    await page.locator('[data-pick="1"]').click();
    const price = page.locator('[data-table="objections"] [data-topic="price"]');
    await expect(price.locator('th')).toHaveText('Precio');
    await expect(price.locator('td').nth(0)).toContainText('47');
    await expect(price.locator('td').nth(1)).toContainText('15');
    await expect(price.locator('td').nth(2)).toContainText('29,4 %');
    const stock = page.locator('[data-table="objections"] [data-topic="stock"]');
    for (let i = 0; i < 3; i += 1) await expect(stock.locator('td').nth(i)).toHaveText('Oculto');
    await expect(page.getByText('clínica')).toHaveCount(0);
    await shot(page, info, 'neg09-1440-objeciones');
  });

  test('el canal se pide solo a demanda perdida; las objeciones no lo llevan', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, demandPath);
    await expect(page.locator('[data-table="periods"]')).toBeVisible();
    await page.locator('input[name="channel"][value="whatsapp"]').check();
    await expect(page.locator('[data-status]')).toHaveText('');
    await expect.poll(() => asked(state, 'demand/lost').length).toBe(2);
    expect(asked(state, 'demand/lost')[1].query.get('channel')).toBe('whatsapp');
    expect(asked(state, 'demand/objections')[1].query.has('channel')).toBe(false);
    await page.locator('[data-pick="1"]').click();
    await expect(page.locator('[data-table="lost"] [data-sku="p100"] td').first()).toContainText('14');
    await page.locator('input[name="span"][value="14"]').check();
    await expect.poll(() => asked(state, 'demand/lost').length).toBe(3);
    expect(asked(state, 'demand/lost')[2].query.get('days')).toBe('14');
    await expect(page.locator('[data-table="periods"] tbody tr')).toHaveCount(3);
  });

  test('un período inválido no pide nada y lo dice; demasiados períodos también', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, demandPath);
    await expect(page.locator('[data-table="periods"]')).toBeVisible();
    const before = asked(state, 'demand/lost').length;
    await page.locator('[data-until]').fill('2020-01-01');
    await expect(page.locator('[data-period-error]')).toContainText('posterior');
    await page.locator('[data-from]').fill('2026-01-01');
    await page.locator('[data-until]').fill('2026-04-03');
    await expect(page.locator('[data-period-error]')).toContainText('más de 13 períodos');
    await expect(page.locator('[data-table="periods"]')).toHaveCount(0);
    expect(asked(state, 'demand/lost').length).toBe(before);
    await page.locator('input[name="span"][value="14"]').check();
    await expect(page.locator('[data-period-error]')).toHaveCount(0);
    await expect(page.locator('[data-table="periods"]')).toBeVisible();
  });

  test('si una parte da 404 se dice y se puede reintentar; la otra parte sigue visible', async ({ context, page }, info) => {
    const state = await serve(context, { status: { 'demand/lost': { status: 404, once: true } } });
    await open(page, demandPath);
    await expect(page.locator('[data-error="lost"]')).toContainText('todavía no tiene activa');
    await expect(page.locator('[data-error="objections"]')).toHaveCount(0);
    await expect(page.locator('[data-detail="objections"]')).toBeVisible();
    await expect(page.locator('[data-detail="lost"]')).toHaveCount(0);
    await shot(page, info, 'neg09-1440-error-404');
    await page.locator('[data-retry="lost"]').click();
    await expect(page.locator('[data-error]')).toHaveCount(0);
    await expect(page.locator('[data-detail="lost"]')).toBeVisible();
    expect(asked(state, 'demand/lost')).toHaveLength(2);
  });

  test('sin conexión con ambas partes cae a dos avisos con «Reintentar»', async ({ context, page }) => {
    await serve(context, { status: { 'demand/lost': 500, 'demand/objections': 500 } });
    await open(page, demandPath);
    await expect(page.locator('[data-retry]')).toHaveCount(2);
    await expect(page.locator('[data-report="demand"]')).toHaveCount(0);
  });

  test('sin permiso la pantalla lo dice y no muestra cifras', async ({ context, page }) => {
    await serve(context, { status: { 'demand/lost': 403 } });
    await open(page, demandPath, undefined, '[data-view="demand"]');
    await expect(page.locator('[data-table]')).toHaveCount(0);
    await expect(page.locator('[data-view="demand"]')).toContainText(/permiso/i);
  });

  test('un identificador raro del servidor entra como texto y no se interpreta', async ({ context, page }) => {
    await serve(context, { sku: EVIL });
    await open(page, demandPath);
    await page.locator('[data-pick="1"]').click();
    await expect(page.locator('[data-table="lost"]')).toContainText('Producto sin identificar');
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
    await expect(page.locator('[data-table="lost"] img')).toHaveCount(0);
  });

  test('con teclado: los botones «Ver» se alcanzan, marcan el período con aria-pressed', async ({ context, page }) => {
    await serve(context);
    await open(page, demandPath);
    const pick = page.locator('[data-pick="1"]');
    await pick.focus();
    await page.keyboard.press('Enter');
    await expect(pick).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-pick="4"]')).toHaveAttribute('aria-pressed', 'false');
    await expect(periodRow(page, 1)).toHaveAttribute('aria-current', 'true');
  });

  for (const [name, width] of [['320', 320], ['390', 390], ['1536', 1536]]) {
    test('a ' + name + ' px no hay desborde horizontal y se lee completo', async ({ context, page }, info) => {
      await serve(context);
      await open(page, demandPath, { width, height: 900 });
      await expect(page.locator('[data-table="periods"]')).toBeVisible();
      await page.locator('[data-pick="1"]').click();
      await expect(page.locator('[data-table="objections"]')).toBeVisible();
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      await shot(page, info, 'neg09-' + name + '-demanda');
    });
  }
});
