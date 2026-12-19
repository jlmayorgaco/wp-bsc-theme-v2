const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../../..');
const css = ['tokens', 'inbox', 'composer', 'responsive'].map((name) => path.join(root, 'plugins/bsc-chat/assets/css/' + name + '.css'));
// UI06_NAV_SCRIPT permite ejecutar la spec contra una copia mutada fuera del repositorio.
const script = process.env.UI06_NAV_SCRIPT || path.join(root, 'plugins/bsc-chat/assets/js/navigation.js');
const fixtures = JSON.parse(fs.readFileSync(path.join(root, 'tests/e2e/fixtures/chat/synthetic.json'), 'utf8'));
const threads = fixtures.ThreadPage.items;
const URL = 'https://chat.test/wp-admin/admin.php?page=bsc-chat-inbox';

// Misma estructura que views/inbox.php, con datos sintéticos y sin red.
const html = `<meta name="viewport" content="width=device-width, initial-scale=1">
<div class="bsc-chat" data-mode="live">
<div class="bsc-chat__workspace" data-view="list">
<section class="bsc-chat__list" aria-label="Lista de conversaciones">
<div class="bsc-chat__list-head"><h1>Conversaciones</h1><label><span class="bsc-chat__sr">Buscar conversación</span><input type="search" data-search></label></div>
<div class="bsc-chat__rows" data-rows></div></section>
<section class="bsc-chat__thread" aria-label="Conversación" data-thread>
<div class="bsc-chat__thread-head" data-thread-head><h2 tabindex="-1" data-thread-title>Selecciona una conversación</h2></div>
<div class="bsc-chat__history" data-history></div>
<div class="bsc-chat__composer" data-composer><form class="bsc-chat__form"><textarea aria-label="Respuesta al cliente"></textarea><button class="bsc-chat__button" type="submit">Enviar</button></form></div></section>
<aside class="bsc-chat__detail" aria-label="Detalle de la conversación" data-detail>
<h2 tabindex="-1" data-detail-title>Detalle</h2><div data-detail-body></div></aside>
</div></div>`;

