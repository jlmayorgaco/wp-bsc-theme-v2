/**
 * QA01 · Bandeja real de Chat BSC.
 *
 * Qué es real: la estructura `views/inbox.php` (renderizada con PHP), los CSS y JS que encola `Assets.php` para la
 * bandeja (`tokens`, `inbox`, `list`, `thread`, `api`, `store`, `sync`, `inbox`, `thread`, `app`), Chromium y el
 * árbol de accesibilidad. Qué es simulación: el servidor REST (un doble en memoria con versiones, claves de
 * idempotencia y fallos programables), los datos (sintéticos) y la sesión (nonce falso por pestaña).
 * Dos pestañas = dos páginas del mismo contexto que comparten ese servidor.
 *
 * Con BSC_QA01_SHOTS=<carpeta> las capturas también se guardan en disco (evidencia sin datos reales).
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
const STYLES = ['tokens', 'inbox', 'list', 'thread', 'responsive'].map((name) => path.join(plugin, 'assets/css/' + name + '.css'));
const SCRIPTS = ['api', 'store', 'sync', 'inbox', 'thread', 'navigation', 'app'].map((name) => path.join(plugin, 'assets/js/' + name + '.js'));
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
	s.fail = (pattern, status, times = 1, method) => s.fails.push({ pattern, status, times, method });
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
		const fail = s.fails.find((f) => f.times !== 0 && f.pattern.test(rest) && (!f.method || f.method === req.method()));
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

const row = (page, name) => page.locator('[data-rows] [data-id]', { hasText: name });
const status = (page) => page.locator('[data-status]');
const area = (page, label) => page.getByRole('textbox', { name: label });
async function openThread(page, name) {
	await row(page, name).click();
	await expect(page.locator('[data-thread-head] h2')).toHaveText(name);
	await expect(page.locator('[data-history]')).not.toContainText('Cargando historial');
}
async function take(page, name) {
	await openThread(page, name);
	await page.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(status(page)).toHaveText('Chat tomado.');
}
async function shot(page, info, name) {
	const body = await page.screenshot();
	await info.attach(name, { body, contentType: 'image/png' });
	if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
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

test.beforeEach(({}, info) => {
	pageErrors = [];
	test.skip(info.project.name !== 'desktop', 'Cada prueba fija su viewport: correr en mobile y tablet triplicaría sin cobertura nueva.');
});
test.afterEach(() => {
	// Una excepción de JavaScript en la bandeja siempre es un fallo, también en las pruebas de error.
	expect(pageErrors).toEqual([]);
});

// ---------------------------------------------------------------- estados

test('carga: estado anunciado, luego grupos con su orden', async ({ context }) => {
	const s = makeServer();
	s.delay(/^changes$/, 700);
	const page = await open(context, s, { wait: false });
	const loading = page.locator('[data-rows] .bsc-chat__empty');
	await expect(loading).toHaveText('Cargando conversaciones…');
	await expect(loading).toHaveAttribute('role', 'status');
	await expect(row(page, 'Contacto Alfa')).toBeVisible();
	const groups = await page.locator('.bsc-chat__group-title button span:first-child').allTextContents();
	expect(groups).toEqual(['Por revisar', 'Mis chats', 'Equipo', 'Con el bot', 'Resueltas']);
	await expect(page.locator('[data-rows] [data-id="' + id(5) + '"]')).toHaveCount(0); // «Resueltas» arranca plegada
	await expect(row(page, 'Contacto Alfa')).toHaveAccessibleName(/Contacto Alfa, WhatsApp, Por revisar, 09:01, Sin leer/);
});

test('vacío: sin conversaciones se dice qué pasa y no hay controles muertos', async ({ context }) => {
	const s = makeServer();
	s.threads.clear();
	const page = await open(context, s, { wait: false });
	await expect(page.locator('[data-rows]')).toContainText('No hay conversaciones pendientes.');
	await expect(page.locator('[data-rows] [data-id]')).toHaveCount(0);
	await expect(page.locator('[data-thread-head] h2')).toHaveText('Selecciona una conversación');
	await page.locator('[data-search]').fill('zzz');
	await expect(page.locator('[data-rows]')).toContainText('No hay coincidencias.');
	await page.getByRole('button', { name: 'Limpiar filtros' }).click();
	await expect(page.locator('[data-search]')).toBeFocused();
	await expect(page.locator('[data-search]')).toHaveValue('');
});

test('error recuperable de la lista: mensaje, Reintentar y recuperación sin recargar', async ({ context }, info) => {
	const s = makeServer();
	s.fail(/^changes$/, 503);
	const page = await open(context, s, { wait: false });
	await expect(page.locator('[data-rows]')).toContainText('No se pudieron cargar las conversaciones.');
	await shot(page, info, 'QA01-error-lista-escritorio');
	await page.getByRole('button', { name: 'Reintentar' }).click();
	await expect(row(page, 'Contacto Alfa')).toBeVisible();
	await expect(page.getByRole('button', { name: 'Reintentar' })).toHaveCount(0);
});

test('error recuperable del historial: Reintentar vuelve a pedirlo y la lista sigue usable', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	s.fail(/\/messages$/, 500);
	await row(page, 'Contacto Alfa').click();
	await expect(page.locator('[data-history]')).toContainText('No se pudo cargar el historial.');
	await expect(row(page, 'Contacto Gamma')).toBeVisible();
	await page.locator('[data-history]').getByRole('button', { name: 'Reintentar' }).click();
	await expect(page.locator('[data-history]')).toContainText('Mensaje sintético 1 de Contacto Alfa');
});

test('éxito: tomar y responder anuncian el resultado, mueven el foco y limpian el borrador', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await expect(area(page, 'Respuesta al cliente')).toBeFocused();
	await expect(page.locator('[data-rows] [data-group="mine"]')).toBeVisible();
	await area(page, 'Respuesta al cliente').fill('Hola, claro que sí');
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(status(page)).toHaveText('Respuesta registrada.');
	await expect(page.locator('[data-history]')).toContainText('Hola, claro que sí');
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('');
	expect(s.count(/\/messages$/, 'POST')).toBe(1);
});

test('permiso retirado al cargar: sin datos, sin controles y con salida a WordPress', async ({ context }, info) => {
	const s = makeServer();
	s.deny = 403;
	const page = await open(context, s, { wait: false });
	await expect(page.locator('.bsc-chat__workspace')).toContainText('Tu sesión o permiso ya no está disponible');
	await expect(status(page)).toHaveText('Permiso retirado.');
	await expect(page.locator('[data-rows] [data-id], textarea')).toHaveCount(0);
	await expect(page.locator('.bsc-chat')).not.toHaveAttribute('data-nonce', /./);
	await expect(page.getByRole('link', { name: /WordPress/ }).first()).toBeVisible();
	await shot(page, info, 'QA01-permiso-retirado-escritorio');
	const before = s.calls.length;
	await page.waitForTimeout(500);
	expect(s.calls.length).toBe(before);
});

test('permiso retirado a mitad de una respuesta: se descarta el texto y se detiene la sincronización', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill(NOTE);
	s.deny = 403;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(page.locator('.bsc-chat__workspace')).toContainText('Tu sesión o permiso ya no está disponible');
	await expect(page.locator('textarea')).toHaveCount(0);
	expect(await page.locator('.bsc-chat').innerText()).not.toContain(NOTE);
	const before = s.calls.length;
	await page.waitForTimeout(500);
	expect(s.calls.length).toBe(before);
});

test('sesión caducada (401): invitación a iniciar sesión de nuevo y borradores conservados; no se confunde con permiso retirado', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador que debe sobrevivir');
	s.deny = 401;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	// El 401 llega antes de guardar: el texto solo puede seguir en pantalla si la bandeja lo conserva.
	expect(s.messages.get(id(1))).toHaveLength(3);
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
	await expect(page.locator('.bsc-chat__session')).toContainText('Tu sesión caducó');
	await expect(page.locator('.bsc-chat__workspace')).not.toContainText('Tu sesión o permiso ya no está disponible');
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador que debe sobrevivir');
	await expect(page.getByRole('button', { name: 'Enviar', exact: true })).toBeDisabled();
	await expect(status(page)).toHaveText('Sesión caducada.');
	// Con la sesión caducada no se envía nada más: ni la bandeja ni el sondeo llaman al servidor.
	const before = s.calls.length;
	await page.waitForTimeout(400);
	expect(s.calls.length).toBe(before);
});

test('sesión caducada: al volver con sesión nueva el borrador sigue y se envía una sola vez; con otra persona no se reanuda', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador tras reingresar');
	s.deny = 401;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	// La comprobación de sesión es un fetch de la propia pantalla: sin sesión devuelve el formulario de acceso; luego, la página de otra persona.
	let who = 'nadie';
	await context.route('**/wp-admin/admin.php**', (route) => {
		if (route.request().resourceType() !== 'fetch') return route.fallback();
		if (who === 'nadie') return route.fulfill({ contentType: 'text/html', body: '<html><body><form id="loginform"></form></body></html>' });
		return route.fallback({ url: BASE + '/wp-admin/admin.php?page=bsc-chat-inbox&as=' + who });
	});
	const popup = context.waitForEvent('page');
	await page.getByRole('button', { name: 'Iniciar sesión de nuevo' }).click();
	expect((await popup).url()).toContain('/wp-login.php');
	// Aún sin sesión: la pantalla sigue pidiendo reingreso y no pierde nada.
	await page.getByRole('button', { name: 'Ya inicié sesión' }).click();
	await expect(status(page)).toHaveText('Todavía no hay una sesión activa.');
	await expect(page.locator('.bsc-chat__session')).toBeVisible();
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador tras reingresar');
	// Si quien entró es otra persona, no se reanuda con sus borradores.
	who = '8';
	await page.getByRole('button', { name: 'Ya inicié sesión' }).click();
	await expect(status(page)).toHaveText('Esa sesión es de otra persona. Recarga la página para continuar con ella.');
	await expect(page.locator('.bsc-chat__session')).toBeVisible();
	// La sesión vuelve: se obtiene un nonce nuevo y el borrador sigue ahí.
	who = '7';
	s.deny = 0;
	await page.getByRole('button', { name: 'Ya inicié sesión' }).click();
	await expect(page.locator('.bsc-chat__session')).toHaveCount(0);
	await expect(status(page)).toHaveText('Sesión restablecida.');
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador tras reingresar');
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(status(page)).toHaveText('Respuesta registrada.');
	expect(s.messages.get(id(1)).filter((m) => m.body === 'Borrador tras reingresar')).toHaveLength(1);
});

