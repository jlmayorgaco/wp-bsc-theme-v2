# Reserva de taller

Cada sección `@@` es un texto aparte que elige `OnBookingConfirmed` según el estado de la reserva en Talleres: `pending` (pedido creado, pago sin acreditar, sin vencimiento), `pending_until` (igual, con vencimiento), `confirmed` (Talleres confirmó el cupo y el pago está acreditado), `expired` (el cupo se liberó antes del pago) y `late` (borrador interno cuando el pago llega sin cupo vigente: no se envía a la clienta; `suggestion` es el rótulo que lo antecede). Marcadores, todos siempre presentes: `workshop` (nombre del taller), `slot` (horario tal como lo publica Talleres), `seats` (por ejemplo `2 personas`), `order` (número del pedido con almohadilla, por ejemplo `#1234`) y `expires` (fecha y hora de vencimiento, solo en `pending_until`; las demás secciones no lo usan). `pending_until` solo se elige cuando Talleres tiene un vencimiento real. Ninguna sección promete reembolso, cambio de fecha ni cupo mientras el pago no esté acreditado. Estas líneas no se envían.

@@ pending
Tu cupo en {{workshop}} ({{slot}}, {{seats}}) está pendiente de pago, pedido {{order}}. Queda confirmado cuando se acredite el pago.
@@ pending_until
Tu cupo en {{workshop}} ({{slot}}, {{seats}}) está pendiente de pago, pedido {{order}}. Lo guardamos hasta {{expires}}. Si el pago no se acredita antes, el cupo se libera para otras personas.
@@ confirmed
Tu cupo en {{workshop}} quedó confirmado: {{slot}}, {{seats}}. Pedido {{order}}.
@@ expired
El tiempo para pagar tu cupo en {{workshop}} ({{slot}}, pedido {{order}}) terminó y el cupo se liberó. Si quieres, te ayudo a buscar otro horario disponible.
@@ late
Pago recibido del pedido {{order}} sin cupo vigente en {{workshop}} ({{slot}}, {{seats}}): el cupo se liberó antes de acreditarse el pago. No confirmar ni prometer reembolso o cambio de fecha. Revisar con la clienta.
@@ suggestion
Pago tardío de taller, para la asesora:
