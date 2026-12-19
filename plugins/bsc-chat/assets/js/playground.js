(function (root) {
  'use strict';
  // Campo de pruebas con explicación (ADM06). Todo texto dinámico entra con textContent o .value: ningún dato del
  // servidor se interpreta como HTML. La conversación vive solo en esta página; el servidor no crea hilos, clientes,
  // pedidos ni envíos. Un fallo conserva lo escrito y un reintento reutiliza la misma clave de idempotencia.
  const MAX_TEXT = 600;
  const HISTORY = [5, 128];
  const STATUS = { reply: 'Respuesta automática', suggest: 'Sugerencia (la envía una asesora)', handoff: 'Traspaso a una asesora', skip: 'Plantilla aprobada' };
  const CRITICAL = ['sensitive', 'escape_hatch', 'human_intent'];
  const INTENT_CATEGORY = { greeting: 'saludo', price_concern: 'precio', stock: 'venta', explore: 'venta', compare_sizes: 'venta', lower_spend: 'venta', buy: 'venta' };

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
  const points = (text, max) => Array.from(text).slice(0, max).join('');
  const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
  function money(minor) {
    return '$' + (minor / 100).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' COP';
  }

  // Opciones de versión según lo que existe: lo que no existe se ve pero no se puede elegir.
  function personalityOptions(edition) {
    const published = edition && edition.published, draft = edition && edition.draft;
    return [
      { value: 'published', label: 'Publicada (' + (published ? 'versión ' + published.version : 'ninguna') + ')', disabled: !published },
      { value: 'draft', label: 'Borrador (' + (draft ? 'versión ' + draft.version : 'sin borrador') + ')', disabled: !draft }
    ];
  }
  function guidesOptions(edition) {
    const published = edition && edition.published, draft = edition && edition.draft;
    const kinds = group => plural(group.items, 'tipo de pregunta', 'tipos de pregunta');
    return [
      { value: 'published', label: 'Publicadas (' + (published ? kinds(published) : 'ninguna') + ')', disabled: !published },
      { value: 'draft', label: 'Borrador (' + (draft ? kinds(draft) : 'sin borrador') + ')', disabled: !draft }
    ];
  }

  function guessCase(explanation) {
    const codes = explanation.guards.map(guard => guard.code);
    let category = 'otro';
    if (codes.includes('sensitive')) category = 'salud';
    else if (codes.includes('escape_hatch') || codes.includes('human_intent')) category = 'traspaso';
    else if (explanation.intent.key && INTENT_CATEGORY[explanation.intent.key]) category = INTENT_CATEGORY[explanation.intent.key];
    return { category, route: explanation.outcome.route, critical: codes.some(code => CRITICAL.includes(code)) };
  }

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    const textEl = $('[data-text]'), sendEl = $('[data-send]'), newEl = $('[data-new]'), saveEl = $('[data-save]');
    const logEl = $('[data-messages]'), emptyEl = $('[data-empty]');
    const caseEl = $('[data-case]'), confirmEl = $('[data-confirm]');
    const attempts = new Map();
    const turns = [];
    let loaded = false, blocked = false, locked = el.dataset.simulate !== '1', busy = false, selected = -1, saving = null, notice = null, asking = null;
    let corpus = null;

    function sync() {
      const usable = loaded && !locked && !blocked;
      textEl.disabled = locked || blocked;
      sendEl.disabled = !usable || busy;
      newEl.disabled = busy;
      saveEl.disabled = selected < 0 || locked || busy;
      el.querySelectorAll('[data-setting]').forEach(select => { select.disabled = locked || busy; });
    }

    // Quita todo y explica por qué: sesión vencida o permiso retirado.
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      if (caseEl.open) caseEl.close();
      if (confirmEl.open) confirmEl.close();
      asking?.resolve(false); asking = null;
      $('[data-main]').remove(); caseEl.remove(); confirmEl.remove();
      $('[data-notice]').hidden = true;
      $('[data-load]').hidden = true;
      say(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para usar el campo de pruebas fue retirado.');
      return true;
    }
    // La simulación se apagó: el campo se bloquea y conserva lo escrito.
    function lock() {
      locked = true;
      $('[data-off]').hidden = false;
      $('[data-notice]').hidden = true;
      sync();
    }

    function showNotice(text, retry) {
      notice = { retry: retry || null };
      $('[data-notice-text]').textContent = text;
      $('[data-notice-retry]').hidden = !retry;
      $('[data-notice]').hidden = false;
    }
    function clearNotice() {
      notice = null;
      $('[data-notice]').hidden = true;
      $('[data-notice-text]').textContent = '';
    }

    // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no repite el costo ni duplica el caso.
    async function post(path, body) {
      const sig = path + ' ' + JSON.stringify(body);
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

    // ---- Versiones ----
    function fillSelect(select, options) {
      const previous = select.value;
      select.replaceChildren();
      options.forEach(option => {
        const item = node('option', option.label);
        item.value = option.value;
        item.disabled = option.disabled;
        select.append(item);
      });
      const usable = options.filter(option => !option.disabled).map(option => option.value);
      select.value = usable.includes(previous) ? previous : (usable[0] || options[0].value);
    }
    function applyState(state) {
      fillSelect($('[data-setting="personality"]'), personalityOptions(state.editions && state.editions.personality));
      fillSelect($('[data-setting="guides"]'), guidesOptions(state.editions && state.editions.guides));
      corpus = state.corpus || null;
      if (state.simulate === false) lock();
    }

    async function load() {
      if (locked) return;
      const box = $('[data-load]');
      box.hidden = false;
      $('[data-load-text]').textContent = 'Cargando el campo de pruebas…';
      $('[data-load-retry]').hidden = true;
      try {
        const state = await client.request('playground');
        applyState(state);
        loaded = true;
        box.hidden = true;
        sync();
      } catch (error) {
        if (deny(error)) return;
        $('[data-load-text]').textContent = 'No se pudo leer el estado del campo de pruebas.';
        $('[data-load-retry]').hidden = false;
      }
    }

    // ---- Conversación ----
    function addMessage(role, text) {
      const li = node('li', undefined, 'bsc-playground__message');
      li.dataset.role = role;
      li.append(node('p', text, 'bsc-playground__text'));
      logEl.append(li);
      return li;
    }
    function addTurn(turn) {
      addMessage('client', turn.text);
      const li = addMessage('assistant', turn.reply.text || 'Sin texto: no salió ninguna respuesta.');
      const index = turns.length;
      turns.push({ ...turn, node: li });
      const row = node('div', undefined, 'bsc-playground__meta');
      row.append(node('span', STATUS[turn.reply.status] || turn.reply.status, 'bsc-playground__badge'));
      const button = node('button', 'Ver por qué');
      button.type = 'button';
      button.setAttribute('aria-label', 'Ver por qué: respuesta ' + (index + 1));
      button.setAttribute('aria-controls', 'bsc-playground-explain');
      // En pantallas estrechas la explicación queda debajo del chat: al pedirla se lleva a la vista.
      button.addEventListener('click', () => { select(index); el.querySelector('[data-explain]').scrollIntoView({ block: 'nearest' }); });
      row.append(button);
      li.append(row);
      emptyEl.hidden = true;
      select(index);
    }
    function select(index) {
      selected = index;
      turns.forEach((turn, i) => {
        const button = turn.node.querySelector('button');
        button.setAttribute('aria-pressed', i === index ? 'true' : 'false');
        turn.node.dataset.selected = i === index ? '1' : '0';
      });
      renderExplanation(turns[index].explanation);
      sync();
    }

    function fillList(target, items, empty, build) {
      target.replaceChildren();
      if (!items.length) { target.textContent = empty; return; }
      const list = node('ul', undefined, 'bsc-playground__list');
      items.forEach(item => list.append(build(item)));
      target.append(list);
    }
    function renderExplanation(x) {
      $('[data-explain-empty]').hidden = true;
      $('[data-facts]').hidden = false;
      const fact = name => $('[data-fact="' + name + '"]');
      const intent = fact('intent');
      intent.replaceChildren(node('strong', x.intent.label), document.createTextNode(' · ' + x.intent.origin_label));
      const autonomy = fact('autonomy');
      autonomy.replaceChildren(node('strong', x.autonomy.label), node('p', x.autonomy.effect));
      fillList(fact('tools'), x.tools, 'Ninguna', tool => node('li', tool.label));
      fillList(fact('sources'), x.sources, 'Ninguna', source => {
        const li = node('li', source.title + ' · ' + source.origin);
        if (source.source) li.append(node('small', source.source, 'bsc-playground__source'));
        return li;
      });
      const guards = fact('guards');
      guards.replaceChildren();
      if (!x.guards.length) guards.textContent = 'Ningún guardia se activó: la respuesta salió tal cual la revisó el servidor.';
      x.guards.forEach(guard => {
        const box = node('div', undefined, 'bsc-playground__guard');
        box.append(node('strong', guard.label), node('p', guard.reason));
        if (guard.violations.length) {
          const list = node('ul', undefined, 'bsc-playground__list');
          guard.violations.forEach(violation => list.append(node('li', violation.label)));
          box.append(list);
        }
        if (guard.discarded) {
          box.append(node('p', 'Texto descartado', 'bsc-playground__label'));
          const quote = node('blockquote', guard.discarded, 'bsc-playground__quote');
          quote.dataset.discarded = '';
          box.append(quote, node('p', 'La clienta no lo vio: salió la plantilla de traspaso.', 'bsc-playground__note'));
        }
        guards.append(box);
      });
      const cost = fact('cost');
      cost.replaceChildren();
      if (x.cost.minor === null || !x.cost.calls) {
        cost.textContent = 'No llamó al modelo: sin costo.';
      } else {
        cost.append(node('strong', money(x.cost.minor)), node('p', 'Aproximado · ' + plural(x.cost.calls, 'llamada', 'llamadas') + ' · ' + x.cost.input_tokens + ' tokens de entrada y ' + x.cost.output_tokens + ' de salida.'));
        if (!x.cost.complete) cost.append(node('p', 'Algún consumo no se pudo medir: el costo real puede ser mayor.', 'bsc-playground__note'));
      }
      const editions = fact('editions');
      const line = (name, edition, published) => node('p', name + ': ' + (edition.edition === 'draft' ? 'borrador' : published) + (edition.version ? ', versión ' + edition.version : ''));
      editions.replaceChildren(line('Personalidad', x.editions.personality, 'publicada'), line('Guías', x.editions.guides, 'publicadas'));
    }

    function resetConversation() {
      turns.length = 0;
      selected = -1;
      logEl.replaceChildren();
      emptyEl.hidden = false;
      $('[data-explain-empty]').hidden = false;
      $('[data-facts]').hidden = true;
      attempts.clear();
      clearNotice();
      sync();
    }

    function history() {
      return turns.slice(-HISTORY[0]).map(turn => points(turn.text, HISTORY[1]));
    }

    async function submit() {
      if (locked || blocked || busy || !loaded) return;
      const text = textEl.value.trim();
      if (!text) { say('Escribe un mensaje antes de enviar.'); return; }
      if (Array.from(text).length > MAX_TEXT) { say('El mensaje pasa de ' + MAX_TEXT + ' caracteres.'); return; }
      const body = {
        text,
        channel: $('[data-setting="channel"]').value,
        personality: $('[data-setting="personality"]').value,
        guides: $('[data-setting="guides"]').value,
        history: history()
      };
      busy = true;
      say('El asistente está respondiendo…');
      sync();
      try {
        const result = await post('playground/turn', body);
        clearNotice();
        addTurn({ text, channel: body.channel, reply: result.reply, explanation: result.explanation });
        textEl.value = '';
        say('');
      } catch (error) {
        say('');
        if (!deny(error)) {
          if (error.status === 409) lock();
          else showNotice('No se pudo obtener la respuesta del asistente. Tu mensaje sigue en el campo: puedes reintentar.', submit);
        }
      } finally {
        busy = false;
        if (!blocked) { sync(); if (!locked) textEl.focus(); }
      }
    }

    // ---- Guardar el caso ----
    function openCase() {
      if (selected < 0 || saving) return;
      const turn = turns[selected];
      const guess = guessCase(turn.explanation);
      $('[data-case-text]').textContent = turn.text;
      $('[data-case-category]').value = guess.category;
      $('[data-case-route]').value = guess.route;
      $('[data-case-critical]').checked = guess.critical;
      $('[data-case-notice]').hidden = true;
      $('[data-case-retry]').hidden = true;
      saving = { turn, origin: saveEl };
      caseEl.showModal();
      $('[data-case-category]').focus();
    }
    function closeCase() {
      if (caseEl.open) caseEl.close();
    }
    function caseClosed() {
      const origin = saving && saving.origin;
      saving = null;
      if (origin && origin.isConnected && !origin.disabled) origin.focus();
    }
    async function saveCase() {
      if (!saving || saving.busy) return;
      saving.busy = true;
      const buttons = caseEl.querySelectorAll('button');
      buttons.forEach(button => { button.disabled = true; });
      const body = {
        text: saving.turn.text,
        channel: saving.turn.channel,
        category: $('[data-case-category]').value,
        expect_route: $('[data-case-route]').value,
        critical: $('[data-case-critical]').checked
      };
      try {
        const result = await post('playground/cases', body);
        corpus = { total: result.total };
        const message = result.created === false ? 'Ese caso ya estaba en el corpus.' : 'Caso guardado en el corpus. Ahora tiene ' + plural(result.total, 'caso', 'casos') + '.';
        saving.busy = false;
        buttons.forEach(button => { button.disabled = false; });
        closeCase();
        say(message);
      } catch (error) {
        buttons.forEach(button => { button.disabled = false; });
        if (saving) saving.busy = false;
        if (deny(error)) return;
        $('[data-case-notice-text]').textContent = 'No se pudo guardar el caso. Tu selección se conserva: puedes reintentar.';
        $('[data-case-notice]').hidden = false;
        $('[data-case-retry]').hidden = false;
      }
    }

    // ---- Confirmación para empezar de nuevo ----
    function ask() {
      if (asking) return Promise.resolve(false);
      return new Promise(resolve => {
        asking = { resolve, origin: document.activeElement };
        confirmEl.showModal();
        $('[data-confirm-cancel]').focus();
      });
    }
    function answer(value) {
      if (!asking) return;
      const { resolve, origin } = asking;
      asking = null;
      if (confirmEl.open) confirmEl.close();
      if (origin && origin.isConnected && !origin.disabled) origin.focus();
      resolve(value);
    }

    // ---- Eventos ----
    $('[data-composer]').addEventListener('submit', event => { event.preventDefault(); submit(); });
    textEl.addEventListener('keydown', event => {
      if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !event.ctrlKey && !event.altKey && !event.metaKey) {
        event.preventDefault();
        submit();
      }
    });
    newEl.addEventListener('click', async () => {
      if (!turns.length) { resetConversation(); return; }
      if (await ask()) { resetConversation(); textEl.focus(); }
    });
    saveEl.addEventListener('click', openCase);
    $('[data-case-form]').addEventListener('submit', event => { event.preventDefault(); saveCase(); });
    $('[data-case-retry]').addEventListener('click', saveCase);
    $('[data-case-cancel]').addEventListener('click', closeCase);
    caseEl.addEventListener('close', caseClosed);
    $('[data-confirm-ok]').addEventListener('click', () => answer(true));
    $('[data-confirm-cancel]').addEventListener('click', () => answer(false));
    confirmEl.addEventListener('cancel', event => { event.preventDefault(); answer(false); });
    $('[data-notice-close]').addEventListener('click', clearNotice);
    $('[data-notice-retry]').addEventListener('click', () => { if (notice && notice.retry) notice.retry(); });
    $('[data-load-retry]').addEventListener('click', load);
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    sync();
    load();
  }
  const el = document.querySelector('[data-bsc-playground]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar el campo de pruebas.'; }
  }
})(globalThis);
