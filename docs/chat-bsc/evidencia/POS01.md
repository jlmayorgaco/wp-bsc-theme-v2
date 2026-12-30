# POS01 · Guía y avisos de despacho

Ejecutor: `sonnet-POS01`. Rama `MVP2`, sin Git que cambie estado ni red. No se marca como aprobada.

## Resumen

- **Evento del tema.** `bsc_ajax_save_tracking` (Pedidos BSC) emite `do_action( 'bsc_order_tracking_saved', $order_id, hash( 'sha256', $tracking_code . "\n" . $tracking_link ) )` solo cuando ya guardó una guía con código y enlace válidos y ya intentó el correo de despacho. Va dentro de `try/catch`: un fallo del chat nunca rompe el guardado. El panel de ADM10 no se tocó.
- **`OnTracking`.** Relee el pedido por CRUD (`Tracking::order`). El código y el enlace del evento no se usan; el resumen solo sirve para descartar un evento obsoleto (`stale`).
- **Lista cerrada de transportadoras.** Solo `https://` y un dominio exacto de `OnTracking::CARRIERS` (Servientrega, Interrapidísimo, Envía, Coordinadora, TCC, Deprisa, 4-72). Sin credenciales, puerto, espacios, comillas, controles codificados, IP, homógrafos ni dominios parecidos. Código normalizado (`A-Z0-9`, 6 a 30). **Operaciones debe confirmar la lista de dominios antes de encender.**
- **Cuatro estados separados** (`OnTracking::stages`): cobro (`paid`/`unpaid`), preparación (`pending`/`in_progress`/`done`), despacho (`dispatched` solo con guía válida; `shipped` solo no basta) y entrega (`confirmed` solo con la marca `_bsc_chat_delivery_confirmed_at`; la guía, `shipped` y `completed` nunca la declaran). La plantilla no usa palabras de entrega ni de plazo. La nota interna del pedido deja los cuatro estados.
- **Exclusiones.** Recogida (`*pickup*`), venta de showroom (`_bsc_is_showroom_sale`, `abono-pendiente`) y pedidos sin línea de envío (cupo de taller) → `excluded`. Estados `pending`, `failed`, `cancelled`, `refunded`, `trash`, `draft` → `inactive`. Código vacío o enlace no autorizado → `invalid`, sin escrituras ni consultas al chat.
- **Titularidad.** Solo se comparte por (a) el hilo vinculado: la fila de `bsc_chat_orders` y la marca privada `_bsc_chat_thread_id` apuntan al mismo hilo, sin revisión de pago, y si el pedido y la identidad tienen cliente, el mismo; o (b) sin fila, el hilo de una identidad verificada (`customer_id` + `verified_at <= ahora`) del cliente del pedido. No se lee correo, teléfono ni dirección (CX04). Sin prueba → `unowned`, sin escribir.
- **Huella única.** (pedido, transportadora, código normalizado) → fila `order.tracking` en `bsc_chat_events` (`dedupe_key` único, estado `stored`, sin tabla ni migración nueva), escrita en la misma transacción que el mensaje. Un evento repetido, una edición del formato o del enlace dentro de la misma transportadora, y dos procesos producen un solo efecto.
- **Corrección.** Una guía distinta de un pedido ya avisado usa otra sección de la plantilla (`corrected`), deja una fila en `bsc_chat_changes` (`entity=tracking`, `reason=tracking_corrected`) y una nota «guía corregida» en el pedido.
- **Aviso o borrador.** Con una asesora activa, un caso abierto o sin autonomía automática para el canal, el aviso es una sugerencia interna (`Delivery::Internal`, sin trabajo de envío). Si no, mensaje del bot `Pending` con su trabajo `message.send`, igual que SALE05.
- **Caso abierto.** Marca de pedido `_bsc_chat_case_open` (`Tracking::open_case/close_case/case_open`) y consulta `OnTracking::promotions_suspended( $order_id )`: verdadera con el caso abierto, aunque el interruptor del aviso esté apagado, y verdadera ante un error de lectura. Quien abre y cierra casos es POS02/POS04; promociones y reseñas deben consultarla.
- **Correo existente.** Nunca se envía correo desde el chat y no se toca `bsc_maybe_send_shipping_email_for_order`: el correo del tema conserva su propia deduplicación. El aviso del chat es otro canal; la nota interna registra si el correo de esa misma guía salió (`_bsc_shipping_email_*`).
- **Interruptor.** `$enabled` (cerrado, se lee en cada llamada); apagado, `handle` y `sweep` no hacen ni una sentencia.
- **Barrido.** `OnTracking::sweep()` reintenta pedidos con fila verificada de los últimos 30 días, guía válida y sin huella. Es la red si el primer intento falla, porque el tema no reemite el evento.

