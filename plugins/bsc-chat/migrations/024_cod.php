<?php
/**
 * Confirmación de contraentrega y su reserva de existencias (PAGO02).
 *
 * `cod_confirmations`: una fila por pedido (`asked`, `confirmed`, `review`). `cod_holds`: una fila por pedido con la reserva
 * (`held`, `kept`, `released`); `cart_id` enlaza con el presupuesto del que salió el pedido para reponer una vez al cancelar. Nada
 * guarda datos de la clienta. Es aditivo: revertir es dejar de pasar el libro a `ConfirmCod` y, si se quiere, borrar las dos tablas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) && 'cli' !== PHP_SAPI ) {
	exit;
}

return array(
	'cod_confirmations' => 'CREATE TABLE {prefix}bsc_chat_cod_confirmations (
  order_id BIGINT UNSIGNED NOT NULL,
  state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  origin VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  asked_at BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (order_id),
  KEY by_state (state,asked_at),
  KEY by_thread (thread_id,state)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
	'cod_holds'         => 'CREATE TABLE {prefix}bsc_chat_cod_holds (
  order_id BIGINT UNSIGNED NOT NULL,
  cart_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  until_at BIGINT UNSIGNED NOT NULL,
  updated_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (order_id),
  KEY by_cart (cart_id,state)
) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}',
);
