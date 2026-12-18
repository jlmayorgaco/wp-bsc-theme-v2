# CAT06 · Recomendación y combo dentro del presupuesto

P1 · Venta consultiva · ola 5 · revisión estándar · trabajo local

## Resultado y alcance

Obtener candidatos autorizados desde catálogo y Growth. Una recomendación principal y alternativa motivada. Excluir lo que ya tiene. Limitar el modelo a proponer IDs del conjunto y líneas sin precios.

Usar ofertas públicas actualizadas. Las promociones, precios y disponibilidad vienen de la tienda. El modelo no decide importes ni interpreta condiciones médicas.

## Entradas

- [CAT03](CAT03.md) Precio, disponibilidad y aclaración
- [IA03](IA03.md) Minimización del contexto y salida protegida
- [VENTAS](../../VENTAS.md), conversación, comparación y objeciones. [Acciones PHP](../../CAPAS.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Actions/RecommendProducts.php`
- `plugins/bsc-chat/src/Application/Actions/BuildBundle.php`
- `plugins/bsc-chat/src/Infrastructure/Store/GrowthBundles.php`
- `plugins/bsc-chat/prompts/recommend.md`
- `plugins/bsc-chat/prompts/extract-cart.md`
- `plugins/bsc-chat/tests/unit/CAT06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Caso de dos cremas y protector ya comprado. Mostrar complemento opcional y subtotal dentro del límite. Solo con aceptación se prepara carrito.
- [ ] Rechazar ID ajeno, diagnóstico, promesa de resultado, producto agotado y combo que supera presupuesto. Mantener una alternativa sencilla si hay datos suficientes.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php CAT06` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [CRM01](CRM01.md), [OPS03](OPS03.md), [IA11](IA11.md), [SALE08](SALE08.md).
