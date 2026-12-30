# OUT03 · Evitar duplicar contacto con correo

Ejecutor: `sonnet-OUT03`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada.

## Resumen

- **Filtro del tema.** `bsc_cart_reminder_allowed` no existía. Se consulta en `bsc_marketing_reminder_allowed()` (único lugar), justo antes de enviar y no al programar, con valor por defecto `true`. Argumentos: `( true, $ref, $channel, $kind )`; los tres primeros son los de ARQUITECTURA §5, el cuarto (motivo) es opcional para quien enganche. Solo un `true` estricto permite; un filtro que lanza excepción o devuelve otra cosa suprime lo comercial (cierra ante duda). Sin gancho (`has_filter` falso) devuelve `true` sin calcular nada: con el chat apagado el correo sale igual que hoy y no hay ni una sentencia SQL del chat.
- **Solo lo comercial.** `bsc_marketing_reminder_kinds()` = `cart`, `repurchase`, `inactive`. Cualquier otro motivo (bienvenida, contraseña, pedido, envío, talleres) devuelve `true` sin consultar el filtro, y esos caminos no llaman a la compuerta (la prueba lo comprueba sobre el código fuente). El cumpleaños no se tocó: es un beneficio anual con cupón, no un recordatorio (OUT07 lo toma).
- **Resultado del envío.** `bsc_marketing_reminder_send( $kind, $email, $send )` consulta la compuerta, ejecuta el envío y reporta con la acción `bsc_cart_reminder_outcome( $ref, $channel, $outcome, $kind )`:
  - `sent`: `wp_mail` aceptó.
  - `failed`: `wp_mail` avisó de error (`wp_mail_failed`), o nunca se llamó a `wp_mail` (plantilla vacía, excepción antes).
  - `ambiguous`: `wp_mail` devolvió falso sin avisar, o hubo excepción después de llamarlo. La excepción se vuelve a lanzar tras reportar (el comportamiento de hoy).
  - `suppressed`: la compuerta lo impide; no se envía ni se reporta.
- **`ReserveContact`** (`Application/Outreach`). Reserva única por motivo, persona y período (`cart:<hmac>:<2026-W51>`), independiente del canal. `reserve( $ref, $channel )`: lee la evidencia, reserva, y **vuelve a leerla con la reserva en la mano**; una baja, compra o incidencia que llegó en medio libera la reserva y gana. Resultados: `reserved` (único que permite contactar), `taken`, `already_sent`, `reconcile`, `withdrawn`, `purchased`, `issue_open`, `no_authorization`, `invalid`. Falta de autorización, valores no booleanos o fallo de lectura de la evidencia o de la base → `no_authorization`. `finish( $ref, $channel, $outcome )`: `sent` consume, `failed` libera, cualquier otra cosa (incluido `ambiguous`) pasa a conciliación y no se libera. `reconcile_stale( 900 )` pasa a conciliación lo que un proceso caído dejó abierto.
- **Almacén.** Sin tabla ni migración: una fila de `bsc_chat_events` por reserva (`kind = contact.<canal>`, `dedupe_key = sha256(motivo|persona|período)` único), estados propios `contact_held|sent|reconcile|released` que ningún procesador toma (solo leen `pending`/`processed`). Se gana con un solo `INSERT … ON DUPLICATE KEY UPDATE`: solo una fila `released` cambia de titular, así que dos procesos tienen un único ganador. Una conciliación no caduca por retención (`expires_at NULL`); se resuelve sola a los 30 días (ver ronda 2). Las demás se purgan a los 90 días. Sin datos personales: clave, canal y token.
- **Compra posterior.** Con el chat, `purchased` bloquea y no deja reserva. Sin el chat, el barrido del tema ahora relee la fila justo antes de enviar y guarda con parches sobre la lectura más reciente (en la ronda 1 la relectura pasaba por la caché de objetos de `get_option` y no veía lo escrito por otro proceso; la ronda 2 lo corrige y lo prueba con un doble que simula esa caché): antes, una conversión que llegara mientras se recorría la lista se perdía al guardar la foto inicial (y el correo salía a quien ya compró).
- **Fila suprimida.** Si el módulo impide el correo, la fila anota `suppressed_at` y no se reintenta pasadas 24 h, para que un recordatorio de la semana anterior no salga por correo después.
- **Inactividad y recompra.** Usan la misma compuerta. Inactividad consulta antes de crear el cupón (si no, quedaría uno huérfano) y reporta `failed` si el cupón no se pudo crear, para no dejar la reserva abierta. El código del cupón y su reversión no cambiaron.

