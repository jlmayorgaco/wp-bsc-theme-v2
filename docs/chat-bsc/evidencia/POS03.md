# POS03 · Guía de uso y reseña voluntaria

Ejecutor: `sonnet-POS03`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. Solo aplicación y plantilla; **nada conectado** en `Module.php` ni en el tema. Ningún archivo existente se tocó.

## Qué hace

| Clase | Qué hace |
|---|---|
| `OfferGuide` | Tras una **recepción confirmada** (`DeliveryLedger::confirmation`), manda **un solo mensaje por pedido** con el paso de rutina y las advertencias aprobadas de la ficha de **cada referencia**. Verifica, reserva con una escritura condicional y vuelve a verificar con la reserva tomada (patrón OUT04/OUT06: `before_send` + `finished`). También recibe la **reacción inesperada** (`react`, `record_reaction`). |
| `RequestReview` | Pasados N días de la confirmación pregunta, **una vez**, si la clienta quiere contar cómo le fue: «Dejar reseña», «Opinar en privado», «No, gracias». Un solo enlace por pedido, que sale solo si elige «Dejar reseña». |

### Reglas (comprobadas por la prueba)

- **Dos referencias, un mensaje y un solo acceso.** La guía trae las dos referencias con su paso y sus advertencias; no lleva enlaces. La reseña tiene un único enlace por pedido; pulsar dos veces o desde dos procesos no da un segundo.
- **Un rechazo termina el seguimiento.** «No, gracias» (botón, «3» o texto) deja la reseña en `declined`, **cancela la guía si no había salido** y no hay otra solicitud. Si falla el aviso del rechazo, el rechazo se respeta.
- **Sin ficha, devolución, incidencia abierta, baja o reacción inesperada se cancela la propuesta.**
  - *Sin ficha completa de alguna referencia* (ficha ausente, incompleta, sin paso, con enlace o con marcado): se cancela la guía entera, no se manda una a medias, y el resultado trae `review = sheet` (el equipo debe completar la ficha). **No se marca:** se reintenta mientras dure la ventana de 14 días (`GUIDE_DAYS`).
  - *Devolución, caso abierto (en el pedido o en la evidencia), baja, demasiadas referencias (más de 5) y reacción:* cancelación **permanente** de guía y reseña (`cancelled`).
  - *Reacción* («me irritó», «me salió un brote», «me ardió»…, con negación cercana ignorada: «no me irritó nada»): cancela, pausa las promociones del pedido (`DeliveryLedger::mark_case(…, 'reaction')`, la misma marca que lee `OnTracking::promotions_suspended()`), pasa el hilo a una asesora (`hand_off`) y responde con la sección `reaction`: `review = advisor`. También se detecta dentro de una opinión privada: no se archiva como opinión.
- **La reseña es voluntaria, sin incentivos ni presión, y no se pide con una incidencia abierta.** La prueba recorre cada sección de `care.md` contra listas de incentivo (cupón, descuento, puntos, regalo, sorteo…), de presión (urgente, última, ayúdanos…), de lenguaje clínico, de preguntas (ninguna sección pregunta) y de cifras.
- **Opinión privada y contenido publicable separados.** «Opinar en privado» guarda el texto con el cierre `keep` como nota interna del equipo y nunca lo publica; el código no tiene ninguna ruta a comentarios de WordPress (la prueba lo comprueba sobre el fuente). Solo la reseña que la clienta escribe en la tienda por el enlace puede publicarse.
- **Preguntas clínicas:** no hay. Ni el texto ni el código preguntan por piel o síntomas.
- **Titularidad:** solo el hilo con titularidad comprobada del pedido (`DeliveryLedger::owner`); una respuesta por otro hilo no escribe nada. El mensaje solo dice el número de pedido, nunca guía ni dirección.
- **Cobro, preparación, despacho y entrega separados:** solo cuenta la entrega confirmada por la clienta o una asesora (la marca de POS02). `shipped`, `completed` o la guía no bastan; el pedido debe ser de envío y no estar en un estado inactivo.
- **Baja, permiso e incidencia** salen de `ContactFacts` con el motivo `care` (el servidor las lee; la compra posterior no importa aquí). Cualquier clave ausente o no booleana, o una caída, cierra (`error`).
- **Conciliación:** `finished( …, 'ambiguous' )` deja la reserva en `reserved` (nadie reenvía); `failed` y `aborted` la liberan; un token ajeno o forjado no cierra nada.

