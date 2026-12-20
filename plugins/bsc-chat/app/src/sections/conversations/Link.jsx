// Enlace de pago (APP06): confirmación previa al envío y estado del enlace y del pedido.
// «Preparar enlace» (POST cart/link) y «Enviar enlace» (POST cart/share) son pasos distintos; el segundo solo vive en el diálogo.
import { Fragment, createElement, useEffect, useRef } from '@wordpress/element';
import { labelOf } from './List.jsx';
import { DELIVERY, ORDER_STATE, PAYMENT, channelName, clock, dateTime, maskDestination, money } from './store.js';

// CNX07: un 202 solo significa «aceptado en cola». Hasta el acuse del canal el estado es «En cola»;
// «Entregado» y «Leído» llegan con el acuse, y «Falló» y «Por confirmar» piden una acción distinta.
const QUEUED = ['pending', 'queued', 'in_flight'];
export function deliveryLabel(delivery, { long = false } = {}) {
  if (QUEUED.includes(delivery)) return long ? 'En cola · Pendiente de acuse' : 'En cola';
  return DELIVERY[delivery] || '';
}

/**
 * Diálogo nativo (`<dialog>` con `showModal`): queda en la capa superior del navegador, atrapa el foco y se cierra con Escape.
 * Un `position: fixed` no serviría aquí, porque el contenedor de la aplicación aísla sus descendientes.
 * @param {{thread:object, link:{expires_at:string, display_host?:string}, lines:object[], subtotal:number, diffs:object[],
 *   blocked:string, busy:boolean, error:string, now:number, onSend:Function, onClose:Function}} props
 */
export function LinkDialog({ thread, link, lines, subtotal, diffs, blocked, busy, error, now, onSend, onClose }) {
  const box = useRef(null);
  const heading = useRef(null);
  useEffect(() => {
    const node = box.current;
    if (node && !node.open && node.showModal) node.showModal();
    if (heading.current) heading.current.focus();
    return () => { if (node && node.open && node.close) node.close(); };
  }, []);
  const expired = !(Date.parse(link.expires_at) > now);
  const destination = maskDestination(thread.destination);
  const reason = expired ? 'El enlace caducó. Cierra y prepara uno nuevo.' : blocked;
  return (
    <dialog
      className="bsc-conv__modal-box"
      aria-labelledby="bsc-link-title"
      ref={box}
      data-state="link-confirm"
      onCancel={(event) => { event.preventDefault(); onClose(); }}
    >
      <h3 id="bsc-link-title" tabIndex="-1" ref={heading}>Confirmar envío del enlace</h3>
      <dl className="bsc-conv__facts">
        <div><dt>Destinataria</dt><dd>{labelOf(thread)}</dd></div>
        <div><dt>Canal</dt><dd>{channelName(thread.channel) + (destination ? ' · ' + destination : '')}</dd></div>
        <div><dt>Caduca</dt><dd data-link-expiry>{expired ? 'Caducó' : dateTime(link.expires_at) || 'Caducidad no disponible'}</dd></div>
        <div><dt>Envío</dt><dd>Por calcular</dd></div>
      </dl>
      <ul className="bsc-conv__summary" aria-label="Resumen de la compra">
        {lines.map((line) => (
          <li key={line.key}><span>{line.quantity + ' × ' + line.label + (line.variant_key ? ' ' + line.variant_key : '')}</span><strong>{money(line.unit_cents * line.quantity)}</strong></li>
        ))}
      </ul>
      <dl className="bsc-conv__facts"><div><dt>Subtotal</dt><dd>{money(subtotal)}</dd></div></dl>
      {diffs.length > 0 ? (
        <div className="bsc-conv__warn" role="status" data-state="link-diffs">
          <strong>Cambios de precio</strong>
          {diffs.map((diff) => <span key={diff.key}>{diff.label + ': antes ' + money(diff.was) + ' · ahora ' + money(diff.now)}</span>)}
        </div>
      ) : <p className="bsc-conv__channel" data-state="link-no-diffs">Sin cambios de precio desde que revisaste la bolsa.</p>}
      {reason ? <p className="bsc-conv__note-warn" role="alert" data-state="link-blocked">{reason}</p> : null}
      {error ? <p className="bsc-conv__note-warn" role="alert" data-state="link-error">{error}</p> : null}
      <div className="bsc-conv__modal-actions">
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary" onClick={onClose}>Volver a la bolsa</button>
        <button type="button" className="bsc-conv__button" disabled={busy || expired || Boolean(blocked)} onClick={onSend}>{busy ? 'Enviando…' : 'Enviar enlace'}</button>
      </div>
    </dialog>
  );
}