## Archivos

| Archivo | Cambio |
|---|---|
| `emails/bsc-followup-emails.php` | +7 funciones `bsc_marketing_reminder_*` (motivos, clave de persona, período, referencia, compuerta, reporte, envío); recompra e inactividad pasan por la compuerta. |
| `inc/abandoned-cart.php` | `bsc_process_abandoned_carts` usa la compuerta, relee la fila antes de enviar y parcha en vez de reescribir la foto; `bsc_abandoned_cart_find_row` y `bsc_abandoned_cart_patch_row`. |
| `plugins/bsc-chat/src/Application/Outreach/ReserveContact.php` | Nuevo. |
| `plugins/bsc-chat/tests/integration/OUT03.php` | Nuevo. |
| `plugins/bsc-chat/src/Ports/ContactReservations.php` | Nuevo (permitido por la ficha): contrato de la reserva. |
| `plugins/bsc-chat/src/Ports/ContactFacts.php` | Nuevo: contrato de la evidencia (permiso, baja, compra, incidencia). |
| `plugins/bsc-chat/src/Infrastructure/Store/ContactReservations.php` | Nuevo: almacén sobre `bsc_chat_events`. |

No se tocaron `Module.php`, `generated/copy.php`, el tablero, `backlog.json` ni `estado.json`. Finales de línea LF en los siete (0 CR); los dos del tema ya eran LF.

## Pruebas

`OUT03.php`: MySQL desechable, tabla `events` real; la tabla `out03_facts` (condiciones de las personas) es de ensayo y se borra. El tema se carga **real** (`emails/bsc-followup-emails.php` e `inc/abandoned-cart.php`) con dobles de WordPress y de `wp_mail`. Primera ejecución en rojo (`Interface ContactFacts not found`). Corre directa e invertida, y después con procesos hijos.

| Escenario | Qué demuestra |
|---|---|
| normal | Un correo, fila recordada, reserva `contact_sent`; segunda pasada no reenvía; el chat ve `already_sent`; otro período es otra reserva. |
| overlap | Dos titulares solapados: el segundo cede sin robar la reserva ni poder cerrarla; solo una liberación la devuelve. |
| concurrent | Dos procesos reales a la vez (correo+chat, chat+correo, correo+correo, chat+chat; 3 rondas cada uno): un único ganador, una fila, el perdedor cede. |
| purchase | Compra posterior: sin correo ni reserva. Una fila convertida durante el barrido no recibe correo y la conversión sobrevive al guardado. |
| withdrawal | Baja entre programar y enviar: sin correo, sin reserva, fila sin marcar. Baja entre la primera lectura y la reserva: `withdrawn` y reserva liberada. |
| ambiguous | `wp_mail` falso sin aviso y excepción tras enviar → `contact_reconcile`, ni el correo ni el chat reenvían, excepción propagada. Fallo con aviso, excepción antes de `wp_mail` y plantilla vacía → liberada y el reintento sale. |
| blocked | Sin fila de permiso, permiso retirado, valores no booleanos, lectura que falla, incidencia abierta (`issue_open`), referencias y canales mal formados. Cerrada la incidencia, sale. |
| stale | `reconcile_stale` solo toca lo abierto y vencido, deja conciliación sin caducidad; límites 0, 59 y 86401 rechazados. |
| transact | Con un filtro que lo niega todo, `welcome`, `password_reset`, `password_changed`, `order`, `shipping`, `workshop` se envían; `cart`, `repurchase`, `inactive` no. Filtro que lanza o devuelve `'yes'` suprime solo lo comercial. Las funciones transaccionales del tema no usan la compuerta y las comerciales sí. |
| off | Sin gancho: el recordatorio sale como hoy, sin una sentencia del chat; un fallo se reintenta en la pasada siguiente. |
| suppressed | Si el chat ya contactó, el correo cede, anota `suppressed_at` y a las 24 h ni consulta la reserva. |
| residuos | Al final se borran las tablas del prefijo y no queda ninguna. |

