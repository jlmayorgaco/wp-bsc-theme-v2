<?php
/**
 * Posventa conectada (CON04): solicitudes de cambio de dirección, vínculos entre hilos, intentos de canje y encargos.
 *
 * - `address_requests` (NEG03): una solicitud por pedido (`order_fp`, huella con clave). La dirección vive en `cipher`, cifrada con
 *   el identificador de la fila como contexto; `address_fp` solo sirve para reconocer una repetición. Vence a los 30 días.
 * - `thread_links` (CX04): vínculo entre dos hilos de una misma persona, con los extremos en orden canónico. Solo referencias:
 *   ni teléfono, ni correo, ni nombre, ni mensajes. Un vínculo deshecho se conserva con `revoked_at` para que nada lo reviva.
 * - `link_attempts` (CX04): intentos de canje por remitente (huella con clave) para el tope de fuerza bruta.
 * - `special_orders` (NEG06): encargos de productos que no están en el catálogo, con nombre y teléfono cifrados en `cipher`.
 *
 * No hay claves foráneas ni borrados: apagar el módulo no toca ningún dato. La instalación es idempotente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'address_requests' => 'CREATE TABLE {prefix}bsc_chat_address_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_fp BINARY(32) NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  address_fp BINARY(32) NOT NULL,
  cipher MEDIUMBLOB NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_order (order_fp),
  KEY by_thread (thread_id),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'thread_links'     => 'CREATE TABLE {prefix}bsc_chat_thread_links (
  id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_a CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel_a VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_b CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel_b VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  proof VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  linked_at BIGINT UNSIGNED NOT NULL,
  revoked_at BIGINT UNSIGNED NULL,
  revoked_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_pair (thread_a,thread_b),
  KEY by_b (thread_b),
  KEY by_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'link_attempts'    => 'CREATE TABLE {prefix}bsc_chat_link_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sender_fp BINARY(32) NOT NULL,
  at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY by_sender (sender_fp,at),
  KEY by_time (at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'special_orders'   => 'CREATE TABLE {prefix}bsc_chat_special_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  order_fp BINARY(32) NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  phone_fp BINARY(32) NULL,
  cipher MEDIUMBLOB NOT NULL,
  product_ref BIGINT UNSIGNED NULL,
  quantity TINYINT UNSIGNED NOT NULL,
  deposit_cents BIGINT UNSIGNED NULL,
  consent_version VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_order (order_fp),
  KEY by_thread (thread_id),
  KEY by_customer (customer_id),
  KEY by_phone (phone_fp),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
