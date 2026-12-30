(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	const element = (tag, cls, text) => {
		const node = document.createElement(tag);
		if (cls) node.className = cls;
		if (text !== undefined) node.textContent = text;
		return node;
	};
	const LINES = [['requested', 'Pidió'], ['offered', 'Se le ofreció'], ['waiting', 'Espera porque']];
	const text = (value) => (typeof value === 'string' ? value : '');

	/**
	 * Resumen de tres líneas y sugerencia del asistente. No usa la red:
	 * recibe el resumen ya armado y entrega el texto elegido por onUse(texto).
	 * Usar la sugerencia no envía: la zona de respuesta decide dónde insertarla.
	 */
	class ThreadSummary {
		constructor({ root: container, can, onUse, announce }) {
			this.root = container;
			this.can = can || (() => true);
			this.onUse = onUse;
			this.announceOut = announce;
			this.status = element('p', 'bsc-chat__sum-status');
			this.status.setAttribute('role', 'status');
			this.used = false;
		}
		announce(message) {
			this.status.textContent = message;
			this.announceOut?.(message);
		}
		show(...nodes) {
			this.root.replaceChildren(...nodes, this.status);
		}
		loading() {
			this.root.setAttribute('aria-busy', 'true');
			this.show(element('p', 'bsc-chat__empty', 'Preparando resumen…'));
		}
		empty() {
			this.root.removeAttribute('aria-busy');
			this.show(element('p', 'bsc-chat__empty', 'Toma un chat para ver su resumen.'));
		}
		error(retry) {
			this.root.removeAttribute('aria-busy');
			const button = element('button', 'bsc-chat__button bsc-chat__button--secondary', 'Reintentar');
			button.type = 'button';
			button.addEventListener('click', () => retry?.());
			this.show(element('p', 'bsc-chat__empty', 'No se pudo preparar el resumen.'), button);
		}
		revoke() {
			this.root.removeAttribute('aria-busy');
			this.show(element('p', 'bsc-chat__empty', 'Tu permiso para ver este resumen ya no está disponible.'));
			this.announce('Permiso retirado.');
		}
		render(summary) {
			this.root.removeAttribute('aria-busy');
			if (!summary || typeof summary !== 'object') return this.empty();
			const list = element('dl', 'bsc-chat__sum-lines');
			for (const [key, label] of LINES) {
				const row = element('div', 'bsc-chat__sum-line');
				row.append(element('dt', '', label), element('dd', '', text(summary[key])));
				list.append(row);
			}
			const nodes = [list];
			const suggestion = text(summary.suggestion).trim();
			if (suggestion) nodes.push(this.drawSuggestion(suggestion));
			this.show(...nodes);
		}
		drawSuggestion(suggestion) {
			const box = element('section', 'bsc-chat__sum-suggestion');
			const heading = element('h3', '', 'Sugerencia del asistente');
			heading.id = 'bsc-chat-sum-title';
			box.setAttribute('aria-labelledby', heading.id);
			box.append(heading, element('blockquote', '', suggestion));
			if (!this.can('reply')) {
				box.append(element('p', 'bsc-chat__channel', 'Toma el chat para poder usar la sugerencia.'));
				return box;
			}
			const use = element('button', 'bsc-chat__button', 'Usar sugerencia');
			use.type = 'button';
			use.addEventListener('click', () => {
				this.onUse?.(suggestion);
				this.announce('Sugerencia insertada en el borrador. Revísala antes de enviar.');
			});
			box.append(use);
			return box;
		}
		destroy() { this.root.replaceChildren(); }
	}
	ns.ThreadSummary = ThreadSummary;
})(globalThis);
