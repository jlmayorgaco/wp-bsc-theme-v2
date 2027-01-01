// Hilo: cabecera, mensajes con autor, hora y estado de entrega, y la lectura que no se mueve cuando llega algo nuevo.
// Paridad con assets/js/thread.js. Mensaje nuevo con la persona leyendo más arriba: la posición se mantiene y se
// ofrece «Saltar al último», que ancla al primero sin leer. Pegada al final, la vista sigue el último mensaje.
// MSG02: los mensajes salen individuales, en orden estable de hilo y una vez cada uno; la respuesta indica a cuáles cubrió.
import { Fragment, cloneElement, createElement, isValidElement, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Avatar, labelOf } from './List.jsx';
import { Icon } from '../../shell/InboxControls.jsx';
import { channelName } from './store.js';
import { deliveryLabel } from './Link.jsx';
import { capabilitySummary, Composer } from './Composer.jsx';
import { MediaPreview } from './MediaPreview.jsx';

const NEAR_END = 32;

function dayLabel(date) {
  const key = date.toLocaleDateString('es-CO');
  return key === new Date().toLocaleDateString('es-CO') ? 'Hoy' : key;
}

/** Orden estable por posición en el hilo, una vez cada mensaje. */
export function ordered(items) {
  const seen = new Set();
  return items
    .map((message, index) => ({ message, index }))
    .filter(({ message }) => {
      if (!Number.isInteger(message.sequence)) return true;
      if (seen.has(message.sequence)) return false;
      seen.add(message.sequence);
      return true;
    })
    .sort((a, b) => (Number.isInteger(a.message.sequence) && Number.isInteger(b.message.sequence) ? a.message.sequence - b.message.sequence : a.index - b.index))
    .map(({ message }) => message);
}

/** Una respuesta del asistente o de una asesora, o la sugerencia que dejó el asistente. Una nota o un evento interno no lo son. */
function isReply(message) {
  if (message.author === 'bot') return message.kind !== 'note' && message.kind !== 'event';
  if (message.author === 'agent') return message.kind !== 'note' && message.delivery !== 'internal';
  return message.author === 'system' && message.kind === 'event' && /^Sugerencia:/.test(message.body || '');
}

// Solo la propuesta posterior al último turno de la clienta sigue siendo útil para responder.
export function latestSuggestion(items) {
  for (let index = items.length - 1; index >= 0; index--) {
    const message = items[index];
    if (message.author === 'system' && message.kind === 'event' && /^Sugerencia:/.test(message.body || '')) {
      return String(message.body).replace(/^Sugerencia:\s*/, '').trim();
    }
    if (message.author === 'customer' || (isReply(message) && message.author !== 'system')) return '';
  }
  return '';
}

/**
 * Qué mensajes de la clienta cubrió cada respuesta: los que llegaron desde la respuesta anterior. Un mensaje posterior a la última
 * respuesta no está cubierto. Devuelve, por secuencia de respuesta, la lista de secuencias cubiertas, y por mensaje, quién lo cubrió.
 */
export function coverage(items) {
  const covers = new Map();
  const answered = new Map();
  let open = [];
  items.forEach((message) => {
    if (message.author === 'customer') open.push(message.sequence);
    else if (isReply(message)) {
      if (open.length) {
        covers.set(message.sequence, open);
        open.forEach((sequence) => answered.set(sequence, message.sequence));
      }
      open = [];
    }
  });
  return { covers, answered };
}

const CANCEL = {
  human_took_over: 'una asesora tomó la conversación',
  channel_paused: 'canal pausado',
  superseded: 'llegó un mensaje más nuevo',
  session_expired: 'la visitante ya no tiene sesión',
  authorization_denied: 'la respuesta ya no estaba autorizada',
};

// IA31: marcas internas de los adjuntos (permiso, revisión, transcripción). La asesora ve el estado, nunca la marca ni un enlace al medio.
const MEDIA_MARK = /\s*\[media:(voice|image):([a-z]+):([0-9a-f-]{36})(?::[0-9]+)?\]/;

