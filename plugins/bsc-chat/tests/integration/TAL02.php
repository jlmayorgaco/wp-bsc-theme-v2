<?php
/**
 * Reserva por carrito y confirmación del taller (TAL02).
 *
 * Carga el código REAL de `plugins/talleres` (`store.php` y `orders.php`: cupos, reserva, confirmación y liberación) y el
 * `BSC_DB_Lock` real sobre la base desechable. Son dobles solo WordPress y WooCommerce (pedido, publicaciones, metadatos) y las
 * funciones del carrito de `checkout.php`, que necesitan una tienda completa. Los pedidos y los metadatos viven en tablas de la
 * base, así que los procesos hijos de las carreras ven lo mismo que el padre. Datos sintéticos, sin red. Cada escenario crea su
 * propio taller y pedido: la lista corre directa e invertida y las tablas se borran al final.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Workshops\OnBookingConfirmed;
use BSC\Chat\Application\Workshops\PrepareBookingLink;
use BSC\Chat\Application\Workshops\QuoteSeats;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Store\WorkshopCatalog;
use BSC\Chat\Infrastructure\Store\WorkshopCheckout;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\WorkshopBookings;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
$root = dirname( __DIR__, 2 );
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
require_once $root . '/src/Ports/Clock.php';
require_once $root . '/tests/Fakes/FixedClock.php';

// ------------------------------------------------------------------ dobles de WordPress

/** Error de WordPress. */
class WP_Error {
	/** @param string $code Código. @param string $message Mensaje. */
	public function __construct( private string $code = '', private string $message = '' ) {}

	/** Código. */
	public function get_error_code(): string {
		return $this->code;
	}

	/** Mensaje. */
	public function get_error_message(): string {
		return $this->message;
	}
}

/** @param mixed $value Valor. */
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}
/** @param mixed $data Datos. */
function wp_json_encode( mixed $data ): string|false {
	return json_encode( $data );
}
/** @param mixed ...$args Argumentos. */
function wp_cache_delete( mixed ...$args ): bool {
	return true;
}
/** @param mixed ...$args Argumentos. */
function add_action( mixed ...$args ): bool {
	return true;
}
/** @param mixed ...$args Argumentos. */
function add_filter( mixed ...$args ): bool {
	return true;
}
/** @param string $name Opción. @param mixed $fallback Valor por defecto. */
function get_option( string $name, mixed $fallback = false ): mixed {
	return $fallback;
}
/** @param mixed ...$args Argumentos. */
function wp_schedule_single_event( mixed ...$args ): bool {
	return true;
}
/** Entorno. */
function wp_get_environment_type(): string {
	return 'local';
}
/** @param string $email Correo. */
function sanitize_email( string $email ): string {
	return $email;
}
/** Correo de Talleres (fuera de alcance). */
function bsc_workshops_kick_mail(): void {}
/** @param int $id Taller. @param array<string,mixed> $settings Ajustes. */
function bsc_workshops_queue_waiting( int $id, array $settings ): bool {
	return true;
}

/** Superficie mínima de wpdb sobre una conexión real. */
final class Tal02Db {
	public string $last_error = '';
	public int $insert_id     = 0;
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

	/** @param mixed $value Valor. */
	private function lit( mixed $value ): string {
		return is_int( $value ) ? (string) $value : "'" . $this->connection->real_escape_string( (string) $value ) . "'";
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

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. */
	public function insert( string $table, array $data ): int|false {
		$cols = implode( ',', array_map( static fn( string $c ): string => '`' . $c . '`', array_keys( $data ) ) );
		$vals = implode( ',', array_map( fn( mixed $v ): string => $this->lit( $v ), $data ) );
		$done = $this->query( "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals})" );
		if ( false === $done ) {
			return false;
		}
		$this->insert_id = (int) $this->connection->insert_id;
		return (int) $done;
	}

	/** @param string $table Tabla. @param array<string,mixed> $data Datos. @param array<string,mixed> $where Condición. */
	public function update( string $table, array $data, array $where ): int|false {
		$set = implode( ',', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $data ), $data ) );
		$on  = implode( ' AND ', array_map( fn( string $c, mixed $v ): string => '`' . $c . '`=' . $this->lit( $v ), array_keys( $where ), $where ) );
		$r   = $this->query( "UPDATE `{$table}` SET {$set} WHERE {$on}" );
		return false === $r ? false : (int) $r;
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<object|array<string,mixed>> */
	public function get_results( string $sql, string $format = OBJECT ): array {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( ! $r instanceof mysqli_result ) {
			return array();
		}
		$rows = $r->fetch_all( MYSQLI_ASSOC );
		return OBJECT === $format ? array_map( static fn( array $row ): object => (object) $row, $rows ) : $rows;
	}

	/** @param string $sql Consulta. */
	public function get_row( string $sql ): ?object {
		$rows = $this->get_results( $sql );
		return $rows[0] ?? null;
	}

	/** @param string $sql Consulta. @return list<string> */
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql, ARRAY_A ) );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql, ARRAY_A );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}

	/** Sentencias de escritura registradas, sin las de control de transacción. @return list<string> */
	public function writes(): array {
		return array_values( array_filter( $this->log, static fn( string $s ): bool => 1 === preg_match( '/^(INSERT|UPDATE|DELETE)/', $s ) ) );
	}
}
class_alias( Tal02Db::class, 'wpdb' );

/** Tabla del doble. @param string $name Nombre lógico. */
function t2_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'tal02_' . $name;
}

/** Publicación de WordPress: solo lo que lee Talleres. */
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'bsc_workshop';
	public string $post_status = 'publish';
	public string $post_title = '';
	public string $post_password = '';
}

/** @param int $id Publicación. */
function get_post( int $id ): ?WP_Post {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, status FROM `' . t2_table( 'posts' ) . '` WHERE id = %d', $id ) );
	if ( null === $row ) {
		return null;
	}
	$post              = new WP_Post();
	$post->ID          = (int) $row->id;
	$post->post_status = (string) $row->status;
	$post->post_title  = (string) $row->title;
	return $post;
}
/** @param array<string,mixed> $args Argumentos. @return list<object> */
function get_posts( array $args ): array {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_col( 'SELECT id FROM `' . t2_table( 'posts' ) . '` ORDER BY id ASC' ) as $id ) {
		$post = get_post( (int) $id );
		if ( null !== $post && in_array( $post->post_status, (array) $args['post_status'], true ) ) {
			$out[] = $post;
		}
	}
	return $out;
}
/** @param int $id Publicación. @param string $key Clave. @param bool $single Uno. */
function get_post_meta( int $id, string $key, bool $single = false ): mixed {
	global $wpdb;
	if ( '_bsc_workshop_demo' === $key ) {
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT demo FROM `' . t2_table( 'posts' ) . '` WHERE id = %d', $id ) ) ? 1 : '';
	}
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM `' . t2_table( 'posts' ) . '` WHERE id = %d', $id ) );
	return null === $json ? '' : json_decode( $json, true );
}

/** Ítem de pedido del doble. */
final class Tal02Item {
	/** @param array<string,mixed> $data Datos del ítem. */
	public function __construct( private array $data ) {}

	/** @param string $key Clave. */
	public function get_meta( string $key ): mixed {
		return match ( $key ) {
			'_bsc_workshop_id'   => $this->data['wid'] > 0 ? $this->data['wid'] : '',
			'_bsc_workshop_slot' => $this->data['slot'],
			default              => '',
		};
	}

	/** Línea. */
	public function get_id(): int {
		return (int) $this->data['item_id'];
	}

	/** Cantidad. */
	public function get_quantity(): int {
		return (int) $this->data['qty'];
	}

	/** Importe. */
	public function total(): float {
		return (float) $this->data['total'];
	}

	/** Impuestos. @return array{total:array<int,float>} */
	public function get_taxes(): array {
		return array( 'total' => array() );
	}
}

/** Pedido de WooCommerce: solo lo que leen Talleres y el adaptador. Todo vive en la base. */
class WC_Order {
	/** @var array<string,mixed> */
	private array $row;

	/** @param int $id Pedido. */
	public function __construct( private int $id ) {
		global $wpdb;
		$row       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . t2_table( 'orders' ) . '` WHERE id = %d', $id ), ARRAY_A );
		$this->row = $row[0] ?? array();
	}

	/** Existe. */
	public function exists(): bool {
		return array() !== $this->row;
	}

	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}

	/** Número. */
	public function get_order_number(): string {
		return (string) $this->id;
	}

	/** Estado. */
	public function get_status(): string {
		return (string) $this->row['status'];
	}

	/** @param string|list<string> $status Estados. */
	public function has_status( string|array $status ): bool {
		return in_array( $this->get_status(), (array) $status, true );
	}

	/** Pasarela. */
	public function get_payment_method(): string {
		return (string) $this->row['method'];
	}

	/** Transacción. */
	public function get_transaction_id(): string {
		return (string) $this->row['txn'];
	}

	/** Total. */
	public function get_total(): float {
		return (float) $this->row['total'];
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?DateTimeImmutable {
		return '1' === (string) $this->row['paid'] ? new DateTimeImmutable() : null;
	}

	/** Nombre. */
	public function get_billing_first_name(): string {
		return 'Clienta';
	}

	/** Apellido. */
	public function get_billing_last_name(): string {
		return 'Prueba ' . $this->id;
	}

	/** Correo sintético. */
	public function get_billing_email(): string {
		return 'tal02-' . $this->id . '@example.invalid';
	}

	/** @return list<Tal02Item> */
	public function get_items(): array {
		return array_map( static fn( array $item ): Tal02Item => new Tal02Item( $item ), (array) json_decode( (string) $this->row['items'], true ) );
	}

	/** @param int $item_id Línea. */
	public function get_qty_refunded_for_item( int $item_id ): int {
		return 0;
	}

	/** @param int $item_id Línea. */
	public function get_total_refunded_for_item( int $item_id ): float {
		return 0.0;
	}

	/** @param int $item_id Línea. @param int|string $rate Tarifa. */
	public function get_tax_refunded_for_item( int $item_id, int|string $rate ): float {
		return 0.0;
	}

	/** @param Tal02Item $item Línea. @param bool $tax Con impuestos. @param bool $round Redondear. */
	public function get_line_total( Tal02Item $item, bool $tax = true, bool $round = true ): float {
		return $item->total();
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** @param string $key Clave. @param bool $single Uno. */
	public function get_meta( string $key, bool $single = true ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . t2_table( 'meta' ) . '` WHERE order_id = %d AND k = %s', $this->id, $key ) );
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t2_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $this->id, $key, $value ) );
	}

	/** Los metadatos se escriben al instante en el doble. */
	public function save(): int {
		return $this->id;
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t2_table( 'notes' ) . '` (order_id, note) VALUES (%d, %s)', $this->id, $note ) );
	}
}
/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	$order = new WC_Order( $id );
	return $order->exists() ? $order : null;
}

// Talleres real: reglas de cupos y sincronización de pedidos. Sus `add_action` son inertes.
require_once dirname( __DIR__, 4 ) . '/includes/class-bsc-db-lock.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/store.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/orders.php';

// `checkout.php` necesita una tienda completa: de él solo se toma el texto real de la política de cupos.
$tal_checkout = (string) file_get_contents( dirname( __DIR__, 4 ) . '/plugins/talleres/checkout.php' );
if ( 1 !== preg_match( "/function bsc_workshops_seat_policy\(\): string \{\s*return '([^']+)';/", $tal_checkout, $tal_policy ) ) {
	fwrite( STDERR, "No se encontró la política de cupos en checkout.php.\n" );
	exit( 1 );
}
$GLOBALS['tal_policy'] = $tal_policy[1];
$GLOBALS['tal_terms']  = false;
$GLOBALS['tal_cart']   = array();
/** Política publicada por Talleres. */
function bsc_workshops_seat_policy(): string {
	return $GLOBALS['tal_policy'];
}
/** Términos aceptados en la sesión. */
function bsc_workshops_terms_accepted(): bool {
	return $GLOBALS['tal_terms'];
}
/**
 * Doble del carrito: aplica la misma regla de cupos que `bsc_workshops_add_to_cart` real y deja constancia.
 *
 * @param int    $id Taller.
 * @param string $slot Horario.
 * @param int    $seats Personas.
 */
function bsc_workshops_add_to_cart( int $id, string $slot, int $seats ): string {
	$settings = bsc_workshops_settings( $id );
	if ( empty( $settings['slots'][ $slot ] ) || $settings['price'] <= 0 ) {
		return 'closed';
	}
	if ( bsc_workshops_available( $settings['slots'][ $slot ], bsc_workshops_counts( $id )[ $slot ] ?? 0 ) < $seats ) {
		return 'full';
	}
	$GLOBALS['tal_cart'][] = array( $id, $slot, $seats );
	return 'cart';
}

// ------------------------------------------------------------------ dobles del chat

/** Almacén de hilos en memoria con control de versión, como el real. */
final class Tal02Threads implements ConversationStore {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,list<Message>> */
	public array $messages = array();
	/** Escrituras que fallan por versión antes de aceptar una. */
	public int $conflicts = 0;

	/** @param string $id Hilo. @param int $team Equipo. @param ConversationState $state Estado. */
	public function seed( string $id, int $team, ConversationState $state = ConversationState::Bot ): void {
		$this->threads[ $id ]  = new Conversation( $id, 'identity-' . $id, $team, $state, ConversationState::Human === $state ? 7 : null );
		$this->messages[ $id ] = array();
	}

