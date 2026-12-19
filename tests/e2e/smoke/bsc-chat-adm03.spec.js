const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM03_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  asistente: {
    'bsc-chat-assistant': { slug: 'bsc-chat-assistant', label: 'Asistente', section: 'asistente' },
    'bsc-chat-knowledge': { slug: 'bsc-chat-knowledge', label: 'Conocimiento', section: 'asistente' }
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
    require $argv[1] . '/views/knowledge.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function entries() {
  return [
    { id: 1, topic: 'envios', title: 'Tiempo de envío a Bogotá', body: 'Los pedidos a Bogotá llegan en 1 a 3 días hábiles.', format: 'plain', source: 'Política de envíos 2026', status: 'published', valid_from: null, valid_until: '2099-12-31', version: 3, updated_at: '2026-12-18T15:30:00Z' },
    { id: 2, topic: 'devoluciones', title: 'Cambios y devoluciones', body: 'Aceptamos cambios dentro de los 15 días con el empaque original.', format: 'plain', source: '', status: 'draft', valid_from: null, valid_until: null, version: 1, updated_at: '2026-12-17T10:00:00Z' },
    { id: 3, topic: 'pagos', title: 'Medios de pago aceptados', body: 'Tarjeta, PSE y transferencia.', format: 'plain', source: 'Guía de pagos', status: 'published', valid_from: null, valid_until: '2020-01-01', version: 2, updated_at: '2026-12-10T09:00:00Z' }
  ];
}

function gaps() {
  return [
    { id: 10, sample: '¿Cuánto tarda el envío a [ciudad]? Escríbeme a [correo]', topic: 'envios', hits: 12, state: 'open', entry_id: null, first_seen: '2026-12-01T10:00:00Z', last_seen: '2026-12-18T10:00:00Z' },
    { id: 11, sample: '¿Aceptan pago con Nequi?', topic: 'pagos', hits: 5, state: 'open', entry_id: null, first_seen: '2026-12-05T10:00:00Z', last_seen: '2026-12-17T10:00:00Z' },
    { id: 12, sample: '¿Tienen sede física?', topic: null, hits: 2, state: 'open', entry_id: null, first_seen: '2026-12-10T10:00:00Z', last_seen: '2026-12-16T10:00:00Z' },
    { id: 13, sample: '¿Hacen envíos a Medellín?', topic: 'envios', hits: 7, state: 'resolved', entry_id: 1, first_seen: '2026-11-20T10:00:00Z', last_seen: '2026-12-02T10:00:00Z' },
    { id: 14, sample: 'Hola, ¿me das un descuento?', topic: null, hits: 3, state: 'dismissed', entry_id: null, first_seen: '2026-11-25T10:00:00Z', last_seen: '2026-11-30T10:00:00Z' }
  ];
}

const TAG = /<[a-z/!?]/i;

