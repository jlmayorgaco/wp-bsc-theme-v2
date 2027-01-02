<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use PDO;
use RuntimeException;

final class Database {
	public function __construct( public readonly PDO $pdo ) {}

	/** Credentials for each process are independent of wp-config's DB_USER. */
	public static function connect( string $role ): self {
		if ( ! in_array( $role, [ 'READER', 'WRITER', 'MIGRATOR' ], true ) ) {
			throw new RuntimeException( 'rol_invalido' );
		}
		$db = (string) getenv( 'BSC_DW_DB' );
		$host = (string) getenv( 'BSC_DW_HOST' );
		$port = (int) ( getenv( 'BSC_DW_PORT' ) ?: 3306 );
		$user = getenv( "BSC_DW_{$role}_USER" );
		$pass = getenv( "BSC_DW_{$role}_PASS" );
		if ( ! preg_match( '/^bsc_dw[a-z0-9_]{0,55}$/D', $db ) || ! preg_match( '/^[a-zA-Z0-9._-]+$/D', $host )
			|| ( defined( 'DB_NAME' ) && strtolower( DB_NAME ) === $db ) || !$user || !$pass || 'root' === strtolower( $user )
			|| ( defined( 'DB_USER' ) && DB_USER === $user ) || $port < 1 || $port > 65535 ) {
			throw new RuntimeException( 'configuracion_aislada_requerida' );
		}
		$options = [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_TIMEOUT => 3,
			PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
		];
		if ( ! in_array( $host, [ '127.0.0.1', 'localhost' ], true ) ) {
			$ca = getenv( 'BSC_DW_CA' );
			if ( !$ca || !is_readable( $ca ) ) {
				throw new RuntimeException( 'ca_requerida' );
			}
			$options[ PDO::MYSQL_ATTR_SSL_CA ] = $ca;
			$options[ PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT ] = true;
		}
		$pdo = new PDO( "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, $options );
		$pdo->exec( "SET time_zone='+00:00', SESSION innodb_lock_wait_timeout=5" );
		return new self( $pdo );
	}

	public function query( string $sql, array $args = [] ): \PDOStatement {
		$stmt = $this->pdo->prepare( $sql );
		$stmt->execute( $args );
		return $stmt;
	}

	public function transaction( callable $work ) {
		$this->pdo->beginTransaction();
		try {
			$result = $work();
			$this->pdo->commit();
			return $result;
		} catch ( \Throwable $e ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			throw $e;
		}
	}

	private function lockName(): string {
		return 'bsc-dw:' . substr( (string) $this->pdo->query( 'SELECT DATABASE()' )->fetchColumn(), 0, 54 );
	}

	/** Whether any session holds the batch lock. Read-only; it does not try to take it. */
	public function busy(): bool {
		return null !== $this->query( 'SELECT IS_USED_LOCK(?)', [ $this->lockName() ] )->fetchColumn();
	}

	public function exclusive( callable $work ) {
		$name = $this->lockName();
		if ( 1 !== (int) $this->query( 'SELECT GET_LOCK(?,0)', [ $name ] )->fetchColumn() ) {
			throw new RuntimeException( 'lote_en_curso' );
		}
		try {
			return $work();
		} finally {
			$this->query( 'SELECT RELEASE_LOCK(?)', [ $name ] );
		}
	}

	/** Column names come exclusively from internal contracts. */
	public function insert( string $table, array $row ): void {
		$columns = implode( ',', array_keys( $row ) );
		$values = implode( ',', array_fill( 0, count( $row ), '?' ) );
		$this->query( "INSERT INTO $table ($columns) VALUES ($values)", array_values( $row ) );
	}
}
