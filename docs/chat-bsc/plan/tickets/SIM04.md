# SIM04 · Conducir la misma historia desde tres roles

R1 · Venta y práctica · ola 26 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Reutilizar componentes de cliente, bandeja y supervisión con un cliente REST de ensayo cerrado. Mostrar actor, reloj, versión, pendientes, efectos bloqueados y motivo.

Consultar el [contrato de esta entrega](../SIMULACION.md) y conservar los flujos ya probados.

## Entradas

- [SIM03](SIM03.md) Abrir Practicar desde la bandeja integrada
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [CX02](CX02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/simulation/Roles.jsx`
- `plugins/bsc-chat/app/src/sections/simulation/Timeline.jsx`
- `plugins/bsc-chat/app/src/sections/simulation/Practice.jsx`
- `tests/e2e/smoke/bsc-chat-sim04.spec.js`
- `plugins/bsc-chat/src/Application/Simulation/Practice.php`
- `plugins/bsc-chat/src/Application/Simulation/PracticeSession.php`
- `plugins/bsc-chat/src/Application/Simulation/Run.php`
- `plugins/bsc-chat/tests/integration/SIM04.php`
- `tests/e2e/smoke/bsc-chat-sim-fixture.cjs`
- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `docs/chat-bsc/evidencia/aceptacion/SIM04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx` y `plugins/bsc-chat/app/src/sections/conversations/List.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP02`
- `bash tools/chat-test.sh SIM01`
- `bash tools/chat-test.sh SIM02`
- `bash tools/chat-test.sh SIM04`
- `bash tools/chat-test.sh SIM09`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app02.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM05](SIM05.md), [ACC01](ACC01.md).

## Criterios de aceptación

- [ ] Una clienta ficticia escribe mientras la asesora lee otro hilo. La entrada aparece sin recargar. Pausar, adelantar y reanudar el reloj y reiniciar la historia no deja temporizadores activos ni notificaciones reales.
- [ ] Transferir y tomar desde asesora pausa bot. Volver a clienta oculta notas, claves y criterios internos.
- [ ] Avanzar 24 h, invertir acuses y reiniciar deja el mismo historial al repetir semilla. Exportar sólo eventos sintéticos.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim04.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