## Archivos

| Archivo | Cambio |
|---|---|
| `admin/bsc-orders-page.php` | +7 líneas en `bsc_ajax_save_tracking`: la emisión del evento dentro de `try/catch`, después del correo. |
| `plugins/bsc-chat/src/Infrastructure/Store/Tracking.php` | Nuevo. Lectura del pedido por CRUD, vínculo y cuenta, huella (`claim`, `earlier`), `pending`, nota, marca de caso. `ledger()` entrega las funciones que consume `OnTracking`. |
| `plugins/bsc-chat/src/Application/Sales/OnTracking.php` | Nuevo. `handle`, `sweep`, `stages`, `carrier`, `code`, `fingerprint`, `digest`, `promotions_suspended`. |
| `plugins/bsc-chat/messages/es_CO/tracking.md` | Nuevo. Secciones `shipped`, `corrected`, `suggestion`. |
| `plugins/bsc-chat/tests/integration/POS01.php` | Nuevo. |

No se tocaron `Module.php`, `generated/copy.php`, el tablero, `backlog.json`, `estado.json`, ports, migraciones ni `MarkdownReplies`.

**Decisión de diseño.** `Ports` no se podía ampliar (fuera de los archivos propios) y `Application` no puede importar `Infrastructure` (`tests/architecture`). El libro del pedido llega entonces como lista de `Closure` desde `Tracking::ledger()`. Si el revisor prefiere una interfaz, bastaría `Ports\TrackingLedger` con esos ocho métodos; `Tracking` ya los tiene con esas firmas.

## Marcadores de `tracking.md` (para registrar)

`tracking` y `order`, exactamente los que `MarkdownReplies::MARKERS['tracking']` y `tools/build-bsc-chat-copy.cjs` ya declaran (`'messages/es_CO/tracking.md': ['tracking', 'order']`); no hay que cambiar ninguno de los dos. `order` es `#` + número del pedido. `tracking` son dos líneas: `Transportadora, guía CÓDIGO` y el enlace validado. Solo falta regenerar `generated/copy.php` (`node tools/build-bsc-chat-copy.cjs`). La prueba comprueba que solo existen esos marcadores y que `shipped` y `corrected` los llevan una vez cada una.

## Pruebas

`POS01.php`: MySQL desechable, tablas reales (`identities`, `threads`, `messages`, `reads`, `changes`, `events`, `jobs`, `orders`), `ChatStore`, `ReplyQueue`, `UnitOfWork`, `AuditStore`, `MarkdownReplies` y `GroundingGuard` reales; WordPress y WooCommerce son dobles. La primera ejecución falló en rojo (`tracking.md` y las clases no existían). Corre directo, invertido y luego con procesos hijos.

