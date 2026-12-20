// Cabecera común (PANEL.md §2): marca, «Chat BSC», modo con texto, cola, pausa del bot y salida a WordPress.
// La pausa pide confirmación y alcance (todo o un canal) y escribe canal por canal con clave de idempotencia.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../api.js';
import { hrefOf } from '../router.js';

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
    if (busy || !control.summary) return;
    const targets = eligible(control.summary.channels, intent, scope);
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
      const base = error.status === 409
        ? 'El canal cambió o tiene incidencias pendientes de revisión.'
        : error.status === 403
          ? 'No se pudo cambiar ' + channelName(current) + ': sin permiso sobre ese canal.'
          : 'No se pudo completar.';
      setNote(base + (done > 0 ? ' Se aplicó a ' + done + ' de ' + targets.length + ' canales.' : ' No se aplicó ningún cambio.') + ' Revisa el estado y vuelve a intentar.');
      await control.refresh();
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
          <button type="submit" className="bsc-app__button bsc-app__button--solid" disabled={busy} aria-busy={busy ? 'true' : undefined}>{pausing ? 'Confirmar pausa' : 'Confirmar reanudación'}</button>
        </div>
      </form>
    </dialog>
  );
}

export function Header({ config, index, client, control }) {
  const { summary } = control;
  const attempts = useRef(new Map());
  const pauseButton = useRef(null);
  const [dialog, setDialog] = useState(null);
  const mode = summary ? summary.mode : config.mode;
  const attention = summary ? summary.attention : null;
  const channels = summary ? summary.channels : [];
  const allPaused = channels.length > 0 && channels.every((c) => c.paused);
  const inbox = index.tabs.find((tab) => tab.section === 'conversaciones' && tab.first);
  const queue = attention
    ? attention.waiting + ' en espera' + (attention.oldest_seconds === null ? '' : ' · ' + duration(attention.oldest_seconds))
    : 'Cola sin datos';

  function open(intent, scope, opener) {
    if (dialog || !summary || eligible(channels, intent, 'all').length === 0) return;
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
      <a className="bsc-app__brand" href={config.adminUrl} aria-label="BSC, volver al administrador">BSC</a>
      <span className="bsc-app__name">Chat BSC</span>
      <span className="bsc-app__pill" data-mode-value={mode}>{MODES[mode] || MODES.off}</span>
      {inbox ? <a className="bsc-app__queue" href={hrefOf(inbox)}>{queue}</a> : <span className="bsc-app__queue">{queue}</span>}
      {config.canConfigure ? (
        <button
          type="button"
          className="bsc-app__button bsc-app__button--pause"
          ref={pauseButton}
          hidden={Boolean(summary) && channels.length === 0}
          disabled={!summary}
          onClick={(event) => open(allPaused ? 'resume' : 'pause', 'all', event.currentTarget)}
        >
          {/* Hasta saber el estado real no se afirma «Pausar»: texto neutro y ancho reservado por CSS. */}
          {summary ? (allPaused ? 'Reanudar bot' : 'Pausar bot') : 'Estado del bot'}
        </button>
      ) : null}
      <a className="bsc-app__wp" href={config.adminUrl}>↖ WordPress</a>
      {dialog ? <PauseDialog client={client} control={control} intent={dialog.intent} initialScope={dialog.scope} attempts={attempts.current} onClose={close} /> : null}
    </header>
  );
}
