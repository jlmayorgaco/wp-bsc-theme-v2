const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
// El servidor doble y el navegador comparten reloj: las fechas del fixture (p. ej. `window_until`) dependen de él.
const NOW = '2026-01-15T12:00:00Z';
const fixture = require('../fixtures/bsc-chat-visual')(() => Date.parse(NOW));

const ORIGIN = fixture.ORIGIN;
const ASSETS = ORIGIN + '/wp-content/themes/bsc/plugins/bsc-chat/assets/';
const source = fs.readFileSync(path.resolve(__dirname, '../../../plugins/bsc-chat/assets/js/notify-worker.js'), 'utf8');

// Ejecuta el worker real con caché, red y registro en memoria.
function loadWorker() {
  const listeners = {};
  const stores = new Map();
  const network = { calls: [], down: false, type: 'text/javascript', control: 'public, max-age=60' };
  const device = { shown: [], unsubscribed: 0 };
  const caches = {
    open: async (name) => {
      if (!stores.has(name)) stores.set(name, new Map());
      const entries = stores.get(name);
      return {
        match: async (request) => entries.get(request.url),
        put: async (request, response) => { entries.set(request.url, response); },
        keys: async () => [...entries.keys()].map((url) => ({ url })),
        delete: async (key) => entries.delete(key.url),
      };
    },
    keys: async () => [...stores.keys()],
    delete: async (name) => stores.delete(name),
  };
  const fetch = async (request) => {
    if (network.down) throw new TypeError('sin red');
    network.calls.push(request.url);
    const response = { ok: true, type: 'basic', headers: new Headers({ 'Content-Type': network.type, 'Cache-Control': network.control }) };
    response.clone = () => response;
    return response;
  };
  const self = {
    BSC_CHAT_WORKER: { assets: ASSETS, inbox: ORIGIN + '/wp-admin/admin.php?page=bsc-chat#/conversaciones' },
    location: new URL(ORIGIN + '/wp-admin/admin-ajax.php?action=bsc_chat_worker'),
    addEventListener: (type, listener) => { listeners[type] = listener; },
    skipWaiting: () => {},
    clients: { claim: async () => {} },
    registration: {
      showNotification: async (title, options) => { const notice = { title, ...options, close: () => device.shown.splice(device.shown.indexOf(notice), 1) }; device.shown.push(notice); },
      getNotifications: async () => [...device.shown],
      pushManager: { getSubscription: async () => ({ unsubscribe: async () => { device.unsubscribed += 1; return true; } }) },
    },
  };
  vm.runInNewContext(source, { self, caches, fetch, URL, Response });
  const emit = async (type, props) => {
    const waits = [];
    let response = null;
    listeners[type]({ ...props, waitUntil: (promise) => waits.push(promise), respondWith: (promise) => { response = promise; } });
    await Promise.all(waits);
    return response ? await response : null;
  };
  const get = (url, destination = 'script', mode = 'no-cors') => emit('fetch', { request: { method: 'GET', url, destination, mode } });
  const stored = () => [...stores.values()].flatMap((entries) => [...entries.keys()]);
  return { emit, get, stored, network, device };
}

test('UX14 la caché admite solo estáticos versionados del módulo', async () => {
  const worker = loadWorker();
  const script = ASSETS + 'app/app.js?ver=1';
  await worker.get(script);
  await worker.get(script);
  expect(worker.network.calls).toEqual([script]);

  const rejected = [
    [ORIGIN + '/wp-json/bsc-chat/v1/threads', ''],
    [ORIGIN + '/wp-admin/admin-ajax.php?action=bsc_chat_manifest', 'manifest'],
    [ASSETS + 'app/app.js', 'script'],
    [ORIGIN + '/wp-includes/js/dist/element.min.js?ver=1', 'script'],
    ['https://otro.invalid/wp-content/themes/bsc/plugins/bsc-chat/assets/app/app.js?ver=1', 'script'],
    [ASSETS + 'app/app.asset.php?ver=1', 'script'],
  ];
  for (const [url, destination] of rejected) expect(await worker.get(url, destination)).toBeNull();

  // Una redirección al acceso o una respuesta privada en una dirección estática no se guardan.
  worker.network.type = 'text/html; charset=UTF-8';
  await worker.get(ASSETS + 'css/app.css?ver=1', 'style');
  worker.network.type = 'text/css';
  worker.network.control = 'no-store';
  await worker.get(ASSETS + 'css/tokens.css?ver=1', 'style');
  expect(worker.stored()).toEqual([script]);

  worker.network.type = 'text/javascript';
  worker.network.control = 'public';
  await worker.get(ASSETS + 'app/app.js?ver=2');
  expect(worker.stored()).toEqual([ASSETS + 'app/app.js?ver=2']);
});

