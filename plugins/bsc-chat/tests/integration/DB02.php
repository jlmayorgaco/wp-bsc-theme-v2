<?php
/**
 * Prueba transacciones de entrada sobre MySQL desechable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Ports/UnitOfWork.php';
require_once __DIR__ . '/../../src/Ports/EventStore.php';
require_once __DIR__ . '/../../src/Infrastructure/Security/Encryption.php';
require_once __DIR__ . '/../../src/Infrastructure/Db/UnitOfWork.php';
require_once __DIR__ . '/../../src/Infrastructure/Db/EventStore.php';

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb respaldada por una conexión MySQL real. */
final class DB02Connection {
	public ?Closure $before_query = null;
	public ?Closure $after_query = null;
	public ?Closure $rewrite_query = null;

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/**
	 * Prepara valores de texto para las consultas de esta suite.
	 *
	 * @param string ...$values Valores a escapar.
	 */
	public function prepare( string $sql, string ...$values ): string {
		$quoted = array_map( fn( string $value ): string => "'" . $this->connection->real_escape_string( $value ) . "'", $values );
		return sprintf( $sql, ...$quoted );
	}

	/**
	 * Ejecuta una escritura y permite inyectar fallos controlados.
	 *
	 * @param string $sql Consulta preparada.
	 */
	public function query( string $sql ): int|bool {
		if ( null !== $this->before_query && false === ( $this->before_query )( $sql ) ) {
			return false;
		}
		$result = $this->connection->query( null !== $this->rewrite_query ? ( $this->rewrite_query )( $sql ) : $sql );
		if ( null !== $this->after_query ) {
			( $this->after_query )( $sql );
		}
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ? $this->connection->affected_rows : $result;
	}

	/**
	 * Lee filas asociativas.
	 *
	 * @param string $sql Consulta preparada.
	 * @param string $format Formato solicitado.
	 * @return array<int, array<string, mixed>> Filas.
	 */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$result = $this->connection->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	/**
	 * Lee un valor escalar.
	 *
	 * @param string $sql Consulta.
	 */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}

// Alias limitado a este proceso CLI para no declarar otra clase global de WordPress.
class_alias( DB02Connection::class, 'wpdb' );

/**
 * Verifica una condición sin revelar datos de conexión.
 *
 * @param bool   $condition Condición esperada.
 * @param string $message Diagnóstico sin secretos.
 * @throws RuntimeException Si falla la condición.
 */
