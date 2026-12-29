/**
 * Tarjetas de producto y respuestas rápidas del widget (CX01).
 *
 * Recibe el mensaje enriquecido que codifica `InteractiveCodec` para el canal web y construye nodos del DOM. Todo texto
 * se pinta con textContent. Los únicos atributos que se escriben son href, rel, target, src, alt, loading, type, role y
 * aria-label, y solo con valores validados: enlaces e imágenes del mismo origen de la página. No hay innerHTML ni
 * estilos en línea (las clases viven en widget.css). Una respuesta rápida solo envía su identificador cerrado; el
 * servidor lo valida contra el mensaje que emitió. Nunca se envía el título como si fuera una orden.
 *
 * widget.js carga este script solo cuando llega un mensaje `type: 'rich'` y llama a `root.BSCWebCards.render(...)`; si el
 * script no carga, pinta `message.text`, que ya es el texto equivalente completo.
 *
 * CX09: si widget.js pasa `actions`, la tarjeta suma «Agregar a la bolsa», «Ver producto» y «Hablar con una asesora».
 * Nombre, imagen, precio y disponibilidad son los que emitió el servidor; la IA no los pone. Este módulo no habla con la
 * red: `actions.add(line, price)` lo resuelve widget.js con la oferta firmada del servidor y devuelve un resultado cerrado
 * (`added`, `review`, `unavailable`, `error`). Un clic en curso bloquea los demás (un solo comando por intención).
 */
