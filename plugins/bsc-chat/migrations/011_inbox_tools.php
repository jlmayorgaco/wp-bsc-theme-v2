<?php
/**
 * Herramientas de la bandeja: respuestas rápidas por equipo, etiquetas, chats pospuestos y filtros guardados.
 *
 * Un chat pospuesto conserva su fila al volver: `woken_at` y `wake_reason` (`time`, `message` o
 * `manual`) cierran la posposición sin borrar nada, y la actualización condicional a `woken_at IS NULL`
 * hace que gane una sola causa; el cierre por hora exige además el `until_at` leído. La clave es `thread_id`:
 * volver a posponer un hilo ya despertado se hace con `INSERT ... ON DUPLICATE KEY UPDATE` (SQL en Snooze.php).
 * Las horas son segundos Unix UTC.
 *
 * `thread_tags.tag` y `saved_filters.name_key` son claves plegadas (minúsculas, sin tildes): los índices usan la
 * colación del sitio, que ya iguala `cafe` y `café`, y así la regla de Tags coincide con cualquier colación.
 * `thread_tags.label` y `saved_filters.name` guardan el texto visible tal como se escribió («Envío tardío»).
 * `filter_json` mide como máximo 600 bytes (Tags::MAX_FILTER_BYTES).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'quick_replies' => 'CREATE TABLE {prefix}bsc_chat_quick_replies (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  shortcut VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  body VARCHAR(1000) NOT NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_shortcut_per_team (team_id,shortcut)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'thread_tags'   => 'CREATE TABLE {prefix}bsc_chat_thread_tags (
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tag VARCHAR(24) NOT NULL,
  label VARCHAR(24) NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (thread_id,tag),
  KEY by_team_tag (team_id,tag,thread_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'snoozes'       => 'CREATE TABLE {prefix}bsc_chat_snoozes (
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  until_at BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  woken_at BIGINT UNSIGNED NULL,
  wake_reason VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (thread_id),
  KEY hidden_by_team (team_id,woken_at,until_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'saved_filters' => 'CREATE TABLE {prefix}bsc_chat_saved_filters (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  name_key VARCHAR(40) NOT NULL,
  name VARCHAR(40) NOT NULL,
  filter_json VARCHAR(600) NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_name_per_user (team_id,user_id,name_key)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
