# SIM03 · Abrir Practicar desde la bandeja integrada

R1 · Venta y práctica · ola 25 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Añadir el selector de datos a la cabecera. En móvil ubicarlo en Secciones. Practicar inicia un escenario dentro de la demo. Entrar no modifica el estado del bot en la tienda.

Consultar el [contrato de esta entrega](../SIMULACION.md) y conservar los flujos ya probados.

## Entradas

- [SIM02](SIM02.md) Exponer escenarios y comandos de simulación
- [UX06](UX06.md) Una entrada en BSC y navegación por tareas
- [SIM09](SIM09.md) Conectar las ocho secciones a una sesión demo aislada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [APP03](APP03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/simulation/Practice.jsx`
- `plugins/bsc-chat/app/src/sections/assistant/Playground.jsx`
- `plugins/bsc-chat/app/src/router.js`
- `plugins/bsc-chat/app/src/shell/Header.jsx`
- `plugins/bsc-chat/app/src/sections/home/Home.jsx`
- `tests/e2e/smoke/bsc-chat-sim03.spec.js`
- `plugins/bsc-chat/app/src/shell/Nav.jsx`
- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `sass/plugins/bsc-chat/assets/css/_workspace.scss`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/app/src/sections/conversations/demo.js`
- `tests/e2e/smoke/bsc-chat-sim-fixture.cjs`
- `tests/e2e/smoke/bsc-chat-sim09.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SIM03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/assistant/Assistant.jsx` y `plugins/bsc-chat/app/src/sections/assistant/Knowledge.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP03`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app03.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM04](SIM04.md), [IA28](IA28.md).

## Criterios de aceptación

- [ ] El control «Tienda / Datos demo» se distingue del estado del bot. En modo demo existe indicador textual constante, acceso a Practicar, reinicio confirmado y salida en un paso incluso a 320 px. Las ocho áreas usan SIM09.
- [ ] Conservar como referencia createDemoClient de la bandeja. No mantener dos mandos de demo independientes. Cambiar de ámbito con un acuse pendiente no descarga datos comerciales ni permite escribir en la otra fuente.
- [ ] Acceder desde hilo A y salir recupera A y borrador. Recargar ensayo recupera solo la ejecución propia o avisa caducidad.
- [ ] En móvil se ve ámbito con menú WP accesible. El modo tienda jamás usa rutas del simulador ni viceversa.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim03.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
