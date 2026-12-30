<?php
/** Standalone deterministic smoke tests. Run with php tests/business-analytics.php. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../inc/analytics/orders.php';
require __DIR__ . '/../plugins/bsc-business/analysis.php';
require __DIR__ . '/../plugins/bsc-business/retention.php';
require __DIR__ . '/../plugins/bsc-business/insights.php';
require __DIR__ . '/../plugins/bsc-business/store.php';

function business_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

function get_woocommerce_currency() { return 'COP'; }
function wp_date( $format, $time, $zone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $zone )->format( $format ); }
function bsc_is_wompi_gateway_id( $id ) { return 'wompi' === $id; }
function bsc_metrics_get_store() {
	return array(
		'days' => array( '2026-10-31' => array( 'purchase' => 400, 'view_item' => 15 ) ),
		'search_days' => array( '2026-10-31' => array( array( 'query' => 'private@example.invalid' ) ) ),
		'product_days' => array( '2026-10-31' => array( 1 => array( 'views' => 7, 'add_to_cart' => 2, 'purchases' => 444 ) ) ),
	);
}

class BSC_Test_Line {
	public function __construct( private int $id, private bool $ticket = false ) {}
	public function get_meta( $key ) { return '_bsc_workshop_id' === $key && $this->ticket; }
	public function get_product_id() { return $this->id; }
	public function get_quantity() { return 1; }
	public function get_variation_id() { return 0; }
	public function get_subtotal() { return 28; }
	public function get_total_tax() { return 2; }
	public function get_total() { return 25; }
}
class WC_Order {
	public int $id = 17;
	public int $account = 829817;
	public ?string $placed = null;
	public string $method = 'wompi';
	public string $status = 'completed';
	public string $currency = 'COP';
	public string $approval = 'secret-payment-reference';
	public bool $showroom = false;
	public function __construct( public array $lines, public string $date = '2026-11-01 04:59:59 UTC' ) {}
	public function get_date_paid() { return new DateTimeImmutable( $this->date ); }
	public function get_date_created() { return $this->placed ? new DateTimeImmutable( $this->placed ) : $this->get_date_paid(); }
	public function get_id() { return $this->id; }
	public function get_discount_total() { return 3; }
	public function get_item_count() { return count( $this->lines ); }
	public function get_total_tax() { return 10; }
	public function get_shipping_total() { return 5; }
	public function get_payment_method() { return $this->method; }
	public function get_transaction_id() { return 'secret-payment-reference'; }
	public function get_meta( $key, $single = true ) {
		return match ( $key ) {
			'_bsc_is_showroom_sale' => $this->showroom,
			'_bsc_wompi_approved_id' => $this->approval,
			default => '',
		};
	}
	public function is_paid() { return 'completed' === $this->status; }
	public function has_status( $keys ) { return in_array( $this->status, (array) $keys, true ); }
	public function get_status() { return $this->status; }
	public function get_type() { return 'shop_order'; }
	public function get_currency() { return $this->currency; }
	public function get_created_via() { return 'checkout'; }
	public function get_total() { return 100; }
	public function get_customer_id() { return $this->account; }
	public function get_items() { return $this->lines; }
}
class WC_Order_Refund {
	public function __construct( private int $parent ) {}
	public function get_parent_id() { return $this->parent; }
	public function get_date_created() { return new DateTimeImmutable( '2026-10-31 13:00:00 UTC' ); }
	public function get_amount() { return 40; }
	public function get_items() { return array(); }
	public function get_total_tax() { return 0; }
	public function get_shipping_total() { return 0; }
}
function wc_get_order( $id ) {
	global $prior;
	return 17 === $id ? $prior : null;
}
function bsc_metrics_order_records( $args ) {
	global $orders;
	if ( 'shop_order_refund' === $args['type'] ) {
		yield new WC_Order_Refund( 17 );
		yield new WC_Order_Refund( 19 );
	} else {
		yield from $orders;
	}
}

$goods = new BSC_Test_Line( 1 );
$other = new BSC_Test_Line( 2 );
$ticket = new BSC_Test_Line( 3, true );
$web = new WC_Order( array( $goods, $other, $goods ) );
$prior = new WC_Order( array( $goods ), '2025-01-01 UTC' );
$showroom = new WC_Order( array( $goods ) );
$showroom->showroom = true;
$unverified = clone $web;
$unverified->approval = 'another-id';
$unverified->status = 'failed';
$foreign = clone $web;
$foreign->currency = 'USD';
$outside = new WC_Order( array( $other ), '2026-11-01 05:00:00 UTC' );
$orders = array( $web, clone $web, $showroom, $unverified, $foreign, $outside, new WC_Order( array( $ticket ) ), new WC_Order( array( $goods, $ticket ) ) );
$end = new DateTimeImmutable( '2026-11-01', new DateTimeZone( 'America/Bogota' ) );
$report = BSC_Business_Store::collect( $end->modify( '-28 days' ), $end );
$p = BSC_Business_Analysis::period( $report['days'] );
business_check( 5 === $p['total']['orders'] && 460.0 === $p['total']['net'] && 100.0 === $p['total']['ticket'], 'Verified payments only, local midnight and refund of an older sale' );
business_check( 160.0 === $p['channels']['web']['net'] && 1 === $p['channels']['talleres']['orders'] && 1 === $p['channels']['mixto']['orders'] && 1 === $p['channels']['showroom']['orders'], 'Mutually exclusive channels' );
business_check( 3 === $p['checkout']['created'] && 2 === $p['checkout']['confirmed'] && 1 === $p['checkout']['failed'], 'Created web orders and paid orders have different denominators' );
business_check( array( 1, 1, 1 ) === array_values( $report['excluded'] ), 'Unverified payment, foreign currency and unmatched refund reported' );
business_check( 1 === $p['observed_days'] && 15 === $p['events']['view_item'] && 4 === $report['products'][1]['web_units'] && ! isset( $report['products'][3] ), 'Historical checkout counters ignored, no workshop in merchandise sales' );
business_check( 1 === $report['web_repeat_accounts'] && 2 === $report['web_pairs']['1:2'], 'Repeated account and distinct pairs per basket' );
business_check( ! preg_match( '/secret-payment-reference|829817|private@|purchase/', json_encode( $report ) ), 'No customer identifiers, queries or payment secrets' );
$drivers = BSC_Business_Analysis::drivers( $p['total'], array( 'orders' => 3, 'ticket' => 120, 'returned' => 10 ) );
business_check( array_sum( $drivers ) === 460.0 - 350.0 && 'orders' === array_key_first( $drivers ), 'Order, ticket and refund effects reconcile exactly to the net change' );

$weeks = array_fill( 0, 12, array( 'orders' => 2, 'net' => 100 ) );
$weeks[11]['net'] = 140;
$forecast = BSC_Business_Analysis::forecast( $weeks );
business_check( 110 === (int) $forecast['next_net'] && 10.0 === $forecast['mae'], 'Walk-forward error and four-week estimate' );
foreach ( $weeks as $i => &$week ) {
	$week['net'] = 100 + 10 * $i;
}
unset( $week );
business_check( 'ultima' === BSC_Business_Analysis::forecast( $weeks )['method'], 'Last week wins on a steady trend' );
$weeks[0]['orders'] = 1;
business_check( null === BSC_Business_Analysis::forecast( $weeks ), 'No prediction on thin history' );
$base = array( 'listed' => true, 'available' => true, 'units' => 0, 'stock' => 5, 'categories' => array( 'skin' ), 'views' => 15, 'price' => 100 );
$alerts = BSC_Business_Analysis::opportunities( array(
	1 => array( 'available' => false, 'stock' => 0 ) + $base,
	2 => array( 'price' => 115 ) + $base,
	3 => array( 'units' => 20 ) + $base,
	4 => array( 'price' => 116 ) + $base,
	5 => array( 'stock' => 2 ) + $base,
	6 => array( 'categories' => array( 'hair' ) ) + $base,
	7 => array( 'stock' => null ) + $base,
) );
business_check( array( 2 ) === $alerts['options'][1] && array( 3, 5 ) === $alerts['low'], 'Price, category, available stock and seven-day cover thresholds' );

$catalog = array(
	1 => array( 'category' => 'Limpieza', 'brand' => 'BSC' ),
	2 => array( 'category' => 'Limpieza', 'brand' => 'Otra' ),
);
$private = array();
$history = new BSC_Business_Insights( $end );
$history->refund( '2026-10-30', 40 );
// A day can contain several orders but only one return visit.
foreach ( array( 80, 60, 40, 40 ) as $index => $age ) {
	$o = clone $web;
	$o->id = 770080 + $index;
	$o->placed = '2026-10-31 01:20 UTC'; // Friday 20 h in Bogotá.
	$history->payment( $o, $end->modify( '-' . ( $age + 1 ) . ' days' )->format( 'Y-m-d' ), 'web', 0 === $index ? 40 : 0, $catalog );
}
$o = clone $web;
$o->account = 0;
$o->id = 770090;
$history->payment( $o, '2026-10-31', 'showroom', 0, $catalog );
$o->account = 99199;
$o->id = 770091;
$history->payment( $o, '2026-10-31', 'web', 100, $catalog );
$o->id = 770092;
$history->payment( $o, '2026-01-01', null, 0, $catalog );
$o->account = 99198;
$o->id = 770093;
$history->payment( $o, '2026-10-31', 'web', 0, $catalog );
$insights = $history->finish( $private );
$customer = $private['accounts'][829817];
$summary = $insights['customers'];
business_check( 4 === $customer['orders'] && 3 === $customer['days'] && 360.0 === $customer['net'] && 40 === $customer['recency'], 'Net per account with partial refund, same-day purchases and local recency' );
business_check( 30 === $customer['threshold'] && 'cooling' === $customer['segment'] && 'inactive' === $private['accounts'][99199]['segment'], 'Personal cycle and insufficient-history fallback for inactive accounts' );
business_check( 1 === $summary['guest_orders'] && 3 === $summary['accounts'] && ! isset( $private['orders'][770091] ) && 99199 === array_keys( $private['accounts'] )[1], 'Guests and fully refunded orders excluded from account ranking' );
business_check( 1 === $summary['cohorts']['2026-08'][30]['repeat'] && 0 === $summary['cohorts']['2026-08'][90]['eligible'] && 0 === $summary['cohorts']['2026-10'][30]['eligible'], 'Only mature first-observed cohorts enter retention rates' );
business_check( 4 === $insights['hours']['web'][116]['orders'] && 3 === $insights['hours']['all'][143]['orders'] && 1 === $insights['hours']['showroom'][143]['orders'], 'Creation slots separate from payment date, timezone and channels' );
$rank = $insights['ranks']['category']['Limpieza'];
business_check( 3 === $rank['orders'] && 9 === $rank['units'] && 225.0 === $rank['sales'] && 2 === $rank['prior_orders'] && 21 === $rank['units_84'], 'One category per order, repeated lines and 28/84-day windows' );
business_check( 6 === $insights['ranks']['product'][1]['units'] && 3 === $insights['ranks']['brand']['Otra']['units'] && 3 === $rank['slots'][143], 'Product and brand detail reconcile with category units and peak slots' );
business_check( 365 === array_sum( array_column( $insights['months'], 'days' ) ) && 40.0 === $insights['months']['2026-10']['returned'] && 8 === array_sum( array_column( $insights['months'], 'orders' ) ), 'Year of calendar months with dated refunds' );
business_check( ! preg_match( '/829817|77008[0-3]|99199|secret-payment/', json_encode( $insights ) ), 'No internal order or account IDs in aggregate insights' );
$audit = array(
	'insights' => $insights,
	'days' => array( array( 'channels' => array( 'web' => array( 'orders' => 7 ) + BSC_Business_Analysis::LEDGER ) ) ),
	'products' => array( array( 'line_sales' => 225.0, 'units' => 9 ) ),
);
BSC_Business_Analysis::reconcile( $audit );
$failures = array();
foreach ( array( 'sales', 'hours' ) as $case ) {
	$copy = $audit;
	if ( 'sales' === $case ) {
		++$copy['products'][0]['line_sales'];
	} else {
		++$copy['insights']['missing_time'];
	}
	try {
		BSC_Business_Analysis::reconcile( $copy );
	} catch ( RuntimeException $e ) {
		$failures[] = $e->getMessage();
	}
}
business_check( array( 'business_product_totals', 'business_hour_totals' ) === $failures, 'Inconsistent amounts and missing order slots reject a snapshot' );

$orderset = new BSC_Business_Insights( $end );
for ( $i = 0; $i < 50; ++$i ) {
	$o = new WC_Order( $i < 5 ? array( $goods, $other, $other ) : ( $i < 10 ? array( $goods ) : ( $i < 15 ? array( $other ) : array( new BSC_Test_Line( 4 ) ) ) ) );
	$o->id = $i + 1;
	$orderset->payment( $o, '2026-10-30', 'web', 0, $catalog );
}
$huge = new WC_Order( array_map( static fn( $id ) => new BSC_Test_Line( $id ), range( 1, 21 ) ) );
$huge->id = 51;
$orderset->payment( $huge, '2026-10-30', 'web', 0, $catalog );
$insights = $orderset->finish( $private );
$combo = $insights['associations'][0];
business_check( 50 === $insights['eligible'] && 1 === $insights['oversize'] && 5 === $combo['orders'] && 0.1 === $combo['support'] && 0.5 === $combo['b_given_a'] && 2.5 === $combo['lift'] && $combo['candidate'], 'Basket support, confidence and lift share the same eligible universe' );
business_check( 25 === count( $private['orders'] ) && 'appeared' === $insights['ranks']['product'][1]['trend'] && null === $insights['ranks']['product'][1]['change'], 'Top 25 orders and missing comparison baseline' );
business_check( null === BSC_Business_Analysis::unit_forecast( array_fill( 0, 12, 5 ), 23 ) && 5.0 === BSC_Business_Analysis::unit_forecast( array_fill( 0, 12, 5 ), 24 )['estimate'] * 1.0, 'Unit prediction requires enough orders' );
$pay = BSC_Business_Store::event( $prior, 'COP', 'run-one', $end->getTimezone() );
$return = BSC_Business_Store::event( new WC_Order_Refund( 17 ), 'COP', 'run-one', $end->getTimezone() );
$again = BSC_Business_Store::event( $prior, 'COP', 'run-two', $end->getTimezone() );
business_check( -40.0 === $return['amount'] && $pay['order_key'] === $return['order_key'] && $pay['account_key'] !== $again['account_key'] && $pay['order_key'] !== $again['order_key'], 'Mining export links refunds within a run and rotates pseudonyms between runs' );
business_check( null === BSC_Business_Store::event( $foreign, 'COP', 'test', $end->getTimezone() ) && null === BSC_Business_Store::event( $unverified, 'COP', 'test', $end->getTimezone() ) && ! preg_match( '/829817|secret-payment|email|billing|transaction/', json_encode( $pay ) ), 'Mining export respects payment filters and omits identifiers' );
