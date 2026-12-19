# SALE04 · Vincular checkout y pedido con reservas existentes

Estado: entregado para revisión especializada (dinero, concurrencia, identidad). No está marcado como aprobado. Ejecutor: sonnet-SALE04. Rama `MVP2`, sin comandos Git que cambien estado.

## Resumen

Cuando la clienta aplicó un enlace del chat (SALE03) y paga por el checkout clásico, el pedido queda ligado a su carrito y versión sin tocar el checkout ordinario ni el inventario.

- **Intención.** Se deduce de los enlaces que la sesión de tienda marcó como aplicados (marcador `bsc_chat_applied_links` de `WooCheckout`) y se contrasta en `bsc_chat_links` y `bsc_chat_carts`. Sin enlace en la sesión no se hace ninguna consulta.
- **Intento propio.** Cada petición de checkout genera su identificador. El carrito pasa de `quoted` a `ordering` guardando en `carts.session_key` la huella `sha256(sesión | intento)`. Solo ese intento puede confirmar o liberar. Dos peticiones de la misma sesión tienen huellas distintas, así que una excepción de una no libera la otra.
- **Marcas privadas.** `_bsc_chat_cart_id`, `_bsc_chat_cart_version`, `_bsc_chat_thread_id` y `_bsc_chat_attempt`, con `update_meta_data` del pedido (CRUD, compatible con HPOS). Nunca `post_meta`. Las búsquedas por marcas usan `wc_get_orders` con `meta_query`.
- **Vínculo.** `bsc_chat_orders` (únicos `one_order` y `one_checkout`) en una transacción corta que bloquea la fila del carrito. El carrito pasa a `ordered` y libera `active_thread_id` para que el hilo pueda cotizar de nuevo. Los recordatorios pendientes del carrito se cancelan con motivo `order_created`.
- **Inventario.** Ningún método lo toca. `BSC_Order_Stock` reserva en `woocommerce_checkout_order_created` prioridad 20 y el vínculo se confirma en la 30: si el inventario lanza, el vínculo no se escribe. En la excepción el tema libera su stock (prioridad 10) y el módulo solo su intento (30).

## Decisiones

| Tema | Decisión |
|---|---|
| Versión distinta, carrito cancelado o vencido | Conflicto. La validación bloquea con `bsc_chat_conflict` y marcar rechaza sin dejar marcas. No hay marcas parciales. |
| Sesión ajena | Sin el marcador en la sesión no hay intención: compra ordinaria sin marcas. Si el almacén entregara la intención de otra huella, `BindOrder` responde `foreign` antes de escribir. |
| Otra compra ya vinculada a la cotización | Bloquea (`bound`), salvo el mismo pedido pendiente de pago que WooCommerce reutiliza (`order_awaiting_payment`): ese es el reintento idempotente. |
| Intento en curso | Bloquea (`busy`). Un intento sin pedido vence a los 120 s (`ATTEMPT_SECONDS`) y otro lo toma. El intento viejo ya no puede enlazar (`bind` compara la huella). |
| Líneas alteradas | **(Corregido en la ronda 2.)** Sin las líneas cotizadas (producto, variante y cantidad) en el carrito de la tienda no hay intención: la compra es ordinaria y nunca se bloquea. Líneas extra (carrito combinado) no estorban. Los precios no se comparan: Woo los calcula. |
| Blocks / Store API | **No se aplica.** `BindOrder` recibe un cierre `classic` (`WooOrders::is_classic_request()`: falso en `REST_REQUEST` y `WC()->is_rest_api_request()`). Con `classic=false` los cinco puntos devuelven sin leer ni escribir, aunque Blocks dispare algunos de los hooks clásicos. El pedido de Blocks se crea ordinario y sin marcas. Los hooks tardíos solo actúan si el pedido lleva marcas, y esas solo las pone el camino clásico. No hay Store API probada, así que queda documentado como no soportado. |
| Fallos propios | Lectura que falla al deducir la intención o validar: checkout ordinario (`none`). Escritura del intento que falla tras conocer la intención: el checkout falla (estado desconocido). Suspender recordatorios y liberar nunca lanzan. |
| Módulo | `enabled` es un cierre que `Module` conectará a un interruptor nuevo, apagado por defecto (propuesta: `BSC_CHAT_CHECKOUT_LINK`, mismo `flag()` de `Module::configuration`). Con él apagado no se registra nada y `BindOrder` no hace consultas. |

## Archivos

Nuevos, todos propios de la ficha. No se modificó ningún archivo existente.

- `plugins/bsc-chat/src/Domain/Sales/OrderLink.php` (carrito, versión, hilo, enlace, huella de sesión, líneas cotizadas e intento; `owner()`, `same_checkout()`, `is_covered_by()`; valida referencias).
- `plugins/bsc-chat/src/Ports/OrderStore.php` (lecturas `intent`, `status`, `bound_order`, `marked_order`, `marks`; escrituras atómicas `reserve`, `bind`, `pending`, `release`; CRUD `stamp`, `unstamp`).
- `plugins/bsc-chat/src/Application/Sales/BindOrder.php` (`validate`, `stamp`, `link`, `pending`, `release`).
- `plugins/bsc-chat/src/Infrastructure/Store/WooOrders.php` (implementa `OrderStore` sobre `wpdb`, `UnitOfWork` y el CRUD de pedidos; `register(BindOrder)` con los cinco hooks; `is_classic_request()`; textos de error).
- `plugins/bsc-chat/tests/integration/SALE04.php`.

