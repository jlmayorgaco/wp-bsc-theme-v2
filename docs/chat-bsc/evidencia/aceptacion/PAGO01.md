# PAGO01 · Conciliar cobros y devoluciones una sola vez · evidencia

Base: `8965e92` (MVP2), árbol sin confirmar. Alias `sonnet-pago01`. PHP 8.2 y MySQL desechable de `tools/chat-test.sh`. Datos sintéticos. No se creó ningún pedido, no se escribió en la base de bsc.local, no hubo Wompi real ni correo. El secreto de eventos del test es una cadena de prueba.

## Estado inicial
`SALE05`, `BI04` y `BI09` pasan. `OnPaid` ya confirmaba una vez por pedido y `ReconcilePayments` ya asentaba con clave única, pero solo por ventana de fechas (barrido diario): el evento verificado de Wompi no asentaba el cobro y la devolución solo aparecía en el barrido del día siguiente. Nada unía asiento y aviso.

## Qué cambia
- `Application/Sales/ReconcileOrder.php` (nuevo): `paid(id)` tras el evento verificado y `refunded(id)` tras una devolución.
  - Sin cobro en WooCommerce (pendiente, tardío, declinado): no asienta ni avisa. Lo que escriba la clienta no entra: ningún punto de entrada recibe texto.
  - Cobro sin prueba externa o con importe aprobado distinto del total: revisión (`PaidLedger::review`, solo si el pedido tiene marcas del chat), sin asiento ni aviso. Un asiento guardado distinto para la misma prueba también va a revisión.
  - Asiento y aviso son independientes: si el libro falla se intenta igual el aviso y el error se relanza. El barrido diario rehace el libro; el barrido de `OnPaid` rehace el aviso.
  - La devolución solo toca el libro y nunca envía mensajes.
- `ReconcilePayments::reconcile_order()` (nuevo): misma construcción, retención y claves que `reconcile()`, sin ventana. `reconcile()` se refactorizó sobre `blank()` y `settle()` sin cambiar su comportamiento (BI04, BI09, BI10, BI05 pasan).
- `Module.php` (ediciones mínimas): `use ReconcileOrder`; `on_payment_verified` llama a `reconcile_order()->paid()` en lugar de `on_paid()->handle()`; hook `woocommerce_order_refunded` → `on_order_refunded` (prioridad 95, mismo interruptor `BSC_CHAT_POSTSALE`); fábrica `reconcile_order()`. El libro solo se escribe con `BSC_CHAT_ANALYTICS` encendido; apagado, el aviso funciona como antes.
- **Archivo ajeno tocado:** `Infrastructure/Analytics/WooOrderReader.php`, método público nuevo `order(int)` (una lectura por identificador con el mismo contrato).

## Resultados por criterio
| Criterio | Esperado | Observado |
|---|---|---|
| Aprobado dos veces + pendiente tardío | Un pedido pagado, una confirmación; «ya pagué» no sustituye el evento | Por el camino real del tema (`bsc_wompi_process_webhook`): pendiente, aprobado ×2, pendiente tardío → 1 `payment_complete`, 1 asiento (100000), 1 mensaje; «ya pagué» en el hilo no cambia nada; `paid()` sobre pedido pendiente devuelve `unpaid` |
| Firma inválida | Rechazo sin efectos | HTTP 400, 0 asientos, 0 avisos, 0 pagos |
| Importe incorrecto | Revisión sin despacho | API con otro importe: 400 del tema. Importe aprobado guardado ≠ total: `review/amount_mismatch` ×3 sin asiento ni aviso; sin prueba: `no_external_proof` |
| Reembolso parcial y total | Sin duplicar ingresos ni mensajes; cuenta no negativa | Parcial: ingresos 100000, devoluciones 30000, neto 70000 (repetido, un solo asiento). Total: neto 0. Salida de más retenida (`exceeds_payment`). Mensajes: sin cambio |
| Concurrencia | Una vez, con procesos reales | 4 procesos sobre MySQL con vistas distintas del pedido y en distinto orden, pedido bueno + pedido con importe distinto: 1 cobro + 2 devoluciones, neto 0, 3 señales de línea que suman 0, 1 confirmación; el pedido a revisión: 0 asientos, 0 confirmaciones, 1 marca de revisión |
| Repetir desde limpio e interrupción | Resultado trazable sin duplicados | Escenarios dos veces, en orden directo e inverso, con igual resultado. Libro caído: aviso una vez y error; reintento: asiento completo y aviso `duplicate`. El barrido diario no cambia lo asentado. Sin secretos ni correos en las salidas |

