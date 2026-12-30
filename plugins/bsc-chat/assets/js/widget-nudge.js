/**
 * Invitaciones proactivas del widget web (CX03).
 *
 * Ofrece ayuda solo ante una señal y una sola vez por sesión de la pestaña. No decide qué decir ni cuánto falta: el
 * servidor entrega el texto (con el monto exacto) y este módulo lo pinta con textContent. Si la respuesta no trae el
 * texto, la acción y el cierre, o el aviso de envío gratis no trae un monto, no se muestra nada.
 *
 * Reglas que cumple este módulo:
 * - Nunca al entrar: la primera consulta espera `settleMs`. Nunca en pago ni en la cuenta (páginas no admitidas).
 * - Una por sesión: la marca `shown` queda en sessionStorage (solo ese valor y lo que se pidió descartar) y vale para
 *   todas las páginas de la pestaña. Sin sessionStorage no hay invitación. Nada en localStorage ni en cookies.
 * - Nunca mientras la visitante escribe (o tiene el foco en cualquier campo de la página), con el chat abierto, con el aviso de cookies a la vista o con la pestaña
 *   oculta; si alguno ocurre con la invitación visible, se retira. Tras actividad en el chat espera `cooldownMs`.
 * - Se descarta con Escape o con el botón de cierre, y no vuelve. No roba el foco (no llama a focus()) y no suena.
 * - Con `prefers-reduced-motion: reduce` no lleva la clase de animación. La hoja de estilos (widget.css) anima solo
 *   con `is-animated`.
 * - Privacidad: la espera de entrada no observa nada de la visitante. La permanencia en una ficha y la vuelta al
 *   carrito sí son comportamiento: solo cuentan con consentimiento analítico (o si la política no lo exige), y lo que
 *   se recuerda del carrito (`cart_visited`, `cart_left`) se borra al retirarse el consentimiento. Este módulo no
 *   mide ni envía nada por su cuenta: la única salida es `env.request(señal)`, que pone el widget.
 *
 * Sin innerHTML ni estilos en línea. Los únicos atributos que escribe son role, type, aria-label y data-kind.
 */
