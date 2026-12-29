<?php
/** Local only. Isolated option rows and a second MySQL connection, no HTTP traffic. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}

define( 'DISABLE_WP_CRON', true );
ob_start();
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) || wp_using_ext_object_cache() ) {
	exit( 2 );
}
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'local_only' ), PHP_INT_MAX );
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new BSC_Cart_Test_Reply(); } );
add_filter( 'status_header', static function ( $line, $status ) {
	$GLOBALS['bsc_cart_test_status'] = $status;
	return $line;
}, 10, 2 );

final class BSC_Cart_Test_Reply extends RuntimeException {}
function cart_window_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

function cart_test_rejection( int $status, string $type, string $scope = 'cart_add', int $limit = 30 ): array {
	$GLOBALS['bsc_cart_test_status'] = null;
	ob_start();
	try {
		bsc_rate_limit( $scope, $limit, 60 );
		throw new RuntimeException( 'Expected rejection' );
	} catch ( BSC_Cart_Test_Reply $reply ) {
		$body = json_decode( ob_get_contents(), true );
	} finally {
		ob_end_clean();
	}
	cart_window_check( $status === $GLOBALS['bsc_cart_test_status'] && false === $body['success'] && $type === $body['data']['status'], "Correct JSON and HTTP status $status" );
	return $body['data'];
}

global $wpdb;
$_SERVER['REMOTE_ADDR'] = '192.0.2.188';
wp_set_current_user( 0 );
$today = current_datetime();
$original = $wpdb->options;
$table = 'bsc_test_cart_' . bin2hex( random_bytes( 8 ) );
if ( false === $wpdb->query( "CREATE TEMPORARY TABLE $table LIKE $original" ) ) {
	throw new RuntimeException( 'Cannot isolate the test data' );
}

try {
	$wpdb->options = $table;
	wp_cache_delete( 'bsc_rate_limit_blocked_log', 'options' );
	$key = bsc_rate_limit_key( 'cart_add' );
	set_transient( $key, 29, 18 );
	$expiry = (int) get_option( '_transient_timeout_' . $key );
	bsc_rate_limit( 'cart_add', 30, 60 );
	cart_window_check( (int) get_transient( $key ) === 30, '30th operation accepted' );
	cart_window_check( abs( (int) get_option( '_transient_timeout_' . $key ) - $expiry ) <= 1, 'The 30th operation does not extend the window' );
	$answer = cart_test_rejection( 429, 'rate_limited' );
	cart_window_check( $answer['retry_after'] >= 1 && $answer['retry_after'] <= 19, 'Only the remaining wait is reported' );
	$logs = bsc_get_recent_rate_limit_blocks( 1 );
	cart_window_check( array( 'blocked_at', 'scope' ) === array_keys( $logs[0] ), 'No personal data is recorded for the cart rejection' );

	foreach ( array( 'checkout_city_reload' => 45, 'review_summary' => 60, 'coupon_list' => 60, 'search' => 60 ) as $scope => $limit ) {
		$read_key = bsc_rate_limit_key( $scope );
		set_transient( $read_key, $limit - 1, 16 );
		$deadline = (int) get_option( '_transient_timeout_' . $read_key );
		bsc_rate_limit( $scope, $limit, 60 );
		cart_window_check( (int) get_transient( $read_key ) === $limit && abs( (int) get_option( '_transient_timeout_' . $read_key ) - $deadline ) <= 1, "$scope keeps the original expiry" );
		$reply = cart_test_rejection( 429, 'rate_limited', $scope, $limit );
		cart_window_check( $reply['retry_after'] >= 1 && $reply['retry_after'] <= 16, "$scope reports the remaining time" );
		update_option( '_transient_timeout_' . $read_key, time() - 1 );
		bsc_rate_limit( $scope, $limit, 60 );
		cart_window_check( 1 === (int) get_transient( $read_key ), "$scope recovers at expiry" );
	}

	$lock_name = 'bsc:' . hash( 'sha224', $wpdb->prefix . ':rate:' . $key );
	$peer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	try {
		cart_window_check( 1 === (int) $peer->get_var( $peer->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ), 'A second local connection holds the cart lock' );
		$answer = cart_test_rejection( 503, 'cart_busy' );
		cart_window_check( 2 === $answer['retry_after'] && 30 === (int) get_transient( $key ), 'Busy storage does not count as another operation' );
	} finally {
		$peer->get_var( $peer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		$peer->close();
	}
	update_option( '_transient_timeout_' . $key, time() - 1 );
	bsc_rate_limit( 'cart_add', 30, 60 );
	cart_window_check( 1 === (int) get_transient( $key ), 'Recovery starts a fresh window' );
	$rows = bsc_cart_rate_report();
	cart_window_check( 1 === count( $rows ) && 4 === $rows[0]['total'] && 1 === $rows[0]['limited'] && 1 === $rows[0]['busy'] && 25.0 === (float) $rows[0]['percent'], 'Two admissions, one 429 and one 503 give a 25% limited share' );

	bsc_cart_rate_record( 'cart_remove', 'passed', 'account' );
	bsc_cart_rate_record( 'contact', 'limited', 'guest' );
	bsc_cart_rate_record( 'cart_add', 'limited', 'unknown' );
	$rows = bsc_cart_rate_report();
	cart_window_check( 2 === count( $rows ) && 'Con cuenta' === $rows[1]['group'], 'Separate audience totals, unknown categories ignored' );
	$keys = $wpdb->get_col( "SELECT option_name FROM $table WHERE option_name LIKE 'bsc%'" );
	cart_window_check( ! array_filter( $keys, static fn( $name ) => str_contains( $name, '192.0.2.' ) ), 'No address in counter keys' );

	$old = 'bsc_cart_rate_' . $today->modify( '-7 days' )->format( 'Ymd' ) . '_cart_add_guest_passed';
	$unrelated = 'bsc_cart_rate_19990101_other_counter';
	add_option( $old, '11', '', false );
	add_option( $unrelated, '11', '', false );
	bsc_cart_rate_prune();
	cart_window_check( false === get_option( $old ) && '11' === get_option( $unrelated ) && count( bsc_cart_rate_report() ) === 2, 'Pruning removes only expired cart counters' );
} finally {
	$wpdb->options = $original;
	$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS $table" );
}
ob_end_flush();
