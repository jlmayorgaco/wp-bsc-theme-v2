<?php
/**
 * Niveles de autonomía por intención y canal, su historial y los desenlaces de las sugerencias.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'autonomy_levels'   => 'CREATE TABLE {prefix}bsc_chat_autonomy_levels (
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  changed_by BIGINT UNSIGNED NOT NULL,
  changed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (intent,channel)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'autonomy_changes'  => 'CREATE TABLE {prefix}bsc_chat_autonomy_changes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  from_level VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  to_level VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  changed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  KEY by_scope (intent,channel,changed_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'autonomy_outcomes' => 'CREATE TABLE {prefix}bsc_chat_autonomy_outcomes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  suggestion_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  outcome VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL,
  decided_at DATETIME(6) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY once_per_suggestion (suggestion_id),
  KEY by_scope (intent,channel,outcome,decided_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
