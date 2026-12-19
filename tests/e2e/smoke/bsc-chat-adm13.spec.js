const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM13_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  ajustes: {
    'bsc-chat-channels': { slug: 'bsc-chat-channels', label: 'Activación de canales', section: 'ajustes' },
    'bsc-chat-privacy': { slug: 'bsc-chat-privacy', label: 'Auditoría y privacidad', section: 'ajustes' }
  }
};
const EMAIL = 'titular@example.test';
const VERSION = 'a1b2c3d4e5f60718';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

function render(canPrivacy = true) {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return $c !== 'bsc_chat_privacy' || $GLOBALS['can_privacy']; }
    $GLOBALS['can_privacy'] = $argv[3] === '1';
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce'; $mode = 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/privacy.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV), canPrivacy ? '1' : '0'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// Registro sintético, del más nuevo al más viejo. Nada de esto es un dato real.
const ACTORS = [{ id: 5, name: 'Marta Gómez' }, { id: 6, name: 'Luis Pérez' }, { id: null, name: null }, { id: 7, name: null }];
const ENTITIES = ['channel.whatsapp', 'config.assistant', 'thread', 'message', 'privacy', 'cart'];
const ACTIONS = ['paused', 'published', 'resumed', 'review.requested', 'erase.done', 'updated'];
function rows(count = 120) {
  const list = [];
  for (let i = 0; i < count; i++) {
    list.push({
      id: 900 - i,
      at: new Date(Date.UTC(2026, 11, 18, 15, 30) - i * 3600e3).toISOString().replace('.000Z', 'Z'),
      actor: ACTORS[i % 4],
      entity: ENTITIES[i % 6],
      action: ACTIONS[(i * 5 + 1) % 6],
      ref: i % 3 === 0 ? '4f1c2a9e-6d3b-4e8a-9c71-0b5d2e7a1f' + String(i % 100).padStart(2, '0') : null,
      version: 1 + i
    });
  }
  return list;
}
const prefix = (value, filter) => value === filter || value.startsWith(filter + '.');

