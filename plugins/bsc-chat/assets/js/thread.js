(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	const element = (tag, cls, text) => {
		const node = document.createElement(tag);
		if (cls) node.className = cls;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const delivery = {
		pending: 'Pendiente', received: 'Recibido', in_flight: 'En proceso',
		accepted: 'Aceptado', delivered: 'Entregado', read: 'Leído',
		failed: 'Falló el envío', uncertain: 'Por confirmar · Revisa antes de reenviar',
		cancelled: 'Cancelado', internal: 'Interno'
	};
	class ThreadHistory {
		constructor({ root: container, history, loadBefore, markRead, onRevoke, sampleImage }) {
			this.root = container;
			this.history = history;
			this.loadBefore = loadBefore;
			this.markRead = markRead;
			this.onRevoke = onRevoke;
			this.sampleImage = sampleImage;
			this.id = null;
			this.items = [];
			this.next = null;
			this.generation = 0;
			this.read = 0;
			this.readPending = false;
			this.pending = false;
			this.frame = null;
			this.onScroll = () => this.scheduleRead();
			history.addEventListener('scroll', this.onScroll, { passive: true });
			this.onVisibility = () => this.scheduleRead();
			document.addEventListener('visibilitychange', this.onVisibility);
			if (root.ResizeObserver) {
				this.resize = new ResizeObserver(() => this.scheduleRead());
				this.resize.observe(history);
			}
		}
		clear() {
			this.generation++;
			this.controller?.abort();
			this.controller = new AbortController();
			this.id = null;
			this.items = [];
			this.next = null;
			this.read = 0;
			this.readPending = false;
			this.pending = false;
			this.unseen = false;
			this.history.replaceChildren();
		}
		open(id, page) {
			this.clear();
			this.id = id;
			this.items = this.merge([], page?.items || []);
			this.next = page?.next_cursor || null;
			this.render();
			this.history.scrollTop = this.history.scrollHeight;
			this.scheduleRead();
		}
		merge(first, second) {
			const bySequence = new Map();
			const withoutSequence = [];
			for (const item of [...first, ...second]) {
				if (!item || item.kind === 'note') continue;
				if (Number.isInteger(item.sequence)) bySequence.set(item.sequence, item);
				else withoutSequence.push(item);
			}
			return [...bySequence.values()].sort((a, b) => a.sequence - b.sequence).concat(withoutSequence);
		}
		atEnd() {
			const h = this.history;
			return h.scrollHeight - h.scrollTop - h.clientHeight < 32;
		}
		update(id, items) {
			if (id !== this.id) return;
			const end = this.atEnd();
			const anchor = this.anchor();
			const old = new Set(this.items.map(item => item.sequence ?? item.id ?? item));
			const added = items.some(item => item.kind !== 'note' && !old.has(item.sequence ?? item.id ?? item));
			this.items = this.merge(this.items, items);
			this.unseen = this.unseen || (!end && added);
			this.render();
			if (end) { this.history.scrollTop = this.history.scrollHeight; this.unseen = false; this.removeNotice(); }
			else this.restore(anchor);
			this.scheduleRead();
		}
		anchor() {
			const top = this.history.getBoundingClientRect().top;
			const node = Array.from(this.history.querySelectorAll('[data-message-index]')).find(n => n.getBoundingClientRect().bottom > top);
			return node ? { index: node.dataset.messageIndex, top: node.getBoundingClientRect().top - top } : null;
		}
		restore(anchor, index = anchor?.index) {
			if (!anchor) return;
			const node = this.history.querySelector('[data-message-index="' + index + '"]');
			if (node) this.history.scrollTop += node.getBoundingClientRect().top - this.history.getBoundingClientRect().top - anchor.top;
		}
		control(label, fn) {
			const button = element('button', 'bsc-chat__button', label);
			button.type = 'button';
			button.addEventListener('click', fn);
			return button;
		}
		loading() {
			this.clear();
			this.history.append(element('p', 'bsc-chat__empty', 'Cargando historial…'));
		}
		error(retry) {
			this.clear();
			this.history.append(element('p', 'bsc-chat__empty', 'No se pudo cargar el historial.'), this.control('Reintentar', retry));
		}
		revoke() {
			this.clear();
			this.history.append(element('p', 'bsc-chat__empty', 'Tu sesión o permiso ya no está disponible.'));
		}
		async older() {
			if (!this.next || this.pending || !this.loadBefore) return;
			const generation = this.generation;
			this.pending = true;
			const button = this.history.querySelector('[data-older]');
			if (button) { button.disabled = true; button.textContent = 'Cargando mensajes anteriores…'; }
			try {
				const page = await this.loadBefore(this.id, this.next, this.controller.signal);
				if (generation !== this.generation) return;
				const anchor = this.anchor();
				const previous = anchor && this.items[Number(anchor.index)];
				this.items = this.merge(page.items || [], this.items);
				this.next = page.next_cursor || null;
				this.render();
				const index = previous ? this.items.findIndex(item => item === previous) : -1;
				if (index >= 0) this.restore(anchor, index);
			} catch (error) {
				if (generation !== this.generation || error.name === 'AbortError') return;
				if ([401, 403].includes(error.status)) { this.revoke(); this.onRevoke?.(); return; }
				if (button) { button.disabled = false; button.textContent = 'Reintentar mensajes anteriores'; }
			} finally {
				if (generation === this.generation) { this.pending = false; this.scheduleRead(); }
			}
		}
		render() {
			const h = this.history;
			h.replaceChildren();
			if (this.next) {
				const older = this.control('Cargar mensajes anteriores', () => this.older());
				older.dataset.older = '';
				h.append(older);
			}
			if (!this.items.length) h.append(element('p', 'bsc-chat__empty', 'Todavía no hay mensajes.'));
			let day = '';
			this.items.forEach((message, index) => {
				const date = new Date(message.at);
				const valid = !Number.isNaN(date.getTime());
				const key = valid ? date.toLocaleDateString('es-CO') : '';
				if (key && key !== day) {
					const today = new Date().toLocaleDateString('es-CO');
					h.append(element('div', 'bsc-chat__day', key === today ? 'Hoy' : key));
					day = key;
				}
				const outgoing = message.author !== 'customer';
				const event = message.kind === 'event' || message.author === 'system';
				const item = element('div', 'bsc-chat__message' + (outgoing ? ' bsc-chat__message--out' : '') + (event ? ' bsc-chat__message--event' : ''));
				item.dataset.messageIndex = String(index);
				const bubble = element('div', 'bsc-chat__bubble');
				if (event) bubble.append(element('strong', '', 'Evento interno · '));
				// La tarjeta de muestra solo corresponde al mensaje de demostración.
				if (this.id === 'demo-0' && message.author === 'bot' && message.body?.startsWith('Aceite')) {
					const card = element('div', 'bsc-chat__message-card');
					const art = element('span', 'bsc-chat__product-art');
					art.setAttribute('aria-hidden', 'true');
					const images = ['oil', 'foam'].map(key => this.sampleImage?.(key)).filter(Boolean);
					if (images.length) { art.classList.add('bsc-chat__product-art--image'); art.append(...images); }
					card.append(art, element('strong', '', 'Doble limpieza · $169.800'));
					bubble.append(card);
				}
				if (message.kind === 'photo') bubble.append(element('p', 'bsc-chat__channel', 'Imagen no disponible.'));
				if (message.kind === 'product') bubble.append(element('strong', '', 'Producto'));
				if (message.kind === 'unsupported') bubble.append(element('p', 'bsc-chat__channel', 'Contenido no compatible.'));
				bubble.append(element('span', '', message.kind === 'link' ? 'Enlace de compra' : message.body || ''));
				const time = valid ? date.toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', hour12: false }) : 'Hora no disponible';
				const author = outgoing && !event ? (message.actor_name || (message.author === 'bot' ? 'Asistente BSC' : 'Asesora')) + ' · ' : '';
				const status = delivery[message.delivery] ? ' · ' + delivery[message.delivery] : '';
				item.append(bubble, element('span', 'bsc-chat__time', author + time + status));
				h.append(item);
			});
			if (this.unseen) this.showNotice();
		}
		showNotice() {
			const button = this.control('Mensajes nuevos · Ir al último', () => {
				this.unseen = false;
				this.removeNotice();
				this.history.scrollTop = this.history.scrollHeight;
				this.scheduleRead();
			});
			button.classList.add('bsc-chat__new-messages');
			this.history.append(button);
		}
		removeNotice() { this.history.querySelector('.bsc-chat__new-messages')?.remove(); }
		scheduleRead() {
			if (this.frame !== null) return;
			this.frame = requestAnimationFrame(() => { this.frame = null; this.visibleRead(); });
		}
		async visibleRead() {
			const h = this.history;
			if (!this.id || h.closest('[hidden], [inert]') || getComputedStyle(h).visibility !== 'visible' || !this.markRead || this.readPending || document.visibilityState === 'hidden' || !h.clientHeight) return;
			const bounds = h.getBoundingClientRect();
			let sequence = this.read;
			h.querySelectorAll('[data-message-index]').forEach(node => {
				const rect = node.getBoundingClientRect();
				if (rect.bottom > Math.max(bounds.top, 0) && rect.top < Math.min(bounds.bottom, root.innerHeight)) {
					const item = this.items[Number(node.dataset.messageIndex)];
					if (Number.isInteger(item?.sequence)) sequence = Math.max(sequence, item.sequence);
				}
			});
			if (sequence <= this.read) return;
			const generation = this.generation;
			this.readPending = true;
			try {
				await this.markRead(this.id, sequence);
				if (generation === this.generation) {
					this.read = sequence;
					this.readPending = false;
					this.scheduleRead();
				}
			} catch (error) {
				if (generation === this.generation && [401, 403].includes(error.status)) { this.revoke(); this.onRevoke?.(); }
			} finally {
				if (generation === this.generation) this.readPending = false;
			}
		}
		destroy() {
			this.clear();
			if (this.frame !== null) cancelAnimationFrame(this.frame);
			this.resize?.disconnect();
			this.history.removeEventListener('scroll', this.onScroll);
			document.removeEventListener('visibilitychange', this.onVisibility);
		}
	}
	ns.ThreadHistory = ThreadHistory;
})(globalThis);
