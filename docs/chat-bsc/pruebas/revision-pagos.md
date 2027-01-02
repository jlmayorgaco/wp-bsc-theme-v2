# Revisión independiente de cobros y concurrencia (REV01)

Lectura crítica del cobro del chat y del tema, sin dar nada por correcto. Cada hallazgo plausible tiene una prueba local determinista que lo confirma o lo descarta: `tests/rev01-payment-concurrency-integration.php`, con WooCommerce/HPOS, inventario dual, Bubble Points y conciliación Wompi reales, y procesos PHP independientes (cada uno con su propia sesión de MySQL) coordinados con archivos.

## Recorrido revisado

| Tramo | Código | Protección encontrada |
|---|---|---|
| Diálogo y confirmación en WhatsApp | `WhatsAppCheckout::advance`, `Module::whatsapp_checkout_turn` | bloqueo `wa_checkout:<hilo>`, versión del hilo (`accepts_bot_reply`), huella del presupuesto recalculada antes de confirmar |
| Creación del pedido | `WhatsAppOrder::place` dentro de `UnitOfWork` y `BSC_DB_Lock::within_existing_transaction` | `OrderStore::reserve` (gana una versión del carrito), `bind`, total y descuento comparados con el aprobado, `BSC_Order_Stock::allocate` |
| Enlace de pago | `WompiCheckout::message` y `renew` | elegibilidad (canal, hilo, generación, estado, importe aprobado, reserva vigente), firma de integridad, renovación limitada a la reserva bajo `payment-order` y `stock-order` |
| Evento y conciliación | `bsc_wompi_process_webhook`, `bsc_wompi_reconcile_transaction` | firma, consulta privada por ID, bloqueo `payment-order:<pedido>`, marcas `_bsc_wompi_events`, `_bsc_wompi_approved_id`, `_bsc_wompi_pending_id`, verificación tras guardar |
| Reintentos | `wompi-recovery.php` | Action Scheduler con clave por ID, ambiente e intento; veto de vencimiento mientras el banco resuelve |
| Inventario | `BSC_Order_Stock`, `BSC_Stock` | `stock-order:<pedido>`, `stock-product:<producto>`, transacción con punto de guardado, decremento condicional en productos simples |
| Puntos | Bubble Points (`woocommerce_payment_complete` y cambios de estado) | `points-order:<pedido>`, bloqueo por usuaria, `event_key` único |

## Hallazgos

| # | Riesgo | Evidencia | Estado |
|---|---|---|---|
| F1 | Alto. Sobreventa de una variante. `with_product_lock` libera `GET_LOCK` al terminar, pero el pedido del chat confirma su transacción externa después. Otra transacción con una instantánea REPEATABLE READ anterior lee la matriz vieja y la sobrescribe. | Caso 5a: con 2 unidades, el chat aparta 2 y otra conversación 1. Antes: las dos asignan (3 de 2) y el saldo queda en 1 fantasma. | Corregido. `BSC_Stock` lee la matriz con `SELECT … FOR UPDATE` y escribe con `update_post_meta(…, $prev_value)` sobre la fila bloqueada. Ahora la segunda transacción ve 0 y se rechaza. |
| F2 | Alto, misma causa. Una reposición (cancelación, fallo, devolución) concurrente con un pedido del chat sin confirmar sobrescribe la venta. | Caso 5c: saldo 2 (esperado 1). Con solo la lectura bloqueante, la escritura comparada con la instantánea fallaba y el saldo quedaba en 0. | Corregido con el mismo cambio: saldo 1. |
| F3 | Producto simple en la misma carrera. | Caso 5b: el `UPDATE … WHERE meta_value >= n` lee la versión vigente; una sola asignación. | Descartado. Límite: con una instantánea vieja el reparto bodega/tienda puede rechazar por falta de existencias aunque quede saldo en la otra ubicación. El rechazo es seguro; no se cambió. |
| F4 | El mismo evento APPROVED llega dos veces a la vez. | Caso 1: dos procesos, 200 y 200; un pago, una asignación, una nota de verificación, un abono de puntos. | Descartado. |
| F5 | Dos intentos del mismo pedido (APPROVED y DECLINED) a la vez, o el rechazo llega tarde. | Caso 2: pedido `processing` con el intento aprobado, una asignación, un abono; el rechazo tardío no lo revierte. | Descartado. |
| F6 | Caída después de persistir el pago y antes del acuse. | Caso 3, dos cortes (`exit` tras `woocommerce_payment_complete` y tras guardar la marca): el reintento responde 200, deja la marca, conserva la fecha de pago, sin segunda asignación, abono ni nota. | Descartado. |
| F7 | Aprobación tardía cuando la unidad ya se liberó y se vendió a otra persona. | Caso 4: el pedido queda `on-hold` con `_bsc_stock_review_required`; inventario 0, la otra compra conserva su unidad. | Descartado. Comportamiento correcto: hay un cobro real sin unidad. Falta una decisión humana sobre reembolso o espera. |
| F8 | Cobertura base QA03 rota en MVP2. Talleres llama a `update_option` (96a41ca) y el entorno de dobles no lo define: el evento firmado del taller daba 503. | `bash tools/chat-test.sh QA03`: «Firma válida: 200» con `Call to undefined function update_option()`. | Corregido en la prueba: doble sin estado, como `get_option`. No es un defecto de producción. |

## Límites sin verificar

- `WhatsAppOrder::place` y el aviso único de `OnPaid` ya se prueban con tablas reales y cortes en `tests/rev01-whatsapp-order-integration.php` (21 de 21, con y sin HPOS). No cubre cupones, canje de puntos desde el chat, el diálogo de aprobación ni dos conversaciones simultáneas sobre `place`.
- Tras un corte justo después de `payment_complete`, el aviso espera a la siguiente reentrega o conciliación de Wompi: el barrido de `OnPaid` no recoge un pedido sin la marca de aprobación.
- La opción `cron` de WordPress no es segura frente a escrituras concurrentes (núcleo). No se midió su efecto sobre `bsc_expire_stock_reservation`.
