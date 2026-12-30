const { test, expect } = require('@playwright/test');
const { setup, startSidecar, serve, open, enter, configOf, ME } = require('./bsc-chat-sim-fixture.cjs');

setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(async () => { await sim.stop(); });

function allowance(html, value, storeCatalog = false) {
  const config = configOf(html);
  config.practiceCatalog = storeCatalog;
  if (value === null) delete config.practiceAI;
  else config.practiceAI = value;
  const encoded = JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  return html.replace(/data-config="([^"]*)"/, () => 'data-config="' + encoded + '"');
}

test('Practicar abre el catálogo BSC directamente sin clave y envía la pregunta sin activar DeepSeek', async ({ page, context }) => {
  const state = await serve(context, sim);
  state.html = allowance(state.html, null, true);
  const calls = [];
  await page.route('**/bsc-chat/v1/practice-ai/*/turn*', async route => {
    const body = route.request().postDataJSON();
    calls.push(body);
    const result = {
      channel: 'whatsapp', stage: 'browse', store_catalog: true, items: [], total: 0,
      actions: [{ id: 'add_proposed', label: 'Agregar al carrito', role: 'customer' }],
      messages: [{ from: 'customer', text: body.text }, { from: 'bot', text: 'Limpiador BSC por $58.900 COP' }]
    };
    await route.fulfill({ status: 201, json: { run: { version: body.expected_version + 1 }, result, event: {} } });
  });
  await open(page, '#/conversaciones', { width: 1366, height: 768 });
  await page.getByRole('button', { name: 'Practicar', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await expect(dialog.getByText(/Catálogo BSC/)).toBeVisible();
  await expect(dialog.getByRole('checkbox', { name: 'Usar DeepSeek' })).toHaveCount(0);
  await dialog.getByRole('button', { name: 'Busco un limpiador barato' }).click();
  await dialog.getByRole('textbox', { name: 'Mensaje de prueba' }).press('Enter');
  await expect(dialog.getByText('Limpiador BSC por $58.900 COP')).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'Agregar al carrito' })).toBeVisible();
  expect(calls).toEqual([expect.objectContaining({
    action: 'message', role: 'customer', channel: 'whatsapp', catalog: 'bsc',
    text: 'Busco un limpiador barato', allow_deepseek: false
  })]);
  expect(state.external).toEqual([]);
  expect(state.storeWrites).toEqual([]);
});

async function practice(page, context, quota) {
  const state = await serve(context, sim);
  state.html = allowance(state.html, quota);
  const calls = [];
  const replies = [];
  await page.route('**/bsc-chat/v1/practice-ai/*/turn*', async route => {
    const req = route.request();
    const body = req.postDataJSON();
    const id = new URL(req.url()).pathname.split('/').at(-2);
    calls.push({ body, method: req.method(), key: req.headers()['idempotency-key'] });
    const advice = replies.shift();
    if (!advice) return route.fulfill({ status: 500, json: {} });
    const result = await sim.ask({
      op: 'command', actor: ME, params: { run_id: id },
      body: { command: 'practice', role: 'customer', action: 'message',
        event_id: body.event_id, expected_version: body.expected_version, channel: body.channel, text: body.text }
    });
    if (result.status !== 201) return route.fulfill({ status: result.status, json: result.data });
    return route.fulfill({ status: 201, json: { ...result.data, advice } });
  });
  await open(page, '#/conversaciones', { width: 1366, height: 768 });
  await enter(page);
  const button = page.getByRole('button', { name: 'Practicar', exact: true });
  if (!await button.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
  await button.click();
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'Chat web' }).click();
  const input = dialog.getByRole('textbox', { name: 'Mensaje de prueba' });
  await expect(input).toBeVisible();
  async function say(text) {
    await expect(input).toBeEnabled();
    await input.fill(text);
    await input.press('Enter');
    await expect(dialog.getByRole('log').getByText(text, { exact: true })).toBeVisible();
  }
  return { state, calls, replies, dialog, say, toggle: dialog.getByRole('checkbox', { name: /Usar DeepSeek/ }) };
}

