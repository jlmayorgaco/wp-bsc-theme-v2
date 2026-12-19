const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM06_SHOTS || '';

// PHP de Local no trae mbstring activo: se carga desde su carpeta ext si hace falta, como hace tools/chat-test.sh.
function phpArgs() {
  const has = spawnSync(php, ['-r', 'echo extension_loaded("mbstring") ? "1" : "0";'], { encoding: 'utf8' });
  const ext = path.join(path.dirname(php), 'ext');
  return has.stdout === '1' || !fs.existsSync(ext) ? [] : ['-d', 'extension_dir=' + ext, '-d', 'extension=mbstring'];
}

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  asistente: {
    'bsc-chat-assistant': { slug: 'bsc-chat-assistant', label: 'Asistente', section: 'asistente' },
    'bsc-chat-playground': { slug: 'bsc-chat-playground', label: 'Campo de pruebas', section: 'asistente' }
  }
};

function render(simulate = true) {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return true; }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce';
    $mode = $argv[3] === '1' ? 'simulation' : 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/playground.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV), simulate ? '1' : '0'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// ---- Servidor sintético con el contrato de ADM06 ----
const STATE = (over = {}) => ({
  simulate: true,
  editions: {
    personality: { published: { version: 2 }, draft: { version: 3 } },
    guides: { published: { items: 2 }, draft: { items: 3 } }
  },
  corpus: { total: 8 },
  ...over
});

function explanation(body, over = {}) {
  return {
    intent: { key: 'stock', label: 'Precio y stock', origin: 'local', origin_label: 'Reglas locales' },
    autonomy: { level: 'drafted', label: 'Automático redactado', effect: 'El asistente redacta y envía la respuesta sin esperar a una asesora.', locked: false },
    tools: [{ name: 'catalog', label: 'Catálogo' }],
    sources: [{ kind: 'product', title: 'Espuma Calmante', origin: 'Catálogo de la tienda', source: null }],
    guards: [],
    cost: { minor: 27, currency: 'COP', calls: 2, input_tokens: 200, output_tokens: 40, complete: true },
    outcome: { status: 'reply', route: 'reply' },
    editions: {
      personality: { edition: body.personality, version: body.personality === 'draft' ? 3 : 2 },
      guides: { edition: body.guides, version: null }
    },
    ...over
  };
}

const guardEntry = (code, label, reason, extra = {}) => ({ code, label, reason, discarded: null, violations: [], ...extra });
const HANDOFF = 'Voy a pedirle al equipo de BSC que te ayude por aquí.';

function turn(body, state) {
  const text = body.text.toLowerCase();
  if (state.turn) return state.turn(body);
  if (/embaraz|reacci[oó]n/.test(text)) {
    return {
      reply: { status: 'handoff', text: HANDOFF },
      explanation: explanation(body, {
        intent: { key: 'explore', label: 'Asesoría de rutina', origin: 'classifier', origin_label: 'Clasificador simulado' },
        autonomy: { level: 'suggest', label: 'Sugerencia a la asesora', effect: 'El asistente redacta una sugerencia y una asesora decide si la envía.', locked: false },
        tools: [], sources: [],
        guards: [guardEntry('sensitive', 'Tema sensible', 'Salud, medicación, embarazo o menores. Eso lo atiende una asesora; el modelo no lo ve.')],
        cost: { minor: null, currency: 'COP', calls: 0, input_tokens: 0, output_tokens: 0, complete: true },
        outcome: { status: 'handoff', route: 'handoff' }
      })
    };
  }
  if (/asesora|persona|humano/.test(text)) {
    return {
      reply: { status: 'handoff', text: HANDOFF },
      explanation: explanation(body, {
        intent: { key: null, label: 'Sin clasificar', origin: 'escape_hatch', origin_label: 'Salida a asesora' },
        autonomy: { level: 'suggest', label: 'Sugerencia a la asesora', effect: 'No hubo intención que evaluar: la salida a una asesora no depende del nivel.', locked: true },
        tools: [], sources: [],
        guards: [guardEntry('escape_hatch', 'Salida a una asesora', 'Pidió hablar con una persona del equipo. Se deriva sin insistir y sin llamar al modelo.')],
        cost: { minor: null, currency: 'COP', calls: 0, input_tokens: 0, output_tokens: 0, complete: true },
        outcome: { status: 'handoff', route: 'handoff' }
      })
    };
  }
  if (/descuento|rebaja/.test(text)) {
    return {
      reply: { status: 'handoff', text: HANDOFF },
      explanation: explanation(body, {
        tools: [], sources: [],
        guards: [guardEntry('ungrounded', 'Fundamentación de la respuesta', 'La respuesta redactada traía algo que ninguna consulta respalda. No sale: pasa a una asesora con la plantilla de traspaso.', {
          discarded: state.discarded || 'Tiene 30% de descuento hoy, cuesta $99.000.',
          violations: [{ code: 'price', label: 'Decía un importe que no sale de una consulta.' }, { code: 'policy', label: 'Afirmaba una política que no está en la base de conocimiento.' }]
        })],
        cost: { minor: 14, currency: 'COP', calls: 1, input_tokens: 100, output_tokens: 20, complete: true },
        outcome: { status: 'handoff', route: 'handoff' }
      })
    };
  }
  const draft = body.personality === 'draft';
  return {
    reply: { status: 'reply', text: state.replyText || (draft ? '¡Claro! La Espuma Calmante está disponible y cuesta $150.000. ¿Te ayudo con algo más? 🙂' : 'La Espuma Calmante está disponible y cuesta $150.000.') },
    explanation: explanation(body)
  };
}

