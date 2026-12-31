<?php
/**
 * WEB-11. Quote by department before checkout with the WooCommerce calculation.
 *
 * Three zones × COP 299.999 / 300.000 / 300.001, with and without a synthetic
 * coupon that crosses the threshold, destination change, weekend and cut-off
 * with a fixed clock, and a failed quote that leaves no stale value and can be
 * retried. Tariffs and ranges are pinned with pre_option filters: no option is
 * written. The only stored fixture is one coupon, deleted in finally.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

$passes   = 0;
$failures = 0;
function quote_check( bool $ok, string $label ): void {
	global $passes, $failures;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	$ok ? ++$passes : ++$failures;
}

$items = wc_get_products( array( 'status' => 'publish', 'type' => 'simple', 'limit' => 1, 'orderby' => 'ID', 'order' => 'ASC' ) );
if ( empty( $items ) ) {
	echo "FAIL Create a published simple fixture in the local catalog before testing quotes.\n";
	exit( 1 );
}
$fixture_id = $items[0]->get_id();
// Price and stock of the fixture product are set in memory only.
$fixture_price = 0;
foreach ( array( 'price', 'regular_price' ) as $prop ) {
	add_filter( "woocommerce_product_get_{$prop}", static fn( $value, $product ) => $product->get_id() === $fixture_id ? (string) $GLOBALS["fixture_price"] : $value, 99, 2 );
}
add_filter( 'woocommerce_product_get_sale_price', static fn( $value, $product ) => $product->get_id() === $fixture_id ? '' : $value, 99, 2 );
add_filter( 'woocommerce_product_get_tax_status', static fn( $value, $product ) => $product->get_id() === $fixture_id ? 'none' : $value, 99, 2 );
// A backorder clone keeps its own stock settings.
$qa_backorder = null;
add_filter( 'woocommerce_product_get_stock_status', static fn( $value, $product ) => $product->get_id() === $fixture_id && $product !== $GLOBALS['qa_backorder'] ? 'instock' : $value, 99, 2 );
add_filter( 'woocommerce_product_get_manage_stock', static fn( $value, $product ) => $product->get_id() === $fixture_id && $product !== $GLOBALS['qa_backorder'] ? false : $value, 99, 2 );
add_filter( 'woocommerce_product_is_in_stock', static fn( $value, $product ) => $product->get_id() === $fixture_id && $product !== $GLOBALS['qa_backorder'] ? true : $value, 99, 2 );
add_filter( 'woocommerce_product_get_virtual', static fn( $value, $product ) => $product->get_id() === $fixture_id ? false : $value, 99, 2 );

$settings = array(
	'bsc_free_shipping_threshold'   => 300000,
	'bsc_bogota_shipping_price'     => 10000,
	'bsc_other_shipping_price'      => 18000,
	'bsc_san_andres_shipping_price' => 38000,
	'bsc_delivery_days_bogota'      => '',
	'bsc_delivery_days_national'    => '',
	'bsc_delivery_days_san_andres'  => '',
	'bsc_dispatch_cutoff'           => '',
	'bsc_dispatch_holidays'         => '',
);
foreach ( array_keys( $settings ) as $key ) {
	add_filter( 'pre_option_' . $key, static function () use ( &$settings, $key ) { return $settings[ $key ]; } );
}
$clock = new DateTimeImmutable( '2027-01-16 10:00:00', wp_timezone() ); // Saturday.
add_filter( 'bsc_shipping_quote_now', static function () use ( &$clock ) { return $clock; } );

function quote_line( int $price, bool $backorder = false ): array {
	global $fixture_id, $fixture_price;
	$fixture_price = $price;
	$product       = wc_get_product( $fixture_id );
	if ( $backorder ) {
		$product = clone $product;
		$GLOBALS['qa_backorder'] = $product;
		$product->set_stock_status( 'onbackorder' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 0 );
		$product->set_backorders( 'yes' );
	}
	return array( 'qa' => array( 'key' => 'qa', 'product_id' => $fixture_id, 'variation_id' => 0, 'variation' => array(), 'quantity' => 1, 'data' => $product, 'data_hash' => '' ) );
}

$zones = array(
	array( 'Cundinamarca', '', 'bogota', 10000 ),
	array( 'Antioquia', '05001000', 'national', 18000 ),
	array( 'San Andres y Providencia', '', 'san_andres', 38000 ),
);

WC()->session  = new WC_Session_Handler();
WC()->customer = new WC_Customer( 0, true );
$cart          = WC()->cart;
$coupon_id     = 0;
$fail_rates    = static fn() => array();
try {
	WC()->customer->set_shipping_state( '' );
	WC()->customer->set_shipping_city( '' );
	$cart->empty_cart( false );
	WC()->session->set( 'chosen_shipping_methods', array( 'qa_untouched' ) );

	// 1. Product page with an empty bag: the product alone at each amount.
	foreach ( array( 299999, 300000, 300001 ) as $value ) {
		foreach ( $zones as [ $state, $city, $zone, $rate ] ) {
			$fixture_price = $value;
			$quote         = bsc_shipping_quote( $state, $city, $fixture_id, 1 );
			$expected      = $value >= 300000 ? 0 : $rate;
			quote_check(
				is_array( $quote ) && $zone === $quote['zone'] && $expected === $quote['cost'] && $value + $expected === $quote['total']
				&& ( 0 === $expected ) === $quote['free'] && null === $quote['delivery'],
				"Ficha {$value} COP en {$zone}: envío {$expected}, total y sin fecha inventada"
			);
		}
	}
	quote_check( $cart->is_empty() && array( 'qa_untouched' ) === WC()->session->get( 'chosen_shipping_methods' ) && '' === WC()->customer->get_shipping_state(), 'La cotización no toca la bolsa, la sesión ni la dirección' );

	// 2. Synthetic coupon applied to the bag crosses the threshold after discount.
	$code   = 'qa-web11-' . wp_generate_password( 8, false, false );
	$coupon = new WC_Coupon();
	$coupon->set_code( $code );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 1 );
	$coupon_id = $coupon->save();
	foreach ( array( 299999, 300000, 300001 ) as $value ) {
		$coupon = new WC_Coupon( $coupon_id );
		$coupon->set_amount( 310000 - $value );
		$coupon->save();
		$cart->set_cart_contents( quote_line( 310000 ) );
		$cart->set_applied_coupons( array( $code ) );
		$cart->calculate_totals();
		foreach ( $zones as [ $state, $city, $zone, $rate ] ) {
			$quote    = bsc_shipping_quote( $state, $city );
			$expected = $value >= 300000 ? 0 : $rate;
			quote_check(
				is_array( $quote ) && $expected === $quote['cost'] && $value === $quote['subtotal'] && $value + $expected === $quote['total']
				&& ( $expected ? 1 === $quote['missing'] : 0 === $quote['missing'] ),
				"Bolsa de 310.000 con cupón hasta {$value} COP en {$zone}: envío {$expected}"
			);
		}
		quote_check( array( $code ) === $cart->get_applied_coupons() && 310000 - $value === (int) $cart->get_discount_total(), "El cupón sigue aplicado a la bolsa real ({$value})" );
	}
	// The same coupon with the product page adding one unit pushes the bag over the threshold.
	$coupon = new WC_Coupon( $coupon_id );
	$coupon->set_amount( 10001 );
	$coupon->save();
	$cart->set_cart_contents( quote_line( 155000 ) );
	$cart->calculate_totals();
	$quote = bsc_shipping_quote( 'Antioquia', '', $fixture_id, 1 );
	quote_check( is_array( $quote ) && 299999 === $quote['subtotal'] && 18000 === $quote['cost'], 'Ficha + bolsa con cupón debajo del umbral cobra envío' );
	$fixture_price = 155001;
	$cart->set_cart_contents( quote_line( 155001 ) );
	$cart->calculate_totals();
	$quote = bsc_shipping_quote( 'Antioquia', '', $fixture_id, 1 );
	quote_check( is_array( $quote ) && 300001 === $quote['subtotal'] && 0 === $quote['cost'], 'Ficha + bolsa con cupón sobre el umbral sale gratis' );
	quote_check( 1 === (int) $cart->get_cart_contents_count(), 'La unidad cotizada no se agrega a la bolsa' );

	// 3. Destination change on the same bag replaces the amount and the zone.
	$cart->set_applied_coupons( array() );
	$cart->set_cart_contents( quote_line( 299999 ) );
	$cart->calculate_totals();
	$seen = array();
	foreach ( array( 'Cundinamarca', 'Antioquia', 'San Andres y Providencia', 'Cundinamarca' ) as $state ) {
		$quote  = bsc_shipping_quote( $state );
		$seen[] = $quote['zone'] . ':' . $quote['cost'];
	}
	quote_check( array( 'bogota:10000', 'national:18000', 'san_andres:38000', 'bogota:10000' ) === $seen, 'Cambiar de destino cambia zona e importe sin arrastrar el anterior' );
	quote_check( bsc_shipping_quote( 'CO-XYZ' ) instanceof WP_Error && 'san_andres' === bsc_shipping_quote( 'san andres y providencia' )['zone'], 'Departamento fuera de la lista se rechaza; el nombre no distingue mayúsculas' );
	quote_check( 38000 === bsc_shipping_quote( 'Antioquia', '88001000' )['cost'], 'Un código DANE de San Andrés manda sobre el departamento' );

	// 4. Dates only from configured ranges, with weekend, cut-off and calendar.
	$settings['bsc_delivery_days_bogota']     = '1–2';
	$settings['bsc_delivery_days_national']   = '3–5';
	$settings['bsc_delivery_days_san_andres'] = '';
	$dates = array();
	foreach ( $zones as [ $state ] ) {
		$window  = bsc_shipping_quote( $state )['delivery'];
		$dates[] = $window ? $window['from'] . '/' . $window['to'] : 'none';
	}
	quote_check( array( '2027-01-19/2027-01-20', '2027-01-21/2027-01-25', 'none' ) === $dates, 'Sábado: despacho el lunes, fechas por zona y ninguna sin plazo configurado' );
	$settings['bsc_dispatch_cutoff'] = '13:30';
	$clock = new DateTimeImmutable( '2027-01-15 10:00:00', wp_timezone() ); // Friday before cut-off.
	quote_check( '2027-01-18' === bsc_shipping_quote( 'Cundinamarca' )['delivery']['from'], 'Viernes antes del corte despacha el mismo día' );
	$clock = new DateTimeImmutable( '2027-01-15 14:00:00', wp_timezone() );
	quote_check( '2027-01-19' === bsc_shipping_quote( 'Cundinamarca' )['delivery']['from'], 'Viernes después del corte pasa al lunes' );
	$settings['bsc_dispatch_holidays'] = '2027-01-18';
	quote_check( '2027-01-20' === bsc_shipping_quote( 'Cundinamarca' )['delivery']['from'], 'Festivo configurado no despacha' );
	$payload = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Cundinamarca', 'billing_address_1' => 'Calle QA 1', 'billing_email' => 'qa@example.invalid' ) );
	$text    = implode( ' ', $payload['lines'] );
	quote_check( $payload['ok'] && str_contains( $text, 'Llega entre el miércoles 20 y el jueves 21 de enero' ) && ! str_contains( wp_json_encode( $payload ), 'Calle QA' ) && ! str_contains( wp_json_encode( $payload ), 'example.invalid' ), 'Respuesta con fecha y sin eco de dirección ni correo' );
	$cart->set_cart_contents( quote_line( 100000, true ) );
	$cart->calculate_totals();
	$payload = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Cundinamarca' ) );
	quote_check( $payload['ok'] && null === $payload['delivery'] && str_contains( implode( ' ', $payload['lines'] ), 'por encargo' ), 'Bolsa con encargo no promete fecha' );
	$cart->set_cart_contents( quote_line( 299999 ) );
	$cart->calculate_totals();

	// 5. A failed quote returns no amount or date; the same request can be retried.
	$packages_before = WC()->shipping()->get_packages();
	WC()->session->set( 'chosen_shipping_methods', array( 'qa_untouched' ) );
	$ok = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Antioquia' ) );
	add_filter( 'woocommerce_package_rates', $fail_rates, PHP_INT_MAX );
	$failed = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Antioquia' ) );
	remove_filter( 'woocommerce_package_rates', $fail_rates, PHP_INT_MAX );
	$retry = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Antioquia' ) );
	quote_check( $ok['ok'] && 18000 === $ok['cost'], 'Cotización previa disponible' );
	quote_check( ! $failed['ok'] && 'bsc_quote_no_rate' === $failed['code'] && ! isset( $failed['cost'], $failed['lines'], $failed['delivery'] ), 'El fallo no devuelve importe ni fecha anteriores' );
	quote_check( $retry['ok'] && 18000 === $retry['cost'] && $retry['lines'] === $ok['lines'], 'El reintento vuelve a cotizar' );
	$bad = bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Narnia', 'bsc_quote_city' => 'Bogota' ) );
	quote_check( ! $bad['ok'] && 'bsc_quote_destination' === $bad['code'], 'Departamento fuera de la lista no cotiza' );
	quote_check( ! bsc_shipping_quote_payload( array() )['ok'], 'Sin departamento no cotiza' );
	quote_check(
		'' === WC()->customer->get_shipping_state() && '' === WC()->customer->get_billing_address_1()
		&& array( 'qa_untouched' ) === WC()->session->get( 'chosen_shipping_methods' ) && $packages_before === WC()->shipping()->get_packages(),
		'Ninguna cotización guarda destino, método ni paquetes de la bolsa real'
	);
	$cart->empty_cart( false );
	quote_check( 'bsc_quote_empty' === bsc_shipping_quote_payload( array( 'bsc_quote_state' => 'Antioquia' ) )['code'], 'Bolsa vacía sin producto no cotiza' );
	quote_check( false !== has_action( 'wp_ajax_nopriv_bsc_shipping_quote', 'bsc_shipping_quote_ajax' ), 'Endpoint para visitantes registrado' );

	// 6. The product page renders the department-only form.
	ob_start();
	$fixture_price = 50000;
	get_template_part( 'components/products/shipping-estimate', null, array( 'product' => wc_get_product( $fixture_id ), 'options' => false ) );
	$html = ob_get_clean();
	quote_check( str_contains( $html, 'name="bsc_quote_state"' ) && str_contains( $html, 'San Andres y Providencia' ) && ! preg_match( '/name="[^"]*(?:address|email|phone|city)/', $html ), 'La ficha pide solo el departamento' );
	ob_start();
	get_template_part( 'components/products/shipping-estimate', null, array( 'product' => wc_get_product( $fixture_id ), 'options' => true ) );
	quote_check( ! str_contains( ob_get_clean(), 'bsc_quote_state' ), 'Sin opción elegida no hay cotizador' );
} catch ( Throwable $error ) {
	quote_check( false, 'Excepción: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	remove_filter( 'woocommerce_package_rates', $fail_rates, PHP_INT_MAX );
	$cart->empty_cart( false );
	if ( $coupon_id ) {
		( new WC_Coupon( $coupon_id ) )->delete( true );
		quote_check( null === get_post( $coupon_id ), 'Cupón sintético borrado' );
	}
}
echo "Resumen: {$passes} PASS, {$failures} FAIL" . PHP_EOL;
exit( $failures ? 1 : 0 );
