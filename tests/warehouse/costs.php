<?php
/**
 * DW-06. Ten synthetic operations (kit, workshop, returns) against hand-computed supports, to the cent.
 * The supports are written here as literals, independently of the code that distributes costs.
 */
declare(strict_types=1);

use BSC\Warehouse\{Backup, CostControl, Costs, Loader, Privacy, Publisher, Report};

require __DIR__ . '/lab.php';

$db = dw_lab_db( 'costs', true );
dw_lab_input( $db, 'cost', [
	'P1,2026-01-01,L1,50000', 'P2-V7,2026-01-01,L2,31500.50', 'P3-Brosa,2026-01-01,L3,12000',
	'P4,2026-01-01,KIT1,87999.99', 'P1,2026-02-01,L9,99999',
] );

/** Line: product, qty, total, optional variation, BSC variant and workshop flag. */
$sale = static function ( int $id, array $lines, string $shipping, string $total ): WC_Order {
	$order = new WC_Order( $id );
	$order->items = [];
	foreach ( $lines as $line => [ $product, $qty, $amount, $variation, $variant, $workshop ] ) {
		$item = new class( $product, $qty, $amount ) extends TestItem {
			public int $variation = 0;
			public function get_variation_id() { return $this->variation; }
		};
		$item->variation = $variation;
		$item->meta = ( $variant ? [ '_bsc_product_variant_key' => $variant ] : [] ) + ( $workshop ? [ '_bsc_workshop_id' => 42 ] : [] );
		$order->items[ $line ] = $item;
	}
	$order->shipping = $shipping;
	$order->total = $total;
	return $order;
};
$return = static function ( int $id, int $product, int $qty, string $total, int $original ): WC_Order {
	$refund = refund_fixture( $id );
	$refund->date = '2026-01-28T15:00:00Z';
	$refund->total = $total;
	$refund->items = [ 71 => new TestItem( $product, -$qty, '-' . $total ) ];
	$refund->items[71]->meta['_refunded_item_id'] = $original;
	return $refund;
};
$orders = [
	101 => $sale( 101, [ 11 => [ 1, 1, '120000', 0, '', false ] ], '10000', '130000' ),
	102 => $sale( 102, [ 11 => [ 2, 2, '90000', 7, '', false ] ], '0', '90000' ),
	103 => $sale( 103, [ 11 => [ 3, 1, '45000', 0, 'rosa', false ], 12 => [ 1, 1, '120000', 0, '', false ] ], '10000', '175000' ),
	104 => $sale( 104, [ 11 => [ 4, 1, '150000', 0, '', false ] ], '12000', '162000' ),
	105 => $sale( 105, [ 11 => [ 5, 2, '80000', 0, '', true ] ], '0', '80000' ),
	106 => $sale( 106, [ 11 => [ 1, 1, '120000', 0, '', false ], 12 => [ 5, 1, '40000', 0, '', true ] ], '10000', '170000' ),
	107 => $sale( 107, [ 11 => [ 1, 3, '300000', 0, '', false ] ], '10000', '310000' ),
	108 => $sale( 108, [ 11 => [ 6, 1, '70000', 0, '', false ] ], '0', '70000' ),
	109 => $sale( 109, [ 11 => [ 1, 1, '120000', 0, '', false ] ], '0', '120000' ),
];
$orders[101]->refunds = [ $return( 201, 1, 1, '120000', 11 ) ];
$orders[102]->refunds = [ $return( 202, 2, 1, '45000', 11 ) ];
$orders[106]->refunds = [ $return( 206, 5, 1, '40000', 12 ) ];
// event, freight, packing, commission, service, workshop, recovered. 109 has no support on purpose.
dw_lab_input( $db, 'adjustment', [
	'101:sale,11000,2000,3500.01,1000,0,0', '102:sale,9000,1500,2700,0,0,0', '103:sale,8000.01,1000,1000.01,0.01,0,0',
	'104:sale,14000,3500,4500,0,0,0', '105:sale,0,0,2400,1000,30000,0', '106:sale,10000,1000,5000,0,15000,0',
	'106:refund-206,0,0,0,500,0,0', '101:refund-201,6000,0,0,1000,0,50000', '102:refund-202,0,0,0,2000,0,0',
	'107:sale,10000,2000,0,1000,0,0', '108:sale,8000,1000,2000,0,0,0',
] );
$stamp = '2026-01-29 12:00:00';
$page = static function ( $last, $id, $until, $limit ) use ( $orders, $stamp ): array {
	$rows = [];
	foreach ( array_keys( $orders ) as $n ) {
		if ( $last < $stamp || ( $last === $stamp && $n > $id ) ) {
			$rows[] = [ 'stamp' => $stamp, 'source_id' => $n, 'order_id' => $n ];
		}
	}
	return array_slice( $rows, 0, $limit );
};
( new Loader( $db, new Costs( $db, [] ) ) )->load( '2026-01-01 05:00:00', '2026-02-01 05:00:00', $page, static fn( $id ) => $orders[ $id ], true, 4 );

// Goods, expenses, recovered and contribution of each support.
$ten = [
	'101:sale,50000,17500.01,0,62499.99',
	'102:sale,63001,13200,0,13799',
	'103:sale,62000,10000.03,0,102999.97',
	'104:sale,87999.99,22000,0,52000.01',
	'105:sale,0,33400,0,46600',
	'106:sale,50000,31000,0,89000',
	'106:refund-206,0,500,0,-40500',
	'101:refund-201,0,7000,50000,-77000',
	'102:refund-202,0,2000,0,-47000',
	'107:sale,150000,13000,0,147000',
];
$check = static function ( array $rows, string $month = '' ) use ( $db ): array {
	$fp = fopen( 'php://memory', 'r+' );
	fwrite( $fp, CostControl::HEADER . "\n" . implode( "\n", $rows ) . "\n" );
	rewind( $fp );
	try {
		return CostControl::check( $db, $fp, $month );
	} finally {
		fclose( $fp );
	}
};
$before = Backup::fingerprint( $db );
$result = $check( $ten );
dw_check( $result['ok'] && 10 === $result['result']['cuadra'] && [ 'complete' => 10, 'total' => 10 ] === $result['coverage'],
	'DW-06 diez operaciones con kit, taller y retorno cuadran al centavo' );
dw_check( 1000003 === (int) $db->query( "SELECT SUM(expense) FROM dw_line WHERE event_key='103:sale'" )->fetchColumn(),
	'DW-06 los centavos repartidos suman el importe de origen' );
$wrong = $ten;
$wrong[2] = '103:sale,62000,10000.02,0,102999.97';
$result = $check( $wrong );
dw_check( !$result['ok'] && 'difiere' === $result['operations'][2]['status'] && [ 'expenses' => 1 ] === $result['operations'][2]['difference'],
	'DW-06 un centavo de diferencia se señala' );

$result = $check( array_merge( $ten, [ '108:sale,40000,11000,0,19000', '109:sale,50000,0,0,70000', '999:sale,1,0,0,1' ] ), '2026-01' );
$states = array_column( $result['operations'], 'status', 'event_key' );
dw_check( !$result['ok'] && 'sin_costo' === $states['108:sale'] && 'sin_costo' === $states['109:sale'] && 'sin_movimiento' === $states['999:sale']
	&& null === $result['operations'][10]['contribution'] && [ 'complete' => 10, 'total' => 13 ] === $result['coverage'],
	'DW-06 sin costo o sin soporte: baja la cobertura y el margen queda sin valor' );
dw_check( 12 === $result['month']['movements'] && 10 === $result['month']['complete'] && null === $result['month']['contribution'],
	'DW-06 mes con costos ausentes: cobertura 10 de 12 y contribución nula, nunca cero' );
( new Publisher( $db ) )->publish( '2026-01-31' );
$month = Report::month( $db, '2026-01' );
dw_check( null === $month['margin'] && 2 === (int) $month['missing'], 'DW-06 el corte publicado tampoco inventa margen' );
dw_check( null === $check( [ $ten[0] ], '2025-12' )['month']['contribution'], 'DW-06 mes sin movimientos no es margen cero' );

$invalid = [];
foreach ( [ [ '101:sale,-1,0,0,0' ], [ '101:deposit,1,0,0,1' ], [ $ten[0], $ten[0] ], [ '101:sale,1.001,0,0,0' ], [ '101:sale,1,0,0' ] ] as $rows ) {
	try {
		$check( $rows );
	} catch ( RuntimeException $e ) {
		$invalid[] = $e->getMessage();
	}
}
dw_check( [ 'importe_invalido', 'movimiento_invalido', 'movimiento_invalido', 'importe_invalido', 'csv_invalido' ] === $invalid,
	'DW-06 soportes mal formados se rechazan' );
$after = Backup::fingerprint( $db );
dw_check( $after['tables']['dw_line'] === $before['tables']['dw_line'] && $after['tables']['dw_money'] === $before['tables']['dw_money']
	&& $after['tables']['dw_cost'] === $before['tables']['dw_cost'], 'DW-06 el control no modifica hechos ni costos' );

// Through the command: operator switches, erasure register and exit code.
Privacy::sync( $db );
$csv = CostControl::HEADER . "\n" . implode( "\n", $ten ) . "\n";
$ok = dw_lab_cli( [ 'cost-check', '--month=2026-01' ], $csv );
$bad = dw_lab_cli( [ 'cost-check' ], CostControl::HEADER . "\n108:sale,40000,11000,0,19000\n" );
dw_check( 0 === $ok['exit'] && $ok['json']['ok'] && 1 === $bad['exit'] && false === $bad['json']['ok'],
	'DW-06 cost-check por CLI: salida 0 si cuadra y 1 si no' );
Privacy::sync( $db, [ 101 ] );
$erased = $check( [ $ten[0], $ten[7] ] );
dw_check( 2 === $erased['result']['retirado'] && null === $erased['operations'][0]['contribution'], 'DW-06 un pedido retirado no devuelve importes' );