	/** @param Identity $identity Identidad. */
	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'unused' );
	}

	/** @param string $identity_id Identidad. @param int $team_id Equipo. */
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'unused' );
	}

	/** @param string $id Hilo. @param int $team_id Equipo. */
	public function get( string $id, int $team_id ): ?Conversation {
		$thread = $this->threads[ $id ] ?? null;
		return null !== $thread && $thread->team_id === $team_id ? $thread : null;
	}

	/** @param Conversation $thread Hilo. @param int $expected Versión. @param int|null $actor_id Actor. */
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		throw new LogicException( 'unused' );
	}

	/** @param string $id Hilo. @param int $team_id Equipo. @param Message $message Mensaje. @param int $expected Versión. */
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$thread = $this->get( $id, $team_id );
		if ( null === $thread || $thread->version !== $expected || $this->conflicts > 0 ) {
			if ( $this->conflicts > 0 ) {
				--$this->conflicts;
				// Otra persona escribió entre la lectura y el mensaje.
				$this->threads[ $id ] = $this->bump( $thread, $thread->sequence_no );
			}
			throw new DomainException( 'stale_thread' );
		}
		$this->messages[ $id ][] = $message;
		$this->threads[ $id ]    = $this->bump( $thread, $message->sequence_no );
		return $this->threads[ $id ];
	}

	/** @param Conversation $thread Hilo. @param int $sequence Posición. */
	private function bump( Conversation $thread, int $sequence ): Conversation {
		return new Conversation( $thread->id, $thread->identity_id, $thread->team_id, $thread->state, $thread->owner_id, $thread->version + 1, $thread->generation, $sequence );
	}

	/** @param string $id Hilo. @param int $team_id Equipo. @param int $after Posición. @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->messages[ $id ] ?? array();
	}

	/** @param string $id Hilo. @param int $team_id Equipo. @param int $agent_id Agente. @param int $sequence Posición. */
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	/** @param string $id Hilo. @param int $team_id Equipo. @param int $agent_id Agente. */
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Unidad de trabajo sin transacción propia: el almacén en memoria no necesita una. */
final class Tal02Work implements UnitOfWork {
	/** @param callable $operation Operación. */
	public function run( callable $operation ): mixed {
		return $operation();
	}

	/** @param callable $operation Operación. */
	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

/**
 * Plantilla `workshop-booking.md` con las reglas de `MarkdownReplies::render`. `MarkdownReplies` aún no la conoce (falta la
 * entrada en MARKERS y en el compilador): esta copia aplica el mismo contrato para probar el texto y los marcadores.
 */
final class Tal02Copy implements ReplyComposer {
	public const MARKERS = array( 'workshop', 'slot', 'seats', 'order', 'expires' );
	/** @var list<string> */
	public array $rendered = array();

	/** @param string $text Texto de la plantilla. */
	public function __construct( private string $text ) {}

	/** @param string $template Clave. @param array<string,string> $variables Valores. */
	public function render( string $template, array $variables = array() ): string {
		if ( 'workshop-booking' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS, true ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) || 1 !== preg_match( '//u', $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		$rest = preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $marker ) use ( $values ): string {
				if ( ! array_key_exists( $marker[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$this->text
		);
		if ( null === $rest || str_contains( $rest, '{{' ) || str_contains( $rest, '}}' ) ) {
			throw new InvalidArgumentException( 'invalid_placeholder' );
		}
		return trim( strtr( $this->text, $values ) );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function t2_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Pila de la ficha sobre la conexión.
 *
 * @param string $text Texto de la plantilla.
 * @return array<string,mixed>
 */
function t2_stack( string $text ): array {
	global $wpdb;
	$threads = new Tal02Threads();
	$flags   = new ArrayObject( array( 'enabled' => true ) );
	$sent    = new ArrayObject();
	$clock   = new FixedClock( new DateTimeImmutable( '@' . time() ) );
	$books   = new WorkshopCheckout( $wpdb );
	$quotes  = new QuoteSeats( new WorkshopCatalog() );
	return array(
		'threads' => $threads,
		'flags'   => $flags,
		'sent'    => $sent,
		'clock'   => $clock,
		'books'   => $books,
		'copy'    => new Tal02Copy( $text ),
		'link'    => new PrepareBookingLink( $quotes, $books, $clock ),
		'confirm' => new OnBookingConfirmed( $books, $threads, new Tal02Work(), new Tal02Copy( $text ), $clock, static fn( Conversation $c ) => $sent->append( $c->id ), static fn(): bool => $flags['enabled'] ),
	);
}

/** @var int $t2_seq Contador de identificadores del padre. */
$t2_seq = 1000;

/**
 * Taller con un horario futuro.
 *
 * @param int  $capacity Cupos.
 * @param int  $price Precio.
 * @param int  $start Inicio (0: sin hora).
 * @param bool $open Abierto.
 * @param bool $demo Taller de demostración.
 */
function t2_workshop( int $capacity, int $price = 69900, int $start = 0, bool $open = true, bool $demo = false ): int {
	global $wpdb, $t2_seq;
	$id       = ++$t2_seq;
	$settings = array(
		'price' => $price,
		'venue' => 'Sede',
		'image' => 0,
		'slots' => array( 'sat' => array( 'label' => 'Sábado 10 a. m.', 'start' => 0 === $start ? time() + 432000 : $start, 'capacity' => $capacity, 'open' => $open ) ),
	);
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t2_table( 'posts' ) . '` (id, title, status, settings, demo) VALUES (%d, %s, %s, %s, %d)', $id, 'Taller de prueba ' . $id, 'publish', json_encode( $settings ), $demo ? 1 : 0 ) );
	return $id;
}

/**
 * Pedido sintético.
 *
 * @param list<array{wid:int,qty:int}> $lines Líneas: taller 0 es un producto físico.
 * @param string                       $status Estado.
 * @param bool                         $paid Pago acreditado.
 * @param string                       $method Pasarela.
 * @param string                       $thread Hilo ('' sin vínculo).
 */
function t2_order( array $lines, string $status = 'pending', bool $paid = false, string $method = 'wompi', string $thread = '' ): int {
	global $wpdb, $t2_seq;
	$id    = ++$t2_seq;
	$items = array();
	$total = 0;
	foreach ( $lines as $n => $line ) {
		$amount  = $line['qty'] * 62910;
		$total  += $amount;
		$items[] = array( 'item_id' => $id * 10 + $n, 'wid' => $line['wid'], 'slot' => $line['wid'] > 0 ? 'sat' : '', 'qty' => $line['qty'], 'total' => $amount );
	}
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t2_table( 'orders' ) . '` (id, status, method, total, paid, txn, items) VALUES (%d, %s, %s, %d, %d, %s, %s)', $id, $status, $method, $total, $paid ? 1 : 0, $paid ? 'TX' . $id : '', json_encode( $items ) ) );
	if ( $paid ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t2_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $id, '_bsc_wompi_approved_id', 'TX' . $id ) );
	}
	if ( '' !== $thread ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t2_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s), (%d, %s, %s)', $id, '_bsc_chat_thread_id', $thread, $id, '_bsc_chat_team_id', '5' ) );
	}
	return $id;
}

/** @param int $order Pedido. Acredita el pago como lo deja la pasarela y deja que Talleres sincronice. */
function t2_pay( int $order ): mixed {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t2_table( 'orders' ) . '` SET status = %s, paid = 1, txn = %s WHERE id = %d', 'processing', 'TX' . $order, $order ) );
	$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t2_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $order, '_bsc_wompi_approved_id', 'TX' . $order ) );
	return bsc_workshops_sync_order( $order, 'status' );
}

/** @param int $order Pedido. */
function t2_rows( int $order ): array {
	global $wpdb;
	return $wpdb->get_results( 'SELECT workshop_id, slot_key, seats, status, hold_until, receipt_sent, confirmation_sent, reminder_for, reminder_sent, mail_due FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $order . ' ORDER BY id', ARRAY_A );
}

/** @param int $workshop Taller. Plazas que cuentan para el cupo según Talleres. */
function t2_used( int $workshop ): int {
	return bsc_workshops_counts( $workshop )['sat'] ?? 0;
}

/** @param int $order Pedido. @param string $key Clave. */
function t2_meta( int $order, string $key ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . t2_table( 'meta' ) . '` WHERE order_id = %d AND k = %s', $order, $key ) );
}

/** Hilo nuevo en el almacén de la pila. @param array<string,mixed> $s Pila. @param ConversationState $state Estado. */
function t2_thread( array $s, ConversationState $state = ConversationState::Bot ): string {
	global $t2_seq;
	$id = 'th-' . ( ++$t2_seq );
	$s['threads']->seed( $id, 5, $state );
	return $id;
}

/** @param array<string,mixed> $s Pila. @param string $thread Hilo. @return list<Message> */
function t2_customer_messages( array $s, string $thread ): array {
	return array_values( array_filter( $s['threads']->messages[ $thread ], static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $s Pila. @param string $thread Hilo. @return list<Message> */
function t2_internal_messages( array $s, string $thread ): array {
	return array_values( array_filter( $s['threads']->messages[ $thread ], static fn( Message $m ): bool => $m->is_internal() ) );
}

/** Reserva el pedido como lo hace el checkout de Talleres. @param int $order Pedido. */
function t2_checkout( int $order ): mixed {
	return bsc_workshops_sync_order( $order, 'checkout' );
}

// ------------------------------------------------------------------ escenarios

/** Camino normal: enlace, carrito, reserva pendiente con vencimiento, pago, una sola confirmación. @param array<string,mixed> $s Pila. */
function t2_normal( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 3 );
	$thread = t2_thread( $s );
	$ready  = $s['link']->handle( $thread, 5, $w, 'sat', 2 );
	t2_check( PrepareBookingLink::READY === $ready['status'] && 'required' === $ready['terms'], 'normal: enlace listo; los términos los acepta la clienta en el carrito.' );
	t2_check( 12582000 === $ready['link']['total_cents'] && 6291000 === $ready['link']['unit_cents'], 'normal: dos personas con el 10 % de grupo de Talleres.' );
	t2_check( $GLOBALS['tal_policy'] === $ready['policy'], 'normal: la política es la de Talleres, sin copia.' );
	t2_check( 0 === t2_used( $w ), 'normal: preparar el enlace no aparta cupos.' );

	$GLOBALS['tal_cart'] = array();
	$GLOBALS['tal_terms'] = false;
	$applied = $s['link']->apply( $ready['link'] );
	t2_check( PrepareBookingLink::IN_CART === $applied['status'] && true === $applied['terms_pending'], 'normal: al carrito, con los términos pendientes.' );
	t2_check( 1 === count( $GLOBALS['tal_cart'] ) && 0 === t2_used( $w ), 'normal: el carrito no aparta cupos.' );

	$order = t2_order( array( array( 'wid' => $w, 'qty' => 2 ) ), 'pending', false, 'wompi', $thread );
	$r = t2_checkout( $order );
	t2_check( true === $r, 'normal: Talleres reserva en el checkout: ' . ( is_wp_error( $r ) ? $r->get_error_code() . $r->get_error_message() : var_export( $r, true ) ) );
	$rows = t2_rows( $order );
	t2_check( 1 === count( $rows ) && 'pending' === $rows[0]['status'] && 2 === (int) $rows[0]['seats'] && (int) $rows[0]['hold_until'] > time(), 'normal: una fila pendiente con vencimiento.' );
	$state = $s['confirm']->state( $order );
	t2_check( OnBookingConfirmed::PENDING === $state['state'] && (int) $rows[0]['hold_until'] === $state['expires_at'], 'normal: pendiente con el vencimiento real de Talleres.' );
	$text = (string) $s['confirm']->describe( $order );
	t2_check( str_contains( $text, 'pendiente de pago' ) && str_contains( $text, 'Lo guardamos hasta' ) && str_contains( $text, '2 personas' ), 'normal: informa el vencimiento que existe.' );
	t2_check( ! str_contains( $text, 'confirmado' ), 'normal: pendiente no se presenta como confirmado.' );
	t2_check( OnBookingConfirmed::PENDING === $s['confirm']->handle( $order ) && array() === $s['threads']->messages[ $thread ], 'normal: pendiente no escribe al hilo.' );

	t2_check( true === t2_pay( $order ), 'normal: Talleres confirma con el pago.' );
	$rows = t2_rows( $order );
	t2_check( 'confirmed' === $rows[0]['status'] && 0 === (int) $rows[0]['hold_until'], 'normal: fila confirmada.' );
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ), 'normal: confirmación enviada tras estado confirmed.' );
	$bot = t2_customer_messages( $s, $thread );
	t2_check( 1 === count( $bot ) && str_contains( $bot[0]->body, 'quedó confirmado' ) && str_contains( $bot[0]->body, '#' . $order ) && 1 === count( $s['sent'] ), 'normal: un mensaje y una entrega.' );
	t2_check( ! str_contains( $bot[0]->body, 'hasta' ), 'normal: confirmado no repite un vencimiento.' );

	$before = t2_rows( $order );
	t2_check( true === bsc_workshops_sync_order( $order, 'status' ), 'normal: segunda sincronización de Talleres.' );
	t2_check( OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $order ) && OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $order ), 'normal: confirmación repetida.' );
	t2_check( $before === t2_rows( $order ) && 2 === t2_used( $w ), 'normal: no duplica asiento ni toca recordatorios.' );
	t2_check( 1 === count( t2_customer_messages( $s, $thread ) ) && 1 === count( $s['sent'] ), 'normal: sigue habiendo un solo mensaje.' );
	t2_check( 0 === (int) $before[0]['reminder_for'] && 0 === (int) $before[0]['reminder_sent'], 'normal: el chat no programa recordatorios.' );
}

/** Reserva en espera de pago sin vencimiento (en espera de pasarela): no se inventa un plazo. @param array<string,mixed> $s Pila. */
function t2_no_expiry( array $s ): void {
	$w      = t2_workshop( 2 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'on-hold', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ), 'sin vencimiento: Talleres reserva.' );
	t2_check( 0 === (int) t2_rows( $order )[0]['hold_until'], 'sin vencimiento: la fila no vence.' );
	$state = $s['confirm']->state( $order );
	t2_check( OnBookingConfirmed::PENDING === $state['state'] && null === $state['expires_at'], 'sin vencimiento: pendiente sin plazo.' );
	$text = (string) $s['confirm']->describe( $order );
	t2_check( str_contains( $text, 'pendiente de pago' ) && ! str_contains( $text, 'guardamos hasta' ) && ! str_contains( $text, 'libera' ) && str_contains( $text, '1 persona' ), 'sin vencimiento: no informa un vencimiento inexistente.' );
}

