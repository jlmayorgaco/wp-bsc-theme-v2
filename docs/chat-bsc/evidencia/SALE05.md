# SALE05 · Confirmación única del pago Wompi

Estado: entregado para revisión especializada (dinero, concurrencia, integración). No está marcado como aprobado. Ejecutor: sonnet-SALE05. Rama `MVP2`, sin comandos Git que cambien estado.

## Resumen

`OnPaid::handle( $order_id )` recibe el aviso `bsc_wompi_payment_verified`, relee el pedido y confirma el pago al chat una sola vez.

- **Qué recibe el hook.** El tema emite `do_action( 'bsc_wompi_payment_verified', (int) $reference )` en `inc/payments/wompi-security.php` (líneas 208 y 264). Solo lleva el número de pedido, no la transacción. «Releer la transacción aprobada» es releer lo que el tema dejó guardado en el pedido: `get_transaction_id()` y `_bsc_wompi_approved_id`, que deben coincidir.
- **Qué acredita.** Pasarela `wompi` o `wompi_wwp`, estado `processing`, `on-hold`, `preparing`, `shipped` o `completed`, fecha de pago, transacción aprobada igual a la guardada, moneda `COP` y total mayor que cero. Si el sitio conserva el monto aprobado (`paid_cents`), debe ser igual al total. Cualquier otra cosa devuelve `unpaid` sin una sola sentencia sobre las tablas del chat.
- **Una vez por pedido.** La clave (`sha256('bsc-chat-paid|' . approved_id)`) se escribe en `bsc_chat_orders.verified_payment_key` con `UPDATE … WHERE order_id=? AND verified_payment_key IS NULL`, sobre la fila única del pedido (`one_order`). Esa actualización, el mensaje del hilo y el trabajo de la cola duradera van en **una** transacción: si algo falla, todo se revierte y el siguiente aviso lo reintenta. Gana un solo proceso; el otro ve la clave y devuelve `duplicate`.
- **Aviso a la clienta.** `paid.md` compuesto con `ReplyComposer`, mensaje `bot` pendiente y `ReplyQueue::enqueue_bot` (trabajo `message.send`, dedupe por hilo y secuencia). Con asesora activa (`ConversationState::Human`) queda una sugerencia interna `system/event` sin trabajo. El hilo cambiado entre la lectura y el mensaje se relee hasta 3 veces.
- **Revisión de stock.** Se lee `_bsc_stock_review_required`. Con ella el texto es la sección `review`, que lo dice y no habla de despacho. El módulo no escribe esa marca ni toca inventario, estados ni la notificación de compra del tema.
- **Pedido con marcas y sin fila.** Reconstruye el vínculo con las operaciones atómicas ya revisadas de SALE04 (`status`, `reserve`, `bind`, `pending`) con un intento que es función del pedido (`paid-<id>`), así que dos procesos comparten dueño. Pasa el carrito a `ordered` y cancela los recordatorios. Si otro proceso lo vinculó entre la lectura y la reserva (`settled`), continúa sin pedir revisión.
- **Revisión sin efectos** (`review`): versión o cotización distinta de la fila; cotización vencida, de otra versión, ya tomada por otro pedido o con otro intento en curso; dos aprobaciones distintas; pedido que el tema marcó con `_bsc_payment_review_required`; fila ya en revisión. No envía, no escribe la clave y no toca el carrito. Marca `requires_review` y una nota en el pedido, una sola vez por motivo.
- **Apagado.** `enabled` se lee en cada llamada y el valor por defecto de `Module` debe ser apagado. Apagado: cero lecturas y cero escrituras. Un pedido sin marcas: cero sentencias sobre el chat.

## Archivos y diff

Todos son nuevos (`git diff` no los muestra; usar `git add -N`). No se modificó ningún archivo existente.

| Archivo | Líneas | Contenido |
|---|---|---|
| `plugins/bsc-chat/src/Application/Sales/OnPaid.php` | ~330 | Caso de uso `OnPaid`. |
| `plugins/bsc-chat/src/Ports/PaidLedger.php` | 64 | Puerto del libro de pagos (autorizado). |
| `plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php` | ~170 | Adaptador real (autorizado). |
| `plugins/bsc-chat/messages/es_CO/paid.md` | 8 | Secciones `@@ confirmed` y `@@ review`. |
| `plugins/bsc-chat/tests/integration/SALE05.php` | 1105 | Suite con MySQL desechable, pila real y dobles. |

### Marcadores de `paid.md`

Solo `order` (número con almohadilla, por ejemplo `#1234`). Ya está permitido en `MarkdownReplies::MARKERS['paid']` y en `tools/build-bsc-chat-copy.cjs` (`'messages/es_CO/paid.md': ['order']`), así que **no hace falta tocar el compilador ni `MarkdownReplies`**. Sí hay que ejecutar `node tools/build-bsc-chat-copy.cjs` para que `generated/copy.php` incluya el texto: hoy `paid.md` no estaba en el catálogo compilado porque el archivo no existía. Las secciones `confirmed` y `review` las parte `OnPaid` con el patrón `@@ nombre`, como `TakeSpecialOrder`. Ninguna promete fecha, día ni plazo de envío.

## Ampliación autorizada por el coordinador (puerto y adaptador)

- `PaidLedger` está ahora en `plugins/bsc-chat/src/Ports/PaidLedger.php` y se quitó el `phpcs:disable` de `OnPaid.php`.
- `plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php` implementa el puerto con el SQL y las lecturas de WooCommerce (CRUD, HPOS). La prueba usa `WooPaid` real contra la base desechable; ya no hay copia en el test. Solo `WC_Order`, `wc_get_order` y la conexión son dobles.
- Contrato: `order()` y `row()` leen sin escribir; `verify()` hace `UPDATE … WHERE order_id=? AND verified_payment_key IS NULL AND CONNECTION_ID()=…` dentro de la transacción; `review()` marca `requires_review` y deja una nota única por motivo en el pedido.

### Índice único de `verified_payment_key`: NO existe

`migrations/001_tables.php` (línea 166) y `esquema.sql` declaran `verified_payment_key BINARY(32) NULL` sin índice. Hoy la unicidad la dan `one_order` (una fila por pedido) y el `UPDATE … IS NULL` condicional sobre esa fila: bastan para el efecto único por pedido y la prueba de dos procesos lo demuestra. Un índice único sobre la clave sería una defensa adicional: impediría que una misma transacción aprobada quede verificada en dos pedidos. No lo creé.

Migración propuesta (nueva, por ejemplo `017_paid_key.php`, sin tocar la 001):

```sql
ALTER TABLE {prefix}bsc_chat_orders ADD UNIQUE KEY one_payment (verified_payment_key);
```

Los NULL no chocan en un índice único de MySQL, así que los pedidos sin verificar no se ven afectados. Antes de aplicarla en un sitio con datos hay que comprobar que no haya claves repetidas (`SELECT verified_payment_key, COUNT(*) … GROUP BY 1 HAVING COUNT(*)>1`). Con el índice, `WooPaid::verify` debería traducir el error de clave duplicada en `OTHER`. Sin la migración el módulo funciona igual.

### Dependencias

- **Tema:** guardar `_bsc_wompi_approved_cents` en `bsc_update_order_from_wompi_transaction`. `WooPaid::order()` ya lo lee como `paid_cents`; mientras falte, el monto aprobado no se compara.
- **Compilador:** el coordinador dijo que `paid` no está en `tools/build-bsc-chat-copy.cjs`, pero en esta copia sí está (línea 24, `'messages/es_CO/paid.md': ['order']`) y también en `MarkdownReplies::MARKERS`. Falta solo regenerar `generated/copy.php`.

## Plan de conexión (para `Module`, no tocado aquí)

Con el interruptor encendido (propuesta de nombre: `BSC_CHAT_PAID_NOTICE`, mismo `flag()` de `Module::configuration`, apagado por defecto), `Module` crea una sola vez, después del cableado de SALE04:

```php
$paid = new OnPaid(
	new WooPaid( $wpdb, $work ),                      // adaptador de PaidLedger
	$orders,                                           // WooOrders de SALE04: status, reserve, bind, pending, release
	self::chat(),                                      // ConversationStore
	self::work(),                                      // UnitOfWork
	self::copy(),                                      // ReplyComposer con paid.md compilado
	static fn( Conversation $thread ) => self::replies()->enqueue_bot( $thread ),
	static fn(): bool => $config['paid_notice'],       // interruptor, apagado por defecto
	wp_generate_uuid4( ... ),
	'COP'
);
add_action(
	'bsc_wompi_payment_verified',
	static function ( int $order_id ) use ( $paid ): void {
		try {
			$paid->handle( $order_id );
		} catch ( Throwable $error ) {
			wc_get_logger()->warning( 'No se pudo confirmar el pago al chat.', array( 'source' => 'bsc-chat', 'order_id' => $order_id ) );
		}
	},
	20
);
```

