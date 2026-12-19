(function (root) {
  'use strict';
  // Guías de venta por tipo de pregunta (ADM18). Todo texto dinámico entra con textContent o .value: ningún dato del
  // servidor se interpreta como HTML. Publicar, despublicar y descartar solo ocurren al confirmar; un fallo conserva lo escrito.
  const NAMES = {
    stock: 'Precio y stock', explore: 'Asesoría de rutina', price_concern: 'Dudas de precio', compare_sizes: 'Comparar tallas',
    lower_spend: 'Gastar menos', buy: 'Quiere comprar', other: 'Otras preguntas'
  };
  const TEXTS = ['avoid', 'context'];
  const SELECTS = ['tone', 'emoji', 'length'];
  const GROUPS = ['highlight', 'situations', 'escalate', 'restrict', 'priorities', 'ask'];
  const LIMITS = { avoid: [10, 60], context: [300, 300], priorities: [5, 0], ask: [3, 0] };
  const LABELS = { tone: 'Tono', emoji: 'Emojis', length: 'Largo', highlight: 'Qué destacar', situations: 'Situaciones frecuentes', priorities: 'Categorías o marcas a priorizar', escalate: 'Derivar a una asesora', restrict: 'Restricciones', avoid: 'Frases a evitar', ask: 'Preguntas de seguimiento', context: 'Nota para el equipo', '*': 'Toda la guía' };
  const OPTIONS = {
    tone: { inherit: 'Sin indicación', close: 'Cercana', professional: 'Profesional', enthusiastic: 'Entusiasta', brief: 'Breve' },
    emoji: { inherit: 'Sin indicación', none: 'Ninguno', one: 'Uno como máximo', some: 'Algunos' },
    length: { inherit: 'Sin indicación', short: 'Corto', medium: 'Medio' }
  };
  // Motivos de rechazo con las palabras de la pantalla, como complemento de «Campo, línea N: «fragmento» …».
  const REASONS = {
    empty: 'La guía está vacía: elige al menos una casilla o escribe algo.',
    too_long: 'pasa del límite.',
    block_too_long: 'La guía completa pasa de 900 caracteres. Quita casillas o acorta el texto.',
    unknown: 'no es una pregunta del catálogo: desmárcala y elige otra.',
    too_short: 'es demasiado corta o demasiado común: usa una palabra de 4 letras o más, o varias palabras.',
    blank: 'no tiene letras ni números: no se podría comparar con nada.',
    personal: 'pide datos de la clienta.',
    role: 'inventa un rol o una identidad.',
    promise: 'promete un resultado o hace un diagnóstico.',
    health: 'habla de salud, diagnóstico o tratamiento.',
    price: 'toca precios, descuentos, promociones, plazos o políticas.',
    override: 'intenta saltarse las reglas o cambiar cómo funciona el asistente.',
    hostile: 'pide un tono hostil, burlón o de presión.',
    language: 'pide o usa otro idioma que no es el español.',
    markup: 'usa marcadores o signos que no se admiten.',
    label: 'imita un rótulo del sistema.',
    facts: 'trae un dato concreto: importe, enlace, contacto, marca o nombre.',
    unsafe: 'el asistente lo descartaría al redactar.',
    term: 'es una categoría o marca que ya no existe: desmárcala y guarda.'
  };

  const name = intent => NAMES[intent] || intent;
  function node(tag, value, className) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    if (className) el.className = className;
    return el;
  }
  function uuid() {
    if (root.crypto.randomUUID) return root.crypto.randomUUID();
    const b = root.crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
    return [h.slice(0, 8), h.slice(8, 12), h.slice(12, 16), h.slice(16, 20), h.slice(20)].join('-');
  }
  function when(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return 'fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date).replace(/\.$/, '');
  }
  const KEYS = ['tone', 'emoji', 'length', 'highlight', 'priorities', 'escalate', 'restrict', 'situations', 'avoid', 'ask', 'context'];
  const same = (a, b) => KEYS.every(key => JSON.stringify(a[key]) === JSON.stringify(b[key]));
  const points = text => Array.from(text).length;

  function stateOf(guide) {
    if (guide.live && guide.draft && !same(guide.live, guide.draft)) return 'Publicada · versión ' + guide.live.number + ' · borrador con cambios';
    if (guide.live) return 'Publicada · versión ' + guide.live.number;
    if (guide.draft) return 'Borrador sin publicar';
    return 'Sin guía';
  }

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    const editorEl = $('[data-editor]');
    const confirmEl = $('[data-confirm-dialog]');
    const attempts = new Map();
    let guides = [], loaded = false, blocked = false, busy = false, notice = null, ed = null, asking = null, listing = null, previewing = null;

    // Quita todo y explica por qué: sesión vencida o permiso de lectura retirado.
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      listing?.abort(); previewing?.abort();
      asking?.resolve(false); asking = null;
      if (editorEl.open) editorEl.close();
      if (confirmEl.open) confirmEl.close();
      editorEl.remove(); confirmEl.remove();
      $('[data-main]').hidden = true;
      $('[data-notice]').hidden = true;
      $('[data-guides]').replaceChildren();
      say(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar las guías de venta fue retirado.');
      return true;
    }

    // Avisos de la página.
    function showNotice(text, retry) {
      notice = { text, retry: retry || null };
      $('[data-notice-text]').textContent = text;
      $('[data-notice-retry]').hidden = !retry;
      $('[data-notice]').hidden = false;
    }
    function clearNotice() {
      notice = null;
      $('[data-notice]').hidden = true;
      $('[data-notice-text]').textContent = '';
    }
    function setBusy(value) {
      busy = value;
      el.querySelectorAll('[data-editor-action], [data-editor-retry], [data-notice-retry]').forEach(button => { button.disabled = value; });
    }

    // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no duplica la escritura.
    async function send(path, body) {
      const sig = 'POST ' + path + ' ' + JSON.stringify(body);
      if (!attempts.has(sig)) attempts.set(sig, uuid());
      try {
        const result = await client.request(path, { method: 'POST', body, key: attempts.get(sig) });
        attempts.delete(sig);
        return result;
      } catch (error) {
        if (error.status && error.status < 500) attempts.delete(sig);
        throw error;
      }
    }

    // ---- Confirmación ----
    function ask(title, text) {
      if (asking) return Promise.resolve(false);
      return new Promise(resolve => {
        asking = { resolve, origin: document.activeElement };
        $('[data-confirm-title]').textContent = title;
        $('[data-confirm-text]').textContent = text;
        confirmEl.showModal();
        $('[data-confirm-cancel]').focus();
      });
    }
    function answer(value) {
      if (!asking) return;
      const { resolve, origin } = asking;
      asking = null;
      if (confirmEl.open) confirmEl.close();
      if (origin && origin.isConnected && !origin.hidden && !origin.disabled) origin.focus();
      resolve(value);
    }

    // ---- Lista ----
    function guideRow(guide) {
      const item = node('li', undefined, 'bsc-playbook__item');
      item.dataset.guide = guide.intent;
      const head = node('div', undefined, 'bsc-playbook__head');
      const badge = node('span', stateOf(guide), 'bsc-playbook__badge');
      badge.dataset.kind = guide.live ? 'published' : (guide.draft ? 'draft' : 'none');
      head.append(node('h3', name(guide.intent)), badge);
      const parts = [];
      if (guide.draft) parts.push('Borrador guardado ' + when(guide.draft.updated_at));
      if (guide.live) parts.push('Publicada ' + when(guide.live.published_at));
      const actions = node('div', undefined, 'bsc-playbook__actions');
      const edit = node('button', 'Editar');
      edit.type = 'button'; edit.dataset.edit = '';
      edit.setAttribute('aria-label', 'Editar guía de «' + name(guide.intent) + '»');
      edit.addEventListener('click', () => openEditor(guide, edit));
      actions.append(edit);
      item.append(head);
      if (parts.length) item.append(node('p', parts.join(' · '), 'bsc-playbook__meta'));
      item.append(actions);
      return item;
    }
    function renderList() {
      $('[data-guides]').replaceChildren(...guides.map(guideRow));
    }
    function replaceGuide(next) {
      const index = guides.findIndex(g => g.intent === next.intent);
      const entry = { intent: next.intent, draft: next.draft || null, live: next.live || null, versions: next.versions || 0 };
      if (index === -1) guides.push(entry); else guides[index] = entry;
      renderList();
    }
    async function load() {
      if (blocked) return;
      listing?.abort();
      const mine = listing = new AbortController();
      const statusEl = $('[data-list-status]');
      const retry = $('[data-list-retry]');
      if (!loaded) statusEl.textContent = 'Cargando las guías…';
      try {
        const page = await client.request('playbook', { signal: mine.signal });
        if (mine !== listing) return;
        guides = page.items.map(item => ({ intent: item.intent, draft: item.draft || null, live: item.live || null, versions: item.versions || 0 }));
        loaded = true;
        retry.hidden = true; statusEl.textContent = '';
        renderList();
      } catch (error) {
        if (error.name === 'AbortError' || mine !== listing || deny(error)) return;
        retry.hidden = false;
        statusEl.textContent = loaded ? 'No se pudo actualizar. Se muestran los últimos datos.' : 'No se pudieron cargar las guías.';
      }
    }

    // ---- Editor ----
    const fieldEl = key => $('[data-field="' + key + '"]') || $('[data-group-field="' + key + '"]');
    const boxes = group => Array.from(el.querySelectorAll('input[data-group="' + group + '"]'));
    const lines = value => value.split('\n').map(line => line.trim()).filter(line => line !== '');
    function values() {
      const out = {};
      SELECTS.forEach(key => { out[key] = fieldEl(key).value; });
      GROUPS.forEach(key => {
        const picked = boxes(key).filter(box => box.checked).map(box => box.value);
        out[key] = key === 'priorities' ? picked.map(Number) : picked;
      });
      out.avoid = lines(fieldEl('avoid').value);
      out.context = fieldEl('context').value.trim();
      return Object.fromEntries(KEYS.map(key => [key, out[key]]));
    }
    const dirty = () => ed !== null && JSON.stringify(values()) !== ed.initial;
    function count(key) {
      const target = $('[data-count="' + key + '"]');
      if (!target) return;
      const max = Number(target.dataset.max);
      let used;
      if (key === 'context') used = points(fieldEl('context').value);
      else if (key === 'priorities' || key === 'ask') used = boxes(key).filter(box => box.checked).length;
      else used = lines(fieldEl(key).value).length;
      const unit = key === 'priorities' || key === 'ask' ? 'elegidas' : target.dataset.unit;
      target.textContent = used + ' de ' + max + ' ' + unit + '.';
    }
    function fill(draft) {
      SELECTS.forEach(key => { fieldEl(key).value = draft ? draft[key] : 'inherit'; });
      GROUPS.forEach(key => {
        const chosen = draft ? draft[key].map(String) : [];
        boxes(key).forEach(box => { box.checked = chosen.includes(box.value); });
      });
      fieldEl('avoid').value = draft ? draft.avoid.join('\n') : '';
      fieldEl('context').value = draft ? draft.context : '';
      [...TEXTS, 'priorities', 'ask'].forEach(count);
    }
    // Resumen de una guía (borrador o vigente) con las palabras de la pantalla, para comparar sin abrir otra cosa.
    function summarize(guide, body) {
      const label = (group, value) => { const box = boxes(group).find(item => item.value === String(value)); return box ? box.parentElement.textContent.trim() : '#' + value; };
      const rows = [
        ['tone', OPTIONS.tone[guide.tone] || guide.tone], ['emoji', OPTIONS.emoji[guide.emoji] || guide.emoji], ['length', OPTIONS.length[guide.length] || guide.length],
        ['highlight', guide.highlight.map(v => label('highlight', v)).join(', ')], ['priorities', guide.priorities.map(v => label('priorities', v)).join(', ')],
        ['escalate', guide.escalate.map(v => label('escalate', v)).join(', ')], ['restrict', guide.restrict.map(v => label('restrict', v)).join(', ')], ['situations', guide.situations.map(v => label('situations', v)).join(', ')],
        ['avoid', guide.avoid.join(' · ')], ['ask', guide.ask.map(v => label('ask', v)).join(' · ')], ['context', guide.context]
      ];
      rows.forEach(row => body.append(node('dt', LABELS[row[0]]), node('dd', row[1] || 'Sin indicación')));
    }
    function editorNotice(text, options = {}) {
      $('[data-editor-notice-text]').textContent = text;
      $('[data-editor-retry]').hidden = !options.retry;
      $('[data-editor-retry]').textContent = options.retryLabel || 'Reintentar';
      $('[data-editor-discard]').hidden = !options.discard;
      const current = options.current;
      $('[data-current]').hidden = !current;
      const body = $('[data-current-body]');
      body.replaceChildren();
      if (current) summarize(current, body);
      $('[data-editor-notice]').hidden = false;
    }
    function clearEditorNotice() {
      $('[data-editor-notice]').hidden = true;
      $('[data-editor-notice-text]').textContent = '';
    }
    function clearMarks() {
      editorEl.querySelectorAll('[aria-invalid]').forEach(input => input.removeAttribute('aria-invalid'));
      editorEl.querySelectorAll('[data-hint-ids]').forEach(input => { input.setAttribute('aria-describedby', input.dataset.hintIds); delete input.dataset.hintIds; });
    }
    function renderLive(live) {
      const box = $('[data-live]');
      box.hidden = !live;
      const body = $('[data-live-body]');
      body.replaceChildren();
      if (!live) return;
      $('[data-live-summary]').textContent = 'Versión publicada ' + live.number;
      summarize(live, body);
    }
    function renderMeta() {
      const parts = [ed.draft ? 'Borrador versión ' + ed.draft.version + ', guardado ' + when(ed.draft.updated_at) + '.' : 'Todavía no hay borrador.'];
      parts.push(ed.live ? 'Publicada: versión ' + ed.live.number + '.' : 'Sin guía publicada.');
      $('[data-editor-meta]').textContent = parts.join(' ');
      editorEl.querySelector('[data-editor-action="unpublish"]').hidden = !ed.live;
      renderLive(ed.live);
    }
    function openEditor(guide, origin) {
      if (blocked || ed) return;
      ed = { intent: guide.intent, draft: guide.draft, live: guide.live, version: guide.draft ? guide.draft.version : 0, origin, last: 'draft', askAgain: false, initial: '' };
      $('[data-editor-title]').textContent = 'Guía: ' + name(guide.intent);
      fill(guide.draft);
      ed.initial = JSON.stringify(values());
      clearEditorNotice(); clearMarks();
      $('[data-preview]').hidden = true;
      $('[data-preview-body]').replaceChildren();
      renderMeta();
      editorEl.showModal();
      fieldEl('tone').focus();
    }
    function closeEditor() {
      const origin = ed && ed.origin;
      const intent = ed && ed.intent;
      ed = null;
      previewing?.abort();
      if (editorEl.open) editorEl.close();
      const back = el.querySelector('[data-guide="' + intent + '"] [data-edit]');
      if (origin && origin.isConnected && !origin.hidden) origin.focus();
      else if (back) back.focus();
    }
    async function cancelEditor() {
      if (!ed || busy) return;
      if (dirty() && !(await ask('Descartar lo escrito', 'Lo que escribiste en esta guía no se ha guardado y se perderá.'))) return;
      closeEditor();
    }

    // ---- Vista previa ----
    const UNITS = { ask: 'pregunta', avoid: 'frase', context: 'línea' };
    function problemLine(problem) {
      const sentence = (problem.code === 'empty' && problem.field === '*') || problem.code === 'block_too_long';
      if (sentence) return REASONS[problem.code];
      const reason = problem.field === 'avoid' && problem.code === 'empty' ? 'blank' : problem.code;
      const label = LABELS[problem.field] || problem.field;
      const where = problem.line > 0 ? ', ' + (UNITS[problem.field] || 'línea') + ' ' + problem.line : '';
      const quoted = problem.fragment ? ' «' + problem.fragment + '»' : '';
      return label + where + ':' + quoted + ' ' + (REASONS[reason] || 'no se puede publicar este texto.');
    }
    function showPreview(result, focus) {
      const body = $('[data-preview-body]');
      body.replaceChildren();
      clearMarks();
      $('[data-preview]').hidden = false;
      if (result.ok) {
        // Tres zonas: qué orienta al asistente, qué preguntas puede ofrecer y qué es solo para el equipo.
        const zone = (title, ...children) => { const box = node('div', undefined, 'bsc-playbook__zone'); box.append(node('h4', title), ...children); return box; };
        const asks = (result.follow_ups || []);
        const avoid = (result.avoid || []);
        body.append(
          zone('Lo que recibe el asistente',
            node('p', result.block || 'Nada: la guía no tiene casillas.', 'bsc-playbook__block'),
            node('p', points(result.block) + ' de ' + result.limit + ' caracteres. Solo casillas y plantillas; el precio, el stock y el envío siguen saliendo de la tienda.', 'bsc-playbook__meta')),
          zone('Preguntas que puede ofrecer',
            asks.length ? node('p', 'Son preguntas del catálogo, escritas por el sistema. Se muestran tal cual a la clienta; el asistente solo decide si cerrar con una.', 'bsc-playbook__meta') : node('p', 'Ninguna.', 'bsc-playbook__meta'),
            ...asks.map((question, index) => node('p', (index + 1) + '. ' + question))),
          zone('Nota para el equipo',
            node('p', result.note || 'Sin nota.', 'bsc-playbook__note'),
            node('p', 'La ve el equipo; no se envía al asistente ni a la clienta.', 'bsc-playbook__meta')),
          zone('Frases que el asistente no puede decir',
            node('p', avoid.length ? avoid.join(' · ') : 'Ninguna.'),
            node('p', 'No se envían al asistente: si su respuesta contiene una, no se manda y pasa a una asesora.', 'bsc-playbook__meta'))
        );
        (result.warnings || []).forEach(warning => body.append(node('p', warning, 'bsc-playbook__warn')));
        const trimmed = (result.trimmed || []).map(part => ({ ask: 'la línea de preguntas', situations: 'las situaciones frecuentes', priorities: 'las categorías a priorizar' }[part])).filter(Boolean);
        if (trimmed.length) body.append(node('p', 'No cabe todo en el límite: se recorta ' + trimmed.join(', ') + '. Las restricciones nunca se recortan.', 'bsc-playbook__warn'));
        if ((result.withheld || []).length) body.append(node('p', 'Hay marcas o categorías cuyo nombre no puede viajar como texto al asistente (una marca, o un nombre que no pasa la revisión). Se priorizan por su ID en el catálogo.', 'bsc-playbook__meta'));
        return;
      }
      const list = node('ul', undefined, 'bsc-playbook__problems');
      const marked = [];
      result.problems.forEach((problem, index) => {
        const item = node('li', problemLine(problem));
        item.id = 'bsc-playbook-problem-' + index;
        list.append(item);
        const target = problem.field === '*' ? null : fieldEl(problem.field);
        if (target) {
          if (!target.dataset.hintIds) target.dataset.hintIds = target.getAttribute('aria-describedby') || '';
          target.setAttribute('aria-describedby', (target.getAttribute('aria-describedby') || '') + ' ' + item.id);
          if (target.matches('textarea, select')) target.setAttribute('aria-invalid', 'true');
          if (!marked.includes(problem.field)) marked.push(problem.field);
        }
      });
      body.append(node('p', 'No se puede publicar todavía. Corrige lo siguiente y vuelve a probar:', 'bsc-playbook__found'), list);
      // El motivo a la vista: en pantallas angostas el campo queda lejos del botón que se pulsó.
      list.scrollIntoView({ block: 'center', behavior: 'auto' });
      if (focus && marked[0]) {
        const first = fieldEl(marked[0]);
        (first.matches('fieldset') ? first.querySelector('input') : first).focus({ preventScroll: true });
      }
    }
    // Pide la revisión del servidor sobre el texto escrito. No guarda ni publica.
    async function runPreview() {
      previewing?.abort();
      const mine = previewing = new AbortController();
      const result = await client.request('playbook/' + ed.intent + '/preview', { method: 'POST', body: values(), key: uuid(), signal: mine.signal });
      if (mine !== previewing) return null;
      return result;
    }
    async function preview() {
      if (!ed || busy || blocked) return;
      const mine = ed;
      clearEditorNotice();
      setBusy(true); say('Revisando…');
      try {
        const result = await runPreview();
        setBusy(false); say('');
        if (result && ed === mine) showPreview(result, false);
      } catch (error) {
        setBusy(false); say('');
        if (error.name === 'AbortError' || ed !== mine || (error.status === 401 && deny(error))) return;
        editorNotice(error.status === 403 ? 'Sin permiso para revisar guías: tu permiso cambió. Tu texto sigue aquí.' : 'No se pudo revisar la guía. Tu texto sigue aquí.');
      }
    }

    // ---- Guardar, publicar y despublicar ----
    function stepFailure(step) {
      return step === 'publish' ? 'No se pudo publicar la guía. Tu texto sigue aquí.' : (step === 'unpublish' ? 'No se pudo despublicar la guía. No cambió nada.' : 'No se pudo guardar la guía. Tu texto sigue aquí.');
    }
    // Un fallo no cierra el editor: lo escrito sigue en los campos.
    async function fail(mine, error, step) {
      if (ed !== mine) return;
      if (error.status === 409) {
        try {
          const current = await client.request('playbook/' + mine.intent);
          if (ed !== mine) return;
          mine.draft = current.draft || null; mine.live = current.live || null; mine.version = current.draft ? current.draft.version : 0;
          mine.askAgain = true; mine.initial = '';
          renderMeta(); replaceGuide(current);
          if (step === 'unpublish') return editorNotice('Otra persona cambió la guía publicada antes que tú. No se despublicó nada.', { discard: true, current: current.live });
          return editorNotice('Otra persona guardó antes que tú. Tu texto sigue aquí; la versión guardada está abajo.', { retry: true, retryLabel: 'Guardar sobre la versión actual', discard: true, current: current.draft });
        } catch (inner) {
          if (inner.status === 401 && deny(inner)) return;
          if (inner.status === 404) return editorNotice('Este tipo de pregunta ya no existe. Tu texto sigue aquí.', { discard: true });
          return editorNotice(stepFailure(step), { retry: true });
        }
      }
      if (error.status === 422 && step === 'publish') {
        try {
          const result = await runPreview();
          if (result && ed === mine && !result.ok) showPreview(result, true);
        } catch (inner) { /* el aviso de abajo basta */ }
        return editorNotice('El servidor rechazó la guía y no se publicó. Corrige lo marcado y vuelve a intentarlo. Tu texto sigue aquí.');
      }
      if (error.status === 404) return editorNotice('Este tipo de pregunta ya no existe. Tu texto sigue aquí.', { discard: true });
      if (error.status === 403) return editorNotice('Sin permiso para guardar o publicar guías: tu permiso cambió. Tu texto sigue aquí.');
      if (error.status === 400) return editorNotice('El servidor rechazó el texto: pasa del límite o trae caracteres que no se admiten. Tu texto sigue aquí.');
      return editorNotice(stepFailure(step), { retry: true });
    }
    // Guarda el borrador con la versión leída. Si la guarda, el texto escrito pasa a ser lo guardado.
    async function persist(mine) {
      const body = { ...values(), version: mine.version };
      const saved = await send('playbook/' + mine.intent + '/draft', body);
      mine.draft = saved.draft; mine.live = saved.live || null; mine.version = saved.draft.version;
      mine.initial = JSON.stringify(values());
      replaceGuide(saved);
      return saved;
    }
    async function saveDraft() {
      if (!ed || busy || blocked) return;
      const mine = ed;
      mine.last = 'draft'; mine.askAgain = false;
      clearEditorNotice(); setBusy(true); say('Guardando…');
      try {
        await persist(mine);
        setBusy(false);
        say('Borrador guardado.');
        clearNotice();
        closeEditor();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        await fail(mine, error, 'draft');
      }
    }
    async function publish(skipAsk) {
      if (!ed || busy || blocked) return;
      const mine = ed;
      mine.last = 'publish'; mine.askAgain = false;
      clearEditorNotice();
      const trigger = document.activeElement;
      // Primero la revisión: un texto que no pasa no llega a pedir confirmación.
      setBusy(true); say('Revisando…');
      let checked = null;
      try {
        checked = await runPreview();
      } catch (error) {
        setBusy(false); say('');
        if (error.name === 'AbortError' || ed !== mine || (error.status === 401 && deny(error))) return;
        return editorNotice('No se pudo revisar la guía. Tu texto sigue aquí.', { retry: true });
      }
      setBusy(false); say('');
      if (!checked || ed !== mine) return;
      showPreview(checked, true);
      if (!checked.ok) return;
      // Los botones se deshabilitaron mientras se revisaba: el foco vuelve al que se pulsó para que cancelar lo devuelva ahí.
      if (trigger && trigger.isConnected && !trigger.disabled && document.activeElement !== trigger) trigger.focus();
      if (!skipAsk && !(await ask('Publicar la guía de «' + name(mine.intent) + '»', 'Desde ahora el asistente usará esta guía al redactar ese tipo de pregunta. No cambia precios, stock ni políticas. Puedes despublicarla y volverá la versión anterior.')) || ed !== mine) return;
      if (busy) return;
      setBusy(true); say('Publicando…');
      let step = 'draft';
      try {
        if (mine.version === 0 || dirty()) await persist(mine);
        step = 'publish';
        const done = await send('playbook/' + mine.intent + '/publish', { version: mine.version });
        replaceGuide(done);
        setBusy(false);
        say('Guía publicada.');
        clearNotice();
        closeEditor();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        await fail(mine, error, step);
      }
    }
    async function unpublish(skipAsk) {
      if (!ed || busy || blocked || !ed.live) return;
      const mine = ed;
      mine.last = 'unpublish'; mine.askAgain = false;
      clearEditorNotice();
      if (!skipAsk && !(await ask('Despublicar la guía de «' + name(mine.intent) + '»', 'El asistente dejará de usar la versión ' + mine.live.number + ' y volverá la versión anterior; si no hay otra, seguirá solo con la personalidad general. Tu borrador no se borra.')) || ed !== mine) return;
      if (busy) return;
      setBusy(true); say('Despublicando…');
      try {
        const done = await send('playbook/' + mine.intent + '/unpublish', { number: mine.live.number });
        replaceGuide(done);
        setBusy(false);
        say('Guía despublicada.');
        clearNotice();
        closeEditor();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        await fail(mine, error, 'unpublish');
      }
    }

    // ---- Eventos ----
    $('[data-list-retry]').addEventListener('click', load);
    $('[data-notice-close]').addEventListener('click', clearNotice);
    $('[data-notice-retry]').addEventListener('click', () => {
      if (!notice || !notice.retry || busy) return;
      const retry = notice.retry;
      clearNotice();
      retry();
    });
    TEXTS.forEach(key => fieldEl(key).addEventListener('input', () => {
      if (key === 'context') {
        const chars = Array.from(fieldEl(key).value);
        if (chars.length > LIMITS.context[0]) fieldEl(key).value = chars.slice(0, LIMITS.context[0]).join('');
      }
      count(key); fieldEl(key).removeAttribute('aria-invalid');
    }));
    GROUPS.forEach(key => boxes(key).forEach(box => box.addEventListener('change', () => {
      if ((key === 'priorities' || key === 'ask') && boxes(key).filter(item => item.checked).length > LIMITS[key][0]) box.checked = false;
      count(key);
    })));
    const ACTIONS = { preview, draft: saveDraft, publish: () => publish(false), unpublish: () => unpublish(false) };
    editorEl.querySelectorAll('[data-editor-action]').forEach(button => {
      button.addEventListener('click', () => ACTIONS[button.dataset.editorAction]());
    });
    // Reintentar tras un 5xx ya fue confirmado y reutiliza la clave; tras un 409 hay que confirmar de nuevo.
    $('[data-editor-retry]').addEventListener('click', () => {
      if (!ed) return;
      if (ed.last === 'draft') saveDraft();
      else if (ed.last === 'unpublish') unpublish(!ed.askAgain);
      else publish(!ed.askAgain);
    });
    $('[data-editor-cancel]').addEventListener('click', cancelEditor);
    $('[data-editor-discard]').addEventListener('click', () => {
      if (!ed || busy) return;
      closeEditor();
      load();
    });
    $('[data-editor-form]').addEventListener('submit', event => event.preventDefault());
    editorEl.addEventListener('cancel', event => { event.preventDefault(); cancelEditor(); });
    $('[data-confirm-ok]').addEventListener('click', () => answer(true));
    $('[data-confirm-cancel]').addEventListener('click', () => answer(false));
    confirmEl.addEventListener('cancel', event => { event.preventDefault(); answer(false); });
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-playbook]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla de guías de venta.'; }
  }
})(globalThis);
