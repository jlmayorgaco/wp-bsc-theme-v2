# TAL03 · Lista de espera y recordatorio de asistencia

Ejecutor: `sonnet-TAL03`. Rama `MVP2`, sin Git que cambie estado, sin red, sin `git stash`, sin matar procesos `php`. No se marca como aprobada: queda para revisión. **Nada conectado** en `Module.php`. Solo archivos propios; no se tocó `WorkshopBookings`, `tools/build-bsc-chat-copy.cjs`, `MarkdownReplies.php` ni `CON01.php`.

## Qué hace

La autoridad de cupos sigue en `plugins/talleres`. El chat solo lee (`store.php` por el adaptador real `WorkshopCatalog`; el estado del pedido por `WorkshopBookings`) y devuelve borradores. Ninguna de las dos clases escribe en `bsc_workshop_bookings`, programa correos ni toca la lista de aviso por correo de Talleres.

### `NotifySeats` (lista de espera)

- `join()` apunta a la clienta con taller, personas y horario opcional (`slot_key` vacío vale cualquiera). Si el grupo ya cabe, no crea espera: devuelve `available` con las ofertas. Sin permiso, `blocked`; hilo ajeno, `skip`.
- La preferencia vive en el metadato protegido del trabajo (la «espera», `wish`), no en el texto. El trabajo de agenda solo lleva identificadores (`ScheduleFollowup::handle` descarta cualquier otro campo).
- `seats_changed( taller )` / `inventory_changed( espera )` agendan el borrador **solo cuando Talleres ofrece un horario donde cabe el grupo entero** (`Workshops::offers( personas )`). Un grupo de dos con una plaza libre no dispara nada; una persona sola con una plaza, sí.
- `before_send()`: relee espera, titularidad, evidencia (`ContactFacts`), cupos y hora; pide a la agenda `due()`; reserva con un cambio de estado condicional (`planned → reserved`); relee con la reserva en la mano; devuelve el texto. `finished()` cierra: `sent` termina la espera, `failed`/`aborted` la dejan agendada, `ambiguous` la deja reservada (nadie reenvía).
- Invalidan la salida anterior: cupos que se vuelven a llenar (`no_seats`), cambio de horario o de hora con cupo (`rescheduled`, agenda otra), taller despublicado, baja (`withdrawn`, espera cerrada), compra del grupo (`purchased`, espera cerrada). Si fue por cupos u hora, la espera sigue viva con otra generación (`gen`) para avisar si reaparece. Evidencia caída, ventana cerrada y tope semanal no cancelan: bloquean y se reintenta.
- El texto sale de `workshop.md` (`seats`): dice «no apartamos cupo y puede llenarse antes». Nunca precio, ni «tu cupo», ni garantía.
- Una espera dura `WISH_DAYS` = 45 días. Un aviso por espera.

### `PlanReminder` (recordatorio de asistencia)

- `plan()` agenda un trabajo por línea de taller del pedido, 24 h antes de la hora publicada, solo con pago acreditado y reserva `confirmed`. Los productos físicos del pedido quedan fuera (las líneas de `WorkshopBookings::order` ya los separan): un pedido de solo productos devuelve `none / no_workshop`.
- El identificador del trabajo incluye la hora con la que se agendó. Si Talleres cambia la hora, `before_send` cancela el viejo y vuelve a agendar (`rescheduled`).
- Fecha y sede salen de Talleres **al enviar** (`place`), no de lo guardado. Sin sede publicada, `blocked / no_venue`. El texto se sanea (`<>{}` y control).
- Coordinación con el correo de 24 h: si `reminder_sent` y `reminder_for = hora` en la fila de Talleres, se usa `reminder_mailed` (no repite el correo, solo lugar y hora); si no, `reminder`. El enlace de calendario se agrega solo si el módulo ofrece uno y es `https`.
- Es servicio de un pedido pagado: no cancela por una compra posterior. Baja cancela; incidencia abierta o falta de permiso bloquean sin cancelar. Mínimo `MIN_LEAD` = 2 h de margen.
- Misma secuencia de reserva (`move` condicional `null → reserved → sent`) y mismo `finished()`.