(function (root) {
	'use strict';

	const MAX_REPLIES = 3;
	const MAX_TITLE = 20;
	const MAX_NAME = 80;
	const MAX_QUESTION = 500;
	const MAX_FALLBACK = 2000;
	const MAX_URL = 500;
	const REPLY_ID = /^rm:[A-Za-z0-9_.:-]{1,64}:[a-z][a-z0-9_]{0,23}$/;
	const PRICE = /^\$[0-9][0-9.,]{0,20}$/;
	const TEXT = {
		view: 'Ver producto',
		soldOut: 'Agotado',
		noPrice: 'Precio por confirmar',
		group: 'Respuestas rápidas',
		add: 'Agregar a la bolsa',
		adding: 'Agregando…',
		added: 'Agregado a tu bolsa.',
		unavailable: 'Ese producto ya no está disponible. Una asesora te ayuda a elegir otro.',
		failure: 'No pudimos agregarlo. Revisa tu conexión y pulsa el botón otra vez.',
		reviewPrice: 'El precio cambió: ahora es ',
		reviewAsk: '. ¿Lo agregamos a tu bolsa?',
		confirm: 'Sí, agregar',
		cancel: 'No, gracias',
		cancelled: 'No lo agregamos.',
		help: 'Hablar con una asesora',
		viewLabel: 'Ver producto: '
	};
	const MAX_ALT = 125;
	const MAX_VARIANT = 80;
	const MAX_ID = 2147483647;

	/** Texto plano permitido: sin marcado, control ni formato, y dentro del largo. Devuelve '' si no cumple. */
	function plain(value, max, breaks) {
		if (typeof value !== 'string') return '';
		const text = (breaks ? value.replace(/\n/g, ' ') : value).trim();
		if (!text || Array.from(text).length > max) return '';
		if (/<[A-Za-z/!?]/.test(text) || /\[\[|\{\{/.test(text)) return '';
		if (/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(text)) return '';
		return text;
	}

	/** Enlace propio: mismo origen que la página, sin credenciales ni fragmento. Devuelve '' si no cumple. */
	function own(raw, origin, image) {
		if (typeof raw !== 'string' || raw.length > MAX_URL || /[\s"'<>\\]/.test(raw)) return '';
		let url;
		try { url = new URL(raw); } catch (e) { return ''; }
		if (url.origin !== origin || (url.protocol !== 'https:' && url.protocol !== 'http:')) return '';
		if (url.username || url.password || url.hash) return '';
		if (image && !/\.(jpe?g|png)$/i.test(url.pathname)) return '';
		return url.href;
	}

	function element(doc, tag, className, text) {
		const node = doc.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	}

	function id(value) {
		return Number.isInteger(value) && value >= 1 && value <= MAX_ID ? value : 0;
	}

	/** Línea comprable que el servidor emitió con la tarjeta, o null si falta o no es válida. */
	function lineOf(raw) {
		const product = id(raw.product_id);
		if (!product) return null;
		const line = { product_id: product, quantity: 1 };
		if (raw.variation_id !== undefined && raw.variation_id !== null) {
			if (!id(raw.variation_id)) return null;
			line.variation_id = raw.variation_id;
		}
		if (raw.variant_key !== undefined && raw.variant_key !== null) {
			if (typeof raw.variant_key !== 'string' || raw.variant_key.length < 1 || raw.variant_key.length > 128) return null;
			line.variant_key = raw.variant_key;
		}
		return line;
	}

	function button(doc, className, text) {
		const node = element(doc, 'button', className, text);
		node.setAttribute('type', 'button');
		return node;
	}

	/** Controles de la tarjeta: agregar (con revisión de precio), ver el producto y pedir una asesora. */
	function buildActions(doc, raw, url, name, available, price, actions) {
		const row = element(doc, 'div', 'bsc-web__card-actions');
		const status = element(doc, 'p', 'bsc-web__card-status');
		status.setAttribute('role', 'status');
		const line = available ? lineOf(raw) : null;
		let add = null;
		let busy = false;
		let review = null;
		const say = (text) => { status.textContent = text; };

		function clearReview() {
			if (review) { review.remove(); review = null; }
		}

		function done(result, from) {
			busy = false;
			if (add) { add.disabled = false; add.textContent = TEXT.add; }
			clearReview();
			const kind = result && typeof result === 'object' ? result.status : '';
			if (kind === 'added') { say(TEXT.added); if (add) add.focus(); return; }
			if (kind === 'unavailable') { say(TEXT.unavailable); if (add) add.focus(); return; }
			if (kind === 'review') {
				const shown = typeof result.price === 'string' && PRICE.test(result.price) && typeof result.confirm === 'function' ? result.price : '';
				if (shown) {
					say(TEXT.reviewPrice + shown + TEXT.reviewAsk);
					review = element(doc, 'div', 'bsc-web__card-review');
					const yes = button(doc, 'bsc-web__card-add', TEXT.confirm);
					const no = button(doc, 'bsc-web__card-ghost', TEXT.cancel);
					yes.addEventListener('click', () => {
						if (busy) return;
						busy = true;
						yes.disabled = true;
						no.disabled = true;
						say(TEXT.adding);
						settle(result.confirm());
					});
					no.addEventListener('click', () => {
						if (busy) return;
						clearReview();
						say(TEXT.cancelled);
						if (add) { add.disabled = false; add.focus(); }
					});
					review.append(yes, no);
					row.insertBefore(review, row.firstChild);
					if (add) add.disabled = true;
					yes.focus();
					return;
				}
			}
			say(TEXT.failure);
			if (add) add.focus();
		}

		function settle(promise) {
			Promise.resolve(promise).then((result) => done(result), () => done({ status: 'error' }));
		}

		if (line && typeof actions.add === 'function') {
			add = button(doc, 'bsc-web__card-add', TEXT.add);
			add.addEventListener('click', () => {
				// Un clic en curso bloquea los demás: dos pulsaciones seguidas generan un solo comando.
				if (busy) return;
				busy = true;
				add.disabled = true;
				add.textContent = TEXT.adding;
				say(TEXT.adding);
				let pending;
				try { pending = actions.add(line, price); } catch (error) { pending = Promise.reject(error); }
				settle(pending);
			});
			row.appendChild(add);
		}
		const view = element(doc, 'a', 'bsc-web__card-view', TEXT.view);
		view.setAttribute('href', url);
		view.setAttribute('target', '_blank');
		view.setAttribute('rel', 'noopener noreferrer');
		view.setAttribute('aria-label', TEXT.viewLabel + name);
		row.appendChild(view);
		if (typeof actions.help === 'function') {
			const help = button(doc, 'bsc-web__card-ghost', TEXT.help);
			help.addEventListener('click', () => { try { actions.help(name); } catch (error) { /* La ayuda sigue en el cuadro de texto. */ } });
			row.appendChild(help);
		}
		return { row, status };
	}

	function buildCard(doc, origin, raw, actions) {
		if (!raw || typeof raw !== 'object') return null;
		const name = plain(raw.name, MAX_NAME);
		const url = own(raw.url, origin, false);
		if (!name || !url) return null;
		const available = raw.available !== false;
		const card = element(doc, 'div', 'bsc-web__card');
		const image = raw.image === null || raw.image === undefined ? '' : own(raw.image, origin, true);
		if (image) {
			const picture = element(doc, 'img', 'bsc-web__card-image');
			picture.setAttribute('src', image);
			picture.setAttribute('alt', actions ? plain(raw.alt, MAX_ALT, true) : '');
			picture.setAttribute('loading', 'lazy');
			// Una foto rota no rompe la tarjeta: se retira y el resto sigue.
			picture.addEventListener('error', () => { picture.remove(); });
			card.appendChild(picture);
		}
		if (actions) {
			card.appendChild(element(doc, 'p', 'bsc-web__card-name', name));
		} else {
			const link = element(doc, 'a', 'bsc-web__card-name', name);
			link.setAttribute('href', url);
			link.setAttribute('target', '_blank');
			link.setAttribute('rel', 'noopener noreferrer');
			card.appendChild(link);
		}
		const variant = actions ? plain(raw.variant, MAX_VARIANT, true) : '';
		if (variant) card.appendChild(element(doc, 'p', 'bsc-web__card-variant', variant));
		const price = typeof raw.price === 'string' && PRICE.test(raw.price) ? raw.price : TEXT.noPrice;
		card.appendChild(element(doc, 'p', 'bsc-web__card-price' + (available ? '' : ' is-soldout'), available ? price : TEXT.soldOut));
		if (actions) {
			const parts = buildActions(doc, raw, url, name, available, typeof raw.price === 'string' && PRICE.test(raw.price) ? raw.price : '', actions);
			card.append(parts.row, parts.status);
		}
		return card;
	}

	/** Todas las respuestas o ninguna: una lista a medias dejaría elegir algo que el servidor no emitió. */
	function validReplies(raw) {
		if (raw === undefined || raw === null) return [];
		if (!Array.isArray(raw) || raw.length > MAX_REPLIES) return [];
		const out = [];
		for (const item of raw) {
			if (!item || typeof item !== 'object' || typeof item.id !== 'string' || !REPLY_ID.test(item.id)) return [];
			const title = plain(item.title, MAX_TITLE);
			if (!title) return [];
			out.push({ id: item.id, title });
		}
		return out;
	}

	function buildReplies(doc, replies, onPick) {
		const group = element(doc, 'div', 'bsc-web__replies');
		group.setAttribute('role', 'group');
		group.setAttribute('aria-label', TEXT.group);
		const buttons = [];
		let picked = false;
		replies.forEach((reply) => {
			const button = element(doc, 'button', 'bsc-web__reply', reply.title);
			button.setAttribute('type', 'button');
			button.addEventListener('click', () => {
				if (picked) return;
				picked = true;
				buttons.forEach((each) => { each.disabled = true; });
				if (typeof onPick === 'function') onPick(reply.id);
			});
			buttons.push(button);
			group.appendChild(button);
		});
		return group;
	}

	/**
	 * Construye el nodo del mensaje enriquecido, o devuelve null si no es uno válido.
	 *
	 * @param {Document} doc Documento donde crear los nodos.
	 * @param {string} origin Origen de la página (`location.origin`).
	 * @param {object} message Mensaje `{type:'rich', text, question, card, replies}`.
	 * @param {function(string):void} onPick Recibe el identificador de la respuesta pulsada.
	 * @param {object=} actions Opcional: `add(line, price)` → Promise del resultado, `help(name)`.
	 */
	function render(doc, origin, message, onPick, actions) {
		if (!message || typeof message !== 'object' || message.type !== 'rich') return null;
		const fallback = plain(message.text, MAX_FALLBACK, true);
		const question = plain(message.question, MAX_QUESTION);
		const wrap = element(doc, 'div', 'bsc-web__rich');
		const hasCard = message.card !== undefined && message.card !== null;
		const card = hasCard ? buildCard(doc, origin, message.card, actions && typeof actions === 'object' ? actions : null) : null;
		if (hasCard && !card) {
			// Tarjeta inválida: solo la pregunta, sin enlaces, botones ni el enlace dudoso del texto de respaldo.
			if (!question) return null;
			wrap.appendChild(element(doc, 'p', 'bsc-web__question', question));
			return wrap;
		}
		if (!question && !fallback) return null;
		wrap.appendChild(element(doc, 'p', 'bsc-web__question', question || fallback));
		if (card) wrap.appendChild(card);
		const replies = validReplies(message.replies);
		if (replies.length) wrap.appendChild(buildReplies(doc, replies, onPick));
		return wrap;
	}

	const api = { render, plain, own };
	root.BSCWebCards = Object.freeze(api);
	if (typeof module !== 'undefined' && module.exports) module.exports = root.BSCWebCards;
}(typeof window !== 'undefined' ? window : globalThis));
