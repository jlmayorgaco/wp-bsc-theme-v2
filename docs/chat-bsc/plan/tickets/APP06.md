# APP06 · Bolsa y enlace de pago en Conversaciones

P3 · Interfaz · ola 20 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de APP06 acredita su alcance original. Para continuar «Bolsa y enlace de pago en Conversaciones» revisar [SEC01](SEC01.md) (Autorizar la bolsa en cada lectura y escritura), [BOL01](BOL01.md) (Aislar la bolsa al cambiar de conversación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Solo lectura y un identificador ajeno dan denegación sin líneas, importe ni diferencia de existencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

CON03 conectó las rutas de venta (`Sales_*`, enlace y canje) pero la asesora solo puede preparar y compartir el enlace por REST. En la sección Conversaciones de la aplicación (APP02), el panel derecho pasa de solo lectura a la bolsa de SALE07: ver la cotización vigente, editar líneas y cantidades tras tomar el chat, consultar catálogo, preparar el enlace con confirmación (destinatario, canal, resumen, caducidad, cambios de precio) y «Enviar enlace» como paso final; tras el envío, estado del enlace y del pedido. Contrato de rutas en la evidencia de CON03. Diseño: DESIGN.md §5 Compra y captura `07-movil-carrito.png`.

## Entradas

- [APP02](APP02.md)
- [CON03](CON03.md)
- [APP](../APP.md) y [DESIGN](../../DESIGN.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Link.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `plugins/bsc-chat/app/src/sections/conversations/demo.js`
- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `tests/e2e/smoke/bsc-chat-app06.spec.js`

El resto se consulta en lectura.

## Criterios de aceptación

- [ ] En Local, la asesora toma el chat, ajusta la bolsa, prepara y envía el enlace desde la aplicación, y la clienta lo recibe en el widget.
- [ ] Sin permiso de vender o sin tomar el chat, la bolsa es de solo lectura con el motivo visible; doble clic y conflicto de versión no duplican.
- [ ] Capturas 1440 y 390 px.

## Verificación y entrega

Playwright del ticket, `npm run build:app` y lint. Evidencia en `docs/chat-bsc/evidencia/APP06.md`.
