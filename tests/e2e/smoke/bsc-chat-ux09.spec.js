const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// UX09: ajustes largos en pasos recuperables (Conocimiento, Guías de venta, Constructor de campañas y Privacidad).
// La página PHP real (App::render) se dibuja con un WordPress mínimo dentro de una carcasa de wp-admin con las hojas reales de
// WordPress. El servidor REST es un doble en memoria; todo dato es sintético y cualquier petición fuera de example.invalid se
// bloquea y se cuenta (debe ser cero). BSC_UX09_BUNDLE y BSC_UX09_CSS apuntan a un app.js y un app.css compilados aparte (nunca
// se escribe en assets/); BSC_UX09_PLUGIN, a una copia de las fuentes PHP. Necesita WordPress (BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = process.env.BSC_UX09_PLUGIN || path.resolve(__dirname, '../../../plugins/bsc-chat');
const bundle = process.env.BSC_UX09_BUNDLE || '';
const shots = process.env.BSC_UX09_SHOTS || '';
const cssFile = process.env.BSC_UX09_CSS || '';
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
let asUser = ME;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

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
    function get_terms($a) { return array(12 => 'Cuidado facial', 7 => 'Marca de prueba'); }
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
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(asUser)], { encoding: 'utf8', env: process.env });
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
const ymd = (ms) => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(ms));
const VIEWPORTS = [[1366, 768], [390, 844]];

function seed() {
  const draft = (over) => ({ version: 1, tone: 'inherit', emoji: 'inherit', length: 'inherit', highlight: [], priorities: [], escalate: [], restrict: [], situations: [], avoid: [], ask: [], context: '', updated_at: iso(60), ...over });
  return {
    entries: [{ id: 1, topic: 'envios', title: 'Plazo de envío a Bogotá', body: 'Bogotá recibe en uno a dos días hábiles.', source: 'Política de envíos', status: 'published', valid_from: '', valid_until: '', version: 1, updated_at: iso(300) }],
    playbook: ['stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other'].map((intent) => ({ intent, draft: intent === 'stock' ? draft({ version: 2 }) : null, live: null, versions: 0 })),
    campaigns: [],
    audit: [{ id: 1, at: iso(30), entity: 'config', action: 'published', ref: 'x', actor: { id: 7, name: 'Marcela' } }],
  };
}

