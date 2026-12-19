<?php
/**
 * Canal web (WEB01): sesiones firmadas de la visitante, respuestas pendientes de lectura y contadores de tasa.
 *
 * Ninguna tabla guarda la IP ni el texto de la visitante en claro. `web_sessions` conserva el identificador
 * aleatorio de la sesión, su generación (la rotación la incrementa y deja una gracia en `prev_until`), el
 * y el contador de respuestas. `web_outbox` guarda cada respuesta cifrada con una secuencia
 * propia de la sesión. `web_rate` cuenta por ventana fija y solo contiene una huella con clave del sujeto.
 * Las horas son segundos Unix UTC. No se borra nada al desactivar el módulo; la retención la aplica VisitorSession::purge(), que se invoca desde cron.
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
	'web_sessions' => 'CREATE TABLE {prefix}bsc_chat_web_sessions (
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  gen BIGINT UNSIGNED NOT NULL DEFAULT 1,
  prev_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
  rotated_at BIGINT UNSIGNED NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  revoked TINYINT UNSIGNED NOT NULL DEFAULT 0,
  out_seq BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (sid),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'web_outbox'   => 'CREATE TABLE {prefix}bsc_chat_web_outbox (
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  seq BIGINT UNSIGNED NOT NULL,
  body_cipher MEDIUMBLOB NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (sid,seq)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'web_rate'     => 'CREATE TABLE {prefix}bsc_chat_web_rate (
  bucket BINARY(32) NOT NULL,
  window_start BIGINT UNSIGNED NOT NULL,
  hits BIGINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket),
  KEY by_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
