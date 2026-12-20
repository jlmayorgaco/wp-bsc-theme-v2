<?php
/**
 * QA04: ensayo de carga y restauración del chat, sobre el MySQL desechable de `tools/chat-test.sh`.
 *
 * Uso (desde la raíz del tema, con las variables que exporta `tools/chat-test.sh`):
 *   bash tools/chat-test.sh --php plugins/bsc-chat/tests/performance/pilot.php [--profile=full|short] [--provider-ms=800]
 *        [--chats=10] [--panels=2] [--workers=6] [--checkouts=2] [--seconds=18] [--base-seconds=6] [--reps=3] [--json=ruta]
 * Con las variables de la base ya exportadas también sirve `php pilot.php`. El perfil `short` es el que corre `QA04.php`.
 *
 * REAL en este ensayo (código del repositorio, sin modificar):
 * - Recepción, trabajos, procesamiento y respuesta: `IngestBatch`, `EventStore`, `ProcessEvent`, `ChatStore`, `UnitOfWork`,
 *   `Outbox` (reservas, vencimiento, recuperación), `Worker`, `ReplyQueue`, `AuditStore`, `Encryption`.
 * - Bandeja de las dos asesoras: `InboxReader` (lista y detalle, con descifrado).
 * - Cotización de la caja: `CartStore::replace` con `Cart`, `CartLine`, `ProductOffer`.
 * - Cada hilo, cada cliente y cada trabajador es un proceso PHP propio con su conexión MySQL.
 * - Respaldo y restauración: `mysqldump` y `mysql` dentro del contenedor.
 *
 * SIMULADO (doble en este ensayo):
 * - El proveedor de IA: una espera configurable (`--provider-ms`, ±25 %) y un interruptor de caída. No hay red ni modelo.
 * - La entrega del canal: marca el mensaje como aceptado; no hay WhatsApp ni Meta.
 * - La reserva de la caja: una asignación por comprador y un descuento condicional sobre tablas propias (`pilot_stock`,
 *   `pilot_alloc`), con la regla de QA03. No es `BSC_Order_Stock` ni WooCommerce, y no hay Wompi.
 * - WordPress: no se carga; el sitio real no interviene.
 *
 * No es carga de producción. Ver `protocol.md`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\IngestBatch;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\CartStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\Outbox;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Queue\Worker;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
const PILOT_ACCOUNT   = 'acct-qa04';
const PILOT_HOT_ID    = 1000;
const PILOT_HOT_UNITS = 15;
const PILOT_COLD_UNITS = 1000000;
const PILOT_CONTAINER = 'bsc-chat-test-mysql';

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

// ------------------------------------------------------------------ doble de wpdb con medición

/** Doble de `wpdb` sobre mysqli que cuenta consultas y mide el tiempo de cada una. */
final class PilotDb {
	public string $last_error = '';
	public int $insert_id     = 0;
	public int $queries       = 0;
	public int $errors        = 0;
	public int $deadlocks     = 0;
	/** @var list<int> Microsegundos por consulta. */
	public array $us = array();
	/** @var array<string,array{0:int,1:int,2:int}> Forma de la consulta: cuántas veces, microsegundos totales, el máximo. */
	public array $shapes = array();
	/** @var list<array{at:float,errno:int,ms:float,sql:string}> Consultas fallidas o de más de 0,5 s (las primeras). */
	public array $notable = array();
	/** @var float Instante de arranque de la fase en este proceso (segundos Unix). */
	public static float $origin = 0.0;
	/** @var array<string,array{0:int,1:int,2:int,3:int}> Esperas de GET_LOCK por tipo: veces, microsegundos, máximo, tiempos agotados. */
	public array $locks = array();
	/** @var string Nombre del bloqueo de cambios del equipo (el mismo que calcula UnitOfWork::lock). */
	private string $changes_lock;

	/** @param mysqli $connection Conexión propia del proceso. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->changes_lock = 'bsc_' . substr( hash( 'sha256', $prefix . ':changes:1' ), 0, 56 );
	}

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

	/** Ejecuta y mide. @param string $sql Sentencia. */
	private function timed( string $sql ): mysqli_result|bool {
		$t0 = hrtime( true );
		$r  = $this->connection->query( $sql );
		$us = intdiv( hrtime( true ) - $t0, 1000 );
		++$this->queries;
		$this->us[]       = $us;
		$this->last_error = $this->connection->error;
		if ( false === $r ) {
			++$this->errors;
			if ( in_array( $this->connection->errno, array( 1213, 1205 ), true ) ) {
				++$this->deadlocks;
			}
			if ( count( $this->notable ) < 6 ) {
				$this->notable[] = array( 'at' => round( microtime( true ) - self::$origin, 2 ), 'errno' => $this->connection->errno, 'ms' => round( $us / 1000, 1 ), 'sql' => substr( preg_replace( '/\s+/', ' ', $sql ) ?? '', 0, 140 ) );
			}
		} elseif ( $us >= 500000 && count( $this->notable ) < 6 ) {
			$this->notable[] = array( 'at' => round( microtime( true ) - self::$origin, 2 ), 'errno' => 0, 'ms' => round( $us / 1000, 1 ), 'sql' => substr( preg_replace( '/\s+/', ' ', $sql ) ?? '', 0, 140 ) );
		}
		if ( $r instanceof mysqli_result && str_starts_with( $sql, 'SELECT GET_LOCK(' ) ) {
			$kind = str_contains( $sql, $this->changes_lock ) ? 'changes' : 'sender';
			$row  = $r->fetch_row();
			$r->data_seek( 0 );
			$cur  = $this->locks[ $kind ] ?? array( 0, 0, 0, 0 );
			$this->locks[ $kind ] = array( $cur[0] + 1, $cur[1] + $us, max( $cur[2], $us ), $cur[3] + ( is_array( $row ) && '1' !== (string) $row[0] ? 1 : 0 ) );
		}
		$shape = (string) preg_replace( "/'[^']*'|\\b[0-9]+\\b|`[^`]*bsc_chat_/", '?', substr( $sql, 0, 150 ) );
		$entry = $this->shapes[ $shape ] ?? array( 0, 0, 0 );
		++$entry[0];
		$entry[1]               += $us;
		$entry[2]                = max( $entry[2], $us );
		$this->shapes[ $shape ] = $entry;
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
		return array(
			'queries'   => $this->queries,
			'errors'    => $this->errors,
			'deadlocks' => $this->deadlocks,
			'us'        => $this->us,
			'shapes'    => $this->shapes,
			'notable'   => $this->notable,
			'locks'     => $this->locks,
		);
	}
}
class_alias( PilotDb::class, 'wpdb' );

/** Reloj UTC alineado con el de MySQL: el contenedor puede tener otra hora que Windows. */
final class PilotClock implements Clock {
	/** @param float $skew Segundos que adelanta MySQL respecto de PHP. */
	public function __construct( public float $skew = 0.0 ) {}

	public function now(): DateTimeImmutable {
		$t = microtime( true ) + $this->skew;
		return ( new DateTimeImmutable( '@' . sprintf( '%.6F', $t ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}

/** El proveedor simulado no respondió. */
final class PilotProviderDown extends RuntimeException {}

/** La existencia se agotó. */
final class PilotSoldOut extends RuntimeException {}

// ------------------------------------------------------------------ utilidades

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function pilot_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** Percentil por rango más próximo. @param list<float|int> $values Muestras. @param float $p Entre 0 y 1. */
function pilot_pct( array $values, float $p ): ?float {
	if ( array() === $values ) {
		return null;
	}
	sort( $values );
	$rank = (int) ceil( $p * count( $values ) ) - 1;
	return (float) $values[ max( 0, min( count( $values ) - 1, $rank ) ) ];
}

/** Resumen de una muestra en milisegundos. @param list<float|int> $values Milisegundos. @return array<string,float|int|null> */
function pilot_summary( array $values ): array {
	$r = static fn( ?float $v ): ?float => null === $v ? null : round( $v, 2 );
	return array(
		'n'    => count( $values ),
		'p50'  => $r( pilot_pct( $values, 0.50 ) ),
		'p95'  => $r( pilot_pct( $values, 0.95 ) ),
		'max'  => $r( array() === $values ? null : (float) max( $values ) ),
		'mean' => $r( array() === $values ? null : array_sum( $values ) / count( $values ) ),
	);
}

/** @return string UUID v4. */
function pilot_uuid(): string {
	$b    = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 15 ) | 64 );
	$b[8] = chr( ( ord( $b[8] ) & 63 ) | 128 );
	$h    = bin2hex( $b );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20 );
}

/** Marca de tiempo DATETIME(6) en UTC como segundos con fracción. @param string $s Valor de MySQL. */
function pilot_ts( string $s ): float {
	$parts = explode( '.', $s, 2 );
	return (float) strtotime( $parts[0] . ' UTC' ) + (float) ( '0.' . ( $parts[1] ?? '0' ) );
}

/** Duerme hasta un instante. @param float $until Segundos Unix. */
function pilot_sleep_until( float $until ): void {
	$left = $until - microtime( true );
	if ( $left > 0 ) {
		usleep( (int) ( $left * 1000000 ) );
	}
}

/** Configuración de la base desechable, con el mismo contrato que QA03. @return array{user:string,pass:string,name:string,port:int} */
function pilot_env(): array {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
		|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
		|| '' === $user || 'root' === strtolower( $user ) || ! preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $user )
		|| false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "QA04 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh).\n" );
		exit( 1 );
	}
	return array( 'user' => $user, 'pass' => (string) $pass, 'name' => $name, 'port' => (int) $endpoint[1] );
}

/** @param array{user:string,pass:string,name:string,port:int} $env Entorno. */
function pilot_connect( array $env ): mysqli {
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $env['user'], $env['pass'], $env['name'], $env['port'] );
	if ( ! $conn instanceof mysqli ) {
		fwrite( STDERR, "QA04 no pudo conectar.\n" );
		exit( 1 );
	}
	$conn->set_charset( 'utf8mb4' );
	return $conn;
}

/** Pila real del chat sobre una conexión propia. @return array<string,mixed> */
function pilot_stack( mysqli $conn, string $prefix ): array {
	$db     = new PilotDb( $conn, $prefix );
	$work   = new UnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new AuditStore( $db, $work );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$events = new EventStore( $db, $work, $crypto );
	$clock  = new PilotClock();
	$skew   = $conn->query( 'SELECT UNIX_TIMESTAMP(NOW(6))' );
	if ( $skew instanceof mysqli_result ) {
		$clock->skew = (float) $skew->fetch_row()[0] - microtime( true );
		$skew->free();
	}
	$outbox  = new Outbox( $db, $clock );
	$queue   = new ReplyQueue( $db, $work );
	$carts   = new CartStore( $db, $work, $audit, static fn( int $p, ?int $v, ?string $k ): array => array( 'label' => 'Producto ' . $p, 'url' => 'https://example.test/p/' . $p ) );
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
	$ingest  = new IngestBatch( $events, static fn( ChannelEvent $item ): string => EventCodec::encode( $item ) );
	$reader  = new InboxReader( $db, $crypto, 1, 1, array( array( 'channel' => 'whatsapp', 'account' => PILOT_ACCOUNT ) ) );
	return compact( 'db', 'work', 'crypto', 'store', 'events', 'clock', 'outbox', 'queue', 'carts', 'process', 'ingest', 'reader' );
}

