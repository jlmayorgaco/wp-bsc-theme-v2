<?php
/** Goal, run-rate and contribution panel. Deterministic fixtures, no database. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../plugins/bsc-business/goal.php';

function bg_assert( bool $pass, string $name ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $name );
	}
	echo 'PASS ' . $name . PHP_EOL;
}
function bg_order( string $date, array $o = array() ): array {
	return $o + array(
		'date' => $date, 'channel' => 'web', 'wompi' => true, 'paid' => 1000000, 'returned' => 0, 'tax' => 100000, 'discount' => 50000,
		'net' => 900000, 'cogs' => 400000, 'recovered' => 0, 'freight' => 80000, 'packing' => 10000, 'fee' => 40000, 'other' => 0,
		'margin' => 370000, 'missing' => array(),
	);
}
$tz = new DateTimeZone( 'America/Bogota' );

// Periods.
$p = BSC_Business_Goal::period( new DateTimeImmutable( '2026-04-10 15:00', $tz ), 'month' );
bg_assert( '2026-04-01' === $p['from'] && '2026-04-30' === $p['to'] && 30 === $p['days'] && 9 === $p['elapsed'] && 21 === $p['remaining'], 'Month: nine closed days, today counts as remaining' );
$w = BSC_Business_Goal::period( new DateTimeImmutable( '2026-04-12', $tz ), 'week' );
bg_assert( '2026-04-06' === $w['from'] && '2026-04-12' === $w['to'] && 6 === $w['elapsed'] && 1 === $w['remaining'], 'Week starts Monday and ends Sunday' );
$first = BSC_Business_Goal::period( new DateTimeImmutable( '2026-04-01', $tz ), 'month' );
bg_assert( 0 === $first['elapsed'] && 30 === $first['remaining'], 'First day has no closed days' );

// Config and owners.
bg_assert( array( 'kind' => 'week', 'amount' => 5000000 ) === BSC_Business_Goal::sanitize( 'week', '5.000.000' ), 'Amount accepts thousands separators' );
bg_assert( null === BSC_Business_Goal::sanitize( 'month', '0' ) && null === BSC_Business_Goal::sanitize( 'month', '-5' ) && null === BSC_Business_Goal::sanitize( 'month', 'abc' ) && null === BSC_Business_Goal::sanitize( 'month', '1e9' ), 'Invalid goals are rejected' );
bg_assert( 'month' === BSC_Business_Goal::sanitize( 'otro', '10' )['kind'], 'Unknown period falls back to monthly' );
bg_assert( array( 'kind' => 'month', 'amount' => 0 ) === BSC_Business_Goal::config( false ), 'Missing option means no goal' );
$owners = BSC_Business_Goal::owners( array( 'gap' => str_repeat( 'a', 200 ), 'cost' => array( 'x' ) ) );
bg_assert( 80 === strlen( $owners['gap'] ) && '' === $owners['cost'] && '' === $owners['discount'], 'Owners are bounded text for exactly three actions' );

// Fixtures: only Wompi-approved paid orders in [from, cutoff) count.
$period = BSC_Business_Goal::period( new DateTimeImmutable( '2026-04-11', $tz ), 'month' );
$orders = array(
	1 => bg_order( '2026-04-02' ),
	2 => bg_order( '2026-04-05', array( 'returned' => 200000, 'net' => 720000, 'margin' => 190000, 'recovered' => 0 ) ),
	3 => bg_order( '2026-04-06', array( 'wompi' => false ) ),
	4 => bg_order( '2026-04-07', array( 'net' => null, 'margin' => null, 'missing' => array( 'P9' ) ) ),
	5 => bg_order( '2026-03-31' ),
	6 => bg_order( '2026-04-11' ),
	7 => bg_order( '2026-04-09', array( 'cogs' => 500000, 'recovered' => 100000, 'margin' => 370000 ) ),
);
unset( $orders[3]['wompi'] );
$s = BSC_Business_Goal::summarize( $orders, $period, 100000, true );
bg_assert( 4 === $s['orders'] && array( 1, 2, 4, 7 ) === array_column( $s['rows'], 'id' ), 'Excludes non-Wompi, previous month and the open day' );
bg_assert( 3800000 === $s['received'], 'Received is paid minus refunds for every counted order' );
bg_assert( 3 === $s['covered_orders'] && 1 === $s['missing_orders'], 'Missing cost orders are counted apart' );
bg_assert( 10000000 === $s['goal'] && 0.38 === $s['progress'] && 6200000 === $s['gap'], 'Progress and gap against the goal' );
bg_assert( 20 === $period['remaining'] && 310000 === $s['per_day'], 'Needed per remaining day rounds up' );
bg_assert( 11400000 === $s['projection'] && 1400000 === $s['projection_gap'], 'Run-rate projection' );
foreach ( $s['rows'] as $r ) {
	if ( null !== $r['contribution'] ) {
		bg_assert( $r['contribution'] === $orders[ $r['id'] ]['margin'], 'Contribution of order ' . $r['id'] . ' equals the ledger margin' );
	}
}
bg_assert( 930000 === $s['sum']['contribution'] && 150000 === $s['sum']['discount'] && 1200000 === $s['sum']['product'], 'Contribution sums only orders with complete cost, product cost is net of recovered' );
$missing = array_values( array_filter( $s['rows'], static fn( $r ) => 4 === $r['id'] ) )[0];
bg_assert( null === $missing['contribution'] && null === $missing['product'] && array( 'P9' ) === $missing['missing'], 'Missing cost is unknown, never zero' );

// Blocked or thin data.
$early = BSC_Business_Goal::summarize( $orders, BSC_Business_Goal::period( new DateTimeImmutable( '2026-04-03', $tz ), 'month' ), 100000, true );
bg_assert( null === $early['projection'], 'Fewer than three closed days gives no projection' );
$stale = BSC_Business_Goal::summarize( $orders, $period, 100000, false );
bg_assert( null === $stale['projection'] && ! $stale['complete'], 'Incomplete cutoff blocks the projection' );
$none = BSC_Business_Goal::summarize( $orders, $period, 0, true );
bg_assert( null === $none['gap'] && null === $none['progress'] && null === $none['per_day'], 'Without a goal there is no gap' );
$met = BSC_Business_Goal::summarize( $orders, $period, 20, true );
bg_assert( 0 === $met['gap'] && 0 === $met['per_day'], 'Goal reached leaves no gap' );
$empty = BSC_Business_Goal::summarize( array(), $period, 100000, true );
bg_assert( 0 === $empty['orders'] && 0 === $empty['received'] && 0 === $empty['sum']['contribution'] && 0 === $empty['covered_orders'], 'Empty period' );

// Actions.
$a = BSC_Business_Goal::actions( $s, array( 'gap' => 'Ana' ) );
bg_assert( 3 === count( $a ) && 'Ana' === $a['gap']['owner'] && '' === $a['cost']['owner'] && str_contains( $a['cost']['text'], '1 de 4 pedidos están sin costo' ), 'Three actions with editable owner and missing cost count' );
bg_assert( 3 === count( BSC_Business_Goal::actions( $empty, array() ) ) && 3 === count( BSC_Business_Goal::actions( $none, array() ) ), 'Always three actions, also without data or goal' );

// CSV reconciliation: TOTAL row equals the sum of the order rows, in cents.
$csv = BSC_Business_Goal::csv( $s );
$head = array_shift( $csv );
$total = array_shift( $csv );
bg_assert( 'TOTAL' === $total[0] && count( $csv ) === $s['orders'] && 13 === count( $head ) && 13 === count( $total ), 'CSV shape: header, TOTAL, one row per order' );
foreach ( range( 3, 10 ) as $col ) {
	$sum = 0;
	foreach ( $csv as $row ) {
		$sum += '' === $row[ $col ] ? 0 : (int) round( $row[ $col ] * 100 );
	}
	bg_assert( $sum === (int) round( $total[ $col ] * 100 ), 'CSV column ' . $head[ $col ] . ' sums to the TOTAL row' );
}
bg_assert( (int) round( $total[3] * 100 ) === $s['received'] && (int) round( $total[10] * 100 ) === $s['sum']['contribution'], 'CSV total matches the panel figures' );
bg_assert( 'parcial' === $total[11] && 'sin costo' === array_values( array_filter( $csv, static fn( $r ) => 4 === $r[0] ) )[0][11], 'CSV marks partial total and rows without cost' );
