const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM02_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  asistente: {
    'bsc-chat-assistant': { slug: 'bsc-chat-assistant', label: 'Asistente', section: 'asistente' },
    'bsc-chat-autonomy': { slug: 'bsc-chat-autonomy', label: 'Autonomía', section: 'asistente' }
  }
};

function render() {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return true; }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce'; $mode = 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/autonomy.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

const RANK = { suggest: 0, template: 1, drafted: 2 };
const MIN_SAMPLE = 20;
const MIN_RATE = 80;

function cell(level, version, accepted, edited, discarded) {
  const sample = accepted + edited + discarded;
  let blocked = null;
  if (sample < MIN_SAMPLE) blocked = 'insufficient_sample';
  else if (accepted * 100 < MIN_RATE * sample) blocked = 'rate_below_threshold';
  return { level, version, accepted, edited, discarded, sample, rate: sample ? Math.floor(accepted * 100 / sample) : null, raise_blocked: blocked };
}

function matrix() {
  const row = (intent, allowed, cells) => ({ intent, allowed, cells: allowed ? ['whatsapp', 'instagram', 'web'].map((channel, i) => ({ channel, ...cells[i] })) : [] });
  return {
    channels: ['whatsapp', 'instagram', 'web'],
    thresholds: { min_sample: MIN_SAMPLE, min_rate: MIN_RATE, window_days: 30, sample_every: 5, max_consecutive_auto: 4 },
    intents: [
      row('greeting', true, [cell('template', 2, 208, 2, 2), cell('suggest', 0, 25, 0, 0), cell('template', 1, 60, 0, 0)]),
      row('stock', true, [cell('template', 1, 170, 6, 4), cell('suggest', 0, 10, 1, 1), cell('suggest', 3, 18, 5, 2)]),
      row('explore', true, [cell('suggest', 0, 30, 0, 0), cell('suggest', 0, 30, 0, 0), cell('suggest', 0, 30, 0, 0)]),
      row('compare_sizes', true, [cell('suggest', 0, 0, 0, 0), cell('drafted', 4, 50, 0, 0), cell('suggest', 0, 22, 2, 1)]),
      ...['human', 'buy', 'price_concern', 'lower_spend', 'pause', 'decline_offer', 'other'].map(intent => row(intent, false, []))
    ],
    history: [
      { intent: 'greeting', channel: 'web', from: 'suggest', to: 'template', reason: 'manual', actor_name: 'Ana Prueba', at: '2026-12-18T15:30:00Z' },
      { intent: 'stock', channel: 'web', from: 'template', to: 'suggest', reason: 'discard_streak', actor_name: null, at: '2026-12-17T12:00:00Z' }
    ]
  };
}

const EXAMPLES = [
  { text: 'Hola, soy el asistente de BSC. ¿En qué te ayudo hoy?', outcome: 'accepted', at: '2026-12-18T14:00:00Z' },
  { text: 'Tenemos disponible el set de prueba en talla única.', outcome: 'accepted', at: '2026-12-18T13:00:00Z' },
  { text: 'Con gusto, te cuento las opciones del catálogo.', outcome: 'accepted', at: '2026-12-17T10:00:00Z' }
];

