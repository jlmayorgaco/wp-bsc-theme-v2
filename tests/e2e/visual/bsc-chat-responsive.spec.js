/**
 * QA01 · Regresión visual de la bandeja real de Chat BSC a 320, 390, 412, 768, 1024, 1366 y 1536 px.
 *
 * Real: `views/inbox.php` renderizada con PHP, los CSS y JS que encola `Assets.php`, Chromium. Simulación: el servidor REST
 * (doble en memoria compartido por las dos pestañas), los datos sintéticos y la sesión. Antes de cada captura se comprueban
 * desbordamiento horizontal, fuga de la nota privada y nombres accesibles: una referencia nunca se actualiza para ocultar
 * un fallo de esas comprobaciones. Las referencias se generan una sola vez con `--update-snapshots=missing` y se revisan a ojo.
 * Solo corre en el proyecto «desktop»: el ancho lo fija cada prueba, y tres proyectos triplicarían las referencias.
 */
const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_QA01_SHOTS || '';
const BASE = 'https://chat.test';
const CAPS = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_sell'];
const STYLES = ['tokens', 'inbox', 'list', 'thread'].map((name) => path.join(plugin, 'assets/css/' + name + '.css'));
const SCRIPTS = ['api', 'store', 'sync', 'inbox', 'thread', 'app'].map((name) => path.join(plugin, 'assets/js/' + name + '.js'));
const NOTE = 'SENTINELA-NOTA-PRIVADA-7731';
const id = (n) => '00000000-0000-4000-8000-0000000000' + String(n).padStart(2, '0');

// ---------------------------------------------------------------- vista real

let pageErrors = [];
const markups = new Map();
function render(caps, user) {
	const key = JSON.stringify([caps, user]);
	if (markups.has(key)) return markups.get(key);
	const stub = `
		define('ABSPATH', __DIR__);
		function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
		function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
		function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
		function admin_url($v = '') { return '/wp-admin/' . $v; }
		function get_current_user_id() { global $argv; return (int) $argv[4]; }
		function wp_json_encode($v) { return json_encode($v); }
		$mode = $argv[2]; $capabilities = json_decode($argv[3], true);
		$rest_url = $argv[5]; $nonce = $argv[6]; $back_url = '/wp-admin/index.php';
		$destinations = array(array('label' => 'Asistente', 'slug' => 'bsc-chat-assistant'), array('label' => 'Seguimiento', 'slug' => 'bsc-chat-followups'));
		require $argv[1] . '/views/inbox.php';
	`;
	const result = spawnSync(php, ['-r', stub, plugin, 'live', JSON.stringify(caps), String(user), BASE + '/wp-json/bsc-chat/v1/', 'nonce-' + user], { encoding: 'utf8' });
	if (result.status !== 0) throw new Error('No se pudo renderizar views/inbox.php (¿BSC_PHP?): ' + (result.stderr || String(result.error)));
	markups.set(key, result.stdout);
	return result.stdout;
}

const styleText = STYLES.map((file) => fs.readFileSync(file, 'utf8')).join('\n');
const scriptTags = SCRIPTS.map((file) => '<script>' + fs.readFileSync(file, 'utf8').replace(/<\/script/gi, '<\\/script') + '</script>').join('\n');

// ---------------------------------------------------------------- servidor doble

