# TAL02 · Reserva por carrito y confirmación del taller

Ejecutor: `sonnet-TAL02`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada: espera revisión especializada (concurrencia y dinero).

## Resumen

- **El enlace no aparta cupo.** `PrepareBookingLink::handle()` cotiza con TAL01 (`QuoteSeats`) y devuelve un enlace de 15 minutos con una huella de sus datos. `apply()` lo canjea: revalida firma, vigencia, cupo y precio y solo entonces pide el carrito. Un carrito tampoco aparta cupo: lo aparta Talleres cuando crea el pedido (reserva pendiente).
- **La autoridad de cupos sigue en `plugins/talleres`.** El chat no escribe nunca en `bsc_workshop_bookings` ni programa recordatorios ni sincroniza. Solo lee el estado de las filas del pedido y avisa.
- **Cuatro estados distintos**, tomados de lo que Talleres dejó escrito: enlace (sin cupo), reserva pendiente (`pending`, con vencimiento solo si `hold_until > 0`), confirmación (`confirmed` con pago acreditado) y vencimiento (cupo liberado antes del pago).
- **Confirmar solo tras `confirmed`.** Pago acreditado con alguna fila aún `pending` es `settling`: no se escribe nada. Con todas las filas `confirmed`, un solo aviso.
- **Pago tardío tras liberar la plaza** (pago acreditado, fila `cancelled`): no se confirma ni se promete nada. Una nota interna y la marca `_bsc_chat_workshop_review`, una sola vez, para una asesora.
- **Confirmación repetida:** una huella por aviso (pedido + tipo + líneas), reclamada de forma atómica bajo el cerrojo `workshop-order:<id>` que ya usa Talleres. Repetir el hook, el barrido o dos procesos produce un solo mensaje. Si el envío falla, la marca se devuelve y el siguiente evento lo reintenta.
- **Cesión:** `transfer_request()` devuelve la política de cupos de Talleres tal cual (`bsc_workshops_seat_policy()`, sin copia) y pasa a una asesora si hay un cupo confirmado que no ha comenzado. No cambia nada. Esa política no ofrece reembolso ni cambio de fecha; la plantilla tampoco.
- **Productos físicos separados:** las líneas son solo las de taller (`bsc_workshops_order_slots`); los físicos solo se cuentan (`physical`) y ni se esperan ni se mencionan. Un pedido sin taller se ignora sin una escritura.
- **Apagado por defecto:** `enabled` se lee en cada llamada; apagado no lee ni escribe.

## Archivos y diff

Todos son nuevos (`git diff` no los muestra; usar `git add -N`). No se modificó ningún archivo existente.

| Archivo | Líneas | Contenido |
|---|---|---|
| `plugins/bsc-chat/src/Application/Workshops/PrepareBookingLink.php` | 157 | `handle()` prepara el enlace; `apply()` lo canjea. Estados `ready`, `cart`, `changed`, `expired`, `unavailable`, `invalid`, `failed`. |
| `plugins/bsc-chat/src/Application/Workshops/OnBookingConfirmed.php` | 418 | `state()` y `describe()` (lectura pura), `handle()` (evento del pedido), `transfer_request()`. |
| `plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php` | 271 | Adaptador de Talleres: `add`, términos, política, lectura del pedido y de sus filas, marca de aviso atómica, revisión. |
| `plugins/bsc-chat/tests/integration/TAL02.php` | 1240 | Suite con MySQL desechable y el código real de Talleres. |
| `plugins/bsc-chat/src/Ports/WorkshopBookings.php` | 92 | **Fuera de los archivos propios** (ver abajo). |
| `plugins/bsc-chat/messages/es_CO/workshop-booking.md` | 16 | Plantilla nueva. |

### Archivo añadido fuera de la lista de la ficha

`src/Ports/WorkshopBookings.php`. La capa de aplicación no puede depender de `Infrastructure` (regla de `tests/architecture/edges.php`), así que sin un puerto los dos casos de uso no tendrían contra qué compilar. Es un archivo nuevo, sin conflicto con otros ejecutores, pero **no estaba autorizado**: el coordinador debe aceptarlo o moverlo. TAL01 no tiene un puerto que sirva (`Ports/Workshops.php` solo lista ofertas y no se tocó).

## Plantilla y entradas que hay que añadir (no se editaron `build-bsc-chat-copy.cjs`, `MarkdownReplies.php` ni `CON01.php`)

