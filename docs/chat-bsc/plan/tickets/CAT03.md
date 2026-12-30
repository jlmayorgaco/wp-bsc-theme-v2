# CAT03 · Precio, disponibilidad y aclaración

P1 · Venta consultiva · ola 4 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CAT03 acredita su alcance original. Para continuar «Precio, disponibilidad y aclaración» revisar [VENTA03](VENTA03.md) (Cotizar varias líneas, variantes y cantidades). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «Un protector solar suave y dos espumas calmantes» da dos líneas, tres unidades y suma exacta o pide la variante que falta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Consultar una vez por turno y compartir la oferta. Responder primero precio si se solicita. Si hay varias coincidencias, preguntar solo por la presentación faltante. Agotado ofrece alternativas verificables.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [IA06](IA06.md) Mensajes aprobados y límites de tema
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Actions/CheckStock.php`
- `plugins/bsc-chat/src/Application/Actions/GetPrice.php`
- `plugins/bsc-chat/messages/es_CO/available.md`
- `plugins/bsc-chat/messages/es_CO/sold-out.md`
- `plugins/bsc-chat/messages/es_CO/clarify.md`
- `plugins/bsc-chat/tests/unit/CAT03.php`
- `plugins/bsc-chat/src/Infrastructure/Store/BscCatalog.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Precio de una espuma exacta, dos tamaños, nombre ambiguo y variante agotada producen textos distintos con importe del catálogo.
- [ ] Solo precio no genera interrogatorio. Referencia desconocida pide aclaración o ayuda. Una descripción con instrucciones maliciosas nunca se interpreta.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT03` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CAT05](CAT05.md), [CAT06](CAT06.md).
