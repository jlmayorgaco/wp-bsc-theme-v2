# OUT06 · Cumpleaños y cupón anual

Ejecutor: `sonnet-OUT06`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. Solo dominio, aplicación y adaptador; **nada conectado** en `Module.php` ni en el tema. Ningún archivo existente se tocó.

## Qué hace

`PlanBirthday` decide **cuándo y a quién** se le muestra el cupón de cumpleaños que ya emitió la tienda. No crea cupones, no sabe el porcentaje ni la vigencia (los lee del cupón real) y no escribe en WooCommerce. Cuatro operaciones:

| Operación | Qué hace |
|---|---|
| `ask( user, thread )` | Pregunta por día y mes, solo si faltan y solo al dueño verificado del hilo. No pide el año. |
| `learn( user, thread, texto, quiere )` | Guarda día y mes voluntarios. Exige que la persona haya dicho que quiere participar, no pisa una fecha existente (válida o rota) y relee lo guardado. |
| `benefit( user, thread )` | Responde «¿tengo cupón de cumpleaños?» a la dueña: código y vencimiento si el cupón es suyo, de este año, sin usar y sin vencer; «ya se usó», «ya venció» o «no tienes» sin código. No reserva ni cuenta como promoción. |
| `before_send` / `finished` | Saludo del día, con la misma secuencia de OUT03/OUT04: verifica, reserva, vuelve a verificar con la reserva tomada, devuelve texto; `finished` cierra (`sent` consume y marca, `failed`/`aborted` liberan, `ambiguous` concilia). |

### Reglas (dominio puro, estáticas en `PlanBirthday`)

- **Día local:** Bogotá (UTC-5, sin horario de verano). 23:59:59 del día 14 todavía no es el 15; 00:00 del 15 sí; 00:00 del 16 ya no.
- **29 de febrero:** el constructor **exige** una regla explícita (`feb28` o `mar1`), sin valor por defecto; cualquier otra cosa lanza `invalid_feb29_rule`. En año bisiesto se celebra el 29 con ambas.
- **Cupón válido:** existe en la tienda y su código coincide con el guardado; `source = birthday`; la marca de año del cupón es el año local actual; pertenece a esa cuenta (`_bsc_email_coupon_user_id`) y a ese correo (restricción de correo única); sin usar (`usage_count < usage_limit`); con vencimiento y `vencimiento > ahora` (justo en el instante exacto ya no vale); código con formato razonable.
- **Marca anual:** `_bsc_birthday_email_year` = año actual → `email_sent` (el correo equivalente ya salió, no se duplica). `_bsc_birthday_chat_year` = año actual → `already_sent`. La marca del chat es propia; la del correo nunca se escribe.
- **Reserva entre canales:** usa el puerto `ContactReservations` existente con clave `sha256('birthday|persona|año')` (una vez al año, de cualquier canal) y su `recent()` de 7 días móviles para el tope semanal. `ReserveContact` no se puede reutilizar: su lista de motivos está cerrada a `cart/repurchase/inactive`.
- **Evidencia:** `ContactFacts::facts( 'birthday', … )`, con origen = inicio del día local (UTC). Sin permiso efectivo → `blocked/commercial_blocked`; baja, incidencia, compra posterior → `skip`; evidencia incompleta, no booleana o caída → `error`. Todo cierra ante duda.
- **Tercero:** toda operación exige que el hilo esté verificado a la cuenta consultada. Un hilo ajeno, sin verificar, inexistente o mal formado recibe `skip/identity` o `skip/invalid`, sin motivo ni código (la prueba comprueba que el código no aparece en ningún resultado que no sea `send`/`benefit`).
- **Canal:** solo `whatsapp`. Instagram y correo → `channel_blocked` (el correo lo sigue haciendo el tema).

## Archivos (todos nuevos)

| Archivo | Líneas | Qué es |
|---|---|---|
| `plugins/bsc-chat/src/Application/Outreach/PlanBirthday.php` | 656 | Caso de uso y reglas (el «dominio» vive aquí como métodos estáticos puros: la ficha no lista un archivo de `Domain` y no creé uno ajeno) |
| `plugins/bsc-chat/src/Infrastructure/Store/BirthdayBenefit.php` | 241 | Adaptador sobre `user_meta` y `WC_Coupon`, solo lectura del cupón |
| `plugins/bsc-chat/messages/es_CO/birthday.md` | 20 | 8 secciones, marcadores `code`, `expires`, `date` |
| `plugins/bsc-chat/tests/integration/OUT06.php` | 871 | 11 escenarios, en memoria, directa e invertida |

