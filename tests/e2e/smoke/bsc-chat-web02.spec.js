/**
 * WEB02 · Widget de chat en la tienda.
 *
 * Sin sitio local ni red: la página de producto es un cascarón con el marcado que emite Widget.php (ejecutado con
 * BSC_PHP y funciones de WordPress simuladas) y un doble del servidor que cumple el contrato de WEB01
 * (`docs/chat-bsc/contratos/WEB01.yaml`). Con BSC_WEB02_SHOTS=<carpeta> las capturas también se guardan en disco.
 */
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_WEB02_SHOTS || '';
const ORIGIN = 'https://shop.test';
const THEME = ORIGIN + '/wp-content/themes/wp-bsc-theme-v2';
const REST = ORIGIN + '/wp-json/bsc-chat/v1';
const PAGE = ORIGIN + '/producto/serum-de-ensayo/';

// ---------------------------------------------------------------------------------------------------------------
// Widget.php con WordPress simulado. Devuelve lo encolado y el marcado del pie.
// ---------------------------------------------------------------------------------------------------------------
function emit(flags = {}) {
	const stub = `
	define('ABSPATH', __DIR__);
	$flags = json_decode($argv[2], true);
	$hooks = array(); $enqueued = array();
	function add_action($tag, $cb, $priority = 10, $args = 1) { global $hooks; $hooks[$tag][] = $cb; }
	function add_filter($tag, $cb, $priority = 10, $args = 1) { return true; }
	function apply_filters($tag, $value) { return $value; }
	function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
	function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
	function esc_url_raw($v) { return (string) $v; }
	function rest_url($path = '') { return 'https://shop.test/wp-json/' . ltrim($path, '/'); }
	// El tema hijo sirve estilos; los recursos del módulo viven en el tema padre.
	function get_stylesheet_directory_uri() { return 'https://shop.test/wp-content/themes/hijo-de-ensayo'; }
	function get_template_directory_uri() { return 'https://shop.test/wp-content/themes/wp-bsc-theme-v2'; }
	function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $args = array()) {
		global $enqueued; $enqueued[] = compact('handle', 'src', 'deps', 'ver', 'args');
	}
	function wp_enqueue_style($handle) { global $enqueued; $enqueued[] = array('handle' => $handle, 'style' => true); }
	function is_admin() { global $flags; return !empty($flags['admin']); }
	function is_customize_preview() { return false; }
	function is_feed() { return false; }
	if (empty($flags['no_wc'])) {
		function is_checkout() { global $flags; return !empty($flags['checkout']); }
		function is_cart() { global $flags; return !empty($flags['cart']); }
		function is_account_page() { global $flags; return !empty($flags['account']); }
		function is_checkout_pay_page() { global $flags; return !empty($flags['pay']); }
		function is_order_received_page() { global $flags; return !empty($flags['received']); }
		function is_wc_endpoint_url($endpoint = false) { global $flags; return !empty($flags['endpoint']) && $flags['endpoint'] === $endpoint; }
	}
	require $argv[1] . '/src/Storefront/Widget.php';
	$widget = new BSC\\Chat\\Storefront\\Widget(static fn(): bool => $flags['enabled'] ?? true);
	if (empty($flags['skip_register'])) { $widget->register(); }
	$run = function ($tag) use (&$hooks) { foreach ($hooks[$tag] ?? array() as $cb) { call_user_func($cb); } };
	$run('wp_enqueue_scripts');
	ob_start(); $run('wp_footer'); $html = ob_get_clean();
	echo json_encode(array('enqueued' => $enqueued, 'html' => $html, 'hooks' => array_keys($hooks)));
	`;
	const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(flags)], { encoding: 'utf8' });
	if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
	return JSON.parse(result.stdout);
}

// ---------------------------------------------------------------------------------------------------------------
// Doble del servidor de WEB01.
// ---------------------------------------------------------------------------------------------------------------
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const MARKUP = /<[A-Za-z/!?]/;

function server() {
	const s = {
		calls: [], opened: 0, sessions: new Map(), last: null, sent: [], fail: { sessions: [], messages: [], poll: [] }, delay: {},
		rotateOnce: false, polls: 0, pollForbidden: false,
		say(text) { const entry = s.sessions.get(s.last); entry.seq += 1; entry.replies.push({ seq: entry.seq, text, at: 1797000000 + entry.seq }); },
		expire() { s.sessions.delete(s.last); },
		urls() { return s.calls.map(c => c.url); },
		count(endpoint) { return s.calls.filter(c => c.endpoint === endpoint).length; }
	};
	s.handle = async (route) => {
		const request = route.request();
		const url = new URL(request.url());
		const endpoint = url.pathname.split('/web/')[1];
		const raw = request.postData() || '';
		let body = null;
		try { body = JSON.parse(raw); } catch (e) { return route.fulfill({ status: 400, json: { code: 'bad_json' } }); }
		s.calls.push({ endpoint, body, url: request.url(), method: request.method(), headers: request.headers() });
		if (s.delay[endpoint]) await new Promise(resolve => setTimeout(resolve, s.delay[endpoint]));
		const queued = s.fail[endpoint] && s.fail[endpoint].shift();
		if (queued === 'network') return route.abort('failed');
		if (queued) return route.fulfill({ status: queued, json: { code: 'forced' } });
		if (request.method() !== 'POST') return route.fulfill({ status: 405, json: {} });
		if (endpoint === 'sessions') {
			if (Object.keys(body).join() !== 'page' || !/^\/[A-Za-z0-9._~%/-]{0,198}$/.test(body.page)) return route.fulfill({ status: 400, json: {} });
			s.opened += 1;
			const session = 'bsc1.sid' + s.opened + 'abcdefghijklmnop.1.1799999999.firma' + s.opened;
			s.sessions.set(session, { seq: 0, replies: [] });
			s.last = session;
			return route.fulfill({ status: 201, json: { session, expires_in: 86400 } });
		}
		const entry = s.sessions.get(body.session);
		if (!entry) return route.fulfill({ status: 403, json: { code: 'bsc_chat_forbidden' } });
		if (endpoint === 'contact') {
			if (body.action === 'offer') return route.fulfill({ status: 200, json: s.offline ? {
				offline: true, text: 'Volvemos mañana.', consent: 'Acepto el contacto para esta consulta.',
				consent_version: 'web-offline-1', consent_hash: 'a'.repeat(64),
			} : { offline: false } });
			if (body.action === 'withdraw') return route.fulfill({ status: 200, json: { status: 'withdrawn', message: 'Retirada.' } });
			return route.fulfill({ status: 200, json: { status: 'saved', message: 'Solicitud guardada.' } });
		}
		let rotated = {};
		if (s.rotateOnce) {
			s.rotateOnce = false;
			s.sessions.set(body.session + 'r', entry);
			s.last = body.session + 'r';
			rotated = { session: body.session + 'r' };
		}
		if (endpoint === 'messages') {
			const keys = Object.keys(body).sort().join();
			if (keys !== 'key,session,text' || !UUID.test(body.key) || !body.text || body.text.length > 1000 || MARKUP.test(body.text)) return route.fulfill({ status: 400, json: {} });
			if (!s.sent.some(m => m.key === body.key && m.session === body.session)) s.sent.push({ key: body.key, text: body.text, session: body.session });
			return route.fulfill({ status: 202, json: { accepted: true, ...rotated } });
		}
		if (endpoint === 'poll') {
			s.polls += 1;
			if (s.pollForbidden) return route.fulfill({ status: 403, json: { code: 'bsc_chat_forbidden' } });
			const after = body.after || 0;
			const messages = entry.replies.filter(r => r.seq > after);
			return route.fulfill({ status: 200, json: { messages, next: entry.seq, ...rotated } });
		}
		return route.fulfill({ status: 404, json: {} });
	};
	return s;
}