/** Reserva de la caja (doble): una asignación por comprador y descuento condicional. Devuelve reserved, already o sold_out. */
function pilot_reserve( PilotDb $db, UnitOfWork $work, string $uid, int $product ): string {
	$p = $db->prefix;
	try {
		return (string) $work->run(
			static function () use ( $db, $p, $uid, $product ): string {
				$a = $db->query( $db->prepare( "INSERT IGNORE INTO `{$p}pilot_alloc` (buyer, product_id) VALUES (%s, %d)", $uid, $product ) );
				if ( 1 !== $a ) {
					return 'already';
				}
				// Con QA04_PROBE=oversell se quita la guarda de existencias: el ensayo debe fallar.
				$guard = 'oversell' === getenv( 'QA04_PROBE' ) ? '' : ' AND qty>=1';
				$u     = $db->query( "UPDATE `{$p}pilot_stock` SET qty=qty-1 WHERE product_id={$product}{$guard}" );
				if ( 1 !== $u ) {
					throw new PilotSoldOut( 'sold_out' );
				}
				return 'reserved';
			}
		);
	} catch ( PilotSoldOut $e ) {
		return 'sold_out';
	}
}

// ------------------------------------------------------------------ hijos

/** Texto de cliente: neutro, para no activar traspasos. @param int $n Número. */
function pilot_text( int $n ): string {
	$lines = array( 'Hola, quisiera saber el precio del producto', 'Tienen disponible el color que vi en la tienda', 'Cuánto tarda el envío a mi ciudad', 'Me cuentan cómo se usa este producto', 'Gracias, y la presentación grande cuánto cuesta' );
	return $lines[ $n % count( $lines ) ] . ' ' . ( 100 + $n );
}

/** @param array<string,mixed> $cfg Configuración de la fase. @param int $idx Índice. @return array<string,mixed> */
function pilot_child_chat( array $cfg, int $idx, array $stack, float $t0 ): array {
	$ingest = $stack['ingest'];
	$sender = 'chat-' . $cfg['tag'] . '-' . $idx;
	$until  = $t0 + (float) $cfg['seconds'];
	$ids    = array();
	$acks   = array();
	$dups   = array();
	$fail   = 0;
	$failed = array();
	$why    = array();
	$mism   = 0;
	$n      = 0;
	while ( microtime( true ) < $until ) {
		++$n;
		$event_id = 'e-' . $cfg['tag'] . '-c' . $idx . '-' . $n;
		$item     = new ChannelEvent( new InboundEvent( 'whatsapp', PILOT_ACCOUNT, $sender, $event_id, $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', pilot_text( $n + $idx ), true );
		$id       = null;
		for ( $try = 0; $try < 3 && null === $id; ++$try ) {
			$t = hrtime( true );
			try {
				$done = $ingest->handle( array( $item ) );
				$ms   = ( hrtime( true ) - $t ) / 1e6;
				$id   = $done[0];
				$acks[] = $ms;
			} catch ( Throwable $e ) {
				++$fail;
				$failed[] = ( hrtime( true ) - $t ) / 1e6;
				$why[ $e->getMessage() ] = ( $why[ $e->getMessage() ] ?? 0 ) + 1;
				usleep( 50000 );
			}
		}
		if ( null !== $id ) {
			$ids[] = $id;
			// El proveedor repite el aviso de vez en cuando: debe devolver la misma referencia sin duplicar.
			if ( 0 === $n % 5 ) {
				$t    = hrtime( true );
				$again = $ingest->handle( array( $item ) );
				$dups[] = ( hrtime( true ) - $t ) / 1e6;
				if ( $again[0] !== $id ) {
					++$mism;
				}
			}
		}
		if ( ! empty( $cfg['max_messages'] ) && $n >= (int) $cfg['max_messages'] ) {
			break;
		}
		usleep( (int) ( 1000 * random_int( (int) $cfg['think_min_ms'], (int) $cfg['think_max_ms'] ) ) );
	}
	return array( 'sent' => $n, 'ids' => $ids, 'acks_ms' => $acks, 'dup_acks_ms' => $dups, 'ack_failures' => $fail, 'ack_fail_ms' => $failed, 'ack_fail_why' => $why, 'dup_mismatch' => $mism );
}

/** @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function pilot_child_panel( array $cfg, int $idx, array $stack, float $t0 ): array {
	$reader = $stack['reader'];
	$until  = $t0 + (float) $cfg['seconds'];
	$lists  = array();
	$detail = array();
	$errors = 0;
	$rows_max = 0;
	while ( microtime( true ) < $until ) {
		try {
			$t    = hrtime( true );
			$rows = $reader->threads( 1, 1 );
			$lists[] = ( hrtime( true ) - $t ) / 1e6;
			$rows_max = max( $rows_max, count( $rows ) );
			if ( array() !== $rows ) {
				$pick = $rows[ array_rand( $rows ) ];
				$t    = hrtime( true );
				$reader->messages( 1, $pick['thread']->id, null, 20, false );
				$detail[] = ( hrtime( true ) - $t ) / 1e6;
			}
		} catch ( Throwable $e ) {
			++$errors;
		}
		usleep( 1000 * random_int( 250, 600 ) );
	}
	return array( 'list_ms' => $lists, 'detail_ms' => $detail, 'errors' => $errors, 'rows_max' => $rows_max );
}

/** @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function pilot_child_checkout( array $cfg, int $idx, array $stack, float $t0 ): array {
	$store   = $stack['store'];
	$carts   = $stack['carts'];
	$db      = $stack['db'];
	$work    = $stack['work'];
	$buyers  = array();
	for ( $i = 0; $i < 20; ++$i ) {
		$identity = $store->identity( new Identity( 'whatsapp', PILOT_ACCOUNT, 'buyer-' . $cfg['tag'] . '-' . $idx . '-' . $i ) );
		$thread   = $store->thread( (string) $identity->id, 1 );
		$buyers[] = array( 'thread' => $thread->id, 'tv' => $thread->version, 'cart' => pilot_uuid(), 'cv' => 0 );
	}
	// El arranque no se mide: se sincroniza con el resto.
	pilot_sleep_until( $t0 );
	$until   = $t0 + (float) $cfg['seconds'];
	$quote   = array();
	$reserve = array();
	$total   = array();
	$count   = array( 'reserved' => 0, 'already' => 0, 'sold_out' => 0, 'conflict' => 0, 'quote_errors' => 0, 'quote_retries' => 0 );
	$hot     = array( 'attempt_ids' => array(), 'reserved' => 0 );
	$why     = array();
	$k       = 0;
	while ( microtime( true ) < $until ) {
		$b = &$buyers[ $k % count( $buyers ) ];
		$lines = array();
		for ( $l = 0; $l <= ( $k % 2 ); ++$l ) {
			$product = 1 + ( ( $k + $l * 7 ) % 30 );
			$lines[] = new CartLine( new ProductOffer( $product, null, null, 'web', true, new Money( 10000 + $product * 500, 'COP' ), 'Producto ' . $product, 'https://example.test/p/' . $product ), 1 + ( $k % 2 ) );
		}
		$t0q = hrtime( true );
		// Un abrazo mortal de MySQL (1213) es reintentable: la clienta repetiría el paso. Se cuenta aparte y se reintenta una vez.
		// Con --no-revise (ensayo de sensibilidad) cada comprador cotiza una sola vez: no hay revisiones que invaliden trabajos.
		$skip = ! empty( $cfg['no_revise'] ) && $b['cv'] > 0;
		for ( $try = 0; $try < 2 && ! $skip; ++$try ) {
			$dead = $db->deadlocks;
			try {
				$carts->replace( new Cart( $b['cart'], $b['thread'], $b['cv'] + 1, $lines ), $b['tv'], $b['cv'] );
				++$b['cv'];
				break;
			} catch ( OperationRejected $e ) {
				++$count['conflict'];
				break;
			} catch ( Throwable $e ) {
				if ( $db->deadlocks > $dead && 0 === $try ) {
					++$count['quote_retries'];
					continue;
				}
				++$count['quote_errors'];
				$why[ $e->getMessage() ] = ( $why[ $e->getMessage() ] ?? 0 ) + 1;
				break;
			}
		}
		$t1q  = hrtime( true );
		$hotk = 0 === $k % 4;
		$prod = $hotk ? PILOT_HOT_ID : 1 + ( $k % 30 );
		$uid  = 'b-' . $cfg['tag'] . '-' . $idx . '-' . $k;
		$res  = pilot_reserve( $db, $work, $uid, $prod );
		$t2q  = hrtime( true );
		$quote[]   = ( $t1q - $t0q ) / 1e6;
		$reserve[] = ( $t2q - $t1q ) / 1e6;
		$total[]   = ( $t2q - $t0q ) / 1e6;
		++$count[ $res ];
		if ( $hotk ) {
			$hot['attempt_ids'][] = $uid;
			if ( 'reserved' === $res ) {
				++$hot['reserved'];
			}
		}
		// Doble clic: repetir la reserva no puede descontar otra unidad.
		if ( 0 === $k % 7 ) {
			$again = pilot_reserve( $db, $work, $uid, $prod );
			if ( 'reserved' === $res && 'already' !== $again ) {
				++$count['conflict'];
			}
		}
		unset( $b );
		++$k;
		usleep( 1000 * random_int( 15, 35 ) );
	}
	return array( 'iterations' => $k, 'quote_ms' => $quote, 'reserve_ms' => $reserve, 'total_ms' => $total, 'count' => $count, 'quote_why' => $why, 'hot_attempts' => count( $hot['attempt_ids'] ), 'hot_reserved' => $hot['reserved'] );
}

/** @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function pilot_child_worker( array $cfg, int $idx, array $stack, float $t0 ): array {
	$db      = $stack['db'];
	$outbox  = $stack['outbox'];
	$clock   = $stack['clock'];
	$store   = $stack['store'];
	$events  = $stack['events'];
	$process = $stack['process'];
	$work    = $stack['work'];
	$queue   = $stack['queue'];
	$worker  = new Worker( $outbox );
	$p       = $db->prefix . 'bsc_chat_';
	$stop    = (string) $cfg['stop_file'];
	$flag    = (string) $cfg['outage_file'];
	$until   = $t0 + (float) $cfg['seconds'] + (float) $cfg['drain_max'] + 20.0;
	$stats   = array( 'jobs' => array(), 'wait_ms' => array(), 'provider_ms' => array(), 'provider_failures' => 0, 'superseded' => 0, 'stale_conflicts' => 0, 'replies' => 0, 'recovered' => 0, 'worker_errors' => 0, 'worker_error_why' => array() );
	$next_recover = 0.0;
	while ( microtime( true ) < $until ) {
		try {
			if ( microtime( true ) >= $next_recover ) {
				// Como el vigilante de Action Scheduler, pero cada segundo en lugar de cada minuto.
				$stats['recovered'] += $outbox->recover();
				$next_recover        = microtime( true ) + 1.0;
			}
			$ids = $outbox->due_ids( 20 );
		} catch ( Throwable $e ) {
			++$stats['worker_errors'];
			$stats['worker_error_why'][ 'barrido: ' . $e->getMessage() ] = ( $stats['worker_error_why'][ 'barrido: ' . $e->getMessage() ] ?? 0 ) + 1;
			$next_recover = microtime( true ) + 1.0;
			usleep( 100000 );
			continue;
		}
		if ( array() === $ids ) {
			if ( is_file( $stop ) ) {
				break;
			}
			usleep( 40000 );
			continue;
		}
		foreach ( $ids as $id ) {
			$ran = false;
			// Como Module::run_job: la fila se lee antes de reservar, porque la reserva sube la versión del trabajo.
			$job = $db->get_row( $db->prepare( "SELECT kind,thread_id,ref_id,generation,version,due_at FROM `{$p}jobs` WHERE id=%s", $id ), ARRAY_A );
			if ( ! is_array( $job ) ) {
				continue;
			}
			try {
			$worker->run(
				$id,
				static function ( string $job_id, callable $begin ) use ( &$ran, &$stats, $job, $db, $p, $clock, $store, $events, $process, $work, $queue, $cfg, $idx, $flag ): string {
					$ran = true;
					$stats['wait_ms'][ $job['kind'] ][] = max( 0.0, ( (float) $clock->now()->format( 'U.u' ) - pilot_ts( (string) $job['due_at'] ) ) * 1000 );
					$stats['jobs'][ $job['kind'] ]      = ( $stats['jobs'][ $job['kind'] ] ?? 0 ) + 1;
					if ( 'meta_ingest_whatsapp' === $job['kind'] ) {
						foreach ( $events->batches( array( (string) $job['ref_id'] ) ) as $batch ) {
							$process->handle( $batch );
						}
						return 'done';
					}
					if ( 'assistant.turn' === $job['kind'] ) {
						$thread = $store->get( (string) $job['thread_id'], 1 );
						if ( null === $thread || ! $thread->accepts_bot_reply( (int) $job['generation'], (int) $job['version'] ) ) {
							++$stats['superseded'];
							return 'done';
						}
						// Lectura de contexto, como la haría el asistente.
						$history = $store->messages( $thread->id, 1, max( 0, $thread->sequence_no - 6 ) );
						// Un trabajador que cae aquí deja el trabajo reservado: el ensayo de caída lo mata en este punto.
						$mark = (string) $cfg['inflight_dir'] . '/w' . $idx;
						file_put_contents( $mark, $job_id );
						$t = hrtime( true );
						try {
							if ( is_file( $flag ) ) {
								usleep( 30000 );
								throw new PilotProviderDown( 'provider_unavailable' );
							}
							$delay = (int) $cfg['provider_ms'];
							usleep( 1000 * random_int( (int) ( $delay * 0.75 ), (int) ( $delay * 1.25 ) ) );
						} catch ( PilotProviderDown $e ) {
							@unlink( $mark );
							++$stats['provider_failures'];
							throw $e;
						}
						$stats['provider_ms'][] = ( hrtime( true ) - $t ) / 1e6;
						@unlink( $mark );
						$reply = 'Respuesta simulada para ' . count( $history ) . ' mensajes del hilo.';
						try {
							$sent = (bool) $work->run(
								static function () use ( $store, $queue, $thread, $reply, $job ): bool {
									$fresh = $store->get( $thread->id, 1 );
									if ( null === $fresh || ! $fresh->accepts_bot_reply( (int) $job['generation'], (int) $job['version'] ) ) {
										return false;
									}
									$next = $store->append( $fresh->id, 1, new Message( $fresh->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $fresh->version );
									$queue->enqueue_bot( $next );
									return true;
								}
							);
						} catch ( DomainException $e ) {
							++$stats['stale_conflicts'];
							$sent = false;
						}
						$sent ? ++$stats['replies'] : ++$stats['superseded'];
						return 'done';
					}
					if ( 'message.send' === $job['kind'] ) {
						$begin();
						// Entrega simulada: el canal acepta el mensaje.
						$done = $db->query( $db->prepare( "UPDATE `{$p}messages` SET delivery='accepted',sent_at=UTC_TIMESTAMP(6) WHERE id=%s AND delivery='pending'", (string) $job['ref_id'] ) );
						return false === $done ? 'retry' : 'done';
					}
					return 'failed';
				}
			);
			} catch ( Throwable $e ) {
				// Como Module::run_job, que contiene el fallo y deja el trabajo para el vigilante.
				++$stats['worker_errors'];
				$stats['worker_error_why'][ $e->getMessage() ] = ( $stats['worker_error_why'][ $e->getMessage() ] ?? 0 ) + 1;
			}
			if ( $ran ) {
				break;
			}
		}
	}
	return array( 'stats' => $stats );
}

/** Punto de entrada de un proceso hijo. @param array<string,string> $opts Opciones. */
function pilot_child_main( array $opts ): int {
	$env = pilot_env();
	$cfg = json_decode( (string) file_get_contents( (string) $opts['cfg'] ), true, 512, JSON_THROW_ON_ERROR );
	$role = (string) $opts['child'];
	$idx  = (int) ( $opts['idx'] ?? 0 );
	pilot_check( 1 === preg_match( '/^p[0-9a-f]{10}_$/D', (string) $cfg['prefix'] ), 'Prefijo inválido.' );
	$conn  = pilot_connect( $env );
	$stack = pilot_stack( $conn, (string) $cfg['prefix'] );
	echo "READY\n";
	$line = fgets( STDIN );
	pilot_check( is_string( $line ) && str_starts_with( $line, 'GO ' ), 'Sin señal de salida.' );
	$t0 = (float) substr( trim( $line ), 3 );
	pilot_sleep_until( $t0 );
	PilotDb::$origin = $t0;
	$started = microtime( true );
	$result  = match ( $role ) {
		'chat'     => pilot_child_chat( $cfg, $idx, $stack, $t0 ),
		'panel'    => pilot_child_panel( $cfg, $idx, $stack, $t0 ),
		'checkout' => pilot_child_checkout( $cfg, $idx, $stack, $t0 ),
		'worker'   => pilot_child_worker( $cfg, $idx, $stack, $t0 ),
		default    => throw new RuntimeException( 'Rol desconocido.' ),
	};
	$result['role']     = $role;
	$result['idx']      = $idx;
	$result['elapsed']  = round( microtime( true ) - $started, 2 );
	$result['mem_peak_mb']      = round( memory_get_peak_usage( true ) / 1048576, 1 );
	$result['mem_peak_used_mb'] = round( memory_get_peak_usage( false ) / 1048576, 1 );
	$result['cpu_s']    = function_exists( 'getrusage' ) ? ( static function (): ?float {
		$u = getrusage();
		return is_array( $u ) ? round( (float) $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + (float) $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6, 2 ) : null;
	} )() : null;
	$result['db']       = $stack['db']->stats();
	echo 'RESULT ' . json_encode( $result ) . "\n";
	return 0;
}

// ------------------------------------------------------------------ orquestador

/** @return array{proc:resource,pipes:array<int,resource>,err:string,role:string,idx:int} */
function pilot_spawn( string $role, int $idx, string $cfgfile, string $scratch ): array {
	$err   = $scratch . '/err-' . $role . $idx . '.txt';
	$pipes = array();
	$proc  = proc_open(
		array( PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', __FILE__, '--child=' . $role, '--idx=' . $idx, '--cfg=' . $cfgfile ),
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $err, 'w' ) ),
		$pipes
	);
	pilot_check( is_resource( $proc ), 'No se pudo lanzar el hijo ' . $role . $idx . '.' );
	return array( 'proc' => $proc, 'pipes' => $pipes, 'err' => $err, 'role' => $role, 'idx' => $idx );
}

/** Espera READY de un hijo. @param array<string,mixed> $child Hijo. */
function pilot_ready( array $child ): void {
	$line = fgets( $child['pipes'][1] );
	if ( "READY\n" !== $line ) {
		throw new RuntimeException( 'El hijo ' . $child['role'] . $child['idx'] . ' no quedó listo: ' . (string) $line . (string) @file_get_contents( $child['err'] ) );
	}
}

/** Recoge el resultado y cierra al hijo. @param array<string,mixed> $child Hijo. @return array<string,mixed>|null */
function pilot_collect( array $child ): ?array {
	$result = null;
	while ( false !== ( $line = fgets( $child['pipes'][1] ) ) ) {
		if ( str_starts_with( $line, 'RESULT ' ) ) {
			$result = json_decode( substr( trim( $line ), 7 ), true );
		}
	}
	@fclose( $child['pipes'][0] );
	@fclose( $child['pipes'][1] );
	proc_close( $child['proc'] );
	if ( null === $result ) {
		$error = trim( (string) @file_get_contents( $child['err'] ) );
		return array( 'role' => $child['role'], 'idx' => $child['idx'], 'lost' => true, 'error' => $error );
	}
	return $result;
}

/** Tablas del prefijo. @return list<string> */
function pilot_tables( mysqli $conn, string $prefix ): array {
	$r = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}' ORDER BY TABLE_NAME" );
	$out = array();
	while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
		$out[] = (string) $row[0];
	}
	return $out;
}

