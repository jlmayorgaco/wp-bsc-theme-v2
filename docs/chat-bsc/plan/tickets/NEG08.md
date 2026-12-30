# NEG08 · Cupón de recuperación por regla

P3 · Compra · ola 15 · revisión especializada · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG08 acredita su alcance original. Para continuar «Cupón de recuperación por regla» revisar [SEG01](SEG01.md) (Recuperar compra y recompra sin duplicar). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Compra completada el mismo minuto cancela ambos seguimientos. Recompra parcial actualiza solo su variante.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Regla configurable que agrega un cupón de uso único al segundo mensaje de recuperación de carrito.

Tope de descuento y de presupuesto. Una vez por persona en el periodo configurado. El asistente no negocia.

## Entradas

- [MKT12](MKT12.md) Oferta de campaña
- [OUT04](OUT04.md) Recuperar cotización, carrito o intento fallido
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/RecoveryCouponRule.php`
- `plugins/bsc-chat/src/Application/Outreach/OfferRecoveryCoupon.php`
- `plugins/bsc-chat/tests/integration/NEG08.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Un carrito sin recuperar tras el primer mensaje recibe el cupón en el segundo.
- [ ] Quien ya recibió un cupón en el periodo no recibe otro.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG08`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
