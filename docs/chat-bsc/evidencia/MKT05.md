# Evidencia MKT05 · Aviso a quien preguntó por un producto

Ejecutor: `sonnet-MKT05`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin `python`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. No se editó ningún archivo existente; reversión: borrar los 4 archivos.

## Qué hace

Registra, con permiso verificado, que una persona quiere saber cuándo llega un producto que no está disponible, y la avisa una vez cuando se publica. Parte de OUT05 (`WatchVariant`/`NotifyRestock`, por variante) y no lo duplica: aquí el interés es por **producto**, sin variante, y lo que se espera es que el producto exista o vuelva.

- **`InterestList::register( scope, request, evidence )`**: `request` = `identity_id`, `thread_id`, `product_id`, construidos por el servidor. El servidor fija la vigencia (`days`, por omisión 30, tope 365). Rechaza con `OperationRejected`: `invalid_request` (ids, canal distinto de WhatsApp, constancia vacía), `available_now` (ya hay existencias: nada que esperar), `permission_missing` (el verificador no da `true`), `list_full` (5000 por producto). Sin permiso **no se escribe nada**, ni la fila ni el índice.
- **Un aviso por persona y producto.** El id de la fila sale de (identidad, producto). Pedirlo otra vez devuelve la misma fila. Una fila `notified` o `scheduled` no se reabre. Una `expired`, `withdrawal`, `purchase`, `blocked` o `active` vencida se reabre con permiso nuevo y `gen`+1.
- **`NotifyInterested::published( scope, product_id )`**: si el catálogo dice que el producto está disponible, agenda un trabajo `replenish` (mismo propósito que OUT05) por cada persona vigente y con permiso. Cierra por `expired` o `withdrawal` a quien no cumple. Repetirlo no agenda otra vez (`existing`). Devuelve conteos `scheduled/existing/expired/withdrawn/errors`.
- **`NotifyInterested::before_send( scope, id )`**: relee vigencia, permiso y existencias, y deja que la agenda reaplique `ContactPolicy`. Solo con `held/allowed` pasa la fila a `notified` y devuelve `{job_id, product_id, url, label}`. Si el producto se vuelve a agotar, devuelve null y la fila queda pendiente. Un trabajo `blocked` por la política es definitivo en OUT02: la fila pasa a `blocked` (no queda colgada); si el motivo es `permission_missing` se cierra por `withdrawal`.
- **`NotifyInterested::close( scope, id, reason )`**: `purchase`, `withdrawal` o `expired`; cancela el trabajo pendiente (`cancel_restock`). Lo ya `notified` no se toca.
- Estados de la fila: `active` → `scheduled` → `notified`; cierres `purchase|withdrawal|expired`; `blocked`.
- Persistencia sin tocar puertos: reutiliza `RestockStore` (filas con `identity_id` y `product_id`, como exige la tabla). Además de las filas de interés guarda por producto una fila índice (`kind` `interest_index`) con los ids de quienes lo pidieron, porque el puerto no sabe listar por producto. El id del trabajo de agenda depende de (interés, `gen`) para que un reingreso no choque con el trabajo cancelado.

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Application/Outreach/InterestList.php` | 206 |
| `plugins/bsc-chat/src/Application/Outreach/NotifyInterested.php` | 211 |
| `plugins/bsc-chat/tests/integration/MKT05.php` | 549 |
| `plugins/bsc-chat/messages/es_CO/interest-available.md` | 7 |

Dependencias de solo lectura: `RestockStore`, `Catalog`, `Clock`, `ScheduleFollowup` (`handle`, `due`, `cancel_restock`), `OperationRejected`, `ProductOffer`.

## Prueba

`tests/integration/MKT05.php`: dobles en memoria (agenda + almacén con reversión y transacción anidable, catálogo, reloj fijo); sin MySQL ni red. El doble de `save` rechaza filas sin `identity_id` string o `product_id` int, como el almacén real. 10 escenarios en orden normal y en inverso (sin residuos ni dependencia del orden):
camino normal con tres personas (una fila cada una, doble registro idempotente, producto sin existencias no agenda, publicar agenda tres, publicar otra vez no duplica, cada aviso sale una vez, quien ya fue avisada no se registra aunque se agote de nuevo) · sin autorización no se escribe nada · datos inválidos y producto ya disponible · caducidad a los días configurados (un segundo antes vigente; después se reabre con `gen` 2 sin duplicar el índice) · vigencia vencida entre agendar y enviar · retiro del permiso antes de agendar y antes de enviar · política de contacto (tope semanal bloquea y la fila no queda colgada; baja cierra) · producto que se agota otra vez antes de enviar · compra/retiro cancelan y el reingreso no choca con el trabajo viejo · aislamiento por equipo y por producto.

**Fallos inyectados: 10 de 10 detectados.** La propia suite copia los 2 archivos de producción a un directorio temporal, aplica cada mutación (comprueba que su texto aparece exactamente una vez), lanza un proceso hijo con `MKT05_SRC` y exige que falle; borra siempre el directorio (`finally`) y comprueba que no quedan residuos:
permiso negado ignorado al registrar · quien ya fue avisada se vuelve a registrar · vigencia ignorada (999 días) · se registra aunque ya haya existencias · el reingreso no cambia de generación · se agenda sin existencias · el aviso no queda como enviado · vigencia ignorada al enviar · permiso ignorado al enviar · un bloqueo de la agenda deja la fila colgada.
Antes de afinar la lista, una mutación sobre `'held' !== ... || 'allowed' !== ...` resultó equivalente (el bloqueo ya se trata antes) y se retiró en lugar de contarla como detectada.

## Comandos y resultados

```
bash tools/chat-test.sh MKT05 MKT08 OUT05 MKT07 MKT10         → Pasaron 5 de 5.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT05.php
  → MKT05 OK (10 escenarios en dos órdenes, 10 fallos inyectados detectados)
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <InterestList, NotifyInterested, AdvanceSequence, Sequence>  → exit 0, sin hallazgos
bash tools/chat-test.sh --php -l <InterestList, NotifyInterested, MKT05>  → sin errores
```
PHPCS no cubre `tests/` (excluido en `phpcs.xml.dist`). Un aviso inicial (`$list` es palabra reservada como nombre de parámetro) se corrigió renombrándolo `$interests`.

## Plan de conexión (no ejecutado)

1. **Registro del interés.** Cuando el asistente detecte «avísame cuando llegue» de un producto agotado o sin publicar, y la persona acepte explícitamente, llamar `InterestList::register` con una constancia del permiso (id del mensaje y texto aceptado). El verificador debe comprobar esa constancia contra el mensaje real de la persona. Va en la herramienta de IA que hoy ofrece OUT05 (`WatchVariant`); decidir si se ofrece una u otra según haya o no variante.
2. **Módulo**: en `Module.php` construir `new InterestList( $restock_store, $catalog, $clock, $verificador, $dias )` y `new NotifyInterested( $restock_store, $catalog, $clock, $schedule_followup, $interest_list, $autorizado )`, con el `Infrastructure\Db\RestockStore` y el `ScheduleFollowup` que ya existen.
3. **Disparo.** Enganchar `NotifyInterested::published( scope, product_id )` al evento de WooCommerce que publica o repone (`transition_post_status` a `publish` y cambio de stock a disponible), para cada ámbito de WhatsApp activo. Debe ser idempotente (lo es) y no bloquear la petición del admin: encolarlo.
4. **Envío.** El despachador de trabajos `held` de OUT02/MKT01 llama `before_send( scope, id )` por cada interés `scheduled` (el id de la fila es el del interés; el del trabajo viene en `job_id`). Con respuesta no nula, pasar por **MKT10** (`ArbitrateSend`, origen `replenish`) y por `ReserveContact`, enviar la plantilla `interest-available` y, si el envío falla de forma inequívoca, devolver la reserva (hoy `before_send` ya marcó `notified`: ver decisiones).
5. **Cierres.** Compra del producto → `close( ..., 'purchase' )`; baja o retiro del permiso → `close( ..., 'withdrawal' )`; el vencimiento se aplica solo al publicar o enviar, pero conviene un barrido diario para cerrar los vencidos.
6. **Plantilla.** Registrar `interest-available.md` (ver abajo) y regenerar con `node tools/build-bsc-chat-copy.cjs`.
7. Encender por bandera, apagada por defecto.

### Entradas exactas para el coordinador (no las edité)

1. `tools/build-bsc-chat-copy.cjs`, objeto `sources`:
   ```js
   'messages/es_CO/interest-available.md': ['product', 'url'],
   ```
2. `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, `MARKERS`:
   ```php
   'interest-available'     => array( 'product', 'url' ),
   ```
3. `plugins/bsc-chat/tests/integration/CON01.php`, `c1_examples()`: **no falta ningún marcador** (`product` y `url` ya existen).

La plantilla ya está en `messages/es_CO/interest-available.md` (sección `@@ notice`). **`CON01` falla mientras no se registre** («Cada plantilla existente está en sources y viceversa»). Hoy también falla por las plantillas de otros ejecutores (`campaign-mail.md`, `recovery-coupon.md`) y por la de MKT08 (`sequence-second.md`); no es un defecto del código.

## Decisiones pendientes

- **`before_send` marca `notified` antes de que el transporte confirme.** Es el mismo criterio que `NotifyRestock` (la reserva pasa al transporte aunque el proceso caiga: evita duplicar). Consecuencia: si el envío falla de forma inequívoca, la persona no vuelve a recibir el aviso. Alternativa: método `finished( outcome )` como en `RecoverCart`, que devuelva la fila a `scheduled` con `failed|aborted`. Decidir con el negocio cuál pesa más: no duplicar o no perder el aviso.
- **Bloqueo de la agenda es definitivo.** En OUT02 un trabajo `blocked` no se reevalúa. Si el tope semanal lo bloquea al vencer, esa persona pierde el aviso. Lo correcto es que el árbitro MKT10 devuelva `defer`/`skip` **antes** de llamar a `before_send`, de modo que el trabajo nunca llegue a `blocked` por tope; hasta conectarlo, la fila pasa a `blocked`.
- **Almacén compartido.** Reutilizar `RestockStore` evita un puerto nuevo, pero mezcla en `bsc_chat_restock` filas de variante (OUT05), de interés y de índice. Si crece, conviene un puerto y tabla propios. La fila índice es una lista en un solo registro cifrado: con 5000 miembros se reescribe entera en cada alta; aceptable por el tope, no para más.
- **Vigencia.** 30 días por omisión es un valor mío; la ficha dice «los días configurados». Hay que decidir dónde se configura (reglas de la cuenta, ADM) y el máximo.
- **Dos formas de pedir el aviso.** Si un producto variable agotado puede pedirse por producto (MKT05) y por variante (OUT05), la persona podría recibir dos avisos. Conviene fijar cuál se ofrece según el caso o cerrar el de producto cuando salga el de variante.
- **Productos «que aún no llegan»** y que no existen en el catálogo devuelven `null` de `Catalog::find`; se aceptan igual porque no se distingue de un id inexistente. Si se quiere rechazar ids falsos, hace falta una consulta de existencia distinta de la de oferta.
- **Horario.** El aviso se agenda para «ahora» y la agenda (`ContactPolicy`, `within_hours`) decide al vencer; si cae de noche queda `blocked` (ver arriba). Mejor: agendar con `Campaign::window_start`, como hace MKT07. No lo hice para no divergir de `NotifyRestock`; es un cambio de una línea.
- **Producto variable.** `Catalog::find( product_id )` sin variante puede devolver oferta no disponible para productos variables que exigen variación; se tratan como «aún no disponibles» y nunca se avisaría. Cubrir con la ficha de variantes (OUT05).

