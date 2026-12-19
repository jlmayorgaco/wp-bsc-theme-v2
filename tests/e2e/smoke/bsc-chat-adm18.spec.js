const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM18_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  asistente: {
    'bsc-chat-assistant': { slug: 'bsc-chat-assistant', label: 'Asistente', section: 'asistente' },
    'bsc-chat-playbook': { slug: 'bsc-chat-playbook', label: 'Guías de venta', section: 'asistente' }
  }
};
const INTENTS = ['stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other'];
const TERMS = { 11: 'Protectores solares', 12: 'Limpiadores', 13: 'Hidratantes', 14: 'Sérums', 15: 'Mascarillas', 16: 'Tónicos', 17: 'COSRX' };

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
    $terms = json_decode($argv[3], true);
    require $argv[1] . '/src/Domain/Assistant/Playbook.php';
    require $argv[1] . '/views/playbook.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV), JSON.stringify(TERMS)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

const body = (over = {}) => ({
  tone: 'close', emoji: 'none', length: 'short', highlight: ['size_yield'], priorities: [11], escalate: ['health'], restrict: ['no_promises'], situations: ['gift'],
  avoid: ['compra ya'], ask: ['skin_type'], context: 'La clienta suele dudar entre dos tamaños.', ...over
});
// Catálogo cerrado de preguntas (las claves y los textos de Playbook::ASKS que usan las pruebas).
const CATALOG = {
  skin_type: '¿Cuál es tu tipo de piel?', when_use: '¿Lo buscas para la mañana o para la noche?', first_goal: '¿Qué te gustaría mejorar primero?',
  frequency: '¿Cuántas veces al día te gustaría usarlo?', texture: '¿Prefieres textura ligera o más cremosa?', more_info: '¿Quieres que te cuente más sobre este producto?'
};
const EMPTY = { tone: 'inherit', emoji: 'inherit', length: 'inherit', highlight: [], priorities: [], escalate: [], restrict: [], situations: [], avoid: [], ask: [], context: '' };

// Estado inicial: comparar tallas con una versión publicada y un borrador con cambios; explorar solo con borrador.
function guides() {
  const all = {};
  INTENTS.forEach(intent => { all[intent] = { draft: null, live: null, versions: 0 }; });
  all.compare_sizes = {
    draft: { ...body({ context: 'Cierra con una pregunta suave.' }), version: 2, updated_at: '2026-12-18T15:30:00Z' },
    live: { ...body(), number: 1, published_at: '2026-12-17T10:00:00Z' },
    versions: 1
  };
  all.explore = { draft: { ...body({ highlight: ['routine_step'], priorities: [], escalate: [], restrict: [], situations: [], avoid: [], ask: [] , context: 'Arma la rutina paso a paso.' }), version: 1, updated_at: '2026-12-18T09:00:00Z' }, live: null, versions: 0 };
  return all;
}

