# POS05 · Unificar estado de entrega visible

P3 · Posventa · ola 14 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de POS05 acredita su alcance original. Para continuar «Unificar estado de entrega visible» revisar [ENV01](ENV01.md) (Preparar despacho y conciliar guía). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos workers crean una solicitud de guía y un aviso. Un evento viejo no cambia entregado a tránsito.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Revisar la contradicción actual de completed entre el progreso de cuenta y los correos. Definir evidencia única para entregado sin romper los pedidos históricos ni la confirmación de pago.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS02](POS02.md) Confirmar recepción y resolver novedades
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `inc/order-status.php`
- `emails/bsc-emails.php`
- `emails/bsc-order-delivered.php`
- `plugins/bsc-chat/tests/integration/POS05.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Pruebas de pedidos físicos enviados, entregados con evidencia, recogidos y talleres. Panel, cuenta y correo coinciden.
- [ ] Sin prueba de entrega nunca enviar el correo de entregado. Mantener revisión para orden cancelada o reclamación abierta.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php POS05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [OPS04](OPS04.md), [POS06](POS06.md).
