const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

const root = path.resolve(__dirname, '../../..');
const plugin = path.join(root, 'plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';

// Ejecuta la vista y sus controles de acceso sin WordPress ni un servidor HTTP.
const stub = `
class WooCommerce {}
function current_user_can($cap) { return getenv('UI_ACCESS') !== 'denied' && ($cap === 'bsc_chat_read' || getenv('UI_ACCESS') === 'full'); }
function get_current_user_id() { return 7; }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function wp_json_encode($value) { return json_encode($value); }
function rest_url($value) { return 'https://example.invalid/wp-json/' . $value; }
function wp_create_nonce($value) { return 'test-nonce'; }
function admin_url($value) { return 'https://example.invalid/wp-admin/' . $value; }
function get_plugin_page_hook($slug, $parent) { return false; }
require $argv[1] . '/src/Module.php';
require $argv[1] . '/src/Admin/Capabilities.php';
require $argv[1] . '/src/Admin/Menu.php';
define('ABSPATH', __DIR__);
putenv('BSC_CHAT_ENABLED=1');
putenv('BSC_CHAT_SIMULATE=1');
\\BSC\\Chat\\Module::boot();
\\BSC\\Chat\\Admin\\Menu::render();
`;

function render(access) {
	const result = spawnSync(php, ['-r', stub, plugin], {
		encoding: 'utf8', env: { ...process.env, UI_ACCESS: access }
	});
	if (result.status !== 0) throw new Error(result.stderr || String(result.error));
	return result.stdout;
}

async function loadInbox(page) {
	for (const name of ['list', 'thread']) await page.addStyleTag({ path: path.join(plugin, 'assets/css/' + name + '.css') });
	for (const name of ['api', 'store', 'sync', 'inbox', 'thread', 'app']) {
		await page.addScriptTag({ path: path.join(plugin, 'assets/js/' + name + '.js') });
	}
}

async function mount(page, access = 'full') {
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(access));
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/inbox.css') });
	await loadInbox(page);
}

test('la vista exige lectura y no incluye datos ficticios al inicio', async ({ page }) => {
	expect(render('denied')).not.toContain('bsc-chat');
	expect(render('full')).not.toContain('Sofía');
	await mount(page, 'read');
	await expect(page.getByText('Abre la demostración')).toBeVisible();
	await page.getByRole('button', { name: 'Abrir demostración' }).click();
	await expect(page.getByRole('button', { name: /Tomar chat/ })).toHaveCount(0);
});

test('estructura adaptable y recorrido simulado', async ({ page }, testInfo) => {
	for (const width of [1536, 1024, 390]) {
		await page.setViewportSize({ width, height: 900 });
		await mount(page);
		await page.getByRole('button', { name: 'Abrir demostración' }).click();
		await expect(page.getByText('Sofía Ríos').first()).toBeVisible();
		if (width === 390) {
			await page.getByRole('button', { name: /Sofía Ríos/ }).click();
		}
		await expect(page.getByRole('button', { name: 'Tomar chat' })).toBeVisible();
		await testInfo.attach('bsc-ui01-' + width, { body: await page.screenshot(), contentType: 'image/png' });
		await page.getByRole('button', { name: 'Tomar chat' }).click();
		await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
		await expect(page.locator('[data-history] [data-message-index]').last()).toBeInViewport();
		await page.getByRole('button', { name: 'Nota privada' }).click();
		await page.getByRole('textbox', { name: 'Nota privada' }).fill('Consultar inventario');
		await page.getByRole('button', { name: 'Guardar nota privada' }).click();
		await expect(page.getByRole('status')).toHaveText('Nota guardada.');
		await expect(page.getByText('Consultar inventario')).toHaveCount(0);
	}
});

test('búsqueda, filtros y navegación móvil conservan el hilo', async ({ page }) => {
	await page.setViewportSize({ width: 390, height: 844 });
	await mount(page);
	await page.getByRole('button', { name: 'Abrir demostración' }).click();
	await page.getByRole('searchbox', { name: 'Buscar conversación' }).fill('inexistente');
	await expect(page.getByText('No hay coincidencias.')).toBeVisible();
	await page.getByRole('button', { name: 'Limpiar filtros' }).click();
	await page.getByRole('button', { name: /Sofía Ríos/ }).click();
	await page.getByRole('button', { name: 'Bolsa' }).click();
	await expect(page.getByText('Centella Light Cleansing Oil')).toBeVisible();
	await page.getByRole('button', { name: 'Volver al chat' }).click();
	await expect(page.getByRole('button', { name: 'Tomar chat' })).toBeVisible();
	await page.getByRole('button', { name: 'Volver', exact: false }).click();
	await expect(page.getByRole('button', { name: /Sofía Ríos/ })).toBeFocused();
});

test('error recuperable, vacío y permiso retirado en el cliente REST', async ({ page }) => {
	await page.route('https://example.invalid/wp-admin/', (route) => route.fulfill({ contentType: 'text/html', body: '<main></main>' }));
	await page.goto('https://example.invalid/wp-admin/');
	await page.setContent(render('read').replace('data-mode="simulation"', 'data-mode="supervised"'));
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/inbox.css') });
	await page.evaluate(() => {
		let calls = 0;
		window.fetch = async () => {
			calls++;
			if (calls === 1) return { ok: false, headers: new Headers(), status: 503 };
			return { ok: false, headers: new Headers(), status: 403 };
		};
	});
	await loadInbox(page);
	await page.getByRole('button', { name: 'Reintentar' }).click();
	await expect(page.getByText(/Tu sesión o permiso ya no está disponible/)).toBeVisible();
	await expect(page.getByRole('searchbox')).toHaveCount(0);
	await page.setContent(render('read').replace('data-mode="simulation"', 'data-mode="supervised"'));
	await page.evaluate(() => {
		window.fetch = async () => ({ ok: true, json: async () => ({ items: [] }) });
	});
	await loadInbox(page);
	await expect(page.getByText('No hay conversaciones pendientes.')).toBeVisible();
});