const posts = (s, re) => s.calls.filter((c) => re.test(c.path) && c.method === 'POST');
// Reingreso con el flujo de la pantalla: abre el acceso en otra pestaña y comprueba la sesión.
async function relogin(page) {
	const popup = page.context().waitForEvent('page');
	await page.getByRole('button', { name: 'Iniciar sesión de nuevo' }).click();
	await (await popup).close();
	await page.getByRole('button', { name: 'Ya inicié sesión' }).click();
	await expect(status(page)).toHaveText('Sesión restablecida.');
}

for (const kind of ['respuesta', 'nota']) {
	test(`respuesta perdida, 401 y reconexión: la ${kind} se guarda una sola vez con la misma clave`, async ({ context }) => {
		const s = makeServer();
		const page = await open(context, s);
		const note = kind === 'nota';
		const endpoint = note ? /\/notes$/ : /\/messages$/;
		const text = 'Texto único de reintento ' + kind;
		if (note) {
			await openThread(page, 'Contacto Beta');
			await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
		} else await take(page, 'Contacto Alfa');
		const label = note ? 'Nota privada' : 'Respuesta al cliente';
		const submit = note ? 'Guardar nota privada' : 'Enviar';
		await area(page, label).fill(text);
		s.fail(endpoint, 'abort-after', 1, 'POST');
		await page.getByRole('button', { name: submit, exact: true }).click();
		await expect(status(page)).toHaveText('Operación sin confirmar.');
		s.deny = 401;
		await page.getByRole('button', { name: submit, exact: true }).click();
		await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
		s.deny = 0;
		await relogin(page);
		await expect(area(page, label)).toHaveValue(text);
		await page.getByRole('button', { name: submit, exact: true }).click();
		await expect(status(page)).toHaveText(note ? 'Nota guardada.' : 'Respuesta registrada.');
		expect(new Set(posts(s, endpoint).map((c) => c.key)).size).toBe(1);
		if (note) expect(s.notes.filter((n) => n.body === text)).toHaveLength(1);
		else expect(s.messages.get(id(1)).filter((m) => m.body === text)).toHaveLength(1);
	});
}