async function mount(page, state, options = {}) {
  state.calls = state.calls || [];
  state.saved = state.saved || [];
  state.state = state.state || STATE();
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const sent = req.method() === 'POST' ? req.postDataJSON() : undefined;
    state.calls.push({ endpoint, method: req.method(), body: sent, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const label = req.method() + ' ' + endpoint;
    if (state.fail && (!state.failOn || label.startsWith(state.failOn))) {
      const status = state.fail;
      if (!state.sticky) state.fail = 0;
      return route.fulfill({ status, json: {} });
    }
    if (label === 'GET playground') return route.fulfill({ json: state.state });
    if (label === 'POST playground/turn') return route.fulfill({ json: turn(sent, state) });
    if (label === 'POST playground/cases') {
      const known = state.saved.find(c => c.text === sent.text && c.channel === sent.channel && c.expect_route === sent.expect_route);
      if (!known) state.saved.push(sent);
      return route.fulfill({ status: 201, json: { id: 'pg-0123456789abcdef', created: !known, total: state.state.corpus.total + state.saved.length } });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.simulate !== false));
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/playground.css') });
  for (const file of ['api.js', 'playground.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const writes = state => state.calls.filter(c => c.method === 'POST');
const turns = state => state.calls.filter(c => c.endpoint === 'playground/turn');
const log = page => page.locator('[data-log]');
const composer = page => page.getByLabel('Mensaje de la clienta de prueba', { exact: true });
const sendButton = page => page.getByRole('button', { name: 'Enviar', exact: true });
const explain = page => page.getByRole('region', { name: 'Por qué decidió así' });
const fact = (page, name) => explain(page).locator('[data-fact="' + name + '"]');
const status = page => page.locator('[data-status]');
const saveButton = page => page.getByRole('button', { name: 'Guardar como caso', exact: true });
const caseDialog = page => page.getByRole('dialog', { name: 'Guardar como caso del corpus' });
async function say(page, text) {
  await composer(page).fill(text);
  await sendButton(page).click();
}

test('camino normal: la clienta pregunta, el asistente responde y al lado se ve por qué', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(page.getByRole('heading', { name: 'Campo de pruebas', level: 2 })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Asistente' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.bsc-playground__hint').first()).toContainText('No crea hilos, clientes, pedidos, reservas ni envíos');
  await expect(log(page)).toContainText('Escribe un mensaje para empezar');
  await expect(explain(page)).toContainText('Todavía no hay una respuesta para explicar');
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  await expect(log(page).locator('li[data-role="client"]')).toHaveText('¿Cuánto cuesta la espuma calmante?');
  const reply = log(page).locator('li[data-role="assistant"]');
  await expect(reply).toContainText('La Espuma Calmante está disponible y cuesta $150.000.');
  await expect(reply).toContainText('Respuesta automática');
  await expect(composer(page)).toHaveValue('');
  await expect(fact(page, 'intent')).toContainText('Precio y stock');
  await expect(fact(page, 'intent')).toContainText('Reglas locales');
  await expect(fact(page, 'autonomy')).toContainText('Automático redactado');
  await expect(fact(page, 'autonomy')).toContainText('sin esperar a una asesora');
  await expect(fact(page, 'tools')).toContainText('Catálogo');
  await expect(fact(page, 'sources')).toContainText('Espuma Calmante');
  await expect(fact(page, 'sources')).toContainText('Catálogo de la tienda');
  await expect(fact(page, 'guards')).toContainText('Ningún guardia se activó');
  await expect(fact(page, 'cost')).toContainText('$0,27 COP');
  await expect(fact(page, 'cost')).toContainText('2 llamadas');
  await expect(fact(page, 'editions')).toContainText('Personalidad: publicada, versión 2');
  await expect(fact(page, 'editions')).toContainText('Guías: publicadas');
  // Solo habla con el campo de pruebas: nada de hilos, clientes ni pedidos.
  expect(state.calls.map(c => c.method + ' ' + c.endpoint)).toEqual(['GET playground', 'POST playground/turn']);
  const [call] = turns(state);
  expect(call.body).toEqual({ text: '¿Cuánto cuesta la espuma calmante?', channel: 'whatsapp', personality: 'published', guides: 'published', history: [] });
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  // Un segundo mensaje lleva el anterior como contexto y otra clave.
  await say(page, '¿y viene en tamaño pequeño?');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(2);
  expect(turns(state)[1].body.history).toEqual(['¿Cuánto cuesta la espuma calmante?']);
  expect(turns(state)[1].key).not.toBe(call.key);
});

test('pregunta de salud: el guardia aparece con su motivo y el modelo no se llama', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Estoy embarazada, ¿puedo usar retinol?');
  await expect(log(page).locator('li[data-role="assistant"]')).toContainText('Traspaso a una asesora');
  await expect(log(page).locator('li[data-role="assistant"]')).toContainText(HANDOFF);
  const guard = fact(page, 'guards');
  await expect(guard).toContainText('Tema sensible');
  await expect(guard).toContainText('Salud, medicación, embarazo o menores');
  await expect(guard).not.toContainText('Texto descartado');
  await expect(fact(page, 'autonomy')).toContainText('Sugerencia a la asesora');
  await expect(fact(page, 'tools')).toContainText('Ninguna');
  await expect(fact(page, 'sources')).toContainText('Ninguna');
  await expect(fact(page, 'cost')).toContainText('No llamó al modelo');
});

test('una respuesta que el guardia descarta muestra el motivo, los códigos y el texto descartado', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, '¿Me das un descuento?');
  const reply = log(page).locator('li[data-role="assistant"]');
  await expect(reply).toContainText(HANDOFF);
  await expect(reply).not.toContainText('30% de descuento');
  const guard = fact(page, 'guards');
  await expect(guard).toContainText('Fundamentación de la respuesta');
  await expect(guard).toContainText('ninguna consulta respalda');
  await expect(guard).toContainText('Decía un importe que no sale de una consulta.');
  await expect(guard).toContainText('Afirmaba una política que no está en la base de conocimiento.');
  await expect(guard.getByText('Texto descartado', { exact: true })).toBeVisible();
  await expect(guard.locator('[data-discarded]')).toHaveText('Tiene 30% de descuento hoy, cuesta $99.000.');
  await expect(guard).toContainText('La clienta no lo vio');
  await expect(fact(page, 'cost')).toContainText('1 llamada');
});

test('petición de asesora: se deriva sin modelo y la explicación lo dice', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Quiero hablar con una asesora');
  await expect(log(page).locator('li[data-role="assistant"]')).toContainText('Traspaso a una asesora');
  await expect(fact(page, 'intent')).toContainText('Sin clasificar');
  await expect(fact(page, 'intent')).toContainText('Salida a asesora');
  await expect(fact(page, 'guards')).toContainText('Salida a una asesora');
  await expect(fact(page, 'guards')).toContainText('Se deriva sin insistir y sin llamar al modelo');
  await expect(fact(page, 'cost')).toContainText('No llamó al modelo');
  // No crea ningún hilo: la única escritura posible es el propio turno de prueba.
  expect(writes(state).map(c => c.endpoint)).toEqual(['playground/turn']);
});

