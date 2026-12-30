const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// SUP01: pausa de resultado incierto. Misma carcasa y servidor sintético que APP01, con un REST que puede perder el acuse,
// tardar, fallar la lectura siguiente, aplicar solo un canal o retirar el permiso. El bundle se compila en una carpeta
// temporal (BSC_SUP01_OUT o la del sistema) y se sirve en lugar de assets/app/app.js: no se toca el árbol versionado.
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
  bundleDir = fs.mkdtempSync(path.join(process.env.BSC_SUP01_OUT || os.tmpdir(), 'bsc-sup01-'));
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

test.describe('pausa de resultado incierto (SUP01)', () => {
  test('acuse perdido: comprueba, muestra Comprobando y luego Activo, con una sola escritura', async ({ context, page }) => {
    const state = await serve(context, {
      summary: pausedSummary(),
      script: [{ apply: true, reply: 'lose', after: s => { s.delay = 900; } }]
    });
    await open(page, state);
    await page.getByRole('button', { name: 'Reanudar canal WhatsApp' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar reanudación' }).click();
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: Comprobando');
    await expect(dialog.locator('[data-pause-note]')).toContainText('Comprobando el estado del canal');
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: Activo');
    await expect(dialog).toContainText('WhatsApp ya está activo.');
    await expect(dialog.getByRole('button', { name: 'Confirmar reanudación' })).toBeDisabled();
    expect(pauseWrites(state)).toHaveLength(1);
    expect(state.writes).toBe(1);
  });

  test('acuse perdido y lectura perdida: queda incierto, no se reenvía ni al reabrir y se resuelve al leer', async ({ context, page }) => {
    const state = await serve(context, {
      summary: pausedSummary(),
      script: [{ apply: true, reply: 'lose', after: s => { s.control = 'abort'; } }]
    });
    await open(page, state);
    await page.getByRole('button', { name: 'Reanudar canal WhatsApp' }).click();
    let dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar reanudación' }).click();
    await expect(dialog).toContainText('No se pudo confirmar el cambio en WhatsApp ni leer su estado. No se vuelve a enviar hasta comprobarlo.');
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: Sin confirmar');
    await expect(dialog.getByRole('button', { name: 'Confirmar reanudación' })).toHaveCount(0);
    // Comprobar de nuevo con la lectura aún caída no habilita el envío.
    await dialog.getByRole('button', { name: 'Comprobar de nuevo' }).click();
    await expect(dialog.getByRole('button', { name: 'Comprobar de nuevo' })).toBeEnabled();
    await expect(dialog.getByRole('button', { name: 'Confirmar reanudación' })).toHaveCount(0);
    // Cerrar y reabrir conserva el bloqueo.
    await dialog.getByRole('button', { name: 'Cancelar' }).click();
    await expect(dialog).toBeHidden();
    await page.getByRole('button', { name: 'Reanudar canal WhatsApp' }).click();
    dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('No se vuelve a enviar hasta comprobarlo.');
    await expect(dialog.getByRole('button', { name: 'Confirmar reanudación' })).toHaveCount(0);
    expect(pauseWrites(state)).toHaveLength(1);
    // La lectura vuelve: se informa el estado real y no se escribe otra vez.
    state.control = null;
    await dialog.getByRole('button', { name: 'Comprobar de nuevo' }).click();
    await expect(dialog).toContainText('WhatsApp ya está activo.');
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: Activo');
    expect(pauseWrites(state)).toHaveLength(1);
    expect(state.writes).toBe(1);
  });

  test('sin respuesta (timeout) tras aplicar: se da por incierto y se comprueba, sin reenviar', async ({ context, page }) => {
    const state = await serve(context, { script: [{ apply: true, reply: 'hang' }] });
    await page.clock.install();
    await open(page, state);
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(dialog).toContainText('Aplicando…');
    await page.clock.fastForward(16000);
    await expect(dialog).toContainText('WhatsApp ya está en pausa.');
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: En pausa');
    expect(pauseWrites(state)).toHaveLength(1);
    expect(state.writes).toBe(1);
  });

  test('éxito parcial: un canal sí y otro no; el alcance no cambia solo y el reintento reutiliza la clave', async ({ context, page }) => {
    const state = await serve(context, { script: [{ apply: true, reply: 'ok' }, { apply: false, reply: 503 }] });
    await open(page, state);
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(dialog).toContainText('El cambio no llegó a aplicarse: Instagram sigue activo. Se aplicó a 1 de 2 canales. Puedes volver a intentarlo.');
    await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: En pausa');
    await expect(scopeLine(page, 'instagram')).toHaveText('Instagram: Activo');
    await expect(dialog.getByLabel('Todos los canales')).toBeChecked();
    await expect(dialog.getByLabel('WhatsApp')).toHaveCount(0);
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.locator('[data-banner="notice"]')).toContainText('Bot en pausa en Instagram.');
    const writes = pauseWrites(state);
    expect(writes.map(w => w.body.channel)).toEqual(['whatsapp', 'instagram', 'instagram']);
    // Lo no aplicado se reintenta con la misma clave (el servidor la reconoce); lo aplicado no se vuelve a enviar.
    expect(writes[2].key).toBe(writes[1].key);
    expect(state.writes).toBe(2);
  });

  test('versión conflictiva: refresca el estado sin confirmar de nuevo y la siguiente acción lleva la versión vigente', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, state);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    state.summary.channels[0].version = 4; // otra persona tocó el canal después de abrir el diálogo
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(dialog).toContainText('El canal cambió o tiene incidencias pendientes de revisión. No se aplicó ningún cambio.');
    expect(pauseWrites(state)).toHaveLength(1);
    expect(state.writes || 0).toBe(0);
    await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.locator('[data-banner="notice"]')).toContainText('Bot en pausa en WhatsApp e Instagram.');
    expect(pauseWrites(state).filter(w => w.body.channel === 'whatsapp').at(-1).body.version).toBe(4);
  });

  test('permiso retirado durante el diálogo: se cierra, se avisa y no se escribe nada más', async ({ context, page }) => {
    const state = await serve(context, { script: [{ apply: false, reply: 403, after: s => { s.summary.can_pause = false; } }] });
    await open(page, state);
    await page.getByRole('button', { name: 'Pausar bot' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.locator('[data-banner="notice"]')).toHaveText('Ya no tienes permiso para pausar o reanudar el bot.');
    await expect(page.locator('.bsc-app__button--pause')).toBeHidden();
    expect(pauseWrites(state)).toHaveLength(1);
    expect(state.writes || 0).toBe(0);
  });

  test('sin can_pause no se ofrece el botón de pausa', async ({ context, page }) => {
    const state = await serve(context, { summary: summary({ can_pause: false }) });
    await open(page, state);
    await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Pausar bot' })).toHaveCount(0);
    await expect(page.locator('.bsc-app__button--pause')).toBeHidden();
  });

  for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
    test('alcance por canal, Web aparte, teclado y sin proveedores reales en ' + viewport.width + ' × ' + viewport.height, async ({ context, page }) => {
      const outside = [];
      page.on('request', request => { if (/^https?:/.test(request.url()) && !request.url().startsWith(ORIGIN)) outside.push(request.url()); });
      const withWeb = summary();
      withWeb.channels.push({ channel: 'web', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 1, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 0, failed_jobs: 0 });
      const state = await serve(context, { summary: withWeb });
      await open(page, state, { viewport });
      await expect(page.locator('#wpadminbar')).toBeVisible();
      if (viewport.width >= 960) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      const button = page.locator('.bsc-app__button--pause');
      await button.focus();
      await page.keyboard.press('Enter');
      const dialog = page.getByRole('dialog');
      await expect(dialog).toBeVisible();
      await expect(scopeLine(page, 'whatsapp')).toHaveText('WhatsApp: Activo');
      await expect(scopeLine(page, 'instagram')).toHaveText('Instagram: Activo');
      await expect(scopeLine(page, 'web')).toHaveText('Web: Activo');
      const box = await dialog.boundingBox();
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(viewport.width);
      expect(box.y + box.height).toBeLessThanOrEqual(viewport.height);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      await expect(button).toBeFocused();
      expect(pauseWrites(state)).toHaveLength(0);
      expect(outside).toEqual([]);
    });
  }
});
