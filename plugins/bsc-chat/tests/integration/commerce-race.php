<?php
/**
 * QA03: compra y taller de extremo a extremo, con carreras reales entre conexiones.
 *
 * Corre solo sobre el MySQL desechable de `tools/chat-test.sh` (el mismo contrato que SALE04, SALE05 y TAL02: loopback,
 * usuario sin privilegios de root, base `bsc_chat_test_*`). Cada corrida crea tablas con un prefijo exclusivo y las borra al
 * final; nunca toca la base de la tienda ni a ninguna clienta.
 *
 * REAL en esta prueba (código del repositorio, sin modificar):
 * - Dominio y aplicación del chat: `BindOrder`, `OnPaid`, `OnTracking`, `RedeemCart`, `OnBookingConfirmed`.
 * - Adaptadores del chat sobre MySQL: `WooOrders`, `WooPaid`, `Tracking`, `Db\RedeemLinks`, `ChatStore`, `ReplyQueue`, `UnitOfWork`,
 *   `AuditStore`, `WorkshopCheckout`, `CarrierSandbox`.
 * - Tema: `bsc_wompi_process_webhook` (firma, conciliación, estados) y `wompi-compat.php`; `BSC_DB_Lock`; Talleres
 *   (`store.php` y `orders.php`: cupos, reserva, confirmación, devolución).
 *
 * SIMULADO (doble en esta prueba):
 * - WordPress y WooCommerce: el pedido (`WC_Order`) vive en tablas del prefijo, así los procesos hijos ven lo mismo.
 * - El inventario del tema (`BSC_Order_Stock`): una reserva por unidad sobre tablas propias, con la misma regla que SALE04.
 * - Wompi: la API privada es un doble determinista (`Wompi_Portal_Pagos_API`) y los eventos se firman aquí con el secreto de
 *   prueba. No hay red, correo ni transportadora real (`wp_mail` lanza; la guía es `CarrierSandbox`, que nunca es real).
 *
 * Cada escenario crea sus propias filas y declara una matriz de conteos (pedidos, inventario, cupo, cobro, trabajo, mensaje).
 * La lista corre en orden directo y en orden inverso y las matrices observadas deben coincidir.
 *
 * Sin identificador de ficha: el runner lo ejecuta mediante `QA03.php`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\BindOrder;
use BSC\Chat\Application\Sales\OnPaid;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Application\Sales\RedeemCart;
use BSC\Chat\Application\Workshops\OnBookingConfirmed;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\Redemption;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\RedeemLinks;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Infrastructure\Store\WooOrders;
use BSC\Chat\Infrastructure\Store\WooPaid;
use BSC\Chat\Infrastructure\Store\WorkshopCheckout;
use BSC\Chat\Ports\CarrierGateway;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\OrderStore;
use BSC\Chat\Ports\RedeemLinks as RedeemLinksPort;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\StoreCart;
use BSC\Chat\Ports\UnitOfWork as UnitOfWorkPort;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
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
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
/** @param mixed ...$args Argumentos. */
function wp_cache_delete( mixed ...$args ): bool {
	return true;
}
/** @param string $name Opción. @param mixed $fallback Valor por defecto. */
function get_option( string $name, mixed $fallback = false ): mixed {
	return $fallback;
}
/** Talleres publica la revisión de disponibilidad al cambiar un cupo. Sin estado, como `get_option`. @param mixed ...$args Argumentos. */
function update_option( mixed ...$args ): bool {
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
/** @param string $key Clave. */
function sanitize_key( string $key ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
}
/** @param string $value Texto. */
function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}
/** @param mixed $value Valor. */
function wp_unslash( mixed $value ): mixed {
	return $value;
}
/** @param string $text Texto. */
function esc_html( string $text ): string {
	return $text;
}
/** @param string $url Dirección. @param int $component Parte. */
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
/** Cualquier correo real es un fallo. @param mixed ...$args Argumentos. */
function wp_mail( mixed ...$args ): never {
	throw new RuntimeException( 'wp_mail real prohibido.' );
}

/** Registro de ganchos con prioridades y número de argumentos, como WordPress. */
$GLOBALS['qa3_hooks'] = array();
/** @param string $hook Gancho. @param callable $callback Función. @param int $priority Prioridad. @param int $args Argumentos. */
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['qa3_hooks'][ $hook ][ $priority ][] = array( $callback, $args );
	return true;
}
/** @param mixed ...$args Argumentos. */
function add_filter( mixed ...$args ): bool {
	return true;
}
/** @param string $hook Gancho. @param mixed ...$args Argumentos. */
function do_action( string $hook, mixed ...$args ): void {
	$by_priority = $GLOBALS['qa3_hooks'][ $hook ] ?? array();
	ksort( $by_priority );
	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$entry[0]( ...array_slice( $args, 0, $entry[1] ) );
		}
	}
}

/** Efectos laterales observables: lo que saldría al mundo real. @param string $kind Clase. @param string $ref Referencia. */
function qa3_effect( string $kind, string $ref = '' ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . $wpdb->prefix . 'qa03_effects` (kind, ref) VALUES (%s, %s)', $kind, $ref ) );
}
/** Correo de Talleres: solo se cuenta; nunca se envía. */
function bsc_workshops_kick_mail(): void {
	qa3_effect( 'mail', 'workshops' );
}
/** @param int $id Taller. @param array<string,mixed> $settings Ajustes. */
function bsc_workshops_queue_waiting( int $id, array $settings ): bool {
	qa3_effect( 'waiting', (string) $id );
	return true;
}
/** @param mixed ...$args Argumentos. */
function wp_schedule_single_event( mixed ...$args ): bool {
	qa3_effect( 'scheduled', (string) ( $args[1] ?? '' ) );
	return true;
}
/** @param mixed ...$args Argumentos. */
function wp_next_scheduled( mixed ...$args ): bool {
	return false;
}
/** Registro de WooCommerce: guarda solo el motivo técnico. */
function wc_get_logger(): object {
	return new class() {
		/** @param string $level Nivel. @param string $message Mensaje. @param array<string,mixed> $context Contexto. */
		public function log( string $level, string $message, array $context = array() ): void {
			$GLOBALS['qa3_log'][] = (string) ( $context['reason'] ?? '' );
		}
	};
}
$GLOBALS['qa3_log'] = array();

/** Superficie de wpdb sobre una conexión real, con las dos formas de lectura que usan el chat y Talleres. */
final class Qa3Db {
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
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r;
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

	/** @param string $sql Consulta. @param string $format Formato. @return object|array<string,mixed>|null */
	public function get_row( string $sql, string $format = OBJECT ): object|array|null {
		return $this->get_results( $sql, $format )[0] ?? null;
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
}
class_alias( Qa3Db::class, 'wpdb' );

/** Identificador de 36 caracteres. */
function qa3_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** @param string $name Nombre lógico. */
function qa3_t( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'qa03_' . $name;
}

/** Publicación de Talleres: solo lo que lee Talleres. */
class WP_Post {
	public int $ID = 0;
	public string $post_type   = 'bsc_workshop';
	public string $post_status = 'publish';
	public string $post_title  = '';
	public string $post_password = '';
}
/** Talleres de la prueba, por identificador: estado y ajustes. @var array<int,array{status:string,settings:array<string,mixed>}> */
$GLOBALS['qa3_posts'] = array();
/** @param int $id Publicación. */
function get_post( int $id ): ?WP_Post {
	$row = $GLOBALS['qa3_posts'][ $id ] ?? null;
	if ( null === $row ) {
		return null;
	}
	$post              = new WP_Post();
	$post->ID          = $id;
	$post->post_status = $row['status'];
	$post->post_title  = 'Taller QA03 ' . $id;
	return $post;
}
/** @param int $id Publicación. @param string $key Clave. @param bool $single Uno. */
function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
	if ( '_bsc_workshop_settings' === $key ) {
		return $GLOBALS['qa3_posts'][ $id ]['settings'] ?? '';
	}
	return '';
}

/** Línea de pedido: taller o producto. */
final class Qa3Item {
	/** @param array<string,mixed> $data Datos de la línea. */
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

/** Método de envío del pedido. */
final class Qa3Shipping {
	/** @param string $id Identificador. */
	public function __construct( private string $id ) {}

	/** Identificador. */
	public function get_method_id(): string {
		return $this->id;
	}
}

/** Pedido de WooCommerce: todo vive en tablas del prefijo; un pedido nuevo guarda metadatos en memoria hasta `save()`. */
class WC_Order {
	/** @var array<string,mixed> Metadatos escritos antes de que el pedido tenga fila. */
	private array $buffer = array();
	public string $item_uid = '';
	public int $saves       = 0;

	/** @param int $id Pedido (cero: aún sin guardar). */
	public function __construct( private int $id = 0 ) {
		$this->item_uid = qa3_uuid();
	}

