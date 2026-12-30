const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Ajustes y Equipo dentro de la aplicación de Chat BSC en wp-admin (APP04).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_APP04_SHOTS || '';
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

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();


const ADMIN = [...ALL, 'manage_options'];
// Una clave sintética: nunca debe aparecer en una respuesta, en el DOM ni en el almacenamiento del navegador.
const CANARY = 'clave-sintetica-Abc123-0001';

function seed() {
  const provider = (id, name, over = {}) => ({ id, name, configured: false, source: 'none', last4: null, updated_at: null, writable: true, connected: true, ...over });
  const providers = [
    provider('deepseek', 'BSC_CHAT_DEEPSEEK_KEY', { configured: true, source: 'file', last4: 'k9Qz', updated_at: iso(2000) }),
    provider('openai', 'BSC_CHAT_OPENAI_KEY', { connected: false }),
    provider('anthropic', 'BSC_CHAT_ANTHROPIC_KEY', { configured: true, source: 'env', writable: false, connected: false }),
    provider('gemini', 'BSC_CHAT_GEMINI_KEY', { writable: false, connected: false }),
    provider('transcriber', 'BSC_CHAT_TRANSCRIBER_KEY'),
    provider('meta_token', 'BSC_CHAT_META_TOKEN'),
    provider('meta_app', 'BSC_CHAT_META_APP_SECRET'),
    provider('meta_verify', 'BSC_CHAT_META_VERIFY_TOKEN'),
    provider('meta_ig_token', 'BSC_CHAT_META_IG_TOKEN'),
    provider('meta_ig_app', 'BSC_CHAT_META_IG_APP_SECRET'),
    provider('meta_ig_verify', 'BSC_CHAT_META_IG_VERIFY_TOKEN'),
  ];
  const encryption = { name: 'BSC_CHAT_ENCRYPTION_KEY', configured: false, source: 'none', usable: false, updated_at: null, mismatch: false, lost: false, can_generate: true };
  const file = { path: '/srv/sintetico/bsc-chat.env', writable: true, reason: null };
  const setting = (name, state) => ({ name, state });
  const step = (id, state, over = {}) => ({ id, state, ...over });
  const channels = [
    {
      channel: 'whatsapp', state: 'partial', can_activate: false, next: { step: 'config', action: 'set_settings' },
      steps: [
        step('config', 'pending', { detail: 'missing_settings', settings: [setting('BSC_CHAT_WHATSAPP_ENABLED', 'valid'), setting('BSC_CHAT_WA_TOKEN', 'missing'), setting('BSC_CHAT_WA_SECRET', 'malformed')] }),
        step('webhook', 'pending', { detail: 'blocked_by_config' }),
        step('templates', 'pending', { detail: 'templates_incomplete', progress: { approved: 1, expected: 3 } }),
        step('inbound', 'unchecked', { detail: 'source_unavailable' }),
        step('outbound', 'pending', { detail: 'no_record' }),
      ],
    },
    {
      channel: 'instagram', state: 'complete', can_activate: true, next: null,
      steps: ['config', 'webhook', 'templates', 'inbound', 'outbound'].map((id) => step(id, 'done', { at: iso(600), ...(id === 'config' ? { settings: [setting('BSC_CHAT_IG_TOKEN', 'valid')] } : {}) })),
    },
    {
      channel: 'web', state: 'partial', can_activate: false, next: { step: 'pause', action: 'cover_web_pause' },
      steps: [step('config', 'done', { at: iso(900) }), step('webhook', 'not_applicable'), step('templates', 'not_applicable'), step('inbound', 'done', { at: iso(500) }), step('outbound', 'pending', { detail: 'no_record' }), step('pause', 'pending', { detail: 'not_covered' })],
    },
  ];
  const audit = [
    { id: 7, at: iso(10), actor: { id: 5, name: 'Marcela' }, action: 'export.ready', entity: 'privacy', ref: 'exp-007' },
    { id: 6, at: iso(30), actor: { id: 5, name: 'Marcela' }, action: 'review.requested', entity: 'privacy', ref: 'rev-006' },
    { id: 5, at: iso(60), actor: { id: null }, action: '', entity: 'config', ref: '' },
    { id: 4, at: iso(90), actor: { id: 6, name: '' }, action: 'published', entity: 'config', ref: 'cfg-4' },
    { id: 3, at: iso(120), actor: { id: 5, name: 'Marcela' }, action: 'taken', entity: 'thread.state', ref: 'thr-3' },
    { id: 2, at: iso(180), actor: { id: 6, name: 'Paula' }, action: 'created', entity: 'note', ref: 'note-2' },
    { id: 1, at: iso(240), actor: { id: 5, name: 'Marcela' }, action: 'erase.done', entity: 'privacy', ref: 'era-001' },
  ];
  const team = {
    settings: { auto_assign: false, max_wait_seconds: 900 },
    review: { waiting: 3, oldest_seconds: 754, on_duty: 1 },
    members: [
      { user_id: 5, name: 'Marcela', configured: true, available: true, on_duty: true, load: 2, windows: ['1 09:00-13:00', '1 14:00-18:00'], timezone: 'America/Bogota' },
      { user_id: 6, name: 'Paula', configured: false, available: false, on_duty: false, load: 0, windows: [], timezone: 'America/Bogota' },
      { user_id: 8, name: 'Tomás', configured: true, available: false, on_duty: false, load: 1, windows: ['3 10:00-12:00'], timezone: 'Asia/Tokyo' },
    ],
  };
  return { providers, encryption, file, channels, audit, team };
}

