# NEG04 · Confirmación de contraentrega

Ejecutor: `sonnet-NEG04`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión especializada. Solo dominio y aplicación; **nada conectado** en `Module.php` ni en el tema.

## Resumen

Antes de despachar un pedido contraentrega (método de pago `cod`, con envío) se pide a la clienta que confirme, con una pregunta de dos opciones («Confirmo» / «Necesito cambios», también «1»/«2» o texto claro). Resultado:

- **Confirma** → fila `confirmed`, el pedido queda marcado «listo para despacho», acuse de servicio y nota privada.
- **Sin respuesta en el plazo** (desde que se preguntó) → fila `review` (`no_reply`), marca de revisión en el pedido, aviso interno en el hilo (pasa a espera), aviso al equipo fuera del hilo y nota privada.
- **No se pudo escribirle** dentro del mismo plazo contado desde el pedido (sin hilo vinculado, canal bloqueado, asesora atendiendo) → `review` (`unreachable`). Sin esto un pedido sin canal saldría sin confirmar y en silencio.
- **Pide cambios, duda o quiere cancelar** → `review` (`declined`), acuse «Tu pedido sigue como estaba», aviso al equipo. Quererlo cancelar es una petición a una persona.
- **Guía guardada sin confirmación** → `review` (`dispatched`) con aviso; el despacho no se deshace.
- **Nunca cancela, reembolsa ni cambia el estado de WooCommerce.** No existe un estado ni una función del contrato del libro que lo haga; la prueba lo comprueba sobre el código fuente.
- Es un mensaje de servicio: finalidad `shipping` (la que `ContactPolicy` ya trata como servicio: sin límite semanal de promociones ni persona vinculada), sin lenguaje comercial. Una prueba pasa el `ContactPolicy` real con el límite semanal agotado y da `allowed`.

### Decisiones de diseño

1. **Libro por funciones, no por interfaz.** No podía crear un puerto (solo mis cuatro archivos). `ConfirmCod` recibe un arreglo de nueve funciones nombradas (contrato en el docblock de la clase), como `ChangeAddress` con `vault`. El adaptador de Infrastructure es del coordinador.
2. **Dos relojes.** `reply_by = asked_at + plazo` (espera de la respuesta) y `ask_by = created_at + plazo` (límite para poder preguntar). Un solo plazo configurable (horas, 1 a 168). Sin plazo válido no pregunta ni revisa (`no_window`): falla cerrado y no inventa un valor.
3. **Un punto de entrada idempotente: `handle( order_id )`.** Sirve al evento de pedido nuevo, al evento de guía guardada y al barrido: pregunta, espera o pasa a revisión según la fila. Repetirlo, o correrlo en dos procesos, no duplica pregunta, aviso, marca ni nota (la fila se escribe con una escritura condicional en la misma transacción que el mensaje).
4. **`review` solo se libera por una asesora** (`confirm_by_advisor`). Una confirmación tardía de la clienta sobre un pedido en revisión devuelve `late`, deja un aviso interno una sola vez (motivo `late_confirm`) y no lo libera.
5. **`confirmed → review`** si la clienta cambia de opinión antes del despacho.
6. **Sin acuse del bot con asesora en el hilo**; con hilo resuelto el aviso lo reabre y lo deja en espera (igual que `ChangeAddress`).
7. **Lo que no se entiende no escribe nada**: `reply_text` devuelve `unclear` y quien llama decide (pasar a una asesora con `OpenIssue::hand_off`, como POS02).
8. **Avisos secundarios** (`alert`, `note`) corren después de confirmar la transacción: una falla no deshace la revisión.

## Archivos (todos nuevos; ninguno ajeno tocado)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Domain/Sales/CodConfirmation.php` | 158 | Estados, transiciones, plazos, método `cod`, lectura de la respuesta |
| `plugins/bsc-chat/src/Application/Sales/ConfirmCod.php` | 701 | Preguntar, responder, vencer, revisar, barrer |
| `plugins/bsc-chat/messages/es_CO/cod-confirm.md` | 26 | 11 secciones, marcador `order` |
| `plugins/bsc-chat/tests/integration/NEG04.php` | 984 | Prueba en memoria, 16 escenarios |

No hay diff sobre archivos existentes. (`git status` muestra otros cambios de APP03, OUT04 y el coordinador; no son de esta ficha.)

## Comandos y resultados

```
bash tools/chat-test.sh NEG04 NEG03 POS01 OUT03        → Pasaron 4 de 4.
bash tools/chat-test.sh --php -l <ConfirmCod, CodConfirmation, NEG04>  → sin errores de sintaxis
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <2 src>        → sin errores ni avisos
php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <2 src> → [OK] No errors
git diff --check (plugins/bsc-chat/src, messages, tests)                → sin salida; LF, 0 CR
```

PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). Con el límite de memoria por defecto (128M) PHPStan se cae en el proceso paralelo; con 1G pasa.

**Orden:** la prueba corre en memoria (sin MySQL), la lista directa y la invertida, sin dependencia del orden ni residuos (no escribe archivos ni tablas; cada escenario crea su mundo).

**Mutaciones** (temporales, restauradas con `diff` limpio), todas detectadas:
1. Ignorar el plazo de respuesta (`reply_by`) → falla «En el plazo exacto pasa a revisión».
2. Dejar que la clienta libere una revisión con una confirmación tardía → falla «Confirmación tardía».
3. Ignorar el plazo desde el pedido (`ask_by`) → falla «Cumplido el plazo desde el pedido».
4. Finalidad comercial en la cola → falla «Cola: finalidad de servicio».
5. No marcar «listo para despacho» al confirmar → falla.
6. No mirar si ya se despachó → falla «Guía guardada sin confirmar».

## Criterios de aceptación

| Criterio | Cómo quedó demostrado |
|---|---|
| Confirmar marca el pedido como listo para despacho | `confirm`: botón, texto y asesora → fila `confirmed`, una marca `confirmed`, un acuse, una nota; repetir no duplica; confirmado no vence (400 h después sigue igual) |
| Sin respuesta en el plazo queda para revisión con aviso al equipo | `timeout`: 1 s antes sigue esperando, en el instante exacto pasa a `review/no_reply`; marca, aviso interno, alerta fuera del hilo y nota, una vez; estado de WooCommerce intacto 5 días después; con asesora conserva su hilo; hilo resuelto se reabre |
| Mensaje de servicio, sin promoción | `purpose`, `ask`, `template`: finalidad `shipping` en el canal y en la cola; ninguna sección con lenguaje comercial, enlaces, fechas ni plazos; `GroundingGuard` real sobre las tres secciones de la clienta |
| Nunca cancela | `no_cancel`: ni `ConfirmCod` ni `CodConfirmation` contienen llamadas a un pedido ni a WordPress/WooCommerce; el contrato no tiene función de cancelar; `change`: «quiero cancelar» pasa a revisión y el pedido sigue `processing` |
| Camino adverso | `adverse`: botón de otro pedido, identificador falso, hilo ajeno o inexistente, pedido sin pregunta, argumentos inválidos (8 combinaciones), titularidad cambiada, plazo mal configurado (7 valores), libro incompleto |
| Fallos | `failures`: cola caída al preguntar y al acusar, libro caído, alerta y nota caídas, hilo que cambia (se reintenta) y que no cede (nada a medias), catálogo de textos incompleto |
| Camino sin canal | `unreachable`: sin hilo, canal bloqueado, asesora atendiendo, hilo inexistente |
| Excluidos | `exclusions`: otro método de pago, `COD` en mayúsculas, recogida, sin envío, estados inactivos, sin fecha; no escriben nada |
| Barrido | `sweep`: solo los contraentrega activos, repetir no pregunta, vence solo el que no respondió, un fallo no detiene a los demás, límites 0 y 201 |
| Apagado | `off`: ninguna lectura ni escritura; al encender funciona sin reiniciar |

## Plantilla: entrada para registrarla (la añade el coordinador)

`messages/es_CO/cod-confirm.md` → marcador `['order']`, en dos sitios (no toqué ninguno):

- `tools/build-bsc-chat-copy.cjs`, objeto `sources`: `'messages/es_CO/cod-confirm.md': ['order'],`
- `MarkdownReplies::MARKERS`: `'cod-confirm' => array( 'order' ),`

Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `N4Copy` y lo avisa por consola; con `MARKERS` conectado comprueba que coincida con la plantilla. Los textos de la clienta pasan por el `GroundingGuard`: se evitó «queda» (lo toma por existencias) y «cambio» (lo toma por política), por eso el acuse dice «Tu pedido sigue como estaba».

## Plan de conexión (lo hace el coordinador)

1. **Bandera.** Colgar de `BSC_CHAT_POSTSALE` (la de CON04), apagada por defecto. Apagada no se registra ningún gancho ni corre ningún barrido.
2. **Adaptador `Infrastructure\Store\CodConfirmations`** con las funciones del contrato (docblock de `ConfirmCod`): `order`, `owner`, `row`, `move`, `mark`, `alert`, `note`, `unasked`, `pending`.
   - `order( id )` relee con el CRUD: `method` = `get_payment_method()`, `kind` = misma regla que `Store\Delivery::order()` (`ship` si hay línea de envío que no sea recogida), `created_at` = `get_date_created()->getTimestamp()`, `status`, `number`, y **`dispatched`** (ver 5). Reutilizar `Store\Delivery`/`Store\Tracking` para `kind` y la guía.
   - `owner`: la misma regla de titularidad de `Store\Delivery::owner` (fila del chat y marca privada del pedido coinciden; sin fila, identidad `account` verificada).
   - `row` / `move`: tabla nueva en una migración (p. ej. `019_cod_confirmations`): `order_id` único, `state`, `reason`, `thread_id`, `asked_at`, `origin`, `actor_id`, `updated_at`. `move( expected = null )` es un `INSERT` que falla con la clave única; si no, `UPDATE … WHERE state = expected` con `affected_rows`. Devuelve false si el estado y el motivo ya eran los pedidos. `row( lock = true )` es `SELECT … FOR UPDATE`.
   - `mark`: meta privada del pedido (`_bsc_cod_state` = `confirmed|review`, `_bsc_cod_reason`, `_bsc_cod_at`, `_bsc_cod_origin`) por `$order->update_meta_data()` + `save_meta_data()` (no `update_post_meta`: con HPOS y sincronía apagada no llega; mismo hallazgo de CON04). **No cambia el estado de WooCommerce.**
   - `alert`: aviso al equipo fuera del hilo (correo interno de operaciones o aviso en Pedidos BSC); secundario.
   - `note`: `$order->add_order_note( $text, false )` (nota privada).
   - `unasked( limit, days, due_of )`: pedidos `cod` recientes sin fila (`wc_get_orders` por `payment_method => 'cod'`, `status => array( 'processing', 'on-hold' )`, `date_created` en los últimos `days`), filtrados con `due_of` sobre la lectura de `order()`. `pending( limit, due_of )`: filas `asked` filtradas por `due_of( row )`.
3. **Ganchos del tema** (ya existen):
   - **Pedido nuevo contraentrega:** `woocommerce_order_status_processing` / `woocommerce_order_status_on-hold` (WooCommerce deja el contraentrega en `processing`; ver `inc/analytics/orders.php`) → `ConfirmCod::handle( $order_id )`. Idempotente, así que no importa que dispare más de una vez. El barrido es la red de seguridad.
   - **Guía guardada:** `bsc_order_tracking_saved` (`admin/bsc-orders-page.php:792`) → `ConfirmCod::handle( $order_id )` (cae en `dispatched` si falta la confirmación, deja aviso y no deshace nada).
4. **`Module::periodic()`**: `ConfirmCod::sweep( 50 )` junto a los barridos de CON04. Encargado de: preguntar a quien no pudo recibir la pregunta en el momento, y pasar a revisión lo vencido.
5. **Cómo se detecta el despacho.** El tema no tiene un estado «despachado»: lo que existe es la guía (`_bsc_tracking_code` + `_bsc_tracking_link`, guardada por Pedidos BSC, evento `bsc_order_tracking_saved`). `dispatched` debe ser `true` con guía válida, la misma regla de `OnTracking::guide_key`/`AskAboutDelivery::guide_key` (código normalizado y enlace de una transportadora de `OnTracking::CARRIERS`); leerla con `Store\Tracking::theme_meta()` (CON04), que ya cubre HPOS. `completed` se trata como inactivo.
6. **Dispatcher de respuestas** (en `ProcessTurn` por `after_sales`, como `RecordDeliveryReply`): si el hilo tiene una fila `asked`, pasar el texto a `ConfirmCod::reply_text( order, text, thread )`; el botón a `handle_button( order, wire_id, thread )`; `unclear` → `OpenIssue::hand_off`. El identificador de botón es `rm:cod-{pedido}:{confirm|change}`.
7. **Admin (fuera de esta ficha).** Mostrar en Pedidos BSC un distintivo según `_bsc_cod_state` («Contraentrega por confirmar / confirmada / por revisar») y un botón «Marcar confirmada» que llame a `confirm_by_advisor`. Sin él, bodega no ve la marca. **Esta ficha no impide guardar la guía**; si el negocio quiere bloquear el despacho de una contraentrega sin confirmar, es un cambio en `bsc_save_tracking` (el tema).
8. **`allows`:** `fn( channel, thread, team, purpose )` con la misma compuerta de ventana de canal y permiso de la finalidad que usa POS02, recibiendo `shipping`.
9. **`enqueue`:** `fn( Conversation, ?RichMessage, string $purpose )`, igual que el de POS02 pero con la finalidad como tercer argumento (en POS02 no la lleva). Con `null` es un texto sin botones.
10. **`hours`:** `fn() => (int) get_option( 'bsc_chat_cod_confirm_hours', 24 )` (valor por defecto sujeto a la decisión de negocio).
11. **OPS02:** la tabla nueva lleva `thread_id` y `actor_id`; incluirla en exportación y borrado (como `address_requests`). No contiene datos personales de la clienta más allá del hilo.

## Decisiones de negocio pendientes

