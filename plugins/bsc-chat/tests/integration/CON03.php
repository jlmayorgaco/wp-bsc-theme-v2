<?php
/**
 * Venta conectada (CON03): canje de enlaces contra MySQL desechable, página pública, ruta y cableado del módulo.
 *
 * Datos sintéticos, sin red. El registro de canje y la página se prueban de extremo a extremo con la base real: el enlace
 * compartido se revisa, se acepta, se aplica una sola vez al carrito de una sola sesión y el reclamo huérfano lo recupera
 * solo quien lo tenía. La paridad con el chat apagado y el inventario del pedido reutilizado se prueban en el sitio con
 * `tests/order-stock-reuse.php` (ver la evidencia).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\RedeemCart;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Http\CartPage;
use BSC\Chat\Infrastructure\Db\RedeemLinks;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\RedeemLinks as RedeemLinksPort;
use BSC\Chat\Ports\StoreCart;
use BSC\Chat\Storefront\CartRoute;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

/** Escapa como WordPress para la vista. @param string $text Texto. */
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
/** @param string $text Texto. */
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
/** @param string $text Texto. */
function esc_url( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
/** @param string $text Texto. @param string $domain Dominio. */
function esc_html__( string $text, string $domain = '' ): string {
	return esc_html( $text );
}
/** @param string $text Texto. @param string $domain Dominio. */
function __( string $text, string $domain = '' ): string {
	return $text;
}

/** Conexión real con la forma de wpdb que usan los almacenes. */
class Con03Connection {
	public string $last_error = '';

	/** @param mysqli $connection Conexión. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( Con03Connection::class, 'wpdb' );

/** Reloj mutable. */
final class Con03Clock implements Clock {
	public DateTimeImmutable $time;

	public function __construct() {
		$this->time = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}
}

/** Catálogo con precios y disponibilidad editables. */
final class Con03Catalog implements Catalog {
	/** @var array<int,int> */
	public array $price = array( 1 => 8900000, 2 => 2500000 );
	/** @var array<int,bool> */
	public array $available = array( 1 => true, 2 => true );

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( ! isset( $this->price[ $product_id ] ) ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'bodega', $this->available[ $product_id ], new Money( $this->price[ $product_id ], 'COP' ), 'Producto ' . $product_id, 'https://example.test/p/' . $product_id );
	}
}

/** Carrito de tienda por sesión. */
final class Con03Store implements StoreCart {
	public string $session = 'sesion-A';
	/** @var array<string,array<int,int>> */
	public array $carts = array();
	/** @var array<string,array<string,bool>> */
	public array $marks = array();
	/** @var array<string,array<string,mixed>> */
	public array $pending = array();
	public int $adds = 0;

	public function session_key(): string {
		return $this->session;
	}

	public function lines(): array {
		$out = array();
		foreach ( $this->carts[ $this->session ] ?? array() as $product => $quantity ) {
			$out[] = array( 'product_id' => $product, 'variation_id' => null, 'variant_key' => null, 'quantity' => $quantity, 'label' => 'Producto ' . $product );
		}
		return $out;
	}

	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return $quantity <= 5;
	}

	public function snapshot(): mixed {
		return array( $this->carts, $this->marks, $this->pending );
	}

	public function restore( mixed $snapshot ): void {
		list( $this->carts, $this->marks, $this->pending ) = $snapshot;
	}

	public function begin( string $link_id, mixed $baseline ): void {
		$this->pending[ $this->session ][ $link_id ] = $baseline;
	}

	public function pending( string $link_id ): mixed {
		return $this->pending[ $this->session ][ $link_id ] ?? null;
	}

	public function add( ProductOffer $offer, int $quantity ): void {
		++$this->adds;
		$this->carts[ $this->session ][ $offer->product_id ] = ( $this->carts[ $this->session ][ $offer->product_id ] ?? 0 ) + $quantity;
	}

	public function mark_applied( string $link_id ): void {
		$this->marks[ $this->session ][ $link_id ] = true;
		unset( $this->pending[ $this->session ][ $link_id ] );
	}

	public function applied( string $link_id ): bool {
		return ! empty( $this->marks[ $this->session ][ $link_id ] );
	}
}

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function con03_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CON03: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function con03_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

// --------------------------------------------------------------------------------------------- sin base de datos

