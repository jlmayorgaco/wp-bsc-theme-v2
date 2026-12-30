# OUT06 · Cumpleaños y cupón anual

P3 · Seguimiento · ola 13 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de OUT06 acredita su alcance original. Para continuar «Cumpleaños y cupón anual» revisar [SEG02](SEG02.md) (Activar reposición y cumpleaños consentidos). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Repetición de stock y doble cron de cumpleaños generan un contacto elegible y un premio anual como máximo.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Leer bsc_birthday y el beneficio anual de emails/bsc-followup-emails.php. Permitir día y mes voluntarios con compatibilidad validada. No codificar descuento ni crear otro cupón.

Ausencia de autorización efectiva implica bloqueo comercial. Antes de salir revisar nuevamente compra, baja, incidencia y reserva de contacto entre canales.

## Entradas

- [OUT03](OUT03.md) Evitar duplicar contacto con correo
- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), agenda única y reglas de contacto. [Reglas del canal](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/PlanBirthday.php`
- `plugins/bsc-chat/src/Infrastructure/Store/BirthdayBenefit.php`
- `plugins/bsc-chat/messages/es_CO/birthday.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/CON01.php`
- `plugins/bsc-chat/tests/integration/OUT06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Comprobar día local, fecha de expiración, cupón vigente y marca anual. Probar 29 de febrero con regla explícita de negocio.
- [ ] Sin permiso, cupón ya usado, año distinto o correo equivalente enviado no duplicar beneficio ni exponer código a terceros.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php OUT06` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS04](OPS04.md).
