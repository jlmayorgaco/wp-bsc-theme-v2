const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// SUP02: alcance exacto del interruptor. Misma carcasa y servidor sintético que APP01, con un REST que puede perder el acuse,
// tardar, fallar la lectura siguiente, aplicar solo un canal o retirar el permiso. El bundle se compila en una carpeta
// temporal (BSC_SUP02_OUT o la del sistema) y se sirve en lugar de assets/app/app.js: no se toca el árbol versionado.
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
// Si se define, las capturas se guardan también en disco (evidencia). Sin datos reales.
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

let bundleDir = '';
test.beforeAll(async () => {
  const { build } = require('../../../tools/build-bsc-chat-app.cjs');
  const files = await build();
  bundleDir = fs.mkdtempSync(path.join(process.env.BSC_SUP02_OUT || os.tmpdir(), 'bsc-sup02-'));
  fs.writeFileSync(path.join(bundleDir, 'app.js'), files['plugins/bsc-chat/assets/app/app.js']);
});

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
    if (url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(path.join(bundleDir, 'app.js')), contentType: 'text/javascript' });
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
      // Cada llamada consume un paso del guion: { apply, reply: 'ok' | 'lose' | 'hang' | HTTP, after }.
      const step = (state.script || []).shift() || { apply: true, reply: 'ok' };
      state.receipts = state.receipts || new Map();
      if (state.receipts.has(call.key)) return route.fulfill({ json: state.receipts.get(call.key) });
      if (state.summary.can_pause === false) return route.fulfill({ status: 403, json: {} });
      const item = state.summary.channels.find(c => c.channel === body.channel);
      const reply = { id: '00000000-0000-4000-8000-000000000001', state: 'completed' };
      if (step.apply !== false) {
        if (!item || item.version !== body.version) return route.fulfill({ status: 409, json: {} });
        item.paused = body.paused; item.version++;
        item.state = body.paused ? 'paused' : 'active'; item.outbound = !body.paused;
        state.etag = '"v' + item.version + body.channel + '"';
        state.writes = (state.writes || 0) + 1;
        state.receipts.set(call.key, reply);
      }
      if (step.after) step.after(state);
      if (step.reply === 'lose') return route.abort('failed');
      if (step.reply === 'hang') return new Promise(() => {});
      if (typeof step.reply === 'number') return route.fulfill({ status: step.reply, json: {} });
      return route.fulfill({ json: reply });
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

const pauseWrites = state => state.calls.filter(c => c.endpoint === 'pause');
const pausedSummary = () => {
  const control = summary();
  for (const channel of control.channels) Object.assign(channel, { paused: true, state: 'paused', outbound: false });
  return control;
};
const scopeLine = (page, channel) => page.locator('[data-scope-channel="' + channel + '"]');

const web = (over = {}) => ({ channel: 'web', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 2, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 0, failed_jobs: 0, ...over });
const withWeb = (over = {}, whatsapp = {}) => {
  const control = summary();
  Object.assign(control.channels[0], whatsapp);
  control.channels.push(web(over));
  return control;
};
const pauseButton = page => page.locator('.bsc-app__button--pause');
const affected = page => page.getByRole('dialog').locator('[data-affected]');

