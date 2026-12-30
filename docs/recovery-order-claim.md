# Contrato de reanudación de pedido

`inc/recovery-order-claim.php` define un gate y claims firmados para un futuro flujo de reanudación de pedidos. Está aislado y no se carga desde `functions.php`; tampoco registra endpoints, ganchos, agenda o remitentes.

Antes de emitir o verificar un claim, el integrador debe recalcular la cotización con WooCommerce y BSC. El adaptador entrega `stock_valid: true` solo después de revisar las existencias actuales; entrega `currency`, `total_minor` incluido el envío, impuestos y descuentos vigentes, y `lines` con producto, variación, cantidad y clave BSC de variante. La función compara esos datos con el pedido. Cualquier lectura incompleta, dato mal tipado, cambio de precio/total o cambio de selección bloquea la operación.

El gate requiere una señal booleana de consentimiento vigente, pedido de cuenta en estado `pending`, pago aún necesario, ausencia de fecha de pago, referencia de transacción, estado Wompi pendiente y revisión manual. `on-hold` se trata como pago incierto. El claim HMAC queda ligado al ID, titular, clave del pedido y vencimiento; dura entre un minuto y un día. Verificarlo vuelve a evaluar titularidad, pago, consentimiento y cotización actual.

`bsc_order_recovery_current_quote()` lee los productos y variantes actuales mediante WooCommerce y la matriz de variantes BSC. Comprueba que la variante siga habilitada, el precio unitario coincida, el producto sea comprable y haya existencias actuales más la reserva vigente del mismo pedido. Para el total completo requiere un resolver inyectado que calcule ahora descuentos, impuestos y envío a partir del destino; si falta o falla, no hay quote válida. `bsc_order_recovery_current_email_consent()` consulta `bsc_abandoned_cart_authorized_email()` y verifica que el correo autorizado de la cuenta coincida con el del pedido. Si el proveedor no existe o no concede permiso, deniega.

La inspección privada se puede ejecutar con `wp eval-file tools/recovery-order-check.php <order-id>` únicamente en `local` o `staging`. No imprime ID, correo ni datos del pedido, no emite un claim y no envía nada. El resolver de totales debe instalar `bsc_order_recovery_readonly_totals` en la sesión WP-CLI; sin él el resultado es inelegible por `quote_changed`. Para una prueba sin órdenes reales, `php tests/order-recovery-claim.php` corre dobles sintéticos del producto, variante, pedido, consentimiento y quote.

Este claim no inicia ni reserva un intento de pago, no impide replay dentro de su vida útil y no sustituye la idempotencia de la pasarela. La integración futura debe añadir una reserva atómica del intento antes de crear una transacción, usar la ruta `order-pay` de WooCommerce con su autorización estándar y reconsultar el estado después de tomar esa reserva. El estado incierto siempre debe cancelar la recuperación.

Para BSC-13, `bsc_abandoned_cart_has_open_payment_order()` consulta pedidos `pending`/`on-hold` actuales y falla cerrada si no puede leerlos. El remitente del carrito vuelve a ejecutar la elegibilidad dentro del callback justo antes de invocar la plantilla.

Para BSC-21, la agenda de recompra existente ya relee historial, consentimiento y catálogo y usa la reserva transversal `ReserveContact`; el adaptador ahora resta cantidades reembolsadas por línea del historial pagado y omite líneas totalmente devueltas. El texto y los canales siguen sujetos a la configuración y compuerta existentes.

## Cotización vigente y consulta a Wompi (BSC-14)

`inc/recovery-quote.php` (también aislado, sin ganchos ni envío) aporta tres piezas:

- `bsc_order_recovery_readonly_totals()` recalcula ahora el total del pedido pendiente: líneas al precio actual, cupones revalidados con `WC_Discounts` (vigencia, límites, mínimos), envío por destino con las tarifas de BSC (gratis desde el umbral de 300.000 COP sobre lo que se envía, después de descuentos, o con cupón de envío gratis) e impuestos exclusivos si WooCommerce los tiene activos. Falla cerrado si hay reembolsos, destino ausente, cupón inválido o precios con impuesto incluido. Sin esta cotización la recuperación queda bloqueada (`quote_changed`).
- `bsc_order_recovery_wompi_status()` consulta a Wompi, con el cliente existente del gateway, todas las transacciones con la referencia del pedido. Solo `none` o `final_failed` (DECLINED/VOIDED/ERROR) permiten seguir; `APPROVED`, `PENDING`, un estado desconocido, una referencia ajena o un fallo de la API bloquean.
- `bsc_order_recovery_prepare_reminder()` recarga el pedido, evalúa elegibilidad, consulta Wompi y vuelve a recargar y evaluar tras la llamada: un pago que llega mientras se cotiza o se consulta bloquea el recordatorio. No cobra ni envía; el envío sigue desactivado.

Pruebas: `BSC_LOCAL_INTEGRATION=1 php tests/recovery-quote-integration.php` (pedidos desechables, HTTP de Wompi simulado con `pre_http_request`).
