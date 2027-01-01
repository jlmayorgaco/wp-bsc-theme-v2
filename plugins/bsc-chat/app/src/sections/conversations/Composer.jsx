// Zona de respuesta: tomar el chat, responder, nota privada, devolver al bot, resolver y transferir.
// Paridad con assets/js/composer.js y app.js. El borrador vive en `drafts` (un Map del padre, separado por hilo y modo)
// y sobrevive a cambiar de chat. Nada se envía dos veces: la clave de idempotencia la decide quien ejecuta.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { windowState } from './store.js';
import { ServiceReply } from './ServiceReply.jsx';
import { Disclosure, Icon } from '../../shell/InboxControls.jsx';
import { standalone } from '../../shell/pwa.js';

const MODES = {
  reply: { action: 'messages', field: 'Respuesta al cliente', label: 'Respuesta', submit: 'Enviar respuesta', placeholder: 'Escribe una respuesta' },
  note: { action: 'notes', field: 'Nota privada', label: 'Nota privada', submit: 'Guardar nota privada', placeholder: 'Escribe una nota privada' },
};
const PANELS = {
  assign: { label: 'Transferir', title: 'Transferir conversación', ok: 'Confirmar traspaso' },
  resume: { label: 'Devolver al bot', title: 'Devolver al bot', ask: '¿Devolver la conversación al bot?', ok: 'Confirmar' },
  resolve: { label: 'Resolver', title: 'Resolver', ask: '¿Resolver la conversación?', ok: 'Confirmar' },
};

// El servidor manda un código; si no hay texto conocido para él, se muestra uno genérico y no el código.
const REASONS = { asked_for_human: 'Pidió una asesora', customer_request: 'Pidió hablar con una persona', address_change: 'Cambio de dirección' };
function reasonText(reason) {
  if (!reason) return 'Conversación con el bot';
  if (REASONS[reason]) return REASONS[reason];
  return /^[a-z0-9_]+$/.test(reason) ? 'Necesita atención de una asesora' : reason;
}

// SEC03: la ventana de respuesta la calcula el servidor (`thread.window`: open | closed | unknown, con `until`). Web no tiene ventana.
// Sin ese objeto (servidor anterior) se usa `window_until`. Con ventana `closed` o `unknown` no se ofrece texto libre.
export function replyGate(thread) {
  if (!thread || thread.channel === 'web') return { open: true, until: '', state: 'none' };
  const info = thread.window;
  if (info && typeof info === 'object') {
    if (info.state === 'open') return { open: true, until: typeof info.until === 'string' ? info.until : '', state: 'open' };
    return { open: false, until: '', state: info.state === 'closed' ? 'closed' : 'unknown' };
  }
  const legacy = windowState(thread);
  return { open: legacy.open, until: '', state: legacy.known && !legacy.open ? 'closed' : 'legacy' };
}

// CAN06: lo que cada canal admite sale de la matriz que calcula el servidor (`thread.capabilities`, de ChannelPolicy). Aquí solo se muestra:
// qué se puede enviar, qué se degrada y a qué, y qué queda bloqueado con su motivo. Sin matriz no se inventa nada.
const FORMAT_NAMES = {
  text: 'Texto',
  buttons: 'Botones de respuesta',
  numbered_text: 'Lista numerada en texto',
  list: 'Lista nativa',
  card: 'Tarjeta de producto',
  template: 'Plantilla aprobada',
  image_out: 'Imagen',
  audio_out: 'Audio',
  document_out: 'Documento',
  voice_in: 'Nota de voz recibida',
  image_in: 'Imagen recibida',
};
const SEND_ORDER = ['text', 'buttons', 'numbered_text', 'card', 'template', 'list', 'image_out', 'audio_out', 'document_out', 'voice_in', 'image_in'];

export function capabilityRows(thread) {
  const caps = thread && thread.capabilities;
  if (!caps || caps.state !== 'known' || !caps.formats) return null;
  return SEND_ORDER.filter((name) => caps.formats[name]).map((name) => {
    const entry = caps.formats[name];
    const target = entry.degrade_to && caps.formats[entry.degrade_to] && caps.formats[entry.degrade_to].allowed ? entry.degrade_to : '';
    let status = 'blocked';
    if (entry.allowed) status = 'ok';
    else if (target) status = 'degraded';
    return { name, label: FORMAT_NAMES[name] || name, status, target, targetLabel: target ? FORMAT_NAMES[target] || target : '', reason: entry.text || '', limits: entry.limits || {} };
  });
}

// Un resumen corto para el encabezado del hilo: lo que se degrada o bloquea, nunca en silencio.
export function capabilitySummary(thread) {
  const rows = capabilityRows(thread);
  if (!rows) return '';
  const caps = thread.capabilities;
  if (!caps.outbound) return 'Salida bloqueada: ' + (caps.formats.text && caps.formats.text.text ? caps.formats.text.text : 'una persona debe revisar.');
  const shown = rows.filter((row) => row.status === 'degraded' && ['buttons', 'card'].includes(row.name));
  return shown.map((row) => row.label + ' se envía como ' + row.targetLabel.toLowerCase()).join(' · ');
}

// El texto de una respuesta cabe en el canal: Instagram mide en bytes, los demás en caracteres.
export function textLimitProblem(thread, text) {
  const rows = capabilityRows(thread);
  const row = rows && rows.find((item) => item.name === 'text');
  if (!row || row.status !== 'ok') return '';
  const bytes = row.limits.max_bytes;
  if (bytes && new TextEncoder().encode(text).length > bytes) return 'El canal admite hasta ' + bytes + ' bytes por mensaje (unos ' + Math.floor(bytes * 0.9) + ' caracteres con tildes). Acorta el texto o divídelo.';
  const chars = row.limits.max_chars;
  if (chars && text.length > chars) return 'El canal admite hasta ' + chars + ' caracteres por mensaje. Acorta el texto o divídelo.';
  return '';
}

function Capabilities({ thread }) {
  const rows = capabilityRows(thread);
  if (!rows) return null;
  const caps = thread.capabilities;
  const word = { ok: 'Disponible', degraded: 'Se degrada', blocked: 'No disponible' };
  return (
    <details className="bsc-conv__channel" data-capabilities data-outbound={caps.outbound ? 'yes' : 'no'}>
      <summary>Qué se puede enviar en este canal</summary>
      <ul>
        {rows.map((row) => (
          <li key={row.name} data-format={row.name} data-status={row.status}>
            <strong>{row.label}</strong>{': ' + word[row.status]}
            {row.status === 'degraded' ? ' · se envía como ' + row.targetLabel.toLowerCase() : ''}
            {row.reason ? ' · ' + row.reason : ''}
          </li>
        ))}
      </ul>
    </details>
  );
}

function untilText(until) {
  const time = Date.parse(until);
  if (!Number.isFinite(time)) return '';
  return new Date(time).toLocaleString('es-CO', { weekday: 'short', hour: 'numeric', minute: '2-digit' });
}

function closedCopy(thread, state) {
  if (state === 'unknown') {
    return {
      title: 'No se pudo verificar la ventana de respuesta.',
      body: 'Por seguridad no se envía texto libre. Intenta de nuevo en un momento o deja una nota privada.',
    };
  }
  const whatsapp = thread.channel === 'whatsapp';
  return {
    title: 'La ventana de respuesta de 24 horas está cerrada.',
    body: whatsapp
      ? 'Fuera de la ventana WhatsApp solo admite plantillas aprobadas, y desde este chat todavía no se pueden enviar. Puedes dejar una nota privada; el texto libre vuelve cuando la clienta escriba de nuevo.'
      : 'Instagram solo permite responder dentro de las 24 horas siguientes al último mensaje de la clienta. Puedes dejar una nota privada; podrás escribir cuando ella escriba de nuevo.',
  };
}

function minutes(since, now) {
  const start = Date.parse(since);
  if (Number.isNaN(start)) return '';
  const total = Math.max(0, Math.floor((now - start) / 60000));
  if (total < 1) return 'Menos de 1 min';
  return total < 60 ? total + ' min' : Math.floor(total / 60) + ' h ' + (total % 60) + ' min';
}