Diff por archivo: son archivos nuevos (`git diff` no los muestra; entregar con `git add -N` o como archivos nuevos). Tamaños: OrderLink 115 líneas, OrderStore 113, BindOrder 254, WooOrders 575, prueba 1046.

Fuera de la ficha, ninguna dependencia nueva de código: reutiliza `StoreCart` (SALE03, solo `session_key` y `lines`), `UnitOfWork`, `OperationRejected` y las tablas `carts`, `lines`, `links`, `orders`, `jobs` de la migración 001 (sin migración nueva).

## Plan de conexión de hooks (para `Module`, no tocado aquí)

Con el interruptor encendido, `Module` crea y registra una sola vez (después de `BSC_Order_Stock::init`):

```php
$orders = new WooOrders( $wpdb, $unit_of_work );   // applied, awaiting y forget por defecto: sesión de WooCommerce
$bind   = new BindOrder(
	$orders,
	new WooCheckout(),                                // StoreCart de SALE03
	static fn(): bool => $config['checkout_link'],    // interruptor, apagado por defecto
	WooOrders::is_classic_request( ... ),             // falso en Blocks y Store API
	wp_generate_uuid4( ... )
);
$orders->register( $bind );
```

`register` añade (prioridades de ARQUITECTURA §5):

| Hook | Prioridad / args | Llama |
|---|---|---|
| `woocommerce_after_checkout_validation` | 20 / 2 | `BindOrder::validate( order_awaiting_payment )`. Si bloquea, `$errors->add( 'bsc_chat_<motivo>', texto )`. Solo lecturas. |
| `woocommerce_checkout_create_order` | 20 / 1 | `BindOrder::stamp( pedido, id, order_awaiting_payment )`. Reserva el intento y marca en memoria. Un rechazo lanza `Exception` con texto y WooCommerce corta antes de guardar. |
| `woocommerce_checkout_order_created` | 30 / 1 | `BindOrder::link`. Corre después de `BSC_Order_Stock::checkout` (20). Si el intento ya no es el vigente lanza y el tema libera su stock en la excepción. |
| `woocommerce_checkout_order_processed` | 30 / 3 | `BindOrder::pending`. Cancela recordatorios del carrito. El cobro sigue pendiente y Wompi no se toca. |
| `woocommerce_checkout_order_exception` | 30 / 1 | `BindOrder::release`. Libera solo el intento del pedido. No toca stock. |
| `woocommerce_order_status_changed` | 30 / 4 | Ronda 2. Con destino `cancelled` o `failed`, `BindOrder::closed` deshace el vínculo y reabre o vence el carrito. |

Textos de error: están en `WooOrders::MESSAGES` y salen por `esc_html`. No pasan por `generated/copy.php` (fuera de alcance). Quien integre el copy debe moverlos.

Dependencia con SALE03: la intención se lee del marcador de `WooCheckout` (`bsc_chat_applied_links`) y de `bsc_chat_links.state IN ('claimed','applied')`. El `RedeemLinks` SQL de SALE03 sigue sin implementar, así que en un sitio real hoy no hay enlaces `applied` y el checkout se comportaría como ordinario. Cuando exista, no requiere cambios aquí.

## Comandos y resultados

```
$ bash tools/chat-test.sh SALE04 SALE01 SALE02 SALE03 F03        (dos veces)
Pasaron 5 de 5.
$ bash tools/chat-test.sh SALE04                                  (tres veces más)
Pasaron 1 de 1.
$ bash tools/chat-test.sh                                         (suite completa)
Pasaron 96 de 96.
$ bash tools/chat-test.sh --php -l <los cinco PHP>
No syntax errors detected   (todos)
$ php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <los cuatro PHP de src>
sin errores ni avisos (quedan dos phpcs:ignore con motivo: meta_query de recuperación y excepciones con constantes internas)
$ phpstan.phar analyse -c phpstan.neon <los cuatro PHP de src>
[OK] No errors
$ bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php
sin salida, código 0
$ grep -c $'\r' <los cinco>   -> 0 en todos (finales LF)
```

Primero la prueba en rojo: sin las clases la suite cayó con `Interface "BSC\Chat\Ports\OrderStore" not found`.

Tras las pruebas no quedan tablas del prefijo en la base desechable (consulta a `information_schema`: 0). La suite corre directa e invertida en el mismo proceso, y cada escenario crea sus filas con identificador propio.

### Mutaciones (copia en el directorio temporal; el árbol real no se tocó)

| Mutación | Falla en |
|---|---|
| liberar sin comprobar el dueño del intento | «Un pedido ajeno no libera el intento de otra sesión» |
| reservar aunque haya otro intento vigente | «segundo intento: no fue rechazado» |
| aceptar un pedido distinto del vinculado | «pedido distinto: no fue rechazado» |
| confirmar sin comprobar el dueño | `order_write_failed` en el escenario de intento vencido |
| quitar la barrera de Blocks | «Blocks: la validación no actúa» |
| ignorar la versión del carrito | «Validar informa conflicto» |