test('práctica IA sin configuración permanece local', async ({ page, context }) => {
  const { state, calls, dialog, say, toggle } = await practice(page, context, null);
  await expect(toggle).toHaveCount(0);
  await say('¿Qué productos y precios tienen?');
  await say('Busco una crema hidratante');
  await dialog.getByRole('button', { name: 'Agregar al carrito', exact: true }).click();
  await expect(dialog.getByText(/1 × Crema hidratante de/)).toBeVisible();
  expect(calls).toHaveLength(0);
  expect(state.external).toEqual([]);
  expect(state.storeWrites).toEqual([]);
  await dialog.getByRole('button', { name: 'Cerrar práctica' }).click();
});

test('la clienta puede comprar una crema desde WhatsApp con el bot local', async ({ page, context }) => {
  const { state, calls, dialog, say, toggle } = await practice(page, context, 11);
  await dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'WhatsApp' }).click();
  await expect(toggle).not.toBeChecked();
  await expect(dialog.getByText('Bot local activo · Gratis')).toBeVisible();
  const log = dialog.getByRole('log');
  const add = dialog.getByRole('button', { name: 'Agregar al carrito', exact: true });
  await say('Hola, quieor comprar una crema para acne');
  await expect(log.getByText(/Crema hidratante de .* por \$[\d.]+ COP/)).toBeVisible();
  await expect(add).toBeEnabled();
  await say('c9mprar uancrema para el acne');
  await expect(log.getByText(/La crema que te mostré/)).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(dialog.getByRole('textbox', { name: 'Mensaje de prueba' })).toBeInViewport();
  await say('Sí, agrégala');
  await expect(log.getByText(/Agregué Crema hidratante de/)).toBeVisible();
  await expect(add).toHaveCount(0);
  await expect(dialog.getByText(/1 × Crema hidratante de/)).toBeVisible();
  await say('Cotizar');
  await expect(log.getByText(/Tu cotización es de/)).toBeVisible();
  await expect(toggle).not.toBeChecked();
  expect(calls).toHaveLength(0);
  expect(state.external).toEqual([]);
  expect(state.storeWrites).toEqual([]);
});

test('práctica IA exige activación y vuelve a gratis al agotar el límite', async ({ page, context }) => {
  const { state, calls, replies, dialog, say, toggle } = await practice(page, context, 3);
  await expect(toggle).toBeVisible();
  await expect(toggle).not.toBeChecked();
  await say('¿Qué productos y precios tienen?');
  expect(calls).toHaveLength(0);
  replies.push({ source: 'unavailable', remaining: 2 });
  await toggle.check();
  await say('Precios');
  await expect(dialog.getByText('DeepSeek no respondió. Seguimos con respuestas locales.')).toBeVisible();
  await expect(toggle).not.toBeChecked();
  await page.waitForTimeout(1200);
  expect(calls).toHaveLength(1);
  replies.push({ source: 'deepseek', remaining: 1 });
  await toggle.check();
  await say('Precio del protector');
  await expect(dialog.getByText('DeepSeek interpretó la consulta. Precios del catálogo demo.')).toBeVisible();
  expect(calls).toHaveLength(2);
  replies.push({ source: 'deepseek', remaining: 0 });
  await say('¿Cuánto cuesta el protector?');
  await expect(toggle).not.toBeChecked();
  await expect(toggle).toBeDisabled();
  expect(calls).toHaveLength(3);
  await say('Ver el catálogo');
  expect(calls).toHaveLength(3);
  expect(calls.every(c => c.method === 'POST' && c.body.allow_deepseek === true && c.key)).toBe(true);
  expect(new Set(calls.map(c => c.key)).size).toBe(3);
  expect(state.external).toEqual([]);
  expect(state.storeWrites).toEqual([]);
});