/** Crea las tablas reales del chat y las propias del ensayo. */
function pilot_install( mysqli $conn, string $prefix, string $root ): void {
	$ddl = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/011_inbox_tools.php' );
	foreach ( array( 'identities', 'threads', 'reads', 'events', 'messages', 'jobs', 'carts', 'lines', 'links', 'orders', 'changes', 'snoozes', 'thread_tags' ) as $table ) {
		pilot_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
	}
	pilot_check( true === $conn->query( "CREATE TABLE `{$prefix}pilot_stock` (product_id INT NOT NULL PRIMARY KEY, qty INT NOT NULL) ENGINE=InnoDB" ), $conn->error );
	pilot_check( true === $conn->query( "CREATE TABLE `{$prefix}pilot_alloc` (buyer VARCHAR(64) NOT NULL, product_id INT NOT NULL, PRIMARY KEY (buyer, product_id)) ENGINE=InnoDB" ), $conn->error );
}

/** Existencias iniciales de la caja. */
function pilot_reset_stock( mysqli $conn, string $prefix ): void {
	$conn->query( "DELETE FROM `{$prefix}pilot_alloc`" );
	$conn->query( "DELETE FROM `{$prefix}pilot_stock`" );
	$values = array( '(' . PILOT_HOT_ID . ',' . PILOT_HOT_UNITS . ')' );
	for ( $i = 1; $i <= 30; ++$i ) {
		$values[] = '(' . $i . ',' . PILOT_COLD_UNITS . ')';
	}
	pilot_check( true === $conn->query( "INSERT INTO `{$prefix}pilot_stock` VALUES " . implode( ',', $values ) ), $conn->error );
}

/** Estado global de MySQL. @return array<string,int> */
function pilot_status( mysqli $conn ): array {
	$out = array();
	$r   = $conn->query( "SHOW GLOBAL STATUS WHERE Variable_name IN ('Questions','Innodb_row_lock_waits','Innodb_row_lock_time','Threads_connected','Max_used_connections','Innodb_buffer_pool_wait_free')" );
	while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
		$out[ (string) $row[0] ] = (int) $row[1];
	}
	return $out;
}

/** Cuenta de MySQL en el contenedor. @return array{cpu:string,mem:string}|null */
function pilot_docker_stats(): ?array {
	$pipes = array();
	$proc  = @proc_open( array( 'docker', 'stats', '--no-stream', '--format', '{{.CPUPerc}}|{{.MemUsage}}', PILOT_CONTAINER ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $proc ) ) {
		return null;
	}
	$out = trim( (string) stream_get_contents( $pipes[1] ) );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $proc );
	$parts = explode( '|', $out );
	return 2 === count( $parts ) ? array( 'cpu' => $parts[0], 'mem' => $parts[1] ) : null;
}

/** Edad (s) del trabajo vencido más antiguo y trabajos vivos. @return array{age:float,live:int,pending:int} */
function pilot_queue_sample( mysqli $conn, string $prefix ): array {
	$r   = $conn->query( "SELECT COALESCE(TIMESTAMPDIFF(MICROSECOND, MIN(CASE WHEN state='pending' AND due_at<=UTC_TIMESTAMP(6) THEN due_at END), UTC_TIMESTAMP(6)),0)/1000000, SUM(state IN ('pending','leased','in_flight')), SUM(state='pending') FROM `{$prefix}bsc_chat_jobs`" );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : array( 0, 0, 0 );
	return array( 'age' => (float) $row[0], 'live' => (int) $row[1], 'pending' => (int) $row[2] );
}

/**
 * Ejecuta una fase: procesos hijos sincronizados, muestreo de la cola y vaciado.
 *
 * @param mysqli              $conn Conexión del orquestador.
 * @param array<string,mixed> $spec Fase: tag, prefix, chats, panels, workers, checkouts, seconds, drain_max, provider_ms, think_*, fault, docker.
 * @param string              $scratch Carpeta temporal.
 * @return array<string,mixed>
 */
