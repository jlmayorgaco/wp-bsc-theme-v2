<?php
/** Reserva de cupones mediante el almacén de WooCommerce, sin carrito global. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use Automattic\WooCommerce\Internal\Customers\SearchService;
use RuntimeException;

final class WaCouponReservation {
	public static function supported( $coupon, int $customer ): bool {
		if ( ! $coupon->get_id() || ( $customer < 1 && ( $coupon->get_usage_limit_per_user() || $coupon->get_email_restrictions() ) ) ) {
			return false;
		}
		$store = $coupon->get_data_store();
		$class = $store && method_exists( $store, 'get_current_class_name' ) ? $store->get_current_class_name() : '';
		return ( ! $coupon->get_usage_limit() || method_exists( $class, 'check_and_hold_coupon' ) ) &&
			( ! $coupon->get_usage_limit_per_user() || ( method_exists( $class, 'check_and_hold_coupon_for_user' ) &&
				function_exists( 'wc_get_container' ) && class_exists( SearchService::class ) ) );
	}

	/** El pedido ya existe y la transacción de checkout está abierta. */
	public static function apply( $order, string $code, int $customer ): void {
		$coupon = new \WC_Coupon( wc_format_coupon_code( $code ) );
		if ( ! self::supported( $coupon, $customer ) || ! wc_is_same_coupon( $coupon->get_code(), wc_format_coupon_code( $code ) ) ||
			$customer !== (int) $order->get_customer_id() ) {
			throw new RuntimeException( 'coupon_reservation_unavailable' );
		}
		$store = $coupon->get_data_store();
		$held = array();
		$users = array();
		try {
			if ( $coupon->get_usage_limit() ) {
				$key = $store->check_and_hold_coupon( $coupon );
				if ( ! is_string( $key ) || '' === $key ) {
					throw new RuntimeException( 'coupon_limit_unavailable' );
				}
				$held[ $coupon->get_id() ] = $key;
			}
			if ( $coupon->get_usage_limit_per_user() ) {
				$email = strtolower( sanitize_email( $order->get_billing_email() ) );
				if ( $customer < 1 || ! is_email( $email ) ) {
					throw new RuntimeException( 'coupon_verified_customer_required' );
				}
				$ids = wc_get_container()->get( SearchService::class )->find_user_ids_by_billing_email_for_coupons_usage_lookup( array( $email ) );
				$aliases = array_unique( array_merge( $ids, array( $customer, $email ) ) );
				$key = $store->check_and_hold_coupon_for_user( $coupon, $aliases, $customer );
				if ( ! is_string( $key ) || '' === $key ) {
					throw new RuntimeException( 'coupon_customer_limit_unavailable' );
				}
				$users[ $coupon->get_id() ] = $key;
			}
			// apply_coupon vuelve a validar el límite global incluyendo reservas
			// tentativas. Dentro de la transacción externa, los bloqueos SQL de
			// check_and_hold permanecen hasta COMMIT aunque borremos nuestras claves.
			// Así la validación no cuenta su propia reserva.
			foreach ( $held as $id => $key ) {
				if ( ! delete_post_meta( $id, $key ) ) {
					throw new RuntimeException( 'coupon_hold_release_failed' );
				}
			}
			foreach ( $users as $id => $key ) {
				if ( ! delete_post_meta( $id, $key ) ) {
					throw new RuntimeException( 'coupon_hold_release_failed' );
				}
			}
			$held = array();
			$users = array();
			if ( true !== $order->apply_coupon( $coupon ) ) {
				throw new RuntimeException( 'coupon_changed' );
			}
			// apply_coupon registra el uso en el pedido pendiente de inmediato.
		} finally {
			// También cubre fallos entre ambas reservas o antes de guardar sus claves.
			foreach ( $held as $id => $key ) {
				delete_post_meta( $id, $key );
			}
			foreach ( $users as $id => $key ) {
				delete_post_meta( $id, $key );
			}
		}
	}
}
