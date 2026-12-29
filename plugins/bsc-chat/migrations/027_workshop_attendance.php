<?php
/**
 * Asistencia a talleres y entrega de kit (TAL05): una fila por plaza (pedido, taller y horario).
 *
 * `workshop_attendance` es el índice único de asistencia: la clave primaria decide el duplicado aunque dos pantallas o dos procesos
 * marquen a la vez. Guarda cuántas personas llegaron, quién del personal lo marcó y cuándo (segundos Unix UTC). No guarda nombre,
 * correo ni teléfono: el pedido es la única referencia a la persona. `erased_at` lo pone el borrador de privacidad; la fila se conserva
 * como clave de deduplicación para que un código ya usado no vuelva a registrar ni a entregar.
 *
 * `workshop_kit_delivery` es la entrega del kit de esa plaza. `state` es `delivered` o `reverted`; una corrección devuelve el inventario con
 * la instantánea de `items` (JSON con producto, variación, cantidad y si el inventario era gestionado) y deja volver a entregar
 * (`times` cuenta las entregas). Guarda quién entregó y quién corrigió, y cuándo.
 *
 * Aditiva e idempotente: solo crea tablas nuevas (CREATE TABLE IF NOT EXISTS), sin claves foráneas ni borrados. Apagar la bandera no toca
 * ningún dato.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'workshop_attendance'   => 'CREATE TABLE {prefix}bsc_chat_workshop_attendance (
  order_id BIGINT UNSIGNED NOT NULL,
  workshop_id BIGINT UNSIGNED NOT NULL,
  slot_key VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  present SMALLINT UNSIGNED NOT NULL,
  staff_id BIGINT UNSIGNED NOT NULL,
  marked_at BIGINT UNSIGNED NOT NULL,
  erased_at BIGINT UNSIGNED NULL,
  PRIMARY KEY (order_id,workshop_id,slot_key),
  KEY by_session (workshop_id,slot_key)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'workshop_kit_delivery' => 'CREATE TABLE {prefix}bsc_chat_workshop_kit_delivery (
  order_id BIGINT UNSIGNED NOT NULL,
  workshop_id BIGINT UNSIGNED NOT NULL,
  slot_key VARCHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  present SMALLINT UNSIGNED NOT NULL,
  times SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  kit_print CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  items MEDIUMTEXT NOT NULL,
  delivered_by BIGINT UNSIGNED NOT NULL,
  delivered_at BIGINT UNSIGNED NOT NULL,
  reverted_by BIGINT UNSIGNED NULL,
  reverted_at BIGINT UNSIGNED NULL,
  erased_at BIGINT UNSIGNED NULL,
  PRIMARY KEY (order_id,workshop_id,slot_key),
  KEY by_session (workshop_id,slot_key)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
