# Entrega del pedido

Cada sección `@@` es un texto aparte que eligen `AskAboutDelivery` (`ask`) y `RecordDeliveryReply` (`received`, `issue`); `suggestion` es solo el rótulo interno que antecede al texto cuando responde una asesora o el hilo está con una persona. Marcador: `order` (número del pedido con almohadilla, por ejemplo `#1234`), el único que admite esta plantilla. Ninguna sección promete fecha, día ni plazo, ni dice que la transportadora entregó: la entrega solo existe cuando la clienta la confirma. Las opciones «Todo bien», «No llegó» y «Tuve una novedad» las pone el código, no el texto. Las tres secciones de la clienta pasan por el `GroundingGuard` (la prueba lo comprueba). Estas líneas no se envían.

@@ ask
Hola, queremos saber cómo te fue con tu pedido {{order}}. Elige una de las opciones.
@@ received
Gracias por contarnos. Dejamos anotado que tu pedido {{order}} está en tus manos.
@@ issue
Lamentamos lo ocurrido con tu pedido {{order}}. Una asesora revisará tu caso y te escribe por aquí.
@@ suggestion
Sugerencia:
