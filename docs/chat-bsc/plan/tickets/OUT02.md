# OUT02 · Motor de contacto y agenda cancelable

P1 · Seguimiento · ola 6 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT02 acredita su alcance original. Para continuar «Motor de contacto y agenda cancelable» revisar [BAJA01](BAJA01.md) (Dar prioridad al retiro de permiso), [CNX01](CNX01.md) (Resolver hechos reales y programar contactos), [LAN05](LAN05.md) (Activar seguimiento por finalidad y canal). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «Porfa no me escriban más», «No me vuelvan a escribir, por favor» y «No me manden más promos» suprimen promoción incluso ya programada.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Separar servicios y promociones. Verificar justo al enviar finalidad, autorización, baja, horario, exclusiones, límites, compra, stock, atención y plantilla. Límite piloto configurable de una promoción semanal por persona vinculada.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT01](OUT01.md) Permisos, retiro y supresión por finalidad
- [META06](META06.md) Política de salida y vencimiento del canal
- [DB03](DB03.md) Cola duradera y reservas de trabajo
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `GET /followups` · `Followups_list` · `followup` · — · 200 FollowupPage · `Outreach/OutreachQueries::jobs`
- `POST /followups/{job_id}/cancel` · `Followups_cancel` · `followup` · Transfer · 200 Followup · `Outreach/CancelFollowup::handle`
- `GET /rules` · `Followups_rules` · `configure` · — · 200 Rules · `Outreach/OutreachQueries::rules`
- `PUT /rules` · `Followups_update` · `configure` · Rules · 200 Rules · `Outreach/UpdateRules::handle`

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/ContactPolicy.php`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`
- `plugins/bsc-chat/src/Application/Outreach/CancelFollowup.php`
- `plugins/bsc-chat/src/Application/Outreach/UpdateRules.php`
- `plugins/bsc-chat/src/Application/Outreach/OutreachQueries.php`
- `plugins/bsc-chat/src/Http/FollowupsController.php`
- `plugins/bsc-chat/tests/integration/OUT02.php`
- `plugins/bsc-chat/src/Ports/FollowupStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/FollowupStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/ConsentStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Programar borrador, listar, cancelar dos veces, modificar reglas y reevaluar al vencimiento. Instagram proactivo comercial apagado en piloto.
- [ ] Ausencia de evidencia o exclusiones sin comprobar bloquea promoción. Un reclamo abierto vence sobre una receta de campaña.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [OUT05](OUT05.md), [OUT08](OUT08.md), [CRM03](CRM03.md), [OPS03](OPS03.md), [OPS06](OPS06.md), [OUT03](OUT03.md), [TAL03](TAL03.md), [POS03](POS03.md).
