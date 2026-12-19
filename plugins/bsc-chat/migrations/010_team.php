<?php
/**
 * Equipo: horarios por persona, ajustes de reparto y avisos de espera larga.
 *
 * Los horarios y ajustes se reemplazan por clave (equipo y persona, o equipo) y nunca se borran al
 * desactivar el módulo. Un aviso de espera se registra una sola vez por hilo y por inicio de espera: la
 * clave primaria hace que gane una sola ejecución concurrente y que una espera nueva del mismo chat pueda
 * avisar de nuevo. Las horas son segundos Unix UTC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'team_shifts'   => 'CREATE TABLE {prefix}bsc_chat_team_shifts (
  team_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  timezone VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  available TINYINT UNSIGNED NOT NULL DEFAULT 1,
  windows VARCHAR(600) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (team_id,user_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'team_settings' => 'CREATE TABLE {prefix}bsc_chat_team_settings (
  team_id BIGINT UNSIGNED NOT NULL,
  auto_assign TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_wait BIGINT UNSIGNED NOT NULL DEFAULT 900,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (team_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'team_alerts'   => 'CREATE TABLE {prefix}bsc_chat_team_alerts (
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  waiting_since BIGINT UNSIGNED NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  alerted_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (thread_id,waiting_since),
  KEY by_team (team_id,alerted_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
