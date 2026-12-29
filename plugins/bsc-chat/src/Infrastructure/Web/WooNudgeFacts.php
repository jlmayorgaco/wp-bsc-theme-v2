<?php
/**
 * Hechos del carrito de la tienda para la invitación proactiva (CX09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

/** Lee unidades, subtotal y umbral de envío gratis del carrito de la sesión de tienda de la petición. Sin datos personales. */
final class WooNudgeFacts {
	/**
	 * Hechos de la tienda, en centavos.
	 *
	 * @return array{units:int,threshold_cents:?int,subtotal_cents:?int,free_shipping_coupon:bool}
	 */
	public function __invoke(): array {
		$none = array( 'units' => 0, 'threshold_cents' => null, 'subtotal_cents' => null, 'free_shipping_coupon' => false );
		if ( ! function_exists( 'WC' ) || ! function_exists( 'get_option' ) ) {
			return $none;
		}
		if ( function_exists( 'wc_load_cart' ) && ( ! WC()->cart instanceof \WC_Cart || null === WC()->session ) ) {
			wc_load_cart();
		}
		$cart = WC()->cart;
		if ( ! $cart instanceof \WC_Cart ) {
			return $none;
		}
		$threshold = max( 0.0, (float) get_option( 'bsc_free_shipping_threshold', 300000 ) );
		$subtotal  = function_exists( 'bsc_cart_free_shipping_subtotal' )
			? (float) bsc_cart_free_shipping_subtotal()
			: max( 0.0, (float) $cart->get_subtotal() - (float) $cart->get_discount_total() );
		return array(
			'units'                => max( 0, (int) $cart->get_cart_contents_count() ),
			'threshold_cents'      => (int) round( $threshold * 100 ),
			'subtotal_cents'       => (int) round( $subtotal * 100 ),
			'free_shipping_coupon' => function_exists( 'bsc_cart_has_free_shipping_coupon' ) && true === bsc_cart_has_free_shipping_coupon(),
		);
	}
}