No hay diff sobre archivos existentes. LF en los cuatro (0 CR). `git status` muestra otros cambios (APP03, BI05, coordinador) que no son de esta ficha.

### Lo que el adaptador lee y escribe

Lee: `bsc_birthday` (con el parser real del tema cuando está cargado, o una copia equivalente), `_bsc_birthday_email_year`, `_bsc_birthday_coupon_id|code|year`, y del cupón: código, restricción de correo, vencimiento, límite y conteo de uso, `_bsc_email_coupon_source`, `_bsc_email_coupon_user_id`.

Escribe, y nada más (la prueba lo comprueba sobre el código fuente y sobre la lista de escrituras de cada camino):
- `bsc_birthday` = `1904-MM-DD`, solo si la cuenta no tenía fecha, y relee; si no se confirma igual, lo borra y devuelve falso.
- `_bsc_birthday_chat_year` = año, tras un envío confirmado.

## Comandos y resultados

```
bash tools/chat-test.sh OUT06                                  → Pasaron 1 de 1.
bash tools/chat-test.sh OUT06 OUT03 SALE06 OUT04 OUT01 OUT02   → Pasaron 6 de 6.
bash tools/chat-test.sh --php -l <PlanBirthday, BirthdayBenefit, OUT06>   → sin errores de sintaxis
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <2 src>   → sin hallazgos
bash tools/chat-test.sh --php tools/php-vendor/bin/phpstan.phar analyse -c phpstan.neon --memory-limit=1G <2 src>   → [OK] No errors
```

PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). Las suites de las que depende la ficha (OUT03, SALE06) y las de la cola de salida (OUT01, OUT02, OUT04) pasan. No ejecuté la suite completa: hay otros ejecutores editando en paralelo.

### Pruebas (qué demuestra cada escenario)

| Escenario | Qué demuestra |
|---|---|
| `domain` | Lectura de «15/03», «5-3», «15 de marzo», «29 de febrero»; rechazo de 30/02, 31/04, con año, vacío, mes inventado. Bordes del día local en Bogotá. 29 de febrero con las dos reglas, en 2026 y 2028. Regla ausente o inválida y libro incompleto no construyen. |
| `normal` | Sale una vez con el código y «17 de junio de 2026» del cupón real; antes de enviar no se escribe nada; `finished` consume la reserva y solo escribe la marca del chat; repetir (misma instancia u otro proceso) no duplica; cerrar dos veces no hace nada; al año siguiente el cupón de 2026 no vale. |
| `adverse` | 29 condiciones, cada una sin escribir ni dejar reservas abiertas: sin permiso, baja, incidencia, compra, cupón usado, vencido, vence justo ahora, sin vencimiento, año distinto, correo ya enviado, chat ya envió, cupón de otra cuenta, de otro correo, sin restricción de correo, que no es de cumpleaños, código distinto, borrado, sin registrar, formato raro, no es su día, sin fecha, fecha inválida, fecha heredada, evidencia incompleta/no booleana/caída, tienda caída, reservas caídas, correo de la cuenta roto. Hilos ajenos, sin verificar, inexistentes y mal formados; cuenta 0 y negativa; Instagram y correo. Ninguno de los rechazos previos llegó a consultar la evidencia. |
| `race` | Lo que cambia entre la primera lectura y la reserva gana: cupón usado, compra, baja, permiso retirado, incidencia, correo equivalente y cruce de medianoche, todos liberan la reserva. Dos procesos: el segundo cede (`contact_busy`) y luego ve `already_sent`. Tope semanal (con una reserva `sent` o `reconcile` ajena); otra persona no cuenta. |
| `finish` | Fallo libera y permite reintentar; ambiguo concilia y bloquea a todos; abortado libera; resultados ajenos no cierran nada; si la marca del tema falla el envío queda consumido; si la base falla al cerrar queda `reconcile`. |
| `learn` | Sin querer participar no escribe; texto ininteligible, con año o día imposible no guarda; guarda `1904-03-15` y el parser real del tema lo lee; no pisa fecha existente ni rota; 29 de febrero guardado en año bisiesto; el adaptador por sí solo tampoco pisa; guardado que no se confirma se deshace; hilo ajeno o sin verificar ni pregunta ni guarda. |
| `benefit` | Muestra código y vencimiento a la dueña aunque no sea su día, con correo ya enviado y con compra reciente; usado y vencido sin código; año distinto, cupón ajeno o inexistente → «no tienes» sin código; terceros no reciben ni motivo; sin permiso, baja o incidencia no se muestra el código; consultar no escribe ni reserva. |
| `feb29` | De punta a punta, ocho combinaciones de regla, año común/bisiesto y día. |
| `template` | Secciones esperadas, solo los marcadores `code`, `expires`, `date`; sin porcentaje, envío, enlaces ni puntos; no pide año de nacimiento ni edad; `GroundingGuard` real en las secciones que no nombran el cupón; sin plantilla registrada no sale nada y la reserva se libera. |
| `contract` | Las llaves y el formato que el adaptador lee siguen en el código fuente del tema (`emails/bsc-followup-emails.php`); ni el adaptador ni el caso de uso crean, guardan, borran ni modifican cupones, ni codifican el descuento, ni escriben archivos, correo o red; las únicas llaves escritas son `bsc_birthday` y la marca del chat. |
| `residue` | El mundo se reinicia: sin meta, reservas ni escrituras heredadas. Todo en memoria, nada en disco. |