| Escenario | Qué demuestra |
|---|---|
| `normal` | Un mensaje `Pending`, un trabajo, una huella, texto con pedido, transportadora, código y enlace; sin palabras de entrega ni fecha; estado del pedido intacto; nota sin el código completo. |
| `repeat` | Tres repeticiones, otro formato del código y otro enlace de la misma transportadora son `duplicate`; la huella depende de pedido, transportadora y código. |
| `correction` | Otro código y otra transportadora avisan de nuevo, con otro texto, auditados (2 filas) y con nota «corregida». Volver a una guía ya avisada es duplicado (límite, ver abajo). |
| `invalid` | 16 enlaces no autorizados (http, otro dominio, dominio parecido, subdominio ajeno, credenciales, puerto, IP, `javascript:`, sin esquema, vacío, dominio en el query, homógrafo, espacios, comillas, control codificado, muy largo) y 8 códigos inválidos; `shipped`/`completed` sin guía: `invalid` sin escrituras, sin consultas al chat, sin mensaje ni huella. |
| `excluded` | Recogida, recogida BSC, taller sin envío, showroom y abono pendiente → `excluded`; cinco estados inactivos → `inactive`; pedido inexistente → `ignored`. |
| `ownership` | Sin marcas ni fila, marcas sin fila, fila sin marcas, marca de otro hilo, pago en revisión, cliente distinto del hilo, cuenta sin verificar → `unowned` sin escribir. Cuenta verificada del mismo cliente y hilo vinculado con cliente coincidente → enviado. El adaptador no lee correo ni teléfono. |
| `case` | Caso abierto → borrador interno sin trabajo; `promotions_suspended` verdadero (también apagado); cerrado, falso. Asesora activa → sugerencia. Sin autonomía automática → borrador. |
| `stages` | `shipped`, `completed`, `processing`, `preparing`, `on-hold` con guía: despacho sí, entrega sin confirmar; sin guía o con enlace ajeno no hay despacho; entrega solo con la marca. Un pedido `completed` recibe el aviso sin palabras de entrega. |
| `off` | Apagado: cero sentencias, ni notas, mensajes ni huellas; encendido avisa. |
| `stale` | Resumen distinto → `stale`; el del tema → avisa. Comprueba sobre el código fuente que el tema emite el evento con la misma fórmula, después de guardar y del correo, una sola vez. |
| `racethr` | Otra persona cambia el hilo entre lectura y mensaje: se relee y sale un aviso. Si no cede, falla sin huella ni trabajo y el siguiente intento avisa. |
| `sweep` | Sin plantilla, ni `handle` ni el barrido dejan huella; restaurada, el barrido avisa una vez y el segundo no encuentra nada; límites 0 y 201 rechazados. |
| plantilla | Tres secciones, solo `tracking` y `order`, sin etiquetas, `GroundingGuard` real aprobado en `shipped` y `corrected`. |
| concurrencia | Dos procesos PHP sobre el mismo pedido, 6 rondas: un `sent` y un `duplicate`, un mensaje, un trabajo, una huella. |
| residuos | Al final se borran las tablas del prefijo y se comprueba que no queda ninguna. |

Mutaciones comprobadas (el código se restauró después): aceptar cualquier dominio, declarar entrega en `completed`, ignorar la marca de hilo, saltar la huella y no detectar correcciones. Cada una hizo fallar la suite.

## Comandos

```
bash tools/chat-test.sh POS01 SALE05 ADM10 F03      → Pasaron 4 de 4.
bash tools/chat-test.sh --php -l <Tracking.php | OnTracking.php | POS01.php | admin/bsc-orders-page.php>   → sin errores de sintaxis
php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist Tracking.php OnTracking.php   → sin hallazgos
php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon <los tres PHP del tema>   → [OK] No errors
```

`phpcs` sobre `admin/bsc-orders-page.php`: la línea nueva solo suma el aviso `error_log() found` que ya tienen las líneas vecinas del archivo; el resto de hallazgos es previo. Finales de línea: los cinco archivos están en LF (0 caracteres CR). `git diff --check` limpio en el archivo del tema.

Suite completa (`bash tools/chat-test.sh`): ver el apartado «Suite completa» más abajo.

## Criterios de aceptación

- **Una guía repetida origina un evento por huella; una corrección queda auditada; recogida y taller se excluyen.** `repeat`, `correction`, `excluded`, `concurrency`.
- **URL no autorizada y código vacío no se envían; no se declara entrega por guía, `shipped` ni `completed`.** `invalid`, `stages`, plantilla.
- **Camino normal y adverso con datos sintéticos, sin residuos ni dependencia del orden.** Pasada directa e invertida y comprobación final de tablas.

