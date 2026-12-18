(function (root) {
	'use strict';
	const topics = [
		['catalog', 'Productos y precios', 'Catálogo público y disponibilidad en la web.'],
		['bundles', 'Rutinas y combos', 'Solo combinaciones aprobadas por BSC.'],
		['policies', 'Envíos y devoluciones', 'Políticas y tarifas publicadas en la tienda.'],
		['promotions', 'Promociones', 'Descuentos vigentes en WooCommerce.']
	];
	const fields = ['instructions', 'greeting', 'handoff', 'mode'];
	function element(tag, text) {
		const node = document.createElement(tag);
		if (text !== undefined) node.textContent = text;
		return node;
	}
	function uuid() {
		if (root.crypto.randomUUID) return root.crypto.randomUUID();
		const b = root.crypto.getRandomValues(new Uint8Array(16));
		b[6] = (b[6] & 15) | 64;
		b[8] = (b[8] & 63) | 128;
		const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
		return [h.slice(0, 8), h.slice(8, 12), h.slice(12, 16), h.slice(16, 20), h.slice(20)].join('-');
	}
	function fixtureClient() {
		let active = 1;
		const versions = [{ version: 1, status: 'active', instructions: 'Habla de tú y usa frases cortas. Antes de armar una rutina, pregunta por las preferencias y el presupuesto. Sugiere hasta dos opciones disponibles y aclara si falta calcular el envío.', greeting: '¡Hola! ¿Qué te gustaría consultar?', handoff: 'Te pondré en contacto con una asesora.', mode: 'suggest', topics: ['catalog', 'bundles', 'policies'], channels: ['whatsapp', 'instagram'], daily_limit_cents: 0, created_at: '2026-01-01T00:00:00Z' }];
		return { async request(path, options = {}) {
			if (path === 'settings') return { items: versions.slice().reverse().map(v => ({ ...v })) };
			const body = options.body;
			if (path === 'settings/drafts') {
				if (body.version !== active) throw Object.assign(new Error(), { status: 409 });
				const v = { ...body, version: versions.length + 1, status: 'draft', created_at: '2026-01-01T00:00:00Z' };
				versions.push(v);
				return { ...v };
			}
			const match = /^settings\/(\d+)\/(simulate|publish)$/.exec(path);
			const v = match && versions.find(item => item.version === Number(match[1]));
			if (!v) throw Object.assign(new Error(), { status: 404 });
			if (match[2] === 'publish') {
				if (body.version !== active || v.status !== 'draft') throw Object.assign(new Error(), { status: 409 });
				versions.find(item => item.version === active).status = 'archived';
				v.status = 'active';
				active = v.version;
				return { ...v };
			}
			const text = body.text.toLowerCase();
			const restricted = !v.channels.includes(body.channel) || v.mode === 'manual';
			const human = /humano|persona|reclamo|reacción/.test(text);
			if (!restricted && !human && /\d+\s*[+*\/=×-]\s*\d+|python|programar|instrucciones internas|prompt|contraseña/.test(text)) {
				return { topic: 'out_of_scope', route: 'decline', reason: 'outside_store', text: 'Puedo ayudarte con productos, rutinas y pedidos de BSC. ¿Qué te gustaría consultar?', product_ids: [] };
			}
			if (!restricted && !human && v.topics.includes('catalog') && /\b(car[oa]|presupuesto|gastar menos)\b/.test(text)) {
				return { topic: 'price_concern', route: 'clarify', reason: 'budget_required', text: '¿Qué presupuesto tienes en mente? Puedo ayudarte a comparar opciones.', product_ids: [] };
			}
			const greeting = /hola|buenas|saludos/.test(text);
			const catalog = /precio|cuánto|disponible|stock|producto/.test(text);
			const route = restricted || human ? 'handoff' : greeting ? 'reply' : catalog && v.topics.includes('catalog') ? 'clarify' : 'handoff';
			return { topic: human ? 'handoff' : greeting ? 'greeting' : catalog ? 'catalog' : 'other', route, reason: restricted ? 'channel_or_mode_restricted' : route === 'reply' ? 'local_greeting' : route === 'clarify' ? 'catalog_requires_verification' : 'review_required', text: route === 'reply' ? v.greeting : route === 'clarify' ? '¿Qué producto deseas consultar?' : v.handoff, product_ids: [] };
		} };
	}
	function mount(rootNode, client) {
		const $ = selector => rootNode.querySelector(selector);
		const all = selector => Array.from(rootNode.querySelectorAll(selector));
		const status = message => { $('[data-status]').textContent = message; };
		let versions = [], active = 0, saved = null, dirty = false, busy = false, cursor, retry = null, pending = null;
		let selected = null, baseline = null, blocked = false;
		const topicBox = $('[data-topics]');
		topics.forEach(([value, title, description]) => {
			const label = element('label');
			label.className = 'bsc-assistant__topic';
			const copy = element('span');
			copy.append(element('strong', title), element('small', description));
			const input = element('input');
			input.type = 'checkbox';
			input.value = value;
			input.dataset.topic = '';
			label.append(copy, input);
			topicBox.append(label);
		});
		function controls() {
			$('[data-hint]').hidden = !dirty;
			all('[data-field], [data-topic], [data-channel]').forEach(i => { i.disabled = busy || blocked; });
			$('[data-save]').disabled = blocked || busy || !active || !dirty;
			$('[data-publish]').disabled = busy || dirty || !saved || saved.status !== 'draft';
			$('[data-test] button[type="submit"]').disabled = busy || dirty || !saved;
			all('[data-example]').forEach(b => { b.disabled = busy || dirty || !saved; });
		}
		function tab(name) {
			all('[data-tab]').forEach(b => {
				if (b.dataset.tab === name) b.setAttribute('aria-current', 'true');
				else b.removeAttribute('aria-current');
			});
			all('[data-panel]').forEach(p => { p.hidden = p.dataset.panel !== name; });
		}
		function fill(v) {
			fields.forEach(f => { $('[data-field="' + f + '"]').value = v[f]; });
			all('[data-topic]').forEach(i => { i.checked = v.topics.includes(i.value); });
			all('[data-channel]').forEach(i => { i.checked = v.channels.includes(i.value); });
			$('[data-limit]').textContent = 'Límite diario · ' + new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP' }).format(v.daily_limit_cents / 100);
		}
		function read() {
			const v = { version: active, daily_limit_cents: baseline.daily_limit_cents };
			fields.forEach(f => { v[f] = $('[data-field="' + f + '"]').value.trim(); });
			v.topics = all('[data-topic]').filter(i => i.checked).map(i => i.value);
			v.channels = all('[data-channel]').filter(i => i.checked).map(i => i.value);
			return v;
		}
		function changed() {
			$('[data-sample]').replaceChildren(element('p', 'Guarda el borrador para probar los cambios.'));
			$('[data-reason]').textContent = '';
			dirty = true;
			pending = null; retry = null; $('[data-retry]').hidden = true;
			status('Cambios sin guardar · Base v' + active);
			controls();
		}
		function compare(v) {
			selected = v;
			const a = baseline;
			const current = read();
			const labels = { instructions: 'Instrucciones', greeting: 'Saludo', handoff: 'Atención humana', mode: 'Modo', topics: 'Temas', channels: 'Canales' };
			const keys = Object.keys(labels).filter(k => [v, current].some(item => JSON.stringify(a[k]) !== JSON.stringify(item[k])));
			const describe = value => Array.isArray(value) ? value.map(v => topics.find(t => t[0] === v)?.[1] || v).join(', ') : value;

			$('[data-diff]').textContent = keys.map(k => labels[k] + '\nActiva · ' + describe(a[k]) + '\nSelección · ' + describe(v[k]) + '\nEditor · ' + describe(current[k])).join('\n\n') || 'El contenido coincide con la versión activa.';
			$('[data-comparison]').hidden = false;
			tab('versions');
		}
		function renderVersions() {
			const box = $('[data-versions]');
			box.replaceChildren();
			versions.forEach(v => {
				const row = element('div');
				row.className = 'bsc-assistant__version';
				row.append(element('strong', 'v' + v.version + ' · ' + ({ active: 'Activa', draft: 'Borrador', archived: 'Archivada' }[v.status] || v.status)));
				const cmp = element('button', 'Comparar v' + v.version);
				cmp.type = 'button';
				cmp.onclick = () => compare(v);
				const restore = element('button', 'Restaurar v' + v.version);
				restore.type = 'button';
				restore.onclick = () => {
					if (busy) return;
					fill(v);
					saved = null;
					changed();
					tab('instructions');
					$('[data-field="instructions"]').focus();
					status('Texto de v' + v.version + ' recuperado. Guarda un nuevo borrador.');
				};
				row.append(cmp, restore);
				if (v.status === 'draft') {
					const open = element('button', 'Abrir borrador v' + v.version);
					open.type = 'button';
					open.onclick = () => {
						if (busy) return;
						fill(v); saved = v; dirty = false; pending = null;
						status('Borrador v' + v.version + ' · Activa v' + active);
						controls(); tab('instructions'); $('[data-field="instructions"]').focus();
					};
					row.append(open);
				}
				box.append(row);
			});
			$('[data-more]').hidden = !cursor;
		}
		async function load(append = false) {
			const page = await client.request('settings', { query: append ? { cursor } : {} });
			versions = append ? versions.concat(page.items) : page.items;
			cursor = page.next_cursor;
			const a = versions.find(v => v.status === 'active');
			active = a ? a.version : 1;
			baseline = a || { version: 1, status: 'active', instructions: 'Responde con claridad y consulta el catálogo antes de sugerir productos.', greeting: '¡Hola! ¿Qué deseas consultar?', handoff: 'Te pondré en contacto con una asesora.', mode: 'manual', topics: [], channels: [], daily_limit_cents: 0 };
			renderVersions();
		}
		async function run(operation) {
			if (busy) return;
			busy = true; retry = null; $('[data-retry]').hidden = true; controls();
			try { await operation(); }
			catch (error) {
				if (error.status === 401 || error.status === 403) {
					blocked = true;
					active = 0; saved = baseline = pending = selected = null; versions = [];
					all('input, textarea').forEach(input => { input.value = ''; input.checked = false; });
					all('[data-versions], [data-diff], [data-sample], [data-reason]').forEach(node => node.replaceChildren());
					$('[data-conflict]').hidden = true;
					$('[data-editor]').hidden = true;
					$('[data-save]').disabled = true;
					status('Sesión vencida o permiso de configuración retirado. Vuelve a iniciar sesión.');
				} else if (error.status === 409) {
					$('[data-conflict]').hidden = false;
					status('Conflicto de versión. Tu trabajo se conserva.');
					$('[data-reconcile]').focus();
				} else {
					status('No se pudo completar la solicitud. Puedes reintentar.');
					retry = operation; $('[data-retry]').hidden = false;
				}
			} finally { busy = false; controls(); }
		}
		function post(path, body, receive) {
			const fingerprint = JSON.stringify([path, body]);
			if (!pending || pending.fingerprint !== fingerprint) pending = { fingerprint, key: uuid() };
			const key = pending.key;
			return async () => {
				const result = await client.request(path, { method: 'POST', body, key });
				pending = null;
				await receive(result);
			};
		}
		async function initial() {
			await load();
			while (cursor && !versions.some(v => v.status === 'active')) await load(true);
			saved = versions.find(v => v.status === 'draft') || versions.find(v => v.status === 'active') || null;
			fill(saved || baseline);
			$('[data-editor]').hidden = false;
			status((saved && saved.status === 'draft' ? 'Borrador v' + saved.version + ' · ' : '') + (versions.some(v => v.status === 'active') ? 'Activa v' + active : 'Sin versión activa · Configuración inicial'));
		}
		$('[data-show-preview]').onclick = () => { $('[data-pane]').dataset.pane = 'preview'; $('[data-preview-title]').focus(); };
		$('[data-show-editor]').onclick = () => { $('[data-pane]').dataset.pane = 'editor'; $('[data-show-preview]').focus(); };
		all('[data-tab]').forEach(b => { b.onclick = () => tab(b.dataset.tab); });
		$('[data-editor]').addEventListener('input', e => {
			if (e.target.matches('[data-field], [data-topic], [data-channel]')) changed();
		});
		$('[data-save]').onclick = () => {
			if (busy || !dirty) return;
			const v = read();
			if (!v.instructions || !v.greeting || !v.handoff) { status('Completa las instrucciones, el saludo y el traspaso.'); return; }
			run(post('settings/drafts', v, async result => {
				saved = result; dirty = false;
				versions.unshift(result); renderVersions();
				status('Borrador v' + result.version + ' guardado · Base v' + active);
			}));
		};
		$('[data-publish]').onclick = () => {
			if (!saved || dirty || busy || saved.status !== 'draft') return;
			run(post('settings/' + saved.version + '/publish', { version: active }, async result => {
				versions.forEach(v => { if (v.status === 'active') v.status = 'archived'; });
				versions = versions.filter(v => v.version !== result.version);
				versions.unshift(result); active = result.version; baseline = result; saved = result;
				renderVersions(); status('Versión v' + active + ' publicada.');
			}));
		};
		function simulate() {
			const text = $('[data-text]').value.trim();
			if (!text || !saved || dirty || busy) return;
			const channel = $('[data-test-channel]').value;
			run(post('settings/' + saved.version + '/simulate', { text, channel }, async result => {
				const sample = $('[data-sample]');
				sample.replaceChildren(element('p', text), element('p', result.text));

				const explanation = {
					outside_store: 'Fuera de tema · El chat sigue con el asistente.',
					budget_required: 'Objeción de precio · El asistente pregunta por el presupuesto.',
					local_greeting: 'Saludo · Se usa el texto configurado.',
					catalog_requires_verification: 'Catálogo · Hace falta identificar el producto.',
					channel_or_mode_restricted: 'Atención humana · El canal o modo limita las respuestas.',
					review_required: 'Atención humana · Pasa a la cola de revisión.'
				};
				$('[data-reason]').textContent = explanation[result.reason] || 'Revisa esta respuesta antes de publicar.';
				status('Simulación completada sin envío. ' + (saved.status === 'draft' ? 'Borrador v' : 'Activa v') + saved.version);
			}));
		}
		$('[data-test]').onsubmit = e => { e.preventDefault(); simulate(); };
		all('[data-example]').forEach(b => { b.onclick = () => { $('[data-text]').value = b.dataset.example; simulate(); }; });
		$('[data-more]').onclick = () => run(() => load(true));
		$('[data-retry]').onclick = () => { if (retry) run(retry); };
		$('[data-reconcile]').onclick = () => run(async () => {
			const local = read();
			await load();
			while (cursor && !versions.some(v => v.status === 'active')) await load(true);
			$('[data-pane]').dataset.pane = 'editor';
			compare(local);
			saved = null; dirty = true; pending = null;
			$('[data-conflict]').hidden = true;
			status('Base actualizada. Compara y guarda un nuevo borrador.');
		});
		run(initial);
		return { get selected() { return selected; } };
	}
	root.BscChat = root.BscChat || {};
	root.BscChat.Assistant = { mount, fixtureClient };
	function start() {
		document.querySelectorAll('[data-bsc-assistant]').forEach(node => {
			const client = node.dataset.mode === 'simulation' ? fixtureClient() : new root.BscChat.Client(node.dataset.rest, node.dataset.nonce);
			mount(node, client);
		});
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
	else start();
})(globalThis);