function db02_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "DB02 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "DB02 no pudo conectar.\n" );
	exit( 1 );
}
$child  = isset( $argv[1] ) && '--child' === $argv[1];
$prefix = $child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new DB02Connection( $connection, $prefix );
$owned  = false;
$exit   = 0;
$process = null;
$pipes   = array();
try {
	db02_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	db02_check( $name === $db->get_var( 'SELECT DATABASE()' ), 'Base inesperada.' );
	db02_check( true === $db->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$store  = new EventStore( $db, new UnitOfWork( $db ), $crypto );
	if ( $child ) {
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		$id = $store->record( 'wa', 'account', 'message-1', 'message', 'synthetic body', 'process' );
		fwrite( STDOUT, $id . "\n" );
	} else {
		db02_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
		$tables = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( array( 'events', 'jobs' ) as $table ) {
			$sql = strtr( $tables[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
			db02_check( true === $db->query( $sql ), 'No se pudo crear tabla.' );
			$owned = true;
		}
		$events = $prefix . 'bsc_chat_events';
		$jobs   = $prefix . 'bsc_chat_jobs';
		$db->after_query = function ( string $sql ) use ( &$process, &$pipes, $prefix ): void {
			if ( ! str_starts_with( $sql, 'INSERT INTO' ) || ! str_contains( $sql, 'bsc_chat_events' ) || null !== $process ) {
				return;
			}
			$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			db02_check( is_resource( $process ), 'No se pudo iniciar segunda conexión.' );
			db02_check( "READY\n" === fgets( $pipes[1] ), 'Segunda conexión no preparada.' );
			usleep( 150000 );
		};
		$id = $store->record( 'wa', 'account', 'message-1', 'message', 'synthetic body', 'process' );
		$db->after_query = null;
		db02_check( is_resource( $process ), 'No se inició la carrera.' );
		$other_id = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		$status  = proc_close( $process );
		$process = null;
		db02_check( 0 === $status && $id === $other_id, 'La carrera produjo resultados distintos.' );
		db02_check( '1' === $db->get_var( "SELECT COUNT(*) FROM `$events`" ) && '1' === $db->get_var( "SELECT COUNT(*) FROM `$jobs`" ), 'Se duplicó evento o trabajo.' );
		try {
			$store->record( 'wa', 'account', 'message-1', 'message', 'different body', 'process' );
			throw new LogicException( 'No se detectó conflicto.' );
		} catch ( RuntimeException $error ) {
			db02_check( 'event_content_conflict' === $error->getMessage(), 'Conflicto inesperado.' );
		}
		$store->record( 'wa', 'account', 'message-1', 'status.delivered', 'delivered', 'process' );
		$store->record( 'wa', 'account', 'message-1', 'status.read', 'read', 'process' );
		// Force a real MySQL error on the job insert without modifying other tables.
		$db->rewrite_query = static fn( string $sql ): string => str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'bsc_chat_jobs' ) ? 'INSERT INTO' : $sql;
		try {
			$store->record( 'wa', 'account', 'message-2', 'message', 'retry body', 'process' );
			throw new LogicException( 'No se inyectó fallo.' );
		} catch ( RuntimeException $error ) {
			db02_check( 'job_insert_failed' === $error->getMessage(), 'Fallo inesperado.' );
		}
		$db->rewrite_query = null;
		db02_check( '3' === $db->get_var( "SELECT COUNT(*) FROM `$events`" ), 'El evento fallido no se revirtió.' );
		$retry = $store->record( 'wa', 'account', 'message-2', 'message', 'retry body', 'process' );
		db02_check( $retry === $store->record( 'wa', 'account', 'message-2', 'message', 'retry body', 'process' ), 'Reintento no idempotente.' );
		$row = $db->get_results( "SELECT HEX(payload_cipher) AS cipher,HEX(dedupe_key) AS dedupe FROM `$events` WHERE id='$id'" );
		$raw = hex2bin( $row[0]['cipher'] );
		db02_check( 'synthetic body' === $crypto->decrypt( $raw, 'event:' . strtolower( $row[0]['dedupe'] ) ), 'Cifrado inválido.' );
		db02_check( '4' === $db->get_var( "SELECT COUNT(*) FROM `$jobs`" ), 'Cantidad de trabajos inesperada.' );
		$db->before_query = function ( string $sql ) use ( $db, $host, $user, $pass, $name, $endpoint ): bool {
			if ( str_starts_with( $sql, 'INSERT INTO' ) && str_contains( $sql, 'bsc_chat_events' ) ) {
				$replacement = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
				db02_check( $replacement instanceof mysqli, 'No se pudo reconectar.' );
				$db->connection->close();
				$db->connection = $replacement;
				$db->before_query = null;
			}
			return true;
		};
		try {
			$store->record( 'wa', 'account', 'reconnect', 'message', 'body', 'process' );
			throw new LogicException( 'Se aceptó una reconexión.' );
		} catch ( RuntimeException $error ) {
			db02_check( 'event_lookup_failed' === $error->getMessage() || 'transaction_connection_lost' === $error->getMessage(), 'Reconexión inesperada.' );
		}
		db02_check( '4' === $db->get_var( "SELECT COUNT(*) FROM `$events`" ) && '4' === $db->get_var( "SELECT COUNT(*) FROM `$jobs`" ), 'La reconexión dejó escrituras.' );
		echo "DB02 OK: carrera MySQL, conflicto, estados, rollback, reintento y cifrado autenticado.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'DB02 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) ) . "\n" );
	$exit = 1;
} finally {
	if ( ! $child && $owned ) {
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_jobs`" );
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_events`" );
	}
	$db->connection->close();
}
exit( $exit );
