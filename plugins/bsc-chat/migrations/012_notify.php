<?php
/**
 * Avisos al equipo (ADM12): preferencias por persona, suscripciones push y reclamos atómicos con caducidad.
 *
 * Las preferencias y suscripciones se reemplazan por clave y nunca se borran al desactivar el módulo.
 * Un reclamo es una fila con clave única. Se toma con `INSERT IGNORE` y, si la fila ya existía, con un `UPDATE`
 * condicional a que haya caducado (`expires_at <= ahora`); de dos conexiones simultáneas gana una sola. Liberar solo
 * borra la fila con la misma caducidad que se reclamó (SQL en NotifyStore.php). Las horas son segundos Unix UTC.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'notify_prefs'  => 'CREATE TABLE {prefix}bsc_chat_notify_prefs (
  user_id BIGINT UNSIGNED NOT NULL,
  enabled TINYINT UNSIGNED NOT NULL DEFAULT 1,
  push TINYINT UNSIGNED NOT NULL DEFAULT 1,
  mail TINYINT UNSIGNED NOT NULL DEFAULT 1,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'notify_subs'   => 'CREATE TABLE {prefix}bsc_chat_notify_subs (
  user_id BIGINT UNSIGNED NOT NULL,
  endpoint_hash BINARY(32) NOT NULL,
  endpoint VARCHAR(1000) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_key VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  auth_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id,endpoint_hash)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'notify_claims' => 'CREATE TABLE {prefix}bsc_chat_notify_claims (
  claim_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (claim_key),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