1. **Plazo.** La ficha dice «plazo» sin cifra. Propongo 24 h (configurable de 1 a 168 h) y es el mismo plazo para responder y para poder escribirle. Hay que confirmarlo: una contraentrega de despacho el mismo día no tolera 24 h; una de fin de semana, probablemente más.
2. **Horario.** El plazo corre en horas corridas, incluida la noche y el fin de semana. Si negocio prefiere horas hábiles, `reply_by` y `ask_by` son los dos únicos lugares.
3. **Canal.** La pregunta sale por el hilo vinculado al pedido (WhatsApp o Instagram, como POS02) y solo si la ventana y el permiso de la finalidad `shipping` lo permiten. No se escribe por correo ni por teléfono. Si negocio quiere correo como respaldo del canal (OUT03 ya tiene la compuerta del tema), es una ficha aparte.
4. **Finalidad.** Usé `shipping` porque `ContactPolicy` (cerrada) ya la trata como servicio. Si se quiere una finalidad propia (`cod`), hay que añadirla a `ContactPolicy` y a la política de canal (META06).
5. **Qué hace bodega mientras tanto.** Hoy nada impide guardar la guía de una contraentrega sin confirmar (punto 7 del plan). Decidir si se bloquea, se advierte o solo se avisa (lo que hace esta ficha).
6. **Texto.** Los textos de `cod-confirm.md` son una propuesta; para WhatsApp fuera de la ventana de 24 h haría falta además una plantilla aprobada por Meta (META06), que no existe.
7. **Qué es «cancelar».** Hoy «cancelar», «ya no lo quiero» y «necesito cambios» llevan a revisión. Confirmar con negocio que no se espera una cancelación automática (la ficha dice que no).

## Lo que no se pudo probar

- **WordPress, WooCommerce y MySQL reales.** El libro es un doble en memoria que implementa el contrato; el adaptador y la migración no existen. La escritura condicional y las dos conexiones concurrentes quedan sin probar contra una base real (cubierto solo por la idempotencia lógica y la transacción simulada).
- **Concurrencia real** (`proc_open` con dos procesos), a diferencia de NEG03: sin base no tiene sentido.
- **Turno completo** con `ProcessTurn`, `OutboundQueue` y entrega real por canal.
- **Plantilla aprobada de Meta** fuera de ventana.
- **`MarkdownReplies` real**: aún no trae `cod-confirm`; la prueba usa la réplica `N4Copy` hasta que se registre.

## Lo que no funcionó

- Un `python3` lanzado por error (el alias de Windows abre el REPL de VS Code) dejó colgado un comando de shell en segundo plano; con él no corrieron dos `sed` y los repetí con `Edit`. No mató ni afectó a ningún `php`.
- Primera pasada de la prueba: 4 fallos de mi propia prueba o del texto, no del código: (1) el barrido no devuelve las filas `asked` que aún no vencen (esperaba `pending`); (2) `GroundingGuard` rechazó «queda listo» (`stock`) y «ningún cambio» (`policy`): reescribí los textos; (3) mi regex de «sin llamadas que cancelen» confundía `$this->threads->save()` con `$order->save()`; (4) `Conversation::resolve()` recibe solo la fecha.
- PHPCS dio un error de docblock sin descripción corto (corregido). PHPStan se cae con 128 MB; pasa con `--memory-limit=1G`.
- Quité varias aserciones débiles (`|| true`) que había dejado al escribir la prueba y las sustituí por los resultados exactos.

## Riesgo y reversión

- **Riesgo bajo-medio.** No escribe nada en el pedido salvo una meta privada y una nota; no cancela ni reembolsa. El riesgo real es operativo: sin el distintivo en Pedidos BSC (punto 7), bodega podría despachar sin mirar la marca. Y los falsos positivos de `unreachable` si el plazo es corto para clientas sin chat vinculado: casi todas las contraentregas de la web no tienen hilo, así que **sin hilo vinculado todo pedido contraentrega pasará a revisión tras el plazo**. Es lo previsto («sin respuesta → revisión»), pero el equipo recibirá muchos avisos si el chat aún no vincula pedidos web; conviene medirlo en demo antes de encender.
- **Reversión:** borrar los cuatro archivos y esta evidencia. Nada está conectado.

## Integración del coordinador

Esta ficha va en modo rápido y solo local: la verificó el coordinador, sin revisor independiente, aunque la ficha pide una revisión especializada. Esa revisión queda pendiente antes de producción.

La plantilla `cod-confirm` quedó registrada en el script de copias y en `MARKERS`.

**Pendiente**
- Conexión: el adaptador, la migración, los ganchos y `periodic`.
- Decisiones de Operaciones:
  - plazo de confirmación (24 h propuestas);
  - cómo se marca en bodega un pedido sin confirmar;
  - el volumen de avisos al equipo por pedidos sin hilo.
