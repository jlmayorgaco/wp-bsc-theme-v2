# Modelo relacional y correspondencia de datos

[Índice](README.md) · [MySQL observado](origen/mysql.md) · [Claves PHP](origen/claves.md) · [SQL de destino](modelo.sql) · [Relaciones del destino](relaciones.md) · [Chat y BI](chat.md)

## Qué existe y qué se propone

El [esquema físico](origen/mysql.md) recoge nombres, tipos, nulabilidad, claves e índices del MySQL **local** mediante [dos consultas de metadatos](origen/estructura.sql). Incluye 121 tablas con prefijo `wp_` y 1.003 columnas. Las opciones y metas son verticales, por lo que el catálogo de columnas solo explica parte de los datos. [Claves](origen/claves.md) aporta referencias estáticas y ejemplos de lectura o escritura. Algunos nombres son prefijos o campos de formularios. Verificar la forma real y frecuencia de los valores en una copia controlada.

El [modelo SQL](modelo.sql) es una especificación lógica ejecutable en SQLite en memoria para revisar las decisiones antes de implementar migraciones. Cubre 76 tablas del núcleo propuesto. Mantendría inicialmente un adaptador independiente para las 56 tablas de conversaciones, seis de BI conversacional y el [almacén comercial](../data-warehouse.md). No sumar las tablas actuales y las propuestas como si pertenecieran a una única instalación. Para producción propongo MySQL con transacciones, compatible con el entorno de origen. Convertir tipos, claves autogeneradas, fechas, decimales, JSON, índices parciales y colaciones en las migraciones del motor elegido. En MySQL la unicidad condicional del pago final puede implementarse con columna generada nullable e índice único.

```mermaid
erDiagram
    USERS ||--o| CUSTOMERS : autentica
    CUSTOMERS ||--o{ ADDRESSES : mantiene
    CUSTOMERS o|--o{ ORDERS : compra
    CUSTOMERS ||--o| WALLETS : posee
    WALLETS ||--o{ POINTS_ENTRIES : contabiliza
    POINTS_ENTRIES ||--o| REDEMPTIONS : financia
    REDEMPTIONS o|--|| COUPONS : genera
    PRODUCTS ||--|{ VARIANTS : ofrece
    VARIANTS ||--o{ STOCK_BALANCES : distribuye
    LOCATIONS ||--o{ STOCK_BALANCES : aloja
    CARTS ||--o{ CART_LINES : contiene
    CARTS ||--o{ QUOTES : cotiza
    CARTS o|--o{ ORDERS : origina
    ORDERS ||--|{ ORDER_LINES : incluye
    ORDERS ||--o{ SHIPMENTS : despacha
    ORDERS ||--o{ PAYMENT_ATTEMPTS : intenta
    PAYMENT_ATTEMPTS o|--o| PAYMENTS : acredita
    ORDERS ||--o{ PAYMENTS : cobra
    ORDERS ||--o{ REFUNDS : devuelve
    ORDERS ||--o{ COUPON_USES : aplica
    VARIANTS o|--o{ ORDER_LINES : referencia
    ORDER_LINES ||--o{ ALLOCATIONS : reserva
    ALLOCATIONS o|--o{ STOCK_MOVEMENTS : explica
    WORKSHOPS ||--o{ WORKSHOP_SLOTS : programa
    WORKSHOP_SLOTS ||--o{ BOOKINGS : admite
    ORDERS o|--o{ BOOKINGS : respalda
```

El diagrama expresa mínimos de negocio para productos publicados y pedidos confirmados. Durante importación pueden existir cabeceras incompletas. El [directorio de relaciones](relaciones.md) enumera cada FK, tabla y modelo propuesto. Las referencias polimórficas, huellas, consentimientos y datos remotos necesitan validación de aplicación.

## Del origen a cada modelo

Los nombres de tabla de esta sección omiten `wp_`. En WordPress predominan relaciones lógicas. Una opción PHP puede contener cientos de filas de negocio. Deserializar solo estructuras de datos esperadas con clases deshabilitadas. Normalizar por lotes conservando la clave de procedencia y el orden anterior. Cuarentena para elementos desconocidos o corruptos.

