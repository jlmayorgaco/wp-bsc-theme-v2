<?php
declare(strict_types=1);
use BSC\Warehouse\{Database,Loader,Publisher,Costs,Report};

require_once __DIR__ . '/inventory.php';
$reader = Database::connect( 'READER' );
foreach ( [ 'SELECT * FROM dw_money', 'DELETE FROM dw_daily' ] as $sql ) {
	$denied = false;
	try {
		$reader->query( $sql );
	} catch ( PDOException $e ) {
		$denied = '42000' === $e->getCode();
	}
	dw_check( $denied, 'DW-02 lector restringido' );
}
$loader = new Loader( $db, new Costs( $db, [] ) );
$publisher = new Publisher( $db );
$from = '2026-01-01 05:00:00';
$until = '2026-03-01 05:00:00';
$orders = [ 88 => new WC_Order( 88 ), 90 => new WC_Order( 90 ) ];
$orders[88]->method = 'transferencia';
$orders[88]->refunds = [ refund_fixture( 98 ), refund_fixture( 99 ) ];
$orders[90]->date = '2026-02-10 10:00 UTC';
$orders[90]->refunds = [ refund_fixture( 106 ) ];
$orders[90]->refunds[0]->items = [];
$stamp = '2026-02-15 05:00:00';
$page = static function ( $last, $id, $end, $limit ) use ( $stamp ): array {
	$out = [];
	foreach ( [ 88,90,98,99 ] as $n ) {
		if ( $last < $stamp || ( $last === $stamp && $n > $id ) ) {
			$out[] = [ 'stamp' => $stamp, 'source_id' => $n, 'order_id' => $n > 90 ? 88 : $n ];
		}
	}
	return array_slice( $out, 0, $limit );
};
$get = static fn( $id ) => $orders[ $id ];
$loader->load( $from, $until, $page, $get, false, 1 );
dw_check( !$db->query( 'SELECT 1 FROM dw_money' )->fetchColumn(), 'DW-08 simulación sin hechos' );
try {
	$loader->load( $from, $until, $page, static fn( $id ) => $id === 90 ? null : $get( $id ), true, 1 );
} catch ( RuntimeException $e ) {
	dw_check( 'revisar_orden_ausente' === $e->getMessage(), 'DW-08 segunda página interrumpida' );
}
$blocked = false;
try {
	$publisher->publish( '2026-02-28' );
} catch ( RuntimeException $e ) {
	$blocked = 'carga_incompleta' === $e->getMessage();
}
dw_check( $blocked, 'DW-08 no publicar carga incompleta' );
$resumed = $loader->load( $from, $until, $page, $get, true, 1 );
dw_check( $resumed['seen'] === 3, 'DW-08 reanudar desde la segunda página' );
for ( $i = 0; $i < 3; ++$i ) {
	$loader->load( $from, $until, $page, $get, true, 2 );
}
dw_check( 5 === $db->query( 'SELECT COUNT(*) FROM dw_money' )->fetchColumn(), 'DW-03 tres repeticiones sin duplicados' );
$published = $publisher->publish( '2026-02-28' );
$jan = Report::month( $reader, '2026-01' );
$feb = Report::month( $reader, '2026-02' );
dw_check( 20000000 === (int) $jan['net'] && 21000000 === (int) $jan['cash'] && 12749999 === (int) $jan['margin'], 'DW-01 corte del panel en centavos, sin inflar por líneas' );
dw_check( 16000000 === (int) $feb['net'] && 15000000 === (int) $feb['cash'] && 1 === (int) $feb['issues'] && null === $feb['margin'], 'DW-04 pendiente y costos ausentes visibles' );
dw_check( !$publisher->reconcile( '2026-02', [ 'wompi' => 19000000, 'transferencia' => -4000000 ] )['canClose'], 'DW-04 no cerrar con devolución sin desglose' );
dw_check( !$publisher->reconcile( '2026-01', [ 'transferencia' => 100 ] )['canClose'], 'DW-08 cuadrar contra control externo' );
dw_check( $publisher->reconcile( '2026-01', [ 'transferencia' => 21000000 ], true )['canClose'], 'DW-08 cierre conciliado' );
dw_input( $db, 'cost', 'P1,2026-01-15,L3,60000' );
$stale = false;
try {
	$publisher->publish( '2026-02-28' );
} catch ( RuntimeException $e ) {
	$stale = 'reconstruir_tras_importacion' === $e->getMessage();
}
dw_check( $stale, 'DW-09 sin republicar datos obsoletos tras un CSV' );
$loader->load( $from, $until, $page, $get, true, 2 );
$published = $publisher->publish( '2026-02-28' );
dw_check( 12749999 === (int) Report::month( $reader, '2026-01' )['margin'], 'DW-06 cierre inmutable ante corrección de costos' );
$db->query( "UPDATE dw_line SET net=net+1 WHERE event_key='90:sale' AND line_id=11" );
$failed = false;
try {
	$publisher->publish( '2026-02-28' );
} catch ( RuntimeException $e ) {
	$failed = $e->getMessage() === 'descuadre_de_lineas';
}
dw_check( $failed && $published['run'] === (int) Report::month( $reader, '2026-01' )['run_id'], 'DW-09 conservar último corte ante descuadre' );
$db->query( "UPDATE dw_line SET net=net-1 WHERE event_key='90:sale' AND line_id=11" );
$busy = false;
try {
	$db->exclusive( static fn() => Database::connect( 'WRITER' )->exclusive( static fn() => false ) );
} catch ( RuntimeException $e ) {
	$busy = $e->getMessage() === 'lote_en_curso';
}
dw_check( $busy, 'DW-09 bloqueo entre dos conexiones' );