// Servidor sintético con el contrato de IA13: conserva el estado entre recargas del mismo caso.
async function mount(page, state, options = {}) {
  state.entries = state.entries || entries();
  state.gaps = state.gaps || gaps();
  state.calls = state.calls || [];
  state.nextId = state.nextId || 100;
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const isWrite = ['POST', 'DELETE'].includes(req.method());
    const body = isWrite ? req.postDataJSON() : undefined;
    const idem = req.headers()['idempotency-key'];
    state.calls.push({ endpoint, method: req.method(), body, query: Object.fromEntries(url.searchParams), key: idem, nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const label = req.method() + ' ' + endpoint;
    if (state.fail && (!state.failOn || label.startsWith(state.failOn))) { const status = state.fail; if (!state.sticky) state.fail = 0; return route.fulfill({ status, json: {} }); }
    // Como IA13: las escrituras exigen Idempotency-Key y una clave repetida devuelve lo ya guardado.
    state.idem = state.idem || new Map();
    if (isWrite && !idem) return route.fulfill({ status: 400, json: {} });
    const sig = JSON.stringify(body);
    // Como RequestGuard: la misma clave con el mismo cuerpo repite lo guardado; con otro cuerpo, 409.
    if (isWrite && state.idem.has(idem)) return route.fulfill(state.idem.get(idem).sig === sig ? state.idem.get(idem).res : { status: 409, json: {} });
    const out = res => {
      if (isWrite && (res.status || 200) < 300) {
        state.idem.set(idem, { sig, res });
        // «Se guardó pero la respuesta se perdió»: el cliente solo ve un error de servidor.
        if (state.lose) { state.lose = 0; return route.fulfill({ status: 503, json: {} }); }
      }
      return route.fulfill(res);
    };
    const bad = () => out({ status: 400, json: {} });
    const entry = id => state.entries.find(e => e.id === Number(id));
    let m;
    if (endpoint === 'knowledge' && req.method() === 'GET') {
      let items = state.entries.slice().sort((a, b) => a.id - b.id);
      const stage = url.searchParams.get('stage'), topic = url.searchParams.get('topic'), cursor = Number(url.searchParams.get('cursor') || 0);
      const day = new Date().toISOString().slice(0, 10);
      const expired = e => e.status === 'published' && e.valid_until && e.valid_until < day;
      if (stage === 'draft') items = items.filter(e => e.status === 'draft');
      if (stage === 'published') items = items.filter(e => e.status === 'published');
      if (stage === 'live') items = items.filter(e => e.status === 'published' && !expired(e) && (!e.valid_from || e.valid_from <= day));
      if (stage === 'expired') items = items.filter(expired);
      if (topic) items = items.filter(e => e.topic === topic);
      items = items.filter(e => e.id > cursor);
      const limit = Number(url.searchParams.get('limit') || 25);
      const page_ = items.slice(0, limit);
      return out({ json: { items: page_, next_cursor: items.length > limit ? String(page_[page_.length - 1].id) : null } });
    }
    if (endpoint === 'knowledge/answer') {
      const raw = url.searchParams.get('question') || '';
      if (!raw || raw.length > 500) return bad();
      const question = raw.toLowerCase();
      const hit = state.entries.find(e => e.status === 'published' && e.valid_until !== '2020-01-01' && e.title.toLowerCase().split(' ').some(w => w.length > 4 && question.includes(w)));
      if (!hit) return out({ json: { found: false, handoff: true, score: 0, confidence: 0, entry: null } });
      return out({ json: { found: true, handoff: false, score: 6, confidence: 0.75, entry: { id: hit.id, topic: hit.topic, title: hit.title, text: hit.body, source: hit.source, valid_until: hit.valid_until } } });
    }
    if (endpoint === 'knowledge/unanswered' && req.method() === 'GET') {
      const gs = url.searchParams.get('gap_state') || 'open';
      const all = state.gaps.filter(g => gs === 'all' || g.state === gs).sort((a, b) => b.hits - a.hits);
      const offset = Number(url.searchParams.get('cursor') || 0), limit = Number(url.searchParams.get('limit') || 25);
      const items = all.slice(offset, offset + limit);
      return out({ json: { items: state.gapExtra ? items.map(g => ({ ...g, ...state.gapExtra })) : items, next_cursor: offset + limit < all.length ? String(offset + limit) : null } });
    }
    if ((m = endpoint.match(/^knowledge\/unanswered\/(\d+)$/)) && req.method() === 'POST') {
      if (!['open', 'resolved', 'dismissed'].includes(body.state)) return bad();
      const gap = state.gaps.find(g => g.id === Number(m[1]));
      if (!gap) return out({ status: 404, json: {} });
      gap.state = body.state;
      return out({ json: gap });
    }
    const validDate = s => s === '' || (/^\d{4}-\d{2}-\d{2}$/.test(s) && !Number.isNaN(Date.parse(s)) && new Date(s + 'T00:00:00Z').toISOString().slice(0, 10) === s);
    const invalid = b => !['envios', 'devoluciones', 'bubble_points', 'pagos', 'talleres', 'producto'].includes(b.topic)
      || typeof b.title !== 'string' || !b.title.trim() || typeof b.body !== 'string' || !b.body.trim() || typeof b.source !== 'string'
      || !['draft', 'published'].includes(b.status) || typeof b.valid_from !== 'string' || typeof b.valid_until !== 'string'
      || !validDate(b.valid_from) || !validDate(b.valid_until) || (b.valid_from && b.valid_until && b.valid_until < b.valid_from)
      || TAG.test(b.title + b.body + b.source) || (b.status === 'published' && !b.source.trim());
    if (endpoint === 'knowledge' && req.method() === 'POST') {
      if (invalid(body)) return bad();
      if (state.entries.length >= 500) return out({ status: 409, json: {} });
      const gap = body.gap === undefined ? null : state.gaps.find(g => g.id === body.gap);
      if (body.gap !== undefined && !gap) return out({ status: 404, json: {} });
      const created = { id: state.nextId++, topic: body.topic, title: body.title, body: body.body, format: 'plain', source: body.source, status: body.status, valid_from: body.valid_from || null, valid_until: body.valid_until || null, version: 1, updated_at: '2026-12-19T16:00:00Z' };
      state.entries.push(created);
      if (gap) { gap.entry_id = created.id; if (body.status === 'published') gap.state = 'resolved'; }
      return out({ status: 201, json: created });
    }
    if ((m = endpoint.match(/^knowledge\/(\d+)$/))) {
      if (isWrite && !(Number.isInteger(body.version) && body.version >= 1)) return bad();
      if (req.method() === 'POST' && invalid(body)) return bad();
      const found = entry(m[1]);
      if (!found) return out({ status: 404, json: {} });
      if (req.method() === 'GET') return out({ json: found });
      if (body.version !== found.version) return out({ status: 409, json: {} });
      if (req.method() === 'DELETE') {
        if (found.status === 'published') return out({ status: 409, json: {} });
        state.entries.splice(state.entries.indexOf(found), 1);
        state.gaps.filter(g => g.entry_id === found.id).forEach(g => { g.entry_id = null; });
        return out({ json: { id: found.id, deleted: true } });
      }
      const gap = body.gap === undefined ? null : state.gaps.find(g => g.id === body.gap);
      if (body.gap !== undefined && !gap) return out({ status: 404, json: {} });
      Object.assign(found, { topic: body.topic, title: body.title, body: body.body, source: body.source, status: body.status, valid_from: body.valid_from || null, valid_until: body.valid_until || null, version: found.version + 1 });
      if (gap) { gap.entry_id = found.id; if (body.status === 'published') gap.state = 'resolved'; }
      return out({ json: found });
    }
    return out({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/knowledge.css') });
  for (const file of ['api.js', 'knowledge.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const writes = state => state.calls.filter(c => ['POST', 'DELETE'].includes(c.method));
const rowOf = (page, id) => page.locator('[data-entry="' + id + '"]');
const gapOf = (page, id) => page.locator('[data-gap="' + id + '"]');
const editor = page => page.locator('[data-editor]');
const confirmBox = page => page.locator('[data-confirm-dialog]');
const tab = (page, name) => page.getByRole('tab', { name });
const field = (page, name) => editor(page).getByLabel(name, { exact: true });
const goGaps = async page => { await tab(page, 'Preguntas sin respuesta').click(); await expect(page.locator('[data-gaps] li').first()).toBeVisible(); };

async function write(page, v) {
  if (v.topic) await field(page, 'Tema').selectOption(v.topic);
  if (v.title !== undefined) await field(page, 'Título').fill(v.title);
  if (v.body !== undefined) await field(page, 'Respuesta').fill(v.body);
  if (v.source !== undefined) await field(page, 'Fuente').fill(v.source);
  if (v.from !== undefined) await field(page, 'Vigente desde').fill(v.from);
  if (v.until !== undefined) await field(page, 'Vigente hasta').fill(v.until);
}

test('lista las entradas con tema, fuente, vigencia y estado en texto, y muestra la navegación', async ({ page }) => {
  await mount(page, {});
  await expect(page.getByRole('heading', { name: 'Conocimiento del asistente' })).toBeVisible();
  await expect(page.locator('[data-entries] li')).toHaveCount(3);
  const published = rowOf(page, 1);
  await expect(published).toContainText('Tiempo de envío a Bogotá');
  await expect(published).toContainText('Publicada');
  await expect(published).toContainText('Envíos');
  await expect(published).toContainText('Fuente: Política de envíos 2026');
  await expect(published).toContainText('Vigente hasta 2099-12-31');
  const draft = rowOf(page, 2);
  await expect(draft).toContainText('Borrador');
  await expect(draft).toContainText('Sin fuente');
  await expect(draft).toContainText('Sin vencimiento');
  await expect(rowOf(page, 3)).toContainText('Vencida');
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Asistente' })).toHaveAttribute('aria-current', 'page');
  // Solo un borrador se puede borrar.
  await expect(draft.getByRole('button', { name: /Borrar/ })).toBeVisible();
  await expect(published.getByRole('button', { name: /Borrar/ })).toHaveCount(0);
});

test('filtra por estado y pide la página siguiente con el cursor', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByLabel('Filtrar por estado').selectOption('draft');
  await expect(page.locator('[data-entries] li')).toHaveCount(1);
  expect(state.calls.filter(c => c.endpoint === 'knowledge').pop().query.stage).toBe('draft');
  await page.getByLabel('Filtrar por estado').selectOption('');
  const many = { entries: Array.from({ length: 30 }, (_, i) => ({ ...entries()[0], id: i + 1, title: 'Entrada ' + (i + 1) })) };
  await mount(page, many);
  await expect(page.locator('[data-entries] li')).toHaveCount(25);
  await page.getByRole('button', { name: 'Cargar más entradas' }).click();
  await expect(page.locator('[data-entries] li')).toHaveCount(30);
  expect(many.calls.filter(c => c.endpoint === 'knowledge').pop().query.cursor).toBe('25');
  await expect(page.getByRole('button', { name: 'Cargar más entradas' })).toBeHidden();
});

test('crear un borrador envía el cuerpo esperado con clave y nonce, y aparece en la lista', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await expect(page.getByRole('dialog', { name: 'Nueva entrada' })).toBeVisible();
  await write(page, { topic: 'talleres', title: 'Taller de skincare', body: 'El taller dura dos horas.', source: '', until: '2027-03-01' });
  expect(writes(state)).toHaveLength(0);
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  const [call] = writes(state);
  expect(call.endpoint).toBe('knowledge');
  expect(call.body).toEqual({ topic: 'talleres', title: 'Taller de skincare', body: 'El taller dura dos horas.', source: '', status: 'draft', valid_from: '', valid_until: '2027-03-01' });
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.locator('[data-entries]')).toContainText('Taller de skincare');
});

test('validación local: sin título o sin fuente al publicar no se envía nada', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('título');
  await expect(field(page, 'Título')).toHaveAttribute('aria-invalid', 'true');
  await expect(field(page, 'Título')).toBeFocused();
  await write(page, { title: 'Algo', body: 'Texto', source: '' });
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('fuente');
  await expect(field(page, 'Fuente')).toBeFocused();
  await expect(confirmBox(page)).not.toBeVisible();
  expect(writes(state)).toHaveLength(0);
});

test('publicar pide confirmar: cancelar no envía y conserva lo escrito; confirmar envía published', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { topic: 'pagos', title: 'Pago con Nequi', body: 'Aceptamos Nequi.', source: 'Guía de pagos' });
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await expect(confirmBox(page)).toBeVisible();
  await expect(confirmBox(page)).toContainText('Pago con Nequi');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(0);
  await expect(field(page, 'Título')).toHaveValue('Pago con Nequi');
  await expect(editor(page).getByRole('button', { name: 'Publicar' })).toBeFocused();
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Entrada publicada');
  expect(writes(state).map(c => c.body.status)).toEqual(['published']);
  await expect(rowOf(page, 100)).toContainText('Publicada');
});

test('editar envía la versión leída; una publicada se pasa a borrador solo al confirmar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await expect(field(page, 'Título')).toHaveValue('Cambios y devoluciones');
  await write(page, { title: 'Cambios y devoluciones 2026' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(state)[0].endpoint).toBe('knowledge/2');
  expect(writes(state)[0].body).toMatchObject({ title: 'Cambios y devoluciones 2026', version: 1, status: 'draft' });
  await rowOf(page, 1).getByRole('button', { name: /Editar/ }).click();
  await editor(page).getByRole('button', { name: 'Pasar a borrador' }).click();
  await expect(confirmBox(page)).toContainText('dejará de usar');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(1);
  await editor(page).getByRole('button', { name: 'Pasar a borrador' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(rowOf(page, 1)).toContainText('Borrador');
  expect(writes(state)[1].body).toMatchObject({ version: 3, status: 'draft' });
});

test('borrar un borrador pide confirmar y envía la versión leída', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await expect(confirmBox(page)).toContainText('Cambios y devoluciones');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(0);
  await expect(rowOf(page, 2).getByRole('button', { name: /Borrar/ })).toBeFocused();
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador borrado');
  expect(writes(state).map(c => [c.method, c.endpoint, c.body])).toEqual([['DELETE', 'knowledge/2', { version: 1 }]]);
  await expect(rowOf(page, 2)).toHaveCount(0);
});

test('borrar: si cambió o ya no existe, se relee sin borrar y se dice por qué', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.entries.find(e => e.id === 2).version = 4;
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'cambió' })).toBeVisible();
  await expect(rowOf(page, 2)).toBeVisible();
  expect(state.entries.some(e => e.id === 2)).toBe(true);
  // Con la versión nueva ya releída, borrar funciona.
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(rowOf(page, 2)).toHaveCount(0);
  expect(writes(state).pop().body).toEqual({ version: 4 });
});