| Origen y unión | Destino | Transformación y comprobación |
|---|---|---|
| users.ID → usermeta.user_id, capabilities, roles y `bsc_access_control` | users, roles, permissions, user_roles, role_grants | Separar login y comprador. Normalizar email para búsqueda sin fusiones automáticas, preservar fecha, nombre y bajas. Revisar conflictos antes de imponer UNIQUE |
| usermeta billing_*, shipping_*, bsc_birthday, perfil de piel, hábitos y necesidades | customers, addresses | Dirección actual editable. Conservar datos opcionales, finalidad y vigencia. Un pedido invitado puede quedar sin customer_id |
| posts de page, home_slide, attachment y nav_menu_item, post_parent, menu_order, postmeta y menús por términos | pages, redirects, slides, assets, menu_items | Resolver rutas con padres, medios derivados, textos alternativos, _thumbnail_id, _slide_mobile_image_id y CTA. Separar HTML editorial de componentes dinámicos |
| terms.term_id → term_taxonomy.term_id → term_relationships.term_taxonomy_id, object_id y termmeta | terms, product_terms, menu_items | No confundir term_id con term_taxonomy_id. Resolver padre por taxonomía. Migrar product_cat, product_brand, tipo, atributos, visibilidad, portadas, FAQs y SEO |
| posts.product, product_variation y postmeta | products, variants, product_assets | Un producto sin opciones recibe clave base. Priorizar `_bsc_variant_matrix` y su clave persistida, revisar `_bsc_color_variants` y `_bsc_size_variants`. Conservar variation_id como ID legado separado. SKU vacío → NULL, colisiones a revisión |
| _sku, precios normales y de oferta, _BSC_BRAND, _BSC_INGREDIENTS, _bsc_location_code, _bsc_weight_grams, bsc__how_to_use, _bsc_chat_* | variants, products.facts_json, product_terms | Precio decimal exacto, vigencia, ubicación de picking, usos, rutina, advertencias y sustitutos. No mezclar código de estante con sede |
| comments.comment_post_ID y commentmeta | reviews u order_history | Separar opiniones, respuestas y notas de pedido por tipo y referencia HPOS. Excluir spam y contenido no publicado de la vista pública |
| posts.bsc_routine_bundle y _bsc_bundle_* | bundles, bundle_items | Orden de productos, necesidades, tipos de piel, insignia, términos de búsqueda y etiqueta de descuento |
| woocommerce_sessions, woocommerce_shipping_zones, _zone_locations, _zone_methods, reglas y clases fiscales | carts, cart_lines, cart_coupons, shipping_rates, settings | Regenerar sesiones, traducir carritos vivos mediante puente con expiración. Capturar versión de tarifario y configuración fiscal por vigencia |
| posts.shop_coupon y postmeta, usos de órdenes e identificadores de fidelización | coupons, coupon_uses, redemptions | Código normalizado, tipo, importe o porcentaje, acumulación, correo, mínimo/máximo, restricciones, usos, expiración, origen, reserva y reversión |
| wc_orders.id → wc_order_addresses.order_id, wc_order_operational_data.order_id, wc_orders_meta.order_id | orders, order_addresses, order_history | HPOS activo localmente. Tipo shop_order, numeración pública, clave de origen, estado sin prefijo wc-, divisa, fechas GMT y totales. Guardar cédula, barrio y ciudad histórica bajo acceso restringido |
| woocommerce_order_items.order_id → woocommerce_order_itemmeta.order_item_id | order_lines, shipments, coupon_uses | Distinguir line_item, shipping, fee, coupon y tax. Una línea de gasto o descuento no es otra unidad vendida. Copia de SKU, nombre, variante, horario y valores al comprar aunque se retire el producto |
| wc_orders.type=shop_order_refund, parent_order_id, _refunded_item_id | refunds, refund_lines | Normalizar el signo una vez. Conservar fecha, importe parcial, impuestos, moneda, reposición y línea original. Registrar reembolso monetario sin línea cuando proceda |
| transaction_id, payment_method, fechas de pago, _bsc_wompi_approved_id, _approved_cents, _events, _pending_id, _bsc_payment_review_required | payment_attempts, payments, inbox_events, receipts | Conciliar pago aceptado, otros intentos y evidencia. No inferir dinero por un estado manual. Reconstruir solo evidencia disponible, no crear nuevos cargos |
| _bsc_is_showroom_sale, _bsc_showroom_request_id, _origin, _regular_method, _initial_paid, _deposit_amount y _deposit_method por línea, _final_payment | orders, payments, payment_lines, backorders | Conservar canal, actor, fuente de existencias, medio e instante por parte. Separar cobro inicial ordinario y abonos sin sumarlos dos veces. Saldo = total menos cobros aplicados |
| _bsc_tracking_code, _bsc_tracking_link, _bsc_dispatch_notes, _bsc_packed_stock_*, _bsc_chat_delivery_confirmed_at, _bsc_chat_case_open, _bsc_archived_at | shipments, order_lines, orders, order_history | Separar despacho, entrega, retención, caso y archivo. Preservar la fecha de activación del seguimiento y los históricos previos |
| _stock_bodega, _stock_tienda, _bsc_variant_matrix, _bsc_stock_log, wc_reserved_stock y _bsc_stock_* de orden/línea | locations, stock_balances, allocations, stock_movements | Balance de apertura por variante y sede, reservas con ciclo, origen y devoluciones. Reconciliar apartados Woo y BSC sin duplicarlos. No fabricar movimientos históricos si el log está truncado |
| bsc_points_ledger, usermeta.bsc_bubble_points, _bsc_bp_* de pedido y cupón | wallets, points_entries, reward_tiers, redemptions | Ordenar por fecha e ID, validar delta y balance_after. Conservar event_key, deuda, ajuste, vínculo de invitado y canje. Diferencias a conciliación, nunca corregir de manera silenciosa |
| posts.bsc_workshop, _bsc_workshop_settings, _bsc_workshop_slot y bsc_workshop_bookings | workshops, workshop_slots, bookings, workshop_waitlist | Partir turnos por clave estable. Unidades por ticket = 1. slot_key vacío identifica aviso sin turno. Distinguir pendiente indefinido, expirado, confirmado y cancelado. Guardar estados de correo, aforo y order_id |
| bsc_skin_quiz_runs.id → bsc_skin_quiz_events.run_id, bsc_skin_quiz_last_routine, bsc_skin_quiz_progress_snapshots y legado en opciones | quiz_runs, quiz_events, assets, customers | Separar modo, experimento, respuesta, recomendación, coste y error. Evitar duplicar migraciones antiguas. No copiar imágenes o enlaces vencidos. Reemitir permisos cuando aplique |
| options.bsc_contact_messages, bsc_creator_applications, bsc_newsletter_subscribers, bsc_growth_customer_notes | contacts, submissions, subscriptions, crm_notes, consents | Extraer por elemento, procedencia, fecha, estado, notas y plazo. No convertir una postulación en suscripción. En ausencia de evidencia de marketing marcar desconocido |
| options.bsc_abandoned_carts, bsc_customer_followups, _bsc_birthday_*, _bsc_email_*, _bsc_repurchase_*, _bsc_inactivity_* | cart_recoveries, followups, notification_deliveries | Importar fechas, motivo, última compra, beneficios y deduplicación antes de habilitar correo. Las huellas dependientes de salts requieren puente o recalcular con autorización |
| bsc_sale_backups, _bsc_sale_uuid, _bsc_recovery_source | sale_backups, legacy_ids | Copias cifradas versionadas por UUID y huella. Mantener lector compatible, sin publicar claves. Preservar intentos y estados |
| _bsc_ga4_*, _meta_event_id, _bsc_meta_purchase_consent, bsc_ecommerce_metrics | marketing_events, consents, report_snapshots | Importar entregas y retiros para no reenviar compras. Regenerar agregados solo con fuentes suficientes |
| bsc_bi_inputs, bsc_bi_stock, bsc_business_snapshot_v1, bsc_business_restricted_v2 | business_inputs, inventory_snapshots, report_snapshots | Entradas históricas append-only, última revisión por kind/ref/valid_from. Distinguir registro UTC, fecha observada y corte público/restringido con mismo identificador |
| bsc_chat_* y bsc_bi_{episodes,signals,touches,order_credit,movements,ad_day} | Almacenes de conversación y atribución | [Relación de todas las tablas](chat.md). Mantener el esquema encapsulado en una primera fase y mapear referencias a cliente, equipo, producto, variante, pedido y línea |
| actionscheduler_actions, claims, groups, logs y cron de WP | jobs, outbox_events, receipts | Clasificar pendientes, en curso, fallidos y completados por efecto. Traducir intenciones pendientes, no ejecutar callbacks serializados en destino |
| options de negocio, theme_mods, menús, plantilla y configuración de plugins | settings, audit_log, gestor de secretos | Lista permitida por módulo. Separar parámetros de entorno, datos comerciales y secretos. Regenerar transients, sesiones, nonces y cachés |

### Datos técnicos o condicionales

- `wc_*_lookup`, `wc_order_stats` y agregados de categorías, atributos, clientes, ventas, impuestos y cupones son índices de consulta. Rehacerlos desde entidades y contrastarlos. Con HPOS, `shop_order_placehold` no es una venta adicional. Si otra instalación usa pedidos clásicos, extraer con API CRUD Woo y verificar sincronización antes de elegir origen.
- `wc_admin_notes` y acciones, `woocommerce_log`, límites de frecuencia, enlaces WP, revisiones y fuentes internas no entran en el núcleo comercial. Conservar evidencia operativa con acceso restringido si se necesita. Para `wc_webhooks` inventariar consumidores y firmas y cambiar destinatario una sola vez. No importar claves API ni tokens de pago en claro.
- Derechos de descarga, directorios, permisos, logs, métodos guardados, bajas nativas de correo, otras pasarelas, atributos globales y reglas tributarias se revisan antes del corte. Una plantilla o tabla vacía no acredita uso. Si hay derechos o tokens activos, mantener adaptador Woo/proveedor hasta recuperar equivalencia y consentimiento. Traer supresiones vigentes antes de campañas.
- El CMS contiene plantillas y texto fijo en PHP además de páginas. Inventariar enlaces, archivos de uploads, recursos empaquetados, fuentes, videos, imágenes, menús, enlaces de correos antiguos y campos SEO. Ver [Vistas](vistas.md). Las páginas con slug numerado se agrupan por padre y se verifican antes de decidir equivalencias.