## Criterios de aceptación

1. **Orden enlazada por versión, antes del cobro; reintentar no descuenta de nuevo.** `s4_normal` (marcas por CRUD, una fila, carrito `ordered`, recordatorios cancelados, una unidad menos) y `s4_retry` (mismo pedido pendiente de pago: sin fila nueva, mismas marcas, `moves=1`, `link` y `pending` repetidos son inocuos, un pedido nuevo para la misma versión se bloquea). Datos de envío y documento los valida el checkout de WooCommerce y no se duplican aquí.
2. **Excepción libera solo lo propio; carrera por la última unidad; ruta no probada.** `s4_exception` (la intención de otro carrito queda `ordering`; un pedido con marcas de otro intento no la libera; el reintento posterior compra). `s4_last_unit`: 6 rondas con dos procesos y dos conexiones reales, sincronizados con una señal: siempre una compra válida y un rechazo, stock en 0 (nunca negativo), un vínculo, el perdedor de vuelta en `quoted` con sus recordatorios. `s4_double_submit`: 6 rondas, la misma sesión desde dos conexiones: una compra, un vínculo, una unidad. `s4_blocks`: cero escrituras, ni siquiera con marcas clásicas presentes.
3. **Normal y adverso con datos sintéticos, suite repetible.** Dominio, versión (distinta, cancelada, vencida), sesión ajena, intento en curso y recuperación, cotización alterada, pedido ya enlazado, ordinario, apagado, consultas sin efectos y marcas por CRUD. Directa e invertida, sin residuos.

Consultas sin efectos: `s4_queries` repite `intent`, `status`, `bound_order`, `marked_order` y `validate` tres veces, y comprueba cero escrituras en el registro de sentencias, inventario y carrito iguales. El checkout ordinario (`s4_ordinary`) ejecuta cero sentencias sobre tablas del chat y deja el pedido sin marcas; el módulo apagado (`s4_off`) igual.

## Lo no probado

- No hay WordPress ni WooCommerce reales. `WC_Order`, `WP_Error`, `add_action`, `wc_get_orders` y el recorrido de `WC_Checkout::process_checkout` son dobles. Falta verificar en un sitio real: que `woocommerce_checkout_create_order` llega con el pedido sin guardar y `order_awaiting_payment` reutiliza el pedido con sus marcas; que una `Exception` en esos hooks produce `woocommerce_checkout_order_exception` con el pedido; y que `meta_query` de `wc_get_orders` con HPOS encuentra las marcas.
- `BSC_Order_Stock` es un doble que imita la prioridad, el orden de la excepción y la idempotencia por pedido. La idempotencia real (`_bsc_stock_allocated_at` por línea) se leyó en el código, no se ejecutó.
- Wompi y el cobro real: no se tocaron ni simularon. Falta comprobar que un pago rechazado reutiliza el pedido y que `bsc_wompi_payment_verified` encuentra el vínculo (SALE05).
- Checkout de Blocks y Store API: no se probó y queda sin soporte por diseño. En un sitio real conviene confirmar qué hooks clásicos dispara Blocks, aunque la barrera `classic` no depende de ello.
- `WooCheckout` (SALE03) y el SQL de `RedeemLinks` no existen o no se ejecutaron, así que el camino completo desde el enlace hasta el pago no se ha corrido de punta a punta.
- Textos de error y el interruptor de configuración quedan pendientes de `Module` y del copy.

## Riesgos

- Dinero: no hay cálculo de precios ni descuentos aquí. Si la cotización venció o cambió, el checkout se bloquea hasta que la clienta abra el enlace vigente. Es deliberado, pero puede percibirse como fricción si la cotización de 30 minutos vence con el carrito aún abierto.
- Concurrencia: la fila del carrito se bloquea con `FOR UPDATE` en `reserve` y `bind`, y todas las escrituras llevan `CONNECTION_ID()`. El vínculo tiene dos únicos de respaldo (`one_order`, `one_checkout`). Un pedido guardado cuyo proceso cae antes de `link` queda con marcas y sin fila: el intento vence a los 120 s y puede nacer otro pedido con las mismas marcas. Debe conciliarse en SALE05/BI05 (marcas sin fila).
- Interacción con `CartStore`: mientras el carrito está `ordering` u `ordered`, `CartStore::active_row` lanza `conflict` para recotizar, lo cual es lo deseado. `CartStore::invalidate` solo invalida enlaces `active`, `shared`, `ready` y `used`: un enlace `claimed` o `applied` sobrevive a una recotización. Por eso la versión se comprueba contra `carts.version` y no solo contra el estado del enlace. Conviene que el ticket que complete `RedeemLinks` revise ese `IN (...)`.
- Privacidad: ninguna dirección, documento ni dato de la persona se lee o se guarda. Las marcas contienen solo identificadores internos.
- El identificador de sesión usa la misma huella que `RedeemCart` (`sha256('bsc-chat-session|' . clave)`), duplicada en `BindOrder::session()`. Si cambia allí, debe cambiar aquí.

