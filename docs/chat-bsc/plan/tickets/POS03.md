# POS03 · Guía de uso y reseña voluntaria

P3 · Posventa · ola 14 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de POS03 acredita su alcance original. Para continuar «Guía de uso y reseña voluntaria» revisar [CNX04](CNX04.md) (Verificar entrega, atender incidencias y pedir reseña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «No llegó» abre una sola incidencia y detiene encuesta y promociones. «Sí» solo confirma la entrega consultada.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Tras recepción confirmada ofrecer instrucciones vigentes por SKU y, según reglas, una reseña optativa. Separar opinión privada de contenido publicable. Evitar preguntas clínicas.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS02](POS02.md) Confirmar recepción y resolver novedades
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/AfterSales/OfferGuide.php`
- `plugins/bsc-chat/src/Application/AfterSales/RequestReview.php`
- `plugins/bsc-chat/messages/es_CO/care.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/POS03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos referencias reciben pasos aprobados y un solo acceso a evaluación. Un rechazo termina el seguimiento.
- [ ] Sin ficha, devolución, incidencia abierta, baja o reacción inesperada cancelar propuesta y ofrecer revisión según corresponda.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php POS03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
