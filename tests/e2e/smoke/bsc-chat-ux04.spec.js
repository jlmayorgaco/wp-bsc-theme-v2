const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX04: separar los estilos sin cambiar el diseño. Mismo montaje que UX03 (página PHP real dentro de una carcasa de wp-admin con las hojas
// reales de WordPress y un servidor REST sintético; datos inventados y sin red externa). BSC_UX04_BEFORE_CSS es el app.css compilado
// desde app.scss ANTES de partirlo y BSC_UX04_CSS el compilado DESPUÉS. Se comparan capturas píxel a píxel y estilos calculados.

const plugin = process.env.BSC_UX04_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = path.resolve(process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..'));
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const bundle = process.env.BSC_UX04_BUNDLE || '';
const stylesheet = process.env.BSC_UX04_CSS || '';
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
    if (state.hold && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: '/* sin montar */', contentType: 'text/javascript' });
    if (bundle && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundle), contentType: 'text/javascript' });
    if ((state.css || stylesheet) && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(state.css || stylesheet), contentType: 'text/css', headers: { 'cache-control': 'no-store' } });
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

const problems = new WeakMap();
function watchPage(page) {
  if (problems.has(page)) return problems.get(page);
  const list = { console: [], external: [] };
  problems.set(page, list);
  page.on('pageerror', (error) => list.console.push('pageerror: ' + error.message));
  // Los errores de red de recursos los decide el servidor doble; el resto sí cuenta.
  page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.console.push('console: ' + message.text()); });
  page.on('request', (req) => { const u = req.url(); if (!u.startsWith(ORIGIN) && !/^(data|about|blob):/.test(u)) list.external.push(u); });
  if (process.env.UX04_DEBUG) {
    page.on('console', (message) => console.log('[consola]', message.type(), message.text()));
    page.on('response', (response) => { if (response.status() >= 400) console.log('[http]', response.status(), response.url()); });
  }
  return list;
}

const FRAME = '#bsc-chat-app .bsc-app__frame:not(.bsc-app__shell)';

// Reloj fijo: las horas relativas («hace 5 min») y los plazos no cambian entre la captura de antes y la de después.
const FIXED = Date.now();
async function open(page, hash, viewport) {
  watchPage(page);
  await page.clock.setFixedTime(FIXED);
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

const beforeCss = process.env.BSC_UX04_BEFORE_CSS || '';
const shots = process.env.UX04_SHOTS || '';

test.afterEach(async ({ page }) => {
  const list = problems.get(page) || { console: [], external: [] };
  expect(list.console).toEqual([]);
  expect(list.external).toEqual([]);
});


// Estilos calculados de cada elemento de la aplicación (todas las propiedades), sin animaciones ni transiciones.
async function dump(page) {
  await page.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}' });
  await page.waitForTimeout(300);
  return page.evaluate(() => {
    const out = [];
    const nodes = [document.querySelector('#bsc-chat-app'), ...document.querySelectorAll('#bsc-chat-app *')];
    for (const node of nodes) {
      for (const pseudo of [null, '::before', '::after']) {
        const css = getComputedStyle(node, pseudo);
        if (pseudo && css.content === 'none') continue;
        const props = {};
        for (let i = 0; i < css.length; i++) props[css[i]] = css.getPropertyValue(css[i]);
        out.push({ key: node.tagName.toLowerCase() + '.' + String(node.getAttribute('class') || '').replace(/\s+/g, '.') + (pseudo || ''), props });
      }
    }
    return out;
  });
}

function diff(a, b) {
  const problems = [];
  if (a.length !== b.length) problems.push('distinto número de nodos: ' + a.length + ' → ' + b.length);
  for (let i = 0; i < Math.min(a.length, b.length); i++) {
    if (a[i].key !== b[i].key) { problems.push('nodo ' + i + ': ' + a[i].key + ' ≠ ' + b[i].key); continue; }
    for (const name of Object.keys(a[i].props)) {
      if (a[i].props[name] !== b[i].props[name]) problems.push(a[i].key + ' { ' + name + ': ' + a[i].props[name] + ' → ' + b[i].props[name] + ' }');
    }
  }
  return problems;
}