	/** @return array<string,mixed> */
	private function row(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . qa3_t( 'orders' ) . '` WHERE id = %d', $this->id ), ARRAY_A );
		return $rows[0] ?? array();
	}

	/** @param array<string,mixed> $data Columnas. */
	private function put( array $data ): void {
		global $wpdb;
		$wpdb->update( qa3_t( 'orders' ), $data, array( 'id' => $this->id ) );
	}

	/** Existe. */
	public function exists(): bool {
		return $this->id > 0 && array() !== $this->row();
	}

	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}

	/** Número. */
	public function get_order_number(): string {
		return (string) $this->id;
	}

	/** Clave pública del pedido. */
	public function get_order_key(): string {
		return 'wc_order_qa03_' . $this->id;
	}

	/** Estado. */
	public function get_status(): string {
		return 0 === $this->id ? 'pending' : (string) $this->row()['status'];
	}

	/** @param string|list<string> $status Estados. */
	public function has_status( string|array $status ): bool {
		return in_array( $this->get_status(), (array) $status, true );
	}

	/** Como WooCommerce: solo pendiente o fallido admiten pago. */
	public function needs_payment(): bool {
		return in_array( $this->get_status(), array( 'pending', 'failed' ), true );
	}

	/** Pasarela. */
	public function get_payment_method(): string {
		return 0 === $this->id ? 'wompi' : (string) $this->row()['method'];
	}

	/** Moneda. */
	public function get_currency(): string {
		return 0 === $this->id ? 'COP' : (string) $this->row()['currency'];
	}

	/** Total. */
	public function get_total(): float {
		return 0 === $this->id ? 0.0 : (float) $this->row()['total_cents'] / 100;
	}

	/** Cliente. */
	public function get_customer_id(): int {
		return 0 === $this->id ? 0 : (int) $this->row()['customer'];
	}

	/** Transacción. */
	public function get_transaction_id(): string {
		return 0 === $this->id ? '' : (string) $this->row()['txn'];
	}

	/** @param string $id Transacción. */
	public function set_transaction_id( string $id ): void {
		$this->put( array( 'txn' => $id ) );
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?DateTimeImmutable {
		return 0 !== $this->id && '1' === (string) $this->row()['paid'] ? new DateTimeImmutable() : null;
	}

	/** Pago acreditado según WooCommerce. */
	public function is_paid(): bool {
		return in_array( $this->get_status(), array( 'processing', 'completed', 'preparing', 'shipped' ), true );
	}

	/** Correo sintético. */
	public function get_billing_email(): string {
		return 'qa03-' . $this->id . '@example.invalid';
	}

	/** @param string $value Valor. */
	public function set_billing_email( string $value ): void {}

	/** Nombre. */
	public function get_billing_first_name(): string {
		return 'Clienta';
	}

	/** @param string $value Valor. */
	public function set_billing_first_name( string $value ): void {}

	/** Apellido. */
	public function get_billing_last_name(): string {
		return 'Prueba ' . $this->id;
	}

	/** Teléfono. */
	public function get_billing_phone(): string {
		return '3000000000';
	}

	/** @param string $value Valor. */
	public function set_billing_phone( string $value ): void {}

	/** @return list<Qa3Shipping> */
	public function get_shipping_methods(): array {
		$ship = (string) $this->get_meta( '_qa3_shipping', true );
		return '' === $ship ? array() : array_map( static fn( string $id ): Qa3Shipping => new Qa3Shipping( $id ), explode( ',', $ship ) );
	}

	/** @return list<Qa3Item> */
	public function get_items(): array {
		return 0 === $this->id ? array() : array_map( static fn( array $item ): Qa3Item => new Qa3Item( $item ), (array) json_decode( (string) $this->row()['items'], true ) );
	}

	/** @param int $item_id Línea. */
	public function get_qty_refunded_for_item( int $item_id ): int {
		global $wpdb;
		return -1 * (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(qty),0) FROM `' . qa3_t( 'refunds' ) . '` WHERE order_id = %d AND item_id = %d', $this->id, $item_id ) );
	}

	/** @param int $item_id Línea. */
	public function get_total_refunded_for_item( int $item_id ): float {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM `' . qa3_t( 'refunds' ) . '` WHERE order_id = %d AND item_id = %d', $this->id, $item_id ) );
	}

	/** @param int $item_id Línea. @param int|string $rate Tarifa. */
	public function get_tax_refunded_for_item( int $item_id, int|string $rate ): float {
		return 0.0;
	}

	/** @param Qa3Item $item Línea. @param bool $tax Con impuestos. @param bool $round Redondear. */
	public function get_line_total( Qa3Item $item, bool $tax = true, bool $round = true ): float {
		return $item->total();
	}

	/** @param bool $force Releer. */
	public function read_meta_data( bool $force = false ): void {}

	/** @param string $key Clave. @param bool $single Uno. */
	public function get_meta( string $key, bool $single = true ): mixed {
		global $wpdb;
		if ( 0 === $this->id ) {
			return $this->buffer[ $key ] ?? '';
		}
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . qa3_t( 'meta' ) . '` WHERE order_id = %d AND k = %s', $this->id, $key ) );
		return null === $value ? '' : unserialize( $value );
	}

	/** @param string $key Clave. @param mixed $value Valor. */
	public function update_meta_data( string $key, mixed $value ): void {
		global $wpdb;
		if ( 0 === $this->id ) {
			$this->buffer[ $key ] = $value;
			return;
		}
		$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . qa3_t( 'meta' ) . '` (order_id, k, v) VALUES (%d, %s, %s)', $this->id, $key, serialize( $value ) ) );
	}

	/** @param string $key Clave. */
	public function delete_meta_data( string $key ): void {
		global $wpdb;
		unset( $this->buffer[ $key ] );
		if ( $this->id > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . qa3_t( 'meta' ) . '` WHERE order_id = %d AND k = %s', $this->id, $key ) );
		}
	}

	/** Guarda: un pedido nuevo recibe su fila y sus metadatos pendientes. */
	public function save(): int {
		global $wpdb;
		++$this->saves;
		if ( 0 === $this->id ) {
			$wpdb->query( 'INSERT INTO `' . qa3_t( 'orders' ) . "` (status, method, currency, total_cents, paid, txn, customer, items) VALUES ('pending','wompi','COP',0,0,'',0,'[]')" );
			$this->id = (int) $wpdb->connection->insert_id;
			foreach ( $this->buffer as $key => $value ) {
				$this->update_meta_data( $key, $value );
			}
			$this->buffer = array();
			$this->update_meta_data( '_qa3_item_uid', $this->item_uid );
		}
		return $this->id;
	}

	/** @param string $note Nota. */
	public function add_order_note( string $note ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . qa3_t( 'notes' ) . '` (order_id, note) VALUES (%d, %s)', $this->id, $note ) );
	}

	/** @param string $to Estado nuevo. @param string $note Nota. */
	public function update_status( string $to, string $note = '' ): bool {
		$from = $this->get_status();
		if ( $from === $to ) {
			return true;
		}
		$this->put( array( 'status' => $to ) );
		if ( '' !== $note ) {
			$this->add_order_note( $note );
		}
		do_action( 'woocommerce_order_status_changed', $this->id, $from, $to, $this );
		return true;
	}

	/** Como `WC_Order::payment_complete`: solo desde pendiente, fallido, retenido o cancelado. @param string $transaction_id Transacción. */
	public function payment_complete( string $transaction_id = '' ): bool {
		if ( ! in_array( $this->get_status(), array( 'pending', 'on-hold', 'failed', 'cancelled' ), true ) ) {
			return false;
		}
		qa3_effect( 'charge', (string) $this->id );
		$this->put( array( 'paid' => 1, 'txn' => '' !== $transaction_id ? $transaction_id : $this->get_transaction_id() ) );
		$this->update_status( 'processing' );
		do_action( 'woocommerce_payment_complete', $this->id );
		return true;
	}
}

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	$order = new WC_Order( $id );
	return $order->exists() ? $order : null;
}

/** Búsqueda de pedidos por metadatos, como `wc_get_orders` con HPOS. @param array<string,mixed> $args Filtros. @return list<int> */
function wc_get_orders( array $args ): array {
	global $wpdb;
	$found = null;
	foreach ( (array) ( $args['meta_query'] ?? array() ) as $clause ) {
		if ( ! is_array( $clause ) ) {
			continue;
		}
		$ids = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, v FROM `' . qa3_t( 'meta' ) . '` WHERE k = %s', (string) $clause['key'] ), ARRAY_A ) as $row ) {
			if ( (string) unserialize( (string) $row['v'] ) === (string) $clause['value'] ) {
				$ids[] = (int) $row['order_id'];
			}
		}
		$found = null === $found ? $ids : array_values( array_intersect( $found, $ids ) );
	}
	return $found ?? array();
}

/** Plugin de pasarela (tercero): ajustes de prueba y API determinista. */
class Wompi_Portal_Pagos_Main {
	public const FIELD_PAYMENT_METHOD_TYPE = '_wompi_payment_method_type';
	/** @var array<string,string> */
	public static array $settings = array();

	/** @param string $key Clave. @param string $fallback Valor por defecto. */
	public static function get_setting( string $key, string $fallback = '' ): string {
		return self::$settings[ $key ] ?? $fallback;
	}
}
/** API privada de Wompi: devuelve la transacción registrada por la prueba; nunca sale a la red. */
class Wompi_Portal_Pagos_API {
	/** @var array<string,object> */
	public static array $transactions = array();
	public static int $calls          = 0;
	public static bool $down          = false;

	/** Instancia. */
	public static function instance(): self {
		return new self();
	}

	/** @param string $method Verbo. @param string $path Ruta. @param mixed $body Cuerpo. @param bool $authenticated Con clave privada. */
	public function request( string $method, string $path, mixed $body, bool $authenticated ): object {
		++self::$calls;
		if ( 'GET' !== $method || ! $authenticated || null !== $body || self::$down ) {
			throw new RuntimeException( 'API simulada no disponible.' );
		}
		$id = rawurldecode( substr( $path, strlen( '/transactions/' ) ) );
		return (object) array( 'data' => self::$transactions[ $id ] ?? null );
	}
}

// Código real del tema: bloqueo, Talleres y Wompi. Sus `add_action` quedan en el registro de ganchos.
require_once $theme . '/includes/class-bsc-db-lock.php';
require_once $theme . '/plugins/talleres/store.php';
require_once $theme . '/plugins/talleres/orders.php';
require_once $theme . '/inc/payments/wompi-compat.php';
require_once $theme . '/inc/payments/wompi-security.php';
require_once $root . '/tests/Fakes/FixedClock.php';
/** Ganchos permanentes (código real cargado): cada escenario vuelve a ellos. */
$GLOBALS['qa3_base_hooks'] = $GLOBALS['qa3_hooks'];

// ------------------------------------------------------------------ dobles del chat

/** Reloj de la prueba. */
final class Qa3Clock implements Clock {
	public DateTimeImmutable $time;

	public function __construct() {
		$this->time = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	public function now(): DateTimeImmutable {
		return $this->time;
	}
}

/** Carrito de la tienda de una sesión, con instantáneas para deshacer. */
final class Qa3Store implements StoreCart {
	public string $session = 'A';
	/** @var array<string,array<int,int>> */
	public array $carts = array();
	/** @var array<string,array<string,bool>> */
	public array $marks = array();
	/** @var array<int,int> */
	public array $stock = array( 1 => 5, 2 => 5 );
	public int $adds    = 0;
	/** @var array<string,array<string,mixed>> */
	public array $pending = array();

	public function session_key(): string {
		return $this->session;
	}

	public function lines(): array {
		$out = array();
		foreach ( $this->carts[ $this->session ] ?? array() as $product => $quantity ) {
			$out[] = array( 'product_id' => (int) $product, 'variation_id' => null, 'variant_key' => null, 'quantity' => $quantity, 'label' => 'Producto ' . $product );
		}
		return $out;
	}

	public function can_buy( ProductOffer $offer, int $quantity ): bool {
		return $quantity <= $this->stock[ $offer->product_id ];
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

/** Carrito de una sesión del checkout: solo las líneas. */
final class Qa3Lines implements StoreCart {
	/** @var list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,label:string}> */
	public array $lines = array();

	/** @param string $session Sesión. */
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

/** Catálogo con precios y disponibilidad editables. */
final class Qa3Catalog implements Catalog {
	/** @var array<int,int> */
	public array $price = array( 1 => 10000, 2 => 25000 );

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( ! isset( $this->price[ $product_id ] ) ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'web', true, new Money( $this->price[ $product_id ], 'COP' ), 'Producto ' . $product_id, 'https://example.test/p/' . $product_id );
	}
}

/** Hilos en memoria con control de versión, para el aviso de reserva de Talleres. */
final class Qa3Threads implements ConversationStore {
	/** @var array<string,Conversation> */
	public array $threads = array();
	/** @var array<string,list<Message>> */
	public array $messages = array();

	/** @param string $id Hilo. @param int $team Equipo. */
	public function seed( string $id, int $team ): void {
		$this->threads[ $id ]  = new Conversation( $id, 'identity-' . $id, $team, ConversationState::Bot, null );
		$this->messages[ $id ] = array();
	}

	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'unused' );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'unused' );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		$thread = $this->threads[ $id ] ?? null;
		return null !== $thread && $thread->team_id === $team_id ? $thread : null;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		throw new LogicException( 'unused' );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$thread = $this->get( $id, $team_id );
		if ( null === $thread || $thread->version !== $expected ) {
			throw new DomainException( 'stale_thread' );
		}
		$this->messages[ $id ][] = $message;
		$this->threads[ $id ]    = new Conversation( $thread->id, $thread->identity_id, $thread->team_id, $thread->state, $thread->owner_id, $thread->version + 1, $thread->generation, $message->sequence_no );
		return $this->threads[ $id ];
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return $this->messages[ $id ] ?? array();
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Unidad de trabajo sin transacción propia. */
final class Qa3Work implements UnitOfWorkPort {
	public function run( callable $operation ): mixed {
		return $operation();
	}

	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

/** Plantilla `workshop-booking.md` con las reglas de `MarkdownReplies::render`. */
final class Qa3Copy implements ReplyComposer {
	public const MARKERS = array( 'workshop', 'slot', 'seats', 'order', 'expires' );

