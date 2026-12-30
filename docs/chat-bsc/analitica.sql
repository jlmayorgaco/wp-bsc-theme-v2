-- BSC. Boceto MySQL para revisión, sin ejecución en el sitio.
-- Reemplazar wp_ por el prefijo real al implementar. Tiempos UTC salvo local_day.
-- Claves opacas. No almacenar textos completos, credenciales, tokens de clic ni identificadores de mensajería.

CREATE TABLE wp_bsc_bi_episodes (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key BINARY(32) NULL,
  channel VARCHAR(12) NOT NULL,
  purpose VARCHAR(20) NOT NULL,
  started_at DATETIME(6) NOT NULL,
  first_useful_at DATETIME(6) NULL,
  first_bot_at DATETIME(6) NULL,
  first_handoff_at DATETIME(6) NULL,
  first_agent_at DATETIME(6) NULL,
  resolved_at DATETIME(6) NULL,
  outcome VARCHAR(32) NULL,
  playbook_version VARCHAR(32) NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_start (thread_id, started_at),
  KEY cohort (purpose, channel, started_at),
  KEY person (subject_key, started_at),
  KEY purge (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wp_bsc_bi_signals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_key BINARY(32) NOT NULL,
  episode_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  channel VARCHAR(12) NOT NULL,
  object_key BINARY(32) NULL,
  parent_key BINARY(32) NULL,
  media_key BINARY(32) NULL,
  order_id BIGINT UNSIGNED NULL,
  kind VARCHAR(40) NOT NULL,
  actor VARCHAR(16) NOT NULL,
  topic VARCHAR(32) NULL,
  label_source VARCHAR(16) NULL,
  product_id BIGINT UNSIGNED NULL,
  variation_id BIGINT UNSIGNED NULL,
  order_item_id BIGINT UNSIGNED NULL,
  units_delta INT NULL,
  item_net_minor BIGINT NULL,
  currency CHAR(3) NULL,
  occurred_at DATETIME(6) NOT NULL,
  received_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY once_per_fact (event_key),
  KEY episode_steps (episode_id, occurred_at),
  KEY period (kind, occurred_at, channel),
  KEY product_period (product_id, variation_id, occurred_at),
  KEY comment_thread (parent_key, occurred_at),
  KEY interaction (object_key, occurred_at),
  KEY order_detail (order_id, order_item_id),
  KEY purge (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wp_bsc_bi_touches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  touch_key BINARY(32) NOT NULL,
  episode_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  session_key BINARY(32) NULL,
  evidence VARCHAR(32) NOT NULL,
  account_id VARCHAR(48) CHARACTER SET ascii NULL,
  ad_id VARCHAR(48) CHARACTER SET ascii NULL,
  campaign_code VARCHAR(80) NULL,
  receipt_ref BINARY(32) NULL,
  occurred_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_touch (touch_key),
  KEY contact_time (episode_id, occurred_at),
  KEY session_time (session_key, occurred_at),
  KEY ad_time (account_id, ad_id, occurred_at),
  KEY purge (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wp_bsc_bi_order_credit (
  order_id BIGINT UNSIGNED NOT NULL,
  model_version VARCHAR(24) NOT NULL,
  episode_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  touch_id BIGINT UNSIGNED NULL,
  evidence VARCHAR(32) NOT NULL,
  assigned_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (order_id, model_version),
  KEY source_touch (touch_id, model_version),
  KEY conversion (episode_id, model_version),
  KEY purge (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wp_bsc_bi_movements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  evidence_key BINARY(32) NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(16) NOT NULL,
  amount_minor BIGINT NOT NULL,
  currency CHAR(3) CHARACTER SET ascii NOT NULL,
  effective_at DATETIME(6) NOT NULL,
  received_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY movement_once (evidence_key),
  KEY order_timeline (order_id, effective_at),
  KEY accounting_period (currency, effective_at, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wp_bsc_bi_ad_day (
  account_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
  ad_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
  local_day DATE NOT NULL,
  timezone_name VARCHAR(64) NOT NULL,
  currency CHAR(3) CHARACTER SET ascii NOT NULL,
  adset_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
  campaign_id VARCHAR(48) CHARACTER SET ascii NOT NULL,
  impressions BIGINT UNSIGNED NOT NULL,
  clicks BIGINT UNSIGNED NOT NULL,
  spend_minor BIGINT UNSIGNED NOT NULL,
  synced_at DATETIME(6) NOT NULL,
  PRIMARY KEY (account_id, ad_id, local_day),
  KEY by_campaign (account_id, campaign_id, local_day),
  KEY daily_spend (currency, local_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
