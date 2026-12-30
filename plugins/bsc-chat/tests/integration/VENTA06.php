<?php
/**
 * VENTA06: acción de checkout segura en el widget web.
 *
 * Camino real con dobles: ruta pública `/web/cart/checkout` (descriptor, guardia y manejador) -> `WebCartController` ->
 * `CheckoutAction` -> bandeja real del canal web (`WebChannel`, MySQL desechable) con sesiones firmadas reales
 * (`VisitorSession`). El registro de canje (`RedeemCart::preview`) se sustituye por un doble con su misma regla
 * (existe, no venció, libre o de esta sesión de tienda); su comportamiento real lo cubre VENTA05. Sin red, sin pedidos y
 * sin escribir en la base de bsc.local. Datos inventados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Web\AddToCart;
use BSC\Chat\Application\Web\CheckoutAction;
use BSC\Chat\Application\Web\PageContext;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Http\WebCartController;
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
	public function __construct( public string $method = 'POST', public string $body = '', public string $route = '/bsc-chat/v1/web/cart/checkout', public array $headers = array() ) {}
	public function get_method(): string {
		return $this->method;
	}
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
final class V6Db {
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public string $options;
	public string $last_error = '';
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
class_alias( V6Db::class, 'wpdb' );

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
	$GLOBALS['v6_routes'][ $args['methods'] . ' ' . $route ] = $args;
}

function v6_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Código público de un rechazo. */
function v6_code( Throwable $error ): string {
	if ( $error instanceof OperationRejected ) {
		return $error->reason;
	}
	v6_check( $error instanceof Errors, 'Se esperaba Errors y llegó ' . get_class( $error ) );
	return (string) ( new ReflectionProperty( Errors::class, 'code_name' ) )->getValue( $error );
}

const V6_T0   = 1797681600; // 2026-12-19 12:00:00 UTC.
const V6_BASE = 'https://www.tienda.test/bsc-compra/';

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "VENTA06 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh VENTA06).\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

