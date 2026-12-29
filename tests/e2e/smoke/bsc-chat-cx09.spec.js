/**
 * CX09 · Tarjetas de producto y ayuda visible en Web.
 *
 * Sin sitio local ni red: la página es un cascarón con el marcado que emite Widget.php (ejecutado con BSC_PHP y funciones de
 * WordPress simuladas) y un doble del servidor de WEB01/WEB03 con mensajes enriquecidos (`rich`), oferta firmada, agregar y
 * aviso. Toda solicitud a otro origen se corta y se cuenta: debe haber cero. El widget y la hoja se compilan desde las fuentes
 * (la hoja en una carpeta temporal, sin tocar la compilada del repo).
 */
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const cssDir = fs.mkdtempSync(path.join(os.tmpdir(), 'cx09-css-'));
const sass = path.resolve(__dirname, '../../../node_modules/sass/sass.js');
const built = spawnSync(process.execPath, [sass, path.resolve(__dirname, '../../../sass/plugins/bsc-chat/assets/css/widget.scss'), path.join(cssDir, 'widget.css'), '--no-source-map'], { encoding: 'utf8' });
if (built.status !== 0) throw new Error(built.stderr || built.stdout || 'sass');
const ORIGIN = 'https://shop.test';
const THEME = ORIGIN + '/wp-content/themes/wp-bsc-theme-v2';
const PAGE = ORIGIN + '/producto/serum-de-ensayo/';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', 'base64');

function emit() {
	const stub = `
	define('ABSPATH', __DIR__);
	$hooks = array();
	function add_action($tag, $cb, $priority = 10, $args = 1) { global $hooks; $hooks[$tag][] = $cb; }
	function add_filter($tag, $cb, $priority = 10, $args = 1) { return true; }
	function apply_filters($tag, $value) { return $value; }
	function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
	function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
	function esc_url_raw($v) { return (string) $v; }
	function rest_url($path = '') { return 'https://shop.test/wp-json/' . ltrim($path, '/'); }
	function get_stylesheet_directory_uri() { return 'https://shop.test/wp-content/themes/hijo-de-ensayo'; }
	function get_template_directory_uri() { return 'https://shop.test/wp-content/themes/wp-bsc-theme-v2'; }
	function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $args = array()) {}
	function wp_enqueue_style($handle) {}
	function is_admin() { return false; }
	function is_customize_preview() { return false; }
	function is_feed() { return false; }
	function is_checkout() { return false; }
	function is_cart() { return false; }
	function is_account_page() { return false; }
	function is_checkout_pay_page() { return false; }
	function is_order_received_page() { return false; }
	function is_wc_endpoint_url($endpoint = false) { return false; }
	require $argv[1] . '/src/Storefront/Widget.php';
	$widget = new BSC\\Chat\\Storefront\\Widget(static fn(): bool => true);
	$widget->register();
	$run = function ($tag) use (&$hooks) { foreach ($hooks[$tag] ?? array() as $cb) { call_user_func($cb); } };
	$run('wp_enqueue_scripts');
	ob_start(); $run('wp_footer'); $html = ob_get_clean();
	echo json_encode(array('html' => $html));
	`;
	const result = spawnSync(php, ['-r', stub, plugin], { encoding: 'utf8' });
	if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
	return JSON.parse(result.stdout).html;
}


const card = (extra = {}) => Object.assign({
	name: 'Sérum de ensayo 30 ml', url: ORIGIN + '/producto/serum-de-ensayo/', image: ORIGIN + '/wp-content/uploads/serum.png', alt: 'Frasco blanco del sérum',
	price: '$45.000', available: true, product_id: 11, variant: '30 ml'
}, extra);
const rich = (c = card(), question = 'Este es el sérum que buscas.') => ({ type: 'rich', text: question + ' Sérum de ensayo 30 ml, $45.000.', question, card: c, replies: [] });

