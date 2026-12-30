<?php
defined( 'ABSPATH' ) || exit;

require_once get_template_directory() . '/inc/checkout-review-summary-helpers.php';

// Return the summary in WooCommerce's existing review response, using its calculated totals.
add_filter( 'woocommerce_update_order_review_fragments', static function ( array $fragments ): array {
	if ( ! WC()->cart || WC()->cart->is_empty() ) {
		return $fragments;
	}
	require_once get_template_directory() . '/components/checkout/checkout-summary.php';
	ob_start();
	( new BSC_Checkout_Review_Summary() )->render( false );
	$fragments['#bsc-review-summary'] = ob_get_clean();
	return $fragments;
} );

add_action( 'wp_ajax_bsc_get_review_summary', 'bsc_get_review_summary' );
add_action( 'wp_ajax_nopriv_bsc_get_review_summary', 'bsc_get_review_summary' );

function bsc_get_review_summary() {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'review_summary', 60, MINUTE_IN_SECONDS );
	}

	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		wp_send_json_error( array( 'message' => 'Cart is unavailable' ) );
		wp_die();
	}

	if ( function_exists( 'bsc_sync_customer_shipping_destination' ) ) {
		bsc_sync_customer_shipping_destination();
	}

	require_once get_template_directory() . '/components/checkout/checkout-summary.php';

	ob_start();
	$renderer = new BSC_Checkout_Review_Summary();
	$renderer->render();
	$html = ob_get_clean();

	wp_send_json_success( array( 'html' => $html ) );
	wp_die();
}
