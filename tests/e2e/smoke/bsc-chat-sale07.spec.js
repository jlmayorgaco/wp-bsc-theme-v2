const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const shots = process.env.BSC_SALE07_SHOTS || '';

// Todo es ensayo: ningún dato es real. El servidor es un doble en memoria que aplica la idempotencia,
// las versiones y el precio vigente como lo hace el contrato (docs/chat-bsc/openapi.yaml).
const A = '11111111-1111-4111-8111-111111111111';
const B = '22222222-2222-4222-8222-222222222222';
const BASE = 'https://example.invalid/wp-json/bsc-chat/v1/';
const NOW = Date.parse('2026-12-19T15:00:00Z');
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

const thread = (over = {}) => ({ id: A, channel: 'whatsapp', state: 'human', version: 7, owner_id: 5, display_name: 'Clienta de prueba', verified: true, destination: '+57 300 123 4567', ...over });
const threadB = () => thread({ id: B, channel: 'instagram', version: 3, destination: '@clienta_prueba', display_name: 'Otra clienta de prueba' });

const catalog = () => [
  { product_id: 101, label: 'Sérum de prueba', variation_id: 1011, variant_key: '30 ml', unit_cents: 3500000, available: true, url: 'https://example.invalid/p/101' },
  { product_id: 101, label: 'Sérum de prueba', variation_id: 1012, variant_key: '50 ml', unit_cents: 5000000, available: true, url: 'https://example.invalid/p/101' },
  { product_id: 202, label: 'Crema de prueba', unit_cents: 2490000, available: true, url: 'https://example.invalid/p/202' },
  { product_id: 303, label: 'Agotado de prueba', unit_cents: 1000000, available: false, url: 'https://example.invalid/p/303' },
  { product_id: 404, label: '<img src=x onerror="window.__xss=1">Peligro', unit_cents: 1200000, available: true, url: 'https://example.invalid/p/404' }
];
const offer = (state, product, variation) => state.catalog.find(item => item.product_id === product && (item.variation_id || null) === (variation || null));
const product = item => ({ product_id: item.product_id, label: item.label, unit_cents: item.unit_cents, available: item.available, url: item.url, ...(item.variation_id ? { variation_id: item.variation_id, variant_key: item.variant_key } : {}) });

