# POS02 · Confirmar recepción y resolver novedades

Ejecutor: `sonnet-POS02`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada.

## Resumen

- **`AskAboutDelivery`.** Una sola pregunta por pedido, de por vida, con tres respuestas rápidas cerradas («Todo bien», «No llegó», «Tuve una novedad»; `RichMessage` de CX01, 20 caracteres como máximo). Solo si hay un **plazo verificable**: guía válida (`OnTracking::code` y `OnTracking::carrier`), la marca `_bsc_tracking_saved_at` y un tiempo estimado de esa transportadora que la tienda configuró (1 a 30 días). La fecha se calcula, nunca se dice a la clienta ni se inventa. Solo si el canal lo permite en ese momento (ventana y permiso): lo decide un cierre que conecta `Module`. Si no lo permite no escribe nada y sigue siendo la primera pregunta. Con una asesora atendiendo el hilo espera (`held`). Con la entrega confirmada o un caso abierto no pregunta (`settled`). El mensaje solo lleva el número del pedido: ni guía, ni transportadora, ni dirección.
- **`RecordDeliveryReply`.**
  - «Todo bien» guarda en el pedido la confirmación con **origen** (`customer_chat` o `advisor`) y **fecha** (`_bsc_chat_delivery_confirmed_at`, `_bsc_chat_delivery_origin`). Es lo único que declara la entrega.
  - «No llegó» y «Tuve una novedad» abren un caso. Una asesora puede precisar `missing_item` o `damaged`.
  - **El silencio no es entrega:** ni el barrido ni el tiempo escriben nada; no hay segunda pregunta.
  - **Si la transportadora discrepa prevalece la revisión:** «entregado» más un «No llegó» deja el caso abierto y anotado; «no entregado» más un «Todo bien» no confirma y abre un caso `carrier_mismatch`; con un caso abierto, «Todo bien» no confirma ni lo cierra. Lo que dice la transportadora entra por un cierre; sin dato no hay discrepancia.
  - **Versión distinta:** el botón lleva pedido y guía con la que se preguntó. Si la guía cambió después, un «Todo bien» es `stale` (no confirma un envío distinto); una novedad siempre se acepta. Una carrera con el hilo se relee y se repite.
  - **Titularidad:** la respuesta debe llegar por el hilo con titularidad del pedido y por el hilo de la pregunta. Una respuesta ajena no escribe nada.
- **`OpenIssue`.** Un caso por pedido y motivo (`not_arrived`, `missing_item`, `damaged`, `incident`, `carrier_mismatch`, `address_change`). Deja el hilo en «Por revisar» con motivo `delivery_issue` (`Transfer::request_from_turn`; si estaba resuelto lo reabre antes; con una asesora el responsable es ella y el estado no cambia). Nota interna con pedido (vínculo privado de administración), motivo, responsable, origen y «entrega sin confirmar», una referencia de auditoría `delivery_issue` y una nota en el pedido. **No escribe a la clienta.**
- **Pausa de promociones sin duplicar la regla.** El caso marca el pedido con `_bsc_chat_case_open` a través de `Tracking::open_case` (la misma marca que lee `OnTracking::promotions_suspended()` de POS01, que sigue siendo la única regla y vale aunque el interruptor del aviso esté apagado). La marca se escribe antes que el resto: si algo cae después, las promociones quedan en pausa y el reintento completa el caso. Cerrar el caso (POS04) es `Tracking::close_case`.
- **Cambio de dirección.** `OpenIssue::request_address()` solo registra la novedad `address_change`: exige validación de bodega, la nota dice «La dirección del pedido no se cambió» y la prueba comprueba que no se escribe ninguna clave de dirección. Quien crea la solicitud desde la clienta es NEG03 (`ChangeAddress`, que usa el mismo código `address_change`); aquí no se duplica ni se toca.
- **Cuatro estados separados.** Se reutiliza `OnTracking::stages()`: cobro, preparación, despacho y entrega siguen siendo estados distintos. Entrega `confirmed` solo con la marca de confirmación.
- **Idempotencia.** Una fila `order.delivery` por pedido en `bsc_chat_events` (`asked` → `received`/`issue`, con actualización condicional; nunca de `issue` a `received`) y una fila `order.delivery.case` por pedido y motivo. Las dos con una sola sentencia y una ficha propia en `result_ref` (el patrón de POS01, sin interbloqueo). Respuesta repetida, dos procesos y hilo cambiado producen un solo efecto. Una repetición de «Todo bien» **repara** la marca del pedido si el primer intento cayó entre el commit y esa escritura.
- **Configuración.** Cada clase recibe un cierre `$enabled` que se lee en cada llamada; apagado, `handle`, `record`, `open`, `request_address` y `sweep` no hacen ni una sentencia. Sin tiempo estimado configurado no hay plazo y no se pregunta.

## Archivos

Todos son nuevos. No hay diff sobre archivos existentes (`git diff` de los archivos del tema no cambia por POS02).

| Archivo | Líneas | Qué hace |
|---|---|---|
| `plugins/bsc-chat/src/Application/AfterSales/AskAboutDelivery.php` | 323 | `handle`, `sweep`, `deadline`, `guide_key`, `question`, `sections`. |
| `plugins/bsc-chat/src/Application/AfterSales/RecordDeliveryReply.php` | 330 | `handle` (botón) y `record` (clienta o asesora). |
| `plugins/bsc-chat/src/Application/AfterSales/OpenIssue.php` | 280 | `open`, `join` (dentro de una transacción), `request_address`. |
| `plugins/bsc-chat/messages/es_CO/delivery.md` | 12 | Secciones `ask`, `received`, `issue`, `suggestion`. |
| `plugins/bsc-chat/tests/integration/POS02.php` | 1169 | Suite con MySQL desechable. |
| `plugins/bsc-chat/src/Ports/DeliveryLedger.php` | 137 | **Puerto nuevo** (autorizado por la ficha: «si necesitas un puerto nuevo, créalo»). |
| `plugins/bsc-chat/src/Infrastructure/Store/Delivery.php` | 364 | **Adaptador nuevo del puerto. No está en la lista de archivos propios de la ficha**; se creó porque un puerto sin adaptador no se puede probar con almacenes reales ni conectar. Pedir al coordinador que lo ratifique, como hizo con `TrackingLedger` en POS01. |

No se tocaron `Module.php`, `generated/copy.php`, el tablero, `backlog.json`, `estado.json`, `MarkdownReplies`, `Tracking.php`, `OnTracking.php`, ni `ChangeAddress`/`OrderTool`/`ResendPayLink` de NEG03.

**Decisiones de diseño**
- `Delivery` (adaptador) **compone** `Tracking` de POS01 para leer el pedido, la titularidad y la marca de caso, en vez de copiarlos. Lo único repetido es la regla de titularidad (`owner()`), porque en `OnTracking` es privada; sigue la misma regla y la prueba la ejercita con siete casos de rechazo. Candidato a unificarse más adelante en `Tracking`.
- `OpenIssue` recibe un `Transfer` real (IN02) en lugar de reimplementar la espera.
- La conexión de la pregunta enriquecida: `AskAboutDelivery` entrega el mensaje de texto equivalente (`RichMessage::to_text()`, con «Opciones: …») y llama a `$enqueue( Conversation, RichMessage )`. **Ningún puerto actual lleva el `RichMessage` hasta el envío**; quien conecte debe persistirlo con el trabajo `message.send` y codificarlo con `InteractiveCodec`. Mientras no exista, la clienta recibe el texto con las opciones listadas y lo que escriba entra por el flujo normal (no se interpreta como respuesta rápida).

## Marcadores de `delivery.md` (para registrar)

Solo `order` (`#` + número del pedido). **Ya están registrados**: `MarkdownReplies::MARKERS['delivery'] = ['order']` y `tools/build-bsc-chat-copy.cjs` declara `'messages/es_CO/delivery.md': ['order']`; la prueba lo comprueba. No hay que cambiar ninguno. Solo falta regenerar `generated/copy.php` (`node tools/build-bsc-chat-copy.cjs`). Las tres secciones de la clienta pasan por el `GroundingGuard` real y no llevan cifras, fechas ni plazos.

