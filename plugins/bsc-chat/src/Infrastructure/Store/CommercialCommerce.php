<?php
/**
 * Lectura de compras e incidencias vigentes para contacto comercial.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use RuntimeException;

/** Consulta WooCommerce mediante CRUD, también con HPOS. */
final class CommercialCommerce {
	private const LIMIT = 500;

	/**
	 * Una lectura incompleta bloquea la reserva.
	 *
	 * @param array<string,mixed> $subject Cuenta y correo ya verificados.
	 * @return array{purchased:bool,issue_open:bool}
	 */
	public function facts( array $subject ): array {
		$user = $subject['user_id'] ?? 0;
		$email = $subject['email'] ?? '';
		$origin = $subject['origin_at'] ?? 0;
		if ( ! is_int( $user ) || $user < 1 || ! is_string( $email ) || '' === $email
			|| ! is_int( $origin ) || $origin < 1 || ! function_exists( 'wc_get_orders' )
			|| ! function_exists( 'wc_get_order_statuses' ) || ! function_exists( 'bsc_analytics_order_is_paid' ) ) {
			throw new RuntimeException( 'commercial_orders_unavailable' );
		}
		$statuses = array_keys( wc_get_order_statuses() );
		if ( array() === $statuses ) {
			throw new RuntimeException( 'commercial_statuses_unavailable' );
		}
		$base = array( 'type' => 'shop_order', 'status' => $statuses, 'limit' => self::LIMIT + 1, 'return' => 'objects' );
		$seen = array();
		$purchased = false;
		$issue = false;
		foreach ( array( array( 'customer_id' => $user ), array( 'billing_email' => $email ) ) as $filter ) {
			$orders = wc_get_orders( $base + $filter );
			if ( ! is_array( $orders ) || count( $orders ) > self::LIMIT ) {
				throw new RuntimeException( 'commercial_orders_incomplete' );
			}
			foreach ( $orders as $order ) {
				if ( ! is_object( $order ) || ! method_exists( $order, 'get_billing_email' ) ) {
					throw new RuntimeException( 'commercial_order_invalid' );
				}
				$id = (int) $order->get_id();
				$owner = (int) $order->get_customer_id();
				$billing = strtolower( trim( (string) $order->get_billing_email() ) );
				if ( $id < 1 || ( $owner > 0 && $owner !== $user ) || ( 0 === $owner && $billing !== $email ) ) {
					throw new RuntimeException( 'commercial_order_identity_ambiguous' );
				}
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$order->read_meta_data( true );
				$issue = $issue || '' !== (string) $order->get_meta( Tracking::CASE_META, true );
				if ( $id !== (int) ( $subject['origin_order_id'] ?? 0 ) && bsc_analytics_order_is_paid( $order ) ) {
					$paid = $order->get_date_paid();
					if ( ! is_object( $paid ) ) {
						throw new RuntimeException( 'commercial_payment_date_missing' );
					}
					$purchased = $purchased || $paid->getTimestamp() > $origin;
				}
			}
		}
		return array( 'purchased' => $purchased, 'issue_open' => $issue );
	}
}