/** Dos solicitudes al último cupo: solo una reserva efectiva, con el código real de Talleres. @param array<string,mixed> $s Pila. */
function t2_last_seat( array $s ): void {
	$w      = t2_workshop( 1 );
	$one    = t2_thread( $s );
	$two    = t2_thread( $s );
	$link_a = $s['link']->handle( $one, 5, $w, 'sat', 1 );
	$link_b = $s['link']->handle( $two, 5, $w, 'sat', 1 );
	t2_check( PrepareBookingLink::READY === $link_a['status'] && PrepareBookingLink::READY === $link_b['status'], 'último cupo: ambas ven el cupo.' );
	t2_check( PrepareBookingLink::IN_CART === $s['link']->apply( $link_a['link'] )['status'], 'último cupo: la primera llega al carrito.' );
	$a = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $one );
	$b = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $two );
	t2_check( true === t2_checkout( $a ), 'último cupo: la primera reserva.' );
	$late = t2_checkout( $b );
	t2_check( is_wp_error( $late ) && 'bsc_workshop_full' === $late->get_error_code(), 'último cupo: la segunda recibe «sin cupos».' );
	t2_check( 1 === t2_used( $w ) && array() === t2_rows( $b ), 'último cupo: una sola reserva efectiva.' );
	// La segunda abre su enlace tarde: se revalida y no llega al carrito.
	$GLOBALS['tal_cart'] = array();
	t2_check( PrepareBookingLink::UNAVAILABLE === $s['link']->apply( $link_b['link'] )['status'] && array() === $GLOBALS['tal_cart'], 'último cupo: el enlace se revalida y no añade al carrito.' );
	t2_check( OnBookingConfirmed::RELEASED === $s['confirm']->state( $b )['state'] && OnBookingConfirmed::RELEASED === $s['confirm']->handle( $b ), 'último cupo: la perdedora no recibe confirmación.' );
	t2_check( array() === t2_customer_messages( $s, $two ), 'último cupo: nada para la perdedora.' );
}

/** El vencimiento: Talleres libera y se informa una sola vez. @param array<string,mixed> $s Pila. */
function t2_expired( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 1 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ), 'vencimiento: reserva.' );
	$wpdb->query( 'UPDATE `' . bsc_workshops_table() . '` SET hold_until = ' . ( time() - 30 ) . ' WHERE order_id = ' . $order );
	// Vencido pero Talleres aún no corrió su limpieza: ya no cuenta para el cupo y se informa como vencido.
	t2_check( 0 === t2_used( $w ) && OnBookingConfirmed::EXPIRED === $s['confirm']->state( $order )['state'], 'vencimiento: vencido antes de la limpieza.' );
	t2_check( true === bsc_workshops_sync_order( $order, 'expire' ), 'vencimiento: Talleres libera.' );
	t2_check( 'cancelled' === t2_rows( $order )[0]['status'], 'vencimiento: fila cancelada.' );
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ), 'vencimiento: se informa como vencido.' );
	$bot = t2_customer_messages( $s, $thread );
	t2_check( 1 === count( $bot ) && str_contains( $bot[0]->body, 'se liberó' ) && ! str_contains( $bot[0]->body, 'confirmado' ), 'vencimiento: un aviso de liberación.' );
	t2_check( OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $order ) && 1 === count( t2_customer_messages( $s, $thread ) ), 'vencimiento: no se repite.' );
	// Un pedido cancelado por la persona no es un vencimiento.
	$gone = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $gone ), 'vencimiento: otra reserva.' );
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t2_table( 'orders' ) . '` SET status = %s WHERE id = %d', 'cancelled', $gone ) );
	t2_check( true === bsc_workshops_sync_order( $gone, 'status' ), 'vencimiento: cancelación.' );
	t2_check( OnBookingConfirmed::RELEASED === $s['confirm']->handle( $gone ), 'vencimiento: cancelado por la persona no se avisa como vencido.' );
}

/** Pago tardío después de liberar la plaza: exige asesora, no confirma. @param array<string,mixed> $s Pila. */
function t2_late( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 1 );
	$thread = t2_thread( $s );
	$first  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $first ), 'tardío: reserva.' );
	$wpdb->query( 'UPDATE `' . bsc_workshops_table() . '` SET hold_until = ' . ( time() - 30 ) . ' WHERE order_id = ' . $first );
	t2_check( true === bsc_workshops_sync_order( $first, 'expire' ), 'tardío: se libera la plaza.' );
	$other = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
	t2_check( true === t2_checkout( $other ), 'tardío: otra persona toma la plaza.' );
	t2_check( true === t2_pay( $other ), 'tardío: y la paga.' );
	$result = t2_pay( $first );
	t2_check( is_wp_error( $result ) && 'bsc_workshop_full' === $result->get_error_code(), 'tardío: Talleres no reconfirma sin cupo.' );
	t2_check( 'cancelled' === t2_rows( $first )[0]['status'] && 1 === t2_used( $w ), 'tardío: sin asiento para el pago tardío.' );
	t2_check( OnBookingConfirmed::LATE === $s['confirm']->state( $first )['state'], 'tardío: se reconoce el pago tardío.' );
	t2_check( OnBookingConfirmed::LATE === $s['confirm']->handle( $first ), 'tardío: se escala.' );
	t2_check( array() === t2_customer_messages( $s, $thread ) && 0 === count( $s['sent'] ), 'tardío: nada de confirmación para la clienta.' );
	$internal = t2_internal_messages( $s, $thread );
	t2_check( 1 === count( $internal ) && str_contains( $internal[0]->body, 'sin cupo vigente' ) && str_contains( $internal[0]->body, '#' . $first ), 'tardío: una nota interna para la asesora.' );
	t2_check( 'late_payment' === t2_meta( $first, '_bsc_chat_workshop_review' ), 'tardío: pedido marcado para revisión.' );
	t2_check( OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $first ) && 1 === count( t2_internal_messages( $s, $thread ) ), 'tardío: no repite la nota.' );
	t2_check( 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . t2_table( 'notes' ) . '` WHERE order_id = ' . $first ), 'tardío: una sola nota en el pedido.' );
}

/** Pago acreditado con la reserva aún por sincronizar: no se confirma. @param array<string,mixed> $s Pila. */
function t2_settling( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 2 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ), 'sincronizando: reserva.' );
	// La pasarela acreditó el pago pero la sincronización de Talleres no corrió todavía.
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t2_table( 'orders' ) . '` SET status = %s, paid = 1, txn = %s WHERE id = %d', 'processing', 'TX' . $order, $order ) );
	$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t2_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $order, '_bsc_wompi_approved_id', 'TX' . $order ) );
	t2_check( 'pending' === t2_rows( $order )[0]['status'], 'sincronizando: la fila sigue pendiente.' );
	t2_check( OnBookingConfirmed::SETTLING === $s['confirm']->handle( $order ) && array() === $s['threads']->messages[ $thread ], 'sincronizando: no confirma antes de confirmed.' );
	t2_check( true === bsc_workshops_sync_order( $order, 'status' ), 'sincronizando: Talleres confirma.' );
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ), 'sincronizando: ahora sí.' );
}

