<?php
/**
 * Asistencia por QR y kit de la sesión (TAL04).
 *
 * Carga el código REAL de `plugins/talleres/store.php` (cupos y horarios) y el `BSC_DB_Lock` real sobre la base desechable. Son
 * dobles solo WordPress (publicaciones y metadatos), el pedido de tienda (lectura de `WorkshopBookings`), el catálogo y la
 * cotización de la tienda. El registro de asistencia, el kit y las marcas de origen viven en tablas, así que los procesos hijos
 * de la carrera ven lo mismo que el padre. Datos sintéticos, sin red. Cada escenario crea su propio taller y su propia persona:
 * la lista corre directa e invertida y las tablas se borran al final.
 *
 * Con `TAL04_MUTANT_DIR` carga las clases de ese directorio (la prueba de mutantes de la evidencia).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\WorkshopKits;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Workshops\BuildSessionCart;
use BSC\Chat\Application\Workshops\CheckIn;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Http\WorkshopPage;
use BSC\Chat\Ports\CartStore;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\WorkshopBookings;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
$root   = dirname( __DIR__, 2 );
$mutant = getenv( 'TAL04_MUTANT_DIR' );
spl_autoload_register(
	static function ( string $class ) use ( $root, $mutant ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			if ( is_string( $mutant ) && '' !== $mutant && in_array( $class, array( CheckIn::class, BuildSessionCart::class, WorkshopKits::class, WorkshopPage::class ), true ) ) {
				$copy = $mutant . '/' . substr( $class, (int) strrpos( $class, '\\' ) + 1 ) . '.php';
				if ( is_file( $copy ) ) {
					require_once $copy;
					return;
				}
			}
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

/** @param mixed ...$args Argumentos. */
function wp_cache_delete( mixed ...$args ): bool {
	return true;
}
/** @param mixed ...$args Argumentos. */
function add_action( mixed ...$args ): bool {
	return true;
}

/** Superficie mínima de wpdb sobre una conexión real. */
final class Tal04Db {
	public string $last_error = '';
	public int $insert_id     = 0;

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
		return $this->get_results( $sql )[0] ?? null;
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
class_alias( Tal04Db::class, 'wpdb' );

/** Tabla del doble. @param string $name Nombre lógico. */
function t4_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'tal04_' . $name;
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
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, status FROM `' . t4_table( 'posts' ) . '` WHERE id = %d', $id ) );
	if ( null === $row ) {
		return null;
	}
	$post              = new WP_Post();
	$post->ID          = (int) $row->id;
	$post->post_status = (string) $row->status;
	$post->post_title  = (string) $row->title;
	return $post;
}
/** @param int $id Publicación. @param string $key Clave. @param bool $single Uno. */
function get_post_meta( int $id, string $key, bool $single = false ): mixed {
	global $wpdb;
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM `' . t4_table( 'posts' ) . '` WHERE id = %d', $id ) );
	return null === $json ? '' : json_decode( $json, true );
}

// Talleres real: reglas de cupos y horarios. Sus `add_action` son inertes.
require_once dirname( __DIR__, 4 ) . '/includes/class-bsc-db-lock.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/store.php';

// ------------------------------------------------------------------ dobles del chat

/** Pedido de tienda: lee de tablas del doble y de las filas reales de Talleres. */
final class Tal04Books implements WorkshopBookings {
	/** @param Tal04Db $db Base. */
	public function __construct( private Tal04Db $db ) {}

	/** @param string $thread_id Hilo. @param int $team_id Equipo. @param int $workshop_id Taller. @param string $slot_key Horario. @param int $seats Personas. */
	public function add( string $thread_id, int $team_id, int $workshop_id, string $slot_key, int $seats ): string {
		throw new LogicException( 'unused' );
	}

	/** Términos. */
	public function terms_accepted(): bool {
		throw new LogicException( 'unused' );
	}

	/** Política. */
	public function policy(): string {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. */
	public function order( int $order_id ): ?array {
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM `' . t4_table( 'orders' ) . '` WHERE id = %d', $order_id ) );
		if ( null === $row ) {
			return null;
		}
		$lines = array();
		foreach ( json_decode( (string) $row->items, true ) as $line ) {
			$book     = $this->db->get_row( $this->db->prepare( 'SELECT status, hold_until FROM `' . bsc_workshops_table() . '` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s', $order_id, $line[0], $line[1] ) );
			$settings = bsc_workshops_settings( (int) $line[0] );
			$slot     = $settings['slots'][ $line[1] ] ?? array(
				'label' => '',
				'start' => 0,
			);
			$lines[]  = array(
				'workshop_id' => (int) $line[0],
				'slot_key'    => (string) $line[1],
				'seats'       => (int) $line[2],
				'title'       => (string) get_post( (int) $line[0] )?->post_title,
				'label'       => (string) $slot['label'],
				'start'       => (int) $slot['start'],
				'state'       => null === $book ? self::MISSING : (string) $book->status,
				'hold_until'  => null === $book ? 0 : (int) $book->hold_until,
			);
		}
		return array(
			'number'    => (string) $row->id,
			'paid'      => 1 === (int) $row->paid,
			'status'    => (string) $row->status,
			'thread_id' => (string) $row->thread,
			'team_id'   => (int) $row->team,
			'physical'  => (int) $row->physical,
			'lines'     => $lines,
		);
	}

	/** @param int $order_id Pedido. @param string $key Huella. */
	public function claim_notice( int $order_id, string $key ): bool {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. @param string $key Huella. */
	public function release_notice( int $order_id, string $key ): void {
		throw new LogicException( 'unused' );
	}

	/** @param int $order_id Pedido. @param string $reason Motivo. */
	public function review( int $order_id, string $reason ): void {
		throw new LogicException( 'unused' );
	}
}

/** Catálogo de la tienda: simple 101, 103, variable 102 (201 con stock, 202 agotada) y la entrada 900. */
final class Tal04Shop implements Catalog {
	/** @var array<int,array{0:string,1:int}> Producto => nombre, centavos. */
	private const SIMPLE = array(
		101 => array( 'Mascarilla hidratante', 2500000 ),
		103 => array( 'Pad calmante', 1800000 ),
		900 => array( 'Taller de skincare', 6990000 ),
	);

	/** @var array<int,array{0:string,1:bool}> Variación del producto 102 => nombre, disponible. */
	public array $variations = array(
		201 => array( 'Sérum 30 ml', true ),
		202 => array( 'Sérum 50 ml', false ),
	);

	/** @var array<string,int> Existencias por producto:variación. */
	public array $stock = array();

	/** @param int $product_id Producto. @param int|null $variation_id Variación. @param string|null $variant_key Variante. */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		if ( null !== $variant_key ) {
			return null;
		}
		if ( 102 === $product_id && isset( $this->variations[ $variation_id ] ) ) {
			[ $name, $ok ] = $this->variations[ $variation_id ];
			return new ProductOffer( 102, $variation_id, null, 'wc', $ok, new Money( 4200000, 'COP' ), $name, 'https://bsc.test/p/102' );
		}
		if ( null === $variation_id && $product_id >= 301 && $product_id <= 320 ) {
			return new ProductOffer( $product_id, null, null, 'wc', true, new Money( 1000000, 'COP' ), 'Producto ' . $product_id, 'https://bsc.test/p/' . $product_id );
		}
		if ( null === $variation_id && isset( self::SIMPLE[ $product_id ] ) ) {
			return new ProductOffer( $product_id, null, null, 'wc', true, new Money( self::SIMPLE[ $product_id ][1], 'COP' ), self::SIMPLE[ $product_id ][0], 'https://bsc.test/p/' . $product_id );
		}
		return null;
	}
}

/** Almacén de cotizaciones en memoria: cuenta las escrituras. */
final class Tal04Carts implements CartStore {
	/** @var array<string,Cart> Cotización por hilo. */
	public array $carts = array();
	public int $writes  = 0;

