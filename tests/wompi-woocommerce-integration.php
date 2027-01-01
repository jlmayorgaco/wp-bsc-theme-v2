<?php
/**
 * Wompi regression using real local WooCommerce/HPOS, inventory, points and queues.
 * The authoritative API is intercepted; no transaction is created at Wompi.
 * Run only through a local bootstrap with BSC_LOCAL_INTEGRATION=1.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) { exit( 1 ); }
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'qa_offline' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
require_once dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) { exit( 1 ); }

add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
$qa_orders = array();
$qa_transactions = array();
$qa_api_calls = 0;
$qa_api_fail = false;
$qa_checks = 0;
$qa_settings = Wompi_Portal_Pagos_Main::$settings;
$qa_original_query = $GLOBALS['wp_query'] ?? null;
$qa_original_get = $_GET;
$qa_secret = 'local-only-integration-' . wp_generate_password( 20, false );
Wompi_Portal_Pagos_Main::$settings['testmode'] = 'yes';
Wompi_Portal_Pagos_Main::$settings['test_event_secret_key'] = $qa_secret;
$qa_inbox_key = bsc_wompi_inbox_key();
if ( 'bsc_wompi_inbox_v1_test' !== $qa_inbox_key ) { throw new RuntimeException( 'Sandbox required.' ); }
$qa_prior_inbox = get_option( $qa_inbox_key, null );
$qa_prior_count = array( get_option( 'bsc_ops_check_wompi_open_enabled', null ), get_option( BSC_WOMPI_OPEN_BUCKETS, null ) );

function bsc_qa_check( bool $passed, string $message ): void {
	++$GLOBALS['qa_checks'];
	if ( ! $passed ) { throw new RuntimeException( $message ); }
	echo 'PASS ' . $message . PHP_EOL;
}
function bsc_qa_stock(): int {
	wp_cache_delete( $GLOBALS['qa_product_id'], 'post_meta' );
	return BSC_Stock::get_total_stock( $GLOBALS['qa_product_id'] );
}
function bsc_qa_order(): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $GLOBALS['qa_user_id'] ) );
	if ( is_wp_error( $order ) ) { throw new RuntimeException( 'Could not create disposable order.' ); }
	$GLOBALS['qa_orders'][] = $order->get_id();
	$order->set_payment_method( 'wompi' );
	$order->set_currency( 'COP' );
	$order->set_billing_email( 'local-qa@example.invalid' );
	$order->update_meta_data( '_bsc_local_payment_qa', '1' );
	$order->add_product( wc_get_product( $GLOBALS['qa_product_id'] ), 1 );
	$order->calculate_totals();
	$order->save();
	$reserved = BSC_Order_Stock::allocate( $order->get_id(), false );
	if ( is_wp_error( $reserved ) ) { throw new RuntimeException( 'Disposable stock reservation failed.' ); }
	return wc_get_order( $order->get_id() );
}
function bsc_qa_transaction( WC_Order $order, string $status = 'APPROVED', string $suffix = '' ): object {
	$id = 'local-qa-' . $order->get_id() . $suffix;
	$tx = (object) array( 'id' => $id, 'reference' => (string) $order->get_id(), 'status' => $status, 'amount_in_cents' => (int) round( (float) $order->get_total() * 100 ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
	$GLOBALS['qa_transactions'][ $id ] = $tx;
	return $tx;
}
function bsc_qa_event( object $tx ): string {
	$event = (object) array( 'event' => 'transaction.updated', 'environment' => 'test', 'timestamp' => time(), 'data' => (object) array( 'transaction' => $tx ), 'signature' => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ) );
	$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $GLOBALS['qa_secret'] );
	return wp_json_encode( $event );
}
function bsc_qa_verify_note_count( int $id ): int {
	$notes = wc_get_order_notes( array( 'order_id' => $id, 'limit' => 100 ) );
	return count( array_filter( $notes, static function ( $note ) { return str_contains( $note->content, 'Pago Wompi verificado.' ); } ) );
}
function bsc_qa_fake_api( $pre, $args, $url ) {
	$search = preg_match( '{^https://sandbox\.wompi\.co/v1/transactions\?reference=(\d+)$}D', $url, $query );
	if ( ! $search && ! preg_match( '{^https://sandbox\.wompi\.co/v1/transactions/(local-qa-[a-zA-Z0-9_-]+)$}D', $url, $match ) ) { return new WP_Error( 'local_wompi_test_network_blocked' ); }
	++$GLOBALS['qa_api_calls'];
	if ( 'GET' !== $args['method'] || empty( $args['sslverify'] ) || ! str_starts_with( $args['headers']['Authorization'] ?? '', 'Bearer prv_test_' ) ) { throw new RuntimeException( 'Expected a verified read-only Sandbox request.' ); }
	if ( $GLOBALS['qa_api_fail'] ) { return new WP_Error( 'qa_api_unavailable' ); }
	$data = $search ? array_values( array_filter( $GLOBALS['qa_transactions'], static fn( $tx ) => $tx->reference === $query[1] ) ) : ( $GLOBALS['qa_transactions'][ $match[1] ] ?? null );
	return array( 'headers' => array(), 'body' => wp_json_encode( array( 'data' => $data ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
}
add_filter( 'pre_http_request', 'bsc_qa_fake_api', PHP_INT_MAX, 3 );

function bsc_qa_control( WC_Order $order, string $nonce, string $step, int $seq ): array {
	$original = $_POST;
	$_POST = array( 'order' => (string) $order->get_id(), 'step' => $step, 'page' => (string) $GLOBALS['qa_page'], 'seq' => (string) $seq, 'nonce' => $nonce );
	$stop = static fn() => static function () { throw new RuntimeException( 'qa_json_stop' ); };
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $stop );
	ob_start();
	try {
		bsc_wompi_control();
	} catch ( RuntimeException $ex ) {
		if ( 'qa_json_stop' !== $ex->getMessage() ) { throw $ex; }
	} finally {
		$output = ob_get_clean();
		$_POST = $original;
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $stop );
	}
	return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
}

$product = new WC_Product_Simple();
$product->set_name( 'Disposable Wompi integration QA' );
$product->set_status( 'private' );
$product->set_regular_price( 10000 );
$product->update_meta_data( '_bsc_local_payment_qa', '1' );
$product->save();
$qa_product_id = $product->get_id();
update_post_meta( $qa_product_id, '_stock_bodega', 40 );
update_post_meta( $qa_product_id, '_stock_tienda', 0 );
BSC_Stock::sync_stock_status( $qa_product_id );
$qa_user_id = wp_insert_user( array( 'user_login' => 'payment-qa-' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password( 32 ), 'user_email' => 'payment-qa-' . time() . '@example.invalid', 'role' => 'customer' ) );
if ( is_wp_error( $qa_user_id ) ) { wp_delete_post( $qa_product_id, true ); throw new RuntimeException( 'Could not create disposable customer.' ); }

try {
	$_GET = array(); // No browser return participates in webhook tests.
	$qa_page = time();
	$order = bsc_qa_order();
	$order->set_created_via( 'checkout' );
	$order->save();
	$id = $order->get_id();
	bsc_wompi_plan_checks( $id );
	foreach ( array( 600, 4 * HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $delay ) {
		bsc_qa_check( wp_next_scheduled( 'bsc_wompi_check_order', array( $id, 'test', $delay ) ) > time(), 'Scheduled private check for unpaid checkout at ' . $delay . 's' );
	}
	$nonce = wp_create_nonce( bsc_wompi_launch_nonce( $order ) );
	bsc_qa_check( ! bsc_qa_control( $order, $nonce, 'launch', 1 )['success'], 'A different session cannot launch an account order' );
	wp_set_current_user( $qa_user_id );
	$nonce = wp_create_nonce( bsc_wompi_launch_nonce( $order ) );
	bsc_qa_check( ! bsc_qa_control( $order, 'invalid', 'launch', 1 )['success'], 'Invalid nonce blocked' );
	bsc_qa_check( 'ok' === bsc_qa_control( $order, $nonce, 'launch', 1 )['data']['state'] && 'busy' === bsc_qa_control( $order, $nonce, 'launch', 2 )['data']['state'], 'Real HPOS launch lock stops a second tab' );
	$_COOKIE['bsc_analytics_consent'] = 'denied';
	bsc_qa_check( ! bsc_qa_control( $order, $nonce, 'opening', 3 )['success'] && ! wc_get_order( $id )->get_meta( '_bsc_wompi_browser_stage' ), 'Denial prevents browser history' );
	$_COOKIE['bsc_analytics_consent'] = 'granted';
	bsc_qa_control( $order, $nonce, 'closed', 6 );
	bsc_qa_control( $order, $nonce, 'opening', 4 );
	bsc_qa_check( 'closed' === wc_get_order( $id )->get_meta( '_bsc_wompi_browser_stage' )['step'] && ! bsc_qa_control( $order, $nonce, 'APPROVED', 7 )['success'], 'Late signals cannot overwrite a closure or set payment status' );
	unset( $_COOKIE['bsc_analytics_consent'] );
	// WEB-04: without consent a failure is counted only in aggregate, and only when the owner enables it.
	$qa_count_before = get_option( BSC_WOMPI_OPEN_BUCKETS, array() );
	$qa_stage = wc_get_order( $id )->get_meta( '_bsc_wompi_browser_stage' );
	delete_option( 'bsc_ops_check_wompi_open_enabled' );
	bsc_qa_check( ! bsc_store_health_component_enabled( 'wompi_open' ) && ! bsc_qa_control( $order, $nonce, 'load_error', 8 )['success'] && $qa_count_before === get_option( BSC_WOMPI_OPEN_BUCKETS, array() ), 'The open-failure count starts off and then rejects signals without consent' );
	update_option( 'bsc_ops_check_wompi_open_enabled', 1, false );
	bsc_qa_check( ! bsc_qa_control( $order, $nonce, 'opening', 9 )['success'] && ! bsc_qa_control( $order, $nonce, 'closed', 10 )['success'], 'Only failures are accepted without consent' );
	bsc_qa_check( bsc_qa_control( $order, $nonce, 'load_error', 11 )['success'] && bsc_qa_control( $order, $nonce, 'open_error', 12 )['success'], 'Failure signals are accepted for the count' );
	$qa_row = get_option( BSC_WOMPI_OPEN_BUCKETS, array() )[ gmdate( 'YmdH' ) ] ?? array();
	$qa_old = $qa_count_before[ gmdate( 'YmdH' ) ] ?? array();
	bsc_qa_check( 1 === ( $qa_row['load_error|desktop'] ?? 0 ) - ( $qa_old['load_error|desktop'] ?? 0 ) && 1 === ( $qa_row['open_error|desktop'] ?? 0 ) - ( $qa_old['open_error|desktop'] ?? 0 ), 'Each failure adds one to its hourly aggregate' );
	bsc_qa_check( ! preg_match( '/' . $id . '|example\.invalid|local-qa/', wp_json_encode( get_option( BSC_WOMPI_OPEN_BUCKETS ) ) ) && $qa_stage === wc_get_order( $id )->get_meta( '_bsc_wompi_browser_stage' ), 'The count keeps no order, customer or browser history' );
	bsc_qa_check( 'warning' === bsc_store_health_check_wompi_open( array( 'wompi_open_warning' => 2, 'wompi_open_critical' => 100000 ) )['status'], 'Store health raises the alert from the aggregate' );
	delete_transient( bsc_rate_limit_key( 'wompi_signal' ) );
	delete_transient( bsc_rate_limit_key( 'wompi_launch' ) );
	wp_set_current_user( 0 );
	$tx = bsc_qa_transaction( $order );
	bsc_wompi_check_order( $id, 'test', 600 );
	bsc_qa_check( 'approved' === wc_get_order( $id )->get_meta( '_bsc_wompi_observed_hold' ) && isset( bsc_wompi_inbox_rows()[ $tx->id ] ) && ! wc_get_order( $id )->is_paid(), 'Approval found without a return or webhook raises a cash alert before exact lookup' );
	bsc_wompi_retry_transaction( $tx->id, $id, 0, 'test' );
	bsc_qa_check( wc_get_order( $id )->is_paid() && ! bsc_wompi_inbox_rows()[ $tx->id ]['review'], 'Exact lookup settles once and clears cash alert' );
	$order = bsc_qa_order();
	$tx = bsc_qa_transaction( $order );
	$tx->payment_link_id = 'qa-link';
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && 'link' === bsc_wompi_inbox_rows()[ $tx->id ]['channel'] && ! wc_get_order( $order->get_id() )->is_paid(), 'Link with an identical order number remains independent in real WooCommerce' );
	require_once dirname( __DIR__ ) . '/admin/bsc-wompi-page.php';
	wp_set_current_user( $qa_user_id );
	bsc_qa_check( ! bsc_wompi_manage(), 'Customer cannot view cash operations' );
	$qa_operator = static fn( $caps ) => array_merge( $caps, array( 'manage_woocommerce' => true, 'edit_shop_orders' => true ) );
	add_filter( 'user_has_cap', $qa_operator );
	ob_start();
	try {
		bsc_wompi_page();
	} finally {
		$html = ob_get_clean();
		remove_filter( 'user_has_cap', $qa_operator );
		wp_set_current_user( 0 );
	}
	bsc_qa_check( str_contains( $html, $tx->id ) && str_contains( $html, 'Enlace independiente' ) && ! str_contains( $html, $order->get_billing_email() ) && ! str_contains( $html, $order->get_order_key() ), 'Private cash page displays the link without contact details or payment URL' );
	$order = bsc_qa_order();
	$tx = bsc_qa_transaction( $order );
	$stock = bsc_qa_stock();
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ), 'Backend event completes a real HPOS order without browser return' );
	$paid = wc_get_order( $order->get_id() );
	bsc_qa_check( $paid->is_paid() && $paid->get_date_paid() && $paid->get_transaction_id() === $tx->id && $paid->get_meta( '_bsc_wompi_approved_id' ) === $tx->id, 'Payment state, date, ID and verification marker persist in MySQL' );
	bsc_qa_check( 'test' === $paid->get_meta( '_bsc_wompi_approved_environment', true ) && ! bsc_analytics_order_is_paid( $paid ), 'A sandbox approval remains a valid WooCommerce payment but is excluded from sales analytics' );
	$points = bsc_bp_get_balance( $qa_user_id );
	bsc_qa_check( $points > 0 && bsc_qa_stock() === $stock, 'Payment awards points and keeps the existing stock deduction' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && bsc_qa_stock() === $stock && bsc_bp_get_balance( $qa_user_id ) === $points && 1 === bsc_qa_verify_note_count( $order->get_id() ), 'Duplicate event repeats neither stock, points nor verification notes' );
	$mail_count = 0;
	$mail_counter = static function ( $pre ) use ( &$mail_count ) { ++$mail_count; return true; };
	add_filter( 'pre_wp_mail', $mail_counter, PHP_INT_MAX );
	bsc_order_email_job( $order->get_id(), 'processing' );
	$first_mail_count = $mail_count;
	bsc_order_email_job( $order->get_id(), 'processing' );
	remove_filter( 'pre_wp_mail', $mail_counter, PHP_INT_MAX );
	bsc_qa_check( 1 === $first_mail_count && $mail_count === $first_mail_count, 'Real email dispatcher sends once; transport is intercepted' );

	$conflict = bsc_qa_transaction( $paid, 'APPROVED', '-second' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $conflict ) ) && wc_get_order( $paid->get_id() )->get_transaction_id() === $tx->id && 'multiple_approved_transactions' === wc_get_order( $paid->get_id() )->get_meta( '_bsc_payment_review_required' ), 'Conflicting approval preserves the accepted transaction for review' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order );
	$bad = json_decode( bsc_qa_event( $tx ) ); $bad->signature->checksum = str_repeat( '0', 64 );
	$calls = $qa_api_calls;
	bsc_qa_check( 400 === bsc_wompi_process_webhook( 'POST', wp_json_encode( $bad ) ) && $calls === $qa_api_calls && ! wc_get_order( $order->get_id() )->get_date_paid(), 'Invalid signature never reaches the API or marks the order paid' );
	$qa_api_fail = true;
	bsc_qa_check( 503 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && ! wc_get_order( $order->get_id() )->get_meta( '_bsc_wompi_approved_id' ), 'A real WordPress HTTP failure returns 503 without recording approval' );
	$retry_args = array( $tx->id, 0, 0, 'test' );
	bsc_qa_check( as_has_scheduled_action( 'bsc_wompi_retry_transaction', $retry_args, 'bsc-wompi' ), 'Retry is durable in the real Action Scheduler database' );
	$qa_api_fail = false;
	bsc_wompi_retry_transaction( ...$retry_args );
	bsc_qa_check( wc_get_order( $order->get_id() )->is_paid(), 'Background worker recovers payment without a browser' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order );
	$failing_order_id = $order->get_id();
	$fault = static function ( $id ) use ( $failing_order_id ) { if ( $id === $failing_order_id ) { throw new RuntimeException( 'Synthetic local persistence failure' ); } };
	add_action( 'woocommerce_pre_payment_complete', $fault, PHP_INT_MAX );
	try { $result = bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ); } finally { remove_action( 'woocommerce_pre_payment_complete', $fault, PHP_INT_MAX ); }
	bsc_qa_check( 503 === $result && ! wc_get_order( $order->get_id() )->get_meta( '_bsc_wompi_approved_id' ), 'Actual WooCommerce payment_complete exception is not acknowledged as success' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && wc_get_order( $order->get_id() )->is_paid(), 'Retry completes payment after a WooCommerce exception' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order );
	$order->update_status( 'processing' ); $order = wc_get_order( $order->get_id() );
	$order->update_status( 'shipped' );
	$stock = bsc_qa_stock();
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ), 'Late approval can attach to a manually fulfilled order' );
	$late = wc_get_order( $order->get_id() );
	bsc_qa_check( 'shipped' === $late->get_status() && $tx->id === $late->get_transaction_id() && $stock === bsc_qa_stock(), 'Late verification preserves shipment and does not deduct stock again' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order );
	$order->update_status( 'cancelled' );
	$stock = bsc_qa_stock();
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && wc_get_order( $order->get_id() )->is_paid() && bsc_qa_stock() === $stock - 1, 'A late valid payment recovers a cancelled order and allocates stock once' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order, 'PENDING' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && ! wc_get_order( $order->get_id() )->get_date_paid(), 'Pending API state does not imply payment' );
	$tx->status = 'APPROVED';
	bsc_wompi_retry_transaction( $tx->id, $order->get_id(), 0, 'test' );
	bsc_qa_check( wc_get_order( $order->get_id() )->is_paid(), 'Pending-to-approved transition is recovered by the worker' );

	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order );
	$GLOBALS['wp_query'] = new WP_Query();
	$GLOBALS['wp_query']->set( 'order-received', $order->get_id() );
	$_GET = array( 'id' => $tx->id, 'key' => $order->get_order_key() );
	bsc_maybe_complete_wompi_return();
	bsc_qa_check( wc_get_order( $order->get_id() )->is_paid(), 'Native return with id/key works without the custom marker in real WordPress' );
	$before_reservation = bsc_qa_stock();
	$order = bsc_qa_order();
	$tx = bsc_qa_transaction( $order, 'DECLINED' );
	$GLOBALS['wp_query']->set( 'order-received', $order->get_id() );
	$_GET = array( 'id' => $tx->id, 'key' => $order->get_order_key() );
	bsc_maybe_complete_wompi_return();
	bsc_qa_check( 'failed' === wc_get_order( $order->get_id() )->get_status() && $before_reservation === bsc_qa_stock(), 'Immediate decline on first return releases the reservation before any webhook' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && $before_reservation === bsc_qa_stock(), 'Duplicate decline does not release a second unit' );
	$order = bsc_qa_order(); $tx = bsc_qa_transaction( $order, 'PENDING' );
	$GLOBALS['wp_query']->set( 'order-received', $order->get_id() );
	$_GET = array( 'id' => $tx->id, 'key' => $order->get_order_key() );
	$stock = bsc_qa_stock();
	bsc_maybe_complete_wompi_return();
	$waiting = wc_get_order( $order->get_id() );
	bsc_qa_check( ! apply_filters( 'woocommerce_cancel_unpaid_order', true, $waiting ), 'WooCommerce cannot expire a verified pending transfer while reconciliation is active' );
	bsc_qa_check( ! apply_filters( 'woocommerce_cancel_unpaid_order', false, $waiting ), 'A previous veto is preserved' );
	$old = clone $waiting;
	$old->update_meta_data( '_bsc_wompi_pending_at', time() - DAY_IN_SECONDS );
	bsc_qa_check( apply_filters( 'woocommerce_cancel_unpaid_order', true, $old ), 'An unresolved transfer cannot reserve inventory forever' );
	$old->update_meta_data( '_bsc_wompi_pending_at', time() + 200 );
	bsc_qa_check( apply_filters( 'woocommerce_cancel_unpaid_order', true, $old ), 'A future timestamp cannot extend a hold' );
	$old->update_meta_data( '_bsc_wompi_pending_at', time() );
	$old->delete_meta_data( '_bsc_wompi_pending_id' );
	bsc_qa_check( apply_filters( 'woocommerce_cancel_unpaid_order', true, $old ), 'A cart without a verified pending ID expires normally' );
	$old->update_meta_data( '_bsc_wompi_pending_id', $tx->id );
	$old->set_payment_method( 'bacs' );
	bsc_qa_check( apply_filters( 'woocommerce_cancel_unpaid_order', true, $old ), 'Other payment gateways are unchanged' );
	bsc_qa_check( bsc_wompi_waiting_for_bank( $waiting ) && $stock === bsc_qa_stock() && ! $waiting->get_date_paid(), 'A verified pending return prevents repeat checkout without marking as paid or adjusting stock' );
	$waiting->update_meta_data( '_bsc_stock_reservation_expires', time() - 1 );
	$waiting->save_meta_data();
	$args = array( $waiting->get_id() );
	wp_clear_scheduled_hook( 'bsc_expire_stock_reservation', $args );
	$deadline = (int) $waiting->get_meta( '_bsc_wompi_pending_at' ) + array_sum( BSC_WOMPI_RETRY_DELAYS );
	BSC_Order_Stock::expire( $waiting->get_id() );
	BSC_Order_Stock::expire( $waiting->get_id() );
	bsc_qa_check( $stock === bsc_qa_stock() && $deadline === wp_next_scheduled( 'bsc_expire_stock_reservation', $args ), 'Stock expiry preserves the reservation only until the original bank deadline' );
	$other = bsc_qa_transaction( $order, 'DECLINED', '-earlier' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $other ) ) && 'pending' === wc_get_order( $order->get_id() )->get_status() && $stock === bsc_qa_stock(), 'A different failed attempt cannot release the current bank reservation' );
	ob_start();
	bsc_render_wompi_receipt( $waiting->get_id() );
	$receipt = ob_get_clean();
	bsc_qa_check( str_contains( $receipt, 'bsc_wompi_check=1' ) && ! str_contains( $receipt, 'data-bsc-wompi-open' ) && ! str_contains( $receipt, $tx->id ), 'An order awaiting its bank shows only a status link, without a second widget or transaction ID' );
	$_GET = array( 'bsc_wompi_check' => '1', 'key' => $order->get_order_key() );
	$tx->status = 'APPROVED';
	bsc_maybe_complete_wompi_return();
	bsc_maybe_complete_wompi_return();
	$resolved = wc_get_order( $order->get_id() );
	bsc_qa_check( $resolved->is_paid() && $resolved->get_transaction_id() === $tx->id && '' === $resolved->get_meta( '_bsc_wompi_pending_id' ), 'Status checks reconcile the stored approval' );
	bsc_qa_check( $stock === $before_reservation - 1 && bsc_qa_stock() === $stock && 1 === bsc_qa_verify_note_count( $order->get_id() ), 'Repeated status checks preserve the original stock reservation and single verification note' );
	BSC_Order_Stock::expire( $resolved->get_id() );
	bsc_qa_check( $stock === bsc_qa_stock(), 'Stale expiry cannot release a paid order' );

	$order = bsc_qa_order();
	$tx = bsc_qa_transaction( $order, 'PENDING' );
	bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && bsc_qa_stock() === $stock - 1, 'Pending webhook holds a single unit' );
	$expired = wc_get_order( $order->get_id() );
	$expired->update_meta_data( '_bsc_stock_reservation_expires', time() - 1 );
	$expired->update_meta_data( '_bsc_wompi_pending_at', time() - array_sum( BSC_WOMPI_RETRY_DELAYS ) );
	$expired->save_meta_data();
	BSC_Order_Stock::expire( $expired->get_id() );
	BSC_Order_Stock::expire( $expired->get_id() );
	bsc_qa_check( $stock === bsc_qa_stock() && ! wc_get_order( $expired->get_id() )->get_date_paid(), 'Unresolved transfer releases once at the deadline without recognizing payment' );
	$tx->status = 'APPROVED';
	foreach ( array( 1, 2 ) as $pass ) {
		bsc_qa_check( 200 === bsc_wompi_process_webhook( 'POST', bsc_qa_event( $tx ) ) && bsc_qa_stock() === $stock - 1 && 1 === bsc_qa_verify_note_count( $expired->get_id() ), 'Late approval after expiry allocates exactly once, pass ' . $pass );
	}
	require __DIR__ . '/nequi-push-fixture.php';
} finally {
	wp_set_current_user( 0 );
	if ( null === $qa_prior_inbox ) {
		delete_option( $qa_inbox_key );
	} else {
		update_option( $qa_inbox_key, $qa_prior_inbox, false );
	}
	foreach ( array( 'bsc_ops_check_wompi_open_enabled', BSC_WOMPI_OPEN_BUCKETS ) as $qa_index => $qa_option ) {
		null === $qa_prior_count[ $qa_index ] ? delete_option( $qa_option ) : update_option( $qa_option, $qa_prior_count[ $qa_index ], false );
	}
	remove_filter( 'pre_http_request', 'bsc_qa_fake_api', PHP_INT_MAX );
	Wompi_Portal_Pagos_Main::$settings = $qa_settings;
	$GLOBALS['wp_query'] = $qa_original_query;
	$_GET = $qa_original_get;
	// Cancel only actions created for disposable fixture orders/transactions.
	foreach ( array( 'bsc_order_email_job', 'bsc_wompi_retry_transaction' ) as $hook ) {
		$actions = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'OBJECT' );
		foreach ( $actions as $action ) {
			$args = array_values( $action->get_args() );
			$belongs = 'bsc_order_email_job' === $hook ? in_array( (int) ( $args[0] ?? 0 ), $qa_orders, true ) : isset( $qa_transactions[ $args[0] ?? '' ] );
			if ( $belongs ) { as_unschedule_all_actions( $hook, $action->get_args(), $action->get_group() ); }
		}
	}
	foreach ( $qa_orders as $id ) {
		wp_clear_scheduled_hook( 'bsc_nequi_recheck', array( $id, 'test' ) );
		foreach ( array( 600, 4 * HOUR_IN_SECONDS, DAY_IN_SECONDS ) as $delay ) {
			wp_clear_scheduled_hook( 'bsc_wompi_check_order', array( $id, 'test', $delay ) );
		}
		wp_clear_scheduled_hook( 'bsc_expire_stock_reservation', array( $id ) );
		$order = wc_get_order( $id );
		if ( $order && '1' === $order->get_meta( '_bsc_local_payment_qa' ) ) { $order->delete( true ); }
	}
	global $wpdb;
	$wpdb->delete( bsc_bp_table(), array( 'user_id' => $qa_user_id ) );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $qa_user_id );
	wp_delete_post( $qa_product_id, true );
}
echo wp_json_encode( array( 'checks' => $qa_checks, 'failures' => array(), 'woocommerce' => WC_VERSION, 'api' => 'intercepted Sandbox requests', 'storage' => 'real local MySQL/HPOS', 'fixture_cleanup' => 'complete' ) ) . PHP_EOL;