test('reconexión con el hilo abierto fuera de la primera página de la lista: conserva el hilo y el borrador', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador fuera de la primera página');
	s.deny = 401;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
	s.deny = 0;
	const original = s.handler;
	s.handler = async (route) => {
		const url = new URL(route.request().url());
		if (url.pathname.endsWith('/bsc-chat/v1/threads') && !url.searchParams.get('cursor')) {
			return route.fulfill({ json: { items: Array.from(s.threads.values()).filter((t) => t.id !== id(1)), next_cursor: 'p2' } });
		}
		return original(route);
	};
	await relogin(page);
	await expect(row(page, 'Contacto Beta')).toBeVisible();
	await page.waitForTimeout(600);
	await expect(status(page)).not.toHaveText('Esta conversación ya no está disponible.');
	await expect(page.locator('[data-thread-head] h2')).toHaveText('Contacto Alfa');
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador fuera de la primera página');
});

test('401 al abrir un hilo: no se abre otro mientras la sesión esté caducada y al reconectar se carga el historial', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	s.deny = 401;
	await row(page, 'Contacto Beta').click();
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
	// Sin sesión no hay compositor habilitado ni se abre otro hilo.
	await expect(page.locator('[data-composer] textarea')).toHaveCount(0);
	const before = s.calls.length;
	await row(page, 'Contacto Gamma').click();
	await page.waitForTimeout(300);
	expect(s.calls.length).toBe(before);
	await expect(page.locator('[data-thread-head] h2')).toHaveText('Contacto Beta');
	s.deny = 0;
	await relogin(page);
	await expect(page.locator('[data-history]')).toContainText('Mensaje sintético 1 de Contacto Beta');
	await expect(page.locator('[data-history]')).not.toContainText('Cargando historial');
	await expect(area(page, 'Respuesta al cliente')).toBeVisible();
});

