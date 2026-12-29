<?php
/**
 * Tarjetas de producto en el sondeo web (CX09): del mensaje con marcadores de producto a la tarjeta que lee el widget.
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
use BSC\Chat\Application\Web\ProductCards;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Http\Errors;
use BSC\Chat\Ports\Catalog;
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
final class C9Db {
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
class_alias( C9Db::class, 'wpdb' );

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
	$GLOBALS['c9_routes'][ $args['methods'] . ' ' . $route ] = $args;
}

/** Falla con un mensaje si la condición no se cumple. */
function c9_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Código público de un Errors sin pasar por WordPress. */
function c9_code( Throwable $error ): string {
	c9_check( $error instanceof Errors, 'Se esperaba Errors y llegó ' . get_class( $error ) );
	return (string) ( new ReflectionProperty( Errors::class, 'code_name' ) )->getValue( $error );
}

/** @param callable():mixed $run Cuerpo que debe lanzar Errors con ese código. */
function c9_rejects( callable $run, string $code, string $message ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		c9_check( $code === c9_code( $error ), $message . ' (código ' . ( $error instanceof Errors ? c9_code( $error ) : get_class( $error ) ) . ')' );
		return;
	}
	c9_check( false, $message . ' (no se rechazó)' );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "CX09 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh CX09).\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

/** Conexión nueva a la base desechable. */
function c9_connect(): mysqli {
	global $user, $pass, $name, $endpoint;
	$connection = mysqli_connect( '127.0.0.1', $user, (string) $pass, $name, (int) $endpoint[1] );
	c9_check( $connection instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	c9_check( true === $connection->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );
	return $connection;
}

const C9_T0      = 1797681600; // 2026-12-19 12:00:00 UTC.
const C9_ACCOUNT = 'bsc-web';

/** Mundo de un caso: conexión, servicios y rutas montadas con límites propios. */
final class C9World {
	public C9Db $db;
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
	public function __construct( public string $prefix, array $limits = array(), ?mysqli $connection = null, ?array $origins = array( 'https://tienda.test' ), ?ProductCards $cards = null ) {
		$this->db       = new C9Db( $connection ?? c9_connect(), $prefix );
		$this->crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$this->clock    = new FixedClock( ( new DateTimeImmutable( '@' . C9_T0 ) ) );
		$this->sessions = new VisitorSession( $this->db, $this->crypto, $this->clock, C9_ACCOUNT );
		$this->channel  = new WebChannel( $this->db, $this->crypto, $this->clock, C9_ACCOUNT );
		$this->events   = new EventStore( $this->db, new UnitOfWork( $this->db ), $this->crypto );
		$this->controller = new WebChatController(
			$this->sessions,
			$this->channel,
			$this->events,
			fn(): bool => $this->enabled,
			fn(): ?string => $this->ip,
			C9_ACCOUNT,
			$limits,
			$origins,
			null,
			null,
			$cards
		);
		$guard    = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
		$resolver = fn( string $class ): object => WebChatController::class === $class ? $this->controller : throw new RuntimeException( 'sin resolver' );
		$GLOBALS['c9_routes'] = array();
		$routes = new Routes( $guard, dirname( __DIR__, 2 ), $resolver );
		$routes->register();
		$this->routes = $GLOBALS['c9_routes'];
	}

	/** Mueve el reloj. */
	public function at( int $seconds ): void {
		$this->clock->set( new DateTimeImmutable( '@' . ( C9_T0 + $seconds ) ) );
	}

	/** Vacía las tablas del caso. */
	public function clean(): void {
		foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
			c9_check( true === $this->db->query( "TRUNCATE TABLE `{$this->prefix}bsc_chat_{$table}`" ), 'No se pudo vaciar ' . $table );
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
		c9_check( null !== $route, 'Ruta no registrada: ' . $path );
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
		c9_check( 201 === $status && is_string( $data['session'] ?? null ), 'No se abrió la sesión: ' . $status );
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
		c9_check( null !== $sid, 'La sesión no es válida.' );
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
		c9_check( isset( $row[0] ), 'No hay eventos.' );
		$data = json_decode( $this->crypto->decrypt( $row[0]['payload_cipher'], 'event:' . strtolower( $row[0]['dedupe'] ) ), true, 8, JSON_THROW_ON_ERROR );
		return (string) $data['text'];
	}
}

/** Tablas de la suite a partir de las plantillas reales. */
function c9_create_tables( C9Db $db ): void {
	$templates  = require __DIR__ . '/../../migrations/001_tables.php';
	$templates += require __DIR__ . '/../../migrations/006_web.php';
	foreach ( array( 'events', 'jobs', 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
		$sql = strtr( $templates[ $table ], array( '{prefix}' => $db->prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		c9_check( true === $db->query( $sql ), 'No se pudo crear la tabla ' . $table );
	}
}

/** Elimina todas las tablas con un prefijo. */
function c9_drop_prefix( mysqli $connection, string $prefix ): void {
	$tables = $connection->query( 'SHOW TABLES' );
	foreach ( $tables instanceof mysqli_result ? $tables->fetch_all() : array() as $row ) {
		if ( str_starts_with( $row[0], $prefix ) ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
		}
	}
}

/** Elimina un árbol temporal creado por la prueba. */
function c9_remove( string $path ): void {
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) ?: array() as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$child = $path . '/' . $entry;
			is_dir( $child ) && ! is_link( $child ) ? c9_remove( $child ) : unlink( $child );
		}
	}
	rmdir( $path );
}


/** Catálogo de prueba: 11 sencillo, 12 variable con variación 121, 13 agotado (no sale del catálogo), 14 con nombre hostil, 15 con enlace ajeno. */
final class C9Catalog implements Catalog {
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		$home = 'https://www.tienda.test/producto/';
		return match ( true ) {
			11 === $product_id && null === $variation_id => new ProductOffer( 11, null, null, 'bodega', true, new Money( 4500000, 'COP' ), 'Sérum de ensayo 30 ml', $home . 'serum/' ),
			12 === $product_id && 121 === $variation_id => new ProductOffer( 12, 121, 'tono-claro', 'bodega', true, new Money( 8990000, 'COP' ), 'Base fluida', $home . 'base/', true ),
			14 === $product_id && null === $variation_id => new ProductOffer( 14, null, null, 'bodega', true, new Money( 100000, 'COP' ), '<b>Crema</b>', $home . 'crema/' ),
			15 === $product_id && null === $variation_id => new ProductOffer( 15, null, null, 'bodega', true, new Money( 100000, 'COP' ), 'Crema ajena', 'https://evil.test/p/' ),
			default => null,
		};
	}
}