test('preguntas sin respuesta: grupos con conteo, ya redactadas, sin otros datos del servidor', async ({ page }) => {
  const state = { gapExtra: { email: 'ana@example.com', phone: '+57 300 000 0000', customer: 'Ana Prueba' } };
  await mount(page, state);
  await goGaps(page);
  const items = page.locator('[data-gaps] li');
  await expect(items).toHaveCount(3);
  // De más a menos frecuente, con el conteo a la vista.
  await expect(items.first()).toContainText('12 veces');
  await expect(items.first()).toContainText('¿Cuánto tarda el envío a [ciudad]? Escríbeme a [correo]');
  await expect(items.nth(2)).toContainText('2 veces');
  await expect(items.first()).toContainText('Abierta');
  const text = await page.locator('.bsc-knowledge').innerText();
  expect(text).not.toMatch(/ana@example|\+57|Ana Prueba/);
  expect(state.calls.find(c => c.endpoint === 'knowledge/unanswered').query.gap_state).toBe('open');
  // Resueltas y descartadas sin acciones, con el enlace a la entrada.
  await page.getByLabel('Mostrar preguntas').selectOption('resolved');
  await expect(gapOf(page, 13)).toContainText('Resuelta');
  await expect(gapOf(page, 13)).toContainText('Tiempo de envío a Bogotá');
  await expect(gapOf(page, 13).getByRole('button', { name: /Descartar|Crear entrada/ })).toHaveCount(0);
  await page.getByLabel('Mostrar preguntas').selectOption('dismissed');
  await expect(gapOf(page, 14)).toContainText('Descartada');
});

test('convertir una pregunta en entrada publicada la resuelve sola y la lista abierta ya no la muestra', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await goGaps(page);
  await gapOf(page, 10).getByRole('button', { name: /Crear entrada/ }).click();
  await expect(page.getByRole('dialog', { name: 'Nueva entrada' })).toBeVisible();
  // La pregunta de origen está a la vista y el tema ya viene sugerido.
  await expect(editor(page)).toContainText('¿Cuánto tarda el envío a [ciudad]?');
  await expect(field(page, 'Tema')).toHaveValue('envios');
  await write(page, { title: 'Tiempos de envío por ciudad', body: 'Bogotá 1 a 3 días; otras ciudades 3 a 6.', source: 'Política de envíos 2026' });
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Entrada publicada');
  expect(writes(state)[0].body).toMatchObject({ gap: 10, status: 'published', topic: 'envios' });
  // La misma pregunta ya no está abierta y figura como resuelta con su entrada.
  await expect(gapOf(page, 10)).toHaveCount(0);
  await page.getByLabel('Mostrar preguntas').selectOption('resolved');
  await expect(gapOf(page, 10)).toContainText('Resuelta');
  await expect(gapOf(page, 10)).toContainText('Tiempos de envío por ciudad');
});

test('un borrador enlazado deja la pregunta abierta; abrirlo y publicarlo envía el mismo grupo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await goGaps(page);
  await gapOf(page, 11).getByRole('button', { name: /Crear entrada/ }).click();
  await write(page, { title: 'Nequi', body: 'Aceptamos Nequi en el checkout.', source: '' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(state)[0].body.gap).toBe(11);
  await expect(gapOf(page, 11)).toBeVisible();
  await expect(gapOf(page, 11)).toContainText('Borrador enlazado');
  await expect(gapOf(page, 11).getByRole('button', { name: /Crear entrada/ })).toHaveCount(0);
  await gapOf(page, 11).getByRole('button', { name: /Abrir entrada/ }).click();
  await expect(field(page, 'Título')).toHaveValue('Nequi');
  await write(page, { source: 'Guía de pagos' });
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(gapOf(page, 11)).toHaveCount(0);
  expect(writes(state)[1].body).toMatchObject({ gap: 11, status: 'published', version: 1 });
});

test('descartar una pregunta pide confirmar y envía dismissed', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await goGaps(page);
  await gapOf(page, 12).getByRole('button', { name: /Descartar/ }).click();
  await expect(confirmBox(page)).toContainText('¿Tienen sede física?');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(0);
  await expect(gapOf(page, 12).getByRole('button', { name: /Descartar/ })).toBeFocused();
  await gapOf(page, 12).getByRole('button', { name: /Descartar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Pregunta descartada');
  expect(writes(state).map(c => [c.endpoint, c.body])).toEqual([['knowledge/unanswered/12', { state: 'dismissed' }]]);
  await expect(gapOf(page, 12)).toHaveCount(0);
});

test('conflicto 409 al editar: relee, conserva lo escrito, muestra la versión actual y reaplica con otra clave', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await write(page, { title: 'Mi título', body: 'Mi texto largo que no debe perderse.' });
  // Otra persona guarda antes.
  Object.assign(state.entries.find(e => e.id === 2), { title: 'Título ajeno', body: 'Texto ajeno', version: 2 });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'guardó antes' });
  await expect(notice).toBeVisible();
  await expect(field(page, 'Título')).toHaveValue('Mi título');
  await expect(field(page, 'Respuesta')).toHaveValue('Mi texto largo que no debe perderse.');
  await expect(notice).toContainText('Título ajeno');
  await expect(notice).toContainText('Texto ajeno');
  expect(writes(state)).toHaveLength(1);
  expect(state.calls.filter(c => c.endpoint === 'knowledge/2' && c.method === 'GET')).toHaveLength(1);
  await notice.getByRole('button', { name: 'Guardar sobre la versión actual' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  const [first, second] = writes(state);
  expect(second.body).toMatchObject({ version: 2, title: 'Mi título', body: 'Mi texto largo que no debe perderse.' });
  expect(second.key).not.toBe(first.key);
  expect(state.entries.find(e => e.id === 2).title).toBe('Mi título');
});

test('conflicto 409: descartar mi cambio cierra sin enviar; si la entrada desapareció no se ofrece reaplicar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await write(page, { title: 'Otro' });
  state.entries.find(e => e.id === 2).version = 9;
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await editor(page).getByRole('alert').getByRole('button', { name: 'Descartar mi cambio' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(writes(state)).toHaveLength(1);
  await expect(rowOf(page, 2)).toContainText('Cambios y devoluciones');
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await write(page, { title: 'Texto que conservo' });
  state.entries.splice(state.entries.findIndex(e => e.id === 2), 1);
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'ya no existe' });
  await expect(notice).toBeVisible();
  await expect(notice.getByRole('button', { name: 'Guardar sobre la versión actual' })).toHaveCount(0);
  await expect(field(page, 'Título')).toHaveValue('Texto que conservo');
});

test('error 5xx al guardar conserva el cambio y reintentar reutiliza la clave de idempotencia', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Texto a salvo', body: 'No se debe perder.', source: '' });
  state.fail = 503; state.failOn = 'POST knowledge';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'No se pudo guardar' });
  await expect(notice).toBeVisible();
  await expect(field(page, 'Título')).toHaveValue('Texto a salvo');
  await notice.getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  const [first, second] = writes(state);
  expect(second.key).toBe(first.key);
  expect(second.body).toEqual(first.body);
  expect(state.entries.filter(e => e.title === 'Texto a salvo')).toHaveLength(1);
});

test('error 5xx al borrar y al descartar: avisa, conserva y reintenta con la misma clave', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.fail = 500; state.failOn = 'DELETE';
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  const notice = page.getByRole('alert').filter({ hasText: 'No se pudo' });
  await expect(notice).toBeVisible();
  await expect(rowOf(page, 2)).toBeVisible();
  await notice.getByRole('button', { name: 'Reintentar' }).click();
  await expect(rowOf(page, 2)).toHaveCount(0);
  const deletes = writes(state);
  expect(deletes).toHaveLength(2);
  expect(deletes[1].key).toBe(deletes[0].key);
  await goGaps(page);
  state.fail = 503; state.failOn = 'POST knowledge/unanswered';
  await gapOf(page, 12).getByRole('button', { name: /Descartar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'No se pudo' })).toBeVisible();
  await expect(gapOf(page, 12)).toBeVisible();
  await page.getByRole('alert').getByRole('button', { name: 'Reintentar' }).click();
  await expect(gapOf(page, 12)).toHaveCount(0);
  const dismisses = writes(state).slice(2);
  expect(dismisses[1].key).toBe(dismisses[0].key);
});

test('un 400 conserva el texto y explica; doble clic envía una sola vez', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Con etiqueta', body: 'Texto <b>negrita</b>', source: '' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('etiquetas');
  await expect(field(page, 'Respuesta')).toHaveValue('Texto <b>negrita</b>');
  await write(page, { body: 'Texto limpio' });
  state.delay = 250;
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).dblclick();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(state).filter(c => c.body.body === 'Texto limpio')).toHaveLength(1);
});

test('«pregúntale»: respuesta con fuente, sin respuesta y error, sin enviar nada más', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const box = page.getByLabel('Pregunta de prueba');
  await page.getByRole('button', { name: 'Probar' }).click();
  await expect(page.locator('[data-ask-result]')).toContainText('Escribe una pregunta');
  expect(state.calls.filter(c => c.endpoint === 'knowledge/answer')).toHaveLength(0);
  await box.fill('¿Cuánto demora el envío a Bogotá?');
  await page.getByRole('button', { name: 'Probar' }).click();
  const result = page.locator('[data-ask-result]');
  await expect(result).toContainText('Tiempo de envío a Bogotá');
  await expect(result).toContainText('Los pedidos a Bogotá llegan en 1 a 3 días hábiles.');
  await expect(result).toContainText('Fuente: Política de envíos 2026');
  await expect(result).toContainText('75 %');
  expect(state.calls.find(c => c.endpoint === 'knowledge/answer').query).toEqual({ question: '¿Cuánto demora el envío a Bogotá?' });
  await box.fill('¿Venden bicicletas?');
  await page.getByRole('button', { name: 'Probar' }).click();
  await expect(result).toContainText('Sin respuesta aprobada');
  await expect(result).toContainText('persona');
  // Un borrador no responde hasta publicarse: la pantalla lo dice.
  await expect(page.locator('[data-ask-hint]')).toContainText('publicado');
  state.fail = 503; state.failOn = 'GET knowledge/answer';
  await page.getByRole('button', { name: 'Probar' }).click();
  await expect(result).toContainText('No se pudo probar');
  expect(writes(state)).toHaveLength(0);
});

test('carga, vacío, error recuperable, sesión vencida y permiso retirado', async ({ page }) => {
  await mount(page, { delay: 400 });
  await expect(page.locator('[data-entries-status]')).toContainText('Cargando');
  await expect(rowOf(page, 1)).toBeVisible();
  await mount(page, { entries: [], gaps: [] });
  await expect(page.locator('[data-entries-empty]')).toContainText('Todavía no hay entradas');
  await goGaps(page).catch(() => {});
  await expect(page.locator('[data-gaps-empty]')).toContainText('No hay preguntas');
  const broken = { fail: 503, failOn: 'GET knowledge' };
  await mount(page, broken);
  await expect(page.locator('[data-entries-status]')).toContainText('No se pudo cargar');
  await page.locator('[data-entries-retry]').click();
  await expect(rowOf(page, 1)).toBeVisible();
  const expired = { fail: 401, sticky: true };
  await mount(page, expired);
  await expect(page.locator('[data-status]')).toContainText('Sesión vencida');
  await expect(page.getByRole('button', { name: 'Nueva entrada' })).toHaveCount(0);
  const revoked = { fail: 403, sticky: true };
  await mount(page, revoked);
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.locator('[data-entries] li')).toHaveCount(0);
});

