<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use PDO;
use RuntimeException;

/** Suppress by opaque order token. The independent register belongs to the source, outside DW backups. */
final class Privacy {
	public static function token( int $id ): string {
		$key = getenv( 'BSC_DW_PRIVACY_KEY' );
		if ( !$key || strlen( $key ) < 32 || $id < 1 ) {
			throw new RuntimeException( 'clave_privada_requerida' );
		}
		return hash_hmac( 'sha256', 'order:' . $id, $key );
	}

	public static function blocked( Database $db, int $id ): bool {
		return (bool) $db->query( 'SELECT 1 FROM dw_suppressed WHERE token=?', [ self::token( $id ) ] )->fetchColumn();
	}

	public static function export( Database $db, int $id ): array {
		if ( self::blocked( $db, $id ) ) {
			return [];
		}
		return [
			'movements' => $db->query( 'SELECT * FROM dw_money WHERE order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC ),
			'lines' => $db->query( 'SELECT l.* FROM dw_line l JOIN dw_money m ON m.event_key=l.event_key WHERE m.order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC ),
			'exclusions' => $db->query( 'SELECT * FROM dw_excluded WHERE order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC ),
			'credits' => $db->query( 'SELECT part,amount,paid_utc FROM dw_bank WHERE order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC ),
			'adjustments' => $db->query( 'SELECT * FROM dw_adjustment WHERE event_key LIKE ?', [ $id . ':%' ] )->fetchAll( PDO::FETCH_ASSOC ),
		];
	}

	/** No names or order IDs in the WordPress replay register. Never reset it on DW restore. */
	public static function sync( Database $db, array $ids = [] ): int {
		return $db->exclusive( static function () use ( $db, $ids ) {
			$register = get_option( 'bsc_dw_erasure_v1', [] );
			$check = self::token( 1 );
			if ( !is_array( $register ) || ( isset( $register['check'] ) && $register['check'] !== $check ) ) {
				throw new RuntimeException( 'registro_de_bajas_incompatible' );
			}
			$tokens = $register['tokens'] ?? [];
			foreach ( $ids as $id ) {
				$tokens[ self::token( $id ) ] = true;
			}
			$saved = [ 'check' => $check, 'tokens' => $tokens ];
			if ( $register !== $saved && !update_option( 'bsc_dw_erasure_v1', $saved, false ) && get_option( 'bsc_dw_erasure_v1' ) !== $saved ) {
				throw new RuntimeException( 'fallo_registro_privado' );
			}
			$done = $db->query( 'SELECT token FROM dw_suppressed' )->fetchAll( PDO::FETCH_COLUMN );
			if ( array_diff( $done, array_keys( $tokens ) ) ) {
				throw new RuntimeException( 'restaurar_registro_de_bajas' );
			}
			$pending = array_diff_key( $tokens, array_flip( $done ) );
			if ( !$pending ) {
				return 0;
			}
			return $db->transaction( static function () use ( $db, $pending ) {
				$rows = $db->query( "SELECT order_id FROM dw_money UNION SELECT order_id FROM dw_bank
					UNION SELECT order_id FROM dw_excluded UNION SELECT SUBSTRING_INDEX(event_key,':',1) FROM dw_adjustment" );
				foreach ( $rows->fetchAll( PDO::FETCH_COLUMN ) as $id ) {
					if ( isset( $pending[ self::token( (int) $id ) ] ) ) {
						self::erase( $db, (int) $id );
					}
				}
				foreach ( $pending as $token => $unused ) {
					$db->query( 'INSERT INTO dw_suppressed VALUES(?,UTC_TIMESTAMP())', [ $token ] );
				}
				return count( $pending );
			} );
		} );
	}

	private static function erase( Database $db, int $id ): void {
		$metrics = array_keys( Contract::METRICS );
		$totals = array_merge( $metrics, [ 'margin', 'missing' ] );
		$add = implode( ',', array_map( static fn( $k ) => "$k=$k+VALUES($k)", $totals ) );
		$rows = $db->query( Publisher::facts() . ' WHERE m.order_id=?', [ $id ] )->fetchAll( PDO::FETCH_ASSOC );
		foreach ( $rows as $row ) {
			$marks = implode( ',', array_fill( 0, count( $row ), '?' ) );
			$db->query( "INSERT INTO dw_archive VALUES($marks) ON DUPLICATE KEY UPDATE $add", array_values( $row ) );
		}
		foreach ( [ 'dw_money', 'dw_excluded', 'dw_bank' ] as $table ) {
			$db->query( "DELETE FROM $table WHERE order_id=?", [ $id ] );
		}
		$db->query( 'DELETE FROM dw_adjustment WHERE event_key LIKE ?', [ $id . ':%' ] );
	}
}
