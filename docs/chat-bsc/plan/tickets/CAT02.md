# CAT02 · Lectura de catálogo y stock dual BSC

P1 · Venta consultiva · ola 3 · revisión estándar · trabajo local

## Resultado y alcance

Adaptar búsqueda por nombre, SKU y variante a los helpers existentes de BSC y WooCommerce. Publicar solo productos visibles y comprables. Respetar origen web, showroom y encargo al cotizar.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [CAT01](CAT01.md) Dinero, variante y oferta comercial
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Store/BscCatalog.php`
- `plugins/bsc-chat/tests/integration/CAT02.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Casos de producto simple, matriz de opciones y misma referencia en dos bodegas. Precio y disponibilidad coinciden con el carrito para la fuente permitida.
- [ ] Sin stock web y con stock físico no prometer despacho. No revelar conteos internos, costo ni productos privados. Consultar no descuenta unidades.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT02` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CAT03](CAT03.md), [SALE01](SALE01.md), [OUT05](OUT05.md), [OUT07](OUT07.md).