function v6_connect(): mysqli {
	global $user, $pass, $name, $endpoint;
	$connection = mysqli_connect( '127.0.0.1', $user, (string) $pass, $name, (int) $endpoint[1] );
	v6_check( $connection instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	v6_check( true === $connection->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );
	return $connection;
}

/** Mundo de un caso: servicios reales de sesión y bandeja, acción real y un registro de canje doble. */
final class V6World {
	public V6Db $db;
	public Encryption $crypto;
	public FixedClock $clock;
	public VisitorSession $sessions;
	public WebChannel $channel;
	public CheckoutAction $action;
	public WebCartController $controller;
	public bool $enabled = true;
	public ?string $origin = 'https://tienda.test';
	public ?string $fetch  = null;
	/** @var array<string,array{expires:int,state:string,by:?string}> Registro de canje doble: secreto -> estado. */
	public array $ledger = array();
	/** Sesión de tienda de la petición que el doble de `preview` considera propia. */
	public string $store_session = 'tienda-A';
	/** Lecturas de la bandeja y del registro, para comprobar que no hay trabajo de más. */
	public int $probes = 0;
	public ?Throwable $probe_fails = null;
	/** @var array<string,array{0:string,1:string}> */
	public array $routes = array();

	/** @param array<string,array{0:int,1:int}> $limits Límites propios por cubeta. */
	public function __construct( public string $prefix, array $limits = array() ) {
		$this->db       = new V6Db( v6_connect(), $prefix );
		$this->crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$this->clock    = new FixedClock( new DateTimeImmutable( '@' . V6_T0 ) );
		$this->sessions = new VisitorSession( $this->db, $this->crypto, $this->clock, 'bsc-web' );
		$this->channel  = new WebChannel( $this->db, $this->crypto, $this->clock, 'bsc-web' );
		$this->action   = new CheckoutAction(
			fn( string $sid, int $after, int $before, int $limit ): array => $this->channel->recent( $sid, $after, $before, $limit ),
			function ( string $token ): bool {
				++$this->probes;
				if ( null !== $this->probe_fails ) {
					throw $this->probe_fails;
				}
				$row = $this->ledger[ $token ] ?? null;
				return null !== $row && $row['expires'] > (int) $this->clock->now()->format( 'U' )
					&& ( 'shared' === $row['state'] || ( 'claimed' === $row['state'] && $row['by'] === $this->store_session ) );
			},
			fn( string $subject ): bool => $this->sessions->hit( 'cartclick', $subject, 1, 30 ),
			$this->clock,
			V6_BASE
		);
		// Estas dos clases no intervienen en la ruta de checkout: se crean sin constructor, no se invocan.
		$cart    = ( new ReflectionClass( AddToCart::class ) )->newInstanceWithoutConstructor();
		$context = ( new ReflectionClass( PageContext::class ) )->newInstanceWithoutConstructor();
		$this->controller = new WebCartController(
			$this->sessions,
			$context,
			$cart,
			fn(): bool => $this->enabled,
			fn(): ?string => '203.0.113.7',
			array_replace(
				array(
					'cartip'    => array( 5000, 60 ),
					'cartctx'   => array( 500, 60 ),
					'cartoffer' => array( 500, 60 ),
					'cartadd'   => array( 500, 60 ),
					'cartgo'    => array( 500, 60 ),
				),
				$limits
			),
			array( 'https://tienda.test', 'https://www.tienda.test' ),
			fn(): bool => false,
			fn( string $nonce ): bool => false,
			fn(): int => 0,
			$this->action
		);
		$guard    = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
		$resolver = fn( string $class ): object => WebCartController::class === $class ? $this->controller : throw new RuntimeException( 'sin resolver' );
		$GLOBALS['v6_routes'] = array();
		( new Routes( $guard, dirname( __DIR__, 2 ), $resolver ) )->register();
		$this->routes = $GLOBALS['v6_routes'];
	}

	public function at( int $seconds ): void {
		$this->clock->set( new DateTimeImmutable( '@' . ( V6_T0 + $seconds ) ) );
	}

	public function clean(): void {
		foreach ( array( 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
			v6_check( true === $this->db->query( "TRUNCATE TABLE `{$this->prefix}bsc_chat_{$table}`" ), 'No se pudo vaciar ' . $table );
		}
	}

	/** Abre una sesión de chat y devuelve su cadena firmada. */
	public function open(): string {
		return $this->sessions->open()['token'];
	}

	public function sid( string $session ): string {
		$sid = $this->sessions->peek( $session );
		v6_check( null !== $sid, 'La sesión no es válida.' );
		return $sid;
	}

	/** Entrega un texto del servidor a la bandeja de la sesión. */
	public function deliver( string $session, string $text ): void {
		$sent = $this->channel->send( 'bsc-web', $this->sid( $session ), $text );
		v6_check( Delivery::Sent === $sent->delivery, 'La respuesta no quedó en la bandeja.' );
	}

	/** Entrega el enlace de compra tal como lo emite ResolveLink y registra su secreto como vigente. */
	public function link( string $session, ?string $token = null, int $ttl = 900, string $state = 'shared' ): string {
		$token                  ??= bin2hex( random_bytes( 32 ) );
		$this->ledger[ $token ] = array(
			'expires' => (int) $this->clock->now()->format( 'U' ) + $ttl,
			'state'   => $state,
			'by'      => null,
		);
		$this->deliver( $session, 'Enlace de compra BSC: ' . V6_BASE . $token );
		return $token;
	}

	/**
	 * Llama la ruta pública como lo haría WordPress: permiso y después callback.
	 *
	 * @param array<string,mixed>|string $body Cuerpo JSON o texto crudo.
	 * @return array{0:int,1:mixed} Estado y datos, o estado y WP_Error.
	 */
	public function call( array|string $body ): array {
		$route = $this->routes['POST /web/cart/checkout'] ?? null;
		v6_check( null !== $route, 'La ruta /web/cart/checkout no está registrada.' );
		$headers = array();
		if ( null !== $this->origin ) {
			$headers['origin'] = $this->origin;
		}
		if ( null !== $this->fetch ) {
			$headers['sec-fetch-site'] = $this->fetch;
		}
		$request = new WP_REST_Request( 'POST', is_array( $body ) ? (string) json_encode( $body ) : $body, '/bsc-chat/v1/web/cart/checkout', $headers );
		$allowed = $route['permission_callback']( $request );
		if ( $allowed instanceof WP_Error ) {
			return array( $allowed->data['status'], $allowed );
		}
		$out = $route['callback']( $request );
		return $out instanceof WP_Error ? array( $out->data['status'], $out ) : array( $out->status, $out->data );
	}

	public function preview( string $session, ?int $after = null ): array {
		return $this->call( array( 'session' => $session ) + ( null === $after ? array() : array( 'after' => $after ) ) );
	}

	public function go( string $session, ?string $key = null, ?int $after = null ): array {
		return $this->call( array( 'session' => $session, 'confirm' => true, 'key' => $key ?? self::uuid() ) + ( null === $after ? array() : array( 'after' => $after ) ) );
	}

	public static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
}

/** Comprueba que una respuesta tiene exactamente este estado y datos. */
function v6_expect( array $out, int $status, array $data, string $message ): void {
	v6_check( $status === $out[0] && $data === $out[1], $message . ' (llegó ' . $out[0] . ' ' . ( $out[1] instanceof WP_Error ? $out[1]->code : json_encode( $out[1] ) ) . ')' );
}

function v6_error( array $out, int $status, string $message ): void {
	v6_check( $status === $out[0] && $out[1] instanceof WP_Error, $message . ' (llegó ' . $out[0] . ')' );
}

$cases = array(
	'pedido pendiente solo en la sesión verificada y mientras siga por pagar' => static function ( V6World $w ): void {
		$sid = str_repeat( 'a', 32 );
		$marker = 'Pago BSC 123 ' . str_repeat( 'b', 64 );
		$valid = 'https://www.tienda.test/checkout/order-pay/123/?pay_for_order=true&key=wc_order_test';
		$url = $valid;
		$action = new CheckoutAction(
			static fn(): array => array( array( 'at' => V6_T0, 'text' => $marker, 'seq' => 2 ) ),
			static fn(): bool => false,
			static fn(): bool => true,
			new FixedClock( new DateTimeImmutable( '@' . V6_T0 ) ),
			V6_BASE,
			static function ( string $key, int $order, string $text ) use ( &$url, $marker, $sid ): ?string {
				return $sid === $key && 123 === $order && $text === $marker ? $url : null;
			}
		);
		$key = '00000000-0000-4000-8000-000000000001';
		$preview = $action->preview( $sid, 0 );
		v6_check( 'ready' === $preview['status'] && ! isset( $preview['url'] ) && 'revoked' === $action->preview( str_repeat( 'c', 32 ), 0 )['status'], 'Sin clave en la vista y sin acceso entre sesiones.' );
		v6_check( $valid === $action->go( $sid, $key, 0 )['url'], 'Cuenta verificada con pago pendiente.' );
		foreach ( array( null, str_replace( '123', '321', $valid ), str_replace( 'www.tienda.test', 'otro.test', $valid ), $valid . '&next=otro' ) as $target ) {
			$url = $target;
			v6_check( 'revoked' === $action->go( $sid, $key, 0 )['status'], 'No reabre pagos cerrados o de destino inesperado.' );
		}
	},
	'sin enlace: no hay acción y no se consulta el registro' => static function ( V6World $w ): void {
		$s = $w->open();
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'none' ), 'Sin enlace no hay botón.' );
		$w->deliver( $s, 'Hola, ¿en qué te ayudo?' );
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'none' ), 'Un mensaje común no es una acción.' );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'none' ), 'Sin enlace, pulsar no entrega nada.' );
		v6_check( 0 === $w->probes, 'Sin enlace no se consulta el registro de canje.' );
	},

	'enlace vigente: el estado no revela la dirección y el clic la entrega una sola vez' => static function ( V6World $w ): void {
		$s     = $w->open();
		$token = $w->link( $s );
		$state = $w->preview( $s );
		v6_expect( $state, 200, array( 'status' => 'ready', 'expires_in' => 900 ), 'La acción está lista con el tiempo que le queda.' );
		v6_check( ! str_contains( json_encode( $state[1] ), $token ) && ! str_contains( json_encode( $state[1] ), 'bsc-compra' ), 'El estado no lleva el secreto ni la dirección.' );
		$w->at( 120 );
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'ready', 'expires_in' => 780 ), 'El tiempo restante sale del reloj del servidor.' );
		$key = V6World::uuid();
		v6_expect( $w->go( $s, $key ), 200, array( 'status' => 'go', 'url' => V6_BASE . $token ), 'El clic entrega la dirección de la tienda.' );
		// Doble clic: la misma clave no vuelve a entregar.
		$again = $w->go( $s, $key );
		v6_expect( $again, 200, array( 'status' => 'repeated' ), 'La misma clave no se entrega otra vez.' );
		v6_check( ! str_contains( json_encode( $again[1] ), $token ), 'La repetición no lleva la dirección.' );
		// Otra clave es otro clic de la visitante, no un duplicado.
		v6_check( 'go' === $w->go( $s )[1]['status'], 'Otro clic legítimo recibe la dirección.' );
	},

	'la dirección sale del servidor: la forma exacta, la base y el secreto de 64 hexadecimales' => static function ( V6World $w ): void {
		$s = $w->open();
		$t = bin2hex( random_bytes( 32 ) );
		$w->ledger[ $t ] = array( 'expires' => V6_T0 + 900, 'state' => 'shared', 'by' => null );
		$bad = array(
			'javascript'     => 'Enlace de compra BSC: javascript:alert(1)',
			'host ajeno'     => 'Enlace de compra BSC: https://evil.test/bsc-compra/' . $t,
			'subdominio'     => 'Enlace de compra BSC: https://www.tienda.test.evil.test/bsc-compra/' . $t,
			'sin https'      => 'Enlace de compra BSC: http://www.tienda.test/bsc-compra/' . $t,
			'credenciales'   => 'Enlace de compra BSC: https://user@www.tienda.test/bsc-compra/' . $t,
			'consulta'       => 'Enlace de compra BSC: ' . V6_BASE . $t . '?x=1',
			'fragmento'      => 'Enlace de compra BSC: ' . V6_BASE . $t . '#a',
			'cola'           => 'Enlace de compra BSC: ' . V6_BASE . $t . ' y más texto',
			'mayúsculas'     => 'Enlace de compra BSC: ' . V6_BASE . strtoupper( $t ),
			'63 caracteres'  => 'Enlace de compra BSC: ' . V6_BASE . substr( $t, 1 ),
			'prefijo ajeno'  => 'Mira: Enlace de compra BSC: ' . V6_BASE . $t,
			'solo la URL'    => V6_BASE . $t,
			'texto del modelo con otra tienda' => 'Compra aquí: https://evil.test/pagar',
		);
		foreach ( $bad as $label => $text ) {
			$w->deliver( $s, $text );
			v6_expect( $w->preview( $s ), 200, array( 'status' => 'none' ), "Texto inerte ({$label}): no genera acción." );
			v6_expect( $w->go( $s ), 200, array( 'status' => 'none' ), "Texto inerte ({$label}): pulsar no entrega nada." );
		}
		v6_check( 0 === $w->probes, 'Ningún texto inerte llegó a consultar el registro.' );
		// El texto auténtico sí, en la misma bandeja, tras todo lo anterior.
		$w->deliver( $s, 'Enlace de compra BSC: ' . V6_BASE . $t );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'go', 'url' => V6_BASE . $t ), 'La forma exacta es la única que cuenta.' );
	},

	'un secreto inventado o ajeno no sirve aunque el texto tenga la forma exacta' => static function ( V6World $w ): void {
		$s = $w->open();
		$w->deliver( $s, 'Enlace de compra BSC: ' . V6_BASE . bin2hex( random_bytes( 32 ) ) );
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'revoked' ), 'Un secreto que no existe en el registro está retirado.' );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'revoked' ), 'Y no entrega nada.' );
	},

	'acción de otra sesión: inerte' => static function ( V6World $w ): void {
		$a = $w->open();
		$b = $w->open();
		$t = $w->link( $a );
		v6_expect( $w->preview( $b ), 200, array( 'status' => 'none' ), 'La otra sesión no ve la acción.' );
		v6_expect( $w->go( $b ), 200, array( 'status' => 'none' ), 'Ni puede entregarla.' );
		// Una cadena de sesión ajena o alterada no abre la bandeja de otra.
		v6_error( $w->preview( $a . 'x' ), 403, 'Una sesión alterada se rechaza.' );
		v6_error( $w->preview( 'bsc1.' . str_repeat( 'a', 40 ) ), 403, 'Una sesión inventada se rechaza.' );
		v6_check( 'ready' === $w->preview( $a )[1]['status'], 'La titular sigue viéndola.' );
		unset( $t );
	},

	'caduca: pasados 15 minutos la acción se retira y no gasta la clave' => static function ( V6World $w ): void {
		$s = $w->open();
		$w->link( $s, null, 3600 ); // El registro aún la acepta; el widget no depende solo de él.
		$w->at( 899 );
		v6_check( 'ready' === $w->preview( $s )[1]['status'], 'A los 899 s sigue vigente.' );
		$w->at( 900 );
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'revoked' ), 'A los 900 s está retirada.' );
		$key = V6World::uuid();
		v6_expect( $w->go( $s, $key ), 200, array( 'status' => 'revoked' ), 'Vencida no se entrega.' );
		// Un enlace nuevo reemplaza al vencido.
		$new = $w->link( $s );
		v6_expect( $w->go( $s, $key ), 200, array( 'status' => 'go', 'url' => V6_BASE . $new ), 'La clave no se gastó contra la acción vencida y el enlace nuevo la reemplaza.' );
	},

	'revalidación: retirada o canjeada por otra sesión de tienda, deja de servir' => static function ( V6World $w ): void {
		$s = $w->open();
		$t = $w->link( $s );
		v6_check( 'ready' === $w->preview( $s )[1]['status'], 'Vigente.' );
		// Otra sesión de tienda lo canjeó: no es reutilizable aquí.
		$w->ledger[ $t ]['state'] = 'claimed';
		$w->ledger[ $t ]['by']    = 'tienda-B';
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'revoked' ), 'Canjeado por otra sesión de tienda: retirado.' );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'revoked' ), 'Y no se entrega.' );
		// Esta misma sesión de tienda sí puede retomarlo.
		$w->ledger[ $t ]['by'] = 'tienda-A';
		v6_check( 'ready' === $w->preview( $s )[1]['status'], 'La sesión de tienda que lo reclamó puede continuar.' );
		// Retirado por el equipo (ya no existe).
		unset( $w->ledger[ $t ] );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'revoked' ), 'Retirado por el servidor: no se entrega.' );
		$checks = $w->probes;
		v6_check( $checks >= 4, 'Cada petición revalida contra el registro.' );
	},

	'la consulta pública (poll) nunca lleva el secreto: marcador en su lugar' => static function ( V6World $w ): void {
		$s     = $w->open();
		$sid   = $w->sid( $s );
		$token = $w->link( $s );
		$w->deliver( $s, 'Otra respuesta normal.' );
		$poll = $w->channel->replies( $sid, 0 );
		v6_check( 2 === count( $poll ), 'La consulta devuelve las dos respuestas.' );
		v6_check( WebChannel::LINK_MARKER === $poll[0]['text'], 'La entrega del enlace sale como marcador.' );
		v6_check( 'Otra respuesta normal.' === $poll[1]['text'], 'El resto del texto no se toca.' );
		v6_check( 0 === preg_match( '/[a-f0-9]{64}/', json_encode( $poll ) ) && ! str_contains( json_encode( $poll ), $token ) && ! str_contains( json_encode( $poll ), 'bsc-compra' ), 'Ninguna respuesta de poll contiene los 64 hexadecimales ni la dirección.' );
		// La dirección solo la entrega la ruta de checkout, y solo con clic.
		v6_check( ! str_contains( json_encode( $w->preview( $s )[1] ), $token ), 'El estado no la lleva.' );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'go', 'url' => V6_BASE . $token ), 'El clic la entrega.' );
		// Un texto de otro host con la misma forma tampoco se enmascara: no es la entrega del servidor.
		$w->deliver( $s, 'Enlace de compra BSC: ' . V6_BASE . 'x/' . str_repeat( 'a', 63 ) );
		v6_check( 'Enlace de compra BSC: ' . V6_BASE . 'x/' . str_repeat( 'a', 63 ) === $w->channel->replies( $sid, 2 )[0]['text'], 'Solo la forma exacta se enmascara.' );
	},

	'la búsqueda del enlace mira hacia atrás hasta 1000 respuestas y no entrega uno anterior' => static function ( V6World $w ): void {
		$s   = $w->open();
		$sid = $w->sid( $s );
		$old = $w->link( $s );
		for ( $i = 0; $i < 150; $i++ ) {
			$w->deliver( $s, 'Relleno ' . $i );
		}
		v6_expect( $w->go( $s ), 200, array( 'status' => 'go', 'url' => V6_BASE . $old ), 'Con 150 respuestas después, el enlace se encuentra (más de una página).' );
		$new = $w->link( $s );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'go', 'url' => V6_BASE . $new ), 'El último gana.' );
		for ( $i = 0; $i < 1000; $i++ ) {
			$w->deliver( $s, 'Relleno ' . $i );
		}
		v6_expect( $w->preview( $s ), 200, array( 'status' => 'none' ), 'Más allá de 1000 respuestas atrás no se busca: ninguna acción, nunca una anterior.' );
		unset( $sid );
	},

	'gana el último enlace y el cursor solo acota la lectura' => static function ( V6World $w ): void {
		$s    = $w->open();
		$old  = $w->link( $s );
		$w->deliver( $s, 'Cambié el carrito, te mando otro.' );
		$new  = $w->link( $s );
		v6_expect( $w->go( $s ), 200, array( 'status' => 'go', 'url' => V6_BASE . $new ), 'Se entrega el último.' );
		v6_expect( $w->go( $s, null, 1 ), 200, array( 'status' => 'go', 'url' => V6_BASE . $new ), 'Con un cursor posterior al primero, el último sigue ganando.' );
		v6_expect( $w->go( $s, null, 99 ), 200, array( 'status' => 'none' ), 'Un cursor más allá de la bandeja no inventa nada.' );
		unset( $old );
	},

	'cuerpo hostil: la dirección, el host o campos de más no entran' => static function ( V6World $w ): void {
		$s = $w->open();
		$w->link( $s );
		foreach ( array(
			'url'         => array( 'url' => 'https://evil.test/' ),
			'host'        => array( 'host' => 'evil.test' ),
			'token'       => array( 'token' => str_repeat( 'a', 64 ) ),
			'sid'         => array( 'sid' => str_repeat( 'a', 32 ) ),
			'cart_id'     => array( 'cart_id' => 'x' ),
			'confirm str' => array( 'confirm' => 'true' ),
			'key corta'   => array( 'confirm' => true, 'key' => 'abc' ),
			'after neg'   => array( 'after' => -1 ),
			'after texto' => array( 'after' => 'uno' ),
			'after enorme' => array( 'after' => 2000000000 ),
		) as $label => $extra ) {
			$out = $w->call( array( 'session' => $s ) + $extra );
			v6_error( $out, 400, "Cuerpo hostil ({$label}) se rechaza." );
		}
		v6_error( $w->call( array( 'session' => $s, 'confirm' => true ) ), 400, 'Confirmar sin la clave del clic es una petición inválida.' );
		v6_error( $w->call( '[]' ), 400, 'Una lista no es un cuerpo.' );
		v6_error( $w->call( '{no json' ), 400, 'JSON roto.' );
		v6_error( $w->call( str_repeat( 'a', WebCartController::MAX_BODY + 1 ) ), 400, 'Cuerpo excesivo.' );
		v6_check( 0 === $w->probes, 'Ningún cuerpo hostil llegó al registro de canje.' );
	},

	'guardia: origen, canal apagado, sesión y límite' => static function ( V6World $w ): void {
		$s = $w->open();
		$w->link( $s );
		$w->origin = 'https://evil.test';
		v6_error( $w->preview( $s ), 403, 'Otro origen se rechaza.' );
		$w->origin = null;
		v6_error( $w->preview( $s ), 403, 'Sin Origin ni same-origin se rechaza.' );
		$w->fetch = 'same-origin';
		v6_check( 'ready' === $w->preview( $s )[1]['status'], 'Sin Origin pero con same-origin se acepta.' );
		$w->fetch = 'cross-site';
		v6_error( $w->preview( $s ), 403, 'cross-site se rechaza.' );
		$w->origin = 'https://tienda.test';
		$w->fetch  = null;
		$w->enabled = false;
		v6_error( $w->preview( $s ), 403, 'Canal apagado: nada.' );
		$w->enabled = true;
		v6_check( 'ready' === $w->preview( $s )[1]['status'], 'Reencendido responde.' );
	},

	'límite de frecuencia por sesión' => static function ( V6World $w ): void {
		$limited = new V6World( $w->prefix, array( 'cartgo' => array( 3, 60 ) ) );
		$s       = $limited->open();
		$limited->link( $s );
		for ( $i = 0; $i < 3; $i++ ) {
			v6_check( 200 === $limited->preview( $s )[0], 'Dentro del límite.' );
		}
		v6_error( $limited->preview( $s ), 429, 'Superado el límite: 429.' );
		$limited->db->connection->close();
	},

	'sin registro de canje o sin acción conectada: falla cerrado' => static function ( V6World $w ): void {
		$s = $w->open();
		$w->link( $s );
		$w->probe_fails = new RuntimeException( 'registro caído ' . str_repeat( 'f', 64 ) );
		$out            = $w->preview( $s );
		v6_error( $out, 503, 'Un registro caído niega con 503.' );
		v6_check( ! str_contains( json_encode( array( $out[1]->code, $out[1]->message, $out[1]->data ) ), 'registro caído' ) && ! str_contains( json_encode( array( $out[1]->code, $out[1]->message, $out[1]->data ) ), str_repeat( 'f', 64 ) ), 'El error no devuelve el motivo interno.' );
		$w->probe_fails = null;
		// Sin la acción conectada (enlace de compra apagado) la ruta no concede nada.
		$bare  = new WebCartController( $w->sessions, ( new ReflectionClass( PageContext::class ) )->newInstanceWithoutConstructor(), ( new ReflectionClass( AddToCart::class ) )->newInstanceWithoutConstructor(), fn(): bool => true, fn(): ?string => '203.0.113.7', array(), array( 'https://tienda.test' ), fn(): bool => false, fn( string $n ): bool => false, fn(): int => 0 );
		v6_rejects_call( static fn() => $bare->checkout( 0, array(), array( 'session' => $s ), array() ), 'unavailable', 'Sin acción conectada responde unavailable.' );
	},

	'la base del servidor debe ser HTTPS de la tienda' => static function ( V6World $w ): void {
		foreach ( array( 'http://www.tienda.test/bsc-compra/', 'https://u:p@www.tienda.test/bsc-compra/', 'https://www.tienda.test/bsc-compra', 'https://www.tienda.test/bsc-compra/?a=1', 'javascript:alert(1)//', '' ) as $base ) {
			try {
				new CheckoutAction( fn() => array(), fn() => true, fn() => true, $w->clock, $base );
			} catch ( InvalidArgumentException $error ) {
				continue;
			}
			throw new RuntimeException( 'Una base insegura se aceptó: ' . $base );
		}
	},

	'cableado: la ruta, el contrato y la matriz de acceso la declaran pública y cerrada' => static function ( V6World $w ): void {
		$route = $w->routes['POST /web/cart/checkout'] ?? null;
		v6_check( null !== $route, 'La ruta está registrada con el resolvedor.' );
		$root     = dirname( __DIR__, 2 );
		$contract = (string) file_get_contents( dirname( $root, 2 ) . '/docs/chat-bsc/contratos/WEB03.yaml' );
		v6_check( 1 === preg_match( '/^\s+operationId: Web_cartCheckout\r?$/m', $contract ), 'El contrato declara Web_cartCheckout.' );
		$matrix = (string) file_get_contents( $root . '/tests/fixtures/privacy/matrix.json' );
		v6_check( str_contains( $matrix, '"Web_cartCheckout"' ), 'La matriz de acceso la lista.' );
		$descriptor = (string) file_get_contents( $root . '/routes/web-cart.php' );
		v6_check( str_contains( $descriptor, "'method' => 'checkout'" ) && str_contains( $descriptor, "'access'    => 'public'" ), 'El descriptor la enlaza al manejador.' );
		// Sin la base de datos de WordPress ni la tienda real: el módulo la cablea solo con el enlace de compra encendido.
		$module = (string) file_get_contents( $root . '/src/Module.php' );
		v6_check( str_contains( $module, 'new CheckoutAction(' ) && str_contains( $module, 'self::checkout_link_on()' ), 'Module cablea la acción tras la bandera del enlace de compra.' );
	},
);

