# SEC04 · Purgar datos al perder permisos durante la sesión

R0 · Atención y protección · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Invalidar selección, historial, pedidos, borradores y suscripciones al recibir revocación, cambio de usuario o reasignación fuera de equipo.

## Entradas

- [SEC03](SEC03.md) Entregar responsable y ventana reales por hilo
- [MSG01](MSG01.md) Mantener el texto escrito durante un envío
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [DB04](DB04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/sections/conversations/store.js`
- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `tests/e2e/smoke/bsc-chat-sec04.spec.js`
- `plugins/bsc-chat/app/src/shell/Shell.jsx`
- `docs/chat-bsc/evidencia/aceptacion/SEC04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php` y `plugins/bsc-chat/src/Application/Inbox/WindowStatus.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh DB04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [PERF04](PERF04.md), [SIM09](SIM09.md), [CAN03](CAN03.md).

## Criterios de aceptación

- [ ] Un 403 seguido de una respuesta vieja no repinta datos ni dispara sondeos de ese hilo.
- [ ] Otra asesora autorizada puede retomarlo. La pestaña que recupera foco consulta permisos antes de mostrar el texto.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-sec04.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEC04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