test('error al cargar las preguntas no oculta las respuestas y se reintenta aparte', async ({ page }) => {
  const state = { fail: 503, failOn: 'GET knowledge/unanswered' };
  await mount(page, state);
  await expect(rowOf(page, 1)).toBeVisible();
  await tab(page, 'Preguntas sin respuesta').click();
  await expect(page.locator('[data-gaps-status]')).toContainText('No se pudieron cargar');
  await page.locator('[data-gaps-retry]').click();
  await expect(gapOf(page, 10)).toBeVisible();
});

test('permiso retirado al escribir: el 403 se avisa, conserva el texto y no bloquea la lectura', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Sin permiso', body: 'Texto', source: '' });
  state.fail = 403; state.failOn = 'POST knowledge';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('permiso');
  await expect(field(page, 'Título')).toHaveValue('Sin permiso');
  await editor(page).getByRole('button', { name: 'Cancelar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(rowOf(page, 1)).toBeVisible();
});

test('teclado: pestañas con flechas, Tab, diálogo atrapa el foco y Escape lo devuelve', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await tab(page, 'Respuestas').focus();
  await page.keyboard.press('ArrowRight');
  await expect(tab(page, 'Preguntas sin respuesta')).toBeFocused();
  await expect(tab(page, 'Preguntas sin respuesta')).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('[data-panel="gaps"]')).toBeVisible();
  await expect(page.locator('[data-panel="entries"]')).toBeHidden();
  await page.keyboard.press('Home');
  await expect(tab(page, 'Respuestas')).toHaveAttribute('aria-selected', 'true');
  const outline = await tab(page, 'Respuestas').evaluate(el => getComputedStyle(el).outlineWidth);
  expect(outline).toBe('2px');
  const edit = rowOf(page, 2).getByRole('button', { name: /Editar/ });
  await edit.focus();
  await page.keyboard.press('Enter');
  await expect(editor(page)).toBeVisible();
  for (let i = 0; i < 14; i++) {
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => document.activeElement === document.body || !!document.activeElement.closest('dialog')), 'Tab ' + (i + 1)).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(edit).toBeFocused();
  expect(writes(state)).toHaveLength(0);
  // Con texto sin guardar, Escape pregunta antes de descartar.
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Borrador a medias' });
  await page.keyboard.press('Escape');
  await expect(confirmBox(page)).toBeVisible();
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  await expect(field(page, 'Título')).toHaveValue('Borrador a medias');
  await editor(page).getByRole('button', { name: 'Cancelar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Nueva entrada' })).toBeFocused();
});

