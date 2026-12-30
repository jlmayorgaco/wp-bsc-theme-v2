# TAL02 · Reserva por carrito y confirmación del taller

P3 · Talleres · ola 12 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de TAL02 acredita su alcance original. Para continuar «Reserva por carrito y confirmación del taller» revisar [CNX03](CNX03.md) (Conectar reservas y espera de talleres). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos pagos por una plaza dejan una reserva y una incidencia pendiente, sin segundo cobro iniciado por bot.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Usar las funciones de checkout y sincronización de Talleres. Revalidar términos, slot y cupos antes de confirmar. Distinguir enlace, reserva pendiente, confirmación y vencimiento.

La autoridad de cupos sigue en plugins/talleres. Usar funciones de store, checkout y orders. Separar entradas de productos físicos y comprobar dos intentos concurrentes.

## Entradas

- [TAL01](TAL01.md) Consultar horario y cotizar grupo
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), cupos, reservas y asistencia. [Guía comercial](../../VENTAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Workshops/PrepareBookingLink.php`
- `plugins/bsc-chat/src/Application/Workshops/OnBookingConfirmed.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php`
- `plugins/bsc-chat/src/Ports/WorkshopBookings.php`
- `plugins/bsc-chat/messages/es_CO/workshop-booking.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/TAL02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos solicitudes al último cupo mantienen una sola reserva efectiva. Informar vencimiento solo cuando existe y confirmar tras estado confirmed.
- [ ] Pago tardío después de liberar plaza exige asesora. Confirmación repetida no duplica asiento ni recordatorio. Solicitud de cesión sigue política vigente.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php TAL02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [TAL03](TAL03.md), [TAL04](TAL04.md).
