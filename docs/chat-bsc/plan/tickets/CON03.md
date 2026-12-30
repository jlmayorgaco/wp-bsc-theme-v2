# CON03 · Venta conectada: carrito, aprobación, enlace y pedido

P3 · Integración · ola 16 · revisión especializada · trabajo local · hito H5

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de CON03 acredita su alcance original. Para continuar «Venta conectada: carrito, aprobación, enlace y pedido» revisar [VENTA05](VENTA05.md) (Validar y canjear la bolsa en WooCommerce). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Precio distinto o última unidad vendida obliga a nueva cotización y aprobación. Ningún cambio silencioso.

Hay rutas históricas retiradas o ausentes. No recrearlas. El alcance de edición y las pruebas vigentes están en las fichas anteriores. La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Conectar la venta construida en SALE03, SALE04, SALE07 y SALE08:

- Ruta `routes/sales.php` y fábricas en `Module::resolve()` para `SalesController`, `LinkController` y `WebCartController`; panel de compra de SALE07 montado en la bandeja.
- `ConfirmSelection`/`AssistCheckout` en `ProcessTurn` después de `EscapeHatch`, solo con cotización viva.
- Migración `redeem_session`/`claimed_at`, `RedeemLinks` y la página pública `CartPage`/`RedeemCart`.
- `WooOrders::register()` con `BindOrder` y `recover_stale()` en `periodic()`.
- Requisito: corregir antes el doble descuento de stock del tema (`BSC_Order_Stock` sin manejador de `woocommerce_remove_order_items`), que también afecta sin chat; prueba con un pedido reutilizado.

Prioridad vigente: [ROADMAP §2.1](../ROADMAP.md). Inventario de conexión pendiente en las evidencias de las fichas de entrada.

## Entradas

- [CON02](CON02.md)
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/routes/sales.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `plugins/bsc-chat/src/Application/Sales/RedeemLinks.php`
- `plugins/bsc-chat/migrations/017_redeem.php`
- `plugins/bsc-chat/src/Admin/Assets.php`
- `plugins/bsc-chat/views/inbox.php`
- `includes/class-bsc-order-stock.php`
- `plugins/bsc-chat/src/Infrastructure/Db/RedeemLinks.php`
- `plugins/bsc-chat/src/Storefront/CartRoute.php`
- `plugins/bsc-chat/src/Http/CartPage.php`
- `plugins/bsc-chat/tests/integration/SALE04.php`
- `plugins/bsc-chat/tests/integration/WEB05.php`
- `tests/order-stock-reuse.php`
- `plugins/bsc-chat/tests/integration/CON03.php`
- `tests/e2e/smoke/bsc-chat-con03.spec.js`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] En Local, una clienta del widget pide productos, el asistente cotiza, ella aprueba, la asesora prepara y comparte el enlace, la clienta abre el carrito y llega al checkout con los productos correctos; un pedido reutilizado descuenta stock una sola vez.
- [ ] Con el chat apagado, checkout, pedidos y stock se comportan como hoy (prueba de paridad).
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

Suite del ticket y suite completa, PHPCS, `npm run lint`. Evidencia en `docs/chat-bsc/evidencia/CON03.md`.
