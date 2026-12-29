# Pedido confirmado

Cada sección `@@` es un texto aparte (`suggestion` es solo el rótulo interno que antecede al borrador cuando hay una asesora activa) que elige `OnPaid` según el pedido. Marcador: `order` (número del pedido con almohadilla, por ejemplo `#1234`), el único que admite esta plantilla. Ninguna sección promete fecha, día ni plazo de envío, ni presenta el pedido como despachado, y ambas pasan por el `GroundingGuard` (la prueba lo comprueba). Estas líneas no se envían.

@@ confirmed
¡Gracias! Tu pedido {{order}} quedó confirmado y pagado. Te avisaremos cuando salga de la tienda.
@@ review
Tu pedido {{order}} quedó confirmado y pagado. Una asesora está revisando el inventario y te escribirá para contarte cómo sigue.
@@ suggestion
Sugerencia:
