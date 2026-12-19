(function (root) {
	'use strict';
	const topics = [
		['catalog', 'Productos y precios', 'Catálogo público y disponibilidad en la web.'],
		['bundles', 'Rutinas y combos', 'Solo combinaciones aprobadas por BSC.'],
		['policies', 'Envíos y devoluciones', 'Políticas y tarifas publicadas en la tienda.'],
		['promotions', 'Promociones', 'Descuentos vigentes en WooCommerce.']
	];
	const fields = ['instructions', 'greeting', 'handoff', 'mode'];
	const days = [['mon', 'Lunes'], ['tue', 'Martes'], ['wed', 'Miércoles'], ['thu', 'Jueves'], ['fri', 'Viernes'], ['sat', 'Sábado'], ['sun', 'Domingo']];
	const tones = { formal: 'Formal', close: 'Cercano', fun: 'Divertido' };
	const emojiLevels = { none: 'Ninguno', moderate: 'Moderado', frequent: 'Frecuente' };
	const zone = 'America/Bogota';
	const week = 10080;
	const dayMinutes = 1440;
	const unsafeText = /https?:\/\/|www\.|[<>]|\{\{/i;
	function defaultPersonality() {
		const weekly = {};
		days.forEach(([key]) => { weekly[key] = []; });
		['mon', 'tue', 'wed', 'thu', 'fri'].forEach(key => { weekly[key] = [['09:00', '18:00']]; });
		weekly.sat = [['09:00', '13:00']];
		return { tone: 'close', emoji: 'moderate', after_hours: 'Gracias por escribirnos. Ahora estamos fuera de horario; te respondemos en cuanto abramos.', hours: { timezone: zone, weekly } };
	}
	function personalityOf(v) {
		const base = defaultPersonality();
		const p = (v && v.personality) || {};
		const hours = p.hours && p.hours.weekly ? { timezone: zone, weekly: { ...base.hours.weekly, ...p.hours.weekly } } : base.hours;
		return { tone: tones[p.tone] ? p.tone : base.tone, emoji: emojiLevels[p.emoji] ? p.emoji : base.emoji, after_hours: typeof p.after_hours === 'string' ? p.after_hours : base.after_hours, hours };
	}
	// Mismo criterio que BusinessHours.php: el cierre igual o menor que la apertura termina al día siguiente.
	function toMinutes(text, end) {
		if (end && text === '24:00') return dayMinutes;
		const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(text || '');
		return m ? Number(m[1]) * 60 + Number(m[2]) : -1;
	}
	function segmentsOf(weekly) {
		const out = [];
		days.forEach(([key], index) => {
			(weekly[key] || []).forEach(([from, to]) => {
				const a = toMinutes(from, false), b = toMinutes(to, true);
				const start = index * dayMinutes + a;
				const stop = start + (b > a ? b - a : b + dayMinutes - a);
				if (stop > week) { out.push([start, week, index], [0, stop - week, index]); } else out.push([start, stop, index]);
			});
		});
		return out.sort((x, y) => x[0] - y[0]);
	}
	function hoursProblem(weekly) {
		for (const [key, name] of days) {
			for (const [from, to] of weekly[key] || []) {
				if (toMinutes(from, false) < 0 || toMinutes(to, true) < 0) return name + ': indica la hora de apertura y de cierre.';
				if (from === to) return name + ': la apertura y el cierre no pueden ser la misma hora.';
			}
		}
		const segments = segmentsOf(weekly);
		for (let i = 1; i < segments.length; i += 1) {
			if (segments[i][0] < segments[i - 1][1]) return 'El horario del ' + days[segments[i - 1][2]][1].toLowerCase() + ' se solapa con el del ' + days[segments[i][2]][1].toLowerCase() + '.';
		}
		return '';
	}
	function isOpenAt(weekly, dayIndex, minute) {
		const t = dayIndex * dayMinutes + minute;
		return segmentsOf(weekly).some(s => t >= s[0] && t < s[1]);
	}
	function withEmojis(text, level) {
		const plain = text.replace(/[\p{Emoji_Presentation}\p{Emoji_Modifier}]|\p{Extended_Pictographic}\uFE0F|\u200D/gu, '').replace(/ {2,}/g, ' ').trim();
		if (level === 'none') return plain;
		return level === 'frequent' ? '😊 ' + plain + ' ✨💗' : plain + ' 😊';
	}
	function describeHours(weekly) {
		return days.map(([key, name]) => name + ' · ' + ((weekly[key] || []).map(r => r.join('–')).join(', ') || 'cerrado')).join('\n');
	}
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
		const persist = rootNode.dataset.personalityStore === '1';
		const extra = {};
		$('[data-personality-note]').hidden = persist;
		function readHours() {
			const weekly = {};
			days.forEach(([key]) => {
				const row = $('[data-day="' + key + '"]');
				const open = row.querySelector('[data-day-open]').checked;
				const from = row.querySelector('[data-day-from]').value, to = row.querySelector('[data-day-to]').value;
				weekly[key] = open ? [[from, to]].concat(extra[key] || []) : [];
			});
			return weekly;
		}
		function renderPersonality() {
			const weekly = readHours();
			days.forEach(([key]) => {
				const row = $('[data-day="' + key + '"]');
				const open = row.querySelector('[data-day-open]').checked;
				row.querySelectorAll('label:not(.bsc-assistant__day-name)').forEach(l => { l.hidden = !open; });
				const from = toMinutes(row.querySelector('[data-day-from]').value, false), to = toMinutes(row.querySelector('[data-day-to]').value, true);
				row.querySelector('[data-day-note]').hidden = !(open && from >= 0 && to >= 0 && to <= from);
			});
			const problem = hoursProblem(weekly);
			const alert = $('[data-hours-error]');
			alert.textContent = problem;
			alert.hidden = !problem;
			const level = $('[data-personality="emoji"]').value;
			const kind = $('[data-preview-kind]').value;
			const source = kind === 'after_hours' ? $('[data-personality="after_hours"]').value : $('[data-field="greeting"]').value;
			const text = source.trim() ? withEmojis(source, level) : 'Escribe un mensaje para ver la vista previa.';
			all('[data-bubble]').forEach(b => { b.textContent = text; });
			$('[data-preview-meta]').textContent = 'Tono: ' + tones[$('[data-personality="tone"]').value] + ' · Emojis: ' + emojiLevels[level];
			const parts = new Intl.DateTimeFormat('en-US', { timeZone: zone, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date());
			const part = type => parts.find(p => p.type === type).value;
			const index = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(part('weekday'));
			$('[data-hours-now]').textContent = problem ? 'Corrige el horario para ver el estado actual.' : 'Ahora en Bogotá: ' + (isOpenAt(weekly, index, Number(part('hour')) * 60 + Number(part('minute'))) ? 'Abierto' : 'Cerrado') + '.';
			const when = toMinutes($('[data-check-time]').value, false);
			const dayIndex = days.findIndex(([key]) => key === $('[data-check-day]').value);
			$('[data-hours-result]').textContent = problem || when < 0 ? '' : isOpenAt(weekly, dayIndex, when) ? 'Abierto · se usa el saludo.' : 'Cerrado · se envía el mensaje fuera de horario.';
			return problem;
		}
		// Registro de secciones editables. Una pestaña nueva (p. ej. ADM18) solo añade su entrada:
		// `inputs` (selectores), `key` y `read` (campo del borrador), `persisted` (si el almacén lo guarda),
		// `label` (para avisar) y `render` (vista previa o validación propia).
		const sections = [
			{ key: null, label: '', inputs: ['[data-field]', '[data-topic]', '[data-channel]'], persisted: () => true },
			{
				key: 'personality', label: 'personalidad', persisted: () => persist, render: () => renderPersonality(),
				inputs: ['[data-personality]', '[data-day-open]', '[data-day-from]', '[data-day-to]'],
				read: () => ({
					tone: $('[data-personality="tone"]').value,
					emoji: $('[data-personality="emoji"]').value,
					after_hours: $('[data-personality="after_hours"]').value.trim(),
					hours: { timezone: zone, weekly: readHours() }
				})
			}
		];
		const unsaved = new Set();
		const inputSelector = () => sections.flatMap(section => section.inputs).join(', ');
		const lostNote = () => unsaved.size ? 'Los ajustes de ' + Array.from(unsaved).join(' y ') + ' no se guardaron: el servidor todavía no los admite.' : '';
		function controls() {
			$('[data-hint]').hidden = !dirty;
			all(inputSelector()).forEach(i => { i.disabled = busy || blocked; });
			$('[data-save]').disabled = blocked || busy || !active || !dirty || (persist && !!$('[data-hours-error]').textContent);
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
			unsaved.clear();
			fields.forEach(f => { $('[data-field="' + f + '"]').value = v[f]; });
			all('[data-topic]').forEach(i => { i.checked = v.topics.includes(i.value); });
			all('[data-channel]').forEach(i => { i.checked = v.channels.includes(i.value); });
			const p = personalityOf(v);
			$('[data-personality="tone"]').value = p.tone;
			$('[data-personality="emoji"]').value = p.emoji;
			$('[data-personality="after_hours"]').value = p.after_hours;
			days.forEach(([key]) => {
				const row = $('[data-day="' + key + '"]');
				const first = (p.hours.weekly[key] || [])[0];
				extra[key] = (p.hours.weekly[key] || []).slice(1);
				row.querySelector('[data-day-open]').checked = !!first;
				row.querySelector('[data-day-from]').value = first ? first[0] : '';
				row.querySelector('[data-day-to]').value = first ? first[1] : '';
			});
			renderPersonality();

			$('[data-limit]').textContent = 'Límite diario · ' + new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP' }).format(v.daily_limit_cents / 100);
		}
		function read() {
			const v = { version: active, daily_limit_cents: baseline.daily_limit_cents };
			fields.forEach(f => { v[f] = $('[data-field="' + f + '"]').value.trim(); });
			v.topics = all('[data-topic]').filter(i => i.checked).map(i => i.value);
			v.channels = all('[data-channel]').filter(i => i.checked).map(i => i.value);
			sections.forEach(section => { if (section.read) v[section.key] = section.read(); });
			return v;
		}
		// El contrato de IA07 aún no acepta `personality`: sin soporte del almacén no sale del navegador.
		function payload() {
			const v = read();
			sections.forEach(section => { if (section.read && !section.persisted()) delete v[section.key]; });
			return v;
		}
		function changed() {
			$('[data-sample]').replaceChildren(element('p', 'Guarda el borrador para probar los cambios.'));
			$('[data-reason]').textContent = '';
			dirty = true;
			pending = null; retry = null; $('[data-retry]').hidden = true;
			status('Cambios sin guardar · Base v' + active + (unsaved.size ? '. ' + lostNote() : ''));
			controls();
		}
		function compare(v) {
			selected = v;
			const flat = item => { const p = personalityOf(item); return { ...item, tone: tones[p.tone], emoji: emojiLevels[p.emoji], after_hours: p.after_hours, hours: describeHours(p.hours.weekly) }; };
			const a = flat(baseline);
			const current = flat(read());
			const labels = { instructions: 'Instrucciones', greeting: 'Saludo', tone: 'Tono', emoji: 'Emojis', hours: 'Horario', after_hours: 'Mensaje fuera de horario', handoff: 'Atención humana', mode: 'Modo', topics: 'Temas', channels: 'Canales' };
			const chosen = flat(v);
			const keys = Object.keys(labels).filter(k => [chosen, current].some(item => JSON.stringify(a[k]) !== JSON.stringify(item[k])));
			const describe = value => Array.isArray(value) ? value.map(v => topics.find(t => t[0] === v)?.[1] || v).join(', ') : value;

			$('[data-diff]').textContent = keys.map(k => labels[k] + '\nActiva · ' + describe(a[k]) + '\nSelección · ' + describe(chosen[k]) + '\nEditor · ' + describe(current[k])).join('\n\n') || 'El contenido coincide con la versión activa.';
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
			const section = sections.find(item => e.target.matches(item.inputs.join(', ')));
			if (section) {
				if (e.target.matches('[data-day-open]') && e.target.checked) {
					const row = e.target.closest('[data-day]');
					if (!row.querySelector('[data-day-from]').value) row.querySelector('[data-day-from]').value = '09:00';
					if (!row.querySelector('[data-day-to]').value) row.querySelector('[data-day-to]').value = '18:00';
				}
				if (section.render) section.render();
				if (section.persisted()) changed();
				else {
					// Sin soporte del almacén no es un cambio guardable: ni dirty ni Guardar, pero el aviso se ve en cualquier pestaña.
					unsaved.add(section.label);
					status((dirty ? 'Cambios sin guardar · Base v' + active + '. ' : 'Ajustes de ' + section.label + ' sin guardar. ') + lostNote());
					controls();
				}
			}
			if (e.target.matches('[data-preview-kind], [data-check-day], [data-check-time]')) renderPersonality();
		});
		$('[data-save]').onclick = () => {
			if (busy || !dirty) return;
			if (renderPersonality() && persist) { status('Corrige el horario antes de guardar.'); return; }
			const v = payload();
			if (!v.instructions || !v.greeting || !v.handoff) { status('Completa las instrucciones, el saludo y el traspaso.'); return; }
			const after = v.personality && v.personality.after_hours;
			if (v.personality && (!after || unsafeText.test(after))) { status('El mensaje fuera de horario es obligatorio y no admite enlaces ni etiquetas.'); return; }
			run(post('settings/drafts', v, async result => {
				saved = result; dirty = false;
				versions.unshift(result); renderVersions();
				status(('Borrador v' + result.version + ' guardado · Base v' + active + '. ' + lostNote()).trim());
			}));
		};
		$('[data-publish]').onclick = () => {
			if (!saved || dirty || busy || saved.status !== 'draft') return;
			run(post('settings/' + saved.version + '/publish', { version: active }, async result => {
				versions.forEach(v => { if (v.status === 'active') v.status = 'archived'; });
				versions = versions.filter(v => v.version !== result.version);
				versions.unshift(result); active = result.version; baseline = result; saved = result;
				renderVersions(); status(('Versión v' + active + ' publicada. ' + lostNote()).trim());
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
