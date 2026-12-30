# MKT11 · Respaldo por correo

Ejecutor: `sonnet-MKT11`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php` ni en el tema. Ningún correo real: el transporte es un doble en memoria y `mu-plugins/bsc-local-safety.php` no se tocó.

## Qué hace

| Pieza | Responsabilidad |
|---|---|
| `ChooseChannel` (`Application/Outreach`) | Elige **un** canal por persona y campaña: WhatsApp primero; correo si no hay autorización de WhatsApp **o** el canal no admite el envío, y solo con autorización de correo y dirección válida. Reserva la elección (atómica, compartida entre procesos), la vuelve a comprobar con la reserva en la mano y se cierra con el resultado del envío. Deja el motivo de cada decisión en una bitácora inyectada. |
| `CampaignMail` (`Infrastructure/Notify`) | Arma y entrega el correo: texto aprobado de la campaña + pie con el enlace de baja (plantilla `campaign-mail`), cabecera `List-Unsubscribe`, texto plano UTF-8. Valida destino, texto, asunto y enlace antes de tocar el transporte. Resultado `sent`, `failed` o `ambiguous`, los mismos valores que consume `ChooseChannel::finish()`. |

Reglas de `ChooseChannel::choose( $campaign, $person )` (`status`: `chosen`, `done`, `busy`, `reconcile`, `none`, `error`):

- **Orden de la evidencia:** `withdrawn` → `issue_open` → WhatsApp (`whatsapp_authorized` y `whatsapp_sendable`, y no descartado) → correo (`email_authorized` y `email_present`, y no descartado) → `none` (`no_authorization` si ninguno de los dos está autorizado, `channel_blocked` si hay autorización pero ningún canal utilizable). Baja e incidencia ganan aunque ambos canales estén autorizados.
- **Cierra ante duda:** clave ausente o no booleana, o lectura que lanza → `error`; nada sale y no queda reserva.
- **Un solo canal:** la reserva es por campaña y persona, nunca por canal. Si salió por correo y luego llega la autorización de WhatsApp, sigue siendo correo (`done`). Si otro proceso tiene la reserva → `busy`; si un envío anterior quedó incierto → `reconcile` (no se reenvía por el otro canal).
- **Carrera:** `current` → `claim` (solo una fila libre cambia de titular) → segunda lectura de la evidencia. Una baja o un cambio del canal utilizable que llegó en medio libera la reserva (`none/withdrawn` o `none/changed`).
- **Resultado del envío (`finish`):** `sent` consume; `failed` libera y, si fue WhatsApp, lo **descarta** para esa persona y campaña (el reintento sale por correo); `aborted` libera sin descartar; `ambiguous` y cualquier otro valor → conciliación. Un cierre que falla en la base deja la reserva abierta (`reconcile`), no la libera a ciegas.
- **Sin autorización de ninguno:** `none/no_authorization`, sin envío, sin reserva y con el motivo en la bitácora (`:none:no_authorization`). Si la autorización llega después, la persona se puede elegir (no se perdió el turno).

`CampaignMail::send( $to, $body, $unsubscribe_url, $subject = '' )`: rechaza como `failed` (sin llamar al transporte) dirección con saltos, comas o sin formato; texto vacío, de más de 1000 caracteres (el de `Campaign::MAX_BODY`), con etiquetas o caracteres de control; enlace de baja que no sea HTTPS o lleve espacios o comillas; asunto largo o con saltos. El transporte responde `true`/`'sent'` (salió), `'failed'` (no salió con certeza) o cualquier otra cosa (incierto → `ambiguous`); una excepción del transporte también es `ambiguous`.

## Archivos (todos nuevos; ningún archivo existente modificado)

| Archivo | Líneas | Nota |
|---|---|---|
| `plugins/bsc-chat/src/Application/Outreach/ChooseChannel.php` | 353 | Propio de la ficha. |
| `plugins/bsc-chat/src/Infrastructure/Notify/CampaignMail.php` | 159 | Propio de la ficha. |
| `plugins/bsc-chat/tests/integration/MKT11.php` | 578 | Propio de la ficha. |
| `plugins/bsc-chat/messages/es_CO/campaign-mail.md` | 8 | **Nuevo, fuera de la lista de la ficha** (autorizado por el encargo). Secciones `subject` y `footer`; un solo marcador, `url`. |

LF en los cuatro (0 CR). `git status`: los cuatro aparecen como no rastreados. Reversión: borrar estos cuatro archivos y esta evidencia; no hay migraciones ni datos escritos.

## Entradas que hay que añadir (no las edité)

1. `tools/build-bsc-chat-copy.cjs`, dentro de `sources`:
   ```js
   'messages/es_CO/campaign-mail.md': ['url'],
   ```
2. `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, en `MARKERS`:
   ```php
   'campaign-mail'          => array( 'url' ),
   ```