- Prioridad 20: después de los manejadores del tema en 10 (Meta Purchase, talleres) y antes del GA4 en 90. Da igual el orden respecto a ellos porque `OnPaid` no emite ni modifica nada de eso. Al correr dentro de `bsc_wompi_reconcile_transaction` (bajo `BSC_DB_Lock` del pedido), ya pasaron `payment_complete` y `BSC_Order_Stock::paid`, así que la marca de revisión de stock ya está escrita.
- Debe atrapar `Throwable`, como el hook de Meta: una falla del chat nunca debe romper la conciliación del pago. Si falla, nada queda a medias (la transacción se revierte) y **Corrección (ronda 2):** esa afirmación era falsa en la práctica. La rama `verified` de `bsc_wompi_reconcile_transaction` reemite el hook solo si Wompi vuelve a entregar el mismo evento, y no hay garantía de que lo haga. La red real es `OnPaid::sweep()` (ver «Ronda 2»).
- `self::replies()` debe ser el `ReplyQueue` sobre la misma conexión que `UnitOfWork`: `OnPaid` ejecuta el mensaje y el trabajo dentro de `UnitOfWork::run`.
- Compilar el catálogo: `node tools/build-bsc-chat-copy.cjs`.

## Comandos y resultados

```
$ bash tools/chat-test.sh SALE05 SALE04 F03
Pasaron 3 de 3.
$ bash tools/chat-test.sh                                  (suite completa)
Pasaron 101 de 101.
$ SALE05 diez veces seguidas, y veinte con el ejecutor directo durante el desarrollo
0 fallos
$ bash tools/chat-test.sh --php -l OnPaid.php SALE05.php
No syntax errors detected   (ambos)
$ SALE05 cinco veces seguidas
0 fallos
$ php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist OnPaid.php PaidLedger.php WooPaid.php
sin errores ni avisos
$ php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon <los tres PHP de src>
[OK] No errors
$ bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php
código 0
$ conteo de CR en OnPaid.php, SALE05.php y paid.md
0 en los tres (finales LF)
```

La prueba corrió primero en rojo: `Interface "BSC\Chat\Application\Sales\PaidLedger" not found`. Tras las pruebas no quedan tablas con el prefijo de la suite (consulta a `information_schema`: 0). La lista corre directa e invertida, y el inventario del tema (doble) se compara antes y después de cada escenario.

### Escenarios de `SALE05.php`

| Escenario | Qué comprueba |
|---|---|
| `normal` | Un mensaje `bot` pendiente con el número de pedido, un trabajo `message.send` pendiente, una fila, clave guardada, carrito `ordered`, sin promesa de fecha. |
| `repeat` | Tres avisos repetidos: `duplicate`, un mensaje, un trabajo, misma clave. |
| `mismatch` | Pasarela, moneda, monto, total cero, pendiente, fallido, cancelado, reembolsado, sin fecha de pago, sin aprobación y otra transacción: `unpaid`, cero sentencias sobre el chat y sin efectos. Monto igual y `wompi_wwp` sí acreditan. |
| `ordinary` | Pedido sin marcas o inexistente: `ignored`, cero sentencias del chat. |
| `rebuild` | Marcas sin fila: una fila, carrito `ordered`, recordatorios cancelados, un mensaje, repetir no duplica. |
| `conflict` | Versión de la marca distinta de la fila, cotización de otra versión, vencida, ya tomada por otro pedido, e intento ajeno en curso: `review`, sin mensaje ni clave, carrito intacto, nota única. |
| `approvals` | Segunda aprobación distinta: `review`, sin otro aviso, clave original. Revisión de pago del tema y fila en revisión: sin aviso. |
| `stock` | Con `_bsc_stock_review_required` el texto dice que se revisa el inventario, no habla de despacho ni de fecha, y el módulo no cambia la marca ni el inventario. |
| `advisor` | Hilo con asesora: una sugerencia interna, sin trabajo, clave guardada, repetir no duplica. |
| `off` | Apagado: cero sentencias. |
| `racethr` | El hilo cambia entre la lectura y el mensaje (commit independiente): se relee y se avisa una vez; si no cede en 3 intentos, se revierte la clave y no queda mensaje a medias. |
| `copy` | Plantilla ausente: lanza, sin clave ni trabajo; con la plantilla, el siguiente aviso sale. |
| `nothread` | Hilo borrado: `verified`, clave guardada, sin envío. |
| `lagged` | Lectura atrasada (otro proceso vinculó entre la lectura y la reserva): continúa sin revisión. |
| concurrencia | Dos procesos reales con dos conexiones y una señal de salida simultánea, con fila y sin fila, 5 rondas cada una: un `sent`, un `duplicate`, un mensaje, un trabajo, una fila, carrito `ordered`. |

