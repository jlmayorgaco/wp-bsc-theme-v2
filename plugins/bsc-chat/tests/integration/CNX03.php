<?php
/**
 * Reservas de talleres conectadas al chat y aviso de cupos (CNX03): vínculo hilo-pedido, doble pago de la última plaza, liberación
 * única, lista de espera por orden, grupos sin reserva parcial, permiso y baja, desorden de eventos y carreras entre procesos.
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
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Workshops\AnnounceSeats;
use BSC\Chat\Application\Workshops\DeliverSeatNotice;
use BSC\Chat\Application\Workshops\NotifySeats;
use BSC\Chat\Application\Workshops\RequestSeatWait;
use BSC\Chat\Application\Workshops\SeatTemplate;
use BSC\Chat\Application\Workshops\SeatWindow;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Meta\TemplateSender;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Store\WorkshopContactFacts;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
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
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM `' . $wpdb->prefix . 'options` WHERE option_name = %s', $name ) );
	return null === $value ? $fallback : $value;
}
/** @param string $name Opción. @param mixed $value Valor. @param mixed $autoload Autocarga. */
function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	global $wpdb;
	if ( get_option( $name, null ) === $value ) {
		return false;
	}
	return false !== $wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . $wpdb->prefix . 'options` (option_name, option_value, autoload) VALUES (%s, %s, %s)', $name, (string) $value, 'no' ) );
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
final class Cnx03Db {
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
class_alias( Cnx03Db::class, 'wpdb' );

/** Tabla del doble. @param string $name Nombre lógico. */
function c3_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'cnx03_' . $name;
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
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, status FROM `' . c3_table( 'posts' ) . '` WHERE id = %d', $id ) );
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
	foreach ( $wpdb->get_col( 'SELECT id FROM `' . c3_table( 'posts' ) . '` ORDER BY id ASC' ) as $id ) {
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
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT demo FROM `' . c3_table( 'posts' ) . '` WHERE id = %d', $id ) ) ? 1 : '';
	}
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM `' . c3_table( 'posts' ) . '` WHERE id = %d', $id ) );
	return null === $json ? '' : json_decode( $json, true );
}

/** Ítem de pedido del doble. */
final class Cnx03Item {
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
		$row       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . c3_table( 'orders' ) . '` WHERE id = %d', $id ), ARRAY_A );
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

	/** @return list<Cnx03Item> */
	public function get_items(): array {
		return array_map( static fn( array $item ): Cnx03Item => new Cnx03Item( $item ), (array) json_decode( (string) $this->row['items'], true ) );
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

	/** @param Cnx03Item $item Línea. @param bool $tax Con impuestos. @param bool $round Redondear. */
	public function get_line_total( Cnx03Item $item, bool $tax = true, bool $round = true ): float {
		return $item->total();
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** @param string $key Clave. @param bool $single Uno. */
	public function get_meta( string $key, bool $single = true ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . c3_table( 'meta' ) . '` WHERE order_id = %d AND k = %s', $this->id, $key ) );
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . c3_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $this->id, $key, $value ) );
	}

	/** Los metadatos se escriben al instante en el doble. */
	public function save(): int {
		return $this->id;
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . c3_table( 'notes' ) . '` (order_id, note) VALUES (%d, %s)', $this->id, $note ) );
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
final class Cnx03Threads implements ConversationStore {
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
final class Cnx03Work implements UnitOfWork {
	/** @param callable $operation Operación. */
	public function run( callable $operation ): mixed {
		return $operation();
	}

	/** @param callable $operation Operación. */
	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

/** Plantillas `workshop-booking.md` y `workshop.md` con las reglas de `MarkdownReplies::render`. */
final class Cnx03Copy implements ReplyComposer {
	public const MARKERS = array(
		'workshop-booking' => array( 'workshop', 'slot', 'seats', 'order', 'expires' ),
		'workshop'         => array( 'workshop', 'slot', 'seats', 'venue', 'url' ),
	);

	/** @param array<string,string> $texts Texto de cada plantilla. */
	public function __construct( private array $texts ) {}

	/** @param string $template Clave. @param array<string,string> $variables Valores. */
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) || 1 !== preg_match( '//u', $value ) ) {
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
			$this->texts[ $template ]
		);
		if ( null === $rest || str_contains( $rest, '{{' ) || str_contains( $rest, '}}' ) ) {
			throw new InvalidArgumentException( 'invalid_placeholder' );
		}
		return trim( strtr( $this->texts[ $template ], $values ) );
	}
}

/** Agenda de seguimientos en una tabla: solo lo que usa `ScheduleFollowup`. */
final class Cnx03Store implements FollowupStore {
	/** @param Cnx03Db $db Base. */
	public function __construct( private Cnx03Db $db ) {}

	/** @param callable $run Operación. */
	public function transaction( callable $run ): mixed {
		return $run();
	}

	/** @param array<string,mixed> $scope Ámbito. @param string $id Trabajo. */
	public function find( array $scope, string $id ): ?array {
		$json = $this->db->get_var( $this->db->prepare( 'SELECT json FROM `' . c3_table( 'jobs' ) . '` WHERE id = %s', $id ) );
		return null === $json ? null : json_decode( $json, true );
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $query Filtros. */
	public function jobs( array $scope, array $query ): array {
		return array( 'items' => array() );
	}

	/** @param array<string,mixed> $scope Ámbito. */
	public function rules( array $scope ): array {
		return array(
			'version'      => 1,
			'cart_enabled' => true,
		);
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $rules Reglas. */
	public function save_rules( array $scope, array $rules ): void {}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $job Trabajo. */
	public function save_job( array $scope, array $job ): void {
		$this->db->query( $this->db->prepare( 'REPLACE INTO `' . c3_table( 'jobs' ) . '` (id, command_key, json) VALUES (%s, %s, %s)', $job['id'], (string) $job['command_key'], (string) json_encode( $job ) ) );
	}

	/** @param array<string,mixed> $scope Ámbito. @param string $key Clave. */
	public function by_key( array $scope, string $key ): ?array {
		$json = $this->db->get_var( $this->db->prepare( 'SELECT json FROM `' . c3_table( 'jobs' ) . '` WHERE command_key = %s', $key ) );
		return null === $json ? null : json_decode( $json, true );
	}

	/** @param array<string,mixed> $scope Ámbito. @param array<string,mixed> $job Trabajo. */
	public function evidence( array $scope, array $job ): array {
		return array(
			'evidence_complete'  => true,
			'exclusions_checked' => true,
			'authorized'         => true,
			'consent_current'    => true,
			'withdrawn'          => false,
			'open_issue'         => false,
			'human_clear'        => true,
			'purchased'          => false,
			'stock_available'    => true,
			'contact_available'  => true,
			'channel_allowed'    => true,
			'template_allowed'   => true,
			'within_hours'       => true,
			'person_linked'      => true,
			'promotion_count_7d' => 0,
		);
	}
}

/** Evidencia de contacto configurable (permiso y baja). */
final class Cnx03Facts implements ContactFacts {
	/** @var array<string,mixed> */
	public array $answer = array(
		'authorized' => true,
		'withdrawn'  => false,
		'purchased'  => false,
		'issue_open' => false,
	);

	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return $this->answer;
	}
}

/** Sesión de tienda del doble. */
final class Cnx03Session {
	/** @var array<string,mixed> */
	public array $data = array();

	/** @param string $key Clave. @param mixed $value Valor. */
	public function set( string $key, mixed $value ): void {
		$this->data[ $key ] = $value;
	}

	/** @param string $key Clave. @param mixed $default Valor por defecto. */
	public function get( string $key, mixed $default = null ): mixed {
		return $this->data[ $key ] ?? $default;
	}
}

/** Contenedor de WooCommerce del doble: solo la sesión. */
final class Cnx03Woo {
	public Cnx03Session $session;

	/** Sesión vacía. */
	public function __construct() {
		$this->session = new Cnx03Session();
	}
}

/** Contenedor de WooCommerce. */
function WC(): Cnx03Woo {
	static $woo = null;
	return $woo ??= new Cnx03Woo();
}

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function c3_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}


/**
 * Pila de la ficha sobre la conexión.
 *
 * @param array<string,string> $texts Texto de cada plantilla.
 * @return array<string,mixed>
 */
function c3_stack( array $texts ): array {
	global $wpdb;
	$threads = new Cnx03Threads();
	$flags   = new ArrayObject(
		array(
			'enabled' => true,
			'allows'  => true,
		)
	);
	$sent    = new ArrayObject();
	$clock   = new FixedClock( new DateTimeImmutable( '@' . time() ) );
	$books   = new WorkshopCheckout( $wpdb );
	$facts   = new Cnx03Facts();
	$store   = new Cnx03Store( $wpdb );
	$owners  = new ArrayObject();
	$seats   = new NotifySeats(
		array(
			'owner'     => static fn( string $thread ): ?int => $owners[ $thread ] ?? null,
			'subject'   => static fn( int $user ): array => array(
				'person'  => hash( 'sha256', 'persona-' . $user ),
				'email'   => 'u' . $user . '@example.test',
				'user_id' => $user,
				'aliases' => array(),
			),
			'wish'      => $books->wish( ... ),
			'save_wish' => $books->save_wish( ... ),
			'move'      => $books->move( ... ),
			'waiting'   => static fn( array $scope, int $workshop ): array => $books->waiting( $scope, $workshop ),
			'promised'  => $books->promised( ... ),
			'title'     => $books->title( ... ),
			'allows'    => static fn( string $channel, string $thread, int $team ): bool => true === $flags['allows'],
		),
		new WorkshopCatalog(),
		$store,
		new ScheduleFollowup( $store, $clock, new ContactPolicy() ),
		$facts,
		new Cnx03Copy( $texts ),
		$clock,
		static fn(): bool => true === $flags['enabled']
	);
	return array(
		'threads' => $threads,
		'store'   => $store,
		'agenda'  => new ScheduleFollowup( $store, $clock, new ContactPolicy() ),
		'flags'   => $flags,
		'sent'    => $sent,
		'clock'   => $clock,
		'books'   => $books,
		'facts'   => $facts,
		'owners'  => $owners,
		'seats'   => $seats,
		'confirm' => new OnBookingConfirmed( $books, $threads, new Cnx03Work(), new Cnx03Copy( $texts ), $clock, static fn( Conversation $c ) => $sent->append( $c->id ), static fn(): bool => true === $flags['enabled'] ),
	);
}

/** @var int $c3_seq Contador de identificadores del padre. */
$c3_seq = 1000;

/**
 * Taller con un horario futuro.
 *
 * @param int  $capacity Cupos.
 * @param int  $price Precio.
 * @param int  $start Inicio (0: sin hora).
 * @param bool $open Abierto.
 * @param bool $demo Taller de demostración.
 */
