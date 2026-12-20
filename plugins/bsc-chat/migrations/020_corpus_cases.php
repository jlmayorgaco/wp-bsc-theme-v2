<?php
/**
 * Casos del corpus guardados desde el campo de pruebas (ADM06, OPS04).
 *
 * Una fila por caso, con la forma que valida `RunCorpus` (id estable `pg-<16 hex>` derivado del contenido, categoría, canal,
 * ruta esperada y si es crítico). El texto ya pasó por el minimizador de contexto: no guarda teléfonos, correos ni enlaces,
 * ni la respuesta del asistente. `id` es clave primaria, así que guardar dos veces el mismo turno no duplica el caso.
 *
 * Es aditiva: IA21 sigue leyendo el corpus empaquetado hasta que se decida mezclar estas filas (ver OPS04). No hay claves
 * foráneas ni borrados; apagar el módulo no toca ningún dato. La instalación es idempotente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'corpus_cases' => 'CREATE TABLE {prefix}bsc_chat_corpus_cases (
  id VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expect_route VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  critical TINYINT NOT NULL DEFAULT 0,
  body MEDIUMTEXT NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY by_team (team_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