## Límites, riesgos y reversión

- **Volver a una guía anterior (A→B→A) no avisa.** La huella vive tanto como el pedido (retención de 400 días de la fila). Es lo que pide la ficha («un evento por huella»); si Operaciones quiere avisar de un regreso, hace falta una marca de «última guía avisada». Se documenta, no se resuelve.
- **El evento no se reemite.** Si `handle` falla tras el guardado, el barrido lo recoge, pero solo para pedidos con fila verificada del chat de los últimos 30 días y que no estén en revisión.
- **La lista de dominios es una suposición razonable**, no un contrato con cada transportadora. Hay que verificar los dominios reales de rastreo antes de encender; mientras tanto, un enlace legítimo de otro dominio se rechaza (falla cerrada, sin aviso) y el correo de despacho del tema sigue saliendo.
- **Guardado por `update_post_meta`.** El tema guarda la guía con `update_post_meta`; `Tracking` la lee por `get_meta` del CRUD. Funciona mientras el sitio use el almacenamiento clásico (no declara HPOS). Con HPOS sin sincronización, `code` quedaría vacío y todo sería `invalid` (falla cerrada).
- **Pedidos de administrador sin línea de envío** se excluyen como `none`: la asesora debería añadir la línea de envío o avisar a mano.
- **Una guía no demuestra salida física.** El texto dice «ya tiene guía de transporte» y no «salió» ni «va en camino».
- **Interbloqueo teórico** si dos procesos compiten por la misma huella y el primero revierte; saldría como `RuntimeException` y el barrido lo reintenta. No apareció en 6 rondas × 2 procesos.
- **Reversión.** Quitar el bloque `try/do_action` de `bsc_ajax_save_tracking` y borrar los cuatro archivos nuevos. Sin migración ni opción nueva; las filas `order.tracking` de `bsc_chat_events` son inertes y las limpia la retención. Mientras la bandera esté apagada (por defecto) no hay ningún efecto en el sitio salvo la emisión del `do_action`, que sin oyentes no hace nada.

## Pruebas sin ejecutar

- Envío real por WhatsApp o Meta (es de OUT/META; aquí el mensaje queda `Pending` con su trabajo).
- El AJAX real de Pedidos BSC con WordPress y WooCommerce: no hay entorno; se comprobó la posición y la fórmula de la emisión sobre el código fuente y `php -l`/PHPStan.
- Lectura real de `get_shipping_methods()` y `get_date_paid()` de WooCommerce (dobles).
- Dominios reales de cada transportadora.

## Plan de conexión (para el coordinador; no se editó `Module.php`)

1. **Bandera.** Una opción del módulo, apagada por defecto, p. ej. `bsc_chat_tracking_notice` (`'1'` la enciende) que alimenta `$enabled`. La misma bandera pasa por `Module` a quien deba leer `promotions_suspended` (no la necesita).
2. **Construcción** (con `$db`, `$work`, `$store`, `$audit`, `$clock`, `$queue`, `$copy` ya existentes en `Module`):
   ```php
   $tracking = new Tracking( $db, $work );
   $on_tracking = new OnTracking(
       $tracking->ledger(), $store, $work, $copy, $audit, $clock,
       static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ),
       static fn(): bool => '1' === get_option( 'bsc_chat_tracking_notice' ),
       static fn( string $channel ): bool => /* nivel automático del canal para el aviso de guía; hasta decidirlo, false */ false
   );
   ```
