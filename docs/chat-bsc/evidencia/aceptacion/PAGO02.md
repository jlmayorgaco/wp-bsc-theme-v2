# PAGO02 · Contraentrega, cancelación y pago tardío

Base: MVP2 `61d51c0` más cambios locales de otras fichas. Datos sintéticos, MySQL desechable de `tools/chat-test.sh`, sin red, sin mensajes, sin pedidos reales. No existe ningún puerto de reembolso en la prueba: se comprueba que nada lo pide.

## Resultado inicial
`NEG04` ya cubría preguntar, confirmar, vencer y revisión. No existían reserva de existencias asociada a la confirmación, oferta condicionada a la configuración, anticipo, pago tardío ni reposición idempotente en `CancelCart`. «Reserva» se interpreta como la reserva de existencias que acompaña a la confirmación (tabla del libro), no como el apartado de showroom.

## Cambios
- `Domain/Sales/CodConfirmation.php`: `offered`, `deposit_cents`, `hold_until`, `hold_allows`, `late_payment`, motivo cerrado `late_payment`.
- `Application/Sales/ConfirmCod.php`: funciones opcionales del libro `hold`, `hold_state`, `stock`; la reserva se toma al preguntar (misma transacción), se conserva al confirmar y se libera una vez al vencer sin respuesta. Nuevos `offered()`, `deposit_for()` (cierre opcional al final del constructor) y `late_payment()`. Sin las funciones opcionales el comportamiento es el anterior.
- `Application/Sales/CancelCart.php`: cierre opcional de reposición por id de presupuesto; `release()` público y reintentable.
- `tests/integration/PAGO02.php`.

## Criterios
| Criterio | Esperado | Observado |
|---|---|---|
| Confirmación duplicada (botón, texto, asesora, registro) | una reserva, una marca, un acuse | cumple; reserva `kept`, 1 fila |
| 4 procesos confirman a la vez | una confirmación | 1 `confirmed` y 3 `duplicate`, una marca, una nota |
| 4 procesos preguntan a la vez | una pregunta, una reserva | cumple |
| Confirmar frente a vencer (3 pedidos, 4 procesos) | fila y reserva coherentes, un efecto | `confirmed/kept` o `review/released`, un aviso solo si revisión |
| Cancelar dos veces | repone una vez | la segunda da `conflict`; 1 reposición; 4 procesos reponen a la vez: 1 |
| Reposición cae tras cancelar | la cancelación se mantiene, reintento repone una vez | cumple |
| Sin configuración (apagado, plazo nulo o inválido) | no se ofrece, no se escribe | `offered()` false; 0 filas en todas las tablas |
| Pago tardío, reserva liberada y existencia agotada o ilegible | detener despacho, abrir caso, sin reembolso | revisión `late_payment`, un aviso, una nota, aviso interno en el hilo; 4 procesos: 1 `stopped` |
| Pago tardío con existencia, reserva vigente o conservada, sin reserva | no hace nada | `proceed`, sin escrituras |
| Libro cae / aviso cae | nada a medias / caso queda | cumple; repetir da `duplicate` |
| Estado limpio y orden inverso | mismo resultado | cumple |

## Comandos
- `bash tools/chat-test.sh PAGO02` ×6: pasa. `bash tools/chat-test.sh NEG04 PAGO01 VENTA08 SALE01`: 4 de 4.
- `node tools/check-chat-contracts.cjs --strict`: sin divergencias. `node docs/chat-bsc/plan/tablero.cjs check`: correcto. `php -l` de los cuatro PHP y `git diff --check` sobre los archivos propios: limpios.

## Cableado (ampliación)
- Migración `migrations/024_cod.php`: `cod_confirmations` y `cod_holds`. Adaptador `Infrastructure/Store/CodConfirmations.php` (libro de `ConfirmCod` sobre `Tracking`, `WooPaymentReviews` de PAGO01 para el aviso y la marca).
- Textos `team_late_payment` y `note_late_payment` en `messages/es_CO/cod-confirm.md`, requeridos en `ConfirmCod::SECTIONS`; `generated/copy.php` regenerado con `node tools/build-bsc-chat-copy.cjs`. `NEG04.php` (línea 866) amplía su lista de secciones.
- `Module.php`, hunks propios: dos `use`; `new CancelCart(...)` con el cierre `release_cart`; paso `cod_unavailable` en `periodic()`; cuatro `add_action/add_filter` en `connect_postsale()`; `on_payment_verified()` llama a `late_payment` aparte de `ReconcileOrder` (su propio try; la marca `late_payment` no repite las de PAGO01); métodos `on_cod_order`, `filter_cod_gateway`, `cod_on`, `cod_int_option`, `cod_store`, `confirm_cod`, `cod_reply`; `postsale_turn` prueba `cod_reply` antes de `delivery_reply`.
- Configuración, todo apagado por defecto: posventa encendida más `bsc_chat_cod_confirm_on=1`; plazo `bsc_chat_cod_confirm_hours` y anticipo `bsc_chat_cod_deposit_percent` sin valor por omisión. `woocommerce_available_payment_gateways` oculta `cod` solo con `bsc_chat_cod_gate=1` y sin confirmación configurada; sin la compuerta la tienda no cambia. Solo escribe por el chat web (como POS02).

## Pruebas ampliadas
`PAGO02` corre además sobre MySQL real: migraciones reales, `ChatStore`, `ReplyQueue`, `Db\CartStore`, `Tracking`, `CodConfirmations` y `ConfirmCod` (pedidos de WooCommerce dobles): preguntar → reserva → confirmar → guía guardada; vencer → liberar una vez → pago tardío; cancelar con el almacén real de presupuestos (la segunda cancelación da `conflict`, repone una vez); y cuatro procesos reales que preguntan, confirman, confirman frente a vencer y detienen el pago tardío: un solo efecto cada vez. Pasa 6 de 6 veces. Regresiones: NEG04 PAGO01 VENTA08 SALE01 CON01 DB01–DB05 QA07 F03 F09 OPS12 OPS05, 15 de 15.

## Límites sin verificar
- WordPress y WooCommerce reales: los pedidos son dobles y los hooks, el filtro de pasarelas y `cod_reply` solo se revisaron con `php -l` y la lectura del código.
- Una respuesta tardía en un hilo ya en revisión no se intercepta (`asked_order` solo ve `asked`): sigue el turno normal.
- La reserva es un registro del chat: no mueve existencias de WooCommerce. Con `CancelCart` solo repone reservas `held` atadas al presupuesto.
- Falta incluir las dos tablas en exportación y borrado (OPS02) y el distintivo en Pedidos BSC.
- Sin Docker no se corre la parte de MySQL.

## Reversión
Dejar `bsc_chat_cod_confirm_on` y `bsc_chat_cod_gate` en 0 (valor por omisión): no se cuelga nada ni se filtra la pasarela. Para volver al código anterior, quitar los hunks de `Module.php` y las funciones opcionales del libro; las tablas y sus filas se conservan.
