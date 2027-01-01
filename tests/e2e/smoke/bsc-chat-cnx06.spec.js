const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse('2026-01-15T12:00:00Z'));

test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Requiere WordPress local para estilos.');

const NOTIFY = path.resolve(__dirname, '../../../plugins/bsc-chat/assets/js/notify.js');
const DEVICE = { workerUrl: fixture.ORIGIN + '/wp-admin/admin-ajax.php?action=bsc_chat_worker', scope: fixture.ORIGIN + '/wp-admin/admin.php?page=bsc-chat' };

// Navegador simulado: sin proveedor de push ni worker real. `notify.js` y la interfaz son los reales.
function fakeBrowser({ device, permission }) {
  const note = (entry) => window.sessionStorage.setItem('sw', (window.sessionStorage.getItem('sw') || '') + entry + ';');
  let subscription = null;
  const worker = { postMessage: (message) => note(message.type) };
  const registration = {
    scope: device.scope, active: worker,
    pushManager: {
      getSubscription: async () => subscription,
      subscribe: async () => {
        const endpoint = 'https://fcm.googleapis.com/fcm/send/sintetico';
        subscription = { endpoint, toJSON: () => ({ endpoint, keys: { p256dh: 'clave-sintetica', auth: 'secreto-sintetico' } }), unsubscribe: async () => { subscription = null; return true; } };
        return subscription;
      },
    },
  };
  const container = {
    controller: worker,
    register: async (url, options) => { note('register ' + options.scope); return registration; },
    getRegistration: async () => registration,
  };
  Object.defineProperty(Navigator.prototype, 'serviceWorker', { configurable: true, get: () => container });
  window.PushManager = function PushManager() {};
  // `permiso` simula que la persona lo cambió en el navegador entre dos cargas; la suscripción simulada no sobrevive.
  window.Notification = { permission: window.sessionStorage.getItem('permiso') || permission, requestPermission: async () => { window.Notification.permission = 'granted'; return 'granted'; } };
  window.bscChatDevice = device;
}

async function setup(context, page, permission) {
  const server = { external: [], subscriptions: 0, waiting: 1, fail: false, posts: [] };
  await context.route('**/*', route => {
    if (route.request().url().startsWith(fixture.ORIGIN + '/')) return route.fallback();
    server.external.push(route.request().url());
    return route.abort('blockedbyclient');
  });
  await fixture.serve(context);
  await context.route('**/bsc-chat/v1/control*', route => route.fulfill({ json: {
    mode: 'supervised', degraded: false, can_pause: false, channels: [], spend: null, alerts: [],
    attention: { waiting: server.waiting, oldest_seconds: server.waiting ? 900 : null, with_agent: 0 },
  } }));
  await context.route('**/bsc-chat/v1/notify**', route => {
    const request = route.request();
    if (request.method() === 'POST') {
      const endpoint = new URL(request.url()).pathname.split('/bsc-chat/v1/')[1];
      server.posts.push({ endpoint, body: JSON.parse(request.postData()) });
      if (server.fail) { server.fail = false; return route.fulfill({ status: 503, json: {} }); }
      if (endpoint === 'notify/subscriptions') server.subscriptions = 1;
      if (endpoint === 'notify/subscriptions/delete') { server.subscriptions = 0; return route.fulfill({ json: { removed: true } }); }
    }
    return route.fulfill({ json: { enabled: true, push: true, mail: true, subscriptions: server.subscriptions, max_subscriptions: 10, public_key: 'B'.repeat(87), worker_url: '' } });
  });
  await page.addInitScript(fakeBrowser, { device: DEVICE, permission });
  await page.addInitScript({ path: NOTIFY });
  return server;
}

