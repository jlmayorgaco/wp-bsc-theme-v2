<?php
/**
 * Conciliar cobros y devoluciones una sola vez (PAGO01).
 *
 * Parte 1, en memoria: el camino real del tema (`bsc_wompi_process_webhook` → `bsc_wompi_reconcile_transaction` →
 * `bsc_wompi_payment_verified`) con un `WC_Order` doble, y detrás `ReconcileOrder` real, `ReconcilePayments` real, `WooOrderReader`
 * real y `OnPaid` real con puertos en memoria. Parte 2, sobre el MySQL desechable: cuatro procesos reales concilian el mismo pedido
 * a la vez, con vistas distintas del pedido y en distinto orden, sobre `MySqlAnalyticsStore` real.
 *
 * Datos sintéticos. Sin Wompi, sin red, sin correo, sin pedidos de la base local. El secreto de eventos es una cadena de prueba.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\ReconcilePayments;
use BSC\Chat\Application\Analytics\RecoverPayments;
use BSC\Chat\Application\Operations\ControlSummary;
use BSC\Chat\Infrastructure\Store\WooPaymentReviews;
use BSC\Chat\Ports\OperationsStore;
use BSC\Chat\Application\Sales\OnPaid;
use BSC\Chat\Application\Sales\ReconcileOrder;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore;
use BSC\Chat\Infrastructure\Analytics\WooOrderReader;
use BSC\Chat\Ports\AnalyticsStore;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\PaidLedger;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$root  = dirname( __DIR__, 2 );
$theme = dirname( $root, 2 );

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

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 * @throws RuntimeException Si la condición no se cumple.
 */
function p1_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

const P1_ORDER   = 69087;
const P1_SECRET  = 'secreto-de-prueba-pago01';
const P1_PAID_AT = 1_797_606_000; // 2026-12-18 15:00:00 UTC.
const P1_FROM    = '2026-12-18 00:00:00.000000';
const P1_UNTIL   = '2026-12-20 00:00:00.000000';

// ------------------------------------------------------------------ dobles de WordPress y WooCommerce

$GLOBALS['p1_hooks']    = array();
$GLOBALS['p1_outbound'] = 0;

/** @param string $hook Gancho. @param callable $callback Función. @param int $priority Prioridad. @param int $argc Argumentos. */
function add_action( string $hook, $callback, int $priority = 10, int $argc = 1 ): void {
	$GLOBALS['p1_hooks'][ $hook ][] = $callback;
}
/** @param mixed ...$args Argumentos. */
function add_filter( ...$args ): void {}
/** @param string $hook Gancho. @param mixed ...$args Argumentos. */
function do_action( string $hook, ...$args ): void {
	foreach ( $GLOBALS['p1_hooks'][ $hook ] ?? array() as $callback ) {
		try {
			$callback( ...$args );
		} catch ( Throwable $error ) {
			if ( getenv( 'P1_DEBUG' ) ) {
				fwrite( STDERR, 'gancho ' . $hook . ': ' . $error->getMessage() . ' ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
			}
			throw $error;
		}
	}
}
/** @param mixed $value Valor. */
function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
/** @param mixed $value Valor. */
function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}
/** @param mixed $value Valor. */
function sanitize_email( $value ): string {
	return (string) $value;
}
/** @param mixed $value Valor. */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
/** @param mixed ...$args Argumentos. */
function wp_mail( ...$args ): void {
	throw new RuntimeException( 'Prohibido: correo real.' );
}
/** @param mixed ...$args Argumentos. */
function wp_remote_post( ...$args ): void {
	throw new RuntimeException( 'Prohibido: red.' );
}
/** Registro técnico del tema: se descarta. */
function wc_get_logger() {
	return new class() {
		/** @param mixed ...$args Argumentos. */
		public function log( ...$args ): void {
			if ( getenv( 'P1_DEBUG' ) ) {
				fwrite( STDERR, json_encode( $args ) . "\n" );
			}
		}
	};
}
/** @param mixed ...$args Argumentos. */
function as_has_scheduled_action( ...$args ): bool {
	return false;
}
/** @param mixed ...$args Argumentos. */
function as_schedule_single_action( ...$args ): int {
	return 1;
}
/** Error de WordPress. */
class WP_Error {
	/** @param string $code Código. @param string $message Mensaje. */
	public function __construct( private string $code, public string $message = '' ) {}
	/** Código. */
	public function get_error_code(): string {
		return $this->code;
	}
}
/** Bloqueo del tema: aquí, directo. */
class BSC_DB_Lock {
	/** @param string $key Clave. @param callable $callback Operación. @return mixed */
	public static function run( string $key, callable $callback ) {
		return $callback();
	}
}
/** Ajustes de la pasarela de terceros. */
class Wompi_Portal_Pagos_Main {
	public const FIELD_PAYMENT_METHOD_TYPE = '_wompi_payment_method_type';
	/** @param string $key Clave. @param string $default Valor. */
	public static function get_setting( string $key, string $default = '' ): string {
		return array(
			'testmode'         => 'no',
			'event_secret_key' => P1_SECRET,
		)[ $key ] ?? $default;
	}
}
/** API privada de Wompi: devuelve la transacción de la prueba. */
class Wompi_Portal_Pagos_API {
	/** Instancia. */
	public static function instance(): self {
		return new self();
	}
	/** @param string $method Verbo. @param string $path Ruta. @param mixed $body Cuerpo. @param bool $authenticated Con clave. */
	public function request( string $method, string $path, $body, bool $authenticated ): object {
		if ( 'GET' !== $method || ! $authenticated || null !== $body ) {
			throw new RuntimeException( 'Solo lectura autenticada.' );
		}
		return (object) array( 'data' => $GLOBALS['p1_transaction'] );
	}
}
/** Fecha de WooCommerce. */
final class P1Date {
	/** @param int $ts Marca de tiempo. */
	public function __construct( private int $ts ) {}
	/** Marca de tiempo. */
	public function getTimestamp(): int {
		return $this->ts;
	}
}
/** Línea de pedido o de devolución. */
final class P1Item {
	/** @param array<string,mixed> $d Datos. */
	public function __construct( private array $d ) {}
	/** Línea. */
	public function get_id(): int {
		return (int) $this->d['id'];
	}
	/** Producto. */
	public function get_product_id(): int {
		return (int) $this->d['product'];
	}
	/** Variación. */
	public function get_variation_id(): int {
		return 0;
	}
	/** Cantidad. */
	public function get_quantity(): int {
		return (int) $this->d['qty'];
	}
	/** Total. */
	public function get_total(): string {
		return (string) $this->d['total'];
	}
	/** @param string $key Clave. @param bool $single Una. */
	public function get_meta( string $key, bool $single = true ): string {
		return '_refunded_item_id' === $key ? (string) ( $this->d['parent'] ?? 0 ) : '';
	}
}
/** Devolución. */
final class P1Refund {
	/** @param int $id Identificador. @param string $amount Importe. @param int $at Instante. @param list<P1Item> $items Líneas. */
	public function __construct( private int $id, private string $amount, private int $at, private array $items ) {}
	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}
	/** Importe. */
	public function get_amount(): string {
		return $this->amount;
	}
	/** Fecha. */
	public function get_date_created(): P1Date {
		return new P1Date( $this->at );
	}
	/** @param string $type Tipo. @return list<P1Item> */
	public function get_items( string $type = 'line_item' ): array {
		return $this->items;
	}
	/** Pedido padre. */
	public function get_parent_id(): int {
		return P1_ORDER;
	}
}
/** Pedido de WooCommerce en memoria. Cada lectura es una copia, como una carga nueva. */
class WC_Order {
	public string $transaction_id = '';
	/** @var array<string,mixed> */
	public array $meta = array();
	public bool $date_paid = false;
	public string $gateway = 'wompi';
	public string $total   = '1000.00';
	/** @var list<P1Refund> */
	public array $refunds = array();
	/** @param int $id Pedido. @param string $status Estado. */
	public function __construct( public int $id = P1_ORDER, public string $status = 'pending' ) {}
	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}
	/** Número. */
	public function get_order_number(): string {
		return (string) $this->id;
	}
	/** Tipo. */
	public function get_type(): string {
		return 'shop_order';
	}
	/** Estado. */
	public function get_status(): string {
		return $this->status;
	}
	/** Pasarela. */
	public function get_payment_method(): string {
		return $this->gateway;
	}
	/** Clave. */
	public function get_order_key(): string {
		return 'clave_de_prueba';
	}
	/** Total. */
	public function get_total(): string {
		return $this->total;
	}
	/** Moneda. */
	public function get_currency(): string {
		return 'COP';
	}
	/** Transacción. */
	public function get_transaction_id(): string {
		return $this->transaction_id;
	}
	/** @param string $id Transacción. */
	public function set_transaction_id( $id ): void {
		$this->transaction_id = (string) $id;
	}
	/** @param string $key Clave. @param bool $single Una. @return mixed */
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	/** @param string $key Clave. @param mixed $value Valor. */
	public function update_meta_data( $key, $value ): void {
		$this->meta[ $key ] = $value;
	}
	/** @param string $key Clave. */
	public function delete_meta_data( $key ): void {
		unset( $this->meta[ $key ] );
	}
	/** @param bool $force Forzar. */
	public function read_meta_data( $force = false ): void {
		$this->meta = $GLOBALS['p1_db'][ $this->id ]->meta;
	}
	/** Pagado. */
	public function is_paid(): bool {
		return in_array( $this->status, array( 'processing', 'completed' ), true );
	}
	/** Fecha de pago. */
	public function get_date_paid(): ?P1Date {
		return $this->date_paid ? new P1Date( P1_PAID_AT ) : null;
	}
	/** Correo. */
	public function get_billing_email(): string {
		return '';
	}
	/** Nombre. */
	public function get_billing_first_name(): string {
		return '';
	}
	/** Teléfono. */
	public function get_billing_phone(): string {
		return '';
	}
	/** @param string $type Tipo. @return list<P1Item> */
	public function get_items( string $type = 'line_item' ): array {
		return array( new P1Item( array( 'id' => 11, 'product' => 5, 'qty' => 2, 'total' => $this->total ) ) );
	}
	/** @return list<P1Refund> */
	public function get_refunds(): array {
		return $this->refunds;
	}
	/** Guarda. */
	public function save(): int {
		$GLOBALS['p1_db'][ $this->id ] = clone $this;
		return $this->id;
	}
	/** @param string $id Transacción. */
	public function payment_complete( $id ): bool {
		++$GLOBALS['p1_payments'];
		$this->status    = 'processing';
		$this->date_paid = true;
		$this->save();
		return true;
	}
	/** @param string $status Estado. @param string $note Nota. */
	public function update_status( $status, $note ): bool {
		$this->status = $status;
		return (bool) $this->save();
	}
	/** @param string $note Nota. */
	public function add_order_note( $note ): int {
		$GLOBALS['p1_notes'][] = $note;
		return count( $GLOBALS['p1_notes'] );
	}
}
/** @param int $id Pedido. @return WC_Order|false */
function wc_get_order( $id ) {
	return isset( $GLOBALS['p1_db'][ $id ] ) ? clone $GLOBALS['p1_db'][ $id ] : false;
}

