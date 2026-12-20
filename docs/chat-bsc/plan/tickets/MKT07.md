# MKT07 · Disparadores por comportamiento

P3 · Seguimiento · ola 14 · revisión especializada · trabajo local · hito H6

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de MKT07 acredita su alcance original. Para continuar «Disparadores por comportamiento» revisar [MKT15](MKT15.md) (Calendario, disparadores y secuencias consentidas). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Primer envío simulado más respuesta cancela el segundo. Reprogramación mantiene un solo trabajo vigente.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Reglas que agendan un contacto por hecho: compró hace N días, preguntó o cotizó y no compró, lleva N días sin comprar, primera compra, puntos por vencer.

«No compró» sale entre 20 y 23 horas después del último mensaje, dentro de la ventana, y solo si el hilo no está con una asesora. Cada disparador se evalúa una vez por hecho.

## Entradas

- [MKT01](MKT01.md) Segmentos y campaña programable
- [OUT04](OUT04.md) Recuperar cotización, carrito o intento fallido
- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [Roadmap](../ROADMAP.md), hito H6.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Outreach/Trigger.php`
- `plugins/bsc-chat/src/Application/Outreach/EvaluateTriggers.php`
- `plugins/bsc-chat/src/Application/Outreach/Triggers/BoughtDaysAgo.php`
- `plugins/bsc-chat/src/Application/Outreach/Triggers/AskedNoPurchase.php`
- `plugins/bsc-chat/src/Application/Outreach/Triggers/Inactive.php`
- `plugins/bsc-chat/src/Application/Outreach/Triggers/PointsExpiring.php`
- `plugins/bsc-chat/src/Application/Outreach/Triggers/FirstPurchase.php`
- `plugins/bsc-chat/tests/integration/MKT07.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una cotización sin compra agenda el mensaje dentro de la ventana y la compra posterior lo cancela.
- [ ] El mismo hecho evaluado dos veces agenda un solo contacto. Un hilo con reclamo no dispara.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php MKT07`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [ADM08](ADM08.md), [MKT08](MKT08.md).
