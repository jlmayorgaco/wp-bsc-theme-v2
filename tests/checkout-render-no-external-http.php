<?php
/**
 * OPS-01: renderizar el checkout no debe esperar a ningún proveedor externo.
 *
 * Un proveedor lento (Wompi, transportadora, analítica) se simula con `pre_http_request`, que
 * responde con un tiempo de espera agotado de 5 s y cuenta cada llamada. El render del checkout
 * debe terminar sin ninguna llamada HTTP: los proveedores se consultan al pagar o por cola, no aquí.
 * Datos sintéticos; borra el producto de prueba y vacía el carrito. Run: BSC_LOCAL_INTEGRATION=1.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]                              = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['bsc_http_calls'] = array();
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array(
	'function'      => static function ( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre; // Otra capa ya respondió sin red.
		}
		$GLOBALS['bsc_http_calls'][] = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		// Un proveedor que tarda 5 s: la petición termina por tiempo de espera, no con datos.
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5000 milliseconds' );
	},
	'accepted_args' => 3,
);
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}

$ok  = 0;
$bad = 0;
$c   = function ( $r, $d ) use ( &$ok, &$bad ) {
	echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL;
	$r ? $ok++ : $bad++;
};

// Control positivo: el stub sí captura una llamada saliente.
$control = wp_remote_get( 'https://proveedor-lento.invalid/estado' );
$c( is_wp_error( $control ) && 1 === count( $GLOBALS['bsc_http_calls'] ), 'el proveedor simulado agota el tiempo y se cuenta la llamada' );
$GLOBALS['bsc_http_calls'] = array();

// Lecturas del comercio ya programadas antes del render: las que el render agregue se quitan al final.
$merchant_events = static function (): array {
	$found = array();
	foreach ( _get_cron_array() as $ts => $hooks ) {
		foreach ( $hooks[ 'bsc_wompi_refresh_merchant' ] ?? array() as $sig => $event ) {
			$found[ $ts . ':' . $sig ] = array( $ts, $event['args'] ?? array() );
		}
	}
	return $found;
};
$events_before = $merchant_events();

wc_load_cart();
$product = new WC_Product_Simple();
$product->set_name( 'OPS01 producto de prueba' );
$product->set_status( 'publish' );
$product->set_regular_price( '50000' );
$product->set_manage_stock( true );
$product->set_stock_quantity( 5 );
$product->set_virtual( false );
$product->save();
$product_id = $product->get_id();

try {
	WC()->cart->empty_cart();
	$added = WC()->cart->add_to_cart( $product_id, 1 );
	$c( false !== $added, 'el carrito de prueba recibe el producto' );
	WC()->cart->calculate_totals();

	$start = microtime( true );
	require_once get_template_directory() . '/components/checkout/class-bsc-checkout-form-view.php';
	ob_start();
	( new BSC_Checkout_Form_View() )->render();
	$form = ob_get_clean();
	$c( false !== strpos( $form, 'billing_first_name' ), 'el formulario de checkout se dibuja' );

	ob_start();
	echo do_shortcode( '[woocommerce_checkout]' );
	$page = ob_get_clean();
	$c( '' !== trim( $page ), 'el shortcode de checkout se dibuja' );

	$gateways = WC()->payment_gateways()->get_available_payment_gateways();
	WC()->cart->calculate_shipping();
	WC()->cart->calculate_totals();
	$elapsed = microtime( true ) - $start;

	$c( array() === $GLOBALS['bsc_http_calls'], 'el render del checkout no hace ninguna llamada HTTP externa' . ( $GLOBALS['bsc_http_calls'] ? ' (' . implode( ',', array_unique( $GLOBALS['bsc_http_calls'] ) ) . ')' : '' ) );
	$c( $elapsed < 5, sprintf( 'el render no espera el tiempo de espera del proveedor (%.2f s)', $elapsed ) );
	$c( is_array( $gateways ), 'las pasarelas disponibles se resuelven sin red' );
} finally {
	WC()->cart->empty_cart();
	wp_delete_post( $product_id, true );
}
// Caché de monedas de Wompi: la lectura del comercio no sale a la red durante el checkout.
$lookup  = 'https://sandbox.wompi.co/v1/merchants/pub_test_OPS01FIXTURE';
$key     = bsc_wompi_merchant_cache_key( $lookup );
$saved   = array( get_option( 'bsc_wompi_merchant_cache_enabled', '__none__' ), get_transient( $key ) );
delete_transient( $key );
wp_clear_scheduled_hook( BSC_WOMPI_MERCHANT_HOOK, array( $lookup ) );
$GLOBALS['bsc_http_calls'] = array();

update_option( 'bsc_wompi_merchant_cache_enabled', 0 );
wp_safe_remote_post( $lookup, array( 'method' => 'GET' ) );
$c( 1 === count( $GLOBALS['bsc_http_calls'] ), 'control: con el caché apagado la lectura sí sale a la red' );

$GLOBALS['bsc_http_calls'] = array();
update_option( 'bsc_wompi_merchant_cache_enabled', 1 );
$response = wp_safe_remote_post( $lookup, array( 'method' => 'GET' ) );
$body     = is_wp_error( $response ) ? array() : json_decode( (string) wp_remote_retrieve_body( $response ), true );
$c( array() === $GLOBALS['bsc_http_calls'] && array( 'COP' ) === ( $body['data']['accepted_currencies'] ?? null ), 'sin caché responde COP sin tocar la red' );
$c( false !== wp_next_scheduled( BSC_WOMPI_MERCHANT_HOOK, array( $lookup ) ), 'la lectura real queda en segundo plano' );

// Cuenta solo las lecturas de esta URL: el render de arriba puede programar la del comercio real en el mismo segundo.
$count_lookup = static function () use ( $lookup ): int {
	$n = 0;
	foreach ( _get_cron_array() as $hooks ) {
		foreach ( $hooks[ BSC_WOMPI_MERCHANT_HOOK ] ?? array() as $event ) {
			$n += array( $lookup ) === ( $event['args'] ?? null ) ? 1 : 0;
		}
	}
	return $n;
};
$before = $count_lookup();
wp_safe_remote_post( $lookup, array( 'method' => 'GET' ) );
$c( 1 === $before && 1 === $count_lookup(), 'no apila lecturas en segundo plano' );

// La lectura en segundo plano que falla no envenena el caché.
bsc_wompi_merchant_cache_refresh( $lookup );
$c( false === get_transient( $key ) && 1 === count( $GLOBALS['bsc_http_calls'] ), 'la lectura real fallida no guarda caché' );

// Una respuesta válida se guarda y se sirve; una inválida se descarta.
$inject = static fn( $pre, $args, $url ) => array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => array( 'accepted_currencies' => array( 'COP', 'bad<x>' ) ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
add_filter( 'pre_http_request', $inject, 1, 3 );
bsc_wompi_merchant_cache_refresh( $lookup );
$c( array( 'COP' ) === get_transient( $key ), 'guarda solo códigos de moneda válidos' );
remove_filter( 'pre_http_request', $inject, 1 );
set_transient( $key, array( 'COP', 'USD' ), HOUR_IN_SECONDS );
$GLOBALS['bsc_http_calls'] = array();
$body = json_decode( (string) wp_remote_retrieve_body( wp_safe_remote_post( $lookup, array( 'method' => 'GET' ) ) ), true );
$c( array( 'COP', 'USD' ) === ( $body['data']['accepted_currencies'] ?? null ), 'con caché responde con las monedas guardadas' );
// Otras rutas de Wompi no se interceptan (cobros, transacciones).
$c( ! bsc_wompi_is_merchant_lookup( 'https://production.wompi.co/v1/transactions/1', array( 'method' => 'GET' ) ) && ! bsc_wompi_is_merchant_lookup( 'https://production.wompi.co/v1/merchants/pub_x', array( 'method' => 'POST' ) ) && ! bsc_wompi_is_merchant_lookup( 'https://evil.example/v1/merchants/pub_x', array( 'method' => 'GET' ) ), 'solo intercepta la lectura GET del comercio' );

foreach ( array( 'bsc_wompi_merchant_cache_enabled' => $saved[0] ) as $option => $value ) {
	'__none__' === $value ? delete_option( $option ) : update_option( $option, $value );
}
false === $saved[1] ? delete_transient( $key ) : set_transient( $key, $saved[1], HOUR_IN_SECONDS );
wp_clear_scheduled_hook( BSC_WOMPI_MERCHANT_HOOK, array( $lookup ) );
foreach ( array_diff_key( $merchant_events(), $events_before ) as $event ) {
	wp_unschedule_event( $event[0], BSC_WOMPI_MERCHANT_HOOK, $event[1] );
}
echo "$ok pass, $bad fail" . PHP_EOL;
exit( $bad ? 1 : 0 );