/** Búsqueda de pedidos con la marca de pago por revisar, como `wc_get_orders` con `paginate`. @param array<string,mixed> $args Filtros. */
function wc_get_orders( array $args ): object|array {
	if ( isset( $args['date_paid'] ) ) {
		return 1 === ( $args['paged'] ?? 1 ) ? array_values( $GLOBALS['p1_page'] ?? array() ) : array();
	}
	$ids = array();
	foreach ( $GLOBALS['p1_db'] as $id => $order ) {
		if ( '' !== (string) $order->get_meta( '_bsc_chat_payment_review' ) ) {
			$ids[] = $id;
		}
	}
	return (object) array( 'orders' => $ids, 'total' => count( $ids ) );
}

require_once $theme . '/inc/payments/wompi-compat.php';
require_once $theme . '/inc/payments/wompi-security.php';

// ------------------------------------------------------------------ dobles del chat (puertos en memoria)

/** Almacén analítico en memoria con la semántica del real: hechos inmutables y conflicto ante la misma clave. */
final class P1Store implements AnalyticsStore {
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();
	public bool $fail  = false;
	public int $puts   = 0;

	private const KEY  = array(
		'movements' => 'evidence_key',
		'signals'   => 'event_key',
	);
	private const TIME = array(
		'movements' => 'effective_at',
		'signals'   => 'occurred_at',
	);

	/** @param string $table Tabla. @param array<string,mixed> $fact Hecho. */
	public function put( string $table, array $fact ): void {
		if ( $this->fail ) {
			throw new RuntimeException( 'Analytics write failed.' );
		}
		++$this->puts;
		$key = $fact[ self::KEY[ $table ] ];
		if ( isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	/** @param string $table Tabla. */
	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$out = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ self::TIME[ $table ] ] >= $from && $row[ self::TIME[ $table ] ] < $until ) {
				unset( $row['evidence_key'], $row['event_key'] );
				$out[] = $row;
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( (string) json_encode( $a ), (string) json_encode( $b ) ) );
		return $out;
	}

	/** @param string $now Ahora. */
	public function purge( string $now ): void {
		$this->rows = array();
	}
}

/** Libro del pedido en memoria: lee el mismo `WC_Order` doble que el tema y guarda la fila y las claves. */
final class P1Paid implements PaidLedger {
	/** @var array<int,array<string,mixed>> */
	public array $rows = array();
	/** @var list<string> */
	public array $reviews = array();
	public bool $chat     = true;

	/** @param int $order_id Pedido. */
	public function order( int $order_id ): ?array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$cents = (string) $order->get_meta( '_bsc_wompi_approved_cents' );
		return array(
			'gateway'        => $order->get_payment_method(),
			'status'         => $order->get_status(),
			'paid'           => null !== $order->get_date_paid(),
			'currency'       => $order->get_currency(),
			'total_cents'    => (int) round( (float) $order->get_total() * 100 ),
			'paid_cents'     => ctype_digit( $cents ) ? (int) $cents : null,
			'transaction_id' => $order->get_transaction_id(),
			'approved_id'    => (string) $order->get_meta( '_bsc_wompi_approved_id' ),
			'stock_review'   => false,
			'payment_review' => '' !== (string) $order->get_meta( '_bsc_payment_review_required' ),
			'number'         => (string) $order_id,
			'cart_id'        => $this->chat ? 'cart-1' : '',
			'cart_version'   => 1,
			'thread_id'      => 'thread-1',
		);
	}
	/** @param int $order_id Pedido. */
	public function payment_in_progress( int $order_id ): int {
		return 0;
	}
	/** @param int $order_id Pedido. */
	public function row( int $order_id ): ?array {
		return $this->rows[ $order_id ] ?? null;
	}
	/** @param int $order_id Pedido. @param string $key Huella. */
	public function verify( int $order_id, string $key ): string {
		if ( ! isset( $this->rows[ $order_id ] ) ) {
			return self::MISSING;
		}
		if ( '' === $this->rows[ $order_id ]['verified'] ) {
			$this->rows[ $order_id ]['verified'] = $key;
			return self::WON;
		}
		return $this->rows[ $order_id ]['verified'] === $key ? self::SAME : self::OTHER;
	}
	/** @param int $order_id Pedido. @param string $reason Motivo. */
	public function review( int $order_id, string $reason ): void {
		$this->reviews[] = $order_id . ':' . $reason;
	}
	/** @param int $limit Límite. @param int $days Días. */
	public function pending( int $limit, int $days ): array {
		return array();
	}
}

/** Hilo en memoria: solo lo que usa `OnPaid`. */
final class P1Threads implements ConversationStore {
	/** @var list<Message> */
	public array $messages = array();
	public int $version    = 1;

