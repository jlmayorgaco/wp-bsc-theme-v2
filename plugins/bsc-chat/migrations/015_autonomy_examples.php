<?php
/**
 * Ejemplos de autonomía (ADM19): las sugerencias que una asesora aceptó, ya redactadas, para revisarlas antes de subir un nivel.
 *
 * Cada fila es una sugerencia aceptada (`suggestion_id` es el mismo hash de `autonomy_outcomes`, así que repetirla no
 * duplica). `body` solo se escribe con el texto que devuelve `ContextMinimizer::minimize()`: teléfonos, correos,
 * enlaces, direcciones, números y nombres anunciados ya van sustituidos por marcas. Nunca guarda texto sin redactar.
 * Solo se conservan los tres más recientes por intención y canal. La fila no guarda hilo, identidad ni cuenta, de modo
 * que no hay nada que exportar ni borrar por titular. No hay claves foráneas ni borrados al desactivar el módulo.
 * La instalación es idempotente (CREATE TABLE IF NOT EXISTS).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'autonomy_examples' => 'CREATE TABLE {prefix}bsc_chat_autonomy_examples (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  suggestion_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  outcome VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  body VARCHAR(300) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY once_per_suggestion (suggestion_id),
  KEY by_scope (intent,channel,id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