test('móvil: 401 en la bolsa, atrás y atrás: el borrador sigue al volver al mismo hilo y tras reconectar', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s, { width: 390, height: 844 });
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador en móvil');
	await page.getByRole('button', { name: 'Bolsa' }).click();
	s.deny = 401;
	await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
	await page.goBack();
	await page.goBack();
	await expect(page.locator('.bsc-chat__workspace')).toHaveAttribute('data-view', 'list');
	await row(page, 'Contacto Alfa').click();
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador en móvil');
	s.deny = 0;
	await relogin(page);
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador en móvil');
});

test('reconexión refresca las capacidades: si se retira responder, ya no hay compositor', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador con permisos recortados');
	s.deny = 401;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
	s.deny = 0;
	s.caps = CAPS.filter((cap) => cap !== 'bsc_chat_reply');
	await relogin(page);
	await expect(page.locator('[data-composer] textarea')).toHaveCount(0);
	await expect(page.getByRole('button', { name: 'Enviar', exact: true })).toHaveCount(0);
});

test('permiso retirado (403) sigue siendo distinto: se descartan los borradores y no hay invitación a reingresar', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	await area(page, 'Respuesta al cliente').fill('Borrador que se descarta');
	s.deny = 403;
	await page.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(page.locator('.bsc-chat__workspace')).toContainText('Tu sesión o permiso ya no está disponible');
	await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toHaveCount(0);
	await expect(page.locator('textarea')).toHaveCount(0);
});

// ---------------------------------------------------------------- dos pestañas

test('dos pestañas toman el mismo chat: gana una, la otra ve el cambio y no puede responder', async ({ context }, info) => {
	const s = makeServer();
	const a = await open(context, s, { user: 7 });
	const b = await open(context, s, { user: 8 });
	await openThread(a, 'Contacto Alfa');
	await openThread(b, 'Contacto Alfa');
	await a.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(status(a)).toHaveText('Chat tomado.');
	await b.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(status(b)).toHaveText('El chat cambió de responsable. Se conserva el borrador.');
	await expect(b.locator('[data-composer]')).toContainText('Solo la persona asignada puede responder.');
	await expect(b.locator('textarea')).toHaveCount(0);
	await expect(b.getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
	const takes = s.calls.filter((c) => /\/take$/.test(c.path));
	expect(takes.map((c) => c.user)).toEqual([7, 8]);
	expect(s.threads.get(id(1)).owner_id).toBe(7);
	expect(s.count(/\/(messages|notes)$/, 'POST')).toBe(0);
	await shot(b, info, 'QA01-dos-pestanas-conflicto-escritorio');
});

test('la misma persona en dos pestañas: la segunda se reconcilia y sigue pudiendo responder', async ({ context }) => {
	const s = makeServer();
	const a = await open(context, s, { user: 7 });
	const b = await open(context, s, { user: 7 });
	await openThread(a, 'Contacto Alfa');
	await openThread(b, 'Contacto Alfa');
	await a.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(status(a)).toHaveText('Chat tomado.');
	await b.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(area(b, 'Respuesta al cliente')).toBeVisible();
	expect(s.threads.get(id(1)).owner_id).toBe(7);
});

test('otra pestaña toma mientras esta tiene texto escrito: el envío tardío se rechaza y no se publica', async ({ context }) => {
	const s = makeServer();
	const a = await open(context, s, { user: 7 });
	await take(a, 'Contacto Alfa');
	await area(a, 'Respuesta al cliente').fill('Respuesta de la primera pestaña');
	// Una tercera persona reasigna mientras tanto (el servidor cambia dueño y versión).
	Object.assign(s.threads.get(id(1)), { owner_id: 8, version: s.threads.get(id(1)).version + 1 });
	await a.getByRole('button', { name: 'Enviar', exact: true }).click();
	await expect(status(a)).toHaveText('El chat cambió de responsable. Se conserva el borrador.');
	await expect(a.locator('[data-composer]')).toContainText('Solo la persona asignada puede responder.');
	expect(s.messages.get(id(1)).some((m) => m.body === 'Respuesta de la primera pestaña')).toBe(false);
});

// ---------------------------------------------------------------- nota privada

test('nota privada: el borrador se conserva por hilo y por modo, y no se mezcla con la respuesta', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await expect(page.locator('.bsc-chat__form--note')).toBeVisible();
	await area(page, 'Nota privada').fill(NOTE);
	await page.getByRole('button', { name: 'Respuesta', exact: true }).click();
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('');
	await area(page, 'Respuesta al cliente').fill('Borrador de respuesta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await expect(area(page, 'Nota privada')).toHaveValue(NOTE);
	// Cambiar de hilo y volver no pierde ninguno de los dos borradores.
	await openThread(page, 'Contacto Gamma');
	await openThread(page, 'Contacto Beta');
	await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador de respuesta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await expect(area(page, 'Nota privada')).toHaveValue(NOTE);
	expect(await leaks(page, NOTE)).toEqual([]);
	expect(s.calls.filter((c) => c.method === 'POST' && !/\/read$/.test(c.path))).toHaveLength(0);
});

test('nota privada: un fallo conserva el borrador, el reintento la guarda una vez y nunca va por el canal de la clienta', async ({ context }, info) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await area(page, 'Nota privada').fill(NOTE);
	s.fail(/\/notes$/, 500);
	await page.getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(page.locator('[data-composer]')).toContainText('No se confirmó la operación.');
	await expect(area(page, 'Nota privada')).toHaveValue(NOTE);
	await shot(page, info, 'QA01-nota-borrador-escritorio');
	await page.getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(status(page)).toHaveText('Nota guardada.');
	await expect(area(page, 'Nota privada')).toHaveValue('');
	expect(s.notes).toHaveLength(1);
	expect(s.count(/\/messages$/, 'POST')).toBe(0);
	expect(await leaks(page, NOTE)).toEqual([]);
});