	/** @param string $text Texto de la plantilla. */
	public function __construct( private string $text ) {}

	public function render( string $template, array $variables = array() ): string {
		if ( 'workshop-booking' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS, true ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		return trim( strtr( $this->text, $values ) );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function qa_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/** @param string $session Sesión. Misma huella que `RedeemCart`. */
function qa_fp( string $session ): string {
	return hash( 'sha256', 'bsc-chat-session|' . $session );
}

/** @param string $sql Consulta escalar. */
function qa_val( string $sql ): ?string {
	global $wpdb;
	$r   = $wpdb->connection->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param string $table Tabla lógica del chat. */
function qa_ct( string $table ): string {
	global $wpdb;
	return '`' . $wpdb->prefix . 'bsc_chat_' . $table . '`';
}

/** Vuelve al registro de ganchos con solo el código real cargado. */
function qa_reset_hooks(): void {
	$GLOBALS['qa3_hooks'] = $GLOBALS['qa3_base_hooks'];
}

/** Matrices observadas por escenario, para comparar el orden directo con el inverso. @var array<string,array<string,array<string,int>>> */
$GLOBALS['qa3_matrix'] = array( 'fwd' => array(), 'rev' => array() );
$GLOBALS['qa3_pass']   = 'fwd';

/**
 * Declara y comprueba la matriz de conteos de un caso.
 *
 * @param string             $case Caso.
 * @param array<string,int>  $expected Esperado: pedidos, inventario, cupo, cobro, trabajo, mensaje.
 * @param array<string,int>  $observed Observado.
 */
function qa_matrix( string $case, array $expected, array $observed ): void {
	$keys = array( 'pedidos', 'inventario', 'cupo', 'cobro', 'trabajo', 'mensaje' );
	foreach ( $keys as $key ) {
		qa_check( isset( $expected[ $key ], $observed[ $key ] ), $case . ': falta la columna ' . $key . '.' );
		qa_check( $expected[ $key ] === $observed[ $key ], $case . ': ' . $key . ' esperado ' . $expected[ $key ] . ', observado ' . $observed[ $key ] . '.' );
	}
	$GLOBALS['qa3_matrix'][ $GLOBALS['qa3_pass'] ][ $case ] = $observed;
}

/** Cobros registrados (llamadas a `payment_complete` con efecto) de uno o varios pedidos. @param list<int> $orders Pedidos. */
function qa_charges( array $orders ): int {
	if ( array() === $orders ) {
		return 0;
	}
	return (int) qa_val( 'SELECT COUNT(*) FROM `' . qa3_t( 'effects' ) . "` WHERE kind='charge' AND ref IN (" . implode( ',', array_map( 'intval', $orders ) ) . ')' );
}

/** @param string $kind Clase de efecto. @param string $ref Referencia. */
function qa_effects( string $kind, string $ref = '' ): int {
	return (int) qa_val( 'SELECT COUNT(*) FROM `' . qa3_t( 'effects' ) . "` WHERE kind='" . addslashes( $kind ) . "'" . ( '' === $ref ? '' : " AND ref='" . addslashes( $ref ) . "'" ) );
}

/** Pila del chat sobre la conexión. @param string $paid_text Plantilla `paid.md`. @param string $track_text Plantilla `tracking.md`. @return array<string,mixed> */
function qa_env( string $paid_text, string $track_text ): array {
	global $wpdb;
	$db     = $wpdb;
	$work   = new UnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new AuditStore( $db, $work );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$queue  = new ReplyQueue( $db, $work );
	$flags  = new ArrayObject( array( 'enabled' => true, 'applied' => array() ) );
	$orders = new WooOrders( $db, $work, static fn(): array => $flags['applied'], static fn(): int => (int) ( $GLOBALS['qa3_awaiting'] ?? 0 ), static function ( array $ids ) use ( $flags ): void {
		$flags['applied'] = array_values( array_diff( $flags['applied'], $ids ) );
	} );
	$paid     = new OnPaid( new WooPaid( $db, $work ), $orders, $store, $work, new MarkdownReplies( array( 'messages/es_CO/paid.md' => array( 'text' => $paid_text ) ) ), static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => $flags['enabled'], qa3_uuid( ... ) );
	$tracking = new Tracking( $db, $work );
	$track    = new OnTracking( $tracking, $store, $work, new MarkdownReplies( array( 'messages/es_CO/tracking.md' => array( 'text' => $track_text ) ) ), $audit, new Qa3Clock(), static fn( Conversation $thread ) => $queue->enqueue_bot( $thread ), static fn(): bool => true, static fn( string $channel ): bool => true, static fn(): int => time() - 3600 );
	return compact( 'db', 'work', 'store', 'queue', 'flags', 'orders', 'paid', 'track', 'tracking' );
}

/**
 * Crea un pedido sintético directamente en las tablas del prefijo.
 *
 * @param array<string,mixed> $o `status`, `method`, `total_cents`, `paid`, `txn`, `items`, `ship`, `meta`.
 * @return int Pedido.
 */
function qa_order( array $o = array() ): int {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			'INSERT INTO `' . qa3_t( 'orders' ) . '` (status, method, currency, total_cents, paid, txn, customer, items) VALUES (%s, %s, %s, %d, %d, %s, %d, %s)',
			(string) ( $o['status'] ?? 'pending' ),
			(string) ( $o['method'] ?? 'wompi' ),
			'COP',
			(int) ( $o['total_cents'] ?? 8000000 ),
			(int) ( $o['paid'] ?? 0 ),
			(string) ( $o['txn'] ?? '' ),
			0,
			json_encode( $o['items'] ?? array() )
		)
	);
	$id    = (int) $wpdb->connection->insert_id;
	$order = new WC_Order( $id );
	$order->update_meta_data( '_qa3_item_uid', qa3_uuid() );
	$order->update_meta_data( '_qa3_shipping', (string) ( $o['ship'] ?? '' ) );
	foreach ( (array) ( $o['meta'] ?? array() ) as $key => $value ) {
		$order->update_meta_data( (string) $key, $value );
	}
	return $id;
}

/**
 * Mundo de compra del chat: hilo con mensaje de la clienta, carrito cotizado con una línea, enlace aplicado y recordatorio.
 *
 * @param array<string,mixed> $env Pila.
 * @param string              $key Clave del escenario (identificadores deterministas).
 * @param array<string,mixed> $opt `human`: el hilo lo tiene una asesora.
 * @return array<string,mixed>
 */
function qa_world( array $env, string $key, array $opt = array() ): array {
	global $wpdb;
	$store    = $env['store'];
	$c        = $wpdb->connection;
	$h        = md5( 'qa03|' . $key );
	$fmt      = static fn( string $s ): string => substr( $s, 0, 8 ) . '-' . substr( $s, 8, 4 ) . '-4' . substr( $s, 13, 3 ) . '-8' . substr( $s, 17, 3 ) . '-' . substr( $s, 20, 12 );
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'qa03-' . $h ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Quiero comprar la última unidad', Delivery::Received ), $thread->version );
	if ( ! empty( $opt['human'] ) ) {
		$store->save( $thread->take( 7 ), $thread->version );
	}
	$cart = $fmt( md5( 'cart|' . $h ) );
	$link = $fmt( md5( 'link|' . $h ) );
	$ok   = $c->query( 'INSERT INTO ' . qa_ct( 'carts' ) . " (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$cart}','{$thread->id}','{$thread->id}',1,'quoted','COP',8000000,UNHEX(SHA2('q',256)),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" );
	qa_check( true === $ok, 'carrito: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . qa_ct( 'lines' ) . " (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$cart}',0,1,NULL,NULL,1,8000000,8000000)" );
	qa_check( true === $ok, 'línea: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . qa_ct( 'links' ) . " (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at,used_at) VALUES ('{$link}','{$thread->id}','{$cart}',1,'checkout',UNHEX(SHA2('{$link}',256)),'applied',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6))" );
	qa_check( true === $ok, 'enlace: ' . $c->error );
	$ok = $c->query( 'INSERT INTO ' . qa_ct( 'jobs' ) . " (id,dedupe_key,thread_id,kind,purpose,ref_id,version,state,due_at,created_at) VALUES ('{$link}',UNHEX(SHA2('job{$cart}',256)),'{$thread->id}','followup','cart_reminder','{$cart}',1,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 HOUR),UTC_TIMESTAMP(6))" );
	qa_check( true === $ok, 'recordatorio: ' . $c->error );
	$lines                   = array( array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1 ) );
	return array(
		'thread'  => $thread->id,
		'cart'    => $cart,
		'link'    => $link,
		'session' => 'sess-' . substr( $h, 0, 12 ),
		'lines'   => $lines,
	);
}

/** Identificadores deterministas de un mundo, para un proceso hijo que no lo crea. @param string $key Clave. @return array<string,mixed> */
function qa_world_ids( string $key ): array {
	$h   = md5( 'qa03|' . $key );
	$fmt = static fn( string $s ): string => substr( $s, 0, 8 ) . '-' . substr( $s, 8, 4 ) . '-4' . substr( $s, 13, 3 ) . '-8' . substr( $s, 17, 3 ) . '-' . substr( $s, 20, 12 );
	return array( 'cart' => $fmt( md5( 'cart|' . $h ) ), 'link' => $fmt( md5( 'link|' . $h ) ), 'session' => 'sess-' . substr( $h, 0, 12 ) );
}

/** @param array<string,mixed> $w Mundo. */
function qa_cart_state( array $w ): string {
	return (string) qa_val( 'SELECT state FROM ' . qa_ct( 'carts' ) . " WHERE id='{$w['cart']}'" );
}

/** @param array<string,mixed> $w Mundo. */
function qa_reminder( array $w ): string {
	return (string) qa_val( 'SELECT state FROM ' . qa_ct( 'jobs' ) . " WHERE ref_id='{$w['cart']}'" );
}

/** @param array<string,mixed> $w Mundo. */
function qa_links( array $w ): int {
	return (int) qa_val( 'SELECT COUNT(*) FROM ' . qa_ct( 'orders' ) . " WHERE cart_id='{$w['cart']}'" );
}

/** @param array<string,mixed> $w Mundo. */
function qa_jobs( array $w ): int {
	return (int) qa_val( 'SELECT COUNT(*) FROM ' . qa_ct( 'jobs' ) . " WHERE thread_id='{$w['thread']}' AND kind='message.send'" );
}

/** @param array<string,mixed> $env Pila. @param array<string,mixed> $w Mundo. @return list<Message> */
function qa_bot( array $env, array $w ): array {
	return array_values( array_filter( $env['store']->messages( $w['thread'], 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** Unidades movidas del inventario del tema (doble). */
function qa_moves(): int {
	return (int) qa_val( 'SELECT COUNT(*) FROM `' . qa3_t( 'alloc' ) . '`' );
}

/** @param int $units Unidades que quedan. Reinicia el inventario del doble. */
function qa_stock_reset( int $units ): void {
	global $wpdb;
	$wpdb->query( 'UPDATE `' . qa3_t( 'stock' ) . '` SET qty=' . $units . ' WHERE product_id=1' );
	$wpdb->query( 'DELETE FROM `' . qa3_t( 'alloc' ) . '`' );
}

/** @return int Unidades que quedan. */
function qa_stock(): int {
	return (int) qa_val( 'SELECT qty FROM `' . qa3_t( 'stock' ) . '` WHERE product_id=1' );
}

/** Inventario del tema, con la regla de SALE04: una reserva por línea de pedido; cancelar o fallar la devuelve una sola vez. */
function qa_stock_hooks(): void {
	global $wpdb;
	$give = static function ( WC_Order $order ) use ( $wpdb ): void {
		$item = (string) ( '' !== (string) $order->get_meta( '_qa3_item_uid' ) ? $order->get_meta( '_qa3_item_uid' ) : $order->item_uid );
		$wpdb->query( 'DELETE FROM `' . qa3_t( 'alloc' ) . "` WHERE item_uid='{$item}'" );
		// Con `QA03_PROBE=double_return` cada cancelación devuelve la unidad aunque ya la haya devuelto.
		if ( 1 === $wpdb->connection->affected_rows || 'double_return' === getenv( 'QA03_PROBE' ) ) {
			$wpdb->query( 'UPDATE `' . qa3_t( 'stock' ) . '` SET qty=qty+1 WHERE product_id=1' );
		}
	};
	add_action(
		'woocommerce_checkout_order_created',
		static function ( WC_Order $order ) use ( $wpdb ): void {
			$item = $order->item_uid;
			$id   = $order->get_id();
			$wpdb->query( 'INSERT IGNORE INTO `' . qa3_t( 'alloc' ) . "` (item_uid,order_id) VALUES ('{$item}',{$id})" );
			if ( 0 === $wpdb->connection->affected_rows ) {
				return;
			}
			// Con `QA03_PROBE=oversell` la guarda de existencias se quita: la prueba debe fallar (prueba de sensibilidad).
			$guard = 'oversell' === getenv( 'QA03_PROBE' ) ? '' : ' AND qty>=1';
			$wpdb->query( 'UPDATE `' . qa3_t( 'stock' ) . '` SET qty=qty-1 WHERE product_id=1' . $guard );
			if ( 0 === $wpdb->connection->affected_rows ) {
				$wpdb->query( 'DELETE FROM `' . qa3_t( 'alloc' ) . "` WHERE item_uid='{$item}'" );
				throw new Exception( 'Sin stock' );
			}
		},
		20
	);
	add_action(
		'woocommerce_order_status_changed',
		static function ( $order_id, $from, $to, WC_Order $order ) use ( $give ): void {
			if ( 'cancelled' === $to ) {
				$give( $order );
			}
		},
		5,
		4
	);
	add_action(
		'woocommerce_checkout_order_exception',
		static function ( WC_Order $order ) use ( $give ): void {
			$give( $order );
		},
		10
	);
}

/**
 * Emula `WC_Checkout::process_checkout`: validación, creación del pedido, guardado y los ganchos del apartado 5.
 *
 * @param int $awaiting Pedido pendiente de pago en la sesión (`order_awaiting_payment`), o cero.
 * @return array{ok:bool,order:?WC_Order,message:string}
 */
function qa_checkout( int $awaiting = 0 ): array {
	$GLOBALS['qa3_awaiting'] = $awaiting;
	$errors                  = new class() {
		/** @var array<string,list<string>> */
		public array $errors = array();

		/** @param string $code Código. @param string $message Mensaje. */
		public function add( string $code, string $message ): void {
			$this->errors[ $code ][] = $message;
		}
	};
	do_action( 'woocommerce_after_checkout_validation', array(), $errors );
	if ( array() !== $errors->errors ) {
		return array( 'ok' => false, 'order' => null, 'message' => 'validation:' . implode( ',', array_keys( $errors->errors ) ) );
	}
	$order = new WC_Order( 0 );
	try {
		do_action( 'woocommerce_checkout_create_order', $order, array() );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
	} catch ( Exception $error ) {
		do_action( 'woocommerce_checkout_order_exception', $order );
		return array( 'ok' => false, 'order' => $order, 'message' => $error->getMessage() );
	}
	return array( 'ok' => true, 'order' => $order, 'message' => '' );
}

/** Cablea el checkout de un comprador: inventario del tema y módulo, como `Module` los conectaría. @param array<string,mixed> $env Pila. @param array<string,mixed> $w Mundo. @return BindOrder */
function qa_wire( array $env, array $w ): BindOrder {
	qa_reset_hooks();
	qa_stock_hooks();
	$cart = new Qa3Lines( $w['session'] );
	$cart->lines = array( array( 'product_id' => 1, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'label' => 'Uno' ) );
	$flags = $env['flags'];
	$flags['applied'] = array( $w['link'] );
	$bind  = new BindOrder( $env['orders'], $cart, static fn(): bool => $flags['enabled'], static fn(): bool => true, qa3_uuid( ... ) );
	$env['orders']->register( $bind );
	return $bind;
}

/** Conecta al chat con los ganchos reales de Wompi y Talleres, como `Module`. @param array<string,mixed> $env Pila. */
function qa_wire_payments( array $env ): void {
	qa_reset_hooks();
	add_action(
		'bsc_wompi_payment_verified',
		static function ( $order_id ) use ( $env ): void {
			$env['paid']->handle( (int) $order_id );
		},
		20,
		1
	);
}

/**
 * Lanza procesos hijos, los sincroniza y recoge una línea de resultado de cada uno.
 *
 * @param string                     $prefix Prefijo.
 * @param list<array<string,mixed>>  $jobs Carga de cada hijo.
 * @return list<string>
 */
function qa_race( string $prefix, array $jobs ): array {
	$procs = array();
	foreach ( $jobs as $payload ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		qa_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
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
			qa_check( false, 'El hijo no quedó listo: ' . $why );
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

/** Evento firmado de Wompi, determinista. @param object $tx Transacción. @param string $secret Secreto. @param string $env Entorno del evento. @return string */
function qa_event( object $tx, string $secret, string $env = 'test', int $timestamp = 1766000000 ): string {
	$checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $timestamp . $secret );
	return (string) json_encode(
		array(
			'event'       => 'transaction.updated',
			'environment' => $env,
			'data'        => array( 'transaction' => $tx ),
			'timestamp'   => $timestamp,
			'signature'   => array(
				'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ),
				'checksum'   => $checksum,
			),
		)
	);
}

/** Transacción de Wompi simulada y registrada en la API doble. @param int $order Pedido. @param string $status Estado. @param int $cents Monto. @param string $id Transacción. */
function qa_tx( int $order, string $status, int $cents, string $id ): object {
	$tx = (object) array(
		'id'              => $id,
		'reference'       => (string) $order,
		'status'          => $status,
		'amount_in_cents' => $cents,
		'currency'        => 'COP',
	);
	Wompi_Portal_Pagos_API::$transactions[ $id ] = $tx;
	return $tx;
}

$GLOBALS['qa3_tx_seq'] = 0;
/** Identificador determinista de transacción. @param string $label Etiqueta. */
function qa_tx_id( string $label ): string {
	return 'qa03-' . $label . '-' . ( ++$GLOBALS['qa3_tx_seq'] );
}

$GLOBALS['qa3_workshop_seq'] = 7000;
/** Taller sintético con un horario futuro. @param int $capacity Cupos. @return int */
function qa_workshop( int $capacity ): int {
	$id = ++$GLOBALS['qa3_workshop_seq'];
	$GLOBALS['qa3_posts'][ $id ] = array(
		'status'   => 'publish',
		'settings' => array(
			'price' => 69900,
			'venue' => 'Sede',
			'image' => 0,
			'slots' => array( 'sat' => array( 'label' => 'Sábado 10 a. m.', 'start' => time() + 432000, 'capacity' => $capacity, 'open' => true ) ),
		),
	);
	return $id;
}

/** Pedido de taller. @param int $wid Taller. @param int $qty Plazas. @param string $thread Hilo ('' sin vínculo). @return int */
function qa_workshop_order( int $wid, int $qty, string $thread = '' ): int {
	$id = qa_order( array( 'total_cents' => $qty * 6291000 ) );
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . qa3_t( 'orders' ) . '` SET items = %s WHERE id = %d', json_encode( array( array( 'item_id' => $id * 10, 'wid' => $wid, 'slot' => 'sat', 'qty' => $qty, 'total' => $qty * 62910 ) ) ), $id ) );
	if ( '' !== $thread ) {
		$order = new WC_Order( $id );
		$order->update_meta_data( '_bsc_chat_thread_id', $thread );
		$order->update_meta_data( '_bsc_chat_team_id', '5' );
	}
	return $id;
}

/** @param int $workshop Taller. Plazas que cuentan para el cupo según Talleres. */
function qa_used( int $workshop ): int {
	return bsc_workshops_counts( $workshop )['sat'] ?? 0;
}

/** @param int $order Pedido. @return array<string,mixed> */
function qa_booking( int $order ): array {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT workshop_id, seats, status, hold_until FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $order . ' ORDER BY id', ARRAY_A );
	return $rows[0] ?? array();
}

/** Pila de Talleres para el aviso de reserva. @param string $text Plantilla. @return array<string,mixed> */
function qa_booking_stack( string $text ): array {
	global $wpdb;
	$threads = new Qa3Threads();
	$sent    = new ArrayObject();
	$books   = new WorkshopCheckout( $wpdb );
	return array(
		'threads' => $threads,
		'sent'    => $sent,
		'confirm' => new OnBookingConfirmed( $books, $threads, new Qa3Work(), new Qa3Copy( $text ), new Qa3Clock(), static fn( Conversation $c ) => $sent->append( $c->id ), static fn(): bool => true ),
	);
}

/** Texto de plantilla del módulo. @param string $name Archivo. */
function qa_template( string $name ): string {
	return (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $name );
}

// ------------------------------------------------------------------ escenarios

/** CASO 1. Dos compradores, misma última unidad, dos procesos: una compra, un rechazo, el perdedor conserva su carrito. */
function qa_last_unit( array $env ): void {
	global $wpdb;
	$round_prefix = $wpdb->prefix;
	for ( $round = 0; $round < 4; ++$round ) {
		$a = qa_world( $env, 'last-a-' . $GLOBALS['qa3_pass'] . $round );
		$b = qa_world( $env, 'last-b-' . $GLOBALS['qa3_pass'] . $round );
		qa_stock_reset( 1 );
		$out  = qa_race( $round_prefix, array( array( 'do' => 'checkout', 'key' => 'last-a-' . $GLOBALS['qa3_pass'] . $round ), array( 'do' => 'checkout', 'key' => 'last-b-' . $GLOBALS['qa3_pass'] . $round ) ) );
		$oks  = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT ok ' ) ) );
		$fail = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT fail ' ) ) );
		qa_check( 1 === count( $oks ) && 1 === count( $fail ), 'Última unidad, ronda ' . $round . ': una compra y un rechazo: ' . implode( ' | ', $out ) );
		$states = array( qa_cart_state( $a ), qa_cart_state( $b ) );
		sort( $states );
		qa_check( array( 'ordered', 'quoted' ) === $states, 'Un carrito ordenado y el otro liberado: ' . implode( ',', $states ) );
		$loser = 'ordered' === qa_cart_state( $a ) ? $b : $a;
		qa_check( 'pending' === qa_reminder( $loser ) && '' === (string) qa_val( 'SELECT HEX(session_key) FROM ' . qa_ct( 'carts' ) . " WHERE id='{$loser['cart']}'" ), 'El perdedor conserva su carrito, sin dueño, y sus recordatorios.' );
		qa_matrix(
			'1 última unidad ronda ' . $round,
			array( 'pedidos' => 1, 'inventario' => 1, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ),
			array( 'pedidos' => qa_links( $a ) + qa_links( $b ), 'inventario' => qa_moves(), 'cupo' => 0, 'cobro' => qa_effects( 'charge' ) - ( $GLOBALS['qa3_charge_base'] ?? 0 ), 'trabajo' => qa_jobs( $a ) + qa_jobs( $b ), 'mensaje' => count( qa_bot( $env, $a ) ) + count( qa_bot( $env, $b ) ) )
		);
		qa_check( 0 === qa_stock(), 'Inventario en cero, nunca negativo.' );
	}
}

/** CASO 2. Intento cancelado: la unidad vuelve y otra compradora puede comprarla; sin bloqueo permanente. */
function qa_cancelled( array $env ): void {
	$a = qa_world( $env, 'cancel-a-' . $GLOBALS['qa3_pass'] );
	$b = qa_world( $env, 'cancel-b-' . $GLOBALS['qa3_pass'] );
	qa_stock_reset( 1 );
	qa_wire( $env, $a );
	$first = qa_checkout();
	qa_check( $first['ok'], 'La primera compra la última unidad: ' . $first['message'] );
	qa_check( 0 === qa_stock() && 'ordered' === qa_cart_state( $a ), 'Unidad tomada y carrito ordenado.' );
	// La segunda comprueba que, mientras el pedido de la primera siga vivo, no hay unidad.
	qa_wire( $env, $b );
	$second = qa_checkout();
	qa_check( ! $second['ok'] && 'quoted' === qa_cart_state( $b ), 'Mientras tanto la segunda no compra y su carrito queda intacto: ' . $second['message'] );
	// La primera cancela: la unidad vuelve una sola vez.
	$first['order']->update_status( 'cancelled', 'Cancelado por la clienta' );
	qa_check( 1 === qa_stock() && 0 === qa_moves(), 'Cancelar devuelve la unidad exactamente una vez.' );
	$first['order']->update_status( 'cancelled' );
	qa_check( 1 === qa_stock(), 'Cancelar dos veces no devuelve dos unidades.' );
	// La segunda reintenta y compra: no quedó ningún bloqueo permanente.
	qa_wire( $env, $b );
	$third = qa_checkout();
	qa_check( $third['ok'] && 0 === qa_stock() && 'ordered' === qa_cart_state( $b ), 'La segunda compra después de la cancelación: ' . $third['message'] );
	qa_matrix(
		'2 intento cancelado',
		array( 'pedidos' => 1, 'inventario' => 1, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ),
		array( 'pedidos' => qa_links( $a ) + qa_links( $b ), 'inventario' => qa_moves(), 'cupo' => 0, 'cobro' => qa_charges( array( $first['order']->get_id(), $third['order']->get_id() ) ), 'trabajo' => qa_jobs( $a ) + qa_jobs( $b ), 'mensaje' => count( qa_bot( $env, $a ) ) + count( qa_bot( $env, $b ) ) )
	);
	qa_reset_hooks();
}

/** CASO 3. Último cupo del taller, dos procesos: una reserva y una negativa; las filas coinciden con el cupo. */
function qa_last_seat( array $env ): void {
	global $wpdb;
	for ( $round = 0; $round < 4; ++$round ) {
		$w = qa_workshop( 1 );
		$a = qa_workshop_order( $w, 1 );
		$b = qa_workshop_order( $w, 1 );
		$out = qa_race( $wpdb->prefix, array( array( 'do' => 'seat', 'order' => $a, 'workshop' => $w, 'settings' => $GLOBALS['qa3_posts'][ $w ]['settings'] ), array( 'do' => 'seat', 'order' => $b, 'workshop' => $w, 'settings' => $GLOBALS['qa3_posts'][ $w ]['settings'] ) ) );
		sort( $out );
		qa_check( array( 'RESULT bsc_workshop_full', 'RESULT ok' ) === $out, 'Último cupo, ronda ' . $round . ': una reserva y una negativa: ' . implode( ' | ', $out ) );
		qa_check( 1 === qa_used( $w ), 'El cupo cuenta una sola plaza.' );
		$rows = (int) qa_val( 'SELECT COUNT(*) FROM `' . bsc_workshops_table() . '` WHERE workshop_id=' . $w . " AND status='pending'" );
		qa_matrix(
			'3 último cupo ronda ' . $round,
			array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 1, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ),
			array( 'pedidos' => $rows, 'inventario' => 0, 'cupo' => qa_used( $w ), 'cobro' => qa_charges( array( $a, $b ) ), 'trabajo' => 0, 'mensaje' => 0 )
		);
	}
}

/** Mundo de canje con enlace real en MySQL. @param string $key Clave. @param int $expires_in Segundos hasta caducar (negativo: ya caducó). @return array{cart:string,link:string,token:string} */
function qa_redeem_world( string $key, int $expires_in = 900 ): array {
	global $wpdb;
	$c     = $wpdb->connection;
	$h     = md5( 'qa03-redeem|' . $key );
	$fmt   = static fn( string $s ): string => substr( $s, 0, 8 ) . '-' . substr( $s, 8, 4 ) . '-4' . substr( $s, 13, 3 ) . '-8' . substr( $s, 17, 3 ) . '-' . substr( $s, 20, 12 );
	$cart  = $fmt( md5( 'c|' . $h ) );
	$link  = $fmt( md5( 'l|' . $h ) );
	$thr   = $fmt( md5( 't|' . $h ) );
	$token = hash( 'sha256', 'token|' . $h );
	$exp   = gmdate( 'Y-m-d H:i:s.u', time() + $expires_in );
	qa_check( true === $c->query( 'INSERT INTO ' . qa_ct( 'carts' ) . " (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$cart}','{$thr}','{$thr}',1,'quoted','COP',45000,UNHEX(SHA2('q',256)),'{$exp}',UTC_TIMESTAMP(6))" ), 'carrito: ' . $c->error );
	qa_check( true === $c->query( 'INSERT INTO ' . qa_ct( 'lines' ) . " (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) VALUES ('{$cart}',0,1,NULL,NULL,2,10000,20000),('{$cart}',1,2,NULL,NULL,1,25000,25000)" ), 'líneas: ' . $c->error );
	qa_check( true === $c->query( 'INSERT INTO ' . qa_ct( 'links' ) . " (id,thread_id,cart_id,cart_version,purpose,token_digest,state,expires_at) VALUES ('{$link}','{$thr}','{$cart}',1,'checkout',UNHEX(SHA2('{$token}',256)),'shared','{$exp}')" ), 'enlace: ' . $c->error );
	return array( 'cart' => $cart, 'link' => $link, 'token' => $token );
}

/** Canje con el registro real en MySQL. @return array{0:RedeemCart,1:Qa3Store,2:Qa3Clock} */
function qa_redeemer(): array {
	global $wpdb;
	$store = new Qa3Store();
	$clock = new Qa3Clock();
	$links = new RedeemLinks( $wpdb, new UnitOfWork( $wpdb ), static fn( int $p, ?int $v, ?string $k ): array => array( 'label' => 'Producto ' . $p, 'url' => 'https://example.test/p/' . $p ) );
	return array( new RedeemCart( $links, $store, new Qa3Catalog(), $clock ), $store, $clock );
}

/** CASO 4. Enlace caducado: respuesta genérica, nada escrito, el carrito previo sigue igual. */
function qa_expired_link(): void {
	list( $redeem, $store, $clock ) = qa_redeemer();
	$live    = qa_redeem_world( 'exp-live-' . $GLOBALS['qa3_pass'] );
	$dead    = qa_redeem_world( 'exp-dead-' . $GLOBALS['qa3_pass'], -60 );
	$store->carts['A'] = array( 2 => 1 );
	$seen              = $redeem->preview( $live['token'] );
	qa_check( in_array( $seen->status, array( Redemption::REVIEW, Redemption::CHOOSE ), true ), 'El enlace vigente se puede revisar: ' . $seen->status );
	$unknown = $redeem->apply( bin2hex( random_bytes( 32 ) ), 'x', '' );
	$expired = $redeem->apply( $dead['token'], 'x', '' );
	qa_check( Redemption::UNAVAILABLE === $expired->status && $expired == $unknown, 'Caducado: misma respuesta genérica que un enlace desconocido.' );
	qa_check( Redemption::UNAVAILABLE === $redeem->preview( $dead['token'] )->status, 'La vista previa de un enlace caducado tampoco lo revela.' );
	qa_check( 0 === $store->adds && array( 2 => 1 ) === $store->carts['A'] && array() === ( $store->marks['A'] ?? array() ), 'El carrito previo no cambió.' );
	qa_check( 'shared' === qa_val( 'SELECT state FROM ' . qa_ct( 'links' ) . " WHERE id='{$dead['link']}'" ) && '0' === qa_val( 'SELECT COUNT(*) FROM ' . qa_ct( 'redeem' ) . " WHERE link_id='{$dead['link']}'" ), 'Sin reclamo ni cambio de estado en el enlace caducado.' );
	// Un enlace que caduca entre la vista y el envío: el reloj avanza 20 minutos.
	$clock->time = $clock->time->modify( '+20 minutes' );
	qa_check( Redemption::UNAVAILABLE === $redeem->apply( $live['token'], $seen->fingerprint, 'merge' )->status && 0 === $store->adds, 'Caduca entre la vista y el envío: no se aplica.' );
	qa_matrix( '4 enlace caducado', array( 'pedidos' => 0, 'inventario' => 0, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ), array( 'pedidos' => qa_links( array( 'cart' => $dead['cart'] ) ), 'inventario' => $store->adds, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ) );
}

/** CASO 5. Carrito previo: se pregunta, se conserva con «keep», se combina con «merge»; otra sesión no puede reutilizar el enlace. */
function qa_previous_cart(): void {
	list( $redeem, $store ) = qa_redeemer();
	$w                  = qa_redeem_world( 'prev-' . $GLOBALS['qa3_pass'] );
	$store->carts['A']  = array( 1 => 2 );
	$review             = $redeem->preview( $w['token'] );
	qa_check( array( array( 'label' => 'Producto 1', 'quantity' => 2 ) ) === $review->existing, 'El carrito previo se muestra aparte.' );
	$ask = $redeem->apply( $w['token'], $review->fingerprint, '' );
	qa_check( Redemption::CHOOSE === $ask->status && 0 === $store->adds && 'shared' === qa_val( 'SELECT state FROM ' . qa_ct( 'links' ) . " WHERE id='{$w['link']}'" ), 'Sin elegir no se toca el carrito ni se consume el enlace.' );
	$kept = $redeem->apply( $w['token'], $review->fingerprint, 'keep' );
	qa_check( Redemption::KEPT === $kept->status && array( 1 => 2 ) === $store->carts['A'] && 'shared' === qa_val( 'SELECT state FROM ' . qa_ct( 'links' ) . " WHERE id='{$w['link']}'" ), 'Conservar deja el carrito y el enlace intactos.' );
	$merged = $redeem->apply( $w['token'], $review->fingerprint, 'merge' );
	qa_check( Redemption::APPLIED === $merged->status && 4 === $store->carts['A'][1] && 1 === $store->carts['A'][2], 'Combinar suma las líneas.' );
	qa_check( 'applied' === qa_val( 'SELECT state FROM ' . qa_ct( 'links' ) . " WHERE id='{$w['link']}'" ), 'El enlace queda aplicado.' );
	$adds = $store->adds;
	qa_check( Redemption::APPLIED === $redeem->apply( $w['token'], $review->fingerprint, 'merge' )->status && $adds === $store->adds && 4 === $store->carts['A'][1], 'Doble clic de la misma sesión: sin duplicar.' );
	$store->session = 'B';
	$other          = $redeem->apply( $w['token'], $review->fingerprint, '' );
	qa_check( Redemption::UNAVAILABLE === $other->status && ! isset( $store->carts['B'] ), 'Otra sesión no reutiliza un enlace ya aplicado y su carrito queda vacío.' );
	qa_matrix( '5 carrito previo', array( 'pedidos' => 0, 'inventario' => 0, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ), array( 'pedidos' => qa_links( array( 'cart' => $w['cart'] ) ), 'inventario' => 0, 'cupo' => 0, 'cobro' => 0, 'trabajo' => 0, 'mensaje' => 0 ) );
}

/** Pedido de tienda pagado por Wompi con vínculo al chat (marcas y fila). @param array<string,mixed> $env Pila. @param array<string,mixed> $w Mundo. @return int */
function qa_shop_order( array $env, array $w ): int {
	$id    = qa_order( array( 'status' => 'pending', 'total_cents' => 8000000, 'ship' => 'flat_rate' ) );
	$order = new WC_Order( $id );
	$link  = new OrderLink( $w['cart'], 1, $w['thread'], $w['link'], qa_fp( $w['session'] ), $w['lines'], 'att-' . $id );
	$env['orders']->stamp( $order, $link );
	qa_check( OrderStore::WON === $env['orders']->reserve( $link ), 'reservar el vínculo' );
	qa_check( OrderStore::BOUND === $env['orders']->bind( $link, $id, qa3_uuid() ), 'vincular el pedido' );
	return $id;
}

/** Secreto del evento de prueba. */
function qa_secret(): string {
	return (string) Wompi_Portal_Pagos_Main::$settings['test_event_secret_key'];
}

/** CASO 6. Pago firmado de prueba (tienda): firma válida, repetida, inválida, alterada, de otro entorno, con monto distinto y con la API caída. */
function qa_signed_payment( array $env ): void {
	$w = qa_world( $env, 'pay-' . $GLOBALS['qa3_pass'] );
	qa_stock_reset( 1 );
	qa_wire_payments( $env );
	$order = qa_shop_order( $env, $w );
	$calls = Wompi_Portal_Pagos_API::$calls;
	$tx    = qa_tx( $order, 'APPROVED', 8000000, qa_tx_id( 'ok' ) );
	// Firma inválida: 400, la API ni se consulta y el pedido sigue sin pagar.
	$bad = json_decode( qa_event( $tx, qa_secret() ) );
	$bad->signature->checksum = str_repeat( '0', 64 );
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', (string) json_encode( $bad ) ), 'Firma inválida: 400.' );
	qa_check( $calls === Wompi_Portal_Pagos_API::$calls && 'pending' === ( new WC_Order( $order ) )->get_status() && 0 === qa_charges( array( $order ) ), 'Firma inválida: sin consulta, sin cobro, pedido pendiente.' );
	// Cuerpo alterado después de firmar.
	$tampered = json_decode( qa_event( $tx, qa_secret() ) );
	$tampered->data->transaction->amount_in_cents = 100;
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', (string) json_encode( $tampered ) ) && 0 === qa_charges( array( $order ) ), 'Monto alterado tras firmar: 400, sin cobro.' );
	// Firmado con otro secreto y firmado para otro entorno.
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, 'otro-secreto' ) ), 'Otro secreto: 400.' );
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret(), 'prod' ) ), 'Otro entorno: 400.' );
	qa_check( 400 === bsc_wompi_process_webhook( 'GET', qa_event( $tx, qa_secret() ) ), 'Otro verbo: 400.' );
	qa_check( 0 === qa_charges( array( $order ) ) && 0 === qa_jobs( $w ) && 0 === count( qa_bot( $env, $w ) ), 'Nada de lo anterior produjo cobro, trabajo ni mensaje.' );
	// La API de Wompi no responde: 503 y se agenda el reintento, sin pago registrado.
	Wompi_Portal_Pagos_API::$down = true;
	qa_check( 503 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ) && 0 === qa_charges( array( $order ) ), 'API caída: 503 sin cobro.' );
	Wompi_Portal_Pagos_API::$down = false;
	$ghost = (object) array( 'id' => qa_tx_id( 'ghost' ), 'reference' => (string) $order, 'status' => 'APPROVED', 'amount_in_cents' => 8000000, 'currency' => 'COP' );
	qa_check( 503 === bsc_wompi_process_webhook( 'POST', qa_event( $ghost, qa_secret() ) ) && 0 === qa_charges( array( $order ) ) && qa_effects( 'scheduled' ) >= 1, 'Transacción que la API no conoce: 503, reintento agendado y sin cobro.' );
	// Un monto aprobado distinto del pedido, aunque la firma sea válida, no se acepta.
	$short = qa_tx( $order, 'APPROVED', 100, qa_tx_id( 'short' ) );
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', qa_event( $short, qa_secret() ) ) && 0 === qa_charges( array( $order ) ), 'Monto distinto del pedido: 400 sin cobro.' );
	// Firma válida: el pago se concilia y el chat avisa una sola vez.
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Firma válida: 200.' );
	$paid = new WC_Order( $order );
	qa_check( 'processing' === $paid->get_status() && $tx->id === $paid->get_transaction_id() && $tx->id === $paid->get_meta( '_bsc_wompi_approved_id' ), 'Pedido pagado con la transacción aprobada.' );
	qa_check( 1 === count( qa_bot( $env, $w ) ) && 1 === qa_jobs( $w ) && 'ordered' === qa_cart_state( $w ), 'Un mensaje, un trabajo y el carrito ordenado.' );
	// El mismo evento otra vez, y varias: sin cobro, trabajo ni mensaje nuevos.
	for ( $i = 0; $i < 3; ++$i ) {
		qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Repetición ' . $i . ': 200.' );
	}
	qa_check( 1 === qa_charges( array( $order ) ) && 1 === qa_jobs( $w ) && 1 === count( qa_bot( $env, $w ) ), 'Repetir el evento no cobra, ni encola, ni avisa otra vez.' );
	// Una segunda transacción aprobada distinta va a revisión y no crea otro aviso.
	$other = qa_tx( $order, 'APPROVED', 8000000, qa_tx_id( 'twice' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $other, qa_secret() ) ), 'Segunda aprobación: 200 y a revisión.' );
	qa_check( 'multiple_approved_transactions' === ( new WC_Order( $order ) )->get_meta( '_bsc_payment_review_required' ) && 1 === qa_charges( array( $order ) ) && 1 === count( qa_bot( $env, $w ) ), 'Segunda aprobación: revisión, un solo cobro, un solo mensaje.' );
	$reasons = $GLOBALS['qa3_log'];
	qa_check( in_array( 'invalid_signature', $reasons, true ) && in_array( 'environment_mismatch', $reasons, true ) && in_array( 'api_unavailable', $reasons, true ) && in_array( 'webhook_processing_failed', $reasons, true ) && in_array( 'transaction_mismatch', $reasons, true ), 'El registro técnico distingue firma, entorno, API y monto.' );
	qa_matrix( '6 pago firmado (tienda)', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 0, 'cobro' => 1, 'trabajo' => 1, 'mensaje' => 1 ), array( 'pedidos' => qa_links( $w ), 'inventario' => 0, 'cupo' => 0, 'cobro' => qa_charges( array( $order ) ), 'trabajo' => qa_jobs( $w ), 'mensaje' => count( qa_bot( $env, $w ) ) ) );
	qa_reset_hooks();
}