	/** @param string $thread_id Hilo. */
	public function current( string $thread_id ): ?Cart {
		return $this->carts[ $thread_id ] ?? null;
	}

	/** @param Cart $cart Cotización. @param int $thread_version Versión del hilo. @param int $cart_version Versión previa. */
	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		$previous = $this->carts[ $cart->thread_id ] ?? null;
		if ( ( $previous?->version ?? 0 ) !== $cart_version ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->carts[ $cart->thread_id ] = $cart;
		++$this->writes;
	}

	/** @param string $thread_id Hilo. @param int $thread_version Versión. @param int $cart_version Versión. */
	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart {
		throw new LogicException( 'unused' );
	}

	/** @param string $thread_id Hilo. @param int $offset Desde. @param int $limit Tope. @return int[] */
	public function order_ids( string $thread_id, int $offset, int $limit ): array {
		return array();
	}
}

function t4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Pila de la ficha sobre la conexión.
 *
 * @return array<string,mixed>
 */
function t4_stack( string $secret = 'tal04-secreto-de-prueba-0123456789' ): array {
	global $wpdb;
	$clock = new FixedClock( new DateTimeImmutable( '@' . time() ) );
	$flags = new ArrayObject(
		array(
			'enabled'    => true,
			'may'        => true,
			'staff'      => array(
				'user' => 77,
				'team' => 5,
			),
			'claim_fail' => false,
			'blind'      => 0,
			'origin_ok'  => true,
			'can_kits'   => true,
			'store_ok'   => true,
			'limit'      => 1000,
			'hits'       => 0,
			'tickets'    => array( 900 ),
		)
	);
	$books = new Tal04Books( $wpdb );
	$shop  = new Tal04Shop();
	$carts = new Tal04Carts();
	$check = new CheckIn(
		$books,
		$clock,
		$secret,
		static fn(): bool => true === $flags['enabled'],
		static fn( int $user, int $team ): bool => true === $flags['may'] && 77 === $user && in_array( $team, array( 5, 9 ), true ),
		static function ( int $order, int $workshop, string $slot ) use ( $wpdb, $flags ): ?array {
			if ( $flags['blind'] > 0 ) {
				$flags['blind'] = $flags['blind'] - 1;
				return null;
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT staff, present, at_ts FROM `' . t4_table( 'att' ) . '` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s', $order, $workshop, $slot ) );
			return null === $row ? null : array(
				'staff'   => (int) $row->staff,
				'present' => (int) $row->present,
				'at'      => (int) $row->at_ts,
			);
		},
		static function ( int $order, int $workshop, string $slot, int $staff, int $present, int $at ) use ( $wpdb, $flags ): bool {
			if ( true === $flags['claim_fail'] ) {
				throw new RuntimeException( 'db down' );
			}
			return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO `' . t4_table( 'att' ) . '` (order_id, workshop_id, slot_key, staff, present, at_ts) VALUES (%d, %d, %s, %d, %d, %d)', $order, $workshop, $slot, $staff, $present, $at ) );
		}
	);
	$quote = new QuoteCart(
		$shop,
		$carts,
		static fn( ProductOffer $offer, int $qty ): bool => ( $shop->stock[ $offer->product_id . ':' . ( $offer->variation_id ?? 0 ) ] ?? 50 ) >= $qty,
		static fn(): string => 'cart-' . bin2hex( random_bytes( 4 ) )
	);
	$load     = static function ( int $w, string $slot ) use ( $wpdb ): array {
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT json FROM `' . t4_table( 'kits' ) . '` WHERE workshop_id = %d AND slot_key = %s', $w, $slot ) );
		return null === $json ? array() : json_decode( $json, true );
	};
	$is_ticket = static fn( int $product ): bool => in_array( $product, $flags['tickets'], true );
	$build     = new BuildSessionCart(
		$books,
		$shop,
		$quote,
		$load,
		static fn( ProductOffer $offer, int $qty ): bool => ( $shop->stock[ $offer->product_id . ':' . ( $offer->variation_id ?? 0 ) ] ?? 50 ) >= $qty,
		$is_ticket,
		static function ( Cart $cart, array $origin ) use ( $wpdb, $flags ): bool {
			if ( true !== $flags['origin_ok'] ) {
				return false;
			}
			return 1 === $wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'origin' ) . '` (cart_id, version, text) VALUES (%s, %d, %s)', $cart->id, $cart->version, BuildSessionCart::origin_text( $origin ) ) );
		}
	);
	$kits = new WorkshopKits(
		$shop,
		static fn(): bool => true === $flags['can_kits'],
		static fn( string $nonce ): bool => 'nonce-ok' === $nonce,
		$load,
		static function ( int $w, string $slot, array $list ) use ( $wpdb, $flags ): bool {
			if ( true !== $flags['store_ok'] ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t4_table( 'kits' ) . '` (workshop_id, slot_key, json) VALUES (%d, %s, %s)', $w, $slot, (string) json_encode( $list ) ) );
			return true;
		},
		static fn( int $w, string $slot ): bool => isset( bsc_workshops_settings( $w )['slots'][ $slot ] ),
		$is_ticket
	);
	$page = new WorkshopPage(
		$check,
		static fn(): bool => true === $flags['enabled'],
		static fn(): array => $flags['staff'],
		static fn(): string => 'csrf-ok',
		static fn( string $nonce ): bool => 'csrf-ok' === $nonce,
		static function ( string $key ) use ( $flags ): bool {
			$flags['hits'] = $flags['hits'] + 1;
			return $flags['hits'] <= $flags['limit'];
		},
		'https://bsc.test/taller',
		'https://bsc.test/wp-content/themes/x/plugins/bsc-chat/assets/css/customer.css'
	);
	return compact( 'clock', 'flags', 'books', 'shop', 'carts', 'check', 'build', 'kits', 'page' );
}

/** @var int $t4_seq Contador de identificadores del padre. */
$t4_seq = 1000;

/** @param int $start Inicio de la sesión `sat` (segundos UTC; 0 sin hora). @param int $capacity Cupos. */
function t4_workshop( int $start, int $capacity = 8 ): int {
	global $wpdb, $t4_seq;
	$id   = ++$t4_seq;
	$conf = array(
		'price' => 69900,
		'venue' => 'Sede Chapinero',
		'image' => 0,
		'slots' => array(
			'sat' => array(
				'label'    => 'Sábado 14 de marzo, 3:00 p. m.',
				'start'    => $start,
				'capacity' => $capacity,
				'open'     => true,
			),
		),
	);
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'posts' ) . '` (id, title, status, settings) VALUES (%d, %s, %s, %s)', $id, 'Taller de skincare ' . $id, 'publish', json_encode( $conf ) ) );
	return $id;
}