## Pruebas

`tests/integration/POS02.php`: MySQL desechable, tablas reales (`identities`, `threads`, `messages`, `reads`, `changes`, `events`, `jobs`, `orders`), `ChatStore`, `ReplyQueue`, `UnitOfWork`, `AuditStore`, `Transfer`, `Tracking`, `Delivery`, `MarkdownReplies`, `GroundingGuard` y `OnTracking` reales; WordPress y WooCommerce son dobles. Corre directo, invertido y luego con procesos hijos (dos conexiones).

| Escenario | Qué demuestra |
|---|---|
| `normal` | Una pregunta `Pending` con su trabajo y fila `asked`, tres botones válidos, sin guía ni transportadora ni palabras de entrega; «Todo bien» confirma con fecha y origen, solo escribe esas dos claves, el despacho sigue separado, repetir es duplicado y ya no se pregunta. |
| `deadline` | 14 casos sin escritura: sin tiempo configurado, transportadora ajena, tiempo 0 o 99, guía sin fecha, enlace no autorizado, código vacío, un segundo antes del plazo, recogida, taller, pendiente de pago, cancelado; pedido inexistente. Plazo exacto = guía + días. |
| `channel` | Canal cerrado: cero escrituras y sin mensaje; luego abierto: se pregunta (sigue siendo la primera). Asesora atendiendo: `held`. |
| `repeat` | Segunda llamada, guía corregida y barrido: una pregunta, un trabajo, una fila. |
| `sweep` | El barrido pregunta; con 60 días de silencio no vuelve a preguntar, la entrega sigue `unconfirmed`, no hay caso ni pausa y el pedido no recibe ninguna escritura. |
| `advisor` | Validaciones de origen y detalle; sin pregunta previa la clienta no confirma; la asesora confirma con origen `advisor`, sin mensaje a la clienta. |
| `issue` | Novedad: hilo «Por revisar» (`delivery_issue`), nota con motivo, responsable, origen, «sin confirmar» y vínculo privado; un caso, una auditoría, marca `incident`, pausa verdadera con el aviso de guía apagado, no confirma, una sola respuesta a la clienta; repetir es duplicado; «Todo bien» después es `case_open`. «No llegó» es otro motivo. Producto dañado por asesora con hilo en `human`: sigue con ella, el bot calla y el responsable queda en el caso. Un hilo resuelto se reabre. |
| `carrier` | Entregado + «No llegó»: caso, discrepancia anotada, sin confirmar, sin cerrarse. No entregado + «Todo bien»: caso `carrier_mismatch`, sin confirmar. Dato desconocido o coincidente: manda la clienta. |
| `address` | Solicitud registrada, dirección y claves del pedido intactas salvo la marca de caso, nota que exige a bodega, sin mensaje a la clienta, pausa, repetir sin duplicar, el bot no pregunta con el caso abierto; sin titularidad, hilo ajeno y pedido inexistente no abren nada. |
| `ownership` | Siete rechazos (sin marcas ni fila, marcas sin fila, fila sin marcas, marca de otro hilo, pago en revisión, cliente distinto, cuenta sin verificar): cero escrituras, cero mensajes, ni siquiera el número del pedido, y tampoco se acepta una respuesta. Cuenta verificada del cliente y hilo vinculado: sí. Un botón por otro hilo, de otro pedido o inventado no vale. |
| `pause` | Caso abierto por una asesora: pausa con el aviso apagado, el bot no pregunta, cerrar la marca la levanta. |
| `off` | Apagado: cero sentencias, cero mensajes, cero marcas; límites 0 y 201 del barrido rechazados; encendido funciona. |
| `versions` | Guía cambiada después de preguntar: «Todo bien» `stale` sin escrituras, novedad aceptada, asesora confirma. Carreras con el hilo al preguntar y al responder: un efecto; si no cede, `DomainException` sin fila, mensaje ni trabajo y el siguiente intento funciona. |
| `repair` | Fila confirmada sin marca en el pedido: la repetición la repara sin otro mensaje. Transiciones `asked → received/issue`, nunca `issue → received`. |
| plantilla | Cuatro secciones, solo `order`, `MARKERS`/generador ya la declaran, `GroundingGuard` real aprobado, sin cifras ni palabras de entrega, tres botones cerrados. |
| concurrencia | 4 rondas × 3 carreras de dos procesos: una pregunta y un duplicado; una confirmación y un duplicado; un caso y un duplicado (una fila, una nota, una auditoría, una respuesta, hilo en «Por revisar»). |
| residuos | Al final se borran las tablas del prefijo y se comprueba que no queda ninguna. |

