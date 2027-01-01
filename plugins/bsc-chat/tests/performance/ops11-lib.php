<?php
/**
 * OPS11: piezas comunes del ensayo de capacidad (`ops11-load.php`) y de la recuperación del entorno (`ops11-env.php`).
 *
 * Solo trabaja sobre el MySQL desechable de `tools/chat-test.sh` (loopback, base `bsc_chat_test_*`, usuario distinto de root) y
 * sobre tablas con un prefijo propio. No carga WordPress, no abre la red y no lee configuración del sitio.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'OBJECT' ) || define( 'OBJECT', 'OBJECT' );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
const OPS11_ACCOUNT = 'acct-ops11';
/** Tablas reales del chat que instala el ensayo. */
const OPS11_TABLES = array( 'identities', 'threads', 'reads', 'events', 'messages', 'jobs', 'carts', 'lines', 'links', 'orders', 'changes', 'snoozes', 'thread_tags' );

$ops11_root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $class ) use ( $ops11_root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $ops11_root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

if ( ! function_exists( 'wp_json_encode' ) ) {
	/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}

/** Doble de `wpdb` sobre mysqli que cuenta consultas, errores y microsegundos por consulta. */
final class Ops11Db {
	public string $last_error = '';
	public int $insert_id     = 0;
	public int $queries       = 0;
	public int $errors        = 0;
	public int $deadlocks     = 0;
	/** @var list<int> Microsegundos por consulta. */
	public array $us = array();

	/** @param mysqli $connection Conexión propia del proceso. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla con %s y %d. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param mixed $value Valor. */
	private function lit( mixed $value ): string {
		return is_int( $value ) ? (string) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
	}

	/** @param string $sql Sentencia. */
	private function timed( string $sql ): mysqli_result|bool {
		$t0 = hrtime( true );
		$r  = $this->connection->query( $sql );
		++$this->queries;
		$this->us[]       = intdiv( hrtime( true ) - $t0, 1000 );
		$this->last_error = $this->connection->error;
		if ( false === $r ) {
			++$this->errors;
			if ( in_array( $this->connection->errno, array( 1213, 1205 ), true ) ) {
				++$this->deadlocks;
			}
		}
		return $r;
	}

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$r = $this->timed( $sql );
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. */
	public function insert( string $table, array $data ): int|false {
		$cols = implode( ',', array_map( static fn( string $c ): string => '`' . $c . '`', array_keys( $data ) ) );
		$vals = implode( ',', array_map( fn( mixed $v ): string => $this->lit( $v ), $data ) );
		$done = $this->query( "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals})" );
		if ( false === $done ) {
			return false;
		}
		$this->insert_id = (int) $this->connection->insert_id;
		return (int) $done;
	}

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. @param array<string,mixed> $where Condición. */
	public function update( string $table, array $data, array $where ): int|false {
		$set = implode( ',', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $data ), $data ) );
		$on  = implode( ' AND ', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $where ), $where ) );
		$r   = $this->query( "UPDATE `{$table}` SET {$set} WHERE {$on}" );
		return false === $r ? false : (int) $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<object|array<string,mixed>> */
	public function get_results( string $sql, string $format = OBJECT ): array {
		$r = $this->timed( $sql );
		if ( ! $r instanceof mysqli_result ) {
			return array();
		}
		$rows = $r->fetch_all( MYSQLI_ASSOC );
		$r->free();
		return OBJECT === $format ? array_map( static fn( array $row ): object => (object) $row, $rows ) : $rows;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return object|array<string,mixed>|null */
	public function get_row( string $sql, string $format = OBJECT ): object|array|null {
		return $this->get_results( $sql, $format )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql, ARRAY_A ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql, ARRAY_A );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}

	/** Resumen para el informe. @return array<string,mixed> */
	public function stats(): array {
		return array( 'queries' => $this->queries, 'errors' => $this->errors, 'deadlocks' => $this->deadlocks, 'us' => $this->us );
	}
}
if ( ! class_exists( 'wpdb', false ) ) {
	class_alias( Ops11Db::class, 'wpdb' );
}

