# Claves de persistencia

[Índice](../README.md) · [Generador](../inventario.php)

Referencias literales de opciones, metadatos y candidatos _bsc_ en PHP. Algunos son prefijos, claves transitorias o identificadores internos. Verificar las claves por constante, calculadas y serializadas antes del ETL. Se omiten valores.

| Nombre | Uso | Ejemplo de fuente por uso |
|---|---|---|
| `Color` | objeto Woo | [woocommerce.php](../../../inc/woocommerce.php) |
| `Encargo` | objeto Woo | [bsc-reports-page.php](../../../admin/bsc-reports-page.php) |
| `Horario` | objeto Woo | [checkout.php](../../../plugins/talleres/checkout.php) |
| `Stock` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `Variante` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_BSC_BRAND` | objeto Woo | [seed-products.php](../../../plugins/bsc-importer/admin/seed-products.php) |
| `_BSC_CATEGORIES` | objeto Woo | [seed-products.php](../../../plugins/bsc-importer/admin/seed-products.php) |
| `_BSC_INGREDIENTS` | objeto Woo | [seed-products.php](../../../plugins/bsc-importer/admin/seed-products.php) |
| `_billing_barrio` | objeto Woo | [class-bsc-order-label-view-model.php](../../../admin/class-bsc-order-label-view-model.php) |
| `_billing_cedula` | objeto Woo, user_meta | [class-bsc-order-view.php](../../../components/orders/class-bsc-order-view.php), [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `_bsc_address_change_pending` | objeto Woo | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_archive_bucket` | objeto Woo | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_archived_at` | objeto Woo | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_birthday_chat_year` | literal BSC | [BirthdayBenefit.php](../../../plugins/bsc-chat/src/Infrastructure/Store/BirthdayBenefit.php) |
| `_bsc_birthday_coupon_code` | user_meta | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_birthday_coupon_id` | user_meta | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_birthday_coupon_year` | user_meta | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_birthday_email_year` | user_meta | [bsc-customers-page.php](../../../admin/bsc-customers-page.php) |
| `_bsc_bp_guest_points` | objeto Woo | [redeem.php](../../../plugins/bubble-points/includes/redeem.php) |
| `_bsc_bp_ledger_id` | post_meta | [redeem.php](../../../plugins/bubble-points/ajax/redeem.php) |
| `_bsc_bp_nonce` | literal BSC | [admin-handlers.php](../../../plugins/bubble-points/admin/admin-handlers.php) |
| `_bsc_bp_points_awarded` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_bp_points_awarded_at` | objeto Woo | [redeem.php](../../../plugins/bubble-points/includes/redeem.php) |
| `_bsc_bp_points_ledger_id` | objeto Woo | [class-bsc-sale-recovery.php](../../../includes/class-bsc-sale-recovery.php) |
| `_bsc_bp_points_used` | post_meta | [redeem.php](../../../plugins/bubble-points/ajax/redeem.php) |
| `_bsc_bp_request_id` | literal BSC | [redeem.php](../../../plugins/bubble-points/ajax/redeem.php) |
| `_bsc_bp_user_id` | literal BSC | [CampaignSources.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CampaignSources.php) |
| `_bsc_bundle_badge` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_bundle_discount_label` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_bundle_needs` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_bundle_product_ids` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_bundle_search_terms` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_bundle_skin_types` | literal BSC | [class-bsc-growth-bundle-repository.php](../../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) |
| `_bsc_chat_approved_cents` | objeto Woo | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `_bsc_chat_attempt` | literal BSC | [OrderLink.php](../../../plugins/bsc-chat/src/Domain/Sales/OrderLink.php) |
| `_bsc_chat_cart_id` | objeto Woo | [WooPaid.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php) |
| `_bsc_chat_cart_version` | objeto Woo | [WooPaid.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php) |
| `_bsc_chat_case_open` | literal BSC | [order-status.php](../../../inc/order-status.php) |
| `_bsc_chat_delivery_confirmed_at` | literal BSC | [order-status.php](../../../inc/order-status.php) |
| `_bsc_chat_delivery_origin` | literal BSC | [Delivery.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Delivery.php) |
| `_bsc_chat_duration_days` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_facts_complete` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_generation` | objeto Woo | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `_bsc_chat_guest_attempts` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_consent` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_digest` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_email_fp` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_expires` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_state` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_guest_window` | literal BSC | [WooGuestProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooGuestProfile.php) |
| `_bsc_chat_ingredients` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_invoice_mode` | objeto Woo | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `_bsc_chat_nonce` | literal BSC | [admin.php](../../../plugins/bsc-chat-demo/admin.php) |
| `_bsc_chat_pay_until` | objeto Woo | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `_bsc_chat_payment_review` | literal BSC | [WooPaymentReviews.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooPaymentReviews.php) |
| `_bsc_chat_profile_consent` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_profile_created` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_profile_digest` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_profile_expires` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_profile_fp` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_profile_state` | literal BSC | [WooProfile.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooProfile.php) |
| `_bsc_chat_reactivated_for` | literal BSC | [Repurchase.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Repurchase.php) |
| `_bsc_chat_repurchase_jobs` | literal BSC | [Repurchase.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Repurchase.php) |
| `_bsc_chat_repurchase_prefs` | literal BSC | [Repurchase.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Repurchase.php) |
| `_bsc_chat_review` | objeto Woo | [WooPaid.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooPaid.php) |
| `_bsc_chat_routine_step` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_shipping_hold` | literal BSC | [WooCheckout.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php) |
| `_bsc_chat_shipping_release` | literal BSC | [WooCheckout.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WooCheckout.php) |
| `_bsc_chat_shipping_released_by` | literal BSC | [ShippingRelease.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ShippingRelease.php) |
| `_bsc_chat_skin_types` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_substitutes` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_team_id` | objeto Woo | [WorkshopCheckout.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php) |
| `_bsc_chat_thread_id` | objeto Woo | [Tracking.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Tracking.php) |
| `_bsc_chat_warnings` | literal BSC | [ProductFacts.php](../../../plugins/bsc-chat/src/Infrastructure/Store/ProductFacts.php) |
| `_bsc_chat_workshop_kits` | literal BSC | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `_bsc_chat_workshop_notices` | literal BSC | [WorkshopCheckout.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php) |
| `_bsc_chat_workshop_review` | literal BSC | [WorkshopCheckout.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php) |
| `_bsc_checkout_account` | user_meta | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_city_code` | objeto Woo | [Delivery.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Delivery.php) |
| `_bsc_cod_at` | literal BSC | [CodConfirmations.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CodConfirmations.php) |
| `_bsc_cod_origin` | literal BSC | [CodConfirmations.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CodConfirmations.php) |
| `_bsc_cod_reason` | literal BSC | [CodConfirmations.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CodConfirmations.php) |
| `_bsc_cod_state` | literal BSC | [CodConfirmations.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CodConfirmations.php) |
| `_bsc_color_variants` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_color_variants_enabled` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_delivered_email_held` | objeto Woo | [bsc-emails.php](../../../emails/bsc-emails.php) |
| `_bsc_dispatch_notes` | objeto Woo | [class-bsc-order-label-view-model.php](../../../admin/class-bsc-order-label-view-model.php) |
| `_bsc_dw_internal` | objeto Woo | [Projector.php](../../../plugins/bsc-business/warehouse/Projector.php) |
| `_bsc_email_coupon_created_at` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_email_coupon_order_id` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_email_coupon_source` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_email_coupon_user_id` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_email_failed_` | objeto Woo | [bsc-emails.php](../../../emails/bsc-emails.php) |
| `_bsc_email_log` | objeto Woo | [bsc-email-helpers.php](../../../emails/bsc-email-helpers.php) |
| `_bsc_email_preview_fixture` | objeto Woo | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `_bsc_extra_image_1` | literal BSC | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_extra_image_2` | literal BSC | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_extra_image_3` | literal BSC | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_ga4_delivered` | literal BSC | [ga4-delivery.php](../../../inc/analytics/ga4-delivery.php) |
| `_bsc_ga4_order_context` | literal BSC | [ga4-delivery.php](../../../inc/analytics/ga4-delivery.php) |
| `_bsc_gtin` | literal BSC | [merchant-center-feed.php](../../../inc/merchant-center-feed.php) |
| `_bsc_header_menu_column_numbered` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_header_menu_cover_image_id` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_header_menu_cover_link` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_header_menu_enabled` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_header_menu_kind` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_header_menu_slug` | post_meta | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `_bsc_inactivity_5_month_email_sent_at` | objeto Woo | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `_bsc_inactivity_coupon_code` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_inactivity_coupon_id` | objeto Woo | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_is_showroom_sale` | objeto Woo | [bsc-reports-page.php](../../../admin/bsc-reports-page.php) |
| `_bsc_location_code` | literal BSC | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_meta_purchase_consent` | literal BSC | [meta-purchase.php](../../../inc/analytics/meta-purchase.php) |
| `_bsc_metrics_purchase_recorded` | objeto Woo | [orders.php](../../../inc/analytics/orders.php) |
| `_bsc_mpn` | literal BSC | [merchant-center-feed.php](../../../inc/merchant-center-feed.php) |
| `_bsc_offer_campaign` | objeto Woo | [CouponIssuer.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CouponIssuer.php) |
| `_bsc_offer_commit` | objeto Woo | [CouponIssuer.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CouponIssuer.php) |
| `_bsc_offer_user_id` | objeto Woo | [CouponIssuer.php](../../../plugins/bsc-chat/src/Infrastructure/Store/CouponIssuer.php) |
| `_bsc_packed_stock_at` | objeto Woo | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_packed_stock_user_id` | objeto Woo | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_payment_review_required` | objeto Woo | [wompi-security.php](../../../inc/payments/wompi-security.php) |
| `_bsc_product_archived` | post_meta, objeto Woo | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php), [meta.php](../../../inc/seo/meta.php) |
| `_bsc_product_variant_key` | objeto Woo | [woocommerce.php](../../../inc/woocommerce.php) |
| `_bsc_recovery_source` | objeto Woo | [class-bsc-sale-recovery.php](../../../includes/class-bsc-sale-recovery.php) |
| `_bsc_repurchase_recommendation_email_sent_at` | objeto Woo | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `_bsc_repurchase_recommendation_product_ids` | objeto Woo | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `_bsc_sale_` | objeto Woo | [manual.php](../../../plugins/bsc-business/warehouse/manual.php) |
| `_bsc_sale_assisted` | objeto Woo | [Projector.php](../../../plugins/bsc-business/warehouse/Projector.php) |
| `_bsc_sale_closure` | objeto Woo | [Projector.php](../../../plugins/bsc-business/warehouse/Projector.php) |
| `_bsc_sale_origin` | objeto Woo | [Projector.php](../../../plugins/bsc-business/warehouse/Projector.php) |
| `_bsc_sale_uuid` | objeto Woo | [class-bsc-sale-backup.php](../../../includes/class-bsc-sale-backup.php) |
| `_bsc_search_intent` | literal BSC | [meta.php](../../../inc/seo/meta.php) |
| `_bsc_seo_description` | post_meta | [meta.php](../../../inc/seo/meta.php) |
| `_bsc_seo_title` | post_meta | [meta.php](../../../inc/seo/meta.php) |
| `_bsc_shipping_email_sent_at` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_shipping_email_tracking_code` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_shipping_email_tracking_link` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_showroom_account` | literal BSC | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_showroom_deposit_amount` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_deposit_method` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_final_payment` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_has_backorder` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_showroom_initial_paid` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_initial_paid_at` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_origin` | objeto Woo | [bsc-reports-page.php](../../../admin/bsc-reports-page.php) |
| `_bsc_showroom_regular_method` | objeto Woo | [bsc-showroom-deposits-page.php](../../../admin/bsc-showroom-deposits-page.php) |
| `_bsc_showroom_request_id` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_size_variants` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_size_variants_enabled` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_stock_` | objeto Woo | [bsc-reports-page.php](../../../admin/bsc-reports-page.php) |
| `_bsc_stock_allocated_at` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_allocation_cycle` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_allocation_error` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_bodega_qty` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_log` | post_meta | [class-bsc-stock.php](../../../includes/class-bsc-stock.php) |
| `_bsc_stock_product_id` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_released` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_reservation_expires` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_restore_events` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_restored_` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_restored_bodega` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_restored_tienda` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_review_required` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_stock_source` | objeto Woo | [bsc-reports-page.php](../../../admin/bsc-reports-page.php) |
| `_bsc_stock_tienda_qty` | objeto Woo | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `_bsc_theme_importer_photo` | post_meta | [BSC_Theme_Importer_PPU_MediaManager.php](../../../plugins/bsc-importer/admin/classes/BSC_Theme_Importer_PPU_MediaManager.php) |
| `_bsc_tracking_code` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_tracking_link` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_tracking_saved_at` | post_meta | [bsc-orders-page.php](../../../admin/bsc-orders-page.php) |
| `_bsc_usage` | literal BSC | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `_bsc_variant_matrix` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_bsc_weight_grams` | objeto Woo | [Delivery.php](../../../plugins/bsc-chat/src/Infrastructure/Store/Delivery.php) |
| `_bsc_welcome_email_sent_at` | user_meta | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `_bsc_wompi_approved_cents` | objeto Woo | [wompi-security.php](../../../inc/payments/wompi-security.php) |
| `_bsc_wompi_approved_id` | objeto Woo | [meta-purchase.php](../../../inc/analytics/meta-purchase.php) |
| `_bsc_wompi_events` | objeto Woo | [wompi-security.php](../../../inc/payments/wompi-security.php) |
| `_bsc_wompi_pending_at` | objeto Woo | [wompi-security.php](../../../inc/payments/wompi-security.php) |
| `_bsc_wompi_pending_id` | objeto Woo | [wompi-security.php](../../../inc/payments/wompi-security.php) |
| `_bsc_workshop_demo` | post_meta | [store.php](../../../plugins/talleres/store.php) |
| `_bsc_workshop_id` | objeto Woo, post_meta | [ga4.php](../../../inc/analytics/ga4.php), [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `_bsc_workshop_nonce` | literal BSC | [card.php](../../../plugins/talleres/card.php) |
| `_bsc_workshop_settings` | post_meta | [admin.php](../../../plugins/talleres/admin.php) |
| `_bsc_workshop_slot` | objeto Woo | [ga4.php](../../../inc/analytics/ga4.php) |
| `_bsc_workshop_terms_nonce` | literal BSC | [page-cart.php](../../../page-cart.php) |
| `_envio_tipo` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_meta_event_id` | objeto Woo | [meta-purchase.php](../../../inc/analytics/meta-purchase.php) |
| `_meta_purchase_tracked_browser` | objeto Woo | [meta-purchase.php](../../../inc/analytics/meta-purchase.php) |
| `_product_image_gallery` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_reduced_stock` | objeto Woo | [class-bsc-sale-recovery.php](../../../includes/class-bsc-sale-recovery.php) |
| `_refunded_item_id` | objeto Woo | [Projector.php](../../../plugins/bsc-business/warehouse/Projector.php) |
| `_shipping_barrio` | objeto Woo | [class-bsc-order-label-view-model.php](../../../admin/class-bsc-order-label-view-model.php) |
| `_sku` | post_meta | [bsc-product-edit-page.php](../../../admin/bsc-product-edit-page.php) |
| `_slide_button_link` | post_meta | [swiper.php](../../../components/swiper.php) |
| `_slide_button_text` | post_meta | [swiper.php](../../../components/swiper.php) |
| `_slide_mobile_image_id` | post_meta | [swiper.php](../../../components/swiper.php) |
| `_slide_subtitle` | post_meta | [swiper.php](../../../components/swiper.php) |
| `_stock_bodega` | post_meta | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `_stock_status` | post_meta | [product-category.php](../../../components/product-category.php) |
| `_stock_tienda` | post_meta | [bsc-products-page.php](../../../admin/bsc-products-page.php) |
| `_thumbnail_id` | post_meta | [product-category.php](../../../components/product-category.php) |
| `_wp_attachment_image_alt` | post_meta | [product-extra-images.php](../../../inc/product/product-extra-images.php) |
| `_wp_page_template` | post_meta | [theme-setup.php](../../../inc/setup/theme-setup.php) |
| `active_plugins` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `active_sitewide_plugins` | site_option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `admin_email` | option | [bsc-monitoring-page.php](../../../admin/bsc-monitoring-page.php) |
| `billing_` | user_meta | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `billing_address_1` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `billing_cedula` | user_meta | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `billing_city` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `billing_first_name` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `billing_last_name` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `billing_phone` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `blog_charset` | option | [merchant-center-feed.php](../../../inc/merchant-center-feed.php) |
| `bsc__how_to_use` | term_meta | [importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| `bsc__rutine_steps` | term_meta | [importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| `bsc__skin_type_desc` | term_meta | [importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| `bsc__skin_type_root` | term_meta | [importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| `bsc_abandoned_cart_` | option | [abandoned-cart.php](../../../inc/abandoned-cart.php) |
| `bsc_abandoned_cart_delay_hours` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_abandoned_cart_enabled` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_abandoned_cart_last_run` | option | [abandoned-cart.php](../../../inc/abandoned-cart.php) |
| `bsc_abandoned_carts` | option | [abandoned-cart.php](../../../inc/abandoned-cart.php) |
| `bsc_access_control` | option | [class-bsc-permissions.php](../../../includes/class-bsc-permissions.php) |
| `bsc_age_range` | user_meta | [class-bsc-growth-skin-quiz.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) |
| `bsc_ai_daily_request_limit` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_ai_daily_usage` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_bi_schema` | option | [ledger.php](../../../plugins/bsc-business/ledger.php) |
| `bsc_birthday` | user_meta | [bsc-customers-page.php](../../../admin/bsc-customers-page.php) |
| `bsc_birthday_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_bogota_shipping_label` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_bogota_shipping_price` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_bp_db_version` | option | [install.php](../../../plugins/bubble-points/includes/install.php) |
| `bsc_breakout_frequency` | user_meta | [class-bsc-growth-crm.php](../../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) |
| `bsc_bubble_points` | user_meta | [store.php](../../../plugins/bubble-points/includes/store.php) |
| `bsc_business_failed_at` | option | [cli.php](../../../plugins/bsc-business/cli.php) |
| `bsc_chat_carrier_contract_confirmed` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_cod_confirm_on` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_cod_gate` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_delivery_transit_days` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_retired` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_ship_prepare_on` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_chat_tracking_activated_at` | option | [order-status.php](../../../inc/order-status.php) |
| `bsc_chat_watchdog_last_run` | option | [ConnectionDiagnostics.php](../../../plugins/bsc-chat/src/Infrastructure/AI/ConnectionDiagnostics.php) |
| `bsc_chat_whatsapp_number` | option | [Module.php](../../../plugins/bsc-chat/src/Module.php) |
| `bsc_contact_email` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_contact_messages` | option | [contact-store.php](../../../inc/contact-store.php) |
| `bsc_cover_desktop` | post_meta | [single-product.php](../../../woocommerce/single-product.php) |
| `bsc_cover_mobile` | post_meta | [single-product.php](../../../woocommerce/single-product.php) |
| `bsc_creator_applications` | option | [bsc-creators-page.php](../../../admin/bsc-creators-page.php) |
| `bsc_creator_email` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_default_max_products_slider` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_default_pages_created` | option | [theme-setup.php](../../../inc/setup/theme-setup.php) |
| `bsc_dw_erasure_v1` | option | [Command.php](../../../plugins/bsc-business/warehouse/Command.php) |
| `bsc_ecommerce_metrics` | option | [metrics.php](../../../inc/analytics/metrics.php) |
| `bsc_email_from_address` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_email_from_name` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_followup_email_last_run_summary` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_followup_email_schedule_version` | option | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `bsc_followup_emails_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_followup_state_backfill_complete` | option | [bsc-followup-emails.php](../../../emails/bsc-followup-emails.php) |
| `bsc_followup_state_backfill_initialized` | option | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `bsc_followup_state_backfill_page` | option | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `bsc_followup_state_db_version` | option | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `bsc_followup_state_processing_lock` | option | [bsc-followup-state.php](../../../emails/bsc-followup-state.php) |
| `bsc_form_data_retention_days` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_free_shipping_threshold` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_ga4_measurement_id` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_gemini_api_key` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_gemini_generate_after_image` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_gemini_image_model` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_gemini_skin_model` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_home_favorites` | option | [front-page.php](../../../front-page.php) |
| `bsc_inactive_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_inactive_email_months` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_low_stock_threshold` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_merchant_feed_cache_version` | option | [merchant-center-feed.php](../../../inc/merchant-center-feed.php) |
| `bsc_merchant_feed_default_brand` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_merchant_feed_enabled` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_metrics_retention_days` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_monitoring_daily_check_time` | option | [bsc-monitoring-page.php](../../../admin/bsc-monitoring-page.php) |
| `bsc_monitoring_escalation_channel` | option | [bsc-monitoring-page.php](../../../admin/bsc-monitoring-page.php) |
| `bsc_monitoring_owner_email` | option | [bsc-monitoring-page.php](../../../admin/bsc-monitoring-page.php) |
| `bsc_monitoring_owner_name` | option | [bsc-monitoring-page.php](../../../admin/bsc-monitoring-page.php) |
| `bsc_needs` | user_meta | [class-bsc-growth-crm.php](../../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) |
| `bsc_needs1` | user_meta | [form-edit-account.php](../../../woocommerce/myaccount/form-edit-account.php) |
| `bsc_needs2` | user_meta | [form-edit-account.php](../../../woocommerce/myaccount/form-edit-account.php) |
| `bsc_needs3` | user_meta | [form-edit-account.php](../../../woocommerce/myaccount/form-edit-account.php) |
| `bsc_needs4` | user_meta | [form-edit-account.php](../../../woocommerce/myaccount/form-edit-account.php) |
| `bsc_newsletter_subscribers` | option | [newsletter-store.php](../../../inc/newsletter-store.php) |
| `bsc_other_shipping_price` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_parking_page_enabled` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_password_changed_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_password_reset_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_post_cleanse_feel` | user_meta | [class-bsc-growth-crm.php](../../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) |
| `bsc_preview_email_debug` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_preview_target_email` | user_meta | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_rate_limit_blocked_log` | option | [security-hooks.php](../../../inc/security/security-hooks.php) |
| `bsc_repurchase_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_repurchase_inactivity_days` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_sale_backup_last_error` | option | [bsc-sale-recovery-page.php](../../../admin/bsc-sale-recovery-page.php) |
| `bsc_sale_backup_schema` | option | [bsc-sale-recovery-page.php](../../../admin/bsc-sale-recovery-page.php) |
| `bsc_san_andres_shipping_price` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_search_cache_version` | option | [search-actions.php](../../../inc/ajax/search-actions.php) |
| `bsc_sensitivity` | user_meta | [bsc-customers-page.php](../../../admin/bsc-customers-page.php) |
| `bsc_seo_bottom_copy` | term_meta | [meta.php](../../../inc/seo/meta.php) |
| `bsc_seo_default_description` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_default_image_url` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_default_title` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_description` | term_meta | [meta.php](../../../inc/seo/meta.php) |
| `bsc_seo_faqs` | term_meta | [meta.php](../../../inc/seo/meta.php) |
| `bsc_seo_instagram_url` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_organization_name` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_tiktok_url` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_seo_title` | term_meta | [meta.php](../../../inc/seo/meta.php) |
| `bsc_shipping_prices_2026_09` | option | [shipping-rates.php](../../../inc/shipping-rates.php) |
| `bsc_shipping_prices_2026_11` | option | [shipping-rates.php](../../../inc/shipping-rates.php) |
| `bsc_skin_goal` | user_meta | [class-bsc-growth-crm.php](../../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) |
| `bsc_skin_quiz_ab_testing_enabled` | option | [class-bsc-growth-skin-quiz-admin.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-admin.php) |
| `bsc_skin_quiz_analysis_input_usd_m` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_skin_quiz_analysis_output_usd_m` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_skin_quiz_image_base_usd` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_skin_quiz_last_routine` | user_meta | [privacy-skin-quiz.php](../../../inc/privacy-skin-quiz.php) |
| `bsc_skin_quiz_migration_cursor` | option | [class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| `bsc_skin_quiz_migration_error` | option | [class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| `bsc_skin_quiz_migration_pending_unlink` | option | [class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| `bsc_skin_quiz_photo_retention_days` | option | [class-bsc-growth-skin-quiz-admin.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-admin.php) |
| `bsc_skin_quiz_private_migration_2_done` | option | [class-bsc-growth-skin-quiz-store.php](../../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) |
| `bsc_skin_quiz_submissions` | option | [privacy-skin-quiz.php](../../../inc/privacy-skin-quiz.php) |
| `bsc_skin_quiz_usd_to_cop` | option | [class-bsc-growth-ai-service.php](../../../plugins/bsc-growth/classes/class-bsc-growth-ai-service.php) |
| `bsc_skin_type` | user_meta | [bsc-customers-page.php](../../../admin/bsc-customers-page.php) |
| `bsc_smtp_auth` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_host` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_password` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_port` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_provider` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_secure` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_smtp_username` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_sunscreen_habit` | user_meta | [class-bsc-growth-crm.php](../../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) |
| `bsc_welcome_email_enabled` | option | [bsc-followup-emails-page.php](../../../admin/bsc-followup-emails-page.php) |
| `bsc_whatsapp_number` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `bsc_workshops_db_version` | option | [store.php](../../../plugins/talleres/store.php) |
| `bsc_workshops_gallery` | option | [admin.php](../../../plugins/talleres/admin.php) |
| `bsc_workshops_hero` | option | [admin.php](../../../plugins/talleres/admin.php) |
| `bsc_workshops_page_ready` | option | [index.php](../../../plugins/talleres/index.php) |
| `custom_logo` | theme_mod | [meta.php](../../../inc/seo/meta.php) |
| `date_format` | option | [bsc-customers-page.php](../../../admin/bsc-customers-page.php) |
| `default_product_cat` | option | [reset-categories.php](../../../plugins/bsc-importer/admin/reset-categories.php) |
| `nav_menu_locations` | theme_mod | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `page_for_posts` | option | [header-menu-config.php](../../../components/header/header-menu-config.php) |
| `picture` | term_meta | [importer-page.php](../../../plugins/bsc-importer/admin/importer-page.php) |
| `shipping_` | user_meta | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `shipping_address_1` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `shipping_city` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `shipping_country` | user_meta | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `shipping_first_name` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `shipping_last_name` | user_meta | [bsc-email-previews.php](../../../emails/bsc-email-previews.php) |
| `thread_comments` | option | [enqueue-scripts.php](../../../inc/scripts/enqueue-scripts.php) |
| `thumbnail_id` | term_meta | [product-category.php](../../../components/product-category.php) |
| `time_format` | option | [class-bsc-bp-list-table.php](../../../plugins/bubble-points/admin/class-bsc-bp-list-table.php) |
| `woocommerce_coming_soon` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `woocommerce_coming_soon_visibility` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `woocommerce_customer_verify_email_settings` | option | [guest-orders.php](../../../plugins/bubble-points/includes/guest-orders.php) |
| `woocommerce_enable_checkout_login_reminder` | option | [form-login.php](../../../woocommerce/checkout/form-login.php) |
| `woocommerce_enable_guest_checkout` | option | [WhatsAppOrder.php](../../../plugins/bsc-chat/src/Infrastructure/Store/WhatsAppOrder.php) |
| `woocommerce_enable_myaccount_registration` | option | [form-login.php](../../../woocommerce/myaccount/form-login.php) |
| `woocommerce_enable_order_comments` | option | [form-shipping.php](../../../woocommerce/checkout/form-shipping.php) |
| `woocommerce_enable_shipping_calc` | option | [cart-shipping.php](../../../woocommerce/cart/cart-shipping.php) |
| `woocommerce_feature_cost_of_goods_sold_enabled` | option | [economics.php](../../../plugins/bsc-business/economics.php) |
| `woocommerce_hold_stock_minutes` | option | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `woocommerce_prices_include_tax` | option | [class-bsc-order-stock.php](../../../includes/class-bsc-order-stock.php) |
| `woocommerce_registration_generate_password` | option | [form-login.php](../../../woocommerce/myaccount/form-login.php) |
| `woocommerce_registration_generate_username` | option | [form-login.php](../../../woocommerce/myaccount/form-login.php) |
| `woocommerce_ship_to_destination` | option | [form-shipping.php](../../../woocommerce/checkout/form-shipping.php) |
| `woocommerce_store_pages_only` | option | [bsc-admin-menu.php](../../../admin/bsc-admin-menu.php) |
| `woocommerce_tax_total_display` | option | [cart-totals.php](../../../woocommerce/cart/cart-totals.php) |