## Archivos (todos nuevos)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Application/AfterSales/OfferGuide.php` | 611 | Guía, revisiones comunes (`screen`), reacción |
| `plugins/bsc-chat/src/Application/AfterSales/RequestReview.php` | 487 | Solicitud, respuestas, opinión privada |
| `plugins/bsc-chat/messages/es_CO/care.md` | 22 | 9 secciones, 5 marcadores |
| `plugins/bsc-chat/tests/integration/POS03.php` | 1110 | 11 escenarios, en memoria, directa e invertida |

Sin diff sobre archivos existentes. LF en los cuatro (0 CR). `git status` muestra otros cambios (APP04, OUT07, POS04, coordinador) que no son de esta ficha.

## Comandos y resultados

```
bash tools/chat-test.sh POS03                                  → Pasaron 1 de 1.
bash tools/chat-test.sh POS02                                  → Pasaron 1 de 1.   (con MySQL desechable)
bash tools/chat-test.sh POS03 OUT02 CON04 OUT04 OUT06 CON01    → Pasaron 5 de 6. Falla CON01 (ver abajo).
bash tools/chat-test.sh --php -l <OfferGuide, RequestReview, POS03>   → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <2 src>   → sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <2 src>   → [OK] No errors
```

**CON01 falla por la plantilla nueva, no por el código:** `Cada plantilla existente está en sources y viceversa: messages/es_CO/care.md,messages/es_CO/workshop-booking.md`. `care.md` es una de las «fuentes de fichas pausadas» que el propio generador ya anuncia; falla hasta que el coordinador la registre (`workshop-booking.md` es de otra ficha). Antes de añadir `care.md` la suite pasaba. Al registrarla hay que tocar `CON01.php` (ver más abajo).

PHPCS no revisa `tests/`. No ejecuté la suite completa: hay otros ejecutores editando en paralelo.

### Pruebas (qué demuestra cada escenario)