function c3_workshop( int $capacity, int $price = 69900, int $start = 0, bool $open = true, bool $demo = false ): int {
	global $wpdb, $c3_seq;
	$id       = ++$c3_seq;
	$settings = array(
		'price' => $price,
		'venue' => 'Sede',
		'image' => 0,
		'slots' => array( 'sat' => array( 'label' => 'Sábado 10 a. m.', 'start' => 0 === $start ? time() + 432000 : $start, 'capacity' => $capacity, 'open' => $open ) ),
	);
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . c3_table( 'posts' ) . '` (id, title, status, settings, demo) VALUES (%d, %s, %s, %s, %d)', $id, 'Taller de prueba ' . $id, 'publish', json_encode( $settings ), $demo ? 1 : 0 ) );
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
function c3_order( array $lines, string $status = 'pending', bool $paid = false, string $method = 'wompi', string $thread = '' ): int {
	global $wpdb, $c3_seq;
	$id    = ++$c3_seq;
	$items = array();
	$total = 0;
	foreach ( $lines as $n => $line ) {
		$amount  = $line['qty'] * 62910;
		$total  += $amount;
		$items[] = array( 'item_id' => $id * 10 + $n, 'wid' => $line['wid'], 'slot' => $line['wid'] > 0 ? 'sat' : '', 'qty' => $line['qty'], 'total' => $amount );
	}
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . c3_table( 'orders' ) . '` (id, status, method, total, paid, txn, items) VALUES (%d, %s, %s, %d, %d, %s, %s)', $id, $status, $method, $total, $paid ? 1 : 0, $paid ? 'TX' . $id : '', json_encode( $items ) ) );
	if ( $paid ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . c3_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $id, '_bsc_wompi_approved_id', 'TX' . $id ) );
	}
	if ( '' !== $thread ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . c3_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s), (%d, %s, %s)', $id, '_bsc_chat_thread_id', $thread, $id, '_bsc_chat_team_id', '5' ) );
	}
	return $id;
}

/** @param int $order Pedido. Acredita el pago como lo deja la pasarela y deja que Talleres sincronice. */
function c3_pay( int $order ): mixed {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . c3_table( 'orders' ) . '` SET status = %s, paid = 1, txn = %s WHERE id = %d', 'processing', 'TX' . $order, $order ) );
	$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . c3_table( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $order, '_bsc_wompi_approved_id', 'TX' . $order ) );
	return bsc_workshops_sync_order( $order, 'status' );
}

/** @param int $order Pedido. */
function c3_rows( int $order ): array {
	global $wpdb;
	return $wpdb->get_results( 'SELECT workshop_id, slot_key, seats, status, hold_until, receipt_sent, confirmation_sent, reminder_for, reminder_sent, mail_due FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $order . ' ORDER BY id', ARRAY_A );
}

/** @param int $workshop Taller. Plazas que cuentan para el cupo según Talleres. */
function c3_used( int $workshop ): int {
	return bsc_workshops_counts( $workshop )['sat'] ?? 0;
}

/** @param int $order Pedido. @param string $key Clave. */
function c3_meta( int $order, string $key ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . c3_table( 'meta' ) . '` WHERE order_id = %d AND k = %s', $order, $key ) );
}

/** Hilo nuevo en el almacén de la pila. @param array<string,mixed> $s Pila. @param ConversationState $state Estado. */
function c3_thread( array $s, ConversationState $state = ConversationState::Bot ): string {
	global $c3_seq;
	$id = 'th-' . ( ++$c3_seq );
	$s['threads']->seed( $id, 5, $state );
	return $id;
}

/** @param array<string,mixed> $s Pila. @param string $thread Hilo. @return list<Message> */
function c3_customer_messages( array $s, string $thread ): array {
	return array_values( array_filter( $s['threads']->messages[ $thread ], static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $s Pila. @param string $thread Hilo. @return list<Message> */
function c3_internal_messages( array $s, string $thread ): array {
	return array_values( array_filter( $s['threads']->messages[ $thread ], static fn( Message $m ): bool => $m->is_internal() ) );
}

/** Reserva el pedido como lo hace el checkout de Talleres. @param int $order Pedido. */
function c3_checkout( int $order ): mixed {
	return bsc_workshops_sync_order( $order, 'checkout' );
}

// ------------------------------------------------------------------ ayudas de CNX03

const C3_SCOPE_TEAM = 5;

/** Ámbito verificado del canal. @return array{account:int,team:int,channel:string} */
function c3_scope(): array {
	return array(
		'account' => 1,
		'team'    => C3_SCOPE_TEAM,
		'channel' => 'whatsapp',
	);
}

/** UUID v4 aleatorio. */
function c3_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Persona con hilo propio, dueña verificada. @param array<string,mixed> $s Pila. @return array{0:int,1:string} */
function c3_person( array $s ): array {
	global $c3_seq;
	$user   = ++$c3_seq;
	$thread = c3_uuid();
	$s['owners'][ $thread ] = $user;
	$s['threads']->seed( $thread, C3_SCOPE_TEAM );
	return array( $user, $thread );
}

/** Reloj de la pila unos segundos adelante. @param array<string,mixed> $s Pila. @param int $seconds Segundos sobre la hora real. */
function c3_clock_to( array $s, int $seconds ): void {
	$s['clock']->set( new DateTimeImmutable( '@' . ( time() + $seconds ) ) );
}

/** Reserva `qty` plazas con un pedido pendiente, como el checkout. @param int $w Taller. @param int $qty Plazas. @param string $thread Hilo. */
function c3_hold( int $w, int $qty, string $thread = '' ): int {
	$order = c3_order( array( array( 'wid' => $w, 'qty' => $qty ) ), 'pending', false, 'wompi', $thread );
	c3_check( true === c3_checkout( $order ), 'ayuda: reserva de ' . $qty . ' plaza(s).' );
	return $order;
}

/** Vence la reserva como lo hace el barrido de Talleres. @param int $order Pedido. */
function c3_lapse( int $order ): void {
	global $wpdb;
	$wpdb->query( 'UPDATE `' . bsc_workshops_table() . '` SET hold_until = ' . ( time() - 30 ) . ' WHERE order_id = ' . $order );
	c3_check( true === bsc_workshops_sync_order( $order, 'expire' ), 'ayuda: Talleres libera la plaza.' );
}

/** @param string $id Trabajo. */
function c3_job_status( string $id ): string {
	global $wpdb;
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT json FROM `' . c3_table( 'jobs' ) . '` WHERE id = %s', $id ) );
	return null === $json ? 'missing' : (string) json_decode( $json, true )['status'];
}

/** @param array<string,mixed> $s Pila. @param string $id Espera. */
function c3_wish_state( array $s, string $id ): string {
	return (string) ( $s['books']->wish( c3_scope(), $id )['status'] ?? 'missing' );
}

/** Huella de la tabla de reservas de Talleres: el chat nunca la escribe. */
function c3_bookings_digest(): string {
	global $wpdb;
	return hash( 'sha256', (string) json_encode( $wpdb->get_results( 'SELECT * FROM `' . bsc_workshops_table() . '` ORDER BY id', ARRAY_A ) ) );
}

/** Promesas que un aviso de disponibilidad no puede hacer. @param string $text Texto. */
function c3_promises( string $text ): bool {
	return 1 === preg_match( '/(tu cupo (est[aá]|qued[oó])|cupo (asegurado|reservado|confirmado)|te (lo )?(guardamos|reservamos|apartamos)|garantiz)/iu', $text );
}

/** Una espera de `$seats` personas con un taller lleno. @param array<string,mixed> $s Pila. @return array{0:string,1:string,2:int} Espera, hilo y usuario. */
function c3_wait( array $s, int $w, int $seats, int $tick ): array {
	[ $user, $thread ] = c3_person( $s );
	c3_clock_to( $s, $tick );
	$r = $s['seats']->join( c3_scope(), $user, $thread, $w, $seats, 'sat' );
	c3_check( 'waiting' === $r['status'], 'ayuda: espera creada: ' . json_encode( $r ) );
	return array( (string) $r['wish_id'], $thread, $user );
}

// ------------------------------------------------------------------ escenarios

/** El hilo del carrito pasa al pedido y la confirmación llega al chat correcto. @param array<string,mixed> $s Pila. */
function c3_bind( array $s ): void {
	$w      = c3_workshop( 3 );
	$thread = c3_thread( $s );
	$woo    = WC()->session;
	$line   = array( array( 'wid' => $w, 'qty' => 2 ) );

	// Normal: el carrito dejó el hilo en la sesión; el pedido lo hereda y la sesión lo suelta.
	c3_check( WorkshopBookings::CART === $s['books']->add( $thread, 5, $w, 'sat', 2 ), 'vínculo: el cupo entra al carrito.' );
	c3_check( array( 'thread_id' => $thread, 'team_id' => 5 ) === $woo->get( 'bsc_chat_workshop_thread' ), 'vínculo: la sesión recuerda el hilo.' );
	$order = c3_order( $line );
	c3_check( true === $s['books']->bind_session( wc_get_order( $order ), false ), 'vínculo: el pedido de taller se vincula.' );
	c3_check( $thread === c3_meta( $order, '_bsc_chat_thread_id' ) && '5' === c3_meta( $order, '_bsc_chat_team_id' ), 'vínculo: hilo y equipo en el pedido.' );
	c3_check( null === $woo->get( 'bsc_chat_workshop_thread' ), 'vínculo: la sesión suelta el hilo.' );
	c3_check( true === c3_checkout( $order ) && true === c3_pay( $order ), 'vínculo: reserva y pago.' );
	c3_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $order ) && 1 === count( c3_customer_messages( $s, $thread ) ), 'vínculo: de punta a punta, una confirmación en el hilo.' );

	// Adverso: otro pedido de la misma sesión no hereda nada.
	$next = c3_order( $line );
	c3_check( false === $s['books']->bind_session( wc_get_order( $next ), true ) && '' === c3_meta( $next, '_bsc_chat_thread_id' ), 'vínculo: un pedido posterior no hereda el hilo.' );

	// Adverso: pedido solo de productos físicos, el dato no se toca.
	$woo->set( 'bsc_chat_workshop_thread', array( 'thread_id' => $thread, 'team_id' => 5 ) );
	$physical = c3_order( array( array( 'wid' => 0, 'qty' => 1 ) ) );
	c3_check( false === $s['books']->bind_session( wc_get_order( $physical ), true ) && '' === c3_meta( $physical, '_bsc_chat_thread_id' ) && null !== $woo->get( 'bsc_chat_workshop_thread' ), 'vínculo: un pedido sin talleres no se vincula ni gasta el dato.' );

	// Adverso: dato manipulado o incompleto.
	foreach ( array( array( 'thread_id' => 'a b', 'team_id' => 5 ), array( 'thread_id' => $thread, 'team_id' => 0 ), array( 'thread_id' => $thread, 'team_id' => '5' ), array( 'thread_id' => 12, 'team_id' => 5 ), 'texto', array() ) as $bad ) {
		$woo->set( 'bsc_chat_workshop_thread', $bad );
		$forged = c3_order( $line );
		c3_check( false === $s['books']->bind_session( wc_get_order( $forged ), true ) && '' === c3_meta( $forged, '_bsc_chat_thread_id' ), 'vínculo: dato inválido no vincula.' );
	}

	// Un vínculo previo no se pisa.
	$other = c3_thread( $s );
	$woo->set( 'bsc_chat_workshop_thread', array( 'thread_id' => $thread, 'team_id' => 5 ) );
	$bound = c3_order( $line, 'pending', false, 'wompi', $other );
	c3_check( false === $s['books']->bind_session( wc_get_order( $bound ), true ) && $other === c3_meta( $bound, '_bsc_chat_thread_id' ) && null === $woo->get( 'bsc_chat_workshop_thread' ), 'vínculo: no se cambia un vínculo previo y el dato se consume.' );
	c3_check( false === $s['books']->bind_session( wc_get_order( c3_order( $line ) ), true ), 'vínculo: sin dato en la sesión no hace nada.' );
}

/** Dos pagos por la última plaza: una reserva, una incidencia, y el chat no inicia ningún cobro. @param array<string,mixed> $s Pila. */
function c3_double_pay( array $s ): void {
	global $wpdb;
	$w   = c3_workshop( 1 );
	$one = c3_thread( $s );
	$two = c3_thread( $s );
	$a   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $one );
	$b   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $two );
	c3_check( true === c3_checkout( $a ), 'doble pago: la primera reserva.' );
	$lost = c3_checkout( $b );
	c3_check( is_wp_error( $lost ) && 'bsc_workshop_full' === $lost->get_error_code() && array() === c3_rows( $b ), 'doble pago: la segunda no obtiene plaza.' );
	c3_check( OnBookingConfirmed::RELEASED === $s['confirm']->handle( $b ) && array() === $s['confirm']->released( $b ), 'doble pago: sin pago, la segunda no recibe aviso ni libera nada.' );
	c3_check( true === c3_pay( $a ), 'doble pago: la primera paga.' );
	$paid = c3_pay( $b );
	c3_check( is_wp_error( $paid ) && 'bsc_workshop_full' === $paid->get_error_code() && array() === c3_rows( $b ), 'doble pago: Talleres no reserva con el segundo pago.' );
	c3_check( 1 === c3_used( $w ) && 1 === count( c3_rows( $a ) ) && 'confirmed' === c3_rows( $a )[0]['status'], 'doble pago: una reserva confirmada.' );
	c3_check( OnBookingConfirmed::LATE === $s['confirm']->state( $b )['state'], 'doble pago: el segundo pago sin plaza es un pago tardío, no «en proceso».' );
	c3_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $a ), 'doble pago: la primera se confirma.' );
	$writes = count( $wpdb->writes() );
	c3_check( OnBookingConfirmed::LATE === $s['confirm']->handle( $b ), 'doble pago: la segunda queda como incidencia.' );
	c3_check( array() === c3_customer_messages( $s, $two ) && 1 === count( c3_internal_messages( $s, $two ) ), 'doble pago: nada de confirmación a la segunda; una nota interna.' );
	c3_check( 'late_payment' === c3_meta( $b, '_bsc_chat_workshop_review' ) && 1 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . c3_table( 'notes' ) . '` WHERE order_id = ' . $b ), 'doble pago: una incidencia pendiente para la asesora.' );
	c3_check( OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $b ) && OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $b ) && 1 === count( c3_internal_messages( $s, $two ) ), 'doble pago: repetir el evento no duplica la incidencia.' );
	c3_check( array() === $s['confirm']->released( $b ), 'doble pago: un pago tardío no libera plazas para la lista de espera.' );
	// El chat solo escribió metadatos, notas y mensajes: ni pedidos, ni reservas, ni pagos.
	$touched = array_filter( array_slice( $wpdb->writes(), $writes ), static fn( string $sql ): bool => str_contains( $sql, c3_table( 'orders' ) ) || str_contains( $sql, bsc_workshops_table() ) );
	c3_check( array() === $touched, 'doble pago: el chat no escribe pedidos ni reservas (ningún cobro del bot).' );
	c3_check( 1 === count( c3_rows( $a ) ) && 'confirmed' === c3_rows( $a )[0]['status'] && array() === c3_rows( $b ), 'doble pago: las reservas siguen como Talleres las dejó.' );
}

