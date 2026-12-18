<?php
/**
 * Versioned, resumable chat schema installation.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use RuntimeException;
use wpdb;

/** Installs tables explicitly. Construction and readiness never install anything. */
final class Schema {
	public const VERSION = 2;
	private const OPTION = 'bsc_chat_schema_version';

	/**
	 * Use the current site connection.
	 *
	 * @param wpdb $db Database connection for this site.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/** Check both the recorded version and the actual table definitions. */
	public function ready(): bool {
		$previous = $this->db->suppress_errors( true );
		try {
			$this->settings();
			if ( (string) self::VERSION !== $this->version() ) {
				return false;
			}
			foreach ( $this->definitions() as $name => $ddl ) {
				$this->verify( $name, $ddl );
			}
			return true;
		} catch ( RuntimeException $error ) {
			return false;
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Run explicitly from an authorized installation operation.
	 *
	 * DDL implicitly commits in MySQL. Existing tables are verified on each
	 * attempt and the version is published only after all checks succeed.
	 *
	 * @param callable(string):void|null $after_table Optional progress callback.
	 * @throws RuntimeException When configuration, locking or verification fails.
	 */
	public function migrate( ?callable $after_table = null ): void {
		$previous = $this->db->suppress_errors( true );
		$locked   = false;
		$lock     = '';
		try {
			$this->settings();
			$database = $this->db->get_var( 'SELECT DATABASE()' );
			if ( ! is_string( $database ) || '' === $database ) {
				throw new RuntimeException( 'Chat database unavailable.' );
			}
			// MySQL named locks are connection-scoped and limited to 64 bytes.
			$lock = 'bsc_chat_' . substr( hash( 'sha256', $database . ':' . $this->db->prefix ), 0, 48 );
			if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
				throw new RuntimeException( 'Chat migration lock unavailable.' );
			}
			$locked  = true;
			$version = $this->version();
			if ( null !== $version && ! in_array( $version, array( '1', (string) self::VERSION ), true ) ) {
				throw new RuntimeException( 'Unsupported chat schema version.' );
			}
			foreach ( $this->definitions() as $name => $ddl ) {
				$this->assert_lock( $lock );
				$table = $this->table( $name );
				$sql   = preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $ddl, 1 );
				if ( null === $sql || false === $this->db->query( $sql ) ) {
					throw new RuntimeException( 'Chat table creation failed.' );
				}
				$this->assert_lock( $lock );
				$this->verify( $name, $ddl );
				if ( null !== $after_table ) {
					$after_table( $table );
				}
			}
			$this->assert_lock( $lock );
			$options = $this->options_table();
			$sql     = $this->db->prepare(
				"INSERT INTO `{$options}` (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
				self::OPTION,
				(string) self::VERSION,
				$lock
			);
			if ( false === $this->db->query( $sql ) || (string) self::VERSION !== $this->version() ) {
				throw new RuntimeException( 'Chat schema version could not be saved.' );
			}
			$this->assert_lock( $lock );
		} finally {
			if ( $locked ) {
				$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Validate identifiers before any SQL runs.
	 *
	 * @throws RuntimeException When settings cannot be used safely.
	 */
	private function settings(): void {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->prefix )
			|| strlen( $this->db->prefix . 'bsc_chat_identities' ) > 64
			|| ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->charset )
			|| ( '' !== $this->db->collate && ! preg_match( '/^[A-Za-z0-9_]+$/D', $this->db->collate ) ) ) {
			throw new RuntimeException( 'Invalid chat database settings.' );
		}
		$this->options_table();
	}

	/**
	 * Validate the site options table identifier.
	 *
	 * @throws RuntimeException If the table name is invalid.
	 */
	private function options_table(): string {
		$table = $this->db->options;
		if ( $this->db->prefix . 'options' !== $table || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
			throw new RuntimeException( 'Invalid chat options table.' );
		}
		return $table;
	}

