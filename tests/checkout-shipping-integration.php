<?php
/** Isolated checkout, coupon, receipt and loyalty checks. Run locally with BSC_LOCAL_INTEGRATION=1. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

require_once get_template_directory() . '/components/checkout/checkout-summary.php';
require_once get_template_directory() . '/components/orders/class-bsc-order-view.php';

function bsc_check_shipping( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

function bsc_test_shipping_item( int $price, bool $virtual = false ): array {
	// Keep this fixture portable across local catalogs and disposable HPOS databases.
	$items = wc_get_products( array( 'status' => 'publish', 'type' => 'simple', 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC' ) );
	if ( empty( $items ) ) {
		throw new RuntimeException( 'Create a published simple fixture in the local catalog before testing delivery.' );
	}
	$product = clone $items[0];
	$product->set_price( $price );
	$product->set_regular_price( $price );
	$product->set_sale_price( '' );
	$product->set_virtual( $virtual );
	$product->set_tax_status( 'none' );
	return array(
		'key'          => 'unit',
		'product_id'   => $product->get_id(),
		'variation_id' => 0,
		'variation'    => array(),
		'quantity'     => 1,
		'line_total'   => $price,
		'line_subtotal' => $price,
		'data'         => $product,
		'data_hash'    => wc_get_cart_item_data_hash( $product ),
	);
}

function bsc_test_shipping_address( string $state, string $city ): void {
	bsc_sync_customer_shipping_destination( array( 'billing_state' => $state, 'billing_city' => $city, 'billing_country' => 'CO' ) );
	WC()->customer->set_calculated_shipping( '' !== $state );
}

function bsc_test_shipping_summary(): string {
	ob_start();
	( new BSC_Checkout_Review_Summary() )->render( false );
	return ob_get_clean();
}

function bsc_test_receipt( WC_Order $order, string $variant = 'thankyou' ): string {
	$view = new BSC_Order_View( $order );
	$view->set_variant( $variant );
	ob_start();
	$view->render();
	return ob_get_clean();
}

function bsc_test_shipping_text( string $html ): string {
	return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
}

// Nothing is saved. The product is a clone, coupons are synthetic, and the order
// only receives the lines and totals that WooCommerce copies from this local cart.
class BSC_Test_Shipping_Order extends WC_Order {
	public float $test_refund = 0;
	public function get_total_refunded() {
		return $this->test_refund;
	}
}

add_filter( 'pre_option_bsc_free_shipping_threshold', static fn() => 300000 );
add_filter( 'woocommerce_get_shop_coupon_data', static function ( $data, $code ) {
	if ( ! is_string( $code ) || ! preg_match( '/^qa-(\d+|free)$/D', $code, $matches ) ) {
		return $data;
	}
	return array( 'amount' => (int) $matches[1], 'discount_type' => 'fixed_cart', 'free_shipping' => 'free' === $matches[1] );
}, 20, 2 );

WC()->session  = new WC_Session_Handler();
WC()->customer = new WC_Customer( 0, true );
$cart          = WC()->cart;
$zones         = array(
	array( 'Cundinamarca', '11001000', 10000 ),
	array( 'Cundinamarca', 'CARTAGENA, ZIPACON (C/MARCA) (25898006)', 10000 ),
	array( 'Bolivar', 'CARTAGENA (BOL) (13001000)', 18000 ),
	array( 'Caqueta', 'CARTAGENA DEL CHAIRA (CAQ) (18150000)', 18000 ),
	array( 'Antioquia', '05001000', 18000 ),
	array( 'San Andres y Providencia', '88001000', 38000 ),
	array( 'San Andres y Providencia', '88564000', 38000 ),
	array( 'San Andres y Providencia', 'SANTA CATALINA, PROVIDENCIA (S/ANDRES) (88564006)', 38000 ),
);

$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 310000 ) ) );
foreach ( array( 299999, 300000, 300001 ) as $value ) {
	$cart->set_applied_coupons( array( 'qa-' . ( 310000 - $value ) ) );
	foreach ( $zones as [ $state, $city, $cost ] ) {
		bsc_test_shipping_address( $state, $city );
		$cart->calculate_totals();
		$shipping = $value >= 300000 ? 0 : $cost;
		$total    = $value + $shipping;
		$summary  = bsc_get_checkout_summary_payload();
		WC()->customer->set_calculated_shipping( false );
		$tier = bsc_ga4_checkout_data()['shipping_tier'];
		WC()->customer->set_calculated_shipping( true );
		bsc_check_shipping( '' !== $tier && ! str_contains( $tier, $city ), 'Analytics has a rate without a full-address flag or city data' );
		$html     = bsc_test_shipping_summary();
		$order    = new BSC_Test_Shipping_Order();
		WC()->checkout()->set_data_from_cart( $order );
		$receipt  = bsc_test_receipt( $order );
		preg_match( '/class="bsc__order-summary__total"[^>]*>(.*?)<\/h[1-6]>/s', $receipt, $match );
		$progress = str_contains( $html, 'shipping-progress--100' );
		bsc_check_shipping(
			! $order->get_id() && 1 === count( $order->get_shipping_methods() )
			&& $shipping === (int) $order->get_shipping_total()
			&& 310000 - $value === (int) $order->get_discount_total()
			&& $total === (int) $order->get_total()
			&& wc_price( $total ) === $summary['cart_total_html']
			&& 'Total ' . bsc_test_shipping_text( wc_price( $total ) ) === bsc_test_shipping_text( $match[1] ?? '' )
			&& ( $shipping ? str_contains( $html, 'Te falta ' ) && ! $progress : 'Gratis' === $summary['shipping_total_html'] && $progress ),
			"$state, $value COP after discount, one rate, progress and receipt"
		);
	}
}

$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 100000 ) ) );
$cart->set_applied_coupons( array( 'qa-free' ) );
foreach ( $zones as [ $state, $city ] ) {
	bsc_test_shipping_address( $state, $city );
	$cart->calculate_totals();
	bsc_check_shipping( 'Gratis' === bsc_get_checkout_summary_payload()['shipping_total_html'] && 100000 === (int) $cart->get_total( 'edit' ), "Free coupon in $state" );
}

$cart->set_applied_coupons( array() );
$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 150000 ) ) );
bsc_test_shipping_address( 'Antioquia', '05001000' );
$cart->calculate_totals();
bsc_check_shipping( 150000.0 === bsc_cart_free_shipping_subtotal() && 18000 === (int) $cart->get_shipping_total(), 'Below-threshold quantity keeps the destination tariff' );
$cart->set_quantity( 'unit', 2, false );
$cart->calculate_totals();
bsc_check_shipping( 300000.0 === bsc_cart_free_shipping_subtotal() && 0 === (int) $cart->get_shipping_total(), 'Quantity change recalculates the free-shipping threshold' );
$cart->set_applied_coupons( array( 'qa-10000' ) );
$cart->calculate_totals();
bsc_check_shipping( 290000.0 === bsc_cart_free_shipping_subtotal() && 18000 === (int) $cart->get_shipping_total(), 'Coupon discount below threshold restores the same zone tariff' );
$cart->set_applied_coupons( array() );
$cart->calculate_totals();
bsc_check_shipping( 300000.0 === bsc_cart_free_shipping_subtotal() && 0 === (int) $cart->get_shipping_total(), 'Removing coupon restores threshold qualification' );

// Restore the below-threshold basket before testing destination-specific tariffs.
$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 100000 ) ) );
$fields = array(
	'country'                   => 'CO',
	'billing_state'             => 'Antioquia',
	'billing_city'              => '05001000',
	'ship_to_different_address' => 1,
	'shipping_state'            => 'San Andres y Providencia',
	'shipping_city'             => '88001000',
);
bsc_sync_customer_shipping_destination( array( 'post_data' => http_build_query( $fields ) ) );
$cart->calculate_totals();
bsc_check_shipping( 'Antioquia' === WC()->customer->get_billing_state() && '05001000' === WC()->customer->get_billing_city() && 38000 === (int) $cart->get_shipping_total(), 'Separate billing and shipping addresses' );
$fields['shipping_city'] = '';
bsc_sync_customer_shipping_destination( $fields );
bsc_check_shipping( '' === bsc_get_customer_checkout_destination()['city'], 'No billing city attached to another department' );
bsc_check_shipping( '' === bsc_ga4_checkout_data()['shipping_tier'], 'No analytics quote for a cleared shipping city' );
bsc_test_shipping_address( 'Cundinamarca', '' );
$cart->calculate_totals();
bsc_check_shipping( '' === WC()->customer->get_shipping_city() && 10000 === (int) $cart->get_shipping_total(), 'Previous island city cleared on department change' );
bsc_test_shipping_address( '', '' );
$cart->calculate_totals();
$summary = bsc_get_checkout_summary_payload();
bsc_check_shipping( 'Por calcular' === $summary['shipping_total_html'] && 'Por calcular' === $summary['cart_total_html'], 'Cleared address hides the default flat rate' );

$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 100000, true ) ) );
$cart->calculate_totals();
bsc_check_shipping( ! bsc_checkout_shipping_pending() && ! str_contains( bsc_test_shipping_summary(), 'review-summary__shipping' ) && wc_price( 100000 ) === bsc_get_checkout_summary_payload()['cart_total_html'], 'Virtual-only orders need no quote' );
bsc_check_shipping( '' === bsc_ga4_checkout_data()['shipping_tier'], 'Virtual products do not create a GA4 shipping event' );

$cart->set_cart_contents( array( 'unit' => bsc_test_shipping_item( 100000 ) ) );
bsc_test_shipping_address( 'Antioquia', '05001000' );
add_action( 'woocommerce_cart_calculate_fees', static function ( $cart ) {
	$cart->add_fee( 'Ajuste de prueba', -2500, false );
} );
$cart->calculate_totals();
$order = new BSC_Test_Shipping_Order();
WC()->checkout()->set_data_from_cart( $order );
$receipt = bsc_test_receipt( $order );
bsc_check_shipping( 115500 === (int) $order->get_total() && str_contains( $receipt, '115.500' ) && str_contains( $receipt, 'Ajuste de prueba' ) && str_contains( bsc_test_shipping_summary(), 'Ajuste de prueba' ), 'Negative fee appears on both sides of checkout' );
$order->set_cart_tax( 19000 );
$order->set_total( 134500 );
$receipt = bsc_test_receipt( $order, 'view-order' );
bsc_check_shipping( str_contains( $receipt, '134.500' ) && str_contains( $receipt, 'Impuestos' ) && str_contains( $receipt, '1 producto<' ) && ! str_contains( $receipt, 'bsc__points__text' ), 'Recorded total includes tax, pending order shows no credit' );
$order->set_currency( 'EUR' );
bsc_check_shipping( str_contains( bsc_test_shipping_text( bsc_test_receipt( $order ) ), '€' ), 'Currency belongs to the order' );

$order->set_currency( 'COP' );
$order->set_payment_method( 'wompi' );
$order->set_status( 'processing' );
$order->set_date_paid( time() );
$order->update_meta_data( '_bsc_bp_guest_points', 37 );
bsc_check_shipping( ! str_contains( bsc_test_receipt( $order ), 'bsc__points__text' ), 'No points claim before Wompi verification' );
$order->set_transaction_id( 'local-fixture' );
$receipt = bsc_test_shipping_text( bsc_test_receipt( $order ) );
bsc_check_shipping( str_contains( $receipt, 'Confirma tu correo' ) && str_contains( $receipt, '37 Bubble Points' ), 'Guest sees reserved points with the verification step' );
$order->set_customer_id( 999999999 );
bsc_check_shipping( ! str_contains( bsc_test_receipt( $order ), 'bsc__points__text' ), 'Linking an account does not imply credit' );
$order->update_meta_data( '_bsc_bp_points_awarded', 31 );
$receipt = bsc_test_shipping_text( bsc_test_receipt( $order, 'view-order' ) );
bsc_check_shipping( str_contains( $receipt, '31 Bubble Points' ) && str_contains( $receipt, 'Puntos acreditados' ), 'Customer sees recorded credit, never a projection' );
$order->test_refund = 8500;
$receipt = bsc_test_receipt( $order );
bsc_check_shipping( ! $order->get_id() && str_contains( $receipt, 'Reembolsado' ) && str_contains( $receipt, '8.500' ) && ! str_contains( $receipt, 'bsc__points__text' ), 'Refund is distinct from the original amount, no stale points' );