/** Estado del último enlace enviado (del historial) y de los pedidos del hilo. */
export function LinkStatus({ message, link, orders, now, onRetryOrders }) {
  const expired = link && link.expires_at && !(Date.parse(link.expires_at) > now);
  const queuedOnly = !message && link && link.queued;
  const delivery = message ? message.delivery : 'pending';
  return (
    <>
      {message || queuedOnly ? (
        <section className="bsc-conv__status-block" aria-label="Estado del enlace" data-state="link-status">
          <h3 className="bsc-conv__detail-heading">Enlace de pago</h3>
          <div className="bsc-conv__detail-line">
            <span>{(QUEUED.includes(delivery) ? 'Solicitado' : 'Enviado') + (message && clock(message.at) ? ' · ' + clock(message.at) : '')}</span>
            <strong data-link-delivery={delivery}>{deliveryLabel(delivery, { long: true }) || 'En cola · Pendiente de acuse'}</strong>
          </div>
          {delivery === 'failed' ? <p className="bsc-conv__note-warn" role="alert" data-state="link-failed">El canal no entregó el enlace. No se reenvía solo: prepara y envía uno nuevo.</p> : null}
          {delivery === 'uncertain' ? <p className="bsc-conv__channel" role="status" data-state="link-uncertain">No se sabe si llegó. Confirma con la clienta antes de enviar otro.</p> : null}
          {link && link.expires_at ? <p className="bsc-conv__channel" data-link-expiry-sent>{expired ? 'El enlace caducó. Prepara otro si la clienta lo necesita.' : 'Caduca ' + dateTime(link.expires_at)}</p> : null}
        </section>
      ) : null}
      {orders.status === 'ready' ? (
        <section className="bsc-conv__status-block" aria-label="Pedidos" data-state="orders">
          <h3 className="bsc-conv__detail-heading">Pedido</h3>
          {orders.items.map((order) => (
            <div className="bsc-conv__detail-line" key={order.number}>
              <span>{'#' + order.number}</span>
              <strong>{(PAYMENT[order.payment] || 'Pago por confirmar') + (order.payment === 'paid' && ORDER_STATE[order.state] ? ' · ' + ORDER_STATE[order.state] : '')}</strong>
            </div>
          ))}
        </section>
      ) : null}
      {orders.status === 'error' ? (
        <section className="bsc-conv__status-block" aria-label="Pedidos" data-state="orders-error">
          <h3 className="bsc-conv__detail-heading">Pedido</h3>
          <p className="bsc-conv__note-warn" role="alert">{orders.wait > now ? 'No se pudieron consultar los pedidos: hay demasiadas solicitudes. Se reintentará solo.' : 'No se pudieron consultar los pedidos. Esto no significa que no haya pedido.'}</p>
          {onRetryOrders ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary" disabled={orders.wait > now} onClick={onRetryOrders}>Reintentar</button> : null}
        </section>
      ) : null}
      {orders.status === 'forbidden' ? <p className="bsc-conv__channel" role="status" data-state="orders-forbidden">Ya no tienes permiso para ver los pedidos de este chat.</p> : null}
      {orders.status === 'ready' && orders.stale ? <p className="bsc-conv__channel" role="status" data-state="orders-stale">No se pudo actualizar; se muestran los últimos pedidos conocidos.</p> : null}
      {orders.status === 'empty' && message ? <p className="bsc-conv__channel" data-state="orders-empty">Aún no hay pedido de este enlace.</p> : null}
    </>
  );
}