test('nota privada: un conflicto de versión conserva el borrador tras releer el hilo', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await area(page, 'Nota privada').fill(NOTE);
	s.threads.get(id(2)).version += 1; // otra persona tocó el hilo: la versión enviada ya no coincide
	await page.getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(status(page)).toHaveText('El chat cambió de responsable. Se conserva el borrador.');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await expect(area(page, 'Nota privada')).toHaveValue(NOTE);
	await page.getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(status(page)).toHaveText('Nota guardada.');
	expect(s.notes).toHaveLength(1);
});

test('nota privada: doble clic guarda una sola nota', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	s.delay(/\/notes$/, 250);
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await area(page, 'Nota privada').fill(NOTE);
	await page.getByRole('button', { name: 'Guardar nota privada' }).dblclick();
	await expect(status(page)).toHaveText('Nota guardada.');
	expect(s.notes).toHaveLength(1);
});

test('fuga: una nota que el servidor deja en el historial o en la vista previa no aparece al lado de la clienta', async ({ context }) => {
	const s = makeServer({ leak: true });
	const page = await open(context, s);
	await expect(row(page, 'Contacto Beta')).toBeVisible();
	await openThread(page, 'Contacto Beta');
	await expect(page.locator('[data-history]')).toContainText('Mensaje sintético 1 de Contacto Beta');
	expect(await leaks(page, NOTE)).toEqual([]);
	expect(await page.locator('.bsc-chat').innerText()).not.toContain(NOTE);
});

test('fuga: la nota guardada no queda en la lista, el historial ni el anuncio', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await area(page, 'Nota privada').fill(NOTE);
	await page.getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(status(page)).toHaveText('Nota guardada.');
	expect(await leaks(page, NOTE)).toEqual([]);
	expect(await page.locator('.bsc-chat').innerText()).not.toContain(NOTE);
	expect(s.messages.get(id(2)).some((m) => m.body === NOTE)).toBe(false);
});

test('los detectores no son vacuos: un defecto inyectado dispara fuga, desbordamiento y nombre ausente', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s, { width: 390, height: 844 });
	await openThread(page, 'Contacto Beta');
	expect(await leaks(page, NOTE)).toEqual([]);
	expect(await overflow(page)).toEqual([]);
	expect(await unnamed(page)).toEqual([]);
	await page.evaluate((note) => {
		document.querySelector('[data-history]').append(Object.assign(document.createElement('p'), { textContent: note }));
		document.querySelector('[data-rows]').setAttribute('aria-label', note);
		const wide = Object.assign(document.createElement('div'), { textContent: 'ancho' });
		wide.style.cssText = 'position:fixed;left:0;width:900px;height:20px';
		document.querySelector('.bsc-chat').append(wide);
		document.querySelector('[data-composer]').append(document.createElement('button'));
		// Ramas de scroll horizontal: contenido ancho en el historial (panel) y fuera de .bsc-chat (documento).
		const track = Object.assign(document.createElement('div'), { textContent: 'ancho' });
		track.style.cssText = 'width:1800px;height:10px';
		document.querySelector('[data-history]').append(track);
		const outside = Object.assign(document.createElement('div'), { textContent: 'ancho' });
		outside.style.cssText = 'width:2400px;height:10px';
		document.body.append(outside);
	}, NOTE);
	expect((await leaks(page, NOTE)).length).toBeGreaterThanOrEqual(2);
	const found = (await overflow(page)).join(' | ');
	expect(found).toContain('documento '); // rama de scroll horizontal del documento
	expect(found).toContain('[data-history] scroll horizontal'); // rama de scroll horizontal de un panel
	expect(found).toMatch(/DIV \d+–\d+/); // rama de elemento fuera del viewport
	expect((await unnamed(page)).length).toBeGreaterThanOrEqual(1);
});