function cartOf(state, id, version, rows) {
  const lines = rows.map(([productId, variation, quantity]) => {
    const item = offer(state, productId, variation);
    return { product: product(item), quantity, total_cents: item.unit_cents * quantity };
  });
  return { id: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', thread_id: id, version, status: 'quoted', lines, subtotal_cents: lines.reduce((sum, line) => sum + line.total_cents, 0), currency: 'COP', delivery_cost: 'checkout' };
}

function newState(over = {}) {
  const state = { catalog: catalog(), threads: { [A]: thread(), [B]: threadB() }, carts: {}, orders: [], calls: [], keys: new Map(), fail: {}, effects: { puts: 0, links: 0, shares: 0 }, links: new Map(), delay: 0, revoked: false, expires: '2026-12-19T15:30:00Z', ...over };
  return state;
}
const writes = state => state.calls.filter(call => call.method !== 'GET');
const to = (state, method, endpoint) => state.calls.filter(call => call.method === method && call.endpoint === endpoint);

// Respuesta del servidor doble. Devuelve [estado, cuerpo, efecto]. El efecto solo ocurre una vez por clave.
function handle(state, call) {
  const match = call.endpoint.match(/^threads\/([^/]+)\/(cart|cart\/link|cart\/share|orders)$/);
  if (call.endpoint === 'products') {
    const term = (call.query.get('query') || '').toLowerCase();
    return [200, { items: state.catalog.filter(item => (item.label + ' ' + (item.variant_key || '')).toLowerCase().includes(term)).map(product) }];
  }
  if (!match) return [404, {}];
  const [, id, kind] = match;
  const server = state.threads[id];
  if (state.revoked) return [403, { code: 'bsc_chat_forbidden', message: 'Acceso denegado.', data: { status: 403 } }];
  if (!server) return [404, {}];
  if (kind === 'orders') return [200, { items: state.orders }];
  if (kind === 'cart' && call.method === 'GET') return state.carts[id] ? [200, state.carts[id]] : [404, { code: 'bsc_chat_not_found', message: 'Recurso no encontrado.', data: { status: 404 } }];
  const replay = state.keys.get(call.key);
  if (replay) return replay.post === call.post ? [replay.status, replay.json] : [409, { code: 'bsc_chat_conflict', message: 'La solicitud entra en conflicto.', data: { status: 409 } }];
  const body = JSON.parse(call.post);
  const done = (status, json, effect) => { if (effect) effect(); if (status < 300) state.keys.set(call.key, { post: call.post, status, json }); return [status, json]; };
  const conflict = [409, { code: 'bsc_chat_conflict', message: 'La solicitud entra en conflicto.', data: { status: 409, current_version: server.version } }];
  if (body.version !== server.version) return conflict;
  const cart = state.carts[id];
  if (kind === 'cart') {
    if (body.cart_version !== (cart ? cart.version : 0)) return conflict;
    if (body.lines.some(line => Object.keys(line).some(key => !['product_id', 'variation_id', 'variant_key', 'quantity'].includes(key)))) return [400, {}];
    const rows = [];
    for (const line of body.lines) {
      const item = offer(state, line.product_id, line.variation_id);
      if (!item || !item.available) return [422, { code: 'bsc_chat_offer_unavailable', message: 'No disponible.', data: { status: 422 } }];
      rows.push([line.product_id, line.variation_id || null, line.quantity]);
    }
    return done(200, cartOf(state, id, (cart ? cart.version : 0) + 1, rows), () => { state.effects.puts += 1; state.carts[id] = cartOf(state, id, (cart ? cart.version : 0) + 1, rows); });
  }
  if (!cart || body.cart_version !== cart.version) return conflict;
  if (cart.lines.some(line => offer(state, line.product.product_id, line.product.variation_id).unit_cents !== line.product.unit_cents)) return conflict;
  if (kind === 'cart/link') {
    const link = { link_id: 'aaaaaaaa-aaaa-4aaa-8aaa-' + String(state.links.size + 1).padStart(12, '0'), cart_version: cart.version, expires_at: state.expires, display_host: 'tienda.example.invalid' };
    return done(201, link, () => { state.effects.links += 1; state.links.set(link.link_id, link); });
  }
  if (!state.links.has(body.link_id)) return conflict;
  return done(202, { id: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', thread_id: id, sequence: 9, author: 'agent', kind: 'link', body: 'Enlace de compra', delivery: 'pending', at: '2026-12-19T15:00:01Z' }, () => { state.effects.shares += 1; });
}

async function mount(page, state, options = {}) {
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (!url.pathname.includes('/bsc-chat/v1/')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const call = { endpoint, method: req.method(), query: url.searchParams, post: req.postData(), key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] };
    state.calls.push(call);
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const failure = state.fail[call.method + ' ' + endpoint.replace(/^threads\/[^/]+\//, '')];
    if (failure && !failure.spent) {
      failure.spent = true;
      if (failure.lost) { handle(state, call); return route.abort('failed'); }
      return route.fulfill({ status: failure.status, json: { code: 'bsc_chat_' + (failure.code || 'unavailable'), message: 'Error de ensayo.', data: { status: failure.status } } });
    }
    const [status, json] = handle(state, call);
    return route.fulfill({ status, json });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1"><div class="bsc-chat"><button type="button" data-before>Antes</button><aside class="bsc-chat__detail" aria-label="Detalle"><div data-cart></div></aside><button type="button" data-after>Después</button></div>');
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/cart.css') });
  for (const file of ['api.js', 'cart.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
  await page.evaluate(({ current, caps, now }) => {
    window.__now = now;
    window.__said = [];
    window.__events = [];
    ['saved', 'shared', 'conflict', 'forbidden'].forEach(name => document.addEventListener('bsc-cart:' + name, () => window.__events.push('bsc-cart:' + name)));
    const client = new window.BscChat.Client('https://example.invalid/wp-json/bsc-chat/v1', 'nonce-de-ensayo');
    window.__cart = new window.BscChat.Cart({ root: document.querySelector('[data-cart]'), client, thread: () => current, user: 5, can: name => caps.includes(name), announce: text => window.__said.push(text), now: () => window.__now });
    window.__cart.mount();
    if (current) window.__cart.show(current);
  }, { current: options.thread === undefined ? state.threads[A] : options.thread, caps: options.caps || ['sell', 'orders', 'read', 'reply'], now: NOW });
}
const show = (page, current) => page.evaluate(next => window.__cart.show(next), current);
const panel = page => page.locator('.bsc-cart');
const btn = (page, name) => panel(page).getByRole('button', { name, exact: true });
const search = async (page, term) => {
  await panel(page).getByRole('searchbox', { name: 'Buscar producto' }).fill(term);
  await btn(page, 'Buscar').click();
};
const open = (page, label) => panel(page).getByRole('button', { name: 'Ver ficha de ' + label, exact: true });
const loaded = async page => { await expect(panel(page).getByRole('heading', { name: 'Compra', level: 3 })).toBeVisible(); await expect(panel(page).getByText('Cargando compra')).toHaveCount(0); };
const seed = (state, rows = [[101, 1011, 2]], version = 3, id = A) => { state.carts[id] = cartOf(state, id, version, rows); };
const lineOf = (page, label) => panel(page).locator('[data-line]').filter({ hasText: label });

test('carga, vacío y búsqueda: el estado de carga se anuncia y la compra nueva está vacía', async ({ page }) => {
  const state = newState({ delay: 250 });
  await mount(page, state);
  await expect(panel(page).getByText('Cargando compra')).toBeVisible();
  await expect(panel(page)).toHaveAttribute('aria-busy', 'true');
  await loaded(page);
  await expect(panel(page)).not.toHaveAttribute('aria-busy', 'true');
  await expect(panel(page).getByText('Aún no hay productos en esta compra.')).toBeVisible();
  await expect(panel(page).getByRole('searchbox', { name: 'Buscar producto' })).toBeEnabled();
  expect(writes(state)).toHaveLength(0);
  await search(page, 'zzz');
  await expect(panel(page).getByText('Sin resultados para «zzz».')).toBeVisible();
});

test('la edición queda bloqueada hasta que la asesora toma el hilo, y se libera al tomarlo', async ({ page }) => {
  const state = newState();
  seed(state);
  state.threads[A].state = 'waiting';
  await mount(page, state, { thread: thread({ state: 'waiting', owner_id: undefined }) });
  await loaded(page);
  await expect(panel(page).getByText('Toma el chat para editar la compra y preparar el enlace.')).toBeVisible();
  await expect(panel(page).getByRole('searchbox', { name: 'Buscar producto' })).toBeDisabled();
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(lineOf(page, 'Sérum de prueba')).toBeVisible();
  await expect(panel(page).getByRole('button', { name: /^Quitar/ })).toHaveCount(0);
  await show(page, thread({ state: 'human', owner_id: 99 }));
  await expect(panel(page).getByText('Este chat lo atiende otra persona.')).toBeVisible();
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  expect(writes(state)).toHaveLength(0);
  await show(page, thread());
  await expect(panel(page).getByRole('searchbox', { name: 'Buscar producto' })).toBeEnabled();
  await expect(btn(page, 'Preparar enlace')).toBeEnabled();
});

test('búsqueda, ficha, variante, cantidades, diferencia de precio y subtotal; el guardado no envía importes', async ({ page }) => {
  const state = newState();
  await mount(page, state);
  await loaded(page);
  await search(page, 'rueba');
  await expect(panel(page).getByRole('list', { name: 'Resultados' }).getByRole('listitem')).toHaveCount(3);
  await expect(panel(page).getByText('Agotado', { exact: true })).toBeVisible();
  await open(page, 'Sérum de prueba').click();
  const ficha = panel(page).getByRole('region', { name: 'Ficha: Sérum de prueba' });
  await expect(ficha).toContainText('$35.000');
  await ficha.getByRole('combobox', { name: 'Presentación' }).selectOption({ label: '50 ml · $50.000' });
  await expect(ficha).toContainText('Diferencia frente a 30 ml: +$15.000');
  await ficha.getByRole('spinbutton', { name: 'Cantidad' }).fill('2');
  await ficha.getByRole('button', { name: 'Agregar a la compra' }).click();
  await expect(lineOf(page, 'Sérum de prueba')).toContainText('50 ml');
  await expect(lineOf(page, 'Sérum de prueba')).toContainText('$100.000');
  await search(page, 'crema');
  await open(page, 'Crema de prueba').click();
  await panel(page).getByRole('button', { name: 'Agregar a la compra' }).click();
  await expect(panel(page).locator('[data-line]')).toHaveCount(2);
  await expect(panel(page).getByText('Subtotal estimado, sin guardar')).toBeVisible();
  await expect(panel(page).locator('[data-subtotal]')).toContainText('$124.900');
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
  await expect(panel(page).locator('[data-subtotal]')).toContainText('$124.900');
  await expect(panel(page).getByText('Envío: se calcula en el pago.')).toBeVisible();
  const put = to(state, 'PUT', 'threads/' + A + '/cart');
  expect(put).toHaveLength(1);
  const body = JSON.parse(put[0].post);
  expect(Object.keys(body).sort()).toEqual(['cart_version', 'lines', 'version']);
  expect(body).toMatchObject({ version: 7, cart_version: 0 });
  expect(body.lines).toEqual([{ product_id: 101, variation_id: 1012, quantity: 2 }, { product_id: 202, quantity: 1 }]);
  expect(put[0].key).toMatch(UUID);
  expect(put[0].nonce).toBe('nonce-de-ensayo');
  expect(state.effects.puts).toBe(1);
});

test('las consultas no alteran nada: buscar, abrir fichas, recargar y cambiar de hilo solo hacen GET', async ({ page }) => {
  const state = newState();
  seed(state);
  state.orders = [{ number: 'BSC-1001', state: 'processing', payment: 'paid', total_cents: 8000000, shipping: 'Guía generada' }];
  await mount(page, state);
  await loaded(page);
  await search(page, 'sérum');
  await open(page, 'Sérum de prueba').click();
  await show(page, threadB());
  await show(page, thread());
  await page.evaluate(() => window.__cart.refresh());
  await expect(lineOf(page, 'Sérum de prueba')).toBeVisible();
  expect(writes(state)).toHaveLength(0);
  expect(state.effects).toEqual({ puts: 0, links: 0, shares: 0 });
  expect(state.calls.every(call => call.method === 'GET')).toBe(true);
});

test('preparar y enviar son acciones separadas, con canal, destino enmascarado y caducidad', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  const link = panel(page).getByRole('region', { name: 'Enlace de compra' });
  await expect(link).toContainText('WhatsApp');
  await expect(link).toContainText('Sin enlace preparado');
  await expect(link).toContainText('Preparar no envía nada a la clienta.');
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await btn(page, 'Preparar enlace').click();
  await expect(link).toContainText('Enlace preparado');
  await expect(link).toContainText('tienda.example.invalid');
  await expect(link).toContainText('Vence');
  await expect(link).toContainText('4567');
  await expect(panel(page)).not.toContainText('300 123');
  await expect(panel(page)).not.toContainText('aaaaaaaa-aaaa');
  expect(to(state, 'POST', 'threads/' + A + '/cart/link')).toHaveLength(1);
  expect(to(state, 'POST', 'threads/' + A + '/cart/share')).toHaveLength(0);
  expect(JSON.parse(to(state, 'POST', 'threads/' + A + '/cart/link')[0].post)).toEqual({ version: 7, cart_version: 3 });
  await expect(btn(page, 'Enviar enlace')).toBeFocused();
  await btn(page, 'Enviar enlace').click();
  await expect(link).toContainText('Enlace en cola para WhatsApp');
  await expect(link).toContainText('Aún no hay confirmación de entrega');
  await expect(panel(page)).not.toContainText(/entregado/i);
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  const share = to(state, 'POST', 'threads/' + A + '/cart/share');
  expect(share).toHaveLength(1);
  expect(JSON.parse(share[0].post)).toEqual({ version: 7, link_id: 'aaaaaaaa-aaaa-4aaa-8aaa-000000000001', cart_version: 3 });
  expect(state.effects).toEqual({ puts: 0, links: 1, shares: 1 });
});

test('doble clic y respuesta demorada: una sola reserva de enlace y un solo aviso', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  state.delay = 300;
  await btn(page, 'Preparar enlace').dblclick();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  expect(to(state, 'POST', 'threads/' + A + '/cart/link')).toHaveLength(1);
  await btn(page, 'Enviar enlace').dblclick();
  await expect(panel(page).getByText('Enlace en cola para WhatsApp')).toBeVisible();
  expect(to(state, 'POST', 'threads/' + A + '/cart/share')).toHaveLength(1);
  expect(state.effects).toEqual({ puts: 0, links: 1, shares: 1 });
});

test('respuesta perdida: el reintento reutiliza la misma clave y no duplica el aviso', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  state.fail['POST cart/share'] = { lost: true };
  await btn(page, 'Enviar enlace').click();
  await expect(panel(page).getByRole('alert')).toContainText('No se confirmó el envío');
  await expect(panel(page).getByRole('alert')).toContainText('misma clave');
  expect(state.effects.shares).toBe(1);
  await btn(page, 'Reintentar envío').click();
  await expect(panel(page).getByText('Enlace en cola para WhatsApp')).toBeVisible();
  const share = to(state, 'POST', 'threads/' + A + '/cart/share');
  expect(share).toHaveLength(2);
  expect(share[0].key).toMatch(UUID);
  expect(share[1].key).toBe(share[0].key);
  expect(share[1].post).toBe(share[0].post);
  expect(state.effects.shares).toBe(1);
});

test('el guardado perdido también se reintenta con su clave y no crea una segunda versión', async ({ page }) => {
  const state = newState();
  await mount(page, state);
  await loaded(page);
  await search(page, 'crema');
  await open(page, 'Crema de prueba').click();
  await panel(page).getByRole('button', { name: 'Agregar a la compra' }).click();
  state.fail['PUT cart'] = { lost: true };
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByRole('alert')).toContainText('No se pudo guardar');
  await expect(lineOf(page, 'Crema de prueba')).toBeVisible();
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
  const put = to(state, 'PUT', 'threads/' + A + '/cart');
  expect(put).toHaveLength(2);
  expect(put[1].key).toBe(put[0].key);
  expect(state.effects.puts).toBe(1);
  expect(state.carts[A].version).toBe(1);
});

test('conflicto de versión: conserva lo escrito, avisa y el nuevo intento usa otra clave y la versión vigente', async ({ page }) => {
  const state = newState();
  await mount(page, state);
  await loaded(page);
  await search(page, 'crema');
  await open(page, 'Crema de prueba').click();
  await panel(page).getByRole('button', { name: 'Agregar a la compra' }).click();
  state.threads[A].version = 8;
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByRole('alert')).toContainText('cambió mientras trabajabas');
  await expect(lineOf(page, 'Crema de prueba')).toBeVisible();
  await expect(panel(page).getByText('Cambios sin guardar')).toBeVisible();
  expect(state.effects.puts).toBe(0);
  await show(page, thread({ version: 8 }));
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
  const put = to(state, 'PUT', 'threads/' + A + '/cart');
  expect(put).toHaveLength(2);
  expect(put[1].key).not.toBe(put[0].key);
  expect(JSON.parse(put[1].post)).toMatchObject({ version: 8, cart_version: 0 });
  expect(state.effects.puts).toBe(1);
});

test('un cambio de precio bloquea el envío hasta aceptarlo y obliga a preparar un enlace nuevo', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  offer(state, 101, 1011).unit_cents = 3900000;
  await btn(page, 'Enviar enlace').click();
  await expect(panel(page).getByRole('alert')).toContainText('La compra cambió (precio, disponibilidad o caducidad). Recotiza antes de enviar.');
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Sin enlace preparado');
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  expect(state.effects.shares).toBe(0);
  await btn(page, 'Recotizar').click();
  const changes = panel(page).getByRole('region', { name: 'Cambios de precio' });
  await expect(changes).toContainText('Sérum de prueba');
  await expect(changes).toContainText('Antes $35.000');
  await expect(changes).toContainText('ahora $39.000');
  await expect(changes).toContainText('+$4.000');
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await btn(page, 'Aceptar el nuevo precio').click();
  await expect(btn(page, 'Preparar enlace')).toBeEnabled();
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  await btn(page, 'Enviar enlace').click();
  await expect(panel(page).getByText('Enlace en cola para WhatsApp')).toBeVisible();
  expect(state.effects).toEqual({ puts: 1, links: 2, shares: 1 });
  expect(JSON.parse(to(state, 'POST', 'threads/' + A + '/cart/share')[1].post).cart_version).toBe(4);
});

test('un 403 en el hilo solo bloquea ese hilo y no descarta los borradores de los otros', async ({ page }) => {
  const state = newState();
  seed(state);
  seed(state, [[202, null, 1]], 2, B);
  await mount(page, state);
  await loaded(page);
  await panel(page).getByRole('button', { name: 'Una más de Sérum de prueba 30 ml' }).click();
  await show(page, threadB());
  await expect(lineOf(page, 'Crema de prueba')).toBeVisible();
  await panel(page).getByRole('button', { name: 'Una más de Crema de prueba' }).click();
  await show(page, thread());
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  state.fail['POST cart/share'] = { status: 403, code: 'forbidden' };
  await btn(page, 'Enviar enlace').click();
  await expect(panel(page).getByRole('alert')).toContainText('Ya no puedes actuar en este chat (cambió la dueña o el estado).');
  await expect(panel(page).getByRole('alert')).not.toContainText('permiso para vender');
  await expect(panel(page).getByRole('searchbox')).toBeDisabled();
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  expect(await page.evaluate(() => window.__events)).toContain('bsc-cart:forbidden');
  const before = state.calls.length;
  await show(page, thread());
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  expect(state.calls.length).toBe(before);
  // El otro hilo conserva su borrador y sigue operando.
  await show(page, threadB());
  await expect(panel(page).getByRole('alert')).toHaveCount(0);
  await expect(lineOf(page, 'Crema de prueba')).toContainText('$49.800');
  await expect(panel(page).getByRole('searchbox')).toBeEnabled();
  // Al releer el hilo con otra versión, el hilo vuelve a evaluarse.
  await show(page, thread({ version: 8 }));
  await expect(panel(page).getByRole('alert')).toHaveCount(0);
  await expect(panel(page).getByRole('searchbox')).toBeEnabled();
  expect(state.effects.shares).toBe(0);
});

test('un 403 al leer la compra bloquea ese hilo con el mismo aviso', async ({ page }) => {
  const state = newState({ revoked: true });
  await mount(page, state);
  await expect(panel(page).getByRole('alert')).toContainText('Ya no puedes actuar en este chat');
  await expect(panel(page).getByRole('searchbox')).toHaveCount(0);
});

test('un 409 al preparar o enviar descarta el enlace, bloquea y ofrece Recotizar con las líneas y la versión vigentes', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  state.fail['POST cart/link'] = { status: 409, code: 'conflict' };
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByRole('alert')).toContainText('La compra cambió (precio, disponibilidad o caducidad). Recotiza antes de enviar.');
  await expect(btn(page, 'Preparar enlace')).toBeDisabled();
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await btn(page, 'Recotizar').click();
  await expect(btn(page, 'Preparar enlace')).toBeEnabled();
  const put = to(state, 'PUT', 'threads/' + A + '/cart');
  expect(put).toHaveLength(1);
  expect(JSON.parse(put[0].post)).toEqual({ version: 7, cart_version: 3, lines: [{ product_id: 101, variation_id: 1011, quantity: 2 }] });
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  state.fail['POST cart/share'] = { status: 409, code: 'conflict' };
  await btn(page, 'Enviar enlace').click();
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Sin enlace preparado');
  await expect(btn(page, 'Recotizar')).toBeVisible();
  expect(state.effects.shares).toBe(0);
});

