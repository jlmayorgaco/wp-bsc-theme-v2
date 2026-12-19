# SALE08 · Cierre conversacional con aprobación explícita

Estado: entregado para revisión (dinero, concurrencia, envíos a clientas). No está marcado como aprobado. Ejecutor: sonnet-SALE08. Rama `MVP2`, sin comandos Git que cambien estado.

## Resumen

Dos casos de uso nuevos en `Application/Sales`, sin tocar archivos ajenos.

- **`ConfirmSelection`** decide, sin modelo y sin escribir, qué hacer con un turno de cierre.
  - La oferta vigente es la cotización activa del hilo (`CartStore::current`). Sus líneas se citan solo con referencias cerradas: `l1`, `l2`… (posición) o `p<producto>` cuando el producto tiene una sola línea. Un nombre libre («crema»), una referencia fuera de la cotización o una forma inesperada se aclaran, nunca se aceptan.
  - La propuesta (`{lines:[{ref,quantity?}], remove:[ref]}`) solo cambia lo que nombra. «Quiero dos cremas, sin el tónico» es `lines:[{l1,2}]` y `remove:[l2]`.
  - El «sí» lo decide el servidor (`affirms`: el mensaje entero es una aceptación; «sí pero…» y «no, sí» no lo son), y solo vale con una propuesta pendiente de la misma cotización y la misma versión.
  - Aclaran, sin escribir nada: `no_context`, `offer_expired`, `version_changed`, `stock_changed`, `ambiguous_variant`, `unknown_reference`, `invalid_quantity`, `invalid_proposal`, `empty_selection`.
  - Un precio distinto no se aprueba: se vuelve a cotizar con el precio de hoy y la clienta aprueba el resultado.
  - Una petición humana (inyectada, CX02) detiene la venta.
  - Existencias y petición humana llegan como funciones inyectadas.
- **`AssistCheckout`** aplica la decisión en **una** transacción (`UnitOfWork::run`).
  - Cotizar usa `QuoteCart` tal cual, con sus versiones del hilo y de la cotización.
  - El estado de la venta son eventos internos del hilo, que la clienta no puede escribir: «Propuesta de selección · cotización X vN», «Selección aprobada por la clienta · cotización X vN» y «Venta detenida…».
  - Un turno repetido encuentra esos eventos y no crea nada: ni cotización, ni evento, ni mensaje. Esto incluye la **misma propuesta repetida** (`duplicate`, cero escrituras), por pedido del coordinador; la clienta no recibe el texto otra vez.
  - **Nunca prepara ni comparte enlaces.** Tras la aprobación pasa el hilo a una asesora (`checkout_ready`), que usa `PrepareLink` y `ShareLink`, con su validación de titular, versión, precio e inventario y su rechazo de un segundo envío. `LinkRules` exige un hilo `Human` con propietario, así que el asistente no puede compartir y no se hace pasar por asesora.
  - Autonomía (closure `level`): con `Suggest` nada sale a la clienta. El borrador y, al aprobar, la selección completa quedan como evento interno `Sugerencia:` y el hilo pasa a la asesora (`assistant_suggestion` o `checkout_ready`). Con un nivel automático el texto sale como mensaje `bot` y el hilo solo pasa a una asesora al aprobar o ante una petición humana.
  - Un texto que el guardia rechaza, una plantilla ausente o cualquier excepción deshacen el turno y devuelven `failed` (el llamador pasa a una asesora). Un conflicto de versiones devuelve `conflict`.
  - Los resultados son `none`, `handoff`, `clarify`, `proposed`, `approved`, `duplicate`, `discarded`, `conflict` y `failed`, con `delivery` `none`, `sent` o `suggested`.
- **`messages/es_CO/confirm-selection.md`** tiene secciones `confirm`, `repriced`, `approved`, `ask`, `ask_options`, `ambiguous`, `expired`, `outdated`, `stock` (a la clienta) y `suggestion`, `selection` (rótulos internos). El único marcador de plantilla es `options`, una lista que arma el servidor con `[[name:REF]]` y `[[price:REF]]`. Ninguna sección promete precio, existencias ni plazo. Se evitaron palabras que el guardia lee como política («cambió», «cambio»).

