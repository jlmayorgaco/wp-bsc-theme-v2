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
	// Registro propio: con alcance declarado solo vale el registro de ese alcance exacto.
	async function find(workerUrl, scope) {
		const registration = await root.navigator.serviceWorker.getRegistration(scope || workerUrl);
		if (!registration) return null;
		return !scope || registration.scope === new URL(scope, root.location.href).href ? registration : null;
	}
	// Espera a que el worker de este registro esté activo. `serviceWorker.ready` no sirve: solo resuelve si el worker
	// controla la página que pregunta, y quedaría pendiente para siempre.
	function activated(registration) {
		if (registration.active) return Promise.resolve();
		const worker = registration.installing || registration.waiting;
		if (!worker) return Promise.reject(new Error('El worker de avisos no arrancó.'));
		return new Promise((resolve, reject) => {
			const check = () => {
				if (worker.state === 'activated') resolve();
				else if (worker.state === 'redundant') reject(new Error('El worker de avisos no arrancó.'));
			};
			worker.addEventListener('statechange', check);
			check();
		});
	}
	// Registra el worker, sin pedir permiso de avisos: sirve para instalar la aplicación y guardar sus estáticos.
	async function register({ workerUrl, scope }) {
		if (!root.navigator || !('serviceWorker' in root.navigator)) return null;
		const worker = new URL(workerUrl, root.location.href);
		if (worker.origin !== root.location.origin) throw new Error('Origen no permitido.');
		return root.navigator.serviceWorker.register(worker.href, scope ? { scope } : undefined);
	}
	// Extremo dado de alta desde este navegador. Al retirar el permiso el navegador deja de entregarlo y sin esta copia
	// no se podría borrar del servidor. No sirve para enviar sin la clave privada del servidor.
	const KEPT = 'bsc-chat-push-endpoint';
	function keep(endpoint) {
		try {
			if (endpoint) root.localStorage.setItem(KEPT, endpoint);
			else root.localStorage.removeItem(KEPT);
		} catch (error) {
			// Sin almacenamiento queda la caducidad que informe el servicio de push.
		}
	}
	function kept() {
		try {
			return root.localStorage.getItem(KEPT) || '';
		} catch (error) {
			return '';
		}
	}
	// Borra del servidor el extremo que este navegador ya no tiene. Si `remove` falla, la copia queda para reintentar.
	async function prune({ workerUrl, scope, remove }) {
		const endpoint = kept();
		if (!endpoint || !supported()) return false;
		if (root.Notification.permission === 'granted') {
			const registration = await find(workerUrl, scope);
			const subscription = registration ? await registration.pushManager.getSubscription() : null;
			if (subscription && subscription.endpoint === endpoint) return false;
		}
		await remove(endpoint);
		keep('');
		return true;
	}
	// Devuelve solo un código de estado: unsupported, denied, off o on.
	async function status(workerUrl, scope) {
		if (!supported()) return 'unsupported';
		if (root.Notification.permission === 'denied') return 'denied';
		const registration = await find(workerUrl, scope);
		const subscription = registration ? await registration.pushManager.getSubscription() : null;
		return subscription && root.Notification.permission === 'granted' ? 'on' : 'off';
	}
	// Activa los avisos en este navegador. `save` recibe la suscripción y la guarda en el servidor.
	async function enable({ workerUrl, scope, publicKey, save }) {
		if (!supported()) return 'unsupported';
		if (typeof save !== 'function' || typeof publicKey !== 'string' || !/^[A-Za-z0-9_-]{20,200}$/.test(publicKey)) {
			throw new Error('Configuración de avisos incompleta.');
		}
		if (new URL(workerUrl, root.location.href).origin !== root.location.origin) throw new Error('Origen no permitido.');
		if (await root.Notification.requestPermission() !== 'granted') return 'denied';
		const registration = await register({ workerUrl, scope });
		await activated(registration);
		const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: decodeKey(publicKey) });
		try {
			await save(subscription.toJSON());
		} catch (error) {
			// Sin copia en el servidor la suscripción no sirve: se retira para no dejarla huérfana.
			await subscription.unsubscribe();
			throw error;
		}
		keep(subscription.endpoint);
		return 'on';
	}
	// Desactiva los avisos en este navegador. `remove` recibe el endpoint para borrarlo del servidor.
	async function disable({ workerUrl, scope, remove }) {
		if (!supported()) return 'unsupported';
		const registration = await find(workerUrl, scope);
		const subscription = registration ? await registration.pushManager.getSubscription() : null;
		if (subscription) {
			if (typeof remove === 'function') await remove(subscription.endpoint);
			await subscription.unsubscribe();
			keep('');
		}
		return 'off';
	}
	ns.Notify = { supported, register, status, enable, disable, prune };
})(globalThis);
