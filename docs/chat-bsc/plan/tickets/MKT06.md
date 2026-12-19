# MKT06 · Calendario comercial y campañas de temporada

P3 · Seguimiento · ola 14 · revisión estándar · trabajo local · hito H6

## Resultado y alcance

Calendario de fechas comerciales de Colombia (Navidad, San Valentín, Día de la Mujer, Día de la Madre, Amor y Amistad, Black Friday) y fechas propias de BSC. Cada fecha prepara un borrador de campaña con anticipación.

El borrador nunca se envía sin aprobación. Las fechas móviles se calculan por año.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/SeasonalDate.php`
- `plugins/bsc-chat/src/Application/Outreach/SeasonCalendar.php`
- `plugins/bsc-chat/src/Application/Outreach/PrepareSeasonal.php`
- `plugins/bsc-chat/config/calendario-co.php`
- `plugins/bsc-chat/tests/unit/MKT06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Con la anticipación configurada, una fecha próxima crea su borrador una sola vez.
- [ ] El Día de la Madre y Amor y Amistad caen en la fecha correcta de dos años distintos.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT06`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM15](ADM15.md).
