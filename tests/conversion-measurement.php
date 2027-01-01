<?php
/** Offline: checkout, fichas y puntos con cifras sintéticas. Sin WordPress, base ni red. */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );

$settings = $metrics = $orders = array();
$consent = true;
$paid = false;
function add_action( ...$args ) {}
function get_option( $name, $default = false ) { return $GLOBALS['settings'][ $name ] ?? $default; }
function bsc_metrics_record_counter( $key ) { $GLOBALS['metrics'][ $key ] = ( $GLOBALS['metrics'][ $key ] ?? 0 ) + 1; }
function bsc_metrics_activity_allowed() { return $GLOBALS['consent']; }
function bsc_metrics_is_probable_bot() { return false; }
function bsc_analytics_order_is_paid( $order ) { return $GLOBALS['paid']; }
function get_current_user_id() { return 0; }
function is_checkout() { return true; }
function is_wc_endpoint_url( $endpoint ) { return false; }
function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ] ?? null; }
function WC() { return $GLOBALS['wc']; }
final class BSC_DB_Lock {
	public static function run( $resource, $callback, $timeout = 0 ) { return $callback(); }
}
final class WP_Error {
	public function __construct( private array $codes ) {}
	public function has_errors() { return (bool) $this->codes; }
	public function get_error_codes() { return $this->codes; }
}
final class WC_Order {
	public array $meta = array();
	public ?DateTimeImmutable $date_paid = null;
	public function get_meta( $key, $single = true ) { return (string) ( $this->meta[ $key ] ?? '' ); }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save_meta_data() {}
	public function get_date_paid() { return $this->date_paid; }
}
$wc = (object) array(
	'session' => new class {
		public array $data = array();
		public function get( $key ) { return $this->data[ $key ] ?? null; }
		public function set( $key, $value ) { $this->data[ $key ] = $value; }
	},
	'cart'    => new class {
		public function is_empty() { return false; }
	},
);

require dirname( __DIR__ ) . '/inc/checkout-measurement.php';
require dirname( __DIR__ ) . '/inc/product/product-page-baseline.php';
require dirname( __DIR__ ) . '/plugins/bubble-points/includes/aggregate-metrics.php';

$checks = 0;
function measure_check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
	echo "PASS $label\n";
}

bsc_checkout_measurement_start();
measure_check( ! $metrics, 'checkout measurement is off by default' );
$settings['bsc_checkout_measurement_enabled'] = 'yes';
$consent = false;
bsc_checkout_measurement_start();
measure_check( ! $metrics, 'no analytics consent, no measurement' );
$consent = true;
bsc_checkout_measurement_start();
bsc_checkout_measurement_start();
measure_check( 1 === $metrics['checkout_start_guest'], 'reloads count one start' );
bsc_checkout_measurement_errors( array(), new WP_Error( array( 'billing_phone_required', 'billing_phone_validation', 'synthetic@example.invalid' ) ) );
measure_check( 1 === $metrics['checkout_error_billing_phone'] && 1 === $metrics['checkout_error_other'] && ! str_contains( implode( ',', array_keys( $metrics ) ), 'example' ), 'errors are aggregated by known field only' );

$orders[5] = new WC_Order();
bsc_checkout_measurement_order( 5 );
bsc_checkout_measurement_order( 5 );
bsc_checkout_measurement_paid( 5 );
measure_check( 1 === $metrics['checkout_order_guest'] && empty( $metrics['checkout_paid_guest'] ), 'an order is not a payment' );
$paid                 = true;
$orders[5]->date_paid = new DateTimeImmutable( '@' . ( time() + 200 ) );
bsc_checkout_measurement_paid( 5 );
bsc_checkout_measurement_paid( 5 );
measure_check( 1 === $metrics['checkout_paid_guest'] && 1 === $metrics['checkout_time_2m_5m'], 'a verified payment and its duration count once' );
$report = bsc_checkout_measurement_report( array( '2027-01-01' => $metrics ), '2027-01-01', '2027-01-31' );
measure_check( 100.0 === $report['paid_per_start']['guest'] && null === $report['paid_per_start']['account'], 'paid per start, without inventing a rate for an empty group' );

$days = array(
	'2027-01-01' => array( 10 => array( 'views' => 100, 'add_to_cart' => 2 ), 11 => array( 'views' => 100, 'add_to_cart' => 20 ), 12 => array( 'views' => 3, 'add_to_cart' => 0 ) ),
	'2026-01-01' => array( 10 => array( 'views' => 900, 'add_to_cart' => 900 ) ),
);
$rows = bsc_product_page_baseline( $days, '2027-01-01', '2027-01-31' );
measure_check( array( 10, 11 ) === array_column( $rows, 'product_id' ) && 2.0 === $rows[0]['add_rate'], 'sample needs enough views, lowest add rate first, inside the period' );

$row = static fn( int $user, string $reason, int $points ): object => (object) array( 'user_id' => $user, 'reason' => $reason, 'points' => $points, 'entries' => 1 );
$ledger = array();
for ( $user = 1; $user <= 5; ++$user ) {
	$ledger[] = $row( $user, 'order_complete', 1000 );
	$ledger[] = $row( $user, 'redeem', -400 );
}
$ledger[] = $row( 1, 'order_reconcile', -1000 );
$summary  = bsc_bp_summarize_ledger( $ledger );
measure_check( 5000 === $summary['issued'] && 1000 === $summary['reversed'] && 2000 === $summary['redeemed'] && 50.0 === $summary['redemption_rate'], 'issued, reversed and redeemed points add up' );
measure_check( ! array_key_exists( 'user_id', $summary ), 'no customer identifier in the summary' );
$small = bsc_bp_summarize_ledger( array_slice( $ledger, 0, 4 ) );
measure_check( false === $small['published'] && null === $small['issued'], 'small cohorts publish nothing' );

echo "Conversion measurement checks passed: $checks\n";
