const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_ADM14_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  ajustes: { 'bsc-chat-channels': { slug: 'bsc-chat-channels', label: 'Activación de canales', section: 'ajustes' } }
};

// Valores de ensayo: ninguno es una credencial real. Cada uno lleva una marca única para buscarlo en el DOM y en la red.
const SECRETS = {
  meta_token: 'TESTTOKEN_ADM14_' + 'x'.repeat(30),
  meta_app: 'a1b2c3d4e5f60718293a4b5c6d7e8f90',
  meta_verify: 'verify-ADM14-frase-de-ensayo',
  encryption: Buffer.alloc(32, 7).toString('base64'),
  whatsapp_account: '1234567890',
  instagram_account: '9876543210',
  web_enabled: '1'
};
const MARKS = [SECRETS.meta_token, SECRETS.meta_app, SECRETS.meta_verify, SECRETS.encryption, 'frase-de-ensayo'];
const NAMES = {
  meta_token: 'BSC_CHAT_META_TOKEN', meta_app: 'BSC_CHAT_META_APP_SECRET', meta_verify: 'BSC_CHAT_META_VERIFY_TOKEN', encryption: 'BSC_CHAT_ENCRYPTION_KEY',
  whatsapp_account: 'BSC_CHAT_WHATSAPP_ACCOUNT', instagram_account: 'BSC_CHAT_INSTAGRAM_ACCOUNT', web_enabled: 'BSC_CHAT_WEB_ENABLED'
};
const AT = '2026-12-18T15:30:00Z';

// Hechos locales de un canal completo. Lo que no se nombra queda como en el canal sin registros.
const NONE = { webhook_verified_at: null, templates: { approved: 0, expected: 3 }, last_inbound_at: null, last_outbound_at: null };
const DONE = { webhook_verified_at: AT, templates: { approved: 3, expected: 3 }, last_inbound_at: AT, last_outbound_at: AT };
const NONE_IG = { webhook_verified_at: null, last_inbound_at: null, last_outbound_at: null };
const DONE_IG = { webhook_verified_at: AT, last_inbound_at: AT, last_outbound_at: AT };
const WEB_DONE = { last_inbound_at: AT, last_outbound_at: AT, pause_covers: true };

