# Guía de uso y reseña voluntaria

Cada sección `@@` es un texto aparte que eligen `OfferGuide` (`guide_intro`, `guide_item`, `guide_close`, `reaction`) y `RequestReview` (`review_ask`, `review_public`, `review_private`, `review_thanks`, `review_declined`). Marcadores: `order` (número del pedido con almohadilla, por ejemplo `#1234`), `product` (nombre del producto de la línea del pedido), `step` (paso de rutina de la ficha, por ejemplo `sérum`), `usage` (advertencias aprobadas de la ficha, ya redactadas por la tienda) y `url` (el único enlace de evaluación del pedido, solo en `review_public`). Todos los marcadores se pasan siempre; los que una sección no usa van vacíos. La guía repite lo que dice la ficha y nada más: no promete resultados ni plazos, no pregunta por la piel ni por síntomas y no ofrece nada a cambio de una reseña. La reseña es voluntaria y quien la rechaza no recibe otro mensaje. La opinión privada no se publica. Estas líneas no se envían.

@@ guide_intro
Hola, tu pedido {{order}} ya está en tus manos. Te dejo cómo usar cada producto, tal como lo indica su ficha:
@@ guide_item
- {{product}}: va en el paso de {{step}}. {{usage}}
@@ guide_close
Son indicaciones generales de cada ficha. Si tienes dudas, escríbeme por aquí.
@@ reaction
Gracias por avisarnos. Una asesora revisará lo que pasó y te escribe por aquí.
@@ review_ask
Gracias por confirmar tu pedido {{order}}. Si quieres, puedes contarnos cómo te fue. Es voluntario y no afecta tu pedido. Elige una opción.
@@ review_public
Aquí puedes dejar tu reseña. Se publica en la tienda con el nombre que elijas: {{url}}
@@ review_private
Listo. Escríbenos aquí tu opinión. Solo la lee el equipo y no se publica.
@@ review_thanks
Gracias por contárnoslo. Tu opinión quedó solo para el equipo y no se publicará.
@@ review_declined
Listo, no te escribiremos más sobre esto.