// DW-03. A modified order in an open month is replaced, never appended. Leave the fixtures as found.
$rows90 = static fn() => $db->query( 'SELECT event_key,cash FROM dw_money WHERE order_id=90 ORDER BY event_key' )->fetchAll( PDO::FETCH_KEY_PAIR );
$original = $rows90();
$orders[90]->refunds[] = refund_fixture( 107 );
$loader->load( $from, $until, $page, $get, true, 2 );
$loader->load( $from, $until, $page, $get, true, 2 );
$modified = $rows90();
array_pop( $orders[90]->refunds );
$loader->load( $from, $until, $page, $get, true, 2 );
dw_check( count( $modified ) === count( $original ) + 1 && isset( $modified['90:refund-107'] ) && $rows90() === $original,
	'DW-03 pedido modificado reemplaza sus movimientos' );

// DW-08. Neither a changed nor a late movement may enter the closed month.
$facts = static fn() => $db->query( 'SELECT event_key,cash,shipping FROM dw_money WHERE order_id=88 ORDER BY event_key' )->fetchAll( PDO::FETCH_ASSOC );
$closed = $facts();
$rejected = [];
$late = refund_fixture( 108 );
$late->date = '2026-01-25T12:00:00Z';
foreach ( [ 'changed', 'late' ] as $case ) {
	if ( 'changed' === $case ) {
		$orders[88]->shipping = '11000';
	} else {
		$orders[88]->refunds[] = $late;
	}
	try {
		$loader->load( $from, $until, $page, $get, true, 2 );
	} catch ( RuntimeException $e ) {
		$rejected[] = $e->getMessage();
	}
	if ( 'changed' === $case ) {
		$orders[88]->shipping = '10000';
	} else {
		array_pop( $orders[88]->refunds );
	}
	// Completes the interrupted cursor with the original order.
	$loader->load( $from, $until, $page, $get, true, 2 );
}
dw_check( [ 'movimiento_en_mes_cerrado', 'evento_tardio_requiere_revision' ] === $rejected && $facts() === $closed,
	'DW-08 mes cerrado sin cambios ni eventos tardíos' );