function Waiting({ thread, canReply, busy, notice, onTake }) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (thread.state !== 'waiting' || !thread.waiting_since) return undefined;
    const timer = window.setInterval(() => setNow(Date.now()), 30000);
    return () => window.clearInterval(timer);
  }, [thread.state, thread.waiting_since]);
  return (
    <>
      <div className="bsc-conv__reason">
        <strong>{reasonText(thread.reason)}</strong>
        <p className="bsc-conv__channel">{thread.state === 'waiting' ? 'Bot en pausa · En espera' : 'Bot activo'}</p>
        {thread.state === 'waiting' && thread.waiting_since ? <p className="bsc-conv__channel">{'Esperando hace ' + minutes(thread.waiting_since, now)}</p> : null}
      </div>
      {canReply ? <button type="button" className="bsc-conv__button" disabled={busy} onClick={onTake}>Tomar chat</button> : null}
      {notice ? <p className="bsc-conv__note-warn" role="status">{notice}</p> : null}
    </>
  );
}

function Panel({ action, assignees, busy, onCancel, onConfirm }) {
  const spec = PANELS[action];
  const [value, setValue] = useState('');
  const field = useRef(null);
  const ok = useRef(null);
  const [problem, setProblem] = useState('');
  useEffect(() => { (field.current || ok.current).focus(); }, []);
  const submit = (event) => {
    event.preventDefault();
    if (action !== 'assign') { onConfirm({}); return; }
    const id = Number(value);
    if (!Number.isSafeInteger(id) || id < 1) { setProblem('Indica la asesora que recibirá la conversación.'); return; }
    onConfirm({ assignee_id: id });
  };
  return (
    <form className="bsc-conv__panel" aria-label={spec.title} noValidate onSubmit={submit} onKeyDown={(event) => { if (event.key === 'Escape') { event.stopPropagation(); onCancel(); } }}>
      {action === 'assign' ? (
        <label className="bsc-conv__label">
          Asesora responsable
          {assignees.length ? (
            <select ref={field} value={value} onChange={(event) => setValue(event.target.value)}>
              <option value="">Elegir asesora</option>
              {assignees.map((person) => <option key={person.user_id} value={String(person.user_id)}>{person.display_name}</option>)}
            </select>
          ) : <input ref={field} type="number" min="1" inputMode="numeric" value={value} onChange={(event) => setValue(event.target.value)} />}
        </label>
      ) : <p className="bsc-conv__ask">{spec.ask}</p>}
      {problem ? <p className="bsc-conv__error" role="alert">{problem}</p> : null}
      <button type="submit" ref={ok} className="bsc-conv__button" disabled={busy}>{spec.ok}</button>
      <button type="button" className="bsc-conv__button bsc-conv__button--secondary" onClick={onCancel}>Cancelar</button>
    </form>
  );
}