// Servidor sintético: conserva el estado entre recargas del mismo caso.
async function mount(page, state, options = {}) {
  state.matrix = state.matrix || matrix();
  state.calls = state.calls || [];
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const body = req.method() === 'POST' ? req.postDataJSON() : undefined;
    state.calls.push({ endpoint, method: req.method(), body, query: Object.fromEntries(url.searchParams), key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    if (state.fail && (!state.failOn || state.failOn === endpoint + ':' + req.method())) { const status = state.fail; if (!state.sticky) state.fail = 0; return route.fulfill({ status, json: {} }); }
    if (endpoint === 'autonomy' && req.method() === 'GET') return route.fulfill({ json: state.matrix });
    if (endpoint === 'autonomy/examples') {
      if (state.examplesFail) { const status = state.examplesFail; state.examplesFail = 0; return route.fulfill({ status, json: {} }); }
      return route.fulfill({ json: { intent: url.searchParams.get('intent'), channel: url.searchParams.get('via'), examples: state.examples === undefined ? EXAMPLES : state.examples } });
    }
    if (endpoint === 'autonomy/levels') {
      const row = state.matrix.intents.find(i => i.intent === body.intent);
      const item = row && row.cells.find(c => c.channel === body.channel);
      if (!item && !(row && !row.allowed && body.level === 'suggest')) return route.fulfill({ status: 400, json: {} });
      if (item && body.version !== item.version) return route.fulfill({ status: 409, json: {} });
      if (!item) return route.fulfill({ json: state.matrix });
      if (RANK[body.level] > RANK[item.level] && (body.confirmed !== true || item.raise_blocked)) return route.fulfill({ status: item.raise_blocked ? 409 : 400, json: {} });
      state.matrix.history.unshift({ intent: body.intent, channel: body.channel, from: item.level, to: body.level, reason: 'manual', actor_name: 'Equipo Prueba', at: '2026-12-19T16:00:00Z' });
      item.level = body.level; item.version += 1;
      return route.fulfill({ json: state.matrix });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/autonomy.css') });
  for (const file of ['api.js', 'autonomy.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const writes = state => state.calls.filter(c => c.method === 'POST');
const select = (page, intent, channel) => page.getByRole('combobox', { name: 'Nivel de ' + intent + ' en ' + channel });
const cellOf = (page, intent, channel) => page.locator('[data-cell="' + intent + ':' + channel + '"]');

test('muestra intenciones por canal con nivel, aceptación y muestra; las bloqueadas no tienen selector', async ({ page }) => {
  await mount(page, {});
  await expect(page.getByRole('heading', { name: 'Autonomía por intención y canal' })).toBeVisible();
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('template');
  await expect(select(page, 'Saludo', 'Instagram')).toHaveValue('suggest');
  await expect(select(page, 'Saludo', 'Chat web')).toHaveValue('template');
  await expect(cellOf(page, 'greeting', 'whatsapp')).toContainText('98 % · 212');
  await expect(cellOf(page, 'greeting', 'instagram')).toContainText('100 % · 25');
  await expect(cellOf(page, 'compare_sizes', 'whatsapp')).toContainText('Sin muestra');
  // Las demás intenciones nunca tienen selector y dicen quién responde.
  for (const intent of ['human', 'buy', 'price_concern', 'lower_spend', 'pause', 'decline_offer', 'other']) {
    const row = page.locator('[data-locked="' + intent + '"]');
    await expect(row).toBeVisible();
    await expect(row).toContainText('Siempre asesora');
    await expect(row.getByRole('combobox')).toHaveCount(0);
  }
  await expect(page.locator('[data-matrix]').getByRole('combobox')).toHaveCount(12);
  const never = page.locator('[data-never]');
  for (const word of ['salud', 'reclamos', 'dinero', 'sin fuente']) await expect(never).toContainText(word);
  // Reglas de IA15 visibles: muestreo y racha máxima.
  const rules = page.locator('[data-rules]');
  await expect(rules).toContainText('1 de cada 5');
  await expect(rules).toContainText('4 seguidas');
  await expect(rules).toContainText('20 desenlaces');
  await expect(rules).toContainText('80 %');
  const nav = page.getByRole('navigation', { name: 'Chat BSC' });
  await expect(nav.getByRole('link', { name: 'Asistente' })).toHaveAttribute('aria-current', 'page');
});

test('una intención sin muestra o con aceptación baja no puede subir y dice por qué', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const sample = cellOf(page, 'stock', 'instagram');
  await expect(sample).toContainText('Sin muestra suficiente: 12 de 20');
  await expect(select(page, 'Precio y stock', 'Instagram').locator('option[value="template"]')).toBeDisabled();
  await expect(select(page, 'Precio y stock', 'Instagram').locator('option[value="drafted"]')).toBeDisabled();
  const low = cellOf(page, 'stock', 'web');
  await expect(low).toContainText('Aceptación 72 % por debajo del 80 % exigido');
  await expect(select(page, 'Precio y stock', 'Chat web').locator('option[value="template"]')).toBeDisabled();
  // Una celda con muestra y tasa suficientes sí lo permite.
  await expect(select(page, 'Explorar productos', 'WhatsApp').locator('option[value="template"]')).toBeEnabled();
  // Adverso: forzar el valor desde el DOM no prepara ni envía nada.
  await select(page, 'Precio y stock', 'Instagram').evaluate(el => { el.value = 'template'; el.dispatchEvent(new Event('change', { bubbles: true })); });
  await expect(select(page, 'Precio y stock', 'Instagram')).toHaveValue('suggest');
  await expect(sample.getByRole('button', { name: /Aplicar/ })).toHaveCount(0);
  await expect(page.locator('[data-status]')).toContainText('No puede subir');
  expect(writes(state)).toHaveLength(0);
});

test('bajar a sugerencia envía el cuerpo esperado, queda en el historial y persiste', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  // Elegir no envía: hay que aplicar.
  expect(writes(state)).toHaveLength(0);
  await expect(cellOf(page, 'greeting', 'whatsapp')).toContainText('Sin aplicar');
  await cellOf(page, 'greeting', 'whatsapp').getByRole('button', { name: 'Aplicar cambio de Saludo en WhatsApp' }).click();
  await expect(page.locator('[data-status]')).toContainText('Surte efecto desde el siguiente turno');
  const [call] = writes(state);
  expect(call.endpoint).toBe('autonomy/levels');
  expect(call.body).toEqual({ intent: 'greeting', channel: 'whatsapp', level: 'suggest', version: 2, confirmed: false });
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('suggest');
  const first = page.locator('[data-history] li').first();
  await expect(first).toContainText('Saludo');
  await expect(first).toContainText('WhatsApp');
  await expect(first).toContainText('Equipo Prueba');
  await expect(first).toContainText('Sugerencia a la asesora');
  // La bajada automática figura como del sistema.
  await expect(page.locator('[data-history]')).toContainText('Sistema');
  await expect(page.locator('[data-history]')).toContainText('descartes seguidos');
  await mount(page, state);
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('suggest');
});

test('subir muestra tres ejemplos, pide confirmación y envía confirmed true', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Explorar productos', 'WhatsApp').selectOption('template');
  const apply = cellOf(page, 'explore', 'whatsapp').getByRole('button', { name: 'Aplicar cambio de Explorar productos en WhatsApp' });
  await apply.click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toContainText('Explorar productos');
  await expect(dialog).toContainText('Automático con plantilla');
  await expect(dialog.locator('[data-examples] li')).toHaveCount(3);
  await expect(dialog.locator('[data-examples] li').first()).toContainText('asistente de BSC');
  expect(state.calls.find(c => c.endpoint === 'autonomy/examples').query).toEqual({ intent: 'explore', via: 'whatsapp' });
  expect(writes(state)).toHaveLength(0);
  await expect(dialog.getByRole('button', { name: 'Confirmar y subir' })).toBeEnabled();
  await dialog.getByRole('button', { name: 'Confirmar y subir' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.locator('[data-status]')).toContainText('Surte efecto desde el siguiente turno');
  expect(writes(state).map(c => c.body)).toEqual([{ intent: 'explore', channel: 'whatsapp', level: 'template', version: 0, confirmed: true }]);
  await expect(select(page, 'Explorar productos', 'WhatsApp')).toHaveValue('template');
  await expect(page.locator('[data-history] li').first()).toContainText('Automático con plantilla');
});

test('cancelar la confirmación no envía y conserva la elección; sin ejemplos o con error no se puede confirmar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Explorar productos', 'Instagram').selectOption('drafted');
  const apply = cellOf(page, 'explore', 'instagram').getByRole('button', { name: /Aplicar/ });
  await apply.click();
  await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(writes(state)).toHaveLength(0);
  await expect(select(page, 'Explorar productos', 'Instagram')).toHaveValue('drafted');
  await expect(apply).toBeFocused();
  // Error al cargar los ejemplos: no se confirma a ciegas y se puede reintentar.
  state.examplesFail = 503;
  await apply.click();
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('alert')).toContainText('No se pudieron cargar los ejemplos');
  await expect(dialog.getByRole('button', { name: 'Confirmar y subir' })).toBeDisabled();
  await dialog.getByRole('button', { name: 'Reintentar ejemplos' }).click();
  await expect(dialog.locator('[data-examples] li')).toHaveCount(3);
  await expect(dialog.getByRole('button', { name: 'Confirmar y subir' })).toBeEnabled();
  await dialog.getByRole('button', { name: 'Cancelar' }).click();
  // Sin ejemplos disponibles tampoco se confirma.
  state.examples = [];
  await apply.click();
  await expect(page.getByRole('dialog')).toContainText('No hay ejemplos recientes');
  await expect(page.getByRole('dialog').getByRole('button', { name: 'Confirmar y subir' })).toBeDisabled();
  expect(writes(state)).toHaveLength(0);
});

test('conflicto de versión 409: se recarga, se conserva lo elegido y se puede reaplicar o descartar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  // Otra persona cambia la misma celda mientras tanto.
  const other = state.matrix.intents[0].cells[0];
  other.level = 'drafted'; other.version = 3;
  await cellOf(page, 'greeting', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  const notice = page.getByRole('alert').filter({ hasText: 'cambió' });
  await expect(notice).toContainText('Saludo');
  await expect(notice).toContainText('WhatsApp');
  await expect(notice).toContainText('Automático redactado');
  await expect(notice).toContainText('Sugerencia a la asesora');
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('suggest');
  await expect(cellOf(page, 'greeting', 'whatsapp')).toContainText('Sin aplicar');
  expect(writes(state)).toHaveLength(1);
  expect(state.calls.filter(c => c.endpoint === 'autonomy').length).toBeGreaterThanOrEqual(2);
  // Reaplicar sobre la versión vigente usa la versión nueva y otra clave de idempotencia.
  await notice.getByRole('button', { name: 'Aplicar sobre la versión actual' }).click();
  await expect(page.locator('[data-status]')).toContainText('Surte efecto desde el siguiente turno');
  const [first, second] = writes(state);
  expect(second.body.version).toBe(3);
  expect(second.key).not.toBe(first.key);
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('suggest');
  await expect(notice).toHaveCount(0);
  // Descartar: vuelve al valor del servidor sin enviar.
  await select(page, 'Saludo', 'Chat web').selectOption('suggest');
  state.matrix.intents[0].cells[2].version = 9;
  await cellOf(page, 'greeting', 'web').getByRole('button', { name: /Aplicar/ }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'cambió' })).toBeVisible();
  const count = writes(state).length;
  await page.getByRole('button', { name: 'Descartar mi cambio' }).click();
  await expect(select(page, 'Saludo', 'Chat web')).toHaveValue('template');
  expect(writes(state)).toHaveLength(count);
});