function c9_cards(): ProductCards {
	return new ProductCards(
		new C9Catalog(),
		static fn( int $id ): array => array( 'image' => 'https://www.tienda.test/wp-content/uploads/p' . $id . '.png', 'alt' => 11 === $id ? 'Frasco blanco' : null ),
		array( 'www.tienda.test', 'tienda.test' )
	);
}

/** Publica una respuesta del bot o de la asesora y devuelve el mensaje que lee la visitante. */
function c9_reply( C9World $w, string $session, string $text ): array {
	$sid = $w->sid( $session );
	c9_check( Delivery::Sent === $w->channel->send( C9_ACCOUNT, $sid, $text )->delivery, 'La respuesta se publica.' );
	[ $status, $data ] = $w->poll( $session, 0 );
	c9_check( 200 === $status && array() !== $data['messages'], 'La visitante la lee.' );
	return end( $data['messages'] );
}

$cases = array(
	'una respuesta con un producto válido llega con tarjeta del catálogo, sin marcador y con el texto equivalente' => static function ( C9World $w ): void {
		$session = $w->open();
		$w->send( $session, 'Busco un sérum' );
		$m = c9_reply( $w, $session, 'Te recomiendo este sérum. ' . ProductCards::marker( 11 ) );
		c9_check( ! str_contains( json_encode( $m ), '[[' ), 'El marcador nunca sale.' );
		// El e2e del widget (bsc-chat-cx09.spec.js) reutiliza esta respuesta real del servidor, sin escribirla a mano.
		$dump = getenv( 'CX09_DUMP' );
		if ( is_string( $dump ) && '' !== $dump ) {
			file_put_contents( $dump, json_encode( $m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		}
		c9_check( isset( $m['rich'] ) && 'rich' === $m['rich']['type'] && 'Te recomiendo este sérum.' === $m['rich']['question'], 'Hay mensaje enriquecido con la pregunta limpia.' );
		$card = $m['rich']['card'];
		c9_check( 'Sérum de ensayo 30 ml' === $card['name'] && '$45.000' === $card['price'] && true === $card['available'] && 11 === $card['product_id'], 'Nombre, precio y disponibilidad salen del catálogo: ' . json_encode( $card ) );
		c9_check( 'https://www.tienda.test/producto/serum/' === $card['url'] && 'https://www.tienda.test/wp-content/uploads/p11.png' === $card['image'] && 'Frasco blanco' === $card['alt'], 'Dirección, imagen y texto alternativo propios.' );
		c9_check( ! isset( $card['variation_id'] ) && array() === $m['rich']['replies'], 'Sin variación ni respuestas rápidas.' );
		c9_check( str_contains( $m['text'], 'Sérum de ensayo 30 ml' ) && str_contains( $m['text'], 'https://www.tienda.test/producto/serum/' ) && ! str_contains( $m['text'], '[[' ), 'El texto equivalente es completo.' );
	},
	'un producto variable lleva su variación exacta; sin ella no hay tarjeta' => static function ( C9World $w ): void {
		$session = $w->open();
		$m = c9_reply( $w, $session, 'Mira esta base ' . ProductCards::marker( 12, 121 ) );
		c9_check( 121 === ( $m['rich']['card']['variation_id'] ?? 0 ) && 12 === $m['rich']['card']['product_id'] && 'tono-claro' === $m['rich']['card']['variant_key'] && '$89.900' === $m['rich']['card']['price'], 'Variación exacta del catálogo.' );
		$w->clean();
		$session = $w->open();
		$m = c9_reply( $w, $session, 'Mira esta base ' . ProductCards::marker( 12 ) );
		c9_check( ! isset( $m['rich'] ) && 'Mira esta base' === $m['text'], 'Sin la variación que exige el producto, solo texto.' );
	},
	'un identificador falso, agotado, hostil o con enlace ajeno no genera tarjeta y el texto sigue' => static function ( C9World $w ): void {
		$session = $w->open();
		foreach ( array( 99999 => 'inexistente', 13 => 'agotado o despublicado', 14 => 'nombre con marcado', 15 => 'enlace ajeno' ) as $id => $why ) {
			$m = c9_reply( $w, $session, 'Te lo muestro ' . ProductCards::marker( $id ) );
			c9_check( ! isset( $m['rich'] ) && 'Te lo muestro' === $m['text'], "Sin tarjeta ({$why})." );
		}
		$m = c9_reply( $w, $session, 'Dos: [[producto:99999]] y [[producto:11]]' );
		c9_check( 11 === ( $m['rich']['card']['product_id'] ?? 0 ), 'Entre un id falso y uno válido solo se pinta el válido.' );
		$m = c9_reply( $w, $session, 'Raro [[producto:0]] [[producto:1e3]] [[producto:-4]] [[PRODUCTO:11]] [[producto:11:x]]' );
		c9_check( ! isset( $m['rich'] ), 'Marcadores mal formados no resuelven nada.' );
		$m = c9_reply( $w, $session, ProductCards::marker( 11 ) );
		c9_check( 'Te muestro este producto.' === $m['rich']['question'], 'Solo marcador: pregunta fija.' );
	},
	'sin catálogo conectado los marcadores se quitan y la respuesta sigue como texto' => static function ( C9World $w ): void {
		$bare = new C9World( $w->prefix, array(), $w->db->connection, array( 'https://tienda.test' ), null );
		$session = $bare->open();
		$m = c9_reply( $bare, $session, 'Prueba este sérum [[producto:11]] hoy' );
		c9_check( ! isset( $m['rich'] ) && 'Prueba este sérum  hoy' === $m['text'] || 'Prueba este sérum hoy' === preg_replace( '/ +/', ' ', $m['text'] ), 'Texto limpio: ' . $m['text'] );
	},
	'una respuesta sin marcadores no cambia y la lectura por cursor sigue ordenada' => static function ( C9World $w ): void {
		$session = $w->open();
		$sid     = $w->sid( $session );
		foreach ( array( 'uno', 'dos ' . ProductCards::marker( 11 ), 'tres' ) as $text ) {
			$w->channel->send( C9_ACCOUNT, $sid, $text );
		}
		[ , $data ] = $w->poll( $session, 0 );
		c9_check( array( 1, 2, 3 ) === array_column( $data['messages'], 'seq' ) && 3 === $data['next'], 'Orden y cursor intactos.' );
		c9_check( ! isset( $data['messages'][0]['rich'] ) && isset( $data['messages'][1]['rich'] ) && ! isset( $data['messages'][2]['rich'] ), 'Solo la respuesta con producto lleva tarjeta.' );
		[ , $after ] = $w->poll( $session, 3 );
		c9_check( array() === $after['messages'] && 3 === $after['next'], 'Nada nuevo tras el cursor.' );
	},
	'cableado en Module.php: el controlador del chat y el del carrito reciben tarjetas y aviso' => static function ( C9World $w ): void {
		$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
		c9_check( str_contains( $module, 'new ProductCards(' ) && str_contains( $module, 'new WebNudge(' ) && str_contains( $module, 'WooCardMedia' ) && str_contains( $module, 'WooNudgeFacts' ), 'Falta cablear ProductCards y WebNudge en Module.php (ver module-wiring.md).' );
	},
);

$exit   = 0;
$prefix = 'c9' . bin2hex( random_bytes( 4 ) ) . '_';
$setup  = c9_connect();
$setup_db = new C9Db( $setup, $prefix );
try {
	c9_check( '0' === $setup_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	c9_create_tables( $setup_db );
	$failures = array();
	foreach ( $cases as $label => $case ) {
		$world = new C9World( $prefix, array(), null, array( 'https://tienda.test' ), c9_cards() );
		$world->clean();
		try {
			$case( $world );
			echo '  ok  ' . $label . "\n";
		} catch ( Throwable $error ) {
			$failures[] = '[' . $label . '] ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ')';
		}
		$world->db->connection->close();
	}
	if ( array() !== $failures ) {
		throw new RuntimeException( implode( "\n", $failures ) );
	}
	echo "CX09 OK: del mensaje con marcadores de producto a la tarjeta del sondeo web, sin tarjeta para ids falsos.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CX09: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	c9_drop_prefix( $setup, $prefix );
	$setup->close();
}
exit( $exit );