test('la respuesta de preparar se aplica al hilo que la pidió aunque se abra otro', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  state.delay = 400;
  await btn(page, 'Preparar enlace').click();
  await show(page, threadB());
  await page.waitForTimeout(800);
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Instagram');
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Sin enlace preparado');
  await expect(panel(page).getByText('El enlace está listo para enviarse.')).toHaveCount(0);
  expect(await page.evaluate(() => window.__said)).not.toContain('El enlace está listo para enviarse.');
  await show(page, thread());
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Enlace preparado');
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('WhatsApp');
  expect(JSON.parse(to(state, 'POST', 'threads/' + A + '/cart/link')[0].post).version).toBe(7);
});

test('una caducidad no válida no deja preparar el enlace', async ({ page }) => {
  const state = newState({ expires: 'no-es-fecha' });
  seed(state);
  await mount(page, state);
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByRole('alert')).toContainText('No se pudo preparar el enlace');
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Sin enlace preparado');
});

test('sin capacidad de venta el panel no consulta ni muestra nada', async ({ page }) => {
  const state = newState();
  await mount(page, state, { caps: ['read'] });
  await expect(panel(page).getByText('Sin acceso a la compra de este chat.')).toBeVisible();
  await expect(panel(page).getByRole('searchbox')).toHaveCount(0);
  expect(state.calls).toHaveLength(0);
});