test('error del servidor al aplicar: no se pierde el cambio y reintentar reutiliza la clave', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  state.fail = 503; state.failOn = 'autonomy/levels:POST';
  await cellOf(page, 'greeting', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  const notice = page.getByRole('alert').filter({ hasText: 'No se aplicó' });
  await expect(notice).toContainText('Saludo');
  await expect(select(page, 'Saludo', 'WhatsApp')).toHaveValue('suggest');
  await expect(cellOf(page, 'greeting', 'whatsapp')).toContainText('Sin aplicar');
  await notice.getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Surte efecto desde el siguiente turno');
  const [first, second] = writes(state);
  expect(second.key).toBe(first.key);
  expect(second.body).toEqual(first.body);
  await expect(page.getByRole('alert').filter({ hasText: 'No se aplicó' })).toHaveCount(0);
  // Un 400 también conserva la elección y permite descartarla.
  await select(page, 'Saludo', 'Chat web').selectOption('suggest');
  state.fail = 400; state.failOn = 'autonomy/levels:POST';
  await cellOf(page, 'greeting', 'web').getByRole('button', { name: /Aplicar/ }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'No se aplicó' })).toBeVisible();
  await expect(select(page, 'Saludo', 'Chat web')).toHaveValue('suggest');
});

test('doble clic en Aplicar envía una sola vez', async ({ page }) => {
  const state = { };
  await mount(page, state);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  state.delay = 250;
  await cellOf(page, 'greeting', 'whatsapp').getByRole('button', { name: /Aplicar/ }).dblclick();
  await expect(page.locator('[data-status]')).toContainText('Surte efecto');
  expect(writes(state)).toHaveLength(1);
});

