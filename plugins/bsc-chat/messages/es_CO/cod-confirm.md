# Confirmación de contraentrega

Cada sección `@@` es un texto aparte que elige `ConfirmCod`. Marcador: `order` (número del pedido con almohadilla, por ejemplo `#1234`), el único que admite esta plantilla. Es un mensaje de servicio sobre un pedido ya hecho: ninguna sección ofrece, recomienda ni anuncia nada comercial, y ninguna promete fecha ni dice que el pedido ya salió. Ninguna cancela el pedido. Las opciones «Confirmo» y «Necesito cambios» las pone el código, no el texto. `ask`, `confirmed` y `review_ack` van a la clienta; el resto son avisos internos del equipo y notas privadas del pedido, sin dirección, enlaces ni datos de la clienta. Estas líneas no se envían.

@@ ask
Hola, antes de preparar tu pedido {{order}} necesitamos que nos confirmes que lo quieres y que tus datos de entrega están bien. Elige una opción.
@@ confirmed
Gracias por confirmar. Dejamos anotada tu confirmación del pedido {{order}} y seguimos con el siguiente paso.
@@ review_ack
Gracias por avisarnos. Una asesora revisará tu pedido {{order}} contigo y te escribe por aquí. Tu pedido sigue como estaba.
@@ team_no_reply
Pedido {{order}} por revisar: la clienta no respondió a la confirmación dentro del plazo. No se canceló. Revisa y escribe a la clienta antes de despachar.
@@ team_declined
Pedido {{order}} por revisar: la clienta pidió cambios o dudó al confirmar. No se canceló. Escribe a la clienta antes de despachar.
@@ team_unreachable
Pedido {{order}} por revisar: no se pudo pedir la confirmación por el chat dentro del plazo. No se canceló. Contacta a la clienta por otro medio antes de despachar.
@@ team_dispatched
Pedido {{order}} por revisar: se guardó la guía de despacho sin que la clienta hubiera confirmado. No se canceló. Verifica con la clienta cuanto antes.
@@ team_late
Pedido {{order}}: la clienta confirmó después del plazo. El pedido sigue en revisión hasta que una asesora lo libere.
@@ note_confirmed
Contraentrega confirmada por la clienta. Listo para despacho.
@@ note_confirmed_advisor
Contraentrega confirmada por una asesora. Listo para despacho.
@@ note_review
Contraentrega por revisar antes de despachar; ver conversación.
@@ team_late_payment
Pedido {{order}} por revisar: llegó un pago verificado cuando la reserva ya se había liberado y la existencia no alcanza. Despacho detenido. No se devolvió dinero ni se canceló nada. Revisa con la clienta y con la conciliación antes de decidir.
@@ note_late_payment
Pago tardío con existencia agotada: despacho detenido y por revisar; ver conciliación y conversación.