**Mutaciones comprobadas** (el código se restauró, comparado byte a byte): preguntar sin la fila única, ignorar la versión de la guía, confirmar con la transportadora en «no entregado», ignorar la marca de hilo en la titularidad, no marcar el pedido en el caso y confirmar con un caso abierto. Cada una hizo fallar la suite.

**Orden de trabajo.** Honestidad sobre el «rojo primero»: el puerto, el adaptador y las tres clases se escribieron antes de la primera ejecución de la suite; no hay una ejecución en rojo previa a la implementación. Lo que sí hay son las seis mutaciones anteriores, que demuestran que la suite falla cuando falta la conducta, y cinco fallos reales de la propia suite al ponerla a punto (un `preg_match_all` mal comparado, el texto de las opciones contra la lista de palabras, el contador de preguntas compartido entre escenarios, el barrido que sí pregunta a otros pedidos que vencen con el tiempo y los clientes repetidos entre la pasada directa y la invertida).

## Comandos

```
bash tools/chat-test.sh POS02 POS01 F03         → Pasaron 3 de 3 (3 corridas seguidas).
bash tools/chat-test.sh POS02 POS01 F03 SALE05 IN02 IA14 CX01   → Pasaron 7 de 7 (2 corridas).
bash tools/chat-test.sh --php -l <los seis PHP>  → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <5 PHP de src>   → sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse --memory-limit=1G -c phpstan.neon <5 PHP de src>   → [OK] No errors
```

Finales de línea: 0 caracteres CR en los siete archivos. `phpcs` no se pasó sobre `POS02.php` (los archivos de prueba no se comprueban con la norma de producción, igual que POS01); sí `php -l`.

Una corrida intermedia de `POS02 POS01 F03 SALE05 IN02 IA14 CX01` mostró `POS01` fallando una vez; la salida quedó cortada y no se reprodujo en seis corridas posteriores (solo, en el trío y en la serie de siete). Probable contención de la base compartida con otros ejecutores en paralelo; POS01 documenta su propio riesgo teórico de interbloqueo. Queda anotado, no resuelto.

Suite completa (`bash tools/chat-test.sh`): **Pasaron 109 de 109**, con POS02 incluida y sin fallos ajenos en el momento de la corrida.

## Criterios de aceptación

- **Con plazo verificable y canal permitido una sola pregunta. Recibido guarda origen y fecha. Producto faltante pasa a Por revisar con vínculo privado.** `normal`, `deadline`, `channel`, `repeat`, `issue`, concurrencia.
- **Silencio no equivale a entrega. Si la transportadora discrepa prevalece la revisión. Cambio de dirección requiere validación de bodega.** `sweep`, `carrier`, `address`.
- **Camino normal y adverso con datos sintéticos, sin residuos ni dependencia del orden.** Pasada directa e invertida, procesos hijos y comprobación final de tablas.

## Límites, riesgos y reversión

- **Sin tiempo estimado no se pregunta.** La tienda no tiene hoy una tabla de tiempos por transportadora: `$transit_days` devuelve `null` hasta que Operaciones la defina (y confirme los dominios de `OnTracking::CARRIERS`). Es la falla cerrada elegida, no un olvido.
- **El plazo parte de la guía guardada, no de la salida física** (una guía no demuestra salida). Operaciones debe elegir un tiempo estimado que lo asuma.
- **La clienta que escribe «no me llegó» sin pulsar el botón no abre el caso por esta vía**; entra por el flujo normal del bot o de la asesora. Solo el botón y la asesora registran.
- **La pregunta solo es interactiva cuando el canal lleve el `RichMessage`** (ver «Decisiones de diseño»). Hasta entonces los botones son texto.
- **Confirmación y caso posterior.** Si la clienta confirma y después denuncia una novedad, el caso se abre y la marca de confirmación **no se borra** (es un hecho con fecha y origen); la pausa de promociones la gobierna el caso. POS04 decide si al cerrar se revalida.
- **Un motivo nuevo en un pedido con caso abierto** crea otro caso (otra nota y otra auditoría); el mismo motivo repetido no. Un caso cerrado por POS04 no se reabre solo por repetir el mismo motivo (la fila de ese motivo ya existe): POS04 debe decidir si borra o marca la fila al cerrar.
- **La repetición repara la confirmación con la hora de la reparación**, no la del primer intento, si este cayó entre el commit y la escritura del pedido.
- **Titularidad rechazada no deja huella:** un pedido sin titular se vuelve a leer en cada barrido (acotado por el máximo de lecturas por pasada, 300). Si molesta, hace falta una huella terminal como la de POS01.
- **El barrido mira filas del chat de los últimos 45 días** con pago verificado y sin revisión; un pedido más viejo o sin fila del chat no se pregunta por barrido (sí por `handle`).
- **Un error de `mark_case` o del pedido** deja las promociones en pausa (lado seguro) y el reintento completa el caso.
- **Reversión.** Borrar los siete archivos. Sin migración, opción ni cambio en archivos existentes; las filas `order.delivery` y `order.delivery.case` de `bsc_chat_events` son inertes y las limpia la retención (400 días), y las marcas `_bsc_chat_delivery_*` y `_bsc_chat_case_open` de un pedido son inocuas sin oyentes. Con la bandera apagada (por defecto) no hay ningún efecto en el sitio, salvo que `promotions_suspended()` de POS01 siga leyendo la marca de los casos ya abiertos, que es lo que debe hacer.

## Pruebas sin ejecutar

- Envío real por WhatsApp o Meta con botones interactivos (OUT/META); aquí el mensaje queda `Pending` con su trabajo y el `RichMessage` llega al cierre `$enqueue`.
- `Module` real: la ventana de 24 horas y el permiso `order_updates` como cierre `$allows` (se prueba con un cierre; no con `WindowStatus` ni `ConsentStore`).
- WordPress y WooCommerce reales (`get_meta`/`save` del CRUD, `add_order_note`, vínculo de administración).
- Cualquier dato real de transportadora: `$carrier` es un cierre sin implementación hoy.
- Revisión de NEG03 (`ChangeAddress`) combinada con `OpenIssue::request_address`: ver el plan de conexión.

## Plan de conexión (para el coordinador; no se editó `Module.php`)

1. **Opciones del módulo** (todas apagadas o vacías por defecto):
   - `bsc_chat_delivery_follow_up` (`'1'` la enciende) que alimenta `$enabled` de las tres clases;
   - `bsc_chat_delivery_transit_days`, mapa `clave de transportadora → días` (1 a 30), p. ej. `{"servientrega":4}`; sin ella no hay plazo.
2. **Construcción** (con `$db`, `$work`, `$store`, `$audit`, `$clock`, `$queue`, `$copy`, `$transfer`, `$tracking` ya existentes en `Module`):
   ```php
   $delivery = new Delivery( $db, $work, $tracking );
   $enabled  = static fn(): bool => '1' === get_option( 'bsc_chat_delivery_follow_up' );
   $issue    = new OpenIssue( $delivery, $transfer, $store, $work, $audit, $clock, $enabled, static fn( int $id ): string => /* vínculo de administración del pedido, p. ej. $order->get_edit_order_url() */ '' );
   $ask      = new AskAboutDelivery(
       $delivery, $store, $work, $copy, $clock,
       static fn( Conversation $thread, RichMessage $question ) => /* persistir el $question con el trabajo del hilo ya encolado */ $queue->enqueue_bot( $thread ),
       $enabled,
       static fn( string $channel, string $thread_id, int $team_id ): bool => /* WindowStatus::for_thread()['can_send'] === 'text' && ConsentStore::latest( scope, 'order_updates' )?->allows( $channel, 'order_updates' ) */ false,
       static fn( string $carrier ): ?int => /* lectura del mapa de la opción 1 */ null
   );
   $reply    = new RecordDeliveryReply( $delivery, $issue, $store, $work, $copy, $clock, static fn( Conversation $t ) => $queue->enqueue_bot( $t ), $enabled, static fn( array $order ): ?string => null );
   ```
