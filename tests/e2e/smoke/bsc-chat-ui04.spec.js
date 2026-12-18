const { test, expect } = require('@playwright/test');
const path = require('path');

const root = path.resolve(__dirname, '../../..');
const script = path.join(root, 'plugins/bsc-chat/assets/js/thread.js');
const inbox = path.join(root, 'plugins/bsc-chat/assets/css/inbox.css');
const styles = path.join(root, 'plugins/bsc-chat/assets/css/thread.css');
const tokens = path.join(root, 'plugins/bsc-chat/assets/css/tokens.css');

async function mount(page) {
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1"><div class="bsc-chat"><section class="bsc-chat__thread"><div class="bsc-chat__history" data-history></div></section></div>');
	await page.addStyleTag({ path: tokens });
	await page.addStyleTag({ path: inbox });
	await page.addStyleTag({ path: styles });
	await page.addScriptTag({ path: script });
	await page.evaluate(() => {
		const history = document.querySelector('[data-history]');
		const make = (sequence, extra = {}) => ({
			id: 'm' + sequence, thread_id: 't', sequence, author: 'customer',
			kind: 'text', body: 'Mensaje de prueba ' + sequence,
			delivery: 'received', at: '2026-12-17T15:20:00Z', ...extra
		});
		window.reads = [];
		window.fail = false;
		window.make = make;
		window.thread = new BscChat.ThreadHistory({
			root: document.querySelector('.bsc-chat'), history,
			loadBefore: async () => {
				if (window.fail) throw new Error('Sin conexión');
				return { items: Array.from({ length: 10 }, (_, i) => make(i + 1)) };
			},
			markRead: async (id, sequence) => { window.reads.push(sequence); }
		});
		thread.open('t', {
			items: Array.from({ length: 20 }, (_, i) => make(i + 11)),
			next_cursor: '11'
		});
	});
}

test('historial conserva ancla y avisa de mensajes nuevos', async ({ page }) => {
	await mount(page);
	await page.locator('[data-history]').evaluate(h => { h.scrollTop = 0; });
	const first = page.locator('[data-message-index="0"]');
	await expect(first).toBeInViewport();
	const top = (await first.boundingBox()).y;
	await page.getByRole('button', { name: 'Cargar mensajes anteriores' }).click();
	await expect(page.getByText('Mensaje de prueba 1', { exact: true })).toBeAttached();
	const anchor = page.locator('[data-message-index="10"]');
	await expect(anchor).toContainText('Mensaje de prueba 11');
	expect(Math.abs((await anchor.boundingBox()).y - top)).toBeLessThan(2);
	await page.evaluate(() => thread.update('t', [make(31)]));
	expect(await page.evaluate(() => reads.includes(31))).toBe(false);
	await expect(page.getByRole('button', { name: /Mensajes nuevos/ })).toBeVisible();
	await page.getByRole('button', { name: /Mensajes nuevos/ }).click();
	await expect(page.getByText('Mensaje de prueba 31', { exact: true })).toBeInViewport();
	await expect.poll(() => page.evaluate(() => reads.at(-1))).toBe(31);
});

test('texto literal, estados y recuperación sin reenvío', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => {
		window.fail = true;
		thread.update('t', [
			make(31, { body: '<img src=x onerror=alert(1)>', author: 'agent', delivery: 'uncertain' }),
			make(32, { kind: 'photo', delivery: 'failed' }),
			make(33, { kind: 'event', author: 'system' }),
			make(34, { kind: 'note', body: 'Nota privada' })
		]);
	});
	await expect(page.getByText('<img src=x onerror=alert(1)>', { exact: true })).toBeAttached();
	await expect(page.locator('[data-history] img')).toHaveCount(0);
	await expect(page.getByText(/Por confirmar/)).toBeAttached();
	await expect(page.getByText(/Falló el envío/)).toBeAttached();
	await expect(page.getByText('Imagen no disponible.')).toBeAttached();
	await expect(page.getByText('Nota privada')).toHaveCount(0);
	await page.getByRole('button', { name: 'Cargar mensajes anteriores' }).click();
	await expect(page.getByRole('button', { name: 'Reintentar mensajes anteriores' })).toBeVisible();
	await page.evaluate(() => { window.fail = false; });
	await page.getByRole('button', { name: 'Reintentar mensajes anteriores' }).click();
	await expect(page.getByText('Mensaje de prueba 1', { exact: true })).toBeAttached();
});

test('carga vacío error y permiso retirado', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => thread.loading());
	await expect(page.getByText('Cargando historial…')).toBeVisible();
	await page.evaluate(() => thread.open('t', { items: [] }));
	await expect(page.getByText('Todavía no hay mensajes.')).toBeVisible();
	await page.evaluate(() => thread.error(() => thread.open('t', { items: [] })));
	await page.getByRole('button', { name: 'Reintentar', exact: true }).click();
	await expect(page.getByText('Todavía no hay mensajes.')).toBeVisible();
	await page.evaluate(() => thread.revoke());
	await expect(page.getByText(/permiso ya no está disponible/)).toBeVisible();
});

test('captura sintética de escritorio y móvil', async ({ page }, info) => {
	for (const width of [1366, 390]) {
		await page.setViewportSize({ width, height: 844 });
		await mount(page);
		await info.attach('historial-' + width, { body: await page.screenshot(), contentType: 'image/png' });
	}
});
