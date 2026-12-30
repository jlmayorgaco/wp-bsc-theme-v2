const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../../..');
const css = ['tokens', 'inbox', 'composer'].map((name) => path.join(root, 'plugins/bsc-chat/assets/css/' + name + '.css'));
const script = path.join(root, 'plugins/bsc-chat/assets/js/composer.js');
const fixtures = JSON.parse(fs.readFileSync(path.join(root, 'tests/e2e/fixtures/chat/synthetic.json'), 'utf8'));

// Dos "ventanas" (A usuaria 7, B usuaria 8) comparten un servidor ficticio con versiones, claves de idempotencia y fallos programables.
async function mount(page, { caps = ['reply', 'notes', 'assign'] } = {}) {
	await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1"><div class="bsc-chat"><section class="bsc-chat__thread"><div class="bsc-chat__composer" data-a></div><div class="bsc-chat__composer" data-b></div></section></div>');
	for (const file of css) await page.addStyleTag({ path: file });
	await page.addScriptTag({ path: script });
	await page.evaluate(({ data, caps }) => {
		const waiting = data.ThreadPage.items[0];
		const second = { ...data.TakenThread, id: 'otro-hilo', display_name: 'Contacto Gamma', owner_id: 7, version: 2 };
		window.server = { threads: new Map([[waiting.id, { ...waiting }], [second.id, second]]), log: [], keys: new Map(), fail: [], seq: 0 };
		window.waitingId = waiting.id;
		window.secondId = second.id;
		window.fixtureReason = waiting.reason;
		const makeWindow = (selector, user) => {
			const prepare = (id, action, body) => {
				const key = 'k' + (++server.seq);
				return { key, send: async () => {
					server.log.push({ user, id, action, key, body });
					if (server.holdId === id && server.hold) await server.hold;
					const failure = server.fail.shift();
					if (failure === 'network') throw new TypeError('Failed to fetch');
					if (failure) throw Object.assign(new Error('x'), { status: failure });
					if (server.keys.has(key)) return server.keys.get(key);
					const thread = server.threads.get(id);
					let result;
					if (action === 'take') {
						if (thread.state !== 'waiting' || body.version !== thread.version) throw Object.assign(new Error('conflict'), { status: 409 });
						Object.assign(thread, { state: 'human', owner_id: user, version: thread.version + 1 });
						result = { ...thread };
					} else if (action === 'assign') { Object.assign(thread, { owner_id: body.assignee_id, version: thread.version + 1 }); result = { ...thread }; }
					else if (action === 'resume') { Object.assign(thread, { state: 'bot', owner_id: undefined, version: thread.version + 1 }); result = { ...thread }; }
					else if (action === 'resolve') { Object.assign(thread, { state: 'resolved', version: thread.version + 1 }); result = { ...thread }; }
					else result = { id: 'm' + server.seq, thread_id: id, kind: action === 'notes' ? 'note' : 'text', body: body.text };
					server.keys.set(key, result);
					return result;
				} };
			};
			const composer = new BscChat.Composer({
				root: document.querySelector(selector), userId: user,
				can: (cap) => caps.includes(cap), prepare, send: (command) => command.send(),
				reload: async (id) => ({ ...server.threads.get(id), ...(server.ownerName ? { owner_name: server.ownerName } : {}) }),
				onReauth: () => { window.reauth = (window.reauth || 0) + 1; },
				now: () => Date.parse('2026-12-17T14:12:00Z')
			});
			return composer;
		};
		window.A = makeWindow('[data-a]', 7);
		window.B = makeWindow('[data-b]', 8);
	}, { data: fixtures, caps });
}

const A = (page) => page.locator('[data-a]');
const B = (page) => page.locator('[data-b]');
const sent = (page, action) => page.evaluate((name) => server.log.filter((entry) => entry.action === name).length, action);

test('dos ventanas toman el chat: gana una y la otra ve al responsable', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => { server.ownerName = '<img src=x onerror=alert(1)>'; A.render({ ...server.threads.get(waitingId) }); B.render({ ...server.threads.get(waitingId) }); });
	await expect(A(page).getByText(await page.evaluate(() => fixtureReason))).toBeVisible();
	await expect(A(page).getByText('Bot en pausa · En espera')).toBeVisible();
	await expect(A(page).getByText('Esperando hace 12 min')).toBeVisible();
	await A(page).getByRole('button', { name: 'Tomar chat' }).click();
	await expect(A(page).getByRole('textbox', { name: 'Respuesta al cliente' })).toBeFocused();
	await expect(A(page).getByRole('status')).toHaveText('Chat tomado.');
	await B(page).getByRole('button', { name: 'Tomar chat' }).click();
	await expect(B(page).getByText(/Atiende <img src=x onerror=alert\(1\)>/)).toBeVisible();
	await expect(B(page).locator('img, textarea')).toHaveCount(0);
	await expect(B(page).getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
	await expect(B(page).getByRole('status')).toContainText('cambió de responsable');
	expect(await sent(page, 'messages')).toBe(0);
});

