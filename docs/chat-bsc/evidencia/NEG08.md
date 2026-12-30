# NEG08 · Cupón de recuperación por regla

Ejecutor: `sonnet-NEG08`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php` ni en el tema. No se creó ningún cupón en la base de bsc.local ni se envió ningún correo.

## Qué hace

Una regla configurable (`RecoveryCouponRule`) y un caso de uso (`OfferRecoveryCoupon`) que **agrega un cupón de uso único al final del segundo recordatorio de carrito** que `RecoverCart::before_send` ya autorizó. Reutiliza `Offer` e `IssueOffer` de MKT12 (presupuesto, uso único, correo de la cuenta, vencimiento, sección crítica) sin tocarlos.

**Regla** (`Domain/Outreach/RecoveryCouponRule`, dominio puro):

| Campo | Qué es |
|---|---|
| `id`, `enabled`, `starts_at`, `ends_at` | Identificador (6 a 32), interruptor y ventana de la regla. |
| `kind` | Solo `percent` o `fixed`: envío gratis, regalo y puntos dobles se rechazan (`invalid_rule:kind`). |
| `value`, `max_spend` | Porcentaje y carrito máximo, o pesos. |
| `max_discount` | **Tope de descuento por cupón**: el peor caso del cupón (`Offer::commitment()`) no puede superarlo, si no la regla no se construye (`invalid_rule:max_discount`). |
| `budget` | **Tope de presupuesto por periodo**: compromiso total; al agotarse ese periodo no emite más. |
| `period_days` (7 a 365) | **Una vez por persona en el periodo.** El tiempo se divide en periodos desde `starts_at`; cada uno es una campaña de `Offer` (`<id>-p<n>`), así que cambia el código y el presupuesto. Además se mira atrás `period_days` días en el diario para que dos periodos consecutivos no den dos cupones seguidos. |
| `valid_days` (1 a 30), `min_gap_hours` (1 a 168) | Vigencia del cupón y espera mínima entre el primer y el segundo mensaje. |

Las cotas duras de `Offer` (≤ 30 %, ≤ $200.000 por persona, ≤ 60 días) siguen mandando; la regla es más estricta. Son valores de **política comercial pendientes de decidir** (ver abajo).

**Elegibilidad** (`why_not`, datos del servidor): `step` entero igual a 2; `first_sent_at` entero y de hace al menos `min_gap_hours`; `recovered` booleano estricto en `false`. Cualquier otro tipo → `error` (nada sale). **Todo lo demás del contexto se ignora** (la prueba pasa `requested_percent`, `discount`, `value`, `message`, `amount` y `max_discount` con 50 % y el cupón sigue siendo de 15 %): el asistente no negocia.

**Caso de uso** `OfferRecoveryCoupon::decorate( $sent, $context )`, nunca lanza, y **el recordatorio siempre sale igual** (si algo falla, sin cupón):

1. `$sent` es un envío autorizado con texto; `user` es una cuenta entera ≥ 1.
2. La regla está encendida y dentro de su ventana y la persona merece el cupón.
3. El texto con el cupón se **ensaya con valores de prueba antes de emitir** (plantilla disponible y mensaje ≤ 1500 caracteres), para no dejar un cupón sin entregar.
4. `journal.begin` anota la intención **antes** de emitir: `new`, `same` (nota de este mismo periodo: se repite el recordatorio con el mismo cupón, sin gastar otra vez) o `recent` (otro cupón dentro del periodo → `period_limit`).
5. `IssueOffer::issue` (permiso, presupuesto, creación). `issued` y `exists` dan cupón; `paused/budget_exhausted` → `budget`; `not_allowed`, `no_email` y el resto → sin cupón.
6. Sin cupón, la nota nueva se retira (la de otro proceso no). Con cupón, se confirma la nota con el código y se agrega la sección `coupon` de la plantilla. Si la confirmación falla, el cupón sale y la nota se queda contando.

Un corte entre anotar y emitir deja una nota sin cupón: esa persona no recibe cupón en el periodo (se yerra hacia dar de menos).

Respuesta: el mismo `$sent` (con `text` ampliado si hubo cupón) más `coupon: { status: added|none, reason, code }`. Razones de «sin cupón»: `not_sendable`, `invalid_user`, `not_second`, `first_missing`, `too_soon`, `recovered`, `error`, `rule_off`, `template_unavailable`, `too_long`, `period_limit`, `budget`, `not_allowed`, `no_email`.

## Archivos (todos nuevos; ningún archivo existente modificado)

| Archivo | Líneas | Nota |
|---|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/RecoveryCouponRule.php` | 206 | Propio de la ficha. |
| `plugins/bsc-chat/src/Application/Outreach/OfferRecoveryCoupon.php` | 246 | Propio de la ficha. |
| `plugins/bsc-chat/tests/integration/NEG08.php` | 776 | Propio de la ficha. |
| `plugins/bsc-chat/messages/es_CO/recovery-coupon.md` | 6 | **Nuevo, fuera de la lista de la ficha** (autorizado por el encargo). Una sección `coupon`; marcadores `code`, `benefit`, `expires`. |

