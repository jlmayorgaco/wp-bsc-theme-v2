(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	const after = {
		text: 'Puedes responder con texto libre.',
		template: 'Después del cierre solo se podrá enviar una plantilla aprobada.',
		none: 'Después del cierre no se podrá enviar nada hasta que la clienta escriba.'
	};
	function span(seconds) {
		const total = Math.max(0, Math.floor(Number(seconds) || 0));
		const h = Math.floor(total / 3600);
		const m = Math.floor((total % 3600) / 60);
		if (h > 0) return h + ' h ' + String(m).padStart(2, '0') + ' min';
		return m > 0 ? m + ' min' : 'menos de 1 min';
	}
	// Recibe el estado calculado por el servidor y devuelve solo texto.
	function describe(status) {
		const s = status && typeof status === 'object' ? status : {};
		if (s.state === 'none') return { level: 'none', label: 'Sin ventana', detail: 'Este canal no tiene ventana de 24 horas.' };
		if (s.state === 'open') return { level: 'open', label: 'Ventana abierta · cierra en ' + span(s.seconds_left), detail: after.text + ' ' + (s.channel === 'instagram' ? after.none : after.template) };
		if (s.state === 'closing') return { level: 'closing', label: 'Ventana por cerrar · quedan ' + span(s.seconds_left), detail: after.text + ' ' + (s.channel === 'instagram' ? after.none : after.template) };
		if (s.state === 'closed') {
			return { level: 'closed', label: 'Ventana cerrada', detail: s.can_send === 'template' ? 'Solo puedes enviar una plantilla aprobada.' : 'Espera a que la clienta escriba para poder responder.' };
		}
		return { level: 'unknown', label: 'Ventana sin datos', detail: 'No se pudo calcular el estado de la ventana.' };
	}
	function render(container, status) {
		const view = describe(status);
		container.setAttribute('role', 'status');
		container.dataset.state = view.level;
		const label = document.createElement('strong');
		label.textContent = view.label;
		const detail = document.createElement('span');
		detail.textContent = view.detail;
		container.replaceChildren(label, document.createTextNode(' '), detail);
		return view;
	}
	ns.WindowClock = { describe, render };
})(globalThis);
