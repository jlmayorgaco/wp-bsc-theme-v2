<?php
/** Dobles del almacén Woo para la reserva de cupones. */
declare(strict_types=1);
use BSC\Chat\Infrastructure\Store\WaCouponReservation as Reservation;
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) { exit( 1 ); }
require_once __DIR__ . '/../../src/Infrastructure/Store/WaCouponReservation.php';
final class TestStore {
	public bool $available = true;
	public function get_current_class_name(): string { return self::class; }
	public function check_and_hold_coupon( $coupon ) {
		if ( ! $this->available ) { return 0; }
		$GLOBALS['active']['_coupon_held_global'] = true;
		return '_coupon_held_global';
	}
	public function check_and_hold_coupon_for_user( $coupon, $aliases, $user ) {
		$GLOBALS['active']['_coupon_held_user'] = true;
		return '_coupon_held_user';
	}
	public function set_coupon_held_keys( $order, $global, $users ): void {}
	public function release_held_coupons( $order ): void {}
}
final class WC_Coupon {
	public function __construct( string $code ) {}
	public function get_id(): int { return 3; }
	public function get_code(): string { return 'promo'; }
	public function get_usage_limit(): int { return 1; }
	public function get_usage_limit_per_user(): int { return $GLOBALS['personal'] ? 1 : 0; }
	public function get_email_restrictions(): array { return array(); }
	public function get_data_store(): TestStore { return $GLOBALS['store']; }
}
function wc_format_coupon_code( $code ) { return strtolower( $code ); }
function wc_is_same_coupon( $a, $b ) { return $a === $b; }
function sanitize_email( $email ) { return $email; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function delete_post_meta( $id, $key ) {
	$GLOBALS['deleted'][] = $key;
	$found = isset( $GLOBALS['active'][ $key ] );
	unset( $GLOBALS['active'][ $key ] );
	return $found;
}
function wc_get_container() {
	return new class {
		public function get( $class ) {
			return new class {
				public function find_user_ids_by_billing_email_for_coupons_usage_lookup( $emails ) { return array( 7 ); }
			};
		}
	};
}
class_alias( TestStore::class, 'Automattic\WooCommerce\Internal\Customers\SearchService' );
final class TestOrder {
	public bool $fail = false;
	public function get_customer_id() { return 7; }
	public function get_billing_email() { return 'demo@example.org'; }
	public function get_data_store() { return $GLOBALS['store']; }
	public function save() { return 42; }
	public function apply_coupon( $coupon ) {
		if ( ! empty( $GLOBALS['active'] ) ) { throw new RuntimeException( 'self_hold' ); }
		return ! $this->fail;
	}
}
function wa07_check( bool $ok, string $reason ): void { if ( ! $ok ) { throw new RuntimeException( $reason ); } }
$store = new TestStore();
$personal = true;
$deleted = array();
$coupon = new WC_Coupon( 'promo' );
wa07_check( ! Reservation::supported( $coupon, 0 ) && Reservation::supported( $coupon, 7 ), 'identidad' );
$order = new TestOrder();
Reservation::apply( $order, 'promo', 7 );
wa07_check( 2 === count( $deleted ), 'libera reservas' );
$deleted = array();
$order->fail = true;
try { Reservation::apply( $order, 'promo', 7 ); throw new RuntimeException( 'fallo esperado' ); }
catch ( RuntimeException $e ) { wa07_check( 'coupon_changed' === $e->getMessage() && 2 === count( $deleted ), 'limpieza tras fallo' ); }
$store->available = false;
try { Reservation::apply( $order, 'promo', 7 ); throw new RuntimeException( 'fallo esperado' ); }
catch ( RuntimeException $e ) { wa07_check( 'coupon_limit_unavailable' === $e->getMessage(), 'cupo agotado' ); }
echo "WA07 correcto\n";
