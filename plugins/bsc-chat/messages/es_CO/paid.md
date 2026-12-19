# Pedido confirmado

Cada sección `@@` es un texto aparte (`suggestion` es solo el rótulo interno que antecede al borrador cuando hay una asesora activa) que elige `OnPaid` según el pedido. Marcador: `order` (número del pedido con almohadilla, por ejemplo `#1234`), el único que admite esta plantilla. Ninguna sección promete fecha, día ni plazo de envío, ni presenta el pedido como despachado, y ambas pasan por el `GroundingGuard` (la prueba lo comprueba). Estas líneas no se envían.

@@ confirmed
Tu pedido {{order}} quedó confirmado. Te escribimos por aquí cuando tengamos novedades.
@@ review
Tu pedido {{order}} quedó confirmado y una asesora está revisando el inventario. Te escribe por aquí para contarte cómo sigue.
@@ suggestion
Sugerencia:
