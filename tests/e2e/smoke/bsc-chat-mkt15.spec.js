// MKT15: pausar, reprogramar y reanudar sin duplicar, con la hora de Bogotá visible. Datos sintéticos.
const { test, expect, available, VIEWPORTS, campaign, serve, open, overflow, detail, writes } = require('./bsc-chat-lote12.harness');

test.skip(!available, 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

const bogotaDay = (offset) => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(Date.now() + offset * 86400000));

for (const viewport of VIEWPORTS) {
  test('reprogramar exige una fecha futura y reanudar dice quién quedó fuera (' + viewport.width + ' px)', async ({ context, page }) => {
    const state = await serve(context, [campaign(3, 'Temporada sintética', 'scheduled', { version: 3 })]);
    const problems = await open(page, '#/campanas', viewport, '[data-list]');
    await detail(page, 3);
    await page.locator('[data-life="pause"]').click();
    await detail(page, 3);
    await page.locator('[data-life="reschedule"]').click();
    await page.locator('[data-life-date]').fill(bogotaDay(-1));
    await page.locator('[data-life-save]').click();
    await expect(page.locator('[data-life-invalid]')).toContainText('pasado');
    expect(writes(state)).toHaveLength(1);
    await page.locator('[data-life-date]').fill(bogotaDay(5));
    await page.locator('[data-life-time]').fill('09:30');
    await page.locator('[data-life-save]').click();
    await expect(page.locator('[data-status]').first()).toContainText('sigue en pausa');
    expect(writes(state)[1].body).toEqual({ version: 4, action: 'reschedule', send_at: bogotaDay(5) + 'T09:30:00-05:00' });
    await detail(page, 3);
    await page.locator('[data-life="resume"]').click();
    await expect(page.locator('[data-status]').first()).toContainText('18 personas');
    await expect(page.locator('[data-status]').first()).toContainText('1 contestaron después');
    expect(writes(state)).toHaveLength(3);
    expect(await overflow(page)).toBe(0);
    expect(state.outside).toEqual([]);
    expect(problems).toEqual([]);
  });
}

test('el calendario muestra la hora local y oculta lo archivado', async ({ context, page }) => {
  // 17:00 UTC es mediodía en Bogotá, dentro del mes en curso.
  const today = bogotaDay(0) + 'T17:00:00Z';
  await serve(context, [campaign(1, 'Salida de hoy', 'paused', { send_at: today }), campaign(2, 'Ya archivada', 'archived', { send_at: today })]);
  const problems = await open(page, '#/campanas/calendario', VIEWPORTS[0], '[data-calendar-view]');
  await expect(page.getByText(/12:00.*hora de Bogotá/).first()).toBeVisible();
  await expect(page.getByText('Ya archivada')).toHaveCount(0);
  expect(problems).toEqual([]);
});
