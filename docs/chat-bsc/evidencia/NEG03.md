# NEG03 · Autoservicio del pedido

Ejecutor: `sonnet-NEG03`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada: queda para revisión especializada (identidad, datos personales y cobro).

## Resumen

Tres piezas detrás del interruptor del módulo (apagado por defecto, se lee en cada llamada) y un archivo de textos:

- **`OrderTool`** (lectura, forma de ítem de IA14, `kind = 'order'`). Sin argumentos. Con cuenta verificada lista hasta 3 pedidos de esa clienta (el más reciente primero) con cobro, preparación, despacho y entrega por separado (`OnTracking::stages`). Sin verificar devuelve siempre el mismo ítem `l1` (texto `login` y enlace de verificación de SALE06): con y sin pedidos es idéntico (`===`) y no lee ni lista ningún pedido. Cada pedido se revalida contra la clienta (`customer_id`): si la lectura trae uno ajeno, se descarta.
- **`ChangeAddress`**. Antes del despacho guarda una solicitud para el equipo, pasa el hilo a espera con motivo `address_change` (bot o resuelto; en espera o con asesora conserva su estado), deja un aviso interno y una nota privada en el pedido. Ni el aviso ni la nota llevan la dirección. **Nunca modifica el pedido de WooCommerce** (la prueba comprueba que no se llama a `save()` ni cambia ningún dato). Después del despacho (guía válida, estado `shipped`/`completed` o entrega confirmada), pedidos cancelados, reembolsados, de recogida o sin envío: no se admite y se explica. La dirección va cifrada con la fila como contexto y vence a los 30 días.
- **`ResendPayLink`**. Entrega el enlace de cobro de un pedido `pending`/`failed` de esa clienta. No escribe nada.
- **`messages/es_CO/order-status.md`**: 30 secciones, marcadores `order`, `tracking`, `url`. Las secciones para la clienta pasan por el `GroundingGuard` real (la prueba lo ejecuta sección por sección) y no prometen fechas. Cuatro secciones internas (`team_note*`, `order_note`) nunca llevan dirección ni enlaces.

### Decisiones

1. **Enlace de cobro: el del pedido, no `PrepareLink`/`ShareLink`.** Esas piezas son previas al pedido: exigen una asesora dueña del hilo, `LinkRules` revalida la cotización y cada preparación crea un enlace nuevo con secreto (dos peticiones serían dos enlaces vivos). `get_checkout_payment_url()` lo fija la llave del pedido: pedirlo no crea nada y repetir devuelve siempre el mismo. Por eso `ResendPayLink` es idempotente sin persistir nada y dos procesos dan la misma respuesta.
2. **Elegibilidad de cobro.** Solo `pending`/`failed`, sin fecha de pago, sin transacción aprobada (`_bsc_wompi_approved_id`), sin `_bsc_payment_review_required` (ambos de `PaidLedger::order`) y con `needs_payment()` (`OrderStore::payable`). Una transacción aprobada con el estado aún pendiente da «cobro confirmado o en verificación», no un enlace: evita cobrar dos veces.
3. **No se marca `requires_review`** (`PaidLedger::review`) al pedir cambio de dirección: `OnTracking::owner()` rechaza pedidos con revisión y silenciaría el aviso de guía hasta que alguien la limpie, y bodega aún no consulta ese indicador (ARQUITECTURA §7). El aviso a bodega es el aviso interno del hilo y la nota privada del pedido. Si el coordinador prefiere la marca, es una línea en `annotate()`.
4. **Entrega del mensaje.** `ChangeAddress` y `ResendPayLink` devuelven `message` (texto aprobado) y no añaden un mensaje al hilo; lo envía quien llama como respuesta del turno, igual que `TakeSpecialOrder`.
5. **Un solo archivo de textos con secciones**, como `points.md`.
6. **Almacén de solicitudes por funciones** (`save`, `for_thread`, `purge`), como `TakeSpecialOrder`; el adaptador de Infrastructure y la migración no son de esta ficha (ver conexión).
7. Duplicados pequeños (extracción de secciones, `escalate`, validación de URL) en vez de un helper compartido: no podía crear archivos fuera de los cinco propios.

## Archivos (todos nuevos; ninguno ajeno tocado)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Application/Assistant/Tools/OrderTool.php` | 320 | Herramienta de lectura |
| `plugins/bsc-chat/src/Application/Sales/ChangeAddress.php` | 496 | Solicitud de cambio de dirección |
| `plugins/bsc-chat/src/Application/Sales/ResendPayLink.php` | 346 | Reenvío del enlace de cobro |
| `plugins/bsc-chat/messages/es_CO/order-status.md` | 67 | Textos, 30 secciones |
| `plugins/bsc-chat/tests/integration/NEG03.php` | 1461 | Prueba con MySQL desechable |

(`messages/es_CO/delivery.md` y otros cambios en `git status` son de otras fichas.)

## Comandos y resultados

```
bash tools/chat-test.sh NEG03 POS01 SALE05 F03   → Pasaron 4 de 4.
bash tools/chat-test.sh                          → Pasaron 109 de 109.
bash tools/chat-test.sh --php -l <3 src + test>  → sin errores de sintaxis
phpcs --standard=phpcs.xml.dist <3 src>          → sin errores ni avisos
phpstan analyse -c phpstan.neon <3 src>          → [OK] No errors
grep -c $'\r' <5 archivos>                        → 0 (LF); git diff --check sin salida
```

PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`).

**Orden:** la prueba se escribió primero y falló (`Class OrderTool not found`). Después se implementó. Mutaciones temporales (restauradas), cada una detectada:

1. `OrderTool` sin la segunda barrera de clienta → «solo queda el suyo».
2. `ChangeAddress` sin la regla de despacho → «con guía válida» aceptaba la solicitud.
3. `ResendPayLink` sin la transacción aprobada → enviaba enlace.
4. Identidad `>= 0` en `ResendPayLink` → **sobrevivió** la primera vez; se añadió el caso (pedido de invitada con cliente 0 e identidades inválidas) y ahora se detecta.
5. `ChangeAddress` sin `duplicate` → duplicaba aviso y nota.

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Clienta verificada ve el estado de su pedido | `tool_verified` (texto exacto desde plantilla), `tool_stages` (12 combinaciones: cobro, preparación, despacho y entrega independientes; `shipped`/`completed` sin guía no son despacho ni entrega; guía de dominio ajeno no cuenta; recogida, sin envío, cancelado, reembolsado, fallido) |
| Sin verificar: acceso de verificación y nada del pedido | `tool_unverified`: `===` con y sin pedido, cero lecturas de pedido, cero escrituras, verificación futura y 6 enlaces de acceso inválidos; `tool_code`: hilo vinculado por código es visitante |
| Pedido despachado no admite cambio de dirección | `change_after`: guía válida, `shipped`, `completed`, entrega confirmada → `dispatched`, sin escrituras ni cambio de hilo; cancelado, reembolsado, recogida, sin envío |
| Pedido de otra clienta | `other_customer`: lectura manipulada descartada; ajeno, inexistente e invitada dan respuestas idénticas, sin leer el enlace |
| Solicitud antes del despacho | `change_before`, `change_threads`: cifrada (la dirección no está en claro), retención 30 días y purga, aviso interno y nota sin dirección, pedido intacto, repetición = duplicado, otra dirección = actualiza; hilo resuelto/humano/otro equipo |
| Reenvío | `resend_pending`, `resend_refused` (9 estados, enlace no leído), `resend_repeat` (5 peticiones, cero escrituras, revalida el estado) |
| Dos procesos (`proc_open`, dos conexiones) | `n3_concurrent`: 5 rondas con la misma dirección (1 solicitud + 1 duplicado, una fila, un aviso); 3 con direcciones distintas (creada + actualizada, una fila, dos avisos); 3 de reenvío (respuestas idénticas, sin escrituras) |
| Módulo apagado | `off`: sin lecturas de pedido, identidad, enlace ni plantilla y sin una sola sentencia; al encender funciona sin reiniciar |
| Sin residuos ni dependencia del orden | Lista directa e invertida, tablas con prefijo propio, `DROP` al final y comprobación de que no queda ninguna |
| `GroundingGuard` y sin fechas | `n3_template` ejecuta el guardia real sobre cada sección y una regex de promesas de fecha/entrega |

Fallos cubiertos: almacén caído (nada a medias: sin fila, sin cambio de hilo, sin aviso, sin nota), catálogo incompleto, lectura de pedidos caída, enlace de cobro inválido o que lanza, identidad que lanza, hilo que cambia entre lectura y escritura (se relee), argumentos ajenos a la herramienta, direcciones con marcado, enlaces, correos, controles, marcadores `{{`/`[[` o fuera de largo.

## Marcadores para el coordinador

`messages/es_CO/order-status.md` → `['order', 'tracking', 'url']`, en dos sitios:

- `tools/build-bsc-chat-copy.cjs`, objeto `sources`: `'messages/es_CO/order-status.md': ['order', 'tracking', 'url'],`
- `MarkdownReplies::MARKERS`: `'order-status' => array( 'order', 'tracking', 'url' ),`

Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `N3Mirror` (como NEG05/NEG06) y lo avisa; con `MARKERS` conectado usa el `MarkdownReplies` real sin cambios.

## Lo que no se pudo probar

- **WordPress y WooCommerce reales.** `wc_get_order`, `get_checkout_payment_url`, `needs_payment` y `wc_get_orders` son dobles. `Tracking` y `WooPaid` son los adaptadores reales sobre esos dobles.
- **`LinkThreads::recognise` real.** La identidad se lee de la fila real de `identities` con la misma regla de `Tracking::account` (verificada y no futura); el «vínculo solo por código» se modela como identidad sin verificar. La regla de fondo la cubre CX04.
- **Adaptador y migración del almacén de solicitudes.** El almacén de la prueba (`N3Vault`) define el contrato; no existe aún en Infrastructure.
- **Turno completo** con `ComposeReply` y `GroundingGuard` sobre la salida de la herramienta (ver conexión).
- **Carrera real contra un despacho concurrente**: si bodega despacha entre la lectura del pedido y el commit de la solicitud, la solicitud queda pendiente y el equipo la revisa (es una solicitud, no una aplicación).

## Plan de conexión (lo hace el coordinador)

1. **Textos:** registrar `order-status` (arriba) y regenerar `generated/copy.php`.
2. **Migración y adaptador** `Infrastructure\Store\AddressRequests` con las cuatro funciones `save`, `for_thread( thread, limit, now )` (solo vigentes), `purge( now, limit ): list<order_id>` y `resolve( id, thread ): order_id|0` (borra la fila y devuelve su pedido; contrato en el docblock de `ChangeAddress`). Tabla propuesta (la de la prueba): `bsc_chat_address_requests (id, order_fp BINARY(32) UNIQUE, order_id, thread_id, customer_id, address_fp BINARY(32), cipher MEDIUMBLOB, created_at, expires_at, KEY by_thread, KEY by_expiry)`. `cipher` = `Encryption::encrypt( json {address}, 'address_request:' . id )`; huellas con `Encryption::fingerprint`. `save` inserta y, ante el error 1062 de `one_per_order`, bloquea la fila (`FOR UPDATE`) y compara huellas: igual = `duplicate`, otra = `updated`. Colgar `ChangeAddress::purge()` de `Module::periodic()` (la purga también retira la marca de bodega y deja la nota de vencida). Falta, como en NEG06, incluirla en exportación y borrado de OPS02.
3. **`ToolRegistry`** (hoy tres herramientas): añadir `OrderTool` como parámetro del constructor, `OrderTool::NAME => array()` en `ARGS` y la rama en el `match` de `run()`. Sin argumentos, el modelo no puede pasar identidad. Referencias `t{n}o1..o3`, `t{n}l1`, `t{n}n1`.
4. **IA14:** igual que `points` en NEG05, aceptar `order` solo en `[[kb:REF]]` (`ComposeReply.php` y `GroundingGuard::valid_marker`), para que el texto del ítem sea lo que cita el redactor. Mientras no se haga, no registrar la herramienta en producción.
5. **Montaje por turno** (la clienta depende del hilo):
   - `customer`: `fn() => $link_threads->recognise( $thread )`; para `ChangeAddress`/`ResendPayLink`, `fn( string $t ) => $link_threads->recognise( $t )`.
   - `orders`: `wc_get_orders( array( 'customer_id' => $c, 'limit' => 10, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids' ) )`.
   - `ledger`: `Infrastructure\Store\Tracking`; `paid`: `WooPaid`.
   - `payable`: `fn( int $id ) => $order_store->payable( $id )` (`WooOrders`).
   - `pay_url`: `fn( int $id ) => wc_get_order( $id )?->get_checkout_payment_url()`.
   - `access`: URL HTTPS de la verificación de SALE06 (`/verificar-chat/`), solo como destino de verificación.
   - `enabled`: la bandera del módulo.
6. **Despachador de intenciones:** solicitud de cambio de dirección → `ChangeAddress::handle`; «no me llegó el enlace de pago» → `ResendPayLink::handle`. Quien llama envía `message` como respuesta; con `status = 'refused'` y `reason = 'unverified'` adjunta `access`. POS02 (`OpenIssue`) puede abrir el caso sobre `Tracking::open_case` sin cruzarse con esta solicitud.
7. **Pantalla de equipo:** `ChangeAddress::requests_for_thread( $thread, $team )` devuelve la dirección descifrada solo a quien ya tiene acceso al hilo; falta la vista (ADM).

## Riesgo y reversión

- **Riesgo medio (identidad, datos personales y cobro).**
  - Conexión de `customer`: si se cableara a algo distinto de `recognise()`, se revelarían pedidos a una persona no verificada. Las tres piezas fallan cerrado (solo entero ≥ 1) y la prueba lo fija, también frente a pedidos de invitada (cliente 0).
  - La URL de cobro lleva la llave del pedido (portadora): solo sale a la titular verificada y no se registra.
  - La dirección es dato personal: cifrada, 30 días de retención, no se copia a notas, avisos ni respuestas. La retención es un valor a confirmar con negocio.
  - `unavailable` y `busy` pasan a una asesora sin revelar detalle.
- **Estados personalizados** (`preparing`, `shipped`, `abono-pendiente`): `ResendPayLink` trata los desconocidos como cerrados (sin enlace) y `ChangeAddress` como cerrados; revisar la lista si el tema añade estados.
- **Reversión:** borrar los cinco archivos y esta evidencia. Nada está conectado: sin cambios en `ToolRegistry`/`Module` no pasa nada. Sin interruptor encendido no hay lecturas ni escrituras; no hay migración aplicada (la tabla propuesta aún no existe).

## Incidente durante la ejecución

Para liberar un proceso de prueba colgado se ejecutó `Get-Process php | Stop-Process -Force`, que termina **todos** los procesos `php` del equipo, no solo el de esta ficha. Si POS02 u otro ejecutor tenía una suite en curso en ese momento, pudo cortarse y conviene repetirla. El contenedor MySQL de pruebas siguió activo.

## Ronda 2 · cobro en curso y aviso a bodega

Revisión especializada: «CORREGIR». La identidad y las fugas estaban bien; había dos huecos de severidad media-alta y uno bajo.

### Qué cambió

| Archivo | Cambio |
|---|---|
| `inc/payments/wompi-security.php` (tema) | +10 líneas en `bsc_wompi_reconcile_transaction`, antes del `save()` que ya existía: con `PENDING` (y pedido sin pagar ni aprobado) escribe `_bsc_wompi_pending_id` y `_bsc_wompi_pending_at`; con cualquier otro resultado (`APPROVED`, `DECLINED`, `VOIDED`, `ERROR`) las borra. Sin llamadas nuevas, sin guardados nuevos, sin dependencia del chat. |
| `src/Ports/PaidLedger.php`, `src/Infrastructure/Store/WooPaid.php` | `payment_in_progress( order ): int` devuelve el instante del `PENDING` o 0 (id o instante ausentes o inválidos = 0). |
| `src/Ports/TrackingLedger.php`, `src/Infrastructure/Store/Tracking.php` | `mark_address_change( order, at, request )`, `clear_address_change( order )`, `address_change( order )`. Meta `_bsc_address_change_pending` = `instante|solicitud`; la dirección nunca se escribe. |
| `src/Application/Sales/ResendPayLink.php` | Tras las reglas de pago/cierre, con un cobro en curso: ≤ 24 h responde `link_paying` (el texto de SALE04, `reason = paying`) sin leer el enlace; > 24 h pasa el hilo a una asesora (`payment_pending`, un aviso interno una sola vez) y responde `link_paying_stale` (`reason = review`). Constructor: dos parámetros nuevos, `UnitOfWork` y `Clock`. |
| `src/Application/Sales/ChangeAddress.php` | `annotate()` escribe la marca (creación y actualización) y la nota solo la primera vez; `for_thread` recibe `now` y filtra `expires_at`; `purge()` retira la marca y deja `order_note_expired`; nuevo `resolve_request( thread, team, request )` borra la solicitud, retira la marca y deja `order_note_resolved`. El almacén tiene ahora cuatro funciones. |
| `messages/es_CO/order-status.md` | Secciones nuevas: `link_paying`, `link_paying_stale`, `team_note_paying`, `order_note_resolved`, `order_note_expired`; `order_note` = «Cambio de dirección solicitado por chat; ver conversación.» |
| `admin/bsc-orders-page.php` (tema) | Aviso visible «Cambio de dirección pendiente: revisa el chat antes de despachar» con los pedidos marcados de la vista; `bsc_save_tracking` con la marca y una guía no vacía responde `address_change_pending` y **no guarda** hasta recibir `address_validated=1`; al confirmar borra la marca, deja la nota «Ya validé la dirección: {persona} confirmó…(solicitud N)» y dispara `do_action( 'bsc_address_change_validated', order, request )` (el chat cierra la solicitud). Sin la marca no cambia nada. |
| `js/bsc-admin-orders.js` (tema; fuera de la lista, mínimo imprescindible) | Ante `address_change_pending` pide la confirmación («¿Ya validaste la dirección?») y reenvía con `address_validated=1`; texto en `bscOrders.strings.addressConfirm`. |
| `tests/integration/SALE05.php` | El doble `Sale05Stale` delega el método nuevo del puerto. Nada más. |
| `tests/integration/NEG03.php` | Escenarios nuevos (`resend_paying`, `address_mark`, `expiry_window`, `orders_screen`, `wompi_flow`) y ampliados (`change_before`, plantilla). |

### Decisiones

- **Un cobro en curso se espera, no se reemplaza** (mismo criterio de `BindOrder::PAYING`: un PSE o Nequi abierto no deja señal en el sitio y otro enlace podría acabar en doble cobro). El texto es el de SALE04 tal cual; la prueba lo compara con la constante de `WooOrders`.
- **24 h**: justo 86 400 s sigue esperando; 86 401 s pasa a una asesora. Es un valor a confirmar con negocio (`ResendPayLink::STALE_SECONDS`).
- **Mismo mecanismo para la marca de pago con o sin chat**: el tema la escribe siempre (no hay bandera en el tema). Es lectura para el chat; el flujo de pago no la consulta.
- **La guía no se guarda sin validar**, pero solo cuando hay código de guía: vaciar la guía no es despachar. Solo el literal `1` confirma.
- **Resolver = borrar la solicitud** (minimiza el dato personal); otra solicitud sobre el mismo pedido vuelve a marcar.
- **`order_note` y el guardia**: el texto fijado por el equipo contiene «Cambio», que `GroundingGuard` rechaza como política. Es una nota privada del pedido que no sale hacia la clienta, así que la prueba exige el texto exacto en lugar de pasarlo por el guardia. El resto de secciones, incluidas las nuevas notas, sí lo pasan.
- **Oráculo de tiempo (bajo, aceptado)**: la respuesta de `ResendPayLink`/`ChangeAddress` tarda distinto si el pedido existe y es de la clienta que si no. Solo la titular verificada llega a esa lectura, el resto recibe la misma respuesta y el mismo número de lecturas, y no hay forma de enumerar pedidos ajenos sin una cuenta verificada. No se mitiga con esperas artificiales.
- **Enlace de cobro (H5)**: el enlace de pago exige iniciar sesión cuando el pedido tiene `customer_id` (WooCommerce no deja pagar un pedido de cuenta a otra sesión). La clienta debe tener la sesión de su cuenta abierta; para invitadas la llave del pedido basta, pero `ResendPayLink` no sirve pedidos de invitada.

### Verificación

- **Rojo primero, solo en parte.** Se editaron primero el doble de la prueba, el contrato del almacén y las expectativas (marca, nota, vencimiento), pero no se ejecutó una corrida roja completa antes de escribir el código. En su lugar, las seis mutaciones de abajo demuestran que cada escenario nuevo falla cuando se rompe la regla que cubre.
- `bash tools/chat-test.sh NEG03 SALE05 SALE04 POS01 F03` → **Pasaron 5 de 5**.
- Suite completa (`bash tools/chat-test.sh`) → **Pasaron 109 de 109**.
- `--php -l` sobre todos los PHP tocados y la prueba: sin errores de sintaxis.
- PHPCS (`phpcs.xml.dist`): las seis clases de `src` y `wompi-security.php` sin hallazgos; `admin/bsc-orders-page.php` queda con los mismos 56 errores de antes y **un aviso más** (59 vs 58), el `error_log()` del aviso de fallo del chat, igual que el que ya existe para `bsc_order_tracking_saved` (justificado: un fallo del chat no debe romper el despacho). PHPStan (1 GB de memoria) sin errores en las seis clases.
- LF (0 CR) en todos los archivos tocados.
- Mutaciones, cada una detectada y restaurada: borde de 24 h (`<=` → `<`), sin comprobación de cobro en curso, marca del pedido equivocada, la purga/atención no retira la marca, el tema no limpia la marca con `DECLINED`, la guía se guarda sin confirmar.

### Qué prueba cada escenario nuevo

- `resend_paying`: reciente y borde de 24 h → `link_paying` sin leer el enlace ni escribir; > 24 h → asesora, aviso único, hilo `waiting/payment_pending`; repetir no repite; con asesora activa no se toca el hilo; resuelto se reabre; pagado gana a la marca; marcas incompletas no cuentan; sin verificar no se revela.
- `address_mark` y `change_before`: la marca = `instante|solicitud`, sin la dirección; la nota dice «ver conversación»; atender (otro hilo, equipo ajeno, id inexistente → no); repetir no escribe; apagado no marca; marcas dañadas se ignoran.
- `expiry_window`: un segundo antes sigue vigente; al vencer deja de listarse aunque la fila exista; la purga borra la fila, retira la marca y deja la nota de vencida.
- `orders_screen` (carga el `bsc-orders-page.php` real con los dobles de WordPress): sin marca no hay aviso y la guía se guarda como siempre; con marca aviso con el pedido, guía no guardada ni estado cambiado hasta `address_validated=1`; el literal es estricto; vaciar la guía pasa; al confirmar se guarda, se retira la marca, queda la nota con la persona y la solicitud, y se dispara la acción una vez; marca ilegible no bloquea.
- `wompi_flow` (carga el `wompi-security.php` real): `PENDING` solo marca (estado, notas, guardados y eventos como antes); repetido no escribe; `DECLINED`, `ERROR`, `VOIDED` y `APPROVED` la quitan y el resultado de cada uno es el de siempre (incluida la nota de pago verificado); un `PENDING` tardío con el pedido pagado no marca; ninguna otra marca nueva; el archivo no menciona el módulo del chat.

### Lo que sigue sin probarse

- WordPress y WooCommerce reales (los dobles son los de la ronda 1, ampliados); el hook real `bsc_address_change_validated` aún no tiene oyente.
- La pantalla real de Pedidos BSC: el aviso se muestra encima de la tabla (`class-bsc-orders-table.php` no se tocó, así que la fila no lleva distintivo propio) y el diálogo de confirmación del JS no se probó en un navegador (solo `node --check`).
- Una marca `_bsc_wompi_pending_*` huérfana (un `PENDING` sin resultado posterior) deja el cobro «en curso» hasta que lo resuelva Wompi; tras 24 h el caso pasa a una asesora, no se reenvía el enlace.

### Plan de conexión (añadido)

1. Registrar `order-status` en `MarkdownReplies::MARKERS` y en `tools/build-bsc-chat-copy.cjs`; regenerar `generated/copy.php`.
2. `OrderTool` en `ToolRegistry` (ver punto 3 de arriba).
3. Migración `address_requests` y adaptador `AddressRequests` con las cuatro funciones; OPS02: incluirla en exportación y borrado.
4. `Module::periodic()` → `ChangeAddress::purge()`.
5. Oyente de `bsc_address_change_validated` → `ChangeAddress::resolve_request( thread, team, request )` (la solicitud conoce su hilo; el adaptador puede resolverlo por `id`), y el botón «atendida» de la bandeja → `resolve_request`.
6. Montar `ResendPayLink` con `store`, `work`, `clock` además de lo anterior.

### Riesgo y reversión (ronda 2)

- **Riesgo bajo-medio.** El único cambio en el flujo de pago son dos metas en un `save()` ya existente; la guía de despacho solo se bloquea si existe la marca del chat.
- **Reversión:** quitar el bloque de 10 líneas de `wompi-security.php`, el bloque de `bsc_ajax_save_tracking`, las dos funciones y el aviso de `bsc-orders-page.php`, el cambio de `bsc-admin-orders.js` y los métodos nuevos de los puertos; las metas `_bsc_wompi_pending_*` y `_bsc_address_change_pending` que queden en pedidos son inertes.

## Ronda 3

1. **Marca de cobro en curso** (`inc/payments/wompi-security.php`): un resultado que no es `PENDING` solo borra `_bsc_wompi_pending_id` y `_bsc_wompi_pending_at` si el id coincide con el de la marca, o si la acción es aprobar o registrar el pago. Un `PENDING` de otra transacción cambia el id pero conserva `_bsc_wompi_pending_at` (el reloj de 24 h cuenta desde el primer `PENDING` sin resolver). Pruebas (`wompi_flow`): B `PENDING` y luego `DECLINED`/`ERROR`/`VOIDED` tardío de A → la marca de B sigue con el instante original; A `PENDING` y `DECLINED` de B → la de A sigue; una aprobación la quita.
2. **Cambio de estado a «enviado»** (`admin/bsc-orders-page.php`): la comprobación de la guía pasó a `bsc_orders_address_gate()`, compartida. Individual (`bsc_update_order_status`): sin `address_validated=1` responde `address_change_pending` y no cambia el estado; con él borra la marca, deja la nota «Ya validé la dirección…» y dispara `bsc_address_change_validated`. En lote: los pedidos marcados se omiten sin tocarlos, el resto cambia, y la redirección lleva `bsc_bulk_address_skipped=ids` que muestra el aviso «Quedaron sin cambiar: #…». Otros estados y pedidos sin marca no cambian. Pruebas en `orders_screen` (estado con/sin marca, `0` no confirma, cancelar conserva la marca, lote mixto, lote sin marca, aviso).
3. **JS** (`js/bsc-admin-orders.js`): en la guía y en el cambio de estado, la confirmación reenvía con `address_validated=1` y el `.always()` de la primera petición no reactiva los campos; solo lo hace la segunda. `node --check` ok; no probado en navegador.

Verificación: `bash tools/chat-test.sh NEG03 SALE05 SALE04 POS01 F03` → 5 de 5; `--php -l` y `node --check` sin errores; LF. Mutaciones detectadas y restauradas: borrar con cualquier id, reiniciar el reloj, lote sin omitir, estado individual sin puerta. PHPCS: `wompi-security.php` limpio; `bsc-orders-page.php` sin errores nuevos (56), con dos avisos nuevos de nonce por leer `$_GET['bsc_bulk_address_skipped']` en la plantilla (mismo patrón de solo lectura que `bsc_bulk_updated`, que ya los genera; el `phpcs:disable` no surte efecto tras `?>`).

## Integración del coordinador

**Revisión especializada en tres rondas**
- **Ronda 1: CORREGIR.** Hallazgos:
  - Riesgo de doble cobro al reenviar el enlace con un pago Wompi en curso.
  - Bodega no veía la solicitud de cambio de dirección.
- **Ronda 2: CORREGIR.** Hallazgos:
  - Un evento de otra transacción borraba la marca de pago en curso.
  - El paso a `shipped` sin guía, individual o en lote, no consultaba la marca.
  - El JS reactivaba los campos antes de tiempo.
- **Ronda 3:** se aplicaron exactamente esas correcciones. No queda ningún hallazgo medio ni alto, así que el coordinador cierra sin otra ronda.

**Ficha ampliada** con autorización del coordinador:
- `PaidLedger`, `WooPaid` y `inc/payments/wompi-security.php`. El cambio es mínimo: solo la meta de pago en curso. El flujo de pago con el chat apagado no cambia.
- `TrackingLedger` y `Tracking`.
- `admin/bsc-orders-page.php` y `js/bsc-admin-orders.js`: aviso y confirmación, que solo aparecen si existe la marca.
- `tests/integration/SALE05.php`, por el doble del puerto.

**Sin probar:** el diálogo de confirmación en un navegador con la marca puesta, porque exigiría escribir en un pedido real.

**Pendiente de conexión:**
- Marcadores y `ToolRegistry`.
- Migración y adaptador de `address_requests`.
- OPS02.
- `purge()` en `periodic()`.
- Oyente de `bsc_address_change_validated`.
- Regenerar `generated/copy.php`.
