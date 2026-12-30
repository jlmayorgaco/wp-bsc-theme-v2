-- Modelo de referencia MySQL 8 para revisión. Sin datos ni tareas de migración.
-- El instalador versionado usa el prefijo y el cotejamiento de la instalación.
-- ID opaco en UUID. Fechas en UTC. Digest HMAC en 32 bytes binarios.
-- Las relaciones, la autorización y los cambios de estado se validan en el dominio.

CREATE TABLE wp_bsc_chat_identities (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) NOT NULL,
  account_key BINARY(32) NOT NULL,
  subject_key BINARY(32) NOT NULL,
  profile_cipher BLOB NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  verified_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY provider_identity (channel,account_key,subject_key),
  KEY customer_lookup (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_threads (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  state VARCHAR(12) NOT NULL,
  owner_id BIGINT UNSIGNED NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  generation BIGINT UNSIGNED NOT NULL DEFAULT 1,
  sequence_no BIGINT UNSIGNED NOT NULL DEFAULT 0,
  reason VARCHAR(64) NULL,
  waiting_since DATETIME(6) NULL,
  last_inbound_at DATETIME(6) NULL,
  last_activity_at DATETIME(6) NOT NULL,
  resolved_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_inbox_thread (identity_id),
  KEY team_queue (team_id,state,waiting_since,id),
  KEY team_recent (team_id,last_activity_at,id),
  KEY owner_recent (owner_id,state,last_activity_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_reads (
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id BIGINT UNSIGNED NOT NULL,
  last_sequence BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (thread_id,agent_id),
  KEY by_agent (agent_id,thread_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_events (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dedupe_key BINARY(32) NOT NULL,
  kind VARCHAR(48) NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  payload_cipher MEDIUMBLOB NULL,
  actor_id BIGINT UNSIGNED NULL,
  body_digest BINARY(32) NULL,
  result_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  state VARCHAR(20) NOT NULL,
  received_at DATETIME(6) NOT NULL,
  occurred_at DATETIME(6) NULL,
  expires_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY event_once (dedupe_key),
  KEY pending (state,received_at),
  KEY retention (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_messages (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sequence_no BIGINT UNSIGNED NOT NULL,
  event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  provider_key BINARY(32) NULL,
  author VARCHAR(16) NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  kind VARCHAR(16) NOT NULL,
  body_cipher MEDIUMBLOB NOT NULL,
  delivery VARCHAR(20) NOT NULL,
  sent_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY timeline (thread_id,sequence_no),
  UNIQUE KEY provider_message (provider_key),
  UNIQUE KEY cause_once (event_id,kind,author),
  KEY retention (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_jobs (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dedupe_key BINARY(32) NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  kind VARCHAR(32) NOT NULL,
  purpose VARCHAR(32) NULL,
  ref_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  generation BIGINT UNSIGNED NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  state VARCHAR(16) NOT NULL,
  due_at DATETIME(6) NOT NULL,
  lease_until DATETIME(6) NULL,
  lease_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_reason VARCHAR(64) NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY job_once (dedupe_key),
  KEY take_due (state,due_at,id),
  KEY expired_lease (state,lease_until),
  KEY cancel_thread (thread_id,purpose,state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_carts (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  active_thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  state VARCHAR(16) NOT NULL,
  currency CHAR(3) NOT NULL,
  subtotal_cents BIGINT UNSIGNED NOT NULL,
  quote_digest BINARY(32) NOT NULL,
  session_key BINARY(32) NULL,
  expires_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY single_active (active_thread_id),
  KEY cart_history (thread_id,updated_at),
  KEY expire (state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_lines (
  cart_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  position_no SMALLINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  variation_id BIGINT UNSIGNED NULL,
  variant_key VARCHAR(160) NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  unit_cents BIGINT UNSIGNED NOT NULL,
  total_cents BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (cart_id,position_no),
  KEY catalog (product_id,variation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_links (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cart_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  cart_version BIGINT UNSIGNED NULL,
  purpose VARCHAR(24) NOT NULL,
  token_digest BINARY(32) NOT NULL,
  secret_cipher BLOB NULL,
  session_key BINARY(32) NULL,
  state VARCHAR(16) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  used_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY single_token (token_digest),
  KEY invalidate_cart (cart_id,state),
  KEY expire (state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_orders (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cart_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  cart_version BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  verified_payment_key BINARY(32) NULL,
  requires_review TINYINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_order (order_id),
  UNIQUE KEY one_checkout (cart_id,cart_version),
  KEY thread_orders (thread_id,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_consents (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purpose VARCHAR(32) NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  decision VARCHAR(12) NOT NULL,
  source VARCHAR(32) NOT NULL,
  policy_version VARCHAR(48) NOT NULL,
  evidence_cipher BLOB NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY consent_log (identity_id,purpose,version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_configs (
  scope_key VARCHAR(96) NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  state VARCHAR(12) NOT NULL,
  active_scope VARCHAR(96) NULL,
  config_json MEDIUMTEXT NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (scope_key,version),
  UNIQUE KEY active_version (active_scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE wp_bsc_chat_changes (
  change_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  team_id BIGINT UNSIGNED NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  entity VARCHAR(32) NOT NULL,
  ref_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  version BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  reason VARCHAR(64) NULL,
  recorded_at DATETIME(6) NOT NULL,
  PRIMARY KEY (change_id),
  KEY delta (team_id,change_id),
  KEY audit_thread (thread_id,change_id),
  KEY retention (recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
