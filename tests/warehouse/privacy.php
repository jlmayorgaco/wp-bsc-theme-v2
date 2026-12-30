<?php
declare(strict_types=1);

use BSC\Warehouse\{Command,Database,Privacy,Publisher,Report,Loader,Costs};
require __DIR__ . '/contract.php';
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/bootstrap.php';
if ( getenv( 'BSC_DW_HOST' ) !== '127.0.0.1' || getenv( 'BSC_DW_DB' ) !== 'bsc_dw_test' ) {
	throw new RuntimeException( 'Solo laboratorio' );
}
$permissions = [];
$options = [];
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload ) { $GLOBALS['options'][ $key ] = $value; return true; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['permissions'], true ); }
function bsc_business_can_manage_finance() { return current_user_can( 'manage_options' ); }
function expect_denial( $op, $flags, $code ) {
	try {
		Command::execute( $op, $flags );
	} catch ( RuntimeException $e ) {
		return $code === $e->getMessage();
	}
	return false;
}
$db = Database::connect( 'WRITER' );
putenv( 'BSC_DW_DB=bsc_dw_restore' );
$restored = Database::connect( 'WRITER' );
putenv( 'BSC_DW_DB=bsc_dw_test' );
$tables = $db->query( "SHOW TABLES LIKE 'dw_%'" )->fetchAll( PDO::FETCH_COLUMN );
foreach ( $tables as $table ) {
	if ( !preg_match( '/^dw_[a-z_]+$/D', $table ) ) {
		throw new RuntimeException( 'Nombre inesperado' );
	}
	$sql = "SELECT COUNT(*) FROM $table";
	if ( $db->query( $sql )->fetchColumn() !== $restored->query( $sql )->fetchColumn() ) {
		throw new RuntimeException( 'Diferencia en ' . $table );
	}
}
$before = Report::month( $db, '2026-01' );
dw_check( count( $tables ) >= 15 && $before && $before === Report::month( $restored, '2026-01' ), 'DW-10 restauración de ' . count( $tables ) . ' tablas con conteos y corte idénticos' );
putenv( 'BSC_DW_ENABLED=1' );
putenv( 'BSC_DW_OPERATOR=1' );
putenv( 'BSC_DW_PRIVACY=0' );
$export = [ 'order' => '88' ];
ob_start();
Report::render();
dw_check( '' === ob_get_clean() && expect_denial( 'export', $export, 'acceso_denegado' ), 'DW-10 rol sin acceso a panel ni CLI' );
$permissions = [ 'manage_options', 'manage_woocommerce' ];
dw_check( expect_denial( 'export', $export, 'privacidad_restringida' ) && expect_denial( 'close', [], 'falta_apply' ), 'DW-10 permiso adicional y escritura explícita' );
dw_check( !Command::execute( 'status', [] )['healthy'], 'DW-09 alerta de corte vencido o fallido' );
putenv( 'BSC_DW_PRIVACY=1' );
$permissions[] = 'edit_others_shop_orders';
Privacy::sync( $db );
putenv( 'BSC_DW_RETENTION_DAYS' );
dw_check( expect_denial( 'retention', [ 'apply' => true ], 'retencion_sin_configurar' ), 'DW-10 retención sin plazo bloqueada' );
putenv( 'BSC_DW_RETENTION_DAYS=1' );
dw_check( 0 === Command::execute( 'retention', [] )['eligible'], 'DW-10 excluir de retención pedidos que cruzan meses abiertos' );
dw_check( count( Command::execute( 'export', $export )['movements'] ) === 3, 'DW-10 exportación acotada al pedido' );
dw_check( 1 === Command::execute( 'forget', $export + [ 'apply' => true ] )['erased']
	&& !Privacy::export( $db, 88 ) && !Privacy::sync( $db, [ 88 ] ), 'DW-10 baja repetible' );
putenv( 'BSC_DW_DB=bsc_dw_restore' );
dw_check( expect_denial( 'export', $export, 'reaplicar_bajas_primero' ), 'DW-10 copia antigua bloqueada' );
dw_check( Command::execute( 'restore-check', [ 'apply' => true ] )['replayed'] === 1, 'DW-10 recuperar bajas' );
foreach ( [ $db, $restored ] as $conn ) {
	$loader = new Loader( $conn, new Costs( $conn, [] ) );
	$result = $loader->load( '2026-01-01 05:00:00', '2026-03-01 05:00:00',
		static fn() => [ [ 'source_id' => 88, 'order_id' => 88, 'stamp' => '2026-01-23 12:00:00' ] ],
		static fn() => throw new RuntimeException( 'Se intentó recuperar una baja' ), true );
	$publisher = new Publisher( $conn );
	$publisher->publish( '2026-02-28' );
	$after = Report::month( $conn, '2026-01' );
	dw_check( $result['skipped'] === 1 && $before['net'] === $after['net'] && $before['margin'] === $after['margin']
		&& $publisher->reconcile( '2026-01', [ 'transferencia' => 21000000 ] )['canClose']
		&& !$conn->query( "SELECT 1 FROM dw_line WHERE event_key LIKE '88:%' UNION SELECT 1 FROM dw_money WHERE order_id=88
		   UNION SELECT 1 FROM dw_bank WHERE order_id=88 UNION SELECT 1 FROM dw_adjustment WHERE event_key LIKE '88:%'" )->fetchColumn(),
		'DW-10 sin detalle ni reingreso, totales conservados en ' . $conn->query( 'SELECT DATABASE()' )->fetchColumn() );
}
putenv( 'BSC_DW_PRIVACY_KEY=' . str_repeat( 'z', 36 ) );
dw_check( expect_denial( 'restore-check', [ 'apply' => true ], 'registro_de_bajas_incompatible' ), 'DW-10 clave incorrecta bloqueada' );
