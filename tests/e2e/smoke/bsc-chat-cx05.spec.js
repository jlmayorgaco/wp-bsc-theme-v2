const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../../..');
const css = ['tokens', 'inbox', 'composer', 'thread-summary'].map((name) => path.join(root, 'plugins/bsc-chat/assets/css/' + name + '.css'));
const scripts = ['composer', 'thread-summary'].map((name) => path.join(root, 'plugins/bsc-chat/assets/js/' + name + '.js'));
const fixtures = JSON.parse(fs.readFileSync(path.join(root, 'tests/e2e/fixtures/chat/synthetic.json'), 'utf8'));

// Resumen y zona de respuesta lado a lado. onUse inserta en el borrador sin enviar.
async function mount(page, { caps = ['reply', 'notes'] } = {}) {
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1"><div class="bsc-chat"><section class="bsc-chat__thread"><div class="bsc-chat__summary" data-summary></div><div class="bsc-chat__composer" data-composer></div></section></div>');
	for (const file of css) await page.addStyleTag({ path: file });
	for (const file of scripts) await page.addScriptTag({ path: file });
	await page.evaluate(({ data, caps }) => {
		window.sends = [];
		window.thread = { ...data.TakenThread, owner_id: 7, version: 4 };
		window.composer = new BscChat.Composer({
			root: document.querySelector('[data-composer]'), userId: 7, can: (cap) => caps.includes(cap),
			prepare: (id, action, body) => ({ id, action, body }), send: async (command) => { window.sends.push(command); return {}; }
		});
		window.composer.render(window.thread);
		window.summary = new BscChat.ThreadSummary({
			root: document.querySelector('[data-summary]'), can: (cap) => caps.includes(cap),
			onUse: (value) => {
				const box = document.querySelector('[data-composer] textarea');
				box.value = box.value ? box.value + '\n' + value : value;
				box.dispatchEvent(new Event('input', { bubbles: true }));
				box.focus();
			}
		});
	}, { data: fixtures, caps });
}

const S = (page) => page.locator('[data-summary]');
const full = { requested: '¿Tiene envío a Cali?', offered: 'Te recomiendo el sérum de niacinamida', waiting: 'El asistente dejó una sugerencia para que la revises.', suggestion: 'Sí, enviamos a Cali en 2 días.' };

test('con sugerencia: muestra tres líneas e insertar la deja editable sin enviar', async ({ page }) => {
	await mount(page);
	await page.evaluate((value) => summary.render(value), full);
	await expect(S(page).getByText('¿Tiene envío a Cali?')).toBeVisible();
	await expect(S(page).getByText('Te recomiendo el sérum de niacinamida')).toBeVisible();
	await expect(S(page).getByText('El asistente dejó una sugerencia para que la revises.')).toBeVisible();
	await expect(S(page).locator('dt')).toHaveCount(3);
	await page.keyboard.press('Tab');
	await S(page).getByRole('button', { name: 'Usar sugerencia' }).focus();
	await page.keyboard.press('Enter');
	const box = page.getByRole('textbox', { name: 'Respuesta al cliente' });
	await expect(box).toHaveValue('Sí, enviamos a Cali en 2 días.');
	await expect(box).toBeFocused();
	await expect(S(page).getByRole('status')).toContainText('Revísala antes de enviar');
	// Editable: se agrega texto y el borrador conserva ambos.
	await box.pressSequentially(' Escribe antes de enviar.');
	await expect(box).toHaveValue('Sí, enviamos a Cali en 2 días. Escribe antes de enviar.');
	expect(await page.evaluate(() => sends.length)).toBe(0);
});

test('sin sugerencia: solo el motivo de la espera, sin botón', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => summary.render({ requested: 'Necesito ayuda', offered: 'Aún no se le ha ofrecido nada.', waiting: 'El asistente no pudo resolver la consulta.', suggestion: null }));
	await expect(S(page).getByText('El asistente no pudo resolver la consulta.')).toBeVisible();
	await expect(S(page).getByRole('button')).toHaveCount(0);
	await expect(S(page).locator('blockquote')).toHaveCount(0);
});