function pilot_phase( mysqli $conn, array $spec, string $scratch ): array {
	$wall0  = microtime( true );
	$prefix = (string) $spec['prefix'];
	$dir    = $scratch . '/' . $spec['tag'];
	@mkdir( $dir . '/inflight', 0777, true );
	$spec['stop_file']    = $dir . '/stop';
	$spec['outage_file']  = $dir . '/outage';
	$spec['inflight_dir'] = $dir . '/inflight';
	$cfgfile              = $dir . '/cfg.json';
	file_put_contents( $cfgfile, json_encode( $spec ) );
	if ( (int) $spec['checkouts'] > 0 ) {
		pilot_reset_stock( $conn, $prefix );
	}
	$children = array();
	foreach ( array( 'chat' => 'chats', 'panel' => 'panels', 'checkout' => 'checkouts', 'worker' => 'workers' ) as $role => $key ) {
		for ( $i = 0; $i < (int) $spec[ $key ]; ++$i ) {
			$children[] = pilot_spawn( $role, $i, $cfgfile, $dir );
		}
	}
	foreach ( $children as $child ) {
		pilot_ready( $child );
	}
	$fault     = $spec['fault'] ?? null;
	$outage_on = false;
	$status0 = pilot_status( $conn );
	if ( is_array( $fault ) && (float) $fault['outage_from'] <= 0.0 ) {
		file_put_contents( $spec['outage_file'], '1' );
		$outage_on = true;
	}
	$t0      = microtime( true ) + 0.4;
	foreach ( $children as $child ) {
		fwrite( $child['pipes'][0], 'GO ' . sprintf( '%.6F', $t0 ) . "\n" );
		fflush( $child['pipes'][0] );
	}
	$seconds = (float) $spec['seconds'];
	$ages    = array();
	$docker  = array();
	$events  = array();
	$killed  = null;
	$sampled   = 0.0;
	$stat_at   = array( $seconds * 0.4, $seconds * 0.75 );
	pilot_sleep_until( $t0 );
	while ( microtime( true ) < $t0 + $seconds ) {
		$el = microtime( true ) - $t0;
		if ( microtime( true ) - $sampled >= 0.5 ) {
			$sampled = microtime( true );
			$ages[]  = pilot_queue_sample( $conn, $prefix )['age'];
		}
		if ( is_array( $fault ) ) {
			if ( ! $outage_on && $el >= (float) $fault['outage_from'] && $el < (float) $fault['outage_to'] ) {
				file_put_contents( $spec['outage_file'], '1' );
				$outage_on = true;
				$events[]  = array( 't' => round( $el, 2 ), 'event' => 'caída del proveedor' );
			}
			if ( $outage_on && $el >= (float) $fault['outage_to'] ) {
				@unlink( $spec['outage_file'] );
				$outage_on = false;
				$events[]  = array( 't' => round( $el, 2 ), 'event' => 'proveedor recuperado' );
			}
			if ( null === $killed && $el >= (float) $fault['kill_at'] ) {
				$mark = $spec['inflight_dir'] . '/w0';
				if ( is_file( $mark ) ) {
					$job = trim( (string) @file_get_contents( $mark ) );
					foreach ( $children as $k => $child ) {
						if ( 'worker' === $child['role'] && 0 === $child['idx'] && 1 === preg_match( '/^[0-9a-f-]{36}$/D', $job ) ) {
							proc_terminate( $child['proc'] );
							$killed = array( 'job' => $job, 'at' => round( $el, 2 ), 'child' => $k );
							$children[ $k ]['killed'] = true;
							// La reserva dura 60 s; para no esperar un minuto se vence a mano. El vigilante real la recuperaría igual.
							$conn->query( "UPDATE `{$prefix}bsc_chat_jobs` SET lease_until=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id='{$job}' AND state='leased'" );
							$events[] = array( 't' => round( $el, 2 ), 'event' => 'trabajador 0 terminado a la fuerza con el trabajo ' . substr( $job, 0, 8 ) );
						}
					}
				}
			}
		}
		if ( ! empty( $spec['docker'] ) && array() !== $stat_at && $el >= $stat_at[0] ) {
			array_shift( $stat_at );
			$docker[] = pilot_docker_stats();
		}
		usleep( 60000 );
	}
	// Los clientes, paneles y cajas terminan solos.
	$results = array();
	foreach ( $children as $k => $child ) {
		if ( 'worker' !== $child['role'] ) {
			$results[] = pilot_collect( $child );
			unset( $children[ $k ] );
		}
	}
	// Vaciado de la cola: el tiempo desde el fin de la carga hasta que no queda trabajo vivo.
	$drain_start = microtime( true );
	$drained     = false;
	$leases_expired = 0;
	$live_at_limit  = 0;
	while ( microtime( true ) - $drain_start < (float) $spec['drain_max'] + 10.0 ) {
		if ( ! $outage_on ) {
			// El reintento real espera 30 s; aquí se adelanta (y se cuenta aparte) una vez que el proveedor volvió.
			$conn->query( "UPDATE `{$prefix}bsc_chat_jobs` SET due_at=UTC_TIMESTAMP(6) WHERE state='pending' AND last_reason='retry' AND due_at>UTC_TIMESTAMP(6)" );
		}
		$s = pilot_queue_sample( $conn, $prefix );
		$ages[] = $s['age'];
		if ( 0 === $s['live'] ) {
			$drained = 0 === $leases_expired;
			break;
		}
		if ( 0 === $leases_expired && microtime( true ) - $drain_start >= (float) $spec['drain_max'] ) {
			// Pasado el plazo solo quedan reservas colgadas (la reserva dura 60 s). Se vencen a mano para comprobar que la recuperación las rescata, y el plazo vencido cuenta como no vaciada.
			$live_at_limit = $s['live'];
			$conn->query( "UPDATE `{$prefix}bsc_chat_jobs` SET lease_until=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE state IN ('leased') AND lease_until>UTC_TIMESTAMP(6)" );
			$leases_expired = max( 1, (int) $conn->affected_rows );
		}
		usleep( 100000 );
	}
	$drain_s = round( microtime( true ) - $drain_start, 2 );
	$retried = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE attempts>1" )->fetch_row()[0];
	file_put_contents( $spec['stop_file'], '1' );
	foreach ( $children as $child ) {
		$got = pilot_collect( $child );
		if ( ! empty( $child['killed'] ) ) {
			$got = array( 'role' => $child['role'], 'idx' => $child['idx'], 'killed' => true );
		}
		$results[] = $got;
	}
	$status1 = pilot_status( $conn );
	return array(
		'wall_s'  => round( microtime( true ) - $wall0, 1 ),
		'spec'    => $spec,
		'results' => $results,
		'ages'    => $ages,
		'drained' => $drained,
		'drain_s' => $drain_s,
		'retried_total' => $retried,
		'leases_expired' => $leases_expired,
		'live_at_limit' => $live_at_limit,
		'docker'  => $docker,
		'events'  => $events,
		'killed'  => $killed,
		'status'  => array(
			'Questions'             => ( $status1['Questions'] ?? 0 ) - ( $status0['Questions'] ?? 0 ),
			'Innodb_row_lock_waits' => ( $status1['Innodb_row_lock_waits'] ?? 0 ) - ( $status0['Innodb_row_lock_waits'] ?? 0 ),
			'Innodb_row_lock_time'  => ( $status1['Innodb_row_lock_time'] ?? 0 ) - ( $status0['Innodb_row_lock_time'] ?? 0 ),
		),
		'threads_connected_end' => $status1['Threads_connected'] ?? 0,
	);
}

/** Agrega por rol las muestras de los hijos. @param list<array<string,mixed>> $results Resultados. @return array<string,mixed> */
function pilot_aggregate( array $results ): array {
	$by = array();
	foreach ( $results as $r ) {
		$by[ $r['role'] ][] = $r;
	}
	$out  = array( 'lost' => array() );
	$flat = static function ( string $role, string $key ) use ( $by ): array {
		$all = array();
		foreach ( $by[ $role ] ?? array() as $r ) {
			foreach ( $r[ $key ] ?? array() as $v ) {
				$all[] = $v;
			}
		}
		return $all;
	};
	foreach ( $results as $k0 => $r ) {
		if ( ! empty( $r['killed'] ) ) {
			$out['killed_workers'] = ( $out['killed_workers'] ?? 0 ) + 1;
			continue;
		}
		if ( ! empty( $r['lost'] ) ) {
			$out['lost'][] = $r['role'] . $r['idx'] . ': ' . substr( (string) ( $r['error'] ?? '' ), 0, 160 );
		}
	}
	$out['ack']        = pilot_summary( $flat( 'chat', 'acks_ms' ) );
	$out['dup_ack']    = pilot_summary( $flat( 'chat', 'dup_acks_ms' ) );
	$out['panel_list'] = pilot_summary( $flat( 'panel', 'list_ms' ) );
	$out['panel_detail'] = pilot_summary( $flat( 'panel', 'detail_ms' ) );
	$out['quote']      = pilot_summary( $flat( 'checkout', 'quote_ms' ) );
	$out['reserve']    = pilot_summary( $flat( 'checkout', 'reserve_ms' ) );
	$out['checkout']   = pilot_summary( $flat( 'checkout', 'total_ms' ) );
	$out['ack_fail']      = pilot_summary( $flat( 'chat', 'ack_fail_ms' ) );
	$out['ack_all']       = pilot_summary( array_merge( $flat( 'chat', 'acks_ms' ), $flat( 'chat', 'ack_fail_ms' ) ) );
	$out['why']           = array();
	foreach ( $by['chat'] ?? array() as $r ) {
		foreach ( $r['ack_fail_why'] ?? array() as $m => $n ) {
			$out['why']['acuse: ' . $m] = ( $out['why']['acuse: ' . $m] ?? 0 ) + $n;
		}
	}
	foreach ( $by['checkout'] ?? array() as $r ) {
		foreach ( $r['quote_why'] ?? array() as $m => $n ) {
			$out['why']['cotización: ' . $m] = ( $out['why']['cotización: ' . $m] ?? 0 ) + $n;
		}
	}
	foreach ( $by['worker'] ?? array() as $r ) {
		foreach ( $r['stats']['worker_error_why'] ?? array() as $m => $n ) {
			$out['why']['trabajador: ' . $m] = ( $out['why']['trabajador: ' . $m] ?? 0 ) + $n;
		}
	}
	$out['ack_failures']  = array_sum( array_column( $by['chat'] ?? array(), 'ack_failures' ) );
	$out['dup_mismatch']  = array_sum( array_column( $by['chat'] ?? array(), 'dup_mismatch' ) );
	$out['sent']          = array_sum( array_column( $by['chat'] ?? array(), 'sent' ) );
	$out['panel_errors']  = array_sum( array_column( $by['panel'] ?? array(), 'errors' ) );
	$out['event_ids']     = $flat( 'chat', 'ids' );
	$out['checkout_count'] = array( 'reserved' => 0, 'already' => 0, 'sold_out' => 0, 'conflict' => 0, 'quote_errors' => 0, 'quote_retries' => 0 );
	foreach ( $by['checkout'] ?? array() as $r ) {
		foreach ( $r['count'] ?? array() as $k => $v ) {
			$out['checkout_count'][ $k ] += $v;
		}
	}
	$out['hot_attempts'] = array_sum( array_column( $by['checkout'] ?? array(), 'hot_attempts' ) );
	$out['hot_reserved'] = array_sum( array_column( $by['checkout'] ?? array(), 'hot_reserved' ) );
	$out['iterations']   = array_sum( array_column( $by['checkout'] ?? array(), 'iterations' ) );
	// Trabajadores.
	$wait = array();
	$out['jobs'] = array();
	$out['provider'] = array( 'ms' => array(), 'failures' => 0, 'superseded' => 0, 'stale_conflicts' => 0, 'replies' => 0, 'recovered' => 0, 'worker_errors' => 0 );
	foreach ( $by['worker'] ?? array() as $r ) {
		foreach ( $r['stats']['wait_ms'] ?? array() as $kind => $values ) {
			foreach ( $values as $v ) {
				$wait[ $kind ][] = $v;
			}
		}
		foreach ( $r['stats']['jobs'] ?? array() as $kind => $n ) {
			$out['jobs'][ $kind ] = ( $out['jobs'][ $kind ] ?? 0 ) + $n;
		}
		foreach ( $r['stats']['provider_ms'] ?? array() as $v ) {
			$out['provider']['ms'][] = $v;
		}
		foreach ( array( 'failures' => 'provider_failures', 'superseded' => 'superseded', 'stale_conflicts' => 'stale_conflicts', 'replies' => 'replies', 'recovered' => 'recovered', 'worker_errors' => 'worker_errors' ) as $to => $from ) {
			$out['provider'][ $to ] += (int) ( $r['stats'][ $from ] ?? 0 );
		}
	}
	$out['provider']['ms'] = pilot_summary( $out['provider']['ms'] );
	$out['wait']           = array_map( 'pilot_summary', $wait );
	// Memoria y consultas por rol.
	$out['mem'] = array();
	$out['db']  = array();
	$all_us     = array();
	$shapes     = array();
	$notable    = array();
	foreach ( $by as $role => $list ) {
		$out['mem'][ $role ] = array(
			'peak_alloc_mb' => max( array_map( static fn( array $r ): float => (float) ( $r['mem_peak_mb'] ?? 0 ), $list ) ),
			'peak_used_mb'  => max( array_map( static fn( array $r ): float => (float) ( $r['mem_peak_used_mb'] ?? 0 ), $list ) ),
		);
		$us = array();
		$q  = 0;
		$er = 0;
		$dl = 0;
		foreach ( $list as $r ) {
			if ( isset( $r['db'] ) ) {
				foreach ( $r['db']['notable'] ?? array() as $n ) {
					if ( count( $notable ) < 10 ) {
						$notable[] = array( 'role' => $role ) + $n;
					}
				}
				$q  += $r['db']['queries'];
				$er += $r['db']['errors'];
				$dl += $r['db']['deadlocks'];
				foreach ( $r['db']['us'] as $v ) {
					$us[]     = $v;
					$all_us[] = $v;
				}
				foreach ( $r['db']['shapes'] as $shape => $e ) {
					$cur = $shapes[ $shape ] ?? array( 0, 0, 0 );
					$shapes[ $shape ] = array( $cur[0] + $e[0], $cur[1] + $e[1], max( $cur[2], $e[2] ) );
				}
			}
		}
		$out['db'][ $role ] = array( 'queries' => $q, 'errors' => $er, 'deadlocks' => $dl, 'ms' => pilot_summary( array_map( static fn( int $v ): float => $v / 1000, $us ) ) );
	}
	$out['db_notable'] = $notable;
	$out['locks']      = array();
	foreach ( $by as $role => $list ) {
		foreach ( $list as $r ) {
			foreach ( $r['db']['locks'] ?? array() as $kind => $e ) {
				$cur = $out['locks'][ $kind ] ?? array( 'n' => 0, 'total_ms' => 0.0, 'max_ms' => 0.0, 'timeouts' => 0 );
				$out['locks'][ $kind ] = array( 'n' => $cur['n'] + $e[0], 'total_ms' => round( $cur['total_ms'] + $e[1] / 1000, 1 ), 'max_ms' => max( $cur['max_ms'], round( $e[2] / 1000, 1 ) ), 'timeouts' => $cur['timeouts'] + $e[3] );
			}
		}
	}
	$out['db_all'] = pilot_summary( array_map( static fn( int $v ): float => $v / 1000, $all_us ) );
	$out['db_all']['queries'] = count( $all_us );
	uasort( $shapes, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );
	$out['db_top'] = array();
	foreach ( array_slice( $shapes, 0, 6, true ) as $shape => $e ) {
		$out['db_top'][] = array( 'shape' => trim( $shape ), 'n' => $e[0], 'total_ms' => round( $e[1] / 1000, 1 ), 'mean_ms' => round( $e[1] / $e[0] / 1000, 2 ), 'max_ms' => round( $e[2] / 1000, 1 ) );
	}
	$cpu = array();
	foreach ( $results as $r ) {
		if ( isset( $r['cpu_s'] ) ) {
			$cpu[] = (float) $r['cpu_s'];
		}
	}
	$out['cpu_s_total'] = array() === $cpu ? null : round( array_sum( $cpu ), 2 );
	return $out;
}