/** Reloj UTC alineado con el de MySQL: el contenedor puede tener otra hora que Windows. */
final class Ops11Clock implements Clock {
	/** @param float $skew Segundos que adelanta MySQL respecto de PHP. */
	public function __construct( public float $skew = 0.0 ) {}

	public function now(): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . sprintf( '%.6F', microtime( true ) + $this->skew ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function ops11_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Percentil de rango más próximo. @param list<float|int> $values Muestras. @param float $p Percentil 0..100. */
function ops11_pct( array $values, float $p ): ?float {
	if ( array() === $values ) {
		return null;
	}
	sort( $values );
	$rank = (int) max( 1, (int) ceil( $p / 100 * count( $values ) ) );
	return round( (float) $values[ $rank - 1 ], 2 );
}

/** @param list<float|int> $values Muestras. @return array{n:int,p50:?float,p95:?float,max:?float} */
function ops11_summary( array $values ): array {
	return array( 'n' => count( $values ), 'p50' => ops11_pct( $values, 50 ), 'p95' => ops11_pct( $values, 95 ), 'max' => array() === $values ? null : round( (float) max( $values ), 2 ) );
}

/** Instante de MySQL (`Y-m-d H:i:s.u`, UTC) en segundos Unix. */
function ops11_ts( string $s ): float {
	$parts = explode( '.', $s );
	return (float) strtotime( $parts[0] . ' UTC' ) + (float) ( '0.' . ( $parts[1] ?? '0' ) );
}

/** Prefijo válido: letra, 4 a 16 minúsculas o cifras y guion bajo final. */
function ops11_prefix_ok( string $prefix ): bool {
	return 1 === preg_match( '/^[a-z][a-z0-9]{3,15}_$/D', $prefix );
}

/**
 * Configuración de la base desechable, con el mismo contrato que QA03 y QA04. Sale con 1 si no es la base de prueba.
 *
 * @return array{user:string,pass:string,name:string,port:int}
 */
function ops11_env(): array {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
		|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
		|| '' === $user || 'root' === strtolower( $user ) || ! preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $user )
		|| false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "OPS11 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh o tools/chat-env.sh).\n" );
		exit( 1 );
	}
	return array( 'user' => $user, 'pass' => (string) $pass, 'name' => $name, 'port' => (int) $endpoint[1] );
}

/** @param array{user:string,pass:string,name:string,port:int} $env Entorno. */
function ops11_connect( array $env ): mysqli {
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = @mysqli_connect( '127.0.0.1', $env['user'], $env['pass'], $env['name'], $env['port'] );
	if ( ! $conn instanceof mysqli ) {
		fwrite( STDERR, "OPS11 no pudo conectar con el MySQL desechable.\n" );
		exit( 1 );
	}
	$conn->set_charset( 'utf8mb4' );
	return $conn;
}

/** Tablas existentes con el prefijo. @return list<string> */
function ops11_tables( mysqli $conn, string $prefix ): array {
	ops11_check( ops11_prefix_ok( $prefix ), 'Prefijo inválido.' );
	$r   = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}' ORDER BY TABLE_NAME" );
	$out = array();
	while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
		$out[] = (string) $row[0];
	}
	return $out;
}

/** Borra las tablas del prefijo. Devuelve cuántas borró. */
function ops11_drop( mysqli $conn, string $prefix ): int {
	$n = 0;
	foreach ( ops11_tables( $conn, $prefix ) as $table ) {
		if ( true === $conn->query( "DROP TABLE IF EXISTS `{$table}`" ) ) {
			++$n;
		}
	}
	return $n;
}

/** Crea las tablas reales del chat con el prefijo, desde las migraciones del repositorio. */
function ops11_install( mysqli $conn, string $prefix ): void {
	global $ops11_root;
	ops11_check( ops11_prefix_ok( $prefix ), 'Prefijo inválido.' );
	$ddl = ( require $ops11_root . '/migrations/001_tables.php' ) + ( require $ops11_root . '/migrations/011_inbox_tools.php' );
	foreach ( OPS11_TABLES as $table ) {
		ops11_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
	}
}

