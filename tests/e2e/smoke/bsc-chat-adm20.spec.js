const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM20_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  ajustes: {
    'bsc-chat-channels': { slug: 'bsc-chat-channels', label: 'Activación de canales', section: 'ajustes' },
    'bsc-chat-providers': { slug: 'bsc-chat-providers', label: 'Proveedores', section: 'ajustes' }
  }
};
const IDS = ['deepseek', 'openai', 'anthropic', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify'];
const NAMES = {
  deepseek: 'BSC_CHAT_DEEPSEEK_KEY', openai: 'BSC_CHAT_OPENAI_KEY', anthropic: 'BSC_CHAT_ANTHROPIC_KEY', gemini: 'BSC_CHAT_GEMINI_KEY',
  transcriber: 'BSC_CHAT_TRANSCRIBER_KEY', meta_token: 'BSC_CHAT_META_TOKEN', meta_app: 'BSC_CHAT_META_APP_SECRET', meta_verify: 'BSC_CHAT_META_VERIFY_TOKEN'
};
const CONNECTED = ['deepseek', 'transcriber', 'meta_token', 'meta_app', 'meta_verify'];
const LABELS = { deepseek: 'DeepSeek', openai: 'OpenAI', anthropic: 'Anthropic', gemini: 'Gemini', transcriber: 'Transcripción de voz', meta_token: 'Meta · token de acceso', meta_app: 'Meta · secreto de la aplicación', meta_verify: 'Meta · token de verificación' };
// Valores de ensayo: ninguno es una credencial real. Cada uno lleva una marca única para buscarlo en el DOM, en la red y en el almacenamiento.
const SECRET = 'sk-adm20-DEEPSEEK-ensayo-9f3a1c27';
const OTHER = 'sk-adm20-OPENAI-ensayo-77b0d4e1';
const MARKS = [SECRET, OTHER, 'ensayo-9f3a1c27', 'ensayo-77b0d4e1'];
const AT = '2026-12-19T15:30:00Z';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

// Renderiza la vista PHP real con un WordPress mínimo. `allowed` es el permiso `manage_options`.
function render(allowed = true) {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return $c !== 'manage_options' || $GLOBALS['allowed']; }
    $GLOBALS['allowed'] = $argv[3] === '1';
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce'; $mode = 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/providers.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV), allowed ? '1' : '0'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function row(id, patch = {}) {
  return { id, name: NAMES[id], configured: false, last4: null, source: 'none', updated_at: null, writable: true, connected: CONNECTED.includes(id), ...patch };
}
function snapshot(over = {}) {
  const file = { path: '/srv/bsc/bsc-chat.env', writable: true, reason: null, ...(over.file || {}) };
  const rows = IDS.map(id => {
    const mine = (over.rows || {})[id] || {};
    const base = row(id, mine);
    if (!file.writable && base.source !== 'env' && base.source !== 'constant') base.writable = false;
    return base;
  });
  return {
    providers: rows,
    encryption: { name: 'BSC_CHAT_ENCRYPTION_KEY', configured: true, source: 'env', updated_at: null, usable: true, can_generate: false, ...(over.encryption || {}) },
    file
  };
}

