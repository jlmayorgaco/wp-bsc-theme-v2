# SIM02 · Exponer escenarios y comandos de simulación

R1 · Venta y práctica · ola 23 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Registrar lista, creación, lectura incremental, evento, adelanto y borrado de ejecución bajo capacidad específica y nonce. Enumerar eventos permitidos y caducidad.

## Entradas

- [SIM01](SIM01.md) Aislar un mundo de ensayo por ejecución
- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [ADM06](ADM06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Http/SimulationController.php`
- `plugins/bsc-chat/src/Http/RouteDescriptors.php`
- `plugins/bsc-chat/src/Module.php`
- `docs/chat-bsc/contratos/Simulacion.yaml`
- `plugins/bsc-chat/tests/integration/SIM02.php`
- `plugins/bsc-chat/routes/simulation.php`
- `plugins/bsc-chat/src/Admin/Capabilities.php`
- `docs/chat-bsc/evidencia/aceptacion/SIM02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Http/RequestGuard.php` y `plugins/bsc-chat/src/Http/Errors.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh HTTP01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SIM09](SIM09.md), [SIM03](SIM03.md), [CONTR01](CONTR01.md).

## Criterios de aceptación

- [ ] Repetir evento con igual clave y versión produce la misma secuencia. Otro actor, firma vieja o reloj regresivo se rechazan.
- [ ] Sólo datos de fixtures. Tras 30 min inactivos expirar y limpiar. Nunca aceptar destinos, comandos PHP ni URL libres.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh SIM02`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SIM02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
