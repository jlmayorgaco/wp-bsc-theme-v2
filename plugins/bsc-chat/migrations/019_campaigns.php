<?php
/**
 * Campañas programables (MKT01): la campaña y su audiencia congelada.
 *
 * - `campaigns`: una fila por campaña, con su segmento (`segment_json`, solo parámetros: tipo, producto o categoría y días),
 *   el texto aprobado, el instante de salida (UTC, segundos), el estado y una versión para no pisar un cambio ajeno. No guarda
 *   nombres, teléfonos ni correos.
 * - `campaign_members`: una fila por persona de la audiencia (`identity_id` seudónimo y el hilo; nunca el contacto), con su
 *   estado, el motivo si se la dejó fuera y el trabajo de la agenda de OUT02 que la contactará. Una persona aparece una sola
 *   vez por campaña (`one_per_person`).
 *
 * No hay claves foráneas ni borrados: apagar el módulo no toca ningún dato. La instalación es idempotente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'campaigns'        => 'CREATE TABLE {prefix}bsc_chat_campaigns (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(80) NOT NULL,
  state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  segment_json VARCHAR(512) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  send_at BIGINT UNSIGNED NOT NULL,
  built_at BIGINT UNSIGNED NULL,
  audience_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY by_team_state (team_id,state,send_at),
  KEY by_created (team_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'campaign_members' => 'CREATE TABLE {prefix}bsc_chat_campaign_members (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  campaign_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
  job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_person (campaign_id,identity_id),
  KEY by_state (campaign_id,state),
  KEY by_identity (identity_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