/** Una plaza liberada se ofrece por orden y una sola vez; un grupo no se ofrece parcial. @param array<string,mixed> $s Pila. */
function c3_release_order( array $s ): void {
	global $wpdb;
	$scope = c3_scope();
	$w     = c3_workshop( 2 );
	$a     = c3_hold( $w, 1 );
	$b     = c3_hold( $w, 1 );
	$group = c3_wait( $s, $w, 2, 1 ); // Llega primero pero quiere dos.
	$first = c3_wait( $s, $w, 1, 2 );
	$next  = c3_wait( $s, $w, 1, 3 );
	c3_check( 'exists' === $s['seats']->join( $scope, $s['owners'][ $first[1] ], $first[1], $w, 1, 'sat' )['status'], 'orden: repetir la espera no la duplica.' );
	c3_check( array() === $s['seats']->seats_changed( $scope, $w ), 'orden: sin plazas libres no se agenda nada.' );

	// Antes de la liberación no hay nada que anunciar.
	c3_check( array() === $s['confirm']->released( $a ), 'orden: un pedido que aún retiene su plaza no libera.' );
	c3_lapse( $a );
	c3_check( array( $w ) === $s['confirm']->released( $a ), 'orden: el vencimiento libera la plaza del taller.' );
	c3_check( array() === $s['confirm']->released( $a ) && array() === $s['confirm']->released( $a ), 'orden: repetir el evento no vuelve a liberar.' );
	$digest = c3_bookings_digest();
	$planned = $s['seats']->seats_changed( $scope, $w );
	c3_check( array( $first[0] ) === $planned, 'orden: una plaza, un aviso, a la primera a quien le cabe: ' . json_encode( $planned ) );
	c3_check( 'waiting' === c3_wish_state( $s, $group[0] ) && 'waiting' === c3_wish_state( $s, $next[0] ) && 'planned' === c3_wish_state( $s, $first[0] ), 'orden: el grupo de dos no se ofrece con una plaza y la siguiente espera.' );
	c3_check( array() === $s['seats']->seats_changed( $scope, $w ), 'orden: repetir el barrido no ofrece la misma plaza a otra persona.' );
	c3_check( $digest === c3_bookings_digest(), 'orden: el chat no toca las reservas de Talleres.' );
	$out = $s['seats']->before_send( $scope, $first[0] );
	c3_check( 'send' === $out['status'] && str_contains( $out['text'], 'no apartamos cupo' ) && ! c3_promises( $out['text'] ), 'orden: el aviso sale sin prometer cupo: ' . json_encode( $out ) );
	c3_check( 'sent' === $s['seats']->finished( $out, 'sent' ) && 'sent' === c3_wish_state( $s, $first[0] ), 'orden: el aviso cierra la espera.' );
	c3_check( 'already_sent' === $s['seats']->before_send( $scope, $first[0] )['reason'], 'orden: no se envía dos veces.' );

	// La segunda plaza libera a ambas: ahora cabe el grupo de dos, que llegó antes que la siguiente persona.
	c3_lapse( $b );
	c3_check( array( $w ) === $s['confirm']->released( $b ), 'orden: la segunda liberación se anuncia una vez.' );
	c3_check( array( $group[0] ) === $s['seats']->seats_changed( $scope, $w ), 'orden: con dos plazas se avisa al grupo completo y la siguiente persona no recibe la misma oferta.' );
	c3_check( 'waiting' === c3_wish_state( $s, $next[0] ), 'orden: la siguiente persona sigue esperando.' );
}

/** Con una sola plaza libre un grupo no se avisa a medias; con dos sí. @param array<string,mixed> $s Pila. */
function c3_group( array $s ): void {
	$scope = c3_scope();
	$w     = c3_workshop( 3 );
	$a     = c3_hold( $w, 1 );
	$b     = c3_hold( $w, 1 );
	c3_hold( $w, 1 );
	$group = c3_wait( $s, $w, 2, 1 );
	c3_lapse( $a );
	c3_check( array( $w ) === $s['confirm']->released( $a ), 'grupo: se libera la primera plaza.' );
	c3_check( array() === $s['seats']->seats_changed( $scope, $w ) && 'waiting' === c3_wish_state( $s, $group[0] ), 'grupo: con una plaza no se agenda nada ni se reserva a medias.' );
	c3_check( 'not_scheduled' === $s['seats']->before_send( $scope, $group[0] )['reason'], 'grupo: sin trabajo no sale nada.' );
	c3_lapse( $b );
	c3_check( array( $w ) === $s['confirm']->released( $b ) && array( $group[0] ) === $s['seats']->seats_changed( $scope, $w ), 'grupo: con dos plazas se avisa al grupo completo.' );
	$out = $s['seats']->before_send( $scope, $group[0] );
	c3_check( 'send' === $out['status'] && str_contains( $out['text'], '2 personas' ), 'grupo: el aviso nombra a las dos personas: ' . json_encode( $out ) );
}

/** Permiso y baja: sin permiso no se agenda ni sale. @param array<string,mixed> $s Pila. */
function c3_consent( array $s ): void {
	$scope = c3_scope();
	// Sin permiso desde el inicio, la clienta no entra en la lista.
	$w = c3_workshop( 1 );
	c3_hold( $w, 1 );
	[ $user, $thread ]            = c3_person( $s );
	$s['facts']->answer['authorized'] = false;
	$none = $s['seats']->join( $scope, $user, $thread, $w, 1, 'sat' );
	c3_check( 'waiting' !== $none['status'] && 'waiting' !== c3_wish_state( $s, NotifySeats::wish_id( $thread, $w, 'sat', 1 ) ), 'permiso: sin permiso no se anota la espera: ' . json_encode( $none ) );
	$s['facts']->answer['authorized'] = true;

	// Se da de baja después de anotarse: el aviso planeado se cancela y no sale nunca.
	$w1 = c3_workshop( 1 );
	$o1 = c3_hold( $w1, 1 );
	$p  = c3_wait( $s, $w1, 1, 1 );
	c3_lapse( $o1 );
	c3_check( array( $w1 ) === $s['confirm']->released( $o1 ) && array( $p[0] ) === $s['seats']->seats_changed( $scope, $w1 ), 'permiso: la plaza liberada agenda el aviso.' );
	$s['facts']->answer['withdrawn'] = true;
	$out = $s['seats']->before_send( $scope, $p[0] );
	c3_check( 'send' !== $out['status'] && 'closed' === c3_wish_state( $s, $p[0] ), 'permiso: la baja detiene el aviso y cierra la espera: ' . json_encode( $out ) );
	c3_check( 'send' !== $s['seats']->before_send( $scope, $p[0] )['status'], 'permiso: ni al repetir.' );
	$o2 = c3_hold( $w1, 1 );
	c3_lapse( $o2 );
	c3_check( array( $w1 ) === $s['confirm']->released( $o2 ) && array() === $s['seats']->seats_changed( $scope, $w1 ), 'permiso: una nueva plaza no reabre a quien se dio de baja.' );
	$s['facts']->answer['withdrawn'] = false;

	// El hilo pasó a una asesora o la ventana del canal se cerró: no sale, sigue agendado.
	$w2 = c3_workshop( 1 );
	$o3 = c3_hold( $w2, 1 );
	$q  = c3_wait( $s, $w2, 1, 2 );
	c3_lapse( $o3 );
	$s['seats']->seats_changed( $scope, $w2 );
	$s['flags']['allows'] = false;
	c3_check( 'send' !== $s['seats']->before_send( $scope, $q[0] )['status'] && 'planned' === c3_wish_state( $s, $q[0] ), 'permiso: con la ventana cerrada no sale y queda agendado.' );
	$s['flags']['allows'] = true;
	c3_check( 'send' === $s['seats']->before_send( $scope, $q[0] )['status'], 'permiso: con la ventana abierta sale.' );
}