test('carga, vacío, error recuperable, sesión vencida y permiso retirado', async ({ page }) => {
  const slow = { delay: 400 };
  await mount(page, slow);
  await expect(page.locator('[data-status]')).toContainText('Cargando');
  await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
  const emptyMatrix = matrix(); emptyMatrix.intents = []; emptyMatrix.channels = [];
  await mount(page, { matrix: emptyMatrix });
  await expect(page.locator('[data-empty]')).toContainText('No hay intenciones');
  const broken = { fail: 503 };
  await mount(page, broken);
  await expect(page.locator('[data-status]')).toContainText('No se pudo cargar');
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
  const expired = { fail: 401 };
  await mount(page, expired);
  await expect(page.locator('[data-status]')).toContainText('Sesión vencida');
  await expect(page.getByRole('combobox', { name: /Nivel de/ })).toHaveCount(0);
  const revoked = { fail: 403 };
  await mount(page, revoked);
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.getByRole('button', { name: /Aplicar|Reintentar/ })).toHaveCount(0);
});

test('permiso retirado al escribir: un 403 de escritura no bloquea, pero si la lectura también falla se oculta todo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  state.fail = 403; state.failOn = 'autonomy/levels:POST';
  await cellOf(page, 'greeting', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'sin permiso' })).toBeVisible();
  await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
  state.fail = 403; state.failOn = 'autonomy/levels:POST';
  await page.getByRole('alert').filter({ hasText: 'sin permiso' }).getByRole('button', { name: 'Reintentar' }).click();
  await expect.poll(() => writes(state).length).toBe(2);
  await expect.poll(() => state.calls.filter(c => c.endpoint === 'autonomy' && c.method === 'GET').length).toBe(3);
  await expect(page.getByRole('alert').filter({ hasText: 'sin permiso' }).getByRole('button', { name: 'Reintentar' })).toBeEnabled();
  // Ahora la lectura también falla: el permiso se retiró de verdad.
  state.fail = 403; state.failOn = ''; state.sticky = true;
  await page.getByRole('alert').filter({ hasText: 'sin permiso' }).getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.getByRole('combobox', { name: /Nivel de/ })).toHaveCount(0);
});

