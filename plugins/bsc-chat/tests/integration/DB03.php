<?php
/**
 * Prueba reservas y recuperación sobre MySQL desechable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Queue\ActionScheduler;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Ports/Clock.php';
require_once __DIR__ . '/../../src/Ports/JobQueue.php';
require_once __DIR__ . '/../../src/Infrastructure/Db/Outbox.php';
require_once __DIR__ . '/../../src/Infrastructure/Queue/ActionScheduler.php';
require_once __DIR__ . '/../../src/Infrastructure/Queue/Worker.php';
require_once __DIR__ . '/../Fakes/FixedClock.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie wpdb mínima para esta suite CLI. */
final class DB03Connection {
	public string $last_error = '';

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo de esta ejecución.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/**
	 * @param string $sql Consulta con marcadores de texto.
	 * @param string ...$values Valores escapados.
	 */
	public function prepare( string $sql, string ...$values ): string {
		$quoted = array_map( fn( string $value ): string => "'" . $this->connection->real_escape_string( $value ) . "'", $values );
		return sprintf( $sql, ...$quoted );
	}

	/**
	 * @param string $sql Consulta.
	 */
	public function query( string $sql ): int|bool {
		$result = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ? $this->connection->affected_rows : $result;
	}

	/**
	 * @param string $sql Consulta.
	 * @param string $format Formato de filas.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$result = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	/**
	 * @param string $sql Consulta escalar.
	 */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}

class_alias( DB03Connection::class, 'wpdb' );

/** @param string $hook Acción. @param array<int,string> $args Referencias. @param string $group Grupo. */
function as_enqueue_async_action( string $hook, array $args, string $group ): int {
	$GLOBALS['db03_scheduled'][] = array( $hook, $args, $group );
	return count( $GLOBALS['db03_scheduled'] );
}

/**
 * @param bool $condition Condición esperada.
 * @param string $message Diagnóstico sin secretos.
 * @throws RuntimeException Si falla la condición.
 */
