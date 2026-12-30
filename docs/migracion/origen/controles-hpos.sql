-- MySQL con HPOS y modulos BSC del inventario. Ejecutar en una copia autorizada.
-- Solo resultados agregados. Sustituir wp_ si el prefijo es otro.
-- Las diferencias requieren investigar el origen. No corrige ni migra datos.
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

-- 1. Volumen y slugs candidatos a consolidar. Incluir el canonico por separado.
SELECT COUNT(*) AS published_pages,
       COUNT(CASE WHEN p.post_name = 'bubble-points' AND parent.post_name = 'mi-cuenta' THEN 1 END) AS canonical_pages,
       COUNT(CASE WHEN p.post_name REGEXP '^bubble-points-[0-9]+$' AND parent.post_name = 'mi-cuenta' THEN 1 END) AS numbered_pages
FROM wp_posts p LEFT JOIN wp_posts parent ON parent.ID = p.post_parent
WHERE p.post_type = 'page' AND p.post_status = 'publish';

-- 2. Inventario de entidades sin sumar el stock del padre y el de las variantes.
SELECT post_type, post_status, COUNT(*) AS records
FROM wp_posts
WHERE post_type IN ('product','product_variation','shop_coupon','bsc_workshop','home_slide','bsc_routine_bundle')
GROUP BY post_type, post_status ORDER BY post_type, post_status;

-- 3. Importes documentales en precision de origen. NO equivalen a caja cobrada.
SELECT type, status, currency, COUNT(*) AS documents,
       SUM(total_amount) AS raw_total, SUM(tax_amount) AS raw_tax,
       COUNT(CASE WHEN total_amount <> ROUND(total_amount,2) THEN 1 END) AS subcent_values
FROM wp_wc_orders
WHERE type IN ('shop_order','shop_order_refund')
GROUP BY type, status, currency ORDER BY type, status, currency;

-- 4. Integridad de referencias y posibles cobros que investigar.
SELECT 'items_without_document' AS finding, COUNT(*) AS candidates
FROM wp_woocommerce_order_items i LEFT JOIN wp_wc_orders o ON o.id = i.order_id
WHERE o.id IS NULL
UNION ALL
SELECT 'refunds_without_parent', COUNT(*)
FROM wp_wc_orders r LEFT JOIN wp_wc_orders p ON p.id = r.parent_order_id AND p.type = 'shop_order'
WHERE r.type = 'shop_order_refund' AND p.id IS NULL
UNION ALL
SELECT 'showroom_request_reused', COUNT(*) FROM (
    SELECT meta_value FROM wp_wc_orders_meta
    WHERE meta_key = '_bsc_showroom_request_id' AND meta_value <> ''
    GROUP BY meta_value HAVING COUNT(DISTINCT order_id) > 1
) requests
UNION ALL
SELECT 'wompi_transaction_reused', COUNT(*) FROM (
    SELECT transaction_id FROM wp_wc_orders
    WHERE type = 'shop_order' AND payment_method = 'wompi' AND transaction_id <> ''
    GROUP BY transaction_id HAVING COUNT(*) > 1
) attempts;

-- 5. Saldo de puntos frente al libro, incluidos saldos sin movimientos y viceversa.
SELECT COUNT(*) AS accounts_to_review FROM (
    SELECT user_id FROM (
        SELECT user_id, SUM(delta) AS difference, 0 AS saved_rows
        FROM wp_bsc_points_ledger GROUP BY user_id
        UNION ALL
        SELECT user_id, -SUM(CAST(meta_value AS SIGNED)), COUNT(*)
        FROM wp_usermeta WHERE meta_key = 'bsc_bubble_points' GROUP BY user_id
    ) sources
    GROUP BY user_id HAVING SUM(difference) <> 0 OR SUM(saved_rows) > 1
) mismatches;

-- 6. Aforo consumido por estado. Para conciliar por turno fijar el mismo instante al comparar.
SELECT status, COUNT(*) AS records,
       SUM(CASE WHEN slot_key <> '' AND
            (status = 'confirmed' OR (status = 'pending' AND (hold_until = 0 OR hold_until > UNIX_TIMESTAMP())))
            THEN seats ELSE 0 END) AS occupied,
       SUM(CASE WHEN slot_key = '' THEN 1 ELSE 0 END) AS without_slot
FROM wp_bsc_workshop_bookings GROUP BY status ORDER BY status;

-- 7. Enlaces logicos de conversaciones. Separar candidatos de referencias expurgadas a proposito.
SELECT 'messages_without_thread' AS finding, COUNT(*) AS candidates
FROM wp_bsc_chat_messages m LEFT JOIN wp_bsc_chat_threads t ON t.id = m.thread_id
WHERE t.id IS NULL
UNION ALL
SELECT 'links_without_order', COUNT(*)
FROM wp_bsc_chat_orders c LEFT JOIN wp_wc_orders o ON o.id = c.order_id
WHERE c.order_id > 0 AND o.id IS NULL
UNION ALL
SELECT 'cart_lines_without_cart', COUNT(*)
FROM wp_bsc_chat_lines l LEFT JOIN wp_bsc_chat_carts c ON c.id = l.cart_id
WHERE c.id IS NULL;
ROLLBACK;
