<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use PDO;
use RuntimeException;

/** DW-10. Content fingerprint of the warehouse, to accept or reject a restored copy. Hashes and counts only. */
final class Backup {
	private const FORMAT = 1;

	/** One consistent snapshot of every table: structure, row count and every value in key order. */
	public static function fingerprint( Database $db ): array {
		return $db->exclusive( static function () use ( $db ) {
			$db->pdo->exec( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			return $db->transaction( static function () use ( $db ) {
				$tables = [];
				foreach ( $db->query( 'SHOW TABLES' )->fetchAll( PDO::FETCH_COLUMN ) as $table ) {
					if ( !preg_match( '/^dw_[a-z_]+$/D', $table ) ) {
						throw new RuntimeException( 'tabla_inesperada' );
					}
					$create = $db->query( "SHOW CREATE TABLE $table" )->fetch( PDO::FETCH_NUM )[1];
					$hash = hash_init( 'sha256' );
					hash_update( $hash, preg_replace( '/ AUTO_INCREMENT=\d+/', '', $create ) . "\n" );
					// Every table starts with its key, so ordering by all columns is deterministic.
					$columns = count( $db->query( "SHOW COLUMNS FROM $table" )->fetchAll() );
					$result = $db->query( "SELECT * FROM $table ORDER BY " . implode( ',', range( 1, $columns ) ) );
					for ( $rows = 0; false !== ( $row = $result->fetch( PDO::FETCH_NUM ) ); ++$rows ) {
						hash_update( $hash, json_encode( $row, JSON_THROW_ON_ERROR ) . "\n" );
					}
					$tables[ $table ] = [ 'rows' => $rows, 'sha256' => hash_final( $hash ) ];
				}
				ksort( $tables );
				return [ 'format' => self::FORMAT, 'tables' => $tables ];
			} );
		} );
	}

	/**
	 * Compare a restored copy with the fingerprint taken from its source. Run it before `restore-check`,
	 * which changes content by replaying erasures. A partial copy is reported, never repaired.
	 */
	public static function verify( Database $db, mixed $manifest ): array {
		$expected = is_array( $manifest ) && self::FORMAT === ( $manifest['format'] ?? null ) ? ( $manifest['tables'] ?? null ) : null;
		if ( !is_array( $expected ) || !isset( $expected['dw_schema'], $expected['dw_money'], $expected['dw_suppressed'] ) ) {
			throw new RuntimeException( 'manifiesto_invalido' );
		}
		$actual = self::fingerprint( $db )['tables'];
		$different = [];
		foreach ( array_keys( $expected + $actual ) as $table ) {
			if ( ( $expected[ $table ] ?? null ) !== ( $actual[ $table ] ?? null ) ) {
				$different[ $table ] = [ 'expected_rows' => $expected[ $table ]['rows'] ?? null, 'rows' => $actual[ $table ]['rows'] ?? null ];
			}
		}
		return [ 'ok' => !$different, 'tables' => count( $actual ), 'different' => $different ];
	}
}
