const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');
const { setup, startSidecar, serve, open, enter, leave, banner, configOf, ME } = require('./bsc-chat-sim-fixture.cjs');

setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(() => sim.stop());

async function practiceFrom(page, context, viewport, quota) {
  const state = await serve(context, sim);
  if (quota) {
    // Con cupo de IA la casilla existe fuera de la pausa; así su ausencia en pausa sí prueba algo.
    const encoded = JSON.stringify({ ...configOf(state.html), practiceAI: quota }).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    state.html = state.html.replace(/data-config="([^"]*)"/, () => 'data-config="' + encoded + '"');
  }
  await open(page, '#/conversaciones', viewport);
  await enter(page);
  const button = page.getByRole('button', { name: 'Practicar', exact: true });
  if (!await button.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
  await button.click();
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await expect(dialog).toBeVisible();
  const role = (name) => dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name, exact: true }).click();
  const action = (id) => dialog.locator('[data-practice-action="' + id + '"]');
  return { state, dialog, role, action };
}

for (const viewport of [{ width: 390, height: 844 }, { width: 1366, height: 768 }]) {
  test('SIM04 · entrada y privacidad entre roles a ' + viewport.width + ' px', async ({ page, context }) => {
    test.setTimeout(60000);
    const { state, dialog, role, action } = await practiceFrom(page, context, viewport, 3);
    const advisorCalls = [];
    await page.route('**/bsc-chat/v1/practice-ai/**', async (route) => {
      advisorCalls.push(route.request().postDataJSON());
      await route.fulfill({ status: 500, json: {} });
    });
    const toggle = dialog.getByRole('checkbox', { name: 'Usar DeepSeek' });
    const pause = dialog.getByText('Bot en pausa · Tu mensaje queda para la asesora');
    const copies = (text) => dialog.getByRole('log').getByText(text, { exact: true });
    const write = async (text) => {
      await expect(pause).toBeVisible({ timeout: 10000 });
      await expect(toggle).toHaveCount(0);
      await expect(dialog.getByText(/DeepSeek/)).toHaveCount(0);
      const input = dialog.getByRole('textbox', { name: 'Mensaje de prueba' });
      await input.fill(text);
      await input.press('Enter');
      await expect(copies(text)).toHaveCount(1);
      await expect(input).toHaveValue('');
    };
    const run =await page.evaluate(() => {
      const key = Object.keys(sessionStorage).find((k) => k.startsWith('bsc-chat-demo:'));
      return JSON.parse(sessionStorage.getItem(key)).run_id;
    });
    const read = async () => (await sim.ask({ op: 'view', actor: ME, params: { run_id: run }, query: { path: 'practice', params: 'channel=whatsapp&role=customer' } })).data;
    const command = async (as, name, extra = {}) => {
      const { run: current } = await read();
      const response = await sim.ask({ op: 'command', actor: ME, params: { run_id: run }, body: {
        command: 'practice', channel: 'whatsapp', role: as, action: name, ...extra,
        event_id: randomUUID(), expected_version: current.version,
      } });
      expect(response.status).toBe(201);
    };
    const incoming = (text) => command('customer', 'message', { text });
    await role('Asesora');
    await expect(dialog.getByText(/Vista de asesora/)).toBeVisible();
    await incoming('¿Qué productos y precios tienen?');
    await expect(dialog.getByText('¿Qué productos y precios tienen?')).toBeVisible({ timeout: 10000 });
    await incoming('Necesito hablar con una persona.');
    await expect(action('take')).toBeVisible({ timeout: 10000 });
    await action('take').click();
    await action('note').click();
    await expect(dialog.locator('[data-from="note"]')).toHaveCount(1);
    await role('Clienta');
    await expect(dialog.locator('[data-from="note"]')).toHaveCount(0);
    await expect(action('take')).toHaveCount(0);
    const held = 'Sigo esperando, gracias';
    await write(held);
    await role('Asesora');
    await expect(dialog.locator('[data-from="note"]')).toHaveCount(1);
    await expect(copies(held)).toHaveCount(1);
    await action('resume').click();
    // Casilla marcada antes de la pausa: no se envía IA ni se reactiva al reanudar, sin cambiar de rol.
    await role('Clienta');
    await toggle.check();
    await incoming('Necesito hablar con una persona.');
    const again = '¿Me ayudas con el protector?';
    await write(again);
    await command('agent', 'take');
    await command('agent', 'resume');
    await expect(toggle).toBeVisible({ timeout: 10000 });
    await expect(toggle).not.toBeChecked();
    await role('Asesora');
    await expect(copies(again)).toHaveCount(1);
    expect(advisorCalls).toEqual([]);
    await role('Supervisión');
    await expect(dialog.getByRole('region', { name: 'Historial sintético' })).toBeVisible();
    const downloadPromise = page.waitForEvent('download');
    await dialog.getByRole('button', { name: 'Exportar eventos sintéticos' }).click();
    const download = await downloadPromise;
    const stream = await download.createReadStream();
    let json = '';
    for await (const chunk of stream) json += chunk.toString();
    const events = JSON.parse(json);
    expect(events.length).toBeGreaterThan(0);
    expect(events.every((e) => Object.keys(e).sort().join(',') === 'action,ledger,role,seconds,stage,step')).toBe(true);
    expect(json).not.toContain('¿Qué productos y precios tienen?');
    expect(json).not.toContain('Nota privada de prueba');
    expect(json).not.toContain(held);
    expect(json).not.toContain(again);
    expect(state.external).toEqual([]);
    expect(state.storeWrites).toEqual([]);
  });
}