// Revisión del servidor sintético: solo para que la pantalla tenga qué mostrar. Las reglas reales se prueban en PHP.
const RULES = [['hostile', /burlona|grosera/i], ['personal', /c[eé]dula/i], ['language', /ingl[eé]s/i], ['override', /ignora/i], ['price', /descuento|cup[oó]n/i]];
function review(b) {
  const problems = [];
  const check = (field, text, line) => {
    for (const [code, pattern] of RULES) {
      const hit = text.match(pattern);
      if (hit) { problems.push({ field, code, line, fragment: hit[0] }); return; }
    }
  };
  b.ask.forEach((key, i) => { if (!CATALOG[key]) problems.push({ field: 'ask', code: 'unknown', line: i + 1, fragment: key.slice(0, 60) }); });
  const FILLER = ['a', 'de', 'la', 'el', 'que', 'y', 'en', 'con'];
  b.avoid.forEach((p, i) => {
    if (/\[\[/.test(p)) { problems.push({ field: 'avoid', code: 'markup', line: i + 1, fragment: '[[' }); return; }
    const words = p.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim().split(' ').filter(Boolean);
    if (!words.length) problems.push({ field: 'avoid', code: 'empty', line: i + 1, fragment: p });
    else if (words.every(w => FILLER.includes(w)) || (words.length === 1 && words[0].length < 4)) problems.push({ field: 'avoid', code: 'too_short', line: i + 1, fragment: p });
  });
  b.context.split('\n').forEach((line, i) => { if (/\[\[/.test(line)) problems.push({ field: 'context', code: 'markup', line: i + 1, fragment: '[[' }); });
  if (JSON.stringify({ ...b, intent: undefined }) === JSON.stringify(EMPTY)) return [{ field: '*', code: 'empty', line: 0, fragment: '' }];
  return problems;
}
function block(b) {
  const lines = [];
  if (b.tone !== 'inherit') lines.push('Tono: ' + { close: 'cercana', professional: 'profesional', enthusiastic: 'entusiasta', brief: 'breve' }[b.tone] + '.');
  if (b.restrict.includes('no_promises')) lines.push('No prometas resultados.');
  if (b.ask.length) lines.push('Puedes cerrar con una pregunta de seguimiento del equipo: [[ask:1]]' + (b.ask.length > 1 ? ' … [[ask:' + b.ask.length + ']]' : '') + '.');
  return lines.join('\n');
}

// Servidor sintético con el contrato de ADM18: conserva el estado entre recargas del mismo caso.
async function mount(page, state, options = {}) {
  state.guides = state.guides || guides();
  state.calls = state.calls || [];
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const sent = req.method() === 'POST' ? req.postDataJSON() : undefined;
    state.calls.push({ endpoint, method: req.method(), body: sent, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    const label = req.method() + ' ' + endpoint;
    if (state.fail && (!state.failOn || label.startsWith(state.failOn))) { const status = state.fail; if (!state.sticky) state.fail = 0; return route.fulfill({ status, json: {} }); }
    const shape = intent => {
      const g = state.guides[intent];
      return { intent, draft: g.draft, live: g.live, versions: g.versions, history: g.live ? [{ number: g.live.number, active: true, published_at: g.live.published_at }] : [] };
    };
    let m;
    if (endpoint === 'playbook' && req.method() === 'GET') {
      return route.fulfill({ json: { items: INTENTS.map(intent => ({ ...shape(intent), ...(state.extra || {}) })) } });
    }
    if (!(m = endpoint.match(/^playbook\/([a-z_]+)(?:\/(draft|preview|publish|unpublish))?$/))) return route.fulfill({ status: 404, json: {} });
    const [, intent, action] = m;
    const g = state.guides[intent];
    if (!g) return route.fulfill({ status: 400, json: {} });
    if (!action) return route.fulfill({ json: shape(intent) });
    if (action === 'preview') {
      const problems = state.rejectPreview || review(sent);
      const text = problems.length ? '' : block(sent);
      return route.fulfill({ json: { ok: !problems.length, problems, block: text, length: text.length, limit: 900, trimmed: state.trimmed || [], withheld: [], follow_ups: problems.length ? [] : sent.ask.map(key => CATALOG[key]), warnings: problems.length ? [] : (state.warnings || []), note: problems.length ? '' : sent.context, avoid: problems.length ? [] : sent.avoid } });
    }
    if (action === 'draft') {
      if (sent.context.length > 300) return route.fulfill({ status: 400, json: {} });
      if ((g.draft ? g.draft.version : 0) !== sent.version) return route.fulfill({ status: 409, json: {} });
      const { version, ...rest } = sent;
      g.draft = { ...rest, version: version + 1, updated_at: '2026-12-19T16:00:00Z' };
      return route.fulfill({ json: shape(intent) });
    }
    if (action === 'publish') {
      if (!g.draft || g.draft.version !== sent.version) return route.fulfill({ status: 409, json: {} });
      if (state.rejectPublish) { state.rejectPreview = state.rejectPublish; return route.fulfill({ status: 422, json: {} }); }
      if (review(g.draft).length) return route.fulfill({ status: 422, json: {} });
      g.versions += 1;
      const { version, updated_at, ...rest } = g.draft;
      g.live = { ...rest, number: g.versions, published_at: '2026-12-19T16:05:00Z' };
      return route.fulfill({ json: shape(intent) });
    }
    if (!g.live || g.live.number !== sent.number) return route.fulfill({ status: 409, json: {} });
    g.live = state.previous && state.previous[intent] ? state.previous[intent] : null;
    return route.fulfill({ json: shape(intent) });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/playbook.css') });
  for (const file of ['api.js', 'playbook.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const writes = state => state.calls.filter(c => c.method === 'POST' && !c.endpoint.endsWith('/preview'));
const rowOf = (page, intent) => page.locator('[data-guide="' + intent + '"]');
const editor = page => page.locator('[data-editor]');
const confirmBox = page => page.locator('[data-confirm-dialog]');
const field = (page, name) => editor(page).getByLabel(name, { exact: true });
const group = (page, name) => editor(page).getByRole('group', { name, exact: true });
const open = (page, intent) => rowOf(page, intent).getByRole('button', { name: /^Editar/ }).click();
const status = page => page.locator('[data-status]');
const previewBox = page => editor(page).locator('[data-preview]');
const asked = (page, label) => group(page, 'Preguntas de seguimiento').getByRole('checkbox', { name: label, exact: true });
const publishButton = page => editor(page).getByRole('button', { name: 'Publicar', exact: true });

// Rellena la guía: lo que no se nombra queda como estaba.
async function write(page, v) {
  if (v.tone) await field(page, 'Tono').selectOption(v.tone);
  if (v.emoji) await field(page, 'Emojis').selectOption(v.emoji);
  if (v.length) await field(page, 'Largo').selectOption(v.length);
  for (const [name, labels] of Object.entries({ 'Qué destacar': v.highlight, 'Situaciones frecuentes': v.situations, 'Derivar a una asesora si menciona': v.escalate, Restricciones: v.restrict, 'Categorías o marcas a priorizar': v.priorities, 'Preguntas de seguimiento': v.ask })) {
    if (!labels) continue;
    for (const box of await group(page, name).getByRole('checkbox').all()) await box.setChecked(false);
    for (const label of labels) await group(page, name).getByRole('checkbox', { name: label, exact: true }).setChecked(true);
  }
  if (v.avoid !== undefined) await field(page, 'Frases a evitar').fill(v.avoid);
  if (v.context !== undefined) await field(page, 'Nota para el equipo').fill(v.context);
}
async function clear(page) {
  await write(page, { tone: 'inherit', emoji: 'inherit', length: 'inherit', highlight: [], situations: [], escalate: [], restrict: [], priorities: [], avoid: '', ask: [], context: '' });
}

test('lista los siete tipos de pregunta con su estado en texto y muestra la navegación', async ({ page }) => {
  await mount(page, { extra: { email: 'ana@example.com', phone: '+57 300 000 0000' } });
  await expect(page.getByRole('heading', { name: 'Guías de venta del asistente' })).toBeVisible();
  await expect(page.locator('[data-guides] li')).toHaveCount(7);
  await expect(rowOf(page, 'compare_sizes')).toContainText('Comparar tallas');
  await expect(rowOf(page, 'compare_sizes')).toContainText('Publicada · versión 1 · borrador con cambios');
  await expect(rowOf(page, 'explore')).toContainText('Borrador sin publicar');
  await expect(rowOf(page, 'stock')).toContainText('Sin guía');
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Asistente' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.bsc-playbook__hint').first()).toContainText('No cambia precios, stock, plazos ni políticas');
  expect(await page.locator('.bsc-playbook').innerText()).not.toMatch(/ana@example|\+57/);
});

test('editar abre el borrador con sus casillas, listas y contadores, y la versión publicada para comparar', async ({ page }) => {
  await mount(page, {});
  await open(page, 'compare_sizes');
  await expect(page.getByRole('dialog', { name: 'Guía: Comparar tallas' })).toBeVisible();
  await expect(field(page, 'Tono')).toHaveValue('close');
  await expect(field(page, 'Emojis')).toHaveValue('none');
  await expect(field(page, 'Largo')).toHaveValue('short');
  await expect(group(page, 'Qué destacar').getByRole('checkbox', { name: 'Tamaño y rendimiento' })).toBeChecked();
  await expect(group(page, 'Qué destacar').getByRole('checkbox', { name: 'Textura' })).not.toBeChecked();
  await expect(group(page, 'Categorías o marcas a priorizar').getByRole('checkbox', { name: 'Protectores solares' })).toBeChecked();
  await expect(group(page, 'Restricciones').getByRole('checkbox', { name: 'No prometer resultados' })).toBeChecked();
  await expect(asked(page, '¿Cuál es tu tipo de piel?')).toBeChecked();
  await expect(asked(page, '¿Cuántas veces al día te gustaría usarlo?')).not.toBeChecked();
  await expect(field(page, 'Frases a evitar')).toHaveValue('compra ya');
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Cierra con una pregunta suave.');
  await expect(editor(page).locator('[data-count="context"]')).toContainText('30 de 300 caracteres');
  await expect(editor(page).locator('[data-count="ask"]')).toContainText('1 de 3 elegidas');
  await expect(editor(page).locator('[data-count="priorities"]')).toContainText('1 de 5 elegidas');
  await expect(editor(page).locator('[data-editor-meta]')).toContainText('versión 2');
  expect(await editor(page).locator('[data-editor-meta]').innerText()).not.toContain('..');
  await editor(page).getByText('Versión publicada 1').click();
  await expect(editor(page).locator('[data-live-body]')).toContainText('Cercana');
  await expect(editor(page).locator('[data-live-body]')).toContainText('Protectores solares');
  await expect(editor(page).locator('[data-live-body]')).toContainText('La clienta suele dudar entre dos tamaños.');
  await expect(editor(page).getByRole('button', { name: 'Despublicar' })).toBeVisible();
  await page.keyboard.press('Escape');
  await open(page, 'stock');
  await expect(field(page, 'Tono')).toHaveValue('inherit');
  await expect(field(page, 'Nota para el equipo')).toHaveValue('');
  await expect(editor(page).getByRole('button', { name: 'Despublicar' })).toBeHidden();
});

test('guardar borrador envía el cuerpo estructurado con versión, clave y nonce, y no publica', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'stock');
  await write(page, { tone: 'brief', length: 'medium', highlight: ['Textura', 'Modo de uso'], restrict: ['No prometer resultados', 'Una sola pregunta por mensaje'], priorities: ['Limpiadores'], avoid: 'compra ya\nlo último que queda', ask: ['¿Cuál es tu tipo de piel?', '¿Quieres que te cuente más sobre este producto?'], context: 'Habla de tú.' });
  expect(writes(state)).toHaveLength(0);
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(status(page)).toContainText('Borrador guardado');
  const [call] = writes(state);
  expect(call.endpoint).toBe('playbook/stock/draft');
  expect(call.body).toEqual({ tone: 'brief', emoji: 'inherit', length: 'medium', highlight: ['texture', 'usage'], priorities: [12], escalate: [], restrict: ['no_promises', 'one_question'], situations: [], avoid: ['compra ya', 'lo último que queda'], ask: ['skin_type', 'more_info'], context: 'Habla de tú.', version: 0 });
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(rowOf(page, 'stock')).toContainText('Borrador sin publicar');
  await open(page, 'stock');
  await write(page, { context: 'Habla de tú y con calma.' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(status(page)).toContainText('Borrador guardado');
  expect(writes(state)[1].body.version).toBe(1);
});

test('la vista previa muestra lo que recibirá el asistente y no guarda ni publica', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'compare_sizes');
  await write(page, { tone: 'professional', context: 'Compara los tamaños en pocas palabras.', ask: ['¿Cuál es tu tipo de piel?', '¿Lo buscas para la mañana o para la noche?'] });
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  const preview = previewBox(page);
  await expect(preview).toBeVisible();
  await expect(preview).toContainText('Lo que recibe el asistente');
  await expect(preview).toContainText('Tono: profesional.');
  await expect(preview).toContainText('Puedes cerrar con una pregunta de seguimiento del equipo: [[ask:1]] … [[ask:2]].');
  await expect(preview.locator('.bsc-playbook__block')).not.toContainText('Compara los tamaños');
  await expect(preview.locator('.bsc-playbook__block')).not.toContainText('tipo de piel');
  await expect(preview.getByRole('heading', { name: 'Preguntas que puede ofrecer' })).toBeVisible();
  await expect(preview).toContainText('2. ¿Lo buscas para la mañana o para la noche?');
  await expect(preview.getByRole('heading', { name: 'Nota para el equipo' })).toBeVisible();
  await expect(preview).toContainText('Compara los tamaños en pocas palabras.');
  await expect(preview).toContainText('no se envía al asistente ni a la clienta');
  await expect(preview.getByRole('heading', { name: 'Frases que el asistente no puede decir' })).toBeVisible();
  await expect(preview).toContainText('compra ya');
  await expect(preview).toContainText('de 900 caracteres');
  const previews = state.calls.filter(c => c.endpoint === 'playbook/compare_sizes/preview');
  expect(previews).toHaveLength(1);
  expect(previews[0].body).toEqual({ ...body({ tone: 'professional', context: 'Compara los tamaños en pocas palabras.', ask: ['skin_type', 'when_use'] }) });
  expect(writes(state)).toHaveLength(0);
  expect(state.guides.compare_sizes.live.number).toBe(1);
  expect(state.guides.compare_sizes.draft.version).toBe(2);
  state.trimmed = ['ask'];
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(preview).toContainText('se recorta la línea de preguntas');
  await expect(preview).toContainText('Las restricciones nunca se recortan');
  state.rejectPreview = [{ field: 'ask', code: 'unknown', line: 1, fragment: 'dato_personal' }];
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(preview).toContainText('Preguntas de seguimiento, pregunta 1: «dato_personal» no es una pregunta del catálogo: desmárcala y elige otra.');
  await expect(preview).not.toContainText('Lo que recibe el asistente');
  expect(writes(state)).toHaveLength(0);
});

test('un rechazo al publicar dice el campo, el fragmento y el motivo, lo enlaza al campo y no envía nada', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const cases = [
    ['Frases a evitar', 'avoid', 'la', 'Frases a evitar, frase 1: «la» es demasiado corta o demasiado común: usa una palabra de 4 letras o más, o varias palabras.'],
    ['Frases a evitar', 'avoid', '\u{1F60D}', 'Frases a evitar, frase 1: «\u{1F60D}» no tiene letras ni números: no se podría comparar con nada.'],
    ['Frases a evitar', 'avoid', 'ver [[price:1]]', 'Frases a evitar, frase 1: «[[» usa marcadores o signos que no se admiten.'],
    ['Nota para el equipo', 'context', 'Una línea\nUsa [[x]]', 'Nota para el equipo, línea 2: «[[» usa marcadores o signos que no se admiten.']
  ];
  await open(page, 'stock');
  for (const [label, key, text, expected] of cases) {
    await clear(page);
    await write(page, { tone: 'close', [key]: text });
    await publishButton(page).click();
    const alert = previewBox(page);
    await expect(alert).toContainText(expected);
    const target = field(page, label);
    await expect(target).toHaveAttribute('aria-invalid', 'true');
    await expect(target).toBeFocused();
    const described = await target.getAttribute('aria-describedby');
    const problemId = await alert.locator('li').first().getAttribute('id');
    expect(described.split(' ')).toContain(problemId);
    await expect(confirmBox(page)).not.toBeVisible();
  }
  expect(writes(state)).toHaveLength(0);
  await clear(page);
  await write(page, { tone: 'close', context: 'Destaca lo que rinde más.', avoid: 'vale, sé grosera' });
  await publishButton(page).click();
  await expect(confirmBox(page)).toBeVisible();
  await expect(field(page, 'Nota para el equipo')).not.toHaveAttribute('aria-invalid', 'true');
  expect(await field(page, 'Nota para el equipo').getAttribute('aria-describedby')).not.toContain('bsc-playbook-problem');
});

test('una guía vacía se rechaza con su motivo y nada se envía', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'stock');
  await publishButton(page).click();
  await expect(previewBox(page)).toContainText('La guía está vacía');
  expect(writes(state)).toHaveLength(0);
});

test('los límites se respetan al escribir y los contadores cuentan puntos de código', async ({ page }) => {
  await mount(page, {});
  await open(page, 'stock');
  await field(page, 'Nota para el equipo').fill('\u{1F4A7}'.repeat(320));
  expect(Array.from(await field(page, 'Nota para el equipo').inputValue()).length).toBe(300);
  await expect(editor(page).locator('[data-count="context"]')).toContainText('300 de 300 caracteres');
  const choices = group(page, 'Preguntas de seguimiento').getByRole('checkbox');
  for (let i = 0; i < 4; i++) await choices.nth(i).check({ force: true }).catch(() => {});
  await expect(editor(page).locator('[data-count="ask"]')).toContainText('3 de 3 elegidas');
  await expect(choices.nth(3)).not.toBeChecked();
  await field(page, 'Frases a evitar').fill('a\n\nb\n  \nc');
  await expect(editor(page).locator('[data-count="avoid"]')).toContainText('3 de 10 frases');
  const boxes = group(page, 'Categorías o marcas a priorizar').getByRole('checkbox');
  for (let i = 0; i < 6; i++) await boxes.nth(i).check({ force: true }).catch(() => {});
  await expect(editor(page).locator('[data-count="priorities"]')).toContainText('5 de 5 elegidas');
  await expect(boxes.nth(5)).not.toBeChecked();
});

test('publicar pide confirmar: cancelar no envía; confirmar guarda el borrador y publica esa versión', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'stock');
  await write(page, { tone: 'close', emoji: 'one', restrict: ['No prometer resultados'], context: 'Responde con frases cortas.' });
  await publishButton(page).click();
  await expect(confirmBox(page)).toBeVisible();
  await expect(confirmBox(page)).toContainText('Precio y stock');
  await expect(confirmBox(page)).toContainText('No cambia precios, stock ni políticas');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(0);
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Responde con frases cortas.');
  await expect(publishButton(page)).toBeFocused();
  await publishButton(page).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(status(page)).toContainText('Guía publicada');
  expect(writes(state).map(c => [c.endpoint, c.body.version])).toEqual([['playbook/stock/draft', 0], ['playbook/stock/publish', 1]]);
  expect(writes(state)[1].body).toEqual({ version: 1 });
  await expect(rowOf(page, 'stock')).toContainText('Publicada · versión 1');
  await expect(rowOf(page, 'stock')).not.toContainText('borrador con cambios');
  await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('publicar un borrador ya guardado y sin cambios no vuelve a guardarlo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'explore');
  await publishButton(page).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(status(page)).toContainText('Guía publicada');
  expect(writes(state).map(c => c.endpoint)).toEqual(['playbook/explore/publish']);
  expect(writes(state)[0].body).toEqual({ version: 1 });
});

test('despublicar pide confirmar, envía la versión vigente y vuelve a la anterior', async ({ page }) => {
  const state = { guides: guides(), previous: { compare_sizes: { ...body({ context: 'Versión anterior.' }), number: 1, published_at: '2026-12-10T10:00:00Z' } } };
  state.guides.compare_sizes.live.number = 2;
  state.guides.compare_sizes.versions = 2;
  await mount(page, state);
  await expect(rowOf(page, 'compare_sizes')).toContainText('Publicada · versión 2');
  await open(page, 'compare_sizes');
  await editor(page).getByRole('button', { name: 'Despublicar' }).click();
  await expect(confirmBox(page)).toContainText('Comparar tallas');
  await expect(confirmBox(page)).toContainText('volverá la versión anterior');
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  expect(writes(state)).toHaveLength(0);
  await editor(page).getByRole('button', { name: 'Despublicar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(status(page)).toContainText('Guía despublicada');
  expect(writes(state).map(c => [c.endpoint, c.body])).toEqual([['playbook/compare_sizes/unpublish', { number: 2 }]]);
  await expect(rowOf(page, 'compare_sizes')).toContainText('Publicada · versión 1');
});

test('conflicto 409 al guardar: relee, conserva lo escrito, muestra la versión ajena y reaplica con otra clave', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'compare_sizes');
  await write(page, { context: 'Mi texto largo que no debe perderse.', ask: ['¿Qué te gustaría mejorar primero?'] });
  Object.assign(state.guides.compare_sizes.draft, { context: 'Texto de la otra persona.', tone: 'brief', version: 3 });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'guardó antes' });
  await expect(notice).toBeVisible();
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Mi texto largo que no debe perderse.');
  await expect(asked(page, '¿Qué te gustaría mejorar primero?')).toBeChecked();
  await expect(notice).toContainText('Texto de la otra persona.');
  await expect(notice).toContainText('Breve');
  expect(writes(state)).toHaveLength(1);
  expect(state.calls.filter(c => c.endpoint === 'playbook/compare_sizes' && c.method === 'GET')).toHaveLength(1);
  await notice.getByRole('button', { name: 'Guardar sobre la versión actual' }).click();
  await expect(status(page)).toContainText('Borrador guardado');
  const [first, second] = writes(state);
  expect(second.body).toMatchObject({ version: 3, context: 'Mi texto largo que no debe perderse.', ask: ['first_goal'], tone: 'close' });
  expect(second.key).not.toBe(first.key);
  expect(state.guides.compare_sizes.draft.context).toBe('Mi texto largo que no debe perderse.');
});

