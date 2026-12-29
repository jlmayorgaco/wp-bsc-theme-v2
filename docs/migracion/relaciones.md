# Relaciones del núcleo propuesto

[Modelo y fuentes](datos.md) · [DDL completo](modelo.sql) · [Generador](verificar.mjs)

76 tablas y 110 relaciones por clave foránea. Cada flecha une columnas hijas con la PK del padre. La relación inversa suele ser uno a muchos. Una FK única restringe a uno y NULL permite ausencia. Revisar UNIQUE, CHECK e índices en el SQL. Los nombres son propuestas de entidades o registros de persistencia. Las tablas puente no exigen una clase de dominio independiente.

| Modelo | Tabla | Clave primaria | Referencias |
|---|---|---|---|
| Address | addresses | id | customer_id → Customer |
| Allocation | allocations | id | variant_id + location_id → StockBalance · line_id → OrderLine |
| Asset | assets | id | — |
| AuditRecord | audit_log | id | actor_id → User |
| Backorder | backorders | line_id | line_id → OrderLine |
| Booking | bookings | id | customer_id → Customer · order_id → Order · slot_id → WorkshopSlot |
| BundleItem | bundle_items | bundle_id + position | product_id → Product · bundle_id → Bundle |
| Bundle | bundles | id | — |
| BusinessInput | business_inputs | id | actor_id → User |
| CartCoupon | cart_coupons | cart_id + coupon_id | coupon_id → Coupon · cart_id → Cart |
| CartLine | cart_lines | id | slot_id → WorkshopSlot · variant_id → Variant · cart_id → Cart |
| CartRecovery | cart_recoveries | id | recovered_order_id → Order · cart_id → Cart · contact_id → Contact |
| Cart | carts | id | session_digest → Session · customer_id → Customer |
| CatalogImport | catalog_imports | id | actor_id → User |
| Challenge | challenges | digest | user_id → User |
| Consent | consents | id | customer_id → Customer |
| Contact | contacts | id | customer_id → Customer |
| CouponUse | coupon_uses | id | cart_id → Cart · order_id → Order · coupon_id → Coupon |
| Coupon | coupons | id | customer_id → Customer |
| CrmNote | crm_notes | id | actor_id → User · contact_id → Contact |
| Customer | customers | id | user_id → User |
| Followup | followups | id | coupon_id → Coupon · last_order_id → Order · contact_id → Contact |
| ImportRun | import_runs | id | — |
| InboxEvent | inbox_events | id | — |
| InventorySnapshot | inventory_snapshots | observed_at | — |
| Job | jobs | id | event_id → OutboxEvent |
| LegacyId | legacy_ids | source + kind + old_id | run_id → ImportRun |
| Location | locations | id | — |
| MarketingEvent | marketing_events | id | consent_id → Consent · order_id → Order |
| MenuItem | menu_items | id | cover_id → Asset · term_id → Term · parent_id → MenuItem |
| NotificationDelivery | notification_deliveries | id | — |
| OrderAddress | order_addresses | order_id + kind | order_id → Order |
| OrderHistory | order_history | id | actor_id → User · order_id → Order |
| OrderLine | order_lines | id | packed_by → User · slot_id → WorkshopSlot · variant_id → Variant · order_id → Order |
| Order | orders | id | staff_id → User · customer_id → Customer · cart_id → Cart |
| OutboxEvent | outbox_events | id | — |
| Page | pages | id | parent_id → Page |
| PaymentAttempt | payment_attempts | id | order_id → Order |
| PaymentLine | payment_lines | payment_id + line_id | line_id → OrderLine · payment_id → Payment |
| Payment | payments | id | actor_id → User · attempt_id → PaymentAttempt · order_id → Order |
| Permission | permissions | id | — |
| PointsEntry | points_entries | id | actor_id → User · refund_id → Refund · order_id → Order · wallet_id → Wallet |
| ProductAsset | product_assets | product_id + purpose + position | asset_id → Asset · product_id → Product |
| ProductTerm | product_terms | product_id + term_id | term_id → Term · product_id → Product |
| Product | products | id | — |
| QuizEvent | quiz_events | id | run_id → QuizRun |
| QuizRun | quiz_runs | id | image_id → Asset · contact_id → Contact |
| Quote | quotes | id | rate_id → ShippingRate · cart_id → Cart |
| Receipt | receipts | scope + request_key | — |
| Redemption | redemptions | id | coupon_id → Coupon · entry_id → PointsEntry · wallet_id → Wallet |
| Redirect | redirects | old_path | — |
| RefundLine | refund_lines | refund_id + line_id | line_id → OrderLine · refund_id → Refund |
| Refund | refunds | id | payment_id → Payment · order_id → Order |
| ReportSnapshot | report_snapshots | id | — |
| Review | reviews | id | customer_id → Customer · parent_id → Review · page_id → Page · product_id → Product |
| RewardTier | reward_tiers | points | — |
| RoleGrant | role_grants | role_id + permission_id | permission_id → Permission · role_id → Role |
| Role | roles | id | — |
| SaleBackup | sale_backups | id | order_id → Order |
| Session | sessions | digest | user_id → User |
| Setting | settings | scope + name | updated_by → User |
| Shipment | shipments | id | order_id → Order |
| ShippingRate | shipping_rates | id | — |
| Slide | slides | id | mobile_id → Asset · desktop_id → Asset |
| StockBalance | stock_balances | variant_id + location_id | location_id → Location · variant_id → Variant |
| StockMovement | stock_movements | id | variant_id + location_id → StockBalance · actor_id → User · allocation_id → Allocation |
| Submission | submissions | id | consent_id → Consent · contact_id → Contact |
| Subscription | subscriptions | contact_id + topic | consent_id → Consent · contact_id → Contact |
| Term | terms | id | mobile_id → Asset · desktop_id → Asset · parent_id → Term |
| UserRole | user_roles | user_id + role_id | role_id → Role · user_id → User |
| User | users | id | — |
| Variant | variants | id | product_id → Product |
| Wallet | wallets | id | customer_id → Customer |
| WorkshopSlot | workshop_slots | id | workshop_id → Workshop |
| WorkshopWaitlist | workshop_waitlist | id | workshop_id → Workshop |
| Workshop | workshops | id | ticket_product_id → Product |
