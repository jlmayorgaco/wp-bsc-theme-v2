const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse('2026-01-15T12:00:00Z'));

test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Requiere WordPress local para estilos.');

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test(`OPS09 salud ${viewport.width}`, async ({ context, page }) => {
    const external = [];
    await context.route('**/*', route => {
      if (route.request().url().startsWith(fixture.ORIGIN + '/')) return route.fallback();
      external.push(route.request().url());
      return route.abort('blockedbyclient');
    });
    await fixture.serve(context);
    let status = 500;
    await context.route('**/bsc-chat/v1/control*', route => route.fulfill({
      status, contentType: 'application/json', body: JSON.stringify(status === 200 ? {
        mode: 'supervised', degraded: false, can_pause: false,
        channels: [{ channel: 'whatsapp', state: 'paused', paused: true, queue_lag_seconds: 301,
          retries: 2, uncertain_jobs: 1, max_elapsed_s: 60, last_execution: '2026-01-15 12:00:00', checked_at: '2026-01-15T12:00:00Z' }],
        attention: { waiting: 0, oldest_seconds: null, with_agent: 0 }, spend: null,
        alerts: [{ code: 'failed_jobs', severity: 'warning', channel: 'whatsapp', target: 'inbox' }],
      } : {}),
    }));
    await fixture.open(page, '#/inicio', viewport, '[data-view="home"]');
    await expect(page.getByRole('button', { name: 'Reintentar' })).toBeVisible();
    status = 200;
    await page.getByRole('button', { name: 'Reintentar' }).click();
    const details = page.getByText('Salud de WhatsApp');
    await expect(async () => {
      if (await page.getByRole('button', { name: 'Reintentar' }).isVisible()) {
        await page.getByRole('button', { name: 'Reintentar' }).click();
      }
      await expect(details).toBeVisible({ timeout: 1500 });
    }).toPass({ timeout: 10000 });
    await details.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByText('Casos inciertos')).toBeVisible();
    if (viewport.width === 1366) await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    status = 403;
    await page.reload();
    await expect(page.getByText('Salud de WhatsApp')).toHaveCount(0);
    await expect(page.locator('[data-view="home"]')).toBeVisible();
    await expect(page.getByText('Tu permiso de Chat BSC fue retirado.')).toBeVisible();
    expect(external).toEqual([]);
  });
}
