<?php
/**
 * Contexto de página, carrito y sesión del chat web (WEB03).
 *
 * Datos sintéticos, sin red y sobre el MySQL desechable (`BSC_CHAT_TEST_DB_*`). WooCommerce se simula con dobles:
 * productos, carrito y sesión de tienda por «navegador» (la cookie de WooCommerce elige el carrito, el cuerpo de la
 * petición nunca). Cada caso parte de tablas vacías, así que el orden no importa: la lista se ejecuta directa e
 * invertida. La carrera de la clave usa procesos hijos con su propia conexión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Web\AddToCart;
use BSC\Chat\Application\Web\NudgeRules;
use BSC\Chat\Application\Web\PageContext;
use BSC\Chat\Application\Web\WebNudge;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\RouteDescriptors;
use BSC\Chat\Http\Routes;
use BSC\Chat\Http\WebCartController;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\BscCatalog;
use BSC\Chat\Infrastructure\Store\WooCheckout;
use BSC\Chat\Infrastructure\Web\VisitorSession;
use BSC\Chat\Infrastructure\Web\WooSessionCart;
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
	public function __construct( public string $method = 'POST', public string $body = '', public string $route = '/bsc-chat/v1/web/context', public array $headers = array() ) {}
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
final class W3Db {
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
class_alias( W3Db::class, 'wpdb' );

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
	$GLOBALS['w3_routes'][ $args['methods'] . ' ' . $route ] = $args;
}

// ------------------------------------------------------------------ dobles de WooCommerce
/** Producto. Las propiedades públicas permiten cambiar precio, estado y existencias entre dos lecturas. */
class WC_Product {
	public function __construct(
		public int $id,
		public string $name,
		public string $price,
		public string $status = 'publish',
		public string $type = 'simple',
		public int $parent = 0,
		public int $stock = 10,
		public bool $in_stock = true,
		public bool $visible = true
	) {}
	public function get_id(): int { return $this->id; }
	public function get_catalog_visibility(): string { return 'visible'; }
	public function get_type(): string { return $this->type; }
	public function is_on_backorder( int $quantity ): bool { return false; }
	public function get_stock_status(): string { return $this->in_stock ? 'instock' : 'outofstock'; }
	public function variation_is_visible(): bool { return true; }
	public function get_name(): string { return $this->name; }
	public function get_status(): string { return $this->status; }
	public function is_visible(): bool { return $this->visible; }
	public function is_purchasable(): bool { return 'publish' === $this->status; }
	public function is_in_stock(): bool { return $this->in_stock; }
	public function has_enough_stock( int $quantity ): bool { return $this->in_stock && $this->stock >= $quantity; }
	public function get_price(): string { return $this->price; }
	public function get_permalink(): string { return 'https://tienda.test/producto/' . $this->id . '/'; }
	public function get_sku(): string { return 'SKU-' . $this->id; }
	public function is_type( string $type ): bool { return $this->type === $type; }
	public function get_parent_id(): int { return $this->parent; }
	public function get_children(): array { return array(); }
}
class WC_Product_Variation extends WC_Product {}

/** Carrito de un navegador. */
class WC_Cart {
	/** @var array<string,array<string,mixed>> */
	public array $contents = array();
	public int $saved      = 0;
	public function get_cart(): array {
		return $this->contents;
	}
	public function get_cart_contents(): array {
		return $this->contents;
	}
	public function set_cart_contents( array $contents ): void {
		$this->contents = $contents;
	}
	public function calculate_totals(): void {}
	public function set_session(): void {
		++$this->saved;
	}
	public function get_cart_contents_count(): int {
		return array_sum( array_column( $this->contents, 'quantity' ) );
	}
	public function add_to_cart( int $product_id, int $quantity, int $variation_id, array $variation, array $data ): string|false {
		if ( ! empty( $GLOBALS['w3']['fail_add'] ) ) {
			return false;
		}
		$product = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
		$key     = md5( $product_id . '|' . $variation_id );
		$held    = (int) ( $this->contents[ $key ]['quantity'] ?? 0 );
		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->has_enough_stock( $held + $quantity ) ) {
			return false;
		}
		$this->contents[ $key ] = array(
			'key'          => $key,
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'quantity'     => $held + $quantity,
			'data'         => $product,
		);
		return $key;
	}
}
/** Sesión de tienda de un navegador. */
final class W3Session {
	/** @var array<string,mixed> */
	public array $data = array();
	public bool $cookie = false;
	public function __construct( public string $customer ) {}
	public function has_session(): bool {
		return $this->cookie;
	}
	public function set_customer_session_cookie( bool $set ): void {
		$this->cookie = $set;
	}
	public function get_customer_id(): string {
		return $this->customer;
	}
	public function get( string $key, mixed $fallback = null ): mixed {
		return $this->data[ $key ] ?? $fallback;
	}
	public function set( string $key, mixed $value ): void {
		$this->data[ $key ] = $value;
	}
	public function save_data(): void {}
}
/** Objeto global de WooCommerce: en una petición REST empieza sin carrito ni sesión. */
final class W3Wc {
	public ?WC_Cart $cart       = null;
	public ?W3Session $session  = null;
}
/** Navegadores de la prueba: cada uno con su cookie, su carrito y su sesión de tienda. */
final class W3Shop {
	public static W3Wc $wc;
	/** @var array<string,array{cart:WC_Cart,session:W3Session,loaded:bool,owner:int}> */
	public static array $browsers = array();
	/** Usuario que WordPress fija en la petición: solo con un nonce válido de wp_rest (si no, 0). */
	public static int $request_user = 0;
	public static int $destroyed    = 0;
	public static string $current = 'A';
	public static int $loads      = 0;
	public static bool $broken    = false;

	public static function reset(): void {
		self::$wc       = new W3Wc();
		self::$loads    = 0;
		self::$broken   = false;
		self::$current  = 'A';
		self::$browsers = array();
		foreach ( array( 'A', 'B' ) as $name ) {
			self::$browsers[ $name ] = array(
				'cart'    => new WC_Cart(),
				'session' => new W3Session( 'cliente-' . $name ),
				'loaded'  => false,
				'owner'   => 0,
			);
		}
		self::$request_user = 0;
		self::$destroyed    = 0;
		$GLOBALS['w3'] = array(
			'fail_add' => false,
			'products' => array(
				1  => new WC_Product( 1, 'Crema Hidratante', '69900', 'publish', 'simple', 0, 3 ),
				2  => new WC_Product( 2, 'Borrador', '10000', 'draft' ),
				3  => new WC_Product( 3, 'Agotado', '10000', 'publish', 'simple', 0, 0, false ),
				4  => new WC_Product( 4, 'Variable', '45000', 'publish', 'variable' ),
				5  => new WC_Product( 5, 'Otro variable', '45000', 'publish', 'variable' ),
				6  => new WC_Product_Variation( 6, 'Variable 30 ml', '45000', 'publish', 'variation', 4, 5 ),
				7  => new WC_Product_Variation( 7, 'Variable 50 ml', '65000', 'publish', 'variation', 4, 0, false ),
				8  => new WC_Product_Variation( 8, 'Otro variable 30 ml', '45000', 'publish', 'variation', 5, 5 ),
				9  => new WC_Product( 9, 'Sérum', '120000', 'publish', 'simple', 0, 10 ),
				10 => new WC_Product( 10, 'Oculto', '10000', 'publish', 'simple', 0, 10, true, false ),
				11 => new WC_Product( 11, '<img src=x onerror=alert(1)> Limpiador', '30000', 'publish', 'simple', 0, 10 ),
				12 => new WC_Product( 12, 'Privado', '10000', 'private' ),
				13 => new WC_Product( 13, 'Con contraseña', '10000' ),
				14 => new WC_Product( 14, 'Programado', '10000', 'future' ),
				15 => new WC_Product( 15, "Nombre\u{202E}raro\x07", '10000' ),
			),
			'passwords' => array( 13 => 'clave' ),
			'terms'    => array(
				20 => (object) array( 'term_id' => 20, 'name' => 'Hidratantes', 'taxonomy' => 'product_cat' ),
				21 => (object) array( 'term_id' => 21, 'name' => 'Noticias', 'taxonomy' => 'category' ),
				22 => (object) array( 'term_id' => 22, 'name' => 'Etiqueta', 'taxonomy' => 'product_tag' ),
			),
		);
		self::select( 'A' );
	}

	/** Cambia de navegador: la cookie de WooCommerce decide qué carrito existe. */
	public static function select( string $name ): void {
		self::$current      = $name;
		$loaded             = self::$browsers[ $name ]['loaded'];
		self::$wc->cart     = $loaded ? self::$browsers[ $name ]['cart'] : null;
		self::$wc->session  = $loaded ? self::$browsers[ $name ]['session'] : null;
	}

	public static function cart( string $name = '' ): WC_Cart {
		return self::$browsers[ '' === $name ? self::$current : $name ]['cart'];
	}

	/** @return list<array{0:int,1:int,2:int}> Líneas (producto, variación, cantidad) ordenadas. */
	public static function lines( string $name = '' ): array {
		$out = array();
		foreach ( self::cart( $name )->contents as $item ) {
			$out[] = array( $item['product_id'], $item['variation_id'], $item['quantity'] );
		}
		sort( $out );
		return $out;
	}

	public static function units( string $name = '' ): int {
		return self::cart( $name )->get_cart_contents_count();
	}
}
function WC(): W3Wc { // phpcs:ignore
	return W3Shop::$wc;
}
/**
 * Como WooCommerce: crea el carrito y la sesión de la petición REST. Cuenta las cargas.
 * Una cookie de clienta con sesión que llega sin su usuario (REST sin nonce: usuario 0) destruye su sesión.
 */
function wc_load_cart(): void {
	if ( W3Shop::$broken ) {
		return;
	}
	++W3Shop::$loads;
	$browser = &W3Shop::$browsers[ W3Shop::$current ];
	if ( $browser['owner'] > 0 && W3Shop::$request_user !== $browser['owner'] ) {
		++W3Shop::$destroyed;
		$browser['cart']->contents = array();
		$browser['session']->data  = array();
		$browser['owner']          = 0;
	}
	unset( $browser );
	W3Shop::$browsers[ W3Shop::$current ]['loaded'] = true;
	W3Shop::select( W3Shop::$current );
}
function wc_get_product( int $id ): WC_Product|false {
	return $GLOBALS['w3']['products'][ $id ] ?? false;
}
function get_woocommerce_currency(): string {
	return 'COP';
}
function get_post_meta( int $id, string $key, bool $single ): mixed {
	return '';
}
function get_post_field( string $field, int $id ): string {
	return $GLOBALS['w3']['passwords'][ $id ] ?? '';
}
function get_term( int $id, string $taxonomy ): object|null {
	$term = $GLOBALS['w3']['terms'][ $id ] ?? null;
	return null !== $term && $taxonomy === $term->taxonomy ? $term : null;
}
function is_wp_error( mixed $value ): bool {
	return false;
}

// ------------------------------------------------------------------ utilidades de la prueba
function w3_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Código público de un Errors. */
function w3_code( Throwable $error ): string {
	if ( $error instanceof OperationRejected ) {
		return $error->reason;
	}
	w3_check( $error instanceof Errors, 'Se esperaba Errors y llegó ' . get_class( $error ) );
	return (string) ( new ReflectionProperty( Errors::class, 'code_name' ) )->getValue( $error );
}

/** @param callable():mixed $run Cuerpo que debe lanzar el código público indicado. */
function w3_rejects( callable $run, string $code, string $message ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		w3_check( $code === w3_code( $error ), $message . ' (código ' . ( $error instanceof Errors || $error instanceof OperationRejected ? w3_code( $error ) : get_class( $error ) ) . ')' );
		return;
	}
	w3_check( false, $message . ' (no se rechazó)' );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "WEB03 requiere la configuración MySQL desechable autorizada (bash tools/chat-test.sh WEB03).\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );

/** Conexión nueva a la base desechable. */
function w3_connect(): mysqli {
	global $user, $pass, $name, $endpoint;
	$connection = mysqli_connect( '127.0.0.1', $user, (string) $pass, $name, (int) $endpoint[1] );
	w3_check( $connection instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	w3_check( true === $connection->query( "SET time_zone = '+00:00'" ), 'UTC no disponible.' );
	return $connection;
}

const W3_T0      = 1797681600; // 2026-12-19 12:00:00 UTC.
const W3_ACCOUNT = 'bsc-web';

/** Mundo de un caso: conexión, servicios de la prueba, rutas montadas y tienda simulada. */
final class W3World {
	public W3Db $db;
	public Encryption $crypto;
	public FixedClock $clock;
	public VisitorSession $sessions;
	public WooSessionCart $woo;
	public PageContext $context;
	public AddToCart $cart;
	public WebCartController $controller;
	public bool $enabled     = true;
	public string $ip        = '203.0.113.7';
	public ?string $origin   = 'https://tienda.test';
	public ?string $fetch    = null;
	/** Cabecera X-WP-Nonce de la petición. */
	public ?string $nonce = null;
	/** La petición trae una cookie wordpress_logged_in_*. */
	public bool $login_cookie = false;
	/** @var array<string,array<string,mixed>> */
	public array $store = array();
	/** @var array<string,array<string,mixed>> */
	public array $routes = array();

	/** @param array<string,array{0:int,1:int}> $limits Límites propios por cubeta. */
	public function __construct( public string $prefix, array $limits = array(), ?mysqli $connection = null, ?\BSC\Chat\Application\Web\WebNudge $nudge = null ) {
		W3Shop::reset();
		$this->db       = new W3Db( $connection ?? w3_connect(), $prefix );
		$this->crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$this->clock    = new FixedClock( new DateTimeImmutable( '@' . W3_T0 ) );
		$this->sessions = new VisitorSession( $this->db, $this->crypto, $this->clock, W3_ACCOUNT );
		$this->woo      = new WooSessionCart( new WooCheckout() );
		$this->context  = new PageContext(
			fn( int $id ): ?array => $this->woo->product_page( $id ),
			fn( int $id ): ?array => $this->woo->category_page( $id ),
			fn( string $sid ): ?array => $this->store[ $sid ] ?? null,
			function ( string $sid, array $data, int $ttl ): void {
				$this->store[ $sid ] = $data;
			},
			fn(): array => $this->woo->lines(),
			$this->clock
		);
		$this->cart = new AddToCart(
			$this->woo,
			new BscCatalog(),
			$this->clock,
			fn( string $data ): string => bin2hex( $this->crypto->fingerprint( $data, 'web_cart_ticket' ) ),
			fn( string $subject ): bool => $this->sessions->hit( 'cartkey', $subject, 1, 30 )
		);
		$this->controller = new WebCartController(
			$this->sessions,
			$this->context,
			$this->cart,
			fn(): bool => $this->enabled,
			fn(): ?string => $this->ip,
			array_replace(
				array(
					'cartip'    => array( 5000, 60 ),
					'cartctx'   => array( 500, 60 ),
					'cartoffer' => array( 500, 60 ),
					'cartadd'   => array( 500, 60 ),
				),
				$limits
			),
			array( 'https://tienda.test', 'https://www.tienda.test' ),
			fn(): bool => $this->login_cookie,
			fn( string $nonce ): bool => in_array( $nonce, array( 'nonce-bueno', 'nonce-invitada' ), true ),
			fn(): int => W3Shop::$request_user,
			null,
			$nudge
		);
		$guard    = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
		$resolver = fn( string $class ): object => WebCartController::class === $class ? $this->controller : throw new RuntimeException( 'sin resolver' );
		$GLOBALS['w3_routes'] = array();
		$routes = new Routes( $guard, dirname( __DIR__, 2 ), $resolver );
		$routes->register();
		$this->routes = $GLOBALS['w3_routes'];
	}

	public function at( int $seconds ): void {
		$this->clock->set( new DateTimeImmutable( '@' . ( W3_T0 + $seconds ) ) );
	}

	public function clean(): void {
		foreach ( array( 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
			w3_check( true === $this->db->query( "TRUNCATE TABLE `{$this->prefix}bsc_chat_{$table}`" ), 'No se pudo vaciar ' . $table );
		}
	}

	public function count( string $table ): int {
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$this->prefix}bsc_chat_{$table}`" );
	}

	/**
	 * Llama una ruta pública como lo haría WordPress: permiso y después callback.
	 *
	 * @param string                     $path Ruta bajo /web/.
	 * @param array<string,mixed>|string $body Cuerpo JSON o texto crudo.
	 * @param string                     $as Navegador (cookie de WooCommerce) que hace la petición.
	 * @return array{0:int,1:mixed} Estado y datos, o estado y WP_Error.
	 */
	public function call( string $path, array|string $body, string $as = 'A' ): array {
		$route = $this->routes[ 'POST /web/' . $path ] ?? null;
		w3_check( null !== $route, 'Ruta no registrada: ' . $path );
		W3Shop::select( $as );
		$headers = array();
		if ( null !== $this->origin ) {
			$headers['origin'] = $this->origin;
		}
		if ( null !== $this->fetch ) {
			$headers['sec-fetch-site'] = $this->fetch;
		}
		if ( null !== $this->nonce ) {
			$headers['x-wp-nonce'] = $this->nonce;
		}
		// WordPress fija el usuario antes de los permisos, y solo con un nonce válido de wp_rest.
		W3Shop::$request_user = 'nonce-bueno' === $this->nonce ? W3Shop::$browsers[ $as ]['owner'] : 0;
		$request = new WP_REST_Request( 'POST', is_array( $body ) ? (string) json_encode( $body ) : $body, '/bsc-chat/v1/web/' . $path, $headers );
		$allowed = $route['permission_callback']( $request );
		if ( $allowed instanceof WP_Error ) {
			return array( $allowed->data['status'], $allowed );
		}
		$out = $route['callback']( $request );
		return $out instanceof WP_Error ? array( $out->data['status'], $out ) : array( $out->status, $out->data );
	}

	/** Abre una sesión de chat (WEB01) y devuelve su cadena firmada. */
	public function open(): string {
		return $this->sessions->open()['token'];
	}

	public function sid( string $session ): string {
		$sid = $this->sessions->peek( $session );
		w3_check( null !== $sid, 'La sesión no es válida.' );
		return $sid;
	}

	/** @return array{0:int,1:mixed} */
	public function context_call( string $session, mixed $kind, mixed $id, string $as = 'A' ): array {
		return $this->call( 'context', array( 'session' => $session, 'kind' => $kind, 'id' => $id ), $as );
	}

	/** @return array{0:int,1:mixed} */
	public function offer( string $session, int $product, ?int $variation = null, ?string $variant = null, ?int $quantity = null, string $as = 'A' ): array {
		$body = array( 'session' => $session, 'product_id' => $product );
		if ( null !== $variation ) {
			$body['variation_id'] = $variation;
		}
		if ( null !== $variant ) {
			$body['variant_key'] = $variant;
		}
		if ( null !== $quantity ) {
			$body['quantity'] = $quantity;
		}
		return $this->call( 'cart/offer', $body, $as );
	}

	/** Oferta aceptada: cuerpo listo para `add`. */
	public function accept( string $session, int $product, ?int $variation = null, ?int $quantity = null, string $as = 'A' ): array {
		[ $status, $data ] = $this->offer( $session, $product, $variation, null, $quantity, $as );
		w3_check( 200 === $status && isset( $data['offer']['ticket'] ), 'Oferta no emitida: ' . $status . ' ' . ( $data instanceof WP_Error ? $data->code : '' ) );
		$offer = $data['offer'];
		$body  = array(
			'session'     => $session,
			'key'         => self::uuid(),
			'ticket'      => $offer['ticket'],
			'confirm'     => true,
			'product_id'  => $offer['product_id'],
			'quantity'    => $offer['quantity'],
			'price_cents' => $offer['price_cents'],
		);
		if ( null !== $offer['variation_id'] ) {
			$body['variation_id'] = $offer['variation_id'];
		}
		return $body;
	}

	/** @param array<string,mixed> $body */
	public function add( array $body, string $as = 'A' ): array {
		return $this->call( 'cart/items', $body, $as );
	}

	public static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
}

/** Tablas de la suite a partir de las plantillas reales. */
function w3_create_tables( W3Db $db ): void {
	$templates = require __DIR__ . '/../../migrations/006_web.php';
	foreach ( array( 'web_sessions', 'web_outbox', 'web_rate' ) as $table ) {
		$sql = strtr( $templates[ $table ], array( '{prefix}' => $db->prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) );
		w3_check( true === $db->query( $sql ), 'No se pudo crear la tabla ' . $table );
	}
}

function w3_drop_prefix( mysqli $connection, string $prefix ): void {
	$tables = $connection->query( 'SHOW TABLES' );
	foreach ( $tables instanceof mysqli_result ? $tables->fetch_all() : array() as $row ) {
		if ( str_starts_with( $row[0], $prefix ) ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $row[0] . '`' );
		}
	}
}