function makeServer(options = {}) {
	const s = { calls: [], fails: [], delays: [], deny: 0, caps: options.caps || CAPS, changes: [], keys: new Map(), seq: 100 };
	const thread = (n, extra) => ({ id: id(n), channel: 'whatsapp', state: 'bot', version: 3, display_name: 'Contacto ' + n, last_at: '2026-12-17T14:0' + (n % 10) + ':00Z', unread: 0, verified: false, ...extra });
	const list = [
		thread(1, { state: 'waiting', display_name: 'Contacto Alfa', reason: 'Consulta de producto', preview: 'Necesito ayuda con la bolsa', waiting_since: '2026-12-17T14:00:00Z', unread: 2 }),
		thread(2, { channel: 'instagram', state: 'human', version: 8, display_name: 'Contacto Beta', owner_id: 7, preview: 'Revisaré el estado del pedido.' }),
		thread(3, { display_name: 'Contacto Gamma', preview: 'Gracias por la ayuda.' }),
		thread(4, { state: 'human', owner_id: 8, display_name: 'Contacto Delta', preview: 'Te escribo en un momento.' }),
		thread(5, { state: 'resolved', display_name: 'Contacto Épsilon', preview: 'Todo listo.' })
	];
	for (let n = 6; n < 6 + (options.extra || 0); n++) list.push(thread(n, { display_name: 'Contacto ' + n, preview: 'Mensaje de prueba ' + n }));
	if (options.long) list[0].display_name = 'Contacto' + 'W'.repeat(60);
	if (options.long) list[0].preview = 'x'.repeat(90);
	s.threads = new Map(list.map((item) => [item.id, item]));
	s.messages = new Map();
	for (const item of list) {
		const count = options.history || 3;
		const items = [];
		for (let i = 1; i <= count; i++) {
			items.push({ id: id(50 + i) + String(item.id).slice(-2), thread_id: item.id, sequence: i, author: i % 2 ? 'customer' : 'agent', kind: 'text', body: (i === 1 && options.long ? 'Palabra' + 'z'.repeat(80) + ' ' : '') + 'Mensaje sintético ' + i + ' de ' + item.display_name, delivery: i % 2 ? 'received' : 'read', at: '2026-12-17T14:0' + (i % 10) + ':00Z', actor_name: i % 2 ? undefined : 'Asesora Siete' });
		}
		s.messages.set(item.id, items);
	}
	s.notes = [];
	s.leak = options.leak || false;
	const bump = (t) => { t.version++; s.changes.push({ id: t.id, version: t.version }); };
	s.fail = (pattern, status, times = 1) => s.fails.push({ pattern, status, times });
	s.delay = (pattern, ms) => s.delays.push({ pattern, ms });
	s.count = (pattern, method) => s.calls.filter((c) => pattern.test(c.path) && (!method || c.method === method)).length;
	s.handler = async (route) => {
		const req = route.request();
		const url = new URL(req.url());
		const rest = decodeURIComponent(url.pathname).split('/bsc-chat/v1/')[1];
		const user = Number(String(req.headers()['x-wp-nonce']).replace('nonce-', '')) || 0;
		const body = req.method() === 'POST' ? req.postDataJSON() : undefined;
		const key = req.headers()['idempotency-key'];
		s.calls.push({ path: rest, method: req.method(), body, key, user });
		for (const d of s.delays) if (d.pattern.test(rest)) await new Promise((resolve) => setTimeout(resolve, d.ms));
		if (s.deny) return route.fulfill({ status: s.deny, json: { code: 'rest_forbidden' } });
		const fail = s.fails.find((f) => f.times !== 0 && f.pattern.test(rest));
		if (fail) {
			if (fail.times > 0) fail.times--;
			if (fail.status === 'abort') return route.abort('failed');
			if (fail.status !== 'abort-after') return route.fulfill({ status: fail.status, json: { code: 'fixture_error' } });
		}
		const abortAfter = fail && fail.status === 'abort-after';
		const done = (json, status = 200) => abortAfter ? route.abort('failed') : route.fulfill({ status, json });
		if (key && s.keys.has(key)) return done(s.keys.get(key));
		const reply = (json) => { if (key) s.keys.set(key, json); return done(json); };
		const conflict = () => route.fulfill({ status: 409, json: { code: 'version_conflict', message: 'El chat cambió de responsable.', data: { status: 409 } } });
		let m;
		if (rest === 'changes') {
			const cursor = url.searchParams.get('cursor');
			if (!cursor) return route.fulfill({ json: { items: [], next_cursor: 'c' + s.changes.length } });
			const from = Number(cursor.slice(1));
			return route.fulfill({ json: { items: s.changes.slice(from).map((c, i) => ({ cursor: 'c' + (from + i + 1), thread_id: c.id, entity: 'thread', version: c.version })), next_cursor: 'c' + s.changes.length } });
		}
		if (rest === 'threads') return route.fulfill({ json: { items: Array.from(s.threads.values()).map((t) => s.leak && t.id === id(2) ? { ...t, preview: NOTE, preview_type: 'note' } : t), next_cursor: null } });
		if ((m = rest.match(/^threads\/([^/]+)$/))) return s.threads.has(m[1]) ? route.fulfill({ json: s.threads.get(m[1]) }) : route.fulfill({ status: 404, json: {} });
		if ((m = rest.match(/^threads\/([^/]+)\/messages$/)) && req.method() === 'GET') {
			const items = [...(s.messages.get(m[1]) || [])];
			if (s.leak) items.push({ id: id(90), thread_id: m[1], sequence: items.length + 1, author: 'agent', kind: 'note', body: NOTE, delivery: 'internal', at: '2026-12-17T14:09:00Z' });
			return route.fulfill({ json: { items, next_cursor: null } });
		}
		if ((m = rest.match(/^threads\/([^/]+)\/cart$/))) return route.fulfill({ json: { id: id(70), thread_id: m[1], version: 4, status: 'quoted', lines: [{ product: { product_id: 101, label: 'Producto de prueba', variant: '50 ml', sku: 'SKU-PRUEBA', unit_cents: 3500000 }, quantity: 2, total_cents: 7000000 }], subtotal_cents: 7000000, currency: 'COP' } });
		if ((m = rest.match(/^threads\/([^/]+)\/(take|messages|notes|read)$/)) && req.method() === 'POST') {
			const t = s.threads.get(m[1]);
			if (!t) return route.fulfill({ status: 404, json: {} });
			if (m[2] === 'read') return reply({});
			if (body.version !== t.version) return conflict();
			if (m[2] === 'take') {
				if (t.state !== 'waiting' && t.state !== 'bot') return conflict();
				Object.assign(t, { state: 'human', owner_id: user });
				bump(t);
				return reply({ ...t });
			}
			if (t.owner_id !== user) return conflict();
			if (m[2] === 'notes') {
				s.notes.push({ thread_id: t.id, body: body.text, user });
				bump(t);
				return reply({ id: id(80 + s.notes.length), thread_id: t.id, kind: 'note', author: 'agent', body: body.text, delivery: 'internal', at: '2026-12-17T14:10:00Z' });
			}
			const list2 = s.messages.get(t.id);
			const message = { id: id(60 + (++s.seq % 30)), thread_id: t.id, sequence: list2.length + 1, author: 'agent', kind: 'text', body: body.text, delivery: 'accepted', at: '2026-12-17T14:11:00Z', actor_name: 'Asesora Siete' };
			list2.push(message);
			t.preview = body.text;
			bump(t);
			return reply(message);
		}
		return route.fulfill({ status: 404, json: {} });
	};
	return s;
}