LF en los cuatro (0 CR). Reversión: borrar estos cuatro archivos y esta evidencia; no hay migraciones ni datos escritos.

## Entradas que hay que añadir (no las edité)

1. `tools/build-bsc-chat-copy.cjs`, dentro de `sources`:
   ```js
   'messages/es_CO/recovery-coupon.md': ['code', 'benefit', 'expires'],
   ```
2. `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, en `MARKERS`:
   ```php
   'recovery-coupon'        => array( 'code', 'benefit', 'expires' ),
   ```
3. `plugins/bsc-chat/tests/integration/CON01.php`, `c1_examples()`: **nada**; `code`, `benefit` y `expires` ya existen.
4. Regenerar `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs`. Hasta entonces `MarkdownReplies::render( 'recovery-coupon' )` lanza `unknown_template`, `OfferRecoveryCoupon` devuelve `coupon.reason = template_unavailable` y **el recordatorio sale sin cupón**.

## Verificación

```
bash tools/chat-test.sh MKT11 NEG08 OUT03 MKT10 MKT12 OUT04          → Pasaron 6 de 6.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/NEG08.php → NEG08 OK
bash tools/chat-test.sh --php -l <cada archivo>                       → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <RecoveryCouponRule, OfferRecoveryCoupon, ChooseChannel, CampaignMail>   → sin hallazgos
```
PHPCS: un `phpcs:ignore` acotado (`ExceptionNotEscaped`) en `RecoveryCouponRule` porque el campo del mensaje sale de una expresión regular cerrada. No ejecuté PHPStan ni la suite completa (otros ejecutores editan en paralelo).

Honesto sobre «rojo primero»: las clases se escribieron antes que la prueba. La primera ejecución falló por dos artefactos de la propia prueba (un `isset` sobre un arreglo vacío que el doble dejaba tras retirar una nota); se corrigieron en el doble. Las 12 mutaciones de abajo son la comprobación de que la prueba muerde.

## Qué prueba NEG08 (9 escenarios, directa e invertida, mundo nuevo en cada uno)

`Offer`, `IssueOffer`, `RecoveryCouponRule` y `OfferRecoveryCoupon` reales; la plantilla es la real. Libro de cupones y presupuesto, diario y reloj en memoria, con un canje que imita las reglas de WooCommerce (existe, es suyo, vence, uso agotado). Como `CouponIssuer` es el adaptador real del libro, la prueba comprueba que el doble tiene **exactamente las mismas funciones** que `CouponIssuer::ledger()`.

- `normal`: segundo mensaje, primero enviado hace 25 h, sin recuperar → el texto original va primero e intacto, más código, beneficio («15 % de descuento en compras de hasta $200.000»), «Vence el 17/06/2026» (hora de Bogotá) y «un solo uso»; el resto del recordatorio se conserva; cupón con `usage_limit` 1, `individual`, tipo y monto de la regla, vencimiento a 7 días y 30.000 comprometidos; otra persona no lo canjea, su dueña sí una vez y la segunda se rechaza; cupón de monto fijo.
- `not_eligible`: 12 casos (primer o tercer mensaje, sin primer envío, 19 h, primer envío futuro, ya recuperado, `recovered` dudoso o ausente, paso como texto, cuenta 0 o como texto) → sin cupón, texto igual y **sin rastro** (ni cupón, ni gasto, ni nota); justo a las 20 h exactas sí; estados `blocked`/`cancelled`/`error`, texto vacío y sin texto; regla apagada, sin abrir y cerrada.
- `period`: repetir en el mismo periodo da el mismo cupón sin gastar ni crear otro; a los 22 días (ya en otro periodo) → `period_limit`, sin cupón, sin gasto, sin nota; otra persona sí recibe; a los 31 días recibe otro con otro código y el presupuesto del periodo nuevo, sin tocar el anterior; nota reciente de otra campaña niega, nota de hace 31 días no.
- `budget`: 90.000 de presupuesto y 30.000 por cupón → caben tres; la cuarta recibe el recordatorio sin cupón (`budget`), sin nota, y la campaña queda pausada; quien ya tenía el suyo lo conserva; un periodo nuevo trae presupuesto nuevo; 100 intentos → exactamente 3 cupones y 90.000.
- `rule`: 18 reglas inválidas con el motivo exacto (tope por cupón, 31 %, fijo sobre la cota, envío gratis/regalo/puntos, presupuesto menor que un cupón, periodo, vigencia, espera, identificador, ventana, carrito máximo); límites de periodos (0, 0, 1) y de la ventana (cierre exclusivo); **el asistente no negocia** (contexto con pedidos de 50 %: el cupón sigue siendo 15 %, 200.000 y 30.000).
- `adverse`: sin permiso, sin correo en la cuenta, creación que falla (sin gasto, sin cupón, sin nota; el reintento sale), candado caído, diario que lanza o responde basura (`'maybe'`, `1`, `true`, `[]`, `''`), `abort` que falla, `commit` que falla (el cupón sale y la nota se queda), plantilla rota (sin rastro), texto largo (sin rastro), diario incompleto al construir.
- `race`: dos procesos para la misma persona → mismo código, un cupón, un gasto; nota ajena del mismo periodo → se emite el mismo cupón sin duplicar; si la emisión falla no se retira la nota de otro proceso.
- `contract`: dominio y aplicación no usan WooCommerce, opciones, `$wpdb`, archivos, red ni correo ni conocen la infraestructura; libro con la forma de `CouponIssuer::ledger()`; la regla lee solo `step`, `first_sent_at` y `recovered` del contexto; plantilla con una sección y tres marcadores, sin etiquetas, sin invitar a negociar y diciendo «no se puede cambiar»; `Module.php` no los menciona.
- `residue`: el mundo arranca vacío. No hay disco, base ni red que limpiar.

### Fallos inyectados (12; cada uno aplicado al archivo real, probado y restaurado con `cmp` limpio)

| # | Mutación | Resultado |
|---|---|---|
| N1 | cualquier mensaje merece el cupón (no solo el segundo) | detectada |
| N2 | sin límite de periodo | detectada |
| N3 | mirar atrás 0 días | detectada |
| N4 | la nota no se retira si no hubo cupón | detectada |
| N5 | ignorar `recovered` | detectada |
| N6 | sin espera mínima entre mensajes | detectada |
| N7 | sin ensayo de la plantilla antes de emitir | detectada |
| N8 | sin tope de descuento por cupón | detectada |
| N9 | (no aplicada: ignorar el permiso es del `IssueOffer` de MKT12, que ya tiene su propia mutación M8) | — |
| N10 | se pierde el texto original del recordatorio | detectada |
| N11 | la regla acepta otros tipos de oferta | detectada |
| N12 | un solo periodo para siempre | detectada |
| N13 | retirar también la nota de otro proceso | detectada |

## Plan de conexión (la hace el coordinador; no está hecha)

Flujo del **segundo** recordatorio, solo con el módulo encendido:

1. Árbitro y reserva como hoy: `ArbitrateSend::decide` y `RecoverCart::before_send` (que reserva el contacto y compone el texto).
2. Si `before_send` devuelve `status: send` y es el segundo recordatorio: `OfferRecoveryCoupon::decorate( $sent, array( 'user' => <cuenta de la tienda>, 'step' => 2, 'first_sent_at' => <UTC del primero>, 'recovered' => <bool> ) )`. El texto a enviar es `$resultado['text']`.
3. Enviar y cerrar con `RecoverCart::finished` como hoy. Si el envío falla, el reintento devuelve **el mismo cupón** (código determinista, sin gasto extra).

Piezas pendientes (no están en los archivos de la ficha):

- **El segundo mensaje no existe todavía.** `RecoverCart` recuerda **una sola vez** por versión y motivo, y no lleva la cuenta de mensajes. Hace falta la secuencia (probablemente `Sequence`/`AdvanceSequence`, en curso en MKT08) que dé `step` y `first_sent_at`, y que `recovered` salga de la misma lectura de `RecoverCart` (compra, pago o carrito vaciado). `decorate` solo recibe esos tres datos del servidor.
- **`ReserveContact` bloquea el segundo mensaje.** Reserva una vez por motivo `cart`, persona y semana, y niega cualquier segunda promoción en 7 días móviles. Un segundo recordatorio dentro de la misma semana saldría `already_sent`/`weekly_limit`. Para que el segundo mensaje salga hay que darle su propio motivo o periodo (ampliar `PURPOSES`, fuera de esta ficha) o espaciarlo más de 7 días. Es el bloqueo principal.
- **Libro de cupones real**: `new IssueOffer( ( new CouponIssuer( $secreto, $candado ) )->ledger(), $allowed, $reloj )`, con `$allowed( cuenta, campaña )` que repita permiso comercial, baja e incidencia. Es el mismo cableado de MKT12.
- **Diario** (`begin`, `commit`, `abort`): una fila por persona y campaña de la regla. Propuesta: opción de WordPress o una fila en `bsc_chat_events` (`kind = recovery_coupon`, `dedupe_key = sha256(regla|periodo|cuenta)` único); `begin` debe ser atómico (un solo `INSERT … ON DUPLICATE KEY` o `BSC_DB_Lock::run`) y mirar atrás con `$cutoff` sobre las notas de la persona de **cualquier** campaña de la regla. Sin datos personales: cuenta, campaña, instante y código.
- **Registro de la plantilla** (arriba).
- **Regla en la configuración**: guardar los campos de `RecoveryCouponRule` (`ConfigStore`) y construirla al conectar; una regla inválida debe apagarse sin tumbar el módulo.

## Decisiones de negocio pendientes

1. **Los números de la regla.** Los de la prueba son de ejemplo (15 %, carrito máximo $200.000, tope $30.000 por cupón, $90.000 por periodo, periodo de 30 días, 7 días de vigencia, 20 h entre mensajes). Cuánto, a quién y quién aprueba es del negocio.
2. **Qué cuenta como «periodo».** Aquí son periodos fijos desde `starts_at` más una mirada atrás de `period_days`: un cupón por persona cada `period_days` días, con presupuesto por periodo. Alternativa: presupuesto total de la regla y una mirada atrás pura (habría que dejar de derivar el código por periodo).
3. **Presupuesto por periodo vs. total.** El presupuesto de la regla se reinicia con cada periodo; el total máximo es `budget × periodos`.
4. **Quién recibe el cupón.** ¿También quien dejó un carrito pequeño? No hay carrito mínimo en la regla (el peor caso lo acota `max_spend`).
5. **Cupón a la cotización o al intento fallido.** Se aplica a cualquier origen que llegue como segundo recordatorio; si solo debe ser carrito, se filtra al conectar.
6. **Pago incierto.** `RecoverCart` ya no recuerda en ese caso, así que tampoco hay cupón. Sin decisión pendiente, solo recordatorio.
7. **Texto.** «Además, te dejamos un cupón personal de un solo uso…». Revisión de tono por el equipo.

## No funcionó / no probado

- No se probó con WooCommerce, `CouponIssuer` ni MySQL reales (el libro y el diario son dobles; solo se comprueba que el doble tiene la forma del adaptador real). La atomicidad de `begin` y de la sección crítica queda por probar con el almacén real.
- `MarkdownReplies` real no compone `recovery-coupon` hasta registrar la plantilla; la prueba usa un compositor con las mismas reglas sobre el archivo real.
- No se probó el flujo completo con `RecoverCart` real ni con una secuencia de dos mensajes (no existe; ver «el segundo mensaje no existe todavía»).
- No se ejecutó la suite completa ni PHPStan.
- La mutación «ignorar el permiso» no se aplicó aquí: es de `IssueOffer` (MKT12), que ya la cubre; la prueba solo comprueba que `not_allowed` termina sin cupón, sin gasto y sin nota.

## Riesgos y reversión

- **Cupón entregado sin mensaje.** Si el envío falla después de emitir, el cupón existe y cuenta contra el presupuesto aunque la persona no lo haya visto; el reintento devuelve el mismo código. Si nunca se reintenta, ese compromiso se pierde hasta conciliar.
- **Nota sin cupón.** Un corte entre anotar y emitir deja a esa persona sin cupón durante el periodo (decisión: dar de menos).
- **Dos periodos seguidos.** La mirada atrás de `period_days` evita dos cupones seguidos, pero depende del diario: sin él (o si se pierde) el límite por periodo solo lo da el código por campaña.
- **Reversión:** borrar los cuatro archivos. Si algún día se emitió algo, los cupones y las opciones `bsc_chat_offer_*` de MKT12 se identifican por la campaña `<id>-p<n>`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Bloqueado hasta conectar: el segundo recordatorio necesita MKT08 y un propósito propio en ReserveContact. Decisiones de negocio pendientes: el porcentaje, los topes y el periodo.