test('contrato real sin owner_name: la otra ventana ve «otra persona»', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => { A.render({ ...server.threads.get(waitingId) }); B.render({ ...server.threads.get(waitingId) }); });
	await A(page).getByRole('button', { name: 'Tomar chat' }).click();
	await expect(A(page).getByRole('status')).toHaveText('Chat tomado.');
	await B(page).getByRole('button', { name: 'Tomar chat' }).click();
	await expect(B(page).getByText('Atiende otra persona. Solo la persona asignada puede responder.')).toBeVisible();
	await expect(B(page).locator('textarea')).toHaveCount(0);
});

test('Enter no envía, notas y respuestas no se mezclan, un solo envío por doble clic', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	const box = A(page).getByRole('textbox');
	await A(page).getByRole('button', { name: 'Nota privada' }).click();
	await expect(A(page).locator('.bsc-chat__form--note')).toBeVisible();
	await A(page).getByRole('textbox', { name: 'Nota privada' }).fill('Primera');
	await A(page).getByRole('textbox', { name: 'Nota privada' }).press('Enter');
	await A(page).getByRole('textbox', { name: 'Nota privada' }).pressSequentially('segunda');
	await expect(box).toHaveValue('Primera\nsegunda');
	expect(await page.evaluate(() => server.log.length)).toBe(0);
	await A(page).getByRole('button', { name: 'Respuesta', exact: true }).click();
	await expect(A(page).getByRole('textbox', { name: 'Respuesta al cliente' })).toHaveValue('');
	await A(page).getByRole('textbox').fill('Hola');
	await A(page).getByRole('button', { name: 'Nota privada' }).click();
	await expect(A(page).getByRole('textbox', { name: 'Nota privada' })).toHaveValue('Primera\nsegunda');
	await A(page).getByRole('button', { name: 'Guardar nota privada' }).dblclick();
	await expect(A(page).getByRole('status')).toHaveText('Nota guardada.');
	expect(await sent(page, 'notes')).toBe(1);
	expect(await sent(page, 'messages')).toBe(0);
	await expect(A(page).getByRole('textbox', { name: 'Nota privada' })).toBeFocused();
	await expect(A(page).getByRole('textbox')).toHaveValue('');
	await A(page).getByRole('button', { name: 'Respuesta', exact: true }).click();
	await expect(A(page).getByRole('textbox')).toHaveValue('Hola');
	await A(page).getByRole('textbox').press('Control+Enter');
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	expect(await page.evaluate(() => server.log.filter((e) => e.action === 'messages').map((e) => e.body.text))).toEqual(['Hola']);
	// El texto pegado se muestra literal.
	await A(page).getByRole('textbox').fill('<b onclick=x>negrita</b>');
	await expect(A(page).locator('b')).toHaveCount(0);
});

test('el guard real impide dos envíos seguidos', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await A(page).getByRole('textbox').fill('Una sola vez');
	await page.evaluate(() => { server.holdId = secondId; server.hold = new Promise((resolve) => { window.release = resolve; }); A.submitText('reply', 'Una sola vez'); A.submitText('reply', 'Una sola vez'); });
	await expect.poll(() => sent(page, 'messages')).toBe(1);
	await page.evaluate(() => window.release());
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	expect(await sent(page, 'messages')).toBe(1);
});