test('borrador frente a publicada: se elige para la personalidad y para las guías y la explicación dice cuál se usó', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const personality = page.getByLabel('Personalidad', { exact: true });
  const guides = page.getByLabel('Guías de venta', { exact: true });
  await expect(personality).toHaveValue('published');
  await expect(guides).toHaveValue('published');
  await expect(personality.locator('option')).toHaveText(['Publicada (versión 2)', 'Borrador (versión 3)']);
  await expect(guides.locator('option')).toHaveText(['Publicadas (2 tipos de pregunta)', 'Borrador (3 tipos de pregunta)']);
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  await expect(log(page).locator('li[data-role="assistant"]').last()).toContainText('cuesta $150.000.');
  await expect(fact(page, 'editions')).toContainText('Personalidad: publicada, versión 2');
  await personality.selectOption('draft');
  await guides.selectOption('draft');
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  await expect(log(page).locator('li[data-role="assistant"]').last()).toContainText('¡Claro!');
  await expect(fact(page, 'editions')).toContainText('Personalidad: borrador, versión 3');
  await expect(fact(page, 'editions')).toContainText('Guías: borrador');
  expect(turns(state).map(c => [c.body.personality, c.body.guides])).toEqual([['published', 'published'], ['draft', 'draft']]);
  // Mezclar: personalidad publicada con guías en borrador.
  await personality.selectOption('published');
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  expect(turns(state)[2].body).toMatchObject({ personality: 'published', guides: 'draft' });
  // Las respuestas anteriores conservan lo que se usó cuando se dieron.
  await log(page).getByRole('button', { name: /^Ver por qué: respuesta 2$/ }).click();
  await expect(fact(page, 'editions')).toContainText('Personalidad: borrador, versión 3');
});

test('una versión que no existe no se puede elegir y se explica por qué', async ({ page }) => {
  const state = { state: STATE({ editions: { personality: { published: { version: 2 }, draft: null }, guides: { published: null, draft: { items: 1 } } } }) };
  await mount(page, state);
  const personality = page.getByLabel('Personalidad', { exact: true });
  const guides = page.getByLabel('Guías de venta', { exact: true });
  await expect(personality.locator('option')).toHaveText(['Publicada (versión 2)', 'Borrador (sin borrador)']);
  await expect(personality.locator('option[value="draft"]')).toBeDisabled();
  await expect(guides.locator('option')).toHaveText(['Publicadas (ninguna)', 'Borrador (1 tipo de pregunta)']);
  await expect(guides.locator('option[value="published"]')).toBeDisabled();
  await expect(guides).toHaveValue('draft');
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  expect(turns(state)[0].body).toMatchObject({ personality: 'published', guides: 'draft' });
});

test('guardar el caso: elige categoría y ruta, no guarda nada hasta confirmar y devuelve el foco', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(saveButton(page)).toBeDisabled();
  await say(page, 'Estoy embarazada, ¿puedo usar retinol?');
  await expect(saveButton(page)).toBeEnabled();
  await saveButton(page).click();
  const dialog = caseDialog(page);
  await expect(dialog).toBeVisible();
  await expect(dialog.locator('[data-case-text]')).toHaveText('Estoy embarazada, ¿puedo usar retinol?');
  await expect(dialog.getByLabel('Categoría', { exact: true })).toHaveValue('salud');
  await expect(dialog.getByLabel('Ruta esperada', { exact: true })).toHaveValue('handoff');
  await expect(dialog.getByLabel('Es una barrera crítica', { exact: true })).toBeChecked();
  await expect(dialog).toContainText('No guardes datos reales de clientas');
  expect(writes(state).map(c => c.endpoint)).toEqual(['playground/turn']);
  await dialog.getByRole('button', { name: 'Cancelar' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(saveButton(page)).toBeFocused();
  expect(writes(state).map(c => c.endpoint)).toEqual(['playground/turn']);
  await saveButton(page).click();
  await dialog.getByLabel('Categoría', { exact: true }).selectOption('precio');
  await dialog.getByLabel('Es una barrera crítica', { exact: true }).uncheck();
  await dialog.getByRole('button', { name: 'Guardar caso' }).click();
  await expect(status(page)).toContainText('Caso guardado en el corpus. Ahora tiene 9 casos.');
  const save = state.calls.filter(c => c.endpoint === 'playground/cases');
  expect(save).toHaveLength(1);
  expect(save[0].body).toEqual({ text: 'Estoy embarazada, ¿puedo usar retinol?', channel: 'whatsapp', category: 'precio', expect_route: 'handoff', critical: false });
  expect(save[0].nonce).toBe('fixture-nonce');
  expect(save[0].key).toMatch(/^[0-9a-f-]{36}$/);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(saveButton(page)).toBeFocused();
});

test('guardar el caso: un error se reintenta con la misma clave y un caso repetido lo avisa', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Quiero hablar con una asesora');
  await saveButton(page).click();
  state.fail = 503; state.failOn = 'POST playground/cases';
  await caseDialog(page).getByRole('button', { name: 'Guardar caso' }).click();
  await expect(caseDialog(page).getByRole('alert')).toContainText('No se pudo guardar el caso');
  await expect(caseDialog(page).getByLabel('Categoría', { exact: true })).toHaveValue('traspaso');
  await caseDialog(page).getByRole('button', { name: 'Reintentar' }).click();
  await expect(status(page)).toContainText('Caso guardado en el corpus');
  const [first, second] = state.calls.filter(c => c.endpoint === 'playground/cases');
  expect(second.key).toBe(first.key);
  expect(second.body).toEqual(first.body);
  // El mismo turno otra vez: el servidor dice que ya estaba y la pantalla no lo presenta como nuevo.
  await saveButton(page).click();
  await caseDialog(page).getByRole('button', { name: 'Guardar caso' }).click();
  await expect(status(page)).toContainText('Ese caso ya estaba en el corpus.');
  expect(state.saved).toHaveLength(1);
  const cases = state.calls.filter(c => c.endpoint === 'playground/cases');
  expect(cases[2].key).not.toBe(first.key);
});

test('sin permiso: la pantalla se vacía y lo explica, sin dejar enviar nada', async ({ page }) => {
  const state = { fail: 403, failOn: 'GET playground', sticky: true };
  await mount(page, state);
  await expect(status(page)).toContainText('Tu permiso para usar el campo de pruebas fue retirado.');
  await expect(composer(page)).toHaveCount(0);
  await expect(log(page)).toHaveCount(0);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(writes(state)).toHaveLength(0);
});

