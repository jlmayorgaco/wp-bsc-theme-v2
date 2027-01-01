// CNX02: editar, probar, duplicar, pausar y recuperarse de errores, en escritorio y teléfono. Datos sintéticos.
const { test, expect, available, VIEWPORTS, TEXT, uid, campaign, serve, open, nativeNavigation, overflow, detail, writes } = require('./bsc-chat-lote12.harness');

test.skip(!available, 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

const seed = () => [campaign(1, 'Campaña en borrador', 'draft'), campaign(2, 'Campaña lista', 'ready', { version: 2 }), campaign(3, 'Campaña programada', 'scheduled', { version: 3 })];

for (const viewport of VIEWPORTS) {
  test.describe('Ciclo de campaña a ' + viewport.width + ' px', () => {
    test('la vista previa descuenta exclusiones y control, explica el bloqueo y la prueba va al depósito local', async ({ context, page }) => {
      const state = await serve(context, seed(), { blocked: 'template_not_approved' });
      const problems = await open(page, '#/campanas', viewport, '[data-list]');
      await nativeNavigation(page, viewport);
      await detail(page, 2);
      state.status['GET campaigns/' + uid(2) + '/preview'] = 503;
      await page.locator('[data-preview-load]').click();
      await expect(page.locator('[data-preview-error]')).toContainText('Puedes reintentar');
      await page.locator('[data-preview-load]').click();
      await expect(page.locator('[data-preview-recipients]')).toHaveText('14 personas');
      await expect(page.locator('[data-preview-excluded]')).toContainText('4 en el grupo de control');
      await expect(page.locator('[data-preview-cost]')).toContainText('7.000');
      await expect(page.locator('[data-preview-blocked="template_not_approved"]')).toContainText('no está aprobada');
      await page.locator('[data-test-send]').click();
      await expect(page.locator('[data-test-result]')).toContainText('No se envió nada');
      expect(state.captured).toEqual([TEXT]);
      expect(writes(state).map((call) => call.endpoint)).toEqual(['campaigns/' + uid(2) + '/test']);
      expect(await overflow(page)).toBe(0);
      expect(state.outside).toEqual([]);
      expect(problems).toEqual([]);
    });

    test('si una compuerta impide programar, no se culpa a un cambio de otra persona', async ({ context, page }) => {
      const state = await serve(context, seed());
      const problems = await open(page, '#/campanas', viewport, '[data-list]');
      state.status['POST campaigns/' + uid(2) + '/schedule'] = 409;
      await page.locator('[data-id="' + uid(2) + '"] [data-schedule]').click();
      await page.locator('[data-confirm-go]').click();
      await expect(page.locator('[data-status]').first()).toContainText('El servidor no dejó programar');
      expect(problems).toEqual([]);
    });

    test('pausar con teclado, y duplicar sin copiar envíos', async ({ context, page }) => {
      const state = await serve(context, seed());
      const problems = await open(page, '#/campanas', viewport, '[data-list]');
      await detail(page, 3);
      await page.locator('[data-life="pause"]').focus();
      await page.keyboard.press('Enter');
      await expect(page.locator('[data-status]').first()).toContainText('19 envíos pendientes cancelados');
      await expect(page.locator('[data-status]').first()).toContainText('1 en curso quedan por conciliar');
      await detail(page, 3);
      await page.locator('[data-life="duplicate"]').click();
      await expect(page.locator('[data-status]').first()).toContainText('sin audiencia, envíos ni aprobaciones');
      await expect(page.locator('[data-id="' + uid(90) + '"]')).toContainText('Sin armar');
      expect(writes(state).map((call) => call.body)).toEqual([{ version: 3, action: 'pause' }, { version: 4, action: 'duplicate' }]);
      expect(state.outside).toEqual([]);
      expect(problems).toEqual([]);
    });

    test('editar con versión vieja se rechaza; un 503 reintenta con la misma clave', async ({ context, page }) => {
      const state = await serve(context, seed());
      const problems = await open(page, '#/campanas', viewport, '[data-list]');
      await detail(page, 1);
      await page.locator('[data-life="edit"]').click();
      await page.locator('[data-life-name]').fill('Nombre nuevo');
      state.status['PUT campaigns/' + uid(1)] = 503;
      await page.locator('[data-life-save]').click();
      await expect(page.locator('[data-life-error]')).toContainText('Puedes reintentar');
      await page.locator('[data-life-save]').click();
      await expect(page.locator('[data-status]').first()).toContainText('volvió a borrador');
      const puts = writes(state);
      expect(puts).toHaveLength(2);
      expect(puts[1].key).toBe(puts[0].key);
      await detail(page, 1);
      await expect(page.locator('[data-life="archive"]')).toBeVisible();
      state.campaigns.find((item) => item.id === uid(1)).version = 9;
      await page.locator('[data-life="archive"]').click();
      await expect(page.locator('[data-status]').first()).toContainText('El servidor no permitió la acción');
      expect(await overflow(page)).toBe(0);
      expect(state.outside).toEqual([]);
      expect(problems).toEqual([]);
    });
  });
}
