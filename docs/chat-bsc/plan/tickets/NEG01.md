# NEG01 · Sustituto para producto agotado

P1 · Venta consultiva · ola 8 · revisión estándar · trabajo local · hito H3

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de NEG01 acredita su alcance original. Para continuar «Sustituto para producto agotado» revisar [VENTA03](VENTA03.md) (Cotizar varias líneas, variantes y cantidades). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** «Un protector solar suave y dos espumas calmantes» da dos líneas, tres unidades y suma exacta o pide la variante que falta.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Cuando un producto está agotado, ofrecer el sustituto definido en su ficha antes del aviso de reposición.

Solo sustitutos definidos por BSC, publicados y con stock.

## Entradas

- [CAT03](CAT03.md) Precio, disponibilidad y aclaración
- [ADM04](ADM04.md) Ficha de producto para el bot
- [Roadmap](../ROADMAP.md), hito H3.
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Actions/SuggestSubstitute.php`
- `plugins/bsc-chat/messages/es_CO/substitute.md`
- `plugins/bsc-chat/messages/es_CO/substitute-restock.md`
- `plugins/bsc-chat/tests/unit/NEG01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Integración

Los textos nuevos son fuentes Markdown. El coordinador regenera `generated/copy.php` al integrar.

## Criterios de aceptación

- [ ] Un producto agotado con sustituto disponible lo ofrece con su precio.
- [ ] Sin sustituto disponible se ofrece el aviso de reposición.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php NEG01`. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios.
