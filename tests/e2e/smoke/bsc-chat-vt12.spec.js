/**
 * VT12 · Formulario de foto del chat web: permiso, corte de conexión y reintento.
 *
 * Sin sitio local ni red: el marcado es el contenedor que emite Widget.php con la lectura de fotos encendida, se sirve el
 * widget real del repositorio y todas las llamadas quedan interceptadas. La foto es sintética.
 */
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const ORIGIN = 'https://shop.test';
const THEME = ORIGIN + '/wp-content/themes/wp-bsc-theme-v2';
const PAGE = ORIGIN + '/producto/serum-de-ensayo/';
const PHOTO = { name: 'sintetica.png', mimeType: 'image/png', buffer: Buffer.from('\x89PNG\r\n\x1a\nsynthetic', 'latin1') };

/** `answers` se consume en orden: 'network' corta la conexión, 'quota' responde 429; cualquier otro valor es el estado que devuelve el servidor. */
async function mount(page, answers) {
	const calls = { photo: 0 };
	// El cuerpo multipart con archivos no siempre se ve desde el interceptor: las claves se anotan en la página.
	await page.addInitScript(() => {
		window.bscUploads = [];
		const original = window.fetch.bind(window);
		window.fetch = (input, init) => {
			if (init && init.body instanceof FormData) window.bscUploads.push({ key: init.body.get('key'), consent: init.body.get('consent'), credentials: init.credentials });
			return original(input, init);
		};
	});
	const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Serum de ensayo</title></head><body>
		<main><h1>Serum de ensayo</h1></main>
		<div class="bsc-web" data-bsc-web data-rest="${ORIGIN}/wp-json/bsc-chat/v1" data-css="${THEME}/plugins/bsc-chat/assets/css/widget.css" data-photo="1"></div>
		<script src="${THEME}/plugins/bsc-chat/assets/js/widget.js" defer></script></body></html>`;
	await page.route(ORIGIN + '/**', async (route) => {
		const url = new URL(route.request().url());
		if (url.pathname === '/producto/serum-de-ensayo/') return route.fulfill({ contentType: 'text/html', body: html });
		const web = url.pathname.split('/wp-json/bsc-chat/v1/web/')[1];
		if (web === 'sessions') return route.fulfill({ status: 201, json: { session: 'bsc1.sidabcdefghijklmnop.1.1799999999.firma', expires_in: 86400 } });
		if (web === 'poll') return route.fulfill({ status: 200, json: { messages: [], next: 0 } });
		if (web === 'contact') return route.fulfill({ status: 200, json: { offline: false } });
		if (web === 'photo') {
			calls.photo += 1;
			const answer = answers.shift();
			if (answer === 'quota') return route.fulfill({ status: 429, json: { code: 'rate_limited' } });
			return answer === 'network' ? route.abort('failed') : route.fulfill({ status: 202, json: { state: answer } });
		}
		const file = url.pathname.replace('/wp-content/themes/wp-bsc-theme-v2/plugins/bsc-chat/', '');
		const full = path.join(plugin, file);
		if (file.startsWith('assets/') && fs.existsSync(full)) return route.fulfill({ contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript', body: fs.readFileSync(full) });
		return route.fulfill({ status: 404, body: '' });
	});
	await page.setViewportSize({ width: 390, height: 844 });
	await page.goto(PAGE);
	await page.getByRole('button', { name: /Abrir chat con BSC/ }).click();
	const dialog = page.getByRole('dialog', { name: 'Chat con BSC' });
	await dialog.getByText('Enviar una foto de producto').click();
	return {
		calls,
		file: dialog.getByLabel(/Elige una foto/),
		consent: dialog.getByRole('checkbox', { name: /Autorizo enviar esta foto/ }),
		send: dialog.getByRole('button', { name: 'Enviar foto', exact: true }),
		note: dialog.locator('.bsc-web__photo [role="status"]'),
		uploads: () => page.evaluate(() => window.bscUploads)
	};
}

test('sin permiso no sale nada; tras un corte, el reintento conserva la clave y se reconoce como recibida', async ({ page }) => {
	const form = await mount(page, ['network', 'duplicate', 'confirm']);
	await form.file.setInputFiles(PHOTO);
	await form.send.click();
	await expect(form.note).toContainText('Marca la autorización');
	expect(form.calls.photo).toBe(0);

	await form.consent.check();
	await form.send.click();
	await expect(form.note).toContainText('No pudimos enviar la foto');
	await expect(form.consent).toBeChecked();

	await form.send.click();
	await expect(form.note).toContainText('Foto recibida. Si no ves respuesta');
	await expect(form.note).not.toContainText('Una persona del equipo');
	await expect(form.consent).not.toBeChecked();
	await expect(form.file).toHaveValue('');
	const [first, second] = await form.uploads();
	expect(second.key).toBe(first.key);
	expect(second).toMatchObject({ consent: 'yes', credentials: 'omit' });

	// Otra foto es otro envío: clave nueva y permiso otra vez.
	await form.file.setInputFiles(PHOTO);
	await form.consent.check();
	await form.send.click();
	await expect(form.note).toContainText('Foto recibida. Te respondemos');
	const uploads = await form.uploads();
	expect(uploads).toHaveLength(3);
	expect(uploads[2].key).not.toBe(first.key);
});

test('la cuota pide esperar y conserva la foto; una retirada se dice como tal', async ({ page }) => {
	const form = await mount(page, ['quota', 'revoked']);
	await form.file.setInputFiles(PHOTO);
	await form.consent.check();
	await form.send.click();
	await expect(form.note).toContainText('Espera unos minutos');
	await expect(form.note).not.toContainText('conexión');
	await expect(form.file).not.toHaveValue('');

	await form.send.click();
	await expect(form.note).toContainText('Retiraste el permiso');
	await expect(form.consent).not.toBeChecked();
	const [first, second] = await form.uploads();
	expect(second.key).toBe(first.key);
});

test('si el bot no puede atender, se dice y la foto sigue elegida', async ({ page }) => {
	const form = await mount(page, ['discarded']);
	await form.file.setInputFiles(PHOTO);
	await form.consent.check();
	await form.send.click();
	await expect(form.note).toContainText('Una persona del equipo atiende tu chat');
	await expect(form.file).not.toHaveValue('');
});
