<?php
declare(strict_types=1);
use BSC\Warehouse\{Database,Schema};
require __DIR__ . '/contract.php';
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/Database.php';
require_once __DIR__ . '/../../plugins/bsc-business/warehouse/Schema.php';

if ( getenv( 'BSC_DW_HOST' ) !== '127.0.0.1' || getenv( 'BSC_DW_DB' ) !== 'bsc_dw_test' ) {
	throw new RuntimeException( 'Solo laboratorio' );
}
$db = Database::connect( 'MIGRATOR' );
try {
	Schema::migrate( $db, static function ( $t ) {
		if ( $t === 'dw_money' ) {
			throw new RuntimeException( 'corte' );
		}
	} );
} catch ( RuntimeException $e ) {
	dw_check( 'corte' === $e->getMessage(), 'DW-02 fallo parcial' );
}
dw_check( Schema::migrate( $db ) === 1 && Schema::migrate( $db ) === 1 && $db->query( 'SELECT COUNT(*) FROM dw_schema' )->fetchColumn() === 1, 'DW-02 migración reanudable e idempotente' );