// ------------------------------------------------------------------ modo hijo: una conexión propia que compite por la misma clave
if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	[ , , $prefix, $payload ] = array_pad( $argv, 4, '' );
	try {
		w3_check( 1 === preg_match( '/^w3[0-9a-f]{8}_$/D', $prefix ), 'Prefijo inválido.' );
		$body = json_decode( base64_decode( $payload, true ) ?: '', true, 8, JSON_THROW_ON_ERROR );
		$w    = new W3World( $prefix );
		fwrite( STDOUT, "READY\n" );
		fflush( STDOUT );
		w3_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
		[ $status ] = $w->add( $body );
		fwrite( STDOUT, $status . ':' . W3Shop::units() . "\n" );
		exit( 0 );
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'hijo: ' . get_class( $error ) . ' ' . $error->getMessage() . "\n" );
		exit( 1 );
	}
}

/** @return array{0:string,1:string} Primera línea que imprimió cada hijo. */
function w3_race( string $prefix, array $body ): array {
	$children = array();
	$pipes    = array();
	for ( $i = 0; $i < 2; $i++ ) {
		$children[ $i ] = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, base64_encode( (string) json_encode( $body ) ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
		w3_check( is_resource( $children[ $i ] ), 'No se pudo iniciar el proceso hijo.' );
	}
	foreach ( $pipes as $pair ) {
		w3_check( "READY\n" === fgets( $pair[1] ), 'El hijo no quedó preparado.' );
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
		w3_check( 0 === proc_close( $children[ $i ] ), 'El hijo falló.' );
	}
	return array( $out[0], $out[1] );
}

// ------------------------------------------------------------------ casos
$cases = array(
	'camino normal: contexto de ficha, oferta, confirmación y carrito de la tienda' => static function ( W3World $w ): void {
		$session = $w->open();
		$sid     = $w->sid( $session );
		[ $status, $data ] = $w->context_call( $session, 'product', 1 );
		w3_check( 200 === $status && 'product' === $data['context']['kind'] && 1 === $data['context']['id'] && 'Crema Hidratante' === $data['context']['label'], 'El contexto sale del catálogo.' );
		w3_check( array( 'context', 'cart' ) === array_keys( $data ) && array( 'units' => 0, 'lines' => 0 ) === $data['cart'], 'Carrito vacío en el contexto y forma exacta.' );
		w3_check( array() === W3Shop::lines(), 'El contexto no escribe en el carrito.' );
		w3_check( W3Shop::$loads >= 1, 'En REST se carga el carrito de WooCommerce de la petición.' );
		$current = $w->context->current( $sid );
		w3_check( null !== $current && 'product' === $current['kind'] && 1 === $current['id'] && array() === $current['cart'], 'El hilo puede leer el contexto.' );

		[ $status, $offer ] = $w->offer( $session, 1 );
		w3_check( 200 === $status && array( 'offer' ) === array_keys( $offer ), 'La oferta responde.' );
		$o = $offer['offer'];
		w3_check( 6990000 === $o['price_cents'] && 'COP' === $o['currency'] && 1 === $o['quantity'] && 'Crema Hidratante' === $o['label'] && null === $o['variation_id'], 'Precio y etiqueta salen del servidor.' );
		w3_check( array() === W3Shop::lines(), 'Ofrecer no agrega nada.' );

		$body = $w->accept( $session, 1 );
		[ $status, $added ] = $w->add( $body );
		w3_check( 200 === $status && 'added' === $added['status'] && array( 'status', 'cart' ) === array_keys( $added ) && array( 'units' => 1, 'lines' => 1 ) === $added['cart'], 'Se agrega una unidad: ' . json_encode( $added ) );
		w3_check( array( array( 1, 0, 1 ) ) === W3Shop::lines() && 1 === W3Shop::units(), 'El carrito de WooCommerce tiene la unidad.' );
		w3_check( W3Shop::cart()->saved > 0, 'La sesión de la tienda se guarda con el carrito.' );
		w3_check( true === W3Shop::$browsers['A']['session']->cookie, 'La visitante recibe su cookie de sesión de la tienda.' );
		w3_check( array() === W3Shop::lines( 'B' ), 'El carrito de otro navegador no cambia.' );

		[ , $again ] = $w->context_call( $session, 'product', 1 );
		w3_check( array( 'units' => 1, 'lines' => 1 ) === $again['cart'], 'El contexto ve el carrito actual.' );
		$current = $w->context->current( $sid );
		w3_check( array( array( 'product_id' => 1, 'variation_id' => null, 'quantity' => 1 ) ) === $current['cart'] && 1 === $current['units'], 'El hilo recibe solo identificadores y cantidades.' );
		$json = (string) json_encode( $w->store[ $sid ] );
		w3_check( ! str_contains( $json, 'cliente-A' ) && ! str_contains( $json, 'Crema' ) && array( 'v', 'kind', 'id', 'at', 'user', 'cart' ) === array_keys( $w->store[ $sid ] ), 'El almacén guarda identificadores y cantidades, no la clave de la sesión de tienda ni nombres.' );

		[ , $category ] = $w->context_call( $session, 'category', 20 );
		w3_check( 'category' === $category['context']['kind'] && 'Hidratantes' === $category['context']['label'], 'Contexto de categoría.' );
	},

	'producto inexistente, despublicado, oculto o agotado se rechaza sin distinguir el motivo' => static function ( W3World $w ): void {
		$session = $w->open();
		$seen    = array();
		foreach ( array( 'inexistente' => 999, 'borrador' => 2, 'agotado' => 3, 'oculto' => 10 ) as $label => $id ) {
			[ $status, $error ] = $w->offer( $session, $id );
			w3_check( 422 === $status && $error instanceof WP_Error, $label . ' no se ofrece (' . $status . ').' );
			$seen[ $error->code . '|' . $error->message ] = true;
		}
		w3_check( 1 === count( $seen ), 'Todos los motivos se ven igual.' );
		[ $status ] = $w->context_call( $session, 'product', 2 );
		[ $other ]  = $w->context_call( $session, 'product', 999 );
		w3_check( 404 === $status && 404 === $other, 'Contexto de un borrador o de un inexistente: no existe.' );
		// Cambia entre la oferta y el clic: se revalida con el catálogo en el momento de agregar.
		$body = $w->accept( $session, 1 );
		$GLOBALS['w3']['products'][1]->status = 'draft';
		[ $status ] = $w->add( $body );
		w3_check( 422 === $status && array() === W3Shop::lines(), 'Despublicado tras la oferta: no se agrega.' );
		$GLOBALS['w3']['products'][1]->status   = 'publish';
		$GLOBALS['w3']['products'][1]->in_stock = false;
		[ $status ] = $w->add( $body );
		w3_check( 422 === $status && array() === W3Shop::lines(), 'Agotado tras la oferta: no se agrega.' );
		$GLOBALS['w3']['products'][1]->in_stock = true;
		[ $status, $ok ] = $w->add( $body );
		w3_check( 200 === $status && 'added' === $ok['status'] && 1 === W3Shop::units(), 'Con el producto de vuelta, la misma aceptación sirve: los rechazos no consumen la clave.' );
	},

	'producto variable sin variante, con variante ajena o agotada se rechaza' => static function ( W3World $w ): void {
		$session = $w->open();
		[ $status ] = $w->offer( $session, 4 );
		w3_check( 422 === $status, 'Variable sin variante.' );
		[ $status ] = $w->offer( $session, 4, 8 );
		w3_check( 422 === $status, 'Variante de otro producto.' );
		[ $status ] = $w->offer( $session, 4, 7 );
		w3_check( 422 === $status, 'Variante agotada.' );
		[ $status ] = $w->offer( $session, 4, 999 );
		w3_check( 422 === $status, 'Variante inexistente.' );
		[ $status ] = $w->offer( $session, 1, 6 );
		w3_check( 422 === $status, 'Variante sobre un producto simple.' );
		[ $status ] = $w->offer( $session, 4, null, 'rojo-s' );
		w3_check( 422 === $status, 'Clave de variante inventada.' );
		$body = $w->accept( $session, 4, 6 );
		[ $status, $data ] = $w->add( $body );
		w3_check( 200 === $status && 'added' === $data['status'] && array( array( 4, 6, 1 ) ) === W3Shop::lines(), 'Con variante válida se agrega esa variante.' );
		// Una aceptación de la variante no sirve para otra: la firma cubre la variante.
		$forged                 = $w->accept( $session, 9 );
		$forged['product_id']   = 4;
		$forged['variation_id'] = 6;
		[ $status ] = $w->add( $forged );
		w3_check( 403 === $status && array( array( 4, 6, 1 ) ) === W3Shop::lines(), 'La firma no se transfiere a otra línea.' );
	},

	'cantidad absurda o más que las existencias' => static function ( W3World $w ): void {
		$session = $w->open();
		foreach ( array( 0, -1, 6, 999, 1000000 ) as $quantity ) {
			[ $status ] = $w->offer( $session, 1, null, null, $quantity );
			w3_check( 400 === $status, 'Cantidad ' . $quantity . ' rechazada por el contrato.' );
		}
		foreach ( array( '2', 1.5, true, null, array( 1 ) ) as $quantity ) {
			[ $status ] = $w->call( 'cart/offer', array( 'session' => $session, 'product_id' => 1, 'quantity' => $quantity ) );
			w3_check( 400 === $status, 'Cantidad de tipo inválido.' );
		}
		foreach ( array( 0, 6, 999, '2', 1.5, true ) as $quantity ) {
			w3_rejects( fn() => $w->cart->offer( $w->sid( $session ), 1, null, null, $quantity ), 'invalid_request', 'El caso de uso no confía en el contrato: ' . var_export( $quantity, true ) );
		}
		[ $status ] = $w->offer( $session, 1, null, null, 5 );
		w3_check( 422 === $status, 'Cinco unidades con tres en existencia no se ofrecen.' );
		$first = $w->accept( $session, 1, null, 2 );
		[ $status ] = $w->add( $first );
		w3_check( 200 === $status && 2 === W3Shop::units(), 'Dos unidades caben.' );
		$second = $w->accept( $session, 1, null, 1 );
		[ $status ] = $w->add( $second );
		w3_check( 200 === $status && 3 === W3Shop::units(), 'La tercera cabe.' );
		[ $status ] = $w->offer( $session, 1, null, null, 1 );
		w3_check( 422 === $status && 3 === W3Shop::units(), 'Con lo que ya hay en el carrito no queda existencia: nada más se ofrece.' );
		$GLOBALS['w3']['products'][1]->stock = 10;
		$late = $w->accept( $session, 1, null, 1 );
		$GLOBALS['w3']['products'][1]->stock = 3;
		[ $status ] = $w->add( $late );
		w3_check( 422 === $status && 3 === W3Shop::units(), 'Las existencias se vuelven a leer al agregar.' );
	},

	'otra sesión: la oferta, el carrito y la clave no cruzan' => static function ( W3World $w ): void {
		$a = $w->open();
		$b = $w->open();
		$body = $w->accept( $a, 1 );
		// Quien presenta la oferta de A con la sesión de chat de B no la puede usar.
		$stolen            = $body;
		$stolen['session'] = $b;
		[ $status ] = $w->add( $stolen, 'B' );
		w3_check( 403 === $status && array() === W3Shop::lines( 'B' ) && array() === W3Shop::lines( 'A' ), 'La oferta de A no sirve con la sesión de B.' );
		// Nada que identifique un carrito o una sesión viaja desde el cliente.
		foreach ( array( 'cart_id', 'customer_id', 'wc_session', 'session_id', 'cart_key', 'user_id' ) as $field ) {
			$extra           = $body;
			$extra[ $field ] = 'cliente-B';
			[ $status ] = $w->add( $extra );
			w3_check( 400 === $status && array() === W3Shop::lines( 'A' ) && array() === W3Shop::lines( 'B' ), "El campo {$field} no existe en el contrato." );
		}
		[ $status ] = $w->add( $body, 'A' );
		w3_check( 200 === $status && array( array( 1, 0, 1 ) ) === W3Shop::lines( 'A' ) && array() === W3Shop::lines( 'B' ), 'La cookie de A llena el carrito de A.' );
		// B usa la misma clave de idempotencia y su propia oferta: su carrito es otro.
		$mine        = $w->accept( $b, 1, null, null, 'B' );
		$mine['key'] = $body['key'];
		[ $status, $data ] = $w->add( $mine, 'B' );
		w3_check( 200 === $status && 'added' === $data['status'] && array( array( 1, 0, 1 ) ) === W3Shop::lines( 'B' ) && 1 === W3Shop::units( 'A' ), 'La clave de A no bloquea ni repite en el carrito de B.' );
		// Un contexto de A no lo lee B.
		$w->context_call( $a, 'product', 1 );
		w3_check( null !== $w->context->current( $w->sid( $a ) ) && null === $w->context->current( $w->sid( $b ) ), 'El contexto es de su sesión.' );
		// La tienda sin sesión (WooCommerce no pudo iniciar el carrito) falla cerrada.
		$other = $w->accept( $a, 9 );
		W3Shop::reset();
		W3Shop::$broken = true;
		[ $status ] = $w->add( $other );
		w3_check( 503 === $status && array() === W3Shop::lines(), 'Sin carrito de la tienda no se inventa uno.' );
	},

	'sin confirmación, con oferta falsa o vencida no se agrega' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1 );
		$no      = $body;
		$no['confirm'] = false;
		[ $status ] = $w->add( $no );
		w3_check( 400 === $status && array() === W3Shop::lines(), 'confirm=false.' );
		$missing = $body;
		unset( $missing['confirm'] );
		[ $status ] = $w->add( $missing );
		w3_check( 400 === $status && array() === W3Shop::lines(), 'Sin confirm.' );
		foreach ( array( 'true', 1, 'yes', null ) as $value ) {
			$odd            = $body;
			$odd['confirm'] = $value;
			[ $status ] = $w->add( $odd );
			w3_check( 400 === $status && array() === W3Shop::lines(), 'confirm no booleano.' );
		}
		w3_rejects( fn() => $w->cart->add( $w->sid( $session ), $body['key'], 'true', $body['ticket'], 1, null, null, 1, $body['price_cents'] ), 'invalid_request', 'El caso de uso exige true estricto.' );
		$no_ticket = $body;
		unset( $no_ticket['ticket'] );
		[ $status ] = $w->add( $no_ticket );
		w3_check( 400 === $status, 'Sin oferta.' );
		foreach ( array( 'x', str_repeat( 'a', 70 ), '123.' . str_repeat( 'a', 64 ), '123.' . str_repeat( 'a', 16 ) . '.' . str_repeat( 'a', 64 ), substr( $body['ticket'], 0, -1 ) . ( 'a' === substr( $body['ticket'], -1 ) ? 'b' : 'a' ) ) as $ticket ) {
			$bad           = $body;
			$bad['ticket'] = $ticket;
			[ $status ] = $w->add( $bad );
			w3_check( 403 === $status && array() === W3Shop::lines(), 'Oferta alterada o inventada.' );
		}
		$cheap                = $body;
		$cheap['price_cents'] = 100;
		[ $status ] = $w->add( $cheap );
		w3_check( 403 === $status && array() === W3Shop::lines(), 'Cambiar el precio visto invalida la oferta.' );
		$more             = $body;
		$more['quantity'] = 2;
		[ $status ] = $w->add( $more );
		w3_check( 403 === $status && array() === W3Shop::lines(), 'Cambiar la cantidad invalida la oferta.' );
		$w->at( AddToCart::TICKET_TTL + 1 );
		[ $status ] = $w->add( $body );
		w3_check( 403 === $status && array() === W3Shop::lines(), 'Oferta vencida.' );
		// La oferta nueva sí sirve; las anteriores no gastaron la clave.
		$fresh = $w->accept( $session, 1 );
		$fresh['key'] = $body['key'];
		[ $status, $data ] = $w->add( $fresh );
		w3_check( 200 === $status && 'added' === $data['status'], 'Con oferta y confirmación se agrega.' );
	},

	'repetición con la misma clave: una sola unidad' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1 );
		[ $first, $a ]  = $w->add( $body );
		[ $second, $b ] = $w->add( $body );
		w3_check( 200 === $first && 200 === $second && 'added' === $a['status'] && 'repeated' === $b['status'], 'Primera agrega y segunda repite.' );
		w3_check( 1 === W3Shop::units() && array( 'units' => 1, 'lines' => 1 ) === $b['cart'], 'El carrito conserva una unidad.' );
		$w->at( AddToCart::TICKET_TTL + 5 );
		$session2 = $session;
		[ $third, $c ] = $w->add( $body );
		w3_check( 200 === $third && 'repeated' === $c['status'] && 1 === W3Shop::units(), 'Un reintento tardío tras perder la respuesta sigue siendo el mismo agregado.' );
		$other                = $w->accept( $session2, 9 );
		$other['key']         = $body['key'];
		[ $conflict, $error ] = $w->add( $other );
		w3_check( 409 === $conflict && $error instanceof WP_Error && 1 === W3Shop::units() && array( array( 1, 0, 1 ) ) === W3Shop::lines(), 'La misma clave con otra línea es un conflicto y no cambia nada.' );
		$bad = $w->accept( $session2, 1 );
		$bad['key'] = 'no-es-uuid';
		[ $status ] = $w->add( $bad );
		w3_check( 400 === $status, 'La clave debe ser un UUID.' );
		// Otro clic confirmado (clave nueva) sí suma otra unidad.
		$again = $w->accept( $session2, 1 );
		[ $status, $d ] = $w->add( $again );
		w3_check( 200 === $status && 'added' === $d['status'] && 2 === W3Shop::units(), 'Una aceptación nueva es otra unidad.' );
		// Otra petición ya está agregando con esa clave: no se duplica.
		$busy = $w->accept( $session2, 9 );
		w3_check( true === $w->sessions->hit( 'cartkey', $w->sid( $session2 ) . '|' . substr( $busy['ticket'], strrpos( $busy['ticket'], '.' ) + 1 ), 1, 30 ), 'Otra petición reclama la clave.' );
		[ $status ] = $w->add( $busy );
		w3_check( 409 === $status && 2 === W3Shop::units(), 'Con la clave reclamada por otra petición se pide reintentar y no se suma.' );
		// Un fallo de la tienda deja el carrito como estaba y se puede aceptar de nuevo con otra clave.
		$fail = $w->accept( $session2, 9 );
		$GLOBALS['w3']['fail_add'] = true;
		[ $status ] = $w->add( $fail );
		w3_check( 503 === $status && 2 === W3Shop::units() && array( array( 1, 0, 2 ) ) === W3Shop::lines(), 'La tienda rechaza: se restaura el carrito.' );
		$GLOBALS['w3']['fail_add'] = false;
		$retry = $w->accept( $session2, 9 );
		[ $status, $d ] = $w->add( $retry );
		w3_check( 200 === $status && 'added' === $d['status'] && 3 === W3Shop::units(), 'Tras el fallo, una aceptación nueva funciona.' );
	},

	'carrera: dos conexiones con la misma clave agregan una sola vez' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 9 );
		[ $a, $b ] = w3_race( $w->prefix, $body );
		$statuses = array( explode( ':', $a )[0], explode( ':', $b )[0] );
		sort( $statuses );
		w3_check( array( '200', '409' ) === $statuses, 'Una agrega y la otra espera: ' . $a . ' / ' . $b );
		$subject = bin2hex( $w->crypto->fingerprint( 'cartkey|' . $w->sid( $session ) . '|' . substr( $body['ticket'], strrpos( $body['ticket'], '.' ) + 1 ), 'web_rate:' . W3_ACCOUNT ) );
		w3_check( '2' === $w->db->get_var( "SELECT hits FROM `{$w->prefix}bsc_chat_web_rate` WHERE bucket=UNHEX('{$subject}')" ), 'El contador atómico vio las dos peticiones.' );
	},

	'Origin ajeno, ausente o de otro sitio: nada se escribe' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1 );
		$rate    = $w->count( 'web_rate' );
		$loads   = W3Shop::$loads;
		$calls   = array(
			'context' => array( 'session' => $session, 'kind' => 'product', 'id' => 1 ),
			'offer'   => array( 'session' => $session, 'product_id' => 1 ),
			'items'   => $body,
		);
		$paths = array( 'context' => 'context', 'offer' => 'cart/offer', 'items' => 'cart/items' );
		foreach ( array( 'https://evil.test', 'https://tienda.test.evil.test', 'http://evil.test', 'null', 'https://tienda.test:8443', 'https://www.tienda.test@evil.test' ) as $origin ) {
			$w->origin = $origin;
			foreach ( $calls as $name => $payload ) {
				[ $status ] = $w->call( $paths[ $name ], $payload );
				w3_check( 403 === $status, "Origin {$origin} en {$name}." );
			}
		}
		$w->origin = null;
		foreach ( $calls as $name => $payload ) {
			[ $status ] = $w->call( $paths[ $name ], $payload );
			w3_check( 403 === $status, "Sin Origin ni Sec-Fetch-Site en {$name}: con cookies de tienda no se acepta." );
		}
		$w->fetch = 'cross-site';
		[ $status ] = $w->call( 'cart/items', $body );
		w3_check( 403 === $status, 'Sec-Fetch-Site cross-site sin Origin.' );
		$w->origin = 'https://tienda.test';
		[ $status ] = $w->call( 'cart/items', $body );
		w3_check( 403 === $status, 'Sec-Fetch-Site cross-site aunque el Origin sea del sitio.' );
		$w->fetch = 'same-site';
		$w->origin = null;
		[ $status ] = $w->call( 'cart/items', $body );
		w3_check( 403 === $status, 'same-site sin Origin tampoco.' );
		w3_check( array() === W3Shop::lines() && $rate === $w->count( 'web_rate' ) && $loads === W3Shop::$loads, 'Ni carrito, ni contadores, ni carga de WooCommerce.' );
		$w->fetch = 'same-origin';
		[ $status, $ok ] = $w->call( 'cart/items', $body );
		w3_check( 200 === $status && 'added' === $ok['status'], 'Mismo origen sin cabecera Origin (navegadores que no la envían): se acepta.' );
		$w->fetch  = null;
		$w->origin = 'HTTPS://WWW.TIENDA.TEST';
		[ $status ] = $w->call( 'context', $calls['context'] );
		w3_check( 200 === $status, 'El Origin del sitio, en cualquier capitalización y con www, se acepta.' );
	},

	'canal apagado: ninguna ruta responde y no se toca la tienda' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1 );
		$w->enabled = false;
		$rate       = $w->count( 'web_rate' );
		$loads      = W3Shop::$loads;
		foreach ( array(
			'context'    => array( 'session' => $session, 'kind' => 'product', 'id' => 1 ),
			'cart/offer' => array( 'session' => $session, 'product_id' => 1 ),
			'cart/items' => $body,
		) as $path => $payload ) {
			[ $status, $error ] = $w->call( $path, $payload );
			w3_check( 403 === $status && 'bsc_chat_forbidden' === $error->code, "Apagado: {$path}." );
		}
		w3_check( array() === W3Shop::lines() && array() === $w->store && $rate === $w->count( 'web_rate' ) && $loads === W3Shop::$loads, 'Sin escrituras, sin contexto y sin cargar el carrito.' );
		// Aunque alguien invoque el manejador sin pasar por la guardia.
		w3_rejects( fn() => $w->controller->add( 0, array(), $body, array() ), 'forbidden', 'El manejador vuelve a comprobar el interruptor (add).' );
		w3_rejects( fn() => $w->controller->offer( 0, array(), array( 'session' => $session, 'product_id' => 1 ), array() ), 'forbidden', 'offer.' );
		w3_rejects( fn() => $w->controller->context( 0, array(), array( 'session' => $session, 'kind' => 'product', 'id' => 1 ), array() ), 'forbidden', 'context.' );
		w3_check( array() === W3Shop::lines() && array() === $w->store, 'Nada cambió.' );
		$w->enabled = true;
		[ $status ] = $w->add( $body );
		w3_check( 200 === $status && 1 === W3Shop::units(), 'Encendido de nuevo, la misma aceptación vale.' );
	},

	'contexto manipulado: solo tipo e identificador, validados contra el catálogo' => static function ( W3World $w ): void {
		$session = $w->open();
		$sid     = $w->sid( $session );
		$bad_kinds = array( 'order', 'PRODUCT', ' product', '', 'product<script>', '../product', 'cart', '1', array( 'product' ), null, 1, true );
		foreach ( $bad_kinds as $kind ) {
			[ $status ] = $w->context_call( $session, $kind, 1 );
			w3_check( 400 === $status, 'Tipo rechazado por el contrato: ' . json_encode( $kind ) );
			w3_rejects( fn() => $w->context->record( $sid, $kind, 1 ), 'invalid_request', 'Tipo rechazado por el caso de uso: ' . json_encode( $kind ) );
		}
		foreach ( array( 0, -5, 2147483648, 99999999999, '1', '12abc', '1; DROP', 1.5, true, null, array( 1 ), '<b>1</b>' ) as $id ) {
			[ $status ] = $w->context_call( $session, 'product', $id );
			w3_check( 400 === $status, 'Identificador rechazado por el contrato: ' . json_encode( $id ) );
			w3_rejects( fn() => $w->context->record( $sid, 'product', $id ), 'invalid_request', 'Identificador rechazado por el caso de uso: ' . json_encode( $id ) );
		}
		foreach ( array( 'label' => 'Oferta', 'url' => 'https://evil.test/', 'html' => '<b>x</b>', 'path' => '/producto/x/', 'page' => '/producto/x/', 'cart' => array( 1 ) ) as $field => $value ) {
			[ $status ] = $w->call( 'context', array( 'session' => $session, 'kind' => 'product', 'id' => 1, $field => $value ) );
			w3_check( 400 === $status, "Un campo {$field} no admitido se rechaza." );
		}
		w3_check( array() === $w->store, 'Nada de lo rechazado se guardó.' );
		[ $status ] = $w->context_call( $session, 'category', 1 );
		w3_check( 404 === $status, 'Un producto no es una categoría.' );
		[ $status ] = $w->context_call( $session, 'category', 21 );
		w3_check( 404 === $status, 'Un término de otra taxonomía no es una categoría de tienda.' );
		[ $status ] = $w->context_call( $session, 'product', 20 );
		w3_check( 404 === $status && array() === $w->store, 'Una categoría no es un producto.' );
		// La etiqueta sale del catálogo y se limpia: ningún marcado llega al hilo.
		[ $status, $data ] = $w->context_call( $session, 'product', 11 );
		w3_check( 200 === $status && ! str_contains( $data['context']['label'], '<' ) && ! str_contains( $data['context']['label'], '>' ) && str_contains( $data['context']['label'], 'Limpiador' ), 'Sin marcado en la etiqueta: ' . $data['context']['label'] );
		$stored = $w->context->current( $sid );
		w3_check( null !== $stored && ! str_contains( (string) json_encode( $stored ), '<' ), 'Tampoco en lo que lee el hilo.' );
		w3_check( array( 'kind', 'id', 'label', 'cart', 'units', 'customer_signed_in', 'customer_id' ) === array_keys( $stored ) && false === $stored['customer_signed_in'] && null === $stored['customer_id'], 'Forma cerrada de lo que lee el hilo.' );
		// El almacén alterado o caducado no se cree.
		$w->store[ $sid ]['kind'] = '../etc/passwd';
		w3_check( null === $w->context->current( $sid ), 'Un tipo alterado en el almacén se descarta.' );
		$w->context_call( $session, 'product', 1 );
		$w->store[ $sid ]['id'] = '1 OR 1=1';
		w3_check( null === $w->context->current( $sid ), 'Un identificador alterado se descarta.' );
		$w->context_call( $session, 'product', 1 );
		$GLOBALS['w3']['products'][1]->status = 'draft';
		w3_check( null === $w->context->current( $sid ), 'Si el producto deja de ser público, el contexto se descarta.' );
		$GLOBALS['w3']['products'][1]->status = 'publish';
		w3_check( null !== $w->context->current( $sid ), 'Y vuelve cuando lo es.' );
		$w->at( PageContext::TTL + 1 );
		w3_check( null === $w->context->current( $sid ), 'El contexto caduca.' );
		w3_check( null === $w->context->current( 'no-es-un-sid' ) && null === $w->context->current( str_repeat( 'a', 32 ) ), 'Sesiones inventadas no tienen contexto.' );
		w3_rejects( fn() => $w->context->record( 'no-es-un-sid', 'product', 1 ), 'invalid_request', 'Un sid con forma inválida no se guarda.' );
	},

	'el precio cambió: se pide aceptación nueva y nada se agrega' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1 );
		$GLOBALS['w3']['products'][1]->price = '79900';
		[ $status, $data ] = $w->add( $body );
		w3_check( 200 === $status && 'price_changed' === $data['status'] && array( 'status', 'offer' ) === array_keys( $data ), 'Se informa el cambio.' );
		w3_check( 7990000 === $data['offer']['price_cents'] && array() === W3Shop::lines(), 'Precio nuevo del servidor y carrito intacto.' );
		w3_check( $data['offer']['ticket'] !== $body['ticket'], 'La oferta nueva trae su propia firma.' );
		[ $status, $again ] = $w->add( $body );
		w3_check( 200 === $status && 'price_changed' === $again['status'] && array() === W3Shop::lines(), 'Repetir la aceptación vieja no agrega.' );
		$new = array( 'ticket' => $data['offer']['ticket'], 'price_cents' => $data['offer']['price_cents'], 'key' => W3World::uuid() ) + $body;
		[ $status, $ok ] = $w->add( $new );
		w3_check( 200 === $status && 'added' === $ok['status'] && array( array( 1, 0, 1 ) ) === W3Shop::lines(), 'Con la aceptación nueva, se agrega.' );
	},

	'límite de frecuencia por sesión y por IP' => static function ( W3World $w ): void {
		$limited = new W3World( $w->prefix, array( 'cartadd' => array( 2, 60 ), 'cartctx' => array( 2, 60 ), 'cartoffer' => array( 2, 60 ), 'cartip' => array( 50, 60 ) ), $w->db->connection );
		$session = $limited->open();
		$body    = $limited->accept( $session, 9 );
		[ $status ] = $limited->add( $body );
		w3_check( 200 === $status, 'Primero.' );
		[ $status ] = $limited->add( $body );
		w3_check( 200 === $status, 'Segundo (repetido).' );
		[ $status, $error ] = $limited->add( $body );
		w3_check( 429 === $status && 'bsc_chat_rate_limited' === $error->code && 1 === W3Shop::units(), 'Tercero: demasiadas peticiones, sin efecto.' );
		[ $status ] = $limited->context_call( $session, 'product', 1 );
		[ $status2 ] = $limited->context_call( $session, 'product', 1 );
		[ $status3 ] = $limited->context_call( $session, 'product', 1 );
		w3_check( 200 === $status && 200 === $status2 && 429 === $status3, 'Contexto limitado por sesión.' );
		$other = $limited->open();
		[ $status ] = $limited->context_call( $other, 'product', 1 );
		w3_check( 200 === $status, 'Otra sesión tiene su propio contador.' );
		$small = new W3World( $w->prefix, array( 'cartip' => array( 3, 60 ) ), $w->db->connection );
		$small->ip = '198.51.100.9';
		$s         = $small->open();
		$codes     = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$codes[] = $small->context_call( $s, 'product', 1 )[0];
		}
		w3_check( array( 200, 200, 200, 429, 429 ) === $codes, 'La IP también tiene límite: ' . implode( ',', $codes ) );
		$none = new W3World( $w->prefix, array(), $w->db->connection );
		$none->ip = '';
		[ $status ] = $none->context_call( $s, 'product', 1 );
		w3_check( 403 === $status, 'Sin IP identificable no se atiende.' );
	},

	'sesión de chat inválida: mismo rechazo sin detalle y sin tocar la tienda' => static function ( W3World $w ): void {
		$good = $w->open();
		$p    = explode( '.', $good );
		$bad  = array(
			'firma alterada' => $p[0] . '.' . $p[1] . '.' . $p[2] . '.' . $p[3] . '.' . ( 'a' === $p[4][0] ? 'b' : 'a' ) . substr( $p[4], 1 ),
			'basura'         => str_repeat( 'x', 120 ),
			'inventada'      => 'bsc1.' . str_repeat( '0', 32 ) . '.1.' . $p[3] . '.' . str_repeat( '0', 64 ),
		);
		$seen = array();
		foreach ( $bad as $label => $token ) {
			foreach ( array(
				'context'    => array( 'session' => $token, 'kind' => 'product', 'id' => 1 ),
				'cart/offer' => array( 'session' => $token, 'product_id' => 1 ),
				'cart/items' => array( 'session' => $token, 'key' => W3World::uuid(), 'ticket' => '1.' . str_repeat( 'a', 64 ), 'confirm' => true, 'product_id' => 1, 'price_cents' => 100 ),
			) as $path => $payload ) {
				[ $status, $error ] = $w->call( $path, $payload );
				w3_check( $error instanceof WP_Error && in_array( $status, array( 400, 403 ), true ), "{$label} en {$path}: {$status}" );
				$seen[ $status . '|' . $error->code ] = true;
			}
		}
		w3_check( array( '403|bsc_chat_forbidden' ) === array_values( array_filter( array_keys( $seen ), static fn( string $k ): bool => str_starts_with( $k, '403' ) ) ), 'Mismo rechazo para todos.' );
		$w->sessions->revoke( $w->sid( $good ) );
		[ $status ] = $w->context_call( $good, 'product', 1 );
		w3_check( 403 === $status && array() === W3Shop::lines() && array() === $w->store && 0 === W3Shop::$loads, 'Una sesión revocada no sirve y no se toca la tienda.' );
	},

	'sesión rotada: la respuesta trae la sesión nueva' => static function ( W3World $w ): void {
		$session = $w->open();
		$w->at( VisitorSession::ROTATE_AFTER + 1 );
		[ $status, $data ] = $w->context_call( $session, 'product', 1 );
		w3_check( 200 === $status && is_string( $data['session'] ?? null ) && null !== $w->sessions->peek( $data['session'] ), 'El contexto devuelve la sesión rotada.' );
		w3_check( $w->sid( $data['session'] ) === $w->sid( $session ), 'Es la misma conversación.' );
	},

	'oferta de un solo uso: la misma oferta con cualquier clave agrega una vez' => static function ( W3World $w ): void {
		$session = $w->open();
		$body    = $w->accept( $session, 1, null, 1 );
		$status  = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$try        = $body;
			$try['key'] = 0 === $i ? $body['key'] : W3World::uuid();
			[ , $data ] = $w->add( $try );
			$status[]   = $data['status'];
		}
		w3_check( array( 'added', 'repeated', 'repeated', 'repeated', 'repeated', 'repeated' ) === $status && 1 === W3Shop::units(), 'Seis claves distintas con la misma oferta: una unidad. ' . implode( ',', $status ) );
		$w->at( AddToCart::TICKET_TTL + 5 );
		[ , $late ] = $w->add( array( 'key' => W3World::uuid() ) + $body );
		w3_check( 'repeated' === $late['status'] && 1 === W3Shop::units(), 'Vencida la oferta, la repetición sigue siendo la misma.' );
		// La clave de una oferta no se puede reutilizar con otra.
		$w->at( 0 );
		$other        = $w->accept( $session, 9, null, 1 );
		$other['key'] = $body['key'];
		[ $conflict ] = $w->add( $other );
		w3_check( 409 === $conflict && 1 === W3Shop::units(), 'La clave ya ligada a otra oferta es un conflicto.' );
		// Otra aceptación (oferta nueva) sí es otra unidad.
		[ , $next ] = $w->add( $w->accept( $session, 1, null, 1 ) );
		w3_check( 'added' === $next['status'] && 2 === W3Shop::units(), 'Una oferta nueva es otra unidad.' );
		// Oferta falsa: ni se toca la tienda.
		$loads         = W3Shop::$loads;
		$fake          = $w->accept( $session, 1, null, 1 );
		$loads         = W3Shop::$loads;
		$fake['ticket'] = '1800000000.' . str_repeat( '0', 16 ) . '.' . str_repeat( '0', 64 );
		[ $forbidden ] = $w->add( $fake );
		w3_check( 403 === $forbidden && $loads === W3Shop::$loads && 2 === W3Shop::units(), 'Una oferta sin firma válida se rechaza antes de cargar la tienda.' );
	},

	'clienta con sesión: sin nonce no se toca su sesión; con nonce el producto va a su carrito' => static function ( W3World $w ): void {
		$session = $w->open();
		$sid     = $w->sid( $session );
		// Clienta 5 con sesión de tienda y una línea ya en su carrito.
		W3Shop::$browsers['A']['owner']  = 5;
		W3Shop::$browsers['A']['loaded'] = true;
		W3Shop::$browsers['A']['cart']->add_to_cart( 9, 2, 0, array(), array() );
		W3Shop::select( 'A' );
		$w->login_cookie = true;
		$w->nonce        = 'nonce-bueno';
		$body            = $w->accept( $session, 1, null, 1 );
		w3_check( array( array( 9, 0, 2 ) ) === W3Shop::lines() && 0 === W3Shop::$destroyed, 'Con nonce, ofrecer no daña su carrito.' );
		$loads = W3Shop::$loads;
		W3Shop::$browsers['A']['session']->data['fila'] = 'woocommerce_sessions de la clienta 5';
		// Cookie caducada o inválida: WordPress deja el usuario en 0 aunque el nonce sea válido (de invitada).
		foreach ( array( 'sin nonce' => null, 'nonce falso' => 'nonce-malo', 'nonce vacío' => '', 'cookie inválida con nonce de invitada' => 'nonce-invitada' ) as $label => $nonce ) {
			$w->nonce = $nonce;
			foreach ( array(
				'context'    => array( 'session' => $session, 'kind' => 'product', 'id' => 1 ),
				'cart/offer' => array( 'session' => $session, 'product_id' => 1 ),
				'cart/items' => $body,
			) as $path => $payload ) {
				[ $status, $error ] = $w->call( $path, $payload );
				w3_check( 403 === $status && $error instanceof WP_Error, "{$label} en {$path}: 403." );
			}
			w3_check( array( array( 9, 0, 2 ) ) === W3Shop::lines() && 0 === W3Shop::$destroyed && $loads === W3Shop::$loads, "{$label}: su sesión y su carrito siguen intactos y no se cargó la tienda." );
			w3_check( 5 === W3Shop::$browsers['A']['owner'] && 'woocommerce_sessions de la clienta 5' === ( W3Shop::$browsers['A']['session']->data['fila'] ?? '' ), "{$label}: la fila de su sesión de tienda no se borró." );
		}
		w3_check( array() === $w->store, 'Nada se guardó sin nonce.' );
		// Con nonce válido el producto va a su carrito.
		$w->nonce = 'nonce-bueno';
		[ $status, $data ] = $w->add( $body );
		w3_check( 200 === $status && 'added' === $data['status'] && array( array( 1, 0, 1 ), array( 9, 0, 2 ) ) === W3Shop::lines() && 0 === W3Shop::$destroyed, 'Con nonce se suma a su carrito sin perder lo que tenía.' );
		// Sin cookie de sesión de WordPress (invitada) el nonce no se exige: la protegen Origin y la sesión de chat.
		$w->login_cookie = false;
		$w->nonce        = null;
		W3Shop::$browsers['B']['loaded'] = false;
		[ $status ] = $w->add( $w->accept( $session, 9, null, 1, 'B' ), 'B' );
		w3_check( 200 === $status && array( array( 9, 0, 1 ) ) === W3Shop::lines( 'B' ), 'Una invitada sigue pudiendo agregar sin nonce.' );
		// Sin nonce y sin cookie, la clienta no es reconocida: un nonce solo sirve a la sesión que lo pidió.
		// El hilo: el usuario solo sale de un nonce válido, nunca del cliente.
		$w->login_cookie = true;
		$w->nonce        = 'nonce-bueno';
		[ $status ] = $w->context_call( $session, 'product', 1 );
		$current    = $w->context->current( $sid );
		w3_check( 200 === $status && true === $current['customer_signed_in'] && 5 === $current['customer_id'], 'Con nonce el hilo sabe que hay una clienta con sesión y cuál.' );
		foreach ( array( 'customer_id', 'user_id', 'customer_signed_in' ) as $field ) {
			[ $status ] = $w->call( 'context', array( 'session' => $session, 'kind' => 'product', 'id' => 1, $field => 1 ) );
			w3_check( 400 === $status, "El cliente no puede declarar {$field}." );
		}
		$w->login_cookie = false;
		$w->nonce        = null;
		W3Shop::$request_user = 0;
		$w->context_call( $session, 'product', 1 );
		$current = $w->context->current( $sid );
		w3_check( false === $current['customer_signed_in'] && null === $current['customer_id'], 'Una invitada no hereda el usuario guardado antes.' );
		w3_rejects( fn() => $w->context->record( $sid, 'product', 1, -3 ), 'invalid_request', 'Un usuario inválido no se guarda.' );
	},

	'nombre de la cookie de clienta: LOGGED_IN_COOKIE o prefijo con COOKIEHASH' => static function ( W3World $w ): void {
		w3_check( 'miweb_auth' === WebCartController::login_cookie_name( 'miweb_auth', 'abc' ), 'Con LOGGED_IN_COOKIE se usa ese nombre.' );
		w3_check( 'wordpress_logged_in_abc' === WebCartController::login_cookie_name( null, 'abc' ), 'Sin la constante: prefijo y COOKIEHASH.' );
		w3_check( null === WebCartController::login_cookie_name( null, null ) && 'wordpress_logged_in_abc' === WebCartController::login_cookie_name( '', 'abc' ), 'Sin ninguno de los dos no hay nombre exacto.' );
		$_COOKIE = array( 'wordpress_logged_in_abc' => 'x' );
		w3_check( true === WebCartController::has_login_cookie( null, 'abc' ) && false === WebCartController::has_login_cookie( null, 'otro' ), 'La cookie se busca por su nombre exacto.' );
		$_COOKIE = array( 'miweb_auth' => 'x' );
		w3_check( true === WebCartController::has_login_cookie( 'miweb_auth', 'abc' ) && false === WebCartController::has_login_cookie( null, 'abc' ), 'Un LOGGED_IN_COOKIE personalizado también se reconoce.' );
		$_COOKIE = array( 'wordpress_logged_in_zzz' => 'x' );
		w3_check( true === WebCartController::has_login_cookie( null, null ), 'Sin COOKIEHASH se acepta cualquier cookie con el prefijo.' );
		$_COOKIE = array();
		w3_check( false === WebCartController::has_login_cookie( null, null ), 'Sin cookies no hay clienta.' );
	},

	'revisión: contexto de producto con borradores, privados, contraseña y nombres hostiles' => static function ( W3World $w ): void {
		$session = $w->open();
		foreach ( array( 'borrador' => 2, 'privado' => 12, 'contraseña' => 13, 'programado' => 14, 'oculto' => 10, 'variación' => 6 ) as $label => $id ) {
			[ $status ] = $w->context_call( $session, 'product', $id );
			w3_check( 404 === $status, "Un producto {$label} no es público." );
		}
		[ $status ] = $w->context_call( $session, 'category', 22 );
		w3_check( 404 === $status, 'Una etiqueta de producto no es una categoría.' );
		[ $status, $data ] = $w->context_call( $session, 'product', 15 );
		w3_check( 200 === $status && 1 === preg_match( '/^[\p{L}\p{N} ]+$/u', $data['context']['label'] ), 'Sin controles ni marcas bidireccionales: ' . json_encode( $data['context']['label'] ) );
		[ $status, $data ] = $w->context_call( $session, 'product', 4 );
		w3_check( 200 === $status && array( 'units' => 0, 'lines' => 0 ) === $data['cart'], 'Una ficha de producto variable es contexto válido.' );
		// Las cabeceras reenviadas no cambian la IP de los límites.
		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
		w3_check( '10.0.0.1' === WebCartController::server_ip(), 'Se usa la IP de la conexión, no la reenviada.' );
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
	},

	'CX09: aviso de ayuda sin sesión de chat, con hechos del servidor, cuerpo cerrado y límite por IP' => static function ( W3World $w ): void {
		$facts = array( 'units' => 2, 'threshold_cents' => 30000000, 'subtotal_cents' => 27000000, 'free_shipping_coupon' => false );
		$copy  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/nudge-free-shipping.md' );
		$rules = new NudgeRules( static fn( string $template, array $vars ): string => str_replace( '{{amount}}', $vars['amount'] ?? '', $copy ) );
		$on    = true;
		$nudge = new WebNudge( $rules, static function () use ( &$facts ): array {
			return $facts;
		}, static function () use ( &$on ): bool {
			return $on;
		} );
		$limited = new W3World( $w->prefix, array( 'nudge' => array( 3, 60 ), 'cartip' => array( 50, 60 ) ), $w->db->connection, $nudge );
		[ $status, $data ] = $limited->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( 200 === $status && true === $data['nudge']['show'] && 'free_shipping' === $data['nudge']['kind'] && str_contains( $data['nudge']['text'], '$30.000' ), 'Cerca del envío gratis: invitación con el monto exacto que sale del servidor: ' . json_encode( $data ) );
		w3_check( array( 'show', 'kind', 'text', 'action', 'dismiss' ) === array_keys( $data['nudge'] ), 'Solo la invitación, sin el motivo interno.' );
		$facts['subtotal_cents'] = 1000;
		[ , $data ] = $limited->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( array( 'show' => false ) === $data['nudge'], 'Lejos del umbral y sin permanencia: nada.' );
		[ , $data ] = $limited->call( 'nudge', array( 'page' => 'product', 'signal' => 'dwell' ) );
		w3_check( true === $data['nudge']['show'] && 'product_dwell' === $data['nudge']['kind'], 'Permanencia en la ficha: invitación sin cifras.' );
		[ $status ] = $limited->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( 429 === $status, 'La cuarta del minuto desde la misma IP se limita.' );
		$fresh = new W3World( $w->prefix, array( 'nudge' => array( 50, 60 ), 'cartip' => array( 500, 60 ) ), $w->db->connection, $nudge );
		$fresh->ip = '198.51.100.20';
		foreach ( array(
			array( 'page' => 'checkout', 'signal' => 'settled' ),
			array( 'page' => 'product', 'signal' => 'cart_return' ),
			array( 'page' => 'product', 'signal' => 'settled', 'units' => 9 ),
			array( 'page' => 'product', 'signal' => 'settled', 'session' => 'x' ),
			array( 'page' => 'product' ),
		) as $body ) {
			[ $status ] = $fresh->call( 'nudge', $body );
			w3_check( 400 === $status, 'Cuerpo fuera del contrato: ' . json_encode( $body ) . ' dio ' . $status );
		}
		$on = false;
		[ , $data ] = $fresh->call( 'nudge', array( 'page' => 'product', 'signal' => 'dwell' ) );
		w3_check( array( 'show' => false ) === $data['nudge'], 'Con el canal apagado no hay invitación.' );
		$on          = true;
		$fresh->origin = 'https://otro.test';
		[ $status ] = $fresh->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( 403 === $status, 'Origen ajeno: rechazado.' );
		$fresh->origin = 'https://tienda.test';
		$fresh->login_cookie = true;
		[ $status ] = $fresh->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( 403 === $status, 'Clienta con sesión de WordPress sin nonce: no se toca su tienda.' );
		$bare = new W3World( $w->prefix, array(), $w->db->connection );
		[ $status, $data ] = $bare->call( 'nudge', array( 'page' => 'product', 'signal' => 'settled' ) );
		w3_check( 200 === $status && array( 'show' => false ) === $data['nudge'], 'Sin servicio conectado no hay invitación.' );
		w3_check( 0 === $w->count( 'web_sessions' ), 'El aviso no abre sesiones de chat.' );
	},

	'contrato, descriptor y adaptador de la tienda' => static function ( W3World $w ): void {
		$module = dirname( __DIR__, 2 );
		$found  = RouteDescriptors::discover( $module, array(), true );
		w3_check( ! isset( $found['rejected']['web-cart.php'] ), 'El descriptor web-cart.php se acepta: ' . ( $found['rejected']['web-cart.php'] ?? '' ) );
		$ids = array( 'Web_context' => 'context', 'Web_cartOffer' => 'offer', 'Web_cartAdd' => 'add' );
		foreach ( $ids as $id => $method ) {
			$d = $found['accepted'][ $id ] ?? null;
			w3_check( null !== $d && 'public' === $d['access'] && '' === $d['capability'] && WebCartController::class === $d['guard'] && 200 === $d['status'] && 'POST' === $d['method'], "Descriptor público de {$id}." );
			w3_check( null !== $d['handler'] && WebCartController::class === $d['handler']['class'] && $method === $d['handler']['method'], "Manejador de {$id}." );
			w3_check( ! isset( $d['body']['cart_id'] ) && ! isset( $d['body']['customer_id'] ) && ! isset( $d['body']['session_id'] ), "{$id} no admite identificadores de carrito ni de sesión de tienda." );
		}
		w3_check( 5 === $found['accepted']['Web_cartOffer']['body']['quantity']['max'] && 36 === $found['accepted']['Web_cartAdd']['body']['key']['min'], 'El contrato limita cantidad y exige UUID.' );
		w3_check( array( 'product', 'category' ) === $found['accepted']['Web_context']['body']['kind']['values'], 'Solo producto o categoría.' );
		w3_check( 5 === count( array_filter( array_keys( $w->routes ), static fn( string $k ): bool => str_contains( $k, '/web/' ) ) ), 'Con el resolvedor del módulo se registran estas cinco rutas web (las de WEB01 quedan fuera del resolvedor de la prueba).' );
		$contract = (string) file_get_contents( dirname( $module, 2 ) . '/docs/chat-bsc/contratos/WEB03.yaml' );
		foreach ( array_keys( $ids ) as $id ) {
			w3_check( 1 === preg_match( '/^\s+operationId: ' . $id . '\r?$/m', $contract ), "El contrato declara {$id}." );
		}
		w3_check( 1 === preg_match( '/^openapi: 3\.1\.0\r?$/m', $contract ), 'El contrato es OpenAPI 3.1.' );
		w3_check( 5 === preg_match_all( '/^\s+x-descriptor: plugins\/bsc-chat\/routes\/web-cart\.php\r?$/m', $contract ), 'Cada operación apunta al descriptor.' );
		w3_check( 5 === preg_match_all( '/^\s+security: \[\]\r?$/m', $contract ), 'Las cinco se declaran sin sesión de WordPress.' );
		w3_check( array( 'product', 'category', 'home', 'other' ) === $found['accepted']['Web_nudge']['body']['page']['values'] && array( 'settled', 'dwell' ) === $found['accepted']['Web_nudge']['body']['signal']['values'] && 1 === preg_match( '/^\s+operationId: Web_nudge\r?$/m', $contract ), 'CX09: el aviso solo admite página y señal cerradas y consta en el contrato.' );
		foreach ( array( 'sk-', 'secret', 'wpdb', 'password', 'wc_session', 'cart_id', 'customer_id' ) as $leak ) {
			w3_check( ! str_contains( strtolower( $contract ), $leak ), "El contrato no menciona {$leak}." );
		}
		// El adaptador de la tienda.
		$store = new WooSessionCart( new WooCheckout() );
		W3Shop::reset();
		w3_check( 'cliente-A' === $store->session_key() && W3Shop::$loads >= 1, 'La clave de sesión sale de la tienda, tras cargar el carrito.' );
		w3_check( array( 'label' => 'Crema Hidratante' ) === $store->product_page( 1 ) && null === $store->product_page( 2 ) && null === $store->product_page( 10 ) && null === $store->product_page( 999 ) && null === $store->product_page( 6 ), 'Producto público: solo la etiqueta; borrador, oculto, inexistente o variación no.' );
		w3_check( array( 'label' => 'Hidratantes' ) === $store->category_page( 20 ) && null === $store->category_page( 21 ) && null === $store->category_page( 1 ), 'Categoría de producto: solo de su taxonomía.' );
		W3Shop::reset();
		W3Shop::$broken = true;
		try {
			$store->lines();
			w3_check( false, 'Sin carrito de la tienda debe fallar.' );
		} catch ( RuntimeException $error ) {
			w3_check( 'store_unavailable' === $error->getMessage(), 'Sin carrito de la tienda falla cerrado.' );
		}
	},
);

