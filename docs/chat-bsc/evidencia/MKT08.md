# Evidencia MKT08 · Secuencias de dos pasos

Ejecutor: `sonnet-MKT08`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin `python`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. No se editó ningún archivo existente; reversión: borrar los 4 archivos.

## Qué hace

Un mensaje, una espera y como máximo un segundo intento: nunca más de dos. Cada mensaje es un trabajo de la agenda de OUT02, así que permiso, baja, incidencia, horario y tope semanal se reaplican al vencer (`ContactPolicy`). Esta ficha añade la cuenta, la espera y las paradas.

**`Sequence` (dominio, puro)**
- `MAX_MESSAGES = 2`; espera configurable entre 24 h y 14 días (por omisión 3 días); `second_due( primer_envío )`; `may_send( enviados )`.
- Hechos de entrada: `purchased_at` (?int), `replied_at` (?int), `opted_out` (bool), `open_issue` (bool). `valid()` los comprueba; `stop_reason( hechos, desde )` devuelve `opted_out`, `open_issue`, `purchased` o `replied`. Baja y reclamo valen siempre (estado actual). Compra y respuesta cuentan solo si son **posteriores** al punto de referencia: el inicio de la secuencia para el primero; el envío del primero para el segundo. Quien compró ayer puede recibir hoy el primero.