Mutaciones comprobadas (restauradas después, cada una hizo fallar la suite): la reserva siempre gana, sin segunda revisión, ambiguo libera, ambiguo tratado como fallo, sin relectura de la fila, filtro no estricto, `settle` sobre un titular ajeno, y titular robado por el perdedor (esta última sobrevivió a la carrera de procesos —el ganador termina antes de que el otro reclame— y por eso se añadió `overlap`).

## Comandos

```
bash tools/chat-test.sh OUT03 OUT02 SALE05 POS01 F03   → Pasaron 5 de 5.
bash tools/chat-test.sh --php -l <los 7 archivos>      → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <5 archivos del módulo>   → sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon <4 archivos de src>  → [OK] No errors
git diff --check -- inc emails                          → limpio
bash tools/chat-test.sh                                 → Pasaron 103 de 107. Fallaron: F01 F09 NEG03 OPS07
```

Suite completa (con agentes en paralelo editando): `NEG03` falla porque falta `Application\Sales\ResendPayLink` (trabajo en curso de otro agente). `F01` y `OPS07` pasaron al repetirlas solas (`OPS07` comprueba ganchos de `Module.php`, que otro trabajo está cambiando). `F09` falla con «Hojas de la pantalla nueva» (CSS de UI, ajeno a este ticket) y además se salta la parte de enlaces simbólicos por Windows. Ninguna toca estos archivos; no las reproduje sobre la base limpia.

PHPCS sobre los dos archivos del tema: `abandoned-cart.php` queda con los mismos 19 avisos que en `HEAD`; `bsc-followup-emails.php` suma 2 avisos `error_log() found` (mismo tipo de los que ya tiene). Sin errores nuevos.

## Criterios

1. **Ganador único y compra posterior.** `concurrent` (12 rondas con procesos reales), `overlap`, `purchase`.
2. **Ambiguo a conciliación, retiro gana, transaccional intacto.** `ambiguous`, `withdrawal`, `transact`.
3. **Camino normal y adverso, sin residuos ni orden.** Pasada directa e invertida, tablas borradas y comprobadas.

## Conexión (la hace el coordinador, no está hecha)

En `Module`, **solo con el módulo encendido**:

```php
$reserve = new ReserveContact( new ContactReservations( $wpdb ), $facts ); // $facts: adaptador de ContactFacts
add_filter( 'bsc_cart_reminder_allowed', static fn( $allowed, $ref, $channel ) => true === $allowed && ReserveContact::RESERVED === $reserve->reserve( $ref, $channel ), 10, 3 );
add_action( 'bsc_cart_reminder_outcome', static fn( $ref, $channel, $outcome ) => $reserve->finish( $ref, $channel, $outcome ), 10, 3 );
// y en el barrido bsc_chat_watchdog: $reserve->reconcile_stale( 900 );
```

- **Adaptador `ContactFacts`** (pendiente, depende de OUT01/OUT02): `authorized` (autorización efectiva del canal), `withdrawn` (`WithdrawConsent`), `purchased` (compra posterior al motivo), `issue_open` (`OnTracking::promotions_suspended`). Todos booleanos estrictos.
- **El canal chat** (OUT04) debe usar la misma referencia: `bsc_marketing_reminder_ref( 'cart', $email )` y `bsc_marketing_reminder_person_key( $email )` del tema, con `function_exists`, y llamar `reserve( $ref, 'whatsapp' )` antes de enviar y `finish( ..., 'sent'|'failed'|'ambiguous' )` después. Con el hilo vinculado la persona se calcula con el mismo HMAC sobre el correo verificado.
- **El módulo debe llamar `reconcile_stale`** desde el watchdog: sin eso una reserva que un proceso caído dejó abierta bloquea el motivo de la semana (mejor que duplicar, pero hay que verlo en el tablero de conciliación).

## No probado

- `bsc_process_repurchase_followup_emails` y `bsc_process_inactivity_followup_emails` completos (necesitan estado de seguimiento, pedidos y cupones de WooCommerce). Se probó la compuerta y que ambas la usan sobre el código fuente; el camino con módulo apagado quedó idéntico salvo el envuelto del envío.
- WordPress, WP-Cron, `wp_mail` y SMTP reales; el `wp_mail_failed` real con `WP_Error`.
- El adaptador `ContactFacts` real y la conexión en `Module` (no existen aún).
- Dos ejecuciones simultáneas del barrido de correo con el módulo apagado: la relectura reduce la ventana pero no la cierra (como hoy, la opción `bsc_abandoned_carts` no tiene bloqueo).