### `messages/es_CO/workshop.md`

Secciones `@@`: `seats`, `reminder`, `reminder_mailed`, `calendar`. Marcadores (todos siempre presentes): `workshop`, `slot`, `seats`, `venue`, `url`.

## Archivos (todos nuevos)

| Archivo | Líneas | Notas |
|---|---|---|
| `plugins/bsc-chat/src/Application/Workshops/NotifySeats.php` | 640 | Lista de espera. |
| `plugins/bsc-chat/src/Application/Workshops/PlanReminder.php` | 550 | Recordatorio. |
| `plugins/bsc-chat/messages/es_CO/workshop.md` | 12 | Plantilla. |
| `plugins/bsc-chat/tests/integration/TAL03.php` | 1369 | Prueba con MySQL desechable. |
| `docs/chat-bsc/evidencia/TAL03.md` | | Este informe. |

`git status` confirma que no se modificó ningún archivo ya versionado por esta tarea. El puerto `WorkshopBookings` **no se amplió**: la sede, el correo y el calendario entran por cierres (ver plan de conexión) para no tocar el adaptador `WorkshopCheckout` ni los dobles de TAL02.

## La prueba

Carga el código **real** de `plugins/talleres/store.php` y `mail.php`, `BSC_DB_Lock`, `WorkshopCatalog`, `ScheduleFollowup` y `ContactPolicy`. Dobles solo de WordPress (publicaciones, metadatos, envío del correo), del pedido de tienda y de la agenda (tabla). Datos sintéticos, prefijo propio, tablas borradas al final. Escenarios, directos e invertidos:

| Escenario | Cubre |
|---|---|
| `seats_normal` | Espera de dos con una plaza (nada), con dos plazas (un borrador); texto con cupos, horario y taller; no promete; Talleres intacto; un solo aviso. |
| `seats_single` | Una plaza no avisa a un grupo de dos; sí hay oferta inmediata para una persona; la oferta trae el cupo real. |
| `seats_adverse` | Cupos que se llenan antes de enviar y reaparecen (trabajo nuevo); fallo y envío incierto; cambio de hora; taller despublicado; baja; compra; evidencia caída; ventana cerrada; apagado; tope semanal; otro horario; vencimiento; entradas inválidas; otro canal. |
| `remind_normal` | 24 h antes, no antes; fecha y sede; un solo mensaje; pedido mixto sin productos; pedido de solo productos y sin pago no recuerdan. |
| `remind_changes` | Cambio de hora y de sede; sede ausente y sede con `<>{{`; reserva cancelada; taller retirado; incidencia, falta de permiso, baja, compra posterior; margen de 2 h; sin hora; titularidad; enlace de calendario (`http` se descarta). |
| `mail_coordination` | Con el `bsc_workshops_send_due_mail` real: el chat no repite el correo si ya salió, lleva todo si no; no cambia ninguna marca de Talleres. |
| `copy` | Secciones, marcadores usados = declarados, sin etiquetas, marcador ajeno rechazado, libro incompleto rechazado. |
| Carreras | Dos procesos reales con barrera en la base y tiempo límite de 60 s por fase: 4 rondas de espera y 4 de recordatorio, siempre `send` + `skip:in_progress`. |

## Comandos y resultados

```
bash tools/chat-test.sh TAL03 TAL02 TAL01
  Pasaron 3 de 3.
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist \
  plugins/bsc-chat/src/Application/Workshops/NotifySeats.php plugins/bsc-chat/src/Application/Workshops/PlanReminder.php plugins/bsc-chat/tests/integration/TAL03.php
  sin errores ni avisos (tras un phpcbf de alineación en las dos clases)
bash tools/chat-test.sh --php -l <cada PHP>
  No syntax errors detected (3 de 3)
```

`phpcs` no analiza la prueba (la configuración la excluye): «2 / 2» archivos.

## Fallos inyectados (la prueba los detecta)

Con `TAL03_MUTANT_DIR` la prueba carga copias mutadas de las dos clases (copias fuera del repositorio, en el directorio temporal). Todos fallan la suite:

| Mutante | Resultado |
|---|---|
| m1b: cotiza para una persona y quita la comprobación de cupos | Falla: «normal: espera creada» (una plaza dispararía el aviso). |
| m2: ignora el cambio de hora al enviar | Falla: «adverso b: el cambio de hora cancela la salida». |
| m3: no reserva antes de enviar | Falla: «normal: sale». |
| m4: la baja no cierra ni cancela | Falla: «adverso d: la baja cierra la espera». |
| m5: no exige reserva `confirmed` | Falla: «cambios c: una reserva cancelada no recuerda». |
| m6: ignora el correo de Talleres | Falla: «correo: ... no lo repite». |
| m7: ignora la baja en el recordatorio | Falla: «cambios d: la baja cancela». |
| m8: ignora el cambio de hora en el recordatorio | Falla: «cambios a: el cambio de hora cancela y replanifica». |

Un mutante **sobrevivió** y se descartó como equivalente: m1 (solo `offers( 1 )`). `fits()` repite la comprobación `available >= personas` como defensa, así que cotizar para una persona no cambia el resultado. Con las dos mitades quitadas (m1b) sí falla. La carrera con reserva real queda cubierta por m3 solo de forma indirecta (falla antes de llegar a las carreras); la carrera con procesos pasa limpia sobre el código real.

## Plan de conexión (no hecho)

1. **Interruptores.** Una bandera por servicio, apagada por defecto, leída en cada llamada.
2. **Cierres de `NotifySeats`.** `owner`, `subject`, `allows` (los mismos de OUT06/OUT07); `wish`/`save_wish`/`move`/`waiting` sobre un adaptador del metadato protegido del trabajo (cifrado, con `UPDATE ... WHERE estado = origen` para `move`); `title` desde `get_the_title`.
3. **Cierres de `PlanReminder`.** `place` desde `bsc_workshops_settings( id )` (`venue`, `slots[clave]['label'|'start']`, publicado y no demo); `mailed` leyendo `reminder_sent > 0 AND reminder_for = inicio` de la fila de Talleres de ese pedido; `calendar` con el enlace firmado `.ics` si existe; `job_ref`/`save_job_ref`/`state`/`move` en la misma tabla de pasos que usan OUT07/POS03.
4. **Disparadores.** `PlanReminder::plan()` al confirmar la reserva (después de `OnBookingConfirmed::handle`) y tras cualquier cambio del pedido o del horario; `NotifySeats::seats_changed( taller )` cuando Talleres libera cupos (cancelación, vencimiento de reserva pendiente, cambio de capacidad): el sitio natural es el final de `bsc_workshops_sync_order` y del guardado del taller, vía una acción propia del tema. `before_send` desde el transporte de agenda cuando venza cada trabajo, con `finished()` según el resultado.
5. **Evidencia de contacto.** `ContactFacts::facts` debe entender dos motivos nuevos: `workshop_wait` (comercial: `order_updates` no basta, pide el permiso de promociones; `purchased` = el grupo reservó después de apuntarse) y `workshop_reminder` (servicio: permiso de `order_updates`). El `evidence()` de la agenda necesita `stock_available` para los trabajos `replenish` de espera de taller: debe leerse de `Workshops::offers`, no de existencias de producto.
6. **Unión con el módulo.** Llamar a `NotifySeats::join()` desde la herramienta de «lista de aviso» una vez la clienta acepte; mostrar `offers` si devuelve `available`.

### Cambios en archivos ajenos (anotados, no hechos)

