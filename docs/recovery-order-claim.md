# Contrato de reanudación de pedido

`inc/recovery-order-claim.php` define un gate y claims firmados para un futuro flujo de reanudación de pedidos. Está aislado y no se carga desde `functions.php`; tampoco registra endpoints, ganchos, agenda o remitentes.

Antes de emitir o verificar un claim, el integrador debe recalcular la cotización con WooCommerce y BSC. El adaptador entrega `stock_valid: true` solo después de revisar las existencias actuales; entrega `currency`, `total_minor` incluido el envío, impuestos y descuentos vigentes, y `lines` con producto, variación, cantidad y clave BSC de variante. La función compara esos datos con el pedido. Cualquier lectura incompleta, dato mal tipado, cambio de precio/total o cambio de selección bloquea la operación.

El gate requiere una señal booleana de consentimiento vigente, pedido de cuenta en estado `pending`, pago aún necesario, ausencia de fecha de pago, referencia de transacción, estado Wompi pendiente y revisión manual. `on-hold` se trata como pago incierto. El claim HMAC queda ligado al ID, titular, clave del pedido y vencimiento; dura entre un minuto y un día. Verificarlo vuelve a evaluar titularidad, pago, consentimiento y cotización actual.

Este claim no inicia ni reserva un intento de pago, no impide replay dentro de su vida útil y no sustituye la idempotencia de la pasarela. La integración futura debe añadir una reserva atómica del intento antes de crear una transacción, usar la ruta `order-pay` de WooCommerce con su autorización estándar y reconsultar el estado después de tomar esa reserva. El estado incierto siempre debe cancelar la recuperación.

Para BSC-13, `bsc_abandoned_cart_has_open_payment_order()` consulta pedidos `pending`/`on-hold` actuales y falla cerrada si no puede leerlos. El remitente del carrito vuelve a ejecutar la elegibilidad dentro del callback justo antes de invocar la plantilla.

Para BSC-21, la agenda de recompra existente ya relee historial, consentimiento y catálogo y usa la reserva transversal `ReserveContact`; el adaptador ahora resta cantidades reembolsadas por línea del historial pagado y omite líneas totalmente devueltas. El texto y los canales siguen sujetos a la configuración y compuerta existentes.