## Riesgos y reversión

- **Cierra ante duda.** Con el módulo encendido y sin fuente de autorización de correo en `ContactFacts`, los recordatorios comerciales por correo se bloquean (es lo que pide la ficha). Hay que entregar ese adaptador antes de encender, o el correo de carrito deja de salir.
- **Ambiguo bloquea el período.** Un `wp_mail` falso sin aviso (p. ej. un plugin SMTP que no dispara `wp_mail_failed`) deja ese motivo y persona en conciliación toda la semana con el módulo encendido. Con el módulo apagado se reintenta como hoy.
- **Ventana mínima.** Entre la compuerta y `wp_mail` una baja puede llegar; la segunda lectura la cubre hasta la reserva, no hasta la salida del SMTP.
- **Inactividad ambigua.** Si `wp_mail` es ambiguo, el código existente elimina el cupón y reintenta (no se cambió con el módulo apagado). Con el módulo encendido la reserva evita el segundo correo, pero el cupón del primero pudo borrarse. Conviene revisarlo en OUT07/OUT04.
- **Reversión.** Quitar las tres funciones de lectura de `bsc_process_abandoned_carts` y las `bsc_marketing_reminder_*` del tema (o restaurar los dos archivos de `HEAD`), y borrar los cinco archivos nuevos del módulo. Sin migraciones; las filas `contact.*` de `bsc_chat_events` son inertes; `reconcile_stale` purga lo cerrado a los 90 días y resuelve las conciliaciones a los 30 (ver ronda 2). Sin ese barrido quedan hasta limpiarlas a mano.

## Ronda 2

Prueba en rojo primero (el puerto aún tenía la firma anterior). `OUT03.php` creció con las pruebas `queue`, `contract`, `midnight`, `weekly`, `cache`, `orphan`, `retention` y `noadapter`. Nuevos dobles: caché de `get_option` con escritura externa, pedidos y cola de seguimientos reales (`bsc_customer_followups` en el MySQL desechable, que se borra al final), cupones.

