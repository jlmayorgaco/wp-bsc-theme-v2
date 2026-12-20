# WEB04 · Fuera de horario y continuidad a WhatsApp

P1 · Canales · ola 8 · revisión estándar · trabajo local · hito H2

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de WEB04 acredita su alcance original. Para continuar «Fuera de horario y continuidad a WhatsApp» revisar [CAN04](CAN04.md) (Continuidad Web a WhatsApp con verificación). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** En móvil transferir conserva productos y asunto, sin notas, dirección o token de pago en enlace.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Fuera del horario de atención el widget lo dice, permite dejar el contacto con autorización o seguir por WhatsApp con un enlace que conserva la referencia del hilo.

El contacto se guarda cifrado y con finalidad de servicio. No abre permiso de marketing.

## Entradas

- [WEB02](WEB02.md) Widget de chat en la tienda
- [OUT01](OUT01.md) Permisos, retiro y supresión por finalidad
- [Roadmap](../ROADMAP.md), hito H2. [Panel de Chat BSC](../PANEL.md) y [contrato visual](../INTERFAZ.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Web/LeaveContact.php`
- `plugins/bsc-chat/src/Application/Web/ContinueOnWhatsApp.php`
- `plugins/bsc-chat/messages/es_CO/web-offline.md`
- `plugins/bsc-chat/src/Application/Assistant/ColombianHolidays.php`
- `plugins/bsc-chat/src/Application/Assistant/EscapeHatch.php`
- `plugins/bsc-chat/tests/integration/WEB04.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Dejar un contacto fuera de horario crea una espera con motivo y la asesora la ve al abrir la bandeja.
- [ ] Sin autorización marcada no se guarda el contacto. El enlace a WhatsApp no contiene datos personales.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php WEB04`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CX04](CX04.md).