## Archivos y diff

Todos son nuevos (`git diff` no los muestra; usar `git add -N`). No se modificó ningún archivo existente.

| Archivo | Líneas | Contenido |
|---|---|---|
| `plugins/bsc-chat/src/Application/Sales/ConfirmSelection.php` | 430 | Decisión de la selección. |
| `plugins/bsc-chat/src/Application/Sales/AssistCheckout.php` | 393 | Efectos, autonomía y textos. |
| `plugins/bsc-chat/messages/es_CO/confirm-selection.md` | 50 | Plantilla nueva. |
| `plugins/bsc-chat/tests/integration/SALE08.php` | 1327 | 13 escenarios en memoria y 7 sobre MySQL desechable, más dos procesos. |

## Comandos y resultados

```
$ bash tools/chat-test.sh SALE08                      (primero en rojo)
Class "BSC\Chat\Application\Sales\ConfirmSelection" not found    -> Fallaron: SALE08
$ bash tools/chat-test.sh SALE08 SALE04 SALE05 F03 ADM19
Pasaron 5 de 5.
$ SALE08 cinco veces seguidas
0 fallos
$ tablas con el prefijo de la suite tras correr
0
$ bash tools/chat-test.sh                             (suite completa)
Pasaron 104 de 105.   Fallaron: ADM19
```

Segunda ejecución de la suite completa, con ADM19 ya corregido: **103 de 105**. Fallan **ADM20** («dentro de la petición el archivo se lee una vez») e **IA25** («ruta no registrada POST /pause»). Ambas quedan fuera de este ticket: ADM20 es el trabajo en curso en `Module`/`Secrets` y IA25 comprueba el montaje de `Module`, que esos trabajos modifican a la vez. SALE08, SALE04, SALE05, F03 y ADM19 pasan (5 de 5).

```
$ bash tools/chat-test.sh --php -l ConfirmSelection.php AssistCheckout.php SALE08.php
No syntax errors detected   (los tres)
$ phpcs --standard=phpcs.xml.dist ConfirmSelection.php AssistCheckout.php
sin errores ni avisos
$ phpstan analyse -c phpstan.neon --memory-limit=1G <los dos de src>
[OK] No errors
$ bash tools/chat-test.sh --php plugins/bsc-chat/tests/architecture/edges.php
código 0   (Application no importa Infrastructure)
$ conteo de CR en los cuatro archivos
0 en todos (finales LF)
```

La suite en memoria se ejecuta directa, invertida y repetida en el mismo proceso, con firmas de estado iguales. La parte MySQL arranca como SALE04 y SALE05 (`BSC_CHAT_TEST_DB_*`, prefijo propio, `001_tables.php`), corre directa, invertida y otra vez, y borra sus tablas al terminar.

### Base MySQL desechable (almacenes reales)

Pila real: `ChatStore`, `Db\CartStore`, `Db\UnitOfWork`, `AuditStore`, `ReplyQueue`, `Encryption`, y la acción real `QuoteCart`, `ConfirmSelection` y `AssistCheckout`. Son dobles el catálogo y las existencias (`Sale08Shop`), el guardia (el `GroundingGuard` real) y el aviso al equipo. Las escrituras se cuentan sobre el registro de sentencias de `wpdb`.

