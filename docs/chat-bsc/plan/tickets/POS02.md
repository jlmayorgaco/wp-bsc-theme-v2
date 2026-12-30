# POS02 · Confirmar recepción y resolver novedades

P3 · Posventa · ola 13 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de POS02 acredita su alcance original. Para continuar «Confirmar recepción y resolver novedades» revisar [CNX04](CNX04.md) (Verificar entrega, atender incidencias y pedir reseña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «No llegó» abre una sola incidencia y detiene encuesta y promociones. «Sí» solo confirma la entrega consultada.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Separar guía, fecha estimada y evidencia de entrega. Una pregunta con opciones todo bien, no llegó o novedad. Registrar caso, responsable, motivo y pausa de promoción ante incidencia.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS01](POS01.md) Guía y avisos de despacho
- [IN02](IN02.md) Toma, traspaso, asignación y cierre
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/AfterSales/AskAboutDelivery.php`
- `plugins/bsc-chat/src/Application/AfterSales/RecordDeliveryReply.php`
- `plugins/bsc-chat/src/Application/AfterSales/OpenIssue.php`
- `plugins/bsc-chat/src/Ports/DeliveryLedger.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Delivery.php`
- `plugins/bsc-chat/messages/es_CO/delivery.md`
- `plugins/bsc-chat/tests/integration/POS02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Con plazo verificable y canal permitido una sola pregunta. Recibido guarda origen y fecha. Producto faltante pasa a Por revisar con vínculo privado.
- [ ] Silencio no equivale a entrega. Si la transportadora discrepa prevalece la revisión. Cambio de dirección requiere validación de bodega.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php POS02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [POS03](POS03.md), [POS05](POS05.md).
