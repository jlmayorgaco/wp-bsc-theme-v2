# Acciones WordPress

[Índice](../README.md) · [Generador](../inventario.php)

wp_ajax usa /wp-admin/admin-ajax.php y admin_post usa /wp-admin/admin-post.php. El nombre se pasa en action. La columna de acceso refleja la inscripción del hook, antes de nonce, sesión, permisos y controles por objeto. [Equivalencias propuestas](../api.md).

Los campos son lecturas directas reconocidas en el callback, no su esquema completo. * indica el conjunto o una clave dinámica, — remite a validación indirecta o sin campos detectados. Revisar helpers, nonces y cabeceras en el código.

| Transporte | Acción | Registro | Callback | Campos detectados | Fuente |
|---|---|---|---|---|---|
| admin_post | bsc_bp_inline_adjust | sesión | anónima | POST user_id, amount, op, note · REQUEST _wpnonce | [plugins/bubble-points/admin/admin-actions.php](../../../plugins/bubble-points/admin/admin-actions.php) |
| admin_post | bsc_bp_manual_adjust | sesión | bsc_bp_handle_manual_adjust | POST user_id, _bsc_bp_nonce, amount, op, note, request_id, adjust_source | [plugins/bubble-points/admin/admin-handlers.php](../../../plugins/bubble-points/admin/admin-handlers.php) |
| admin_post | bsc_business_finance | sesión | bsc_business_finance_action | POST kind, op, preview, snapshot, scenario, lines, invoice, ref, date, fields · FILES data | [plugins/bsc-business/finance-admin.php](../../../plugins/bsc-business/finance-admin.php) |
| admin_post | bsc_business_movements | sesión | bsc_business_download_movements | POST from, to | [plugins/bsc-business/admin.php](../../../plugins/bsc-business/admin.php) |
| admin_post | bsc_business_report | sesión | bsc_business_download | POST format | [plugins/bsc-business/admin.php](../../../plugins/bsc-business/admin.php) |
| admin_post | bsc_chat_demo | sesión | post | — | [plugins/bsc-chat-demo/admin.php](../../../plugins/bsc-chat-demo/admin.php) |
| admin_post | bsc_chat_migrate | sesión | handle_migrate | — | [plugins/bsc-chat/src/Admin/InstallCommand.php](../../../plugins/bsc-chat/src/Admin/InstallCommand.php) |
| admin_post | bsc_chat_release_shipping | sesión | handle | POST order_id, _wpnonce | [plugins/bsc-chat/src/Infrastructure/Store/ShippingRelease.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ShippingRelease.php) |
| admin_post | bsc_order_labels_pdf | sesión | bsc_handle_order_labels_pdf_request | POST order_ids, width_mm, height_mm | [admin/class-bsc-order-labels.php](../../../admin/class-bsc-order-labels.php) |
| admin_post | bsc_preview_email | sesión | bsc_render_email_preview_page | GET template, _wpnonce | [emails/bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| admin_post | bsc_showroom_final_payment | sesión | bsc_handle_showroom_final_payment | POST order_id, payment_comment, shipment_confirmed, balance, payment_method | [admin/bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| admin_post | bsc_theme_importer_download_categories | sesión | bsc_theme_importer_handle_download_categories | POST bsc_theme_importer_download_categories_nonce | [plugins/bsc-importer/admin/importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| admin_post | bsc_workshop_booking | sesión | bsc_workshops_admin_booking | POST workshop, booking, change | [plugins/talleres/admin.php](../../../plugins/talleres/admin.php) |
| admin_post | bsc_workshop_register | sesión, invitado | bsc_workshops_submit | POST workshop, slot, name, email, seats, _bsc_workshop_nonce, website, consent | [plugins/talleres/index.php](../../../plugins/talleres/index.php) |
| admin_post | bsc_workshop_save | sesión | bsc_workshops_admin_save | POST workshop, title, description, venue, price, visibility, image, slots, revision | [plugins/talleres/admin.php](../../../plugins/talleres/admin.php) |
| admin_post | bsc_workshop_save_gallery | sesión | bsc_workshops_admin_save_gallery | POST video_ids, video_titles, workshop | [plugins/talleres/admin.php](../../../plugins/talleres/admin.php) |
| admin_post | bsc_workshop_save_hero | sesión | bsc_workshops_admin_save_hero | POST hero_image, workshop | [plugins/talleres/admin.php](../../../plugins/talleres/admin.php) |
| wp_ajax | apply_coupon | sesión, invitado | bsc_apply_coupon | — | [inc/ajax/coupons-actions.php](../../../inc/ajax/coupons-actions.php) |
| wp_ajax | bsc_add_to_cart | sesión, invitado | bsc_ajax_add_to_cart_handler | POST product_id, quantity, * | [inc/ajax/cart-actions.php](../../../inc/ajax/cart-actions.php) |
| wp_ajax | bsc_adjust_stock | sesión | bsc_ajax_adjust_stock | POST product_id, type, delta, reason | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_apply_product_discount | sesión | bsc_ajax_apply_product_discount | POST product_ids, discount_percent | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_capture_abandoned_cart | sesión, invitado | bsc_abandoned_cart_capture | POST email, name, phone | [inc/abandoned-cart.php](../../../inc/abandoned-cart.php) |
| wp_ajax | bsc_contact_form_submit | sesión, invitado | bsc_contact_form_submit | POST bsc_name, bsc_email, bsc_message | [inc/ajax/contact-actions.php](../../../inc/ajax/contact-actions.php) |
| wp_ajax | bsc_creator_apply | sesión, invitado | bsc_creator_apply | POST nombre, email, instagram, tiktok, mensaje | [inc/ajax/creator-actions.php](../../../inc/ajax/creator-actions.php) |
| wp_ajax | bsc_filter_products | sesión, invitado | bsc_filter_products | GET * | [plugins/bsc-catalog/classes/class-bsc-catalog-ajax-controller.php](../../../plugins/bsc-catalog/classes/class-bsc-catalog-ajax-controller.php) |
| wp_ajax | bsc_ga4_revoke_order_consent | sesión, invitado | bsc_ga4_revoke_order_consent | — | [inc/analytics/ga4-delivery.php](../../../inc/analytics/ga4-delivery.php) |
| wp_ajax | bsc_get_cart_quantities | sesión, invitado | bsc_get_cart_quantities | — | [inc/ajax/cart-actions.php](../../../inc/ajax/cart-actions.php) |
| wp_ajax | bsc_get_product_variant_matrix | sesión | bsc_ajax_get_product_variant_matrix | GET product_id | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_get_review_summary | sesión, invitado | bsc_get_review_summary | — | [inc/ajax/review-summary-actions.php](../../../inc/ajax/review-summary-actions.php) |
| wp_ajax | bsc_get_stock_log | sesión | bsc_ajax_get_stock_log | GET product_id | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_growth_add_bundle_to_cart | sesión, invitado | ajax_add_bundle_to_cart | POST bundle_id, run_id | [plugins/bsc-growth/classes/class-bsc-growth-bundles.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundles.php) |
| wp_ajax | bsc_growth_add_products_to_cart | sesión, invitado | ajax_add_products_to_cart | POST product_ids, run_id | [plugins/bsc-growth/classes/class-bsc-growth-bundles.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundles.php) |
| wp_ajax | bsc_header_menu_create_category | sesión | bsc_ajax_header_menu_create_category | POST name, slug, parent | [admin/bsc-header-menus-page.php](../../../admin/bsc-header-menus-page.php) |
| wp_ajax | bsc_header_menu_search_categories | sesión | bsc_ajax_header_menu_search_categories | GET q, selected | [admin/bsc-header-menus-page.php](../../../admin/bsc-header-menus-page.php) |
| wp_ajax | bsc_meta_revoke_purchase_consent | sesión, invitado | bsc_meta_revoke_purchase_consent | — | [inc/analytics/meta-purchase.php](../../../inc/analytics/meta-purchase.php) |
| wp_ajax | bsc_newsletter_subscribe | sesión, invitado | bsc_newsletter_subscribe | POST email | [inc/ajax/newsletter-actions.php](../../../inc/ajax/newsletter-actions.php) |
| wp_ajax | bsc_pack_order_item_stock | sesión | bsc_ajax_pack_order_item_stock | POST order_id, item_id | [admin/bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| wp_ajax | bsc_product_category_create | sesión | bsc_ajax_product_category_create | POST name, slug, parent | [admin/bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| wp_ajax | bsc_product_category_delete | sesión | bsc_ajax_product_category_delete | POST term_id | [admin/bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| wp_ajax | bsc_product_category_update | sesión | bsc_ajax_product_category_update | POST term_id, name, slug, parent | [admin/bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| wp_ajax | bsc_redeem_points | sesión | bsc_bp_ajax_redeem_points | POST points, request_id | [plugins/bubble-points/ajax/redeem.php](../../../plugins/bubble-points/ajax/redeem.php) |
| wp_ajax | bsc_refresh_ajax_nonce | sesión, invitado | bsc_refresh_ajax_nonce | — | [inc/ajax/cart-actions.php](../../../inc/ajax/cart-actions.php) |
| wp_ajax | bsc_register_showroom_sale | sesión | bsc_ajax_register_showroom_sale | POST items, payment_method, customer_name, customer_phone, customer_address, customer_city, sale_origin, customer_email, coupon_code, request_id, regular_payment | [admin/bsc-showroom-page.php](../../../admin/bsc-showroom-page.php) |
| wp_ajax | bsc_reload_city_fields | sesión, invitado | bsc_reload_city_fields | POST billing_state, billing_country | [inc/ajax/checkout-actions.php](../../../inc/ajax/checkout-actions.php) |
| wp_ajax | bsc_remove_cart_item | sesión, invitado | bsc_remove_cart_item | POST cart_item_key | [inc/ajax/cart-actions.php](../../../inc/ajax/cart-actions.php) |
| wp_ajax | bsc_save_product_variant_matrix | sesión | bsc_ajax_save_product_variant_matrix | POST product_id, variants, revision | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_save_tracking | sesión | bsc_ajax_save_tracking | POST order_id, tracking_code, tracking_link, address_validated | [admin/bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| wp_ajax | bsc_search_products | sesión, invitado | bsc_search_products | GET q | [inc/ajax/search-actions.php](../../../inc/ajax/search-actions.php) |
| wp_ajax | bsc_showroom_coupon | sesión | bsc_ajax_showroom_coupon | POST items, customer_email, coupon_code, customer_address, customer_city | [admin/bsc-showroom-page.php](../../../admin/bsc-showroom-page.php) |
| wp_ajax | bsc_showroom_search | sesión | bsc_ajax_showroom_search | POST q | [admin/bsc-showroom-page.php](../../../admin/bsc-showroom-page.php) |
| wp_ajax | bsc_skin_quiz_ai_recommend | sesión, invitado | ajax_ai_recommend | POST *, ai_consent · FILES skin_photo | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) |
| wp_ajax | bsc_skin_quiz_delete_run | sesión | ajax_delete_run | POST run_id | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| wp_ajax | bsc_skin_quiz_get_private_image | sesión | ajax_private_image | GET run_id | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| wp_ajax | bsc_skin_quiz_recommend | sesión, invitado | ajax_recommend | POST *, routine | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) |
| wp_ajax | bsc_skin_quiz_send_routine | sesión, invitado | ajax_send_routine | POST run_id, email, share_token | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| wp_ajax | bsc_skin_quiz_track | sesión, invitado | ajax_track_event | POST event, mode, * | [plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) |
| wp_ajax | bsc_trash_product | sesión | bsc_ajax_trash_product | POST product_id | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_update_order_status | sesión | bsc_ajax_update_order_status | POST order_id, status, address_validated | [admin/bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| wp_ajax | bsc_update_product_status | sesión | bsc_ajax_update_product_status | POST product_id, status | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_update_product_stock | sesión | bsc_ajax_update_product_stock | POST product_id, type, value, expected_value | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_update_product_stocks | sesión | bsc_ajax_update_product_stocks | POST product_id, bodega, tienda, location_code, expected_bodega, expected_tienda, regular_price, sale_price | [admin/bsc-products-page.php](../../../admin/bsc-products-page.php) |
| wp_ajax | bsc_workshops_video_poster | sesión | bsc_workshops_admin_video_poster | POST video_id · FILES poster | [plugins/talleres/admin.php](../../../plugins/talleres/admin.php) |
| wp_ajax | get_applied_coupons | sesión, invitado | bsc_get_applied_coupons | — | [inc/ajax/coupons-actions.php](../../../inc/ajax/coupons-actions.php) |
| wp_ajax | remove_coupon | sesión, invitado | bsc_remove_coupon | — | [inc/ajax/coupons-actions.php](../../../inc/ajax/coupons-actions.php) |
| wp_ajax | update_cart_quantity | sesión, invitado | bsc_update_cart_quantity | POST product_id, quantity, cart_item_key | [inc/ajax/cart-actions.php](../../../inc/ajax/cart-actions.php) |
