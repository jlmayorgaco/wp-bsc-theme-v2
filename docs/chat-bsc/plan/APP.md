# Aplicación de Chat BSC dentro de wp-admin

Decisión del usuario (2026-12-19): el panel del chat se convierte en una aplicación de una sola página dentro de wp-admin.

## 1. Requisitos

- **Ubicación.** El menú lateral y la barra superior de WordPress siguen visibles; no es una aplicación aparte ni a pantalla completa. Se entra por BSC → Chat BSC (ADM21).
- **Navegación sin recargar.** Las secciones y pestañas cambian sin recargar la página.
  - Cada vista tiene su URL (`admin.php?page=bsc-chat#/conversaciones/123`), así que Atrás, Adelante, recargar y abrir en otra pestaña funcionan.
  - El foco y el título de la página se actualizan al cambiar de vista.
- **Mismo diseño.** Se conserva el diseño actual de [DESIGN.md](../DESIGN.md), [PANEL.md](PANEL.md) y las capturas de `diseno/`: colores, tipografía Helvetica, franja rosa, geometría y estados.
  - Los tokens se comparten con `sass/plugins/bsc-chat/` y no se cambia nada visual.
  - Se reutilizan los textos actuales.
- **Tecnología.**
  - React de WordPress: `wp.element`, con `wp.apiFetch` para REST y nonce, y `wp.i18n`.
  - No se cargan React, Vue ni bibliotecas de interfaz propias. Tampoco `@wordpress/components`, salvo piezas sin estilo propio que no alteren el diseño.
  - El código fuente en JSX vive en `plugins/bsc-chat/app/src/`.
  - `tools/build-bsc-chat-app.cjs` compila con esbuild (dependencia de desarrollo ya instalada), mapea `@wordpress/*` a `window.wp.*` y genera `plugins/bsc-chat/assets/app/app.js`, su mapa y `app.asset.php` con las dependencias y la versión.
  - El resultado compilado se versiona, porque producción no compila.
  - `npm run lint:app-build` comprueba que lo compilado coincide con la fuente.
- **Datos.** Solo se usan las rutas REST actuales de `bsc-chat/v1`, con sus permisos. La aplicación no decide permisos: oculta lo que el servidor niega y muestra el motivo.
- **Tiempo real, fase 1.** No hay WebSockets.
  - Una capa `live` hace consultas ligeras con `ETag` o cursor, cada 2–3 s si la pestaña está visible y la vista lo necesita. Cuando la pestaña no está visible se pausa y luego retrocede de forma progresiva.
  - Una sola pestaña consulta y avisa a las demás con `BroadcastChannel`.
  - La interfaz de `live` (`subscribe(topic, handler)`) permite cambiar después a WebSockets gestionados (fase 2) sin tocar las vistas.
- **Calidad.**
  - La aplicación muestra los estados obligatorios de PANEL.md §5.
  - Accesibilidad: teclado, foco, regiones `aria-live` y lector de pantalla.
  - Funciona desde 390 px. Respeta la preferencia de movimiento reducido.
  - El bundle inicial pesa menos de 150 KB comprimido y cada sección se carga por separado.
  - No usa estilos en línea, salvo valores dinámicos inevitables mediante variables CSS.
- **Migración por secciones.** Cada sección pasa a la aplicación en su ficha, y su vista PHP sigue funcionando hasta que el reemplazo está probado. Después, la URL antigua redirige a la ruta nueva de la aplicación.

## 2. Fichas

| Ficha | Alcance |
|---|---|
| APP01 | Base: carcasa, router, cabecera y navegación, cliente REST, capa `live`, estados comunes, compilación y pruebas. Inicio migrado como primera sección |
| APP02 | Conversaciones: bandeja, hilo, editor, traspaso, compra y carrito (paridad con `inbox.js`, `thread`, `composer`, `cart`) |
| APP03 | Asistente: personalidad, conocimiento, guías de venta, autonomía y campo de pruebas |
| APP04 | Ajustes y Equipo: canales, proveedores, auditoría y privacidad, horarios y asignación |
| APP05 | Automatizaciones (seguimiento, acciones internas) y retiro de las vistas PHP ya reemplazadas, con redirecciones |
