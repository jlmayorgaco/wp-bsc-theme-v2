const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
function render(mode, configure) {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $inbox_url = '/wp-admin/admin.php?page=bsc-chat-inbox';
    $assistant_url = '/wp-admin/admin.php?page=bsc-chat-assistant'; $nonce = 'fixture-nonce';
    $mode = $argv[2]; $can_configure = '1' === $argv[3];
    require $argv[1] . '/views/followups.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, mode, configure ? '1' : '0'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}
function job() {
  return { id: '00000000-0000-4000-8000-000000000001', thread_id: '00000000-0000-4000-8000-000000000002', channel: 'whatsapp', purpose: 'cart', status: 'blocked', reason: 'permission_missing', due_at: '2026-01-15T15:26:00Z', version: 1 };
}
async function mount(page, state = {}, options = {}) {
  state.items = options.empty ? [] : [job(), { ...job(), id: '00000000-0000-4000-8000-000000000003', purpose: 'payment', status: 'sent', reason: 'allowed' }];
  state.rules = { version: 1, cart_enabled: true, delay_minutes: 60, max_per_cart: 1, template_name: 'carrito' };
  state.calls = [];
  await page.setViewportSize({ width: 1440, height: 960 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname === '/wp-admin/') return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const body = req.postDataJSON();
    state.calls.push({ endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.fail) { const status = state.fail; state.fail = 0; return route.fulfill({ status, json: {} }); }
    if (endpoint === 'followups') {
      const channel = url.searchParams.get('channel'), status = url.searchParams.get('status');
      return route.fulfill({ json: { items: state.items.filter(i => (!channel || i.channel === channel) && (!status || i.status === status)) } });
    }
    if (endpoint === 'rules') {
      if (req.method() === 'PUT') state.rules = { ...body, version: body.version + 1 };
      return route.fulfill({ json: state.rules });
    }
    if (endpoint?.endsWith('/cancel')) {
      const item = state.items.find(i => endpoint.includes(i.id));
      if (!item) return route.fulfill({ status: 404, json: {} });
      item.status = 'cancelled'; item.reason = 'cancelled_by_operator'; item.version++;
      return route.fulfill({ json: item });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.mode || 'supervised', options.configure !== false));
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/followups.css') });
  for (const file of ['api.js', 'followups.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}
test('tabla, finalidad, filtros y cancelación persistente', async ({ page }, info) => {
  const state = {};
  await mount(page, state);
  await expect(page.getByRole('table')).toBeVisible();
  await expect(page.getByText('Sin autorización vigente')).toBeVisible();
  await expect(page.getByText('Promoción', { exact: true })).toBeVisible();
  await expect(page.getByText('Servicio', { exact: true })).toBeVisible();
  await info.attach('out08-escritorio', { body: await page.screenshot(), contentType: 'image/png' });
  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('button', { name: /Cancelar seguimiento/ }).click();
  await expect(page.getByRole('status')).toContainText('cancelado');
  await expect(page.getByRole('table').getByText('Cancelado', { exact: true })).toBeVisible();
  expect(state.calls.find(c => c.method === 'POST')).toMatchObject({ body: { version: 1, reason: expect.any(String) }, key: expect.any(String), nonce: 'fixture-nonce' });
  await page.getByLabel('Estado', { exact: true }).selectOption('sent');
  await expect(page.getByRole('row')).toHaveCount(2);
});
test('reglas con error, conflicto y edición conservada', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const opener = page.getByRole('button', { name: /Reglas de envío/ });
  await opener.click();
  await expect(page.getByLabel('Demora en minutos')).toHaveValue('60');
  await page.getByLabel('Demora en minutos').fill('90');
  state.fail = 409; state.rules.version = 2;
  await page.getByRole('button', { name: 'Guardar reglas' }).click();
  await expect(page.getByRole('dialog').getByRole('status')).toContainText('Versión actual 2');
  await expect(page.getByLabel('Demora en minutos')).toHaveValue('90');
  state.fail = 503;
  await page.getByRole('button', { name: 'Guardar reglas' }).click();
  await expect(page.getByRole('dialog').getByRole('status')).toContainText('No se pudo guardar');
  await page.getByRole('button', { name: 'Guardar reglas' }).click();
  await expect(page.getByRole('dialog')).toBeHidden();
  await expect(opener).toBeFocused();
  expect(state.rules.delay_minutes).toBe(90);
  const writes = state.calls.filter(c => c.method === 'PUT');
  expect(writes[1].key).toBe(writes[2].key);
});
test('móvil etiquetado y navegación por teclado', async ({ page }, info) => {
  await mount(page);
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await page.setViewportSize({ width, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Carritos' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Carritos' })).toHaveAttribute('aria-current', 'true');
  await expect(page.getByText('Sin autorización vigente')).toBeVisible();
  await info.attach('out08-movil', { body: await page.screenshot(), contentType: 'image/png' });
});
test('vacío, error recuperable y permiso retirado', async ({ page }) => {
  const state = {};
  await mount(page, state, { empty: true, configure: false });
  await expect(page.getByRole('status')).toContainText('No hay');
  await expect(page.getByRole('button', { name: /Reglas de envío/ })).toHaveCount(0);
  state.fail = 503;
  await page.getByLabel('Canal', { exact: true }).selectOption('whatsapp');
  await expect(page.getByRole('status')).toContainText('reintentar');
  state.fail = 403;
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.getByRole('status')).toContainText('permiso');
  await expect(page.getByRole('table')).toHaveCount(0);
});
test('simulación aislada sin solicitudes de red', async ({ page }) => {
  const state = {};
  await mount(page, state, { mode: 'simulation' });
  await expect(page.getByRole('table')).toBeVisible();
  await expect(page.getByText('Simulación · Los cambios se descartan al salir')).toBeVisible();
  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('button', { name: /Cancelar seguimiento/ }).first().click();
  await expect(page.getByRole('status')).toContainText('cancelado');
  expect(state.calls).toHaveLength(0);
});
