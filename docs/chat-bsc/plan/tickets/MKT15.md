# MKT15 · Calendario, disparadores y secuencias consentidas

R3 · Operación y fidelización · ola 34 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Conectar temporada, señal permitida, segundo paso y exclusión por compra o respuesta. Mostrar horario local y motivo de bloqueo.

## Entradas

- [CNX02](CNX02.md) Completar ciclo y coste de campaña
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM08](ADM08.md), [ADM15](ADM15.md), [MKT06](MKT06.md), [MKT07](MKT07.md), [MKT08](MKT08.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/campaigns/Calendar.jsx`
- `plugins/bsc-chat/app/src/sections/automations/Followups.jsx`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/MKT15.php`
- `tests/e2e/smoke/bsc-chat-mkt15.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/MKT15.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/sections/campaigns/Builder.jsx` y `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app05.spec.js --project=desktop --workers=1 --retries=0`
- `bash tools/chat-test.sh ADM08`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [CNX05](CNX05.md).

## Criterios de aceptación

- [ ] Primer envío simulado más respuesta cancela el segundo. Reprogramación mantiene un solo trabajo vigente.
- [ ] Fecha pasada o campaña archivada no despierta. Reintentos respetan tope global y baja posterior.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh MKT15`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-mkt15.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/MKT15.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
