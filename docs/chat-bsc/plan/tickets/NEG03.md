# NEG03 · Autoservicio del pedido

P3 · Posventa · ola 13 · revisión especializada · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG03 acredita su alcance original. Para continuar «Autoservicio del pedido» revisar [VENTA07](VENTA07.md) (Verificar identidad y pedido exacto). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Sesión 7 pide 5678. Nunca responder por 1234 aunque sea la última compra de la misma cuenta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Con identidad verificada: consultar el estado del pedido, pedir cambio de dirección antes del despacho y recibir de nuevo el enlace de pago de un pedido pendiente.

Sin verificación no se muestra nada del pedido. El cambio de dirección queda como solicitud para el equipo.

## Entradas

- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [POS01](POS01.md) Guía y avisos de despacho
- [IA14](IA14.md) Respuesta redactada con herramientas de lectura
- [Roadmap](../ROADMAP.md), hito H5.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Assistant/Tools/OrderTool.php`
- `plugins/bsc-chat/src/Application/Sales/ChangeAddress.php`
- `plugins/bsc-chat/src/Application/Sales/ResendPayLink.php`
- `plugins/bsc-chat/messages/es_CO/order-status.md`
- `plugins/bsc-chat/src/Ports/PaidLedger.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php`
- `inc/payments/wompi-security.php`
- `plugins/bsc-chat/src/Ports/TrackingLedger.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Tracking.php`
- `admin/bsc-orders-page.php`
- `js/bsc-admin-orders.js`
- `plugins/bsc-chat/tests/integration/SALE05.php`
- `plugins/bsc-chat/tests/integration/NEG03.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Una clienta verificada ve el estado de su pedido.
- [ ] Una persona sin verificar recibe el acceso de verificación. Un pedido ya despachado no admite cambio de dirección.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG03`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