function db03_check( bool $condition, string $message ): void {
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
	fwrite( STDERR, "DB03 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "DB03 no pudo conectar.\n" );
	exit( 1 );
}
$child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix = $child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db = new DB03Connection( $connection, $prefix );
$owned = false;
$process = null;
$pipes = array();
$exit = 0;
try {
	db03_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	db03_check( $name === $db->get_var( 'SELECT DATABASE()' ), 'Base inesperada.' );
	$clock = new FixedClock( new DateTimeImmutable( '2026-01-01T00:00:00Z' ) );
	$outbox = new Outbox( $db, $clock );
	$id = '00000000-0000-4000-8000-000000000001';
	if ( $child ) {
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		db03_check( "GO\n" === fgets( STDIN ), 'Sin señal.' );
		fwrite( STDOUT, ( $outbox->claim( $id ) ?? 'lost' ) . "\n" );
	} else {
		db03_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
		$tables = require __DIR__ . '/../../migrations/001_tables.php';
		$sql = strtr( $tables['jobs'], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		db03_check( true === $db->query( $sql ), 'No se pudo crear tabla.' );
		$owned = true;
		$table = $prefix . 'bsc_chat_jobs';
		$insert = static function ( string $job ) use ( $db, $table ): void {
			db03_check( 1 === $db->query( $db->prepare(
				"INSERT INTO `{$table}` (id,dedupe_key,kind,ref_id,state,due_at,created_at) VALUES (%s,UNHEX(%s),'process',%s,'pending','2026-01-01 00:00:00','2026-01-01 00:00:00')",
				$job, hash( 'sha256', $job ), $job
			) ), 'Inserción fallida.' );
		};
		$insert( $id );
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		db03_check( is_resource( $process ) && "READY\n" === fgets( $pipes[1] ), 'Segundo trabajador no preparado.' );
		fwrite( $pipes[0], "GO\n" );
		fflush( $pipes[0] );
		$token = $outbox->claim( $id );
		$other = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		$pipes = array();
		$status = proc_close( $process );
		$process = null;
		db03_check( 0 === $status && ( ( null === $token && 'lost' !== $other ) || ( null !== $token && 'lost' === $other ) ), 'La carrera duplicó la reserva.' );
		$old = $token ?? $other;
		$clock->set( new DateTimeImmutable( '2026-01-01T00:01:01Z' ) );
		db03_check( 1 === $outbox->recover(), 'No recuperó reserva previa al transporte.' );
		$new = $outbox->claim( $id );
		db03_check( null !== $new && ! $outbox->finish( $id, $old, 'done' ) && ! $outbox->begin_transport( $id, $old ), 'Token vencido aceptado.' );
		db03_check( $outbox->finish( $id, $new, 'done' ) && null === $outbox->claim( $id ), 'Éxito repetido.' );
		$id2 = '00000000-0000-4000-8000-000000000002';
		$insert( $id2 );
		$token2 = $outbox->claim( $id2 );
		db03_check( null !== $token2 && $outbox->begin_transport( $id2, $token2 ), 'No inició transporte.' );
		$clock->set( new DateTimeImmutable( '2026-01-01T00:02:02Z' ) );
		db03_check( 1 === $outbox->recover() && null === $outbox->claim( $id2 ), 'Transporte ambiguo reenviado.' );
		db03_check( 'uncertain' === $db->get_var( "SELECT state FROM `{$table}` WHERE id='$id2'" ), 'Falta conciliación.' );
		$id3 = '00000000-0000-4000-8000-000000000003';
		$insert( $id3 );
		$worker = new Worker( $outbox );
		$worker->run( $id3, static function (): string { throw new RuntimeException( 'before' ); } );
		db03_check( null === $outbox->claim( $id3 ), 'Reintento sin espera.' );
		$clock->set( new DateTimeImmutable( '2026-01-01T00:02:32Z' ) );
		$worker->run( $id3, static function ( string $job, callable $begin ): string {
			$begin();
			throw new RuntimeException( 'after' );
		} );
		db03_check( 'uncertain' === $db->get_var( "SELECT state FROM `{$table}` WHERE id='$id3'" ), 'Fallo ambiguo reenviado.' );
		$id4 = '00000000-0000-4000-8000-000000000004';
		$insert( $id4 );
		( new ActionScheduler() )->sweep( $outbox );
		db03_check( array( array( 'bsc_chat_job', array( $id4 ), 'bsc-chat' ) ) === $GLOBALS['db03_scheduled'], 'Agenda incorrecta.' );
		$worker->run( $id4, static fn(): string => 'done' );
		$worker->run( $id4, static function (): string { throw new LogicException( 'duplicate' ); } );
		$id5 = '00000000-0000-4000-8000-000000000005';
		$insert( $id5 );
		foreach ( array( 30, 120, 600, 0 ) as $delay ) {
			$lease = $outbox->claim( $id5 );
			db03_check( null !== $lease && $outbox->begin_transport( $id5, $lease ), 'No reservó reintento.' );
			db03_check( $outbox->finish( $id5, $lease, 'retry' ), 'No guardó rechazo recuperable.' );
			if ( 0 !== $delay ) {
				db03_check( null === $outbox->claim( $id5 ), 'Espera omitida.' );
				$clock->set( $clock->now()->modify( '+' . $delay . ' seconds' ) );
			}
		}
		db03_check( 'failed' === $db->get_var( "SELECT state FROM `{$table}` WHERE id='$id5'" ) && null === $outbox->claim( $id5 ), 'Tope de reintentos omitido.' );
		echo "DB03 OK: carrera MySQL, tokens, recuperación, transporte, reintentos y agenda.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'DB03 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) ) . "\n" );
	$exit = 1;
} finally {
	foreach ( $pipes as $pipe ) {
		if ( is_resource( $pipe ) ) {
			fclose( $pipe );
		}
	}
	if ( is_resource( $process ) ) {
		proc_terminate( $process );
		proc_close( $process );
	}
	if ( ! $child && $owned ) {
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_jobs`" );
	}
	$db->connection->close();
}
exit( $exit );