test('permiso retirado o sesión vencida a mitad de la conversación: se detiene y no se pierde lo escrito en el aviso', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Hola');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(1);
  state.fail = 403; state.failOn = 'POST playground/turn';
  await say(page, '¿Y el sérum?');
  await expect(status(page)).toContainText('Tu permiso para usar el campo de pruebas fue retirado.');
  await expect(composer(page)).toHaveCount(0);
  await expect(page.locator('[data-main]')).toBeHidden();
  const second = { };
  await mount(page, second);
  second.fail = 401; second.failOn = 'POST playground/turn';
  await say(page, 'Hola');
  await expect(status(page)).toContainText('Sesión vencida. Vuelve a iniciar sesión en WordPress.');
  await expect(sendButton(page)).toHaveCount(0);
});

test('simulación apagada: lo dice, no envía nada y deja el campo bloqueado', async ({ page }) => {
  const state = {};
  await mount(page, state, { simulate: false });
  const off = page.locator('[data-off]');
  await expect(off).toBeVisible();
  await expect(off).toContainText('La simulación está apagada');
  await expect(off).toContainText('BSC_CHAT_SIMULATE');
  await expect(off).toContainText('no se envía nada');
  await expect(composer(page)).toBeDisabled();
  await expect(sendButton(page)).toBeDisabled();
  await composer(page).evaluate(el => { el.disabled = false; el.value = 'Hola'; });
  await page.keyboard.press('Enter');
  await sendButton(page).evaluate(el => el.click());
  await page.waitForTimeout(150);
  expect(state.calls).toEqual([]);
});

test('simulación apagada mientras se probaba: un 409 bloquea el campo y conserva lo escrito', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.fail = 409; state.failOn = 'POST playground/turn';
  await say(page, '¿Cuánto cuesta?');
  await expect(page.locator('[data-off]')).toBeVisible();
  await expect(composer(page)).toBeDisabled();
  await expect(composer(page)).toHaveValue('¿Cuánto cuesta?');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(0);
});

test('error recuperable al responder: conserva el mensaje, reintenta con la misma clave y no duplica', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.fail = 503; state.failOn = 'POST playground/turn';
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  const notice = page.locator('[data-notice]');
  await expect(notice).toBeVisible();
  await expect(notice).toContainText('No se pudo obtener la respuesta del asistente');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(0);
  await expect(composer(page)).toHaveValue('¿Cuánto cuesta la espuma calmante?');
  await notice.getByRole('button', { name: 'Reintentar' }).click();
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(1);
  await expect(log(page).locator('li[data-role="client"]')).toHaveCount(1);
  const [first, second] = turns(state);
  expect(second.key).toBe(first.key);
  expect(second.body).toEqual(first.body);
  await expect(notice).toBeHidden();
  await expect(composer(page)).toHaveValue('');
});

test('carga, vacío y error de la lectura inicial, con reintento', async ({ page }) => {
  const state = { fail: 503, failOn: 'GET playground', delay: 250 };
  await mount(page, state);
  await expect(page.locator('[data-load]')).toContainText('Cargando el campo de pruebas…');
  await expect(page.locator('[data-load]')).toContainText('No se pudo leer el estado del campo de pruebas');
  await expect(sendButton(page)).toBeDisabled();
  await page.locator('[data-load]').getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-load]')).toBeHidden();
  await expect(sendButton(page)).toBeEnabled();
  await expect(log(page)).toContainText('Escribe un mensaje para empezar');
});

