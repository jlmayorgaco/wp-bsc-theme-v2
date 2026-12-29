<?php
/** Local HPOS/Action Scheduler integration. No network, no delivery and no committed orders. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
define( 'DISABLE_WP_CRON', true );
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array( 'function' => '__return_true', 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][PHP_INT_MAX][] = array( 'function' => '__return_false', 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST )
	|| ! Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
	exit( 2 );
}
require_once get_template_directory() . '/admin/bsc-monitoring-page.php';

// WooCommerce normally persists its deferred batch at shutdown, after the test rollback.
// Dispatch only the notifications explicitly exercised below, never the fixture creation events.
foreach ( array( 'failed', 'pending_to_failed', 'pending_to_processing' ) as $state ) {
	remove_action( 'woocommerce_order_status_' . $state, array( 'WC_Emails', 'queue_transactional_email' ) );
}
remove_action( 'woocommerce_order_status_changed', 'bsc_handle_order_status_email' );

function bsc_mail_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

function bsc_mail_fixture_order( string $status ): WC_Order {
	$order = new WC_Order();
	$order->set_status( $status );
	$order->set_billing_email( 'buyer@example.invalid' );
	$order->set_total( '100.00' );
	$order->update_meta_data( '_bsc_test_dispatch', '1' );
	$order->save();
	return $order;
}

function bsc_mail_fixture_refund( WC_Order $order ): int {
	$refund = new WC_Order_Refund();
	$refund->set_parent_id( $order->get_id() );
	$refund->set_amount( '10.00' );
	$refund->set_total( '-10.00' );
	return $refund->save();
}

function bsc_mail_fixture_trigger( string $hook, int $id, $record = null ): void {
	WC_Emails::send_queued_transactional_email( 'woocommerce_' . $hook, array( $id, $record ?? wc_get_order( $id ) ) );
}

$team = 'team@example.invalid, TEAM@example.invalid';
$sent_to = array();
$accept = true;
add_filter( 'woocommerce_email_recipient_failed_order', static function () use ( &$team ) { return $team; }, 20 );
foreach ( array( 'customer_failed_order', 'failed_order', 'customer_refunded_order', 'customer_partially_refunded_order' ) as $kind ) {
	add_filter( 'woocommerce_email_enabled_' . $kind, '__return_true', 20 );
}
add_filter( 'pre_wp_mail', static function ( $pre, $args ) use ( &$sent_to, &$accept ) {
	$to = array_map( 'trim', explode( ',', implode( ',', (array) $args['to'] ) ) );
	foreach ( $to as $address ) {
		if ( ! str_ends_with( $address, '@example.invalid' ) ) {
			throw new RuntimeException( 'Unexpected recipient blocked' );
		}
		$sent_to[] = strtolower( $address );
	}
	return $accept;
}, PHP_INT_MAX, 2 );

global $wpdb;
if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
	throw new RuntimeException( 'Could not isolate local fixtures' );
}
$ids = array();
try {
	$failed = bsc_mail_fixture_order( 'failed' );
	$paid   = bsc_mail_fixture_order( 'processing' );
	$id     = $failed->get_id();
	$paid_id = $paid->get_id();
	$refund = bsc_mail_fixture_refund( $paid );
	$other  = bsc_mail_fixture_refund( $paid );
	$ids    = array( $id, $paid_id, $refund, $other );
	bsc_mail_check( min( $ids ) > 0 && 4 === count( array_unique( $ids ) ), 'Synthetic order and refund fixtures are independent' );
	$sent_to = array();
	$accept  = false;
	bsc_mail_fixture_trigger( 'order_status_failed', $id );
	bsc_mail_check( 1 === count( $sent_to ) && ! wc_get_order( $id )->get_meta( '_bsc_failed_mail_receipts' ), 'Rejected mail does not mark an event accepted' );
	$accept = true;
	$sent_to = array();
	foreach ( array( 1, 2 ) as $repeat ) {
		bsc_mail_fixture_trigger( 'order_status_failed', $id );
		bsc_mail_fixture_trigger( 'order_status_pending_to_failed', $id );
	}
	bsc_mail_check( array( 'buyer@example.invalid', 'team@example.invalid' ) === $sent_to, 'Replaying a failure reaches the buyer and team only once each' );
	$team .= ', secondary@example.invalid';
	bsc_mail_fixture_trigger( 'order_status_on-hold_to_failed', $id );
	bsc_mail_check( 3 === count( $sent_to ) && 'secondary@example.invalid' === end( $sent_to ), 'Only an added recipient gets the replay' );
	$markers = wc_get_order( $id )->get_meta( '_bsc_failed_mail_receipts' );
	bsc_mail_check( 3 === count( $markers ) && ! str_contains( implode( '', $markers ), '@' ), 'Receipt markers contain no addresses' );
	$emails = WC()->mailer()->get_emails();
	$emails['WC_Email_Customer_Failed_Order']->trigger( $id, wc_get_order( $id ) );
	bsc_mail_check( 4 === count( $sent_to ), 'An explicit manual resend remains possible' );
	bsc_clear_wc_failed_mail_receipts( $id, 'failed', 'pending', wc_get_order( $id ) );
	bsc_mail_fixture_trigger( 'order_status_failed', $id );
	bsc_mail_check( 5 === count( $sent_to ), 'A new failure episode is eligible again' );
	$sent_to = array();
	bsc_mail_fixture_trigger( 'order_status_failed', $paid_id );
	bsc_mail_fixture_trigger( 'order_status_pending_to_failed', $paid_id );
	bsc_order_email_job( $id, 'processing' );
	bsc_order_email_job( $id, 'preparing' );
	bsc_order_email_job( $paid_id, 'cancelled' );
	bsc_mail_check( ! $sent_to, 'Delayed failure, cancellation, preparation and payment messages respect the current order' );
	bsc_order_email_job( $paid_id, 'processing' );
	bsc_order_email_job( $paid_id, 'processing' );
	bsc_mail_check( 1 === count( $sent_to ), 'A valid BSC order receipt still passes once' );
	bsc_mail_check( ! $emails['WC_Email_Customer_Cancelled_Order']->is_enabled() && $emails['WC_Email_Cancelled_Order']->is_enabled(), 'BSC owns the buyer cancellation while the team notification remains independent' );
	bsc_mail_check( ! bsc_validate_queued_wc_email( false, 'woocommerce_order_partially_refunded', array( $paid_id, $refund ) ), 'An earlier refusal is preserved' );
	bsc_mail_check( bsc_validate_queued_wc_email( true, 'woocommerce_created_customer', array() ), 'Unrelated notifications stay enabled' );
	$sent_to = array();
	foreach ( array( 'order_partially_refunded', 'order_fully_refunded' ) as $event ) {
		bsc_mail_fixture_trigger( $event, PHP_INT_MAX - 1, PHP_INT_MAX );
		bsc_mail_fixture_trigger( $event, $paid_id, PHP_INT_MAX );
		bsc_mail_fixture_trigger( $event, $id, $refund );
	}
	bsc_mail_check( ! $sent_to, 'Deleted or unrelated refunds are skipped before native template rendering' );
	bsc_mail_fixture_trigger( 'order_partially_refunded', $paid_id, $refund );
	bsc_mail_fixture_trigger( 'order_partially_refunded', $paid_id, $refund );
	bsc_mail_fixture_trigger( 'order_fully_refunded', $paid_id, $other );
	bsc_mail_fixture_trigger( 'order_fully_refunded', $paid_id, $other );
	bsc_mail_check( 2 === count( $sent_to ), 'Two distinct refunds each reach the buyer once' );

	$before = bsc_monitoring_queue_checks();
	$task   = as_schedule_single_action( time() - 20 * MINUTE_IN_SECONDS, 'bsc_order_email_job', array( $paid_id, 'processing', array( 'test' => true ), 0 ), 'bsc-email', true );
	bsc_mail_check( $task > 0, 'A disposable overdue entry exists in the real scheduler' );
	$alert = bsc_monitoring_queue_checks();
	bsc_mail_check( 'critical' === $alert[2]['status'] && $before[2]['value'] !== $alert[2]['value'], 'Overdue email alerts appear without running a worker' );
	bsc_mail_check( $before[1] === $alert[1] && $before[3] === $alert[3], 'Email alerts are separate from payment and conversion delivery' );
	bsc_mail_check( 2 === count( $sent_to ), 'Monitoring never dispatches the pending messages' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	if ( $ids ) {
		$remaining = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' );
		bsc_mail_check( '0' === (string) $remaining, 'Rollback removed the temporary HPOS orders and refunds' );
	}
}
$after = bsc_monitoring_queue_checks();
bsc_mail_check( $after[2] === $before[2], 'Queue health recovers when the overdue entry is gone' );