La función `bsc_parse_birthday_month_day` que usa la prueba es la **real del tema**, extraída del archivo con una expresión regular y declarada tal cual. Si alguien la renombra o la mueve, la prueba falla con un mensaje claro.

### Fallos provocados a propósito (mutaciones)

Cada una se aplicó sobre el archivo, se ejecutó la prueba y se restauró (`diff` limpio contra copia). Todas las que se listan hicieron fallar la suite:

| # | Mutación | Resultado |
|---|---|---|
| 1 | Ignorar `_bsc_birthday_email_year` | falla «correo ya enviado este año» y «Correo equivalente en medio» |
| 2 | Quitar la comprobación de que el hilo es de la cuenta | falla «Hilo verificado a otra cuenta», «Hilo ajeno: no guarda», «Tercero 7/th-2» |
| 3 | Vencimiento inclusivo (`<` en vez de `<=`) | falla «vence justo ahora» |
| 4 | Ignorar el cupón usado | falla «cupón usado», «Cupón usado en medio», «Usado» |
| 5 | Invertir la regla del 29 de febrero | falla `domain` y `feb29` |
| 6 | Quitar la segunda lectura del cupón con la reserva en la mano | falla «Cupón usado en medio» |
| 7 | El adaptador pisa una fecha existente | **sobrevivió** (la capa de aplicación ya lo evitaba) → añadí la comprobación directa del adaptador en `learn`; con ella falla «El adaptador no pisa una fecha existente» |
| 8 | Permiso efectivo no obligatorio | falla «sin permiso», «Permiso retirado en medio», «Consulta con authorized» |
| 9 | Mostrar un cupón de otra cuenta | falla «cupón de otra cuenta» |
| 10 | Ignorar la marca anual del chat (`_bsc_birthday_chat_year`) | falla «chat ya envió este año» |

## Plantilla: entradas para registrarla (las añade el coordinador; no toqué ninguno de los dos archivos)

`messages/es_CO/birthday.md` → marcadores `['code', 'expires', 'date']`, en dos sitios:

- `tools/build-bsc-chat-copy.cjs`, objeto `sources`:
  ```js
  'messages/es_CO/birthday.md': ['code', 'expires', 'date'],
  ```
- `src/Infrastructure/AI/MarkdownReplies.php`, constante `MARKERS`:
  ```php
  'birthday'               => array( 'code', 'expires', 'date' ),
  ```

Luego `node tools/build-bsc-chat-copy.cjs`. Hasta entonces la prueba usa la réplica `N6Copy` y lo avisa por consola; sin registrar, `PlanBirthday` devuelve `error/copy_failed` y no sale nada. Nota: la plantilla se compila entera (como `reminder`), por eso `PlanBirthday` pasa siempre los tres marcadores, vacíos en las secciones que no los usan.

## Plan de conexión (lo hace el coordinador; nada está hecho)

