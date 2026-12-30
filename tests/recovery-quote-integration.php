<?php
/**
 * Real local WooCommerce checks for the pending-order resume gate. Disposable
 * user/product/orders/coupon; Wompi HTTP is stubbed with pre_http_request and mail
 * is intercepted. Nothing is ever sent or charged.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) { exit( 1 ); }
require_once dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) { exit( 1 ); }

require_once dirname( __DIR__ ) . '/inc/recovery-order-claim.php';
require_once dirname( __DIR__ ) . '/inc/recovery-quote.php';

add_filter( 'pre_wp_mail', static function () { $GLOBALS['mails'] = ( $GLOBALS['mails'] ?? 0 ) + 1; return true; }, PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'bsc_abandoned_cart_email_consent', '__return_true' );
add_filter( 'bsc_cart_reminder_allowed', '__return_true' );
add_action( 'bsc_cart_reminder_outcome', '__return_null' );

$GLOBALS['http_calls']  = 0;
$GLOBALS['wompi_reply'] = array();
$GLOBALS['on_http']     = null;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( ! str_contains( $url, 'wompi.co' ) ) {
		return new WP_Error( 'blocked_in_test', 'No real HTTP in tests' );
	}
	++$GLOBALS['http_calls'];
	if ( is_callable( $GLOBALS['on_http'] ) ) {
		( $GLOBALS['on_http'] )();
	}
	$reply = $GLOBALS['wompi_reply'];
	if ( 'error' === $reply ) {
		return new WP_Error( 'http_request_failed', 'down' );
	}
	return array( 'headers' => array(), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'body' => wp_json_encode( $reply ) );
}, PHP_INT_MAX, 3 );

$cleanup = array( 'orders' => array(), 'users' => array(), 'products' => array(), 'coupons' => array() );
function rq_check( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( 'FAIL ' . $label ); }
	echo 'PASS ' . $label . PHP_EOL;
}
function rq_tx( string $status, int $order_id, string $id = 'rq-tx-1' ): array {
	return array( 'data' => array( array( 'id' => $id, 'status' => $status, 'reference' => (string) $order_id ) ) );
}
function rq_order( int $user_id, WC_Product $product, int $qty, int $shipping, ?WC_Coupon $coupon = null, string $city = 'Bogotá' ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $user_id ) );
	$GLOBALS['cleanup']['orders'][] = $order->get_id();
	$order->add_product( $product, $qty );
	$order->set_payment_method( 'wompi' );
	$order->set_shipping_city( $city );
	$order->set_shipping_state( 'DC' );
	$order->set_shipping_country( 'CO' );
	$order->set_billing_email( get_userdata( $user_id )->user_email );
	if ( $shipping > 0 ) {
		$fee = new WC_Order_Item_Shipping();
		$fee->set_method_title( 'Envío' );
		$fee->set_total( $shipping );
		$order->add_item( $fee );
	}
	if ( $coupon ) {
		$order->apply_coupon( $coupon );
	}
	$order->calculate_totals( false );
	$order->set_status( 'pending' );
	$order->save();
	return wc_get_order( $order->get_id() );
}

try {
	$suffix  = strtolower( wp_generate_password( 10, false ) );
	$user_id = wp_insert_user( array( 'user_login' => 'qa-rq-' . $suffix, 'user_email' => 'qa-rq-' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password( 32 ), 'role' => 'customer' ) );
	if ( is_wp_error( $user_id ) ) { throw new RuntimeException( 'user' ); }
	$cleanup['users'][] = $user_id;

	$product = new WC_Product_Simple();
	$product->set_name( 'QA recuperación ' . $suffix );
	$product->set_regular_price( '150000' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 10 );
	$product->set_tax_status( 'none' );
	$product->set_status( 'publish' );
	$product->save();
	$cleanup['products'][] = $product->get_id();

	$coupon = new WC_Coupon();
	$coupon->set_code( 'qa-rq-' . $suffix );
	$coupon->set_discount_type( 'fixed_cart' );
	$coupon->set_amount( 20000 );
	$coupon->save();
	$cleanup['coupons'][] = $coupon->get_id();

	$totals = 'bsc_order_recovery_readonly_totals';
	$tax_on = wc_tax_enabled() && wc_prices_include_tax();
	echo 'INFO price-inclusive tax in this install: ' . ( $tax_on ? 'yes' : 'no' ) . PHP_EOL;

	// 1. Quote: shipping, free shipping at the threshold, and a live coupon.
	$small = rq_order( $user_id, $product, 1, 10000 );
	$q     = $totals( $small, array( array() ) );
	rq_check( true === $q['shipping_valid'] && 160000 === $q['total_minor'], 'Bogotá order under 300.000 quotes goods plus current shipping' );
	$free = rq_order( $user_id, $product, 2, 0 );
	$q    = $totals( $free, array( array() ) );
	rq_check( 300000 === $q['total_minor'], 'order at exactly 300.000 ships free' );
	$disc = rq_order( $user_id, $product, 2, 10000, $coupon );
	$q    = $totals( $disc, array( array() ) );
	rq_check( 290000 === $q['total_minor'] && 290000 === (int) $disc->get_total(), 'discount brings goods under the threshold: shipping returns' );
	$nat  = rq_order( $user_id, $product, 1, 18000, null, 'Medellín' );
	$nat->set_shipping_state( 'ANT' );
	$nat->save();
	$q = $totals( wc_get_order( $nat->get_id() ), array( array() ) );
	rq_check( 168000 === $q['total_minor'], 'national destination uses the national rate' );

	// 2. Stale shipping stored in the order is detected through the full gate.
	$stale = rq_order( $user_id, $product, 1, 0 );
	$gate  = bsc_order_recovery_prepare_reminder( $stale->get_id(), $totals, null, static fn() => 'none' );
	rq_check( array( 'send' => false, 'reason' => 'quote_changed' ) === $gate, 'historical total without shipping no longer matches the current quote' );

	// 3. Fail closed on unknown pieces.
	$coupon->set_date_expires( time() - DAY_IN_SECONDS );
	$coupon->save();
	$q = $totals( wc_get_order( $disc->get_id() ), array( array() ) );
	rq_check( false === $q['shipping_valid'], 'an expired coupon blocks the quote' );
	$coupon->set_date_expires( null );
	$coupon->save();
	$nodest = rq_order( $user_id, $product, 1, 10000 );
	$nodest->set_shipping_city( '' );
	$nodest->set_shipping_state( '' );
	$nodest->save();
	rq_check( false === $totals( wc_get_order( $nodest->get_id() ), array( array() ) )['shipping_valid'], 'missing destination blocks the quote' );

	// 4. Wompi status, stubbed.
	$order_id = $small->get_id();
	$GLOBALS['wompi_reply'] = array( 'data' => array() );
	rq_check( 'none' === bsc_order_recovery_wompi_status( wc_get_order( $order_id ) ), 'Wompi with no transaction for the order is none' );
	$GLOBALS['wompi_reply'] = rq_tx( 'DECLINED', $order_id );
	rq_check( 'final_failed' === bsc_order_recovery_wompi_status( wc_get_order( $order_id ) ), 'a declined transaction is final' );
	foreach ( array( 'APPROVED' => 'approved', 'PENDING' => 'pending', 'WEIRD' => 'unavailable' ) as $status => $expected ) {
		$GLOBALS['wompi_reply'] = rq_tx( $status, $order_id );
		rq_check( $expected === bsc_order_recovery_wompi_status( wc_get_order( $order_id ) ), "Wompi $status maps to $expected" );
	}
	$GLOBALS['wompi_reply'] = rq_tx( 'DECLINED', $order_id + 1 );
	rq_check( 'unavailable' === bsc_order_recovery_wompi_status( wc_get_order( $order_id ) ), 'a transaction for another order is not trusted' );
	$GLOBALS['wompi_reply'] = 'error';
	rq_check( 'unavailable' === bsc_order_recovery_wompi_status( wc_get_order( $order_id ) ), 'Wompi outage is unavailable' );

	$mails_before = (int) ( $GLOBALS['mails'] ?? 0 );

	// 5. Full gate: the status is queried right before the reminder.
	$GLOBALS['wompi_reply'] = array( 'data' => array() );
	$calls = $GLOBALS['http_calls'];
	$gate  = bsc_order_recovery_prepare_reminder( $order_id, $totals );
	rq_check( array( 'send' => true, 'reason' => 'eligible' ) === $gate && $GLOBALS['http_calls'] === $calls + 1, 'eligible order triggers exactly one live Wompi query' );
	$GLOBALS['wompi_reply'] = rq_tx( 'APPROVED', $order_id );
	rq_check( array( 'send' => false, 'reason' => 'payment_approved' ) === bsc_order_recovery_prepare_reminder( $order_id, $totals ), 'Wompi approval not yet reconciled blocks the reminder' );
	$GLOBALS['wompi_reply'] = rq_tx( 'PENDING', $order_id );
	rq_check( array( 'send' => false, 'reason' => 'payment_uncertain' ) === bsc_order_recovery_prepare_reminder( $order_id, $totals ), 'pending bank transfer blocks the reminder' );
	$GLOBALS['wompi_reply'] = 'error';
	rq_check( array( 'send' => false, 'reason' => 'wompi_unavailable' ) === bsc_order_recovery_prepare_reminder( $order_id, $totals ), 'unknown payment state blocks the reminder' );
	$calls = $GLOBALS['http_calls'];
	rq_check( false === bsc_order_recovery_prepare_reminder( rq_order( $user_id, $product, 1, 0 )->get_id(), $totals )['send'] && $GLOBALS['http_calls'] === $calls, 'an ineligible order never reaches Wompi' );

	rq_check( (int) ( $GLOBALS['mails'] ?? 0 ) === $mails_before, 'the gate itself sends no mail' );

	// 6. Concurrent approval while Wompi is being queried: order is paid in the middle.
	$race = rq_order( $user_id, $product, 1, 10000 );
	$GLOBALS['wompi_reply'] = array( 'data' => array() );
	$GLOBALS['on_http']     = static function () use ( $race ): void {
		$other = wc_get_order( $race->get_id() );
		$other->set_transaction_id( 'rq-race-tx' );
		$other->payment_complete( 'rq-race-tx' );
	};
	$gate = bsc_order_recovery_prepare_reminder( $race->get_id(), $totals );
	$GLOBALS['on_http'] = null;
	rq_check( false === $gate['send'] && 'payment_approved' === $gate['reason'], 'order paid during the Wompi query is blocked, no reminder' );
	$after = wc_get_order( $race->get_id() );
	rq_check( 'rq-race-tx' === $after->get_transaction_id() && $after->get_date_paid() && '' === bsc_order_recovery_issue_claim( $after, true, $q, time() ), 'no new claim or second payment path exists for the paid order' );
	echo "Recovery quote integration checks passed\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . PHP_EOL );
	$GLOBALS['failed'] = true;
} finally {
	foreach ( $cleanup['orders'] as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }
	foreach ( $cleanup['coupons'] as $id ) { wp_delete_post( $id, true ); }
	foreach ( $cleanup['products'] as $id ) { $p = wc_get_product( $id ); if ( $p ) { $p->delete( true ); } }
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $cleanup['users'] as $id ) { wp_delete_user( $id ); }
	if ( ! empty( $GLOBALS['failed'] ) ) { exit( 1 ); }
}