test('un enlace caducado bloquea el envío y permite preparar otro', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Vence')).toBeVisible();
  await expect(btn(page, 'Enviar enlace')).toBeEnabled();
  await page.evaluate(() => { window.__now = Date.parse('2026-12-19T15:31:00Z'); window.__cart.tick(); });
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Caducó');
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await expect(btn(page, 'Preparar enlace')).toBeEnabled();
  await btn(page, 'Enviar enlace').click({ force: true });
  expect(to(state, 'POST', 'threads/' + A + '/cart/share')).toHaveLength(0);
  state.expires = '2026-12-19T16:30:00Z';
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Enlace preparado');
  await expect(btn(page, 'Enviar enlace')).toBeEnabled();
});

test('un cambio de canal o de dueña invalida el enlace preparado para ese hilo', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state);
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(btn(page, 'Enviar enlace')).toBeEnabled();
  await show(page, thread({ owner_id: 99 }));
  await expect(btn(page, 'Enviar enlace')).toBeDisabled();
  await show(page, thread({ channel: 'instagram', destination: '@clienta_prueba' }));
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Sin enlace preparado');
  await expect(panel(page).getByText('El canal cambió: prepara el enlace otra vez.')).toBeVisible();
  expect(to(state, 'POST', 'threads/' + A + '/cart/share')).toHaveLength(0);
});