function Editor({ thread, mode, setMode, canNotes, drafts, draftRev, busy, online, onSubmit, failure, onNoteInstead, suggestion, routineUpload }) {
  const spec = MODES[mode];
  const key = thread.id + ':' + mode;
  const [text, setText] = useState(() => drafts.get(key) || '');
  const area = useRef(null);
  // UX14: en la aplicación instalada no hay envío sin red. En la pestaña del navegador sigue la cola de CNX07.
  const offlineApp = !online && standalone();
  // Un acuse tardío limpió el borrador enviado: se relee lo que quedó (lo escrito después se conserva).
  useEffect(() => { setText(drafts.get(key) || ''); }, [draftRev]);
  const gate = replyGate(thread);
  const caps = thread.capabilities;
  // CAN06: con la ventana abierta, la matriz puede bloquear la salida (permiso, política o cuenta): tampoco sale el texto alternativo.
  const capBlocked = mode === 'reply' && gate.open && caps && caps.state === 'known' && !caps.outbound;
  const closed = mode === 'reply' && (!gate.open || capBlocked);
  const copy = closed ? (capBlocked ? { title: 'Este canal no permite enviar ahora.', body: ((caps.formats.text && caps.formats.text.text) || 'Una persona debe revisar la cuenta.') + ' Puedes dejar una nota privada.' } : closedCopy(thread, gate.state)) : null;
  const [limit, setLimit] = useState('');
  const until = mode === 'reply' && gate.open && gate.until ? untilText(gate.until) : '';
  useEffect(() => {
    const node = area.current;
    if (!node) return;
    node.rows = 1;
    const line = parseFloat(getComputedStyle(node).lineHeight);
    if (line && node.clientWidth) node.rows = Math.min(4, Math.max(1, Math.round(node.scrollHeight / line)));
  }, [text, closed]);
  const change = (value) => { setText(value); if (value) drafts.set(key, value); else drafts.delete(key); };
  const send = async (event) => {
    if (event) event.preventDefault();
    if (busy || offlineApp) return;
    const clean = text.trim();
    if (!clean) { onSubmit(mode, ''); return; }
    const problem = mode === 'reply' ? textLimitProblem(thread, clean) : '';
    setLimit(problem);
    if (problem) return;
    const result = await onSubmit(mode, clean);
    if (result && result.ok) {
      // El acuse pertenece al texto enviado. Conservar lo escrito durante la espera.
      setText(drafts.get(key) || '');
      if (area.current) area.current.focus();
    }
  };
  return (
    <>
      {canNotes ? (
        <div className="bsc-conv__modes" role="group" aria-label="Tipo de mensaje">
          {['reply', 'note'].map((item) => (
            <button key={item} type="button" className="bsc-conv__button bsc-conv__button--secondary" aria-pressed={mode === item} onClick={() => setMode(item)}>{item === 'note' ? <Icon name="lock" /> : null}{MODES[item].label}</button>
          ))}
        </div>
      ) : null}
      {mode === 'reply' && !closed && ['bsc_consult', 'bsc_special'].includes(thread.reason) ? (
        <ServiceReply key={thread.id + thread.reason} thread={thread} routineUpload={routineUpload} disabled={busy || Boolean(text.trim())}
          prepare={value => { change(value); area.current?.focus(); }} />
      ) : null}
      {mode === 'reply' && !closed && suggestion ? (
        <section aria-label="Propuesta del asistente">
          <strong>Propuesta para revisar</strong>
          <p>{suggestion}</p>
          <p>Revisa el mensaje de la clienta en el historial antes de responder.</p>
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary" disabled={busy || Boolean(text.trim())}
            onClick={() => { change(suggestion); if (area.current) area.current.focus(); }}>Usar propuesta en la respuesta</button>
        </section>
      ) : null}
      {closed ? (
        <div className="bsc-conv__window" role="status" data-state="window-closed" data-window={gate.state}>
          <strong>{copy.title}</strong>
          <p>{copy.body}</p>
          {canNotes ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary" onClick={onNoteInstead}>Dejar una nota privada</button> : null}
        </div>
      ) : (
        <>
        {until ? <p className="bsc-conv__channel" data-state="window-open">{'Ventana de respuesta abierta hasta ' + until + '.'}</p> : null}
        <form className={'bsc-conv__form' + (mode === 'note' ? ' bsc-conv__form--note' : '')} noValidate onSubmit={send}>
          <textarea
            ref={area}
            maxLength="2000"
            rows="1"
            aria-label={spec.field}
            placeholder={spec.placeholder}
            value={text}
            onChange={(event) => { setLimit(''); change(event.target.value); }}
            onKeyDown={(event) => {
              if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.nativeEvent.isComposing) { event.preventDefault(); send(); }
            }}
          />
          <button type="submit" className="bsc-conv__button" aria-label={spec.submit} title={spec.submit} disabled={busy || offlineApp}>
            <Icon name={mode === 'note' ? 'lock' : 'send'} />
          </button>
        </form>
        </>
      )}
      {limit ? <p className="bsc-conv__error" role="alert" data-state="capability-limit">{limit}</p> : null}
      {mode === 'reply' ? <Capabilities thread={thread} /> : null}
      {!online ? <p className="bsc-conv__note-warn" role="status">{offlineApp ? 'Sin conexión. El envío está desactivado; tu texto sigue aquí hasta que vuelva la red.' : 'Sin conexión. Tu texto sigue aquí y se conserva mientras vuelve la red.'}</p> : null}
      {failure ? <p className="bsc-conv__error" role="alert">{failure}</p> : null}
    </>
  );
}

/**
 * @param {{thread:object, userId:number, can:Function, drafts:Map, busy:boolean, online:boolean, assignees:Array, ownerName:string,
 *   notice:string, run:Function}} props
 *   `run(action, body, { text })` devuelve `{ ok, failure }`.
 */