1. **Bandera.** Colgar de la bandera comercial/seguimiento del módulo (la de CON04/OUT03), apagada por defecto. Apagada, no se instancia nada.
2. **Adaptador.** `new BirthdayBenefit( fn( string $thread ): ?int => … )`. El cierre debe devolver la cuenta **solo si la identidad del hilo está verificada** (`ThreadLinks::identity_of( $thread )`, `customer_id` con `verified_at` no nulo). Hay que confirmar que `customer_id` es el id de usuario de WordPress; si no, mapearlo allí. El libro sale de `->ledger()`.
3. **Caso de uso.** `new PlanBirthday( $adapter->ledger(), $reservations /* Infrastructure\Store\ContactReservations */, $facts /* adaptador de ContactFacts */, $copy /* MarkdownReplies */, $clock, PlanBirthday::FEB29_ON_FEB28 /* decisión de negocio */ )`.
4. **`ContactFacts`.** El adaptador (pendiente desde OUT03) debe aceptar el motivo `birthday`: su docblock hoy lista `cart`, `repurchase`, `inactive`. Con `birthday`, `purchased` significa «compró desde el inicio del día local» (`origin_at`). Si el adaptador rechaza motivos desconocidos, todo cierra (bloqueo comercial), que es lo correcto.
5. **Barrido diario** (watchdog/`periodic`, una vez por día local, tras el barrido de correo del tema): para las cuentas con hilo verificado cuyo día y mes coinciden hoy (incluida la regla del 29 de febrero), llamar `before_send( user, thread )`; si `status === 'send'`, encolar `text` por WhatsApp y después `finished( resultado, 'sent'|'failed'|'ambiguous' )`. Por volumen, buscar con `meta_query` por `-MM-DD` como hace el tema, más la cuenta con hilo.
6. **Dispatcher de respuestas.** En el turno de la clienta: «¿tengo cupón de cumpleaños?» → `benefit( user, thread )`; «quiero participar» → `ask`; la fecha que escriba, con la confirmación explícita de participar → `learn( …, true )`. Resultados `skip`/`blocked`/`error` → nada que decirle (o pasar a una asesora); no se explica por qué.
7. **Correo del tema (cambio en `emails/bsc-followup-emails.php`, fuera de esta ficha).** Hoy `bsc_process_birthday_followup_emails()` solo mira `_bsc_birthday_email_year`. Para no duplicar cuando el chat saluda primero, debe consultar también `_bsc_birthday_chat_year` **o** pasar por la misma reserva `sha256('birthday|persona|año')` con un filtro como `bsc_cart_reminder_allowed` (OUT03). Sin eso el chat sí evita duplicar al correo (lee `_bsc_birthday_email_year`), pero el correo no evita duplicar al chat.
8. **Admin.** El botón «reset birthday email» de Pedidos/Clientes (`admin/bsc-customers-page.php`, borra `_bsc_birthday_email_year`) reabre el correo del año. Decidir si también debe borrar `_bsc_birthday_chat_year`.
9. **OPS02.** `_bsc_birthday_chat_year` y `bsc_birthday` (si la escribió el chat) son datos de la cuenta: incluirlos en exportación y borrado.

## Decisiones de negocio pendientes

1. **Quién emite el cupón.** Hoy el cupón nace en el mismo paso que el correo (`bsc_process_birthday_followup_emails`: crea, envía, y solo si el correo sale marca `_bsc_birthday_email_year`; si falla, borra el cupón). Por eso, en la práctica, **cuando hay cupón del año casi siempre ya hay correo**, y el saludo por chat no sale (no se duplica). El chat sirve sobre todo para **consultar** el cupón y para recoger día y mes. Si negocio quiere que el chat sea un canal real de saludo, hace falta que el tema separe «emitir el cupón» de «mandar el correo» (p. ej. la bandera de correo de cumpleaños apagada y un emisor que no envíe), o que el chat llame al emisor del tema. Esta ficha **no** crea cupones ni conoce el 10 %/7 días.
2. **Regla del 29 de febrero.** `feb28` o `mar1`; el constructor no tiene valor por defecto. Mi sugerencia: 28 de febrero. Además, el correo del tema solo coincide con `-02-29` en años bisiestos (LIKE `-MM-DD`), así que **quien nació el 29 de febrero hoy no recibe nada en año común**: un hueco del tema, no del chat.
3. **Año marcador.** El tema exige `AAAA-MM-DD`. El chat guarda `1904-MM-DD` (bisiesto, para aceptar el 29). Consecuencias: la ficha de la cuenta (`<input type="date">`) mostrará 1904 y el admin de clientes también. Alternativas: un campo propio sin año (`bsc_birthday_md`) que el tema aprenda a leer, o aceptar `0000-MM-DD`. Decidir.
4. **Guardar la fecha activa el correo.** `bsc_process_birthday_followup_emails` envía a **cualquier cuenta con `bsc_birthday`**, sin mirar consentimiento comercial. Por eso `learn` exige que la persona haya dicho que quiere participar, y el texto de `ask_date` lo dice. Revisar con negocio/legal que guardar la fecha por chat equivale a querer el correo.
5. **Compra del día.** La ficha pide volver a mirar compra antes de salir; lo hice (una compra desde el inicio del día local frena el saludo, no la consulta). Pero comprar el día del cumpleaños y no ver el saludo puede ser indeseable. Puede quitarse con una línea en `before_send`.
6. **¿Cuenta para el tope semanal?** Usé el límite de 7 días móviles de las reservas comerciales: si la persona recibió otra promoción esa semana, el saludo no sale ese día (y el día ya pasó). Alternativa: tratarlo como beneficio de servicio sin tope. Decidir.
7. **Consulta del cupón exige permiso efectivo.** Conservador: sin permiso comercial, con baja o con incidencia abierta, ni siquiera la dueña ve el código por chat (lo tiene en su correo). Si negocio prefiere responderle siempre a la dueña verificada, es quitar el bloqueo en `benefit()`.
8. **Plantilla de WhatsApp.** El saludo es proactivo: fuera de la ventana de 24 h necesita una plantilla aprobada por Meta (META06), que no existe. Los textos de `birthday.md` son una propuesta, y no repiten el porcentaje.
9. **Franja horaria.** El saludo sale cualquier hora de ese día local; negocio puede querer una franja (por ejemplo 9:00–19:00); `ContactPolicy` ya tiene `within_hours` para el flujo general, pero este caso no pasa por él.

