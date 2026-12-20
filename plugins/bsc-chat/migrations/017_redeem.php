<?php
/**
 * Canje de enlaces de compra (CON03): quién reclamó cada enlace y cuándo.
 *
 * SALE03 propuso las columnas `redeem_session` y `claimed_at` sobre `bsc_chat_links`, pero `links.session_key` ya lo
 * usa SALE02 para el vínculo de contexto y el esquema solo admite tablas nuevas. Por eso viven en una tabla propia, una
 * fila por enlace reclamado (clave primaria `link_id`):
 *
 * - `redeem_session`: huella de la sesión de tienda que reclamó el enlace (SHA-256, nunca el identificador crudo).
 * - `claimed_at`: instante UTC del reclamo; un reclamo huérfano lo recupera la misma sesión pasados 60 s.
 * - `claim_nonce`: valor aleatorio del reclamo vigente; `complete` y `release` solo actúan con el que escribió su reclamo
 *   (requisito R1 de la revisión de SALE03), de modo que un proceso lento no pisa a quien recuperó el enlace.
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
	'redeem' => 'CREATE TABLE {prefix}bsc_chat_redeem (
  link_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  redeem_session BINARY(32) NOT NULL,
  claim_nonce BINARY(16) NOT NULL,
  claimed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (link_id),
  KEY by_claimed (claimed_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
