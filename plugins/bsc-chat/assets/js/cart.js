(function (root) {
	'use strict';
	// Panel de compra de la asesora (SALE07): busca productos, arma la cotización, prepara el enlace y lo envía.
	// Solo usa las rutas del contrato (products, cart, cart/link, cart/share, orders). El precio y el inventario
	// los decide el servidor: aquí nunca se envía un importe. Todo texto del servidor entra con textContent.
	const ns = root.BscChat = root.BscChat || {};
	const MAX_LINES = 20;
	const MAX_QUANTITY = 20;
	const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'el chat web' };
	const PAYMENT = { pending: 'Pago pendiente', paid: 'Pago acreditado', failed: 'Pago fallido', review: 'Pago en revisión', refunded: 'Pago reembolsado' };
	const ORDER_STATE = { pending: 'Pendiente de pago', processing: 'En proceso', 'on-hold': 'En espera', completed: 'Completado', cancelled: 'Cancelado', refunded: 'Reembolsado', failed: 'Fallido' };
	let sequence = 0;

	const el = (tag, cls, text) => {
		const node = document.createElement(tag);
		if (cls) node.className = cls;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	function uuid() {
		if (root.crypto.randomUUID) return root.crypto.randomUUID();
		const bytes = root.crypto.getRandomValues(new Uint8Array(16));
		bytes[6] = (bytes[6] & 15) | 64;
		bytes[8] = (bytes[8] & 63) | 128;
		const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
		return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
	}
	// Importes en centavos de COP: 16980000 se muestran como $169.800.
	const money = cents => '$' + Math.round(cents / 100).toLocaleString('es-CO');
	const signed = cents => (cents < 0 ? '−' : '+') + money(Math.abs(cents));
	const enc = value => encodeURIComponent(value);
	const channelName = channel => CHANNELS[channel] || 'el canal';
	const label = item => item.label + (item.variant_key ? ' ' + item.variant_key : '');
	const identity = item => item.product_id + ':' + (item.variation_id || 0) + ':' + (item.variant_key || '');
	function formatDate(value) {
		try {
			return new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(new Date(value));
		} catch (error) {
			return '';
		}
	}
	const valid = item => item && Number.isInteger(item.product_id) && item.product_id > 0 && typeof item.label === 'string' && item.label !== '' && Number.isInteger(item.unit_cents) && item.unit_cents >= 0;
	const draftOf = (item, quantity) => ({ id: identity(item), product_id: item.product_id, variation_id: item.variation_id, variant_key: item.variant_key, label: item.label, unit_cents: item.unit_cents, available: item.available !== false, quantity });
	// El servidor rechaza importes del navegador: solo viaja la identidad de la presentación y la cantidad.
	const wire = line => {
		const out = { product_id: line.product_id, quantity: line.quantity };
		if (line.variation_id) out.variation_id = line.variation_id;
		else if (line.variant_key) out.variant_key = line.variant_key;
		return out;
	};
	// El destino nunca se muestra completo: teléfonos con sus últimas cifras, usuarios con sus dos primeros caracteres.
	function mask(value) {
		const text = String(value || '').trim();
		if (!text) return '';
		const digits = text.replace(/\D/g, '');
		if (digits.length >= 7) return '••• ' + digits.slice(-4);
		return text.slice(0, 2) + '•••';
	}
	const selector = key => '[data-key="' + root.CSS.escape(key) + '"]';

	const context = id => ({
		id, loaded: false, loading: false, loadError: false, cart: null, lines: [], dirty: false, baseline: new Map(), diffs: [], stale: false,
		search: { term: '', status: 'idle', groups: [], generation: 0, abort: null }, ficha: null, link: null, uncertain: false,
		orders: { status: 'idle', items: [] }, pending: new Map(), alert: '', notice: '', pendingFocus: null, focusKey: null, busy: null, timer: 0
	});

	/**
	 * Panel de compra sobre un contenedor existente.
	 * Opciones: root, client (request), thread() del hilo abierto, can(capacidad), user (id de la asesora),
	 * announce(texto) para el anunciador de la bandeja y now() para el reloj.
	 */
	class Cart {
		constructor({ root: container, client, thread = () => null, can = () => true, user = 0, announce = () => {}, now = () => Date.now() }) {
			this.root = container;
			this.client = client;
			this.getThread = thread;
			this.can = can;
			this.user = Number(user);
			this.announce = announce;
			this.now = now;
			this.contexts = new Map();
			this.active = null;
			this.current = null;
			this.alive = false;
			this.id = ++sequence;
			this.onFocusIn = event => {
				const key = event.target.closest && event.target.closest('[data-key]');
				// El título es el refugio del foco, no un lugar al que volver.
				if (key && key.dataset.key !== 'heading' && this.active) this.active.focusKey = key.dataset.key;
			};
		}

		// Sin la capacidad de venta el panel no consulta nada. Un 403 de una acción no prueba que se retiró: solo bloquea el hilo.
		get denied() {
			return !this.can('sell');
		}

		mount() {
			this.alive = true;
			this.root.classList.add('bsc-cart');
			this.title = el('h3', 'bsc-cart__title', 'Compra');
			this.title.tabIndex = -1;
			this.title.dataset.key = 'heading';
			this.alertBox = el('div', 'bsc-cart__alert');
			this.alertBox.setAttribute('role', 'alert');
			this.alertBox.hidden = true;
			this.noticeBox = el('div', 'bsc-cart__notice');
			this.noticeBox.setAttribute('role', 'status');
			this.noticeBox.hidden = true;
			this.view = el('div', 'bsc-cart__view');
			this.root.replaceChildren(this.title, this.alertBox, this.noticeBox, this.view);
			this.root.addEventListener('focusin', this.onFocusIn);
			this.render();
		}

		destroy() {
			this.alive = false;
			this.contexts.forEach(ctx => this.discard(ctx));
			this.contexts.clear();
			this.root.removeEventListener('focusin', this.onFocusIn);
			this.root.classList.remove('bsc-cart');
			this.root.replaceChildren();
		}

		discard(ctx) {
			root.clearTimeout(ctx.timer);
			if (ctx.search.abort) ctx.search.abort.abort();
		}

		// Cambio de equipo o de sesión: se olvida todo lo que no pertenece a la nueva persona.
		reset() {
			this.contexts.forEach(ctx => this.discard(ctx));
			this.contexts.clear();
			this.active = null;
			const thread = this.current;
			this.current = null;
			if (thread) this.show(thread); else this.render();
		}

		// El hilo abierto cambió (otro hilo, otro canal, otra dueña o nueva versión). Cada hilo conserva su contexto.
		show(thread) {
			if (!this.alive) return;
			if (!thread || !thread.id) {
				this.current = null;
				this.active = null;
				this.render();
				return;
			}
			this.current = thread;
			if (this.denied) {
				this.active = null;
				this.render();
				return;
			}
			let ctx = this.contexts.get(thread.id);
			if (!ctx) {
				ctx = context(thread.id);
				this.contexts.set(thread.id, ctx);
			}
			this.active = ctx;
			if (ctx.forbiddenAt !== undefined && !this.forbidden(ctx)) {
				ctx.forbiddenAt = undefined;
				ctx.alert = '';
			}
			if (ctx.link && ctx.link.channel !== thread.channel) {
				ctx.link = null;
				ctx.uncertain = false;
				this.say(ctx, 'notice', 'El canal cambió: prepara el enlace otra vez.');
			}
			if (!ctx.loaded && !ctx.loading) this.load(ctx);
			else this.render();
		}

		// Vuelve a leer la compra y los pedidos del hilo abierto sin tocar el borrador escrito.
		refresh() {
			const ctx = this.active;
			if (!ctx || this.denied || this.forbidden(ctx)) return Promise.resolve();
			return Promise.all([this.reread(ctx), this.loadOrders(ctx)]);
		}

		// Devuelve el foco al control en que estaba la asesora, o al título si ya no existe.
		focus() {
			const ctx = this.active;
			const target = (ctx && ctx.focusKey && this.view.querySelector(selector(ctx.focusKey))) || this.title;
			target.focus();
		}

		// Reevalúa la caducidad de los enlaces preparados.
		tick() {
			this.contexts.forEach(ctx => {
				const link = ctx.link;
				if (!link || link.sent || link.expired || !this.isExpired(link)) {
					this.schedule(ctx);
					return;
				}
				link.expired = true;
				if (ctx === this.active) this.say(ctx, 'notice', 'El enlace caducó. Prepara uno nuevo para poder enviarlo.');
			});
		}

		isExpired(link) {
			return !(Date.parse(link.expires_at) > this.now());
		}

		schedule(ctx) {
			root.clearTimeout(ctx.timer);
			ctx.timer = 0;
			const link = ctx.link;
			if (!link || link.sent || link.expired) return;
			const wait = Date.parse(link.expires_at) - this.now();
			if (Number.isFinite(wait)) ctx.timer = root.setTimeout(() => this.tick(), Math.min(Math.max(wait, 0) + 50, 2147000000));
		}

		say(ctx, kind, text) {
			ctx.alert = kind === 'alert' ? text : '';
			ctx.notice = kind === 'notice' ? text : '';
			if (ctx !== this.active) return;
			if (text) this.announce(text);
			this.render();
		}

		mode() {
			const thread = this.current;
			if (this.denied) return 'denied';
			if (!thread) return 'none';
			if (this.forbidden(this.active)) return 'locked';
			return thread.state === 'human' && thread.owner_id === this.user ? 'edit' : 'locked';
		}

		// Un 403 bloquea el hilo hasta que llegue otra versión del hilo (otra dueña, otro estado).
		forbidden(ctx) {
			return Boolean(ctx && ctx.forbiddenAt !== undefined && this.current && ctx.forbiddenAt === this.current.version);
		}

		lockText() {
			const thread = this.current;
			if (this.forbidden(this.active)) return 'Ya no puedes actuar en este chat (cambió la dueña o el estado).';
			if (thread.state === 'resolved') return 'Este chat está resuelto: la compra es de solo lectura.';
			return thread.state === 'human' ? 'Este chat lo atiende otra persona.' : 'Toma el chat para editar la compra y preparar el enlace.';
		}

		version() {
			return this.current ? this.current.version : 0;
		}

		/* Lectura */

		async load(ctx) {
			ctx.loading = true;
			ctx.loadError = false;
			ctx.alert = '';
			this.paint(ctx);
			try {
				let cart = null;
				try {
					cart = await this.client.request('threads/' + enc(ctx.id) + '/cart');
				} catch (error) {
					if (error.status !== 404) throw error;
				}
				if (!this.alive) return;
				if (cart !== null && !this.validCart(cart)) throw new Error('Respuesta inválida.');
				ctx.loaded = true;
				this.adopt(ctx, cart, true);
			} catch (error) {
				ctx.loadError = true;
				this.fail(ctx, error, 'load');
			} finally {
				ctx.loading = false;
			}
			this.paint(ctx);
			if (ctx.loaded) this.loadOrders(ctx);
		}

		async reread(ctx) {
			let cart = null;
			try {
				cart = await this.client.request('threads/' + enc(ctx.id) + '/cart');
				if (!this.validCart(cart)) return;
			} catch (error) {
				if (error.status !== 404) {
					if (error.status === 403) this.forbid(ctx);
					return;
				}
			}
			if (!this.alive || this.denied) return;
			this.adopt(ctx, cart, !ctx.dirty);
			this.paint(ctx);
		}

		async loadOrders(ctx) {
			if (!this.can('orders')) {
				ctx.orders = { status: 'hidden', items: [] };
				return;
			}
			if (this.current && this.current.id === ctx.id && this.current.verified === false) {
				ctx.orders = { status: 'unverified', items: [] };
				this.paint(ctx);
				return;
			}
			ctx.orders = { status: 'loading', items: ctx.orders.items };
			this.paint(ctx);
			try {
				const page = await this.client.request('threads/' + enc(ctx.id) + '/orders', { query: { limit: 10 } });
				if (!this.alive || this.denied) return;
				const items = Array.isArray(page.items) ? page.items.filter(order => order && typeof order.number === 'string' && PAYMENT[order.payment]) : [];
				ctx.orders = { status: items.length ? 'ready' : 'empty', items };
			} catch (error) {
				if (error.name === 'AbortError') return;
				ctx.orders = { status: [403, 404, 422].includes(error.status) ? 'unavailable' : 'error', items: [] };
			}
			this.paint(ctx);
		}

		validCart(cart) {
			return cart && Array.isArray(cart.lines) && Number.isInteger(cart.version) && Number.isInteger(cart.subtotal_cents)
				&& cart.lines.every(line => line && valid(line.product) && Number.isInteger(line.quantity) && line.quantity > 0 && Number.isInteger(line.total_cents));
		}

		// Adopta la compra del servidor. Compara con los precios que la asesora ya vio para señalar cambios.
		adopt(ctx, cart, replaceDraft) {
			const previous = ctx.cart;
			ctx.cart = cart;
			if (!cart) {
				if (replaceDraft) {
					ctx.lines = [];
					ctx.dirty = false;
				}
				ctx.link = null;
				ctx.diffs = [];
				return;
			}
			const diffs = [];
			const seen = new Map(ctx.baseline);
			cart.lines.forEach(line => {
				const key = identity(line.product);
				const known = ctx.baseline.get(key);
				if (known !== undefined && known !== line.product.unit_cents) diffs.push({ key, label: label(line.product), was: known, now: line.product.unit_cents });
				else seen.set(key, line.product.unit_cents);
			});
			ctx.baseline = seen;
			ctx.diffs = diffs;
			if (!previous || previous.version !== cart.version) {
				ctx.link = null;
				ctx.uncertain = false;
			}
			if (replaceDraft) {
				ctx.lines = cart.lines.map(line => draftOf(line.product, line.quantity));
				ctx.dirty = false;
			}
			this.schedule(ctx);
		}

		paint(ctx) {
			if (ctx === this.active) this.render();
		}

		/* Búsqueda y ficha */

		async search(ctx) {
			const term = ctx.search.term.trim();
			if (ctx.search.abort) ctx.search.abort.abort();
			const generation = ++ctx.search.generation;
			if (!term) {
				ctx.search = { ...ctx.search, status: 'idle', groups: [], abort: null };
				ctx.ficha = null;
				ctx.pendingFocus = 'search';
				this.announce('Escribe el nombre del producto.');
				this.paint(ctx);
				return;
			}
			const controller = new AbortController();
			ctx.search = { ...ctx.search, status: 'loading', abort: controller };
			ctx.ficha = null;
			this.paint(ctx);
			try {
				const page = await this.client.request('products', { query: { query: term, limit: 20 }, signal: controller.signal });
				if (generation !== ctx.search.generation || !this.alive) return;
				const groups = [];
				(Array.isArray(page.items) ? page.items : []).filter(valid).forEach(item => {
					let group = groups.find(entry => entry.product_id === item.product_id);
					if (!group) {
						group = { product_id: item.product_id, label: item.label, items: [] };
						groups.push(group);
					}
					group.items.push(item);
				});
				ctx.search = { ...ctx.search, status: groups.length ? 'ready' : 'empty', groups, abort: null };
				this.announce(groups.length ? groups.length + ' productos encontrados.' : 'Sin resultados.');
			} catch (error) {
				if (error.name === 'AbortError' || generation !== ctx.search.generation) return;
				if ([401, 403].includes(error.status)) {
					this.fail(ctx, error, 'search');
					return;
				}
				ctx.search = { ...ctx.search, status: 'error', abort: null };
			}
			this.paint(ctx);
		}

		openFicha(ctx, group) {
			const first = group.items.findIndex(item => item.available);
			ctx.ficha = { group, index: first < 0 ? 0 : first, quantity: 1 };
			ctx.pendingFocus = 'ficha-quantity';
			this.paint(ctx);
		}

		/* Edición del borrador */

		add(ctx) {
			const ficha = ctx.ficha;
			if (this.mode() !== 'edit' || !ficha) return;
			const item = ficha.group.items[ficha.index];
			if (!item || !item.available) return;
			const key = identity(item);
			const existing = ctx.lines.find(line => line.id === key);
			if (existing) existing.quantity = Math.min(MAX_QUANTITY, existing.quantity + ficha.quantity);
			else if (ctx.lines.length >= MAX_LINES) {
				this.say(ctx, 'alert', 'La compra admite hasta ' + MAX_LINES + ' productos.');
				return;
			} else ctx.lines.push(draftOf(item, ficha.quantity));
			ctx.dirty = true;
			ctx.ficha = null;
			ctx.pendingFocus = 'quantity:' + key;
			this.say(ctx, 'notice', 'Agregado: ' + label(item) + '.');
		}

		setQuantity(ctx, id, quantity) {
			const line = ctx.lines.find(entry => entry.id === id);
			if (!line || quantity === line.quantity) return;
			line.quantity = quantity;
			ctx.dirty = true;
			this.paint(ctx);
		}

		remove(ctx, id) {
			const index = ctx.lines.findIndex(entry => entry.id === id);
			if (index < 0) return;
			const [gone] = ctx.lines.splice(index, 1);
			ctx.dirty = true;
			const next = ctx.lines[index] || ctx.lines[index - 1];
			ctx.pendingFocus = next ? 'remove:' + next.id : 'search';
			this.say(ctx, 'notice', 'Quitado: ' + label(gone) + '.');
		}

		/* Acciones sobre el servidor */

		// Una acción a la vez por hilo. La clave de idempotencia es de la acción y se reutiliza al reintentar la misma solicitud.
		async act(ctx, action, task) {
			if (ctx.busy || this.denied || this.forbidden(ctx)) return;
			ctx.busy = action;
			ctx.alert = '';
			ctx.notice = '';
			this.paint(ctx);
			try {
				await task();
			} catch (error) {
				this.fail(ctx, error, action);
			} finally {
				ctx.busy = null;
				this.paint(ctx);
			}
		}

		keyFor(ctx, action, payload) {
			const signature = ctx.id + ':' + JSON.stringify(payload);
			let pending = ctx.pending.get(action);
			if (!pending || pending.signature !== signature) {
				pending = { signature, key: uuid() };
				ctx.pending.set(action, pending);
			}
			return pending.key;
		}

		save(ctx, requote) {
			return this.act(ctx, 'replace', async () => {
				const body = { version: this.version(), cart_version: ctx.cart ? ctx.cart.version : 0, lines: ctx.lines.map(wire) };
				const cart = await this.client.request('threads/' + enc(ctx.id) + '/cart', { method: 'PUT', body, key: this.keyFor(ctx, 'replace', body) });
				ctx.pending.delete('replace');
				if (!this.validCart(cart)) throw new Error('Respuesta inválida.');
				this.adopt(ctx, cart, true);
				if (!ctx.diffs.length) ctx.stale = false;
				ctx.pendingFocus = requote && ctx.diffs.length ? 'accept' : 'prepare';
				this.say(ctx, 'notice', requote && ctx.diffs.length ? 'Precios actualizados. Revisa los cambios antes de continuar.' : 'Compra guardada.');
				this.root.dispatchEvent(new CustomEvent('bsc-cart:saved', { bubbles: true, detail: { thread_id: ctx.id } }));
			});
		}

		accept(ctx) {
			if (!ctx.cart) return;
			ctx.baseline = new Map(ctx.cart.lines.map(line => [identity(line.product), line.product.unit_cents]));
			ctx.diffs = [];
			ctx.stale = false;
			ctx.link = null;
			ctx.pendingFocus = 'prepare';
			this.say(ctx, 'notice', 'Precio aceptado. Prepara el enlace con la cotización vigente.');
		}

		prepare(ctx) {
			return this.act(ctx, 'link', async () => {
				if (this.blockers(ctx).length) return;
				// El hilo, su versión y su canal se fijan antes de esperar: la respuesta es de este hilo aunque se abra otro.
				const thread = this.current;
				const body = { version: thread.version, cart_version: ctx.cart.version };
				const link = await this.client.request('threads/' + enc(ctx.id) + '/cart/link', { method: 'POST', body, key: this.keyFor(ctx, 'link', body) });
				ctx.pending.delete('link');
				if (!link || typeof link.link_id !== 'string' || typeof link.expires_at !== 'string' || !Number.isFinite(Date.parse(link.expires_at)) || typeof link.display_host !== 'string') throw new Error('Respuesta inválida.');
				ctx.link = { id: link.link_id, cart_version: body.cart_version, expires_at: link.expires_at, host: link.display_host, channel: thread.channel, sent: null, expired: false };
				ctx.uncertain = false;
				this.schedule(ctx);
				ctx.pendingFocus = 'send';
				this.say(ctx, 'notice', 'El enlace está listo para enviarse.');
			});
		}

		send(ctx) {
			return this.act(ctx, 'share', async () => {
				const link = ctx.link;
				if (link && !link.sent && !link.expired && this.isExpired(link)) this.tick();
				if (!link || link.sent || link.expired || this.blockers(ctx).length) return;
				const thread = this.current;
				const body = { version: thread.version, link_id: link.id, cart_version: link.cart_version };
				const message = await this.client.request('threads/' + enc(ctx.id) + '/cart/share', { method: 'POST', body, key: this.keyFor(ctx, 'share', body) });
				ctx.pending.delete('share');
				link.sent = { delivery: message && typeof message.delivery === 'string' ? message.delivery : 'pending' };
				ctx.uncertain = false;
				root.clearTimeout(ctx.timer);
				ctx.pendingFocus = 'link-state';
				this.say(ctx, 'notice', 'Aviso registrado. Sigue su estado en el historial del chat.');
				this.root.dispatchEvent(new CustomEvent('bsc-cart:shared', { bubbles: true, detail: { thread_id: ctx.id } }));
			});
		}

		// Errores por lista permitida: nunca se muestra texto del servidor.
		fail(ctx, error, action) {
			if (error && error.name === 'AbortError') return;
			const status = error && error.status;
			// Un rechazo definitivo libera la clave. Un fallo incierto (red, 5xx, límite) la conserva para el reintento.
			if (status && status >= 400 && status < 500 && status !== 408 && status !== 429) ctx.pending.delete(action);
			if (status === 401) {
				this.say(ctx, 'alert', 'Tu sesión caducó. Tus cambios siguen en esta pantalla; vuelve a intentarlo cuando inicies sesión.');
			} else if (status === 403) {
				this.forbid(ctx);
			} else if (status === 409 && (action === 'link' || action === 'share')) {
				// El servidor no distingue precio, disponibilidad, caducidad ni vínculo: todo exige recotizar.
				ctx.stale = true;
				ctx.link = null;
				ctx.uncertain = false;
				this.say(ctx, 'alert', 'La compra cambió (precio, disponibilidad o caducidad). Recotiza antes de enviar.');
			} else if (status === 409) {
				this.say(ctx, 'alert', 'El chat o la compra cambió mientras trabajabas. Tus cambios siguen en pantalla; revisa la versión vigente y vuelve a guardar.');
				this.root.dispatchEvent(new CustomEvent('bsc-cart:conflict', { bubbles: true, detail: { thread_id: ctx.id } }));
				this.reread(ctx);
			} else if (status === 422) {
				this.say(ctx, 'alert', 'Un producto o una cantidad ya no está disponible. Revisa la compra y vuelve a guardar.');
			} else if (status === 429) {
				this.say(ctx, 'alert', 'Hay demasiadas solicitudes. Espera un momento y vuelve a intentarlo.');
			} else if (action === 'share') {
				ctx.uncertain = true;
				ctx.pendingFocus = 'send';
				this.say(ctx, 'alert', 'No se confirmó el envío. Revisa el historial del chat. Si reintentas, se usa la misma clave y no se duplica el aviso.');
			} else {
				const text = { load: 'No se pudo cargar la compra.', replace: 'No se pudo guardar la compra. Tus cambios siguen en pantalla; vuelve a intentarlo, no se duplicará.', link: 'No se pudo preparar el enlace. Vuelve a intentarlo.', search: 'No se pudo buscar.' }[action] || 'No se pudo completar la acción.';
				this.say(ctx, 'alert', text);
			}
		}

		// 403 en una acción del hilo: solo ese hilo queda bloqueado. Los borradores de los demás no se tocan.
		forbid(ctx) {
			ctx.forbiddenAt = ctx.id === (this.current && this.current.id) ? this.current.version : -1;
			ctx.pending.clear();
			this.say(ctx, 'alert', 'Ya no puedes actuar en este chat (cambió la dueña o el estado).');
			this.root.dispatchEvent(new CustomEvent('bsc-cart:forbidden', { bubbles: true, detail: { thread_id: ctx.id } }));
		}

		/* Reglas de bloqueo */

		blockers(ctx) {
			const out = [];
			if (this.mode() !== 'edit') return [['locked', '']];
			if (ctx.dirty) out.push(['dirty', 'Guarda los cambios antes de preparar o enviar el enlace.']);
			if (ctx.stale && !ctx.diffs.length) out.push(['stale', 'Recotiza la compra para continuar.']);
			if (ctx.diffs.length) out.push(['price', 'Acepta el nuevo precio antes de continuar.']);
			if (!ctx.dirty && !ctx.cart) out.push(['empty', 'Guarda una compra con productos para preparar el enlace.']);
			if (ctx.cart && !['quoted', 'linked'].includes(ctx.cart.status)) out.push(['status', 'Esta compra ya no admite enlaces nuevos.']);
			ctx.lines.filter(line => !line.available).forEach(line => out.push(['unavailable', label(line) + ' ya no está disponible: quítalo o cambia la presentación.']));
			return out;
		}

		primary(ctx) {
			if (ctx.dirty) return 'save';
			if (ctx.diffs.length) return 'accept';
			if (ctx.stale) return 'requote';
			return !ctx.link || ctx.link.expired ? 'prepare' : 'send';
		}

		/* Dibujo */

		render() {
			if (!this.alive) return;
			const ctx = this.active;
			const focused = document.activeElement;
			const inside = Boolean(focused && this.root.contains(focused));
			let key = inside && focused.closest('[data-key]') ? focused.closest('[data-key]').dataset.key : null;
			let range = null;
			if (inside && focused.type === 'search') {
				try {
					range = [focused.selectionStart, focused.selectionEnd];
				} catch (error) {
					range = null;
				}
			}
			let wanted = inside;
			if (ctx && ctx.pendingFocus) {
				key = ctx.pendingFocus;
				ctx.pendingFocus = null;
				range = null;
				wanted = true;
			}
			this.view.replaceChildren(...this.build(ctx));
			this.root.setAttribute('aria-busy', String(Boolean(ctx && (ctx.loading && !ctx.loaded))));
			this.sync(this.alertBox, this.denied ? 'Tu permiso para vender se retiró. Los cambios sin guardar se descartaron.' : ctx ? ctx.alert : '');
			this.sync(this.noticeBox, this.denied ? '' : ctx ? ctx.notice : '');
			if (!wanted) return;
			let target = key ? this.view.querySelector(selector(key)) : null;
			if (target && target.disabled) target = null;
			if (!target) target = this.title;
			target.focus();
			if (range && target === this.view.querySelector(selector(key))) target.setSelectionRange(range[0], range[1]);
		}

		sync(box, text) {
			if (box.textContent !== text) box.textContent = text;
			box.hidden = text === '';
		}

		build(ctx) {
			const mode = this.mode();
			if (mode === 'denied' || mode === 'none' || !ctx) {
				return [el('p', 'bsc-cart__empty', mode === 'none' ? 'Selecciona una conversación para preparar una compra.' : 'Sin acceso a la compra de este chat.')];
			}
			if (ctx.loading && !ctx.loaded) return [el('p', 'bsc-cart__empty', 'Cargando compra…')];
			if (!ctx.loaded && this.forbidden(ctx)) return [el('p', 'bsc-cart__empty', 'Sin acceso a la compra de este chat.')];
			if (!ctx.loaded) {
				const retry = this.button('Reintentar', 'retry', () => this.load(ctx), {});
				const box = el('div', 'bsc-cart__block');
				box.append(el('p', 'bsc-cart__empty', 'La compra no se pudo leer. Tus datos no cambiaron.'), retry);
				return [box];
			}
			const out = [];
			if (mode === 'locked') out.push(el('p', 'bsc-cart__lock', this.lockText()));
			out.push(this.sectionSearch(ctx, mode));
			if (ctx.ficha && mode === 'edit') out.push(this.sectionFicha(ctx));
			out.push(this.sectionLines(ctx, mode));
			if (ctx.diffs.length) out.push(this.sectionChanges(ctx));
			out.push(this.sectionLink(ctx, mode));
			if (this.can('orders')) out.push(this.sectionOrders(ctx));
			return out;
		}

		button(text, key, onClick, { primary = false, disabled = false, busy = false } = {}) {
			const node = el('button', 'bsc-cart__button' + (primary ? ' bsc-cart__button--primary' : ''), text);
			node.type = 'button';
			node.dataset.key = key;
			if (disabled) node.disabled = true;
			if (busy) node.setAttribute('aria-disabled', 'true');
			node.addEventListener('click', () => {
				if (node.disabled || node.getAttribute('aria-disabled') === 'true') return;
				onClick();
			});
			return node;
		}

		heading(text, id) {
			const node = el('h4', 'bsc-cart__heading', text);
			node.id = id;
			return node;
		}

		block(name, text) {
			const id = 'bsc-cart-' + this.id + '-' + name;
			const section = el('section', 'bsc-cart__block');
			section.setAttribute('aria-labelledby', id);
			section.append(this.heading(text, id));
			return section;
		}

		sectionSearch(ctx, mode) {
			const form = el('form', 'bsc-cart__search');
			form.setAttribute('role', 'search');
			const id = 'bsc-cart-' + this.id + '-term';
			const caption = el('label', 'bsc-cart__label', 'Buscar producto');
			caption.htmlFor = id;
			const input = el('input', 'bsc-cart__input');
			input.id = id;
			input.type = 'search';
			input.maxLength = 128;
			input.value = ctx.search.term;
			input.autocomplete = 'off';
			input.dataset.key = 'search';
			input.disabled = mode !== 'edit';
			input.addEventListener('input', () => { ctx.search.term = input.value; });
			const submit = this.button('Buscar', 'search-submit', () => {}, { disabled: mode !== 'edit', busy: ctx.search.status === 'loading' });
			submit.type = 'submit';
			form.append(caption, input, submit);
			form.addEventListener('submit', event => {
				event.preventDefault();
				if (mode === 'edit' && ctx.search.status !== 'loading') this.search(ctx);
			});
			const wrap = el('div', 'bsc-cart__block');
			wrap.append(form);
			if (ctx.search.status === 'loading') wrap.append(el('p', 'bsc-cart__hint', 'Buscando…'));
			else if (ctx.search.status === 'empty') wrap.append(el('p', 'bsc-cart__hint', 'Sin resultados para «' + ctx.search.term.trim() + '».'));
			else if (ctx.search.status === 'error') {
				const retry = el('div', 'bsc-cart__row');
				retry.append(el('p', 'bsc-cart__hint', 'No se pudo buscar.'), this.button('Reintentar búsqueda', 'search-retry', () => this.search(ctx)));
				wrap.append(retry);
			} else if (ctx.search.status === 'ready') {
				const list = el('ul', 'bsc-cart__results');
				list.setAttribute('aria-label', 'Resultados');
				ctx.search.groups.forEach(group => {
					const row = el('li', 'bsc-cart__result');
					const prices = group.items.map(item => item.unit_cents);
					const open = group.items.some(item => item.available);
					const info = el('span', 'bsc-cart__result-info');
					info.append(el('strong', '', group.label), el('span', 'bsc-cart__muted', (group.items.length > 1 ? 'Desde ' : '') + money(Math.min(...prices)) + (group.items.length > 1 ? ' · ' + group.items.length + ' presentaciones' : '')));
					if (!open) info.append(el('span', 'bsc-cart__tag', 'Agotado'));
					const see = this.button('Ver ficha', 'ficha:' + group.product_id, () => this.openFicha(ctx, group));
					see.setAttribute('aria-label', 'Ver ficha de ' + group.label);
					row.append(info, see);
					list.append(row);
				});
				wrap.append(list);
			}
			if (mode === 'edit' && ctx.search.status === 'idle' && !ctx.lines.length) wrap.append(el('p', 'bsc-cart__hint', 'Busca por nombre para armar la compra.'));
			return wrap;
		}

		sectionFicha(ctx) {
			const ficha = ctx.ficha;
			const group = ficha.group;
			const item = group.items[ficha.index];
			const section = el('section', 'bsc-cart__block bsc-cart__ficha');
			section.setAttribute('aria-label', 'Ficha: ' + group.label);
			section.setAttribute('role', 'region');
			section.append(el('h4', 'bsc-cart__heading', group.label));
			section.append(el('p', 'bsc-cart__price', money(item.unit_cents)));
			if (group.items.length > 1) {
				const id = 'bsc-cart-' + this.id + '-variant';
				const caption = el('label', 'bsc-cart__label', 'Presentación');
				caption.htmlFor = id;
				const select = el('select', 'bsc-cart__input');
				select.id = id;
				select.dataset.key = 'ficha-variant';
				group.items.forEach((option, index) => {
					const node = el('option', '', (option.variant_key || option.label) + ' · ' + money(option.unit_cents) + (option.available ? '' : ' · Agotado'));
					node.value = String(index);
					node.disabled = !option.available;
					select.append(node);
				});
				select.value = String(ficha.index);
				select.addEventListener('change', () => {
					ficha.index = Number(select.value);
					ctx.pendingFocus = 'ficha-variant';
					this.paint(ctx);
				});
				section.append(caption, select);
				const base = group.items[0];
				if (ficha.index !== 0 && item.unit_cents !== base.unit_cents) {
					section.append(el('p', 'bsc-cart__hint', 'Diferencia frente a ' + (base.variant_key || base.label) + ': ' + signed(item.unit_cents - base.unit_cents)));
				}
			}
			const id = 'bsc-cart-' + this.id + '-qty';
			const caption = el('label', 'bsc-cart__label', 'Cantidad');
			caption.htmlFor = id;
			const qty = el('input', 'bsc-cart__input bsc-cart__quantity');
			qty.id = id;
			qty.type = 'number';
			qty.min = '1';
			qty.max = String(MAX_QUANTITY);
			qty.inputMode = 'numeric';
			qty.value = String(ficha.quantity);
			qty.dataset.key = 'ficha-quantity';
			qty.addEventListener('input', () => {
				const value = Number(qty.value);
				if (Number.isInteger(value) && value >= 1 && value <= MAX_QUANTITY) ficha.quantity = value;
			});
			section.append(caption, qty);
			if (!item.available) section.append(el('p', 'bsc-cart__hint', 'Agotado: no se puede agregar.'));
			section.append(this.button('Agregar a la compra', 'add', () => this.add(ctx), { disabled: !item.available, primary: true }));
			return section;
		}

		sectionLines(ctx, mode) {
			const section = this.block('lines', 'Productos');
			if (!ctx.lines.length) {
				section.append(el('p', 'bsc-cart__empty', 'Aún no hay productos en esta compra.'));
			} else {
				const list = el('ul', 'bsc-cart__lines');
				list.setAttribute('aria-label', 'Productos de la compra');
				ctx.lines.forEach(line => list.append(this.drawLine(ctx, line, mode)));
				section.append(list);
			}
			const total = ctx.dirty ? ctx.lines.reduce((sum, line) => sum + line.unit_cents * line.quantity, 0) : ctx.cart ? ctx.cart.subtotal_cents : 0;
			const row = el('p', 'bsc-cart__total');
			row.dataset.subtotal = '';
			row.append(el('span', '', ctx.dirty ? 'Subtotal estimado, sin guardar' : 'Subtotal'), el('strong', 'bsc-cart__amount', money(total)));
			section.append(row, el('p', 'bsc-cart__hint', 'Envío: se calcula en el pago.'));
			if (ctx.dirty) {
				section.append(el('p', 'bsc-cart__tag', 'Cambios sin guardar'));
				if (!ctx.lines.length) section.append(el('p', 'bsc-cart__hint', 'Agrega al menos un producto para guardar.'));
				section.append(this.button('Guardar cambios', 'save', () => this.save(ctx, false), { primary: this.primary(ctx) === 'save', disabled: mode !== 'edit' || !ctx.lines.length, busy: Boolean(ctx.busy) }));
			}
			return section;
		}

		drawLine(ctx, line, mode) {
			const row = el('li', 'bsc-cart__line');
			row.dataset.line = line.id;
			const name = label(line);
			const info = el('span', 'bsc-cart__line-info');
			info.append(el('strong', '', line.label));
			if (line.variant_key) info.append(el('span', 'bsc-cart__muted', line.variant_key));
			info.append(el('span', 'bsc-cart__muted', money(line.unit_cents) + ' c/u'));
			if (!line.available) info.append(el('span', 'bsc-cart__tag', 'Agotado'));
			const total = el('strong', 'bsc-cart__amount', money(ctx.dirty ? line.unit_cents * line.quantity : (ctx.cart.lines.find(entry => identity(entry.product) === line.id) || { total_cents: line.unit_cents * line.quantity }).total_cents));
			if (mode !== 'edit') {
				row.append(info, el('span', 'bsc-cart__muted', 'Cantidad: ' + line.quantity), total);
				return row;
			}
			const controls = el('span', 'bsc-cart__controls');
			const busy = Boolean(ctx.busy);
			const less = this.button('−', 'less:' + line.id, () => this.setQuantity(ctx, line.id, Math.max(1, line.quantity - 1)), { disabled: line.quantity <= 1, busy });
			less.setAttribute('aria-label', 'Una menos de ' + name);
			const more = this.button('+', 'more:' + line.id, () => this.setQuantity(ctx, line.id, Math.min(MAX_QUANTITY, line.quantity + 1)), { disabled: line.quantity >= MAX_QUANTITY, busy });
			more.setAttribute('aria-label', 'Una más de ' + name);
			const qty = el('input', 'bsc-cart__input bsc-cart__quantity');
			qty.type = 'number';
			qty.min = '1';
			qty.max = String(MAX_QUANTITY);
			qty.inputMode = 'numeric';
			qty.value = String(line.quantity);
			qty.dataset.key = 'quantity:' + line.id;
			qty.setAttribute('aria-label', 'Cantidad de ' + name);
			qty.addEventListener('input', () => {
				const value = Number(qty.value);
				if (qty.value !== '' && Number.isInteger(value) && value >= 1 && value <= MAX_QUANTITY) this.setQuantity(ctx, line.id, value);
			});
			// Un valor fuera de rango se corrige al salir del campo, sin descartar lo ya escrito.
			qty.addEventListener('change', () => {
				if (qty.value !== String(line.quantity)) this.paint(ctx);
			});
			const remove = this.button('Quitar', 'remove:' + line.id, () => this.remove(ctx, line.id), { busy });
			remove.setAttribute('aria-label', 'Quitar ' + name);
			controls.append(less, qty, more, remove);
			row.append(info, controls, total);
			return row;
		}

		sectionChanges(ctx) {
			const section = this.block('changes', 'Cambios de precio');
			section.classList.add('bsc-cart__block--warn');
			const list = el('ul', 'bsc-cart__changes');
			ctx.diffs.forEach(diff => {
				const row = el('li', '', diff.label + ': ');
				row.append(el('span', '', 'Antes ' + money(diff.was) + ', ahora ' + money(diff.now) + ' (' + signed(diff.now - diff.was) + ' por unidad)'));
				list.append(row);
			});
			section.append(list, el('p', 'bsc-cart__hint', 'El enlace anterior ya no sirve. Acepta el nuevo precio y prepara otro.'));
			section.append(this.button('Aceptar el nuevo precio', 'accept', () => this.accept(ctx), { primary: true, busy: Boolean(ctx.busy) }));
			return section;
		}

		sectionLink(ctx, mode) {
			const section = this.block('link', 'Enlace de compra');
			const thread = this.current;
			const link = ctx.link;
			const rows = el('dl', 'bsc-cart__facts');
			const fact = (name, value, key) => {
				const dt = el('dt', '', name);
				const dd = el('dd', '', value);
				if (key) {
					dd.tabIndex = -1;
					dd.dataset.key = key;
				}
				rows.append(dt, dd);
			};
			const channel = channelName(thread.channel);
			const sent = link && link.sent;
			const state = !link ? 'Sin enlace preparado' : sent ? 'Enlace en cola para ' + channel + '. ' + this.delivery(link.sent.delivery) : link.expired ? 'Enlace caducado' : 'Enlace preparado · ' + link.host;
			fact('Canal', thread.channel === 'web' ? 'Chat web' : channelName(thread.channel));
			const masked = mask(thread.destination);
			fact('Destino', masked ? masked : 'Este chat de ' + channel);
			fact('Estado', state, 'link-state');
			fact('Caducidad', !link ? 'Se define al preparar el enlace.' : sent ? 'Ya se envió.' : link.expired ? (formatDate(link.expires_at) ? 'Caducó el ' + formatDate(link.expires_at) : 'Caducidad no disponible') : (formatDate(link.expires_at) ? 'Vence el ' + formatDate(link.expires_at) : 'Caducidad no disponible'));
			section.append(rows);
			const reasons = this.blockers(ctx).filter(([code]) => code !== 'locked');
			const active = link && !link.expired && !link.sent;
			if (mode === 'edit') {
				if (link && link.expired) reasons.push(['expired', 'El enlace caducó: prepara uno nuevo para poder enviarlo.']);
				else if (!link && !reasons.length) reasons.push(['nolink', 'Prepara el enlace para poder enviarlo.']);
			}
			if (reasons.length) {
				const list = el('ul', 'bsc-cart__reasons');
				reasons.forEach(([, text]) => list.append(el('li', '', text)));
				section.append(list);
			}
			const blocked = mode !== 'edit' || this.blockers(ctx).length > 0;
			const busy = Boolean(ctx.busy);
			const primary = this.primary(ctx);
			const actions = el('div', 'bsc-cart__actions');
			if (ctx.stale && !ctx.diffs.length && !ctx.dirty) {
				actions.append(this.button('Recotizar', 'requote', () => this.save(ctx, true), { primary: primary === 'requote', disabled: mode !== 'edit', busy }));
			}
			actions.append(this.button('Preparar enlace', 'prepare', () => this.prepare(ctx), { primary: primary === 'prepare', disabled: blocked || Boolean(active) || Boolean(sent), busy }));
			if (ctx.uncertain && link && !sent) actions.append(this.button('Reintentar envío', 'send', () => this.send(ctx), { primary: true, disabled: blocked || link.expired, busy }));
			else actions.append(this.button('Enviar enlace', 'send', () => this.send(ctx), { primary: primary === 'send', disabled: blocked || !active, busy }));
			section.append(actions, el('p', 'bsc-cart__hint', 'Preparar no envía nada a la clienta.'), el('p', 'bsc-cart__hint', 'Enviar avisa en el chat de ' + channel + ' una sola vez.'));
			return section;
		}

		delivery(state) {
			if (state === 'delivered' || state === 'read') return 'El canal confirmó la entrega.';
			if (state === 'failed') return 'El canal no pudo entregarlo.';
			if (state === 'uncertain') return 'La entrega es incierta: revisa el historial.';
			return 'Aún no hay confirmación de entrega.';
		}

		sectionOrders(ctx) {
			const section = this.block('orders', 'Pedidos');
			const orders = ctx.orders;
			const text = {
				idle: 'Cargando pedidos…', loading: 'Cargando pedidos…', empty: 'Esta conversación no tiene pedidos.',
				unverified: 'Se muestran cuando la identidad de la clienta está verificada.', unavailable: 'Los pedidos no están disponibles para esta conversación.'
			}[orders.status];
			if (text) section.append(el('p', 'bsc-cart__hint', text));
			if (orders.status === 'error') {
				section.append(el('p', 'bsc-cart__hint', 'No se pudieron cargar los pedidos.'), this.button('Reintentar pedidos', 'orders-retry', () => this.loadOrders(ctx)));
			}
			if (orders.status === 'ready') {
				const list = el('ul', 'bsc-cart__orders');
				orders.items.forEach(order => list.append(this.drawOrder(order)));
				section.append(list);
			}
			return section;
		}

		// El pago manda: sin pago acreditado no se muestra ningún despacho, y una guía no confirma la entrega.
		drawOrder(order) {
			const row = el('li', 'bsc-cart__order');
			row.dataset.order = order.number;
			row.append(el('strong', '', 'Pedido ' + order.number));
			// Sin pago acreditado solo se muestra el estado del pago: el estado del pedido podría leerse como despacho.
			if (order.payment === 'paid') {
				const state = Object.prototype.hasOwnProperty.call(ORDER_STATE, order.state) ? ORDER_STATE[order.state] : 'Pedido en proceso';
				row.append(el('span', 'bsc-cart__muted', state + ' · ' + money(order.total_cents)));
			}
			row.append(el('span', 'bsc-cart__tag', PAYMENT[order.payment]));
			if (order.payment === 'paid') {
				row.append(el('span', 'bsc-cart__muted', 'Despacho según bodega: ' + order.shipping), el('span', 'bsc-cart__muted', 'Una guía no confirma la entrega.'));
			} else {
				const note = { review: 'No se despacha mientras el pago siga en revisión.', pending: 'Aún no hay despacho: falta el pago.', failed: 'Sin despacho hasta que el pago se acredite.', refunded: 'Sin despacho: el pago fue reembolsado.' }[order.payment];
				row.append(el('span', 'bsc-cart__muted', note));
			}
			return row;
		}
	}

	ns.Cart = Cart;
})(globalThis);