test('un pago en revisión no se presenta como despacho y una guía no confirma la entrega', async ({ page }) => {
  const state = newState();
  seed(state);
  state.orders = [
    { number: 'BSC-1001', state: 'processing', payment: 'review', total_cents: 8000000, shipping: 'Guía 123 generada' },
    { number: 'BSC-1002', state: 'processing', payment: 'paid', total_cents: 5000000, shipping: 'Guía generada' },
    { number: 'BSC-1003', state: 'on-hold', payment: 'pending', total_cents: 5000000, shipping: 'Despachado' },
    { number: 'BSC-1004', state: 'Despachado hoy', payment: 'review', total_cents: 100, shipping: 'x' },
    { number: 'BSC-1005', state: 'Entregado', payment: 'paid', total_cents: 100, shipping: 'Guía' }
  ];
  await mount(page, state);
  await loaded(page);
  const orders = panel(page).getByRole('region', { name: 'Pedidos' });
  const review = orders.locator('[data-order="BSC-1001"]');
  await expect(review).toContainText('Pago en revisión');
  await expect(review).toContainText('No se despacha mientras el pago siga en revisión.');
  await expect(review).not.toContainText('Guía 123');
  await expect(review).not.toContainText('En proceso');
  await expect(orders.locator('[data-order="BSC-1004"]')).not.toContainText('Despachado');
  await expect(orders.locator('[data-order="BSC-1004"]')).toContainText('Pago en revisión');
  await expect(orders.locator('[data-order="BSC-1005"]')).toContainText('Pedido en proceso');
  await expect(orders.locator('[data-order="BSC-1005"]')).not.toContainText('Entregado');
  const paid = orders.locator('[data-order="BSC-1002"]');
  await expect(paid).toContainText('Pago acreditado');
  await expect(paid).toContainText('Guía generada');
  await expect(paid).toContainText('Una guía no confirma la entrega.');
  const pending = orders.locator('[data-order="BSC-1003"]');
  await expect(pending).toContainText('Pago pendiente');
  await expect(pending).not.toContainText('Despachado');
  await expect(orders).not.toContainText(/entregado/i);
});

