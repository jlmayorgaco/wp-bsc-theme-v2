const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse('2026-01-15T12:00:00Z'));
test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Requiere recursos locales de WordPress.');
let bundle;
test.beforeAll(async () => {
  const root = path.resolve(__dirname, '../../..');
  const { build } = require(path.join(root, 'tools/build-bsc-chat-app.cjs'));
  bundle = (await build(root))['plugins/bsc-chat/assets/app/app.js'];
});

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test('OPS13 guía de conexiones ' + viewport.width, async ({ context, page }) => {
    const external = [];
    const posts = [];
    await context.route('**/*', route => {
      if (route.request().url().startsWith(fixture.ORIGIN + '/')) return route.fallback();
      external.push(route.request().url());
      return route.abort('blockedbyclient');
    });
    await fixture.serve(context, { caps: ['bsc_chat_read', 'bsc_chat_configure', 'manage_options'] });
    await context.route('**/theme/assets/app/app.js', route => route.fulfill({ contentType: 'text/javascript', body: bundle }));
    const guide = channel => ({
      channel, environment: 'local', purpose: channel === 'deepseek' ? 'assistant' : 'support',
      can_configure: true, remote_action: channel !== 'web',
      steps: [{ id: 'identity', state: 'wrong_account', at: 1768478400, expires_at: 1768564800 },
        { id: 'permissions', state: 'missing_permission' }],
    });
    let permitted = true;
    await context.route('**/bsc-chat/v1/channel-setup*', route => {
      const channels = ['web', 'whatsapp', 'instagram'].map(channel => ({
        channel, state: 'partial', can_activate: false, steps: [],
        connection: { ...guide(channel), can_configure: permitted },
      }));
      return route.fulfill({ json: { channels, deepseek: { ...guide('deepseek'), can_configure: permitted }, degraded: false } });
    });
    await context.route('**/bsc-chat/v1/connection-check/verify*', route => {
      posts.push(route.request().postDataJSON());
      return route.fulfill({ json: guide(posts[posts.length - 1].channel) });
    });
    await context.route('**/bsc-chat/v1/providers?*', route => route.fulfill({
      json: { providers: [], encryption: { configured: false, name: 'BSC_CHAT_ENCRYPTION_KEY' }, file: { writable: true } },
    }));
    await fixture.open(page, '#/ajustes/canales', viewport, '[data-view="settings-channels"]');
    await expect(page.locator('[data-connection-guide]')).toHaveCount(4);
    if (viewport.width === 1366) await expect(page.locator('#adminmenuwrap')).toBeVisible();
    const wa = page.locator('[data-channel="whatsapp"]');
    await expect(wa.getByText('Cuenta incorrecta')).toBeVisible();
    await wa.getByRole('button', { name: 'Comprobar acceso remoto' }).click();
    await wa.getByRole('button', { name: 'Cancelar' }).click();
    expect(posts).toHaveLength(0);
    await wa.getByRole('button', { name: 'Comprobar acceso remoto' }).click();
    await wa.getByRole('button', { name: 'Autorizar comprobación remota' }).click();
    await expect.poll(() => posts.length).toBe(1);
    expect(posts[0]).toEqual({ channel: 'whatsapp', environment: 'local', purpose: 'support', confirm: true });
    await page.evaluate(() => { window.location.hash = '#/ajustes/proveedores'; });
    await expect(page.locator('[data-view="settings-providers"] [data-connection-guide]')).toBeVisible();
    permitted = false;
    await page.evaluate(() => { window.location.hash = '#/ajustes/canales'; });
    await page.reload();
    await expect(page.locator('[data-connection-guide]')).toHaveCount(4);
    await expect(page.getByRole('button', { name: 'Comprobar acceso remoto' })).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    expect(external).toEqual([]);
  });
}
