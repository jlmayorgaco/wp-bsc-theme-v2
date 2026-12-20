# POS05 · Unificar estado de entrega visible

Ejecutor: `sonnet-POS05`. Rama `MVP2`, sin Git que cambie estado, sin red, sin correo real (`wp_mail` es un contador en la prueba; `bsc-local-safety.php` intacto). No se marca como aprobada.

## El problema

El progreso de cuenta y el panel dicen **«Enviado»** para `completed` (`inc/order-status.php`), pero `emails/bsc-emails.php` mandaba «¡Tu pedido fue entregado!» con cualquier paso a `completed`. El correo prometía una entrega que nadie había comprobado. El chat ya tenía la única prueba real: `_bsc_chat_delivery_confirmed_at` (POS02).

## Qué se hizo

Una sola función del tema decide el estado de entrega: `bsc_get_order_delivery_state( WC_Order )` en `inc/order-status.php`. Devuelve `state` (`delivered` · `review` · `in_transit` · `none`), `delivered`, `evidence` y `review`. Lee solo por la API de pedidos (`get_meta`, `get_date_completed`, `get_shipping_methods`), compatible con HPOS.

| Situación | Resultado |
|---|---|
| Marca `_bsc_chat_delivery_confirmed_at` | `delivered`, evidencia `confirmed` |
| Caso abierto (`_bsc_chat_case_open`) | `review`, nunca entregado, ni con marca |
| Pedido sin transportadora (recogida, showroom, abono, taller sin línea de envío) y `completed` | `delivered`, evidencia `handover` (completar es la entrega en mano; el chat no pregunta ahí) |
| `completed` anterior a `bsc_chat_tracking_activated_at`, o con esa opción sin fijar (chat apagado) | `delivered`, evidencia `legacy`: **histórico y paridad** |
| `completed` físico posterior a la activación sin marca | `in_transit`, no entregado |
| `shipped`, `processing`, `preparing` sin marca | `in_transit` |
| `cancelled`, `refunded`, `failed`, `pending`… | no entregado (cancelado y reembolsado quedan para revisión) |

`bsc_order_may_send_delivered_email( $order )` envuelve ese resultado. Se usa en dos puntos de `emails/bsc-emails.php`:

- `bsc_handle_order_status_email`: un `completed` sin prueba no encola correo. La confirmación de pago (completed desde pending/on-hold/failed → «processing») y la regla de no avisar al archivar un cancelado no cambian.
- `bsc_deliver_order_email`: compuerta final, también con `force` y en el reenvío del panel. Si no hay prueba deja una nota interna única («Correo de entregado retenido…», marca `_bsc_delivered_email_held`) y devuelve `true`, para que la cola no reintente cinco veces.

La clave de la marca y la del caso se repiten como constantes del tema (`BSC_ORDER_DELIVERY_META`, `BSC_ORDER_CASE_META`); la prueba comprueba que coinciden con `Tracking::DELIVERY_META` y `Tracking::CASE_META`.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `inc/order-status.php` | +99 líneas, 0 borradas: dos constantes, `bsc_order_ships_by_carrier`, `bsc_delivery_state`, `bsc_get_order_delivery_state`, `bsc_order_may_send_delivered_email`. No se tocó ninguna función existente. |
| `emails/bsc-emails.php` | +28, 0 borradas: `bsc_note_delivered_email_held`, compuerta en `bsc_deliver_order_email`, rama `completed` en `bsc_handle_order_status_email`. |
| `emails/bsc-order-delivered.php` | Sin cambios. La plantilla solo se renderiza si la compuerta lo permite. |
| `plugins/bsc-chat/tests/integration/POS05.php` | Nuevo. |

## Paridad con el chat apagado

Con `bsc_chat_tracking_activated_at` sin fijar:

- El correo de entregado sale para `completed` y para ningún otro estado (la prueba compara los nueve estados).
- Ninguna función existente cambió (diff solo de líneas añadidas). El panel, el progreso y la barra siguen diciendo «Enviado» (comprobado en la prueba y en el sitio).
- El camino de pago no cambia.

Tras encender el chat, un `completed` físico sin prueba ya no manda «entregado». Es el cambio pedido por la ficha, no una regresión.

## Pruebas y comandos

`plugins/bsc-chat/tests/integration/POS05.php` corre con dobles del tema real (50 comprobaciones). Con `BSC_LOCAL_INTEGRATION=1` repite lo esencial con pedidos reales de WooCommerce en bsc.local (45 comprobaciones; compra de pedidos sin ítems, correo interceptado con `pre_wp_mail`, pedidos y opción restaurados al final).

```
bash tools/chat-test.sh POS05 POS01 POS02 CON04                              → Pasaron 4 de 4.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/POS05.php   → 50 comprobaciones, 0 fallos
BSC_LOCAL_INTEGRATION=1 bash tools/chat-test.sh --php …/POS05.php            → 45 comprobaciones, 0 fallos (WordPress real)
bash tools/chat-test.sh --php -l <los 3 PHP del tema y POS05.php>            → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist inc/order-status.php     HEAD 2 errores/21 avisos → ahora 2/21
phpcs --standard=phpcs.xml.dist emails/bsc-emails.php    HEAD 29 errores/3 avisos → ahora 29/3
```