export function Composer({ thread, userId, can, drafts, draftRev, busy, online, assignees, ownerName, notice, run, suggestion, routineUpload }) {
  const [mode, setModeState] = useState('reply');
  const [panel, setPanel] = useState(null);
  const [failureState, setFailureState] = useState({ text: '', mode: '' });
  // Un fallo de una respuesta no se pinta bajo la nota (ni al revés) si la persona cambió de modo mientras esperaba.
  const setFailure = (text, mode = '') => setFailureState({ text, mode });
  const failure = failureState.text;
  const own = thread.state === 'human' && String(thread.owner_id) === String(userId);
  const waiting = thread.state === 'waiting' || thread.state === 'bot';
  const canNotes = can('notes');
  const current = mode === 'note' && !canNotes ? 'reply' : mode;

  const exec = async (action, body, options) => {
    // Solo se borra el aviso de la misma clase de envío: el fallo de una respuesta sobrevive a guardar una nota.
    const own = (options && options.mode) || '';
    setFailureState((now) => (now.mode && now.mode !== own ? now : { text: '', mode: '' }));
    const result = await run(action, body, options);
    if (!result.ok) setFailure(result.failure || '', (options && options.mode) || '');
    else if (!(options && options.mode)) setPanel(null);
    return result;
  };
  const setMode = (value) => { setFailureState((now) => (now.mode ? now : { text: '', mode: '' })); setModeState(value); };

  let main;
  if (waiting) {
    main = <Waiting thread={thread} canReply={can('reply')} busy={busy} notice={notice} onTake={() => exec('take', {})} />;
  } else if (own && can('reply')) {
    main = (
      <Editor
        routineUpload={routineUpload}
        key={thread.id + current}
        thread={thread}
        mode={current}
        setMode={setMode}
        canNotes={canNotes}
        drafts={drafts}
        draftRev={draftRev}
        busy={busy}
        online={online}
        suggestion={suggestion}
        failure={failureState.mode && failureState.mode !== current ? '' : failure}
        onNoteInstead={() => setMode('note')}
        onSubmit={(which, text) => {
          if (!text) { setFailure('Escribe un texto antes de continuar.'); return null; }
          return exec(MODES[which].action, {}, { text, mode: which });
        }}
      />
    );
  } else if (thread.state === 'resolved') {
    main = <p className="bsc-conv__channel bsc-conv__readonly">Conversación resuelta</p>;
  } else {
    const draft = drafts.get(thread.id + ':reply') || drafts.get(thread.id + ':note');
    main = (
      <div className="bsc-conv__readonly" data-state="taken">
        <p className="bsc-conv__channel">{'Atiende ' + ((thread.owner && thread.owner.name) || ownerName) + '. Solo la persona asignada puede responder.'}</p>
        {notice ? <p className="bsc-conv__note-warn" role="status">{notice}</p> : null}
        {draft ? <p className="bsc-conv__channel">Tu borrador sigue guardado en este chat.</p> : null}
      </div>
    );
  }

  const actions = [];
  if (thread.state === 'human' && can('assign')) actions.push('assign');
  if (own && can('reply')) actions.push('resume', 'resolve');

  return (
    <div className="bsc-conv__composer" data-composer>
      {panel && !waiting ? null : main}
      {!waiting && !panel && actions.length ? (
        <div className="bsc-conv__actions">
          <Disclosure label="Acciones de la conversación">
            {actions.map((action) => (
              <button key={action} type="button" data-action={action} disabled={busy} onClick={() => { setFailure(''); setPanel(action); }}>{PANELS[action].label}</button>
            ))}
          </Disclosure>
        </div>
      ) : null}
      {!waiting && panel ? (
        <Panel
          key={panel}
          action={panel}
          assignees={assignees}
          busy={busy}
          onCancel={() => setPanel(null)}
          onConfirm={(body) => exec(panel, body, {})}
        />
      ) : null}
      {waiting && failure ? <p className="bsc-conv__error" role="alert">{failure}</p> : null}
      {!waiting && (panel || !own) && failure ? <p className="bsc-conv__error" role="alert">{failure}</p> : null}
    </div>
  );
}