3. **Hook.** `add_action( 'bsc_order_tracking_saved', static function ( $order_id, $digest = '' ) use ( $on_tracking ): void { try { $on_tracking->handle( (int) $order_id, (string) $digest ); } catch ( Throwable $e ) { /* el barrido lo reintenta */ } }, 10, 2 );`
4. **Barrido.** Colgar `$on_tracking->sweep()` de `Module::periodic()` junto al de `OnPaid`.
5. **Plantilla.** `node tools/build-bsc-chat-copy.cjs` para regenerar `generated/copy.php` con `tracking.md`; sin cambios en `MARKERS` ni en `sources`.
6. **Autonomía.** El cierre `$autonomy` recibe el canal. Mientras no exista una intención de autonomía para la guía, devolver `false` deja todo como borrador para la asesora (el modo más prudente para el primer piloto).
7. **POS02/POS04.** Abrir un caso con `Tracking::open_case( $order_id, 'motivo' )` y consultar `OnTracking::promotions_suspended( $order_id )` antes de cualquier promoción o solicitud de reseña; confirmar la entrega escribiendo `_bsc_chat_delivery_confirmed_at` en el pedido por CRUD.

## Suite completa

`bash tools/chat-test.sh` → **Pasaron 104 de 105. Fallaron: ADM19** (`encendido: … esperado 57, llegó 61`). POS01 no añade rutas ni pantallas; las cuatro de diferencia coinciden con `routes/providers.php` y `screens/providers.php`, archivos nuevos sin integrar de ADM20 que trabaja en paralelo. Se debe volver a correr ADM19 cuando ADM20 actualice su contador. SALE05, ADM10, F03 y POS01 pasan.

## Ronda 2

Las pruebas se escribieron primero y fallaron en rojo (`OnTracking::__construct(): Argument #1 ($ledger) must be of type array`). **Esta ronda sustituye lo dicho antes sobre `ledger()`, la huella por guía, `earlier()` y el plan de conexión.**

### Cambios por punto

1. **A→B→A.** Cada pedido tiene una sola fila `order.tracking` en `bsc_chat_events` (`dedupe_key` = clave del pedido, `body_digest` = huella de la última guía avisada). `Tracking::claim()` la escribe con un solo `INSERT … ON DUPLICATE KEY UPDATE` y devuelve `FIRST`, `CHANGED` (corrección: sección `corrected` y fila en `changes`) o `SAME` (duplicado). Una ficha `result_ref` solo cambia cuando cambia la guía, así que `FIRST` y `SAME` se distinguen aunque el servidor cuente las filas de otro modo (`CLIENT_FOUND_ROWS`). Probado en proceso (A, B, otra transportadora, A, A) y con dos procesos por paso en A→B→A: un envío y un duplicado por paso, tres avisos, dos correcciones auditadas, una sola marca.
   - Dos intentos previos fallaron con interbloqueo entre procesos (actualizar tras insertar; actualizar y luego insertar con bloqueo de hueco). La sentencia única los evita; 4 corridas seguidas sin fallo.
2. **Barrido.** `OnTracking` recibe un cierre `$activated` (marca Unix de encendido; 0 = nunca, y entonces el barrido no avisa). El barrido solo toma pedidos con `_bsc_tracking_saved_at` posterior a ella y descarta `completed`, `cancelled` y `refunded`. El tema escribe `_bsc_tracking_saved_at = time()` en `bsc_ajax_save_tracking` (+3 líneas en `admin/bsc-orders-page.php`). Probado: pedidos antiguos y despachados, sin fecha, completados, cancelados y reembolsados no se avisan al encender; sin activación no avisa; solo la guía posterior sí.
3. **Terminales.** `unowned` y `excluded` escriben `Tracking::skip()`: fila `order.tracking.skipped`, estado `skipped_unowned` / `skipped_excluded`, una por pedido y guía (clave de pedido + resumen del código y el enlace; si la guía cambia, se evalúa de nuevo). `pending()` descarta pedidos ya avisados o con huella terminal sin que ocupen el límite y recorre páginas, con tope de lecturas de pedido por pasada (`Tracking::__construct( …, $max_reads = 300 )`). Probado: cinco terminales más recientes no impiden que `sweep(1)` llegue al pendiente; repetir no duplica; con tope 3 se hacen como mucho 3 lecturas. `invalid` e `inactive` siguen sin escribir nada.
4. **Esquema y dominio en minúsculas.** `OnTracking::carrier()` acepta `HTTPS://WWW.Servientrega.COM/Rastreo?guia=1` y lo envía como `https://www.servientrega.com/Rastreo?guia=1` (la ruta no se toca). `http` sigue rechazado. Para Operaciones: el aviso exige `https`; mayúsculas en esquema o dominio no importan.
5. **Contrato de la lista.** Anotado en el docblock de `OnTracking::CARRIERS`: se acepta cualquier ruta de un dominio autorizado, así que solo entran dominios sin redirecciones abiertas conocidas.
6. **Puerto.** `src/Ports/TrackingLedger.php` (`order`, `link`, `account`, `claim`, `skip`, `pending`, `note`, `case_open`), implementado por `Tracking`. `OnTracking` lo recibe como `OnPaid` recibe `PaidLedger`. Desaparecen `ledger()` y `earlier()`.

