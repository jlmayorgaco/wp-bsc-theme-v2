# Autoservicio del pedido

Cada sección `@@` es un texto aparte que eligen `OrderTool`, `ChangeAddress` y `ResendPayLink`. Marcadores: `order` (número del pedido con almohadilla, por ejemplo `#1234`), `tracking` (transportadora, código de guía y enlace de seguimiento ya validados contra la lista cerrada de `OnTracking`; ocupa líneas propias) y `url` (enlace de cobro del pedido de WooCommerce, ya validado como HTTPS). Ninguna sección promete fecha, día ni plazo, ni presenta el pedido como entregado: la entrega solo la confirma la clienta. Las secciones para la clienta pasan por el `GroundingGuard` (la prueba lo comprueba); `team_note`, `team_note_preparing`, `team_note_updated` y `order_note` son internas, solo las ve el equipo, y nunca llevan la dirección nueva. Estas líneas no se envían.

@@ login
Para contarte algo de un pedido necesito confirmar que la cuenta es tuya. Con el acceso que te comparto puedes verificar tu cuenta de BSC y, cuando lo hagas, seguimos por aquí.
@@ none
No encuentro pedidos asociados a tu cuenta. Si compraste como invitada, una asesora puede ayudarte a ubicar tu compra.
@@ head
Sobre tu pedido {{order}}:
@@ charge_paid
Tu cobro está confirmado.
@@ charge_unpaid
Tu cobro aún no está confirmado.
@@ prep_pending
La preparación todavía no empieza.
@@ prep_in_progress
Lo estamos alistando.
@@ prep_done
La preparación ya terminó.
@@ dispatch_none
Aún no tenemos una guía de transporte registrada.
@@ dispatch_sent
Tiene guía de transporte:
{{tracking}}
@@ delivery_unconfirmed
La entrega no está confirmada. Cuando lo tengas en tus manos, cuéntanos por aquí.
@@ delivery_confirmed
La entrega la confirmaste tú.
@@ pickup
Este pedido es de recogida en tienda, así que no lleva guía de transporte.
@@ cancelled
Este pedido está cancelado.
@@ closed
Este pedido está cerrado y no tiene más movimientos. Si tienes dudas, una asesora puede revisarlo contigo.
@@ not_found
No encuentro ese pedido en tu cuenta. Revisa el número o escríbenos y una asesora te ayuda a ubicarlo.
@@ unavailable
Ahora mismo no puedo atender esto. Una asesora te ayuda por aquí.
@@ address_requested
Tu solicitud para modificar la dirección del pedido {{order}} quedó registrada. Una asesora la revisa y te confirma por aquí si fue posible. Mientras tanto, la dirección del pedido sigue igual.
@@ address_updated
Tu solicitud quedó actualizada con la dirección nueva del pedido {{order}}. Una asesora la revisa y te confirma por aquí. Mientras tanto, la dirección del pedido sigue igual.
@@ address_duplicate
Esa misma dirección ya está anotada en la solicitud del pedido {{order}}. Una asesora la está revisando y te confirma por aquí.
@@ address_dispatched
La dirección del pedido {{order}} no se puede modificar desde aquí porque el pedido está en despacho o salió con la transportadora. Si necesitas ayuda, escríbenos y una asesora lo revisa contigo.
@@ address_closed
El pedido {{order}} no admite que modifiquemos la dirección porque ya no está activo. Si necesitas algo más, una asesora puede ayudarte.
@@ address_invalid
No pude leer bien la dirección. Escríbela completa en un solo mensaje: calle o carrera, número, barrio y ciudad.
@@ link_ready
Este es el enlace del pedido {{order}} para completar el cobro:
{{url}}
Es el mismo enlace del pedido; no se crea uno nuevo.
@@ link_paid
El pedido {{order}} no tiene nada pendiente por cobrar: el cobro está confirmado o lo estamos verificando.
@@ link_closed
El pedido {{order}} no admite un enlace de cobro porque ya no está activo. Una asesora puede ayudarte con una nueva compra.
@@ link_paying
Tienes un pago en proceso para esta compra; espera la confirmación o escríbenos.
@@ link_paying_stale
El pedido {{order}} sigue con un movimiento sin confirmar. Una asesora lo revisa y te escribe por aquí.
@@ team_note
Hay una solicitud para modificar la dirección del pedido {{order}}. La dirección nueva está en la solicitud, no en este mensaje. El pedido sigue como estaba hasta que alguien del equipo lo revise.
@@ team_note_preparing
Hay una solicitud para modificar la dirección del pedido {{order}}, que está en preparación: avisar a bodega antes de que salga. La dirección nueva está en la solicitud, no en este mensaje. El pedido sigue como estaba hasta que alguien del equipo lo revise.
@@ team_note_updated
Hay una solicitud actualizada para la dirección del pedido {{order}}. La dirección nueva está en la solicitud, no en este mensaje.
@@ team_note_paying
El pedido {{order}} sigue con un movimiento sin confirmar y la clienta pidió el enlace otra vez; conviene revisar su estado antes de responderle.
@@ order_note
Cambio de dirección solicitado por chat; ver conversación.
@@ order_note_resolved
La solicitud por chat para modificar la dirección quedó atendida.
@@ order_note_expired
La solicitud por chat para modificar la dirección venció sin atenderse y se borró.
