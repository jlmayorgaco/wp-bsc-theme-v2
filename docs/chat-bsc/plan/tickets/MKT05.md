# MKT05 · Aviso a quien preguntó por un producto

P3 · Seguimiento · ola 14 · revisión estándar · trabajo local · hito H6

## Resultado y alcance

Registrar con autorización el interés por un producto que no hay o que aún no llega, y avisar cuando esté disponible.

Un aviso por persona y producto. Caduca a los días configurados.

## Entradas

- [OUT05](OUT05.md) Aviso de reposición por variante
- [MKT01](MKT01.md) Segmentos y campaña programable
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/InterestList.php`
- `plugins/bsc-chat/src/Application/Outreach/NotifyInterested.php`
- `plugins/bsc-chat/tests/integration/MKT05.php`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/messages/es_CO/interest-available.md`
- `plugins/bsc-chat/messages/es_CO/sequence-second.md`
- `plugins/bsc-chat/messages/es_CO/campaign-mail.md`
- `plugins/bsc-chat/messages/es_CO/recovery-coupon.md`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Al publicarse el producto, quienes lo pidieron reciben un aviso.
- [ ] Sin autorización no se registra el interés.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT05`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