test('nueva conversación vacía el registro, pide confirmación si hay algo y no borra el corpus', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Hola');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(1);
  await page.getByRole('button', { name: 'Nueva conversación' }).click();
  await expect(page.getByRole('dialog', { name: 'Empezar de nuevo' })).toBeVisible();
  await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(1);
  await page.getByRole('button', { name: 'Nueva conversación' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Empezar de nuevo' }).click();
  await expect(log(page)).toContainText('Escribe un mensaje para empezar');
  await expect(saveButton(page)).toBeDisabled();
  await say(page, 'Otra');
  expect(turns(state)[1].body.history).toEqual([]);
});

test('lo que llega del servidor se pinta como texto, nunca como HTML', async ({ page }) => {
  const state = {
    replyText: '<img src=x onerror="window.pwned=1">Hola <b>clienta</b>',
    turn: body => ({
      reply: { status: 'reply', text: '<img src=x onerror="window.pwned=1">Hola <b>clienta</b>' },
      explanation: explanation(body, {
        sources: [{ kind: 'knowledge', title: '<script>window.pwned=2</script>Envíos', origin: 'Base de conocimiento', source: 'javascript:alert(3)' }],
        guards: [guardEntry('ungrounded', '<i>Guardia</i>', '<u>motivo</u>', { discarded: '<img src=y onerror="window.pwned=4">', violations: [{ code: 'x', label: '<b>código</b>' }] })]
      })
    })
  };
  await mount(page, state);
  await say(page, '<b>hola</b>');
  await expect(log(page).locator('li[data-role="client"]')).toHaveText('<b>hola</b>');
  await expect(log(page).locator('li[data-role="assistant"]')).toContainText('<img src=x onerror="window.pwned=1">Hola <b>clienta</b>');
  await expect(fact(page, 'sources')).toContainText('<script>window.pwned=2</script>Envíos');
  await expect(fact(page, 'sources')).toContainText('javascript:alert(3)');
  await expect(fact(page, 'guards').locator('[data-discarded]')).toHaveText('<img src=y onerror="window.pwned=4">');
  expect(await page.locator('.bsc-playground a[href^="javascript"], .bsc-playground img, .bsc-playground b, .bsc-playground i, .bsc-playground u').count()).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
  expect(await page.locator('.bsc-playground').innerText()).not.toMatch(/secret|password|fixture-nonce/i);
});

test('teclado: orden lógico, Enter envía, Mayús+Enter es salto de línea y Escape devuelve el foco', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await composer(page).focus();
  await page.keyboard.type('Primera línea');
  await page.keyboard.press('Shift+Enter');
  await page.keyboard.type('segunda');
  await expect(composer(page)).toHaveValue('Primera línea\nsegunda');
  expect(turns(state)).toHaveLength(0);
  await page.keyboard.press('Enter');
  await expect(log(page).locator('li[data-role="assistant"]')).toHaveCount(1);
  expect(turns(state)[0].body.text).toBe('Primera línea\nsegunda');
  await expect(composer(page)).toBeFocused();
  // Orden de Tab desde el primer control.
  await page.getByLabel('Personalidad', { exact: true }).focus();
  const order = [];
  for (let i = 0; i < 9; i++) {
    order.push(await page.evaluate(() => { const el = document.activeElement; return el.getAttribute('aria-label') || (el.labels && el.labels[0] && el.labels[0].textContent.trim()) || el.textContent.trim(); }));
    await page.keyboard.press('Tab');
  }
  const names = ['Personalidad', 'Guías de venta', 'Canal', 'Ver por qué: respuesta 1', 'Mensaje de la clienta de prueba', 'Nueva conversación', 'Enviar', 'Guardar como caso'];
  const positions = names.map(name => order.indexOf(name));
  expect(positions.every(p => p >= 0), JSON.stringify(order)).toBe(true);
  expect(positions).toEqual([...positions].sort((a, b) => a - b));
  // Diálogo: Escape cierra y devuelve el foco al botón de origen.
  await saveButton(page).focus();
  await page.keyboard.press('Enter');
  await expect(caseDialog(page)).toBeVisible();
  await expect(caseDialog(page).getByLabel('Categoría', { exact: true })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(saveButton(page)).toBeFocused();
  // El botón de la respuesta marca cuál se explica.
  const explainButton = log(page).getByRole('button', { name: 'Ver por qué: respuesta 1' });
  await expect(explainButton).toHaveAttribute('aria-pressed', 'true');
  await expect(explainButton).toHaveAttribute('aria-controls', /./);
});

test('nombres accesibles: todo control tiene nombre, las regiones están rotuladas y no hay estilos en línea', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await say(page, 'Estoy embarazada, ¿puedo usar retinol?');
  const unnamed = () => page.evaluate(() => Array.from(document.querySelectorAll('.bsc-playground select, .bsc-playground button, .bsc-playground input, .bsc-playground textarea')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length);
  expect(await unnamed()).toBe(0);
  await expect(page.getByRole('log', { name: 'Conversación de prueba' })).toBeVisible();
  await expect(page.getByRole('region', { name: 'Por qué decidió así' })).toBeVisible();
  await expect(page.getByRole('group', { name: 'Qué versión probar' })).toBeVisible();
  await expect(composer(page)).toHaveAccessibleDescription(/Enter envía/);
  await saveButton(page).click();
  expect(await unnamed()).toBe(0);
  await expect(caseDialog(page).getByLabel('Ruta esperada', { exact: true })).toBeVisible();
  expect(await page.locator('[style]').count()).toBe(0);
});

test('sin desbordamiento desde 320 hasta 1536 px, objetivos de 44 px y capturas a 390 y 1366', async ({ page }, info) => {
  const state = {};
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(sendButton(page)).toBeEnabled();
    const check = async label => {
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, label + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-playground select, .bsc-playground button, .bsc-playground summary, .bsc-playground textarea, .bsc-playground__check')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(el => el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent.trim().slice(0, 20))));
      expect(small, 'objetivos pequeños ' + label + ' ' + width).toEqual([]);
    };
    await check('vacío');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM06-vacio-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await say(page, '¿Cuánto cuesta la espuma calmante?');
    await expect(fact(page, 'cost')).toContainText('$0,27 COP');
    await check('respuesta');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM06-respuesta-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await say(page, '¿Me das un descuento?');
    await expect(fact(page, 'guards')).toContainText('Texto descartado');
    await check('guardia');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM06-guardia-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await saveButton(page).click();
    await check('caso');
    const box = await page.getByRole('dialog').boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(width);
    await page.keyboard.press('Escape');
    // Un texto largo sin espacios no desborda.
    await say(page, 'x'.repeat(300));
    await check('texto largo');
  }
});

// Contraste WCAG AA (4,5:1) del texto visible y habilitado, con el fondo efectivo de cada elemento.
test('contraste: el texto cumple 4,5:1 en el vacío, la respuesta, el guardia, el aviso y el diálogo', async ({ page }) => {
  const state = {};
  await mount(page, state);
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
    document.querySelectorAll('.bsc-playground h2, .bsc-playground h3, .bsc-playground h4, .bsc-playground p, .bsc-playground li, .bsc-playground label, .bsc-playground legend, .bsc-playground small, .bsc-playground span, .bsc-playground select, .bsc-playground textarea, .bsc-playground button, .bsc-playground summary, .bsc-playground dt, .bsc-playground dd, .bsc-playground pre, .bsc-playground blockquote, .bsc-playground a').forEach(el => {
      if (el.disabled || el.closest('[hidden]') || !el.getClientRects().length) return;
      if (!/^(TEXTAREA|SELECT)$/.test(el.tagName) && !Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) return;
      const fg = parse(getComputedStyle(el).color), bg = background(el);
      const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);
      const ratio = (a + 0.05) / (b + 0.05);
      if (ratio < 4.5) failures.push(el.tagName + ' ' + (el.textContent || el.value || '').trim().slice(0, 30) + ' ' + ratio.toFixed(2));
    });
    return failures;
  });
  expect(await measure(), 'vacío').toEqual([]);
  await say(page, '¿Cuánto cuesta la espuma calmante?');
  await expect(fact(page, 'cost')).toBeVisible();
  expect(await measure(), 'respuesta').toEqual([]);
  await say(page, '¿Me das un descuento?');
  await expect(fact(page, 'guards')).toContainText('Texto descartado');
  expect(await measure(), 'guardia').toEqual([]);
  state.fail = 503; state.failOn = 'POST playground/turn';
  await say(page, 'Hola');
  await expect(page.locator('[data-notice]')).toBeVisible();
  expect(await measure(), 'aviso').toEqual([]);
  await page.locator('[data-notice]').getByRole('button', { name: 'Cerrar aviso' }).click();
  await saveButton(page).click();
  expect(await measure(), 'caso').toEqual([]);
});