## Comandos
- `bash tools/chat-test.sh PAGO01 SALE05 BI04 BI09 CON04 OPS04` → 6 de 6.
- `bash tools/chat-test.sh F03 F02 QA03 BI10 BI05 QA07` → pasan.
- `node tools/check-chat-contracts.cjs --strict` sin divergencias; `node docs/chat-bsc/plan/tablero.cjs check` correcto; `git diff --check` limpio; `php -l` limpio.
- Mutación: anular la comprobación de importe/prueba hace fallar `PAGO01`.

## Límites sin verificar
- `Module::on_payment_verified`/`on_order_refunded` no se ejecutaron bajo WordPress real; el test cablea los mismos servicios y comprueba el texto del cableado. `WooPaid` (MySQL) no participa en PAGO01 (lo cubren SALE05 y QA03); aquí el libro del pedido es un doble en memoria y la confirmación de los procesos es una reclamación única en MySQL.
- `woocommerce_order_refunded` se asume emitido tras guardar la devolución; el barrido diario cubre cualquier hueco.
- Un pedido muy antiguo reconciliado por evento escribe sus líneas con vencimiento ya pasado y la purga las retira; los movimientos de dinero no se purgan.
- Una devolución por encima de lo cobrado solo se retiene en el informe; WooCommerce no la permite, pero no hay alerta propia.

## Reversión
Revertir `Module.php` (llamada, hook y fábrica) devuelve el aviso a `OnPaid::handle` directo y quita el asiento por evento. Las claves de deduplicación (`evidence_key`, `event_key`, huella de `OnPaid`) y los asientos ya escritos se conservan; el barrido diario sigue idéntico.

## Cambios de la segunda revisión
1. **Visibilidad.** Puerto `PaymentReviews` y `WooPaymentReviews` (marca `_bsc_chat_payment_review` + nota privada con el motivo, sin datos personales, una por motivo). `ReconcileOrder` la usa en `paid()`, `refunded()` y `observe()` (barrido diario y recuperación), también para pedidos sin marcas del chat (`amount_mismatch`, `no_external_proof`, conflictos, devolución retenida). Se retira al conciliar limpio. `ControlSummary` añade `payments_review` (cifra) y la alerta `payments_review`, solo con `bsc_chat_configure` o `bsc_chat_assign`; sin permiso o con lectura caída no hay cifra. Contrato `ADM01.yaml` actualizado. Falta, fuera de alcance: texto de la alerta en `Home.jsx` y recompilar.
2. **Recuperación.** `wp bsc-chat recover_payments --from=AAAA-MM-DD --to=AAAA-MM-DD [--yes]` (`Module::recover_payments`, `RecoverPayments`): sin `--yes` solo calcula; con `--yes` audita (`payments_recover`) antes de escribir; máximo 90 días; usa las claves del barrido (no duplica); no recibe el aviso de pago (`notified` = 0).
3. **Importes.** `WooOrderReader::minor()` (ahora pública) usa cadena decimal, medio hacia arriba, miles con coma en grupos de tres; lo ambiguo (`1.234,50`, `1e3`) lanza `InvalidArgumentException`. Pruebas: `19990.005`→1999001, `0.1+0.2`→30, miles, negativos.
Pruebas: `PAGO01 SALE05 BI04 BI09 BI10 BI05 CON04 OPS04 QA03 QA07 F03 VENTA08 UX08 IA32` → 14 de 14; contratos sin divergencias.
Límites: la nota puede duplicarse si dos procesos marcan el mismo motivo a la vez; la marca solo se retira por la vía por pedido, no por el barrido.
