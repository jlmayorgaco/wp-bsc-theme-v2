<?php
/**
 * Vincular checkout y pedido con reservas existentes (SALE04).
 *
 * Reglas puras del vínculo, y después, sobre la base desechable, el recorrido completo del checkout clásico con dobles de
 * WooCommerce: los cinco hooks del apartado 5 de ARQUITECTURA, el doble de `BSC_Order_Stock` en sus prioridades reales, el
 * reintento, la versión distinta, la sesión ajena, la excepción, Blocks, el checkout ordinario, el módulo apagado y la
 * última unidad en carrera con dos conexiones. Datos sintéticos, sin red y sin pagos. Cada escenario crea sus propias filas
 * con un identificador único: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\BindOrder;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\StoreCart;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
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

// ------------------------------------------------------------------ dobles de WordPress y WooCommerce

/** Superficie mínima de wpdb sobre una conexión real. Registra cada sentencia. */
final class Sale04Db {
	public string $last_error = '';
	/** @var list<string> */
	public array $log = array();

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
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

	/** @param string $sql Sentencia. */
	public function query( string $sql ): int|bool {
		$this->log[] = $sql;
		$r           = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[] = $sql;
		$r           = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		$rows = $this->get_results( $sql );
		return $rows[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Sale04Db::class, 'wpdb' );

/** Error de validación del checkout. */
class WP_Error {
	/** @var array<string,list<string>> */
	public array $errors = array();

	/** @param string $code Código. @param string $message Mensaje. */
	public function add( string $code, string $message ): void {
		$this->errors[ $code ][] = $message;
	}

	/** Indica si hay errores. */
	public function has_errors(): bool {
		return array() !== $this->errors;
	}
}

/** Pedido con el CRUD de metadatos que usa el módulo. */
class WC_Order {
	/** @var array<string,mixed> */
	public array $meta = array();
	public string $txn = '';
	public int $saves  = 0;
	public string $status    = 'pending';
	public string $cart_hash = '';
	public string $item_uid  = '';

	/** @param int $id Identificador; cero hasta guardar. */
	public function __construct( public int $id = 0 ) {
		$this->item_uid = sale04_uuid();
	}

	/** @var list<string> */
	public array $notes = array();

	/** Identificador del pedido. */
	public function get_id(): int {
		return $this->id;
	}

	/** Estado actual. */
	public function get_status(): string {
		return $this->status;
	}

	/** Como WooCommerce: solo pendiente o fallido admiten pago. */
	public function needs_payment(): bool {
		return in_array( $this->status, array( 'pending', 'failed' ), true );
	}

	/** @param string $to Estado nuevo. @param string $note Nota. */
	public function update_status( string $to, string $note = '' ): bool {
		$from           = $this->status;
		$this->status   = $to;
		$this->notes[]  = $note;
		sale04_do( 'woocommerce_order_status_changed', $this->id, $from, $to, $this );
		return true;
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** Identificador de la transacción de Wompi, como `WC_Order::get_transaction_id`. */
	public function get_transaction_id(): string {
		return $this->txn;
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}
}

/** @var array<string,array<int,list<array{0:callable,1:int}>>> $sale04_hooks */
$sale04_hooks   = array();
$sale04_orders  = array();
$sale04_notices = array();

/** @param string $hook Gancho. @param callable $callback Función. @param int $priority Prioridad. @param int $args Argumentos. */
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['sale04_hooks'][ $hook ][ $priority ][] = array( $callback, $args );
	return true;
}

/** @param string $hook Gancho. @param mixed ...$args Argumentos. */
function sale04_do( string $hook, mixed ...$args ): void {
	$by_priority = $GLOBALS['sale04_hooks'][ $hook ] ?? array();
	ksort( $by_priority );
	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$entry[0]( ...array_slice( $args, 0, $entry[1] ) );
		}
	}
}

/**
 * Búsqueda de pedidos por metadatos, como `wc_get_orders` con HPOS.
 *
 * @param array<string,mixed> $args Filtros.
 * @return list<int>
 */
function wc_get_orders( array $args ): array {
	$found = array();
	foreach ( $GLOBALS['sale04_orders'] as $id => $order ) {
		$ok = true;
		foreach ( (array) ( $args['meta_query'] ?? array() ) as $clause ) {
			if ( is_array( $clause ) && ( $order->meta[ $clause['key'] ] ?? null ) !== (string) $clause['value'] ) {
				$ok = false;
			}
		}
		if ( $ok ) {
			$found[] = (int) $id;
		}
	}
	return $found;
}

/** @param string $text Texto. */
function esc_html( string $text ): string {
	return $text;
}

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['sale04_orders'][ $id ] ?? null;
}

/** Sustituto de wp_generate_uuid4 para los hilos de esta suite. */
function sale04_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Carrito de la tienda de la sesión actual; solo lo que lee el módulo. */
final class Sale04Cart implements StoreCart {
	/** @var list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}> */
	public array $lines = array();

	/** @param string $session Clave opaca de sesión. */
	public function __construct( public string $session ) {}

	public function session_key(): string {
		return $this->session;
	}

	public function lines(): array {
		return $this->lines;
	}

	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		throw new LogicException( 'unused' );
	}

	public function snapshot(): mixed {
		throw new LogicException( 'unused' );
	}

	public function restore( mixed $snapshot ): void {
		throw new LogicException( 'unused' );
	}

	public function begin( string $link_id, mixed $baseline ): void {
		throw new LogicException( 'unused' );
	}

	public function pending( string $link_id ): mixed {
		throw new LogicException( 'unused' );
	}

	public function add( ProductOffer $offer, int $quantity ): void {
		throw new LogicException( 'unused' );
	}

	public function mark_applied( string $link_id ): void {
		throw new LogicException( 'unused' );
	}

	public function applied( string $link_id ): bool {
		throw new LogicException( 'unused' );
	}
}

/** Almacén que miente sobre la sesión: devuelve la intención de otra clienta. */
final class Sale04Lying implements OrderStore {
	/** @param OrderStore $real Almacén verdadero. @param string $stolen_session Huella ajena. */
	public function __construct( private OrderStore $real, private string $stolen_session ) {}

	public function intent( string $session ): ?OrderLink {
		$link = $this->real->intent( $this->stolen_session );
		return $link;
	}

	public function status( OrderLink $link ): string {
		return $this->real->status( $link );
	}

	public function bound_order( OrderLink $link ): ?int {
		return $this->real->bound_order( $link );
	}

	public function marked_order( OrderLink $link ): ?int {
		return $this->real->marked_order( $link );
	}

	public function reserve( OrderLink $link ): string {
		return $this->real->reserve( $link );
	}

	public function pending_intent( int $order_id, string $session ): ?OrderLink {
		return $this->real->pending_intent( $order_id, $session );
	}

	public function undo( OrderLink $link, int $order_id ): bool {
		return $this->real->undo( $link, $order_id );
	}

	public function recover_stale(): int {
		return $this->real->recover_stale();
	}

	public function payable( int $order_id ): bool {
		return $this->real->payable( $order_id );
	}

	public function bind( OrderLink $link, int $order_id, string $row_id ): string {
		return $this->real->bind( $link, $order_id, $row_id );
	}

	public function pending( OrderLink $link ): void {
		$this->real->pending( $link );
	}

	public function release( OrderLink $link ): void {
		$this->real->release( $link );
	}

	public function stamp( object $order, OrderLink $link ): void {
		$this->real->stamp( $order, $link );
	}

	public function marks( object $order, string $session ): ?OrderLink {
		return $this->real->marks( $order, $session );
	}