test('UX14 sin red no hay copia de la página y cerrar sesión borra lo guardado', async () => {
  const worker = loadWorker();
  const page = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
  await worker.get(page, 'document', 'navigate');
  expect(worker.stored()).toEqual([]);
  worker.network.down = true;
  const offline = await worker.get(page, 'document', 'navigate');
  expect(offline.status).toBe(503);
  expect(offline.headers.get('Cache-Control')).toBe('no-store');
  expect(await offline.text()).toContain('No se puede leer ni enviar mensajes');
  worker.network.down = false;

  await worker.get(ASSETS + 'app/app.js?ver=1');
  await worker.emit('push', { data: { json: () => ({ channel: 'web', reason: 'waiting', body: 'dato que no debe verse', tag: 'x' }) } });
  await worker.emit('push', { data: { json: () => ({ channel: 'whatsapp', reason: 'late_delivery' }) } });
  expect(worker.device.shown.map((notice) => [notice.title, notice.body])).toEqual([
    ['Chat en espera', 'Chat web: Una clienta espera respuesta.'],
    ['Envío retrasado', 'WhatsApp: Un envío superó su plazo estimado.'],
  ]);
  await worker.emit('message', { data: { type: 'bsc-chat:clear' } });
  expect(worker.device.shown.map((notice) => notice.title)).toEqual(['Envío retrasado']);

  await worker.emit('message', { data: { type: 'bsc-chat:logout' } });
  expect(worker.stored()).toEqual([]);
  expect(worker.device.shown).toEqual([]);
  expect(worker.device.unsubscribed).toBe(1);
});

for (const viewport of [{ width: 1366, height: 768 }, { width: 390, height: 844 }]) {
  test(`UX14 instalada sin red no envía y se recupera ${viewport.width}`, async ({ context, page }) => {
    test.skip(!fs.existsSync(path.join(fixture.wpRoot, 'wp-admin/css/common.min.css')), 'Requiere WordPress local para estilos.');
    const external = [];
    await context.route('**/*', route => {
      if (route.request().url().startsWith(ORIGIN + '/')) return route.fallback();
      external.push(route.request().url());
      return route.abort('blockedbyclient');
    });
    const state = await fixture.serve(context);
    // Sin esto el navegador usa la hora real, da por cerrada la ventana de 24 h y no muestra el editor.
    await page.clock.setFixedTime(new Date(NOW));
    await page.addInitScript(() => {
      const real = window.matchMedia.bind(window);
      window.matchMedia = (query) => (query === '(display-mode: standalone)' ? { matches: true, media: query, addEventListener: () => {}, removeEventListener: () => {} } : real(query));
    });
    await fixture.open(page, '#/conversaciones/' + fixture.MINE, viewport);
    const field = page.getByRole('textbox', { name: 'Respuesta al cliente' });
    const submit = page.getByRole('button', { name: 'Enviar respuesta' });
    await field.fill('Texto sin red');
    await context.setOffline(true);
    await expect(page.getByText('El envío está desactivado')).toBeVisible();
    await expect(submit).toBeDisabled();
    await field.press('Control+Enter');
    expect(fixture.writes(state, 'messages')).toHaveLength(0);
    await expect(field).toHaveValue('Texto sin red');
    if (viewport.width === 1366) await expect(page.locator('#adminmenuwrap')).toBeVisible();

    await context.setOffline(false);
    await expect(submit).toBeEnabled();
    await field.press('Control+Enter');
    await expect.poll(() => fixture.writes(state, 'messages').length).toBe(1);
    expect(external).toEqual([]);
  });
}
