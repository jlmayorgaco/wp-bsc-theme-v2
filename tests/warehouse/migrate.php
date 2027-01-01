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
$cut = static function ( string $table, string $reason ) use ( $db ): string {
	try {
		Schema::migrate( $db, static function ( $t ) use ( $table, $reason ) {
			if ( $t === $table ) {
				throw new RuntimeException( $reason );
			}
		} );
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
dw_check( 'corte' === $cut( 'dw_money', 'corte' ), 'DW-02 fallo parcial' );
// Cut after the last table: the version is recorded only once every table was validated.
dw_check( 'corte_final' === $cut( 'dw_archive', 'corte_final' ) && !$db->query( 'SELECT 1 FROM dw_schema' )->fetchColumn(),
	'DW-02 sin versión registrada antes de completar' );
dw_check( Schema::migrate( $db ) === 1 && Schema::migrate( $db ) === 1 && $db->query( 'SELECT COUNT(*) FROM dw_schema' )->fetchColumn() === 1, 'DW-02 migración reanudable e idempotente' );
