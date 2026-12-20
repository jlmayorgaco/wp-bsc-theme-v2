# Recordatorio de cotización o carrito

Cada sección `@@` es un texto aparte que elige `RecoverCart`. Marcadores: `total` (importe vigente de los productos, con el formato de la tienda), `previous` (importe de la cotización guardada, solo en las secciones `*_changed`) y `url` (enlace HTTPS de la cotización, ya validado). El envío se calcula al finalizar la compra. Ninguna sección promete existencias, plazos ni descuentos, ni cobra: el pago se hace siempre en la tienda. Un pago incierto no tiene texto aquí: pasa a verificación del equipo y no se escribe a la clienta. Estas líneas no se envían.

@@ quote
Hola, te escribo porque me pediste que te recordara tu cotización. Hoy suma {{total}} en productos, y el envío se calcula al finalizar la compra. Puedes retomarla aquí: {{url}}
@@ quote_changed
Hola, te escribo porque me pediste que te recordara tu cotización. Ojo: el valor cambió. Antes sumaba {{previous}} y hoy suma {{total}} en productos; el envío se calcula al finalizar la compra. Revísala con calma antes de seguir: {{url}}
@@ cart
Hola, dejaste productos en tu carrito. Hoy suman {{total}}, y el envío se calcula al finalizar la compra. Si quieres retomarlo, aquí lo tienes: {{url}}
@@ cart_changed
Hola, dejaste productos en tu carrito. Ojo: el valor cambió. Antes sumaban {{previous}} y hoy suman {{total}}; el envío se calcula al finalizar la compra. Revísalo antes de seguir: {{url}}
