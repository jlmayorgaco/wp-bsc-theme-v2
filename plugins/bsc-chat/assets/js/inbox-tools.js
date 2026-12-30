(function (root) {
	'use strict';
	// Productividad de la bandeja (CX06): respuestas rápidas con «/», adjuntos con aviso, etiquetas,
	// posponer, filtros guardados y atajos. Todo texto del servidor entra con textContent.
	const ns = root.BscChat = root.BscChat || {};
	const MENU_LIMIT = 8;
	const SNOOZE_CHOICES = [['1 hora', 3600], ['3 horas', 10800], ['Mañana a las 9:00', 'tomorrow']];
	const SHORTCUTS = [
		['Alt+R', 'Ir a la respuesta'],
		['Alt+B', 'Ir a la búsqueda'],
		['Alt+P', 'Posponer el chat'],
		['Alt+E', 'Etiquetar el chat'],
		['/', 'Respuestas rápidas al inicio de la respuesta']
	];
	const WARNINGS = {
		out_of_stock: 'Este producto está agotado. ¿Quieres enviarlo de todos modos?',
		coupon_unavailable: 'Este cupón no está vigente. ¿Quieres enviarlo de todos modos?'
	};
	const element = (tag, cls, text) => {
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
	// Hora de regreso en segundos Unix: una duración fija o las 9:00 locales del día siguiente.
	function untilFor(choice, now) {
		if (typeof choice === 'number') return Math.floor(now / 1000) + choice;
		const next = new Date(now);
		next.setDate(next.getDate() + 1);
		next.setHours(9, 0, 0, 0);
		return Math.floor(next.getTime() / 1000);
	}
	function insert(input, text) {
		const start = input.selectionStart === null ? input.value.length : input.selectionStart;
		const end = input.selectionEnd === null ? start : input.selectionEnd;
		input.value = (input.value.slice(0, start) + text + input.value.slice(end)).slice(0, input.maxLength > 0 ? input.maxLength : undefined);
		input.setSelectionRange(Math.min(input.value.length, start + text.length), Math.min(input.value.length, start + text.length));
		input.dispatchEvent(new Event('input', { bubbles: true }));
	}

	/**
	 * Herramientas de la bandeja sobre un contenedor existente.
	 * Recibe un cliente con request(path, opciones) y thread() con el id del hilo abierto.
	 */
	class InboxTools {
		constructor({ root: container, client, thread, can = () => true, announce = () => {}, now = () => Date.now() }) {
			this.root = container;
			this.client = client;
			this.thread = thread;
			this.can = can;
			this.announce = announce;
			this.now = now;
			this.menu = null;
			this.items = [];
			this.active = -1;
			this.abort = null;
			this.timer = null;
			this.generation = 0;
			this.suppress = false;
			this.onInput = (event) => this.input(event);
			this.onKey = (event) => this.key(event);
			this.onFocusOut = (event) => { if (this.menu && !this.menu.contains(event.relatedTarget)) this.close(); };
			this.onGlobal = (event) => this.shortcut(event);
		}
		mount() {
			this.root.addEventListener('input', this.onInput);
			this.root.addEventListener('keydown', this.onKey);
			this.root.addEventListener('focusout', this.onFocusOut);
			document.addEventListener('keydown', this.onGlobal);
		}
		destroy() {
			this.root.removeEventListener('input', this.onInput);
			this.root.removeEventListener('keydown', this.onKey);
			this.root.removeEventListener('focusout', this.onFocusOut);
			document.removeEventListener('keydown', this.onGlobal);
			this.close();
		}
		post(path, body) {
			return this.client.request(path, { method: 'POST', body, key: uuid() });
		}
		composer() {
			return this.root.querySelector('.bsc-chat__form textarea');
		}
		// «/» al inicio y sin espacios abre las sugerencias; cualquier otro texto las cierra.
		input(event) {
			const field = event.target;
			// Insertar una respuesta dispara «input»: si su texto empieza por «/» no debe reabrir el menú.
			if (this.suppress || !(field instanceof HTMLTextAreaElement) || !field.closest('.bsc-chat__form') || field.closest('.bsc-chat__form--note')) return;
			if (!/^\/[A-Za-z0-9_-]{0,31}$/.test(field.value)) { this.close(); return; }
			root.clearTimeout(this.timer);
			this.timer = root.setTimeout(() => this.search(field), 150);
		}
		async search(field) {
			if (this.abort) this.abort.abort();
			this.abort = new AbortController();
			const generation = ++this.generation;
			try {
				const result = await this.client.request('quick-replies', { query: { q: field.value }, signal: this.abort.signal });
				if (generation !== this.generation || !field.value.startsWith('/')) return;
				this.show(field, Array.isArray(result.items) ? result.items.slice(0, MENU_LIMIT) : []);
			} catch (error) {
				if (error && error.name === 'AbortError') return;
				this.close();
				this.announce('No se pudieron cargar las respuestas rápidas.');
			}
		}
		show(field, items) {
			this.close(false);
			if (!items.length) { this.announce('No hay respuestas rápidas con ese atajo.'); return; }
			const menu = element('ul', 'bsc-tools__menu');
			menu.setAttribute('role', 'listbox');
			menu.setAttribute('aria-label', 'Respuestas rápidas');
			menu.id = 'bsc-tools-menu';
			items.forEach((item, index) => {
				const row = element('li', 'bsc-tools__option');
				row.setAttribute('role', 'option');
				row.id = 'bsc-tools-option-' + index;
				row.append(element('strong', 'bsc-tools__shortcut', '/' + item.shortcut), element('span', 'bsc-tools__preview', item.body));
				row.addEventListener('mousedown', (event) => { event.preventDefault(); this.pick(field, item); });
				menu.append(row);
			});
			field.after(menu);
			// Patrón combobox con lista: el rol solo existe mientras el menú está abierto.
			field.setAttribute('role', 'combobox');
			field.setAttribute('aria-autocomplete', 'list');
			field.setAttribute('aria-haspopup', 'listbox');
			field.setAttribute('aria-controls', menu.id);
			field.setAttribute('aria-expanded', 'true');
			this.menu = menu;
			this.items = items;
			this.field = field;
			this.highlight(0);
			this.announce(items.length + ' respuestas rápidas. Usa las flechas y Enter.');
		}
		highlight(index) {
			if (!this.menu) return;
			this.active = (index + this.items.length) % this.items.length;
			Array.from(this.menu.children).forEach((row, i) => row.setAttribute('aria-selected', String(i === this.active)));
			this.field.setAttribute('aria-activedescendant', 'bsc-tools-option-' + this.active);
		}
		pick(field, item) {
			this.suppress = true;
			try {
				field.value = '';
				insert(field, item.body);
			} finally {
				this.suppress = false;
			}
			this.close();
			field.focus();
		}
		close(clear = true) {
			if (clear) { if (this.abort) this.abort.abort(); root.clearTimeout(this.timer); this.generation++; }
			if (this.menu) {
				if (this.field) ['role', 'aria-autocomplete', 'aria-haspopup', 'aria-controls', 'aria-expanded', 'aria-activedescendant'].forEach(name => this.field.removeAttribute(name));
				this.menu.remove();
			}
			this.menu = null;
			this.items = [];
			this.active = -1;
		}
		key(event) {
			if (!this.menu) return;
			if (event.key === 'ArrowDown') { event.preventDefault(); this.highlight(this.active + 1); }
			else if (event.key === 'ArrowUp') { event.preventDefault(); this.highlight(this.active - 1); }
			else if (event.key === 'Enter' || event.key === 'Tab') {
				if (event.isComposing || event.ctrlKey || event.metaKey) return;
				event.preventDefault();
				this.pick(this.field, this.items[this.active]);
			} else if (event.key === 'Escape') { event.stopPropagation(); this.close(); }
		}
		// Atajos con Alt: no compiten con el teclado del sistema ni con escribir texto.
		shortcut(event) {
			if (!event.altKey || event.ctrlKey || event.metaKey || event.isComposing) return;
			const key = event.key.toLowerCase();
			const target = { r: () => this.composer(), b: () => document.querySelector('input[type="search"]'), p: () => this.root.querySelector('[data-tools-snooze]'), e: () => this.root.querySelector('[data-tools-tag]') }[key];
			const node = target && target();
			if (!node) return;
			event.preventDefault();
			node.focus();
		}
		/**
		 * Prepara el adjunto de un producto o cupón. Si el servidor avisa (agotado, cupón vencido),
		 * pide confirmación antes de insertarlo. Resuelve a verdadero si se insertó.
		 */
		async attach(kind, value, variation) {
			const field = this.composer();
			if (!field) return false;
			const path = 'attachments/' + (kind === 'coupon' ? 'coupon' : 'product');
			const query = kind === 'coupon' ? { code: String(value) } : { product_id: Number(value) };
			// Un producto variable se adjunta con su variación exacta.
			if (kind !== 'coupon' && Number(variation) > 0) query.variation_id = Number(variation);
			let found;
			try {
				found = await this.client.request(path, { query });
			} catch (error) {
				this.announce(error && error.status === 404 ? 'No existe ese adjunto.' : 'No se pudo preparar el adjunto.');
				return false;
			}
			if (found.warning && !(await this.confirm(WARNINGS[found.warning] || 'Hay un aviso sobre este adjunto. ¿Continuar?'))) return false;
			insert(field, found.kind === 'coupon' ? 'Tu cupón: ' + found.code : found.label + ' ' + found.url);
			field.focus();
			return true;
		}
		// Diálogo modal en línea, sin confirm() nativo: atrapa el foco, Escape cancela y el foco vuelve al origen.
		confirm(message) {
			return new Promise((resolve) => {
				const origin = document.activeElement;
				const box = element('div', 'bsc-tools__confirm');
				const text = element('p', 'bsc-tools__warning', message);
				text.id = 'bsc-tools-confirm-text';
				box.setAttribute('role', 'alertdialog');
				box.setAttribute('aria-modal', 'true');
				box.setAttribute('aria-label', 'Confirmar adjunto');
				box.setAttribute('aria-describedby', text.id);
				const yes = element('button', 'bsc-tools__button bsc-tools__button--primary', 'Enviar de todos modos');
				const no = element('button', 'bsc-tools__button', 'Cancelar');
				[yes, no].forEach(b => { b.type = 'button'; });
				// Un clic o el foco fuera del diálogo lo cancela: la promesa nunca queda pendiente.
				const outside = (event) => { if (!box.contains(event.target)) done(false); };
				const done = (value) => {
					document.removeEventListener('pointerdown', outside, true);
					document.removeEventListener('focusin', outside, true);
					box.remove();
					if (origin && origin.focus) origin.focus();
					resolve(value);
				};
				yes.addEventListener('click', () => done(true));
				no.addEventListener('click', () => done(false));
				box.addEventListener('keydown', (event) => {
					if (event.key === 'Escape') { event.stopPropagation(); done(false); return; }
					if (event.key !== 'Tab') return;
					// Trampa de foco entre los dos botones.
					const edge = event.shiftKey ? yes : no;
					if (document.activeElement === edge) { event.preventDefault(); (event.shiftKey ? no : yes).focus(); }
				});
				box.append(text, yes, no);
				(this.composer() || this.root).after(box);
				document.addEventListener('pointerdown', outside, true);
				document.addEventListener('focusin', outside, true);
				no.focus();
			});
		}
		async snooze(choice) {
			const id = this.thread();
			if (!id) return false;
			const until = untilFor(choice, this.now());
			try {
				await this.post('threads/' + encodeURIComponent(id) + '/snooze', { until });
			} catch (error) {
				this.announce('No se pudo posponer el chat.');
				return false;
			}
			this.announce('Chat pospuesto. Volverá a la hora indicada o si la clienta escribe.');
			return true;
		}
		async tag(action, name) {
			const id = this.thread();
			if (!id || !name.trim()) return null;
			try {
				const result = await this.post('threads/' + encodeURIComponent(id) + '/tags', { action, tag: name.trim() });
				return Array.isArray(result.tags) ? result.tags : [];
			} catch (error) {
				this.announce(error && error.status === 409 ? 'Se alcanzó el máximo de etiquetas.' : 'No se pudo guardar la etiqueta.');
				return null;
			}
		}
		saveFilter(name, filter) {
			return this.post('filters', Object.assign({ name }, filter));
		}
		deleteFilter(name) {
			return this.post('filters/delete', { name });
		}
		/** Barra con posponer, etiqueta y ayuda de atajos. La dibuja quien monta la pantalla. */
		toolbar() {
			const bar = element('div', 'bsc-tools__bar');
			bar.setAttribute('role', 'group');
			bar.setAttribute('aria-label', 'Herramientas de la conversación');
			const select = element('select', 'bsc-tools__select');
			select.setAttribute('aria-label', 'Posponer hasta');
			select.dataset.toolsSnooze = '';
			select.append(new Option('Posponer hasta…', ''));
			SNOOZE_CHOICES.forEach(([label, value]) => select.append(new Option(label, String(value))));
			// Elegir la hora no pospone: las flechas del selector cambian el valor sin enviar nada.
			const go = element('button', 'bsc-tools__button', 'Posponer');
			go.type = 'button';
			go.disabled = true;
			select.addEventListener('change', () => { go.disabled = !select.value; });
			go.addEventListener('click', async () => {
				const raw = select.value;
				if (!raw) return;
				go.disabled = true;
				if (await this.snooze(raw === 'tomorrow' ? raw : Number(raw))) select.value = '';
				go.disabled = !select.value;
			});
			const tag = element('input', 'bsc-tools__input');
			tag.type = 'text';
			tag.maxLength = 24;
			tag.placeholder = 'Etiqueta';
			tag.setAttribute('aria-label', 'Añadir etiqueta');
			tag.dataset.toolsTag = '';
			const list = element('ul', 'bsc-tools__tags');
			// Recibe la lista de pares { tag, label } y dibuja solo el texto visible.
			const draw = (tags) => {
				list.replaceChildren(...tags.map((name) => {
					// Cada etiqueta llega como { tag: clave plegada, label: texto visible }.
					const item = element('li', 'bsc-tools__tag', name.label);
					const remove = element('button', 'bsc-tools__remove', '×');
					remove.type = 'button';
					remove.setAttribute('aria-label', 'Quitar etiqueta ' + name.label);
					remove.addEventListener('click', async () => { const next = await this.tag('remove', name.tag); if (next) draw(next); });
					item.append(remove);
					return item;
				}));
			};
			tag.addEventListener('keydown', async (event) => {
				if (event.key !== 'Enter' || event.isComposing) return;
				event.preventDefault();
				const next = await this.tag('add', tag.value);
				if (next) { tag.value = ''; draw(next); }
			});
			const help = element('details', 'bsc-tools__help');
			help.append(element('summary', undefined, 'Atajos'));
			const dl = element('dl');
			SHORTCUTS.forEach(([keys, label]) => dl.append(element('dt', undefined, keys), element('dd', undefined, label)));
			help.append(dl);
			bar.append(select, go, tag, list, help);
			return bar;
		}
	}
	ns.InboxTools = InboxTools;
	ns.InboxTools.untilFor = untilFor;
})(globalThis);