(function (root) {
	'use strict';

	const KEY = 'bsc-web-nudge';
	const KINDS = ['free_shipping', 'cart_idle', 'product_dwell'];
	const PAGES = ['product', 'category', 'cart', 'home', 'other'];
	const BEHAVIOR = ['dwell', 'cart_return'];
	const MAX_TEXT = 220;
	const MAX_LABEL = 40;
	const AMOUNT = /\$\s?[0-9]/;
	const DEFAULTS = {
		settleMs: 15000,
		dwellMs: 45000,
		cooldownMs: 120000,
		retryMs: 2000,
		staleMs: 180000,
		checkMs: 1000,
		textDelayMs: 50
	};

	/** Texto plano permitido: una línea, sin marcado, marcadores ni caracteres de control o de formato. '' si no cumple. */
	function plain(value, max) {
		if (typeof value !== 'string') return '';
		const text = value.replace(/\s+/g, ' ').trim();
		if (!text || Array.from(text).length > max) return '';
		if (/[<>]/.test(text) || /\[\[|\{\{|\}\}/.test(text)) return '';
		if (/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(text)) return '';
		return text;
	}

	/** La decisión del servidor, o null si no es una invitación completa. */
	function validDecision(raw) {
		if (!raw || typeof raw !== 'object' || raw.show !== true || !KINDS.includes(raw.kind)) return null;
		const text = plain(raw.text, MAX_TEXT);
		const action = plain(raw.action, MAX_LABEL);
		const dismiss = plain(raw.dismiss, MAX_LABEL);
		if (!text || !action || !dismiss) return null;
		if (raw.kind === 'free_shipping' && !AMOUNT.test(text)) return null;
		return { kind: raw.kind, text, action, dismiss };
	}

	/** Estado de la pestaña, o null si el almacén no se puede leer. Solo cuentan los valores verdaderos. */
	function readState(storage) {
		const state = { shown: false, dismissed: false, cart_visited: false, cart_left: false };
		let raw;
		try { raw = storage.getItem(KEY); } catch (error) { return null; }
		try {
			const parsed = JSON.parse(raw);
			if (parsed && typeof parsed === 'object' && !Array.isArray(parsed) && parsed.v === 1) {
				Object.keys(state).forEach((name) => { state[name] = parsed[name] === true; });
			}
		} catch (error) { /* Estado ausente o alterado: se parte de cero. */ }
		return state;
	}

	/** Un campo de la página con el foco (buscador, formularios) cuenta como «escribiendo». */
	function fieldFocused(doc) {
		const el = doc.activeElement;
		if (!el || typeof el.tagName !== 'string') return false;
		const tag = el.tagName.toUpperCase();
		if (tag === 'TEXTAREA' || tag === 'SELECT') return true;
		if (tag === 'INPUT') return !['button', 'submit', 'checkbox'].includes(String(el.type || 'text').toLowerCase());
		return el.isContentEditable === true;
	}

	function writeState(storage, state) {
		const out = { v: 1 };
		Object.keys(state).forEach((name) => { if (state[name] === true) out[name] = true; });
		try {
			storage.setItem(KEY, JSON.stringify(out));
			return true;
		} catch (error) {
			return false;
		}
	}

	function inert(why) {
		return Object.freeze({ active: false, why, activity() {}, stop() {}, dismiss() {}, visible: () => false });
	}

	/**
	 * Arranca las invitaciones de la página.
	 *
	 * env: doc, win, storage (sessionStorage), now(), setTimeout(fn, ms), clearTimeout(id), page, enabled,
	 * consentRequired, consent() ('granted'|'denied'|'unknown'), request(señal) → Promise de la decisión del servidor,
	 * isTyping(), isChatOpen(), mount (nodo), onAccept(), cfg (tiempos).
	 */
	function start(env) {
		if (!env || !env.enabled || !PAGES.includes(env.page) || typeof env.request !== 'function' || !env.doc || !env.storage || !env.mount) return inert('off');
		const cfg = Object.assign({}, DEFAULTS, env.cfg || {});
		const doc = env.doc;
		const state = readState(env.storage);
		if (state === null) return inert('storage');
		if (state.shown) return inert('done');

		const behavioral = () => !env.consentRequired || env.consent() === 'granted';
		const save = () => writeState(env.storage, state);
		const timers = new Set();
		let stopped = false;
		let busy = false;
		let node = null;
		let quietUntil = 0;
		let tick = null;
		let fill = null;

		/** Sin consentimiento no se recuerda nada del comportamiento. */
		function syncConsent() {
			if (!behavioral() && (state.cart_visited || state.cart_left)) {
				state.cart_visited = false;
				state.cart_left = false;
				save();
			}
		}

		let returning = false;
		if (behavioral()) {
			if (env.page === 'cart') {
				returning = state.cart_left;
				state.cart_visited = true;
			} else if (state.cart_visited) {
				state.cart_left = true;
			}
		} else {
			state.cart_visited = false;
			state.cart_left = false;
		}
		if (!save()) return inert('storage');

		function sched(fn, ms) {
			const id = env.setTimeout(() => { timers.delete(id); fn(); }, ms);
			timers.add(id);
			return id;
		}

		function unsched(id) {
			if (id !== null) { env.clearTimeout(id); timers.delete(id); }
		}

		function panelVisible() {
			const panel = doc.querySelector('[data-bsc-cookie-panel]');
			return !!panel && !panel.hidden && panel.getClientRects().length > 0;
		}

		/** Motivo por el que ahora no se puede invitar, o ''. */
		function blocked() {
			if (doc.hidden) return 'hidden';
			if (env.isChatOpen()) return 'chat_open';
			if (env.isTyping() || fieldFocused(doc)) return 'typing';
			if (panelVisible()) return 'cookies';
			if (env.now() < quietUntil) return 'cooldown';
			return '';
		}

		function onKey(event) {
			// Escape descarta solo si nadie más lo atendió (un menú o diálogo de la tienda tiene prioridad).
			if (node && event && event.key === 'Escape' && !event.defaultPrevented) dismiss();
		}

		function hide() {
			unsched(tick);
			unsched(fill);
			tick = null;
			fill = null;
			if (node) {
				node.remove();
				node = null;
				doc.removeEventListener('keydown', onKey);
			}
		}

		function dismiss() {
			if (!node) return;
			hide();
			state.dismissed = true;
			save();
		}

		function watch() {
			tick = sched(() => {
				tick = null;
				if (!node) return;
				if (env.isTyping() || fieldFocused(doc) || env.isChatOpen() || panelVisible()) { hide(); return; }
				watch();
			}, cfg.checkMs);
		}

		function element(tag, className, text) {
			const el = doc.createElement(tag);
			el.className = className;
			if (text) el.textContent = text;
			return el;
		}

		function display(decision) {
			// Otro arranque de la misma pestaña pudo mostrarla ya: se vuelve a leer y, si es así, no se muestra otra.
			const fresh = readState(env.storage);
			if (fresh === null || fresh.shown) { state.shown = true; return; }
			// La marca se guarda antes de pintar: si no se puede guardar, no hay invitación (y no se repetiría).
			state.shown = true;
			if (!save()) { state.shown = false; return; }
			const reduced = !env.win || typeof env.win.matchMedia !== 'function' || env.win.matchMedia('(prefers-reduced-motion: reduce)').matches;
			const wrap = element('div', 'bsc-web__nudge' + (reduced ? '' : ' is-animated'));
			wrap.setAttribute('data-kind', decision.kind);
			const status = element('p', 'bsc-web__nudge-text');
			status.setAttribute('role', 'status');
			const action = element('button', 'bsc-web__nudge-action', decision.action);
			action.setAttribute('type', 'button');
			const close = element('button', 'bsc-web__nudge-close', '\u00d7');
			close.setAttribute('type', 'button');
			close.setAttribute('aria-label', decision.dismiss);
			action.addEventListener('click', () => {
				hide();
				if (typeof env.onAccept === 'function') env.onAccept();
			});
			close.addEventListener('click', dismiss);
			wrap.appendChild(status);
			wrap.appendChild(action);
			wrap.appendChild(close);
			env.mount.appendChild(wrap);
			node = wrap;
			doc.addEventListener('keydown', onKey);
			// La región de estado se inserta vacía y se llena después, para que los lectores de pantalla la anuncien.
			fill = sched(() => { fill = null; if (node === wrap) status.textContent = decision.text; }, cfg.textDelayMs);
			watch();
		}

		function attempt(signal, since) {
			if (stopped || busy || state.shown) return;
			syncConsent();
			if (BEHAVIOR.includes(signal) && !behavioral()) return;
			if (blocked()) {
				if (env.now() - since < cfg.staleMs) sched(() => attempt(signal, since), cfg.retryMs);
				return;
			}
			busy = true;
			let pending;
			try { pending = Promise.resolve(env.request(signal)); } catch (error) { pending = Promise.reject(error); }
			pending.then((raw) => {
				busy = false;
				settle(signal, since, raw);
			}, () => { busy = false; });
		}

		function settle(signal, since, raw) {
			if (stopped || state.shown) return;
			const decision = validDecision(raw);
			if (!decision) return;
			syncConsent();
			if (BEHAVIOR.includes(signal) && !behavioral()) return;
			if (blocked()) {
				// El momento pasó mientras se esperaba: se vuelve a preguntar si la señal sigue vigente.
				if (env.now() - since < cfg.staleMs) sched(() => attempt(signal, since), cfg.retryMs);
				return;
			}
			display(decision);
		}

		sched(() => attempt(returning ? 'cart_return' : 'settled', env.now()), cfg.settleMs);
		if (env.page === 'product' && behavioral()) sched(() => attempt('dwell', env.now()), cfg.dwellMs);

		return Object.freeze({
			active: true,
			why: '',
			/** El widget avisa de actividad en el chat (abrir, cerrar, escribir, enviar): inicia el enfriamiento. */
			activity() { quietUntil = env.now() + cfg.cooldownMs; },
			stop() { stopped = true; Array.from(timers).forEach((id) => unsched(id)); hide(); },
			dismiss,
			visible: () => node !== null
		});
	}

	const api = { start, plain, validDecision };
	root.BSCWebNudge = Object.freeze(api);
	if (typeof module !== 'undefined' && module.exports) module.exports = root.BSCWebNudge;
}(typeof window !== 'undefined' ? window : globalThis));