async function install(context, s) {
	await context.route(BASE + '/**', (route) => {
		const url = new URL(route.request().url());
		if (url.pathname.startsWith('/wp-json/')) return s.handler(route);
		const user = Number(url.searchParams.get('as')) || 7;
		const html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Chat BSC</title><style>body{margin:0}' + styleText + '</style></head><body class="bsc-chat-screen">' + render(s.caps, user) + scriptTags + '</body></html>';
		return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
	});
}

async function open(context, s, { user = 7, width = 1440, height = 900, wait = true } = {}) {
	if (!s.installed) { await install(context, s); s.installed = true; }
	const page = await context.newPage();
	page.on('pageerror', (error) => pageErrors.push(error.message));
	await page.setViewportSize({ width, height });
	await page.clock.setFixedTime(new Date('2026-12-18T15:00:00-05:00'));
	await page.goto(BASE + '/wp-admin/admin.php?page=bsc-chat-inbox&as=' + user);
	if (wait) await expect(page.locator('[data-rows] [data-id]').first()).toBeVisible();
	return page;
}

// Desbordamiento: documento, paneles con scroll horizontal y cualquier elemento visible fuera del viewport (aunque un ancestro lo recorte).
const overflow = (page) => page.evaluate(() => {
	const width = window.innerWidth;
	const out = [];
	if (document.documentElement.scrollWidth > width) out.push('documento ' + document.documentElement.scrollWidth + ' > ' + width);
	for (const selector of ['[data-rows]', '[data-history]', '[data-composer]', '[data-detail]', '[data-thread-head]', '.bsc-chat__header']) {
		const node = document.querySelector(selector);
		if (node && node.clientWidth && node.scrollWidth > node.clientWidth + 1) out.push(selector + ' scroll horizontal ' + node.scrollWidth + ' > ' + node.clientWidth);
	}
	for (const node of document.querySelectorAll('.bsc-chat *')) {
		const style = getComputedStyle(node);
		const rect = node.getBoundingClientRect();
		if (style.display === 'none' || style.visibility === 'hidden' || (!rect.width && !rect.height)) continue;
		if (rect.right <= width + 1 && rect.left >= -1) continue;
		// Sin excepción por recorte: lo que el contenedor corta con overflow:hidden también es contenido inaccesible.
		if (node.closest('.bsc-chat__sr')) continue;
		out.push((node.className || node.tagName) + ' ' + Math.round(rect.left) + '–' + Math.round(rect.right));
	}
	return out;
});

