const { test, expect } = require('@playwright/test');
const { setup, serve, open, sid, ME } = require('./bsc-chat-sim-fixture.cjs');

setup();
const unusedDemo = { stopped: () => false, ask: () => { throw new Error('Demo inesperada'); } };

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test('UX13 · pedido verificado y borrador a ' + viewport.width + ' px', async ({ page, context }) => {
    const state = await serve(context, unusedDemo);
    const thread = { ...state.threads[1], state: 'human', owner_id: ME, verified: true, display_name: 'Clienta Verificada' };
    state.threads[1] = thread;
    let denied = false;
    let reads = 0;
    await page.route('**/bsc-chat/v1/threads?**', async (route) => {
      const query = new URL(route.request().url()).searchParams.get('query');
      if (!query) return route.fallback();
      return route.fulfill({ json: { items: [thread] } });
    });
    await page.route('**/bsc-chat/v1/threads/*/search-order?**', async (route) => {
      ++reads;
      if (denied) return route.fulfill({ status: 403, json: {} });
      const number = new URL(route.request().url()).searchParams.get('query');
      return route.fulfill({ json: { thread_id: thread.id, items: number === '123' ? [
        { number, state: 'processing', payment: 'paid', shipping: 'pending', total_cents: 1000000 },
      ] : [] } });
    });
    await open(page, '#/conversaciones/' + sid(2), viewport);
    const draft = page.getByLabel('Respuesta al cliente');
    await expect(draft).toBeVisible();
    await draft.fill('Borrador conservado');
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).focus();
    await page.keyboard.press('Control+k');
    const dialog = page.getByRole('dialog', { name: 'Buscar en Chat BSC' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Pedidos', exact: true }).click();
    await dialog.getByLabel('Buscar clienta verificada').fill('Verificada');
    await dialog.getByRole('button', { name: 'Clienta Verificada' }).click();
    await dialog.getByLabel('Número exacto de pedido').fill('123');
    await dialog.getByRole('button', { name: 'Abrir pedido 123' }).click();
    await expect(dialog.getByRole('heading', { name: 'Pedido 123' })).toBeFocused();
    expect(reads).toBeGreaterThanOrEqual(2);
    await dialog.getByRole('button', { name: 'Volver al borrador' }).click();
    await expect(draft).toHaveValue('Borrador conservado');
    await page.keyboard.press('Control+k');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await page.getByRole('button', { name: 'Buscar en Chat BSC' }).click();
    await dialog.getByRole('button', { name: 'Pedidos', exact: true }).click();
    await dialog.getByLabel('Buscar clienta verificada').fill('Verificada');
    await dialog.getByRole('button', { name: 'Clienta Verificada' }).click();
    denied = true;
    await dialog.getByLabel('Número exacto de pedido').fill('123');
    await expect(dialog.getByText('Acceso retirado o recurso no disponible.')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Clienta Verificada' })).toHaveCount(0);
    await expect(dialog.getByRole('button', { name: 'Abrir pedido 123' })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: 'Más secciones de Chat BSC' })).toBeFocused();
    expect(state.external).toEqual([]);
    expect(state.storeWrites.every((call) => /^threads\/[a-z0-9-]+\/read$/.test(call.endpoint))).toBe(true);
  });
}

test('UX13 · permisos y respuesta antigua descartada', async ({ page, context }) => {
  const state = await serve(context, unusedDemo, { caps: ['bsc_chat_read'] });
  let release;
  let held = false;
  const wait = new Promise((resolve) => { release = resolve; });
  await page.route('**/bsc-chat/v1/threads?**', async (route) => {
    const query = new URL(route.request().url()).searchParams.get('query');
    if (!query) return route.fallback();
    if (query === 'Anterior') {
      held = true; await wait;
      try { await route.fulfill({ json: { items: [{ id: sid(1), display_name: 'Resultado anterior' }] } }); } catch (_) {}
      return;
    }
    return route.fulfill({ json: { items: [{ id: sid(2), display_name: 'Resultado actual' }] } });
  });
  await open(page);
  await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
  await page.getByRole('button', { name: 'Buscar en Chat BSC' }).click();
  const dialog = page.getByRole('dialog', { name: 'Buscar en Chat BSC' });
  await expect(dialog.getByRole('button', { name: 'Pedidos' })).toHaveCount(0);
  await expect(dialog.getByRole('button', { name: 'Productos' })).toHaveCount(0);
  await dialog.getByRole('button', { name: 'Clientas' }).click();
  const input = dialog.getByLabel('Texto de búsqueda');
  await input.fill('Anterior');
  await expect.poll(() => held).toBe(true);
  await input.fill('Actual');
  await expect(dialog.getByRole('button', { name: 'Resultado actual' })).toBeVisible();
  release();
  await expect(dialog.getByRole('button', { name: 'Resultado anterior' })).toHaveCount(0);
  await page.keyboard.press('Escape');
  expect(state.external).toEqual([]);
});
