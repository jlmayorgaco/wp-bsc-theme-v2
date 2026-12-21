<?php
/**
 * Continuidad Web a WhatsApp (WEB04 y CAN04): contactos dejados fuera de horario y códigos de traspaso.
 *
 * `web_contacts` guarda el teléfono y el nombre cifrados (el contexto es el identificador de la fila); la búsqueda es por huella con
 * clave. Dos claves únicas, una por sesión y otra por teléfono, deciden las repeticiones aunque lleguen por dos conexiones. La
 * finalidad guardada es siempre de servicio y `verified` nace en cero: el teléfono lo escribió la visitante.
 *
 * `web_handoff` guarda la huella con clave del código de un solo uso (nunca el código), la sesión a la que apunta, su vencimiento, el
 * momento en que se gastó y, aparte y cifrado, el resumen mínimo del traspaso (asunto y líneas de la bolsa), que se entrega una sola vez.
 *
 * `key_fp` y `replay_cipher` guardan, cifrada, la respuesta del último intento con su clave de idempotencia: repetir la clave devuelve el mismo
 * enlace sin emitir otro código.
 *
 * Aditiva e idempotente: solo crea tablas nuevas (CREATE TABLE IF NOT EXISTS). Las horas son segundos Unix UTC. La retención la aplican
 * `LeaveContact::purge()` y `ContinueOnWhatsApp::purge()` desde cron.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'web_contacts' => 'CREATE TABLE {prefix}bsc_chat_web_contacts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  phone_fp BINARY(32) NOT NULL,
  contact_cipher MEDIUMBLOB NOT NULL,
  preference VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purpose VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified TINYINT UNSIGNED NOT NULL DEFAULT 0,
  consent_version VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  consent_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_session (sid),
  UNIQUE KEY one_per_phone (phone_fp),
  KEY by_thread (thread_id),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'web_handoff'  => 'CREATE TABLE {prefix}bsc_chat_web_handoff (
  code_fp BINARY(32) NOT NULL,
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  used_at BIGINT UNSIGNED NULL,
  summary_cipher MEDIUMBLOB NULL,
  key_fp BINARY(32) NULL,
  replay_cipher MEDIUMBLOB NULL,
  PRIMARY KEY (code_fp),
  KEY by_session (sid),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
