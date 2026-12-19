# Estimación de espera

Cada sección `##` es un texto aparte que elige el código según el horario y la cola reales. Nunca se promete un tiempo sin datos. La hora de `closed` ya termina en «a. m.» o «p. m.», con su punto: el texto no lleva otro. Marcadores: `ahead` (conversaciones antes que la de la clienta), `minutes` (minutos calculados), `day` y `time` (cuándo se retoma la atención). Estas líneas no se envían.

## closed
Ahora estamos fuera de horario. Una asesora te responderá {{day}} a las {{time}}

## closed_unknown
Ahora estamos fuera de horario y no tengo una fecha de regreso para darte. Tu mensaje queda guardado para cuando el equipo retome la atención.

## nobody
Ahora mismo no hay nadie del equipo en turno, así que no puedo darte una hora de respuesta. Tu mensaje queda guardado y una asesora lo verá cuando se conecte.

## free
Hay alguien del equipo en turno. Te responderá apenas vea tu conversación, aunque no puedo asegurarte un tiempo exacto.

## queue_one
Hay 1 conversación esperando antes que la tuya.

## queue_many
Hay {{ahead}} conversaciones esperando antes que la tuya.

## estimate
Según la atención reciente, calculamos unos {{minutes}} minutos, aunque puede variar.

## long
Hay varias conversaciones en espera y te responderemos en cuanto podamos.

## no_time
No tengo datos suficientes para darte un tiempo de espera.

## today
hoy

## tomorrow
mañana

## weekdays
el lunes, el martes, el miércoles, el jueves, el viernes, el sábado, el domingo