/** CASO 7. Pago firmado de un taller: cupo pendiente, pago firmado, reserva confirmada y un solo aviso; el aviso repetido no duplica. */
function qa_workshop_paid( array $env ): void {
	global $wpdb;
	$w       = qa_workshop( 2 );
	$booking = qa_booking_stack( qa_template( 'workshop-booking.md' ) );
	$thread  = 'th-' . $w;
	$booking['threads']->seed( $thread, 5 );
	$order = qa_workshop_order( $w, 1, $thread );
	qa_reset_hooks();
	qa_check( true === bsc_workshops_sync_order( $order, 'checkout' ), 'Reserva pendiente al pagar.' );
	qa_check( 'pending' === qa_booking( $order )['status'] && 1 === qa_used( $w ), 'Una plaza apartada con vencimiento.' );
	$tx = qa_tx( $order, 'APPROVED', 6291000, qa_tx_id( 'taller' ) );
	// Los ganchos reales de Talleres (cargados con `orders.php`) escuchan los eventos del pedido, como en el sitio.
	$bad = json_decode( qa_event( $tx, qa_secret() ) );
	$bad->signature->checksum = str_repeat( 'a', 64 );
	qa_check( 400 === bsc_wompi_process_webhook( 'POST', (string) json_encode( $bad ) ) && 'pending' === qa_booking( $order )['status'], 'Firma inválida: la reserva sigue pendiente.' );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Firma válida: 200.' );
	qa_check( 'confirmed' === qa_booking( $order )['status'] && 1 === qa_used( $w ) && 1 === qa_charges( array( $order ) ), 'Reserva confirmada, una plaza y un cobro.' );
	qa_check( OnBookingConfirmed::SENT === $booking['confirm']->handle( $order ) && 1 === count( $booking['sent'] ), 'Un aviso de reserva para la clienta.' );
	foreach ( array( 1, 2 ) as $i ) {
		qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Repetición ' . $i . ': 200.' );
	}
	qa_check( OnBookingConfirmed::DUPLICATE === $booking['confirm']->handle( $order ) && 1 === count( $booking['sent'] ) && 1 === qa_charges( array( $order ) ) && 1 === qa_used( $w ), 'Repetir no cobra, no avisa y no ocupa otra plaza.' );
	qa_matrix( '7 pago firmado (taller)', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 1, 'cobro' => 1, 'trabajo' => 0, 'mensaje' => 1 ), array( 'pedidos' => (int) qa_val( 'SELECT COUNT(*) FROM `' . bsc_workshops_table() . '` WHERE order_id=' . $order . " AND status='confirmed'" ), 'inventario' => 0, 'cupo' => qa_used( $w ), 'cobro' => qa_charges( array( $order ) ), 'trabajo' => 0, 'mensaje' => count( $booking['sent'] ) ) );
	qa_reset_hooks();
}

