(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	const element = (tag, className, text) => {
		const node = root.document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const channels = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
	const normalize = value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es').trim();
	const clock = value => {
		const date = new Date(value);
		return value && !Number.isNaN(date.getTime()) ? new Intl.DateTimeFormat('es-CO', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date) : '';
	};
	class InboxList {
		constructor({ root: container, rows, search, channel, userId, canTeam = false, avatar, openThread }) {
			Object.assign(this, { root: container, rows, search, channel, userId, canTeam, avatar, openThread });
			this.items = [];
			this.selected = null;
			this.mode = 'loading';
			this.collapsed = new Set(['resolved']);
			this.filter = () => this.draw();
			search.addEventListener('input', this.filter);
			channel.addEventListener('change', this.filter);
		}
		render(threads, selectedId, more = null) {
			this.more = more;
			this.items = Array.from(threads instanceof Map ? threads.values() : threads || []);
			this.selected = selectedId;
			this.mode = 'ready';
			this.draw();
		}
		loading() { this.state('Cargando conversaciones…', null, 'loading'); }
		error(retry) { this.state('No se pudieron cargar las conversaciones.', retry, 'error'); }
		revoke() {
			this.items = [];
			this.selected = null;
			this.state('Tu sesión o permiso ya no está disponible.', null, 'denied');
		}
		state(message, retry, mode) {
			this.mode = mode;
			this.rows.replaceChildren(element('p', 'bsc-chat__empty', message));
			this.rows.firstChild.setAttribute('role', 'status');
			if (retry) {
				const button = element('button', 'bsc-chat__button bsc-chat__list-action', 'Reintentar');
				button.type = 'button';
				button.addEventListener('click', retry);
				this.rows.append(button);
			}
		}
		group(thread) {
			if (thread.state === 'human') {
				if (String(thread.owner_id) === String(this.userId) && this.userId != null) return 'mine';
				return this.canTeam ? 'team' : null;
			}
			return ['waiting', 'bot', 'resolved'].includes(thread.state) ? thread.state : null;
		}
		preview(thread) {
			return thread.preview_visibility === 'private' || thread.preview_type === 'note' || thread.preview_internal === true ? '' : String(thread.preview || '');
		}
		draw() {
			if (this.mode !== 'ready') return;
			const active = root.document.activeElement;
			const focusId = this.rows.contains(active) ? active.dataset.id : null;
			const focusGroup = this.rows.contains(active) ? active.dataset.group : null;
			const scroll = this.rows.scrollTop;
			const term = normalize(this.search.value);
			const channel = this.channel.value;
			const groups = new Map([['waiting', []], ['mine', []], ['team', []], ['bot', []], ['resolved', []]]);
			for (const thread of this.items) {
				const group = this.group(thread);
				if (!group || !groups.has(group) || (channel && channel !== thread.channel)) continue;
				if (term && !normalize(thread.display_name + ' ' + this.preview(thread)).includes(term)) continue;
				groups.get(group).push(thread);
			}
			const fragment = root.document.createDocumentFragment();
			const labels = { waiting: 'Por revisar', mine: 'Mis chats', team: 'Equipo', bot: 'Con el bot', resolved: 'Resueltas' };
			let count = 0;
			for (const [key, items] of groups) {
				if (!items.length) continue;
				count += items.length;
				items.sort((a, b) => {
					const order = key === 'waiting'
						? String(a.waiting_since || a.last_at || '').localeCompare(String(b.waiting_since || b.last_at || ''))
						: String(b.last_at || '').localeCompare(String(a.last_at || ''));
					return order || String(a.id).localeCompare(String(b.id));
				});
				const heading = element('h2', 'bsc-chat__group-title');
				const toggle = element('button', 'bsc-chat__group-toggle');
				toggle.type = 'button';
				toggle.dataset.group = key;
				const expanded = !this.collapsed.has(key) || Boolean(term || channel);
				toggle.setAttribute('aria-expanded', String(expanded));
				toggle.append(element('span', '', labels[key]), element('span', 'bsc-chat__group-count', String(items.length)), element('span', 'bsc-chat__chevron', expanded ? '⌃' : '⌄'));
				toggle.lastChild.setAttribute('aria-hidden', 'true');
				toggle.addEventListener('click', () => {
					if (this.collapsed.has(key)) this.collapsed.delete(key);
					else this.collapsed.add(key);
					this.draw();
				});
				heading.append(toggle);
				fragment.append(heading);
				if (expanded) for (const thread of items) fragment.append(this.row(thread));
			}
			if (!count) {
				fragment.append(element('p', 'bsc-chat__empty', term || channel ? 'No hay coincidencias.' : 'No hay conversaciones pendientes.'));
				if (term || channel) {
					const clear = element('button', 'bsc-chat__button bsc-chat__list-action', 'Limpiar filtros');
					clear.type = 'button';
					clear.addEventListener('click', () => {
						this.search.value = '';
						this.channel.value = '';
						this.draw();
						this.search.focus();
					});
					fragment.append(clear);
				}
			}
			if (this.more) {
				const more = element('button', 'bsc-chat__button bsc-chat__list-action', 'Cargar más conversaciones');
				more.type = 'button';
				more.addEventListener('click', this.more);
				fragment.append(more);
			}
			this.rows.replaceChildren(fragment);
			this.rows.scrollTop = scroll;
			if (focusId) Array.from(this.rows.querySelectorAll('[data-id]')).find(node => node.dataset.id === focusId)?.focus({ preventScroll: true });
			else if (focusGroup) Array.from(this.rows.querySelectorAll('[data-group]')).find(node => node.dataset.group === focusGroup)?.focus({ preventScroll: true });
		}
		row(thread) {
			const row = element('button', 'bsc-chat__row');
			row.type = 'button';
			row.dataset.id = thread.id;
			if (thread.id === this.selected) row.setAttribute('aria-current', 'true');
			let avatar = this.avatar?.(thread);
			if (!avatar) {
				avatar = element('span', 'bsc-chat__avatar', String(thread.display_name || '?').trim().split(/\s+/).slice(0, 2).map(part => Array.from(part)[0] || '').join('').toLocaleUpperCase('es'));
				const template = channels[thread.channel] && this.root.querySelector('[data-channel-icon="' + thread.channel + '"]');
				if (template) {
					const badge = element('span', 'bsc-chat__badge bsc-chat__badge--' + thread.channel);
					badge.append(template.content.cloneNode(true));
					avatar.append(badge);
				}
			}
			avatar.setAttribute('aria-hidden', 'true');
			const text = element('span', 'bsc-chat__row-text');
			const top = element('span', 'bsc-chat__row-top');
			top.append(element('strong', '', thread.display_name || 'Sin nombre'), element('span', 'bsc-chat__time', clock(thread.last_at)));
			const preview = element('span', 'bsc-chat__row-preview' + (thread.unread ? ' bsc-chat__unread' : ''), this.preview(thread) || channels[thread.channel] || 'Conversación');
			text.append(top, preview);
			row.append(avatar, text);
			const stateNames = { waiting: 'Por revisar', human: 'En atención', bot: 'Con el bot', resolved: 'Resuelta' };
			row.setAttribute('aria-label', [thread.display_name, channels[thread.channel], stateNames[thread.state], clock(thread.last_at), thread.unread ? 'Sin leer' : ''].filter(Boolean).join(', '));
			row.addEventListener('click', () => this.openThread(thread.id));
			return row;
		}
		destroy() {
			this.search.removeEventListener('input', this.filter);
			this.channel.removeEventListener('change', this.filter);
			this.revoke();
		}
	}
	ns.InboxList = InboxList;
})(globalThis);