### Mutaciones (copia en el directorio temporal; el árbol real no se tocó)

| Mutación | Falla en |
|---|---|
| ignorar el resultado de `verify` | «Repetición 0: duplicado» |
| quitar la comprobación de pasarela | «pasarela: no acredita el pago» |
| quitar la comparación de versión | «Versión distinta de la fila: revisión» |
| ignorar a la asesora activa | «Asesora activa: sugerencia» |
| ignorar la revisión de stock | «El texto dice que se revisa el inventario» |
| quitar la comparación de monto | «monto: no acredita el pago» |
| quitar la bandera | «Apagado» |
| quitar la comparación aprobación/transacción | «otra transacción: no acredita el pago» |
| quitar `settled` | «Lectura atrasada: se avisa sin pedir revisión» |
| no cancelar recordatorios al reconstruir | «Los recordatorios se cancelan» |
| aceptar cualquier vínculo existente al reconstruir | `paid_row_missing` |
| ignorar `payment_review` | «Revisión de pago del tema: sin aviso ni clave» |
| ignorar `row.review` | «Fila en revisión: sin aviso ni clave» (agregado tras sobrevivir) |

Una primera versión de la carrera con dos procesos fallaba de forma intermitente: un proceso pedía revisión porque su `reserve` perdía contra el `bind` del otro. Se corrigió con `settled` y se cubrió de forma determinista con `lagged`.

## Criterios de aceptación

1. **Dos avisos idénticos, un mensaje y un registro; con asesora activa, sugerencia.** `repeat`, `normal`, `advisor` y la carrera de dos procesos. El despacho no se presenta en ningún texto.
2. **Captura, texto, redirección, pendiente o aprobación incompatible no acreditan; dos aprobaciones distintas, revisión; sin Purchase adicional.** `mismatch` y `approvals`. `OnPaid` no emite, programa ni modifica ningún Purchase ni notificación del tema; solo lee el pedido.
3. **Normal y adverso con datos sintéticos, suite repetible.** Todo lo anterior, directa e invertida, diez ejecuciones seguidas sin fallos y sin residuos.

## Lo no probado

- **WooCommerce real.** `WooPaid` corre contra la base real, pero `wc_get_order`, `get_date_paid`, `get_meta` y HPOS son un doble. Falta verificar en un sitio real que `read_meta_data( true )` devuelve `_bsc_wompi_approved_id` y `_bsc_stock_review_required` ya escritos cuando corre el hook, y que `row()` con `LEFT JOIN` se comporta igual con el índice real.
- **Monto.** El hook no trae la transacción y el tema no guarda el monto aprobado. `paid_cents` es nulo hoy, así que el monto solo se compara cuando el sitio lo conserve. El tema ya verificó `amount_in_cents` contra el total antes de emitir el hook (`bsc_wompi_transaction_matches_order`), y `OnPaid` exige un total mayor que cero y la moneda. Propuesta: que `bsc_update_order_from_wompi_transaction` guarde `_bsc_wompi_approved_cents`.
- **Ordenamiento real de hooks y de la reserva de stock.** `BSC_Order_Stock::paid` se leyó, no se ejecutó; no hay WordPress ni WooCommerce.
- **Entrega al canal.** La cola queda con el trabajo `message.send` pendiente; el despachador, la ventana de 24 horas de WhatsApp y las plantillas externas no se ejercitaron aquí (CX08 y DB03 cubren esa parte).
- **Wompi real y red.** No se tocaron ni simularon.
- **Catálogo compilado.** `generated/copy.php` no se regeneró (fuera de alcance).