### Archivos de la ronda

Nuevo: `plugins/bsc-chat/src/Ports/TrackingLedger.php`. Modificados: `Tracking.php`, `OnTracking.php`, `POS01.php`, `admin/bsc-orders-page.php` (+3 líneas, `_bsc_tracking_saved_at`).

### Verificación

- `bash tools/chat-test.sh POS01 SALE05 ADM10 F03` → Pasaron 4 de 4. POS01 sola, 4 veces seguidas, sin fallo.
- PHPCS limpio en `Tracking.php`, `OnTracking.php` y `TrackingLedger.php`; PHPStan sin errores (incluye `admin/bsc-orders-page.php`); `--php -l` correcto; 0 CR en los cinco archivos.
- Suite completa: **102 de 105; fallan ADM20, OPS03 y OPS07**, por trabajo ajeno en curso: ADM20 (`parseo_una_vez`, lectura de la clave en caché) y OPS03/OPS07 (rutas conectadas `0 []` / `GET /control`), que dependen de `Module.php` y de los archivos de ADM20 sin integrar. Ninguno toca archivos de POS01. ADM19 pasa.

### Plan de conexión actualizado

```php
$tracking    = new Tracking( $db, $work );
$on_tracking = new OnTracking(
	$tracking, $store, $work, $copy, $audit, $clock,
	static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ),
	static fn(): bool => '1' === get_option( 'bsc_chat_tracking_notice' ),
	static fn( string $channel ): bool => false, // hasta decidir la autonomía de la guía
	static fn(): int => (int) get_option( 'bsc_chat_tracking_activated_at', 0 )
);
```

- Al encender la bandera, `Module` debe guardar `bsc_chat_tracking_activated_at = time()` (y no cambiarla mientras siga encendida); sin ella el barrido no avisa a nadie. El resto (hook `bsc_order_tracking_saved` con `handle( (int) $order_id, (string) $digest )`, barrido en `Module::periodic()`, `node tools/build-bsc-chat-copy.cjs`) no cambia.
- Límite nuevo: el rechazo terminal por titularidad no se reevalúa si la clienta se vincula después con la misma guía; hace falta guardar la guía de nuevo (o limpiar la fila `skipped_*`).

## Integración del coordinador

**Revisión estándar**
- Ronda 1: CORREGIR. Hallazgos:
  - el recorrido A→B→A dejaba una guía falsa;
  - el barrido avisaba de guías anteriores al encendido;
  - los pedidos terminales llenaban el cupo;
  - el esquema en mayúsculas se rechazaba;
  - el contrato de la lista no estaba documentado;
  - se usaban ocho closures en lugar de un puerto.
- Ronda 2: todos los puntos aplicados tal como se pidieron. Sin hallazgos medios ni altos abiertos, el coordinador cierra sin otra ronda y lo registra aquí.

**Ficha**
- Se amplió con `Ports/TrackingLedger.php`, autorizado por el coordinador.
- Las fallas de ADM20, OPS03 y OPS07 en el árbol de trabajo vienen del ADM20 en curso. La verificación se hizo en un worktree aislado.

**Pendiente de conexión**
- Bandera apagada por defecto.
- Guardar `bsc_chat_tracking_activated_at` al encender.
- Hook, barrido y regeneración de `generated/copy.php`.
- Operaciones confirma los dominios reales de las transportadoras.
