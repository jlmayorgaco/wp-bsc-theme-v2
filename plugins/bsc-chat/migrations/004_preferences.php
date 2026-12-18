<?php
/**
 * Preferencias voluntarias, independientes de la identidad de mensajería.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'prefs' => 'CREATE TABLE {prefix}bsc_chat_prefs (
identity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  profile_cipher MEDIUMBLOB NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (identity_id),
  KEY customer (customer_id,identity_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
