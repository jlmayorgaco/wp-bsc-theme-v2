(function (root) {
  'use strict';
  // Autonomía por intención y canal (ADM02). Todo texto dinámico entra con textContent: ningún dato del servidor se interpreta como HTML.
  // La pantalla no decide el umbral: muestra el motivo que calcula el servidor y desactiva lo que no puede subir.
  const LEVELS = { suggest: 'Sugerencia a la asesora', template: 'Automático con plantilla', drafted: 'Automático redactado' };
  const RANK = { suggest: 0, template: 1, drafted: 2 };
  const INTENTS = {
    greeting: 'Saludo', stock: 'Precio y stock', explore: 'Explorar productos', compare_sizes: 'Comparar tamaños',
    human: 'Pide hablar con una persona', buy: 'Quiere comprar', price_concern: 'Le parece caro', lower_spend: 'Quiere gastar menos',
    pause: 'Pide pausar mensajes', decline_offer: 'Rechaza una oferta', other: 'Otras consultas'
  };
  // Por qué nunca son automáticas (PANEL: salud, reclamos, dinero y lo que no tiene fuente).
  const LOCKED_WHY = {
    human: 'pide una persona', buy: 'dinero', price_concern: 'dinero', lower_spend: 'dinero', decline_offer: 'dinero',
    pause: 'decisión de la clienta', other: 'sin fuente'
  };
  const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
  const REASONS = { manual: 'cambio manual', discard_streak: 'bajó sola por descartes seguidos', low_acceptance: 'bajó sola por aceptación baja' };
  const OUTCOMES = { accepted: 'Aceptada', edited: 'Editada', discarded: 'Descartada' };

  const intentName = intent => INTENTS[intent] || intent;
  const channelName = channel => CHANNELS[channel] || channel;
  const levelName = level => LEVELS[level] || level;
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
    if (Number.isNaN(date.getTime())) return 'Fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  const keyOf = (intent, channel) => intent + ':' + channel;

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const status = text => { $('[data-status]').textContent = text; };
    const dialog = $('[data-dialog]');
    const attempts = new Map();
    // Cambios elegidos y aún no aplicados, por «intención:canal». Sobreviven a recargas y a errores.
    const staged = new Map();
    let data = null, read = null, blocked = false, busy = false, notice = null, context = null;

    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true; read?.abort(); data = null; notice = null;
      if (dialog.open) dialog.close();
      dialog.remove();
      $('[data-content]').hidden = true; $('[data-retry]').hidden = true; $('[data-notice]').hidden = true; $('[data-empty]').hidden = true;
      $('[data-matrix]').replaceChildren();
      status(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar la autonomía fue retirado.');
      return true;
    }
    function find(key) {
      if (!data) return null;
      const [intent, channel] = key.split(':');
      const row = data.intents.find(item => item.intent === intent);
      const cell = row && row.cells.find(item => item.channel === channel);
      return cell ? { row, cell, intent, channel } : null;
    }
    function reasonText(cell) {
      const t = data.thresholds;
      if (cell.raise_blocked === 'insufficient_sample') return 'Sin muestra suficiente: ' + cell.sample + ' de ' + t.min_sample + ' desenlaces en ' + t.window_days + ' días.';
      if (cell.raise_blocked === 'rate_below_threshold') return 'Aceptación ' + cell.rate + ' % por debajo del ' + t.min_rate + ' % exigido.';
      return '';
    }
    // Quita lo elegido que el servidor ya refleja o que dejó de existir.
    function reconcile() {
      Array.from(staged).forEach(([key, level]) => {
        const found = find(key);
        if (!found || found.cell.level === level) staged.delete(key);
      });
    }

    // Rótulos de una celda que cambian al elegir un nivel, sin reconstruirla (así no se pierde el foco del selector).
    function refreshCell(cellEl) {
      const found = find(cellEl.dataset.cell);
      if (!found) return;
      const level = staged.get(cellEl.dataset.cell);
      const pending = level !== undefined;
      cellEl.dataset.pending = pending ? 'yes' : 'no';
      cellEl.querySelector('[data-pending-text]').hidden = !pending;
      cellEl.querySelector('[data-apply]').hidden = !pending;
      cellEl.querySelector('[data-undo]').hidden = !pending;
      cellEl.querySelector('[data-apply]').disabled = busy;
      cellEl.querySelector('select').value = pending ? level : found.cell.level;
    }
    function buildCell(row, cell) {
      const key = keyOf(row.intent, cell.channel);
      const id = 'bsc-autonomy-' + row.intent + '-' + cell.channel;
      const name = intentName(row.intent) + ' en ' + channelName(cell.channel);
      const box = node('div', undefined, 'bsc-autonomy__cell');
      box.dataset.cell = key;
      box.dataset.auto = cell.level === 'suggest' ? 'no' : 'yes';
      const label = node('label', channelName(cell.channel), 'bsc-autonomy__channel');
      label.htmlFor = id;
      const select = node('select');
      select.id = id; select.dataset.role = 'select';
      select.setAttribute('aria-label', 'Nivel de ' + name);
      Object.keys(LEVELS).forEach(level => {
        const option = node('option', LEVELS[level]);
        option.value = level;
        // Subir por encima del nivel vigente exige muestra y aceptación: el servidor lo calcula y aquí no se ofrece.
        option.disabled = RANK[level] > RANK[cell.level] && cell.raise_blocked !== null;
        select.append(option);
      });
      select.addEventListener('change', () => stage(key, select));
      const stat = node('p', undefined, 'bsc-autonomy__stat');
      stat.textContent = cell.sample === 0
        ? 'Sin muestra en ' + data.thresholds.window_days + ' días'
        : 'Aceptación (' + data.thresholds.window_days + ' d): ' + cell.rate + ' % · ' + cell.sample;
      box.append(label, select, stat);
      if (cell.raise_blocked !== null && cell.level !== 'drafted') box.append(node('p', 'No puede subir. ' + reasonText(cell), 'bsc-autonomy__why'));
      const pending = node('p', 'Sin aplicar', 'bsc-autonomy__pending');
      pending.dataset.pendingText = '';
      const actions = node('div', undefined, 'bsc-autonomy__actions');
      const apply = node('button', 'Aplicar');
      apply.type = 'button'; apply.dataset.apply = ''; apply.dataset.role = 'apply';
      apply.className = 'bsc-autonomy__primary';
      apply.setAttribute('aria-label', 'Aplicar cambio de ' + name);
      apply.addEventListener('click', () => applyChange(key, apply));
      const undo = node('button', 'Descartar');
      undo.type = 'button'; undo.dataset.undo = ''; undo.dataset.role = 'undo';
      undo.setAttribute('aria-label', 'Descartar cambio de ' + name);
      undo.addEventListener('click', () => {
        staged.delete(key);
        if (notice && notice.key === key) { notice = null; renderNotice(); }
        refreshCell(box);
        select.focus();
      });
      actions.append(apply, undo);
      box.append(pending, actions);
      refreshCell(box);
      return box;
    }
    function stage(key, select) {
      const found = find(key);
      if (!found) return;
      const level = select.value;
      if (RANK[level] > RANK[found.cell.level] && found.cell.raise_blocked !== null) {
        select.value = staged.get(key) || found.cell.level;
        status('No puede subir ' + intentName(found.intent) + ' en ' + channelName(found.channel) + '. ' + reasonText(found.cell));
        return;
      }
      if (level === found.cell.level) staged.delete(key); else staged.set(key, level);
      if (notice && notice.key === key && notice.level !== level) { notice = null; renderNotice(); }
      status('');
      refreshCell(select.closest('[data-cell]'));
    }

    function render() {
      const active = document.activeElement;
      const was = active && el.contains(active) && active.closest('[data-cell]') ? { key: active.closest('[data-cell]').dataset.cell, role: active.dataset.role } : null;
      const empty = data.intents.length === 0;
      $('[data-empty]').hidden = !empty;
      $('[data-content]').hidden = empty;
      const t = data.thresholds;
      const rules = $('[data-rules]');
      rules.replaceChildren();
      rules.append(node('li', 'Subir exige al menos ' + t.min_sample + ' desenlaces en ' + t.window_days + ' días y ' + t.min_rate + ' % de sugerencias aceptadas tal cual. Las editadas cuentan en contra.'));
      rules.append(node('li', 'Bajar siempre se permite. También baja sola tras una racha de descartes o una aceptación baja, y avisa al equipo.'));
      if (t.sample_every > 0 && t.max_consecutive_auto !== null) {
        rules.append(node('li', 'En automático, 1 de cada ' + t.sample_every + ' turnos pasa por una asesora para seguir midiendo, así que nunca hay más de ' + t.max_consecutive_auto + ' seguidas sin revisión.'));
      }
      const matrix = $('[data-matrix]');
      matrix.replaceChildren();
      const locked = $('[data-locked-list]');
      locked.replaceChildren();
      data.intents.forEach(row => {
        if (!row.allowed) {
          const item = node('li', undefined, 'bsc-autonomy__locked');
          item.dataset.locked = row.intent;
          item.append(node('strong', intentName(row.intent)), node('span', 'Siempre asesora'), node('small', LOCKED_WHY[row.intent] || 'sin fuente'));
          locked.append(item);
          return;
        }
        const item = node('li', undefined, 'bsc-autonomy__row');
        item.dataset.intent = row.intent;
        const cells = node('div', undefined, 'bsc-autonomy__cells');
        row.cells.forEach(cell => cells.append(buildCell(row, cell)));
        item.append(node('h4', intentName(row.intent)), cells);
        matrix.append(item);
      });
      const history = $('[data-history]');
      history.replaceChildren();
      $('[data-history-empty]').hidden = data.history.length > 0;
      data.history.forEach(change => {
        const item = node('li');
        item.append(
          node('time', when(change.at)),
          document.createTextNode(' · ' + intentName(change.intent) + ' · ' + channelName(change.channel) + ': ' + levelName(change.from) + ' → ' + levelName(change.to) + ' · ' + (change.actor_name || 'Sistema') + ' (' + (REASONS[change.reason] || change.reason) + ')')
        );
        history.append(item);
      });
      renderNotice();
      if (was) {
        const cellEl = el.querySelector('[data-cell="' + was.key + '"]');
        const target = cellEl && (cellEl.querySelector('[data-role="' + was.role + '"]:not([hidden])') || cellEl.querySelector('select'));
        target?.focus();
      }
    }

    function noticeText(n) {
      const found = find(n.key);
      const name = found ? intentName(found.intent) + ' en ' + channelName(found.channel) : n.key;
      if (n.kind === 'conflict') {
        const now = found ? ' Ahora está en ' + levelName(found.cell.level) + '.' : '';
        const why = found && RANK[n.level] > RANK[found.cell.level] && found.cell.raise_blocked !== null ? ' Ya no puede subir: ' + reasonText(found.cell) : '';
        return name + ' cambió mientras decidías.' + now + ' Tu cambio: ' + levelName(n.level) + '.' + why;
      }
      const head = 'No se aplicó el cambio de ' + name + ' a ' + levelName(n.level) + ': ';
      if (n.kind === 'forbidden') return head + 'sin permiso para cambiar la autonomía. Tu elección sigue aquí.';
      if (n.kind === 'invalid') return head + 'el servidor lo rechazó. Revisa la elección.';
      return head + 'no se pudo completar. Tu elección sigue aquí.';
    }
    function renderNotice() {
      const box = $('[data-notice]');
      box.hidden = notice === null;
      if (notice === null) return;
      $('[data-notice-text]').textContent = noticeText(notice);
      const found = find(notice.key);
      const stale = notice.kind === 'conflict' && found && RANK[notice.level] > RANK[found.cell.level] && found.cell.raise_blocked !== null;
      const retry = $('[data-notice-retry]');
      retry.hidden = notice.kind === 'invalid' || stale;
      retry.textContent = notice.kind === 'conflict' ? 'Aplicar sobre la versión actual' : 'Reintentar';
      retry.disabled = busy;
    }

    async function load() {
      if (blocked) return;
      read?.abort();
      const mine = read = new AbortController();
      try {
        const next = await client.request('autonomy', { signal: mine.signal });
        if (mine !== read) return;
        data = next; reconcile(); $('[data-retry]').hidden = true; status(''); render();
      } catch (error) {
        if (error.name === 'AbortError' || mine !== read || deny(error)) return;
        $('[data-retry]').hidden = false;
        status(data ? 'No se pudo actualizar. Se muestran los últimos datos.' : 'No se pudo cargar la autonomía.');
      }
    }
    function setBusy(value) {
      busy = value;
      el.querySelectorAll('[data-apply], [data-notice-retry]').forEach(button => { button.disabled = value; });
    }

    function applyChange(key, origin) {
      if (busy || blocked) return;
      const found = find(key), level = staged.get(key);
      if (!found || level === undefined) return;
      if (RANK[level] > RANK[found.cell.level]) {
        if (found.cell.raise_blocked !== null) { status('No puede subir. ' + reasonText(found.cell)); return; }
        openDialog(key, level, origin);
        return;
      }
      submit(key, level, false);
    }
    async function submit(key, level, confirmed) {
      const found = find(key);
      if (!found || busy || blocked) return;
      const body = { intent: found.intent, channel: found.channel, level, version: found.cell.version, confirmed };
      const sig = JSON.stringify(body);
      if (!attempts.has(sig)) attempts.set(sig, uuid());
      setBusy(true); status('Aplicando el cambio…');
      try {
        const next = await client.request('autonomy/levels', { method: 'POST', body, key: attempts.get(sig) });
        attempts.delete(sig); staged.delete(key); notice = null; data = next;
        reconcile(); setBusy(false); render();
        status(intentName(found.intent) + ' en ' + channelName(found.channel) + ': ahora ' + levelName(level) + '. Surte efecto desde el siguiente turno.');
        el.querySelector('[data-cell="' + key + '"] select')?.focus();
      } catch (error) {
        setBusy(false);
        if (error.status === 401 && deny(error)) return;
        if (error.status === 409) {
          // Otro cambio se adelantó. Se relee y se conserva lo elegido para reaplicarlo sobre la versión vigente.
          attempts.delete(sig);
          notice = { kind: 'conflict', key, level };
          await load();
          if (!blocked) { status(''); renderNotice(); }
          return;
        }
        notice = { kind: error.status === 403 ? 'forbidden' : error.status === 400 ? 'invalid' : 'error', key, level, confirmed };
        status('');
        renderNotice();
        // Un 403 de escritura es de esta operación: la recarga decide si el permiso de lectura también se retiró.
        if (error.status === 403) { await load(); if (!blocked) renderNotice(); }
      } finally {
        if (!blocked) setBusy(false);
      }
    }

    // Subir: tres ejemplos recientes y una confirmación explícita.
    function closeDialog() {
      if (dialog.open) dialog.close();
      const origin = context && context.origin;
      const key = context && context.key;
      context = null;
      const back = origin && origin.isConnected && !origin.hidden ? origin : el.querySelector('[data-cell="' + key + '"] select');
      back?.focus();
    }
    function openDialog(key, level, origin) {
      const found = find(key);
      context = { key, level, origin, intent: found.intent, channel: found.channel };
      $('[data-dialog-title]').textContent = 'Subir ' + intentName(found.intent) + ' en ' + channelName(found.channel) + ' a ' + levelName(level);
      $('[data-examples]').replaceChildren();
      $('[data-confirm]').disabled = true;
      $('[data-examples-error]').hidden = true;
      $('[data-examples-retry]').hidden = true;
      dialog.showModal();
      $('[data-cancel]').focus();
      loadExamples();
    }
    async function loadExamples() {
      const mine = context;
      if (!mine) return;
      $('[data-examples-status]').textContent = 'Cargando ejemplos…';
      $('[data-examples-error]').hidden = true;
      $('[data-examples-retry]').hidden = true;
      try {
        const result = await client.request('autonomy/examples', { query: { intent: mine.intent, via: mine.channel } });
        if (context !== mine) return;
        const list = $('[data-examples]');
        list.replaceChildren();
        result.examples.forEach(example => {
          const item = node('li');
          item.append(node('span', example.text), node('small', (OUTCOMES[example.outcome] || 'Aceptada') + ' · ' + when(example.at)));
          list.append(item);
        });
        if (result.examples.length === 0) {
          $('[data-examples-status]').textContent = 'No hay ejemplos recientes que revisar. No se puede subir sin verlos.';
          return;
        }
        $('[data-examples-status]').textContent = '';
        $('[data-confirm]').disabled = false;
      } catch (error) {
        if (context !== mine) return;
        if (deny(error)) return;
        $('[data-examples-status]').textContent = '';
        $('[data-examples-error]').hidden = false;
        $('[data-examples-retry]').hidden = false;
      }
    }

    $('[data-retry]').addEventListener('click', () => { status('Cargando la autonomía…'); load(); });
    $('[data-notice-discard]').addEventListener('click', () => {
      if (!notice) return;
      const key = notice.key;
      staged.delete(key); notice = null;
      render();
      el.querySelector('[data-cell="' + key + '"] select')?.focus();
    });
    $('[data-notice-retry]').addEventListener('click', () => {
      if (!notice || busy) return;
      const n = notice;
      if (n.kind !== 'conflict' && n.confirmed) submit(n.key, n.level, true);
      else applyChange(n.key, $('[data-notice-retry]'));
    });
    $('[data-cancel]').addEventListener('click', closeDialog);
    $('[data-examples-retry]').addEventListener('click', loadExamples);
    dialog.addEventListener('cancel', event => { event.preventDefault(); closeDialog(); });
    $('[data-form]').addEventListener('submit', event => {
      event.preventDefault();
      if (!context || $('[data-confirm]').disabled) return;
      const { key, level } = context;
      closeDialog();
      submit(key, level, true);
    });
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-autonomy]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla de autonomía.'; }
  }
})(globalThis);
