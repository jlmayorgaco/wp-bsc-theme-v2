# MKT11 · Respaldo por correo

P3 · Seguimiento · ola 15 · revisión estándar · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT11 acredita su alcance original. Para continuar «Respaldo por correo» revisar [MKT14](MKT14.md) (Convivencia entre canales y grupo de control). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Control configurado al 20 % en fixture conserva integrantes tras reinicio y no recibe contacto ni correo alterno.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Si la persona no tiene autorización de WhatsApp o el canal no admite el envío, la campaña sale por correo con el sistema de correos de BSC.

Un solo canal por persona y campaña. Requiere autorización de correo.

## Entradas

- [MKT10](MKT10.md) Convivencia, topes y grupo de control
- [OUT03](OUT03.md) Evitar duplicar contacto con correo
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/ChooseChannel.php`
- `plugins/bsc-chat/src/Infrastructure/Notify/CampaignMail.php`
- `plugins/bsc-chat/tests/integration/MKT11.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una persona sin WhatsApp autorizado y con correo autorizado recibe el correo.
- [ ] Sin ninguna autorización no recibe nada y queda el motivo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT11`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