/** Evalúa las invariantes de una fase. @param array<string,mixed> $agg Agregado. @param array<string,mixed> $phase Fase. @return array{checks:list<array{name:string,ok:bool,detail:string}>,latency:array<string,mixed>} */
function pilot_invariants( mysqli $conn, string $prefix, array $agg, array $phase, bool $fault ): array {
	$checks = array();
	// Integridad: datos que nunca pueden quedar mal, ni bajo estrés. Vivacidad: lo que debe cumplirse con carga normal; con estrés es un hallazgo.
	$integrity = array( 'los avisos repetidos', 'sin duplicados', 'sin respuestas duplicadas', 'un envío por respuesta', 'la caja no vende', 'existencias y asignaciones', 'sin conflictos de versión', 'cada cotización suma' );
	$add       = static function ( string $name, bool $ok, string $detail ) use ( &$checks, $integrity ): void {
		$class = 'liveness';
		foreach ( $integrity as $prefix_name ) {
			if ( str_starts_with( $name, $prefix_name ) ) {
				$class = 'integrity';
			}
		}
		$checks[] = array( 'name' => $name, 'ok' => $ok, 'detail' => $detail, 'class' => $class );
	};
	$ids = array_values( array_unique( $agg['event_ids'] ) );
	$add( 'procesos sin pérdida', array() === $agg['lost'], array() === $agg['lost'] ? 'todos los hijos entregaron resultado' : implode( ' | ', $agg['lost'] ) );
	$events_rows = array();
	$threads     = array();
	foreach ( array_chunk( $ids, 200 ) as $chunk ) {
		$in = "'" . implode( "','", array_map( 'strval', $chunk ) ) . "'";
		$r  = $conn->query( "SELECT id,thread_id,state,received_at FROM `{$prefix}bsc_chat_events` WHERE id IN ({$in})" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_assoc() ) ) {
			$events_rows[ $row['id'] ] = $row;
			if ( null !== $row['thread_id'] ) {
				$threads[ $row['thread_id'] ] = true;
			}
		}
	}
	$add( 'cada aviso confirmado existe y salió de pendiente', count( $events_rows ) === count( $ids ) && 0 === count( array_filter( $events_rows, static fn( array $e ): bool => 'processed' !== $e['state'] ) ), count( $events_rows ) . ' de ' . count( $ids ) . ' avisos únicos, todos procesados' );
	$add( 'los avisos repetidos devolvieron la misma referencia', 0 === (int) $agg['dup_mismatch'], 'discrepancias: ' . $agg['dup_mismatch'] );
	// Mensajes de cliente y de bot por hilo.
	$customer = 0;
	$consec_thread = null;
	$consec_explained = 0;
	$tail_bad = 0;
	$tail_explained = 0;
	$consec   = 0;
	$not_sent = 0;
	$bots     = 0;
	$over     = 0;
	$messages = array();
	foreach ( array_chunk( array_keys( $threads ), 100 ) as $chunk ) {
		$in = "'" . implode( "','", $chunk ) . "'";
		$r  = $conn->query( "SELECT thread_id,sequence_no,author,delivery,created_at,sent_at FROM `{$prefix}bsc_chat_messages` WHERE thread_id IN ({$in}) ORDER BY thread_id,sequence_no" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_assoc() ) ) {
			$messages[ $row['thread_id'] ][] = $row;
		}
	}
	$tail_shapes = array();
	$e2e   = array();
	$sent  = array();
	foreach ( $messages as $thread => $list ) {
		$prev = '';
		$c    = 0;
		$b    = 0;
		$here = 0;
		foreach ( $list as $m ) {
			if ( 'bot' === $m['author'] ) {
				++$b;
				if ( 'bot' === $prev ) {
					++$here;
				}
				if ( 'accepted' !== $m['delivery'] ) {
					++$not_sent;
				}
			} else {
				++$c;
			}
			$prev = $m['author'];
		}
		$customer += $c;
		$bots     += $b;
		$retried   = null;
		// ¿Hubo un reintento en este hilo (trabajo del hilo o ingesta de uno de sus avisos)? Entonces la anomalía tiene causa conocida (H2).
		$had_retry = static function () use ( &$retried, $conn, $prefix, $thread, $events_rows ): bool {
			if ( null === $retried ) {
				$mine = array();
				foreach ( $events_rows as $eid => $e ) {
					if ( $e['thread_id'] === $thread ) {
						$mine[] = $eid;
					}
				}
				$in      = "'" . implode( "','", array_merge( array( $thread ), $mine ) ) . "'";
				$retried = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE attempts>1 AND (thread_id='{$thread}' OR ref_id IN ({$in}))" )->fetch_row()[0] > 0;
			}
			return $retried;
		};
		if ( $here > 0 ) {
			if ( $had_retry() ) {
				$consec_explained += $here;
			} else {
				$consec += $here;
				$consec_thread ??= (string) $thread;
			}
		}
		if ( 'bot' !== $prev ) {
			if ( $had_retry() ) {
				++$tail_explained;
			} else {
				++$tail_bad;
			}
			if ( count( $tail_shapes ) < 3 ) {
				$tail_shapes[] = implode( '', array_map( static fn( array $m ): string => 'bot' === $m['author'] ? 'b' : 'c', $list ) );
			}
		}
		if ( $b > $c ) {
			$had_retry() ? $consec_explained += 1 : ++$over;
		}
	}
	foreach ( $events_rows as $e ) {
		$received = pilot_ts( (string) $e['received_at'] );
		foreach ( $messages[ $e['thread_id'] ] ?? array() as $m ) {
			if ( 'bot' === $m['author'] && pilot_ts( (string) $m['created_at'] ) >= $received ) {
				$e2e[] = ( pilot_ts( (string) $m['created_at'] ) - $received ) * 1000;
				if ( null !== $m['sent_at'] ) {
					$sent[] = ( pilot_ts( (string) $m['sent_at'] ) - $received ) * 1000;
				}
				break;
			}
		}
	}
	$add( 'sin duplicados: un mensaje de cliente por aviso único', $customer === count( $ids ), $customer . ' mensajes de cliente para ' . count( $ids ) . ' avisos únicos' );
	$add( 'sin respuestas perdidas sin causa conocida: cada hilo termina con una respuesta o con un reintento previo (H2)', 0 === $tail_bad, $tail_bad . ' hilos sin contestar y sin reintento previo; ' . $tail_explained . ' con un reintento previo (H2), de ' . count( $messages ) . ' hilos' . ( array() === $tail_shapes ? '' : ' (secuencias c=cliente, b=bot: ' . implode( ', ', $tail_shapes ) . ')' ) );
	$add( 'sin respuestas duplicadas sin causa conocida: ninguna respuesta del bot sigue a otra salvo tras un reintento (H2)', 0 === $consec && 0 === $over, 'seguidas sin reintento: ' . $consec . ', con reintento previo (H2): ' . $consec_explained . ', hilos con más respuestas que preguntas: ' . $over . ( null === $consec_thread ? '' : ' [hilo ' . substr( $consec_thread, 0, 8 ) . ' ' . implode( '', array_map( static fn( array $m ): string => 'bot' === $m['author'] ? 'b' : 'c', $messages[ $consec_thread ] ) ) . '; trabajos: ' . implode( ' ', array_map( static fn( array $j ): string => $j[0] . '/' . $j[1] . '/a' . $j[2] . '/v' . $j[3] . '/' . $j[4], $conn->query( "SELECT kind,state,attempts,version,IFNULL(last_reason,'-') FROM `{$prefix}bsc_chat_jobs` WHERE thread_id='{$consec_thread}' ORDER BY created_at" )->fetch_all() ) ) . ']' ) );
	$add( 'toda respuesta fue entregada', 0 === $not_sent, $bots . ' respuestas, ' . $not_sent . ' sin entregar' );
	$r    = $conn->query( "SELECT state,COUNT(*) FROM `{$prefix}bsc_chat_jobs` GROUP BY state" );
	$jobs = array();
	while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
		$jobs[ (string) $row[0] ] = (int) $row[1];
	}
	$live = ( $jobs['pending'] ?? 0 ) + ( $jobs['leased'] ?? 0 ) + ( $jobs['in_flight'] ?? 0 );
	$bad  = ( $jobs['failed'] ?? 0 ) + ( $jobs['uncertain'] ?? 0 );
	$stuck_known = ! $phase['drained'] && 0 === $live && (int) $phase['leases_expired'] > 0 && (int) $agg['provider']['worker_errors'] > 0;
	$add( 'la cola drena: sin trabajo vivo' . ( $stuck_known ? ' (tras vencer reservas colgadas por errores de escritura, H1)' : '' ), ( $phase['drained'] || $stuck_known ) && 0 === $live, 'vaciada en ' . $phase['drain_s'] . ' s' . ( $phase['leases_expired'] > 0 ? ', con ' . $phase['live_at_limit'] . ' trabajos aún vivos al vencer el plazo y ' . $phase['leases_expired'] . ' reservas vencidas a mano' : '' ) . '; estados: ' . json_encode( $jobs ) );
	$add( 'ningún trabajo falló ni quedó incierto', 0 === $bad, 'fallidos/inciertos: ' . $bad );
	$sends = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind='message.send' AND state='done'" )->fetch_row()[0];
	$add( 'un envío por respuesta (sin envíos dobles)', $sends === (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages` WHERE author='bot'" )->fetch_row()[0], $sends . ' envíos hechos' );
	if ( (int) $phase['spec']['checkouts'] > 0 ) {
		$hot_left = (int) $conn->query( "SELECT qty FROM `{$prefix}pilot_stock` WHERE product_id=" . PILOT_HOT_ID )->fetch_row()[0];
		$hot_rows = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}pilot_alloc` WHERE product_id=" . PILOT_HOT_ID )->fetch_row()[0];
		$neg      = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}pilot_stock` WHERE qty<0" )->fetch_row()[0];
		$cold_gap = (int) $conn->query( "SELECT COALESCE(SUM(" . PILOT_COLD_UNITS . "-qty),0) FROM `{$prefix}pilot_stock` WHERE product_id<>" . PILOT_HOT_ID )->fetch_row()[0];
		$cold_row = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}pilot_alloc` WHERE product_id<>" . PILOT_HOT_ID )->fetch_row()[0];
		$expected = min( PILOT_HOT_UNITS, (int) $agg['hot_attempts'] );
		$add( 'la caja no vende de más ni de menos la unidad escasa', 0 === $neg && PILOT_HOT_UNITS - $hot_left === $hot_rows && $hot_rows === $expected && (int) $agg['hot_reserved'] === $expected, "reservadas {$agg['hot_reserved']}, asignaciones {$hot_rows}, quedan {$hot_left} de " . PILOT_HOT_UNITS . ", esperadas {$expected}" );
		$add( 'existencias y asignaciones coinciden en el resto de productos', $cold_gap === $cold_row, "descontadas {$cold_gap}, asignaciones {$cold_row}" );
		$add( 'sin conflictos de versión ni dobles descuentos en la caja', 0 === (int) $agg['checkout_count']['conflict'], 'conflictos ' . $agg['checkout_count']['conflict'] . ' (aparte, y sin romper datos: cotizaciones fallidas ' . $agg['checkout_count']['quote_errors'] . ', reintentos tras abrazo mortal ' . $agg['checkout_count']['quote_retries'] . ')' );
		$skew = (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_carts` c WHERE c.subtotal_cents<>(SELECT COALESCE(SUM(l.total_cents),0) FROM `{$prefix}bsc_chat_lines` l WHERE l.cart_id=c.id)" )->fetch_row()[0];
		$add( 'cada cotización suma lo que dicen sus líneas', 0 === $skew, 'cotizaciones descuadradas: ' . $skew );
	}
	$add( 'la bandeja de las asesoras no falló', 0 === (int) $agg['panel_errors'], 'errores de lectura: ' . $agg['panel_errors'] );
	if ( $fault ) {
		$k = $phase['killed'];
		$add( 'el ensayo de caída del trabajador se ejecutó', is_array( $k ), is_array( $k ) ? 'trabajo ' . substr( $k['job'], 0, 8 ) . ' a los ' . $k['at'] . ' s' : 'no se logró matar a un trabajador a mitad de un turno' );
		if ( is_array( $k ) ) {
			$row = $conn->query( "SELECT state,attempts FROM `{$prefix}bsc_chat_jobs` WHERE id='{$k['job']}'" )->fetch_row();
			$add( 'el trabajo del trabajador caído se recuperó y se completó', is_array( $row ) && in_array( $row[0], array( 'done', 'cancelled' ), true ) && (int) $row[1] >= 2, 'estado ' . ( $row[0] ?? '?' ) . ', intentos ' . ( $row[1] ?? '?' ) );
		}
		$add( 'la caída del proveedor se observó y se absorbió', (int) $agg['provider']['failures'] > 0, 'fallos del proveedor simulado: ' . $agg['provider']['failures'] );
	}
	$notes = array();
	if ( $tail_explained > 0 ) {
		$notes[] = "H2: {$tail_explained} hilos terminaron con un mensaje de cliente sin contestar tras un reintento del turno o de la ingesta";
	}
	if ( $consec_explained > 0 ) {
		$notes[] = "H2: {$consec_explained} respuestas del bot siguieron a otra respuesta tras un reintento del turno (la versión del trabajo coincidió por azar con la del hilo)";
	}
	if ( $stuck_known ) {
		$notes[] = 'H1: ' . $phase['live_at_limit'] . ' trabajos quedaron reservados por un error de escritura de la cola y solo la recuperación los liberó';
	}
	return array( 'notes' => $notes, 'checks' => $checks, 'latency' => array( 'lost_after_retry' => $tail_explained, 'reply' => pilot_summary( $e2e ), 'delivered' => pilot_summary( $sent ), 'threads' => count( $messages ), 'customer_messages' => $customer, 'bot_messages' => $bots ) );
}

// ------------------------------------------------------------------ respaldo y restauración

/** Huella de cada tabla: filas, suma de hashes de fila y sumas de dominio. @return array<string,array<string,string>> */
function pilot_fingerprint( mysqli $conn, string $prefix ): array {
	$out = array();
	foreach ( pilot_tables( $conn, $prefix ) as $table ) {
		$cols = array();
		$r    = $conn->query( "SELECT COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$table}' ORDER BY ORDINAL_POSITION" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
			$col    = '`' . $row[0] . '`';
			$cols[] = in_array( $row[1], array( 'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob' ), true )
				? "IFNULL(HEX({$col}),'~')"
				: "IFNULL(CONVERT(CAST({$col} AS CHAR) USING utf8mb4),'~')";
		}
		$short = substr( $table, strlen( $prefix ) );
		$extra = match ( $short ) {
			'bsc_chat_messages' => ',SUM(sequence_no),SUM(delivery=\'accepted\')',
			'bsc_chat_carts'    => ',SUM(subtotal_cents),SUM(version)',
			'bsc_chat_lines'    => ',SUM(total_cents),SUM(quantity)',
			'bsc_chat_threads'  => ',SUM(version),SUM(sequence_no)',
			'pilot_stock'       => ',SUM(qty),0',
			default             => ',0,0',
		};
		$q   = $conn->query( "SELECT COUNT(*),COALESCE(SUM(CRC32(CONCAT_WS('|'," . implode( ',', $cols ) . '))),0)' . $extra . " FROM `{$table}`" );
		pilot_check( $q instanceof mysqli_result, 'fingerprint ' . $table . ': ' . $conn->error );
		$row = $q->fetch_row();
		$cs  = $conn->query( "CHECKSUM TABLE `{$table}`" );
		$crow = $cs instanceof mysqli_result ? $cs->fetch_row() : array( '', 'n/d' );
		$jobs = '';
		if ( 'bsc_chat_jobs' === $short ) {
			$g = $conn->query( "SELECT GROUP_CONCAT(CONCAT(kind,':',state,':',c) ORDER BY kind,state) FROM (SELECT kind,state,COUNT(*) c FROM `{$table}` GROUP BY kind,state) x" );
			$jobs = (string) $g->fetch_row()[0];
		}
		$out[ $short ] = array( 'rows' => (string) $row[0], 'rowhash' => (string) $row[1], 'sum_a' => (string) $row[2], 'sum_b' => (string) $row[3], 'checksum' => (string) $crow[1], 'states' => $jobs );
	}
	return $out;
}

/** Ejecuta un comando dentro del contenedor. @param list<string> $args Argumentos tras `docker exec`. @return array{code:int,out:string,err:string} */
function pilot_docker( array $args, array $env ): array {
	$pipes = array();
	$proc  = proc_open( array_merge( array( 'docker', 'exec', '-e', 'MYSQL_PWD', PILOT_CONTAINER ), $args ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, array_merge( getenv(), array( 'MYSQL_PWD' => $env['pass'], 'MSYS_NO_PATHCONV' => '1' ) ) );
	pilot_check( is_resource( $proc ), 'No se pudo ejecutar docker.' );
	$out = (string) stream_get_contents( $pipes[1] );
	$err = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( 'code' => proc_close( $proc ), 'out' => $out, 'err' => $err );
}

/**
 * Respaldo con `mysqldump`, daño, restauración y comparación. Solo sobre el contenedor desechable y tablas con el prefijo del ensayo.
 *
 * @param array{user:string,pass:string,name:string,port:int} $env Entorno.
 * @return array<string,mixed>
 */
function pilot_restore( mysqli $conn, array $env, string $prefix ): array {
	$ports = pilot_docker_cmd( array( 'docker', 'port', PILOT_CONTAINER, '3306' ) );
	pilot_check( str_contains( $ports, '127.0.0.1:' . $env['port'] ), 'El contenedor ' . PILOT_CONTAINER . ' no es el servidor de la prueba (' . trim( $ports ) . ').' );
	$tables = pilot_tables( $conn, $prefix );
	pilot_check( count( $tables ) >= 10, 'Faltan tablas del ensayo.' );
	foreach ( $tables as $t ) {
		pilot_check( 1 === preg_match( '/^p[0-9a-f]{10}_[a-z_]+$/D', $t ), 'Nombre de tabla inesperado.' );
	}
	$before = pilot_fingerprint( $conn, $prefix );
	$file   = '/tmp/qa04-' . $prefix . substr( bin2hex( random_bytes( 3 ) ), 0, 6 ) . '.sql';
	$t0     = microtime( true );
	$dump   = pilot_docker( array( 'sh', '-c', 'mysqldump -u' . $env['user'] . ' --single-transaction --no-tablespaces --skip-comments ' . $env['name'] . ' ' . implode( ' ', $tables ) . ' > ' . $file ), $env );
	$dump_s = microtime( true ) - $t0;
	pilot_check( 0 === $dump['code'], 'mysqldump falló: ' . trim( preg_replace( '/MYSQL_PWD\S*/', '', $dump['err'] ) ?? '' ) );
	$size = pilot_docker( array( 'sh', '-c', 'wc -c < ' . $file ), $env );
	$head = pilot_docker( array( 'sh', '-c', 'grep -c "^INSERT INTO" ' . $file ), $env );
	// Daño: lo que un error humano o un fallo dejaría mal.
	$conn->query( "TRUNCATE TABLE `{$prefix}bsc_chat_messages`" );
	$conn->query( "DELETE FROM `{$prefix}bsc_chat_jobs` WHERE MOD(CRC32(id),2)=0" );
	$conn->query( "UPDATE `{$prefix}bsc_chat_carts` SET subtotal_cents=0" );
	$conn->query( "DROP TABLE `{$prefix}pilot_stock`" );
	$damaged = pilot_fingerprint( $conn, $prefix );
	$differs = array();
	foreach ( $before as $table => $fp ) {
		if ( ! isset( $damaged[ $table ] ) || $damaged[ $table ] !== $fp ) {
			$differs[] = $table;
		}
	}
	$t1      = microtime( true );
	$restore = pilot_docker( array( 'sh', '-c', 'mysql -u' . $env['user'] . ' ' . $env['name'] . ' < ' . $file ), $env );
	$restore_s = microtime( true ) - $t1;
	pilot_docker( array( 'rm', '-f', $file ), $env );
	pilot_check( 0 === $restore['code'], 'mysql (restauración) falló: ' . trim( preg_replace( '/MYSQL_PWD\S*/', '', $restore['err'] ) ?? '' ) );
	if ( 'bad_restore' === getenv( 'QA04_PROBE' ) ) {
		// Prueba de sensibilidad: una fila alterada después de restaurar debe detectarse.
		$conn->query( "UPDATE `{$prefix}bsc_chat_threads` SET sequence_no=sequence_no+1 LIMIT 1" );
	}
	$after = pilot_fingerprint( $conn, $prefix );
	$same  = array();
	$diff  = array();
	foreach ( $before as $table => $fp ) {
		if ( isset( $after[ $table ] ) && $after[ $table ] === $fp ) {
			$same[] = $table;
		} else {
			$diff[] = $table;
		}
	}
	// La copia restaurada se puede usar: las asesoras leen y descifran los hilos.
	$stack  = pilot_stack( $conn, $prefix );
	$rows   = $stack['reader']->threads( 1, 1 );
	$read   = 0;
	$per    = array();
	// Los hilos de la caja no tienen mensajes visibles: se leen hasta 15 hilos que sí los tengan (la lista no está ordenada).
	foreach ( $rows as $row ) {
		$n = count( $stack['reader']->messages( 1, $row['thread']->id, null, 20, false ) );
		if ( $n > 0 ) {
			$read += $n;
			$per[] = $n;
		}
		if ( count( $per ) >= 15 ) {
			break;
		}
	}
	return array(
		'tables'           => count( $tables ),
		'dump_bytes'       => (int) trim( $size['out'] ),
		'dump_inserts'     => (int) trim( $head['out'] ),
		'dump_s'           => round( $dump_s, 2 ),
		'restore_s'        => round( $restore_s, 2 ),
		'damaged_tables'   => $differs,
		'identical_tables' => count( $same ),
		'different_tables' => $diff,
		'rows_before'      => array_map( static fn( array $f ): string => $f['rows'], $before ),
		'rows_after'       => array_map( static fn( array $f ): string => $f['rows'], $after ),
		'sums_before'      => array( 'mensajes' => $before['bsc_chat_messages']['sum_a'], 'subtotales' => $before['bsc_chat_carts']['sum_a'], 'existencias' => $before['pilot_stock']['sum_a'], 'trabajos' => $before['bsc_chat_jobs']['states'] ),
		'sums_after'       => array( 'mensajes' => $after['bsc_chat_messages']['sum_a'] ?? '', 'subtotales' => $after['bsc_chat_carts']['sum_a'] ?? '', 'existencias' => $after['pilot_stock']['sum_a'] ?? '', 'trabajos' => $after['bsc_chat_jobs']['states'] ?? '' ),
		'checksum_equal'   => count( array_filter( $before, static fn( array $f, string $t ): bool => isset( $after[ $t ] ) && $after[ $t ]['checksum'] === $f['checksum'], ARRAY_FILTER_USE_BOTH ) ),
		'readable_threads' => count( $rows ),
		'readable_messages' => $read,
		'readable_per_thread' => $per,
	);
}

/** Salida de un comando simple. @param list<string> $argv Comando. */
function pilot_docker_cmd( array $argv ): string {
	$pipes = array();
	$proc  = proc_open( $argv, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $proc ) ) {
		return '';
	}
	$out = (string) stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $proc );
	return $out;
}

// ------------------------------------------------------------------ informe

/** Texto legible de un resumen. @param array<string,mixed> $s Resumen. */
function pilot_line( array $s ): string {
	return null === $s['p50'] ? 'sin muestras' : sprintf( 'n=%d  p50=%.1f ms  p95=%.1f ms  máx=%.1f ms', $s['n'], $s['p50'], $s['p95'], $s['max'] );
}

/** Convierte "123.4MiB" en megabytes. @param string $text Texto de docker stats. */
function pilot_mib( string $text ): string {
	return trim( explode( '/', $text )[0] );
}

/** Orquesta el ensayo completo. @param array<string,mixed> $o Opciones. @return int Código de salida. */
function pilot_main( array $o ): int {
	global $root;
	$t_start = microtime( true );
	$env     = pilot_env();
	$conn    = pilot_connect( $env );
	$prefix  = 'p' . bin2hex( random_bytes( 5 ) ) . '_';
	$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bsc-chat-qa04-' . $prefix;
	@mkdir( $scratch, 0777, true );
	$short   = 'short' === $o['profile'];
	$say     = static function ( string $line ) use ( $o ): void {
		if ( empty( $o['quiet'] ) ) {
			echo $line . "\n";
		}
	};
	$report   = array( 'profile' => $o['profile'], 'prefix' => $prefix, 'params' => array_diff_key( $o, array( 'json' => 1 ) ) );
	$failures = array();
	$findings = array();
	$owned    = false;
	/** Registra las comprobaciones de una fase. En una fase de estrés solo la integridad es obligatoria. */
	$judge    = static function ( string $label, array $checks, bool $stress ) use ( &$failures, &$findings ): void {
		foreach ( $checks as $c ) {
			if ( $c['ok'] ) {
				continue;
			}
			$line = $label . ': ' . $c['name'] . ' — ' . $c['detail'];
			if ( $stress && 'liveness' === $c['class'] ) {
				$findings[] = $line;
			} else {
				$failures[] = $line;
			}
		}
	};
	/** Síntomas conocidos de los defectos abiertos, medidos en una fase. */
	$symptoms = static function ( string $label, array $agg, array $inv ) use ( &$findings ): void {
		foreach ( $inv['notes'] as $n ) {
			$findings[] = $label . ': ' . $n;
		}
		$to = (int) ( $agg['locks']['changes']['timeouts'] ?? 0 );
		if ( $to > 0 ) {
			$findings[] = $label . ': H1: ' . $to . ' esperas del bloqueo de cambios del equipo agotaron los 3 s (máx. ' . $agg['locks']['changes']['max_ms'] . ' ms; acumulado ' . $agg['locks']['changes']['total_ms'] . ' ms)';
		}
		$dead = (int) ( $agg['checkout_count']['quote_retries'] ?? 0 );
		if ( $dead > 0 ) {
			$findings[] = $label . ': H3: ' . $dead . ' cotizaciones nuevas chocaron con otra en un abrazo mortal de MySQL (se reintentaron)';
		}
		$fails = (int) ( $agg['checkout_count']['quote_errors'] ?? 0 );
		if ( $fails > 0 ) {
			$findings[] = $label . ': H1: ' . $fails . ' cotizaciones fallaron (' . json_encode( array_filter( $agg['why'], static fn( string $k ): bool => str_starts_with( $k, 'cotización' ), ARRAY_FILTER_USE_KEY ) ) . ')';
		}
	};
	try {
		pilot_check( '0' === (string) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$owned = true;
		pilot_install( $conn, $prefix, $root );
		$report['env'] = array(
			'php'         => PHP_VERSION . ' ' . PHP_OS_FAMILY . ' (' . php_uname( 'r' ) . ')',
			'mysql'       => (string) $conn->query( 'SELECT VERSION()' )->fetch_row()[0],
			'mysql_where' => 'Docker (' . PILOT_CONTAINER . '), 127.0.0.1:' . $env['port'] . ', datos en tmpfs',
			'cpus'        => (string) ( getenv( 'NUMBER_OF_PROCESSORS' ) ?: 'n/d' ),
		);
		$base = array(
			'prefix' => $prefix, 'chats' => $o['chats'], 'panels' => $o['panels'], 'workers' => $o['workers'], 'checkouts' => $o['checkouts'],
			'provider_ms' => $o['provider_ms'], 'think_min_ms' => $o['think_min'], 'think_max_ms' => $o['think_max'], 'drain_max' => $o['drain_max'],
			'fault' => null, 'docker' => ! $short, 'no_revise' => ! empty( $o['no_revise'] ),
		);
		$reps = array();
		for ( $rep = 1; $rep <= (int) $o['reps']; ++$rep ) {
			$say( "== Repetición {$rep} de {$o['reps']}" );
			// Línea base: solo la caja, sin chats ni paneles.
			$phase_b = pilot_phase( $conn, array_merge( $base, array( 'tag' => 'r' . $rep . 'b', 'seconds' => $o['base_seconds'], 'chats' => 0, 'panels' => 0, 'workers' => 0, 'docker' => false ) ), $scratch );
			$agg_b   = pilot_aggregate( $phase_b['results'] );
			$inv_b   = pilot_invariants( $conn, $prefix, $agg_b, $phase_b, false );
			$say( '  línea base  caja ' . pilot_line( $agg_b['checkout'] ) );
			$phase_l = pilot_phase( $conn, array_merge( $base, array( 'tag' => 'r' . $rep . 'l', 'seconds' => $o['seconds'] ) ), $scratch );
			$agg_l   = pilot_aggregate( $phase_l['results'] );
			$inv_l   = pilot_invariants( $conn, $prefix, $agg_l, $phase_l, false );
			$say( '  con carga   acuse ' . pilot_line( $agg_l['ack'] ) );
			$say( '              caja  ' . pilot_line( $agg_l['checkout'] ) );
			$say( '              edad máx. de la cola ' . round( max( array( 0.0 ) + $phase_l['ages'] ), 2 ) . ' s, vaciada en ' . $phase_l['drain_s'] . ' s' );
			$base_p95 = (float) $agg_b['checkout']['p95'];
			$load_p95 = (float) $agg_l['checkout']['p95'];
			$reps[]   = array(
				'base' => $agg_b + array( 'invariants' => $inv_b, 'status' => $phase_b['status'], 'drain_s' => $phase_b['drain_s'], 'wall_s' => $phase_b['wall_s'] ),
				'load' => $agg_l + array( 'invariants' => $inv_l, 'status' => $phase_l['status'], 'wall_s' => $phase_l['wall_s'], 'ages_max' => round( max( array( 0.0 ) + $phase_l['ages'] ), 2 ), 'ages_p95' => round( (float) pilot_pct( $phase_l['ages'], 0.95 ), 2 ), 'drain_s' => $phase_l['drain_s'], 'retried_total' => $phase_l['retried_total'], 'leases_expired' => $phase_l['leases_expired'], 'docker' => $phase_l['docker'], 'threads_connected_end' => $phase_l['threads_connected_end'] ),
				'degradation_p95_pct' => $base_p95 > 0 ? round( ( $load_p95 - $base_p95 ) / $base_p95 * 100, 1 ) : null,
				'degradation_p95_ms'  => round( $load_p95 - $base_p95, 2 ),
			);
			$judge( 'rep' . $rep . ' línea base', $inv_b['checks'], false );
			$judge( 'rep' . $rep . ' carga', $inv_l['checks'], false );
			$symptoms( 'rep' . $rep . ' carga', $agg_l, $inv_l );
		}
		$report['reps'] = $reps;
		// Estrés: más mensajes por segundo y más trabajadores. Solo la integridad es obligatoria; lo demás es un hallazgo.
		if ( ! empty( $o['stress'] ) ) {
			$say( '== Estrés (sin objetivo: busca el límite)' );
			$phase_s = pilot_phase( $conn, array_merge( $base, array( 'tag' => 'str', 'seconds' => $o['stress_seconds'], 'workers' => $o['stress_workers'], 'think_min_ms' => $o['stress_think_min'], 'think_max_ms' => $o['stress_think_max'], 'docker' => true ) ), $scratch );
			$agg_s   = pilot_aggregate( $phase_s['results'] );
			$inv_s   = pilot_invariants( $conn, $prefix, $agg_s, $phase_s, false );
			$report['stress'] = $agg_s + array( 'invariants' => $inv_s, 'status' => $phase_s['status'], 'ages_max' => round( max( array( 0.0 ) + $phase_s['ages'] ), 2 ), 'drain_s' => $phase_s['drain_s'], 'retried_total' => $phase_s['retried_total'], 'leases_expired' => $phase_s['leases_expired'], 'live_at_limit' => $phase_s['live_at_limit'], 'docker' => $phase_s['docker'] );
			$say( '  acuse ' . pilot_line( $agg_s['ack'] ) . ' (con intentos fallidos: ' . pilot_line( $agg_s['ack_all'] ) . ')' );
			$say( '  caja  ' . pilot_line( $agg_s['checkout'] ) );
			$judge( 'estrés', $inv_s['checks'], true );
			$symptoms( 'estrés', $agg_s, $inv_s );
		}
		// Fallos: caída del proveedor y de un trabajador.
		$say( '== Ensayo de fallos (proveedor caído y trabajador terminado)' );
		$fs      = (float) $o['fault_seconds'];
		$phase_f = pilot_phase(
			$conn,
			array_merge( $base, array( 'tag' => 'flt', 'seconds' => $fs, 'chats' => min( 6, (int) $o['chats'] ), 'panels' => 1, 'checkouts' => 0, 'workers' => max( 3, (int) $o['workers'] ), 'docker' => false, 'think_min_ms' => 600, 'think_max_ms' => 1600, 'fault' => array( 'outage_from' => $fs * 0.2, 'outage_to' => $fs * 0.5, 'kill_at' => $fs * 0.6 ) ) ),
			$scratch
		);
		$agg_f   = pilot_aggregate( $phase_f['results'] );
		$inv_f   = pilot_invariants( $conn, $prefix, $agg_f, $phase_f, true );
		$report['fault'] = $agg_f + array( 'invariants' => $inv_f, 'wall_s' => $phase_f['wall_s'], 'events' => $phase_f['events'], 'killed' => $phase_f['killed'], 'drain_s' => $phase_f['drain_s'], 'retried_total' => $phase_f['retried_total'], 'leases_expired' => $phase_f['leases_expired'], 'ages_max' => round( max( array( 0.0 ) + $phase_f['ages'] ), 2 ) );
		$judge( 'fallos', $inv_f['checks'], false );
		$symptoms( 'fallos', $agg_f, $inv_f );
		foreach ( $phase_f['events'] as $e ) {
			$say( '  ' . $e['t'] . ' s  ' . $e['event'] );
		}
		$say( '  respuesta con las caídas: ' . pilot_line( $inv_f['latency']['reply'] ) . ', vaciada en ' . $phase_f['drain_s'] . ' s' );
		// Sonda determinista del defecto H2: una sola clienta, el proveedor caído en el primer intento y recuperado después.
		$say( '== Sonda H2 (un turno reintentado, ¿responde?)' );
		$phase_h = pilot_phase( $conn, array_merge( $base, array( 'tag' => 'h2', 'seconds' => 3, 'chats' => 1, 'panels' => 0, 'checkouts' => 0, 'workers' => 1, 'docker' => false, 'max_messages' => 1, 'drain_max' => 10, 'fault' => array( 'outage_from' => 0, 'outage_to' => 1.2, 'kill_at' => 999 ) ) ), $scratch );
		$agg_h   = pilot_aggregate( $phase_h['results'] );
		$inv_h   = pilot_invariants( $conn, $prefix, $agg_h, $phase_h, false );
		$report['h2_probe'] = array( 'wall_s' => $phase_h['wall_s'], 'messages' => $agg_h['sent'], 'replies' => $inv_h['latency']['bot_messages'], 'provider_failures' => $agg_h['provider']['failures'], 'reproduced' => 1 === (int) $agg_h['sent'] && 0 === (int) $inv_h['latency']['bot_messages'] && (int) $agg_h['provider']['failures'] > 0 );
		foreach ( $inv_h['checks'] as $c ) {
			if ( 'integrity' === $c['class'] && ! $c['ok'] ) {
				$failures[] = 'sonda H2: ' . $c['name'] . ' — ' . $c['detail'];
			}
		}
		$say( '  mensajes ' . $agg_h['sent'] . ', fallos del proveedor ' . $agg_h['provider']['failures'] . ', respuestas ' . $inv_h['latency']['bot_messages'] . ( $report['h2_probe']['reproduced'] ? ' → el turno reintentado NO respondió (H2 reproducido)' : ' → respondió' ) );
		if ( $report['h2_probe']['reproduced'] ) {
			$findings[] = 'sonda: H2 reproducido de forma determinista: el turno reintentado tras la caída del proveedor se descartó sin responder';
		}
		// Respaldo y restauración.
		$say( '== Respaldo y restauración' );
		$restore = pilot_restore( $conn, $env, $prefix );
		$restore['ok'] = 0 === count( $restore['different_tables'] ) && count( $restore['damaged_tables'] ) >= 3 && $restore['identical_tables'] === $restore['tables'] && $restore['readable_messages'] > 0;
		$report['restore'] = $restore;
		if ( ! $restore['ok'] ) {
			$failures[] = 'restauración: tablas distintas ' . implode( ',', $restore['different_tables'] ) . ', dañadas antes ' . count( $restore['damaged_tables'] );
		}
		$say( sprintf( '  %d tablas, respaldo %.1f KB en %.1f s, restauración en %.1f s, idénticas %d de %d (dañadas antes: %s)', $restore['tables'], $restore['dump_bytes'] / 1024, $restore['dump_s'], $restore['restore_s'], $restore['identical_tables'], $restore['tables'], implode( ',', array_map( static fn( string $t ): string => str_replace( 'bsc_chat_', '', $t ), $restore['damaged_tables'] ) ) ) );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'QA04 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
		$report['error'] = $e->getMessage();
		$failures[]      = 'excepción: ' . $e->getMessage();
	} finally {
		$dropped = 0;
		if ( $owned && empty( $o['keep'] ) ) {
			foreach ( pilot_tables( $conn, $prefix ) as $t ) {
				$conn->query( "DROP TABLE `{$t}`" );
				++$dropped;
			}
			$left = count( pilot_tables( $conn, $prefix ) );
			$report['residue_tables'] = $left;
			if ( 0 !== $left ) {
				$failures[] = "quedaron {$left} tablas con el prefijo";
			} else {
				$say( "QA04 sin residuos: ninguna tabla con el prefijo {$prefix} ({$dropped} borradas)." );
			}
		}
		pilot_rmdir( $scratch );
	}
	$report['elapsed_s'] = round( microtime( true ) - $t_start, 1 );
	$report['failures']  = $failures;
	$report['findings']  = $findings;
	$report['ok']        = array() === $failures;
	foreach ( $failures as $line ) {
		$say( '  FALLA: ' . $line );
	}
	foreach ( $findings as $line ) {
		$say( '  HALLAZGO: ' . $line );
	}
	if ( ! empty( $o['json'] ) ) {
		file_put_contents( (string) $o['json'], json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}
	echo 'RESULT_JSON ' . json_encode( pilot_slim( $report ) ) . "\n";
	echo $report['ok'] ? "QA04 OK\n" : "QA04 FALLÓ\n";
	return $report['ok'] ? 0 : 1;
}

/** Versión compacta para el runner: sin muestras crudas ni identificadores. @param array<string,mixed> $r Informe. @return array<string,mixed> */
function pilot_slim( array $r ): array {
	$strip = static function ( array $a ): array {
		unset( $a['event_ids'] );
		return $a;
	};
	if ( isset( $r['reps'] ) ) {
		foreach ( $r['reps'] as $i => $rep ) {
			$r['reps'][ $i ]['base'] = $strip( $rep['base'] );
			$r['reps'][ $i ]['load'] = $strip( $rep['load'] );
		}
	}
	foreach ( array( 'fault', 'stress' ) as $k ) {
		if ( isset( $r[ $k ] ) ) {
			$r[ $k ] = $strip( $r[ $k ] );
		}
	}
	return $r;
}

/** Borra una carpeta temporal. @param string $dir Carpeta. */
function pilot_rmdir( string $dir ): void {
	if ( ! is_dir( $dir ) || ! str_contains( $dir, 'bsc-chat-qa04-' ) ) {
		return;
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $f ) {
		$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
	}
	@rmdir( $dir );
}

// ------------------------------------------------------------------ arranque

$opts = array();
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( preg_match( '/^--([a-z-]+)(?:=(.*))?$/Ds', $arg, $m ) ) {
		$opts[ $m[1] ] = $m[2] ?? '1';
	}
}
if ( isset( $opts['child'] ) ) {
	try {
		exit( pilot_child_main( $opts ) );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'hijo ' . $opts['child'] . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
		exit( 1 );
	}
}
$profile  = 'short' === ( $opts['profile'] ?? 'full' ) ? 'short' : 'full';
$defaults = 'short' === $profile
	? array( 'chats' => 10, 'panels' => 2, 'workers' => 3, 'checkouts' => 2, 'seconds' => 6, 'base-seconds' => 2, 'reps' => 1, 'provider-ms' => 300, 'think-min' => 1500, 'think-max' => 3500, 'drain-max' => 6, 'fault-seconds' => 5, 'stress' => 0, 'stress-seconds' => 8, 'stress-workers' => 6, 'stress-think-min' => 600, 'stress-think-max' => 1600 )
	: array( 'chats' => 10, 'panels' => 2, 'workers' => 3, 'checkouts' => 2, 'seconds' => 15, 'base-seconds' => 5, 'reps' => 3, 'provider-ms' => 800, 'think-min' => 2000, 'think-max' => 6000, 'drain-max' => 15, 'fault-seconds' => 12, 'stress' => 1, 'stress-seconds' => 12, 'stress-workers' => 6, 'stress-think-min' => 600, 'stress-think-max' => 1600 );
$get = static fn( string $k ): int|float => is_numeric( $opts[ $k ] ?? null ) ? $opts[ $k ] + 0 : $defaults[ $k ];
exit(
	pilot_main(
		array(
			'profile'       => $profile,
			'chats'         => max( 1, (int) $get( 'chats' ) ),
			'panels'        => max( 0, (int) $get( 'panels' ) ),
			'workers'       => max( 1, (int) $get( 'workers' ) ),
			'checkouts'     => max( 0, (int) $get( 'checkouts' ) ),
			'seconds'       => max( 3, (float) $get( 'seconds' ) ),
			'base_seconds'  => max( 2, (float) $get( 'base-seconds' ) ),
			'reps'          => max( 1, (int) $get( 'reps' ) ),
			'provider_ms'   => max( 0, (int) $get( 'provider-ms' ) ),
			'think_min'     => (int) $get( 'think-min' ),
			'think_max'     => max( (int) $get( 'think-min' ), (int) $get( 'think-max' ) ),
			'drain_max'     => (float) $get( 'drain-max' ),
			'fault_seconds' => max( 5, (float) $get( 'fault-seconds' ) ),
			'stress'        => (int) $get( 'stress' ) > 0,
			'stress_seconds' => max( 4, (float) $get( 'stress-seconds' ) ),
			'stress_workers' => max( 1, (int) $get( 'stress-workers' ) ),
			'stress_think_min' => (int) $get( 'stress-think-min' ),
			'stress_think_max' => (int) $get( 'stress-think-max' ),
			'json'          => $opts['json'] ?? '',
			'keep'          => isset( $opts['keep'] ),
			'no_revise'     => isset( $opts['no-revise'] ),
			'quiet'         => isset( $opts['quiet'] ),
		)
	)
);
