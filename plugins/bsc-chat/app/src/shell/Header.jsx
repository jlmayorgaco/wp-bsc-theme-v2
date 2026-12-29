// Cabecera común con modo, cola, pausa, menú de secciones y salida a WordPress.
// La pausa pide confirmación y alcance (todo o un canal) y escribe canal por canal con clave de idempotencia.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { isFatal, uuid } from '../api.js';
import { hrefOf } from '../router.js';
import { Sections } from './Nav.jsx';
import { DemoChoice, DemoSelector } from '../sections/simulation/DemoSelector.jsx';

export const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Web' };
export const MODES = { off: 'Apagado', simulation: 'Simulación', supervised: 'Supervisado', auto: 'Automático' };
export const channelName = (channel) => CHANNELS[channel] || 'Canal';

export function duration(seconds) {
  if (seconds < 60) return seconds + ' s';
  const minutes = Math.floor(seconds / 60);
  return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
}

/** «WhatsApp», «WhatsApp e Instagram». */
export function names(list) {
  const items = list.map((c) => channelName(c.channel));
  if (items.length < 2) return items.join('');
  const last = items[items.length - 1];
  return items.slice(0, -1).join(', ') + (/^[iI]/.test(last) ? ' e ' : ' y ') + last;
}

/** Estado de un destino con las mismas palabras en todo el panel. `paused` nulo es «sin leer»: nunca se da por activo. */
export function stateWord(c) {
  return c.paused === null || c.paused === undefined ? 'sin leer' : c.paused ? 'en pausa' : 'activo';
}

/** Estado de todos los destinos, Web incluido. Sin lectura del servidor no afirma nada. */
export function stateLine(channels, known) {
  if (!known) return 'Estado sin leer: no se sabe qué canales están en pausa.';
  return channels.map((c) => channelName(c.channel) + ' ' + stateWord(c)).join(' · ');
}

/** Canales a los que aplica la acción: los que no están en pausa (pausar) o sí lo están (reanudar), dentro del alcance. */
function eligible(channels, intent, scope) {
  // Un destino sin leer (paused nulo) no se ofrece ni para pausar ni para reanudar: no se actúa a ciegas.
  return channels.filter((c) => (intent === 'pause' ? c.paused === false : c.paused === true) && (scope === 'all' || c.channel === scope));
}

/** Espera máxima por la respuesta de una pausa antes de dar el resultado por incierto. */
const PAUSE_TIMEOUT = 15000;
const REVOKED = 'Ya no tienes permiso para pausar o reanudar el bot.';

/** Una respuesta del servidor (403, 409) es definitiva: no se aplicó. Cualquier otra falla deja el resultado incierto. */
const definite = (error) => error.status === 403 || error.status === 409;

