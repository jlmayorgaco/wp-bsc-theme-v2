/**
 * Widget de chat de la tienda (WEB02).
 *
 * Habla con las tres rutas públicas de WEB01 (`/web/sessions`, `/web/messages`, `/web/poll`). La sesión firmada viaja en
 * el cuerpo, se guarda solo en sessionStorage y se sustituye cuando una respuesta trae otra. Todo texto se pinta con
 * textContent: nada de HTML, ni propio ni del servidor. No inserta estilos en línea: usa clases de widget.css.
 *
 * Rendimiento: el script es diferido y al cargarse no hace nada visible ni de red. La hoja y la burbuja aparecen cuando
 * la página queda en reposo (requestIdleCallback) o en la primera interacción, lo que ocurra antes. El chat no se
 * consulta hasta que la visitante envía su primer mensaje, o hasta que recarga una conversación ya empezada.
 *
 * Acción de checkout (VENTA06): el botón de pago lo decide el servidor, nunca el texto de la conversación. Tras recibir
 * respuestas se pregunta a `/web/cart/checkout` si la sesión tiene una acción vigente; el estado no trae la dirección. Al pulsar
 * se pide la dirección con la clave del clic y se navega a ella solo si es https, del mismo origen, sin credenciales, consulta
 * ni fragmento y con la forma de un enlace de canje. La dirección no se escribe en el DOM, el almacenamiento ni la consola.
 *
 * Continuidad a WhatsApp (CAN04): si el servidor ofrece `/web/continue`, aparece «Seguir por WhatsApp». Es voluntario y en dos
 * pasos: el primer clic pide el enlace (con un código de un solo uso que vence en una hora) y el segundo, ya con el aviso a la
 * vista, abre WhatsApp con el mensaje escrito. Nada se envía hasta que la clienta pulse Enviar allí. El enlace solo se abre si es
 * `https://wa.me/57` + diez dígitos con un único parámetro `text`; el código no se guarda en ningún almacenamiento ni se escribe en el DOM.
 *
 * Tarjetas y ayuda visible (CX09): un mensaje del servidor puede traer `rich` (tarjeta de producto con nombre, imagen, precio y
 * disponibilidad del catálogo). `widget-cards.js` se carga solo en ese momento; si no carga, se pinta `text`, el equivalente
 * completo. «Agregar a la bolsa» pide la oferta firmada (`/web/cart/offer`) y la agrega con la clave del clic
 * (`/web/cart/items`); si el precio de la oferta no es el que muestra la tarjeta, o cambia al agregar, se muestra la revisión
 * y no se agrega nada hasta que la clienta confirme. `widget-nudge.js` (aviso discreto, una vez por pestaña) se carga solo si
 * la pestaña aún no mostró ni descartó el aviso.
 */
