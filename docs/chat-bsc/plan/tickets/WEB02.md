# WEB02 · Widget de chat en la tienda

P1 · Experiencia · ola 7 · revisión estándar · trabajo local · hito H2

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de WEB02 acredita su alcance original. Para continuar «Widget de chat en la tienda» revisar [VENTA06](VENTA06.md) (Enlace accionable seguro en el widget Web), [ACC01](ACC01.md) (Accesibilidad completa de tienda y panel). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** En 390×570 y 1366×768 se activa por teclado y toque. Enlace revocado explica cómo pedir otro.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Burbuja y ventana de chat en la tienda con la identidad de BSC. Hilo, estados de envío, indicador de espera y aviso de que responde un asistente. Diseño móvil primero.

El script se carga diferido y solo cuando el módulo está activo. No se muestra en checkout ni en páginas de pago. Sin bibliotecas nuevas ni estilos en línea.

## Entradas

- [WEB01](WEB01.md) Adaptador del canal web y sesión firmada
- [UI02](UI02.md) Cliente REST, estado y sincronización
- [Roadmap](../ROADMAP.md), hito H2. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Storefront/Widget.php`
- `plugins/bsc-chat/assets/js/widget.js`
- `sass/plugins/bsc-chat/assets/css/widget.scss`
- `plugins/bsc-chat/assets/css/widget.css`
- `plugins/bsc-chat/assets/css/widget.css.map`
- `tests/e2e/smoke/bsc-chat-web02.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Editar Sass y regenerar CSS y mapa solo de los archivos propios.

## Criterios de aceptación

- [ ] Abrir, escribir, recibir respuesta y recargar conserva el hilo. Funciona a 320, 390 y 1366 px, con teclado y lector de pantalla.
- [ ] Con el módulo apagado no se emite marcado ni script. Medir que la página de producto no agrega peticiones bloqueantes.
- [ ] Cubrir carga, vacío, error recuperable, éxito y permiso retirado. Teclado y foco correctos. Adjuntar captura de escritorio y móvil sin datos reales.

## Verificación y entrega

`npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --workers=1` con datos locales de ensayo.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [WEB03](WEB03.md), [WEB04](WEB04.md), [CX01](CX01.md), [CX02](CX02.md).
