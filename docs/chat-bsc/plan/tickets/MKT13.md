# MKT13 · Respuesta con contexto de campaña

P3 · Asistente · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT13 acredita su alcance original. Para continuar «Respuesta con contexto de campaña» revisar [MKT16](MKT16.md) (Ofertas, contexto de respuesta y plantillas simuladas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Duplicado idéntico concilia. Mismo nombre con contenido distinto exige revisión. Responder referencia la oferta correcta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Cuando alguien responde a una campaña, el asistente sabe qué se le ofreció y continúa desde ahí.

El contexto incluye solo la campaña y su oferta. Caduca con la vigencia de la oferta.

## Entradas

- [MKT10](MKT10.md) Convivencia, topes y grupo de control
- [IA12](IA12.md) Memoria del hilo y estado de la venta
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Assistant/CampaignContext.php`
- `plugins/bsc-chat/tests/integration/MKT13.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Responder «sí, lo quiero» a una campaña de recompra arma la cotización de ese producto.
- [ ] Con la oferta vencida el asistente lo dice y no la aplica.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT13`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
