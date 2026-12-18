# CAT01 · Dinero, variante y oferta comercial

P1 · Venta consultiva · ola 2 · revisión estándar · trabajo local

## Resultado y alcance

Usar enteros en unidad menor, COP y cantidades positivas con límites explícitos. Distinguir ID padre, variante, tamaño, fuente de stock y disponibilidad. Cotización inmutable con versión.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [F02](F02.md) Banco de pruebas aislado y reloj controlable
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Sales/Money.php`
- `plugins/bsc-chat/src/Domain/Sales/ProductOffer.php`
- `plugins/bsc-chat/src/Domain/Sales/CartLine.php`
- `plugins/bsc-chat/src/Domain/Sales/Cart.php`
- `plugins/bsc-chat/src/Ports/Catalog.php`
- `plugins/bsc-chat/tests/unit/CAT01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] 69.900 pesos se representan como 6990000 centavos. Dos líneas de variantes distintas no se fusionan. Prueba de valor cero autorizado.
- [ ] Rechazar suma de monedas, cantidad negativa, exceso y uso de ID padre si exige variante. Flete pendiente nunca se imprime como gratis.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CAT02](CAT02.md), [TAL01](TAL01.md).
