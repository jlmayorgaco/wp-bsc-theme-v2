// Hilo: cabecera, mensajes con autor, hora y estado de entrega, y la lectura que no se mueve cuando llega algo nuevo.
// Paridad con assets/js/thread.js. Mensaje nuevo con la persona leyendo más arriba: la posición se mantiene y se
// ofrece «Saltar al último». Pegada al final, la vista sigue el último mensaje.
import { Fragment, createElement, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { Avatar } from './List.jsx';
import { Icon } from '../../shell/InboxControls.jsx';
import { channelName } from './store.js';
import { deliveryLabel } from './Link.jsx';

const NEAR_END = 32;

function dayLabel(date) {
  const key = date.toLocaleDateString('es-CO');
  return key === new Date().toLocaleDateString('es-CO') ? 'Hoy' : key;
}

function Message({ message }) {
  const date = new Date(message.at);
  const valid = !Number.isNaN(date.getTime());
  const outgoing = message.author !== 'customer';
  const event = message.kind === 'event' || message.author === 'system';
  const who = outgoing && !event ? (message.actor_name || (message.author === 'bot' ? 'Asistente BSC' : 'Asesora')) + ' · ' : '';
  const time = valid ? date.toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', hour12: false }) : 'Hora no disponible';
  const label = outgoing ? deliveryLabel(message.delivery) : '';
  const status = label ? ' · ' + label : '';
  const queued = outgoing && ['pending', 'queued', 'in_flight'].includes(message.delivery);
  const failed = outgoing && message.delivery === 'failed';
  const uncertain = message.delivery === 'uncertain';
  return (
    <div className={'bsc-conv__message' + (outgoing ? ' bsc-conv__message--out' : '') + (event ? ' bsc-conv__message--event' : '')} data-sequence={message.sequence}>
      <div className="bsc-conv__bubble">
        {event ? <strong>Evento interno · </strong> : null}
        {message.kind === 'photo' ? <p className="bsc-conv__channel">Imagen no disponible.</p> : null}
        {message.kind === 'product' ? <strong>Producto</strong> : null}
        {message.kind === 'unsupported' ? <p className="bsc-conv__channel">Contenido no compatible.</p> : null}
        <span>{message.kind === 'link' ? 'Enlace de compra' : message.body || ''}</span>
      </div>
      <span className={'bsc-conv__time' + (uncertain || failed ? ' bsc-conv__time--uncertain' : '')} data-delivery={message.delivery}>{who + time + status}{uncertain ? <span className="bsc-app__sr" data-state="uncertain">. Este mensaje no se vuelve a enviar solo.</span> : null}{queued ? <span className="bsc-app__sr" data-state="queued">. Aceptado en cola, aún sin acuse del canal.</span> : null}{failed ? <span className="bsc-app__sr" data-state="failed">. El canal no lo entregó: escribe de nuevo si hace falta.</span> : null}</span>
    </div>
  );
}

/**
 * @param {{thread:object, history:object, titleRef:object, canSell:boolean, onBack:Function, onBag:Function,
 *   onOlder:Function, onRetry:Function, onSeen:Function}} props
 */
export function Thread({ thread, history, titleRef, canSell, quantity, owner, onBack, onBag, onOlder, onRetry, onSeen, children }) {
  const scroller = useRef(null);
  const atEnd = useRef(true);
  const last = useRef({ id: '', first: 0, last: 0, height: 0 });
  const seen = useRef({ id: '', sequence: 0 });
  const [unseen, setUnseen] = useState(false);
  const items = history.items;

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
      node.scrollTop = node.scrollHeight;
      atEnd.current = true;
      setUnseen(false);
    } else if (first && previous.first && first < previous.first) {
      // Se cargaron mensajes anteriores: se conserva lo que se estaba leyendo.
      node.scrollTop += node.scrollHeight - previous.height;
    } else if (tail > previous.last) {
      if (atEnd.current) node.scrollTop = node.scrollHeight;
      else setUnseen(true);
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
    if (node) node.scrollTop = node.scrollHeight;
    atEnd.current = true;
    setUnseen(false);
    markRead();
  };

  let day = '';
  const rows = [];
  items.forEach((message) => {
    const date = new Date(message.at);
    if (!Number.isNaN(date.getTime())) {
      const label = dayLabel(date);
      if (label !== day) { rows.push(<div className="bsc-conv__day" key={'d' + message.sequence + label}>{label}</div>); day = label; }
    }
    rows.push(<Message message={message} key={message.sequence ?? message.id} />);
  });

  return (
    <section className="bsc-conv__thread" aria-label="Conversación">
      <div className="bsc-conv__thread-head">
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={onBack} aria-label="← Volver"><Icon name="back" /></button>
        <Avatar thread={thread} />
        <div>
          <h2 tabIndex="-1" ref={titleRef}>{thread.display_name}</h2>
          <span className="bsc-conv__channel">{channelName(thread.channel)}{owner ? ' · Contigo' : ''}</span>
        </div>
        {canSell ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__bag" onClick={onBag} aria-label="Bolsa"><Icon name="bag" /><span>Bolsa</span>{quantity > 0 ? <b>{quantity}</b> : null}</button> : null}
      </div>
      <div className="bsc-conv__history-wrap">
        <div className="bsc-conv__history" ref={scroller} onScroll={() => { measure(); if (atEnd.current) { setUnseen(false); markRead(); } }} data-history>
          {history.status === 'loading' ? <p className="bsc-conv__empty" role="status">Cargando historial…</p> : null}
          {history.status === 'error' ? (
            <div data-state="error">
              <p className="bsc-conv__empty" role="alert">No se pudo cargar el historial.</p>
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
      {children}
    </section>
  );
}
