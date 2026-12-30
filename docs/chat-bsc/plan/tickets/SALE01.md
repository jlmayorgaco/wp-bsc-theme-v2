# SALE01 · Carrito asociado y consultas de venta

P2 · Compra · ola 5 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de SALE01 acredita su alcance original. Para continuar «Carrito asociado y consultas de venta» revisar [SEC01](SEC01.md) (Autorizar la bolsa en cada lectura y escritura), [VENTA05](VENTA05.md) (Validar y canjear la bolsa en WooCommerce). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Solo lectura y un identificador ajeno dan denegación sin líneas, importe ni diferencia de existencia.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Consultar productos, carrito y órdenes visibles. Reemplazar líneas por versión y PVP actual con detalle de diferencias. Guardar cotización sin reservar inventario. Cancelar invalida enlaces y trabajos.

Evitar duplicar reservas, órdenes, cobros o avisos. Las consultas no alteran inventario. Probar reintento de la misma acción y conflicto con una versión diferente.

## Entradas

- [CAT02](CAT02.md) Lectura de catálogo y stock dual BSC
- [DB04](DB04.md) Historial y cambios incrementales
- [HTTP01](HTTP01.md) Frontera REST segura y repetición de comandos
- [ARQUITECTURA](../../ARQUITECTURA.md), §7, identidad, checkout y cobro. [Contrato de ventas](../../API.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Contrato asignado

- `GET /products` · `Sales_search` · `sell` · — · 200 ProductPage · `Sales/SalesQueries::products`
- `GET /threads/{thread_id}/cart` · `Sales_quote` · `sell` · — · 200 Cart · `Sales/SalesQueries::cart`
- `PUT /threads/{thread_id}/cart` · `Sales_replace` · `sell` · CartInput · 200 Cart · `Sales/QuoteCart::handle`
- `POST /threads/{thread_id}/cart/cancel` · `Sales_cancel` · `sell` · LinkInput · 200 Cart · `Sales/CancelCart::handle`
- `GET /threads/{thread_id}/orders` · `Sales_orders` · `orders` · — · 200 OrderSummaryPage · `Sales/SalesQueries::orders`

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/QuoteCart.php`
- `plugins/bsc-chat/src/Application/Sales/CancelCart.php`
- `plugins/bsc-chat/src/Application/Sales/SalesQueries.php`
- `plugins/bsc-chat/src/Infrastructure/Db/CartStore.php`
- `plugins/bsc-chat/src/Ports/CartStore.php`
- `plugins/bsc-chat/src/Http/SalesController.php`
- `plugins/bsc-chat/messages/es_CO/quote.md`
- `plugins/bsc-chat/tests/integration/SALE01.php`
- `plugins/bsc-chat/src/Domain/Sales/Cart.php`
- `plugins/bsc-chat/src/Http/Errors.php`
- `plugins/bsc-chat/tests/unit/CAT01.php`
- `plugins/bsc-chat/tests/integration/HTTP01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Dos productos con variante y cantidades muestran subtotal y envío pendiente. La edición invalida versión anterior. Un pedido solo aparece para personal autorizado.
- [ ] Petición repetida no suma líneas. Conflicto 409 no pisa otro carrito. Una opción agotada o variación ajena falla con motivo.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php SALE01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [SALE06](SALE06.md), [SALE02](SALE02.md).
