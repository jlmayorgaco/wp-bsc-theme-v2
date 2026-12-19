# APP02 · Conversaciones en la aplicación

P3 · Interfaz · ola 19 · revisión especializada · trabajo local · hito H4

## Resultado y alcance

Migrar Conversaciones a la aplicación con paridad completa con la bandeja PHP (`views/inbox.php`, `inbox.js`, hilo, editor, traspaso, nota interna, compra y carrito de SALE07) y los estados de DESIGN.md: tres paneles según el ancho disponible dentro de wp-admin, lista agrupada (Por revisar, Mis chats, Con el bot, Resueltas), búsqueda y filtro, nuevo mensaje sin perder posición de lectura, dos asesoras tomando el hilo, fuera de ventana, entrega incierta, cambio de precio. Mensajes nuevos y cambios de asignación llegan por la capa live sin recargar. Al terminar, `page=bsc-chat-inbox` redirige a `#/conversaciones`.

Contrato común: [APP.md](../APP.md). Diseño: [DESIGN.md](../../DESIGN.md), [PANEL.md](../PANEL.md) y [capturas](../../diseno/).

## Entradas

- [APP01](APP01.md)
- [APP](../APP.md) Aplicación de Chat BSC dentro de wp-admin
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/List.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Composer.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `plugins/bsc-chat/assets/app/app.js`
- `plugins/bsc-chat/assets/app/app.js.map`
- `plugins/bsc-chat/assets/app/app.asset.php`
- `sass/plugins/bsc-chat/assets/css/app.scss`
- `plugins/bsc-chat/assets/css/app.css`
- `plugins/bsc-chat/assets/css/app.css.map`
- `plugins/bsc-chat/tests/integration/APP02.php`
- `tests/e2e/smoke/bsc-chat-app02.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Todas las acciones de la bandeja PHP existen en la aplicación con el mismo permiso y el mismo resultado en el servidor (mismas rutas REST, mismas claves de idempotencia).
- [ ] Los estados de DESIGN.md «Estados que deben implementarse» se ven y se prueban. Un mensaje nuevo aparece en ≤ 3 s con la pestaña visible sin mover la lectura.
- [ ] Capturas 1440, 1120, 760 y 390 px con el lateral de WordPress visible y plegado.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, Playwright del ticket con capturas en `docs/chat-bsc/evidencia/APP02-capturas/`, `npm run lint`, PHPCS. Evidencia en `docs/chat-bsc/evidencia/APP02.md`.
