<?php
/**
 * Auditoría y privacidad desde la interfaz (ADM13): lista con filtros, exportación que caduca y borrado con doble
 * confirmación, sobre MySQL desechable. La exportación y el borrado de verdad son los de OPS02 (`Retention`).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\AuditQueries;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Ports\AuditStore as AuditPort;
use BSC\Chat\Ports\PrivacyStore;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie de wpdb sobre una conexión MySQL real. */
class ADM13Connection {
	/** @var string */
	public string $last_error = '';

	/**
	 * Guarda la conexión.
	 *
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/**
	 * Sustituye marcadores como lo hace wpdb.
	 *
	 * @param string     $sql Plantilla.
	 * @param string|int ...$args Valores.
	 */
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

	/**
	 * Ejecuta una sentencia.
	 *
	 * @param string $sql Consulta.
	 */
	public function query( string $sql ): int|bool {
		$result           = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $result;
	}

	/**
	 * Lee filas asociativas.
	 *
	 * @param string $sql Consulta.
	 * @param string $format Formato.
	 * @return list<array<string,mixed>>
	 */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$result           = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	/**
	 * Lee una fila.
	 *
	 * @param string $sql Consulta.
	 * @param string $format Formato.
	 * @return array<string,mixed>|null
	 */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/**
	 * Lee un escalar.
	 *
	 * @param string $sql Consulta.
	 */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( ADM13Connection::class, 'wpdb' );

/**
 * Comprueba una condición.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición.
 * @throws RuntimeException Si falla.
 */
function adm13_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ADM13: ' . $message );
	}
}

/**
 * Compara dos valores.
 *
 * @param mixed  $actual Obtenido.
 * @param mixed  $expected Esperado.
 * @param string $message Condición.
 * @throws RuntimeException Si difieren.
 */
function adm13_same( mixed $actual, mixed $expected, string $message ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( 'ADM13: ' . $message . ' | obtenido ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ' | esperado ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) );
	}
}

/**
 * Motivo con que termina una operación.
 *
 * @param callable $call Operación.
 */
function adm13_outcome( callable $call ): string {
	try {
		$call();
		return 'ok';
	} catch ( OperationRejected $error ) {
		return $error->reason;
	} catch ( RuntimeException $error ) {
		return 'runtime:' . $error->getMessage();
	}
}

/** Almacén de privacidad con 75 filas de una titular y un registro de lo que se le pidió. */
final class ADM13Store implements PrivacyStore {
	/** @var list<array{id:string,label:string,value:string}> */
	public array $rows = array();

	/** @var int Lecturas de exportación. */
	public int $reads = 0;

	/** @var int Llamadas a erase. */
	public int $erases = 0;

	/** @var callable|null Se ejecuta al inicio de cada lectura y borrado, para mirar la auditoría desde otra conexión. */
	public $probe = null;

	/** @var list<array{id:string,label:string,value:string}> Otra clienta, con tres filas. */
	public array $other = array();

	/** @var int Si es mayor que cero, la titular tiene esa cantidad de filas generadas al vuelo. */
	public int $big = 0;

	/** @var bool Si erase debe fallar. */
	public bool $fail = false;

	/** @var int Identidades que declara cada lote de borrado (se consume uno por llamada). */
	public array $batches = array( 1 );

	public function __construct() {
		$this->reset();
	}

	/** Restablece las filas. */
	public function reset(): void {
		$this->rows = array();
		for ( $i = 0; $i < 75; ++$i ) {
			$this->rows[] = array(
				'id'    => ( $i < 70 ? 'm' : 'routine-i' ) . str_pad( (string) $i, 3, '0', STR_PAD_LEFT ),
				'label' => $i < 70 ? 'Mensaje' : 'Rutina y preferencias declaradas',
				'value' => 'Dato ficticio ' . $i,
			);
		}
		$this->other = array();
		for ( $i = 0; $i < 3; ++$i ) {
			$this->other[] = array( 'id' => 'o00' . $i, 'label' => 'Mensaje', 'value' => 'Otro dato ' . $i );
		}
		$this->big     = 0;
		$this->reads   = 0;
		$this->erases  = 0;
		$this->probe   = null;
		$this->fail    = false;
		$this->batches = array( 1 );
	}

	public function export( string $email, int $offset, int $limit ): array {
		if ( null !== $this->probe ) {
			( $this->probe )( 'export' );
		}
		++$this->reads;
		if ( 'otra@example.test' === $email ) {
			return array_slice( $this->other, $offset, $limit );
		}
		if ( 'titular@example.test' !== $email ) {
			return array();
		}
		if ( $this->big > 0 ) {
			$out = array();
			for ( $i = $offset; $i < min( $this->big, $offset + $limit ); ++$i ) {
				$out[] = array( 'id' => 'g' . str_pad( (string) $i, 7, '0', STR_PAD_LEFT ), 'label' => 'Mensaje', 'value' => 'x' );
			}
			return $out;
		}
		return array_slice( $this->rows, $offset, $limit );
	}

	public function erase( string $email, int $limit ): int {
		if ( null !== $this->probe ) {
			( $this->probe )( 'erase' );
		}
		++$this->erases;
		if ( $this->fail ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		if ( 'otra@example.test' === $email ) {
			$this->other = array();
			return 1;
		}
		if ( 'titular@example.test' !== $email ) {
			return 0;
		}
		$count = array_shift( $this->batches ) ?? 0;
		if ( array() === $this->batches ) {
			$this->rows = array();
		}
		return $count;
	}

	public function prune( string $before, int $limit ): int {
		return 0;
	}
}

/** Auditoría que avisa después de escribir cada fila, para provocar una segunda solicitud en mitad de la primera. */
final class ADM13Hook implements AuditPort {
	/**
	 * Envuelve la auditoría real.
	 *
	 * @param AuditPort $inner Auditoría real.
	 * @param Closure   $after Se ejecuta con el cambio ya escrito, antes de confirmar.
	 */
	public function __construct( private AuditPort $inner, private Closure $after ) {}

	public function append( Change $change ): void {
		$this->inner->append( $change );
		( $this->after )( $change );
	}
}

/** Auditoría que no puede escribir. */
final class ADM13BrokenAudit implements AuditPort {
	public function append( Change $change ): void {
		throw new RuntimeException( 'audit_down' );
	}
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM13 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

/**
 * Abre una conexión propia.
 *
 * @param string $prefix Prefijo exclusivo.
 * @param int    $port Puerto.
 */
function adm13_connect( string $prefix, int $port ): ADM13Connection {
	$link = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), $port );
	if ( ! $link instanceof mysqli ) {
		fwrite( STDERR, "ADM13 sin conexión.\n" );
		exit( 1 );
	}
	$link->set_charset( 'utf8mb4' );
	$connection = new ADM13Connection( $link, $prefix );
	$connection->query( "SET time_zone = '+00:00'" );
	return $connection;
}

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = adm13_connect( $prefix, (int) $port[1] );
$peer   = adm13_connect( $prefix, (int) $port[1] );
$table  = $prefix . 'bsc_chat_changes';
$exit   = 0;
$owned  = false;
$root   = dirname( __DIR__, 2 );

