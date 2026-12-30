# MKT04 · Reseña y referida tras la entrega

P3 · Posventa · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT04 acredita su alcance original. Para continuar «Reseña y referida tras la entrega» revisar [CNX04](CNX04.md) (Verificar entrega, atender incidencias y pedir reseña). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «No llegó» abre una sola incidencia y detiene encuesta y promociones. «Sí» solo confirma la entrega consultada.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Días después de la entrega confirmada, pedir la reseña del producto y ofrecer el código de referida.

Un contacto por pedido. Nunca con novedad o reclamo abierto.

## Entradas

- [POS03](POS03.md) Guía de uso y reseña voluntaria
- [CRM03](CRM03.md) Regalos, fidelización y recomendaciones compartibles
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/AskReview.php`
- `plugins/bsc-chat/src/Application/Outreach/OfferReferral.php`
- `plugins/bsc-chat/messages/es_CO/review-ask.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/MKT04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Una entrega confirmada agenda la solicitud y la reseña queda vinculada al producto.
- [ ] Con reclamo abierto no se agenda.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT04`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