test('los pedidos piden identidad verificada y no se consultan sin ella', async ({ page }) => {
  const state = newState();
  seed(state);
  await mount(page, state, { thread: thread({ verified: false }) });
  await loaded(page);
  await expect(panel(page).getByRole('region', { name: 'Pedidos' })).toContainText('Se muestran cuando la identidad de la clienta está verificada.');
  expect(state.calls.some(call => call.endpoint.endsWith('/orders'))).toBe(false);
});

test('error recuperable al cargar: reintentar conserva el panel y sesión caducada o permiso retirado se distinguen', async ({ page }) => {
  const state = newState();
  state.fail['GET cart'] = { status: 503 };
  await mount(page, state);
  await expect(panel(page).getByRole('alert')).toContainText('No se pudo cargar la compra.');
  await btn(page, 'Reintentar').click();
  await expect(panel(page).getByText('Aún no hay productos en esta compra.')).toBeVisible();
  await expect(panel(page).getByRole('alert')).toHaveCount(0);
  // Sesión caducada: nada se descarta.
  state.fail['PUT cart'] = { status: 401, code: 'unauthenticated' };
  await search(page, 'crema');
  await open(page, 'Crema de prueba').click();
  await panel(page).getByRole('button', { name: 'Agregar a la compra' }).click();
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByRole('alert')).toContainText('Tu sesión caducó');
  await expect(lineOf(page, 'Crema de prueba')).toBeVisible();
  await btn(page, 'Guardar cambios').click();
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
});

