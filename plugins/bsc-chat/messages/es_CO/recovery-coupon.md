# Cupón de recuperación en el segundo recordatorio del carrito

Una sola sección, `coupon`: el texto que `OfferRecoveryCoupon` agrega al final del segundo recordatorio de carrito (el de `reminder.md`), solo cuando la regla de recuperación está encendida y la persona cumple las condiciones. Marcadores, todos obligatorios: `code` (código del cupón, uno por persona), `benefit` (qué da el cupón, con el formato de la tienda: por ejemplo «15 % de descuento en compras de hasta $200.000» o «$20.000 de descuento») y `expires` (fecha de vencimiento, día/mes/año). El cupón es de un solo uso, personal y fijo: el texto no ofrece cambiarlo ni negociarlo, no promete existencias ni plazos y no pide nada a cambio. Estas líneas no se envían.

@@ coupon
Además, te dejamos un cupón personal de un solo uso: {{code}}, con {{benefit}}. Vence el {{expires}}. No se combina con otros cupones y no se puede cambiar.