$root = dirname( __DIR__, 2 );

// La migración 017 la acepta el descubridor del esquema y define solo la tabla del canje.
$known = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/004_preferences.php' ) + ( require $root . '/migrations/005_restock.php' );
$found = Schema::discover_migrations( $root, $known );
con03_check( ! isset( $found['rejected']['017_redeem.php'] ), 'la migración 017 es aceptada: ' . ( $found['rejected']['017_redeem.php'] ?? '' ) );
con03_check( isset( $found['templates']['redeem'] ), 'la migración define redeem' );
foreach ( array( 'redeem_session', 'claimed_at', 'claim_nonce' ) as $column ) {
	con03_check( str_contains( $found['templates']['redeem'], $column ), 'la tabla tiene ' . $column );
}

// El apagado es la norma: sin la bandera y con el módulo en modo apagado nada del enlace de compra se conecta.
$module = new ReflectionClass( 'BSC\\Chat\\Module' );
$method = $module->getMethod( 'checkout_link_on' );
$method->setAccessible( true );
con03_check( false === $method->invoke( null ), 'con el módulo apagado el enlace de compra está apagado' );
$source = (string) file_get_contents( $root . '/src/Module.php' );
con03_check( 1 === preg_match( '/function sales_turn\(.*?\{\s*\$none = array\(.*?\);\s*if \( ! self::checkout_link_on\(\) \) \{\s*return \$none;/s', $source ), 'sin el interruptor la venta del turno no se construye' );
con03_check( 1 === preg_match( '/function connect_checkout\(\): void \{\s*if \( ! function_exists\( \'add_action\' \) \|\| ! self::checkout_link_on\(\) \) \{\s*return;/s', $source ), 'sin el interruptor no se registran ni la ruta ni los ganchos del pedido' );
con03_check( 1 === preg_match( '/if \( self::checkout_link_on\(\) \) \{\s*self::bind_order\(\)->recover_stale\(\);/s', $source ), 'recover_stale solo corre con el interruptor encendido y cuelga de periodic()' );
con03_check( str_contains( $source, 'WebCartController::class === $class && self::web_on()' ), 'resolve() construye WebCartController con el canal web encendido' );
con03_check( str_contains( $source, '->register( self::bind_order() )' ), 'WooOrders::register() recibe BindOrder' );
con03_check( str_contains( $source, 'self::resolve_link()->for_delivery( $context )' ), 'la entrega revela el enlace con ResolveLink' );

// ProcessTurn: la venta va después de la salida a una asesora y antes de la clasificación, con `Clock` en el cierre.
$turn = (string) file_get_contents( $root . '/src/Application/Assistant/ProcessTurn.php' );
$escape_at = (int) strpos( $turn, '$done = $this->escape(' );
$sell_at   = (int) strpos( $turn, '$done = $this->sell(' );
$route_at  = (int) strpos( $turn, '$context = $this->context->build( $text );' );
con03_check( $escape_at > 0 && $sell_at > $escape_at && $route_at > $sell_at, 'ConfirmSelection y AssistCheckout se llaman después de EscapeHatch y antes de clasificar' );
con03_check( 1 === preg_match( '/new ConfirmSelection\(\s*\$carts,\s*new BscCatalog\(\),\s*self::chat\(\),\s*self::clock\(\)/s', $source ), 'ConfirmSelection recibe Clock' );
con03_check( 1 === preg_match( '/new AssistCheckout\(\s*\$pick,\s*self::quote_cart\(\),\s*self::chat\(\),\s*self::work\(\),\s*self::copy\(\),\s*self::clock\(\)/s', $source ), 'AssistCheckout recibe Clock' );
con03_check( str_contains( $turn, "'not_applicable':\n\t\t\t\treturn null;" ), 'un turno que no es de la venta sigue su flujo normal' );

