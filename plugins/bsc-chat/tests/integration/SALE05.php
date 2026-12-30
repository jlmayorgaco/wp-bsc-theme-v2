<?php
/**
 * Confirmación única del pago Wompi (SALE05).
 *
 * Sobre la base desechable, con la pila real de persistencia (ChatStore, ReplyQueue, UnitOfWork, WooOrders de SALE04) y
 * dobles de WooCommerce. El adaptador del libro de pagos (`WooPaid`) es el real, con la base desechable. Datos sintéticos, sin red y sin Wompi.
 * Cada escenario crea sus filas con identificadores propios: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Sales\OnPaid;
use BSC\Chat\Application\Sales\ApprovedCheckout;
use BSC\Chat\Application\Sales\AssistCheckout;
use BSC\Chat\Application\Sales\ConfirmSelection;
use BSC\Chat\Application\Sales\LinkRules;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Sales\ResolveLink;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Db\CartStore;
use BSC\Chat\Infrastructure\Db\CheckoutStore;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Infrastructure\Store\WooPaid;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\PaidLedger;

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

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Superficie mínima de wpdb sobre una conexión real. Registra cada sentencia. */
final class Sale05Db {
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
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[]      = $sql;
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
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Sale05Db::class, 'wpdb' );

/** Pedido de WooCommerce: solo lo que lee el módulo. */
class WC_Order {
	/** @var array<string,mixed> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	public string $txn       = '';
	public string $status    = 'processing';
	public string $method    = 'wompi';
	public string $currency  = 'COP';
	public float $total      = 85000.0;
	public bool $has_paid_at = true;

	/** @param int $id Identificador. */
	public function __construct( public int $id = 0 ) {}

	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}

	/** Número visible. */
	public function get_order_number(): string {
		return (string) $this->id;
	}

	/** Estado. */
	public function get_status(): string {
		return $this->status;
	}

	/** Pasarela. */
	public function get_payment_method(): string {
		return $this->method;
	}

	/** Moneda. */
	public function get_currency(): string {
		return $this->currency;
	}

	/** Total. */
	public function get_total(): float {
		return $this->total;
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?object {
		return $this->has_paid_at ? new DateTimeImmutable( 'now' ) : null;
	}

	/** Transacción registrada. */
	public function get_transaction_id(): string {
		return $this->txn;
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		$this->meta[ $key ] = $value;
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** Guarda. */
	public function save(): int {
		return $this->id;
	}
}

$GLOBALS['sale05_orders'] = array();

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['sale05_orders'][ $id ] ?? null;
}

/** @param array<string,mixed> $args Filtros. @return list<int> */
function wc_get_orders( array $args ): array {
	return array();
}

/** @param string $text Texto. */
function esc_html( string $text ): string {
	return $text;
}

/** Identificador de 36 caracteres, como los de la base. */
function s5_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Almacén de hilos que cambia el hilo justo después de una lectura, como una asesora que escribe a la vez. */
final class Sale05Racy implements ConversationStore {
	public int $bumps = 0;

	/** @param ConversationStore $inner Almacén real. @param int $times Veces que compite. */
	public function __construct( private ConversationStore $inner, public int $times = 0 ) {}

	public function identity( Identity $identity ): Identity {
		return $this->inner->identity( $identity );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->inner->thread( $identity_id, $team_id );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		$read = $this->inner->get( $id, $team_id );
		if ( $this->times > 0 && null !== $read ) {
			// Otra persona escribe y confirma justo después de esta lectura: la copia leída queda desfasada.
			--$this->times;
			++$this->bumps;
			$this->inner->append( $id, $team_id, new Message( $read->sequence_no + 1, 'system', 'event', 'Nota interna de la competencia.', Delivery::Internal ), $read->version );
		}
		return $read;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->inner->save( $thread, $expected, $actor_id );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		return $this->inner->append( $id, $team_id, $message, $expected );
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return $this->inner->messages( $id, $team_id, $after );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		$this->inner->mark_read( $id, $team_id, $agent_id, $sequence );
	}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return $this->inner->read_position( $id, $team_id, $agent_id );
	}
}

/** Almacén cuya primera lectura de `status` llega atrasada: otro proceso ya vinculó el pedido después de ella. */
final class Sale05Lagging implements OrderStore {
	public bool $lag = false;

	/** @param OrderStore $real Almacén verdadero. */
	public function __construct( private OrderStore $real ) {}

	public function intent( string $session ): ?OrderLink {
		return $this->real->intent( $session );
	}

	public function pending_intent( int $order_id, string $session ): ?OrderLink {
		return $this->real->pending_intent( $order_id, $session );
	}

	public function status( OrderLink $link ): string {
		if ( $this->lag ) {
			$this->lag = false;
			return OrderStore::READY;
		}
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
}

/** Libro que devuelve «sin fila» en la primera lectura, como un proceso que leyó antes de que otro vinculara. */
final class Sale05Stale implements PaidLedger {
	public bool $stale = false;

	/** @param PaidLedger $real Libro verdadero. */
	public function __construct( private PaidLedger $real ) {}

	public function order( int $order_id ): ?array {
		return $this->real->order( $order_id );
	}

	public function payment_in_progress( int $order_id ): int {
		return $this->real->payment_in_progress( $order_id );
	}

	public function row( int $order_id ): ?array {
		if ( $this->stale ) {
			$this->stale = false;
			return null;
		}
		return $this->real->row( $order_id );
	}

	public function verify( int $order_id, string $key ): string {
		return $this->real->verify( $order_id, $key );
	}

	public function review( int $order_id, string $reason ): void {
		$this->real->review( $order_id, $reason );
	}