test('teclado: flechas no envían, Tab llega a Aplicar, el diálogo atrapa el foco y Escape lo devuelve', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const level = select(page, 'Explorar productos', 'WhatsApp');
  await level.focus();
  await page.keyboard.press('ArrowDown');
  await expect(level).toHaveValue('template');
  expect(writes(state)).toHaveLength(0);
  // El anillo de foco mide 2 px.
  const outline = await level.evaluate(el => getComputedStyle(el).outlineWidth);
  expect(outline).toBe('2px');
  await page.keyboard.press('Tab');
  const apply = cellOf(page, 'explore', 'whatsapp').getByRole('button', { name: /Aplicar/ });
  await expect(apply).toBeFocused();
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'Confirmar y subir' })).toBeEnabled();
  // El foco da vueltas dentro del diálogo; nunca cae en la página de fondo.
  for (let i = 0; i < 8; i++) {
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => document.activeElement === document.body || !!document.activeElement.closest('dialog')), 'Tab ' + (i + 1)).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(apply).toBeFocused();
  expect(writes(state)).toHaveLength(0);
  // Orden de Tab: WhatsApp, Instagram y Chat web de la misma intención.
  await select(page, 'Saludo', 'WhatsApp').focus();
  await page.keyboard.press('Tab');
  await expect(select(page, 'Saludo', 'Instagram')).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(select(page, 'Saludo', 'Chat web')).toBeFocused();
});

test('nombres accesibles: cada selector y botón tiene nombre y no hay estilos en línea', async ({ page }) => {
  await mount(page, {});
  await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
  const unnamed = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-autonomy select, .bsc-autonomy button')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length);
  expect(unnamed).toBe(0);
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  await expect(page.getByRole('button', { name: 'Descartar cambio de Saludo en WhatsApp' })).toBeVisible();
  expect(await page.locator('[style]').count()).toBe(0);
  // El estado no depende solo del color: cada celda dice el nivel con texto.
  await expect(cellOf(page, 'greeting', 'instagram')).toContainText('Sugerencia');
});

