(function (root) {
  'use strict';
  // Conocimiento del asistente y preguntas sin respuesta (ADM03). Todo texto dinámico entra con textContent o .value:
  // ningún dato del servidor se interpreta como HTML. Una acción solo se aplica al confirmarla; un fallo conserva lo escrito.
  const TOPICS = { envios: 'Envíos', devoluciones: 'Devoluciones', bubble_points: 'Bubble Points', pagos: 'Pagos', talleres: 'Talleres', producto: 'Producto' };
  const GAP_STATES = { open: 'Abierta', resolved: 'Resuelta', dismissed: 'Descartada' };
  const PAGE = 25;

  const topicName = topic => TOPICS[topic] || topic;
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
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  // Día de hoy en Colombia (AAAA-MM-DD): la vigencia se compara por día completo.
  const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());
  const clip = (text, size) => (text.length > size ? text.slice(0, size - 1) + '…' : text);

  function validity(entry) {
    if (entry.valid_from && entry.valid_until) return 'Vigente del ' + entry.valid_from + ' al ' + entry.valid_until;
    if (entry.valid_from) return 'Vigente desde ' + entry.valid_from;
    if (entry.valid_until) return 'Vigente hasta ' + entry.valid_until;
    return 'Sin vencimiento';
  }
  function freshness(entry) {
    if (entry.status !== 'published') return '';
    const day = today();
    if (entry.valid_until && entry.valid_until < day) return 'Vencida';
    if (entry.valid_from && entry.valid_from > day) return 'Aún no vigente';
    return '';
  }

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    const editorEl = $('[data-editor]');
    const confirmEl = $('[data-confirm-dialog]');
    const attempts = new Map();
    // Entradas vistas por identificador: dan nombre a las preguntas enlazadas aunque el filtro las oculte.
    const known = new Map();
    const lists = {
      entries: { items: [], next: null, abort: null, loaded: false },
      gaps: { items: [], next: null, abort: null, loaded: false }
    };
    let blocked = false, busy = false, notice = null, ed = null, asking = null, probing = null;

    // Quita todo y explica por qué: sesión vencida o permiso de lectura retirado.
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      lists.entries.abort?.abort(); lists.gaps.abort?.abort(); probing?.abort();
      asking?.resolve(false); asking = null;
      if (confirmEl.open) confirmEl.close();
      const text = error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar el conocimiento fue retirado.';
      $('[data-main]').hidden = true;
      $('[data-notice]').hidden = true;
      $('[data-entries]').replaceChildren(); $('[data-gaps]').replaceChildren();
      say(text);
      if (ed !== null && editorEl.open) {
        // Con texto escrito no se destruye el editor: queda en solo lectura para copiarlo. Cancelar lo cierra.
        editorEl.querySelectorAll('input, textarea').forEach(input => { input.readOnly = true; });
        editorEl.querySelectorAll('select, [data-editor-action], [data-editor-retry], [data-editor-discard]').forEach(control => { control.disabled = true; });
        editorNotice(text + ' Tu texto sigue aquí para copiarlo; no se puede guardar.');
        $('[data-editor-retry]').hidden = true; $('[data-editor-discard]').hidden = true;
        return true;
      }
      if (editorEl.open) editorEl.close();
      editorEl.remove(); confirmEl.remove();
      return true;
    }

    // Avisos de la página (acciones de la lista).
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
      el.querySelectorAll('[data-editor-action], [data-editor-retry], [data-notice-retry], [data-delete], [data-dismiss]').forEach(button => { button.disabled = value; });
    }

    // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no duplica la escritura.
    // Una creación (`holder`) fija su clave en el primer intento y la conserva mientras no haya respuesta, aunque la persona edite
    // el texto: si el servidor ya había guardado, el reintento devuelve lo guardado en vez de duplicar.
    async function send(path, method, body, holder) {
      const sig = holder ? null : method + ' ' + path + ' ' + JSON.stringify(body);
      // Reenviar con una clave retenida y otro cuerpo: el servidor responde 409 (idempotencia), no el tope de entradas.
      const text = JSON.stringify(body);
      const changed = holder !== undefined && holder !== null && !!holder.key && holder.sent !== text;
      if (holder) {
        if (!holder.key) { holder.key = uuid(); holder.sent = text; }
      } else if (!attempts.has(sig)) attempts.set(sig, uuid());
      const key = holder ? holder.key : attempts.get(sig);
      const settle = () => { if (holder) holder.key = null; else attempts.delete(sig); };
      try {
        const result = await client.request(path, { method, body, key });
        settle();
        return result;
      } catch (error) {
        error.keyConflict = error.status === 409 && changed;
        // El conflicto de clave conserva la clave: solo el botón explícito la libera.
        if (error.status && error.status < 500 && !error.keyConflict) settle();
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

    // ---- Lista de entradas ----
    function entryRow(entry) {
      const item = node('li', undefined, 'bsc-knowledge__item');
      item.dataset.entry = String(entry.id);
      const head = node('div', undefined, 'bsc-knowledge__head');
      const badge = node('span', entry.status === 'published' ? 'Publicada' : 'Borrador', 'bsc-knowledge__badge');
      badge.dataset.kind = entry.status;
      head.append(node('h4', entry.title), badge);
      const fresh = freshness(entry);
      if (fresh) { const warn = node('span', fresh, 'bsc-knowledge__badge'); warn.dataset.kind = 'warn'; head.append(warn); }
      const meta = [topicName(entry.topic), entry.source ? 'Fuente: ' + entry.source : 'Sin fuente', validity(entry), 'Actualizada ' + when(entry.updated_at)].join(' · ');
      const actions = node('div', undefined, 'bsc-knowledge__actions');
      const edit = node('button', 'Editar');
      edit.type = 'button'; edit.dataset.edit = '';
      edit.setAttribute('aria-label', 'Editar «' + entry.title + '»');
      edit.addEventListener('click', () => openEditor({ entry, origin: edit }));
      actions.append(edit);
      if (entry.status === 'draft') {
        const del = node('button', 'Borrar');
        del.type = 'button'; del.dataset.delete = '';
        del.setAttribute('aria-label', 'Borrar borrador «' + entry.title + '»');
        del.addEventListener('click', () => removeEntry(entry));
        actions.append(del);
      }
      item.append(head, node('p', meta, 'bsc-knowledge__meta'), node('p', clip(entry.body, 180), 'bsc-knowledge__snippet'), actions);
      return item;
    }
    function renderEntries() {
      const list = lists.entries;
      $('[data-entries]').replaceChildren(...list.items.map(entryRow));
      $('[data-entries-empty]').hidden = !(list.loaded && list.items.length === 0);
      $('[data-entries-more]').hidden = list.next === null;
    }

    // ---- Lista de preguntas ----
    const gapFor = entryId => lists.gaps.items.find(gap => gap.entry_id === entryId && gap.state === 'open') || null;
    const hasEntry = gap => gap.entry_id !== null && gap.entry_id !== undefined;
    function linked(gap) {
      const entry = known.get(gap.entry_id);
      const name = entry ? '«' + entry.title + '»' : 'n.º ' + gap.entry_id;
      if (gap.state === 'resolved') return 'Resuelta con la entrada ' + name;
      return (entry && entry.status === 'draft' ? 'Borrador enlazado: ' : 'Entrada enlazada: ') + name;
    }
    function gapRow(gap) {
      const item = node('li', undefined, 'bsc-knowledge__item');
      item.dataset.gap = String(gap.id);
      const head = node('div', undefined, 'bsc-knowledge__head');
      const badge = node('span', GAP_STATES[gap.state] || gap.state, 'bsc-knowledge__badge');
      badge.dataset.kind = gap.state;
      // Solo lo que el contrato declara: la pregunta ya viene redactada y no se pinta nada más del servidor.
      head.append(node('p', gap.sample, 'bsc-knowledge__sample'), badge);
      const parts = [gap.hits + (gap.hits === 1 ? ' vez' : ' veces'), 'Última vez ' + when(gap.last_seen)];
      if (gap.topic) parts.push('Tema: ' + topicName(gap.topic));
      item.append(head, node('p', parts.join(' · '), 'bsc-knowledge__meta'));
      if (hasEntry(gap)) item.append(node('p', linked(gap), 'bsc-knowledge__meta'));
      const actions = node('div', undefined, 'bsc-knowledge__actions');
      const name = clip(gap.sample, 60);
      if (hasEntry(gap)) {
        const open = node('button', 'Abrir entrada');
        open.type = 'button';
        open.setAttribute('aria-label', 'Abrir entrada enlazada a la pregunta: ' + name);
        open.addEventListener('click', () => openLinked(gap, open));
        actions.append(open);
      } else if (gap.state === 'open') {
        const create = node('button', 'Crear entrada');
        create.type = 'button'; create.className = 'bsc-knowledge__primary';
        create.setAttribute('aria-label', 'Crear entrada desde la pregunta: ' + name);
        create.addEventListener('click', () => openEditor({ gap, origin: create }));
        actions.append(create);
      }
      if (gap.state === 'open') {
        const dismiss = node('button', 'Descartar');
        dismiss.type = 'button'; dismiss.dataset.dismiss = '';
        dismiss.setAttribute('aria-label', 'Descartar la pregunta: ' + name);
        dismiss.addEventListener('click', () => dismissGap(gap));
        actions.append(dismiss);
      }
      if (actions.children.length) item.append(actions);
      return item;
    }
    function renderGaps() {
      const list = lists.gaps;
      $('[data-gaps]').replaceChildren(...list.items.map(gapRow));
      $('[data-gaps-empty]').hidden = !(list.loaded && list.items.length === 0);
      $('[data-gaps-more]').hidden = list.next === null;
    }

    // ---- Lectura ----
    async function load(kind, more) {
      if (blocked) return;
      const list = lists[kind];
      list.abort?.abort();
      const mine = list.abort = new AbortController();
      const statusEl = $('[data-' + kind + '-status]');
      const retry = $('[data-' + kind + '-retry]');
      if (!list.loaded) statusEl.textContent = kind === 'entries' ? 'Cargando las entradas…' : 'Cargando las preguntas…';
      const query = { limit: PAGE, cursor: more ? list.next : undefined };
      if (kind === 'entries') { query.stage = $('[data-filter-stage]').value; query.topic = $('[data-filter-topic]').value; }
      else query.gap_state = $('[data-filter-gap]').value;
      try {
        const page = await client.request(kind === 'entries' ? 'knowledge' : 'knowledge/unanswered', { query, signal: mine.signal });
        if (mine !== list.abort) return;
        list.items = more ? list.items.concat(page.items) : page.items;
        list.next = page.next_cursor;
        list.loaded = true;
        retry.hidden = true; statusEl.textContent = '';
        if (kind === 'entries') { list.items.forEach(entry => known.set(entry.id, entry)); renderEntries(); renderGaps(); }
        else renderGaps();
      } catch (error) {
        if (error.name === 'AbortError' || mine !== list.abort || deny(error)) return;
        retry.hidden = false;
        statusEl.textContent = list.loaded ? 'No se pudo actualizar. Se muestran los últimos datos.' : (kind === 'entries' ? 'No se pudo cargar las entradas.' : 'No se pudieron cargar las preguntas.');
      }
    }
    const reload = () => Promise.all([load('entries', false), load('gaps', false)]);

    // ---- Editor ----
    const fieldEl = name => $('[data-field="' + name + '"]');
    function values() {
      return {
        topic: fieldEl('topic').value,
        title: fieldEl('title').value.trim(),
        body: fieldEl('body').value.trim(),
        source: fieldEl('source').value.trim(),
        valid_from: fieldEl('valid_from').value,
        valid_until: fieldEl('valid_until').value
      };
    }
    const dirty = () => ed !== null && JSON.stringify(values()) !== ed.initial;
    function editorNotice(text, options = {}) {
      $('[data-editor-notice-text]').textContent = text;
      $('[data-editor-retry]').hidden = !options.retry;
      $('[data-editor-retry]').textContent = options.retryLabel || 'Reintentar';
      $('[data-editor-discard]').hidden = !options.discard;
      const current = options.current;
      $('[data-current]').hidden = !current;
      if (current) {
        $('[data-current-title]').textContent = current.title;
        $('[data-current-body]').textContent = current.body;
        $('[data-current-source]').textContent = current.source || 'Sin fuente';
      }
      $('[data-editor-notice]').hidden = false;
    }
    function clearEditorNotice() {
      $('[data-editor-notice]').hidden = true;
      $('[data-editor-notice-text]').textContent = '';
      editorEl.querySelectorAll('[aria-invalid]').forEach(input => input.removeAttribute('aria-invalid'));
    }
    function invalid(name, text) {
      editorNotice(text);
      const input = fieldEl(name);
      input.setAttribute('aria-invalid', 'true');
      input.focus();
    }
    function openEditor({ entry, gap, origin }) {
      if (blocked || ed) return;
      const linkedGap = gap || (entry ? gapFor(entry.id) : null);
      ed = { entry: entry || null, id: entry ? entry.id : null, version: entry ? entry.version : null, gap: linkedGap ? linkedGap.id : null, origin, last: 'draft', askAgain: false, initial: '' };
      $('[data-editor-title]').textContent = entry ? 'Editar entrada' : 'Nueva entrada';
      $('[data-origin]').hidden = !linkedGap;
      $('[data-origin-text]').textContent = linkedGap ? linkedGap.sample : '';
      fieldEl('topic').value = entry ? entry.topic : (linkedGap && TOPICS[linkedGap.topic] ? linkedGap.topic : 'envios');
      fieldEl('title').value = entry ? entry.title : '';
      fieldEl('body').value = entry ? entry.body : '';
      fieldEl('source').value = entry ? entry.source : '';
      fieldEl('valid_from').value = entry && entry.valid_from ? entry.valid_from : '';
      fieldEl('valid_until').value = entry && entry.valid_until ? entry.valid_until : '';
      ed.initial = JSON.stringify(values());
      clearEditorNotice();
      const published = ed.entry !== null && ed.entry.status === 'published';
      editorEl.querySelector('[data-editor-action="draft"]').hidden = published;
      editorEl.querySelector('[data-editor-action="publish"]').hidden = published;
      editorEl.querySelector('[data-editor-action="save_published"]').hidden = !published;
      editorEl.querySelector('[data-editor-action="unpublish"]').hidden = !published;
      editorEl.showModal();
      fieldEl('title').focus();
    }
    async function openLinked(gap, origin) {
      const open = entry => openEditor({ entry, gap: gap.state === 'open' ? gap : null, origin });
      const cached = known.get(gap.entry_id);
      if (cached) { open(cached); return; }
      try {
        const entry = await client.request('knowledge/' + gap.entry_id);
        known.set(entry.id, entry);
        open(entry);
      } catch (error) {
        if (deny(error)) return;
        showNotice(error.status === 404 ? 'La entrada enlazada ya no existe.' : 'No se pudo abrir la entrada enlazada. Inténtalo de nuevo.');
        if (error.status === 404) reload();
      }
    }
    function closeEditor() {
      const origin = ed && ed.origin;
      ed = null;
      if (editorEl.open) editorEl.close();
      if (blocked) { editorEl.remove(); confirmEl.remove(); return; }
      if (origin && origin.isConnected && !origin.hidden) origin.focus();
      else $('[data-new]').focus();
    }
    async function cancelEditor() {
      if (!ed || busy) return;
      if (dirty() && !(await ask('Descartar lo escrito', 'Lo que escribiste en esta entrada no se ha guardado y se perderá.'))) return;
      closeEditor();
    }

    function confirmText(target, title) {
      const published = ed.entry !== null && ed.entry.status === 'published';
      if (published && target === 'draft') return ['Pasar «' + title + '» a borrador', 'El asistente dejará de usar esta respuesta hasta que la publiques de nuevo.'];
      if (published) return ['Guardar los cambios de «' + title + '»', 'Los cambios se publican de inmediato: el asistente usará el texto nuevo.'];
      return ['Publicar «' + title + '»', 'Desde ahora el asistente podrá usar esta respuesta citando su fuente. Puedes volver a pasarla a borrador.'];
    }
    async function saveEntry(target, skipAsk) {
      if (!ed || busy || blocked) return;
      const v = values();
      clearEditorNotice();
      if (v.title === '') return invalid('title', 'Escribe un título.');
      if (v.body === '') return invalid('body', 'Escribe la respuesta.');
      if (target === 'published' && v.source === '') return invalid('source', 'Para publicar indica la fuente de esta respuesta.');
      if (v.valid_from && v.valid_until && v.valid_until < v.valid_from) return invalid('valid_until', 'La fecha final no puede ser anterior a la inicial.');
      const mine = ed;
      mine.last = target; mine.askAgain = false;
      // Publicar, cambiar lo publicado o despublicarlo afecta lo que el asistente dice: solo ocurre al confirmar.
      const affects = target === 'published' || (mine.entry !== null && mine.entry.status === 'published');
      if (affects && !skipAsk) {
        const [title, text] = confirmText(target, v.title);
        if (!(await ask(title, text)) || ed !== mine) return;
      }
      if (busy) return;
      const body = { ...v, status: target };
      if (mine.gap !== null) body.gap = mine.gap;
      if (mine.id !== null) body.version = mine.version;
      setBusy(true); say('Guardando…');
      try {
        const saved = await send(mine.id === null ? 'knowledge' : 'knowledge/' + mine.id, 'POST', body, mine.id === null ? mine : null);
        known.set(saved.id, saved);
        setBusy(false);
        ed = null;
        if (editorEl.open) editorEl.close();
        clearNotice();
        say(target === 'published' ? 'Entrada publicada.' : 'Borrador guardado.');
        await reload();
        const row = el.querySelector('[data-entry="' + saved.id + '"] [data-edit]');
        const back = mine.origin && mine.origin.isConnected && !mine.origin.hidden ? mine.origin : row;
        (back || $('[data-new]')).focus();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        await failSave(mine, error);
      }
    }
    // Un fallo no cierra el editor: lo escrito sigue en los campos.
    async function failSave(mine, error) {
      if (ed !== mine) return;
      if (error.status === 409 && mine.id === null && error.keyConflict) {
        mine.keyConflict = true;
        return editorNotice('Un intento anterior pudo haberse guardado con otro texto. Revisa la lista antes de guardar de nuevo. Tu texto sigue aquí.', { retry: true, retryLabel: 'Guardar como nuevo intento' });
      }
      if (error.status === 409 && mine.id === null) return editorNotice('El equipo llegó al máximo de 500 entradas. Borra borradores que ya no uses y vuelve a intentarlo. Tu texto sigue aquí.');
      if (error.status === 409) {
        try {
          const current = await client.request('knowledge/' + mine.id);
          known.set(current.id, current);
          if (ed !== mine) return;
          mine.version = current.version; mine.askAgain = true;
          return editorNotice('Otra persona guardó antes que tú. Tu texto sigue aquí; la versión guardada está abajo.', { retry: true, retryLabel: 'Guardar sobre la versión actual', discard: true, current });
        } catch (inner) {
          if (inner.status === 401 && deny(inner)) return;
          if (inner.status === 404) return editorNotice('Esta entrada ya no existe. Tu texto sigue aquí.', { discard: true });
          return editorNotice('No se pudo guardar. Tu texto sigue aquí.', { retry: true });
        }
      }
      if (error.status === 404) return editorNotice(mine.gap !== null ? 'La entrada o la pregunta de origen ya no existe. Tu texto sigue aquí.' : 'Esta entrada ya no existe. Tu texto sigue aquí.', { discard: true });
      if (error.status === 403) return editorNotice('Sin permiso para guardar: tu permiso cambió. Tu texto sigue aquí.');
      if (error.status === 400) return editorNotice('El servidor rechazó el cambio. El texto es plano: no se admiten etiquetas ni marcas HTML, y publicar exige fuente. Tu texto sigue aquí.');
      return editorNotice('No se pudo guardar. Tu texto sigue aquí.', { retry: true });
    }

    // ---- Acciones de la lista ----
    async function removeEntry(entry, confirmed) {
      if (busy || blocked) return;
      if (!confirmed && !(await ask('Borrar «' + entry.title + '»', 'Se borra este borrador. Las preguntas enlazadas a él quedan sin enlace y conservan su estado.'))) return;
      clearNotice(); setBusy(true); say('Borrando…');
      try {
        await send('knowledge/' + entry.id, 'DELETE', { version: entry.version });
        known.delete(entry.id);
        setBusy(false);
        say('Borrador borrado.');
        await reload();
        $('[data-new]').focus();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        if (error.status === 409) showNotice('La entrada cambió o ya está publicada, así que no se borró. La lista ya se actualizó.');
        else if (error.status === 404) showNotice('La entrada ya no existe.');
        else if (error.status === 403) showNotice('Sin permiso para borrar entradas.');
        else showNotice('No se pudo borrar «' + entry.title + '». No cambió nada.', () => removeEntry(entry, true));
        if (error.status === 409 || error.status === 404) await reload();
      }
    }
    async function dismissGap(gap, confirmed) {
      if (busy || blocked) return;
      if (!confirmed && !(await ask('Descartar la pregunta', '«' + gap.sample + '» deja de aparecer entre las abiertas. Si vuelve a llegar, seguirá descartada y solo sumará al conteo.'))) return;
      clearNotice(); setBusy(true); say('Descartando…');
      try {
        await send('knowledge/unanswered/' + gap.id, 'POST', { state: 'dismissed' });
        setBusy(false);
        say('Pregunta descartada.');
        await load('gaps', false);
        $('[data-tab="gaps"]').focus();
      } catch (error) {
        setBusy(false); say('');
        if (error.status === 401 && deny(error)) return;
        if (error.status === 404) { showNotice('La pregunta ya no existe.'); await load('gaps', false); }
        else if (error.status === 403) showNotice('Sin permiso para descartar preguntas.');
        else showNotice('No se pudo descartar la pregunta. No cambió nada.', () => dismissGap(gap, true));
      }
    }

    // ---- «Pregúntale» ----
    async function probe() {
      const question = $('[data-ask]').value.trim();
      const out = $('[data-ask-result]');
      out.replaceChildren();
      if (question === '') { out.append(node('p', 'Escribe una pregunta para probar.')); return; }
      probing?.abort();
      const mine = probing = new AbortController();
      out.append(node('p', 'Probando…'));
      try {
        const result = await client.request('knowledge/answer', { query: { question }, signal: mine.signal });
        if (mine !== probing) return;
        out.replaceChildren();
        if (!result.found || !result.entry) {
          out.append(node('p', 'Sin respuesta aprobada. El asistente pasaría la conversación a una persona.'));
          return;
        }
        const entry = result.entry;
        out.append(
          node('p', 'El asistente respondería con «' + entry.title + '» (' + topicName(entry.topic) + '):', 'bsc-knowledge__found'),
          node('p', entry.text, 'bsc-knowledge__answer'),
          node('p', 'Fuente: ' + entry.source + (entry.valid_until ? ' · Vigente hasta ' + entry.valid_until : '') + ' · Coincidencia: ' + Math.round(result.confidence * 100) + ' %', 'bsc-knowledge__meta')
        );
      } catch (error) {
        if (error.name === 'AbortError' || mine !== probing || deny(error)) return;
        out.replaceChildren(node('p', 'No se pudo probar la pregunta. Inténtalo de nuevo.'));
      }
    }

    // ---- Pestañas ----
    const tabs = Array.from(el.querySelectorAll('[role="tab"]'));
    function activate(name, focus) {
      tabs.forEach(tab => {
        const on = tab.dataset.tab === name;
        tab.setAttribute('aria-selected', on ? 'true' : 'false');
        tab.tabIndex = on ? 0 : -1;
        if (on && focus) tab.focus();
      });
      el.querySelectorAll('[data-panel]').forEach(panel => { panel.hidden = panel.dataset.panel !== name; });
    }
    tabs.forEach((tab, index) => {
      tab.addEventListener('click', () => activate(tab.dataset.tab, false));
      tab.addEventListener('keydown', event => {
        const last = tabs.length - 1;
        const to = { ArrowRight: index === last ? 0 : index + 1, ArrowLeft: index === 0 ? last : index - 1, Home: 0, End: last }[event.key];
        if (to === undefined) return;
        event.preventDefault();
        activate(tabs[to].dataset.tab, true);
      });
    });

    // ---- Eventos ----
    $('[data-new]').addEventListener('click', event => openEditor({ origin: event.currentTarget }));
    $('[data-filter-stage]').addEventListener('change', () => load('entries', false));
    $('[data-filter-topic]').addEventListener('change', () => load('entries', false));
    $('[data-filter-gap]').addEventListener('change', () => load('gaps', false));
    $('[data-entries-retry]').addEventListener('click', () => load('entries', false));
    $('[data-gaps-retry]').addEventListener('click', () => load('gaps', false));
    $('[data-entries-more]').addEventListener('click', () => load('entries', true));
    $('[data-gaps-more]').addEventListener('click', () => load('gaps', true));
    $('[data-ask-send]').addEventListener('click', probe);
    $('[data-ask]').addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); probe(); } });
    $('[data-notice-close]').addEventListener('click', clearNotice);
    $('[data-notice-retry]').addEventListener('click', () => {
      if (!notice || !notice.retry || busy) return;
      const retry = notice.retry;
      clearNotice();
      retry();
    });
    const TARGET = { draft: 'draft', publish: 'published', save_published: 'published', unpublish: 'draft' };
    editorEl.querySelectorAll('[data-editor-action]').forEach(button => {
      button.addEventListener('click', () => saveEntry(TARGET[button.dataset.editorAction], false));
    });
    // Reintentar tras un 5xx ya fue confirmado y reutiliza la clave; tras un 409 hay que confirmar de nuevo.
    $('[data-editor-retry]').addEventListener('click', () => {
      if (!ed) return;
      if (ed.keyConflict) {
        // No reenvía: libera la clave y recarga la lista para ver si la primera redacción llegó a guardarse.
        ed.keyConflict = false; ed.key = null; ed.sent = null;
        clearEditorNotice();
        say('Lista actualizada. Si tu primera redacción ya aparece, no la dupliques; si no, guarda de nuevo.');
        reload();
        return;
      }
      saveEntry(ed.last, !ed.askAgain);
    });
    $('[data-editor-cancel]').addEventListener('click', cancelEditor);
    $('[data-editor-discard]').addEventListener('click', () => {
      if (!ed || busy) return;
      closeEditor();
      load('entries', false);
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
    reload();
  }
  const el = document.querySelector('[data-bsc-knowledge]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla de conocimiento.'; }
  }
})(globalThis);
