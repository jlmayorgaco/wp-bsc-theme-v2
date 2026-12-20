# CNX07 · Estados de entrega y errores que permiten actuar

R0 · Atención y protección · ola 22 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Distinguir 202, entregado, fallido y resultado desconocido. Conservar HTTP, código y clave, nunca trazas. Mostrar error de pedidos sin confundir con vacío.

## Entradas

- [SUP01](SUP01.md) Reconciliar una pausa de resultado incierto
- [MSG01](MSG01.md) Mantener el texto escrito durante un envío
- [BOL01](BOL01.md) Aislar la bolsa al cambiar de conversación
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [UI02](UI02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/api.js`
- `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Thread.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Link.jsx`
- `tests/e2e/smoke/bsc-chat-cnx07.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CNX07.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/settings/Channels.jsx` y `plugins/bsc-chat/src/Application/Operations/PauseChannel.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [MSG02](MSG02.md), [UX05](UX05.md), [UX07](UX07.md).

## Criterios de aceptación

- [ ] Un 202 de compartir dice «En cola» hasta el acuse. Tras corte consultar antes de repetir y conservar la clave.
- [ ] 401 renueva sesión, 403 borra datos, 404 vuelve a lista, 409 refresca, 429 respeta espera y 503 permite reintentar lectura.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx07.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX07.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
