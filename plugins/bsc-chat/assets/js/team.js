(function (root) {
  'use strict';
  // Equipo, horarios y asignación (ADM11). Todo el texto dinámico entra con textContent: ningún dato del servidor se interpreta como HTML.
  const REFRESH_MS = 30000;
  const MAX_WINDOWS = 28;
  const DAYS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
  const DAY_NAMES = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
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
  function duration(seconds) {
    if (seconds < 60) return seconds + ' s';
    const minutes = Math.floor(seconds / 60);
    return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
  }
  // "1 09:00-13:00" → { day: 1, start: '09:00', end: '13:00' }
  function parseWindow(text) {
    const m = /^([1-7]) (\d\d:\d\d)-(\d\d:\d\d)$/.exec(String(text));
    return m ? { day: Number(m[1]), start: m[2], end: m[3] } : null;
  }
  const label = n => (n === 1 ? '1 chat' : n + ' chats');

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const status = text => { $('[data-status]').textContent = text; };
    const dialog = $('[data-dialog]');
    const attempts = new Map();
    let data = null, kept = null, read = null, timer = 0, blocked = false, busy = false, editing = null, opener = null;

    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true; read?.abort(); root.clearTimeout(timer); data = null;
      if (dialog.open) dialog.close();
      dialog.remove();
      $('[data-content]').hidden = true; $('[data-retry]').hidden = true;
      $('[data-members]').replaceChildren();
      status(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para gestionar el equipo fue retirado.');
      return true;
    }
    function summary(member) {
      if (!member.configured) return 'Sin horario';
      if (!member.available) return 'No disponible';
      return member.on_duty ? 'En turno' : 'Fuera de turno';
    }
    function render() {
      $('[data-content]').hidden = false;
      const { settings, members, review } = data;
      // Espera por revisar y el motivo por el que nadie la recibe.
      $('[data-review]').textContent = review.waiting > 0
        ? review.waiting + ' en espera' + (review.oldest_seconds === null ? '' : ' · la más antigua, ' + duration(review.oldest_seconds))
        : 'Nadie espera';
      const minutes = Math.max(1, Math.round(settings.max_wait_seconds / 60));
      const note = $('[data-review-note]');
      if (review.on_duty === 0) {
        note.textContent = 'Nadie está en turno ahora. Las esperas quedan en Por revisar y se avisa a supervisión pasados ' + minutes + ' min.';
        note.hidden = false;
      } else if (!settings.auto_assign && review.waiting > 0) {
        note.textContent = 'El reparto automático está apagado: las esperas se toman a mano y se avisa a supervisión pasados ' + minutes + ' min.';
        note.hidden = false;
      } else {
        note.hidden = true;
      }
      // El formulario de ajustes no se pisa mientras se envía.
      // Tras un fallo al guardar se conservan los valores escritos hasta que se guarden.
      if (!busy) {
        $('[data-auto]').checked = kept ? kept.auto : settings.auto_assign;
        $('[data-wait]').value = kept ? kept.wait : String(minutes);
      }
      $('[data-empty]').hidden = members.length > 0;
      const list = $('[data-members]');
      list.replaceChildren();
      members.forEach(member => {
        const row = node('li', undefined, 'bsc-team__member');
        row.dataset.member = String(member.user_id);
        row.dataset.state = !member.configured ? 'none' : !member.available ? 'off' : member.on_duty ? 'on' : 'out';
        const head = node('div', undefined, 'bsc-team__head');
        head.append(node('strong', member.name), node('span', summary(member), 'bsc-team__state'), node('small', label(member.load)));
        const plan = node('p', undefined, 'bsc-team__plan');
        const windows = member.windows.map(parseWindow).filter(Boolean);
        if (windows.length === 0) plan.textContent = 'Sin tramos de atención';
        windows.forEach(w => plan.append(node('span', DAYS[w.day - 1] + ' ' + w.start + '–' + w.end, 'bsc-team__slot')));
        const edit = node('button', 'Editar horario');
        edit.type = 'button';
        edit.setAttribute('aria-label', 'Editar horario de ' + member.name);
        edit.addEventListener('click', () => openDialog(member, edit));
        row.append(head, plan, edit);
        list.append(row);
      });
    }
    async function load() {
      if (blocked) return;
      read?.abort(); root.clearTimeout(timer);
      const mine = read = new AbortController();
      try {
        const next = await client.request('team', { signal: mine.signal });
        if (mine !== read) return;
        data = next; $('[data-retry]').hidden = true; status(''); render();
      } catch (error) {
        if (error.name === 'AbortError' || mine !== read || deny(error)) return;
        $('[data-retry]').hidden = false;
        status(data ? 'No se pudo actualizar. Se muestran los últimos datos.' : 'No se pudo cargar el equipo.');
      }
      if (!blocked && mine === read) timer = root.setTimeout(tick, REFRESH_MS);
    }
    // Relee cada 30 s, salvo mientras se escribe o hay un diálogo abierto.
    function tick() {
      if (busy || dialog.open) timer = root.setTimeout(tick, REFRESH_MS);
      else load();
    }
    function failure(error, what) {
      if (error.status === 400) return 'No se guardó ' + what + ': revisa los datos.';
      if (error.status === 403) return 'No se guardó ' + what + ': sin permiso para cambiarlo.';
      return 'No se guardó ' + what + ': no se pudo completar. Vuelve a intentar.';
    }

    // Ajustes de reparto.
    async function saveSettings(event) {
      event.preventDefault();
      if (busy || blocked || !data) return;
      const note = $('[data-settings-status]');
      const minutes = Number($('[data-wait]').value);
      if (!Number.isInteger(minutes) || minutes < 1 || minutes > 1440) { note.textContent = 'El tiempo debe ser un número entero de 1 a 1440 minutos.'; return; }
      const body = { auto_assign: $('[data-auto]').checked, max_wait_seconds: minutes * 60 };
      const sig = JSON.stringify(body);
      if (!attempts.has(sig)) attempts.set(sig, uuid());
      busy = true; $('[data-settings-save]').disabled = true; note.textContent = 'Guardando…';
      try {
        await client.request('team/settings', { method: 'POST', body, key: attempts.get(sig) });
        attempts.delete(sig);
        kept = null;
        busy = false;
        await load();
        if (!blocked) note.textContent = 'Reparto guardado.';
      } catch (error) {
        if (error.status === 401 && deny(error)) return;
        note.textContent = failure(error, 'el reparto');
        kept = { auto: body.auto_assign, wait: $('[data-wait]').value };
        busy = false;
        await load();
      } finally {
        busy = false; $('[data-settings-save]').disabled = false;
      }
    }

    // Horario de una persona.
    function windowRow(window) {
      const row = node('div', undefined, 'bsc-team__window');
      row.dataset.window = '';
      const day = document.createElement('select');
      DAY_NAMES.forEach((name, i) => { const o = node('option', name); o.value = String(i + 1); day.append(o); });
      day.value = String(window.day);
      const from = document.createElement('input'); from.type = 'time'; from.value = window.start; from.required = true;
      const to = document.createElement('input'); to.type = 'time'; to.value = window.end; to.required = true;
      const wrap = (text, input) => { const l = node('label'); l.append(document.createTextNode(text + ' '), input); return l; };
      const remove = node('button', 'Quitar');
      remove.type = 'button'; remove.setAttribute('aria-label', 'Quitar tramo');
      remove.addEventListener('click', () => { row.remove(); syncWindows(); $('[data-add]').focus(); });
      row.append(wrap('Día', day), wrap('Desde', from), wrap('Hasta', to), remove);
      return row;
    }
    function syncWindows() {
      const count = dialog.querySelectorAll('[data-window]').length;
      $('[data-add]').disabled = count >= MAX_WINDOWS;
      $('[data-no-windows]').hidden = count > 0;
    }
    function dialogError(text) {
      const box = $('[data-dialog-error]');
      box.textContent = text; box.hidden = text === '';
    }
    function openDialog(member, origin) {
      if (blocked || busy) return;
      editing = member; opener = origin;
      $('[data-dialog-title]').textContent = 'Horario de ' + member.name;
      $('[data-available]').checked = member.available;
      const zone = $('[data-timezone]');
      if (!Array.from(zone.options).some(o => o.value === member.timezone)) { const o = node('option', member.timezone); o.value = member.timezone; zone.append(o); }
      zone.value = member.timezone;
      const box = $('[data-windows]');
      box.replaceChildren();
      member.windows.map(parseWindow).filter(Boolean).forEach(w => box.append(windowRow(w)));
      syncWindows(); dialogError('');
      dialog.showModal();
      $('[data-available]').focus();
    }
    function closeDialog() {
      if (dialog.open) dialog.close();
      const id = editing ? editing.user_id : null;
      const back = opener?.isConnected ? opener : (id ? el.querySelector('[data-member="' + id + '"] button') : null);
      back?.focus();
    }
    function collect() {
      const windows = [];
      const rows = Array.from(dialog.querySelectorAll('[data-window]'));
      for (let i = 0; i < rows.length; i++) {
        const [day, from, to] = [rows[i].querySelector('select'), ...rows[i].querySelectorAll('input')];
        if (!from.value || !to.value) return { error: 'Tramo ' + (i + 1) + ': completa la hora de inicio y la final.' };
        if (to.value <= from.value) return { error: 'Tramo ' + (i + 1) + ': debe terminar después de empezar.' };
        windows.push({ day: Number(day.value), start: from.value, end: to.value, n: i + 1 });
      }
      const sorted = windows.slice().sort((a, b) => a.day - b.day || (a.start < b.start ? -1 : 1));
      for (let i = 1; i < sorted.length; i++) {
        if (sorted[i].day === sorted[i - 1].day && sorted[i].start < sorted[i - 1].end) return { error: 'Los tramos ' + sorted[i - 1].n + ' y ' + sorted[i].n + ' se cruzan.' };
      }
      return { windows: sorted.map(w => w.day + ' ' + w.start + '-' + w.end) };
    }
    async function saveShift(event) {
      event.preventDefault();
      if (busy || blocked || !editing) return;
      const form = collect();
      if (form.error) { dialogError(form.error); return; }
      const body = { user_id: editing.user_id, timezone: $('[data-timezone]').value, available: $('[data-available]').checked, windows: form.windows };
      const sig = JSON.stringify(body);
      if (!attempts.has(sig)) attempts.set(sig, uuid());
      const save = $('[data-save]');
      busy = true; save.disabled = true; dialogError('');
      try {
        await client.request('team/shifts', { method: 'POST', body, key: attempts.get(sig) });
        attempts.delete(sig);
        const name = editing.name, id = editing.user_id;
        busy = false;
        closeDialog();
        await load();
        if (!blocked) { status('Horario de ' + name + ' guardado.'); el.querySelector('[data-member="' + id + '"] button')?.focus(); }
      } catch (error) {
        // Un 403 de escritura es de esta operación; el permiso de lectura lo decide la recarga.
        if (error.status === 401 && deny(error)) return;
        dialogError(failure(error, 'el horario'));
        busy = false;
        await load();
      } finally {
        busy = false; save.disabled = false;
      }
    }

    $('[data-retry]').addEventListener('click', () => { status('Cargando el equipo…'); load(); });
    $('[data-settings-form]').addEventListener('submit', saveSettings);
    $('[data-add]').addEventListener('click', () => {
      const box = $('[data-windows]');
      const last = box.lastElementChild;
      box.append(windowRow({ day: last ? Number(last.querySelector('select').value) : 1, start: '09:00', end: '17:00' }));
      syncWindows();
      box.lastElementChild.querySelector('select').focus();
    });
    $('[data-cancel]').addEventListener('click', closeDialog);
    dialog.addEventListener('cancel', event => { event.preventDefault(); if (!busy) closeDialog(); });
    $('[data-form]').addEventListener('submit', saveShift);
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-team]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla del equipo.'; }
  }
})(globalThis);
