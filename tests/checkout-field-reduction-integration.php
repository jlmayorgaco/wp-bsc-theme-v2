<?php
/** BSC-16: checkout asks only for data that delivery, invoicing and payment need. Reads only. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
wc_load_cart();

$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

$fields = WC()->checkout()->get_checkout_fields();
foreach ( bsc_checkout_removed_fields() as $group => $keys ) {
	foreach ( $keys as $key ) {
		$c( ! isset( $fields[ $group ][ $key ] ), "$key removed from checkout" );
	}
}

$required = array();
foreach ( $fields['billing'] as $key => $field ) {
	if ( ! empty( $field['required'] ) ) {
		$required[] = $key;
	}
}
sort( $required );
$expected = array( 'billing_address_1', 'billing_cedula', 'billing_city', 'billing_country', 'billing_email', 'billing_first_name', 'billing_last_name', 'billing_phone', 'billing_state' );
$c( $expected === $required, 'required billing set: ' . implode( ',', $required ) );
$c( 'tel' === $fields['billing']['billing_phone']['type'] && 'tel' === $fields['billing']['billing_phone']['autocomplete'], 'phone untouched' );
$c( 'numeric' === $fields['billing']['billing_cedula']['custom_attributes']['inputmode'], 'cedula numeric keypad' );
$c( 'off' === $fields['billing']['billing_cedula']['custom_attributes']['autocomplete'], 'cedula not autofilled with wrong data' );
$c( 'email' === $fields['billing']['billing_email']['custom_attributes']['inputmode'], 'email keypad' );
$c( isset( $fields['billing']['billing_email']['autocomplete'] ) && false !== strpos( $fields['billing']['billing_email']['autocomplete'], 'email' ), 'email autocomplete kept' );

// Shipping to another address keeps what a courier needs, and nothing is required for the guest account.
foreach ( array( 'shipping_first_name', 'shipping_last_name', 'shipping_address_1', 'shipping_state', 'shipping_city', 'shipping_country' ) as $key ) {
	$c( ! empty( $fields['shipping'][ $key ]['required'] ), "$key still required when shipping elsewhere" );
}
$c( 'yes' === get_option( 'woocommerce_enable_guest_checkout' ), 'guest checkout enabled' );
$c( 'yes' !== get_option( 'woocommerce_enable_signup_and_login_from_checkout' ), 'account not forced' );

// The rendered form no longer prints the removed inputs.
require_once get_template_directory() . '/components/checkout/class-bsc-checkout-form-view.php';
ob_start();
( new BSC_Checkout_Form_View() )->render();
$html = ob_get_clean();
foreach ( array( 'billing_postcode', 'billing_company', 'billing_address_2' ) as $name ) {
	$c( false === strpos( $html, 'name="' . $name . '"' ), "$name not rendered" );
}
foreach ( array( 'billing_first_name', 'billing_last_name', 'billing_cedula', 'billing_email', 'billing_phone', 'billing_state', 'billing_city', 'billing_address_1' ) as $name ) {
	$c( false !== strpos( $html, 'name="' . $name . '"' ), "$name rendered" );
}

// A posted order without postcode keeps the shipping rate by city.
$package = array( 'destination' => array( 'country' => 'CO', 'state' => 'Cundinamarca', 'city' => 'BOGOTÁ D.C.', 'postcode' => '', 'address_1' => 'Calle 1 # 2-3' ) );
$c( function_exists( 'bsc_checkout_destination_has_rate_context' ) && bsc_checkout_destination_has_rate_context( $package['destination'] ) && ! bsc_checkout_destination_has_rate_context( array( 'country' => 'CO', 'state' => '', 'postcode' => '110111' ) ), 'rate context depends on department, not postcode' );

echo "$ok ok, $bad fail\n";
exit( $bad ? 1 : 0 );
