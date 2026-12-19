(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	function uuid() {
		if (root.crypto.randomUUID) return root.crypto.randomUUID();
		const bytes = root.crypto.getRandomValues(new Uint8Array(16));
		bytes[6] = (bytes[6] & 15) | 64;
		bytes[8] = (bytes[8] & 63) | 128;
		const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
		return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
	}
	class Client {
		constructor(base, nonce) {
			this.base = new URL(base, root.location.href);
			if (this.base.origin !== root.location.origin || !['http:', 'https:'].includes(this.base.protocol)) throw new Error('Origen no permitido.');
			this.nonce = nonce;
			this.session = 0;
		}
		invalidate() { this.session++; }
		async request(path, { query = {}, signal, method = 'GET', body, key } = {}) {
			if (!/^[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*$/.test(path)) throw new Error('Ruta no permitida.');
			const url = new URL(this.base);
			if (url.searchParams.has('rest_route')) {
				url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + path);
			} else {
				url.pathname = url.pathname.replace(/\/$/, '') + '/' + path;
			}
			Object.entries(query).forEach(([name, value]) => {
				if (value !== undefined && value !== null && value !== '') url.searchParams.set(name, value);
			});
			const headers = { 'X-WP-Nonce': this.nonce };
			if (body !== undefined) headers['Content-Type'] = 'application/json';
			if (key) headers['Idempotency-Key'] = key;
			const response = await root.fetch(url, { method, signal, headers, credentials: 'same-origin', redirect: 'error', cache: 'no-store', body: body === undefined ? undefined : JSON.stringify(body) });
			if (!response.ok) {
				const retry = response.headers.get('Retry-After');
				const seconds = retry === null ? 0 : Number(retry);
				const retryAt = retry === null ? 0 : Number.isFinite(seconds) ? Date.now() + Math.max(0, seconds) * 1000 : Date.parse(retry) || 0;
				throw Object.assign(new Error('No se pudo completar la solicitud.'), { status: response.status, retryAt });
			}
			return response.json();
		}
		list(cursor, signal) { return this.request('threads', { query: { cursor, limit: 50 }, signal }); }
		changes(cursor, signal) { return this.request('changes', { query: { cursor, limit: 50 }, signal }); }
		get(id, signal) { return this.request('threads/' + encodeURIComponent(id), { signal }); }
		messages(id, before, signal) { return this.request('threads/' + encodeURIComponent(id) + '/messages', { query: { before, limit: 50 }, signal }); }
		// `key` permite reconstruir en un cliente nuevo un comando ya intentado, con la misma clave de idempotencia.
		command(id, action, body, key = uuid()) {
			if (!/^[a-z][a-z0-9_-]*$/.test(action)) throw new Error('Acción no permitida.');
			const session = this.session;
			const payload = JSON.stringify(body);
			return { key, send: async (signal) => {
				if (session !== this.session) throw new DOMException('Equipo cambiado.', 'AbortError');
				return this.request('threads/' + encodeURIComponent(id) + '/' + action, { method: 'POST', body: JSON.parse(payload), key, signal });
			} };
		}
	}
	ns.Client = Client;
})(globalThis);
