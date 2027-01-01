const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { setup, startSidecar, serve, open, enter, banner } = require('./bsc-chat-sim-fixture.cjs');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || 'php';
const origin = 'https://shop.test';
const stub = `
define('ABSPATH', __DIR__);
function add_action($a,$b,$c=10,$d=1) { global $hooks; $hooks[$a][]=$b; }
function add_filter($a,$b,$c=10,$d=1) {}
function apply_filters($a,$v) { return $v; }
function esc_attr($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function esc_url($v) { return esc_attr($v); }
function esc_url_raw($v) { return $v; }
function rest_url($v='') { return 'https://shop.test/wp-json/'.$v; }
function get_stylesheet_directory_uri() { return 'https://shop.test/theme'; }
function get_template_directory_uri() { return 'https://shop.test/theme'; }
function wp_enqueue_script($a,$b='',$c=array(),$d=false,$e=array()) {}
function wp_enqueue_style($a) {}
function is_admin() { return false; }
function is_customize_preview() { return false; }
function is_feed() { return false; }
function is_checkout() { return false; }
function is_cart() { return false; }
function is_account_page() { return false; }
function is_checkout_pay_page() { return false; }
function is_order_received_page() { return false; }
function is_wc_endpoint_url($v) { return false; }
require $argv[1].'/src/Storefront/Widget.php';
$w = new BSC\\Chat\\Storefront\\Widget(static fn(): bool => true);
$w->register();
foreach ($hooks['wp_enqueue_scripts'] ?? [] as $cb) $cb();
foreach ($hooks['wp_footer'] ?? [] as $cb) $cb();
`;
async function shop(page, width, height) {
  const result = spawnSync(php, ['-r', stub, plugin], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr);
  const outside = [], calls = [];
  let seq = 0;
  await page.setViewportSize({ width, height });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.clock.install({ time: new Date('2026-01-15T15:00:00Z') });
  await page.route('**/*', async route => {
    const req = route.request(), u = new URL(req.url());
    if (u.origin !== origin) { outside.push(u.origin); return route.abort(); }
    if (u.pathname === '/') return route.fulfill({ contentType: 'text/html', body:
      '<!doctype html><html lang="es"><head><meta name="viewport" content="width=device-width, initial-scale=1"><title>Tienda de ensayo</title></head><body><main><h1>Tienda de ensayo</h1><button>Antes</button></main>' +
      result.stdout + '<script defer src="/theme/plugins/bsc-chat/assets/js/widget.js"></script></body></html>' });
    if (u.pathname.startsWith('/wp-json/bsc-chat/v1/web/')) {
      const endpoint = u.pathname.split('/web/')[1]; calls.push(endpoint);
      if (endpoint === 'sessions') return route.fulfill({ status: 201, json: { session: 'bsc1.sid1abcdefghijklmnop.1.1799999999.firma1', expires_in: 86400 } });
      if (endpoint === 'messages') return route.fulfill({ status: 202, json: { accepted: true } });
      if (endpoint === 'poll') {
        const body = req.postDataJSON();
        return route.fulfill({ json: { messages: body.after ? [] : [{ seq: 1, text: 'Podemos ayudarte con tu compra.', at: 1768490000 }], next: 1 } });
      }
      return route.fulfill({ status: 403, json: {} });
    }
    const prefix = '/theme/plugins/bsc-chat/';
    if (u.pathname.startsWith(prefix)) {
      const file = path.join(plugin, u.pathname.slice(prefix.length));
      if (fs.existsSync(file)) return route.fulfill({ contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(file) });
    }
    return route.fulfill({ status: 404, body: '' });
  });
  await page.goto(origin);
  return { outside, calls };
}
async function tabTo(page, locator, max = 35) {
  for (let i = 0; i < max; i++) {
    if (await locator.evaluate(el => el === document.activeElement)) return;
    await page.keyboard.press('Tab');
  }
  await expect(locator).toBeFocused();
}
for (const [width, height] of [[1366,768],[390,844],[320,640]]) {
  test('ACC01 tienda teclado y reflujo ' + width, async ({ page }) => {
    const { outside, calls } = await shop(page, width, height);
    const launch = page.getByRole('button', { name: /Abrir chat con BSC/ });
    await expect(launch).toBeVisible();
    await tabTo(page, launch);
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Chat con BSC' });
    const input = dialog.getByRole('textbox', { name: 'Escribe tu mensaje' });
    await expect(input).toBeFocused();
    await page.keyboard.type('Quiero comprar el sérum');
    await page.keyboard.press('Enter');
    await expect(dialog.getByRole('log')).toContainText('Podemos ayudarte con tu compra.');
    await expect(dialog.getByRole('log')).toContainText('Quiero comprar el sérum');
    expect(calls.filter(x => x === 'messages')).toHaveLength(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await page.keyboard.press('Escape');
    await expect(launch).toBeFocused();
    expect(outside).toEqual([]);
  });
}
setup();
let sim;
test.beforeEach(() => { if (test.info().title.includes('panel')) sim = startSidecar(true); });
test.afterEach(() => { if (sim) { sim.stop(); sim = null; } });
for (const [width, height] of [[1366,768],[390,844],[320,640]]) {
  test('ACC01 panel práctica cliente ' + width, async ({ page, context }) => {
    const state = await serve(context, sim);
    await open(page, '#/conversaciones', { width, height });
    await enter(page);
    const button = page.getByRole('button', { name: 'Practicar', exact: true });
    if (!await button.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
    await tabTo(page, button);
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
    await expect(dialog).toBeVisible();
    const action = id => dialog.locator('[data-practice-action="' + id + '"]');
    await expect(action('member')).toBeVisible();
    await tabTo(page, action('member'));
    await page.keyboard.press('Enter');
    for (const id of ['add','quote','confirm','wa_consent','saved_address','wa_review','wompi']) {
      await expect(action(id)).toBeEnabled();
      await tabTo(page, action(id));
      await page.keyboard.press('Enter');
    }
    await tabTo(page, dialog.getByRole('button', { name: 'Cerrar práctica' }));
    await page.keyboard.press('Enter');
    await expect(dialog).toHaveCount(0);
    await expect(banner(page)).toBeVisible();
    expect(state.external).toEqual([]);
    expect(state.storeWrites).toEqual([]);
  });
}

test('ACC01 panel práctica web conversacional y transferencia', async ({ page, context }) => {
  const state = await serve(context, sim);
  await open(page, '#/conversaciones', { width: 390, height: 844 });
  await enter(page);
  const more = page.getByRole('button', { name: 'Más secciones de Chat BSC' });
  const button = page.getByRole('button', { name: 'Practicar', exact: true });
  if (!await button.isVisible()) await more.click();
  await button.click();
  const dialog = page.getByRole('dialog', { name: 'Practicar una venta' });
  await dialog.getByRole('group', { name: 'Canal de prueba' }).getByRole('button', { name: 'Chat web' }).click();
  const input = dialog.getByRole('textbox', { name: 'Mensaje de prueba' });
  async function say(text) {
    await expect(input).toBeEnabled();
    await input.fill(text);
    await input.press('Enter');
    await expect(dialog.getByRole('log').getByText(text, { exact: true })).toBeVisible();
  }
  await say('¿Qué productos y precios tienen?');
  await say('Comprar como invitada');
  await say('Quiero un protector solar');
  await say('Cotizar mi carrito');
  await say('Confirmo la cotización');
  await say('Usar datos de prueba Medellín');
  await expect(dialog.locator('[data-practice-action="wompi"]')).toBeVisible();
  await dialog.locator('[data-practice-action="wompi"]').click();
  await dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name: 'Supervisión' }).click();
  await dialog.locator('[data-practice-action="wompi_approved"]').click();
  await expect(dialog.getByText(/1 pago · 1 confirmación/)).toBeVisible();
  await dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name: 'Clienta' }).click();
  await say('Quiero hablar con una asesora');
  await dialog.getByRole('group', { name: 'Ver como' }).getByRole('button', { name: 'Asesora' }).click();
  await expect(dialog.locator('[data-practice-action="take"]')).toBeVisible();
  await dialog.locator('[data-practice-action="take"]').click();
  expect(state.external).toEqual([]);
  expect(state.storeWrites).toEqual([]);
});

