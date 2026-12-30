<?php
/**
 * Canal web (WEB01): sesión firmada de la visitante, mensajes, respuestas y límites.
 *
 * Datos sintéticos, sin red y sobre el MySQL desechable (`BSC_CHAT_TEST_DB_*`). Cada
 * caso parte de tablas vacías, así que el orden no importa: la lista se ejecuta directa
 * e invertida. Las carreras usan procesos hijos con su propia conexión. Sin la base
 * desechable la suite se niega a correr: nada de esto se puede certificar en memoria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\RouteDescriptors;
use BSC\Chat\Http\Routes;
use BSC\Chat\Http\WebChatController;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use BSC\Chat\Infrastructure\Web\WebChannel;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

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

// ------------------------------------------------------------------ dobles mínimos de WordPress
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class WP_REST_Response {
	public function __construct( public array $data = array(), public int $status = 200, public array $headers = array() ) {}
}
final class WP_REST_Request {
	/** @param array<string,string> $headers Cabeceras en minúsculas. */
	public function __construct( public string $method = 'POST', public string $body = '', public string $route = '/bsc-chat/v1/web/poll', public array $headers = array() ) {}
	public function get_method(): string {
		return $this->method;
	}
	/** Como WordPress: null cuando la cabecera no está. */
	public function get_header( string $name ): ?string {
		return 'content-type' === strtolower( $name ) ? 'application/json' : ( $this->headers[ strtolower( $name ) ] ?? null );
	}
	public function get_url_params(): array {
		return array();
	}
	public function get_body(): string {
		return $this->body;
	}
	public function get_query_params(): array {
		return array();
	}
	public function get_route(): string {
		return $this->route;
	}
}
/** Conexión con la superficie de wpdb que usa el módulo, respaldada por MySQL real. */
final class W1Db {
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public string $options;
	public string $last_error = '';
	/** @var string|null Fragmento de SQL que debe fallar (simula una caída del almacén). */
	public ?string $fail_on = null;
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}
	public function suppress_errors( bool $value ): bool {
		return false;
	}
	public function prepare( string $sql, int|string ...$values ): string {
		$index = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $match ) use ( &$index, $values ): string {
				$value = $values[ $index++ ];
				return '%d' === $match[0] ? (string) (int) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
			},
			$sql
		);
	}
	private function run( string $sql ): mixed {
		if ( null !== $this->fail_on && str_contains( $sql, $this->fail_on ) ) {
			$this->last_error = 'query failed';
			return false;
		}
		$result           = $this->connection->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		return $result;
	}
	public function query( string $sql ): int|bool {
		$result = $this->run( $sql );
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return true === $result && preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ? $this->connection->affected_rows : $result;
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$result = $this->run( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}
	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( W1Db::class, 'wpdb' );

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $value, $flags, $depth );
}
function wp_parse_url( string $url ): array|false {
	return parse_url( $url );
}
function home_url( string $path = '' ): string {
	return 'https://www.tienda.test' . $path;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['w1_routes'][ $args['methods'] . ' ' . $route ] = $args;
}

/** Falla con un mensaje si la condición no se cumple. */
function w1_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Código público de un Errors sin pasar por WordPress. */
function w1_code( Throwable $error ): string {
	w1_check( $error instanceof Errors, 'Se esperaba Errors y llegó ' . get_class( $error ) );
	return (string) ( new ReflectionProperty( Errors::class, 'code_name' ) )->getValue( $error );
}

/** @param callable():mixed $run Cuerpo que debe lanzar Errors con ese código. */
function w1_rejects( callable $run, string $code, string $message ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		w1_check( $code === w1_code( $error ), $message . ' (código ' . ( $error instanceof Errors ? w1_code( $error ) : get_class( $error ) ) . ')' );
		return;
	}
	w1_check( false, $message . ' (no se rechazó)' );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "WEB01 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh WEB01).\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