| Escenario | Qué comprueba |
|---|---|
| `normal` | Propuesta: la tabla de líneas queda en `v2` con `1x2@5000000`, un evento, un mensaje y un trabajo `message.send`. «Sí, dale»: misma cotización, un evento de aprobación, hilo `waiting/checkout_ready`, dos envíos en total y ningún enlace. |
| `repeat` | La propuesta repetida y, tras aprobar y reabrir el hilo, el «sí» y la propuesta repetidos emiten **cero** sentencias de escritura. El turno con el hilo en espera se descarta. Cotización, eventos, mensajes y trabajos quedan iguales. |
| `version` | Una asesora recotiza (`QuoteCart` real, `v2`) y el «sí» aclara: sin aprobación, sin cotizar y el hilo sigue con el asistente. |
| `changes` | Precio nuevo: `v2` a `7000000`, texto con `$70.000`, sin aprobar. Existencias en cero: aclara sin tocar la cotización. Cotización vencida (`expires_at` en el pasado): aclara. Sin propuesta: aclara. |
| `human` | Deriva (`waiting/customer_request`), cotización intacta, venta detenida, y un «sí» posterior no la revive. |
| `supervised` | Nada `bot`, nada `agent`, cero trabajos, un `Sugerencia:` interno y `waiting/assistant_suggestion`. |
| `rollback` | El guardia rechaza **después** de cotizar: `failed`, y cotización, eventos, trabajos y hilo vuelven al estado inicial con el `UnitOfWork` real. |
| dos procesos | 4 rondas con dos conexiones y la misma señal de salida. **Mismo «sí»:** un `approved` y un perdedor, un evento, misma cotización, un solo cambio de estado, un mensaje y un trabajo. **Mismo «sí» con precio distinto:** una sola propuesta, la cotización pasa a `v2` una vez (no `v3`) con un evento. **Misma propuesta:** una sola, `v2` una vez, un evento, un mensaje y un trabajo. |

Mutaciones sobre la base: quitar el duplicado de propuesta, aceptar un turno obsoleto y quitar la transacción hacen fallar la suite.

### Escenarios de `SALE08.php`

| Escenario | Qué comprueba |
|---|---|
| `normal` | «Dos cremas, sin tónico»: una cotización nueva v2 con la crema ×2, texto con nombre y precio del catálogo, sin marcadores, sin enlaces, sin mensajes de asesora. Luego «sí, dale» aprueba, no cotiza otra vez y pasa a una asesora. |
| `remove` | Quitar una línea conserva la otra con su cantidad. Vaciar la selección aclara y no cotiza. |
| `quantity` | Cambiar cantidad conserva la otra línea. Cantidades 0, 21, −1, `'2'`, 1.5 aclaran. Sin cantidad conserva la actual. Sin existencias para la cantidad aclara. |
| `ambiguous` | `p3` con dos presentaciones aclara y lista solo esas. `l2` exacta sigue. Ocho referencias ajenas y seis formas inválidas aclaran sin cotizar. |
| `nocontext` | «Sí» sin cotización, con cotización sin propuesta y tras una venta detenida aclara. «Sí pero…», «no», «no, sí», «mejor no, listo» y preguntas no son aceptación (`none`, sin escrituras). |
| `expired` | Cotización vencida: «sí» y una propuesta aclaran sin aprobar ni cotizar. |
| `changes` | Producto agotado aclara y nombra solo lo afectado. Precio nuevo vuelve a cotizar con el precio de hoy (texto con `$60.000`, sin `$50.000`), no aprueba el viejo y, con el nuevo visible, la aprobación vale. Todo agotado aclara. |
| `human` | Con una propuesta abierta, «prefiero hablar con una asesora» deriva (`customer_request`), deja la venta detenida, no cotiza ni aprueba. Un «sí» posterior no la revive. |
| `repeat` | El mismo turno repetido se descarta sin escribir. «Sí» y «dale, listo» repetidos devuelven `duplicate` sin escribir. Una sola aprobación registrada. La misma propuesta dos veces: una cotización, un evento, el texto se repite. |
| `version` | Cotización recotizada por una asesora o de otro identificador: aclara y muestra lo vigente. Turno calculado con un hilo anterior: se descarta. |
| `supervised` | Con `Suggest`: nada `bot` ni `agent`, `sends = 0`, borrador interno con la selección, hilo en espera. La asesora toma el hilo y usa `PrepareLink` y `ShareLink` reales: un envío. Repetirlo da `conflict` y sigue habiendo un envío y una cotización. Aprobar y aclarar tampoco envían. |
| `copy` | Cada sección pasa por el `GroundingGuard` real. Una promesa de precio a mano la rechaza. |
| `rollback` | El guardia rechaza tras cotizar: `failed`, y cotización, mensajes y estado vuelven al inicio. |

### Mutaciones (copia en el directorio temporal; el árbol real no se tocó)

Las 14 mutaciones fallan. Una, la de quitar el ancla de `affirms`, sobrevivió al principio y se cubrió agregando «no, sí» y «mejor no, listo».