test('la nota privada se distingue sin depender del color: otro fondo y su propia acción', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	const reply = await page.locator('.bsc-chat__form').evaluate((n) => getComputedStyle(n).backgroundColor);
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	const note = await page.locator('.bsc-chat__form--note').evaluate((n) => getComputedStyle(n).backgroundColor);
	expect(note).not.toBe(reply);
	await expect(page.getByRole('button', { name: 'Nota privada', exact: true })).toHaveAttribute('aria-pressed', 'true');
	await expect(page.getByRole('button', { name: 'Guardar nota privada' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Enviar', exact: true })).toHaveCount(0);
});

// Pulsa de nuevo hasta ver el éxito (máximo 4 intentos) y devuelve si alguna vez se acusó un cambio de responsable falso.
const settled = (page) => expect.poll(() => page.evaluate(() => { const c = document.querySelector('[data-composer]'); return c.children.length > 0 && !c.querySelector('button:disabled'); })).toBe(true);
async function retryUntilSaved(page, s, { submit, mode, endpoint, ok }) {
	let falseConflict = false;
	for (let attempt = 1; attempt <= 4; attempt++) {
		if (mode && (await page.getByRole('button', { name: mode, exact: true }).getAttribute('aria-pressed')) !== 'true') await page.getByRole('button', { name: mode, exact: true }).click();
		await page.getByRole('button', { name: submit }).click();
		await expect.poll(() => s.count(endpoint, 'POST')).toBe(attempt);
		await settled(page);
		const text = await status(page).textContent();
		if (/cambió de responsable/.test(text)) falseConflict = true;
		if (text === ok) break;
	}
	return falseConflict;
}

test('reintento tras una respuesta perdida no duplica la nota ni acusa un cambio de responsable falso', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
	await area(page, 'Nota privada').fill(NOTE);
	s.fail(/\/notes$/, 'abort-after', 1, 'POST');
	const falseConflict = await retryUntilSaved(page, s, { submit: 'Guardar nota privada', mode: 'Nota privada', endpoint: /\/notes$/, ok: 'Nota guardada.' });
	expect(s.notes).toHaveLength(1);
	expect(falseConflict).toBe(false);
	// El reintento reutiliza la clave de idempotencia del primer envío.
	expect(new Set(s.calls.filter((c) => /\/notes$/.test(c.path) && c.method === 'POST').map((c) => c.key)).size).toBe(1);
});

test('reintento tras una respuesta perdida no duplica la respuesta a la clienta ni acusa un cambio de responsable falso', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await openThread(page, 'Contacto Beta');
	const text = 'Respuesta sintética que debe llegar una sola vez';
	await area(page, 'Respuesta al cliente').fill(text);
	s.fail(/\/messages$/, 'abort-after', 1, 'POST');
	const falseConflict = await retryUntilSaved(page, s, { submit: 'Enviar', endpoint: /\/messages$/, ok: 'Respuesta registrada.' });
	expect(s.messages.get(id(2)).filter((m) => m.body === text)).toHaveLength(1);
	expect(falseConflict).toBe(false);
	expect(new Set(s.calls.filter((c) => /\/messages$/.test(c.path) && c.method === 'POST').map((c) => c.key)).size).toBe(1);
});

// ---------------------------------------------------------------- teclado, foco, nombres, scroll

test('teclado: Tab llega a búsqueda, filas y acciones; Enter abre el hilo y el foco va a su título', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await page.locator('body').click({ position: { x: 5, y: 5 } });
	const reached = new Set();
	for (let i = 0; i < 40 && reached.size < 3; i++) {
		await page.keyboard.press('Tab');
		const tag = await page.evaluate(() => { const n = document.activeElement; return n.matches('[data-search]') ? 'search' : n.matches('[data-channel]') ? 'channel' : n.matches('[data-id]') ? 'row' : ''; });
		if (tag) reached.add(tag);
		if (tag === 'row') break;
	}
	expect([...reached].sort()).toEqual(['channel', 'row', 'search']);
	await page.keyboard.press('Enter');
	await expect(page.locator('[data-thread-head] h2')).toBeFocused();
	await expect(page.locator('[data-thread-head] h2')).toHaveText(/Contacto/);
	await page.keyboard.press('Tab');
	const next = await page.evaluate(() => document.activeElement.tagName);
	expect(['BUTTON', 'TEXTAREA', 'A']).toContain(next);
});

