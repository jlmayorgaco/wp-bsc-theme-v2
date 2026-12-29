<?php
/** php -n tests/cart-limit-window.php. Synthetic clocks, cache and storage only. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

$clock = 0;
$cache = array();
$account = 0;
$external = false;
$native_increment = true;
$can_write = true;
$locked = false;
$blocked = 0;
$checks = 0;
$logs = array();
$_SERVER['REMOTE_ADDR'] = '192.0.2.14';

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function do_action( $hook, ...$args ) {
	if ( 'bsc_rate_limit_blocked' === $hook ) {
		++$GLOBALS['blocked'];
	}
}
function __( $text ) { return $text; }
function sanitize_key( $value ) { return $value; }
function sanitize_text_field( $value ) { return $value; }
function wp_unslash( $value ) { return $value; }
function get_current_user_id() { return $GLOBALS['account']; }
function wp_using_ext_object_cache() { return $GLOBALS['external']; }
function wp_cache_delete( ...$args ) {}
function get_option( $name, $default = false ) {
	global $cache, $clock;
	if ( 'bsc_rate_limit_blocked_log' === $name ) {
		return $GLOBALS['logs'];
	}
	$key = str_replace( '_transient_timeout_', '', $name );
	return isset( $cache[ $key ] ) ? time() + $cache[ $key ][1] - $clock : $default;
}
function update_option( $name, $rows, $autoload ) { $GLOBALS['logs'] = $rows; }
function current_time( $format ) { return '2026-12-29 09:00:00'; }
function wp_hash( $value ) { return 'test-only'; }
function get_transient( $key ) {
	global $cache, $clock;
	// WordPress checks strictly less than time(), including the second of expiry.
	if ( isset( $cache[ $key ] ) && $cache[ $key ][1] < $clock ) {
		unset( $cache[ $key ] );
	}
	return $cache[ $key ][0] ?? false;
}
function set_transient( $key, $value, $ttl ) {
	global $cache, $clock;
	if ( ! $GLOBALS['can_write'] ) {
		return false;
	}
	$changed = ! isset( $cache[ $key ] ) || $cache[ $key ][0] !== $value;
	$cache[ $key ] = array( $value, $clock + $ttl );
	return $changed;
}
function delete_transient( $key ) {
	unset( $GLOBALS['cache'][ $key ] );
	return true;
}
function wp_cache_get( $key, $group ) {
	global $cache, $clock;
	$id = $group . $key;
	if ( isset( $cache[ $id ] ) && $cache[ $id ][1] <= $clock ) {
		unset( $cache[ $id ] );
	}
	return $cache[ $id ][0] ?? false;
}
function wp_cache_add( $key, $value, $group, $ttl ) {
	if ( false !== wp_cache_get( $key, $group ) ) {
		return false;
	}
	return set_transient( $group . $key, $value, $ttl );
}
function wp_cache_incr( $key, $increment, $group ) {
	if ( ! $GLOBALS['native_increment'] || false === wp_cache_get( $key, $group ) ) {
		return false;
	}
	$GLOBALS['cache'][ $group . $key ][0] += $increment;
	return $GLOBALS['cache'][ $group . $key ][0];
}
class BSC_DB_Lock {
	public static function run( $name, $callback, $timeout ) {
		return $GLOBALS['locked'] ? new stdClass() : $callback();
	}
}

require dirname( __DIR__ ) . '/inc/security/security-hooks.php';

function expect_cart_window( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
	++$GLOBALS['checks'];
	echo "PASS $description\n";
}

foreach ( array( false, true ) as $external ) {
	$backend = $external ? 'object cache' : 'database';
	foreach ( array( 'cart_add' => 30, 'cart_quantity' => 45, 'cart_remove' => 30, 'cart_quantities' => 60, 'checkout_city_reload' => 45, 'review_summary' => 60, 'coupon_list' => 60, 'search' => 60 ) as $action => $max ) {
		$clock = 0;
		$cache = array();
		$blocked = 0;
		for ( $i = 0; $i < $max; ++$i ) {
			$clock = $i;
			if ( ! bsc_rate_limit_passed( $action, $max, 60 ) ) {
				throw new RuntimeException( "Premature block for $action at $i" );
			}
		}
		$clock = 59;
		$wait = null;
		expect_cart_window( ! bsc_rate_limit_passed( $action, $max, 60, $wait ) && 1 === $blocked, "$backend $action rejects excess within the minute" );
		if ( ! $external ) {
			expect_cart_window( 1 === $wait, "$action reports the remaining second" );
		}
		$clock = 60;
		expect_cart_window( bsc_rate_limit_passed( $action, $max, 60 ), "$backend $action resets exactly at expiry" );
		$cache = array();
		$accepted = 0;
		for ( $i = 0; $i < 90; ++$i ) {
			$clock = $i * 30;
			$accepted += (int) bsc_rate_limit_passed( $action, $max, 60 );
		}
		expect_cart_window( 90 === $accepted, "$backend $action regular use does not accumulate across windows" );
	}
	$cache = array();
	$clock = 0;
	$accepted = 0;
	for ( $i = 0; $i < 31; ++$i ) {
		$accepted += (int) bsc_rate_limit_passed( 'cart_add', 30, 60 );
	}
	expect_cart_window( 30 === $accepted, "$backend counts a shared guest burst without increasing the cap" );
	expect_cart_window( bsc_rate_limit_passed( 'cart_remove', 30, 60 ), "$backend removal has an independent limit" );
	$account = 27;
	expect_cart_window( bsc_rate_limit_passed( 'cart_add', 30, 60 ), "$backend an authenticated customer has a separate counter" );
	$account = 0;
	$_SERVER['REMOTE_ADDR'] = '192.0.2.15';
	expect_cart_window( bsc_rate_limit_passed( 'cart_add', 30, 60 ), "$backend different guest networks are independent" );
	$_SERVER['REMOTE_ADDR'] = '192.0.2.14';
}

$external = true;
$native_increment = false;
$clock = 0;
$cache = array();
$key = bsc_rate_limit_key( 'cart_add' );
expect_cart_window( bsc_rate_limit_passed( 'cart_add', 2, 60 ), 'A cache without atomic increment can accept an operation' );
$cache[ $key ][0]['expires'] = time() + 10;
$deadline = $cache[ $key ][0]['expires'];
expect_cart_window( bsc_rate_limit_passed( 'cart_add', 2, 60 ) && $deadline === $cache[ $key ][0]['expires'], 'Fallback cache keeps the original expiry' );
expect_cart_window( ! bsc_rate_limit_passed( 'cart_add', 2, 60, $wait ) && $wait > 0 && $wait <= 10, 'Fallback cache applies the cap and reports the remaining wait' );
$cache[ $key ][0]['expires'] = time();
expect_cart_window( bsc_rate_limit_passed( 'cart_add', 2, 60 ) && 1 === $cache[ $key ][0]['hits'], 'Fallback cache resets at the deadline' );
$native_increment = true;
$external = false;
$clock = 0;
$cache = array();
$locked = true;
$wait = null;
expect_cart_window( ! bsc_rate_limit_passed( 'cart_add', 30, 60, $wait ) && 0 === $wait && ! $cache, 'An unavailable lock cannot admit or count an operation' );
$locked = false;
$can_write = false;
expect_cart_window( ! bsc_rate_limit_passed( 'cart_remove', 30, 60, $wait ) && 0 === $wait, 'A failed write is not a customer rate error' );
$can_write = true;
expect_cart_window( bsc_rate_limit_passed( 'cart_remove', 30, 60 ), 'An operation can be attempted after the store recovers' );
expect_cart_window( bsc_rate_limit_passed( 'contact', 1, 60 ) && ! bsc_rate_limit_passed( 'contact', 1, 60 ), 'The contact protection is unchanged' );
bsc_record_rate_limit_blocked( 'cart_add', '192.0.2.14', 27 );
expect_cart_window( ! isset( $logs[0]['ip'] ) && ! isset( $logs[0]['user_id'] ), 'Shopping activity logs exclude the address and user identifier' );
bsc_record_rate_limit_blocked( 'checkout_city_reload', '192.0.2.14', 27 );
expect_cart_window( ! isset( $logs[0]['ip'] ) && ! isset( $logs[0]['user_id'] ), 'City selection logs exclude network and user identifiers' );
echo "Cart window checks passed: $checks\n";