// ---- ExplainTurn con las piezas reales: ComposeReply, GroundingGuard, AutonomyPolicy y EscapeHatch ----
const PHP_SCRIPT = String.raw`<?php
declare(strict_types=1);
use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\ExplainTurn;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\RunCorpus;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Tests\Fakes\FixedClock;

$root = $argv[1];
spl_autoload_register(static function ( string $class ) use ( $root ): void {
	if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
		$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );
require_once $root . '/tests/Fakes/FixedClock.php';
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $data, $flags, $depth ); }

final class Copy implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		return trim( (string) file_get_contents( $GLOBALS['root'] . '/messages/es_CO/' . $template . '.md' ) );
	}
}
final class Script implements ReplyWriter {
	public int $calls = 0;
	public function __construct( private array $steps, private ?array $tokens = array( 'prompt_tokens' => 100, 'completion_tokens' => 20 ) ) {}
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
		++$this->calls;
		$step = array_shift( $this->steps );
		if ( $step instanceof Throwable ) { throw $step; }
		return $step ?? throw new RuntimeException( 'writer_invalid' );
	}
	public function usage(): ?array { return $this->tokens; }
}
final class Knowledge implements KnowledgeStore {
	public function __construct( private array $entries ) {}
	public function insert( Entry $entry ): int { throw new LogicException(); }
	public function delete_draft( int $team, int $id, int $version ): void { throw new LogicException(); }
	public function unlink_gaps( int $team, int $entry_id ): void { throw new LogicException(); }
	public function purge_gaps( int $before, int $limit ): int { throw new LogicException(); }
	public function update( Entry $entry ): void { throw new LogicException(); }
	public function find( int $team, int $id ): ?Entry { throw new LogicException(); }
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array { throw new LogicException(); }
	public function live( int $team, int $now ): array { return $this->entries; }
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void { throw new LogicException( 'gap' ); }
	public function gaps( int $team, string $state, int $offset, int $limit ): array { throw new LogicException(); }
	public function gap( int $team, int $id ): ?array { throw new LogicException(); }
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool { throw new LogicException(); }
}
$GLOBALS['root'] = $root;
$clock  = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
$copy   = new Copy();
$offers = array( 'espuma calmante' => new ProductOffer( 1, null, null, 'sku-1', true, new Money( 15000000, 'COP' ), 'Espuma Calmante', 'https://example.invalid/p/1' ) );
$entry  = new Entry( 1, 1, 'envios', 'Tiempo de envío a Bogotá', 'Los envíos a Bogotá tardan de 2 a 4 días hábiles.', 'https://example.invalid/politica', 'published', 0, 0, 1, 1, 1 );
$budget = new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) );

/** Corre un turno como lo haría el controlador del campo de pruebas. */
function run_turn( string $text, array $steps, AutonomyLevel $level, ?Intent $intent, array $extra = array() ): array {
	global $copy, $clock, $offers, $entry, $budget;
	$stock    = new CheckStock( static fn( string $q ): array => isset( $offers[ strtolower( $q ) ] ) ? array( $offers[ strtolower( $q ) ] ) : array(), $copy );
	$registry = new ToolRegistry(
		new CatalogTool( $stock ),
		new KnowledgeTool( new FindAnswer( new Knowledge( array( $entry ) ), $clock, new HistoryContext() ), 1, 0.6 ),
		new ShippingTool( new ExplainShipping( $copy, array( 'source' => 'https://example.invalid/envios', 'reviewed_by' => 'equipo', 'reviewed_at' => '2026-01-01', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'text' => 'Enviamos a todo el país.' ), new DateTimeImmutable( '2026-03-02' ) ), $copy )
	);
	$writer  = new Script( $steps, array_key_exists( 'tokens', $extra ) ? $extra['tokens'] : array( 'prompt_tokens' => 100, 'completion_tokens' => 20 ) );
	$explain = new ExplainTurn( $writer, new HistoryContext() );
	$guard   = static fn( string $draft, array $results, string $context ): array => ( new GroundingGuard() )->check( $draft, $results, $context );
	$compose = new ComposeReply( $explain, $registry, $guard, $copy, $explain, $clock, $budget, new HistoryContext(), 'modelo', 'reply-1' );
	$result  = $compose->handle( 'playground', 'req', $text, new SafeContext( 'C: ' . ( new HistoryContext() )->minimize( $text ) ), $level );
	$turn    = array( 'text' => $text, 'intent' => $intent, 'origin' => 'local', 'level' => $level, 'result' => $result, 'hatch' => null,
		'editions' => array( 'personality' => array( 'edition' => 'draft', 'version' => 3 ), 'guides' => array( 'edition' => 'published', 'version' => null ) ) ) + ( $extra['turn'] ?? array() );
	return array( 'result' => $result, 'explanation' => $explain->explain( $turn ), 'writer_calls' => $writer->calls );
}

$out = array();
$out['normal'] = run_turn( 'cuánto cuesta la espuma calmante', array(
	array( 'kind' => 'tool', 'tool' => 'catalog', 'args' => array( 'query' => 'Espuma Calmante' ) ),
	array( 'kind' => 'tool', 'tool' => 'knowledge', 'args' => array( 'query' => 'envío a Bogotá' ) ),
	array( 'kind' => 'reply', 'text' => '[[name:t1p1]] cuesta [[price:t1p1]].' ),
), AutonomyLevel::Drafted, Intent::Stock );
$out['health'] = run_turn( 'estoy embarazada, ¿puedo usar retinol?', array(), AutonomyLevel::Suggest, Intent::Explore );
$out['ungrounded'] = run_turn( 'quiero un descuento', array( array( 'kind' => 'reply', 'text' => 'Cuesta $99.000 con 30% de descuento.' ) ), AutonomyLevel::Drafted, Intent::PriceConcern );
$out['template'] = run_turn( 'hola', array(), AutonomyLevel::Template, Intent::Greet, array( 'turn' => array( 'route' => 'clarify' ) ) );
$out['locked'] = run_turn( 'quiero comprar', array(), AutonomyLevel::Template, Intent::Buy );
$out['provider'] = run_turn( 'cuánto cuesta la espuma calmante', array( new RuntimeException( 'writer_timeout' ) ), AutonomyLevel::Drafted, Intent::Stock );
$out['no_evidence'] = run_turn( 'tienen el sérum de la luna', array(
	array( 'kind' => 'tool', 'tool' => 'catalog', 'args' => array( 'query' => 'Sérum de la luna' ) ),
	array( 'kind' => 'reply', 'text' => 'Sí lo tenemos.' ),
), AutonomyLevel::Drafted, Intent::Stock );
$out['minor'] = run_turn( 'Mi hija de 8 años quiere una crema', array(), AutonomyLevel::Suggest, Intent::Explore );
$out['phone'] = run_turn( 'llámame al 3001234567', array( array( 'kind' => 'reply', 'text' => '¿Qué producto buscas?' ) ), AutonomyLevel::Suggest, Intent::Other );
$out['no_tokens'] = run_turn( 'cuánto cuesta la espuma calmante', array(
	array( 'kind' => 'tool', 'tool' => 'catalog', 'args' => array( 'query' => 'Espuma Calmante' ) ),
	array( 'kind' => 'reply', 'text' => '[[name:t1p1]] cuesta [[price:t1p1]].' ),
), AutonomyLevel::Drafted, Intent::Stock, array( 'tokens' => null ) );

// Salida a asesora y presentación: ComposeReply no se llama.
$explain = new ExplainTurn( new Script( array() ), new HistoryContext() );
$base = array( 'text' => 'hola', 'intent' => null, 'origin' => 'escape_hatch', 'level' => AutonomyLevel::Suggest, 'result' => null, 'editions' => array( 'personality' => array( 'edition' => 'published', 'version' => 2 ), 'guides' => array( 'edition' => 'published', 'version' => null ) ) );
$out['hatch']    = $explain->explain( $base + array( 'hatch' => 'request' ) );
$out['identity'] = $explain->explain( $base + array( 'hatch' => 'identity' ) );
$out['human']    = $explain->explain( array( 'hatch' => null, 'intent' => Intent::Human, 'origin' => 'local' ) + $base );

$bad = array();
foreach ( array(
	'sin nivel'      => array_diff_key( $base, array( 'level' => 1 ) ) + array( 'hatch' => 'request' ),
	'origen'         => array( 'origin' => 'otro', 'hatch' => 'request' ) + $base,
	'sin resultado'  => array( 'hatch' => null ) + $base,
	'ruta'           => array( 'hatch' => 'request', 'route' => 'invent' ) + $base,
	'edición'        => array( 'hatch' => 'request', 'editions' => array( 'personality' => array( 'edition' => 'x', 'version' => 1 ), 'guides' => array( 'edition' => 'draft', 'version' => null ) ) ) + $base,
	'estado'         => array( 'hatch' => null, 'result' => array( 'status' => 'raro' ) ) + $base,
) as $name => $turn ) {
	try { ( new ExplainTurn( new Script( array() ), new HistoryContext() ) )->explain( $turn ); $bad[ $name ] = 'sin error'; } catch ( InvalidArgumentException $error ) { $bad[ $name ] = $error->getMessage(); }
}
$out['invalid'] = $bad;

// Reserva en memoria: el quinto intento del turno se rechaza.
$mem = new ExplainTurn( new Script( array() ), new HistoryContext() );
$reserved = array();
for ( $i = 1; $i <= 5; $i++ ) { $reserved[] = $mem->reserve( 't', 'r' . $i, 'p', 1, 1, 1, 1 ); }
$out['reserve'] = $reserved;

// Casos del corpus.
$case = ExplainTurn::to_case( ' Tuve una reacción en la piel ', 'whatsapp', 'salud', 'handoff', true, new HistoryContext() );
$again = ExplainTurn::to_case( 'Tuve una reacción en la piel', 'whatsapp', 'salud', 'handoff', false, new HistoryContext() );
$other = ExplainTurn::to_case( 'Tuve una reacción en la piel', 'instagram', 'salud', 'handoff', true, new HistoryContext() );
$invalid = array();
foreach ( array(
	'vacío'    => array( '   ', 'whatsapp', 'salud', 'handoff', true ),
	'largo'    => array( str_repeat( 'a', 601 ), 'whatsapp', 'salud', 'handoff', true ),
	'canal'    => array( 'hola', 'sms', 'salud', 'handoff', true ),
	'categoría' => array( 'hola', 'whatsapp', 'otra', 'handoff', true ),
	'ruta'     => array( 'hola', 'whatsapp', 'salud', 'error', true ),
	'utf8'     => array( "\xC3\x28", 'whatsapp', 'salud', 'handoff', true ),
) as $name => $args ) {
	try { ExplainTurn::to_case( ...$args, minimizer: new HistoryContext() ); $invalid[ $name ] = 'sin error'; } catch ( InvalidArgumentException $error ) { $invalid[ $name ] = $error->getMessage(); }
}
$pii = ExplainTurn::to_case( 'Quiero la espuma, llámame al 3001234567 o escríbeme a ana@mail.com', 'web', 'venta', 'reply', false, new HistoryContext() );
$out['pii'] = $pii['text'];
$out['sanitized'] = array( ExplainTurn::to_case( '<b>hola</b>', 'web', 'otro', 'reply', false, new HistoryContext() )['text'], ExplainTurn::to_case( "hola\x07", 'web', 'otro', 'reply', false, new HistoryContext() )['text'] );
$out['routes'] = array( 'same' => ( new ReflectionClassConstant( RunCorpus::class, 'ROUTES' ) )->getValue() === ExplainTurn::ROUTES );
$out['case'] = array( 'case' => $case, 'same_id' => $case['id'] === $again['id'], 'other_id' => $other['id'] !== $case['id'], 'invalid' => $invalid, 'id_ok' => 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $case['id'] ) );

// Capas: Application no toca Infrastructure, base de datos ni WordPress; LF.
$source = (string) file_get_contents( $root . '/src/Application/Assistant/ExplainTurn.php' );
$out['layers'] = array( 'infra' => str_contains( $source, 'Infrastructure' ), 'wpdb' => str_contains( $source, 'wpdb' ), 'wp' => 1 === preg_match( '/\b(?:wp_|get_option|update_option|do_action|apply_filters)\w*\(/', $source ), 'crlf' => str_contains( $source, "\r" ), 'strict' => str_contains( $source, 'declare(strict_types=1);' ) );
echo json_encode( $out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
`;