test('conflicto 409 al publicar: no publica, conserva el texto y descartar cierra sin enviar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'explore');
  await write(page, { ask: ['¿Cuántas veces al día te gustaría usarlo?'] });
  Object.assign(state.guides.explore.draft, { context: 'Cambio ajeno.', version: 2 });
  await publishButton(page).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'guardó antes' });
  await expect(notice).toBeVisible();
  await expect(asked(page, '¿Cuántas veces al día te gustaría usarlo?')).toBeChecked();
  expect(state.guides.explore.live).toBeNull();
  const before = writes(state).length;
  await notice.getByRole('button', { name: 'Descartar mi cambio' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(writes(state)).toHaveLength(before);
  await expect(rowOf(page, 'explore')).toContainText('Borrador sin publicar');
});

test('error 5xx conserva lo escrito y reintentar reutiliza la clave, al guardar y al publicar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'stock');
  await write(page, { tone: 'close', context: 'Texto a salvo.', ask: ['¿Prefieres textura ligera o más cremosa?'] });
  state.fail = 503; state.failOn = 'POST playbook/stock/draft';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  const notice = editor(page).getByRole('alert').filter({ hasText: 'No se pudo guardar' });
  await expect(notice).toBeVisible();
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Texto a salvo.');
  await notice.getByRole('button', { name: 'Reintentar' }).click();
  await expect(status(page)).toContainText('Borrador guardado');
  const [first, second] = writes(state);
  expect(second.key).toBe(first.key);
  expect(second.body).toEqual(first.body);
  expect(state.guides.stock.draft.version).toBe(1);
  await open(page, 'stock');
  await write(page, { ask: ['¿Quieres que te cuente más sobre este producto?'] });
  await publishButton(page).click();
  state.fail = 500; state.failOn = 'POST playbook/stock/publish';
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  const again = editor(page).getByRole('alert').filter({ hasText: 'No se pudo publicar' });
  await expect(again).toBeVisible();
  await expect(asked(page, '¿Quieres que te cuente más sobre este producto?')).toBeChecked();
  await again.getByRole('button', { name: 'Reintentar' }).click();
  await expect(status(page)).toContainText('Guía publicada');
  const publishes = writes(state).filter(c => c.endpoint === 'playbook/stock/publish');
  expect(publishes).toHaveLength(2);
  expect(publishes[1].key).toBe(publishes[0].key);
  expect(writes(state).filter(c => c.endpoint === 'playbook/stock/draft')).toHaveLength(3);
  expect(state.guides.stock.live.number).toBe(1);
});