test('foco visible: contorno de al menos 2 px en búsqueda, filas, acciones y área de texto', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	const targets = ['[data-search]', '[data-rows] [data-id]', '.bsc-chat__group-toggle', '[data-composer] textarea', '[data-composer] button[type=submit]', '.bsc-chat__bag', '.bsc-chat__menu-toggle'];
	const weak = [];
	for (const selector of targets) {
		const node = page.locator(selector).first();
		if (!(await node.isVisible())) continue;
		await node.focus();
		await page.keyboard.press('Shift+Tab');
		await page.keyboard.press('Tab');
		const outline = await node.evaluate((n) => { const c = getComputedStyle(n); return { style: c.outlineStyle, width: parseFloat(c.outlineWidth), shadow: c.boxShadow }; });
		if (!((outline.style !== 'none' && outline.width >= 2) || outline.shadow !== 'none')) weak.push(selector + ' ' + JSON.stringify(outline));
	}
	expect(weak).toEqual([]);
});

test('nombres accesibles: todo control visible tiene nombre, la fila anuncia canal y estado y el estado vive en una región role=status', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s);
	await take(page, 'Contacto Alfa');
	expect(await unnamed(page)).toEqual([]);
	await expect(page.getByRole('region', { name: 'Lista de conversaciones' })).toBeVisible();
	await expect(page.getByRole('region', { name: 'Conversación' })).toBeVisible();
	await expect(page.getByRole('complementary', { name: 'Detalle de la conversación' })).toBeVisible();
	await expect(page.getByRole('navigation', { name: 'BSC Conversaciones' }).getByRole('link', { name: 'Conversaciones' })).toHaveAttribute('aria-current', 'page');
	await expect(row(page, 'Contacto Alfa')).toHaveAttribute('aria-current', 'true');
	await expect(page.getByRole('status')).toHaveCount(1);
	await expect(page.locator('.bsc-chat__badge svg, .bsc-chat__avatar')).not.toHaveCount(0);
	const hidden = await page.locator('.bsc-chat__avatar').first().getAttribute('aria-hidden');
	expect(hidden).toBe('true');
	await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Respuesta', exact: true })).toHaveAttribute('aria-pressed', 'true');
	await expect(page.locator('.bsc-chat').first().locator('[data-channel-icon]')).toHaveCount(2);
	await expect(page.getByLabel('Buscar conversación')).toBeVisible();
	await expect(page.getByLabel('Canal')).toBeVisible();
});

test('menú móvil: el botón anuncia aria-expanded y Escape lo cierra devolviendo el foco', async ({ context }) => {
	const s = makeServer();
	const page = await open(context, s, { width: 390, height: 844 });
	const toggle = page.getByRole('button', { name: 'Menú BSC' });
	await expect(toggle).toHaveAttribute('aria-expanded', 'false');
	await toggle.click();
	await expect(toggle).toHaveAttribute('aria-expanded', 'true');
	await expect(page.getByRole('navigation', { name: 'BSC Conversaciones' }).getByRole('link', { name: 'Asistente' })).toBeVisible();
	expect(await overflow(page)).toEqual([]);
	await page.setViewportSize({ width: 320, height: 568 });
	expect(await overflow(page)).toEqual([]);
	await page.keyboard.press('Escape');
	await expect(toggle).toHaveAttribute('aria-expanded', 'false');
	await expect(toggle).toBeFocused();
});

test('scroll: la lista y el historial se desplazan por separado, el documento no, y el historial abre al final', async ({ context }) => {
	const s = makeServer({ extra: 60, history: 60 });
	const page = await open(context, s, { width: 1366, height: 800 });
	const metrics = (selector) => page.locator(selector).evaluate((n) => ({ scrollable: n.scrollHeight > n.clientHeight + 1, top: n.scrollTop, end: n.scrollHeight - n.scrollTop - n.clientHeight }));
	expect((await metrics('[data-rows]')).scrollable).toBe(true);
	await openThread(page, 'Contacto Alfa');
	await expect(page.locator('[data-history]')).toContainText('Mensaje sintético 60');
	const history = await metrics('[data-history]');
	expect(history.scrollable).toBe(true);
	expect(history.end).toBeLessThan(4);
	await page.locator('[data-rows]').evaluate((n) => { n.scrollTop = 300; });
	expect((await metrics('[data-history]')).end).toBeLessThan(4);
	expect(await page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight)).toBe(true);
	expect(await page.evaluate(() => window.scrollY)).toBe(0);
	// Teclado: RePág desplaza la lista bajo el foco, no el documento.
	await row(page, 'Contacto Alfa').focus();
	await page.keyboard.press('PageDown');
	expect(await page.evaluate(() => window.scrollY)).toBe(0);
});

