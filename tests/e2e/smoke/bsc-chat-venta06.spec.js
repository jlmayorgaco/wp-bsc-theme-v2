/**
 * VENTA06 · Enlace accionable seguro en el widget web.
 *
 * Sin sitio local ni red: la página de producto es un cascarón con el marcado que emite Widget.php (ejecutado con
 * BSC_PHP y funciones de WordPress simuladas) y un doble del servidor de WEB01 que además cumple la ruta
 * `/web/cart/checkout` de `docs/chat-bsc/contratos/WEB03.yaml`. Toda solicitud a otro origen se corta y se cuenta:
 * debe haber cero. El widget se sirve desde las fuentes del plugin (no hay bundle React en esta ficha).
 */
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_VENTA06_SHOTS || '';
// La hoja compilada del repo no se toca: el estilo nuevo se compila aquí, en una carpeta temporal.
const cssDir = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'venta06-css-'));
const sass = path.resolve(__dirname, '../../../node_modules/sass/sass.js');
const built = spawnSync(process.execPath, [sass, path.resolve(__dirname, '../../../sass/plugins/bsc-chat/assets/css/widget.scss'), path.join(cssDir, 'widget.css'), '--no-source-map'], { encoding: 'utf8' });
if (built.status !== 0) throw new Error(built.stderr || built.stdout || 'sass');
const ORIGIN = 'https://shop.test';
const THEME = ORIGIN + '/wp-content/themes/wp-bsc-theme-v2';
const PAGE = ORIGIN + '/producto/serum-de-ensayo/';
const BASE = ORIGIN + '/bsc-compra/';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const HEX = (n) => ('abcdef0123456789'.repeat(8)).slice(n, n + 64).padEnd(64, '7');
const TOKEN = HEX(0);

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

/**
 * Doble del servidor: sesiones, mensajes y consulta de WEB01 y la ruta de checkout de VENTA06.
 * `link` es el estado de la acción de cada sesión; `go` decide qué dirección entrega el clic (para probar un servidor hostil).
 */
function server() {
	const s = {
		leaks: [], calls: [], sessions: new Map(), last: null, opened: 0, keys: new Set(), fail: [], goUrl: null,
		say(text) { const e = s.sessions.get(s.last); e.seq += 1; e.replies.push({ seq: e.seq, text, at: 1797000000 + e.seq }); },
		/** Entrega el enlace como lo emite el servidor y deja la acción vigente. */
		sayLink(token = TOKEN, expires = 900) { s.say('Tu enlace de pago está listo. Usa el botón «Ir al pago seguro» para revisarlo antes de pagar.'); s.sessions.get(s.last).link = { token, state: 'ready', expires }; },
		revoke() { s.sessions.get(s.last).link.state = 'revoked'; },
		count(endpoint) { return s.calls.filter(c => c.endpoint === endpoint).length; },
		confirms() { return s.calls.filter(c => c.endpoint === 'cart/checkout' && c.body.confirm === true); }
	};
	s.handle = async (route) => {
		const request = route.request();
		const url = new URL(request.url());
		const endpoint = url.pathname.split('/web/')[1];
		let body = null;
		try { body = JSON.parse(request.postData() || ''); } catch (e) { return route.fulfill({ status: 400, json: {} }); }
		s.calls.push({ endpoint, body, url: request.url(), headers: request.headers() });
		if (endpoint === 'sessions') {
			s.opened += 1;
			const session = 'bsc1.sid' + s.opened + 'abcdefghijklmnop.1.1799999999.firma' + s.opened;
			s.sessions.set(session, { seq: 0, replies: [], link: null });
			s.last = session;
			return route.fulfill({ status: 201, json: { session, expires_in: 86400 } });
		}
		const entry = s.sessions.get(body.session);
		if (!entry) return route.fulfill({ status: 403, json: { code: 'bsc_chat_forbidden' } });
		if (endpoint === 'messages') return route.fulfill({ status: 202, json: { accepted: true } });
		if (endpoint === 'poll') {
			const after = body.after || 0;
			const out = { messages: entry.replies.filter(r => r.seq > after), next: entry.seq };
			if (/[a-f0-9]{64}/.test(JSON.stringify(out))) s.leaks.push(out);
			return route.fulfill({ status: 200, json: out });
		}
		if (endpoint === 'cart/checkout') {
			const queued = s.fail.shift();
			if (queued === 'network') return route.abort('failed');
			if (queued) return route.fulfill({ status: queued, json: { code: 'forced' } });
			if (!Object.keys(body).every(k => ['session', 'after', 'confirm', 'key'].includes(k))) return route.fulfill({ status: 400, json: {} });
			const link = entry.link;
			if (!link) return route.fulfill({ status: 200, json: { status: 'none' } });
			if (link.state !== 'ready') return route.fulfill({ status: 200, json: { status: 'revoked' } });
			if (body.confirm !== true) return route.fulfill({ status: 200, json: { status: 'ready', expires_in: link.expires } });
			if (!UUID.test(body.key || '')) return route.fulfill({ status: 400, json: {} });
			if (s.keys.has(body.key)) return route.fulfill({ status: 200, json: { status: 'repeated' } });
			s.keys.add(body.key);
			return route.fulfill({ status: 200, json: { status: 'go', url: s.goUrl || BASE + link.token } });
		}
		return route.fulfill({ status: 404, json: {} });
	};
	return s;
}

