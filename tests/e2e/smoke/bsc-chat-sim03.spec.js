const { test, expect } = require('@playwright/test');
const { setup, startSidecar, serve, open, enter, leave, banner, problems, sid, ME, iso } = require('./bsc-chat-sim-fixture.cjs');

setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(() => sim.stop());

for (const viewport of [{ width: 320, height: 740 }, { width: 390, height: 844 }, { width: 1366, height: 768 }]) {
  test('SIM03 · ámbito, teclado y salida a ' + viewport.width + ' px', async ({ page, context }) => {
    const state = await serve(context, sim);
    await open(page, '#/conversaciones', viewport);
    await expect(page.locator('#adminmenu')).toBeAttached();
    const mobile = viewport.width < 782;
    if (mobile) {
      const menu = page.getByRole('button', { name: 'Más secciones de Chat BSC' });
      await expect(menu).toBeVisible();
      await menu.focus();
      await page.keyboard.press('Enter');
    }
    const choose = page.getByRole('button', { name: 'Datos demo', exact: true });
    await expect(choose).toBeVisible();
    await choose.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Explora la tienda demo' });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Escenario').selectOption('tienda_minima');
    await dialog.getByRole('button', { name: 'Abrir tienda demo' }).click();
    await expect(banner(page)).toContainText('Demostración');
    await expect(banner(page)).toContainText('sin envíos');
    await expect(page.locator('[data-mode-value]')).toHaveText('Simulación');
    const practice = page.getByRole('button', { name: 'Practicar', exact: true });
    if (!await practice.isVisible() && mobile) {
      await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    }
    await practice.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('dialog', { name: 'Practicar una venta' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog', { name: 'Practicar una venta' })).toHaveCount(0);
    if (mobile && !await page.getByRole('button', { name: 'Cambiar demo' }).isVisible()) {
      await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    }
    await page.getByRole('button', { name: 'Cambiar demo' }).click();
    const reset = page.getByRole('dialog', { name: 'Cambiar de escenario' });
    await expect(reset).toContainText('reemplaza la práctica');
    await reset.getByRole('button', { name: 'Cancelar' }).click();
    const creates = () => state.demoCalls.filter((c) => c.endpoint === 'simulation/runs' && c.method === 'POST').length;
    expect(creates()).toBe(1);
    if (mobile && !await page.getByRole('button', { name: 'Cambiar demo' }).isVisible()) {
      await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    }
    await page.getByRole('button', { name: 'Cambiar demo' }).click();
    await reset.getByRole('button', { name: 'Iniciar otra demo' }).click();
    await expect.poll(creates).toBe(2);
    await expect(banner(page)).toContainText('Demostración');
    await leave(page);
    await expect(banner(page)).toHaveCount(0);
    expect(state.storeWrites).toEqual([]);
    expect(state.external).toEqual([]);
    expect(problems.get(page)).toEqual([]);
    const demo = state.demoCalls.filter((c) => c.endpoint.startsWith('simulation/'));
    expect(demo.length).toBeGreaterThan(0);
  });
}

test('SIM03 · regresar al hilo y borrador sin exponerlo al ensayo', async ({ page, context }) => {
  const secret = 'Borrador privado de tienda A';
  const threads = [{ id: sid(1), channel: 'web', state: 'human', owner_id: ME, version: 1, display_name: 'Cliente A', last_at: iso(1), unread: 0, preview: 'Mensaje A' }];
  const state = await serve(context, sim, { threads });
  await open(page, '#/conversaciones');
  await page.locator('.bsc-conv__row', { hasText: 'Cliente A' }).click();
  const field = page.getByRole('textbox', { name: 'Respuesta al cliente' });
  await expect(field).toBeVisible();
  await field.fill(secret);
  const original = page.url();
  await enter(page);
  await expect(banner(page)).toBeVisible();
  await expect(page.getByText(secret)).toHaveCount(0);
  expect(JSON.stringify(state.demoCalls.map((c) => c.body))).not.toContain(secret);
  const storage = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
  expect(storage).not.toContain(secret);
  await page.reload();
  await expect(banner(page)).toBeVisible();
  await expect(page.getByText(secret)).toHaveCount(0);
  await leave(page);
  await expect(banner(page)).toHaveCount(0);
  await expect(page).toHaveURL(original);
  // Recargar purga borradores en memoria por diseño.
  await expect(field).toHaveValue('');
  await field.fill(secret);
  await enter(page);
  await leave(page);
  await expect(page).toHaveURL(original);
  await expect(field).toHaveValue(secret);
  expect(JSON.stringify(state.demoCalls.map((c) => c.body))).not.toContain(secret);
  expect(state.storeWrites.filter((c) => !c.endpoint.endsWith('/read'))).toEqual([]);
  expect(JSON.stringify(state.storeWrites.map((c) => c.body))).not.toContain(secret);
  expect(state.external).toEqual([]);
});

test('SIM03 · permiso retirado y recuperación tras caducidad', async ({ page, context }) => {
  const state = await serve(context, sim);
  await open(page);
  await enter(page);
  state.demoStatus = 403;
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(banner(page)).toHaveCount(0, { timeout: 20000 });
  await expect(page.locator('.bsc-conv__row', { hasText: 'Clienta Real Única' })).toBeVisible();
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});

test('SIM03 · caducidad visible sin retorno silencioso', async ({ page, context }) => {
  const state = await serve(context, sim);
  await open(page);
  await enter(page);
  await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
  const before = state.storeCalls.length;
  await sim.ask({ op: 'expire', actor: ME });
  await page.reload();
  await expect(page.getByText('La demostración caducó')).toBeVisible();
  await expect(banner(page)).toContainText('caducada');
  expect(state.storeCalls.slice(before)).toEqual([]);
  await page.getByRole('button', { name: 'Volver a la tienda' }).click();
  await expect(page.locator('.bsc-conv__row', { hasText: 'Clienta Real Única' })).toBeVisible();
  expect(state.external).toEqual([]);
});

test('SIM03 · salir con acuse de práctica pendiente mantiene aislada la tienda', async ({ page, context }) => {
  const state = await serve(context, sim);
  let release;
  state.holdDemo = {
    used: false,
    match: (call) => call.body?.command === 'practice' && call.body?.action === 'add',
    wait: new Promise((resolve) => { release = resolve; }),
  };
  await open(page);
  await enter(page);
  await page.getByRole('button', { name: 'Practicar', exact: true }).click();
  const practice = page.getByRole('dialog', { name: 'Practicar una venta' });
  await practice.locator('[data-practice-action="add"]').click();
  await expect.poll(() => state.holdDemo.used).toBe(true);
  await practice.getByRole('button', { name: 'Cerrar práctica' }).click();
  const before = state.storeCalls.length;
  await leave(page);
  await expect(banner(page)).toHaveCount(0);
  release();
  await expect(page.locator('.bsc-conv__row', { hasText: 'Clienta Real Única' })).toBeVisible();
  await expect(page.getByRole('dialog', { name: 'Practicar una venta' })).toHaveCount(0);
  expect(state.storeCalls.slice(before).filter((c) => c.method !== 'GET' && !c.endpoint.endsWith('/read'))).toEqual([]);
  expect(state.external).toEqual([]);
});
