import { createElement } from '@wordpress/element';
import { roles } from './Roles.jsx';

// Solo identificadores del ejercicio. El historial de mensajes nunca entra en la exportación.
const actionLabels = {
  refund: 'Devolución total',
  member: 'Cuenta verificada', guest: 'Compra como invitada', wa_consent: 'Autorización de WhatsApp',
  wa_consumer: 'Factura de consumidor final', wa_recipient: 'Destinatario', wa_review: 'Confirmación del pedido',
  wa_correct: 'Corrección de dirección', coupon: 'Aplicación de cupón', change_qty: 'Cambio de cantidad',
  remove_second: 'Retiro de producto', saved_address: 'Dirección guardada', new_address: 'Nueva dirección',
  wompi: 'Apertura de Wompi', wompi_approved: 'Pago aprobado', dispatch: 'Registro de guía',
  received: 'Entrega confirmada', missing: 'Entrega pendiente', change_order: 'Solicitud de cambio',
  product: 'Consulta de productos', add: 'Agregar protector', add_second: 'Agregar espuma',
  add_proposed: 'Agregar producto sugerido', search: 'Búsqueda en el catálogo',
  quote: 'Cotización', confirm: 'Confirmación de cotización', pay: 'Pago de prueba',
  shipping: 'Consulta de envío', tracking: 'Consulta de pedido', human: 'Solicitud de asesora',
  take: 'Asesora toma el chat', reply: 'Respuesta de asesora', note: 'Nota privada', resume: 'Devolver al bot',
  deliver: 'Entrega registrada', price_change: 'Cambio de precio', stock_error: 'Producto agotado',
  payment_reject: 'Pago rechazado', payment_duplicate: 'Acuse duplicado', payment_late: 'Acuse tardío',
  reset: 'Reinicio', meta_rate_limit: 'Límite de envíos', meta_rejected: 'Rechazo de Meta',
  meta_timeout: 'Conexión interrumpida', meta_server_error: 'Error de servicio',
  off_topic: 'Consulta fuera de alcance', clarify: 'Solicitud de aclaración', receipts_reverse: 'Acuses invertidos',
  advance: 'Avance del reloj', message: 'Mensaje de clienta',
};
const stageLabels = {
  refunded: 'Devuelto',
  browse: 'Exploración', catalog: 'Catálogo', cart: 'Carrito', quoted: 'Cotización', confirmed: 'Confirmado',
  address: 'Entrega', checkout: 'Listo para pagar', wa_permission: 'Autorización',
  wa_consumer: 'Factura', wa_saved: 'Dirección guardada', wa_name: 'Destinatario', wa_delivery: 'Entrega',
  wa_summary: 'Resumen', payment_pending: 'Pago pendiente', payment_failed: 'Pago rechazado',
  paid: 'Pagado', shipped: 'En camino', delivered: 'Entregado',
};

export function safeTimeline(rows) {
  return (Array.isArray(rows) ? rows : []).flatMap((row) => {
    if (!row || !Number.isSafeInteger(row.step) || row.step < 1 || typeof row.role !== 'string' || (!Object.hasOwn(roles, row.role) && row.role !== 'system')
      || typeof row.action !== 'string' || !Object.hasOwn(actionLabels, row.action)
      || typeof row.stage !== 'string' || (row.stage !== '' && !Object.hasOwn(stageLabels, row.stage))
      || !Number.isSafeInteger(row.seconds) || row.seconds < 0 || row.seconds > 31622400
      || !Number.isSafeInteger(row.ledger) || row.ledger < 0) return [];
    return [{ step: row.step, role: row.role, action: row.action, seconds: row.seconds, stage: row.stage, ledger: row.ledger }];
  });
}

export function Timeline({ rows }) {
  const events = safeTimeline(rows);
  function exportEvents() {
    const url = URL.createObjectURL(new Blob([JSON.stringify(events, null, 2)], { type: 'application/json' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'historia-sintetica.json';
    link.click();
    URL.revokeObjectURL(url);
  }
  return <section className="bsc-practice__trace" aria-label="Historial sintético">
    <strong>Historial sintético</strong>
    {events.length ? <ol start={Math.max(1, events.length - 5)}>{events.slice(-6).map((event) => <li key={event.step}>
      {roles[event.role] || 'Sistema'} · {actionLabels[event.action] || 'Actividad de prueba'}{event.seconds ? ' · +' + (event.seconds % 3600 === 0 ? (event.seconds / 3600) + ' h' : event.seconds + ' s') : ''}{event.stage ? ' · ' + stageLabels[event.stage] : ''}
    </li>)}</ol> : <p>Sin eventos para exportar.</p>}
    <button type="button" disabled={!events.length} onClick={exportEvents}>Exportar eventos sintéticos</button>
  </section>;
}
