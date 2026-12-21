/**
 * CAN04 · Continuidad Web a WhatsApp en el widget.
 *
 * Sin sitio local ni red: la página de producto es un cascarón con el marcado que emite Widget.php (ejecutado con BSC_PHP y
 * funciones de WordPress simuladas) y un doble del servidor de WEB01 con la ruta `/web/continue` que describe
 * `CAN04/module-wiring.md`. Toda solicitud a otro origen se corta y se cuenta: debe haber cero. `window.open` se sustituye por un
 * registro: nunca se abre WhatsApp de verdad. El widget se sirve desde las fuentes del plugin.
 */
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_CAN04_SHOTS || '';
// La hoja compilada del repo no se toca: el estilo nuevo se compila aquí, en una carpeta temporal.
const cssDir = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'can04-css-'));
const sass = path.resolve(__dirname, '../../../node_modules/sass/sass.js');
const built = spawnSync(process.execPath, [sass, path.resolve(__dirname, '../../../sass/plugins/bsc-chat/assets/css/widget.scss'), path.join(cssDir, 'widget.css'), '--no-source-map'], { encoding: 'utf8' });
if (built.status !== 0) throw new Error(built.stderr || built.stdout || 'sass');
const ORIGIN = 'https://shop.test';
const THEME = ORIGIN + '/wp-content/themes/wp-bsc-theme-v2';
const PAGE = ORIGIN + '/producto/serum-de-ensayo/';
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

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

const CODE = 'K7M4Q2XP';
const WA = 'https://wa.me/573005550100?text=' + encodeURIComponent('Hola, vengo de la web. Referencia: ' + CODE);
const SECRETS = ['Sérum de ensayo', 'portería', '3001234567', 'ana@correo.test'];

/**
 * Doble del servidor. `link` decide qué responde la ruta de continuidad; `fail` encola fallos (red o estado) para el siguiente
 * clic; `goUrl` permite probar un servidor hostil; `expires` fija la vida del código en segundos.
 */