async function mount(page, width = 390, height = 844, { reload = false } = {}) {
	await page.setViewportSize({ width, height });
	if (!reload) await page.route('https://chat.test/**', (route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><html lang="es"><body></body></html>' }));
	if (reload) await page.reload(); else await page.goto(URL);
	await page.evaluate((markup) => { document.body.innerHTML = markup; }, html);
	for (const file of css) await page.addStyleTag({ path: file });
	await page.addStyleTag({ content: 'body { margin: 0; }' });
	await page.addScriptTag({ path: script });
	await page.evaluate(({ items }) => {
		const rows = document.querySelector('[data-rows]');
		const history = document.querySelector('[data-history]');
		// Lista y chat largos para comprobar la posición de desplazamiento.
		for (let i = 0; i < 40; i++) {
			const row = document.createElement('button');
			row.type = 'button';
			row.className = 'bsc-chat__row';
			row.dataset.id = i < items.length ? items[i].id : 'fila-' + i;
			row.textContent = (i < items.length ? items[i].display_name : 'Contacto ' + i);
			rows.append(row);
			const message = document.createElement('p');
			message.textContent = 'Mensaje de prueba ' + i;
			message.style.cssText = 'min-height:48px';
			history.append(message);
		}
		window.changes = [];
		window.nav = new BscChat.Navigation({
			root: document.querySelector('.bsc-chat'),
			workspace: document.querySelector('.bsc-chat__workspace'),
			onChange: (view, mode) => window.changes.push(view + ':' + mode)
		});
		// Como app.js: cada redibujado reemplaza cabecera y bolsa con controles nuevos (mismos data-nav-control).
		const control = (text, kind, action, extra) => {
			const node = document.createElement('button');
			node.type = 'button';
			node.className = 'bsc-chat__button bsc-chat__button--secondary ' + extra;
			node.dataset.navControl = kind;
			node.textContent = text;
			node.addEventListener('click', action);
			return node;
		};
		window.drawHead = () => {
			const title = document.createElement('h2');
			title.tabIndex = -1;
			title.dataset.threadTitle = '';
			title.textContent = window.currentTitle || 'Selecciona una conversación';
			document.querySelector('[data-thread-head]').replaceChildren(control('← Volver', 'back', () => nav.back(), 'bsc-chat__back'), title, control('Bolsa', 'bag', () => nav.show('detail'), 'bsc-chat__bag'));
		};
		window.drawDetail = () => {
			document.querySelector('[data-detail-body]').replaceChildren(control('← Volver al chat', 'detail-back', () => nav.back(), 'bsc-chat__back'), Object.assign(document.createElement('p'), { textContent: 'Bolsa de prueba' }));
		};
		drawHead();
		drawDetail();
		rows.addEventListener('click', (event) => {
			const row = event.target.closest('[data-id]');
			if (row) { window.currentTitle = row.textContent; drawHead(); nav.show('chat'); }
		});
	}, { items: threads });
}

const view = (page) => page.locator('.bsc-chat__workspace').getAttribute('data-view');
const visible = (page) => page.evaluate(() => ['list', 'thread', 'detail'].map((name) => {
	const node = document.querySelector('.bsc-chat__' + name);
	return getComputedStyle(node).display !== 'none' ? name : null;
}).filter(Boolean));
// Como la app cuando redibuja un panel con un estado transitorio (cargando): el contenedor se vacía y se mide con el panel
// visible un instante. El navegador recorta el desplazamiento a 0 (no basta con vaciarlo oculto: Chromium lo recuerda);
// solo la restauración de Navigation lo devuelve al volver.
const rebuild = (page, selector) => page.locator(selector).evaluate((node) => {
	const children = Array.from(node.childNodes);
	const panel = node.closest('.bsc-chat__list, .bsc-chat__thread, .bsc-chat__detail');
	node.replaceChildren();
	panel.style.setProperty('display', 'flex', 'important');
	void node.offsetHeight;
	panel.style.removeProperty('display');
	node.replaceChildren(...children);
});
const row = (page, name) => page.locator('[data-rows] [data-id]', { hasText: name });

for (const width of [320, 390, 412, 768, 1024]) {
	test(`lista → chat → bolsa → atrás a ${width} px restaura foco, posición y borrador`, async ({ page }) => {
		await mount(page, width, 800);
		const phone = width <= 760;
		const first = row(page, threads[0].display_name);
		await page.locator('[data-rows]').evaluate((node) => { node.scrollTop = 140; });
		const listTop = await page.locator('[data-rows]').evaluate((node) => node.scrollTop);
		expect(listTop).toBeGreaterThan(0);
		// Sin desplazar la lista: la fila queda enfocada y fuera de vista.
		await first.evaluate((node) => { node.focus({ preventScroll: true }); node.click(); });
		expect(await view(page)).toBe('chat');
		expect(await visible(page)).toEqual(phone ? ['thread'] : ['list', 'thread']);
		if (phone) await rebuild(page, '[data-rows]');
		await page.locator('[data-history]').evaluate((node) => { node.scrollTop = 200; });
		const area = page.getByRole('textbox', { name: 'Respuesta al cliente' });
		await area.fill('Borrador sin enviar');
		await page.getByRole('button', { name: 'Bolsa' }).click();
		expect(await view(page)).toBe('detail');
		expect(await visible(page)).toEqual(phone ? ['detail'] : ['list', 'detail']);
		await rebuild(page, '[data-history]');
		await expect(page.getByRole('button', { name: '← Volver al chat' })).toBeVisible();
		await page.getByRole('button', { name: '← Volver al chat' }).click();
		expect(await view(page)).toBe('chat');
		await expect(area).toHaveValue('Borrador sin enviar');
		// El foco vuelve al control que abrió la bolsa.
		await expect(page.getByRole('button', { name: 'Bolsa' })).toBeFocused();
		expect(await page.locator('[data-history]').evaluate((node) => node.scrollTop)).toBe(200);
		if (phone) {
			await page.getByRole('button', { name: '← Volver', exact: true }).click();
			expect(await view(page)).toBe('list');
			await expect(first).toBeFocused();
			expect(await page.locator('[data-rows]').evaluate((node) => node.scrollTop)).toBe(listTop);
			await first.click();
			// Segundo ingreso: el borrador sigue en el DOM del compositor.
			expect(await area.inputValue()).toBe('Borrador sin enviar');
		} else {
			expect(await page.getByRole('button', { name: '← Volver', exact: true }).isVisible()).toBe(false);
		}
	});
}

test('redibujar cabecera, bolsa y filas mientras se navega: el foco vuelve al control equivalente nuevo', async ({ page }) => {
	await mount(page, 390);
	await row(page, threads[0].display_name).click();
	await page.getByRole('button', { name: 'Bolsa' }).click();
	expect(await view(page)).toBe('detail');
	await page.evaluate(() => {
		window.oldBag = document.querySelector('[data-nav-control=bag]');
		drawHead();
		drawDetail();
	});
	expect(await page.evaluate(() => oldBag.isConnected)).toBe(false);
	await page.getByRole('button', { name: '← Volver al chat' }).click();
	expect(await view(page)).toBe('chat');
	await expect(page.locator('[data-nav-control=bag]')).toBeFocused();
	expect(await page.evaluate(() => document.activeElement !== oldBag)).toBe(true);
	// Misma comprobación al volver a la lista con las filas reemplazadas por nodos nuevos.
	await page.evaluate(() => {
		const rows = document.querySelector('[data-rows]');
		window.oldRow = rows.querySelector('[data-id]');
		rows.replaceChildren(...Array.from(rows.children).map((node) => node.cloneNode(true)));
		drawHead();
	});
	await page.getByRole('button', { name: '← Volver', exact: true }).click();
	expect(await view(page)).toBe('list');
	await expect(page.locator('[data-rows] [data-id]').first()).toBeFocused();
	expect(await page.evaluate(() => document.activeElement !== oldRow && document.activeElement.dataset.id === oldRow.dataset.id)).toBe(true);
});

test('recargar estando en la bolsa: Atrás no abre un chat sin datos', async ({ page }) => {
	await mount(page, 390);
	await row(page, threads[0].display_name).click();
	await page.getByRole('button', { name: 'Bolsa' }).click();
	expect(await page.evaluate(() => history.state.d)).toBe(2);
	await mount(page, 390, 844, { reload: true });
	expect(await view(page)).toBe('list');
	await page.goBack();
	await expect.poll(() => page.evaluate(() => history.state && history.state.d)).toBe(0);
	expect(await view(page)).toBe('list');
	expect(await visible(page)).toEqual(['list']);
});

for (const [width, mode, panels] of [[800, 'phone', ['list']], [801, 'tablet', ['list', 'thread']], [1160, 'tablet', ['list', 'thread']], [1161, 'desktop', ['list', 'thread', 'detail']]]) {
	test(`relleno de 20 px por lado a ${width} px: JS y CSS miden el ancho de contenido`, async ({ page }) => {
		await mount(page, 1366);
		await page.addStyleTag({ content: '.bsc-chat { padding-inline: 20px !important; }' });
		await page.setViewportSize({ width, height: 800 });
		await expect.poll(() => page.evaluate(() => nav.mode)).toBe(mode);
		expect(await visible(page)).toEqual(panels);
	});
}

test('límites 760/761 y 1120/1121 y escritorio con tres paneles', async ({ page }) => {
	await mount(page, 760);
	expect(await page.evaluate(() => nav.mode)).toBe('phone');
	expect(await visible(page)).toEqual(['list']);
	for (const [width, mode, panels] of [[761, 'tablet', ['list', 'thread']], [1120, 'tablet', ['list', 'thread']], [1121, 'desktop', ['list', 'thread', 'detail']], [1366, 'desktop', ['list', 'thread', 'detail']]]) {
		await page.setViewportSize({ width, height: 800 });
		await expect.poll(() => page.evaluate(() => nav.mode)).toBe(mode);
		expect(await visible(page)).toEqual(panels);
	}
	// Con tres paneles no hay Volver ni Bolsa, y navegar no toca el historial.
	await expect(page.getByRole('button', { name: 'Bolsa' })).toBeHidden();
	const before = await page.evaluate(() => history.length);
	await row(page, threads[0].display_name).click();
	expect(await page.evaluate(() => history.length)).toBe(before);
	expect(await visible(page)).toEqual(['list', 'thread', 'detail']);
});

test('cambio de orientación conserva la vista y el modo se recalcula', async ({ page }) => {
	await mount(page, 390, 844);
	await row(page, threads[0].display_name).click();
	await page.getByRole('textbox', { name: 'Respuesta al cliente' }).fill('Texto');
	await page.setViewportSize({ width: 844, height: 390 });
	await expect.poll(() => page.evaluate(() => nav.mode)).toBe('tablet');
	expect(await view(page)).toBe('chat');
	await expect(page.getByRole('button', { name: 'Enviar' })).toBeInViewport();
	await page.setViewportSize({ width: 390, height: 844 });
	await expect.poll(() => page.evaluate(() => nav.mode)).toBe('phone');
	await expect(page.getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveValue('Texto');
});

test('el botón atrás del navegador sube un nivel y el historial no guarda datos del cliente', async ({ page }) => {
	await mount(page, 390);
	await row(page, threads[0].display_name).click();
	await page.getByRole('button', { name: 'Bolsa' }).click();
	const snapshot = await page.evaluate(() => ({ state: history.state, url: location.href }));
	expect(Object.keys(snapshot.state).sort()).toEqual(['bscChat', 'd', 'n']);
	expect(JSON.stringify(snapshot)).not.toContain(threads[0].display_name);
	expect(snapshot.url).toBe(URL);
	await page.goBack();
	await expect.poll(() => view(page)).toBe('chat');
	await page.goBack();
	await expect.poll(() => view(page)).toBe('list');
	await expect(row(page, threads[0].display_name)).toBeFocused();
	// Adverso: estado ajeno o inventado no cambia la vista.
	await page.evaluate(() => { window.dispatchEvent(new PopStateEvent('popstate', { state: { bscChat: 'otra' } })); window.dispatchEvent(new PopStateEvent('popstate', { state: null })); });
	expect(await view(page)).toBe('list');
	expect(await page.evaluate(() => { nav.show('inexistente'); return nav.view; })).toBe('list');
	await page.evaluate(() => { nav.back(); });
	expect(await view(page)).toBe('list');
});

test('Volver con el botón y con historial llegan al mismo lugar (Atrás desde la bolsa)', async ({ page }) => {
	await mount(page, 390);
	await row(page, threads[0].display_name).click();
	await page.getByRole('button', { name: 'Bolsa' }).click();
	await page.getByRole('button', { name: '← Volver al chat' }).click();
	await expect.poll(() => view(page)).toBe('chat');
	await page.getByRole('button', { name: '← Volver', exact: true }).click();
	await expect.poll(() => view(page)).toBe('list');
	expect(await page.evaluate(() => history.state.d)).toBe(0);
});

for (const [width, height] of [[320, 568], [390, 844], [412, 915]]) {
	test(`teclado abierto a ${width}x${height}: Enviar sigue visible y accesible`, async ({ page }) => {
		await mount(page, width, height);
		await row(page, threads[0].display_name).click();
		// Visual viewport simulado: el teclado ocupa 300 px (o la mitad de la pantalla si es baja).
		const keyboard = Math.min(300, Math.floor(height / 2));
		await page.evaluate((px) => {
			const target = new EventTarget();
			target.height = innerHeight - px;
			target.offsetTop = 0;
			window.fakeViewport = target;
			nav.viewport?.removeEventListener('resize', nav.onViewport);
			nav.viewport = target;
			target.addEventListener('resize', nav.onViewport);
			target.dispatchEvent(new Event('resize'));
		}, keyboard);
		await page.getByRole('textbox', { name: 'Respuesta al cliente' }).focus();
		await expect(page.locator('.bsc-chat')).toHaveAttribute('data-keyboard', 'open');
		await expect(page.locator('.bsc-chat')).toHaveCSS('--bsc-keyboard', keyboard + 'px');
		const send = page.getByRole('button', { name: 'Enviar' });
		const box = await send.boundingBox();
		expect(box.y + box.height).toBeLessThanOrEqual(height - keyboard + 1);
		expect(box.y).toBeGreaterThanOrEqual(0);
		expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
		// Texto ampliado: Enviar sigue dentro del área útil.
		await page.addStyleTag({ content: '.bsc-chat button, .bsc-chat textarea { font-size: 32px !important; }' });
		const large = await send.boundingBox();
		expect(large.y + large.height).toBeLessThanOrEqual(height - keyboard + 1);
		expect(large.y).toBeGreaterThanOrEqual(0);
		// Al cerrar el teclado la reserva vuelve a cero.
		await page.evaluate(() => { fakeViewport.height = innerHeight; fakeViewport.dispatchEvent(new Event('resize')); });
		await expect(page.locator('.bsc-chat')).toHaveAttribute('data-keyboard', 'closed');
	});
}

test('barra del navegador (menos de 80 px) no se trata como teclado', async ({ page }) => {
	await mount(page, 390, 844);
	await page.evaluate(() => {
		const target = new EventTarget();
		target.height = innerHeight - 60;
		target.offsetTop = 0;
		nav.viewport = target;
		target.addEventListener('resize', nav.onViewport);
		target.dispatchEvent(new Event('resize'));
	});
	await expect(page.locator('.bsc-chat')).toHaveAttribute('data-keyboard', 'closed');
});

test('estados: carga, vacío, error recuperable, éxito y permiso retirado', async ({ page }) => {
	await mount(page, 390);
	const rows = page.locator('[data-rows]');
	const draw = (state) => page.evaluate((name) => {
		const target = document.querySelector('[data-rows]');
		target.replaceChildren();
		const message = (text) => { const p = document.createElement('p'); p.className = 'bsc-chat__empty'; p.textContent = text; target.append(p); };
		if (name === 'loading') message('Cargando conversaciones…');
		if (name === 'empty') message('No hay conversaciones.');
		if (name === 'error') {
			message('No se pudo cargar la lista.');
			const retry = document.createElement('button');
			retry.type = 'button';
			retry.className = 'bsc-chat__button';
			retry.textContent = 'Reintentar';
			retry.addEventListener('click', () => { window.retried = (window.retried || 0) + 1; });
			target.append(retry);
		}
	}, state);
	await draw('loading');
	await expect(rows).toContainText('Cargando conversaciones');
	await draw('empty');
	await expect(rows).toContainText('No hay conversaciones.');
	await draw('error');
	const retry = page.getByRole('button', { name: 'Reintentar' });
	await page.keyboard.press('Tab');
	await retry.focus();
	await expect(retry).toBeFocused();
	expect(await retry.evaluate((node) => getComputedStyle(node).outlineStyle)).not.toBe('none');
	await retry.press('Enter');
	expect(await page.evaluate(() => window.retried)).toBe(1);
	// Éxito: la lista vuelve y el recorrido funciona tras el error.
	await page.evaluate(() => {
		const target = document.querySelector('[data-rows]');
		const item = document.createElement('button');
		item.type = 'button';
		item.dataset.id = 'ok';
		item.textContent = 'Contacto Éxito';
		item.addEventListener('click', () => nav.show('chat'));
		target.replaceChildren(item);
	});
	await page.getByRole('button', { name: 'Contacto Éxito' }).click();
	expect(await view(page)).toBe('chat');
	// Permiso retirado: se destruye la navegación y no quedan escuchas ni datos retenidos.
	await page.evaluate(() => { nav.destroy(); document.querySelector('.bsc-chat__workspace').replaceChildren(Object.assign(document.createElement('p'), { textContent: 'Tu permiso ya no está disponible.' })); });
	await page.evaluate(() => { window.dispatchEvent(new PopStateEvent('popstate', { state: { bscChat: 'list', d: 0 } })); });
	expect(await page.evaluate(() => nav.view)).toBe('chat');
	expect(await page.evaluate(() => nav.snapshots.size)).toBe(0);
	await expect(page.getByText('Tu permiso ya no está disponible.')).toBeVisible();
});

test('foco visible y nombres accesibles en Volver y Bolsa', async ({ page }) => {
	await mount(page, 390);
	await row(page, threads[0].display_name).click();
	for (const name of ['← Volver', 'Bolsa']) {
		const control = page.getByRole('button', { name, exact: true });
		await control.focus();
		await page.keyboard.press('Shift+Tab');
		await page.keyboard.press('Tab');
		await expect(control).toBeFocused();
		expect(await control.evaluate((node) => getComputedStyle(node).outlineStyle)).not.toBe('none');
		const box = await control.boundingBox();
		expect(box.width).toBeGreaterThanOrEqual(44);
		expect(box.height).toBeGreaterThanOrEqual(44);
	}
});

test('captura sintética de escritorio y móvil', async ({ page }, testInfo) => {
	await mount(page, 1366, 800);
	await row(page, threads[0].display_name).click();
	await testInfo.attach('escritorio-1366', { body: await page.screenshot(), contentType: 'image/png' });
	await page.setViewportSize({ width: 390, height: 844 });
	await expect.poll(() => page.evaluate(() => nav.mode)).toBe('phone');
	await testInfo.attach('movil-390', { body: await page.screenshot(), contentType: 'image/png' });
	expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
});