/** Pedido mixto y pedido solo de productos. @param array<string,mixed> $s Pila. */
function t2_mixed( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 2 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => 0, 'qty' => 3 ), array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ) && true === t2_pay( $order ), 'mixto: reserva y pago.' );
	$read = $s['books']->order( $order );
	t2_check( 1 === $read['physical'] && 1 === count( $read['lines'] ) && $w === $read['lines'][0]['workshop_id'], 'mixto: el producto físico queda fuera de las líneas.' );
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ), 'mixto: se confirma el taller.' );
	$body = t2_customer_messages( $s, $thread )[0]->body;
	t2_check( ! preg_match( '/pedido.*despach|env[ií]o|producto/iu', $body ), 'mixto: no habla del envío ni de los productos.' );
	// Solo productos: ni lectura de reservas ni escrituras.
	$plain = t2_order( array( array( 'wid' => 0, 'qty' => 1 ) ), 'processing', true, 'wompi', $thread );
	$wpdb->log = array();
	t2_check( OnBookingConfirmed::IGNORED === $s['confirm']->handle( $plain ) && array() === $wpdb->writes(), 'mixto: pedido sin taller se ignora sin escribir.' );
	t2_check( OnBookingConfirmed::NONE === $s['confirm']->state( $plain )['state'] && null === $s['confirm']->describe( $plain ), 'mixto: sin taller no hay estado.' );
}

/** Solicitud de cesión: política vigente, una asesora, sin tocar la reserva. @param array<string,mixed> $s Pila. */
function t2_transfer( array $s ): void {
	global $wpdb;
	$w     = t2_workshop( 2 );
	$order = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', t2_thread( $s ) );
	t2_check( OnBookingConfirmed::NONE === $s['confirm']->transfer_request( $order )['status'], 'cesión: sin reserva confirmada no hay cesión.' );
	t2_check( true === t2_checkout( $order ) && OnBookingConfirmed::NONE === $s['confirm']->transfer_request( $order )['status'], 'cesión: pendiente de pago tampoco.' );
	t2_check( true === t2_pay( $order ), 'cesión: pago.' );
	$before = t2_rows( $order );
	$wpdb->log = array();
	$result = $s['confirm']->transfer_request( $order );
	t2_check( OnBookingConfirmed::ADVISOR === $result['status'] && $GLOBALS['tal_policy'] === $result['policy'], 'cesión: confirmado se pasa a una asesora con la política tal cual.' );
	t2_check( str_contains( $result['policy'], 'no son reembolsables' ) && str_contains( $result['policy'], 'ceder tu cupo' ), 'cesión: la política vigente no ofrece reembolso ni cambio de fecha.' );
	t2_check( $before === t2_rows( $order ) && array() === $wpdb->writes(), 'cesión: el chat no cambia la reserva.' );
	// Un horario que ya comenzó no se cede.
	$start   = time() + 40;
	$started = t2_workshop( 2, 69900, $start );
	$late    = t2_order( array( array( 'wid' => $started, 'qty' => 1 ) ), 'pending', false, 'wompi', t2_thread( $s ) );
	t2_check( true === t2_checkout( $late ) && true === t2_pay( $late ), 'cesión: reserva de un horario próximo.' );
	$wpdb->query( 'UPDATE `' . t2_table( 'posts' ) . "` SET settings = REPLACE(settings, '\"start\":{$start}', '\"start\":" . ( time() - 60 ) . "') WHERE id = " . $started );
	$moved = bsc_workshops_settings( $started )['slots']['sat']['start'] ?? 0;
	t2_check( $moved < time() && OnBookingConfirmed::NONE === $s['confirm']->transfer_request( $late )['status'], 'cesión: un horario que ya comenzó no se cede.' );
}

/** Interruptor, hilo y equipo. @param array<string,mixed> $s Pila. */
function t2_gates( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 4 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ) && true === t2_pay( $order ), 'puertas: reserva y pago.' );
	$s['flags']['enabled'] = false;
	$wpdb->log             = array();
	t2_check( OnBookingConfirmed::OFF === $s['confirm']->handle( $order ) && array() === $wpdb->log && array() === $s['threads']->messages[ $thread ], 'puertas: apagado no lee ni escribe.' );
	$s['flags']['enabled'] = true;
	// Equipo distinto: el hilo no se lee y la marca no se gasta.
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t2_table( 'meta' ) . '` SET v = %s WHERE order_id = %d AND k = %s', '9', $order, '_bsc_chat_team_id' ) );
	t2_check( OnBookingConfirmed::IGNORED === $s['confirm']->handle( $order ) && '' === t2_meta( $order, '_bsc_chat_workshop_notices' ), 'puertas: otro equipo no envía ni gasta la marca.' );
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t2_table( 'meta' ) . '` SET v = %s WHERE order_id = %d AND k = %s', '5', $order, '_bsc_chat_team_id' ) );
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ), 'puertas: con el equipo correcto se envía.' );
	// Sin vínculo con el chat.
	$free = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
	t2_check( true === t2_checkout( $free ) && true === t2_pay( $free ) && OnBookingConfirmed::IGNORED === $s['confirm']->handle( $free ), 'puertas: pedido sin hilo se ignora.' );
	// Con una asesora activa solo hay una sugerencia interna.
	$human   = t2_thread( $s, ConversationState::Human );
	$handled = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $human );
	t2_check( true === t2_checkout( $handled ) && true === t2_pay( $handled ), 'puertas: pedido con asesora.' );
	t2_check( OnBookingConfirmed::SUGGESTED === $s['confirm']->handle( $handled ) && array() === t2_customer_messages( $s, $human ) && 1 === count( t2_internal_messages( $s, $human ) ), 'puertas: con asesora activa es una sugerencia interna.' );
}

/** Hilo cambiado entre la lectura y el mensaje, y falla definitiva que no pierde el aviso. @param array<string,mixed> $s Pila. */
function t2_lagged( array $s ): void {
	$w      = t2_workshop( 4 );
	$thread = t2_thread( $s );
	$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
	t2_check( true === t2_checkout( $order ) && true === t2_pay( $order ), 'rezago: reserva y pago.' );
	$s['threads']->conflicts = 1;
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ) && 1 === count( t2_customer_messages( $s, $thread ) ), 'rezago: relee y envía una vez.' );
	$again  = t2_thread( $s );
	$second = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $again );
	t2_check( true === t2_checkout( $second ) && true === t2_pay( $second ), 'rezago: otro pedido.' );
	$s['threads']->conflicts = 9;
	try {
		$s['confirm']->handle( $second );
		t2_check( false, 'rezago: debía fallar.' );
	} catch ( DomainException ) {
		t2_check( '' === t2_meta( $second, '_bsc_chat_workshop_notices' ) || ! str_contains( t2_meta( $second, '_bsc_chat_workshop_notices' ), '"' ), 'rezago: la marca se devuelve.' );
	}
	$s['threads']->conflicts = 0;
	t2_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $second ) && 1 === count( t2_customer_messages( $s, $again ) ), 'rezago: el siguiente evento no pierde el aviso.' );
}