## Deudas de SALE04 que no cerré (y por qué)

1. **Reconstruir el vínculo de un pedido pagado tarde, y las marcas sin fila: hecho** (`rebuild`, `lagged`, carrera). Solo si la cotización sigue viva con la misma versión; si no, `review`. Un pago tardío tras vencer la cotización (por ejemplo, un PSE que tarda más de 30 minutos tras cancelarse el pedido) siempre va a revisión.
2. **Conciliar `failed` antiguos: no hecho.** No lo pide la lista de construcción y no es un efecto del pago: es una limpieza periódica de pedidos fallidos que nadie cancela. El módulo no cancela pedidos por decisión de la ronda 5 de SALE04, y liberar el vínculo sin cancelar dejaría un pedido pagable sin carrito. Requiere una decisión del coordinador y un barrido de `Module::periodic()`. Un pedido `failed` que Wompi acaba aprobando sí queda cubierto: conserva su fila y sigue el camino normal.
3. **Compras por Blocks o Store API que dejan el carrito en `quoted`: no hecho.** El encargo exige que un pedido sin marcas se ignore, y reconciliar por correo o por líneas es inferir identidad desde datos personales con un puerto nuevo. Se propone como ticket aparte con una decisión de privacidad. El riesgo vigente es que la clienta que compró por Blocks reciba un recordatorio de carrito abandonado.
4. **Leer `_bsc_chat_replaces`: no aplica.** La ronda 5 de SALE04 eliminó esa marca.

## Riesgos

- **Dinero.** `OnPaid` no mueve dinero, inventario ni estados. Solo escribe una huella de verificación, el vínculo (con los métodos revisados de SALE04) y un mensaje. El peor fallo es un aviso que no sale (se reintenta) o un pedido que va a revisión sin necesidad (una asesora lo mira).
- **Concurrencia.** La unicidad la da `UPDATE … IS NULL` sobre la fila única del pedido bloqueada por la transacción; el segundo proceso espera el commit del primero y ve la clave. La reconstrucción reutiliza `reserve` y `bind`, que bloquean el carrito con `FOR UPDATE`. El intento de la reconstrucción es función del pedido; un checkout ajeno sobre la misma cotización se distingue por su dueño distinto (`quote_busy`).
- **Dos aprobaciones.** Solo se detectan si la primera ya había escrito la clave. Con una aprobación nueva que el tema ya registró como `review` (`_bsc_payment_review_required`) no se emite el hook de verificación para ella; `OnPaid` solo ve el pedido marcado.
- **Hilo resuelto.** Se avisa igual por el hilo existente; no se reabre ni se cambia de estado.
- **Dato personal.** El mensaje solo lleva el número de pedido. La fila y la nota del pedido no guardan nombre, dirección ni documento.

## Reversión

Eliminar los tres archivos nuevos. No hay migraciones, opciones, rutas ni hooks registrados por este ticket: el hook solo existe si `Module` lo conecta, y apagar el interruptor lo deja inerte. Los pedidos ya confirmados conservan `verified_payment_key` y los mensajes ya enviados; no se borran al desactivar.

## Ronda 2 (CORREGIR de la revisión especializada)

