// Diagnóstico de la interfaz actual. Todo el tráfico de Chromium se intercepta.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../../../..');
const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-ux-supervision-'));
const generated = [];

// Las suites smoke aún no exportan sus fixtures. Usamos solo la preparación
// de cada una y no tocamos sus archivos, sus pruebas ni sus capturas.
function fixture(id, extra = '') {
  const suite = path.join(root, 'tests/e2e/smoke/bsc-chat-' + id + '.spec.js');
  const [setup, tests] = fs.readFileSync(suite, 'utf8').split('test.describe(');
  if (!tests) throw new Error('Revisar estructura de ' + suite);
  const src = setup.replace(/^test\.skip\(.*$/gm, '')
    .replaceAll('__dirname', JSON.stringify(path.dirname(suite)))
    .replace("require('@playwright/test')", 'require(' + JSON.stringify(require.resolve('@playwright/test')) + ')');
  const file = path.join(scratch, id + '.cjs');
  fs.writeFileSync(file, src + '\nmodule.exports = { APP_URL, serve' + extra + ' };');
  generated.push(file);
  return require(file);
}

async function run(browser) {
  const control = fixture('app01', ', summary');
  const assistant = fixture('app03');
  const bi = fixture('bi11', ', reportPath');
  const btn = (node, name) => node.getByRole('button', { name, exact: true });
  const posts = state => state.calls.filter(c => c.method === 'POST').map(c => c.endpoint);

  async function check(id, site, options, route, exercise) {
    const context = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 1440, height: 900 } });
    try {
      await context.route('**/*', r => r.abort());
      const state = await site.serve(context, options);
      const page = await context.newPage();
      page.setDefaultTimeout(5000);
      await page.goto(site.APP_URL + route);
      console.log(id, JSON.stringify(await exercise(page, state)));
    } catch (error) {
      console.error(id, error.message);
      process.exitCode = 1;
    } finally {
      await context.close();
    }
  }

  const summary = control.summary({ mode: 'simulation' });
  for (const ch of summary.channels) Object.assign(ch, { paused: true, state: 'paused', outbound: false });
  await check('SUP-1', control, { summary }, '#/inicio', async (p, state) => {
    // El servidor aplica la orden de reanudar pero se pierde la respuesta.
    await p.route('**/bsc-chat/v1/pause*', async r => {
      const body = r.request().postDataJSON();
      const ch = state.summary.channels.find(row => row.channel === body.channel);
      if (body.paused !== false || ch.version !== body.version) return r.fulfill({ status: 409 });
      Object.assign(ch, { paused: false, outbound: true, state: 'active', version: ch.version + 1 });
      state.etag = '"vNext"';
      await r.abort('failed');
    });
    await btn(p, 'Reanudar canal WhatsApp').click();
    const dialog = p.getByRole('dialog');
    await dialog.getByLabel('WhatsApp').check();
    const submit = btn(dialog, 'Confirmar reanudación');
    await submit.click();
    await p.waitForFunction(() => document.querySelector('[data-channel-row="whatsapp"]')?.innerText.includes('Activo'));
    return { row: await p.locator('[data-channel-row="whatsapp"]').innerText(),
      dialog: await dialog.innerText(), retry: await submit.isEnabled() };
  });

  await check('SUP-2', control, { summary: control.summary({ mode: 'simulation', can_pause: false }), pause: 403 }, '#/inicio', async (p, state) => {
    await p.locator('[data-channel-row="whatsapp"]').waitFor();
    const pause = btn(p, 'Pausar bot');
    if (!await pause.isVisible()) return { visible: false, writes: posts(state) };
    await pause.click();
    const dialog = p.getByRole('dialog');
    const submit = btn(dialog, 'Confirmar pausa');
    await submit.click();
    await dialog.getByText(/sin permiso/).waitFor();
    return { writes: posts(state), retry: await submit.isEnabled(), dialog: await dialog.innerText() };
  });

  await check('SUP-3', control, { summary: control.summary({ mode: 'simulation' }) }, '#/inicio', async (p, state) => {
    await btn(p, 'Pausar bot').click();
    await btn(p, 'Confirmar pausa').click();
    const notice = await p.locator('[data-banner="notice"]').innerText();
    return { notice, channels: state.calls.filter(c => c.endpoint === 'pause').map(c => c.body.channel) };
  });

  await check('SUP-4', assistant, { mode: 'supervised' }, '#/asistente/personalidad', async (p, state) => {
    await p.locator('[data-field="greeting"]').fill('Bienvenida a BSC, ¿cómo puedo ayudarte?');
    await p.locator('[data-save]').click();
    await p.locator('[data-publish]').click();
    await p.getByText('Versión v2 publicada.').first().waitFor();
    return { writes: posts(state), active: state.settings.find(v => v.status === 'active').version };
  });

  await check('SUP-5', assistant, { mode: 'supervised' }, '#/asistente/pruebas', async (p, state) => {
    await p.locator('[data-off]').waitFor();
    return { message: await p.locator('[data-off]').innerText(), disabled: await p.locator('[data-send]').isDisabled(),
      requests: state.calls.filter(c => c.endpoint.startsWith('playground')).length };
  });

  await check('SUP-6', bi, { status: { 'reports/campaigns': { status: 503, once: true } } }, bi.reportPath, async p => {
    const error = await p.locator('[data-error]').innerText();
    await p.locator('[data-retry]').click();
    await p.locator('[data-report="campaigns"]').waitFor();
    return { error, spend: await p.locator('[data-ad="555"] [data-cell="spend"]').innerText(),
      orders: await p.locator('[data-ad="111"] [data-cell="orders"]').innerText() };
  });

  // APP03 deja el arranque en simulación y devuelve «supervised» en /control.
  // Una discrepancia deliberada permite ensayar una transición de modo.
  await check('SUP-7', assistant, { mode: 'simulation' }, '#/asistente/pruebas', async (p, state) => {
    await p.setViewportSize({ width: 390, height: 844 });
    await p.locator('[data-text]').fill('Hola');
    await p.locator('[data-send]').click();
    await p.locator('[data-role="assistant"]').waitFor();
    return { header: await p.locator('[data-mode-value]').innerText(),
      test: await p.locator('[data-role="assistant"]').innerText(), writes: posts(state) };
  });
}

(async () => {
  const browser = await chromium.launch();
  try { await run(browser); } finally { await browser.close(); }
})().catch(e => {
  console.error(e.message);
  process.exitCode = 1;
}).finally(() => {
  for (const file of generated) fs.unlinkSync(file);
  fs.rmdirSync(scratch);
});
