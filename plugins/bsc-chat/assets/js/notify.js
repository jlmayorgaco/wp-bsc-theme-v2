(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	// La clave pública llega del servidor al activar; este archivo no guarda ninguna clave.
	function decodeKey(text) {
		const padded = (text + '='.repeat((4 - (text.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
		const raw = root.atob(padded);
		return Uint8Array.from(raw, ch => ch.charCodeAt(0));
	}
	function supported() {
		return !!(root.navigator && 'serviceWorker' in root.navigator && 'PushManager' in root && 'Notification' in root);
	}
	// Devuelve solo un código de estado: unsupported, denied, off o on.
	async function status(workerUrl) {
		if (!supported()) return 'unsupported';
		if (root.Notification.permission === 'denied') return 'denied';
		const registration = await root.navigator.serviceWorker.getRegistration(workerUrl);
		const subscription = registration ? await registration.pushManager.getSubscription() : null;
		return subscription && root.Notification.permission === 'granted' ? 'on' : 'off';
	}
	// Activa los avisos en este navegador. `save` recibe la suscripción y la guarda en el servidor.
	async function enable({ workerUrl, publicKey, save }) {
		if (!supported()) return 'unsupported';
		if (typeof save !== 'function' || typeof publicKey !== 'string' || !/^[A-Za-z0-9_-]{20,200}$/.test(publicKey)) {
			throw new Error('Configuración de avisos incompleta.');
		}
		const worker = new URL(workerUrl, root.location.href);
		if (worker.origin !== root.location.origin) throw new Error('Origen no permitido.');
		if (await root.Notification.requestPermission() !== 'granted') return 'denied';
		const registration = await root.navigator.serviceWorker.register(worker.href);
		await root.navigator.serviceWorker.ready;
		const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: decodeKey(publicKey) });
		try {
			await save(subscription.toJSON());
		} catch (error) {
			// Sin copia en el servidor la suscripción no sirve: se retira para no dejarla huérfana.
			await subscription.unsubscribe();
			throw error;
		}
		return 'on';
	}
	// Desactiva los avisos en este navegador. `remove` recibe el endpoint para borrarlo del servidor.
	async function disable({ workerUrl, remove }) {
		if (!supported()) return 'unsupported';
		const registration = await root.navigator.serviceWorker.getRegistration(workerUrl);
		const subscription = registration ? await registration.pushManager.getSubscription() : null;
		if (subscription) {
			if (typeof remove === 'function') await remove(subscription.endpoint);
			await subscription.unsubscribe();
		}
		return 'off';
	}
	ns.Notify = { supported, status, enable, disable };
})(globalThis);
