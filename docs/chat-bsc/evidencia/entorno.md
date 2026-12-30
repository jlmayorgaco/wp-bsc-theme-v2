# F07 · Inventario local de BSC

Revisión del 18 de diciembre de 2026 sobre `MVP2`, base `f50d2459d4b0f8217242790f31ebd1ce3a331677`. Se contrastaron el contenido de Git y el árbol local. Los datos de ejecución proceden de Local y de una consulta de metadatos en una transacción de solo lectura con reversión. El inventario corresponde al sitio local y debe repetirse antes de desplegar.

## Dependencias y consecuencias

| Dependencia | Evidencia local | Decisión de implementación |
|---|---|---|
| PHP | Local usa 8.2.27. Consolas de prueba 8.2.27 y 8.2.29. El tema requiere 8.2 en `style.css`. | Mantener la sintaxis compatible con 8.2. |
| WordPress y tema | 7.1.2 en `wp-includes/version.php`. La opción `stylesheet` selecciona `wp-bsc-theme-v2`, versión 2.1.3 en `style.css`. | Registrar el módulo desde el tema una vez por petición. |
| WooCommerce y Wompi | `active_plugins` incluye Woo y Wompi. `woocommerce_version` vale 11.1.2. La opción de moneda indica COP. | Verificar el modo de Wompi en pruebas de pago. Separar el importe de Woo del entero en centavos que requiere el contrato. |
| MySQL y HPOS | MySQL 8.0.35. `woocommerce_custom_orders_table_enabled=yes`. Tablas de pedidos y direcciones InnoDB. No se confirmó sincronización con entradas. | Leer y modificar pedidos mediante el CRUD de WooCommerce. |
| Datos del chat | En el esquema local no hay tablas con los prefijos del sitio seguidos de `bsc_chat_` o `bsc_bi_`. | DB01 debe validar creación, índices y reanudación en una base desechable. |
| Action Scheduler | Woo incluye 4.0.0. Hay cuatro tablas InnoDB, tareas completadas el día de la inspección, 15 pendientes y 70 fallidas históricas en la muestra inicial. | Revisar las causas y la cadencia antes de habilitar envíos. Las cifras son de todo el sitio y preceden al módulo. No se forzó ningún trabajo. |
| Roles | `administrator` y `shop_manager` poseen `manage_woocommerce`. Los roles locales `bsc_operator` y `bsc_employee` carecen de ella. | F04 debe validar permisos por persona y equipo. Revisar `includes/class-bsc-roles.php::create` y `includes/class-bsc-permissions.php`. |
| Horario | `timezone_string` vacío y `gmt_offset=0`. La configuración local equivale a UTC. | Persistir en UTC. Usar explícitamente `America/Bogota` para días comerciales, cumpleaños y horarios de contacto. F02 prueba el cambio de día. |

## Ruta de compra

El contenido de la página de pago incluye el bloque de checkout de Woo y carece del shortcode clásico. Su slug es `checkout` y no tiene plantilla asignada en `_wp_page_template`. La jerarquía de `wp-includes/template.php::get_page_template` busca `page-checkout.php` antes de `page.php`.

En el tema, `page-checkout.php` llama a `BSC_Checkout_View_Router::render`. Para una compra normal, `checkout-view-main.php` crea `BSC_Checkout_Main_View`. Su implementación en `components/checkout/class-bsc-checkout-main-view.php` contiene el formulario clásico y dispara `woocommerce_checkout_order_review`. También existen filtros clásicos en `inc/woocommerce.php` y una sobrescritura en `woocommerce/checkout/form-checkout.php`.

La respuesta local de `/checkout/` con el carrito vacío fue HTTP 200 y mostró el estado vacío. Falta observar una compra con productos en un entorno de pruebas. Antes de integrar ventas hay que verificar la plantilla efectiva, el cálculo del envío, los campos obligatorios y si interviene la Store API. El bloque guardado por sí solo no identifica la ruta de pago activa.

## Carga y empaquetado

- `functions.php` incluye `plugins/*/index.php` tanto en Git como en la copia local. El módulo arranca apagado y su registro debe ser idempotente.
- `tools/bundle-theme.js` incluye plugins y excluye pruebas, archivos Markdown y SQL. Antes del despliegue comprobar que los prompts se compilen a un recurso permitido y que las migraciones sean ejecutables desde PHP. Verificar el ZIP de distribución en el ticket de empaquetado.
- `inc/payments/wompi-recovery.php` comprueba la disponibilidad de `as_schedule_single_action`. El archivo local `inc/analytics/ga4-delivery.php` también usa esa API. La presencia de una llamada no acredita que los trabajos se procesen a tiempo.

## Alcance de la revisión

`git show` y `git diff` permitieron identificar diferencias del tema. El árbol local añade referencias a `inc/analytics/orders.php` y `inc/analytics/ga4-delivery.php` desde `functions.php`, una inclusión de `product/description.php` en `inc/woocommerce.php` y el uso de `bsc_free_shipping_copy` en la vista de checkout. El demo `plugins/bsc-chat-demo` es independiente. Estos cambios estaban fuera de la base examinada y se conservaron.

La inspección de metadatos excluyó conversaciones, clientes, pedidos y credenciales. Las comprobaciones HTTP fueron anónimas y locales. No se modificaron ajustes de Local o WordPress ni se lanzaron migraciones o pagos. La evidencia es documental y se puede retirar por separado.
