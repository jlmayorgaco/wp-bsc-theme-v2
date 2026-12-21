const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// SEC02: secretos protegidos y rotación verificable en Ajustes · Proveedores.
//
// Misma carcasa que APP04 (página PHP real de la aplicación dentro de una carcasa de wp-admin con las hojas reales) y REST
// sintético con estado. El bundle se compila en una carpeta temporal (BSC_SEC02_OUT o la del sistema) y se sirve en lugar de
// assets/app/app.js: no se toca el árbol versionado. Toda clave es inventada. Cualquier petición fuera de example.invalid
// (un proveedor real) hace fallar la prueba.
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_SEC02_SHOTS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const ADMIN = [...ALL, 'manage_options'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };
const ME = 5;
// Claves sintéticas: nunca deben aparecer en una respuesta, en el DOM, en un atributo ni en el almacenamiento del navegador.
const OLD = 'SEC02-vigente-Qm4Xw9aa-k9Qz';
const NEW = 'SEC02-nueva-Zp7Lr2bb-77Ab';
const SMALL = [{ width: 1366, height: 768 }, { width: 390, height: 844 }];

let bundleDir = '';
test.beforeAll(async () => {
  const { build } = require('../../../tools/build-bsc-chat-app.cjs');
  const files = await build();
  bundleDir = fs.mkdtempSync(path.join(process.env.BSC_SEC02_OUT || os.tmpdir(), 'bsc-sec02-'));
  fs.writeFileSync(path.join(bundleDir, 'app.js'), files['plugins/bsc-chat/assets/app/app.js']);
});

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

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();



function seed() {
  const provider = (id, name, over = {}) => ({ id, name, configured: false, source: 'none', last4: null, updated_at: null, writable: true, connected: true, ...over });
  const providers = [
    provider('deepseek', 'BSC_CHAT_DEEPSEEK_KEY', { configured: true, source: 'file', last4: OLD.slice(-4), updated_at: iso(2000) }),
    provider('openai', 'BSC_CHAT_OPENAI_KEY', { connected: false }),
    provider('anthropic', 'BSC_CHAT_ANTHROPIC_KEY', { configured: true, source: 'env', writable: false, connected: false }),
    provider('gemini', 'BSC_CHAT_GEMINI_KEY', { connected: false }),
    provider('transcriber', 'BSC_CHAT_TRANSCRIBER_KEY'),
    provider('meta_token', 'BSC_CHAT_META_TOKEN'),
    provider('meta_app', 'BSC_CHAT_META_APP_SECRET'),
    provider('meta_verify', 'BSC_CHAT_META_VERIFY_TOKEN'),
    provider('meta_ig_token', 'BSC_CHAT_META_IG_TOKEN'),
    provider('meta_ig_app', 'BSC_CHAT_META_IG_APP_SECRET'),
    provider('meta_ig_verify', 'BSC_CHAT_META_IG_VERIFY_TOKEN'),
  ];
  const encryption = { name: 'BSC_CHAT_ENCRYPTION_KEY', configured: true, source: 'env', usable: true, updated_at: null, mismatch: false, lost: false, can_generate: false };
  const file = { path: '/srv/sintetico/bsc-chat.env', writable: true, reason: null };
  return { providers, encryption, file };
}