test('nombres accesibles: todo control tiene nombre, las acciones dicen sobre qué y no hay estilos en línea', async ({ page }) => {
  await mount(page, {});
  await expect(rowOf(page, 1)).toBeVisible();
  const unnamed = () => page.evaluate(() => Array.from(document.querySelectorAll('.bsc-knowledge select, .bsc-knowledge button, .bsc-knowledge input, .bsc-knowledge textarea')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length);
  expect(await unnamed()).toBe(0);
  await expect(page.getByRole('button', { name: 'Editar «Cambios y devoluciones»' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Borrar borrador «Cambios y devoluciones»' })).toBeVisible();
  await expect(page.getByRole('tablist', { name: 'Conocimiento' })).toBeVisible();
  await goGaps(page);
  await expect(page.getByRole('button', { name: /^Crear entrada desde la pregunta: ¿Aceptan pago con Nequi/ })).toBeVisible();
  await expect(page.getByRole('button', { name: /^Descartar la pregunta: ¿Aceptan pago con Nequi/ })).toBeVisible();
  await page.getByRole('button', { name: /^Crear entrada desde/ }).first().click();
  expect(await unnamed()).toBe(0);
  expect(await page.locator('[style]').count()).toBe(0);
});

test('datos del servidor se pintan como texto, nunca como HTML, y no hay secretos en el DOM', async ({ page }) => {
  const state = { entries: entries(), gaps: gaps() };
  state.entries[0].title = '<img src=x onerror="window.pwned=1">Título';
  state.entries[0].body = '<b id="x">negrita</b>';
  state.gaps[0].sample = '<script>window.pwned=2</script>pregunta';
  await mount(page, state);
  await expect(rowOf(page, 1)).toContainText('<img src=x');
  await rowOf(page, 1).getByRole('button', { name: /Editar/ }).click();
  await expect(field(page, 'Respuesta')).toHaveValue('<b id="x">negrita</b>');
  await page.keyboard.press('Escape');
  await goGaps(page);
  await expect(page.locator('[data-gaps]')).toContainText('<script>window.pwned=2</script>pregunta');
  expect(await page.locator('img, #x').count()).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
  const text = await page.locator('.bsc-knowledge').innerText();
  expect(text).not.toMatch(/token|secret|@[a-z]|\+57/i);
});

test('sin desbordamiento desde 320 hasta 1536 px, objetivos de 44 px y capturas a 390 y 1366', async ({ page }, info) => {
  const state = {};
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(rowOf(page, 1)).toBeVisible();
    const check = async label => {
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, label + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-knowledge select, .bsc-knowledge button, .bsc-knowledge input:not([type="hidden"])')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(el => el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent.trim().slice(0, 20))));
      expect(small, 'objetivos pequeños ' + label + ' ' + width).toEqual([]);
    };
    await check('respuestas');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      await page.getByLabel('Pregunta de prueba').fill('¿Cuánto demora el envío a Bogotá?');
      await page.getByRole('button', { name: 'Probar' }).click();
      await expect(page.locator('[data-ask-result]')).toContainText('Fuente');
      fs.writeFileSync(path.join(shots, 'ADM03-respuestas-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await goGaps(page);
    await check('preguntas');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM03-preguntas-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await gapOf(page, 10).getByRole('button', { name: /Crear entrada/ }).click();
    await check('editor');
    const box = await page.getByRole('dialog').boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(width);
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      await field(page, 'Título').fill('Tiempos de envío por ciudad');
      await field(page, 'Respuesta').fill('Bogotá 1 a 3 días; otras ciudades 3 a 6.');
      fs.writeFileSync(path.join(shots, 'ADM03-editor-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
  }
});

// Contraste WCAG AA (4,5:1) del texto visible y habilitado, con el fondo efectivo de cada elemento.
test('contraste: el texto cumple 4,5:1 en listas, preguntas, editor, aviso y confirmación', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowOf(page, 1)).toBeVisible();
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
    document.querySelectorAll('.bsc-knowledge h2, .bsc-knowledge h3, .bsc-knowledge h4, .bsc-knowledge p, .bsc-knowledge li, .bsc-knowledge label, .bsc-knowledge small, .bsc-knowledge span, .bsc-knowledge select, .bsc-knowledge input, .bsc-knowledge textarea, .bsc-knowledge button, .bsc-knowledge summary, .bsc-knowledge dt, .bsc-knowledge dd, .bsc-knowledge time, .bsc-knowledge [role="tab"]').forEach(el => {
      if (el.disabled || el.closest('[hidden]') || !el.getClientRects().length) return;
      if (!/^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) && !Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) return;
      const fg = parse(getComputedStyle(el).color), bg = background(el);
      const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);
      const ratio = (a + 0.05) / (b + 0.05);
      if (ratio < 4.5) failures.push(el.tagName + ' ' + (el.textContent || el.value || '').trim().slice(0, 30) + ' ' + ratio.toFixed(2));
    });
    return failures;
  });
  expect(await measure(), 'respuestas').toEqual([]);
  await page.getByLabel('Pregunta de prueba').fill('¿Cuánto demora el envío a Bogotá?');
  await page.getByRole('button', { name: 'Probar' }).click();
  await expect(page.locator('[data-ask-result]')).toContainText('Fuente');
  expect(await measure(), 'resultado de la prueba').toEqual([]);
  await goGaps(page);
  expect(await measure(), 'preguntas').toEqual([]);
  await page.getByLabel('Mostrar preguntas').selectOption('all');
  await expect(gapOf(page, 14)).toBeVisible();
  expect(await measure(), 'todas las preguntas').toEqual([]);
  await gapOf(page, 10).getByRole('button', { name: /Crear entrada/ }).click();
  expect(await measure(), 'editor').toEqual([]);
  await write(page, { title: 'Mi título', body: 'Mi texto', source: '' });
  Object.assign(state.entries, state.entries);
  state.fail = 503; state.failOn = 'POST knowledge';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toBeVisible();
  expect(await measure(), 'aviso del editor').toEqual([]);
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await expect(editor(page).getByRole('alert')).toBeVisible();
  await write(page, { source: 'Guía' });
  await editor(page).getByRole('button', { name: 'Publicar' }).click();
  await expect(confirmBox(page)).toBeVisible();
  expect(await measure(), 'confirmación').toEqual([]);
});

// ---- Ronda 2 ----
test('403 al borrar y al descartar avisa sin bloquear la pantalla', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.fail = 403; state.failOn = 'DELETE';
  await rowOf(page, 2).getByRole('button', { name: /Borrar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'Sin permiso para borrar' })).toBeVisible();
  await expect(rowOf(page, 2)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Nueva entrada' })).toBeVisible();
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await goGaps(page);
  state.fail = 403; state.failOn = 'POST knowledge/unanswered';
  await gapOf(page, 12).getByRole('button', { name: /Descartar/ }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('alert').filter({ hasText: 'Sin permiso para descartar' })).toBeVisible();
  await expect(gapOf(page, 12)).toBeVisible();
  await expect(tab(page, 'Respuestas')).toBeVisible();
});

