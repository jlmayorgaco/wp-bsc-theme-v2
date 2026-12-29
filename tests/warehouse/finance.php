<?php
declare(strict_types=1);
use BSC\Warehouse\{Database, Inputs, Costs, Projector};
require_once __DIR__ . '/orders.php';
if ( 'bsc_dw_test' !== getenv( 'BSC_DW_DB' ) || '127.0.0.1' !== getenv( 'BSC_DW_HOST' ) ) {
	throw new RuntimeException( 'Solo laboratorio' );
}
$db = Database::connect( 'WRITER' );
function dw_input( Database $db, string $kind, string $rows, bool $apply = true, bool $correct = false ): void {
	$fp = fopen( 'php://memory', 'r+' );
	fwrite( $fp, Inputs::HEADERS[ $kind ] . "\n" . $rows . "\n" );
	rewind( $fp );
	try {
		Inputs::import( $db, $kind, $fp, $apply, $correct );
	} finally {
		fclose( $fp );
	}
}
$record = 'REF333,88,sale,210000,2026-01-23 12:00:00';
dw_input( $db, 'bank', $record, false );
dw_input( $db, 'bank', $record );
dw_input( $db, 'bank', $record );
$conflict = false;
try {
	dw_input( $db, 'bank', str_replace( ',88,', ',89,', $record ) );
} catch ( PDOException $e ) {
	$conflict = '23000' === $e->getCode();
}
dw_check( $conflict && 1 === $db->query( 'SELECT COUNT(*) FROM dw_bank WHERE order_id=88' )->fetchColumn(), 'DW-05 referencia única, importación repetida y conflicto bancario' );
dw_input( $db, 'cost', "P1,2025-01-01,L1,50000\nP1,2026-02-01,L2,51000" );
dw_input( $db, 'adjustment', '88:sale,11000,2000,3500.01,1000,15000,0' );
$costs = new Costs( $db, [] );
$order = new WC_Order( 88 );
$events = $costs->enrich( Projector::project( $order )['events'] );
$lines = $events['88:sale']['lines'];
dw_check( $lines[11]['unit_cost'] === 5000000 && $lines[11]['batch'] === 'L1', 'DW-06 costo vigente al pago' );
dw_check( array_sum( array_column( $lines, 'expense' ) ) === 3250001 && $lines[12]['expense'] === 2375000, 'DW-06 reparto exacto y costo de taller' );
$order->items[11]->product = 987;
$events = $costs->enrich( Projector::project( $order )['events'] );
dw_check( null === $events['88:sale']['lines'][11]['unit_cost'], 'DW-06 costo desconocido' );
