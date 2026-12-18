(function (root) {
  'use strict';
  const purposes = { payment: 'Confirmación de compra', shipping: 'Guía de envío', cart: 'Carrito pendiente', replenish: 'Reposición', review: 'Solicitud de opinión' };
  const states = { scheduled: 'Programado', held: 'Pausado', blocked: 'Bloqueado', sent: 'Enviado', cancelled: 'Cancelado', failed: 'Fallido', uncertain: 'En conciliación' };
  const reasons = { allowed: 'Pendiente de envío', draft: 'Borrador', permission_missing: 'Sin autorización vigente', evidence_missing: 'Falta evidencia', attention_pending: 'Atención humana o incidencia', commerce_changed: 'Compra o disponibilidad cambió', channel_blocked: 'Canal u horario restringido', weekly_limit: 'Límite semanal alcanzado', rule_disabled: 'Regla deshabilitada', cancelled_by_operator: 'Cancelado por operador', instagram_commercial_disabled: 'Promoción de Instagram deshabilitada' };
  function node(tag, value) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    return el;
  }
  function key() {
    const b = root.crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
    return [h.slice(0, 8), h.slice(8, 12), h.slice(12, 16), h.slice(16, 20), h.slice(20)].join('-');
  }
  function demo() {
    let rules = { version: 1, cart_enabled: true, delay_minutes: 60, max_per_cart: 1, template_name: 'seguimiento_carrito' };
    const items = [
      ['payment', 'sent', 'allowed'], ['cart', 'held', 'attention_pending'],
      ['cart', 'blocked', 'permission_missing'], ['shipping', 'scheduled', 'allowed'],
      ['shipping', 'sent', 'allowed'], ['cart', 'cancelled', 'commerce_changed']
    ].map(([purpose, status, reason], i) => ({ id: '00000000-0000-4000-8000-00000000000' + i, thread_id: '00000000-0000-4000-8000-00000000000' + i, channel: i === 1 || i === 3 ? 'instagram' : 'whatsapp', purpose, status, reason, due_at: '2026-01-15T15:' + (26 + i) + ':00Z', version: 1 }));
    return { async request(path, options = {}) {
      if (options.signal?.aborted) throw new DOMException('Cancelado', 'AbortError');
      if (path === 'followups') return { items: items.filter(i => (!options.query?.channel || i.channel === options.query.channel) && (!options.query?.status || i.status === options.query.status)).map(i => ({ ...i })) };
      if (path === 'rules') {
        if (options.method === 'PUT') {
          if (options.body.version !== rules.version) throw Object.assign(new Error(), { status: 409 });
          rules = { ...options.body, version: rules.version + 1 };
        }
        return { ...rules };
      }
      const match = /^followups\/([a-z0-9-]+)\/cancel$/.exec(path);
      const item = match && items.find(i => i.id === match[1]);
      if (!item) throw Object.assign(new Error(), { status: 404 });
      if (item.version !== options.body.version) throw Object.assign(new Error(), { status: 409 });
      item.status = 'cancelled'; item.reason = 'cancelled_by_operator'; item.version++;
      return { ...item };
    } };
  }
  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const status = text => { $('[data-status]').textContent = text; };
    const list = $('[data-list]');
    const dialog = $('[data-dialog]');
    let items = [], cursor = '', tab = 'all', read = null, rule = null, draft = null, busy = false, blocked = false, retry = null, pending = null, opener = null;
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true; read?.abort(); items = []; list.replaceChildren();
      if (dialog.open) dialog.close();
      el.querySelectorAll('[data-rules], [data-filters], .bsc-followups__tabs, [data-more], [data-retry], [data-permissions]').forEach(n => { n.hidden = true; });
      status(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso de seguimiento fue retirado.');
      return true;
    }
    function render() {
      const filtered = items.filter(i => tab === 'all' || (tab === 'orders' && ['payment', 'shipping'].includes(i.purpose)) || (tab === 'cart' && i.purpose === 'cart') || (tab === 'permissions' && i.reason === 'permission_missing'));
      const table = node('table');
      const head = node('thead'), tr = node('tr');
      ['Destinatario', 'Motivo', 'Condición', 'Estado', 'Fecha y zona', 'Acción'].forEach(t => { const th = node('th', t); th.scope = 'col'; tr.append(th); });
      head.append(tr); table.append(head);
      const body = node('tbody');
      filtered.forEach(i => {
        const row = node('tr');
        const cell = (label, content) => {
          const td = node('td'); td.dataset.label = label;
          const span = node('span'); span.append(content); td.append(span); row.append(td);
        };
        const recipient = node('span');
        recipient.className = 'bsc-followups__recipient';
        const avatar = node('span'); avatar.className = 'bsc-followups__avatar'; avatar.setAttribute('aria-hidden', 'true');
        const identity = node('span');
        identity.append(node('strong', 'Contacto •••• ' + String(i.thread_id || '').slice(-4)), node('small', i.channel === 'whatsapp' ? 'WhatsApp' : i.channel === 'instagram' ? 'Instagram' : 'Canal desconocido'));
        const channel = ['whatsapp', 'instagram'].includes(i.channel) ? i.channel : 'other';
        avatar.dataset.icon = channel;
        const icon = $('template[data-channel-icon="' + channel + '"]');
        if (icon) avatar.append(icon.content.cloneNode(true));
        recipient.append(avatar, identity); cell('Destinatario', recipient);
        const purpose = node('span', purposes[i.purpose] || 'Seguimiento');
        purpose.className = 'bsc-followups__purpose';
        purpose.dataset.kind = ['payment', 'shipping'].includes(i.purpose) ? 'service' : 'marketing';
        purpose.append(node('small', ['payment', 'shipping'].includes(i.purpose) ? 'Servicio' : ['cart', 'replenish', 'review'].includes(i.purpose) ? 'Promoción' : 'Finalidad desconocida'));
        cell('Motivo', purpose);
        const condition = i.status === 'sent' && i.reason === 'allowed' ? 'Envío confirmado' : reasons[i.reason];
        cell('Condición', node('span', condition || 'Revisión de condiciones'));
        const state = node('span', states[i.status] || 'Desconocido'); state.className = 'bsc-followups__state'; state.dataset.state = i.status;
        cell('Estado', state);
        const date = new Date(i.due_at);
        cell('Fecha y zona', node('span', Number.isNaN(date.getTime()) ? 'Sin fecha' : new Intl.DateTimeFormat('es-CO', { dateStyle: 'short', timeStyle: 'short', timeZone: 'UTC' }).format(date) + ' UTC'));
        const action = node('span', '—');
        if (['scheduled', 'held', 'blocked'].includes(i.status)) {
          const button = node('button', 'Cancelar'); button.type = 'button'; button.setAttribute('aria-label', 'Cancelar seguimiento ' + String(i.id).slice(-4));
          button.disabled = busy;
          button.addEventListener('click', () => cancel(i, button));
          cell('Acción', button);
        } else cell('Acción', action);
        body.append(row);
      });
      table.append(body); list.replaceChildren(...(filtered.length ? [table] : []));
      $('[data-more]').hidden = !cursor;
      status(filtered.length ? 'Seguimientos encontrados: ' + filtered.length : 'No hay seguimientos para estos filtros.');
    }
    async function load(append = false) {
      if (blocked) return;
      read?.abort(); read = new AbortController();
      const signal = read.signal;
      status('Cargando seguimiento…'); $('[data-retry]').hidden = true;
      if (!append) { items = []; cursor = ''; list.replaceChildren(); $('[data-more]').hidden = true; }
      try {
        const page = await client.request('followups', { query: { limit: 25, cursor: append ? cursor : undefined, channel: $('[data-channel]').value, status: $('[data-state]').value }, signal });
        if (signal.aborted) return;
        items = append ? items.concat(page.items) : page.items; cursor = page.next_cursor || ''; render();
      } catch (error) {
        if (signal.aborted || deny(error)) return;
        status('No se pudo cargar el seguimiento. Puedes reintentar.'); retry = () => load(append); $('[data-retry]').hidden = false;
      }
    }
    function failure(error, again) {
      if (deny(error)) return;
      if (error.status === 409) {
        status('Conflicto de versión. Se recuperó la información actual.');
        if (dialog.open) {
          $('[data-rule-status]').textContent = 'Conflicto. Se conserva tu edición. Revisa la versión actual antes de guardar.';
          refreshRules(true);
        } else load().then(() => { if (!blocked) status('Conflicto de versión. Seguimiento actualizado.'); });
      } else {
        status('No se pudo completar la solicitud. Puedes reintentar.');
        retry = again; $('[data-retry]').hidden = false;
        if (dialog.open) $('[data-rule-status]').textContent = 'No se pudo guardar. Intenta de nuevo.';
      }
    }
    async function cancel(i, button) {
      if (busy || blocked) return;
      if (!root.confirm('¿Cancelar este seguimiento?')) return;
      busy = true; button.disabled = true;
      if (!pending || pending.id !== i.id || pending.version !== i.version) pending = { id: i.id, version: i.version, key: key() };
      const command = pending;
      const again = () => cancel(i, button);
      try {
        await client.request('followups/' + encodeURIComponent(i.id) + '/cancel', { method: 'POST', body: { version: i.version, reason: 'Cancelación solicitada por operador' }, key: command.key });
        pending = null; busy = false; await load(); if (!blocked) status('Seguimiento cancelado. Lista actualizada.');
      } catch (error) { busy = false; button.disabled = false; if (error.status === 409) pending = null; failure(error, again); }
    }
    function fill(value) {
      $('[data-enabled]').checked = value.cart_enabled;
      $('[data-delay]').value = value.delay_minutes;
      $('[data-template]').value = value.template_name || '';
    }
    async function refreshRules(preserve = false) {
      $('[data-save]').disabled = true;
      try {
        rule = await client.request('rules');
        if (blocked) return;
        if (!preserve) { fill(rule); $('[data-rule-status]').textContent = ''; }
        else $('[data-rule-status]').textContent = 'Conflicto. Versión actual ' + rule.version + '. Tu edición se conserva; revisa y guarda de nuevo.';
        $('[data-save]').disabled = false;
      } catch (error) {
        if (!deny(error)) $('[data-rule-status]').textContent = 'No se pudieron cargar las reglas. Cierra y vuelve a abrir para reintentar.';
      }
    }
    $('[data-rules]')?.addEventListener('click', e => {
      opener = e.currentTarget; rule = null; draft = null;
      dialog.showModal(); $('[data-rule-status]').textContent = 'Cargando reglas…'; refreshRules();
    });
    $('[data-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { if (!blocked) opener?.focus(); });
    $('[data-form]').addEventListener('input', () => { draft = null; });
    $('[data-form]').addEventListener('submit', async e => {
      e.preventDefault();
      if (!rule || busy || blocked) return;
      const body = { version: rule.version, cart_enabled: $('[data-enabled]').checked, delay_minutes: Number($('[data-delay]').value), max_per_cart: 1, template_name: $('[data-template]').value.trim() || undefined };
      if (!draft) draft = { body, key: key() };
      busy = true; $('[data-save]').disabled = true;
      try {
        await client.request('rules', { method: 'PUT', body: draft.body, key: draft.key });
        draft = null; dialog.close(); status('Reglas guardadas.'); await load(); if (!blocked) status('Reglas guardadas.');
      } catch (error) {
        if (error.status === 409) { draft = null; rule = null; }
        failure(error, null);
      } finally { busy = false; $('[data-save]').disabled = !rule || blocked; }
    });
    el.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click', () => {
      tab = b.dataset.tab;
      el.querySelectorAll('[data-tab]').forEach(t => t === b ? t.setAttribute('aria-current', 'true') : t.removeAttribute('aria-current'));
      $('[data-permissions]').hidden = tab !== 'permissions'; render();
    }));
    $('[data-channel]').addEventListener('change', () => load());
    $('[data-state]').addEventListener('change', () => load());
    $('[data-more]').addEventListener('click', () => load(true));
    $('[data-retry]').addEventListener('click', () => { if (retry) retry(); });
    load();
  }
  const el = document.querySelector('[data-bsc-followups]');
  if (el) {
    try { mount(el, el.dataset.mode === 'simulation' ? demo() : new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar el seguimiento.'; }
  }
})(globalThis);
