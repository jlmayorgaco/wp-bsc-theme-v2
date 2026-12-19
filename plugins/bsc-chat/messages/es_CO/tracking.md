# Guía de despacho

Cada sección `@@` es un texto aparte que elige `OnTracking` según el pedido (`suggestion` es solo el rótulo interno que antecede al borrador cuando hay una asesora activa, un caso abierto o el nivel de autonomía no es automático). Marcadores: `order` (número del pedido con almohadilla, por ejemplo `#1234`) y `tracking` (transportadora, código de guía y enlace de seguimiento, ya validados contra la lista cerrada de transportadoras; ocupa líneas propias). Ninguna sección promete fecha, día ni plazo, ni presenta el pedido como entregado: la guía solo dice que hay un despacho y la entrega la confirma la clienta. Ambas pasan por el `GroundingGuard` (la prueba lo comprueba). Estas líneas no se envían.

@@ shipped
Tu pedido {{order}} ya tiene guía de transporte:
{{tracking}}
Con ese código puedes ver el estado en la página de la transportadora. Cuando lo tengas en tus manos, cuéntanos por aquí.
@@ corrected
Actualizamos la guía de tu pedido {{order}}. La guía vigente es:
{{tracking}}
La guía anterior ya no sirve. Si tienes dudas, escríbenos por aquí.
@@ suggestion
Sugerencia:
