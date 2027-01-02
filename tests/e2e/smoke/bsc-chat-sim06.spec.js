const { test, expect } = require('@playwright/test');
const { setup, startSidecar, serve, open, enter, problems, ME } = require('./bsc-chat-sim-fixture.cjs');

// SIM06 en navegador: traspaso con dos pestañas, red interrumpida y resultado incierto visible.
// App compilada en memoria y SimulationController real en un proceso PHP; toda la red externa se aborta y se cuenta.
// `ChannelEvents.jsx` (eco y hechos del canal en pantalla) queda fuera: depende del PR que lo toca (#444).
setup();
let sim;
test.beforeEach(() => { sim = startSidecar(true); });
test.afterEach(() => sim.stop());

const READ = /\/bsc-chat\/v1\/simulation\/runs\/[a-z0-9_]{36}\/read/;
const COMMANDS = /\/bsc-chat\/v1\/simulation\/runs\/[a-z0-9_]{36}\/commands/;

async function practice(page) {
  const button = page.getByRole('button', { name: 'Practicar', exact: true });
  if (!await button.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
  await button.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await expect(dialog).toBeVisible();
  return {
    dialog,
    role: (name) => dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name, exact: true }).press('Enter'),
    action: (id) => dialog.locator('[data-practice-action="' + id + '"]'),
    log: dialog.getByRole('log'),
  };
}

for (const viewport of [{ width: 390, height: 844 }, { width: 1366, height: 768 }]) {
  test('SIM06 · una sola toma y una sola salida entre dos pestañas a ' + viewport.width + ' px', async ({ page, context }) => {
    test.setTimeout(90000);
    const state = await serve(context, sim);
    await open(page, '#/conversaciones', viewport);
    await enter(page);
    const [key, value] = await page.evaluate(() => {
      const name = Object.keys(sessionStorage).find((k) => k.startsWith('bsc-chat-demo:'));
      return [name, sessionStorage.getItem(name)];
    });
    const run = JSON.parse(value).run_id;
    const server = async () => (await sim.ask({ op: 'view', actor: ME, params: { run_id: run }, query: { path: 'practice', params: 'channel=whatsapp&role=supervisor' } })).data.result;
    const count = (messages, part) => messages.filter((m) => m.text.includes(part)).length;

    const a = await practice(page);
    const input = a.dialog.getByRole('textbox', { name: 'Mensaje de prueba' });
    await input.fill('Necesito hablar con una persona.');
    await input.press('Enter');
    await expect(a.dialog.getByText('Bot en pausa · Tu mensaje queda para la asesora')).toBeVisible();
    await a.role('Asesora');
    await expect(a.action('take')).toBeVisible();

    // Pestaña duplicada: hereda la misma ejecución, como al duplicar en el navegador.
    const other = await context.newPage();
    await other.addInitScript(([name, data]) => { try { sessionStorage.setItem(name, data); } catch (error) { /* about:blank */ } }, [key, value]);
    await open(other, '#/conversaciones', viewport);
    const b = await practice(other);
    await b.role('Asesora');
    await expect(b.action('take')).toBeVisible();

    // La segunda pestaña deja de refrescar y actúa sobre una versión vieja.
    await other.route(READ, (route) => route.abort('failed'));
    await a.action('take').press('Enter');
    await expect(a.log.getByText('Asesora de prueba tomó la conversación.')).toHaveCount(1);
    await b.action('take').press('Enter');
    await expect(b.dialog.getByRole('alert')).toContainText('La práctica cambió en otra pestaña');
    await other.unroute(READ);
    await b.dialog.getByRole('button', { name: 'Actualizar' }).press('Enter');
    await expect(b.dialog.getByRole('alert')).toHaveCount(0);
    await expect(b.action('take')).toHaveCount(0);
    await expect(b.log.getByText('Asesora de prueba tomó la conversación.')).toHaveCount(1);
    expect((await server()).owner).toBe('agent');
    expect(count((await server()).messages, 'tomó la conversación')).toBe(1);

    // Red cortada al responder: se avisa, se recupera y el reintento deja una sola respuesta.
    let dropped = 0;
    await page.route(COMMANDS, (route) => (dropped++ ? route.fallback() : route.abort('failed')));
    await a.action('reply').press('Enter');
    await expect(a.dialog.getByRole('alert')).toContainText('No se pudo verificar el resultado');
    expect(count((await server()).messages, 'soy tu asesora')).toBe(0);
    await a.dialog.getByRole('button', { name: 'Actualizar' }).press('Enter');
    await expect(a.dialog.getByRole('alert')).toHaveCount(0);
    await a.action('reply').press('Enter');
    await expect(a.log.getByText('soy tu asesora', { exact: false })).toHaveCount(1);
    expect(count((await server()).messages, 'soy tu asesora')).toBe(1);
    await page.unroute(COMMANDS);

    // Resultado incierto: se ve en Supervisión y no se presenta como entregado.
    await a.role('Supervisión');
    await a.dialog.getByText('Probar errores de Meta').press('Enter');
    await a.action('meta_timeout').press('Enter');
    await expect(a.dialog.getByText('Se desconoce si llegó', { exact: false })).toBeVisible();
    await expect(a.dialog.getByText('Meta · Entrega incierta', { exact: false })).toBeVisible();
    expect((await server()).transport.status).toBe('uncertain');

    const effects = (await sim.ask({ op: 'effects', actor: ME, id: run })).data.effects;
    expect([effects.meta, effects.ai, effects.mail, effects.analytics, effects.network]).toEqual([0, 0, 0, 0, 0]);
    // La navegación de WordPress sigue disponible y nada se desborda a lo ancho.
    if (viewport.width > 782) await expect(page.locator('#adminmenu')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    expect(state.external).toEqual([]);
    expect(state.storeWrites).toEqual([]);
    expect([...problems.get(page), ...problems.get(other)]).toEqual([]);
    await other.close();
  });
}