/** CASO 8. Pago tardío de un taller: la plaza liberada la tomó otra persona; el pago tardío no sobrevende y queda para revisión. */
function qa_late_payment( array $env ): void {
	$w      = qa_workshop( 1 );
	$book   = qa_booking_stack( qa_template( 'workshop-booking.md' ) );
	$thread = 'th-late-' . $w;
	$book['threads']->seed( $thread, 5 );
	$first = qa_workshop_order( $w, 1, $thread );
	qa_reset_hooks();
	qa_check( true === bsc_workshops_sync_order( $first, 'checkout' ), 'La primera aparta el último cupo.' );
	// El apartado vence y Talleres libera la plaza.
	global $wpdb;
	$wpdb->query( 'UPDATE `' . bsc_workshops_table() . '` SET hold_until = ' . ( time() - 30 ) . ' WHERE order_id = ' . $first );
	qa_check( true === bsc_workshops_sync_order( $first, 'expire' ) && 0 === qa_used( $w ), 'El apartado vence y se libera.' );
	( new WC_Order( $first ) )->update_status( 'cancelled' );
	// Otra persona toma la plaza y la paga con una firma válida.
	$second = qa_workshop_order( $w, 1 );
	qa_check( true === bsc_workshops_sync_order( $second, 'checkout' ), 'Otra persona toma la plaza.' );
	$tx2 = qa_tx( $second, 'APPROVED', 6291000, qa_tx_id( 'segunda' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx2, qa_secret() ) ) && 'confirmed' === qa_booking( $second )['status'], 'La segunda paga y queda confirmada.' );
	// El pago de la primera llega tarde (el pedido estaba cancelado).
	$tx1 = qa_tx( $first, 'APPROVED', 6291000, qa_tx_id( 'tarde' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx1, qa_secret() ) ), 'El pago tardío se concilia (el cobro existe).' );
	qa_check( 1 === qa_used( $w ), 'Sin sobreventa: una sola plaza vigente.' );
	qa_check( 'cancelled' === qa_booking( $first )['status'], 'La reserva de la primera sigue cancelada.' );
	qa_check( 1 === qa_charges( array( $first ) ) && 1 === qa_charges( array( $second ) ), 'Hay dos cobros reales y solo una plaza: queda para revisión humana.' );
	qa_check( OnBookingConfirmed::LATE === $book['confirm']->handle( $first ), 'El módulo reconoce el pago tardío.' );
	qa_check( 0 === count( $book['sent'] ), 'Nada de confirmación para la clienta del pago tardío.' );
	$notes = (int) qa_val( 'SELECT COUNT(*) FROM `' . qa3_t( 'notes' ) . '` WHERE order_id=' . $first . " AND note LIKE '%revisi%'" );
	qa_check( $notes >= 1, 'El pedido quedó con una nota de revisión para la asesora.' );
	qa_check( OnBookingConfirmed::DUPLICATE === $book['confirm']->handle( $first ) && 0 === count( $book['sent'] ), 'Repetir no repite la escalada ni envía nada.' );
	qa_matrix( '8 pago tardío (taller)', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 1, 'cobro' => 2, 'trabajo' => 0, 'mensaje' => 0 ), array( 'pedidos' => (int) qa_val( 'SELECT COUNT(*) FROM `' . bsc_workshops_table() . '` WHERE workshop_id=' . $w . " AND status='confirmed'" ), 'inventario' => 0, 'cupo' => qa_used( $w ), 'cobro' => qa_charges( array( $first, $second ) ), 'trabajo' => 0, 'mensaje' => count( $book['sent'] ) ) );
	qa_reset_hooks();
}

