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

async function openCatalog(page, context) {
  const state = await serve(context, sim);
  state.html = allowance(state.html, null, true);
  await page.route('**/bsc-chat/v1/practice-ai/*/turn*', async route => {
    const body = route.request().postDataJSON();
    const run_id = new URL(route.request().url()).pathname.split('/').at(-2);
    const answer = await sim.ask({ op: 'practiceCatalog', actor: ME, params: { run_id }, body });
    await route.fulfill({ status: answer.status, json: answer.data });
  });
  await open(page, '#/conversaciones', { width: 1366, height: 768 });
  await page.getByRole('button', { name: 'Practicar', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  const input = dialog.getByRole('textbox', { name: 'Mensaje de prueba' });
  const step = id => dialog.locator('[data-practice-action="' + id + '"]').click();
  const say = async (text, expected) => {
    await input.fill(text);
    await input.press('Enter');
    await expect(dialog.getByRole('log').locator('[data-from="bot"]').last()).toContainText(expected);
  };
  const as = name => dialog.getByRole('button', { name: 'Continuar como ' + name }).click();
  return { state, dialog, step, say, as };
}

test('WhatsApp · conserva la oferta, revisa la transferencia y entrega la guía', async ({ page, context }) => {
  const { state, dialog, step, say } = await openCatalog(page, context);
  await say('¿Tienen catálogo?', 'bubblesskincare.com');
  await dialog.getByText('Probar fotos y voz').click();
  await step('voice_sample');
  await expect(dialog.locator('a.bsc-practice__product')).toHaveAttribute('href', 'https://example.invalid/producto/limpiador/');
  await say('¿Son originales?', 'Corea');
  await say('Sí, agrégalo', 'Agregué');
  await say('Sí', 'cotización');
  await say('Confirmo la cotización', 'primera compra');
  await say('Tengo cuenta', 'autorizas');
  await say('Sí autorizo', 'guardada');
  await say('Usar guardada', '65.900');
  await say('Confirmo el pedido', 'Bre-B');
  await say('Nequi', 'no transfieras');
  await say('Ya pagué', 'verificar');
  await dialog.getByRole('button', { name: 'Continuar como supervisión' }).click();
  await step('bank_short');
  await expect(dialog.getByRole('log')).toContainText('faltan $900');
  await expect(dialog.locator('[data-practice-action="dispatch"]')).toHaveCount(0);
  await step('bank_exact');
  await step('dispatch');
  await dialog.getByRole('button', { name: 'Continuar como clienta' }).click();
  await say('¿Me pasas la guía?', 'BSC-204');
  await say('Ya lo recibí', 'Registramos la entrega');
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});

test('WhatsApp · la asesora toma un encargo de una foto externa y devuelve el chat', async ({ page, context }) => {
  const { state, dialog, step, say, as } = await openCatalog(page, context);
  await dialog.getByText('Probar fotos y voz').click();
  await step('photo_external');
  await expect(dialog.getByRole('log')).toContainText('por encargo');
  await say('Sí', 'precio y plazo');
  await as('asesora');
  await step('take');
  await dialog.getByLabel('Valor sin envío (COP)').fill('94500');
  await step('special_reply');
  await as('clienta');
  await expect(dialog.getByRole('log')).toContainText('$94.500');
  await say('Busco un limpiador barato', '58.900');
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});

test('WhatsApp · asesoría con pago, once preguntas, revisión y entrega simulada', async ({ page, context }) => {
  const { state, dialog, step, say, as } = await openCatalog(page, context);
  await say('Tengo manchas, poros y acné', '$30.000');
  await say('Sí', 'pago');
  await expect(dialog.getByRole('log')).not.toContainText('11.');
  await as('supervisión');
  await step('consult_paid');
  await as('clienta');
  await expect(dialog.getByRole('log')).toContainText('11. Una foto de tu piel');
  await step('consult_form');
  await as('asesora');
  await step('take');
  const uploadBodies = [];
  page.on('request', req => { if (req.method() === 'POST') uploadBodies.push(req.postData() || ''); });
  await dialog.getByLabel(/PDF de ejemplo/).setInputFiles({
    name: 'local-only.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\nLOCAL_TEST_ONLY\n%%EOF')
  });
  await step('consult_pdf');
  await as('clienta');
  await expect(dialog.getByRole('log')).toContainText('entrega del PDF');
  await expect(dialog.getByRole('link', { name: 'Descargar rutina de prueba' })).toHaveAttribute('href', /^blob:/);
  expect(uploadBodies.join('')).not.toMatch(/LOCAL_TEST_ONLY|local-only\.pdf|application\/pdf/);
  await say('¿Tienen catálogo?', 'bubblesskincare.com');
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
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