test('hilo solo con notas privadas: resumen vacío de contenido, sin fugas ni botón', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => summary.render({ requested: 'Aún no hay mensaje de la clienta.', offered: 'Aún no se le ha ofrecido nada.', waiting: 'Espera a una asesora.', suggestion: null }));
	await expect(S(page).getByText('Aún no hay mensaje de la clienta.')).toBeVisible();
	await expect(S(page)).not.toContainText('cédula');
	await expect(S(page).getByRole('button')).toHaveCount(0);
});

test('caracteres HTML se muestran e insertan como texto', async ({ page }) => {
	await mount(page);
	const html = '<img src=x onerror="window.pwned=1"> & <b>más</b>';
	await page.evaluate((value) => summary.render({ requested: value, offered: value, waiting: value, suggestion: value }), html);
	await expect(S(page).locator('img, b')).toHaveCount(0);
	await expect(S(page).locator('blockquote')).toHaveText(html);
	await S(page).getByRole('button', { name: 'Usar sugerencia' }).click();
	await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveValue(html);
	expect(await page.evaluate(() => window.pwned)).toBeUndefined();
	expect(await page.evaluate(() => document.querySelectorAll('[data-summary] [style], [data-summary] script').length)).toBe(0);
});

test('estados: carga, vacío, error recuperable, éxito y permiso retirado', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => summary.loading());
	await expect(S(page).getByText('Preparando resumen…')).toBeVisible();
	await expect(S(page)).toHaveAttribute('aria-busy', 'true');
	await page.evaluate(() => summary.empty());
	await expect(S(page).getByText('Toma un chat para ver su resumen.')).toBeVisible();
	await expect(S(page)).not.toHaveAttribute('aria-busy', 'true');
	await page.evaluate(() => { window.retries = 0; summary.error(() => { window.retries++; summary.render(window.fullValue); }); window.fullValue = null; });
	await expect(S(page).getByText('No se pudo preparar el resumen.')).toBeVisible();
	await page.evaluate((value) => { window.fullValue = value; }, full);
	await S(page).getByRole('button', { name: 'Reintentar' }).focus();
	await page.keyboard.press('Enter');
	expect(await page.evaluate(() => retries)).toBe(1);
	await expect(S(page).getByText('Sí, enviamos a Cali en 2 días.')).toBeVisible();
	await page.evaluate(() => summary.revoke());
	await expect(S(page).getByText('Tu permiso para ver este resumen ya no está disponible.')).toBeVisible();
	await expect(S(page).getByRole('button')).toHaveCount(0);
	await expect(S(page).getByRole('status')).toHaveText('Permiso retirado.');
});

test('sin permiso de responder no hay botón y se explica por qué', async ({ page }) => {
	await mount(page, { caps: [] });
	await page.evaluate((value) => summary.render(value), full);
	await expect(S(page).getByRole('button', { name: 'Usar sugerencia' })).toHaveCount(0);
	await expect(S(page).getByText('Toma el chat para poder usar la sugerencia.')).toBeVisible();
});

test('captura sintética: sin desbordamiento y botones de 44 px', async ({ page }, info) => {
	await mount(page);
	await page.evaluate((value) => summary.render(value), full);
	const metrics = await page.evaluate(() => ({
		overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
		button: document.querySelector('[data-summary] button').getBoundingClientRect().height
	}));
	expect(metrics.overflow).toBeLessThanOrEqual(0);
	expect(metrics.button).toBeGreaterThanOrEqual(44);
	await info.attach('resumen-' + info.project.name, { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
});

test('sugerencia larga llega completa a la tarjeta y al borrador', async ({ page }) => {
	await mount(page);
	const long = 'Sugerencia larga. '.repeat(100).trim();
	await page.evaluate((value) => summary.render({ requested: 'x', offered: 'y', waiting: 'z', suggestion: value }), long);
	await expect(S(page).locator('blockquote')).toHaveText(long);
	await S(page).getByRole('button', { name: 'Usar sugerencia' }).click();
	await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveValue(long);
});