	/**
	 * Read the installed version directly, bypassing option caches.
	 *
	 * @throws RuntimeException When the stored version cannot be read.
	 */
	private function version(): ?string {
		$table = $this->options_table();
		$value = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", self::OPTION ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'Chat schema version unavailable.' );
		}
		return null === $value ? null : (string) $value;
	}

	/**
	 * Detect loss of the named lock after a reconnect.
	 *
	 * @param string $lock Connection-scoped lock name.
	 * @throws RuntimeException When the connection lost the lock.
	 */
	private function assert_lock( string $lock ): void {
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) {
			throw new RuntimeException( 'Chat migration lock lost.' );
		}
	}

	/**
	 * Prepare the complete, trusted versioned catalog.
	 *
	 * @return array<string,string>
	 * @throws RuntimeException When a template or collation is unavailable.
	 */
	private function definitions(): array {
		$charset = $this->db->charset;
		$collate = $this->db->collate;
		if ( '' === $collate ) {
			// Resolve the server default for this WordPress charset.
			$rows    = $this->db->get_results( $this->db->prepare( 'SHOW COLLATION WHERE Charset = %s AND `Default` = %s', $charset, 'Yes' ), ARRAY_A );
			$collate = $rows[0]['Collation'] ?? '';
			if ( ! is_string( $collate ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $collate ) ) {
				throw new RuntimeException( 'Chat database collation unavailable.' );
			}
		}
		$templates  = require dirname( __DIR__, 3 ) . '/migrations/001_tables.php';
		$templates += require dirname( __DIR__, 3 ) . '/migrations/004_preferences.php';
		$templates += require dirname( __DIR__, 3 ) . '/migrations/005_restock.php';
		if ( 15 !== count( $templates ) ) {
			throw new RuntimeException( 'Incomplete chat schema.' );
		}
		foreach ( $templates as &$ddl ) {
			$ddl = strtr(
				$ddl,
				array(
					'{prefix}'  => $this->db->prefix,
					'{charset}' => $charset,
					'{collate}' => $collate,
				)
			);
		}
		unset( $ddl );
		return $templates;
	}

	/**
	 * Build a table identifier from the trusted catalog.
	 *
	 * @param string $name Logical table name.
	 */
	private function table( string $name ): string {
		return $this->db->prefix . 'bsc_chat_' . $name;
	}

	/**
	 * Check storage, collation, columns and ordered indexes.
	 *
	 * @param string $name Logical table name.
	 * @param string $ddl Expected definition.
	 * @throws RuntimeException If the schema has drifted.
	 */
	private function verify( string $name, string $ddl ): void {
		$table  = $this->table( $name );
		$status = $this->db->get_results(
			$this->db->prepare(
				'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			),
			ARRAY_A
		);
		preg_match( '/COLLATE=([A-Za-z0-9_]+)$/', $ddl, $match );
		$table_collation = $match[1] ?? '';
		if ( 1 !== count( $status ) || 'InnoDB' !== $status[0]['ENGINE'] || $table_collation !== $status[0]['TABLE_COLLATION'] ) {
			throw new RuntimeException( 'Chat table properties differ.' );
		}
		$columns          = $this->db->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		$indexes          = $this->db->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		$expected_columns = array();
		$expected_indexes = array();
		foreach ( explode( "\n", $ddl ) as $line ) {
			$line = trim( $line, " \t\r," );
			if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY|KEY)(?: ([a-z_]+))? \(([a-z_,]+)\)$/', $line, $parts ) ) {
				$index_name                      = 'PRIMARY KEY' === $parts[1] ? 'PRIMARY' : $parts[2];
				$expected_indexes[ $index_name ] = array( 'KEY' !== $parts[1], explode( ',', $parts[3] ) );
			} elseif ( preg_match( '/^([a-z_]+) ((?:CHAR|VARCHAR|BINARY|BIGINT|SMALLINT|TINYINT|DATETIME|BLOB|MEDIUMBLOB|MEDIUMTEXT)(?:\([0-9]+\))?(?: UNSIGNED)?)(.*)$/', $line, $parts ) ) {
				$expected_columns[ $parts[1] ] = array(
					strtolower( $parts[2] ),
					! str_contains( $parts[3], 'NOT NULL' ),
					str_contains( $parts[3], 'AUTO_INCREMENT' ),
					preg_match( '/DEFAULT ([0-9]+)/', $parts[3], $default ) ? $default[1] : null,
					str_contains( $parts[3], 'ascii_bin' ) ? 'ascii_bin' : (
						preg_match( '/^(CHAR|VARCHAR|MEDIUMTEXT)/', $parts[2] ) ? $table_collation : null
					),
				);
			}
		}
		$actual_columns = array();
		foreach ( $columns as $column ) {
			$type                               = preg_replace( '/\b(bigint|smallint|tinyint)\([0-9]+\)/', '$1', strtolower( $column['Type'] ) );
			$actual_columns[ $column['Field'] ] = array(
				$type,
				'YES' === $column['Null'],
				str_contains( $column['Extra'], 'auto_increment' ),
				null === $column['Default'] ? null : (string) $column['Default'],
				$column['Collation'],
			);
		}
		$actual_indexes = array();
		foreach ( $indexes as $index ) {
			$key                       = $index['Key_name'];
			$actual_indexes[ $key ][0] = '0' === (string) $index['Non_unique'];
			$actual_indexes[ $key ][1][ (int) $index['Seq_in_index'] - 1 ] = $index['Column_name'];
			if ( null !== $index['Sub_part'] ) {
				throw new RuntimeException( 'Chat index uses a prefix.' );
			}
		}
		ksort( $expected_indexes );
		ksort( $actual_indexes );
		if ( $expected_columns !== $actual_columns || $expected_indexes !== $actual_indexes ) {
			throw new RuntimeException( 'Chat table definition differs.' );
		}
	}
}
