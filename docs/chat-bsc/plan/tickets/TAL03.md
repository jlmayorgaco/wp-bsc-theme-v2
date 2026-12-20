# TAL03 · Lista de espera y recordatorio de asistencia

P3 · Talleres · ola 13 · revisión estándar · trabajo local

## Resultado y alcance

Integrar plugins/talleres/mail.php. Guardar preferencia de horario y grupo en metadatos protegidos del trabajo. Avisar solo cuando quepa el grupo. Coordinar correo de 24 h, ubicación y calendario.

La autoridad de cupos sigue en plugins/talleres. Usar funciones de store, checkout y orders. Separar entradas de productos físicos y comprobar dos intentos concurrentes.

## Entradas

- [TAL02](TAL02.md) Reserva por carrito y confirmación del taller
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), cupos, reservas y asistencia. [Guía comercial](../../VENTAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Workshops/NotifySeats.php`
- `plugins/bsc-chat/src/Application/Workshops/PlanReminder.php`
- `plugins/bsc-chat/messages/es_CO/workshop.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/TAL03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Grupo de dos recibe borrador al aparecer dos cupos. Una sola plaza no dispara el aviso. El recordatorio trae fecha y sede actuales.
- [ ] Cancelación, cambio de hora o permiso retirado invalidan la salida antigua. Avisar disponibilidad no promete reserva.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php TAL03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
