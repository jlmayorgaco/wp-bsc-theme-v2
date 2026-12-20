# OPS05 · Conectar medición y retiro de vínculos

P4 · Operación · ola 16 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OPS05 acredita su alcance original. Para continuar «Conectar medición y retiro de vínculos» revisar [BI14](BI14.md) (Unificar eventos, ingresos y atribución sin duplicados). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Una sesión con dos campañas y devolución conserva ingreso neto y una sola atribución con regla visible.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Enlazar proyecciones a cambios confirmados, sincronización programada y panel. Completar purga, configuración de analítica y endpoints separados. Documentar el calendario de tareas y su apagado.

Conectar mediante inyección y registro explícito. Comprobar que apagar la función mantiene la tienda y permite conciliar. Documentar reversión sin borrar datos.

## Entradas

- [OPS04](OPS04.md) Integrar compra, posventa, talleres y fidelización
- [BI07](BI07.md) Lector de Ads Insights con paginación
- [BI09](BI09.md) Validar compra única Pixel, servidor y GA4
- [BI11](BI11.md) Panel de campañas y experiencia de atención
- [BI12](BI12.md) Recompra, cohortes, objeciones y pruebas de guion
- [BI13](BI13.md) Preguntas sobre datos y resumen operativo
- [ARQUITECTURA](../../ARQUITECTURA.md), §5 y §9, arranque, integración y recuperación. [Contratos](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/bootstrap.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `plugins/bsc-chat/src/Application/Analytics/EraseSubject.php`
- `plugins/bsc-chat/assets/js/app.js`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/OPS05.php`
- `plugins/bsc-chat/routes/campaigns.php`
- `plugins/bsc-chat/routes/demand.php`
- `plugins/bsc-chat/src/Http/CampaignsController.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CampaignStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/PrivacyStore.php`
- `plugins/bsc-chat/tests/integration/ADM19.php`
- `plugins/bsc-chat/tests/integration/F09.php`
- `plugins/bsc-chat/tests/integration/NEG09.php`
- `plugins/bsc-chat/tests/integration/OPS03.php`
- `plugins/bsc-chat/migrations/021_automation_settings.php`
- `plugins/bsc-chat/routes/reports.php`
- `plugins/bsc-chat/src/Application/Outreach/CampaignOutcome.php`
- `plugins/bsc-chat/src/Http/AutomationsController.php`
- `plugins/bsc-chat/src/Http/DemandController.php`
- `plugins/bsc-chat/src/Infrastructure/Analytics/AnalyticsErasureStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/AutomationSettings.php`
- `plugins/bsc-chat/src/Infrastructure/Store/CampaignSources.php`
- `plugins/bsc-chat/src/Ports/AnalyticsErasure.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Reprocesar el mismo lote produce el mismo informe. Tras retiro ya no hay vínculos personales donde corresponde. La venta permanece conciliada.
- [ ] Apagar BI mantiene compra, bandeja y cobro. Caída del lector de Meta no bloquea checkout ni habilita exportaciones.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OPS05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [QA04](QA04.md), [QA07](QA07.md).