3. `plugins/bsc-chat/tests/integration/CON01.php`, `c1_examples()`: **nada**; `url` ya existe.
4. Regenerar `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs`. Hasta entonces `MarkdownReplies::render( 'campaign-mail' )` lanza `unknown_template` y `CampaignMail` devuelve `failed/template_unavailable` (no sale nada).

## Verificación

```
bash tools/chat-test.sh MKT11 NEG08 OUT03 MKT10 MKT12 OUT04          → Pasaron 6 de 6.
bash tools/chat-test.sh --php plugins/bsc-chat/tests/integration/MKT11.php → MKT11 OK
bash tools/chat-test.sh --php -l <cada archivo>                       → sin errores de sintaxis (6 archivos de las dos fichas)
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <ChooseChannel, CampaignMail, RecoveryCouponRule, OfferRecoveryCoupon>   → sin hallazgos
```
PHPCS no revisa `tests/` (excluido por `phpcs.xml.dist`). No ejecuté PHPStan ni la suite completa (otros ejecutores editan en paralelo).

La primera ejecución de la prueba salió **en rojo**: un dato de evidencia faltante devolvía `none/error` en lugar de `error` (corregido con `refusal()`). Honesto: las clases se escribieron antes que la prueba, así que no es «rojo primero» en el sentido estricto; las mutaciones de abajo son la comprobación de que la prueba muerde.

## Qué prueba MKT11 (8 escenarios, directa e invertida, mundo nuevo en cada uno)

Datos sintéticos; libro de reservas, evidencia, transporte de WhatsApp y de correo en memoria; plantilla real.

- `normal`: WhatsApp autorizado y utilizable → solo WhatsApp (repetir no reenvía); sin WhatsApp autorizado y con correo autorizado → un correo con destino, asunto de la plantilla, texto de la campaña, pie con el enlace de baja, `List-Unsubscribe` y texto plano UTF-8; WhatsApp autorizado pero no utilizable → correo con motivo `whatsapp_unavailable`.
- `none`: sin ninguna autorización → `none/no_authorization`, nada sale, sin reserva y con el motivo en la bitácora; la autorización posterior permite elegir; correo autorizado sin dirección y WhatsApp no utilizable → `channel_blocked`; bitácora caída no cambia la decisión.
- `blocked`: baja e incidencia con ambos canales autorizados; 6 claves × 3 formas de dato malo (ausente, texto, entero) y lectura que lanza → `error` sin envío; referencias mal formadas; libro incompleto.
- `one_channel`: salió por correo y llega WhatsApp → sigue correo; WhatsApp falla con certeza → reintento por correo, una sola vez y un solo mensaje entregado; WhatsApp incierto → conciliación, sin correo; correo con fallo claro → reintento sale; 4 respuestas dudosas del transporte (`'maybe'`, `null`, `false`, `0`) y una excepción → conciliación sin reenvío; personas y campañas independientes.
- `race`: dos procesos (uno gana, el otro `busy`, el perdedor no puede cerrar, cerrar dos veces no cuenta dos); **otro proceso reserva entre la lectura y el reclamo** (el perdedor cede); abandonar libera sin descartar el canal; incierto concilia; baja entre la primera lectura y la reserva; canal que cambia en medio; cierre que falla en la base.
- `mail_safety`: 14 entradas peligrosas (dirección con salto/coma/vacía, texto con etiqueta/control/largo, enlace sin HTTPS/con espacio/comilla/vacío, asunto con salto/largo) → `failed` y **el transporte nunca se llama**; plantilla rota; marcador no autorizado; asunto propio; cuerpo de 1000 caracteres con el pie al final.
- `contract`: ni `ChooseChannel` ni `CampaignMail` usan `wp_mail`, `$wpdb`, opciones, archivos ni red; la aplicación no conoce la infraestructura; la plantilla tiene exactamente `subject` y `footer`, solo el marcador `url`, sin etiquetas y sin prometer descuentos; `Module.php` no los menciona.
- `residue`: el mundo arranca vacío (sin reservas ni envíos heredados). No hay disco, base ni red que limpiar.