test('retirar el acceso a la bolsa también borra la conversación', async ({ page }) => {
	const thread = { id: 'a', state: 'waiting', display_name: 'Prueba A', channel: 'whatsapp', version: 1 };
	const shell = render('full').replace('data-mode="simulation"', 'data-mode="supervised"');
	await page.route('https://example.invalid/wp-admin/', (route) => route.fulfill({ contentType: 'text/html', body: shell }));
	await page.route('https://example.invalid/wp-json/**', (route) => {
		const url = new URL(route.request().url());
		if (url.pathname.endsWith('/changes')) return route.fulfill({ json: { items: [], next_cursor: 'baseline' } });
		if (url.pathname.endsWith('/cart')) return route.fulfill({ status: 403, json: {} });
		if (url.pathname.endsWith('/messages')) return route.fulfill({ json: { items: [{ author: 'customer', body: 'Texto privado' }] } });
		return route.fulfill({ json: url.pathname.endsWith('/threads') ? { items: [thread] } : thread });
	});
	await page.goto('https://example.invalid/wp-admin/');
	await loadInbox(page);
	await page.getByRole('button', { name: /Prueba A/ }).click();
	await expect(page.getByText(/Tu sesión o permiso ya no está disponible/)).toBeVisible();
	await expect(page.getByText('Texto privado')).toHaveCount(0);
	await expect(page.getByText('Prueba A')).toHaveCount(0);
	await expect(page.locator('[data-nonce]')).toHaveCount(0);
});

test('cada hilo conserva sus borradores y una nota no sale como respuesta', async ({ page }) => {
	await page.setViewportSize({ width: 1366, height: 768 });
	await mount(page);
	await page.getByRole('button', { name: 'Abrir demostración' }).click();
	await page.getByRole('button', { name: 'Tomar chat' }).click();
	const reply = page.getByRole('textbox', { name: 'Respuesta al cliente' });
	await reply.fill('Borrador para Sofía');
	await page.getByRole('button', { name: 'Nota privada' }).click();
	await page.getByRole('textbox', { name: 'Nota privada' }).fill('Revisar con el equipo');
	await page.getByRole('button', { name: /María José Gil/ }).click();
	await expect(reply).toHaveValue('');
	await page.getByRole('button', { name: /Sofía Ríos/ }).click();
	await expect(reply).toHaveValue('Borrador para Sofía');
	await page.getByRole('button', { name: 'Enviar' }).click();
	await expect(page.locator('[data-history]')).toContainText('Borrador para Sofía');
	await expect(page.locator('[data-history]')).not.toContainText('Revisar con el equipo');
	await page.getByRole('button', { name: 'Nota privada' }).click();
	await expect(page.getByRole('textbox', { name: 'Nota privada' })).toHaveValue('Revisar con el equipo');
});

test('la bandeja REST conserva filtros, lee solo lo visible y pagina el historial seleccionado', async ({ page }) => {
	const shell = render('full').replace('data-mode="simulation"', 'data-mode="supervised"');
	let thread = { id: 'a', state: 'waiting', display_name: 'Ángela Pérez', channel: 'instagram', version: 1 };
	const read = [];
	const before = [];
	await page.route('https://example.invalid/wp-admin/', route => route.fulfill({ contentType: 'text/html', body: shell }));
	await page.route('https://example.invalid/wp-json/**', route => {
		const request = route.request();
		const url = new URL(request.url());
		const reply = json => route.fulfill({ json });
		if (url.pathname.endsWith('/changes')) return reply({ items: [], next_cursor: 'c1' });
		if (url.pathname.endsWith('/threads')) return reply({ items: [thread] });
		if (url.pathname.endsWith('/cart')) return reply({ lines: [] });
		if (url.pathname.endsWith('/take')) {
			thread = { ...thread, owner_id: 7, state: 'human', version: 2 };
			return reply(thread);
		}
		if (url.pathname.endsWith('/read')) {
			read.push(request.postDataJSON().sequence);
			return reply({ state: 'completed' });
		}
		if (url.pathname.endsWith('/messages')) {
			const cursor = url.searchParams.get('before');
			before.push(cursor);
			const items = Array.from({ length: 40 }, (_, i) => {
				const sequence = (cursor ? 40 : 80) - i;
				return { sequence, author: 'customer', body: 'Consulta ' + sequence, at: '2026-12-16T16:01:00Z' };
			});
			return reply(cursor ? { items } : { items, next_cursor: '41' });
		}
		return reply(thread);
	});
	await page.goto('https://example.invalid/wp-admin/');
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/inbox.css') });
	await loadInbox(page);
	const search = page.getByRole('searchbox');
	await search.fill('angela');
	await page.locator('[data-id="a"]').click();
	await expect.poll(() => read.at(-1)).toBe(80);
	await page.getByRole('button', { name: 'Tomar chat' }).click();
	await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toBeVisible();
	await expect(page.locator('[data-history] [data-message-index]').last()).toBeInViewport();
	await expect(page.locator('[data-id="a"]')).toHaveAttribute('aria-current', 'true');
	await expect(search).toHaveValue('angela');
	await page.getByRole('button', { name: 'Cargar mensajes anteriores' }).click();
	await expect(page.getByText('Consulta 1', { exact: true })).toBeAttached();
	expect(before).toEqual([null, '41']);
	expect(read).toEqual([80]);
});