// Fuga: ningún rastro del texto privado en lo que ve la clienta (historial), en la lista ni en nombres accesibles.
const leaks = (page, text) => page.evaluate((needle) => {
	const found = [];
	const inside = (node, selector) => node.closest(selector);
	for (const node of document.querySelectorAll('[data-history], [data-rows], [data-thread-head], [data-detail], [data-status]')) {
		if ((node.textContent || '').includes(needle)) found.push('texto en ' + (node.dataset.history !== undefined ? 'historial' : node.dataset.rows !== undefined ? 'lista' : 'panel'));
	}
	for (const node of document.querySelectorAll('[aria-label], [title], [alt]')) {
		const values = [node.getAttribute('aria-label'), node.getAttribute('title'), node.getAttribute('alt')].join('|');
		if (values.includes(needle)) found.push('nombre accesible en ' + node.tagName);
	}
	for (const node of document.querySelectorAll('textarea')) {
		// Solo la nota privada puede contener el texto, y únicamente en el campo de nota (otro fondo).
		if (node.value.includes(needle) && !inside(node, '.bsc-chat__form--note')) found.push('campo de respuesta con la nota');
	}
	return found;
}, text);

const unnamed = (page) => page.evaluate(() => {
	const text = (node) => (node.textContent || '').replace(/\s+/g, ' ').trim();
	const bad = [];
	for (const node of document.querySelectorAll('.bsc-chat button, .bsc-chat a[href], .bsc-chat input, .bsc-chat select, .bsc-chat textarea, .bsc-chat [role=button]')) {
		const style = getComputedStyle(node);
		const rect = node.getBoundingClientRect();
		if (style.display === 'none' || style.visibility === 'hidden' || !rect.width) continue;
		const labelled = node.getAttribute('aria-labelledby') ? node.getAttribute('aria-labelledby').split(/\s+/).map((ref) => text(document.getElementById(ref) || document.body)).join(' ') : '';
		const fromLabel = node.labels && node.labels.length ? Array.from(node.labels).map(text).join(' ') : '';
		const name = (node.getAttribute('aria-label') || labelled || fromLabel || (node.matches('input,select,textarea') ? '' : text(node)) || node.getAttribute('title') || '').trim();
		if (!name) bad.push(node.tagName + '.' + node.className);
	}
	return bad;
});


const row = (page, name) => page.locator('[data-rows] [data-id]', { hasText: name });
const status = (page) => page.locator('[data-status]');
const area = (page, label) => page.getByRole('textbox', { name: label });
const WIDTHS = [320, 390, 412, 768, 1024, 1366, 1536];
const PRIVATE = 'Nota interna sintética: confirmar existencias con bodega';
const height = (width) => (width >= 768 ? 900 : 844);

// Fallos reales conocidos: se ejecutan siempre como «expected to fail»; en rojo en cuanto se corrijan. BSC_QA01_PROBE=1 las ejecuta normales.
const probe = process.env.BSC_QA01_PROBE === '1';
const known = (title, reason, body) => test(title, async ({ context }) => {
	test.fail(!probe, reason);
	await body({ context });
});

test.beforeEach(({}, info) => {
	pageErrors = [];
	test.skip(info.project.name !== 'desktop', 'Las referencias visuales se generan solo en «desktop»; cada prueba fija su ancho.');
});
test.afterEach(() => { expect(pageErrors).toEqual([]); });

async function openThread(page, name) {
	await row(page, name).click();
	await expect(page.locator('[data-thread-head] h2')).toHaveText(name);
	await expect(page.locator('[data-history]')).not.toContainText('Cargando historial');
}
// Comprobaciones previas a toda captura: si fallan, la referencia no se toca.
async function guard(page) {
	expect(await overflow(page), 'desbordamiento horizontal').toEqual([]);
	expect(await leaks(page, PRIVATE), 'fuga de la nota privada').toEqual([]);
	expect(await unnamed(page), 'controles sin nombre accesible').toEqual([]);
}
async function snap(page, name) {
	await guard(page);
	await expect(page).toHaveScreenshot(name + '.png', { animations: 'disabled', caret: 'hide', maxDiffPixelRatio: 0.002 });
}
async function shotToDisk(page, info, name) {
	if (!shots) return;
	fs.mkdirSync(shots, { recursive: true });
	fs.writeFileSync(path.join(shots, name + '.png'), await page.screenshot());
}