| Escenario | Qué demuestra |
|---|---|
| `domain` | Lectura de reacciones con y sin negación (incluida «no me irritó pero me salió un brote»), rechazos y opciones de la reseña, enlaces válidos e inválidos, 10 fichas que no sirven, permanentes y temporales, botones de ≤20 caracteres ligados al pedido. |
| `normal` | Dos referencias: un mensaje con ambos nombres, pasos y advertencias aprobadas, sin enlaces; cerrar dos veces no hace nada; no se repite la guía; antes de tiempo no se pide y no escribe; la solicitud sale con tres opciones y sin enlace; «Dejar reseña» da **un** enlace y pulsar de nuevo o escribir «1» no da otro. |
| `reject` | Rechazo por botón, por «3» y por «No, gracias»: reseña `declined`, guía `cancelled`, ninguna otra solicitud ni guía; fallar el aviso no lo deshace. |
| `private` | La opinión se guarda una vez como nota interna, nada publicado; otro hilo, texto vacío, con control, inválido o de más de 2000 no guardan; guardado caído no cambia el estado y se reintenta; una reacción dentro de lo privado va a una asesora y no se archiva. |
| `guide` | 27 condiciones de la guía, cada una con su resultado y sin traspasos, notas ni casos: sin ficha, ficha incompleta/sin paso/con enlace, nombre con marcado o vacío, devolución, caso abierto, incidencia, baja, 8 referencias, sin permiso, canal cerrado, asesora atendiendo, sin confirmar, hilo ajeno, sin pedido, recogida, reembolsado, cancelado, fuera de ventana, sin líneas, apagado, evidencia caída, incompleta o no booleana, catálogo caído. Los permanentes dejan guía y reseña `cancelled`; los temporales no escriben. Una ficha completada después deja salir la guía; lo permanente no se reabre; una línea repetida sale una vez. |
| `review` | 19 condiciones de la solicitud (sin enlace, enlace inseguro o con correo, sin días o fuera de rango, caso, incidencia, devolución, baja, sin permiso, canal cerrado, asesora, sin confirmar, hilo ajeno, demasiado tarde, guía cancelada o en curso, apagado, evidencia caída); un caso abierto después de pedir frena el enlace y cancela todo; botones ajenos, inválidos o de otro pedido; sin enlace no se promete y la solicitud sigue abierta; un texto que no se entiende no cambia nada. |
| `reaction` | Un elogio y una negación no cuentan; hilo ajeno no cancela; una reacción cancela la reseña, deja la guía enviada como historia, pausa promociones, pasa a la asesora y responde sin preguntas ni consejo clínico; ya no se vuelve a pedir ni se da el enlace; una asesora puede anotarla; sin confirmar no se registra. |
| `race` | Fallo libera y se puede reintentar; ambiguo concilia y bloquea a todos los procesos; dos procesos: el segundo cede; token forjado no cierra. **Lo que cambia con la reserva ya tomada gana**, para guía y reseña: caso, baja, devolución, ficha, permiso, ventana y enlace; la reserva no queda abierta y las causas permanentes cancelan. Botón pulsado desde dos procesos: un solo enlace. |
| `template` | Nueve secciones; cinco marcadores; LF; ningún incentivo, presión, pregunta, cifra ni lenguaje clínico; `GroundingGuard` real en las secciones que no nombran productos; un solo enlace; dice «voluntario» y separa lo privado; cada marcador llega y uno faltante o ajeno no compone; sin plantilla registrada no sale nada ni queda una reserva. |
| `contract` | El fuente de ambas clases no publica reseñas ni comentarios, no escribe archivos, correo ni red, no toca `$wpdb`, `wc_*` ni opciones, no importa infraestructura y no toca la entrega, los casos ni las notas del pedido; la solicitud no abre casos; la reacción usa `mark_case`. |
| `residue` | El mundo se reinicia: sin estados, escrituras, traspasos, notas, casos ni lecturas heredadas. Todo en memoria, nada en disco. |

### Fallos provocados a propósito (mutaciones)

Cada una se aplicó sobre el archivo, se ejecutó la prueba y se restauró (`cmp` limpio contra copia). Las diez hicieron fallar la suite:

| # | Mutación | Resultado |
|---|---|---|
| 1 | Ignorar la devolución (`returned`) | falla «Guía: devolución», «Reseña: devolución», «devolución/guide» |
| 2 | Ignorar la baja (`withdrawn`) | falla «Guía: baja», «Reseña: baja», «baja/guide» |
| 3 | Ignorar el caso abierto del pedido | falla «Guía: caso abierto», «Reseña: caso abierto», «No se vuelve a pedir» |
| 4 | El rechazo no cancela la guía pendiente | falla «Todo el seguimiento termina» (botón, texto y palabras) |
| 5 | Aceptar una respuesta en cualquier estado de la solicitud | falla «Pulsar otra vez no da un segundo enlace», «Ni un cambio de opinión», «Un segundo texto no se archiva» |
| 6 | Quitar la segunda lectura con la reserva en la mano | falla «caso/guide: lo que llegó en medio gana» |
| 7 | Sin ficha, seguir con las demás referencias | falla «Guía: sin ficha de una referencia», «ficha/guide» |
| 8 | Ignorar a la asesora que atiende el hilo | falla «Guía y Reseña: asesora atendiendo» |
| 9 | Ignorar la incidencia de la evidencia | falla «Guía y Reseña: incidencia en la evidencia» |
| 10 | La reseña sale antes de tiempo | falla «Antes de tiempo no se pide» |

## Entradas para registrar la plantilla (las añade el coordinador; no toqué ninguno de estos archivos)

