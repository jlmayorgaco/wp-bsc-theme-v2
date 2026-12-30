<?php
/**
 * PERF04: la lista de conversaciones se contesta con 304 antes de leer, descifrar o proyectar la página.
 *
 * Camino real sobre MySQL desechable: Routes (GET /threads) → InboxController → InboxQueries → InboxReader, con la huella
 * de InboxRevision. Compara el coste con el camino anterior (sin huella, ETag del cuerpo) y busca avisos perdidos: tras cada
 * cambio visible en la lista, la etiqueta anterior nunca puede recibir 304.
 * Con `PERF04_MEDIR=1` solo imprime las cifras, sin aserciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\MarkRead;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Http\InboxController;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\InboxRevision;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\TeamAccess;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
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

$measure_only = '1' === getenv( 'PERF04_MEDIR' );

/**
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico sin datos personales.
 * @throws RuntimeException Si falla.
 */
function perf04_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

// ---------------------------------------------------------------- Dobles de WordPress (mínimos)
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function get_current_user_id(): int {
	return (int) $GLOBALS['perf04_user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return (int) $GLOBALS['perf04_user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['perf04_routes'][ $args['methods'] . ' ' . $route ] = $args;
}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class Perf04Response {
	public function __construct( public mixed $data, public int $status, public array $headers ) {}
}
class_alias( Perf04Response::class, 'WP_REST_Response' );
final class WP_REST_Request {
	/** @param array<string,mixed> $query Consulta. */
	public function __construct( public array $query, public string $none_match = '' ) {}
	public function get_method(): string {
		return 'GET';
	}
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => 'valid',
			'if-none-match' => $this->none_match,
			default => '',
		};
	}
	public function get_url_params(): array {
		return array();
	}
	public function get_body(): string {
		return '';
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return '/bsc-chat/v1/threads';
	}
}

/** Cifrado que cuenta cada descifrado (copia no final de Encryption, solo para medir). */
$source = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Security/Encryption.php' );
$source = preg_replace( '/^<\?php\s*\/\*\*.*?\*\//s', '', $source, 1 );
$source = str_replace( 'final class Encryption {', 'class Encryption {', (string) $source );
eval( $source ); // phpcs:ignore Squiz.PHP.Eval -- Prueba local: hace la clase extensible para contar llamadas.
final class Perf04Crypto extends Encryption {
	public static int $decrypts = 0;
	public function decrypt( #[SensitiveParameter] string $envelope, string $context ): string {
		++self::$decrypts;
		return parent::decrypt( $envelope, $context );
	}
}

/** Conexión real con la forma mínima de wpdb y contador de consultas. */
final class Perf04Db {
	public string $last_error = '';
	public string $options;
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public int $queries       = 0;
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}
	public function suppress_errors( bool $value = true ): bool {
		return false;
	}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		) ?? '';
	}
	public function query( string $sql ): int|bool {
		++$this->queries;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		++$this->queries;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Perf04Db::class, 'wpdb' );

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "PERF04 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	fwrite( STDERR, "PERF04 no pudo conectar.\n" );
	exit( 1 );
}
$connection->set_charset( 'utf8mb4' );
$connection->query( "SET time_zone = '+00:00'" );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Perf04Db( $connection, $prefix );
$crypto = new Perf04Crypto( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) );
$exit   = 0;

/**
 * @param mysqli $link Conexión.
 * @param string $sql Sentencia.
 */
function perf04_exec( mysqli $link, string $sql ): void {
	perf04_check( true === $link->query( $sql ), 'SQL de preparación: ' . substr( $link->error, 0, 120 ) );
}

const PERF04_BASE = 1767225600; // 2026-01-01T00:00:00Z.

/**
 * Siembra hilos con cinco mensajes cifrados cada uno. Una cuenta de WhatsApp y otra de Instagram; equipo 1.
 *
 * @param mysqli     $link Conexión.
 * @param Encryption $crypto Cifrado.
 * @param string     $p Prefijo.
 * @param int        $total Hilos.
 * @param int        $team Equipo.
 */
