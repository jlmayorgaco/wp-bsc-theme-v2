<?php
/**
 * Perfil de piel voluntario (IA18): una fila por clienta verificada, con el contenido cifrado.
 *
 * La fila guarda el estado de la autorización de esta finalidad, la versión de la política que aceptó y un sobre
 * cifrado con el vocabulario cerrado del perfil. Retirar la autorización vacía el sobre y conserva la fila sin
 * contenido para que la versión no retroceda. El módulo no borra esta tabla al desactivarse. El sobre cabe en
 * VARCHAR(1024) incluso con el perfil más largo y la versión de clave más larga (lo comprueba la suite IA18).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'skin_profile' => 'CREATE TABLE {prefix}bsc_chat_skin_profile (
  customer_id BIGINT UNSIGNED NOT NULL,
  state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  policy_version VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_cipher VARCHAR(1024) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  granted_at BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