	public function pending( int $limit, int $days ): array {
		return $this->real->pending( $limit, $days );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function s5_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param string $session Clave de sesión. Misma huella que `RedeemCart`. */
function s5_fp( string $session ): string {
	return hash( 'sha256', 'bsc-chat-session|' . $session );
}

/**
 * Pila completa sobre una conexión.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @param string $text Texto de la plantilla `paid.md`.
 * @return array<string,mixed>
 */
function s5_env( mysqli $conn, string $prefix, string $text ): array {
	$db     = new Sale05Db( $conn, $prefix );
	$work   = new UnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$store  = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
	$queue  = new ReplyQueue( $db, $work );
	$flags  = new ArrayObject( array( 'enabled' => true ) );
	$orders = new WooOrders( $db, $work, static fn(): array => array(), static fn(): int => 0, static function ( array $ids ): void {} );
	$copy   = new MarkdownReplies( array( 'messages/es_CO/paid.md' => array( 'text' => $text ) ) );
	$racy   = new Sale05Racy( $store );
	$ledger = new WooPaid( $db, $work );
	$paid   = new OnPaid( $ledger, $orders, $racy, $work, $copy, static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => $flags['enabled'], s5_uuid( ... ) );
	return compact( 'conn', 'prefix', 'db', 'work', 'store', 'queue', 'flags', 'orders', 'copy', 'racy', 'ledger', 'paid', 'crypto' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function s5_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function s5_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Crea el mundo del escenario: hilo con un mensaje de la clienta, carrito cotizado con su línea, enlace y recordatorio, y un
 * pedido pagado con las marcas del chat. Con `rowed` el pedido queda vinculado por el módulo de SALE04.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt `rowed`, `marks`, `human`.
 * @return array<string,mixed>
 */
function s5_world( array $env, array $opt = array() ): array {
	static $n = 0;
	++$n;
	$c        = $env['conn'];
	$store    = $env['store'];
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) . '-' . $n ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Quiero pagar mi pedido', Delivery::Received ), $thread->version );
	if ( ! empty( $opt['human'] ) ) {
		$mine = $thread->take( 7 );
		$store->save( $mine, $thread->version );
	}
	$cart  = s5_uuid();
	$link  = s5_uuid();
	$ok    = $c->query( 'INSERT INTO ' . s5_t( $env, 'carts' ) . " (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$cart}','{$thread->id}','{$thread->id}',1,'quoted','COP',8000000,UNHEX(SHA2('q',256)),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" );
	s5_check( true === $ok, 'carrito: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . s5_t( $env, 'lines' ) . " (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$cart}',0,1,NULL,NULL,1,8000000,8000000)" );
	s5_check( true === $ok, 'línea: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . s5_t( $env, 'links' ) . " (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at,used_at) VALUES ('{$link}','{$thread->id}','{$cart}',1,'checkout',UNHEX(SHA2('{$link}',256)),'applied',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" );
	s5_check( true === $ok, 'enlace: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . s5_t( $env, 'jobs' ) . " (id,dedupe_key,thread_id,kind,purpose,ref_id,version,state,due_at,created_at) VALUES ('{$link}',UNHEX(SHA2('job{$cart}',256)),'{$thread->id}','followup','cart_reminder','{$cart}',1,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 HOUR),UTC_TIMESTAMP(6))" );
	s5_check( true === $ok, 'recordatorio: ' . $c->error );

	$order_id = random_int( 1000000, 900000000 );
	$session  = 'sess-' . $n . '-' . bin2hex( random_bytes( 4 ) );
	$lines    = array(
		array(
			'product_id'   => 1,
			'variation_id' => null,
			'variant_key'  => null,
			'quantity'     => 1,
		),
	);
	$order    = new WC_Order( $order_id );
	$order->txn = 'tx-' . $order_id;
	$order->update_meta_data( '_bsc_wompi_approved_id', $order->txn );
	$order->update_meta_data( '_bsc_wompi_approved_cents', '8500000' );
	$vinc = new OrderLink( $cart, 1, $thread->id, $link, s5_fp( $session ), $lines, 'att-' . $n );
	if ( ! array_key_exists( 'marks', $opt ) || $opt['marks'] ) {
		$env['orders']->stamp( $order, $vinc );
	}
	if ( ! array_key_exists( 'rowed', $opt ) || $opt['rowed'] ) {
		s5_check( OrderStore::WON === $env['orders']->reserve( $vinc ), 'reservar' );
		s5_check( OrderStore::BOUND === $env['orders']->bind( $vinc, $order_id, s5_uuid() ), 'vincular' );
	}
	$GLOBALS['sale05_orders'][ $order_id ] = $order;
	return array(
		'order'    => $order,
		'id'       => $order_id,
		'thread'   => $thread->id,
		'cart'     => $cart,
		'link'     => $vinc,
	);
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. @return list<Message> */
function s5_bot_messages( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_jobs( array $env, array $w ): int {
	return (int) s5_val( $env, 'SELECT COUNT(*) FROM ' . s5_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_rows( array $env, array $w ): int {
	return (int) s5_val( $env, 'SELECT COUNT(*) FROM ' . s5_t( $env, 'orders' ) . " WHERE order_id={$w['id']}" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_key( array $env, array $w ): ?string {
	return s5_val( $env, 'SELECT LOWER(HEX(verified_payment_key)) FROM ' . s5_t( $env, 'orders' ) . " WHERE order_id={$w['id']}" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_cart_state( array $env, array $w ): string {
	return (string) s5_val( $env, 'SELECT state FROM ' . s5_t( $env, 'carts' ) . " WHERE id='{$w['cart']}'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_reminder( array $env, array $w ): string {
	return (string) s5_val( $env, 'SELECT state FROM ' . s5_t( $env, 'jobs' ) . " WHERE ref_id='{$w['cart']}'" );
}

/** @param array<string,mixed> $env Entorno. @param array<string,mixed> $w Mundo. */
function s5_review( array $env, array $w ): string {
	return (string) s5_val( $env, 'SELECT requires_review FROM ' . s5_t( $env, 'orders' ) . " WHERE order_id={$w['id']}" );
}

/** @param array<string,mixed> $env Entorno. @return int Escrituras de esta conexión desde `s5_mark`. */
function s5_writes( array $env ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return int Sentencias sobre el chat desde `s5_mark`. */
function s5_chat_queries( array $env ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( str_contains( $sql, 'bsc_chat_' ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return array<string,mixed> Entorno con la marca en el registro actual. */
function s5_mark( array $env ): array {
	$env['mark'] = count( $env['db']->log );
	return $env;
}

/** @param array<string,mixed> $env Entorno. @return int Unidades del inventario del tema (doble). */
function s5_stock( array $env ): int {
	return (int) s5_val( $env, 'SELECT qty FROM `' . $env['prefix'] . 'sale05_stock` WHERE product_id=1' );
}

/** @param array<string,mixed> $env Entorno. @return bool Si alguna sentencia tocó el inventario. */
function s5_touched_stock( array $env ): bool {
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( str_contains( $sql, 'sale05_stock' ) || str_contains( $sql, 'stock' ) ) {
			return true;
		}
	}
	return false;
}

// ------------------------------------------------------------------ escenarios

/** Ejercita las transacciones reales de cotización y enlace, sin transporte ni tienda externos. */
function s5_checkout( array $env ): void {
	$clock = new class() implements \BSC\Chat\Ports\Clock {
		public function now(): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		}
	};
	$catalog = new class() implements \BSC\Chat\Ports\Catalog {
		public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
			return new ProductOffer( 1, null, null, 'web', true, new Money( 4800000, 'COP' ), 'Protector solar', 'https://example.test/protector' );
		}
	};
	$store = $env['store'];
	$work = $env['work'];
	$db = $env['db'];
	$carts = new CartStore( $db, $work, new AuditStore( $db, $work ), static fn(): array => array( 'label' => 'Protector solar', 'url' => 'https://example.test/protector' ) );
	$checkout = new CheckoutStore( $db, $work, $store, $carts, $env['crypto'] );
	$rules = new LinkRules( $catalog, $clock, static fn(): bool => true, static fn(): bool => false, static fn(): bool => true );
	$guard = new GroundingGuard();
	$sale = new AssistCheckout(
		new ConfirmSelection( $carts, $catalog, $store, $clock, static fn(): bool => true, static fn(): bool => false ),
		new QuoteCart( $catalog, $carts, static fn(): bool => true, s5_uuid( ... ) ),
		$store, $work, new MarkdownReplies( require __DIR__ . '/../../generated/copy.php' ), $clock,
		static fn(): AutonomyLevel => AutonomyLevel::Drafted,
		static fn( string $draft, array $results ): bool => $guard->check( $draft, $results )['ok'],
		static function (): void {}, $env['queue']->enqueue_bot( ... ),
		new ApprovedCheckout( $checkout, $store, $rules, $clock, s5_uuid( ... ) )
	);
	$identity = $store->identity( new Identity( 'web', 'bsc-web', bin2hex( random_bytes( 16 ) ) ) );
	$t = $store->thread( $identity->id, 1 );
	$text = 'Cotízame un protector solar';
	$t = $store->append( $t->id, 1, new Message( 1, 'customer', 'text', $text, Delivery::Received ), $t->version );
	$result = $sale->handle( $t->id, 1, $t->generation, $t->version, $text, array( 'quote' => array( array( 'product_id' => 1, 'quantity' => 1 ) ) ) );
	s5_check( 'proposed' === $result['status'], 'La cotización se guarda con su propuesta de entrega. ' . $result['reason'] );
	$table = s5_t( $env, 'messages' );
	$db->query( "UPDATE {$table} SET delivery='accepted' WHERE thread_id='{$t->id}' AND author='bot' AND delivery='pending'" );
	$t = $store->get( $t->id, 1 );
	$t = $store->append( $t->id, 1, new Message( $t->sequence_no + 1, 'customer', 'text', 'Sí', Delivery::Received ), $t->version );
	$result = $sale->handle( $t->id, 1, $t->generation, $t->version, 'Sí' );
	s5_check( 'approved' === $result['status'], 'La aprobación y el enlace se confirman juntos. ' . $result['reason'] );
	$again = $sale->handle( $t->id, 1, $t->generation, $t->version, 'Sí' );
	s5_check( 'discarded' === $again['status'], 'Una repetición vieja no prepara otro enlace.' );
	$t = $store->get( $t->id, 1 );
	$history = $store->messages( $t->id, 1, 0 );
	$message = end( $history );
	$jobs = s5_t( $env, 'jobs' );
	s5_check( 'link' === $message->kind && 36 === strlen( $message->body ) && 1 === (int) s5_val( $env, "SELECT COUNT(*) FROM {$jobs} j JOIN {$table} m ON m.id=j.ref_id WHERE j.thread_id='{$t->id}' AND j.purpose='service' AND m.kind='link'" ), 'Solo se encola una referencia.' );
	$resolver = new ResolveLink( $checkout, $work, $rules, $clock, 'https://example.test/bsc-compra/' );
	$wire = $resolver->handle( new MessageDeliveryContext( $t, $identity, $message, $t->generation, null, false, 'service', array(), array() ) );
	s5_check( 1 === preg_match( '~^Enlace de compra BSC: https://example.test/bsc-compra/[a-f0-9]{64}$~D', $wire ), 'Formato compatible con el botón del chat web.' );
}

/** Camino normal: una confirmación, un mensaje encolado de forma duradera y un registro. */
function s5_normal( array $env ): void {
	$w     = s5_world( $env );
	s5_check( ! $env['paid']->confirmed_for( $w['thread'], 1, $w['id'] ), 'La marca de Woo sola no da acceso al alta.' );
	$stock = s5_stock( $env );
	$env   = s5_mark( $env );
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Camino normal: enviado.' );
	s5_check( $env['paid']->confirmed_for( $w['thread'], 1, $w['id'] ), 'Cobro conciliado en el hilo correcto.' );
	s5_check( ! $env['paid']->confirmed_for( 'otro', 1, $w['id'] ) && ! $env['paid']->confirmed_for( $w['thread'], 2, $w['id'] ), 'Sin alta entre hilos o equipos.' );
	$w['order']->update_meta_data( '_bsc_wompi_approved_cents', '1' );
	s5_check( ! $env['paid']->confirmed_for( $w['thread'], 1, $w['id'] ), 'Una modificación del importe invalida la autorización.' );
	$w['order']->update_meta_data( '_bsc_wompi_approved_cents', '8500000' );
	$bot = s5_bot_messages( $env, $w );
	s5_check( 1 === count( $bot ) && 1 === s5_jobs( $env, $w ) && 1 === s5_rows( $env, $w ), 'Un mensaje, un trabajo y un registro.' );
	s5_check( str_contains( $bot[0]->body, '#' . $w['id'] ) && Delivery::Pending === $bot[0]->delivery, 'El texto lleva el pedido y queda pendiente de entrega.' );
	s5_check( 1 === preg_match( '/^[0-9a-f]{64}$/D', (string) s5_key( $env, $w ) ), 'La verificación queda guardada.' );
	s5_check( 'pending' === s5_val( $env, 'SELECT state FROM ' . s5_t( $env, 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" ), 'El trabajo está en la cola duradera.' );
	s5_check( 'ordered' === s5_cart_state( $env, $w ) && '0' === s5_review( $env, $w ), 'El carrito sigue ordenado y sin revisión.' );
	s5_check( ! preg_match( '/(llegar[aá]|enviaremos|despacharemos|ma[ñn]ana|\d+\s*(d[ií]as|horas)|el \d{1,2} de)/iu', $bot[0]->body ), 'Sin promesas de fecha de envío.' );
	s5_check( ! str_contains( $bot[0]->body, 'inventario' ), 'Sin revisión de stock el texto no la menciona.' );
	s5_check( $stock === s5_stock( $env ) && ! s5_touched_stock( $env ), 'Inventario intacto.' );
	echo "SALE05 camino normal.\n";
}

/** El mismo aviso repetido, o aprobaciones idénticas, no repite mensaje, trabajo ni registro. */
function s5_repeat( array $env ): void {
	$w = s5_world( $env );
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Primera.' );
	$key = s5_key( $env, $w );
	for ( $i = 0; $i < 3; ++$i ) {
		s5_check( OnPaid::DUPLICATE === $env['paid']->handle( $w['id'] ), 'Repetición ' . $i . ': duplicado.' );
	}
	s5_check( 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && 1 === s5_rows( $env, $w ) && $key === s5_key( $env, $w ), 'Un mensaje, un trabajo, un registro y la misma clave.' );
	echo "SALE05 aviso repetido.\n";
}

/** Pasarela, estado, moneda, monto y transacción incompatibles no acreditan pago ni escriben nada. */
function s5_mismatch( array $env ): void {
	$cases = array(
		'pasarela'          => static function ( WC_Order $o ): void {
			$o->method = 'cod';
		},
		'moneda'            => static function ( WC_Order $o ): void {
			$o->currency = 'USD';
		},
		'monto'             => static function ( WC_Order $o ): void {
			$o->update_meta_data( '_bsc_wompi_approved_cents', '8400000' );
		},
		'sin monto'         => static function ( WC_Order $o ): void {
			$o->delete_meta_data( '_bsc_wompi_approved_cents' );
		},
		'total cero'        => static function ( WC_Order $o ): void {
			$o->total = 0.0;
		},
		'pendiente'         => static function ( WC_Order $o ): void {
			$o->status = 'pending';
		},
		'fallido'           => static function ( WC_Order $o ): void {
			$o->status = 'failed';
		},
		'cancelado'         => static function ( WC_Order $o ): void {
			$o->status = 'cancelled';
		},
		'sin fecha de pago' => static function ( WC_Order $o ): void {
			$o->has_paid_at = false;
		},
		'sin aprobación'    => static function ( WC_Order $o ): void {
			$o->delete_meta_data( '_bsc_wompi_approved_id' );
		},
		'otra transacción'  => static function ( WC_Order $o ): void {
			$o->txn = 'tx-otra';
		},
		'reembolsado'       => static function ( WC_Order $o ): void {
			$o->status = 'refunded';
		},
	);
	foreach ( $cases as $label => $break ) {
		$w = s5_world( $env );
		$break( $w['order'] );
		$e = s5_mark( $env );
		s5_check( OnPaid::UNPAID === $e['paid']->handle( $w['id'] ), $label . ': no acredita el pago.' );
		s5_check( 0 === s5_writes( $e ) && 0 === s5_chat_queries( $e ), $label . ': ni una sentencia sobre el chat.' );
		s5_check( 0 === count( s5_bot_messages( $env, $w ) ) && 0 === s5_jobs( $env, $w ) && null === s5_key( $env, $w ), $label . ': sin mensaje, trabajo ni verificación.' );
	}
	// Un monto igual al total sí pasa, y las pasarelas compatibles de Wompi también.
	$w = s5_world( $env );
	$w['order']->update_meta_data( '_bsc_wompi_approved_cents', '8500000' );
	$w['order']->method = 'wompi_wwp';
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Monto igual y pasarela wompi_wwp: se acredita.' );
	echo "SALE05 pasarela, estado, moneda y monto incompatibles.\n";
}

/** Un pedido sin marcas del chat se ignora sin tocar las tablas del chat. */
function s5_ordinary( array $env ): void {
	$w = s5_world( $env, array( 'marks' => false, 'rowed' => false ) );
	$e = s5_mark( $env );
	s5_check( OnPaid::IGNORED === $e['paid']->handle( $w['id'] ), 'Sin marcas: ignorado.' );
	s5_check( 0 === s5_writes( $e ) && 0 === s5_chat_queries( $e ), 'Sin marcas: cero sentencias del chat.' );
	s5_check( OnPaid::IGNORED === $e['paid']->handle( 987654321 ), 'Un pedido que no existe: ignorado.' );
	s5_check( 0 === count( s5_bot_messages( $env, $w ) ) && 0 === s5_jobs( $env, $w ) && 'quoted' === s5_cart_state( $env, $w ), 'Nada cambia.' );
	echo "SALE05 pedido ordinario ignorado.\n";
}

/** Marcas sin fila (pagado tarde tras cancelar): se reconstruye el vínculo, el carrito pasa a ordenado y no se duplica. */
function s5_rebuild( array $env ): void {
	$w = s5_world( $env, array( 'rowed' => false ) );
	s5_check( 0 === s5_rows( $env, $w ) && 'quoted' === s5_cart_state( $env, $w ) && 'pending' === s5_reminder( $env, $w ), 'Punto de partida: sin fila y cotizado.' );
	$stock = s5_stock( $env );
	$e     = s5_mark( $env );
	s5_check( OnPaid::SENT === $e['paid']->handle( $w['id'] ), 'Reconstruido y avisado.' );
	s5_check( 1 === s5_rows( $env, $w ) && 'ordered' === s5_cart_state( $env, $w ), 'Una fila y el carrito ordenado.' );
	s5_check( 'cancelled' === s5_reminder( $env, $w ), 'Los recordatorios se cancelan.' );
	s5_check( 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && null !== s5_key( $env, $w ), 'Un mensaje, un trabajo y la clave.' );
	s5_check( $w['thread'] === s5_val( $env, 'SELECT thread_id FROM ' . s5_t( $env, 'orders' ) . " WHERE order_id={$w['id']}" ), 'La fila toma el hilo de las marcas.' );
	s5_check( $stock === s5_stock( $env ) && ! s5_touched_stock( $e ), 'Inventario intacto.' );
	for ( $i = 0; $i < 2; ++$i ) {
		s5_check( OnPaid::DUPLICATE === $env['paid']->handle( $w['id'] ), 'Repetir no duplica.' );
	}
	s5_check( 1 === s5_rows( $env, $w ) && 1 === count( s5_bot_messages( $env, $w ) ), 'Sigue habiendo una fila y un mensaje.' );
	echo "SALE05 vínculo reconstruido desde las marcas.\n";
}

/** Otra cotización o versión: revisión, sin mensaje, sin clave y sin tocar el carrito. */
function s5_conflict( array $env ): void {
	// a) El pedido dice otra versión que su fila.
	$w = s5_world( $env );
	$w['order']->update_meta_data( '_bsc_chat_cart_version', '2' );
	$e = s5_mark( $env );
	s5_check( OnPaid::REVIEW === $e['paid']->handle( $w['id'] ), 'Versión distinta de la fila: revisión.' );
	s5_check( 0 === count( s5_bot_messages( $env, $w ) ) && 0 === s5_jobs( $env, $w ) && null === s5_key( $env, $w ), 'a) sin mensaje, trabajo ni clave.' );
	s5_check( '1' === s5_review( $env, $w ) && 'ordered' === s5_cart_state( $env, $w ), 'a) la fila queda en revisión y el carrito no se toca.' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 1 === count( array_filter( $w['order']->notes, static fn( string $n ): bool => str_contains( $n, 'revisión' ) ) ), 'a) repetir no repite la nota.' );
	// b) Sin fila, y la cotización ya es de otra versión.
	$w = s5_world( $env, array( 'rowed' => false ) );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'carts' ) . " SET version=2 WHERE id='{$w['cart']}'" );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ), 'b) cotización de otra versión: revisión.' );
	s5_check( 0 === s5_rows( $env, $w ) && 'quoted' === s5_cart_state( $env, $w ) && 0 === s5_jobs( $env, $w ) && 'pending' === s5_reminder( $env, $w ), 'b) sin fila, sin mensaje y sin tocar el carrito.' );
	s5_check( '' !== (string) $w['order']->get_meta( '_bsc_chat_review' ), 'b) el pedido queda marcado para revisión.' );
	// c) Sin fila, y la cotización vencida.
	$w = s5_world( $env, array( 'rowed' => false ) );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'carts' ) . " SET state='expired',active_thread_id=NULL WHERE id='{$w['cart']}'" );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 0 === s5_rows( $env, $w ) && 0 === s5_jobs( $env, $w ), 'c) cotización vencida: revisión sin efectos.' );
	// d) Esa cotización ya tiene otro pedido.
	$w     = s5_world( $env );
	$other = s5_world( $env, array( 'rowed' => false, 'marks' => false ) );
	$stray = $other['order'];
	$stray->meta = array();
	$env['orders']->stamp( $stray, $w['link'] );
	$stray->update_meta_data( '_bsc_wompi_approved_id', $stray->txn );
	$stray->update_meta_data( '_bsc_wompi_approved_cents', '8500000' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $other['id'] ), 'd) otro pedido pagado por la misma cotización: revisión.' );
	s5_check( 0 === s5_rows( $env, $other ) && 0 === s5_jobs( $env, $other ) && 1 === s5_rows( $env, $w ), 'd) el vínculo del primero no se toca y el segundo no entra.' );
	// e) Un intento de otro pedido en curso sobre esa cotización.
	$w       = s5_world( $env, array( 'rowed' => false ) );
	$intent  = $w['link']->attempt( 'att-otro' );
	s5_check( OrderStore::WON === $env['orders']->reserve( $intent ), 'e) intento ajeno.' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 0 === s5_rows( $env, $w ) && 'ordering' === s5_cart_state( $env, $w ), 'e) intento ajeno en curso: revisión sin tocar nada.' );
	echo "SALE05 versión o cotización distinta va a revisión.\n";
}

/** Dos aprobaciones diferentes exigen revisión y no emiten otro aviso. */
function s5_two_approvals( array $env ): void {
	$w = s5_world( $env );
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Primera aprobación.' );
	$key = s5_key( $env, $w );
	$w['order']->txn = 'tx-segunda';
	$w['order']->update_meta_data( '_bsc_wompi_approved_id', 'tx-segunda' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ), 'Segunda aprobación distinta: revisión.' );
	s5_check( 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && $key === s5_key( $env, $w ) && '1' === s5_review( $env, $w ), 'Sin otro aviso, la clave original y revisión.' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 1 === count( s5_bot_messages( $env, $w ) ), 'En revisión no vuelve a avisar.' );
	// Un pedido que el tema ya marcó con dos aprobaciones también va a revisión sin aviso.
	$w = s5_world( $env );
	$w['order']->update_meta_data( '_bsc_payment_review_required', 'multiple_approved_transactions' );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 0 === s5_jobs( $env, $w ) && null === s5_key( $env, $w ), 'Revisión de pago del tema: sin aviso ni clave.' );
	// Una fila que una asesora aún no revisa no avisa aunque la aprobación sea la misma.
	$w = s5_world( $env );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . " SET requires_review=1 WHERE order_id={$w['id']}" );
	s5_check( OnPaid::REVIEW === $env['paid']->handle( $w['id'] ) && 0 === s5_jobs( $env, $w ) && null === s5_key( $env, $w ), 'Fila en revisión: sin aviso ni clave.' );
	echo "SALE05 dos aprobaciones diferentes.\n";
}

/** Con revisión de stock el texto lo dice y no habla de despacho. */
function s5_stock_review( array $env ): void {
	$w = s5_world( $env );
	$w['order']->update_meta_data( '_bsc_stock_review_required', 'Sin existencias suficientes' );
	$w['order']->status = 'on-hold';
	$stock              = s5_stock( $env );
	$e                  = s5_mark( $env );
	s5_check( OnPaid::SENT === $e['paid']->handle( $w['id'] ), 'Revisión de stock: se avisa.' );
	$bot = s5_bot_messages( $env, $w );
	s5_check( 1 === count( $bot ) && str_contains( $bot[0]->body, 'revisando el inventario' ), 'El texto dice que se revisa el inventario.' );
	s5_check( ! preg_match( '/(despach|ya sali|en camino|llegar[aá]|enviaremos)/iu', $bot[0]->body ), 'No se presenta como despacho ni promete fecha.' );
	s5_check( '0' === s5_review( $env, $w ) && $stock === s5_stock( $e ) && ! s5_touched_stock( $e ), 'El módulo no cambia la revisión ni el inventario del tema.' );
	echo "SALE05 pago con revisión de stock.\n";
}

/** Con una asesora activa queda una sugerencia interna, sin trabajo de entrega. */
function s5_advisor( array $env ): void {
	$w = s5_world( $env, array( 'human' => true ) );
	s5_check( OnPaid::SUGGESTED === $env['paid']->handle( $w['id'] ), 'Asesora activa: sugerencia.' );
	$all = $env['store']->messages( $w['thread'], 1, 0 );
	$sug = array_values( array_filter( $all, static fn( Message $m ): bool => 'system' === $m->author && str_starts_with( $m->body, 'Sugerencia: ' ) ) );
	s5_check( 1 === count( $sug ) && Delivery::Internal === $sug[0]->delivery && 0 === count( s5_bot_messages( $env, $w ) ) && 0 === s5_jobs( $env, $w ), 'Una sugerencia interna y ningún envío.' );
	s5_check( null !== s5_key( $env, $w ) && OnPaid::DUPLICATE === $env['paid']->handle( $w['id'] ), 'La clave queda y repetir no duplica.' );
	s5_check( 1 === count( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'system' === $m->author && str_starts_with( $m->body, 'Sugerencia: ' ) ) ), 'Sigue habiendo una sola sugerencia.' );
	echo "SALE05 asesora activa: sugerencia.\n";
}

/** Módulo apagado: inerte, sin una sola sentencia. */
function s5_off( array $env ): void {
	$w                       = s5_world( $env, array( 'rowed' => false ) );
	$env['flags']['enabled'] = false;
	$e                       = s5_mark( $env );
	s5_check( OnPaid::OFF === $e['paid']->handle( $w['id'] ), 'Apagado.' );
	s5_check( 0 === count( $e['db']->log ) - $e['mark'] && 0 === s5_rows( $env, $w ) && 'quoted' === s5_cart_state( $env, $w ) && 0 === s5_jobs( $env, $w ), 'Apagado: ninguna sentencia ni efecto.' );
	$env['flags']['enabled'] = true;
	echo "SALE05 módulo apagado.\n";
}

/** Si el hilo cambia entre la lectura y el mensaje, se relee y se avisa una sola vez; si no cede, nada queda a medias. */
function s5_race_thread( array $env ): void {
	$w                  = s5_world( $env );
	$env['racy']->times = 1;
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Tras una competencia se reintenta y se avisa.' );
	s5_check( 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && 1 === $env['racy']->bumps, 'Un solo mensaje y un solo trabajo.' );
	$w                  = s5_world( $env );
	$env['racy']->times = 9;
	$failed             = false;
	try {
		$env['paid']->handle( $w['id'] );
	} catch ( DomainException $error ) {
		$failed = true;
	}
	$env['racy']->times = 0;
	s5_check( $failed && null === s5_key( $env, $w ) && 0 === count( s5_bot_messages( $env, $w ) ) && 0 === s5_jobs( $env, $w ), 'Sin ceder: se revierte la clave y no queda mensaje a medias.' );
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ) && 1 === count( s5_bot_messages( $env, $w ) ), 'El siguiente aviso recupera el envío.' );
	echo "SALE05 competencia sobre el hilo.\n";
}

/** Sin plantilla no se acredita: nada queda a medias y el siguiente aviso lo reintenta. */
function s5_copy_missing( array $env ): void {
	$w     = s5_world( $env );
	$empty = new MarkdownReplies( array() );
	$paid  = new OnPaid( $env['ledger'], $env['orders'], $env['store'], $env['work'], $empty, static fn( Conversation $t ) => $env['queue']->enqueue_bot( $t ), static fn(): bool => true, s5_uuid( ... ) );
	$threw = false;
	try {
		$paid->handle( $w['id'] );
	} catch ( Throwable $error ) {
		$threw = true;
	}
	s5_check( $threw && null === s5_key( $env, $w ) && 0 === s5_jobs( $env, $w ), 'Sin plantilla: lanza y no deja clave ni trabajo.' );
	s5_check( OnPaid::SENT === $env['paid']->handle( $w['id'] ), 'Con la plantilla el aviso sale.' );
	echo "SALE05 plantilla ausente.\n";
}

/** La fila sin hilo (supresión) verifica el pago pero no envía nada. */
function s5_no_thread( array $env ): void {
	$w = s5_world( $env );
	$env['conn']->query( 'DELETE FROM ' . s5_t( $env, 'threads' ) . " WHERE id='{$w['thread']}'" );
	s5_check( OnPaid::VERIFIED === $env['paid']->handle( $w['id'] ), 'Sin hilo: verificado sin aviso.' );
	s5_check( null !== s5_key( $env, $w ) && 0 === s5_jobs( $env, $w ) && OnPaid::DUPLICATE === $env['paid']->handle( $w['id'] ), 'La clave queda y repetir no hace nada.' );
	echo "SALE05 hilo ausente.\n";
}

/** Otro proceso vinculó el pedido entre la lectura y la reserva: no es un conflicto, se continúa sin revisión. */
function s5_lagged( array $env ): void {
	$w      = s5_world( $env );
	$lag    = new Sale05Lagging( $env['orders'] );
	$stale  = new Sale05Stale( $env['ledger'] );
	$copy   = $env['copy'];
	$paid   = new OnPaid( $stale, $lag, $env['store'], $env['work'], $copy, static fn( Conversation $t ) => $env['queue']->enqueue_bot( $t ), static fn(): bool => true, s5_uuid( ... ) );
	$stale->stale = true;
	$lag->lag     = true;
	s5_check( OnPaid::SENT === $paid->handle( $w['id'] ), 'Lectura atrasada: se avisa sin pedir revisión.' );
	s5_check( '0' === s5_review( $env, $w ) && '' === (string) $w['order']->get_meta( '_bsc_chat_review' ) && 1 === s5_rows( $env, $w ) && 1 === count( s5_bot_messages( $env, $w ) ), 'Sin revisión, una fila y un mensaje.' );
	echo "SALE05 lectura atrasada.\n";
}

/** Las dos secciones que ve la clienta pasan por el `GroundingGuard` real, sin dinero, plazos ni promesas. */
function s5_guard( string $template ): void {
	$guard = new GroundingGuard();
	preg_match_all( '/^@@ (\w+)\n(.*?)(?=^@@|\z)/ms', $template, $sections, PREG_SET_ORDER );
	$seen = array();
	foreach ( $sections as $section ) {
		if ( 'suggestion' === $section[1] ) {
			continue;
		}
		// «Quedó confirmado» es un estado: lo envía el servidor (`OnPaid`) tras leer el pago, así que el hecho del pedido acompaña al texto.
		$facts = array( array( 'items' => array( array( 'ref' => 'o1', 'kind' => 'order', 'label' => 'Pedido', 'text' => 'Pedido #1234', 'order_number' => '1234', 'order_state' => array( 'confirmed' ) ) ) ) );
		$draft = str_replace( '{{order}}', '#1234', trim( $section[2] ) );
		s5_check( ! $guard->check( $draft, $facts )['ok'], 'No se anuncia el pago solo por tener un pedido confirmado.' );
		$facts[0]['items'][0]['order_state'][] = 'paid';
		$check = $guard->check( $draft, $facts );
		s5_check( $check['ok'], 'GroundingGuard ' . $section[1] . ': ' . implode( ',', $check['violations'] ) );
		$seen[] = $section[1];
	}
	sort( $seen );
	s5_check( array( 'confirmed', 'review' ) === $seen, 'GroundingGuard: las dos secciones de la clienta.' );
}

/** Pedido en espera de aviso para el barrido: se aíslan las filas ajenas de otros escenarios. */
function s5_isolate( array $env ): void {
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . ' SET requires_review=1 WHERE verified_payment_key IS NULL' );
}

/**
 * El tema no vuelve a emitir el hook si `handle()` falla: el barrido reintenta, avisa una sola vez y no repite.
 * Cubre un fallo antes y después de reconstruir el vínculo, y el retiro y la restauración de la plantilla.
 */
function s5_sweep( array $env ): void {
	foreach ( array( true, false ) as $rowed ) {
		s5_isolate( $env );
		$w     = s5_world( $env, array( 'rowed' => $rowed ) );
		$empty = new MarkdownReplies( array() );
		$broke = new OnPaid( $env['ledger'], $env['orders'], $env['store'], $env['work'], $empty, static fn( Conversation $t ) => $env['queue']->enqueue_bot( $t ), static fn(): bool => true, s5_uuid( ... ) );
		$lbl   = $rowed ? 'con fila' : 'sin fila';
		$threw = false;
		try {
			$broke->handle( $w['id'] );
		} catch ( Throwable $error ) {
			$threw = true;
		}
		s5_check( $threw && null === s5_key( $env, $w ) && 0 === s5_jobs( $env, $w ), $lbl . ': sin plantilla falla sin clave ni trabajo.' );
		// Tras bind la fila queda: el barrido la encuentra aunque el hook no vuelva.
		s5_check( 1 === s5_rows( $env, $w ) && 'ordered' === s5_cart_state( $env, $w ), $lbl . ': la fila y el carrito ordenado quedan.' );
		$out = $broke->sweep( 50 );
		s5_check( 1 <= ( $out['failed'] ?? 0 ) && 0 === s5_jobs( $env, $w ) && null === s5_key( $env, $w ), $lbl . ': el barrido sin plantilla no avisa ni verifica.' );
		$out = $env['paid']->sweep( 50 );
		s5_check( 1 === ( $out[ OnPaid::SENT ] ?? 0 ) && 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && null !== s5_key( $env, $w ), $lbl . ': restaurada la plantilla, el barrido avisa una vez: ' . json_encode( $out ) );
		$out = $env['paid']->sweep( 50 );
		s5_check( array() === $out && 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ), $lbl . ': un segundo barrido no encuentra ni repite nada.' );
	}
	// Filtros: pedido pendiente de pago, revisión, fila antigua y módulo apagado no entran al barrido.
	s5_isolate( $env );
	$pending = s5_world( $env );
	$pending['order']->has_paid_at = false;
	$reviewed = s5_world( $env );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . " SET requires_review=1 WHERE order_id={$reviewed['id']}" );
	$old = s5_world( $env );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . " SET updated_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 15 DAY) WHERE order_id={$old['id']}" );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . " SET requires_review=0 WHERE order_id={$pending['id']}" );
	s5_check( array() === $env['ledger']->pending( 50, 14 ), 'El barrido ignora pedidos sin pago, en revisión y de hace 15 días.' );
	$env['conn']->query( 'UPDATE ' . s5_t( $env, 'orders' ) . " SET updated_at=UTC_TIMESTAMP(6) WHERE order_id={$old['id']}" );
	$ready = s5_world( $env );
	$env['flags']['enabled'] = false;
	$e                       = s5_mark( $env );
	s5_check( array() === $e['paid']->sweep( 50 ) && 0 === count( $e['db']->log ) - $e['mark'], 'Apagado: el barrido no hace ni una sentencia.' );
	$env['flags']['enabled'] = true;
	$out                     = $env['paid']->sweep( 1 );
	s5_check( 1 === array_sum( $out ) && 1 === s5_jobs( $env, $ready ) + s5_jobs( $env, $old ), 'El límite se respeta.' );
	foreach ( array( 0, 201 ) as $bad ) {
		$threw = false;
		try {
			$env['paid']->sweep( $bad );
		} catch ( InvalidArgumentException $error ) {
			$threw = true;
		}
		s5_check( $threw, 'Límite inválido ' . $bad . '.' );
	}
	echo "SALE05 barrido de avisos pendientes.\n";
}