// Servidor sintético con estado. Nunca guarda un valor: solo lo que el servidor real devuelve (existe, origen, final y fecha).
async function mount(page, state = {}, options = {}) {
  state.calls = state.calls || [];
  state.bodies = state.bodies || [];
  state.data = state.data || snapshot();
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const call = { endpoint, method: req.method(), post: req.postData(), nonce: req.headers()['x-wp-nonce'], key: req.headers()['idempotency-key'], type: req.headers()['content-type'] };
    state.calls.push(call);
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const fail = state.fail && state.fail[req.method() + ' ' + endpoint];
    if (state.fail && state.fail['*'] && !fail) { const status = state.fail['*']; if (!state.sticky) delete state.fail['*']; state.bodies.push('{}'); return route.fulfill({ status, json: {} }); }
    if (fail === 'abort') { delete state.fail[req.method() + ' ' + endpoint]; return route.abort('failed'); }
    if (fail) { if (!state.sticky) delete state.fail[req.method() + ' ' + endpoint]; state.bodies.push('{}'); return route.fulfill({ status: fail, json: {} }); }
    const d = state.data;
    const reply = (status, body) => { const text = JSON.stringify(body); state.bodies.push(text); return route.fulfill({ status, contentType: 'application/json', body: text }); };
    if (endpoint === 'providers' && req.method() === 'GET') return reply(200, d);
    const match = /^providers\/([a-z_]+)$/.exec(endpoint || '');
    if (match && req.method() === 'PUT') {
      const item = d.providers.find(p => p.id === match[1]);
      const value = JSON.parse(req.postData()).value;
      if (!item || item.source === 'env' || item.source === 'constant') return reply(409, {});
      Object.assign(item, { configured: true, source: 'file', last4: value.length >= 12 ? value.slice(-4) : null, updated_at: AT, writable: true });
      return reply(200, d);
    }
    if (match && req.method() === 'DELETE') {
      const item = d.providers.find(p => p.id === match[1]);
      if (!item || item.source === 'env' || item.source === 'constant') return reply(409, {});
      Object.assign(item, { configured: false, source: 'none', last4: null, updated_at: null });
      return reply(200, d);
    }
    if (endpoint === 'providers/encryption/generate' && req.method() === 'POST') {
      if (d.encryption.configured) return reply(409, {});
      Object.assign(d.encryption, { configured: true, source: 'file', updated_at: AT, usable: true, can_generate: false });
      return reply(200, d);
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.allowed !== false));
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/providers.css') });
  for (const file of ['api.js', 'providers.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const item = (page, id) => page.locator('[data-provider="' + id + '"]');
const status = page => page.locator('[data-status]');
const notice = page => page.locator('[data-notice]');
const field = (page, id) => item(page, id).locator('[data-input]');
const save = (page, id) => item(page, id).locator('[data-save]');

async function fillAndSave(page, id, value) {
  await field(page, id).fill(value);
  await save(page, id).click();
}
// Ninguna clave de ensayo puede estar en el DOM, en la red, en el almacenamiento ni en el título.
async function noLeaks(page, state) {
  const html = await page.content();
  const stored = await page.evaluate(() => JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage), document.cookie, document.title]));
  const inputs = await page.evaluate(() => Array.from(document.querySelectorAll('input')).map(el => el.value));
  for (const mark of MARKS) {
    expect(html, 'DOM ' + mark).not.toContain(mark);
    expect(stored, 'almacenamiento ' + mark).not.toContain(mark);
    expect((state.bodies || []).join('\n'), 'respuestas ' + mark).not.toContain(mark);
    expect(inputs.join('|'), 'campos ' + mark).not.toContain(mark);
  }
}

test('carga: muestra "Cargando", luego los ocho proveedores con su estado en texto y la navegación en Ajustes', async ({ page }) => {
  const state = { delay: 400 };
  await mount(page, state);
  await expect(page.locator('[data-load-text]')).toHaveText('Cargando los proveedores…');
  await expect(item(page, 'deepseek')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Proveedores', level: 2 })).toBeVisible();
  await expect(page.locator('[data-providers] > li')).toHaveCount(8);
  for (const id of IDS) {
    await expect(item(page, id).getByRole('heading', { level: 3 })).toHaveText(LABELS[id]);
    await expect(item(page, id).locator('code').first()).toHaveText(NAMES[id]);
    await expect(item(page, id).locator('[data-state-text]')).toHaveText('Sin configurar');
  }
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Ajustes' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.bsc-providers__hint').first()).toContainText('nunca muestra una clave guardada');
  await expect(page.locator('.bsc-providers__hint').first()).toContainText('no enciende nada');
  await expect(page.locator('[data-file-state]')).toHaveText('El archivo se puede escribir desde aquí.');
  expect(state.calls.map(c => c.method + ' ' + c.endpoint)).toEqual(['GET providers']);
  expect(state.calls[0].nonce).toBe('fixture-nonce');
});

