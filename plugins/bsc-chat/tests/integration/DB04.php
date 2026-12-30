<?php
/** Integración MySQL aislada de historial. @package BSC\Chat */
declare(strict_types=1);

use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
foreach ( array( 'Ports/UnitOfWork', 'Ports/AuditStore', 'Ports/ConversationStore', 'Application/Data/Change', 'Domain/Inbox/Identity', 'Domain/Inbox/ConversationState', 'Domain/Inbox/Conversation', 'Domain/Inbox/Delivery', 'Domain/Inbox/Message', 'Infrastructure/Security/Encryption', 'Infrastructure/Db/UnitOfWork', 'Infrastructure/Db/AuditStore', 'Infrastructure/Db/ChatStore' ) as $file ) {
	require_once __DIR__ . '/../../src/' . $file . '.php';
}
define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $data, $flags, $depth ); }

/** Adaptador CLI de conexión real. */
final class DB04Connection {
	public string $last_error = '';
	public ?Closure $after = null;

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback( '/%[sd]/', function ( array $m ) use ( &$i, $args ): string {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
		}, $sql );
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $this->after ) {
			( $this->after )( $sql );
		}
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( DB04Connection::class, 'wpdb' );

/** @param bool $ok Condición. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function db04_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "DB04 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) {
	exit( 1 );
}
$child = '--child' === ( $argv[1] ?? '' );
$prefix = $child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db = new DB04Connection( $conn, $prefix );
$owned = false;
$exit = 0;
try {
	db04_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) && $name === $db->get_var( 'SELECT DATABASE()' ), 'database_scope' );
	$work = new UnitOfWork( $db );
	$audit = new AuditStore( $db, $work );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$store = new ChatStore( $db, $work, $crypto, $audit );
	if ( $child ) {
		$id = $argv[3];
		$t = $store->get( $id, 1 );
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		try {
			$store->append( $id, 1, new Message( 1, 'customer', 'text', 'second', Delivery::Received ), $t->version );
			echo "unexpected\n";
		} catch ( DomainException $error ) {
			echo "STALE\n";
		}
	} else {
		db04_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefix_occupied' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( array( 'identities', 'threads', 'messages', 'reads', 'changes' ) as $table ) {
			db04_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_failed' );
			$owned = true;
		}
		$i = $store->identity( new Identity( 'whatsapp', 'account1', 'subject' ) );
		$j = $store->identity( new Identity( 'whatsapp', 'account2', 'subject' ) );
		db04_check( $i->id !== $j->id && $i->id === $store->identity( new Identity( 'whatsapp', 'account1', 'subject' ) )->id, 'identity_scope' );
		$t = $store->thread( $i->id, 1 );
		$other = $store->thread( $j->id, 2 );
		$pipes = array();
		$process = null;
		$db->after = function ( string $sql ) use ( &$process, &$pipes, $prefix, $t ): void {
			if ( null === $process && str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, 'bsc_chat_threads' ) ) {
				$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $t->id ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
				db04_check( is_resource( $process ) && "READY\n" === fgets( $pipes[1] ), 'child_failed' );
				usleep( 150000 );
			}
		};
		$n = $store->append( $t->id, 1, new Message( 1, 'customer', 'text', 'first', Delivery::Received ), $t->version );
		$db->after = null;
		db04_check( is_resource( $process ) && "STALE\n" === fgets( $pipes[1] ), 'race_failed' );
		foreach ( $pipes as $pipe ) { fclose( $pipe ); }
		db04_check( 0 === proc_close( $process ), 'child_exit' );
		$n = $store->append( $t->id, 1, new Message( 2, 'customer', 'text', 'second', Delivery::Received ), $n->version );
		db04_check( 1 === count( $store->messages( $t->id, 1, 1 ) ) && array() === $store->messages( $t->id, 2, 0 ) && array() === $store->messages( $other->id, 2, 0 ), 'cursor_scope' );
		$store->mark_read( $t->id, 1, 10, 2 );
		db04_check( 2 === $store->read_position( $t->id, 1, 10 ) && 0 === $store->read_position( $t->id, 1, 11 ), 'read_scope' );
		$before = count( $audit->since( 1, 0 ) );
		try {
			$store->save( $t->take( 10 ), $t->version );
			throw new LogicException( 'stale_accepted' );
		} catch ( DomainException $error ) {}
		db04_check( $before === count( $audit->since( 1, 0 ) ) && 0 === count( $audit->since( 2, PHP_INT_MAX ) ), 'audit_rollback' );
		$probe = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
		$lock = 'bsc_' . substr( hash( 'sha256', $prefix . ':changes:1' ), 0, 56 );
		$busy = static fn() => (int) $probe->query( "SELECT IS_FREE_LOCK('$lock')" )->fetch_row()[0];
		$work->run( static function () use ( $busy, $audit, $store, $t ) {
			$store->mark_read( $t->id, 1, 11, 1 );
			$audit->append( new BSC\Chat\Application\Data\Change( 1, 'thread', 3, new DateTimeImmutable( 'now' ), $t->id ) );
			db04_check( 0 === $busy(), 'cursor_not_locked' );
		} );
		db04_check( 1 === $busy() && 1 === $store->read_position( $t->id, 1, 11 ), 'commit_lock' );
		try {
			$work->run( static function () use ( $store, $t ) {
				$store->mark_read( $t->id, 1, 11, 2 );
				try {
					$store->mark_read( $t->id, 1, 11, 3 );
				} catch ( DomainException $error ) {
					db04_check( 'invalid_read' === $error->getMessage(), 'unexpected_read_error' );
				}
			} );
			throw new LogicException( 'inner_error_commit' );
		} catch ( RuntimeException $error ) {
			db04_check( 'operation_aborted' === $error->getMessage(), 'unexpected_rollback' );
		}
		db04_check( 1 === $store->read_position( $t->id, 1, 11 ), 'inner_rollback' );
		$probe->close();
		echo "DB04 OK: identidad, carrera CAS, secuencia, lecturas y auditoría.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'DB04 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	if ( ! $child && $owned ) {
		foreach ( array( 'changes', 'reads', 'messages', 'threads', 'identities' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS \`{$prefix}bsc_chat_{$table}\`" );
		}
	}
	$conn->close();
}
exit( $exit );
