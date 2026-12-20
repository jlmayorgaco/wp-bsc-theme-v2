# Aplicación de Chat BSC dentro de wp-admin

La aplicación está montada en el área de contenido de wp-admin. [Entrada actual](../../../plugins/bsc-chat/app/src/index.jsx) · [Montaje PHP](../../../plugins/bsc-chat/src/Admin/App.php) · [Sass](../../../sass/plugins/bsc-chat/assets/css/).

## 1. Requisitos

- **Ubicación.** El menú lateral y la barra superior de WordPress siguen visibles; no es una aplicación aparte ni a pantalla completa. Se entra por BSC → Chat BSC (ADM21).
- **Navegación sin recargar.** Las secciones y pestañas cambian sin recargar la página.
  - Cada vista tiene su URL (`admin.php?page=bsc-chat#/conversaciones/123`), así que Atrás, Adelante, recargar y abrir en otra pestaña funcionan.
  - El foco y el título de la página se actualizan al cambiar de vista.
- **Diseño integrado.** [Contrato vigente](INTERFAZ.md) y [galería actual](../DESIGN.md). Mantener WordPress, banda rosa y tipografía del sistema. El rediseño sustituye la antigua navegación de pestañas.
- **Tecnología.**
  - React de WordPress: `wp.element`, con `wp.apiFetch` para REST y nonce. Revisar las dependencias emitidas por el compilador.
  - No se cargan React, Vue ni bibliotecas de interfaz propias. Tampoco `@wordpress/components`, salvo piezas sin estilo propio que no alteren el diseño.
  - El código fuente en JSX vive en `plugins/bsc-chat/app/src/`.
  - `tools/build-bsc-chat-app.cjs` compila con esbuild (dependencia de desarrollo ya instalada), mapea `@wordpress/*` a `window.wp.*` y genera `plugins/bsc-chat/assets/app/app.js`, su mapa y `app.asset.php` con las dependencias y la versión.
  - El resultado compilado se versiona, porque producción no compila.
  - `npm run lint:app-build` comprueba que lo compilado coincide con la fuente.
- **Datos.** Las pantallas de tienda usan las rutas REST de `bsc-chat/v1`, con sus permisos. La aplicación no decide permisos: oculta lo que el servidor niega y muestra el motivo.
- **Sincronización.** PERF02–04 miden el sondeo y validan caché por usuario y versión antes de generar el contenido. Suspender trabajo oculto y reconciliar al volver. Cualquier coordinación entre pestañas se limita a la misma sesión autorizada.
- **Calidad.**
  - La aplicación muestra los estados obligatorios de [la sección 5 del panel](PANEL.md#5-patrones-comunes).
  - Accesibilidad: teclado, foco, regiones `aria-live` y lector de pantalla.
  - Funciona desde 320 px. Respeta la preferencia de movimiento reducido.
  - El objetivo para el bundle inicial es menos de 150 KB comprimido. La entrada actual importa las secciones en un solo paquete. Medir antes de decidir si se divide. Las consultas de negocio deben limitarse a las vistas activas.
  - No usa estilos en línea, salvo valores dinámicos inevitables mediante variables CSS.
- **Migración.** APP05 retiró las pantallas PHP reemplazadas. Conservar compatibilidad de URL sin reintroducir vistas duplicadas.

## 2. Fichas de base

Las tareas posteriores se detallan en el [índice](INDICE.md). Datos demo requiere un cliente aislado, contratos de simulación y limpieza de suscripciones al cambiar de ámbito. Consultar [SIM01–09](SIMULACION.md).

| Ficha | Alcance |
|---|---|
| APP01 | Base: carcasa, router, cabecera y navegación, cliente REST, capa `live`, estados comunes, compilación y pruebas. Inicio migrado como primera sección |
| APP02 | Conversaciones: bandeja, hilo, editor, traspaso, compra y carrito (paridad con `inbox.js`, `thread`, `composer`, `cart`) |
| APP03 | Asistente: personalidad, conocimiento, guías de venta, autonomía y campo de pruebas |
| APP04 | Ajustes y Equipo: canales, proveedores, auditoría y privacidad, horarios y asignación |
| APP05 | Automatizaciones (seguimiento, acciones internas) y retiro de las vistas PHP ya reemplazadas, con redirecciones |
| APP06 | Bolsa, revisión de compra y enlace de pago en Conversaciones. Comprobar aislamiento entre hilos y permisos en BOL01 y SEC01. |