/** Pedido sintético con su plaza de Talleres. @param array<int,array{0:int,1:string,2:int}> $lines Taller, horario, personas. */
function t4_order( string $thread, array $lines, bool $paid = true, int $physical = 0, int $team = 5 ): int {
	global $wpdb, $t4_seq;
	$id = ++$t4_seq;
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'orders' ) . '` (id, thread, team, paid, status, items, physical) VALUES (%d, %s, %d, %d, %s, %s, %d)', $id, $thread, $team, $paid ? 1 : 0, $paid ? 'processing' : 'pending', json_encode( $lines ), $physical ) );
	foreach ( $lines as $line ) {
		++$t4_seq;
		$wpdb->insert(
			bsc_workshops_table(),
			array(
				'workshop_id'       => $line[0],
				'order_id'          => $id,
				'hold_until'        => 0,
				'slot_key'          => $line[1],
				'email_hash'        => hash( 'sha256', 'invitada-' . $t4_seq ),
				'name'              => 'Invitada Prueba',
				'email'             => 'invitada' . $t4_seq . '@example.test',
				'seats'             => $line[2],
				'amount'            => 0,
				'status'            => $paid ? 'confirmed' : 'pending',
				'created_at'        => time(),
				'receipt_sent'      => 1,
				'confirmation_sent' => 1,
				'reminder_for'      => 0,
				'reminder_sent'     => 0,
				'notice_sent'       => 0,
				'mail_due'          => 0,
				'force_reminder'    => 0,
			)
		);
	}
	return $id;
}

/** @param int $order Pedido. @param string $status Estado de la fila de Talleres. */
function t4_set( int $order, string $status ): void {
	global $wpdb;
	$wpdb->update( bsc_workshops_table(), array( 'status' => $status ), array( 'order_id' => $order ) );
}

/** @param int $order Pedido. @param bool $paid Pago. */
function t4_pay( int $order, bool $paid ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t4_table( 'orders' ) . '` SET paid = %d WHERE id = %d', $paid ? 1 : 0, $order ) );
}

/** Hilo nuevo. */
function t4_thread(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Registros de asistencia de un pedido. */
function t4_att( int $order ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t4_table( 'att' ) . '` WHERE order_id = %d', $order ) );
}

/** Total de registros de asistencia. */
function t4_att_all(): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . t4_table( 'att' ) . '`' );
}

/** Huella de lo que el chat nunca escribe: reservas de Talleres y pedidos. */
function t4_digest(): string {
	global $wpdb;
	return hash( 'sha256', (string) json_encode( array( $wpdb->get_results( 'SELECT * FROM `' . bsc_workshops_table() . '` ORDER BY id', ARRAY_A ), $wpdb->get_results( 'SELECT * FROM `' . t4_table( 'orders' ) . '` ORDER BY id', ARRAY_A ) ) ) );
}

/** Entradas del kit de prueba guardadas por el personal. @param array<string,mixed> $s Pila. @param int $w Taller. @param array<int,array<string,string>> $rows Filas. */
function t4_save_kit( array $s, int $w, array $rows ): string {
	$r = $s['kits']->save( $w, 'sat', $rows, 'nonce-ok' );
	t4_check( 'saved' === $r['status'], 'guardar kit: ' . $r['reason'] );
	return $r['print'];
}

/** @return array<int,array<string,string>> Kit estándar: k1 mascarilla, k2 sérum por persona, k3 pad x2. */
function t4_rows(): array {
	return array(
		array(
			'product_id' => '101',
			'quantity'   => '1',
		),
		array(
			'product_id'   => '102',
			'variation_id' => '201',
			'quantity'     => '1',
			'per_seat'     => '1',
		),
		array(
			'product_id' => '103',
			'quantity'   => '2',
		),
	);
}

/** @param Cart $cart Cotización. @return array<string,int> Producto:variación => cantidad. */
function t4_lines( Cart $cart ): array {
	$out = array();
	foreach ( $cart->lines as $line ) {
		$out[ $line->offer->product_id . ':' . ( $line->offer->variation_id ?? 0 ) ] = $line->quantity;
	}
	ksort( $out );
	return $out;
}

/** @param string $thread Hilo. @return int Marcas de origen escritas. */
function t4_origins(): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . t4_table( 'origin' ) . '`' );
}

// ------------------------------------------------------------------ escenarios: asistencia

/** Camino normal: escaneo público, registro del personal, repetición. @param array<string,mixed> $s Pila. */
function t4_checkin_normal( array $s ): void {
	$w      = t4_workshop( time() + 2 * 3600 );
	$thread = t4_thread();
	$order  = t4_order( $thread, array( array( $w, 'sat', 2 ) ), true, 1 );
	$token  = $s['check']->issue( $order, $thread, $w, 'sat' );
	t4_check( is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9_-]{60,240}$/D', $token ), 'normal: se emite un código opaco' );
	t4_check( $token === $s['check']->issue( $order, $thread, $w, 'sat' ), 'normal: el mismo pedido da el mismo código' );
	$t2    = t4_thread();
	$other = t4_order( $t2, array( array( $w, 'sat', 1 ) ) );
	$code2 = $s['check']->issue( $other, $t2, $w, 'sat' );
	t4_check( is_string( $code2 ) && $token !== $code2, 'normal: otro pedido, otro código' );
	$raw = (string) base64_decode( strtr( $token, '-_', '+/' ), true );
	foreach ( array( 'invitada', 'example.test', (string) $order, $thread, 'Invitada' ) as $needle ) {
		t4_check( ! str_contains( $token, $needle ) && ! str_contains( $raw, $needle ), 'normal: el código no deja ver «' . $needle . '»' );
	}
	$before = t4_digest();
	for ( $i = 0; $i < 3; ++$i ) {
		$view = $s['check']->preview( $token );
		t4_check( 'ok' === $view['status'] && str_starts_with( $view['title'], 'Taller de skincare' ) && '' !== $view['label'], 'normal: el escaneo público muestra el taller' );
		t4_check( array( 'status', 'title', 'label', 'start' ) === array_keys( $view ), 'normal: el escaneo no devuelve datos personales' );
	}
	t4_check( 0 === t4_att( $order ) && $before === t4_digest(), 'normal: un escaneo público no registra asistencia' );

	$first = $s['check']->confirm( $token, 77, 5 );
	t4_check( 'recorded' === $first['status'] && 2 === $first['present'] && 2 === $first['seats'], 'normal: el personal registra: ' . $first['status'] );
	t4_check( 1 === $first['physical'], 'normal: avisa que hay productos físicos por revisar' );
	t4_check( 1 === t4_att( $order ), 'normal: queda un registro' );
	t4_check( $before === t4_digest(), 'normal: registrar no cambia ni el pedido ni las reservas de Talleres' );
	$again = $s['check']->confirm( $token, 77, 5 );
	t4_check( 'duplicate' === $again['status'] && $again['at'] === $first['at'] && 1 === t4_att( $order ), 'normal: se registra una sola vez' );

	// Pagar no es asistir: un pedido pagado y confirmado, con QR emitido y visto, no tiene registro.
	$paid  = t4_order( $thread, array( array( $w, 'sat', 3 ) ) );
	$token2 = (string) $s['check']->issue( $paid, $thread, $w, 'sat' );
	$s['check']->preview( $token2 );
	t4_check( 0 === t4_att( $paid ), 'normal: el pago no infiere asistencia' );
	$part = $s['check']->confirm( $token2, 77, 5, 2 );
	t4_check( 'recorded' === $part['status'] && 2 === $part['present'] && 3 === $part['seats'], 'normal: llegan menos personas que las reservadas' );
}

/** Camino adverso del registro. @param array<string,mixed> $s Pila. */
function t4_checkin_adverse( array $s ): void {
	$flags  = $s['flags'];
	$w      = t4_workshop( time() + 2 * 3600 );
	$thread = t4_thread();
	$order  = t4_order( $thread, array( array( $w, 'sat', 2 ) ) );
	$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
	$none   = $s['check']->preview( 'basura' );
	$total  = t4_att_all();

	// Apagado.
	$flags['enabled'] = false;
	t4_check( 'off' === $s['check']->confirm( $token, 77, 5 )['status'] && null === $s['check']->issue( $order, $thread, $w, 'sat' ) && 'unavailable' === $s['check']->preview( $token )['status'], 'adverso: apagado' );
	$flags['enabled'] = true;

	// Sin permiso: no aprende nada del código.
	$flags['may'] = false;
	t4_check( 'denied' === $s['check']->confirm( $token, 77, 5 )['status'] && 'denied' === $s['check']->confirm( 'basura', 77, 5 )['status'], 'adverso: sin permiso' );
	$flags['may'] = true;
	t4_check( 'denied' === $s['check']->confirm( $token, 0, 5 )['status'] && 'denied' === $s['check']->confirm( $token, 78, 5 )['status'], 'adverso: otra persona o ninguna' );
	t4_check( 'invalid' === $s['check']->confirm( $token, 77, 9 )['status'], 'adverso: personal de otro equipo no registra el pedido de este' );

	// Códigos malos.
	$tampered = $token;
	$tampered[ 40 ] = 'A' === $tampered[ 40 ] ? 'B' : 'A';
	$foreign  = (string) ( t4_stack( 'otro-secreto-completamente-distinto' )['check'] )->issue( $order, $thread, $w, 'sat' );
	foreach ( array( '', 'abc', str_repeat( 'A', 100 ), $tampered, $foreign, $token . 'AA', substr( $token, 0, 70 ), str_replace( '-', '+', $token ) . '!' ) as $bad ) {
		t4_check( 'invalid' === $s['check']->confirm( $bad, 77, 5 )['status'], 'adverso: código inválido «' . substr( $bad, 0, 12 ) . '»' );
		t4_check( $none === $s['check']->preview( $bad ), 'adverso: el escaneo inválido no da pistas' );
	}

	// Quien no es dueño del hilo no obtiene código; una plaza no confirmada tampoco.
	t4_check( null === $s['check']->issue( $order, t4_thread(), $w, 'sat' ) && null === $s['check']->issue( $order, '', $w, 'sat' ) && null === $s['check']->issue( 999999, $thread, $w, 'sat' ) && null === $s['check']->issue( $order, $thread, $w, 'otra' ), 'adverso: emisión solo para el dueño y su plaza' );
	$pending = t4_order( $thread, array( array( $w, 'sat', 1 ) ), false );
	t4_check( null === $s['check']->issue( $pending, $thread, $w, 'sat' ), 'adverso: una reserva pendiente no tiene QR' );

	// El código ya emitido deja de valer si la plaza cambia: pendiente, cancelada, sin pago, sin fila.
	foreach ( array( 'pending', 'cancelled' ) as $state ) {
		t4_set( $order, $state );
		$r = $s['check']->confirm( $token, 77, 5 );
		t4_check( 'not_confirmed' === $r['status'] && $state === $r['reason'], 'adverso: plaza ' . $state . ' no se registra' );
		t4_check( $none === $s['check']->preview( $token ), 'adverso: plaza ' . $state . ' no se muestra' );
	}
	t4_set( $order, 'confirmed' );
	t4_pay( $order, false );
	t4_check( 'unpaid' === $s['check']->confirm( $token, 77, 5 )['reason'], 'adverso: sin pago acreditado no se registra' );
	t4_pay( $order, true );
	$GLOBALS['wpdb']->query( 'DELETE FROM `' . bsc_workshops_table() . '` WHERE order_id = ' . $order );
	t4_check( 'missing' === $s['check']->confirm( $token, 77, 5 )['reason'], 'adverso: sin fila de Talleres' );
	t4_check( $total === t4_att_all(), 'adverso: nada de lo anterior escribió' );

	// Ventana de la sesión.
	$early = t4_workshop( time() + 10 * 3600 );
	$late  = t4_workshop( time() - 13 * 3600 );
	$free  = t4_workshop( 0 );
	foreach ( array(
		array( $early, 'outside_window', 'too_early' ),
		array( $late, 'outside_window', 'too_late' ),
		array( $free, 'recorded', 'recorded' ),
	) as [ $workshop, $status, $reason ] ) {
		$o = t4_order( $thread, array( array( $workshop, 'sat', 1 ) ) );
		$r = $s['check']->confirm( (string) $s['check']->issue( $o, $thread, $workshop, 'sat' ), 77, 5 );
		t4_check( $status === $r['status'] && $reason === $r['reason'], 'adverso: ventana ' . $reason . ' → ' . $r['status'] . '/' . $r['reason'] );
		t4_check( 'recorded' === $status ? 1 === t4_att( $o ) : 0 === t4_att( $o ), 'adverso: ventana ' . $reason . ' escritura' );
	}

	// Personas que llegaron.
	$o     = t4_order( $thread, array( array( $w, 'sat', 2 ) ) );
	$code  = (string) $s['check']->issue( $o, $thread, $w, 'sat' );
	t4_check( 'invalid' === $s['check']->confirm( $code, 77, 5, 3 )['status'] && 'invalid' === $s['check']->confirm( $code, 77, 5, -1 )['status'] && 0 === t4_att( $o ), 'adverso: más personas que las reservadas' );

	// Falla del almacén: no se registra y el siguiente intento sí.
	$flags['claim_fail'] = true;
	t4_check( 'failed' === $s['check']->confirm( $code, 77, 5 )['status'] && 0 === t4_att( $o ), 'adverso: falla del almacén' );
	$flags['claim_fail'] = false;
	t4_check( 'recorded' === $s['check']->confirm( $code, 77, 5 )['status'], 'adverso: reintento tras la falla' );

	// Pierde la carrera: ve el registro del otro y no escribe.
	$o2    = t4_order( $thread, array( array( $w, 'sat', 1 ) ) );
	$code2 = (string) $s['check']->issue( $o2, $thread, $w, 'sat' );
	$s['check']->confirm( $code2, 77, 5 );
	$flags['blind'] = 1;
	$lost = $s['check']->confirm( $code2, 77, 5 );
	t4_check( 'duplicate' === $lost['status'] && 1 === t4_att( $o2 ), 'adverso: quien llega segundo ve el registro del primero' );
}

