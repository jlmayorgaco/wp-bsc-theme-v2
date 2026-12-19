(() => {
	'use strict';

	const root = document.querySelector('.bsc-chat');
	if (!root) return;
	const find = (selector) => root.querySelector(selector);
	let caps = new Set(JSON.parse(root.dataset.capabilities || '[]'));
	if (!caps.has('bsc_chat_read')) return;
	const can = (cap) => caps.has('bsc_chat_' + cap);
	const workspace = find('.bsc-chat__workspace');
	const rows = find('[data-rows]');
	const history = find('[data-history]');
	const head = find('[data-thread-head]');
	const composer = find('[data-composer]');
	const detail = find('[data-detail-body]');
	const search = find('[data-search]');
	const channel = find('[data-channel]');
	const announce = (message) => { find('[data-status]').textContent = message; };
	const menuToggle = find('[data-menu-toggle]');
	menuToggle.addEventListener('click', () => {
		const expanded = menuToggle.getAttribute('aria-expanded') === 'true';
		menuToggle.setAttribute('aria-expanded', String(!expanded));
	});
	root.addEventListener('keydown', (event) => {
		if (event.key === 'Escape' && menuToggle.getAttribute('aria-expanded') === 'true') {
			menuToggle.setAttribute('aria-expanded', 'false');
			menuToggle.focus();
		}
	});
	const el = (tag, cls, text) => {
		const node = document.createElement(tag);
		if (cls) node.className = cls;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const button = (text, action, secondary = false) => {
		const node = el('button', 'bsc-chat__button' + (secondary ? ' bsc-chat__button--secondary' : ''), text);
		node.type = 'button';
		node.addEventListener('click', action);
		return node;
	};
	const channelName = (value) => ({ whatsapp: 'WhatsApp', instagram: 'Instagram' })[value] || 'Otro canal';
	const samplePhotos = root.dataset.mode === 'simulation' ? JSON.parse(root.dataset.samplePhotos || '{}') : {};
	function sampleImage(key) {
		const source = samplePhotos[key];
		if (typeof source !== 'string' || !source.startsWith('data:image/webp;base64,')) return null;
		const image = el('img');
		image.src = source;
		image.alt = '';
		return image;
	}
	const avatar = (thread) => {
		const node = el('span', 'bsc-chat__avatar', (thread.display_name || 'Cliente').split(/\s+/).slice(0, 2).map((part) => part[0]).join(''));
		node.setAttribute('aria-hidden', 'true');
		const photo = sampleImage(thread.id);
		if (photo) node.replaceChildren(photo);
		const icon = thread.channel === 'whatsapp' || thread.channel === 'instagram' ? find('[data-channel-icon="' + thread.channel + '"]') : null;
		if (icon) {
			const badge = el('span', 'bsc-chat__badge bsc-chat__badge--' + thread.channel);
			badge.append(icon.content.cloneNode(true));
			node.append(badge);
		}
		return node;
	};
	const state = { threads: [], selected: null, revision: 0, cart: null, drafts: new Map(), mode: 'reply', busy: false, demo: false, controller: null, generation: 0, expired: false, sessionLost: false, pending: new Map() };

	// La simulación solo se crea después de una acción explícita en modo simulado.
	function makeDemo() {
		const names = ['Sofía Ríos', 'Daniela Torres', 'María José Gil', 'Camila Vélez', 'Isabel López', 'Valentina Parra', 'Mateo García', 'Andrea Luna'];
		const previews = ['¿Me ayuda una asesora?', '¿Pueden cambiar la dirección?', '¡Perfecto! Ya hice el pago.', '¿Y cuánto tarda en llegar a Cali?', '¿Todavía tienen el de 100 ml?', 'Estoy buscando un protector solar', 'Gracias, quedo pendiente.', 'Gracias por la ayuda.'];
		const states = ['waiting', 'waiting', 'human', 'human', 'bot', 'bot', 'bot', 'resolved'];
		const threads = names.map((name, index) => ({
			id: 'demo-' + index, display_name: name, channel: index % 2 === 1 ? 'instagram' : 'whatsapp',
			state: states[index], version: 1, owner_id: states[index] === 'human' ? Number(root.dataset.user) : undefined,
			preview: previews[index], unread: index < 2 ? 1 : 0,
			last_at: '2026-12-17T' + ['15:24', '15:27', '15:26', '15:20', '15:17', '15:12', '14:54', '14:20'][index] + ':00Z',
			waiting_since: '2026-12-17T15:18:00Z', reason: index === 0 ? 'Pidió una asesora' : index === 1 ? 'Cambio de dirección' : ''
		}));
		const messages = new Map(threads.map((thread, index) => [thread.id, index === 0 ? [
			{ author: 'customer', body: '¡Hola! Vi el aceite de centella. ¿Con qué lo puedo combinar?', at: '2026-12-17T15:18:00Z' },
			{ author: 'bot', body: '¡Hola, Sofía! Después del aceite va la espuma. ¿Te muestro los dos?', at: '2026-12-17T15:19:00Z' },
			{ author: 'customer', body: 'Sí, porfa. ¿Cuánto cuestan juntos?', at: '2026-12-17T15:20:00Z' },
			{ author: 'bot', body: 'Aceite $99.900 y espuma $69.900. El envío depende de tu ciudad.', at: '2026-12-17T15:21:00Z' },
			{ author: 'customer', body: 'Tengo $150.000 de presupuesto. ¿Me ayuda una asesora?', at: '2026-12-17T15:24:00Z' }
		] : [{ author: 'customer', body: previews[index], at: thread.last_at }]]));
		return {
			async list() { return { items: threads.map((thread) => ({ ...thread })) }; },
			async get(id) { return { ...threads.find((thread) => thread.id === id) }; },
			async messages(id) { return { items: [...messages.get(id)] }; },
			async cart(id) {
				return { thread_id: id, subtotal_cents: id === 'demo-0' ? 16980000 : 0, lines: id === 'demo-0' ? [
					{ label: 'Centella Light Cleansing Oil', quantity: 1, unit_cents: 9990000, sku: 'SKIN1004', sample: 'oil', variant: '200 ml' },
					{ label: 'Centella Ampoule Foam', quantity: 1, unit_cents: 6990000, sku: 'SKIN1004', sample: 'foam', variant: '125 ml' }
				] : [] };
			},
			prepare(id, action, body, key) { return { send: () => this.command(id, action, body) }; },
			send(command) { return command.send(); },
			async command(id, action, body) {
				const thread = threads.find((item) => item.id === id);
				if (action === 'take') {
					if (thread.state !== 'waiting' && thread.state !== 'bot') throw Object.assign(new Error('El chat ya está asignado.'), { status: 409 });
					thread.state = 'human';
					thread.unread = 0;
					thread.owner_id = Number(root.dataset.user);
				} else if (action === 'messages' || action === 'notes') {
					const message = { author: 'agent', actor_name: 'BSC', body: body.text, at: new Date().toISOString(), delivery: action === 'notes' ? 'internal' : 'queued' };
					if (action === 'messages') messages.get(id).push(message);
					thread.preview = action === 'messages' ? body.text : thread.preview;
					thread.version++;
					return message;
				}
				thread.version++;
				return { ...thread };
			}
		};
	}

	const { InboxList, ThreadHistory, Client, Store, Sync, Navigation } = window.BscChat;
	// Recorrido lista → chat → bolsa con historial del navegador (solo móvil y tableta; ver navigation.js).
	// Sin navigation.js (pantallas que montan solo parte de los recursos) se cambia de vista sin historial.
	const nav = Navigation ? new Navigation({ root, workspace }) : {
		show: (view) => { workspace.dataset.view = view; },
		back: () => {
			const fromDetail = workspace.dataset.view === 'detail';
			workspace.dataset.view = fromDetail ? 'chat' : 'list';
			(fromDetail ? head.querySelector('.bsc-chat__bag') : rows.querySelector('[data-id="' + CSS.escape(state.selected?.id || '') + '"]'))?.focus();
		},
		destroy: () => {}
	};
	const list = new InboxList({
		root, rows, search, channel, avatar, openThread,
		userId: Number(root.dataset.user), canTeam: can('assign')
	});
	const timeline = new ThreadHistory({
		root, history, sampleImage, onRevoke: denied,
		loadBefore: (id, cursor, signal) => {
			const before = Number(cursor);
			if (!Number.isSafeInteger(before) || before < 1) throw new Error('Secuencia inválida.');
			return client.messages(id, before, signal);
		},
		markRead: async (id, sequence) => {
			if (state.demo) return;
			await adapter.command(id, 'read', { sequence });
		}
	});
	const store = new Store();
	let client, sync, adapter, unsubscribe, banner;
	function start() {
		client = new Client(root.dataset.rest, root.dataset.nonce);
		// Distingue sesión caducada (401) de permiso retirado (403) antes de que Sync cierre la tienda como «denied».
		const request = client.request.bind(client);
		client.request = async (...args) => {
			try { return await request(...args); } catch (error) {
				if (error?.status === 401) state.expired = true;
				else if (error?.status === 403) state.expired = false;
				throw error;
			}
		};
		sync = new Sync(client, store);
		adapter = {
			get: (id, signal) => client.get(id, signal),
			messages: (id, signal) => client.messages(id, null, signal),
			cart: (id, signal) => client.request('threads/' + encodeURIComponent(id) + '/cart', { signal }),
			prepare: (id, action, body, key) => client.command(id, action, body, key),
			send: (command) => sync.send(command),
			command: (id, action, body) => sync.send(client.command(id, action, body))
		};
		unsubscribe = store.subscribe(refresh);
		list.loading();
		sync.start();
	}
	// 401: la sesión caducó y los borradores se conservan. 403: el permiso se retiró y se descartan.
	function denied() { return state.expired ? expire() : revoke(); }
	function loginUrl() {
		const url = new URL('../wp-login.php', find('.bsc-chat__brand').href);
		url.searchParams.set('redirect_to', location.href);
		return url.href;
	}
	function expire() {
		if (state.revoked || state.sessionLost) return;
		state.sessionLost = true;
		// Un hilo cuya apertura no terminó se relanza al reconectar.
		state.reopen = state.opening || null;
		state.opening = null;
		unsubscribe?.();
		sync?.stop();
		client?.invalidate();
		state.controller?.abort();
		state.generation++;
		banner = el('div', 'bsc-chat__session');
		banner.append(el('p', '', 'Tu sesión caducó. Vuelve a iniciar sesión para continuar. Tus borradores siguen en esta pantalla.'));
		const login = button('Iniciar sesión de nuevo', () => {
			window.open(loginUrl(), '_blank', 'noopener,noreferrer');
			if (!banner.querySelector('[data-session-check]')) {
				const check = button('Ya inicié sesión', reconnect, true);
				check.dataset.sessionCheck = '';
				banner.append(check);
				window.addEventListener('focus', reconnect, { once: true });
			}
		});
		banner.append(login);
		workspace.before(banner);
		if (!state.reopen) drawComposer();
		announce('Sesión caducada.');
		login.focus();
	}
	// Tras iniciar sesión en otra pestaña se pide un nonce nuevo a la propia pantalla; los borradores no salen de la memoria.
	async function reconnect() {
		if (!state.sessionLost || state.reconnecting) return;
		state.reconnecting = true;
		try {
			const response = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html' } });
			const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('.bsc-chat[data-nonce]');
			if (!response.ok || !fresh || !fresh.dataset.nonce) { announce('Todavía no hay una sesión activa.'); return; }
			if (fresh.dataset.user !== root.dataset.user) { announce('Esa sesión es de otra persona. Recarga la página para continuar con ella.'); return; }
			// Las capacidades pueden haber cambiado mientras la sesión estuvo caducada.
			const fresher = new Set(JSON.parse(fresh.dataset.capabilities || '[]'));
			if (!fresher.has('bsc_chat_read')) { state.expired = false; revoke(); return; }
			caps = fresher;
			root.dataset.nonce = fresh.dataset.nonce;
			state.sessionLost = false;
			state.expired = false;
			banner?.remove();
			banner = null;
			state.controller = new AbortController();
			store.reset(null, 'idle');
			state.restoring = true;
			start();
			// Los comandos pendientes se rehacen en el cliente nuevo con su misma clave de idempotencia (la respuesta pudo perderse tras llegar).
			for (const entry of state.pending.values()) entry.command = adapter.prepare(entry.id, entry.action, entry.body, entry.idem);
			const reopen = state.reopen;
			state.reopen = null;
			if (reopen && state.selected?.id === reopen) openThread(reopen, false);
			else if (state.selected) { drawThread(); drawComposer(); drawDetail(); }
			announce('Sesión restablecida.');
		} catch { announce('No se pudo comprobar la sesión.'); } finally { state.reconnecting = false; }
	}
	function revoke() {
		if (state.revoked) return;
		state.revoked = true;
		state.sessionLost = false;
		banner?.remove();
		nav.destroy();
		state.pending.clear();
		unsubscribe?.();
		sync?.stop();
		client?.invalidate();
		if (client) client.nonce = '';
		store.reset(null, 'denied');
		state.controller?.abort();
		list.destroy();
		timeline.destroy();
		delete root.dataset.nonce;
		state.generation++;
		state.threads = [];
		state.selected = null;
		state.cart = null;
		state.drafts.clear();
		workspace.replaceChildren(el('p', 'bsc-chat__empty', 'Tu sesión o permiso ya no está disponible. Vuelve a WordPress para revisar el acceso.'));
		announce('Permiso retirado.');
	}
	function drawRows() {
		list.render(state.threads, state.selected?.id, store.next ? () => sync.more() : null);
	}
	function closeThread(id) {
		state.controller?.abort();
		state.generation++;
		state.selected = null;
		state.cart = null;
		for (const mode of ['reply', 'note']) { state.drafts.delete(id + ':' + mode); state.pending.delete(id + ':' + mode); }
		timeline.clear();
		head.replaceChildren();
		composer.replaceChildren();
		detail.replaceChildren();
		setView('list', search);
		announce('Esta conversación ya no está disponible.');
	}
	function refresh() {
		if (store.status === 'denied') return denied();
		if (store.status === 'error') return list.error(() => sync.poll());
		if (store.status === 'loading') return list.loading();
		if (store.status === 'conflict' && store.cursor) return;
		const selected = state.selected;
		// Tras reconectar la tienda empieza vacía: el hilo abierto puede no venir en la primera página y no debe cerrarse.
		if (selected && state.restoring) {
			state.restoring = false;
			if (!store.threads.has(selected.id)) {
				store.merge([selected]);
				adapter.get(selected.id, state.controller.signal).then((thread) => { store.merge([thread]); refresh(); }).catch((error) => {
					if (error.status === 404) { store.remove(selected.id); refresh(); }
				});
			}
		}
		state.threads = Array.from(store.threads.values());
		if (selected) {
			const latest = store.threads.get(selected.id);
			if (!latest) closeThread(selected.id);
			else if (latest !== selected && latest.version >= selected.version) {
				state.selected = latest;
				if (latest.state !== selected.state || latest.owner_id !== selected.owner_id) {
					drawComposer();
					state.cart = null;
					drawDetail();
				}
				if (timeline.id === latest.id) refreshHistory(latest.id);
			}
		}
		drawRows();
	}
	async function refreshHistory(id) {
		const generation = state.generation;
		const revision = ++state.revision;
		try {
			const page = await adapter.messages(id, state.controller.signal);
			if (generation === state.generation && revision === state.revision) timeline.update(id, page.items);
		} catch (error) {
			if ([401, 403].includes(error.status)) return denied();
			if (generation === state.generation && error.name !== 'AbortError') announce('No se pudo actualizar el historial.');
		}
	}
	async function loadDemo() {
		list.loading();
		state.threads = (await adapter.list()).items;
		drawRows();
		await openThread(state.threads[0].id, false);
		setView('list');
	}
	function setView(view, focus) {
		nav.show(view, { focus: false });
		if (focus) requestAnimationFrame(() => focus.focus());
	}
	async function openThread(id, focus = true) {
		if (state.sessionLost) {
			// Con la sesión caducada solo se vuelve al hilo ya abierto, sin recargarlo ni vaciar su compositor.
			if (state.selected?.id === id) setView('chat');
			else announce('Inicia sesión de nuevo para abrir conversaciones.');
			return;
		}
		state.controller?.abort();
		state.controller = new AbortController();
		const signal = state.controller.signal;
		const generation = ++state.generation;
		state.selected = state.threads.find((thread) => thread.id === id);
		if (!state.selected) return;
		state.opening = id;
		state.mode = 'reply';
		state.cart = null;
		composer.replaceChildren();
		detail.replaceChildren();
		drawRows();
		setView('chat');
		drawThread();
		timeline.loading();
		if (focus) head.querySelector('h2')?.focus();
		try {
			const [thread, page] = await Promise.all([adapter.get(id, signal), adapter.messages(id, signal)]);
			if (generation !== state.generation) return;
			if (!state.demo) store.merge([thread]);
			state.selected = state.demo ? thread : store.threads.get(id);
			drawThread();
			if (focus) head.querySelector('h2')?.focus();
			drawComposer();
			timeline.open(id, page);
			if (state.selected.version > thread.version) refreshHistory(id);
			drawDetail();
			state.opening = null;
			if (can('sell')) {
				try {
					const cart = await adapter.cart(id, signal);
					if (generation === state.generation) { state.cart = cart; drawDetail(); }
				} catch (error) {
					if (generation !== state.generation || error.name === 'AbortError') return;
					if (error.status === 401 || error.status === 403) { denied(); return; }
					detail.append(el('p', 'bsc-chat__empty', 'No se pudo consultar la bolsa.'));
				}
			}
		} catch (error) { if ([401, 403].includes(error.status)) return denied();
			if (generation === state.generation && error.name !== 'AbortError') { state.opening = null; timeline.error(() => openThread(id)); } }
	}
	function drawThread() {
		const thread = state.selected;
		head.replaceChildren();
		const back = button('← Volver', () => nav.back(), true);
		back.classList.add('bsc-chat__back');
		head.append(back, avatar(thread));
		const label = el('div');
		const title = el('h2', '', thread.display_name);
		title.tabIndex = -1;
		label.append(title, el('span', 'bsc-chat__channel', channelName(thread.channel)));
		head.append(label);
		if (can('sell')) {
			const bag = button('Bolsa', () => {
				setView('detail', find('[data-detail-title]'));
			}, true);
			bag.classList.add('bsc-chat__bag');
			bag.dataset.navControl = 'bag';
			head.append(bag);
		}
	}
	function draftKey() { return state.selected.id + ':' + state.mode; }
	function drawComposer() {
		const thread = state.selected;
		composer.replaceChildren();
		if (!thread) return;
		if (thread.state === 'waiting' || thread.state === 'bot') {
			const reason = el('div', 'bsc-chat__reason');
			reason.append(el('strong', '', thread.reason || 'Conversación con el bot'), el('p', 'bsc-chat__channel', thread.state === 'waiting' ? 'Bot en pausa · En espera' : 'Bot activo'));
			composer.append(reason);
			if (can('reply')) {
				const take = button('Tomar chat', () => mutate('take', { version: state.selected.version }));
				take.disabled = state.sessionLost;
				composer.append(take);
			}
			return;
		}
		if (thread.state !== 'human' || thread.owner_id !== Number(root.dataset.user) || !can('reply')) {
			composer.append(el('p', 'bsc-chat__channel', thread.state === 'resolved' ? 'Conversación resuelta' : 'Solo la persona asignada puede responder.'));
			return;
		}
		if (can('notes')) {
			const modes = el('div', 'bsc-chat__modes');
			[['reply', 'Respuesta'], ['note', 'Nota privada']].forEach(([mode, label]) => {
				const control = button(label, () => { state.mode = mode; drawComposer(); composer.querySelector('textarea')?.focus(); }, true);
				control.setAttribute('aria-pressed', String(state.mode === mode));
				modes.append(control);
			});
			composer.append(modes);
		}
		const form = el('form', 'bsc-chat__form' + (state.mode === 'note' ? ' bsc-chat__form--note' : ''));
		const input = el('textarea');
		input.maxLength = 2000;
		input.setAttribute('aria-label', state.mode === 'note' ? 'Nota privada' : 'Respuesta al cliente');
		input.placeholder = state.mode === 'note' ? 'Escribe una nota privada' : 'Escribe una respuesta';
		input.value = state.drafts.get(draftKey()) || '';
		const key = draftKey();
		input.addEventListener('input', () => state.drafts.set(key, input.value));
		const submit = el('button', 'bsc-chat__button', state.mode === 'note' ? 'Guardar nota privada' : 'Enviar');
		submit.type = 'submit';
		submit.disabled = state.sessionLost;
		form.append(input, submit);
		form.addEventListener('submit', (event) => {
			event.preventDefault();
			if (input.value.trim()) mutate(state.mode === 'note' ? 'notes' : 'messages', { version: state.selected.version, text: input.value.trim() }, key);
		});
		composer.append(form);
	}
	async function mutate(action, body, key) {
		if (state.busy || state.sessionLost) return;
		state.busy = true;
		const id = state.selected.id;
		composer.querySelectorAll('button').forEach((control) => { control.disabled = true; });
		try {
			// Notas y respuestas: el mismo texto reutiliza el comando y su clave de idempotencia (la respuesta pudo perderse tras llegar).
			let command;
			const pending = key ? state.pending.get(key) : null;
			if (pending && pending.text === body.text) command = pending.command;
			else {
				command = adapter.prepare(id, action, body);
				if (key) state.pending.set(key, { text: body.text, id, action, body, idem: command.key, command });
			}
			const result = await adapter.send(command);
			if (key) state.pending.delete(key);
			if (key && state.drafts.get(key)?.trim() === body.text) state.drafts.delete(key);
			if (state.selected?.id !== id) return;
			if (action === 'take') {
				const followEnd = timeline.atEnd();
				if (!state.demo) store.merge([result]);
				state.selected = state.demo ? result : store.threads.get(id);
				state.threads = state.threads.map((thread) => thread.id === id ? state.selected : thread);
				drawRows();
				drawComposer();
				if (followEnd) history.scrollTop = history.scrollHeight;
				announce('Chat tomado.');
			} else {
				if (!state.demo) {
					const current = await adapter.get(id, state.controller.signal);
					if (state.selected?.id !== id) return;
					store.merge([current]);
					state.selected = store.threads.get(id);
				}
				announce(action === 'notes' ? 'Nota guardada.' : 'Respuesta registrada.');
				if (action === 'messages') {
					timeline.update(id, [result]);
					const row = state.threads.find((item) => item.id === id);
					if (row) {
						row.preview = result.body;
						row.last_at = result.at;
						drawRows();
					}
				}
				drawComposer();
			}
			composer.querySelector('textarea')?.focus();
		} catch (error) {
			if (state.selected?.id !== id && ![401, 403].includes(error.status)) return;
			if (error.status === 409) {
				// Con la clave nueva el servidor no la conoce: la versión cambió de verdad y el siguiente intento debe partir de la actual.
				if (key) state.pending.delete(key);
				announce('El chat cambió de responsable. Se conserva el borrador.');
				await openThread(id);
			} else if (error.status === 401 || error.status === 403) {
				denied();
			} else {
				drawComposer();
				composer.append(el('p', 'bsc-chat__channel', 'No se confirmó la operación. Revisa el historial antes de reintentar.'));
				announce('Operación sin confirmar.');
			}
		} finally { state.busy = false; }
	}
	const money = (cents) => '$' + Math.round(cents / 100).toLocaleString('es-CO');
	function drawDetail() {
		detail.replaceChildren();
		const back = button('← Volver al chat', () => nav.back(), true);
		back.classList.add('bsc-chat__back');
		detail.append(back);
		if (!can('sell')) {
			detail.append(el('p', 'bsc-chat__empty', 'Sin acceso al detalle de venta.'));
			return;
		}
		detail.append(el('h3', 'bsc-chat__detail-heading', 'Carrito'));
		if (!state.cart?.lines?.length) {
			detail.append(el('p', 'bsc-chat__empty', 'No hay productos asociados.'));
			return;
		}
		state.cart.lines.forEach((line) => {
			const product = el('div', 'bsc-chat__product');
			const art = el('span', 'bsc-chat__product-art');
			art.setAttribute('aria-hidden', 'true');
			const sample = state.demo && sampleImage(line.sample);
			if (sample) {
				art.classList.add('bsc-chat__product-art--image');
				art.append(sample);
			} else if (!state.demo) {
				art.classList.add('bsc-chat__product-art--image');
				try {
					const source = productDataImage(line);
					const imageUrl = new URL(source, location.href);
					if (source && imageUrl.origin === location.origin && imageUrl.protocol === location.protocol) {
						const image = el('img');
						image.src = imageUrl.href;
						image.alt = '';
						art.append(image);
					}
				} catch { /* No hay imagen local disponible. */ }
			}
			const info = el('div', 'bsc-chat__product-info');
			const productData = line.product || line;
			info.append(el('span', 'bsc-chat__channel', productData.sku || 'Producto'), el('strong', '', productData.label || productData.name || 'Producto'), el('span', 'bsc-chat__channel', productData.variant || ''));
			const price = el('div', 'bsc-chat__detail-line');
			price.append(el('span', 'bsc-chat__channel', 'Cant. ' + line.quantity), el('strong', '', money(line.total_cents ?? productData.unit_cents * line.quantity)));
			info.append(price);
			product.append(art, info);
			detail.append(product);
		});
		const total = el('div', 'bsc-chat__detail-line');
		total.append(el('strong', '', 'Subtotal'), el('strong', '', money(state.cart.subtotal_cents)));
		detail.append(total, el('p', 'bsc-chat__channel', 'Envío · Por calcular'));
	}
	function productDataImage(line) { return (line.product || line).image || ''; }
	const demoStart = find('[data-demo-start]');
	if (root.dataset.mode === 'simulation') {
		rows.replaceChildren(el('p', 'bsc-chat__empty', 'Abre la demostración para explorar datos ficticios.'));
		demoStart?.addEventListener('click', () => {
			state.demo = true;
			adapter = makeDemo();
			demoStart.closest('[data-demo-bar]').textContent = 'Simulación · Los mensajes no se envían';
			loadDemo();
		}, { once: true });
	} else {
		start();
	}
})();
