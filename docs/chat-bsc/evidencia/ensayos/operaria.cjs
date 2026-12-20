// Ensayo reproducible con el servidor de memoria APP06. Ejecutar desde la raíz del tema.
'use strict';
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const { chromium } = require('playwright');

// Carga solo las utilidades previas al primer grupo de pruebas de APP06.
const fixture = path.resolve('tests/e2e/smoke/bsc-chat-app06.spec.js');
const source = fs.readFileSync(fixture, 'utf8').split('test.describe(')[0].replace(/^test\.skip\(.+$/m, '');
if (!source.includes('async function serve(')) throw Error('Revisar la estructura de la fixture APP06.');
const { serve, APP_URL, MINE, LONG, SOFIA } = vm.runInNewContext(
  source + '\n({serve, APP_URL, MINE, LONG, SOFIA})',
  { require, process, __dirname: path.dirname(fixture), URL, setTimeout, clearTimeout, console },
  { filename: fixture }
);
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-operaria-'));
const button = (page, name) => page.getByRole('button', { name, exact: true });
const active = page => page.getByLabel('Respuesta al cliente');
async function go(page, id) {
  const row = page.locator('[data-id="' + id + '"]');
  await row.click();
  await page.locator('[data-id="' + id + '"][aria-current="true"]').waitFor({ state: 'attached' });
  await page.locator('[data-history] .bsc-conv__message').first().waitFor();
}
const screenshot = (page, name) => page.screenshot({ path: path.join(dir, name + '.png') });
const log = (name, data) => console.log(name, JSON.stringify(data));
const writes = (s, action) => s.calls.filter(c => c.method === 'POST' && c.endpoint.endsWith('/' + action));

// Suspender una lectura o escritura específica para que se resuelva en el orden elegido.
async function hold(page, id, action, method) {
  let release, arrive;
  const waiting = new Promise(resolve => { release = resolve; });
  const started = new Promise(resolve => { arrive = resolve; });
  let taken = false;
  await page.route('**/threads/' + id + '/' + action + '*', async route => {
    if (taken || route.request().method() !== method) return route.fallback();
    taken = true;
    arrive();
    await waiting;
    await route.fallback();
  });
  return { release, started: () => Promise.race([started, page.waitForTimeout(2500).then(() => { throw Error('No se observó la petición'); })]) };
}

async function run(browser, label, work, mobile = false) {
  const context = await browser.newContext({ viewport: mobile ? { width: 390, height: 844 } : { width: 1366, height: 768 }, isMobile: mobile, hasTouch: mobile });
  // APP06 intercepta example.invalid. Cualquier otra URL queda bloqueada.
  await context.route('**/*', r => r.abort());
  const state = await serve(context);
  state.carts[LONG] = { ...state.carts[SOFIA], id: '00000000-0000-4000-8000-000000000904', thread_id: LONG };
  const p = await context.newPage();
  const runtime = [];
  const transport = [];
  p.on('pageerror', e => runtime.push(e.message));
  p.on('console', m => {
    if (['warning', 'error'].includes(m.type())) (m.text().startsWith('Failed to load resource') ? transport : runtime).push(m.text());
  });
  p.setDefaultTimeout(3400);
  try {
    await p.goto(APP_URL + '#/conversaciones/' + MINE);
    await active(p).waitFor();
    await p.getByText('Perfecto, ya pagué', { exact: true }).last().waitFor();
    if (!mobile) await p.locator('[data-subtotal]').waitFor();
    await work(p, state);
    log(label, { title: await p.title(), overlay: await p.locator('.wp-die-message,.error-overlay,vite-error-overlay').count(), runtime, transport });
  } catch (e) {
    log(label, { error: e.message.slice(0, 550), runtime, transport });
    await screenshot(p, 'error-' + label);
    process.exitCode = 1;
  } finally { await context.close(); }
}

async function main() {
  console.log('Capturas', dir);
  const browser = await chromium.launch();
  try {

    await run(browser, 'venta', async (p, s) => {
      const bag = p.locator('.bsc-conv__detail');
      const held = await hold(p, MINE, 'cart', 'GET');
      await button(p, '← Volver al chat').click();
      await button(p, 'Bolsa').click();
      await held.started();
      const same = item => item.url().includes(MINE + '/cart');
      const settled = Promise.race([
        p.waitForResponse(same).then(() => 'recibida'),
        p.waitForEvent('requestfailed', same).then(() => 'cancelada'),
      ]);
      await go(p, LONG);
      await bag.getByText('Super Cica Toner', { exact: true }).waitFor();
      await screenshot(p, 'venta-antes');
      held.release();
      const outcome = await settled;
      await p.waitForTimeout(150);
      const mixed = await bag.getByText('Centella Light Cleansing Oil', { exact: true }).isVisible();
      log('bolsa tardía', { outcome, mixed, title: await p.locator('.bsc-conv__thread h2').innerText(), subtotal: await p.locator('[data-subtotal]').innerText() });
      await screenshot(p, 'venta-despues');
      if (mixed) {
        // Si hay regresión, comprobar el comando en memoria y marcar este ensayo como fallido.
        process.exitCode = 1;
        await button(p, 'Agregar una unidad de Centella Light Cleansing Oil').click();
        await button(p, 'Guardar cambios').click();
        await p.locator('[data-state="cart-notice"],[data-state="cart-alert"]').first().waitFor();
        log('actualización', { persisted: s.carts[LONG].lines.map(l => [l.product.product_id, l.quantity]), changes: s.calls.filter(c => c.method !== 'GET' && c.endpoint.endsWith('/cart')).map(c => [c.endpoint, c.body]) });
      }
    });

    await run(browser, 'envios', async (p, s) => {
      const holdA = await hold(p, MINE, 'messages', 'POST');
      await active(p).fill('A1');
      await button(p, 'Enviar respuesta').click();
      await holdA.started();
      await active(p).fill('A2');
      holdA.release();
      await p.locator('[data-history]').getByText('A1', { exact: true }).waitFor();
      await p.waitForFunction(() => !document.querySelector('.bsc-conv__form button').disabled);
      const visible = await active(p).inputValue();
      await go(p, LONG);
      await go(p, MINE);
      log('borrador', { visible, onReturn: await active(p).inputValue(), writes: writes(s, 'messages').length });
      const again = await hold(p, MINE, 'messages', 'POST');
      await active(p).fill('A3');
      await button(p, 'Enviar respuesta').click();
      await again.started();
      await go(p, LONG);
      await active(p).fill('B1');
      const submit = button(p, 'Enviar respuesta');
      const enabled = await submit.isEnabled();
      if (enabled) await submit.click();
      await p.waitForTimeout(160);
      log('otro hilo', { enabled, submitted: writes(s, 'messages').some(c => c.body.text === 'B1'), text: await active(p).inputValue(), feedback: await p.locator('[data-composer] [role="alert"]').count() });
      await screenshot(p, 'enviando');
      again.release();
      await p.waitForTimeout(350);
    });

    await run(browser, 'notas', async (p, s) => {
      const note = p.getByLabel('Nota privada', { exact: true });
      await active(p).fill('Para la clienta');
      await button(p, 'Nota privada').click();
      await note.fill('Solo para el equipo');
      await go(p, LONG);
      await go(p, MINE);
      const reply = await active(p).inputValue();
      await button(p, 'Nota privada').click();
      const privateDraft = await note.inputValue();
      s.lose = 'notes';
      await button(p, 'Guardar nota privada').click();
      await p.locator('[data-composer] [role=alert]').waitFor();
      const afterFailure = await note.inputValue();
      await button(p, 'Guardar nota privada').click();
      await p.waitForFunction(() => document.querySelector('[data-conv-status]').textContent === 'Nota guardada.');
      const calls = writes(s, 'notes');
      log('notas privadas', { reply, privateDraft, afterFailure, attempts: calls.length, sameKey: !!calls[0].key && calls[0].key === calls[1].key, effects: s.effects, publicPosts: writes(s, 'messages').length });
    });
    await run(browser, 'enlace', async (p, s) => {
      await button(p, 'Preparar enlace de pago').click();
      const send = button(p, 'Enviar enlace');
      s.lose = 'cart/share';
      await send.click();
      await p.locator('[data-state="link-error"]').waitFor();
      await send.click();
      const delivery = p.locator('[data-link-delivery]');
      await delivery.waitFor();
      log('entrega', { notice: await p.locator('[data-state="cart-notice"]').allTextContents(), delivery: await delivery.innerText(), effects: s.effects, attempts: writes(s, 'cart/share').length, canPrepare: await button(p, 'Preparar enlace de pago').isEnabled() });
      await screenshot(p, 'enlace');
    });
    await run(browser, 'movil', async (p) => {
      const focus = () => p.evaluate(async () => {
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        return [document.activeElement.tagName, document.activeElement.getAttribute('aria-label')];
      });
      await p.evaluate(() => {
        const notice = document.createElement('div');
        notice.className = 'notice notice-info';
        notice.innerHTML = '<p>Actualización de prueba</p>';
        notice.style.minHeight = '54px';
        document.querySelector('#bsc-chat-app').before(notice);
      });
      await active(p).fill('Uno\ndos\ntres\ncuatro');
      await p.setViewportSize({ width: 390, height: 570 });
      await p.waitForTimeout(180);
      log('móvil reducido', await p.evaluate(() => {
        const rect = selector => document.querySelector(selector).getBoundingClientRect();
        return { viewport: [innerWidth, innerHeight], sendEnd: rect('.bsc-conv__form button').bottom, history: rect('[data-history]').height, bar: rect('#wpadminbar').height, overflow: document.documentElement.scrollWidth - innerWidth, scroll: scrollY };
      }));
      await screenshot(p, 'movil');
      await p.setViewportSize({ width: 390, height: 844 });
      await button(p, 'Bolsa').click();
      await p.locator('.bsc-conv__detail h2').waitFor();
      await button(p, '← Volver al chat').click();
      await active(p).waitFor();
      log('volver de bolsa', { text: await active(p).inputValue(), focus: await focus() });
      await button(p, 'Acciones de la conversación').click();
      await button(p, 'Resolver').click();
      await p.keyboard.press('Escape');
      await active(p).waitFor();
      log('cancelar resolución', { text: await active(p).inputValue(), focus: await focus() });
      await button(p, 'Más secciones de Chat BSC').click();
      await p.getByRole('link', { name: 'Inicio', exact: true }).click();
      await p.waitForFunction(() => location.hash === '#/inicio');
      await p.goBack();
      await active(p).waitFor();
      log('volver de inicio', { text: await active(p).inputValue(), focus: await focus() });
    }, true);
  } finally { await browser.close(); }
}
main().catch(e => { console.error(e.message); process.exitCode = 1; });