test.describe('alcance exacto del interruptor (SUP02)', () => {
  test('WhatsApp en pausa con Instagram y Web activos: el encabezado y el diálogo lo enumeran', async ({ context, page }) => {
    const state = await serve(context, { summary: withWeb({}, { paused: true, state: 'paused', outbound: false }) });
    await open(page, state);
    const button = pauseButton(page);
    await expect(button).toHaveAttribute('title', 'WhatsApp en pausa · Instagram activo · Web activo');
    await expect(button).toHaveAttribute('aria-label', 'Pausar bot');
    await button.click();
    await expect(affected(page)).toHaveText('Se pausará: Instagram y Web. En Web solo se detiene el bot; las asesoras siguen respondiendo. No cambia: WhatsApp (en pausa).');
    await expect(scopeLine(page, 'web')).toHaveText('Web: Activo');
    await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
    const notice = page.locator('[data-banner="notice"]');
    await expect(notice).toContainText('Bot en pausa en Instagram y Web.');
    await expect(notice).not.toContainText(/todos/i);
    await expect(pauseButton(page)).toHaveAttribute('title', 'WhatsApp en pausa · Instagram en pausa · Web en pausa');
    await expect(pauseButton(page)).toHaveAttribute('aria-label', 'Reanudar bot');
    expect(pauseWrites(state).map(w => w.body.channel)).toEqual(['instagram', 'web']);
  });

  test('Web en pausa y Meta activo: pausar Meta no toca Web y el diálogo lo dice', async ({ context, page }) => {
    const state = await serve(context, { summary: withWeb({ paused: true, state: 'paused', outbound: false }) });
    await open(page, state);
    await expect(pauseButton(page)).toHaveAttribute('title', 'WhatsApp activo · Instagram activo · Web en pausa');
    await pauseButton(page).click();
    await expect(affected(page)).toHaveText('Se pausará: WhatsApp e Instagram. No cambia: Web (en pausa).');
    await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.locator('[data-banner="notice"]')).toContainText('Bot en pausa en WhatsApp e Instagram.');
    expect(pauseWrites(state).map(w => w.body.channel)).toEqual(['whatsapp', 'instagram']);
  });

  test('pausar solo Web no toca Meta', async ({ context, page }) => {
    const state = await serve(context, { summary: withWeb() });
    await open(page, state);
    await pauseButton(page).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Web').check();
    await expect(affected(page)).toHaveText('Se pausará: Web. En Web solo se detiene el bot; las asesoras siguen respondiendo. No cambia: WhatsApp (activo), Instagram (activo).');
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.locator('[data-banner="notice"]')).toContainText('Canal Web en pausa.');
    expect(pauseWrites(state).map(w => w.body.channel)).toEqual(['web']);
    expect(state.summary.channels.filter(c => c.paused).map(c => c.channel)).toEqual(['web']);
  });

  test('Web sin leer: no se da por activo ni se ofrece actuar sobre él', async ({ context, page }) => {
    const state = await serve(context, { summary: withWeb({ paused: null, state: 'unknown', outbound: false, version: 0, checked_at: null }) });
    await open(page, state);
    await expect(pauseButton(page)).toHaveAttribute('title', 'WhatsApp activo · Instagram activo · Web sin leer');
    await pauseButton(page).click();
    const dialog = page.getByRole('dialog');
    await expect(scopeLine(page, 'web')).toHaveText('Web: Sin leer: el bot no responde solo');
    await expect(dialog.getByLabel('Web')).toHaveCount(0);
    await expect(affected(page)).toHaveText('Se pausará: WhatsApp e Instagram. No cambia: Web (sin leer).');
  });

  test('estado no consultado: no afirma pausas ni ofrece actuar a ciegas', async ({ context, page }) => {
    const state = await serve(context, { control: 'abort' });
    await open(page, state, { wait: false });
    const button = pauseButton(page);
    await expect(button).toBeVisible();
    await expect(button).toHaveAttribute('aria-label', 'Estado del bot');
    await expect(button).toHaveAttribute('title', 'Estado sin leer: no se sabe qué canales están en pausa.');
    await expect(button).toBeDisabled();
  });

  for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
    test('teclado, recuperación y sin proveedores reales en ' + viewport.width + ' × ' + viewport.height, async ({ context, page }) => {
      const outside = [];
      page.on('request', request => { if (/^https?:/.test(request.url()) && !request.url().startsWith(ORIGIN)) outside.push(request.url()); });
      const state = await serve(context, { summary: withWeb({}, { paused: true, state: 'paused', outbound: false }), script: [{ apply: false, reply: 503 }] });
      await open(page, state, { viewport });
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (viewport.width >= 960) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      const button = pauseButton(page);
      await button.focus();
      await page.keyboard.press('Enter');
      const dialog = page.getByRole('dialog');
      await expect(dialog.locator('[data-affected]')).toBeVisible();
      const box = await dialog.boundingBox();
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(viewport.width);
      expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
      await dialog.getByRole('button', { name: 'Confirmar pausa' }).focus();
      await page.keyboard.press('Enter');
      await expect(dialog).toContainText('Instagram sigue activo.');
      await expect(dialog.getByRole('button', { name: 'Confirmar pausa' })).toBeEnabled();
      await dialog.getByRole('button', { name: 'Confirmar pausa' }).focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-banner="notice"]')).toContainText('Bot en pausa en Instagram y Web.');
      expect(outside).toEqual([]);
    });
  }
});
