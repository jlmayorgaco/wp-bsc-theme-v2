<?php
/** Local WooCommerce integration with the installed Colombian city selector. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'local_city_network_blocked' ), PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'pre_as_schedule_single_action', static fn(): int => 1, PHP_INT_MAX );

function bsc_city_check( bool $result, string $description ): void {
	if ( ! $result ) {
		throw new RuntimeException( $description );
	}
	echo 'PASS ' . $description . PHP_EOL;
}

bsc_city_check( class_exists( 'DYCDCPWC_Woo_Places_Class' ), 'Colombia cities integration is active' );
$destinations = bsc_get_colombia_shipping_places();
$count = 0;
$renamed = 0;
foreach ( $destinations as $state => $cities ) {
	$labels = bsc_checkout_city_display_labels( $cities );
	$html = bsc_render_checkout_city_field( 'billing_city', array( 'required' => true ), 'CO', $state, '' );
	$valid = array_keys( $cities ) === array_keys( $labels ) && count( array_unique( $labels ) ) === count( $cities );
	foreach ( $cities as $code => $original ) {
		++$count;
		$label = $labels[ $code ];
		$value = bsc_format_checkout_city_option_value( (string) $code, $original );
		$valid = $valid && str_contains( $html, 'value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>' );
		if ( $label !== $original ) {
			++$renamed;
			$parent = $cities[ substr( (string) $code, 0, 5 ) . '000' ] ?? '';
			$valid = $valid && '' !== $parent && str_ends_with( $label, ', ' . $parent );
		}
	}
	bsc_city_check( $valid, "Every $state destination is distinct and keeps its original code and value" );
}
bsc_city_check( $count > 0 && $renamed > 0, "$count destinations reviewed, $renamed clarified" );
$order = wc_create_order( array( 'created_via' => 'local-city-fixture' ) );
if ( ! $order instanceof WC_Order ) {
	throw new RuntimeException( 'Unable to initialize city fixture' );
}
try {
	foreach ( array(
		'numeric options' => array( '05001000', '11001000', 'BOGOTA (C/MARCA)' ),
		'updated options' => array( 'MEDELLIN (ANT) (05001000)', 'BOGOTA (C/MARCA) (11001000)', 'BOGOTA (C/MARCA)' ),
		'locality codes'  => array( '05001000', '25758006', 'BRICEÑO (C/MARCA)' ),
		'saved labels'    => array( 'MEDELLIN (ANT)', 'BOGOTA (C/MARCA)', 'BOGOTA (C/MARCA)' ),
	) as $name => [ $billing, $shipping, $expected ] ) {
		$order->set_billing_country( 'CO' );
		$order->set_shipping_country( 'CO' );
		$order->set_billing_state( 'Antioquia' );
		$order->set_shipping_state( 'Cundinamarca' );
		$order->set_billing_city( $billing );
		$order->set_shipping_city( $shipping );
		$order->save();
		do_action( 'woocommerce_checkout_update_order_meta', $order->get_id(), array( 'billing_city' => $billing, 'shipping_city' => $shipping ) );
		$order = wc_get_order( $order->get_id() );
		bsc_city_check( 'MEDELLIN (ANT)' === $order->get_billing_city() && $expected === $order->get_shipping_city(), 'Distinct billing and delivery destinations survive ' . $name );
	}
	$field = array( 'required' => true, 'id' => 'billing_city' );
	foreach ( array( '', '11001000', 'Bogotá', '05001000' ) as $saved ) {
		$html = bsc_render_checkout_city_field( 'billing_city', $field, 'CO', 'Cundinamarca', $saved );
		bsc_city_check( str_contains( $html, 'aria-label="Selecciona una ciudad"' ) && preg_match( '/<label[^>]+>\s*Selecciona una ciudad/', $html ), 'City field label never inherits a city option' );
	}
	foreach ( array( '05001000', 'MEDELLIN (ANT)', 'MEDELLIN (ANT) (05001000)', 'Medellín' ) as $saved ) {
		$html = bsc_render_checkout_city_field( 'billing_city', $field, 'CO', 'Antioquia', $saved );
		bsc_city_check( 1 === substr_count( $html, 'selected=' ) && str_contains( $html, 'value="MEDELLIN (ANT) (05001000)" selected=' ), 'One valid city restored from ' . $saved );
	}
	$html = bsc_render_checkout_city_field( 'billing_city', $field, 'CO', 'Cundinamarca', '05001000' );
	bsc_city_check( ! str_contains( $html, 'selected=' ) && ! str_contains( $html, '05001000' ), 'Changing departments never reuses the old selection' );
	bsc_city_check( str_contains( $html, 'validate-required' ) && str_contains( $html, 'required aria-required="true"' ), 'Reloaded city retains required and accessible validation' );
} finally {
	$order->delete( true );
}