/** IA33: fotos con permiso concedido que siguen sin retirarse ni vencer. El servidor vuelve a decidir al abrir cada una. */
export function viewableMedia(items) {
  const open = new Set();
  items.forEach((message) => {
    const mark = message.author === 'system' ? MEDIA_MARK.exec(message.body || '') : null;
    if (!mark || mark[1] !== 'image') return;
    if (mark[2] === 'granted') open.add(mark[3]);
    else if (mark[2] === 'revoked' || mark[2] === 'purged') open.delete(mark[3]);
  });
  return open;
}
const OTHER_MARK = /\s*\[(?:media_consent:granted|auto_transcript:[0-9a-f]{12}|voice_(?:claim|wait):[0-9a-f]{12}|capability:[a-z_:]{1,80})\]/g;
// CAN06: avisos de capacidad que dejó el servidor. `blocked`: no salió el acuse; `voice_untranscribed`: nota sin texto; `degraded`: se envió en otro formato.
const CAPABILITY_MARK = /\[capability:(blocked|voice_untranscribed|degraded)(?::([a-z_]{1,40}))?(?::([a-z_]{1,24}))?\]/;

function Message({ message, covered, answeredBy, burst, preview }) {
  const date = new Date(message.at);
  const valid = !Number.isNaN(date.getTime());
  const outgoing = message.author !== 'customer';
  const event = message.kind === 'event' || message.author === 'system';
  const suggestion = isReply(message) && message.author === 'system';
  const who = outgoing && !event ? (message.actor_name || (message.author === 'bot' ? 'Asistente BSC' : 'Asesora')) + ' · ' : '';
  const time = valid ? date.toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', hour12: false }) : 'Hora no disponible';
  const label = outgoing ? deliveryLabel(message.delivery) : '';
  const status = label ? ' · ' + label : '';
  const cover = covered && covered.length ? ' · Respondió a ' + covered.length + (covered.length === 1 ? ' mensaje' : ' mensajes') : '';
  const included = !outgoing && answeredBy && burst > 1 ? ' · Incluido en la respuesta' : '';
  const queued = outgoing && ['pending', 'queued', 'in_flight'].includes(message.delivery);
  const failed = outgoing && message.delivery === 'failed';
  const uncertain = message.delivery === 'uncertain';
  const cancelled = outgoing && message.delivery === 'cancelled';
  const media = event ? MEDIA_MARK.exec(message.body || '') : null;
  const transcript = event && /\[auto_transcript:/.test(message.body || '');
  const capability = event ? CAPABILITY_MARK.exec(message.body || '') : null;
  const text = event ? String(message.body || '').replace(MEDIA_MARK, '').replace(OTHER_MARK, '').replace(suggestion ? /^Sugerencia:\s*/ : /^$/, '').trim() : message.body || '';
  const why = cancelled ? 'No se envió' + (CANCEL[message.cancel_reason] ? ': ' + CANCEL[message.cancel_reason] : '') : '';
  return (
    <div className={'bsc-conv__message' + (outgoing ? ' bsc-conv__message--out' : '') + (event ? ' bsc-conv__message--event' : '') + (media ? ' bsc-conv__message--media' : '')} data-media-kind={media ? media[1] : undefined} data-media-state={media ? media[2] : undefined} data-transcript={transcript ? 'auto' : undefined} data-capability={capability ? capability[1] : undefined} data-capability-reason={capability && capability[2] ? capability[2] : undefined} data-sequence={message.sequence} data-answered-by={answeredBy || undefined} data-covers={covered && covered.length ? covered.join(',') : undefined}>
      <div className="bsc-conv__bubble">
        {event ? <strong>{suggestion ? 'Sugerencia privada del asistente · ' : capability ? 'Aviso de canal · ' : 'Aviso interno · '}</strong> : null}
        {message.kind === 'photo' ? <p className="bsc-conv__channel">Imagen no disponible.</p> : null}
        {message.kind === 'product' ? <strong>Producto</strong> : null}
        {message.kind === 'unsupported' ? <p className="bsc-conv__channel">Contenido no compatible.</p> : null}
        <span>{message.kind === 'link' ? 'Enlace de compra' : text}</span>
        {preview}
      </div>
      <span className={'bsc-conv__time' + (uncertain || failed || cancelled ? ' bsc-conv__time--uncertain' : '')} data-delivery={message.delivery}>{who + time + status + cover + included}{uncertain ? <span className="bsc-app__sr" data-state="uncertain">. Este mensaje no se vuelve a enviar solo.</span> : null}{cancelled ? <span data-state="cancelled" data-reason={message.cancel_reason || undefined}>{' · ' + why}</span> : null}{queued ? <span className="bsc-app__sr" data-state="queued">. Aceptado en cola, aún sin acuse del canal.</span> : null}{failed ? <span className="bsc-app__sr" data-state="failed">. El canal no lo entregó: escribe de nuevo si hace falta.</span> : null}</span>
    </div>
  );
}

/**
 * @param {{thread:object, history:object, titleRef:object, canSell:boolean, onBack:Function, onBag:Function,
 *   onOlder:Function, onRetry:Function, onSeen:Function, media?:{api:object, canCorrect:boolean}}} props
 */
export function Thread({ thread, history, titleRef, canSell, quantity, owner, onBack, onBag, onNext, onOlder, onRetry, onSeen, media, children }) {
  const scroller = useRef(null);
  const atEnd = useRef(true);
  const last = useRef({ id: '', first: 0, last: 0, height: 0 });
  const seen = useRef({ id: '', sequence: 0 });
  const [unseen, setUnseen] = useState(false);
  const items = useMemo(() => ordered(history.items), [history.items]);
  const cover = useMemo(() => coverage(items), [items]);
  const viewable = useMemo(() => viewableMedia(items), [items]);
  const firstNew = useRef(0);

  // El alto cambia al crecer el borrador o aparecer un aviso de WordPress.
  // Mantener el último mensaje a la vista solo si ya se estaba leyendo al final.
  useLayoutEffect(() => {
    const node = scroller.current;
    if (!node) return undefined;
    const observer = new ResizeObserver(() => {
      if (atEnd.current && node.clientHeight) node.scrollTop = node.scrollHeight;
    });
    observer.observe(node);
    return () => observer.disconnect();
  }, [history.status]);

  const measure = () => {
    const node = scroller.current;
    if (!node) return;
    atEnd.current = node.scrollHeight - node.scrollTop - node.clientHeight < NEAR_END;
  };

  const markRead = () => {
    const node = scroller.current;
    const tail = items.length ? items[items.length - 1].sequence : 0;
    if (!node || !Number.isInteger(tail) || tail < 1 || !atEnd.current || !node.clientHeight || document.visibilityState === 'hidden') return;
    if (seen.current.id === history.id && seen.current.sequence >= tail) return;
    seen.current = { id: history.id, sequence: tail };
    onSeen(history.id, tail);
  };

  useLayoutEffect(() => {
    const node = scroller.current;
    if (!node || history.status !== 'ready') return;
    const previous = last.current;
    const first = items.length ? items[0].sequence : 0;
    const tail = items.length ? items[items.length - 1].sequence : 0;
    if (previous.id !== history.id) {
      const unread = Number.isInteger(thread.unread) ? thread.unread : 0;
      const anchor = unread > 1 && unread < items.length ? node.querySelector('[data-sequence="' + items[items.length - unread].sequence + '"]') : null;
      if (anchor) {
        // Abrir con varios mensajes sin leer: la lectura empieza en el primero, no al final.
        node.scrollTop += anchor.getBoundingClientRect().top - node.getBoundingClientRect().top;
        measure();
      } else {
        node.scrollTop = node.scrollHeight;
        atEnd.current = true;
      }
      firstNew.current = 0;
      setUnseen(false);
    } else if (first && previous.first && first < previous.first) {
      // Se cargaron mensajes anteriores: se conserva lo que se estaba leyendo.
      node.scrollTop += node.scrollHeight - previous.height;
    } else if (tail > previous.last) {
      if (atEnd.current) node.scrollTop = node.scrollHeight;
      else {
        // El primer mensaje nuevo queda como ancla mientras haya otros llegando.
        if (!firstNew.current) firstNew.current = (items.find((message) => message.sequence > previous.last) || {}).sequence || 0;
        setUnseen(true);
      }
    }
    last.current = { id: history.id, first, last: tail, height: node.scrollHeight };
    markRead();
  }, [history.id, history.status, items]);

  useEffect(() => {
    const onVisible = () => { measure(); markRead(); };
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  });

  const jump = () => {
    const node = scroller.current;
    const anchor = node && firstNew.current ? node.querySelector('[data-sequence="' + firstNew.current + '"]') : null;
    if (node && anchor) node.scrollTop += anchor.getBoundingClientRect().top - node.getBoundingClientRect().top;
    else if (node) node.scrollTop = node.scrollHeight;
    firstNew.current = 0;
    if (node) measure();
    setUnseen(false);
    markRead();
  };

  let day = '';
  const rows = [];
  const previewFor = (message) => {
    const mark = media && message.author === 'system' ? MEDIA_MARK.exec(message.body || '') : null;
    if (!mark || mark[1] !== 'image' || mark[2] !== 'granted' || !viewable.has(mark[3])) return null;
    return <MediaPreview key={thread.id + mark[3]} api={media.api} thread={thread} event={mark[3]} canCorrect={media.canCorrect} />;
  };
  items.forEach((message) => {
    const date = new Date(message.at);
    if (!Number.isNaN(date.getTime())) {
      const label = dayLabel(date);
      if (label !== day) { rows.push(<div className="bsc-conv__day" key={'d' + message.sequence + label}>{label}</div>); day = label; }
    }
    const covered = cover.covers.get(message.sequence);
    const answeredBy = cover.answered.get(message.sequence);
    const burst = answeredBy ? (cover.covers.get(answeredBy) || []).length : 0;
    rows.push(<Message message={message} covered={covered} answeredBy={answeredBy} burst={burst} preview={previewFor(message)} key={message.sequence ?? message.id} />);
  });

  return (
    <section className="bsc-conv__thread" aria-label="Conversación">
      <div className="bsc-conv__thread-head">
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={onBack} aria-label="← Volver"><Icon name="back" /></button>
        <Avatar thread={thread} />
        <div>
          <h2 tabIndex="-1" ref={titleRef}>{labelOf(thread)}</h2>
          <span className="bsc-conv__channel">{channelName(thread.channel)}{owner ? ' · Contigo' : ''}</span>
          {capabilitySummary(thread) ? <span className="bsc-conv__channel" data-state="capability-summary">{capabilitySummary(thread)}</span> : null}
        </div>
        {onNext ? (
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__next" data-next-pending onClick={onNext}
            aria-label="Siguiente pendiente" title="Abre el siguiente chat por revisar sin tomarlo">
            <Icon name="nextChat" />
            <span>Siguiente pendiente</span>
          </button>
        ) : null}
        {canSell ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__bag" onClick={onBag} aria-label="Bolsa"><Icon name="bag" /><span>Bolsa</span>{quantity > 0 ? <b>{quantity}</b> : null}</button> : null}
      </div>
      <div className="bsc-conv__history-wrap">
        <div className="bsc-conv__history" ref={scroller} onScroll={() => { measure(); if (atEnd.current) { firstNew.current = 0; setUnseen(false); markRead(); } }} data-history>
          {history.status === 'loading' ? <p className="bsc-conv__empty" role="status">Cargando historial…</p> : null}
          {history.status === 'error' ? (
            <div data-state="error">
              <p className="bsc-conv__empty" role="alert">No se pudo cargar el historial. Pulsa «Reintentar»; lo que tienes escrito en la respuesta sigue ahí.</p>
              <button type="button" className="bsc-conv__button" onClick={onRetry}>Reintentar</button>
            </div>
          ) : null}
          {history.status === 'ready' ? (
            <>
              {history.next ? (
                <button type="button" className="bsc-conv__button bsc-conv__older" disabled={history.loadingOlder} onClick={onOlder}>
                  {history.loadingOlder ? 'Cargando mensajes anteriores…' : 'Cargar mensajes anteriores'}
                </button>
              ) : null}
              {items.length === 0 ? <p className="bsc-conv__empty">Todavía no hay mensajes.</p> : null}
              {rows}
            </>
          ) : null}
        </div>
        {unseen ? <button type="button" className="bsc-conv__button bsc-conv__new-messages" onClick={jump}>Mensajes nuevos · Saltar al último</button> : null}
      </div>
      {ReactChildrenWithSuggestion(children, history.status === 'ready' ? latestSuggestion(items) : '')}
    </section>
  );
}

function ReactChildrenWithSuggestion(children, suggestion) {
  return Array.isArray(children)
    ? children.map((child) => ReactChildrenWithSuggestion(child, suggestion))
    : isValidElement(children) && children.type === Composer ? cloneElement(children, { suggestion }) : children;
}