/** Pila real del chat sobre una conexión propia. Claves de cifrado sintéticas. @return array<string,mixed> */
function ops11_stack( mysqli $conn, string $prefix ): array {
	$db     = new Ops11Db( $conn, $prefix );
	$work   = new UnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new AuditStore( $db, $work );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$events = new EventStore( $db, $work, $crypto );
	$clock  = new Ops11Clock();
	$skew   = $conn->query( 'SELECT UNIX_TIMESTAMP(NOW(6))' );
	if ( $skew instanceof mysqli_result ) {
		$clock->skew = (float) $skew->fetch_row()[0] - microtime( true );
		$skew->free();
	}
	$outbox  = new Outbox( $db, $clock );
	$queue   = new ReplyQueue( $db, $work );
	$process = new ProcessEvent(
		$store,
		$work,
		static fn( string $channel, string $account ): int => 1,
		$events->claim( ... ),
		$events->fresh( ... ),
		static function (): void {},
		static function (): void {},
		static function (): void {},
		$events->turn( ... ),
		static fn( string $channel, string $account ): bool => true
	);
	$ingest = new IngestBatch( $events, static fn( ChannelEvent $item ): string => EventCodec::encode( $item ) );
	$reader = new InboxReader( $db, $crypto, 1, 1, array( array( 'channel' => 'whatsapp', 'account' => OPS11_ACCOUNT ) ) );
	return compact( 'db', 'work', 'crypto', 'store', 'events', 'clock', 'outbox', 'queue', 'process', 'ingest', 'reader' );
}

/**
 * Siembra un hilo con historia extensa: mensajes alternos de clienta y bot ya entregados, por el `ChatStore` real.
 *
 * @param array<string,mixed> $stack Pila.
 * @param string              $subject Remitente sintético.
 * @param int                 $messages Cantidad de mensajes (par).
 * @return string Identificador del hilo.
 */
function ops11_seed_history( array $stack, string $subject, int $messages ): string {
	$store    = $stack['store'];
	$identity = $store->identity( new Identity( 'whatsapp', OPS11_ACCOUNT, $subject ) );
	$thread   = $store->thread( (string) $identity->id, 1 );
	for ( $i = 1; $i <= $messages; ++$i ) {
		$customer = 1 === $i % 2;
		$body     = $customer ? 'Consulta sintética de historia número ' . $i : 'Respuesta sintética de historia número ' . $i;
		$thread   = $store->append( $thread->id, 1, new Message( $thread->sequence_no + 1, $customer ? 'customer' : 'bot', 'text', $body, $customer ? Delivery::Received : Delivery::Sent ), $thread->version );
	}
	return $thread->id;
}

/** Muestra de la cola: pendientes, vivos y edad (s) del pendiente vencido más antiguo. @return array{pending:int,live:int,age:float} */
function ops11_queue_sample( mysqli $conn, string $prefix ): array {
	$r   = $conn->query( "SELECT SUM(state='pending'), SUM(state IN ('pending','leased','in_flight')), COALESCE(TIMESTAMPDIFF(MICROSECOND, MIN(CASE WHEN state='pending' AND due_at<=UTC_TIMESTAMP(6) THEN due_at END), UTC_TIMESTAMP(6)),0)/1000000 FROM `{$prefix}bsc_chat_jobs`" );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : array( 0, 0, 0 );
	return array( 'pending' => (int) $row[0], 'live' => (int) $row[1], 'age' => round( (float) $row[2], 2 ) );
}

/** Un número entero de una consulta de una sola celda. */
function ops11_int( mysqli $conn, string $sql ): int {
	$r = $conn->query( $sql );
	ops11_check( $r instanceof mysqli_result, 'Consulta fallida: ' . $conn->error );
	return (int) ( $r->fetch_row()[0] ?? 0 );
}
