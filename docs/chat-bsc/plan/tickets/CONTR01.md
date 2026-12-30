# CONTR01 · Inventariar contratos activos y corregir diferencias

R1 · Venta y práctica · ola 24 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Cruzar rutas efectivas, método, permiso, versión, respuesta, idempotencia y errores con base OpenAPI, extensiones y fragmentos. Identificar rutas internas y retiradas.

## Entradas

- [SEC03](SEC03.md) Entregar responsable y ventana reales por hilo
- [SIM02](SIM02.md) Exponer escenarios y comandos de simulación
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [HTTP02](HTTP02.md), [OPS06](OPS06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/contratos/registro.json`
- `tools/check-chat-contracts.cjs`
- `docs/chat-bsc/API.md`
- `docs/chat-bsc/evidencia/aceptacion/CONTR01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Inbox/InboxQueries.php` y `plugins/bsc-chat/src/Application/Inbox/WindowStatus.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh HTTP02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Contrastar fuentes, artefactos y evidencia desde una copia limpia. Identificar la primera diferencia y detener el cierre si persiste.
3. Documentar el resultado observable para [QA11](QA11.md), [QA12](QA12.md).

## Criterios de aceptación

- [ ] El informe distingue la cobertura de las 39 operaciones base de todas las rutas montadas. Fallar por ruta huérfana, duplicada o permiso distinto.
- [ ] Una operación simulada nunca delega en el handler real. Guardar inventario con datos públicos de prueba.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `npm run check` y acta reproducible con mediciones y resultados por criterio.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CONTR01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