	/** @param mixed ...$args Argumentos. */
	public function identity( \BSC\Chat\Domain\Inbox\Identity $identity ): \BSC\Chat\Domain\Inbox\Identity {
		throw new LogicException( 'no usado' );
	}
	/** @param string $identity_id Identidad. @param int $team_id Equipo. */
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'no usado' );
	}
	/** @param string $id Hilo. @param int $team_id Equipo. */
	public function get( string $id, int $team_id ): ?Conversation {
		return new Conversation( $id, 'identity-1', $team_id, ConversationState::Bot, null, $this->version, 1, count( $this->messages ) );
	}
	/** @param Conversation $thread Hilo. @param int $expected Versión. @param int|null $actor_id Persona. */
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		throw new LogicException( 'no usado' );
	}
	/** @param string $id Hilo. @param int $team_id Equipo. @param Message $message Mensaje. @param int $expected Versión. */
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->messages[] = $message;
		++$this->version;
		return $this->get( $id, $team_id );
	}
	/** @param string $id Hilo. @param int $team_id Equipo. @param int $after Posición. */
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->messages;
	}
	/** @param string $id Hilo. @param int $team_id Equipo. @param int $agent_id Persona. @param int $sequence Posición. */
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	/** @param string $id Hilo. @param int $team_id Equipo. @param int $agent_id Persona. */
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Transacción doble: ejecuta la operación sin revertir (los dobles no fallan a medias). */
final class P1Work implements UnitOfWork {
	/** @param callable $operation Operación. */
	public function run( callable $operation ): mixed {
		return $operation();
	}
	/** @param callable $operation Operación. */
	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

/** Vínculo con la cotización: con fila existente nunca se consulta. */
final class P1Orders implements OrderStore {
	/** @param string $session Sesión. */
	public function intent( string $session ): ?\BSC\Chat\Domain\Sales\OrderLink {
		throw new LogicException( 'no usado' );
	}
	/** @param int $order_id Pedido. @param string $session Sesión. */
	public function pending_intent( int $order_id, string $session ): ?\BSC\Chat\Domain\Sales\OrderLink {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function status( \BSC\Chat\Domain\Sales\OrderLink $link ): string {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function bound_order( \BSC\Chat\Domain\Sales\OrderLink $link ): ?int {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function marked_order( \BSC\Chat\Domain\Sales\OrderLink $link ): ?int {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function reserve( \BSC\Chat\Domain\Sales\OrderLink $link ): string {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. @param int $order_id Pedido. @param string $row_id Fila. */
	public function bind( \BSC\Chat\Domain\Sales\OrderLink $link, int $order_id, string $row_id ): string {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function pending( \BSC\Chat\Domain\Sales\OrderLink $link ): void {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function release( \BSC\Chat\Domain\Sales\OrderLink $link ): void {
		throw new LogicException( 'no usado' );
	}
	/** @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. @param int $order_id Pedido. */
	public function undo( \BSC\Chat\Domain\Sales\OrderLink $link, int $order_id ): bool {
		throw new LogicException( 'no usado' );
	}
	/** Recupera. */
	public function recover_stale(): int {
		throw new LogicException( 'no usado' );
	}
	/** @param int $order_id Pedido. */
	public function payable( int $order_id ): bool {
		throw new LogicException( 'no usado' );
	}
	/** @param object $order Pedido. @param \BSC\Chat\Domain\Sales\OrderLink $link Vínculo. */
	public function stamp( object $order, \BSC\Chat\Domain\Sales\OrderLink $link ): void {
		throw new LogicException( 'no usado' );
	}
	/** @param object $order Pedido. @param string $session Sesión. */
	public function marks( object $order, string $session ): ?\BSC\Chat\Domain\Sales\OrderLink {
		throw new LogicException( 'no usado' );
	}
	/** @param object $order Pedido. */
	public function unstamp( object $order ): void {
		throw new LogicException( 'no usado' );
	}
}

// ------------------------------------------------------------------ pila de la parte 1

/**
 * Mundo limpio: pedido pendiente de 1000.00 con las marcas del chat, hilo con «ya pagué» de la clienta, y la pila real.
 *
 * @return array<string,mixed>
 */
function p1_world(): array {
	$GLOBALS['p1_hooks']    = array();
	$GLOBALS['p1_payments'] = 0;
	$GLOBALS['p1_notes']    = array();
	$GLOBALS['p1_db']       = array( P1_ORDER => new WC_Order( P1_ORDER, 'pending' ) );
	$GLOBALS['p1_transaction'] = p1_transaction( 'APPROVED', 100000 );
	$paid     = new P1Paid();
	$paid->rows[ P1_ORDER ] = array(
		'cart_id'      => 'cart-1',
		'cart_version' => 1,
		'thread_id'    => 'thread-1',
		'team_id'      => 1,
		'verified'     => '',
		'review'       => false,
	);
	$threads  = new P1Threads();
	$threads->messages[] = new Message( 1, 'customer', 'text', 'ya pagué', \BSC\Chat\Domain\Inbox\Delivery::Received );
	$queued   = new ArrayObject();
	$copy     = new MarkdownReplies( array( 'messages/es_CO/paid.md' => array( 'text' => (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/paid.md' ) ) ) );
	$uuid     = static fn(): string => '00000000-0000-4000-8000-000000000001';
	$on_paid  = new OnPaid( $paid, new P1Orders(), $threads, new P1Work(), $copy, static function ( Conversation $thread ) use ( $queued ): void {
		$queued[] = $thread->id;
	}, static fn(): bool => true, $uuid, 'COP' );
	$store    = new P1Store();
	$reader   = new WooOrderReader( static fn( object $order ): bool => $order->is_paid() );
	$none     = static fn(): array => array();
	$ledger   = new ReconcilePayments( $store, $none, $none );
	$reviews  = new WooPaymentReviews();
	$service  = new ReconcileOrder( static fn( int $id ): ?array => $reader->order( $id ), $ledger, static fn( int $id ): string => $on_paid->handle( $id ), $paid, $reviews );
	$results  = new ArrayObject();
	// El mismo cableado que `Module::connect_postsale()`: el gancho del tema y el de devolución de WooCommerce.
	add_action(
		'bsc_wompi_payment_verified',
		static function ( $id ) use ( $service, $results ): void {
			$results[] = $service->paid( (int) $id );
		}
	);
	add_action(
		'woocommerce_order_refunded',
		static function ( $id ) use ( $service, $results ): void {
			$results[] = $service->refunded( (int) $id );
		}
	);
	return compact( 'paid', 'threads', 'queued', 'store', 'ledger', 'service', 'results', 'reviews', 'reader', 'on_paid' );
}

/**
 * @param string $status Estado de Wompi.
 * @param int    $cents Importe en centavos.
 * @param string $id Transacción.
 */
function p1_transaction( string $status, int $cents, string $id = 'tx-aprobada-1' ): object {
	return (object) array(
		'id'              => $id,
		'reference'       => (string) P1_ORDER,
		'status'          => $status,
		'amount_in_cents' => $cents,
		'currency'        => 'COP',
	);
}

/**
 * Evento firmado como Wompi. Con `$tamper` el importe cambia después de firmar.
 *
 * @param string $status Estado.
 * @param int    $cents Importe.
 * @param string $id Transacción.
 * @param bool   $tamper Alterar tras firmar.
 */
function p1_event( string $status = 'APPROVED', int $cents = 100000, string $id = 'tx-aprobada-1', bool $tamper = false ): string {
	$event = array(
		'event'       => 'transaction.updated',
		'environment' => 'prod',
		'timestamp'   => 1_797_606_100,
		'data'        => array( 'transaction' => array( 'id' => $id, 'status' => $status, 'amount_in_cents' => $cents ) ),
		'signature'   => array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ),
	);
	$event['signature']['checksum'] = hash( 'sha256', $id . $status . $cents . $event['timestamp'] . P1_SECRET );
	if ( $tamper ) {
		$event['data']['transaction']['amount_in_cents'] = 1;
	}
	return (string) json_encode( $event );
}

/**
 * Recibe un evento de Wompi: la API privada devuelve `$transaction`.
 *
 * @param string $body Cuerpo firmado.
 * @param object $transaction Lo que devuelve la API privada.
 */
function p1_webhook( string $body, object $transaction ): int {
	$GLOBALS['p1_transaction'] = $transaction;
	$code                      = bsc_wompi_process_webhook( 'POST', $body );
	if ( getenv( 'P1_DEBUG' ) ) {
		fwrite( STDERR, 'webhook ' . $code . ' ' . $transaction->status . "\n" );
	}
	return $code;
}

/**
 * Agrega una devolución al pedido guardado y avisa como `woocommerce_order_refunded`.
 *
 * @param int    $id Devolución.
 * @param string $amount Importe en pesos.
 * @param int    $at Instante.
 * @param bool   $notify Si se emite el gancho.
 */
function p1_refund( int $id, string $amount, int $at, bool $notify = true ): void {
	$order            = $GLOBALS['p1_db'][ P1_ORDER ];
	$order->refunds[] = new P1Refund( $id, $amount, $at, array( new P1Item( array( 'id' => 100 + $id, 'product' => 5, 'qty' => 1, 'total' => '-' . $amount, 'parent' => 11 ) ) ) );
	if ( $notify ) {
		do_action( 'woocommerce_order_refunded', P1_ORDER, $id );
	}
}

/**
 * Estado observable del mundo, sin datos personales.
 *
 * @param array<string,mixed> $w Mundo.
 * @return array<string,mixed>
 */
function p1_state( array $w ): array {
	$money = $w['ledger']->ledger( P1_FROM, P1_UNTIL )['money']['COP'] ?? array(
		'payments' => 0,
		'refunds'  => 0,
		'net'      => 0,
	);
	$bot   = array_values( array_filter( $w['threads']->messages, static fn( Message $m ): bool => 'bot' === $m->author ) );
	return array(
		'movements' => count( $w['store']->rows['movements'] ?? array() ),
		'payments'  => $money['payments'],
		'refunds'   => $money['refunds'],
		'net'       => $money['net'],
		'bot'       => count( $bot ),
		'queued'    => count( $w['queued'] ),
		'woo_paid'  => $GLOBALS['p1_payments'],
		'reviews'   => count( $w['paid']->reviews ),
		'flagged'   => $w['reviews']->count(),
		'notes'     => count( $GLOBALS['p1_notes'] ),
	);
}

// ------------------------------------------------------------------ escenarios en memoria

/** Aprobado dos veces y pendiente tardío dejan un pedido pagado y una confirmación; «ya pagué» no paga. */
function p1_approved_twice(): string {
	$w = p1_world();
	$s = p1_state( $w );
	p1_check( 0 === $s['movements'] && 0 === $s['bot'] && 'pending' === $GLOBALS['p1_db'][ P1_ORDER ]->status, 'La frase «ya pagué» no cambia nada: pedido pendiente, sin asiento ni aviso.' );
	$r = $w['service']->paid( P1_ORDER );
	p1_check( ReconcileOrder::UNPAID === $r['status'] && 0 === p1_state( $w )['movements'], 'Sin cobro en WooCommerce no hay asiento ni aviso, aunque el servicio se invoque.' );
	// Pendiente primero: el cobro asíncrono todavía no es dinero.
	p1_check( 200 === p1_webhook( p1_event( 'PENDING' ), p1_transaction( 'PENDING', 100000 ) ), 'Evento pendiente aceptado.' );
	p1_check( 0 === p1_state( $w )['movements'] && 0 === p1_state( $w )['bot'], 'Pendiente no asienta ni avisa.' );
	// Aprobado dos veces.
	p1_check( 200 === p1_webhook( p1_event(), p1_transaction( 'APPROVED', 100000 ) ), 'Aprobado aceptado.' );
	p1_check( 200 === p1_webhook( p1_event(), p1_transaction( 'APPROVED', 100000 ) ), 'Aprobado repetido aceptado.' );
	// Pendiente tardío, después de la aprobación.
	p1_check( 200 === p1_webhook( p1_event( 'PENDING' ), p1_transaction( 'PENDING', 100000 ) ), 'Pendiente tardío aceptado.' );
	$s = p1_state( $w );
	p1_check( 1 === $s['woo_paid'] && 'processing' === $GLOBALS['p1_db'][ P1_ORDER ]->status, 'Un solo pago completado en WooCommerce y el pedido sigue pagado.' );
	p1_check( 1 === $s['movements'] && 100000 === $s['payments'] && 100000 === $s['net'], 'Un solo asiento de cobro por la misma prueba.' );
	p1_check( 1 === $s['bot'] && 1 === $s['queued'], 'Una sola confirmación a la clienta.' );
	p1_check( array() === $w['paid']->reviews, 'Nada fue a revisión.' );
	// Un barrido posterior (misma prueba, otra vista) no duplica.
	$again = $w['service']->paid( P1_ORDER );
	p1_check( ReconcileOrder::SETTLED === $again['status'] && OnPaid::DUPLICATE === $again['confirmation'], 'Repetir devuelve duplicado.' );
	p1_check( $s === p1_state( $w ), 'Repetir no cambia ningún conteo.' );
	return json_encode( $s );
}

/** Importe incorrecto o firma inválida a revisión o rechazo, sin despacho ni asiento. */
function p1_wrong_amount(): string {
	$w = p1_world();
	// Firma inválida: el importe se alteró después de firmar.
	p1_check( 400 === p1_webhook( p1_event( 'APPROVED', 100000, 'tx-aprobada-1', true ), p1_transaction( 'APPROVED', 100000 ) ), 'Firma inválida: 400.' );
	// Firma válida pero la API privada devuelve otro importe: el tema no acredita.
	p1_check( 400 === p1_webhook( p1_event(), p1_transaction( 'APPROVED', 99999 ) ), 'Importe distinto al del pedido: 400.' );
	$s = p1_state( $w );
	p1_check( 0 === $s['movements'] && 0 === $s['bot'] && 0 === $s['woo_paid'] && 'pending' === $GLOBALS['p1_db'][ P1_ORDER ]->status, 'Ni firma inválida ni importe distinto asientan, avisan ni pagan.' );
	// Pedido pagado cuyo importe aprobado guardado no coincide con el total: a revisión, una sola marca, sin asiento ni aviso.
	$order                                         = $GLOBALS['p1_db'][ P1_ORDER ];
	$order->status                                 = 'processing';
	$order->date_paid                              = true;
	$order->transaction_id                         = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_id']         = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_cents']      = '90000';
	for ( $i = 0; $i < 3; ++$i ) {
		$r = $w['service']->paid( P1_ORDER );
		p1_check( ReconcileOrder::REVIEW === $r['status'] && 'amount_mismatch' === $r['reason'], 'Importe aprobado distinto del total: revisión.' );
	}
	$s = p1_state( $w );
	p1_check( 0 === $s['movements'] && 0 === $s['bot'] && 0 === $s['queued'], 'Revisión sin asiento ni aviso.' );
	p1_check( 3 === $s['reviews'] && array( P1_ORDER . ':amount_mismatch' ) === array_values( array_unique( $w['paid']->reviews ) ), 'La marca de revisión se pide con un solo motivo (el almacén real la guarda una vez por motivo).' );
	// Sin prueba externa: también revisión.
	$order = $GLOBALS['p1_db'][ P1_ORDER ]; // Las marcas dejan guardado un pedido nuevo: se relee.
	unset( $order->meta['_bsc_wompi_approved_id'], $order->meta['_bsc_wompi_approved_cents'] );
	$r = $w['service']->paid( P1_ORDER );
	p1_check( ReconcileOrder::REVIEW === $r['status'] && 'no_external_proof' === $r['reason'] && 0 === p1_state( $w )['movements'], 'Sin prueba externa no hay asiento.' );
	return json_encode( $s );
}

/** Devolución parcial y total no duplican ingresos ni mandan mensajes; nunca dejan la cuenta en negativo. */
function p1_refunds(): string {
	$w = p1_world();
	p1_check( 200 === p1_webhook( p1_event(), p1_transaction( 'APPROVED', 100000 ) ), 'Cobro.' );
	$base = p1_state( $w );
	p1_check( 1 === $base['bot'] && 100000 === $base['net'], 'Cobro y un aviso.' );
	// Devolución parcial, avisada dos veces (duplicado).
	p1_refund( 201, '300.00', P1_PAID_AT + 3600 );
	do_action( 'woocommerce_order_refunded', P1_ORDER, 201 );
	$s = p1_state( $w );
	p1_check( 2 === $s['movements'] && 100000 === $s['payments'] && 30000 === $s['refunds'] && 70000 === $s['net'], 'Parcial: un asiento, ingresos intactos.' );
	// Devolución del resto = total.
	p1_refund( 202, '700.00', P1_PAID_AT + 7200 );
	$s = p1_state( $w );
	p1_check( 3 === $s['movements'] && 100000 === $s['payments'] && 100000 === $s['refunds'] && 0 === $s['net'], 'Total: ingresos intactos y neto cero.' );
	// Una salida de más (pasarela, ajuste externo) queda retenida y no deja negativo.
	p1_refund( 203, '100.00', P1_PAID_AT + 10800 );
	$s = p1_state( $w );
	p1_check( 3 === $s['movements'] && 0 === $s['net'], 'Una devolución por encima de lo cobrado no asienta.' );
	$held = $w['ledger']->reconcile_order( p1_snapshot(), false );
	p1_check( 1 === count( $held['pending'] ) && 'exceeds_payment' === $held['pending'][0]['reason'], 'Queda retenida con motivo.' );
	// Sin mensajes por devolución.
	p1_check( $base['bot'] === $s['bot'] && $base['queued'] === $s['queued'] && $base['woo_paid'] === $s['woo_paid'], 'Las devoluciones no envían mensajes ni repiten el pago.' );
	// Todas las respuestas de devolución son «recorded» y sin aviso.
	foreach ( $w['results'] as $r ) {
		p1_check( ReconcileOrder::SETTLED === $r['status'] || ReconcileOrder::RECORDED === $r['status'], 'Estados esperados.' );
		if ( ReconcileOrder::RECORDED === $r['status'] ) {
			p1_check( '' === $r['confirmation'], 'La devolución nunca confirma.' );
		}
	}
	// Línea reembolsada: unidades y neto por SKU cuadran con lo vendido.
	$lines = $w['ledger']->ledger( P1_FROM, P1_UNTIL )['lines']['COP'] ?? array();
	$sku   = array_values( reset( $lines ) ?: array() )[0] ?? array();
	p1_check( array( 'units' => 2 - 2, 'net_minor' => 0 ) === $sku || array( 'units' => 0, 'net_minor' => 0 ) === $sku, 'Las líneas vendidas y devueltas se compensan: ' . json_encode( $sku ) );
	return json_encode( $s );
}

/**
 * Pedido normalizado tal como lo lee el módulo.
 *
 * @return array<string,mixed>
 */
function p1_snapshot(): array {
	return ( new WooOrderReader( static fn( object $order ): bool => $order->is_paid() ) )->order( P1_ORDER ) ?? array();
}

/** Devolución antes que el cobro (desorden) y repetición tras una interrupción del libro. */
function p1_disorder_and_interruption(): string {
	$w = p1_world();
	// La devolución llega cuando el libro aún no tiene el cobro: el pedido ya trae el cobro y la devolución juntos.
	$order                                    = $GLOBALS['p1_db'][ P1_ORDER ];
	$order->status                            = 'processing';
	$order->date_paid                         = true;
	$order->transaction_id                    = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_id']    = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_cents'] = '100000';
	p1_refund( 201, '250.00', P1_PAID_AT + 3600 );
	$s = p1_state( $w );
	p1_check( 2 === $s['movements'] && 75000 === $s['net'] && 0 === $s['bot'], 'La devolución primero asienta el cobro con ella, sin aviso.' );
	// Interrupción: el libro falla; el aviso se intenta igual y el error sale.
	$w['store']->fail = true;
	$threw            = false;
	try {
		$w['service']->paid( P1_ORDER );
	} catch ( RuntimeException $error ) {
		$threw = true;
	}
	p1_check( $threw && 1 === p1_state( $w )['bot'], 'Con el libro caído el aviso sale una vez y el error se relanza.' );
	$w['store']->fail = false;
	$r                = $w['service']->paid( P1_ORDER );
	$s                = p1_state( $w );
	p1_check( ReconcileOrder::SETTLED === $r['status'] && OnPaid::DUPLICATE === $r['confirmation'] && 1 === $s['bot'] && 2 === $s['movements'], 'Tras la interrupción: asiento completo y aviso no repetido.' );
	// El barrido diario sobre el mismo período coincide con la vía por evento.
	$none  = static fn(): array => array();
	$day   = new ReconcilePayments(
		$w['store'],
		static fn( string $a, string $b, int $page ): array => 1 === $page ? array( p1_snapshot() ) : array(),
		$none
	);
	$sweep = $day->reconcile( P1_FROM, P1_UNTIL, P1_UNTIL );
	p1_check( array() === $sweep['conflicts'] && $s === p1_state( $w ), 'El barrido diario no duplica ni cambia lo asentado por el evento.' );
	// Nada de datos personales ni de secretos en lo observable.
	$dump = json_encode( array( $w['results']->getArrayCopy(), $sweep, $s ) );
	p1_check( ! str_contains( (string) $dump, P1_SECRET ) && ! str_contains( (string) $dump, '@' ), 'Sin secretos ni correos en el resultado.' );
	return json_encode( $s );
}

/** Lo retenido se ve: nota privada y contador, también en pedidos sin marcas del chat; se retira al resolverse. */
function p1_visibility(): string {
	$w                = p1_world();
	$w['paid']->chat  = false;
	$order            = $GLOBALS['p1_db'][ P1_ORDER ];
	$order->status    = 'processing';
	$order->date_paid = true;
	$order->transaction_id                    = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_id']    = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_cents'] = '90000';
	for ( $i = 0; $i < 3; ++$i ) {
		p1_check( ReconcileOrder::REVIEW === $w['service']->paid( P1_ORDER )['status'], 'Importe distinto: revisión.' );
	}
	$s = p1_state( $w );
	p1_check( 1 === $s['flagged'] && 1 === $s['notes'], 'Un pedido por revisar y una sola nota, aunque se repita.' );
	p1_check( array() === $w['paid']->reviews && 0 === $s['bot'] && 0 === $s['movements'], 'Sin marcas del chat: no toca el chat, no avisa ni asienta.' );
	p1_check( 1 === preg_match( '/^Chat BSC: pago por revisar \(amount_mismatch\)\./', $GLOBALS['p1_notes'][0] ) && ! preg_match( '/@|\d{7,}|tx-/', $GLOBALS['p1_notes'][0] ), 'La nota lleva el motivo y ningún dato personal ni identificador de pago.' );
	$order = $GLOBALS['p1_db'][ P1_ORDER ]; // Las marcas dejan guardado un pedido nuevo: se relee.
	unset( $order->meta['_bsc_wompi_approved_id'], $order->meta['_bsc_wompi_approved_cents'] );
	p1_check( 'no_external_proof' === $w['service']->paid( P1_ORDER )['reason'] && 1 === p1_state( $w )['flagged'] && 2 === count( $GLOBALS['p1_notes'] ), 'Otro motivo del mismo pedido: una nota más, un pedido.' );
	// El contador llega al resumen solo a quien puede verlo.
	$ops   = new class() implements OperationsStore {
		/** @param int $account Cuenta. @param int $team Equipo. @param string $channel Canal. */
		public function state( int $account, int $team, string $channel ): array {
			return array( 'paused' => false, 'version' => 1, 'checked_at' => null );
		}
		/** @param int $account Cuenta. @param int $team Equipo. @param string $channel Canal. */
		public function metrics( int $account, int $team, string $channel ): array {
			throw new LogicException( 'no usado' );
		}
		/** @param int $account Cuenta. @param int $team Equipo. @param string $channel Canal. @param int $version Versión. @param bool $paused Pausa. @param int $actor Persona. */
		public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
			throw new LogicException( 'no usado' );
		}
	};
	$zero  = static fn(): array => array( 'waiting' => 0, 'oldest_seconds' => null, 'with_agent' => 0 );
	$spend = static fn(): array => array( 'spent_micro' => 0, 'cap_micro' => 0 );
	$view  = static fn( ?Closure $payments ): array => ( new ControlSummary( $ops, $zero, $spend, null, $payments ) )->summarize( 1, 1, array( 'web' ), 'supervised', true );
	$code  = static fn( array $out ): array => array_column( $out['alerts'], 'code' );
	$seen  = $view( static fn(): ?int => $w['reviews']->count() );
	p1_check( 1 === $seen['payments_review'] && in_array( 'payments_review', $code( $seen ), true ), 'Con permiso: «Pagos por revisar: 1» y su alerta.' );
	$hidden = $view( static fn(): ?int => null );
	p1_check( ! array_key_exists( 'payments_review', $hidden ) && ! in_array( 'payments_review', $code( $hidden ), true ), 'Sin permiso: ni cifra ni alerta.' );
	$broken = $view( static function (): int {
		throw new RuntimeException( 'caído' );
	} );
	p1_check( ! array_key_exists( 'payments_review', $broken ), 'Si la lectura falla no se inventa un cero.' );
	p1_check( ! array_key_exists( 'payments_review', $view( null ) ), 'Sin fuente conectada no hay cifra.' );
	// Resuelto: el importe vuelve a coincidir y el pedido queda pagado y limpio.
	$order = $GLOBALS['p1_db'][ P1_ORDER ];
	$order->meta['_bsc_wompi_approved_id']    = 'tx-aprobada-1';
	$order->meta['_bsc_wompi_approved_cents'] = '100000';
	$w['paid']->chat                          = true;
	p1_check( ReconcileOrder::SETTLED === $w['service']->paid( P1_ORDER )['status'] && 0 === p1_state( $w )['flagged'], 'Al conciliar limpio la marca se retira.' );
	p1_check( 0 === $view( static fn(): ?int => $w['reviews']->count() )['payments_review'] && ! in_array( 'payments_review', $code( $view( static fn(): ?int => 0 ) ), true ), 'Cero: cifra cero y sin alerta.' );
	// Una devolución retenida también se ve.
	p1_refund( 201, '1000.00', P1_PAID_AT + 3600 );
	p1_refund( 202, '100.00', P1_PAID_AT + 7200 );
	$s = p1_state( $w );
	p1_check( 1 === $s['flagged'] && 2 === $s['movements'] && 0 === $s['net'], 'La devolución de más queda retenida y visible.' );
	p1_check( str_contains( implode( ' ', $GLOBALS['p1_notes'] ), 'refund_held_exceeds_payment' ), 'Con su motivo.' );
	return json_encode( $s );
}

/** Recuperación con ventana: sin duplicar, sin avisar a ninguna clienta, con constancia. */
function p1_recovery(): string {
	$w     = p1_world();
	p1_check( 200 === p1_webhook( p1_event(), p1_transaction( 'APPROVED', 100000 ) ), 'Cobro y aviso normales.' );
	$base  = p1_state( $w );
	$extra = new WC_Order( 900002, 'processing' );
	$GLOBALS['p1_db'][ 900002 ] = $extra;
	$bad                        = p1_version( 900002, 0 );
	$bad['approved_minor']      = 90000;
	$orders                     = static fn(): array => array( p1_snapshot(), p1_version( 900001, 2 ), $bad );
	$audits                     = new ArrayObject();
	$ledger                     = new ReconcilePayments( $w['store'], static fn( string $a, string $b, int $page ): array => 1 === $page ? $orders() : array(), static fn(): array => array() );
	$run                        = new RecoverPayments( $ledger, static fn( array $report ): int => $w['service']->observe( $report ), static function ( string $a, string $b ) use ( $audits ): void {
		$audits[] = $a . '|' . $b;
	} );
	$now = '2026-12-20 12:00:00.000000';
	$dry = $run->run( P1_FROM, P1_UNTIL, $now, false );
	p1_check( false === $dry['applied'] && 0 === count( $audits ) && $base === p1_state( $w ) && 0 === $dry['flagged'], 'Sin --yes solo calcula: ni escribe, ni audita, ni marca.' );
	$one    = $run->run( P1_FROM, P1_UNTIL, $now, true );
	$state1 = p1_state( $w );
	p1_check( 1 === count( $audits ) && 0 === $one['notified'], 'Escribir deja constancia.' );
	p1_check( $base['bot'] === $state1['bot'] && $base['queued'] === $state1['queued'] && $base['woo_paid'] === $state1['woo_paid'], 'Recuperar no avisa a ninguna clienta ni repite el pago.' );
	p1_check( 1 === $one['flagged'] && 1 === $state1['flagged'] - $base['flagged'], 'El pedido con importe distinto queda visible aunque no tenga marcas del chat.' );
	$rows = count( $w['store']->rows['movements'] ?? array() );
	$sigs = count( $w['store']->rows['signals'] ?? array() );
	p1_check( 4 === $rows, 'El libro tiene el cobro del pedido avisado y el cobro con sus dos devoluciones del recuperado.' );
	$two = $run->run( P1_FROM, P1_UNTIL, $now, true );
	p1_check( $rows === count( $w['store']->rows['movements'] ) && $sigs === count( $w['store']->rows['signals'] ) && $state1 === p1_state( $w ), 'Repetir no duplica asientos, señales, notas ni avisos.' );
	p1_check( 2 === count( $audits ) && 0 === $two['notified'], 'Cada recuperación que escribe queda auditada.' );
	// Ventana inválida: sin rastro.
	$threw = false;
	try {
		$run->run( '2026-01-01 00:00:00.000000', P1_UNTIL, $now, true );
	} catch ( InvalidArgumentException $error ) {
		$threw = true;
	}
	p1_check( $threw && 2 === count( $audits ), 'Más de 90 días se rechaza antes de auditar o escribir.' );
	// Sin constancia no se recupera.
	$blind = new RecoverPayments( $ledger, static fn( array $r ): int => 0, static function (): void {
		throw new RuntimeException( 'auditoría caída' );
	} );
	$before = count( $w['store']->rows['movements'] );
	$failed = false;
	try {
		$blind->run( P1_FROM, P1_UNTIL, $now, true );
	} catch ( RuntimeException $error ) {
		$failed = true;
	}
	p1_check( $failed && $before === count( $w['store']->rows['movements'] ), 'Si la constancia falla no se escribe nada.' );
	unset( $GLOBALS['p1_db'][ 900002 ] );
	return json_encode( array( $base, $state1['movements'] ) );
}

/** Un importe ilegible en una página de tres: el del medio va a revisión y los otros dos se concilian. */
function p1_unreadable(): string {
	$w                  = p1_world();
	$GLOBALS['p1_page'] = array();
	foreach ( array( 71001 => '1000.00', 71002 => '19990,5', 71003 => '1000.00' ) as $id => $total ) {
		$order                                    = new WC_Order( $id, 'processing' );
		$order->total                             = $total;
		$order->date_paid                         = true;
		$order->transaction_id                    = 'tx-' . $id;
		$order->meta['_bsc_wompi_approved_id']    = 'tx-' . $id;
		$order->meta['_bsc_wompi_approved_cents'] = '100000';
		$GLOBALS['p1_db'][ $id ]                  = $order;
		$GLOBALS['p1_page'][]                     = $order;
	}
	$reader = new WooOrderReader( static fn( object $order ): bool => $order->is_paid() );
	$page   = $reader->paid_page( P1_FROM, P1_UNTIL, 1 );
	p1_check( 3 === count( $page ) && 'amount_unreadable' === ( $page[1]['unreadable'] ?? '' ) && 100000 === $page[0]['total_minor'] && 100000 === $page[2]['total_minor'], 'La lectura contiene el pedido ilegible y entrega los otros dos.' );
	$audits = new ArrayObject();
	$ledger = new ReconcilePayments( $w['store'], array( $reader, 'paid_page' ), static fn(): array => array() );
	$run    = new RecoverPayments( $ledger, static fn( array $report ): int => $w['service']->observe( $report ), static function ( string $a, string $b ) use ( $audits ): void {
		$audits[] = $a;
	} );
	$out    = $run->run( P1_FROM, P1_UNTIL, '2026-12-20 12:00:00.000000', true );
	$rows   = $w['store']->rows['movements'] ?? array();
	$ids    = array_values( array_unique( array_map( static fn( array $r ): int => $r['order_id'], $rows ) ) );
	sort( $ids );
	p1_check( array( 71001, 71003 ) === $ids && 2 === count( $rows ), 'Los dos pedidos legibles se concilian y el ilegible no asienta nada.' );
	p1_check( 1 === $out['unverified'] && 1 === $out['flagged'] && 3 === $out['orders'], 'El informe cuenta un pedido sin verificar y uno marcado.' );
	p1_check( 1 === $w['reviews']->count() && '' !== (string) $GLOBALS['p1_db'][71002]->get_meta( '_bsc_chat_payment_review' ) && '' === (string) $GLOBALS['p1_db'][71001]->get_meta( '_bsc_chat_payment_review' ), 'Solo el pedido ilegible queda por revisar.' );
	p1_check( 1 === count( $GLOBALS['p1_notes'] ) && str_contains( $GLOBALS['p1_notes'][0], '(amount_unreadable)' ), 'Con su nota y su motivo.' );
	$again = $run->run( P1_FROM, P1_UNTIL, '2026-12-20 12:00:00.000000', true );
	p1_check( 2 === count( $w['store']->rows['movements'] ) && 1 === $w['reviews']->count() && 1 === count( $GLOBALS['p1_notes'] ) && 1 === $again['unverified'], 'Repetir no duplica asientos ni notas.' );
	// Por pedido, la vía del evento también lo contiene.
	$GLOBALS['p1_orders_reader'] = $reader;
	$single = $reader->order( 71002 );
	p1_check( 'amount_unreadable' === ( $single['unreadable'] ?? '' ), 'La lectura de un solo pedido también lo marca.' );
	$GLOBALS['p1_page'] = array();
	return json_encode( array( $ids, $out['unverified'], $out['flagged'] ) );
}

/** Importes en cadena decimal, sin flotantes. */
function p1_money(): string {
	$reader = new WooOrderReader( static fn( object $order ): bool => true );
	$cases  = array(
		array( '19990.005', 1999001 ),
		array( '-19990.005', -1999001 ),
		array( '0.005', 1 ),
		array( '0.004', 0 ),
		array( '1.005', 101 ),
		array( '9.99', 999 ),
		array( '0.30000000000000004', 30 ),
		array( 0.1 + 0.2, 30 ),
		array( '1,234.50', 123450 ),
		array( '1,234,567.89', 123456789 ),
		array( '1234567.89', 123456789 ),
		array( '12345678901.99', 1234567890199 ),
		array( '1000000', 100000000 ),
		array( '99.995', 10000 ),
		array( '', 0 ),
		array( 1500, 150000 ),
	);
	foreach ( $cases as [ $in, $out ] ) {
		p1_check( $out === $reader->minor( $in ), 'minor(' . var_export( $in, true ) . ') = ' . $out . ', fue ' . $reader->minor( $in ) );
	}
	p1_check( 30 === $reader->minor( '0.1' ) + $reader->minor( '0.2' ), '0.1 + 0.2 suma 30 centavos exactos.' );
	foreach ( array( '1.234,50', 'abc', '1e3', '12,34', '--5', '1.2.3' ) as $bad ) {
		$threw = false;
		try {
			$reader->minor( $bad );
		} catch ( InvalidArgumentException $error ) {
			$threw = true;
		}
		p1_check( $threw, 'Un importe dudoso se rechaza: ' . $bad );
	}
	// Por el contrato del pedido: el total y la devolución salen de la misma conversión.
	$GLOBALS['p1_db'] = array( P1_ORDER => new WC_Order( P1_ORDER, 'processing' ) );
	$GLOBALS['p1_db'][ P1_ORDER ]->total = '19990.005';
	$snapshot = $reader->order( P1_ORDER );
	p1_check( 1999001 === $snapshot['total_minor'] && 1999001 === ( $snapshot['lines'][0]['net_minor'] ?? 0 ), 'El pedido normalizado usa la conversión decimal.' );
	return 'importes';
}

/** Estructura: el cableado de `Module` y las capas. */
function p1_wiring( string $root ): void {
	$module = (string) file_get_contents( $root . '/src/Module.php' );
	p1_check( str_contains( $module, 'self::reconcile_order()->paid(' ) && str_contains( $module, "'woocommerce_order_refunded', array( self::class, 'on_order_refunded' )" ) && str_contains( $module, 'self::reconcile_order()->refunded(' ), 'Module cuelga el cobro y la devolución en ReconcileOrder.' );
	$source = (string) file_get_contents( $root . '/src/Application/Sales/ReconcileOrder.php' );
	p1_check( ! str_contains( $source, 'Infrastructure' ), 'La aplicación no importa infraestructura.' );
	p1_check( str_contains( $module, "user_can( self::current_user(), 'bsc_chat_configure' ) || user_can( self::current_user(), 'bsc_chat_assign' )" ) && str_contains( $module, 'self::reconcile_order()->observe( $report )' ) && str_contains( $module, 'new RecoverPayments(' ), 'Module cuelga el contador (con permiso), el barrido y la recuperación.' );
	p1_check( str_contains( (string) file_get_contents( $root . '/src/Admin/InstallCommand.php' ), 'function recover_payments(' ), 'Existe la orden wp bsc-chat recover_payments.' );
	p1_check( ! str_contains( (string) file_get_contents( $root . '/src/Application/Analytics/RecoverPayments.php' ), 'OnPaid' ), 'La recuperación no conoce el aviso de pago.' );
	p1_check( ! preg_match( '/function\s+\w+\s*\(\s*(string|mixed)\s+\$(text|message|body)/', $source ), 'Ningún punto de entrada recibe el texto de la clienta.' );
}

// ------------------------------------------------------------------ parte 2: procesos reales sobre MySQL

/** Vista del pedido con los hechos que ya existían en cada momento. */
function p1_version( int $order_id, int $n ): array {
	$lines  = array( array( 'item_id' => 11, 'product_id' => 5, 'variation_id' => 0, 'qty' => 2, 'net_minor' => 100000 ) );
	$refund = static fn( int $id, int $amount, int $at ): array => array(
		'refund_id'    => $id,
		'at'           => gmdate( 'Y-m-d H:i:s', $at ) . '.000000',
		'amount_minor' => $amount,
		'lines'        => array( array( 'parent_item_id' => 11, 'product_id' => 5, 'variation_id' => 0, 'qty' => 1, 'net_minor' => $amount ) ),
	);
	$all    = array( $refund( 301, 30000, P1_PAID_AT + 3600 ), $refund( 302, 70000, P1_PAID_AT + 7200 ), $refund( 303, 10000, P1_PAID_AT + 10800 ) );
	return array(
		'order_id'       => $order_id,
		'currency'       => 'COP',
		'total_minor'    => 100000,
		'source'         => 'wompi',
		'paid'           => true,
		'paid_at'        => gmdate( 'Y-m-d H:i:s', P1_PAID_AT ) . '.000000',
		'proof'          => 'tx-' . $order_id,
		'approved_minor' => 100000,
		'lines'          => $lines,
		'refunds'        => array_slice( $all, 0, $n ),
	);
}

/**
 * Hijo de la carrera: su propia conexión, el almacén real y un orden propio.
 *
 * @param string $prefix Prefijo de tablas.
 * @param int    $index Número de hijo.
 * @param mysqli $conn Conexión propia.
 */
function p1_child( string $prefix, int $index, mysqli $conn ): void {
	$db    = new P1Db( $conn, $prefix );
	$store = new MySqlAnalyticsStore( $db );
	$none  = static fn(): array => array();
	$paid  = new class() implements PaidLedger {
		/** @param int $order_id Pedido. */
		public function order( int $order_id ): ?array {
			return array( 'cart_id' => 'cart-1' );
		}
		/** @param int $order_id Pedido. */
		public function payment_in_progress( int $order_id ): int {
			return 0;
		}
		/** @param int $order_id Pedido. */
		public function row( int $order_id ): ?array {
			return null;
		}
		/** @param int $order_id Pedido. @param string $key Huella. */
		public function verify( int $order_id, string $key ): string {
			return self::MISSING;
		}
		/** @param int $order_id Pedido. @param string $reason Motivo. */
		public function review( int $order_id, string $reason ): void {
			$GLOBALS['p1_child_reviews'][] = $order_id . ':' . $reason;
		}
		/** @param int $limit Límite. @param int $days Días. */
		public function pending( int $limit, int $days ): array {
			return array();
		}
	};
	// Orden y vista distintos por hijo, incluidas devoluciones antes que el cobro del propio hijo.
	$plans   = array(
		array( array( 'paid', 3 ), array( 'refunded', 4 ), array( 'paid', 2 ) ),
		array( array( 'refunded', 1 ), array( 'paid', 2 ), array( 'refunded', 3 ) ),
		array( array( 'refunded', 4 ), array( 'refunded', 2 ), array( 'paid', 3 ) ),
		array( array( 'paid', 0 ), array( 'paid', 3 ), array( 'refunded', 3 ), array( 'paid', 4 ) ),
	);
	$current = array( 'n' => 0, 'mode' => 1 );
	$service = new ReconcileOrder(
		static function ( int $id ) use ( &$current ): ?array {
			$order = p1_version( $id, $current['n'] );
			if ( 2 === $current['mode'] ) {
				$order['approved_minor'] = 90000;
			}
			return $order;
		},
		new ReconcilePayments( $store, $none, $none ),
		static function ( int $id ) use ( $db ): string {
			usleep( 20000 );
			$db->query( $db->prepare( "INSERT IGNORE INTO `{$db->prefix}p1_confirm` (order_id) VALUES (%s)", (string) $id ) );
			return $db->affected() > 0 ? OnPaid::SENT : OnPaid::DUPLICATE;
		},
		$paid
	);
	echo "READY\n";
	fgets( STDIN );
	foreach ( $plans[ $index ] as [ $method, $n ] ) {
		foreach ( array( 'good' => 1, 'bad' => 2 ) as $mode ) {
			$current = array( 'n' => $n, 'mode' => $mode );
			$id      = 1 === $mode ? 900001 : 900002;
			usleep( 1000 * ( ( $index * 7 + $n ) % 5 ) );
			'paid' === $method ? $service->paid( $id ) : $service->refunded( $id );
		}
	}
	foreach ( (array) ( $GLOBALS['p1_child_reviews'] ?? array() ) as $review ) {
		$db->query( $db->prepare( "INSERT IGNORE INTO `{$db->prefix}p1_review` (tag) VALUES (%s)", $review ) );
	}
	echo "DONE\n";
}

/** Conexión mínima con la forma de wpdb que usa el almacén analítico. */
final class P1Db {
	public string $last_error = '';
	/** @param mysqli $conn Conexión. @param string $prefix Prefijo. */
	public function __construct( private mysqli $conn, public string $prefix ) {}
	/** @param string $sql Consulta. @param string ...$values Valores. */
	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->conn->real_escape_string( $v ) . "'", $values ) );
	}
	/** @param string $sql Consulta. */
	public function query( string $sql ): bool {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}
	/** Filas afectadas por la última sentencia. */
	public function affected(): int {
		return $this->conn->affected_rows;
	}
	/** @param string $sql Consulta. @param string $format Formato. */
	public function get_results( string $sql, string $format ): array {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}
	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( P1Db::class, 'wpdb' );

$mysql = static function (): mysqli {
	$host = (string) getenv( 'BSC_CHAT_TEST_DB_HOST' );
	$port = (int) substr( $host, (int) strrpos( $host, ':' ) + 1 );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', $host ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ) ) || 'root' === strtolower( (string) getenv( 'BSC_CHAT_TEST_DB_USER' ) ) || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "PAGO01 requiere MySQL desechable autorizado (bash tools/chat-test.sh PAGO01).\n" );
		exit( 1 );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$c = mysqli_connect( '127.0.0.1', (string) getenv( 'BSC_CHAT_TEST_DB_USER' ), (string) getenv( 'BSC_CHAT_TEST_DB_PASSWORD' ), (string) getenv( 'BSC_CHAT_TEST_DB_NAME' ), $port );
	if ( ! $c instanceof mysqli ) {
		fwrite( STDERR, "PAGO01 no pudo conectar.\n" );
		exit( 1 );
	}
	return $c;
};

if ( '--child' === ( $argv[1] ?? '' ) ) {
	p1_child( (string) $argv[2], (int) $argv[3], $mysql() );
	exit( 0 );
}

/**
 * Cuatro procesos reales concilian dos pedidos a la vez; el padre revisa lo asentado.
 *
 * @param mysqli $conn Conexión del padre.
 * @param string $prefix Prefijo propio.
 * @return string Huella del resultado.
 */
function p1_race( mysqli $conn, string $prefix ): string {
	$db    = new P1Db( $conn, $prefix );
	$store = new MySqlAnalyticsStore( $db );
	$store->migrate();
	$errors = array();
	$db->query( "CREATE TABLE `{$prefix}p1_confirm` (order_id VARCHAR(20) NOT NULL PRIMARY KEY)" );
	$db->query( "CREATE TABLE `{$prefix}p1_review` (tag VARCHAR(64) NOT NULL PRIMARY KEY)" );
	try {
		$children = array();
		for ( $i = 0; $i < 4; ++$i ) {
			$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, (string) $i ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $errors[ $i ] = (string) tempnam( sys_get_temp_dir(), 'p1e' ), 'w' ) ), $pipes );
			p1_check( is_resource( $process ), 'no se pudo iniciar el hijo' );
			if ( getenv( 'P1_DEBUG' ) ) {
				fwrite( STDERR, "spawn $i\n" );
			}
			p1_check( "READY\n" === fgets( $pipes[1] ), 'hijo no preparado: ' . (string) file_get_contents( $errors[ $i ] ) );
			$children[] = array( $process, $pipes );
		}
		foreach ( $children as [ $process, $pipes ] ) {
			fwrite( $pipes[0], "GO\n" );
			fflush( $pipes[0] );
		}
		foreach ( $children as $i => [ $process, $pipes ] ) {
			p1_check( "DONE\n" === fgets( $pipes[1] ), 'el hijo no terminó: ' . (string) file_get_contents( $errors[ $i ] ) );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			p1_check( 0 === proc_close( $process ), 'el hijo falló' );
		}
		$count = static fn( string $sql ): int => (int) $db->get_var( $sql );
		$t     = $prefix . 'bsc_bi_movements';
		p1_check( 3 === $count( "SELECT COUNT(*) FROM `{$t}` WHERE order_id=900001" ), 'Pedido bueno: cobro y dos devoluciones, una sola vez cada uno.' );
		p1_check( 1 === $count( "SELECT COUNT(*) FROM `{$t}` WHERE order_id=900001 AND kind='payment'" ) && 2 === $count( "SELECT COUNT(*) FROM `{$t}` WHERE order_id=900001 AND kind='refund'" ), 'Un cobro y dos devoluciones.' );
		p1_check( 0 === $count( "SELECT SUM(amount_minor) FROM `{$t}` WHERE order_id=900001" ), 'Neto cero: ni duplicado ni negativo, y la devolución de más (303) quedó retenida.' );
		p1_check( 0 === $count( "SELECT COUNT(*) FROM `{$t}` WHERE order_id=900002" ), 'Pedido con importe distinto: sin asientos.' );
		p1_check( 1 === $count( "SELECT COUNT(*) FROM `{$prefix}p1_confirm` WHERE order_id=900001" ), 'Una sola confirmación del pedido bueno.' );
		p1_check( 0 === $count( "SELECT COUNT(*) FROM `{$prefix}p1_confirm` WHERE order_id=900002" ), 'Ninguna confirmación del pedido a revisión.' );
		p1_check( 1 === $count( "SELECT COUNT(*) FROM `{$prefix}p1_review` WHERE tag='900002:amount_mismatch'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$prefix}p1_review`" ), 'El pedido a revisión se marca por su motivo y nada más.' );
		$lines = $count( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_signals` WHERE order_id=900001" );
		p1_check( 3 === $lines && 0 === $count( "SELECT SUM(item_net_minor) FROM `{$prefix}bsc_bi_signals` WHERE order_id=900001" ), 'Líneas: una vendida y dos devueltas, que se compensan.' );
		// Repetir desde el estado asentado no cambia nada.
		$none = static fn(): array => array();
		$one  = new ReconcilePayments( $store, $none, $none );
		$one->reconcile_order( p1_version( 900001, 3 ) );
		p1_check( 3 === $count( "SELECT COUNT(*) FROM `{$t}` WHERE order_id=900001" ) && 0 === $count( "SELECT SUM(amount_minor) FROM `{$t}` WHERE order_id=900001" ), 'Repetir no cambia lo asentado.' );
	} finally {
		foreach ( $errors ?? array() as $file ) {
			unlink( $file );
		}
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
		$db->query( "DROP TABLE IF EXISTS `{$prefix}p1_confirm`" );
		$db->query( "DROP TABLE IF EXISTS `{$prefix}p1_review`" );
	}
	return 'carrera';
}

try {
	p1_wiring( $root );
	$scenarios = array( 'p1_approved_twice', 'p1_wrong_amount', 'p1_refunds', 'p1_disorder_and_interruption', 'p1_visibility', 'p1_recovery', 'p1_unreadable', 'p1_money' );
	$first     = array();
	foreach ( $scenarios as $name ) {
		$first[ $name ] = $name();
	}
	// Desde un estado limpio y en orden inverso: el mismo resultado.
	$second = array();
	foreach ( array_reverse( $scenarios ) as $name ) {
		$second[ $name ] = $name();
	}
	ksort( $first );
	ksort( $second );
	p1_check( $first === $second, 'Repetir desde un estado limpio, en otro orden, da el mismo resultado.' );
	p1_check( 0 === $GLOBALS['p1_outbound'], 'Sin efectos externos.' );
	echo "PAGO01 en memoria OK\n";
	p1_check( 'carrera' === p1_race( $mysql(), 't' . bin2hex( random_bytes( 5 ) ) . '_' ), 'Carrera real.' );
	echo "PAGO01 MySQL OK\n";
	echo "OK PAGO01\n";
	exit( 0 );
} catch ( Throwable $error ) {
	fwrite( STDERR, 'PAGO01 FALLA: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	exit( 1 );
}