// ------------------------------------------------------------------ escenarios: kit

/** Camino normal del kit. @param array<string,mixed> $s Pila. */
function t4_kit_normal( array $s ): void {
	$w      = t4_workshop( time() + 86400 );
	$thread = t4_thread();
	$order  = t4_order( $thread, array( array( $w, 'sat', 2 ) ), true, 1 );
	$print  = t4_save_kit( $s, $w, t4_rows() );
	$kit    = $s['kits']->read( $w, 'sat' );
	t4_check( 3 === count( $kit ) && 'k1' === $kit[0]['ref'] && $print === BuildSessionCart::fingerprint( $kit ), 'kit: lista curada con referencias y huella' );
	$digest = t4_digest();
	$base   = t4_origins();

	// Descarta lo que ya tiene (k2) y cotiza el resto.
	$r = $s['build']->handle( $thread, 1, 0, $order, $w, 'sat', array( 'k2' ), $print );
	t4_check( 'quoted' === $r['status'], 'kit: cotiza: ' . $r['status'] );
	t4_check( array( '101:0' => 1, '103:0' => 2 ) === t4_lines( $r['cart'] ), 'kit: solo las líneas elegidas' );
	t4_check( array( 'k2' ) === $r['have'] && array() === $r['unavailable'], 'kit: informa lo descartado' );
	t4_check( 1 === $s['carts']->writes && $base + 1 === t4_origins(), 'kit: una cotización y una marca de origen' );
	$text = (string) $GLOBALS['wpdb']->get_var( 'SELECT text FROM `' . t4_table( 'origin' ) . '` ORDER BY id DESC LIMIT 1' );
	t4_check( str_starts_with( $text, 'Origen taller · taller ' . $w . ' sesión sat' ) && ! str_contains( $text, $thread ) && ! str_contains( $text, 'example.test' ), 'kit: el origen nombra el taller y no a la persona' );
	t4_check( array_key_exists( 'origin', $r ) && 'workshop' === $r['origin']['kind'], 'kit: origen de taller en el resultado' );
	t4_check( ! isset( t4_lines( $r['cart'] )['900:0'] ), 'kit: la entrada del taller no es una línea' );

	// Nueva cotización con otra elección: reemplaza y sube la versión; la cantidad por persona usa las plazas.
	$r2 = $s['build']->handle( $thread, 1, 1, $order, $w, 'sat', array(), $print );
	t4_check( 'quoted' === $r2['status'] && 2 === $r2['cart']->version && array( '101:0' => 1, '102:201' => 2, '103:0' => 2 ) === t4_lines( $r2['cart'] ), 'kit: nueva cotización con todo y por persona' );
	t4_check( $s['carts']->carts[ $thread ]->version === 2 && 2 === $s['carts']->writes, 'kit: reemplazó la anterior' );

	// Ya tiene todo: no se escribe.
	$writes = $s['carts']->writes;
	$none   = $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array( 'k1', 'k2', 'k3', 'k1' ), $print );
	t4_check( 'nothing_to_quote' === $none['status'] && $writes === $s['carts']->writes && $base + 2 === t4_origins(), 'kit: sin nada que cotizar no escribe' );

	// El personal cambia el kit: la clienta debe verlo otra vez.
	$new = t4_save_kit( $s, $w, array_slice( t4_rows(), 0, 2 ) );
	$old = $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array(), $print );
	t4_check( 'changed' === $old['status'] && $new === $old['print'] && 2 === count( $old['kit'] ) && $writes === $s['carts']->writes, 'kit: kit cambiado, se vuelve a mostrar' );
	t4_check( 'changed' === $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array(), '' )['status'], 'kit: sin haber visto el kit no se cotiza' );
	t4_check( $digest === t4_digest(), 'kit: nada cambió en Talleres ni en el pedido' );
}

