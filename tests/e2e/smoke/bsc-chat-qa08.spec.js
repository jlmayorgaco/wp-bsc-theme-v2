const { test, expect } = require('@playwright/test');
const { PNG } = require('playwright-core/lib/utilsBundle');
const fs = require('node:fs');
const path = require('node:path');
const config = require('../fixtures/chat-visual.json');
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse(config.clock));

const refs = path.resolve(__dirname, '../fixtures/bsc-chat-visual');
const capture = process.env.BSC_QA08_CAPTURE === '1';
// Las referencias son de Chromium con escala 1. Los dos tamaños se fijan por caso.
test.use({ browserName: 'chromium', isMobile: false, hasTouch: false, deviceScaleFactor: 1 });
test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Se requiere WordPress local para sus estilos y scripts.');

function difference(actual, reference) {
  const a = PNG.sync.read(actual);
  const b = PNG.sync.read(reference);
  if (a.width !== b.width || a.height !== b.height) return 1;
  let changed = 0;
  for (let i = 0; i < a.data.length; i += 4) {
    if ([0, 1, 2, 3].some(c => Math.abs(a.data[i + c] - b.data[i + c]) > config.tolerance.channel)) changed++;
  }
  return changed / (a.width * a.height);
}

async function image(page) {
  await page.evaluate(() => document.fonts.ready);
  return page.screenshot({
    animations: 'disabled',
    mask: [page.locator('.bsc-conv__row .bsc-conv__time')],
    maskColor: '#dddddd',
  });
}

async function reference(page, name, info) {
  const actual = await image(page);
  const file = path.join(refs, name + '.png');
  if (capture) {
    fs.writeFileSync(file, actual);
    return actual;
  }
  expect(fs.existsSync(file), 'Falta una referencia revisada: ' + name).toBe(true);
  const delta = difference(actual, fs.readFileSync(file));
  if (delta > config.tolerance.fraction) await info.attach(name + '-actual', { body: actual, contentType: 'image/png' });
  expect(delta, 'Diferencia visual en ' + name).toBeLessThanOrEqual(config.tolerance.fraction);
  return actual;
}

for (const viewport of config.viewports) {
  test('QA08 ' + viewport.name + ': navegación, referencias y recuperación', async ({ context, page }, info) => {
    const external = [];
    await context.route('**/*', route => {
      if (route.request().url().startsWith(fixture.ORIGIN + '/')) return route.fallback();
      external.push(route.request().url());
      return route.abort('blockedbyclient');
    });
    await page.clock.setFixedTime(new Date(config.clock));
    const state = await fixture.serve(context);
    const size = { width: viewport.width, height: viewport.height };
    await fixture.open(page, '#/conversaciones', size);
    await expect(page.locator('#wpadminbar')).toBeVisible();
    if (viewport.name === 'desktop') await expect(page.locator('#adminmenuwrap')).toBeVisible();
    await expect(page.locator('.bsc-conv__row').first()).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    const list = await reference(page, viewport.name + '-lista', info);
    // Cambios de reloj quedan enmascarados en las filas.
    await page.locator('.bsc-conv__row .bsc-conv__time').evaluateAll(nodes => nodes.forEach(n => { n.textContent = '23:59'; }));
    expect(difference(await image(page), list)).toBeLessThanOrEqual(config.tolerance.fraction);
    await fixture.open(page, '#/conversaciones', size);
    // Una modificación del ancho de lista debe superar la tolerancia.
    const widthStyle = await page.addStyleTag({ content: '.bsc-conv__list { width: 180px !important; max-width: 180px !important; flex-basis: 180px !important; }' });
    if (viewport.name === 'desktop') expect(difference(await image(page), list)).toBeGreaterThan(config.tolerance.fraction);
    await widthStyle.evaluate(node => node.remove());
    await fixture.row(page, 'Daniela Torres').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.bsc-conv__thread h2')).toHaveText('Daniela Torres');
    await expect(page.locator('.bsc-conv__thread h2')).toBeFocused();
    const editor = page.getByLabel('Respuesta al cliente');
    await expect(editor).toBeVisible();
    await expect(page.getByRole('button', { name: 'Enviar respuesta' })).toBeInViewport({ ratio: 1 });
    const headerFits = await page.locator('.bsc-conv__thread-head').evaluate(head => {
      const title = head.querySelector('h2');
      const channel = title.parentElement.querySelector('.bsc-conv__channel');
      const next = head.querySelector('[data-next-pending]');
      const overlaps = (a, b) => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;
      return title.scrollWidth <= title.clientWidth + 1 && (!next || ![title, channel].some(n => n && overlaps(n.getBoundingClientRect(), next.getBoundingClientRect())));
    });
    expect(headerFits, 'Nombre y canal deben quedar visibles sin superposición').toBe(true);
    await reference(page, viewport.name + '-hilo', info);
    const threadImage = await image(page);
    await page.locator('[data-composer]').evaluate(node => {
      const rect = node.getBoundingClientRect();
      const cover = document.createElement('div');
      cover.id = 'qa08-cover';
      Object.assign(cover.style, { position: 'fixed', left: rect.left + 'px', top: rect.top + 'px',
        width: rect.width + 'px', height: rect.height + 'px', background: '#fff', zIndex: 99999 });
      document.body.appendChild(cover);
    });
    expect(difference(await image(page), threadImage)).toBeGreaterThan(config.tolerance.fraction);
    await page.locator('#qa08-cover').evaluate(node => node.remove());
    state.status = { threads: 500 };
    await fixture.open(page, '#/conversaciones', size);
    await expect(page.getByText('No se pudieron cargar las conversaciones.')).toBeVisible();
    state.status = {};
    await page.getByRole('button', { name: 'Reintentar' }).click();
    await fixture.row(page, 'Daniela Torres').click();
    await expect(editor).toBeVisible();
    await editor.fill('Borrador de ensayo');
    state.caps = ['bsc_chat_read'];
    await page.getByRole('button', { name: 'Enviar respuesta' }).click();
    await expect(page.getByText('Tu permiso de Chat BSC fue retirado.')).toBeVisible();
    await expect(page.getByLabel('Respuesta al cliente')).toHaveCount(0);
    expect(external).toEqual([]);
    expect(fixture.problems.get(page) || []).toEqual([]);
  });
}