Primera pasada de phpcs: sumaba 8 y 1 errores nuevos (docblocks y arrays asociativos en una línea); se corrigieron. Quedan solo los previos.

Escenarios: pedido físico enviado, entregado con evidencia, recogida (`pickup`, `local_pickup`), taller sin envío, showroom, histórico anterior a la activación, caso abierto con y sin prueba, cancelado/reembolsado/fallido con marca, correo retenido una sola vez (también forzado), cancelado, gancho de estado (sin prueba no encola, con prueba sí, pago desde on-hold sigue siendo «processing», archivado de cancelado no envía), camino permitido que pasa la compuerta, y que el tema no usa `*_post_meta` para esto. En modo real, el correo permitido sale hacia el interceptor con el asunto de entregado.

**Fallos inyectados** (copias mutadas del tema en el scratchpad, `BSC_POS05_THEME`); la suite detectó los cinco:

| Mutación | Resultado |
|---|---|
| 1. Sin la fecha de activación: todo `completed` cuenta como entregado | 7 FAIL |
| 2. Compuerta final de `bsc_deliver_order_email` quitada | 4 FAIL |
| 3. Caso abierto ignorado | 2 FAIL |
| 4. Recogida/taller sin regla de entrega en mano | 5 FAIL |
| 5. Compuerta del gancho de estado quitada | 2 FAIL |

Sin residuos: la ejecución real borra sus pedidos y restaura la opción de activación.

## Sitio real (https://bsc.local)

Sesión de la clienta de prueba de CON04, solo lectura. Capturas en `docs/chat-bsc/evidencia/POS05-capturas/`: `01-mi-cuenta-pedidos.png`, `02-pedido-69669.png`, `03-pedido-69668.png`. Las tres páginas devuelven 200, sin errores de JavaScript, y la barra sigue «Recibido · Enviado» como antes.

Estado calculado: #69667 `processing` → en tránsito; #69668 `shipped` → en tránsito; #69669 `shipped` con marca → `delivered` (`confirmed`). El correo de #69669 saldría si pasara a `completed`.

## Riesgos y lo que no se resolvió

1. **La cuenta no puede decir «Entregado» todavía.** `components/orders/order-progress-bar.php` (no es de esta ficha) solo tiene «Recibido» y «Enviado», y `setStatus` pliega `DONE` en `SHIPPED`. Después de una confirmación la cuenta dice «Enviado» y el correo «entregado»: ya no promete de más, pero panel/cuenta/correo no coinciden letra por letra. **Dependencia para el coordinador:** añadir el paso «Entregado» a la barra y que `bsc_map_order_to_bar` use `bsc_get_order_delivery_state()`; el panel (`admin/bsc-orders-page.php:334`, `class-bsc-orders-table.php:274`) puede pasar el estado a `bsc_get_order_status_display`. No se tocaron.
2. **Correo retenido no se reenvía solo.** Si la clienta confirma después de que el pedido pasó a `completed`, nadie dispara el correo de entregado. Ninguna acción del chat lo pide (no envía correo). Se reenvía desde el panel una vez exista la prueba; la nota interna lo indica.
3. **Histórico por fecha de activación.** Si `bsc_chat_tracking_activated_at` se borra, todos los `completed` vuelven a valer como entregados (es la paridad, pero reabre la contradicción).
4. **Pedido `completed` sin `date_completed` tras activar** cuenta como posterior a la activación (conservador: se retiene).
5. **Regla de «sin transportadora» duplicada** de `Tracking` (`ship`/`pickup`/`none`), porque el tema no puede importar el plugin. La prueba comprueba las claves de las marcas, no la regla; candidata a unificar.
6. El estado `review` con caso abierto retiene el correo pero no el aviso de promociones: eso sigue en `OnTracking::promotions_suspended()` (POS01).
7. No se probó un pedido de taller real con línea de cupo; el taller se modela como «sin línea de envío», igual que `Tracking`.

## Reversión

Quitar el bloque añadido en `inc/order-status.php` (desde `BSC_ORDER_DELIVERY_META` hasta `bsc_order_may_send_delivered_email`) y los tres bloques añadidos en `emails/bsc-emails.php` devuelve el comportamiento anterior; no hay migraciones ni opciones nuevas (solo la marca `_bsc_delivered_email_held` en pedidos retenidos).

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Antes de producción: la revisión especializada. La ficha cambia el correo de entregado del tema una vez que el chat queda activado (bsc_chat_tracking_activated_at). Pendiente: agregar el paso Entregado en components/orders/order-progress-bar.php (bsc_map_order_to_bar) y reenviar el correo retenido cuando la confirmación llega después de completed.
