# Talleres: aviso de cupos y recordatorio

Cada sección `@@` es un texto aparte. `NotifySeats` usa `seats` (aviso de que ya cabe el grupo de la lista de espera) y `PlanReminder` usa `reminder`, `reminder_mailed` y `calendar` (recordatorio de asistencia, unas 24 horas antes). Marcadores, todos siempre presentes aunque una sección no los use: `workshop` (nombre del taller), `slot` (fecha y hora tal como las publica Talleres en este momento), `seats` (por ejemplo `2 personas`), `venue` (sede vigente) y `url` (enlace para añadir al calendario, solo en `calendar`). `reminder_mailed` se elige cuando Talleres ya mandó su correo de 24 horas: no lo repite, solo recuerda lugar y hora. El aviso de cupos no promete reserva: el cupo se aparta al reservar y pagar. Estas líneas no se envían como están.

@@ seats
Hay lugar para {{seats}} en {{workshop}}: {{slot}}. Es solo un aviso: no apartamos cupo y puede llenarse antes de que reserves. Si quieres ir, dime y te preparo el enlace para reservar y pagar.
@@ reminder
Te recordamos tu taller {{workshop}}: {{slot}}, para {{seats}}. Lugar: {{venue}}.
@@ reminder_mailed
Tu taller {{workshop}} es pronto: {{slot}}, para {{seats}}. Lugar: {{venue}}. El recordatorio también te llegó por correo.
@@ calendar
Para añadirlo a tu calendario: {{url}}
