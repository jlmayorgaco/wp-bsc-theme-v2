(function (root) {
  'use strict';
  // Centro de control (ADM01). Todo el texto dinámico entra con textContent: ningún dato del servidor se interpreta como HTML.
  const REFRESH_MS = 30000;
  const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
  const MODES = { off: 'Apagado', simulation: 'Simulación', supervised: 'Supervisado', auto: 'Automático' };
  const STATES = { active: 'Activo', paused: 'En pausa', down: 'Caído' };
  const ACTIONS = { inbox: 'Ver conversaciones', channels: 'Ver qué hacer', assistant: 'Revisar el tope' };
  const CAUSES = {
    channel_down: c => c + ' está desconectado. Sin conexión no hay respuestas automáticas.',
    inbound_down: c => c + ' no está recibiendo mensajes.',
    queue_lagging: c => 'Hay una cola atrasada en ' + c + ': los mensajes tardan en salir.',
    failed_jobs: c => c + ' tiene envíos fallidos pendientes de reintento.',
    review_pending: c => c + ' necesita revisión antes de reanudar.',
    attention_unavailable: () => 'No se pudo leer la cola de espera.',
    spend_unavailable: () => 'No se pudo leer el gasto de IA.',
    budget_near: () => 'El gasto de IA está cerca del tope diario.',
    budget_exhausted: () => 'Se alcanzó el tope diario de IA: el bot deja de clasificar y la atención pasa a manual.'
  };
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
  function usd(micro) {
    return 'US$ ' + (micro / 1e6).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  const name = channel => CHANNELS[channel] || 'Canal';

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const status = text => { $('[data-status]').textContent = text; };
    const dialog = $('[data-dialog]');
    const canConfigure = el.dataset.configure === '1' && dialog !== null;
    const target = key => el.querySelector('a[data-target="' + key + '"]')?.getAttribute('href') || '';
    let summary = null, read = null, timer = 0, blocked = false, busy = false, opener = null, intent = null;
    const attempts = new Map();

    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true; read?.abort(); root.clearTimeout(timer); summary = null;
      if (dialog?.open) dialog.close();
      dialog?.remove();
      el.querySelectorAll('[data-pause-open]').forEach(n => n.remove());
      $('[data-channels]').replaceChildren();
      $('[data-content]').hidden = true; $('[data-retry]').hidden = true; $('[data-manual]').hidden = true;
      status(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso de Chat BSC fue retirado.');
      return true;
    }
    function render() {
      const data = summary;
      const channels = data.channels;
      $('[data-content]').hidden = false;
      const pill = $('[data-mode-pill]');
      pill.textContent = MODES[data.mode] || MODES.off; pill.dataset.modeValue = data.mode;
      const attention = data.attention;
      $('[data-queue-summary]').textContent = attention ? attention.waiting + ' en espera' + (attention.oldest_seconds === null ? '' : ' · ' + duration(attention.oldest_seconds)) : 'Cola sin datos';
      $('[data-waiting]').textContent = attention ? String(attention.waiting) : 'Sin datos';
      $('[data-oldest]').textContent = attention ? (attention.oldest_seconds === null ? 'Nadie espera' : duration(attention.oldest_seconds)) : 'Sin datos';
      $('[data-with-agent]').textContent = attention ? String(attention.with_agent) : 'Sin datos';
      const stamps = channels.map(c => Date.parse(c.checked_at)).filter(Number.isFinite);
      $('[data-fresh]').textContent = stamps.length
        ? 'Datos de las ' + new Date(Math.max(...stamps)).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', timeZone: 'America/Bogota' })
        : 'Frescura: sin datos';
      const spend = data.spend, meter = $('[data-meter]');
      meter.hidden = !spend || spend.percent === null;
      if (!spend) $('[data-spend]').textContent = 'Sin datos';
      else if (spend.percent === null) $('[data-spend]').textContent = usd(spend.spent_micro) + ' · sin tope definido';
      else { $('[data-spend]').textContent = usd(spend.spent_micro) + ' de ' + usd(spend.cap_micro) + ' · ' + spend.percent + ' %'; meter.value = Math.min(100, spend.percent); }
      $('[data-manual]').hidden = !data.degraded;
      renderChannels(channels);
      const alerts = $('[data-alerts]');
      alerts.replaceChildren();
      data.alerts.forEach(a => {
        const make = CAUSES[a.code];
        if (!make) return;
        const item = node('li', undefined, 'bsc-home__alert'); item.dataset.severity = a.severity;
        item.append(node('span', a.severity === 'critical' ? 'Urgente' : 'Aviso', 'bsc-home__badge'), node('span', make(name(a.channel))));
        const url = a.target ? target(a.target) : '';
        if (url) { const link = node('a', ACTIONS[a.target] || 'Ver'); link.href = url; item.append(link); }
        alerts.append(item);
      });
      $('[data-no-alerts]').hidden = alerts.children.length > 0;
      const open = $('[data-pause-open]');
      if (open) {
        const allPaused = channels.length > 0 && channels.every(c => c.paused);
        open.textContent = allPaused ? 'Reanudar bot' : 'Pausar bot';
        open.hidden = channels.length === 0;
        open.disabled = busy;
      }
    }
    function renderChannels(channels) {
      const list = $('[data-channels]');
      list.replaceChildren();
      $('[data-empty]').hidden = channels.length > 0;
      if (channels.length === 0) return;
      Object.keys(CHANNELS).forEach(key => {
        const c = channels.find(x => x.channel === key);
        const row = node('li', undefined, 'bsc-home__channel'); row.dataset.channelRow = key;
        const state = c ? c.state : 'inactive';
        row.dataset.state = state;
        row.append(node('strong', CHANNELS[key]), node('span', c ? STATES[c.state] || 'Sin datos' : 'Sin activar', 'bsc-home__state'));
        if (c && c.queue_lag_seconds > 0) row.append(node('small', 'Cola: ' + duration(c.queue_lag_seconds) + ' de demora'));
        if (c && canConfigure && c.paused) {
          const resume = node('button', 'Reanudar', 'bsc-home__row-action');
          resume.type = 'button'; resume.setAttribute('aria-label', 'Reanudar canal ' + CHANNELS[key]);
          resume.addEventListener('click', () => openDialog('resume', key, resume));
          row.append(resume);
        }
        list.append(row);
      });
    }
    async function load(first) {
      if (blocked) return;
      read?.abort(); root.clearTimeout(timer);
      const mine = read = new AbortController();
      try {
        const data = await client.request('control', { signal: mine.signal });
        if (mine !== read) return;
        summary = data; $('[data-retry]').hidden = true; status(''); render();
      } catch (error) {
        if (error.name === 'AbortError' || mine !== read || deny(error)) return;
        $('[data-retry]').hidden = false;
        status(summary ? 'No se pudo actualizar. Se muestran los últimos datos.' : 'No se pudo cargar el centro de control.');
      }
      if (!blocked && mine === read) timer = root.setTimeout(() => load(false), REFRESH_MS);
    }
    // Pausa y reanudación: alcance explícito y confirmación antes de escribir.
    function eligible(mode, scope) {
      return summary.channels.filter(c => (mode === 'pause' ? !c.paused : c.paused) && (scope === 'all' || c.channel === scope));
    }
    function openDialog(mode, scope, origin) {
      if (!summary || blocked || busy || !dialog) return;
      opener = origin; intent = mode;
      const pausing = mode === 'pause';
      const channels = eligible(mode, 'all');
      if (channels.length === 0) return;
      $('[data-dialog-title]').textContent = pausing ? 'Pausar bot' : 'Reanudar bot';
      $('[data-dialog-text]').textContent = pausing
        ? 'El bot deja de responder solo en el alcance elegido. Las asesoras siguen atendiendo desde Conversaciones. Queda registrado quién pausó y cuándo.'
        : 'Se comprueba el canal antes de reanudar. Al reanudar no se reenvía lo pendiente: queda en revisión hasta que una asesora lo apruebe.';
      $('[data-confirm]').textContent = pausing ? 'Confirmar pausa' : 'Confirmar reanudación';
      $('[data-dialog-status]').textContent = '';
      const fieldset = $('[data-scope]');
      fieldset.querySelectorAll('label').forEach(n => n.remove());
      const options = [['all', 'Todos los canales'], ...channels.map(c => [c.channel, name(c.channel)])];
      options.forEach(([value, label]) => {
        const wrap = node('label'); const input = document.createElement('input');
        input.type = 'radio'; input.name = 'bsc-home-scope'; input.value = value; input.checked = value === scope;
        wrap.append(input, document.createTextNode(' ' + label)); fieldset.append(wrap);
      });
      dialog.showModal();
      fieldset.querySelector('input:checked').focus();
    }
    function closeDialog() {
      if (dialog.open) dialog.close();
      const back = opener?.isConnected ? opener : $('[data-pause-open]');
      back?.focus();
    }
    async function submit(event) {
      event.preventDefault();
      if (busy || blocked || !summary) return;
      const scope = dialog.querySelector('input:checked')?.value || 'all';
      const pausing = intent === 'pause';
      const targets = eligible(intent, scope);
      const confirm = $('[data-confirm]'), note = $('[data-dialog-status]');
      busy = true; confirm.disabled = true; note.textContent = 'Aplicando…';
      let done = 0, current = null;
      try {
        for (const c of targets) {
          current = c.channel;
          const sig = c.channel + ':' + c.version + ':' + pausing;
          if (!attempts.has(sig)) attempts.set(sig, uuid());
          await client.request('pause', { method: 'POST', body: { channel: c.channel, version: c.version, paused: pausing }, key: attempts.get(sig) });
          attempts.delete(sig); done++;
        }
        closeDialog();
        await load();
        if (!blocked) {
          const all = scope === 'all';
          status(pausing
            ? (all ? 'Bot en pausa en todos los canales.' : 'Canal ' + name(scope) + ' en pausa.')
            : (all ? 'Bot reanudado. Lo pendiente queda en revisión y no se reenvía solo.' : 'Canal ' + name(scope) + ' reanudado. Lo pendiente queda en revisión y no se reenvía solo.'));
        }
      } catch (error) {
        // Un 403 de /pause es del canal (alcance); el permiso de lectura lo decide la recarga de abajo.
        if (error.status === 401 && deny(error)) return;
        const base = error.status === 409
          ? 'El canal cambió o tiene incidencias pendientes de revisión.'
          : error.status === 403
            ? 'No se pudo cambiar ' + name(current) + ': sin permiso sobre ese canal.'
            : 'No se pudo completar.';
        note.textContent = base + (done > 0 ? ' Se aplicó a ' + done + ' de ' + targets.length + ' canales.' : ' No se aplicó ningún cambio.') + ' Revisa el estado y vuelve a intentar.';
        await load();
      } finally {
        busy = false; confirm.disabled = false;
        if (!blocked && summary) render();
      }
    }
    $('[data-retry]').addEventListener('click', () => { status('Cargando centro de control…'); load(true); });
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    if (canConfigure) {
      const open = $('[data-pause-open]');
      open.addEventListener('click', () => openDialog(open.textContent === 'Reanudar bot' ? 'resume' : 'pause', 'all', open));
      $('[data-cancel]').addEventListener('click', closeDialog);
      dialog.addEventListener('cancel', event => { event.preventDefault(); if (!busy) closeDialog(); });
      $('[data-form]').addEventListener('submit', submit);
    } else {
      dialog?.remove();
    }
    load(true);
  }
  const el = document.querySelector('[data-bsc-home]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar el centro de control.'; }
  }
})(globalThis);
