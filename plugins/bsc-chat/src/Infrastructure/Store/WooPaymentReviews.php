<?php
/**
 * Pagos por revisar en los metadatos del pedido de WooCommerce.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Ports\PaymentReviews;
use InvalidArgumentException;
use RuntimeException;

/**
 * El motivo vive en `_bsc_chat_payment_review` (lista de motivos separada por `|`) y cada motivo nuevo deja una nota privada sin
 * datos de la clienta. El contador consulta los pedidos que tienen la marca, así que sobrevive a cualquier reinicio.
 */
final class WooPaymentReviews implements PaymentReviews {
	public const META = '_bsc_chat_payment_review';

	/**
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 * @throws InvalidArgumentException Si el motivo no tiene el formato cerrado.
	 * @throws RuntimeException Si el pedido no se puede guardar.
	 */
	public function record( int $order_id, string $reason ): void {
		if ( 1 !== preg_match( '/^[a-z_]{1,48}$/D', $reason ) || $order_id < 1 ) {
			throw new InvalidArgumentException( 'invalid_review' );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! is_object( $order ) ) {
			return;
		}
		$order->read_meta_data( true );
		$set = array_filter( explode( '|', (string) $order->get_meta( self::META, true ) ), 'strlen' );
		if ( in_array( $reason, $set, true ) ) {
			return;
		}
		$set[] = $reason;
		sort( $set );
		$order->update_meta_data( self::META, implode( '|', $set ) );
		if ( ! $order->save() ) {
			throw new RuntimeException( 'review_write_failed' );
		}
		$order->add_order_note( 'Chat BSC: pago por revisar (' . $reason . '). Comprueba la transacción en Wompi antes de despachar o devolver.', 0, false );
	}

	/** @param int $order_id Pedido. */
	public function resolve( int $order_id ): void {
		$order = function_exists( 'wc_get_order' ) && $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! is_object( $order ) ) {
			return;
		}
		$order->read_meta_data( true );
		if ( '' === (string) $order->get_meta( self::META, true ) ) {
			return;
		}
		$order->delete_meta_data( self::META );
		if ( ! $order->save() ) {
			throw new RuntimeException( 'review_write_failed' );
		}
		$order->add_order_note( 'Chat BSC: la conciliación ya no retiene este pago.', 0, false );
	}

	/** Pedidos con la marca. */
	public function count(): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$found = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'paginate'   => true,
				'return'     => 'ids',
				'meta_query' => array(
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return is_object( $found ) && isset( $found->total ) ? max( 0, (int) $found->total ) : 0;
	}
}
