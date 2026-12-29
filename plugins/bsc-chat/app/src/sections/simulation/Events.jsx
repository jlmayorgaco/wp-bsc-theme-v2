import { createElement } from '@wordpress/element';

const payments = {
  none: 'Sin pago', pending: 'Pendiente', approved: 'Aprobado',
  rejected: 'Rechazado', refunded: 'Devuelto',
};

// Solo se muestra el estado financiero sintético autorizado.
export function SalesEvents({ state }) {
  if (!state || typeof state.payment !== 'string' || !Object.hasOwn(payments, state.payment)) return null;
  const refunds = Number(state.refunds) || 0;
  return (
    <section className="bsc-practice__sales-events" aria-label="Estado financiero de prueba">
      <h4>Wompi de prueba</h4>
      <p role="status">{payments[state.payment]}</p>
      {refunds > 0 ? <p>{refunds} {refunds === 1 ? 'devolución' : 'devoluciones'}</p> : null}
    </section>
  );
}