## Lo que no se pudo probar

- WordPress, WooCommerce y MySQL reales: `get_user_meta`, `update_user_meta` y `WC_Coupon` son dobles (sin `save`, `delete` ni `set_*`, para que cualquier escritura de cupón falle). El comportamiento de `WC_Coupon::get_date_expires()` con la zona horaria del sitio y de `get_usage_count()` con cupones cobrados a medias queda sin probar contra WooCommerce real.
- La reserva real (`Infrastructure\Store\ContactReservations`): se probó con un doble que cumple el puerto; la concurrencia de dos procesos reales ya está cubierta por OUT03 para ese almacén.
- `MarkdownReplies` real y el catálogo generado (no incluye `birthday`).
- Turno completo con `ProcessTurn`, cola de salida y entrega por canal.
- El adaptador de `ContactFacts` y de identidad (`ThreadLinks::identity_of`) reales.

## Lo que no funcionó

- Mi primera versión de la segunda lectura revisaba el cupón **antes** que la evidencia, así que un cupón usado durante la lectura de evidencia pasaba. La prueba de carreras lo detectó; ahora el cupón y el reloj se releen de último, lo más cerca posible del envío.
- `GroundingGuard` rechaza cualquier sección que nombre «cupón» (violación `price`) y «BSC» (`product`): está hecho para borradores del modelo, no para texto fijo con datos del servidor. Solo pasan por él las secciones que no nombran el cupón (`ask_date`, `saved`, `unclear`).
- Mi regex de «no pide el año» tropezó con «cumpleaños» (contiene «años»); ahora usa límites de palabra.
- La mutación 7 sobrevivió a la primera versión de la prueba porque la capa de aplicación ya impedía pisar la fecha; añadí la comprobación directa del adaptador.
- PHPCS dio 2 errores de Yoda, 1 de alineación y 1 de arreglo asociativo en `MONTHS`; corregidos.
- Un par de reemplazos con scripts auxiliares apuntaron a una ruta equivocada del directorio temporal; no afectó a ningún archivo del repositorio (los scripts no se guardan en él).

## Riesgo y reversión

- **Riesgo bajo.** Nada conectado. El adaptador escribe solo dos metas de usuario y solo cuando se lo piden; no toca cupones. El riesgo operativo está en las decisiones 1 y 4: sin el cambio del tema (plan, punto 7) el correo no respeta la marca del chat, y guardar la fecha por chat activa el correo de cumpleaños de esa cuenta.
- **Reversión:** borrar los cuatro archivos y esta evidencia. Si el chat llegó a guardar fechas, quedan como `1904-MM-DD` en `bsc_birthday` (identificables por el año 1904) y como `_bsc_birthday_chat_year`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Plantilla birthday registrada (fuentes, MARKERS, ejemplo expires en CON01); ficha ampliada. Pendiente: conexión, y decisiones de negocio 1-6 de la evidencia (separar emisión del cupón del correo, año marcador, consentimiento del correo del tema, 29 de febrero).