function PauseDialog({ client, control, intent, initialScope, attempts, identity, pending, onClose }) {
  const ref = useRef(null);
  const latest = useRef(control);
  latest.current = control;
  const [scope, setScope] = useState(initialScope);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState(pending.current ? uncertainNote(pending.current.channel) : '');
  // Lo que la pantalla sabe del canal mientras se escribe o se comprueba; el resto sale del estado leído del servidor.
  const [marks, setMarks] = useState({});
  // Resultado incierto: mientras no se lea el estado real no se ofrece otro envío.
  const [unsure, setUnsureState] = useState(pending.current);
  const pausing = intent === 'pause';
  const summary = control.summary;
  const all = summary ? summary.channels : [];
  const channels = eligible(all, intent, 'all');
  const targets = scope === 'all' ? channels : channels.filter((c) => c.channel === scope);
  const scopeNames = names(targets);
  const untouched = all.filter((c) => !targets.includes(c));
  const rest = untouched.length ? ' No cambia: ' + untouched.map((c) => channelName(c.channel) + ' (' + stateWord(c) + ')').join(', ') + '.' : '';
  const webNote = targets.some((c) => c.channel === 'web') ? ' En Web solo se detiene el bot; las asesoras siguen respondiendo.' : '';
  const canSubmit = !busy && !unsure && targets.length > 0 && Boolean(summary) && summary.can_pause !== false;
  const options = [['all', 'Todos los canales'], ...channels.map((c) => [c.channel, channelName(c.channel)])];

  function setUnsure(value) {
    pending.current = value;
    setUnsureState(value);
  }

  useEffect(() => {
    const dialog = ref.current;
    dialog.showModal();
    const checked = dialog.querySelector('input:checked');
    if (checked) checked.focus();
    return () => { if (dialog.open) dialog.close(); };
  }, []);

  // Permiso retirado durante el diálogo (o sesión caída): se cierra sin pedir nada a la usuaria.
  useEffect(() => {
    if (!summary) {
      onClose();
    } else if (summary.can_pause === false) {
      control.announce(REVOKED);
      onClose();
    }
  }, [summary]);

  /** Dice qué pasó con `current` a partir del estado leído del servidor. Nunca supone un resultado. */
  function conclude(read, current, error, done, total) {
    const updated = read.channels.find((c) => c.channel === current);
    setMarks({});
    setUnsure(null);
    if (updated && updated.paused === pausing) {
      const remaining = eligible(read.channels, intent, scope).length;
      setNote(channelName(current) + (pausing ? ' ya está en pausa.' : ' ya está activo.') +
        (remaining ? ' Quedan canales pendientes. Revisa el alcance antes de continuar.' : ' Puedes cerrar esta ventana.'));
    } else if (error.status === 403 || error.status === 409) {
      const base = error.status === 409
        ? 'El canal cambió o tiene incidencias pendientes de revisión.'
        : 'No se pudo cambiar ' + channelName(current) + ': sin permiso sobre ese canal.';
      setNote(base + (done > 0 ? ' Se aplicó a ' + done + ' de ' + total + ' canales.' : ' No se aplicó ningún cambio.'));
    } else {
      setNote('El cambio no llegó a aplicarse: ' + channelName(current) + (updated && updated.paused ? ' sigue en pausa.' : ' sigue activo.') +
        (done > 0 ? ' Se aplicó a ' + done + ' de ' + total + ' canales.' : '') + ' Puedes volver a intentarlo.');
    }
  }

  /** Lee el estado real tras un fallo. Si la lectura también falla, bloquea el reenvío hasta poder leer. */
  async function settle(current, error, done, total) {
    setMarks({ [current]: 'Comprobando' });
    setNote('Comprobando el estado del canal…');
    const result = await control.refresh();
    if (result.type === 'data') {
      if (result.data.can_pause !== false) conclude(result.data, current, error, done, total);
      return;
    }
    if (isFatal(result.error)) return; // sesión o permiso: el efecto de arriba cierra el diálogo
    if (definite(error)) {
      setMarks({});
      setNote((error.status === 409 ? 'El canal cambió o tiene incidencias pendientes de revisión.' : 'No se pudo cambiar ' + channelName(current) + ': sin permiso sobre ese canal.') +
        (done > 0 ? ' Se aplicó a ' + done + ' de ' + total + ' canales.' : ' No se aplicó ningún cambio.'));
      return;
    }
    setMarks({ [current]: 'Sin confirmar' });
    setUnsure({ channel: current, error, done, total });
    setNote(uncertainNote(current));
  }

  async function recheck() {
    if (!unsure || busy) return;
    setBusy(true);
    try {
      await settle(unsure.channel, unsure.error, unsure.done, unsure.total);
    } finally {
      setBusy(false);
    }
  }

  async function submit(event) {
    event.preventDefault();
    if (!canSubmit) return;
    setBusy(true);
    setNote('Aplicando…');
    let done = 0;
    let current = null;
    try {
      for (const c of targets) {
        // Quien llega aquí con el permiso retirado a mitad de camino no escribe nada más.
        if (!latest.current.summary || latest.current.summary.can_pause === false) return;
        current = c.channel;
        setMarks({ [c.channel]: 'Aplicando' });
        const signature = identity + ':' + c.channel + ':' + c.version + ':' + pausing;
        if (!attempts.has(signature)) attempts.set(signature, uuid());
        await client.post('pause', { channel: c.channel, version: c.version, paused: pausing }, { key: attempts.get(signature), timeout: PAUSE_TIMEOUT });
        attempts.delete(signature);
        done += 1;
      }
      setMarks({});
      onClose();
      const result = await control.refresh();
      if (result.type === 'data') {
        const everything = scope === 'all';
        const left = ' Lo pendiente queda en revisión y no se reenvía solo.';
        control.announce(pausing
          ? (everything ? 'Bot en pausa en ' + scopeNames + '.' : 'Canal ' + channelName(scope) + ' en pausa.') + webNote + rest
          : (everything ? 'Bot reanudado en ' + scopeNames + '.' + left : 'Canal ' + channelName(scope) + ' reanudado.' + left));
      }
    } catch (error) {
      // Un 403 de /pause es del canal (alcance); el permiso de lectura lo decide la recarga de abajo.
      if (error.status === 401) {
        control.fail(error);
        onClose();
        return;
      }
      await settle(current, error, done, targets.length);
    } finally {
      setBusy(false);
    }
  }

  return (
    <dialog
      className="bsc-app__dialog"
      ref={ref}
      aria-labelledby="bsc-app-dialog-title"
      onCancel={(event) => { event.preventDefault(); if (!busy) onClose(); }}
    >
      <form method="dialog" onSubmit={submit}>
        <h2 id="bsc-app-dialog-title">{pausing ? 'Pausar bot' : 'Reanudar bot'}</h2>
        <p>
          {pausing
            ? 'El bot deja de responder solo en el alcance elegido. Las asesoras siguen atendiendo desde Conversaciones. Queda registrado quién pausó y cuándo.'
            : 'Se comprueba el canal antes de reanudar. Al reanudar no se reenvía lo pendiente: queda en revisión hasta que una asesora lo apruebe.'}
        </p>
        <fieldset>
          <legend>Alcance</legend>
          {options.map(([value, label]) => (
            <label key={value}>
              <input type="radio" name="bsc-app-scope" value={value} checked={scope === value} onChange={() => setScope(value)} disabled={busy} />
              {' ' + label}
            </label>
          ))}
        </fieldset>
        <p data-affected>
          {targets.length === 0
            ? 'No hay nada que cambiar en este alcance.'
            : (pausing ? 'Se pausará: ' : 'Se reanudará: ') + scopeNames + '.' + (pausing ? webNote : '') + rest}
        </p>
        <ul className="bsc-app__scope" aria-label="Estado por canal" data-scope-list>
          {all.map((c) => (
            <li key={c.channel} data-scope-channel={c.channel}>
              {channelName(c.channel) + ': ' + (marks[c.channel] || (c.paused === null ? 'Sin leer: el bot no responde solo' : c.paused ? 'En pausa' : 'Activo'))}
            </li>
          ))}
        </ul>
        <p role="status" aria-live="polite" data-pause-note>{note}</p>
        <div className="bsc-app__actions">
          <button type="button" className="bsc-app__button" onClick={() => { if (!busy) onClose(); }}>Cancelar</button>
          {unsure ? (
            <button type="button" className="bsc-app__button bsc-app__button--solid" disabled={busy} aria-busy={busy ? 'true' : undefined} onClick={recheck}>Comprobar de nuevo</button>
          ) : (
            <button type="submit" className="bsc-app__button bsc-app__button--solid" disabled={!canSubmit} aria-busy={busy ? 'true' : undefined}>{pausing ? 'Confirmar pausa' : 'Confirmar reanudación'}</button>
          )}
        </div>
      </form>
    </dialog>
  );
}