test('SIM04 · reloj, acuses y reinicio de la historia', async ({ page, context }) => {
  test.setTimeout(45000);
  const { state, dialog, role, action } = await practiceFrom(page, context, { width: 1366, height: 768 });
  await action('member').click();
  for (const id of ['add', 'quote', 'confirm', 'wa_consent', 'saved_address', 'wa_review', 'wompi']) await action(id).click();
  await role('Supervisión');
  await expect(action('wompi_approved')).toBeVisible();
  await action('wompi_approved').click();
  await action('receipts_reverse').click();
  await expect(dialog.getByText(/1 pago · 1 confirmación/)).toBeVisible();
  await dialog.getByRole('button', { name: 'Avanzar 24 horas' }).click();
  await expect(dialog.getByText(/\+24 h/)).toBeVisible();
  await expect(dialog.getByRole('region', { name: 'Historial sintético' }).locator('li')).toHaveCount(6);
  await expect(dialog.getByRole('region', { name: 'Historial sintético' })).not.toContainText('wa_consent');
  await dialog.getByRole('button', { name: 'Reanudar reloj' }).click();
  await expect(dialog.getByRole('button', { name: 'Pausar reloj' })).toBeVisible();
  await expect.poll(() => state.demoCalls.filter((c) => c.endpoint.endsWith('/advance')).length, { timeout: 12000 }).toBeGreaterThanOrEqual(2);
  await dialog.getByRole('button', { name: 'Pausar reloj' }).click();
  const advances = state.demoCalls.filter((c) => c.endpoint.endsWith('/advance')).length;
  await page.waitForTimeout(6500);
  expect(state.demoCalls.filter((c) => c.endpoint.endsWith('/advance'))).toHaveLength(advances);
  await dialog.getByRole('button', { name: 'Reiniciar historia' }).click();
  await expect(dialog.getByRole('button', { name: 'Confirmar reinicio de este canal' })).toBeVisible();
  await dialog.getByRole('button', { name: 'Confirmar reinicio de este canal' }).click();
  await expect(dialog.getByText(/Sin eventos para exportar/)).toBeVisible();
  await dialog.getByRole('button', { name: 'Cerrar práctica' }).click();
  await leave(page);
  await expect(banner(page)).toHaveCount(0);
  expect(state.demoCalls.filter((c) => c.endpoint.endsWith('/advance'))).toHaveLength(advances);
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});

test('SIM04 · sondeo en pausa al ocultar y al retirar acceso', async ({ page, context }) => {
  const { state, dialog } = await practiceFrom(page, context, { width: 1366, height: 768 });
  const reads = () => state.demoCalls.filter((c) => c.endpoint.endsWith('/read') && c.query.get('path') === 'practice').length;
  await expect(dialog.getByText(/Vista de clienta/)).toBeVisible();
  await page.evaluate(() => {
    Object.defineProperty(document, 'hidden', { configurable: true, value: true });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  const hidden = reads();
  await page.waitForTimeout(3000);
  expect(reads()).toBe(hidden);
  state.practiceStatus = 403;
  await page.evaluate(() => {
    Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await expect(dialog).toHaveCount(0);
  await expect(banner(page)).toHaveCount(0);
  await expect(page.locator('.bsc-conv__row', { hasText: 'Clienta Real Única' })).toBeVisible();
  expect(await page.evaluate(() => Object.keys(sessionStorage).some(key => key.startsWith('bsc-chat-demo:')))).toBe(false);
  const denied = reads();
  await page.waitForTimeout(3000);
  expect(reads()).toBe(denied);
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});

test('SIM04 · llega WhatsApp mientras la asesora lee Instagram', async ({ page, context }) => {
  const { state, dialog, role } = await practiceFrom(page, context, { width: 390, height: 844 });
  await dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'Instagram' }).click();
  await role('Asesora');
  await expect(dialog.getByText(/Vista de asesora/)).toBeVisible();
  const run = await page.evaluate(() => {
    const key = Object.keys(sessionStorage).find((k) => k.startsWith('bsc-chat-demo:'));
    return JSON.parse(sessionStorage.getItem(key)).run_id;
  });
  const { data } = await sim.ask({ op: 'view', actor: ME, params: { run_id: run }, query: { path: 'practice', params: 'channel=whatsapp&role=customer' } });
  const response = await sim.ask({ op: 'command', actor: ME, params: { run_id: run }, body: {
    command: 'practice', channel: 'whatsapp', role: 'customer', action: 'message',
    text: 'Quiero un protector solar.', event_id: randomUUID(), expected_version: data.run.version,
  } });
  expect(response.status).toBe(201);
  const whatsapp = dialog.getByRole('button', { name: /WhatsApp · [1-9]\d* mensajes/ });
  await expect(whatsapp).toBeVisible({ timeout: 10000 });
  await expect(dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'Instagram' })).toHaveAttribute('aria-pressed', 'true');
  await whatsapp.click();
  await expect(dialog.getByText('Quiero un protector solar.')).toBeVisible();
  await expect(dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'WhatsApp' })).toHaveAttribute('aria-pressed', 'true');
  expect(state.storeWrites).toEqual([]);
  expect(state.external).toEqual([]);
});
