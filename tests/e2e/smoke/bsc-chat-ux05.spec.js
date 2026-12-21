const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX05: cargas estables y recuperables (tamaño reservado, aria-busy, aviso de lentitud, reintento, sin animación si no se pide).
// BSC_UX05_BUNDLE apunta a un app.js compilado aparte; sin ella se usa el que está en assets/app.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX05_PLUGIN permite probar contra una copia de las fuentes PHP (útil si el árbol tiene trabajo ajeno a medias).
const plugin = process.env.BSC_UX05_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX05_BUNDLE || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
let asUser = ME;

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return (int) $GLOBALS["argv"][3]; }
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
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(asUser)], { encoding: 'utf8', env: process.env });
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

const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };
const css = process.env.BSC_UX05_CSS || '';
const SLOW_NOTE = 'Sigue trabajando';

// Servidor sintético mínimo: solo lo que pide el arranque de Inicio. `control` se puede retrasar, romper o dejar pasar.
async function serve(context, over = {}) {
  const state = { caps: ALL, calls: [], controlDelay: 0, controlStatus: 0, external: [], ...over };
  context.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) state.external.push(u); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps), 'supervised'), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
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
    if (css && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(css), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    state.calls.push({ endpoint, method: req.method(), time: Date.now() });
    const json = (status, data) => route.fulfill({ status, json: data });
    if (endpoint === 'control') {
      if (state.controlDelay) await new Promise((resolve) => setTimeout(resolve, state.controlDelay));
      if (state.controlStatus) return json(state.controlStatus, { code: 'bsc_chat_unavailable', message: 'No disponible' });
      return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 3, oldest_seconds: 120, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    }
    if (endpoint === 'threads') return json(200, { items: [] });
    return json(404, {});
  });
  return state;
}

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-app__frame') {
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

const box = (page, selector) => page.locator(selector).first().evaluate((node) => { const r = node.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) }; });
const bodyText = (page) => page.locator('#bsc-chat-app').innerText();

