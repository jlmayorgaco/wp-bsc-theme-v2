<?php
/** Local WooCommerce checkout attributes, in-memory only. No checkout submit or external services. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_option_woocommerce_allow_tracking'][PHP_INT_MAX][] = array( 'function' => static fn() => 'no', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}
function check_source_local( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

final class BSC_Source_Fixture extends WC_Order {
	public function save_meta_data() {}
	public function save() { throw new RuntimeException( 'Fixture must stay in memory' ); }
}

$namespace = 'woocommerce/order-attribution';
$controller = wc_get_container()->get( Automattic\WooCommerce\Internal\Orders\OrderAttributionController::class );
$defaults = array_fill_keys( $controller->get_field_names(), '(none)' );
$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
$sample = array(
	'source_type'   => 'utm',
	'utm_source'    => 'instagram',
	'utm_campaign'  => 'catalogo_dic',
	'utm_medium'    => 'paid_social',
	'utm_term'      => 'person@example.invalid',
	'utm_content'   => '300 000 0011',
	'session_entry' => home_url( '/shop/?utm_source=instagram#test' ),
	'referrer'      => 'https://social.example.test/?id=demo',
);
check_source_local( 1 === has_action( 'woocommerce_checkout_order_created', 'bsc_filter_checkout_attribution' ), 'Classic filter runs before WooCommerce stores the origin' );
check_source_local( 1 === has_action( 'woocommerce_store_api_checkout_update_order_from_request', 'bsc_filter_store_attribution' ), 'Store API has the same priority' );
check_source_local( 1 === has_action( 'user_register', 'bsc_filter_checkout_attribution' ), 'Registration cannot reuse legacy unconsented inputs' );

$tracking = null;
add_action( 'woocommerce_order_save_attribution_data', static function () use ( &$tracking ) {
	$tracking = apply_filters( 'woocommerce_apply_user_tracking', true );
}, 1 );

foreach ( array( 'unknown', 'denied', 'granted' ) as $choice ) {
	$_COOKIE = array( 'bsc_analytics_consent' => $choice );
	$_POST = array( 'payment_method' => 'wompi' );
	foreach ( $sample as $key => $value ) {
		$_POST[ 'wc_order_attribution_' . $key ] = $value;
	}
	bsc_filter_checkout_attribution();
	$order = new BSC_Source_Fixture();
	$request->set_param( 'extensions', array( $namespace => $sample, 'shipping' => array( 'test' ) ) );
	bsc_filter_store_attribution( $order, $request );
	$extensions = $request->get_param( 'extensions' );
	check_source_local( array( 'test' ) === $extensions['shipping'] && 'wompi' === $_POST['payment_method'], "Payment and shipping preserved for $choice" );
	$data = $extensions[ $namespace ] ?? array();
	// Run only WooCommerce's metadata handler, never the checkout or payment pipeline.
	// If Store API removed the extension, exercise the classic form's empty field map instead.
	do_action( 'woocommerce_order_save_attribution_data', $order, $data ?: $defaults );
	if ( 'granted' !== $choice ) {
		check_source_local( 1 === count( $_POST ) && ! $data && ! $order->get_meta_data(), "No saved source for $choice" );
		check_source_local( false === $tracking, "No WooCommerce attribution telemetry for $choice" );
		continue;
	}
	check_source_local( ! array_diff_key( $defaults, $data ), 'Every field required by this version of WooCommerce is present' );
	check_source_local( 'instagram' === $order->get_meta( '_wc_order_attribution_utm_source' ) && 'paid_social' === $order->get_meta( '_wc_order_attribution_utm_medium' ), 'WooCommerce accepts the source and medium' );
	check_source_local( 'catalogo_dic' === $_POST['wc_order_attribution_utm_campaign'] && home_url( '/shop/' ) === $order->get_meta( '_wc_order_attribution_session_entry' ), 'Source matches without a query or fragment' );
	check_source_local( ! $order->get_meta( '_wc_order_attribution_utm_term' ) && ! $order->get_meta( '_wc_order_attribution_utm_content' ), 'Contact-like tracking values do not reach the order' );
	check_source_local( 0 === $order->get_id(), 'No order persisted' );
}

$store = bsc_metrics_default_store();
$store['search_days']['2001-01-01'] = array(
	'a' => array( 'query' => 'customer@example.invalid', 'count' => 4, 'no_results' => 4 ),
	'b' => array( 'query' => '300-000-0011', 'count' => 3, 'no_results' => 3 ),
	'c' => array( 'query' => '345', 'count' => 2, 'no_results' => 2 ),
);
add_filter( 'pre_option_bsc_ecommerce_metrics', static fn() => $store );
$summary = bsc_metrics_get_summary( '2001-01-01', '2001-01-01' );
check_source_local( array( '345' ) === array_column( $summary['no_result_searches'], 'query' ), 'Historic dashboard omits private queries and retains product codes' );
