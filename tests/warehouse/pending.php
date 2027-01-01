<?php
/** DW-05 discrepancy list on the disposable MySQL lab. load.php includes it before its first load. */
declare(strict_types=1);
use BSC\Warehouse\{Command, Database, Inputs, Publisher};

if ( 'cli' !== PHP_SAPI || 'bsc_dw_test' !== getenv( 'BSC_DW_DB' ) || '127.0.0.1' !== getenv( 'BSC_DW_HOST' ) ) {
	exit( 1 );
}
require_once __DIR__ . '/orders.php';

// No WordPress in this process. privacy.php declares its own stubs in a separate one.
$GLOBALS['dw_caps'] = [];
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['dw_caps'], true ); }

/** `wp bsc-dw pending` through the real handler, with permissions and switches only for this call. */
function dw_pending( array $flags = [], array $caps = [ 'manage_options', 'manage_woocommerce' ], string $operator = '1' ): array {
	$previous = [ 'BSC_DW_ENABLED' => getenv( 'BSC_DW_ENABLED' ), 'BSC_DW_OPERATOR' => getenv( 'BSC_DW_OPERATOR' ) ];
	$GLOBALS['dw_caps'] = $caps;
	putenv( 'BSC_DW_ENABLED=1' );
	putenv( "BSC_DW_OPERATOR=$operator" );
	try {
		return Command::execute( 'pending', $flags );
	} finally {
		$GLOBALS['dw_caps'] = [];
		foreach ( $previous as $name => $value ) {
			putenv( false === $value ? $name : "$name=$value" );
		}
	}
}

function dw_pending_error( mixed ...$args ): string {
	try {
		dw_pending( ...$args );
	} catch ( Exception $e ) {
		return $e->getMessage();
	}
	return '';
}

/** Every table the list could touch, to prove it only reads. */
function dw_snapshot( Database $db ): array {
	$out = [];
	foreach ( [ 'dw_runs', 'dw_cursor', 'dw_money', 'dw_excluded', 'dw_bank', 'dw_daily', 'dw_publication', 'dw_closed', 'dw_suppressed' ] as $table ) {
		$out[ $table ] = $db->query( "SELECT * FROM $table" )->fetchAll( PDO::FETCH_ASSOC );
	}
	return $out;
}

$db = Database::connect( 'WRITER' );
// An import after a load would queue a reload and disturb the rest of the lab.
if ( $db->query( "SELECT 1 FROM dw_cursor WHERE job='coverage'" )->fetchColumn() ) {
	throw new RuntimeException( 'ejecutar antes de load' );
}
$bank = static function ( string $rows ) use ( $db ): void {
	$fp = fopen( 'php://memory', 'r+' );
	fwrite( $fp, Inputs::HEADERS['bank'] . "\n" . $rows . "\n" );
	rewind( $fp );
	try {
		Inputs::import( $db, 'bank', $fp, true );
	} finally {
		fclose( $fp );
	}
};
$clean = static function () use ( $db ): void {
	foreach ( [ 'dw_bank', 'dw_excluded' ] as $table ) {
		$db->query( "DELETE FROM $table WHERE order_id BETWEEN 9101 AND 9105" );
	}
};
$clean();
try {
	foreach ( [ 9101 => 'unverified', 9102 => 'pending_balance', 9103 => 'bank_conflict' ] as $id => $reason ) {
		$db->insert( 'dw_excluded', [ 'order_id' => $id, 'run_id' => 0, 'reason' => $reason, 'business_day' => '2025-06-10', 'amount' => 5000000, 'currency' => 'COP' ] );
	}
	$orphan = 'PEND-9104,9104,sale,30000,2025-06-11 12:00:00';
	$bank( "PEND-9101,9101,sale,40000,2025-06-10 12:00:00\n" . $orphan );
	$bank( $orphan );

	$reason = '';
	try {
		$bank( 'PEND-9104,9105,sale,30000,2025-06-11 12:00:00' );
	} catch ( PDOException $e ) {
		$reason = Command::reason( 'import', $e );
	}
	dw_check( 'referencia_o_pago_duplicado' === $reason && 1 === (int) $db->query( 'SELECT COUNT(*) FROM dw_bank WHERE order_id IN (9104,9105)' )->fetchColumn(),
		'DW-05 referencia duplicada deja un registro' );

	$list = ( new Publisher( $db ) )->discrepancies( '2025-06-01', '2025-06-30' );
	dw_check( [ 9101, 9103 ] === array_map( 'intval', array_column( $list['orders'], 'order_id' ) ), 'DW-05 lista pedidos sin pago conciliado y no saldos pendientes' );
	dw_check( [ 9104 ] === array_map( 'intval', array_column( $list['credits'], 'order_id' ) ), 'DW-05 lista abonos sin pedido sin repetir los ya listados' );
	dw_check( !isset( $list['credits'][0]['reference'] ), 'DW-05 la lista no devuelve referencias' );
	$other = ( new Publisher( $db ) )->discrepancies( '2025-07-01', '2025-07-31' );
	dw_check( !$other['orders'] && !$other['credits'], 'DW-05 filtra por periodo' );

	$june = [ 'month' => '2025-06' ];
	dw_check( 'acceso_denegado' === dw_pending_error( $june, [] )
		&& 'acceso_denegado' === dw_pending_error( $june, [ 'manage_woocommerce' ] )
		&& 'acceso_denegado' === dw_pending_error( $june, [ 'manage_options', 'manage_woocommerce' ], '0' ),
		'DW-05 pending exige permisos y operador' );
	dw_check( 'fecha_invalida' === dw_pending_error( [ 'month' => '2025-13' ] ), 'DW-05 pending rechaza un mes inválido' );
	$before = dw_snapshot( $db );
	$cold = dw_pending( $june + [ 'apply' => true ] );
	dw_check( false === $cold['covered'] && 'carga_incompleta' === $cold['reason'] && null === $cold['coverage']
		&& [ 9101, 9103 ] === array_map( 'intval', array_column( $cold['orders'], 'order_id' ) ),
		'DW-05 pending sin carga inicial avisa falta de cobertura' );
	dw_check( dw_snapshot( $db ) === $before, 'DW-05 pending no escribe ni con --apply' );
} finally {
	$clean();
}
