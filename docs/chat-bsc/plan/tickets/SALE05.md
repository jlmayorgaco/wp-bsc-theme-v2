# SALE05 · Confirmación única del pago Wompi

P2 · Compra · ola 11 · revisión especializada · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE05 acredita su alcance original. Para continuar «Confirmación única del pago Wompi» revisar [PAGO01](PAGO01.md) (Conciliar cobros y devoluciones una sola vez). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Aprobado dos veces y pendiente tardío dejan un pedido pagado y una confirmación. La frase «ya pagué» nunca sustituye el evento.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Consumir bsc_wompi_payment_verified. Releer pedido y transacción aprobada, validar pasarela y estado. Una intención por orden verificada. Respetar revisión de stock y notificación de compra existente.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE04](SALE04.md) Vincular checkout y pedido con reservas existentes
- [DB03](DB03.md) Cola duradera y reservas de trabajo
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/OnPaid.php`
- `plugins/bsc-chat/src/Ports/PaidLedger.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php`
- `plugins/bsc-chat/messages/es_CO/paid.md`
- `plugins/bsc-chat/tests/integration/SALE05.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos avisos idénticos resultan en un mensaje y un registro. Con asesora activa queda sugerencia. El despacho es un hito posterior.
- [ ] Captura, texto, redirección, pendiente o aprobación incompatible no acreditan pago. Dos aprobaciones diferentes exigen revisión. No emitir Purchase adicional.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Desbloquea [SALE08](SALE08.md), [OUT03](OUT03.md), [POS01](POS01.md), [TAL02](TAL02.md), [BI04](BI04.md).