for (const width of WIDTHS) {
	test(`lista de conversaciones a ${width} px`, async ({ context }, info) => {
		const s = makeServer();
		const page = await open(context, s, { width, height: height(width) });
		await expect(row(page, 'Contacto Alfa')).toBeVisible();
		await snap(page, 'lista-' + width);
		if (width === 390 || width === 1366) await shotToDisk(page, info, 'QA01-lista-' + width);
	});

	test(`chat tomado con nota privada y borrador a ${width} px`, async ({ context }, info) => {
		const s = makeServer();
		const page = await open(context, s, { width, height: height(width) });
		await openThread(page, 'Contacto Alfa');
		await page.getByRole('button', { name: 'Tomar chat' }).click();
		await expect(status(page)).toHaveText('Chat tomado.');
		await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
		await area(page, 'Nota privada').fill(PRIVATE);
		await snap(page, 'chat-nota-' + width);
		if (width === 390 || width === 1366) await shotToDisk(page, info, 'QA01-chat-nota-' + width);
	});

	if (width <= 1120) {
		test(`bolsa de compra a ${width} px`, async ({ context }) => {
			const s = makeServer();
			const page = await open(context, s, { width, height: height(width) });
			await openThread(page, 'Contacto Alfa');
			await page.getByRole('button', { name: 'Bolsa' }).click();
			await expect(page.getByRole('heading', { name: 'Carrito' })).toBeVisible();
			await expect(page.getByText('Producto de prueba')).toBeVisible();
			await snap(page, 'bolsa-' + width);
		});
	}
}

for (const width of [390, 1366]) {
	test(`estado de carga a ${width} px`, async ({ context }) => {
		const s = makeServer();
		s.delay(/^changes$/, 8000);
		const page = await open(context, s, { width, height: height(width), wait: false });
		await expect(page.locator('[data-rows]')).toContainText('Cargando conversaciones…');
		await snap(page, 'estado-carga-' + width);
	});

	test(`estado vacío a ${width} px`, async ({ context }) => {
		const s = makeServer();
		s.threads.clear();
		const page = await open(context, s, { width, height: height(width), wait: false });
		await expect(page.locator('[data-rows]')).toContainText('No hay conversaciones pendientes.');
		await snap(page, 'estado-vacio-' + width);
	});

	test(`error recuperable a ${width} px`, async ({ context }) => {
		const s = makeServer();
		s.fail(/^changes$/, 503);
		const page = await open(context, s, { width, height: height(width), wait: false });
		await expect(page.getByRole('button', { name: 'Reintentar' })).toBeVisible();
		await snap(page, 'estado-error-' + width);
	});

	test(`permiso retirado a ${width} px`, async ({ context }) => {
		const s = makeServer();
		s.deny = 403;
		const page = await open(context, s, { width, height: height(width), wait: false });
		await expect(page.locator('.bsc-chat__workspace')).toContainText('Tu sesión o permiso ya no está disponible');
		await snap(page, 'estado-permiso-retirado-' + width);
	});

	known(`sesión caducada con borrador a ${width} px: invitación a reingresar y borrador conservado`,
		'Fallo F1 (ver QA01.md): app.js trata el 401 como permiso retirado, descarta el borrador y no ofrece reingreso; la referencia visual se creará cuando se corrija. Hoy esta pantalla es idéntica a la de permiso retirado y por eso no se guarda como referencia.',
		async ({ context }) => {
			const s = makeServer();
			const page = await open(context, s, { width, height: height(width) });
			await openThread(page, 'Contacto Alfa');
			await page.getByRole('button', { name: 'Tomar chat' }).click();
			await expect(status(page)).toHaveText('Chat tomado.');
			await area(page, 'Respuesta al cliente').fill('Respuesta pendiente de enviar');
			s.deny = 401;
			await page.getByRole('button', { name: 'Enviar', exact: true }).click();
			await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
			await expect(area(page, 'Respuesta al cliente')).toHaveValue('Respuesta pendiente de enviar');
			await snap(page, 'estado-sesion-caducada-' + width);
		});

	test(`segunda pestaña ve el conflicto de la toma a ${width} px`, async ({ context }, info) => {
		const s = makeServer();
		const a = await open(context, s, { user: 7, width, height: height(width) });
		const b = await open(context, s, { user: 8, width, height: height(width) });
		await openThread(a, 'Contacto Alfa');
		await openThread(b, 'Contacto Alfa');
		await a.getByRole('button', { name: 'Tomar chat' }).click();
		await expect(status(a)).toHaveText('Chat tomado.');
		await b.getByRole('button', { name: 'Tomar chat' }).click();
		await expect(b.locator('[data-composer]')).toContainText('Solo la persona asignada puede responder.');
		await snap(b, 'dos-pestanas-conflicto-' + width);
		if (width === 390 || width === 1366) await shotToDisk(b, info, 'QA01-dos-pestanas-' + width);
	});
}
