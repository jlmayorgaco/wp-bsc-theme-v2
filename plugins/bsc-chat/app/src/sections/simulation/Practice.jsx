import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { Icon } from '../../shell/InboxControls.jsx';
import { ChannelActivity, PracticeCart, PracticeSteps } from './PracticeSteps.jsx';
import { uuid } from '../../api.js';
import { SimulationDialog } from './SimulationDialog.jsx';
import { Choices, RoleChoices, roles } from './Roles.jsx';
import { Timeline } from './Timeline.jsx';
import { SalesEvents } from './Events.jsx';

const channels = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
const senders = { ...roles, bot: 'BSC', system: 'Actividad', note: 'Nota privada' };

function ProductLinks({ cards }) {
  if (!Array.isArray(cards)) return null;
  return cards.filter(card => /^https:\/\//i.test(card.url)).map(card => (
    <a className="bsc-practice__product" href={card.url} target="_blank" rel="noopener noreferrer" key={card.url + card.name}>
      {/^https:\/\//i.test(card.image) ? <img src={card.image} alt="" width="56" height="56" onError={event => { event.currentTarget.hidden = true; }} /> : null}
      <span>{card.name}<small>Ver producto ↗</small></span>
    </a>
  ));
}

const feedbackText = {
  local: 'BSC resolvió este paso en local. No se usó saldo.',
  replayed: 'Mensaje ya procesado.',
  deepseek: 'DeepSeek interpretó la consulta. Precios del catálogo demo.',
  unavailable: 'DeepSeek no respondió. Seguimos con respuestas locales.',
  limited: 'Límite de prueba alcanzado. Puedes continuar sin IA.',
};
const receiptNames = { accepted: 'Aceptado', received: 'Recibido', pending: 'Pendiente', failed: 'Rechazado', uncertain: 'Entrega incierta', 'status.read': 'Leído', 'message.echo': 'Eco de envío' };

// Solo la práctica. El servidor reconoce la misma acción por event_id, versión y cuerpo.
async function requestPractice(send, signal) {
  try {
    return await send();
  } catch (error) {
    if (signal.aborted || ![502, 503, 504].includes(error.status) || error.retryAt) throw error;
    await new Promise((resolve) => {
      const finish = () => { window.clearTimeout(timer); signal.removeEventListener('abort', finish); resolve(); };
      const timer = window.setTimeout(finish, 450);
      signal.addEventListener('abort', finish, { once: true });
    });
    if (signal.aborted) throw error;
    return send();
  }
}

function Transport({ state, run, advance, disabled, running, setRunning }) {
  const transport = state.transport;
  const time = new Date(run.now).toLocaleString('es-CO', { timeZone: 'America/Bogota', dateStyle: 'short', timeStyle: 'short' });
  return <div className="bsc-practice__trace">
    <strong>Registro de prueba</strong>
    <p>{time} · Versión {run.version}</p>
    {transport?.status ? (
      <div>
        <p>Meta · {receiptNames[transport.status] || transport.status}{transport.receipt ? ' · ' + (receiptNames[transport.receipt] || transport.receipt) : ''}</p>
        {transport.endpoint ? <code>POST {transport.endpoint}</code> : null}
      </div>
    ) : <p>{state.channel === 'web' ? 'Chat web local' : 'Sin mensajes de Meta todavía'}</p>}
    <p>{state.ledger} {state.ledger === 1 ? 'pago' : 'pagos'} · {state.confirmations} {state.confirmations === 1 ? 'confirmación' : 'confirmaciones'}</p>
    {state.effects.map((effect) => <p key={effect}>{effect}</p>)}
    <button type="button" disabled={disabled} onClick={() => advance(3600)}>Avanzar una hora</button>
    <button type="button" disabled={disabled} onClick={() => advance(86400)}>Avanzar 24 horas</button>
    <button type="button" disabled={disabled} onClick={() => setRunning(!running)}>{running ? 'Pausar reloj' : 'Reanudar reloj'}</button>
  </div>;
}