test('los datos del servidor se pintan como texto, nunca como HTML', async ({ page }) => {
  const state = newState();
  await mount(page, state);
  await loaded(page);
  await search(page, 'peligro');
  await expect(panel(page).getByRole('list', { name: 'Resultados' })).toContainText('<img src=x onerror="window.__xss=1">Peligro');
  await panel(page).getByRole('button', { name: /^Ver ficha de / }).click();
  await panel(page).getByRole('button', { name: 'Agregar a la compra' }).click();
  await expect(panel(page).locator('[data-line]')).toContainText('<img src=x');
  expect(await panel(page).locator('img, script, b, svg').count()).toBe(0);
  expect(await page.evaluate(() => window.__xss)).toBeUndefined();
  expect(await page.locator('.bsc-cart [style]').count()).toBe(0);
});

test('dos artículos y edición: el foco vuelve a su sitio tras cambiar, quitar y guardar', async ({ page }) => {
  const state = newState();
  seed(state, [[101, 1011, 1], [202, null, 1]]);
  await mount(page, state);
  await loaded(page);
  await expect(panel(page).locator('[data-line]')).toHaveCount(2);
  await expect(panel(page).locator('[data-subtotal]')).toContainText('$59.900');
  const more = panel(page).getByRole('button', { name: 'Una más de Crema de prueba' });
  await more.focus();
  await page.keyboard.press('Enter');
  await expect(more).toBeFocused();
  await expect(lineOf(page, 'Crema de prueba')).toContainText('$49.800');
  await expect(panel(page).locator('[data-subtotal]')).toContainText('$84.800');
  const qty = panel(page).getByRole('spinbutton', { name: 'Cantidad de Sérum de prueba 30 ml' });
  await qty.fill('3');
  await qty.press('Tab');
  await expect(lineOf(page, 'Sérum de prueba')).toContainText('$105.000');
  await panel(page).getByRole('button', { name: 'Quitar Sérum de prueba 30 ml' }).focus();
  await page.keyboard.press('Enter');
  await expect(panel(page).locator('[data-line]')).toHaveCount(1);
  await expect(panel(page).getByRole('button', { name: 'Quitar Crema de prueba' })).toBeFocused();
  await panel(page).getByRole('button', { name: 'Quitar Crema de prueba' }).press('Enter');
  await expect(panel(page).getByRole('searchbox', { name: 'Buscar producto' })).toBeFocused();
  await expect(panel(page).getByText('Aún no hay productos en esta compra.')).toBeVisible();
  await expect(btn(page, 'Guardar cambios')).toBeDisabled();
  await expect(panel(page).getByText('Agrega al menos un producto para guardar.')).toBeVisible();
});

test('al cambiar de canal cada hilo conserva su borrador y el foco regresa al control en que estaba', async ({ page }) => {
  const state = newState();
  seed(state, [[101, 1011, 1], [202, null, 1]]);
  await mount(page, state);
  await loaded(page);
  await panel(page).getByRole('button', { name: 'Una más de Crema de prueba' }).click();
  await panel(page).getByRole('button', { name: 'Una más de Crema de prueba' }).focus();
  await show(page, threadB());
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('Instagram');
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('@c•••');
  await expect(panel(page)).not.toContainText('clienta_prueba');
  await expect(panel(page)).not.toContainText('Sérum de prueba');
  await expect(panel(page).getByText('Aún no hay productos en esta compra.')).toBeVisible();
  await show(page, thread());
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('WhatsApp');
  await expect(lineOf(page, 'Crema de prueba')).toContainText('$49.800');
  await expect(panel(page).getByText('Cambios sin guardar')).toBeVisible();
  await page.evaluate(() => window.__cart.focus());
  await expect(panel(page).getByRole('button', { name: 'Una más de Crema de prueba' })).toBeFocused();
  // Una respuesta tardía del otro hilo no pinta sobre este.
  state.delay = 200;
  await show(page, threadB());
  await page.evaluate(() => { window.__cart.refresh(); });
  await show(page, thread());
  await page.waitForTimeout(450);
  await expect(panel(page).getByRole('region', { name: 'Enlace de compra' })).toContainText('WhatsApp');
  await expect(lineOf(page, 'Crema de prueba')).toBeVisible();
});

