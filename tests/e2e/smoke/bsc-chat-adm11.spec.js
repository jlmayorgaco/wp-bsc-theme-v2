const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  conversaciones: { 'bsc-chat': { slug: 'bsc-chat', label: 'Conversaciones', section: 'conversaciones' } },
  equipo: { 'bsc-chat-team': { slug: 'bsc-chat-team', label: 'Equipo', section: 'equipo' } }
};

function render() {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return true; }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce'; $mode = 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/team.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function member(over = {}) {
  return { user_id: 21, name: 'Ana Prueba', timezone: 'America/Bogota', available: true, configured: true, windows: ['1 09:00-13:00', '1 14:00-18:00'], on_duty: true, load: 2, ...over };
}

function roster(over = {}) {
  return {
    settings: { auto_assign: true, max_wait_seconds: 600 },
    members: [
      member(),
      member({ user_id: 22, name: 'Bruno Prueba', windows: [], configured: false, available: false, on_duty: false, load: 0 }),
      member({ user_id: 23, name: 'Carla Prueba', windows: ['1 00:00-24:00'], available: false, on_duty: false, load: 1 })
    ],
    review: { waiting: 0, oldest_seconds: null, on_duty: 1 },
    ...over
  };
}

// Servidor sintético: conserva el estado entre recargas del mismo caso.
async function mount(page, state, options = {}) {
  state.roster = state.roster || roster(options.roster);
  state.calls = state.calls || [];
  await page.setViewportSize(options.viewport || { width: 1440, height: 960 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const body = req.postDataJSON();
    state.calls.push({ endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    if (state.fail && (!state.failOn || state.failOn === endpoint)) { const status = state.fail; if (!state.sticky) state.fail = 0; return route.fulfill({ status, json: {} }); }
    if (endpoint === 'team') return route.fulfill({ json: state.roster });
    if (endpoint === 'team/shifts') {
      const item = state.roster.members.find(m => m.user_id === body.user_id);
      if (!item) return route.fulfill({ status: 400, json: {} });
      Object.assign(item, { timezone: body.timezone, available: body.available, windows: body.windows, configured: true });
      return route.fulfill({ json: item });
    }
    if (endpoint === 'team/settings') {
      state.roster.settings = { auto_assign: body.auto_assign, max_wait_seconds: body.max_wait_seconds };
      return route.fulfill({ json: state.roster.settings });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/team.css') });
  for (const file of ['api.js', 'team.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const writes = state => state.calls.filter(c => c.method === 'POST');

test('lista a cada persona con su estado, carga y horario', async ({ page }) => {
  await mount(page, {});
  await expect(page.getByRole('heading', { name: 'Equipo' })).toBeVisible();
  const ana = page.locator('[data-member="21"]');
  await expect(ana).toContainText('Ana Prueba');
  await expect(ana).toContainText('En turno');
  await expect(ana).toContainText('2 chats');
  await expect(ana).toContainText('Lun 09:00–13:00');
  await expect(ana).toContainText('Lun 14:00–18:00');
  await expect(page.locator('[data-member="22"]')).toContainText('Sin horario');
  await expect(page.locator('[data-member="23"]')).toContainText('No disponible');
  await expect(page.locator('[data-member="23"]')).toContainText('1 chat');
  // Ni correos ni teléfonos en el DOM.
  expect(await page.locator('.bsc-team').innerText()).not.toMatch(/@|\+57|token|secret/i);
  const nav = page.getByRole('navigation', { name: 'Chat BSC' });
  await expect(nav.getByRole('link', { name: 'Equipo' })).toHaveAttribute('aria-current', 'page');
});

test('editar el horario envía el cuerpo esperado y se refleja', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Editar horario de Bruno Prueba' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('Horario de Bruno Prueba');
  await expect(dialog.getByLabel('Disponible para recibir chats')).not.toBeChecked();
  await dialog.getByLabel('Disponible para recibir chats').check();
  await dialog.getByRole('button', { name: 'Agregar tramo' }).click();
  const row = dialog.locator('[data-window]').first();
  await row.getByLabel('Día').selectOption('1');
  await row.getByLabel('Desde').fill('08:00');
  await row.getByLabel('Hasta').fill('17:00');
  expect(writes(state)).toHaveLength(0);
  await dialog.getByRole('button', { name: 'Guardar horario' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  const [call] = writes(state);
  expect(call.endpoint).toBe('team/shifts');
  expect(call.body).toEqual({ user_id: 22, timezone: 'America/Bogota', available: true, windows: ['1 08:00-17:00'] });
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  await expect(page.locator('[data-member="22"]')).toContainText('Lun 08:00–17:00');
  await expect(page.locator('[data-member="22"]')).not.toContainText('Sin horario');
  await expect(page.locator('[data-status]')).toContainText('Horario de Bruno Prueba guardado');
  // Recarga: el servidor conserva el cambio.
  await mount(page, state);
  await expect(page.locator('[data-member="22"]')).toContainText('Lun 08:00–17:00');
});

test('ajustes de reparto: apagar y fijar el tiempo máximo en minutos', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const form = page.locator('[data-settings-form]');
  await expect(form.getByLabel('Asignación automática')).toBeChecked();
  await expect(form.getByLabel('Avisar a supervisión tras (minutos)')).toHaveValue('10');
  await form.getByLabel('Asignación automática').uncheck();
  await form.getByLabel('Avisar a supervisión tras (minutos)').fill('15');
  await form.getByRole('button', { name: 'Guardar reparto' }).click();
  await expect(page.locator('[data-settings-status]')).toContainText('Reparto guardado');
  expect(writes(state).map(c => [c.endpoint, c.body])).toEqual([['team/settings', { auto_assign: false, max_wait_seconds: 900 }]]);
});

test('adverso: sin nadie en turno las esperas quedan en Por revisar y se explica cuándo avisa', async ({ page }) => {
  await mount(page, {}, { roster: {
    members: [member({ on_duty: false, load: 0 })],
    review: { waiting: 2, oldest_seconds: 420, on_duty: 0 }
  } });
  const review = page.locator('[data-review]');
  await expect(review).toContainText('2 en espera');
  await expect(review).toContainText('7 min');
  await expect(page.locator('[data-review-note]')).toContainText('Nadie está en turno');
  await expect(page.locator('[data-review-note]')).toContainText('Por revisar');
  await expect(page.locator('[data-review-note]')).toContainText('10 min');
  // Con alguien en turno el aviso desaparece.
  await mount(page, {}, { roster: { review: { waiting: 2, oldest_seconds: 420, on_duty: 1 } } });
  await expect(page.locator('[data-review]')).toContainText('2 en espera');
  await expect(page.locator('[data-review-note]')).toBeHidden();
});

test('adverso: un horario inválido no se envía y el doble clic envía una sola vez', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Editar horario de Ana Prueba' }).click();
  const dialog = page.getByRole('dialog');
  const save = dialog.getByRole('button', { name: 'Guardar horario' });
  const first = dialog.locator('[data-window]').first();
  await first.getByLabel('Desde').fill('13:00');
  await first.getByLabel('Hasta').fill('09:00');
  await save.click();
  await expect(dialog.getByRole('alert')).toContainText('terminar después');
  expect(writes(state)).toHaveLength(0);
  // Solapados.
  await first.getByLabel('Desde').fill('09:00');
  await first.getByLabel('Hasta').fill('15:00');
  await save.click();
  await expect(dialog.getByRole('alert')).toContainText('se cruzan');
  expect(writes(state)).toHaveLength(0);
  // Válido, con doble clic y servidor lento.
  await first.getByLabel('Hasta').fill('13:00');
  state.delay = 200;
  await save.dblclick();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(writes(state)).toHaveLength(1);
  expect(writes(state)[0].body.windows).toEqual(['1 09:00-13:00', '1 14:00-18:00']);
});

test('adverso: demasiados tramos se rechazan en pantalla', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Editar horario de Bruno Prueba' }).click();
  const dialog = page.getByRole('dialog');
  const add = dialog.getByRole('button', { name: 'Agregar tramo' });
  for (let i = 0; i < 28; i++) await add.click();
  await expect(dialog.locator('[data-window]')).toHaveCount(28);
  await expect(add).toBeDisabled();
});

test('adverso: error del servidor al guardar se explica sin cerrar y un 403 de escritura no bloquea la pantalla', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Editar horario de Ana Prueba' }).click();
  const dialog = page.getByRole('dialog');
  state.fail = 400; state.failOn = 'team/shifts';
  await dialog.getByRole('button', { name: 'Guardar horario' }).click();
  await expect(dialog.getByRole('alert')).toContainText('No se guardó');
  await expect(dialog).toBeVisible();
  state.fail = 403; state.failOn = 'team/shifts';
  await dialog.getByRole('button', { name: 'Guardar horario' }).click();
  await expect(dialog.getByRole('alert')).toContainText('sin permiso');
  // La lectura sigue permitida: la pantalla y los controles siguen ahí.
  await dialog.getByRole('button', { name: 'Cancelar' }).click();
  await expect(page.locator('[data-member="21"]')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Editar horario de Ana Prueba' })).toBeVisible();
});

test('carga, vacío, error recuperable, sesión vencida y permiso retirado', async ({ page }) => {
  const slow = { delay: 400 };
  await mount(page, slow);
  await expect(page.locator('[data-status]')).toContainText('Cargando');
  await expect(page.locator('[data-member="21"]')).toBeVisible();
  const empty = {};
  await mount(page, empty, { roster: { members: [], review: { waiting: 0, oldest_seconds: null, on_duty: 0 } } });
  await expect(page.locator('[data-empty]')).toContainText('No hay personas');
  const broken = { fail: 503 };
  await mount(page, broken);
  await expect(page.locator('[data-status]')).toContainText('No se pudo cargar');
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-member="21"]')).toBeVisible();
  const expired = { fail: 401 };
  await mount(page, expired);
  await expect(page.locator('[data-status]')).toContainText('Sesión vencida');
  await expect(page.locator('[data-member]')).toHaveCount(0);
  const revoked = { fail: 403 };
  await mount(page, revoked);
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.getByRole('button', { name: /Editar horario|Guardar reparto/ })).toHaveCount(0);
});

test('teclado: el foco entra al diálogo, no sale con Tab y Escape lo devuelve', async ({ page }) => {
  await mount(page, {});
  const opener = page.getByRole('button', { name: 'Editar horario de Ana Prueba' });
  await opener.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog')).toBeVisible();
  await expect(page.getByRole('dialog').getByLabel('Disponible para recibir chats')).toBeFocused();
  for (let i = 0; i < 14; i++) await page.keyboard.press('Tab');
  expect(await page.evaluate(() => !!document.activeElement.closest('dialog'))).toBe(true);
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(opener).toBeFocused();
});

test('sin desbordamiento horizontal desde 320 hasta 1536 px', async ({ page }) => {
  const state = {};
  for (const width of [320, 390, 768, 1024, 1536]) {
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(page.locator('[data-member="21"]')).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, 'ancho ' + width).toBeLessThanOrEqual(0);
  }
  await page.getByRole('button', { name: 'Editar horario de Ana Prueba' }).click();
  const box = await page.getByRole('dialog').boundingBox();
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(1536);
});

test('adverso: tras un fallo al guardar el reparto se conservan los valores escritos', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const form = page.locator('[data-settings-form]');
  await form.getByLabel('Asignación automática').uncheck();
  await form.getByLabel('Avisar a supervisión tras (minutos)').fill('15');
  state.fail = 400; state.failOn = 'team/settings';
  await form.getByRole('button', { name: 'Guardar reparto' }).click();
  await expect(page.locator('[data-settings-status]')).toContainText('No se guardó');
  expect(state.calls.filter(c => c.endpoint === 'team').length).toBeGreaterThan(1); // se releyó lo demás
  await expect(form.getByLabel('Asignación automática')).not.toBeChecked();
  await expect(form.getByLabel('Avisar a supervisión tras (minutos)')).toHaveValue('15');
  // Reintentar con éxito: se guarda lo escrito.
  await form.getByRole('button', { name: 'Guardar reparto' }).click();
  await expect(page.locator('[data-settings-status]')).toContainText('Reparto guardado');
  expect(writes(state).map(c => c.body)).toEqual([{ auto_assign: false, max_wait_seconds: 900 }, { auto_assign: false, max_wait_seconds: 900 }]);
});
