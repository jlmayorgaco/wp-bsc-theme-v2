# MKT02 · Recompra por duración del producto

P3 · Seguimiento · ola 14 · revisión estándar · trabajo local · hito H6

## Resultado y alcance

El recordatorio de recompra sale según la duración estimada de cada producto y la cantidad comprada, con el carrito armado.

Un producto sin duración no genera recordatorio. Se cancela si ya recompró.

## Entradas

- [OUT07](OUT07.md) Recompra parcial y reactivación
- [ADM04](ADM04.md) Ficha de producto para el bot
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/ReplenishmentClock.php`
- `plugins/bsc-chat/messages/es_CO/replenish.md`
- `tools/build-bsc-chat-copy.cjs`
- `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`
- `plugins/bsc-chat/generated/copy.php`
- `plugins/bsc-chat/tests/integration/MKT02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un producto de 60 días comprado hoy agenda el recordatorio unos días antes de terminar.
- [ ] Comprar dos unidades duplica el plazo. Una recompra anticipada cancela el aviso.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT02`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
