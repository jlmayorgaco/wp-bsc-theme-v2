# SIM05 · Reproducir compra, cobro y entrega sin CLI

R1 · Venta y práctica · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Dar controles para cotizar, agotar variante, pagar, duplicar webhook, devolver y entregar con los mismos casos de uso y dobles de puertos.

## Entradas

- [SIM04](SIM04.md) Conducir la misma historia desde tres roles
- [PAGO02](PAGO02.md) Contraentrega, cancelación y pago tardío
- [VENTA06](VENTA06.md) Enlace accionable seguro en el widget Web
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [QA03](QA03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Simulation/SalesScenario.php`
- `plugins/bsc-chat/app/src/sections/simulation/Events.jsx`
- `plugins/bsc-chat/tests/integration/SIM05.php`
- `tests/e2e/smoke/bsc-chat-sim05.spec.js`
- `plugins/bsc-chat/src/Application/Simulation/Practice.php`
- `plugins/bsc-chat/tests/integration/Practice.php`
- `tools/check-chat-contracts.cjs`
- `docs/chat-bsc/evidencia/aceptacion/SIM05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php` y `plugins/bsc-chat/src/Admin/Assets.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh SALE04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app06.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [SIM06](SIM06.md).

## Criterios de aceptación

- [ ] Desde la UI completar dos líneas, redirección local, aprobado repetido y entrega. Un asiento, una confirmación, cero cargos reales.
- [ ] Cambiar precio antes del canje, pago rechazado y webhook tardío muestran recuperación y razones. Restablecer vacía solo esta ejecución.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SIM05`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim05.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