/** @param callable():mixed $run */
function v6_rejects_call( callable $run, string $code, string $message ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		v6_check( $code === v6_code( $error ), $message . ' (código ' . v6_code( $error ) . ')' );
		return;
	}
	throw new RuntimeException( $message . ' (no se rechazó)' );
}

// ------------------------------------------------------------------ ejecución
$exit     = 0;
$prefix   = 'v6' . bin2hex( random_bytes( 4 ) ) . '_';
$setup    = v6_connect();
$setup_db = new V6Db( $setup, $prefix );
try {
	v6_check( '0' === $setup_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	$templates = require __DIR__ . '/../../migrations/006_web.php';
	foreach ( array( 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
		$sql = strtr( $templates[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		v6_check( true === $setup_db->query( $sql ), 'No se pudo crear la tabla ' . $table );
	}
	// Casos en orden directo e invertido: sin residuos ni dependencia del orden.
	foreach ( array( $cases, array_reverse( $cases, true ) ) as $list ) {
		foreach ( $list as $label => $case ) {
			$world = new V6World( $prefix );
			$world->clean();
			try {
				$case( $world );
			} catch ( Throwable $error ) {
				throw new RuntimeException( '[' . $label . '] ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ')' );
			}
			$world->db->connection->close();
		}
	}
	echo "VENTA06 OK: la acción de checkout sale del servidor, caduca, se revalida, es inerte entre sesiones y no se duplica.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'VENTA06: ' . $error->getMessage() . ( $error instanceof RuntimeException ? '' : ' [' . get_class( $error ) . ' ' . basename( $error->getFile() ) . ':' . $error->getLine() . ']' ) . "\n" );
	$exit = 1;
} finally {
	$tables = $setup->query( 'SHOW TABLES' );
	foreach ( $tables instanceof mysqli_result ? $tables->fetch_all() : array() as $row ) {
		if ( str_starts_with( $row[0], $prefix ) ) {
			$setup->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
		}
	}
	$setup->close();
}
exit( $exit );
