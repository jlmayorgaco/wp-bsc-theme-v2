<?php
/**
 * Base de conocimiento con fuente (IA13): entradas aprobadas y preguntas sin respuesta agrupadas.
 *
 * `knowledge_entries` guarda tema, título, texto plano, fuente, estado, vigencia (días completos de
 * America/Bogota guardados como segundos Unix UTC, cero sin límite) y una versión que protege contra
 * ediciones simultáneas. `knowledge_gaps` guarda una fila por grupo de preguntas parecidas: la huella de las
 * palabras, un ejemplo ya redactado (sin correo, teléfono, nombre ni dirección), el tema probable y un
 * contador. `knowledge_teams` es el contador de entradas por equipo: su fila se bloquea al dar de alta, así que el
 * tope de entradas es atómico con procesos concurrentes. No hay claves foráneas ni borrados: desactivar el módulo no toca ningún dato.
 *
 * Instalar con Schema::migrate() es idempotente (CREATE TABLE IF NOT EXISTS) y no depende del orden de los
 * números: una base con 008 a 012 ya instaladas recibe estas tablas en la siguiente migración.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'knowledge_entries' => 'CREATE TABLE {prefix}bsc_chat_knowledge_entries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  team_id BIGINT UNSIGNED NOT NULL,
  topic VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title VARCHAR(160) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  source VARCHAR(240) NOT NULL,
  status VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  valid_from BIGINT UNSIGNED NOT NULL DEFAULT 0,
  valid_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY by_team (team_id,status,topic,id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'knowledge_teams'   => 'CREATE TABLE {prefix}bsc_chat_knowledge_teams (
  team_id BIGINT UNSIGNED NOT NULL,
  entries BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (team_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'knowledge_gaps'    => 'CREATE TABLE {prefix}bsc_chat_knowledge_gaps (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  team_id BIGINT UNSIGNED NOT NULL,
  gap_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  sample VARCHAR(240) NOT NULL,
  topic VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  hits BIGINT UNSIGNED NOT NULL DEFAULT 1,
  state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  entry_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  first_seen BIGINT UNSIGNED NOT NULL,
  last_seen BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY by_key (team_id,gap_key),
  KEY by_state (team_id,state,hits)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