test('sesión vencida con el editor abierto: queda en solo lectura con el texto para copiar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Texto que no quiero perder', body: 'Respuesta larga escrita a mano.', source: '' });
  state.fail = 401; state.failOn = 'POST knowledge';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page)).toBeVisible();
  await expect(editor(page).getByRole('alert')).toContainText('Sesión vencida');
  await expect(editor(page).getByRole('alert')).toContainText('copiarlo');
  await expect(field(page, 'Título')).toHaveValue('Texto que no quiero perder');
  await expect(field(page, 'Respuesta')).toHaveValue('Respuesta larga escrita a mano.');
  await expect(field(page, 'Título')).toHaveJSProperty('readOnly', true);
  await expect(field(page, 'Respuesta')).toHaveJSProperty('readOnly', true);
  await expect(editor(page).getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
  await expect(editor(page).getByRole('button', { name: 'Publicar' })).toBeDisabled();
  await expect(page.locator('[data-main]')).toBeHidden();
  // El texto se puede seleccionar.
  await field(page, 'Respuesta').focus();
  await page.keyboard.press('Control+A');
  expect(await page.evaluate(() => { const el = document.activeElement; return el.value.slice(el.selectionStart, el.selectionEnd); })).toBe('Respuesta larga escrita a mano.');
  expect(writes(state)).toHaveLength(1);
  // Cerrar sigue pidiendo confirmar porque hay texto sin guardar.
  await editor(page).getByRole('button', { name: 'Cancelar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('filtros de vigencia: vigentes hoy y vencidas', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByLabel('Filtrar por estado').selectOption('live');
  await expect(page.locator('[data-entries] li')).toHaveCount(1);
  await expect(rowOf(page, 1)).toBeVisible();
  expect(state.calls.filter(c => c.endpoint === 'knowledge').pop().query.stage).toBe('live');
  await page.getByLabel('Filtrar por estado').selectOption('expired');
  await expect(page.locator('[data-entries] li')).toHaveCount(1);
  await expect(rowOf(page, 3)).toContainText('Vencida');
  expect(state.calls.filter(c => c.endpoint === 'knowledge').pop().query.stage).toBe('expired');
});

test('preguntas: página siguiente con el cursor como posición', async ({ page }) => {
  const many = { gaps: Array.from({ length: 30 }, (_, i) => ({ ...gaps()[0], id: i + 1, sample: 'Pregunta ' + (i + 1), hits: 100 - i })) };
  await mount(page, many);
  await goGaps(page);
  await expect(page.locator('[data-gaps] li')).toHaveCount(25);
  await page.getByRole('button', { name: 'Cargar más preguntas' }).click();
  await expect(page.locator('[data-gaps] li')).toHaveCount(30);
  expect(many.calls.filter(c => c.endpoint === 'knowledge/unanswered').pop().query.cursor).toBe('25');
  await expect(page.getByRole('button', { name: 'Cargar más preguntas' })).toBeHidden();
});

test('un 400 del servidor se muestra sin perder el texto; corregir envía otra clave', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await write(page, { title: 'Título corregido', until: '2027-01-31' });
  state.fail = 400; state.failOn = 'POST knowledge/2';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('rechazó');
  await expect(editor(page).getByRole('alert').getByRole('button', { name: 'Reintentar' })).toHaveCount(0);
  await expect(field(page, 'Título')).toHaveValue('Título corregido');
  await expect(field(page, 'Vigente hasta')).toHaveValue('2027-01-31');
  await write(page, { body: 'Texto corregido' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  const [first, second] = writes(state);
  expect(second.key).not.toBe(first.key);
  // La vigencia invertida se avisa antes de enviar.
  await rowOf(page, 2).getByRole('button', { name: /Editar/ }).click();
  await write(page, { from: '2027-02-01', until: '2027-01-01' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('anterior');
  await expect(field(page, 'Vigente hasta')).toBeFocused();
  expect(writes(state)).toHaveLength(2);
});

test('los paneles de pestañas entran en el orden de Tab', async ({ page }) => {
  await mount(page, {});
  await expect(page.locator('[data-panel="entries"]')).toHaveAttribute('tabindex', '0');
  await expect(page.locator('[data-panel="gaps"]')).toHaveAttribute('tabindex', '0');
});

test('crear: la clave se fija en el primer fallo y se reutiliza aunque se edite el texto', async ({ page }) => {
  // El servidor guardó pero la respuesta se perdió. Con el mismo texto, el reintento devuelve lo guardado y no duplica.
  const same = {};
  await mount(page, same);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Igual', body: 'Texto igual.', source: '' });
  same.lose = 1;
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('No se pudo guardar');
  await editor(page).getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(same)[1].key).toBe(writes(same)[0].key);
  expect(same.entries.filter(e => e.id >= 100)).toHaveLength(1);
  // Con el texto editado, el servidor responde 409 a la misma clave: no se reenvía solo y no se pierde el texto.
  const lost = {};
  await mount(page, lost);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Primera redacción', body: 'Texto uno.', source: '' });
  lost.lose = 1;
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('No se pudo guardar');
  await write(page, { title: 'Segunda redacción' });
  await editor(page).getByRole('button', { name: 'Reintentar' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'Un intento anterior pudo haberse guardado con otro texto. Revisa la lista antes de guardar de nuevo' });
  await expect(notice).toBeVisible();
  await expect(notice).not.toContainText('máximo');
  await expect(field(page, 'Título')).toHaveValue('Segunda redacción');
  const [a, b] = writes(lost);
  expect(b.key).toBe(a.key);
  expect(writes(lost)).toHaveLength(2);
  // Guardar de nuevo sin pulsar el botón sigue siendo el mismo intento y vuelve a dar 409.
  const lists = () => lost.calls.filter(c => c.endpoint === 'knowledge' && c.method === 'GET').length;
  const before = lists();
  await notice.getByRole('button', { name: 'Guardar como nuevo intento' }).click();
  // El botón no reenvía: libera la clave y recarga la lista, donde ya está la primera redacción.
  expect(writes(lost)).toHaveLength(2);
  await expect.poll(lists).toBeGreaterThan(before);
  await expect(page.locator('[data-entries] li h4', { hasText: 'Primera redacción' })).toHaveCount(1);
  await expect(field(page, 'Título')).toHaveValue('Segunda redacción');
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(lost)[2].key).not.toBe(a.key);
  expect(lost.entries.filter(e => e.id >= 100).map(e => e.title)).toEqual(['Primera redacción', 'Segunda redacción']);
  await expect(page.locator('[data-entries] li h4', { hasText: 'Primera redacción' })).toHaveCount(1);
  // El servidor no guardó nada: con la misma clave se guarda lo editado.
  const down = {};
  await mount(page, down);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Antes', body: 'Texto.', source: '' });
  down.fail = 503; down.failOn = 'POST knowledge';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('No se pudo guardar');
  await write(page, { title: 'Después' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  const [c, d] = writes(down);
  expect(d.key).toBe(c.key);
  expect(d.body.title).toBe('Después');
  // Un 4xx cierra el intento: la siguiente creación usa otra clave.
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Otra', body: 'Texto.', source: '' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(page.locator('[data-status]')).toContainText('Borrador guardado');
  expect(writes(down)[2].key).not.toBe(d.key);
});

test('crear: el 409 por el tope de 500 entradas conserva su mensaje', async ({ page }) => {
  const state = { entries: Array.from({ length: 500 }, (_, i) => ({ ...entries()[0], id: i + 1, title: 'Entrada ' + (i + 1) })) };
  await mount(page, state);
  await page.getByRole('button', { name: 'Nueva entrada' }).click();
  await write(page, { title: 'Una más', body: 'Texto.', source: '' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert');
  await expect(notice).toContainText('máximo de 500 entradas');
  await expect(notice).not.toContainText('Un intento anterior');
  await expect(notice.getByRole('button', { name: 'Guardar como nuevo intento' })).toHaveCount(0);
  await expect(field(page, 'Título')).toHaveValue('Una más');
});
