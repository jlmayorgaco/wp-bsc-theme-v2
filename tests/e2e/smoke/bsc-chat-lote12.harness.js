// Arnés compartido de CNX02, MKT15 y MKT16: la página PHP real de Chat BSC dentro de wp-admin con un REST en memoria.
//
// Misma forma que bsc-chat-adm07.spec.js. Todo dato es sintético, ninguna petición sale del origen de prueba y no hay
// proveedor: el servidor doble solo guarda estado. Requiere el paquete de la aplicación recompilado (plugins/bsc-chat/assets),
// la instalación de WordPress que contiene el tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const CAPS = ['bsc_chat_read', 'bsc_chat_followup'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml' };
const VIEWPORTS = [{ width: 1366, height: 768 }, { width: 390, height: 844 }];

const available = fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css'));
const uid = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');
const inDays = (days) => new Date(Date.now() + days * 86400000).toISOString().replace(/\.\d{3}Z$/, 'Z');
const TEXT = 'Hola, tenemos algo para ti. Responde BAJA para no recibir más.';

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return 5; }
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

function adminPage(content) {
  const scripts = CORE_SCRIPTS.map((file) => `<script src="/wp-includes/js/dist/${file}"></script>`).join('') + '<script src="/theme/assets/app/app.js"></script>';
  const styles = ['/wp-includes/css/dashicons.min.css', '/wp-admin/css/common.min.css', '/wp-admin/css/forms.min.css', '/wp-admin/css/admin-menu.min.css', '/wp-includes/css/admin-bar.min.css', '/theme/assets/css/tokens.css', '/theme/assets/css/app.css']
    .map((href) => `<link rel="stylesheet" href="${href}">`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Chat BSC</title>${styles}</head>
    <body class="wp-admin wp-core-ui no-js auto-fold">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu"><li class="menu-top"><a class="menu-top" href="/wp-admin/x"><div class="wp-menu-name">Chat BSC</div></a></li></ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div></div></div>
    ${scripts}</body></html>`;
}

function campaign(n, name, state, over = {}) {
  return {
    id: uid(n), name, channel: 'whatsapp', segment: { kind: 'lapsed', days: 60 }, body: TEXT, state, version: 1, send_at: inDays(n),
    built_at: state === 'draft' ? null : inDays(-1), audience_size: state === 'draft' ? 0 : 20, created_at: inDays(-2), updated_at: inDays(-2), ...over,
  };
}

// Servidor sintético de campañas: versiones, idempotencia y los mismos códigos que el contrato MKT01.
async function serve(context, campaigns, over = {}) {
  const state = { campaigns, calls: [], outside: [], captured: [], keys: new Map(), status: {}, blocked: '', ...over };
  context.on('request', (request) => {
    if (!request.url().startsWith(ORIGIN) && !request.url().startsWith('about:') && !request.url().startsWith('data:')) state.outside.push(request.url());
  });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const text = (code, body, type = 'text/html') => route.fulfill({ status: code, body, contentType: type });
    const asset = (root, relative) => {
      const file = path.join(root, decodeURIComponent(relative));
      return file.startsWith(root) && fs.existsSync(file)
        ? route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' })
        : text(404, '');
    };
    if (url.pathname === '/wp-admin/admin.php') return text(200, adminPage(render(CAPS)));
    if (url.pathname.startsWith('/wp-admin/') || url.pathname.startsWith('/wp-includes/')) return asset(wpRoot, url.pathname);
    if (url.pathname.startsWith('/theme/assets/')) return asset(path.join(plugin, 'assets'), url.pathname.slice('/theme/assets/'.length));
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return text(404, '');
    const verb = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    state.calls.push({ endpoint, method: verb, body, key: req.headers()['idempotency-key'] });
    const json = (code, data) => route.fulfill({ status: code, json: data });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 0, oldest_seconds: 0, with_agent: 0 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const forced = state.status[verb + ' ' + endpoint];
    if (forced) {
      delete state.status[verb + ' ' + endpoint];
      return json(forced, {});
    }
    if (verb !== 'GET') {
      const replay = state.keys.get(req.headers()['idempotency-key']);
      if (replay) return json(replay.code, replay.data);
    }
    const done = (code, data) => {
      if (verb !== 'GET') state.keys.set(req.headers()['idempotency-key'], { code, data });
      return json(code, data);
    };
    if (endpoint === 'campaigns') return done(200, { items: state.campaigns.map((c) => ({ ...c })) });
    const match = endpoint.match(/^campaigns\/([0-9a-f-]+)(?:\/(lifecycle|preview|test|cancel))?$/);
    const item = match && state.campaigns.find((c) => c.id === match[1]);
    if (!item) return json(404, {});
    const action = match[2] || '';
    if (verb === 'GET' && action === '') return json(200, { ...item, members: { pending: item.audience_size } });
    if (action === 'preview') {
      return item.state === 'ready'
        ? json(200, { audience: 20, excluded: { permission_missing: 2, control_group: 4 }, control: 4, recipients: 14, blocked: state.blocked, estimated_cost: 7000, budget: 100000, max_recipients: 500 })
        : json(409, {});
    }
    if (!body || body.version !== item.version) return json(409, {});
    const touch = (changes) => Object.assign(item, changes, { version: item.version + 1 });
    if (action === 'test') {
      state.captured.push(item.body);
      return done(200, { status: 'captured', destination: 'local_sink', body: item.body });
    }
    if (verb === 'PUT') {
      if (!['draft', 'ready'].includes(item.state)) return json(409, {});
      touch({ name: body.name, body: body.body, send_at: body.send_at, state: 'draft', built_at: null, audience_size: 0 });
      return done(200, { ...item });
    }
    if (action !== 'lifecycle') return json(404, {});
    if (body.action === 'pause' && item.state === 'scheduled') {
      touch({ state: 'paused' });
      return done(200, { status: 'paused', cancelled_jobs: 19, in_flight: 1, campaign: { ...item } });
    }
    if (body.action === 'reschedule' && item.state === 'paused') {
      touch({ send_at: body.send_at });
      return done(200, { status: 'paused', campaign: { ...item } });
    }
    if (body.action === 'resume' && item.state === 'paused') {
      touch({ state: 'scheduled' });
      return done(200, { status: 'scheduled', scheduled: 18, skipped: { replied: 1 }, due_at: item.send_at, campaign: { ...item } });
    }
    if (body.action === 'archive' && ['draft', 'ready', 'completed', 'cancelled'].includes(item.state)) {
      touch({ state: 'archived' });
      return done(200, { status: 'archived', campaign: { ...item } });
    }
    if (body.action === 'duplicate') {
      const copy = campaign(90, item.name + ' (copia)', 'draft', { body: item.body });
      state.campaigns.unshift(copy);
      return done(200, { status: 'duplicated', campaign: { ...copy } });
    }
    return json(409, {});
  });
  return state;
}

// Abre la sección y devuelve la lista de errores de consola, que cada prueba exige vacía.
async function open(page, hash, viewport, ready) {
  const problems = [];
  page.on('pageerror', (error) => problems.push('pageerror: ' + error.message));
  page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) problems.push('console: ' + message.text()); });
  await page.setViewportSize(viewport);
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready).first()).toBeVisible();
  return problems;
}

// La navegación nativa de wp-admin sigue disponible: menú lateral en escritorio, botón de menú en teléfono.
async function nativeNavigation(page, viewport) {
  await expect(page.locator(viewport.width > 782 ? '#adminmenuwrap' : '#wp-admin-bar-menu-toggle')).toBeVisible();
}

const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const detail = (page, n) => page.locator('[data-id="' + uid(n) + '"] [data-detail]').click();
const writes = (state) => state.calls.filter((call) => call.method !== 'GET');

module.exports = { test, expect, available, VIEWPORTS, TEXT, uid, campaign, serve, open, nativeNavigation, overflow, detail, writes };
