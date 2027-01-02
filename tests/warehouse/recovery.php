<?php
/**
 * DW-10. Rehearsal of backup and restore. The runner performs the dump and restores between the stages:
 * `seed`, `cut <dump> <partial>` and `verify`.
 */
declare(strict_types=1);

use BSC\Warehouse\{Backup, Costs, Loader, Privacy, Publisher, Report};

require __DIR__ . '/lab.php';
require __DIR__ . '/history-data.php';

$stage = $argv[1] ?? '';
$data = dw_history();
$gone = static fn( $db, int $id ) => !$db->query( "SELECT 1 FROM dw_money WHERE order_id=? UNION SELECT 1 FROM dw_bank WHERE order_id=?
	UNION SELECT 1 FROM dw_excluded WHERE order_id=? UNION SELECT 1 FROM dw_line WHERE event_key LIKE ?
	UNION SELECT 1 FROM dw_adjustment WHERE event_key LIKE ?", [ $id, $id, $id, "$id:%", "$id:%" ] )->fetchColumn();
// Orders 1004 and 1024 are bank transfers: the erasure covers bank, money and lines.
[ $early, $late ] = [ 1004, 1024 ];

if ( 'seed' === $stage ) {
	$db = dw_lab_db( 'backup', true );
	dw_lab_input( $db, 'bank', $data['bank'] );
	dw_lab_input( $db, 'cost', [ 'P1,2024-01-01,L1,50000' ] );
	dw_lab_input( $db, 'adjustment', [ "$early:sale,1000,0,0,0,0,0", "$late:sale,1000,0,0,0,0,0" ] );
	[ $page, $get ] = dw_history_source();
	( new Loader( $db, new Costs( $db, [] ) ) )->load( DW_HISTORY_FROM, DW_HISTORY_UNTIL, $page, $get, true, 100 );
	$publisher = new Publisher( $db );
	$publisher->publish( '2025-12-31' );
	$publisher->reconcile( '2024-01', $data['cash']['2024-01'], true );
	Privacy::sync( $db, [ $early ] );
	$publisher->publish( '2025-12-31' );
	$manifest = dw_lab_cli( [ 'fingerprint' ] );
	dw_check( 0 === $manifest['exit'] && 15 === count( $manifest['json']['tables'] ) && $manifest['json'] === Backup::fingerprint( $db )
		&& $manifest['json']['tables']['dw_money']['rows'] > 100 && $gone( $db, $early ), 'DW-10 huella estable de 15 tablas con una baja previa' );
	dw_lab_save( 'manifest.json', $manifest['json'] );
	dw_lab_save( 'report.json', Report::month( $db, '2024-01' ) );
	exit;
}

if ( 'cut' === $stage ) {
	[ , , $source, $target ] = $argv;
	$dump = file_get_contents( $source );
	$mark = strpos( $dump, '-- Table structure for table `dw_suppressed`' );
	dw_check( false !== $mark && str_contains( substr( $dump, -200 ), '-- Dump completed' ), 'DW-10 copia completa con marca de cierre' );
	// Cut between statements: MySQL accepts this file without any error.
	file_put_contents( $target, substr( $dump, 0, $mark ) );
	// Cut inside a statement: the client itself must fail.
	file_put_contents( "$target.mid", substr( $dump, 0, strpos( $dump, 'INSERT INTO `dw_money`' ) + 200 ) );
	exit;
}

if ( 'verify' !== $stage ) {
	exit( 2 );
}
$manifest = dw_lab_json( 'manifest.json' );
$source = dw_lab_db( 'backup' );
// The register outside the warehouse is the current one for every copy.
$register = dw_lab_json( 'options-backup.json' );
foreach ( [ 'restore', 'partial' ] as $name ) {
	dw_lab_save( "options-$name.json", $register );
}

$copy = dw_lab_db( 'restore' );
$result = dw_lab_cli( [ 'verify-copy' ], json_encode( $manifest ) );
dw_check( 0 === $result['exit'] && $result['json']['ok'] && 15 === $result['json']['tables'], 'DW-10 copia restaurada idéntica en estructura y contenido' );
$copy->query( "UPDATE dw_line SET expense=expense+1 WHERE event_key='$late:sale' AND line_id=11" );
$result = Backup::verify( $copy, $manifest );
dw_check( !$result['ok'] && [ 'dw_line' ] === array_keys( $result['different'] )
	&& $result['different']['dw_line']['expected_rows'] === $result['different']['dw_line']['rows'], 'DW-10 un centavo cambiado se detecta con conteos iguales' );
$copy->query( "UPDATE dw_line SET expense=expense-1 WHERE event_key='$late:sale' AND line_id=11" );
dw_check( Backup::verify( $copy, $manifest )['ok'], 'DW-10 huella recuperada al revertir el centavo' );

dw_lab_db( 'partial' );
$result = dw_lab_cli( [ 'verify-copy' ], json_encode( $manifest ) );
dw_check( 1 === $result['exit'] && false === $result['json']['ok'] && isset( $result['json']['different']['dw_suppressed'] )
	&& null === $result['json']['different']['dw_suppressed']['rows'], 'DW-10 copia truncada sin errores de MySQL: rechazada' );
$invalid = dw_lab_cli( [ 'verify-copy' ], '{"format":1,"tables":{}}' );
dw_check( 1 === $invalid['exit'] && str_contains( $invalid['text'], 'manifiesto_invalido' ), 'DW-10 manifiesto vacío no aprueba ninguna copia' );

// An erasure asked after the backup: the old copy still holds the detail until it is replayed.
dw_lab_db( 'backup' );
Privacy::sync( $source, [ $late ] );
dw_lab_save( 'options-restore.json', dw_lab_json( 'options-backup.json' ) );
$copy = dw_lab_db( 'restore' );
dw_check( !$gone( $copy, $late ) && $gone( $copy, $early ), 'DW-10 la copia conserva la baja anterior y aún no conoce la posterior' );
$blocked = dw_lab_cli( [ 'cost-check' ], "event_key,goods_cop,expenses_cop,recovered_cop,contribution_cop\n$late:sale,0,0,0,0\n" );
dw_check( 1 === $blocked['exit'] && str_contains( $blocked['text'], 'reaplicar_bajas_primero' ), 'DW-10 sin reaplicar no entrega detalle' );
$replay = dw_lab_cli( [ 'restore-check', '--apply' ] );
dw_check( 0 === $replay['exit'] && 1 === $replay['json']['replayed'] && $gone( $copy, $late ) && $gone( $copy, $early )
	&& 2 === (int) $copy->query( 'SELECT COUNT(*) FROM dw_suppressed' )->fetchColumn(), 'DW-10 bajas anteriores y posteriores sobreviven a la restauración' );
$replay = dw_lab_cli( [ 'restore-check', '--apply' ] );
dw_check( 0 === $replay['exit'] && 0 === $replay['json']['replayed'], 'DW-10 reaplicar dos veces da lo mismo' );
$publisher = new Publisher( $copy );
$publisher->publish( '2025-12-31' );
$report = dw_lab_json( 'report.json' );
$restored = Report::month( $copy, '2024-01' );
dw_check( $report['net'] === $restored['net'] && $report['cash'] === $restored['cash'] && $report['orders'] === $restored['orders'],
	'DW-10 totales del mes cerrado conservados' );