test('datos del servidor se pintan como texto, nunca como HTML, y no hay secretos en el DOM', async ({ page }) => {
  const state = { matrix: matrix(), examples: [{ text: '<img src=x onerror="window.pwned=1">Hola', outcome: 'accepted', at: '2026-12-18T14:00:00Z' }] };
  state.matrix.history[0].actor_name = '<b id="x">Ana</b>';
  await mount(page, state);
  await expect(page.locator('[data-history]')).toContainText('<b id="x">Ana</b>');
  expect(await page.locator('#x').count()).toBe(0);
  await select(page, 'Explorar productos', 'WhatsApp').selectOption('template');
  await cellOf(page, 'explore', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  await expect(page.getByRole('dialog').locator('[data-examples] li')).toContainText('<img src=x');
  expect(await page.locator('img').count()).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
  const text = await page.locator('.bsc-autonomy').innerText();
  expect(text).not.toMatch(/token|secret|@[a-z]|\+57/i);
});

test('sin desbordamiento horizontal ni recorte desde 320 hasta 1536 px y capturas a 390 y 1366', async ({ page }, info) => {
  const state = {};
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, 'ancho ' + width).toBeLessThanOrEqual(0);
    const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-autonomy select, .bsc-autonomy button')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).length);
    expect(small, 'objetivos pequeños a ' + width).toBe(0);
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
      fs.writeFileSync(path.join(shots, 'ADM02-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
  }
  await mount(page, state, { viewport: { width: 390, height: 844 } });
  await select(page, 'Explorar productos', 'WhatsApp').selectOption('template');
  await cellOf(page, 'explore', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  const box = await page.getByRole('dialog').boundingBox();
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(390);
});

// Contraste WCAG AA (4,5:1) del texto visible y habilitado, calculado con el fondo efectivo de cada elemento.
test('contraste: el texto de la pantalla cumple 4,5:1 en reposo, con cambio sin aplicar y con diálogo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(select(page, 'Saludo', 'WhatsApp')).toBeVisible();
  await select(page, 'Saludo', 'WhatsApp').selectOption('suggest');
  const measure = () => page.evaluate(() => {
    const parse = value => (value.match(/[\d.]+/g) || []).map(Number);
    const channel = c => { const v = c / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    const luminance = ([r, g, b]) => 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
    const background = el => {
      for (let node = el; node; node = node.parentElement) {
        const [r, g, b, a = 1] = parse(getComputedStyle(node).backgroundColor);
        if (a > 0.99) return [r, g, b];
      }
      return [255, 255, 255];
    };
    const failures = [];
    document.querySelectorAll('.bsc-autonomy h2, .bsc-autonomy h3, .bsc-autonomy h4, .bsc-autonomy p, .bsc-autonomy li, .bsc-autonomy label, .bsc-autonomy small, .bsc-autonomy select, .bsc-autonomy button, .bsc-autonomy time').forEach(el => {
      if (el.disabled || el.closest('[hidden]') || !el.getClientRects().length || !el.textContent.trim()) return;
      // Solo el texto propio del elemento: un contenedor con hijos se mide en cada hijo.
      if (!Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) return;
      const fg = parse(getComputedStyle(el).color), bg = background(el);
      const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);
      const ratio = (a + 0.05) / (b + 0.05);
      if (ratio < 4.5) failures.push(el.tagName + ' ' + el.textContent.trim().slice(0, 30) + ' ' + ratio.toFixed(2));
    });
    return failures;
  });
  expect(await measure(), 'reposo y cambio sin aplicar').toEqual([]);
  await select(page, 'Explorar productos', 'WhatsApp').selectOption('template');
  await cellOf(page, 'explore', 'whatsapp').getByRole('button', { name: /Aplicar/ }).click();
  await expect(page.getByRole('dialog').locator('[data-examples] li')).toHaveCount(3);
  expect(await measure(), 'diálogo abierto').toEqual([]);
});
