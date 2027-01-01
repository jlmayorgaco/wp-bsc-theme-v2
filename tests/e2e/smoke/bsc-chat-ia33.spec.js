const { test, expect } = require('@playwright/test');
const { wpRoot, MINE, SOFIA, id, serve, writes, open, problems } = require('../fixtures/bsc-chat-visual')();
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

// PNG sintético de un píxel.
const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const EVENT = '12345678-1234-4234-8234-123456789abc';
const granted = (state, thread) => state.messages[thread].push({
  id: 'synthetic-grant-' + thread, thread_id: thread, sequence: state.messages[thread].length + 1,
  author: 'system', kind: 'event', body: 'Adjunto de foto: permiso concedido [media:image:granted:' + EVENT + ':4102444800]',
  delivery: 'internal', at: new Date().toISOString()
});

test('la responsable ve la foto con propósito, la amplía, la corrige y respeta la retirada', async ({ context, page }) => {
  const state = await serve(context);
  granted(state, MINE);
  granted(state, id(5));
  const views = [];
  let answer = { state: 'ready', mime: 'image/png', data: PIXEL, expires_at: 4102444800 };
  await context.route(/\/bsc-chat\/v1\/threads\/[^/]+\/media\//, (route) => {
    views.push(new URL(route.request().url()));
    return route.fulfill({ status: 200, json: answer });
  });

  await open(page, '#/conversaciones/' + MINE);
  expect(views).toHaveLength(0);
  await page.getByRole('button', { name: 'Ver foto' }).click();
  const photo = page.getByRole('img', { name: 'Foto enviada por la clienta' });
  await expect(photo).toBeVisible();
  expect(views).toHaveLength(1);
  expect(views[0].pathname.endsWith('/threads/' + MINE + '/media/' + EVENT)).toBe(true);
  expect(views[0].searchParams.get('purpose')).toBe('atencion');
  await page.getByRole('button', { name: 'Ampliar captura' }).click();
  await expect(page.getByRole('button', { name: 'Ampliar captura' })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.getByRole('button', { name: /descargar/i })).toHaveCount(0);

  await page.getByLabel('Corregir lectura').fill('Es el de 125 ml');
  await page.getByRole('button', { name: 'Guardar corrección' }).click();
  await expect(page.getByText('Corrección guardada como nota interna. La bolsa no cambió.')).toBeVisible();
  expect(writes(state, 'notes').map((call) => call.body.text)).toEqual(['Corrección de la lectura de la foto: Es el de 125 ml']);
  expect(state.calls.filter((call) => call.method !== 'GET' && call.endpoint.endsWith('/cart'))).toHaveLength(0);

  await page.getByRole('button', { name: 'Ocultar foto' }).click();
  await expect(photo).toHaveCount(0);
  answer = { state: 'revoked' };
  await page.getByRole('button', { name: 'Ver foto' }).click();
  await expect(page.getByText('La clienta retiró el permiso: la imagen ya no se puede ver.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Ver foto' })).toBeDisabled();
  await expect(photo).toHaveCount(0);

  // Hilo de otra asesora: ni botón ni petición.
  await open(page, '#/conversaciones/' + id(5));
  await expect(page.getByText(/permiso concedido/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Ver foto' })).toHaveCount(0);
  expect(views).toHaveLength(2);
  expect(problems.get(page) || []).toEqual([]);
});
