# OUT05 · Aviso de reposición por variante

P3 · Seguimiento · ola 7 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT05 acredita su alcance original. Para continuar «Aviso de reposición por variante» revisar [SEG02](SEG02.md) (Activar reposición y cumpleaños consentidos). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Repetición de stock y doble cron de cumpleaños generan un contacto elegible y un premio anual como máximo.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Suscripción explícita a variante, canal, vencimiento y origen de stock. En cambio de inventario comprobar disponibilidad real y notificar una vez con enlace actualizado.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/WatchVariant.php`
- `plugins/bsc-chat/src/Application/Outreach/NotifyRestock.php`
- `plugins/bsc-chat/tests/integration/OUT05.php`
- `plugins/bsc-chat/src/Ports/RestockStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/RestockStore.php`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`
- `plugins/bsc-chat/migrations/005_restock.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración de la ola 7

Compartir la transacción con OUT02 y el esquema v2 coordinado en CRM01. El consumidor de reposición debe usar before_send para obtener la oferta una sola vez y validar permiso, titular, compra y existencias de la variante justo antes del transporte. La reserva no implica entrega confirmada.

## Criterios de aceptación

- [ ] Volver la presentación de 50 ml satisface solo esa solicitud. Compra, caducidad o retiro la cierran.
- [ ] Fluctuación a cero antes del envío, reposición de tamaño distinto y stock solo de showroom bloquean alerta web.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
