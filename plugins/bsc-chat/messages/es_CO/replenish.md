# Recompra por duración del producto

La sección `@@ notice` la elige `ReplenishmentClock`. Marcadores: `items` (una línea por producto, con la cantidad que llevó la última vez y el valor de hoy), `total` (suma de hoy de esos productos, con el formato de la tienda) y `date` (día y mes estimados en que terminaría lo comprado, por ejemplo `12 de enero`). La fecha sale de la duración que el equipo cargó en la ficha del producto y de la cantidad comprada: es una estimación, y el texto nunca dice que el producto ya se acabó. El carrito con esas líneas lo arma el servidor antes de enviar. No promete descuentos, existencias ni plazos de envío. Estas líneas no se envían.

@@ notice
Hola, según lo que compraste, lo siguiente podría terminarse alrededor del {{date}}:
{{items}}
Ya te dejé el carrito armado con lo mismo que llevaste la vez pasada. Hoy suma {{total}} en productos; el envío se calcula al finalizar la compra, y los valores y las existencias se revisan hoy. Si quieres, respóndeme y lo ajustamos. Si todavía te queda, dime «todavía me queda» y te aviso más adelante.
