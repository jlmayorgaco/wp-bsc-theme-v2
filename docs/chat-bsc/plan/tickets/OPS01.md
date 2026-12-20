# OPS01 · Observabilidad, pausa, reintento y recuperación

P1 · Operación · ola 8 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS01 acredita su alcance original. Para continuar «Observabilidad, pausa, reintento y recuperación» revisar [SUP01](SUP01.md) (Reconciliar una pausa de resultado incierto), [OPS09](OPS09.md) (Medir salud y recuperar cola estancada), [OPS08](OPS08.md) (Ensayar respaldo, apagado y restauración). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** POST aplicado y respuesta perdida muestra «Comprobando» y luego Activo. Una sola escritura incluso al cambiar de cuenta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Estado por canal, edad de cola, errores, versiones y último resultado sin secretos. Interruptor por canal. Barrer reservas vencidas, pagos huérfanos y trabajos atrasados con lotes y límites.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [DB03](DB03.md) Cola duradera y reservas de trabajo
- [META07](META07.md) Entregar con protección de generación
- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `GET /health` · `Ops_status` · `monitor` · — · 200 Health · `Operations/HealthQueries::status`
- `POST /pause` · `Ops_pause` · `configure` · Pause · 200 Command · `Operations/PauseChannel::handle`
- `GET /channels` · `Channels_status` · `configure` · — · 200 ChannelStatusPage · `Operations/HealthQueries::channels`

## Archivos propios

- `plugins/bsc-chat/src/Application/Operations/HealthQueries.php`
- `plugins/bsc-chat/src/Application/Operations/PauseChannel.php`
- `plugins/bsc-chat/src/Application/Operations/Reconcile.php`
- `plugins/bsc-chat/src/Infrastructure/Queue/Watchdog.php`
- `plugins/bsc-chat/src/Http/OpsController.php`
- `plugins/bsc-chat/src/Http/ChannelsController.php`
- `plugins/bsc-chat/tests/integration/OPS01.php`
- `plugins/bsc-chat/src/Ports/OperationsStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/OperationsStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/OperationsRecovery.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 8

Vincular OpsController y ChannelsController bajo RequestGuard. OperationsStore::gate permite usar el mismo control de salida en ProcessTurn y en los hechos de MessageDeliveryStore. Una cuenta nueva empieza pausada. OperationsRecovery revisa trabajos, vencimientos y pagos por cuenta y equipo. Watchdog requiere una señal interna y verificación de pago de WooCommerce. Nunca reintentar un resultado incierto.

## Criterios de aceptación

- [ ] Una pausa mantiene ingresos válidos, detiene salidas y conserva trazabilidad. Al recuperar, conciliar antes de reactivar. Dos barridos no producen doble envío.
- [ ] Canal caído, resultado incierto y cola sin progreso generan señal de revisión. Solo configure cambia la pausa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS03](OPS03.md).