### Fallos inyectados (12; cada uno aplicado al archivo real, probado y restaurado con `cmp` limpio)

| # | Mutación | Resultado |
|---|---|---|
| M1 | sin segunda lectura con la reserva en la mano | detectada («baja en medio») |
| M2 | correo sin exigir autorización de correo | detectada |
| M3 | ignorar que otro ganó el reclamo | **sobrevivió** (la lectura previa de `current` ocultaba la carrera) → añadí «otro proceso reserva entre la lectura y el reclamo»; ahora detectada |
| M4 | resultado incierto libera la reserva | detectada |
| M5 | WhatsApp fallido no se descarta | detectada |
| M6 | ignorar la baja | detectada |
| M7 | ignorar que WhatsApp no admite el envío | detectada |
| M8 | no dejar el motivo en la bitácora | detectada |
| M9 | sin cabecera `List-Unsubscribe` | detectada |
| M10 | excepción del transporte tratada como fallo (se reintentaría) | detectada |
| M11 | sin validar la dirección | detectada |
| M12 | sin pie con el enlace de baja | detectada |

## Plan de conexión (la hace el coordinador; no está hecha)

Orden en el envío de una campaña, por persona, solo con el módulo encendido:

1. `ArbitrateSend::decide` (tope, prioridad, grupo de control, horario). Si no es `send`, no sigue.
2. `ChooseChannel::choose( $campaign, $person )`. Solo `chosen` autoriza a enviar; `$campaign` debe cumplir `^[A-Za-z0-9-]{8,64}$` y `$person` ser la clave seudónima de 64 hexadecimales (la misma HMAC que usa `ReserveContact`).
3. Si `channel` es `whatsapp`: el camino actual de `ScheduleCampaign` / `TemplateChannelAdapter`. Si es `email`: `CampaignMail::send( $correo, $texto, $enlace_de_baja )`, con el correo resuelto por el servidor desde la cuenta (no se guarda en la reserva).
4. `ChooseChannel::finish( $campaign, $person, 'sent' | 'failed' | 'ambiguous' | 'aborted' )` con el resultado del canal.

Piezas pendientes (no están en los archivos de la ficha):

