'use strict';
// Service worker de la aplicación: avisos sin texto de clientas y caché solo de recursos estáticos versionados del módulo.
// Nunca guarda HTML del administrador, respuestas REST, mensajes ni credenciales.
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
const REASONS = { waiting: 'Una clienta espera respuesta.', transfer: 'Te traspasaron una conversación.', late_delivery: 'Un envío superó su plazo estimado.' };
const PREFIX = 'bsc-chat-static-';
const CACHE = PREFIX + 'v1';
const STATIC = /\.(?:css|js|svg|png|woff2)$/;
const DESTINATIONS = ['script', 'style', 'image', 'font'];
const OFFLINE = '<!doctype html><html lang="es-CO"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
	+ '<title>Chat BSC sin conexión</title><body><main><h1>Sin conexión</h1><p role="alert">No se puede leer ni enviar mensajes hasta recuperar la red.</p>'
	+ '<p><a href="">Reintentar</a></p></main></body></html>';
// La configuración la antepone el servidor (Admin\Manifest). Servido como archivo suelto, no guarda nada.
const CONFIG = self.BSC_CHAT_WORKER && typeof self.BSC_CHAT_WORKER === 'object' ? self.BSC_CHAT_WORKER : {};

// La bandeja a la que lleva un aviso, solo del mismo origen.
function inboxUrl() {
	try {
		const wanted = CONFIG.inbox || new URL(self.location.href).searchParams.get('inbox') || '/';
		const target = new URL(wanted, self.location.origin);
		return target.origin === self.location.origin ? target.href : self.location.origin + '/';
	} catch (error) {
		return self.location.origin + '/';
	}
}

function withoutHash(url) {
	return String(url).split('#')[0];
}

// Lista de admitidos: GET, mismo origen, carpeta de recursos del módulo, extensión estática y versión en la dirección.
function isStatic(request) {
	if (request.method !== 'GET' || !CONFIG.assets || !DESTINATIONS.includes(request.destination)) return false;
	const url = new URL(request.url);
	const base = new URL(CONFIG.assets, self.location.origin);
	return url.origin === self.location.origin && base.origin === url.origin && url.pathname.startsWith(base.pathname)
		&& STATIC.test(url.pathname) && url.searchParams.has('ver');
}

function isCacheable(response) {
	return response.ok && response.type === 'basic'
		&& !/no-store|private/i.test(response.headers.get('Cache-Control') || '')
		&& !/text\/html|application\/json/i.test(response.headers.get('Content-Type') || '');
}

async function fromCache(request) {
	let cache = null;
	try {
		cache = await caches.open(CACHE);
		const hit = await cache.match(request);
		if (hit) return hit;
	} catch (error) {
		cache = null;
	}
	const response = await fetch(request);
	if (cache && isCacheable(response)) {
		try {
			// Una sola versión por archivo.
			const path = new URL(request.url).pathname;
			for (const key of await cache.keys()) {
				if (new URL(key.url).pathname === path) await cache.delete(key);
			}
			await cache.put(request, response.clone());
		} catch (error) {
			// Sin espacio no hay copia; la respuesta se entrega igual.
		}
	}
	return response;
}

// Sin motivo cierra todos; con motivo, solo esos (la cola vacía no borra un aviso de traspaso o de envío retrasado).
function closeNotices(reason) {
	return self.registration.getNotifications().then(shown => shown.forEach(notice => {
		if (!reason || (notice.data && notice.data.reason === reason)) notice.close();
	}));
}

async function deleteCaches(keep) {
	const names = await caches.keys();
	await Promise.all(names.filter(name => name.startsWith(PREFIX) && name !== keep).map(name => caches.delete(name)));
}

// Cierre de sesión: nada del módulo queda en este navegador.
async function forget() {
	await deleteCaches('');
	const subscription = self.registration.pushManager ? await self.registration.pushManager.getSubscription() : null;
	if (subscription) await subscription.unsubscribe();
	await closeNotices();
}

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => {
	event.waitUntil(deleteCaches(CACHE).then(() => self.clients.claim()));
});
self.addEventListener('fetch', event => {
	const request = event.request;
	// La página se pide siempre a la red; sin ella se muestra un aviso, nunca una copia guardada.
	if (request.mode === 'navigate') {
		event.respondWith(fetch(request).catch(() => new Response(OFFLINE, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } })));
		return;
	}
	if (isStatic(request)) event.respondWith(fromCache(request));
});
self.addEventListener('message', event => {
	const type = event.data && event.data.type;
	if (type === 'bsc-chat:clear') event.waitUntil(closeNotices('waiting'));
	if (type === 'bsc-chat:logout') event.waitUntil(forget());
});
self.addEventListener('push', event => {
	let data = {};
	try {
		data = event.data ? event.data.json() : {};
	} catch (error) {
		data = {};
	}
	if (!data || typeof data !== 'object') data = {};
	// Se reconstruye el texto desde listas cerradas: lo que llegue fuera de ellas se ignora.
	const channel = Object.prototype.hasOwnProperty.call(CHANNELS, data.channel) ? CHANNELS[data.channel] : 'Chat';
	const known = Object.prototype.hasOwnProperty.call(REASONS, data.reason) ? data.reason : '';
	const reason = known ? REASONS[known] : 'Hay una conversación por atender.';
	const title = known === 'late_delivery' ? 'Envío retrasado' : 'Chat en espera';
	const tag = typeof data.tag === 'string' && /^[a-f0-9]{32}$/.test(data.tag) ? data.tag : 'bsc-chat';
	event.waitUntil(self.registration.showNotification(title, { body: channel + ': ' + reason, tag, renotify: false, data: { reason: known } }));
});
self.addEventListener('notificationclick', event => {
	event.notification.close();
	const url = inboxUrl();
	event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(windows => {
		// Una ventana de la aplicación en cualquier sección sirve: se enfoca en lugar de abrir otra.
		const open = windows.find(client => withoutHash(client.url) === withoutHash(url));
		return open ? open.focus() : self.clients.openWindow(url);
	}));
});