## Reversión

Eliminar los cinco archivos nuevos. No hay migraciones, opciones, rutas ni hooks registrados por este ticket, así que el checkout del sitio no cambia. Si `Module` ya registró los hooks, apagar el interruptor deja el comportamiento ordinario sin borrar nada. Los pedidos ya marcados conservan sus metadatos y las filas de `bsc_chat_orders`: no se eliminan al desactivar. Un carrito que quedara `ordering` por una caída vuelve a ser utilizable al vencer el intento.


## Ronda 2 (CORREGIR de la revisión especializada)

La sonda del revisor (`probe.php`, casos P1 a P7) se llevó a `SALE04.php`. Primero quedó en rojo (`Al vincular, el enlace pasa a usado y la sesión lo olvida`) y después en verde. Las pruebas viejas que asumían el comportamiento anterior se reescribieron: `s4_retry`, `s4_changed`, `s4_bound_other` y `s4_marked`.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | El checkout ordinario podía quedar bloqueado (P1, P2) | Al vincular, `bind` pasa los enlaces del carrito y versión a `used` y `pending` los borra de la sesión (`forget`). La intención solo existe si el carrito de la tienda contiene las líneas cotizadas: `validate` y `stamp` devuelven ordinaria (`none`) si no. | `s4_ordinary_after` (P1 con y sin marcador viejo, P2 con cotización vencida), `s4_retry`, `s4_changed` |
| 2 | Doble descuento al reutilizar el pedido | Fallo del tema, ver abajo. El doble del tema ya no es idempotente por pedido sino por línea, y el reintento lo muestra con una aserción explícita. | `s4_retry` |
| 3a | P3 `validate` y `stamp` discrepaban | Misma regla en ambos con una única función de resolución. Si WooCommerce no reutiliza el pendiente (cambió el hash del carrito), el pedido nuevo toma el vínculo con `reserve( link, replaces )` en la misma transacción y el anterior queda libre. La intención se rescata por el pedido pendiente de la sesión (`pending_intent`, marcas del pedido y vínculo apuntándole). | `s4_replace` |
| 3b | P6 pedido cancelado o fallido dejaba el carrito `ordered` | Hook `woocommerce_order_status_changed` (30/4) → `BindOrder::closed` → `OrderStore::undo`: borra el vínculo solo si ese pedido es el vinculado. Carrito a `quoted` con su hilo si la oferta sigue vigente y el hilo está libre. Si no, a `expired` con versión +1, como `CartStore`. | `s4_closed` (cancelado, fallido, caducado, no cierra) |
| 4 | Recuperación y excepciones | `BindOrder::recover_stale()` y `OrderStore::recover_stale()`: carritos `ordering` con más de 120 s sin pedido vuelven a `quoted` de uno en uno (lotes de 50), solo ese intento. Apagado no recupera. Los hooks capturan `Throwable` y lanzan `Exception`, que es lo que WooCommerce necesita para disparar `woocommerce_checkout_order_exception`. El emulador captura solo `Exception`. | `s4_recover`, `s4_generic`, `s4_link_throw` (P7) |
| 5 | `marked_order()` devolvía el primero | Solo acepta el pedido del intento indicado, el del dueño vigente del carrito (huella de sesión e intento) o el ya vinculado en `bsc_chat_orders`. | `s4_marked` |
| 6 | `links.session_key` | Ver «Decisión sobre la sesión». | `s4_foreign` |
| 7 | Prueba | `esc_html` y `wc_get_order` definidos. El emulador reutiliza el pedido pendiente solo con el mismo hash de carrito y estado pendiente o fallido. | `s4_checkout` |
| 8 | Mensajes y lecturas | Un `Throwable` que no sea rechazo sale con el texto genérico (`No pudimos confirmar tu pedido…`), sin códigos internos. Una lectura fallida en `stamp` deja la compra ordinaria. Una escritura fallida del intento sigue cortando el checkout, porque el estado queda desconocido. | `s4_generic` |
| 9 | Blocks | Ver «Recordatorio residual en Blocks». | documentado |

### Decisión sobre la sesión (punto 6)

No se compara `links.session_key` con la huella de la sesión que llama, y la evidencia anterior no debía insinuarlo. Esa columna la escribe SALE02 (`CheckoutStore::enqueue`) con el vínculo de contexto del hilo, no con la sesión de la tienda, así que compararla fallaría siempre. La prueba de pertenencia sigue siendo el marcador `bsc_chat_applied_links`, que solo existe en la sesión que canjeó el enlace, o `order_awaiting_payment` para el pedido pendiente. `BindOrder` conserva la comparación de la huella de la intención con la de quien llama (`foreign`), alcanzable con un almacén que falle. La comparación real exige la columna `redeem_session` que SALE03 H8 propuso y no existe. Queda como requisito del ticket que implemente `RedeemLinks` en SQL: guardar la huella del canje y que `WooOrders::intent()` la compare. La sonda P5 refleja esto: `intent()` con otra huella devuelve el enlace porque hoy el marcador de sesión es la única prueba.

### Fallo del tema: reserva doble al reutilizar el pedido pendiente

No es del módulo ni está entre sus archivos. Ocurre también sin chat.

