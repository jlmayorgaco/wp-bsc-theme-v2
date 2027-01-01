<?php
/** Standalone deterministic tests for the COP sales bridge (BI-01). Run with php tests/business-bridge.php. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../plugins/bsc-business/analysis.php';

$passed = 0;
function bridge_check( bool $ok, string $label ): void {
	global $passed;
	if ( ! $ok ) {
		echo 'FAIL ' . $label . PHP_EOL;
		exit( 1 );
	}
	++$passed;
	echo 'PASS ' . $label . PHP_EOL;
}

/** Every channel and the total must close: effects equal the integer net change. */
function bridge_closes( array $b ): bool {
	foreach ( $b['channels'] as $ch ) {
		if ( array_sum( $ch['effects'] ) !== $ch['change'] || $ch['change'] !== $ch['current']['net'] - $ch['prior']['net'] ) {
			return false;
		}
		if ( null !== $ch['funnel'] && array_sum( $ch['funnel'] ) !== $ch['change'] ) {
			return false;
		}
	}
	$sum = array_sum( $b['effects'] );
	return $sum === $b['current']['net'] - $b['prior']['net'] && abs( $b['observed_change'] - $sum - $b['residual'] ) < 1e-6;
}

function bridge_rejects( array $prior, array $current ): bool {
	try {
		BSC_Business_Analysis::bridge( $prior, $current );
	} catch ( InvalidArgumentException $e ) {
		return true;
	}
	return false;
}

$prior = array(
	'web'      => array( 'orders' => 40, 'sales' => 4800000, 'returned' => 120000, 'sessions' => 2000 ),
	'showroom' => array( 'orders' => 20, 'sales' => 2000000, 'returned' => 0 ),
	'mixto'    => array( 'orders' => 3, 'sales' => 450000, 'returned' => 0 ),
);
$current = array(
	'web'      => array( 'orders' => 30, 'sales' => 3900000, 'returned' => 0, 'sessions' => 2100 ),
	'showroom' => array( 'orders' => 22, 'sales' => 2090000, 'returned' => 50000 ),
	'talleres' => array( 'orders' => 5, 'sales' => 750000, 'returned' => 0 ),
);
$b = BSC_Business_Analysis::bridge( $prior, $current );
bridge_check( bridge_closes( $b ) && -440000 === $b['observed_change'] && 0 === $b['residual'] && $b['exact'], 'Integer COP bridge closes exactly with the observed difference, residual 0' );
bridge_check( abs( $b['effects']['volume'] - 7250000 * ( 57 - 63 ) / 63 ) <= 3, 'Total volume equals total order change at the old average ticket (within whole-peso rounding)' );
$web = $b['channels']['web'];
bridge_check( 'continuing' === $web['status'] && 300000 === $web['effects']['ticket'] && 120000 === $web['effects']['refunds'] && -1200000 === $web['effects']['volume'] + $web['effects']['mix'], 'Web: order change at old ticket, ticket at current orders, lower refunds add' );
bridge_check( 240000 === $web['funnel']['traffic'] && -1440000 === $web['funnel']['conversion'] && 0.02 === $web['prior']['conversion'], 'Sessions split the web order change into traffic and conversion' );
$new = $b['channels']['talleres'];
bridge_check( 'new' === $new['status'] && null === $new['change_pct'] && null === $new['orders_pct'] && null === $new['ticket_pct'] && null === $new['prior']['ticket'] && 750000 === $new['effects']['mix'] && 0 === $new['effects']['ticket'], 'New channel: no invented percentage, whole sale in mix' );
$gone = $b['channels']['mixto'];
bridge_check( 'gone' === $gone['status'] && -1.0 === $gone['change_pct'] && 0 === $gone['effects']['ticket'] && -450000 === $gone['effects']['volume'] + $gone['effects']['mix'], 'Gone channel loses its whole prior sale without a ticket effect' );
bridge_check( in_array( 'prior.talleres (sin fila)', $b['missing_sources'], true ) && in_array( 'current.mixto (sin fila)', $b['missing_sources'], true ) && in_array( 'prior.showroom.sessions', $b['missing_sources'], true ) && ! in_array( 'prior.web.sessions', $b['missing_sources'], true ), 'Missing rows and sessions are listed as absent sources' );

$zero = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 0, 'sales' => 0, 'returned' => 0 ) ), array( 'web' => array( 'orders' => 4, 'sales' => 400000, 'returned' => 0 ), 'showroom' => array( 'orders' => 1, 'ticket' => 90000, 'returned' => 0 ) ) );
bridge_check( bridge_closes( $zero ) && null === $zero['change_pct'] && null === $zero['channels']['web']['change_pct'] && null === $zero['channels']['web']['prior']['share'] && 490000 === $zero['effects']['volume'] && 0 === $zero['effects']['mix'], 'Zero prior period: no percentage, all growth is volume' );
bridge_check( array( 'sessions' ) === array_values( array_filter( $zero['missing_sources'], static fn( $m ) => str_contains( $m, 'sessions' ) ) ), 'Without any sessions the gap is reported once' );

$both_zero = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 0, 'sales' => 0, 'returned' => 0 ) ), array( 'web' => array( 'orders' => 0, 'sales' => 0, 'returned' => 0 ) ) );
bridge_check( bridge_closes( $both_zero ) && 'inactive' === $both_zero['channels']['web']['status'] && null === $both_zero['change_pct'] && 0 === $both_zero['observed_change'], 'Two empty windows produce a zero bridge without percentages' );

$refund_only = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 2, 'sales' => 200000, 'returned' => 0 ) ), array( 'web' => array( 'orders' => 0, 'sales' => 0, 'returned' => 30000 ) ) );
bridge_check( bridge_closes( $refund_only ) && -30000 === $refund_only['effects']['refunds'] && -230000 === $refund_only['observed_change'], 'Refund of an older sale in an empty window still closes' );

$cents = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 3, 'sales' => 100000.4, 'returned' => 0 ) ), array( 'web' => array( 'orders' => 2, 'sales' => 90000.2, 'returned' => 0.3 ) ) );
bridge_check( bridge_closes( $cents ) && ! $cents['exact'] && -0.5 === $cents['residual'] && -10000.5 === $cents['observed_change'], 'Fractional COP: explicit rounding residual, effects plus residual equal the observed change' );

$period = array(
	'web'      => array( 'orders' => 3, 'paid' => 300.0, 'refunds' => 1, 'returned' => 10.0, 'net' => 290.0, 'ticket' => 100.0 ),
	'talleres' => array( 'orders' => 0, 'paid' => 0.0, 'refunds' => 0, 'returned' => 0.0, 'net' => 0.0, 'ticket' => null ),
);
$after = array(
	'web'      => array( 'orders' => 5, 'paid' => 450.0, 'refunds' => 0, 'returned' => 0.0, 'net' => 450.0, 'ticket' => 90.0 ),
	'talleres' => array( 'orders' => 0, 'paid' => 0.0, 'refunds' => 0, 'returned' => 0.0, 'net' => 0.0, 'ticket' => null ),
);
$compat = BSC_Business_Analysis::bridge( $period, $after );
$drivers = BSC_Business_Analysis::drivers( BSC_Business_Analysis::total( array( array( 'channels' => $after ) ) ), BSC_Business_Analysis::total( array( array( 'channels' => $period ) ) ) );
bridge_check( bridge_closes( $compat ) && (int) round( $drivers['orders'] ) === $compat['effects']['volume'] + $compat['effects']['mix'] && (int) round( $drivers['ticket'] ) === $compat['effects']['ticket'] && (int) $drivers['refunds'] === $compat['effects']['refunds'], 'Accepts period() rows and matches drivers() on a single active channel' );

$rate = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 10, 'sales' => 1000000, 'returned' => 0, 'conversion' => 0.02 ) ), array( 'web' => array( 'orders' => 10, 'sales' => 1000000, 'returned' => 0, 'conversion' => 0.025 ) ) );
bridge_check( bridge_closes( $rate ) && 500.0 === $rate['channels']['web']['prior']['sessions'] && -200000 === $rate['channels']['web']['funnel']['traffic'] && 200000 === $rate['channels']['web']['funnel']['conversion'], 'Conversion without sessions derives sessions; traffic and conversion offset' );

$first = BSC_Business_Analysis::bridge( array( 'web' => array( 'orders' => 0, 'sales' => 0, 'returned' => 0, 'sessions' => 300 ), 'showroom' => array( 'orders' => 2, 'sales' => 100000, 'returned' => 0 ) ), array( 'web' => array( 'orders' => 3, 'sales' => 240000, 'returned' => 0, 'sessions' => 310 ), 'showroom' => array( 'orders' => 2, 'sales' => 100000, 'returned' => 0 ) ) );
bridge_check( bridge_closes( $first ) && 0 === $first['channels']['web']['funnel']['traffic'] && 240000 === $first['channels']['web']['funnel']['conversion'] && 0.0 === $first['channels']['web']['prior']['conversion'],'First sales over existing traffic are a conversion effect' );

