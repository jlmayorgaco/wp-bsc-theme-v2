(function (root) {
  'use strict';
  // Claves de proveedores (ADM20). El servidor nunca manda una clave guardada: solo si existe, de dónde viene, cómo
  // termina y cuándo cambió. Aquí tampoco se guarda nada: la clave vive en el campo hasta que se envía y se vacía al
  // terminar, con éxito o con error. Todo texto dinámico entra con textContent: ningún dato se interpreta como HTML.
  const LABELS = {
    deepseek: 'DeepSeek',
    openai: 'OpenAI',
    anthropic: 'Anthropic',
    gemini: 'Gemini',
    transcriber: 'Transcripción de voz',
    meta_token: 'Meta · token de acceso',
    meta_app: 'Meta · secreto de la aplicación',
    meta_verify: 'Meta · token de verificación'
  };
  const SOURCES = {
    env: 'definida en el servidor (solo lectura)',
    constant: 'definida en el servidor (solo lectura)',
    file: 'archivo de entorno',
    none: 'sin definir'
  };
  const FILE_REASONS = {
    no_location: 'No se pudo determinar dónde guardar el archivo.',
    invalid_path: 'La ruta del archivo no es válida.',
    inside_web_root: 'La ruta configurada está dentro de la carpeta pública de WordPress, así que no se usa.',
    default_inside_web_root: 'La ubicación por omisión queda dentro de la carpeta pública del servidor. Define BSC_CHAT_ENV_FILE con una ruta fuera de ella.',
    directory_missing: 'La carpeta del archivo no existe.',
    unreadable: 'El archivo de claves no se puede leer; revísalo en el servidor.',
    not_writable: 'El servidor no puede escribir en el archivo o en su carpeta.'
  };
  const NO_ADAPTER = 'Guardada; este proveedor aún no tiene conexión en el chat';
  const FORMAT = 'La clave no tiene un formato válido: de 8 a 512 caracteres, sin espacios, comillas ni barra invertida.';
  const VALUE = /^[\x21\x23-\x26\x28-\x5b\x5d-\x5f\x61-\x7e]{8,512}$/;

  function node(tag, value, className) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    if (className) el.className = className;
    return el;
  }
  function when(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return 'fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  function uuid() {
    if (root.crypto.randomUUID) return root.crypto.randomUUID();
    const bytes = root.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
  }
  const valid = data => data && Array.isArray(data.providers) && data.encryption && data.file
    && data.providers.every(p => p && typeof p.id === 'string' && typeof p.name === 'string' && typeof p.configured === 'boolean');

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    let blocked = false, busy = false, loaded = false, data = null;

    // Quita todo y explica por qué: sesión vencida o permiso retirado.
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      $('[data-main]').remove();
      $('[data-notice]').hidden = true;
      $('[data-load]').hidden = true;
      say(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para administrar las claves fue retirado.');
      return true;
    }
    function warn(text) {
      $('[data-notice-text]').textContent = text;
      $('[data-notice]').hidden = false;
    }

    // Línea que se agrega a mano cuando el servidor no puede escribir el archivo. Nunca lleva el valor.
    function manualLine(name) {
      const box = node('p', undefined, 'bsc-providers__manual');
      box.append('Agrega esta línea al archivo del servidor', data.file.path ? ' (' : '.');
      if (data.file.path) box.append(node('code', data.file.path), ').');
      box.append(' ', node('code', name + '='), ' seguida de la clave.');
      return box;
    }

    // Confirmación en línea: reemplaza la fila de botones y devuelve el foco al cancelar.
    function confirmRow(message, yes, onYes, onCancel) {
      const row = node('div', undefined, 'bsc-providers__confirm');
      row.setAttribute('role', 'group');
      row.setAttribute('aria-label', 'Confirmar');
      row.append(node('p', message));
      const go = node('button', yes);
      go.type = 'button';
      go.addEventListener('click', onYes);
      const no = node('button', 'Cancelar');
      no.type = 'button';
      no.addEventListener('click', onCancel);
      row.addEventListener('keydown', event => { if (event.key === 'Escape') onCancel(); });
      const actions = node('div', undefined, 'bsc-home__actions');
      actions.append(go, no);
      row.append(actions);
      return { row, focus: () => no.focus() };
    }

    function describe(p) {
      if (!p.configured) return 'Sin configurar';
      const parts = ['Configurada'];
      if (p.last4) parts.push('termina en ••••' + p.last4);
      parts.push('origen: ' + (SOURCES[p.source] || 'desconocido'));
      if (p.updated_at) parts.push('actualizada el ' + when(p.updated_at));
      return parts.join(' · ');
    }

    function renderProvider(p) {
      const label = LABELS[p.id] || p.id;
      const li = node('li', undefined, 'bsc-providers__item');
      li.dataset.provider = p.id;
      li.dataset.state = p.configured ? 'configured' : 'missing';
      li.dataset.source = p.source;
      const head = node('h3', label);
      li.append(head, node('code', p.name, 'bsc-providers__name'));
      const state = node('p', describe(p), 'bsc-providers__state');
      state.dataset.stateText = '';
      li.append(state);
      if (!p.connected) li.append(node('p', p.configured ? NO_ADAPTER + '.' : 'Este proveedor aún no tiene conexión en el chat: puedes dejar la clave lista.', 'bsc-providers__note'));
      if (p.source === 'env' || p.source === 'constant') {
        li.append(node('p', 'Esta clave la define el servidor. Para cambiarla hay que editar el entorno del servidor o wp-config.php.', 'bsc-providers__note'));
        return li;
      }
      if (!p.writable) {
        li.append(manualLine(p.name));
        return li;
      }
      const form = node('form', undefined, 'bsc-providers__form');
      form.noValidate = true;
      const id = 'bsc-providers-' + p.id;
      const field = node('label', (p.configured ? 'Reemplazar la clave de ' : 'Clave de ') + label);
      field.htmlFor = id;
      const input = document.createElement('input');
      input.type = 'password';
      input.id = id;
      input.autocomplete = 'new-password';
      input.autocapitalize = 'off';
      input.spellcheck = false;
      input.maxLength = 512;
      input.dataset.input = '';
      input.setAttribute('aria-describedby', id + '-help');
      const help = node('small', 'De 8 a 512 caracteres, sin espacios, comillas ni barra invertida.', 'bsc-providers__help');
      help.id = id + '-help';
      const actions = node('div', undefined, 'bsc-home__actions');
      const save = node('button', p.configured ? 'Reemplazar' : 'Guardar');
      save.type = 'submit';
      save.dataset.save = '';
      actions.append(save);
      if (p.source === 'file') {
        const del = node('button', 'Borrar');
        del.type = 'button';
        del.dataset.delete = '';
        del.addEventListener('click', () => askDelete(p, li, actions, del));
        actions.append(del);
      }
      form.append(field, input, help, actions);
      form.addEventListener('submit', event => {
        event.preventDefault();
        saveKey(p, li, input);
      });
      li.append(form);
      return li;
    }

    function askDelete(p, li, actions, trigger) {
      const label = LABELS[p.id] || p.id;
      const ask = confirmRow('¿Borrar la clave de ' + label + ' del archivo del servidor? El proveedor queda sin clave.', 'Sí, borrar', () => removeKey(p, li), () => { ask.row.remove(); actions.hidden = false; trigger.focus(); });
      actions.hidden = true;
      actions.after(ask.row);
      ask.focus();
    }

    function renderFile() {
      const f = data.file;
      $('[data-file-state]').textContent = f.writable
        ? 'El archivo se puede escribir desde aquí.'
        : 'El archivo no se puede escribir desde aquí. ' + (FILE_REASONS[f.reason] || '');
      const path = $('[data-file-manual]');
      path.replaceChildren();
      path.hidden = !f.path;
      if (f.path) {
        path.append('Ubicación: ', node('code', f.path), '.');
        if (!f.writable) path.append(' Agrega las claves a mano, una línea ', node('code', 'NOMBRE=clave'), ' por proveedor.');
      }
    }

    function renderEncryption() {
      const e = data.encryption;
      const box = $('[data-encryption-body]');
      box.replaceChildren();
      box.append(node('code', e.name, 'bsc-providers__name'));
      const state = node('p', undefined, 'bsc-providers__state');
      state.dataset.encryptionState = '';
      state.textContent = e.configured
        ? 'Configurada · origen: ' + (SOURCES[e.source] || 'desconocido') + (e.updated_at ? ' · actualizada el ' + when(e.updated_at) : '') + (e.usable ? '' : ' · con forma incorrecta')
        : 'Sin configurar';
      box.append(state);
      box.append(node('p', 'Esta clave cifra los datos del módulo y no se edita aquí: cambiarla deja ilegibles los datos que ya están cifrados.', 'bsc-providers__note'));
      if (e.mismatch) box.append(node('p', 'La clave de cifrado no coincide con la de esta instalación. El módulo no arranca con ella: restaura la original desde tu copia segura.', 'bsc-providers__note bsc-providers__note--alert'));
      if (e.lost) box.append(node('p', 'Faltan las claves de cifrado de esta instalación. Restaura BSC_CHAT_ENCRYPTION_KEY desde tu copia segura; generar otra dejaría ilegibles los datos.', 'bsc-providers__note bsc-providers__note--alert'));
      if (e.configured && !e.usable) box.append(node('p', 'La clave presente no tiene la forma que el módulo exige (base64 de al menos 32 bytes). Corrígela en el servidor: desde aquí no se reemplaza.', 'bsc-providers__note'));
      if (e.configured) return;
      if (!e.can_generate) {
        if (!e.lost) box.append(manualLine(e.name));
        return;
      }
      const actions = node('div', undefined, 'bsc-home__actions');
      const gen = node('button', 'Generar clave');
      gen.type = 'button';
      gen.dataset.generate = '';
      actions.append(gen);
      gen.addEventListener('click', () => {
        const ask = confirmRow('Se generará una clave aleatoria de 32 bytes y se guardará en el archivo del servidor. Solo se puede hacer una vez y no se muestra. ¿Generarla?', 'Sí, generar', generate, () => { ask.row.remove(); actions.hidden = false; gen.focus(); });
        actions.hidden = true;
        actions.after(ask.row);
        ask.focus();
      });
      box.append(actions);
    }

    function paint() {
      renderFile();
      $('[data-providers]').replaceChildren(...data.providers.map(renderProvider));
      renderEncryption();
    }

    // Una acción a la vez: cada envío usa su propia clave de idempotencia.
    async function act(method, path, body, ok) {
      if (blocked || busy) return;
      busy = true;
      let reload = false;
      el.setAttribute('aria-busy', 'true');
      $('[data-notice]').hidden = true;
      try {
        const next = await client.request(path, { method, body, key: uuid() });
        if (!valid(next)) throw new Error('Respuesta no válida.');
        data = next;
        ok();
      } catch (error) {
        if (deny(error)) return;
        reload = failure(error);
      } finally {
        busy = false;
        el.removeAttribute('aria-busy');
      }
      if (reload) await load();
    }
    // Devuelve si conviene volver a leer el estado: el servidor ya cambió de opinión sobre la clave o el archivo.
    function failure(error) {
      say('');
      if (error.status === 400) warn(FORMAT);
      else if (error.status === 409) warn('Esa clave ya la define el servidor, o ya existe, y no se puede cambiar desde aquí.');
      else if (error.status === 503) warn('No se pudo escribir el archivo del servidor. Agrega la línea a mano o revisa los permisos de la carpeta.');
      else warn('No se pudo completar la acción. Revisa la conexión e inténtalo de nuevo.');
      return error.status === 409 || error.status === 503;
    }

    async function saveKey(p, li, input) {
      const value = input.value;
      if (!VALUE.test(value)) {
        input.value = '';
        warn(FORMAT);
        input.focus();
        return;
      }
      const label = LABELS[p.id] || p.id;
      await act('PUT', 'providers/' + encodeURIComponent(p.id), { value }, () => {
        const row = data.providers.find(item => item.id === p.id);
        const fresh = renderProvider(row);
        li.replaceWith(fresh);
        renderFile();
        renderEncryption();
        say('Clave de ' + label + ' guardada.' + (row.connected ? '' : ' ' + NO_ADAPTER + '.'));
        fresh.querySelector('[data-input]')?.focus();
      });
      // Con éxito o con error, el campo no conserva la clave.
      input.value = '';
    }

    async function removeKey(p, li) {
      const label = LABELS[p.id] || p.id;
      await act('DELETE', 'providers/' + encodeURIComponent(p.id), { confirm: true }, () => {
        const row = data.providers.find(item => item.id === p.id);
        const fresh = renderProvider(row);
        li.replaceWith(fresh);
        say('Clave de ' + label + ' borrada.');
        fresh.querySelector('[data-input]')?.focus();
      });
    }

    async function generate() {
      await act('POST', 'providers/encryption/generate', { confirm: true }, () => {
        renderFile();
        $('[data-providers]').replaceChildren(...data.providers.map(renderProvider));
        renderEncryption();
        say('Clave de cifrado generada. No se muestra: queda guardada en el archivo del servidor.');
      });
    }

    async function load() {
      if (blocked || busy) return;
      busy = true;
      el.setAttribute('aria-busy', 'true');
      if (loaded) say('Actualizando…');
      else {
        $('[data-load]').hidden = false;
        $('[data-load-text]').textContent = 'Cargando los proveedores…';
        $('[data-load-retry]').hidden = true;
      }
      try {
        const next = await client.request('providers');
        if (!valid(next)) throw new Error('Respuesta no válida.');
        data = next;
        paint();
        loaded = true;
        $('[data-load]').hidden = true;
        $('[data-main]').hidden = false;
        say('Lista actualizada.');
      } catch (error) {
        if (deny(error)) return;
        if (loaded) {
          say('');
          warn('No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
        } else {
          $('[data-load-text]').textContent = 'No se pudo leer el estado de los proveedores.';
          $('[data-load-retry]').hidden = false;
        }
      } finally {
        busy = false;
        el.removeAttribute('aria-busy');
      }
    }

    $('[data-refresh]').addEventListener('click', () => load());
    $('[data-load-retry]').addEventListener('click', () => load());
    $('[data-notice-close]').addEventListener('click', () => { $('[data-notice]').hidden = true; });
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-providers]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la pantalla de proveedores.'; }
  }
})(globalThis);