async function mount(page, { width = 390, height = 844, srv = server() } = {}) {
	await page.setViewportSize({ width, height });
	await page.emulateMedia({ reducedMotion: 'reduce' });
	const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Serum de ensayo</title></head><body>
	<main><h1>Serum de ensayo</h1><p>Producto de prueba sin datos reales.</p></main>${emit()}
	<script src="${THEME}/plugins/bsc-chat/assets/js/widget.js" defer></script></body></html>`;
	const outside = [];
	const navigations = [];
	const consoleLines = [];
	page.on('console', (message) => consoleLines.push(message.text()));
	page.on('request', (request) => { if (!request.url().startsWith(ORIGIN + '/') && !request.url().startsWith('data:')) outside.push(request.url()); });
	await page.route('**/*', async (route) => {
		const url = new URL(route.request().url());
		if (url.origin !== ORIGIN) return route.abort('blockedbyclient');
		if (url.pathname === '/producto/serum-de-ensayo/') return route.fulfill({ contentType: 'text/html', body: html });
		if (url.pathname.startsWith('/wp-json/bsc-chat/v1/web/')) return srv.handle(route);
		if (url.pathname.startsWith('/bsc-compra/') || url.pathname.startsWith('/checkout/order-pay/')) {
			navigations.push(url.href);
			return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Revisión del pedido</title><h1>Revisión del pedido</h1>' });
		}
		const file = url.pathname.replace('/wp-content/themes/wp-bsc-theme-v2/plugins/bsc-chat/', '');
		if (file === 'assets/css/widget.css') return route.fulfill({ contentType: 'text/css', body: fs.readFileSync(path.join(cssDir, 'widget.css')) });
		if (file.startsWith('assets/')) {
			const full = path.join(plugin, file);
			if (fs.existsSync(full)) return route.fulfill({ contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(full) });
		}
		return route.fulfill({ status: 404, body: '' });
	});
	await page.goto(PAGE);
	return { srv, outside, navigations, consoleLines };
}

const launcher = (page) => page.getByRole('button', { name: /Abrir chat con BSC/ });
const dialog = (page) => page.getByRole('dialog', { name: 'Chat con BSC' });
const box = (page) => dialog(page).getByRole('textbox', { name: 'Escribe tu mensaje' });
const action = (page) => dialog(page).getByRole('button', { name: 'Ir al pago seguro' });
const log = (page) => dialog(page).getByRole('log');

/** Abre el chat, escribe y deja que la consulta traiga el enlace que el servidor entrega justo después. */
async function conversation(page, srv, { link = true, sent = 1 } = {}) {
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await box(page).fill('Quiero el sérum');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(sent);
	if (link) srv.sayLink();
	else srv.say('Te cuento del producto.');
	await expect(log(page).getByText(/Tu enlace de pago está listo|Te cuento/)).toBeVisible({ timeout: 15000 });
}

async function shot(page, info, name) {
	const body = await page.screenshot();
	await info.attach(name, { body, contentType: 'image/png' });
	if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const noOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth && document.body.scrollWidth <= window.innerWidth);

test('el pago pendiente de WooCommerce se abre tras el clic y solo dentro de la tienda', async ({ page }) => {
	const { srv, navigations, outside } = await mount(page, { width: 390, height: 844 });
	await conversation(page, srv);
	const pending = ORIGIN + '/checkout/order-pay/123/?pay_for_order=true&key=wc_order_demo';
	for (const bad of [pending + '&next=x', pending.replace(ORIGIN, 'https://otro.test')]) {
		srv.goUrl = bad;
		await action(page).click();
		await expect(action(page)).toBeEnabled();
		expect(navigations).toEqual([]);
	}
	srv.goUrl = pending;
	await action(page).click();
	await expect.poll(() => navigations).toEqual([pending]);
	expect(outside).toEqual([]);
});

for (const [width, height] of [[390, 570], [1366, 768], [390, 844]]) {
	test(`${width}×${height}: el botón aparece sin la dirección, se activa con el teclado y navega a la tienda`, async ({ page }, info) => {
		const { srv, navigations, outside } = await mount(page, { width, height });
		await conversation(page, srv);
		await expect(action(page)).toBeVisible();
		await expect(dialog(page)).toContainText('Lo revisarás en la tienda antes de pagar');
		expect(await noOverflow(page)).toBe(true);
		const frame = await dialog(page).boundingBox();
		expect(frame.x).toBeGreaterThanOrEqual(0);
		expect(frame.y).toBeGreaterThanOrEqual(0);
		expect(frame.x + frame.width).toBeLessThanOrEqual(width + 1);
		expect(frame.y + frame.height).toBeLessThanOrEqual(height + 1);
		const size = await action(page).boundingBox();
		expect(size.height).toBeGreaterThanOrEqual(44);
		await shot(page, info, `venta06-listo-${width}x${height}`);
		// El secreto no está en la página, ni en el almacenamiento, ni en la consola, ni en ninguna dirección pedida.
		expect(await page.content()).not.toContain(TOKEN);
		await expect(log(page)).toContainText('Tu enlace de pago está listo');
		// Ninguna respuesta de la consulta lleva el secreto de 64 hexadecimales.
		expect(srv.leaks).toEqual([]);
		expect(srv.calls.filter(c => c.endpoint === 'poll').length).toBeGreaterThanOrEqual(1);
		expect(await page.evaluate(() => JSON.stringify(sessionStorage) + JSON.stringify(localStorage))).not.toContain(TOKEN);
		const preview = srv.calls.filter(c => c.endpoint === 'cart/checkout');
		expect(preview.length).toBeGreaterThanOrEqual(1);
		for (const call of preview) {
			expect(call.url).not.toContain(TOKEN);
			expect(call.body.confirm).toBeUndefined();
		}
		// Teclado: desde el cuadro de texto, Mayús+Tab llega al botón y Enter lo activa.
		await box(page).focus();
		await page.keyboard.press('Shift+Tab');
		await expect(action(page)).toBeFocused();
		await page.keyboard.press('Enter');
		await expect.poll(() => navigations.length).toBe(1);
		expect(navigations[0]).toBe(BASE + TOKEN);
		expect(page.url()).toBe(BASE + TOKEN);
		expect(srv.confirms()).toHaveLength(1);
		expect(srv.confirms()[0].body.key).toMatch(UUID);
		expect(outside).toEqual([]);
	});
}

test.describe('con toque', () => {
	test.use({ hasTouch: true });
	test('390×570: el toque activa el botón una sola vez', async ({ page }) => {
		const { srv, navigations } = await mount(page, { width: 390, height: 570 });
		await conversation(page, srv);
		await action(page).tap();
		await expect.poll(() => navigations.length).toBe(1);
		expect(navigations[0]).toBe(BASE + TOKEN);
		expect(srv.confirms()).toHaveLength(1);
	});
});

test('doble clic y clics repetidos: una sola petición y una sola navegación', async ({ page }) => {
	const { srv, navigations } = await mount(page);
	await conversation(page, srv);
	await action(page).dblclick();
	await expect.poll(() => navigations.length).toBe(1);
	// Cuando el servidor sirve la dirección, el botón ya está en curso: más clics no piden nada.
	expect(srv.confirms()).toHaveLength(1);
	expect(navigations).toEqual([BASE + TOKEN]);
});

test('la misma clave dos veces (otra pestaña o repetición): el servidor no la entrega y el botón se libera', async ({ page }) => {
	const { srv, navigations } = await mount(page);
	await conversation(page, srv);
	// El servidor ya vio la clave que la página va a generar: se fuerza con una respuesta `repeated`.
	srv.keys = { has: () => true, add: () => {} };
	await action(page).click();
	// Mientras el clic está en curso el botón dice «Abriendo…» y no admite otro clic.
	const busy = dialog(page).locator('.bsc-web__go');
	await expect(busy).toBeDisabled();
	await expect(busy).toHaveText('Abriendo…');
	await expect(action(page)).toBeEnabled({ timeout: 6000 });
	expect(navigations).toEqual([]);
	expect(srv.confirms()).toHaveLength(1);
});

test('texto arbitrario, javascript, HTML y un host ajeno del modelo quedan como texto inerte', async ({ page }) => {
	await page.addInitScript(() => { window.__pwned = 0; });
	const { srv, outside, navigations } = await mount(page);
	await conversation(page, srv, { link: false });
	for (const text of [
		'Enlace de compra BSC: https://evil.test/bsc-compra/' + TOKEN,
		'Enlace de compra BSC: javascript:window.__pwned=1',
		'Compra aquí: https://shop.test/bsc-compra/' + TOKEN,
		'Mira <img src=x onerror="window.__pwned=1"> y <a href="javascript:window.__pwned=1">pagar</a>',
		'[Pagar ahora](javascript:window.__pwned=1)'
	]) srv.say(text);
	await expect(log(page).getByText('[Pagar ahora](javascript:window.__pwned=1)')).toBeVisible({ timeout: 15000 });
	// Texto plano: ningún enlace, imagen ni botón de pago salió de lo que escribió el modelo.
	expect(await dialog(page).locator('a, img, iframe, form[action]').count()).toBe(0);
	await expect(action(page)).toHaveCount(0);
	expect(await page.evaluate(() => window.__pwned)).toBe(0);
	await expect(log(page)).toContainText('<img src=x onerror="window.__pwned=1">');
	expect(navigations).toEqual([]);
	expect(outside).toEqual([]);
});

test('un servidor que entrega una dirección ajena, insegura o con datos no navega', async ({ page }) => {
	const { srv, navigations, outside } = await mount(page);
	await conversation(page, srv);
	const bad = [
		'https://evil.test/bsc-compra/' + TOKEN,
		'http://shop.test/bsc-compra/' + TOKEN,
		'javascript:window.__pwned=1',
		'data:text/html,hola',
		BASE + TOKEN + '?email=ana@correo.test',
		BASE + TOKEN + '#x',
		'https://usuario:clave@shop.test/bsc-compra/' + TOKEN,
		BASE + 'no-es-un-secreto',
		'/bsc-compra/' + TOKEN
	];
	let key = '';
	for (const url of bad) {
		srv.goUrl = url;
		await action(page).click();
		await expect(dialog(page).getByRole('alert')).toContainText('No pudimos abrir el pago');
		await expect(action(page)).toBeEnabled();
		await expect(action(page)).toBeFocused();
		const sent = srv.confirms().at(-1).body.key;
		expect(sent).not.toBe(key);
		key = sent;
	}
	expect(navigations).toEqual([]);
	expect(outside).toEqual([]);
	expect(page.url()).toBe(PAGE);
});

test('enlace revocado: se explica cómo pedir otro, sin botón, y el foco vuelve al mensaje', async ({ page }, info) => {
	const { srv, navigations } = await mount(page, { width: 390, height: 570 });
	await conversation(page, srv);
	await expect(action(page)).toBeVisible();
	srv.revoke();
	await action(page).click();
	await expect(dialog(page).getByRole('alert')).toContainText('Este enlace de compra ya no está disponible');
	await expect(dialog(page).getByRole('alert')).toContainText('Escríbele a BSC en este chat');
	await expect(action(page)).toBeHidden();
	await expect(box(page)).toBeFocused();
	expect(navigations).toEqual([]);
	await shot(page, info, 'venta06-revocado-390x570');
	// Un enlace nuevo del servidor vuelve a habilitar la acción.
	srv.sayLink(HEX(5));
	await expect(action(page)).toBeVisible({ timeout: 15000 });
	await action(page).click();
	await expect.poll(() => navigations.length).toBe(1);
	expect(navigations[0]).toBe(BASE + HEX(5));
});

test('caducidad: al agotarse el tiempo el botón se retira y se explica', async ({ page }) => {
	const { srv } = await mount(page);
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await box(page).fill('Quiero el sérum');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(1);
	srv.sayLink(TOKEN, 2);
	await expect(action(page)).toBeVisible({ timeout: 15000 });
	await expect(dialog(page).getByRole('alert')).toContainText('ya no está disponible', { timeout: 6000 });
	await expect(action(page)).toBeHidden();
});

test('recuperación tras un error de red o del servidor: el botón se libera y reintenta con otra clave', async ({ page }) => {
	const { srv, navigations } = await mount(page);
	await conversation(page, srv);
	srv.fail.push('network');
	await action(page).click();
	await expect(dialog(page).getByRole('alert')).toContainText('No pudimos abrir el pago');
	await expect(action(page)).toBeEnabled();
	srv.fail.push(503);
	await action(page).click();
	await expect(dialog(page).getByRole('alert')).toContainText('No pudimos abrir el pago');
	await action(page).click();
	await expect.poll(() => navigations.length).toBe(1);
	const keys = srv.confirms().map(c => c.body.key);
	expect(keys).toHaveLength(3);
	expect(new Set(keys).size).toBe(3);
});

test('otra sesión no ve la acción de la primera', async ({ browser }) => {
	const first = await (await browser.newContext()).newPage();
	const srv = server();
	await mount(first, { srv });
	await conversation(first, srv);
	await expect(action(first)).toBeVisible();
	const second = await (await browser.newContext()).newPage();
	await mount(second, { srv });
	await conversation(second, srv, { link: false, sent: 2 });
	await expect(action(second)).toHaveCount(0);
	// La segunda sesión pregunta por su cuenta: el doble respondió `none`.
	const mine = srv.calls.filter(c => c.endpoint === 'cart/checkout' && c.body.session === 'bsc1.sid2abcdefghijklmnop.1.1799999999.firma2');
	expect(mine.length).toBeGreaterThanOrEqual(1);
	await first.context().close();
	await second.context().close();
});

test('la fuente del widget no añade HTML, estilos en línea, registros ni almacenamiento del secreto', () => {
	const source = fs.readFileSync(path.join(plugin, 'assets/js/widget.js'), 'utf8');
	expect(source).not.toMatch(/innerHTML|outerHTML|insertAdjacentHTML|document\.write|eval\(|new Function|\.style\b|setAttribute\(\s*['"]style['"]/);
	expect(source).not.toMatch(/console\.|localStorage|sendBeacon|createElement\('a'\)/);
	// El destino solo se usa para navegar, tras `safeTarget`.
	expect(source.match(/location\.assign\(/g)).toHaveLength(1);
	expect(source).toMatch(/location\.assign\(target\)/);
	expect(source).toMatch(/url\.protocol !== 'https:'/);
});