/** Camino adverso del kit. @param array<string,mixed> $s Pila. */
function t4_kit_adverse( array $s ): void {
	$flags  = $s['flags'];
	$w      = t4_workshop( time() + 86400 );
	$thread = t4_thread();
	$order  = t4_order( $thread, array( array( $w, 'sat', 3 ) ), true, 2 );

	// Variante agotada: se omite y se informa; no se sustituye por otra.
	$print = t4_save_kit(
		$s,
		$w,
		array(
			array(
				'product_id'   => '102',
				'variation_id' => '202',
				'quantity'     => '1',
			),
			array(
				'product_id' => '101',
				'quantity'   => '1',
			),
		)
	);
	$r = $s['build']->handle( $thread, 1, 0, $order, $w, 'sat', array(), $print );
	t4_check( 'quoted' === $r['status'] && array( 'k1' ) === $r['unavailable'] && array( '101:0' => 1 ) === t4_lines( $r['cart'] ), 'kit adverso: variante agotada omitida y sin sustituir' );

	// Existencias insuficientes para la cantidad por persona.
	$s['shop']->stock['101:0'] = 2;
	$r = $s['build']->handle( $thread, 1, 1, $order, $w, 'sat', array(), $print );
	t4_check( 'quoted' === $r['status'] && array( 'k1' ) === $r['unavailable'], 'kit adverso: con existencias suficientes se cotiza' );
	t4_save_kit( $s, $w, array( array( 'product_id' => '101', 'quantity' => '1', 'per_seat' => '1' ) ) );
	$print2 = BuildSessionCart::fingerprint( $s['kits']->read( $w, 'sat' ) );
	$s['shop']->stock['101:0'] = 2;
	$r = $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array(), $print2 );
	t4_check( 'unavailable' === $r['status'] && array( 'k1' ) === $r['unavailable'], 'kit adverso: 3 personas y solo 2 en existencias' );
	$s['shop']->stock = array();

	// Todo agotado: no se escribe.
	$only  = t4_save_kit( $s, $w, array( array( 'product_id' => '102', 'variation_id' => '202', 'quantity' => '1' ) ) );
	$writes = $s['carts']->writes;
	$r      = $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array(), $only );
	t4_check( 'unavailable' === $r['status'] && $writes === $s['carts']->writes, 'kit adverso: nada disponible, nada se escribe' );

	// La entrada al taller se cuela en la lista (escritura directa): no entra en la cotización.
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'REPLACE INTO `' . t4_table( 'kits' ) . '` (workshop_id, slot_key, json) VALUES (%d, %s, %s)', $w, 'sat', json_encode( array(
		array( 'ref' => 'k1', 'product_id' => 900, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'per_seat' => false ),
		array( 'ref' => 'k2', 'product_id' => 103, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'per_seat' => false ),
	) ) ) );
	$dirty = BuildSessionCart::fingerprint( $s['kits']->read( $w, 'sat' ) );
	$r     = $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', array(), $dirty );
	t4_check( 'quoted' === $r['status'] && array( '103:0' => 1 ) === t4_lines( $r['cart'] ) && array( 'k1' ) === $r['unavailable'], 'kit adverso: la entrada del taller no se cotiza' );

	// Quién puede pedir el kit.
	$writes = $s['carts']->writes;
	$pend   = t4_order( $thread, array( array( $w, 'sat', 1 ) ), false );
	$cancel = t4_order( $thread, array( array( $w, 'sat', 1 ) ) );
	t4_set( $cancel, 'cancelled' );
	$unpaid = t4_order( $thread, array( array( $w, 'sat', 1 ) ) );
	t4_pay( $unpaid, false );
	$w2     = t4_workshop( time() + 86400 );
	$o2     = t4_order( $thread, array( array( $w2, 'sat', 1 ) ) );
	$digest = t4_digest();
	foreach ( array(
		'pendiente'   => array( $thread, $pend, 'sat' ),
		'cancelada'   => array( $thread, $cancel, 'sat' ),
		'sin pago'    => array( $thread, $unpaid, 'sat' ),
		'otro hilo'   => array( t4_thread(), $order, 'sat' ),
		'sin hilo'    => array( '', $order, 'sat' ),
		'otro horario' => array( $thread, $order, 'otro' ),
		'sin pedido'  => array( $thread, 99999999, 'sat' ),
	) as $label => [ $t, $o, $slot ] ) {
		t4_check( 'not_booked' === $s['build']->handle( $t, 1, 2, $o, $w, $slot, array(), $dirty )['status'], 'kit adverso: ' . $label );
	}
	t4_check( 'no_kit' === $s['build']->handle( $thread, 1, 2, $o2, $w2, 'sat', array(), $dirty )['status'], 'kit adverso: sin kit' );
	t4_check( $writes === $s['carts']->writes && $digest === t4_digest(), 'kit adverso: ninguno escribió' );

	// Referencias inválidas.
	foreach ( array( array( 'k9' ), array( 'l1' ), array( 'k1', 'x' ), array_fill( 0, 21, 'k1' ) ) as $have ) {
		t4_check( 'invalid' === $s['build']->handle( $thread, 1, 2, $order, $w, 'sat', $have, $dirty )['status'], 'kit adverso: referencias inválidas' );
	}

	// Conflicto de versión del cotizador.
	$r = $s['build']->handle( $thread, 1, 7, $order, $w, 'sat', array(), $dirty );
	t4_check( 'rejected' === $r['status'] && 'conflict' === $r['reason'] && $writes === $s['carts']->writes, 'kit adverso: versión de cotización vencida' );

	// La marca de origen falla: se informa y el reintento la deja.
	$flags['origin_ok'] = false;
	$origins            = t4_origins();
	$r                  = $s['build']->handle( $thread, 1, 3, $order, $w, 'sat', array(), $dirty );
	t4_check( 'origin_failed' === $r['status'] && $origins === t4_origins(), 'kit adverso: sin marca de origen no se presenta' );
	$flags['origin_ok'] = true;
	$r                  = $s['build']->handle( $thread, 1, 4, $order, $w, 'sat', array(), $dirty );
	t4_check( 'quoted' === $r['status'] && $origins + 1 === t4_origins(), 'kit adverso: el reintento deja la marca' );
	t4_check( $digest === t4_digest(), 'kit adverso: Talleres y pedido intactos' );
}

/** Pantalla del personal. @param array<string,mixed> $s Pila. */
function t4_kits_admin( array $s ): void {
	global $wpdb;
	$flags = $s['flags'];
	$w     = t4_workshop( time() + 86400 );
	$kits  = $s['kits'];
	$print = t4_save_kit( $s, $w, t4_rows() );
	t4_check( 3 === count( $kits->read( $w, 'sat' ) ) && $print === BuildSessionCart::fingerprint( $kits->read( $w, 'sat' ) ), 'admin: guarda y lee' );
	$stored = (string) $wpdb->get_var( 'SELECT json FROM `' . t4_table( 'kits' ) . '` WHERE workshop_id = ' . $w );

	$bad = static function ( array $rows, string $reason, string $nonce = 'nonce-ok', string $slot = 'sat' ) use ( $kits, $w, $wpdb, $stored ): void {
		$r = $kits->save( $w, $slot, $rows, $nonce );
		t4_check( 'saved' !== $r['status'] && $reason === $r['reason'], 'admin: «' . $reason . '» → ' . $r['status'] . '/' . $r['reason'] );
		t4_check( $stored === (string) $wpdb->get_var( 'SELECT json FROM `' . t4_table( 'kits' ) . '` WHERE workshop_id = ' . $w ), 'admin: «' . $reason . '» no cambió lo guardado' );
	};
	$ok = array(
		'product_id' => '101',
		'quantity'   => '1',
	);
	$bad( array( $ok, array( 'product_id' => '900', 'quantity' => '1' ) ), 'ticket' );
	$bad( array( $ok, array( 'product_id' => '777', 'quantity' => '1' ) ), 'unknown_product' );
	$bad( array( $ok, array( 'product_id' => '102', 'quantity' => '1' ) ), 'unknown_product' );
	$bad( array( $ok, $ok ), 'duplicate' );
	$bad( array( $ok, array( 'product_id' => '103', 'quantity' => '0' ) ), 'shape' );
	$bad( array( $ok, array( 'product_id' => '103', 'quantity' => '21' ) ), 'shape' );
	$bad( array( $ok, array( 'product_id' => '103', 'variation_id' => '5', 'variant_key' => 'x', 'quantity' => '1' ) ), 'shape' );
	$bad( array( $ok, array( 'product_id' => 'abc', 'quantity' => '1' ) ), 'shape' );
	$many = array();
	for ( $p = 301; $p <= 313; ++$p ) {
		$many[] = array( 'product_id' => (string) $p, 'quantity' => '1' );
	}
	$bad( $many, 'too_many' );
	$bad( array( $ok ), 'csrf', 'otro' );
	$bad( array( $ok ), 'unknown_session', 'nonce-ok', 'noexiste' );

	$flags['store_ok'] = false;
	t4_check( 'failed' === $kits->save( $w, 'sat', array( $ok ), 'nonce-ok' )['status'], 'admin: falla del almacén' );
	$flags['store_ok'] = true;
	$flags['can_kits'] = false;
	$r                 = $kits->save( $w, 'sat', array( $ok ), 'nonce-ok' );
	t4_check( 'denied' === $r['status'] && 'permission' === $r['reason'] && array() === $kits->read( $w, 'sat' ) && '' === $kits->render( $w, 'sat', 'x' ), 'admin: sin permiso no guarda, no lee ni pinta' );
	$flags['can_kits'] = true;
	t4_check( $stored === (string) $wpdb->get_var( 'SELECT json FROM `' . t4_table( 'kits' ) . '` WHERE workshop_id = ' . $w ), 'admin: lo guardado sigue igual' );

	$edit = t4_save_kit( $s, $w, array( $ok ) );
	t4_check( $edit !== $print && 1 === count( $kits->read( $w, 'sat' ) ), 'admin: editar cambia la huella' );
	$html = $kits->render( $w, 'sat', '"><script>alert(1)</script>' );
	t4_check( str_contains( $html, '<form' ) && ! str_contains( $html, '<script>' ) && str_contains( $html, '&quot;&gt;&lt;script&gt;' ), 'admin: el formulario escapa' );

	// 12 entradas distintas caben; 13 no (arriba).
	t4_check( 'saved' === $kits->save( $w, 'sat', array_slice( $many, 0, 12 ), 'nonce-ok' )['status'] && 12 === count( $kits->read( $w, 'sat' ) ), 'admin: guarda doce' );
}