// Servidor sintético con estado. Toda petición fuera de ORIGIN se bloquea y se cuenta en `state.external`.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], external: [], keys: new Map(), status: {}, nextEntry: 10, size: 12, found: 'sofia.prueba@example.invalid', version: 'v1', ...over };
  await context.route('**/*', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    if (url.origin !== ORIGIN) { state.external.push(req.url()); return route.abort('blockedbyclient'); }
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') return send(200, adminPage(render(state.caps), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      return send(200, adminPage('<div class="wrap"><h1>Otra pantalla</h1></div>'));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (bundle && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundle), contentType: 'text/javascript' });
    if (cssFile && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssFile), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const verb = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], query: url.searchParams };
    state.calls.push(call);
    const json = (status, data) => route.fulfill({ status, json: data });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 0, oldest_seconds: 0, with_agent: 0 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    const fail = state.status[verb + ' ' + endpoint];
    if (fail) { if (fail.once) delete state.status[verb + ' ' + endpoint]; return json(fail.status, {}); }
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (status, data) => { if (write) state.keys.set(call.key, { post: req.postData(), status, json: data }); return json(status, data); };

    if (endpoint === 'knowledge' && verb === 'GET') return json(200, { items: state.entries.map((e) => ({ ...e })), next_cursor: null });
    if (endpoint === 'knowledge/unanswered') return json(200, { items: [], next_cursor: null });
    if (endpoint === 'knowledge' && verb === 'POST') {
      const entry = { id: state.nextEntry++, topic: body.topic, title: body.title, body: body.body, source: body.source, status: body.status, valid_from: body.valid_from, valid_until: body.valid_until, version: 1, updated_at: new Date().toISOString() };
      state.entries.push(entry);
      return done(201, entry);
    }
    let m = endpoint.match(/^knowledge\/(\d+)$/);
    if (m) {
      const entry = state.entries.find((x) => x.id === Number(m[1]));
      if (!entry) return json(404, {});
      if (verb === 'GET') return json(200, { ...entry });
      if (body.version !== entry.version) return json(409, {});
      Object.assign(entry, { topic: body.topic, title: body.title, body: body.body, source: body.source, status: body.status, valid_from: body.valid_from, valid_until: body.valid_until, version: entry.version + 1 });
      return done(200, { ...entry });
    }
    if (endpoint === 'playbook') return json(200, { items: state.playbook.map((g) => ({ ...g })) });
    m = endpoint.match(/^playbook\/(\w+)\/(draft|preview|publish)$/);
    if (m) {
      const guide = state.playbook.find((x) => x.intent === m[1]);
      if (!guide) return json(404, {});
      if (m[2] === 'preview') {
        const bad = body.avoid.find((a) => /https?:|www\./.test(a));
        if (bad) return json(200, { ok: false, problems: [{ field: 'avoid', code: 'facts', line: body.avoid.indexOf(bad) + 1, fragment: bad.slice(0, 5) }] });
        return json(200, { ok: true, block: 'Tono: ' + body.tone + '.', limit: 900, follow_ups: [], avoid: body.avoid, note: body.context, warnings: [], trimmed: [], withheld: [] });
      }
      if (m[2] === 'draft') {
        const current = guide.draft ? guide.draft.version : 0;
        if (body.version !== current) return json(409, {});
        const { version, ...fields } = body;
        guide.draft = { ...fields, version: current + 1, updated_at: new Date().toISOString() };
        return done(200, { ...guide });
      }
      return json(409, {});
    }
    if (endpoint === 'campaigns' && verb === 'POST') {
      const created = { id: '00000000-0000-4000-8000-0000000000a1', name: body.name, channel: 'whatsapp', segment: { kind: body.kind, days: body.days }, body: body.body, state: 'draft', version: 1, send_at: body.send_at, built_at: null, audience_size: 0, created_at: iso(0), updated_at: iso(0) };
      state.campaigns.unshift(created);
      return done(201, { ...created });
    }
    m = endpoint.match(/^campaigns\/([0-9a-f-]+)\/(audience|schedule)$/);
    if (m) {
      const item = state.campaigns.find((c) => c.id === m[1]);
      if (!item) return json(404, {});
      if (m[2] === 'audience') { Object.assign(item, { state: 'ready', built_at: iso(0), audience_size: state.size, version: item.version + 1 }); return done(200, { status: 'ready', size: state.size, truncated: false, campaign: { ...item } }); }
      Object.assign(item, { state: 'scheduled', version: item.version + 1 });
      return done(200, { status: 'scheduled', scheduled: state.size, skipped: {}, due_at: item.send_at, campaign: { ...item } });
    }
    if (endpoint === 'audit') return json(200, { items: state.audit, next_cursor: null, privacy: true });
    if (endpoint === 'audit/privacy/review') {
      if (body.email !== state.found) return json(200, { found: false, counts: [], total: 0, version: state.version });
      return done(200, { found: true, counts: [{ label: 'Mensajes', count: 3 }], total: 3, version: state.version });
    }
    if (endpoint === 'audit/privacy/erase') return done(200, { state: 'done', removed: 1, note: 'Se conservan bajas y referencias contables.' });
    return json(404, {});
  });
  return state;
}

const writes = (state, endpoint) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint === endpoint);
const problems = new WeakMap();

async function open(page, hash, viewport = { width: 1366, height: 768 }, ready = '#bsc-chat-app [data-view]') {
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
const reopen = async (page, ready = '#bsc-chat-app [data-view]') => { await page.reload(); await expect(page.locator(ready).first()).toBeVisible(); };
const drafts = (page) => page.evaluate(() => [...Object.keys(sessionStorage)].filter((key) => key.startsWith('bsc-chat:step-draft:')));
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// Capturas opcionales para la evidencia (BSC_UX09_SHOTS); sin la variable no se escribe nada.
const shot = async (page, name) => { if (!shots) return; fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), await page.screenshot({ fullPage: true })); };
const now = (scope) => scope.locator('[data-step-now]');

