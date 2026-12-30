# BOL01 · Aislar la bolsa al cambiar de conversación

R0 · Atención y protección · ola 21 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Revisar la corrección local de lecturas y comandos por hilo, versión y generación. Extender cobertura del caso de la asesora a los canales y errores tardíos.

Consultar el [contrato de esta entrega](../ENTREGA.md) y conservar los flujos ya probados.

## Entradas

- [APP06](APP06.md) Bolsa y enlace de pago en Conversaciones
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [SALE07](SALE07.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/Cart.jsx`
- `tests/e2e/smoke/bsc-chat-app06.spec.js`
- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `plugins/bsc-chat/src/Http/InboxController.php`
- `docs/chat-bsc/evidencia/aceptacion/BOL01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/conversations/Link.jsx` y `plugins/bsc-chat/app/src/sections/conversations/store.js`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CNX07](CNX07.md), [VENTA05](VENTA05.md).

## Criterios de aceptación

- [ ] El buscador y la edición permanecen inactivos antes de tomar el hilo o sin permiso de venta. Una bolsa vacía no provoca un 404 cada diez segundos. Distinguir ausencia autorizada de recurso inaccesible sin filtrar su existencia.
- [ ] Abrir A, B y A con ambas versiones 1. Invertir tres GET y un error. Cada cabecera conserva sus productos y subtotal.
- [ ] Una respuesta con thread_id distinto bloquea Guardar y Compartir. Un POST demorado de A nunca actualiza B.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/BOL01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