// ------------------------------------------------------------------ carreras entre conexiones

/**
 * Parte hija: reconstruye su pila, espera la señal y confirma el pago de su pedido.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $w Mundo serializado por el padre.
 */
function s5_child( array $env, array $w ): void {
	$order      = new WC_Order( (int) $w['id'] );
	$order->txn = 'tx-' . $w['id'];
	$order->update_meta_data( '_bsc_wompi_approved_id', $order->txn );
	$order->update_meta_data( '_bsc_wompi_approved_cents', '8500000' );
	foreach ( (array) $w['marks'] as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['sale05_orders'][ $order->id ] = $order;
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$result = $env['paid']->handle( $order->id );
		fwrite( STDOUT, 'RESULT ' . $result . ( OnPaid::REVIEW === $result ? ' (' . $order->get_meta( '_bsc_chat_review' ) . ')' : '' ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Lanza dos hijos sobre el mismo pedido, los sincroniza y recoge sus resultados.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $w Mundo.
 * @return list<string> Línea de resultado de cada uno.
 */
function s5_race( string $prefix, array $w ): array {
	$payload = json_encode(
		array(
			'id'    => $w['id'],
			'marks' => $w['order']->meta,
		),
		JSON_THROW_ON_ERROR
	);
	$procs   = array();
	for ( $i = 0; $i < 2; ++$i ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		s5_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		s5_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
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
 * Dos procesos confirman el mismo pago a la vez, con fila y sin fila: un mensaje, un trabajo, un registro.
 *
 * @param array<string,mixed> $env Entorno del padre.
 * @param string              $prefix Prefijo.
 */
function s5_concurrent( array $env, string $prefix ): void {
	foreach ( array( true, false ) as $rowed ) {
		for ( $round = 0; $round < 5; ++$round ) {
			$w   = s5_world( $env, array( 'rowed' => $rowed ) );
			$out = s5_race( $prefix, $w );
			$ok  = array_values( array_filter( $out, static fn( string $l ): bool => 'RESULT ' . OnPaid::SENT === $l ) );
			$dup = array_values( array_filter( $out, static fn( string $l ): bool => 'RESULT ' . OnPaid::DUPLICATE === $l ) );
			$lbl = ( $rowed ? 'con fila' : 'sin fila' ) . ' ronda ' . $round;
			s5_check( 1 === count( $ok ) && 1 === count( $dup ), $lbl . ': un envío y un duplicado: ' . implode( ' | ', $out ) );
			s5_check( 1 === count( s5_bot_messages( $env, $w ) ) && 1 === s5_jobs( $env, $w ) && 1 === s5_rows( $env, $w ), $lbl . ': un mensaje, un trabajo y un registro.' );
			s5_check( 'ordered' === s5_cart_state( $env, $w ) && null !== s5_key( $env, $w ), $lbl . ': carrito ordenado y pago verificado.' );
		}
	}
	echo "SALE05 dos procesos a la vez (con y sin fila, 5 rondas cada uno).\n";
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
	fwrite( STDERR, "SALE05 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "SALE05 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'carts', 'lines', 'links', 'orders' );
$template = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/paid.md' );
try {
	s5_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		s5_child( s5_env( $conn, $prefix, $template ), $payload );
	} else {
		s5_check( '' !== trim( $template ) && 3 === preg_match_all( '/^@@ (confirmed|review|suggestion)$/m', $template ) && 2 === substr_count( $template, '{{order}}' ), 'paid.md: tres secciones y un solo marcador.' );
		s5_check( 0 === preg_match( '/\{\{(?!order\}\})/', $template ), 'paid.md: ningún otro marcador.' );
		s5_guard( $template );
		s5_check( '0' === s5_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			s5_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		foreach (
			array(
				"CREATE TABLE `{$prefix}sale05_stock` (product_id INT NOT NULL PRIMARY KEY, qty INT NOT NULL) ENGINE=InnoDB",
				"INSERT INTO `{$prefix}sale05_stock` VALUES (1,5)",
			) as $sql
		) {
			s5_check( true === $conn->query( $sql ), 'setup: ' . $conn->error );
		}
		$list = array(
			'checkout'  => 's5_checkout',
			'normal'    => 's5_normal',
			'repeat'    => 's5_repeat',
			'mismatch'  => 's5_mismatch',
			'ordinary'  => 's5_ordinary',
			'rebuild'   => 's5_rebuild',
			'conflict'  => 's5_conflict',
			'approvals' => 's5_two_approvals',
			'stock'     => 's5_stock_review',
			'advisor'   => 's5_advisor',
			'off'       => 's5_off',
			'racethr'   => 's5_race_thread',
			'copy'      => 's5_copy_missing',
			'nothread'  => 's5_no_thread',
			'lagged'    => 's5_lagged',
			'sweep'     => 's5_sweep',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$stock_before = (int) s5_val( array( 'conn' => $conn ), "SELECT qty FROM `{$prefix}sale05_stock` WHERE product_id=1" );
				$list[ $label ]( s5_env( $conn, $prefix, $template ) );
				$stock_after = (int) s5_val( array( 'conn' => $conn ), "SELECT qty FROM `{$prefix}sale05_stock` WHERE product_id=1" );
				s5_check( $stock_before === $stock_after, $label . ': el inventario del tema no cambió.' );
			}
		}
		s5_concurrent( s5_env( $conn, $prefix, $template ), $prefix );
		echo "SALE05 OK: camino normal y adverso, aviso repetido, procesos a la vez, reconstrucción, versión, stock, apagado y consultas.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'SALE05 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}sale05_stock`" );
	}
	$conn->close();
}
exit( $exit );
