<?php
/** BI-05: deterministic tests of spacing, rotation and lost service. No database. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../plugins/bsc-business/retention.php';

function ret_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}

// Spacing: below 20 accounts there is no typical value, only counts.
$few = BSC_Business_Retention::spacing( array( array( 10, 20 ), array( 40 ), array() ) );
ret_check( ! $few['enough'] && null === $few['median'] && 2 === $few['accounts'] && 3 === $few['gaps'], 'Spacing with few accounts shows no typical gap' );
$many = array();
for ( $i = 1; $i <= 20; ++$i ) {
	$many[] = array( 10 * $i );
}
$s = BSC_Business_Retention::spacing( $many );
ret_check( $s['enough'] && 105.0 === $s['median'] && 50.0 === $s['p25'] && 150.0 === $s['p75'], 'Spacing median and quartiles with enough accounts' );
ret_check( array( 'd30' => 3, 'd60' => 3, 'd90' => 3, 'over' => 11 ) === $s['buckets'], 'Spacing buckets are mutually exclusive' );

// Rotation: only days with stock count, unobserved days stay unknown.
$obs = array();
$sales = array();
for ( $d = 1; $d <= 20; ++$d ) {
	$day = sprintf( '2026-05-%02d', $d );
	$obs[ $day ] = $d <= 16 ? 10 : 0;
	$sales[ $day ] = $d <= 16 ? 1 : 3;
}
$r = BSC_Business_Retention::service( $obs, $sales, 56 );
ret_check( 20 === $r['observed'] && 16 === $r['available_days'] && 4 === $r['out_days'], 'Observed, available and out days' );
ret_check( 16 === $r['units'] && 10.0 === $r['avg_stock'] && 1.6 === $r['rotation'], 'Units on out-of-stock days do not enter rotation' );
ret_check( 4 === $r['lost_days'] && $r['ranked'], 'Out days with prior demand are lost service' );
$thin = BSC_Business_Retention::service( array( '2026-05-01' => 5, '2026-05-02' => 0 ), array( '2026-05-01' => 2 ), 56 );
ret_check( ! $thin['ranked'] && null === $thin['rotation'] && null === $thin['rate'] && null === $thin['lost_days'], 'Thin exposure yields missing values, not zero' );
$obs2 = array_fill_keys( array_keys( $obs ), 5 );
$none = BSC_Business_Retention::service( $obs2, array(), 56 );
ret_check( 0.0 === $none['rotation'] && 0 === $none['lost_days'], 'Real zero sales is zero rotation, distinct from missing' );
$dead = $obs;
$never = BSC_Business_Retention::service( $dead, array(), 56 );
ret_check( null === $never['lost_days'], 'Out days without prior demand are not attributed' );

$sum = BSC_Business_Retention::summary( array( 'P1' => $obs, 'P3' => $obs2 ), array( 'P1' => $sales ), array( 'P1' => 'Uno', 'P2' => 'Dos', 'P3' => 'Tres' ), 56 );
ret_check( 2 === $sum['totals']['refs'] && 1 === $sum['totals']['unobserved'] && 1 === $sum['totals']['with_loss'] && 4 === $sum['totals']['lost_days'], 'Summary totals' );
ret_check( null === $sum['failed_by_stock'] && 'P1' === array_key_first( $sum['rows'] ), 'Failed orders by stock stay missing; ranking by rotation' );

// --- BI-05 (#159): rotation in days of inventory, lost service estimated with OPS-02, cohorts and bridge. ---
require __DIR__ . '/../plugins/bsc-business/purchasing.php';
require __DIR__ . '/../plugins/bsc-business/replenishment.php';
require __DIR__ . '/../plugins/bsc-business/analysis.php';
$approx = static fn( $a, $b ) => null !== $a && abs( $a - $b ) < 1e-9;

// Fixed 40-day series: 30 days with 10 units and 2 sold a day, then 10 days out of stock.
$obs = array();
$sales = array();
for ( $d = 0; $d < 40; ++$d ) {
	$day = ( new DateTimeImmutable( '2026-03-01' ) )->modify( "+$d days" )->format( 'Y-m-d' );
	$obs[ $day ] = $d < 30 ? 10 : 0;
	$sales[ $day ] = $d < 30 ? 2 : 0;
}
$r = BSC_Business_Retention::service( $obs, $sales, 56, 6, null, 25000.0 );
ret_check( $approx( $r['rate'], 2.0 ) && $approx( $r['days_inventory'], 3.0 ), 'Days of inventory = current stock / rate on days with stock' );
$fit = BSC_Business_Purchasing::demand( $obs, $sales );
ret_check( $approx( $fit['rate'], $r['rate'] ) && 'censored' === $r['demand_status'], 'Same rate and censored status as OPS-02 replenishment' );
ret_check( $approx( $r['lost_units'], 20.0 ) && 500000 === $r['lost_sales'] && true === $r['estimate'], 'Lost sales: OPS-02 rate x out days, priced, flagged as estimate' );
$u = BSC_Business_Retention::service( $obs, $sales, 56, null );
ret_check( null === $u['stock'] && null === $u['days_inventory'] && 'unknown' === $u['demand_status'] && $approx( $u['lost_units'], 20.0 ) && null === $u['lost_sales'], 'Unknown stock stays unknown; no price, no money' );
$thin = BSC_Business_Retention::service( array_slice( $obs, 20, null, true ), $sales, 56, 0, null, 25000.0 );
ret_check( ! $thin['ranked'] && null === $thin['lost_units'] && null === $thin['days_inventory'] && 'new' === $thin['demand_status'], 'Thin exposure: no estimate, reference in review' );
$full = BSC_Business_Retention::service( array_slice( $obs, 0, 30, true ), $sales, 56, 4, null, 25000.0 );
ret_check( 0.0 === $full['lost_units'] && 0 === $full['lost_sales'] && 'measured' === $full['demand_status'], 'No stock-out: zero lost sales, measured demand' );

// DW-07 attempts: out days with a rejected attempt show demand even without sales; days before the log are unknown.
$quiet = array_fill_keys( array_keys( $obs ), 0 );
foreach ( array_slice( array_keys( $obs ), 0, 30 ) as $day ) {
	$quiet[ $day ] = 5;
}
$req = array( '2026-04-05' => 2, '2026-04-06' => 0, '2026-04-07' => 1 );
$q = BSC_Business_Retention::service( $quiet, array(), 56, 0, $req );
ret_check( 2 === $q['request_days'] && 3 === $q['requests'] && 2 === $q['lost_days'] && null === $q['lost_units'], 'Rejected attempts mark demand days; no rate, no unit estimate' );
$none = BSC_Business_Retention::service( $quiet, array(), 56, 0, null );
ret_check( null === $none['request_days'] && null === $none['lost_days'], 'Without a DW-07 log attempts stay unknown' );

$sum = BSC_Business_Retention::summary(
	array( 'P1' => $obs, 'P2' => $quiet ), array( 'P1' => $sales ), array( 'P1' => 'Uno', 'P2' => 'Dos', 'P3' => 'Tres' ), 56,
	array( 'P1' => 6, 'P2' => null ), array( 'P1' => 25000.0 ),
	array( 'from' => '2026-04-05', 'log' => array( '2026-04-05' => array( 'P2' => 2, 'P1' => 1 ), '2026-04-07' => array( 'P2' => 1 ) ) )
);
ret_check( 1 === $sum['totals']['unknown_stock'] && 1 === $sum['totals']['estimated_refs'] && $approx( $sum['totals']['lost_units'], 20.0 ) && 500000 === $sum['totals']['lost_sales'], 'Summary: estimate totals and unknown stock count' );
ret_check( 4 === $sum['failed_by_stock'] && '2026-04-05' === $sum['requests_from'] && 2 === $sum['rows']['P2']['lost_days'] && 1 === $sum['rows']['P1']['request_days'], 'Summary: DW-07 attempts on observed stock-out days only from the first logged day' );
ret_check( 1 === $sum['totals']['censored'] && 1 === $sum['totals']['unobserved'], 'Summary: censored and unobserved counts' );

// Cohorts: denominator is the accounts with the full window; under the minimum the rate is withheld.
$rates = BSC_Business_Retention::cohort_rates(
	array( '2026-01' => array( 30 => array( 'eligible' => 12, 'repeat' => 3 ), 60 => array( 'eligible' => 9, 'repeat' => 4 ), 90 => array( 'eligible' => 0, 'repeat' => 0 ) ) ),
	array( '2026-01' => 12 )
);
ret_check( 3 === count( $rates ) && 'ok' === $rates[0]['status'] && $approx( $rates[0]['rate'], 0.25 ) && 12 === $rates[0]['size'], 'Cohort rate with denominator above the minimum' );
ret_check( 'insufficient' === $rates[1]['status'] && null === $rates[1]['rate'] && 4 === $rates[1]['repeat'] && 'open' === $rates[2]['status'], 'Insufficient sample and open window carry no rate' );

// Bridge: the buyer split of a window reconciles with the BI-01 bridge rows of the same window.
$window = array( 'orders' => 5, 'paid' => 500.0, 'accounts' => 3, 'guests' => 1, 'refunded' => 1, 'channels' => array( 'web' => array( 'orders' => 4, 'paid' => 400.0 ), 'showroom' => array( 'orders' => 1, 'paid' => 100.0 ) ) );
$rows = array( 'web' => array( 'orders' => 4, 'paid' => 400.0, 'returned' => 0.0 ), 'showroom' => array( 'orders' => 1, 'paid' => 100.0, 'returned' => 0.0 ), 'otros' => array( 'orders' => 0, 'paid' => 0.0, 'returned' => 0.0 ) );
$chk = BSC_Business_Retention::bridge_check( $window, $rows );
$bridge = BSC_Business_Analysis::bridge( $rows, $rows );
ret_check( $chk['matches'] && $bridge['current']['orders'] === $chk['orders'] && 500 === $bridge['current']['net'], 'Buyer split matches the sales bridge orders and paid amount' );
$off = BSC_Business_Retention::bridge_check( array( 'accounts' => 2 ) + $window, $rows );
$moved = BSC_Business_Retention::bridge_check( $window, array( 'web' => array( 'orders' => 5, 'paid' => 500.0 ) ) );
ret_check( ! $off['matches'] && in_array( 'clases', $off['differences'], true ) && ! $moved['matches'] && in_array( 'showroom', $moved['differences'], true ), 'A split or channel mismatch is reported, not hidden' );
ret_check( ! preg_match( '/@|customer|cliente_id/i', json_encode( array( $sum['totals'], $rates, $chk ) ) ), 'Aggregates carry no personal data' );

// Wiring in the finance calculation: current stock, 28-day paid price and the OPS-02 estimate reach the service rows.
require __DIR__ . '/../plugins/bsc-business/ledger.php';
require __DIR__ . '/../plugins/bsc-business/economics.php';
$eco = new BSC_Business_Economics(
	new DateTimeImmutable( '2026-04-10', new DateTimeZone( 'America/Bogota' ) ),
	array( 'cost' => array(), 'order' => array(), 'rule' => array(), 'quote' => array() ),
	array(
		'P1' => array( 'name' => 'Uno', 'stock' => null, 'active' => true, 'warehouse' => null, 'store' => null ),
		'P2' => array( 'name' => 'Dos', 'stock' => 6, 'active' => true, 'warehouse' => 6, 'store' => 0 ),
	)
);
foreach ( array_slice( array_keys( $obs ), 0, 30 ) as $i => $day ) {
	$eco->record(
		array( 'id' => 100 + $i, 'date' => $day, 'channel' => 'web', 'method' => 'web-bacs', 'paid' => 5000000, 'tax' => 0, 'shipping' => 0, 'discount' => 0, 'returned' => 0 ),
		array( array( 'ref' => 'P2', 'qty' => 2, 'sales' => 5000000, 'native' => null ) )
	);
}
$fin = $eco->finish( array( 'P1' => $obs, 'P2' => $obs ), 0 );
$p2 = $fin['service']['rows']['P2'];
$p1 = $fin['service']['rows']['P1'];
ret_check( $approx( $p2['days_inventory'], 3.0 ) && $approx( $p2['lost_units'], 20.0 ) && 500000 === $p2['lost_sales'] && 'censored' === $p2['demand_status'], 'Finance service row: days of inventory, censored demand and priced estimate' );
ret_check( null === $p1['stock'] && null === $p1['days_inventory'] && 0 === $p1['units'] && 1 === $fin['service']['totals']['unknown_stock'], 'Finance service row: unknown stock stays unknown' );
ret_check( null === $fin['service']['failed_by_stock'], 'Without the DW-07 log the attempts stay unknown' );
