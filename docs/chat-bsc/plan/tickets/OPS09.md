# OPS09 · Medir salud y recuperar cola estancada

R2 · Canales y asistencia · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Exponer edad de cola, reintentos, casos inciertos, latencia, coste y última ejecución por canal. Integrar Action Scheduler con recuperación de reserva caducada.

## Entradas

- [DB05](DB05.md) Migraciones pequeñas reanudables y compatibles
- [CAN03](CAN03.md) Evitar envíos tardíos tras toma o pausa
- [OPS12](OPS12.md) Instalar y actualizar sin depender del mu-plugin local
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OPS01](OPS01.md), [DB03](DB03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Operations/Health.php`
- `plugins/bsc-chat/src/Http/HealthController.php`
- `plugins/bsc-chat/app/src/sections/home/Home.jsx`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/OPS09.php`
- `tests/e2e/smoke/bsc-chat-ops09.spec.js`
- `plugins/bsc-chat/src/Infrastructure/Db/OperationsRecovery.php`
- `plugins/bsc-chat/src/Infrastructure/Db/OperationsStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/Outbox.php`
- `plugins/bsc-chat/src/Application/Operations/Reconcile.php`
- `plugins/bsc-chat/tests/integration/ops09-sql.php`
- `docs/chat-bsc/evidencia/aceptacion/OPS09.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. Consultar [interfaz](../INTERFAZ.md). Integración recompila los artefactos compartidos desde las fuentes.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/Schema.php` y `plugins/bsc-chat/src/Application/Inbox/DeliverMessage.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OPS01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Verificar la vista integrada en WordPress con estado de espera, éxito y permiso retirado. Reutilizar componentes y adaptadores existentes.
3. Documentar el resultado observable para [OPS13](OPS13.md), [OPS10](OPS10.md), [CNX01](CNX01.md), [OPS11](OPS11.md).

## Criterios de aceptación

- [ ] Verificar trabajo con navegador y administrador cerrados, latido del programador, recuperación de bloqueo huérfano, límite de reintentos e inhibición por cuenta. No descargar una cola atrasada sin reevaluar ventanas y bajas.
- [ ] Worker interrumpido tras acuse no repite efecto. Supervisión ve alerta, motivo y una acción segura para reconciliar.
- [ ] Sin cron o proveedor, la venta web sigue disponible. Logs solo con IDs opacos, versión, tiempo y código.
- [ ] En 1366 × 768 y 390 × 844 mantener visible la navegación nativa cuando corresponda, acceso por teclado y recuperación tras error. Cero solicitudes a proveedores reales.

## Verificación y entrega

- `bash tools/chat-test.sh OPS09`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-ops09.spec.js --workers=1 --retries=0` sobre el bundle reconstruido.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/OPS09.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Ante regresión volver al componente anterior y recompilar, conservando datos y permisos.