/** Desorden e interrupciones: eventos fuera de turno, plaza retomada, ledger caído, repetición. @param array<string,mixed> $s Pila. */
function c3_disorder( array $s ): void {
	$scope = c3_scope();
	// Un pedido pagado y confirmado o uno sin talleres nunca liberan.
	$w      = c3_workshop( 2 );
	$thread = c3_thread( $s );
	$paid   = c3_hold( $w, 1, $thread );
	c3_check( true === c3_pay( $paid ), 'desorden: pago.' );
	c3_check( array() === $s['confirm']->released( $paid ) && array() === $s['confirm']->released( c3_order( array( array( 'wid' => 0, 'qty' => 1 ) ) ) ) && array() === $s['confirm']->released( 999999 ), 'desorden: pagado, físico o inexistente no liberan.' );
	c3_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $paid ) && OnBookingConfirmed::DUPLICATE === $s['confirm']->handle( $paid ), 'desorden: el evento de pago repetido confirma una vez.' );
	// Cancelar un pedido ya confirmado y pagado no es una liberación del chat.
	c3_check( array() === $s['confirm']->released( $paid ), 'desorden: el pedido confirmado sigue sin liberar.' );

	// El evento de liberación llega, se agenda; antes de salir otra persona toma la plaza: se cancela y vuelve a esperar.
	$w1 = c3_workshop( 1 );
	$o1 = c3_hold( $w1, 1 );
	$p  = c3_wait( $s, $w1, 1, 1 );
	c3_lapse( $o1 );
	c3_check( array( $w1 ) === $s['confirm']->released( $o1 ) && array( $p[0] ) === $s['seats']->seats_changed( $scope, $w1 ), 'desorden: liberada y agendada.' );
	$taken = c3_hold( $w1, 1 );
	$out   = $s['seats']->before_send( $scope, $p[0] );
	c3_check( 'cancelled' === $out['status'] && 'no_seats' === $out['reason'] && 'waiting' === c3_wish_state( $s, $p[0] ), 'desorden: con la plaza retomada no sale y vuelve a esperar: ' . json_encode( $out ) );
	c3_lapse( $taken );
	c3_check( array( $w1 ) === $s['confirm']->released( $taken ) && array( $p[0] ) === $s['seats']->seats_changed( $scope, $w1 ), 'desorden: la nueva liberación reagenda.' );
	$again = $s['seats']->before_send( $scope, $p[0] );
	c3_check( 'send' === $again['status'] && 'sent' === $s['seats']->finished( $again, 'sent' ), 'desorden: y ahora sale una sola vez.' );

	// Interrupción: la liberación se reclamó pero la lista de espera falló; se devuelve la marca y el siguiente evento la reintenta.
	$w2 = c3_workshop( 1 );
	$o2 = c3_hold( $w2, 1 );
	$q  = c3_wait( $s, $w2, 1, 2 );
	c3_lapse( $o2 );
	c3_check( array( $w2 ) === $s['confirm']->released( $o2 ), 'interrupción: se reclama la liberación.' );
	$s['confirm']->forget_release( $o2 ); // Lo que hace el módulo si algo falla antes de agendar.
	c3_check( 'waiting' === c3_wish_state( $s, $q[0] ), 'interrupción: la espera no cambió.' );
	c3_check( array( $w2 ) === $s['confirm']->released( $o2 ) && array( $q[0] ) === $s['seats']->seats_changed( $scope, $w2 ), 'interrupción: el reintento libera y agenda una vez.' );
	c3_check( array() === $s['confirm']->released( $o2 ), 'interrupción: ya no se repite.' );

	// Apagado: nada se lee ni se escribe.
	$s['flags']['enabled'] = false;
	$w3 = c3_workshop( 1 );
	$o3 = c3_hold( $w3, 1 );
	c3_lapse( $o3 );
	c3_check( array() === $s['confirm']->released( $o3 ) && array() === $s['seats']->seats_changed( $scope, $w3 ), 'apagado: no libera ni agenda.' );
	$s['flags']['enabled'] = true;
	c3_check( array( $w3 ) === $s['confirm']->released( $o3 ), 'apagado: al encender, el evento pendiente se procesa.' );
}

/** Las esperas guardadas: ámbito, cambio condicional, depuración y datos inválidos. @param array<string,mixed> $s Pila. */
function c3_ledger( array $s ): void {
	$scope = c3_scope();
	$w     = c3_workshop( 1 );
	c3_hold( $w, 1 );
	$p = c3_wait( $s, $w, 1, 1 );
	$other = array( 'account' => 1, 'team' => 9, 'channel' => 'whatsapp' );
	c3_check( null === $s['books']->wish( $other, $p[0] ) && array() === $s['books']->waiting( $other, $w ), 'libro: otro equipo no ve la espera.' );
	c3_check( array() === $s['books']->waiting( array( 'account' => 1, 'team' => 5, 'channel' => 'web' ), $w ), 'libro: otro canal no la ve.' );
	c3_check( false === $s['books']->move( $other, $p[0], 'waiting', 'planned' ) && 'waiting' === c3_wish_state( $s, $p[0] ), 'libro: no se mueve desde otro ámbito.' );
	c3_check( true === $s['books']->move( $scope, $p[0], 'waiting', 'planned' ) && false === $s['books']->move( $scope, $p[0], 'waiting', 'planned' ), 'libro: el cambio condicional lo gana una sola llamada.' );
	c3_check( array( $p[0] ) === $s['books']->promised( $scope, $w ) && array() === $s['books']->waiting( $scope, $w ), 'libro: agendada cuenta como prometida, no como espera.' );
	c3_check( false === $s['books']->move( $scope, 'no-existe', 'waiting', 'planned' ), 'libro: una espera inexistente no se mueve.' );
	c3_check( null === $s['books']->title( 987654 ) && str_starts_with( (string) $s['books']->title( $w ), 'Taller de prueba' ), 'libro: nombre del taller publicado.' );
	// Muchas esperas terminadas no desplazan a las abiertas.
	for ( $i = 0; $i < 3; ++$i ) {
		$s['books']->save_wish( $scope, array( 'id' => 'viejo-' . $i, 'workshop' => $w, 'status' => 'closed', 'thread' => 'x' ) );
	}
	c3_check( 'closed' === c3_wish_state( $s, 'viejo-0' ) && 'planned' === c3_wish_state( $s, $p[0] ), 'libro: se guardan varias esperas sin pisarse.' );
}

/** El módulo cuelga el flujo real: ganchos de checkout y de pedido, vínculo, liberación y lista de espera. */
function c3_wiring(): void {
	$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
	$checks = array(
		'se cuelga con el módulo'       => "self::connect_workshops();\n\t\t\tself::connect_workshop_checkout();",
		'gancho de pedido clásico'      => "add_action( 'woocommerce_checkout_create_order', array( self::class, 'on_workshop_checkout' )",
		'gancho de la API de bloques'   => "add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'on_workshop_checkout_saved' )",
		'el vínculo copia el hilo'      => '->bind_session( $order, $save )',
		'el evento de pedido libera'    => 'self::announce_seats( (int) $order_id );',
		'el aviso corre por AnnounceSeats' => 'new \\BSC\\Chat\\Application\\Workshops\\AnnounceSeats(',
		'servicio con el libro real'    => "'save_wish'     => \$book->save_wish( ... )",
		'evidencia real de contacto'    => 'self::seat_facts(),',
		'ventana por la política real'  => 'new \\BSC\\Chat\\Application\\Workshops\\SeatWindow(',
		'entrega del aviso'             => 'new \\BSC\\Chat\\Application\\Workshops\\DeliverSeatNotice(',
		'la entrada va antes del bot'   => 'self::postsale_on() || self::workshops_on() ? static fn( Conversation $thread, string $text ): ?string => self::after_sales_turn( $thread, $text ) : null,',
		'el servidor responde la espera' => 'self::seat_requests()->handle(',
		'lector de la agenda'           => 'self::followup_facts( ... ),',
		'avisos de cupo separados'      => "if ( 'seat_notice' === \$job['purpose'] )",
		'hechos de cupo con caducidad'  => "return self::seat_job_facts( \$job ) + array( 'expires_at' => \$now + 60 );",
		'plantilla por el emisor real'  => 'self::send_seat_template( $thread, $name, $variables )',
		'plantilla en la política'      => "'whatsapp' === \$channel ? self::seat_templates() : array(),",
		'apagado por defecto'           => "self::flag( 'BSC_CHAT_WORKSHOPS', \$invalid )",
	);
	foreach ( $checks as $what => $needle ) {
		c3_check( 1 === substr_count( $module, $needle ), 'cableado: ' . $what . '.' );
	}
	c3_check( 2 === substr_count( $module, 'new ScheduleFollowup( $followups, self::clock(), new ContactPolicy( 1 ), true )' ), 'cableado: campañas y talleres exigen evidencia vigente.' );
	// El gancho de pedido es el mismo de CNX03: el evento que libera es el que confirma.
	c3_check( str_contains( $module, "'bsc_workshops_expire_order'" ) && str_contains( $module, "'woocommerce_order_status_changed'" ), 'cableado: vencimiento y cambio de estado alcanzan el gancho.' );
}

/** Plantillas y capas: el aviso de cupos no promete y la aplicación no importa infraestructura. */
function c3_layers(): void {
	foreach ( array( 'Application/Workshops/OnBookingConfirmed.php', 'Application/Workshops/NotifySeats.php' ) as $file ) {
		$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/' . $file );
		c3_check( ! str_contains( $code, 'BSC\\Chat\\Infrastructure' ), 'capas: ' . $file . ' no importa Infraestructura.' );
		c3_check( ! preg_match( '/\b(wc_get_order|WC\(\)|\$wpdb|bsc_workshops_[a-z_]+\()/', $code ), 'capas: ' . $file . ' no llama a WooCommerce ni a Talleres directamente.' );
	}
}

// ------------------------------------------------------------------ CNX03: entrada, evidencia, canales y punta a punta

/** Historial de permisos en memoria con la forma del puerto. */
final class Cnx03Consents implements ConsentStore {
	/** @var list<Consent> */
	public array $rows = array();
	public bool $down  = false;

	/** @param array<string,mixed> $scope Ámbito. @param int $version Versión. */
	public function assert_version( array $scope, int $version ): void {}

	/** @param callable $operation Operación. */
	public function transaction( callable $operation ): mixed {
		return $operation();
	}

	/** @param array<string,mixed> $scope Ámbito. @return list<Consent> */
	public function list( array $scope ): array {
		if ( $this->down ) {
			throw new RuntimeException( 'consents_down' );
		}
		$latest = array();
		foreach ( $this->rows as $row ) {
			if ( $row->identity_id === $scope['identity_id'] && $row->channel === $scope['channel'] ) {
				$latest[ $row->purpose ] = $row;
			}
		}
		return array_values( $latest );
	}

	/** @param array<string,mixed> $scope Ámbito. @param string $purpose Finalidad. */
	public function latest( array $scope, string $purpose ): ?Consent {
		foreach ( $this->list( $scope ) as $row ) {
			if ( $row->purpose === $purpose ) {
				return $row;
			}
		}
		return null;
	}

	/** @param array<string,mixed> $scope Ámbito. @param Consent $consent Decisión. @param string|null $evidence Evidencia. */
	public function append( array $scope, Consent $consent, ?string $evidence ): void {
		$this->rows[] = $consent;
	}

	/** Registra una baja como lo hace `WithdrawConsent`. @param string $identity Identidad. @param string $channel Canal. */
	public function withdraw( string $identity, string $channel ): void {
		$this->rows[] = new Consent( $identity, $channel, 'marketing', count( $this->rows ) + 1, 'withdrawn', 'privacy_request', 'v1', new DateTimeImmutable() );
	}
}

/**
 * Pila con la evidencia real de contacto, la política de salida real de Meta, la entrada del chat, la entrega y el aviso a la lista
 * de espera. Solo son dobles el historial de permisos, el hilo y la cola (nada llega a la red).
 *
 * @param array<string,string> $texts Texto de cada plantilla.
 * @param bool                 $approved Si Meta tiene aprobada la plantilla del aviso (la política y el emisor falso la admiten).
 * @return array<string,mixed>
 */