test('ACC01 tienda error de campo asociado al mensaje', async ({ page }) => {
  await shop(page, 390, 844);
  const launch = page.getByRole('button', { name: /Abrir chat con BSC/ });
  await tabTo(page, launch);
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Chat con BSC' });
  const input = dialog.getByRole('textbox', { name: 'Escribe tu mensaje' });
  await input.fill('<b>Hola</b>');
  await input.press('Enter');
  await expect(dialog.getByRole('alert')).toContainText('El mensaje no puede llevar etiquetas');
  await expect(input).toBeFocused();
  await expect(input).toHaveAttribute('aria-invalid', 'true');
  await expect(input).toHaveAccessibleDescription(/El mensaje no puede llevar etiquetas/);
  await input.fill('Hola');
  await expect(input).not.toHaveAttribute('aria-invalid', 'true');
  await expect(dialog.getByRole('alert')).toHaveCount(0);
});

// Auditoría estructural del panel (sin axe-core): nombres, etiquetas, contraste, ids, zonas táctiles y foco.
const { audit, tabStops } = require('../helpers/a11y-audit.cjs');
for (const [width, height] of [[1366,768],[390,844]]) {
  test('ACC01 panel auditoría de pantallas ' + width, async ({ page, context }) => {
    test.setTimeout(120000);
    const state = await serve(context, sim);
    const phone = width < 500;
    for (const hash of ['#/conversaciones', '#/inicio', '#/campanas', '#/automatizaciones/seguimiento', '#/asistente/conocimiento', '#/ajustes/privacidad', '#/reportes']) {
      await open(page, hash, { width, height });
      if (hash === '#/conversaciones') await enter(page);
      await expect(page.locator('#bsc-app-main [data-state="loading"]')).toHaveCount(0, { timeout: 15000 });
      const r = await audit(page, { scope: '#bsc-chat-app' });
      expect(r.unnamed, hash + ' sin nombre').toEqual([]);
      expect(r.unlabelled, hash + ' sin etiqueta').toEqual([]);
      expect(r.contrast, hash + ' contraste').toEqual([]);
      expect(r.ids, hash + ' ids repetidos').toEqual([]);
      expect(r.targets, hash + ' por debajo de 24 px').toEqual([]);
      expect(r.overflow, hash + ' desplazamiento horizontal').toBeLessThanOrEqual(1);
      if (phone) {
        // Corregidos en ACC01: salir de la demostración, resúmenes de salud y acciones de campaña.
        const r44 = await audit(page, { scope: '#bsc-chat-app', minTarget: 44, targets: '[data-demo-exit], .bsc-app__channel summary, .bsc-cmp__actions [data-results], .bsc-cmp__actions [data-cancel]' });
        expect(r44.targets, hash + ' por debajo de 44 px').toEqual([]);
      }
      const stops = await tabStops(page, 25);
      expect(stops.noRing, hash + ' foco sin indicador').toEqual([]);
      expect(stops.hidden, hash + ' foco oculto').toEqual([]);
    }
    expect(state.external).toEqual([]);
    expect(state.storeWrites).toEqual([]);
  });
}