// Elementos de WordPress que NO son de la aplicación: lateral, barra, avisos y un campo y un enlace sueltos.
const OUTSIDE = '#adminmenu a, #wpadminbar a, .update-nag, .update-nag a, .wp-header-end ~ .notice, .wp-header-end ~ .notice p, #wpfooter p, #ux04-field, #ux04-link, #ux04-select';
async function outside(page) {
  await page.evaluate(() => {
    if (document.querySelector('#ux04-field')) return;
    document.querySelector('#wpbody-content').insertAdjacentHTML('beforeend', '<p><a id="ux04-link" href="/wp-admin/x">Enlace de WordPress</a> <input id="ux04-field" type="text" value="Campo"> <select id="ux04-select"><option>Uno</option></select></p>');
  });
  return page.evaluate((selector) => Array.from(document.querySelectorAll(selector)).map((node) => {
    const css = getComputedStyle(node);
    const props = {};
    for (let i = 0; i < css.length; i++) props[css[i]] = css.getPropertyValue(css[i]);
    return { key: node.tagName.toLowerCase() + '#' + node.id + '.' + String(node.getAttribute('class') || ''), props };
  }), OUTSIDE);
}


const SASS = path.resolve(__dirname, '../../../sass/plugins/bsc-chat/assets/css');
const read = (name) => fs.readFileSync(path.join(SASS, name), 'utf8');
const wait = async (page) => {
  await page.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}' });
  await page.evaluate(() => document.fonts && document.fonts.ready);
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(700);
};

