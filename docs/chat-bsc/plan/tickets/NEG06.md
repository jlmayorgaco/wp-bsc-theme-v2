# NEG06 · Encargos estructurados

P3 · Fidelización · ola 10 · revisión estándar · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG06 acredita su alcance original. Para continuar «Encargos estructurados» revisar [CRM05](CRM05.md) (Puntos, regalos, encargos y apartado en tienda). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos peticiones para la última unidad obtienen un apartado. Expirar repone una vez. Mostrar saldo solo a titular.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Tomar un encargo con producto, cantidad, contacto y abono requerido, y dejarlo como solicitud para el equipo.

El asistente no promete precio ni fecha de llegada. Una asesora confirma.

## Entradas

- [CRM02](CRM02.md) Bubble Points y encargos del showroom
- [IA12](IA12.md) Memoria del hilo y estado de la venta
- [Roadmap](../ROADMAP.md), hito H5.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Loyalty/SpecialOrder.php`
- `plugins/bsc-chat/src/Application/Loyalty/TakeSpecialOrder.php`
- `plugins/bsc-chat/messages/es_CO/special-order.md`
- `plugins/bsc-chat/tests/integration/NEG06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un encargo completo crea la solicitud con todos sus campos.
- [ ] Sin producto identificable el asistente pide el dato que falta o deriva.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG06`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