- **Libro de reservas** (`claim`, `current`, `settle`, `rejected`, `reject`): propuesta, igual que OUT03, una fila de `bsc_chat_events` por reserva (`kind = campaign_channel`, `dedupe_key = ChooseChannel::key(...)` único, estados `held|sent|reconcile|released`) y los canales descartados en la misma fila. `claim` debe ser un único `INSERT … ON DUPLICATE KEY UPDATE` donde solo una fila `released` cambia de titular. Sin datos personales: clave, canal y token.
- **Adaptador de evidencia** (`facts( $campaign, $person )`), booleanos estrictos: `withdrawn`, `issue_open` (los mismos que `ContactFacts`), `whatsapp_authorized` (`ConsentStore`), `whatsapp_sendable` (`ChannelPolicy`: ventana, plantilla aprobada, número válido), `email_authorized` y `email_present`. Una falla técnica debe ser una excepción (→ `error`), nunca un `false`.
- **Transporte de correo** `deliver( $to, $asunto, $cuerpo, $cabeceras )`: un envoltorio de `wp_mail` con la misma instrumentación que `bsc_marketing_reminder_send` del tema (filtro `wp_mail` + acción `wp_mail_failed`): `'failed'` si nunca se llamó a `wp_mail` o avisó de error, `true` si aceptó, otra cosa si devolvió falso sin avisar. Hoy ese envoltorio solo acepta los motivos `cart`, `repurchase` e `inactive`; hace falta uno para campañas (cambio en `emails/`, fuera de esta ficha).
- **Enlace de baja de correo**: el tema no tiene ninguno. Hace falta una URL firmada por persona que dispare `WithdrawConsent` para el canal de correo; sin ella `CampaignMail` no puede enviar (rechaza `invalid_unsubscribe`).
- **Barrido de conciliación**: el equivalente de `ReserveContact::reconcile_stale` para estas reservas (pasar a conciliación lo abierto, resolver y purgar). Sin él una reserva abierta por un proceso caído bloquea esa campaña para esa persona.
- **Registro de la plantilla** (arriba) y, si se quiere, `Campaign::CHANNEL` hoy es solo `whatsapp`: la campaña debe poder declarar que admite respaldo por correo.

## Decisiones de negocio pendientes

1. **Qué es «autorización de correo».** Propuesta heredada de OUT03: autorizado salvo baja. Alternativa más estricta: casilla expresa de comunicaciones comerciales. Aquí es una evidencia booleana; la definición es del negocio.
2. **Texto del correo.** Se reutiliza el texto de WhatsApp de la campaña (≤ 1000 caracteres, con «BAJA»). En un correo esa palabra no sirve: el pie añade el enlace, pero conviene un texto propio por canal o quitar «BAJA» del correo.
3. **Asunto.** Por defecto «Una novedad de BSC para ti». ¿Cada campaña trae el suyo (y quién lo aprueba)?
4. **Fallo de WhatsApp en caliente → correo.** Hoy un `failed` claro de WhatsApp descarta el canal y el reintento sale por correo. Es la lectura de «el canal no admite el envío»; si el negocio prefiere no escribir por correo a quien eligió WhatsApp, basta no descartar (cambiaría `finish`).
5. **Horario del correo.** El árbitro aplica 9:00–19:00 Bogotá a todo; un correo no lo necesita, pero se deja igual por coherencia.
6. **Límite de 7 días y reservas por motivo.** `ReserveContact` solo conoce los motivos `cart`, `repurchase` e `inactive`; una campaña no cuenta en ese límite. Si el negocio quiere que el correo de campaña cuente contra el tope semanal entre canales, hay que ampliar `PURPOSES` (fuera de esta ficha) o depender del árbitro (que ya cuenta 1 promoción por persona cada 7 días).

## No funcionó / no probado

- M3 sobrevivió la primera vez (ver arriba); corregida la prueba, no el código.
- No se probó contra `bsc_chat_events`, MySQL, `wp_mail`, SMTP ni `wp_mail_failed` reales: el libro y el transporte son dobles. La atomicidad real de `claim` queda por probar cuando exista el almacén (la carrera entre procesos aquí es simulada con un gancho entre la lectura y el reclamo).
- `MarkdownReplies` real no compone `campaign-mail` hasta registrar la plantilla; la prueba usa un compositor con las mismas reglas sobre el archivo real.
- No se ejecutó la suite completa ni PHPStan.

## Riesgos y reversión

- **Sin enlace de baja no hay correo** (a propósito). Es el primer bloqueo para encender.
- **Ambiguo bloquea** esa campaña para esa persona hasta conciliar (mejor que duplicar).
- **Reversión:** borrar los cuatro archivos. No hay efectos persistentes.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Pendiente: el libro de reservas, el adaptador de evidencia, un envoltorio de wp_mail para campañas y el enlace de baja (sin él no se envía). También definir qué cuenta como autorización de correo.