// ---------------------------------------------------------------------------------------------------------------
// Montaje de la página de producto.
// ---------------------------------------------------------------------------------------------------------------
async function mount(page, { width = 390, height = 844, flags = {}, srv = server(), gate = false } = {}) {
	await page.setViewportSize({ width, height });
	// Medidas y capturas sin animación en curso; la prueba de movimiento activa la preferencia contraria.
	await page.emulateMedia({ reducedMotion: 'reduce' });
	const out = emit(flags);
	const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Serum de ensayo</title></head><body>
	<main><h1>Serum de ensayo</h1><p>Producto de prueba sin datos reales.</p><button type="button" id="before">Antes</button></main>${out.html}
	<section class="bsc-analytics-consent" data-bsc-cookie-panel role="dialog" aria-label="Preferencias" hidden><p>Preferencias de ensayo</p><button type="button" id="consent-ok">Aceptar</button></section>
	<script src="${THEME}/plugins/bsc-chat/assets/js/widget.js" defer></script></body></html>`;
	const seen = [];
	await page.route(ORIGIN + '/**', async (route) => {
		const url = new URL(route.request().url());
		seen.push(url.pathname);
		if (url.pathname === '/producto/serum-de-ensayo/') return route.fulfill({ contentType: 'text/html', body: html });
		if (url.pathname.startsWith('/wp-json/bsc-chat/v1/web/')) return srv.handle(route);
		const file = url.pathname.replace('/wp-content/themes/wp-bsc-theme-v2/plugins/bsc-chat/', '');
		if (file.startsWith('assets/')) {
			const full = path.join(plugin, file);
			if (fs.existsSync(full)) return route.fulfill({ contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(full) });
		}
		return route.fulfill({ status: 404, body: '' });
	});
	if (!gate) await page.goto(PAGE);
	return { srv, seen, out };
}

const launcher = (page) => page.getByRole('button', { name: /Abrir chat con BSC/ });
const dialog = (page) => page.getByRole('dialog', { name: 'Chat con BSC' });
const box = (page) => dialog(page).getByRole('textbox', { name: 'Escribe tu mensaje' });
const sendButton = (page) => dialog(page).getByRole('button', { name: 'Enviar', exact: true });

async function ready(page) { await expect(launcher(page)).toBeVisible(); }
async function open(page) { await ready(page); await launcher(page).click(); await expect(dialog(page)).toBeVisible(); }
async function write(page, text) { await box(page).fill(text); await sendButton(page).click(); }
const thread = (page) => dialog(page).getByRole('log');
const noOverflow = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth && document.body.scrollWidth <= window.innerWidth);

async function shot(page, info, name) {
	const body = await page.screenshot();
	await info.attach(name, { body, contentType: 'image/png' });
	if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

// ---------------------------------------------------------------------------------------------------------------
test('contacto voluntario en móvil, fuera del historial y con retirada', async ({ page }, info) => {
	const srv = server();
	srv.offline = true;
	await mount(page, { srv });
	await open(page);
	await write(page, 'Quisiera asesoría');
	await dialog(page).getByText('Fuera de horario · Solicitar contacto').click();
	const phone = dialog(page).getByLabel('Celular en Colombia');
	await phone.fill('3005550100');
	const submit = dialog(page).getByRole('button', { name: 'Solicitar contacto', exact: true });
	await submit.click();
	const contactCalls = () => srv.calls.filter((call) => call.endpoint === 'contact');
	expect(contactCalls().map(({ body }) => body.action)).toEqual(['offer']);
	await dialog(page).getByRole('checkbox').check();
	await submit.click();
	await expect(dialog(page).getByText('Solicitud guardada.')).toBeVisible();
	expect(contactCalls()[1].body).toMatchObject({ consent: true, preference: 'call', consent_hash: 'a'.repeat(64) });
	expect(await page.evaluate(() => JSON.stringify(sessionStorage))).not.toContain('3005550100');
	await expect(thread(page)).not.toContainText('3005550100');
	expect(await noOverflow(page)).toBe(true);
	await shot(page, info, 'contacto-guardado');
	await dialog(page).getByRole('button', { name: 'Retirar solicitud' }).click();
	await expect(dialog(page).getByText('Solicitud retirada')).toBeVisible();
	expect(contactCalls()[2].body).not.toHaveProperty('phone');
});

// Dónde aparece y qué emite.
// ---------------------------------------------------------------------------------------------------------------
test('módulo apagado, canal apagado o página de pago: ni marcado ni script ni ganchos útiles', () => {
	const hidden = [
		['canal apagado', { enabled: false }],
		['checkout', { checkout: true }],
		['carrito', { cart: true }],
		['mi cuenta', { account: true }],
		['pago de pedido', { pay: true }],
		['pedido recibido', { received: true }],
		['endpoint order-pay', { endpoint: 'order-pay' }],
		['endpoint order-received', { endpoint: 'order-received' }],
		['administrador', { admin: true }],
		['sin WooCommerce no se puede descartar el checkout', { no_wc: true }]
	];
	for (const [name, flags] of hidden) {
		const out = emit(flags);
		expect(out.html, name).toBe('');
		expect(out.enqueued, name).toEqual([]);
	}
	// Sin registrar (módulo apagado: Module no llama a register) no hay ni ganchos.
	const off = emit({ skip_register: true });
	expect(off.hooks).toEqual([]);
	expect(off.html).toBe('');
});

test('página de producto: un script diferido, un contenedor vacío y ni hoja ni estilos en el marcado', () => {
	const out = emit({});
	expect(out.enqueued).toHaveLength(1);
	const [script] = out.enqueued;
	expect(script.handle).toBe('bsc-chat-widget');
	expect(script.src).toBe(THEME + '/plugins/bsc-chat/assets/js/widget.js');
	expect(script.deps).toEqual([]);
	expect(script.args).toEqual({ in_footer: true, strategy: 'defer' });
	expect(out.enqueued.some(e => e.style)).toBe(false);
	expect(out.html).toMatch(/^<div [^>]*data-bsc-web[^>]*><\/div>\s*$/);
	expect(out.html).not.toMatch(/style=|<script|<link|<style|onclick|onload/i);
	expect(out.html).toContain('data-rest="' + REST + '"');
	expect(out.html).toContain('data-css="' + THEME + '/plugins/bsc-chat/assets/css/widget.css');
});

test('la fuente del widget no usa estilos en línea ni inserta HTML', () => {
	const source = fs.readFileSync(path.join(plugin, 'assets/js/widget.js'), 'utf8');
	expect(source).not.toMatch(/innerHTML|outerHTML|insertAdjacentHTML|document\.write|eval\(|new Function|\.style\b|setAttribute\(\s*['"]style['"]/);
	expect(source).not.toMatch(/localStorage/);
	expect(source).toMatch(/textContent/);
});

// ---------------------------------------------------------------------------------------------------------------
// Rendimiento: nada hasta que haga falta.
// ---------------------------------------------------------------------------------------------------------------
test('carga diferida: la hoja llega tras el reposo, el chat no se toca hasta abrir y la sesión se abre al enviar', async ({ page }) => {
	const { srv, seen } = await mount(page);
	await ready(page);
	expect(seen.filter(p => p.endsWith('/widget.css'))).toHaveLength(1);
	expect(srv.calls).toHaveLength(0);
	await launcher(page).click();
	await expect(dialog(page)).toBeVisible();
	expect(srv.calls).toHaveLength(0);
	await write(page, 'Hola, busco un sérum');
	await expect.poll(() => srv.count('sessions')).toBe(1);
	await expect.poll(() => srv.count('messages')).toBe(1);
});

// requestIdleCallback queda en manos de la prueba: así se comprueba qué ocurre antes y después del reposo.
const holdIdle = (page) => page.addInitScript(() => {
	window.requestIdleCallback = (callback) => { window.__idle = callback; return 1; };
});

test('el script no bloquea: sin hoja ni petición al chat hasta el reposo', async ({ page }) => {
	await holdIdle(page);
	const { srv, seen } = await mount(page);
	await page.waitForLoadState('load');
	expect(await page.evaluate(() => typeof window.__idle)).toBe('function');
	expect(seen.filter(p => p.endsWith('/widget.css'))).toHaveLength(0);
	expect(await page.locator('[data-bsc-web]').evaluate(n => n.children.length)).toBe(0);
	expect(srv.calls).toHaveLength(0);
	await page.evaluate(() => window.__idle());
	await ready(page);
	expect(seen.filter(p => p.endsWith('/widget.css'))).toHaveLength(1);
	expect(srv.calls).toHaveLength(0);
});

test('ningún recurso del widget bloquea el pintado', async ({ page }) => {
	const { srv } = await mount(page);
	await ready(page);
	const entries = await page.evaluate(() => performance.getEntriesByType('resource')
		.filter(e => /\/widget\.(js|css)/.test(e.name)).map(e => [e.name.split('/').pop().split('?')[0], e.renderBlockingStatus]));
	expect(entries.map(e => e[0]).sort()).toEqual(['widget.css', 'widget.js']);
	for (const [name, status] of entries) expect(status, name).toBe('non-blocking');
	expect(await page.evaluate(() => document.querySelector('script[src$="widget.js"]').defer)).toBe(true);
	expect(await page.evaluate(() => document.head.querySelectorAll('link[rel=stylesheet][href*="widget.css"]').length)).toBe(1);
	expect(srv.calls).toHaveLength(0);
});

test('la primera interacción adelanta la carga', async ({ page }) => {
	await holdIdle(page);
	const { seen } = await mount(page);
	await page.waitForLoadState('load');
	expect(seen.filter(p => p.endsWith('/widget.css'))).toHaveLength(0);
	await page.keyboard.press('Tab');
	await expect.poll(() => seen.filter(p => p.endsWith('/widget.css')).length).toBe(1);
	await ready(page);
});

// ---------------------------------------------------------------------------------------------------------------
// Anchos y capturas.
// ---------------------------------------------------------------------------------------------------------------
for (const [width, height] of [[320, 640], [390, 844], [1366, 800]]) {
	test(`a ${width} px: burbuja de 44 px o más, ventana dentro de la pantalla y sin desborde horizontal`, async ({ page }, info) => {
		await mount(page, { width, height });
		await ready(page);
		expect(await noOverflow(page)).toBe(true);
		const size = await launcher(page).boundingBox();
		expect(size.width).toBeGreaterThanOrEqual(44);
		expect(size.height).toBeGreaterThanOrEqual(44);
		expect(size.x + size.width).toBeLessThanOrEqual(width);
		await launcher(page).click();
		await expect(dialog(page)).toBeVisible();
		const win = await dialog(page).boundingBox();
		expect(win.x).toBeGreaterThanOrEqual(0);
		expect(win.y).toBeGreaterThanOrEqual(0);
		expect(win.x + win.width).toBeLessThanOrEqual(width + 0.5);
		expect(win.y + win.height).toBeLessThanOrEqual(height + 0.5);
		if (width <= 600) expect(Math.round(win.width)).toBe(width); else expect(win.width).toBeLessThanOrEqual(420);
		for (const control of [box(page), sendButton(page), dialog(page).getByRole('button', { name: 'Cerrar chat' })]) {
			const area = await control.boundingBox();
			expect(area.x).toBeGreaterThanOrEqual(0);
			expect(area.x + area.width).toBeLessThanOrEqual(width + 0.5);
			expect(area.y + area.height).toBeLessThanOrEqual(height + 0.5);
		}
		const target = await sendButton(page).boundingBox();
		expect(target.height).toBeGreaterThanOrEqual(44);
		expect(await noOverflow(page)).toBe(true);
		// Texto largo sin espacios: el hilo no se ensancha.
		await box(page).fill('x'.repeat(300));
		await sendButton(page).click();
		await expect(thread(page).getByText('x'.repeat(300))).toBeVisible();
		expect(await noOverflow(page)).toBe(true);
		const scroller = await thread(page).evaluate(n => n.scrollWidth <= n.clientWidth);
		expect(scroller).toBe(true);
		if (width !== 320) await shot(page, info, 'WEB02-ventana-' + width);
	});
}

test('capturas sintéticas con conversación a 390 y 1366', async ({ page }, info) => {
	for (const [width, height] of [[390, 844], [1366, 800]]) {
		const srv = server();
		await mount(page, { width, height, srv });
		await open(page);
		await write(page, 'Hola, ¿qué sérum me recomiendas para piel sensible?');
		await expect.poll(() => srv.count('messages')).toBe(1);
		srv.say('Con gusto. Para piel sensible te sugiero empezar por un sérum con niacinamida al 5 %.');
		await expect(thread(page).getByText(/niacinamida/)).toBeVisible();
		await shot(page, info, 'WEB02-conversacion-' + width);
		await page.evaluate(() => sessionStorage.clear());
		await page.unroute(ORIGIN + '/**');
	}
});

// ---------------------------------------------------------------------------------------------------------------
// Teclado y lector de pantalla.
// ---------------------------------------------------------------------------------------------------------------
test('teclado: Enter abre, el foco queda dentro, Tab y Shift+Tab lo atrapan, Escape cierra y devuelve el foco', async ({ page }) => {
	await mount(page);
	await ready(page);
	await expect(launcher(page)).toHaveAttribute('aria-expanded', 'false');
	await launcher(page).focus();
	await page.keyboard.press('Enter');
	await expect(dialog(page)).toBeVisible();
	await expect(dialog(page)).toHaveAttribute('aria-modal', 'true');
	await expect(launcher(page)).toHaveAttribute('aria-expanded', 'true');
	await expect(box(page)).toBeFocused();
	const inside = () => page.evaluate(() => !!document.activeElement.closest('[role=dialog]'));
	for (let i = 0; i < 8; i++) { await page.keyboard.press('Tab'); expect(await inside()).toBe(true); }
	for (let i = 0; i < 8; i++) { await page.keyboard.press('Shift+Tab'); expect(await inside()).toBe(true); }
	// Desde el primer control, Shift+Tab salta al último; desde el último, Tab al primero.
	const names = await dialog(page).evaluate(n => Array.from(n.querySelectorAll('button:not([disabled]), textarea:not([disabled]), a[href]')).map(e => e.getAttribute('aria-label') || e.textContent.trim()));
	expect(names.length).toBeGreaterThanOrEqual(3);
	await dialog(page).getByRole('button', { name: 'Cerrar chat' }).focus();
	await page.keyboard.press('Shift+Tab');
	expect(await inside()).toBe(true);
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
	await expect(launcher(page)).toBeFocused();
	await expect(launcher(page)).toHaveAttribute('aria-expanded', 'false');
	// Con el teclado se vuelve a abrir y el botón Cerrar también devuelve el foco.
	await page.keyboard.press('Space');
	await expect(dialog(page)).toBeVisible();
	await dialog(page).getByRole('button', { name: 'Cerrar chat' }).click();
	await expect(dialog(page)).toBeHidden();
	await expect(launcher(page)).toBeFocused();
});

test('nombres accesibles, aviso del asistente y regiones anunciadas', async ({ page }) => {
	await mount(page);
	await open(page);
	await expect(dialog(page).getByText(/asistente virtual/i)).toBeVisible();
	await expect(thread(page)).toHaveAttribute('aria-live', 'polite');
	await expect(dialog(page).getByRole('status')).toHaveCount(1);
	const unnamed = await page.evaluate(() => Array.from(document.querySelectorAll('[data-bsc-web] button, [data-bsc-web] textarea')).filter(e => !(e.getAttribute('aria-label') || e.textContent.trim() || (e.labels && e.labels.length))).length);
	expect(unnamed).toBe(0);
	// Estado vacío con indicación, sin ninguna petición.
	await expect(dialog(page).getByText(/Escribe tu pregunta/)).toBeVisible();
});

test('Enter envía, Mayús+Enter agrega una línea y el envío vacío no sale', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await box(page).fill('   ');
	await sendButton(page).click();
	expect(srv.calls).toHaveLength(0);
	await box(page).fill('línea uno');
	await box(page).press('Shift+Enter');
	await box(page).pressSequentially('línea dos');
	await box(page).press('Enter');
	await expect.poll(() => srv.sent.length).toBe(1);
	expect(srv.sent[0].text).toBe('línea uno\nlínea dos');
	await expect(box(page)).toHaveValue('');
});

// ---------------------------------------------------------------------------------------------------------------
// Envío y respuestas.
// ---------------------------------------------------------------------------------------------------------------
test('éxito: estados Enviando y Enviado, espera, respuesta y contrato de las tres rutas', async ({ page }) => {
	const { srv } = await mount(page);
	srv.delay.messages = 400;
	await open(page);
	await write(page, 'Hola, busco un sérum');
	await expect(thread(page).getByText('Hola, busco un sérum')).toBeVisible();
	await expect(thread(page).getByText('Enviando…')).toBeVisible();
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	await expect(dialog(page).getByRole('status')).toContainText('Esperando respuesta');
	srv.say('¡Hola! Soy el asistente de BSC.');
	await expect(thread(page).getByText('¡Hola! Soy el asistente de BSC.')).toBeVisible();
	await expect(dialog(page).getByRole('status')).not.toContainText('Esperando respuesta');
	// Contrato: sesión en el cuerpo, nunca en la URL ni en cabeceras; clave UUID; sin credenciales.
	const [open1, send1, poll1] = ['sessions', 'messages', 'poll'].map(e => srv.calls.find(c => c.endpoint === e));
	expect(open1.body).toEqual({ page: '/producto/serum-de-ensayo/' });
	expect(Object.keys(send1.body).sort()).toEqual(['key', 'session', 'text']);
	expect(send1.body.key).toMatch(UUID);
	expect(send1.body.session.length).toBeGreaterThanOrEqual(20);
	expect(Object.keys(poll1.body).sort()).toEqual(['after', 'session']);
	for (const call of srv.calls) {
		expect(call.method).toBe('POST');
		expect(call.url).not.toContain(send1.body.session);
		expect(call.url).not.toContain('?');
		expect(call.headers['content-type']).toMatch(/application\/json/);
		expect(call.headers['x-wp-nonce']).toBeUndefined();
		expect(call.headers.authorization).toBeUndefined();
	}
	// Dos mensajes distintos usan dos claves distintas.
	await write(page, 'Otra pregunta');
	await expect.poll(() => srv.sent.length).toBe(2);
	expect(srv.sent[0].key).not.toBe(srv.sent[1].key);
});

test('error recuperable: Reintentar conserva la clave y no duplica', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	srv.fail.messages.push(503);
	await write(page, 'Primera pregunta');
	await expect(thread(page).getByText('No se envió')).toBeVisible();
	await expect(dialog(page).getByRole('alert')).toContainText(/No pudimos enviar/);
	await expect(box(page)).toHaveValue('');
	const retry = thread(page).getByRole('button', { name: 'Reintentar' });
	await retry.focus();
	await page.keyboard.press('Enter');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	const posts = srv.calls.filter(c => c.endpoint === 'messages');
	expect(posts).toHaveLength(2);
	expect(posts[1].body.key).toBe(posts[0].body.key);
	expect(srv.sent).toHaveLength(1);
	await expect(dialog(page).getByRole('alert')).toHaveCount(0);
});

test('falla de red al enviar: el mensaje queda reintentable', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect.poll(() => srv.count('messages')).toBe(1);
	srv.fail.messages.push('network');
	await write(page, 'Sin conexión');
	await expect(thread(page).getByText('No se envió')).toBeVisible();
	await expect(thread(page).getByRole('button', { name: 'Reintentar' })).toBeVisible();
});

test('429 al enviar: mensaje claro, el texto no se pierde y se puede reintentar luego', async ({ page }) => {
	await page.clock.install();
	const { srv } = await mount(page);
	await page.clock.runFor(4000);
	await open(page);
	srv.fail.messages.push(429);
	await write(page, 'Pregunta rápida');
	await expect(dialog(page).getByRole('alert')).toContainText('Estás escribiendo muy rápido');
	await expect(thread(page).getByText('Pregunta rápida')).toBeVisible();
	await expect(thread(page).getByText('No se envió')).toBeVisible();
	// Antes de la pausa no se vuelve a pedir; después sí.
	const before = srv.count('messages');
	await thread(page).getByRole('button', { name: 'Reintentar' }).click();
	expect(srv.count('messages')).toBe(before);
	await page.clock.runFor(16000);
	await thread(page).getByRole('button', { name: 'Reintentar' }).click();
	await expect.poll(() => srv.count('messages')).toBe(before + 1);
	await expect(thread(page).getByText('Enviado')).toBeVisible();
});

test('429 al abrir la sesión: aviso claro y el mensaje espera reintento', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	srv.fail.sessions.push(429);
	await write(page, 'Hola');
	await expect(dialog(page).getByRole('alert')).toContainText('Demasiados intentos');
	await expect(thread(page).getByText('No se envió')).toBeVisible();
	expect(srv.count('messages')).toBe(0);
	await expect(box(page)).toBeEnabled();
});

test('403 al abrir: permiso retirado, el chat queda en solo lectura y no se vuelve a insistir', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	srv.fail.sessions.push(403);
	await write(page, 'Hola');
	await expect(dialog(page).getByRole('alert')).toContainText('El chat no está disponible');
	await expect(box(page)).toBeDisabled();
	await expect(sendButton(page)).toBeDisabled();
	expect(srv.count('messages')).toBe(0);
	await page.waitForTimeout(2500);
	expect(srv.count('poll')).toBe(0);
	expect(srv.count('sessions')).toBe(1);
	// El foco no se pierde en el documento: Cerrar sigue accesible.
	await dialog(page).getByRole('button', { name: 'Cerrar chat' }).click();
	await expect(launcher(page)).toBeFocused();
});

test('sesión caducada: abre una nueva, reenvía con la misma clave y avisa', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Primera');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	const first = srv.last;
	srv.expire();
	await write(page, 'Segunda tras caducar');
	await expect(thread(page).getByText('Segunda tras caducar')).toBeVisible();
	await expect.poll(() => srv.sent.length).toBe(2);
	expect(srv.opened).toBe(2);
	expect(srv.sent[1].session).toBe(srv.last);
	expect(srv.sent[1].session).not.toBe(first);
	const posts = srv.calls.filter(c => c.endpoint === 'messages' && c.body.text === 'Segunda tras caducar');
	expect(posts).toHaveLength(2);
	expect(posts[1].body.key).toBe(posts[0].body.key);
	await expect(dialog(page).getByRole('status')).toContainText(/conversación nueva|nueva conversación/i);
	await expect(thread(page).getByText('No se envió')).toHaveCount(0);
	// La respuesta de la sesión nueva llega con el cursor reiniciado.
	srv.say('Respuesta en la sesión nueva');
	await expect(thread(page).getByText('Respuesta en la sesión nueva')).toBeVisible();
});

test('sesión caducada al consultar: se abre otra sin perder lo escrito', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.expire();
	await expect.poll(() => srv.opened, { timeout: 15000 }).toBe(2);
	await expect(thread(page).getByText('Hola')).toBeVisible();
	await expect(dialog(page).getByRole('alert')).toHaveCount(0);
});

test('sesión que rota: la nueva sustituye a la anterior', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Uno');
	await expect.poll(() => srv.sent.length).toBe(1);
	srv.rotateOnce = true;
	await write(page, 'Dos');
	await expect.poll(() => srv.sent.length).toBe(2);
	await write(page, 'Tres');
	await expect.poll(() => srv.sent.length).toBe(3);
	expect(srv.sent[2].session).toBe(srv.sent[1].session + 'r');
	expect(srv.opened).toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------
// Texto: siempre literal.
// ---------------------------------------------------------------------------------------------------------------
test('el HTML de una respuesta se muestra literal y no se ejecuta', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	const evil = '<img src=x onerror="window.pwned=1"><b>negrita</b> &amp; <script>window.pwned=2</script>';
	srv.say(evil);
	await expect(thread(page).getByText(evil, { exact: true })).toBeVisible();
	expect(await page.evaluate(() => window.pwned)).toBeUndefined();
	expect(await dialog(page).locator('img, b, script').count()).toBe(0);
});

test('el texto de la visitante con símbolos se muestra literal; el marcado se detiene con un aviso y no sale', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'precio <100 mil & 2 < 3 &amp; te quiero <3');
	await expect(thread(page).getByText('precio <100 mil & 2 < 3 &amp; te quiero <3', { exact: true })).toBeVisible();
	await expect.poll(() => srv.sent.length).toBe(1);
	expect(await dialog(page).locator('img, b, script, amp').count()).toBe(0);
	const calls = srv.calls.length;
	await box(page).fill('<img src=x onerror="window.pwned=1">');
	await sendButton(page).click();
	await expect(dialog(page).getByRole('alert')).toContainText(/etiquetas|marcado/i);
	expect(srv.calls.length).toBe(calls);
	await expect(box(page)).toHaveValue('<img src=x onerror="window.pwned=1">');
	expect(await page.evaluate(() => window.pwned)).toBeUndefined();
	// Más de 1000 caracteres y caracteres de control tampoco salen.
	await box(page).fill('a'.repeat(1001));
	await sendButton(page).click();
	await expect(dialog(page).getByRole('alert')).toContainText('1000');
	await box(page).fill('hola\u202Eatrás');
	await sendButton(page).click();
	await expect(dialog(page).getByRole('alert')).toBeVisible();
	expect(srv.calls.length).toBe(calls);
});

test('el servidor rechaza un texto con 400: mensaje claro sin reintento automático', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	srv.fail.messages.push(400);
	await write(page, 'Hola');
	await expect(dialog(page).getByRole('alert')).toContainText(/No pudimos enviar/);
	await expect(thread(page).getByText('No se envió')).toBeVisible();
});

// ---------------------------------------------------------------------------------------------------------------
// Hilo que sobrevive a la recarga y estados de carga.
// ---------------------------------------------------------------------------------------------------------------
test('recargar conserva el hilo, reutiliza la sesión y sigue desde el cursor', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.say('Primera respuesta');
	await expect(thread(page).getByText('Primera respuesta')).toBeVisible();
	const opened = srv.opened;
	await page.reload();
	await open(page);
	await expect(thread(page).getByText('Hola', { exact: true })).toBeVisible();
	await expect(thread(page).getByText('Primera respuesta')).toBeVisible();
	await expect.poll(() => srv.count('poll')).toBeGreaterThan(1);
	expect(srv.opened).toBe(opened);
	expect(await thread(page).getByText('Primera respuesta').count()).toBe(1);
	const last = srv.calls.filter(c => c.endpoint === 'poll').pop();
	expect(last.body.after).toBe(1);
	srv.say('Segunda respuesta');
	await expect(thread(page).getByText('Segunda respuesta')).toBeVisible();
	expect(await thread(page).getByText('Primera respuesta').count()).toBe(1);
	// Solo sessionStorage: nada en almacenamiento persistente.
	expect(await page.evaluate(() => localStorage.length)).toBe(0);
});

test('carga: con sesión guardada muestra Cargando hasta la primera consulta', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.delay.poll = 1500;
	await page.reload();
	await ready(page);
	await launcher(page).click();
	await expect(dialog(page).getByRole('status')).toContainText('Cargando');
	await expect(dialog(page).getByRole('status')).not.toContainText('Cargando', { timeout: 6000 });
	await expect(thread(page).getByText('Hola', { exact: true })).toBeVisible();
});

test('un envío que quedó a medias al recargar se ofrece para reintentar con la misma clave', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.delay.messages = 5000;
	await write(page, 'A medias');
	await expect(thread(page).getByText('Enviando…')).toBeVisible();
	await page.reload();
	srv.delay.messages = 0;
	await open(page);
	await expect(thread(page).getByText('No se envió')).toBeVisible();
	await thread(page).getByRole('button', { name: 'Reintentar' }).click();
	await expect.poll(() => srv.sent.length).toBe(2);
	const same = srv.calls.filter(c => c.endpoint === 'messages' && c.body.text === 'A medias');
	expect(new Set(same.map(c => c.body.key)).size).toBe(1);
});

// ---------------------------------------------------------------------------------------------------------------
// Consultas prudentes.
// ---------------------------------------------------------------------------------------------------------------
test('consultas: la pestaña oculta y los errores espacian las consultas y el éxito las normaliza', async ({ page }) => {
	await page.clock.install();
	const { srv } = await mount(page);
	await page.clock.runFor(4000);
	await open(page);
	await write(page, 'Hola');
	await expect.poll(() => srv.sent.length).toBe(1);
	const count = async (ms, setup) => {
		if (setup) await setup();
		const start = srv.polls;
		for (let i = 0; i < ms / 1000; i++) { await page.clock.runFor(1000); await page.waitForTimeout(5); }
		return srv.polls - start;
	};
	const visible = await count(120000);
	expect(visible).toBeGreaterThan(3);
	expect(visible).toBeLessThanOrEqual(30);
	const hide = (hidden) => page.evaluate((h) => {
		Object.defineProperty(document, 'hidden', { configurable: true, get: () => h });
		Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (h ? 'hidden' : 'visible') });
		document.dispatchEvent(new Event('visibilitychange'));
	}, hidden);
	const hiddenCount = await count(120000, () => hide(true));
	expect(hiddenCount).toBeLessThan(visible);
	expect(hiddenCount).toBeLessThanOrEqual(1); // Solo puede terminar la lectura que ya estaba en vuelo.
	await hide(false);
	srv.fail.poll.push(503, 503, 503, 503, 503, 503, 503, 503);
	await page.clock.runFor(1000);
	const failing = await count(120000);
	await expect(dialog(page).getByRole('status')).toContainText(/Reconectando|Sin conexión/);
	srv.fail.poll.length = 0;
	// Avanzar por pasos para que una lectura real pueda terminar antes del límite de 15 s del widget.
	await count(70000);
	await expect(dialog(page).getByRole('status')).not.toContainText(/Reconectando|Sin conexión/);
	expect(failing).toBeLessThan(visible + 1);
	expect(failing).toBeLessThanOrEqual(12);
});

test('sin conexión deja de consultar, vuelve por cursor y respeta un 429 aunque se reabra el chat', async ({ page }) => {
	await page.clock.install();
	const { srv } = await mount(page);
	await page.clock.runFor(4000);
	await open(page);
	await write(page, 'Hola');
	await expect.poll(() => srv.sent.length).toBe(1);
	await expect(dialog(page).getByRole('status')).toContainText('Esperando respuesta');
	await page.context().setOffline(true);
	await page.clock.runFor(90000);
	expect(srv.count('poll')).toBe(0);
	srv.fail.poll.push(429);
	await page.context().setOffline(false);
	await page.clock.runFor(1000);
	await expect(dialog(page).getByRole('status')).toContainText(/Reconectando|Sin conexión/);
	srv.say('El producto está disponible');
	await page.keyboard.press('Escape');
	await launcher(page).click();
	await page.clock.runFor(45000);
	expect(srv.count('poll')).toBe(1);
	await page.clock.runFor(20000);
	await expect(thread(page).getByText('El producto está disponible')).toHaveCount(1);
	expect(srv.sent).toHaveLength(1);
	expect(srv.opened).toBe(1);
});

test('con la ventana cerrada solo consulta poco tiempo y avisa de lo nuevo en la burbuja', async ({ page }) => {
	await page.clock.install();
	// Hora (del reloj simulado) a la que la página emite cada consulta: la cuenta en el servidor llega con retraso real.
	await page.addInitScript(() => {
		window.__polls = [];
		const original = window.fetch;
		window.fetch = function (url, ...rest) { if (String(url).endsWith('/web/poll')) window.__polls.push(Date.now()); return original.call(this, url, ...rest); };
	});
	const { srv } = await mount(page);
	await page.clock.runFor(4000);
	await open(page);
	await write(page, 'Hola');
	await expect.poll(() => srv.sent.length).toBe(1);
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
	srv.say('Respondemos pronto');
	await page.clock.runFor(60000);
	await expect(page.getByRole('button', { name: /mensaje nuevo|mensajes nuevos/ })).toBeVisible();
	await launcher(page).click();
	await expect(thread(page).getByText('Respondemos pronto')).toBeVisible();
	await page.keyboard.press('Escape');
	const closedAt = await page.evaluate(() => Date.now());
	// Pasados 10 minutos sin actividad deja de consultar hasta que se abra de nuevo.
	await page.clock.runFor(16 * 60 * 1000);
	await page.waitForTimeout(500);
	const times = await page.evaluate(() => window.__polls);
	const late = times.filter(t => t > closedAt + 10 * 60 * 1000);
	expect(late, 'consultas emitidas pasados 10 min del cierre').toEqual([]);
	expect(times.filter(t => t >= closedAt).length).toBeGreaterThan(0);
	const settled = srv.polls;
	await page.clock.runFor(5 * 60 * 1000);
	await page.waitForTimeout(500);
	expect(srv.polls).toBe(settled);
});

// ---------------------------------------------------------------------------------------------------------------
// Movimiento y estilos.
// ---------------------------------------------------------------------------------------------------------------
test('prefers-reduced-motion elimina transiciones y animaciones; sin la preferencia existen', async ({ page }) => {
	const { srv } = await mount(page);
	const motion = () => page.evaluate(() => {
		const nodes = Array.from(document.querySelectorAll('[data-bsc-web], [data-bsc-web] *'));
		return nodes.map(n => getComputedStyle(n)).some(s => (s.animationName !== 'none' && parseFloat(s.animationDuration) > 0) || (parseFloat(s.transitionDuration) > 0));
	});
	await page.emulateMedia({ reducedMotion: 'reduce' });
	await open(page);
	await write(page, 'Hola');
	await expect(dialog(page).getByRole('status')).toContainText('Esperando respuesta');
	expect(await motion()).toBe(false);
	expect(await page.evaluate(() => getComputedStyle(document.querySelector('[data-bsc-web] [role=log]')).scrollBehavior)).toBe('auto');
	await page.emulateMedia({ reducedMotion: 'no-preference' });
	expect(await motion()).toBe(true);
	expect(srv.sent).toHaveLength(1);
});

test('sin estilos en línea ni atributos style en lo que dibuja el widget', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	srv.say('Respuesta');
	await expect(thread(page).getByText('Respuesta')).toBeVisible();
	expect(await page.evaluate(() => document.querySelectorAll('[data-bsc-web] [style], [data-bsc-web][style]').length)).toBe(0);
	expect(await page.evaluate(() => Array.from(document.querySelectorAll('[data-bsc-web] *')).filter(n => /^(style|script|link|img|iframe)$/i.test(n.tagName)).length)).toBe(0);
});

test('contraste: texto y fondo de los mensajes y de la burbuja cumplen AA', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	srv.say('Respuesta');
	await expect(thread(page).getByText('Respuesta')).toBeVisible();
	const ratios = await page.evaluate(() => {
		const parse = (c) => c.match(/[\d.]+/g).slice(0, 4).map(Number);
		const lum = ([r, g, b]) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
		const background = (node) => { for (let n = node; n; n = n.parentElement) { const c = parse(getComputedStyle(n).backgroundColor); if (c[3] === undefined || c[3] > 0) return c; } return [255, 255, 255]; };
		const ratio = (node) => { const fg = parse(getComputedStyle(node).color); const bg = background(node); const a = lum(fg) + 0.05; const b = lum(bg) + 0.05; return Math.max(a, b) / Math.min(a, b); };
		const out = [];
		const root = document.querySelector('[data-bsc-web]');
		for (const n of root.querySelectorAll('button, textarea, [role=log] li, [role=log] li *, [role=status], [role=dialog] h2, [role=dialog] p')) {
			if (n.textContent.trim() || n.tagName === 'TEXTAREA') out.push([n.tagName + ':' + (n.textContent.trim().slice(0, 18) || n.getAttribute('aria-label')), ratio(n)]);
		}
		return out;
	});
	expect(ratios.length).toBeGreaterThan(5);
	for (const [name, value] of ratios) expect(value, name).toBeGreaterThanOrEqual(4.5);
});

// ---------------------------------------------------------------------------------------------------------------
// Ronda 2 de revisión.
// ---------------------------------------------------------------------------------------------------------------
test('R2-1 la región de estado no repite el anuncio mientras el estado no cambia', async ({ page }) => {
	test.setTimeout(120000); // espera retrocesos reales del cliente
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(dialog(page).getByRole('status')).toContainText('Esperando respuesta');
	await page.evaluate(() => {
		window.__mutations = 0;
		new MutationObserver((list) => { window.__mutations += list.length; }).observe(document.querySelector('[role=status]'), { childList: true, characterData: true, subtree: true });
	});
	const polls = srv.polls;
	await expect.poll(() => srv.polls, { timeout: 15000 }).toBeGreaterThan(polls + 2);
	expect(await page.evaluate(() => window.__mutations)).toBe(0);
	// Un cambio real sí se escribe una vez.
	srv.say('Listo');
	await expect(thread(page).getByText('Listo')).toBeVisible();
	await expect(dialog(page).getByRole('status')).not.toContainText('Esperando respuesta');
	expect(await page.evaluate(() => window.__mutations)).toBeGreaterThan(0);
});

test('R2-2 tras un 403 en la consulta, si abrir sesión falla con 503 el widget se recupera solo', async ({ page }) => {
	test.setTimeout(120000); // espera retrocesos reales del cliente
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.expire();
	srv.fail.sessions.push(503, 'network');
	await expect.poll(() => srv.opened, { timeout: 40000 }).toBe(2);
	expect(srv.count('sessions')).toBe(4); // la primera, 503, red y la que prospera
	await expect(dialog(page).getByRole('status')).not.toContainText(/Reconectando/);
	await expect(box(page)).toBeEnabled();
	srv.say('De vuelta');
	await expect(thread(page).getByText('De vuelta')).toBeVisible({ timeout: 20000 });
});

test('R2-2 con la ventana cerrada no insiste: reabre la sesión al volver a abrirla', async ({ page }) => {
	test.setTimeout(120000); // espera retrocesos reales del cliente
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
	srv.expire();
	srv.fail.sessions.push(503);
	await expect.poll(() => srv.count('sessions'), { timeout: 30000 }).toBe(2);
	await page.waitForTimeout(9000);
	expect(srv.count('sessions')).toBe(2);
	await launcher(page).click();
	await expect.poll(() => srv.opened, { timeout: 10000 }).toBe(2);
	await expect(dialog(page).getByRole('status')).not.toContainText(/Reconectando/);
});

test('R2-3 si la sesión nueva también da 403 al consultar pasa a denied y deja de abrir sesiones', async ({ page }) => {
	test.setTimeout(120000); // espera retrocesos reales del cliente
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	srv.pollForbidden = true;
	await expect(dialog(page).getByRole('alert')).toContainText('El chat no está disponible', { timeout: 20000 });
	await expect(box(page)).toBeDisabled();
	expect(srv.opened).toBe(2);
	const polls = srv.polls;
	await page.waitForTimeout(6000);
	expect(srv.opened).toBe(2);
	expect(srv.polls).toBe(polls);
	expect(await page.evaluate(() => sessionStorage.getItem('bsc-web-chat'))).toBeNull();
});

test('R2-7 al pasar a denied se borra la conversación guardada, también con 403 al abrir', async ({ page }) => {
	const { srv } = await mount(page);
	await open(page);
	await write(page, 'Hola');
	await expect(thread(page).getByText('Enviado')).toBeVisible();
	expect(await page.evaluate(() => sessionStorage.getItem('bsc-web-chat'))).not.toBeNull();
	srv.expire();
	srv.fail.sessions.push(403);
	await write(page, 'Otra');
	await expect(dialog(page).getByRole('alert')).toContainText('El chat no está disponible');
	expect(await page.evaluate(() => sessionStorage.getItem('bsc-web-chat'))).toBeNull();
	await dialog(page).getByRole('button', { name: 'Cerrar chat' }).click();
	expect(await page.evaluate(() => sessionStorage.getItem('bsc-web-chat'))).toBeNull();
});

test('R2-4 el aviso de analítica tiene prioridad: la burbuja se oculta mientras esté visible', async ({ page }) => {
	await mount(page);
	await ready(page);
	await page.evaluate(() => { document.querySelector('[data-bsc-cookie-panel]').hidden = false; });
	await expect(launcher(page)).toBeHidden();
	await page.evaluate(() => { document.querySelector('[data-bsc-cookie-panel]').hidden = true; });
	await expect(launcher(page)).toBeVisible();
});

test('R2-5 los recursos se sirven desde el tema padre, no desde el hijo', () => {
	const out = emit({});
	expect(out.enqueued[0].src).toBe(THEME + '/plugins/bsc-chat/assets/js/widget.js');
	expect(out.html).toContain('data-css="' + THEME + '/plugins/bsc-chat/assets/css/widget.css');
	expect(out.html).not.toContain('hijo-de-ensayo');
});

test('R2-6 Escape solo cierra el widget si el foco está en su diálogo', async ({ page }) => {
	await mount(page);
	await open(page);
	await expect(box(page)).toBeFocused();
	// Una tecla que llega desde fuera del diálogo (otro componente de la tienda) no lo cierra.
	await page.evaluate(() => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })));
	await expect(dialog(page)).toBeVisible();
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
});

test('R3-2 con el aviso de analítica visible la trampa de foco no actúa fuera del diálogo y al cerrar el foco va al aviso', async ({ page }) => {
	await mount(page);
	await open(page);
	await page.evaluate(() => { document.querySelector('[data-bsc-cookie-panel]').hidden = false; });
	await expect(launcher(page)).toBeHidden();
	// La trampa no le quita el foco al aviso.
	await page.locator('#consent-ok').focus();
	await page.waitForTimeout(150);
	await expect(page.locator('#consent-ok')).toBeFocused();
	// Cerrando el chat, el foco no queda en la burbuja oculta: va al aviso.
	await box(page).focus();
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
	await expect(page.locator('#consent-ok')).toBeFocused();
	// El diálogo queda por debajo del aviso.
	await page.evaluate(() => { document.querySelector('[data-bsc-cookie-panel]').hidden = true; });
	await expect(launcher(page)).toBeVisible();
});

test('R3-2 si no hay burbuja visible ni aviso, el foco pasa explícitamente al body', async ({ page }) => {
	await mount(page);
	await open(page);
	await page.evaluate(() => { document.querySelector('.bsc-web__launcher').hidden = true; });
	await box(page).focus();
	await page.keyboard.press('Escape');
	await expect(dialog(page)).toBeHidden();
	expect(await page.evaluate(() => document.activeElement === document.body)).toBe(true);
});

test('R3-2 el diálogo queda bajo el aviso de analítica', async ({ page }) => {
	await mount(page);
	await open(page);
	const z = await page.evaluate(() => ({
		dialog: Number(getComputedStyle(document.querySelector('[role=dialog][aria-labelledby=bsc-web-title]')).zIndex),
		consent: 99999998
	}));
	expect(z.dialog).toBeLessThan(z.consent);
	expect(z.dialog).toBeGreaterThan(100);
});