test('teclado: se busca, se elige la ficha, se agrega, se guarda y se prepara sin ratón', async ({ page }) => {
  const state = newState();
  await mount(page, state);
  await loaded(page);
  await page.locator('[data-before]').focus();
  await page.keyboard.press('Tab');
  await expect(panel(page).getByRole('searchbox', { name: 'Buscar producto' })).toBeFocused();
  await page.keyboard.type('crema');
  await page.keyboard.press('Enter');
  await expect(open(page, 'Crema de prueba')).toBeVisible();
  await page.keyboard.press('Tab');
  await expect(btn(page, 'Buscar')).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(open(page, 'Crema de prueba')).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(panel(page).getByRole('region', { name: 'Ficha: Crema de prueba' })).toBeVisible();
  await expect(panel(page).getByRole('spinbutton', { name: 'Cantidad', exact: true })).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(panel(page).getByRole('button', { name: 'Agregar a la compra' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(panel(page).getByRole('button', { name: 'Una más de Crema de prueba' })).toBeVisible();
  await btn(page, 'Guardar cambios').focus();
  await page.keyboard.press('Enter');
  await expect(panel(page).getByText('Compra guardada.')).toBeVisible();
  await expect(btn(page, 'Preparar enlace')).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(btn(page, 'Enviar enlace')).toBeFocused();
  expect(state.effects).toEqual({ puts: 1, links: 1, shares: 0 });
  const said = await page.evaluate(() => window.__said);
  expect(said).toContain('Compra guardada.');
});

for (const width of [320, 390, 768]) {
  test('sin desbordamiento ni objetivos pequeños a ' + width + ' px, con capturas', async ({ page }, info) => {
    const state = newState();
    seed(state, [[101, 1011, 2], [202, null, 1]]);
    state.orders = [{ number: 'BSC-1001', state: 'processing', payment: 'review', total_cents: 8000000, shipping: 'Guía generada' }];
    await mount(page, state, { viewport: { width, height: 900 } });
    await loaded(page);
    await search(page, 'sérum');
    await open(page, 'Sérum de prueba').click();
    const check = async label => {
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, label + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-cart button, .bsc-cart input, .bsc-cart select')).filter(node => { const r = node.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(node => node.tagName + ' ' + (node.getAttribute('aria-label') || node.textContent.trim().slice(0, 20))));
      expect(small, 'objetivos pequeños ' + label + ' ' + width).toEqual([]);
      const wide = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-cart *')).filter(node => node.getBoundingClientRect().right > document.documentElement.clientWidth + 0.5).length);
      expect(wide, 'elementos fuera de pantalla ' + label + ' ' + width).toBe(0);
    };
    await check('ficha');
    await btn(page, 'Preparar enlace').click();
    await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
    await check('enlace preparado');
    if (shots && info.project.name === 'desktop' && width === 390) fs.writeFileSync(path.join(shots, 'SALE07-compra-390.png'), await page.screenshot({ fullPage: true }));
  });
}

test('capturas de escritorio: compra con enlace preparado y compra bloqueada por precio', async ({ page }, info) => {
  test.skip(!shots || info.project.name !== 'desktop', 'Solo con BSC_SALE07_SHOTS y en escritorio.');
  const state = newState();
  seed(state, [[101, 1012, 2], [202, null, 1]]);
  state.orders = [{ number: 'BSC-1001', state: 'processing', payment: 'review', total_cents: 8000000, shipping: 'Guía generada' }];
  await mount(page, state, { viewport: { width: 1366, height: 1000 } });
  await loaded(page);
  await btn(page, 'Preparar enlace').click();
  await expect(panel(page).getByText('Enlace preparado')).toBeVisible();
  fs.writeFileSync(path.join(shots, 'SALE07-compra-1366.png'), await page.screenshot({ fullPage: true }));
  offer(state, 202, null).unit_cents = 2790000;
  await btn(page, 'Enviar enlace').click();
  await btn(page, 'Recotizar').click();
  await expect(panel(page).getByRole('region', { name: 'Cambios de precio' })).toBeVisible();
  fs.writeFileSync(path.join(shots, 'SALE07-precio-1366.png'), await page.screenshot({ fullPage: true }));
  await page.setViewportSize({ width: 390, height: 900 });
  fs.writeFileSync(path.join(shots, 'SALE07-precio-390.png'), await page.screenshot({ fullPage: true }));
});