// Servidor sintético con estado. Todo cuelga del contexto, así varias pestañas comparten servidor.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ADMIN, calls: [], keys: new Map(), out: [], down: false, lose: null, mode: 'supervised', delay: 0, status: {}, pageSize: 4, exportId: 'a'.repeat(32), expired: false, found: 'clienta@example.test', version: 'v1', eraseState: 'done', ...over };
  const allowed = (cap) => state.caps.includes(cap);
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps), state.mode), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>'));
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
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams, time: Date.now() };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    const json = (status, data, headers) => { state.out.push(JSON.stringify(data)); return route.fulfill({ status, json: data, headers }); };
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const need = endpoint.startsWith('team') ? 'bsc_chat_assign' : 'bsc_chat_configure';
    if (!allowed(need)) return json(403, {});
    if (endpoint.startsWith('providers') && !allowed('manage_options')) return json(403, {});
    if (endpoint.startsWith('audit/privacy') && !allowed('bsc_chat_privacy')) return json(403, {});
    const fail = state.status[verb + ' ' + endpoint] || state.status[endpoint];
    if (fail) {
      if (fail.once) delete state.status[state.status[verb + ' ' + endpoint] ? verb + ' ' + endpoint : endpoint];
      return json(fail.status || fail, {});
    }
    // Idempotencia: la misma clave con el mismo cuerpo repite la respuesta; con otro cuerpo es 409.
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (status, data) => {
      if (write) state.keys.set(call.key, { post: req.postData(), status, json: data });
      state.effects = (state.effects || 0) + (write ? 1 : 0);
      if (write && state.lose && endpoint.includes(state.lose)) { state.lose = null; return route.abort('failed'); }
      return json(status, data);
    };

    // ---- Canales ----
    if (endpoint === 'channel-setup') return json(200, { degraded: !!state.degraded, channels: state.channels });

    // ---- Proveedores ----
    const status = () => ({ providers: state.providers, encryption: state.encryption, file: state.file });
    if (endpoint === 'providers') return json(200, status());
    if (endpoint === 'providers/encryption/generate') {
      if (state.encryption.configured || state.encryption.lost || state.encryption.mismatch || body.confirm !== true) return json(409, {});
      Object.assign(state.encryption, { configured: true, source: 'file', usable: true, updated_at: new Date().toISOString(), can_generate: false });
      return done(200, status());
    }
    let m = endpoint.match(/^providers\/(\w+)$/);
    if (m) {
      const p = state.providers.find((x) => x.id === m[1]);
      if (!p) return json(404, {});
      if (p.source === 'env' || p.source === 'constant') return json(409, {});
      if (verb === 'PUT') {
        if (!/^[\x21\x23-\x26\x28-\x5b\x5d-\x5f\x61-\x7e]{8,512}$/.test(body.value)) return json(400, {});
        Object.assign(p, { configured: true, source: 'file', last4: body.value.length >= 12 ? body.value.slice(-4) : null, updated_at: new Date().toISOString() });
        return done(200, status());
      }
      if (verb === 'DELETE') {
        if (body.confirm !== true) return json(400, {});
        Object.assign(p, { configured: false, source: 'none', last4: null, updated_at: null });
        return done(200, status());
      }
    }

    // ---- Auditoría y privacidad ----
    if (endpoint === 'audit') {
      let rows = state.audit.filter((i) => (!url.searchParams.get('actor') || String(i.actor.id) === url.searchParams.get('actor')) && (!url.searchParams.get('entity') || i.entity.split('.')[0] === url.searchParams.get('entity')) && (!url.searchParams.get('action') || i.action === url.searchParams.get('action')));
      const from = Number(url.searchParams.get('cursor') || 0);
      const page = rows.slice(from, from + state.pageSize);
      return json(200, { items: page, next_cursor: from + state.pageSize < rows.length ? String(from + state.pageSize) : null, privacy: state.privacyFlag !== false && allowed('bsc_chat_privacy') });
    }
    if (endpoint === 'audit/privacy/review') {
      if (body.email !== state.found) return json(200, { found: false, counts: [], total: 0, version: state.version });
      return done(200, { found: true, counts: [{ label: 'Mensajes', count: 3 }, { label: 'Preferencias', count: 1 }, { label: 'Perfil de piel', count: 1 }], total: 5, version: state.version, truncated: !!state.truncated });
    }
    if (endpoint === 'audit/privacy/export') return done(200, { export_id: state.exportId, expires_at: new Date(Date.now() + 15 * 60000).toISOString(), rows: 5 });
    if (endpoint === 'audit/privacy/exports/' + state.exportId + '/download') {
      if (state.expired || state.downloaded) return json(410, {});
      state.downloaded = true;
      return done(200, { rows: [{ tabla: 'mensajes', total: 3 }, { tabla: 'preferencias', total: 1 }, { tabla: 'perfil', total: 1 }, { tabla: 'a', total: 0 }, { tabla: 'b', total: 0 }] });
    }
    if (endpoint === 'audit/privacy/erase') {
      if (body.version !== state.version) return json(409, {});
      if (body.confirmation.toLowerCase() !== ('BORRAR ' + body.email).toLowerCase()) return json(400, {});
      state.erased = (state.erased || 0) + 1;
      return done(200, { state: state.eraseState, removed: 1, note: 'Se conservan bajas y referencias contables.' });
    }

    // ---- Equipo ----
    if (endpoint === 'team') return json(200, state.team);
    if (endpoint === 'team/settings') {
      if (typeof body.auto_assign !== 'boolean' || body.max_wait_seconds < 60 || body.max_wait_seconds > 86400) return json(400, {});
      state.team.settings = { auto_assign: body.auto_assign, max_wait_seconds: body.max_wait_seconds };
      return done(200, {});
    }
    if (endpoint === 'team/shifts') {
      const member = state.team.members.find((x) => x.user_id === body.user_id);
      if (!member || !Array.isArray(body.windows) || body.windows.length > 28) return json(400, {});
      Object.assign(member, { timezone: body.timezone, available: body.available, windows: body.windows, configured: true, on_duty: body.available && body.windows.length > 0 });
      return done(200, {});
    }
    return json(404, {});
  });
  return state;
}

const writes = (state, endpoint) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint === endpoint);
const reads = (state, endpoint) => state.calls.filter((call) => call.method === 'GET' && call.endpoint === endpoint);

