# SIM01 · Aislar un mundo de ensayo por ejecución

R1 · Venta y práctica · ola 22 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Crear run_id opaco ligado a sitio, actor y semilla. Inyectar reloj, identidades, Woo, Meta, IA, correo, analítica y pagos falsos por construcción, con red denegada.

Consultar el [contrato de esta entrega](../SIMULACION.md) y conservar los flujos ya probados.

## Entradas

- [F02](F02.md) Banco de pruebas aislado y reloj controlable
- [META02](META02.md) Contrato de canal y transporte de prueba
- [MVP01](MVP01.md) Cierre del MVP simulado en local
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [F03](F03.md), [F09](F09.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Simulation/Run.php`
- `plugins/bsc-chat/src/Infrastructure/Simulation/World.php`
- `plugins/bsc-chat/src/Ports/SimulationStore.php`
- `plugins/bsc-chat/tests/integration/SIM01.php`
- `docs/chat-bsc/evidencia/aceptacion/SIM01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Ports/Clock.php` y `plugins/bsc-chat/src/Ports/ChannelAdapter.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh F02`
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --project=desktop --workers=1 --retries=0`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SIM08](SIM08.md), [SIM02](SIM02.md).

## Criterios de aceptación

- [ ] Separar completamente el contexto de prueba de la sesión comercial. Preparar un contrato para semilla de SIM08 y comandos de SIM02. Evitar cargar servicios del sitio antes de decidir el ámbito de ejecución.
- [ ] Dos sesiones con los mismos IDs de pedido y canal jamás comparten eventos. Reiniciar cambia generación y descarta callbacks viejos.
- [ ] Sin adaptador falso abortar antes de arrancar. Cero HTTP, tablas reales, wp_mail, cron, cookies de compra o llaves de producción.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh SIM01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
