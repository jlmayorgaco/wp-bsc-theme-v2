<?php
/** Run the classic checkout payment template without contacting a provider. */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
function WC() { return $GLOBALS['test_store']; }
function wp_doing_ajax() { return true; }
function do_action( ...$args ) {}
function apply_filters( $name, $value, ...$args ) { return $value; }
function wc_get_template( $path, $args = array() ) {
	if ( 'checkout/payment-method.php' === $path ) {
		echo '<input name="payment_method" value="' . htmlspecialchars( $args['gateway'] ) . '">';
	}
}
function wp_nonce_field( ...$args ) {}
function esc_html_e( $text, ...$args ) { echo htmlspecialchars( $text ); }
function esc_attr_e( $text, ...$args ) { echo htmlspecialchars( $text ); }
function esc_html__( $text, ...$args ) { return htmlspecialchars( $text ); }
function esc_attr( $text ) { return htmlspecialchars( $text ); }
function esc_url( $text ) { return htmlspecialchars( $text ); }
function esc_html( $text ) { return htmlspecialchars( $text ); }
function wp_kses_post( $html ) { return $html; }
function wc_print_notice( $message, $type ) { echo htmlspecialchars( $message ); }
function wc_wp_theme_get_element_class_name( $type ) { return ''; }
function bsc_checkout_shipping_pending() { return false; }

$test_store = (object) array(
	'cart'     => new class {
		public bool $paid = true;
		public function needs_payment() { return $this->paid; }
		public function get_total() { return $this->paid ? '119900' : '0'; }
	},
	'customer' => new class {
		public function get_billing_country() { return 'CO'; }
	},
);
$order_button_text = 'Pagar';
foreach ( array(
	'outage'      => array( true, array(), false ),
	'recovered'   => array( true, array( 'wompi' ), true ),
	'alternative' => array( true, array( 'bacs' ), true ),
	'free'        => array( false, array(), true ),
) as $label => [ $needs_payment, $available_gateways, $can_submit ] ) {
	$test_store->cart->paid = $needs_payment;
	ob_start();
	require dirname( __DIR__ ) . '/woocommerce/checkout/payment.php';
	$html = ob_get_clean();
	if ( (int) $can_submit !== substr_count( $html, 'id="place_order"' )
		|| (int) ! $can_submit !== substr_count( $html, 'data-bsc-retry-payment' )
		|| ( ! $can_submit && ! preg_match( '/<button type="button"[^>]+data-bsc-retry-payment/', $html ) )
		|| count( $available_gateways ) !== substr_count( $html, 'name="payment_method"' ) ) {
		throw new RuntimeException( 'Checkout availability regression: ' . $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

// The guest retry page is rendered separately from the normal checkout.
$order = new class {
	public function get_order_item_totals() { return array(); }
	public function get_items() { return array(); }
	public function needs_payment() { return true; }
	public function get_checkout_payment_url() { return '/checkout/order-pay/123/?key=local'; }
};
foreach ( array( array(), array( 'wompi' ) ) as $available_gateways ) {
	ob_start();
	require dirname( __DIR__ ) . '/woocommerce/checkout/form-pay.php';
	$html = ob_get_clean();
	if ( (int) ! empty( $available_gateways ) !== substr_count( $html, 'id="place_order"' )
		|| (int) empty( $available_gateways ) !== substr_count( $html, 'href="/checkout/order-pay/123/?key=local"' ) ) {
		throw new RuntimeException( 'Retry should keep the same order and only offer payment when a gateway is available.' );
	}
	echo 'PASS retry ' . ( empty( $available_gateways ) ? 'outage' : 'recovered' ) . PHP_EOL;
}
