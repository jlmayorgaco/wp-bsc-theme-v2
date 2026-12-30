# Salud de la tienda (OPS-01)

Panel en **BSC → Salud de la tienda** (solo administradores) y aviso en las pantallas de BSC Admin y en el escritorio de WordPress. No envía correos ni mensajes.

## Qué revisa
Se recalcula con WP-Cron cada 15 minutos y a demanda con «Recalcular ahora».

| Alerta | Se enciende cuando |
| --- | --- |
| Pagos Wompi sin pedido pagado | Hay un id aprobado por Wompi en un pedido pendiente, fallido, cancelado o en espera (crítica). También: conciliación en revisión, cobro PENDING sin resolver tras agotar los reintentos y reintentos de conciliación fallidos. Reutiliza `inc/payments/wompi-recovery.php` y `wompi-security.php` (#106/#88). |
| Pedidos detenidos | Pendientes de pago o en espera más allá del plazo. |
| Inventario | Stock negativo en la matriz de opciones o en WooCommerce; la suma de opciones no coincide con el stock del producto; disponibilidad que contradice el stock. |
| Tareas programadas | Eventos de WP-Cron con más de 15 min de retraso, acciones pendientes vencidas y acciones fallidas de Action Scheduler. |
| Guía de envío incierta | Guía creada sin movimiento tras el plazo, o caso de novedad con plazo vencido (`inc/shipment-tracking.php`). |
| Errores de checkout | Conteo agregado por hora de validaciones con error y pedidos fallidos recientes. No guarda textos ni datos de clientes. |

## Umbrales
Se editan en `inc/ops/store-health-config.php`. Se pueden sobrescribir desde código con el filtro `bsc_store_health_config`.

## Notificación futura
La acción `bsc_store_health_new_alerts( $nuevas, $estado )` se dispara una vez cuando una alerta se enciende. Hoy nadie la escucha.

## Interruptores
- Por alerta y para todo el módulo: panel, sección «Interruptores de estas alertas» (opciones `bsc_ops_check_{id}_enabled`).
- Módulos que ya se apagan por opción (se listan en el panel): `bsc_abandoned_cart_enabled`, `bsc_merchant_feed_enabled`, `bsc_meta_catalog_enabled`, `bsc_reviews_enabled`, `bsc_skin_guide_enabled`, `bsc_repurchase_simulation_enabled`, `bsc_measurement_gap_enabled`.
- `bsc_wompi_merchant_cache_enabled` (1 por defecto): caché de monedas de Wompi en el checkout.
- Wompi es la única pasarela: se pausa desde WooCommerce → Pagos.

## Checkout sin esperar a proveedores
La pasarela de Wompi consultaba `GET /v1/merchants/{llave}` en cada carga del checkout. Ahora se atiende desde un caché de 12 h, o con COP si no hay caché, y la lectura real corre en segundo plano (`inc/payments/wompi-merchant-cache.php`). `tests/checkout-render-no-external-http.php` comprueba que el render no hace ninguna llamada HTTP.

## Pruebas
```
BSC_LOCAL_INTEGRATION=1 php tests/store-health-integration.php
BSC_LOCAL_INTEGRATION=1 php tests/checkout-render-no-external-http.php
```
Crean y borran sus propios pedidos y productos, y restauran las opciones que tocan.