function c3_real( array $texts, bool $approved = false ): array {
	$s       = c3_stack( $texts );
	$ids     = new ArrayObject();
	$last    = new ArrayObject();
	$notices = new ArrayObject();
	$consent = new Cnx03Consents();
	$books   = $s['books'];
	$clock   = $s['clock'];
	$flags   = $s['flags'];
	$threads = $s['threads'];
	$flags['web_alive'] = true;
	$stamp = static fn(): int => $clock->now()->getTimestamp();
	$facts = new WorkshopContactFacts(
		$consent,
		static fn( string $t ): ?array => $ids[ $t ] ?? null,
		static fn( string $t ): bool => $books->requested( $t, $stamp(), WorkshopContactFacts::ttl() ),
		static fn(): bool => false
	);
	$rules  = array(
		'version'             => 'v1',
		'window_seconds'      => 86400,
		'templates'           => $approved ? array( SeatTemplate::PURPOSE => array( SeatTemplate::NAME ) ) : array(),
		'human_agent_seconds' => 0,
	);
	$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'acct-wa' => $rules ), 'instagram' => array( 'acct-ig' => $rules ) ) );
	// Emisor falso: el transporte no sale a ninguna red, solo cuenta y guarda lo que habría enviado.
	$calls   = new ArrayObject();
	$sender  = new TemplateSender(
		new Transport(
			'whatsapp',
			'v22.0',
			array( 'acct-wa' => array( 'destination' => '123456', 'token' => 'sin-valor' ) ),
			$clock,
			static function ( string $url, string $token, array $payload ) use ( $calls ): array {
				$calls->append( $payload );
				return array( 'status' => 200, 'body' => array( 'message_id' => 'wamid.' . count( $calls ) ) );
			}
		),
		$approved ? array( SeatTemplate::NAME => 'es_CO' ) : array()
	);
	$window = new SeatWindow(
		$policy,
		$threads,
		static fn( string $t ): ?array => $ids[ $t ] ?? null,
		static function ( string $t ) use ( $ids, $last ): array {
			$who = $ids[ $t ] ?? null;
			$at  = $last[ $t ] ?? null;
			return null === $who || null === $at ? array() : array(
				array(
					'event'   => new InboundEvent( $who['channel'], $who['account'], $who['sender'], 'e' . $at, 'm' . $at, new DateTimeImmutable( '@' . $at ) ),
					'kind'    => 'message.text',
					'echo'    => false,
					'private' => true,
				),
			);
		},
		static fn(): bool => true === $flags['web_alive'],
		5
	);
	$user   = static fn( string $t ): ?int => isset( $ids[ $t ] ) ? max( 1, (int) hexdec( substr( str_replace( '-', '', $ids[ $t ]['identity_id'] ), 0, 12 ) ) ) : null;
	$copy   = new Cnx03Copy( $texts );
	$seats  = new NotifySeats(
		array(
			'owner'         => $user,
			'subject'       => static fn( int $u, string $t ): ?array => $user( $t ) === $u ? array(
				'person'  => hash( 'sha256', 'persona|' . $ids[ $t ]['identity_id'] ),
				'email'   => '',
				'user_id' => 0,
				'aliases' => array( 'thread:' . $t ),
			) : null,
			'wish'          => $books->wish( ... ),
			'save_wish'     => $books->save_wish( ... ),
			'move'          => $books->move( ... ),
			'waiting'       => static fn( array $scope, int $w ): array => $books->waiting( $scope, $w ),
			'promised'      => $books->promised( ... ),
			'person_wishes' => $books->person_wishes( ... ),
			'title'         => $books->title( ... ),
			'allows'        => $window( ... ),
		),
		new WorkshopCatalog(),
		$s['store'],
		$s['agenda'],
		$facts,
		$copy,
		$clock,
		static fn(): bool => true === $flags['enabled']
	);
	$ask     = new RequestSeatWait(
		$seats,
		$copy,
		$books->match_title( ... ),
		static function ( string $t ) use ( $ids, $user, $facts ): ?array {
			$who = $ids[ $t ] ?? null;
			if ( null === $who ) {
				return null;
			}
			return array(
				'channel'   => $who['channel'],
				'user'      => $user( $t ),
				'withdrawn' => true === $facts->facts( NotifySeats::FACTS, '', $who['channel'], array( 'aliases' => array( 'thread:' . $t ) ) )['withdrawn'],
			);
		},
		static fn( string $t, int $w, int $n ): bool => $books->record_request( $t, $w, $n, $stamp() ),
		static fn(): bool => true === $flags['enabled']
	);
	$deliver = new DeliverSeatNotice(
		$seats,
		$threads,
		new Cnx03Work(),
		$clock,
		static fn( Conversation $c ) => $notices->append( $c->id ),
		$books->note( ... ),
		static function ( array $scope, string $t, string $name, array $vars ) use ( $ids, $sender ): string {
			$who = $ids[ $t ] ?? null;
			if ( null === $who || 'whatsapp' !== $who['channel'] ) {
				return 'failed';
			}
			$out = $sender->send_template( $who['account'], $who['sender'], $name, array_map( static fn( string $k ): string => (string) ( $vars[ $k ] ?? '' ), SeatTemplate::VARIABLES ) );
			return Delivery::Sent === $out->delivery ? 'sent' : ( Delivery::Uncertain === $out->delivery ? 'uncertain' : 'failed' );
		}
	);
	$announce = new AnnounceSeats(
		$s['confirm'],
		$seats,
		$deliver,
		static fn( string $key, callable $run ): mixed => BSC_DB_Lock::run( $key, $run ),
		static function ( int $id ) use ( $books ): ?array {
			$order = $books->order( $id );
			return null === $order ? null : array(
				'thread_id' => $order['thread_id'],
				'workshops' => array_column( $order['lines'], 'workshop_id' ),
			);
		},
		$books->for_thread( ... ),
		1,
		5
	);
	return array_merge(
		$s,
		array(
			'ids'      => $ids,
			'last'     => $last,
			'notices'  => $notices,
			'consents' => $consent,
			'facts'    => $facts,
			'seats'    => $seats,
			'ask'      => $ask,
			'deliver'  => $deliver,
			'announce' => $announce,
			'window'   => $window,
			'calls'    => $calls,
		)
	);
}

/** Hilo de una clienta en un canal, con su identidad y su último mensaje. @param array<string,mixed> $s Pila. @param bool $open Ventana abierta. */
function c3_chat( array $s, string $channel = 'whatsapp', bool $open = true, ConversationState $state = ConversationState::Bot ): string {
	global $c3_seq;
	$thread = c3_uuid();
	$n      = ++$c3_seq;
	$s['threads']->seed( $thread, 5, $state );
	$s['ids'][ $thread ] = array(
		'identity_id' => c3_uuid(),
		'channel'     => $channel,
		'account'     => array( 'whatsapp' => 'acct-wa', 'instagram' => 'acct-ig' )[ $channel ] ?? 'acct-web',
		'sender'      => 'sender-' . $n,
		'team'        => 5,
	);
	$now                 = $s['clock']->now()->getTimestamp();
	$s['last'][ $thread ] = $open ? $now : $now - 2 * 86400;
	return $thread;
}

/** Lo que escribe la clienta, atendido por el servidor. @param array<string,mixed> $s Pila. @return array{status:string,text:?string} */
function c3_ask( array $s, string $thread, string $text ): array {
	return $s['ask']->handle( array( 'account' => 1, 'team' => 5 ), $thread, $text );
}

/** Avisos escritos en el hilo por el bot. @param array<string,mixed> $s Pila. @param string $thread Hilo. */
function c3_notices( array $s, string $thread ): int {
	return count( array_filter( c3_customer_messages( $s, $thread ), static fn( Message $m ): bool => str_contains( $m->body, 'no apartamos cupo' ) && str_contains( $m->body, 'Hay lugar' ) ) );
}

/** Texto con el nombre de un taller. @param int $w Taller. @param string $tail Resto de la frase. */
function c3_phrase( int $w, string $tail = '' ): string {
	return 'Hola, avísame si se libera un cupo en ' . get_post( $w )->post_title . $tail;
}

/** Reconocimiento de la petición, grupo y respuesta del servidor. @param array<string,mixed> $s Pila. */
function c3_entry( array $s ): void {
	foreach ( array( 'avísame si se libera un cupo', 'Me avisan cuando haya lugar en el taller?', 'notifícame si se cancela una plaza', 'avísenme cuando se abra un espacio', 'escríbeme si queda un cupo libre' ) as $yes ) {
		c3_check( true === RequestSeatWait::asks( $yes ), 'entrada: reconoce «' . $yes . '».' );
	}
	foreach ( array( 'avísame cuando llegue mi pedido', 'hay cupo en el taller de sábado?', 'quiero un serum', 'avísame cuando tengan stock', 'cuánto cuesta el taller', 'BAJA' ) as $no ) {
		c3_check( false === RequestSeatWait::asks( $no ), 'entrada: no reconoce «' . $no . '».' );
	}
	foreach ( array( array( 'avísame si hay cupo para dos personas', 2 ), array( 'somos 3, avísame si se libera un lugar', 3 ), array( 'avísame si queda un cupo', 1 ), array( 'para 4 amigas', 4 ) ) as [ $text, $n ] ) {
		c3_check( $n === RequestSeatWait::seats_in( $text ), 'entrada: grupo de «' . $text . '».' );
	}
	$w      = c3_workshop( 1 );
	$other  = c3_workshop( 1 );
	c3_hold( $w, 1 );
	$thread = c3_chat( $s );
	$which  = c3_ask( $s, $thread, 'avísame si se libera un cupo en algún taller' );
	c3_check( RequestSeatWait::WHICH === $which['status'] && str_contains( (string) $which['text'], 'cuál taller' ), 'entrada: sin taller identificado se pregunta, no se adivina.' );
	c3_check( array() === $s['books']->for_thread( c3_scope(), $thread ) && ! $s['books']->requested( $thread, time(), WorkshopContactFacts::ttl() ), 'entrada: preguntar no anota ni guarda permiso.' );
	$ok = c3_ask( $s, $thread, c3_phrase( $w, ' para 1 persona' ) );
	c3_check( RequestSeatWait::JOINED === $ok['status'] && str_contains( (string) $ok['text'], get_post( $w )->post_title ) && str_contains( (string) $ok['text'], 'no apartamos cupo' ) && ! c3_promises( (string) $ok['text'] ), 'entrada: anotada, con el texto aprobado y sin prometer: ' . json_encode( $ok ) );
	c3_check( 1 === count( $s['books']->for_thread( c3_scope(), $thread ) ) && true === $s['books']->requested( $thread, time(), WorkshopContactFacts::ttl() ), 'entrada: una espera y el permiso explícito guardado.' );
	c3_check( RequestSeatWait::EXISTS === c3_ask( $s, $thread, c3_phrase( $w ) )['status'] && 1 === count( $s['books']->for_thread( c3_scope(), $thread ) ), 'entrada: repetir no duplica.' );
	// El otro taller tiene cupo: no hace falta espera y no se promete nada.
	$free = c3_ask( $s, $thread, c3_phrase( $other ) );
	c3_check( RequestSeatWait::AVAILABLE === $free['status'] && str_contains( (string) $free['text'], 'Puede llenarse' ) && array() === $s['books']->waiting( c3_scope(), $other ), 'entrada: con cupo no abre espera.' );
	// Un grupo no cabe en una plaza: la espera es del grupo completo.
	$wide = c3_workshop( 3 );
	c3_hold( $wide, 2 );
	$group = c3_chat( $s );
	$res   = c3_ask( $s, $group, c3_phrase( $wide, ' para 2 personas' ) );
	c3_check( RequestSeatWait::JOINED === $res['status'] && str_contains( (string) $res['text'], '2 personas' ), 'entrada: grupo de dos en espera con una plaza libre.' );
	// Apagado: el turno sigue su camino sin escribir nada.
	$s['flags']['enabled'] = false;
	$quiet = c3_chat( $s );
	c3_check( RequestSeatWait::IGNORED === c3_ask( $s, $quiet, c3_phrase( $w ) )['status'] && array() === $s['books']->for_thread( c3_scope(), $quiet ), 'entrada: apagada no reconoce ni anota.' );
	$s['flags']['enabled'] = true;
	// Hilo desconocido: nada.
	c3_check( RequestSeatWait::IGNORED === c3_ask( $s, c3_uuid(), c3_phrase( $w ) )['status'], 'entrada: un hilo que el servidor no conoce se ignora.' );
}

