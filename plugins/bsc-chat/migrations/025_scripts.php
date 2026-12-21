<?php
/**
 * Libro de guiones por etapa de venta (IA27): una fila por equipo con todo el documento.
 *
 * `book` es el JSON de `PromptCatalog` (aprobaciones de fuentes, borradores, versiones publicadas y auditoría acotada, sin
 * datos de personas). `version` protege contra dos personas editando a la vez: todo cambio lee la fila con bloqueo y la
 * escribe con `UPDATE … WHERE version = leída`. Es aditiva: sin claves foráneas ni borrados, y apagar el módulo no toca
 * ningún dato. La instalación es idempotente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'script_books' => 'CREATE TABLE {prefix}bsc_chat_script_books (
  team_id BIGINT UNSIGNED NOT NULL,
  version BIGINT UNSIGNED NOT NULL,
  book MEDIUMTEXT NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (team_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
