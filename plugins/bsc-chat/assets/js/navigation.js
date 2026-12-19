(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	// Nivel de cada vista: lista (0) → chat (1) → bolsa (2).
	const DEPTH = { list: 0, chat: 1, detail: 2 };
	const PARENT = { chat: 'list', detail: 'chat' };
	const FALLBACK = { list: '[data-search]', chat: '[data-thread-title]', detail: '[data-detail-title]' };
	const SCROLLERS = '[data-rows], [data-history], [data-detail]';
	const PHONE_MAX = 760;
	const TABLET_MAX = 1120;

	/**
	 * Recorrido lista → chat → bolsa para móvil y tableta.
	 * Hasta 760 px una vista por vez; de 761 a 1120 la bolsa sustituye al chat; desde 1121 se ven los tres paneles.
	 * Al volver restaura foco y posición (el borrador vive en el DOM del compositor, que no se destruye).
	 * El historial del navegador solo recibe {bscChat, d}: nunca nombres, cuerpos ni identificadores.
	 */
	class Navigation {
		constructor({ root: container, workspace, scrollers, fallback, onChange, viewport = root.visualViewport || null }) {
			this.root = container;
			this.workspace = workspace;
			this.scrollers = scrollers || (() => Array.from(workspace.querySelectorAll(SCROLLERS)));
			this.fallback = fallback || ((view) => workspace.querySelector(FALLBACK[view]));
			this.onChange = onChange || (() => {});
			this.viewport = viewport;
			this.view = DEPTH[workspace.dataset.view] === undefined ? 'list' : workspace.dataset.view;
			this.snapshots = new Map();
			this.alive = true;
			this.mode = this.measure();
			this.root.dataset.layout = this.mode;
			const previous = root.history.state && typeof root.history.state === 'object' ? root.history.state : {};
			// Identifica las entradas de historial creadas por esta instancia: tras recargar, las anteriores no tienen datos.
			this.nonce = Math.floor(Math.random() * 1e9);
			root.history.replaceState({ ...previous, bscChat: this.view, d: 0, n: this.nonce }, '');
			this.onPop = (event) => this.pop(event.state);
			this.onViewport = () => this.syncKeyboard();
			this.onFocus = () => this.reveal();
			root.addEventListener('popstate', this.onPop);
			this.observer = typeof ResizeObserver === 'function' ? new ResizeObserver(() => this.refresh()) : null;
			this.observer?.observe(this.root);
			if (!this.observer) root.addEventListener('resize', this.onViewport);
			this.viewport?.addEventListener('resize', this.onViewport);
			this.viewport?.addEventListener('scroll', this.onViewport);
			this.root.addEventListener('focusin', this.onFocus);
			this.syncKeyboard();
		}

		measure() {
			// Ancho de contenido, igual que el contenedor de @container: sin bordes ni relleno (p. ej. área segura).
			const style = root.getComputedStyle(this.root);
			const width = this.root.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0);
			if (width <= PHONE_MAX) return 'phone';
			return width <= TABLET_MAX ? 'tablet' : 'desktop';
		}

		// Se llama al cambiar el tamaño del contenedor: orientación, zoom o barras del navegador.
		refresh() {
			if (!this.alive) return;
			const mode = this.measure();
			if (mode !== this.mode) {
				this.mode = mode;
				this.root.dataset.layout = mode;
				this.onChange(this.view, mode);
			}
			this.syncKeyboard();
		}

		// El teclado se mide con visualViewport; sin él no hay reserva y el CSS usa 100dvh.
		syncKeyboard() {
			if (!this.alive) return;
			const viewport = this.viewport;
			let inset = 0;
			if (viewport && typeof viewport.height === 'number') {
				inset = Math.max(0, Math.round(root.innerHeight - viewport.height - (viewport.offsetTop || 0)));
			}
			// Por debajo de 80 px es una barra del navegador, no un teclado.
			const open = inset >= 80;
			this.root.style.setProperty('--bsc-keyboard', (open ? inset : 0) + 'px');
			const wanted = open ? 'open' : 'closed';
			if (this.root.dataset.keyboard !== wanted) {
				this.root.dataset.keyboard = wanted;
				if (open) this.reveal();
			}
		}

		// Mantiene a la vista el campo activo y su botón de envío.
		reveal() {
			if (!this.alive || this.root.dataset.keyboard !== 'open') return;
			const active = this.root.ownerDocument.activeElement;
			const composer = active && active.closest ? active.closest('.bsc-chat__composer') : null;
			if (!composer) return;
			const submit = composer.querySelector('button[type=submit]');
			(submit || active).scrollIntoView({ block: 'nearest', inline: 'nearest' });
		}

		remember(view) {
			const active = this.root.ownerDocument.activeElement;
			const inside = active && active !== this.root.ownerDocument.body && this.workspace.contains(active) ? active : null;
			this.snapshots.set(view, {
				focus: inside,
				selector: this.selectorFor(inside),
				scroll: this.scrollers().map((node) => [node, node.scrollTop])
			});
		}

		selectorFor(node) {
			const keyed = node && node.closest ? node.closest('[data-id], [data-nav-control]') : null;
			if (!keyed) return null;
			if (keyed.dataset.id !== undefined) return '[data-id="' + root.CSS.escape(keyed.dataset.id) + '"]';
			return '[data-nav-control="' + root.CSS.escape(keyed.dataset.navControl) + '"]';
		}

		restore(view) {
			const snapshot = this.snapshots.get(view);
			this.snapshots.delete(view);
			let target = null;
			if (snapshot) {
				for (const [node, top] of snapshot.scroll) node.scrollTop = top;
				target = snapshot.focus && snapshot.focus.isConnected ? snapshot.focus : null;
				// La app redibuja filas, cabecera y bolsa: se reencuentra el control equivalente por su atributo data-*.
				if (!target && snapshot.selector) target = this.workspace.querySelector(snapshot.selector);
			}
			return target || this.fallback(view);
		}

		needsHistory(view) {
			if (this.mode === 'phone') return DEPTH[view] > 0;
			return this.mode === 'tablet' && view === 'detail';
		}

		/** Cambia de vista. Hacia dentro es nueva (el llamador enfoca); hacia fuera restaura. */
		show(view, { focus = true } = {}) {
			if (!this.alive || DEPTH[view] === undefined || view === this.view) return;
			const from = this.view;
			const deeper = DEPTH[view] > DEPTH[from];
			this.remember(from);
			if (deeper) {
				for (const name of Object.keys(DEPTH)) if (DEPTH[name] >= DEPTH[view]) this.snapshots.delete(name);
			}
			this.apply(view);
			const state = root.history.state && typeof root.history.state === 'object' ? root.history.state : {};
			const pushed = Number.isInteger(state.d) ? state.d : 0;
			if (deeper && this.needsHistory(view)) {
				root.history.pushState({ bscChat: view, d: pushed + 1, n: this.nonce }, '');
			} else {
				root.history.replaceState({ ...state, bscChat: view }, '');
			}
			if (focus) this.focusAfterPaint(deeper ? this.fallback(view) : this.restore(view));
			this.onChange(view, this.mode);
		}

		/** Botón Volver: usa el historial si la vista actual lo creó; si no, sube un nivel. */
		back() {
			const parent = PARENT[this.view];
			if (!parent || !this.alive) return;
			const state = root.history.state;
			if (state && state.bscChat === this.view && state.d > 0) root.history.back();
			else this.show(parent);
		}

		pop(state) {
			if (!this.alive || !state || DEPTH[state.bscChat] === undefined) return;
			// Una entrada de profundidad > 0 de otra instancia (recarga) no tiene datos: se trata como la lista.
			if (state.d > 0 && state.n !== this.nonce) {
				state = { bscChat: 'list', d: 0, n: this.nonce };
				root.history.replaceState(state, '');
			}
			if (state.bscChat === this.view) return;
			const from = this.view;
			this.remember(from);
			this.apply(state.bscChat);
			this.focusAfterPaint(this.restore(state.bscChat));
			this.onChange(state.bscChat, this.mode);
		}

		apply(view) {
			this.view = view;
			this.workspace.dataset.view = view;
		}

		focusAfterPaint(target) {
			if (!target) return;
			root.requestAnimationFrame(() => { if (this.alive && target.isConnected) target.focus({ preventScroll: true }); });
		}

		/** Permiso retirado o cierre: sin escuchas ni datos retenidos. */
		destroy() {
			if (!this.alive) return;
			this.alive = false;
			root.removeEventListener('popstate', this.onPop);
			root.removeEventListener('resize', this.onViewport);
			this.viewport?.removeEventListener('resize', this.onViewport);
			this.viewport?.removeEventListener('scroll', this.onViewport);
			this.root.removeEventListener('focusin', this.onFocus);
			this.observer?.disconnect();
			this.snapshots.clear();
		}
	}
	ns.Navigation = Navigation;
}(window));