function perf04_seed( mysqli $link, Encryption $crypto, string $p, int $total, int $team = 1 ): void {
	$ident   = array();
	$threads = array();
	$msgs    = array();
	$ts      = static fn( int $unix ): string => gmdate( 'Y-m-d H:i:s', $unix ) . '.000000';
	for ( $i = 0; $i < $total; ++$i ) {
		$tag      = 1 === $team ? 'a' : 'b';
		$identity = sprintf( '%08x', $i ) . '-1111-4000-8000-' . sprintf( '%011d', $i ) . $tag;
		$thread   = sprintf( '%08x', $i ) . '-0000-4000-8000-' . sprintf( '%011d', $i ) . $tag;
		$channel  = 3 === $i % 4 ? 'instagram' : 'whatsapp';
		$account  = 'instagram' === $channel ? 'acct-ig' : 'acct-wa';
		$key      = bin2hex( $crypto->fingerprint( $account, 'account:' . $channel ) );
		$subject  = bin2hex( $crypto->fingerprint( 'sujeto-' . $tag . $i, 'subject:' . $channel ) );
		$ident[]  = "('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX('{$subject}'),'x',NULL,NULL,'" . $ts( PERF04_BASE ) . "')";
		$state    = array( 'waiting', 'bot', 'human', 'human', 'resolved' )[ $i % 5 ];
		$owner    = 'human' === $state ? ( 0 === intdiv( $i, 5 ) % 2 ? '7' : '5' ) : 'NULL';
		$waiting  = 'waiting' === $state ? "'" . $ts( PERF04_BASE - ( $i % 7 ) * 60 ) . "'" : 'NULL';
		$reason   = 'waiting' === $state ? "'handoff'" : 'NULL';
		$resolved = 'resolved' === $state ? "'" . $ts( PERF04_BASE ) . "'" : 'NULL';
		$last     = $ts( PERF04_BASE + 100000 - intdiv( $i, 10 ) );
		$threads[] = "('{$thread}','{$identity}',{$team},'{$state}',{$owner},1,1,5,{$reason},{$waiting},NULL,'{$last}',{$resolved})";
		foreach ( array(
			array( 'customer', 'text', 'received', 'Hola, busco un serum' ),
			array( 'agent', 'text', 'accepted', 'Claro, te cuento las opciones' ),
			array( 'customer', 'text', 'received', 'Cuánto cuesta el envío' ),
			array( 'agent', 'note', 'internal', 'nota privada con dato sensible' ),
			array( 'customer', 'text', 'received', 'Gracias, quedo atenta' ),
		) as $n => $row ) {
			$sequence = $n + 1;
			$mid      = sprintf( '%08x', $i ) . '-2222-4000-8000-' . sprintf( '%010d', $sequence ) . $tag . '0';
			$cipher   = $crypto->encrypt( $row[3], 'message:' . $thread . ':' . $mid );
			$msgs[]   = "('{$mid}','{$thread}',{$sequence},'{$row[0]}'," . ( 'agent' === $row[0] ? '7' : 'NULL' ) . ",'{$row[1]}','{$cipher}','{$row[2]}','" . $ts( PERF04_BASE ) . "')";
		}
	}
	foreach ( array_chunk( $ident, 500 ) as $chunk ) {
		perf04_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES " . implode( ',', $chunk ) );
	}
	foreach ( array_chunk( $threads, 500 ) as $chunk ) {
		perf04_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_threads (id,identity_id,team_id,state,owner_id,version,generation,sequence_no,reason,waiting_since,last_inbound_at,last_activity_at,resolved_at) VALUES " . implode( ',', $chunk ) );
	}
	foreach ( array_chunk( $msgs, 500 ) as $chunk ) {
		perf04_exec( $link, "INSERT IGNORE INTO {$p}bsc_chat_messages (id,thread_id,sequence_no,author,actor_id,kind,body_cipher,delivery,created_at) VALUES " . implode( ',', $chunk ) );
	}
}

/** Doble de TeamAccess que se puede cambiar durante la prueba. */
final class Perf04Access implements TeamAccess {
	/** @var array<int,bool> */
	public array $active = array(
		7 => true,
		5 => true,
	);
	/** @var array<int,list<string>> */
	public array $caps = array(
		7 => array( 'bsc_chat_read', 'bsc_chat_assign' ),
		5 => array( 'bsc_chat_read' ),
	);
	public function session_active( int $user_id ): bool {
		return $this->active[ $user_id ] ?? false;
	}
	public function member( int $user_id, int $account, int $team, string $channel ): bool {
		return 1 === $team;
	}
	public function capable( int $user_id, string $capability ): bool {
		return in_array( $capability, $this->caps[ $user_id ] ?? array(), true );
	}
}

