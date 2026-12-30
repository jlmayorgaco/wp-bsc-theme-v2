<?php
/** Append-only, dated commercial inputs and one daily observation per site. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Ledger {
	private const VERSION = '1';

	public static function install(): void {
		global $wpdb;
		if ( self::VERSION === get_option( 'bsc_bi_schema' ) ) {
			return;
		}
		$charset = $wpdb->get_charset_collate();
		$queries = array(
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bsc_bi_inputs (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(16) NOT NULL,
				ref varchar(100) NOT NULL,
				valid_from date NOT NULL,
				payload longtext NOT NULL,
				actor bigint unsigned NOT NULL,
				created_utc datetime NOT NULL,
				PRIMARY KEY (id), KEY lookup_date (kind,ref,valid_from)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bsc_bi_stock (
				observed date NOT NULL,
				recorded_utc datetime NOT NULL,
				payload longtext NOT NULL,
				PRIMARY KEY (observed)
			) ENGINE=InnoDB $charset",
		);
		foreach ( $queries as $sql ) {
			if ( false === $wpdb->query( $sql ) ) {
				throw new RuntimeException( 'bi_schema' );
			}
		}
		update_option( 'bsc_bi_schema', self::VERSION, false );
	}

	public static function revision(): int {
		global $wpdb;
		$id = $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$wpdb->prefix}bsc_bi_inputs" );
		if ( null === $id ) {
			throw new RuntimeException( 'bi_revision' );
		}
		return (int) $id;
	}

	public static function load( string $from ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'bsc_bi_inputs';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT kind,ref,valid_from,payload FROM $table WHERE id IN
			 (SELECT MAX(id) FROM $table WHERE kind <> 'order' OR valid_from >= %s GROUP BY kind,ref,valid_from)
			 ORDER BY valid_from DESC", $from
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'bi_ledger_read' );
		}
		$book = array();
		foreach ( $rows as $r ) {
			$book[ $r['kind'] ][ $r['ref'] ][ $r['valid_from'] ] = json_decode( $r['payload'], true, 32, JSON_THROW_ON_ERROR );
		}
		return $book;
	}

	public static function at( array $history, string $day ): array {
		foreach ( $history as $date => $record ) {
			if ( $date <= $day ) {
				return array( 'date' => $date ) + $record;
			}
		}
		return array();
	}

	/** Called inside the same application lock used by the snapshot. Retry-safe and atomic. */
	public static function commit( array $changes, int $revision, int $actor ): int {
		global $wpdb;
		if ( self::revision() !== $revision ) {
			throw new InvalidArgumentException( 'Los costos cambiaron. Vuelve a revisar los datos.' );
		}
		$result = BSC_DB_Lock::transaction( static function () use ( $changes, $actor, $wpdb ) {
			foreach ( $changes as $change ) {
				$ok = $wpdb->insert( $wpdb->prefix . 'bsc_bi_inputs', array(
					'kind' => $change['kind'], 'ref' => $change['ref'], 'valid_from' => $change['date'],
					'payload' => wp_json_encode( $change['data'], JSON_THROW_ON_ERROR ),
					'actor' => $actor, 'created_utc' => gmdate( 'Y-m-d H:i:s' ),
				) );
				if ( false === $ok ) {
					throw new RuntimeException( 'bi_ledger_write' );
				}
			}
			return count( $changes );
		} );
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( 'bi_commit' );
		}
		return $result;
	}

	public static function observe( string $date, array $inventory ): void {
		global $wpdb;
		$data = array();
		foreach ( $inventory as $ref => $row ) {
			if ( $row['active'] && null !== $row['stock'] ) {
				$data[ $ref ] = array( $row['stock'], $row['warehouse'], $row['store'] );
			}
		}
		if ( ! $data ) {
			return;
		}
		// Preserve the first capture of the day even when a user recalculates later.
		$sql = "INSERT INTO {$wpdb->prefix}bsc_bi_stock (observed,recorded_utc,payload) VALUES (%s,%s,%s)
			ON DUPLICATE KEY UPDATE observed=observed";
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $date, gmdate( 'Y-m-d H:i:s' ), wp_json_encode( $data, JSON_THROW_ON_ERROR ) ) ) ) {
			throw new RuntimeException( 'bi_stock_write' );
		}
	}

	public static function history( string $from, string $today ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT observed,payload FROM {$wpdb->prefix}bsc_bi_stock WHERE observed >= %s AND observed < %s", $from, $today
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'bi_stock_read' );
		}
		$data = array();
		foreach ( $rows as $row ) {
			foreach ( json_decode( $row['payload'], true, 8, JSON_THROW_ON_ERROR ) as $ref => $record ) {
				$data[ $ref ][ $row['observed'] ] = $record[0];
			}
		}
		return $data;
	}
}