3. **Barrido.** `$ask->sweep()` en `Module::periodic()` junto a `OnPaid` y `OnTracking`. Idempotente y acotado.
4. **Respuesta del botón.** Cuando el canal reciba una respuesta rápida con identificador `rm:dlv-{pedido}-{huella}:{clave}`, extraer el pedido del identificador y llamar a `$reply->handle( $order_id, $wire_id, $thread_id )`. El hilo sale del evento recibido, nunca del identificador.
   **Texto libre:** si el hilo tiene una pregunta de entrega abierta (fila `asked`), llamar a `$reply->reply_text( $order_id, $text, $thread_id )` antes del bot. Devuelve `not_asked` (no es una respuesta; sigue el flujo normal) o actúa: «1/2/3» y expresiones claras se registran; cualquier otra cosa devuelve `handoff` y pasa a una asesora. El pedido sale de la fila de pregunta del hilo (hoy sin índice por hilo: el conector puede leerlo de la fila `order.delivery` con el `thread_id`).
5. **Asesora.** Un botón del panel puede llamar a `$reply->record( $order_id, 'ok'|'missing'|'issue', 'advisor', $thread_id, $agent_id, $detail )`.
6. **NEG03 (coordinación).**
   - `ChangeAddress` llama a `OpenIssue::request_address( $order_id, 'customer_chat' )` tras crear su solicitud: así se suspenden las promociones (marca `_bsc_chat_case_open`, la que lee `OnTracking::promotions_suspended()`), el hilo pasa a «Por revisar» y bodega queda como validadora. POS02 no toca la dirección ni `ChangeAddress`.
   - Las notas se deduplican por la fila de caso (`order.delivery.case`, una por pedido y motivo `address_change`): una segunda llamada, de NEG03 o de una asesora, devuelve `duplicate` y no escribe otra nota interna, otra auditoría ni otra nota del pedido.
   - El motivo del hilo es el de la primera causa: si el hilo ya está en «Por revisar» (p. ej. `address_change` puesto por NEG03), `OpenIssue` no vuelve a traspasar y conserva ese motivo; si POS02 lo abrió primero, queda `delivery_issue`. El motivo del caso sí se guarda aparte en la marca del pedido y en la fila.
   - **`bsc_chat_delivery_transit_days` es requisito para encender la pregunta de entrega:** sin tiempo estimado por transportadora no hay plazo y `AskAboutDelivery` no pregunta (falla cerrada). La bandera `bsc_chat_delivery_follow_up` no basta por sí sola. `request_address` y el registro de novedades no dependen de ese mapa.
7. **Promociones y reseñas.** Siguen consultando `OnTracking::promotions_suspended( $order_id )` (POS01). POS04 cierra con `Tracking::close_case`.
8. **Plantilla.** `node tools/build-bsc-chat-copy.cjs` para regenerar `generated/copy.php` con `delivery.md`; sin cambios en `MARKERS` ni en `sources`.
9. **Datos de la transportadora (`$carrier`).** Mientras no exista una fuente, devolver `null`: no hay discrepancia y manda la clienta.

## Ronda 2

Ajustes pedidos tras el APTO. `POS02`, `POS01` y `F03`: Pasaron 3 de 3; PHPCS, PHPStan y `php -l` limpios; 0 CR.