(function (root) {
	'use strict';

	const doc = root.document;
	const STORE = 'bsc-web-chat';
	const MAX_CHARS = 1000;
	const MAX_BYTES = 4000;
	const MAX_ITEMS = 100;
	const ACTIVE_MS = 10 * 60 * 1000;
	const WAIT_MS = 90 * 1000;
	const POLL_TIMEOUT_MS = 15000;
	const POLL_COOLDOWN_MS = 60000;
	const COOLDOWN_SEND = 15 * 1000;
	const COOLDOWN_OPEN = 60 * 1000;
	const TEXT = {
		title: 'Chat con BSC',
		open: 'Abrir chat con BSC',
		close: 'Cerrar chat',
		notice: 'Te responde un asistente virtual de Bubble Skin Care. No compartas datos de pago ni contraseñas.',
		empty: 'Escribe tu pregunta y te respondemos aquí.',
		label: 'Escribe tu mensaje',
		send: 'Enviar',
		retry: 'Reintentar',
		sending: 'Enviando…',
		sent: 'Enviado',
		failed: 'No se envió',
		me: 'Tú: ',
		bsc: 'BSC: ',
		connecting: 'Conectando…',
		loading: 'Cargando conversación…',
		waiting: 'Esperando respuesta',
		slow: 'Seguimos esperando la respuesta. Puedes cerrar el chat y volver más tarde.',
		reconnecting: 'Reconectando…',
		renewed: 'Abrimos una conversación nueva porque la anterior venció. Tu mensaje se envió.',
		renewedPoll: 'Abrimos una conversación nueva porque la anterior venció.',
		tooLong: 'El mensaje supera los 1000 caracteres. Acórtalo para enviarlo.',
		markup: 'El mensaje no puede llevar etiquetas ni marcado (un «<» seguido de una letra, «/», «!» o «?»). Reescríbelo sin ellas.',
		chars: 'El mensaje tiene caracteres que no se pueden enviar. Quítalos e inténtalo de nuevo.',
		failure: 'No pudimos enviar tu mensaje. Revisa tu conexión y pulsa Reintentar.',
		rejected: 'No pudimos enviar tu mensaje. Revisa que no tenga símbolos especiales y pulsa Reintentar.',
		fast: 'Estás escribiendo muy rápido. Espera unos segundos y pulsa Reintentar.',
		tries: 'Demasiados intentos de abrir el chat. Espera unos minutos y vuelve a intentarlo.',
		pause: 'Espera unos segundos antes de volver a intentarlo.',
		denied: 'El chat no está disponible en este momento. Vuelve a intentarlo más tarde.',
		new1: ' mensaje nuevo',
		newN: ' mensajes nuevos',
		actionHint: 'Tu pedido está listo. Lo revisarás en la tienda antes de pagar.',
		actionGo: 'Ir al pago seguro',
		actionBusy: 'Abriendo…',
		actionRevoked: 'Este enlace de compra ya no está disponible. Escríbele a BSC en este chat y te enviamos uno nuevo.',
		linkSent: 'Te enviamos tu enlace de compra. Usa el botón «Ir al pago seguro» para revisarlo antes de pagar.',
		actionFailure: 'No pudimos abrir el pago. Revisa tu conexión y pulsa el botón otra vez.',
		waHint: 'Puedes seguir esta conversación por WhatsApp. Llevamos tu bolsa y el producto que miras; no incluimos tu nombre, tu teléfono ni tu dirección.',
		waAsk: 'Seguir por WhatsApp',
		waBusy: 'Preparando…',
		waReady: 'Listo. Se abrirá WhatsApp con un mensaje ya escrito y un código que vale una hora. No enviamos nada hasta que tú pulses Enviar allí.',
		waOpen: 'Abrir WhatsApp',
		waExpired: 'El enlace de WhatsApp venció. Pulsa «Seguir por WhatsApp» para pedir otro.',
		waFailure: 'No pudimos preparar WhatsApp. Revisa tu conexión y pulsa el botón otra vez; tu conversación aquí sigue igual.',
		waGone: 'Por ahora no podemos seguir por WhatsApp. Puedes seguir escribiendo aquí.',
		helpDraft: 'Quiero hablar con una asesora sobre: ',
		photoSummary: 'Enviar una foto de producto',
		photoFile: 'Elige una foto (JPG, PNG o WebP, hasta 4 MB)',
		photoConsent: 'Autorizo enviar esta foto a un servicio externo de análisis, que la procesa y no la conserva.',
		photoSend: 'Enviar foto',
		photoBusy: 'Enviando foto…',
		photoNeedConsent: 'Marca la autorización para revisar la foto, o descríbela por escrito.',
		photoInvalid: 'Ese archivo no sirve. Usa una foto JPG, PNG o WebP de hasta 4 MB, o descríbela por escrito.',
		photoReceived: 'Foto recibida. Te respondemos en este chat. No agregamos nada a tu pedido sin tu confirmación.',
		photoDuplicate: 'Foto recibida. Si no ves respuesta en este chat, escríbenos. No agregamos nada a tu pedido sin tu confirmación.',
		photoNoThread: 'Primero escríbenos un mensaje y luego envía la foto.',
		photoHuman: 'Una persona del equipo atiende tu chat. Descríbele la foto por escrito.',
		photoUnavailable: 'Ahora no podemos revisar fotos. Descríbela por escrito.',
		photoRevoked: 'Retiraste el permiso: no vamos a usar esa foto. Descríbela por escrito.',
		photoWait: 'Enviaste varias fotos seguidas. Espera unos minutos antes de intentarlo otra vez, o descríbela por escrito.',
		photoFailure: 'No pudimos enviar la foto. Revisa tu conexión y pulsa «Enviar foto» otra vez.'
	};
	const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
	const PHOTO_MAX_BYTES = 4194304;
	const NUDGE_KEY = 'bsc-web-nudge';
	const CONSENT_COOKIE = 'bsc_analytics_consent';

	function uuid() {
		if (root.crypto && root.crypto.randomUUID) return root.crypto.randomUUID();
		const bytes = root.crypto.getRandomValues(new Uint8Array(16));
		bytes[6] = (bytes[6] & 15) | 64;
		bytes[8] = (bytes[8] & 63) | 128;
		const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
		return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
	}

	function element(tag, className, text) {
		const node = doc.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	}

	function icon() {
		const ns = 'http://www.w3.org/2000/svg';
		const svg = doc.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('focusable', 'false');
		const path = doc.createElementNS(ns, 'path');
		path.setAttribute('d', 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z');
		svg.appendChild(path);
		return svg;
	}

	/** Misma regla que el servidor: texto plano, sin marcado ni caracteres de control o de formato. */
	function check(text) {
		if (!text) return 'empty';
		if (Array.from(text).length > MAX_CHARS || new root.TextEncoder().encode(text).length > MAX_BYTES) return 'tooLong';
		if (/<[A-Za-z/!?]/.test(text)) return 'markup';
		if (/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(text.replace(/[\n\t]/g, ''))) return 'chars';
		return '';
	}

	/**
	 * Destino que el navegador puede abrir: https, del mismo origen que la tienda, sin credenciales, consulta ni fragmento, y con
	 * la forma de un enlace de canje (el último tramo es un secreto de 64 hexadecimales). Vacío si no cumple cualquiera.
	 */
	function safeTarget(value) {
		if (typeof value !== 'string' || value.length > 300) return '';
		let url;
		try { url = new URL(value); } catch (e) { return ''; }
		if (url.protocol !== 'https:' || url.origin !== root.location.origin || url.username || url.password || url.hash) return '';
		if (url.search) {
			const order = /^\/(?:[a-zA-Z0-9_-]+\/)*order-pay\/[1-9]\d{0,8}\/?$/.test(url.pathname);
			return order && /^\?pay_for_order=true&key=wc_order_[a-zA-Z0-9_-]+$/.test(url.search) ? url.href : '';
		}
		return /^\/(?:[A-Za-z0-9._-]+\/)*[a-f0-9]{64}$/.test(url.pathname) ? url.href : '';
	}

	/**
	 * Destino de WhatsApp que el navegador puede abrir: https://wa.me/57 + 10 dígitos y un único parámetro `text`, sin credenciales ni
	 * fragmento. El texto lleva solo el mensaje aprobado y el código; no puede traer marcado. Vacío si no cumple cualquiera.
	 */
	function safeWhatsApp(value) {
		if (typeof value !== 'string' || value.length > 900) return '';
		let url;
		try { url = new URL(value); } catch (e) { return ''; }
		if (url.protocol !== 'https:' || url.host !== 'wa.me' || url.username || url.password || url.hash || !/^\/57[0-9]{10}$/.test(url.pathname)) return '';
		const keys = Array.from(url.searchParams.keys());
		if (keys.length !== 1 || keys[0] !== 'text') return '';
		const text = url.searchParams.get('text') || '';
		if (!text || text.length > 300 || /<[A-Za-z/!?]/.test(text) || /[\p{Cc}\p{Cf}]/u.test(text.replace(/\n/g, ''))) return '';
		return url.href;
	}

	/** La entrega del enlace de compra llega como texto con una forma exacta. Ese texto (y su secreto) no se pinta ni se guarda. */
	function hideLink(text) {
		const match = /^Enlace de compra BSC: (https:\/\/\S+)$/.exec(text);
		return match && safeTarget(match[1]) ? TEXT.linkSent : text;
	}

	/** Ruta de la página que acepta el contrato: sin dominio ni consulta y con el alfabeto permitido. */
	/** Precio en pesos con el mismo formato del servidor (CAT03): miles con punto. */
	function priceText(cents) {
		if (!Number.isInteger(cents) || cents < 0 || cents > 100000000000) return '';
		const pesos = Math.floor(cents / 100);
		const fraction = cents % 100;
		const text = '$' + String(pesos).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
		return fraction === 0 ? text : text + ',' + String(fraction).padStart(2, '0');
	}

	/** Una oferta válida del servidor, o null. */
	function validOffer(raw) {
		if (!raw || typeof raw !== 'object' || !Number.isInteger(raw.price_cents) || raw.price_cents < 1) return null;
		if (typeof raw.ticket !== 'string' || raw.ticket.length < 1 || raw.ticket.length > 100 || !priceText(raw.price_cents)) return null;
		return raw;
	}

	function pagePath() {
		const clean = String(root.location.pathname || '/').replace(/[^A-Za-z0-9._~%/-]/g, '-').slice(0, 199);
		return clean.charAt(0) === '/' ? clean : '/' + clean;
	}

	class Chat {
		constructor(host) {
			this.host = host;
			this.rest = new URL(host.dataset.rest, root.location.href);
			this.css = new URL(host.dataset.css, root.location.href);
			if (this.rest.origin !== root.location.origin || this.css.origin !== root.location.origin) throw new Error('Origen no permitido.');
			// MVP01: la clienta con sesión de WordPress trae una huella y el nonce REST; la visitante no trae nada.
			this.viewer = String(host.dataset.viewer || '').slice(0, 40);
			this.nonce = this.viewer ? String(host.dataset.nonce || '').slice(0, 40) : '';
			this.kind = host.dataset.kind === 'product' || host.dataset.kind === 'category' ? host.dataset.kind : '';
			this.pageId = this.kind && /^[1-9][0-9]{0,9}$/.test(String(host.dataset.id || '')) ? Number(host.dataset.id) : 0;
			this.known = '';
			this.knownAt = 0;
			const saved = this.load();
			this.session = saved.session;
			this.callbackRequested = Boolean(saved.callbackRequested);
			this.after = saved.after;
			this.items = saved.items;
			this.activity = saved.activity;
			this.nodes = new Map();
			this.isOpen = false;
			this.denied = false;
			this.loaded = !this.session;
			this.connecting = false;
			this.reconnecting = false;
			this.waiting = false;
			this.note = '';
			this.unread = 0;
			this.idle = 0;
			this.errors = 0;
			this.blockedUntil = 0;
			this.timer = 0;
			this.waitTimer = 0;
			this.polling = false;
			this.pollAfter = 0;
			this.opening = null;
			this.queue = Promise.resolve();
			this.previous = null;
			this.shownStatus = null;
			this.renew = false;
			this.renewals = 0;
			// Acción de checkout (VENTA06): nada de esto se guarda; tras recargar se vuelve a preguntar al servidor.
			this.actionAfter = 0;
			this.actionTimer = 0;
			this.checking = false;
			this.recheck = -1;
			this.checkRetries = 0;
			this.going = false;
			this.goKey = '';
			// Continuidad a WhatsApp (CAN04): nada de esto se guarda; el destino vive solo en memoria mientras la página sigue abierta.
			this.waAsked = false;
			this.waChecking = false;
			this.waBusy = false;
			this.waUrl = '';
			this.waTimer = 0;
			// CX09: guiones cargados bajo demanda y aviso de ayuda.
			this.scripts = new Map();
			this.nudge = null;
		}

		// ----- Almacenamiento: solo sessionStorage, con un tope de mensajes. -----
		load() {
			const empty = { session: '', after: 0, items: [], activity: 0 };
			try {
				const data = JSON.parse(root.sessionStorage.getItem(STORE) || 'null');
				if (!data || data.v !== 1 || typeof data.session !== 'string' || !Array.isArray(data.items)) return empty;
				const items = data.items.filter((m) => m && (m.from === 'me' || m.from === 'bsc') && typeof m.text === 'string').slice(-MAX_ITEMS).map((m) => ({
					id: String(m.id), from: m.from, text: m.text, key: m.key, state: m.from === 'me' ? (m.state === 'sent' ? 'sent' : 'failed') : 'sent'
				}));
				// Si en esta pestaña cambió la persona (otra clienta, o salió de su sesión), la conversación guardada no se reutiliza.
				if (String(data.viewer || '') !== this.viewer) {
					root.sessionStorage.removeItem(STORE);
					return empty;
				}
				return { session: data.session.slice(0, 200), after: Number(data.after) > 0 ? Number(data.after) : 0, items, activity: Number(data.activity) || 0, callbackRequested: data.callbackRequested === true };
			} catch (e) {
				return empty;
			}
		}

		save() {
			// Con el chat denegado no se vuelve a guardar nada: la conversación ya se borró.
			if (this.denied) return;
			try {
				root.sessionStorage.setItem(STORE, JSON.stringify({
					v: 1, viewer: this.viewer, session: this.session, after: this.after, activity: this.activity,
					callbackRequested: this.callbackRequested,
					items: this.items.slice(-MAX_ITEMS).map((m) => ({ id: m.id, from: m.from, text: m.text, key: m.key, state: m.state }))
				}));
			} catch (e) {
				// Sin almacenamiento la conversación sigue en memoria.
			}
		}

		// ----- Interfaz. -----
		build() {
			const launcher = element('button', 'bsc-web__launcher');
			launcher.type = 'button';
			launcher.setAttribute('aria-haspopup', 'dialog');
			launcher.setAttribute('aria-expanded', 'false');
			launcher.setAttribute('aria-controls', 'bsc-web-dialog');
			launcher.setAttribute('aria-label', TEXT.open);
			const badge = element('span', 'bsc-web__badge');
			badge.setAttribute('aria-hidden', 'true');
			badge.hidden = true;
			launcher.append(icon(), badge);

			const dialog = element('section', 'bsc-web__dialog');
			dialog.id = 'bsc-web-dialog';
			dialog.setAttribute('role', 'dialog');
			dialog.setAttribute('aria-modal', 'true');
			dialog.setAttribute('aria-labelledby', 'bsc-web-title');
			dialog.hidden = true;
			const head = element('div', 'bsc-web__head');
			const title = element('h2', 'bsc-web__title', TEXT.title);
			title.id = 'bsc-web-title';
			const close = element('button', 'bsc-web__close', '×');
			close.type = 'button';
			close.setAttribute('aria-label', TEXT.close);
			head.append(title, close);
			const notice = element('p', 'bsc-web__notice', TEXT.notice);
			const log = element('div', 'bsc-web__log');
			log.setAttribute('role', 'log');
			log.setAttribute('aria-live', 'polite');
			log.setAttribute('aria-relevant', 'additions');
			log.setAttribute('aria-label', 'Mensajes');
			const empty = element('p', 'bsc-web__empty', TEXT.empty);
			log.appendChild(empty);
			const box = element('div', 'bsc-web__action');
			box.hidden = true;
			const hint = element('p', 'bsc-web__notice');
			const go = element('button', 'bsc-web__send bsc-web__go', TEXT.actionGo);
			go.type = 'button';
			go.hidden = true;
			box.append(hint, go);
			const status = element('p', 'bsc-web__status');
			status.setAttribute('role', 'status');
			const form = element('form', 'bsc-web__form');
			form.noValidate = true;
			const field = element('div', 'bsc-web__field');
			const label = element('label', 'bsc-web__sr', TEXT.label);
			label.htmlFor = 'bsc-web-input';
			const input = element('textarea', 'bsc-web__input');
			input.id = 'bsc-web-input';
			input.rows = 1;
			input.autocomplete = 'off';
			input.enterKeyHint = 'send';
			const count = element('p', 'bsc-web__count');
			count.hidden = true;
			field.append(label, input, count);
			const send = element('button', 'bsc-web__send', TEXT.send);
			send.type = 'submit';
			form.append(field, send);
			dialog.append(head, notice, log, box, status, form);
			this.host.append(launcher, dialog);
			Object.assign(this, { launcher, badge, dialog, close, log, empty, status, form, input, count, send, box, hint, go });

			launcher.addEventListener('click', () => (this.isOpen ? this.closeWindow() : this.openWindow()));
			close.addEventListener('click', () => this.closeWindow());
			go.addEventListener('click', () => this.follow());
			// Al volver con el botón Atrás la página puede venir de la memoria: el clic anterior ya no está en curso.
			root.addEventListener('pageshow', (event) => { if (event.persisted) this.release(); });
			form.addEventListener('submit', (event) => { event.preventDefault(); this.submit(); });
			input.addEventListener('keydown', (event) => {
				if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); this.submit(); }
			});
			input.addEventListener('input', () => {
				if (this.fieldError) this.alert('');
				this.counter();
			});
			dialog.addEventListener('keydown', (event) => this.keys(event));
			doc.addEventListener('focusin', (event) => {
				// El aviso de analítica de la tienda tiene prioridad: si está visible, la trampa no le quita el foco.
				const notice = this.consent();
				if (this.isOpen && !this.host.contains(event.target) && !(notice && notice.contains(event.target))) this.focusFirst();
			});
			doc.addEventListener('visibilitychange', () => this.wake());
			root.addEventListener('offline', () => root.clearTimeout(this.timer));
			root.addEventListener('online', () => this.wake());
			this.items.forEach((item) => this.draw(item));
			if (this.host.dataset.photo === '1') this.buildPhoto();
			this.refresh();
		}

		// ----- Foto de producto (VT12): solo con permiso expreso; nada se agrega a la bolsa. -----
		buildPhoto() {
			const box = element('details', 'bsc-web__contact bsc-web__photo');
			const form = element('form');
			form.noValidate = true;
			const pick = element('label', '', TEXT.photoFile);
			const file = element('input');
			file.type = 'file';
			file.accept = PHOTO_TYPES.join(',');
			pick.append(file);
			const agree = element('label', '');
			const consent = element('input');
			consent.type = 'checkbox';
			agree.append(consent, doc.createTextNode(' ' + TEXT.photoConsent));
			const send = element('button', 'bsc-web__send', TEXT.photoSend);
			send.type = 'submit';
			const note = element('p', '');
			note.setAttribute('role', 'status');
			form.append(pick, agree, send);
			box.append(element('summary', '', TEXT.photoSummary), form, note);
			this.dialog.insertBefore(box, this.status);
			// La clave se conserva mientras sea la misma foto: repetir el envío no repite la lectura ni el gasto.
			let key = '';
			let busy = false;
			file.addEventListener('change', () => { key = ''; note.textContent = ''; });
			form.addEventListener('submit', async (event) => {
				event.preventDefault();
				if (busy || this.denied) return;
				const photo = file.files && file.files[0];
				if (!photo || !PHOTO_TYPES.includes(photo.type) || photo.size < 1 || photo.size > PHOTO_MAX_BYTES) { note.textContent = TEXT.photoInvalid; file.focus(); return; }
				if (!consent.checked) { note.textContent = TEXT.photoNeedConsent; consent.focus(); return; }
				busy = true;
				send.disabled = true;
				note.textContent = TEXT.photoBusy;
				key = key || uuid();
				const state = await this.sendPhoto(photo, key);
				busy = false;
				send.disabled = false;
				// `duplicate`: el servidor ya la tenía de un envío anterior cuya respuesta no llegó.
				const answered = ['confirm', 'choose', 'health', 'unclear', 'invalid', 'limit', 'duplicate', 'revoked'].includes(state);
				const known = { duplicate: TEXT.photoDuplicate, revoked: TEXT.photoRevoked, no_thread: TEXT.photoNoThread, discarded: TEXT.photoHuman, unavailable: TEXT.photoUnavailable, declined: TEXT.photoNeedConsent, busy: TEXT.photoWait };
				note.textContent = known[state] || (answered ? TEXT.photoReceived : TEXT.photoFailure);
				if (!answered) return;
				// El permiso vale para una sola foto.
				consent.checked = false;
				file.value = '';
				key = '';
				this.waiting = true;
				this.refresh();
				this.schedule(1000);
			});
		}

		/** Sube la foto sin cookie ni nonce; la identidad es la sesión firmada. Devuelve el estado del servidor o `failed`. */
		async sendPhoto(photo, key) {
			try {
				await this.ensure('');
				const used = this.session;
				const body = new root.FormData();
				body.append('session', used);
				body.append('key', key);
				body.append('consent', 'yes');
				body.append('photo', photo);
				const response = await root.fetch(this.url('photo'), { method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', body });
				// Cuota de subidas: no es un fallo de conexión; la foto y la clave se conservan.
				if (response.status === 429) return 'busy';
				const data = response.status === 202 ? await response.json() : null;
				if (!data || typeof data.state !== 'string' || used !== this.session) return 'failed';
				this.take(data);
				this.touch();
				return data.state;
			} catch (e) {
				return 'failed';
			}
		}

		focusables() {
			return Array.from(this.dialog.querySelectorAll('button, textarea, input, summary, a[href]')).filter((n) => !n.disabled && !n.hidden && n.getClientRects().length > 0);
		}

		/** Aviso de analítica de la tienda, si está visible. */
		consent() {
			const panel = doc.querySelector('[data-bsc-cookie-panel]');
			return panel && !panel.hidden && panel.getClientRects().length > 0 ? panel : null;
		}

		focusFirst() {
			(this.denied ? this.close : this.input).focus();
		}

		keys(event) {
			// Escape llega aquí solo si el foco está dentro del diálogo; una tecla de otro componente de la tienda no lo cierra.
			if (event.key === 'Escape') { event.preventDefault(); this.closeWindow(); return; }
			if (event.key !== 'Tab') return;
			const list = this.focusables();
			if (!list.length) { event.preventDefault(); return; }
			const first = list[0];
			const last = list[list.length - 1];
			const active = doc.activeElement;
			if (event.shiftKey && (active === first || !list.includes(active))) { event.preventDefault(); last.focus(); }
			else if (!event.shiftKey && (active === last || !list.includes(active))) { event.preventDefault(); first.focus(); }
		}

		openWindow() {
			this.previous = doc.activeElement && doc.activeElement !== doc.body ? doc.activeElement : this.launcher;
			this.isOpen = true;
			this.dialog.hidden = false;
			this.launcher.setAttribute('aria-expanded', 'true');
			this.quiet();
			this.unread = 0;
			this.touch();
			this.refresh();
			this.focusFirst();
			this.scroll();
			if ((this.session || this.renew) && !this.denied) this.schedule(0);
		}

		closeWindow() {
			this.isOpen = false;
			this.dialog.hidden = true;
			this.launcher.setAttribute('aria-expanded', 'false');
			this.quiet();
			this.touch();
			const back = this.previous && doc.contains(this.previous) ? this.previous : this.launcher;
			this.previous = null;
			this.refresh();
			const shown = (node) => node.getClientRects().length > 0;
			if (shown(back)) back.focus();
			else if (shown(this.launcher)) this.launcher.focus();
			else {
				// Ni el origen ni la burbuja se ven (el aviso de analítica las oculta): el foco va al aviso o, sin él, al body.
				const notice = this.consent();
				const target = notice && (notice.querySelector('button, [href], input, [tabindex]') || notice);
				if (target && target.focus) { if (!target.matches('button, [href], input, [tabindex]')) target.tabIndex = -1; target.focus(); }
				else if (doc.activeElement && doc.activeElement !== doc.body) doc.activeElement.blur();
			}
		}

		scroll() {
			this.log.scrollTop = this.log.scrollHeight;
		}

		counter() {
			const length = Array.from(this.input.value).length;
			this.count.hidden = length < 800;
			this.count.textContent = length + '/' + MAX_CHARS;
		}

		/** Texto de la región de estado. Una sola región: lo más urgente primero. */
		statusText() {
			if (this.denied) return '';
			if (this.connecting) return TEXT.connecting;
			if (!this.loaded) return TEXT.loading;
			if (this.reconnecting) return TEXT.reconnecting;
			if (this.note) return this.note;
			if (this.waiting) return this.slow ? TEXT.slow : TEXT.waiting;
			return '';
		}

		refresh() {
			const text = this.statusText();
			const animated = this.waiting && !this.slow && text === TEXT.waiting;
			// Se escribe solo si cambió: reescribir el mismo texto haría que el lector lo anuncie otra vez.
			const key = text + (animated ? '|puntos' : '');
			if (key !== this.shownStatus) {
				this.shownStatus = key;
				this.status.textContent = text;
				if (animated) {
					const dots = element('span', 'bsc-web__dots');
					dots.setAttribute('aria-hidden', 'true');
					dots.append(element('span'), element('span'), element('span'));
					this.status.appendChild(dots);
				}
			}
			const total = this.unread;
			this.launcher.setAttribute('aria-label', total > 0 ? TEXT.open + ', ' + total + (total === 1 ? TEXT.new1 : TEXT.newN) : TEXT.open);
			this.badge.hidden = total <= 0;
			this.badge.textContent = total > 9 ? '9+' : String(total);
			this.input.disabled = this.denied;
			this.send.disabled = this.denied;
			this.empty.hidden = this.items.length > 0;
			let lastMine = null;
			this.items.forEach((item) => { if (item.from === 'me') lastMine = item; });
			this.items.forEach((item) => { if (item.from === 'me') this.state(item, item === lastMine); });
		}

		/** Un solo aviso accionable a la vez; se crea y retira para que se anuncie cada vez. */
		alert(text, { fieldError = false } = {}) {
			if (this.fieldError) {
				this.input.removeAttribute('aria-invalid');
				this.input.removeAttribute('aria-describedby');
				this.fieldError = false;
			}
			if (this.alertNode) { this.alertNode.remove(); this.alertNode = null; }
			if (!text) return;
			const node = element('p', 'bsc-web__alert', text);
			node.setAttribute('role', 'alert');
			if (fieldError) {
				node.id = 'bsc-web-field-error';
				this.input.setAttribute('aria-invalid', 'true');
				this.input.setAttribute('aria-describedby', node.id);
				this.fieldError = true;
			}
			this.alertNode = node;
			this.dialog.insertBefore(node, this.form);
		}

		draw(item) {
			let entry = this.nodes.get(item.id);
			if (!entry) {
				const wrap = element('div', 'bsc-web__msg bsc-web__msg--' + item.from);
				const who = element('span', 'bsc-web__sr', item.from === 'me' ? TEXT.me : TEXT.bsc);
				const rich = item.from === 'bsc' && item.rich && root.BSCWebCards ? this.richNode(item.rich) : null;
				const bubble = element(rich ? 'div' : 'p', 'bsc-web__bubble' + (rich ? ' bsc-web__bubble--rich' : ''));
				if (rich) bubble.append(who, rich);
				else bubble.append(who, element('span', '', item.text));
				const meta = element('div', 'bsc-web__meta');
				wrap.append(bubble, meta);
				this.log.appendChild(wrap);
				entry = { wrap, meta };
				this.nodes.set(item.id, entry);
				if (this.empty.parentNode) this.empty.hidden = true;
				this.scroll();
			}
			return entry;
		}

		/** Nodo de la tarjeta, o null si no es válida: entonces se pinta el texto equivalente. */
		richNode(rich) {
			try {
				// La web no tiene aún ruta para respuestas rápidas: se pintan sin ellas (el texto equivalente las menciona).
				return root.BSCWebCards.render(doc, root.location.origin, Object.assign({}, rich, { replies: [] }), null, {
					add: (line, shown) => this.bag(line, shown),
					help: (name) => this.help(name)
				});
			} catch (e) {
				return null;
			}
		}

		/** Carga un guion del propio sitio, junto a la hoja de estilos. Una sola vez; si falla, la conversación sigue sin él. */
		loadScript(name) {
			if (this.scripts.has(name)) return this.scripts.get(name);
			const pending = new Promise((resolve) => {
				const url = new URL('../js/' + name, this.css);
				if (url.origin !== root.location.origin) { resolve(false); return; }
				const node = doc.createElement('script');
				node.async = true;
				node.src = url.href;
				node.addEventListener('load', () => resolve(true), { once: true });
				node.addEventListener('error', () => resolve(false), { once: true });
				doc.head.appendChild(node);
			});
			this.scripts.set(name, pending);
			return pending;
		}

		/** «Hablar con una asesora»: deja un borrador en el cuadro de texto y el foco en él. No envía nada. */
		help(name) {
			if (this.denied) return;
			if (!this.isOpen) this.openWindow();
			if (!this.input.value.trim()) {
				this.input.value = (TEXT.helpDraft + String(name || '')).slice(0, 200);
				this.counter();
			}
			this.input.focus();
		}

		/**
		 * Agrega a la bolsa la línea de una tarjeta: oferta firmada, revisión si el precio no es el de la tarjeta y, solo con un
		 * precio que la clienta vio, agregar con la clave del clic. Devuelve `added`, `review` (con `price` y `confirm()`),
		 * `unavailable` o `error`.
		 */
		async bag(line, shown) {
			try {
				await this.ensure('');
			} catch (e) {
				return { status: 'error' };
			}
			const res = await this.call('cart/offer', Object.assign({ session: this.session }, line), true);
			if (res.status === 422) return { status: 'unavailable' };
			if (res.status !== 200 || !res.data) return { status: 'error' };
			this.take(res.data);
			const offer = validOffer(res.data.offer);
			if (!offer) return { status: 'error' };
			if (shown && shown !== priceText(offer.price_cents)) return this.review(line, offer);
			return this.commit(line, offer);
		}

		/** Revisión de precio: nada se agrega hasta que la clienta confirme la oferta nueva, con su propia clave. */
		review(line, offer) {
			return { status: 'review', price: priceText(offer.price_cents), confirm: () => this.commit(line, offer) };
		}

		async commit(line, offer) {
			const body = Object.assign({ session: this.session, key: uuid(), ticket: offer.ticket, confirm: true, price_cents: offer.price_cents }, line);
			const res = await this.call('cart/items', body, true);
			if (res.status === 422) return { status: 'unavailable' };
			if (res.status !== 200 || !res.data) return { status: 'error' };
			this.take(res.data);
			if (res.data.status === 'added' || res.data.status === 'repeated') return { status: 'added' };
			if (res.data.status === 'price_changed') {
				const next = validOffer(res.data.offer);
				return next ? this.review(line, next) : { status: 'error' };
			}
			return { status: 'error' };
		}

		state(item, last) {
			const entry = this.draw(item);
			// Solo se reconstruye si cambió: así un botón Reintentar con el foco no desaparece en cada consulta.
			const shown = item.state === 'failed' && this.denied ? 'gone' : item.state === 'sent' && !last ? 'quiet' : item.state;
			if (entry.shown === shown) return;
			entry.shown = shown;
			entry.meta.replaceChildren();
			if (item.state === 'sending') entry.meta.append(element('span', '', TEXT.sending));
			else if (item.state === 'failed') {
				entry.meta.append(element('span', '', TEXT.failed));
				if (!this.denied) {
					const retry = element('button', 'bsc-web__retry', TEXT.retry);
					retry.type = 'button';
					retry.addEventListener('click', () => this.retry(item));
					entry.meta.append(retry);
				}
			} else if (item.state === 'sent' && last) entry.meta.append(element('span', '', TEXT.sent));
		}

		add(from, text, extra) {
			const item = Object.assign({ id: uuid(), from, text, state: 'sent' }, extra || {});
			this.items.push(item);
			while (this.items.length > MAX_ITEMS) {
				const gone = this.items.shift();
				const entry = this.nodes.get(gone.id);
				if (entry) { entry.wrap.remove(); this.nodes.delete(gone.id); }
			}
			this.draw(item);
			return item;
		}

		touch() {
			this.activity = Date.now();
			this.save();
		}

		// ----- Red. -----
		url(path) {
			const url = new URL(this.rest);
			if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/web/' + path);
			else url.pathname = url.pathname.replace(/\/$/, '') + '/web/' + path;
			return url;
		}

		/** Solo las llamadas firmadas (`/web/context`, el carrito y el aviso) llevan la cookie de WordPress y el nonce (`signed`); todo lo demás va sin credenciales. */
		async call(path, body, signed) {
			// Los reintentos automáticos se limitan a lecturas. El envío conserva su clave original.
			const reader = path === 'poll' ? new AbortController() : null;
			const timeout = reader && root.setTimeout(() => reader.abort(), POLL_TIMEOUT_MS);
			try {
				const headers = { 'Content-Type': 'application/json' };
				if (signed && this.nonce) headers['X-WP-Nonce'] = this.nonce;
				const response = await root.fetch(this.url(path), {
					method: 'POST', credentials: signed ? 'same-origin' : 'omit', cache: 'no-store', redirect: 'error',
					headers, body: JSON.stringify(body), signal: reader ? reader.signal : undefined
				});
				let data = null;
				try { data = await response.json(); } catch (e) { data = null; }
				return { status: response.status, data };
			} catch (e) {
				return { status: 0, data: null };
			} finally {
				if (reader) root.clearTimeout(timeout);
			}
		}

		take(data) {
			if (data && typeof data.session === 'string' && data.session.length >= 20 && data.session.length <= 200) { this.session = data.session; this.save(); }
		}

		/** Abre la sesión una sola vez aunque varias acciones la pidan a la vez. */
		ensure(announce) {
			if (this.session) return Promise.resolve();
			if (!this.opening) {
				this.connecting = true;
				this.refresh();
				this.opening = this.call('sessions', { page: pagePath() }).then((res) => {
					this.connecting = false;
					this.opening = null;
					if (res.status === 201 && res.data && typeof res.data.session === 'string' && res.data.session.length >= 20) {
						this.session = res.data.session;
						this.after = 0;
						if (announce) this.note = announce;
						this.save();
						this.refresh();
						return;
					}
					this.refresh();
					throw { status: res.status };
				});
			}
			return this.opening;
		}

		/**
		 * Dice al servidor quién es la clienta con sesión (cookie y nonce) y en qué producto o categoría está.
		 * Sin sesión de WordPress, sin página de producto o categoría, o si falla, la conversación sigue como visitante.
		 */
		async identify() {
			if (!this.viewer || !this.nonce || !this.kind || !this.pageId || !this.session) return;
			const stamp = this.session + '|' + this.kind + '|' + this.pageId;
			if (this.known === stamp && Date.now() - this.knownAt < 900000) return;
			const res = await this.call('context', { session: this.session, kind: this.kind, id: this.pageId }, true);
			if (res.status === 200) {
				this.take(res.data);
				this.known = this.session + '|' + this.kind + '|' + this.pageId;
				this.knownAt = Date.now();
			}
		}

		deny() {
			this.denied = true;
			this.waiting = false;
			root.clearTimeout(this.timer);
			root.clearTimeout(this.waitTimer);
			this.renew = false;
			this.hideAction();
			this.hideWhatsApp();
			this.clearContact();
			try { root.sessionStorage.removeItem(STORE); } catch (e) { /* sin almacenamiento no hay nada que borrar */ }
			this.alert(TEXT.denied);
			this.refresh();
			if (this.isOpen) this.close.focus();
		}

		// ----- Acción de checkout (VENTA06). -----
		/** Pregunta al servidor si la sesión tiene una acción vigente. Una a la vez; si llega otra mientras tanto, se repite con el cursor más bajo. */
		async checkAction(after) {
			if (this.denied || !this.session || (this.viewer && !this.nonce)) return;
			if (this.checking) { this.recheck = this.recheck < 0 ? after : Math.min(this.recheck, after); return; }
			this.checking = true;
			const used = this.session;
			const cursor = Math.max(0, after);
			const res = await this.call('cart/checkout', { session: used, after: cursor }, true);
			this.checking = false;
			if (used === this.session && res.status === 200 && res.data) {
				this.take(res.data);
				const state = res.data.status;
				if (state === 'ready' && Number.isInteger(res.data.expires_in) && res.data.expires_in > 0 && res.data.expires_in <= 900) this.showAction(res.data.expires_in, cursor);
				else if (state === 'revoked') this.showRevoked();
				// 'none' no retira una acción ya mostrada: puede haberse pedido con un cursor posterior al enlace.
			}
			if ((res.status === 0 || res.status === 429 || res.status >= 500) && this.checkRetries < 3 && !this.denied) {
				this.checkRetries += 1;
				root.setTimeout(() => this.checkAction(cursor), 4000 * this.checkRetries);
			} else if (res.status === 200) this.checkRetries = 0;
			if (this.recheck >= 0) { const next = this.recheck; this.recheck = -1; this.checkAction(next); }
		}

		showAction(seconds, cursor) {
			this.actionAfter = cursor;
			this.hint.textContent = TEXT.actionHint;
			this.hint.removeAttribute('role');
			this.go.hidden = false;
			if (!this.going) { this.go.disabled = false; this.go.textContent = TEXT.actionGo; }
			this.box.hidden = false;
			root.clearTimeout(this.actionTimer);
			this.actionTimer = root.setTimeout(() => this.showRevoked(), seconds * 1000);
		}

		/** Enlace vencido, canjeado o retirado: el botón se quita y se explica cómo pedir otro. */
		showRevoked() {
			root.clearTimeout(this.actionTimer);
			// Un botón que se deshabilita pierde el foco: `going` indica que la persona lo estaba usando.
			const hadFocus = this.go === doc.activeElement || this.going;
			this.going = false;
			this.goKey = '';
			this.hint.textContent = TEXT.actionRevoked;
			this.hint.setAttribute('role', 'alert');
			this.go.hidden = true;
			this.box.hidden = false;
			if (hadFocus && this.isOpen) this.input.focus();
		}

		hideAction() {
			root.clearTimeout(this.actionTimer);
			if (this.box) { this.box.hidden = true; this.go.hidden = true; }
		}

		/** El clic en el botón: una sola solicitud en curso y una clave nueva por intento. */
		async follow() {
			if (this.going || this.denied || !this.session || this.box.hidden || this.go.hidden) return;
			this.going = true;
			this.go.disabled = true;
			this.go.textContent = TEXT.actionBusy;
			this.alert('');
			const key = uuid();
			this.goKey = key;
			const used = this.session;
			const res = await this.call('cart/checkout', { session: used, confirm: true, key, after: this.actionAfter }, true);
			if (used === this.session && res.status === 200 && res.data) {
				this.take(res.data);
				const state = res.data.status;
				if (state === 'go') {
					const target = safeTarget(res.data.url);
					if (target) {
						// Se queda deshabilitado mientras el navegador cambia de página.
						root.location.assign(target);
						return;
					}
				} else if (state === 'repeated') {
					// Un clic anterior ya lo pidió: se espera un momento y se permite un clic nuevo.
					root.setTimeout(() => this.release(), 3000);
					return;
				} else if (state === 'revoked' || state === 'none') {
					this.showRevoked();
					return;
				}
			}
			// Sin respuesta útil (red, límite, destino inválido): se puede reintentar con otra clave.
			this.release();
			this.alert(TEXT.actionFailure);
			this.go.focus();
		}

		/** Deja el botón listo para otro intento. */
		release() {
			this.going = false;
			this.goKey = '';
			if (this.go && !this.go.hidden) { this.go.disabled = false; this.go.textContent = TEXT.actionGo; }
		}

		// El teléfono se envía aparte del historial y solo se mantiene en el campo del formulario.
		clearContact() {
			this.contactBox?.remove();
			this.contactBox = null;
			this.callbackRequested = false;
			this.checkedHours = false;
		}

		async checkHours() {
			if (this.checkedHours || this.denied || !this.session || this.contactBox) return;
			this.checkedHours = true;
			if (this.callbackRequested) { this.showContact(null); return; }
			const session = this.session;
			const res = await this.call('contact', { session, action: 'offer' });
			if (this.denied || session !== this.session || res.status !== 200 || !res.data) return;
			this.take(res.data);
			if (res.data.offline && res.data.consent && res.data.consent_hash && res.data.consent_version) this.showContact(res.data);
		}

		showContact(offer) {
			const box = element('details', 'bsc-web__contact');
			this.contactBox = box;
			const summary = element('summary', '', offer ? 'Fuera de horario · Solicitar contacto' : 'Contacto solicitado');
			const status = element('p', '', offer ? offer.text : '');
			status.setAttribute('role', 'status');
			const form = element('form');
			const phone = element('input');
			phone.type = 'tel';
			phone.autocomplete = 'tel';
			phone.maxLength = 24;
			phone.minLength = 10;
			phone.required = true;
			phone.placeholder = 'Celular en Colombia';
			phone.setAttribute('aria-label', phone.placeholder);
			const preference = element('select');
			preference.setAttribute('aria-label', 'Cómo prefieres que te contactemos');
			for (const [value, text] of [['call', 'Llamada'], ['whatsapp', 'WhatsApp']]) {
				const option = element('option', '', text);
				option.value = value;
				preference.append(option);
			}
			const label = element('label');
			const consent = element('input');
			consent.type = 'checkbox';
			consent.required = true;
			label.append(consent, ' ' + (offer?.consent || ''));
			const send = element('button', 'bsc-web__send', 'Solicitar contacto');
			send.type = 'submit';
			const withdraw = element('button', 'bsc-web__send', 'Retirar solicitud');
			withdraw.type = 'button';
			withdraw.hidden = Boolean(offer);
			form.append(phone, preference, label, send);
			form.hidden = !offer;
			box.append(summary, status, form, withdraw);
			this.box.after(box);
			const submit = async (action, fields = {}) => {
				if (send.disabled || this.denied || !this.session) return;
				send.disabled = withdraw.disabled = true;
				const session = this.session;
				const res = await this.call('contact', { session, action, ...fields });
				if (this.contactBox !== box || this.denied) return;
				send.disabled = withdraw.disabled = false;
				if (session !== this.session || res.status !== 200 || !res.data) {
					status.textContent = 'No pudimos confirmar la solicitud. Inténtalo de nuevo.';
					return;
				}
				this.take(res.data);
				status.textContent = res.data.message || 'Revisa los datos e inténtalo de nuevo.';
				if (res.data.reason === 'consent_stale') {
					consent.checked = false;
					label.replaceChildren(consent, ' ' + res.data.consent);
					offer = res.data;
					return;
				}
				const removed = res.data.status === 'withdrawn' || res.data.reason === 'nothing_to_withdraw';
				if (!removed && !['saved', 'duplicate'].includes(res.data.status)) return;
				phone.value = '';
				consent.checked = false;
				form.hidden = true;
				withdraw.hidden = removed;
				this.callbackRequested = !removed;
				this.save();
				summary.textContent = removed ? 'Solicitud retirada' : 'Contacto solicitado';
				summary.focus();
			};
			form.addEventListener('submit', (event) => {
				event.preventDefault();
				if (form.hidden || !offer || !consent.checked) return;
				submit('save', { phone: phone.value.trim(), preference: preference.value, consent: true,
					consent_hash: offer.consent_hash, consent_version: offer.consent_version });
			});
			withdraw.addEventListener('click', () => submit('withdraw'));
		}

		// ----- Continuidad a WhatsApp (CAN04). -----
		/** Pregunta una vez por sesión si el servidor ofrece seguir por WhatsApp. Sin ruta, sin sesión o con error no se muestra nada. */
		async checkWhatsApp() {
			if (this.denied || !this.session || this.waAsked || this.waChecking || (this.viewer && !this.nonce)) return;
			this.waChecking = true;
			const used = this.session;
			const res = await this.call('continue', { session: used }, true);
			this.waChecking = false;
			if (used !== this.session) return;
			if (res.status === 200 && res.data) {
				this.take(res.data);
				this.waAsked = true;
				if (res.data.status === 'available') this.showWhatsApp();
			} else if (res.status === 403 || res.status === 404) this.waAsked = true;
			// Red caída o límite: no se marca como consultado y se vuelve a preguntar con la próxima respuesta.
		}

		/** La tarjeta se crea solo cuando el servidor ofrece la continuidad: sin oferta no hay nada en el DOM. */
		buildWhatsApp() {
			if (this.wbox) return;
			const wbox = element('div', 'bsc-web__action bsc-web__wa');
			const whint = element('p', 'bsc-web__notice');
			const wask = element('button', 'bsc-web__send bsc-web__go', TEXT.waAsk);
			wask.type = 'button';
			const wopen = element('button', 'bsc-web__send bsc-web__go', TEXT.waOpen);
			wopen.type = 'button';
			wopen.hidden = true;
			wbox.append(whint, wask, wopen);
			this.box.after(wbox);
			Object.assign(this, { wbox, whint, wask, wopen });
			wask.addEventListener('click', () => this.prepareWhatsApp());
			wopen.addEventListener('click', () => this.openWhatsApp());
		}

		showWhatsApp() {
			this.buildWhatsApp();
			if (!this.waUrl) this.whint.textContent = TEXT.waHint;
			this.whint.removeAttribute('role');
			this.wbox.hidden = false;
			if (!this.waBusy && !this.waUrl) { this.wask.hidden = false; this.wask.disabled = false; this.wask.textContent = TEXT.waAsk; }
		}

		hideWhatsApp() {
			root.clearTimeout(this.waTimer);
			this.waUrl = '';
			this.waAsked = false;
			if (this.wbox) { this.wbox.hidden = true; this.wopen.hidden = true; this.wask.hidden = false; }
		}

		/** Primer paso: pide el enlace. Una solicitud a la vez, con una clave nueva por intento; no abre nada. */
		async prepareWhatsApp() {
			if (this.waBusy || this.denied || !this.session || !this.wbox || this.wbox.hidden) return;
			this.waBusy = true;
			this.wask.disabled = true;
			this.wask.textContent = TEXT.waBusy;
			this.alert('');
			const used = this.session;
			const res = await this.call('continue', { session: used, confirm: true, key: uuid() }, true);
			this.waBusy = false;
			if (used !== this.session) return;
			if (res.status === 200 && res.data) {
				this.take(res.data);
				const target = res.data.status === 'go' ? safeWhatsApp(res.data.url) : '';
				const seconds = res.data.expires_in;
				if (target && Number.isInteger(seconds) && seconds > 0 && seconds <= 3600) {
					this.waUrl = target;
					this.whint.textContent = TEXT.waReady;
					this.whint.removeAttribute('role');
					this.wask.hidden = true;
					this.wopen.hidden = false;
					this.wopen.disabled = false;
					root.clearTimeout(this.waTimer);
					this.waTimer = root.setTimeout(() => this.expireWhatsApp(), seconds * 1000);
					this.wopen.focus();
					return;
				}
				if (res.data.status === 'rejected') {
					this.wask.hidden = true;
					this.wopen.hidden = true;
					this.whint.textContent = TEXT.waGone;
					this.whint.setAttribute('role', 'alert');
					if (this.isOpen) this.input.focus();
					return;
				}
			}
			// Sin respuesta útil (red, límite, destino inválido): la conversación sigue y se puede reintentar.
			this.wask.disabled = false;
			this.wask.textContent = TEXT.waAsk;
			this.alert(TEXT.waFailure);
			this.wask.focus();
		}

		/** Segundo paso: la clienta ya vio el aviso y pulsa; solo entonces se abre WhatsApp, sin dejar referencia a la tienda. */
		openWhatsApp() {
			const target = this.waUrl;
			if (!target || !this.wopen || this.wopen.hidden) return;
			root.open(target, '_blank', 'noopener,noreferrer');
		}

		/** El código vale una hora: pasado ese tiempo el destino se descarta y se explica cómo pedir otro. */
		expireWhatsApp() {
			this.waUrl = '';
			if (!this.wbox) return;
			const hadFocus = this.wopen === doc.activeElement;
			this.wopen.hidden = true;
			this.wask.hidden = false;
			this.wask.disabled = false;
			this.wask.textContent = TEXT.waAsk;
			this.whint.textContent = TEXT.waExpired;
			this.whint.setAttribute('role', 'alert');
			if (hadFocus && this.isOpen) this.wask.focus();
		}

		// ----- Envío. -----
		submit() {
			if (this.denied) return;
			const text = this.input.value.replace(/\r\n?/g, '\n').trim();
			const problem = check(text);
			if (problem === 'empty') { this.input.focus(); return; }
			if (problem) { this.alert(TEXT[problem], { fieldError: true }); this.input.focus(); return; }
			if (Date.now() < this.blockedUntil) { this.alert(TEXT.pause); this.input.focus(); return; }
			this.alert('');
			this.quiet();
			const item = this.add('me', text, { state: 'sending', key: uuid() });
			this.input.value = '';
			this.counter();
			this.refresh();
			this.deliver(item);
		}

		retry(item) {
			if (this.denied) return;
			if (Date.now() < this.blockedUntil) { this.alert(TEXT.pause); return; }
			this.alert('');
			item.state = 'sending';
			this.refresh();
			this.deliver(item);
			this.input.focus();
		}

		deliver(item) {
			this.queue = this.queue.then(() => this.transmit(item)).catch(() => { if (item.state === 'sending') this.fail(item, TEXT.failure, 0); });
			return this.queue;
		}

		fail(item, message, cooldown) {
			item.state = 'failed';
			if (cooldown) this.blockedUntil = Date.now() + cooldown;
			this.alert(message);
			this.save();
			this.refresh();
		}

		async transmit(item) {
			this.touch();
			this.note = '';
			let renewed = false;
			for (let attempt = 0; attempt < 2; attempt++) {
				try {
					await this.ensure(renewed ? TEXT.renewed : '');
				} catch (error) {
					if (error.status === 403) this.deny();
					else this.fail(item, error.status === 429 ? TEXT.tries : TEXT.failure, error.status === 429 ? COOLDOWN_OPEN : 0);
					if (error.status === 403) item.state = 'failed';
					this.refresh();
					return;
				}
				await this.identify();
				const used = this.session;
				const res = await this.call('messages', { session: used, key: item.key, text: item.text });
				if (res.status === 202) {
					this.take(res.data);
					item.state = 'sent';
					this.waiting = true;
					this.slow = false;
					root.clearTimeout(this.waitTimer);
					this.waitTimer = root.setTimeout(() => { this.slow = true; this.refresh(); }, WAIT_MS);
					this.errors = 0;
					this.reconnecting = false;
					this.idle = 0;
					this.save();
					this.refresh();
					this.schedule(1500);
					return;
				}
				if (res.status === 403 && !renewed) {
					// La sesión venció o se revocó: se abre otra y se reenvía con la misma clave (la clave vale por sesión).
					renewed = true;
					if (this.session === used) { this.clearContact(); this.session = ''; this.after = 0; }
					continue;
				}
				if (res.status === 403) { item.state = 'failed'; this.deny(); this.save(); return; }
				if (res.status === 429) return this.fail(item, TEXT.fast, COOLDOWN_SEND);
				if (res.status === 400) return this.fail(item, TEXT.rejected, 0);
				if (res.status === 409) { item.key = uuid(); return this.fail(item, TEXT.rejected, 0); }
				return this.fail(item, TEXT.failure, 0);
			}
		}

		// ----- Consulta de respuestas con intervalo prudente. -----
		allowed() {
			if (this.denied) return false;
			// Sin sesión por una renovación pendiente solo se insiste con la ventana abierta.
			if (!this.session) return this.renew && this.isOpen;
			return this.isOpen || Date.now() - this.activity < ACTIVE_MS;
		}

		delay() {
			const ceiling = Date.now() - this.activity >= ACTIVE_MS ? 30000 : 15000;
			const base = Math.min(ceiling, 2000 * Math.pow(1.5, Math.min(8, this.idle)));
			let wait = base * Math.pow(2, Math.min(this.errors, 5));
			if (!this.isOpen) wait *= 3;
			return Math.min(60000, wait);
		}

		// Al volver, el cursor permite recoger lo acumulado sin mantener un sondeo de fondo.
		canPoll() {
			return !doc.hidden && root.navigator.onLine !== false && this.allowed();
		}

		schedule(wait) {
			root.clearTimeout(this.timer);
			if (!this.canPoll()) return;
			const delay = Math.max(this.pollAfter - Date.now(), wait === undefined ? this.delay() : wait);
			this.timer = root.setTimeout(() => this.poll(), delay);
		}

		/** Al volver a la pestaña o abrir la ventana se consulta ya, sin esperar el intervalo largo. */
		wake() {
			this.schedule(0);
		}

		async poll() {
			if (this.polling) return;
			if (!this.canPoll()) return;
			this.polling = true;
			if (!this.session) {
				await this.renewSession();
				this.polling = false;
				return;
			}
			const session = this.session;
			const res = await this.call('poll', { session, after: this.after });
			this.polling = false;
			if (session !== this.session) { this.schedule(0); return; }
			const updateStatus = !this.loaded || this.reconnecting;
			this.loaded = true;
			if (res.status === 200 && res.data && Array.isArray(res.data.messages)) {
				this.take(res.data);
				this.checkHours();
				this.errors = 0;
				this.renewals = 0;
				this.reconnecting = false;
				const fresh = res.data.messages.filter((m) => m && Number.isInteger(m.seq) && m.seq > this.after && typeof m.text === 'string');
				// CX09: la tarjeta solo se pinta si su guion cargó; si no, se pinta el texto equivalente.
				if (fresh.some((m) => m.rich && typeof m.rich === 'object')) await this.loadScript('widget-cards.js');
				if (session !== this.session) { this.schedule(0); return; }
				fresh.forEach((m) => { this.add('bsc', hideLink(m.text), m.rich && typeof m.rich === 'object' ? { seq: m.seq, rich: m.rich } : { seq: m.seq }); });
				const next = Number.isInteger(res.data.next) ? res.data.next : this.after;
				const cursor = this.after;
				this.after = Math.max(next, fresh.reduce((top, m) => Math.max(top, m.seq), cursor));
				if (fresh.length) {
					this.idle = 0;
					this.waiting = false;
					this.note = '';
					root.clearTimeout(this.waitTimer);
					if (!this.isOpen) this.unread += fresh.length;
					this.touch();
					this.checkAction(fresh.reduce((low, m) => Math.min(low, m.seq), fresh[0].seq) - 1);
					this.checkWhatsApp();
				} else {
					this.idle += 1;
					if (cursor !== this.after) this.save();
				}
				if (fresh.length || updateStatus) this.refresh();
				this.schedule();
				return;
			}
			if (res.status === 403) {
				// Sesión vencida: se abre otra y se sigue con lo que ya está en pantalla. Si la nueva también se rechaza
				// al consultar, no es caducidad: el chat se da por denegado y no se abren más sesiones.
				if (this.renewals >= 1) { this.deny(); return; }
				this.renewals += 1;
				this.clearContact();
				this.session = '';
				this.after = 0;
				this.renew = true;
				await this.renewSession();
				return;
			}
			if (res.status === 429) this.pollAfter = Date.now() + POLL_COOLDOWN_MS;
			this.errors += 1;
			this.reconnecting = true;
			this.refresh();
			this.schedule();
		}

		/** Abre la sesión que falta tras un 403 en la consulta. Un fallo temporal reintenta con retroceso. */
		async renewSession() {
			try {
				await this.ensure(TEXT.renewedPoll);
				this.renew = false;
				this.errors = 0;
				this.reconnecting = false;
				this.save();
				this.refresh();
				this.schedule(0);
			} catch (error) {
				if (error.status === 403) { this.deny(); return; }
				this.errors += 1;
				this.reconnecting = true;
				this.refresh();
				// Con la ventana cerrada `allowed()` es falso: se reintenta al volver a abrirla.
				this.schedule();
			}
		}

		// ----- Aviso de ayuda (CX09). -----
		/** Arranca el aviso discreto solo si la pestaña aún no lo mostró ni lo descartó; si ya ocurrió, ni siquiera se carga el guion. */
		async startNudge() {
			try {
				const saved = JSON.parse(root.sessionStorage.getItem(NUDGE_KEY) || 'null');
				if (saved && saved.shown === true) return;
			} catch (e) { /* Sin almacenamiento o valor alterado: el módulo decide. */ }
			if (!(await this.loadScript('widget-nudge.js')) || !root.BSCWebNudge || this.denied) return;
			const path = String(root.location.pathname || '/');
			const page = this.kind === 'product' ? 'product' : this.kind === 'category' ? 'category' : path === '/' ? 'home' : 'other';
			this.nudge = root.BSCWebNudge.start({
				doc, win: root, storage: root.sessionStorage, now: () => Date.now(),
				setTimeout: (fn, ms) => root.setTimeout(fn, ms), clearTimeout: (id) => root.clearTimeout(id),
				page, enabled: true, consentRequired: true,
				consent: () => {
					const match = doc.cookie.split(';').map((part) => part.trim()).find((part) => part.startsWith(CONSENT_COOKIE + '='));
					const value = match ? match.slice(CONSENT_COOKIE.length + 1) : '';
					return value === 'granted' || value === 'denied' ? value : 'unknown';
				},
				request: async (signal) => {
					// Sin sesión de chat y sin datos de la visitante: el servidor decide con el carrito de la tienda (cookie) y la IP.
					const res = await this.call('nudge', { page, signal }, true);
					return res.status === 200 && res.data ? res.data.nudge : null;
				},
				isTyping: () => doc.activeElement === this.input,
				isChatOpen: () => this.isOpen,
				mount: this.host,
				onAccept: () => this.openWindow()
			});
		}

		quiet() {
			if (this.nudge) this.nudge.activity();
		}

		start() {
			this.build();
			this.startNudge();
			if (this.session && this.allowed()) this.schedule(0);
			// Conversación recargada: si ya hubo respuestas, el servidor dice si la acción sigue vigente.
			if (this.session && this.allowed() && this.items.some((m) => m.from === 'bsc')) { this.checkAction(0); this.checkWhatsApp(); }
		}
	}

	function inject(host) {
		const chat = new Chat(host);
		const link = doc.createElement('link');
		link.rel = 'stylesheet';
		link.href = chat.css.href;
		const run = () => { chat.start(); };
		link.addEventListener('load', run, { once: true });
		// Sin hoja no hay burbuja: sería un botón sin forma. La visitante sigue con la tienda normal.
		doc.head.appendChild(link);
		return chat;
	}

	function boot() {
		const host = doc.querySelector('[data-bsc-web]');
		if (!host || host.dataset.bscWebStarted) return;
		host.dataset.bscWebStarted = '1';
		let started = false;
		const go = () => {
			if (started) return;
			started = true;
			['pointerdown', 'keydown', 'touchstart', 'scroll'].forEach((name) => root.removeEventListener(name, go, true));
			try { inject(host); } catch (e) { host.remove(); }
		};
		['pointerdown', 'keydown', 'touchstart', 'scroll'].forEach((name) => root.addEventListener(name, go, { capture: true, once: true, passive: true }));
		if (typeof root.requestIdleCallback === 'function') root.requestIdleCallback(go, { timeout: 2500 });
		else root.setTimeout(go, 1500);
	}

	if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot, { once: true });
	else boot();
}(window));
