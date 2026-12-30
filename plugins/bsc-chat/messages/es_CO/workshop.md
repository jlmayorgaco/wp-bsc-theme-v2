# Talleres: aviso de cupos y recordatorio

Cada sección `@@` es un texto aparte. `wait_joined`, `wait_exists`, `wait_notified`, `wait_available`, `wait_which`, `wait_withdrawn`, `wait_joined_web` y `wait_blocked` son las respuestas del chat a «avísame si se libera un cupo» (`RequestSeatWait`); las redacta el servidor, no la IA. `NotifySeats` usa `seats` (aviso de que ya cabe el grupo de la lista de espera) y `PlanReminder` usa `reminder`, `reminder_mailed` y `calendar` (recordatorio de asistencia, unas 24 horas antes). Marcadores, todos siempre presentes aunque una sección no los use: `workshop` (nombre del taller), `slot` (fecha y hora tal como las publica Talleres en este momento), `seats` (por ejemplo `2 personas`), `venue` (sede vigente) y `url` (enlace para añadir al calendario, solo en `calendar`). `reminder_mailed` se elige cuando Talleres ya mandó su correo de 24 horas: no lo repite, solo recuerda lugar y hora. El aviso de cupos no promete reserva: el cupo se aparta al reservar y pagar. Estas líneas no se envían como están.

@@ seats
Hay lugar para {{seats}} en {{workshop}}: {{slot}}. Es solo un aviso: no apartamos cupo y puede llenarse antes de que reserves. Si quieres ir, dime y te preparo el enlace para reservar y pagar.
@@ reminder
Te recordamos tu taller {{workshop}}: {{slot}}, para {{seats}}. Lugar: {{venue}}.
@@ reminder_mailed
Tu taller {{workshop}} es pronto: {{slot}}, para {{seats}}. Lugar: {{venue}}. El recordatorio también te llegó por correo.
@@ calendar
Para añadirlo a tu calendario: {{url}}
@@ wait_joined
Listo, te anoto en la lista de espera de {{workshop}} para {{seats}}. Si se libera lugar para todo el grupo, te escribo por este mismo chat, una sola vez. Es solo un aviso: no apartamos cupo y puede llenarse antes de que reserves. Si ya no lo quieres, escribe BAJA y no te avisamos.
@@ wait_exists
Ya estás en la lista de espera de {{workshop}}. Si se libera lugar te escribo por este chat, una sola vez. Es solo un aviso: no apartamos cupo.
@@ wait_notified
Ya te avisamos de {{workshop}} en este chat. Por ahora no abro otra espera para ese taller. Si quieres reservar, dime y te preparo el enlace.
@@ wait_available
Ahora mismo hay lugar para {{seats}} en {{workshop}}, así que no hace falta lista de espera. Si quieres ir, dime y te preparo el enlace para reservar y pagar. Puede llenarse antes de que reserves.
@@ wait_which
Con gusto te aviso. ¿De cuál taller? Escríbeme el nombre tal como aparece en la página y cuántas personas serían.
@@ wait_withdrawn
Dijiste que no quieres recibir avisos de la tienda, así que no te anoto en la lista de espera. Si cambias de idea, escríbenos y una asesora te ayuda.
@@ wait_joined_web
Listo, te anoto en la lista de espera de {{workshop}} para {{seats}}. Si se libera lugar para todo el grupo y esta ventana sigue abierta, te escribo aquí mismo, una sola vez. Si la cierras no puedo escribirte después. Es solo un aviso: no apartamos cupo y puede llenarse antes de que reserves.
@@ wait_blocked
Por ahora no pude anotarte en la lista de espera de {{workshop}}. Una asesora lo revisa y te escribe.
