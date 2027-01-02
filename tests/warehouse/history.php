<?php
/** DW-08. Long history, a process killed while writing its second page, resume and repeat. */
declare(strict_types=1);

use BSC\Warehouse\{Costs, Database, Loader, Publisher, Report};

require __DIR__ . '/lab.php';
require __DIR__ . '/history-data.php';

$data = dw_history();
$ref = dw_lab_db( 'history_ref', true );
dw_lab_input( $ref, 'bank', $data['bank'] );
[ $page, $get ] = dw_history_source();
$reference = ( new Loader( $ref, new Costs( $ref, [] ) ) )->load( DW_HISTORY_FROM, DW_HISTORY_UNTIL, $page, $get, true, DW_HISTORY_PAGE );
( new Publisher( $ref ) )->publish( '2025-12-31' );

$db = dw_lab_db( 'history', true );
dw_lab_input( $db, 'bank', $data['bank'] );
$totals = static fn( Database $db ) => [
	$db->query( 'SELECT business_day,method,currency,COUNT(*) n,SUM(cash) cash,SUM(net) net,SUM(shipping) shipping,SUM(issues) issues
		FROM dw_money GROUP BY business_day,method,currency ORDER BY business_day,method,currency' )->fetchAll( PDO::FETCH_ASSOC ),
	$db->query( 'SELECT business_day,reason,currency,order_id,amount FROM dw_excluded ORDER BY order_id' )->fetchAll( PDO::FETCH_ASSOC ),
	$db->query( 'SELECT event_key,COUNT(*) n,SUM(net) net FROM dw_line GROUP BY event_key ORDER BY event_key' )->fetchAll( PDO::FETCH_ASSOC ),
];
$count = static fn() => (int) $db->query( 'SELECT COUNT(*) FROM dw_money' )->fetchColumn();
dw_check( $reference['seen'] === count( $data['orders'] ) && count( $data['orders'] ) > 5 * DW_HISTORY_PAGE,
	'DW-08 historial de referencia: 24 meses, ' . count( $data['orders'] ) . ' pedidos en varias páginas' );

// The worker writes page 2 inside its transaction and blocks on the cursor row; then it is killed.
$written = 0;
dw_lab_hold( $db, array_merge( dw_lab_php(), [ __DIR__ . '/worker.php', 'history' ] ),
	"SELECT * FROM dw_cursor WHERE job='orders' FOR UPDATE", 'INSERT INTO dw_cursor', true,
	static function ( array $running ) use ( $db, $count, &$written ): void {
		$written = $count();
		dw_lab_kill( $db, $running );
	} );
$cursor = $db->query( "SELECT * FROM dw_cursor WHERE job='orders'" )->fetch( PDO::FETCH_ASSOC );
$run = $db->query( 'SELECT state,finished FROM dw_runs ORDER BY id DESC LIMIT 1' )->fetch( PDO::FETCH_ASSOC );
$firstPage = array_slice( array_keys( $data['orders'] ), 0, DW_HISTORY_PAGE );
$kept = array_map( 'intval', $db->query( 'SELECT order_id FROM dw_money UNION SELECT order_id FROM dw_excluded' )->fetchAll( PDO::FETCH_COLUMN ) );
sort( $kept );
dw_check( !$cursor['complete'] && (int) $cursor['source_id'] === end( $firstPage ) && $kept === $firstPage && $count() === $written
	&& 'running' === $run['state'] && null === $run['finished'],
	'DW-08 proceso muerto a mitad de la segunda página: queda solo la primera y el cursor al final de ella' );
$blocked = '';
try {
	( new Publisher( $db ) )->publish( '2025-12-31' );
} catch ( RuntimeException $e ) {
	$blocked = $e->getMessage();
}
dw_check( 'carga_incompleta' === $blocked && !$db->query( 'SELECT 1 FROM dw_publication' )->fetchColumn(), 'DW-08 no publica tras la interrupción' );

[ $code ] = dw_lab_finish( dw_lab_start( array_merge( dw_lab_php(), [ __DIR__ . '/worker.php', 'history' ] ) ) );
dw_check( 0 === $code && $totals( $db ) === $totals( $ref )
	&& 'interrupted' === $db->query( "SELECT state FROM dw_runs WHERE job='orders' ORDER BY id LIMIT 1" )->fetchColumn(),
	'DW-08 otro proceso reanuda: mismos totales por medio, fecha y divisa que sin corte' );
$loader = new Loader( $db, new Costs( $db, [] ) );
$loader->load( DW_HISTORY_FROM, DW_HISTORY_UNTIL, $page, $get, true, 7 );
$loader->load( DW_HISTORY_FROM, DW_HISTORY_UNTIL, $page, $get, true, 100 );
dw_check( $totals( $db ) === $totals( $ref ), 'DW-08 repetir con otro tamaño de página no duplica' );

$publisher = new Publisher( $db );
$publisher->publish( '2025-12-31' );
$daily = static fn( Database $db ) => $db->query( 'SELECT business_day,net,cash,orders,margin,missing,issues FROM dw_daily ORDER BY business_day' )->fetchAll( PDO::FETCH_ASSOC );
dw_check( $daily( $db ) === $daily( $ref ), 'DW-08 mismo corte diario publicado' );

// Every month against the independent control: no unexplained difference.
$unexplained = $labels = [];
foreach ( $data['cash'] as $month => $control ) {
	$result = $publisher->reconcile( $month, $control );
	$expected = isset( $data['pending'][ $month ] ) ? 1 : 0;
	if ( $result['cash'] !== $control || $result['pending'] !== $expected || $result['canClose'] !== !$expected || 'con_movimientos' !== $result['period'] ) {
		$unexplained[] = $month;
	}
	foreach ( $result['excluded'] as $row ) {
		$labels[ $row['reason'] . ':' . $row['currency'] ] = ( $labels[ $row['reason'] . ':' . $row['currency'] ] ?? 0 ) + (int) $row['records'];
	}
}
ksort( $labels );
dw_check( 22 === count( $data['cash'] ) && !$unexplained, 'DW-08 22 meses cuadran por medio; los pendientes son los esperados' );
dw_check( [ 'currency:USD' => 3, 'unverified:COP' => count( $data['pending'] ) ] === $labels && 3 === count( $data['pending'] ),
	'DW-08 faltantes etiquetados por causa y divisa' );

$empty = array_map( static fn( $month ) => $publisher->reconcile( $month )['period'], DW_HISTORY_EMPTY );
$outside = array_map( static fn( $month ) => $publisher->reconcile( $month )['period'], [ '2023-12', '2026-01' ] );
dw_check( [ 'sin_movimientos', 'sin_movimientos' ] === $empty, 'DW-08 mes cargado y vacío: sin movimientos' );
dw_check( [ 'sin_cobertura', 'sin_cobertura' ] === $outside && null === Report::month( $db, '2023-12' ), 'DW-08 mes no cargado: sin cobertura' );
dw_check( 'cobertura_parcial' === Report::period( '2025-12-01', '2025-12-31', '2024-01-01', '2025-12-15', false )
	&& 'cobertura_parcial' === Report::period( '2024-01-01', '2024-01-31', '2024-01-10', '2025-12-31', true ),
	'DW-08 mes a medias no se afirma vacío ni completo' );
