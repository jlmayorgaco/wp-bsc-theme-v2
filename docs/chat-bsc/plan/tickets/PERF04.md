# PERF04 · Reducir el coste del refresco sin perder avisos

R0 · Atención y protección · ola 24 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Comprobar revisión autorizada antes de materializar DTO. Compartir pulso, cortar en segundo plano y cargar pedidos solo al abrir Venta.

## Entradas

- [PERF03](PERF03.md) Paginar antes de leer y descifrar mensajes
- [SEC04](SEC04.md) Purgar datos al perder permisos durante la sesión
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OPS03](OPS03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/app/src/live.js`
- `plugins/bsc-chat/src/Http/InboxController.php`
- `plugins/bsc-chat/src/Infrastructure/Db/InboxRevision.php`
- `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx`
- `plugins/bsc-chat/tests/integration/PERF04.php`
- `tests/e2e/smoke/bsc-chat-perf04.spec.js`
- `docs/chat-bsc/evidencia/aceptacion/PERF04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/InboxReader.php` y `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OPS03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [PERF02](PERF02.md), [CAN05](CAN05.md).

## Criterios de aceptación

- [ ] Instrumentar 60 s en reposo y una ráfaga. 304 sin descifrado, cero pedidos con panel cerrado y actualización visible en p95 ≤5 s con red local.
- [ ] Reconectar con 200 al cambiar filtro, cuenta o permiso. Documentar consultas y latencia frente al sondeo anterior.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh PERF04`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-perf04.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PERF04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