// ------------------------------------------------------------------ escenarios: página

/** Página del QR. @param array<string,mixed> $s Pila. */
function t4_page( array $s ): void {
	global $wpdb;
	$flags  = $s['flags'];
	$w      = t4_workshop( time() + 3600 );
	$thread = t4_thread();
	$order  = t4_order( $thread, array( array( $w, 'sat', 2 ) ), true, 1 );
	$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
	$page   = $s['page'];
	$origin = array( 'origin' => 'https://bsc.test', 'sec-fetch-site' => 'same-origin' );
	$flags['staff'] = array( 'user' => 0, 'team' => 0 );

	$get = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t4_check( 200 === $get['status'] && str_contains( $get['body'], 'Taller de skincare' ) && ! str_contains( $get['body'], '<form' ), 'página: el público ve el taller sin formulario' );
	foreach ( array( 'Invitada', 'example.test', $thread, (string) $order ) as $needle ) {
		t4_check( ! str_contains( $get['body'], $needle ), 'página: no muestra «' . $needle . '»' );
	}
	t4_check( 'no-store, max-age=0' === $get['headers']['Cache-Control'] && 'no-referrer' === $get['headers']['Referrer-Policy'] && str_contains( $get['headers']['Content-Security-Policy'], "frame-ancestors 'none'" ), 'página: cabeceras' );
	t4_check( 0 === t4_att( $order ), 'página: el escaneo público no registra' );

	// Personal con sesión: ve el formulario, pero ver no registra.
	$flags['staff'] = array( 'user' => 77, 'team' => 5 );
	$staff_get = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t4_check( str_contains( $staff_get['body'], '<form' ) && 0 === t4_att( $order ), 'página: personal ve el formulario y ver no registra' );
	$flags['staff'] = array( 'user' => 0, 'team' => 0 );
	t4_check( ! str_contains( $page->handle( 'GET', $token, array(), array(), 'c1' )['body'], '<form' ), 'página: sin sesión no hay formulario' );

	// Inválidos: misma respuesta para todos.
	$gone = $page->handle( 'GET', 'basura', array(), array(), 'c1' );
	t4_set( $order, 'cancelled' );
	$cancelled = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t4_set( $order, 'confirmed' );
	t4_check( 404 === $gone['status'] && $gone === $cancelled, 'página: inválido y cancelado reciben lo mismo' );

	// POST: desafío, origen, personal.
	$post = array( 'code' => $token, 'csrf' => 'csrf-ok' );
	$flags['staff'] = array( 'user' => 77, 'team' => 5 );
	t4_check( 403 === $page->handle( 'POST', '', array( 'code' => $token ), $origin, 'c1' )['status'], 'página: sin desafío' );
	t4_check( 403 === $page->handle( 'POST', '', array( 'code' => $token, 'csrf' => 'x' ), $origin, 'c1' )['status'], 'página: desafío malo' );
	t4_check( 403 === $page->handle( 'POST', '', $post, array( 'sec-fetch-site' => 'cross-site' ), 'c1' )['status'], 'página: otro sitio' );
	t4_check( 403 === $page->handle( 'POST', '', $post, array( 'origin' => 'https://malo.test' ), 'c1' )['status'], 'página: otro origen' );
	t4_check( 403 === $page->handle( 'POST', '', $post, array( 'origin' => 'null' ), 'c1' )['status'], 'página: origen nulo sin same-origin' );
	t4_check( 0 === t4_att( $order ), 'página: los rechazos no registran' );
	$flags['staff'] = array( 'user' => 0, 'team' => 0 );
	t4_check( 403 === $page->handle( 'POST', '', $post, $origin, 'c1' )['status'] && 0 === t4_att( $order ), 'página: sin sesión de personal' );
	$flags['staff'] = array( 'user' => 77, 'team' => 5 );
	$flags['may']   = false;
	t4_check( 403 === $page->handle( 'POST', '', $post, $origin, 'c1' )['status'] && 0 === t4_att( $order ), 'página: sesión sin permiso' );
	$flags['may'] = true;
	$done         = $page->handle( 'POST', '', $post, $origin, 'c1' );
	t4_check( 200 === $done['status'] && str_contains( $done['body'], 'Asistencia registrada' ) && str_contains( $done['body'], 'revisa el retiro' ) && 1 === t4_att( $order ), 'página: el personal registra y avisa del retiro físico' );
	$dup = $page->handle( 'POST', '', $post, array( 'origin' => 'null', 'sec-fetch-site' => 'same-origin' ), 'c1' );
	t4_check( 200 === $dup['status'] && str_contains( $dup['body'], 'ya estaba registrada' ) && 1 === t4_att( $order ), 'página: repetir no vuelve a registrar' );
	t4_check( 404 === $page->handle( 'POST', '', array( 'code' => 'basura', 'csrf' => 'csrf-ok' ), $origin, 'c1' )['status'], 'página: código inválido en POST' );
	t4_check( 405 === $page->handle( 'PUT', $token, array(), array(), 'c1' )['status'], 'página: otros métodos' );

	// Limitador y apagado.
	$flags['limit'] = $flags['hits'];
	t4_check( 429 === $page->handle( 'GET', $token, array(), array(), 'c9' )['status'], 'página: limitador' );
	$flags['limit']   = 1000;
	$flags['enabled'] = false;
	t4_check( 404 === $page->handle( 'GET', $token, array(), array(), 'c1' )['status'], 'página: apagada' );
	$flags['enabled'] = true;

	// La configuración insegura se rechaza.
	foreach ( array( array( 'http://bsc.test/taller', 'https://bsc.test/c.css' ), array( 'https://bsc.test/taller', 'javascript:alert(1)' ), array( 'https://bsc.test/ta ller', 'https://bsc.test/c.css' ) ) as [ $url, $css ] ) {
		try {
			new WorkshopPage( $s['check'], static fn(): bool => true, static fn(): array => array( 'user' => 0, 'team' => 0 ), static fn(): string => '', static fn(): bool => false, static fn(): bool => true, $url, $css );
			t4_check( false, 'página: URL insegura aceptada' );
		} catch ( InvalidArgumentException $e ) {
			t4_check( 'invalid_workshop_page' === $e->getMessage(), 'página: URL insegura' );
		}
	}
	$bad = 0;
	try {
		new CheckIn( $s['books'], $s['clock'], 'corto', static fn(): bool => true, static fn(): bool => true, static fn(): ?array => null, static fn(): bool => true );
	} catch ( InvalidArgumentException $e ) {
		++$bad;
	}
	t4_check( 1 === $bad, 'página: secreto corto rechazado' );
}

