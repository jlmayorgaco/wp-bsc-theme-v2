const { test, expect } = require('@playwright/test');
const { setup, startSidecar, serve, open, enter, leave, banner } = require('./bsc-chat-sim-fixture.cjs');

setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(() => sim.stop());

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test('SIM05 · compra local y recuperación a ' + viewport.width + ' px', async ({ page, context }) => {
    test.setTimeout(90000);
    const state = await serve(context, sim);
    await open(page, '#/conversaciones', viewport);
    await enter(page);
    const practice = page.getByRole('button', { name: 'Practicar', exact: true });
    if (!await practice.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await practice.click();
    const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
    await expect(dialog).toBeVisible();
    const role = (name) => dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name, exact: true }).click();
    const action = (id) => dialog.locator('[data-practice-action="' + id + '"]');
    await dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'Chat web' }).click();
    for (const id of ['guest', 'add', 'add_second', 'quote']) await action(id).click();
    await role('Supervisión');
    await action('price_change').click();
    await action('stock_error').click();
    await role('Clienta');
    for (const id of ['quote', 'confirm', 'new_address', 'wompi']) await action(id).click();
    await role('Supervisión');
    await action('payment_reject').click();
    await role('Clienta');
    await action('wompi').click();
    await role('Supervisión');
    await action('wompi_approved').click();
    await action('payment_duplicate').click();
    await action('payment_late').click();
    await expect(dialog.getByText(/1 pago · 1 confirmación/)).toBeVisible();
    await action('dispatch').click();
    await role('Clienta');
    await action('received').click();
    await role('Supervisión');
    await action('refund').click();
    await expect(dialog.getByText('1 devolución', { exact: true })).toBeVisible();
    await action('reset').count(); // El reinicio usa confirmación propia.
    await dialog.getByRole('button', { name: 'Reiniciar historia' }).click();
    await dialog.getByRole('button', { name: 'Confirmar reinicio de este canal' }).click();
    await dialog.getByRole('button', { name: 'Cerrar práctica' }).click();
    await leave(page);
    await expect(banner(page)).toHaveCount(0);
    expect(state.external).toEqual([]);
    expect(state.storeWrites).toEqual([]);
  });
}