// Servidor sintético con estado. `plan` es un guion de fallos: cada solicitud de escritura consume un paso.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], out: [], foreign: [], plan: [], ...over };
  // Todo lo que no sea el sitio sintético sería una solicitud a un proveedor o a la red real: se bloquea y se anota.
  await context.route('**/*', (route) => { state.foreign.push(route.request().url()); return route.abort('blockedbyclient'); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(render(state.caps), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>'));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if (url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(path.join(bundleDir, 'app.js')), contentType: 'text/javascript' });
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
    state.calls.push({ endpoint, method: verb, body });
    const json = (status, data) => { state.out.push(JSON.stringify(data)); return route.fulfill({ status, json: data }); };
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 0, oldest_seconds: 0, with_agent: 0 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (!state.caps.includes('manage_options')) return json(403, {});
    const status = () => ({ providers: state.providers, encryption: state.encryption, file: state.file });
    if (endpoint === 'providers') return json(200, status());
    const m = endpoint.match(/^providers\/(\w+)$/);
    if (m && verb !== 'GET') {
      const step = state.plan.shift();
      if (step === 'lose') return route.abort('failed');
      if (typeof step === 'number') return json(step, {});
      const p = state.providers.find((x) => x.id === m[1]);
      if (!p) return json(404, {});
      if (verb === 'PUT') Object.assign(p, { configured: true, source: 'file', last4: body.value.length >= 12 ? body.value.slice(-4) : null, updated_at: new Date().toISOString() });
      if (verb === 'DELETE') Object.assign(p, { configured: false, source: 'none', last4: null, updated_at: null });
      return json(200, status());
    }
    return json(404, {});
  });
  return state;
}

const problems = new WeakMap();
async function open(page, viewport = SMALL[0]) {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + '#/ajustes/proveedores');
  await expect(page.locator('[data-providers]')).toBeVisible();
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const provider = (page, id) => page.locator('[data-provider="' + id + '"]');
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const writes = (state) => state.calls.filter((call) => call.method !== 'GET');
// Ninguna clave escrita puede quedar en el DOM (texto o atributo), en el almacenamiento ni en las respuestas.
async function expectNoKey(page, state, values = [OLD, NEW]) {
  const dom = await page.content();
  const storage = await page.evaluate(() => JSON.stringify([window.localStorage, window.sessionStorage, document.cookie]));
  const typed = await page.evaluate(() => [...document.querySelectorAll('input')].map((i) => i.value).join('|'));
  for (const value of values) {
    expect(dom).not.toContain(value);
    expect(storage).not.toContain(value);
    expect(typed).not.toContain(value);
    expect(state.out.join('')).not.toContain(value);
  }
}

