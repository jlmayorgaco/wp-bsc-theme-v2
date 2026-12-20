# OUT04 · Recuperar cotización, carrito o intento fallido

P3 · Seguimiento · ola 13 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT04 acredita su alcance original. Para continuar «Recuperar cotización, carrito o intento fallido» revisar [SEG01](SEG01.md) (Recuperar compra y recompra sin duplicar). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Compra completada el mismo minuto cancela ambos seguimientos. Recompra parcial actualiza solo su variante.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Distinguir cotización guardada con fecha solicitada, carrito abandonado y pago incierto. Releer carrito y disponibilidad. Recordar una vez por motivo permitido con importe vigente.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT03](OUT03.md) Evitar duplicar contacto con correo
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/RecoverCart.php`
- `plugins/bsc-chat/messages/es_CO/reminder.md`
- `plugins/bsc-chat/src/Ports/RecoverySource.php`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/OUT04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Cotización autorizada aún vigente crea un borrador. Si el total cambió, informar antes de continuar. Un pago ya confirmado cancela.
- [ ] Pago incierto pasa a verificación sin segundo cobro. Compra posterior en otro canal vinculado y baja cancelan el envío.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT04` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
