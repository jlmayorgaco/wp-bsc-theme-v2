// MKT16: variables y texto se revisan antes de proponer; el bloqueo por plantilla se ve. Datos sintéticos.
const { test, expect, available, VIEWPORTS, campaign, serve, open, overflow, detail, writes } = require('./bsc-chat-lote12.harness');

test.skip(!available, 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

for (const viewport of VIEWPORTS) {
  test('un marcador sin rellenar no sale de la pantalla (' + viewport.width + ' px)', async ({ context, page }) => {
    const state = await serve(context, [campaign(1, 'Oferta sintética', 'draft')]);
    const problems = await open(page, '#/campanas', viewport, '[data-list]');
    await detail(page, 1);
    await page.locator('[data-life="edit"]').click();
    for (const text of ['Hola {{nombre}}. Responde BAJA.', 'Usa [[codigo]]. Responde BAJA.']) {
      await page.locator('[data-life-body]').fill(text);
      await page.locator('[data-life-save]').click();
      await expect(page.locator('[data-life-invalid]')).toContainText('marcadores');
    }
    await page.locator('[data-life-body]').fill('Oferta sin instrucciones para salir.');
    await page.locator('[data-life-save]').click();
    await expect(page.locator('[data-life-invalid]')).toContainText('BAJA');
    expect(writes(state)).toHaveLength(0);
    expect(await overflow(page)).toBe(0);
    expect(problems).toEqual([]);
  });

  test('un texto distinto al aprobado bloquea y se explica (' + viewport.width + ' px)', async ({ context, page }) => {
    const state = await serve(context, [campaign(2, 'Oferta lista', 'ready')], { blocked: 'template_changed' });
    const problems = await open(page, '#/campanas', viewport, '[data-list]');
    await detail(page, 2);
    await page.locator('[data-preview-load]').click();
    await expect(page.locator('[data-preview-blocked="template_changed"]')).toContainText('no coincide con la plantilla aprobada');
    expect(writes(state)).toHaveLength(0);
    expect(state.outside).toEqual([]);
    expect(problems).toEqual([]);
  });
}