function uncertainNote(channel) {
  return 'No se pudo confirmar el cambio en ' + channelName(channel) + ' ni leer su estado. No se vuelve a enviar hasta comprobarlo.';
}

export function Header({ config, index, client, control, active, simulation, onSearch }) {
  const { summary } = control;
  const attempts = useRef(new Map());
  // Resultado incierto de una pausa: sobrevive al cierre del diálogo hasta leer el estado real.
  const pending = useRef(null);
  const pauseButton = useRef(null);
  const [dialog, setDialog] = useState(null);
  const [scenario, setScenario] = useState(simulation?.demo?.scenario || 'tienda_completa');
  useEffect(() => { if (simulation?.demo?.scenario) setScenario(simulation.demo.scenario); }, [simulation?.demo?.scenario]);
  const [choosing, setChoosing] = useState(false);
  const selector = simulation ? { ...simulation, onChoose: () => setChoosing(true) } : null;
  const mode = summary?.mode || config.mode;
  const attention = summary ? summary.attention : null;
  const channels = summary ? summary.channels : [];
  const allPaused = eligible(channels, 'pause', 'all').length === 0 && eligible(channels, 'resume', 'all').length > 0;
  const pauseLabel = !summary ? 'Estado del bot' : allPaused ? 'Reanudar bot' : 'Pausar bot';
  const pauseShort = !summary ? 'Estado' : allPaused ? 'Reanudar' : 'Pausar';
  const inbox = index.tabs.find((tab) => tab.section === 'conversaciones' && tab.first);
  const queue = attention
    ? attention.waiting + ' en espera' + (attention.oldest_seconds === null ? '' : ' · ' + duration(attention.oldest_seconds))
    : 'Cola sin datos';

  function open(intent, scope, opener) {
    if (dialog || !summary || summary.can_pause === false || eligible(channels, intent, 'all').length === 0) return;
    setDialog({ intent, scope, opener });
  }
  // Con el diálogo modal abierto el resto de la página está inerte: el foco vuelve cuando ya se desmontó.
  const returnTo = useRef(null);
  useEffect(() => {
    if (dialog === null && returnTo.current) {
      const target = returnTo.current.isConnected ? returnTo.current : pauseButton.current;
      returnTo.current = null;
      if (target) target.focus();
    }
  }, [dialog]);
  function close() {
    returnTo.current = dialog && dialog.opener ? dialog.opener : pauseButton.current;
    setDialog(null);
  }

  // Reanudar un solo canal se pide desde la tarjeta de Canales de Inicio.
  useEffect(() => control.onResume((channel, opener) => open('resume', channel, opener)));

  return (
    <header className="bsc-app__bar">
      <a className="bsc-app__brand" href={config.adminUrl} aria-label="BSC, volver al administrador">
        <svg width="34" height="22" viewBox="0 0 36 22" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" aria-hidden="true">
          <path d="M1 3q3-3 6 0t6 0 6 0 6 0 6 0 4 0M1 10q3-3 6 0t6 0 6 0 6 0 6 0 4 0M1 17q3-3 6 0t6 0 6 0 6 0 6 0 4 0" />
        </svg>
        BSC
      </a>
      <span className="bsc-app__pill" data-mode-value={mode}>{MODES[mode] || MODES.off}</span>
      {inbox ? <a className="bsc-app__queue" href={hrefOf(inbox)}>{queue}</a> : <span className="bsc-app__queue">{queue}</span>}
      {config.canConfigure ? (
        <button
          type="button"
          className="bsc-app__button bsc-app__button--pause"
          aria-label={pauseLabel}
          title={stateLine(channels, Boolean(summary))}
          ref={pauseButton}
          hidden={summary?.can_pause === false || (Boolean(summary) && channels.length === 0)}
          disabled={!summary}
          onClick={(event) => open(allPaused ? 'resume' : 'pause', 'all', event.currentTarget)}
        >
          {/* Hasta saber el estado real no se afirma «Pausar»: texto neutro y ancho reservado por CSS.
              En móvil se muestra la versión corta («Reanudar»), con texto y no solo un icono que parece un reproductor. */}
          <span className="bsc-app__label-long">{pauseLabel}</span>
          <span className="bsc-app__label-short" aria-hidden="true">{pauseShort}</span>
          <svg className="bsc-conv__pause-icon" width="18" height="18" viewBox="0 0 18 18" fill="currentColor" aria-hidden="true">
            <path d={allPaused ? 'M4 2 16 9 4 16Z' : 'M4 3h3v12H4zm7 0h3v12h-3z'} />
          </svg>
        </button>
      ) : null}
      {selector ? <DemoSelector {...selector} /> : null}
      <Sections index={index} active={active} simulation={selector} onSearch={onSearch} />
      {choosing && simulation?.allowed ? (
        <DemoChoice {...simulation} scenario={scenario} setScenario={setScenario} onClose={() => setChoosing(false)} />
      ) : null}
      {dialog ? <PauseDialog client={client} control={control} intent={dialog.intent} initialScope={dialog.scope} attempts={attempts.current} identity={config.userId} pending={pending} onClose={close} /> : null}
    </header>
  );
}