/** Evidencia de contacto: permiso, baja, canal, sesión web y fallos. @param array<string,mixed> $s Pila. */
function c3_facts( array $s ): void {
	$w = c3_workshop( 1 );
	c3_hold( $w, 1 );
	$wa    = c3_chat( $s );
	$ig    = c3_chat( $s, 'instagram' );
	$web   = c3_chat( $s, 'web' );
	$about = static fn( string $thread, string $channel ): array => $s['facts']->facts( NotifySeats::FACTS, str_repeat( 'a', 64 ), $channel, array( 'aliases' => array( 'thread:' . $thread ) ) );
	$closed = array( 'authorized' => false, 'withdrawn' => false, 'purchased' => false, 'issue_open' => false );
	c3_check( $closed === $s['facts']->facts( NotifySeats::FACTS, str_repeat( 'a', 64 ), 'whatsapp', array( 'aliases' => array() ) ), 'evidencia: sin hilo no autoriza.' );
	c3_check( $closed === $about( c3_uuid(), 'whatsapp' ), 'evidencia: un hilo desconocido no autoriza.' );
	c3_check( $closed === $about( $wa, 'whatsapp' ), 'evidencia: sin petición explícita no autoriza.' );
	c3_check( $closed === $about( $wa, 'instagram' ), 'evidencia: el canal pedido debe ser el del hilo.' );
	foreach ( array( $wa => 'whatsapp', $ig => 'instagram' ) as $thread => $channel ) {
		$s['books']->record_request( $thread, $w, 1, time() );
		c3_check( true === $about( $thread, $channel )['authorized'] && false === $about( $thread, $channel )['withdrawn'], 'evidencia: ' . $channel . ' con petición explícita y sin baja.' );
		$s['consents']->withdraw( $s['ids'][ $thread ]['identity_id'], $channel );
		$after = $about( $thread, $channel );
		c3_check( false === $after['authorized'] && true === $after['withdrawn'], 'evidencia: la baja gana en ' . $channel . '.' );
	}
	// La baja en un canal no toca a la persona de otro hilo.
	$other = c3_chat( $s );
	$s['books']->record_request( $other, $w, 1, time() );
	c3_check( true === $about( $other, 'whatsapp' )['authorized'], 'evidencia: la baja es por identidad.' );
	$s['consents']->down = true;
	$broken = $about( $other, 'whatsapp' );
	c3_check( false === $broken['authorized'] && true === $broken['withdrawn'], 'evidencia: si el historial no responde, no se avisa.' );
	$s['consents']->down = false;
	// Petición vencida.
	c3_check( false === $s['books']->requested( $other, time() + WorkshopContactFacts::ttl() + 10, WorkshopContactFacts::ttl() ), 'evidencia: la petición vence.' );
	// Web: solo con la sesión viva.
	$s['books']->record_request( $web, $w, 1, time() );
	c3_check( true === $about( $web, 'web' )['authorized'], 'evidencia: web con sesión viva.' );
	$s['flags']['web_alive'] = false;
	c3_check( true === $about( $web, 'web' )['authorized'] && 'session_expired' === $s['window']( 'web', $web, 5 ), 'evidencia: la web conserva su petición; sin sesión la ventana dice session_expired.' );
	$s['flags']['web_alive'] = true;
	c3_check( 'web' === $s['ids'][ $web ]['channel'] && RequestSeatWait::JOINED === c3_ask( $s, $web, c3_phrase( $w ) )['status'] && 1 === count( $s['books']->for_thread( array( 'channel' => 'web' ) + c3_scope(), $web ) ), 'evidencia: la visitante web se anota con su petición explícita.' );
}

/** Ventana y plantilla por canal, con el transporte falso. @param array<string,mixed> $s Pila. */
function c3_channels( array $s ): void {
	$scope = c3_scope();
	foreach ( array( 'whatsapp' => 'template_not_approved', 'instagram' => 'window_closed' ) as $channel => $reason ) {
		$w   = c3_workshop( 1 );
		$a   = c3_hold( $w, 1 );
		$who = c3_chat( $s, $channel, false );
		$s['clock']->set( new DateTimeImmutable( '@' . time() ) );
		c3_check( RequestSeatWait::JOINED === c3_ask( $s, $who, c3_phrase( $w ) )['status'], $channel . ': anotada.' );
		c3_lapse( $a );
		$done = $s['announce']->handle( $a );
		$wish = $done['planned'][0] ?? '';
		c3_check( array( $w ) === $done['freed'] && 1 === count( $done['planned'] ) && array() === $done['delivered'] && 0 === c3_notices( $s, $who ), $channel . ': fuera de ventana se agenda pero no se escribe.' );
		$last = $s['books']->last_attempt( array( 'channel' => $channel ) + $scope, $wish );
		c3_check( null !== $last && 'not_sent' === $last['status'] && $reason === $last['reason'], $channel . ': queda el motivo ' . $reason . ': ' . json_encode( $last ) );
		c3_check( 'planned' === ( $s['books']->wish( array( 'channel' => $channel ) + $scope, $wish )['status'] ?? '' ), $channel . ': la espera sigue agendada.' );
		// La clienta escribe de nuevo: la ventana se abre. Instagram también sale: es un aviso de servicio que ella pidió, no una promoción.
		$s['last'][ $who ] = $s['clock']->now()->getTimestamp();
		$try = $s['deliver']->handle( array( 'channel' => $channel ) + $scope, $wish );
		c3_check( DeliverSeatNotice::SENT === $try['status'] && 1 === c3_notices( $s, $who ), $channel . ': con la ventana abierta sale: ' . json_encode( $try ) );
		c3_check( DeliverSeatNotice::NOT_SENT === $s['deliver']->handle( array( 'channel' => $channel ) + $scope, $wish )['status'] && 1 === c3_notices( $s, $who ), $channel . ': y no se repite.' );
	}
	// Con una asesora en el hilo el bot no escribe.
	$w   = c3_workshop( 1 );
	$a   = c3_hold( $w, 1 );
	$who = c3_chat( $s, 'whatsapp', true, ConversationState::Human );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $who, c3_phrase( $w ) )['status'], 'asesora: anotada.' );
	c3_lapse( $a );
	$done = $s['announce']->handle( $a );
	c3_check( 1 === count( $done['planned'] ) && array() === $done['delivered'] && 'advisor_handling' === $s['books']->last_attempt( $scope, $done['planned'][0] )['reason'], 'asesora: no se escribe y queda el motivo.' );
	// Segunda barrera: una plantilla que no figura aprobada no genera ninguna petición al proveedor.
	$calls  = 0;
	$sender = new TemplateSender(
		new Transport( 'whatsapp', 'v20.0', array( 'acct-wa' => array( 'destination' => '123456', 'token' => 'sin-valor' ) ), $s['clock'], static function () use ( &$calls ): array {
			++$calls;
			return array( 'status' => 200, 'body' => array() );
		} ),
		array( 'otra_plantilla' => 'es_CO' )
	);
	$res = $sender->send_template( 'acct-wa', 'sender-x', 'bsc_workshop_seats' );
	c3_check( Delivery::Failed === $res->delivery && 0 === $calls, 'plantilla: sin aprobar no toca la red.' );
	$policy = new ChannelPolicy( $s['clock'], array( 'whatsapp' => array( 'acct-wa' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array(), 'human_agent_seconds' => 0 ) ) ) );
	$deny   = $policy->decide( 'whatsapp', 'acct-wa', 'sender-x', 'marketing', 'bsc_workshop_seats', array( 'channel' => 'whatsapp', 'account' => 'acct-wa', 'sender' => 'sender-x', 'purpose' => 'marketing', 'granted' => true ), array() );
	c3_check( false === $deny['allowed'] && 'template_not_approved' === $deny['reason'], 'plantilla: la política tampoco la admite.' );
}

/** Baja, un solo aviso por persona y taller. @param array<string,mixed> $s Pila. */
function c3_baja( array $s ): void {
	$scope = c3_scope();
	// Baja después de anotarse: no sale nada y la espera se cierra.
	$w   = c3_workshop( 1 );
	$a   = c3_hold( $w, 1 );
	$who = c3_chat( $s );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $who, c3_phrase( $w ) )['status'], 'baja: anotada.' );
	$s['consents']->withdraw( $s['ids'][ $who ]['identity_id'], 'whatsapp' );
	c3_lapse( $a );
	$done = $s['announce']->handle( $a );
	c3_check( array() === $done['delivered'] && 0 === c3_notices( $s, $who ) && 'closed' === c3_wish_state( $s, $done['planned'][0] ?? 'x' ), 'baja: tras la baja no sale ningún aviso y la espera se cierra.' );
	$again = c3_ask( $s, $who, c3_phrase( $w ) );
	c3_check( RequestSeatWait::WITHDRAWN === $again['status'] && str_contains( (string) $again['text'], 'no te anoto' ), 'baja: una nueva petición respeta la baja.' );
	// Un solo aviso por persona y taller.
	$w2   = c3_workshop( 1 );
	$b    = c3_hold( $w2, 1 );
	$one  = c3_chat( $s );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $one, c3_phrase( $w2 ) )['status'], 'único: anotada.' );
	c3_lapse( $b );
	$sent = $s['announce']->handle( $b );
	c3_check( 1 === count( $sent['delivered'] ) && 1 === c3_notices( $s, $one ), 'único: el primer aviso sale.' );
	$more = c3_ask( $s, $one, c3_phrase( $w2, ' para 2 personas' ) );
	c3_check( RequestSeatWait::NOTIFIED === $more['status'] && array() === $s['books']->waiting( $scope, $w2, array( 'waiting', 'planned', 'reserved' ) ), 'único: pedir otra vez no abre otra espera.' );
	c3_check( 1 === c3_notices( $s, $one ), 'único: sigue un solo aviso.' );
	$c = c3_hold( $w2, 1 );
	c3_lapse( $c );
	$next = $s['announce']->handle( $c );
	c3_check( array() === $next['delivered'] && 1 === c3_notices( $s, $one ), 'único: una nueva liberación no repite el aviso a la misma persona.' );
}