test('guardar: el campo es de contraseña sin autocompletar, la clave viaja una vez y el campo queda vacío', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const input = field(page, 'deepseek');
  await expect(input).toHaveAttribute('type', 'password');
  await expect(input).toHaveAttribute('autocomplete', 'new-password');
  await expect(page.getByLabel('Clave de DeepSeek')).toBeVisible();
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(status(page)).toHaveText('Clave de DeepSeek guardada.');
  await expect(item(page, 'deepseek').locator('[data-state-text]')).toHaveText(new RegExp('^Configurada · termina en ••••' + SECRET.slice(-4) + ' · origen: archivo de entorno · actualizada el 19 de dic de 2026, 10:30\\s+a\\.\\s+m\\.$'));
  await expect(item(page, 'deepseek')).toHaveAttribute('data-state', 'configured');
  await expect(field(page, 'deepseek')).toHaveValue('');
  await expect(save(page, 'deepseek')).toHaveText('Reemplazar');
  await expect(page.getByLabel('Reemplazar la clave de DeepSeek')).toBeVisible();
  const put = state.calls.filter(c => c.method === 'PUT');
  expect(put).toHaveLength(1);
  expect(put[0].endpoint).toBe('providers/deepseek');
  expect(JSON.parse(put[0].post)).toEqual({ value: SECRET });
  expect(put[0].nonce).toBe('fixture-nonce');
  expect(put[0].key).toMatch(UUID);
  expect(put[0].type).toContain('application/json');
  await noLeaks(page, state);
});

test('un proveedor sin adaptador dice que la clave quedó guardada pero aún no tiene conexión', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(item(page, 'openai')).toContainText('Este proveedor aún no tiene conexión en el chat');
  await expect(item(page, 'deepseek')).not.toContainText('aún no tiene conexión');
  await fillAndSave(page, 'openai', OTHER);
  await expect(status(page)).toHaveText('Clave de OpenAI guardada. Guardada; este proveedor aún no tiene conexión en el chat.');
  await expect(item(page, 'openai')).toContainText('Guardada; este proveedor aún no tiene conexión en el chat.');
  await noLeaks(page, state);
});

test('una clave del servidor es solo lectura: sin formulario ni borrado y con el origen en texto', async ({ page }) => {
  const state = { data: snapshot({ rows: { deepseek: { configured: true, source: 'env', last4: 'a1b2', writable: false }, gemini: { configured: true, source: 'constant', last4: 'c3d4', writable: false } } }) };
  await mount(page, state);
  for (const id of ['deepseek', 'gemini']) {
    await expect(item(page, id).locator('[data-state-text]')).toContainText('origen: definida en el servidor (solo lectura)');
    await expect(item(page, id)).toContainText('Para cambiarla hay que editar el entorno del servidor o wp-config.php');
    await expect(item(page, id).locator('input, button, form')).toHaveCount(0);
  }
  await expect(item(page, 'deepseek').locator('[data-state-text]')).toContainText('termina en ••••a1b2');
  await expect(item(page, 'openai').locator('input')).toHaveCount(1);
});

