# Campañas y ofertas en BSC Admin

## Cómo compartir un enlace medido

En **Enlaces de campaña**, elige el canal y el destino. Puedes usar la portada, una ruta de la tienda, una ficha de producto disponible, una categoría o una página de campaña. Escribe el nombre, genera el enlace y usa **Copiar** para compartirlo en el canal elegido.

| Canal | `utm_source` | `utm_medium` |
| --- | --- | --- |
| Instagram | `instagram` | `social` |
| TikTok | `tiktok` | `social` |
| WhatsApp | `whatsapp` | `social` |
| Influencer | `influencer` | `referral` |
| Google | `google` | `cpc` |
| Email | `email` | `email` |

Usa el mismo `utm_campaign` en todos los canales de una promoción. El nombre admite entre 3 y 60 caracteres una vez normalizado. El campo opcional `utm_content` permite distinguir piezas con hasta 40 caracteres. El generador convierte letras a minúsculas, quita tildes y sustituye espacios y signos por guiones. Evita nombres de clientes y datos personales. El formulario rechaza correos y patrones de teléfono.

Para una historia de Instagram, «Día de la Madre 2027» con contenido «Historia 1» genera estos parámetros en el destino elegido.

```text
?utm_source=instagram&utm_medium=social&utm_campaign=dia-de-la-madre-2027&utm_content=historia-1
```

Con la programación habilitada, selecciona **Enlace de campaña para compartir** al editar una diapositiva o un cupón. Guarda y copia la URL. Se conserva el enlace guardado aunque salga de la lista reciente. Los botones internos de la tienda mantienen su destino sin añadir estas etiquetas, para conservar el canal de entrada.

## Cómo leer las ventas

- **Campañas.** Con permiso de analítica, comprueba los parámetros de la visita en `page_location` de GA4 y la atribución guardada en el pedido. El informe agrupa por origen, medio y campaña. Dos piezas con distinto contenido se suman en la misma fila. Se conservan 100 enlaces y se consultan hasta 1.000 pedidos recientes de las campañas de la lista en los estados admitidos. Solo se suman pagos aprobados por Wompi. El importe descuenta reembolsos.
- **Influencers.** Elige el intervalo por fecha de pago en la zona horaria de la tienda. Un pedido creado el lunes y pagado el martes cuenta el martes. El CSV muestra los totales por código, incluidos descuento y Bubble Points. Un mismo pedido puede aparecer en el informe de campañas y en el de códigos. Evita sumar ambos informes.
- **Primera compra.** En Newsletter se distinguen cupones emitidos, correos con compra pagada desde la inscripción y compras que usaron el cupón. El cupón se muestra en pantalla tras la autorización explícita. Su uso está limitado al correo inscrito y se revisan las compras previas por cuenta y por correo.

## Activación y retirada

La primera compra, la programación y las solicitudes de reseña vienen apagadas. Antes de habilitar una oferta en **BSC → Configuración**, confirma su margen, vigencia y condiciones con la dueña. Las reglas de primera compra están en [first-purchase-offer-config.php](../inc/first-purchase-offer-config.php).

- La programación usa hora de Bogotá. Una diapositiva aparece desde el inicio y se retira al llegar al fin, también en una pestaña abierta con JavaScript. WooCommerce controla el vencimiento del cupón. Para retirar una promoción, despublica la diapositiva, desactiva el cupón y comprueba la portada sin sesión. Apagar la programación deja de aplicar los inicios futuros. El fin de las diapositivas se sigue respetando.
- Al apagar primera compra se deja de invitar y emitir cupones. Revisa aparte los que ya se entregaron.
- Las solicitudes requieren reseñas activas y permiso de seguimiento por correo. Se revisan al programar y al enviar. Una baja, una pausa, una cancelación o cualquier reembolso impiden el envío. Se reserva un único intento por pedido y las opiniones pasan por moderación. Al desactivar la solicitud, los eventos pendientes omiten el envío.

Las pruebas locales usan pedidos y respuestas simuladas. Para validar una campaña real hay que comprobar la recepción del evento en la propiedad de GA4 y conciliar el pago aprobado con el pedido y el informe del canal.