// Servidor sintético con el contrato de ADM13. Registra todo lo que pasa por la red.
async function mount(page, state, options = {}) {
  state.rows = state.rows || rows();
  state.calls = state.calls || [];
  state.exports = state.exports || new Map();
  state.erased = state.erased || new Map();
  state.privacy = state.privacy !== false;
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const query = Object.fromEntries(url.searchParams);
    const sent = req.method() === 'POST' ? req.postDataJSON() : undefined;
    const call = { endpoint, method: req.method(), query, body: sent, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] };
    state.calls.push(call);
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const label = req.method() + ' ' + endpoint;
    if (state.fail && (!state.failOn || label.startsWith(state.failOn))) {
      const status = state.fail;
      if (!state.sticky) state.fail = 0;
      return route.fulfill({ status, json: {} });
    }
    if (endpoint === 'audit' && req.method() === 'GET') {
      let list = state.rows;
      if (query.actor) list = list.filter(r => String(r.actor.id) === query.actor);
      if (query.entity) list = list.filter(r => prefix(r.entity, query.entity));
      if (query.action) list = list.filter(r => prefix(r.action, query.action));
      if (query.from) list = list.filter(r => r.at >= query.from);
      if (query.to) list = list.filter(r => r.at < query.to);
      if (query.cursor) list = list.filter(r => r.id < Number(query.cursor));
      const limit = Number(query.limit || 50);
      const page = list.slice(0, limit);
      return route.fulfill({ json: { items: page, next_cursor: list.length > limit ? String(page[page.length - 1].id) : null, limit, privacy: state.privacy } });
    }
    if (endpoint === 'audit/privacy/review') {
      if (sent.email !== EMAIL) return route.fulfill({ json: { found: false, total: 0, counts: [], version: 'e3b0c44298fc1c14' } });
      return route.fulfill({ json: { found: true, total: 75, counts: [{ label: 'Mensaje', count: 70 }, { label: 'Rutina y preferencias declaradas', count: 5 }], version: state.version || VERSION } });
    }
    if (endpoint === 'audit/privacy/export') {
      const id = (state.exportCount = (state.exportCount || 0) + 1).toString(16).padStart(32, 'a');
      state.exports.set(id, { rows: [{ id: 'm001', label: 'Mensaje', value: 'Dato ficticio 1' }] });
      return route.fulfill({ status: 201, json: { export_id: id, expires_at: '2026-12-18T16:15:00Z', rows: 75 } });
    }
    let m;
    if ((m = endpoint.match(/^audit\/privacy\/exports\/([a-f0-9]{32})\/download$/))) {
      const found = state.exports.get(m[1]);
      if (!found || state.expired) return route.fulfill({ status: 410, json: {} });
      state.exports.delete(m[1]);
      return route.fulfill({ json: { generated_for: 5, expires_at: '2026-12-18T16:15:00Z', rows: found.rows } });
    }
    if (endpoint === 'audit/privacy/erase') {
      if (state.eraseConflict) return route.fulfill({ status: 409, json: {} });
      if (sent.confirmation.toLowerCase() !== ('BORRAR ' + sent.email).toLowerCase() || sent.version !== (state.version || VERSION)) return route.fulfill({ status: 400, json: {} });
      const replay = state.erased.has(call.key);
      state.erased.set(call.key, true);
      if (state.partial) return route.fulfill({ json: { state: 'partial', removed: 1000, replayed: false, note: 'Se conservan bajas y referencias contables.' } });
      return route.fulfill({ json: { state: 'done', removed: replay ? 0 : 1, replayed: replay, note: 'Se conservan bajas y referencias contables.' } });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.can !== false));
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/privacy.css') });
  for (const file of ['api.js', 'privacy.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const audits = state => state.calls.filter(c => c.endpoint === 'audit');
const rowsIn = page => page.locator('[data-rows] tr');
const status = page => page.locator('[data-status]');
const cell = (row, label) => row.locator('td[data-label="' + label + '"]');
const search = page => page.getByRole('button', { name: 'Buscar', exact: true });
const reviewOk = async page => {
  await page.locator('[data-email]').fill(EMAIL);
  await page.getByRole('button', { name: 'Revisar datos', exact: true }).click();
  await expect(page.locator('[data-found]')).toBeVisible();
};
const openDialog = async page => {
  await page.getByRole('button', { name: /Borrar datos…/ }).click();
  await expect(page.locator('[data-dialog]')).toBeVisible();
};

test('lista el registro: quién, cuándo y qué, sin valores ni datos de clientas', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(page.getByRole('heading', { name: 'Auditoría y privacidad', level: 2 })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Ajustes' })).toHaveAttribute('aria-current', 'page');
  await expect(rowsIn(page)).toHaveCount(50);
  const first = rowsIn(page).first();
  await expect(cell(first, 'Cuándo')).toContainText('18 de dic');
  await expect(cell(first, 'Quién')).toHaveText('Marta Gómez');
  await expect(cell(first, 'Qué hizo')).toContainText('published');
  await expect(cell(first, 'Dónde')).toContainText('Canal');
  await expect(cell(first, 'Referencia')).toContainText('4f1c2a9e');
  await expect(cell(rowsIn(page).nth(2), 'Quién')).toHaveText('Sistema');
  await expect(cell(rowsIn(page).nth(3), 'Quién')).toHaveText('Persona 7');
  await expect(page.getByRole('table')).toHaveAccessibleName(/Registro de cambios y accesos/);
  await expect(page.locator('thead th')).toHaveCount(5);
  await expect(status(page)).toContainText('50 registros mostrados');
  // Solo lectura: la pantalla no ofrece ninguna acción sobre el registro.
  await expect(page.locator('[data-rows] button, [data-rows] input, [data-rows] a')).toHaveCount(0);
  const read = state.calls[0];
  expect(read.method).toBe('GET');
  expect(read.query.limit).toBe('50');
  expect(read.nonce).toBe('fixture-nonce');
  // El texto de la página no trae secretos ni contenido de mensajes.
  const text = await page.locator('main').innerText();
  for (const word of ['token', 'secret', 'Dato ficticio', EMAIL]) expect(text.toLowerCase()).not.toContain(word.toLowerCase());
});

test('filtra por persona, dónde, acción y fecha, y manda los filtros al servidor', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowsIn(page)).toHaveCount(50);
  await page.locator('[data-filter="actor"]').fill('5');
  await search(page).click();
  await expect(rowsIn(page).first()).toBeVisible();
  const count = await rowsIn(page).count();
  expect(count).toBe(30);
  for (let i = 0; i < count; i++) await expect(cell(rowsIn(page).nth(i), 'Quién')).toHaveText('Marta Gómez');
  expect(audits(state).at(-1).query.actor).toBe('5');
  await page.locator('[data-filter="actor"]').fill('');
  await page.locator('[data-filter="entity"]').selectOption('privacy');
  await page.locator('[data-filter="action"]').fill('erase.done');
  await search(page).click();
  await expect.poll(() => audits(state).at(-1).query.entity).toBe('privacy');
  expect(audits(state).at(-1).query.action).toBe('erase.done');
  // Las fechas son días de Colombia: 10 de diciembre empieza a las 05:00 UTC y «hasta» incluye todo el día 11.
  await page.locator('[data-filter="entity"]').selectOption('');
  await page.locator('[data-filter="action"]').fill('');
  await page.locator('[data-filter="from"]').fill('2026-12-10');
  await page.locator('[data-filter="to"]').fill('2026-12-11');
  await search(page).click();
  await expect.poll(() => audits(state).at(-1).query.from).toBe('2026-12-10T05:00:00Z');
  expect(audits(state).at(-1).query.to).toBe('2026-12-12T05:00:00Z');
  expect(audits(state).at(-1).query.cursor).toBeUndefined();
  await page.getByRole('button', { name: 'Limpiar', exact: true }).click();
  await expect.poll(() => audits(state).at(-1).query.from).toBeUndefined();
  await expect(page.locator('[data-filter="actor"]')).toHaveValue('');
  await expect(rowsIn(page)).toHaveCount(50);
});

test('filtros inválidos se explican y no llaman al servidor', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowsIn(page)).toHaveCount(50);
  const before = audits(state).length;
  await page.locator('[data-filter="actor"]').fill('abc');
  await search(page).click();
  await expect(page.locator('[data-filter-note]')).toContainText('número de persona');
  await page.locator('[data-filter="actor"]').fill('');
  await page.locator('[data-filter="action"]').fill('Publicar Ya!');
  await search(page).click();
  await expect(page.locator('[data-filter-note]')).toContainText('La acción solo admite');
  await page.locator('[data-filter="action"]').fill('');
  await page.locator('[data-filter="from"]').fill('2026-12-12');
  await page.locator('[data-filter="to"]').fill('2026-12-10');
  await search(page).click();
  await expect(page.locator('[data-filter-note]')).toContainText('anterior');
  expect(audits(state).length).toBe(before);
  await expect(rowsIn(page)).toHaveCount(50);
});

test('pagina con cursor sin repetir filas y oculta el botón al llegar al final', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowsIn(page)).toHaveCount(50);
  const more = page.getByRole('button', { name: 'Ver más antiguos' });
  await more.click();
  await expect(rowsIn(page)).toHaveCount(100);
  expect(audits(state).at(-1).query.cursor).toBe('851');
  await more.click();
  await expect(rowsIn(page)).toHaveCount(120);
  await expect(more).toBeHidden();
  const ids = await rowsIn(page).evaluateAll(list => list.map(tr => tr.dataset.change));
  expect(new Set(ids).size).toBe(120);
  expect(ids.map(Number)).toEqual([...ids.map(Number)].sort((a, b) => b - a));
  await expect(status(page)).toContainText('120 registros mostrados');
});

test('estado de carga, error recuperable al cargar y error al actualizar sin perder la última lectura', async ({ page }) => {
  const state = { delay: 400, fail: 503, failOn: 'GET audit' };
  await mount(page, state);
  await expect(page.locator('[data-load]')).toContainText('Cargando el registro');
  await expect(page.locator('[data-load-text]')).toContainText('No se pudo leer el registro.');
  const retry = page.getByRole('button', { name: 'Reintentar' });
  await expect(retry).toBeVisible();
  await retry.click();
  await expect(rowsIn(page)).toHaveCount(50);
  await expect(page.locator('[data-load]')).toBeHidden();
  // Ya cargada: un fallo al buscar avisa y conserva lo que se veía.
  state.fail = 500;
  await page.locator('[data-filter="actor"]').fill('6');
  await search(page).click();
  await expect(page.locator('[data-notice]')).toContainText('última lectura');
  await expect(rowsIn(page)).toHaveCount(50);
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await expect(page.locator('[data-notice]')).toBeHidden();
});

test('vacío: dice que no hay registros y no deja una tabla vacía', async ({ page }) => {
  const state = { rows: [] };
  await mount(page, state);
  await expect(page.locator('[data-empty]')).toBeVisible();
  await expect(page.locator('[data-empty]')).toContainText('No hay registros');
  await expect(page.locator('[data-table-wrap]')).toBeHidden();
  await expect(page.getByRole('button', { name: 'Ver más antiguos' })).toBeHidden();
});

test('sin el permiso de privacidad no se ofrece revisar, exportar ni borrar', async ({ page }) => {
  const state = { privacy: false };
  await mount(page, state, { can: false });
  await expect(rowsIn(page)).toHaveCount(50);
  await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
  await expect(page.locator('[data-dialog]')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Exportar|Preparar exportación|Borrar datos|Revisar datos/ })).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Datos de una clienta' })).toHaveCount(0);
  expect(state.calls.every(c => c.endpoint === 'audit')).toBe(true);
});

test('si el servidor ya no concede privacidad, el bloque se retira aunque la vista lo dibujó', async ({ page }) => {
  const state = { privacy: false };
  await mount(page, state, { can: true });
  await expect(rowsIn(page)).toHaveCount(50);
  await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
  await expect(page.locator('[data-notice]')).toContainText('permiso de privacidad fue retirado');
  await expect(rowsIn(page)).toHaveCount(50);
});

test('privacidad: revisa sin mostrar datos, exporta, descarga una sola vez y la copia se borra', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowsIn(page)).toHaveCount(50);
  await expect(page.locator('[data-found]')).toBeHidden();
  await page.locator('[data-email]').fill('otra@example.test');
  await page.getByRole('button', { name: 'Revisar datos', exact: true }).click();
  await expect(page.locator('[data-review-status]')).toContainText('No hay datos de esta clienta');
  await expect(page.locator('[data-found]')).toBeHidden();
  await reviewOk(page);
  await expect(page.locator('[data-counts] li')).toHaveText(['Mensaje: 70', 'Rutina y preferencias declaradas: 5']);
  await expect(page.locator('[data-review-status]')).toContainText('75 elementos');
  expect(await page.locator('[data-found]').innerText()).not.toContain('Dato ficticio');
  await page.getByRole('button', { name: 'Preparar exportación' }).click();
  await expect(page.locator('[data-export-box]')).toBeVisible();
  await expect(page.locator('[data-export-text]')).toContainText('una sola vez');
  await expect(page.locator('[data-export-text]')).toContainText('vence a las');
  await expect(page.locator('[data-export-text]')).toContainText('No se envía por los canales del chat');
  await expect(page.getByRole('button', { name: /Descargar archivo/ })).toBeFocused();
  const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: /Descargar archivo/ }).click()]);
  expect(download.suggestedFilename()).toBe('exportacion-chat-bsc.json');
  const saved = JSON.parse(fs.readFileSync(await download.path(), 'utf8'));
  expect(saved.filas[0].value).toBe('Dato ficticio 1');
  await expect(page.locator('[data-export-box]')).toBeHidden();
  await expect(page.locator('[data-review-status]')).toContainText('La copia temporal ya se borró');
  expect(state.exports.size).toBe(0);
  const posts = state.calls.filter(c => c.method === 'POST').map(c => c.endpoint);
  expect(posts).toEqual(['audit/privacy/review', 'audit/privacy/review', 'audit/privacy/export', expect.stringMatching(/^audit\/privacy\/exports\/[a-f0-9]{32}\/download$/)]);
  // El correo viaja en el cuerpo, nunca en la dirección ni en el almacenamiento del navegador.
  expect(state.calls.every(c => !JSON.stringify(c.query).includes('example.test'))).toBe(true);
  expect(await page.evaluate(() => JSON.stringify([localStorage, sessionStorage, document.cookie]))).not.toContain('example.test');
});

test('una exportación vencida se explica y se puede preparar de nuevo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await reviewOk(page);
  await page.getByRole('button', { name: 'Preparar exportación' }).click();
  await expect(page.locator('[data-export-box]')).toBeVisible();
  state.expired = true;
  await page.getByRole('button', { name: /Descargar archivo/ }).click();
  await expect(page.locator('[data-notice]')).toContainText('venció o ya se descargó');
  await expect(page.locator('[data-export-box]')).toBeHidden();
  await expect(page.getByRole('button', { name: 'Preparar exportación' })).toBeFocused();
  state.expired = false;
  await page.getByRole('button', { name: 'Preparar exportación' }).click();
  await expect(page.locator('[data-export-box]')).toBeVisible();
});

test('borrar exige escribir el texto, envía versión y clave, y devuelve el foco', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await reviewOk(page);
  const open = page.getByRole('button', { name: /Borrar datos…/ });
  await open.click();
  const dialog = page.getByRole('dialog', { name: 'Borrar los datos de esta clienta' });
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('No se puede deshacer');
  await expect(dialog).toContainText('Se conservan las bajas y las referencias contables');
  await expect(page.locator('[data-phrase]')).toHaveText('BORRAR ' + EMAIL);
  const confirm = dialog.getByRole('button', { name: 'Borrar datos', exact: true });
  const typed = page.locator('[data-confirm-text]');
  await expect(typed).toBeFocused();
  await expect(confirm).toBeDisabled();
  await expect(page.locator('[data-confirm-help]')).toContainText('se habilita cuando el texto coincide');
  for (const wrong of ['BORRAR', 'borrar ' + EMAIL, EMAIL, 'BORRAR otra@example.test']) {
    await typed.fill(wrong);
    await expect(confirm).toBeDisabled();
  }
  await typed.fill('BORRAR ' + EMAIL.toUpperCase());
  await expect(confirm).toBeEnabled();
  await expect(page.locator('[data-confirm-help]')).toContainText('Ya puedes borrar');
  // Escape cancela sin borrar y devuelve el foco al botón que abrió el diálogo.
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(open).toBeFocused();
  expect(state.calls.some(c => c.endpoint === 'audit/privacy/erase')).toBe(false);
  await open.click();
  await expect(typed).toHaveValue('');
  await typed.fill('BORRAR ' + EMAIL);
  await confirm.click();
  await expect(dialog).toBeHidden();
  await expect(page.locator('[data-review-status]')).toContainText('Datos borrados (1 identidad)');
  await expect(page.locator('[data-review-status]')).toContainText('Se conservan bajas y referencias contables');
  await expect(page.locator('[data-email]')).toBeFocused();
  await expect(page.locator('[data-email]')).toHaveValue('');
  await expect(page.locator('[data-found]')).toBeHidden();
  const erase = state.calls.find(c => c.endpoint === 'audit/privacy/erase');
  expect(erase.body).toEqual({ email: EMAIL, confirmation: 'BORRAR ' + EMAIL, version: VERSION });
  expect(erase.key).toMatch(UUID);
  // La acción deja al registro releerse para que se vea la fila nueva.
  const last = state.calls.filter(c => c.endpoint === 'audit').length;
  expect(last).toBeGreaterThanOrEqual(3);
});

test('doble clic en Borrar envía una sola solicitud', async ({ page }) => {
  const state = { delay: 300 };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  const confirm = page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true });
  await confirm.dblclick();
  await expect(page.getByRole('dialog')).toBeHidden();
  expect(state.calls.filter(c => c.endpoint === 'audit/privacy/erase')).toHaveLength(1);
});

test('un 503 al borrar repite la misma clave de idempotencia', async ({ page }) => {
  const state = { fail: 503, failOn: 'POST audit/privacy/erase' };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  const confirm = page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true });
  await confirm.click();
  await expect(page.locator('[data-dialog-status]')).toContainText('No se borró nada');
  await expect(page.getByRole('dialog')).toBeVisible();
  await expect(confirm).toBeEnabled();
  await confirm.click();
  await expect(page.getByRole('dialog')).toBeHidden();
  const attempts = state.calls.filter(c => c.endpoint === 'audit/privacy/erase');
  expect(attempts).toHaveLength(2);
  expect(attempts[0].key).toMatch(UUID);
  expect(attempts[1].key).toBe(attempts[0].key);
  await expect(page.locator('[data-review-status]')).toContainText('Datos borrados');
});

test('un 500 al borrar pudo quedar a medias: se revisa de nuevo y la clave siguiente es otra', async ({ page }) => {
  const state = { fail: 500, failOn: 'POST audit/privacy/erase' };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true }).click();
  await expect(page.getByRole('dialog')).toBeHidden();
  await expect(page.locator('[data-notice]')).toContainText('pudo quedar a medias');
  await expect(page.locator('[data-notice]')).toContainText('Revisa de nuevo');
  await expect(page.locator('[data-found]')).toBeHidden();
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true }).click();
  await expect(page.getByRole('dialog')).toBeHidden();
  const attempts = state.calls.filter(c => c.endpoint === 'audit/privacy/erase');
  expect(attempts).toHaveLength(2);
  expect(attempts[1].key).toMatch(UUID);
  expect(attempts[1].key).not.toBe(attempts[0].key);
});

test('un borrado parcial nunca se anuncia como borrado y pide continuar', async ({ page }) => {
  const state = { partial: true };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true }).click();
  await expect(page.getByRole('dialog')).toBeHidden();
  await expect(page.locator('[data-notice]')).toContainText('Borrado parcial');
  await expect(page.locator('[data-notice]')).toContainText('aún quedan datos');
  await expect(page.locator('[data-review-status]')).not.toContainText('Datos borrados');
  await expect(page.locator('[data-email]')).toHaveValue(EMAIL);
  await expect(page.locator('[data-found]')).toBeHidden();
});

test('conflicto al borrar: los datos cambiaron, no se borra y se pide revisar de nuevo', async ({ page }) => {
  const state = { eraseConflict: true };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true }).click();
  await expect(page.getByRole('dialog')).toBeHidden();
  await expect(page.locator('[data-notice]')).toContainText('cambiaron');
  await expect(page.locator('[data-notice]')).toContainText('Vuelve a revisar');
  await expect(page.locator('[data-found]')).toBeHidden();
  await expect(page.getByRole('button', { name: /Borrar datos…/ })).toBeHidden();
});

test('cambiar el correo después de revisar invalida la revisión', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await reviewOk(page);
  await page.locator('[data-email]').fill('otra@example.test');
  await expect(page.locator('[data-found]')).toBeHidden();
  await expect(page.locator('[data-review-status]')).toContainText('Revisa los datos de nuevo');
  expect(state.calls.some(c => c.endpoint === 'audit/privacy/erase')).toBe(false);
});

test('permiso de privacidad retirado durante el uso: se quita el bloque y el registro sigue', async ({ page }) => {
  const state = { fail: 403, failOn: 'POST audit/privacy/erase' };
  await mount(page, state);
  await reviewOk(page);
  await openDialog(page);
  await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
  await page.getByRole('dialog').getByRole('button', { name: 'Borrar datos', exact: true }).click();
  await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
  await expect(page.locator('[data-dialog]')).toHaveCount(0);
  await expect(page.locator('[data-notice]')).toContainText('permiso de privacidad fue retirado');
  await expect(rowsIn(page)).toHaveCount(50);
});

test('permiso de lectura retirado y sesión vencida bloquean la pantalla con su motivo', async ({ page }) => {
  const denied = { fail: 403, failOn: 'GET audit', sticky: true };
  await mount(page, denied);
  await expect(status(page)).toContainText('permiso para ver la auditoría fue retirado');
  await expect(page.locator('[data-main]')).toHaveCount(0);
  await expect(page.locator('[data-privacy-block]')).toHaveCount(0);
  await expect(page.locator('[data-filters]')).toHaveCount(0);
  const expired = { fail: 401, failOn: 'GET audit', sticky: true };
  await mount(page, expired);
  await expect(status(page)).toContainText('Sesión vencida');
  await expect(page.locator('[data-main]')).toHaveCount(0);
});

test('un nombre con HTML se muestra como texto y no crea elementos', async ({ page }) => {
  const evil = '<img src=x onerror="window.__pwned=1"><b>x</b>';
  const state = { rows: [{ id: 5, at: '2026-12-18T15:30:00Z', actor: { id: 9, name: evil }, entity: 'thread', action: evil.slice(0, 0), ref: null, version: 1 }] };
  await mount(page, state);
  await expect(rowsIn(page)).toHaveCount(1);
  await expect(cell(rowsIn(page).first(), 'Quién')).toHaveText(evil);
  await expect(cell(rowsIn(page).first(), 'Qué hizo')).toContainText('Cambio registrado');
  await expect(page.locator('[data-rows] img, [data-rows] b')).toHaveCount(0);
  expect(await page.evaluate(() => window.__pwned)).toBeUndefined();
});

