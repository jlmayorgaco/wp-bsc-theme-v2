# SIM07 · Simular ciclo de vida y comparar métricas

R3 · Operación y fidelización · ola 38 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Añadir acciones de reloj para cumpleaños, entrega, taller, grupo control, baja y reembolso. Exponer totales esperados y reales por rol.

## Entradas

- [SIM06](SIM06.md) Ensayar caídas de proveedor y traspaso
- [DAT01](DAT01.md) Retirar vínculos, exportar y borrar por finalidad
- [TAL05](TAL05.md) Registrar asistencia y entregar kit sin duplicar
- [MKT16](MKT16.md) Ofertas, contexto de respuesta y plantillas simuladas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OPS04](OPS04.md), [MVP01](MVP01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Simulation/LifecycleScenario.php`
- `plugins/bsc-chat/app/src/sections/simulation/Lifecycle.jsx`
- `plugins/bsc-chat/tests/integration/SIM07.php`
- `tests/e2e/smoke/bsc-chat-sim07.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/SIM07.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Storefront/Widget.php` y `plugins/bsc-chat/src/Http/WebChatController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh CON04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [QA11](QA11.md), [QA12](QA12.md).

## Criterios de aceptación

- [ ] Recorrer un mes sin CLI, verificar una plaza, una guía, un pago neto y destinatarios elegibles. Ver el motivo de cada exclusión.
- [ ] Repetir con semilla idéntica reproduce orden y métricas. Reiniciar no altera tienda ni otro ensayo.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh SIM07`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sim07.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM07.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