const log = (page) => page.evaluate(() => window.sessionStorage.getItem('sw') || '');

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test(`CNX06 suscripción voluntaria y recuperación ${viewport.width}`, async ({ context, page }) => {
    const server = await setup(context, page, 'default');
    await fixture.open(page, '#/inicio', viewport, '[data-view="home"]');
    const card = page.locator('[data-device]');
    await expect(card).toHaveAttribute('data-device-state', 'off');
    expect(server.posts).toEqual([]);
    expect(await log(page)).toContain('register ' + DEVICE.scope);

    server.fail = true;
    const activate = card.getByRole('button', { name: 'Activar avisos' });
    await activate.focus();
    await page.keyboard.press('Enter');
    await expect(card.getByRole('alert')).toContainText('No se pudo cambiar los avisos.');
    await expect(card).toHaveAttribute('data-device-state', 'off');

    await activate.focus();
    await page.keyboard.press('Enter');
    await expect(card).toHaveAttribute('data-device-state', 'on');
    expect(server.posts.filter(post => post.endpoint === 'notify/subscriptions').at(-1).body)
      .toEqual({ endpoint: 'https://fcm.googleapis.com/fcm/send/sintetico', p256dh: 'clave-sintetica', auth: 'secreto-sintetico' });

    await card.getByRole('button', { name: 'Desactivar avisos' }).click();
    await expect(card).toHaveAttribute('data-device-state', 'off');
    expect(server.subscriptions).toBe(0);

    if (viewport.width === 1366) await expect(page.locator('#adminmenuwrap')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

    // La cola se vacía (alguien tomó el chat): se cierran los avisos de espera de este dispositivo.
    expect(await log(page)).not.toContain('bsc-chat:clear');
    server.waiting = 0;
    await page.reload();
    await expect.poll(() => log(page)).toContain('bsc-chat:clear');

    // Salir desde WordPress pide al worker borrar cachés, suscripción y avisos.
    await page.evaluate(() => {
      const link = document.createElement('a');
      link.href = '/wp-login.php?action=logout';
      link.textContent = 'Cerrar sesión de prueba';
      document.body.prepend(link);
      link.click();
    });
    await page.waitForURL('**/wp-login.php?action=logout');
    expect(await log(page)).toContain('bsc-chat:logout');
    expect(server.external).toEqual([]);
  });

  test(`CNX06 permiso retirado en el navegador elimina el endpoint ${viewport.width}`, async ({ context, page }) => {
    const server = await setup(context, page, 'default');
    await fixture.open(page, '#/inicio', viewport, '[data-view="home"]');
    const card = page.locator('[data-device]');
    await card.getByRole('button', { name: 'Activar avisos' }).click();
    await expect(card).toHaveAttribute('data-device-state', 'on');

    // El primer borrado falla: la tarjeta sigue informando y el extremo se conserva para reintentar.
    await page.evaluate(() => window.sessionStorage.setItem('permiso', 'denied'));
    server.fail = true;
    await page.reload();
    await expect(card).toHaveAttribute('data-device-state', 'denied');
    expect(server.subscriptions).toBe(1);

    await page.reload();
    await expect.poll(() => server.subscriptions).toBe(0);
    expect(server.posts.at(-1)).toEqual({ endpoint: 'notify/subscriptions/delete', body: { endpoint: 'https://fcm.googleapis.com/fcm/send/sintetico' } });
    await expect(card).toHaveAttribute('data-device-state', 'denied');

    // Ya borrado, otra visita no repite la petición.
    const sent = server.posts.length;
    await page.reload();
    await expect(card).toHaveAttribute('data-device-state', 'denied');
    expect(server.posts.length).toBe(sent);
    expect(server.external).toEqual([]);
  });

  test(`CNX06 sin permiso de avisos queda el aviso interno ${viewport.width}`, async ({ context, page }) => {
    const server = await setup(context, page, 'denied');
    await fixture.open(page, '#/inicio', viewport, '[data-view="home"]');
    await expect(page.locator('[data-device]')).toHaveAttribute('data-device-state', 'denied');
    await expect(page.locator('[data-queue="waiting"]')).toContainText('1 chat en espera');
    await expect(page.getByRole('button', { name: 'Activar avisos' })).toHaveCount(0);
    expect(server.posts).toEqual([]);
    expect(server.external).toEqual([]);
  });
}