test('borrar pide confirmación en línea, se puede cancelar con el foco de vuelta y borra solo esa clave', async ({ page }) => {
  const state = { data: snapshot({ rows: { deepseek: { configured: true, source: 'file', last4: 'c27a', updated_at: AT }, anthropic: { configured: true, source: 'file', last4: '9z9z', updated_at: AT } } }) };
  await mount(page, state);
  const del = item(page, 'deepseek').getByRole('button', { name: 'Borrar' });
  await del.click();
  const ask = item(page, 'deepseek').getByRole('group', { name: 'Confirmar' });
  await expect(ask).toContainText('¿Borrar la clave de DeepSeek del archivo del servidor?');
  await expect(ask.getByRole('button', { name: 'Cancelar' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(ask).toHaveCount(0);
  await expect(del).toBeFocused();
  expect(state.calls.filter(c => c.method === 'DELETE')).toHaveLength(0);
  await del.click();
  await item(page, 'deepseek').getByRole('button', { name: 'Sí, borrar' }).click();
  await expect(status(page)).toHaveText('Clave de DeepSeek borrada.');
  await expect(item(page, 'deepseek').locator('[data-state-text]')).toHaveText('Sin configurar');
  await expect(item(page, 'anthropic').locator('[data-state-text]')).toContainText('Configurada');
  const calls = state.calls.filter(c => c.method === 'DELETE');
  expect(calls).toHaveLength(1);
  expect(calls[0].endpoint).toBe('providers/deepseek');
  expect(JSON.parse(calls[0].post)).toEqual({ confirm: true });
  expect(calls[0].key).toMatch(UUID);
});

test('archivo no escribible: dice por qué, ofrece la línea NOMBRE= y dónde ponerla, y no muestra formularios', async ({ page }) => {
  const state = { data: snapshot({ file: { writable: false, reason: 'not_writable', path: '/srv/bsc/bsc-chat.env' }, encryption: { configured: false, source: 'none', can_generate: false } }) };
  await mount(page, state);
  await expect(page.locator('[data-file-state]')).toContainText('no se puede escribir desde aquí');
  await expect(page.locator('[data-file-state]')).toContainText('El servidor no puede escribir en el archivo o en su carpeta.');
  await expect(page.locator('[data-file-manual]')).toContainText('/srv/bsc/bsc-chat.env');
  await expect(item(page, 'deepseek').locator('code')).toHaveText([NAMES.deepseek, '/srv/bsc/bsc-chat.env', NAMES.deepseek + '=']);
  await expect(item(page, 'deepseek')).toContainText('Agrega esta línea al archivo del servidor (/srv/bsc/bsc-chat.env)');
  await expect(page.locator('[data-providers] input, [data-providers] button')).toHaveCount(0);
  await expect(page.locator('[data-encryption-body]')).toContainText('BSC_CHAT_ENCRYPTION_KEY=');
  await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
});

test('rutas rechazadas: la causa se dice en texto', async ({ page }) => {
  for (const [reason, text] of [['default_inside_web_root', 'Define BSC_CHAT_ENV_FILE'], ['unreadable', 'El archivo de claves no se puede leer; revísalo en el servidor.'], ['inside_web_root', 'dentro de la carpeta pública'], ['directory_missing', 'La carpeta del archivo no existe'], ['invalid_path', 'La ruta del archivo no es válida']]) {
    await mount(page, { data: snapshot({ file: { writable: false, reason, path: '/var/www/html/bsc-chat.env' } }) });
    await expect(page.locator('[data-file-state]')).toContainText(text);
  }
});

test('errores recuperables: formato, archivo, servidor y red se explican y el campo no conserva la clave', async ({ page }) => {
  const state = { fail: {} };
  await mount(page, state);
  // Formato inválido: ni siquiera sale una petición.
  await fillAndSave(page, 'deepseek', 'corta');
  await expect(notice(page)).toContainText('La clave no tiene un formato válido');
  await expect(field(page, 'deepseek')).toHaveValue('');
  expect(state.calls.filter(c => c.method === 'PUT')).toHaveLength(0);
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await expect(notice(page)).toBeHidden();
  // El servidor no puede escribir: se vuelve a leer el estado.
  state.fail['PUT providers/deepseek'] = 503;
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(notice(page)).toContainText('No se pudo escribir el archivo del servidor');
  await expect(field(page, 'deepseek')).toHaveValue('');
  await expect.poll(() => state.calls.filter(c => c.method === 'GET').length).toBe(2);
  await expect(item(page, 'deepseek').locator('[data-state-text]')).toHaveText('Sin configurar');
  // Conflicto: la clave pasó a ser del servidor.
  state.fail['PUT providers/deepseek'] = 409;
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(notice(page)).toContainText('ya la define el servidor, o ya existe');
  // Red caída y respuesta inválida del servidor.
  state.fail['PUT providers/deepseek'] = 'abort';
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(notice(page)).toContainText('No se pudo completar la acción');
  await expect(field(page, 'deepseek')).toHaveValue('');
  // Se puede reintentar y la acción vuelve a funcionar con otra clave de idempotencia.
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(status(page)).toHaveText('Clave de DeepSeek guardada.');
  const keys = state.calls.filter(c => c.method === 'PUT').map(c => c.key);
  expect(new Set(keys).size).toBe(keys.length);
  await noLeaks(page, state);
});

test('error al cargar: ofrece reintentar y luego muestra la lista', async ({ page }) => {
  const state = { fail: { 'GET providers': 503 } };
  await mount(page, state);
  await expect(page.locator('[data-load-text]')).toHaveText('No se pudo leer el estado de los proveedores.');
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(item(page, 'deepseek')).toBeVisible();
  await expect(status(page)).toHaveText('Lista actualizada.');
});

test('sesión vencida o permiso retirado: se quita todo y se explica, al cargar y al guardar', async ({ page }) => {
  await mount(page, { fail: { 'GET providers': 401 } });
  await expect(status(page)).toHaveText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
  await expect(page.locator('[data-main]')).toHaveCount(0);
  await mount(page, { fail: { 'GET providers': 403 } });
  await expect(status(page)).toHaveText('Tu permiso para administrar las claves fue retirado.');
  await expect(page.locator('input')).toHaveCount(0);
  // El permiso se retira con la pantalla abierta: al guardar desaparece todo y la clave no queda en el campo.
  const state = { fail: {} };
  await mount(page, state);
  state.fail['PUT providers/deepseek'] = 403;
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(status(page)).toHaveText('Tu permiso para administrar las claves fue retirado.');
  await expect(page.locator('[data-main]')).toHaveCount(0);
  await noLeaks(page, state);
  // La sesión vence con la pantalla abierta: al guardar se explica y se quita todo.
  const expired = { fail: {} };
  await mount(page, expired);
  expired.fail['PUT providers/deepseek'] = 401;
  await fillAndSave(page, 'deepseek', SECRET);
  await expect(status(page)).toHaveText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
  await noLeaks(page, expired);
});

test('doble clic: una sola petición mientras la primera sigue en curso', async ({ page }) => {
  const state = { delay: 300 };
  await mount(page, state);
  await expect(item(page, 'deepseek')).toBeVisible();
  await field(page, 'deepseek').fill(SECRET);
  const button = save(page, 'deepseek');
  await button.dblclick();
  await expect(status(page)).toHaveText('Clave de DeepSeek guardada.');
  expect(state.calls.filter(c => c.method === 'PUT')).toHaveLength(1);
});

test('teclado: Tab llega al campo, Enter guarda y el foco queda en el campo vacío', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(item(page, 'deepseek')).toBeVisible();
  const input = field(page, 'deepseek');
  await input.focus();
  expect(await input.evaluate(el => getComputedStyle(el).outlineWidth)).toBe('2px');
  await page.keyboard.type(SECRET);
  await page.keyboard.press('Enter');
  await expect(status(page)).toHaveText('Clave de DeepSeek guardada.');
  await expect(field(page, 'deepseek')).toBeFocused();
  await expect(field(page, 'deepseek')).toHaveValue('');
  // El orden de Tab recorre campo, guardar y borrar de cada proveedor, y cada control tiene nombre accesible.
  await page.keyboard.press('Tab');
  await expect(save(page, 'deepseek')).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(item(page, 'deepseek').getByRole('button', { name: 'Borrar' })).toBeFocused();
  expect(await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-providers button, .bsc-providers select, .bsc-providers input')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length)).toBe(0);
  expect(await page.locator('[style]').count()).toBe(0);
  await expect(page.getByRole('list', { name: 'Proveedores' })).toBeVisible();
});

test('clave de cifrado presente: solo lectura, sin campo ni botón, con la razón en texto', async ({ page }) => {
  await mount(page, {});
  const box = page.locator('[data-encryption-body]');
  await expect(box.locator('code')).toHaveText('BSC_CHAT_ENCRYPTION_KEY');
  await expect(page.locator('[data-encryption-state]')).toHaveText('Configurada · origen: definida en el servidor (solo lectura)');
  await expect(box).toContainText('cambiarla deja ilegibles los datos que ya están cifrados');
  await expect(box.locator('input, button')).toHaveCount(0);
});

test('clave de cifrado ausente: se genera una sola vez, con confirmación, y nunca se muestra', async ({ page }) => {
  const state = { data: snapshot({ encryption: { configured: false, source: 'none', can_generate: true } }) };
  await mount(page, state);
  await expect(page.locator('[data-encryption-state]')).toHaveText('Sin configurar');
  await page.getByRole('button', { name: 'Generar clave' }).click();
  const ask = page.getByRole('group', { name: 'Confirmar' });
  await expect(ask).toContainText('clave aleatoria de 32 bytes');
  await expect(ask).toContainText('Solo se puede hacer una vez y no se muestra');
  await ask.getByRole('button', { name: 'Cancelar' }).click();
  await expect(page.getByRole('button', { name: 'Generar clave' })).toBeFocused();
  expect(state.calls.filter(c => c.method === 'POST')).toHaveLength(0);
  await page.getByRole('button', { name: 'Generar clave' }).click();
  await page.getByRole('button', { name: 'Sí, generar' }).click();
  await expect(status(page)).toContainText('Clave de cifrado generada. No se muestra');
  await expect(page.locator('[data-encryption-state]')).toContainText('Configurada · origen: archivo de entorno');
  await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
  const posts = state.calls.filter(c => c.method === 'POST');
  expect(posts).toHaveLength(1);
  expect(posts[0].endpoint).toBe('providers/encryption/generate');
  expect(JSON.parse(posts[0].post)).toEqual({ confirm: true });
  expect(posts[0].key).toMatch(UUID);
});

test('clave de cifrado: si otra persona la generó antes, se informa y se vuelve a leer sin reemplazar nada', async ({ page }) => {
  const state = { data: snapshot({ encryption: { configured: false, source: 'none', can_generate: true } }), fail: { 'POST providers/encryption/generate': 409 } };
  await mount(page, state);
  await page.getByRole('button', { name: 'Generar clave' }).click();
  await page.getByRole('button', { name: 'Sí, generar' }).click();
  await expect(notice(page)).toContainText('ya existe');
  await expect.poll(() => state.calls.filter(c => c.method === 'GET').length).toBe(2);
});

test('clave de cifrado presente pero inutilizable: se advierte y no se ofrece reemplazarla', async ({ page }) => {
  await mount(page, { data: snapshot({ encryption: { configured: true, source: 'file', usable: false, can_generate: false } }) });
  await expect(page.locator('[data-encryption-state]')).toContainText('con forma incorrecta');
  await expect(page.locator('[data-encryption-body]')).toContainText('Corrígela en el servidor: desde aquí no se reemplaza');
  await expect(page.locator('[data-encryption-body]').locator('input, button')).toHaveCount(0);
});

test('archivo ilegible: lo dice, no ofrece generar y no muestra formularios', async ({ page }) => {
  await mount(page, { data: snapshot({ file: { writable: false, reason: 'unreadable', path: '/srv/bsc/bsc-chat.env' }, encryption: { configured: false, source: 'none', usable: true, lost: false, mismatch: false, can_generate: false } }) });
  await expect(page.locator('[data-file-state]')).toContainText('El archivo de claves no se puede leer; revísalo en el servidor.');
  await expect(page.locator('[data-providers] input, [data-providers] button')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
});

test('clave de cifrado perdida: pide restaurarla desde la copia segura y no ofrece generar otra', async ({ page }) => {
  await mount(page, { data: snapshot({ encryption: { configured: false, source: 'none', usable: true, lost: true, mismatch: false, can_generate: false } }) });
  await expect(page.locator('[data-encryption-body]')).toContainText('Faltan las claves de cifrado de esta instalación. Restaura BSC_CHAT_ENCRYPTION_KEY desde tu copia segura; generar otra dejaría ilegibles los datos.');
  await expect(page.getByRole('button', { name: 'Generar clave' })).toHaveCount(0);
});

test('clave de cifrado que no coincide: avisa y no ofrece cambiarla', async ({ page }) => {
  await mount(page, { data: snapshot({ encryption: { configured: true, source: 'env', usable: true, lost: false, mismatch: true, can_generate: false } }) });
  await expect(page.locator('[data-encryption-body]')).toContainText('La clave de cifrado no coincide con la de esta instalación');
  await expect(page.locator('[data-encryption-body]').locator('input, button')).toHaveCount(0);
});

test('ayuda de copias: UpdraftPlus y la clave de cifrado aparte', async ({ page }) => {
  await mount(page);
  const help = page.locator('.bsc-providers__backup');
  await help.locator('summary').click();
  await expect(help).toContainText('UpdraftPlus no lo copia por omisión');
  await expect(help).toContainText('No agregues la carpeta madre');
  await expect(help).toContainText('Guarda la clave de cifrado aparte');
});

test('sin manage_options no se monta nada: ni nonce ni dirección de la API llegan al navegador', async ({ page }) => {
  const state = {};
  await mount(page, state, { allowed: false });
  await expect(page.locator('.bsc-home__status')).toContainText('Solo quien administra el sitio');
  const html = await page.content();
  expect(html).not.toContain('fixture-nonce');
  expect(html).not.toContain('example.invalid');
  expect(await page.locator('[data-bsc-providers]').count()).toBe(0);
  await expect(page.locator('input')).toHaveCount(0);
  expect(state.calls).toEqual([]);
});

test('los datos del servidor se pintan como texto, nunca como HTML', async ({ page }) => {
  const evil = '<img src=x onerror="window.pwned=1">';
  const data = snapshot({ file: { path: evil } });
  data.providers[0].name = evil;
  data.providers[0].last4 = '<b>x</b>';
  data.providers[0].configured = true;
  data.providers[0].source = 'file';
  data.providers[0].updated_at = '<b>ayer</b>';
  await mount(page, { data });
  await expect(item(page, 'deepseek')).toContainText(evil);
  expect(await page.locator('img, b').evaluateAll(list => list.filter(el => !el.closest('head')).length)).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
});

test('sin desbordamiento a 320, 390, 768 y 1366 px, objetivos de 44 px y capturas', async ({ page }, info) => {
  const scenarios = {
    vacio: snapshot({ encryption: { configured: false, source: 'none', can_generate: true } }),
    configurado: snapshot({ rows: { deepseek: { configured: true, source: 'env', last4: 'a1b2', writable: false }, openai: { configured: true, source: 'file', last4: '77b0', updated_at: AT }, meta_token: { configured: true, source: 'file', last4: 'ZZZZ', updated_at: AT } } }),
    'sin-escritura': snapshot({ file: { writable: false, reason: 'inside_web_root', path: '/srv/sitio/wp/bsc-chat.env' }, encryption: { configured: false, source: 'none', can_generate: false } })
  };
  for (const width of [320, 390, 768, 1366]) {
    for (const [name, data] of Object.entries(scenarios)) {
      await mount(page, { data: JSON.parse(JSON.stringify(data)) }, { viewport: { width, height: 900 } });
      await expect(item(page, 'deepseek')).toBeVisible();
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, name + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-providers button, .bsc-providers input')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(el => el.textContent.trim() || el.type));
      expect(small, 'objetivos pequeños ' + name + ' ' + width).toEqual([]);
      if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
        fs.writeFileSync(path.join(shots, 'ADM20-' + name + '-' + width + '.png'), await page.screenshot({ fullPage: true }));
      }
    }
  }
  // Un nombre larguísimo no rompe la tarjeta.
  const long = snapshot();
  long.providers[0].name = 'BSC_CHAT_' + 'X'.repeat(160);
  await mount(page, { data: long }, { viewport: { width: 320, height: 900 } });
  await expect(item(page, 'deepseek')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
});

test('capturas de estados: guardado, confirmación de borrado, error y generación', async ({ page }, info) => {
  test.skip(!shots || info.project.name !== 'desktop', 'Solo con BSC_ADM20_SHOTS y en escritorio.');
  for (const width of [390, 1366]) {
    const state = { data: snapshot({ rows: { deepseek: { configured: true, source: 'env', last4: 'a1b2', writable: false } }, encryption: { configured: false, source: 'none', can_generate: true } }), fail: {} };
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(item(page, 'openai')).toBeVisible();
    await fillAndSave(page, 'openai', OTHER);
    await expect(status(page)).toContainText('guardada');
    fs.writeFileSync(path.join(shots, 'ADM20-exito-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await item(page, 'openai').getByRole('button', { name: 'Borrar' }).click();
    fs.writeFileSync(path.join(shots, 'ADM20-confirmar-borrado-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await item(page, 'openai').getByRole('button', { name: 'Cancelar' }).click();
    state.fail['PUT providers/anthropic'] = 503;
    await fillAndSave(page, 'anthropic', SECRET);
    await expect(notice(page)).toBeVisible();
    fs.writeFileSync(path.join(shots, 'ADM20-error-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await page.getByRole('button', { name: 'Generar clave' }).click();
    fs.writeFileSync(path.join(shots, 'ADM20-generar-' + width + '.png'), await page.screenshot({ fullPage: true }));
  }
  await mount(page, { fail: { 'GET providers': 403 } });
  await expect(status(page)).toContainText('retirado');
  fs.writeFileSync(path.join(shots, 'ADM20-permiso-retirado-1366.png'), await page.screenshot({ fullPage: true }));
  await mount(page, {}, { allowed: false });
  fs.writeFileSync(path.join(shots, 'ADM20-sin-permiso-1366.png'), await page.screenshot({ fullPage: true }));
  await mount(page, { delay: 4000 });
  fs.writeFileSync(path.join(shots, 'ADM20-cargando-1366.png'), await page.screenshot({ fullPage: true }));
});