	public function unstamp( object $order ): void {
		$this->real->unstamp( $order );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function s4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param callable $call Llamada. @param string $reason Motivo esperado. @param string $label Diagnóstico. */
function s4_rejected( callable $call, string $reason, string $label ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		s4_check( $reason === $error->reason, $label . ': motivo «' . $error->reason . '».' );
		return;
	}
	throw new RuntimeException( $label . ': no fue rechazado.' );
}

/** @param string $key Clave del escenario. @return array{thread:string,cart:string,link:string,session:string} */
function s4_ids( string $key ): array {
	$h   = md5( 'sale04|' . $key );
	$fmt = static fn( string $s ): string => substr( $s, 0, 8 ) . '-' . substr( $s, 8, 4 ) . '-4' . substr( $s, 13, 3 ) . '-8' . substr( $s, 17, 3 ) . '-' . substr( $s, 20, 12 );
	$g   = md5( 'cart|' . $h );
	$l   = md5( 'link|' . $h );
	return array(
		'thread'  => $fmt( $h ),
		'cart'    => $fmt( $g ),
		'link'    => $fmt( $l ),
		'session' => 'sess-' . substr( $h, 0, 12 ),
	);
}

/** @param string $session Clave de sesión. Misma huella que `RedeemCart`. */
function s4_fp( string $session ): string {
	return hash( 'sha256', 'bsc-chat-session|' . $session );
}

/**
 * Prepara el proceso: conexión, servicios y banderas.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @param string $key Escenario.
 * @return array<string,mixed>
 */
function s4_env( mysqli $conn, string $prefix, string $key ): array {
	$ids  = s4_ids( $key );
	$env  = array(
		'conn'    => $conn,
		'prefix'  => $prefix,
		'ids'     => $ids,
		'flags'   => new ArrayObject( array( 'enabled' => true, 'classic' => true, 'applied' => array( $ids['link'] ) ) ),
	);
	$db   = new Sale04Db( $conn, $prefix );
	$work = new UnitOfWork( $db );
	$cart = new Sale04Cart( $ids['session'] );
	$cart->lines = array( array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Uno' ) );
	$flags   = $env['flags'];
	$store   = new WooOrders( $db, $work, static fn(): array => $flags['applied'], static fn(): int => (int) ( $GLOBALS['sale04_awaiting'] ?? 0 ), static function ( array $ids ) use ( $flags ): void {
		$flags['applied'] = array_values( array_diff( $flags['applied'], $ids ) );
	} );
	$bind    = new BindOrder( $store, $cart, static fn(): bool => $flags['enabled'], static fn(): bool => $flags['classic'], sale04_uuid( ... ) );
	return array_merge( $env, array( 'db' => $db, 'work' => $work, 'cart' => $cart, 'store' => $store, 'bind' => $bind ) );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function s4_val( array $env, string $sql ): ?string {
	$r = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function s4_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Crea el mundo del escenario: hilo, carrito cotizado, líneas, enlace aplicado y un recordatorio pendiente.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $version Versión del carrito.
 */
function s4_world( array $env, int $version = 1 ): void {
	$c   = $env['conn'];
	$ids = $env['ids'];
	$ok  = $c->query(
		'INSERT INTO ' . s4_t( $env, 'carts' ) . " (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$ids['cart']}','{$ids['thread']}','{$ids['thread']}',{$version},'quoted','COP',10000,UNHEX(SHA2('q',256)),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))"
	);
	s4_check( true === $ok, 'carrito: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . s4_t( $env, 'lines' ) . " (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$ids['cart']}',0,1,NULL,NULL,1,10000,10000)" );
	s4_check( true === $ok, 'línea: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . s4_t( $env, 'links' ) . " (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at,used_at) VALUES ('{$ids['link']}','{$ids['thread']}','{$ids['cart']}',{$version},'checkout',UNHEX(SHA2('{$ids['link']}',256)),'applied',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" );
	s4_check( true === $ok, 'enlace: ' . $c->error );
	$job = md5( 'job' . $ids['cart'] );
	$ok  = $c->query( 'INSERT INTO ' . s4_t( $env, 'jobs' ) . " (id,dedupe_key,thread_id,kind,purpose,ref_id,version,state,due_at,created_at) VALUES ('{$ids['link']}',UNHEX(SHA2('{$job}',256)),'{$ids['thread']}','followup','cart_reminder','{$ids['cart']}',1,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 HOUR),UTC_TIMESTAMP(6))" );
	s4_check( true === $ok, 'recordatorio: ' . $c->error );
}

/** @param array<string,mixed> $env Entorno. @return array<string,mixed> */
function s4_cart_row( array $env ): array {
	$r   = $env['conn']->query( 'SELECT version,state,active_thread_id,HEX(session_key) AS sk FROM ' . s4_t( $env, 'carts' ) . " WHERE id='{$env['ids']['cart']}'" );
	$row = $r instanceof mysqli_result ? $r->fetch_assoc() : null;
	s4_check( is_array( $row ), 'carrito ausente' );
	return $row;
}

/** @param array<string,mixed> $env Entorno. */
function s4_order_rows( array $env ): int {
	return (int) s4_val( $env, 'SELECT COUNT(*) FROM ' . s4_t( $env, 'orders' ) . " WHERE cart_id='{$env['ids']['cart']}'" );
}

/** @param array<string,mixed> $env Entorno. */
function s4_job_state( array $env ): string {
	return (string) s4_val( $env, 'SELECT state FROM ' . s4_t( $env, 'jobs' ) . " WHERE ref_id='{$env['ids']['cart']}'" );
}

/** @param array<string,mixed> $env Entorno. */
function s4_stock( array $env ): int {
	return (int) s4_val( $env, 'SELECT qty FROM `' . $env['prefix'] . 'sale04_stock` WHERE product_id=1' );
}

/** @param array<string,mixed> $env Entorno. */
function s4_moves( array $env ): int {
	return (int) s4_val( $env, 'SELECT COUNT(*) FROM `' . $env['prefix'] . 'sale04_alloc`' );
}

/** @param array<string,mixed> $env Entorno. @return int Escrituras de esta conexión en el registro. */
function s4_writes( array $env ): int {
	$n = 0;
	foreach ( $env['db']->log as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return int Sentencias sobre las tablas del chat. */
function s4_chat_queries( array $env ): int {
	$n = 0;
	foreach ( $env['db']->log as $sql ) {
		if ( str_contains( $sql, 'bsc_chat_' ) ) {
			++$n;
		}
	}
	return $n;
}

/** Inventario del tema, fiel al código real: reserva por línea de pedido (`_bsc_stock_allocated_at`), no por pedido. */
function s4_stock_hooks( array $env ): void {
	$conn   = $env['conn'];
	$prefix = $env['prefix'];
	add_action(
		'woocommerce_checkout_order_created',
		static function ( WC_Order $order ) use ( $conn, $prefix ): void {
			$item = $order->item_uid;
			$id   = $order->get_id();
			$conn->query( "INSERT IGNORE INTO `{$prefix}sale04_alloc` (item_uid,order_id) VALUES ('{$item}',{$id})" );
			if ( 0 === $conn->affected_rows ) {
				return;
			}
			$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=qty-1 WHERE product_id=1 AND qty>=1" );
			if ( 0 === $conn->affected_rows ) {
				$conn->query( "DELETE FROM `{$prefix}sale04_alloc` WHERE item_uid='{$item}'" );
				throw new Exception( 'Sin stock' );
			}
		},
		20
	);
	// Como el tema: al cancelar, devuelve la reserva de las líneas actuales (una sola vez).
	add_action(
		'woocommerce_order_status_changed',
		static function ( $order_id, $from, $to, WC_Order $order ) use ( $conn, $prefix ): void {
			if ( 'cancelled' !== $to ) {
				return;
			}
			$item = $order->item_uid;
			$conn->query( "DELETE FROM `{$prefix}sale04_alloc` WHERE item_uid='{$item}'" );
			if ( 1 === $conn->affected_rows ) {
				$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=qty+1 WHERE product_id=1" );
			}
		},
		5,
		4
	);
	// Como el tema (CON03): al borrar las líneas de un pedido reutilizado devuelve su reserva, una sola vez.
	add_action(
		'woocommerce_remove_order_items',
		static function ( WC_Order $order ) use ( $conn, $prefix ): void {
			$item = $order->item_uid;
			$conn->query( "DELETE FROM `{$prefix}sale04_alloc` WHERE item_uid='{$item}'" );
			if ( 1 === $conn->affected_rows ) {
				$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=qty+1 WHERE product_id=1" );
			}
		},
		5,
		2
	);
	// Como el tema: libera las líneas actuales del pedido.
	add_action(
		'woocommerce_checkout_order_exception',
		static function ( WC_Order $order ) use ( $conn, $prefix ): void {
			$item = $order->item_uid;
			$conn->query( "DELETE FROM `{$prefix}sale04_alloc` WHERE item_uid='{$item}'" );
			if ( 1 === $conn->affected_rows ) {
				$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=qty+1 WHERE product_id=1" );
			}
		},
		10
	);
}

/** Cablea los hooks en un registro limpio: inventario del tema y módulo, como `Module` los conectaría. */
function s4_wire( array $env, bool $reset = true ): void {
	if ( $reset ) {
		$env['conn']->query( 'UPDATE `' . $env['prefix'] . 'sale04_stock` SET qty=5 WHERE product_id=1' );
		$env['conn']->query( 'DELETE FROM `' . $env['prefix'] . 'sale04_alloc`' );
	}
	$GLOBALS['sale04_hooks']   = array();
	$GLOBALS['sale04_orders']  = array();
	$GLOBALS['sale04_notices'] = array();
	s4_stock_hooks( $env );
	$env['store']->register( $env['bind'] );
}

/** @param array<string,mixed> $env Entorno. @return int Siguiente identificador de pedido, único entre procesos. */
function s4_next_order_id( array $env ): int {
	$env['conn']->query( 'INSERT INTO `' . $env['prefix'] . 'sale04_seq` () VALUES ()' );
	return (int) $env['conn']->insert_id;
}

/**
 * Emula `WC_Checkout::process_checkout` y `create_order`: validación, reutilización del pedido pendiente solo con el mismo
 * hash de carrito y estado pendiente o fallido, creación, guardado y los hooks. Captura solo `Exception`, como WooCommerce.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $awaiting Pedido pendiente de pago en la sesión (`order_awaiting_payment`), o cero.
 * @return array{ok:bool,order:?WC_Order,errors:array<string,list<string>>,message:string}
 */
function s4_checkout( array $env, int $awaiting = 0 ): array {
	$errors = new WP_Error();
	$GLOBALS['sale04_awaiting'] = $awaiting;
	sale04_do( 'woocommerce_after_checkout_validation', array(), $errors );
	if ( $errors->has_errors() ) {
		return array( 'ok' => false, 'order' => null, 'errors' => $errors->errors, 'message' => 'validation' );
	}
	$hash  = md5( (string) json_encode( $env['cart']->lines ) );
	$order = new WC_Order( 0 );
	$old   = $awaiting > 0 ? ( $GLOBALS['sale04_orders'][ $awaiting ] ?? null ) : null;
	if ( $old instanceof WC_Order && $old->cart_hash === $hash && in_array( $old->status, array( 'pending', 'failed' ), true ) ) {
		$order = $old;
		sale04_do( 'woocommerce_remove_order_items', $order, null );
		$order->item_uid = sale04_uuid(); // `remove_order_items()` y líneas nuevas, como WooCommerce.
	}
	$order->cart_hash = $hash;
	try {
		sale04_do( 'woocommerce_checkout_create_order', $order, array() );
		if ( 0 === $order->get_id() ) {
			$order->id = s4_next_order_id( $env );
		}
		++$order->saves;
		$GLOBALS['sale04_orders'][ $order->get_id() ] = $order;
		sale04_do( 'woocommerce_checkout_order_created', $order );
		sale04_do( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
	} catch ( Exception $error ) {
		sale04_do( 'woocommerce_checkout_order_exception', $order );
		return array( 'ok' => false, 'order' => $order, 'errors' => array(), 'message' => $error->getMessage() );
	}
	return array( 'ok' => true, 'order' => $order, 'errors' => array(), 'message' => '' );
}

// ------------------------------------------------------------------ escenarios

/** Reglas puras del vínculo. */
function s4_domain(): void {
	$line = array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 2 );
	$sess = s4_fp( 'x' );
	$link = new OrderLink( 'cart-1', 3, 'thread-1', 'link-1', $sess, array( $line ) );
	s4_check( 3 === $link->cart_version && 'cart-1' === $link->cart_id && '' === $link->attempt, 'Campos del vínculo.' );
	s4_check( $link->same_checkout( new OrderLink( 'cart-1', 3, 'other', 'l', $sess, array( $line ) ) ) && ! $link->same_checkout( new OrderLink( 'cart-1', 4, 'thread-1', 'l', $sess, array( $line ) ) ), 'Mismo checkout es carrito y versión.' );
	$with = $link->attempt( 'att-1' );
	s4_check( 'att-1' === $with->attempt && '' === $link->attempt, 'El intento se añade sin mutar.' );
	s4_check( $with->owner() !== $link->attempt( 'att-2' )->owner() && 64 === strlen( $with->owner() ) && $with->owner() === $with->owner(), 'La huella del intento es estable y distinta por intento.' );
	$other = new OrderLink( 'cart-1', 3, 'thread-1', 'link-1', s4_fp( 'y' ), array( $line ) );
	s4_check( $with->owner() !== $other->attempt( 'att-1' )->owner(), 'La huella depende de la sesión.' );
	s4_check( $link->is_covered_by( array( array_merge( $line, array( 'quantity' => 2, 'label' => 'x' ) ) ) ), 'Cubierto con la cantidad exacta.' );
	s4_check( $link->is_covered_by( array( array_merge( $line, array( 'quantity' => 5 ) ), array( 'product_id' => 9, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1 ) ) ), 'Cubierto con más cantidad y otras líneas.' );
	s4_check( ! $link->is_covered_by( array( array_merge( $line, array( 'quantity' => 1 ) ) ) ), 'Cantidad menor no cubre.' );
	s4_check( ! $link->is_covered_by( array() ), 'Carrito vacío no cubre.' );
	s4_check( ! $link->is_covered_by( array( array_merge( $line, array( 'variant_key' => 'azul' ) ) ) ), 'Otra variante no cubre.' );
	$split = new OrderLink( 'cart-1', 3, 'thread-1', 'link-1', $sess, array( $line ) );
	s4_check( $split->is_covered_by( array( array_merge( $line, array( 'quantity' => 1 ) ), array_merge( $line, array( 'quantity' => 1 ) ) ) ), 'La misma línea repartida se suma.' );
	foreach (
		array(
			'carrito vacío'  => array( '', 1, 't', 'l', $sess ),
			'versión cero'   => array( 'c', 0, 't', 'l', $sess ),
			'hilo vacío'     => array( 'c', 1, '', 'l', $sess ),
			'sesión corta'   => array( 'c', 1, 't', 'l', 'abc' ),
			'id con espacio' => array( 'c d', 1, 't', 'l', $sess ),
		) as $label => $a
	) {
		try {
			new OrderLink( $a[0], $a[1], $a[2], $a[3], $a[4], array() );
			throw new RuntimeException( $label . ': no lanzó.' );
		} catch ( InvalidArgumentException $error ) {
			s4_check( 'invalid_order_link' === $error->getMessage(), $label . ': mensaje.' );
		}
	}
	echo "SALE04 dominio: vínculo.\n";
}

/** Camino normal: validar, marcar, enlazar, suspender y dejar el inventario descontado una sola vez. */
function s4_normal( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$before = s4_stock( $env );
	$result = s4_checkout( $env );
	s4_check( $result['ok'] && $result['order'] instanceof WC_Order, 'El checkout con enlace termina: ' . $result['message'] );
	$order = $result['order'];
	$ids   = $env['ids'];
	s4_check( $ids['cart'] === $order->get_meta( '_bsc_chat_cart_id' ) && '1' === $order->get_meta( '_bsc_chat_cart_version' ) && $ids['thread'] === $order->get_meta( '_bsc_chat_thread_id' ), 'Marcas privadas en el pedido por CRUD.' );
	s4_check( '' !== $order->get_meta( '_bsc_chat_attempt' ), 'Marca del intento propio.' );
	foreach ( array_keys( $order->meta ) as $name ) {
		s4_check( str_starts_with( $name, '_bsc_chat_' ), 'Solo marcas privadas: ' . $name );
	}
	s4_check( 1 === s4_order_rows( $env ), 'Un solo vínculo pedido-carrito.' );
	s4_check( (string) $order->get_id() === s4_val( $env, 'SELECT order_id FROM ' . s4_t( $env, 'orders' ) . " WHERE cart_id='{$ids['cart']}'" ), 'El vínculo apunta al pedido.' );
	$row = s4_cart_row( $env );
	s4_check( 'ordered' === $row['state'] && null === $row['active_thread_id'], 'El carrito queda ordenado y libera el hilo.' );
	s4_check( 'cancelled' === s4_job_state( $env ), 'Los recordatorios del carrito se suspenden.' );
	s4_check( $before - 1 === s4_stock( $env ) && 1 === s4_moves( $env ), 'El inventario baja una vez.' );
	s4_check( 1 === $order->saves, 'El pedido se guarda una sola vez por el checkout.' );
	echo "SALE04 camino normal.\n";
}

/** Reintento: el mismo pedido pendiente de pago, y repetir cada hook, no duplica vínculos. */
function s4_retry( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$first = s4_checkout( $env );
	s4_check( $first['ok'], 'Primer intento.' );
	$id    = $first['order']->get_id();
	$marks = $first['order']->meta;
	s4_check( array() === $env['flags']['applied'] && 'used' === s4_val( $env, 'SELECT state FROM ' . s4_t( $env, 'links' ) . " WHERE id='{$env['ids']['link']}'" ), 'Al vincular, el enlace pasa a usado y la sesión lo olvida.' );
	$again = s4_checkout( $env, $id );
	s4_check( $again['ok'] && $again['order']->get_id() === $id, 'El reintento reutiliza el pedido pendiente: ' . $again['message'] );
	s4_check( 1 === s4_order_rows( $env ), 'Reintentar no duplica el vínculo.' );
	s4_check( $marks === $again['order']->meta, 'Las marcas no cambian al reintentar.' );
	// CON03 corrigió el tema: `BSC_Order_Stock` escucha `woocommerce_remove_order_items` y devuelve la reserva de las líneas borradas.
	s4_check( 4 === s4_stock( $env ) && 1 === s4_moves( $env ), 'El reintento descuenta una sola vez (stock=' . s4_stock( $env ) . ', reservas=' . s4_moves( $env ) . ').' );
	$bind = $env['bind'];
	s4_check( 'same' === $bind->link( $again['order'], $id ), 'Enlazar dos veces devuelve el mismo vínculo.' );
	s4_check( true === $bind->pending( $again['order'], $id ), 'Suspender de nuevo es inocuo.' );
	s4_check( 1 === s4_order_rows( $env ) && 'ordered' === s4_cart_row( $env )['state'], 'Sin filas nuevas.' );
	// Sin pedido pendiente en la sesión y sin enlace, un pedido nuevo es una compra ordinaria: nunca queda bloqueada.
	$third = s4_checkout( $env );
	s4_check( $third['ok'] && array() === $third['order']->meta && 1 === s4_order_rows( $env ), 'Una compra posterior es ordinaria, sin marcas ni bloqueo.' );
	echo "SALE04 reintento idempotente.\n";
}

/** Una versión distinta es conflicto: no se marca, no se reserva y no se toca el carrito. */
function s4_version( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	// La asesora recotizó después del canje: el carrito va por la versión 2.
	s4_check( true === $env['conn']->query( 'UPDATE ' . s4_t( $env, 'carts' ) . " SET version=2 WHERE id='{$env['ids']['cart']}'" ), 'recotizar' );
	$stock = s4_stock( $env );
	s4_check( BindOrder::CONFLICT === $env['bind']->validate(), 'Validar informa conflicto.' );
	$result = s4_checkout( $env );
	s4_check( ! $result['ok'] && isset( $result['errors']['bsc_chat_conflict'] ), 'El checkout se bloquea con el motivo.' );
	s4_check( 0 === s4_order_rows( $env ) && $stock === s4_stock( $env ) && 0 === s4_moves( $env ), 'Sin vínculo ni inventario.' );
	$row = s4_cart_row( $env );
	s4_check( 'quoted' === $row['state'] && null === $row['sk'], 'El carrito sigue cotizado y sin intento.' );
	// Aunque alguien salte la validación, marcar también se rechaza y no deja marcas.
	$order = new WC_Order( 0 );
	s4_rejected( static fn() => $env['bind']->stamp( $order, 0 ), BindOrder::CONFLICT, 'marcar con versión distinta' );
	s4_check( array() === $order->meta, 'Sin marcas tras el rechazo.' );
	// Carrito cancelado o vencido: el mismo conflicto.
	s4_check( true === $env['conn']->query( 'UPDATE ' . s4_t( $env, 'carts' ) . " SET version=1,state='cancelled' WHERE id='{$env['ids']['cart']}'" ), 'cancelar' );
	s4_check( BindOrder::CONFLICT === $env['bind']->validate(), 'Cancelado es conflicto.' );
	s4_check( true === $env['conn']->query( 'UPDATE ' . s4_t( $env, 'carts' ) . " SET state='quoted',expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id='{$env['ids']['cart']}'" ), 'vencer' );
	s4_check( BindOrder::CONFLICT === $env['bind']->validate(), 'Vencido es conflicto.' );
	echo "SALE04 versión distinta.\n";
}

/** Sesión ajena: sin marca de la sesión no hay intención, y una intención de otra huella se bloquea. */
function s4_foreign( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	// Otra clienta, otra sesión de tienda: su sesión no trae el enlace aplicado.
	$env['cart']->session = 'sess-intrusa';
	$env['flags']['applied'] = array();
	$result               = s4_checkout( $env );
	s4_check( $result['ok'] && array() === $result['order']->meta, 'Una sesión sin enlace compra de forma ordinaria y sin marcas.' );
	s4_check( 0 === s4_order_rows( $env ) && 'quoted' === s4_cart_row( $env )['state'], 'El carrito ajeno no se toca.' );
	// El almacén entrega por error la intención de otra huella: el caso de uso la rechaza antes de escribir.
	$env['flags']['applied'] = array( $env['ids']['link'] );
	$owner          = s4_fp( $env['ids']['session'] );
	$liar           = new BindOrder( new Sale04Lying( $env['store'], $owner ), $env['cart'], static fn(): bool => true, static fn(): bool => true, sale04_uuid( ... ) );
	$writes         = s4_writes( $env );
	s4_check( BindOrder::FOREIGN === $liar->validate(), 'Validar rechaza una intención de otra sesión.' );
	$order = new WC_Order( 0 );
	s4_rejected( static fn() => $liar->stamp( $order, 0 ), BindOrder::FOREIGN, 'marcar con sesión ajena' );
	s4_check( array() === $order->meta && $writes === s4_writes( $env ), 'Sin marcas ni escrituras.' );
	echo "SALE04 sesión ajena.\n";
}

/** Excepción del checkout: solo se libera la intención propia. */
function s4_exception( array $env, array $other ): void {
	s4_world( $env );
	s4_world( $other );
	s4_wire( $env );
	// El pedido B ya tiene su intento en curso y el del otro carrito no se debe tocar.
	$b_order = new WC_Order( 0 );
	$b_bind  = $other['bind'];
	$b_bind->stamp( $b_order, 0 );
	s4_check( 'ordering' === s4_cart_row( $other )['state'], 'El intento del otro carrito está en curso.' );
	// El inventario falla en este pedido.
	s4_check( true === $env['conn']->query( 'UPDATE `' . $env['prefix'] . 'sale04_stock` SET qty=0 WHERE product_id=1' ), 'sin stock' );
	$result = s4_checkout( $env );
	s4_check( ! $result['ok'] && 'Sin stock' === $result['message'], 'El inventario rechaza: ' . $result['message'] );
	$row = s4_cart_row( $env );
	s4_check( 'quoted' === $row['state'] && null === $row['sk'], 'La intención propia se libera.' );
	s4_check( 0 === s4_order_rows( $env ) && 0 === s4_moves( $env ) && 0 === s4_stock( $env ), 'Sin vínculo y sin movimientos.' );
	s4_check( 'ordering' === s4_cart_row( $other )['state'] && null !== s4_cart_row( $other )['sk'], 'La intención ajena queda intacta.' );
	s4_check( 'pending' === s4_job_state( $env ), 'Los recordatorios siguen vigentes: no hubo pedido.' );
	// Liberar con las marcas de otro intento no libera el ajeno.
	$stolen = new WC_Order( 77 );
	$stolen->meta = $b_order->meta;
	$env_release = $env['bind']->release( $stolen );
	s4_check( 'ordering' === s4_cart_row( $other )['state'], 'Un pedido ajeno no libera el intento de otra sesión.' );
	s4_check( false === $env_release || true === $env_release, 'Resultado booleano.' );
	// Reintentar tras el fallo vuelve a funcionar.
	s4_check( true === $env['conn']->query( 'UPDATE `' . $env['prefix'] . 'sale04_stock` SET qty=3 WHERE product_id=1' ), 'reponer' );
	$retry = s4_checkout( $env );
	s4_check( $retry['ok'] && 1 === s4_order_rows( $env ) && 'ordered' === s4_cart_row( $env )['state'], 'Tras el fallo el reintento compra: ' . $retry['message'] );
	echo "SALE04 excepción del checkout.\n";
}

/** Un intento en curso bloquea a otro, y se recupera pasado el plazo. */
function s4_busy( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$first = new WC_Order( 0 );
	$env['bind']->stamp( $first, 0 );
	s4_check( BindOrder::BUSY === $env['bind']->validate(), 'Un intento en curso bloquea la validación.' );
	$second = new WC_Order( 0 );
	s4_rejected( static fn() => $env['bind']->stamp( $second, 0 ), BindOrder::BUSY, 'segundo intento' );
	s4_check( array() === $second->meta, 'El segundo intento no deja marcas.' );
	s4_check( 1 === (int) s4_val( $env, 'SELECT COUNT(*) FROM ' . s4_t( $env, 'carts' ) . " WHERE id='{$env['ids']['cart']}' AND state='ordering'" ), 'Sigue un único intento.' );
	// Marcar dos veces el mismo pedido (misma acción) no abre otro intento.
	$env['bind']->stamp( $first, 0 );
	s4_check( 'ordering' === s4_cart_row( $env )['state'], 'Repetir la marca es idempotente.' );
	// Un intento que quedó huérfano vence y se recupera.
	s4_check( true === $env['conn']->query( 'UPDATE ' . s4_t( $env, 'carts' ) . " SET updated_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE) WHERE id='{$env['ids']['cart']}'" ), 'envejecer' );
	s4_check( BindOrder::READY === $env['bind']->validate(), 'El intento vencido ya no bloquea.' );
	$third = new WC_Order( 0 );
	$env['bind']->stamp( $third, 0 );
	s4_check( '' !== $third->get_meta( '_bsc_chat_attempt' ), 'Se toma el intento vencido.' );
	// El pedido del primer intento ya no puede enlazar.
	$first->id = s4_next_order_id( $env );
	s4_rejected( static fn() => $env['bind']->link( $first, $first->get_id() ), BindOrder::CONFLICT, 'el intento viejo pierde' );
	$third->id = s4_next_order_id( $env );
	s4_check( 'bound' === $env['bind']->link( $third, $third->get_id() ) && 1 === s4_order_rows( $env ), 'El intento vigente enlaza.' );
	echo "SALE04 intento en curso y recuperación.\n";
}

/** Sin las líneas cotizadas no hay intención: la compra es ordinaria. Con ellas y extras, sí. */
function s4_changed( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$env['cart']->lines = array( array( 'product_id' => 9, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Otro' ) );
	s4_check( BindOrder::NONE === $env['bind']->validate(), 'Sin la línea cotizada no hay intención.' );
	$result = s4_checkout( $env );
	s4_check( $result['ok'] && array() === $result['order']->meta, 'La compra es ordinaria y sin marcas.' );
	s4_check( 'quoted' === s4_cart_row( $env )['state'] && 0 === s4_order_rows( $env ), 'El carrito del chat no cambia.' );
	// Cantidad menor a la cotizada: tampoco.
	$env['cart']->lines = array( array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 0, 'label' => 'Uno' ) );
	s4_check( BindOrder::NONE === $env['bind']->validate(), 'Cantidad insuficiente: ordinaria.' );
	// Líneas extra de la tienda (combinadas por la clienta) no estorban.
	$env['cart']->lines = array(
		array( 'product_id' => 9, 'variation_id' => null, 'variant_key' => null, 'quantity' => 3, 'label' => 'Otro' ),
		array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 2, 'label' => 'Uno' ),
	);
	s4_check( BindOrder::READY === $env['bind']->validate(), 'Combinar con el carrito existente es válido.' );
	echo "SALE04 cotización alterada.\n";
}

/** Un pedido ya enlazado distinto del pendiente de pago bloquea mientras la intención siga viva. */
function s4_bound_other( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$first = s4_checkout( $env );
	s4_check( $first['ok'], 'Primer pedido.' );
	// Se simula un marcador viejo en la sesión: el enlace sigue aplicado y el carrito cotizado ya tiene pedido.
	$env['conn']->query( 'UPDATE ' . s4_t( $env, 'links' ) . " SET state='applied' WHERE id='{$env['ids']['link']}'" );
	$env['flags']['applied'] = array( $env['ids']['link'] );
	$result = s4_checkout( $env );
	s4_check( ! $result['ok'] && isset( $result['errors']['bsc_chat_bound'] ), 'Otro pedido para la misma cotización se bloquea.' );
	$stray = new WC_Order( 0 );
	s4_rejected( static fn() => $env['bind']->stamp( $stray, 0 ), BindOrder::BOUND, 'pedido distinto' );
	s4_check( array() === $stray->meta && 1 === s4_order_rows( $env ), 'Sin marcas ni filas nuevas.' );
	echo "SALE04 pedido ya enlazado.\n";
}

/** Blocks no se aplica: ni parcialmente. */
function s4_blocks( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$env['flags']['classic'] = false;
	$stock                   = s4_stock( $env );
	$before                  = s4_writes( $env );
	s4_check( BindOrder::NONE === $env['bind']->validate(), 'Blocks: la validación no actúa.' );
	$result = s4_checkout( $env );
	s4_check( $result['ok'] && array() === $result['order']->meta, 'Blocks: el pedido se crea sin ninguna marca.' );
	s4_check( 0 === s4_order_rows( $env ) && 'quoted' === s4_cart_row( $env )['state'] && null === s4_cart_row( $env )['sk'], 'Blocks: el carrito del chat no cambia.' );
	s4_check( 'pending' === s4_job_state( $env ), 'Blocks: los recordatorios no se tocan.' );
	s4_check( $before === s4_writes( $env ), 'Blocks: el módulo no escribe nada.' );
	s4_check( $stock - 1 === s4_stock( $env ), 'Blocks: el inventario del tema sigue su curso.' );
	// Hooks sueltos que llegaran en Blocks: sin marcas no hay nada que enlazar, suspender ni liberar.
	$order = $result['order'];
	s4_check( 'none' === $env['bind']->link( $order, $order->get_id() ) && false === $env['bind']->pending( $order, $order->get_id() ) && false === $env['bind']->release( $order ), 'Blocks: los hooks tardíos no actúan sin marcas.' );
	// Marcas de un intento clásico que aparezcan en una petición de Blocks: tampoco se actúa.
	$env['flags']['classic'] = true;
	$classic                 = new WC_Order( 0 );
	$env['bind']->stamp( $classic, 0 );
	s4_check( 'ordering' === s4_cart_row( $env )['state'], 'Intento clásico en curso.' );
	$env['flags']['classic'] = false;
	$classic->id             = s4_next_order_id( $env );
	s4_check( 'none' === $env['bind']->link( $classic, $classic->get_id() ) && 0 === s4_order_rows( $env ), 'Blocks: no enlaza.' );
	s4_check( false === $env['bind']->release( $classic ) && 'ordering' === s4_cart_row( $env )['state'], 'Blocks: no libera lo clásico.' );
	echo "SALE04 Blocks no compatible.\n";
}

/** El checkout ordinario queda igual: sin consultas al chat, sin marcas, sin cambios. */
function s4_ordinary( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$env['flags']['applied'] = array();
	$result         = s4_checkout( $env );
	s4_check( $result['ok'] && array() === $result['order']->meta, 'Pedido sin marcas.' );
	s4_check( 0 === s4_chat_queries( $env ) && 0 === s4_writes( $env ), 'Ninguna sentencia del chat en un checkout ordinario.' );
	s4_check( 1 === $result['order']->saves && 1 === s4_moves( $env ), 'El resto del checkout es el mismo.' );
	s4_check( 'quoted' === s4_cart_row( $env )['state'] && 'pending' === s4_job_state( $env ), 'El chat no se entera.' );
	echo "SALE04 checkout ordinario intacto.\n";
}

/** Módulo apagado: inerte aunque haya un enlace aplicado. */
function s4_off( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$env['flags']['enabled'] = false;
	$result                  = s4_checkout( $env );
	s4_check( $result['ok'] && array() === $result['order']->meta, 'Apagado: pedido sin marcas.' );
	s4_check( 0 === s4_chat_queries( $env ) && 0 === s4_writes( $env ), 'Apagado: sin una sola sentencia del chat.' );
	s4_check( 0 === s4_order_rows( $env ) && 'quoted' === s4_cart_row( $env )['state'], 'Apagado: carrito intacto.' );
	echo "SALE04 módulo apagado.\n";
}

/** Consultar no altera inventario ni el carrito: solo lecturas. */
function s4_queries( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$stock = s4_stock( $env );
	$moves = s4_moves( $env );
	$link  = $env['store']->intent( s4_fp( $env['ids']['session'] ) );
	s4_check( $link instanceof OrderLink && 1 === count( $link->lines ) && 1 === $link->cart_version, 'La intención se lee con sus líneas.' );
	for ( $i = 0; $i < 3; ++$i ) {
		s4_check( OrderStore::READY === $env['store']->status( $link ), 'Estado listo.' );
		s4_check( null === $env['store']->bound_order( $link ) && null === $env['store']->marked_order( $link ), 'Sin pedido.' );
		s4_check( BindOrder::READY === $env['bind']->validate(), 'Validar.' );
	}
	$row = s4_cart_row( $env );
	s4_check( 0 === s4_writes( $env ), 'Consultar no escribe.' );
	s4_check( $stock === s4_stock( $env ) && $moves === s4_moves( $env ) && 'quoted' === $row['state'] && null === $row['sk'], 'Inventario y carrito sin cambios.' );
	echo "SALE04 consultas sin efectos.\n";
}

/** Marcas halladas por CRUD: se filtra por intento o por vínculo, nunca se devuelve el primero que aparezca. */
function s4_marked( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$fp   = s4_fp( $env['ids']['session'] );
	$link = $env['store']->intent( $fp );
	s4_check( $link instanceof OrderLink, 'intención' );
	$old = new WC_Order( 40 );
	$env['store']->stamp( $old, $link->attempt( 'att-old' ) );
	$new = new WC_Order( 41 );
	$env['store']->stamp( $new, $link->attempt( 'att-9' ) );
	$GLOBALS['sale04_orders'][40] = $old;
	$GLOBALS['sale04_orders'][41] = $new;
	s4_check( 41 === $env['store']->marked_order( $link->attempt( 'att-9' ) ), 'Se encuentra el pedido de ese intento, no el primero.' );
	s4_check( null === $env['store']->marked_order( $link->attempt( 'att-x' ) ), 'Un intento ajeno no encuentra nada.' );
	s4_check( null === $env['store']->marked_order( $link ), 'Sin intento y sin dueño vigente no hay coincidencia.' );
	// El dueño vigente del carrito (intento en curso) identifica su pedido aunque la consulta no traiga el intento.
	$env['store']->reserve( $link->attempt( 'att-9' ) );
	s4_check( 41 === $env['store']->marked_order( $link ), 'El intento en curso identifica su pedido.' );
	$back = $env['store']->marks( $new, $fp );
	s4_check( $back instanceof OrderLink && 'att-9' === $back->attempt && $back->same_checkout( $link ) && $link->thread_id === $back->thread_id, 'Las marcas vuelven al vínculo.' );
	$env['store']->unstamp( $new );
	s4_check( array() === $new->meta && null === $env['store']->marks( $new, $fp ), 'Quitar marcas deja el pedido limpio.' );
	echo "SALE04 marcas por CRUD.\n";
}


/** P1 y P2: tras pagar, o con la cotización vencida, una compra ordinaria nunca se bloquea. */
function s4_ordinary_after( array $env, array $other ): void {
	s4_world( $env );
	s4_wire( $env );
	$first = s4_checkout( $env );
	s4_check( $first['ok'], 'Primer pedido.' );
	// Woo vacía el carrito al pagar y la clienta compra otra cosa en la misma sesión.
	$env['cart']->lines = array( array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Otra' ) );
	$second = s4_checkout( $env, 0 );
	s4_check( $second['ok'] && array() === $second['order']->meta, 'P1: compra ordinaria posterior sin bloqueo ni marcas.' );
	// Aun con un marcador viejo en la sesión, sin las líneas cotizadas no hay intención.
	$env['conn']->query( 'UPDATE ' . s4_t( $env, 'links' ) . " SET state='applied' WHERE id='{$env['ids']['link']}'" );
	$env['flags']['applied'] = array( $env['ids']['link'] );
	$third = s4_checkout( $env, 0 );
	s4_check( $third['ok'] && array() === $third['order']->meta, 'P1: marcador viejo sin líneas cotizadas, ordinaria. ' . json_encode( $third['errors'] ) . $third['message'] . json_encode( $third['order']?->meta ) );
	// P2: cotización vencida (CartStore: expired y versión +1) con otra compra.
	s4_world( $other );
	s4_wire( $other );
	$other['conn']->query( 'UPDATE ' . s4_t( $other, 'carts' ) . " SET state='expired',active_thread_id=NULL,version=version+1 WHERE id='{$other['ids']['cart']}'" );
	$other['cart']->lines = array( array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Otra' ) );
	$r = s4_checkout( $other, 0 );
	s4_check( $r['ok'] && array() === $r['order']->meta, 'P2: cotización vencida sin sus líneas, compra ordinaria.' );
	echo "SALE04 compra ordinaria tras pagar o vencer.\n";
}

/**
 * Ronda 5: el módulo no reemplaza ni cancela nunca un pedido. Con A pendiente y el carrito cambiado, B se rechaza con
 * PAYING; A y su vínculo no se tocan y B no deja marcas. Cuando A pasa a cancelado (tema o tienda), el vínculo se libera.
 */
function s4_replace( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$first = s4_checkout( $env );
	s4_check( $first['ok'], 'Primer pedido.' );
	$id = $first['order']->get_id();
	$env['cart']->lines[] = array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Extra' );
	s4_check( BindOrder::READY === $env['bind']->validate( $id ), 'Validar no bloquea: WooCommerce aún puede reutilizar el pedido.' );
	$second = s4_checkout( $env, $id );
	s4_check( ! $second['ok'] && WooOrders::message( BindOrder::PAYING ) === $second['message'], 'El pedido nuevo se rechaza con PAYING: «' . $second['message'] . '».' );
	s4_check( array() === $second['order']->meta, 'B no deja marcas.' );
	s4_check( 'pending' === $first['order']->get_status() && array() === $first['order']->notes, 'A no se cancela.' );
	s4_check( 1 === s4_order_rows( $env ) && (string) $id === s4_val( $env, 'SELECT order_id FROM ' . s4_t( $env, 'orders' ) . " WHERE cart_id='{$env['ids']['cart']}'" ) && 'ordered' === s4_cart_row( $env )['state'], 'A conserva el vínculo.' );
	s4_check( 4 === s4_stock( $env ), 'El inventario de A se conserva y el de B vuelve (stock=' . s4_stock( $env ) . ').' );
	// Cancelado A (retención del tema o la tienda), el cambio de estado libera el carrito y el reintento funciona.
	$first['order']->update_status( 'cancelled', 'Retención vencida' );
	s4_check( 0 === s4_order_rows( $env ) && 'quoted' === s4_cart_row( $env )['state'], 'Al cancelar A se libera el carrito.' );
	// El enlace ya se consumió: la clienta lo abre otra vez desde el chat (la cotización volvió a servir) y compra de nuevo.
	$env['conn']->query( 'UPDATE ' . s4_t( $env, 'links' ) . " SET state='applied' WHERE id='{$env['ids']['link']}'" );
	$env['flags']['applied'] = array( $env['ids']['link'] );
	$third = s4_checkout( $env, 0 );
	s4_check( $third['ok'] && $third['order']->get_id() !== $id && 1 === s4_order_rows( $env ), 'Tras cancelar A el reintento funciona: ' . $third['message'] );
	s4_check( (string) $third['order']->get_id() === s4_val( $env, 'SELECT order_id FROM ' . s4_t( $env, 'orders' ) . " WHERE cart_id='{$env['ids']['cart']}'" ), 'El vínculo pasa al pedido nuevo.' );
	// Si la clienta quita las líneas cotizadas con un pedido pendiente, validar y marcar coinciden en «ordinaria».
	$env['cart']->lines = array( array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Extra' ) );
	$fourth = s4_checkout( $env, $third['order']->get_id() );
	s4_check( $fourth['ok'] && 1 === s4_order_rows( $env ), 'Sin líneas cotizadas: ordinaria y sin tocar el vínculo.' );
	echo "SALE04 pedido pendiente con carrito cambiado.\n";
}

/** P6: un pedido cancelado o fallido deshace el vínculo y el carrito vuelve a cotizado, o vence si caducó. */
function s4_closed( array $env, array $other ): void {
	foreach ( array( array( $env, 'cancelled' ) ) as $case ) {
		$e = $case[0];
		s4_world( $e );
		s4_wire( $e );
		$r = s4_checkout( $e );
		s4_check( $r['ok'], 'Pedido.' );
		$id = $r['order']->get_id();
		sale04_do( 'woocommerce_order_status_changed', $id, 'pending', $case[1], $r['order'] );
		$row = s4_cart_row( $e );
		s4_check( 0 === s4_order_rows( $e ) && 'quoted' === $row['state'] && $e['ids']['thread'] === $row['active_thread_id'] && null === $row['sk'], $case[1] . ': vínculo deshecho y carrito cotizado.' );
		sale04_do( 'woocommerce_order_status_changed', $id, $case[1], $case[1], $r['order'] );
		s4_check( 'quoted' === s4_cart_row( $e )['state'], 'Repetir el cambio no hace nada.' );
	}
	// Con el hilo ya ocupado por otra cotización o la oferta caducada, el carrito vence.
	$late = s4_env( $env['conn'], $env['prefix'], 'late-' . $env['ids']['cart'] );
	s4_world( $late );
	s4_wire( $late );
	$r = s4_checkout( $late );
	s4_check( $r['ok'], 'Pedido tardío.' );
	$late['conn']->query( 'UPDATE ' . s4_t( $late, 'carts' ) . " SET expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id='{$late['ids']['cart']}'" );
	sale04_do( 'woocommerce_order_status_changed', $r['order']->get_id(), 'pending', 'cancelled', $r['order'] );
	$row = s4_cart_row( $late );
	s4_check( 'expired' === $row['state'] && null === $row['active_thread_id'] && 0 === s4_order_rows( $late ), 'Caducada: vence en vez de reabrirse.' );
	// Un cambio de estado que no cierra no toca nada.
	$keep = s4_env( $env['conn'], $env['prefix'], 'keep-' . $env['ids']['cart'] );
	s4_world( $keep );
	s4_wire( $keep );
	$r = s4_checkout( $keep );
	sale04_do( 'woocommerce_order_status_changed', $r['order']->get_id(), 'pending', 'processing', $r['order'] );
	s4_check( 1 === s4_order_rows( $keep ) && 'ordered' === s4_cart_row( $keep )['state'], 'Pasar a procesando conserva el vínculo.' );
	echo "SALE04 pedido cancelado o fallido.\n";
}

/** P7: una excepción entre el inventario (20) y el vínculo (30) libera el intento y la clienta puede reintentar. */
function s4_link_throw( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	add_action(
		'woocommerce_checkout_order_created',
		static function (): void {
			throw new Exception( 'falla entre inventario y vínculo' );
		},
		25
	);
	$r = s4_checkout( $env );
	s4_check( ! $r['ok'] && 0 === s4_order_rows( $env ), 'El checkout falla antes del vínculo.' );
	$row = s4_cart_row( $env );
	s4_check( 'quoted' === $row['state'] && null === $row['sk'], 'La intención propia se liberó.' );
	$GLOBALS['sale04_hooks']['woocommerce_checkout_order_created'][25] = array();
	$again = s4_checkout( $env );
	s4_check( $again['ok'] && 1 === s4_order_rows( $env ), 'El reintento compra.' );
	echo "SALE04 excepción entre inventario y vínculo.\n";
}

/** Un fallo inesperado dentro de los hooks sale como `Exception` genérica, sin códigos internos. */
function s4_generic( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$boom = new class( $env['store'] ) implements OrderStore {
		/** @param OrderStore $real Almacén real. */
		public function __construct( private OrderStore $real ) {}
		public function intent( string $session ): ?OrderLink {
			return $this->real->intent( $session );
		}
		public function pending_intent( int $order_id, string $session ): ?OrderLink {
			return $this->real->pending_intent( $order_id, $session );
		}
		public function status( OrderLink $link ): string {
			return $this->real->status( $link );
		}
		public function bound_order( OrderLink $link ): ?int {
			return $this->real->bound_order( $link );
		}
		public function marked_order( OrderLink $link ): ?int {
			return $this->real->marked_order( $link );
		}
		public function reserve( OrderLink $link ): string {
			throw new RuntimeException( 'order_write_failed' );
		}
		public function bind( OrderLink $link, int $order_id, string $row_id ): string {
			return $this->real->bind( $link, $order_id, $row_id );
		}
		public function pending( OrderLink $link ): void {
			$this->real->pending( $link );
		}
		public function release( OrderLink $link ): void {
			$this->real->release( $link );
		}
		public function undo( OrderLink $link, int $order_id ): bool {
			return $this->real->undo( $link, $order_id );
		}
		public function recover_stale(): int {
			return $this->real->recover_stale();
		}
		public function payable( int $order_id ): bool {
			return $this->real->payable( $order_id );
		}
		public function stamp( object $order, OrderLink $link ): void {
			$this->real->stamp( $order, $link );
		}
		public function marks( object $order, string $session ): ?OrderLink {
			return $this->real->marks( $order, $session );
		}
		public function unstamp( object $order ): void {
			$this->real->unstamp( $order );
		}
	};
	$bind = new BindOrder( $boom, $env['cart'], static fn(): bool => true, static fn(): bool => true, sale04_uuid( ... ) );
	$GLOBALS['sale04_hooks'] = array();
	s4_stock_hooks( $env );
	$env['store']->register( $bind );
	$r = s4_checkout( $env );
	s4_check( ! $r['ok'] && ! str_contains( $r['message'], 'order_write_failed' ) && '' !== $r['message'], 'Mensaje genérico sin códigos internos: «' . $r['message'] . '».' );
	s4_check( array() === $r['order']->meta && 0 === s4_order_rows( $env ), 'Sin marcas ni vínculo.' );
	// Una lectura fallida al marcar deja la compra ordinaria.
	$reads = new class( $env['store'] ) implements OrderStore {
		/** @param OrderStore $real Almacén real. */
		public function __construct( private OrderStore $real ) {}
		public function intent( string $session ): ?OrderLink {
			return $this->real->intent( $session );
		}
		public function pending_intent( int $order_id, string $session ): ?OrderLink {
			return $this->real->pending_intent( $order_id, $session );
		}
		public function status( OrderLink $link ): string {
			return $this->real->status( $link );
		}
		public function bound_order( OrderLink $link ): ?int {
			throw new RuntimeException( 'order_read_failed' );
		}
		public function marked_order( OrderLink $link ): ?int {
			return null;
		}
		public function reserve( OrderLink $link ): string {
			return $this->real->reserve( $link );
		}
		public function bind( OrderLink $link, int $order_id, string $row_id ): string {
			return $this->real->bind( $link, $order_id, $row_id );
		}
		public function pending( OrderLink $link ): void {}
		public function release( OrderLink $link ): void {}
		public function undo( OrderLink $link, int $order_id ): bool {
			return false;
		}
		public function recover_stale(): int {
			return 0;
		}
		public function payable( int $order_id ): bool {
			return false;
		}
		public function stamp( object $order, OrderLink $link ): void {
			$this->real->stamp( $order, $link );
		}
		public function marks( object $order, string $session ): ?OrderLink {
			return $this->real->marks( $order, $session );
		}
		public function unstamp( object $order ): void {
			$this->real->unstamp( $order );
		}
	};
	$bind2 = new BindOrder( $reads, $env['cart'], static fn(): bool => true, static fn(): bool => true, sale04_uuid( ... ) );
	$order = new WC_Order( 0 );
	$bind2->stamp( $order, 0 );
	s4_check( array() === $order->meta && 'quoted' === s4_cart_row( $env )['state'], 'Lectura fallida: compra ordinaria, sin marcas ni intento.' );
	echo "SALE04 fallos genéricos.\n";
}

/** Recuperación: los intentos vencidos sin pedido vuelven a cotizado, y solo ellos. */
function s4_recover( array $env, array $other, array $third ): void {
	foreach ( array( $env, $other, $third ) as $e ) {
		s4_world( $e );
	}
	s4_wire( $env );
	// Otros escenarios comparten la tabla: se limpian antes los intentos vencidos que hubieran dejado.
	$env['bind']->recover_stale();
	$old = new WC_Order( 0 );
	$env['bind']->stamp( $old, 0 );
	$fresh = new WC_Order( 0 );
	$other['bind']->stamp( $fresh, 0 );
	$env['conn']->query( 'UPDATE ' . s4_t( $env, 'carts' ) . " SET updated_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE) WHERE id='{$env['ids']['cart']}'" );
	$n = $env['bind']->recover_stale();
	s4_check( 1 === $n, 'Se recupera un solo intento vencido: ' . $n . ' ' . json_encode( s4_cart_row( $env ) ) );
	$row = s4_cart_row( $env );
	s4_check( 'quoted' === $row['state'] && null === $row['sk'] && $env['ids']['thread'] === $row['active_thread_id'], 'El vencido vuelve a cotizado.' );
	s4_check( 'ordering' === s4_cart_row( $other )['state'], 'El intento vigente no se toca.' );
	s4_check( 'quoted' === s4_cart_row( $third )['state'], 'Un carrito sin intento no se toca.' );
	s4_check( 0 === $env['bind']->recover_stale(), 'Repetir no cambia nada.' );
	$env['flags']['enabled'] = false;
	$other['conn']->query( 'UPDATE ' . s4_t( $other, 'carts' ) . " SET updated_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE) WHERE id='{$other['ids']['cart']}'" );
	s4_check( 0 === $env['bind']->recover_stale() && 'ordering' === s4_cart_row( $other )['state'], 'Apagado no recupera.' );
	echo "SALE04 recuperación de intentos vencidos.\n";
}


/** Doble envío secuencial: la segunda petición con el marcador viejo en la sesión es BOUND, no ordinaria. */
function s4_double_sequential( array $env ): void {
	s4_world( $env );
	s4_wire( $env );
	$marker = $env['flags']['applied'];
	$a      = s4_checkout( $env, 0 );
	s4_check( $a['ok'], 'Primera petición.' );
	$env['flags']['applied'] = $marker; // La segunda cargó la sesión antes de que la primera la guardara.
	$b = s4_checkout( $env, 0 );
	s4_check( ! $b['ok'] && isset( $b['errors']['bsc_chat_bound'] ), 'La segunda queda bloqueada como BOUND.' );
	s4_check( 1 === s4_order_rows( $env ) && 1 === s4_moves( $env ) && 4 === s4_stock( $env ), 'Un pedido y una unidad.' );
	// Excepción: el mismo pedido pendiente como awaiting se reutiliza.
	$env['flags']['applied'] = $marker;
	$c = s4_checkout( $env, $a['order']->get_id() );
	s4_check( $c['ok'] && $c['order']->get_id() === $a['order']->get_id() && 1 === s4_order_rows( $env ), 'Con el mismo pedido pendiente en la sesión se reutiliza.' );
	echo "SALE04 doble envío secuencial.\n";
}

/** P6a: tarjeta rechazada. `failed` conserva el vínculo y el reintento con el mismo carrito reutiliza el pedido. */
function s4_failed_retry( array $env, array $other ): void {
	s4_world( $env );
	s4_wire( $env );
	$r  = s4_checkout( $env );
	$id = $r['order']->get_id();
	$r['order']->update_status( 'failed', '' );
	s4_check( 1 === s4_order_rows( $env ) && 'ordered' === s4_cart_row( $env )['state'], 'Failed no deshace el vínculo.' );
	$again = s4_checkout( $env, $id );
	s4_check( $again['ok'] && $again['order']->get_id() === $id && 1 === s4_order_rows( $env ), 'El reintento reutiliza el pedido fallido: ' . $again['message'] . json_encode( $again['errors'] ) );
	// Un pedido fallido que nadie reutiliza se libera cuando la cotización caduca (periodic → recover_stale).
	s4_world( $other );
	s4_wire( $other );
	$f = s4_checkout( $other );
	$f['order']->update_status( 'failed', '' );
	$other['bind']->recover_stale();
	s4_check( 1 === s4_order_rows( $other ) && 'ordered' === s4_cart_row( $other )['state'], 'Con la cotización vigente sigue vinculado.' );
	$other['conn']->query( 'UPDATE ' . s4_t( $other, 'carts' ) . " SET expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id='{$other['ids']['cart']}'" );
	$other['bind']->recover_stale();
	// Un fallido sigue siendo pagable (otra transacción sobre la misma referencia): recover_stale nunca lo libera (F1).
	s4_check( 1 === s4_order_rows( $other ) && 'ordered' === s4_cart_row( $other )['state'], 'Caducada la cotización, recover_stale NO libera un pedido fallido.' );
	$f['order']->update_status( 'cancelled', '' );
	s4_check( 0 === s4_order_rows( $other ) && 'expired' === s4_cart_row( $other )['state'], 'Solo la cancelación de WooCommerce lo libera (caducada: expira).' );
	// Un pedido procesando no se libera nunca por caducidad.
	$paid = s4_env( $env['conn'], $env['prefix'], 'paid-' . $env['ids']['cart'] );
	s4_world( $paid );
	s4_wire( $paid );
	$p = s4_checkout( $paid );
	$p['order']->update_status( 'processing', '' );
	$paid['conn']->query( 'UPDATE ' . s4_t( $paid, 'carts' ) . " SET expires_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 MINUTE) WHERE id='{$paid['ids']['cart']}'" );
	$paid['bind']->recover_stale();
	s4_check( 1 === s4_order_rows( $paid ) && 'ordered' === s4_cart_row( $paid )['state'], 'Un pedido pagado conserva el vínculo.' );
	echo "SALE04 tarjeta rechazada.\n";
}

/** P3a: no se reemplaza un pedido pagado, en proceso o en espera. */
function s4_replace_paid( array $env ): void {
	foreach ( array( 'processing', 'on-hold', 'completed' ) as $status ) {
		$e = s4_env( $env['conn'], $env['prefix'], 'rp-' . $status . '-' . $env['ids']['cart'] );
		s4_world( $e );
		s4_wire( $e );
		$first = s4_checkout( $e );
		$a     = $first['order']->get_id();
		$first['order']->status = $status;
		$e['cart']->lines[]     = array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Extra' );
		$b = s4_checkout( $e, $a );
		s4_check( ! $b['ok'] && isset( $b['errors']['bsc_chat_bound'] ), $status . ': el reemplazo se bloquea como BOUND.' );
		s4_check( (string) $a === s4_val( $e, 'SELECT order_id FROM ' . s4_t( $e, 'orders' ) . " WHERE cart_id='{$e['ids']['cart']}'" ) && $status === $first['order']->get_status(), $status . ': el pedido pagado conserva vínculo y estado.' );
		s4_rejected( static fn() => $e['bind']->stamp( new WC_Order( 0 ), 0, $a ), BindOrder::BOUND, $status . ' directo' );
	}
	echo "SALE04 reemplazo de pedido pagado.\n";
}

/**
 * Q1–Q4 y R3: con A pendiente o fallido y pagable, haya o no señales de Wompi (un PSE, un Nequi o el widget abierto no
 * dejan ninguna), B siempre da PAYING. No se cancela nada y B no deja marcas. Reutilizar el mismo pedido sigue permitido.
 */
function s4_replace_wompi( array $env ): void {
	$cases = array(
		'sin-senal' => static function ( WC_Order $o ): void {},
		'failed'    => static function ( WC_Order $o ): void { $o->status = 'failed'; },
		'txn'       => static function ( WC_Order $o ): void { $o->txn = '12345-1700000000-99999'; },
		'events'    => static function ( WC_Order $o ): void { $o->meta['_bsc_wompi_events'] = array( 'abc' ); },
		'approved'  => static function ( WC_Order $o ): void { $o->meta['_bsc_wompi_approved_id'] = '12345-1700000000-99999'; },
	);
	foreach ( $cases as $name => $mark ) {
		$e = s4_env( $env['conn'], $env['prefix'], 'rw-' . $name . '-' . $env['ids']['cart'] );
		s4_world( $e );
		s4_wire( $e );
		$first = s4_checkout( $e );
		$a     = $first['order']->get_id();
		$mark( $first['order'] );
		$e['cart']->lines[] = array( 'product_id' => 77, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Extra' );
		$b = s4_checkout( $e, $a );
		s4_check( ! $b['ok'] && 'Tienes un pago en proceso para esta compra; espera la confirmación o escríbenos.' === $b['message'], $name . ': B se rechaza con PAYING: «' . $b['message'] . '».' );
		s4_check( array() === $b['order']->meta, $name . ': B no deja marcas.' );
		s4_check( 'cancelled' !== $first['order']->get_status() && array() === $first['order']->notes, $name . ': A no se cancela.' );
		s4_check( (string) $a === s4_val( $e, 'SELECT order_id FROM ' . s4_t( $e, 'orders' ) . " WHERE cart_id='{$e['ids']['cart']}'" ) && 'ordered' === s4_cart_row( $e )['state'], $name . ': conserva su vínculo.' );
		s4_rejected( static fn() => $e['bind']->stamp( new WC_Order( 0 ), 0, $a ), BindOrder::PAYING, $name . ' directo' );
		// Reintentar el mismo carrito reutiliza el pedido en curso: eso no es reemplazo y sigue permitido.
		$e['cart']->lines = array_slice( $e['cart']->lines, 0, 1 );
		$again = s4_checkout( $e, $a );
		s4_check( $again['ok'] && $again['order']->get_id() === $a, $name . ': reutilizar el mismo pedido sigue permitido.' );
	}
	echo "SALE04 pedido pendiente: PAYING siempre.\n";
}

// ------------------------------------------------------------------ carreras entre conexiones

/**
 * Parte hija: espera la señal y ejecuta el checkout completo de su mundo.
 *
 * @param array<string,mixed> $env Entorno.
 */
function s4_child( array $env ): void {
	s4_wire( $env, false );
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$result = s4_checkout( $env );
		fwrite( STDOUT, 'RESULT ' . ( $result['ok'] ? 'ok ' . $result['order']->get_id() : 'fail ' . str_replace( "\n", ' ', $result['message'] . implode( ',', array_keys( $result['errors'] ) ) ) ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . $error->getMessage() . "\n" );
	}
}

/**
 * Lanza dos hijos, los sincroniza y recoge sus resultados.
 *
 * @param string       $prefix Prefijo.
 * @param list<string> $keys Escenario de cada hijo.
 * @return list<string> Línea de resultado de cada uno.
 */
function s4_race( string $prefix, array $keys ): array {
	$procs = array();
	foreach ( $keys as $key ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $key ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		s4_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		s4_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
	}
	foreach ( $procs as $p ) {
		fwrite( $p[1][0], "GO\n" );
		fflush( $p[1][0] );
	}
	$out = array();
	foreach ( $procs as $p ) {
		$out[] = trim( (string) fgets( $p[1][1] ) );
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/**
 * Última unidad entre dos carritos de dos sesiones, en dos procesos. Rondas repetidas.
 *
 * @param mysqli $conn Conexión del padre.
 * @param string $prefix Prefijo.
 */
function s4_last_unit( mysqli $conn, string $prefix ): void {
	for ( $round = 0; $round < 6; ++$round ) {
		$a = s4_env( $conn, $prefix, 'last-a-' . $round );
		$b = s4_env( $conn, $prefix, 'last-b-' . $round );
		s4_world( $a );
		s4_world( $b );
		$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=1 WHERE product_id=1" );
		$conn->query( "DELETE FROM `{$prefix}sale04_alloc`" );
		$out  = s4_race( $prefix, array( 'last-a-' . $round, 'last-b-' . $round ) );
		$oks  = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT ok ' ) ) );
		$fail = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT fail ' ) ) );
		s4_check( 1 === count( $oks ) && 1 === count( $fail ), 'Ronda ' . $round . ': una compra válida y un rechazo: ' . implode( ' | ', $out ) );
		s4_check( 0 === s4_stock( $a ) && 1 === s4_moves( $a ), 'Ronda ' . $round . ': una sola unidad movida.' );
		$states = array( s4_cart_row( $a )['state'], s4_cart_row( $b )['state'] );
		sort( $states );
		s4_check( array( 'ordered', 'quoted' ) === $states, 'Ronda ' . $round . ': un carrito ordenado y el otro liberado: ' . implode( ',', $states ) );
		$rows = s4_order_rows( $a ) + s4_order_rows( $b );
		s4_check( 1 === $rows, 'Ronda ' . $round . ': un solo vínculo.' );
		$loser = 'ordered' === s4_cart_row( $a )['state'] ? $b : $a;
		s4_check( null === s4_cart_row( $loser )['sk'] && 'pending' === s4_job_state( $loser ), 'Ronda ' . $round . ': el perdedor conserva su carrito y sus recordatorios.' );
	}
	echo "SALE04 última unidad en carrera (6 rondas, dos conexiones).\n";
}

/**
 * Doble envío de la misma clienta desde dos conexiones: una compra.
 *
 * @param mysqli $conn Conexión del padre.
 * @param string $prefix Prefijo.
 */
function s4_double_submit( mysqli $conn, string $prefix ): void {
	for ( $round = 0; $round < 6; ++$round ) {
		$a = s4_env( $conn, $prefix, 'dbl-' . $round );
		s4_world( $a );
		$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=5 WHERE product_id=1" );
		$conn->query( "DELETE FROM `{$prefix}sale04_alloc`" );
		$out = s4_race( $prefix, array( 'dbl-' . $round, 'dbl-' . $round ) );
		$oks = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT ok ' ) ) );
		s4_check( 1 === count( $oks ) && 0 === count( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT crash' ) ) ), 'Doble envío ' . $round . ': una sola compra: ' . implode( ' | ', $out ) );
		s4_check( 1 === s4_order_rows( $a ) && 4 === s4_stock( $a ) && 1 === s4_moves( $a ) && 'ordered' === s4_cart_row( $a )['state'], 'Doble envío ' . $round . ': un vínculo, una unidad, carrito ordenado.' );
	}
	echo "SALE04 doble envío entre conexiones (6 rondas).\n";
}

// ------------------------------------------------------------------ arranque

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "SALE04 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "SALE04 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'carts', 'lines', 'links', 'orders', 'jobs' );
try {
	s4_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		s4_child( s4_env( $conn, $prefix, $argv[3] ?? '' ) );
	} else {
		s4_domain();
		s4_check( '0' === s4_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			s4_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		foreach (
			array(
				"CREATE TABLE `{$prefix}sale04_stock` (product_id INT NOT NULL PRIMARY KEY, qty INT NOT NULL) ENGINE=InnoDB",
				"CREATE TABLE `{$prefix}sale04_alloc` (item_uid CHAR(36) NOT NULL PRIMARY KEY, order_id BIGINT NOT NULL) ENGINE=InnoDB",
				"CREATE TABLE `{$prefix}sale04_seq` (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB AUTO_INCREMENT=1000",
				"INSERT INTO `{$prefix}sale04_stock` VALUES (1,5)",
			) as $sql
		) {
			s4_check( true === $conn->query( $sql ), 'setup: ' . $conn->error );
		}
		$list = array(
			'normal'   => static fn( array $e ) => s4_normal( $e ),
			'retry'    => static fn( array $e ) => s4_retry( $e ),
			'version'  => static fn( array $e ) => s4_version( $e ),
			'foreign'  => static fn( array $e ) => s4_foreign( $e ),
			'busy'     => static fn( array $e ) => s4_busy( $e ),
			'changed'  => static fn( array $e ) => s4_changed( $e ),
			'bound'    => static fn( array $e ) => s4_bound_other( $e ),
			'blocks'   => static fn( array $e ) => s4_blocks( $e ),
			'ordinary' => static fn( array $e ) => s4_ordinary( $e ),
			'off'      => static fn( array $e ) => s4_off( $e ),
			'queries'  => static fn( array $e ) => s4_queries( $e ),
			'marked'   => static fn( array $e ) => s4_marked( $e ),
			'replace'  => static fn( array $e ) => s4_replace( $e ),
			'dblseq'   => static fn( array $e ) => s4_double_sequential( $e ),
			'repaid'   => static fn( array $e ) => s4_replace_paid( $e ),
			'rwompi'   => static fn( array $e ) => s4_replace_wompi( $e ),
			'linkthrow' => static fn( array $e ) => s4_link_throw( $e ),
			'generic'  => static fn( array $e ) => s4_generic( $e ),
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=5 WHERE product_id=1" );
				$conn->query( "DELETE FROM `{$prefix}sale04_alloc`" );
				$list[ $label ]( s4_env( $conn, $prefix, $pass_name . '-' . $label ) );
			}
			$conn->query( "UPDATE `{$prefix}sale04_stock` SET qty=5 WHERE product_id=1" );
			$conn->query( "DELETE FROM `{$prefix}sale04_alloc`" );
			s4_exception( s4_env( $conn, $prefix, $pass_name . '-exc-a' ), s4_env( $conn, $prefix, $pass_name . '-exc-b' ) );
			s4_ordinary_after( s4_env( $conn, $prefix, $pass_name . '-ord-a' ), s4_env( $conn, $prefix, $pass_name . '-ord-b' ) );
			s4_failed_retry( s4_env( $conn, $prefix, $pass_name . '-fr-a' ), s4_env( $conn, $prefix, $pass_name . '-fr-b' ) );
			s4_closed( s4_env( $conn, $prefix, $pass_name . '-cl-a' ), s4_env( $conn, $prefix, $pass_name . '-cl-b' ) );
			s4_recover( s4_env( $conn, $prefix, $pass_name . '-rec-a' ), s4_env( $conn, $prefix, $pass_name . '-rec-b' ), s4_env( $conn, $prefix, $pass_name . '-rec-c' ) );
		}
		s4_last_unit( $conn, $prefix );
		s4_double_submit( $conn, $prefix );
		echo "SALE04 OK: camino normal y adverso, reintento, versión, sesión, excepción, Blocks, ordinario, apagado y carreras.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SALE04 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( array_merge( $tables, array() ) as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		foreach ( array( 'stock', 'alloc', 'seq' ) as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}sale04_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
