<?php
/**
 * Guías de venta por tipo de pregunta (ADM18): un borrador por equipo e intención y las versiones publicadas.
 *
 * `playbook_drafts` guarda la guía en edición: `content` es el JSON de `Playbook::to_array()` (casillas, IDs de término y
 * texto libre acotado). Su `version` protege contra dos personas editando a la vez y su fila
 * es el bloqueo que serializa guardar, publicar y despublicar. `playbook_versions` guarda cada publicación con un
 * número que nunca se reutiliza. La guía vigente es la de mayor número sin retirar: despublicar retira la vigente
 * (`retired_at` distinto de cero) y vuelve la anterior. No hay claves foráneas ni borrados: desactivar el módulo no
 * toca ningún dato. La instalación es idempotente (CREATE TABLE IF NOT EXISTS).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'playbook_drafts'   => 'CREATE TABLE {prefix}bsc_chat_playbook_drafts (
  team_id BIGINT UNSIGNED NOT NULL,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  content MEDIUMTEXT NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (team_id,intent)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'playbook_versions' => 'CREATE TABLE {prefix}bsc_chat_playbook_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  team_id BIGINT UNSIGNED NOT NULL,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  number BIGINT UNSIGNED NOT NULL,
  content MEDIUMTEXT NOT NULL,
  published_by BIGINT UNSIGNED NOT NULL,
  published_at BIGINT UNSIGNED NOT NULL,
  retired_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  retired_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY by_number (team_id,intent,number),
  KEY live (team_id,intent,retired_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