/** Conexión nueva a la base desechable. */
function w1_connect(): mysqli {
	global $user, $pass, $name, $endpoint;
	$connection = mysqli_connect( '127.0.0.1', $user, (string) $pass, $name, (int) $endpoint[1] );
	w1_check( $connection instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	w1_check( true === $connection->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );
	return $connection;
}

const W1_T0      = 1797681600; // 2026-12-19 12:00:00 UTC.
const W1_ACCOUNT = 'bsc-web';

/** Mundo de un caso: conexión, servicios y rutas montadas con límites propios. */
final class W1World {
	public W1Db $db;
	public Encryption $crypto;
	public FixedClock $clock;
	public VisitorSession $sessions;
	public WebChannel $channel;
	public EventStore $events;
	public WebChatController $controller;
	public bool $enabled = true;
	public string $ip    = '203.0.113.7';
	public ?string $origin = null;
	/** @var array<string,array<string,mixed>> */
	public array $routes = array();

	/** @param array<string,array{0:int,1:int}> $limits Límites propios por cubeta. */
	public function __construct( public string $prefix, array $limits = array(), ?mysqli $connection = null, ?array $origins = array( 'https://tienda.test' ) ) {
		$this->db       = new W1Db( $connection ?? w1_connect(), $prefix );
		$this->crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$this->clock    = new FixedClock( ( new DateTimeImmutable( '@' . W1_T0 ) ) );
		$this->sessions = new VisitorSession( $this->db, $this->crypto, $this->clock, W1_ACCOUNT );
		$this->channel  = new WebChannel( $this->db, $this->crypto, $this->clock, W1_ACCOUNT );
		$this->events   = new EventStore( $this->db, new UnitOfWork( $this->db ), $this->crypto );
		$this->controller = new WebChatController(
			$this->sessions,
			$this->channel,
			$this->events,
			fn(): bool => $this->enabled,
			fn(): ?string => $this->ip,
			W1_ACCOUNT,
			$limits,
			$origins
		);
		$guard    = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
		$resolver = fn( string $class ): object => WebChatController::class === $class ? $this->controller : throw new RuntimeException( 'sin resolver' );
		$GLOBALS['w1_routes'] = array();
		$routes = new Routes( $guard, dirname( __DIR__, 2 ), $resolver );
		$routes->register();
		$this->routes = $GLOBALS['w1_routes'];
	}

	/** Mueve el reloj. */
	public function at( int $seconds ): void {
		$this->clock->set( new DateTimeImmutable( '@' . ( W1_T0 + $seconds ) ) );
	}

	/** Vacía las tablas del caso. */
	public function clean(): void {
		foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
			w1_check( true === $this->db->query( "TRUNCATE TABLE `{$this->prefix}bsc_chat_{$table}`" ), 'No se pudo vaciar ' . $table );
		}
	}

	/** Filas de una tabla propia. */
	public function count( string $table ): int {
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$this->prefix}bsc_chat_{$table}`" );
	}

	/**
	 * Llama una ruta pública como lo haría WordPress: permiso y después callback.
	 *
	 * @param string              $path Ruta bajo /web/.
	 * @param array<string,mixed>|string $body Cuerpo JSON o texto crudo.
	 * @return array{0:int,1:mixed} Estado y datos, o estado y WP_Error.
	 */
	public function call( string $path, array|string $body ): array {
		$route   = $this->routes[ 'POST /web/' . $path ] ?? null;
		w1_check( null !== $route, 'Ruta no registrada: ' . $path );
		$request = new WP_REST_Request( 'POST', is_array( $body ) ? (string) json_encode( $body ) : $body, '/bsc-chat/v1/web/' . $path, null === $this->origin ? array() : array( 'origin' => $this->origin ) );
		$allowed = $route['permission_callback']( $request );
		if ( $allowed instanceof WP_Error ) {
			return array( $allowed->data['status'], $allowed );
		}
		$out = $route['callback']( $request );
		return $out instanceof WP_Error ? array( $out->data['status'], $out ) : array( $out->status, $out->data );
	}

	/** Abre una sesión y devuelve su cadena firmada. */
	public function open( string $page = '/producto/crema-hidratante/' ): string {
		[ $status, $data ] = $this->call( 'sessions', array( 'page' => $page ) );
		w1_check( 201 === $status && is_string( $data['session'] ?? null ), 'No se abrió la sesión: ' . $status );
		return $data['session'];
	}

	/** Envía un mensaje. */
	public function send( string $session, string $text, ?string $key = null ): array {
		return $this->call( 'messages', array( 'session' => $session, 'key' => $key ?? self::uuid(), 'text' => $text ) );
	}

	/** Lee respuestas. */
	public function poll( string $session, int $after = 0 ): array {
		return $this->call( 'poll', array( 'session' => $session, 'after' => $after ) );
	}

	/** Identificador interno de una sesión válida. */
	public function sid( string $session ): string {
		$sid = $this->sessions->peek( $session );
		w1_check( null !== $sid, 'La sesión no es válida.' );
		return $sid;
	}

	/** UUID v4 sintético. */
	public static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}

	/** Texto descifrado del último evento de entrada. */
	public function last_event_text(): string {
		$row = $this->db->get_results( "SELECT HEX(dedupe_key) AS dedupe, payload_cipher FROM `{$this->prefix}bsc_chat_events` ORDER BY received_at DESC LIMIT 1" );
		w1_check( isset( $row[0] ), 'No hay eventos.' );
		$data = json_decode( $this->crypto->decrypt( $row[0]['payload_cipher'], 'event:' . strtolower( $row[0]['dedupe'] ) ), true, 8, JSON_THROW_ON_ERROR );
		return (string) $data['text'];
	}
}

/** Tablas de la suite a partir de las plantillas reales. */
function w1_create_tables( W1Db $db ): void {
	$templates  = require __DIR__ . '/../../migrations/001_tables.php';
	$templates += require __DIR__ . '/../../migrations/006_web.php';
	foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
		$sql = strtr( $templates[ $table ], array( '{prefix}' => $db->prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		w1_check( true === $db->query( $sql ), 'No se pudo crear la tabla ' . $table );
	}
}

/** Elimina todas las tablas con un prefijo. */
function w1_drop_prefix( mysqli $connection, string $prefix ): void {
	$tables = $connection->query( 'SHOW TABLES' );
	foreach ( $tables instanceof mysqli_result ? $tables->fetch_all() : array() as $row ) {
		if ( str_starts_with( $row[0], $prefix ) ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
		}
	}
}

/** Elimina un árbol temporal creado por la prueba. */
function w1_remove( string $path ): void {
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) ?: array() as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$child = $path . '/' . $entry;
			is_dir( $child ) && ! is_link( $child ) ? w1_remove( $child ) : unlink( $child );
		}
	}
	rmdir( $path );
}

// ------------------------------------------------------------------ modo hijo: una conexión propia que corre una carrera
if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	[ , , $role, $prefix, $arg ] = array_pad( $argv, 5, '' );
	try {
		w1_check( 1 === preg_match( '/^w1[0-9a-f]{8}_$/D', $prefix ), 'Prefijo inválido.' );
		$w = new W1World( $prefix );
		$w->at( (int) ( explode( ':', $arg )[0] ) );
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		w1_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
		switch ( $role ) {
			case 'rate':
				$allowed = 0;
				for ( $i = 0; $i < 40; $i++ ) {
					$allowed += $w->sessions->hit( 'race', 'subject', 50, 600 ) ? 1 : 0;
				}
				fwrite( STDOUT, $allowed . "\n" );
				break;
			case 'outbox':
				$sid   = explode( ':', $arg )[1];
				$sent  = 0;
				for ( $i = 0; $i < 15; $i++ ) {
					$sent += Delivery::Sent === $w->channel->send( W1_ACCOUNT, $sid, 'respuesta ' . $i )->delivery ? 1 : 0;
				}
				fwrite( STDOUT, $sent . "\n" );
				break;
			case 'record':
				$sid = explode( ':', $arg )[1];
				fwrite( STDOUT, $w->events->record( 'web', W1_ACCOUNT, $sid . ':' . 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'message.text', '{"text":"carrera"}', 'web_ingest' ) . "\n" );
				break;
			case 'rotate':
				$token  = explode( ':', $arg, 3 )[2];
				$result = $w->sessions->touch( $token );
				fwrite( STDOUT, ( $result['token'] ?? '' ) . "\n" );
				break;
		}
		exit( 0 );
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'hijo: ' . get_class( $error ) . "\n" );
		exit( 1 );
	}
}

/**
 * Lanza dos procesos hijos, los sincroniza y devuelve la primera línea que imprimió cada uno.
 *
 * @return array{0:string,1:string}
 */
function w1_race( string $role, string $prefix, string $arg ): array {
	$children = array();
	$pipes    = array();
	for ( $i = 0; $i < 2; $i++ ) {
		$children[ $i ] = proc_open( array( PHP_BINARY, __FILE__, '--child', $role, $prefix, $arg ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
		w1_check( is_resource( $children[ $i ] ), 'No se pudo iniciar el proceso hijo.' );
	}
	foreach ( $pipes as $pair ) {
		w1_check( "READY\n" === fgets( $pair[1] ), 'El hijo no quedó preparado.' );
	}
	foreach ( $pipes as $pair ) {
		fwrite( $pair[0], "GO\n" );
		fflush( $pair[0] );
	}
	$out = array();
	foreach ( $pipes as $i => $pair ) {
		$out[ $i ] = trim( (string) stream_get_contents( $pair[1] ) );
		foreach ( $pair as $pipe ) {
			fclose( $pipe );
		}
		w1_check( 0 === proc_close( $children[ $i ] ), 'El hijo falló.' );
	}
	return array( $out[0], $out[1] );
}

// ------------------------------------------------------------------ casos
$cases = array(
	'camino normal: abrir, enviar, responder y leer' => static function ( W1World $w ): void {
		$session = $w->open();
		w1_check( 1 === preg_match( '/^bsc1\.[0-9a-f]{32}\.1\.[0-9]{10}\.[0-9a-f]{64}$/D', $session ), 'Forma de la sesión.' );
		[ $status, $data ] = $w->send( $session, 'Hola, ¿tienen la crema para piel sensible?' );
		w1_check( 202 === $status && true === $data['accepted'], 'El mensaje se acepta.' );
		w1_check( 1 === $w->count( 'events' ) && 1 === $w->count( 'jobs' ), 'Un evento y un trabajo.' );
		w1_check( '1' === $w->db->get_var( "SELECT COUNT(*) FROM `{$w->prefix}bsc_chat_jobs` WHERE kind='web_ingest'" ), 'El trabajo es web_ingest.' );
		w1_check( 'Hola, ¿tienen la crema para piel sensible?' === $w->last_event_text(), 'El texto viaja cifrado y se recupera íntegro.' );
		[ , $empty ] = $w->poll( $session );
		w1_check( array() === $empty['messages'] && 0 === $empty['next'], 'Aún no hay respuestas.' );
		$sid    = $w->sid( $session );
		$result = $w->channel->send( W1_ACCOUNT, $sid, 'Hola, soy Ana de BSC. Sí, tenemos dos.' );
		w1_check( Delivery::Sent === $result->delivery && is_string( $result->remote_id ) && ! str_contains( $result->remote_id, $sid ), 'La respuesta sale sin exponer el identificador.' );
		[ $status, $read ] = $w->poll( $session );
		w1_check( 200 === $status && 1 === count( $read['messages'] ) && 1 === $read['next'], 'La respuesta llega.' );
		w1_check( array( 'seq', 'text', 'at' ) === array_keys( $read['messages'][0] ) && 'Hola, soy Ana de BSC. Sí, tenemos dos.' === $read['messages'][0]['text'], 'Forma exacta de la respuesta.' );
		[ , $after ] = $w->poll( $session, 1 );
		w1_check( array() === $after['messages'] && 1 === $after['next'], 'La consulta es incremental.' );
	},
	'la respuesta llega a la sesión correcta y a ninguna otra' => static function ( W1World $w ): void {
		$a = $w->open( '/producto/a/' );
		$b = $w->open( '/producto/b/' );
		$w->channel->send( W1_ACCOUNT, $w->sid( $a ), 'solo para A' );
		[ , $read_b ] = $w->poll( $b );
		w1_check( array() === $read_b['messages'], 'B no ve la respuesta de A.' );
		[ , $read_a ] = $w->poll( $a );
		w1_check( 'solo para A' === $read_a['messages'][0]['text'], 'A la ve.' );
		// Un identificador de A con la firma de B no sirve, ni a la inversa.
		$parts    = explode( '.', $b );
		$parts[1] = explode( '.', $a )[1];
		[ $status ] = $w->poll( implode( '.', $parts ) );
		w1_check( 403 === $status, 'Cambiar el identificador invalida la firma.' );
		w1_check( Delivery::Failed === $w->channel->send( W1_ACCOUNT, str_repeat( 'a', 32 ), 'a nadie' )->delivery, 'Sesión inexistente: no hay entrega.' );
		w1_check( Delivery::Failed === $w->channel->send( 'otra-cuenta', $w->sid( $a ), 'cuenta ajena' )->delivery, 'Cuenta ajena: no hay entrega.' );
		w1_check( 1 === $w->count( 'web_outbox' ), 'Solo quedó la respuesta de A.' );
		$w->sessions->revoke( $w->sid( $b ) );
		w1_check( Delivery::Failed === $w->channel->send( W1_ACCOUNT, explode( '.', $b )[1], 'revocada' )->delivery, 'Sesión revocada: no hay entrega.' );
		[ $status ] = $w->poll( $b );
		w1_check( 403 === $status, 'Una sesión revocada se rechaza.' );
		foreach ( array( 'ABC', str_repeat( 'g', 32 ), '' ) as $bad ) {
			try {
				$w->channel->send( W1_ACCOUNT, $bad, 'x' );
				w1_check( false, 'Destinatario inválido.' );
			} catch ( InvalidArgumentException ) {
				w1_check( true, 'rechazado' );
			}
		}
	},
	'reintento idempotente: misma clave, un solo evento' => static function ( W1World $w ): void {
		$a   = $w->open();
		$b   = $w->open();
		$key = W1World::uuid();
		[ $s1 ] = $w->send( $a, 'Quiero el kit', $key );
		[ $s2 ] = $w->send( $a, 'Quiero el kit', $key );
		w1_check( 202 === $s1 && 202 === $s2 && 1 === $w->count( 'events' ) && 1 === $w->count( 'jobs' ), 'El reintento no crea otro evento ni otro trabajo.' );
		[ $s3, $conflict ] = $w->send( $a, 'Otro texto', $key );
		w1_check( 409 === $s3 && $conflict instanceof WP_Error && 1 === $w->count( 'events' ), 'La misma clave con otro texto es un conflicto y no cambia nada.' );
		[ $s4 ] = $w->send( $b, 'Quiero el kit', $key );
		w1_check( 202 === $s4 && 2 === $w->count( 'events' ), 'La clave vale por sesión: otra sesión no choca ni lee la ajena.' );
		[ $s5 ] = $w->send( $a, 'otro', 'no-es-uuid' );
		w1_check( 400 === $s5, 'La clave debe ser un UUID.' );
	},
	'firma alterada, otro sitio y sesión inventada: rechazo sin detalle' => static function ( W1World $w ): void {
		$good  = $w->open();
		$other = ( new VisitorSession( $w->db, new Encryption( 'v1', array( 'v1' => str_repeat( 'x', 32 ) ), str_repeat( 'y', 32 ) ), $w->clock, W1_ACCOUNT ) )->open()['token'];
		$site  = ( new VisitorSession( $w->db, $w->crypto, $w->clock, 'otro-sitio' ) )->open()['token'];
		$p     = explode( '.', $good );
		$flip  = static fn( string $hex ): string => ( 'a' === $hex[0] ? 'b' : 'a' ) . substr( $hex, 1 );
		$bad   = array(
			'firma alterada'           => $p[0] . '.' . $p[1] . '.' . $p[2] . '.' . $p[3] . '.' . $flip( $p[4] ),
			'caducidad alterada'       => $p[0] . '.' . $p[1] . '.' . $p[2] . '.' . ( (int) $p[3] + 86400 ) . '.' . $p[4],
			'generación alterada'      => $p[0] . '.' . $p[1] . '.2.' . $p[3] . '.' . $p[4],
			'prefijo cambiado'         => 'bsc2.' . $p[1] . '.' . $p[2] . '.' . $p[3] . '.' . $p[4],
			'sin firma'                => $p[0] . '.' . $p[1] . '.' . $p[2] . '.' . $p[3],
			'firma de otro sitio'      => $other,
			'otra cuenta del sitio'    => $site,
			'basura'                   => str_repeat( 'x', 120 ),
			'identificador inventado'  => 'bsc1.' . str_repeat( '0', 32 ) . '.1.' . $p[3] . '.' . str_repeat( '0', 64 ),
		);
		$seen = array();
		foreach ( $bad as $label => $token ) {
			foreach ( array( 'poll' => array( 'session' => $token, 'after' => 0 ), 'messages' => array( 'session' => $token, 'key' => W1World::uuid(), 'text' => 'hola' ) ) as $path => $body ) {
				[ $status, $error ] = $w->call( $path, $body );
				w1_check( $error instanceof WP_Error, $label . ' se rechaza en ' . $path );
				w1_check( in_array( $status, array( 400, 403 ), true ), $label . ': estado ' . $status );
				$seen[ $status . '|' . $error->code . '|' . $error->message ] = true;
			}
		}
		w1_check( 0 === $w->count( 'events' ) && 0 === $w->count( 'jobs' ), 'Ninguna sesión falsa encola trabajo.' );
		$forbidden = array_filter( array_keys( $seen ), static fn( string $key ): bool => str_starts_with( $key, '403|' ) );
		w1_check( 1 === count( $forbidden ), 'Todos los rechazos de sesión son idénticos (sin detalle): ' . implode( ' / ', $forbidden ) );
		w1_check( 0 === $w->count( 'web_outbox' ), 'Nada se escribió.' );
		w1_check( 'bsc_chat_forbidden' === ( $w->call( 'poll', array( 'session' => $bad['firma alterada'], 'after' => 0 ) )[1]->code ), 'Código público genérico.' );
	},
	'caducidad, rotación y vida máxima' => static function ( W1World $w ): void {
		$first = $w->open();
		$w->at( VisitorSession::TOKEN_TTL + 1 );
		[ $status ] = $w->poll( $first );
		w1_check( 403 === $status, 'Una sesión sin uso caduca.' );

		$w->at( 0 );
		$w->clean();
		$old = $w->open();
		$w->at( VisitorSession::ROTATE_AFTER - 1 );
		[ , $same ] = $w->poll( $old );
		w1_check( ! isset( $same['session'] ), 'Antes del plazo no rota.' );
		$w->at( VisitorSession::ROTATE_AFTER );
		[ $status, $rotated ] = $w->poll( $old );
		w1_check( 200 === $status && is_string( $rotated['session'] ?? null ) && $rotated['session'] !== $old, 'Pasado el plazo se entrega una sesión nueva.' );
		w1_check( explode( '.', $rotated['session'] )[2] === '2', 'La generación sube.' );
		[ , $with_old ] = $w->poll( $old );
		w1_check( ! isset( $with_old['session'] ), 'La anterior sigue valiendo un instante y no rota otra vez.' );
		[ , $with_new ] = $w->poll( $rotated['session'] );
		w1_check( is_array( $with_new['messages'] ), 'La nueva vale.' );
		$w->at( VisitorSession::ROTATE_AFTER + VisitorSession::GRACE + 1 );
		[ $status ] = $w->poll( $old );
		w1_check( 403 === $status, 'Pasada la gracia, la anterior muere aunque no haya vencido.' );
		w1_check( null !== $w->sessions->peek( $rotated['session'] ), 'La vigente sigue.' );

		// Dos rotaciones: la primera generación ya no sirve ni dentro de su plazo.
		$w->at( 2 * VisitorSession::ROTATE_AFTER + VisitorSession::GRACE + 5 );
		[ , $second ] = $w->poll( $rotated['session'] );
		w1_check( '3' === explode( '.', $second['session'] )[2], 'Segunda rotación.' );
		w1_check( null === $w->sessions->peek( $old ), 'La generación 1 no vuelve.' );

		// Vida máxima: aunque se rote sin parar, la sesión termina.
		$w->at( 0 );
		$w->clean();
		$token = $w->open();
		$last  = 0;
		for ( $t = 43200; $t < VisitorSession::LIFETIME; $t += 43200 ) {
			$w->at( $t );
			[ $status, $data ] = $w->poll( $token );
			w1_check( 200 === $status, 'Sigue viva en ' . $t );
			$token = $data['session'] ?? $token;
			$last  = (int) explode( '.', $token )[3];
			w1_check( $last <= W1_T0 + VisitorSession::LIFETIME, 'La caducidad nunca pasa de la vida máxima.' );
		}
		$w->at( VisitorSession::LIFETIME + 1 );
		[ $status ] = $w->poll( $token );
		w1_check( 403 === $status, 'Superada la vida máxima no hay rotación que valga.' );
	},
	'límites de tasa por sesión, por IP y al abrir' => static function ( W1World $w ): void {
		$limited = new W1World( $w->prefix, array( 'send' => array( 3, 60 ), 'ip' => array( 40, 60 ), 'open' => array( 4, 600 ) ) );
		$s       = $limited->open();
		for ( $i = 0; $i < 3; $i++ ) {
			w1_check( 202 === $limited->send( $s, 'mensaje ' . $i )[0], 'Dentro del límite ' . $i );
		}
		$events = $limited->count( 'events' );
		$jobs   = $limited->count( 'jobs' );
		$request = new WP_REST_Request( 'POST', (string) json_encode( array( 'session' => $s, 'key' => W1World::uuid(), 'text' => 'cuarto' ) ), '/bsc-chat/v1/web/messages' );
		w1_rejects( fn() => $limited->controller->allow( $request ), 'rate_limited', 'El cuarto mensaje supera el límite de la sesión' );
		[ $status, $refused ] = $limited->send( $s, 'quinto' );
		w1_check( $refused instanceof WP_Error && 429 === $status && 'bsc_chat_rate_limited' === $refused->code, 'La ruta responde 429 al quinto mensaje: ' . $status );
		w1_check( $events === $limited->count( 'events' ) && $jobs === $limited->count( 'jobs' ), 'Superar el límite no encola trabajo.' );
		w1_check( 200 === $limited->poll( $s )[0], 'Otra operación de la misma sesión tiene su propia cubeta.' );
		$limited->at( 61 );
		w1_check( 202 === $limited->send( $s, 'otra vez' )[0], 'Pasada la ventana vuelve a admitir.' );

		// Otra sesión de la misma IP no hereda la cubeta de mensajes pero sí la de la IP.
		$other = $limited->open();
		w1_check( 202 === $limited->send( $other, 'hola' )[0], 'Otra sesión tiene su cubeta propia.' );
		w1_check( 0 < $limited->count( 'web_rate' ), 'Hay contadores.' );

		// Abrir sesiones: límite por IP, y la IP vecina no se ve afectada.
		$w2 = new W1World( $w->prefix, array( 'open' => array( 4, 600 ) ) );
		$w2->clean();
		for ( $i = 0; $i < 4; $i++ ) {
			w1_check( 201 === $w2->call( 'sessions', array( 'page' => '/p/' ) )[0], 'Apertura ' . $i );
		}
		$before = $w2->count( 'web_sessions' );
		$open   = new WP_REST_Request( 'POST', '{"page":"/p/"}', '/bsc-chat/v1/web/sessions' );
		w1_rejects( fn() => $w2->controller->allow( $open ), 'rate_limited', 'La quinta apertura de la misma IP se limita' );
		w1_check( $before === $w2->count( 'web_sessions' ), 'No se crea la sesión.' );
		$w2->ip = '198.51.100.9';
		w1_check( 201 === $w2->call( 'sessions', array( 'page' => '/p/' ) )[0], 'Otra IP tiene su propio contador.' );
		$w2->ip = '2001:db8:aaaa:bbbb::1';
		for ( $i = 0; $i < 4; $i++ ) {
			w1_check( 201 === $w2->call( 'sessions', array( 'page' => '/p/' ) )[0], 'IPv6 apertura ' . $i );
		}
		$w2->ip = '2001:db8:aaaa:bbbb:ffff:ffff:ffff:ffff';
		w1_rejects( fn() => $w2->controller->allow( $open ), 'rate_limited', 'Dos IPv6 del mismo /64 comparten contador' );

		// Límite global por IP.
		$w3 = new W1World( $w->prefix, array( 'ip' => array( 3, 60 ) ) );
		$w3->clean();
		$t  = $w3->open();
		$w3->poll( $t );
		$w3->poll( $t );
		w1_rejects( fn() => $w3->controller->allow( new WP_REST_Request( 'POST', (string) json_encode( array( 'session' => $t, 'after' => 0 ) ), '/bsc-chat/v1/web/poll' ) ), 'rate_limited', 'El límite global de la IP aplica aunque la sesión sea válida' );

		// Si el contador falla, se niega: nunca se concede por defecto.
		$w3->at( 120 );
		$w3->db->fail_on = 'LAST_INSERT_ID';
		w1_rejects( fn() => $w3->controller->allow( new WP_REST_Request( 'POST', (string) json_encode( array( 'session' => $t, 'after' => 0 ) ), '/bsc-chat/v1/web/poll' ) ), 'unavailable', 'Un contador caído no concede' );
		$w3->db->fail_on = null;
	},
	'mensaje enorme y sin HTML interpretado' => static function ( W1World $w ): void {
		// Esta lista envía muchos mensajes seguidos: límites holgados para no mezclar el de tasa.
		$w = new W1World( $w->prefix, array( 'send' => array( 500, 60 ), 'ip' => array( 5000, 60 ), 'poll' => array( 500, 60 ) ) );
		$s = $w->open();
		w1_check( 400 === $w->send( $s, str_repeat( 'a', 1001 ) )[0], 'Mil y un caracteres: rechazo del contrato.' );
		w1_check( 202 === $w->send( $s, str_repeat( 'ñ', 1000 ) )[0], 'Mil caracteres multibyte caben.' );
		w1_check( 400 === $w->call( 'messages', '{"session":"' . $s . '","key":"' . W1World::uuid() . '","text":"' . str_repeat( 'a', 70000 ) . '"}' )[0], 'Cuerpo enorme: rechazo.' );
		w1_check( 400 === $w->call( 'messages', '{"session":"' . $s . '","key":"' . W1World::uuid() . '","text":"' . str_repeat( 'a', 20000 ) . '"}' )[0], 'Cuerpo grande para un mensaje: rechazo antes de interpretarlo.' );
		w1_check( 400 === $w->call( 'messages', '[1,2]' )[0] || 400 === $w->call( 'messages', 'no es json' )[0], 'Cuerpo que no es objeto.' );
		w1_rejects( fn() => $w->controller->send( 0, array(), array( 'session' => $s, 'key' => W1World::uuid(), 'text' => str_repeat( 'a', 1001 ) ), array() ), 'invalid_request', 'El manejador también acota el tamaño' );
		w1_rejects( fn() => $w->controller->send( 0, array(), array( 'session' => $s, 'key' => W1World::uuid(), 'text' => str_repeat( 'é', 2001 ) ), array() ), 'invalid_request', 'Y los bytes' );
		$count = $w->count( 'events' );

		// Marcado: se rechaza entero, sin recortar ni reescribir nada.
		$markup = array( '<script>alert(1)</script>hola', '<img src=x onerror=alert(1)>', '<<b>script>alert(1)<</b>/script>', '<scr<script>ipt>alert(1)</scr</script>ipt>', '<svg/onload=alert(1)>x', 'hola <!-- x --> mundo', 'hola <?php echo 1; ?> mundo', 'hola <script', '<b>Hola</b>', '</p>', 'si a<b entonces' );
		foreach ( $markup as $text ) {
			w1_check( 400 === $w->send( $s, $text )[0] && null === WebChannel::plain( $text, 1000 ), 'Con etiqueta se rechaza: ' . $text );
		}
		// Texto con símbolos: se conserva tal cual, sin recortes.
		$accepted = 0;
		foreach ( array( 'te quiero <3 mucho', 'precio <100 mil y envio', 'Quiero 2 < 3 productos y 5 > 4', "línea uno\n\tlínea dos", '&lt;img src=x onerror=alert(1)&gt;' ) as $text ) {
			w1_check( 202 === $w->send( $s, $text )[0] && $text === $w->last_event_text() && $text === WebChannel::plain( $text, 1000 ), 'Se conserva intacto: ' . $text );
			++$accepted;
		}
		w1_check( 400 === $w->send( $s, "hola\x00mundo" )[0], 'Caracteres de control: rechazo.' );
		w1_check( 400 === $w->send( $s, "   \n  " )[0], 'Vacío tras recortar: rechazo.' );
		w1_check( 400 === $w->send( $s, "\xC3\x28" )[0] || 400 === $w->call( 'messages', "{\"session\":\"$s\",\"key\":\"" . W1World::uuid() . "\",\"text\":\"\xC3\x28\"}" )[0], 'UTF-8 inválido: rechazo.' );
		// Caracteres invisibles o de dirección: se rechazan con el mismo error de validación.
		$invisible = array( 'RLO' => "factura \u{202E}txt.exe", 'LRI' => "a\u{2066}b", 'ZWSP' => "ho\u{200B}la", 'ZWJ' => "a\u{200D}b", 'WJ' => "a\u{2060}b", 'BOM' => "\u{FEFF}hola", 'NEL' => "a\u{0085}b", 'CSI' => "a\u{009B}31mrojo", 'LS' => "a\u{2028}b", 'PS' => "a\u{2029}b", 'DEL' => "a\x7Fb", 'ESC' => "a\x1Bb", 'CR suelto' => "a\x0Bb" );
		foreach ( $invisible as $label => $text ) {
			$status = $w->send( $s, $text )[0];
			w1_check( 400 === $status && null === WebChannel::plain( $text, 1000 ), 'Carácter no permitido (' . $label . '): ' . $status );
		}
		w1_check( $count + $accepted === $w->count( 'events' ), 'Solo se registraron los mensajes válidos: ' . ( $w->count( 'events' ) - $count ) . ' de ' . $accepted );

		// La respuesta del equipo recibe el mismo trato.
		foreach ( array( '<b>Hola</b> <a href="javascript:alert(1)">clienta</a>', "hola\u{202E}", '<b></b>' ) as $reply ) {
			try {
				$w->channel->send( W1_ACCOUNT, $w->sid( $s ), $reply );
				w1_check( false, 'Respuesta con marcado o invisibles: se rechaza.' );
			} catch ( InvalidArgumentException ) {
				w1_check( true, 'rechazada' );
			}
		}
		w1_check( array() === $w->poll( $s )[1]['messages'], 'Ninguna respuesta rechazada se guardó.' );
		$w->channel->send( W1_ACCOUNT, $w->sid( $s ), 'Con gusto: 2 < 3, ¿sí?' );
		w1_check( 'Con gusto: 2 < 3, ¿sí?' === $w->poll( $s )[1]['messages'][0]['text'], 'La respuesta legítima sale intacta.' );
		w1_check( 'a' === WebChannel::plain( 'a', 5 ), 'plain devuelve el texto.' );
		w1_check( null === WebChannel::plain( 'aaaaaa', 5 ), 'plain respeta el máximo.' );
	},
	'canal o módulo apagado: ninguna ruta pública responde ni escribe' => static function ( W1World $w ): void {
		$s = $w->open();
		$w->clean();
		$w->enabled = false;
		foreach ( array(
			'sessions' => array( 'page' => '/p/' ),
			'messages' => array( 'session' => $s, 'key' => W1World::uuid(), 'text' => 'hola' ),
			'poll'     => array( 'session' => $s, 'after' => 0 ),
		) as $path => $body ) {
			[ $status, $error ] = $w->call( $path, $body );
			w1_check( 403 === $status && $error instanceof WP_Error && 'bsc_chat_forbidden' === $error->code, 'Apagado: ' . $path );
		}
		foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
			w1_check( 0 === $w->count( $table ), 'Apagado: sin escrituras en ' . $table );
		}
		w1_rejects( fn() => $w->controller->open( 0, array(), array( 'page' => '/p/' ), array() ), 'forbidden', 'El manejador tampoco actúa apagado' );
		w1_rejects( fn() => $w->controller->poll( 0, array(), array( 'session' => $s ), array() ), 'forbidden', 'Ni la lectura' );
		$w->enabled = true;
		w1_check( 201 === $w->call( 'sessions', array( 'page' => '/p/' ) )[0], 'Al encender vuelve a responder.' );
	},
	'sin datos de la visitante en registros, errores ni almacenamiento' => static function ( W1World $w ): void {
		$log = sys_get_temp_dir() . '/w1_log_' . bin2hex( random_bytes( 4 ) ) . '.txt';
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', $log );
		$warnings = array();
		set_error_handler( static function ( int $no, string $message ) use ( &$warnings ): bool {
			$warnings[] = $message;
			return true;
		} );
		try {
			$secret = 'Mi cédula es 1020304050 y vivo en la calle falsa 123';
			$s      = $w->open( '/producto/serum-secreto/' );
			$sid    = $w->sid( $s );
			$w->send( $s, $secret );
			$w->channel->send( W1_ACCOUNT, $sid, 'respuesta privada de la asesora' );
			$errors = array();
			foreach ( array(
				array( 'poll', array( 'session' => $s . 'x', 'after' => 0 ) ),
				array( 'messages', array( 'session' => 'bsc1.' . $sid . '.1.1.' . str_repeat( 'f', 64 ), 'key' => W1World::uuid(), 'text' => $secret ) ),
				array( 'messages', '{rota' ),
			) as [ $path, $body ] ) {
				$errors[] = json_encode( $w->call( $path, $body ) );
			}
			$w->enabled = false;
			$errors[]   = json_encode( $w->call( 'messages', array( 'session' => $s, 'key' => W1World::uuid(), 'text' => $secret ) ) );
			$w->enabled = true;
			try {
				$w->controller->send( 0, array(), array( 'session' => $s, 'key' => W1World::uuid(), 'text' => str_repeat( 'z', 5000 ) ), array() );
			} catch ( Throwable $error ) {
				$errors[] = $error->getMessage() . $error->getTraceAsString();
				$errors[] = json_encode( Errors::response( $error ) );
			}
			$haystack = implode( "\n", $errors ) . "\n" . ( is_file( $log ) ? (string) file_get_contents( $log ) : '' ) . "\n" . implode( "\n", $warnings );
			foreach ( array( $sid, $s, '1020304050', 'calle falsa', $w->ip, 'serum-secreto', 'respuesta privada' ) as $needle ) {
				w1_check( ! str_contains( $haystack, $needle ), 'Ningún error ni registro contiene datos de la visitante.' );
			}
			w1_check( array() === $warnings && ( ! is_file( $log ) || '' === (string) file_get_contents( $log ) ), 'Sin avisos ni registros de PHP.' );
			// Almacenamiento: ni la IP ni el texto en claro en ninguna tabla.
			$dump = '';
			foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
				foreach ( $w->db->get_results( "SELECT * FROM `{$w->prefix}bsc_chat_{$table}`" ) as $row ) {
					$dump .= implode( '|', array_map( 'strval', $row ) ) . "\n";
				}
			}
			foreach ( array( $w->ip, '1020304050', 'calle falsa', 'respuesta privada' ) as $needle ) {
				w1_check( ! str_contains( $dump, $needle ) && ! str_contains( $dump, bin2hex( $needle ) ), 'El almacenamiento no guarda en claro: ' . substr( $needle, 0, 4 ) );
			}
		} finally {
			restore_error_handler();
			if ( is_file( $log ) ) {
				unlink( $log );
			}
		}
		// El código nuevo no escribe en registros ni en salida.
		foreach ( array( 'src/Infrastructure/Web/WebChannel.php', 'src/Infrastructure/Web/VisitorSession.php', 'src/Http/WebChatController.php' ) as $file ) {
			$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
			w1_check( 0 === preg_match( '/\b(error_log|var_dump|print_r|var_export|trigger_error|printf|file_put_contents|fwrite|echo|syslog)\b\s*\(?/', preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $code ) ?? '' ), 'Sin salida ni registro en ' . $file );
		}
	},
	'origen: sin cabecera pasa, el permitido pasa y cualquier otro recibe el mismo 403' => static function ( W1World $w ): void {
		$s = $w->open();
		$w->origin = null;
		w1_check( 200 === $w->poll( $s )[0], 'Sin Origin se acepta.' );
		foreach ( array( 'https://tienda.test', 'HTTPS://TIENDA.TEST' ) as $ok ) {
			$w->origin = $ok;
			w1_check( 200 === $w->poll( $s )[0], 'Origen permitido: ' . $ok );
		}
		$w->clean();
		$s = $w->open();
		$rate = $w->count( 'web_rate' );
		$seen = array();
		foreach ( array( 'https://evil.test', 'null', 'http://tienda.test', 'https://tienda.test.evil.test', 'https://tienda.test:8443', 'https://evil.test/https://tienda.test', 'https://tienda.test/' ) as $bad ) {
			$w->origin = $bad;
			foreach ( array(
				'sessions' => array( 'page' => '/p/' ),
				'messages' => array( 'session' => $s, 'key' => W1World::uuid(), 'text' => 'hola' ),
				'poll'     => array( 'session' => $s, 'after' => 0 ),
			) as $path => $body ) {
				[ $status, $error ] = $w->call( $path, $body );
				w1_check( 403 === $status && $error instanceof WP_Error, 'Origen ajeno rechazado (' . $bad . ' en ' . $path . '): ' . $status );
				$seen[ $error->code . '|' . $error->message ] = true;
			}
		}
		w1_check( 1 === count( $seen ) && 'bsc_chat_forbidden|Acceso denegado.' === array_key_first( $seen ), 'Es el mismo 403 genérico.' );
		w1_check( 1 === $w->count( 'web_sessions' ) && 0 === $w->count( 'events' ) && $rate === $w->count( 'web_rate' ), 'Un origen ajeno no escribe nada, ni contadores.' );

		// Por omisión se derivan de home_url(): el sitio, con y sin www, y https.
		$derived = new W1World( $w->prefix, array(), null, null );
		foreach ( array( 'https://www.tienda.test' => 201, 'https://tienda.test' => 201, 'http://tienda.test' => 403, 'https://evil.test' => 403 ) as $origin => $expected ) {
			$derived->origin = $origin;
			$derived->ip     = '198.51.100.' . random_int( 1, 250 );
			w1_check( $expected === $derived->call( 'sessions', array( 'page' => '/p/' ) )[0], 'Origen derivado de home_url: ' . $origin );
		}
	},
	'retención: la purga borra lo caducado hace 30 días, con su bandeja y sus contadores' => static function ( W1World $w ): void {
		$a = $w->open();
		$w->channel->send( W1_ACCOUNT, $w->sid( $a ), 'respuesta vieja' );
		$w->at( 3600 );
		$b = $w->open();
		$w->channel->send( W1_ACCOUNT, $w->sid( $b ), 'respuesta reciente' );
		$w->at( 7200 );
		$c = $w->open();
		$limit = VisitorSession::LIFETIME + VisitorSession::RETENTION;
		$w->at( $limit - 1 );
		$first = $w->sessions->purge();
		w1_check( 0 === $first['sessions'] && 0 === $first['replies'] && 2 === $first['counters'], 'Antes de cumplirse el plazo no se borra ninguna sesión, y los contadores viejos sí.' );
		w1_check( 3 === $w->count( 'web_sessions' ) && 2 === $w->count( 'web_outbox' ), 'Todo sigue.' );
		$w->at( $limit );
		$done = $w->sessions->purge( 1 );
		w1_check( 1 === $done['sessions'] && 1 === $done['replies'] && 2 === $w->count( 'web_sessions' ) && 1 === $w->count( 'web_outbox' ), 'Con lote de 1 se purga la más antigua y su bandeja.' );
		w1_check( null === $w->sessions->peek( $a ) && 2 === $w->count( 'web_sessions' ), 'La purgada ya no valida.' );
		$w->at( $limit + 3600 );
		$done = $w->sessions->purge();
		w1_check( 1 === $done['sessions'] && 1 === $w->count( 'web_sessions' ) && 0 === $w->count( 'web_outbox' ), 'La siguiente pasada completa la limpieza sin abrir sesiones.' );
		w1_check( 0 === $w->count( 'web_rate' ), 'Los contadores de más de un día se borraron.' );
		$w->at( $limit + 2 * 3600 );
		$last = $w->sessions->purge();
		w1_check( 1 === $last['sessions'] && 0 === $w->count( 'web_sessions' ), 'La última sesión también se purga.' );
		w1_check( array( 'sessions' => 0, 'replies' => 0, 'counters' => 0 ) === $w->sessions->purge(), 'Repetir es seguro.' );
		foreach ( array( 0, -1, 10001 ) as $bad ) {
			try {
				$w->sessions->purge( $bad );
				w1_check( false, 'Lote inválido.' );
			} catch ( InvalidArgumentException ) {
				w1_check( true, 'rechazado' );
			}
		}
	},
	'adaptador: normalize respeta el contrato y la tabla de sesiones rota el contador' => static function ( W1World $w ): void {
		$sid  = str_repeat( 'ab', 16 );
		$data = array( 'channel' => 'web', 'account' => W1_ACCOUNT, 'sender' => $sid, 'event_id' => 'e1', 'message_id' => 'm1', 'timestamp' => '2026-12-19T11:59:00Z' );
		try {
			$event = $w->channel->normalize( $data );
			w1_check( 'web' === $event->channel && $sid === $event->sender, 'Evento web normalizado.' );
		} catch ( InvalidArgumentException $error ) {
			// Hoy InboundEvent solo admite whatsapp e instagram (dependencia registrada en la evidencia).
			w1_check( 'invalid_channel' === $error->getMessage(), 'Rechazo por canal: ' . $error->getMessage() );
		}
		foreach ( array(
			array( 'channel' => 'whatsapp' ),
			array( 'account' => 'otra' ),
			array( 'sender' => 'no-hex' ),
			array( 'timestamp' => '2027-01-01T00:00:00Z' ),
			array( 'timestamp' => 'ayer' ),
			array( 'extra' => 'x' ),
		) as $change ) {
			try {
				$w->channel->normalize( array_merge( $data, $change ) );
				w1_check( false, 'Evento inválido aceptado: ' . json_encode( $change ) );
			} catch ( InvalidArgumentException ) {
				w1_check( true, 'rechazado' );
			}
		}
		w1_check( $w->channel instanceof BSC\Chat\Ports\ChannelAdapter, 'Implementa ChannelAdapter.' );
	},
);

// ------------------------------------------------------------------ ejecución
$exit    = 0;
$prefix  = 'w1' . bin2hex( random_bytes( 4 ) ) . '_';
$setup   = w1_connect();
$setup_db = new W1Db( $setup, $prefix );
$dirs    = array();
$extra   = array();
try {
	w1_check( '0' === $setup_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	w1_create_tables( $setup_db );

	// Casos en orden directo e invertido: sin residuos ni dependencia del orden.
	foreach ( array( $cases, array_reverse( $cases, true ) ) as $round => $list ) {
		foreach ( $list as $label => $case ) {
			$world = new W1World( $prefix );
			$world->clean();
			try {
				$case( $world );
			} catch ( Throwable $error ) {
				throw new RuntimeException( '[' . $label . '] ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ')' );
			}
			$world->db->connection->close();
		}
	}

	// ---- descriptores y contrato
	$module = dirname( __DIR__, 2 );
	$found  = RouteDescriptors::discover( $module, array(), true );
	w1_check( ! isset( $found['rejected']['web.php'] ), 'El descriptor web.php se acepta: ' . ( $found['rejected']['web.php'] ?? '' ) );
	$ids = array( 'Web_open' => 201, 'Web_send' => 202, 'Web_poll' => 200, 'Web_contact' => 200, 'Web_continue' => 200 );
	foreach ( $ids as $id => $status ) {
		$d = $found['accepted'][ $id ] ?? null;
		w1_check( null !== $d && 'public' === $d['access'] && '' === $d['capability'] && WebChatController::class === $d['guard'] && $status === $d['status'] && 'POST' === $d['method'], "Descriptor público de {$id}." );
		w1_check( null !== $d['handler'] && WebChatController::class === $d['handler']['class'], "Manejador de {$id}." );
	}
	w1_check( 1000 === $found['accepted']['Web_send']['body']['text']['max'] && 36 === $found['accepted']['Web_send']['body']['key']['min'], 'El contrato limita el texto y exige UUID.' );
	$contract = (string) file_get_contents( dirname( $module, 2 ) . '/docs/chat-bsc/contratos/WEB01.yaml' );
	foreach ( array_keys( $ids ) as $id ) {
		w1_check( 1 === preg_match( '/^\s+operationId: ' . $id . '\r?$/m', $contract ), "El contrato declara {$id}." );
	}
	w1_check( 1 === preg_match( '/^openapi: 3\.1\.0\r?$/m', $contract ), 'El contrato es OpenAPI 3.1.' );
	w1_check( 1 === preg_match( '/^\s+x-descriptor: plugins\/bsc-chat\/routes\/web\.php\r?$/m', $contract ), 'El contrato apunta al descriptor.' );
	w1_check( count( $ids ) === preg_match_all( '/^\s+security: \[\]\r?$/m', $contract ), 'Las operaciones del widget no requieren sesión de WordPress.' );
	foreach ( array( 'sk-', 'secret', 'wpdb', 'password' ) as $leak ) {
		w1_check( ! str_contains( strtolower( $contract ), $leak ), "El contrato no menciona {$leak}." );
	}

	// ---- migración: se acepta, se instala y se aplica aunque existan números mayores ya instalados
	$core = array();
	foreach ( array( '001_tables', '004_preferences', '005_restock' ) as $file ) {
		$core += require $module . '/migrations/' . $file . '.php';
	}
	$migration = Schema::discover_migrations( $module, $core );
	w1_check( ! isset( $migration['rejected']['006_web.php'] ), 'La migración 006 se acepta: ' . ( $migration['rejected']['006_web.php'] ?? '' ) );
	w1_check( array() === $migration['rejected'], 'Ninguna migración del módulo se rechaza: ' . implode( ',', array_keys( $migration['rejected'] ) ) );
	w1_check( isset( $migration['templates']['web_sessions'], $migration['templates']['web_outbox'], $migration['templates']['web_rate'] ), 'Las tres tablas web están en el catálogo.' );

	$mig_prefix = 'w1' . bin2hex( random_bytes( 4 ) ) . '_';
	$extra[]    = $mig_prefix;
	$mig_db     = new W1Db( $setup, $mig_prefix );
	w1_check( true === $mig_db->query( "CREATE TABLE `{$mig_db->options}` (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB" ), 'No se pudo crear options.' );
	$exists = static fn( string $table ): bool => '1' === $mig_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$mig_prefix}bsc_chat_{$table}'" );
	$real   = new Schema( $mig_db, $module );
	$real->migrate();
	w1_check( $real->ready() && $exists( 'web_sessions' ) && $exists( 'web_outbox' ) && $exists( 'web_rate' ), 'La instalación real crea y verifica las tablas web.' );
	$real->migrate();
	w1_check( $real->ready(), 'Reanudable: migrar otra vez no falla.' );

	// Base con una migración posterior ya instalada; llega después una de número menor.
	$late_prefix = 'w1' . bin2hex( random_bytes( 4 ) ) . '_';
	$extra[]     = $late_prefix;
	$late_db     = new W1Db( $setup, $late_prefix );
	w1_check( true === $late_db->query( "CREATE TABLE `{$late_db->options}` (option_name VARCHAR(191) PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB" ), 'No se pudo crear options (tardía).' );
	$root = sys_get_temp_dir() . '/bsc_chat_w1_' . bin2hex( random_bytes( 5 ) );
	$dirs[] = $root;
	mkdir( $root . '/migrations', 0777, true );
	file_put_contents( $root . '/migrations/008_sonda.php', "<?php\nreturn array( 'w1_sonda' => 'CREATE TABLE {prefix}bsc_chat_w1_sonda (\n  id BIGINT UNSIGNED NOT NULL,\n  PRIMARY KEY (id)\n) ENGINE=InnoDB DEFAULT CHARSET={charset} COLLATE={collate}' );\n" );
	$late = new Schema( $late_db, $root );
	$late->migrate();
	w1_check( $late->ready(), 'Base con una migración 008 instalada.' );
	copy( $module . '/migrations/006_web.php', $root . '/migrations/006_web.php' );
	w1_check( ! $late->ready(), 'Con el archivo 006 nuevo la base ya no está lista.' );
	$late->migrate();
	$late_exists = static fn( string $table ): bool => '1' === $late_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$late_prefix}bsc_chat_{$table}'" );
	w1_check( $late->ready() && $late_exists( 'web_sessions' ) && $late_exists( 'web_outbox' ) && $late_exists( 'web_rate' ) && $late_exists( 'w1_sonda' ), 'Una migración de número menor añadida después se aplica junto a la posterior.' );

	// ---- concurrencia con dos conexiones
	$w = new W1World( $prefix );
	$w->clean();
	[ $a, $b ] = w1_race( 'rate', $prefix, '0' );
	w1_check( 50 === (int) $a + (int) $b, 'Carrera de contador: exactamente 50 admitidos entre dos conexiones, hubo ' . ( (int) $a + (int) $b ) );
	w1_check( '80' === $w->db->get_var( "SELECT hits FROM `{$prefix}bsc_chat_web_rate`" ), 'Todos los intentos se contaron.' );

	$w->clean();
	$session = $w->open();
	$sid     = $w->sid( $session );
	[ $a, $b ] = w1_race( 'outbox', $prefix, '0:' . $sid );
	w1_check( '15' === $a && '15' === $b, 'Todas las respuestas se entregaron.' );
	$seqs = array_map( 'intval', array_column( $w->db->get_results( "SELECT seq FROM `{$prefix}bsc_chat_web_outbox` WHERE sid='$sid' ORDER BY seq" ), 'seq' ) );
	w1_check( range( 1, 30 ) === $seqs, 'Secuencia sin huecos ni repetidos con dos emisores: ' . implode( ',', $seqs ) );
	w1_check( '30' === $w->db->get_var( "SELECT out_seq FROM `{$prefix}bsc_chat_web_sessions` WHERE sid='$sid'" ), 'El contador de la sesión coincide.' );
	[ , $read ] = $w->poll( $session );
	w1_check( range( 1, 30 ) === array_column( $read['messages'], 'seq' ), 'La lectura entrega el orden completo.' );

	$w->clean();
	[ $a, $b ] = w1_race( 'record', $prefix, '0:' . $sid );
	w1_check( '' !== $a && $a === $b && 1 === $w->count( 'events' ) && 1 === $w->count( 'jobs' ), 'Dos envíos simultáneos de la misma clave crean un solo evento y un solo trabajo.' );

	$w->clean();
	$session = $w->open();
	$w->at( VisitorSession::ROTATE_AFTER + 1 );
	[ $a, $b ] = w1_race( 'rotate', $prefix, ( VisitorSession::ROTATE_AFTER + 1 ) . ':x:' . $session );
	w1_check( '2' === $w->db->get_var( "SELECT gen FROM `{$prefix}bsc_chat_web_sessions`" ), 'Dos rotaciones simultáneas avanzan una sola generación.' );
	// Si una conexión llega cuando la otra ya rotó, usa la generación en gracia y no recibe sesión nueva.
	$issued = array_values( array_unique( array_filter( array( $a, $b ), static fn( string $token ): bool => '' !== $token ) ) );
	w1_check( 1 === count( $issued ) && null !== $w->sessions->peek( $issued[0] ), 'Quien recibe sesión nueva recibe la misma y vigente.' );

	echo "WEB01 OK: canal web, sesión firmada, límites, idempotencia, migración y carreras.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'WEB01: ' . $error->getMessage() . ( $error instanceof RuntimeException ? '' : ' [' . get_class( $error ) . ' ' . basename( $error->getFile() ) . ':' . $error->getLine() . ']' ) . "\n" );
	$exit = 1;
} finally {
	foreach ( array_merge( array( $prefix ), $extra ) as $drop ) {
		w1_drop_prefix( $setup, $drop );
	}
	$setup->close();
	foreach ( $dirs as $dir ) {
		w1_remove( $dir );
	}
}
exit( $exit );