// ------------------------------------------------------------------ ejecución
$exit     = 0;
$prefix   = 'w3' . bin2hex( random_bytes( 4 ) ) . '_';
$setup    = w3_connect();
$setup_db = new W3Db( $setup, $prefix );
try {
	w3_check( '0' === $setup_db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'Prefijo ocupado.' );
	w3_create_tables( $setup_db );

	// Casos en orden directo e invertido: sin residuos ni dependencia del orden.
	foreach ( array( $cases, array_reverse( $cases, true ) ) as $list ) {
		foreach ( $list as $label => $case ) {
			$world = new W3World( $prefix );
			$world->clean();
			try {
				$case( $world );
			} catch ( Throwable $error ) {
				throw new RuntimeException( '[' . $label . '] ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ')' );
			}
			$world->db->connection->close();
		}
	}
	w3_check( 0 === (int) $setup_db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_web_outbox`" ), 'El flujo del carrito no escribe en la bandeja de respuestas.' );

	echo "WEB03 OK: contexto de página, oferta firmada, agregado confirmado e idempotente al carrito de la sesión de tienda.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'WEB03: ' . $error->getMessage() . ( $error instanceof RuntimeException ? '' : ' [' . get_class( $error ) . ' ' . basename( $error->getFile() ) . ':' . $error->getLine() . ']' ) . "\n" );
	$exit = 1;
} finally {
	w3_drop_prefix( $setup, $prefix );
	$setup->close();
}
exit( $exit );
