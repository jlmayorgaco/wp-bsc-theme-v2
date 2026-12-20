// Panel de compra: lo que la clienta tiene en la bolsa de este chat (lectura de `threads/{id}/cart`, igual que la
// bandeja PHP). Marca la línea cuyo precio cambió o se quedó sin stock y pide confirmar el nuevo total.
// El editor de SALE07 (`assets/js/cart.js`) todavía no está conectado en la vista PHP, así que tampoco aquí.
import { Fragment, createElement } from '@wordpress/element';
import { lineKey, money } from './store.js';

const MARKS = { price: 'Cambió el precio', stock: 'Sin stock' };

function Line({ line, mark, before }) {
  const product = line.product || line;
  const total = line.total_cents ?? product.unit_cents * line.quantity;
  return (
    <div className={'bsc-conv__product' + (mark ? ' bsc-conv__product--changed' : '')} data-line={lineKey(line)}>
      <span className="bsc-conv__product-art" aria-hidden="true" />
      <div className="bsc-conv__product-info">
        <span className="bsc-conv__channel">{product.sku || 'Producto'}</span>
        <strong>{product.label || product.name || 'Producto'}</strong>
        <span className="bsc-conv__channel">{product.variant_key || product.variant || ''}</span>
        {mark ? (
          <span className="bsc-conv__mark" role="status">
            {MARKS[mark]}
            {mark === 'price' && before ? ' · antes ' + money(before.unit * line.quantity) : ''}
          </span>
        ) : null}
        <div className="bsc-conv__detail-line">
          <span className="bsc-conv__channel">{'Cant. ' + line.quantity}</span>
          <strong>{money(total)}</strong>
        </div>
      </div>
    </div>
  );
}

/**
 * @param {{cart:{status:string, data:object|null, before:object|null}, changes:object, confirmed:boolean, canSell:boolean,
 *   titleRef:object, onBack:Function, onConfirm:Function}} props
 */
export function Cart({ cart, changes, confirmed, canSell, hasThread, titleRef, onBack, onConfirm, onRetry }) {
  const marked = Object.keys(changes).length > 0;
  let body;
  if (!hasThread) body = <p className="bsc-conv__empty">Selecciona una conversación para ver su contexto.</p>;
  else if (!canSell) body = <p className="bsc-conv__empty">Sin acceso al detalle de venta.</p>;
  else if (cart.status === 'forbidden') body = <p className="bsc-conv__empty" role="status" data-state="cart-forbidden">No puedes ver la bolsa de este chat.</p>;
  else if (cart.status === 'loading') body = <p className="bsc-conv__empty" role="status">Cargando la bolsa…</p>;
  else if (cart.status === 'error') {
    body = (
      <div data-state="error">
        <p className="bsc-conv__empty" role="alert">No se pudo consultar la bolsa.</p>
        <button type="button" className="bsc-conv__button" onClick={onRetry}>Reintentar</button>
      </div>
    );
  } else if (!cart.data || !cart.data.lines || cart.data.lines.length === 0) body = <p className="bsc-conv__empty">No hay productos asociados.</p>;
  else {
    body = (
      <>
        <h3 className="bsc-conv__detail-heading">Carrito</h3>
        {cart.data.lines.map((line) => <Line key={lineKey(line)} line={line} mark={changes[lineKey(line)]} before={cart.before ? cart.before[lineKey(line)] : null} />)}
        {marked && !confirmed ? (
          <div className="bsc-conv__warn" role="alert" data-state="price-changed">
            <p>El precio o el stock de una línea cambió. Revisa el total antes de compartir la compra.</p>
            <button type="button" className="bsc-conv__button" onClick={onConfirm}>Confirmar nuevo total</button>
          </div>
        ) : null}
        <div className="bsc-conv__detail-line">
          <strong>Subtotal</strong>
          <strong>{money(cart.data.subtotal_cents)}</strong>
        </div>
        <p className="bsc-conv__channel">Envío · Por calcular</p>
      </>
    );
  }
  return (
    <aside className="bsc-conv__detail" aria-label="Detalle de la conversación">
      <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={onBack}>← Volver al chat</button>
      <h2 tabIndex="-1" ref={titleRef}>Detalle</h2>
      <div data-detail-body>{body}</div>
    </aside>
  );
}
