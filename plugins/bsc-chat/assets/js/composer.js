(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	const element = (tag, cls, text) => {
		const node = document.createElement(tag);
		if (cls) node.className = cls;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	// Borradores solo en memoria, con la misma interfaz que Store.draft().
	class MemoryDrafts {
		constructor() { this.map = new Map(); }
		draft(id, mode, value) {
			const key = JSON.stringify([id, mode]);
			if (value === undefined) return this.map.get(key) || '';
			if (value) this.map.set(key, value); else this.map.delete(key);
		}
		clear() { this.map.clear(); }
		forget(id) {
			for (const key of this.map.keys()) if (JSON.parse(key)[0] === id) this.map.delete(key);
		}
	}
	const MODES = { reply: { action: 'messages', label: 'Respuesta', field: 'Respuesta al cliente', submit: 'Enviar respuesta', ok: 'Respuesta registrada.' },
		note: { action: 'notes', label: 'Nota privada', field: 'Nota privada', submit: 'Guardar nota privada', ok: 'Nota guardada.' } };
	const TRANSITIONS = {
		resume: { label: 'Devolver al bot', ask: '¿Devolver la conversación al bot?', ok: 'Conversación devuelta al bot.' },
		resolve: { label: 'Resolver', ask: '¿Resolver la conversación?', ok: 'Conversación resuelta.' }
	};

	/**
	 * Zona de respuesta de un hilo: tomar, responder, nota privada y transiciones.
	 * No conoce la red: recibe prepare(id, action, body) -> { key, send } y send(command).
	 */
	class Composer {
		constructor({ root: container, userId, can, prepare, send, reload, store, assignees = [], announce, onChange, onRevoke, onReauth, now = () => Date.now() }) {
			this.root = container;
			this.userId = Number(userId);
			this.can = can;
			this.prepare = prepare;
			this.sendCommand = send;
			this.reload = reload;
			this.drafts = store || new MemoryDrafts();
			this.assignees = assignees;
			this.announceOut = announce;
			this.onChange = onChange;
			this.onRevoke = onRevoke;
			this.onReauth = onReauth;
			this.now = now;
			this.thread = null;
			this.mode = 'reply';
			this.panel = null;
			this.busyIds = new Set();
			this.pending = new Map();
			this.failure = '';
			this.view = 'empty';
			this.timer = null;
			this.status = element('p', 'bsc-chat__cmp-status');
			this.status.setAttribute('role', 'status');
			this.signature = '';
			this.generation = 0;
		}
		// El estado ocupado es por hilo: un envío en curso en uno no bloquea a los demás.
		isBusy() { return this.busyIds.has(this.thread?.id); }
		announce(message) {
			this.status.textContent = message;
			this.announceOut?.(message);
		}
		stopTimer() { if (this.timer !== null) root.clearInterval(this.timer); this.timer = null; }
		clear(view) {
			this.stopTimer();
			this.view = view;
			this.thread = null;
			this.signature = '';
			this.panel = null;
			this.failure = '';
			this.generation++;
			this.root.replaceChildren();
		}
		loading() { this.clear('loading'); this.root.append(element('p', 'bsc-chat__empty', 'Preparando respuesta…'), this.status); }
		empty() { this.clear('empty'); this.root.append(element('p', 'bsc-chat__empty', 'Selecciona una conversación para responder.'), this.status); }
		error(retry) {
			this.clear('error');
			const retryButton = this.control('Reintentar', retry, true);
			this.root.append(element('p', 'bsc-chat__empty', 'No se pudo preparar la respuesta.'), retryButton, this.status);
		}
		revoke() {
			// El permiso es de toda la sesión: se descartan los borradores de todos los hilos.
			if (typeof this.drafts.clear === 'function') this.drafts.clear();
			else if (this.thread) this.drafts.forget?.(this.thread.id);
			this.pending.clear();
			this.clear('revoked');
			this.root.append(element('p', 'bsc-chat__empty', 'Tu permiso para responder ya no está disponible.'), this.status);
			this.announce('Permiso retirado.');
		}
		control(label, fn, secondary = false) {
			const node = element('button', 'bsc-chat__button' + (secondary ? ' bsc-chat__button--secondary' : ''), label);
			node.type = 'button';
			node.addEventListener('click', fn);
			return node;
		}
		// Muestra el hilo. Si responsable y estado no cambiaron, conserva lo que se escribe.
		render(thread) {
			if (!thread) return this.empty();
			const signature = [thread.id, thread.state, thread.owner_id ?? '', this.view === 'expired' ? 'x' : ''].join('|');
			const sameThread = this.thread?.id === thread.id;
			this.thread = thread;
			if (signature === this.signature && this.view === 'thread') return;
			if (!sameThread) { this.mode = 'reply'; this.panel = null; this.failure = ''; }
			this.signature = signature;
			this.view = 'thread';
			this.draw();
		}
		minutes(since) {
			const start = Date.parse(since);
			if (Number.isNaN(start)) return '';
			const minutes = Math.max(0, Math.floor((this.now() - start) / 60000));
			return minutes < 1 ? 'Menos de 1 min' : minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
		}
		draw(focus) {
			const thread = this.thread;
			this.stopTimer();
			this.root.replaceChildren();
			if (this.view === 'expired') return this.drawExpired();
			const waiting = thread.state === 'waiting' || thread.state === 'bot';
			if (waiting) this.drawWaiting(thread);
			else if (thread.state === 'human' && thread.owner_id === this.userId && this.can('reply')) this.drawEditor(focus);
			else this.drawReadonly(thread);
			if (!waiting) this.drawActions(thread, focus);
			this.root.append(this.status);
			if (this.failure) this.root.append(element('p', 'bsc-chat__cmp-error', this.failure));
		}
		drawWaiting(thread) {
			const reason = element('div', 'bsc-chat__reason');
			reason.append(element('strong', '', thread.reason || 'Conversación con el bot'));
			reason.append(element('p', 'bsc-chat__channel', thread.state === 'waiting' ? 'Bot en pausa · En espera' : 'Bot activo'));
			if (thread.state === 'waiting' && thread.waiting_since) {
				const clock = element('p', 'bsc-chat__channel bsc-chat__cmp-clock');
				const render = () => { clock.textContent = 'Esperando hace ' + this.minutes(thread.waiting_since); };
				render();
				this.timer = root.setInterval(render, 30000);
				reason.append(clock);
			}
			this.root.append(reason);
			if (this.can('reply')) {
				const take = this.control('Tomar chat', () => this.run('take', { version: this.thread.version }, null, 'Chat tomado.'));
				take.disabled = this.isBusy();
				this.root.append(take);
			}
		}
		drawReadonly(thread) {
			let text = 'Solo la persona asignada puede responder.';
			if (thread.state === 'resolved') text = 'Conversación resuelta';
			else if (thread.state === 'human') text = 'Atiende ' + (thread.owner_name || 'otra persona') + '. Solo la persona asignada puede responder.';
			this.root.append(element('p', 'bsc-chat__channel bsc-chat__cmp-readonly', text));
		}
		drawEditor(focus) {
			const thread = this.thread;
			if (this.mode === 'note' && !this.can('notes')) this.mode = 'reply';
			const mode = this.mode;
			const spec = MODES[mode];
			if (this.can('notes')) {
				const modes = element('div', 'bsc-chat__modes');
				modes.setAttribute('role', 'group');
				modes.setAttribute('aria-label', 'Tipo de mensaje');
				for (const key of ['reply', 'note']) {
					const choice = this.control(MODES[key].label, () => { this.mode = key; this.failure = ''; this.draw('editor'); }, true);
					choice.setAttribute('aria-pressed', String(mode === key));
					modes.append(choice);
				}
				this.root.append(modes);
			}
			const form = element('form', 'bsc-chat__form' + (mode === 'note' ? ' bsc-chat__form--note' : ''));
			form.noValidate = true;
			const input = element('textarea');
			input.maxLength = 2000;
			input.rows = 3;
			input.enterKeyHint = 'enter';
			input.setAttribute('aria-label', spec.field);
			input.placeholder = mode === 'note' ? 'Escribe una nota privada' : 'Escribe una respuesta';
			input.value = this.drafts.draft(thread.id, mode);
			input.addEventListener('input', () => { this.drafts.draft(thread.id, mode, input.value); });
			// Enter solo inserta salto de línea; únicamente Ctrl o Cmd con Enter envía, y siempre en el modo de este formulario.
			input.addEventListener('keydown', (event) => {
				if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.isComposing) { event.preventDefault(); form.requestSubmit(); }
			});
			const submit = element('button', 'bsc-chat__button', spec.submit);
			submit.type = 'submit';
			submit.disabled = this.isBusy();
			form.append(input, submit);
			form.addEventListener('submit', (event) => {
				event.preventDefault();
				const text = input.value.trim();
				if (!text) { this.failure = 'Escribe un texto antes de continuar.'; this.draw('editor'); return; }
				this.failure = '';
				this.submitText(mode, text);
			});
			this.root.append(form);
			if (focus === 'editor') input.focus();
		}
		drawActions(thread, focus) {
			const own = thread.state === 'human' && thread.owner_id === this.userId;
			const items = [];
			if (thread.state === 'human' && this.can('assign')) items.push(['assign', 'Reasignar']);
			if (own && this.can('reply')) items.push(['resume', TRANSITIONS.resume.label], ['resolve', TRANSITIONS.resolve.label]);
			if (!items.length) return;
			const bar = element('div', 'bsc-chat__cmp-actions');
			bar.setAttribute('role', 'group');
			bar.setAttribute('aria-label', 'Acciones de la conversación');
			for (const [action, label] of items) {
				const trigger = this.control(label, () => { this.panel = action; this.failure = ''; this.draw('panel'); }, true);
				trigger.dataset.action = action;
				trigger.disabled = this.isBusy();
				bar.append(trigger);
			}
			this.root.append(bar);
			if (this.panel) this.drawPanel(this.panel, focus === 'panel');
		}
		drawPanel(action, focus) {
			const panel = element('form', 'bsc-chat__cmp-panel');
			panel.noValidate = true;
			panel.setAttribute('aria-label', action === 'assign' ? 'Reasignar conversación' : TRANSITIONS[action].label);
			let field = null;
			if (action === 'assign') {
				const label = element('label', 'bsc-chat__cmp-label', 'Asesora responsable');
				if (this.assignees.length) {
					field = element('select');
					field.append(element('option', '', 'Elegir asesora'));
					field.firstChild.value = '';
					for (const person of this.assignees) { const option = element('option', '', person.name); option.value = String(person.id); field.append(option); }
				} else {
					field = element('input');
					field.type = 'number';
					field.min = '1';
					field.inputMode = 'numeric';
				}
				label.append(field);
				panel.append(label);
			} else panel.append(element('p', 'bsc-chat__cmp-ask', TRANSITIONS[action].ask));
			const ok = element('button', 'bsc-chat__button', action === 'assign' ? 'Confirmar reasignación' : 'Confirmar');
			ok.type = 'submit';
			ok.disabled = this.isBusy();
			const cancel = this.control('Cancelar', () => this.closePanel(action), true);
			panel.addEventListener('keydown', (event) => { if (event.key === 'Escape') { event.stopPropagation(); this.closePanel(action); } });
			panel.append(ok, cancel);
			panel.addEventListener('submit', (event) => {
				event.preventDefault();
				if (action === 'assign') {
					const id = Number(field.value);
					if (!Number.isSafeInteger(id) || id < 1) { this.failure = 'Indica la asesora que recibirá la conversación.'; this.draw('panel'); return; }
					this.failure = '';
					this.run('assign', { version: this.thread.version, assignee_id: id }, null, 'Conversación reasignada.', true);
				} else {
					this.failure = '';
					this.run(action, { version: this.thread.version }, null, TRANSITIONS[action].ok, true);
				}
			});
			this.root.append(panel);
			if (focus) (field || ok).focus();
		}
		closePanel(action) {
			this.panel = null;
			this.draw();
			this.root.querySelector('[data-action="' + action + '"]')?.focus();
		}
		drawExpired() {
			this.root.append(element('p', 'bsc-chat__empty', 'Tu sesión caducó. Vuelve a iniciar sesión para continuar. Tus borradores siguen en esta pantalla.'));
			this.root.append(this.control('Iniciar sesión de nuevo', () => this.onReauth?.()), this.status);
		}
		// Reanuda tras reautenticar sin perder los borradores.
		reauthenticated() {
			if (this.view !== 'expired') return;
			this.view = 'thread';
			this.signature = '';
			this.failure = '';
			this.draw('editor');
			this.announce('Sesión restablecida.');
		}
		submitText(mode, text) {
			const id = this.thread.id;
			const key = JSON.stringify([id, mode]);
			const spec = MODES[mode];
			let pending = this.pending.get(key);
			// Mismo texto tras un fallo de red: se reutiliza el comando y su clave aunque la versión haya cambiado,
			// por si el primer envío sí llegó. La clave se renueva solo tras un éxito o si cambia el texto.
			if (!pending || pending.text !== text) {
				pending = { text, version: this.thread.version, command: this.prepare(id, spec.action, { version: this.thread.version, text }) };
				this.pending.set(key, pending);
			}
			this.run(spec.action, null, { key, mode, text, command: pending.command }, spec.ok);
		}
		async run(action, body, text, okMessage, fromPanel = false) {
			if (!this.thread || this.isBusy()) return;
			const thread = this.thread;
			const id = thread.id;
			const generation = this.generation;
			const command = text ? text.command : this.prepare(id, action, body);
			this.busyIds.add(id);
			this.root.querySelectorAll('button').forEach((node) => { node.disabled = true; });
			this.announce('Procesando…');
			try {
				const result = await this.sendCommand(command);
				if (text) {
					this.pending.delete(text.key);
					if (this.drafts.draft(id, text.mode).trim() === text.text) this.drafts.draft(id, text.mode, '');
				}
				this.busyIds.delete(id);
				if (action === 'assign' || action === 'resume' || action === 'resolve') this.panel = null;
				this.onChange?.(action, result);
				if (this.thread?.id !== id || generation !== this.generation) return;
				if (result && result.id === id && !text) this.thread = result;
				this.signature = '';
				this.render(this.thread);
				this.announce(okMessage);
				if (text && this.mode === text.mode) this.root.querySelector('textarea')?.focus();
				else if (action === 'take') this.root.querySelector('textarea')?.focus();
				else if (!text) (this.root.querySelector('[data-action]') || this.root.querySelector('textarea'))?.focus();
			} catch (error) {
				this.busyIds.delete(id);
				if (error?.name === 'AbortError') { if (this.thread?.id === id) this.draw(); return; }
				// Sesión y permiso son globales: se aplican aunque ya se muestre otro hilo.
				if (error?.status === 403) { this.onRevoke?.(); this.revoke(); return; }
				if (this.thread?.id !== id || generation !== this.generation) {
					if (error?.status === 401 && this.thread) { this.view = 'expired'; this.draw(); }
					return;
				}
				if (error?.status === 401) {
					this.view = 'expired';
					this.draw();
					this.announce('Sesión caducada.');
					this.root.querySelector('button')?.focus();
					return;
				}
				if (error?.status === 409) { await this.conflict(id); return; }
				this.failure = text ? 'No se confirmó el envío. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.' : 'No se confirmó la operación. Revisa el historial antes de reintentar.';
				this.draw(text ? 'editor' : fromPanel ? 'panel' : undefined);
				this.announce('Operación sin confirmar.');
			}
		}
		async conflict(id) {
			this.announce('El chat cambió de responsable. Se conserva el borrador.');
			try {
				const current = await this.reload?.(id);
				if (current && this.thread?.id === id) { this.panel = null; this.failure = ''; this.signature = ''; this.render(current); this.announce('El chat cambió de responsable. Se conserva el borrador.'); }
			} catch (error) {
				if (this.thread?.id === id) { this.failure = 'El chat cambió y no se pudo consultar. Reintenta en un momento.'; this.draw(); }
			}
		}
		destroy() { this.stopTimer(); this.generation++; this.root.replaceChildren(); }
	}
	ns.Composer = Composer;
})(globalThis);