for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
	test(`desbordamiento a ${width} px: nombres y palabras largas no ensanchan ninguna vista`, async ({ context }) => {
		const s = makeServer({ long: true });
		const page = await open(context, s, { width, height: 844 });
		expect(await overflow(page)).toEqual([]);
		await row(page, 'ContactoWWWW').click();
		await expect(page.locator('[data-history]')).toContainText('Palabra');
		expect(await overflow(page)).toEqual([]);
		await page.getByRole('button', { name: 'Tomar chat' }).click();
		await expect(status(page)).toHaveText('Chat tomado.');
		await page.getByRole('button', { name: 'Nota privada', exact: true }).click();
		await area(page, 'Nota privada').fill('palabra' + 'y'.repeat(120));
		expect(await overflow(page)).toEqual([]);
		if (width <= 1120) await page.getByRole('button', { name: 'Bolsa' }).click();
		await expect(page.getByRole('heading', { name: 'Carrito' })).toBeVisible();
		expect(await overflow(page)).toEqual([]);
	});
}

for (const width of [320, 390, 412]) {
	test(`objetivos táctiles de 44 × 44 px a ${width} px (lista, chat, bolsa y sesión caducada)`, async ({ context }) => {
		const s = makeServer();
		const page = await open(context, s, { width, height: 844 });
		const small = () => page.evaluate(() => Array.from(document.querySelectorAll('.bsc-chat button, .bsc-chat a[href], .bsc-chat select, .bsc-chat input, .bsc-chat textarea')).filter((n) => {
			const c = getComputedStyle(n); const r = n.getBoundingClientRect();
			return c.display !== 'none' && c.visibility !== 'hidden' && r.width && (r.width < 44 || r.height < 44);
		}).map((n) => (n.getAttribute('aria-label') || n.textContent || n.className).trim().slice(0, 30) + ' ' + Math.round(n.getBoundingClientRect().width) + '×' + Math.round(n.getBoundingClientRect().height)));
		const found = new Set(await small());
		const collect = async () => (await small()).forEach((item) => found.add(item));
		await take(page, 'Contacto Alfa');
		await collect();
		await page.getByRole('button', { name: 'Bolsa' }).click();
		await collect();
		await page.getByRole('button', { name: '← Volver al chat' }).click();
		await area(page, 'Respuesta al cliente').fill('Borrador');
		s.deny = 401;
		await page.getByRole('button', { name: 'Enviar', exact: true }).click();
		await expect(page.getByRole('button', { name: 'Iniciar sesión de nuevo' })).toBeVisible();
		await collect();
		expect([...found]).toEqual([]);
	});
}

// ---------------------------------------------------------------- navegación del navegador en móvil

for (const width of [320, 390, 412]) {
	test(`Volver del navegador a ${width} px recorre bolsa → chat → lista sin salir de la bandeja ni perder el borrador`, async ({ context }) => {
		const s = makeServer();
		const page = await open(context, s, { width, height: 844 });
		const view = () => page.locator('.bsc-chat__workspace').getAttribute('data-view');
		await take(page, 'Contacto Alfa');
		await area(page, 'Respuesta al cliente').fill('Borrador que no se pierde al navegar');
		await page.getByRole('button', { name: 'Bolsa' }).click();
		await expect(page.getByRole('heading', { name: 'Carrito' })).toBeVisible();
		expect(await view()).toBe('detail');
		await page.goBack();
		await expect.poll(view).toBe('chat');
		await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador que no se pierde al navegar');
		await page.goBack();
		await expect.poll(view).toBe('list');
		expect(page.url()).toContain('/wp-admin/admin.php?page=bsc-chat-inbox');
		// De nuevo en el chat, el borrador sigue y el botón Volver de la pantalla hace lo mismo que el del navegador.
		await row(page, 'Contacto Alfa').click();
		await expect(area(page, 'Respuesta al cliente')).toHaveValue('Borrador que no se pierde al navegar');
		await page.getByRole('button', { name: '← Volver', exact: true }).click();
		await expect.poll(view).toBe('list');
	});
}

test.fixme('teclado virtual real, zoom del navegador al 200 % y área segura con muesca', async () => {
	// Sin fixture: requiere un dispositivo o emulador con teclado en pantalla; solo se simula visualViewport en UI06.
});

test.fixme('lector de pantalla real (NVDA, VoiceOver, TalkBack)', async () => {
	// Sin fixture: aquí solo se mide el árbol de accesibilidad de Chromium (roles, nombres, aria-pressed/current, role=status).
});

test.fixme('Safari/WebKit: diseño y foco de la bandeja', async () => {
	// Sin fixture: la puerta @webkit del tema se activa con PW_ENABLE_WEBKIT_GATE=1 y no se ejecutó en este ticket.
});

test.fixme('contenido multimedia, mensajes con fotos y paginación «Cargar más» con miles de hilos', async () => {
	// Sin fixture sintético de adjuntos ni de más de una página de hilos; el servidor doble responde una sola página.
});