test.describe('UX09 · ajustes largos en pasos recuperables', () => {
  test.beforeEach(() => { asUser = ME; });
  test.afterEach(async ({ page }) => { expect(problems.get(page) || []).toEqual([]); });

  for (const [width, height] of VIEWPORTS) {
    test('conocimiento (' + width + ' × ' + height + '): tres pasos, error junto al campo, el paso 1 se conserva y publicar pide confirmar', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/asistente/conocimiento', { width, height });
      // Navegación nativa de WordPress a la vista, sin desbordar.
      await expect(width > 782 ? page.locator('#adminmenu') : page.locator('#wp-admin-bar-menu-toggle')).toBeVisible();
      await page.locator('[data-new]').click();
      const dialog = page.locator('dialog[open]').first();
      await expect(now(dialog)).toHaveText('Paso 1 de 3: Redacción');
      await expect(dialog.locator('[data-field="title"]')).toBeFocused();
      // El primer control y la acción del paso se ven sin atravesar otros formularios.
      await expect(dialog.locator('[data-field="title"]')).toBeInViewport();
      await expect(dialog.locator('[data-next]')).toBeInViewport();
      await expect(dialog.locator('[data-field="source"]')).toHaveCount(0);
      await expect(dialog.locator('[data-editor-action]')).toHaveCount(0);
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      // Validación junto al campo.
      await dialog.locator('[data-next]').click();
      await expect(dialog.locator('[data-error-for="title"]')).toHaveText('Escribe un título.');
      await expect(dialog.locator('[data-field="title"]')).toHaveAttribute('aria-invalid', 'true');
      await expect(dialog.locator('[data-field="title"]')).toBeFocused();
      await expect(now(dialog)).toHaveText('Paso 1 de 3: Redacción');
      await dialog.locator('[data-field="title"]').fill('Envíos a Medellín');
      await expect(dialog.locator('[data-error-for="title"]')).toHaveCount(0);
      await dialog.locator('[data-field="body"]').fill('Medellín recibe en dos días hábiles.');
      await dialog.locator('[data-next]').click();
      await expect(now(dialog)).toHaveText('Paso 2 de 3: Fuente y vigencia');
      await expect(dialog.locator('[data-step-title]')).toBeFocused();
      await expect(dialog.locator('[data-field="source"]')).toBeInViewport();
      await expect(dialog.locator('[data-next]')).toBeInViewport();
      await shot(page, 'ux09-' + width + '-conocimiento-paso2');
      // Un error en el paso 2 conserva el paso 1.
      await dialog.locator('[data-field="valid_from"]').fill('2026-02-01');
      await dialog.locator('[data-field="valid_until"]').fill('2026-01-01');
      await dialog.locator('[data-next]').click();
      await expect(dialog.locator('[data-error-for="valid_until"]')).toContainText('La fecha final no puede ser anterior');
      await expect(now(dialog)).toHaveText('Paso 2 de 3: Fuente y vigencia');
      await shot(page, 'ux09-' + width + '-conocimiento-error-paso2');
      await dialog.locator('[data-prev]').click();
      await expect(dialog.locator('[data-field="title"]')).toHaveValue('Envíos a Medellín');
      await expect(dialog.locator('[data-field="body"]')).toHaveValue('Medellín recibe en dos días hábiles.');
      await dialog.locator('[data-next]').click();
      await dialog.locator('[data-field="valid_until"]').fill('2026-12-31');
      await dialog.locator('[data-next]').click();
      // Revisión: la acción está a la vista; publicar sin fuente vuelve al paso de la fuente con el error junto al campo.
      await expect(now(dialog)).toHaveText('Paso 3 de 3: Revisar y guardar');
      await expect(dialog.locator('[data-review]')).toContainText('Envíos a Medellín');
      await expect(dialog.locator('[data-editor-action="publish"]')).toBeInViewport();
      await dialog.locator('[data-editor-action="publish"]').click();
      await expect(now(dialog)).toHaveText('Paso 2 de 3: Fuente y vigencia');
      await expect(dialog.locator('[data-error-for="source"]')).toContainText('Para publicar indica la fuente');
      await expect(dialog.locator('[data-field="source"]')).toBeFocused();
      expect(writes(state, 'knowledge')).toHaveLength(0);
      await dialog.locator('[data-field="source"]').fill('Política de envíos');
      await dialog.locator('[data-next]').click();
      // Un fallo del servidor conserva lo escrito y se reintenta.
      state.status['POST knowledge'] = { status: 503, once: true };
      await dialog.locator('[data-editor-action="draft"]').click();
      await expect(page.locator('[data-editor-notice]')).toContainText('Tu texto sigue aquí');
      await expect(dialog.locator('[data-review]')).toContainText('Envíos a Medellín');
      await page.locator('[data-editor-retry]').click();
      await expect(page.locator('[data-status]').first()).toHaveText('Borrador guardado.');
      expect(await drafts(page)).toEqual([]);
      // Nada se publica sin confirmar, y Escape nunca confirma.
      await page.locator('[data-new]').click();
      await expect(dialog.locator('[data-field="title"]')).toHaveValue('');
      await dialog.locator('[data-field="title"]').fill('Entrada con confirmación');
      await dialog.locator('[data-field="body"]').fill('Texto.');
      await dialog.locator('[data-next]').click();
      await dialog.locator('[data-field="source"]').fill('Política');
      await dialog.locator('[data-next]').click();
      await dialog.locator('[data-editor-action="publish"]').click();
      await expect(page.locator('[data-confirm-cancel]')).toBeFocused();
      await page.keyboard.press('Escape');
      await expect(page.locator('[data-confirm-cancel]')).toBeHidden();
      await expect(dialog.locator('[data-editor-action="publish"]')).toBeVisible();
      expect(writes(state, 'knowledge').filter((c) => c.body.status === 'published')).toHaveLength(0);
      await dialog.locator('[data-editor-action="publish"]').click();
      await page.locator('[data-confirm-ok]').click();
      await expect(page.locator('[data-status]').first()).toHaveText('Entrada publicada.');
      expect(writes(state, 'knowledge').filter((c) => c.body.status === 'published')).toHaveLength(1);
      expect(await drafts(page)).toEqual([]);
      expect(state.external).toEqual([]);
    });
  }

  test('conocimiento: lo escrito vuelve al recargar y al volver a la sección; Escape nunca descarta ni publica', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento', { width: 390, height: 844 });
    await page.locator('[data-new]').click();
    const dialog = page.locator('dialog[open]').first();
    await dialog.locator('[data-field="title"]').fill('Borrador a medias');
    await dialog.locator('[data-field="body"]').fill('Texto que no se debe perder.');
    await dialog.locator('[data-next]').click();
    await dialog.locator('[data-field="source"]').fill('Política interna');
    expect(await drafts(page)).toHaveLength(1);
    // Volver desde otra sección.
    await page.evaluate(() => { window.location.hash = '#/asistente/guias'; });
    await expect(page.locator('[data-view="assistant-playbook"]')).toBeVisible();
    await page.evaluate(() => { window.location.hash = '#/asistente/conocimiento'; });
    await expect(page.locator('[data-pending-draft]')).toContainText('«Borrador a medias»');
    // Recargar.
    await reopen(page);
    await expect(page.locator('[data-pending-draft]')).toContainText('Tienes una entrada sin terminar');
    await page.locator('[data-pending-resume]').click();
    await expect(now(dialog)).toHaveText('Paso 2 de 3: Fuente y vigencia');
    await expect(dialog.locator('[data-recovered]')).toBeVisible();
    await expect(dialog.locator('[data-field="source"]')).toHaveValue('Política interna');
    await dialog.locator('[data-go-step="1"]').click();
    await expect(dialog.locator('[data-field="title"]')).toHaveValue('Borrador a medias');
    // Escape pregunta; Escape en la pregunta no descarta.
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-confirm-cancel]')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-confirm-cancel]')).toBeHidden();
    await expect(dialog.locator('[data-field="title"]')).toHaveValue('Borrador a medias');
    expect(await drafts(page)).toHaveLength(1);
    // Cancelar y confirmar sí descarta: no queda nada y no se escribió nada.
    await dialog.locator('[data-editor-cancel]').click();
    await page.locator('[data-confirm-ok]').click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(await drafts(page)).toEqual([]);
    await reopen(page);
    await expect(page.locator('[data-pending-draft]')).toHaveCount(0);
    expect(writes(state, 'knowledge')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  test('conocimiento: «Descartar y empezar de cero» borra el borrador; otra persona no lo hereda y cerrar sesión lo purga', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento', { width: 1366, height: 768 });
    await page.locator('[data-new]').click();
    const dialog = page.locator('dialog[open]').first();
    await dialog.locator('[data-field="title"]').fill('Mío');
    expect(await drafts(page)).toEqual(['bsc-chat:step-draft:5:knowledge:new']);
    await reopen(page);
    await page.locator('[data-pending-resume]').click();
    await dialog.locator('[data-recovered-discard]').click();
    await expect(dialog.locator('[data-field="title"]')).toHaveValue('');
    expect(await drafts(page)).toEqual([]);
    await dialog.locator('[data-field="title"]').fill('De otra sesión');
    expect(await drafts(page)).toHaveLength(1);
    // Otra persona abre la misma pestaña: no ve el banner y el borrador anterior se borra.
    asUser = 6;
    await reopen(page);
    await expect(page.locator('[data-pending-draft]')).toHaveCount(0);
    expect(await drafts(page)).toEqual([]);
    await page.locator('[data-new]').click();
    await expect(dialog.locator('[data-field="title"]')).toHaveValue('');
    // Cerrar la sesión desde la aplicación purga los borradores de la persona (purgeSession).
    await dialog.locator('[data-field="title"]').fill('Se va con la sesión');
    expect(await drafts(page)).toEqual(['bsc-chat:step-draft:6:knowledge:new']);
    await page.evaluate(() => {
      const link = document.createElement('a');
      link.href = '/wp-login.php?action=logout';
      link.id = 'ux09-logout';
      link.textContent = 'Cerrar sesión';
      link.addEventListener('click', (event) => event.preventDefault());
      document.body.append(link);
      document.getElementById('ux09-logout').click();
    });
    await expect.poll(() => drafts(page)).toEqual([]);
    expect(writes(state, 'knowledge')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  test('conocimiento: con la sesión vencida el borrador se conserva; sin permiso se borra y no vuelve', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento', { width: 1366, height: 768 });
    await page.locator('[data-new]').click();
    const dialog = page.locator('dialog[open]').first();
    await dialog.locator('[data-field="title"]').fill('Texto con sesión vencida');
    await dialog.locator('[data-field="body"]').fill('Cuerpo.');
    await dialog.locator('[data-next]').click();
    await dialog.locator('[data-next]').click();
    state.status['POST knowledge'] = { status: 401 };
    await dialog.locator('[data-editor-action="draft"]').click();
    await expect(page.locator('dialog [data-editor-notice]')).toContainText('Sesión vencida');
    expect(await drafts(page)).toHaveLength(1);
    // Al volver con la sesión iniciada, lo escrito sigue ahí.
    delete state.status['POST knowledge'];
    await reopen(page);
    await expect(page.locator('[data-pending-draft]')).toContainText('«Texto con sesión vencida»');
    await page.locator('[data-pending-resume]').click();
    await expect(dialog.locator('[data-review]')).toContainText('Texto con sesión vencida');
    // Sin permiso: el servidor responde 403, el texto sigue en pantalla para copiarlo pero el borrador se purga.
    state.status['POST knowledge'] = { status: 403 };
    await dialog.locator('[data-editor-action="draft"]').click();
    await expect.poll(() => drafts(page)).toEqual([]);
    delete state.status['POST knowledge'];
    await reopen(page);
    await expect(page.locator('[data-pending-draft]')).toHaveCount(0);
    expect(writes(state, 'knowledge').filter((c) => c.body.status === 'published')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  test('conocimiento: se maneja solo con teclado y el foco va al título del paso', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento', { width: 390, height: 844 });
    await page.locator('[data-new]').focus();
    await page.keyboard.press('Enter');
    const dialog = page.locator('dialog[open]').first();
    await expect(dialog.locator('[data-field="title"]')).toBeFocused();
    await page.keyboard.type('Plazo en Cali');
    await page.keyboard.press('Tab');
    await expect(dialog.locator('[data-field="body"]')).toBeFocused();
    await page.keyboard.type('Cali recibe en tres días.');
    await page.keyboard.press('Tab');
    await expect(dialog.locator('[data-editor-cancel]')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(dialog.locator('[data-next]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(now(dialog)).toHaveText('Paso 2 de 3: Fuente y vigencia');
    await expect(dialog.locator('[data-step-title]')).toBeFocused();
    // El paso hecho es un botón que vuelve sin perder lo escrito.
    await dialog.locator('[data-go-step="1"]').focus();
    await page.keyboard.press('Enter');
    await expect(dialog.locator('[data-step-title]')).toBeFocused();
    await expect(dialog.locator('[data-field="title"]')).toHaveValue('Plazo en Cali');
    await expect(dialog.locator('[data-step-item="1"]')).toHaveAttribute('aria-current', 'step');
    // Escape sin cambios sale sin preguntar y devuelve el foco al botón que abrió.
    await dialog.locator('[data-field="title"]').fill('');
    await dialog.locator('[data-field="body"]').fill('');
    await page.keyboard.press('Escape');
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    await expect(page.locator('[data-new]')).toBeFocused();
    expect(writes(state, 'knowledge')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  for (const [width, height] of VIEWPORTS) {
    test('guías (' + width + ' × ' + height + '): cuatro pasos, recuperar tras recargar y saltar al campo con problema', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/asistente/guias', { width, height });
      await page.getByRole('button', { name: 'Editar guía de «Asesoría de rutina»' }).click();
      const dialog = page.locator('dialog[open]').first();
      await expect(now(dialog)).toHaveText('Paso 1 de 4: Estilo');
      await expect(dialog.locator('[data-field="tone"]')).toBeFocused();
      await expect(dialog.locator('[data-next]')).toBeInViewport();
      await expect(dialog.locator('[data-field="avoid"]')).toHaveCount(0);
      await dialog.locator('[data-field="tone"]').selectOption('brief');
      await dialog.locator('[data-next]').click();
      await expect(now(dialog)).toHaveText('Paso 2 de 4: Qué decir');
      await dialog.locator('[data-group="highlight"][value="texture"]').check();
      await dialog.locator('[data-next]').click();
      await expect(now(dialog)).toHaveText('Paso 3 de 4: Reglas y notas');
      await dialog.locator('[data-field="avoid"]').fill('https://malo.test');
      await dialog.locator('[data-next]').click();
      await expect(now(dialog)).toHaveText('Paso 4 de 4: Revisar y aplicar');
      await expect(dialog.locator('[data-review]')).toContainText('Breve');
      await expect(dialog.locator('[data-editor-action="publish"]')).toBeInViewport();
      await dialog.locator('[data-editor-action="preview"]').click();
      await expect(dialog.locator('.bsc-asst__problems')).toContainText('Frases a evitar');
      // El problema apunta a su campo: un botón lleva al paso y enfoca el campo.
      await dialog.locator('[data-jump="avoid"]').click();
      await expect(now(dialog)).toHaveText('Paso 3 de 4: Reglas y notas');
      await expect(dialog.locator('[data-field="avoid"]')).toBeFocused();
      await shot(page, 'ux09-' + width + '-guias-paso3-problema');
      // Recargar: el borrador vuelve en el paso donde se quedó, con todo lo escrito.
      await reopen(page);
      await expect(page.locator('[data-pending-draft]')).toContainText('«Asesoría de rutina»');
      await page.locator('[data-pending-resume]').click();
      await expect(now(dialog)).toHaveText('Paso 3 de 4: Reglas y notas');
      await expect(dialog.locator('[data-recovered]')).toBeVisible();
      await expect(dialog.locator('[data-field="avoid"]')).toHaveValue('https://malo.test');
      await dialog.locator('[data-go-step="1"]').click();
      await expect(dialog.locator('[data-field="tone"]')).toHaveValue('brief');
      await dialog.locator('[data-next]').click();
      await expect(dialog.locator('[data-group="highlight"][value="texture"]')).toBeChecked();
      await dialog.locator('[data-next]').click();
      await dialog.locator('[data-field="avoid"]').fill('frase prohibida');
      await dialog.locator('[data-next]').click();
      // Un fallo al guardar conserva todo; reintentar guarda una vez y limpia el borrador.
      state.status['POST playbook/explore/draft'] = { status: 500, once: true };
      await dialog.locator('[data-editor-action="draft"]').click();
      await expect(page.locator('[data-editor-notice]')).toContainText('Tu texto sigue aquí');
      expect(await drafts(page)).toHaveLength(1);
      await page.locator('[data-editor-retry]').click();
      await expect(page.locator('[data-status]').first()).toHaveText('Borrador guardado.');
      expect(await drafts(page)).toEqual([]);
      expect(state.playbook.find((g) => g.intent === 'explore').draft).toMatchObject({ tone: 'brief', highlight: ['texture'], avoid: ['frase prohibida'] });
      expect(writes(state, 'playbook/explore/publish')).toHaveLength(0);
      expect(state.external).toEqual([]);
    });
  }

  test('guías: Escape en el editor sucio pregunta y nunca descarta; el borrador sobrevive a cambiar de sección', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/guias', { width: 390, height: 844 });
    await page.getByRole('button', { name: 'Editar guía de «Precio y stock»' }).click();
    const dialog = page.locator('dialog[open]').first();
    await dialog.locator('[data-field="tone"]').selectOption('professional');
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-confirm-cancel]')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog.locator('[data-field="tone"]')).toHaveValue('professional');
    expect(await drafts(page)).toEqual(['bsc-chat:step-draft:5:playbook:stock']);
    await page.evaluate(() => { window.location.hash = '#/asistente/conocimiento'; });
    await expect(page.locator('[data-view="assistant-knowledge"]')).toBeVisible();
    await page.evaluate(() => { window.location.hash = '#/asistente/guias'; });
    await expect(page.locator('[data-pending-draft]')).toContainText('«Precio y stock»');
    await page.locator('[data-pending-discard]').click();
    await expect(page.locator('[data-pending-draft]')).toHaveCount(0);
    expect(await drafts(page)).toEqual([]);
    expect(writes(state, 'playbook/stock/draft')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  for (const [width, height] of VIEWPORTS) {
    test('campañas (' + width + ' × ' + height + '): progreso, error en el paso 2 sin perder el 1, recuperar y crear sin publicar', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/campanas/nueva', { width, height }, '[data-builder-view]');
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 1 de 4: Cuándo');
      await expect(page.locator('[data-step-bar]')).toHaveAttribute('data-step-bar', '25');
      await page.getByLabel('Reactivación').check();
      await page.locator('#bsc-cmp-date').fill(ymd(Date.now() + 3 * 86400000));
      await expect(page.locator('[data-next]')).toBeInViewport();
      await page.locator('[data-next]').click();
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 2 de 4: A quién');
      await page.locator('#bsc-cmp-days').fill('0');
      await page.locator('[data-next]').click();
      await expect(page.locator('[data-error-for="bsc-cmp-days"]')).toBeVisible();
      await expect(page.locator('#bsc-cmp-days')).toBeFocused();
      await page.locator('[data-prev]').click();
      await expect(page.locator('#bsc-cmp-name')).toHaveValue('Reactivación');
      await page.locator('[data-next]').click();
      await page.locator('#bsc-cmp-days').fill('45');
      await page.locator('[data-next]').click();
      await page.locator('[data-next]').click();
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 4 de 4: Límites y revisión');
      await expect(page.locator('[data-create]')).toBeInViewport();
      await shot(page, 'ux09-' + width + '-campanas-paso4');
      // Recargar no pierde nada; nada se creó en el servidor.
      await reopen(page, '[data-builder-view]');
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 4 de 4: Límites y revisión');
      await expect(page.locator('[data-recovered]')).toBeVisible();
      await expect(page.locator('[data-review]')).toContainText('45 días');
      expect(writes(state, 'campaigns')).toHaveLength(0);
      // Empezar de cero borra el borrador.
      await page.locator('[data-recovered-discard]').click();
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 1 de 4: Cuándo');
      await expect(page.locator('#bsc-cmp-name')).toHaveValue('');
      expect(await drafts(page)).toEqual([]);
      // Camino completo: un fallo del servidor no pierde nada; crear limpia el borrador; programar pide confirmar.
      await page.getByLabel('Reactivación').check();
      await page.locator('#bsc-cmp-date').fill(ymd(Date.now() + 3 * 86400000));
      for (let n = 0; n < 3; n += 1) await page.locator('[data-next]').click();
      state.status['POST campaigns'] = { status: 503, once: true };
      await page.locator('[data-create]').click();
      await expect(page.locator('[data-error]')).toBeVisible();
      await expect(page.locator('[data-review]')).toContainText('Reactivación');
      expect(await drafts(page)).toHaveLength(1);
      await page.locator('[data-retry]').click();
      await expect(page.locator('[data-created]')).toBeVisible();
      expect(await drafts(page)).toEqual([]);
      expect(state.campaigns).toHaveLength(1);
      await page.locator('[data-audience]').click();
      await expect(page.locator('[data-schedule]')).toBeEnabled();
      await page.locator('[data-schedule]').click();
      await expect(page.locator('[data-confirm]')).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(page.locator('[data-confirm]')).toBeHidden();
      expect(writes(state, 'campaigns/00000000-0000-4000-8000-0000000000a1/schedule')).toHaveLength(0);
      expect(state.external).toEqual([]);
    });
  }

  test('campañas: un borrador viejo con la fecha vencida vuelve al paso que falla en vez de crear', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/campanas/nueva', { width: 390, height: 844 }, '[data-builder-view]');
    await page.getByLabel('Reactivación').check();
    await page.locator('#bsc-cmp-date').fill(ymd(Date.now() + 3 * 86400000));
    for (let n = 0; n < 3; n += 1) await page.locator('[data-next]').click();
    await page.evaluate(() => {
      const key = Object.keys(sessionStorage).find((item) => item.includes('campaign:new'));
      const saved = JSON.parse(sessionStorage.getItem(key));
      saved.data.form.date = '2020-01-01';
      sessionStorage.setItem(key, JSON.stringify(saved));
    });
    await reopen(page, '[data-builder-view]');
    await page.locator('[data-create]').click();
    await expect(page.locator('[data-step-now]')).toHaveText('Paso 1 de 4: Cuándo');
    await expect(page.locator('[data-error-for="bsc-cmp-date"]')).toBeVisible();
    await expect(page.locator('#bsc-cmp-date')).toBeFocused();
    expect(writes(state, 'campaigns')).toHaveLength(0);
    expect(state.external).toEqual([]);
  });

  for (const [width, height] of VIEWPORTS) {
    test('privacidad (' + width + ' × ' + height + '): progreso, filtros recuperables y el correo nunca se guarda', async ({ context, page }) => {
      const state = await serve(context);
      await open(page, '#/ajustes/privacidad', { width, height }, '[data-view="settings-privacy"]');
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 1 de 3: Escribir el correo');
      await page.locator('[data-filter="actor"]').fill('7');
      await page.locator('[data-filter="action"]').fill('published');
      await page.locator('[data-email]').fill('sofia.prueba@example.invalid');
      await page.locator('[data-review-go]').click();
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 3 de 3: Exportar o borrar');
      await expect(page.locator('[data-export]')).toBeVisible();
      await shot(page, 'ux09-' + width + '-privacidad-paso3');
      const stored = await page.evaluate(() => JSON.stringify({ s: { ...sessionStorage }, l: { ...localStorage } }));
      expect(stored).not.toContain('sofia.prueba');
      expect(await drafts(page)).toEqual(['bsc-chat:step-draft:5:privacy:filters']);
      // Escape en el diálogo de borrado cancela: no se borra nada.
      await page.locator('[data-erase-open]').click();
      await expect(page.locator('[data-confirm-text]')).toBeFocused();
      await page.locator('[data-confirm-text]').fill('BORRAR sofia.prueba@example.invalid');
      await page.keyboard.press('Escape');
      await expect(page.locator('[data-erase-form]')).toBeHidden();
      expect(writes(state, 'audit/privacy/erase')).toHaveLength(0);
      // Recargar: vuelven los filtros, no el correo.
      await reopen(page, '[data-view="settings-privacy"]');
      await expect(page.locator('[data-filter="actor"]')).toHaveValue('7');
      await expect(page.locator('[data-filter="action"]')).toHaveValue('published');
      await expect(page.locator('[data-email]')).toHaveValue('');
      await expect(page.locator('[data-step-now]')).toHaveText('Paso 1 de 3: Escribir el correo');
      expect(state.calls.filter((c) => c.endpoint === 'audit').at(-1).query.get('actor')).toBe('7');
      await page.locator('[data-clear]').click();
      expect(await drafts(page)).toEqual([]);
      expect(await overflow(page)).toBeLessThanOrEqual(0);
      expect(state.external).toEqual([]);
    });
  }
});
