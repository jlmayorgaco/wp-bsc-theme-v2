# MKT10 · Convivencia, topes y grupo de control

P3 · Seguimiento · ola 14 · revisión especializada · trabajo local · hito H6

## Resultado y alcance

Árbitro único antes de cada envío promocional: tope de mensajes por persona, prioridad cuando coinciden campañas, horas de silencio y exclusiones. Grupo de control aleatorio y estable por campaña, y cálculo de resultados.

El tope se aplica entre campañas y automatizaciones. Los mensajes de servicio no cuentan ni se bloquean.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/FrequencyCap.php`
- `plugins/bsc-chat/src/Domain/Outreach/ControlGroup.php`
- `plugins/bsc-chat/src/Application/Outreach/ArbitrateSend.php`
- `plugins/bsc-chat/src/Application/Outreach/CampaignResults.php`
- `plugins/bsc-chat/tests/integration/MKT10.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Con dos campañas el mismo día, la persona recibe solo la de mayor prioridad.
- [ ] Quien cae en el grupo de control no recibe mensaje y sus compras cuentan en la comparación.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT10`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM16](ADM16.md), [ADM17](ADM17.md), [MKT11](MKT11.md), [MKT13](MKT13.md).
