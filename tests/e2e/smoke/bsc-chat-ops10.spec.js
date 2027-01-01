const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
// Martes 13 de enero de 2026, primer turno hábil después del puente de Reyes.
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse('2026-01-13T14:10:00Z'));

test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Requiere WordPress local para estilos.');

const team = {
  settings: { auto_assign: true, max_wait_seconds: 600 },
  review: { waiting: 1, on_duty: 1, oldest_seconds: 315600, oldest_business_seconds: 2400 },
  members: [{ user_id: 11, name: 'Asesora de prueba', configured: true, available: true, on_duty: true, load: 0, timezone: 'America/Bogota', windows: ['2 09:00-18:00'] }],
};

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test(`OPS10 espera hábil y total ${viewport.width}`, async ({ context, page }) => {
    const external = [];
    await context.route('**/*', route => {
      if (route.request().url().startsWith(fixture.ORIGIN + '/')) return route.fallback();
      external.push(route.request().url());
      return route.abort('blockedbyclient');
    });
    await fixture.serve(context);
    let status = 500;
    await context.route('**/bsc-chat/v1/team*', route => route.fulfill({
      status, contentType: 'application/json', body: JSON.stringify(status === 200 ? team : {}),
    }));
    await fixture.open(page, '#/equipo/horarios', viewport, '[data-view="team"]');
    await expect(page.getByText('No se pudo cargar el equipo.')).toBeVisible();

    status = 200;
    await page.locator('[data-retry]').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-review]')).toHaveText('1 en espera · la más antigua, 87 h 40 min');
    await expect(page.locator('[data-review-business]')).toHaveText('De esa espera, en horario hábil: 40 min');

    const edit = page.getByRole('button', { name: 'Editar horario de Asesora de prueba' });
    await edit.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('[data-dialog-title]')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(edit).toBeFocused();
    if (viewport.width === 1366) await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

    status = 403;
    await page.reload();
    await expect(page.getByText('Tu permiso para gestionar el equipo fue retirado.')).toBeVisible();
    await expect(page.getByText('Asesora de prueba')).toHaveCount(0);
    expect(external).toEqual([]);
  });
}
