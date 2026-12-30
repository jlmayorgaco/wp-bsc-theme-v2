# MKT12 · Oferta de campaña

Ejecutor: `sonnet-MKT12`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php` ni en el tema. Ningún archivo existente se tocó.

## Qué hace

Adjunta a una campaña una oferta con vigencia y presupuesto, y la entrega a cada persona como un cupón de WooCommerce de un solo uso.

| Tipo | Cupón de WooCommerce | Compromiso de presupuesto (peor caso) |
|---|---|---|
| `percent` | `percent`, con `maximum_amount` = carrito máximo | `ceil(porcentaje × carrito máximo / 100)` |
| `fixed` | `fixed_cart` | el valor |
| `free_shipping` | `fixed_cart` de 0 con `free_shipping` | el costo de envío máximo que se asume |
| `gift` | `percent` 100 limitado a `product_ids` y 1 ítem | el costo máximo del regalo |
| `double_points` | **no es cupón** | 0; `IssueOffer` devuelve `unsupported` sin efectos |

Reglas:
- **Un código distinto por persona.** El código es `BSC-` + 12 hex de `HMAC(secreto, campaña|cuenta)` (WooCommerce lo guarda en minúsculas). Es determinista: repetir devuelve el mismo cupón (`exists`), sin crear otro ni gastar presupuesto; nadie deduce el de otra persona.
- **Uso único.** `usage_limit = 1`, `usage_limit_per_user = 1`, restringido al correo de la cuenta (el que ya tiene la tienda, nunca lo que la persona escriba), `individual_use` (no se combina con otros cupones, para que el peor caso sea de verdad el peor caso) y con vencimiento = `min(emisión + días, cierre de la campaña)`.
- **Releer lo guardado.** Tras `save()` el adaptador vuelve a leer el cupón y compara código, tipo, monto, límites, correo, vencimiento, envío gratis, uso individual y marcas. Si algo no coincide lo borra y falla; la reserva se libera.
- **Presupuesto.** Se compromete el valor máximo al emitir, no al usar. Si el compromiso no cabe, la campaña **se pausa** (`paused/budget_exhausted`, persistente entre procesos) y no se emite más. Al emitir el último que cabe también se pausa (`exhausted = true`). Quien ya tiene su cupón lo sigue viendo y usando.
- **Permiso.** `IssueOffer` recibe `$allowed( cuenta, campaña )` y exige `true` estricto; si falla o lanza, no se emite nada. No sustituye a `ContactPolicy`: es la última comprobación antes de comprometer dinero.
- **Cota dura del dominio** (no es la política comercial): porcentaje ≤ 30 %, compromiso ≤ $200.000 por persona, vigencia ≤ 60 días, presupuesto ≤ $100 M.
- **Sección crítica.** Toda la emisión corre dentro de `atomic` (un candado inyectado por campaña). El contador se suma ANTES de crear el cupón y se resta si falla: ante un corte el error es contar de más, nunca emitir de más.

## Archivos (todos nuevos)

| Archivo | Líneas |
|---|---|
| `plugins/bsc-chat/src/Domain/Outreach/Offer.php` | 163 |
| `plugins/bsc-chat/src/Application/Outreach/IssueOffer.php` | 224 |
| `plugins/bsc-chat/src/Infrastructure/Store/CouponIssuer.php` | 308 |
| `plugins/bsc-chat/tests/integration/MKT12.php` | 850 |

No hay diff sobre archivos existentes (`git status` los muestra como no rastreados). LF en los cuatro. Reversión: borrar estos cuatro archivos y esta evidencia. Si algún día se emitió algo, quedan cupones `_bsc_offer_*` y opciones `bsc_chat_offer_*` (sin autocarga) que se identifican por prefijo.

## Cómo se crean y validan los cupones hoy en el tema (solo lectura)

- Creación: `bsc_create_followup_coupon()` en `emails/bsc-followup-emails.php` (`WC_Coupon` + `set_*` + `save()`, un cupón por correo, `usage_limit 1`, `set_email_restrictions`, `set_date_expires`, marcas `_bsc_email_coupon_*`). Solo acepta `source` `birthday` o `inactive` y exige correo y un valor de `discount_type` fijo, así que **no se puede reutilizar** para campañas sin editarlo; CouponIssuer usa la misma API y marcas propias `_bsc_offer_*`.
- Canje de puntos: `plugins/bubble-points/ajax/redeem.php` crea cupones `fixed_cart` con `wp_insert_post` (otro camino, no se toca).
- Validación en checkout: `inc/ajax/coupons-actions.php` (`bsc_apply_coupon`) delega en `WC()->cart->apply_coupon()` y solo añade traducción de errores y una comprobación de vencimiento. Es decir, uso único, correo, vencimiento y carrito máximo los hace WooCommerce.
- OUT06 (evidencia): el chat no crea cupones de cumpleaños; los crea el tema junto con el correo. MKT12 es el primer camino del chat que crea cupones, y solo de campaña. No toca el de cumpleaños.

## Comandos y resultados

```
bash tools/chat-test.sh MKT12 MKT01 SALE05 OUT06                     → Pasaron 4 de 4.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT12.php → MKT12 OK
bash tools/chat-test.sh --php -l <los 4 archivos>                    → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <3 archivos de src>   → 0 errores, 0 advertencias
```
PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). No ejecuté PHPStan ni la suite completa (otros ejecutores editan en paralelo). La suite no usa MySQL, WordPress ni disco: opciones, usuarios y `WC_Coupon` son dobles en memoria, así que **no se creó ningún cupón en bsc.local**.

## Qué prueba MKT12 (8 escenarios, directa e invertida, mundo nuevo en cada uno)

- `domain`: compromisos (incluido redondeo hacia arriba), vencimiento recortado por el cierre, ventana de emisión exclusiva al cierre, 21 ofertas inválidas, secreto corto y libro incompleto.
- `normal`: 20 personas, 20 códigos distintos; cada uno lo canjea su dueña una vez y la segunda se rechaza (también en mayúsculas); el correo de otra persona se rechaza; repetir (misma o nueva instancia) devuelve el mismo cupón sin gastar; vence exactamente al último segundo; vencido no se reemite; el cierre de la campaña recorta la vigencia.
- `kinds`: porcentual con carrito máximo, regalo con producto obligatorio, envío gratis sin descuento, puntos dobles `unsupported` sin efectos.
- `budget`: se agota y pausa, la pausa persiste en otro proceso, quien ya tiene cupón lo conserva, otra campaña no se afecta, `reserve` protege el tope por sí solo, 100 intentos con presupuesto para 15 emiten exactamente 15.
- `adverse`: cuenta 0/negativa, sin permiso, correo roto o cuenta inexistente, antes y después de la ventana, 5 fallos de WooCommerce (`save` lanza, lanza tras guardar, límite/correo/vencimiento guardados mal) sin cupón a medias ni gasto y con reintento limpio, WooCommerce caído, borrado imposible (el cupón dudoso queda visible), opciones congeladas, registro por persona imposible, código ocupado por un cupón ajeno, candado que falla, permiso que lanza o devuelve algo distinto de `true`, y proceso aparte sin WooCommerce (`woocommerce_unavailable`).
- `race`: dos «procesos» con presupuesto para uno → gana uno; misma persona en dos procesos → un cupón; reserva huérfana tras un corte → el reintento no cuenta doble; todas las escrituras del contador ocurren con el candado tomado.
- `contract`: el adaptador no usa `$wpdb`, `wp_insert_post`, `update_post_meta`, archivos, red ni correo; crea con `new \WC_Coupon()` + `save()`; sus `set_*` están en el creador del tema o en la lista de la API de WooCommerce y el doble implementa todos; dominio y aplicación no conocen WooCommerce; `Module.php` no menciona `IssueOffer`.
- `residue`: el mundo arranca vacío. Invariantes en cada escenario: todo cupón de uso único, un correo, vence, descuento bajo el tope, contador no negativo, ningún candado abierto.

### Fallos inyectados (14; cada uno aplicado al archivo real, probado y restaurado con `cmp` limpio)

| # | Mutación | Resultado |
|---|---|---|
| M1 | `usage_limit` 0 | detectada |
| M2 | sin restricción de correo | detectada |
| M3 | tope de presupuesto con 20.000 de holgura | **sobrevivió** (la pausa de `IssueOffer` enmascaraba la reserva) → añadí la prueba directa de `reserve`; ahora detectada («la tercera no cabe») |
| M4 | no pausar al agotar | detectada |
| M5 | no liberar la reserva si falla la creación | detectada |
| M6 | mismo código para todas las personas | detectada |
| M7 | ignorar el cierre de la campaña en el vencimiento | detectada |
| M8 | ignorar el permiso | detectada |
| M9 | no releer lo guardado | detectada (`corrupt_limit`) |
| M10 | no devolver el cupón existente | detectada |
| M11 | emitir fuera de la sección crítica | detectada |
| M12 | tope de porcentaje 100 | detectada |
| M13 | compromiso sin redondeo hacia arriba | detectada |
| M14 | no borrar el cupón que no pasa la relectura | detectada |

## Plan de conexión (lo hace el coordinador; nada está hecho)

1. **Bandera** propia (propuesta `BSC_CHAT_CAMPAIGN_OFFERS`), apagada por defecto; apagada, no se instancia nada.
2. **Secreto**: una constante de al menos 32 caracteres en la configuración (no en el repositorio), para `CouponIssuer`. Si falta, no se conecta.
3. **Candado**: `fn( string $resource, Closure $work ) => BSC_DB_Lock::run( $resource, $work )` (`includes/class-bsc-db-lock.php`, `run( $resource, $callback, $timeout = 5 )`). Si el candado no se obtiene debe lanzar, no ejecutar sin exclusión. Sin candado real, dos procesos pueden pasarse del presupuesto.
4. **Fábrica** en `Module::resolve()`: `$issuer = new CouponIssuer( $secret, $lock ); $issue = new IssueOffer( $issuer->ledger(), $allowed, $clock );`. `$allowed( int $user, string $campaign ): bool` debe devolver `true` solo con permiso comercial efectivo vigente, sin baja ni incidencia (`ContactFacts`/`ContactPolicy`, como OUT03). `$user` es la cuenta de la identidad verificada del hilo (`ThreadLinks::identity_of`, `verified_at` no nulo), nunca un dato escrito por la persona.
5. **Dónde se llama**: el despachador del trabajo `held` de MKT01/OUT02 (aún no existe, es la decisión 2 de MKT01), justo antes de componer el texto: `issue()`; con `issued` o `exists` el texto lleva el código y la fecha de `expires_at`; con `paused`, `closed`, `skip`, `unsupported`, `invalid` o `error` no sale la oferta (y no se explica por qué). El resultado `exhausted = true` debe pausar la campaña de MKT01.
6. **Pausa de la campaña**: `Campaign` (MKT01) no tiene estado `paused`; hoy la pausa vive solo en la opción `bsc_chat_offer_pause_<campaña>`. Hace falta que el planificador de MKT01 consulte `IssueOffer::state( $offer )['paused']` antes de programar o enviar, o añadir ese estado a `Campaign`. No toqué `Campaign`.
7. **Dónde vive la `Offer`**: la ficha no define almacenamiento de la oferta; hoy es un objeto en memoria. Para adjuntarla a la campaña hace falta una columna o tabla (migración propia, p. ej. `campaign_offers`) o guardarla en la campaña; el coordinador decide.
8. **Plantilla**: texto de oferta aparte (con `code` y `expires`); no la creé (las fichas de plantilla son del coordinador, ver OUT06 para el patrón de registro en `build-bsc-chat-copy.cjs` y `MarkdownReplies::MARKERS`). El texto no debe repetir el porcentaje ni prometer más que el cupón.
9. **OPS02**: los cupones llevan `_bsc_offer_user_id` y el correo en la restricción; la exportación y el borrado de datos de la cuenta deben contemplarlos. Las opciones `bsc_chat_offer_p_*` solo guardan un hash.
10. **Conciliación**: tarea periódica que recalcule `bsc_chat_offer_spent_*` desde los cupones `_bsc_offer_commit` y avise de diferencias (hoy el contador puede quedar por encima de lo real tras un corte; nunca por debajo).

## Decisiones de negocio pendientes

1. **Tope de descuento.** La cota dura del dominio (30 % / $200.000 por persona / 60 días / $100 M) es de seguridad, no política. Negocio decide el tope real por campaña y por persona, y si se permite 100 % salvo regalos.
2. **Vigencia.** Días desde la emisión y si se recorta al cierre de la campaña (así lo hace hoy). El cumpleaños usa 7 días; cuántos para campañas.
3. **Quién aprueba.** Quién fija presupuesto y valor, y si hace falta una segunda aprobación sobre un monto. Hoy cualquier llamada con una `Offer` válida emite; no hay flujo de aprobación (lo cubriría ADM16/NEG08, que esta ficha desbloquea).
4. **Reanudar una campaña pausada.** Hoy la pausa es permanente hasta borrar la opción a mano; falta definir quién reanuda y con qué presupuesto nuevo.
5. **Porcentual con carrito máximo.** WooCommerce no topa el descuento de un porcentual; el único límite posible es `maximum_amount`, que **rechaza** carritos mayores en vez de recortar el descuento. Alternativa: cupón fijo. Decidir cuál es mejor para la clienta.
6. **Envío gratis.** WooCommerce no topa el costo del envío cubierto; el «máximo» del compromiso es una estimación. Decidir si se limita por tarifas fijas o por zona.
7. **Regalo.** Funciona como cupón del 100 % sobre un producto que la clienta debe agregar; no lo agrega solo. Decidir si basta, y quién cubre el costo del producto si cambia de precio.
8. **Puntos dobles.** Sin soporte: `bubble-points` no tiene hoy multiplicador. Requiere un cambio en el tema y definir si cuenta como presupuesto.
9. **No combinable.** Se usa `individual_use`. Si negocio quiere sumarlo con otros cupones, el peor caso del presupuesto deja de ser el valor del cupón.
10. **Cupón y devoluciones.** Qué pasa con el cupón cuando se cancela o reembolsa el pedido (WooCommerce restituye el uso según su configuración; no probado aquí).
11. **Mayúsculas.** WooCommerce guarda el código en minúsculas; el texto al cliente puede mostrarlo en mayúsculas (se aceptan ambas).

## Lo que no se pudo probar

- WooCommerce real: `WC_Coupon`, `wc_get_coupon_id_by_code`, `wc_format_coupon_code`, `get_option` y demás son dobles. `m12_redeem()` imita las reglas de canje (existe, vence, uso agotado, correo, carrito máximo, producto), pero **no es el checkout de WooCommerce**: que un cupón de uso único se rechace de verdad al segundo canje depende de WooCommerce con `usage_limit = 1` y de que la orden descuente el uso al completarse (por estado de orden, no al pagar). Falta una prueba contra WooCommerce real en una base desechable. Tampoco se probó el comportamiento de `set_date_expires` con zona horaria del sitio, el uso por correo con alias, ni el recuento de uso con pagos pendientes.
- Concurrencia real: el candado es un doble; la exclusión entre procesos reales (`BSC_DB_Lock`) no se ejercitó, y `add_option` como cerrojo por persona depende de que la tabla `options` tenga índice único (lo tiene en WordPress).
- Que el adaptador `ContactFacts`/`ThreadLinks` real entregue la cuenta y el permiso correctos; aquí `$allowed` es un doble.
- Cualquier texto o envío: no hay plantilla ni despachador.

## Lo que no funcionó

- Mi primera comprobación de «no manda correo» buscaba el texto `mail(` y detectaba `email(`; la cambié por nombres de funciones de correo reales.
- M3 sobrevivió a la primera versión de la prueba (la pausa de `IssueOffer` tapaba el tope de `reserve`); añadí la prueba directa de `reserve`.
- PHPCS dio 6 errores y 1 advertencia en la primera pasada (descripciones cortas de docblocks, excepciones con variables sin escapar, alineación); corregidos. Quité los detalles del mensaje de las excepciones del adaptador: ahora solo llevan un código fijo.
- La prueba pasó a la primera con todos los escenarios, lo que me hizo desconfiar: por eso las 14 mutaciones.

## Riesgo

Bajo mientras no se conecte: ningún archivo existente cambia y nada llama a `IssueOffer`. El riesgo real aparece al conectar: dinero (el presupuesto es de compromiso, y el contador es una opción de WordPress, no una tabla con índice), concurrencia (depende del candado) y que WooCommerce se comporte como asume el doble. Por eso necesita revisión especializada y la prueba contra WooCommerce real antes de producción.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Antes de producción: la revisión especializada y una prueba contra el checkout real de WooCommerce en una base desechable. Pendiente: el estado paused en Campaign, dónde guardar la Offer, el candado BSC_DB_Lock y las 11 decisiones de negocio de la evidencia (tope de descuento, vigencia y quién aprueba, entre otras).