test.describe('UX05 · cargas estables y recuperables', () => {
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  test('con 2 s de espera no hay «Activo» ni datos ajenos, la carga reserva su tamaño y la cabecera no se mueve', async ({ context, page }) => {
    const state = await serve(context, { controlDelay: 2000 });
    await open(page, '#/inicio');
    const loading = page.locator('[data-state="loading"]');
    await expect(loading).toBeVisible();
    const before = await box(page, '.bsc-app__bar');
    const reserved = await box(page, '[data-state="loading"]');
    expect(reserved.h).toBeGreaterThanOrEqual(150);
    // Un solo bloque ocupado, con el texto de estado aparte y fuera de él.
    await expect(page.locator('#bsc-chat-app [aria-busy="true"]')).toHaveCount(1);
    await expect(loading.getByRole('status')).toHaveText(/Cargando/);
    expect(await loading.getAttribute('aria-busy')).toBeNull();
    const text = await bodyText(page);
    expect(text).not.toMatch(/Activo/);
    expect(text).not.toMatch(/en espera/);
    await expect(page.getByRole('button', { name: 'Estado del bot' })).toBeDisabled();
    await expect(page.locator('.bsc-app__queue')).toHaveText('Cola sin datos');
    // Llega la lectura: la cabecera conserva su caja (x, y, alto y ancho) y el estado de carga desaparece sin dejar rastro.
    await expect(page.locator('[data-queue]')).toBeVisible({ timeout: 8000 });
    await expect(page.locator('#bsc-chat-app [aria-busy="true"]')).toHaveCount(0);
    expect(await box(page, '.bsc-app__bar')).toEqual(before);
    expect(state.external).toEqual([]);
  });

  test('una carga lenta dice que sigue trabajando, una sola vez, y se quita al llegar los datos', async ({ context, page }) => {
    await serve(context, { controlDelay: 6500 });
    await open(page, '#/inicio');
    const status = page.locator('[data-state="loading"]').getByRole('status');
    await expect(status).not.toContainText(SLOW_NOTE);
    await expect(status).toContainText(SLOW_NOTE, { timeout: 6000 });
    await expect(status).toHaveCount(1);
    await expect(page.locator('[data-queue]')).toBeVisible({ timeout: 8000 });
    await expect(page.getByText(SLOW_NOTE)).toHaveCount(0);
  });

  test('un error de lectura ofrece Reintentar, lo anuncia una vez y se recupera sin recargar', async ({ context, page }) => {
    const state = await serve(context, { controlStatus: 500 });
    await open(page, '#/inicio');
    const alert = page.getByRole('alert');
    await expect(alert).toHaveCount(1, { timeout: 8000 });
    await expect(alert).toContainText('No se pudo cargar el centro de control');
    const retry = alert.getByRole('button', { name: 'Reintentar' });
    await expect(retry).toBeVisible();
    // El texto del error vive en una sola región: ningún otro status lo repite.
    await expect(page.locator('#bsc-chat-app [role="status"]').filter({ hasText: 'No se pudo cargar' })).toHaveCount(0);
    // Un reintento que vuelve a fallar deja el botón disponible y el foco donde estaba.
    const before = state.calls.filter((call) => call.endpoint === 'control').length;
    await retry.focus();
    await page.keyboard.press('Enter');
    await expect.poll(() => state.calls.filter((call) => call.endpoint === 'control').length).toBeGreaterThan(before);
    await expect(alert.getByRole('button', { name: 'Reintentar' })).toBeEnabled();
    await expect(alert.getByRole('button', { name: 'Reintentar' })).toBeFocused();
    // Se corrige el servidor y se reintenta con el teclado.
    state.controlStatus = 0;
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-queue]')).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
    await expect(page.locator('#bsc-chat-app [aria-busy="true"]')).toHaveCount(0);
  });

  test('con movimiento reducido no hay transiciones ni animaciones y el cambio de sección se anuncia una vez', async ({ context, page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await serve(context, { controlDelay: 1500 });
    await open(page, '#/inicio');
    await expect(page.locator('[data-state="loading"]')).toBeVisible();
    const motion = await page.evaluate(() => [...document.querySelectorAll('#bsc-chat-app *')].filter((node) => {
      const style = getComputedStyle(node);
      return (style.animationName !== 'none' && parseFloat(style.animationDuration) > 0.001) || [...style.transitionDuration.split(',')].some((d) => parseFloat(d) > 0.001);
    }).map((node) => node.className));
    expect(motion).toEqual([]);
    await expect(page.locator('[data-queue]')).toBeVisible({ timeout: 8000 });
    // Cambiar de sección anuncia el título una sola vez en la región de avisos.
    await page.evaluate(() => { window.__announced = []; const node = document.querySelector('[data-announce]'); new MutationObserver(() => window.__announced.push(node.textContent)).observe(node, { childList: true, characterData: true, subtree: true }); });
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.getByRole('link', { name: 'Asistente', exact: true }).click();
    await expect(page).toHaveURL(/#\/asistente\//);
    await expect.poll(() => page.evaluate(() => window.__announced.filter(Boolean).length)).toBe(1);
    await page.waitForTimeout(500);
    expect(await page.evaluate(() => window.__announced.filter(Boolean).length)).toBe(1);
  });

  for (const [width, height] of [[1366, 768], [390, 844]]) {
    test('navegación nativa, teclado y recuperación tras error a ' + width + ' × ' + height, async ({ context, page }) => {
      const state = await serve(context, { controlStatus: 500 });
      await open(page, '#/inicio', { width, height });
      await expect(page.locator('#wpadminbar')).toBeVisible();
      await expect(page.locator('#adminmenuwrap')).toBeAttached();
      const retry = page.getByRole('alert').getByRole('button', { name: 'Reintentar' });
      await expect(retry).toBeVisible({ timeout: 8000 });
      await expect(retry).toBeInViewport({ ratio: 1 });
      const bar = await box(page, '.bsc-app__bar');
      await retry.focus();
      state.controlStatus = 0;
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-queue]')).toBeVisible();
      expect(await box(page, '.bsc-app__bar')).toEqual(bar);
      expect(state.external).toEqual([]);
    });
  }
});
