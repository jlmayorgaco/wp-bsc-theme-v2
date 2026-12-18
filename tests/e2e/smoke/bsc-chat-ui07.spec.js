const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';

function render() {
	const stub = `
	define('ABSPATH', __DIR__);
	function esc_attr($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
	function esc_url($v) { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
	$rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
	$back_url = '/wp-admin/'; $inbox_url = '/wp-admin/admin.php?page=bsc-chat-inbox'; $nonce = 'fixture-nonce'; $mode = 'supervised';
	require $argv[1] . '/views/assistant.php';
	`;
	const result = spawnSync(php, ['-r', stub, plugin], { encoding: 'utf8' });
	if (result.status !== 0) throw new Error(result.stderr || String(result.error));
	return result.stdout;
}

const base = () => ({
	version: 1, status: 'active', instructions: 'Pregunta por preferencias.',
	greeting: '¡Hola!', handoff: 'Te atenderá una asesora.', mode: 'suggest',
	topics: ['catalog', 'bundles', 'policies'], channels: ['whatsapp', 'instagram'],
	daily_limit_cents: 0, created_at: '2026-01-01T00:00:00Z'
});

async function mount(page, state = {}) {
	await page.setViewportSize({ width: 1440, height: 960 });
	state.versions = state.empty ? [] : [base()];
	state.calls = [];
	await page.route('https://example.invalid/**', async route => {
		const req = route.request();
		const url = new URL(req.url());
		if (url.pathname === '/wp-admin/') return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
		const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
		const body = req.postDataJSON();
		state.calls.push({ endpoint, body, key: req.headers()['idempotency-key'] });
		if (state.fail) {
			const status = state.fail;
			state.fail = 0;
			return route.fulfill({ status, json: {} });
		}
		let result;
		if (endpoint === 'settings') result = { items: state.versions.slice().reverse() };
		else if (endpoint === 'settings/drafts') {
			result = { ...body, version: state.versions.length + 1, status: 'draft', created_at: '2026-01-01T00:00:00Z' };
			state.versions.push(result);
		} else if (endpoint.endsWith('/publish')) {
			const version = Number(endpoint.split('/')[1]);
			state.versions.forEach(v => { if (v.status === 'active') v.status = 'archived'; });
			result = state.versions.find(v => v.version === version);
			result.status = 'active';
		} else if (endpoint.endsWith('/simulate')) {
			result = { topic: 'other', route: 'handoff', reason: 'review_required', text: 'Te atenderá una asesora.', product_ids: [] };
		} else return route.fulfill({ status: 404, json: {} });
		return route.fulfill({ json: result });
	});
	await page.goto('https://example.invalid/wp-admin/');
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
	await page.addStyleTag({ path: path.join(plugin, 'assets/css/assistant.css') });
	for (const file of ['api.js', 'assistant.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
	if (!state.empty && !state.initialError) await expect(page.getByRole('status')).toContainText('Activa v1');
}

test('edición, simulación sintética, publicación y restauración', async ({ page }, info) => {
	const state = {};
	await mount(page, state);
	await page.getByRole('textbox', { name: 'Instrucciones de venta' }).fill('Pregunta por el presupuesto.');
	await expect(page.getByRole('status')).toContainText('sin guardar');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	for (const name of ['Fuera de tema', 'Objeción', 'Pedir ayuda humana']) {
		await page.getByRole('button', { name }).click();
		await expect(page.getByRole('status')).toContainText('Simulación completada');
	}
	await page.getByRole('button', { name: 'Publicar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('v2 publicada');
	await page.getByRole('button', { name: 'Versiones' }).click();
	await page.getByRole('button', { name: 'Comparar v1' }).click();
	await expect(page.getByText('Comparación con la versión activa')).toBeVisible();
	await page.getByRole('button', { name: 'Restaurar v1' }).click();
	await expect(page.getByRole('textbox', { name: 'Instrucciones de venta' })).toHaveValue('Pregunta por preferencias.');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v3');
	for (const call of state.calls.filter(c => c.body)) expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
	await info.attach('ui07-escritorio', { body: await page.screenshot(), contentType: 'image/png' });
});

test('conflicto conserva texto y reintento conserva clave', async ({ page }) => {
	const state = {};
	await mount(page, state);
	await page.getByRole('textbox', { name: 'Instrucciones de venta' }).fill('Texto local');
	state.fail = 503;
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await page.getByRole('button', { name: 'Reintentar' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v2');
	const writes = state.calls.filter(c => c.endpoint === 'settings/drafts');
	expect(writes[0].key).toBe(writes[1].key);
	state.fail = 409;
	await page.getByRole('button', { name: 'Publicar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Conflicto');
	await page.getByRole('button', { name: 'Actualizar y comparar' }).click();
	await expect(page.getByText('Comparación con la versión activa')).toBeVisible();
	await page.getByRole('button', { name: 'Instrucciones', exact: true }).click();
	await expect(page.getByRole('textbox', { name: 'Instrucciones de venta' })).toHaveValue('Texto local');
});

test('móvil separa editor y prueba con retorno de foco', async ({ page }, info) => {
	await mount(page);
	await page.setViewportSize({ width: 390, height: 844 });
	await page.getByRole('button', { name: 'Ver prueba y publicación' }).click();
	await expect(page.getByRole('heading', { name: 'Probar respuesta' })).toBeFocused();
	await expect(page.getByRole('textbox', { name: 'Instrucciones de venta' })).toBeHidden();
	await page.getByRole('button', { name: 'Fuera de tema' }).click();
	await expect(page.getByRole('status')).toContainText('Simulación completada');
	await info.attach('ui07-movil', { body: await page.screenshot(), contentType: 'image/png' });
	await page.getByRole('button', { name: 'Volver al editor' }).click();
	await expect(page.getByRole('textbox', { name: 'Instrucciones de venta' })).toBeVisible();
});

test('permiso retirado oculta el editor', async ({ page }) => {
	const state = {};
	await mount(page, state);
	state.fail = 403;
	await page.getByRole('button', { name: 'Fuera de tema' }).click();
	await expect(page.getByRole('status')).toContainText('permiso');
	await expect(page.getByRole('textbox', { name: 'Instrucciones de venta' })).toBeHidden();
});

test('sin configuración activa, recupera una carga fallida y permite crear el primer borrador', async ({ page }) => {
	const state = { empty: true, initialError: true, fail: 503 };
	await mount(page, state);
	await expect(page.getByRole('status')).toContainText('reintentar');
	await page.getByRole('button', { name: 'Reintentar' }).click();
	await expect(page.getByRole('status')).toContainText('Sin versión activa');
	await page.getByLabel('Instrucciones de venta').fill('Ayuda a elegir una rutina.');
	await page.getByRole('button', { name: 'Guardar borrador' }).click();
	await expect(page.getByRole('status')).toContainText('Borrador v1');
});
