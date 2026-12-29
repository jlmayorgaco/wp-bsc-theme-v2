<?php
declare(strict_types=1);
namespace BSC\Warehouse;

final class Schema {
	public const VERSION = 1;

	public static function migrate( Database $db, ?callable $after = null ): int {
		return $db->exclusive( static function () use ( $db, $after ) {
			$db->pdo->exec( 'CREATE TABLE IF NOT EXISTS dw_schema (version INT PRIMARY KEY, installed DATETIME NOT NULL) ENGINE=InnoDB' );
			$current = (int) $db->query( 'SELECT MAX(version) FROM dw_schema' )->fetchColumn();
			if ( $current > self::VERSION ) {
				throw new \RuntimeException( 'version_incompatible' );
			}
			// DDL auto-commits. Each step can resume; mark complete only after validating all tables.
			foreach ( self::tables() as $table => $columns ) {
				if ( !$current ) {
					$db->pdo->exec( "CREATE TABLE IF NOT EXISTS $table ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
					if ( $after ) {
						$after( $table );
					}
				}
				preg_match_all( '/(?:^|,)\s*([a-z_0-9]+)\s+(?:BIGINT|SMALLINT|INT|VAR|CHAR|DATETIME|DATE|JSON)/', $columns, $expected );
				$actual = $db->query( "SHOW COLUMNS FROM $table" )->fetchAll( \PDO::FETCH_COLUMN );
				if ( $expected[1] !== $actual ) {
					throw new \RuntimeException( 'esquema_incompatible_' . $table );
				}
			}
			if ( !$current ) {
				$db->query( 'INSERT INTO dw_schema VALUES (?,UTC_TIMESTAMP())', [ self::VERSION ] );
			}
			return self::VERSION;
		} );
	}

	private static function tables(): array {
		$metrics = implode( ' BIGINT NOT NULL, ', array_keys( Contract::METRICS ) ) . ' BIGINT NOT NULL';
		return [
			'dw_runs' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, job VARCHAR(32) NOT NULL,
				started DATETIME NOT NULL, finished DATETIME, state VARCHAR(16) NOT NULL,
				seen BIGINT NOT NULL DEFAULT 0, skipped BIGINT NOT NULL DEFAULT 0, reason VARCHAR(64)',
			'dw_cursor' => 'job VARCHAR(32) PRIMARY KEY, since_utc DATETIME NOT NULL, until_utc DATETIME NOT NULL,
				stamp DATETIME NOT NULL, source_id BIGINT NOT NULL, complete INT NOT NULL, run_id BIGINT NOT NULL',
			'dw_money' => "event_key VARCHAR(96) PRIMARY KEY, order_id BIGINT NOT NULL, business_day DATE NOT NULL,
				occurred_utc DATETIME NOT NULL, kind VARCHAR(16) NOT NULL, origin VARCHAR(24) NOT NULL,
				channel VARCHAR(24) NOT NULL, assisted INT NOT NULL, method VARCHAR(48) NOT NULL, currency CHAR(3) NOT NULL,
				$metrics, run_id BIGINT NOT NULL, KEY by_order(order_id), KEY period(business_day,method)",
			'dw_line' => 'event_key VARCHAR(96) NOT NULL, line_id BIGINT NOT NULL, original_id BIGINT NOT NULL,
				sku VARCHAR(110) NOT NULL, workshop BIGINT NOT NULL, qty BIGINT NOT NULL, net BIGINT NOT NULL,
				discount BIGINT NOT NULL, unit_cost BIGINT, batch VARCHAR(64), expense BIGINT, recovered BIGINT,
				PRIMARY KEY(event_key,line_id), KEY by_sku(sku),
				FOREIGN KEY(event_key) REFERENCES dw_money(event_key) ON DELETE CASCADE',
			'dw_excluded' => 'order_id BIGINT PRIMARY KEY, reason VARCHAR(48) NOT NULL, business_day DATE NOT NULL,
				amount BIGINT NOT NULL, currency CHAR(3) NOT NULL, run_id BIGINT NOT NULL',
			'dw_bank' => 'reference CHAR(64) PRIMARY KEY, order_id BIGINT NOT NULL, part VARCHAR(32) NOT NULL,
				amount BIGINT NOT NULL, paid_utc DATETIME NOT NULL, UNIQUE KEY payment(order_id,part)',
			'dw_cost' => 'sku VARCHAR(110) NOT NULL, valid_from DATE NOT NULL, batch VARCHAR(64) NOT NULL,
				unit_cost BIGINT NOT NULL, PRIMARY KEY(sku,valid_from)',
			'dw_adjustment' => 'event_key VARCHAR(96) PRIMARY KEY, freight BIGINT NOT NULL, packing BIGINT NOT NULL,
				commission BIGINT NOT NULL, service BIGINT NOT NULL, workshop_cost BIGINT NOT NULL, recovered BIGINT NOT NULL',
			'dw_stock' => 'business_day DATE NOT NULL, sku VARCHAR(110) NOT NULL, location VARCHAR(16) NOT NULL,
				available INT, reserved INT, backorders INT, views INT, unavailable_requests INT, batch VARCHAR(64), expiry DATE,
				captured_utc DATETIME NOT NULL, PRIMARY KEY(business_day,sku,location)',
			'dw_daily' => "business_day DATE PRIMARY KEY, $metrics, margin BIGINT, missing BIGINT NOT NULL, run_id BIGINT NOT NULL",
			'dw_publication' => 'id INT PRIMARY KEY, run_id BIGINT NOT NULL, published DATETIME NOT NULL, version INT NOT NULL,
				from_day DATE NOT NULL, through_day DATE NOT NULL, issues BIGINT NOT NULL',
			'dw_closed' => 'month_key CHAR(7) PRIMARY KEY, run_id BIGINT NOT NULL, closed_utc DATETIME NOT NULL',
			'dw_suppressed' => 'token CHAR(64) PRIMARY KEY, erased_utc DATETIME NOT NULL',
			'dw_archive' => "business_day DATE NOT NULL, method VARCHAR(48) NOT NULL, $metrics,
				margin BIGINT, missing BIGINT NOT NULL, PRIMARY KEY(business_day,method)",
		];
	}
}