test('envío en curso en un hilo no bloquea ni pinta en otro', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => { server.holdId = secondId; server.hold = new Promise((resolve) => { window.release = resolve; }); A.render({ ...server.threads.get(secondId) }); });
	await A(page).getByRole('button', { name: 'Nota privada' }).click();
	await A(page).getByRole('textbox').fill('Nota de Gamma');
	await A(page).getByRole('button', { name: 'Guardar nota privada' }).click();
	await expect(A(page).getByRole('status')).toHaveText('Procesando…');
	await page.evaluate(() => A.render({ ...server.threads.get(waitingId), state: 'human', owner_id: 7 }));
	await expect(A(page).getByRole('button', { name: 'Enviar respuesta' })).toBeEnabled();
	await A(page).getByRole('textbox').fill('Escribo en Alfa');
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	await A(page).getByRole('textbox').fill('Sigo en Alfa');
	await page.evaluate(() => window.release());
	await expect.poll(() => page.evaluate(() => server.keys.size)).toBe(2);
	// El resultado de Gamma no se pinta en Alfa ni deja botones bloqueados.
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	await expect(A(page).getByRole('textbox')).toHaveValue('Sigo en Alfa');
	await expect(A(page).getByRole('button', { name: 'Enviar respuesta' })).toBeEnabled();
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await A(page).getByRole('button', { name: 'Nota privada' }).click();
	await expect(A(page).getByRole('textbox')).toHaveValue('');
	await expect(A(page).getByRole('button', { name: 'Guardar nota privada' })).toBeEnabled();
});

test('cambiar de hilo no mezcla textos', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => { A.render({ ...server.threads.get(secondId) }); });
	await A(page).getByRole('textbox').fill('Para Gamma');
	await page.evaluate(() => A.render({ ...server.threads.get(waitingId), state: 'human', owner_id: 7 }));
	await expect(A(page).getByRole('textbox')).toHaveValue('');
	await A(page).getByRole('textbox').fill('Para Alfa');
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await expect(A(page).getByRole('textbox')).toHaveValue('Para Gamma');
	// Una actualización de versión del mismo hilo no borra lo que se escribe.
	await page.evaluate(() => A.render({ ...server.threads.get(secondId), version: 9 }));
	await expect(A(page).getByRole('textbox')).toHaveValue('Para Gamma');
});

test('error de red conserva borrador y clave; sesión caducada y permiso retirado', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await A(page).getByRole('textbox').fill('No perder');
	await page.evaluate(() => { server.fail = ['network']; });
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByText(/No se confirmó el envío/)).toBeVisible();
	await expect(A(page).getByRole('textbox')).toHaveValue('No perder');
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	const keys = await page.evaluate(() => server.log.map((e) => e.key));
	expect(keys).toHaveLength(2);
	expect(keys[0]).toBe(keys[1]);
	expect(await page.evaluate(() => [...server.keys.keys()].length)).toBe(1);
	// Tras un fallo de red, una versión nueva del hilo no cambia la clave del reintento.
	await A(page).getByRole('textbox').fill('Reintento con versión nueva');
	await page.evaluate(() => { server.fail = ['network']; });
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByText(/No se confirmó el envío/)).toBeVisible();
	await page.evaluate(() => A.render({ ...server.threads.get(secondId), version: 77 }));
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByRole('status')).toHaveText('Respuesta registrada.');
	const retry = await page.evaluate(() => server.log.filter((e) => e.body.text === 'Reintento con versión nueva'));
	expect(retry).toHaveLength(2);
	expect(retry[1].key).toBe(retry[0].key);
	expect(retry[1].body.version).toBe(retry[0].body.version);
	// Sesión caducada: exige reautenticación y conserva el borrador.
	await A(page).getByRole('textbox').fill('Sigo aquí');
	await page.evaluate(() => { server.fail = [401]; });
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByText(/Tu sesión caducó/)).toBeVisible();
	await expect(A(page).getByRole('textbox')).toHaveCount(0);
	await A(page).getByRole('button', { name: 'Iniciar sesión de nuevo' }).click();
	expect(await page.evaluate(() => window.reauth)).toBe(1);
	await page.evaluate(() => A.reauthenticated());
	await expect(A(page).getByRole('textbox')).toHaveValue('Sigo aquí');
	// Permiso retirado: se descartan los borradores de todos los hilos.
	await page.evaluate(() => { A.render({ ...server.threads.get(waitingId), state: 'human', owner_id: 7 }); });
	await A(page).getByRole('textbox').fill('Borrador de otro hilo');
	await page.evaluate(() => { A.render({ ...server.threads.get(secondId) }); server.fail = [403]; });
	await A(page).getByRole('button', { name: 'Enviar respuesta' }).click();
	await expect(A(page).getByText('Tu permiso para responder ya no está disponible.')).toBeVisible();
	await expect(A(page).locator('textarea, form')).toHaveCount(0);
	await page.evaluate(() => A.render({ ...server.threads.get(secondId), version: 20 }));
	await expect(A(page).getByRole('textbox')).toHaveValue('');
	await page.evaluate(() => A.render({ ...server.threads.get(waitingId), state: 'human', owner_id: 7, version: 21 }));
	await expect(A(page).getByRole('textbox')).toHaveValue('');
});

