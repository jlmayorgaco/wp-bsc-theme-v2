<?php
/**
 * Regression coverage for the checkout grand total using WooCommerce's cart API.
 * Run with the local WordPress PHP configuration: php tests/checkout-summary-total.php
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once dirname( __DIR__, 4 ) . '/wp-load.php';
require_once dirname( __DIR__ ) . '/inc/checkout-review-summary-helpers.php';

$original_cart = WC()->cart;
WC()->cart    = new WC_Cart();

// These are already-calculated WooCommerce totals, not a second price calculator.
$cases = array(
	'national shipping' => array( 2000, 0, 18000, 0, 0, 20000 ),
	'local shipping'    => array( 2000, 0, 10000, 0, 0, 12000 ),
	'coupon discount'   => array( 2000, 500, 18000, 0, 0, 19500 ),
	'free shipping'     => array( 2000, 0, 0, 0, 0, 2000 ),
	'fees and taxes'    => array( 2000, 500, 18000, 300, 200, 20000 ),
);

try {
	foreach ( $cases as $label => $values ) {
		list( $subtotal, $discount, $shipping, $fees, $tax, $total ) = $values;
		WC()->cart->set_totals(
			array(
				'subtotal'            => $subtotal,
				'cart_contents_total' => $subtotal - $discount,
				'discount_total'      => $discount,
				'shipping_total'      => $shipping,
				'fee_total'           => $fees,
				'total_tax'           => $tax,
				'total'               => $total,
			)
		);

		$summary = bsc_get_checkout_summary_payload();
		if ( wc_price( $total ) !== $summary['cart_total_html'] ) {
			throw new RuntimeException( $label . ': checkout must display the grand total, including shipping, fees and taxes.' );
		}
		if ( wc_price( $subtotal - $discount ) !== $summary['subtotal_discounted_html'] ) {
			throw new RuntimeException( $label . ': discounted subtotal must remain separate from the grand total.' );
		}

		$coupons_payload = bsc_get_coupon_totals_payload();
		if ( wc_price( $total ) !== $coupons_payload['cart_total'] ) {
			throw new RuntimeException( $label . ': coupon AJAX responses must include the same grand total.' );
		}
		fwrite( STDOUT, $label . ': passed' . PHP_EOL );
	}

	// Local, in-memory lines only. Exercise WooCommerce rates, the cart notice and the review together.
	add_filter( 'pre_option_bsc_free_shipping_threshold', static fn(): int => 300000 );
	$physical = new WC_Product_Simple();
	$physical->set_virtual( false );
	$seat = new WC_Product_Simple();
	$seat->set_virtual( true );
	$destinations = array(
		array( 'CUN', 'Bogotá', bsc_get_bogota_shipping_price() ),
		array( 'ANT', 'Medellín', bsc_get_other_shipping_price() ),
		array( 'SAP', 'San Andrés', bsc_get_san_andres_shipping_price() ),
	);
	foreach ( array( 299999, 300000, 300001 ) as $amount ) {
		WC()->cart->set_cart_contents( array(
			'physical' => array( 'data' => $physical, 'quantity' => 1, 'line_subtotal' => 310000, 'line_total' => $amount ),
			'seat'     => array( 'data' => $seat, 'quantity' => 1, 'line_subtotal' => 100000, 'line_total' => 100000 ),
		) );
		foreach ( $destinations as list( $state, $city, $cost ) ) {
			$rates = array(
				'flat_rate:1'     => new WC_Shipping_Rate( 'flat_rate:1', 'Envío', 1, array(), 'flat_rate' ),
				'flat_rate:2'     => new WC_Shipping_Rate( 'flat_rate:2', 'Envío nacional', 2, array(), 'flat_rate' ),
				'free_shipping:3' => new WC_Shipping_Rate( 'free_shipping:3', 'Gratis', 0, array(), 'free_shipping' ),
			);
			$expected = $amount >= 300000 ? 0 : $cost;
			foreach ( array( true, false ) as $native_free ) {
				if ( ! $native_free ) {
					unset( $rates['free_shipping:3'] );
				}
				$valid = bsc_force_hide_free_shipping_if_under_discount_threshold( $rates, array() );
				$valid = bsc_apply_location_shipping_rates( $valid, $state, $city );
				if ( 1 !== count( $valid ) || $expected !== (int) reset( $valid )->get_cost() ) {
					throw new RuntimeException( "Rate mismatch in $city for $amount" );
				}
			}
			$progress = bsc_get_free_shipping_progress_payload();
			if ( ( $amount >= 300000 ) !== $progress['qualified'] || (int) $progress['remaining'] !== max( 0, 300000 - $amount ) ) {
				throw new RuntimeException( 'Progress must exclude virtual seats and apply discounts before testing the threshold.' );
			}
			fwrite( STDOUT, "PASS $city $amount COP, with and without the native free rate" . PHP_EOL );
		}
	}
} finally {
	WC()->cart = $original_cart;
}