/** El enlace: forma, vigencia, precio y cupo. @param array<string,mixed> $s Pila. */
function t2_link( array $s ): void {
	global $wpdb;
	$w      = t2_workshop( 3 );
	$thread = t2_thread( $s );
	foreach ( array( array( 0, 'sat', 2 ), array( $w, 'zzz', 2 ), array( $w, 'sat', 0 ), array( $w, 'sat', 4 ) ) as $bad ) {
		t2_check( PrepareBookingLink::UNAVAILABLE === $s['link']->handle( $thread, 5, ...$bad )['status'], 'enlace: oferta inexistente o sin cupo.' );
	}
	t2_check( PrepareBookingLink::INVALID === $s['link']->handle( '', 5, $w, 'sat', 2 )['status'], 'enlace: sin hilo.' );
	foreach ( array( array( t2_workshop( 3, 69900, 0, false ), 'cerrado' ), array( t2_workshop( 3, 0 ), 'sin precio' ), array( t2_workshop( 3, 69900, 0, true, true ), 'demostración' ), array( t2_workshop( 3, 69900, time() - 60 ), 'pasado' ) ) as [ $id, $why ] ) {
		t2_check( PrepareBookingLink::UNAVAILABLE === $s['link']->handle( $thread, 5, $id, 'sat', 2 )['status'], 'enlace: ' . $why . ' no se ofrece.' );
	}
	$ready               = $s['link']->handle( $thread, 5, $w, 'sat', 2 );
	$GLOBALS['tal_cart'] = array();
	foreach ( array( 'seats' => 3, 'workshop_id' => $w + 1, 'thread_id' => 'otro', 'total_cents' => 1, 'team_id' => 6 ) as $field => $value ) {
		$forged = $ready['link'];
		$forged[ $field ] = $value;
		t2_check( PrepareBookingLink::INVALID === $s['link']->apply( $forged )['status'], 'enlace: ' . $field . ' alterado.' );
	}
	t2_check( PrepareBookingLink::INVALID === $s['link']->apply( array( 'thread_id' => $thread ) )['status'], 'enlace: forma incompleta.' );
	t2_check( array() === $GLOBALS['tal_cart'], 'enlace: ningún enlace inválido toca el carrito.' );
	// Vigencia.
	$s['clock']->set( $s['clock']->now()->modify( '+' . ( PrepareBookingLink::LINK_TTL + 1 ) . ' seconds' ) );
	t2_check( PrepareBookingLink::EXPIRED === $s['link']->apply( $ready['link'] )['status'] && array() === $GLOBALS['tal_cart'], 'enlace: vencido.' );
	$s['clock']->set( new DateTimeImmutable( '@' . time() ) );
	// Precio cambiado entre la cotización y el canje.
	$wpdb->query( 'UPDATE `' . t2_table( 'posts' ) . '` SET settings = REPLACE(settings, \'"price":69900\', \'"price":79900\') WHERE id = ' . $w );
	$changed = $s['link']->apply( $ready['link'] );
	t2_check( PrepareBookingLink::CHANGED === $changed['status'] && 7191000 === $changed['quote']['unit_cents'] && array() === $GLOBALS['tal_cart'], 'enlace: precio nuevo, sin carrito.' );
	// Cupo ocupado entre la cotización y el canje.
	$wpdb->query( 'UPDATE `' . t2_table( 'posts' ) . '` SET settings = REPLACE(settings, \'"price":79900\', \'"price":69900\') WHERE id = ' . $w );
	$order = t2_order( array( array( 'wid' => $w, 'qty' => 2 ) ), 'pending', false, 'wompi' );
	t2_check( true === t2_checkout( $order ), 'enlace: otra persona reserva.' );
	t2_check( PrepareBookingLink::UNAVAILABLE === $s['link']->apply( $ready['link'] )['status'] && array() === $GLOBALS['tal_cart'], 'enlace: sin cupo al canjear.' );
	// Términos ya aceptados.
	$other = $s['link']->handle( $thread, 5, t2_workshop( 3 ), 'sat', 1 );
	$GLOBALS['tal_terms'] = true;
	t2_check( false === $s['link']->apply( $other['link'] )['terms_pending'], 'enlace: términos aceptados en la sesión.' );
	$GLOBALS['tal_terms'] = false;
}

/** La plantilla y el código: marcadores, secciones, promesas y límites de capa. @param array<string,mixed> $s Pila. */
function t2_copy( array $s ): void {
	$root = dirname( __DIR__, 2 );
	$text = (string) file_get_contents( $root . '/messages/es_CO/workshop-booking.md' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $text, $found );
	t2_check( array() === array_diff( array_unique( $found[1] ), Tal02Copy::MARKERS ) && array() === array_diff( Tal02Copy::MARKERS, $found[1] ), 'plantilla: solo los cinco marcadores declarados y todos usados.' );
	t2_check( 'expires' === Tal02Copy::MARKERS[ count( Tal02Copy::MARKERS ) - 1 ], 'plantilla: `expires` es el último, como exige el recorrido de CON01.' );
	preg_match_all( '/^@@ ([a-z_]+)[ \t]*\r?$/m', $text, $names );
	t2_check( array( 'pending', 'pending_until', 'confirmed', 'expired', 'late', 'suggestion' ) === $names[1], 'plantilla: seis secciones.' );
	$parts = array();
	$split = preg_split( '/^@@ ([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	for ( $i = 1; $i + 1 < count( $split ); $i += 2 ) {
		$parts[ $split[ $i ] ] = $split[ $i + 1 ];
	}
	foreach ( array( 'pending', 'pending_until', 'confirmed', 'expired' ) as $name ) {
		t2_check( 0 === preg_match( '/reembols|devoluci|cambio de fecha|garantiz|seguro que|ya tienes tu lugar/iu', $parts[ $name ] ), 'plantilla: ' . $name . ' no promete reembolso, cambio ni cupo anticipado.' );
	}
	t2_check( str_contains( $parts['pending_until'], '{{expires}}' ) && ! str_contains( $parts['pending'], '{{expires}}' ), 'plantilla: solo `pending_until` habla de un vencimiento.' );
	t2_check( 1 === preg_match( '/pendiente/u', $parts['pending'] ) && 0 === preg_match( '/(?<!Queda )confirmado/u', $parts['pending'] . $parts['pending_until'] ), 'plantilla: pendiente no se dice confirmado.' );
	// Capas: la aplicación no usa globales de WordPress ni SQL, y el adaptador no escribe reservas.
	foreach ( array( 'Application/Workshops/PrepareBookingLink.php', 'Application/Workshops/OnBookingConfirmed.php' ) as $file ) {
		$code = (string) file_get_contents( $root . '/src/' . $file );
		t2_check( 0 === preg_match( '/\$wpdb|\bwp_[a-z_]+\(|\bget_option\(|\bWC\(\)|\bbsc_workshops_|\bwc_get_order\(|\bglobal \$/', $code ), 'capas: ' . $file . ' sin WordPress ni Talleres.' );
	}
	$adapter = (string) file_get_contents( $root . '/src/Infrastructure/Store/WorkshopCheckout.php' );
	t2_check( 0 === preg_match( '/INSERT|UPDATE\s+`|DELETE\s+FROM|->insert\(|->update\(|->delete\(|bsc_workshops_sync_order|bsc_workshops_hold_order_slot|wp_schedule/i', $adapter ), 'capas: el adaptador no escribe reservas ni sincroniza ni programa nada.' );
}

/** Un adaptador sin cerrojo ni pedido falla en claro. @param array<string,mixed> $s Pila. */
function t2_adapter( array $s ): void {
	t2_check( null === $s['books']->order( 999999 ), 'adaptador: pedido inexistente.' );
	foreach ( array( 'claim_notice', 'release_notice' ) as $method ) {
		try {
			$s['books']->$method( 999999, 'k' );
			t2_check( false, 'adaptador: ' . $method . ' sobre un pedido inexistente debía fallar.' );
		} catch ( RuntimeException $e ) {
			t2_check( 'workshop_order_missing' === $e->getMessage(), 'adaptador: ' . $e->getMessage() );
		}
	}
	t2_check( WorkshopBookings::FAILED === $s['books']->add( '', 5, 1, 'sat', 1 ) && WorkshopBookings::FAILED === $s['books']->add( 'th-1', 5, 1, 'sat', 0 ) && WorkshopBookings::FAILED === $s['books']->add( 'th-1', 5, 1, 'sa t', 1 ), 'adaptador: entradas inválidas.' );
}

