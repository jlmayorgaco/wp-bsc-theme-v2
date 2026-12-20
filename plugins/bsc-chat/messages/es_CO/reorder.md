# Recompra parcial y aviso de reposición

Cada sección `@@` es un texto aparte que elige `PlanReorder`. Marcadores: `items` (una línea por producto; en `repeat` y `repeat_partial` con cantidad y valor de hoy, en `notice` solo el nombre), `total` (suma de hoy de los productos elegidos, con el formato de la tienda), `skipped` (productos que hoy no se pueden repetir), `date` (día y mes estimados, por ejemplo `12 de enero`) y `product` (nombres de lo que la persona aplazó). La fecha es una estimación a partir de las compras anteriores: ninguna sección afirma que el producto ya se acabó. El envío se calcula al finalizar la compra. Ninguna sección promete descuentos, existencias ni plazos. Estas líneas no se envían.

@@ repeat
Esto es lo que te repetiría de tu pedido anterior:
{{items}}
Hoy suma {{total}} en productos; el envío se calcula al finalizar la compra. Los valores y las existencias se revisan hoy, por eso pueden ser distintos a los de la vez pasada.
@@ repeat_partial
Esto es lo que te puedo repetir de tu pedido anterior:
{{items}}
Hoy suma {{total}} en productos; el envío se calcula al finalizar la compra. Por ahora no puedo repetir: {{skipped}}.
@@ nothing_left
Sin esos productos no queda nada por repetir de ese pedido. Si quieres, dime qué te gustaría llevar.
@@ unavailable
Por ahora no puedo repetir ese pedido porque esos productos no están disponibles. Si quieres, te ayudo a buscar una alternativa.
@@ deferred
Listo, por ahora no te escribo sobre {{product}}. Te volveré a avisar alrededor del {{date}}; es una fecha estimada, porque no sé cuánto te dura.
@@ notice
Hola, según tus compras anteriores, desde alrededor del {{date}} podría ser buen momento para reponer:
{{items}}
Es solo una fecha estimada. Si todavía te queda, respóndeme «todavía me queda» y te aviso más adelante.
