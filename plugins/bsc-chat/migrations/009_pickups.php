<?php
/**
 * Apartados de showroom para recoger.
 *
 * Un apartado activo tiene `active` = 1; al cerrarse (liberado, recogido, cancelado o
 * fallido) `active` pasa a NULL. El índice único trata los NULL como distintos: permite el
 * historial y solo un apartado activo por clienta, producto y variante.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'pickups' => 'CREATE TABLE {prefix}bsc_chat_pickups (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  variant_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  quantity SMALLINT UNSIGNED NOT NULL,
  state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  active TINYINT UNSIGNED NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  closed_at BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_active_pickup (customer_id,product_id,variant_key,active),
  KEY due_pickups (active,attempts,expires_at),
  KEY by_customer (customer_id,state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