/** CASO 9. Pago tardío de la tienda: el pedido se canceló, el vínculo se deshizo y luego llega una aprobación firmada. */
function qa_late_shop( array $env ): void {
	$w = qa_world( $env, 'late-shop-' . $GLOBALS['qa3_pass'] );
	qa_stock_reset( 1 );
	$bind = qa_wire( $env, $w );
	$res  = qa_checkout();
	qa_check( $res['ok'], 'La compra se hace: ' . $res['message'] );
	$order = $res['order']->get_id();
	$res['order']->update_status( 'cancelled', 'Cancelado antes de pagar' );
	qa_check( 1 === qa_stock() && 'quoted' === qa_cart_state( $w ) && 0 === qa_links( $w ), 'Cancelar libera la unidad y el vínculo.' );
	$db = $GLOBALS['wpdb'];
	$db->query( $db->prepare( 'UPDATE `' . qa3_t( 'orders' ) . '` SET total_cents = %d, method = %s WHERE id = %d', 8000000, 'wompi', $order ) );
	qa_wire_payments( $env );
	$tx = qa_tx( $order, 'APPROVED', 8000000, qa_tx_id( 'late-shop' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'La aprobación firmada tardía se concilia.' );
	qa_check( 'processing' === ( new WC_Order( $order ) )->get_status() && 1 === qa_charges( array( $order ) ), 'El pedido queda pagado: un cobro.' );
	qa_check( 1 === qa_links( $w ) && 1 === count( qa_bot( $env, $w ) ) && 1 === qa_jobs( $w ), 'El chat reconstruye el vínculo y avisa una sola vez.' );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ) && 1 === count( qa_bot( $env, $w ) ) && 1 === qa_charges( array( $order ) ), 'Repetir el evento no duplica.' );
	// El inventario del tema (doble) no se vuelve a tocar por el chat: la unidad devuelta sigue libre.
	qa_matrix( '9 pago tardío (tienda)', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 0, 'cobro' => 1, 'trabajo' => 1, 'mensaje' => 1 ), array( 'pedidos' => qa_links( $w ), 'inventario' => qa_moves(), 'cupo' => 0, 'cobro' => qa_charges( array( $order ) ), 'trabajo' => qa_jobs( $w ), 'mensaje' => count( qa_bot( $env, $w ) ) ) );
	qa_reset_hooks();
	unset( $bind );
}