try {
	perf04_exec( $connection, "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	( new Schema( $db ) )->migrate();
	perf04_check( ( new Schema( $db ) )->ready(), 'esquema listo' );
	perf04_seed( $connection, $crypto, $prefix, 2000 );
	perf04_seed( $connection, $crypto, $prefix, 40, 2 ); // Otro equipo: no debe mover ninguna huella del equipo 1.
	$count = static fn( string $table, string $where = '1=1' ): int => (int) $connection->query( "SELECT COUNT(*) FROM {$prefix}bsc_chat_{$table} WHERE {$where}" )->fetch_row()[0];
	perf04_check( 2040 === $count( 'threads' ) && 10200 === $count( 'messages' ), 'siembra: 2.040 hilos y 10.200 mensajes' );

	$accounts = array(
		array(
			'channel' => 'whatsapp',
			'account' => 'acct-wa',
		),
		array(
			'channel' => 'instagram',
			'account' => 'acct-ig',
		),
	);
	$access     = new Perf04Access();
	$GLOBALS['perf04_clock'] = PERF04_BASE + 200000;
	$cursor_key = str_repeat( 'k', 40 );
	$caps_of    = static fn( int $id ): array => $access->caps[ $id ] ?? array();

	/**
	 * Arma el camino real como Module::routes. `$fast` activa la huella; sin ella es el camino anterior.
	 */
	$build = static function ( bool $fast ) use ( $db, $crypto, $accounts, $access, $cursor_key, $caps_of ): array {
		$GLOBALS['perf04_routes'] = array();
		$guard                    = new RequestGuard( new TeamPolicy( $access ), $db, new UnitOfWork( $db ), $crypto );
		$routes                   = new Routes( $guard );
		$reader                   = static fn( int $actor ): InboxReader => new InboxReader( $db, $crypto, 1, $actor, $accounts, static fn(): int => (int) $GLOBALS['perf04_clock'] );
		$who                      = static fn( int $id ): Actor => new Actor( $id, 1, $caps_of( $id ) );
		$queries                  = new InboxQueries(
			static fn( int $t, int $u, ?string $id = null, ?array $page = null ): array => $reader( $u )->threads( $t, $u, $id, null, $page ),
			static fn( int $t, string $id, ?int $before, int $limit, bool $notes ): array => array(),
			static fn( int $t, int $after, int $limit, bool $can_notes ): array => array(),
			static fn( int $t ): array => array(),
			$cursor_key,
			static fn( array $channels ): array => array(),
			static fn( array $ids ): array => array()
		);
		$new = static fn( string $class ): object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
		( new InboxController(
			$routes,
			$queries,
			$new( MarkRead::class ),
			$new( Transfer::class ),
			$new( SendReply::class ),
			$who,
			static fn( int $user, array $params, array $body ): array => array(
				'team'     => 1,
				'account'  => 1,
				'channel'  => 'whatsapp',
				'assignee' => null,
			),
			$fast ? static fn( Actor $a, array $filters ): ?string => ( new InboxRevision( $db, $crypto, 1, $a->id, $accounts, in_array( 'bsc_chat_assign', $a->capabilities, true ), static fn(): int => (int) $GLOBALS['perf04_clock'] ) )->tag( $filters ) : null
		) )->bind();
		$routes->register();
		return $GLOBALS['perf04_routes']['GET /threads'];
	};
	$slow = $build( false );
	$fast = $build( true );

	/**
	 * Una petición GET de la lista con cifras de coste.
	 *
	 * @param array<string,mixed> $route Ruta registrada.
	 * @param int                 $user Persona.
	 * @param array<string,mixed> $query Consulta.
	 * @param string              $match If-None-Match.
	 * @return array{status:int,etag:string,queries:int,decrypts:int,bytes:int,data:mixed,error:string}
	 */
	$get = static function ( array $route, int $user, array $query = array( 'limit' => '50' ), string $match = '' ) use ( $db ): array {
		$GLOBALS['perf04_user'] = $user;
		$db->queries            = 0;
		Perf04Crypto::$decrypts = 0;
		$response               = $route['callback']( new WP_REST_Request( $query, $match ) );
		$error                  = $response instanceof WP_Error ? $response->code : '';
		return array(
			'status'   => $response instanceof WP_Error ? (int) ( $response->data['status'] ?? 0 ) : $response->status,
			'etag'     => $response instanceof WP_Error ? '' : (string) ( $response->headers['ETag'] ?? '' ),
			'queries'  => $db->queries,
			'decrypts' => Perf04Crypto::$decrypts,
			'bytes'    => $response instanceof WP_Error || null === $response->data ? 0 : strlen( (string) json_encode( $response->data ) ),
			'data'     => $response instanceof WP_Error ? null : $response->data,
			'error'    => $error,
		);
	};

	// ---------------------------------------------------------- Medición: camino anterior y camino nuevo, página de 50 hilos.
	$before_first = $get( $slow, 7 );
	$before_again = $get( $slow, 7, array( 'limit' => '50' ), $before_first['etag'] );
	$after_first  = $get( $fast, 7 );
	$after_again  = $get( $fast, 7, array( 'limit' => '50' ), $after_first['etag'] );
	$line         = static fn( string $label, array $r ): string => sprintf( "MEDIDA %-44s http=%d consultas=%d descifrados=%d bytes=%d\n", $label, $r['status'], $r['queries'], $r['decrypts'], $r['bytes'] );
	fwrite( STDOUT, $line( 'antes · lectura completa (200)', $before_first ) . $line( 'antes · repetición con If-None-Match', $before_again ) . $line( 'después · lectura completa (200)', $after_first ) . $line( 'después · repetición con If-None-Match', $after_again ) );
	if ( $measure_only ) {
		exit( 0 );
	}

	// ---------------------------------------------------------- Criterio 1: 304 sin descifrado.
	perf04_check( 200 === $before_first['status'] && 304 === $before_again['status'], 'camino anterior: 200 y luego 304' );
	perf04_check( 50 === $before_again['decrypts'], 'camino anterior: el 304 aún descifraba 50 vistas previas (' . $before_again['decrypts'] . ')' );
	perf04_check( 200 === $after_first['status'] && '' !== $after_first['etag'] && 50 === count( $after_first['data']['items'] ), 'camino nuevo: 200 con ETag y 50 hilos' );
	perf04_check( 304 === $after_again['status'] && 0 === $after_again['decrypts'] && 0 === $after_again['bytes'], '304 sin descifrar ni enviar cuerpo' );
	perf04_check( $after_again['queries'] <= 1, 'el 304 cuesta como mucho una consulta agregada (' . $after_again['queries'] . ')' );
	perf04_check( $before_first['data'] === $after_first['data'], 'el cuerpo es idéntico con y sin huella' );
	perf04_check( $after_again['etag'] === $after_first['etag'], 'el 304 repite la etiqueta' );
	perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50' ), 'W/' . $after_first['etag'] )['status'], 'etiqueta débil aceptada' );
	perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50' ), '"otra", ' . $after_first['etag'] )['status'], 'lista de etiquetas aceptada' );
	perf04_check( 200 === $get( $fast, 7, array( 'limit' => '50' ), '"otra"' )['status'], 'etiqueta ajena: 200' );

	// ---------------------------------------------------------- Criterio 2: cada cambio visible rompe la etiqueta (sin avisos perdidos).
	$first_id = $after_first['data']['items'][0]['id'];
	$tail_id  = $after_first['data']['items'][49]['id'];
	$off_id   = sprintf( '%08x', 1999 ) . '-0000-4000-8000-' . sprintf( '%011d', 1999 ) . 'a'; // Fuera de la página 1.
	$stamp    = static fn( int $offset ): string => gmdate( 'Y-m-d H:i:s', PERF04_BASE + $offset ) . '.000000';
	$q        = static fn( string $sql ) => perf04_exec( $connection, $sql );
	$mutations = array(
		'mensaje nuevo de la clienta (secuencia y versión)' => static function () use ( $q, $prefix, $first_id, $stamp ): void {
			$q( "UPDATE {$prefix}bsc_chat_threads SET sequence_no=sequence_no+1,version=version+1,last_activity_at='" . $stamp( 300000 ) . "' WHERE id='{$first_id}'" );
			$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (1,'{$first_id}','message',NULL,2,'" . $stamp( 300000 ) . "')" );
		},
		'lectura de la persona (no leídos)' => static function () use ( $q, $prefix, $first_id ): void {
			$q( "INSERT INTO {$prefix}bsc_chat_reads (thread_id,agent_id,last_sequence) VALUES ('{$first_id}',7,3) ON DUPLICATE KEY UPDATE last_sequence=3" );
		},
		'cambio de responsable' => static function () use ( $q, $prefix, $tail_id ): void {
			$q( "UPDATE {$prefix}bsc_chat_threads SET owner_id=5,state='human',version=version+1 WHERE id='{$tail_id}'" );
		},
		'espera (waiting_since) distinta' => static function () use ( $q, $prefix, $first_id, $stamp ): void {
			$q( "UPDATE {$prefix}bsc_chat_threads SET waiting_since='" . $stamp( -9999 ) . "' WHERE id='{$first_id}'" );
		},
		'verificación de la identidad' => static function () use ( $q, $prefix, $first_id, $stamp ): void {
			$q( "UPDATE {$prefix}bsc_chat_identities i JOIN {$prefix}bsc_chat_threads t ON t.identity_id=i.id SET i.verified_at='" . $stamp( 1 ) . "' WHERE t.id='{$first_id}'" );
		},
		'aviso en el registro de cambios (entrega/carrito/pedido)' => static function () use ( $q, $prefix, $first_id, $stamp ): void {
			$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (1,'{$first_id}','delivery',NULL,3,'" . $stamp( 300001 ) . "')" );
		},
		'chat pospuesto (sale de la lista)' => static function () use ( $q, $prefix, $first_id ): void {
			$clock = (int) $GLOBALS['perf04_clock'];
			$q( "INSERT INTO {$prefix}bsc_chat_snoozes (thread_id,team_id,until_at,actor_id,created_at,woken_at,wake_reason) VALUES ('{$first_id}',1," . ( $clock + 3600 ) . ",7,{$clock},NULL,NULL)" );
		},
		'hilo nuevo en el ámbito' => static function () use ( $connection, $crypto, $prefix ): void {
			perf04_seed( $connection, $crypto, $prefix, 2001 );
		},
		'cambio fuera de la primera página' => static function () use ( $q, $prefix, $off_id ): void {
			$q( "UPDATE {$prefix}bsc_chat_threads SET version=version+1 WHERE id='{$off_id}'" );
		},
	);
	$mutations['paso de un minuto (ventana y nombres)'] = static function (): void {
		$GLOBALS['perf04_clock'] += 60;
	};
	$lost = 0;
	foreach ( $mutations as $label => $apply ) {
		$prior = $get( $fast, 7 );
		perf04_check( 200 === $prior['status'], "lectura previa a «{$label}»" );
		$old_slow = $get( $slow, 7 );
		$apply();
		$new_slow = $get( $slow, 7 );
		$changed  = $old_slow['data'] !== $new_slow['data'];
		$next     = $get( $fast, 7, array( 'limit' => '50' ), $prior['etag'] );
		if ( $changed && 304 === $next['status'] ) {
			++$lost;
		}
		perf04_check( ! ( $changed && 304 === $next['status'] ), "aviso perdido tras «{$label}»: la lista cambió y recibió 304" );
		perf04_check( $next['data'] === $new_slow['data'] || 304 === $next['status'], "«{$label}»: el cuerpo nuevo coincide con la lectura completa" );
		fwrite( STDOUT, sprintf( "  cambio «%s»: lista %s → http %d\n", $label, $changed ? 'cambió' : 'igual ', $next['status'] ) );
		$settled = $get( $fast, 7 );
		perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50' ), $settled['etag'] )['status'], "«{$label}»: tras el cambio vuelve a estabilizarse en 304" );
	}
	perf04_check( 0 === $lost, 'ningún cambio visible recibió 304' );

	// ---------------------------------------------------------- Criterio 3: aislamiento, filtros y permiso.
	$base = $get( $fast, 7 );
	$q( "UPDATE {$prefix}bsc_chat_threads SET version=version+5,state='waiting',waiting_since='" . $stamp( 5 ) . "',owner_id=NULL,reason='handoff' WHERE team_id=2 AND id LIKE '%b' LIMIT 3" );
	$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (2,NULL,'message',NULL,9,'" . $stamp( 5 ) . "')" );
	perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50' ), $base['etag'] )['status'], 'un cambio de otro equipo no mueve la huella' );
	$filtered = $get( $fast, 7, array( 'limit' => '50', 'channel' => 'whatsapp' ) );
	perf04_check( $filtered['etag'] !== $base['etag'] && 200 === $get( $fast, 7, array( 'limit' => '50', 'channel' => 'whatsapp' ), $base['etag'] )['status'], 'otro filtro, otra etiqueta' );
	perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50', 'channel' => 'whatsapp' ), $filtered['etag'] )['status'], 'el mismo filtro se estabiliza' );
	$next_page = $get( $fast, 7, array( 'limit' => '50', 'cursor' => (string) $base['data']['next_cursor'] ) );
	perf04_check( 200 === $next_page['status'] && $next_page['etag'] !== $base['etag'], 'otra página, otra etiqueta' );
	$agent = $get( $fast, 5 );
	perf04_check( 200 === $get( $fast, 5, array( 'limit' => '50' ), $base['etag'] )['status'] && $agent['etag'] !== $base['etag'], 'la etiqueta de una persona no sirve a otra' );
	perf04_check( 0 === count( array_diff( array_column( $agent['data']['items'], 'id' ), array_column( $get( $slow, 5 )['data']['items'], 'id' ) ) ), 'sin cambios en lo que ve cada persona' );

	$access->caps[7] = array( 'bsc_chat_read' ); // Pierde asignar: ve solo lo propio o sin responsable.
	$demoted         = $get( $fast, 7, array( 'limit' => '50' ), $base['etag'] );
	perf04_check( 200 === $demoted['status'] && $demoted['data'] === $get( $slow, 7 )['data'], 'si cambia el alcance de la persona, la etiqueta anterior no vale' );
	$access->caps[7] = array( 'bsc_chat_read', 'bsc_chat_assign' );

	$held = $get( $fast, 7 );
	$access->caps[7] = array();
	$revoked         = $get( $fast, 7, array( 'limit' => '50' ), $held['etag'] );
	perf04_check( 403 === $revoked['status'] && 0 === $revoked['decrypts'] && null === $revoked['data'], 'sin permiso de lectura: 403, nunca 304' );
	$access->caps[7]   = array( 'bsc_chat_read', 'bsc_chat_assign' );
	$access->active[7] = false;
	$closed            = $get( $fast, 7, array( 'limit' => '50' ), $held['etag'] );
	perf04_check( in_array( $closed['status'], array( 401, 403 ), true ) && null === $closed['data'], 'sesión caída: 401/403, nunca 304' );
	$access->active[7] = true;
	perf04_check( 304 === $get( $fast, 7, array( 'limit' => '50' ), $held['etag'] )['status'], 'al volver el permiso, la misma etiqueta vuelve a servir' );

	// Oráculo de visibilidad: un cambio que la persona no ve no mueve su huella.
	$hidden  = (string) $connection->query( "SELECT id FROM {$prefix}bsc_chat_threads WHERE team_id=1 AND owner_id=7 LIMIT 1" )->fetch_row()[0];
	$shown   = $get( $fast, 5 );
	$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (1,'{$hidden}','message',NULL,7,'" . $stamp( 6 ) . "')" );
	perf04_check( 304 === $get( $fast, 5, array( 'limit' => '50' ), $shown['etag'] )['status'], 'un cambio en un hilo de otro responsable, sin assign, no mueve la huella' );
	$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (1,'{$first_id}','note',NULL,8,'" . $stamp( 7 ) . "')" );
	perf04_check( 304 === $get( $fast, 5, array( 'limit' => '50' ), $shown['etag'] )['status'] && 304 === $get( $fast, 7, array( 'limit' => '50' ), $get( $fast, 7 )['etag'] )['status'], 'una nota no mueve la huella' );
	$q( "INSERT INTO {$prefix}bsc_chat_changes (team_id,thread_id,entity,ref_id,version,recorded_at) VALUES (1,'{$hidden}','message',NULL,9,'" . $stamp( 8 ) . "')" );
	perf04_check( 200 === $get( $fast, 7, array( 'limit' => '50' ), $get( $fast, 7 )['etag'] . 'x' )['status'], 'control: etiqueta ajena sigue dando 200' );

	// Búsqueda por texto: la huella cubre todo el ámbito y no repite la expresión del nombre visible.
	$text = $get( $fast, 7, array( 'limit' => '50', 'query' => 'clienta' ) );
	perf04_check( 200 === $text['status'] && $text['etag'] !== $base['etag'] && 304 === $get( $fast, 7, array( 'limit' => '50', 'query' => 'clienta' ), $text['etag'] )['status'], 'búsqueda: etiqueta propia y estable' );
	$q( "UPDATE {$prefix}bsc_chat_threads SET version=version+1 WHERE id='{$off_id}'" );
	perf04_check( 200 === $get( $fast, 7, array( 'limit' => '50', 'query' => 'clienta' ), $text['etag'] )['status'], 'búsqueda: un cambio del ámbito nunca recibe 304' );

	// Consulta inválida: responde el error de siempre, no 304.
	perf04_check( 400 === $get( $fast, 7, array( 'limit' => '99' ), $held['etag'] )['status'] || 422 === $get( $fast, 7, array( 'limit' => '99' ), $held['etag'] )['status'], 'consulta inválida no recibe 304' );

	// Un fallo de la huella no tumba la bandeja: se arma la página completa.
	$GLOBALS['perf04_routes'] = array();
	$broken_routes            = new Routes( new RequestGuard( new TeamPolicy( $access ), $db, new UnitOfWork( $db ), $crypto ) );
	$reader                   = static fn( int $actor ): InboxReader => new InboxReader( $db, $crypto, 1, $actor, $accounts, static fn(): int => (int) $GLOBALS['perf04_clock'] );
	$queries                  = new InboxQueries(
		static fn( int $t, int $u, ?string $id = null, ?array $page = null ): array => $reader( $u )->threads( $t, $u, $id, null, $page ),
		static fn( int $t, string $id, ?int $before, int $limit, bool $notes ): array => array(),
		static fn( int $t, int $after, int $limit, bool $can_notes ): array => array(),
		static fn( int $t ): array => array(),
		$cursor_key
	);
	$new                      = static fn( string $class ): object => ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	( new InboxController(
		$broken_routes,
		$queries,
		$new( MarkRead::class ),
		$new( Transfer::class ),
		$new( SendReply::class ),
		static fn( int $id ): Actor => new Actor( $id, 1, $access->caps[ $id ] ),
		static fn( int $user, array $params, array $body ): array => array(
			'team'     => 1,
			'account'  => 1,
			'channel'  => 'whatsapp',
			'assignee' => null,
		),
		static function (): ?string {
			throw new RuntimeException( 'huella no disponible' );
		}
	) )->bind();
	$broken_routes->register();
	$fallback = $get( $GLOBALS['perf04_routes']['GET /threads'], 7 );
	perf04_check( 200 === $fallback['status'] && 50 === count( $fallback['data']['items'] ), 'ante un fallo de la huella responde 200 completo' );
	perf04_check( 304 === $get( $GLOBALS['perf04_routes']['GET /threads'], 7, array( 'limit' => '50' ), $fallback['etag'] )['status'], 'y conserva el ETag por cuerpo de antes' );

	// ---------------------------------------------------------- Ráfaga: cada cambio llega en la siguiente lectura.
	$tag   = $get( $fast, 7 )['etag'];
	$burst = 0;
	for ( $n = 0; $n < 20; ++$n ) {
		$q( "UPDATE {$prefix}bsc_chat_threads SET sequence_no=sequence_no+1,version=version+1,last_activity_at='" . $stamp( 400000 + $n ) . "' WHERE id='{$tail_id}'" );
		$r = $get( $fast, 7, array( 'limit' => '50' ), $tag );
		perf04_check( 200 === $r['status'], "mensaje {$n} de la ráfaga visible en la siguiente lectura" );
		$tag = $r['etag'];
		++$burst;
	}
	perf04_check( 20 === $burst, 'ráfaga de 20 mensajes: 20 respuestas con datos' );
	fwrite( STDOUT, "PERF04 ok\n" );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'PERF04 falló: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	$tables = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}%'" );
	if ( $tables instanceof mysqli_result ) {
		foreach ( $tables->fetch_all() as $table ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
}
exit( $exit );
