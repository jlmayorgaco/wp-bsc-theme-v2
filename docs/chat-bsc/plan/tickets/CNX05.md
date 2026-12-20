# CNX05 · Reportes de ventas, demoras y retención

R3 · Operación y fidelización · ola 35 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Conectar BI12 y BI13 con consultas acotadas y exportación agregada. Presentar ventas netas por día, producto y canal, demora p50 y p95, objeción y recompra con denominador.

## Entradas

- [BI14](BI14.md) Unificar eventos, ingresos y atribución sin duplicados
- [MKT15](MKT15.md) Calendario, disparadores y secuencias consentidas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [BI10](BI10.md), [BI11](BI11.md), [BI12](BI12.md), [BI13](BI13.md), [ADM17](ADM17.md), [NEG09](NEG09.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/reports/Reports.jsx`
- `plugins/bsc-chat/app/src/sections/reports/Demand.jsx`
- `plugins/bsc-chat/app/src/sections/campaigns/Results.jsx`
- `plugins/bsc-chat/src/Http/ReportsController.php`
- `plugins/bsc-chat/src/Http/RouteDescriptors.php`
- `plugins/bsc-chat/tests/integration/CNX05.php`
- `tests/e2e/smoke/bsc-chat-cnx05.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/CNX05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/automations/Followups.jsx` y `plugins/bsc-chat/app/src/sections/automations/Extensions.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh APP05`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app05.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [BI16](BI16.md).

## Criterios de aceptación

- [ ] Dataset de semana con cambio de día local y devolución cuadra con libro. Diferenciar cero, oculto, sin dato y fallo temporal.
- [ ] Ocultar grupos pequeños también en CSV y diferencias. Pregunta libre nunca ejecuta SQL y reintentar no duplica.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh CNX05`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-cnx05.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
