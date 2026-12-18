<?php
/**
 * Suscripciones cifradas a reposición de una variante concreta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'restock' => 'CREATE TABLE {prefix}bsc_chat_restock (
account_id BIGINT UNSIGNED NOT NULL,
  team_id BIGINT UNSIGNED NOT NULL,
  channel VARCHAR(16) NOT NULL,
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  payload MEDIUMBLOB NOT NULL,
  PRIMARY KEY (account_id,team_id,channel,id),
  KEY product_lookup (product_id),
  KEY identity_lookup (identity_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