bridge_check( bridge_rejects( array( 'web' => array( 'orders' => -1, 'sales' => 0, 'returned' => 0 ) ), array() ), 'Rejects negative orders' );
bridge_check( bridge_rejects( array( 'web' => array( 'orders' => 1, 'sales' => '1000', 'returned' => 0 ) ), array() ), 'Rejects numbers sent as text' );
bridge_check( bridge_rejects( array( 'web' => array( 'orders' => 0, 'sales' => 1000, 'returned' => 0 ) ), array() ), 'Rejects sales without orders' );
bridge_check( bridge_rejects( array( 'web' => array( 'orders' => 2, 'sales' => 1000, 'ticket' => 900, 'returned' => 0 ) ), array() ), 'Rejects a ticket inconsistent with sales and orders' );
bridge_check( bridge_rejects( array( 'web' => array( 'orders' => 5, 'sales' => 1000, 'returned' => 0, 'sessions' => 4 ) ), array() ), 'Rejects more orders than sessions' );
bridge_check( bridge_rejects( array( 'web' => array( 'orders' => 5, 'sales' => 1000, 'returned' => 0, 'conversion' => 1.5 ) ), array() ), 'Rejects a conversion outside 0..1' );
bridge_check( bridge_rejects( array( 'web' => array( 'sales' => 1000 ) ), array() ), 'Rejects a row without orders' );

mt_srand( 155 );
$ok = true;
for ( $i = 0; $i < 500 && $ok; ++$i ) {
	$a = array();
	$c = array();
	foreach ( array( 'web', 'showroom', 'talleres', 'mixto', 'otros' ) as $key ) {
		foreach ( array( 'a', 'c' ) as $side ) {
			if ( 0 === mt_rand( 0, 5 ) ) {
				continue;
			}
			$orders = mt_rand( 0, 3 ) ? mt_rand( 0, 400 ) : 0;
			$row = array( 'orders' => $orders, 'sales' => $orders * mt_rand( 1000, 900000 ) + ( $orders ? mt_rand( 0, 999 ) : 0 ), 'returned' => mt_rand( 0, 2 ) ? 0 : mt_rand( 0, 500000 ) );
			if ( mt_rand( 0, 1 ) ) {
				$row['sessions'] = $orders + mt_rand( 0, 20000 );
			}
			if ( 'a' === $side ) {
				$a[ $key ] = $row;
			} else {
				$c[ $key ] = $row;
			}
		}
	}
	$r = BSC_Business_Analysis::bridge( $a, $c );
	$ok = bridge_closes( $r ) && $r['exact'] && ( $r['prior']['net'] > 0 || null === $r['change_pct'] );
}
bridge_check( $ok, '500 seeded random integer cases close exactly, including new, gone and empty channels' );

$php = escapeshellarg( PHP_BINARY );
$tool = escapeshellarg( __DIR__ . '/../tools/bsc-sales-bridge.php' );
exec( $php . ' ' . $tool . ' --example --json', $lines, $code );
$cli = json_decode( implode( "\n", $lines ), true );
bridge_check( 0 === $code && is_array( $cli ) && true === $cli['exact'] && $cli['observed_change'] === array_sum( $cli['effects'] ), 'CLI --example --json closes exactly' );
$lines = array();
exec( $php . ' ' . $tool . ' --example', $lines, $code );
bridge_check( 0 === $code && str_contains( implode( "\n", $lines ), 'sin base' ) && str_contains( implode( "\n", $lines ), 'cierra exacto' ), 'CLI text output shows no-base percentages and exact closing' );
$tmp = tempnam( sys_get_temp_dir(), 'bscbridge' );
try {
	file_put_contents( $tmp, json_encode( array( 'prior' => array( 'channels' => array( 'web' => array( 'orders' => 0, 'sales' => 5, 'returned' => 0 ) ) ), 'current' => array( 'channels' => array() ) ) ) );
	$lines = array();
	exec( $php . ' ' . $tool . ' --input ' . escapeshellarg( $tmp ) . ' 2>&1', $lines, $code );
	bridge_check( 2 === $code && str_contains( implode( "\n", $lines ), 'ventas sin pedidos' ), 'CLI rejects inconsistent input with exit 2' );
	file_put_contents( $tmp, json_encode( array( 'prior' => array( 'channels' => $prior ), 'current' => array( 'channels' => $current ) ) ) );
	$lines = array();
	exec( $php . ' ' . $tool . ' --input=' . escapeshellarg( $tmp ) . ' --json', $lines, $code );
	bridge_check( 0 === $code && json_decode( implode( "\n", $lines ), true ) === json_decode( json_encode( $b, JSON_PRESERVE_ZERO_FRACTION ), true ), 'CLI --input reproduces the library result' );
	$lines = array();
	exec( $php . ' ' . $tool . ' 2>&1', $lines, $code );
	bridge_check( 1 === $code, 'CLI without arguments prints usage and exits 1' );
} finally {
	unlink( $tmp );
}

echo PHP_EOL . 'RESULT ' . $passed . ' PASS, 0 FAIL' . PHP_EOL;