/** Punta a punta: taller lleno, alguien se anota, otra persona cancela, sale un solo aviso, la persona reserva. @param array<string,mixed> $s Pila. */
function c3_e2e( array $s ): void {
	$scope = c3_scope();
	$w     = c3_workshop( 1 );
	$other = c3_chat( $s );
	$a     = c3_hold( $w, 1, $other );
	$first  = c3_chat( $s );
	$second = c3_chat( $s );
	c3_clock_to( $s, 1 );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $first, c3_phrase( $w ) )['status'], 'e2e: la primera se anota.' );
	c3_clock_to( $s, 2 );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $second, c3_phrase( $w ) )['status'], 'e2e: la segunda se anota.' );
	// Otra persona cancela su reserva: Talleres libera y el evento llega al módulo.
	c3_lapse( $a );
	$digest = c3_bookings_digest();
	$done = $s['announce']->handle( $a );
	c3_check( array( $w ) === $done['freed'] && 1 === count( $done['planned'] ) && 1 === count( $done['delivered'] ), 'e2e: una plaza, un aviso: ' . json_encode( $done ) );
	c3_check( 1 === c3_notices( $s, $first ) && 0 === c3_notices( $s, $second ) && 1 === count( $s['notices'] ), 'e2e: llega solo a la primera de la lista.' );
	$text = c3_customer_messages( $s, $first )[0]->body;
	c3_check( str_contains( $text, get_post( $w )->post_title ) && ! c3_promises( $text ), 'e2e: el aviso nombra el taller y no promete cupo: ' . $text );
	$replay = $s['announce']->handle( $a );
	c3_check( array() === $replay['freed'] && 1 === count( $s['notices'] ), 'e2e: repetir el evento no duplica el aviso.' );
	c3_check( $digest === c3_bookings_digest(), 'e2e: el chat no escribió en las reservas de Talleres.' );
	// La primera reserva y paga: Talleres confirma y el chat lo dice en su hilo.
	$mine = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $first );
	c3_check( true === c3_checkout( $mine ), 'e2e: la clienta reserva con el enlace.' );
	// La segunda quiere la misma plaza a la vez: pierde con «sin cupo», no hay segunda reserva.
	$rival = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi', $second );
	$lost  = c3_checkout( $rival );
	c3_check( is_wp_error( $lost ) && 'bsc_workshop_full' === $lost->get_error_code() && 1 === c3_used( $w ), 'e2e: carrera por la última plaza, gana una.' );
	c3_check( true === c3_pay( $mine ), 'e2e: paga.' );
	c3_check( OnBookingConfirmed::SENT === $s['confirm']->handle( $mine ), 'e2e: Talleres confirmó y se avisa una vez.' );
	$s['announce']->handle( $mine );
	c3_check( 'confirmed' === c3_rows( $mine )[0]['status'] && array() === c3_rows( $rival ) && 1 === c3_notices( $s, $first ), 'e2e: una reserva confirmada, un aviso de cupo.' );
	c3_check( OnBookingConfirmed::RELEASED === $s['confirm']->handle( $rival ) && 0 === count( c3_customer_messages( $s, $second ) ), 'e2e: la perdedora no recibe confirmación ni aviso.' );
	c3_check( 'waiting' === c3_wish_state( $s, NotifySeats::wish_id( $second, $w, '', 1 ) ), 'e2e: la segunda sigue en la lista, sin que se le diga que hay cupo.' );
	// La segunda no reservó y la primera cancela su pedido: ahora sí avisa a la segunda.
	c3_lapse_paid_cancel( $mine );
	$next = $s['announce']->handle( $mine );
	c3_check( array( $w ) === $next['freed'] && 1 === count( $next['delivered'] ) && 1 === c3_notices( $s, $second ) && 1 === c3_notices( $s, $first ), 'e2e: al cancelar la reserva sale un aviso a la siguiente y ninguno repetido.' );
}

/** Cancela un pedido confirmado como lo hace la tienda y deja que Talleres libere. @param int $order Pedido. */
function c3_lapse_paid_cancel( int $order ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . c3_table( 'orders' ) . '` SET status = %s, paid = 0 WHERE id = %d', 'cancelled', $order ) );
	c3_check( true === bsc_workshops_sync_order( $order, 'status' ), 'ayuda: Talleres libera la plaza cancelada.' );
}

// ------------------------------------------------------------------ CNX03: Instagram por servicio, web y plantilla

/** Instagram: el aviso pedido es de servicio y no pasa por la regla comercial. @param array<string,mixed> $s Pila. */
function c3_instagram( array $s ): void {
	$policy = new ContactPolicy();
	$facts  = array( 'evidence_complete' => true, 'exclusions_checked' => true, 'authorized' => true, 'consent_current' => true, 'withdrawn' => false, 'open_issue' => false, 'human_clear' => true, 'purchased' => false, 'stock_available' => true, 'contact_available' => true, 'channel_allowed' => true, 'template_allowed' => true, 'within_hours' => true, 'person_linked' => true, 'promotion_count_7d' => 0 );
	$now    = time();
	$job    = array( 'purpose' => NotifySeats::PURPOSE, 'purpose_class' => 'service', 'channel' => 'instagram' );
	c3_check( 'allowed' === $policy->decide( $job, $facts, array( 'version' => 1 ), $now ), 'instagram: un aviso de servicio pedido por la clienta se permite.' );
	c3_check( 'instagram_commercial_disabled' === $policy->decide( array( 'purpose' => 'replenish', 'purpose_class' => 'marketing' ) + $job, $facts, array( 'version' => 1 ), $now ), 'instagram: lo comercial sigue apagado.' );
	c3_check( 'unknown_purpose' === $policy->decide( array( 'purpose_class' => 'marketing' ) + $job, $facts, array( 'version' => 1 ), $now ), 'instagram: el aviso no se puede disfrazar de promoción.' );
	c3_check( 'permission_missing' === $policy->decide( $job, array( 'authorized' => false ) + $facts, array( 'version' => 1 ), $now ), 'instagram: sin la petición no sale.' );
	$w   = c3_workshop( 1 );
	$a   = c3_hold( $w, 1 );
	$who = c3_chat( $s, 'instagram' );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $who, c3_phrase( $w ) )['status'], 'instagram: anotada.' );
	c3_lapse( $a );
	$done = $s['announce']->handle( $a );
	c3_check( 1 === count( $done['delivered'] ) && 1 === c3_notices( $s, $who ) && 0 === count( $s['calls'] ), 'instagram: dentro de la ventana sale como texto de servicio, sin plantilla.' );
	// Fuera de la ventana: nada, y ni siquiera una plantilla aprobada la habilita.
	$late = c3_real( $GLOBALS['texts'], true );
	$w2   = c3_workshop( 1 );
	$b    = c3_hold( $w2, 1 );
	$cold = c3_chat( $late, 'instagram', false );
	c3_check( RequestSeatWait::JOINED === c3_ask( $late, $cold, c3_phrase( $w2 ) )['status'], 'instagram: anotada fuera de ventana.' );
	c3_lapse( $b );
	$done = $late['announce']->handle( $b );
	$last = $late['books']->last_attempt( array( 'channel' => 'instagram' ) + c3_scope(), $done['planned'][0] ?? '' );
	c3_check( array() === $done['delivered'] && 0 === c3_notices( $late, $cold ) && 0 === count( $late['calls'] ) && 'window_closed' === ( $last['reason'] ?? '' ), 'instagram: fuera de la ventana no sale (ni por plantilla) y queda el motivo: ' . json_encode( $last ) );
}

/** Web: se anota con petición explícita; el aviso llega solo con la sesión viva. @param array<string,mixed> $s Pila. */
function c3_web( array $s ): void {
	$scope = array( 'channel' => 'web' ) + c3_scope();
	$w     = c3_workshop( 1 );
	$a     = c3_hold( $w, 1 );
	$alive = c3_chat( $s, 'web' );
	$gone  = c3_chat( $s, 'web' );
	$res   = c3_ask( $s, $alive, c3_phrase( $w ) );
	c3_check( RequestSeatWait::JOINED === $res['status'] && str_contains( (string) $res['text'], 'esta ventana' ) && ! c3_promises( (string) $res['text'] ), 'web: se anota y se le dice que depende de la ventana abierta: ' . json_encode( $res ) );
	c3_clock_to( $s, 2 );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $gone, c3_phrase( $w ) )['status'], 'web: la segunda también se anota.' );
	c3_check( true === $s['books']->requested( $alive, time(), WorkshopContactFacts::ttl() ), 'web: queda guardada su petición explícita.' );
	// Primero la sesión de la segunda ya no vive: se avisa a la primera y la segunda queda con su motivo.
	c3_lapse( $a );
	$s['flags']['web_alive'] = true;
	$done = $s['announce']->handle( $a );
	c3_check( 1 === count( $done['planned'] ) && 1 === count( $done['delivered'] ) && 1 === c3_notices( $s, $alive ) && 0 === c3_notices( $s, $gone ), 'web: con la sesión viva el aviso llega, una sola vez, a la primera: ' . json_encode( $done ) . json_encode( $s['books']->last_attempt( $scope, $done['planned'][0] ?? '' ) ) );
	// La primera reserva y la plaza se libera otra vez: ahora la sesión de la segunda ya expiró.
	$s['flags']['web_alive'] = false;
	$b = c3_hold( $w, 1 );
	c3_lapse( $b );
	$next = $s['announce']->handle( $b );
	$id   = $next['planned'][0] ?? '';
	$last = $s['books']->last_attempt( $scope, $id );
	c3_check( 1 === count( $next['planned'] ) && array() === $next['delivered'] && 0 === c3_notices( $s, $gone ), 'web: sin sesión viva no se escribe.' );
	c3_check( null !== $last && 'not_sent' === $last['status'] && 'session_expired' === $last['reason'], 'web: queda el motivo session_expired: ' . json_encode( $last ) );
	c3_check( 'planned' === ( $s['books']->wish( $scope, $id )['status'] ?? '' ), 'web: la espera sigue agendada, no se pierde ni se promete.' );
	$s['flags']['web_alive'] = true;
	c3_check( DeliverSeatNotice::SENT === $s['deliver']->handle( $scope, $id )['status'] && 1 === c3_notices( $s, $gone ), 'web: si la sesión vuelve a estar viva el aviso sale.' );
	c3_check( DeliverSeatNotice::NOT_SENT === $s['deliver']->handle( $scope, $id )['status'] && 1 === c3_notices( $s, $gone ), 'web: y no se repite.' );
	// La web no usa la agenda de Meta: nada se agenda ahí.
	c3_check( null === $s['store']->find( $scope, $id ), 'web: no hay trabajo en la agenda de seguimientos.' );
}