| Mutación | Falla en |
|---|---|
| `affirms` sin ancla | «no, sí no es una aceptación» (tras agregar el caso) |
| ignorar la versión | «version: pide aclarar» |
| ignorar `approved` | «un sí repetido no escribe nada» |
| ignorar existencias al aceptar | «sin existencias pide aclarar» |
| ignorar el cambio de precio | «el precio nuevo se vuelve a proponer» |
| ignorar la petición humana | «human: deriva» |
| ignorar la autonomía | «sugerencia, no envío» |
| cotizar siempre | «sin cantidad conserva la actual y no cotiza» |
| no escribir la venta detenida | «un sí posterior no revive la venta» |
| repetir el evento de propuesta | «un solo marcador de propuesta» |
| ignorar existencias en la propuesta | «sin existencias para la cantidad» |
| aceptar referencia fuera de rango | «una referencia ajena a la oferta no pasa» |
| ignorar la ambigüedad | «pide aclarar sin cotizar» |
| ignorar el guardia | «un texto rechazado por el guardia falla» |

## Criterios de aceptación

1. **«Quiero dos cremas, sin el tónico» conserva la selección. Repetir la aceptación no crea una orden. En modo supervisado la asesora confirma el envío.** `normal`, `remove`, `quantity`, `repeat` y `supervised`. No hay creación de órdenes en este código: la orden nace en el checkout. El asistente cotiza una vez, y repetir el «sí» o el envío no escribe nada nuevo.
2. **«Sí» descontextualizado, oferta vencida o cambio de inventario o precio exigen aclarar. Una petición humana detiene la venta.** `nocontext`, `expired`, `changes`, `version` y `human`.
3. **Normal y adverso con datos sintéticos, suite repetible.** En memoria y sobre MySQL desechable, directa, invertida y repetida, sin tablas residuales y con 14 mutaciones en memoria y 3 sobre la base.

## Plan de conexión (para `ProcessTurn` y `Module`, no tocados aquí)

1. **Marcadores de la plantilla.** Registrar `'confirm-selection' => array( 'options' )` en `MarkdownReplies::MARKERS` y `'messages/es_CO/confirm-selection.md': ['options']` en `tools/build-bsc-chat-copy.cjs`, y regenerar con `node tools/build-bsc-chat-copy.cjs`. La prueba usa un compositor que lee el `.md` real con ese único marcador.
2. **Cableado en `Module` (con un interruptor apagado por defecto):**

```php
$selection = new ConfirmSelection(
	$carts,                                                    // Db\CartStore
	$catalog,                                                  // BscCatalog
	self::chat(),                                              // ConversationStore
	$clock,                                                    // Clock (ronda 2: ventana de la propuesta)
	$can_fulfill,                                              // el mismo Closure que usa QuoteCart
	static fn( string $text ): bool => $hatch->is_request( $text )   // EscapeHatch de CX02
);
$assist = new AssistCheckout(
	$selection,
	$quote,                                                    // el QuoteCart ya cableado
	self::chat(),
	self::work(),                                              // la misma conexión que CartStore
	self::copy(),
	$clock,
	static fn( Conversation $t ): AutonomyLevel => $policy->level( Intent::Buy->value, $channel( $t ) ),
	static fn( string $draft, array $results ): bool => $guard->check( $draft, $results )['ok'],
	$notify,                                                   // los mismos closures que ProcessTurn
	$enqueue
);
```

3. **En `ProcessTurn`**, antes de `respond()` y después de `EscapeHatch`, para las intenciones `buy`, `explore` y `confirm` con una cotización viva: llamar a `$assist->handle( $id, $team, $generation, $version, $text, $proposal )`. Si el estado es `not_applicable` (ronda 2; antes `none`), seguir el flujo normal. Con `handoff`, `clarify`, `proposed`, `approved`, `duplicate` o `discarded` el turno ya está resuelto, sin otro envío. Con `failed` o `conflict`, tratar como `action_or_classification_unavailable` (pasar a una asesora).
4. **El `proposal` lo arma el adaptador del modelo** con una herramienta que expone `ConfirmSelection::items( $cart )` (referencias `l1…`) y devuelve `{lines, remove}`. Sin esa herramienta, `proposal` queda nulo y solo se atienden los «sí».
5. **Botón de la asesora.** No hace falta nada nuevo: abre el hilo (`Waiting`), lee el evento `Sugerencia:` (o el mensaje enviado) y usa `PrepareLink` y `ShareLink`. Si cambia la cotización, ya invalidan los enlaces.

