// Cabecera común con modo, cola, pausa, menú de secciones y salida a WordPress.
// La pausa pide confirmación y alcance (todo o un canal) y escribe canal por canal con clave de idempotencia.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../api.js';
import { hrefOf } from '../router.js';
import { Sections } from './Nav.jsx';

export const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
export const MODES = { off: 'Apagado', simulation: 'Simulación', supervised: 'Supervisado', auto: 'Automático' };
export const channelName = (channel) => CHANNELS[channel] || 'Canal';

export function duration(seconds) {
  if (seconds < 60) return seconds + ' s';
  const minutes = Math.floor(seconds / 60);
  return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
}

/** Canales a los que aplica la acción: los que no están en pausa (pausar) o sí lo están (reanudar), dentro del alcance. */
function eligible(channels, intent, scope) {
  return channels.filter((c) => (intent === 'pause' ? !c.paused : c.paused) && (scope === 'all' || c.channel === scope));
}

function PauseDialog({ client, control, intent, initialScope, attempts, onClose }) {
  const ref = useRef(null);
  const [scope, setScope] = useState(initialScope);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const pausing = intent === 'pause';
  const channels = eligible(control.summary ? control.summary.channels : [], intent, 'all');
  const targets = scope === 'all' ? channels : channels.filter((c) => c.channel === scope);
  const canSubmit = !busy && targets.length > 0 && control.summary?.can_pause !== false;
  const options = [['all', 'Todos los canales'], ...channels.map((c) => [c.channel, channelName(c.channel)])];

  useEffect(() => {
    const dialog = ref.current;
    dialog.showModal();
    const checked = dialog.querySelector('input:checked');
    if (checked) checked.focus();
    return () => { if (dialog.open) dialog.close(); };
  }, []);

  async function submit(event) {
    event.preventDefault();
    if (!canSubmit) return;
    setBusy(true);
    setNote('Aplicando…');
    let done = 0;
    let current = null;
    try {
      for (const c of targets) {
        current = c.channel;
        const signature = c.channel + ':' + c.version + ':' + pausing;
        if (!attempts.has(signature)) attempts.set(signature, uuid());
        await client.post('pause', { channel: c.channel, version: c.version, paused: pausing }, { key: attempts.get(signature) });
        attempts.delete(signature);
        done += 1;
      }
      onClose();
      const result = await control.refresh();
      if (result.type === 'data') {
        const all = scope === 'all';
        const pending = ' Lo pendiente queda en revisión y no se reenvía solo.';
        control.announce(pausing
          ? (all ? 'Bot en pausa en todos los canales.' : 'Canal ' + channelName(scope) + ' en pausa.')
          : (all ? 'Bot reanudado.' + pending : 'Canal ' + channelName(scope) + ' reanudado.' + pending));
      }
    } catch (error) {
      // Un 403 de /pause es del canal (alcance); el permiso de lectura lo decide la recarga de abajo.
      if (error.status === 401) {
        control.fail(error);
        onClose();
        return;
      }
      // Una pérdida de conexión puede ocurrir después de la escritura. Comprobar antes de sugerir un reintento.
      setNote('Comprobando el estado del canal…');
      const result = await control.refresh();
      const updated = result.type === 'data' && result.data.channels.find((c) => c.channel === current);
      if (updated && updated.paused === pausing) {
        const remaining = eligible(result.data.channels, intent, scope).length;
        setNote(channelName(current) + (pausing ? ' ya está en pausa.' : ' ya está activo.') +
          (remaining ? ' Quedan canales pendientes. Revisa el alcance antes de continuar.' : ' Puedes cerrar esta ventana.'));
      } else if (error.status === 403 || error.status === 409) {
        const base = error.status === 409
          ? 'El canal cambió o tiene incidencias pendientes de revisión.'
          : 'No se pudo cambiar ' + channelName(current) + ': sin permiso sobre ese canal.';
        setNote(base + (done > 0 ? ' Se aplicó a ' + done + ' de ' + targets.length + ' canales.' : ' No se aplicó ningún cambio.'));
      } else {
        setNote('No se pudo confirmar el cambio en ' + channelName(current) + '. Revisa su estado antes de volver a intentar.');
      }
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
              <input type="radio" name="bsc-app-scope" value={value} checked={scope === value} onChange={() => setScope(value)} />
              {' ' + label}
            </label>
          ))}
        </fieldset>
        <p role="status" aria-live="polite">{note}</p>
        <div className="bsc-app__actions">
          <button type="button" className="bsc-app__button" onClick={() => { if (!busy) onClose(); }}>Cancelar</button>
          <button type="submit" className="bsc-app__button bsc-app__button--solid" disabled={!canSubmit} aria-busy={busy ? 'true' : undefined}>{pausing ? 'Confirmar pausa' : 'Confirmar reanudación'}</button>
        </div>
      </form>
    </dialog>
  );
}

export function Header({ config, index, client, control, active }) {
  const { summary } = control;
  const attempts = useRef(new Map());
  const pauseButton = useRef(null);
  const [dialog, setDialog] = useState(null);
  const mode = summary?.mode || config.mode;
  const attention = summary ? summary.attention : null;
  const channels = summary ? summary.channels : [];
  const allPaused = channels.length > 0 && channels.every((c) => c.paused);
  const pauseLabel = !summary ? 'Estado del bot' : allPaused ? 'Reanudar bot' : 'Pausar bot';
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
          title={pauseLabel}
          ref={pauseButton}
          hidden={summary?.can_pause === false || (Boolean(summary) && channels.length === 0)}
          disabled={!summary}
          onClick={(event) => open(allPaused ? 'resume' : 'pause', 'all', event.currentTarget)}
        >
          {/* Hasta saber el estado real no se afirma «Pausar»: texto neutro y ancho reservado por CSS. */}
          <span>{pauseLabel}</span>
          <svg className="bsc-conv__pause-icon" width="18" height="18" viewBox="0 0 18 18" fill="currentColor" aria-hidden="true">
            <path d={allPaused ? 'M4 2 16 9 4 16Z' : 'M4 3h3v12H4zm7 0h3v12h-3z'} />
          </svg>
        </button>
      ) : null}
      <Sections index={index} active={active} />
      {dialog ? <PauseDialog client={client} control={control} intent={dialog.intent} initialScope={dialog.scope} attempts={attempts.current} onClose={close} /> : null}
    </header>
  );
}
