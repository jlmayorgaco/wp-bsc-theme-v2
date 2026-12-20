const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX01: carga integrada en wp-admin con avisos de WordPress, cabecera compartida, foco al cambiar de sección y reserva de altura.
// Mide el desplazamiento acumulado de diseño (CLS) y el tiempo hasta contenido útil en las ocho secciones a 1366×768 y 390×844,
// comprueba que el lateral y la barra nativos de WordPress siguen visibles y que no hay errores de consola ni peticiones externas.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha con las
// hojas reales de WordPress (lateral, barra superior, `.wrap`, `.notice`, `.update-nag`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria; todo dato es sintético. Necesita la instalación de WordPress que contiene este tema
// (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
// BSC_UX01_BUNDLE y BSC_UX01_CSS apuntan a un app.js y un app.css compilados aparte; sin ellas se usan los de assets/.
const plugin = process.env.BSC_UX01_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = path.resolve(process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..'));
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX01_BUNDLE || '';
const stylesheet = process.env.BSC_UX01_CSS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };
const DESKTOP = { width: 1366, height: 768 };
const PHONE = { width: 390, height: 844 };
const ME = 5;

// Aviso de actualización del núcleo (fuera de `.wrap`) y aviso de otro plugin (que wp-admin mueve bajo `.wp-header-end`).
const UPDATE_NAG = '<div class="update-nag notice notice-warning inline"><a href="/wp-admin/update-core.php">WordPress 6.9.1</a> está disponible. <a href="/wp-admin/update-core.php">Por favor, actualiza ahora</a>.</div>';
const PLUGIN_NOTICE = '<div class="notice notice-info is-dismissible"><p>Aviso de otro plugin: hay una nueva versión disponible.</p></div>';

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
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(ME)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

