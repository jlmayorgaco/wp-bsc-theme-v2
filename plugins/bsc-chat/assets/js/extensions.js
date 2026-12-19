(function (root) {
  'use strict';
  // Acciones internas extensibles (OPS06). Cada acción pasa por vista previa, permiso, confirmación ligada a esa vista
  // previa y resultado verificable. Todo texto dinámico entra con textContent: ningún dato del servidor se interpreta
  // como HTML. La pantalla solo pide las rutas fijas de la lista cerrada que el servidor devolvió.
  const KEYS = /^[a-z_]{1,24}$/;
  const CAPABILITIES = {
    bsc_chat_sell: 'Vender',
    bsc_chat_reply: 'Responder',
    bsc_chat_orders: 'Ver pedidos',
    bsc_chat_monitor: 'Monitorear',
    bsc_chat_read: 'Leer'
  };
  const LABELS = { workshop: 'Taller', routine: 'Rutina', balance: 'Saldo de puntos', alert: 'Alerta', delivery_case: 'Caso de entrega' };
  const STATUS = { done: 'Hecho y verificado', unverified: 'Aplicado, sin verificar' };
  const MESSAGES = {
    400: 'Revisa la referencia: no tiene el formato esperado.',
    404: 'No se encontró esa referencia.',
    409: 'Lo que viste ya cambió o esta solicitud ya se usó. Pide una vista previa nueva y revisa «Últimas acciones» antes de repetir.',
    503: 'No se pudo completar ahora. Puedes reintentar con la misma solicitud. Si responde que ya se usó, revisa «Últimas acciones» y la tienda antes de repetir.'
  };

  function uuid() {
    if (root.crypto.randomUUID) return root.crypto.randomUUID();
    const bytes = root.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
  }
  function node(tag, value, className) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    if (className) el.className = className;
    return el;
  }
  function when(seconds) {
    const date = new Date(seconds * 1000);
    if (!Number.isFinite(seconds) || Number.isNaN(date.getTime())) return 'fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  const permission = capability => (CAPABILITIES[capability] || 'Permiso del módulo') + ' (' + capability + ')';

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    let blocked = false, loaded = false, loading = false;
    const labels = {};

    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      $('[data-main]').remove();
      $('[data-notice]').hidden = true;
      $('[data-load]').hidden = true;
      say(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para usar las acciones internas fue retirado.');
      return true;
    }
    function valid(data) {
      return data && typeof data.enabled === 'boolean' && Array.isArray(data.actions) && Array.isArray(data.recent)
        && data.actions.every(a => a && KEYS.test(a.key) && typeof a.label === 'string' && (a.mode === 'enabled' || a.mode === 'manual'));
    }
    const problem = error => MESSAGES[error.status] || MESSAGES[503];

    // Una tarjeta por acción, con su propio estado: formulario, vista previa, resultado.
    function card(action) {
      labels[action.key] = action.label;
      const li = node('li', undefined, 'bsc-extensions__action');
      li.dataset.action = action.key;
      li.dataset.mode = action.mode;
      const title = node('h3', action.label);
      title.id = 'bsc-extensions-title-' + action.key;
      const section = node('section');
      section.setAttribute('aria-labelledby', title.id);
      section.append(title);
      const badge = node('p', action.mode === 'enabled' ? 'Habilitada' : 'Atención manual', 'bsc-extensions__badge');
      badge.dataset.badge = '';
      section.append(badge);
      section.append(node('p', 'Permiso: ' + permission(action.capability), 'bsc-extensions__perm'));
      if (action.mode === 'manual') {
        section.append(node('p', 'Atención manual: esta acción todavía no tiene conexión. Resuélvela desde la tienda o con el equipo y deja la nota en la conversación.', 'bsc-extensions__manual'));
        li.append(section);
        return li;
      }
      const form = node('form', undefined, 'bsc-extensions__form');
      form.noValidate = true;
      const field = (name, label, type) => {
        const wrap = node('div', undefined, 'bsc-extensions__field');
        const input = node('input');
        input.type = type;
        input.name = name;
        input.id = 'bsc-extensions-' + action.key + '-' + name;
        if (type === 'number') { input.min = '0'; input.max = '1000'; input.inputMode = 'numeric'; }
        else { input.maxLength = 64; input.autocomplete = 'off'; }
        const lab = node('label', label);
        lab.htmlFor = input.id;
        wrap.append(lab, input);
        return wrap;
      };
      form.append(field('reference', 'Referencia', 'text'), field('quantity', 'Cantidad (opcional)', 'number'));
      const go = node('button', 'Ver vista previa');
      go.type = 'submit';
      form.append(go);
      const out = node('div', undefined, 'bsc-extensions__out');
      out.dataset.out = '';
      out.setAttribute('aria-live', 'polite');
      section.append(form, out);
      li.append(section);
      bind(action, form, out, go);
      return li;
    }

    function body(form) {
      const data = { reference: form.elements.reference.value.trim() };
      const quantity = form.elements.quantity.value.trim();
      if (quantity !== '') data.quantity = Number(quantity);
      return data;
    }

    function bind(action, form, out, go) {
      let busy = false, pending = null;
      const base = 'extensions/' + action.key;
      const fail = (error, retry) => {
        if (deny(error)) return;
        const box = node('p', problem(error), 'bsc-extensions__error');
        box.dataset.error = '';
        box.setAttribute('role', 'alert');
        out.querySelectorAll('[data-error]').forEach(item => item.remove());
        out.append(box);
        if (retry && (error.status === undefined || error.status === 503)) {
          const again = node('button', 'Reintentar');
          again.type = 'button';
          again.dataset.retry = '';
          again.addEventListener('click', retry);
          out.append(again);
        }
      };

      async function confirm() {
        if (busy || !pending) return;
        busy = true;
        out.querySelectorAll('[data-error], [data-retry]').forEach(item => item.remove());
        out.querySelectorAll('button').forEach(b => { b.disabled = true; });
        say('Aplicando…');
        try {
          // Reintentar usa la misma clave: el servidor no aplica dos veces la misma solicitud.
          const result = await client.request(base + '/confirm', { method: 'POST', key: pending.key, body: Object.assign({}, pending.input, { version: pending.version, token: pending.token, key: pending.key }) });
          pending = null;
          showResult(result);
          say(result.replayed ? 'Esta solicitud ya estaba aplicada.' : 'Acción aplicada.');
          reload();
        } catch (error) {
          say('');
          out.querySelectorAll('button').forEach(b => { b.disabled = false; });
          fail(error, confirm);
        } finally { busy = false; }
      }

      function showResult(result) {
        out.replaceChildren();
        const box = node('div', undefined, 'bsc-extensions__result');
        box.dataset.result = result.status;
        box.append(node('p', STATUS[result.status] || 'Resultado', 'bsc-extensions__result-title'));
        box.append(node('p', result.summary));
        const ref = node('p');
        ref.append('Referencia del resultado: ', node('code', result.reference));
        box.append(ref);
        if (result.status !== 'done') box.append(node('p', 'No se pudo releer el resultado. Concílialo contra la tienda antes de repetirlo.', 'bsc-extensions__error'));
        if (result.replayed) box.append(node('p', 'Esta solicitud ya se había aplicado: no se repitió.', 'bsc-extensions__note'));
        out.append(box);
      }

      function showPreview(seen, input, key) {
        out.replaceChildren();
        if (seen.mode !== 'enabled' || !seen.preview) {
          const manual = node('p', 'Atención manual: esta acción no tiene conexión.', 'bsc-extensions__manual');
          manual.dataset.manual = '';
          out.append(manual);
          return;
        }
        pending = { input, version: seen.version, token: seen.token, key };
        const box = node('div', undefined, 'bsc-extensions__preview');
        box.dataset.preview = '';
        box.append(node('h4', 'Vista previa'));
        const list = node('dl');
        seen.preview.rows.forEach(row => { list.append(node('dt', row.label), node('dd', row.value)); });
        box.append(list);
        box.append(node('p', seen.preview.effect, 'bsc-extensions__effect'));
        box.append(node('p', 'Permiso que se usa: ' + permission(seen.permission.capability), 'bsc-extensions__perm'));
        box.append(node('p', 'Confirmar aplica exactamente esto. La vista previa vale ' + Math.round(seen.expires_in / 60) + ' minutos.', 'bsc-extensions__note'));
        const actions = node('div', undefined, 'bsc-home__actions');
        const yes = node('button', 'Confirmar y aplicar');
        yes.type = 'button';
        yes.dataset.confirm = '';
        yes.addEventListener('click', confirm);
        const no = node('button', 'Cancelar');
        no.type = 'button';
        no.addEventListener('click', () => { pending = null; out.replaceChildren(); say('Vista previa cancelada.'); go.focus(); });
        actions.append(yes, no);
        box.append(actions);
        out.append(box);
        yes.focus();
      }

      form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const input = body(form);
        if (input.reference === '' || (input.quantity !== undefined && (!Number.isInteger(input.quantity) || input.quantity < 0 || input.quantity > 1000))) {
          const warn = node('p', 'Escribe una referencia y, si pones cantidad, un número entero de 0 a 1000.', 'bsc-extensions__error');
          warn.setAttribute('role', 'alert');
          out.replaceChildren(warn);
          return;
        }
        busy = true;
        pending = null;
        go.disabled = true;
        out.replaceChildren(node('p', 'Preparando la vista previa…', 'bsc-extensions__note'));
        try {
          const key = uuid();
          const seen = await client.request(base + '/preview', { method: 'POST', key: uuid(), body: input });
          showPreview(seen, input, key);
        } catch (error) {
          out.replaceChildren();
          fail(error, null);
        } finally { busy = false; go.disabled = false; }
      });
    }

    function recent(data) {
      $('[data-recent]').replaceChildren(...data.recent.map(row => {
        const li = node('li', undefined, 'bsc-extensions__row');
        li.dataset.rowStatus = row.status;
        li.append(node('strong', labels[row.action] || LABELS[row.action] || 'Acción'), ' · ' + (STATUS[row.status] || row.status) + ' · ', node('code', row.reference), ' · ' + when(row.at));
        return li;
      }));
      $('[data-recent-empty]').hidden = data.recent.length > 0;
    }

    function paint(data) {
      $('[data-off]').hidden = data.enabled;
      $('[data-empty]').hidden = !data.enabled || data.actions.length > 0;
      const list = $('[data-actions]');
      // Una vista previa a medias se conserva al actualizar solo si la acción sigue igual: se vuelve a dibujar limpia.
      list.replaceChildren(...data.actions.map(card));
      recent(data);
    }

    async function load() {
      if (blocked || loading) return;
      loading = true;
      el.setAttribute('aria-busy', 'true');
      $('[data-notice]').hidden = true;
      if (loaded) say('Actualizando…');
      else {
        $('[data-load]').hidden = false;
        $('[data-load-text]').textContent = 'Cargando las acciones…';
        $('[data-load-retry]').hidden = true;
      }
      try {
        const data = await client.request('extensions');
        if (!valid(data)) throw new Error('Respuesta no válida.');
        paint(data);
        loaded = true;
        $('[data-load]').hidden = true;
        $('[data-main]').hidden = false;
        say('Lista actualizada.');
      } catch (error) {
        if (deny(error)) return;
        if (loaded) {
          say('');
          $('[data-notice-text]').textContent = 'No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.';
          $('[data-notice]').hidden = false;
        } else {
          $('[data-load-text]').textContent = 'No se pudieron leer las acciones.';
          $('[data-load-retry]').hidden = false;
        }
      } finally {
        loading = false;
        el.removeAttribute('aria-busy');
      }
    }
    // Tras aplicar se refresca solo «Últimas acciones», sin tocar el resultado que se está mostrando.
    async function reload() {
      try {
        const data = await client.request('extensions');
        if (!valid(data) || blocked) return;
        $('[data-off]').hidden = data.enabled;
        recent(data);
      } catch (error) { deny(error); }
    }

    $('[data-refresh]').addEventListener('click', () => load());
    $('[data-load-retry]').addEventListener('click', () => load());
    $('[data-notice-close]').addEventListener('click', () => { $('[data-notice]').hidden = true; });
    $('[data-nav-select]')?.addEventListener('change', event => {
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-extensions]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar las acciones internas.'; }
  }
})(globalThis);
