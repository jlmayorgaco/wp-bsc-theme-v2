# STG01 · Preparar staging saneado y cerrado

R4 · Validación y entornos · ola 42 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Solicitar entorno autorizado equivalente a PHP, BD y caché destino. Cargar solo datos sintéticos o saneados antes de entrar. Negar salidas no autorizadas.

## Entradas

- [FIN01](FIN01.md) Cerrar el producto local con evidencia reproducible
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [F07](F07.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `docs/chat-bsc/operacion/staging.md`
- `docs/chat-bsc/evidencia/aceptacion/STG01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Db/CartStore.php` y `plugins/bsc-chat/src/Infrastructure/Db/Outbox.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh QA04`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [OPS08](OPS08.md), [QA09](QA09.md), [QA10](QA10.md), [IA10](IA10.md), [IA22](IA22.md), [IA24](IA24.md), [IA35](IA35.md), [QA02](QA02.md), [POS06](POS06.md), [QA06](QA06.md).

## Criterios de aceptación

- [ ] Comprobar destinatarios sumidero, robots, copias, separación de dominios y cuentas de prueba. Una compra sintética no llega a producción.
- [ ] Restaurar desde cero y comparar versión e índices. Ante dato personal abortar y aislar copia.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/STG01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.