`workshop-booking.md` (no `workshop.md`, que es de TAL03). Secciones `pending`, `pending_until`, `confirmed`, `expired`, `late` (borrador interno, no se envía) y `suggestion`. Marcadores: `workshop`, `slot`, `seats`, `order`, `expires`. `expires` va **último** y solo lo usa `pending_until`: el recorrido de CON01 quita el último marcador y exige `missing_placeholder`.

1. `tools/build-bsc-chat-copy.cjs`, objeto `sources`:
   `'messages/es_CO/workshop-booking.md': ['workshop', 'slot', 'seats', 'order', 'expires'],`
2. `MarkdownReplies::MARKERS`:
   `'workshop-booking' => array( 'workshop', 'slot', 'seats', 'order', 'expires' ),`
3. `CON01.php`, `c1_examples()` (`order` y `expires` ya existen):
   `'workshop' => 'ese taller', 'slot' => 'ese horario', 'seats' => 'esas personas',`
4. `node tools/build-bsc-chat-copy.cjs` para regenerar `generated/copy.php`.

**Mientras no se hagan, `CON01` falla** (`Cada plantilla existente está en sources y viceversa: …workshop-booking.md`). Es consecuencia directa de crear la plantilla; las demás plantillas de la carpeta ya estaban registradas. Comprobado con `readSource()` del compilador, solo lectura: con esos cinco marcadores la fuente es válida, y sin `expires` se rechaza.

La suite usa `Tal02Copy`, una copia de las reglas de `MarkdownReplies::render` (lista de marcadores, texto plano, marcador faltante o ajeno), porque `MarkdownReplies` todavía no conoce la plantilla. Al registrar las entradas conviene cambiar `Tal02Copy` por `MarkdownReplies` en `t2_stack()`.

## Pruebas (`TAL02.php`)

Carga el `store.php` y el `orders.php` **reales** de Talleres (cupos, reserva, confirmación, liberación) y el `BSC_DB_Lock` real, sobre la base desechable. Son dobles WordPress y WooCommerce (publicaciones, pedido, metadatos, todos en tablas de la base para que los procesos hijos vean lo mismo) y `bsc_workshops_add_to_cart`/términos/política de `checkout.php` (la política se lee del texto real de ese archivo). Hilos y unidad de trabajo en memoria. Cada escenario con pila y taller propios; la lista corre directa e invertida; las tablas se borran al final (comprobado: ninguna queda).

| Escenario | Qué demuestra |
|---|---|
| `normal` | Enlace → carrito (sin cupo apartado, términos pendientes) → checkout: fila `pending` con vencimiento real → `describe` informa «hasta» → pago → un aviso. Repetir `handle` y la sincronización: filas idénticas, un asiento, sin recordatorio, un mensaje. |
| `no_expiry` | Pedido en espera sin vencimiento (`hold_until = 0`): no se informa ningún plazo. |
| `last_seat` | Dos solicitudes al último cupo: una reserva, la otra `bsc_workshop_full`, `used = 1`; el enlace de la segunda se revalida y no toca el carrito; no recibe confirmación. |
| `expired` | Pendiente vencido antes y después de la limpieza de Talleres: un aviso de liberación, no se repite; un pedido cancelado por la persona no se avisa como vencido. |
| `late` | Plaza liberada, otra persona la toma y paga, la primera paga tarde: Talleres no reconfirma; el chat no confirma, deja una nota interna y una marca de revisión, una sola vez. |
| `settling` | Pago acreditado con la fila aún `pending`: no confirma; tras la sincronización, sí. |
| `mixed` | Taller + producto físico: solo la línea de taller, sin hablar de envío; pedido sin taller: cero escrituras. |
| `transfer` | Cesión: sin confirmar, pendiente o con horario iniciado no; confirmado → asesora con la política exacta; la reserva no cambia. |
| `gates` | Apagado: cero sentencias. Otro equipo o sin hilo: no envía ni gasta la marca. Asesora activa: sugerencia interna. |
| `lagged` | Hilo cambiado entre lectura y mensaje: relee y envía una vez; tres conflictos seguidos: falla y devuelve la marca; el siguiente evento envía. |
| `link` | Oferta inexistente, cerrada, sin precio, demo, pasada o sin cupo; 5 campos alterados, forma incompleta, vencido, precio cambiado, cupo ocupado entre cotizar y canjear: ninguno toca el carrito; términos ya aceptados. |
| `copy` | Marcadores declarados y usados, `expires` último, seis secciones, ninguna sección de la clienta promete reembolso, cambio ni cupo anticipado; la aplicación no usa WordPress ni SQL; el adaptador no escribe reservas. |
| `adapter` | Pedido inexistente, marca sobre pedido inexistente, entradas inválidas. |
| carreras | **Dos procesos PHP reales**, 5 rondas cada una: (a) dos pedidos al último cupo → exactamente una reserva y un `bsc_workshop_full`, una fila efectiva; (b) dos procesos confirman el mismo pedido pagado → un `sent` y un `duplicate`, un asiento. |

### Fallos inyectados (7; el código se restauró y se comprobó byte a byte con `cmp`)

| # | Mutación | Resultado |
|---|---|---|
| M1 | Confirmar un pedido pagado aunque Talleres no haya dejado `confirmed` | Detectada (`sincronizando: no confirma antes de confirmed`) |
| M2 | No reconocer el pago tardío | Detectada (`tardío: se reconoce el pago tardío`) |
| M3 | La marca de aviso no deduplica | Detectada (`normal: confirmación repetida`) |
| M4 | `apply()` no revalida el cupo | Detectada (`último cupo: el enlace se revalida`) |
| M5 | Inventar un vencimiento cuando Talleres no tiene | Detectada (`sin vencimiento: pendiente sin plazo`) |
| M6 | No devolver la marca si el envío falla | Detectada (`rezago: la marca se devuelve`) |
| M7 | Reclamar la marca sin el cerrojo de Talleres | Detectada **solo por la carrera de dos procesos**, 3 de 3 intentos (`un envío y un duplicado: RESULT sent \| RESULT sent`) |

## Comandos y resultados

```
bash tools/chat-test.sh TAL02                      → Pasaron 1 de 1.
bash tools/chat-test.sh TAL02 TAL01 F03 SALE05 SALE03 → Pasaron 5 de 5.   (TAL01: cotización; SALE05/SALE03: patrón de pago y enlace; F03: bordes de capas)
bash tools/chat-test.sh TAL02 TAL01 SALE05 SALE03 CON01 F01 → Pasaron 5 de 6; falla CON01 por la plantilla sin registrar (ver arriba).
TAL02 directa 7 veces seguidas                     → TAL02 OK las 7.
bash tools/chat-test.sh --php -l <los cinco PHP>   → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <los cuatro PHP de src> → sin hallazgos
```

PHPCS: la primera pasada dio 3 errores de `@throws` en `OnBookingConfirmed`; corregidos. `TAL02.php` queda fuera de PHPCS por la exclusión `/tests/*` de `phpcs.xml.dist` (PHPCS lo reporta como 4 de 4 archivos). Finales de línea LF en los seis archivos (el editor los creó con CRLF y se convirtieron).

## Plan de conexión (para el coordinador; no se editó `Module.php`)

No conectar antes de cerrar las decisiones 1 a 3. Hasta entonces no hay efecto alguno.

1. **Bandera** `BSC_CHAT_WORKSHOP_NOTICE` (mismo `flag()` de `Module::configuration`), apagada por defecto.
2. **Construcción** en `Module`, tras SALE05: `new WorkshopCheckout( $wpdb )`, `new QuoteSeats( new WorkshopCatalog() )` (TAL01), `new PrepareBookingLink( $quotes, $books, $clock )` y `new OnBookingConfirmed( $books, chat(), work(), $copy, $clock, enqueue_bot, enabled )`, con `MarkdownReplies` ya registrada la plantilla.
3. **Hooks** de `OnBookingConfirmed::handle( $order_id )`, todos con prioridad **mayor que 10**, para que corran después de la sincronización de Talleres (que se registra a 10): `woocommerce_order_status_changed`, `woocommerce_payment_complete`, `bsc_wompi_payment_verified`, `woocommerce_order_refunded`, `bsc_workshops_expire_order` y `bsc_workshops_retry_order`. Envolver en `try/catch` y registrar la falla: Talleres reintenta su sincronización, pero el chat no tiene reintento propio (ver decisión 2).
4. **Vínculo con el hilo.** `WorkshopCheckout::add()` deja `bsc_chat_workshop_thread` (`thread_id`, `team_id`) en la sesión de WooCommerce. Falta, **en el tema**, copiarlo al pedido en `woocommerce_checkout_create_order` como `_bsc_chat_thread_id` y `_bsc_chat_team_id`. Sin esas dos marcas el pedido se ignora.
5. **Canje del enlace.** Un punto público (ruta en `Routes`, de APP04/otros) que reciba el enlace y llame `PrepareBookingLink::apply()`; falta decidir dónde se guarda el arreglo `link` entre `handle()` y `apply()` (mensaje del hilo tipo `link`, o una fila). `apply()` valida la huella, pero esa huella **no es secreta**: protege contra datos corruptos, no contra quien escriba el almacén.
6. **Pedido mixto.** Si un pedido tiene productos y taller y además marcas de carrito del chat, `OnPaid` (SALE05) y `OnBookingConfirmed` enviarán cada uno su aviso. Es correcto (uno habla del pedido y otro del cupo) pero conviene verlo en un caso real antes de encender ambos.
7. **Correo de Talleres.** `mail.php` ya envía su correo de confirmación y su recordatorio de 24 h (`confirmation_sent`, `reminder_*`). El chat no toca esas columnas; el mensaje de WhatsApp es adicional.

