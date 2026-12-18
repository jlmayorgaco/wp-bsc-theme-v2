<?php
/**
 * Exercise schema installation against a disposable MySQL database.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\Schema;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Infrastructure/Db/Schema.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Minimal wpdb surface backed by a real, independent MySQL connection.
 * WordPress is deliberately not bootstrapped against the site's database.
 */
final class DB01Connection {
	public string $charset = 'utf8mb4';
	public string $collate = 'utf8mb4_unicode_ci';
	public string $options;
	public string $last_error = '';
	private bool $suppressed = false;

	public function __construct( private mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}

	public function suppress_errors( bool $value ): bool {
		$previous         = $this->suppressed;
		$this->suppressed = $value;
		return $previous;
	}

	public function prepare( string $sql, string ...$values ): string {
		$quoted = array_map(
			fn( string $value ): string => "'" . $this->connection->real_escape_string( $value ) . "'",
			$values
		);
		return sprintf( $sql, ...$quoted );
	}

	public function query( string $sql ): int|bool {
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		if ( true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ) {
			return $this->connection->affected_rows;
		}
		return $result;
	}

	/** @return array<int,array<string,mixed>> */
	public function get_results( string $sql, string $format ): array {
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( DB01Connection::class, 'wpdb' );

function db01_check( bool $condition, string $message ): void {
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
	fwrite( STDERR, "DB01 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}

mysqli_report( MYSQLI_REPORT_OFF );
$connections = array();
$prefix      = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$tables      = require __DIR__ . '/../../migrations/001_tables.php';
$first       = null;
$exit_code   = 0;
$owned       = false;
try {
	for ( $i = 0; $i < 2; ++$i ) {
		$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
		db01_check( $connection instanceof mysqli, 'No se pudo conectar al MySQL aislado.' );
		$connections[] = $connection;
		db01_check( $connection->query( "SET time_zone = '+00:00'" ) === true, 'No se pudo fijar UTC.' );
	}
	$first  = new DB01Connection( $connections[0], $prefix );
	$second = new DB01Connection( $connections[1], $prefix );
	db01_check( $name === $first->get_var( 'SELECT DATABASE()' ) && $name === $second->get_var( 'SELECT DATABASE()' ), 'Base inesperada.' );
	db01_check( '0' === $first->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	db01_check( true === $first->query( "CREATE TABLE `{$first->options}` (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB" ), 'No se pudo crear options.' );
	$owned  = true;
	$schema = new Schema( $first );
	$other  = new Schema( $second );
	$second->options = $prefix . 'foreign_options';
	db01_check( ! $other->ready(), 'Se aceptó una tabla de opciones de otro sitio.' );
	try {
		$other->migrate();
		throw new LogicException( 'Se aceptó una configuración cruzada.' );
	} catch ( RuntimeException $error ) {
		db01_check( 'Invalid chat options table.' === $error->getMessage(), 'La migración debe validar las opciones antes de la primera consulta.' );
	}
	$second->options = $prefix . 'options';
	db01_check( ! $schema->ready(), 'Una instalación vacía no está lista.' );
	$interrupted = false;
	try {
		$schema->migrate(
			function ( string $table ) use ( $other ): void {
				$blocked = false;
				try {
					$other->migrate();
				} catch ( RuntimeException $error ) {
					$blocked = 'Chat migration lock unavailable.' === $error->getMessage();
				}
				db01_check( $blocked, 'La segunda conexión debe respetar el bloqueo.' );
				throw new RuntimeException( 'Interrupción sintética.' );
			}
		);
	} catch ( RuntimeException $error ) {
		$interrupted = 'Interrupción sintética.' === $error->getMessage();
	}
	db01_check( $interrupted && ! $schema->ready(), 'La interrupción publicó una versión incompleta.' );
	$schema->migrate();
	db01_check( $schema->ready() && $other->ready(), 'La reanudación no quedó lista.' );
	$consents = $prefix . 'bsc_chat_consents';
	$orders   = $prefix . 'bsc_chat_orders';
	$threads  = $prefix . 'bsc_chat_threads';
	$id       = '00000000-0000-0000-0000-000000000001';
	db01_check( 1 === $first->query( "INSERT INTO `{$consents}` (id,identity_id,purpose,version,decision,source,policy_version,created_at) VALUES ('$id','$id','test',1,'yes','test','1',UTC_TIMESTAMP(6))" ), 'No se pudo insertar consentimiento.' );
	db01_check( 1 === $first->query( "INSERT INTO `{$orders}` (id,thread_id,cart_id,cart_version,order_id,updated_at) VALUES ('$id','$id','$id',1,1,UTC_TIMESTAMP(6))" ), 'No se pudo insertar pedido.' );
	db01_check( 1 === $first->query( "INSERT INTO `{$threads}` (id,identity_id,team_id,state,last_activity_at) VALUES ('$id','$id',1,'waiting',UTC_TIMESTAMP(6))" ), 'No se pudo insertar conversación.' );
	$schema->migrate();
	$schema->migrate();
	foreach ( array( $consents, $orders, $threads ) as $table ) {
		db01_check( '1' === $second->get_var( "SELECT COUNT(*) FROM `{$table}`" ), 'La repetición alteró datos.' );
	}
	db01_check( false === $first->query( "INSERT INTO `{$consents}` (id,identity_id,purpose,version,decision,source,policy_version,created_at) VALUES ('00000000-0000-0000-0000-000000000002','$id','test',1,'yes','test','1',UTC_TIMESTAMP(6))" ), 'Falta índice único de consentimiento.' );
	db01_check( true === $first->query( "ALTER TABLE `{$threads}` DROP INDEX one_inbox_thread" ), 'No se pudo alterar el índice de prueba.' );
	db01_check( ! $schema->ready(), 'No se detectó el índice ausente.' );
	$rejected = false;
	try {
		$schema->migrate();
	} catch ( RuntimeException $error ) {
		$rejected = true;
	}
	db01_check( $rejected, 'La estructura divergente debe bloquear la migración.' );
	echo "DB01 OK: bloqueo, interrupción, reanudación, repetición, datos e índices.\n";
} catch ( Throwable $error ) {
	// Do not print database errors or connection credentials.
	fwrite( STDERR, 'DB01 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) ) . "\n" );
	$exit_code = 1;
} finally {
	if ( $owned && $first instanceof wpdb ) {
		foreach ( array_keys( $tables ) as $table ) {
			$first->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$first->query( "DROP TABLE IF EXISTS `{$first->options}`" );
	}
	foreach ( $connections as $connection ) {
		$connection->close();
	}
}
exit( $exit_code );