## Lo que no funcionó / límites

- Mi primera versión de la prueba asumía que se podía volver a registrar a alguien con el producto ya disponible; la regla `available_now` lo impide (correcto). Se ajustó la prueba, no el código.
- Mi primera versión de `before_send` dejaba la fila en `scheduled` tras un trabajo `blocked`, creyendo que `due()` lo reevaluaría; no lo hace. Corregido (estado `blocked`) y cubierto.
- No se ejecutó contra MySQL ni contra el `Infrastructure\Db\RestockStore`. El doble impone las columnas obligatorias, pero la integridad (`$data['id'] === $id`, `identity_id` y `product_id` iguales a las columnas) no se probó contra el real. La fila índice usa `identity_id` igual a su propio id: no verificado que la tabla lo acepte.
- Sin prueba de concurrencia: la idempotencia descansa en la transacción compartida con la agenda (`lock('followups')`), cubierta por OUT02.
- `last_reason` recibe `commerce_changed` y `permission_missing` (los de `cancel_restock`); sin cambios.
- Una sola ejecución por proceso: la prueba no ejercita relojes reales ni zonas distintas de UTC.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Esta ficha registra en el catálogo las cuatro plantillas nuevas de la tanda (interest-available, sequence-second, campaign-mail y recovery-coupon). Pendiente: decidir si before_send marca la fila como avisada antes de que el transporte confirme, y que el árbitro de MKT10 decida antes de agendar.
