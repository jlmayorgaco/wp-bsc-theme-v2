const { test, expect } = require('@playwright/test');
const { wpRoot, MINE, SOFIA, id, serve, open, writes, problems } = require('../fixtures/bsc-chat-visual')();
const fs = require('node:fs');
const path = require('node:path');
test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'Faltan recursos locales de WordPress.');

for (const [width, height] of [[1366, 768], [390, 844]]) {
  test('IA29 · propuesta editable sin envío automático a ' + width, async ({ context, page }) => {
    const state = await serve(context);
    const list = state.messages[MINE];
    list.push({ id: id(9900), thread_id: MINE, sequence: list.length + 1, author: 'system', kind: 'event',
      body: 'Sugerencia: ¿Te ayudo a revisar el estado del pedido?', delivery: 'internal', at: '2026-01-15T15:00:00Z' });
    await open(page, '#/conversaciones/' + MINE, { width, height });
    const proposal = page.getByRole('region', { name: 'Propuesta del asistente' });
    await expect(proposal).toContainText('¿Te ayudo a revisar el estado del pedido?');
    const reply = page.getByRole('textbox', { name: 'Respuesta al cliente' });
    await reply.fill('Mi borrador');
    await expect(proposal.getByRole('button', { name: 'Usar propuesta en la respuesta' })).toBeDisabled();
    await reply.fill('');
    await proposal.getByRole('button', { name: 'Usar propuesta en la respuesta' }).focus();
    await page.keyboard.press('Enter');
    await expect(reply).toHaveValue('¿Te ayudo a revisar el estado del pedido?');
    expect(writes(state, 'messages')).toHaveLength(0);
    await reply.fill('Claro, revisemos el pedido.');
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect.poll(() => writes(state, 'messages').length).toBe(1);
    expect(writes(state, 'messages')[0].body.text).toBe('Claro, revisemos el pedido.');
    expect(problems.get(page) || []).toEqual([]);
  });
}

test('IA29 · una nueva consulta invalida la propuesta anterior', async ({ context, page }) => {
  const state = await serve(context);
  const list = state.messages[MINE];
  list.push({ id: id(9901), thread_id: MINE, sequence: list.length + 1, author: 'system', kind: 'event',
    body: 'Sugerencia: Propuesta anterior', delivery: 'internal', at: '2026-01-15T15:00:00Z' });
  list.push({ id: id(9902), thread_id: MINE, sequence: list.length + 1, author: 'customer', kind: 'text',
    body: 'Quiero hablar con alguien', delivery: 'received', at: '2026-01-15T15:01:00Z' });
  await open(page, '#/conversaciones/' + MINE, { width: 1366, height: 768 });
  await expect(page.getByText('Quiero hablar con alguien')).toBeVisible();
  await expect(page.getByRole('region', { name: 'Propuesta del asistente' })).toHaveCount(0);
  expect(writes(state, 'messages')).toHaveLength(0);
});