## Lo no probado

- **`CheckoutStore`, `PrepareLink` y `ShareLink` sobre MySQL.** El envío de la asesora se prueba con las acciones reales, pero sobre el doble en memoria de `Checkout` (como SALE02); no con `Db\CheckoutStore`, que exige el perfil cifrado de la identidad. No hay ninguna ruta del asistente que los use.
- **Existencias y catálogo reales.** `Sale08Shop` es un doble; `BscCatalog` y el chequeo de existencias del tema no se ejercitaron.
- **Perdedor de la carrera.** La prueba exige que haya exactamente un `approved` y que el otro proceso termine en `discarded`, `conflict`, `failed` o `duplicate`, sin efectos; no fija cuál de ellos, porque depende de en qué momento lee el hilo.
- **EscapeHatch con la cola real.** `ConfirmSelection` usa `is_request` del `EscapeHatch` real, con dobles de cola y horario.
- **Texto compilado.** `generated/copy.php` no se regeneró (fuera de alcance). La prueba lee el `.md` con un compositor propio, no `MarkdownReplies`.
- **El modelo.** No hay llamada a ningún proveedor: la propuesta estructurada es una entrada.

## Riesgos y límites

- **Dinero.** No hay ruta que cobre, reserve o cree pedidos. El asistente cotiza (precios de este momento, sin reservar existencias) y no comparte enlaces. El peor fallo es una cotización de más (expira en 30 minutos) o una aclaración innecesaria.
- **Aprobación en modo supervisado.** Con `Suggest` el hilo pasa a la asesora tras la propuesta y el asistente deja de atender. El «sí» posterior lo lee la asesora y es ella quien confirma el envío. No se escribe evento de aprobación porque no lo decide el asistente. El código del evento de aprobación solo se usa con autonomía automática o cuando el hilo vuelve al asistente.
- **Aprobación sin asesora.** En automático, el envío del enlace nunca es automático: `LinkRules` exige un propietario `Human`. Hacerlo automático requeriría un actor del sistema y cambios en `LinkRules`/`ShareLink` (archivos ajenos). No se hizo.
- **Estado en eventos internos.** Se leen los últimos 40 mensajes (`WINDOW`). Una conversación con más de 40 mensajes entre la propuesta y el «sí» pierde la propuesta y se aclara: falla segura, nunca aprueba de más.
- **Texto largo.** Una cotización con muchas líneas puede superar el límite de 700 caracteres del guardia o los 1988 del mensaje: el turno falla (`failed`) y lo atiende una asesora.
- **`safe_label`.** Repite el filtro de `GiftFinder` y de `Advise` (deuda ya anotada en CAT06).

## Reversión

Eliminar los cuatro archivos nuevos. No hay migraciones, opciones, rutas ni hooks registrados por este ticket: sin el cableado de `Module` el código queda inerte. Los eventos internos ya escritos permanecen en el hilo como notas del sistema y no se borran al desactivar.

## Ronda 2 (revisión: CORREGIR)

Cambios solo en `ConfirmSelection.php`, `AssistCheckout.php` y `SALE08.php`. La plantilla no cambió.

