# NEG10 · Showroom: existencia y apartado

P3 · Compra · ola 8 · revisión especializada · trabajo local · hito H8

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG10 acredita su alcance original. Para continuar «Showroom: existencia y apartado» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Consultar si un producto está en el showroom y apartarlo para recoger, con identidad verificada.

Respeta el stock dual de BSC. El apartado vence y libera la unidad.

## Entradas

- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [CRM02](CRM02.md) Bubble Points y encargos del showroom
- [Roadmap](../ROADMAP.md), hito H8.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Store/ShowroomStock.php`
- `plugins/bsc-chat/src/Application/Sales/ReserveForPickup.php`
- `plugins/bsc-chat/messages/es_CO/showroom.md`
- `plugins/bsc-chat/tests/integration/NEG10.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Apartar una unidad disponible la reserva hasta la hora indicada.
- [ ] Sin existencia en showroom se ofrece el envío. Un apartado vencido libera la unidad.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG10`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