// Ejecuta la clase PHP real con lectores de ensayo y devuelve su JSON. Así la pantalla se prueba contra la respuesta real.
function run(scenario, op = 'summarize', channels = ['whatsapp', 'instagram', 'web']) {
  const code = `
    define('ABSPATH', __DIR__);
    require $argv[1] . '/src/Application/OperationRejected.php';
    require $argv[1] . '/src/Application/Operations/ChannelChecklist.php';
    $s = json_decode($argv[2], true);
    $names = $s['names'];
    $check = new BSC\\Chat\\Application\\Operations\\ChannelChecklist(
      static function ( string $id ) use ( $s ): ?string {
        if ( in_array( $id, $s['throws'] ?? array(), true ) ) { throw new RuntimeException( 'lector caido' ); }
        return $s['secrets'][ $id ] ?? null;
      },
      static fn( string $id ): ?string => $names[ $id ] ?? null,
      static function ( string $channel ) use ( $s ): array {
        $facts = $s['facts'][ $channel ] ?? array();
        if ( 'throw' === $facts ) { throw new RuntimeException( 'fuente caida' ); }
        return $facts;
      }
    );
    try {
      if ( 'summarize' === $argv[3] ) { echo json_encode( $check->summarize( $s['account'] ?? 1, $s['team'] ?? 1, json_decode( $argv[4], true ) ) ); }
      else { $check->assert_ready( $s['account'] ?? 1, $s['team'] ?? 1, substr( $argv[3], 13 ) ); echo json_encode( array( 'ready' => true ) ); }
    } catch ( BSC\\Chat\\Application\\OperationRejected $e ) { echo json_encode( array( 'rejected' => $e->reason ) ); }
  `;
  const result = spawnSync(php, ['-r', code, plugin, JSON.stringify({ names: NAMES, ...scenario }), op, JSON.stringify(channels)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
  return JSON.parse(result.stdout);
}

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
    require $argv[1] . '/views/channels.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// Escenarios con nombre.
const EMPTY = { secrets: {}, facts: { whatsapp: NONE, instagram: NONE_IG, web: { last_inbound_at: null, last_outbound_at: null, pause_covers: false } } };
const PARTIAL = {
  secrets: SECRETS,
  facts: { whatsapp: { ...DONE, templates: { approved: 1, expected: 3 }, last_outbound_at: null }, instagram: { ...DONE_IG, last_outbound_at: null }, web: { ...WEB_DONE, pause_covers: false } }
};
const COMPLETE = { secrets: SECRETS, facts: { whatsapp: DONE, instagram: DONE_IG, web: WEB_DONE } };

// Servidor sintético: devuelve lo que calculó la clase PHP real y registra todo lo que pasa por la red.
async function mount(page, state, options = {}) {
  state.calls = state.calls || [];
  state.bodies = state.bodies || [];
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    state.calls.push({ endpoint, method: req.method(), url: req.url(), post: req.postData(), nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    if (state.fail && (state.sticky || state.fail)) { const status = state.fail; if (!state.sticky) state.fail = 0; state.bodies.push('{}'); return route.fulfill({ status, json: {} }); }
    if (endpoint !== 'channel-setup' || req.method() !== 'GET') return route.fulfill({ status: 404, json: {} });
    const body = state.raw || run(state.scenario || EMPTY, 'summarize', state.channels);
    const text = JSON.stringify(body);
    state.bodies.push(text);
    return route.fulfill({ contentType: 'application/json', body: text });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/channels.css') });
  for (const file of ['api.js', 'channels.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const card = (page, channel) => page.locator('[data-channel="' + channel + '"]');
const step = (page, channel, id) => card(page, channel).locator('[data-step="' + id + '"]');
const status = page => page.locator('[data-status]');
const refresh = page => page.getByRole('button', { name: 'Actualizar', exact: true });

test('lista los tres canales con su estado en texto y muestra la navegación', async ({ page }) => {
  await mount(page, { scenario: PARTIAL });
  await expect(page.getByRole('heading', { name: 'Activación de canales', level: 2 })).toBeVisible();
  await expect(page.locator('[data-channels] > li')).toHaveCount(3);
  await expect(card(page, 'whatsapp')).toContainText('WhatsApp');
  await expect(card(page, 'whatsapp')).toContainText('Configuración parcial');
  await expect(card(page, 'instagram')).toContainText('Configuración parcial');
  await expect(card(page, 'web')).toContainText('Chat web');
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Ajustes' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.bsc-channels__hint').first()).toContainText('no envía mensajes ni llama a Meta');
  await expect(page.locator('.bsc-channels__hint').first()).toContainText('Los secretos nunca se muestran');
});

test('canal sin configurar: nombra cada ajuste que falta y el resto queda bloqueado', async ({ page }) => {
  await mount(page, { scenario: EMPTY });
  const wa = card(page, 'whatsapp');
  await expect(wa).toContainText('Sin configurar');
  const config = step(page, 'whatsapp', 'config');
  await expect(config).toContainText('Configuración presente');
  await expect(config).toContainText('Pendiente');
  for (const name of ['BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_META_TOKEN', 'BSC_CHAT_META_APP_SECRET', 'BSC_CHAT_META_VERIFY_TOKEN', 'BSC_CHAT_ENCRYPTION_KEY']) {
    await expect(config.locator('[data-setting="' + name + '"]')).toContainText('Falta');
  }
  for (const id of ['webhook', 'templates', 'inbound', 'outbound']) {
    await expect(step(page, 'whatsapp', id)).toContainText('Pendiente');
    await expect(step(page, 'whatsapp', id)).toContainText('Primero completa la configuración');
  }
  await expect(wa.locator('[data-next]')).toContainText('Siguiente paso');
  await expect(wa.locator('[data-next]')).toContainText('Configuración presente');
  await expect(wa.locator('[data-activation]')).toContainText('No se puede activar');
  await expect(wa.locator('[data-activation]')).toContainText('5 pasos pendientes');
  // Instagram y web nombran sus propios ajustes.
  await expect(step(page, 'instagram', 'config').locator('[data-setting="BSC_CHAT_INSTAGRAM_ACCOUNT"]')).toContainText('Falta');
  await expect(step(page, 'web', 'config').locator('[data-setting="BSC_CHAT_WEB_ENABLED"]')).toContainText('Falta');
});

test('canal parcialmente configurado: cada paso refleja su evidencia y el siguiente paso es el primero pendiente', async ({ page }) => {
  await mount(page, { scenario: PARTIAL });
  await expect(step(page, 'whatsapp', 'config')).toContainText('Cumplido');
  await expect(step(page, 'whatsapp', 'webhook')).toContainText('Cumplido');
  await expect(step(page, 'whatsapp', 'webhook')).toContainText(/18 de dic/);
  await expect(step(page, 'whatsapp', 'templates')).toContainText('Pendiente');
  await expect(step(page, 'whatsapp', 'templates')).toContainText('Aprobadas: 1 de 3');
  await expect(step(page, 'whatsapp', 'inbound')).toContainText('Cumplido');
  await expect(step(page, 'whatsapp', 'outbound')).toContainText('Pendiente');
  await expect(step(page, 'whatsapp', 'outbound')).toContainText('Todavía no se envió ningún mensaje de prueba');
  await expect(card(page, 'whatsapp').locator('[data-next]')).toContainText('Plantillas aprobadas');
  await expect(card(page, 'whatsapp').locator('[data-next]')).toContainText('plantillas');
  await expect(card(page, 'whatsapp').locator('[data-activation]')).toContainText('2 pasos pendientes');
  // Instagram no usa plantillas: el paso no aplica y no cuenta.
  await expect(step(page, 'instagram', 'templates')).toContainText('No aplica');
  await expect(card(page, 'instagram').locator('[data-next]')).toContainText('Mensaje de prueba enviado');
  await expect(card(page, 'instagram').locator('[data-activation]')).toContainText('1 paso pendiente');
});

test('canal completo: todo cumplido, sin siguiente paso y listo para activar', async ({ page }) => {
  await mount(page, { scenario: COMPLETE });
  for (const id of ['config', 'webhook', 'templates', 'inbound', 'outbound']) await expect(step(page, 'whatsapp', id)).toContainText('Cumplido');
  await expect(card(page, 'whatsapp')).toContainText('Completo');
  await expect(card(page, 'whatsapp').locator('[data-next]')).toHaveCount(0);
  await expect(card(page, 'whatsapp').locator('[data-activation]')).toContainText('Listo para activar');
  await expect(card(page, 'instagram').locator('[data-activation]')).toContainText('Listo para activar');
  await expect(card(page, 'web').locator('[data-activation]')).toContainText('Listo para activar');
  await expect(page.locator('[data-channels] button')).toHaveCount(0);
});

test('el canal web muestra la pausa del Centro de control como prerrequisito pendiente y no se puede activar', async ({ page }) => {
  await mount(page, { scenario: PARTIAL });
  const web = card(page, 'web');
  await expect(step(page, 'web', 'webhook')).toContainText('No aplica');
  await expect(step(page, 'web', 'templates')).toContainText('No aplica');
  const pause = step(page, 'web', 'pause');
  await expect(pause).toContainText('Prerrequisito de producción');
  await expect(pause).toContainText('Pendiente');
  await expect(pause).toContainText('solo cubre WhatsApp e Instagram');
  await expect(web.locator('[data-next]')).toContainText('pausa');
  await expect(web.locator('[data-activation]')).toContainText('No se puede activar');
  await expect(web.locator('[data-activation]')).toContainText('1 paso pendiente');
  await expect(card(page, 'whatsapp').locator('[data-step="pause"]')).toHaveCount(0);
});

test('secreto presente: se informa su estado sin mostrar el valor ni en el DOM ni en la red', async ({ page }) => {
  const state = { scenario: COMPLETE };
  await mount(page, state);
  const token = step(page, 'whatsapp', 'config').locator('[data-setting="BSC_CHAT_META_TOKEN"]');
  await expect(token).toContainText('Presente');
  await expect(token).toContainText('forma correcta');
  await expect(token).toContainText('validez ante Meta sin comprobar');
  await expect(step(page, 'whatsapp', 'config').locator('[data-setting="BSC_CHAT_META_APP_SECRET"]')).toContainText('Presente');
  const html = await page.content();
  const text = await page.evaluate(() => document.documentElement.innerText + ' ' + Array.from(document.querySelectorAll('*')).flatMap(el => Array.from(el.attributes).map(a => a.value)).join(' '));
  for (const mark of MARKS) {
    expect(html, 'DOM ' + mark).not.toContain(mark);
    expect(text, 'texto ' + mark).not.toContain(mark);
    for (const body of state.bodies) expect(body, 'respuesta ' + mark).not.toContain(mark);
    for (const call of state.calls) { expect(call.url + (call.post || ''), 'petición ' + mark).not.toContain(mark); }
  }
  expect(await page.evaluate(() => JSON.stringify([localStorage, sessionStorage]) + document.cookie)).not.toMatch(/TESTTOKEN|verify-ADM14/);
  expect(state.calls.every(call => call.method === 'GET' && call.endpoint === 'channel-setup' && call.nonce === 'fixture-nonce')).toBe(true);
});

test('un secreto con forma incorrecta se avisa por su nombre y el paso queda pendiente', async ({ page }) => {
  const bad = { ...SECRETS, meta_app: 'no-es-hexadecimal-TESTBAD-1', meta_token: 'corto' };
  const state = { scenario: { secrets: bad, facts: COMPLETE.facts } };
  await mount(page, state);
  const config = step(page, 'whatsapp', 'config');
  await expect(config).toContainText('Pendiente');
  await expect(config.locator('[data-setting="BSC_CHAT_META_APP_SECRET"]')).toContainText('Forma incorrecta');
  await expect(config.locator('[data-setting="BSC_CHAT_META_TOKEN"]')).toContainText('Forma incorrecta');
  await expect(config.locator('[data-setting="BSC_CHAT_META_VERIFY_TOKEN"]')).toContainText('Presente');
  await expect(config).toContainText('Revisa el formato de');
  expect(await page.content()).not.toContain('TESTBAD');
  for (const body of state.bodies) expect(body).not.toContain('TESTBAD');
});

test('sin evidencia local la pantalla dice «Sin comprobar» y no inventa un cumplimiento', async ({ page }) => {
  // La fuente no guarda ni el reto ni los mensajes: faltan las claves, no vienen vacías.
  await mount(page, { scenario: { secrets: SECRETS, facts: { whatsapp: {}, instagram: {}, web: {} } } });
  for (const id of ['webhook', 'templates', 'inbound', 'outbound']) {
    await expect(step(page, 'whatsapp', id)).toContainText('Sin comprobar');
    await expect(step(page, 'whatsapp', id)).toContainText('No hay evidencia local');
  }
  await expect(step(page, 'whatsapp', 'config')).toContainText('Cumplido');
  await expect(card(page, 'whatsapp').locator('[data-next]')).toContainText('Webhook verificado');
  await expect(card(page, 'whatsapp').locator('[data-activation]')).toContainText('No se puede activar');
  await expect(step(page, 'web', 'pause')).toContainText('Sin comprobar');
});

test('si la fuente de hechos falla, la configuración se sigue mostrando y el resto queda sin comprobar', async ({ page }) => {
  await mount(page, { scenario: { secrets: SECRETS, facts: { whatsapp: 'throw', instagram: DONE_IG, web: WEB_DONE } } });
  await expect(step(page, 'whatsapp', 'config')).toContainText('Cumplido');
  await expect(step(page, 'whatsapp', 'webhook')).toContainText('Sin comprobar');
  await expect(step(page, 'instagram', 'outbound')).toContainText('Cumplido');
  await expect(page.locator('[data-degraded]')).toContainText('No se pudieron leer todos los registros locales');
});

test('el siguiente paso sigue el orden de los pasos en cada caso', async ({ page }) => {
  const cases = [
    [{ ...COMPLETE.facts.whatsapp, webhook_verified_at: null }, 'Webhook verificado'],
    [{ ...COMPLETE.facts.whatsapp, last_inbound_at: null, last_outbound_at: null }, 'Mensaje de prueba recibido'],
    [{ ...COMPLETE.facts.whatsapp, last_outbound_at: null }, 'Mensaje de prueba enviado']
  ];
  for (const [facts, label] of cases) {
    await mount(page, { scenario: { secrets: SECRETS, facts: { ...COMPLETE.facts, whatsapp: facts } }, channels: ['whatsapp'] });
    await expect(card(page, 'whatsapp').locator('[data-next]')).toContainText(label);
  }
});

test('carga, vacío, error recuperable y éxito', async ({ page }) => {
  const slow = { scenario: COMPLETE, delay: 400 };
  await mount(page, slow);
  await expect(page.locator('[data-load]')).toBeVisible();
  await expect(page.locator('[data-load]')).toContainText('Cargando');
  await expect(card(page, 'whatsapp')).toBeVisible();
  await expect(page.locator('[data-load]')).toBeHidden();

  await mount(page, { raw: { channels: [], degraded: false } });
  await expect(page.locator('[data-empty]')).toContainText('No hay canales para mostrar');

  const flaky = { scenario: COMPLETE, fail: 503 };
  await mount(page, flaky);
  await expect(page.locator('[data-load]')).toContainText('No se pudo leer');
  await expect(page.getByRole('button', { name: 'Reintentar' })).toBeVisible();
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(card(page, 'whatsapp')).toBeVisible();
  await expect(status(page)).toContainText('Lista actualizada');

  // Un error al actualizar conserva lo que ya se veía.
  await refresh(page).click();
  await expect(status(page)).toContainText('Lista actualizada');
  flaky.fail = 503;
  await refresh(page).click();
  await expect(page.locator('[data-notice]')).toContainText('No se pudo actualizar');
  await expect(card(page, 'whatsapp')).toBeVisible();
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await expect(page.locator('[data-notice]')).toBeHidden();
});

test('permiso retirado o sesión vencida: se retira el contenido y se explica', async ({ page }) => {
  await mount(page, { fail: 401, sticky: true });
  await expect(status(page)).toContainText('Sesión vencida');
  await expect(page.locator('[data-channels] > li')).toHaveCount(0);
  await mount(page, { fail: 403, sticky: true });
  await expect(status(page)).toContainText('permiso');
  await expect(page.locator('[data-channels] > li')).toHaveCount(0);
  // Retirado a mitad de uso: al actualizar, el contenido desaparece.
  const state = { scenario: COMPLETE };
  await mount(page, state);
  await expect(card(page, 'whatsapp')).toBeVisible();
  state.fail = 403;
  await refresh(page).click();
  await expect(status(page)).toContainText('permiso');
  await expect(page.locator('[data-channels] > li')).toHaveCount(0);
  await expect(refresh(page)).toHaveCount(0);
});

test('no hay ninguna acción que envíe, cambie o llame a Meta: solo se lee', async ({ page }) => {
  const state = { scenario: PARTIAL };
  await mount(page, state);
  await expect(card(page, 'whatsapp')).toBeVisible();
  await refresh(page).click();
  await expect(status(page)).toContainText('Lista actualizada');
  expect(state.calls.length).toBe(2);
  expect(state.calls.every(call => call.method === 'GET' && call.endpoint === 'channel-setup' && !call.post)).toBe(true);
  expect(await page.locator('a[href^="http"], form, input, textarea').count()).toBe(0);
});

test('datos del servidor se pintan como texto, nunca como HTML', async ({ page }) => {
  const evil = '<img src=x onerror="window.pwned=1">';
  await mount(page, { raw: {
    degraded: false,
    channels: [{
      channel: 'whatsapp', state: 'partial', can_activate: false, next: { step: 'config', action: 'set_settings' },
      steps: [{ id: 'config', state: 'pending', detail: 'missing_settings', at: null, settings: [{ id: 'meta_token', name: evil, state: 'missing' }] },
        { id: 'webhook', state: 'done', detail: null, at: '<b>ayer</b>' }]
    }]
  } });
  await expect(step(page, 'whatsapp', 'config').locator('[data-setting]')).toContainText(evil);
  expect(await page.locator('img, b').evaluateAll(list => list.filter(el => !el.closest('head')).length)).toBe(0);
  expect(await page.evaluate(() => window.pwned)).toBeUndefined();
});

test('teclado: el orden de Tab es Actualizar y nada más, el foco se ve y se conserva al actualizar', async ({ page }) => {
  await mount(page, { scenario: PARTIAL });
  await expect(card(page, 'whatsapp')).toBeVisible();
  const button = refresh(page);
  await button.focus();
  expect(await button.evaluate(el => getComputedStyle(el).outlineWidth)).toBe('2px');
  await page.keyboard.press('Enter');
  await expect(status(page)).toContainText('Lista actualizada');
  await expect(button).toBeFocused();
  await page.keyboard.press('Space');
  await expect(status(page)).toContainText('Lista actualizada');
  await expect(button).toBeFocused();
  // Las tarjetas se recorren por encabezados y listas: ninguna es un control, así que Tab sale de la página.
  const stops = [];
  for (let i = 0; i < 8; i++) {
    await page.keyboard.press('Tab');
    stops.push(await page.evaluate(() => { const el = document.activeElement; return el === document.body ? 'navegador' : (el.closest('[data-channels]') ? 'tarjeta' : 'otro'); }));
  }
  expect(stops).not.toContain('tarjeta');
  await expect(page.getByRole('list', { name: 'Canales' })).toBeVisible();
  await expect(page.getByRole('list', { name: 'Pasos de WhatsApp' })).toBeVisible();
  await expect(page.getByRole('region', { name: 'WhatsApp' })).toBeVisible();
  expect(await page.locator('[style]').count()).toBe(0);
  expect(await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-channels button, .bsc-channels select, .bsc-channels input')).filter(el => !(el.getAttribute('aria-label') || el.textContent.trim() || (el.labels && el.labels.length))).length)).toBe(0);
});

test('el estado nunca depende solo del color: cada paso lo dice con texto', async ({ page }) => {
  await mount(page, { scenario: PARTIAL });
  const states = await page.locator('[data-step] [data-step-state]').allTextContents();
  expect(states.length).toBeGreaterThan(10);
  expect(states.every(text => ['Cumplido', 'Pendiente', 'Sin comprobar', 'No aplica'].includes(text.trim()))).toBe(true);
});

test('sin desbordamiento a 320, 390, 768 y 1366 px, objetivos de 44 px y capturas', async ({ page }, info) => {
  const scenarios = { vacio: EMPTY, parcial: PARTIAL, completo: COMPLETE };
  for (const width of [320, 390, 768, 1366]) {
    for (const [name, scenario] of Object.entries(scenarios)) {
      await mount(page, { scenario }, { viewport: { width, height: 900 } });
      await expect(card(page, 'whatsapp')).toBeVisible();
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, name + ' ' + width).toBeLessThanOrEqual(0);
      const small = await page.evaluate(() => Array.from(document.querySelectorAll('.bsc-channels button')).filter(el => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.height < 43.5 || r.width < 43.5); }).map(el => el.textContent.trim()));
      expect(small, 'objetivos pequeños ' + name + ' ' + width).toEqual([]);
      if (shots && info.project.name === 'desktop' && (width === 390 || width === 1366)) {
        fs.writeFileSync(path.join(shots, 'ADM14-' + name + '-' + width + '.png'), await page.screenshot({ fullPage: true }));
      }
    }
  }
  // Un ajuste con un nombre larguísimo no rompe la tarjeta.
  await mount(page, { raw: { degraded: false, channels: [{ channel: 'whatsapp', state: 'partial', can_activate: false, next: { step: 'config', action: 'set_settings' },
    steps: [{ id: 'config', state: 'pending', detail: 'missing_settings', at: null, settings: [{ id: 'meta_token', name: 'BSC_CHAT_' + 'X'.repeat(160), state: 'missing' }] }] }] } }, { viewport: { width: 320, height: 900 } });
  await expect(card(page, 'whatsapp')).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
});

test('contraste: el texto cumple 4,5:1 en vacío, parcial, completo y con aviso', async ({ page }) => {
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
    document.querySelectorAll('.bsc-channels h2, .bsc-channels h3, .bsc-channels p, .bsc-channels li, .bsc-channels span, .bsc-channels small, .bsc-channels button, .bsc-channels strong, .bsc-channels time').forEach(el => {
      if (el.disabled || el.closest('[hidden]') || !el.getClientRects().length) return;
      if (!Array.from(el.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) return;
      const fg = parse(getComputedStyle(el).color), bg = background(el);
      const [a, b] = [luminance(fg), luminance(bg)].sort((x, y) => y - x);
      const ratio = (a + 0.05) / (b + 0.05);
      if (ratio < 4.5) failures.push(el.tagName + ' ' + el.textContent.trim().slice(0, 30) + ' ' + ratio.toFixed(2));
    });
    return failures;
  });
  for (const [name, scenario] of Object.entries({ vacio: EMPTY, parcial: PARTIAL, completo: COMPLETE, sinEvidencia: { secrets: SECRETS, facts: { whatsapp: {}, instagram: 'throw', web: {} } } })) {
    await mount(page, { scenario });
    await expect(card(page, 'whatsapp')).toBeVisible();
    expect(await measure(), name).toEqual([]);
  }
  const state = { scenario: COMPLETE };
  await mount(page, state);
  await expect(card(page, 'whatsapp')).toBeVisible();
  state.fail = 503;
  await refresh(page).click();
  await expect(page.locator('[data-notice]')).toBeVisible();
  expect(await measure(), 'aviso').toEqual([]);
});

// ---- ChannelChecklist (PHP real, sin red ni base de datos) ----

test('PHP · el reto superado cumple el paso y una clave ausente nombra el ajuste', () => {
  const ok = run(COMPLETE, 'summarize', ['whatsapp']).channels[0];
  expect(ok.steps.find(s => s.id === 'webhook')).toMatchObject({ state: 'done', at: AT });
  expect(ok.state).toBe('complete');
  expect(ok.can_activate).toBe(true);
  expect(ok.next).toBeNull();
  const { meta_app, ...rest } = SECRETS;
  const missing = run({ secrets: rest, facts: COMPLETE.facts }, 'summarize', ['whatsapp']).channels[0];
  const config = missing.steps.find(s => s.id === 'config');
  expect(config).toMatchObject({ state: 'pending', detail: 'missing_settings' });
  expect(config.settings.filter(s => s.state === 'missing')).toEqual([{ id: 'meta_app', name: 'BSC_CHAT_META_APP_SECRET', state: 'missing' }]);
  expect(missing.next).toEqual({ step: 'config', action: 'set_settings' });
  // Con la configuración incompleta, la evidencia posterior no se da por buena.
  expect(missing.steps.find(s => s.id === 'webhook')).toMatchObject({ state: 'pending', detail: 'blocked_by_config' });
  expect(missing.can_activate).toBe(false);
});

test('PHP · ninguna salida contiene el valor de un secreto, ni válido ni malformado', () => {
  const scenario = { secrets: { ...SECRETS, meta_app: 'XX-SECRETO-MALFORMADO-XX' }, facts: COMPLETE.facts };
  const text = JSON.stringify(run(scenario));
  for (const mark of [...MARKS, 'SECRETO-MALFORMADO']) expect(text).not.toContain(mark);
  for (const value of ['1234567890', '9876543210']) expect(text).not.toContain(value);
  const cfg = run(scenario, 'summarize', ['whatsapp']).channels[0].steps[0];
  expect(Object.keys(cfg).sort()).toEqual(['at', 'detail', 'id', 'settings', 'state']);
  expect(cfg.settings.every(s => Object.keys(s).sort().join() === 'id,name,state')).toBe(true);
});

test('PHP · la forma de cada ajuste se valida sin llamar a Meta', () => {
  const shape = (id, value) => run({ secrets: { ...SECRETS, [id]: value }, facts: COMPLETE.facts }, 'summarize', [id === 'instagram_account' ? 'instagram' : 'whatsapp']).channels[0].steps[0].settings.find(s => s.id === id).state;
  expect(shape('meta_token', 'EAAB' + 'z'.repeat(40))).toBe('valid');
  expect(shape('meta_token', 'corto')).toBe('malformed');
  expect(shape('meta_token', 'con espacios ' + 'a'.repeat(30))).toBe('malformed');
  expect(shape('meta_app', 'g'.repeat(32))).toBe('malformed');
  expect(shape('meta_app', 'f'.repeat(32))).toBe('valid');
  expect(shape('meta_verify', 'abc')).toBe('malformed');
  expect(shape('meta_verify', 'x'.repeat(129))).toBe('malformed');
  expect(shape('encryption', 'esto no es base64!!')).toBe('malformed');
  expect(shape('encryption', Buffer.alloc(16, 1).toString('base64'))).toBe('malformed');
  expect(shape('whatsapp_account', 'cuenta con espacio')).toBe('malformed');
  expect(shape('instagram_account', '17841400000000000')).toBe('valid');
  expect(shape('meta_token', '   ')).toBe('missing');
});

test('PHP · el canal web exige la bandera encendida y la pausa que lo cubra', () => {
  const web = scenario => run(scenario, 'summarize', ['web']).channels[0];
  const base = { secrets: SECRETS, facts: { web: WEB_DONE } };
  expect(web(base)).toMatchObject({ state: 'complete', can_activate: true });
  const flag = value => web({ secrets: { ...SECRETS, web_enabled: value }, facts: { web: WEB_DONE } }).steps[0].settings.find(s => s.id === 'web_enabled').state;
  expect(flag('0')).toBe('off');
  expect(flag('false')).toBe('off');
  expect(flag('true')).toBe('valid');
  expect(flag('quizás')).toBe('malformed');
  expect(web({ secrets: { ...SECRETS, web_enabled: '0' }, facts: { web: WEB_DONE } }).steps[0].state).toBe('pending');
  const uncovered = web({ secrets: SECRETS, facts: { web: { ...WEB_DONE, pause_covers: false } } });
  expect(uncovered.steps.find(s => s.id === 'pause')).toMatchObject({ state: 'pending', detail: 'not_covered' });
  expect(uncovered.next).toEqual({ step: 'pause', action: 'cover_web_pause' });
  expect(uncovered.can_activate).toBe(false);
  expect(web({ secrets: SECRETS, facts: { web: { last_inbound_at: AT, last_outbound_at: AT } } }).steps.find(s => s.id === 'pause').state).toBe('unchecked');
  expect(uncovered.steps.map(s => s.id)).toEqual(['config', 'webhook', 'templates', 'inbound', 'outbound', 'pause']);
  expect(uncovered.steps.filter(s => s.state === 'not_applicable').map(s => s.id)).toEqual(['webhook', 'templates']);
});

test('PHP · un canal no se activa con pasos pendientes y los datos dudosos no cuentan como cumplidos', () => {
  expect(run(COMPLETE, 'assert_ready:whatsapp')).toEqual({ ready: true });
  expect(run(PARTIAL, 'assert_ready:whatsapp')).toEqual({ rejected: 'conflict' });
  expect(run(EMPTY, 'assert_ready:instagram')).toEqual({ rejected: 'conflict' });
  expect(run(PARTIAL, 'assert_ready:web')).toEqual({ rejected: 'conflict' });
  expect(run({ secrets: SECRETS, facts: { whatsapp: {} } }, 'assert_ready:whatsapp')).toEqual({ rejected: 'conflict' });
  expect(run({ secrets: SECRETS, facts: { whatsapp: 'throw' } }, 'assert_ready:whatsapp')).toEqual({ rejected: 'conflict' });
  expect(run(COMPLETE, 'assert_ready:telegram')).toEqual({ rejected: 'invalid_request' });
  expect(run({ ...COMPLETE, account: 0 })).toEqual({ rejected: 'invalid_request' });
  expect(run({ ...COMPLETE, team: 0 })).toEqual({ rejected: 'invalid_request' });
  expect(run(COMPLETE, 'summarize', ['telegram'])).toEqual({ rejected: 'invalid_request' });
  const dubious = run({ secrets: SECRETS, facts: { whatsapp: { ...DONE, webhook_verified_at: 'ayer', last_inbound_at: 12, templates: { approved: -1, expected: 3 }, last_outbound_at: '2026-12-18 15:30:00' } } }, 'summarize', ['whatsapp']).channels[0];
  for (const id of ['webhook', 'templates', 'inbound', 'outbound']) expect(dubious.steps.find(s => s.id === id)).toMatchObject({ state: 'unchecked', detail: 'invalid_data', at: null });
  const nothing = run({ secrets: SECRETS, facts: { whatsapp: { ...DONE, templates: { approved: 0, expected: 0 } } } }, 'summarize', ['whatsapp']).channels[0];
  expect(nothing.steps.find(s => s.id === 'templates')).toMatchObject({ state: 'pending', detail: 'no_templates' });
  const thrown = run({ secrets: SECRETS, facts: { whatsapp: 'throw', instagram: DONE_IG } }, 'summarize', ['whatsapp', 'instagram']);
  expect(thrown.degraded).toBe(true);
  expect(thrown.channels[0].steps.find(s => s.id === 'webhook')).toMatchObject({ state: 'unchecked', detail: 'source_unavailable' });
  expect(thrown.channels[1].state).toBe('complete');
  expect(run(COMPLETE).degraded).toBe(false);
  expect(run(COMPLETE, 'summarize', ['whatsapp', 'whatsapp']).channels).toHaveLength(1);
});

test('PHP · la capa Application no depende de Infrastructure, WordPress ni la red', () => {
  const source = fs.readFileSync(path.join(plugin, 'src/Application/Operations/ChannelChecklist.php'), 'utf8');
  expect(source).not.toMatch(/Infrastructure|wpdb|getenv|curl|wp_remote|file_get_contents|Secrets::/);
  expect(source).toContain('declare(strict_types=1)');
  expect(source).not.toContain('\r');
});

test('el descriptor de ruta y el de pantalla declaran lo acordado', () => {
  const route = fs.readFileSync(path.join(plugin, 'routes/channel-setup.php'), 'utf8');
  expect(route).toContain("'operation'  => 'ChannelSetup_checklist'");
  expect(route).toContain("'bsc_chat_configure'");
  expect(route).toContain("'GET'");
  expect(route).not.toMatch(/'handler'\s*=>/);
  const screen = fs.readFileSync(path.join(plugin, 'screens/channels.php'), 'utf8');
  expect(screen).toContain("'bsc_chat_configure'");
  expect(screen).toContain('views/channels.php');
  expect(screen).toContain('assets/js/channels.js');
  for (const file of ['views/channels.php', 'assets/js/channels.js', 'assets/css/channels.css', 'assets/css/channels.css.map', 'routes/channel-setup.php', 'screens/channels.php', 'src/Application/Operations/ChannelChecklist.php']) {
    expect(fs.readFileSync(path.join(plugin, file), 'utf8'), file).not.toContain('\r');
  }
  expect(fs.existsSync(path.join(plugin, '../../docs/chat-bsc/contratos/ADM14.yaml'))).toBe(true);
});

// ---- Ronda 2 ----

test('PHP · una fecha imposible o futura no cumple el paso: es invalid_data', () => {
  const bad = at => run({ secrets: SECRETS, facts: { whatsapp: { ...DONE, last_inbound_at: at } } }, 'summarize', ['whatsapp']).channels[0];
  for (const at of ['2026-13-45T99:99:99Z', '2999-01-01T00:00:00Z', '2026-02-30T10:00:00Z', '2026-12-18T24:00:00Z']) {
    const channel = bad(at);
    expect(channel.steps.find(s => s.id === 'inbound'), at).toMatchObject({ state: 'unchecked', detail: 'invalid_data', at: null });
    expect(channel.can_activate, at).toBe(false);
  }
  // Un instante dentro del margen de 5 minutos sí vale; uno pasado de ese margen no.
  const iso = ms => new Date(Date.now() + ms).toISOString().replace(/\.\d+Z$/, 'Z');
  expect(bad(iso(2 * 60 * 1000)).steps.find(s => s.id === 'inbound').state).toBe('done');
  expect(bad(iso(10 * 60 * 1000)).steps.find(s => s.id === 'inbound').state).toBe('unchecked');
  expect(bad('2024-02-29T10:00:00Z').steps.find(s => s.id === 'inbound').state).toBe('done');
});

test('PHP · si el lector de un ajuste lanza, ese ajuste queda sin comprobar y la lista sigue', () => {
  const result = run({ ...COMPLETE, throws: ['meta_token'] }, 'summarize', ['whatsapp', 'instagram']);
  const config = result.channels[0].steps[0];
  expect(config.settings.find(s => s.id === 'meta_token').state).toBe('unchecked');
  expect(config.state).toBe('pending');
  expect(result.channels[0].can_activate).toBe(false);
  expect(result.channels[1].steps[0].settings.find(s => s.id === 'meta_token').state).toBe('unchecked');
  expect(run({ ...COMPLETE, throws: ['meta_token'] }, 'assert_ready:whatsapp')).toEqual({ rejected: 'conflict' });
});

test('una bandera no dice «validez ante Meta» y un ajuste sin comprobar se rotula', async ({ page }) => {
  await mount(page, { scenario: { ...COMPLETE, throws: ['meta_token'] } });
  const web = step(page, 'web', 'config');
  await expect(web.locator('[data-setting="BSC_CHAT_WEB_ENABLED"]')).toContainText('Presente · encendida');
  await expect(web.locator('[data-setting="BSC_CHAT_WEB_ENABLED"]')).not.toContainText('Meta');
  await expect(web.locator('[data-setting="BSC_CHAT_ENCRYPTION_KEY"]')).toContainText('validez ante Meta sin comprobar');
  const token = step(page, 'whatsapp', 'config').locator('[data-setting="BSC_CHAT_META_TOKEN"]');
  await expect(token).toContainText('Sin comprobar');
  await expect(step(page, 'whatsapp', 'config')).toContainText('No se pudo comprobar: BSC_CHAT_META_TOKEN');
});

test('el descriptor de ruta sigue sin handler y el contrato explica not_configured', () => {
  const contract = fs.readFileSync(path.join(plugin, '../../docs/chat-bsc/contratos/ADM14.yaml'), 'utf8');
  expect(contract).toContain('unchecked');
  expect(contract).toMatch(/not_configured.*todos los ajustes.*missing/s);
  expect(contract).toMatch(/pause_covers/);
});