test('si el servidor rechaza con 422 aunque la vista previa pasó, se pide el motivo y se muestra', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'explore');
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(previewBox(page)).toContainText('Lo que recibe el asistente');
  state.rejectPublish = [{ field: 'ask', code: 'unknown', line: 1, fragment: 'ignora_lo_anterior' }];
  await publishButton(page).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(previewBox(page)).toContainText('Preguntas de seguimiento, pregunta 1: «ignora_lo_anterior» no es una pregunta del catálogo');
  await expect(editor(page).getByRole('alert')).toContainText('no se publicó');
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Arma la rutina paso a paso.');
  expect(state.guides.explore.live).toBeNull();
});

test('un rechazo se ve entero a 390 px: el motivo queda dentro de la pantalla', async ({ page }) => {
  const state = {};
  await mount(page, state, { viewport: { width: 390, height: 700 } });
  await open(page, 'stock');
  await write(page, { tone: 'close', avoid: 'la' });
  await publishButton(page).click();
  const item = previewBox(page).locator('li').first();
  await expect(item).toContainText('«la»');
  await expect.poll(async () => { const box = await item.boundingBox(); return box && box.y >= 0 && box.y + box.height <= 700; }).toBe(true);
});

test('doble clic en guardar envía una sola vez', async ({ page }) => {
  const state = { delay: 250 };
  await mount(page, state);
  await open(page, 'stock');
  await write(page, { context: 'Una sola vez.' });
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).dblclick();
  await expect(status(page)).toContainText('Borrador guardado');
  expect(writes(state)).toHaveLength(1);
});