1. **El «sí» responde solo a una propuesta que la clienta pudo ver (alto).** `ConfirmSelection::state()` ahora devuelve `valid`. Una propuesta vale si: (a) su texto se entregó (el primer mensaje saliente tras el evento está en `Sent`, `Delivered` o `Read`); (b) no hubo después otro mensaje saliente del bot ni de una asesora, notas incluidas; (c) la generación del hilo es la del evento (cualquier cambio de estado, reapertura incluida, la invalida); (d) no pasaron `MAX_AGE` = 7200 s. El evento lleva ahora ` g<generación> t<epoch>` (el mensaje no tiene marca de tiempo). Con autonomía `Suggest` no sale nada, así que `AssistCheckout::propose()` ya no escribe el evento de propuesta. Fuera de esas condiciones el «sí» recibe `clarify`/`no_context` («¿Me confirmas qué productos…?») y no cotiza ni aprueba. Probes A, B y C del revisor están en `SALE08.php` (memoria y MySQL, escenarios `pending`).
2. **`stock` (medio).** Se entrega con `handover=true`: el hilo pasa a `waiting` (motivo `stock_changed`) con aviso, como promete el texto. Probe D, en memoria (`changes`) y MySQL (`db inventario`).
3. **`duplicate` (bajo-medio).** Si el texto de la propuesta no se entregó, la repetición ya no es duplicado: se reenvía el texto sin cotizar otra vez. Si se entregó, la primera repetición es `duplicate` sin escrituras y a partir de la segunda repetición de la clienta (`REPEATS` = 2 mensajes suyos tras la propuesta) el resultado es `handoff`/`repeated_proposal` a una asesora, con aviso.
4. **`not_applicable` (bajo).** Un «sí», «ok» o «dale» sin cotización viva ni propuesta abierta devuelve `not_applicable`, sin escrituras; `ProcessTurn` sigue su flujo. Lo que antes era `none` (texto que no es selección) también se llama `not_applicable`. Con la propuesta abierta y la cotización vencida se sigue aclarando `offer_expired`.

**Contrato.** El constructor de `ConfirmSelection` recibe además `Clock` (cuarto argumento); `marker( 'proposed', … )` recibe generación e instante. El plan de cableado de arriba ya lo refleja.

**Verificación (ronda 2).**
- Rojo primero: tras escribir las pruebas, `SALE08` falló en `pending: propuesta que la clienta nunca vio` y en las de entrega (con el código anterior el «sí» aprobaba).
- `bash tools/chat-test.sh SALE08 SALE04 SALE05 F03`: 4 de 4. SALE08 cinco veces seguidas: pasa. Suite completa: 105 de 105.
- PHPCS limpio (con `phpcbf` en tres líneas de docblock), PHPStan sin errores, `tests/architecture/edges.php` en 0, `php -l` limpio, 0 CR.
- Mutaciones (9, todas muertas): sin exigir entrega, sin exigir ausencia de mensaje posterior, sin generación, sin ventana, la sugerencia deja evento, stock sin derivar, sin handoff en la segunda repetición, «sí» sin cotización aclara, duplicado aunque no se entregó.

**Sin probar / riesgos.** La ventana usa el reloj del servidor al proponer; los eventos de propuesta anteriores a esta ronda (sin ` g… t…`) tienen generación 0 y hora 0, así que quedan inválidos (el «sí» se aclara): efecto deseado, pues no hay despliegue previo. «Entregado» depende de que `ReplyQueue` marque `Sent` antes del «sí»; en la prueba MySQL se simula con un `UPDATE` de `delivery`, no con el worker real. Reversión: quitar los tres archivos y su cableado (no hay migraciones).

## Integración del coordinador

**Revisión estándar**
- Ronda 1 dio CORREGIR:
  - un «sí» aprobaba sin contexto o una propuesta que la clienta no había visto;
  - `stock` prometía una asesora y no derivaba;
  - `duplicate` no respondía;
  - un «ok» sin cotización viva se interpretaba.
- Ronda 2 aplicó todos los puntos tal como se pidieron. Como no queda ningún hallazgo medio ni alto, el coordinador cierra sin otra ronda y lo registra aquí.

**Integración**
- Registré `confirm-selection` (`options`) en `MarkdownReplies::MARKERS` y en `build-bsc-chat-copy.cjs`.
- `SALE08 NEG07 NEG06 F03` pasa 4 de 4.

**Pendiente de conexión**
- `ProcessTurn` debe llamar a `ConfirmSelection` solo con una cotización viva.
- Hay que pasarle `Clock`.
- Hay que regenerar `generated/copy.php`.
- La asesora prepara y comparte el enlace (`LinkRules` exige un hilo humano).