## Reglas de conversión y consistencia

1. `legacy_ids(source,kind,old_id)` es la clave única de importación, con revisión y lote. Identificadores compuestos incluyen producto y clave de variante, taller y turno, o matriz de origen e ID estable. No usar una posición mutable como identidad de formulario sin fijar la instantánea. Permitir varias referencias históricas hacia una entidad conciliada y guardar evidencia del motivo.
2. Importar desde cadenas decimales sin pasar por float. 10.000 COP → 1.000.000 centavos. Wompi y Chat ya usan centavos en campos designados. BI y DW requieren revisar la unidad de **cada** métrica. Definir moneda y precisión por origen. Conciliar redondeos por línea y documento con fixtures. Si el pedido contiene más precisión que el destino, preservar el valor fuente y resolver la diferencia explícitamente.
3. Usar UTC para instantes, fecha civil para cumpleaños y vigencias. Conservar zona de la tienda, zona del turno y día comercial. En local `timezone_string` está vacío y el desfase es 0. Marketing usa America/Bogota en reglas concretas. Nunca desplazar otra vez fechas GMT, Unix o fechas sin hora.
4. Stock propuesto = físico menos reservado. Si el origen ya descontó una reserva activa, físico inicial = disponible observado + reserva viva descontada. Ejemplo con 7 disponibles y 3 apartadas → 10 físicas, 3 reservadas. Al pagar quedan 7 físicas y 0 reservadas. Al vencer antes del pago quedan 10 y 0. Solo sumar reservas cuya deducción esté demostrada. Las ventas ya pagadas no se reservan otra vez.
5. Los contratos JSON extensibles son versionados. `facts_json` conserva uso, piel y avisos. `rules_json` recoge elegibilidad o composición. `snapshot_json` conserva identificadores y desglose inmutable. `*_cipher` o referencias privadas aíslan PII. No guardar archivos, secretos o credenciales en JSON de auditoría o eventos.
6. En aplicación comprobar que línea, abono, pago y devolución pertenecen al mismo pedido, que la moneda coincide, que una variante pertenece al producto, que un turno pertenece al taller y que no existen ciclos en categorías. El DDL por sí solo no demuestra esas reglas. Reconciliar `total = subtotal antes de descuentos − descuentos + impuestos + envío neto + cargos netos` según convención de importación. Evitar volver a sumar impuestos incluidos. Comparar cobros y devoluciones por separado.
7. Conservar históricas las instantáneas del pedido y las entradas financieras. La supresión usa seudonimización, eliminación de adjuntos y política de retención por finalidad. No propagar borrado en cascada a caja, inventario ni contabilidad.
