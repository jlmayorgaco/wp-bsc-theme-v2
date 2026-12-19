# MKT12 · Oferta de campaña

P3 · Compra · ola 14 · revisión especializada · trabajo local · hito H6

## Resultado y alcance

Adjuntar a una campaña un cupón de uso único por persona, un regalo, puntos dobles o envío gratis, con vigencia y tope de presupuesto.

Los cupones se crean con WooCommerce y son los únicos descuentos válidos. Al agotar el presupuesto no se emiten más.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/Offer.php`
- `plugins/bsc-chat/src/Application/Outreach/IssueOffer.php`
- `plugins/bsc-chat/src/Infrastructure/Store/CouponIssuer.php`
- `plugins/bsc-chat/tests/integration/MKT12.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Cada persona recibe un código distinto que funciona una vez en el checkout.
- [ ] Usar el código dos veces o después de la vigencia se rechaza. Con el presupuesto agotado la campaña se pausa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT12`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM16](ADM16.md), [NEG08](NEG08.md).
