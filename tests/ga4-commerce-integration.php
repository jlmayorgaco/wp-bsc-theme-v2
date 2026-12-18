<?php
/** Run with BSC_LOCAL_INTEGRATION=1 on the local WordPress copy. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
putenv( 'BSC_GA4_API_SECRET=local-ga4-fixture' );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

add_filter( 'pre_option_bsc_ga4_measurement_id', static fn(): string => 'G-QAFIXTURE' );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'pre_as_schedule_single_action', static fn(): int => 1, PHP_INT_MAX );
$calls = array();
add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) use ( &$calls ) {
		if ( 0 !== strpos( $url, 'https://www.google-analytics.com/mp/collect?' ) ) {
			return new WP_Error( 'local_analytics_test_network_blocked' );
		}
		$calls[] = json_decode( $args['body'], true );
		return array( 'response' => array( 'code' => 204, 'message' => 'No Content' ) );
	},
	PHP_INT_MAX,
	3
);

function ga4_test( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

$cleanup = array();
$product = new WC_Product_Simple();
$product->set_name( 'Local GA4 integration fixture' );
$product->set_status( 'private' );
$product->set_regular_price( 19000 );
$product->save();
$checkout_order = static function ( string $created, string $method ) use ( &$cleanup, $product ): WC_Order {
	$order = wc_create_order( array( 'created_via' => 'checkout' ) );
	if ( ! $order instanceof WC_Order ) {
		throw new RuntimeException( 'Could not create local order.' );
	}
	$cleanup[] = $order->get_id();
	$order->set_date_created( $created );
	$order->set_payment_method( $method );
	$order->set_currency( get_woocommerce_currency() );
	$order->add_product( $product, 2, array( 'subtotal' => 30000, 'total' => 24000 ) );
	$order->calculate_totals( false );
	return $order;
};

try {
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	$_COOKIE['bsc_ga4_order_consent'] = bin2hex( random_bytes( 16 ) );
	$_POST['bsc_ga4_client_id']          = '123456.1710000000';
	$_POST['bsc_ga4_session_id']         = (string) ( time() - 240 );

	$pending = $checkout_order( '2005-02-17 09:00:00', 'wompi' );
	$pending->save();
	$cod = $checkout_order( '2005-02-17 09:00:00', 'cod' );
	$cod->set_status( 'processing' );
	$cod->set_date_paid( '2005-02-17 09:30:00' );
	$cod->save();
	$verified = $checkout_order( '2005-02-16 09:00:00', 'wompi' );
	$verified->set_status( 'on-hold' );
	$verified->set_date_paid( '2005-02-17 10:00:00' );
	$verified->set_transaction_id( 'local-ga4-verified' );
	$verified->save();
	ga4_test( ! bsc_analytics_order_is_paid( $verified ), 'Wompi requires verified transaction evidence' );
	$verified->update_meta_data( '_bsc_wompi_approved_id', 'local-ga4-verified' );
	$verified->save_meta_data();
	$historic_refund = new WC_Order_Refund();
	$historic_refund->set_parent_id( $verified->get_id() );
	$historic_refund->set_date_created( '2005-02-18 14:01:00' );
	$historic_refund->set_amount( 5000 );
	$historic_refund->set_total( -5000 );
	$cleanup[] = $historic_refund->save();

	add_filter(
		'pre_option_bsc_ecommerce_metrics',
		static fn(): array => array( 'days' => array( '2005-02-17' => array( 'purchase' => 99, 'purchase_revenue' => 99.0 ) ) )
	);
	$summary = bsc_metrics_get_summary( '2005-02-17', '2005-02-18' );
	ga4_test( 1 === $summary['counters']['purchase'] && 24000.0 === $summary['sales']['paid_amount'], 'Dashboard uses verified payment dates and discards old created-order counters' );
	ga4_test( 1 === $summary['sales']['refund_count'] && 5000.0 === $summary['sales']['refund_amount'], 'Dashboard uses the refund date and includes partial refunds' );
	ga4_test( 2 === $summary['top_products'][0]['purchases'] && 24000.0 === $summary['top_products'][0]['revenue'], 'Paid product units and revenue use persisted order line totals' );

	$order = $checkout_order( current_time( 'mysql' ), 'bacs' );
	bsc_ga4_capture_order_context( $order );
	$order->save();
	$context = $order->get_meta( BSC_GA4_ORDER_CONTEXT, true );
	ga4_test( '123456.1710000000' === $context['client_id'], 'GA4 stores checkout consent and client context' );
	bsc_ga4_deliver_order_event( 'purchase', $order->get_id(), 0 );
	ga4_test( ! $calls, 'An unpaid order sends no purchase' );
	$order->set_status( 'processing' );
	$order->set_date_paid( time() );
	$order->save();
	$id = $order->get_id();
	$GLOBALS['wp_query']->set( 'order-received', $id );
	$_GET['key'] = 'incorrect';
	ga4_test( null === bsc_ga4_order_from_confirmation(), 'Order details are gated by the confirmation key' );
	$_GET['key'] = $order->get_order_key();
	ga4_test( $id === bsc_ga4_order_from_confirmation()?->get_id(), 'Valid confirmation identifies the paid order' );
	unset( $_COOKIE['bsc_analytics_consent'], $_COOKIE['bsc_ga4_order_consent'] );
	bsc_ga4_deliver_order_event( 'purchase', $id, 0 );
	bsc_ga4_deliver_order_event( 'purchase', $id, 0 );
	$params = $calls[0]['events'][0]['params'] ?? array();
	ga4_test( 1 === count( $calls ) && 'purchase' === $calls[0]['events'][0]['name'] && 24000 === $params['value'] && 12000 === $params['items'][0]['price'], 'Server delivers a paid purchase once with the amount actually charged for items' );

	$item_id = array_key_first( $order->get_items() );
	$refund  = wc_create_refund( array(
		'order_id'   => $id,
		'amount'     => 12000,
		'line_items' => array( $item_id => array( 'qty' => 1, 'refund_total' => 12000, 'refund_tax' => array() ) ),
	) );
	ga4_test( $refund instanceof WC_Order_Refund, 'Local WooCommerce creates a partial refund without contacting the gateway' );
	$cleanup[] = $refund->get_id();
	bsc_ga4_deliver_order_event( 'refund', $refund->get_id(), 0 );
	bsc_ga4_deliver_order_event( 'refund', $refund->get_id(), 0 );
	$event = $calls[1]['events'][0] ?? array();
	ga4_test( 2 === count( $calls ) && 'refund' === $event['name']
		&& $params['transaction_id'] === $event['params']['transaction_id'] && 12000 === $event['params']['value']
		&& 1 === $event['params']['items'][0]['quantity'], 'Refund uses the purchase transaction ID and refunds only the returned quantity' );

	set_transient( $context['consent_key'], 'denied', DAY_IN_SECONDS );
	$second = wc_create_refund( array( 'order_id' => $id, 'amount' => 5000 ) );
	ga4_test( $second instanceof WC_Order_Refund, 'Second partial refund is valid in WooCommerce' );
	$cleanup[] = $second->get_id();
	bsc_ga4_deliver_order_event( 'refund', $second->get_id(), 0 );
	ga4_test( 2 === count( $calls ), 'Revocation prevents further GA4 delivery' );
	delete_transient( $context['consent_key'] );
} finally {
	foreach ( array_reverse( $cleanup ) as $id ) {
		$record = wc_get_order( $id );
		if ( $record instanceof WC_Abstract_Order ) {
			$record->delete( true );
		}
	}
	$product->delete( true );
}
