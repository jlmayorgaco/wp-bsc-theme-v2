# OPS04 · Integrar compra, posventa, talleres y fidelización

P3 · Operación · ola 15 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS04 acredita su alcance original. Para continuar «Integrar compra, posventa, talleres y fidelización» revisar [SIM07](SIM07.md) (Simular ciclo de vida y comparar métricas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Recorrer un mes sin CLI, verificar una plaza, una guía, un pago neto y destinatarios elegibles. Ver el motivo de cada exclusión.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar servicios por capacidad, rutas restantes, adaptadores y páginas privadas. Registrar hooks de Woo una sola vez y regenerar textos. Ofrecer traspaso para rutas no aprobadas. Exponer acciones adicionales en modo asistido con listado y permisos.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [OPS06](OPS06.md) Acciones y pantallas adicionales con contrato explícito
- [OPS03](OPS03.md) Conectar el módulo supervisado y sus hooks
- [SALE07](SALE07.md) Panel de compra, cotización y confirmación
- [SALE08](SALE08.md) Cierre conversacional con aprobación explícita
- [POS03](POS03.md) Guía de uso y reseña voluntaria
- [POS04](POS04.md) Contrato de transportadora y piloto sin despachos
- [POS05](POS05.md) Unificar estado de entrega visible
- [TAL03](TAL03.md) Lista de espera y recordatorio de asistencia
- [TAL04](TAL04.md) Asistencia por QR y kit de la sesión
- [OUT04](OUT04.md) Recuperar cotización, carrito o intento fallido
- [OUT05](OUT05.md) Aviso de reposición por variante
- [OUT06](OUT06.md) Cumpleaños y cupón anual
- [OUT07](OUT07.md) Recompra parcial y reactivación
- [OUT08](OUT08.md) Panel de seguimiento y motivos de bloqueo
- [CRM02](CRM02.md) Bubble Points y encargos del showroom
- [CRM03](CRM03.md) Regalos, fidelización y recomendaciones compartibles
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/bootstrap.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/assets/js/app.js`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/OPS04.php`
- `plugins/bsc-chat/src/Infrastructure/Db/AuditStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/FollowupStore.php`
- `plugins/bsc-chat/tests/integration/ADM19.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`
- `plugins/bsc-chat/migrations/020_corpus_cases.php`
- `plugins/bsc-chat/src/Application/Assistant/PlayTurn.php`
- `plugins/bsc-chat/src/Http/AuditController.php`
- `plugins/bsc-chat/src/Http/ChannelSetupController.php`
- `plugins/bsc-chat/src/Http/PlaygroundController.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CorpusCases.php`
- `plugins/bsc-chat/src/Infrastructure/Store/PointsSource.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] El mapa de las 39 operaciones coincide con OpenAPI. Compra simulada, taller y baja pasan por las mismas protecciones. Verificar hooks y versiones de plantilla.
- [ ] Un servicio deshabilitado muestra estado y conserva atención manual. La caja de un comprador ajeno al chat sigue funcionando.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [QA03](QA03.md), [OPS05](OPS05.md).
