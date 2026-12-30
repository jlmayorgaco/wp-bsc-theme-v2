<?php
/** BI-05: Insights + Retention inside WordPress with synthetic in-memory orders. Writes nothing. */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
bsc_business_load();
$ok = 0;
$bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

$until = new DateTimeImmutable( '2026-11-01', new DateTimeZone( 'America/Bogota' ) );
$bi = new BSC_Business_Insights( $until );
$make = static function ( int $customer, float $total ): WC_Order {
	$o = new WC_Order();
	$o->set_customer_id( $customer );
	$o->set_total( $total );
	return $o;
};
// 25 accounts: first purchase 200 days ago, second 30 days later. One account buys once. Plus guests and a full refund.
for ( $i = 1; $i <= 25; ++$i ) {
	$bi->payment( $make( 9000000 + $i, 100 ), $until->modify( '-200 days' )->format( 'Y-m-d' ), 'web', 0.0, array() );
	if ( $i > 1 ) {
		$bi->payment( $make( 9000000 + $i, 100 ), $until->modify( '-170 days' )->format( 'Y-m-d' ), 'web', 0.0, array() );
	}
}
$bi->payment( $make( 0, 100 ), $until->modify( '-10 days' )->format( 'Y-m-d' ), 'web', 0.0, array() );
$bi->payment( $make( 9000100, 100 ), $until->modify( '-10 days' )->format( 'Y-m-d' ), 'web', 100.0, array() );
$private = array();
$r = $bi->finish( $private )['customers'];
$c( 25 === $r['accounts'] && 1 === $r['guest_orders'], 'Guests kept apart from accounts' );
$c( 1 === $r['refunded_orders'], 'Fully refunded order counted apart' );
$c( 24 === $r['spacing']['accounts'] && $r['spacing']['enough'] && 30.0 === (float) $r['spacing']['median'], 'Spacing: 24 accounts, median 30 days' );
$c( 25 === array_sum( $r['cohort_sizes'] ) && 24 === $r['cohorts'][ array_key_first( $r['cohorts'] ) ][30]['repeat'], 'Cohort size and 30-day repurchase with denominator' );
$c( 365 === $r['history_days'], 'History declared' );
$c( ! preg_match( '/9000\d+/', json_encode( $r['spacing'] + array( 's' => $r['cohort_sizes'] ) ) ), 'Aggregates carry no account ids' );
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