**`AdvanceSequence`**
- `start( scope, {id, thread_id, purpose cart|replenish|review, due_at} )`: agenda el primero con clave estable; iniciar dos veces devuelve lo mismo; mismo id con otro hilo o propósito es `conflict`.
- `before_send( scope, id )` → `send` (con `step` y `job_id`) · `wait` · `stopped` (con motivo) · `done` · `in_flight` (hay un envío sin cerrar) · `none` · `error` (fuente de hechos caída o fuera de contrato: ni envía ni detiene). Relee los hechos, detiene si corresponde (cancelando los trabajos pendientes) y pasa por `ScheduleFollowup::due`. Un trabajo `blocked` por la agenda termina la secuencia (en OUT02 es definitivo): no hay segundo intento tras un bloqueo.
- `finished( scope, id, outcome )`: `sent` y `ambiguous` cuentan como enviado y no se repiten; `failed` y `aborted` devuelven la reserva y el mismo paso podrá reintentarse. Tras el primero agenda el segundo para `primer_envío + espera`, movido al horario 9–19 de Bogotá con `Campaign::window_start` (como MKT07). Primero queda constancia del envío y después se agenda el segundo: si la agenda falla, `before_send` repara el trabajo perdido sin duplicar.
- `stop( scope, id, reason )`: parada inmediata por aviso externo (respuesta, baja, compra, reclamo) sin esperar al vencimiento; conserva el primer motivo.
- Los trabajos usan `job_id( secuencia, paso )` y clave `sequence:<id>:<paso>`; el propósito es el de la ficha de origen (`cart`, `replenish`, `review`; no servicio).
- Estado de la secuencia **fuera** de esta clase: `$load( scope, id )` y `$save( scope, fila )` se inyectan, y corren dentro de la transacción de la agenda. No hay puerto nuevo (ver decisiones).

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/Sequence.php` | 95 |
| `plugins/bsc-chat/src/Application/Outreach/AdvanceSequence.php` | 361 |
| `plugins/bsc-chat/tests/integration/MKT08.php` | 637 |
| `plugins/bsc-chat/messages/es_CO/sequence-second.md` | 6 |

Dependencias de solo lectura: `ScheduleFollowup`, `FollowupStore`, `ContactPolicy`, `Clock`, `Campaign::window_start()`, `OperationRejected`. MKT07 produce el primer hecho/trabajo; esta ficha toma el relevo desde allí.

## Prueba

`tests/integration/MKT08.php`: dobles en memoria (agenda con estado de secuencias y reversión conjunta, reloj fijo, hechos); sin MySQL ni red. 10 escenarios en orden normal y en inverso:
sin respuesta (el segundo sale exactamente tras la espera, un segundo antes no, nunca un tercero ni en 50 días, solo dos trabajos) · una respuesta entre ambos cancela el segundo y no se reanuda aunque el hecho desaparezca · parada inmediata por aviso externo (motivo conservado, secuencia inexistente, motivo desconocido, baja antes del primero) · compra, baja y reclamo detienen; compra/respuesta anteriores al inicio no cuentan; comprar antes del primero lo detiene · la política de contacto al vencer corta (baja o tope semanal, sin reintentos) · envío fallido se reintenta, ambiguo cuenta · fuente caída o hechos inválidos (5 formas) no envían ni detienen y se recupera · el segundo respeta el horario (18:30 se queda; 21:30 pasa a las 9:00 del día siguiente y a las 21:30 no sale) · el segundo perdido se repara sin duplicar · entradas inválidas, inicio repetido, conflicto y aislamiento por equipo.

**Fallos inyectados: 13 de 13 detectados.** La propia suite copia los 2 archivos de producción a un directorio temporal, aplica cada mutación (comprueba que su texto aparece exactamente una vez), lanza un proceso hijo con `MKT08_SRC` y exige que falle; borra siempre el directorio y comprueba que no quedan residuos:
cabe un tercer mensaje · la respuesta no detiene · la compra no detiene · la baja no detiene · el reclamo no detiene · lo anterior al inicio también detiene · no hay espera entre ambos · el segundo ignora el horario · detener no cancela el trabajo · el envío no queda reservado · el envío ambiguo se repite · no se repara el segundo perdido · un bloqueo de la agenda no termina.
Comprobado a mano que fallan por la causa correcta, no por sintaxis: «sin espera» → «el segundo queda agendado tras la espera»; «envío no reservado» → «con un envío sin cerrar no sale otro».

## Comandos y resultados

```
bash tools/chat-test.sh MKT05 MKT08 OUT05 MKT07 MKT10         → Pasaron 5 de 5.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT08.php
  → MKT08 OK (10 escenarios en dos órdenes, 13 fallos inyectados detectados)
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <Sequence, AdvanceSequence, InterestList, NotifyInterested>  → exit 0, sin hallazgos
bash tools/chat-test.sh --php -l <Sequence, AdvanceSequence, MKT08>  → sin errores
```
PHPCS no cubre `tests/` (excluido). Se aplicó `phpcbf` a los dos archivos de MKT08 (solo alineación de `=`).

## Plan de conexión (no ejecutado)

1. **Estado.** Decidir dónde vive: una tabla `bsc_chat_sequences` con puerto propio (`SequenceStore`, `load/save`, cifrada y bajo el mismo bloqueo `followups`), o reutilizar `RestockStore` (exige `identity_id` y `product_id`; no encaja). Las funciones `$load` y `$save` de `AdvanceSequence` se construyen sobre ese puerto.
2. **Lector de hechos** `facts( scope, thread_id )` en el tema: `purchased_at` (último pago confirmado, SALE05/`PaidLedger`), `replied_at` (`threads.last_inbound_at`), `opted_out` (consentimiento retirado) y `open_issue` (reclamo abierto, como en `RequestRating`). Las mismas fuentes que prepara el lector de MKT07.
3. **Módulo**: en `Module.php`, `new AdvanceSequence( $followup_store, $clock, $schedule_followup, new Sequence( $espera ), $lector, $load, $save )`, con la espera configurable.
4. **Inicio.** Quien hoy agenda un único contacto (carrito/OUT03, recompra/OUT04, reseña/MKT04, y los disparadores de MKT07 vía `EvaluateTriggers`) llama `start( … )` en lugar de `ScheduleFollowup::handle` cuando la regla tenga «segundo intento» encendido. El id de la secuencia puede ser `EvaluateTriggers::job_id( hilo, disparador, hecho )` para conservar un hecho = una secuencia.
5. **Envío.** El despachador de trabajos `held` llama `before_send` por cada secuencia activa (o por el trabajo vencido); con `send`, pasar por **MKT10** (`ArbitrateSend`) y `ReserveContact`, componer el texto del paso (`step` 1: el de la ficha de origen; `step` 2: `sequence-second`), enviar y llamar `finished( … )` con el resultado.
6. **Paradas en vivo.** Al llegar un mensaje entrante, una baja, una compra pagada o un reclamo, llamar `stop( … )` para las secuencias activas de ese hilo, además de la comprobación al vencer. Hace falta poder buscar secuencias activas por hilo (índice en el puerto).
7. **Reglas/Admin** (ADM08): interruptor por origen y espera configurable (24 h–14 días). Apagado por defecto.

### Entradas exactas para el coordinador (no las edité)

1. `tools/build-bsc-chat-copy.cjs`, objeto `sources`:
   ```js
   'messages/es_CO/sequence-second.md': [],
   ```
2. `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, `MARKERS`:
   ```php
   'sequence-second'        => array(),
   ```
