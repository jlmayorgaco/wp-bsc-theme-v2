<?php
/**
 * Ajustes de las automatizaciones de seguimiento (ADM08, OPS05).
 *
 * Una fila por equipo, cuenta y canal, con una versión para no pisar un cambio ajeno y el estado de las once automatizaciones
 * en `items_json` (interruptor, espera y nombre de plantilla; ningún dato de personas). Vive fuera de `configs` porque
 * `UpdateRules` reescribe ese JSON con solo sus cinco claves y borraría las automatizaciones. Sin fila, todas están apagadas.
 *
 * Es aditiva: no hay claves foráneas ni borrados, y apagar el módulo no toca ningún dato. La instalación es idempotente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'automation_settings' => 'CREATE TABLE {prefix}bsc_chat_automation_settings (
  team_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  items_json MEDIUMTEXT NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (team_id,account_id,channel)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