try {
	adm13_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$ddl = ( require $root . '/migrations/001_tables.php' )['changes'];
	adm13_check( true === $db->query( strtr( $ddl, array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación: ' . $db->last_error );
	$owned = true;

	$work   = new UnitOfWork( $db );
	$audit  = new AuditStore( $db, $work );
	$clock  = new FixedClock( new DateTimeImmutable( '2026-12-19T12:00:00+00:00' ) );
	$store  = new ADM13Store();
	$retain = new Retention( $store );
	$vault  = array();
	$blind  = false;

	// Lector de la tabla de cambios. Es el SQL que el coordinador debe mover a `AuditStore` (ver la evidencia).
	$search_fail = false;
	$reader      = static function ( ADM13Connection $db ) use ( $table, &$search_fail ): Closure {
		return static function ( int $team, array $f, ?int $before, int $limit ) use ( $db, $table, &$search_fail ): array {
		if ( $search_fail ) {
			throw new RuntimeException( 'db_down' );
		}
		$where = array( $db->prepare( 'team_id=%d', $team ) );
		if ( null !== $f['actor'] ) {
			$where[] = $db->prepare( 'actor_id=%d', $f['actor'] );
		}
		if ( null !== $f['entity'] ) {
			$like    = str_replace( array( '\\', '%', '_' ), array( '\\\\', '\\%', '\\_' ), $f['entity'] ) . '.%';
			$where[] = $db->prepare( '(entity=%s OR entity LIKE %s)', $f['entity'], $like );
		}
		if ( null !== $f['action'] ) {
			$like    = str_replace( array( '\\', '%', '_' ), array( '\\\\', '\\%', '\\_' ), $f['action'] ) . '.%';
			$where[] = $db->prepare( '(reason=%s OR reason LIKE %s)', $f['action'], $like );
		}
		if ( null !== $f['ref'] ) {
			$where[] = $db->prepare( 'ref_id=%s', $f['ref'] );
		}
		if ( null !== $f['from'] ) {
			$where[] = $db->prepare( 'recorded_at>=%s', $f['from'] );
		}
		if ( null !== $f['to'] ) {
			$where[] = $db->prepare( 'recorded_at<%s', $f['to'] );
		}
		if ( null !== $before ) {
			$where[] = $db->prepare( 'change_id<%d', $before );
		}
		$sql = $db->prepare( 'SELECT change_id,entity,ref_id,version,actor_id,reason,recorded_at FROM `' . $table . '` WHERE ' . implode( ' AND ', $where ) . ' ORDER BY change_id DESC LIMIT %d', $limit );
		$rows = $db->get_results( $sql );
		if ( '' !== $db->last_error ) {
			throw new RuntimeException( 'db_error' );
		}
		return $rows;
		};
	};
	$search = $reader( $db );
	// Bóveda fiel al contrato de `AuditQueries`: `take` es atómico (una sola llamada se lleva el contenido) y no destruye lo ajeno.
	$boveda = array(
		'put'   => static function ( string $token, int $team, int $actor, string $payload, int $expires ) use ( &$vault ): void {
			$vault[ $token ] = array( $payload, $expires, $team, $actor );
		},
		'take'  => static function ( string $token, int $team, int $actor, int $now ) use ( &$vault, &$blind ): ?string {
			$row = $vault[ $token ] ?? null;
			if ( null === $row || $row[2] !== $team || $row[3] !== $actor ) {
				return null;
			}
			unset( $vault[ $token ] );
			return ! $blind && $row[1] <= $now ? null : $row[0];
		},
		'purge' => static function ( int $now ) use ( &$vault ): int {
			$gone = 0;
			foreach ( $vault as $key => $entry ) {
				if ( $entry[1] <= $now ) {
					unset( $vault[ $key ] );
					++$gone;
				}
			}
			return $gone;
		},
	);
	$fp     = static fn( string $data ): string => hash_hmac( 'sha256', $data, 'clave-de-prueba' );
	$names  = static fn( array $ids ): array => array( 5 => 'Marta Gómez', 6 => "Luis\nPérez" );
	$make   = static fn( ?AuditPort $port = null ): AuditQueries => new AuditQueries( $port ?? $audit, $work, $retain, $clock, $search, $boveda, $fp, $names );
	$q      = $make();
	$wipe   = static function () use ( $db, $table, $store, &$vault, &$blind, &$search_fail ): void {
		$search_fail = false;
		$db->query( "DELETE FROM `{$table}`" );
		$store->reset();
		$vault = array();
		$blind = false;
	};
	$rows   = static fn(): array => $db->get_results( "SELECT change_id,entity,reason,actor_id,ref_id,version FROM `{$table}` ORDER BY change_id" );
	$reasons = static fn(): array => array_map( static fn( string $r ): string => (string) preg_replace( '/^(erase\.requested)\.[a-f0-9]{16}$/D', '$1', $r ), array_column( $rows(), 'reason' ) );
	$actor  = static fn( array $caps, int $id = 5, int $team = 7 ): Actor => new Actor( $id, $team, $caps );
	$admin  = $actor( array( 'bsc_chat_configure', 'bsc_chat_privacy' ) );
	$priv   = $actor( array( 'bsc_chat_privacy' ), 8 );
	$conf   = $actor( array( 'bsc_chat_configure' ), 6 );
	$at     = static fn( string $when ): DateTimeImmutable => new DateTimeImmutable( $when . '+00:00' );
	$email  = 'titular@example.test';
	$key    = '4f1c2a9e-6d3b-4e8a-9c71-0b5d2e7a1f30';
	$word   = static fn( string $mail = 'titular@example.test' ): string => 'BORRAR ' . $mail;

	$scenarios = array(
		'permisos_de_lectura'          => static function () use ( $q, $actor, $wipe ): void {
			$wipe();
			foreach ( array( array(), array( 'bsc_chat_read' ), array( 'bsc_chat_reply', 'bsc_chat_monitor' ) ) as $caps ) {
				adm13_same( adm13_outcome( fn() => $q->list( $actor( $caps ), array() ) ), 'forbidden', 'sin permiso de auditoría ni privacidad: ' . implode( ',', $caps ) );
			}
			adm13_same( $q->list( $actor( array( 'bsc_chat_configure' ) ), array() )['privacy'], false, 'configuración: lee, sin privacidad' );
			adm13_same( $q->list( $actor( array( 'bsc_chat_privacy' ) ), array() )['privacy'], true, 'privacidad: lee y ve la privacidad' );
		},
		'paginacion_y_filtros'         => static function () use ( $q, $audit, $work, $db, $table, $actor, $wipe, $at ): void {
			$wipe();
			$all = array();
			for ( $i = 0; $i < 130; ++$i ) {
				$entity = 0 === $i % 3 ? 'cart' : ( 1 === $i % 3 ? 'channel.web' : 'thread' );
				$reason = 0 === $i % 5 ? 'account_1.paused' : ( 1 === $i % 5 ? 'account_10.resumed' : null );
				$day    = '2026-12-' . str_pad( (string) ( 1 + intdiv( $i, 10 ) ), 2, '0', STR_PAD_LEFT ) . 'T10:' . str_pad( (string) ( $i % 10 ), 2, '0', STR_PAD_LEFT ) . ':00';
				$work->run( fn() => $audit->append( new Change( 7, $entity, 1 + $i, $at( $day ), null, null, 5 + ( $i % 2 ), $reason ) ) );
				$all[] = $i;
			}
			// Otro equipo: nunca aparece.
			$work->run( fn() => $audit->append( new Change( 8, 'cart', 1, $at( '2026-12-05T10:00:00' ), null, null, 5, 'account_1.paused' ) ) );
			$viewer = $actor( array( 'bsc_chat_configure' ) );

			$seen   = array();
			$cursor = null;
			$sizes  = array();
			do {
				$page    = $q->list( $viewer, null === $cursor ? array() : array( 'cursor' => $cursor ) );
				$sizes[] = count( $page['items'] );
				foreach ( $page['items'] as $item ) {
					adm13_check( ! isset( $seen[ $item['id'] ] ), 'fila repetida entre páginas' );
					$seen[ $item['id'] ] = $item;
				}
				adm13_check( null === $cursor || (int) $page['next_cursor'] < (int) $cursor || null === $page['next_cursor'], 'el cursor retrocede' );
				$cursor = $page['next_cursor'];
			} while ( null !== $cursor && count( $sizes ) < 10 );
			adm13_same( $sizes, array( 50, 50, 30 ), 'tres páginas con cursor' );
			adm13_same( count( $seen ), 130, 'todas las filas del equipo y ninguna ajena' );
			$ids = array_keys( $seen );
			adm13_check( $ids === array_values( array_reverse( range( min( $ids ), max( $ids ) ) ) ), 'de lo más nuevo a lo más viejo, sin huecos' );
			adm13_same( $q->list( $viewer, array( 'limit' => 7 ) )['limit'], 7, 'límite pedido' );
			adm13_same( count( $q->list( $viewer, array( 'limit' => '100' ) )['items'] ), 100, 'límite máximo' );

			// Cada filtro por separado y combinados.
			$by = static fn( array $query ): array => $q->list( $viewer, $query + array( 'limit' => 100 ) )['items'];
			adm13_same( count( $by( array( 'actor' => 5 ) ) ), 65, 'por persona' );
			adm13_same( count( $by( array( 'actor' => '6' ) ) ), 65, 'por persona como texto' );
			adm13_same( count( $by( array( 'entity' => 'cart' ) ) ), 44, 'por entidad' );
			adm13_same( count( $by( array( 'entity' => 'channel' ) ) ), 43, 'por entidad: prefijo hasta el punto' );
			adm13_same( count( $by( array( 'entity' => 'channel.web' ) ) ), 43, 'por entidad exacta' );
			adm13_same( count( $by( array( 'entity' => 'chan' ) ) ), 0, 'un prefijo sin punto no coincide' );
			adm13_same( count( $by( array( 'action' => 'account_1' ) ) ), 26, 'por acción: prefijo hasta el punto, sin account_10' );
			adm13_same( count( $by( array( 'action' => 'account_1.paused' ) ) ), 26, 'por acción exacta' );
			adm13_same( count( $by( array( 'action' => 'account_10' ) ) ), 26, 'account_10 aparte' );
			adm13_same( count( $by( array( 'action' => 'account' ) ) ), 0, 'un prefijo sin punto no coincide' );
			adm13_same( count( $by( array( 'action' => 'account_1', 'entity' => 'cart', 'actor' => 5 ) ) ), count( array_filter( range( 0, 129 ), static fn( int $i ): bool => 0 === $i % 3 && 0 === $i % 5 && 0 === $i % 2 ) ), 'filtros combinados' );
			// Fechas: `from` incluido, `to` excluido, en UTC.
			$day = $by( array( 'from' => '2026-12-03T00:00:00Z', 'to' => '2026-12-04T00:00:00Z' ) );
			adm13_same( count( $day ), 10, 'un día' );
			foreach ( $day as $item ) {
				adm13_check( str_starts_with( $item['at'], '2026-12-03T' ), 'fecha dentro del rango' );
			}
			adm13_same( count( $by( array( 'from' => '2026-12-03T10:05:00Z', 'to' => '2026-12-03T10:06:00Z' ) ) ), 1, 'from incluido y to excluido' );
			adm13_same( count( $by( array( 'to' => '2026-12-01T10:00:00Z' ) ) ), 0, 'to excluye la fila exacta' );

			// Entradas inválidas: se rechazan, no se ignoran.
			foreach ( array(
				array( 'limit' => 0 ),
				array( 'limit' => 101 ),
				array( 'limit' => 'x' ),
				array( 'cursor' => '0' ),
				array( 'cursor' => 'abc' ),
				array( 'actor' => 0 ),
				array( 'actor' => '1 OR 1=1' ),
				array( 'entity' => 'Cart' ),
				array( 'entity' => "cart' OR '1'='1" ),
				array( 'action' => 'a%' ),
				array( 'action' => str_repeat( 'a', 65 ) ),
				array( 'from' => '2026-12-03' ),
				array( 'from' => '2026-02-30T00:00:00Z' ),
				array( 'from' => '2026-12-04T00:00:00Z', 'to' => '2026-12-03T00:00:00Z' ),
				array( 'sort' => 'asc' ),
				array( 'team' => 8 ),
			) as $bad ) {
				adm13_same( adm13_outcome( fn() => $q->list( $viewer, $bad ) ), 'invalid_request', 'rechaza ' . json_encode( $bad ) );
			}
			// Un `%` o `_` en la acción nunca llega a actuar de comodín: lo impide la validación y, aun así, el SQL lo escapa.
			adm13_same( count( $by( array( 'action' => 'account_1' ) ) ), 26, 'el guion bajo no es comodín' );
		},
		'sin_contenido_sensible'       => static function () use ( $q, $db, $table, $audit, $work, $retain, $clock, $search, $boveda, $fp, $actor, $wipe, $at ): void {
			$wipe();
			$thread = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
			$work->run( fn() => $audit->append( new Change( 7, 'customer_chat', 1, $at( '2026-12-10T10:00:00' ), $thread, null, 5, 'c12.skin.consents' ) ) );
			$work->run( fn() => $audit->append( new Change( 7, 'message', 4, $at( '2026-12-10T10:01:00' ), $thread, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 6 ) ) );
			$work->run( fn() => $audit->append( new Change( 7, 'assistant', 2, $at( '2026-12-10T10:02:00' ), null, null, null, 'published' ) ) );
			// Una fila escrita a mano con un correo en el motivo y una entidad rara: no sale tal cual.
			$db->query( "INSERT INTO `{$table}` (team_id,thread_id,entity,ref_id,version,actor_id,reason,recorded_at) VALUES (7,NULL,'Mail: ana@example.test',NULL,3,7,'Ana Pérez ana@example.test','2026-12-10 10:03:00.000000')" );
			$viewer = $actor( array( 'bsc_chat_configure' ) );
			$page   = $q->list( $viewer, array() );
			$items  = $page['items'];
			adm13_same( count( $items ), 4, 'cuatro filas' );
			$json = json_encode( $page, JSON_UNESCAPED_UNICODE );
			foreach ( array( 'ana@example.test', 'Ana Pérez', $thread, 'thread_id', 'body', 'email', 'secret', 'token' ) as $leak ) {
				adm13_check( ! str_contains( (string) $json, $leak ), 'no aparece «' . $leak . '»' );
			}
			foreach ( $items as $item ) {
				adm13_same( array_keys( $item ), array( 'id', 'at', 'actor', 'entity', 'action', 'ref', 'version' ), 'solo la lista cerrada de campos' );
				adm13_same( array_keys( $item['actor'] ), array( 'id', 'name' ), 'actor: id y nombre' );
			}
			adm13_same( $items[0]['entity'], 'unknown', 'entidad rara' );
			adm13_same( $items[0]['action'], '', 'motivo que no es un código se omite' );
			adm13_same( $items[1]['action'], 'published', 'configuración: qué se hizo' );
			adm13_same( $items[1]['actor'], array( 'id' => null, 'name' => null ), 'sin persona: sistema' );
			adm13_same( $items[2]['actor'], array( 'id' => 6, 'name' => 'Luis Pérez' ), 'nombre con salto de línea saneado' );
			adm13_same( $items[3]['action'], 'c#.skin.consents', 'el número de clienta no sale' );
			adm13_same( $items[3]['actor']['name'], 'Marta Gómez', 'quién' );
			adm13_same( $items[3]['at'], '2026-12-10T10:00:00Z', 'cuándo' );
			// Un lector de nombres caído no tumba la lista.
			$flaky = new AuditQueries( $audit, $work, $retain, $clock, $search, $boveda, $fp, static function (): array {
				throw new RuntimeException( 'names_down' );
			} );
			$degraded = $flaky->list( $viewer, array() )['items'];
			adm13_same( array( count( $degraded ), $degraded[3]['actor'] ), array( 4, array( 'id' => 5, 'name' => null ) ), 'sin nombres, la lista sigue' );
			// Lo mismo desde otro equipo: nada.
			adm13_same( $q->list( $actor( array( 'bsc_chat_configure' ), 5, 9 ), array() )['items'], array(), 'otro equipo ve vacío' );
		},
		'revision_sin_datos'           => static function () use ( $q, $store, $db, $table, $reasons, $wipe, $admin, $conf, $email, $actor ): void {
			$wipe();
			adm13_same( adm13_outcome( fn() => $q->review( $conf, $email ) ), 'forbidden', 'configurar no basta para revisar datos' );
			adm13_same( $store->reads, 0, 'sin permiso no se lee nada' );
			adm13_same( $reasons(), array(), 'sin permiso no se escribe nada' );
			adm13_same( adm13_outcome( fn() => $q->review( $admin, 'no-es-un-correo' ) ), 'invalid_request', 'correo inválido' );
			$review = $q->review( $admin, $email );
			adm13_same( array( $review['found'], $review['total'] ), array( true, 75 ), 'hay 75 elementos' );
			adm13_same( $review['counts'], array( array( 'label' => 'Mensaje', 'count' => 70 ), array( 'label' => 'Rutina y preferencias declaradas', 'count' => 5 ) ), 'conteo por tipo, sin valores' );
			adm13_check( 1 === preg_match( '/^[a-f0-9]{16}$/D', $review['version'] ), 'versión de 16 hex' );
			adm13_check( ! str_contains( json_encode( $review ), 'Dato ficticio' ), 'la revisión no trae contenido' );
			adm13_same( $reasons(), array( 'review.requested' ), 'el acceso queda auditado' );
			adm13_same( $q->review( $admin, $email )['version'], $review['version'], 'versión estable' );
			$none = $q->review( $admin, 'nadie@example.test' );
			adm13_same( array( $none['found'], $none['total'], $none['counts'] ), array( false, 0, array() ), 'sin datos: vacío' );
			// Ni el correo ni su titular quedan en la tabla.
			foreach ( $db->get_results( "SELECT * FROM `{$table}`" ) as $row ) {
				adm13_check( ! str_contains( json_encode( $row ), 'example.test' ), 'el correo no queda en la auditoría' );
			}
		},
		'exportacion_caduca'           => static function () use ( $q, $store, $db, $peer, $table, $clock, $reasons, $wipe, $admin, $priv, $conf, $email, &$vault, &$blind, $actor ): void {
			$wipe();
			$clock->set( new DateTimeImmutable( '2026-12-19T12:00:00+00:00' ) );
			adm13_same( adm13_outcome( fn() => $q->export( $conf, $email ) ), 'forbidden', 'exportar exige privacidad' );
			adm13_same( adm13_outcome( fn() => $q->download( $conf, str_repeat( 'a', 32 ) ) ), 'forbidden', 'bajar exige privacidad' );
			adm13_same( array( $store->reads, $vault, $reasons() ), array( 0, array(), array() ), 'denegado: sin lecturas, sin archivo, sin auditoría' );
			// La auditoría ya está confirmada y es visible desde otra conexión cuando se leen los datos.
			$seen = array();
			$store->probe = static function ( string $what ) use ( $peer, $table, &$seen ): void {
				$seen[] = $what . ':' . $peer->get_var( "SELECT GROUP_CONCAT(reason ORDER BY change_id) FROM `{$table}`" );
			};
			$made = $q->export( $admin, $email );
			$store->probe = null;
			adm13_check( str_starts_with( $seen[0], 'export:export.requested' ), 'export.requested visible antes de leer: ' . $seen[0] );
			adm13_same( $made['rows'], 75, 'filas exportadas' );
			adm13_same( $made['expires_at'], '2026-12-19T12:15:00Z', 'vence a los 15 minutos' );
			adm13_check( 1 === preg_match( '/^[a-f0-9]{32}$/D', $made['export_id'] ), 'identificador opaco' );
			adm13_same( $reasons(), array( 'export.requested', 'export.ready' ), 'dos filas de auditoría' );
			adm13_same( count( $vault ), 1, 'una exportación guardada' );
			adm13_check( ! str_contains( json_encode( $made ), 'Dato ficticio' ), 'la respuesta de preparar no trae datos' );

			// Otra persona con privacidad no puede bajarla ni destruirla.
			adm13_same( adm13_outcome( fn() => $q->download( $priv, $made['export_id'] ) ), 'export_expired', 'otra persona no la baja' );
			adm13_same( count( $vault ), 1, 'y no la borra' );
			adm13_same( adm13_outcome( fn() => $q->download( $actor( array( 'bsc_chat_privacy' ), 5, 9 ), $made['export_id'] ) ), 'export_expired', 'otro equipo no la baja' );
			adm13_same( adm13_outcome( fn() => $q->download( $admin, 'ZZ' ) ), 'invalid_request', 'identificador inválido' );

			// La persona que la pidió la baja una vez; queda auditado y se borra.
			$clock->set( new DateTimeImmutable( '2026-12-19T12:10:00+00:00' ) );
			$file = $q->download( $admin, $made['export_id'] );
			adm13_same( array( count( $file['rows'] ), $file['rows'][0]['value'], $file['generated_for'] ), array( 75, 'Dato ficticio 0', 5 ), 'contenido de OPS02' );
			adm13_same( $reasons(), array( 'export.requested', 'export.ready', 'export.downloaded' ), 'la bajada queda auditada' );
			adm13_same( $vault, array(), 'se borra tras la entrega' );
			adm13_same( adm13_outcome( fn() => $q->download( $admin, $made['export_id'] ) ), 'export_expired', 'una sola entrega' );
			adm13_same( count( array_unique( array_column( $db->get_results( "SELECT ref_id FROM `{$table}`" ), 'ref_id' ) ) ), 1, 'las tres filas comparten la solicitud' );

			// Caducidad por reloj.
			$clock->set( new DateTimeImmutable( '2026-12-19T13:00:00+00:00' ) );
			$one = $q->export( $admin, $email );
			$two = $q->export( $admin, $email );
			adm13_same( count( $vault ), 2, 'dos exportaciones' );
			$clock->set( new DateTimeImmutable( '2026-12-19T13:14:59+00:00' ) );
			adm13_same( adm13_outcome( fn() => $q->download( $admin, $one['export_id'] ) ), 'ok', 'a un segundo de vencer aún sirve' );
			$clock->set( new DateTimeImmutable( '2026-12-19T13:15:00+00:00' ) );
			adm13_same( adm13_outcome( fn() => $q->download( $admin, $two['export_id'] ) ), 'export_expired', 'al vencer, ya no' );
			adm13_same( $vault, array(), 'y la bajada vencida la borra' );
			// Purga: borra lo vencido y deja lo vigente.
			$q->export( $admin, $email );
			$clock->set( new DateTimeImmutable( '2026-12-19T13:20:00+00:00' ) );
			$new = $q->export( $admin, $email );
			$clock->set( new DateTimeImmutable( '2026-12-19T13:31:00+00:00' ) );
			adm13_same( array( $q->purge_expired(), count( $vault ) ), array( 1, 1 ), 'la purga quita solo lo vencido' );
			// Aunque la bóveda entregara un archivo vencido, el caso de uso lo rechaza.
			$blind = true;
			$clock->set( new DateTimeImmutable( '2026-12-19T14:00:00+00:00' ) );
			adm13_same( adm13_outcome( fn() => $q->download( $admin, $new['export_id'] ) ), 'export_expired', 'defensa en profundidad' );
			$blind = false;
			$clock->set( new DateTimeImmutable( '2026-12-19T12:00:00+00:00' ) );
		},
		'descargas_a_la_vez'           => static function () use ( $q, $make, $audit, $admin, $email, $reasons, $wipe, &$vault ): void {
			$wipe();
			$made   = $q->export( $admin, $email );
			$second = null;
			$first  = $make(
				new ADM13Hook(
					$audit,
					static function ( Change $change ) use ( &$second, $q, $admin, $made ): void {
						if ( null === $second && 'export.downloaded' === $change->reason ) {
							$second = adm13_outcome( fn() => $q->download( $admin, $made['export_id'] ) );
						}
					}
				)
			);
			// La segunda descarga llega justo mientras la primera registra el acceso: la bóveda ya se lo llevó.
			$file = $first->download( $admin, $made['export_id'] );
			adm13_same( array( count( $file['rows'] ), $second, $vault ), array( 75, 'export_expired', array() ), 'solo una recibe el contenido' );
			adm13_same( count( array_filter( $reasons(), static fn( string $r ): bool => 'export.downloaded' === $r ) ), 1, 'un solo acceso registrado' );
		},
		'auditoria_primero_en_exportar' => static function () use ( $store, $make, $admin, $email, &$vault, $wipe, $reasons ): void {
			$wipe();
			$broken = $make( new ADM13BrokenAudit() );
			adm13_same( adm13_outcome( fn() => $broken->export( $admin, $email ) ), 'runtime:audit_down', 'sin auditoría, falla' );
			adm13_same( adm13_outcome( fn() => $broken->review( $admin, $email ) ), 'runtime:audit_down', 'revisar tampoco' );
			adm13_same( adm13_outcome( fn() => $broken->erase( $admin, $email, 'BORRAR ' . $email, str_repeat( 'a', 16 ), '4f1c2a9e-6d3b-4e8a-9c71-0b5d2e7a1f30' ) ), 'runtime:audit_down', 'borrar tampoco' );
			adm13_same( array( $store->reads, $store->erases, $vault ), array( 0, 0, array() ), 'no se leyó, no se borró y no se guardó nada' );
			adm13_same( $reasons(), array(), 'nada auditado' );
			$store->reset();
			// «No se envía por el chat»: la clase no depende de canales, colas ni correo.
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Application/Operations/AuditQueries.php' );
			foreach ( array( 'ChannelAdapter', 'JobQueue', 'MessageDelivery', 'TemplateChannel', 'wp_mail', 'ReplyWriter', 'Outbound' ) as $word ) {
				adm13_check( ! str_contains( $source, $word ), 'AuditQueries no menciona ' . $word );
			}
			$params = array_map( static fn( ReflectionParameter $p ): string => (string) $p->getType(), ( new ReflectionMethod( AuditQueries::class, '__construct' ) )->getParameters() );
			adm13_check( array() === array_filter( $params, static fn( string $t ): bool => str_contains( $t, 'Channel' ) || str_contains( $t, 'Queue' ) ), 'ningún puerto de salida en el constructor' );
		},
		'borrado_con_doble_confirmacion' => static function () use ( $q, $store, $db, $peer, $table, $reasons, $wipe, $admin, $conf, $priv, $email, $key, $word ): void {
			$wipe();
			$version = $q->review( $admin, $email )['version'];
			$wipe();
			$run = static fn( ?string $who = null, ?string $typed = null, ?string $v = null, ?string $k = null ) => $q->erase( 'conf' === $who ? $conf : ( 'priv' === $who ? $priv : $admin ), $email, $typed ?? $word(), $v ?? $version, $k ?? $key );

			// Permiso específico.
			adm13_same( adm13_outcome( fn() => $run( 'conf' ) ), 'forbidden', 'configurar no basta para borrar' );
			// Texto de confirmación.
			foreach ( array( '', 'BORRAR', 'borrar', 'borrar titular@example.test', $email, 'BORRAR otra@example.test', 'BORRO ' . $email, 'BORRAR  ' . $email . ' ya' ) as $typed ) {
				adm13_same( adm13_outcome( fn() => $run( null, $typed ) ), 'confirmation_mismatch', 'confirmación «' . $typed . '»' );
			}
			// Versión y clave con forma inválida.
			adm13_same( adm13_outcome( fn() => $run( null, null, 'xyz' ) ), 'invalid_request', 'versión inválida' );
			adm13_same( adm13_outcome( fn() => $run( null, null, null, 'no-es-uuid' ) ), 'invalid_request', 'clave inválida' );
			adm13_same( array( $store->erases, $reasons() ), array( 0, array() ), 'ninguna validación fallida audita ni borra' );
			// Versión vieja: los datos cambiaron desde la revisión.
			$store->rows[] = array( 'id' => 'm999', 'label' => 'Mensaje', 'value' => 'Llegó después' );
			adm13_same( adm13_outcome( fn() => $run() ), 'version_conflict', 'los datos cambiaron: no se borra' );
			adm13_same( array( $store->erases, $reasons() ), array( 0, array( 'erase.requested', 'erase.conflict' ) ), 'el rechazo queda auditado y no borra' );
			$wipe();
			$store->rows[] = array( 'id' => 'm999', 'label' => 'Mensaje', 'value' => 'Llegó después' );
			$current = $q->review( $admin, $email )['version'];
			$wipe();

			// Éxito: la auditoría está confirmada y visible desde otra conexión cuando se ejecuta el borrado.
			$store->rows[] = array( 'id' => 'm999', 'label' => 'Mensaje', 'value' => 'Llegó después' );
			$seen          = array();
			$store->probe  = static function ( string $what ) use ( $peer, $table, &$seen ): void {
				$seen[] = $what . ':' . (string) $peer->get_var( "SELECT GROUP_CONCAT(reason ORDER BY change_id) FROM `{$table}`" );
			};
			$done = $run( null, null, $current );
			adm13_same( array( $done['state'], $done['removed'], $done['replayed'], $done['note'] ), array( 'done', 1, false, 'Se conservan bajas y referencias contables.' ), 'resultado' );
			adm13_check( array_filter( $seen, static fn( string $s ): bool => str_starts_with( $s, 'erase:erase.requested' ) ) !== array(), 'erase.requested visible y confirmado antes de borrar: ' . implode( ' | ', $seen ) );
			adm13_check( array() === array_filter( $seen, static fn( string $s ): bool => str_contains( $s, 'erase.done' ) ), 'erase.done todavía no existía al borrar' );
			$store->probe = null;
			adm13_same( $reasons(), array( 'erase.requested', 'erase.done' ), 'dos filas, en orden' );
			adm13_same( $store->rows, array(), 'los datos se borraron mediante OPS02' );
			$refs = array_unique( array_column( $db->get_results( "SELECT ref_id FROM `{$table}`" ), 'ref_id' ) );
			adm13_same( count( $refs ), 1, 'una sola solicitud' );
			adm13_same( array_unique( array_column( $db->get_results( "SELECT actor_id FROM `{$table}`" ), 'actor_id' ) ), array( '5' ), 'quién' );
			foreach ( $db->get_results( "SELECT * FROM `{$table}`" ) as $row ) {
				adm13_check( ! str_contains( json_encode( $row ), 'example.test' ), 'el correo no queda en la auditoría' );
			}

			// Idempotencia: la misma clave devuelve lo mismo, sin tocar nada ni auditar otra vez.
			$again = $run( null, null, $current );
			adm13_same( array( $again['state'], $again['replayed'] ), array( 'done', true ), 'la repetición se reconoce' );
			adm13_same( array( $store->erases, $reasons() ), array( 1, array( 'erase.requested', 'erase.done' ) ), 'sin segundo borrado ni filas nuevas' );
			// La clave en mayúsculas es la misma solicitud.
			adm13_same( $run( null, null, $current, strtoupper( $key ) )['replayed'], true, 'clave en mayúsculas' );
			// Otra clave, con la versión vieja, ya no encuentra lo que se revisó.
			adm13_same( adm13_outcome( fn() => $run( null, null, $current, '0a0a0a0a-1111-4222-8333-444444444444' ) ), 'version_conflict', 'otra clave tras borrar: la versión ya no coincide' );
			// La misma clave desde otra persona es otra solicitud: no hereda el resultado.
			$store->reset();
			$fresh = $q->review( $priv, $email )['version'];
			adm13_same( $q->erase( $priv, $email, $word(), $fresh, $key )['replayed'], false, 'misma clave, otra persona: otra solicitud' );
		},
		'borrado_que_falla'            => static function () use ( $q, $store, $reasons, $wipe, $admin, $email, $key, $word ): void {
			$wipe();
			$version = $q->review( $admin, $email )['version'];
			$store->fail = true;
			adm13_same( adm13_outcome( fn() => $q->erase( $admin, $email, $word(), $version, $key ) ), 'runtime:erase_failed', 'el fallo se informa sin detalle' );
			adm13_same( array_slice( $reasons(), -2 ), array( 'erase.requested', 'erase.failed' ), 'queda auditado el intento y el fallo' );
			$store->fail = false;
			adm13_same( adm13_outcome( fn() => $q->erase( $admin, $email, $word(), $version, $key ) ), 'request_unfinished', 'la misma clave no se reintenta a ciegas' );
			adm13_same( $store->erases, 1, 'no hubo segundo intento' );
			adm13_same( $q->erase( $admin, $email, $word(), $version, '1b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9' )['state'], 'done', 'con una clave nueva se completa' );
		},
		'borrado_por_lotes'            => static function () use ( $q, $store, $reasons, $wipe, $admin, $email, $key, $word ): void {
			$wipe();
			$version = $q->review( $admin, $email )['version'];
			$store->batches = array( Retention::PAGE_SIZE, Retention::PAGE_SIZE, 7 );
			$done           = $q->erase( $admin, $email, $word(), $version, $key );
			adm13_same( array( $done['state'], $done['removed'], $store->erases ), array( 'done', 107, 3 ), 'repite hasta que un lote no llena la página' );
			$wipe();
			$version        = $q->review( $admin, $email )['version'];
			$store->batches = array_fill( 0, 50, Retention::PAGE_SIZE );
			$cut = $q->erase( $admin, $email, $word(), $version, '2b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9' );
			adm13_same( $store->erases, AuditQueries::MAX_ERASE_BATCHES, 'tope de lotes por solicitud' );
			adm13_same( array( $cut['state'], $cut['removed'] ), array( 'partial', 20 * Retention::PAGE_SIZE ), 'con el tope y la última vuelta llena, nunca «done»' );
			adm13_same( array_slice( $reasons(), -2 ), array( 'erase.requested', 'erase.partial' ), 'queda auditado como parcial' );
			adm13_check( ! in_array( 'erase.done', $reasons(), true ), 'sin erase.done' );
			// Con una clave nueva se continúa y, al quedar menos de una página, termina.
			$store->batches = array( 7 );
			$again          = $q->erase( $admin, $email, $word(), $q->review( $admin, $email )['version'], '3b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9' );
			adm13_same( array( $again['state'], $again['removed'], $again['replayed'] ), array( 'done', 7, false ), 'continuar con otra clave termina' );
			adm13_same( array_slice( $reasons(), -1 ), array( 'erase.done' ), 'y recién entonces queda erase.done' );
			// Repetir la clave de un parcial no vuelve a borrar y sigue diciendo «parcial».
			$store->batches = array( 9 );
			$erases         = $store->erases;
			$replay         = $q->erase( $admin, $email, $word(), $version, '2b2c3d4e-5f60-4718-8293-a4b5c6d7e8f9' );
			adm13_same( array( $replay['state'], $replay['replayed'], $store->erases ), array( 'partial', true, $erases ), 'repetir un parcial no borra ni dice done' );
		},
		'misma_clave_otra_carga'       => static function () use ( $q, $store, $reasons, $wipe, $admin, $email, $key, $word ): void {
			$wipe();
			$va   = $q->review( $admin, $email )['version'];
			$vb   = $q->review( $admin, 'otra@example.test' )['version'];
			$done = $q->erase( $admin, $email, $word(), $va, $key );
			adm13_same( $done['state'], 'done', 'la primera usa la clave' );
			adm13_same( adm13_outcome( fn() => $q->erase( $admin, 'otra@example.test', $word( 'otra@example.test' ), $vb, $key ) ), 'idempotency_mismatch', 'misma clave, otro correo' );
			adm13_same( array( count( $store->other ), $store->erases ), array( 3, 1 ), 'la otra clienta no se tocó' );
			adm13_same( count( array_filter( $reasons(), static fn( string $r ): bool => 'erase.requested' === $r ) ), 1, 'la solicitud ajena no deja fila' );
			// Misma clave y mismo correo, pero otra versión: tampoco es la misma carga.
			$store->reset();
			$store->rows[] = array( 'id' => 'm777', 'label' => 'Mensaje', 'value' => 'Nuevo' );
			$v2            = $q->review( $admin, $email )['version'];
			adm13_same( adm13_outcome( fn() => $q->erase( $admin, $email, $word(), $v2, $key ) ), 'idempotency_mismatch', 'misma clave, otra versión' );
			adm13_same( $store->erases, 0, 'no borró nada' );
			// La misma carga sigue siendo una repetición.
			$store->reset();
			adm13_same( $q->erase( $admin, $email, $word(), $va, $key )['replayed'], true, 'misma carga: repetición' );
		},
		'busqueda_falla_cerrado'       => static function () use ( $q, $store, $reasons, $wipe, $admin, $conf, $email, $key, $word, &$search_fail ): void {
			$wipe();
			$version     = $q->review( $admin, $email )['version'];
			$search_fail = true;
			adm13_same( adm13_outcome( fn() => $q->erase( $admin, $email, $word(), $version, $key ) ), 'runtime:audit_unavailable', 'si no puede buscar duplicados, falla cerrado' );
			adm13_same( array( $store->erases, $reasons() ), array( 0, array( 'review.requested' ) ), 'no borró y no dejó fila' );
			adm13_same( adm13_outcome( fn() => $q->list( $conf, array() ) ), 'runtime:audit_unavailable', 'la lista también falla con un error claro' );
			$search_fail = false;
			adm13_same( $q->erase( $admin, $email, $word(), $version, $key )['state'], 'done', 'recuperada la lectura, la misma clave funciona' );
		},
		'dos_conexiones_misma_clave'   => static function () use ( $q, $store, $db, $peer, $table, $reader, $retain, $clock, $boveda, $fp, $make, $audit, $reasons, $wipe, $admin, $email, $word ): void {
			$wipe();
			$version = $q->review( $admin, $email )['version'];
			$work_b  = new UnitOfWork( $peer );
			$other   = new AuditQueries( new AuditStore( $peer, $work_b ), $work_b, $retain, $clock, $reader( $peer ), $boveda, $fp );
			$same    = '5c1d2a9e-6d3b-4e8a-9c71-0b5d2e7a1f31';
			// 1. B llega mientras A tiene la fila sin confirmar: espera el bloqueo del equipo y se rinde con un error claro.
			$during = null;
			$first  = $make(
				new ADM13Hook(
					$audit,
					static function ( Change $change ) use ( &$during, $other, $admin, $email, $word, $version, $same ): void {
						if ( null === $during && str_starts_with( (string) $change->reason, 'erase.requested' ) ) {
							$during = adm13_outcome( fn() => $other->erase( $admin, $email, $word(), $version, $same ) );
						}
					}
				)
			);
			adm13_same( $first->erase( $admin, $email, $word(), $version, $same )['state'], 'done', 'A termina' );
			adm13_same( $during, 'runtime:resource_lock_timeout', 'B no avanza mientras A tiene el bloqueo' );
			adm13_same( $store->erases, 1, 'un solo borrado' );
			// 2. Con A ya confirmada, B con la misma clave ve el resultado y no borra otra vez.
			adm13_same( $other->erase( $admin, $email, $word(), $version, $same )['replayed'], true, 'B después: repetición' );
			adm13_same( $store->erases, 1, 'B no borró' );
			// 3. B llega cuando A ya confirmó la fila y está borrando: no hay `done`, así que B no repite ni da por hecho.
			$wipe();
			$version = $q->review( $admin, $email )['version'];
			$other_key = '6c1d2a9e-6d3b-4e8a-9c71-0b5d2e7a1f32';
			$meanwhile = null;
			$store->probe = static function ( string $what ) use ( &$meanwhile, $other, $admin, $email, $word, $version, $other_key ): void {
				if ( 'erase' === $what && null === $meanwhile ) {
					$meanwhile = adm13_outcome( fn() => $other->erase( $admin, $email, $word(), $version, $other_key ) );
				}
			};
			adm13_same( $q->erase( $admin, $email, $word(), $version, $other_key )['state'], 'done', 'A termina otra vez' );
			adm13_same( array( $meanwhile, $store->erases ), array( 'request_unfinished', 1 ), 'B en mitad del borrado: sin hecho, sin segundo borrado' );
			adm13_same( count( array_filter( $reasons(), static fn( string $r ): bool => 'erase.requested' === $r ) ), 1, 'una sola fila erase.requested' );
		},
		'registro_oculta_y_enmascara'  => static function () use ( $q, $audit, $work, $actor, $wipe, $at ): void {
			$wipe();
			$thread = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
			$msg    = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
			$work->run( fn() => $audit->append( new Change( 7, 'thread', 2, $at( '2026-12-10T10:00:00' ), $thread, $thread, 5, 'taken' ) ) );
			$work->run( fn() => $audit->append( new Change( 7, 'message', 3, $at( '2026-12-10T10:01:00' ), $thread, $msg, 5 ) ) );
			$viewer = $actor( array( 'bsc_chat_configure' ) );
			$items  = $q->list( $viewer, array() )['items'];
			adm13_same( array( $items[1]['entity'], $items[1]['ref'] ), array( 'thread', null ), 'el identificador de hilo no se muestra' );
			adm13_same( array( $items[0]['entity'], $items[0]['ref'] ), array( 'message', $msg ), 'otras referencias sí' );
			adm13_check( ! str_contains( json_encode( $items ), $thread ), 'el hilo no aparece en ninguna parte' );
			foreach ( array( 'c12', 'c12.skin', 'skin.c7', 'customer.c012.skin' ) as $bad ) {
				adm13_same( adm13_outcome( fn() => $q->list( $viewer, array( 'action' => $bad ) ) ), 'invalid_request', 'el filtro no busca números de clienta: ' . $bad );
			}
			adm13_same( adm13_outcome( fn() => $q->list( $viewer, array( 'action' => 'cc12' ) ) ), 'ok', 'cc12 no es un número de clienta' );
		},
		'clienta_con_muchos_datos'     => static function () use ( $q, $store, $reasons, $wipe, $admin, $email, $key, $word ): void {
			$wipe();
			$store->big = 15000;
			$review     = $q->review( $admin, $email );
			adm13_same( array( $review['found'], $review['total'], $review['truncated'] ), array( true, 15000, false ), '15 000 filas se revisan completas' );
			adm13_same( adm13_outcome( fn() => $q->export( $admin, $email ) ), 'export_too_large', 'exportar sí tiene tope y lo dice' );
			adm13_same( $q->erase( $admin, $email, $word(), $review['version'], $key )['state'], 'done', 'pero se puede borrar' );
			$wipe();
			$store->big = 60000;
			$huge       = $q->review( $admin, $email );
			adm13_same( array( $huge['found'], $huge['truncated'] ), array( true, true ), 'una clienta enorme: la revisión lo marca como parcial' );
			adm13_same( $q->erase( $admin, $email, $word(), $huge['version'], '7c1d2a9e-6d3b-4e8a-9c71-0b5d2e7a1f33' )['state'], 'done', 'ninguna clienta queda imposible de borrar' );
			adm13_same( adm13_outcome( fn() => $q->export( $admin, $email ) ), 'export_too_large', 'su exportación se rechaza con un motivo claro' );
		},
		'version_de_identificadores'   => static function () use ( $q, $store, $wipe, $admin, $email ): void {
			$wipe();
			$before = $q->review( $admin, $email )['version'];
			$store->rows[0]['value'] = 'Otro texto, mismo identificador';
			adm13_same( $q->review( $admin, $email )['version'], $before, 'la versión mira identificadores, no contenido' );
			$store->rows[] = array( 'id' => 'm900', 'label' => 'Mensaje', 'value' => 'x' );
			adm13_check( $q->review( $admin, $email )['version'] !== $before, 'un identificador nuevo sí la cambia' );
		},
		'solicitudes_repetidas_a_la_vez' => static function () use ( $q, $db, $peer, $table, $reasons, $wipe, $admin, $email, $key, $word, $store ): void {
			$wipe();
			// Dos solicitudes con la misma clave: la fila de la segunda se descubre bajo el bloqueo del equipo y se revierte.
			$version = $q->review( $admin, $email )['version'];
			$first   = $q->erase( $admin, $email, $word(), $version, $key );
			$second  = $q->erase( $admin, $email, $word(), $version, $key );
			adm13_same( array( $first['replayed'], $second['replayed'] ), array( false, true ), 'primera y repetición' );
			adm13_same( count( array_keys( $reasons(), 'erase.requested', true ) ), 1, 'una sola fila erase.requested' );
			adm13_same( $db->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE reason LIKE 'erase.requested.%'" ), '1', 'confirmado en la base' );
			adm13_same( $peer->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE reason LIKE 'erase.requested.%'" ), '1', 'visible desde otra conexión' );
			adm13_same( $store->erases, 1, 'un solo borrado' );
		},
	);

	try {
		new AuditQueries( $audit, $work, $retain, $clock, $search, array( 'put' => static fn() => null ), $fp );
		throw new LogicException( 'La bóveda incompleta se aceptó.' );
	} catch ( InvalidArgumentException $error ) {
		adm13_same( $error->getMessage(), 'invalid_vault', 'bóveda incompleta' );
	}

	$order = isset( $argv[1] ) && 'reverse' === $argv[1] ? array_reverse( array_keys( $scenarios ) ) : array_keys( $scenarios );
	foreach ( $order as $scenario ) {
		try {
			$scenarios[ $scenario ]();
		} catch ( Throwable $error ) {
			fwrite( STDERR, 'ADM13 falló en «' . $scenario . '»: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) . ' ' . $error->getMessage() ) . "\n" );
			$exit = 1;
		}
	}
	$db->query( "DELETE FROM `{$table}`" );
	if ( 0 === $exit ) {
		echo "ADM13 OK: lista con filtros y cursor, privacidad con doble confirmación, auditoría antes de actuar y exportación que caduca.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'ADM13 falló: ' . ( $error instanceof RuntimeException ? $error->getMessage() : get_class( $error ) . ' ' . $error->getMessage() ) . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		$db->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	$left = $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	if ( '0' !== $left ) {
		fwrite( STDERR, "ADM13 dejó tablas residuales.\n" );
		$exit = 1;
	}
	$peer->connection->close();
	$db->connection->close();
}
exit( $exit );