const decode = (raw) => raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>');
const configOf = (html) => JSON.parse(decode(html.match(/data-config="([^"]*)"/)[1]));

function adminPage(content, { folded = false, notices = true } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  // wp-admin imprime el aviso del núcleo antes de `.wrap` y, con JavaScript, mueve los demás bajo `.wp-header-end`.
  const body = notices ? UPDATE_NAG + content.replace('<hr class="wp-header-end">', '<hr class="wp-header-end">' + PLUGIN_NOTICE) : content;
  const scripts = [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'];
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css"><link rel="stylesheet" href="/theme/assets/css/app.css"></head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern ${folded ? 'folded' : ''}">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${body}</div></div><div class="clear"></div></div><div id="wpfooter" role="contentinfo"><p id="footer-left" class="alignleft">Gracias por crear con WordPress.</p><p id="footer-upgrade" class="alignright">Versión 6.9.1</p><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const id = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
const MINE = id(2);

function seed() {
  const names = ['Sofía Ríos', 'Daniela Torres', 'Camila Vélez', 'Isabel López', 'Valentina Parra', 'Mateo García', 'Andrea Luna', 'María José Gil', 'Laura Pinto', 'Juliana Mora'];
  const threads = names.map((name, i) => ({ id: id(i + 1), channel: i === 5 ? 'instagram' : 'whatsapp', state: i === 0 ? 'waiting' : i % 2 ? 'human' : 'bot', version: 1, display_name: name, last_at: iso(5 + i * 9), unread: i === 0 ? 2 : 0, verified: false, preview: 'Hola, ' + name, ...(i % 2 && i > 0 ? { owner_id: ME, window_until: iso(-600) } : {}), ...(i === 0 ? { waiting_since: iso(12), reason: 'Pidió una asesora' } : {}) }));
  const messages = {};
  threads.forEach((item, t) => {
    messages[item.id] = Array.from({ length: 6 }, (_, n) => ({ id: id(1000 + t * 10 + n), thread_id: item.id, sequence: n + 1, author: n % 2 ? 'agent' : 'customer', ...(n % 2 ? { actor_name: 'Marcela' } : {}), kind: 'text', body: 'Mensaje ' + (n + 1) + ' de ' + item.display_name, delivery: n % 2 ? 'delivered' : 'received', at: iso(60 - n) }));
  });
  return { threads, messages };
}

// Servidor sintético. `state.paused` y `state.canPause` deciden el estado del bot que muestra la cabecera.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], unknown: [], mode: 'supervised', folded: false, notices: true, paused: false, canPause: true, status: {}, ...over };
  const control = () => ({
    mode: state.mode, degraded: false,
    channels: [
      { channel: 'whatsapp', paused: state.paused, version: 1, account: 'Cuenta de prueba' },
      { channel: 'instagram', paused: state.paused, version: 1, account: 'Cuenta de prueba' },
    ],
    attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: state.canPause,
  });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') return send(200, adminPage(render(state.caps), { folded: state.folded, notices: state.notices }));
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>', { notices: false }));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (bundle && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundle), contentType: 'text/javascript' });
    if (stylesheet && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(stylesheet), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    state.calls.push({ endpoint, method: req.method() });
    const json = (status, data) => route.fulfill({ status, json: data });
    if (state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'control') return json(200, control());
    if (endpoint === 'agents') return json(200, { items: [{ user_id: ME, display_name: 'Marcela (yo)' }] });
    if (endpoint === 'threads' && req.method() === 'GET') {
      const limit = Number(url.searchParams.get('limit') || 50);
      const start = Number(url.searchParams.get('cursor') || 0);
      return json(200, { items: state.threads.slice(start, start + limit), ...(start + limit < state.threads.length ? { next_cursor: String(start + limit) } : {}) });
    }
    const match = endpoint.match(/^threads\/([^/]+)(?:\/(\w+))?$/);
    if (match) {
      const [, threadId, action] = match;
      const item = state.threads.find((thread) => thread.id === threadId);
      if (!item) return json(404, {});
      if (req.method() === 'GET' && !action) return json(200, { ...item });
      if (req.method() === 'GET' && action === 'messages') return json(200, { items: state.messages[threadId] });
      if (req.method() === 'GET' && action === 'cart') return json(200, { id: id(900), thread_id: threadId, version: 0, status: 'open', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
      if (action === 'read') return json(200, { ...item, unread: 0 });
    }
    // Las demás secciones piden listas y resúmenes propios; aquí solo importa la carcasa, así que reciben «vacío».
    state.unknown.push(req.method() + ' ' + endpoint);
    return json(200, req.method() === 'GET' ? { items: [] } : {});
  });
  return state;
}

// ---- Medición ----
// Registra el desplazamiento acumulado de diseño (sin entrada reciente) y el instante en que aparece el primer título útil.
const RECORDER = () => {
  window.__ux = { cls: 0, shifts: [], useful: null };
  new PerformanceObserver((list) => {
    list.getEntries().forEach((entry) => {
      if (entry.hadRecentInput) return;
      window.__ux.cls += entry.value;
      window.__ux.shifts.push({ value: entry.value, at: Math.round(entry.startTime), nodes: (entry.sources || []).map((s) => (s.node && (s.node.className || s.node.nodeName)) || '?').slice(0, 3) });
    });
  }).observe({ type: 'layout-shift', buffered: true });
  const watch = () => {
    const frame = document.querySelector('#bsc-chat-app .bsc-app__frame:not(.bsc-app__shell)');
    const heading = frame && frame.querySelector('.bsc-app__main h1, .bsc-app__main h2');
    const loading = frame && frame.querySelector('[data-state="loading"]');
    if (heading && !loading) { window.__ux.useful = Math.round(performance.now()); return; }
    requestAnimationFrame(watch);
  };
  document.addEventListener('DOMContentLoaded', () => requestAnimationFrame(watch));
};

const problems = new WeakMap();
function watchPage(page) {
  if (problems.has(page)) return problems.get(page);
  const list = { console: [], external: [] };
  problems.set(page, list);
  page.on('pageerror', (error) => list.console.push('pageerror: ' + error.message));
  // Los errores de red de recursos los decide el servidor doble; el resto sí cuenta.
  page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.console.push('console: ' + message.text()); });
  page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) list.external.push(u); });
  if (process.env.UX01_DEBUG) {
    page.on('console', (message) => console.log('[consola]', message.type(), message.text()));
    page.on('response', (response) => { if (response.status() >= 400) console.log('[http]', response.status(), response.url()); });
  }
  return list;
}

