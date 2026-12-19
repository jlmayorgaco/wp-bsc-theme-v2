(function (root) {
  'use strict';
  // Auditoría y privacidad (ADM13). El registro es de solo lectura. Exportar y borrar los datos de una clienta usan los
  // casos de uso de OPS02 y exigen `bsc_chat_privacy`. Todo texto dinámico entra con textContent: ningún dato del servidor
  // se interpreta como HTML. El correo de la clienta vive solo en memoria mientras la pantalla está abierta: no se guarda
  // en almacenamiento del navegador ni en la dirección.
  const ENTITIES = {
    thread: 'Conversación', message: 'Mensaje', note: 'Nota', cart: 'Bolsa', delivery: 'Envío', privacy: 'Privacidad',
    customer_chat: 'Ficha de clienta', order: 'Pedido', channel: 'Canal', config: 'Configuración'
  };
  const ACTIONS = {
    'review.requested': 'Revisó los datos de una clienta',
    'export.requested': 'Pidió exportar los datos de una clienta',
    'export.ready': 'Exportación preparada',
    'export.downloaded': 'Descargó la exportación',
    'erase.requested': 'Pidió borrar los datos de una clienta',
    'erase.conflict': 'Borrado rechazado: los datos habían cambiado',
    'erase.failed': 'El borrado falló',
    'erase.done': 'Borró los datos de una clienta'
  };
  const PAGE = 50;
  const CONFIRM_WORD = 'BORRAR';

  function node(tag, value, className) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    if (className) el.className = className;
    return el;
  }
  function uuid() {
    if (root.crypto.randomUUID) return root.crypto.randomUUID();
    const bytes = root.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
  }
  function when(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return 'fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  function clock(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return 'una hora desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  // Colombia no cambia de hora: un día local empieza a las 05:00 UTC.
  function dayStart(value, plusDays) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
    const date = new Date(value + 'T00:00:00-05:00');
    if (Number.isNaN(date.getTime())) return null;
    date.setUTCDate(date.getUTCDate() + plusDays);
    return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
  }
  function entityLabel(code) {
    const base = String(code).split('.')[0];
    return (ENTITIES[base] || code) + (String(code).includes('.') ? ' · ' + String(code).split('.').slice(1).join('.') : '');
  }
  function actorLabel(actor) {
    if (!actor || actor.id === null || actor.id === undefined) return 'Sistema';
    return actor.name || 'Persona ' + actor.id;
  }

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    const hasPrivacy = el.dataset.privacy === '1' && $('[data-privacy-block]') !== null;
    let blocked = false;       // sesión vencida o permiso de lectura retirado
    let listBusy = false, loaded = false, nextCursor = null, active = {}, listNotice = false;
    let controller = null;     // lectura cancelable
    // Estado de la privacidad. El correo se fija al revisar: cambiarlo invalida la revisión.
    const priv = { email: '', version: '', total: 0, export: null, busy: false, key: null, keyFor: '' };

    function notice(text) {
      $('[data-notice-text]').textContent = text;
      $('[data-notice]').hidden = text === '';
    }
    function lock(text) {
      blocked = true;
      controller?.abort();
      $('[data-main]').remove();
      $('[data-filters]')?.remove();
      $('[data-filter-note]')?.remove();
      $('[data-privacy-block]')?.remove();
      $('[data-dialog]')?.remove();
      $('[data-notice]').hidden = true;
      $('[data-load]').hidden = true;
      say(text);
    }
    function deny(error, what) {
      if (error.status === 401) { lock('Sesión vencida. Vuelve a iniciar sesión en WordPress.'); return true; }
      if (error.status === 403 && what === 'read') { lock('Tu permiso para ver la auditoría fue retirado.'); return true; }
      return false;
    }
    // Un 403 en una acción de privacidad quita solo esa parte: el registro sigue siendo legible.
    function dropPrivacy(text) {
      const dialog = $('[data-dialog]');
      if (dialog?.open) dialog.close();
      dialog?.remove();
      $('[data-privacy-block]')?.remove();
      priv.export = null;
      notice(text || 'Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
      say('');
    }

    // ---- Registro ------------------------------------------------------------------------------------------------
    function readFilters() {
      const value = name => $('[data-filter="' + name + '"]').value.trim();
      const query = {};
      const actor = value('actor');
      if (actor !== '') {
        if (!/^[1-9]\d{0,9}$/.test(actor)) return { error: 'El número de persona debe ser un entero positivo.' };
        query.actor = actor;
      }
      if (value('entity')) query.entity = value('entity');
      const action = value('action').toLowerCase();
      if (action !== '') {
        if (!/^[a-z0-9_.-]{1,64}$/.test(action)) return { error: 'La acción solo admite letras minúsculas, números, punto, guion y guion bajo.' };
        query.action = action;
      }
      const from = value('from'), to = value('to');
      if (from) { const f = dayStart(from, 0); if (!f) return { error: 'La fecha «Desde» no es válida.' }; query.from = f; }
      if (to) { const t = dayStart(to, 1); if (!t) return { error: 'La fecha «Hasta» no es válida.' }; query.to = t; }
      if (query.from && query.to && query.from >= query.to) return { error: 'La fecha «Desde» debe ser anterior a «Hasta».' };
      return { query };
    }

    function rowFor(item) {
      const tr = node('tr');
      tr.dataset.change = String(item.id);
      const cells = [
        ['Cuándo', when(item.at)],
        ['Quién', actorLabel(item.actor)],
        ['Qué hizo', ACTIONS[item.action] || (item.action === '' ? 'Cambio registrado' : item.action)],
        ['Dónde', entityLabel(item.entity)],
        ['Referencia', item.ref || '—']
      ];
      cells.forEach(([label, text], index) => {
        const td = node('td');
        td.dataset.label = label;
        if (index === 2) {
          td.append(node('span', text));
          if (ACTIONS[item.action] && item.action) td.append(node('small', item.action, 'bsc-privacy__code'));
        } else if (index === 4) {
          td.append(node('code', text));
        } else td.textContent = text;
        tr.append(td);
      });
      return tr;
    }

    function valid(data) {
      return data && Array.isArray(data.items) && data.items.every(i => i && Number.isInteger(i.id) && typeof i.at === 'string' && typeof i.entity === 'string' && i.actor && typeof i.actor === 'object')
        && (data.next_cursor === null || typeof data.next_cursor === 'string');
    }

    async function load({ more = false } = {}) {
      if (blocked || listBusy) return;
      listBusy = true;
      controller?.abort();
      controller = new AbortController();
      el.setAttribute('aria-busy', 'true');
      if (listNotice) { notice(''); listNotice = false; }
      if (!loaded && !more) {
        $('[data-load]').hidden = false;
        $('[data-load-text]').textContent = 'Cargando el registro…';
        $('[data-load-retry]').hidden = true;
      } else say(more ? 'Cargando más registros…' : 'Buscando…');
      const query = { ...active, limit: PAGE };
      if (more && nextCursor) query.cursor = nextCursor;
      try {
        const data = await client.request('audit', { query, signal: controller.signal });
        if (!valid(data)) throw new Error('Respuesta no válida.');
        const body = $('[data-rows]');
        if (!more) body.replaceChildren();
        data.items.forEach(item => body.append(rowFor(item)));
        nextCursor = data.next_cursor;
        loaded = true;
        $('[data-load]').hidden = true;
        $('[data-main]').hidden = false;
        $('[data-more]').hidden = nextCursor === null;
        const total = body.children.length;
        $('[data-empty]').hidden = total > 0;
        $('[data-table-wrap]').hidden = total === 0;
        say(total === 0 ? 'No hay registros con estos filtros.' : total + (total === 1 ? ' registro mostrado.' : ' registros mostrados.') + (nextCursor ? ' Hay más antiguos.' : ''));
        // Sin la capacidad de privacidad, el bloque de exportar y borrar no se ofrece aunque la vista lo haya dibujado.
        if (data.privacy === false && hasPrivacy) dropPrivacy('Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
      } catch (error) {
        if (error.name === 'AbortError') return;
        if (deny(error, 'read')) return;
        if (loaded) {
          say('');
          notice('No se pudo actualizar el registro. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
          listNotice = true;
        } else {
          $('[data-load-text]').textContent = 'No se pudo leer el registro.';
          $('[data-load-retry]').hidden = false;
        }
      } finally {
        listBusy = false;
        el.removeAttribute('aria-busy');
      }
    }

    function search(event) {
      event?.preventDefault();
      const parsed = readFilters();
      if (parsed.error) { $('[data-filter-note]').textContent = parsed.error; return; }
      $('[data-filter-note]').textContent = '';
      active = parsed.query;
      nextCursor = null;
      load();
    }

    // ---- Privacidad ----------------------------------------------------------------------------------------------
    const email = () => $('[data-email]').value.trim();
    const phrase = () => CONFIRM_WORD + ' ' + priv.email;

    function resetReview(keepStatus) {
      priv.version = ''; priv.total = 0; priv.export = null; priv.key = null;
      $('[data-found]').hidden = true;
      $('[data-export-box]').hidden = true;
      $('[data-counts]').replaceChildren();
      if (!keepStatus) $('[data-review-status]').textContent = '';
    }

    function privacyError(error, fallback) {
      if (error.status === 401) { lock('Sesión vencida. Vuelve a iniciar sesión en WordPress.'); return; }
      if (error.status === 403) { dropPrivacy(); return; }
      if (error.status === 400) { notice('La solicitud no es válida. Revisa el correo y vuelve a intentar.'); return; }
      if (error.status === 422) { notice('La clienta tiene demasiados datos para exportarlos desde aquí. Usa la herramienta de privacidad de WordPress. Borrarla sí es posible desde esta pantalla.'); return; }
      if (error.status === 503) { notice('El registro de auditoría no está disponible ahora. No se hizo ningún cambio. Intenta de nuevo en unos minutos.'); return; }
      notice(fallback);
    }

    async function review(event) {
      event.preventDefault();
      if (priv.busy || blocked) return;
      const value = email();
      const field = $('[data-email]');
      if (!field.checkValidity() || value === '') { $('[data-review-status]').textContent = 'Escribe un correo válido.'; field.focus(); return; }
      priv.busy = true;
      notice('');
      resetReview(true);
      $('[data-review-go]').disabled = true;
      $('[data-review-status]').textContent = 'Revisando…';
      try {
        const data = await client.request('audit/privacy/review', { method: 'POST', body: { email: value } });
        if (!data || typeof data.found !== 'boolean' || !Array.isArray(data.counts) || typeof data.version !== 'string') throw new Error('Respuesta no válida.');
        priv.email = value; priv.version = data.version; priv.total = data.total;
        if (!data.found) {
          $('[data-review-status]').textContent = 'No hay datos de esta clienta en el chat.';
        } else {
          const list = $('[data-counts]');
          data.counts.forEach(item => list.append(node('li', item.label + ': ' + item.count)));
          $('[data-review-status]').textContent = 'Se encontraron ' + data.total + (data.total === 1 ? ' elemento.' : ' elementos.') + (data.truncated === true ? ' Es una clienta con muchos datos: esta revisión cubre solo una parte. El borrado igual los alcanza por tandas; si queda algo, te pedirá revisar de nuevo.' : '');
          $('[data-found]').hidden = false;
        }
        load();
      } catch (error) {
        $('[data-review-status]').textContent = '';
        privacyError(error, 'No se pudo revisar. No se hizo ningún cambio. Intenta de nuevo.');
      } finally {
        priv.busy = false;
        const go = $('[data-review-go]');
        if (go) go.disabled = false;
      }
    }

    async function prepareExport() {
      if (priv.busy || blocked || priv.version === '') return;
      priv.busy = true;
      const button = $('[data-export]');
      button.disabled = true;
      notice('');
      $('[data-review-status]').textContent = 'Preparando la exportación…';
      try {
        const data = await client.request('audit/privacy/export', { method: 'POST', body: { email: priv.email } });
        if (!data || !/^[a-f0-9]{32}$/.test(String(data.export_id)) || typeof data.expires_at !== 'string') throw new Error('Respuesta no válida.');
        priv.export = { id: data.export_id, expires: data.expires_at };
        $('[data-export-text]').textContent = 'Exportación lista con ' + data.rows + (data.rows === 1 ? ' elemento' : ' elementos') + '. Se descarga una sola vez y vence a las ' + clock(data.expires_at) + '. No se envía por los canales del chat.';
        $('[data-export-box]').hidden = false;
        $('[data-review-status]').textContent = 'Exportación preparada.';
        $('[data-download]').focus();
        load();
      } catch (error) {
        $('[data-review-status]').textContent = '';
        privacyError(error, 'No se pudo preparar la exportación. Intenta de nuevo.');
      } finally {
        priv.busy = false;
        button.disabled = false;
      }
    }

    async function download() {
      if (priv.busy || blocked || !priv.export) return;
      priv.busy = true;
      const button = $('[data-download]');
      button.disabled = true;
      notice('');
      try {
        const data = await client.request('audit/privacy/exports/' + priv.export.id + '/download', { method: 'POST', body: { format: 'json' } });
        if (!data || !Array.isArray(data.rows)) throw new Error('Respuesta no válida.');
        const blob = new Blob([JSON.stringify({ generado: new Date().toISOString(), filas: data.rows }, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'exportacion-chat-bsc.json';
        link.hidden = true;
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        priv.export = null;
        $('[data-export-box]').hidden = true;
        $('[data-review-status]').textContent = 'Archivo descargado. La copia temporal ya se borró del servidor.';
        load();
      } catch (error) {
        if (error.status === 410 || error.status === 404) {
          priv.export = null;
          $('[data-export-box]').hidden = true;
          $('[data-review-status]').textContent = '';
          notice('La exportación venció o ya se descargó. Prepárala de nuevo.');
          $('[data-export]').focus();
        } else privacyError(error, 'No se pudo descargar. La exportación sigue disponible hasta que venza. Intenta de nuevo.');
      } finally {
        priv.busy = false;
        if (button.isConnected) button.disabled = false;
      }
    }

    // ---- Borrado con doble confirmación --------------------------------------------------------------------------
    let opener = null;
    function matches() {
      const typed = $('[data-confirm-text]').value.trim();
      return typed.startsWith(CONFIRM_WORD + ' ') && typed.toLowerCase() === phrase().toLowerCase();
    }
    function syncConfirm() {
      const ok = matches() && !priv.busy;
      $('[data-confirm]').disabled = !ok;
      $('[data-confirm-help]').textContent = matches() ? 'El texto coincide. Ya puedes borrar.' : 'El botón se habilita cuando el texto coincide exactamente.';
    }
    function openErase(origin) {
      if (blocked || priv.version === '' || priv.busy) return;
      opener = origin;
      const dialog = $('[data-dialog]');
      $('[data-phrase]').textContent = phrase();
      $('[data-erase-count]').textContent = 'Datos que se borrarán: ' + priv.total + (priv.total === 1 ? ' elemento.' : ' elementos.');
      $('[data-confirm-text]').value = '';
      $('[data-dialog-status]').textContent = '';
      syncConfirm();
      dialog.showModal();
      $('[data-confirm-text]').focus();
    }
    function closeErase() {
      const dialog = $('[data-dialog]');
      if (dialog?.open) dialog.close();
      const back = opener?.isConnected && !opener.hidden ? opener : $('[data-email]');
      back?.focus();
    }
    async function erase(event) {
      event.preventDefault();
      if (priv.busy || blocked || !matches()) return;
      const confirmButton = $('[data-confirm]');
      const note = $('[data-dialog-status]');
      // Una sola clave por intento: un reintento tras un fallo de red repite la misma solicitud, no otra.
      const signature = priv.email + '|' + priv.version;
      if (priv.key === null || priv.keyFor !== signature) { priv.key = uuid(); priv.keyFor = signature; }
      priv.busy = true;
      syncConfirm();
      note.textContent = 'Borrando…';
      try {
        const data = await client.request('audit/privacy/erase', {
          method: 'POST',
          key: priv.key,
          body: { email: priv.email, confirmation: $('[data-confirm-text]').value.trim(), version: priv.version }
        });
        if (!data || (data.state !== 'done' && data.state !== 'partial')) throw new Error('Respuesta no válida.');
        priv.key = null;
        const removed = Number.isInteger(data.removed) ? data.removed : 0;
        const email = priv.email;
        closeErase();
        resetReview();
        if (data.state === 'partial') {
          // Quedan datos: nunca se anuncia «borrado». Se vuelve a revisar y se confirma con una clave nueva.
          $('[data-email]').value = email;
          $('[data-review-status]').textContent = '';
          notice('Borrado parcial: se quitaron ' + removed + (removed === 1 ? ' identidad' : ' identidades') + ' y aún quedan datos de esta clienta. Revisa de nuevo y confirma otra vez para continuar.');
          $('[data-review-go]').focus();
          load();
          return;
        }
        $('[data-email]').value = '';
        $('[data-review-status]').textContent = (data.replayed ? 'Esta solicitud ya se había completado. ' : 'Datos borrados (' + removed + (removed === 1 ? ' identidad). ' : ' identidades). ')) + (data.note || 'Se conservan bajas y referencias contables.');
        $('[data-email]').focus();
        load();
      } catch (error) {
        if (error.status === 401) { lock('Sesión vencida. Vuelve a iniciar sesión en WordPress.'); return; }
        if (error.status === 403) { dropPrivacy(); return; }
        if (error.status === 409) {
          // Los datos cambiaron o la solicitud anterior quedó a medias: hay que revisar de nuevo y usar otra clave.
          priv.key = null;
          closeErase();
          resetReview();
          notice('Los datos de la clienta cambiaron o la solicitud quedó a medias. No se borró nada nuevo. Vuelve a revisar y confirma otra vez.');
          load();
        } else if (error.status === 400) {
          note.textContent = 'La confirmación no es válida. Revisa el texto y vuelve a intentar.';
        } else if (error.status === 503) {
          // El registro no pudo comprobar la solicitud: no se borró nada y la misma clave sirve para reintentar.
          note.textContent = 'El registro de auditoría no está disponible ahora. No se borró nada. Intenta de nuevo en unos minutos.';
        } else {
          // Un 500 o una red caída: la solicitud pudo quedar a medias y la misma clave ya no sirve. Se revisa de nuevo con otra.
          priv.key = null;
          closeErase();
          resetReview();
          notice('El borrado pudo quedar a medias. Revisa de nuevo los datos de la clienta y confirma otra vez con una solicitud nueva.');
          load();
        }
      } finally {
        priv.busy = false;
        if ($('[data-dialog]')) syncConfirm();
      }
    }

    // ---- Conexión ------------------------------------------------------------------------------------------------
    $('[data-filters]').addEventListener('submit', search);
    $('[data-clear]').addEventListener('click', () => {
      $('[data-filters]').reset();
      $('[data-filter-note]').textContent = '';
      active = {}; nextCursor = null;
      load();
    });
    $('[data-more]').addEventListener('click', () => load({ more: true }));
    $('[data-load-retry]').addEventListener('click', () => load());
    $('[data-notice-close]').addEventListener('click', () => notice(''));
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    if (hasPrivacy) {
      $('[data-review]').addEventListener('submit', review);
      $('[data-email]').addEventListener('input', () => {
        if (priv.version !== '' && email() !== priv.email) { resetReview(); $('[data-review-status]').textContent = 'Cambiaste el correo. Revisa los datos de nuevo.'; }
      });
      $('[data-export]').addEventListener('click', prepareExport);
      $('[data-download]').addEventListener('click', download);
      const open = $('[data-erase-open]');
      open.addEventListener('click', () => openErase(open));
      $('[data-confirm-text]').addEventListener('input', syncConfirm);
      $('[data-cancel]').addEventListener('click', () => { if (!priv.busy) closeErase(); });
      $('[data-dialog]').addEventListener('cancel', event => { event.preventDefault(); if (!priv.busy) closeErase(); });
      $('[data-erase-form]').addEventListener('submit', erase);
    } else {
      $('[data-privacy-block]')?.remove();
      $('[data-dialog]')?.remove();
    }
    load();
  }

  const el = document.querySelector('[data-bsc-privacy]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla de auditoría y privacidad.'; }
  }
})(globalThis);
