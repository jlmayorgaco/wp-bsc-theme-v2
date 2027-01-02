const { test, expect } = require('@playwright/test');
const { setup, startSidecar, serve, open, banner, problems, REAL, ME } = require('./bsc-chat-sim-fixture.cjs');

// QA11 en navegador: Tienda → Demo → compra guiada con teclado → red cortada → recarga → permiso retirado → Tienda.
// App compilada en memoria y SimulationController real en un proceso PHP (almacén en memoria). La «Tienda» es un doble que
// hace de centinela: no recibe escrituras y sus datos no cambian. Toda petición fuera del sitio de prueba se aborta y se cuenta.
setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(() => sim.stop());

const SIMULATION = /\/bsc-chat\/v1\/simulation\//;

async function enterByKeyboard(page) {
  const selector = page.getByRole('button', { name: 'Datos demo', exact: true });
  if (!await selector.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).press('Enter');
  await selector.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Explora la tienda demo' });
  await dialog.getByLabel('Escenario').selectOption('tienda_minima');
  await dialog.getByRole('button', { name: 'Abrir tienda demo' }).press('Enter');
  await expect(banner(page)).toBeVisible();
}

async function practice(page) {
  const button = page.getByRole('button', { name: 'Practicar', exact: true });
  if (!await button.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).press('Enter');
  await button.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await expect(dialog).toBeVisible();
  const action = (id) => dialog.locator('[data-practice-action="' + id + '"]');
  return {
    dialog,
    action,
    role: (name) => dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name, exact: true }).press('Enter'),
    // Cada paso espera a que el anterior termine: el botón vuelve a habilitarse o deja de existir.
    step: async (id) => {
      await expect(action(id)).toBeEnabled();
      await action(id).press('Enter');
      await expect(dialog.locator('.bsc-practice__layout[aria-busy="false"]')).toBeVisible();
    },
  };
}

for (const viewport of [{ width: 390, height: 844 }, { width: 1366, height: 768 }]) {
  test('QA11 · jornada con interrupciones sin tocar la tienda a ' + viewport.width + ' px', async ({ page, context }) => {
    test.setTimeout(120000);
    const state = await serve(context, sim);
    const sentinel = JSON.stringify(state.threads);
    const real = page.locator('.bsc-conv__row', { hasText: REAL });
    await open(page, '#/conversaciones', viewport);
    await expect(real).toBeVisible();
    await enterByKeyboard(page);
    await expect(page.getByText(REAL)).toHaveCount(0);
    const run = await page.evaluate(() => {
      const name = Object.keys(sessionStorage).find((k) => k.startsWith('bsc-chat-demo:'));
      return JSON.parse(sessionStorage.getItem(name)).run_id;
    });
    const server = async () => (await sim.ask({ op: 'view', actor: ME, params: { run_id: run }, query: { path: 'practice', params: 'channel=whatsapp&role=supervisor' } })).data.result;

    let p = await practice(page);
    for (const id of ['member', 'add', 'quote', 'confirm', 'wa_consent', 'saved_address', 'wa_review', 'wompi']) await p.step(id);
    await p.role('Supervisión');
    await p.step('payment_reject');
    await p.role('Clienta');
    await p.step('wompi');
    await p.role('Supervisión');
    await p.step('wompi_approved');
    await expect(p.dialog.getByText(/1 pago · 1 confirmación/)).toBeVisible();
    await p.dialog.getByRole('button', { name: 'Avanzar 24 horas' }).press('Enter');
    await expect(p.dialog.getByText(/\+24 h/)).toBeVisible();

    // Red cortada al despachar: aviso, sin efecto; al volver, un solo despacho.
    await page.route(SIMULATION, (route) => route.abort('failed'));
    await p.action('dispatch').press('Enter');
    await expect(p.dialog.getByRole('alert')).toContainText('No se pudo verificar el resultado');
    await page.unroute(SIMULATION);
    expect((await server()).stage).toBe('paid');
    await p.dialog.getByRole('button', { name: 'Actualizar' }).press('Enter');
    await expect(p.dialog.getByRole('alert')).toHaveCount(0);
    await p.step('dispatch');
    await expect.poll(async () => (await server()).stage).toBe('shipped');

    // Reinicio de la pestaña: la demostración y su historia siguen; no vuelve a cobrar.
    const before = await server();
    await page.reload();
    await expect(banner(page)).toBeVisible();
    await expect(page.getByText(REAL)).toHaveCount(0);
    p = await practice(page);
    await p.role('Supervisión');
    await expect(p.dialog.getByText(/1 pago · 1 confirmación/)).toBeVisible();
    const after = await server();
    expect([after.stage, after.ledger, after.confirmations, after.messages.length]).toEqual([before.stage, before.ledger, before.confirmations, before.messages.length]);
    const effects = (await sim.ask({ op: 'effects', actor: ME, id: run })).data.effects;
    expect([effects.meta, effects.ai, effects.mail, effects.analytics, effects.network]).toEqual([0, 0, 0, 0, 0]);

    if (viewport.width > 782) await expect(page.locator('#adminmenu')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

    // Permiso retirado durante la demostración: se cierra, se olvida y vuelve la tienda intacta.
    state.practiceStatus = 403;
    await expect(p.dialog).toHaveCount(0, { timeout: 15000 });
    await expect(banner(page)).toHaveCount(0);
    await expect(real).toBeVisible();
    expect(await page.evaluate(() => Object.keys(sessionStorage).filter((k) => k.startsWith('bsc-chat-demo:')))).toEqual([]);

    expect(JSON.stringify(state.threads)).toBe(sentinel);
    expect(state.storeWrites).toEqual([]);
    expect(state.external).toEqual([]);
    expect(problems.get(page)).toEqual([]);
  });
}
