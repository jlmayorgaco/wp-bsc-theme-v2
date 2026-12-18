(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	class Sync {
		constructor(client, store) {
			this.client = client;
			this.store = store;
			this.active = null;
			this.controller = null;
			this.timer = null;
			this.running = false;
			this.delay = 10000;
			this.notBefore = 0;
			this.visibility = () => {
				if (root.document.hidden) {
					this.clearTimer();
					this.controller?.abort();
				} else if (this.running) {
					this.delay = 10000;
					this.schedule(0);
				}
			};
		}
		clearTimer() { if (this.timer !== null) root.clearTimeout(this.timer); this.timer = null; }
		start() {
			if (this.running) return;
			this.running = true;
			root.document.addEventListener('visibilitychange', this.visibility);
			this.schedule(0);
		}
		stop() {
			this.running = false;
			this.clearTimer();
			this.controller?.abort();
			root.document.removeEventListener('visibilitychange', this.visibility);
		}
		switchTeam(team) {
			this.controller?.abort();
			this.client.invalidate?.();
			this.store.reset(team);
			this.delay = 10000;
			this.notBefore = 0;
			if (this.running) this.schedule(0);
		}
		schedule(delay) {
			this.clearTimer();
			if (!this.running || root.document.hidden || this.store.status === 'denied') return;
			this.timer = root.setTimeout(() => {
				this.timer = null;
				this.poll();
			}, Math.max(delay, this.notBefore - Date.now(), 0));
		}
		async poll() {
			if (this.store.status === 'denied' || this.active || root.document.hidden || Date.now() < this.notBefore) return this.active;
			const epoch = this.store.epoch;
			const controller = this.controller = new AbortController();
			const valid = () => epoch === this.store.epoch && !controller.signal.aborted;
			this.active = (async () => {
				try {
					if (!this.store.cursor) {
						const baseline = await this.client.changes(null, controller.signal);
						if (!valid()) return;
						const cursor = baseline.next_cursor || baseline.items.at(-1)?.cursor || null;
						this.store.status = 'loading';
						this.store.emit();
						const page = await this.client.list(null, controller.signal);
						if (!valid()) return;
						this.store.merge(page.items);
						this.store.cursor = cursor;
						this.store.next = page.next_cursor || null;
						this.store.status = 'ready';
						this.store.emit();
						this.delay = 10000;
						return;
					}
					const page = await this.client.changes(this.store.cursor, controller.signal);
					if (!valid()) return;
					for (const change of page.items) {
						if (!valid()) return;
						if (change.entity === 'remove') this.store.remove(change.thread_id);
						else {
							const thread = await this.client.get(change.thread_id, controller.signal);
							if (!valid()) return;
							this.store.merge([thread]);
						}
					}
					this.store.cursor = page.next_cursor || page.items.at(-1)?.cursor || this.store.cursor;
					this.store.status = 'ready';
					this.store.emit();
					this.delay = page.items.length ? 10000 : Math.min(60000, this.delay + 2000);
				} catch (error) {
					if (!valid() || error.name === 'AbortError') return;
					if (error.status === 401 || error.status === 403) this.deny();
					else if (error.status === 409) this.store.reset(this.store.team, 'conflict');
					else {
						if (error.status === 429) this.notBefore = Math.max(Date.now() + 1000, error.retryAt || 0);
						this.store.status = 'error';
						this.store.emit();
						this.delay = Math.min(60000, this.delay * 2);
					}
				}
			})();
			try { await this.active; }
			finally {
				this.active = null;
				if (this.controller === controller) this.controller = null;
				const restart = epoch !== this.store.epoch && this.store.status !== 'conflict';
				this.schedule(restart || controller.signal.aborted ? 0 : this.delay);
			}
		}
		deny() {
			this.client.invalidate?.();
			this.store.reset(null, 'denied');
		}
		async send(command) {
			if (this.store.status === 'denied') throw Object.assign(new Error('Sin permiso.'), { status: 403 });
			if (Date.now() < this.notBefore) throw Object.assign(new Error('Espera antes de reintentar.'), { status: 429, retryAt: this.notBefore });
			const epoch = this.store.epoch;
			try {
				const result = await command.send();
				if (epoch !== this.store.epoch) throw Object.assign(new Error('Equipo cambiado.'), { name: 'AbortError' });
				return result;
			} catch (error) {
				if (epoch !== this.store.epoch) throw error;
				if (error.status === 401 || error.status === 403) {
					this.controller?.abort();
					this.deny();
				} else if (error.status === 409) {
					// Mantener el borrador hasta revisar la versión actual.
					this.store.status = 'conflict';
					this.store.emit();
				} else if (error.status === 429) {
					this.notBefore = Math.max(Date.now() + 1000, error.retryAt || 0);
					this.schedule(this.delay);
				}
				throw error;
			}
		}
		async more() {
			if (this.active || root.document.hidden || Date.now() < this.notBefore || !this.store.next) return;
			const epoch = this.store.epoch;
			const controller = this.controller = new AbortController();
			this.active = (async () => {
				try {
					const page = await this.client.list(this.store.next, controller.signal);
					if (epoch !== this.store.epoch || controller.signal.aborted) return;
					this.store.merge(page.items);
					this.store.next = page.next_cursor || null;
					this.store.emit();
				} catch (error) {
					if (epoch !== this.store.epoch || controller.signal.aborted) return;
					if (error.status === 401 || error.status === 403) this.deny();
					else if (error.status === 409) this.store.reset(this.store.team, 'conflict');
					else {
						if (error.status === 429) this.notBefore = Math.max(Date.now() + 1000, error.retryAt || 0);
						this.store.status = 'error';
						this.store.emit();
					}
				}
			})();
			try { await this.active; }
			finally {
				this.active = null;
				if (this.controller === controller) this.controller = null;
				this.schedule(this.delay);
			}
		}
	}
	ns.Sync = Sync;
})(globalThis);