const problems = new WeakMap();
async function open(page, hash, viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-set') {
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
const provider = (page, id) => page.locator('[data-provider="' + id + '"]');
const hash = (page) => page.evaluate(() => window.location.hash);
// Ninguna clave escrita puede quedar en el DOM (ni en un atributo), en el almacenamiento ni en las respuestas.
async function expectNoKey(page, state, value = CANARY) {
  expect(await page.content()).not.toContain(value);
  expect(await page.evaluate(() => JSON.stringify([window.localStorage, window.sessionStorage]))).not.toContain(value);
  expect(state.out.join('')).not.toContain(value);
}

test.describe('Ajustes y Equipo en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('las cuatro pantallas viven en #/ajustes/... y #/equipo/... sin recargar y con el foco en el título', async ({ context, page }) => {
    await serve(context, { mode: 'simulation' });
    await open(page, '#/ajustes/canales');
    await page.evaluate(() => { window.__marca = 'viva'; });
    for (const [label, route, title] of [['Proveedores', 'proveedores', 'Proveedores'], ['Auditoría y privacidad', 'privacidad', 'Auditoría y privacidad'], ['Canales', 'canales', 'Activación de canales']]) {
      await page.locator('.bsc-app__tabs a', { hasText: label }).first().click();
      expect(await hash(page)).toBe('#/ajustes/' + route);
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(title);
      await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
      await expect(page).toHaveTitle(new RegExp('^' + title + ' ‹ Chat BSC'));
      await expect(page.locator('#adminmenuwrap')).toBeVisible();
    }
    await page.evaluate(() => { window.location.hash = '#/equipo/horarios'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Equipo');
    await expect(page).toHaveTitle(/^Equipo ‹ Chat BSC/);
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await page.goBack();
    expect(await hash(page)).toBe('#/ajustes/canales');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Activación de canales');
  });

  test('sin el permiso de configurar o de asignar, la sección no existe en la navegación', async ({ context, page }) => {
    await serve(context, { caps: ['bsc_chat_read', 'bsc_chat_assign'] });
    await open(page, '#/equipo/horarios');
    await page.evaluate(() => { window.location.hash = '#/ajustes/canales'; });
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Sin acceso');
    await expect(page.locator('[data-view="settings-channels"]')).toHaveCount(0);
  });

  // ---------------------------------------------------------------------------------------------------- Canales
  test.describe('Canales (ADM14)', () => {
    test('muestra pasos, siguiente paso, estados y ajustes sin valores secretos; solo lee', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/canales');
      const wa = page.locator('[data-channel="whatsapp"]');
      await expect(wa.getByRole('heading', { name: 'WhatsApp' })).toBeVisible();
      await expect(wa.locator('.bsc-set__state')).toHaveText('Configuración parcial');
      await expect(wa.locator('[data-next]')).toHaveText('Siguiente paso: Configuración presente. Completa en el servidor los ajustes marcados como «Falta», «Apagado» o «Forma incorrecta». Sus valores no se escriben aquí.');
      await expect(wa.locator('[data-activation]')).toHaveText('No se puede activar: 5 pasos pendientes.');
      await expect(wa.locator('[data-step="config"] .bsc-set__detail')).toHaveText('Falta configurar: BSC_CHAT_WA_TOKEN. Revisa el formato de: BSC_CHAT_WA_SECRET.');
      await expect(wa.locator('[data-step="config"] [data-step-state]')).toHaveText('Pendiente');
      await expect(wa.locator('[data-setting="BSC_CHAT_WHATSAPP_ENABLED"]')).toContainText('Presente · encendida');
      await expect(wa.locator('[data-setting="BSC_CHAT_WA_TOKEN"]')).toContainText('Falta');
      await expect(wa.locator('[data-setting="BSC_CHAT_WA_SECRET"]')).toContainText('Forma incorrecta');
      await expect(wa.locator('[data-step="webhook"] .bsc-set__detail')).toHaveText('Primero completa la configuración.');
      await expect(wa.locator('[data-step="templates"] .bsc-set__detail')).toHaveText('Aprobadas: 1 de 3.');
      await expect(wa.locator('[data-step="inbound"] [data-step-state]')).toHaveText('Sin comprobar');
      await expect(wa.locator('[data-step="outbound"] .bsc-set__detail')).toHaveText('Todavía no se envió ningún mensaje de prueba.');
      const ig = page.locator('[data-channel="instagram"]');
      await expect(ig.locator('.bsc-set__state')).toHaveText('Completo');
      await expect(ig.locator('[data-activation]')).toHaveText('Listo para activar: todos los pasos están cumplidos.');
      await expect(ig.locator('[data-step="webhook"] [data-step-state]')).toHaveText('Cumplido');
      await expect(ig.locator('[data-step="webhook"] .bsc-set__note')).toContainText('Comprobado el');
      const web = page.locator('[data-channel="web"]');
      await expect(web.locator('[data-activation]')).toHaveText('No se puede activar: 2 pasos pendientes.');
      await expect(web.locator('[data-step="webhook"] .bsc-set__note')).toHaveText('Este canal no usa este paso.');
      await expect(web.locator('[data-step="pause"] .bsc-set__tag')).toHaveText('Prerrequisito de producción del canal web');
      await expect(web.locator('[data-step="pause"] .bsc-set__detail')).toContainText('no se puede activar en producción.');
      await expect(web.locator('[data-next]')).toContainText('Siguiente paso: La pausa del Centro de control cubre el canal web. Extiende la pausa');
      await shot(page, info, 'app04-1440-canales');
      expect(state.calls.filter((c) => c.method !== 'GET')).toEqual([]);
      expect(reads(state, 'channel-setup')).toHaveLength(1);
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(status(page)).toHaveText('Lista actualizada.');
      expect(reads(state, 'channel-setup')).toHaveLength(2);
    });

    test('registros degradados, lista vacía, primera lectura fallida con reintento y lectura fallida con la última lista', async ({ context, page }) => {
      const state = await serve(context, { degraded: true, status: { 'channel-setup': { status: 500, once: true } } });
      await open(page, '#/ajustes/canales');
      await expect(page.locator('[data-load-text]')).toHaveText('No se pudo leer el estado de los canales.');
      await page.getByRole('button', { name: 'Reintentar' }).click();
      await expect(page.locator('[data-degraded]')).toHaveText('No se pudieron leer todos los registros locales. Los pasos que dependen de ellos aparecen como «Sin comprobar».');
      state.status['channel-setup'] = { status: 503, once: true };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
      await expect(page.locator('[data-channel]')).toHaveCount(3);
      await page.getByRole('button', { name: 'Cerrar aviso' }).click();
      await expect(page.locator('[data-notice]')).toHaveCount(0);
      state.channels = [];
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-empty]')).toHaveText('No hay canales para mostrar.');
    });

    test('permiso retirado y sesión vencida reemplazan la pantalla por su estado', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/ajustes/canales');
      await expect(page.locator('[data-channel]')).toHaveCount(3);
      state.status['channel-setup'] = { status: 403 };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso para ver la activación de canales fue retirado.');
      await expect(page.locator('[data-channel]')).toHaveCount(0);
      delete state.status['channel-setup'];
      await open(page, '#/ajustes/canales');
      await expect(page.locator('[data-channel]')).toHaveCount(3);
      state.status['channel-setup'] = { status: 401 };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-state="session"]')).toContainText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
    });
  });

  // ------------------------------------------------------------------------------------------------- Proveedores
  test.describe('Proveedores (ADM20)', () => {
    test('estados de cada proveedor, campo de clave sin valor y textos de ayuda', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/proveedores');
      await expect(provider(page, 'deepseek').locator('[data-state-text]')).toHaveText(/^Configurada · termina en ••••k9Qz · origen: archivo de entorno · actualizada el /);
      await expect(provider(page, 'openai').locator('[data-state-text]')).toHaveText('Sin configurar');
      await expect(provider(page, 'openai')).toContainText('Este proveedor aún no tiene conexión en el chat: puedes dejar la clave lista.');
      await expect(provider(page, 'anthropic').locator('[data-state-text]')).toHaveText('Configurada · origen: definida en el servidor (solo lectura)');
      await expect(provider(page, 'anthropic')).toContainText('Esta clave la define el servidor. Para cambiarla hay que editar el entorno del servidor o wp-config.php.');
      await expect(provider(page, 'anthropic').locator('input')).toHaveCount(0);
      await expect(provider(page, 'gemini').locator('.bsc-set__manual')).toHaveText('Agrega esta línea al archivo del servidor (/srv/sintetico/bsc-chat.env). BSC_CHAT_GEMINI_KEY= seguida de la clave.');
      await expect(page.locator('[data-file-state]')).toHaveText('El archivo se puede escribir desde aquí.');
      await expect(page.locator('[data-file-manual]')).toContainText('Ubicación: /srv/sintetico/bsc-chat.env.');
      await expect(page.locator('[data-encryption-state]')).toHaveText('Sin configurar');
      // Ningún campo de clave recibe un valor; todos son de contraseña, sin autocompletar y con 512 caracteres como máximo.
      const inputs = page.locator('[data-input]');
      // CAN02 incorpora tres credenciales independientes de las de WhatsApp.
      await expect(inputs).toHaveCount(9);
      for (const key of ['meta_ig_token', 'meta_ig_app', 'meta_ig_verify']) {
        await expect(provider(page, key).locator('[data-input]')).toHaveCount(1);
      }
      for (const input of await inputs.all()) {
        await expect(input).toHaveAttribute('type', 'password');
        await expect(input).toHaveAttribute('autocomplete', 'new-password');
        await expect(input).toHaveAttribute('maxlength', '512');
        await expect(input).toHaveValue('');
      }
      await expect(provider(page, 'deepseek').getByLabel('Reemplazar la clave de DeepSeek')).toBeVisible();
      await expect(provider(page, 'openai').getByLabel('Clave de OpenAI')).toBeVisible();
      await expect(provider(page, 'deepseek').getByRole('button', { name: 'Reemplazar' })).toBeVisible();
      await expect(provider(page, 'deepseek').getByRole('button', { name: 'Borrar' })).toBeVisible();
      await expect(provider(page, 'openai').getByRole('button', { name: 'Borrar' })).toHaveCount(0);
      await page.locator('.bsc-set__backup summary').click();
      await expect(page.locator('.bsc-set__backup')).toContainText('UpdraftPlus no lo copia por omisión');
      await expect(page.locator('.bsc-set__backup')).toContainText('wp option delete bsc_chat_key_witness');
      await shot(page, info, 'app04-1440-proveedores');
      expect(state.calls.filter((c) => c.method !== 'GET')).toEqual([]);
    });

    test('guardar una clave: PUT con clave de idempotencia, el campo se vacía y la clave no vuelve a ningún lado', async ({ context, page }, info) => {
      const state = await serve(context, { delay: 120 });
      await open(page, '#/ajustes/proveedores');
      const row = provider(page, 'openai');
      await row.locator('[data-input]').fill(CANARY);
      await row.getByRole('button', { name: 'Guardar' }).dblclick();
      await expect(status(page)).toHaveText('Clave de OpenAI guardada. Guardada; este proveedor aún no tiene conexión en el chat.');
      // El doble clic es una sola solicitud.
      const [save, ...rest] = writes(state, 'providers/openai');
      expect(rest).toEqual([]);
      expect(save.method).toBe('PUT');
      expect(save.body).toEqual({ value: CANARY });
      expect(save.key).toMatch(UUID);
      expect(save.nonce).toBe('fixture-nonce');
      await expect(row.locator('[data-input]')).toHaveValue('');
      await expect(row.locator('[data-input]')).toBeFocused();
      await expect(row.locator('[data-state-text]')).toHaveText(/^Configurada · termina en ••••0001 · origen: archivo de entorno/);
      await expect(row.getByRole('button', { name: 'Reemplazar' })).toBeVisible();
      await expectNoKey(page, state);
      await shot(page, info, 'app04-1440-proveedores-guardada');
      // Una segunda acción usa otra clave de idempotencia.
      await row.locator('[data-input]').fill(CANARY + '2');
      await row.getByRole('button', { name: 'Reemplazar' }).click();
      await expect(row.locator('[data-state-text]')).toContainText('••••0012');
      expect(writes(state, 'providers/openai')[1].key).not.toBe(save.key);
      await expectNoKey(page, state, CANARY + '2');
    });

    test('formato inválido: no se envía nada, el campo se vacía y el foco vuelve a él', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/ajustes/proveedores');
      const input = provider(page, 'transcriber').locator('[data-input]');
      for (const bad of ['corta', 'tiene espacios aqui', 'comilla"doble-1234', "comilla'simple-1234", 'barra\\invertida-123', 'x'.repeat(8) + '`']) {
        await input.fill(bad);
        await provider(page, 'transcriber').getByRole('button', { name: 'Guardar' }).click();
        await expect(page.locator('[data-notice-text]')).toHaveText('La clave no tiene un formato válido: de 8 a 512 caracteres, sin espacios, comillas ni barra invertida.');
        await expect(input).toHaveValue('');
        await expect(input).toBeFocused();
      }
      expect(state.calls.filter((c) => c.method !== 'GET')).toEqual([]);
    });

    test('fallos del servidor: 503 vuelve a leer, 409 también, y en todos el campo queda vacío', async ({ context, page }) => {
      const state = await serve(context, { status: { 'PUT providers/openai': { status: 503, once: true } } });
      await open(page, '#/ajustes/proveedores');
      const input = provider(page, 'openai').locator('[data-input]');
      await input.fill(CANARY);
      await provider(page, 'openai').getByRole('button', { name: 'Guardar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo escribir el archivo del servidor. Agrega la línea a mano o revisa los permisos de la carpeta.');
      await expect(input).toHaveValue('');
      await expect.poll(() => reads(state, 'providers').length).toBe(2);
      await expectNoKey(page, state);
      // 400 del servidor y error genérico: no vuelven a leer.
      state.status['PUT providers/openai'] = { status: 400, once: true };
      await input.fill(CANARY);
      await provider(page, 'openai').getByRole('button', { name: 'Guardar' }).click();
      await expect(page.locator('[data-notice-text]')).toContainText('La clave no tiene un formato válido');
      state.status['PUT providers/openai'] = { status: 500, once: true };
      await input.fill(CANARY);
      await provider(page, 'openai').getByRole('button', { name: 'Guardar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.');
      await expect(input).toHaveValue('');
      expect(reads(state, 'providers')).toHaveLength(2);
      // Una respuesta perdida deja el campo vacío y no repite nada por su cuenta.
      state.lose = 'providers/openai';
      await input.fill(CANARY);
      await provider(page, 'openai').getByRole('button', { name: 'Guardar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.');
      await expect(input).toHaveValue('');
      await expectNoKey(page, state);
      state.status['PUT providers/deepseek'] = { status: 409, once: true };
      await provider(page, 'deepseek').locator('[data-input]').fill(CANARY);
      await provider(page, 'deepseek').getByRole('button', { name: 'Reemplazar' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('Esa clave ya la define el servidor, o ya existe, y no se puede cambiar desde aquí.');
      await expect.poll(() => reads(state, 'providers').length).toBe(3);
    });

    test('borrar una clave: confirmación en línea, Escape y Cancelar devuelven el foco y solo «Sí, borrar» envía', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/proveedores');
      const row = provider(page, 'deepseek');
      await row.getByRole('button', { name: 'Borrar' }).click();
      const ask = row.getByRole('group', { name: 'Confirmar' });
      await expect(ask).toContainText('¿Borrar la clave de DeepSeek del archivo del servidor? El proveedor queda sin clave.');
      await expect(ask.getByRole('button', { name: 'Cancelar' })).toBeFocused();
      await shot(page, info, 'app04-1440-proveedores-borrar');
      await page.keyboard.press('Escape');
      await expect(ask).toHaveCount(0);
      await expect(row.getByRole('button', { name: 'Borrar' })).toBeFocused();
      await row.getByRole('button', { name: 'Borrar' }).click();
      await ask.getByRole('button', { name: 'Cancelar' }).click();
      await expect(row.getByRole('button', { name: 'Borrar' })).toBeFocused();
      expect(writes(state, 'providers/deepseek')).toEqual([]);
      await row.getByRole('button', { name: 'Borrar' }).click();
      await ask.getByRole('button', { name: 'Sí, borrar' }).click();
      await expect(status(page)).toHaveText('Clave de DeepSeek borrada.');
      const [del] = writes(state, 'providers/deepseek');
      expect(del.method).toBe('DELETE');
      expect(del.body).toEqual({ confirm: true });
      expect(del.key).toMatch(UUID);
      await expect(row.locator('[data-state-text]')).toHaveText('Sin configurar');
      await expect(row.locator('[data-input]')).toBeFocused();
      await expect(row.getByRole('button', { name: 'Borrar' })).toHaveCount(0);
    });

    test('clave de cifrado: «Generar» pide confirmación, solo se envía al confirmar y la clave nunca se muestra', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/proveedores');
      await expect(page.locator('[data-encryption]')).toContainText('Esta clave cifra los datos del módulo y no se edita aquí: cambiarla deja ilegibles los datos que ya están cifrados.');
      await page.getByRole('button', { name: 'Generar clave' }).click();
      const ask = page.locator('[data-encryption]').getByRole('group', { name: 'Confirmar' });
      await expect(ask).toContainText('Se generará una clave aleatoria de 32 bytes y se guardará en el archivo del servidor. Solo se puede hacer una vez y no se muestra. ¿Generarla?');
      await expect(ask.getByRole('button', { name: 'Cancelar' })).toBeFocused();
      await page.keyboard.press('Escape');
      await expect(page.getByRole('button', { name: 'Generar clave' })).toBeFocused();
      await page.getByRole('button', { name: 'Generar clave' }).click();
      await ask.getByRole('button', { name: 'Cancelar' }).click();
      expect(writes(state, 'providers/encryption/generate')).toEqual([]);
      await page.getByRole('button', { name: 'Generar clave' }).click();
      await shot(page, info, 'app04-1440-proveedores-generar');
      await ask.getByRole('button', { name: 'Sí, generar' }).dblclick();
      await expect(status(page)).toHaveText('Clave de cifrado generada. No se muestra: queda guardada en el archivo del servidor.');
      const calls = writes(state, 'providers/encryption/generate');
      expect(calls).toHaveLength(1);
      expect(calls[0].body).toEqual({ confirm: true });
      expect(calls[0].key).toMatch(UUID);
      await expect(page.locator('[data-encryption-state]')).toHaveText(/^Configurada · origen: archivo de entorno · actualizada el /);
      await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
      expect(state.out.join('')).not.toMatch(/base64|[A-Za-z0-9+/]{43}=/);
    });

    test('clave de cifrado perdida, distinta o con forma incorrecta: no se ofrece generar y se explica', async ({ context, page }, info) => {
      const state = await serve(context, {});
      state.encryption = { ...state.encryption, lost: true, can_generate: false };
      await open(page, '#/ajustes/proveedores');
      await expect(page.locator('[data-encryption]')).toContainText('Faltan las claves de cifrado de esta instalación. Restaura BSC_CHAT_ENCRYPTION_KEY desde tu copia segura; generar otra dejaría ilegibles los datos.');
      await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
      await expect(page.locator('[data-encryption] .bsc-set__manual')).toHaveCount(0);
      await shot(page, info, 'app04-1440-proveedores-clave-perdida');
      state.encryption = { ...state.encryption, lost: false, mismatch: true, configured: true, source: 'file', usable: true };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-encryption]')).toContainText('La clave de cifrado no coincide con la de esta instalación. El módulo no arranca con ella: restaura la original desde tu copia segura.');
      state.encryption = { ...state.encryption, mismatch: false, usable: false };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-encryption-state]')).toContainText('con forma incorrecta');
      await expect(page.locator('[data-encryption]')).toContainText('La clave presente no tiene la forma que el módulo exige (base64 de al menos 32 bytes). Corrígela en el servidor: desde aquí no se reemplaza.');
      // Sin poder generar y sin estar perdida, se da la línea a mano.
      state.encryption = { ...state.encryption, configured: false, usable: false, can_generate: false };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-encryption] .bsc-set__manual')).toContainText('BSC_CHAT_ENCRYPTION_KEY= seguida de la clave.');
      expect(state.calls.filter((c) => c.method !== 'GET')).toEqual([]);
    });

    test('archivo no escribible: dice el motivo y deja las líneas a mano; sin permiso de administrar no se pide nada', async ({ context, page }) => {
      const state = await serve(context);
      state.file = { path: '/srv/sintetico/bsc-chat.env', writable: false, reason: 'unreadable' };
      state.providers.forEach((p) => { p.writable = false; });
      await open(page, '#/ajustes/proveedores');
      await expect(page.locator('[data-file-state]')).toHaveText('El archivo no se puede escribir desde aquí. El archivo de claves no se puede leer; revísalo en el servidor.');
      await expect(page.locator('[data-file-manual]')).toContainText('Agrega las claves a mano, una línea NOMBRE=clave por proveedor.');
      await expect(page.locator('[data-input]')).toHaveCount(0);
      await expect(provider(page, 'openai').locator('.bsc-set__manual')).toContainText('BSC_CHAT_OPENAI_KEY=');
      // Sin `manage_options` ni siquiera se consulta el servidor.
      const other = await serve(context, { caps: ALL });
      await open(page, '#/ajustes/proveedores');
      await expect(page.locator('[data-denied]')).toHaveText('Solo quien administra el sitio (en multisitio, la red) puede ver o cambiar las claves de los proveedores.');
      expect(other.calls.filter((c) => c.endpoint === 'providers')).toEqual([]);
    });

    test('permiso retirado y sesión vencida quitan los campos', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/ajustes/proveedores');
      await expect(page.locator('[data-input]')).toHaveCount(9);
      state.status['PUT providers/openai'] = { status: 403, once: true };
      await provider(page, 'openai').locator('[data-input]').fill(CANARY);
      await provider(page, 'openai').getByRole('button', { name: 'Guardar' }).click();
      await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso para administrar las claves fue retirado.');
      await expect(page.locator('[data-input]')).toHaveCount(0);
      await expectNoKey(page, state);
      await open(page, '#/ajustes/proveedores');
      state.status.providers = { status: 401 };
      await page.getByRole('button', { name: 'Actualizar' }).click();
      await expect(page.locator('[data-state="session"]')).toBeVisible();
    });
  });

  // -------------------------------------------------------------------------------------------------- Privacidad
  test.describe('Auditoría y privacidad (ADM13)', () => {
    const EMAIL = 'clienta@example.test';
    const review = async (page, email = EMAIL) => {
      await page.locator('[data-email]').fill(email);
      await page.locator('[data-review-go]').click();
    };

    test('registro: filas con textos legibles, más antiguos, filtros validados y enviados al servidor', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad');
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
      await expect(status(page)).toHaveText('4 registros mostrados. Hay más antiguos.');
      const first = page.locator('[data-change="7"]');
      await expect(first.locator('td').nth(1)).toHaveText('Marcela');
      await expect(first.locator('td').nth(2)).toContainText('Exportación preparada');
      await expect(first.locator('td').nth(2)).toContainText('export.ready');
      await expect(first.locator('td').nth(3)).toHaveText('Privacidad');
      await expect(first.locator('td').nth(4)).toHaveText('exp-007');
      await expect(page.locator('[data-change="5"] td').nth(1)).toHaveText('Sistema');
      await expect(page.locator('[data-change="5"] td').nth(2)).toHaveText('Cambio registrado');
      await expect(page.locator('[data-change="5"] td').nth(4)).toHaveText('—');
      await expect(page.locator('[data-change="4"] td').nth(1)).toHaveText('Persona 6');
      await shot(page, info, 'app04-1440-privacidad');
      await page.getByRole('button', { name: 'Ver más antiguos' }).click();
      await expect(page.locator('[data-rows] tr')).toHaveCount(7);
      await expect(page.locator('[data-change="3"] td').nth(3)).toHaveText('Conversación · state');
      await expect(page.getByRole('button', { name: 'Ver más antiguos' })).toHaveCount(0);
      expect(reads(state, 'audit').at(-1).query.get('cursor')).toBe('4');
      expect(reads(state, 'audit')[0].query.get('limit')).toBe('50');
      // Validaciones locales: no sale ninguna petición.
      const before = reads(state, 'audit').length;
      await page.locator('[data-filter="actor"]').fill('abc');
      await page.getByRole('button', { name: 'Buscar' }).click();
      await expect(page.locator('[data-filter-note]')).toHaveText('El número de persona debe ser un entero positivo.');
      await page.locator('[data-filter="actor"]').fill('');
      await page.locator('[data-filter="action"]').fill('Mala Acción!');
      await page.getByRole('button', { name: 'Buscar' }).click();
      await expect(page.locator('[data-filter-note]')).toHaveText('La acción solo admite letras minúsculas, números, punto, guion y guion bajo.');
      await page.locator('[data-filter="action"]').fill('');
      await page.locator('[data-filter="from"]').fill('2026-02-10');
      await page.locator('[data-filter="to"]').fill('2026-02-01');
      await page.getByRole('button', { name: 'Buscar' }).click();
      await expect(page.locator('[data-filter-note]')).toHaveText('La fecha «Desde» debe ser anterior a «Hasta».');
      expect(reads(state, 'audit')).toHaveLength(before);
      // Filtros válidos: fechas de Colombia (UTC-5), acción en minúsculas.
      await page.locator('[data-filter="from"]').fill('2026-01-10');
      await page.locator('[data-filter="to"]').fill('2026-01-12');
      await page.locator('[data-filter="actor"]').fill('5');
      await page.locator('[data-filter="entity"]').selectOption('privacy');
      await page.locator('[data-filter="action"]').fill('Export.Ready');
      await page.getByRole('button', { name: 'Buscar' }).click();
      await expect(page.locator('[data-filter-note]')).toHaveText('');
      await expect(page.locator('[data-rows] tr')).toHaveCount(1);
      const q = reads(state, 'audit').at(-1).query;
      expect([q.get('actor'), q.get('entity'), q.get('action'), q.get('from'), q.get('to'), q.get('cursor')]).toEqual(['5', 'privacy', 'export.ready', '2026-01-10T05:00:00Z', '2026-01-13T05:00:00Z', null]);
      await page.getByRole('button', { name: 'Limpiar' }).click();
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
      await expect(page.locator('[data-filter="actor"]')).toHaveValue('');
      // Sin resultados.
      await page.locator('[data-filter="actor"]').fill('999');
      await page.getByRole('button', { name: 'Buscar' }).click();
      await expect(page.locator('[data-empty]')).toHaveText('No hay registros con estos filtros.');
      await expect(status(page)).toHaveText('No hay registros con estos filtros.');
    });

    test('registro: primera lectura fallida con reintento, lectura fallida con la última lista y permiso retirado', async ({ context, page }) => {
      const state = await serve(context, { status: { audit: { status: 500, once: true } } });
      await open(page, '#/ajustes/privacidad');
      await expect(page.locator('[data-load-text]')).toHaveText('No se pudo leer el registro.');
      await page.getByRole('button', { name: 'Reintentar' }).click();
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
      state.status.audit = { status: 503, once: true };
      await page.getByRole('button', { name: 'Ver más antiguos' }).click();
      await expect(page.locator('[data-notice-text]')).toHaveText('No se pudo actualizar el registro. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
      await page.getByRole('button', { name: 'Ver más antiguos' }).click();
      await expect(page.locator('[data-rows] tr')).toHaveCount(7);
      await expect(page.locator('[data-notice]')).toHaveCount(0);
      state.status.audit = { status: 403 };
      await page.getByRole('button', { name: 'Limpiar' }).click();
      await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso para ver la auditoría fue retirado.');
      await expect(page.locator('[data-log]')).toHaveCount(0);
      await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
    });

    test('sin el permiso de privacidad no hay bloque de clientas; si se retira a mitad, se quita sin cerrar el registro', async ({ context, page }) => {
      await serve(context, { caps: ADMIN.filter((c) => c !== 'bsc_chat_privacy') });
      await open(page, '#/ajustes/privacidad');
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
      await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
      await expect(page.locator('[data-email]')).toHaveCount(0);
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad');
      await expect(page.locator('[data-privacy-block]')).toBeVisible();
      state.privacyFlag = false;
      await page.getByRole('button', { name: 'Limpiar' }).click();
      await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
      await expect(page.locator('[data-notice-text]')).toHaveText('Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
      await expect(page.locator('[data-rows] tr')).toHaveCount(4);
    });

    test('revisar: correo inválido, sin datos, con datos y cambio de correo que invalida la revisión', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad');
      await review(page, 'no-es-correo');
      await expect(page.locator('[data-review-status]')).toHaveText('Escribe un correo válido.');
      await expect(page.locator('[data-email]')).toBeFocused();
      expect(writes(state, 'audit/privacy/review')).toEqual([]);
      await review(page, 'otra@example.test');
      await expect(page.locator('[data-review-status]')).toHaveText('No hay datos de esta clienta en el chat.');
      await expect(page.locator('[data-found]')).toHaveCount(0);
      const logs = reads(state, 'audit').length;
      await review(page);
      await expect(page.locator('[data-review-status]')).toHaveText('Se encontraron 5 elementos.');
      await expect(page.locator('[data-counts] li')).toHaveText(['Mensajes: 3', 'Preferencias: 1', 'Perfil de piel: 1']);
      expect(writes(state, 'audit/privacy/review').at(-1).body).toEqual({ email: EMAIL });
      // La revisión recarga el registro: el servidor ya anotó la solicitud.
      await expect.poll(() => reads(state, 'audit').length).toBeGreaterThan(logs);
      await shot(page, info, 'app04-1440-privacidad-revision');
      await page.locator('[data-email]').fill(EMAIL + 'x');
      await expect(page.locator('[data-review-status]')).toHaveText('Cambiaste el correo. Revisa los datos de nuevo.');
      await expect(page.locator('[data-found]')).toHaveCount(0);
      // El correo no queda en la dirección ni en el almacenamiento.
      expect(await page.evaluate(() => window.location.href + JSON.stringify([window.localStorage, window.sessionStorage]))).not.toContain('example.test');
    });

    test('revisión truncada y errores de la revisión', async ({ context, page }) => {
      const state = await serve(context, { truncated: true });
      await open(page, '#/ajustes/privacidad');
      await review(page);
      await expect(page.locator('[data-review-status]')).toHaveText('Se encontraron 5 elementos. Es una clienta con muchos datos: esta revisión cubre solo una parte. El borrado igual los alcanza por tandas; si queda algo, te pedirá revisar de nuevo.');
      for (const [code, text] of [[400, 'La solicitud no es válida. Revisa el correo y vuelve a intentar.'], [503, 'El registro de auditoría no está disponible ahora. No se hizo ningún cambio. Intenta de nuevo en unos minutos.'], [500, 'No se pudo revisar. No se hizo ningún cambio. Intenta de nuevo.']]) {
        state.status['POST audit/privacy/review'] = { status: code, once: true };
        await page.locator('[data-email]').fill('x' + EMAIL);
        await page.locator('[data-review-go]').click();
        await expect(page.locator('[data-notice-text]')).toHaveText(text);
      }
    });

    test('exportar: se prepara, se descarga una sola vez como archivo y vence', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad');
      await review(page);
      await page.getByRole('button', { name: 'Preparar exportación' }).click();
      await expect(page.locator('[data-export-text]')).toContainText('Exportación lista con 5 elementos. Se descarga una sola vez y vence a las');
      await expect(page.locator('[data-export-text]')).toContainText('No se envía por los canales del chat.');
      await expect(page.locator('[data-download]')).toBeFocused();
      expect(writes(state, 'audit/privacy/export')[0].body).toEqual({ email: EMAIL });
      await shot(page, info, 'app04-1440-privacidad-exportacion');
      const [download] = await Promise.all([page.waitForEvent('download'), page.locator('[data-download]').click()]);
      expect(download.suggestedFilename()).toBe('exportacion-chat-bsc.json');
      const file = JSON.parse(fs.readFileSync(await download.path(), 'utf8'));
      expect(file.filas).toHaveLength(5);
      await expect(page.locator('[data-review-status]')).toHaveText('Archivo descargado. La copia temporal ya se borró del servidor.');
      await expect(page.locator('[data-export-box]')).toHaveCount(0);
      const dl = writes(state, 'audit/privacy/exports/' + state.exportId + '/download');
      expect(dl).toHaveLength(1);
      expect(dl[0].body).toEqual({ format: 'json' });
      // Una exportación vencida o ya descargada pide prepararla de nuevo.
      await page.getByRole('button', { name: 'Preparar exportación' }).click();
      await expect(page.locator('[data-download]')).toBeVisible();
      state.expired = true;
      await page.locator('[data-download]').click();
      await expect(page.locator('[data-notice-text]')).toHaveText('La exportación venció o ya se descargó. Prepárala de nuevo.');
      await expect(page.locator('[data-export-box]')).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Preparar exportación' })).toBeFocused();
      // 422: demasiados datos.
      state.status['POST audit/privacy/export'] = { status: 422, once: true };
      await page.getByRole('button', { name: 'Preparar exportación' }).click();
      await expect(page.locator('[data-notice-text]')).toContainText('La clienta tiene demasiados datos para exportarlos desde aquí.');
    });

    test('borrar: exige escribir la frase exacta, Escape y Cancelar no envían y «Borrar datos» envía una vez con versión y clave', async ({ context, page }, info) => {
      const state = await serve(context, { delay: 150 });
      await open(page, '#/ajustes/privacidad');
      await review(page);
      await page.getByRole('button', { name: 'Borrar datos…' }).click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByRole('heading', { name: 'Borrar los datos de esta clienta' })).toBeVisible();
      await expect(dialog).toContainText('Se borran sus mensajes, su rutina y sus preferencias, su perfil de piel y las comparaciones del modo sombra. Se conservan las bajas y las referencias contables. No se puede deshacer.');
      await expect(dialog.locator('[data-erase-count]')).toHaveText('Datos que se borrarán: 5 elementos.');
      await expect(dialog.locator('[data-phrase]')).toHaveText('BORRAR ' + EMAIL);
      await expect(dialog.locator('[data-confirm-text]')).toBeFocused();
      await expect(dialog.getByRole('button', { name: 'Borrar datos' })).toBeDisabled();
      await expect(dialog.locator('[data-confirm-help]')).toHaveText('El botón se habilita cuando el texto coincide exactamente.');
      await shot(page, info, 'app04-1440-privacidad-borrar');
      for (const wrong of ['BORRAR', 'borrar ' + EMAIL, 'BORRAR clienta@example.tes', 'BORRAR  ' + EMAIL, EMAIL]) {
        await dialog.locator('[data-confirm-text]').fill(wrong);
        await expect(dialog.getByRole('button', { name: 'Borrar datos' })).toBeDisabled();
      }
      await dialog.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL.toUpperCase());
      await expect(dialog.locator('[data-confirm-help]')).toHaveText('El texto coincide. Ya puedes borrar.');
      await page.keyboard.press('Escape');
      await expect(dialog).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Borrar datos…' })).toBeFocused();
      await page.getByRole('button', { name: 'Borrar datos…' }).click();
      await expect(dialog.locator('[data-confirm-text]')).toHaveValue('');
      await dialog.getByRole('button', { name: 'Cancelar' }).click();
      expect(writes(state, 'audit/privacy/erase')).toEqual([]);
      await page.getByRole('button', { name: 'Borrar datos…' }).click();
      await dialog.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
      await dialog.getByRole('button', { name: 'Borrar datos' }).dblclick();
      await expect(page.locator('[data-review-status]')).toHaveText('Datos borrados (1 identidad). Se conservan bajas y referencias contables.');
      const erases = writes(state, 'audit/privacy/erase');
      expect(erases).toHaveLength(1);
      expect(erases[0].body).toEqual({ email: EMAIL, confirmation: 'BORRAR ' + EMAIL, version: 'v1' });
      expect(erases[0].key).toMatch(UUID);
      await expect(page.locator('[data-found]')).toHaveCount(0);
      await expect(page.locator('[data-email]')).toHaveValue('');
      await expect(page.locator('[data-email]')).toBeFocused();
    });

    test('borrar con fallos: 503 conserva la clave para reintentar; 409, 500 y borrado parcial vuelven a pedir revisión; 403 quita la herramienta', async ({ context, page }) => {
      const state = await serve(context);
      const erase = async () => {
        await page.getByRole('button', { name: 'Borrar datos…' }).click();
        await page.getByRole('dialog').locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
        await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos' }).click();
      };
      const keys = () => writes(state, 'audit/privacy/erase').map((c) => c.key);
      await open(page, '#/ajustes/privacidad');
      await review(page);
      // 503: no se borró nada; el diálogo sigue abierto y el reintento usa la misma clave.
      state.status['POST audit/privacy/erase'] = { status: 503, once: true };
      await erase();
      await expect(page.locator('[data-dialog-status]')).toHaveText('El registro de auditoría no está disponible ahora. No se borró nada. Intenta de nuevo en unos minutos.');
      await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos' }).click();
      await expect(page.locator('[data-review-status]')).toContainText('Datos borrados');
      expect(keys()).toHaveLength(2);
      expect(keys()[0]).toMatch(UUID);
      expect(keys()[1]).toBe(keys()[0]);
      // 400: la confirmación no es válida; se queda en el diálogo.
      await review(page);
      state.status['POST audit/privacy/erase'] = { status: 400, once: true };
      await erase();
      await expect(page.locator('[data-dialog-status]')).toHaveText('La confirmación no es válida. Revisa el texto y vuelve a intentar.');
      await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
      // 409: los datos cambiaron.
      state.status['POST audit/privacy/erase'] = { status: 409, once: true };
      await erase();
      await expect(page.locator('[data-notice-text]')).toHaveText('Los datos de la clienta cambiaron o la solicitud quedó a medias. No se borró nada nuevo. Vuelve a revisar y confirma otra vez.');
      await expect(page.locator('[data-found]')).toHaveCount(0);
      // 500: pudo quedar a medias; la siguiente solicitud lleva otra clave.
      await review(page);
      state.status['POST audit/privacy/erase'] = { status: 500, once: true };
      const used = keys();
      await erase();
      await expect(page.locator('[data-notice-text]')).toHaveText('El borrado pudo quedar a medias. Revisa de nuevo los datos de la clienta y confirma otra vez con una solicitud nueva.');
      const failed = keys().at(-1);
      await review(page);
      await erase();
      await expect(page.locator('[data-review-status]')).toContainText('Datos borrados');
      expect(keys().at(-1)).not.toBe(failed);
      expect(used).not.toContain(failed);
      // Borrado parcial: nunca se anuncia como borrado.
      state.eraseState = 'partial';
      await review(page);
      await erase();
      await expect(page.locator('[data-notice-text]')).toHaveText('Borrado parcial: se quitaron 1 identidad y aún quedan datos de esta clienta. Revisa de nuevo y confirma otra vez para continuar.');
      await expect(page.locator('[data-review-status]')).toHaveText('');
      await expect(page.locator('[data-email]')).toHaveValue(EMAIL);
      await expect(page.locator('[data-review-go]')).toBeFocused();
      // 403 al borrar: se quita la herramienta, el registro queda.
      state.eraseState = 'done';
      await review(page);
      state.status['POST audit/privacy/erase'] = { status: 403, once: true };
      await erase();
      await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
      await expect(page.locator('[data-notice-text]')).toHaveText('Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
      await expect(page.locator('[data-rows] tr').first()).toBeVisible();
    });

    test('sesión vencida en una acción de privacidad reemplaza la pantalla', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad');
      state.status['POST audit/privacy/review'] = { status: 401, once: true };
      await review(page);
      await expect(page.locator('[data-state="session"]')).toContainText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
      await expect(page.locator('[data-log]')).toHaveCount(0);
    });
  });

  // ------------------------------------------------------------------------------------------------------ Equipo
  test.describe('Equipo (ADM11)', () => {
    const member = (page, id) => page.locator('[data-member="' + id + '"]');
    const edit = (page, name) => page.getByRole('button', { name: 'Editar horario de ' + name });

    test('muestra esperas, reparto, personas, estados y tramos', async ({ context, page }, info) => {
      const state = await serve(context);
      await open(page, '#/equipo/horarios');
      await expect(page.locator('[data-review]')).toHaveText('3 en espera · la más antigua, 12 min');
      await expect(page.locator('[data-review-note]')).toHaveText('El reparto automático está apagado: las esperas se toman a mano y se avisa a supervisión pasados 15 min.');
      await expect(page.locator('[data-auto]')).not.toBeChecked();
      await expect(page.locator('[data-wait]')).toHaveValue('15');
      await expect(member(page, 5)).toContainText('En turno');
      await expect(member(page, 5)).toContainText('2 chats');
      await expect(member(page, 5).locator('.bsc-set__slot')).toHaveText(['Lun 09:00–13:00', 'Lun 14:00–18:00']);
      await expect(member(page, 6)).toContainText('Sin horario');
      await expect(member(page, 6)).toContainText('Sin tramos de atención');
      await expect(member(page, 8)).toContainText('No disponible');
      await expect(member(page, 8)).toContainText('1 chat');
      await expect(member(page, 8)).toHaveAttribute('data-state', 'off');
      await shot(page, info, 'app04-1440-equipo');
      state.team.review = { waiting: 0, oldest_seconds: null, on_duty: 0 };
      await page.reload();
      await expect(page.locator('[data-review]')).toHaveText('Nadie espera');
      await expect(page.locator('[data-review-note]')).toHaveText('Nadie está en turno ahora. Las esperas quedan en Por revisar y se avisa a supervisión pasados 15 min.');
      state.team.members = [];
      await page.reload();
      await expect(page.locator('[data-empty]')).toHaveText('No hay personas con permiso para responder chats en este equipo.');
      expect(state.calls.filter((c) => c.method !== 'GET')).toEqual([]);
    });

    test('reparto: valida, guarda con clave de idempotencia y conserva lo escrito si falla', async ({ context, page }, info) => {
      const state = await serve(context, { delay: 100 });
      await open(page, '#/equipo/horarios');
      await page.locator('[data-wait]').fill('0');
      await page.getByRole('button', { name: 'Guardar reparto' }).click();
      await expect(page.locator('[data-settings-status]')).toHaveText('El tiempo debe ser un número entero de 1 a 1440 minutos.');
      await page.locator('[data-wait]').fill('1441');
      await page.getByRole('button', { name: 'Guardar reparto' }).click();
      await expect(page.locator('[data-settings-status]')).toHaveText('El tiempo debe ser un número entero de 1 a 1440 minutos.');
      expect(writes(state, 'team/settings')).toEqual([]);
      await page.locator('[data-auto]').check();
      await page.locator('[data-wait]').fill('30');
      state.status['POST team/settings'] = { status: 400, once: true };
      await page.getByRole('button', { name: 'Guardar reparto' }).click();
      await expect(page.locator('[data-settings-status]')).toHaveText('No se guardó el reparto: revisa los datos.');
      await expect(page.locator('[data-auto]')).toBeChecked();
      await expect(page.locator('[data-wait]')).toHaveValue('30');
      await page.getByRole('button', { name: 'Guardar reparto' }).dblclick();
      await expect(page.locator('[data-settings-status]')).toHaveText('Reparto guardado.');
      const saves = writes(state, 'team/settings');
      expect(saves).toHaveLength(2);
      expect(saves[1].body).toEqual({ auto_assign: true, max_wait_seconds: 1800 });
      expect(saves[1].key).toMatch(UUID);
      expect(saves[1].nonce).toBe('fixture-nonce');
      await expect(page.locator('[data-review-note]')).toHaveCount(0);
      await expect(page.locator('[data-wait]')).toHaveValue('30');
      await shot(page, info, 'app04-1440-equipo-reparto');
    });

    test('horario: agregar, validar cruces, guardar con cuerpo y clave, doble clic en una sola solicitud', async ({ context, page }, info) => {
      const state = await serve(context, { delay: 100 });
      await open(page, '#/equipo/horarios');
      await edit(page, 'Marcela').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByRole('heading', { name: 'Horario de Marcela' })).toBeVisible();
      await expect(dialog.locator('[data-available]')).toBeFocused();
      await expect(dialog.locator('[data-available]')).toBeChecked();
      await expect(dialog.locator('[data-window]')).toHaveCount(2);
      await dialog.getByRole('button', { name: 'Agregar tramo' }).click();
      await expect(dialog.locator('[data-window]')).toHaveCount(3);
      await expect(dialog.locator('[data-window]').nth(2).locator('select')).toBeFocused();
      await shot(page, info, 'app04-1440-equipo-horario');
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(dialog.locator('[data-dialog-error]')).toHaveText('Los tramos 1 y 3 se cruzan.');
      await dialog.locator('[data-window]').nth(0).locator('input[type="time"]').nth(1).fill('08:00');
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(dialog.locator('[data-dialog-error]')).toHaveText('Tramo 1: debe terminar después de empezar.');
      await dialog.locator('[data-window]').nth(0).locator('input[type="time"]').nth(1).fill('13:00');
      await dialog.locator('[data-window]').nth(2).locator('select').selectOption('2');
      expect(writes(state, 'team/shifts')).toEqual([]);
      await dialog.getByRole('button', { name: 'Guardar horario' }).dblclick();
      await expect(status(page)).toHaveText('Horario de Marcela guardado.');
      const saves = writes(state, 'team/shifts');
      expect(saves).toHaveLength(1);
      expect(saves[0].body).toEqual({ user_id: 5, timezone: 'America/Bogota', available: true, windows: ['1 09:00-13:00', '1 14:00-18:00', '2 09:00-17:00'] });
      expect(saves[0].key).toMatch(UUID);
      await expect(page.getByRole('dialog')).toHaveCount(0);
      await expect(edit(page, 'Marcela')).toBeFocused();
      await expect(member(page, 5).locator('.bsc-set__slot')).toHaveText(['Lun 09:00–13:00', 'Lun 14:00–18:00', 'Mar 09:00–17:00']);
    });

    test('horario: quitar todos los tramos, zona desconocida conservada, cancelar y errores del servidor', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/equipo/horarios');
      await edit(page, 'Tomás').click();
      const dialog = page.getByRole('dialog');
      await expect(dialog.locator('[data-timezone]')).toHaveValue('Asia/Tokyo');
      await expect(dialog.locator('[data-available]')).not.toBeChecked();
      await dialog.getByRole('button', { name: 'Quitar tramo' }).click();
      await expect(dialog.locator('[data-no-windows]')).toHaveText('Sin tramos: no recibirá chats.');
      await expect(dialog.getByRole('button', { name: 'Agregar tramo' })).toBeFocused();
      await page.keyboard.press('Escape');
      await expect(dialog).toHaveCount(0);
      await expect(edit(page, 'Tomás')).toBeFocused();
      expect(writes(state, 'team/shifts')).toEqual([]);
      // Errores del servidor: el diálogo se queda abierto con lo escrito.
      await edit(page, 'Paula').click();
      await dialog.locator('[data-available]').check();
      await dialog.getByRole('button', { name: 'Agregar tramo' }).click();
      state.status['POST team/shifts'] = { status: 400, once: true };
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(dialog.locator('[data-dialog-error]')).toHaveText('No se guardó el horario: revisa los datos.');
      await expect(dialog.locator('[data-window]')).toHaveCount(1);
      state.status['POST team/shifts'] = { status: 403, once: true };
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(dialog.locator('[data-dialog-error]')).toHaveText('No se guardó el horario: sin permiso para cambiarlo.');
      state.status['POST team/shifts'] = { status: 500, once: true };
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(dialog.locator('[data-dialog-error]')).toHaveText('No se guardó el horario: no se pudo completar. Vuelve a intentar.');
      await dialog.getByRole('button', { name: 'Guardar horario' }).click();
      await expect(status(page)).toHaveText('Horario de Paula guardado.');
      await expect(member(page, 6)).toContainText('En turno');
      await expect(member(page, 6).locator('.bsc-set__slot')).toHaveText(['Lun 09:00–17:00']);
    });

    test('lectura fallida, permiso retirado y sesión vencida', async ({ context, page }) => {
      const state = await serve(context, { status: { team: { status: 500, once: true } } });
      await open(page, '#/equipo/horarios');
      await expect(status(page)).toHaveText('No se pudo cargar el equipo.');
      await page.getByRole('button', { name: 'Reintentar' }).click();
      await expect(member(page, 5)).toBeVisible();
      state.status.team = { status: 403 };
      await page.reload();
      await expect(page.locator('[data-state="forbidden"]')).toContainText('Tu permiso para gestionar el equipo fue retirado.');
      state.status.team = { status: 401 };
      await page.reload();
      await expect(page.locator('[data-state="session"]')).toBeVisible();
    });
  });

  // ---------------------------------------------------------------------------------------------- Responsive
  for (const width of [1440, 1120, 760, 390]) {
    test('sin desborde horizontal a ' + width + ' px en las cuatro pantallas', async ({ context, page }, info) => {
      await serve(context);
      const height = width === 390 ? 844 : 900;
      for (const [route, ready, label] of [['#/ajustes/canales', '[data-channel]', 'canales'], ['#/ajustes/proveedores', '[data-provider]', 'proveedores'], ['#/ajustes/privacidad', '[data-rows] tr', 'privacidad'], ['#/equipo/horarios', '[data-member]', 'equipo']]) {
        await open(page, route, { width, height }, ready);
        expect(await overflow(page), label + ' a ' + width).toBeLessThanOrEqual(0);
        if (width === 390) {
          await shot(page, info, 'app04-390-' + label);
          // Los objetivos táctiles miden al menos 44 px.
          for (const button of await page.locator('#bsc-chat-app .bsc-set button:visible').all()) {
            const box = await button.boundingBox();
            if (box) expect(box.height, label + ' botón «' + (await button.innerText()) + '»').toBeGreaterThanOrEqual(43);
          }
        }
      }
      if (width === 390) {
        await open(page, '#/ajustes/privacidad', { width, height }, '[data-rows] tr');
        await page.locator('[data-email]').fill('clienta@example.test');
        await page.locator('[data-review-go]').click();
        await page.getByRole('button', { name: 'Borrar datos…' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await shot(page, info, 'app04-390-privacidad-borrar');
        await page.keyboard.press('Escape');
        await open(page, '#/equipo/horarios', { width, height }, '[data-member]');
        await page.getByRole('button', { name: 'Editar horario de Marcela' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        await shot(page, info, 'app04-390-equipo-horario');
      }
    });
  }
});
