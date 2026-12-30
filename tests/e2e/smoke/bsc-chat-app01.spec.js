const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Aplicación de Chat BSC dentro de wp-admin (APP01).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y el resultado se sirve dentro de una carcasa de
// wp-admin hecha con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y
// `wp-api-fetch`. El servidor REST es sintético. Necesita la instalación de WordPress que contiene este tema
// (o BSC_WP_ROOT) y PHP 8.2 con mbstring (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
// Si se define, las capturas se guardan también en disco (evidencia). Sin datos reales.
const shots = process.env.BSC_APP01_SHOTS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

// Dibuja con PHP la página de la aplicación, con una persona que tiene `caps`. Las vistas PHP anteriores se retiraron (APP05).
function render(kind, caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[3], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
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
  const result = spawnSync(php, ['-r', stub, plugin, kind, JSON.stringify(caps)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// Carcasa de wp-admin: barra superior, lateral (expandido o plegado) y área de contenido con las hojas reales de WordPress.
function adminPage(content, { folded = false, legacy = false, scripts = [], styles = [] } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css">${styles.map(s => `<link rel="stylesheet" href="/theme/assets/css/${s}">`).join('')}</head>
    <body class="wp-admin wp-core-ui no-js admin-color-modern ${folded ? 'folded' : ''} ${legacy ? 'bsc-chat-screen' : ''}">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}

function summary(over = {}) {
  return {
    mode: 'supervised',
    degraded: false,
    channels: [
      { channel: 'whatsapp', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 3, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 12, failed_jobs: 0 },
      { channel: 'instagram', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 5, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 0, failed_jobs: 0 }
    ],
    attention: { waiting: 3, oldest_seconds: 720, with_agent: 2 },
    spend: { spent_micro: 420000, cap_micro: 2000000, percent: 21, period: '2026-01-15' },
    alerts: [{ code: 'queue_lagging', severity: 'warning', channel: 'whatsapp', target: 'inbox' }],
    can_pause: true,
    ...over
  };
}

const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

// Sitio sintético: wp-admin (estáticos reales, páginas del módulo) y REST con estado. Todo cuelga de `context`, así dos pestañas comparten servidor.
async function serve(context, state = {}) {
  state.summary = state.summary || summary();
  state.control = state.control === undefined ? null : state.control; // null | status HTTP | 'abort'
  state.calls = state.calls || [];
  state.etag = state.etag === undefined ? '"v1"' : state.etag;
  state.caps = state.caps || ALL;
  state.folded = Boolean(state.folded);
  await context.route(ORIGIN + '/**', async route => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html', headers = {}) => route.fulfill({ status, body, contentType: type, headers });
    if (url.pathname === '/wp-admin/admin.php') {
      const slug = url.searchParams.get('page');
      if (slug === 'bsc-chat') {
        return send(200, adminPage(render('app', state.caps), {
          folded: state.folded,
          styles: ['app.css'],
          scripts: [...CORE_SCRIPTS.map(f => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>']
        }));
      }
      return send(200, adminPage(`<div class="wrap"><h1 data-legacy="${slug}">Vista PHP anterior</h1></div>`, { legacy: true }));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if (url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php') || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (url.pathname.startsWith('/wp-admin/')) return send(200, '<main></main>');
    // BSC_APP01_BUNDLE apunta a un app.js compilado aparte (PERF04); sin ella se usa el de assets.
    if (process.env.BSC_APP01_BUNDLE && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(process.env.BSC_APP01_BUNDLE), contentType: 'text/javascript' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const call = { endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], ifNoneMatch: req.headers()['if-none-match'], page: req.frame().page() };
    state.calls.push(call);
    if (endpoint === 'control') {
      if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
      if (state.control === 'abort') return route.abort('failed');
      if (state.control) return route.fulfill({ status: state.control, json: {} });
      if (state.etag && req.headers()['if-none-match'] === state.etag) return route.fulfill({ status: 304, headers: { ETag: state.etag } });
      return route.fulfill({ json: state.summary, headers: state.etag ? { ETag: state.etag } : {} });
    }
    if (endpoint === 'pause') {
      if (state.pause) return route.fulfill({ status: state.pause, json: {} });
      const item = state.summary.channels.find(c => c.channel === body.channel);
      if (!item || item.version !== body.version) return route.fulfill({ status: 409, json: {} });
      item.paused = body.paused; item.version++;
      item.state = body.paused ? 'paused' : 'active'; item.outbound = !body.paused;
      state.etag = '"v' + item.version + body.channel + '"';
      if (state.losePauseResponse) return route.abort('failed');
      return route.fulfill({ json: { id: '00000000-0000-4000-8000-000000000001', state: 'completed' } });
    }
    return send(404, '{}', 'application/json');
  });
  return state;
}

const controlCalls = state => state.calls.filter(c => c.endpoint === 'control');

async function open(page, state, { hash = '#/inicio', viewport = { width: 1440, height: 900 }, wait = true } = {}) {
  await page.setViewportSize(viewport);
  // Un salto que solo cambia el hash no recarga: se parte de una página en blanco para pedir la carcasa de nuevo.
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  if (wait) await expect(page.locator('#bsc-chat-app h1')).toBeVisible();
  return state;
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

async function hideTab(page, hidden) {
  await page.evaluate(value => {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (value ? 'hidden' : 'visible') });
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => value });
    document.dispatchEvent(new Event('visibilitychange'));
  }, hidden);
}

test.describe('aplicación de Chat BSC en wp-admin', () => {
  test('abre dentro de wp-admin con el lateral visible y pinta Inicio con paridad', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, state);
    await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await expect(page.locator('#wpadminbar')).toBeVisible();
    await expect(page.locator('#wpbody-content .wrap #bsc-chat-app')).toBeVisible();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Centro de control');
    await expect(page.locator('.bsc-app__pill')).toHaveText('Supervisado');
    await expect(page.locator('.bsc-app__queue')).toHaveText('3 en espera · 12 min');
    await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('Activo');
    await expect(page.locator('[data-channel-row="instagram"]')).toContainText('Activo');
    await expect(page.locator('.bsc-app__facts')).toContainText('12 min');
    await expect(page.locator('.bsc-app__spend')).toContainText('21 %');
    await expect(page.getByRole('list', { name: 'Requiere atención' })).toContainText('cola atrasada en WhatsApp');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Inicio', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.keyboard.press('Escape');
    await expect(page).toHaveTitle('Centro de control ‹ Chat BSC ‹ Sitio de prueba — WordPress');
    expect(await page.evaluate(() => document.querySelector('#bsc-chat-app').getAttribute('data-config'))).toBeNull();
    // Nada de secretos ni datos de clientas en el DOM.
    expect(await page.locator('#bsc-chat-app').innerText()).not.toMatch(/token|secret|clave|@|\+57/i);
    // La única petición REST de la vista es `control`, con el nonce de la sesión.
    expect(controlCalls(state)[0].nonce).toBe('fixture-nonce');
    expect(await page.locator('#bsc-chat-app [style]').count()).toBe(0);
    await shot(page, info, 'app-1440-inicio');
  });

  test('cambiar de sección no recarga; Atrás, Adelante y recargar restauran la vista; foco, título y aviso', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await page.evaluate(() => { window.__sinRecarga = 7; });
    const announce = page.locator('[data-announce]');

    await page.evaluate(() => { location.hash = '#/asistente/conocimiento'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await expect(page).toHaveTitle(/^Conocimiento del asistente ‹ Chat BSC/);
    await expect(announce).toContainText('Conocimiento del asistente, sección Asistente');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Asistente', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('link', { name: 'Conocimiento', exact: true })).toHaveAttribute('aria-current', 'page');
    expect(await page.evaluate(() => window.__sinRecarga)).toBe(7);

    await page.evaluate(() => { location.hash = '#/ajustes/proveedores'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/.+/);
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Ajustes', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.keyboard.press('Escape');

    await page.goBack();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
    await page.goBack();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Centro de control');
    await expect(page).toHaveTitle(/^Centro de control ‹ Chat BSC/);
    await page.goForward();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');
    expect(await page.evaluate(() => window.__sinRecarga)).toBe(7);

    // Recargar y abrir el enlace directo restauran la misma vista.
    await page.reload();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');
    expect(await page.evaluate(() => window.__sinRecarga)).toBeUndefined();
    const second = await context.newPage();
    await second.goto(APP_URL + '#/asistente/conocimiento');
    await expect(second.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');

    // Sin hash, quien tiene acceso entra directamente a su bandeja.
    await second.goto(APP_URL);
    await expect(second.getByRole('heading', { level: 1 })).toHaveText('Conversaciones');
    expect(new URL(second.url()).hash).toBe('#/conversaciones');
    await expect(second.locator('#adminmenuwrap')).toBeVisible();
    await expect(second.locator('#wpadminbar')).toBeVisible();
  });

  test('las pestañas del Asistente se quedan dentro de la aplicación (ya no hay vistas PHP)', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, state, { hash: '#/asistente/conocimiento' });
    const tabs = page.getByRole('navigation', { name: 'Pestañas de Asistente' });
    await expect(tabs.getByRole('link')).toHaveCount(5);
    await expect(tabs.getByRole('link', { name: 'Autonomía' })).toHaveAttribute('href', '#/asistente/autonomia');
    await expect(page.getByRole('link', { name: 'Conversaciones', exact: true })).toHaveAttribute('href', '#/conversaciones');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Inicio', exact: true })).toHaveAttribute('href', '#/inicio');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('link', { name: /^Abrir / })).toHaveCount(0);
    await shot(page, info, 'app-1440-asistente');
    await tabs.getByRole('link', { name: 'Autonomía' }).click();
    await expect(page).toHaveURL(/#\/asistente\/autonomia$/);
    await expect(page.locator('#bsc-chat-app')).toHaveCount(1);
  });

  test('el menú derecho cambia entre las secciones permitidas y conserva wp-admin sin recargar', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await page.evaluate(() => { window.__singleShell = document.querySelector('.bsc-app__bar'); });
    const menu = page.getByRole('button', { name: 'Más secciones de Chat BSC' });
    for (const name of ['Campañas', 'Ajustes', 'Equipo', 'Informes', 'Automatizaciones', 'Asistente', 'Conversaciones', 'Inicio']) {
      await menu.click();
      const target = page.locator('.bsc-conv__options').getByRole('link', { name, exact: true });
      const href = await target.getAttribute('href');
      await target.click();
      await expect.poll(() => page.evaluate(() => location.hash)).toBe(href);
      await expect(menu).toHaveAttribute('aria-expanded', 'false');
      await expect(page.locator('#adminmenuwrap')).toBeVisible();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(await page.evaluate(() => window.__singleShell === document.querySelector('.bsc-app__bar'))).toBe(true);
    }
  });

  test('teclado: orden lógico, foco de 2 px, objetivos de 44 px y diálogo de pausa con retorno de foco', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await page.locator('.bsc-app__brand').focus();
    const order = [];
    for (let i = 0; i < 5; i += 1) {
      await page.keyboard.press('Tab');
      order.push(await page.evaluate(() => (document.activeElement.className || document.activeElement.tagName).toString().split(' ')[0]));
    }
    expect(order).toEqual(['bsc-app__queue', 'bsc-app__button', 'bsc-conv__home', 'bsc-conv__trigger', expect.any(String)]);
    // Foco visible de 2 px en todo lo que se enfoca con teclado.
    await page.locator('.bsc-app__button--pause').focus();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    const ring = await page.evaluate(() => { const s = getComputedStyle(document.activeElement); return [s.outlineWidth, s.outlineStyle]; });
    expect(ring).toEqual(['2px', 'solid']);
    // Objetivos de al menos 44 px.
    for (const selector of ['.bsc-app__links a', '.bsc-app__button--pause', '.bsc-conv__nav button', '.bsc-conv__home', '.bsc-app__brand', '.bsc-app__queue']) {
      for (const box of await page.locator(selector).evaluateAll(els => els.filter(e => e.offsetParent !== null).map(e => e.getBoundingClientRect().height))) {
        expect(box, selector).toBeGreaterThanOrEqual(44);
      }
    }
    // Pausa con teclado: Enter abre, el foco entra al diálogo, Escape cierra y devuelve el foco al botón.
    await page.locator('.bsc-app__button--pause').focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Todos los canales')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.locator('.bsc-app__button--pause')).toBeFocused();
    expect(state.calls.filter(c => c.endpoint === 'pause')).toHaveLength(0);
  });

  test('pausa con confirmación, clave de idempotencia por canal y reflejo en cabecera y tarjetas', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.locator('[data-banner="notice"]')).toHaveText(/^Bot en pausa en WhatsApp e Instagram\./);
    const writes = state.calls.filter(c => c.endpoint === 'pause');
    expect(writes.map(w => w.body)).toEqual([
      { channel: 'whatsapp', version: 3, paused: true },
      { channel: 'instagram', version: 5, paused: true }
    ]);
    expect(writes.every(w => w.nonce === 'fixture-nonce' && UUID.test(w.key))).toBe(true);
    expect(new Set(writes.map(w => w.key)).size).toBe(2);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('En pausa');
    await expect(page.getByRole('button', { name: 'Reanudar bot' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Reanudar bot' })).toBeFocused();
    // Reanudar un solo canal desde su tarjeta.
    await page.getByRole('button', { name: 'Reanudar canal WhatsApp' }).click();
    await expect(page.getByRole('dialog').getByRole('heading', { name: 'Reanudar bot' })).toBeVisible();
    await page.getByRole('dialog').getByLabel('WhatsApp').check();
    await page.getByRole('button', { name: 'Confirmar reanudación' }).click();
    await expect(page.locator('[data-banner="notice"]')).toContainText('Canal WhatsApp reanudado.');
    expect(state.calls.filter(c => c.endpoint === 'pause').at(-1).body).toEqual({ channel: 'whatsapp', version: 4, paused: false });
  });

  test('si se pierde el acuse, comprueba el canal reanudado y evita repetir la acción', async ({ context, page }) => {
    const control = summary();
    for (const channel of control.channels) Object.assign(channel, { paused: true, state: 'paused', outbound: false });
    const state = await serve(context, { summary: control, losePauseResponse: true });
    await open(page, state);
    await page.getByRole('button', { name: 'Reanudar canal WhatsApp' }).click();
    const dialog = page.getByRole('dialog');
    const submit = dialog.getByRole('button', { name: 'Confirmar reanudación' });
    await submit.click();
    await expect(dialog).toContainText('WhatsApp ya está activo.');
    await expect(submit).toBeDisabled();
    await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('Activo');
    expect(state.calls.filter(c => c.endpoint === 'pause').map(c => c.body.channel)).toEqual(['whatsapp']);
  });

  test('conflicto y falta de permiso al pausar se explican y no dejan nada a medias', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    state.pause = 409;
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    await page.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.getByRole('dialog')).toContainText('El canal cambió o tiene incidencias pendientes de revisión. No se aplicó ningún cambio.');
    await expect(page.getByRole('button', { name: 'Confirmar pausa' })).toBeEnabled();
    state.pause = 403;
    await page.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.getByRole('dialog')).toContainText('No se pudo cambiar WhatsApp: sin permiso sobre ese canal.');
    await page.getByRole('button', { name: 'Cancelar' }).click();
    await expect(page.getByRole('dialog')).toBeHidden();
  });

  test('estados comunes: sin red, error recuperable, sesión vencida y permiso retirado', async ({ context, page }) => {
    const state = await serve(context);
    // Sin red en la primera lectura, y se recupera con Reintentar.
    state.control = 'abort';
    await open(page, state);
    await expect(page.locator('[data-state="offline"]')).toContainText('Sin conexión');
    state.control = null;
    await page.getByRole('button', { name: 'Reintentar ahora' }).click();
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    // Error del servidor: error recuperable.
    state.control = 500;
    await page.reload();
    await expect(page.locator('[data-state="error"]')).toContainText('No se pudo cargar el centro de control.');
    state.control = null;
    await page.getByRole('button', { name: 'Reintentar' }).click();
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    // Permiso retirado.
    state.control = 403;
    await page.reload();
    await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso de Chat BSC fue retirado.');
    await expect(page.locator('[data-channel-row]')).toHaveCount(0);
    // Sesión vencida, con el enlace para volver a entrar.
    state.control = 401;
    await page.reload();
    await expect(page.locator('[data-state="session"]')).toContainText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
    await expect(page.getByRole('link', { name: 'Iniciar sesión' })).toHaveAttribute('href', /wp-login\.php\?redirect_to=.*page%3Dbsc-chat/);
    // Un aviso de «sin red» del navegador también se anuncia.
    state.control = null;
    await page.reload();
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await page.evaluate(() => window.dispatchEvent(new Event('offline')));
    await expect(page.locator('[data-banner="offline"]')).toContainText('Sin conexión');
    await page.evaluate(() => window.dispatchEvent(new Event('online')));
    await expect(page.locator('[data-banner="offline"]')).toHaveCount(0);
  });

  test('una persona sin permiso no ve la sección y la URL directa muestra el estado de permiso', async ({ context, page }, info) => {
    const state = await serve(context, { caps: ['bsc_chat_read'] });
    await open(page, state);
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Asistente', exact: true })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Ajustes', exact: true })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('link', { name: 'Conversaciones', exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Pausar bot' })).toHaveCount(0);
    await page.evaluate(() => { location.hash = '#/asistente/conocimiento'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Sin acceso');
    await expect(page.locator('[data-state="forbidden"]')).toContainText('No tienes permiso para ver esta sección.');
    await expect(page).toHaveTitle(/^Sin acceso ‹ Chat BSC/);
    await page.getByRole('link', { name: 'Volver a Inicio' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Centro de control');
    await page.evaluate(() => { location.hash = '#/no-existe'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('No encontramos esta sección');
    await shot(page, info, 'app-1440-asesora');
  });

  test('live: consulta cada 2 s con ETag, retrocede ante errores y se detiene con 401/403', async ({ context, page }) => {
    const state = await serve(context);
    await page.clock.install();
    await open(page, state, { wait: false });
    await page.clock.runFor(50);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    expect(controlCalls(state)).toHaveLength(1);
    expect(controlCalls(state)[0].ifNoneMatch).toBeUndefined();
    await expect(page.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'leader');
    await page.clock.runFor(2100);
    await expect.poll(() => controlCalls(state).length).toBe(2);
    await page.clock.runFor(4100);
    await expect.poll(() => controlCalls(state).length).toBe(3);
    // Las lecturas siguientes son condicionales y el servidor responde 304 sin cambiar la pantalla.
    expect(controlCalls(state).slice(1).every(c => c.ifNoneMatch === '"v1"')).toBe(true);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    // Tras dos 304 pasan 8 s. El primer error cambia a la espera por fallos (4 s, 8 s).
    state.control = 500;
    await page.clock.runFor(8200);
    await expect.poll(() => controlCalls(state).length).toBe(4);
    await expect(page.locator('.bsc-app__status')).toHaveText('No se pudo actualizar. Se muestran los últimos datos.');
    await page.clock.runFor(3400);
    expect(controlCalls(state)).toHaveLength(4);
    await page.clock.runFor(800);
    await expect.poll(() => controlCalls(state).length).toBe(5);
    // Al volver el servicio se recupera sin intervención.
    state.control = null;
    await page.clock.runFor(7400);
    expect(controlCalls(state)).toHaveLength(5);
    await page.clock.runFor(800);
    await expect.poll(() => controlCalls(state).length).toBe(6);
    await expect(page.locator('.bsc-app__status')).toHaveText('');
    // Un 403 detiene las consultas hasta que la persona reintente.
    state.control = 403;
    await page.clock.runFor(3000);
    await expect(page.locator('[data-state="forbidden"]')).toBeVisible();
    const stopped = controlCalls(state).length;
    await page.clock.runFor(60000);
    expect(controlCalls(state)).toHaveLength(stopped);
  });

  test('live: sin cambios espacia 2 y 4 s (techo de PERF04), y vuelve a 2 s con actividad', async ({ context, page }) => {
    const state = await serve(context);
    await page.clock.install();
    await open(page, state, { wait: false });
    await page.clock.runFor(50);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    expect(controlCalls(state)).toHaveLength(1);
    // Cada espera se cuenta desde la lectura anterior: 2 s, 4 s y 4 s (el techo de PERF04). El margen absorbe el reloj simulado.
    let expected = 1;
    for (const wait of [2000, 4000, 4000, 4000, 4000]) {
      await page.clock.runFor(wait - 400);
      expect(controlCalls(state)).toHaveLength(expected);
      await page.clock.runFor(800);
      expected += 1;
      await expect.poll(() => controlCalls(state).length).toBe(expected);
    }
    // Una tecla de la persona devuelve la cadencia a 2 s sin esperar el techo.
    await page.keyboard.press('Shift');
    await page.clock.runFor(2100);
    await expect.poll(() => controlCalls(state).length).toBe(expected + 1);
    // Los cambios del servidor también reinician la escalera.
    state.etag = '"v2"';
    await page.clock.runFor(2100);
    await expect.poll(() => controlCalls(state).length).toBe(expected + 2);
    await page.clock.runFor(2100);
    await expect.poll(() => controlCalls(state).length).toBe(expected + 3);
  });

  test('live: pausada con la pestaña oculta y vuelve a consultar al mostrarse', async ({ context, page }) => {
    const state = await serve(context);
    await page.clock.install();
    await open(page, state, { wait: false });
    await page.clock.runFor(50);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await page.clock.runFor(3000);
    await expect.poll(() => controlCalls(state).length).toBe(2);
    await hideTab(page, true);
    await expect(page.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'paused');
    await page.clock.runFor(30000);
    expect(controlCalls(state)).toHaveLength(2);
    await hideTab(page, false);
    await page.clock.runFor(50);
    await expect.poll(() => controlCalls(state).length).toBe(3);
    await expect(page.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'leader');
  });

  test('live: una sola pestaña consulta y avisa a las demás', async ({ context, page }) => {
    const state = await serve(context);
    const other = await context.newPage();
    await page.clock.install();
    await other.clock.install();
    await open(page, state, { wait: false });
    await page.clock.runFor(50);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await open(other, state, { wait: false });
    await other.clock.runFor(50);
    // La segunda pestaña muestra los datos sin haber consultado.
    await expect(other.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    for (let i = 0; i < 7; i += 1) {
      await page.clock.runFor(1000);
      await other.clock.runFor(1000);
    }
    await expect(page.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'leader');
    await expect(other.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'follower');
    expect(controlCalls(state).filter(c => c.page === other)).toHaveLength(0);
    expect(controlCalls(state).filter(c => c.page === page).length).toBeGreaterThanOrEqual(3);
    // Un cambio que la líder lee llega a la otra pestaña.
    state.summary = summary({ attention: { waiting: 9, oldest_seconds: 60, with_agent: 1 } });
    state.etag = '"v2"';
    await page.clock.runFor(3100);
    await other.clock.runFor(3100);
    await expect(other.locator('.bsc-app__queue')).toHaveText('9 en espera · 1 min');
    // Si la líder se oculta, la otra toma el relevo.
    await hideTab(page, true);
    await other.clock.runFor(1000);
    await expect(other.locator('.bsc-app__frame')).toHaveAttribute('data-live', 'leader');
  });

  test('móvil: menú de secciones y selector de vista y nada desborda de 390 a 1920 px', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, state, { viewport: { width: 390, height: 844 } });
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await expect(page.locator('.bsc-app__links').first()).toBeHidden();
    await expect(page.getByRole('button', { name: 'Más secciones de Chat BSC' })).toBeVisible();
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await expect(page.getByRole('link', { name: 'Inicio', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Más secciones de Chat BSC' })).toBeFocused();
    await page.evaluate(() => { location.hash = '#/asistente/conocimiento'; });
    await expect(page.getByRole('combobox', { name: 'Pestaña' })).toHaveValue('bsc-chat-knowledge');
    expect((await page.getByRole('combobox', { name: 'Pestaña' }).locator('option').allInnerTexts())).toEqual(['Personalidad', 'Conocimiento', 'Guías de venta', 'Autonomía', 'Campo de pruebas']);
    await shot(page, info, 'app-390-asistente');
    await page.getByRole('combobox', { name: 'Pestaña' }).selectOption('bsc-chat-autonomy');
    await expect(page).toHaveURL(/#\/asistente\/autonomia$/);
    await page.goBack();
    await expect(page.getByRole('button', { name: 'Más secciones de Chat BSC' })).toBeVisible();
    for (const [width, folded] of [[390, false], [768, false], [820, false], [1024, false], [1024, true], [1440, false], [1440, true], [1920, false], [1920, true]]) {
      state.folded = folded;
      await open(page, state, { viewport: { width, height: 900 } });
      await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
      const over = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
      expect(over[0], `desborda a ${width}px${folded ? ' plegado' : ''}`).toBeLessThanOrEqual(over[1]);
      const box = await page.locator('#bsc-chat-app').boundingBox();
      expect(box.x + box.width, `el contenido sale de la ventana a ${width}px`).toBeLessThanOrEqual(width);
      if (width === 1440 || width === 1920) await shot(page, info, `app-${width}-inicio${folded ? '-plegado' : ''}`);
    }
  });

  test('capturas de Inicio de la aplicación, a 1440 y 390 px', async ({ context, page }, info) => {
    const state = await serve(context, { summary: summary({ alerts: [{ code: 'queue_lagging', severity: 'warning', channel: 'whatsapp', target: 'inbox' }, { code: 'budget_near', severity: 'critical', channel: 'whatsapp', target: 'assistant' }] }) });
    for (const [width, height] of [[1440, 900], [390, 844]]) {
      await page.setViewportSize({ width, height });
      await page.goto(APP_URL + '#/inicio');
      await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
      await shot(page, info, `app-${width}-inicio`);
    }
    // Reduce el movimiento: el giro de «cargando» no se anima.
    await page.emulateMedia({ reducedMotion: 'reduce' });
    state.delay = 800;
    await page.goto('about:blank');
    await page.goto(APP_URL + '#/inicio');
    await expect(page.locator('.bsc-app__spinner')).toBeVisible();
    expect(await page.locator('.bsc-app__spinner').evaluate(el => getComputedStyle(el).animationName)).toBe('none');
  });
});