test('estados, reasignar, devolver y resolver, y permisos', async ({ page }) => {
	await mount(page);
	await page.evaluate(() => A.loading());
	await expect(A(page).getByText('Preparando respuesta…')).toBeVisible();
	await page.evaluate(() => A.empty());
	await expect(A(page).getByText('Selecciona una conversación para responder.')).toBeVisible();
	await page.evaluate(() => { window.retried = 0; A.error(() => { window.retried++; }); });
	await A(page).getByRole('button', { name: 'Reintentar' }).click();
	expect(await page.evaluate(() => window.retried)).toBe(1);
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await A(page).getByRole('button', { name: 'Reasignar' }).click();
	await A(page).getByRole('button', { name: 'Confirmar reasignación' }).click();
	await expect(A(page).getByText('Indica la asesora que recibirá la conversación.')).toBeVisible();
	await A(page).getByRole('button', { name: 'Cancelar' }).click();
	await expect(A(page).getByRole('button', { name: 'Reasignar' })).toBeFocused();
	await A(page).getByRole('button', { name: 'Reasignar' }).click();
	await A(page).getByRole('spinbutton', { name: 'Asesora responsable' }).fill('8');
	await A(page).getByRole('button', { name: 'Confirmar reasignación' }).click();
	await expect(A(page).getByText(/Solo la persona asignada puede responder/)).toBeVisible();
	await expect(A(page).locator('textarea')).toHaveCount(0);
	expect(await page.evaluate(() => server.log.at(-1).body)).toEqual({ version: 2, assignee_id: 8 });
	await page.evaluate(() => A.render({ ...server.threads.get(secondId), owner_id: 7, version: 3 }));
	await A(page).getByRole('button', { name: 'Devolver al bot' }).click();
	await A(page).getByRole('button', { name: 'Cancelar' }).click();
	expect(await sent(page, 'resume')).toBe(0);
	await A(page).getByRole('button', { name: 'Devolver al bot' }).click();
	await A(page).getByRole('button', { name: 'Confirmar' }).click();
	await expect(A(page).getByRole('button', { name: 'Tomar chat' })).toBeVisible();
	await page.evaluate(() => A.render({ ...server.threads.get(secondId), state: 'human', owner_id: 7, version: 9 }));
	await A(page).getByRole('button', { name: 'Resolver' }).click();
	await A(page).getByRole('button', { name: 'Confirmar' }).click();
	await expect(A(page).getByText('Conversación resuelta').first()).toBeVisible();
});

test('permisos limitados ocultan acciones', async ({ page }) => {
	await mount(page, { caps: ['reply'] });
	await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
	await expect(A(page).getByRole('button', { name: 'Nota privada' })).toHaveCount(0);
	await expect(A(page).getByRole('button', { name: 'Reasignar' })).toHaveCount(0);
	await expect(A(page).getByRole('button', { name: 'Resolver' })).toBeVisible();
	await page.evaluate(() => { A.can = () => false; A.render({ ...server.threads.get(waitingId) }); });
	await expect(A(page).getByRole('button', { name: 'Tomar chat' })).toHaveCount(0);
});

test('captura sintética de escritorio y móvil', async ({ page }, info) => {
	for (const width of [1366, 390]) {
		await page.setViewportSize({ width, height: 844 });
		await mount(page);
		await page.evaluate(() => { document.querySelector('[data-b]').hidden = true; A.render({ ...server.threads.get(waitingId) }); });
		await info.attach('espera-' + width, { body: await page.screenshot(), contentType: 'image/png' });
		await page.evaluate(() => A.render({ ...server.threads.get(secondId) }));
		await A(page).getByRole('button', { name: 'Nota privada' }).click();
		await A(page).getByRole('textbox').fill('Nota de ensayo');
		const sizes = await page.evaluate(() => [...document.querySelectorAll('[data-a] button')].map((b) => b.getBoundingClientRect().height));
		for (const height of sizes) expect(height).toBeGreaterThanOrEqual(44);
		expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
		await info.attach('nota-' + width, { body: await page.screenshot(), contentType: 'image/png' });
	}
});