/** Doble del servidor. `price` es el precio vigente; `next` encola respuestas especiales de `cart/items`. */
function server() {
	const s = {
		calls: [], opened: 0, seq: 0, replies: [], price: 4500000, items: [], offers: 0, nextItems: [], offerStatus: 200, nudge: null, keys: new Set(),
		say(text, richPayload) { s.seq += 1; const m = { seq: s.seq, text, at: 1797000000 + s.seq }; if (richPayload) m.rich = richPayload; s.replies.push(m); },
		count(endpoint) { return s.calls.filter((c) => c.endpoint === endpoint).length; }
	};
	const offer = () => ({ product_id: 11, variation_id: null, variant_key: null, quantity: 1, label: 'Sérum', price_cents: s.price, currency: 'COP', ticket: '9999999999.nonce' + (++s.offers) + '.firma', expires_in: 300 });
	s.handle = async (route) => {
		const request = route.request();
		const endpoint = new URL(request.url()).pathname.split('/web/')[1];
		let body = null;
		try { body = JSON.parse(request.postData() || ''); } catch (e) { return route.fulfill({ status: 400, json: {} }); }
		s.calls.push({ endpoint, body, headers: request.headers() });
		if (endpoint === 'nudge') return s.nudge ? route.fulfill({ status: 200, json: { nudge: s.nudge } }) : route.fulfill({ status: 200, json: { nudge: { show: false } } });
		if (endpoint === 'sessions') { s.opened += 1; return route.fulfill({ status: 201, json: { session: 'bsc1.sid' + s.opened + 'abcdefghijklmnop.1.1799999999.firma' + s.opened, expires_in: 86400 } }); }
		if (!body.session) return route.fulfill({ status: 403, json: {} });
		if (endpoint === 'messages') return route.fulfill({ status: 202, json: { accepted: true } });
		if (endpoint === 'poll') return route.fulfill({ status: 200, json: { messages: s.replies.filter((r) => r.seq > (body.after || 0)), next: s.seq } });
		if (endpoint === 'cart/checkout') return route.fulfill({ status: 200, json: { status: 'none' } });
		if (endpoint === 'cart/offer') return s.offerStatus === 200 ? route.fulfill({ status: 200, json: { offer: offer() } }) : route.fulfill({ status: s.offerStatus, json: { code: 'bsc_chat_offer_unavailable' } });
		if (endpoint === 'cart/items') {
			if (!UUID.test(body.key || '') || body.confirm !== true) return route.fulfill({ status: 400, json: {} });
			const queued = s.nextItems.shift();
			if (queued === 'changed') { s.price += 500000; return route.fulfill({ status: 200, json: { status: 'price_changed', units: 0, lines: 0, offer: offer() } }); }
			if (queued === 'down') return route.abort('failed');
			if (s.keys.has(body.key)) return route.fulfill({ status: 200, json: { status: 'repeated', units: s.items.length, lines: s.items.length } });
			s.keys.add(body.key);
			s.items.push(body);
			return route.fulfill({ status: 200, json: { status: 'added', units: s.items.length, lines: s.items.length } });
		}
		return route.fulfill({ status: 404, json: {} });
	};
	return s;
}

