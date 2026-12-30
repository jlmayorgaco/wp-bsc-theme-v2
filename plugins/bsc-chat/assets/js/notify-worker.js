'use strict';
// Service worker de avisos. Solo muestra canal y motivo; nunca texto de clientas.
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
const REASONS = { waiting: 'Una clienta espera respuesta.', transfer: 'Te traspasaron una conversación.' };
// La bandeja se abre en la dirección con que se registró el worker (?inbox=...), solo del mismo origen.
function inboxUrl() {
	try {
		const target = new URL(new URL(self.location.href).searchParams.get('inbox') || '/', self.location.origin);
		return target.origin === self.location.origin ? target.href : self.location.origin + '/';
	} catch (error) {
		return self.location.origin + '/';
	}
}
self.addEventListener('push', event => {
	let data = {};
	try {
		data = event.data ? event.data.json() : {};
	} catch (error) {
		data = {};
	}
	// Se reconstruye el texto desde listas cerradas: lo que llegue fuera de ellas se ignora.
	const channel = Object.prototype.hasOwnProperty.call(CHANNELS, data.channel) ? CHANNELS[data.channel] : 'Chat';
	const reason = Object.prototype.hasOwnProperty.call(REASONS, data.reason) ? REASONS[data.reason] : 'Hay una conversación por atender.';
	const tag = typeof data.tag === 'string' && /^[a-f0-9]{32}$/.test(data.tag) ? data.tag : 'bsc-chat';
	event.waitUntil(self.registration.showNotification('Chat en espera', { body: channel + ': ' + reason, tag, renotify: false }));
});
self.addEventListener('notificationclick', event => {
	event.notification.close();
	const url = inboxUrl();
	event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(windows => {
		const open = windows.find(client => client.url === url);
		return open ? open.focus() : self.clients.openWindow(url);
	}));
});