/** La capa de aplicación no conoce WordPress ni SQL. @param array<string,mixed> $s Pila. */
function t4_layers( array $s ): void {
	$base = dirname( __DIR__, 2 ) . '/src/';
	foreach ( array( 'Application/Workshops/CheckIn.php', 'Application/Workshops/BuildSessionCart.php', 'Admin/WorkshopKits.php', 'Http/WorkshopPage.php' ) as $file ) {
		$code = (string) file_get_contents( $base . $file );
		t4_check( 1 !== preg_match( '/\$wpdb|\bwpdb\b|\bget_post\b|\bwp_[a-z_]+\(|\bheader\(|\becho\b|\bWC\(|\bwc_[a-z_]+\(|bsc_workshops_/', $code ), 'capas: ' . $file . ' no toca WordPress, la base ni Talleres' );
		t4_check( 1 !== preg_match( '/INSERT|UPDATE|DELETE|bsc_workshop_bookings/', $code ), 'capas: ' . $file . ' no escribe reservas' );
	}
	foreach ( array( 'Application/Workshops/CheckIn.php', 'Application/Workshops/BuildSessionCart.php' ) as $file ) {
		t4_check( 1 !== preg_match( '/use BSC\\\\Chat\\\\(Infrastructure|Http|Admin)/', (string) file_get_contents( $base . $file ) ), 'capas: ' . $file . ' solo usa dominio y puertos' );
	}
}

// ------------------------------------------------------------------ carrera

/**
 * Lanza dos procesos que esperan una señal en la base y actúan a la vez.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $a Carga del primero.
 * @param array<string,mixed> $b Carga del segundo.
 * @return list<string>
 */
function t4_race( string $prefix, array $a, array $b ): array {
	global $wpdb;
	$token = bin2hex( random_bytes( 6 ) );
	$procs = array();
	foreach ( array( $a, $b ) as $n => $payload ) {
		$payload['token'] = $token;
		$payload['n']     = $n;
		$pipes            = array();
		$process          = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		t4_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	$stop = static function ( string $why ) use ( &$procs ): void {
		foreach ( $procs as $p ) {
			proc_terminate( $p[0] );
		}
		t4_check( false, $why );
	};
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t4_table( 'barrier' ) . '` WHERE k LIKE %s', 'ready:' . $token . ':%' ) ) ) {
		if ( microtime( true ) > $deadline ) {
			$stop( 'Los hijos no quedaron listos a tiempo.' );
		}
		foreach ( $procs as $p ) {
			if ( ! proc_get_status( $p[0] )['running'] ) {
				$stop( 'Un hijo terminó antes de la señal: ' . stream_get_contents( $p[1][2] ) );
			}
		}
		usleep( 20000 );
	}
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'go:' . $token, '1' ) );
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t4_table( 'barrier' ) . '` WHERE k LIKE %s', 'result:' . $token . ':%' ) ) ) {
		if ( microtime( true ) > $deadline ) {
			$stop( 'Los hijos no terminaron a tiempo.' );
		}
		usleep( 20000 );
	}
	$out = $wpdb->get_col( $wpdb->prepare( 'SELECT v FROM `' . t4_table( 'barrier' ) . '` WHERE k LIKE %s ORDER BY k', 'result:' . $token . ':%' ) );
	foreach ( $procs as $p ) {
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

/** Dos procesos registran la misma asistencia a la vez. @param string $prefix Prefijo. @param array<string,mixed> $s Pila. */
function t4_concurrent( string $prefix, array $s ): void {
	for ( $round = 0; $round < 5; ++$round ) {
		$w      = t4_workshop( time() + 3600 );
		$thread = t4_thread();
		$order  = t4_order( $thread, array( array( $w, 'sat', 2 ) ) );
		$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
		$payload = array(
			'token_code' => $token,
			'staff'      => 77,
			'team'       => 5,
		);
		$out = t4_race( $prefix, $payload, $payload );
		sort( $out );
		t4_check( array( 'duplicate', 'recorded' ) === $out, 'carrera ' . $round . ': un registro y un duplicado: ' . implode( ' | ', $out ) );
		t4_check( 1 === t4_att( $order ), 'carrera ' . $round . ': una sola fila de asistencia' );
	}
	echo "TAL04 dos procesos a la vez (5 rondas).\n";
}

// ------------------------------------------------------------------ arranque

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) || ! function_exists( 'sodium_crypto_secretbox' ) ) {
	fwrite( STDERR, "TAL04 requiere la configuración MySQL desechable autorizada y sodium.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "TAL04 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
try {
	t4_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Tal04Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		$s   = t4_stack();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'ready:' . $job['token'] . ':' . $job['n'], '1' ) );
		$deadline = microtime( true ) + 45;
		while ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . t4_table( 'barrier' ) . '` WHERE k = %s', 'go:' . $job['token'] ) ) ) {
			t4_check( microtime( true ) < $deadline, 'Sin señal de salida.' );
			usleep( 1000 );
		}
		$r = $s['check']->confirm( (string) $job['token_code'], (int) $job['staff'], (int) $job['team'] );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t4_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'result:' . $job['token'] . ':' . $job['n'], $r['status'] ) );
	} else {
		t4_check( 0 === (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl = array(
			"CREATE TABLE `{$prefix}tal04_posts` (id INT NOT NULL PRIMARY KEY, title VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL, settings TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal04_orders` (id INT NOT NULL PRIMARY KEY, thread VARCHAR(40) NOT NULL, team INT NOT NULL, paid TINYINT NOT NULL, status VARCHAR(20) NOT NULL, items TEXT NOT NULL, physical INT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal04_att` (order_id INT NOT NULL, workshop_id INT NOT NULL, slot_key VARCHAR(36) NOT NULL, staff INT NOT NULL, present INT NOT NULL, at_ts BIGINT NOT NULL, PRIMARY KEY (order_id, workshop_id, slot_key)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal04_kits` (workshop_id INT NOT NULL, slot_key VARCHAR(36) NOT NULL, json TEXT NOT NULL, PRIMARY KEY (workshop_id, slot_key)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal04_origin` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, cart_id VARCHAR(40) NOT NULL, version INT NOT NULL, text VARCHAR(255) NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal04_barrier` (k VARCHAR(80) NOT NULL PRIMARY KEY, v VARCHAR(80) NOT NULL) ENGINE=InnoDB",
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
			t4_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		$list = array(
			'checkin_normal'  => 't4_checkin_normal',
			'checkin_adverse' => 't4_checkin_adverse',
			'kit_normal'      => 't4_kit_normal',
			'kit_adverse'     => 't4_kit_adverse',
			'kits_admin'      => 't4_kits_admin',
			'page'            => 't4_page',
			'layers'          => 't4_layers',
		);
		foreach ( array( $list, array_reverse( $list, true ) ) as $pass => $scenarios ) {
			foreach ( $scenarios as $label => $function ) {
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$function( t4_stack() );
				echo 'TAL04 ' . $label . ( 0 === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		t4_concurrent( $prefix, t4_stack() );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'TAL04 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$tables = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables ? $tables->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
		}
		$left = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		if ( 0 !== $left ) {
			fwrite( STDERR, "TAL04 dejó {$left} tablas.\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "TAL04 OK\n";
}
exit( $exit );