1. **Cola atascada (alta).** Inactividad y recompra ya no hacen `continue` a secas: `bsc_followup_postpone_suppressed()` aparta el estado con `bsc_followup_postpone_state_retry()` (usa la columna de reintento de la cola, sin tocar `bsc-followup-state.php`). Supresión **permanente** (`withdrawn`, `no_authorization`, `purchased`) → 30 días; **temporal** (reservado por otro canal, incidencia, límite semanal, error) → 1 día. No se marca como enviado (eso mentiría en la meta del pedido). Prueba `queue`: 25 suprimidas más una autorizada, para ambos tipos; en la primera pasada las 25 se apartan y la autorizada queda intacta, en la segunda se procesa (llega a la compuerta, la reserva se toma y se libera porque el cupón no pudo crearse). **Recompra** comparte la misma ruta de código, pero su camino completo no se ejecuta (necesita recomendaciones de productos): solo se comprueba sobre el código fuente que llama al aplazamiento.
2. **Contrato de `ContactFacts` (alta).** `facts( $purpose, $person, $channel, array $subject )`. El sujeto trae `email` normalizado, `user_id`, `origin_at` (UTC; carrito: última actualización; recompra e inactividad: última compra del estado), `origin_order_id` y `aliases`. «Compra posterior» es comprar después de `origin_at`; sin `origin_at` válido, o con alias mal formados, `reserve()` bloquea. El HMAC queda para la clave de reserva. **Persona:** la cuenta si existe (por la del pedido o buscándola por el correo), si no el correo de facturación. **Invitada → registrada:** cambia de clave (`u:<id>` en lugar de `e:<correo>`), así que la reserva por motivo y semana no las reconoce como la misma; lo cubre el límite de 7 días, que busca por todos los alias (incluida la clave de correo anterior). Prueba `contract`.
3. **Período una vez (media).** `bsc_marketing_reminder_decision()` calcula la referencia una vez y devuelve `{allowed, permanent, reason, ref}`; el envío y el reporte reutilizan esa referencia. El reloj es sustituible con el filtro `bsc_marketing_reminder_now` (solo para pruebas). Prueba `midnight`: el reloj cruza el domingo 23:59:58 → lunes mientras se envía; se cierra la reserva de la semana en que se tomó y no aparece otra.
4. **Límite de 7 días móviles (media).** En la segunda comprobación de `ReserveContact`, con la reserva tomada, `recent()` niega si la persona (o un alias) tiene otra reserva comercial `contact_held`, `contact_sent` **o `contact_reconcile`** (decisión mía: pudo haber salido) de cualquier motivo y canal en los últimos 7 días; se guarda la clave de persona en `body_digest` de la fila. Resultado nuevo `weekly_limit`; la reserva propia se libera. Dos motivos simultáneos de una persona pueden negarse entre sí (se pierde un intento, no se duplica; la prueba cubre que el primero conserva la suya). Prueba `weekly`: domingo→lunes, carrito más recompra, bordes de 167 y 169 horas, liberada no cuenta, conciliada sí.
5. **Caché de opciones (media).** `wp_cache_delete( 'bsc_abandoned_carts', 'options' )` antes de releer en `find_row`, `patch_row` y antes del guardado final. Prueba `cache` y la de compra: la caché del doble queda desactualizada tras una escritura externa y sin el borrado fallan. Corregida la afirmación de la ronda 1.
6. **Reservas huérfanas (baja).** En inactividad, cualquier excepción entre la compuerta y el envío (cupón) informa `aborted` antes de relanzar; `finish( …, 'aborted' )` libera. Los demás caminos ya liberaban (`failed`). Prueba `orphan`.
7. **Retención (baja).** `reconcile_stale()` además: resuelve como `contact_sent` las conciliaciones de más de 30 días y deja una fila de rastro (`kind contact.resolved`, estado `contact_audit`, clave `sha256('resolved|…')`, 400 días; `INSERT IGNORE`, idempotente) y purga por lotes de 500 las filas liberadas o enviadas de más de 90 días. El rastro no se purga ahí. Prueba `retention`. Corregido «caducan solas».
8. **Conexión.** Sin cambios en el tema: el filtro solo existe si `Module` lo engancha. Prueba `noadapter`: con la función de conexión que no engancha sin adaptador, el correo de carrito sale, sin una sentencia del chat; con adaptador y sin permiso, queda bloqueado.

El filtro ahora puede devolver un motivo (cadena) para denegar; `true` estricto sigue siendo lo único que permite. Argumentos: `( true, $ref, $channel, $kind, $subject )`. La acción de resultado admite `aborted`.

### Mutaciones de esta ronda (restauradas; cada una hizo fallar la suite)
Sin `wp_cache_delete`; sin aplazar inactividad; límite de 7 días desactivado; referencia recalculada en el reporte; sin `aborted`; sin purga; todo denegado como temporal. La de recompra sin aplazar **no** hace fallar la suite (no se ejecuta su camino completo).

### Verificación
```
bash tools/chat-test.sh OUT03 OUT02 SALE05 POS01 F03   → Pasaron 5 de 5.
bash tools/chat-test.sh OUT03   (5 veces seguidas)     → Pasaron 1 de 1, las cinco.
php -l (los 7 archivos), phpstan (4 archivos de src: OK), phpcs (5 del módulo: sin avisos)
```
PHPCS del tema respecto de `HEAD`: `abandoned-cart.php` sin avisos nuevos; `bsc-followup-emails.php` suma 2 avisos `error_log()` (los de la compuerta y el reporte, del mismo tipo que los que ya tiene el archivo). Los accesos directos a la tabla de cola llevan el mismo `phpcs:disable` acotado que usa `bsc-followup-state.php`. LF en todos (0 CR); `git diff --check` limpio.

### Requisitos para encender (decisión del coordinador)
1. **Adaptador `ContactFacts`** configurado: `Module` engancha el filtro y la acción **solo si existe**. Sin adaptador, el correo sigue exactamente como hoy aunque el chat esté encendido.
2. **«Autorización efectiva» para correo**: definición pendiente de decisión de negocio. Propuesta: autorizado salvo baja, como hoy.
3. **`reconcile_stale` en el watchdog** (reservas abiertas, resolución a 30 días y purga a 90).