| # | Hallazgo | Cambio | Prueba |
|---|---|---|---|
| 1 | Si `handle()` falla, el tema no reemite el hook | `PaidLedger::pending( $limit, $days )` (puerto y `WooPaid`): filas con `verified_payment_key IS NULL` y `requires_review=0` de los últimos 14 días, las más recientes primero, leídas en páginas de 100 (hasta 10) y filtradas a las de pedido con fecha de pago y transacción aprobada guardada, para que los pedidos pendientes de pago, que son la mayoría de las filas recientes, no agoten el límite. `OnPaid::sweep( int $limit = 50 )` (1 a 200) llama a `handle()` sobre ellas, aísla cada pedido y devuelve conteos por resultado más `failed`. Apagado: no hace ninguna sentencia. | `sweep` |
| 1b | Falla de `confirm` tras `bind` | `bind` ya se confirma en su propia transacción: la fila y el carrito `ordered` quedan y el barrido la encuentra. | `sweep` (con y sin fila) |
| 1c | Plantilla retirada y restaurada | Sin plantilla `handle()` y `sweep()` fallan sin clave ni trabajo; con la plantilla, el primer barrido avisa una vez y el segundo no encuentra nada. | `sweep` |
| 2 | `paid.md` y `GroundingGuard` | Textos nuevos: «Tu pedido {{order}} quedó confirmado. Te escribimos por aquí cuando tengamos novedades.» y, con revisión de stock, «… quedó confirmado y una asesora está revisando el inventario. Te escribe por aquí para contarte cómo sigue.». Sin «pago», sin «envío» ni plazos. La prueba pasa ambas secciones por el `GroundingGuard` real. Una mayúscula inicial en «Ella» disparaba `product`, por eso la frase no la lleva. | `s5_guard` (al arrancar) |
| 4 | Rótulo `Sugerencia:` | Ahora es la sección `@@ suggestion` de `paid.md` (el rótulo interno, que no pasa por el guardia porque no sale a la clienta). `ProcessTurn` y los demás siguen con su rótulo propio: no se tocan archivos ajenos. | `advisor` |
| 4b | `unset( $error )` | Comentario explícito: la falla de cancelar recordatorios se silencia a propósito y lo peor es un recordatorio de más. | revisión |

Marcadores de `paid.md`: siguen siendo solo `order`. Hay tres secciones (`confirmed`, `review`, `suggestion`); `generated/copy.php` debe regenerarse.

### Conexión del barrido y reintento inmediato (plan para `Module`)

- `Module::periodic()` llama a `$paid->sweep( 50 )` con el mismo interruptor del aviso. Es la única red garantizada.
- Opcional, para no esperar al siguiente barrido: en el `catch` del hook, `as_schedule_single_action( time() + 60, 'bsc_chat_paid_sweep', array( $order_id ), 'bsc-chat' )` con un manejador que llame a `$paid->handle( $order_id )` (idempotente). Sin Action Scheduler el barrido cubre el caso.

### Dependencia de CX08 (entrega)

`message.send` debe **releer el pedido al enviar** el aviso de pago: si entre el encolado y el envío hubo un reembolso, un abono parcial o un reembolso parcial, el envío debe detenerse (el texto dice que el pedido quedó confirmado). `OnPaid` solo garantiza que el mensaje se encola una vez; no sigue al pedido después. Anotado como dependencia de CX08.

### Verificación de la ronda

```
$ bash tools/chat-test.sh SALE05 SALE04 F03   -> Pasaron 3 de 3.
$ SALE05 cinco veces seguidas                  -> 0 fallos
$ bash tools/chat-test.sh                      -> suite completa (ver respuesta)
$ phpcs (OnPaid, PaidLedger, WooPaid) / phpstan / --php -l / edges.php -> sin errores
```

Mutación de la ronda: quitar `requires_review=0` del barrido falla en «un segundo barrido no encuentra ni repite nada».

## Integración del coordinador

**Revisión especializada.**
- Ronda 1 dio CORREGIR:
  - el aviso se perdía si fallaba el procesamiento, porque nadie lo reintentaba;
  - la plantilla no pasaba el `GroundingGuard`;
  - el aviso encolado no se revalidaba al enviarse;
  - había textos fuera del catálogo.
- Ronda 2 aplicó los puntos tal como se pidieron, con `sweep()` y la plantilla validada por el guardia. Como no queda ningún hallazgo medio ni alto, el coordinador cierra sin otra ronda y lo registra aquí.

**Ficha.** Se amplió con `Ports/PaidLedger.php` e `Infrastructure/Store/WooPaid.php`, por autorización del coordinador.

**Pendiente de conexión.**
- Colgar el hook `bsc_wompi_payment_verified` con prioridad 20.
- Llamar a `sweep(50)` en `Module::periodic()`.
- Regenerar `generated/copy.php`.

**Dependencias.**
- El tema debe guardar `_bsc_wompi_approved_cents`.
- CX08 debe releer el pedido al enviar el mensaje.
- La migración 017, con índice único en `verified_payment_key`, queda como defensa opcional.
- Faltan los tickets para conciliar los pedidos `failed` antiguos y Blocks.