## Decisiones pendientes

1. ¿El canal de confirmación es solo el chat o también el correo de Talleres? Hoy conviven.
2. **Barrido.** No hay forma barata de listar pedidos con taller, hilo y aviso pendiente (haría falta un método más en el puerto y una consulta por `_bsc_chat_thread_id`). Sin barrido, un aviso que falle y no vuelva a recibir evento se pierde; el correo de Talleres sí sale.
3. ¿Qué se hace con un pedido que queda en `settling` (pagado, fila nunca `confirmed`)? Hoy espera para siempre; propongo pasarlo a una asesora tras un plazo (como en POS04, decisión 6).
4. ¿Un pedido cancelado por la persona (`released`) merece un aviso? Hoy no se envía nada; solo el vencimiento por tiempo (`pending`/`failed` con cupo liberado) tiene texto.
5. Aceptar o mover `Ports/WorkshopBookings.php`.
6. Quién ejecuta la cesión y con qué datos nuevos (nombre y correo de la otra persona): hoy `transfer_request()` solo deriva a una asesora con la política.
7. Si el vencimiento de enlace de 15 minutos es el correcto o debe alinearse con `woocommerce_hold_stock_minutes`.

## Lo que no funcionó, límites y riesgos

- **No se cargó `plugins/talleres/checkout.php`**: necesita una tienda completa (productos de WooCommerce, carrito, sesión). `bsc_workshops_add_to_cart` es un doble que aplica la misma regla de cupo; la concurrencia real probada es la de `bsc_workshops_sync_order` (reserva y confirmación), que es donde Talleres decide el cupo. La inserción real al carrito y la sesión de WooCommerce **no se ejercitaron**.
- No se ejecutó WordPress ni WooCommerce real ni un navegador. Los dobles de pedido cubren solo lo que leen Talleres y el adaptador.
- El esquema de `bsc_workshop_bookings` en la prueba es una **copia** del `dbDelta` de `store.php`; si ese esquema cambia, la prueba no lo sabrá.
- **Marca de aviso a lo sumo una vez.** Se reclama antes de enviar y se devuelve si falla. Si el proceso muere entre la reclamación y el envío, el aviso se pierde y no se reintenta (a cambio de no duplicar). Es la decisión 2.
- **Un cuelgue de la primera corrida**: tras añadir `WP_Post` al doble, una ejecución quedó bloqueada más de cinco minutos en la primera carrera (los dos hijos vivos). No se reprodujo en 8 ejecuciones posteriores. La causa más probable es que el padre leía el `stderr` del hijo con una lectura bloqueante tras un primer fallo; se cambió a lectura no bloqueante y se terminan los hijos si no responden. Dejó tablas de prueba huérfanas con su prefijo aleatorio, que se borraron a mano en la base desechable. No pude confirmar la causa raíz del primer fallo del hijo.
- El enlace usa una huella sin secreto (ver conexión 5). El tiempo de vencimiento mostrado se formatea en `America/Bogota`.
- Riesgo: `WorkshopCheckout::order()` lee con `get_meta` por pedido y una consulta por pedido; es un camino de eventos, no de listado.

## Reversión

Borrar los seis archivos nuevos. Nada más depende de ellos: no hay cambios en `Module.php`, el tema, `tools/` ni en tablas.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Acepto el puerto WorkshopBookings; la capa de aplicación no debe depender de Infrastructure. Registré la plantilla workshop-booking. Pendiente: la revisión especializada que pide la ficha, la conexión, un barrido de avisos pendientes, la causa del cuelgue en la carrera de la prueba y las 7 decisiones de la evidencia.