- `tools/build-bsc-chat-copy.cjs`, objeto `sources`:
  ```js
  'messages/es_CO/care.md': ['order', 'product', 'step', 'usage', 'url'],
  ```
- `src/Infrastructure/AI/MarkdownReplies.php`, constante `MARKERS`:
  ```php
  'care'                   => array( 'order', 'product', 'step', 'usage', 'url' ),
  ```
- `tests/integration/CON01.php`, `c1_examples()`: **un solo marcador nuevo**, `usage` (`order`, `product`, `step` y `url` ya existen):
  ```php
  'usage'         => 'esas advertencias',
  ```
- `tests/integration/CON01.php`, línea 364: quitar `'care'` de la lista de claves desconocidas (`array( 'care', 'workshop', 'nope' )` → `array( 'workshop', 'nope' )`), porque ya existirá.
- Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `P3Copy` y lo avisa por consola; sin registrar, `OfferGuide` y `RequestReview` devuelven `error/copy_failed` y no sale nada.
- Todos los marcadores se pasan siempre (vacíos en las secciones que no los usan): la plantilla se compila entera y `render()` exige cada marcador que aparece. CON01 comprueba que el valor de cada marcador llegue al texto: los cinco aparecen en la plantilla.

## Plan de conexión (lo hace el coordinador; nada está hecho)

La ficha no permite crear puerto ni adaptador, así que los dos casos de uso reciben **cierres** con el contrato documentado en el docblock de `OfferGuide` y `RequestReview`. Para conectarlos hay que crear un puerto y un adaptador (ficha aparte; sugiero `CareLedger` / `Infrastructure\Store\Care`):

1. **Bandera.** Colgar de la bandera de posventa/seguimiento (la de POS02), apagada por defecto. Apagada no se instancia nada.
2. **Estado por pedido y paso** (adaptador nuevo). Una fila por `(pedido, paso)` con `state` y `thread_id` (pasos `guide` y `review`; estados `reserved`, `sent`, `asked`, `linked`, `private`, `done`, `declined`, `cancelled`). Dos cierres:
   - `read( order_id ): array<paso, {state, thread_id}>`.
   - `move( order_id, paso, ?from, ?to, thread_id ): bool`, **una sola escritura condicional** (`UPDATE … WHERE state = from`, o `INSERT` si `from` es nulo, o `DELETE` si `to` es nulo; verdadero solo si cambió una fila). La unicidad por `(pedido, paso)` es lo que hace atómica la reserva.
   - Sugerencia: filas en `bsc_chat_events` como las de `DeliveryLedger`, con clave única por pedido y paso, y borrado/exportación en OPS02.
3. **Cierres restantes:**
   - `lines( order_id )`: líneas del pedido con `product_id` (el padre, no la variación), `name` y `returned`. `returned` debe ser verdadero si la línea tiene reembolso o devolución total o parcial (`$order->get_refunds()` o la marca de devolución del tema).
   - `sheet( product_id )`: `ProductFacts::for_product( $id )` (publicada, validada, con `complete`, `routine_step` y `warnings` ya redactadas). Devuelve null si el producto ya no está a la venta (ver decisiones).
   - `subject_of( order_id, order, owner, origin_at )`: el `$subject` de `ContactFacts` con `person` (HMAC de 64 hex, el mismo de OUT03), `email`, `user_id`, `origin_at`, `origin_order_id` y `aliases`.
   - `allows( channel, thread, team )`: ventana de 24 h y permiso del canal (el de POS02).
   - `hand_off( thread, team )`: `OpenIssue::hand_off`.
   - `review_days()`: un ajuste de la tienda (1 a 60; apagado = null).
   - `review_url( order_id, order )`: el enlace **único** de evaluación del pedido, https, sin correo ni teléfono. Hoy el tema **no tiene** una página de reseña por pedido (solo `comments.php` de WooCommerce por producto). Hay que crearla o decidir que el enlace apunte a la ficha de un producto con `#reviews`; con dos referencias, una página de pedido o una «elige cuál» (ver decisiones). Sin enlace válido la solicitud no sale.
   - `keep( order_id, thread, text )`: nota interna en el hilo (`Delivery::Internal`), **nunca** un comentario de WordPress.