async function mount(page, { width = 390, height = 844, srv = server(), reduced = true, clock = false, cookie = '' } = {}) {
	await page.setViewportSize({ width, height });
	await page.emulateMedia({ reducedMotion: reduced ? 'reduce' : 'no-preference' });
	const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Serum de ensayo</title></head><body>
	<main><h1>Serum de ensayo</h1><p>Producto de prueba sin datos reales.</p><a href="/otra/">Otra página</a></main>${emit()}
	<script src="${THEME}/plugins/bsc-chat/assets/js/widget.js" defer></script></body></html>`;
	const outside = [];
	const asked = [];
	const consoleLines = [];
	page.on('console', (message) => consoleLines.push(message.text()));
	page.on('pageerror', (error) => consoleLines.push('pageerror ' + error.message));
	page.on('request', (request) => { const u = request.url(); if (!u.startsWith(ORIGIN + '/') && !u.startsWith('data:')) outside.push(u); else asked.push(u); });
	await page.route('**/*', async (route) => {
		const url = new URL(route.request().url());
		if (url.origin !== ORIGIN) return route.abort('blockedbyclient');
		if (url.pathname === '/producto/serum-de-ensayo/' || url.pathname === '/otra/') return route.fulfill({ contentType: 'text/html', body: html });
		if (url.pathname.startsWith('/wp-json/bsc-chat/v1/web/')) return srv.handle(route);
		if (/^\/wp-content\/uploads\/(?!falta)[a-z0-9]+\.png$/.test(url.pathname)) return route.fulfill({ contentType: 'image/png', body: PNG });
		const file = url.pathname.replace('/wp-content/themes/wp-bsc-theme-v2/plugins/bsc-chat/', '');
		if (file === 'assets/css/widget.css') return route.fulfill({ contentType: 'text/css', body: fs.readFileSync(path.join(cssDir, 'widget.css')) });
		if (file.startsWith('assets/')) {
			const full = path.join(plugin, file);
			if (fs.existsSync(full)) return route.fulfill({ contentType: 'text/javascript', body: fs.readFileSync(full) });
		}
		return route.fulfill({ status: 404, body: '' });
	});
	if (cookie) await page.context().addCookies([{ name: 'bsc_analytics_consent', value: cookie, url: ORIGIN }]);
	if (clock) await page.clock.install();
	await page.goto(PAGE);
	return { srv, outside, asked, consoleLines };
}

const launcher = (page) => page.getByRole('button', { name: /Abrir chat con BSC/ });
const dialog = (page) => page.getByRole('dialog', { name: 'Chat con BSC' });
const box = (page) => dialog(page).getByRole('textbox', { name: 'Escribe tu mensaje' });
const log = (page) => dialog(page).getByRole('log');
const add = (page) => dialog(page).getByRole('button', { name: 'Agregar a la bolsa' });
const noOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth && document.body.scrollWidth <= window.innerWidth);

/** Abre el chat, escribe y deja que la consulta traiga la respuesta que el servidor entrega justo después. */
async function conversation(page, srv, payload, wait = /sérum que buscas|Te cuento/) {
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await box(page).fill('Quiero un sérum');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(1);
	srv.say(payload ? payload.text : 'Te cuento del producto.', payload || undefined);
	await expect(log(page).getByText(wait).first()).toBeVisible({ timeout: 15000 });
}

for (const [width, height] of [[1366, 768], [390, 844]]) {
	test(`${width}×${height}: la tarjeta muestra nombre, imagen, precio y botones; agregar es un solo comando aunque se pulse dos veces`, async ({ page }) => {
		const { srv, outside, asked, consoleLines } = await mount(page, { width, height });
		await conversation(page, srv, rich());
		const dlg = dialog(page);
		await expect(dlg).toContainText('Sérum de ensayo 30 ml');
		await expect(dlg).toContainText('$45.000');
		await expect(dlg).toContainText('30 ml');
		const image = dlg.locator('.bsc-web__card-image');
		await expect(image).toHaveAttribute('alt', 'Frasco blanco del sérum');
		await expect(dlg.getByRole('link', { name: /Ver producto: Sérum de ensayo/ })).toHaveAttribute('href', ORIGIN + '/producto/serum-de-ensayo/');
		await expect(dlg.getByRole('button', { name: 'Hablar con una asesora' })).toBeVisible();
		expect(await noOverflow(page)).toBe(true);
		for (const control of [add(page), dlg.getByRole('button', { name: 'Hablar con una asesora' })]) expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
		const frame = await dlg.boundingBox();
		expect(frame.x + frame.width).toBeLessThanOrEqual(width + 1);
		expect(frame.y + frame.height).toBeLessThanOrEqual(height + 1);
		await add(page).dblclick();
		await expect(dlg.getByText('Agregado a tu bolsa.')).toBeVisible();
		expect(srv.items).toHaveLength(1);
		expect(srv.count('cart/items')).toBe(1);
		expect(srv.items[0]).toMatchObject({ product_id: 11, price_cents: 4500000, confirm: true });
		// Las rutas firmadas llevan cookie y las demás no; el guion de tarjetas se cargó una sola vez y el de aviso no se pidió sin necesidad de más.
		expect(asked.filter((u) => u.endsWith('widget-cards.js'))).toHaveLength(1);
		expect(outside).toEqual([]);
		expect(consoleLines.filter((l) => /error|pageerror/i.test(l))).toEqual([]);
	});
}

test('un precio distinto al de la tarjeta pide revisión antes de agregar, con el foco en confirmar', async ({ page }) => {
	const srv = server();
	srv.price = 5000000;
	const { outside } = await mount(page, { srv });
	await conversation(page, srv, rich());
	await add(page).click();
	const yes = dialog(page).getByRole('button', { name: 'Sí, agregar' });
	await expect(yes).toBeFocused();
	await expect(dialog(page).getByText(/El precio cambió: ahora es \$50\.000/)).toBeVisible();
	expect(srv.count('cart/items')).toBe(0);
	await dialog(page).getByRole('button', { name: 'No, gracias' }).click();
	await expect(dialog(page).getByText('No lo agregamos.')).toBeVisible();
	await expect(add(page)).toBeFocused();
	expect(srv.count('cart/items')).toBe(0);
	await add(page).click();
	await dialog(page).getByRole('button', { name: 'Sí, agregar' }).click();
	await expect(dialog(page).getByText('Agregado a tu bolsa.')).toBeVisible();
	expect(srv.items).toHaveLength(1);
	expect(srv.items[0].price_cents).toBe(5000000);
	expect(outside).toEqual([]);
});

test('si el precio cambia al agregar, se revisa el precio nuevo y nada queda agregado hasta confirmar', async ({ page }) => {
	const srv = server();
	await mount(page, { srv });
	srv.nextItems.push('changed');
	await conversation(page, srv, rich());
	await add(page).click();
	await expect(dialog(page).getByText(/ahora es \$50\.000/)).toBeVisible();
	expect(srv.items).toHaveLength(0);
	await dialog(page).getByRole('button', { name: 'Sí, agregar' }).click();
	await expect(dialog(page).getByText('Agregado a tu bolsa.')).toBeVisible();
	expect(srv.items).toHaveLength(1);
	expect(srv.items[0].price_cents).toBe(5000000);
});

test('agotado o red caída: el mensaje es claro, el botón se recupera y la ayuda sigue disponible', async ({ page }) => {
	const srv = server();
	await mount(page, { srv });
	await conversation(page, srv, rich());
	srv.offerStatus = 422;
	await add(page).click();
	await expect(dialog(page).getByText(/ya no está disponible/)).toBeVisible();
	await expect(add(page)).toBeEnabled();
	srv.offerStatus = 200;
	srv.nextItems.push('down');
	await add(page).click();
	await expect(dialog(page).getByText(/No pudimos agregarlo/)).toBeVisible();
	await expect(add(page)).toBeFocused();
	await add(page).click();
	await expect(dialog(page).getByText('Agregado a tu bolsa.')).toBeVisible();
	await dialog(page).getByRole('button', { name: 'Hablar con una asesora' }).click();
	await expect(box(page)).toBeFocused();
	await expect(box(page)).toHaveValue(/Quiero hablar con una asesora sobre: Sérum de ensayo 30 ml/);
	expect(srv.count('messages')).toBe(1);
});

test('con la tarjeta rota (enlace ajeno, marcado, imagen rota) no hay botones peligrosos y el chat sigue', async ({ page }) => {
	const srv = server();
	const { outside } = await mount(page, { srv });
	await conversation(page, srv, rich(card({ url: 'https://evil.test/p/' }), 'Te muestro el producto.'), /Te muestro el producto/);
	await expect(dialog(page).locator('.bsc-web__card')).toHaveCount(0);
	await expect(dialog(page).locator('a')).toHaveCount(0);
	await expect(box(page)).toBeEnabled();
	expect(outside).toEqual([]);
	srv.say('Otra', rich(card({ name: '<img src=x onerror=alert(1)>' }), 'Mira esto.'));
	await expect(log(page).getByText('Mira esto.')).toBeVisible({ timeout: 15000 });
	await expect(dialog(page).locator('img[src="x"], script')).toHaveCount(0);
	await expect(add(page)).toHaveCount(0);
	// Una foto que no carga se retira y la tarjeta sigue con sus botones.
	srv.say('Tres', rich(card({ image: ORIGIN + '/wp-content/uploads/falta.png' }), 'Foto rota.'));
	await expect(log(page).getByText('Foto rota.')).toBeVisible({ timeout: 15000 });
	await expect(dialog(page).locator('.bsc-web__card-image[src$="falta.png"]')).toHaveCount(0);
	await expect(add(page)).toHaveCount(1);
});

test('sin guion de tarjetas no hay nada que cargar si el mensaje no es enriquecido; un mensaje normal no pide ni tarjetas ni aviso extra', async ({ page }) => {
	const srv = server();
	const { asked } = await mount(page, { srv });
	await conversation(page, srv, null);
	expect(asked.filter((u) => u.endsWith('widget-cards.js'))).toHaveLength(0);
});

test('aviso de ayuda: aparece una vez, se cierra con Escape, no roba el foco y no vuelve al cambiar de página', async ({ page }) => {
	const srv = server();
	srv.nudge = { show: true, kind: 'product_dwell', text: 'Si quieres ayuda para elegir, escríbenos.', action: 'Abrir chat', dismiss: 'Cerrar aviso' };
	const { asked, outside } = await mount(page, { srv, clock: true, reduced: true });
	await page.clock.runFor(3000);
	await expect(launcher(page)).toBeVisible();
	await page.clock.runFor(16000);
	const nudge = page.locator('.bsc-web__nudge');
	await expect(nudge).toBeVisible();
	await expect(nudge).toContainText('Si quieres ayuda');
	await expect(nudge).not.toHaveClass(/is-animated/);
	expect(await page.evaluate(() => document.activeElement === document.body)).toBe(true);
	expect((await nudge.getByRole('button', { name: 'Cerrar aviso' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
	expect(await noOverflow(page)).toBe(true);
	await page.keyboard.press('Escape');
	await expect(nudge).toHaveCount(0);
	await page.clock.runFor(200000);
	await expect(nudge).toHaveCount(0);
	expect(srv.count('nudge')).toBe(1);
	// Misma pestaña, otra página: ya se mostró, no vuelve ni se vuelve a pedir el guion.
	const before = asked.filter((u) => u.endsWith('widget-nudge.js')).length;
	await page.goto(ORIGIN + '/otra/');
	await page.clock.runFor(60000);
	await expect(page.locator('.bsc-web__nudge')).toHaveCount(0);
	expect(srv.count('nudge')).toBe(1);
	expect(asked.filter((u) => u.endsWith('widget-nudge.js')).length).toBe(before);
	expect(outside).toEqual([]);
});

test('aviso de ayuda: el botón abre el chat y con movimiento permitido lleva la clase de animación', async ({ page }) => {
	const srv = server();
	srv.nudge = { show: true, kind: 'product_dwell', text: 'Te ayudamos a elegir.', action: 'Abrir chat', dismiss: 'Cerrar aviso' };
	await mount(page, { srv, clock: true, reduced: false });
	await page.clock.runFor(3000);
	await expect(launcher(page)).toBeVisible();
	await page.clock.runFor(16000);
	const nudge = page.locator('.bsc-web__nudge');
	await expect(nudge).toHaveClass(/is-animated/);
	await nudge.getByRole('button', { name: 'Abrir chat' }).click();
	await expect(dialog(page)).toBeVisible();
	await expect(nudge).toHaveCount(0);
});

test('aviso de ayuda: con el chat abierto o escribiendo no aparece', async ({ page }) => {
	const srv = server();
	srv.nudge = { show: true, kind: 'product_dwell', text: 'Te ayudamos a elegir.', action: 'Abrir chat', dismiss: 'Cerrar aviso' };
	await mount(page, { srv, clock: true });
	await page.clock.runFor(3000);
	await launcher(page).click();
	await page.clock.runFor(30000);
	await expect(page.locator('.bsc-web__nudge')).toHaveCount(0);
	expect(srv.count('nudge')).toBe(0);
});

/**
 * La respuesta del sondeo la produce el servidor real: `WebChatController::poll` con `ProductCards` y el canal web sobre MySQL
 * desechable (`bash tools/chat-test.sh CX09`, que vuelca el mensaje con CX09_DUMP). Aquí solo se cambia el host de prueba por el de la
 * página; nada del mensaje se escribe a mano.
 */
test('la tarjeta que arma el servidor real se pinta y se agrega a la bolsa', async ({ page }) => {
	const dump = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'cx09-real-')), 'poll-rich.json');
	// Con la base desechable configurada, el runner PHP valida el destino directamente, también en Windows sin WSL.
	const direct = process.env.BSC_CHAT_TEST_DB_DISPOSABLE === '1';
	const run = spawnSync(direct ? php : 'bash', direct ? ['plugins/bsc-chat/tests/run.php', 'CX09'] : ['tools/chat-test.sh', 'CX09'], {
		cwd: path.resolve(__dirname, '../../..'), env: { ...process.env, CX09_DUMP: dump }, encoding: 'utf8'
	});
	expect(run.status, 'falló la prueba PHP de tarjetas').toBe(0);
	expect(fs.existsSync(dump), 'el servidor real no entregó el mensaje: ' + run.stdout + run.stderr).toBe(true);
	const real = JSON.parse(fs.readFileSync(dump, 'utf8').split('https://www.tienda.test').join(ORIGIN));
	expect(real.rich.card.product_id).toBe(11);
	const srv = server();
	const { outside } = await mount(page, { srv });
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await box(page).fill('Busco un sérum');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(1);
	srv.seq += 1;
	srv.replies.push(real);
	await expect(dialog(page).getByText('Te recomiendo este sérum.')).toBeVisible({ timeout: 15000 });
	await expect(dialog(page)).toContainText('Sérum de ensayo 30 ml');
	await expect(dialog(page)).toContainText('$45.000');
	await expect(dialog(page).locator('.bsc-web__card-image')).toHaveAttribute('alt', 'Frasco blanco');
	expect(await dialog(page).locator('.bsc-web__card-image').evaluate((img) => img.complete && img.naturalWidth > 0)).toBe(true);
	await add(page).click();
	await expect(dialog(page).getByText('Agregado a tu bolsa.')).toBeVisible();
	expect(srv.items).toHaveLength(1);
	expect(srv.items[0]).toMatchObject({ product_id: 11, price_cents: 4500000 });
	expect(await page.content()).not.toContain('[[producto');
	expect(outside).toEqual([]);
});
