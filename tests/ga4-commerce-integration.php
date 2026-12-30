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
$ga4_jobs = array();
add_filter( 'pre_as_schedule_single_action', static function ( $pre, $when, $hook, $args ) use ( &$ga4_jobs ): int {
	if ( 'bsc_ga4_deliver_order_event' === $hook ) {
		$ga4_jobs[] = $args;
	}
	return 1;
}, PHP_INT_MAX, 4 );
$calls = array();
$timeout = false;
add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) use ( &$calls, &$timeout ) {
		if ( 0 !== strpos( $url, 'https://www.google-analytics.com/mp/collect?' ) ) {
			return new WP_Error( 'local_analytics_test_network_blocked' );
		}
		$calls[] = json_decode( $args['body'], true );
		if ( $timeout ) {
			return new WP_Error( 'local_timeout', 'Simulated response timeout' );
		}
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
	$pending->update_meta_data( '_wc_order_attribution_source_type', 'referral' );
	$pending->update_meta_data( '_wc_order_attribution_utm_source', 'l.instagram.com' );
	$pending->update_meta_data( '_wc_order_attribution_device_type', 'Mobile' );
	$pending->save();
	$cod = $checkout_order( '2005-02-17 09:00:00', 'cod' );
	$cod->set_status( 'processing' );
	$cod->set_date_paid( '2005-02-17 09:30:00' );
	$cod->save();
	$verified = $checkout_order( '2005-02-16 09:00:00', 'wompi' );
	$verified->set_status( 'on-hold' );
	$verified->set_date_paid( '2005-02-17 10:00:00' );
	$verified->set_transaction_id( 'local-ga4-verified' );
	$verified->update_meta_data( '_wc_order_attribution_source_type', 'utm' );
	$verified->update_meta_data( '_wc_order_attribution_utm_source', 'instagram' );
	$verified->update_meta_data( '_wc_order_attribution_utm_medium', 'paid_social' );
	$verified->update_meta_data( '_wc_order_attribution_device_type', 'Mobile' );
	$verified->save();
	ga4_test( ! bsc_analytics_order_is_paid( $verified ), 'Wompi requires verified transaction evidence' );
	$verified->update_meta_data( '_bsc_wompi_approved_id', 'local-ga4-verified' );
	$verified->update_meta_data( '_bsc_payment_review_required', 'voided' );
	ga4_test( ! bsc_analytics_order_is_paid( $verified ) && ! bsc_ga4_order_trackable( $verified ), 'Voided payment is excluded while the stock decision is under review' );
	$verified->delete_meta_data( '_bsc_payment_review_required' );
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
	ga4_test( 2 === $summary['sales']['web_created'] && 1 === $summary['sales']['web_unverified'] && 0 === $summary['sales']['web_shipped'], 'Creation cohort separates orders without payment evidence' );
	ga4_test( 1 === $summary['sales']['web_refunds'] && 19000.0 === $summary['sales']['web_net'], 'Web net subtracts each dated partial refund exactly once' );
	$channels = $summary['sales']['channels'];
	$paid     = $channels['instagram_paid/mobile'];
	ga4_test( 1 === $summary['sales']['payments_with_source'] && 0 === $paid['created'] && 1 === $paid['payments'], 'Payment from an older order belongs to the payment period and original channel' );
	ga4_test( 19000.0 === $paid['gross'] - $paid['refunded'], 'Partial refund returns to the original channel and device' );
	ga4_test( 1 === $channels['instagram/mobile']['created'] && 0 === $channels['instagram/mobile']['confirmed'], 'A bare Instagram referral is not classified as an ad or a payment' );
	ga4_test( 1 === $channels['unknown/unknown']['created'] && 0 === $channels['unknown/unknown']['payments'], 'Missing attribution remains separate from direct and paid traffic' );
	$refund_day = bsc_metrics_period_sales( '2005-02-18', '2005-02-18' );
	ga4_test( 0.0 === $refund_day['channels']['instagram_paid/mobile']['gross'] && 5000.0 === $refund_day['channels']['instagram_paid/mobile']['refunded'], 'The daily channel table preserves negative cash flow' );
	ga4_test( 0 === $refund_day['checkout_orders'] && -5000.0 === $refund_day['web_net'], 'Refund-only periods preserve negative net cash flow' );
	ga4_test( 2 === $summary['top_products'][0]['purchases'] && 24000.0 === $summary['top_products'][0]['revenue'], 'Paid product units and revenue use persisted order line totals' );

	// The same SKU and the same ticket price can represent two distinct, purchasable options.
	$previous_cart = WC()->cart;
	try {
		WC()->cart = new class {
			public array $lines = array();
			public function get_cart(): array { return $this->lines; }
			public function needs_shipping(): bool { return false; }
		};
		$signatures = array();
		foreach ( array( 'rose-01', 'rose-02' ) as $option ) {
			$line = array(
				'data'                    => $product,
				'quantity'                => 2,
				'line_total'              => 24000,
				'bsc_product_variant_key' => $option,
			);
			WC()->cart->lines = array( $line );
			$data = bsc_ga4_checkout_data();
			$signatures[] = $data['cart'];
			ga4_test(
				$option === ( $data['ecommerce']['items'][0]['item_variant'] ?? '' )
				&& $data['ecommerce']['items'][0] === bsc_cart_event_item( $line, 2 )
				&& 24000.0 === $data['ecommerce']['value'],
				'Cart and checkout agree on option, quantity and net price for ' . $option
			);
		}
		ga4_test( 2 === count( array_unique( $signatures ) ), 'Same-price options have distinct checkout keys' );
		WC()->cart->lines[0]['bsc_workshop_slot'] = 'taller-1';
		ga4_test( 'taller-1' === bsc_ga4_get_cart_items()[0]['item_variant'], 'The workshop slot still takes priority' );
	} finally {
		WC()->cart = $previous_cart;
	}

	$order = $checkout_order( current_time( 'mysql' ), 'bacs' );
	foreach ( $order->get_items() as $line ) {
		$line->set_name( 'Personalized for synthetic@example.invalid' );
		$line->add_meta_data( '_bsc_product_variant_key', 'rose-02', true );
	}
	bsc_ga4_capture_order_context( $order );
	$order->save();
	$context = $order->get_meta( BSC_GA4_ORDER_CONTEXT, true );
	if ( class_exists( 'Wompi_Portal_Pagos_Main' ) ) {
		$original_settings = Wompi_Portal_Pagos_Main::$settings;
		Wompi_Portal_Pagos_Main::$settings['testmode'] = 'yes';
		$pending->update_meta_data( BSC_GA4_ORDER_CONTEXT, $context );
		bsc_ga4_capture_order_context( $pending );
		ga4_test( ! $pending->get_meta( BSC_GA4_ORDER_CONTEXT, true ), 'Switching checkout to sandbox clears any prior GA4 context' );
		Wompi_Portal_Pagos_Main::$settings = $original_settings;
	}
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
	ga4_test( ! isset( $params['coupon'] ) && ! str_contains( wp_json_encode( $params ), 'synthetic@example.invalid' ), 'GA4 excludes individual coupon codes and personalized order line labels' );
	ga4_test( 1 === count( $calls ) && 'purchase' === $calls[0]['events'][0]['name'] && 24000 === $params['value'] && 12000 === $params['items'][0]['price'], 'Server delivers a paid purchase once with the amount actually charged for items' );

	ga4_test( 'rose-02' === ( $params['items'][0]['item_variant'] ?? '' ), 'Verified purchase retains the selected option' );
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

	ga4_test( 'rose-02' === ( $event['params']['items'][0]['item_variant'] ?? '' ), 'WooCommerce partial refund identifies the returned option' );
	$full = $checkout_order( current_time( 'mysql' ), 'bacs' );
	$full->set_status( 'processing' );
	$full->set_date_paid( time() );
	$full->update_meta_data( BSC_GA4_ORDER_CONTEXT, $context );
	$full->save();
	bsc_ga4_deliver_order_event( 'purchase', $full->get_id(), 0 );
	$full_refund = wc_create_refund( array(
		'order_id'   => $full->get_id(),
		'amount'     => 24000,
		'line_items' => array( array_key_first( $full->get_items() ) => array( 'qty' => 2, 'refund_total' => 24000, 'refund_tax' => array() ) ),
	) );
	ga4_test( $full_refund instanceof WC_Order_Refund, 'Full refund succeeds locally without a gateway' );
	$cleanup[] = $full_refund->get_id();
	bsc_ga4_deliver_order_event( 'refund', $full_refund->get_id(), 0 );
	bsc_ga4_deliver_order_event( 'refund', $full_refund->get_id(), 1 );
	$full_event = $calls[3]['events'][0] ?? array();
	ga4_test( 4 === count( $calls ) && 'refund' === $full_event['name'] && 24000 === $full_event['params']['value']
		&& 2 === $full_event['params']['items'][0]['quantity']
		&& $calls[2]['events'][0]['params']['transaction_id'] === $full_event['params']['transaction_id'], 'Full refund sends the original transaction and two units once' );

	$timeout_refund = wc_create_refund( array( 'order_id' => $id, 'amount' => 1000 ) );
	ga4_test( $timeout_refund instanceof WC_Order_Refund, 'Timeout fixture keeps the WooCommerce refund' );
	$cleanup[] = $timeout_refund->get_id();
	$timeout = true;
	bsc_ga4_deliver_order_event( 'refund', $timeout_refund->get_id(), 0 );
	$timeout = false;
	bsc_ga4_deliver_order_event( 'refund', $timeout_refund->get_id(), 1 );
	ga4_test( 5 === count( $calls ) && 'unconfirmed' === wc_get_order( $timeout_refund->get_id() )->get_meta( BSC_GA4_DELIVERED, true ), 'A lost response leaves the refund for review without duplicating it' );

	$early = $checkout_order( current_time( 'mysql' ), 'bacs' );
	$early->set_status( 'processing' );
	$early->set_date_paid( time() );
	$early->update_meta_data( BSC_GA4_ORDER_CONTEXT, $context );
	$early->save();
	$quick = wc_create_refund( array( 'order_id' => $early->get_id(), 'amount' => 5000 ) );
	$cleanup[] = $quick->get_id();
	bsc_ga4_deliver_order_event( 'refund', $quick->get_id(), 0 );
	ga4_test( 5 === count( $calls ), 'A refund waits while the original purchase is still pending delivery' );
	bsc_ga4_deliver_order_event( 'purchase', $early->get_id(), 0 );
	bsc_ga4_deliver_order_event( 'refund', $quick->get_id(), 1 );
	ga4_test( 7 === count( $calls ) && 'purchase' === $calls[5]['events'][0]['name'] && 'refund' === $calls[6]['events'][0]['name'], 'Retry delivers the refund after its accepted purchase' );

	$older = wc_get_order( $early->get_id() );
	$older->set_date_created( time() - 8 * DAY_IN_SECONDS );
	$older->set_date_paid( time() - 7 * DAY_IN_SECONDS );
	$older->save();
	$late = wc_create_refund( array( 'order_id' => $older->get_id(), 'amount' => 3000 ) );
	$cleanup[] = $late->get_id();
	$older->set_created_via( 'admin' );
	$older->save();
	bsc_ga4_deliver_order_event( 'refund', $late->get_id(), 0 );
	ga4_test( 7 === count( $calls ), 'A non-web sale cannot emit a web refund' );
	$older->set_created_via( 'checkout' );
	$older->set_payment_method( 'wompi' );
	$older->set_transaction_id( 'test-approved' );
	$older->update_meta_data( '_bsc_wompi_approved_id', 'test-approved' );
	$older->update_meta_data( '_bsc_wompi_approved_environment', 'test' );
	$older->save();
	bsc_ga4_deliver_order_event( 'refund', $late->get_id(), 0 );
	ga4_test( 7 === count( $calls ) && ! bsc_analytics_order_is_paid( $older ), 'Sandbox evidence excludes a refund even if the current gateway has changed' );
	$older->set_payment_method( 'bacs' );
	ga4_test( ! bsc_analytics_order_is_paid( $older ), 'Changing a payment label cannot turn a sandbox approval into a sale' );
	$older->delete_meta_data( '_bsc_wompi_approved_environment' );
	$older->delete_meta_data( '_bsc_wompi_approved_id' );
	$older->set_transaction_id( '' );
	$older->save();
	bsc_ga4_deliver_order_event( 'refund', $late->get_id(), 0 );
	ga4_test( 8 === count( $calls ) && 'refund' === $calls[7]['events'][0]['name'], 'A new refund remains eligible a week after the original purchase' );

	set_transient( $context['consent_key'], 'denied', DAY_IN_SECONDS );
	$second = wc_create_refund( array( 'order_id' => $id, 'amount' => 5000 ) );
	ga4_test( $second instanceof WC_Order_Refund, 'Additional partial refund is valid in WooCommerce' );
	$cleanup[] = $second->get_id();
	bsc_ga4_deliver_order_event( 'refund', $second->get_id(), 0 );
	ga4_test( 8 === count( $calls ), 'Revocation prevents further GA4 delivery' );
	ga4_test( 'revoked' === bsc_metrics_delivery_state( $second, $order ), 'Report separates revocation from a technical failure' );

	// The gateway settings exist only in memory and all outbound calls are intercepted above.
	if ( isset( $original_settings ) ) {
		Wompi_Portal_Pagos_Main::$settings['testmode'] = 'no';
	}
	$checkout = $checkout_order( current_time( 'mysql' ), 'wompi' );
	$checkout->update_meta_data( BSC_GA4_ORDER_CONTEXT, $context );
	$_COOKIE['bsc_analytics_consent'] = 'denied';
	bsc_ga4_capture_order_context( $checkout );
	ga4_test( ! $checkout->get_meta( BSC_GA4_ORDER_CONTEXT ) && 'no_consent' === bsc_metrics_delivery_state( $checkout, $checkout ), 'Checkout retry cannot inherit old permission or IDs' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	ga4_test( ! bsc_ga4_allow_browser_purchase( $checkout ), 'Changing the preference after checkout cannot reconstruct an unconsented purchase' );
	bsc_ga4_capture_order_context( $checkout );
	ga4_test( 'no_receipt' === bsc_metrics_delivery_state( $checkout, $checkout ), 'No receipt is distinct from no permission' );
	$receipt = bin2hex( random_bytes( 16 ) );
	$_COOKIE['bsc_ga4_order_consent'] = $receipt;
	$receipt_key = bsc_ga4_receipt_key();
	unset( $_POST['bsc_ga4_client_id'], $_COOKIE['_ga'] );
	bsc_ga4_capture_order_context( $checkout );
	$checkout->save();
	$web_id = $checkout->get_id();
	$token = $checkout->get_meta( BSC_GA4_PENDING );
	ga4_test( is_array( get_transient( $token ) ) && 'no_client' === bsc_metrics_delivery_state( $checkout, $checkout ), 'Pending Wompi checkout is identifiable without a Google ID' );
	ga4_test( bsc_ga4_allow_browser_purchase( $checkout ), 'Valid receipt allows the browser fallback when Google becomes available only at confirmation' );
	$_COOKIE['_ga'] = 'GA1.1.321.1710000001';
	$_GET['key'] = 'invalid';
	bsc_ga4_on_wompi_receipt( $web_id );
	$_GET['key'] = $checkout->get_order_key();
	$_COOKIE['bsc_ga4_order_consent'] = bin2hex( random_bytes( 16 ) );
	bsc_ga4_on_wompi_receipt( $web_id );
	$_COOKIE['bsc_ga4_order_consent'] = $receipt;
	set_transient( $receipt_key, 'denied', DAY_IN_SECONDS );
	bsc_ga4_on_wompi_receipt( $web_id );
	ga4_test( ! bsc_ga4_allow_browser_purchase( $checkout ), 'The browser fallback respects revoked consent' );
	ga4_test( ! wc_get_order( $web_id )->get_meta( BSC_GA4_ORDER_CONTEXT ), 'A wrong order key, different receipt or revoked permission cannot restore IDs' );
	set_transient( $receipt_key, 'granted', DAY_IN_SECONDS );
	delete_transient( $token );
	bsc_ga4_on_wompi_receipt( $web_id );
	ga4_test( ! wc_get_order( $web_id )->get_meta( BSC_GA4_ORDER_CONTEXT ), 'Recovery stops when the short-lived checkout record expires' );
	unset( $_COOKIE['_ga'] );
	bsc_ga4_capture_order_context( $checkout );
	$checkout->save();
	$token = $checkout->get_meta( BSC_GA4_PENDING );
	$_COOKIE['_ga'] = 'GA1.1.321.1710000001';
	$ga4_jobs = array();
	bsc_ga4_on_wompi_receipt( $web_id );
	$ready = wc_get_order( $web_id );
	wp_register_script( 'bsc-wompi-widget', false, array(), null, true );
	wp_enqueue_script( 'bsc-wompi-widget' );
	$_GET['key'] = 'invalid';
	bsc_ga4_wompi_rendered( $web_id );
	ga4_test( 'checkout' === wc_get_order( $web_id )->get_meta( '_bsc_wompi_receipt_stage' ), 'Wrong order key cannot mark a Wompi receipt as prepared' );
	$_GET['key'] = $ready->get_order_key();
	bsc_ga4_wompi_rendered( $web_id );
	ga4_test( 'prepared' === wc_get_order( $web_id )->get_meta( '_bsc_wompi_receipt_stage' ), 'Correct receipt with enqueued widget records preparation without implying payment' );
	wp_dequeue_script( 'bsc-wompi-widget' );
	ga4_test( '321.1710000001' === ( bsc_ga4_server_context( $ready )['client_id'] ?? '' ) && ! get_transient( $token ) && ! $ga4_jobs, 'Late Google cookie attaches once to the correct order without counting a payment' );
	$tx = (object) array( 'id' => 'local-qa-' . $web_id, 'reference' => (string) $web_id, 'status' => 'PENDING', 'currency' => 'COP', 'amount_in_cents' => 2400000, 'payment_method_type' => 'NEQUI' );
	$_GET = $_COOKIE = $_POST = array();
	ga4_test( true === bsc_wompi_reconcile_transaction( $tx ) && ! $ga4_jobs, 'Pending Wompi transaction sends no purchase' );
	$tx->status = 'APPROVED';
	ga4_test( true === bsc_wompi_reconcile_transaction( $tx ) && in_array( array( 'purchase', $web_id, 0 ), $ga4_jobs, true ), 'Verified Wompi approval queues a purchase without a browser return' );
	$showroom = wc_get_order( $web_id );
	$showroom->update_meta_data( '_bsc_is_showroom_sale', 'yes' );
	ga4_test( ! bsc_ga4_order_trackable( $showroom ), 'An in-person sale cannot be counted as an online transaction' );
	bsc_wompi_reconcile_transaction( $tx );
	foreach ( $ga4_jobs as $args ) {
		do_action( 'bsc_ga4_deliver_order_event', ...$args );
	}
	bsc_ga4_deliver_order_event( 'purchase', $web_id, 1 );
	$payload = $calls[8]['events'][0]['params'] ?? array();
	ga4_test( 9 === count( $calls ) && $payload['transaction_id'] === (string) $ready->get_order_number() && 'COP' === $payload['currency'] && 24000 === $payload['value'] && '321.1710000001' === $calls[8]['client_id'] && ! empty( $payload['session_id'] ), 'Repeated Wompi approval and retry produce one consented COP purchase with the original session' );

	// Compare the very same verified fixture with DW-03. Never write to a warehouse
	// or request a refund from the provider in this local test.
	bsc_business_load();
	require_once dirname( __DIR__ ) . '/plugins/bsc-business/warehouse/bootstrap.php';
	$partial = wc_create_refund( array(
		'order_id'       => $web_id,
		'amount'         => 12000,
		'refund_payment' => false,
		'restock_items'  => false,
		'line_items'     => array( array_key_first( $ready->get_items() ) => array( 'qty' => 1, 'refund_total' => 12000 ) ),
	) );
	ga4_test( $partial instanceof WC_Order_Refund, 'Partial local refund is recorded without contacting Wompi' );
	$cleanup[] = $partial->get_id();
	for ( $pass = 1; $pass <= 3; ++$pass ) {
		bsc_wompi_reconcile_transaction( $tx );
		bsc_ga4_deliver_order_event( 'purchase', $web_id, 1 );
		bsc_ga4_deliver_order_event( 'refund', $partial->get_id(), 0 );
		$projection = BSC\Warehouse\Projector::project( wc_get_order( $web_id ) );
		$events = $projection['events'];
		$sale = $events[ $web_id . ':sale' ]['row'];
		$return = $events[ $web_id . ':refund-' . $partial->get_id() ]['row'];
		ga4_test( null === $projection['excluded'] && 2 === count( $events )
			&& 'wompi' === $sale['method'] && 'web' === $sale['channel'] && 1 === $sale['orders']
			&& $tx->amount_in_cents === $sale['cash'] && -1200000 === $return['cash']
			&& 0 === $return['orders'] && 0 === $sale['issues'] + $return['issues'],
			'One matching DW sale and one partial refund after replay ' . $pass );
		ga4_test( 10 === count( $calls ) && 'refund' === $calls[9]['events'][0]['name']
			&& $payload['transaction_id'] === $calls[9]['events'][0]['params']['transaction_id'],
			'One intercepted purchase and one linked refund after replay ' . $pass );
	}
} finally {
	if ( isset( $original_settings ) ) {
		Wompi_Portal_Pagos_Main::$settings = $original_settings;
	}
	if ( ! empty( $receipt_key ) ) {
		delete_transient( $receipt_key );
	}
	if ( ! empty( $token ) ) {
		delete_transient( $token );
	}
	if ( ! empty( $context['consent_key'] ) ) {
		delete_transient( $context['consent_key'] );
	}
	foreach ( array_reverse( $cleanup ) as $id ) {
		$record = wc_get_order( $id );
		if ( $record instanceof WC_Abstract_Order ) {
			$record->delete( true );
		}
	}
	// HPOS can leave refund lines after deleting their test order. Only touch this run's
	// private product and refund IDs, never historical fixtures or live orders.
	global $wpdb;
	$refund_lines = $wpdb->get_results( $wpdb->prepare(
		"SELECT i.order_item_id, i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
		 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
		 WHERE m.meta_key = '_product_id' AND m.meta_value = %s AND i.order_item_name IN (%s, %s)",
		(string) $product->get_id(),
		$product->get_name(),
		'Personalized for synthetic@example.invalid'
	) );
	foreach ( $refund_lines as $row ) {
		if ( in_array( (int) $row->order_id, $cleanup, true ) && ! wc_get_order( (int) $row->order_id )
			&& wc_get_order_item_meta( (int) $row->order_item_id, '_refunded_item_id', true ) ) {
			wc_delete_order_item( (int) $row->order_item_id );
		}
	}
	$product->delete( true );
}
