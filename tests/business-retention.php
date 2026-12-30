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