test('teclado: el orden de tabulación recorre los filtros y Enter busca, con foco visible de 2 px', async ({ page }) => {
  await mount(page, {});
  await expect(rowsIn(page)).toHaveCount(50);
  const order = [];
  await page.locator('[data-filter="actor"]').focus();
  for (let i = 0; i < 3; i++) {
    order.push(await page.evaluate(() => document.activeElement.getAttribute('data-filter')));
    await page.keyboard.press('Tab');
  }
  expect(order).toEqual(['actor', 'entity', 'action']);
  await page.locator('[data-search]').focus();
  const outline = await page.evaluate(() => { const s = getComputedStyle(document.activeElement); return s.outlineStyle + ' ' + s.outlineWidth; });
  expect(outline).toBe('solid 2px');
  await page.locator('[data-filter="actor"]').fill('6');
  await page.locator('[data-filter="actor"]').press('Enter');
  await expect(rowsIn(page)).toHaveCount(30);
});

test('contraste de texto de al menos 4,5:1 en el registro, los avisos y el diálogo', async ({ page }) => {
  await mount(page, { fail: 500, failOn: 'POST audit/privacy/export' });
  await expect(rowsIn(page)).toHaveCount(50);
  await reviewOk(page);
  await page.getByRole('button', { name: 'Preparar exportación' }).click();
  await expect(page.locator('[data-notice]')).toBeVisible();
  await page.getByRole('button', { name: 'Preparar exportación' }).click();
  await expect(page.locator('[data-export-box]')).toBeVisible();
  await openDialog(page);
  const ratios = await page.evaluate(() => {
    const parse = value => value.match(/[\d.]+/g).map(Number);
    const lum = ([r, g, b]) => { const c = [r, g, b].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
    const backdrop = el => { for (let n = el; n; n = n.parentElement) { const c = parse(getComputedStyle(n).backgroundColor); if (c.length < 4 || c[3] > 0) return c.slice(0, 3); } return [255, 255, 255]; };
    return ['.bsc-privacy__hint', '[data-rows] td', '[data-notice-text]', '[data-export-text]', '[data-review-status]', '.bsc-privacy__code', '[data-confirm-help]', '[data-phrase]', '[data-confirm]', '.bsc-privacy__primary'].map(selector => {
      const el = document.querySelector(selector);
      const fg = lum(parse(getComputedStyle(el).color).slice(0, 3)), bg = lum(backdrop(el));
      return [selector, (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05)];
    });
  });
  for (const [selector, ratio] of ratios) expect(ratio, selector).toBeGreaterThanOrEqual(4.5);
});

test('sin estilos en línea, sin desbordamiento y objetivos táctiles de 44 px', async ({ page }) => {
  await mount(page, {});
  await expect(rowsIn(page)).toHaveCount(50);
  await reviewOk(page);
  expect(await page.locator('main [style], main *[style]').count()).toBe(0);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
  for (const locator of [page.getByRole('button', { name: 'Buscar', exact: true }), page.getByRole('button', { name: 'Limpiar', exact: true }), page.getByRole('button', { name: 'Revisar datos', exact: true }), page.getByRole('button', { name: 'Preparar exportación' }), page.getByRole('button', { name: /Borrar datos…/ }), page.locator('[data-email]'), page.locator('[data-filter="actor"]')]) {
    const box = await locator.boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(43.5);
    expect(box.width).toBeGreaterThanOrEqual(43.5);
  }
});

test('capturas de escritorio y móvil con datos de ensayo', async ({ page }) => {
  test.skip(!shots, 'Definir BSC_ADM13_SHOTS para guardar capturas.');
  fs.mkdirSync(shots, { recursive: true });
  for (const [width, height] of [[1366, 900], [390, 844]]) {
    const state = {};
    await mount(page, state, { viewport: { width, height } });
    await expect(rowsIn(page)).toHaveCount(50);
    await page.locator('[data-filter="entity"]').selectOption('privacy');
    await search(page).click();
    await expect.poll(() => audits(state).at(-1).query.entity).toBe('privacy');
    await reviewOk(page);
    await page.getByRole('button', { name: 'Preparar exportación' }).click();
    await expect(page.locator('[data-export-box]')).toBeVisible();
    fs.writeFileSync(path.join(shots, 'ADM13-registro-y-privacidad-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await openDialog(page);
    await page.locator('[data-confirm-text]').fill('BORRAR ' + EMAIL);
    fs.writeFileSync(path.join(shots, 'ADM13-borrado-' + width + '.png'), await page.screenshot({ fullPage: true }));
  }
});