Reproducción (la hace `s4_retry` con un doble fiel al tema):
1. La clienta termina el checkout; WooCommerce guarda el pedido pendiente y `BSC_Order_Stock::checkout` reserva en `woocommerce_checkout_order_created` (20): `_bsc_stock_allocated_at` queda en cada línea.
2. El pago no se completa y vuelve al checkout. WooCommerce reutiliza `order_awaiting_payment`: `remove_order_items()` borra las líneas y crea líneas nuevas. Las líneas nuevas no llevan `_bsc_stock_allocated_at`.
3. `allocate()` reserva otra vez las líneas nuevas. La reserva de las borradas nadie la devuelve, porque `BSC_Order_Stock::init()` no escucha `woocommerce_remove_order_items`. El stock baja dos unidades por una compra (en la prueba, 5 a 3 con dos reservas).

Arreglo propuesto, en `includes/class-bsc-order-stock.php`: un manejador de `woocommerce_remove_order_items` que, antes de borrar, recorra las líneas del pedido con `_bsc_stock_allocated_at` y sin `_bsc_stock_released`, y devuelva su reserva con el mismo `release`/`restore_item` que usa `woocommerce_checkout_order_exception`. Cuando exista, la aserción de `s4_retry` marcada como «FALLO CONOCIDO DEL TEMA» debe pasar a exigir `stock - 1` y una sola reserva.

### Recordatorio residual en Blocks (punto 9)

Una compra por la Store API no vincula nada y deja el carrito del chat en `quoted`, con sus recordatorios pendientes: la clienta que ya compró puede recibir un aviso de carrito abandonado. Propuesta para SALE05: conciliar por pedido pagado, buscando por correo o por las líneas del carrito cotizado en pedidos posteriores a la cotización y suspendiendo los recordatorios, sin vincular el pedido al carrito.

### Verificación de la ronda

```
$ bash tools/chat-test.sh SALE04 SALE01 SALE02 SALE03 F03   -> Pasaron 5 de 5.
$ bash tools/chat-test.sh                                    -> Pasaron 96 de 96.
$ phpcs --standard=phpcs.xml.dist <cuatro PHP de src>        -> sin errores ni avisos
$ phpstan.phar analyse -c phpstan.neon <cuatro PHP de src>   -> [OK] No errors
$ --php -l <cinco PHP>; grep -c $'\r'                        -> sin errores de sintaxis, 0 CR
$ tests/architecture/edges.php                               -> código 0
```

Mutaciones de la ronda (copia en el directorio temporal): quitar la comprobación de cobertura falla en «Sin la línea cotizada no hay intención»; quitar el hook de cierre, en «cancelled: vínculo deshecho»; quitar el reemplazo, en «WooCommerce crea un pedido nuevo y se vincula»; devolver el primer pedido marcado, en «Se encuentra el pedido de ese intento». Quitar la condición de vencido dentro de `reopen` no falla porque la consulta de `recover_stale` ya filtra por vencido (defensa doble).

Cambios de contrato en el puerto `OrderStore` (único consumidor `WooOrders`): `pending_intent`, `undo`, `recover_stale` y `reserve( link, replaces )`. `Module` debe colgar `BindOrder::recover_stale()` de `periodic()` solo con el interruptor encendido.

## Ronda 3 (CORREGIR de la revisión especializada)

Las sondas `probe2/probe.php` y `probe_dbl.php` se llevaron a `SALE04.php`. La prueba quedó en rojo y después en verde. `SALE04` se ejecutó 20 veces seguidas sin un fallo.

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Doble envío: con el marcador aún en la sesión y el enlace ya `used`, la segunda petición salía ordinaria (dos pedidos, dos unidades) | `WooOrders::intent()` también devuelve un enlace `used` cuando su carrito está `ordered`. El estado resulta `BOUND` y la petición se bloquea. La excepción es que `order_awaiting_payment` sea ese mismo pedido y aún admita pago: entonces se reutiliza. Las compras sin las líneas cotizadas siguen siendo ordinarias. | `s4_double_sequential` (P-dbl), `s4_double_submit` (6 rondas con dos conexiones), 20 ejecuciones |
| 2 | Tarjeta rechazada | `woocommerce_order_status_changed` solo deshace con `cancelled`. `failed` conserva el vínculo y el reintento con el mismo carrito reutiliza el pedido (P6a). | `s4_failed_retry`, `s4_closed` |
| 3 | `replaces` sobre un pedido pagado | Nuevo `OrderStore::payable()`: pedido en `pending` o `failed` y con `needs_payment()`. `validate` y `stamp` solo reutilizan o reemplazan si es verdadero. En `processing`, `on-hold`, `completed` o pagado, `BOUND` (P3a). | `s4_replace_paid` |
| 4 | El pedido viejo quedaba vivo | Se eligió **cancelar**. Al reemplazar, `stamp` anota `_bsc_chat_replaces`, y tras vincular `link` llama `retire_replaced`, que hace `update_status( 'cancelled', 'Reemplazado por #B desde el chat' )` por el CRUD. | `s4_replace` (P3b) |
| 5 | `recover_stale` | Documentado más abajo. | |
| 6 | `order_awaiting_payment` | Documentado más abajo. | |
| 7 | `redeem_session` | Registrado más abajo. | |