Riesgos nuevos: una conciliación bloquea cualquier promoción de esa persona durante 7 días; la primera ejecución de `reconcile_stale` purgará en lotes de 500 por llamada.

## Ronda 3

Prueba en rojo primero (`ReserveContact::ERROR` no existía).

- **A. Fallos técnicos ≠ baja.** `ReserveContact` devuelve ahora `error` (nuevo, temporal) en lugar de `no_authorization` cuando falla la lectura de la evidencia, la evidencia no trae booleanos, falla `claim()` o `recent()`, o falta `origin_at`/hay alias mal formados. `no_authorization` queda solo para «la evidencia dice que no hay permiso». El tema ya trata cualquier motivo fuera de `withdrawn`, `no_authorization` y `purchased` como temporal: aplaza 1 día. Prueba `tech_error`: una recompra vencida con la inactividad a 10 días y `facts()` que lanza una vez no se envía, queda a 1 día (ni a un mes), y al volver la lectura sale, queda enviada y consume la reserva. Una falta de permiso real, en las mismas condiciones, se aparta ≥29 días.
- **B. Recompra en la cola.** Prueba `queue_rep` (permanente y temporal): 25 suprimidas más 1 autorizada con dobles de WooCommerce (pedido con líneas, categorías, catálogo y producto recomendable) que producen recomendaciones reales. Primera pasada: las 25 se apartan (30 días o 1 día) y la autorizada no se toca ni se envía; segunda: se envía, queda `repurchase_sent_at` y la reserva `contact_sent`. Mutaciones comprobadas, ambas hacen fallar la suite: «recompra sin aplazar» y «recompra siempre permanente» (esta última cae en `tech_error`). También cae «error devuelto como `no_authorization`».
- **C. `autoload` de `bsc_abandoned_carts`.** `wp_cache_delete( 'bsc_abandoned_carts', 'options' )` solo invalida la caché individual de la opción. Funciona porque `bsc_abandoned_cart_save_rows()` guarda con `autoload = false`: una opción no autocargada vive en esa clave de caché. Si alguien la cambiara a autocargada (`yes`), WordPress la serviría desde la caché agregada `alloptions` y el borrado dejaría de bastar (habría que invalidar también `alloptions` o usar `wp_load_alloptions( true )`). No se tocó código; no cambiar el autoload sin ajustar `find_row`, `patch_row` y el guardado final. La prueba usa una opción no autocargada, como el sitio.

### Requisitos para encender (añadido)
4. Los adaptadores **nunca informan un fallo técnico como permanente**: una excepción, una lectura incompleta o una base caída deben salir como `error` (o cualquier motivo temporal), nunca como `withdrawn`, `no_authorization` ni `purchased`, o el tema aparta el trabajo un mes y puede perderse el correo.

### Verificación
```
bash tools/chat-test.sh OUT03 OUT02 SALE05 POS01 F03   → Pasaron 5 de 5.
bash tools/chat-test.sh --php -l y PHPCS sobre los archivos del módulo → sin avisos
```

## Integración del coordinador

**Revisión especializada**
- **Ronda 1: CORREGIR.** Hallazgos:
  - la cola se atascaba;
  - el contrato de `ContactFacts` no permitía construir el adaptador;
  - el período se calculaba dos veces;
  - el borde semanal;
  - la caché de opciones;
  - las reservas huérfanas;
  - la retención.
- **Ronda 2: CORREGIR.** Hallazgos:
  - un fallo técnico se trataba como permanente;
  - la recompra no tenía prueba de cola.
- **Ronda 3:** se aplicaron exactamente esas dos correcciones. No queda ningún hallazgo medio ni alto, así que el coordinador cierra sin una nueva ronda.

**Decisiones del coordinador**
- La reserva se hace por motivo, persona y semana.
- Hay además un límite de 7 días móviles entre motivos y canales.
- Las conciliaciones cuentan para ese límite.
- Sin adaptador `ContactFacts`, el filtro no se engancha y el correo funciona como hoy.
- La ficha se amplió con dos puertos y un almacén.

**Requisitos para encender**
- El adaptador `ContactFacts`, que nunca informa un fallo técnico como permanente.
- La definición de autorización de correo. Propuesta: autorizado salvo baja. La decisión es de negocio.
- `reconcile_stale` en el watchdog.