3. `plugins/bsc-chat/tests/integration/CON01.php`, `c1_examples()`: **no falta ningún marcador** (la plantilla no lleva).

La plantilla ya está en `messages/es_CO/sequence-second.md` (sección `@@ notice`). `CON01` falla mientras no se registre (y por las de MKT05 y de otros ejecutores).

## Decisiones pendientes

- **Dónde se guarda el estado** (ver plan, punto 1). Es el hueco principal para conectar.
- **Espera por omisión de 3 días** y rango 24 h–14 días son valores míos; confirmar con negocio. Tras 24 h el segundo cae casi siempre fuera de la ventana de servicio de WhatsApp y necesita plantilla aprobada.
- **Texto del segundo mensaje.** `sequence-second.md` es genérico (sin producto) para servir a cualquier origen. Si negocio prefiere un segundo texto por origen, hay que añadir plantillas y que `step` 2 elija por propósito.
- **Motivo guardado al cancelar.** `halt` escribe en la agenda `permission_missing` (baja), `commerce_changed` (compra) y `attention_pending` (respuesta y reclamo). Para la respuesta no existe un motivo propio en el vocabulario de OUT02; confirmar si se añade `replied` (el motivo exacto de parada sí queda en el estado de la secuencia, `stop_reason`).
- **Bloqueo definitivo.** Una secuencia cuyo trabajo queda `blocked` por tope semanal termina sin haber enviado nada. Igual que en MKT05: el árbitro MKT10 debe devolver `defer`/`skip` antes de `before_send` para no llegar a ese bloqueo.
- **Propósito.** Solo `cart`, `replenish` o `review`; el mismo límite que MKT07 (que usa `replenish`). Conviene un propósito `behavior` en la agenda (ficha ajena).
- **Un envío ambiguo cuenta como enviado**, y como tal habilita el segundo intento tras la espera. Si se prefiere no insistir tras una duda, hay que cerrar la secuencia en `ambiguous`; hoy sigue.
- **Compra tras el primero con pago pendiente.** Solo cuentan pagos confirmados (contrato del lector); un pedido pendiente no detiene el segundo.

## Lo que no funcionó / límites

- Primer intento de escribir la prueba con un solo comando de shell falló por tamaño (límite de la herramienta); se escribió con el editor. Sin efecto en el resultado.
- Mi primera versión de la prueba incluía un escenario con una clase auxiliar y mensajes confusos; se simplificó usando el parámetro de espera del entorno.
- No se ejecutó contra MySQL ni contra el `FollowupStore` real: el doble guarda las secuencias en memoria con el mismo contrato; los valores que `halt` escribe en `last_reason` son los de OUT02. No se verificó el ancho de la columna con ellos (ya se escriben de otras rutas).
- Sin prueba de concurrencia entre dos despachadores: depende de la transacción de la agenda (`lock('followups')`) y de que `$load/$save` participen en ella.
- `stop()` con un envío en curso (`reserved`) cancela el trabajo pero no el mensaje ya entregado al transporte; `finished` lo cuenta después sin agendar el segundo. Cubierto por diseño, no por una prueba dedicada.
- El primer mensaje (`step` 1) nace de otra ficha (carrito, recompra, reseña, disparador); aquí solo se coordina su agenda. No se probó la unión real con `EvaluateTriggers`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Pendiente: un puerto y una tabla propios para el estado de la secuencia, y la conexión.