### Por qué cancelar y no «nunca reemplazar»

Si no se reemplazara, la clienta que cambió el carrito tendría que pagar el pedido viejo, con productos que ya no quiere, o quedaría bloqueada. Dejar vivo el pedido viejo además permite que Wompi lo cobre después y que el vínculo apunte a un pedido sin dinero. La cancelación corre por el CRUD, solo si el viejo sigue admitiendo pago (`payable`), y dispara `woocommerce_order_status_changed`: el tema devuelve su reserva (en el doble, el stock de A vuelve una sola vez y repetir el cambio no devuelve dos). La cancelación se hace después de confirmar el vínculo y es de mejor esfuerzo: si falla, el vínculo ya es del pedido nuevo y el viejo se cancela por el vencimiento normal de WooCommerce. Su evento `cancelled` ejecuta `closed`, que no toca nada porque el vínculo ya no es suyo.

### Pedido `failed` que nadie reutiliza

Queda vinculado y el carrito en `ordered` mientras el pedido siga `failed`. WooCommerce no cancela por tiempo los pedidos `failed` (solo los `pending`). `recover_stale` no lo libera por el solo paso de los 120 s, que solo se aplican a los intentos `ordering` sin pedido. Se añadió una segunda pasada: cuando la cotización del carrito caducó (`expires_at`), `recover_stale` libera los carritos `ordered` cuyo pedido vinculado sigue `failed`: borra el vínculo y deja el carrito `expired`. Un pedido pagado, en proceso o en espera nunca se libera. Un administrador que cancele el pedido lo libera al instante por `closed`. Todo esto depende de que `Module` ejecute `BindOrder::recover_stale()` desde `periodic()` con el interruptor encendido. Sin esa llamada, un intento `ordering` huérfano y un pedido fallido quedan bloqueados hasta que alguien actúe.

### Supuesto de `order_awaiting_payment`

La reutilización y el reemplazo se apoyan en que `order_awaiting_payment` de la sesión solo lo escribe el checkout propio de WooCommerce con el identificador de un pedido de esa misma sesión. La sesión de WooCommerce está firmada y no se acepta ese valor desde la petición. Si otro código del sitio lo escribiera con el pedido de otra clienta, `pending_intent` leería las marcas de ese pedido con la huella de quien llama (sonda P-steal). Hoy la barrera es esa. Cuando exista `redeem_session` la comparación será real.

### Requisito para el ticket que implemente `RedeemLinks` (SQL)

Guardar en una columna nueva `bsc_chat_links.redeem_session` (BINARY(32), nula) la huella `sha256('bsc-chat-session|' . clave)` de la sesión que reclamó el enlace, junto con `claimed_at`, como propuso SALE03 H8 (no se reutiliza `session_key`, que SALE02 ya usa para el contexto del hilo). `WooOrders::intent()` y `pending_intent()` deben comparar esa columna con la huella de quien llama y devolver null si difieren. Con eso `FOREIGN` pasa a ser alcanzable y P5/P-steal dejan de depender solo del marcador de sesión.

### Verificación de la ronda

```
$ bash tools/chat-test.sh SALE04   (20 veces seguidas)          -> 0 fallos
$ bash tools/chat-test.sh SALE04 SALE01 SALE02 SALE03 F03        -> Pasaron 5 de 5.
$ phpcs --standard=phpcs.xml.dist <cuatro PHP de src>           -> sin errores ni avisos
$ phpstan.phar analyse -c phpstan.neon <cuatro PHP de src>      -> [OK] No errors
$ --php -l <cinco PHP>; grep -c $'\r'                            -> sin errores de sintaxis, 0 CR
$ tests/architecture/edges.php                                  -> código 0
```

Mutaciones: quitar `used`+`ordered` de `intent` falla en «La segunda queda bloqueada como BOUND». Hacer que `failed` deshaga falla en «Failed no deshace el vínculo». Reemplazar pedidos pagados falla en «processing directo: no fue rechazado». No cancelar el viejo falla en «El pedido anterior se cancela con nota».

Cambios de contrato en `OrderStore`: `payable`, `mark_replaced` y `retire_replaced`. Marca privada nueva: `_bsc_chat_replaces`.

## Ronda 4

Esta ronda **sustituye** lo dicho en la ronda 3 sobre la segunda pasada de `recover_stale`: ya no existe. Un pedido `failed` se libera solo cuando WooCommerce lo cancela (`closed` → `undo` en `cancelled`).

### Reemplazo y pagos de Wompi en curso (R1–R4)