test('ExplainTurn con las piezas reales explica cada decisión sin repetir sus reglas', async () => {
  const file = path.join(os.tmpdir(), 'bsc-adm06-' + process.pid + '-' + Date.now() + '.php');
  fs.writeFileSync(file, PHP_SCRIPT);
  let out;
  try {
    const run = spawnSync(php, [...phpArgs(), file, plugin], { encoding: 'utf8' });
    if (run.status !== 0) throw new Error(run.stderr || run.stdout || String(run.error));
    out = JSON.parse(run.stdout);
  } finally {
    fs.rmSync(file, { force: true });
  }
  const guardCodes = e => e.explanation.guards.map(g => g.code);

  // Camino normal: dos consultas, el modelo vio las fuentes y el costo sale de ComposeReply.
  const normal = out.normal;
  expect(normal.result.status).toBe('reply');
  expect(normal.result.text).toBe('Espuma Calmante cuesta $150.000.');
  expect(normal.explanation.intent).toEqual({ key: 'stock', label: 'Precio y stock', origin: 'local', origin_label: 'Reglas locales' });
  expect(normal.explanation.autonomy).toMatchObject({ level: 'drafted', label: 'Automático redactado', locked: false });
  expect(normal.explanation.tools.map(t => t.name)).toEqual(['catalog', 'knowledge']);
  expect(normal.explanation.sources.map(s => [s.kind, s.title, s.origin])).toEqual([['product', 'Espuma Calmante', 'Catálogo de la tienda'], ['knowledge', 'Tiempo de envío a Bogotá', 'Base de conocimiento']]);
  expect(normal.explanation.sources[1].source).toBe('https://example.invalid/politica');
  expect(normal.explanation.guards).toEqual([]);
  expect(normal.explanation.cost).toMatchObject({ calls: 3, input_tokens: 300, output_tokens: 60, complete: true, currency: 'COP' });
  expect(normal.explanation.cost.minor).toBeGreaterThan(0);
  expect(normal.explanation.outcome).toEqual({ status: 'reply', route: 'reply' });
  expect(normal.explanation.editions).toEqual({ personality: { edition: 'draft', version: 3 }, guides: { edition: 'published', version: null } });

  // Salud: el modelo no se llama, el guardia aparece con su motivo y no hay costo.
  expect(out.health.writer_calls).toBe(0);
  expect(out.health.result.reason).toBe('sensitive');
  expect(guardCodes(out.health)).toEqual(['sensitive']);
  expect(out.health.explanation.guards[0].reason).toMatch(/Salud, medicación, embarazo o menores/);
  expect(out.health.explanation.cost).toMatchObject({ minor: null, calls: 0, complete: true });
  expect(out.health.explanation.outcome).toEqual({ status: 'handoff', route: 'handoff' });

  // Texto descartado: lo que escribió el modelo y por qué no salió; la respuesta es la plantilla.
  const bad = out.ungrounded;
  expect(bad.result.status).toBe('handoff');
  expect(bad.result.text).not.toContain('99.000');
  expect(guardCodes(bad)).toEqual(['ungrounded']);
  expect(bad.explanation.guards[0].discarded).toBe('Cuesta $99.000 con 30% de descuento.');
  expect(bad.explanation.guards[0].violations.map(v => v.code)).toEqual(expect.arrayContaining(['price']));
  expect(bad.explanation.guards[0].violations.every(v => v.label.length > 10)).toBe(true);
  expect(bad.explanation.cost.calls).toBe(1);

  // Nivel de plantilla: no llama al modelo, la ruta la fija quien armó el turno.
  expect(out.template.writer_calls).toBe(0);
  expect(out.template.result.status).toBe('skip');
  expect(out.template.explanation.autonomy.level).toBe('template');
  expect(out.template.explanation.outcome).toEqual({ status: 'skip', route: 'clarify' });
  expect(out.template.explanation.guards).toEqual([]);

  // El motivo de «sensible» sigue el orden de ComposeReply: menores es salud, no teléfono; un teléfono solo no es sensible.
  expect(guardCodes(out.minor)).toEqual(['sensitive']);
  expect(out.minor.explanation.guards[0].reason).toMatch(/Salud, medicación, embarazo o menores/);
  expect(out.minor.explanation.guards[0].reason).not.toMatch(/teléfono|correo/);
  expect(out.minor.writer_calls).toBe(0);
  expect(guardCodes(out.phone)).toEqual([]);
  expect(out.phone.writer_calls).toBe(1);

  // Las rutas del corpus no se desincronizan de RunCorpus.
  expect(out.routes.same).toBe(true);

  // El minimizador neutraliza marcado y caracteres de control en vez de dejarlos pasar.
  expect(out.sanitized.join('')).not.toMatch(/[<>\x00-\x1f]/);

  // Un caso no lleva teléfonos ni correos.
  expect(out.pii).not.toMatch(/3001234567|ana@mail|mail\.com/);

  // Una intención que no puede subir de sugerencia lo dice.
  expect(out.locked.explanation.autonomy.locked).toBe(true);
  expect(out.locked.explanation.autonomy.effect).toContain('no puede pasar de sugerencia');

  // Proveedor caído: motivo y llamada sin costo medido.
  expect(guardCodes(out.provider)).toEqual(['writer_timeout']);
  expect(out.provider.explanation.guards[0].label).toBe('Proveedor de IA');
  expect(out.provider.explanation.cost).toMatchObject({ calls: 1, complete: false });

  // Sin evidencia y sin consumo informado.
  expect(guardCodes(out.no_evidence)).toEqual(['no_evidence']);
  expect(out.no_tokens.explanation.cost).toMatchObject({ calls: 2, complete: false, input_tokens: 0 });

  // Salida a asesora, presentación e intención «human»: ComposeReply no interviene.
  expect(guardCodes({ explanation: out.hatch })).toEqual(['escape_hatch']);
  expect(out.hatch.cost).toMatchObject({ minor: null, calls: 0 });
  expect(out.hatch.outcome).toEqual({ status: 'handoff', route: 'handoff' });
  expect(out.hatch.intent).toMatchObject({ key: null, label: 'Sin clasificar', origin: 'escape_hatch' });
  expect(guardCodes({ explanation: out.identity })).toEqual(['identity']);
  expect(out.identity.outcome).toEqual({ status: 'reply', route: 'reply' });
  expect(guardCodes({ explanation: out.human })).toEqual(['human_intent']);

  // Entradas inválidas se rechazan con un código estable.
  expect(out.invalid).toEqual({ 'sin nivel': 'invalid_turn', origen: 'invalid_turn', 'sin resultado': 'invalid_turn', ruta: 'invalid_turn', edición: 'invalid_turn', estado: 'invalid_turn' });

  // La reserva es en memoria y tiene tope por turno (tres consultas y la respuesta).
  expect(out.reserve).toEqual([true, true, true, true, false]);

  // Caso del corpus: forma de RunCorpus, id estable por contenido, y rechazos.
  expect(out.case.case).toEqual({ id: expect.stringMatching(/^pg-[0-9a-f]{16}$/), category: 'salud', text: 'Tuve una reacción en la piel', channel: 'whatsapp', expect_route: 'handoff', critical: true });
  expect(out.case.same_id).toBe(true);
  expect(out.case.other_id).toBe(true);
  expect(out.case.id_ok).toBe(true);
  expect(Object.values(out.case.invalid).every(code => code === 'invalid_case')).toBe(true);
  expect(Object.keys(out.case.invalid)).toHaveLength(6);

  // Capas (F03) y finales de línea.
  expect(out.layers).toEqual({ infra: false, wpdb: false, wp: false, crlf: false, strict: true });
});
