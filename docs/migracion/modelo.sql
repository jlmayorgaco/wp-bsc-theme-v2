-- Modelo lógico propuesto v1. SQLite en memoria, sin acceso a WordPress.
-- Importes *_minor en centavos. Instantes UTC ISO 8601. *_json requiere contrato de aplicación.
-- No ejecutar sobre la tienda. Chat, BI conversacional y DW conservan su esquema propio.
PRAGMA foreign_keys = ON;

-- Migración, identidad y autorización
CREATE TABLE import_runs (
  id INTEGER PRIMARY KEY, source TEXT NOT NULL, watermark TEXT, started_at TEXT NOT NULL,
  finished_at TEXT, state TEXT NOT NULL, counts_json TEXT
);
CREATE TABLE legacy_ids (
  source TEXT NOT NULL, kind TEXT NOT NULL, old_id TEXT NOT NULL, target_kind TEXT NOT NULL,
  target_id TEXT NOT NULL, revision TEXT NOT NULL, run_id INTEGER NOT NULL REFERENCES import_runs,
  PRIMARY KEY(source,kind,old_id)
);
CREATE INDEX reverse_mapping ON legacy_ids(target_kind,target_id);
CREATE TABLE users (
  id INTEGER PRIMARY KEY, email_key TEXT NOT NULL UNIQUE, email TEXT NOT NULL,
  display_name TEXT NOT NULL, password_hash TEXT, verified_at TEXT, state TEXT NOT NULL,
  created_at TEXT NOT NULL
);
CREATE TABLE sessions (
  digest TEXT PRIMARY KEY, user_id INTEGER REFERENCES users, expires_at TEXT NOT NULL, revoked_at TEXT
);
CREATE TABLE challenges (
  digest TEXT PRIMARY KEY, user_id INTEGER REFERENCES users, purpose TEXT NOT NULL,
  subject_key TEXT NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT, attempts INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE roles (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE);
CREATE TABLE permissions (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE);
CREATE TABLE role_grants (
  role_id INTEGER REFERENCES roles, permission_id INTEGER REFERENCES permissions,
  PRIMARY KEY(role_id,permission_id)
) WITHOUT ROWID;
CREATE TABLE user_roles (
  user_id INTEGER REFERENCES users, role_id INTEGER REFERENCES roles, PRIMARY KEY(user_id,role_id)
) WITHOUT ROWID;
CREATE TABLE customers (
  id INTEGER PRIMARY KEY, user_id INTEGER UNIQUE REFERENCES users, name TEXT,
  contact_cipher BLOB, birthday TEXT, profile_json TEXT, erased_at TEXT
);
CREATE TABLE addresses (
  id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL REFERENCES customers, kind TEXT NOT NULL,
  country TEXT NOT NULL, state_code TEXT, city_code TEXT, city_label TEXT, details_cipher BLOB NOT NULL
);
CREATE TABLE consents (
  id INTEGER PRIMARY KEY, customer_id INTEGER REFERENCES customers, subject_key TEXT NOT NULL,
  channel TEXT NOT NULL, purpose TEXT NOT NULL, decision TEXT NOT NULL, policy_version TEXT NOT NULL,
  evidence_ref TEXT, recorded_at TEXT NOT NULL
);
CREATE INDEX consent_history ON consents(subject_key,channel,purpose,recorded_at,id);

-- Contenido y navegación
CREATE TABLE assets (
  id INTEGER PRIMARY KEY, storage_key TEXT NOT NULL UNIQUE, mime TEXT NOT NULL, alt TEXT,
  visibility TEXT NOT NULL CHECK(visibility IN ('public','private')), expires_at TEXT, details_json TEXT
);
CREATE TABLE pages (
  id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES pages, path TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,
  title TEXT NOT NULL, body TEXT, seo_json TEXT, state TEXT NOT NULL, published_at TEXT
);
CREATE TABLE redirects (old_path TEXT PRIMARY KEY, target_path TEXT NOT NULL, status INTEGER NOT NULL);
CREATE TABLE slides (
  id INTEGER PRIMARY KEY, desktop_id INTEGER NOT NULL REFERENCES assets, mobile_id INTEGER REFERENCES assets,
  title TEXT, subtitle TEXT, cta TEXT, href TEXT, position INTEGER NOT NULL, state TEXT NOT NULL
);
CREATE TABLE terms (
  id INTEGER PRIMARY KEY, taxonomy TEXT NOT NULL, parent_id INTEGER REFERENCES terms, slug TEXT NOT NULL,
  label TEXT NOT NULL, seo_json TEXT, desktop_id INTEGER REFERENCES assets, mobile_id INTEGER REFERENCES assets,
  UNIQUE(taxonomy,slug)
);
CREATE TABLE menu_items (
  id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES menu_items, menu TEXT NOT NULL, position INTEGER NOT NULL,
  term_id INTEGER REFERENCES terms, label TEXT NOT NULL, href TEXT, cover_id INTEGER REFERENCES assets, settings_json TEXT
);
CREATE TABLE settings (
  scope TEXT NOT NULL, name TEXT NOT NULL, version INTEGER NOT NULL, value_json TEXT NOT NULL,
  updated_by INTEGER REFERENCES users, PRIMARY KEY(scope,name)
);
CREATE TABLE products (
  id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL, description TEXT,
  state TEXT NOT NULL, visibility TEXT NOT NULL, kind TEXT NOT NULL, location_code TEXT, weight_g INTEGER,
  facts_json TEXT, seo_json TEXT, revision INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE product_terms (
  product_id INTEGER REFERENCES products, term_id INTEGER REFERENCES terms, PRIMARY KEY(product_id,term_id)
) WITHOUT ROWID;
CREATE TABLE product_assets (
  product_id INTEGER REFERENCES products, asset_id INTEGER NOT NULL REFERENCES assets, purpose TEXT NOT NULL,
  position INTEGER NOT NULL, PRIMARY KEY(product_id,purpose,position)
) WITHOUT ROWID;
CREATE TABLE variants (
  id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products, variant_key TEXT NOT NULL,
  sku TEXT UNIQUE, label TEXT, color_hex TEXT, size_label TEXT, attributes_json TEXT, active INTEGER NOT NULL,
  regular_minor INTEGER NOT NULL CHECK(regular_minor>=0), sale_minor INTEGER, sale_from TEXT, sale_until TEXT,
  currency TEXT NOT NULL, backorder_policy TEXT NOT NULL, UNIQUE(product_id,variant_key),
  CHECK(sale_minor IS NULL OR sale_minor BETWEEN 0 AND regular_minor)
);
CREATE TABLE reviews (
  id INTEGER PRIMARY KEY, product_id INTEGER REFERENCES products, page_id INTEGER REFERENCES pages,
  parent_id INTEGER REFERENCES reviews, customer_id INTEGER REFERENCES customers, author_label TEXT,
  rating INTEGER CHECK(rating BETWEEN 1 AND 5), body TEXT, state TEXT NOT NULL, created_at TEXT NOT NULL,
  CHECK((product_id IS NULL) <> (page_id IS NULL))
);
CREATE TABLE bundles (
  id INTEGER PRIMARY KEY, title TEXT NOT NULL, rules_json TEXT NOT NULL, badge TEXT,
  discount_label TEXT, state TEXT NOT NULL
);
CREATE TABLE bundle_items (
  bundle_id INTEGER REFERENCES bundles, position INTEGER NOT NULL, product_id INTEGER NOT NULL REFERENCES products,
  PRIMARY KEY(bundle_id,position)
) WITHOUT ROWID;
CREATE TABLE catalog_imports (
  id INTEGER PRIMARY KEY, actor_id INTEGER NOT NULL REFERENCES users, file_ref TEXT, digest TEXT NOT NULL,
  state TEXT NOT NULL, preview_json TEXT, result_json TEXT, created_at TEXT NOT NULL
);

-- Carrito, cupones, envío y orden histórica
CREATE TABLE carts (
  id INTEGER PRIMARY KEY, customer_id INTEGER REFERENCES customers, session_digest TEXT REFERENCES sessions,
  version INTEGER NOT NULL DEFAULT 1, channel TEXT NOT NULL, currency TEXT NOT NULL, state TEXT NOT NULL,
  updated_at TEXT NOT NULL, expires_at TEXT
);
CREATE TABLE shipping_rates (
  id INTEGER PRIMARY KEY, zone TEXT NOT NULL, method TEXT NOT NULL, version INTEGER NOT NULL,
  amount_minor INTEGER NOT NULL CHECK(amount_minor>=0), free_from_minor INTEGER, rule_json TEXT,
  UNIQUE(zone,method,version)
);
CREATE TABLE coupons (
  id INTEGER PRIMARY KEY, code_key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, amount_minor INTEGER,
  percent_bps INTEGER, free_shipping INTEGER NOT NULL DEFAULT 0, rules_json TEXT NOT NULL,
  customer_id INTEGER REFERENCES customers, source TEXT NOT NULL, state TEXT NOT NULL, expires_at TEXT,
  CHECK(percent_bps IS NULL OR percent_bps BETWEEN 0 AND 10000)
);
CREATE TABLE cart_coupons (
  cart_id INTEGER REFERENCES carts, coupon_id INTEGER REFERENCES coupons, position INTEGER NOT NULL,
  PRIMARY KEY(cart_id,coupon_id)
) WITHOUT ROWID;
CREATE TABLE workshops (
  id INTEGER PRIMARY KEY, title TEXT NOT NULL, state TEXT NOT NULL, description TEXT,
  settings_json TEXT NOT NULL, ticket_product_id INTEGER REFERENCES products
);
CREATE TABLE workshop_slots (
  id INTEGER PRIMARY KEY, workshop_id INTEGER NOT NULL REFERENCES workshops, slot_key TEXT NOT NULL,
  starts_at TEXT NOT NULL, timezone TEXT NOT NULL, capacity INTEGER NOT NULL CHECK(capacity>=0),
  price_minor INTEGER NOT NULL, seats_per_ticket INTEGER NOT NULL CHECK(seats_per_ticket>0),
  UNIQUE(workshop_id,slot_key)
);
CREATE TABLE cart_lines (
  id INTEGER PRIMARY KEY, cart_id INTEGER NOT NULL REFERENCES carts, line_key TEXT NOT NULL,
  variant_id INTEGER REFERENCES variants, slot_id INTEGER REFERENCES workshop_slots,
  quantity INTEGER NOT NULL CHECK(quantity>0), unit_minor INTEGER NOT NULL, selection_json TEXT,
  UNIQUE(cart_id,line_key), CHECK(variant_id IS NOT NULL OR slot_id IS NOT NULL)
);
CREATE TABLE quotes (
  id INTEGER PRIMARY KEY, cart_id INTEGER NOT NULL REFERENCES carts, cart_version INTEGER NOT NULL,
  rate_id INTEGER REFERENCES shipping_rates, destination_key TEXT, snapshot_json TEXT NOT NULL,
  total_minor INTEGER NOT NULL, currency TEXT NOT NULL, expires_at TEXT NOT NULL
);
CREATE TABLE orders (
  id INTEGER PRIMARY KEY, public_ref TEXT NOT NULL UNIQUE, cart_id INTEGER REFERENCES carts,
  customer_id INTEGER REFERENCES customers, staff_id INTEGER REFERENCES users, channel TEXT NOT NULL,
  origin TEXT, assisted INTEGER NOT NULL DEFAULT 0, request_scope TEXT, request_key TEXT,
  status TEXT NOT NULL, payment_state TEXT NOT NULL, currency TEXT NOT NULL, subtotal_minor INTEGER NOT NULL,
  discount_minor INTEGER NOT NULL, tax_minor INTEGER NOT NULL, shipping_minor INTEGER NOT NULL,
  fees_minor INTEGER NOT NULL, total_minor INTEGER NOT NULL, created_at TEXT NOT NULL, paid_at TEXT,
  completed_at TEXT, archived_at TEXT, archive_bucket TEXT, version INTEGER NOT NULL DEFAULT 1,
  UNIQUE(request_scope,request_key), CHECK((request_scope IS NULL) = (request_key IS NULL))
);
CREATE INDEX orders_by_customer ON orders(customer_id,created_at);
CREATE INDEX fulfillment_queue ON orders(status,archived_at,created_at);
CREATE TABLE order_addresses (
  order_id INTEGER REFERENCES orders, kind TEXT NOT NULL, contact_cipher BLOB NOT NULL,
  state_code TEXT, city_code TEXT, city_label TEXT, PRIMARY KEY(order_id,kind)
) WITHOUT ROWID;
CREATE TABLE order_lines (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, kind TEXT NOT NULL,
  variant_id INTEGER REFERENCES variants, slot_id INTEGER REFERENCES workshop_slots, title TEXT NOT NULL,
  sku TEXT, snapshot_json TEXT NOT NULL, quantity INTEGER NOT NULL CHECK(quantity>0),
  gross_minor INTEGER NOT NULL, discount_minor INTEGER NOT NULL, tax_minor INTEGER NOT NULL,
  net_minor INTEGER NOT NULL, packed_by INTEGER REFERENCES users, packed_at TEXT
);
CREATE INDEX lines_by_order ON order_lines(order_id);
CREATE TABLE order_history (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, actor_id INTEGER REFERENCES users,
  event TEXT NOT NULL, old_state TEXT, new_state TEXT, note_cipher BLOB, recorded_at TEXT NOT NULL
);
CREATE TABLE coupon_uses (
  id INTEGER PRIMARY KEY, coupon_id INTEGER REFERENCES coupons, order_id INTEGER REFERENCES orders,
  cart_id INTEGER REFERENCES carts, subject_key TEXT, code_snapshot TEXT NOT NULL, amount_minor INTEGER NOT NULL,
  state TEXT NOT NULL, expires_at TEXT, UNIQUE(order_id,code_snapshot)
);
CREATE TABLE payment_attempts (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, provider TEXT NOT NULL,
  environment TEXT NOT NULL, transaction_ref TEXT, reference TEXT NOT NULL, status TEXT NOT NULL,
  amount_minor INTEGER NOT NULL CHECK(amount_minor>=0), currency TEXT NOT NULL, verified_at TEXT,
  review_reason TEXT, UNIQUE(provider,environment,transaction_ref)
);
CREATE TABLE payments (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, attempt_id INTEGER UNIQUE REFERENCES payment_attempts,
  part TEXT NOT NULL, method TEXT NOT NULL, amount_minor INTEGER NOT NULL CHECK(amount_minor>=0),
  accepted_at TEXT NOT NULL, actor_id INTEGER REFERENCES users, comment_cipher BLOB, event_key TEXT NOT NULL UNIQUE
);
CREATE UNIQUE INDEX one_final ON payments(order_id) WHERE part='final';
CREATE TABLE payment_lines (
  payment_id INTEGER REFERENCES payments, line_id INTEGER REFERENCES order_lines, amount_minor INTEGER NOT NULL CHECK(amount_minor>=0),
  PRIMARY KEY(payment_id,line_id)
) WITHOUT ROWID;
CREATE TABLE refunds (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, payment_id INTEGER REFERENCES payments,
  event_key TEXT NOT NULL UNIQUE, amount_minor INTEGER NOT NULL CHECK(amount_minor>=0), reason TEXT, occurred_at TEXT NOT NULL
);
CREATE TABLE refund_lines (
  refund_id INTEGER REFERENCES refunds, line_id INTEGER REFERENCES order_lines, quantity INTEGER NOT NULL,
  amount_minor INTEGER NOT NULL, restock INTEGER NOT NULL, PRIMARY KEY(refund_id,line_id)
) WITHOUT ROWID;
CREATE TABLE shipments (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, method TEXT NOT NULL, carrier TEXT,
  tracking_code TEXT, tracking_url TEXT, dispatch_notes TEXT, hold_reason TEXT, shipped_at TEXT, delivered_at TEXT,
  evidence TEXT, case_open INTEGER NOT NULL DEFAULT 0, revision INTEGER NOT NULL DEFAULT 1
);

-- Inventario y compromisos
CREATE TABLE locations (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL);
CREATE TABLE stock_balances (
  variant_id INTEGER REFERENCES variants, location_id INTEGER REFERENCES locations,
  on_hand INTEGER NOT NULL, reserved INTEGER NOT NULL DEFAULT 0, revision INTEGER NOT NULL,
  PRIMARY KEY(variant_id,location_id), CHECK(on_hand>=reserved AND reserved>=0)
) WITHOUT ROWID;
CREATE TABLE allocations (
  id INTEGER PRIMARY KEY, line_id INTEGER NOT NULL REFERENCES order_lines, cycle TEXT NOT NULL,
  variant_id INTEGER NOT NULL, location_id INTEGER NOT NULL, quantity INTEGER NOT NULL CHECK(quantity>0),
  state TEXT NOT NULL, expires_at TEXT, restored INTEGER NOT NULL DEFAULT 0 CHECK(restored BETWEEN 0 AND quantity),
  FOREIGN KEY(variant_id,location_id) REFERENCES stock_balances, UNIQUE(line_id,cycle,location_id)
);
CREATE INDEX due_allocations ON allocations(state,expires_at);
CREATE TABLE stock_movements (
  id INTEGER PRIMARY KEY, variant_id INTEGER NOT NULL, location_id INTEGER NOT NULL, allocation_id INTEGER REFERENCES allocations,
  event_key TEXT NOT NULL UNIQUE, delta_hand INTEGER NOT NULL, delta_reserved INTEGER NOT NULL, reason TEXT NOT NULL,
  actor_id INTEGER REFERENCES users, occurred_at TEXT NOT NULL, FOREIGN KEY(variant_id,location_id) REFERENCES stock_balances
);
CREATE TABLE backorders (
  line_id INTEGER PRIMARY KEY REFERENCES order_lines, units INTEGER NOT NULL CHECK(units>0),
  state TEXT NOT NULL, promised_at TEXT
);
CREATE TABLE bookings (
  id INTEGER PRIMARY KEY, slot_id INTEGER NOT NULL REFERENCES workshop_slots, order_id INTEGER REFERENCES orders,
  customer_id INTEGER REFERENCES customers, contact_cipher BLOB, contact_key TEXT NOT NULL, seats INTEGER NOT NULL,
  amount_minor INTEGER NOT NULL, status TEXT NOT NULL, hold_until TEXT, mail_state_json TEXT, created_at TEXT NOT NULL,
  UNIQUE(slot_id,order_id), CHECK(seats>=0)
);
CREATE INDEX occupied_seats ON bookings(slot_id,status,hold_until);
CREATE TABLE workshop_waitlist (
  id INTEGER PRIMARY KEY, workshop_id INTEGER NOT NULL REFERENCES workshops, contact_key TEXT NOT NULL,
  contact_cipher BLOB, state TEXT NOT NULL, notified_at TEXT, UNIQUE(workshop_id,contact_key)
);

-- Fidelización, relación y comunicaciones
CREATE TABLE wallets (
  id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL UNIQUE REFERENCES customers, balance INTEGER NOT NULL, version INTEGER NOT NULL
);
CREATE TABLE points_entries (
  id INTEGER PRIMARY KEY, wallet_id INTEGER NOT NULL REFERENCES wallets, delta INTEGER NOT NULL,
  balance_after INTEGER NOT NULL, event_key TEXT NOT NULL UNIQUE, reason TEXT NOT NULL,
  order_id INTEGER REFERENCES orders, refund_id INTEGER REFERENCES refunds, actor_id INTEGER REFERENCES users,
  details_json TEXT, created_at TEXT NOT NULL
);
CREATE TABLE reward_tiers (points INTEGER PRIMARY KEY, amount_minor INTEGER NOT NULL, active INTEGER NOT NULL);
CREATE TABLE redemptions (
  id INTEGER PRIMARY KEY, wallet_id INTEGER NOT NULL REFERENCES wallets, request_key TEXT NOT NULL,
  entry_id INTEGER NOT NULL UNIQUE REFERENCES points_entries, coupon_id INTEGER NOT NULL UNIQUE REFERENCES coupons,
  points INTEGER NOT NULL, amount_minor INTEGER NOT NULL, UNIQUE(wallet_id,request_key)
);
CREATE TABLE contacts (
  id INTEGER PRIMARY KEY, subject_key TEXT NOT NULL UNIQUE, customer_id INTEGER REFERENCES customers,
  contact_cipher BLOB, erased_at TEXT
);
CREATE TABLE submissions (
  id INTEGER PRIMARY KEY, contact_id INTEGER REFERENCES contacts, kind TEXT NOT NULL, state TEXT NOT NULL,
  body_cipher BLOB, consent_id INTEGER REFERENCES consents, submitted_at TEXT NOT NULL, erase_after TEXT
);
CREATE TABLE subscriptions (
  contact_id INTEGER REFERENCES contacts, topic TEXT NOT NULL, consent_id INTEGER REFERENCES consents,
  state TEXT NOT NULL, changed_at TEXT NOT NULL, PRIMARY KEY(contact_id,topic)
) WITHOUT ROWID;
CREATE TABLE crm_notes (
  id INTEGER PRIMARY KEY, contact_id INTEGER NOT NULL REFERENCES contacts, actor_id INTEGER REFERENCES users,
  body_cipher BLOB NOT NULL, created_at TEXT NOT NULL
);
CREATE TABLE quiz_runs (
  id INTEGER PRIMARY KEY, contact_id INTEGER REFERENCES contacts, mode TEXT NOT NULL, state TEXT NOT NULL,
  experiment TEXT, image_id INTEGER REFERENCES assets, share_digest TEXT, answers_cipher BLOB,
  result_cipher BLOB, usage_json TEXT, fallback TEXT, created_at TEXT NOT NULL, expires_at TEXT NOT NULL
);
CREATE TABLE quiz_events (
  id INTEGER PRIMARY KEY, run_id INTEGER REFERENCES quiz_runs, event TEXT NOT NULL,
  attributes_json TEXT, occurred_at TEXT NOT NULL
);
CREATE TABLE cart_recoveries (
  id INTEGER PRIMARY KEY, contact_id INTEGER REFERENCES contacts, cart_id INTEGER REFERENCES carts,
  digest TEXT UNIQUE, snapshot_json TEXT NOT NULL, due_at TEXT NOT NULL, expires_at TEXT NOT NULL,
  state TEXT NOT NULL, recovered_order_id INTEGER REFERENCES orders
);
CREATE TABLE followups (
  id INTEGER PRIMARY KEY, contact_id INTEGER NOT NULL REFERENCES contacts, last_order_id INTEGER REFERENCES orders,
  kind TEXT NOT NULL, period_key TEXT NOT NULL, due_at TEXT NOT NULL, retry_at TEXT, sent_at TEXT,
  state TEXT NOT NULL, coupon_id INTEGER REFERENCES coupons, UNIQUE(contact_id,kind,period_key)
);
CREATE TABLE notification_deliveries (
  id INTEGER PRIMARY KEY, event_key TEXT NOT NULL UNIQUE, channel TEXT NOT NULL, recipient_key TEXT NOT NULL,
  template TEXT NOT NULL, template_version TEXT NOT NULL, ref_kind TEXT, ref_id TEXT, state TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0, provider_ref TEXT, sent_at TEXT, last_error_code TEXT
);
CREATE TABLE sale_backups (
  id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders, sale_uuid TEXT NOT NULL, fingerprint TEXT NOT NULL,
  object_ref TEXT NOT NULL, key_version TEXT NOT NULL, state TEXT NOT NULL, attempts INTEGER NOT NULL, created_at TEXT NOT NULL,
  UNIQUE(sale_uuid,fingerprint)
);
CREATE TABLE marketing_events (
  id INTEGER PRIMARY KEY, provider TEXT NOT NULL, event_key TEXT NOT NULL, order_id INTEGER REFERENCES orders,
  consent_id INTEGER REFERENCES consents, state TEXT NOT NULL, payload_ref TEXT, delivered_at TEXT, UNIQUE(provider,event_key)
);
CREATE TABLE report_snapshots (
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, cutoff_at TEXT NOT NULL, timezone TEXT NOT NULL, version TEXT NOT NULL,
  public_metrics_json TEXT, restricted_ref TEXT, state TEXT NOT NULL, UNIQUE(name,cutoff_at,version)
);
CREATE TABLE business_inputs (
  id INTEGER PRIMARY KEY, kind TEXT NOT NULL, reference TEXT NOT NULL, valid_from TEXT NOT NULL,
  data_json TEXT NOT NULL, actor_id INTEGER REFERENCES users, created_at TEXT NOT NULL
);
CREATE TABLE inventory_snapshots (
  observed_at TEXT PRIMARY KEY, recorded_at TEXT NOT NULL, data_ref TEXT NOT NULL
);

-- Procesamiento y auditoría
CREATE TABLE receipts (
  scope TEXT NOT NULL, request_key TEXT NOT NULL, payload_digest TEXT NOT NULL,
  state TEXT NOT NULL, result_ref TEXT, expires_at TEXT, PRIMARY KEY(scope,request_key)
);
CREATE TABLE inbox_events (
  id INTEGER PRIMARY KEY, provider TEXT NOT NULL, environment TEXT NOT NULL, event_key TEXT NOT NULL,
  payload_ref TEXT, state TEXT NOT NULL, received_at TEXT NOT NULL, UNIQUE(provider,environment,event_key)
);
CREATE TABLE outbox_events (
  id INTEGER PRIMARY KEY, event_key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, aggregate_id TEXT NOT NULL,
  revision INTEGER NOT NULL, payload_json TEXT NOT NULL, created_at TEXT NOT NULL, published_at TEXT
);
CREATE TABLE jobs (
  id INTEGER PRIMARY KEY, event_id INTEGER REFERENCES outbox_events, dedupe_key TEXT NOT NULL UNIQUE,
  kind TEXT NOT NULL, due_at TEXT NOT NULL, state TEXT NOT NULL, lease_until TEXT, lease_id TEXT,
  attempts INTEGER NOT NULL DEFAULT 0, last_error_code TEXT
);
CREATE INDEX due_jobs ON jobs(state,due_at,lease_until);
CREATE TABLE audit_log (
  id INTEGER PRIMARY KEY, actor_id INTEGER REFERENCES users, action TEXT NOT NULL, resource TEXT NOT NULL,
  resource_id TEXT NOT NULL, trace_id TEXT NOT NULL, reason TEXT, occurred_at TEXT NOT NULL
);
