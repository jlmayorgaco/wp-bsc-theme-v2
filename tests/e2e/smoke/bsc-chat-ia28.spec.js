const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wp = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || 'php';
const origin = 'https://example.invalid';
const core = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const mime = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.woff': 'font/woff', '.svg': 'image/svg+xml' };
test.skip(!fs.existsSync(path.join(wp, 'wp-admin/css/common.min.css')), 'Faltan recursos locales de WordPress.');

function render() {
  const code = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    function current_user_can($c) { return str_starts_with($c, 'bsc_chat_'); }
    function get_current_user_id() { return 5; }
    function admin_url($p = '') { return 'https://example.invalid/wp-admin/' . $p; }
    function rest_url($p) { return 'https://example.invalid/wp-json/' . $p; }
    function wp_create_nonce($a) { return 'fixture-nonce'; }
    function wp_login_url($r = '') { return 'https://example.invalid/wp-login.php'; }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function get_terms($a) { return array(); }
    function esc_attr($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return esc_attr($v); }
    function esc_url($v) { return esc_attr($v); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess','Admin/Capabilities','Admin/TeamPolicy','Application/Data/CommandInput','Application/OperationRejected','Http/Errors','Http/RequestGuard','Http/PublicGuard','Http/RouteHandler','Http/Routes','Http/WebChatController','Http/WebCartController','Domain/Assistant/Playbook','Admin/Screens','Admin/App','Admin/Menu','Admin/Assets','Infrastructure/Db/Schema','Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', code, plugin], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr);
  return result.stdout.replace(/data-config="([^"]*)"/, (_, raw) => {
    const config = JSON.parse(raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&'));
    config.mode = 'supervised';
    return 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '"';
  });
}

async function mount(page, width, height) {
  const content = render();
  const personality = { tone: 'close', emoji: 'moderate', after_hours: 'Volvemos mañana.', hours: { timezone: 'America/Bogota', weekly: { mon: [['09:00','18:00']], tue: [['09:00','18:00']], wed: [['09:00','18:00']], thu: [['09:00','18:00']], fri: [['09:00','18:00']], sat: [], sun: [] } } };
  const active = { version: 1, status: 'active', instructions: 'Consulta el catálogo.', greeting: 'Hola.', handoff: 'Te atenderá una asesora.', mode: 'suggest', topics: ['catalog'], channels: ['whatsapp'], daily_limit_cents: 100, personality };
  const calls = [], external = [];
  let draft;
  await page.setViewportSize({ width, height });
  await page.clock.install({ time: new Date('2026-01-15T15:00:00Z') });
  await page.route('**/*', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) { external.push(url.origin); return route.abort(); }
    const send = (status, body, contentType = 'text/html') => route.fulfill({ status, body, contentType });
    const json = (status, data) => route.fulfill({ status, json: data });
    if (url.pathname === '/wp-admin/admin.php') return send(200, `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/theme/assets/css/tokens.css"><link rel="stylesheet" href="/theme/assets/css/app.css"></head><body class="wp-admin wp-core-ui auto-fold"><div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu"><li><a href="#">BSC</a></li></ul></div></div><div id="wpcontent"><div id="wpbody"><div id="wpbody-content">${content}</div></div></div></div>${core.map(f => '<script src="/wp-includes/js/dist/' + f + '"></script>').join('')}<script src="/theme/assets/app/app.js"></script></body></html>`);
    if (url.pathname.startsWith('/wp-admin/') || url.pathname.startsWith('/wp-includes/') || url.pathname.startsWith('/theme/assets/')) {
      const file = url.pathname.startsWith('/theme/assets/') ? path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length)) : path.join(wp, url.pathname);
      if (fs.existsSync(file)) return send(200, fs.readFileSync(file), mime[path.extname(file)] || 'application/octet-stream');
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? req.postDataJSON() : null;
    calls.push({ endpoint, method: req.method(), body });
    if (endpoint === 'settings' && req.method() === 'GET') return json(200, { items: draft ? [draft, active] : [active] });
    if (endpoint === 'settings/drafts') { draft = { ...body, version: 2, status: 'draft', review: { total: 36, failed: [], fields: [] } }; return json(201, draft); }
    if (/^settings\/[12]\/simulate$/.test(endpoint)) return json(200, { route: 'reply', reason: 'local_greeting', text: endpoint.includes('/2/') ? draft.greeting : active.greeting });
    if (endpoint === 'settings/2/publish') {
      Object.assign(active, draft, { status: 'active' });
      return json(200, active);
    }
    return json(404, {});
  });
  await page.goto(origin + '/wp-admin/admin.php?page=bsc-chat#/asistente');
  return { calls, external };
}

for (const [width, height] of [[1366,768], [390,844]]) {
  test('IA28 · ensayo y confirmación a ' + width, async ({ page }) => {
    const { calls, external } = await mount(page, width, height);
    const publish = page.locator('[data-publish]');
    await expect(publish).toBeDisabled();
    const instructions = page.getByRole('tab', { name: 'Instrucciones' });
    if (await instructions.isVisible()) await instructions.click();
    const greeting = page.locator('textarea').filter({ visible: true });
    // Edita una instrucción desde su etiqueta para crear una revisión nueva.
    const field = page.getByRole('textbox', { name: 'Instrucciones de venta' });
    await field.fill('Consulta el catálogo antes de responder.');
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    const preview = page.getByRole('button', { name: 'Ver prueba y publicación' });
    if (await preview.isVisible()) await preview.click();
    await expect(publish).toBeDisabled();
    await page.getByLabel('Mensaje de prueba').fill('Hola');
    await page.getByRole('button', { name: 'Probar', exact: true }).click();
    await expect(page.getByRole('region', { name: 'Comparación del ensayo' })).toBeVisible();
    await expect(publish).toBeEnabled();
    await publish.click();
    const confirm = page.getByRole('group', { name: 'Confirmar publicación' });
    await expect(confirm).toBeVisible();
    await confirm.getByRole('button', { name: 'Cancelar' }).click();
    expect(calls.filter(c => c.endpoint.endsWith('/publish'))).toHaveLength(0);
    await publish.click();
    await confirm.getByRole('button', { name: 'Confirmar publicación' }).click();
    await expect.poll(() => calls.filter(c => c.endpoint.endsWith('/publish')).length).toBe(1);
    expect(calls.filter(c => c.endpoint.endsWith('/simulate')).map(c => c.endpoint).sort()).toEqual(['settings/1/simulate','settings/2/simulate']);
    expect(external).toEqual([]);
  });
}
