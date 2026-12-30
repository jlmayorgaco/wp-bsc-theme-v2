# NEG02 · Completar rutina y umbral de envío gratis

P2 · Venta consultiva · ola 11 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG02 acredita su alcance original. Para continuar «Completar rutina y umbral de envío gratis» revisar [VENTA04](VENTA04.md) (Recomendar dentro del presupuesto). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Con «menos de $50.000» y opciones 48.000, 50.000 y 62.000 solo mostrar 48.000. «Hasta» admite el límite.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Con un carrito en curso, sugerir el paso de rutina que falta y avisar cuánto falta para el envío gratis.

Una sugerencia por carrito. Se respeta un «no, gracias». El umbral sale de las reglas de envío del servidor.

## Entradas

- [CAT06](CAT06.md) Recomendación y combo dentro del presupuesto
- [SALE01](SALE01.md) Carrito asociado y consultas de venta
- [IA17](IA17.md) Asesoría de rutina guiada
- [Roadmap](../ROADMAP.md), hito H3.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/CompleteRoutine.php`
- `plugins/bsc-chat/src/Application/Sales/FreeShippingGap.php`
- `plugins/bsc-chat/messages/es_CO/free-shipping-gap.md`
- `plugins/bsc-chat/messages/es_CO/complete-routine.md`
- `plugins/bsc-chat/tests/integration/NEG02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un carrito sin protector sugiere uno dentro del presupuesto.
- [ ] Tras rechazar la sugerencia no se repite en ese carrito.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG02`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