/** CASO 10. Devolución parcial de un taller: la plaza devuelta vuelve al cupo, la reserva sigue confirmada y no hay otro cobro. */
function qa_partial_refund( array $env ): void {
	global $wpdb;
	$w       = qa_workshop( 3 );
	$order   = qa_workshop_order( $w, 2 );
	qa_reset_hooks();
	qa_check( true === bsc_workshops_sync_order( $order, 'checkout' ) && 2 === qa_used( $w ), 'Dos plazas apartadas.' );
	$tx = qa_tx( $order, 'APPROVED', 12582000, qa_tx_id( 'refund' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Pago firmado.' );
	qa_check( 'confirmed' === qa_booking( $order )['status'] && 2 === (int) qa_booking( $order )['seats'] && 2 === qa_used( $w ), 'Reserva confirmada con dos plazas.' );
	$waiting = qa_effects( 'waiting' );
	// Devolución parcial: una de las dos plazas.
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . qa3_t( 'refunds' ) . '` (order_id, item_id, qty, amount) VALUES (%d, %d, 1, 62910)', $order, $order * 10 ) );
	do_action( 'woocommerce_order_refunded', $order, 1 );
	$booking = qa_booking( $order );
	qa_check( 'confirmed' === $booking['status'] && 1 === (int) $booking['seats'] && 1 === qa_used( $w ), 'Tras la devolución parcial: confirmada, una plaza, el cupo recupera una.' );
	qa_check( qa_effects( 'waiting' ) === $waiting + 1, 'La plaza liberada avisa a la lista de espera una vez.' );
	do_action( 'woocommerce_order_refunded', $order, 1 );
	qa_check( 1 === qa_used( $w ) && 1 === qa_charges( array( $order ) ) && qa_effects( 'waiting' ) === $waiting + 1, 'Repetir la devolución no libera otra plaza ni cobra de nuevo.' );
	qa_matrix( '10 devolución parcial (taller)', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 1, 'cobro' => 1, 'trabajo' => 0, 'mensaje' => 0 ), array( 'pedidos' => (int) qa_val( 'SELECT COUNT(*) FROM `' . bsc_workshops_table() . '` WHERE order_id=' . $order . " AND status='confirmed'" ), 'inventario' => 0, 'cupo' => qa_used( $w ), 'cobro' => qa_charges( array( $order ) ), 'trabajo' => 0, 'mensaje' => 0 ) );
	qa_reset_hooks();
}

/** CASO 11. Conflicto de pago: la asesora que tiene el hilo lo conserva; la revisión no escribe al cliente ni toca el carrito. */
function qa_conflict( array $env ): void {
	$w = qa_world( $env, 'conflict-' . $GLOBALS['qa3_pass'], array( 'human' => true ) );
	qa_stock_reset( 1 );
	qa_wire_payments( $env );
	$order = qa_shop_order( $env, $w );
	$thread = $env['store']->get( $w['thread'], 1 );
	qa_check( null !== $thread && 7 === $thread->owner_id && ConversationState::Human === $thread->state, 'El hilo lo tiene la asesora 7.' );
	// El pedido dice otra versión de la cotización: revisión.
	( new WC_Order( $order ) )->update_meta_data( '_bsc_chat_cart_version', '2' );
	$tx = qa_tx( $order, 'APPROVED', 8000000, qa_tx_id( 'conflict' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'El pago se concilia.' );
	$after = $env['store']->get( $w['thread'], 1 );
	qa_check( null !== $after && 7 === $after->owner_id && ConversationState::Human === $after->state, 'La alerta de conflicto conserva a la responsable.' );
	qa_check( 0 === count( qa_bot( $env, $w ) ) && 0 === qa_jobs( $w ) && 'ordered' === qa_cart_state( $w ), 'Sin mensaje al cliente, sin trabajo y el carrito ordenado.' );
	qa_check( '1' === qa_val( 'SELECT requires_review FROM ' . qa_ct( 'orders' ) . " WHERE order_id={$order}" ), 'La fila queda marcada para revisión.' );
	qa_matrix( '11 conflicto de pago', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 0, 'cobro' => 1, 'trabajo' => 0, 'mensaje' => 0 ), array( 'pedidos' => qa_links( $w ), 'inventario' => 0, 'cupo' => 0, 'cobro' => qa_charges( array( $order ) ), 'trabajo' => qa_jobs( $w ), 'mensaje' => count( qa_bot( $env, $w ) ) ) );
	qa_reset_hooks();
}