// ------------------------------------------------------------------ carreras con procesos reales

/**
 * Lanza dos hijos que arrancan a la vez y recoge su línea de resultado.
 *
 * @param string          $prefix Prefijo.
 * @param array<string,mixed> $a Carga del primero.
 * @param array<string,mixed> $b Carga del segundo.
 * @return list<string>
 */
function t2_race( string $prefix, array $a, array $b ): array {
	$procs = array();
	foreach ( array( $a, $b ) as $payload ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		t2_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		$line = fgets( $p[1][1] );
		if ( "READY\n" !== $line ) {
			stream_set_blocking( $p[1][2], false );
			$why = (string) $line . (string) stream_get_contents( $p[1][2] );
			foreach ( $procs as $q ) {
				proc_terminate( $q[0] );
			}
			t2_check( false, 'El hijo no quedó listo: ' . $why );
		}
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

/** Dos procesos piden el último cupo a la vez; dos procesos confirman el mismo pedido a la vez. @param string $prefix Prefijo. @param array<string,mixed> $s Pila. */
function t2_concurrent( string $prefix, array $s ): void {
	for ( $round = 0; $round < 5; ++$round ) {
		$w = t2_workshop( 1 );
		$a = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$b = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$out = t2_race( $prefix, array( 'do' => 'sync', 'order' => $a ), array( 'do' => 'sync', 'order' => $b ) );
		sort( $out );
		t2_check( array( 'RESULT bsc_workshop_full', 'RESULT ok' ) === $out, 'carrera ' . $round . ': una reserva y una negativa: ' . implode( ' | ', $out ) );
		t2_check( 1 === t2_used( $w ) && 1 === count( t2_rows( $a ) ) + count( t2_rows( $b ) ), 'carrera ' . $round . ': una sola fila efectiva.' );
	}
	for ( $round = 0; $round < 5; ++$round ) {
		$w      = t2_workshop( 2 );
		$thread = t2_thread( $s );
		$order  = t2_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $thread );
		t2_check( true === t2_checkout( $order ) && true === t2_pay( $order ), 'carrera de aviso: reserva y pago.' );
		$out = t2_race( $prefix, array( 'do' => 'handle', 'order' => $order, 'thread' => $thread ), array( 'do' => 'handle', 'order' => $order, 'thread' => $thread ) );
		sort( $out );
		t2_check( array( 'RESULT duplicate', 'RESULT sent' ) === $out, 'carrera de aviso ' . $round . ': un envío y un duplicado: ' . implode( ' | ', $out ) );
		t2_check( 1 === count( t2_rows( $order ) ) && 1 === (int) t2_rows( $order )[0]['seats'], 'carrera de aviso ' . $round . ': un asiento.' );
	}
	echo "TAL02 dos procesos a la vez (último cupo y confirmación, 5 rondas cada una).\n";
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
	fwrite( STDERR, "TAL02 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "TAL02 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$template = (string) file_get_contents( __DIR__ . '/../../messages/es_CO/workshop-booking.md' );
try {
	t2_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Tal02Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		$s   = t2_stack( $template );
		if ( 'handle' === $job['do'] ) {
			$s['threads']->seed( (string) $job['thread'], 5 );
		}
		echo "READY\n";
		t2_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
		if ( 'sync' === $job['do'] ) {
			$r = bsc_workshops_sync_order( (int) $job['order'], 'checkout' );
			echo 'RESULT ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'ok' ) . "\n";
		} else {
			echo 'RESULT ' . $s['confirm']->handle( (int) $job['order'] ) . "\n";
		}
	} else {
		t2_check( 0 === (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl = array(
			"CREATE TABLE `{$prefix}tal02_posts` (id INT NOT NULL PRIMARY KEY, title VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL, settings TEXT NOT NULL, demo TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal02_orders` (id INT NOT NULL PRIMARY KEY, status VARCHAR(20) NOT NULL, method VARCHAR(20) NOT NULL, total INT NOT NULL, paid TINYINT NOT NULL, txn VARCHAR(40) NOT NULL, items TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal02_meta` (order_id INT NOT NULL, k VARCHAR(64) NOT NULL, v TEXT NOT NULL, PRIMARY KEY (order_id, k)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal02_notes` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, note TEXT NOT NULL) ENGINE=InnoDB",
			// Mismo esquema que `bsc_workshops_install()` de plugins/talleres/store.php.
			"CREATE TABLE `{$prefix}bsc_workshop_bookings` (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				workshop_id bigint unsigned NOT NULL,
				order_id bigint unsigned NOT NULL DEFAULT 0,
				hold_until bigint unsigned NOT NULL DEFAULT 0,
				slot_key varchar(36) NOT NULL DEFAULT '',
				email_hash char(64) NOT NULL,
				name varchar(120) NOT NULL,
				email varchar(254) NOT NULL,
				seats smallint unsigned NOT NULL DEFAULT 0,
				amount int unsigned NOT NULL DEFAULT 0,
				status varchar(12) NOT NULL,
				created_at bigint unsigned NOT NULL,
				receipt_sent bigint unsigned NOT NULL DEFAULT 0,
				confirmation_sent bigint unsigned NOT NULL DEFAULT 0,
				reminder_for bigint unsigned NOT NULL DEFAULT 0,
				reminder_sent bigint unsigned NOT NULL DEFAULT 0,
				notice_sent bigint unsigned NOT NULL DEFAULT 0,
				mail_due bigint unsigned NOT NULL DEFAULT 0,
				force_reminder tinyint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY workshop_guest (workshop_id,slot_key,email_hash),
				KEY workshop_slots (workshop_id,slot_key,status),
				KEY order_id (order_id)
			) ENGINE=InnoDB",
		);
		foreach ( $ddl as $sql ) {
			$owned = true;
			t2_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		$list = array(
			'normal'     => 't2_normal',
			'no_expiry'  => 't2_no_expiry',
			'last_seat'  => 't2_last_seat',
			'expired'    => 't2_expired',
			'late'       => 't2_late',
			'settling'   => 't2_settling',
			'mixed'      => 't2_mixed',
			'transfer'   => 't2_transfer',
			'gates'      => 't2_gates',
			'lagged'     => 't2_lagged',
			'link'       => 't2_link',
			'copy'       => 't2_copy',
			'adapter'    => 't2_adapter',
		);
		foreach ( array( $list, array_reverse( $list, true ) ) as $pass => $scenarios ) {
			foreach ( $scenarios as $label => $function ) {
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$function( t2_stack( $template ) );
				echo 'TAL02 ' . $label . ( 0 === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		t2_concurrent( $prefix, t2_stack( $template ) );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'TAL02 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$tables = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables ? $tables->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
		}
		$left = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		if ( 0 !== $left ) {
			fwrite( STDERR, "TAL02 dejó {$left} tablas.\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "TAL02 OK\n";
}
exit( $exit );