- Marca de «cobro iniciado» (lectura, sin modificar el tema): `get_transaction_id()` no vacío (lo graba `bsc_update_order_from_wompi_transaction` antes de los hooks de pago), `_bsc_wompi_events` no vacío o `_bsc_wompi_approved_id` no vacío (los escribe la conciliación de `inc/payments/wompi-security.php`). Límite conocido: un widget abierto que aún no creó transacción no deja ninguna marca.
- `OrderStore::replaceable()`: pagable **y** sin esas marcas **y** con candado disponible. Sin `BSC_DB_Lock` (clase ausente o cierre inyectado que no puede tomarlo) nunca se reemplaza. `stamp` rechaza con `PAYING`, cuyo texto es «Tienes un pago en proceso para esta compra; espera la confirmación o escríbenos.».
- `OrderStore::confirm()` sustituye a `retire_replaced`. Si el pedido nuevo reemplaza a A, corre dentro de `BSC_DB_Lock::run('payment-order:'.A)`, el mismo candado que la conciliación: relee A (estado, `needs_payment()`, transacciones); si cambió, no confirma nada (devuelve null y `link` lanza `PAYING` genérico, el gancho de excepción libera a B y el tema devuelve su reserva); si no cambió, confirma el vínculo de B y **después** cancela A con nota. Así B nunca queda vinculado con A pagado. Si A ya está `cancelled` (reintento de B, que se reutiliza y conserva `_bsc_chat_replaces`), solo se confirma.
- Pruebas: `rwompi` (R3: transacción, eventos y aprobación; A intacto y vinculado; reutilizar el mismo pedido sigue permitido), `rrace` (R4: el webhook paga A, le pone transacción o lo pone en espera justo antes del candado; B rechazado, A sin cancelar, stock de B devuelto; sin candado, no se reemplaza), `replace` (la cancelación corre en `payment-order:A`; reintentar B).
- Residuo asumido: si A se paga en esa carrera, la fila de A ya se había liberado al reservar B, y B se libera: A pagado queda sin vínculo y el carrito vuelve a `quoted`. Depende de SALE05 (abajo).

### `recover_stale` y los `failed`

Un carrito con un pedido `failed` vivo sigue `ordered` hasta que se cancele o se concilie; `recover_stale` solo recupera intentos `ordering` vencidos. **La conversación sí puede recotizar**: `ordered` pone `active_thread_id` en NULL, así que se puede crear una cotización nueva en el hilo mientras el viejo `failed` sigue vinculado y pagable. No se libera nada pagable. Prueba: «Caducada la cotización, recover_stale NO libera un pedido fallido».

### Dependencias para SALE05

1. Reconstruir el vínculo desde las marcas (`_bsc_chat_cart_id`, `_bsc_chat_cart_version`, `_bsc_chat_thread_id`) cuando llegue un pago tardío de un pedido sin fila (R3 de la sonda, F1, o A pagado tras la carrera).
2. Conciliar los `failed` antiguos que nadie cancela.
3. Leer `_bsc_chat_replaces` para saber qué pedido sustituyó a cuál.

### Verificación de la ronda

```
$ bash tools/chat-test.sh SALE04   (15 veces seguidas)          -> 0 fallos
$ bash tools/chat-test.sh SALE04 SALE01 SALE02 SALE03 F03        -> Pasaron 5 de 5.
$ bash tools/chat-test.sh                                       -> Pasaron 99 de 99.
$ phpcs / phpstan (src) / --php -l / grep -c $'\r' / edges.php   -> sin errores, 0 CR, código 0
```

Prueba en rojo primero: `Class Sale04Lying … must implement … retire_replaced` y luego fallos de comportamiento. Mutaciones: quitar la marca de cobro iniciado falla en «txn: el reemplazo se bloquea…»; quitar la relectura dentro del candado falla en «paid: B se rechaza…»; quitar el atajo de A cancelada falla en «Reintentar el pedido que reemplazó…».

Cambios de contrato en `OrderStore`: se retira `retire_replaced`; se añaden `replaceable` y `confirm`. `WooOrders` recibe un sexto parámetro opcional (`$locker`). Nueva razón `BindOrder::PAYING`.

## Ronda 5

**Decisión (coordinación, por seguridad del dinero): el módulo no reemplaza ni cancela nunca un pedido.** Esta ronda **sustituye** el reemplazo de la ronda 3 y el candado de la ronda 4.

### Razonamiento

Un PSE, un Nequi o el widget de Wompi abierto no dejan ninguna señal en el sitio hasta que llega el webhook. No hay red para preguntar a Wompi, así que ninguna lectura local prueba que no haya un cobro en vuelo. Cancelar A podía acabar en doble cobro (A cobrado tarde y B pagado). Se descarta apostar por señales parciales (transacción, eventos, aprobación).

### Comportamiento

- A vinculado, pendiente o fallido y pagable, y la clienta intenta un checkout que crearía un pedido nuevo (cambió el hash del carrito): B se rechaza siempre con `PAYING`, «Tienes un pago en proceso para esta compra; espera la confirmación o escríbenos.». B no deja marcas, A conserva estado, vínculo e inventario, y no se cancela nada.
- Si WooCommerce reutiliza A (mismo hash) se reutiliza como antes. A pagado, en proceso, en espera o completado sigue dando `BOUND`.
- Sin candado, sin `replaces`, sin `_bsc_chat_replaces`. Se quitaron `replaceable`, `confirm`, `mark_replaced`, `retire_replaced`, el parámetro `$replaces` de `reserve`, el sexto parámetro `$locker` de `WooOrders` y `OrderLink::MARK_REPLACES`. `payable` se mantiene (distingue `PAYING` de `BOUND` y protege la reutilización). `OrderStore` queda sin esos métodos.

