<?php
/**
 * Modo sombra (IA19): una fila por respuesta de asesora comparada con la que el asistente habría dado.
 *
 * La tabla guarda solo métricas y códigos cerrados: estado, intención, nivel, motivo, actos de respuesta de cada lado,
 * coincidencias, longitudes y costo. No tiene ninguna columna capaz de guardar un texto (ni de la clienta, ni de la
 * asesora, ni del asistente), de modo que no hay nada que cifrar. La clave primaria (hilo y mensaje de la asesora)
 * hace idempotente cada comparación. La retención es de 30 días (`ShadowStore::RETENTION_DAYS`) y las filas entran en
 * la exportación y el borrado por titular. No hay claves foráneas ni borrados: desactivar el módulo no toca ningún
 * dato. La instalación es idempotente (CREATE TABLE IF NOT EXISTS).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'shadow_runs' => 'CREATE TABLE {prefix}bsc_chat_shadow_runs (
  thread_id VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  advisor_ref VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  period VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  intent VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  level VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  violations VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tools VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  assistant_act VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  advisor_act VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  act_match TINYINT UNSIGNED NOT NULL DEFAULT 0,
  derived_match TINYINT UNSIGNED NOT NULL DEFAULT 0,
  assistant_derived TINYINT UNSIGNED NOT NULL DEFAULT 0,
  advisor_derived TINYINT UNSIGNED NOT NULL DEFAULT 0,
  price_match VARCHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  product_match VARCHAR(14) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  assistant_len SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  advisor_len SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  cost_micro BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (thread_id,advisor_ref),
  KEY by_created (created_at),
  KEY by_period (period)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