// La ruta pública solo reconoce `<tienda>/bsc-compra/<token>`.
$token  = bin2hex( random_bytes( 32 ) );
$route  = new CartRoute( static fn(): CartPage => throw new LogicException( 'no debe construirse' ), 'https://example.test/theme/customer.css' );
con03_check( '' === $route->token( '/bsc-compra' ) && '' === $route->token( '/bsc-compra/' ), 'la ruta del formulario no lleva secreto' );
con03_check( $token === $route->token( '/bsc-compra/' . $token ) && $token === $route->token( '/bsc-compra/' . $token . '/' ), 'la ruta del enlace lleva el secreto' );
foreach ( array( '/', '/shop/', '/bsc-compra-x/' . $token, '/otra/bsc-compra/' . $token, '/bsc-compra/' . $token . '/mas', '/bsc-compra/' . str_repeat( 'a', 129 ) ) as $other ) {
	con03_check( null === $route->token( $other ), 'ruta ajena ignorada: ' . $other );
}
con03_check( null === $route->respond( 'GET', '/shop/', array(), array() ), 'una ruta ajena no se responde' );
con03_check( 405 === $route->respond( 'DELETE', '/bsc-compra/' . $token, array(), array() )['status'], 'un método ajeno recibe 405' );
con03_check( 404 === $route->respond( 'POST', '/bsc-compra/' . $token, array( 'token' => $token ), array() )['status'], 'el secreto del POST no viaja en la ruta' );
$nested = new CartRoute( static fn(): CartPage => throw new LogicException( 'x' ), 'https://example.test/c.css', '/tienda/' );
con03_check( $token === $nested->token( '/tienda/bsc-compra/' . $token ) && null === $nested->token( '/bsc-compra/' . $token ), 'la ruta respeta el subdirectorio de la tienda' );
con03_check( 503 === $route->respond( 'GET', '/bsc-compra/' . $token, array(), array() )['status'], 'si la página no se puede construir responde 503 sin detalles' );

// --------------------------------------------------------------------------------------------- con base de datos

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "CON03 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connect = static function () use ( $user, $pass, $name, $port ): mysqli {
	$c = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $c instanceof mysqli ) {
		fwrite( STDERR, "CON03 no pudo conectar.\n" );
		exit( 1 );
	}
	return $c;
};
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Con03Connection( $connect(), $prefix );
$db2    = new Con03Connection( $connect(), $prefix );
$tables = array( 'identities', 'threads', 'carts', 'lines', 'links', 'redeem' );
$exit   = 0;
$p      = $prefix . 'bsc_chat_';

try {
	$ddl = ( require $root . '/migrations/001_tables.php' ) + array( 'redeem' => $found['templates']['redeem'] );
	foreach ( $tables as $table ) {
		con03_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
	}
	$describe = static fn( int $product, ?int $variation, ?string $key ): array => array(
		'label' => 'Producto ' . $product,
		'url'   => 'https://example.test/p/' . $product,
	);
	$clock    = new Con03Clock();
	$links    = new RedeemLinks( $db, new UnitOfWork( $db ), $describe );

	/**
	 * Mundo sintético: hilo, cotización con dos líneas y un enlace compartido.
	 *
	 * @param array<string,mixed> $set Cambios: `state`, `cart_state`, `link_version`, `expires` (minutos).
	 * @return array{token:string,link:string,cart:string,thread:string}
	 */
	$world = static function ( array $set = array() ) use ( $db, $p ): array {
		$identity = con03_uuid();
		$thread   = con03_uuid();
		$cart     = con03_uuid();
		$link     = con03_uuid();
		$token    = bin2hex( random_bytes( 32 ) );
		$key      = bin2hex( random_bytes( 16 ) );
		con03_check( 1 === $db->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES ('{$identity}','web',UNHEX('{$key}'),UNHEX(SHA2('s{$identity}',256)),'x',UTC_TIMESTAMP(6))" ), 'identidad: ' . $db->last_error );
		con03_check( 1 === $db->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,last_activity_at) VALUES ('{$thread}','{$identity}',1,'human',UTC_TIMESTAMP(6))" ), 'hilo: ' . $db->last_error );
		$cart_state = $set['cart_state'] ?? 'quoted';
		con03_check( 1 === $db->query( "INSERT INTO `{$p}carts` (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$cart}','{$thread}','{$thread}',2,'{$cart_state}','COP',11400000,UNHEX(SHA2('q{$cart}',256)),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" ), 'cotización: ' . $db->last_error );
		con03_check( 1 === $db->query( "INSERT INTO `{$p}lines` (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$cart}',0,1,NULL,NULL,1,8900000,8900000)" ), 'línea 1: ' . $db->last_error );
		con03_check( 1 === $db->query( "INSERT INTO `{$p}lines` (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$cart}',1,2,NULL,NULL,1,2500000,2500000)" ), 'línea 2: ' . $db->last_error );
		$state   = $set['state'] ?? 'shared';
		$version = $set['link_version'] ?? 2;
		$minutes = $set['expires'] ?? 15;
		con03_check( 1 === $db->query( "INSERT INTO `{$p}links` (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at) VALUES ('{$link}','{$thread}','{$cart}',{$version},'checkout',UNHEX(SHA2('{$token}',256)),'{$state}',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL {$minutes} MINUTE))" ), 'enlace: ' . $db->last_error );
		return array(
			'token'  => $token,
			'link'   => $link,
			'cart'   => $cart,
			'thread' => $thread,
		);
	};
	$state = static fn( string $link ): string => (string) $db->get_var( "SELECT state FROM `{$p}links` WHERE id='{$link}'" );
	$me    = static fn( string $session ): string => hash( 'sha256', 'bsc-chat-session|' . $session );

	// --- find: solo un enlace vigente de una cotización vigente y de la misma versión.
	$w = $world();
	$f = $links->find( $w['token'] );
	con03_check( null !== $f && $w['link'] === $f->id && 2 === count( $f->cart->lines ) && 'shared' === $f->state && null === $f->claimed_by, 'find devuelve el enlace compartido con sus dos líneas' );
	con03_check( 8900000 === $f->cart->lines[0]->offer->price->cents && 'Producto 1' === $f->cart->lines[0]->offer->label, 'find conserva precio y etiqueta de la cotización' );
	con03_check( null === $links->find( bin2hex( random_bytes( 32 ) ) ) && null === $links->find( 'x' ), 'un secreto desconocido o mal formado no encuentra nada' );
	con03_check( null === $links->find( $world( array( 'link_version' => 1 ) )['token'] ), 'una versión de cotización distinta no se canjea' );
	con03_check( null === $links->find( $world( array( 'cart_state' => 'cancelled' ) )['token'] ), 'una cotización cancelada no se canjea' );
	con03_check( null === $links->find( $world( array( 'state' => 'invalid' ) )['token'] ), 'un enlace invalidado no se canjea' );

	// --- claim: gana uno, la misma sesión repite, otra pierde; el reclamo huérfano solo lo recupera su dueña.
	$w = $world();
	$a = $me( 'sesion-A' );
	$b = $me( 'sesion-B' );
	con03_check( RedeemLinksPort::WON === $links->claim( $w['link'], $a, $clock->now() ) && 'claimed' === $state( $w['link'] ), 'el primer reclamo gana' );
	con03_check( RedeemLinksPort::SAME === $links->claim( $w['link'], $a, $clock->now() ), 'la misma sesión, de inmediato, es el mismo reclamo' );
	con03_check( RedeemLinksPort::LOST === $links->claim( $w['link'], $b, $clock->now() ), 'otra sesión pierde' );
	$seen = $links->find( $w['token'] );
	con03_check( 'claimed' === $seen?->state && $a === $seen->claimed_by, 'find muestra quién reclamó' );
	$late    = $clock->now()->modify( '+61 seconds' );
	$second  = new RedeemLinks( $db2, new UnitOfWork( $db2 ), $describe );
	con03_check( RedeemLinksPort::LOST === $second->claim( $w['link'], $b, $late ), 'otra sesión no recupera un reclamo vencido' );
	con03_check( RedeemLinksPort::WON === $second->claim( $w['link'], $a, $late ), 'la misma sesión recupera el reclamo vencido (60 s)' );
	// R1: el proceso lento que perdió el reclamo no puede cerrarlo ni liberarlo.
	$links->release( $w['link'], $a );
	con03_check( 'claimed' === $state( $w['link'] ), 'el dueño anterior no libera el reclamo recuperado' );
	$links->complete( $w['link'], $a, $late );
	con03_check( 'claimed' === $state( $w['link'] ), 'el dueño anterior no cierra el reclamo recuperado' );
	$second->complete( $w['link'], $a, $late );
	con03_check( 'applied' === $state( $w['link'] ), 'quien lo recuperó lo cierra' );
	con03_check( RedeemLinksPort::LOST === $second->claim( $w['link'], $a, $late ), 'un enlace aplicado no se reclama otra vez' );
	$again = $links->find( $w['token'] );
	con03_check( 'applied' === $again?->state && $a === $again->claimed_by, 'find muestra el enlace aplicado y su sesión' );

	// --- release: solo quien reclamó lo devuelve a compartido, y queda reclamable.
	$w = $world();
	$links->claim( $w['link'], $a, $clock->now() );
	$other = new RedeemLinks( $db2, new UnitOfWork( $db2 ), $describe );
	$other->release( $w['link'], $a );
	con03_check( 'claimed' === $state( $w['link'] ), 'una instancia sin el reclamo no lo libera' );
	$links->release( $w['link'], $b );
	con03_check( 'claimed' === $state( $w['link'] ), 'otra sesión no libera el reclamo' );
	$links->release( $w['link'], $a );
	con03_check( 'shared' === $state( $w['link'] ) && '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}redeem` WHERE link_id='{$w['link']}'" ), 'quien reclamó lo libera y borra su fila (' . $state( $w['link'] ) . '/' . $db->get_var( "SELECT COUNT(*) FROM `{$p}redeem` WHERE link_id='{$w['link']}'" ) . ')' );
	con03_check( RedeemLinksPort::WON === $other->claim( $w['link'], $b, $clock->now() ), 'tras liberar, otra sesión puede reclamarlo' );

	// --- vencido: no se reclama.
	$w = $world( array( 'expires' => -1 ) );
	con03_check( RedeemLinksPort::LOST === $links->claim( $w['link'], $a, $clock->now() ), 'un enlace vencido no se reclama' );

	// --- carrera: dos conexiones, un solo ganador.
	$w   = $world();
	$one = new RedeemLinks( $db, new UnitOfWork( $db ), $describe );
	$two = new RedeemLinks( $db2, new UnitOfWork( $db2 ), $describe );
	$won = array_count_values( array( $one->claim( $w['link'], $a, $clock->now() ), $two->claim( $w['link'], $b, $clock->now() ) ) );
	con03_check( 1 === ( $won['won'] ?? 0 ) && 1 === ( $won['lost'] ?? 0 ), 'dos sesiones sobre el mismo enlace: un ganador y un perdedor' );

	// --- página pública de extremo a extremo con la base real.
	$secret   = str_repeat( 's', 32 );
	$catalog  = new Con03Catalog();
	$store    = new Con03Store();
	$page     = new CartPage(
		new RedeemCart( $links, $store, $catalog, $clock ),
		static fn(): bool => true,
		$store,
		static fn( string $session ): bool => true,
		$secret,
		'https://example.test/bsc-compra/',
		'https://example.test/checkout/',
		$root . '/views/cart-review.php'
	);
	$route    = new CartRoute( static fn(): CartPage => $page, 'https://example.test/theme/customer.css' );
	$w        = $world();
	$url      = '/bsc-compra/' . $w['token'];
	$challenge = hash_hmac( 'sha256', 'bsc-chat-cart|' . $store->session_key(), $secret );

	$view = $route->respond( 'GET', $url, array(), array() );
	con03_check( 200 === $view['status'] && str_contains( $view['body'], 'Producto 1' ) && str_contains( $view['body'], 'Producto 2' ) && str_contains( $view['body'], '$89.000' ), 'la clienta ve los dos productos y el precio cotizado' );
	con03_check( str_contains( $view['body'], '<link rel="stylesheet" href="https://example.test/theme/customer.css">' ) && ! str_contains( $view['body'], '<style' ) && ! str_contains( $view['body'], '<script' ), 'la página usa solo customer.css, sin estilos ni scripts en línea' );
	con03_check( str_contains( $view['headers']['Content-Security-Policy'] ?? '', "style-src 'self'" ) && str_contains( $view['headers']['Cache-Control'] ?? '', 'no-store' ) && 'no-referrer' === ( $view['headers']['Referrer-Policy'] ?? '' ), 'cabeceras: sin caché, sin referer y CSP' );
	con03_check( 'shared' === $state( $w['link'] ) && 0 === $store->adds && array() === $store->carts, 'mirar el enlace no reclama ni toca el carrito' );
	preg_match( '/name="seen" value="([a-f0-9]{64})"/', $view['body'], $seen_field );
	con03_check( isset( $seen_field[1] ), 'la revisión trae la huella de lo mostrado' );
	$post = array(
		'token' => $w['token'],
		'csrf'  => $challenge,
		'seen'  => $seen_field[1],
	);

	$bad = $route->respond( 'POST', '/bsc-compra/', array_merge( $post, array( 'csrf' => str_repeat( '0', 64 ) ) ), array() );
	con03_check( 403 === $bad['status'] && 0 === $store->adds, 'sin el desafío de sesión no se aplica nada' );
	$cross = $route->respond( 'POST', '/bsc-compra/', $post, array( 'sec-fetch-site' => 'cross-site' ) );
	con03_check( 403 === $cross['status'] && 0 === $store->adds, 'un envío desde otro sitio no se aplica' );
	$stale = $route->respond( 'POST', '/bsc-compra/', array_merge( $post, array( 'seen' => str_repeat( '0', 64 ) ) ), array() );
	con03_check( 200 === $stale['status'] && 0 === $store->adds && 'shared' === $state( $w['link'] ), 'lo aceptado distinto de lo vigente devuelve la revisión y no aplica' );

	$ok = $route->respond( 'POST', '/bsc-compra/', $post, array( 'origin' => 'https://example.test' ) );
	con03_check( 303 === $ok['status'] && 'https://example.test/checkout/' === ( $ok['headers']['Location'] ?? '' ) && '' === $ok['body'], 'aceptar redirige al checkout con una URL limpia' );
	con03_check( 2 === $store->adds && array( 1 => 1, 2 => 1 ) === $store->carts['sesion-A'] && 'applied' === $state( $w['link'] ), 'el carrito de la sesión queda con los productos correctos y el enlace aplicado' );
	$repeat = $route->respond( 'POST', '/bsc-compra/', $post, array() );
	con03_check( 303 === $repeat['status'] && 2 === $store->adds, 'repetir el envío (doble clic) no suma otra vez' );
	$reload = $route->respond( 'GET', $url, array(), array() );
	con03_check( 200 === $reload['status'] && str_contains( $reload['body'], 'ya está en tu carrito' ), 'recargar el enlace muestra que ya está en el carrito' );

	// Otra sesión de tienda recibe lo mismo que ante un enlace inexistente.
	$store->session = 'sesion-B';
	$intruder = $route->respond( 'GET', $url, array(), array() );
	$missing  = $route->respond( 'GET', '/bsc-compra/' . bin2hex( random_bytes( 32 ) ), array(), array() );
	con03_check( 404 === $intruder['status'] && $intruder['body'] === $missing['body'], 'otra sesión no distingue un enlace usado de uno inexistente' );
	con03_check( array() === ( $store->carts['sesion-B'] ?? array() ), 'la sesión ajena no recibe productos' );
	$store->session = 'sesion-A';

	// Camino adverso: un cambio de precio entre la revisión y la aceptación pide aceptar de nuevo.
	$w2   = $world();
	$view = $route->respond( 'GET', '/bsc-compra/' . $w2['token'], array(), array() );
	preg_match( '/name="seen" value="([a-f0-9]{64})"/', (string) $view['body'], $seen_field );
	$catalog->price[1] = 9500000;
	$changed = $route->respond( 'POST', '/bsc-compra/', array( 'token' => $w2['token'], 'csrf' => $challenge, 'seen' => $seen_field[1], 'mode' => 'merge' ), array() );
	con03_check( 200 === $changed['status'] && str_contains( $changed['body'], 'Algo cambió' ) && 'shared' === $state( $w2['link'] ), 'si el precio cambia el enlace sigue sin consumirse' );
	$catalog->price[1] = 8900000;
	$catalog->available[2] = false;
	$view = $route->respond( 'GET', '/bsc-compra/' . $w2['token'], array(), array() );
	con03_check( str_contains( $view['body'], 'ya no está disponible' ) && ! str_contains( $view['body'], 'Agregar a mi carrito' ), 'sin existencias no se ofrece agregar' );

	echo "CON03 OK: migración, ruta, página, canje, reclamo huérfano, carrera y cableado.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CON03 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	foreach ( $tables as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$p}{$table}`" );
	}
	$db->connection->close();
	$db2->connection->close();
}
exit( $exit );