const FRAME = '#bsc-chat-app .bsc-app__frame:not(.bsc-app__shell)';

async function open(page, hash, viewport) {
  watchPage(page);
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(FRAME + ' .bsc-app__bar')).toBeVisible();
}

const box = (page, selector) => page.locator(selector).first().boundingBox();
const visible = async (page, selector) => {
  const b = await box(page, selector);
  return Boolean(b && b.width > 0 && b.height > 0);
};
const outline = (page, selector) => page.evaluate((s) => { const css = getComputedStyle(document.querySelector(s)); return { style: css.outlineStyle, width: parseFloat(css.outlineWidth) }; }, selector);
const note = (testInfo, name, value) => testInfo.annotations.push({ type: name, description: String(value) });

test.beforeEach(async ({ page }) => { await page.addInitScript(RECORDER); });
test.afterEach(async ({ page }) => {
  const list = problems.get(page) || { console: [], external: [] };
  expect(list.console).toEqual([]);
  expect(list.external).toEqual([]);
});

// Lateral y barra superior de WordPress visibles con su ancho propio (160 px expandido, 36 px plegado, nada en móvil).
async function nativeChrome(page, folded) {
  expect(await visible(page, '#wpadminbar')).toBe(true);
  if (page.viewportSize().width > 782) {
    const menu = await box(page, '#adminmenuwrap');
    expect(menu).not.toBeNull();
    expect(Math.round(menu.width)).toBe(folded ? 36 : 160);
    expect(await visible(page, '#adminmenu .wp-has-current-submenu')).toBe(true);
  }
  // La aplicación no añade scroll horizontal.
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

test.describe('UX01 · carga integrada con avisos de WordPress', () => {
  for (const viewport of [DESKTOP, PHONE]) {
    test('las ocho secciones cargan sin saltos y con el lateral nativo visible a ' + viewport.width + '×' + viewport.height, async ({ context, page }, testInfo) => {
      await serve(context);
      const sections = configOf(render(ALL)).sections;
      expect(sections).toHaveLength(8);
      const report = [];
      for (const section of sections) {
        await open(page, '#' + section.tabs[0].route, viewport);
        await expect(page.locator(FRAME + ' [data-state="loading"]')).toHaveCount(0, { timeout: 8000 });
        // Un instante más para contar los saltos tardíos de los datos.
        await page.waitForTimeout(400);
        const ux = await page.evaluate(() => window.__ux);
        const bar = await box(page, '.bsc-app__bar');
        const app = await box(page, '#bsc-chat-app');
        report.push(section.key + ': CLS ' + ux.cls.toFixed(4) + ', contenido útil ' + ux.useful + ' ms, cabecera ' + Math.round(bar.height) + ' px, app en y=' + Math.round(app.y));
        expect.soft(ux.cls, section.key + ' saltos ' + JSON.stringify(ux.shifts)).toBeLessThan(0.02);
        expect.soft(ux.useful, section.key + ' sin contenido útil').not.toBeNull();
        expect.soft(ux.useful, section.key + ' tarda demasiado').toBeLessThan(4000);
        expect.soft(Math.round(bar.height), section.key + ' altura de cabecera').toBe(viewport.width > 760 ? 58 : 52);
        await nativeChrome(page, false);
      }
      note(testInfo, 'ux01-' + viewport.width, report.join(' | '));
      console.log('UX01 ' + viewport.width + '\n' + report.join('\n'));
      // Los avisos nativos siguen presentes: no se ocultan.
      await expect(page.locator('.update-nag')).toBeVisible();
      await expect(page.locator('.wp-header-end ~ .notice')).toBeVisible();
    });
  }

  test('lateral plegado y expandido a 1366×768: barra WP, historial ≥45 % y redactor sin scroll global', async ({ context, page }, testInfo) => {
    const state = await serve(context);
    for (const folded of [false, true]) {
      state.folded = folded;
      await open(page, '#/conversaciones/' + MINE, DESKTOP);
      await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
      await nativeChrome(page, folded);
      const history = await box(page, '.bsc-conv__history');
      const composer = await box(page, '.bsc-conv__composer');
      note(testInfo, 'ux01-historial-' + (folded ? 'plegado' : 'expandido'), Math.round((history.height / DESKTOP.height) * 100) + ' %');
      expect(history.height / DESKTOP.height, 'historial con lateral ' + (folded ? 'plegado' : 'expandido')).toBeGreaterThanOrEqual(0.45);
      expect(composer.y + composer.height).toBeLessThanOrEqual(DESKTOP.height);
      expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight)).toBeLessThanOrEqual(1);
      // El pie de wp-admin solo se oculta mientras se ve la bandeja; el lateral y la barra siguen (nativeChrome).
      await expect(page.locator('#wpfooter')).toBeHidden();
    }
    await page.evaluate(() => { window.location.hash = '#/inicio'; });
    await expect(page.locator(FRAME + ' .bsc-app__main h1').first()).toBeVisible();
    await expect(page.locator('#wpfooter')).toBeVisible();
  });

  test('un aviso que llega tarde o se descarta reajusta la bandeja sin scroll global ni redactor oculto', async ({ context, page }) => {
    await serve(context, { notices: false });
    for (const viewport of [DESKTOP, PHONE]) {
      await open(page, '#/conversaciones/' + MINE, viewport);
      await expect(page.getByLabel('Respuesta al cliente')).toBeVisible();
      const fits = async (label) => {
        await expect.poll(() => page.evaluate(() => {
          const composer = document.querySelector('.bsc-conv__composer').getBoundingClientRect();
          return { scroll: document.documentElement.scrollHeight - window.innerHeight <= 1, composer: composer.bottom <= window.innerHeight + 1 };
        }), { message: label + ' a ' + viewport.width }).toEqual({ scroll: true, composer: true });
      };
      await fits('sin avisos');
      // wp-admin inserta un aviso tarde (p. ej. un plugin tras cargar) bajo `.wp-header-end`.
      await page.evaluate((html) => document.querySelector('.wp-header-end').insertAdjacentHTML('afterend', html), PLUGIN_NOTICE + PLUGIN_NOTICE);
      await fits('con aviso tardío');
      await page.evaluate(() => document.querySelectorAll('.wp-header-end ~ .notice').forEach((node) => node.remove()));
      await fits('tras descartarlo');
    }
  });

  test('el botón de cerrar de un aviso descartable mide al menos 44×44 y un aviso con icono conserva su relleno lateral', async ({ context, page }) => {
    await serve(context, { notices: false });
    for (const viewport of [PHONE, { width: 320, height: 640 }]) {
      await open(page, '#/conversaciones', viewport);
      // wp-admin añade el botón por JavaScript; el aviso con icono imita al de WooCommerce (relleno izquierdo propio).
      await page.evaluate(() => {
        const style = document.createElement('style');
        style.textContent = '.woocommerce-message{padding-left:4em}';
        document.head.append(style);
        document.querySelector('.wp-header-end').insertAdjacentHTML('afterend', '<div class="notice notice-info is-dismissible woocommerce-message"><p>Aviso con botón.</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">Descartar este aviso.</span></button></div>');
      });
      const dismiss = await box(page, '.wp-header-end ~ .notice .notice-dismiss');
      expect(dismiss.width, 'ancho a ' + viewport.width).toBeGreaterThanOrEqual(44);
      expect(dismiss.height, 'alto a ' + viewport.width).toBeGreaterThanOrEqual(44);
      expect(await page.evaluate(() => parseFloat(getComputedStyle(document.querySelector('.woocommerce-message')).paddingLeft))).toBeGreaterThan(40);
    }
  });

  test('cabecera: «Reanudar bot» no es el control más pesado y tiene etiqueta legible en móvil', async ({ context, page }) => {
    await serve(context, { paused: true });
    for (const viewport of [DESKTOP, PHONE, { width: 320, height: 640 }]) {
      await open(page, '#/conversaciones', viewport);
      const button = page.locator('.bsc-app__button--pause');
      await expect(button).toBeVisible();
      await expect(button).toHaveAttribute('aria-label', 'Reanudar bot');
      // Texto visible (no solo el icono) y objetivo táctil de 44 px.
      const text = await button.evaluate((node) => Array.from(node.querySelectorAll('span')).filter((s) => s.getBoundingClientRect().width > 0 && getComputedStyle(s).display !== 'none').map((s) => s.textContent.trim()).join(' '));
      expect(text.length, 'texto visible a ' + viewport.width).toBeGreaterThan(3);
      const b = await button.boundingBox();
      expect(b.height).toBeGreaterThanOrEqual(44);
      expect(b.x + b.width).toBeLessThanOrEqual(viewport.width);
      // Peso visual: contorno, sin relleno oscuro que compita con la marca y el menú.
      const fill = await button.evaluate((node) => getComputedStyle(node).backgroundColor);
      expect(fill, 'relleno a ' + viewport.width).toMatch(/rgba\(0, 0, 0, 0\)|transparent|rgba?\(255, 255, 255/);
      // Cabecera en una sola fila.
      expect(Math.round((await box(page, '.bsc-app__bar')).height)).toBe(viewport.width > 760 ? 58 : 52);
    }
  });

  test('cabecera: con datos, control caído y permiso retirado la altura no cambia ni quedan controles falsos', async ({ context, page }) => {
    const state = await serve(context);
    const heights = [];
    for (const [label, change] of [['con datos', () => { state.status = {}; state.canPause = true; }], ['control caído', () => { state.status = { control: 503 }; }], ['permiso retirado', () => { state.status = {}; state.canPause = false; }]]) {
      change();
      await open(page, '#/conversaciones', PHONE);
      await expect(page.locator('.bsc-app__pill')).toBeVisible();
      // A 390 la cola se oculta por espacio; el estado se comprueba en el DOM.
      if (label === 'permiso retirado') await expect(page.locator('.bsc-app__button--pause')).toBeHidden();
      if (label === 'control caído') await expect(page.locator('.bsc-app__queue')).toContainText('Cola sin datos');
      if (label === 'con datos') await expect(page.locator('.bsc-app__queue')).toContainText('1 en espera');
      await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
      heights.push([label, Math.round((await box(page, '.bsc-app__bar')).height)]);
    }
    expect(new Set(heights.map(([, h]) => h)).size, JSON.stringify(heights)).toBe(1);
  });

  test('cambio de sección con teclado: foco en el título con recuadro visible; con ratón, sin recuadro', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/inicio', DESKTOP);
    const menu = page.getByRole('button', { name: 'Más secciones de Chat BSC' });
    // Teclado: abrir con Enter, ir a «Campañas» y activar con Enter.
    await menu.focus();
    await page.keyboard.press('Enter');
    await expect(menu).toHaveAttribute('aria-expanded', 'true');
    await page.locator('.bsc-conv__options a', { hasText: 'Campañas' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator(FRAME + ' .bsc-app__main h1').first()).toBeFocused();
    await expect(page.locator('[data-announce]')).toContainText('Campañas');
    expect(await page.title()).toContain('Campañas');
    const keyboard = await outline(page, FRAME + ' .bsc-app__main h1');
    expect(keyboard.style).not.toBe('none');
    expect(keyboard.width).toBeGreaterThan(0);
    // Escape cierra el menú y devuelve el foco a su botón.
    await menu.focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Escape');
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await expect(menu).toBeFocused();
    // Ratón: el título recibe el foco para el lector, pero no dibuja recuadro.
    await menu.click();
    await page.locator('.bsc-conv__options a', { hasText: 'Equipo' }).click();
    await expect(page.locator(FRAME + ' .bsc-app__main h1').first()).toBeFocused();
    expect((await outline(page, FRAME + ' .bsc-app__main h1')).style).toBe('none');
    // Atrás vuelve a la sección anterior moviendo también el foco, sin recuadro.
    await page.goBack();
    await expect(page.locator(FRAME + ' .bsc-app__main h1').first()).toBeFocused();
    expect(await page.evaluate(() => window.location.hash)).toBe('#/campanas');
  });

  test('a 390×844 con avisos, Volver mantiene foco y posición de la lista; Tab muestra el foco', async ({ context, page }) => {
    await serve(context);
    await open(page, '#/conversaciones', PHONE);
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    const scroller = () => page.evaluate(() => {
      const nodes = Array.from(document.querySelectorAll('.bsc-conv__list, .bsc-conv__list *'));
      const node = nodes.find((n) => n.scrollHeight > n.clientHeight + 1 && getComputedStyle(n).overflowY !== 'visible');
      return node ? node.scrollTop : 0;
    });
    const target = page.locator('.bsc-conv__row', { hasText: 'Mateo García' });
    await target.scrollIntoViewIfNeeded();
    const before = await scroller();
    await target.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.bsc-conv__thread h2')).toContainText('Mateo García');
    await page.getByRole('button', { name: '← Volver' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.bsc-conv__list')).toBeVisible();
    expect(Math.abs((await scroller()) - before)).toBeLessThanOrEqual(2);
    await expect(page.locator('.bsc-conv__row', { hasText: 'Mateo García' })).toBeFocused();
    const ring = await page.evaluate(() => { const css = getComputedStyle(document.activeElement); return { style: css.outlineStyle, width: parseFloat(css.outlineWidth), shadow: css.boxShadow }; });
    expect((ring.style !== 'none' && ring.width > 0) || ring.shadow !== 'none').toBe(true);
    await nativeChrome(page, false);
  });

  test('un error de datos se recupera con «Reintentar» sin recargar la página', async ({ context, page }) => {
    const state = await serve(context, { status: { threads: 503 } });
    await open(page, '#/conversaciones', DESKTOP);
    const retry = page.getByRole('button', { name: /Reintentar/ }).first();
    await expect(retry).toBeVisible();
    await nativeChrome(page, false);
    state.status = {};
    await retry.click();
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
  });

  // Capturas de apoyo para la revisión visual: solo con UX01_SHOTS=<carpeta>. No forman parte de la aceptación.
  test('capturas de apoyo', async ({ context, page }) => {
    test.skip(!process.env.UX01_SHOTS, 'Sin UX01_SHOTS');
    await serve(context, { paused: true });
    for (const [name, viewport, hash] of [['d1366-inbox', DESKTOP, '#/conversaciones'], ['d1366-inicio', DESKTOP, '#/inicio'], ['m390-inbox', PHONE, '#/conversaciones'], ['m390-inicio', PHONE, '#/inicio'], ['m320-inbox', { width: 320, height: 640 }, '#/conversaciones']]) {
      await open(page, hash, viewport);
      await expect(page.locator(FRAME + ' .bsc-app__main h1, ' + FRAME + ' .bsc-app__main h2').first()).toBeVisible();
      await page.waitForTimeout(500);
      await page.screenshot({ path: path.join(process.env.UX01_SHOTS, name + '.png') });
    }
  });
});
