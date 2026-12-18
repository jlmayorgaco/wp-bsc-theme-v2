const { test, expect } = require('@playwright/test');
const path = require('node:path');
const scripts = path.resolve(__dirname, '../../../plugins/bsc-chat/assets/js');

async function mount(page) {
	await page.route('https://example.invalid/inbox', route => route.fulfill({
		contentType: 'text/html', body: '<main><h1>Bandeja de ensayo</h1><p role="status"></p><ul></ul></main>'
	}));
	await page.goto('https://example.invalid/inbox');
	for (const file of ['api.js', 'store.js', 'sync.js']) await page.addScriptTag({ path: path.join(scripts, file) });
	await page.evaluate(() => {
		window.store = new BscChat.Store();
		window.client = new BscChat.Client('/wp-json/bsc-chat/v1', 'test-nonce');
		window.sync = new BscChat.Sync(client, store);
	});
}

test('paginación, versiones y borradores aislados', async ({ page }, info) => {
	await mount(page);
	await page.evaluate(async () => {
		window.calls = [];
		window.fetch = async (url, options) => {
			calls.push({ url: String(url), headers: options.headers });
			const u = new URL(url);
			let data;
			if (u.pathname.endsWith('/changes')) data = { items: [], next_cursor: 'start' };
			else if (u.searchParams.has('cursor')) data = { items: [{ id: 'a', version: 1 }, { id: 'b', version: 1 }] };
			else data = { items: [{ id: 'a', version: 2, display_name: 'Ensayo A' }], next_cursor: 'page2' };
			return new Response(JSON.stringify(data));
		};
		await sync.poll();
		await sync.more();
		store.draft('a', 'note', 'Texto de prueba');
		store.subscribe(() => {
			document.querySelector('[role=status]').textContent = store.status;
			document.querySelector('ul').replaceChildren(...Array.from(store.threads.values(), t => {
				const li = document.createElement('li');
				li.textContent = t.display_name || 'Ensayo B';
				return li;
			}));
		});
		store.emit();
	});
	await expect(page.getByRole('listitem')).toHaveCount(2);
	expect(await page.evaluate(() => [store.threads.get('a').version, store.draft('a', 'reply'), calls[0].headers['X-WP-Nonce'], localStorage.length])).toEqual([2, '', 'test-nonce', 0]);
	for (const width of [1536, 390]) {
		await page.setViewportSize({ width, height: 800 });
		await info.attach('ui02-ensayo-' + width, { body: await page.screenshot(), contentType: 'image/png' });
	}
});

test('una lectura activa, cambio de equipo y permiso retirado', async ({ page }) => {
	await mount(page);
	const result = await page.evaluate(async () => {
		let finish;
		let count = 0;
		sync.client = {
			changes: () => { count++; return new Promise(resolve => { finish = resolve; }); },
			list: async () => ({ items: [{ id: 'old', version: 1 }] })
		};
		const pending = sync.poll();
		sync.poll();
		sync.switchTeam('nuevo');
		finish({ items: [], next_cursor: 'old' });
		await pending;
		sync.client.changes = async () => { throw Object.assign(new Error(), { status: 403 }); };
		store.draft('new', 'note', 'privado');
		await sync.poll();
		return [count, store.threads.size, store.drafts.size, store.status];
	});
	expect(result).toEqual([1, 0, 0, 'denied']);
});

test('reintento conserva clave y espera ante límite', async ({ page }) => {
	await mount(page);
	const result = await page.evaluate(async () => {
		const keys = [];
		window.fetch = async (url, options) => {
			keys.push(options.headers['Idempotency-Key']);
			return new Response('{}', { status: 429, headers: { 'Retry-After': '30' } });
		};
		const command = client.command('a', 'messages', { version: 1, text: 'Ensayo' });
		let error;
		for (let i = 0; i < 2; i++) {
			try { await command.send(); } catch (e) { error = e; }
		}
		sync.client = { changes: async () => { throw error; } };
		await sync.poll();
		return [keys[0] === keys[1], /^[0-9a-f-]{36}$/.test(keys[0]), sync.notBefore > Date.now() + 20000, store.status];
	});
	expect(result).toEqual([true, true, true, 'error']);
});

test('conflicto conserva borrador y pausa por visibilidad', async ({ page }) => {
	await mount(page);
	const result = await page.evaluate(async () => {
		store.draft('a', 'reply', 'Borrador');
		window.fetch = async () => new Response('{}', { status: 409 });
		try { await sync.send(client.command('a', 'messages', { version: 1, text: 'Borrador' })); } catch (error) {
			if (error.status === 409) store.merge([{ id: 'a', version: 2 }]);
		}
		Object.defineProperty(document, 'hidden', { configurable: true, value: true });
		let calls = 0;
		sync.client = { changes: async () => { calls++; return { items: [], next_cursor: 'x' }; }, list: async () => ({ items: [] }) };
		sync.start();
		await sync.poll();
		Object.defineProperty(document, 'hidden', { configurable: true, value: false });
		document.dispatchEvent(new Event('visibilitychange'));
		await sync.poll();
		sync.stop();
		return [store.draft('a', 'reply'), calls];
	});
	expect(result).toEqual(['Borrador', 1]);
});

test('recupera la carga inicial, conserva el borrador en conflicto y elimina datos al retirar un hilo', async ({ page }) => {
	await mount(page);
	const result = await page.evaluate(async () => {
		let lists = 0;
		const states = [];
		store.subscribe(() => states.push(store.status));
		client.changes = async cursor => cursor
			? { items: [{ entity: 'remove', thread_id: 'a', cursor: 'next' }] }
			: { items: [], next_cursor: 'start' };
		client.list = async () => {
			if (++lists === 1) throw new Error('Temporal');
			return { items: [{ id: 'a', version: 2 }] };
		};
		await sync.poll();
		const initial = [store.status, store.cursor];
		await sync.poll();
		store.draft('a', 'reply', 'Hola');
		const changes = client.changes;
		client.changes = async () => { throw Object.assign(new Error(), { status: 409 }); };
		await sync.poll();
		const conflict = [store.status, store.draft('a', 'reply')];
		client.changes = changes;
		await sync.poll();
		store.selected = 'a';
		store.acceptHistory('a', { items: [{ id: 'mensaje' }] });
		await sync.poll();
		return [initial, conflict, states.includes('loading'), store.status, store.cursor,
			store.history.size, store.selected, store.drafts.size, store.threads.size];
	});
	expect(result).toEqual([['error', null], ['conflict', 'Hola'], true, 'ready', 'next', 0, null, 0, 0]);
});

test('impide reintentos en otro equipo y respeta la espera en envíos', async ({ page }) => {
	await mount(page);
	const result = await page.evaluate(async () => {
		let count = 0;
		window.fetch = async () => {
			count++;
			return new Response('{}', { status: 429, headers: { 'Retry-After': '25' } });
		};
		const cmd = client.command('a', 'messages', { version: 5, text: 'Hola' });
		for (let i = 0; i < 2; i++) await sync.send(cmd).catch(() => {});
		sync.switchTeam('otros');
		const stale = await sync.send(cmd).catch(error => error.name);
		const invalid = await client.get('..').catch(error => error.message);
		return [count, stale, invalid];
	});
	expect(result).toEqual([1, 'AbortError', 'Ruta no permitida.']);
});
