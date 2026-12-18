(function (root) {
	'use strict';
	const ns = root.BscChat = root.BscChat || {};
	class Store {
		constructor() {
			this.team = null;
			this.epoch = 0;
			this.threads = new Map();
			this.drafts = new Map();
			this.history = new Map();
			this.listeners = new Set();
			this.cursor = null;
			this.next = null;
			this.selected = null;
			this.status = 'idle';
		}
		subscribe(listener) { this.listeners.add(listener); return () => this.listeners.delete(listener); }
		emit() { this.listeners.forEach(listener => listener(this)); }
		reset(team = null, status = 'idle') {
			this.epoch++;
			this.threads.clear();
			if (status !== 'conflict' || team !== this.team) this.drafts.clear();
			this.team = team;
			this.history.clear();
			this.cursor = this.next = this.selected = null;
			this.status = status;
			this.emit();
		}
		remove(id) {
			this.threads.delete(id);
			this.history.delete(id);
			if (id === this.selected) this.selected = null;
			for (const key of this.drafts.keys()) {
				if (JSON.parse(key)[0] === id) this.drafts.delete(key);
			}
		}
		merge(items) {
			for (const thread of items) {
				const previous = this.threads.get(thread.id);
				if (!previous || thread.version >= previous.version) this.threads.set(thread.id, thread);
			}
		}
		draft(id, mode, value) {
			const key = JSON.stringify([id, mode]);
			if (value === undefined) return this.drafts.get(key) || '';
			if (value) this.drafts.set(key, value);
			else this.drafts.delete(key);
		}
		acceptHistory(id, page, prepend = false) {
			const previous = this.history.get(id);
			const items = prepend && previous ? [...page.items, ...previous.items] : page.items;
			const seen = new Set();
			this.history.set(id, { items: items.filter(item => {
				if (item.id === undefined) return true;
				if (seen.has(item.id)) return false;
				seen.add(item.id);
				return true;
			}), next: page.next_cursor || null });
		}
	}
	ns.Store = Store;
})(globalThis);
