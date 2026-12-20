# MKT03 · Origen del chat por anuncio

P4 · Analítica · ola 8 · revisión estándar · trabajo local · hito H4

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT03 acredita su alcance original. Para continuar «Origen del chat por anuncio» revisar [BI14](BI14.md) (Unificar eventos, ingresos y atribución sin duplicados). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Una sesión con dos campañas y devolución conserva ingreso neto y una sola atribución con regla visible.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Guardar el dato de referencia que Meta envía cuando un chat nace de un anuncio de clic a WhatsApp o a Instagram, y asociarlo al episodio.

Solo identificadores de anuncio y campaña. Sin datos personales adicionales.

## Entradas

- [META05](META05.md) Ingreso confirmado y procesamiento ordenado
- [BI03](BI03.md) Interacciones, comentarios y tiempos de atención
- [Roadmap](../ROADMAP.md), hito H4.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/ReferralCodec.php`
- `plugins/bsc-chat/src/Application/Analytics/RecordReferral.php`
- `plugins/bsc-chat/tests/integration/MKT03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un primer mensaje con referencia deja el episodio atribuido a ese anuncio.
- [ ] Una referencia mal formada se ignora sin romper el ingreso.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT03`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