### Cuándo deja de bloquear A y cuánto dura

El bloqueo termina cuando A pasa a `cancelled`: `woocommerce_order_status_changed` → `closed` → `undo` libera el carrito (vuelve a `quoted`, o `expired` si la cotización caducó) y la clienta vuelve a abrir su enlace del chat y paga.

- **Hallazgo sobre el tema.** `bsc_expire_stock_reservation` (`BSC_Order_Stock::expire` → `release`) solo **devuelve el inventario** a los `clamp(woocommerce_hold_stock_minutes, 15, 120)` minutos (60 por defecto) **y no cambia el estado del pedido**. Por sí solo no cancela A ni libera el vínculo.
- Quien cancela un `pending` sin pagar es la tarea de WooCommerce de pedidos sin pagar, que usa `woocommerce_hold_stock_minutes` (por defecto 60 min, más el retraso de WP-Cron). Eso es comportamiento del núcleo de WooCommerce que **no pude verificar en este entorno**: confírmalo en el sitio.
- Duración máxima esperada con la configuración por defecto: unos 60 minutos más el retraso de WP-Cron para un `pending`. Un pedido `failed`, o con la opción de retención vacía, **no se cancela solo** y bloquea hasta que alguien lo cancele.
- **Destrabe manual:** una asesora puede cancelar A desde WooCommerce (Pedidos → estado «Cancelado»). Dispara `closed` y libera el carrito de inmediato. Antes de cancelar debe comprobar en Wompi que no haya un cobro en curso.

### Deuda para SALE05

Reconciliar un A pagado tarde (cancelado a mano o por tiempo y luego aprobado por Wompi): reconstruir el vínculo desde las marcas privadas (`_bsc_chat_cart_id`, `_bsc_chat_cart_version`, `_bsc_chat_thread_id`) y conciliar los `failed` antiguos. Como el módulo ya no cancela, esto solo ocurre si la tienda o una asesora cancelan A.

### Pruebas y verificación

`replace` (carrito cambiado: `PAYING`, A intacto, B sin marcas, stock de A conservado; al cancelar A se libera y el reintento con el enlace abierto de nuevo funciona; sin líneas cotizadas, ordinaria), `rwompi` (Q1–Q4 y R3: sin señal, `failed`, transacción, eventos y aprobación, todos `PAYING`; reutilizar el mismo pedido sigue permitido) y `repaid` (`BOUND`). Se eliminó el escenario de carrera con candado y el doble de `BSC_DB_Lock`. Prueba en rojo primero: `Declaration of Sale04Lying::reserve … must be compatible`. Mutación: dejar pasar al pedido nuevo falla en «El pedido nuevo se rechaza con PAYING».

```
$ bash tools/chat-test.sh SALE04   (15 veces seguidas)          -> 0 fallos
$ bash tools/chat-test.sh SALE04 SALE01 SALE02 SALE03 F03        -> Pasaron 5 de 5.
$ phpcs / phpstan (src) / --php -l / grep -c $'\r' / edges.php   -> sin errores, 0 CR, código 0
```

## Integración del coordinador

**Revisión especializada (Opus):** cuatro rondas con CORREGIR.
- R1: el checkout ordinario quedaba bloqueado y el stock se descontaba dos veces (fallo del tema).
- R2: el doble envío creaba dos pedidos; la tarjeta rechazada bloqueaba el pago, y `replaces` dejaba sin vínculo un pedido ya pagado.
- R3: la cancelación del pedido viejo podía cruzarse con un pago de Wompi en curso.
- R4: un pago con PSE o Nequi en curso, o un widget abierto, no deja ninguna señal en el sitio.

**Decisión del coordinador (ronda 5):** el módulo nunca reemplaza ni cancela un pedido. Con un pedido vinculado pendiente o fallido que se puede pagar y un carrito distinto, el checkout responde PAYING. Así desaparece el riesgo de doble cobro (hallazgos R4.1, R4.2 y R4.3), porque se elimina el código que lo producía. No hacía falta otra ronda de revisión: no queda ningún hallazgo medio ni alto en el código, y la decisión queda registrada aquí.

**Costo aceptado:** la clienta que cambia el carrito con un pago pendiente espera a que WooCommerce cancele el pedido sin pagar (unos 60 minutos más WP-Cron, por confirmar en el sitio). Un pedido `failed` bloquea hasta que una asesora lo cancela a mano, después de comprobar en Wompi que no hay cobro. Mantener el mismo carrito reutiliza el pedido y no bloquea.

**Prerrequisitos de producción**
- Arreglar en el tema el doble descuento de stock al reutilizar un pedido pendiente: `BSC_Order_Stock` no maneja `woocommerce_remove_order_items`. Ocurre también sin el chat.
- Conectar `WooOrders::register()` y `recover_stale()` en `Module::periodic()` con un interruptor apagado por defecto.
- Implementar `RedeemLinks` con `redeem_session` (SALE03).
- SALE05 debe reconciliar los pedidos pagados tarde, los `failed` antiguos y Blocks.
- Confirmar en el sitio la cancelación de pedidos sin pagar del núcleo de WooCommerce.
