# MKT01 · Segmentos y campaña programable

P3 · Seguimiento · ola 13 · revisión especializada · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT01 acredita su alcance original. Para continuar «Segmentos y campaña programable» revisar [CNX02](CNX02.md) (Completar ciclo y coste de campaña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Duplicar no copia envíos ni aprobaciones. Pausar durante lote cancela pendientes y concilia en curso.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Entidad campaña con estados y un motor de segmentos: compró un producto o categoría, no compra hace N días, tiene puntos por vencer, preguntó y no compró. La audiencia se calcula con autorización vigente por finalidad y canal.

Toda salida pasa por el motor de contacto de OUT02. Sin autorización de marketing en ese canal la persona no entra. Horario permitido en America/Bogota y baja en un mensaje.

## Entradas

- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [OUT03](OUT03.md) Evitar duplicar contacto con correo
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [F09](F09.md) Puntos de extensión por descriptor
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/Segment.php`
- `plugins/bsc-chat/src/Domain/Outreach/Campaign.php`
- `plugins/bsc-chat/src/Application/Outreach/BuildAudience.php`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleCampaign.php`
- `plugins/bsc-chat/src/Ports/CampaignStore.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CampaignStore.php`
- `plugins/bsc-chat/src/Http/CampaignsController.php`
- `plugins/bsc-chat/routes/campaigns.php`
- `plugins/bsc-chat/migrations/019_campaigns.php`
- `plugins/bsc-chat/tests/integration/MKT01.php`
- `docs/chat-bsc/contratos/MKT01.yaml`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Las rutas se declaran en el descriptor propio de F09 y su contrato en `docs/chat-bsc/contratos/`. No editar `openapi.yaml` ni `Routes.php`. Migración reanudable y compatible, con el número reservado en esta ficha. No borra datos al desactivar.

## Criterios de aceptación

- [ ] Un segmento devuelve solo personas con autorización vigente y la campaña programada agenda un contacto por persona.
- [ ] Quien pidió la baja o compró después de armar la audiencia no recibe el mensaje. Fuera del horario permitido el envío se aplaza.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT01`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM07](ADM07.md), [MKT05](MKT05.md), [MKT06](MKT06.md), [MKT07](MKT07.md), [MKT09](MKT09.md), [MKT10](MKT10.md), [MKT12](MKT12.md).