test.describe('UX04 · estilos separados sin cambiar el diseño', () => {
  test('app.scss solo incluye parciales reales, sin reglas globales sobre body, .wrap ni #adminmenu', () => {
    const app = read('app.scss');
    for (const [partial, mixin] of [['_base', 'base.reset'], ['_base', 'base.shell'], ['_controls', 'controls.buttons'], ['_controls', 'controls.fields'], ['_inbox', 'inbox.inbox'], ['_sections', 'sections.sections'], ['_workspace', 'workspace.layout']]) {
      expect(fs.existsSync(path.join(SASS, partial + '.scss')), partial).toBe(true);
      expect(app, mixin).toContain('@include ' + mixin + ';');
      expect(read(partial + '.scss'), mixin).toContain('@mixin ' + mixin.split('.')[1]);
    }
    // El orden de las inclusiones es el de la hoja original.
    const order = ['base.reset', 'controls.buttons', 'base.shell', 'inbox.inbox', 'sections.sections', 'workspace.layout', 'controls.fields'].map((m) => app.indexOf('@include ' + m + ';'));
    expect(order.every((n, i) => n > (order[i - 1] ?? -1))).toBe(true);
    // Cada selector de primer nivel de los parciales vive dentro del mixin (que se incluye bajo #bsc-chat-app).
    for (const name of ['_base', '_controls', '_inbox', '_sections']) {
      const text = read(name + '.scss');
      const outsideMixin = text.split('\n').filter((line) => /^[^\s\/@$}]/.test(line));
      expect(outsideMixin, name).toEqual([]);
      expect(text, name).not.toMatch(/(^|[\s,{>+~])(body|html|\.wrap|#adminmenu|#wpwrap|#wpcontent)\s*[,{]/m);
    }
  });

  test('el CSS compilado después es idéntico al de antes salvo el orden justificado', () => {
    test.skip(!beforeCss || !stylesheet, 'Sin BSC_UX04_BEFORE_CSS y BSC_UX04_CSS');
    const before = fs.readFileSync(beforeCss, 'utf8');
    const after = fs.readFileSync(stylesheet, 'utf8');
    const normal = (text) => text.replace(/\r\n/g, '\n').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\s+/g, ' ').trim();
    expect(normal(after)).toBe(normal(before));
    // Y los tokens de UX03 siguen declarados.
    expect([...after.matchAll(/(--bsc-app-[a-z0-9-]+):/g)].length).toBe([...before.matchAll(/(--bsc-app-[a-z0-9-]+):/g)].length);
  });

  test('las ocho secciones a 1366×768 y 390×844 dan capturas idénticas píxel a píxel y los mismos estilos calculados', async ({ context, page }) => {
    test.skip(!beforeCss || !stylesheet, 'Sin BSC_UX04_BEFORE_CSS y BSC_UX04_CSS');
    test.setTimeout(300000);
    const state = await serve(context);
    const sections = configOf(render(ALL)).sections;
    expect(sections).toHaveLength(8);
    const report = [];
    for (const viewport of [DESKTOP, PHONE]) {
      for (const section of sections) {
        const dumps = {};
        const images = { antes: [], despues: [] };
        // Hasta tres rondas alternadas: la captura de Chromium varía a veces en un píxel de antialiasing por tiempos de pintura, así
        // que se da por igual cuando alguna captura de antes coincide byte a byte con alguna de después (y se informa del ruido).
        for (let round = 0; round < 3; round++) {
          for (const [label, css] of [['antes', beforeCss], ['despues', stylesheet]]) {
            state.css = css;
            await open(page, '#' + section.tabs[0].route, viewport);
            await expect(page.locator(FRAME + ' [data-state="loading"]')).toHaveCount(0, { timeout: 8000 });
            await wait(page);
            if (round === 0) dumps[label] = await dump(page);
            images[label].push(await page.screenshot({ animations: 'disabled', caret: 'hide' }));
            if (shots) fs.writeFileSync(path.join(shots, label + '-' + viewport.width + '-' + section.key + '-' + round + '.png'), images[label][round]);
          }
          if (images.antes.some((a) => images.despues.some((d) => a.equals(d)))) break;
        }
        const changes = diff(dumps.antes, dumps.despues);
        const same = images.antes.some((a) => images.despues.some((d) => a.equals(d)));
        const noise = images.antes.some((a) => !a.equals(images.antes[0]));
        report.push(viewport.width + ' ' + section.key + ': ' + dumps.antes.length + ' nodos, ' + changes.length + ' diferencias de estilo, captura ' + (same ? 'idéntica' : 'DISTINTA') + ' en ' + images.antes.length + ' ronda(s)');
        expect.soft(changes.slice(0, 12), viewport.width + ' ' + section.key).toEqual([]);
        expect.soft(same, 'captura ' + viewport.width + ' ' + section.key).toBe(true);
      }
    }
    console.log('UX04 secciones\n' + report.join('\n'));
  });

  test('estado de carga (carcasa PHP antes de montar React) idéntico a 1366 y 390 con el menú de WordPress', async ({ context, page }) => {
    test.skip(!beforeCss || !stylesheet, 'Sin BSC_UX04_BEFORE_CSS y BSC_UX04_CSS');
    const state = await serve(context, { hold: true });
    for (const viewport of [DESKTOP, PHONE]) {
      const images = {};
      for (const [label, css] of [['antes', beforeCss], ['despues', stylesheet]]) {
        state.css = css;
        watchPage(page);
        await page.clock.setFixedTime(FIXED);
        await page.setViewportSize(viewport);
        await page.goto('about:blank');
        await page.goto(APP_URL + '#/inicio', { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#bsc-chat-app')).toBeVisible();
        await wait(page);
        images[label] = await page.screenshot({ animations: 'disabled', caret: 'hide' });
        if (viewport === DESKTOP) expect(await visible(page, '#adminmenu')).toBe(true);
      }
      expect(images.antes.equals(images.despues), 'carga ' + viewport.width).toBe(true);
    }
  });

  test('inputs, enlaces y avisos del resto de WordPress conservan sus estilos calculados', async ({ context, page }) => {
    test.skip(!beforeCss || !stylesheet, 'Sin BSC_UX04_BEFORE_CSS y BSC_UX04_CSS');
    const state = await serve(context);
    for (const viewport of [DESKTOP, PHONE]) {
      const seen = {};
      for (const [label, css] of [['antes', beforeCss], ['despues', stylesheet]]) {
        state.css = css;
        await open(page, '#/conversaciones', viewport);
        await expect(page.locator(FRAME + ' .bsc-conv__row').first()).toBeVisible();
        seen[label] = await outside(page);
      }
      expect(seen.antes.length).toBeGreaterThan(8);
      expect(diff(seen.antes, seen.despues).slice(0, 12), 'WordPress a ' + viewport.width).toEqual([]);
    }
  });

  test('teclado y recuperación tras un error con el CSS nuevo, a 1366 y 390, sin llamadas externas', async ({ context, page }) => {
    const state = await serve(context, { status: { threads: 503 } });
    for (const viewport of [DESKTOP, PHONE]) {
      state.status = { threads: 503 };
      await open(page, '#/conversaciones', viewport);
      const retry = page.getByRole('button', { name: /Reintentar/ }).first();
      await expect(retry).toBeVisible();
      expect(await box(page, '#wpadminbar')).not.toBeNull();
      if (viewport === DESKTOP) expect(await visible(page, '#adminmenu')).toBe(true);
      await retry.focus();
      const ring = await page.evaluate(() => { const css = getComputedStyle(document.activeElement); return { style: css.outlineStyle, width: parseFloat(css.outlineWidth) }; });
      expect(ring).toEqual({ style: 'solid', width: 2 });
      state.status = {};
      await retry.click();
      await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    }
  });
});
