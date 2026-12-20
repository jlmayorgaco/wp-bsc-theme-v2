# TAL01 · Consultar horario y cotizar grupo

P3 · Talleres · ola 3 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de TAL01 acredita su alcance original. Para continuar «Consultar horario y cotizar grupo» revisar [CNX03](CNX03.md) (Conectar reservas y espera de talleres). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos pagos por una plaza dejan una reserva y una incidencia pendiente, sin segundo cobro iniciado por bot.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Adaptar plugins/talleres/store.php. Leer sesiones publicadas, bsc_workshops_counts, disponibilidad y bsc_workshops_unit_price. Cotizar por horario y tamaño de grupo.

La autoridad de cupos sigue en plugins/talleres. Usar funciones de store, checkout y orders. Separar entradas de productos físicos y comprobar dos intentos concurrentes.

## Entradas

- [CAT01](CAT01.md) Dinero, variante y oferta comercial
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), cupos, reservas y asistencia. [Guía comercial](../../VENTAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Workshops/QuoteSeats.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WorkshopCatalog.php`
- `plugins/bsc-chat/src/Ports/Workshops.php`
- `plugins/bsc-chat/tests/integration/TAL01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos amigas ven solo horarios con dos plazas y el descuento de grupo calculado por el módulo. Precio por persona y total coherentes.
- [ ] Taller de demo, horario pasado, cerrado, sin precio o con una plaza no se ofertan para dos personas.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php TAL01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS06](OPS06.md), [TAL02](TAL02.md).