test.describe('SEC02 · secretos protegidos y rotación verificable', () => {
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  for (const viewport of SMALL) {
    const size = viewport.width + 'x' + viewport.height;

    test('texto humano primero, nombre técnico como detalle y navegación nativa visible (' + size + ')', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, viewport);
      const row = provider(page, 'deepseek');
      await expect(row.getByRole('heading', { level: 3 })).toHaveText('DeepSeek');
      await expect(row.locator('[data-purpose]')).toHaveText('Permite que el asistente redacte respuestas con DeepSeek.');
      await expect(row.locator('[data-tech]')).toHaveText('Nombre técnico en el servidor: BSC_CHAT_DEEPSEEK_KEY');
      // El nombre interno no encabeza nada: ni el título, ni el estado, ni el propósito.
      for (const id of ['deepseek', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify', 'transcriber']) {
        const card = provider(page, id);
        expect(await card.getByRole('heading', { level: 3 }).innerText()).not.toMatch(/BSC_CHAT_/);
        expect(await card.locator('[data-purpose]').innerText()).not.toMatch(/BSC_CHAT_/);
        expect(await card.locator('[data-state-text]').innerText()).not.toMatch(/BSC_CHAT_/);
      }
      await expect(row.locator('[data-state-text]')).toHaveText(new RegExp('^Configurada · termina en ••••' + OLD.slice(-4) + ' · origen: archivo de entorno'));
      await expect(page.locator('[data-encryption] [data-purpose]')).toContainText('Protege los mensajes');
      await expect(page.locator('[data-encryption] [data-tech]')).toHaveText('Nombre técnico en el servidor: BSC_CHAT_ENCRYPTION_KEY');
      // Navegación nativa de WordPress a la vista (el lateral a 1366; el botón de menú de la barra a 390).
      if (viewport.width >= 782) await expect(page.locator('#adminmenuwrap')).toBeVisible();
      else await expect(page.locator('#wp-admin-bar-menu-toggle')).toBeVisible();
      await expect(page.locator('#wpadminbar')).toBeVisible();
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      await shot(page, info, 'sec02-' + size + '-proveedores');
      expect(writes(state)).toEqual([]);
      expect(state.foreign).toEqual([]);
    });

    test('rotación que falla: la clave anterior sigue vigente, se dice y se recupera con teclado (' + size + ')', async ({ context, page }, info) => {
      const state = await serve(context, { plan: [503, 'lose', 409] });
      await open(page, viewport);
      const row = provider(page, 'deepseek');
      const input = row.locator('[data-input]');
      // 1) El servidor no pudo escribir: se informa, el campo queda vacío y la terminación anterior sigue a la vista.
      await input.fill(NEW);
      await row.getByRole('button', { name: 'Reemplazar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo escribir el archivo del servidor. Agrega la línea a mano o revisa los permisos de la carpeta.');
      await expect(page.locator('[data-notice-keep]')).toHaveText('La clave anterior sigue vigente: el cambio no se aplicó.');
      await expect(input).toHaveValue('');
      await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + OLD.slice(-4));
      await expectNoKey(page, state);
      await shot(page, info, 'sec02-' + size + '-rotacion-fallida');
      // 2) Se pierde la red a mitad de camino: no se afirma nada sobre lo que no se sabe.
      await page.getByRole('button', { name: 'Cerrar aviso' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveCount(0);
      await input.fill(NEW);
      await row.getByRole('button', { name: 'Reemplazar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.');
      await expect(page.locator('[data-notice-keep]')).toHaveCount(0);
      await expectNoKey(page, state);
      // 3) Conflicto: el servidor definió la clave; se conserva y se avisa.
      await input.fill(NEW);
      await row.getByRole('button', { name: 'Reemplazar' }).click();
      await expect(page.locator('[data-notice-keep]')).toBeVisible();
      await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + OLD.slice(-4));
      // 4) Recuperación solo con teclado: escribir y pulsar Enter.
      await page.getByRole('button', { name: 'Cerrar aviso' }).click();
      await input.focus();
      await page.keyboard.type(NEW);
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-status]').first()).toContainText('Clave de DeepSeek guardada.');
      await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + NEW.slice(-4));
      await expect(input).toBeFocused();
      await expect(input).toHaveValue('');
      await expectNoKey(page, state);
      // Cada intento mandó la clave una vez, solo en la solicitud de escritura.
      expect(writes(state).map((c) => c.method + ' ' + c.endpoint)).toEqual(Array(4).fill('PUT providers/deepseek'));
      expect(state.foreign).toEqual([]);
    });
  }

  test('revocar pide confirmación, se cancela con Escape y el foco vuelve al botón', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    const row = provider(page, 'deepseek');
    await row.getByRole('button', { name: 'Borrar' }).focus();
    await page.keyboard.press('Enter');
    await expect(row.locator('[data-confirm]')).toContainText('¿Borrar la clave de DeepSeek del archivo del servidor?');
    await expect(row.getByRole('button', { name: 'Cancelar' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(row.locator('[data-confirm]')).toHaveCount(0);
    await expect(row.getByRole('button', { name: 'Borrar' })).toBeFocused();
    expect(writes(state)).toEqual([]);
    // Confirmada y con fallo: la clave sigue y se dice.
    state.plan.push(503);
    await row.getByRole('button', { name: 'Borrar' }).click();
    await row.getByRole('button', { name: 'Sí, borrar' }).click();
    await expect(page.locator('[data-notice-keep]')).toBeVisible();
    await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + OLD.slice(-4));
    // Confirmada y bien: queda sin clave.
    await page.getByRole('button', { name: 'Cerrar aviso' }).click();
    await row.getByRole('button', { name: 'Borrar' }).click();
    await row.getByRole('button', { name: 'Sí, borrar' }).click();
    await expect(row.locator('[data-state-text]')).toHaveText('Sin configurar');
  });

  test('permiso retirado a mitad de camino: la pantalla se cierra sin dejar la clave escrita', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    const row = provider(page, 'deepseek');
    state.caps = ALL; // en adelante, sin manage_options
    await row.locator('[data-input]').fill(NEW);
    await row.getByRole('button', { name: 'Reemplazar' }).click();
    await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso para administrar las claves fue retirado.');
    await expect(page.locator('[data-input]')).toHaveCount(0);
    await expectNoKey(page, state);
  });

  test('guardado correcto: la clave no queda en la pantalla, en el almacenamiento ni en las respuestas', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, SMALL[1]);
    const row = provider(page, 'openai');
    await row.locator('[data-input]').fill(NEW);
    await row.getByRole('button', { name: 'Guardar' }).click();
    await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + NEW.slice(-4));
    await expectNoKey(page, state);
    await page.reload();
    await expect(page.locator('[data-providers]')).toBeVisible();
    await expectNoKey(page, state);
    expect(JSON.stringify(writes(state).map((c) => ({ ...c, body: undefined })))).not.toContain(NEW);
    expect(state.foreign).toEqual([]);
  });

  test('CAN02: Instagram pide sus tres claves propias, con el mismo diseño que WhatsApp, y se guardan sin mezclarse', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, SMALL[0]);
    const ids = ['meta_ig_token', 'meta_ig_app', 'meta_ig_verify'];
    const labels = ['Instagram · token de acceso', 'Instagram · secreto de la aplicación', 'Instagram · token de verificación'];
    for (const [i, id] of ids.entries()) {
      const row = provider(page, id);
      await expect(row.getByRole('heading', { level: 3 })).toHaveText(labels[i]);
      await expect(row.locator('[data-purpose]')).toContainText('Instagram');
      await expect(row.locator('[data-input]')).toBeVisible();
      await expect(row.getByRole('button', { name: 'Guardar' })).toBeVisible();
      expect(await row.locator('[data-purpose]').innerText()).not.toMatch(/BSC_CHAT_/);
    }
    await expect(provider(page, 'meta_token').getByRole('heading', { level: 3 })).toHaveText('WhatsApp · token de acceso');
    await expect(provider(page, 'meta_ig_token').locator('[data-tech]')).toHaveText('Nombre técnico en el servidor: BSC_CHAT_META_IG_TOKEN');
    const row = provider(page, 'meta_ig_token');
    await row.locator('[data-input]').fill(NEW);
    await row.getByRole('button', { name: 'Guardar' }).click();
    await expect(row.locator('[data-state-text]')).toContainText('termina en ••••' + NEW.slice(-4));
    // Guardar la de Instagram no toca la de WhatsApp.
    await expect(provider(page, 'meta_token').locator('[data-state-text]')).not.toContainText('termina en');
    expect(writes(state).map((c) => c.endpoint)).toEqual(['providers/meta_ig_token']);
    await expectNoKey(page, state, [NEW]);
    expect(state.foreign).toEqual([]);
  });

  test('clave de cifrado perdida o distinta: avisa en texto humano y no ofrece generar ni cambiar', async ({ context, page }) => {
    const state = await serve(context);
    Object.assign(state.encryption, { configured: false, source: 'none', usable: false, lost: true, mismatch: false, can_generate: false });
    await open(page);
    const box = page.locator('[data-encryption]');
    await expect(box).toContainText('Faltan las claves de cifrado de esta instalación.');
    await expect(box.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
    await expect(box.locator('input')).toHaveCount(0);
    await page.locator('[data-rotation] summary').click();
    await expect(page.locator('[data-rotation]')).toContainText('La clave de cifrado no se cambia desde aquí.');
    await expect(page.locator('[data-rotation]')).toContainText('docs/chat-bsc/operacion/secretos.md');
    Object.assign(state.encryption, { configured: true, source: 'env', usable: true, lost: false, mismatch: true });
    await page.getByRole('button', { name: 'Actualizar' }).click();
    await expect(box).toContainText('La clave de cifrado no coincide con la de esta instalación.');
    expect(writes(state)).toEqual([]);
    expect(state.foreign).toEqual([]);
  });
});
