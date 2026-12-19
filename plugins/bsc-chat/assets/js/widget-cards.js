/**
 * Tarjetas de producto y respuestas rápidas del widget (CX01).
 *
 * Recibe el mensaje enriquecido que codifica `InteractiveCodec` para el canal web y construye nodos del DOM. Todo texto
 * se pinta con textContent. Los únicos atributos que se escriben son href, rel, target, src, alt, loading, type, role y
 * aria-label, y solo con valores validados: enlaces e imágenes del mismo origen de la página. No hay innerHTML ni
 * estilos en línea (las clases viven en widget.css). Una respuesta rápida solo envía su identificador cerrado; el
 * servidor lo valida contra el mensaje que emitió. Nunca se envía el título como si fuera una orden.
 *
 * widget.js no se modifica aquí: cuando un mensaje trae `type: 'rich'` llama a `root.BSCWebCards.render(...)` si el
 * script está cargado, y si no, pinta `message.text`, que ya es el texto equivalente completo.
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
		group: 'Respuestas rápidas'
	};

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

	function buildCard(doc, origin, raw) {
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
			picture.setAttribute('alt', '');
			picture.setAttribute('loading', 'lazy');
			card.appendChild(picture);
		}
		const link = element(doc, 'a', 'bsc-web__card-name', name);
		link.setAttribute('href', url);
		link.setAttribute('target', '_blank');
		link.setAttribute('rel', 'noopener noreferrer');
		card.appendChild(link);
		const price = typeof raw.price === 'string' && PRICE.test(raw.price) ? raw.price : TEXT.noPrice;
		card.appendChild(element(doc, 'p', 'bsc-web__card-price' + (available ? '' : ' is-soldout'), available ? price : TEXT.soldOut));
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
	 */
	function render(doc, origin, message, onPick) {
		if (!message || typeof message !== 'object' || message.type !== 'rich') return null;
		const fallback = plain(message.text, MAX_FALLBACK, true);
		const question = plain(message.question, MAX_QUESTION);
		const wrap = element(doc, 'div', 'bsc-web__rich');
		const hasCard = message.card !== undefined && message.card !== null;
		const card = hasCard ? buildCard(doc, origin, message.card) : null;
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