/** Plantilla `workshop_seat_available` (FIN02): fuera de las 24 h, solo si Meta la aprobó. @param array<string,mixed> $unused Pila sin plantilla. */
function c3_template( array $unused ): void {
	$texts = $GLOBALS['texts'];
	$wa    = c3_scope();
	// Sin plantilla aprobada: no sale y queda el motivo.
	$s     = c3_real( $texts, false );
	$w     = c3_workshop( 1 );
	$a     = c3_hold( $w, 1 );
	$cold  = c3_chat( $s, 'whatsapp', false );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $cold, c3_phrase( $w ) )['status'], 'plantilla: anotada fuera de ventana.' );
	c3_lapse( $a );
	$done = $s['announce']->handle( $a );
	c3_check( array() === $done['delivered'] && 0 === count( $s['calls'] ) && 'template_not_approved' === $s['books']->last_attempt( $wa, $done['planned'][0] ?? '' )['reason'], 'plantilla: sin aprobar no sale ni toca el transporte.' );
	// Con la plantilla aprobada y el emisor falso: sale por plantilla, una sola vez.
	$s    = c3_real( $texts, true );
	$w    = c3_workshop( 1 );
	$b    = c3_hold( $w, 1 );
	$cold = c3_chat( $s, 'whatsapp', false );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $cold, c3_phrase( $w ) )['status'], 'plantilla: anotada (aprobada).' );
	$s['consents']->withdraw( $s['ids'][ c3_chat( $s ) ]['identity_id'], 'whatsapp' );
	c3_lapse( $b );
	$done = $s['announce']->handle( $b );
	c3_check( 1 === count( $done['delivered'] ) && 1 === count( $s['calls'] ), 'plantilla: sale por la plantilla aprobada, una vez: ' . json_encode( $done ) );
	$sent = $s['calls'][0] ?? array();
	$vars = $sent['template']['components'][0]['parameters'] ?? array();
	c3_check( SeatTemplate::NAME === ( $sent['template']['name'] ?? '' ) && 'template' === ( $sent['type'] ?? '' ) && 'es_CO' === ( $sent['template']['language']['code'] ?? '' ), 'plantilla: nombre e idioma aprobados.' );
	c3_check( 2 === count( $vars ) && str_contains( (string) $vars[0]['text'], get_post( $w )->post_title ) && '' !== (string) $vars[1]['text'], 'plantilla: dos variables, taller y horario.' );
	c3_check( 1 === count( c3_customer_messages( $s, $cold ) ) && Delivery::Sent === c3_customer_messages( $s, $cold )[0]->delivery && 0 === count( $s['notices'] ), 'plantilla: queda en el historial y no se encola otro texto libre.' );
	$id = $done['planned'][0];
	c3_check( DeliverSeatNotice::NOT_SENT === $s['deliver']->handle( $wa, $id )['status'] && 1 === count( $s['calls'] ), 'plantilla: no se repite.' );
	// Una baja posterior frena aun con la plantilla aprobada.
	$w2   = c3_workshop( 1 );
	$c    = c3_hold( $w2, 1 );
	$gone = c3_chat( $s, 'whatsapp', false );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $gone, c3_phrase( $w2 ) )['status'], 'plantilla: otra anotada.' );
	$s['consents']->withdraw( $s['ids'][ $gone ]['identity_id'], 'whatsapp' );
	c3_lapse( $c );
	$done = $s['announce']->handle( $c );
	c3_check( array() === $done['delivered'] && 1 === count( $s['calls'] ), 'plantilla: la baja manda sobre la plantilla.' );
	// Dentro de la ventana no hace falta plantilla: sale el texto libre.
	$w3   = c3_workshop( 1 );
	$d    = c3_hold( $w3, 1 );
	$warm = c3_chat( $s );
	c3_check( RequestSeatWait::JOINED === c3_ask( $s, $warm, c3_phrase( $w3 ) )['status'], 'plantilla: anotada con la ventana abierta.' );
	c3_lapse( $d );
	$done = $s['announce']->handle( $d );
	c3_check( 1 === count( $done['delivered'] ) && 1 === count( $s['calls'] ) && 1 === c3_notices( $s, $warm ), 'plantilla: dentro de la ventana sale el texto, sin gastar plantilla.' );
	// Declaración para FIN02.
	c3_check( 'UTILITY' === SeatTemplate::CATEGORY && array( 'workshop', 'slot' ) === SeatTemplate::VARIABLES && 1 === preg_match( '/^[a-z0-9_]{1,512}$/D', SeatTemplate::NAME ) && ! c3_promises( SeatTemplate::BODY ), 'plantilla: declaración válida y sin promesas.' );
}

/** Dos pagos a la vez por la última plaza, con dos conexiones: gana uno, el otro queda sin cupo. @param string $prefix Prefijo. */
function c3_last_seat( string $prefix ): void {
	for ( $round = 0; $round < 5; ++$round ) {
		$w   = c3_workshop( 1 );
		$a   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$b   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$out = c3_race( $prefix, array( 'do' => 'pay', 'order' => $a ), array( 'do' => 'pay', 'order' => $b ) );
		sort( $out );
		c3_check( array( 'RESULT bsc_workshop_full', 'RESULT ok' ) === $out, 'último cupo ' . $round . ': un pago confirma y el otro queda sin cupo: ' . implode( ' | ', $out ) );
		$rows = array_merge( c3_rows( $a ), c3_rows( $b ) );
		c3_check( 1 === count( $rows ) && 'confirmed' === $rows[0]['status'] && 1 === c3_used( $w ), 'último cupo ' . $round . ': una sola reserva confirmada, sin sobreventa.' );
	}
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
function c3_race( string $prefix, array $a, array $b ): array {
	$procs = array();
	foreach ( array( $a, $b ) as $payload ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		c3_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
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
			c3_check( false, 'El hijo no quedó listo: ' . $why );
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

/** Dos compradoras por la última plaza; dos procesos que reclaman la misma liberación, el mismo cambio de estado o guardan esperas distintas. @param string $prefix Prefijo. @param array<string,mixed> $s Pila. */
function c3_concurrent( string $prefix, array $s ): void {
	global $wpdb;
	$scope = c3_scope();
	for ( $round = 0; $round < 3; ++$round ) {
		$w   = c3_workshop( 1 );
		$a   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$b   = c3_order( array( array( 'wid' => $w, 'qty' => 1 ) ), 'pending', false, 'wompi' );
		$out = c3_race( $prefix, array( 'do' => 'sync', 'order' => $a ), array( 'do' => 'sync', 'order' => $b ) );
		sort( $out );
		c3_check( array( 'RESULT bsc_workshop_full', 'RESULT ok' ) === $out, 'carrera ' . $round . ': una reserva y una negativa: ' . implode( ' | ', $out ) );
		c3_check( 1 === c3_used( $w ) && 1 === count( c3_rows( $a ) ) + count( c3_rows( $b ) ), 'carrera ' . $round . ': una sola fila efectiva (el cupo lo decide el servidor, con cerrojo).' );
	}
	for ( $round = 0; $round < 3; ++$round ) {
		$w = c3_workshop( 1 );
		$o = c3_hold( $w, 1 );
		c3_lapse( $o );
		$out = c3_race( $prefix, array( 'do' => 'release', 'order' => $o ), array( 'do' => 'release', 'order' => $o ) );
		sort( $out );
		c3_check( array( 'RESULT 0', 'RESULT 1' ) === $out, 'liberación ' . $round . ': una lista y una vacía: ' . implode( ' | ', $out ) );
	}
	for ( $round = 0; $round < 3; ++$round ) {
		$w = c3_workshop( 1 );
		c3_hold( $w, 1 );
		$p   = c3_wait( $s, $w, 1, 1 );
		$out = c3_race( $prefix, array( 'do' => 'move', 'id' => $p[0] ), array( 'do' => 'move', 'id' => $p[0] ) );
		sort( $out );
		c3_check( array( 'RESULT 0', 'RESULT 1' ) === $out && 'reserved' === c3_wish_state( $s, $p[0] ), 'reserva de aviso ' . $round . ': una sola gana: ' . implode( ' | ', $out ) );
	}
	for ( $round = 0; $round < 3; ++$round ) {
		$w   = c3_workshop( 1 );
		$ids = array( 'carrera-' . $round . '-a', 'carrera-' . $round . '-b' );
		$out = c3_race( $prefix, array( 'do' => 'save', 'id' => $ids[0], 'workshop' => $w ), array( 'do' => 'save', 'id' => $ids[1], 'workshop' => $w ) );
		c3_check( array( 'RESULT 1', 'RESULT 1' ) === $out && 'waiting' === c3_wish_state( $s, $ids[0] ) && 'waiting' === c3_wish_state( $s, $ids[1] ), 'esperas ' . $round . ': dos guardados a la vez, ninguno se pierde: ' . implode( ' | ', $out ) );
	}
	c3_check( $wpdb->last_error === '', 'carreras sin error de base.' );
	echo "CNX03 dos procesos a la vez (último cupo, liberación, reserva de aviso y guardado de esperas, 3 rondas cada una).\n";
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
	fwrite( STDERR, "CNX03 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "CNX03 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$texts    = array(
	'workshop-booking' => (string) file_get_contents( __DIR__ . '/../../messages/es_CO/workshop-booking.md' ),
	'workshop'         => (string) file_get_contents( __DIR__ . '/../../messages/es_CO/workshop.md' ),
);
try {
	c3_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Cnx03Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		$s   = c3_stack( $texts );
		echo "READY\n";
		c3_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
		if ( 'sync' === $job['do'] ) {
			$r = bsc_workshops_sync_order( (int) $job['order'], 'checkout' );
			echo 'RESULT ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'ok' ) . "\n";
		} elseif ( 'pay' === $job['do'] ) {
			$r = c3_pay( (int) $job['order'] );
			echo 'RESULT ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'ok' ) . "\n";
		} elseif ( 'release' === $job['do'] ) {
			echo 'RESULT ' . count( $s['confirm']->released( (int) $job['order'] ) ) . "\n";
		} elseif ( 'move' === $job['do'] ) {
			echo 'RESULT ' . ( $s['books']->move( c3_scope(), (string) $job['id'], 'waiting', 'reserved' ) ? 1 : 0 ) . "\n";
		} else {
			echo 'RESULT ' . ( $s['books']->save_wish( c3_scope(), array( 'id' => (string) $job['id'], 'workshop' => (int) $job['workshop'], 'status' => 'waiting', 'thread' => 'x' ) ) ? 1 : 0 ) . "\n";
		}
	} else {
		c3_check( 0 === (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl = array(
			"CREATE TABLE `{$prefix}cnx03_posts` (id INT NOT NULL PRIMARY KEY, title VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL, settings TEXT NOT NULL, demo TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}cnx03_orders` (id INT NOT NULL PRIMARY KEY, status VARCHAR(20) NOT NULL, method VARCHAR(20) NOT NULL, total INT NOT NULL, paid TINYINT NOT NULL, txn VARCHAR(40) NOT NULL, items TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}cnx03_meta` (order_id INT NOT NULL, k VARCHAR(64) NOT NULL, v TEXT NOT NULL, PRIMARY KEY (order_id, k)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}cnx03_notes` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, note TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}cnx03_jobs` (id CHAR(36) NOT NULL PRIMARY KEY, command_key VARCHAR(128) NOT NULL, json TEXT NOT NULL, KEY ck (command_key)) ENGINE=InnoDB",
			// Misma forma que la tabla de opciones de WordPress, la que usa el libro de esperas.
			"CREATE TABLE `{$prefix}options` (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL, option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', UNIQUE KEY option_name (option_name)) ENGINE=InnoDB",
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
			c3_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		$list = array(
			'bind'          => 'c3_bind',
			'double_pay'    => 'c3_double_pay',
			'release_order' => 'c3_release_order',
			'group'         => 'c3_group',
			'consent'       => 'c3_consent',
			'disorder'      => 'c3_disorder',
			'ledger'        => 'c3_ledger',
			'entry'         => static fn( array $s ) => c3_entry( c3_real( $GLOBALS['texts'] ) ),
			'evidence'      => static fn( array $s ) => c3_facts( c3_real( $GLOBALS['texts'] ) ),
			'channels'      => static fn( array $s ) => c3_channels( c3_real( $GLOBALS['texts'] ) ),
			'baja'          => static fn( array $s ) => c3_baja( c3_real( $GLOBALS['texts'] ) ),
			'e2e'           => static fn( array $s ) => c3_e2e( c3_real( $GLOBALS['texts'] ) ),
			'instagram'     => static fn( array $s ) => c3_instagram( c3_real( $GLOBALS['texts'] ) ),
			'web'           => static fn( array $s ) => c3_web( c3_real( $GLOBALS['texts'] ) ),
			'template'      => 'c3_template',
		);
		c3_wiring();
		c3_layers();
		echo "CNX03 cableado y capas\n";
		foreach ( array( $list, array_reverse( $list, true ) ) as $pass => $scenarios ) {
			foreach ( $scenarios as $label => $function ) {
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$function( c3_stack( $texts ) );
				echo 'CNX03 ' . $label . ( 0 === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		c3_concurrent( $prefix, c3_stack( $texts ) );
		c3_last_seat( $prefix );
		echo "CNX03 dos pagos simultáneos por el último cupo (5 rondas, dos conexiones).\n";
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'CNX03 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$tables = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables ? $tables->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
		}
		$left = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		if ( 0 !== $left ) {
			fwrite( STDERR, "CNX03 dejó {$left} tablas.\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "CNX03 OK\n";
}
exit( $exit );
