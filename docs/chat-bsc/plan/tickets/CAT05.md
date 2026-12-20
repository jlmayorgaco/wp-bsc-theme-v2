# CAT05 · Venta consultiva y manejo de objeciones

P1 · Venta consultiva · ola 5 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CAT05 acredita su alcance original. Para continuar «Venta consultiva y manejo de objeciones» revisar [VENTA04](VENTA04.md) (Recomendar dentro del presupuesto). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Con «menos de $50.000» y opciones 48.000, 50.000 y 62.000 solo mostrar 48.000. «Hasta» admite el límite.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Aplicar VENTAS.md. Una pregunta cuando falta el motivo. Comparar cantidad por peso con dos tamaños disponibles de igual fórmula. Distinguir rechazo, pausa y decisión de compra.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [CAT03](CAT03.md) Precio, disponibilidad y aclaración
- [IA02](IA02.md) Reglas locales de seguridad e intención
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/Advise.php`
- `plugins/bsc-chat/src/Domain/Sales/SizeOptions.php`
- `plugins/bsc-chat/messages/es_CO/price-concern.md`
- `plugins/bsc-chat/messages/es_CO/compare-sizes.md`
- `plugins/bsc-chat/messages/es_CO/lower-spend.md`
- `plugins/bsc-chat/messages/es_CO/pause.md`
- `plugins/bsc-chat/messages/es_CO/decline-offer.md`
- `plugins/bsc-chat/messages/es_CO/explore.md`
- `plugins/bsc-chat/messages/es_CO/buy.md`
- `plugins/bsc-chat/tests/unit/CAT05.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] 50 ml por 42.000 y 125 ml por 69.900 dan distintas recomendaciones para desembolso y valor por ml. Si ya decidió pasar al paso de compra.
- [ ] Tope inferior a ambas, variantes distintas, falta de volumen y stock cambiado impiden comparación falsa. No insistir tras negativa.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT05` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [OPS03](OPS03.md), [IA11](IA11.md), [SALE08](SALE08.md).