4. **`ContactFacts`.** El adaptador (pendiente desde OUT03) debe aceptar el motivo `care`: `authorized` = permiso para mensajes de servicio posventa en ese canal; `withdrawn` y `issue_open` como en los demás motivos; `purchased` se ignora aquí. Si el adaptador rechaza motivos desconocidos todo cierra (bloqueo), lo cual es lo correcto.
5. **Disparos.**
   - **Guía:** cuando `RecordDeliveryReply::record()` devuelva `confirmed`, llamar `OfferGuide::before_send( order_id )`. Si `status === 'send'`, hacer el mismo `append` + `enqueue` de `AskAboutDelivery::send` con `text` y después `finished( resultado, 'sent'|'failed'|'ambiguous' )`. Si el resultado es `blocked/channel_closed`, reintentar en el barrido hasta `GUIDE_DAYS`.
   - **Reseña:** al confirmar, programar con OUT02 (`ScheduleFollowup`) un trabajo a `confirmación + review_days` que llame `RequestReview::before_send`. Si sale `send`, entregar `message` (`RichMessage`) y cerrar con `finished`. Cancelar el trabajo con `CancelFollowup` ante un caso o una devolución.
   - **Barrido** (`periodic`): reintenta lo `blocked/channel_closed`, `no_sheet` y lo que cayó en `error`, acotado por las ventanas (14 y 90 días).
6. **Dispatcher de respuestas.** En el turno de la clienta: botón de la solicitud (`rm:rev-<pedido>:<clave>`) → `RequestReview::reply( pedido, wire_id, hilo )`; texto libre sobre un pedido con seguimiento abierto → primero `OfferGuide::react( pedido, texto, hilo )` (si cuenta una reacción, devolver su `text` y no seguir) y después `RequestReview::reply_text`. Quien envíe el `text` de un resultado `send` debe cerrar con `finished`.
7. **Pausa de promociones.** La reacción usa `DeliveryLedger::mark_case( pedido, 'reaction' )`; no hace falta otra regla. Revisar que `OnTracking::promotions_suspended()` lea esa marca para cualquier motivo.
8. **Admin y OPS02.** Mostrar el estado de guía/reseña en la ficha del pedido o del cliente; incluir las filas y las notas privadas en exportación y borrado.

## Decisiones de negocio pendientes

1. **Ficha incompleta en una referencia.** Cancelé toda la guía (no mando una a medias). Alternativa: mandar las referencias con ficha y avisar a la clienta de las demás. Mi sugerencia es mantenerlo así hasta tener cobertura de fichas.
2. **Productos que ya no están a la venta.** `ProductFacts::for_product` devuelve null para ellos y la guía se cancela. Si negocio quiere guía de lo ya comprado, el cierre `sheet` debe leer `ProductFacts::stored` (no comprueba que esté a la venta).
3. **Qué es «el acceso a la evaluación».** Un solo enlace por pedido. Con dos referencias: página de pedido con una reseña por producto, o enlace a la primera. Hay que decidirlo y construirlo en el tema.
4. **Días de la reseña** (`review_days`), **ventana de la guía** (14 días) y **ventana de la reseña** (90 días). Los dos topes son constantes; la espera es configuración.
5. **«Ahora no».** Hoy cuenta como silencio (no cambia nada) y la solicitud queda abierta sin recordatorio; solo «No», «No, gracias», «No quiero», «Ya no», etc., terminan el seguimiento. Decidir si «ahora no» debe aplazar.
6. **Reacción: ¿abre un caso formal?** Hoy marca el pedido (pausa promociones) y pasa el hilo a una asesora con `hand_off`, sin crear una fila de caso: `OpenIssue` no tiene un motivo de reacción y no era mi archivo. Si se quiere, añadir el motivo `reaction` a `OpenIssue::LABELS` y llamar `open()`.
7. **Un caso abierto cancela para siempre.** Aunque el caso se cierre después, ni la guía ni la reseña vuelven a salir. Alternativa: suspender mientras dure y reanudar al cerrarse.
8. **Cuenta para el tope semanal de promociones.** No lo hace: la guía y la solicitud son de servicio, no promoción, y no pasan por `ContactReservations`. Confirmar con negocio y legal que la solicitud de reseña no es comercial.
9. **Plantillas de WhatsApp.** Ambos mensajes son proactivos: fuera de la ventana de 24 h necesitan una plantilla aprobada por Meta (META06), que no existe. Los textos de `care.md` son una propuesta.
10. **Más de 5 referencias.** Cancela la guía (permanente). Alternativa: partirla en dos mensajes o mandar solo las cinco primeras.
11. **Texto de la reseña pública.** Dice «con el nombre que elijas»: confirmar que el flujo del tema realmente deja elegir el nombre.