export default function Practice({ client, demo, onClose, onChange, onForbidden, remaining, setRemaining, initialChannel = 'whatsapp', storeCatalog = false }) {
  const history = useRef(null);
  const editor = useRef(null);
  const panel = useRef(null);
  const [sending, setSending] = useState(false);
  const request = useRef(null);
  const poll = useRef(null);
  const revision = useRef(0);
  const changed = useRef(false);
  const [channel, setChannel] = useState(initialChannel);
  const [role, setRole] = useState('customer');
  const [useAdvisor, setAdvisor] = useState(false);
  const [source, setSource] = useState('');
  const [data, setData] = useState(null);
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState('');
  const [terminal, setTerminal] = useState(false);
  const [phrase, setPhrase] = useState('');
  const [reset, setReset] = useState(false);
  const [running, setRunning] = useState(false);
  const [routine, setRoutine] = useState(null);
  useEffect(() => () => { if (routine) URL.revokeObjectURL(routine.url); }, [routine]);
  const base = 'simulation/runs/' + demo.run_id;
  const state = data?.result;
  const actions = state?.actions || [];
  // Con el bot en pausa no se ofrece ni se pide IA; al reanudar hay que activarla de nuevo.
  const paused = state?.next_role === 'agent';
  useEffect(() => {
    if (!paused) return;
    setAdvisor(false);
    setSource('');
  }, [paused]);
  const close = () => {
    request.current?.abort();
    poll.current?.abort();
    if (changed.current) onChange();
    onClose();
  };
  useEffect(() => () => { request.current?.abort(); poll.current?.abort(); }, []);
  // Al cambiar el tamaño del chat conserva el final, salvo que se esté leyendo un turno anterior.
  const showingStory = Boolean(state);
  useEffect(() => {
    const log = history.current;
    if (!log) return undefined;
    let atEnd = true;
    const onScroll = () => { atEnd = log.scrollHeight - log.clientHeight - log.scrollTop < 12; };
    const resize = new ResizeObserver(() => { if (atEnd) log.scrollTop = log.scrollHeight; });
    resize.observe(log);
    log.addEventListener('scroll', onScroll);
    return () => { resize.disconnect(); log.removeEventListener('scroll', onScroll); };
  }, [showingStory, channel, role]);
  useEffect(() => {
    if (history.current) history.current.scrollTop = history.current.scrollHeight;
  }, [channel, role, state?.messages.length]);
  useEffect(() => {
    if (panel.current) panel.current.scrollTop = 0;
  }, [state?.stage]);

  async function update(action = '', text = '', seconds = 3600, service = {}) {
    if (terminal) return;
    if (action && (request.current || !data)) return;
    if (action === 'reset') setRunning(false);
    ++revision.current;
    poll.current?.abort();
    request.current?.abort();
    const current = new AbortController();
    request.current = current;
    const signal = current.signal;
    setSending(action === 'message');
    setBusy(true);
    setError('');
    setReset(false);
    try {
      let next;
      if (action) {
        const key = uuid();
        const version = { event_id: key, expected_version: data.run.version };
        const advance = action === 'advance';
        const command = advance ? { ...version, seconds }
          : { ...version, command: 'practice', channel, role: action === 'reset' ? 'supervisor' : role, action, ...(text ? { text } : {}) };
        const assisted = !paused && useAdvisor && remaining > 0 && role === 'customer' && action === 'message';
        if (storeCatalog && !advance) {
          const body = { ...version, channel, role: action === 'reset' ? 'supervisor' : role, action,
            catalog: 'bsc', allow_deepseek: assisted, ...(text ? { text } : {}) };
          if (action === 'special_reply' && role === 'agent' && service.price) body.quote_cop = service.price;
          const send = () => client.post('practice-ai/' + demo.run_id + '/turn', body, { key, signal });
          next = assisted ? await send() : await requestPractice(send, signal);
        } else if (assisted) {
          // Una petición explícita, sin reintento del proveedor ni acceso a datos de la tienda.
          next = await client.post('practice-ai/' + demo.run_id + '/turn',
            { ...version, channel, text, allow_deepseek: true }, { key, signal });
        } else {
          next = await requestPractice(() => client.post(base + (advance ? '/advance' : '/commands'), command, { key, signal }), signal);
        }
        if (signal.aborted) return;
        // Ningún byte ni nombre del PDF se guarda en la historia o sale del navegador.
        if (action === 'consult_pdf') setRoutine(service.file ? { id: key, url: URL.createObjectURL(service.file) } : null);
        if (action === 'reset') setRoutine(null);
        const feedback = next?.advice;
        setSource(paused ? '' : feedback?.source || '');
        if (Number.isInteger(feedback?.remaining)) setRemaining(feedback.remaining);
        if (feedback?.source === 'limited') setRemaining(0);
        if (feedback?.source === 'unavailable' || feedback?.source === 'limited' || feedback?.remaining === 0 || action === 'reset') setAdvisor(false);
        changed.current = true;
        if (text) setPhrase('');
        if (advance || (action === 'reset' && role !== 'supervisor')) next = null;
      }
      if (!next) next = await requestPractice(() => client.get(base + '/read', { signal, query: { path: 'practice', params: 'channel=' + channel + '&role=' + role } }), signal);
      if (!signal.aborted) setData(next);
    } catch (failure) {
      if (signal.aborted) return;
      const status = failure.status;
      setRunning(false);
      if (status === 403) { onForbidden(); return; }
      if (status === 404) { setData(null); setTerminal(true); }
      setError(status === 409 ? 'La práctica cambió en otra pestaña. Actualiza antes de continuar.'
        : status === 404 ? 'Esta demo terminó. Sal y abre otra para practicar.'
        : status === 400 || status === 422 ? 'Prueba una frase corta sin enlaces, teléfono ni correo, o elige una acción.'
        : 'No se pudo verificar el resultado. Actualiza la historia antes de volver a intentarlo.');
    } finally {
      if (current === request.current) { request.current = null; setSending(false); setBusy(false); }
    }
  }
  function change(setter, value) {
    if (setter === setChannel) setRoutine(null);
    setAdvisor(false);
    setSource('');
    setRunning(false);
    poll.current?.abort();
    ++revision.current;
    setData(null);
    setPhrase('');
    setError('');
    setBusy(true);
    setReset(false);
    setter(value);
  }
  useEffect(() => { update(); return () => request.current?.abort(); }, [channel, role, base]);
  // La bandeja y la clienta pueden avanzar desde otra pestaña de la misma ejecución.
  useEffect(() => {
    if (terminal) return undefined;
    let alive = true;
    const refresh = async () => {
      if (!alive || document.hidden || request.current || poll.current) return;
      const controller = new AbortController();
      const stamp = revision.current;
      poll.current = controller;
      try {
        const next = await client.get(base + '/read', { signal: controller.signal, query: { path: 'practice', params: 'channel=' + channel + '&role=' + role } });
        if (alive && !controller.signal.aborted && stamp === revision.current) setData((old) => !old || next.run.version > old.run.version ? next : old);
      } catch (failure) {
        if (alive && !controller.signal.aborted && stamp === revision.current && [403, 404].includes(failure.status)) {
          alive = false;
          window.clearInterval(timer);
          if (failure.status === 403) { onForbidden(); return; }
          setData(null);
          setRunning(false);
          setTerminal(true);
          setError('Esta demo terminó. Sal y abre otra para practicar.');
        }
      } finally {
        if (poll.current === controller) poll.current = null;
      }
    };
    const timer = window.setInterval(refresh, 2500);
    const visible = () => {
      if (!document.hidden) refresh();
      else {
        poll.current?.abort();
        setRunning(false);
      }
    };
    document.addEventListener('visibilitychange', visible);
    return () => { alive = false; window.clearInterval(timer); document.removeEventListener('visibilitychange', visible); poll.current?.abort(); };
  }, [client, base, channel, role, terminal]);
  useEffect(() => {
    if (!running || role !== 'supervisor' || !data || busy || document.hidden) return undefined;
    const timer = window.setTimeout(() => update('advance'), 6000);
    return () => window.clearTimeout(timer);
  }, [running, role, data?.run.version, busy, channel, base]);
  const differentCatalog = state && (state.messages.length > 0 || state.items.length > 0) && Boolean(state.store_catalog) !== storeCatalog;
  // En atención la clienta no tiene acciones, pero puede seguir escribiendo a la asesora.
  const showInput = role === 'customer' && (actions.length > 0 || paused) && !differentCatalog;
  const example = storeCatalog ? 'Busco un limpiador barato' : 'Busco una crema hidratante';
  return (
    <SimulationDialog className="bsc-practice" title="bsc-practice-title" onClose={close}>
      <div className="bsc-practice__body">
        <header>
          <Icon name="waves" />
          <div><h2 id="bsc-practice-title">Practicar una venta</h2><p>{storeCatalog ? 'Catálogo BSC · Precios y stock de WooCommerce · Sin cobros ni envíos' : 'Datos ficticios · Sin cobros ni envíos'}</p></div>
          <button type="button" onClick={close} aria-label="Cerrar práctica" title="Cerrar práctica"><Icon name="close" /></button>
        </header>
        <div className="bsc-practice__bar">
          <Choices channels label="Canal de prueba" entries={channels} selected={channel} disabled={busy || terminal} choose={(value) => { if (value !== channel) change(setChannel, value); }} />
          <RoleChoices role={role} disabled={busy || terminal} choose={(value) => { if (value !== role) change(setRole, value); }} />
        </div>
        {error ? <div className="bsc-practice__error" role="alert">{error} {!terminal ? <button type="button" disabled={busy} onClick={() => update()}>Actualizar</button> : null}</div> : null}
        {!state ? <div className="bsc-practice__loading" role="status">{busy ? 'Abriendo la historia…' : ''}</div> :
          <div className="bsc-practice__layout" aria-busy={busy}>
            <div className="bsc-practice__conversation">
              <div ref={history} className="bsc-practice__messages" aria-label="Conversación de prueba" role="log" tabIndex="0">
                {!state.messages.length ? <div className="bsc-practice__empty">
                  <svg width="70" height="58" viewBox="0 0 70 58" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinejoin="round" strokeLinecap="round" aria-hidden="true">
                    <path d="M13 17h35l3 35H10l3-35Z" fill="var(--bsc-app-pink)" />
                    <path d="M22 21v-9a8.5 8.5 0 0 1 17 0v9M19 34q3-4 6 0t6 0 6 0 6 0" />
                    <path d="M43 9h14a9 9 0 0 1 9 9v15l-7-5H43a9.5 9.5 0 1 1 0-19Z" fill="white" />
                    <path d="M43 19h.1m6.9 0h.1m6.9 0h.1" strokeWidth="3" />
                  </svg>
                  <strong>{showInput ? '¡Hola! ¿Qué estás buscando?' : 'Empieza en ' + channels[channel]}</strong>
                  <p>{showInput ? 'Escribe tu pregunta o usa este ejemplo.' : 'Entra como clienta para iniciar la conversación de prueba.'}</p>
                  {showInput ? <button type="button" className="bsc-practice__example" disabled={busy || Boolean(phrase.trim())} onClick={() => {
                    setPhrase(example);
                    editor.current?.focus();
                  }}><Icon name="messages" />{example}</button> : null}
                </div> : null}
                {state.messages.map(({ from, text, cards, routine_id }, index) => <div className="bsc-practice__message" key={index} data-from={from}>
                  <strong>{from === 'bot' ? <Icon name="waves" /> : null}{senders[from]}</strong><p>{text.split('https://bubblesskincare.com').map((part, i) => <span key={i}>{i > 0 ? <a href="https://bubblesskincare.com" target="_blank" rel="noopener noreferrer">bubblesskincare.com</a> : null}{part}</span>)}</p>
                  <ProductLinks cards={cards} />
                  {routine && routine_id === routine.id ? <a href={routine.url} download="Rutina-BSC-DEMO.pdf">Descargar rutina de prueba</a> : null}
                </div>)}
              </div>
              {showInput ? <div className="bsc-practice__composer">
                <div className="bsc-practice__advisor">
                  <div className="bsc-practice__mode">
                    <strong>{paused ? 'Bot en pausa · Tu mensaje queda para la asesora' : useAdvisor ? 'IA para el catálogo' : 'Bot local activo · Gratis'}</strong>
                    {!paused && Number.isInteger(remaining) ? <label>
                      <input type="checkbox" checked={useAdvisor} disabled={busy || remaining < 1} aria-describedby="bsc-practice-cost"
                        onChange={(event) => { setAdvisor(event.target.checked); setSource(''); }} />
                      Usar DeepSeek
                    </label> : null}
                  </div>
                  {!paused && Number.isInteger(remaining) ? <p className="bsc-practice__cost" id="bsc-practice-cost">
                    {remaining > 0 ? remaining + (remaining === 1 ? ' consulta disponible' : ' consultas disponibles') + ' · DeepSeek consume saldo real' : 'Sin consultas de DeepSeek disponibles'}
                  </p> : null}
                  <p role="status">{paused ? (sending ? 'Guardando mensaje…' : '') : sending ? 'Preparando respuesta…' : storeCatalog && source === 'deepseek' ? 'DeepSeek interpretó tu mensaje. Catálogo de WooCommerce.'
                    : storeCatalog && source === 'unavailable' ? 'No se pudo usar la respuesta de DeepSeek. BSC continuó en local.' : feedbackText[source]}</p>
                </div>
                <form onSubmit={(event) => {
                  event.preventDefault();
                  if (busy || !phrase.trim()) return;
                  editor.current?.focus({ preventScroll: true });
                  update('message', phrase.trim());
                }}>
                  <input ref={editor} aria-label="Mensaje de prueba" placeholder="Escribe tu mensaje…" maxLength={180} value={phrase} onChange={(event) => setPhrase(event.target.value)} readOnly={busy} />
                  <button type="submit" disabled={busy || !phrase.trim()} data-primary aria-label="Enviar" title="Enviar"><Icon name="send" /></button>
                </form>
              </div> : null}
            </div>
            <aside ref={panel} aria-label="Pasos de la venta">
              <div className="bsc-practice__context">
                <span>Vista de {roles[role].toLowerCase()}</span>
                {state.account ? <span>{state.account === 'member' ? 'Cuenta verificada' : 'Invitada'}</span> : null}
              </div>
              <h3>{differentCatalog ? 'Práctica de otro catálogo' : state.order ? 'Pedido ' + state.order : 'Tu siguiente paso'}</h3>
              <p role="status">{differentCatalog ? 'La conversación anterior sigue aquí. Reinicia este canal para probar el catálogo actual o elige otro canal.' :
                storeCatalog && !state.messages.length ? 'Pregunta por un producto o una marca de BSC. La compra es simulada.' : state.summary}</p>
              <PracticeCart state={state} />
              {differentCatalog ? <div className="bsc-practice__steps"><button type="button" data-primary disabled={busy}
                onClick={() => reset ? update('reset') : setReset(true)}>{reset ? 'Confirmar reinicio de este canal' : 'Reiniciar esta práctica'}</button></div> :
                <PracticeSteps state={state} role={role} busy={busy} update={update} storeCatalog={storeCatalog} changeRole={(next) => change(setRole, next)} />}
              {role === 'agent' && Array.isArray(state.activity) ? <ChannelActivity activity={state.activity} channels={channels}
                current={channel} busy={busy} choose={(value) => change(setChannel, value)} /> : null}
              {role === 'supervisor' ? <Transport run={data.run} state={state} disabled={busy} advance={(seconds) => update('advance', '', seconds)} running={running} setRunning={setRunning} /> : null}
              {role === 'supervisor' ? <SalesEvents state={state} /> : null}
              {role === 'supervisor' ? <Timeline rows={state.timeline} /> : null}
              {role === 'supervisor' && channel !== 'web' ? <details className="bsc-practice__faults">
                <summary>Probar errores de Meta</summary>
                <div className="bsc-practice__actions">
                  {actions.filter((a) => a.id.startsWith('meta_')).map(({ id, label }) => (
                    <button type="button" key={id} data-practice-action={id} disabled={busy} onClick={() => update(id)}>{label}</button>
                  ))}
                </div>
              </details> : null}
              {role === 'supervisor' && !differentCatalog ? <button type="button" disabled={busy} className="bsc-practice__reset" onClick={() => reset ? update('reset') : setReset(true)}>{reset ? 'Confirmar reinicio de este canal' : 'Reiniciar historia'}</button> : null}
              {role !== 'supervisor' ? <p className="bsc-practice__time"><Icon name="clock" />
                {new Date(data.run.now).toLocaleString('es-CO', { timeZone: 'America/Bogota', dateStyle: 'medium', timeStyle: 'short' })} · Versión {data.run.version}
              </p> : null}
            </aside>
          </div>}
      </div>
    </SimulationDialog>
  );
}