- `tools/build-bsc-chat-copy.cjs`, en `sources` (y quitar de la nota «fichas pausadas» el `workshop.md`):
  `'messages/es_CO/workshop.md': ['workshop', 'slot', 'seats', 'venue', 'url'],`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`, en `MARKERS`:
  `'workshop'               => array( 'workshop', 'slot', 'seats', 'venue', 'url' ),`
- `plugins/bsc-chat/tests/integration/CON01.php`:
  - `c1_examples()`: añadir `'venue' => 'esa sede',` (los otros cuatro marcadores ya existen: `workshop`, `slot`, `seats`, `url`).
  - Línea ~368: quitar `'workshop'` de `array( 'workshop', 'nope' )` (la clave pasa a ser conocida). Sugerencia: sustituirla por `'workshops'`.
  - Regenerar `generated/copy.php` con el compilador tras el cambio.
- **Hoy `CON01` falla** (`Cada plantilla existente está en sources y viceversa: messages/es_CO/workshop.md`) porque la plantilla ya está en disco y falta el registro. Quien aplique el registro debe hacerlo en el mismo cambio. Verificado ejecutando `bash tools/chat-test.sh CON01`.

## Decisiones pendientes

1. **Motivo de la agenda.** `ScheduleFollowup` solo admite `cart`, `replenish`, `payment`, `shipping`, `review`. La espera usa `replenish` (comercial, tope semanal) y el recordatorio usa `payment` (servicio) por no existir un `workshop`. Recomendado: añadir `workshop_wait` (comercial) y `workshop_reminder` (servicio) a `ScheduleFollowup` y a `ContactPolicy`, y el motivo `workshop` a `ReserveContact::PURPOSES` si se quiere compartir el tope de 7 días con correo.
2. **Correo y chat a la vez.** El chat no cancela ni sustituye el correo de Talleres: se coordina cambiando el texto. Si el negocio prefiere un solo canal por recordatorio, basta con que `before_send` devuelva `skip` cuando `mailed` sea verdadero (cambio de una línea).
3. **Lista de aviso por correo de Talleres.** El correo `availability` de Talleres sale cuando hay **una** plaza en cualquier horario; el chat espera al grupo completo. Una clienta apuntada en las dos listas puede recibir el correo antes que el aviso por chat. Arreglarlo es de Talleres (`bsc_workshops_queue_waiting` no conoce el tamaño del grupo ni el horario).
4. **Alta de la espera.** `join()` no escribe en la lista de Talleres (que es por correo). Si se quiere una sola fuente, hay que ampliar el esquema de Talleres con personas y horario; esta ficha no lo hace.
5. **Sin hora publicada.** Un horario con `start = 0` (heredado) no genera recordatorio (`no_date`). Un aviso de espera sí puede nombrarlo (sin fecha), igual que `QuoteSeats`.
6. **Vigencia de la espera.** 45 días y máximo diez personas son constantes de la clase; si hace falta configurarlos, pasan a reglas de la agenda.

## Lo que no funcionó

- La primera versión de la prueba creaba talleres con la capacidad justa, de modo que el grupo ya cabía y `join()` devolvía `available`. Se corrigió con un taller «lleno» (bloqueo de dos plazas) que la prueba libera.
- El primer arranque falló por usar `lines` como nombre de columna (palabra reservada en MySQL 8); se renombró.
- La barrera de las carreras no podía usar `stream_select` ni tiempos de espera en tuberías de proceso en Windows: se hizo con una tabla de la base y un plazo de 60 s por fase.
- m1 (cotizar para una persona) sobrevivió por ser equivalente; ver arriba.

## Reversión

Borrar los cuatro archivos nuevos y esta evidencia. No hay migración, ni cambios en archivos compartidos ni en la base de producción. La plantilla `workshop.md` hace fallar `CON01` mientras no se registre: si se revierte la ficha, hay que borrarla también.

## Riesgo

- Medio-bajo: el código no está conectado. El riesgo está en la conexión: los cierres del libro deben ser atómicos (`move`) y la evidencia debe tratar los dos motivos nuevos.
- `NotifySeats` y `PlanReminder` aprovechan `PlanReorder` (estático) para `result`, `judge`, `cancel_job`, `from_agenda`, `job_id` y `sections`. Si OUT07 cambia esas firmas, hay que ajustar estas clases.
- Sin ejecutar: contra WordPress y WooCommerce reales; solo se probó con dobles y la base desechable.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Registré la plantilla workshop y amplié la ficha. Pendiente: los motivos workshop_wait y workshop_reminder en ScheduleFollowup y ContactPolicy, la conexión y elegir un solo canal (correo o chat) para los avisos del taller.
