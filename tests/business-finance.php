<?php
/** Deterministic finance and import planning tests. No site credentials or database. */
if ( 'cli' !== PHP_SAPI || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
foreach ( array( 'ledger', 'inputs', 'retention', 'economics', 'purchasing', 'replenishment' ) as $module ) {
	require __DIR__ . '/../plugins/bsc-business/' . $module . '.php';
}

function wp_json_encode( $value ) { return json_encode( $value ); }
function bi_assert( bool $pass, string $name ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $name );
	}
	echo 'PASS ' . $name . PHP_EOL;
}
function bi_reject( callable $fn, string $name ): void {
	try {
		$fn();
	} catch ( InvalidArgumentException $e ) {
		bi_assert( true, $name );
		return;
	}
	bi_assert( false, $name );
}
$today = new DateTimeImmutable( '2026-05-01', new DateTimeZone( 'America/Bogota' ) );
$day = $today->format( 'Y-m-d' );
$stock = array( 'name' => 'Producto de prueba', 'stock' => 5, 'active' => true, 'warehouse' => 4, 'store' => 1 );
$inventory = array( 'P1' => $stock, 'P2' => $stock );
$book = array(
	'cost' => array( 'P1' => array( '2026-04-20' => array( 'cost' => 3000 ), '2026-03-15' => array( 'cost' => 2000 ) ) ),
	'rule' => array( 'web-wompi' => array( '2026-04-01' => array( 'freight' => 1000, 'packing' => 50, 'fee' => 50, 'other' => 0, 'percent' => 2.5 ) ) ),
);
$expenses = array( 'freight' => 800, 'packing' => 0, 'fee' => 500, 'other' => 100, 'recovered' => 1000, 'tax_back' => 200, 'refund_at_entry' => 2200, 'verified' => 9700 );
$book['order'][1]['2026-04-23'] = $expenses;
$book['order'][4]['2026-04-23'] = $expenses;
$engine = new BSC_Business_Economics( $today, $book, $inventory );
$sale = array( 'date' => '2026-04-23', 'channel' => 'web', 'method' => 'web-wompi', 'paid' => 12000, 'tax' => 1200, 'shipping' => 900, 'discount' => 1300, 'returned' => 2200 );
$line = array( 'ref' => 'P1', 'qty' => 2, 'sales' => 9900, 'native' => null );
$engine->record( array( 'id' => 1 ) + $sale, array( $line ) );
$engine->record( array( 'id' => 2, 'returned' => 0, 'date' => '2026-04-19' ) + $sale, array( $line ) );
$engine->record( array( 'id' => 3, 'returned' => 0 ) + $sale, array( array( 'ref' => 'P2' ) + $line ) );
$engine->record( array( 'id' => 4, 'returned' => 2300 ) + $sale, array( $line ) );
$engine->record( array( 'id' => 5, 'date' => '2026-03-14', 'returned' => 0 ) + $sale, array( $line ) );
$engine->record( array( 'id' => 6, 'date' => '2026-05-01' ) + $sale, array( $line ) );
$f = $engine->finish( array(), 0 );
$o = $f['orders'];
bi_assert( 6000 === $o[1]['cogs'] && 8800 === $o[1]['net'] && 2400 === $o[1]['margin'] && 'actual' === $o[1]['state'], 'Partial refund removes net tax once, no duplicate shipping or discount, real zeros override estimates' );
bi_assert( -100 === $o[1]['delta'] && 100 === $f['current']['difference'] && 1 === $f['current']['unmatched'], 'External reconciliation tracks signed differences without netting mismatches' );
bi_assert( 4000 === $o[2]['cogs'] && 350 === $o[2]['fee'] && 5400 === $o[2]['margin'] && 'estimate' === $o[2]['state'], 'Effective dates and commission percentage with fixed component' );
bi_assert( null === $o[3]['margin'] && null === $o[5]['cogs'] && null === $f['previous']['pending']['margin'], 'Missing product cost and sales preceding first effective date are unknown' );
bi_assert( null === $o[4]['margin'] && null === $o[4]['net'], 'Another refund invalidates the old recovery adjustment' );
bi_assert( 5 === count( $o ) && 48000 === $f['current']['paid'] && 24000 === $f['current']['covered'] && ! $f['plans'], 'Cutoff, coverage and absence of a budget' );
bi_assert( 15000 === $f['capital']['value'] && 5 === $f['capital']['priced'] && 10 === $f['capital']['stock'], 'Unpriced units reduce coverage and do not inflate valuation' );
$slow = new BSC_Business_Economics( $today, $book, $inventory );
$idle = $slow->finish( array( 'P1' => array_fill( 0, 28, 5 ) ), 0 );
bi_assert( 15000 === $idle['capital']['idle'] && isset( $idle['capital']['idle_refs']['P1'] ), 'Review inactive capital only after observed availability' );
bi_assert( 'P123-Babcdef' === BSC_Business_Economics::reference( 123, 'abcdef' ) && 'P123-V11' === BSC_Business_Economics::reference( 123, '', 11 ), 'Native and theme variants have distinct keys' );

$input = static fn( $kind, $rows ) => BSC_Business_Inputs::changes( $kind, $rows, $f, $book, $day );
$row = array( 'P1', 'Example', '2026-04-20', '30,00' );
bi_assert( array() === $input( 'cost', array( $row ) ), 'Re-importing identical values is a no-op' );
bi_assert( 3025 === $input( 'cost', array( array_replace( $row, array( 3 => '30.25' ) ) ) )[0]['data']['cost'], 'Decimal cost preserves hundredths' );
bi_reject( static fn() => $input( 'cost', array( $row, $row ) ), 'Duplicate business key rejects the batch' );
foreach ( array( array( 0, 'P99' ), array( 2, '2026-04-32' ), array( 2, '2027-05-05' ), array( 3, '1.234.567' ), array( 3, '-1' ), array( 3, '=1+1' ) ) as [ $key, $bad ] ) {
	bi_reject( static fn() => $input( 'cost', array( array_replace( $row, array( $key => $bad ) ) ) ), 'Reject invalid input ' . $bad );
}
$stream = fopen( 'php://memory', 'w+' );
fwrite( $stream, "\xEF\xBB\xBFreferencia;descripcion;desde;costo_puesto_bodega_cop\r\nP2;Test;2026-04-10;945,12\r\n" );
rewind( $stream );
bi_assert( 94512 === $input( 'cost', BSC_Business_Inputs::csv( $stream, 'cost' ) )[0]['data']['cost'], 'Excel-style CSV BOM and decimal comma' );
$bill = array(
	'date' => $day, 'code' => 'F-01', 'currency' => 'USD', 'fx' => '4000', 'shared' => '9000', 'subtotal' => '30',
	'lines' => "P1\t2\t10,00\r\nP2;1;20", 'basis' => 'value',
);
$invoice = static fn( $changes, $prior = array() ) => BSC_Business_Inputs::invoice( $changes + $bill, $f, $prior, $day );
$result = $invoice( array() );
bi_assert( 12900000 === $result['invoice']['landed'] && 0 === $result['invoice']['difference'] &&
	2150000 === $result['changes'][0]['data']['cost'] && 8600000 === $result['changes'][1]['data']['cost'], 'Full invoice ties to total after value-based allocation' );
$by_unit = $invoice( array( 'basis' => 'units' ) );
bi_assert( 2300000 === $by_unit['changes'][0]['data']['cost'] && 8300000 === $by_unit['changes'][1]['data']['cost'], 'Quantity allocation charges each item the same share per unit' );
bi_assert( -1 === $invoice( array( 'basis' => 'units', 'shared' => '1' ) )['invoice']['difference'], 'Show residual when unit cost rounds' );
$saved = array();
foreach ( $result['changes'] as $change ) {
	$saved['cost'][ $change['ref'] ][ $day ] = $change['data'];
}
bi_assert( ! $invoice( array(), $saved )['changes'] && ! BSC_Business_Inputs::changes( 'cost', array( array( 'P1', '', $day, '21500' ) ), $f, $saved, $day ), 'Invoice and CSV reimports preserve the original source' );
bi_reject( static fn() => $invoice( array( 'subtotal' => '29.99' ) ), 'Invoice must reconcile before saving' );
bi_reject( static fn() => $invoice( array( 'lines' => "P1;1;10\nP1;1;20" ) ), 'No duplicate reference on same invoice' );
bi_reject( static fn() => $invoice( array( 'currency' => 'COP' ) ), 'No accidental double conversion of COP' );
bi_reject( static fn() => $invoice( array( 'lines' => 'P1;0;30' ) ), 'Prevent allocating charges to zero units' );
$qrow = array( 'P1', '', $day, 'Proveedor', '2026-06-10', '10', '4000', '3500', '80000', '6500', '15', '30', '0', '5', '4', '0', '', '30' );
$q = $input( 'quote', array( $qrow ) )[0]['data'];
bi_reject( static fn() => $input( 'quote', array( array_replace( $qrow, array( 15 => '5' ) ) ) ), 'In-transit inventory needs an ETA' );
bi_reject( static fn() => $input( 'quote', array( array_replace( $qrow, array( 3 => '=malicious' ) ) ) ), 'Supplier cannot be a formula' );
$observations = array_fill( 1, 14, 3 ) + array( 15 => 0 );
$d = BSC_Business_Purchasing::demand( $observations, array( 1 => 14, 2 => 14, 15 => 15, 17 => 20 ) );
bi_assert( 2.0 === $d['rate'] && 14 === $d['days'] && 28 === $d['units'], 'Stock-adjusted rate uses matched observed days only' );
$empty = BSC_Business_Purchasing::demand( array(), array() );
$evaluate = static fn( $changes ) => BSC_Business_Purchasing::evaluate( $stock, $changes + $q, $empty, $today );
$plan = $evaluate( array() );
bi_assert( 4350000 === $plan['cost'] && 3000000 === $plan['unit_margin'] && 32 === $plan['qty'] && 8 === $plan['minimum'] && 10 === $plan['gap'], 'Landed cost, contribution, pack size and stock-out before arrival' );
bi_assert( ! isset( $evaluate( array( 'monthly' => null ) )['qty'] ) && ! isset( $evaluate( array( 'expires' => '2026-04-30' ) )['qty'] ), 'No invented velocity or expired supplier prices' );
bi_assert( 12 === $evaluate( array( 'incoming' => 30, 'eta' => '2026-05-06' ) )['qty'], 'Arrival before the new purchase reduces demand' );
bi_assert( 12 === $evaluate( array( 'incoming' => 60, 'eta' => '2026-05-26' ) )['qty'], 'Later arrival does not erase a gap before that delivery' );
bi_assert( ! isset( $evaluate( array( 'incoming' => 5, 'eta' => '2026-05-01' ) )['qty'] ) && ! isset( $evaluate( array( 'minimum' => 100 ) )['qty'] ), 'Due receipts and excessive minimums block the plan' );
bi_assert( ! isset( $evaluate( array( 'price' => 1 ) )['qty'] ) && ! isset( $evaluate( array( 'lead' => 90 ) )['qty'] ), 'Negative margin and arrivals beyond horizon excluded' );

$rows = array(
	'A' => array( 'cost' => 6, 'unit_margin' => 8, 'qty' => 1, 'minimum' => 1, 'pack' => 1, 'gap' => 0 ),
	'B' => array( 'cost' => 5, 'unit_margin' => 6, 'qty' => 2, 'minimum' => 2, 'pack' => 2, 'gap' => 0 ),
);
$allocation = BSC_Business_Purchasing::allocate( $rows, 10 );
bi_assert( array( 'B' => 2 ) === $allocation['buy'] && 12 === $allocation['margin'], 'Exact lot optimization beats return-per-peso ranking' );
for ( $b = 0; $b <= 30; ++$b ) {
	$result = BSC_Business_Purchasing::allocate( $rows, $b );
	$brute = 0;
	foreach ( array( 0, 1 ) as $i ) {
		foreach ( array( 0, 2 ) as $j ) {
			if ( $i * 6 + $j * 5 <= $b ) {
				$brute = max( $brute, 8 * $i + 6 * $j );
			}
		}
	}
	if ( $brute !== $result['margin'] || $result['spent'] > $b ) {
		throw new RuntimeException( 'Budget ' . $b );
	}
}
bi_assert( true, 'All 31 small budgets compared with exhaustive choices' );
$large = BSC_Business_Purchasing::allocate( array( 'X' => array( 'qty' => 10000 ) + $rows['A'] ), 24001 );
bi_assert( 'ratio' === $large['method'] && 24000 === $large['spent'], 'Bounded optimizer fallback stays below budget' );

// OPS-02: replenishment reading with synthetic observations.
$days = static function ( int $n, int $stock ): array {
	$out = array();
	for ( $i = 1; $i <= $n; ++$i ) {
		$out[ sprintf( '2026-03-%02d', $i ) ] = $stock;
	}
	return $out;
};
$measured = BSC_Business_Purchasing::demand( $days( 30, 5 ), array() );
$new = BSC_Business_Purchasing::demand( $days( 10, 5 ), array() );
$gone = BSC_Business_Purchasing::demand( $days( 30, 0 ), array() );
bi_assert( 'new' === BSC_Business_Replenishment::status( $new, 3 ), 'New reference goes to review' );
bi_assert( 'stockout' === BSC_Business_Replenishment::status( $gone, 0 ) && null === $gone['rate'], 'Prolonged stock-out is not measurable demand and not zero demand' );
bi_assert( 'measured' === BSC_Business_Replenishment::status( $measured, 5 ) && 'unknown' === BSC_Business_Replenishment::status( $measured, null ), 'Measured and unknown stock statuses' );
bi_assert( true === BSC_Business_Replenishment::current_rule( 3, 3 ) && false === BSC_Business_Replenishment::current_rule( 4, 3 ) && null === BSC_Business_Replenishment::current_rule( null, 3 ), 'Current rule triggers at or below the threshold' );
bi_assert( 'Solo el modelo' === BSC_Business_Replenishment::compare( false, true, 'measured' ) && 'Solo la regla' === BSC_Business_Replenishment::compare( true, false, 'measured' ) &&
	'Regla pide; falta evidencia' === BSC_Business_Replenishment::compare( true, false, 'stockout' ), 'Model and rule comparison labels' );
// 56 days: 28 for training at 2 units/day, then 28 in which sales are 1/day and 4 days out of stock.
$obs = array();
$sales = array();
for ( $i = 0; $i < 56; ++$i ) {
	$date = ( new DateTimeImmutable( '2026-03-01' ) )->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
	$obs[ $date ] = $i >= 52 ? 0 : 5;
	$sales[ $date ] = $i < 28 ? 2 : ( $i >= 52 ? 0 : 1 );
}
$bt = BSC_Business_Replenishment::backtest( $obs, $sales );
bi_assert( 48.0 === $bt['expected'] && 24 === $bt['actual'] && 4 === $bt['stockout_days'] && 1.0 === $bt['error'] && 1.0 === $bt['bias'], 'Backtest counts only days with stock and reports error and bias' );
bi_assert( null === BSC_Business_Replenishment::backtest( $days( 10, 5 ), array() ), 'No backtest without history' );
$row = BSC_Business_Replenishment::annotate( array( 'stock' => 2, 'name' => 'x' ), $new, array(), array(), 3 );
bi_assert( 'new' === $row['status'] && 'Regla pide; falta evidencia' === $row['compare'] && ! isset( $row['qty'] ), 'Annotation never creates a quantity' );
$sum = BSC_Business_Replenishment::summary( array( $row, array( 'status' => 'measured', 'compare' => 'Solo el modelo', 'backtest' => array( 'error' => 0.2 ) ) ) );
bi_assert( 1 === $sum['new'] && 1 === $sum['only_model'] && 0.2 === $sum['median_error'], 'Summary counts' );