## Lo que no se pudo probar

- WordPress, WooCommerce y MySQL reales para el estado por pedido: es un doble en memoria. La atomicidad de `move` (una sola fila ganadora entre dos procesos reales) no está probada contra una base; la prueba demuestra que el código **depende** de ella y se comporta bien si la cumple.
- `ProductFacts::for_product` real: la ficha de prueba tiene su forma, y el vocabulario de advertencias es el real (`ProductFacts::WARNINGS`).
- `MarkdownReplies` real y el catálogo generado (no incluyen `care`).
- Turno completo con `ProcessTurn`, la cola de salida y la entrega por canal; el envío del `RichMessage` por WhatsApp.
- La página de reseña y el enlace: no existen en el tema.
- La suite completa (otros ejecutores editan en paralelo).

## Lo que no funcionó

- Mi primera versión de `before_send` repetía la evaluación con la reserva tomada y se encontraba con su propia reserva (`in_progress`): nadie podía enviar nunca. La prueba lo detectó en el primer escenario; `evaluate()` ahora acepta la reserva propia.
- `GroundingGuard` rechazó dos frases de la plantilla: «no cambia nada de tu compra» (`policy`) y «Entendido… sobre este tema» (`product`). Las reescribí («no afecta tu pedido», «Listo, no te escribiremos más sobre esto») y comprobé cada sección una por una.
- `GroundingGuard` rechazó «Si algo no te queda claro» (`stock`, por «queda»); ahora dice «Si tienes dudas».
- Mi primera versión de la prueba de carreras envolvía el cierre `move` con reflexión sobre una propiedad `readonly` y PHP lo prohíbe; ahora el mundo de prueba tiene un gancho `after_move`.
- En la prueba, «1» escrito tras haber dado el enlace devuelve `not_asked`, no `unclear`: la lectura del texto es correcta y el estado ya no admite elegir. Corregí la expectativa, no el código.
- PHPCS dio alineaciones, un ternario encadenado (`RemovedTernaryAssociativity`) y espacios en `@param`; corregidos con `phpcbf` y reescribiendo el `match` a `if`.
- Durante una ejecución, `care.md` apareció un instante como inexistente para la prueba (advertencia de `file_get_contents`); el archivo estaba íntegro al revisarlo y no se repitió. Lo anoto por si otro proceso regenera `messages/`.

## Riesgo y reversión

Riesgo bajo: archivos nuevos y sin conectar; apagados por defecto. Los efectos sobre el pedido son solo `mark_case(…, 'reaction')` y el estado por pedido que provee el adaptador. Reversión: borrar los cuatro archivos y, si ya se registró, las entradas de `sources`, `MARKERS` y `c1_examples`.

Revisión recomendada, con un segundo responsable: el contrato de `move` (atomicidad) y los textos de `care.md`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré la plantilla care y amplié la ficha. Pendiente: la conexión, la plantilla de Meta para los mensajes proactivos (META06), la página de reseña por pedido y las 11 decisiones de la evidencia.
