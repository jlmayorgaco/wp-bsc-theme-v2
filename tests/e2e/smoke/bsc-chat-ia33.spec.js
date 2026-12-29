const { test, expect } = require('@playwright/test');
const { wpRoot, MINE, SOFIA, serve, open, problems } = require('../fixtures/bsc-chat-visual')();
const fs = require('node:fs');
const path = require('node:path');

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'WordPress local no disponible.');

test('captura sintética sin vista autorizada y revisión sin enlaces', async ({ context, page }) => {
  const state = await serve(context);
  const messages = state.messages[MINE];
  messages.push({
    id: 'synthetic-photo', thread_id: MINE, sequence: messages.length + 1,
    author: 'customer', kind: 'photo', body: '', delivery: 'received', at: new Date().toISOString()
  });
  messages.push({
    id: 'synthetic-review', thread_id: MINE, sequence: messages.length + 1,
    author: 'system', kind: 'event',
    body: 'Adjunto de foto: comprobante pendiente de revisión del pedido [media:image:unclear:12345678-1234-1234-1234-123456789abc]',
    delivery: 'delivered', at: new Date().toISOString()
  });
  await open(page, '#/conversaciones/' + MINE);
  await expect(page.getByText('Imagen no disponible.')).toBeVisible();
  await expect(page.getByText(/comprobante pendiente de revisión del pedido/)).toBeVisible();
  await expect(page.locator('body')).not.toContainText('12345678-1234-1234-1234-123456789abc');
  await expect(page.getByRole('button', { name: /descargar|ampliar captura/i })).toHaveCount(0);
  await open(page, '#/conversaciones/' + SOFIA);
  await expect(page.getByText(/comprobante pendiente de revisión del pedido/)).toHaveCount(0);
  expect(problems.get(page) || []).toEqual([]);
});