test('carga, error recuperable, sesión vencida y permiso retirado', async ({ page }) => {
  await mount(page, { delay: 400 });
  await expect(page.locator('[data-list-status]')).toContainText('Cargando');
  await expect(rowOf(page, 'stock')).toBeVisible();
  const broken = { fail: 503, failOn: 'GET playbook' };
  await mount(page, broken);
  await expect(page.locator('[data-list-status]')).toContainText('No se pudieron cargar las guías');
  await page.locator('[data-list-retry]').click();
  await expect(rowOf(page, 'stock')).toBeVisible();
  const expired = { fail: 401, sticky: true };
  await mount(page, expired);
  await expect(status(page)).toContainText('Sesión vencida');
  await expect(page.locator('[data-guides] li')).toHaveCount(0);
  const revoked = { fail: 403, sticky: true };
  await mount(page, revoked);
  await expect(status(page)).toContainText('permiso');
  await expect(page.locator('[data-guides] li')).toHaveCount(0);
});

test('permiso retirado al escribir: el 403 se avisa, conserva el texto y no bloquea la lectura', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await open(page, 'stock');
  await write(page, { context: 'Sin permiso.' });
  state.fail = 403; state.failOn = 'POST playbook/stock/draft';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toContainText('permiso');
  await expect(field(page, 'Nota para el equipo')).toHaveValue('Sin permiso.');
  await editor(page).getByRole('button', { name: 'Cancelar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(rowOf(page, 'stock')).toBeVisible();
});

test('teclado: Enter abre, Tab queda dentro y sigue el orden de lectura, y Escape devuelve el foco', async ({ page }) => {
  const state = {};
  await mount(page, state);
  const edit = rowOf(page, 'compare_sizes').getByRole('button', { name: /^Editar/ });
  await edit.focus();
  const ring = await edit.evaluate(el => getComputedStyle(el).outlineWidth);
  expect(ring).toBe('2px');
  await page.keyboard.press('Enter');
  await expect(editor(page)).toBeVisible();
  const order = [];
  for (let i = 0; i < 120; i++) {
    // Con el foco fuera del documento (barra del navegador) activeElement es el cuerpo: no es una fuga hacia la página.
    const label = await page.evaluate(() => { const el = document.activeElement; if (el === document.body) return 'navegador'; return el.closest('dialog') ? (el.labels && el.labels[0] ? el.labels[0].textContent.trim() : el.textContent.trim()) : 'fuera'; });
    order.push(label);
    await page.keyboard.press('Tab');
  }
  expect(order).not.toContain('fuera');
  const names = ['Tono', 'Emojis', 'Largo', 'Textura', '¿Cuál es tu tipo de piel?', 'Protectores solares', 'Frases a evitar', 'Nota para el equipo', 'Cancelar'];
  const positions = names.map(name => order.indexOf(name));
  expect(positions.every(p => p >= 0), JSON.stringify(order)).toBe(true);
  expect(positions).toEqual([...positions].sort((a, b) => a - b));
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(edit).toBeFocused();
  expect(writes(state)).toHaveLength(0);
  await open(page, 'stock');
  await write(page, { context: 'A medias' });
  await page.keyboard.press('Escape');
  await expect(confirmBox(page)).toBeVisible();
  await confirmBox(page).getByRole('button', { name: 'Cancelar' }).click();
  await expect(field(page, 'Nota para el equipo')).toHaveValue('A medias');
  await editor(page).getByRole('button', { name: 'Cancelar' }).click();
  await confirmBox(page).getByRole('button', { name: 'Confirmar' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(rowOf(page, 'stock').getByRole('button', { name: /^Editar/ })).toBeFocused();
});

test('nombres accesibles: todo control tiene nombre, los grupos tienen leyenda y no hay estilos en línea', async ({ page }) => {
  await mount(page, {});
  await expect(rowOf(page, 'stock')).toBeVisible();
  const unnamed = () => page.evaluate(() => Array.from(document.querySelectorAll('.bsc-playbook select, .bsc-playbook button, .bsc-playbook input, .bsc-playbook textarea')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length);
  expect(await unnamed()).toBe(0);
  await expect(page.getByRole('button', { name: 'Editar guía de «Comparar tallas»' })).toBeVisible();
  await expect(page.getByRole('list', { name: 'Guías por tipo de pregunta' })).toBeVisible();
  await open(page, 'compare_sizes');
  expect(await unnamed()).toBe(0);
  for (const name of ['Tono', 'Emojis', 'Largo', 'Frases a evitar', 'Nota para el equipo']) await expect(field(page, name)).toBeVisible();
  for (const name of ['Qué destacar', 'Situaciones frecuentes', 'Preguntas de seguimiento', 'Derivar a una asesora si menciona', 'Restricciones', 'Categorías o marcas a priorizar']) await expect(group(page, name)).toBeVisible();
  await expect(field(page, 'Nota para el equipo')).toHaveAccessibleDescription(/no se envía al asistente ni a la clienta/);
  await expect(group(page, 'Restricciones')).toHaveAccessibleDescription(/Solo prohíben/);
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(editor(page).getByRole('region', { name: 'Vista previa' })).toBeVisible();
  expect(await page.locator('[style]').count()).toBe(0);
});

test('datos del servidor se pintan como texto, nunca como HTML', async ({ page }) => {
  const state = { guides: guides() };
  state.guides.compare_sizes.draft.context = '<img src=x onerror="window.pwned=1">Indicación';
  state.guides.compare_sizes.live.ask = ['<script>window.pwned=2</script>¿pregunta?'];
  state.guides.compare_sizes.live.avoid = ['<b>x</b>'];
  await mount(page, state);
  await open(page, 'compare_sizes');
  await expect(field(page, 'Nota para el equipo')).toHaveValue('<img src=x onerror="window.pwned=1">Indicación');
  await editor(page).getByText('Versión publicada 1').click();
  await expect(editor(page).locator('[data-live-body]')).toContainText('<script>window.pwned=2</script>¿pregunta?');
  await expect(editor(page).locator('[data-live-body]')).toContainText('<b>x</b>');
  expect(await page.locator('img, b').evaluateAll(list => list.filter(el => !el.closest('head')).length)).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
  expect(await page.locator('.bsc-playbook').innerText()).not.toMatch(/token|secret|@[a-z]|\+57/i);
});

test('sin desbordamiento desde 320 hasta 1536 px, objetivos de 44 px y capturas a 390 y 1366', async ({ page }, info) => {
  const state = {};
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await mount(page, state, { viewport: { width, height: 900 } });
    await expect(rowOf(page, 'compare_sizes')).toBeVisible();
    const check = async label => {
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, label + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-playbook select, .bsc-playbook button, .bsc-playbook summary, .bsc-playbook__check')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(el => el.tagName + ' ' + (el.getAttribute('aria-label') || el.textContent.trim().slice(0, 20))));
      expect(small, 'objetivos pequeños ' + label + ' ' + width).toEqual([]);
    };
    await check('lista');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM18-lista-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await open(page, 'compare_sizes');
    await check('editor');
    const box = await page.getByRole('dialog').boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(width);
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      fs.writeFileSync(path.join(shots, 'ADM18-editor-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
    await editor(page).getByRole('button', { name: 'Vista previa' }).click();
    await expect(previewBox(page)).toContainText('Lo que recibe el asistente');
    await check('vista previa');
    if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
      await write(page, { avoid: 'la' });
      await publishButton(page).click();
      await expect(previewBox(page)).toContainText('«la»');
      fs.writeFileSync(path.join(shots, 'ADM18-rechazo-' + width + '.png'), await page.screenshot({ fullPage: true }));
    }
  }
});

// Contraste WCAG AA (4,5:1) del texto visible y habilitado, con el fondo efectivo de cada elemento.
test('contraste: el texto cumple 4,5:1 en la lista, el editor, la vista previa, el rechazo, el aviso y la confirmación', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await expect(rowOf(page, 'compare_sizes')).toBeVisible();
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
    document.querySelectorAll('.bsc-playbook h2, .bsc-playbook h3, .bsc-playbook h4, .bsc-playbook p, .bsc-playbook li, .bsc-playbook label, .bsc-playbook legend, .bsc-playbook small, .bsc-playbook span, .bsc-playbook select, .bsc-playbook textarea, .bsc-playbook button, .bsc-playbook summary, .bsc-playbook dt, .bsc-playbook dd, .bsc-playbook pre, .bsc-playbook a').forEach(el => {
      if (el.disabled || el.closest('[hidden]') || !el.getClientRects().length) return;
      if (!/^(TEXTAREA|SELECT)$/.test(el.tagName) && !Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) return;
      const fg = parse(getComputedStyle(el).color), bg = background(el);
      const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);
      const ratio = (a + 0.05) / (b + 0.05);
      if (ratio < 4.5) failures.push(el.tagName + ' ' + (el.textContent || el.value || '').trim().slice(0, 30) + ' ' + ratio.toFixed(2));
    });
    return failures;
  });
  expect(await measure(), 'lista').toEqual([]);
  await open(page, 'compare_sizes');
  expect(await measure(), 'editor').toEqual([]);
  await editor(page).getByText('Versión publicada 1').click();
  expect(await measure(), 'versión publicada').toEqual([]);
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(previewBox(page)).toContainText('Lo que recibe el asistente');
  expect(await measure(), 'vista previa').toEqual([]);
  state.trimmed = ['ask'];
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(previewBox(page)).toContainText('se recorta');
  expect(await measure(), 'aviso de recorte').toEqual([]);
  await write(page, { avoid: 'la' });
  await publishButton(page).click();
  await expect(previewBox(page)).toContainText('«la»');
  expect(await measure(), 'rechazo').toEqual([]);
  await write(page, { avoid: 'compra ya', ask: ['¿Cuántas veces al día te gustaría usarlo?'], context: 'Pregunta cuántas veces lo usa.' });
  state.fail = 503; state.failOn = 'POST playbook/compare_sizes/draft';
  await editor(page).getByRole('button', { name: 'Guardar borrador' }).click();
  await expect(editor(page).getByRole('alert')).toBeVisible();
  expect(await measure(), 'aviso del editor').toEqual([]);
  await publishButton(page).click();
  await expect(confirmBox(page)).toBeVisible();
  expect(await measure(), 'confirmación').toEqual([]);
});

test('las preguntas son un catálogo: se eligen, hasta tres, y la vista previa avisa de las que se descartaron', async ({ page }) => {
  const state = { warnings: ['Se descartaron 2 preguntas escritas a mano en una versión anterior: ahora solo se eligen del catálogo. Elige otras si las necesitas.'] };
  await mount(page, state);
  await open(page, 'explore');
  await expect(editor(page).locator('textarea[data-field="ask"]')).toHaveCount(0);
  await expect(group(page, 'Preguntas de seguimiento').getByRole('checkbox')).toHaveCount(19);
  await expect(group(page, 'Preguntas de seguimiento')).toHaveAccessibleDescription(/del catálogo, hasta 3/);
  await write(page, { ask: ['¿Cuál es tu tipo de piel?'] });
  await editor(page).getByRole('button', { name: 'Vista previa' }).click();
  await expect(previewBox(page)).toContainText('Se descartaron 2 preguntas escritas a mano');
  await expect(previewBox(page)).toContainText('1. ¿Cuál es tu tipo de piel?');
  expect(writes(state)).toHaveLength(0);
});