1. **Respuesta sin botones (media).**
   - La pregunta ahora numera las opciones en el texto: `1. Todo bien`, `2. No llegó`, `3. Tuve una novedad` (`AskAboutDelivery::body`, sustituye la línea «Opciones: …»).
   - `RecordDeliveryReply::interpret()` acepta «1/2/3» y expresiones claras: «todo bien», «ya me llegó» (todo bien), «no llegó», «no me ha llegado», «aún no me llegó» (no llegó), «llegó roto/dañado» (novedad, motivo `damaged`), «llegó incompleto», «faltó …» (novedad, motivo `missing_item`), «tuve una novedad». Ignora mayúsculas, acentos y puntuación. Una frase con una novedad («ya llegó pero faltó») gana a la de «todo bien». La confirmación solo sale de un «todo bien» o «ya me llegó» exactos, así que nunca se confirma por defecto.
   - `RecordDeliveryReply::reply_text()` usa eso solo si la fila del hilo está en `asked`. Lo que no se entiende (`gracias`, `ok`, `sí`, vacío, `llegó pero no me gustó`, una pregunta…) devuelve `handoff`: `OpenIssue::hand_off()` deja el hilo en «Por revisar» con una nota interna, sin abrir un caso, sin pausar promociones, sin tocar la entrega ni la fila. Repetir no escribe otra nota.
   - Prueba `freetext`: 17 expresiones claras y 17 que no se interpretan; 8 efectos extremo a extremo (confirmar, `not_arrived`, `incident`, `damaged`, `missing_item`); 6 textos sin sentido; sin pregunta, otro hilo, ya respondida y apagado.
   - Límite: «no me llegó el sérum» (frase larga con un producto) no es una expresión clara y pasa a una asesora; es el lado seguro.
2. **Nota con el estado real (baja).** `OpenIssue` lee `DeliveryLedger::confirmation()` (método nuevo del puerto y del adaptador, solo lectura) y escribe «Entrega: confirmada por la clienta el 2026-12-19T12:00:00Z» (o «por una asesora») o «Entrega: sin confirmar», tanto en la nota interna del hilo como en la del pedido. Probado en los dos estados.
3. **Mutación de `RecordDeliveryReply.php:224` (baja).** Nuevo caso en `address`: `request_address` sin pregunta previa y luego «Todo bien» de una asesora devuelve `case_open` (dos veces), sin confirmar y con pausa. Comprobado: quitar solo `$order['case_open'] ||` hace fallar ese caso («La asesora no puede confirmar con un caso abierto»); quitar toda la condición también hace fallar `issue`.
4. **Plan de conexión.** Punto 6 reescrito con la coordinación con NEG03 y el requisito de `bsc_chat_delivery_transit_days`; punto 4 con el texto libre.

Archivos de la ronda: `AskAboutDelivery.php`, `RecordDeliveryReply.php`, `OpenIssue.php`, `Ports/DeliveryLedger.php`, `Infrastructure/Store/Delivery.php`, `POS02.php`. En mitad de la ronda `TrackingLedger`/`Tracking` de NEG03 estuvieron un rato a medias (faltaban tres métodos) y rompieron POS01/POS02 y una corrida de la suite completa; se resolvió solo al terminar NEG03. Suite completa: ver abajo.

Suite completa de la ronda 2 (`bash tools/chat-test.sh`): **Pasaron 109 de 109**.

## Integración del coordinador

**Revisión estándar:** APTO, con dos hallazgos medios y tres bajos. El coordinador pidió una ronda corta antes de integrar, y se aplicaron exactamente:
- opciones numeradas y respuesta libre clara; lo que no se entiende pasa a una asesora y nunca confirma la entrega;
- la nota refleja la confirmación real;
- prueba nueva para la mutación de la línea 224;
- coordinación con NEG03 documentada.

**Ficha ampliada** con `Ports/DeliveryLedger.php` y `Infrastructure/Store/Delivery.php`, con autorización del coordinador.

**Pendiente de conexión** (requisitos para encender):
- `bsc_chat_delivery_transit_days`;
- `$allows` (ventana y consentimiento);
- regenerar `generated/copy.php`;
- conectar el hook del botón o del texto libre;
- integrar con NEG03.
