# MKT09 · Redacción asistida y plantillas de Meta

P3 · Seguimiento · ola 14 · revisión especializada · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT09 acredita su alcance original. Para continuar «Redacción asistida y plantillas de Meta» revisar [MKT16](MKT16.md) (Ofertas, contexto de respuesta y plantillas simuladas), [CNX08](CNX08.md) (Conciliar plantillas de Meta en cuenta de ensayo). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Duplicado idéntico concilia. Mismo nombre con contenido distinto exige revisión. Responder referencia la oferta correcta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

El asistente propone el texto de la campaña con variables (nombre, producto comprado, recomendación según perfil). Una persona aprueba. Registro de plantillas con su categoría y estado de aprobación en Meta.

Nada generado se envía sin aprobación humana. Las variables se rellenan en el servidor con datos verificados. Sin afirmaciones de salud ni urgencia falsa.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [IA14](IA14.md) Respuesta redactada con herramientas de lectura
- [META06](META06.md) Política de salida y vencimiento del canal
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/DraftCopy.php`
- `plugins/bsc-chat/src/Application/Outreach/SubmitTemplate.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/TemplateRegistry.php`
- `plugins/bsc-chat/prompts/campaign-copy.md`
- `plugins/bsc-chat/tests/integration/MKT09.php`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/src/Ports/TemplateStore.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un borrador propuesto queda pendiente de aprobación y, aprobado, se registra como plantilla en espera de Meta.
- [ ] Una plantilla rechazada o pausada por Meta bloquea las campañas que la usan y lo informa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT09`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
