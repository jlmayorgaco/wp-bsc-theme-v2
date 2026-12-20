# OUT03 · Evitar duplicar contacto con correo

P3 · Seguimiento · ola 12 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT03 acredita su alcance original. Para continuar «Evitar duplicar contacto con correo» revisar [MKT14](MKT14.md) (Convivencia entre canales y grupo de control). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Control configurado al 20 % en fixture conserva integrantes tras reinicio y no recibe contacto ni correo alterno.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Integrar bsc_cart_reminder_allowed y una reserva única compartida por motivo, persona y período antes de enviar en cada canal. Mantener el correo actual por defecto mientras el chat esté apagado.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `inc/abandoned-cart.php`
- `emails/bsc-followup-emails.php`
- `plugins/bsc-chat/src/Application/Outreach/ReserveContact.php`
- `plugins/bsc-chat/src/Ports/ContactReservations.php`
- `plugins/bsc-chat/src/Ports/ContactFacts.php`
- `plugins/bsc-chat/src/Infrastructure/Store/ContactReservations.php`
- `plugins/bsc-chat/tests/integration/OUT03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos ejecuciones simultáneas de email y chat para el mismo carrito producen un ganador. Una compra posterior cancela el trabajo.
- [ ] Resultado ambiguo del correo va a conciliación. Un retiro entre programación y envío gana la carrera. No suprimir correos transaccionales por limitar marketing.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [OUT04](OUT04.md), [OUT06](OUT06.md), [OUT07](OUT07.md).
