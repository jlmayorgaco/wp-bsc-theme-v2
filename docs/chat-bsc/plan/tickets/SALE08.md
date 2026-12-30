# SALE08 · Cierre conversacional con aprobación explícita

P2 · Compra · ola 12 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE08 acredita su alcance original. Para continuar «Cierre conversacional con aprobación explícita» revisar [VENTA01](VENTA01.md) (Confirmación inequívoca ligada a una propuesta). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «¿Sí?», «Dale?», «Sí 👎» y «Sí ❌» piden aclaración, sin aprobación, enlace ni evento de venta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Interpretar propuesta de líneas, confirmar variante, cantidad y oferta antes del checkout. Para piloto asistido ofrecer al equipo el borrador y la selección, sin hacerse pasar por agente. Reusar acciones de cotizar y compartir.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [CAT05](CAT05.md) Venta consultiva y manejo de objeciones
- [CAT06](CAT06.md) Recomendación y combo dentro del presupuesto
- [IA08](IA08.md) Coordinador de turno supervisado
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/ConfirmSelection.php`
- `plugins/bsc-chat/src/Application/Sales/AssistCheckout.php`
- `plugins/bsc-chat/tests/integration/SALE08.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Quiero dos cremas, sin el tónico conserva la selección correcta. Repetir la aceptación no genera nueva orden. En modo supervisado la asesora confirma envío.
- [ ] Un sí descontextualizado, una oferta vencida o un cambio de inventario exigen aclarar. Una petición humana detiene la venta.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE08` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [TAL04](TAL04.md), [OPS04](OPS04.md).