/** CASO 12. Guía: una guía de ensayo no es real y no avisa; una guía autorizada avisa una vez; la corrección se distingue. */
function qa_guide( array $env ): void {
	$w = qa_world( $env, 'guide-' . $GLOBALS['qa3_pass'] );
	qa_wire_payments( $env );
	$order = qa_shop_order( $env, $w );
	$tx    = qa_tx( $order, 'APPROVED', 8000000, qa_tx_id( 'guia' ) );
	qa_check( 200 === bsc_wompi_process_webhook( 'POST', qa_event( $tx, qa_secret() ) ), 'Pago firmado.' );
	qa_check( 1 === count( qa_bot( $env, $w ) ), 'Un aviso de pago antes de la guía.' );
	$before = Wompi_Portal_Pagos_API::$calls;
	// La transportadora de ensayo: determinista, nunca real, y su enlace no pasa por una transportadora autorizada.
	$gw   = new CarrierSandbox();
	$ship = array( 'order_id' => $order, 'city_code' => '11001', 'recipient_name' => 'Clienta Sintetica', 'phone' => '3000000000', 'address' => 'Calle 1 # 2-3', 'declared_value' => 80000, 'weight_grams' => 500, 'pieces' => 1, 'cod_amount' => 0 );
	$one  = $gw->issue( 'QA03-guia-' . $order, $ship );
	$two  = $gw->issue( 'QA03-guia-' . $order, $ship );
	qa_check( false === $gw->live() && CarrierGateway::ISSUED === $one['status'] && $one['guide'] === $two['guide'], 'La guía de ensayo no es real y repetir la clave devuelve la misma.' );
	qa_check( null === OnTracking::carrier( $one['link'] ), 'El enlace de ensayo no es una transportadora autorizada: no avisa a la clienta.' );
	$o = new WC_Order( $order );
	$o->update_meta_data( '_bsc_tracking_code', $one['guide'] );
	$o->update_meta_data( '_bsc_tracking_link', $one['link'] );
	$o->update_meta_data( '_bsc_tracking_saved_at', (string) time() );
	qa_check( OnTracking::INVALID === $env['track']->handle( $order ) && 1 === count( qa_bot( $env, $w ) ), 'La guía de ensayo no genera mensaje.' );
	// Una guía de una transportadora autorizada, guardada por Pedidos BSC.
	$o->update_meta_data( '_bsc_tracking_code', '123456789012' );
	$o->update_meta_data( '_bsc_tracking_link', 'https://www.servientrega.com/rastreo?guia=123456789012' );
	$o->update_meta_data( '_bsc_tracking_saved_at', (string) time() );
	qa_check( OnTracking::SENT === $env['track']->handle( $order ), 'La guía autorizada avisa.' );
	$bot = qa_bot( $env, $w );
	qa_check( 2 === count( $bot ) && str_contains( $bot[1]->body, '123456789012' ) && Delivery::Pending === $bot[1]->delivery, 'Segundo mensaje: la guía, pendiente de entrega.' );
	qa_check( 0 === preg_match( '/(entregad|lleg[aó]|hoy|mañana)/iu', $bot[1]->body ), 'La guía no declara entrega ni promete fecha.' );
	foreach ( array( 0, 1, 2 ) as $i ) {
		qa_check( OnTracking::DUPLICATE === $env['track']->handle( $order ), 'Repetición ' . $i . ': duplicado.' );
	}
	qa_check( 2 === count( qa_bot( $env, $w ) ) && 2 === qa_jobs( $w ) && 1 === qa_charges( array( $order ) ) && $before === Wompi_Portal_Pagos_API::$calls, 'Sin mensajes ni cobros nuevos y sin consultas a la API de Wompi.' );
	qa_matrix( '12 guía', array( 'pedidos' => 1, 'inventario' => 0, 'cupo' => 0, 'cobro' => 1, 'trabajo' => 2, 'mensaje' => 2 ), array( 'pedidos' => qa_links( $w ), 'inventario' => 0, 'cupo' => 0, 'cobro' => qa_charges( array( $order ) ), 'trabajo' => qa_jobs( $w ), 'mensaje' => count( qa_bot( $env, $w ) ) ) );
	qa_reset_hooks();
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
	fwrite( STDERR, "QA03 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "QA03 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs', 'carts', 'lines', 'links', 'orders' );
Wompi_Portal_Pagos_Main::$settings = array( 'testmode' => 'yes', 'test_event_secret_key' => 'qa03-secreto-' . substr( hash( 'sha256', 'qa03|determinista' ), 0, 16 ) );
try {
	qa_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Qa3Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		if ( 'seat' === $job['do'] ) {
			$GLOBALS['qa3_posts'][ (int) $job['workshop'] ] = array( 'status' => 'publish', 'settings' => $job['settings'] );
			echo "READY\n";
			qa_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
			$r = bsc_workshops_sync_order( (int) $job['order'], 'checkout' );
			echo 'RESULT ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'ok' ) . "\n";
		} else {
			$env  = qa_env( qa_template( 'paid.md' ), qa_template( 'tracking.md' ) );
			$w    = qa_world_ids( (string) $job['key'] );
			qa_wire( $env, $w );
			echo "READY\n";
			qa_check( "GO\n" === fgets( STDIN ), 'Sin señal de salida.' );
			try {
				$result = qa_checkout();
				echo 'RESULT ' . ( $result['ok'] ? 'ok ' . $result['order']->get_id() : 'fail ' . str_replace( "\n", ' ', $result['message'] ) ) . "\n";
			} catch ( Throwable $error ) {
				echo 'RESULT crash ' . get_class( $error ) . ': ' . $error->getMessage() . "\n";
			}
		}
	} else {
		qa_check( '0' === (string) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl          = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/017_redeem.php' );
		foreach ( array_merge( $tables, array( 'redeem' ) ) as $table ) {
			$owned = true;
			qa_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
		}
		$extra = array(
			"CREATE TABLE `{$prefix}qa03_orders` (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, status VARCHAR(20) NOT NULL, method VARCHAR(20) NOT NULL, currency CHAR(3) NOT NULL, total_cents BIGINT NOT NULL, paid TINYINT NOT NULL, txn VARCHAR(64) NOT NULL, customer INT NOT NULL, items TEXT NOT NULL) ENGINE=InnoDB AUTO_INCREMENT=5000000",
			"CREATE TABLE `{$prefix}qa03_meta` (order_id BIGINT NOT NULL, k VARCHAR(64) NOT NULL, v TEXT NOT NULL, PRIMARY KEY (order_id, k)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}qa03_notes` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, note TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}qa03_refunds` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id BIGINT NOT NULL, item_id BIGINT NOT NULL, qty INT NOT NULL, amount INT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}qa03_effects` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(20) NOT NULL, ref VARCHAR(64) NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}qa03_stock` (product_id INT NOT NULL PRIMARY KEY, qty INT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}qa03_alloc` (item_uid CHAR(36) NOT NULL PRIMARY KEY, order_id BIGINT NOT NULL) ENGINE=InnoDB",
			"INSERT INTO `{$prefix}qa03_stock` VALUES (1,5)",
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
		foreach ( $extra as $sql ) {
			qa_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		$GLOBALS['qa3_charge_base'] = 0;
		$scenarios                  = array(
			'ultima_unidad'  => static fn( array $e ) => qa_last_unit( $e ),
			'cancelado'      => static fn( array $e ) => qa_cancelled( $e ),
			'ultimo_cupo'    => static fn( array $e ) => qa_last_seat( $e ),
			'enlace_caducado' => static fn( array $e ) => qa_expired_link(),
			'carrito_previo' => static fn( array $e ) => qa_previous_cart(),
			'pago_firmado'   => static fn( array $e ) => qa_signed_payment( $e ),
			'pago_taller'    => static fn( array $e ) => qa_workshop_paid( $e ),
			'pago_tardio_taller' => static fn( array $e ) => qa_late_payment( $e ),
			'pago_tardio_tienda' => static fn( array $e ) => qa_late_shop( $e ),
			'devolucion'     => static fn( array $e ) => qa_partial_refund( $e ),
			'conflicto'      => static fn( array $e ) => qa_conflict( $e ),
			'guia'           => static fn( array $e ) => qa_guide( $e ),
		);
		$paid_text  = qa_template( 'paid.md' );
		$track_text = qa_template( 'tracking.md' );
		qa_check( '' !== trim( $paid_text ) && '' !== trim( $track_text ) && '' !== trim( qa_template( 'workshop-booking.md' ) ), 'Plantillas del módulo presentes.' );
		foreach ( array( 'fwd' => array_keys( $scenarios ), 'rev' => array_reverse( array_keys( $scenarios ) ) ) as $pass => $names ) {
			$GLOBALS['qa3_pass'] = $pass;
			foreach ( $names as $label ) {
				$GLOBALS['qa3_charge_base'] = qa_effects( 'charge' );
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$stock_env = qa_env( $paid_text, $track_text );
				$scenarios[ $label ]( $stock_env );
				echo 'QA03 ' . $label . ( 'fwd' === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		// El mismo conjunto de casos debe dar la misma matriz en los dos órdenes.
		$fwd = $GLOBALS['qa3_matrix']['fwd'];
		$rev = $GLOBALS['qa3_matrix']['rev'];
		ksort( $fwd );
		ksort( $rev );
		qa_check( array_keys( $fwd ) === array_keys( $rev ), 'Los dos órdenes cubren los mismos casos.' );
		foreach ( $fwd as $case => $observed ) {
			qa_check( $observed === $rev[ $case ], 'La matriz de «' . $case . '» depende del orden.' );
		}
		echo "QA03 matriz de conteos (pedidos, inventario, cupo, cobro, trabajo, mensaje):\n";
		foreach ( $fwd as $case => $observed ) {
			echo '  ' . str_pad( $case, 36 ) . ' ' . implode( ' ', array_map( static fn( int $n ): string => str_pad( (string) $n, 3, ' ', STR_PAD_LEFT ), array_values( $observed ) ) ) . "\n";
		}
		echo 'QA03 efectos: cobros ' . qa_effects( 'charge' ) . ', avisos a la lista de espera ' . qa_effects( 'waiting' ) . ', llamadas a la API simulada ' . Wompi_Portal_Pagos_API::$calls . ", correos 0, guías reales 0\n";
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'QA03 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$found = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		$dropped = 0;
		foreach ( $found ? $found->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
			++$dropped;
		}
		$left  = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		// Solo se cuenta el prefijo propio: otras suites pueden crear y borrar sus tablas en la misma base a la vez.
		if ( 0 !== $left ) {
			fwrite( STDERR, "QA03 dejó {$left} tablas con su prefijo.\n" );
			$exit = 1;
		} else {
			echo "QA03 sin residuos: ninguna tabla con el prefijo {$prefix} ({$dropped} borradas al final).\n";
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "QA03 OK\n";
}
exit( $exit );