function server() {
	const s = {
		calls: [], sessions: new Map(), last: null, opened: 0, keys: new Set(), fail: [], goUrl: null, expires: 3600, mode: 'available',
		say(text) { const e = s.sessions.get(s.last); e.seq += 1; e.replies.push({ seq: e.seq, text, at: 1797000000 + e.seq }); },
		count(endpoint) { return s.calls.filter(c => c.endpoint === endpoint).length; },
		confirms() { return s.calls.filter(c => c.endpoint === 'continue' && c.body.confirm === true); },
		previews() { return s.calls.filter(c => c.endpoint === 'continue' && c.body.confirm === undefined); }
	};
	s.handle = async (route) => {
		const request = route.request();
		const url = new URL(request.url());
		const endpoint = url.pathname.split('/web/')[1];
		let body = null;
		try { body = JSON.parse(request.postData() || ''); } catch (e) { return route.fulfill({ status: 400, json: {} }); }
		s.calls.push({ endpoint, body, url: request.url() });
		if (endpoint === 'sessions') {
			s.opened += 1;
			const session = 'bsc1.sid' + s.opened + 'abcdefghijklmnop.1.1799999999.firma' + s.opened;
			s.sessions.set(session, { seq: 0, replies: [] });
			s.last = session;
			return route.fulfill({ status: 201, json: { session, expires_in: 86400 } });
		}
		const entry = s.sessions.get(body.session);
		if (!entry) return route.fulfill({ status: 403, json: { code: 'bsc_chat_forbidden' } });
		if (endpoint === 'messages') return route.fulfill({ status: 202, json: { accepted: true } });
		if (endpoint === 'poll') return route.fulfill({ status: 200, json: { messages: entry.replies.filter(r => r.seq > (body.after || 0)), next: entry.seq } });
		if (endpoint === 'cart/checkout') return route.fulfill({ status: 200, json: { status: 'none' } });
		if (endpoint === 'continue') {
			if (s.mode === 'missing') return route.fulfill({ status: 404, json: { code: 'rest_no_route' } });
			if (!Object.keys(body).every(k => ['session', 'confirm', 'key'].includes(k))) return route.fulfill({ status: 400, json: {} });
			if (body.confirm !== true) return route.fulfill({ status: 200, json: { status: 'available' } });
			const queued = s.fail.shift();
			if (queued === 'network') return route.abort('failed');
			if (queued) return route.fulfill({ status: queued, json: { code: 'forced' } });
			if (!UUID.test(body.key || '')) return route.fulfill({ status: 400, json: {} });
			if (s.mode === 'rejected') return route.fulfill({ status: 200, json: { status: 'rejected', reason: 'disabled' } });
			if (s.keys.has(body.key)) return route.fulfill({ status: 200, json: { status: 'repeated' } });
			s.keys.add(body.key);
			return route.fulfill({ status: 200, json: { status: 'go', url: s.goUrl || WA, expires_in: s.expires } });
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
	await page.addInitScript(() => { window.__opened = []; window.open = (...args) => { window.__opened.push(args); return null; }; });
	page.on('request', (request) => { if (!request.url().startsWith(ORIGIN + '/') && !request.url().startsWith('data:')) outside.push(request.url()); });
	await page.route('**/*', async (route) => {
		const url = new URL(route.request().url());
		if (url.origin !== ORIGIN) return route.abort('blockedbyclient');
		if (url.pathname === '/producto/serum-de-ensayo/') return route.fulfill({ contentType: 'text/html', body: html });
		if (url.pathname.startsWith('/wp-json/bsc-chat/v1/web/')) return srv.handle(route);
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
const ask = (page) => dialog(page).getByRole('button', { name: 'Seguir por WhatsApp' });
const open = (page) => dialog(page).getByRole('button', { name: 'Abrir WhatsApp' });
const log = (page) => dialog(page).getByRole('log');
const opened = (page) => page.evaluate(() => window.__opened);

/** Abre el chat, escribe y deja que llegue una respuesta, que es cuando el widget pregunta si hay continuidad. */
async function conversation(page, srv) {
	await expect(launcher(page)).toBeVisible();
	await launcher(page).click();
	await box(page).fill('Quiero el sérum');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(1);
	srv.say('Te cuento del producto.');
	await expect(log(page).getByText('Te cuento del producto.')).toBeVisible({ timeout: 15000 });
}

async function shot(page, info, name) {
	const body = await page.screenshot();
	await info.attach(name, { body, contentType: 'image/png' });
	if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const noOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth && document.body.scrollWidth <= window.innerWidth);

for (const [width, height] of [[390, 844], [1366, 768]]) {
	test(`${width}×${height}: dos pasos voluntarios, nada se abre hasta el segundo clic y el enlace no lleva datos`, async ({ page }, info) => {
		const { srv, outside } = await mount(page, { width, height });
		await conversation(page, srv);
		await expect(ask(page)).toBeVisible();
		await expect(dialog(page)).toContainText('no incluimos tu nombre, tu teléfono ni tu dirección');
		expect(await noOverflow(page)).toBe(true);
		const frame = await dialog(page).boundingBox();
		expect(frame.x).toBeGreaterThanOrEqual(0);
		expect(frame.y).toBeGreaterThanOrEqual(0);
		expect(frame.x + frame.width).toBeLessThanOrEqual(width + 1);
		expect(frame.y + frame.height).toBeLessThanOrEqual(height + 1);
		expect((await ask(page).boundingBox()).height).toBeGreaterThanOrEqual(44);
		await shot(page, info, `can04-oferta-${width}x${height}`);
		// Preguntar no emite código ni abre nada.
		expect(srv.previews().length).toBeGreaterThanOrEqual(1);
		expect(srv.confirms()).toHaveLength(0);
		// Teclado: desde el cuadro de texto, Mayús+Tab llega al botón (la oferta va antes del estado y del formulario).
		await box(page).focus();
		await page.keyboard.press('Shift+Tab');
		await expect(ask(page)).toBeFocused();
		await page.keyboard.press('Enter');
		await expect(open(page)).toBeVisible();
		await expect(open(page)).toBeFocused();
		await expect(dialog(page)).toContainText('No enviamos nada hasta que tú pulses Enviar allí');
		expect(await opened(page)).toEqual([]);
		expect(srv.confirms()).toHaveLength(1);
		expect(srv.confirms()[0].body.key).toMatch(UUID);
		expect(Object.keys(srv.confirms()[0].body).sort()).toEqual(['confirm', 'key', 'session']);
		await shot(page, info, `can04-listo-${width}x${height}`);
		// El código no está en la página, ni en el almacenamiento, ni en la consola.
		expect(await page.content()).not.toContain(CODE);
		expect(await page.evaluate(() => JSON.stringify(sessionStorage) + JSON.stringify(localStorage))).not.toContain(CODE);
		await page.keyboard.press('Enter');
		const calls = await opened(page);
		expect(calls).toHaveLength(1);
		expect(calls[0][0]).toBe(WA);
		expect(calls[0][2]).toBe('noopener,noreferrer');
		// Nada personal en el destino.
		const url = new URL(calls[0][0]);
		expect([...url.searchParams.keys()]).toEqual(['text']);
		for (const secret of SECRETS) expect(decodeURIComponent(calls[0][0])).not.toContain(secret);
		expect(srv.calls.map(c => c.url).join(' ')).not.toContain(CODE);
		expect(outside).toEqual([]);
	});
}

test('la pérdida de conexión al pedir el enlace no rompe la conversación y se puede reintentar', async ({ page }) => {
	const { srv, outside } = await mount(page);
	await conversation(page, srv);
	srv.fail.push('network');
	await ask(page).click();
	await expect(dialog(page)).toContainText('No pudimos preparar WhatsApp');
	await expect(ask(page)).toBeEnabled();
	await expect(ask(page)).toBeFocused();
	expect(await opened(page)).toEqual([]);
	// La conversación sigue: se puede escribir y enviar.
	await box(page).fill('¿Tienen envíos?');
	await dialog(page).getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect.poll(() => srv.count('messages')).toBe(2);
	// Un error del servidor tampoco abre nada.
	srv.fail.push(500);
	await ask(page).click();
	await expect(dialog(page)).toContainText('No pudimos preparar WhatsApp');
	// Con la red de vuelta funciona, con otra clave.
	await ask(page).click();
	await expect(open(page)).toBeVisible();
	const keys = srv.confirms().map(c => c.body.key);
	expect(new Set(keys).size).toBe(keys.length);
	expect(outside).toEqual([]);
});

test('el código vence: el botón de abrir desaparece y se puede pedir otro', async ({ page }) => {
	const { srv } = await mount(page);
	srv.expires = 1;
	await conversation(page, srv);
	await ask(page).click();
	await expect(open(page)).toBeVisible();
	await expect(open(page)).toBeHidden({ timeout: 4000 });
	await expect(dialog(page)).toContainText('El enlace de WhatsApp venció');
	await expect(ask(page)).toBeVisible();
	expect(await opened(page)).toEqual([]);
	srv.expires = 3600;
	await ask(page).click();
	await expect(open(page)).toBeVisible();
	expect(srv.confirms()).toHaveLength(2);
});

test('doble clic: una sola solicitud en curso', async ({ page }) => {
	const { srv } = await mount(page);
	await conversation(page, srv);
	await ask(page).dblclick();
	await expect(open(page)).toBeVisible();
	expect(srv.confirms()).toHaveLength(1);
});

test('un servidor que entrega un destino ajeno, inseguro o con datos no abre nada', async ({ page }) => {
	const { srv, outside } = await mount(page);
	await conversation(page, srv);
	const bad = [
		'https://evil.test/573005550100?text=hola',
		'http://wa.me/573005550100?text=hola',
		'javascript:window.__pwned=1',
		'https://wa.me/573005550100?text=hola&phone=3001234567',
		'https://wa.me/573005550100?phone=3001234567',
		'https://wa.me/573005550100?text=hola#x',
		'https://usuario:clave@wa.me/573005550100?text=hola',
		'https://wa.me/14155550100?text=hola',
		'https://wa.me/573005550100?text=' + encodeURIComponent('<img src=x>'),
		'https://wa.me.evil.test/573005550100?text=hola',
		'/573005550100?text=hola'
	];
	for (const url of bad) {
		srv.goUrl = url;
		await ask(page).click();
		await expect(dialog(page)).toContainText('No pudimos preparar WhatsApp');
		await expect(open(page)).toBeHidden();
		await expect(ask(page)).toBeEnabled();
	}
	expect(await opened(page)).toEqual([]);
	expect(outside).toEqual([]);
});

test('sin ruta o con el canal apagado no se ofrece, y la conversación sigue igual', async ({ page }) => {
	const { srv } = await mount(page);
	srv.mode = 'missing';
	await conversation(page, srv);
	await expect.poll(() => srv.previews().length).toBeGreaterThanOrEqual(1);
	await expect(ask(page)).toBeHidden();
	await expect(dialog(page).getByRole('button', { name: 'Enviar', exact: true })).toBeEnabled();
});

test('permiso retirado: el servidor rechaza y el widget lo explica sin abrir nada', async ({ page }) => {
	const { srv } = await mount(page);
	await conversation(page, srv);
	srv.mode = 'rejected';
	await ask(page).click();
	await expect(dialog(page)).toContainText('Por ahora no podemos seguir por WhatsApp');
	await expect(ask(page)).toBeHidden();
	await expect(open(page)).toBeHidden();
	expect(await opened(page)).toEqual([]);
	await expect(box(page)).toBeEnabled();
});
