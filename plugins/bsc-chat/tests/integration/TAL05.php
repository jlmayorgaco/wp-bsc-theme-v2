<?php
/**
 * Asistencia y entrega de kit sin duplicar (TAL05).
 *
 * Carga el código REAL de `plugins/talleres/store.php` (cupos y horarios), el `BSC_DB_Lock` real, el esquema REAL del módulo con la
 * migración 027 y el libro de producción (`Module::workshop_ledger()`: transacción, registro de cambios y movimiento de inventario).
 * Son dobles solo WordPress y WooCommerce (publicaciones, pedidos y producto, con el inventario en una tabla real que se mueve con
 * SQL atómico y se deshace con la transacción) y la lectura del pedido de `WorkshopBookings`. Los procesos hijos de la carrera ven la
 * misma base que el padre. Datos sintéticos, sin red. Cada escenario crea su propio taller y su propia persona: la lista corre directa e
 * invertida y todas las tablas con prefijo propio se borran al final.
 *
 * Con `TAL05_MUTANT_DIR` carga las clases de ese directorio (la prueba de mutantes de la evidencia).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\WorkshopKits;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\QuoteCart;
use BSC\Chat\Application\Workshops\BuildSessionCart;
use BSC\Chat\Application\Workshops\CheckIn;
use BSC\Chat\Infrastructure\Db\Attendance;
use BSC\Chat\Module;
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
$mutant = getenv( 'TAL05_MUTANT_DIR' );
spl_autoload_register(
	static function ( string $class ) use ( $root, $mutant ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			if ( is_string( $mutant ) && '' !== $mutant && in_array( $class, array( CheckIn::class, Attendance::class, WorkshopKits::class, WorkshopPage::class ), true ) ) {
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

/** Superficie mínima de wpdb sobre una conexión real. */
final class Tal05Db {
	public string $last_error = '';
	public int $insert_id     = 0;
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public string $options;

	/** @param mysqli $connection Conexión aislada. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}

	/** @param bool $value Silenciar. */
	public function suppress_errors( bool $value = true ): bool {
		return false;
	}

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
class_alias( Tal05Db::class, 'wpdb' );

/** Tabla del doble. @param string $name Nombre lógico. */
function t5_table( string $name ): string {
	global $wpdb;
	return $wpdb->prefix . 'tal05_' . $name;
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
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, status FROM `' . t5_table( 'posts' ) . '` WHERE id = %d', $id ) );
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
	$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM `' . t5_table( 'posts' ) . '` WHERE id = %d', $id ) );
	return null === $json ? '' : json_decode( $json, true );
}

// Talleres real: reglas de cupos y horarios. Sus `add_action` son inertes.
require_once dirname( __DIR__, 4 ) . '/includes/class-bsc-db-lock.php';
require_once dirname( __DIR__, 4 ) . '/plugins/talleres/store.php';

// ------------------------------------------------------------------ dobles del chat

/** Pedido de tienda: lee de tablas del doble y de las filas reales de Talleres. */
final class Tal05Books implements WorkshopBookings {
	/** @param Tal05Db $db Base. */
	public function __construct( private Tal05Db $db ) {}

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
		$row = $this->db->get_row( $this->db->prepare( 'SELECT * FROM `' . t5_table( 'orders' ) . '` WHERE id = %d', $order_id ) );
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
final class Tal05Shop implements Catalog {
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

function t5_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}


/** @var int $t5_seq Contador de identificadores del padre. */
$t5_seq = 1000;

/** @param int $start Inicio de la sesión `sat` (segundos UTC; 0 sin hora). @param int $capacity Cupos. */
function t5_workshop( int $start, int $capacity = 8 ): int {
	global $wpdb, $t5_seq;
	$id   = ++$t5_seq;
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
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t5_table( 'posts' ) . '` (id, title, status, settings) VALUES (%d, %s, %s, %s)', $id, 'Taller de skincare ' . $id, 'publish', json_encode( $conf ) ) );
	return $id;
}

/** Pedido sintético con su plaza de Talleres. @param array<int,array{0:int,1:string,2:int}> $lines Taller, horario, personas. */
function t5_order( string $thread, array $lines, bool $paid = true, int $physical = 0, int $team = 5 ): int {
	global $wpdb, $t5_seq;
	$id = ++$t5_seq;
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t5_table( 'orders' ) . '` (id, thread, team, paid, status, items, physical) VALUES (%d, %s, %d, %d, %s, %s, %d)', $id, $thread, $team, $paid ? 1 : 0, $paid ? 'processing' : 'pending', json_encode( $lines ), $physical ) );
	foreach ( $lines as $line ) {
		++$t5_seq;
		$wpdb->insert(
			bsc_workshops_table(),
			array(
				'workshop_id'       => $line[0],
				'order_id'          => $id,
				'hold_until'        => 0,
				'slot_key'          => $line[1],
				'email_hash'        => hash( 'sha256', 'invitada-' . $t5_seq ),
				'name'              => 'Invitada Prueba',
				'email'             => 'invitada' . $t5_seq . '@example.test',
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
function t5_set( int $order, string $status ): void {
	global $wpdb;
	$wpdb->update( bsc_workshops_table(), array( 'status' => $status ), array( 'order_id' => $order ) );
}

/** @param int $order Pedido. @param bool $paid Pago. */
function t5_pay( int $order, bool $paid ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t5_table( 'orders' ) . '` SET paid = %d WHERE id = %d', $paid ? 1 : 0, $order ) );
}

/** Hilo nuevo. */
function t5_thread(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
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
function t5_race( string $prefix, array $a, array $b ): array {
	global $wpdb;
	$token = bin2hex( random_bytes( 6 ) );
	$procs = array();
	foreach ( array( $a, $b ) as $n => $payload ) {
		$payload['token'] = $token;
		$payload['n']     = $n;
		$pipes            = array();
		$process          = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, json_encode( $payload ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		t5_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	$stop = static function ( string $why ) use ( &$procs ): void {
		foreach ( $procs as $p ) {
			proc_terminate( $p[0] );
		}
		t5_check( false, $why );
	};
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t5_table( 'barrier' ) . '` WHERE k LIKE %s', 'ready:' . $token . ':%' ) ) ) {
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
	$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t5_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'go:' . $token, '1' ) );
	$deadline = microtime( true ) + 60;
	while ( 2 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . t5_table( 'barrier' ) . '` WHERE k LIKE %s', 'result:' . $token . ':%' ) ) ) {
		if ( microtime( true ) > $deadline ) {
			$stop( 'Los hijos no terminaron a tiempo.' );
		}
		usleep( 20000 );
	}
	$out = $wpdb->get_col( $wpdb->prepare( 'SELECT v FROM `' . t5_table( 'barrier' ) . '` WHERE k LIKE %s ORDER BY k', 'result:' . $token . ':%' ) );
	foreach ( $procs as $p ) {
		fclose( $p[1][0] );
		fclose( $p[1][1] );
		fclose( $p[1][2] );
		proc_close( $p[0] );
	}
	return $out;
}

// ------------------------------------------------------------------ dobles de WooCommerce y de WordPress que usa Module

/** Producto de WooCommerce con inventario en una tabla real: lo que `Module::workshop_ledger()` espera. */
final class Tal05Product {
	/** @param int $id Producto. @param bool $managed Gestiona inventario. @param bool $backorders Admite pedidos pendientes. */
	public function __construct( public int $id, private bool $managed, private bool $backorders ) {}

	/** Gestiona inventario. */
	public function managing_stock(): bool {
		return $this->managed;
	}

	/** Producto dueño del inventario. */
	public function get_stock_managed_by_id(): int {
		return $this->id;
	}

	/** Admite pedidos pendientes. */
	public function backorders_allowed(): bool {
		return $this->backorders;
	}
}

/** @var int $t5_stock_fail_after Si no es negativo, cada movimiento de inventario posterior a esa cuenta falla (interrupción simulada). */
$GLOBALS['t5_stock_fail_after'] = -1;
/** @var int $t5_stock_moves Movimientos de inventario hechos por el doble. */
$GLOBALS['t5_stock_moves'] = 0;
/** @var array<string,list<int>> Pedidos por correo de facturación. */
$GLOBALS['t5_orders_by_email'] = array();
/** @var list<array{0:string,1:mixed,2:int}> Ganchos que `Module` pide colgar. */
$GLOBALS['t5_hooks'] = array();

/** @param int $id Producto o variación. */
function wc_get_product( int $id ): Tal05Product|false {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT managed, backorders FROM `' . t5_table( 'stock' ) . '` WHERE id = %d', $id ) );
	return null === $row ? false : new Tal05Product( $id, 1 === (int) $row->managed, 1 === (int) $row->backorders );
}

/** Mismo contrato que WooCommerce: mueve el inventario con SQL atómico y devuelve el nivel resultante. @param Tal05Product $product Producto. @param int $qty Cantidad. @param string $op Operación. */
function wc_update_product_stock( Tal05Product $product, int $qty, string $op ): int|false {
	global $wpdb;
	++$GLOBALS['t5_stock_moves'];
	if ( $GLOBALS['t5_stock_fail_after'] >= 0 && $GLOBALS['t5_stock_moves'] > $GLOBALS['t5_stock_fail_after'] ) {
		throw new RuntimeException( 'interrupción simulada' );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE `' . t5_table( 'stock' ) . '` SET qty = qty ' . ( 'increase' === $op ? '+' : '-' ) . ' %d WHERE id = %d', $qty, $product->id ) );
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT qty FROM `' . t5_table( 'stock' ) . '` WHERE id = %d', $product->id ) );
}

/** @param array<string,mixed> $args Argumentos. @return list<int> */
function wc_get_orders( array $args ): array {
	if ( 'ids' !== ( $args['return'] ?? '' ) ) {
		return array();
	}
	return $GLOBALS['t5_orders_by_email'][ strtolower( (string) ( $args['billing_email'] ?? '' ) ) ] ?? array();
}

/** @param string $url URL. @param int $component Componente. */
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

/** @param string $path Ruta. @param string $scheme Esquema. */
function home_url( string $path = '', ?string $scheme = null ): string {
	return 'https://bsc.test' . $path;
}

/** @param int $id Publicación. */
function get_the_title( int $id ): string {
	return (string) get_post( $id )?->post_title;
}

/** @param string $hook Gancho. @param mixed $callback Función. @param int $priority Prioridad. @param int $args Argumentos. */
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['t5_hooks'][] = array( $hook, $callback, $priority );
	return true;
}

/** @param int $id Producto o variación. @param int $qty Existencias. @param bool $managed Gestiona. @param bool $backorders Pendientes. */
function t5_set_stock( int $id, int $qty, bool $managed = true, bool $backorders = false ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t5_table( 'stock' ) . '` (id, qty, managed, backorders) VALUES (%d, %d, %d, %d)', $id, $qty, $managed ? 1 : 0, $backorders ? 1 : 0 ) );
}

/** @param int $id Producto o variación. */
function t5_stock( int $id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT qty FROM `' . t5_table( 'stock' ) . '` WHERE id = %d', $id ) );
}

/** Existencias del kit estándar: mascarilla 101, sérum 201, pad 103. @param int $each Existencias de cada una. */
function t5_restock( int $each = 10 ): void {
	foreach ( array( 101, 201, 103 ) as $id ) {
		t5_set_stock( $id, $each );
	}
}

/** @return array{int,int,int} Existencias de 101, 201 y 103. */
function t5_levels(): array {
	return array( t5_stock( 101 ), t5_stock( 201 ), t5_stock( 103 ) );
}

/** Llama a un método estático privado de `Module`. @param string $method Método. @param mixed ...$args Argumentos. */
function t5_module( string $method, mixed ...$args ): mixed {
	return ( new ReflectionMethod( \BSC\Chat\Module::class, $method ) )->invoke( null, ...$args );
}

/** Deja `Module` como recién arrancado con Talleres encendido. */
function t5_reset_module( string $mode = 'simulation', string $flag = '1' ): void {
	putenv( 'BSC_CHAT_WORKSHOPS=' . $flag );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=tal05-clave-de-cifrado-de-prueba-0123456789' );
	foreach ( array( 'mode' => $mode, 'services' => array() ) as $name => $value ) {
		( new ReflectionProperty( \BSC\Chat\Module::class, $name ) )->setValue( null, $value );
	}
	$GLOBALS['t5_hooks'] = array();
}

/** Cambios del registro de auditoría. @param string $entity Entidad. @param string $reason Motivo. */
function t5_changes( string $entity = '', string $reason = '' ): int {
	global $wpdb;
	$sql = 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'bsc_chat_changes`';
	if ( '' !== $entity ) {
		$sql .= $wpdb->prepare( ' WHERE entity = %s AND reason = %s', $entity, $reason );
	}
	return (int) $wpdb->get_var( $sql );
}

/** @param string $table Tabla lógica `workshop_attendance` o `workshop_kit_delivery`. @param int $order Pedido. @return array<string,mixed>|null */
function t5_row( string $table, int $order ): ?array {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT * FROM `' . $wpdb->prefix . 'bsc_chat_' . $table . '` WHERE order_id = ' . $order, ARRAY_A );
	return $rows[0] ?? null;
}

/** @param string $table Tabla lógica. @param int $order Pedido. */
function t5_count( string $table, int $order = 0 ): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'bsc_chat_' . $table . '`' . ( $order > 0 ? ' WHERE order_id = ' . $order : '' ) );
}

/**
 * Pila de la ficha. Libro, inventario y registro de cambios son los de producción (`Module::workshop_ledger()`).
 *
 * @return array<string,mixed>
 */
function t5_stack( string $secret = 'tal05-secreto-de-prueba-0123456789', bool $reset = true ): array {
	global $wpdb;
	if ( $reset ) {
		t5_reset_module();
	}
	$clock  = new FixedClock( new DateTimeImmutable( '@' . time() ) );
	$flags  = new ArrayObject(
		array(
			'enabled'  => true,
			'may'      => true,
			'staff'    => array(
				'user' => 77,
				'team' => 5,
			),
			'can_kits' => true,
			'store_ok' => true,
			'limit'    => 1000,
			'hits'     => 0,
			'tickets'  => array( 900 ),
		)
	);
	$ledger = t5_module( 'workshop_ledger' );
	$books  = new Tal05Books( $wpdb );
	$shop   = new Tal05Shop();
	$check  = new CheckIn(
		$books,
		$clock,
		$secret,
		static fn(): bool => true === $flags['enabled'],
		static fn( int $user, int $team ): bool => true === $flags['may'] && 77 === $user && in_array( $team, array( 5, 9 ), true ),
		static fn( int $order, int $workshop, string $slot ): ?array => $ledger->find( $order, $workshop, $slot ),
		static fn( int $order, int $workshop, string $slot, int $staff, int $present, int $at ): bool => $ledger->claim( $order, $workshop, $slot, $staff, $present, $at )
	);
	$kits   = new WorkshopKits(
		$shop,
		static fn(): bool => true === $flags['can_kits'],
		static fn( string $nonce ): bool => 'nonce-ok' === $nonce,
		static function ( int $w, string $slot ) use ( $wpdb ): array {
			$json = $wpdb->get_var( $wpdb->prepare( 'SELECT json FROM `' . t5_table( 'kits' ) . '` WHERE workshop_id = %d AND slot_key = %s', $w, $slot ) );
			return null === $json ? array() : json_decode( $json, true );
		},
		static function ( int $w, string $slot, array $list ) use ( $wpdb, $flags ): bool {
			if ( true !== $flags['store_ok'] ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t5_table( 'kits' ) . '` (workshop_id, slot_key, json) VALUES (%d, %s, %s)', $w, $slot, (string) json_encode( $list ) ) );
			return true;
		},
		static fn( int $w, string $slot ): bool => isset( bsc_workshops_settings( $w )['slots'][ $slot ] ),
		static fn( int $product ): bool => in_array( $product, $flags['tickets'], true ),
		$check,
		$ledger,
		$clock,
		static fn( string $nonce ): bool => 'csrf-ok' === $nonce
	);
	$page   = new WorkshopPage(
		$check,
		static fn(): bool => true === $flags['enabled'],
		static fn(): array => $flags['staff'],
		static fn(): string => 'csrf-ok',
		static fn( string $nonce ): bool => 'csrf-ok' === $nonce,
		static function ( string $key ) use ( $flags ): bool {
			$flags['hits'] = $flags['hits'] + 1;
			return $flags['hits'] <= $flags['limit'];
		},
		'https://bsc.test/bsc-taller/',
		'https://bsc.test/wp-content/themes/x/plugins/bsc-chat/assets/css/customer.css',
		$kits
	);
	return compact( 'clock', 'flags', 'books', 'shop', 'check', 'kits', 'page', 'ledger' );
}

/**
 * Plaza lista para entregar: taller, pedido pagado, kit estándar guardado y asistencia registrada.
 *
 * @param array<string,mixed> $s Pila.
 * @return array{w:int,thread:string,order:int,token:string}
 */
function t5_ready( array $s, int $seats = 2, bool $attend = true ): array {
	$w      = t5_workshop( time() + 3600 );
	$thread = t5_thread();
	$order  = t5_order( $thread, array( array( $w, 'sat', $seats ) ) );
	$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
	t5_restock();
	$saved = $s['kits']->save( $w, 'sat', t5_rows(), 'nonce-ok' );
	t5_check( 'saved' === $saved['status'], 'el kit estándar se guarda: ' . $saved['reason'] );
	if ( $attend ) {
		$r = $s['check']->confirm( $token, 77, 5 );
		t5_check( 'recorded' === $r['status'], 'la asistencia se registra: ' . $r['status'] );
	}
	return array(
		'w'      => $w,
		'thread' => $thread,
		'order'  => $order,
		'token'  => $token,
	);
}

/** @return array<int,array<string,string>> Kit estándar: mascarilla x1, sérum 201 por persona, pad x2. */
function t5_rows(): array {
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

// ------------------------------------------------------------------ escenarios: asistencia

/** La asistencia es idempotente, trazable y solo del personal. @param array<string,mixed> $s Pila. */
function t5_attendance( array $s ): void {
	$w      = t5_workshop( time() + 3600 );
	$thread = t5_thread();
	$order  = t5_order( $thread, array( array( $w, 'sat', 3 ) ) );
	$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
	$before = t5_changes();
	$m0     = t5_changes( 'workshop_attendance', 'marked' );
	t5_check( 0 === t5_count( 'workshop_attendance', $order ), 'asistencia: nada registrado antes' );
	$first = $s['check']->confirm( $token, 77, 5, 2 );
	t5_check( 'recorded' === $first['status'] && 2 === $first['present'], 'asistencia: registra a dos de tres' );
	$row = t5_row( 'workshop_attendance', $order );
	t5_check( null !== $row && 77 === (int) $row['staff_id'] && (int) $row['marked_at'] === $first['at'] && 2 === (int) $row['present'] && null === $row['erased_at'], 'asistencia: guarda quién, cuándo y cuántas personas' );
	t5_check( $before + 1 === t5_changes() && $m0 + 1 === t5_changes( 'workshop_attendance', 'marked' ), 'asistencia: deja un solo cambio de auditoría' );
	global $wpdb;
	$audit = $wpdb->get_row( 'SELECT actor_id, team_id FROM `' . $wpdb->prefix . 'bsc_chat_changes` WHERE entity = \'workshop_attendance\' ORDER BY change_id DESC LIMIT 1' );
	t5_check( 77 === (int) $audit->actor_id && 1 === (int) $audit->team_id, 'asistencia: la auditoría nombra a quien marcó' );
	for ( $i = 0; $i < 4; ++$i ) {
		$again = $s['check']->confirm( $token, 77, 5, 3 );
		t5_check( 'duplicate' === $again['status'] && 2 === $again['present'] && $again['at'] === $first['at'], 'asistencia: repetir informa el registro original' );
	}
	t5_check( 1 === t5_count( 'workshop_attendance', $order ) && $before + 1 === t5_changes(), 'asistencia: repetir no duplica ni la fila ni la auditoría' );
	// El mismo registro desde otra pantalla (otra pila, mismo almacén).
	$other = t5_stack( 'tal05-secreto-de-prueba-0123456789', false );
	t5_check( 'duplicate' === $other['check']->confirm( $token, 77, 5 )['status'], 'asistencia: otra pantalla ve lo mismo' );
	// Interrupción: si falla el registro de cambios la asistencia tampoco queda a medias.
	$w2   = t5_workshop( time() + 3600 );
	$ord2 = t5_order( $thread, array( array( $w2, 'sat', 1 ) ) );
	$tok2 = (string) $s['check']->issue( $ord2, $thread, $w2, 'sat' );
	$wpdb->query( 'RENAME TABLE `' . $wpdb->prefix . 'bsc_chat_changes` TO `' . $wpdb->prefix . 'bsc_chat_changes_x`' );
	$broken = $s['check']->confirm( $tok2, 77, 5 );
	$wpdb->query( 'RENAME TABLE `' . $wpdb->prefix . 'bsc_chat_changes_x` TO `' . $wpdb->prefix . 'bsc_chat_changes`' );
	t5_check( 'failed' === $broken['status'] && 0 === t5_count( 'workshop_attendance', $ord2 ), 'asistencia: una interrupción no deja la asistencia a medias' );
	$retry = $s['check']->confirm( $tok2, 77, 5 );
	t5_check( 'recorded' === $retry['status'] && 1 === t5_count( 'workshop_attendance', $ord2 ), 'asistencia: reintentar después de la interrupción registra una vez: ' . $retry['status'] . ' ' . $retry['reason'] );
}

/** Quien no debe, nunca registra ni ve la plaza. @param array<string,mixed> $s Pila. */
function t5_adverse( array $s ): void {
	$flags  = $s['flags'];
	$w      = t5_workshop( time() + 3600 );
	$thread = t5_thread();
	$order  = t5_order( $thread, array( array( $w, 'sat', 2 ) ) );
	$token  = (string) $s['check']->issue( $order, $thread, $w, 'sat' );
	$base   = t5_changes();
	$none   = static function ( string $why ) use ( $order, $base ): void {
		t5_check( 0 === t5_count( 'workshop_attendance', $order ) && 0 === t5_count( 'workshop_kit_delivery', $order ) && $base === t5_changes(), 'adverso (' . $why . '): sin asistencia, sin kit y sin auditoría' );
	};
	$flags['may'] = false;
	$denied       = $s['check']->confirm( $token, 77, 5 );
	t5_check( 'denied' === $denied['status'] && '' === $denied['title'], 'adverso: sin permiso no se revela nada' );
	t5_check( 'denied' === $s['check']->resolve( $token, 77, 5 )['status'] && 'denied' === $s['kits']->act( 'deliver', $token, 77, 5, 'csrf-ok' )['status'], 'adverso: ni resolver ni entregar sin permiso' );
	$none( 'sin permiso' );
	$flags['may'] = true;
	t5_check( 'denied' === $s['check']->confirm( $token, 78, 5 )['status'] && 'denied' === $s['check']->confirm( $token, 77, 6 )['status'], 'adverso: otra persona u otro equipo' );
	// Un código alterado, truncado o de otro taller (otro pedido) no abre nada.
	$flip = $token;
	$flip[ 20 ] = 'A' === $flip[ 20 ] ? 'B' : 'A';
	foreach ( array( $flip, substr( $token, 0, 59 ), $token . 'x', '', 'basura' ) as $bad ) {
		t5_check( 'invalid' === $s['check']->confirm( $bad, 77, 5 )['status'] && 'invalid' === $s['check']->resolve( $bad, 77, 5 )['status'], 'adverso: código alterado' );
		t5_check( 'invalid' === $s['kits']->act( 'deliver', $bad, 77, 5, 'csrf-ok' )['status'], 'adverso: el kit no se entrega con un código alterado' );
	}
	$none( 'código alterado' );
	$secret = t5_stack( 'otro-secreto-de-prueba-0123456789-abc', false );
	t5_check( 'invalid' === $secret['check']->confirm( $token, 77, 5 )['status'], 'adverso: un código firmado con otra clave no vale' );
	$none( 'otra clave' );
	// Pedido de otro equipo: el código existe pero no es de este equipo.
	$foreign = t5_order( $thread, array( array( $w, 'sat', 1 ) ), true, 0, 9 );
	$ftoken  = (string) $s['check']->issue( $foreign, $thread, $w, 'sat' );
	t5_check( 'invalid' === $s['check']->confirm( $ftoken, 77, 5 )['status'], 'adverso: pedido de otro equipo' );
	// Sin pago, cancelada, con la espera sin confirmar.
	t5_pay( $order, false );
	t5_check( 'not_confirmed' === $s['check']->confirm( $token, 77, 5 )['status'] && 'not_confirmed' === $s['kits']->act( 'deliver', $token, 77, 5, 'csrf-ok' )['status'], 'adverso: sin pago' );
	t5_pay( $order, true );
	t5_set( $order, 'cancelled' );
	t5_check( 'not_confirmed' === $s['check']->confirm( $token, 77, 5 )['status'], 'adverso: plaza cancelada' );
	t5_set( $order, 'confirmed' );
	$none( 'sin pago o cancelada' );
	// Caducado: fuera de la ventana de la sesión. No registra y por tanto tampoco entrega.
	$old  = t5_workshop( time() - 20 * 3600 );
	$ord3 = t5_order( $thread, array( array( $old, 'sat', 1 ) ) );
	$tok3 = (string) $s['check']->issue( $ord3, $thread, $old, 'sat' );
	$late = $s['check']->confirm( $tok3, 77, 5 );
	t5_check( 'outside_window' === $late['status'] && 'too_late' === $late['reason'], 'adverso: el código de una sesión pasada no registra' );
	$soon = t5_workshop( time() + 30 * 3600 );
	$ord4 = t5_order( $thread, array( array( $soon, 'sat', 1 ) ) );
	t5_check( 'too_early' === $s['check']->confirm( (string) $s['check']->issue( $ord4, $thread, $soon, 'sat' ), 77, 5 )['reason'], 'adverso: demasiado pronto' );
	t5_check( 'no_attendance' === $s['kits']->act( 'deliver', $tok3, 77, 5, 'csrf-ok' )['status'] && 0 === t5_count( 'workshop_kit_delivery', $ord3 ), 'adverso: sin asistencia no hay entrega' );
	// Código de un taller no sirve para otro: cada código lleva su taller y horario cifrados.
	$w2  = t5_workshop( time() + 3600 );
	$o2  = t5_order( t5_thread(), array( array( $w2, 'sat', 1 ) ) );
	$t2  = (string) $s['check']->issue( $o2, (string) $s['books']->order( $o2 )['thread_id'], $w2, 'sat' );
	$res = $s['check']->resolve( $t2, 77, 5 );
	t5_check( 'ok' === $res['status'] && $w2 === $res['workshop'] && $o2 === $res['order'] && $order !== $res['order'], 'adverso: cada código identifica su propia plaza' );
	// El hilo ajeno no emite.
	t5_check( null === $s['check']->issue( $order, t5_thread(), $w, 'sat' ) && null === $s['check']->issue( $order, $thread, $w2, 'sat' ), 'adverso: no se emite código a otro hilo ni para otro taller' );
	// Apagado.
	$flags['enabled'] = false;
	t5_check( 'off' === $s['check']->confirm( $token, 77, 5 )['status'] && 'off' === $s['check']->resolve( $token, 77, 5 )['status'], 'adverso: apagado' );
	$flags['enabled'] = true;
	t5_check( 0 === t5_count( 'workshop_attendance', $order ), 'adverso: al final, la plaza sigue sin asistencia' );
}

// ------------------------------------------------------------------ escenarios: kit

/** Entrega una sola vez, descuenta por WooCommerce y se corrige. @param array<string,mixed> $s Pila. */
function t5_kit_normal( array $s ): void {
	$p = t5_ready( $s );
	t5_check( array( 10, 10, 10 ) === t5_levels(), 'kit: existencias de partida' );
	$changes = t5_changes();
	$d0      = t5_changes( 'workshop_kit', 'delivered' );
	$r0      = t5_changes( 'workshop_kit', 'reverted' );
	$state   = $s['kits']->state( $p['token'], 77, 5 );
	t5_check( 'ok' === $state['status'] && $state['attended'] && 2 === $state['present'] && $state['configured'] && 'pending' === $state['kit'], 'kit: estado antes de entregar' );
	$first = $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' );
	t5_check( 'delivered' === $first['status'] && 1 === $first['times'] && 2 === $first['present'], 'kit: se entrega: ' . $first['status'] );
	t5_check( array( 9, 8, 8 ) === t5_levels(), 'kit: descuenta 1 mascarilla, 2 sérums (por persona) y 2 pads: ' . implode( ',', t5_levels() ) );
	$row = t5_row( 'workshop_kit_delivery', $p['order'] );
	t5_check( null !== $row && 'delivered' === $row['state'] && 77 === (int) $row['delivered_by'] && (int) $row['delivered_at'] > 0 && null === $row['reverted_by'], 'kit: guarda quién y cuándo' );
	t5_check( $changes + 1 === t5_changes() && $d0 + 1 === t5_changes( 'workshop_kit', 'delivered' ), 'kit: una sola entrada de auditoría' );
	for ( $i = 0; $i < 3; ++$i ) {
		$again = $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' );
		t5_check( 'duplicate' === $again['status'], 'kit: repetir es duplicado' );
	}
	t5_check( array( 9, 8, 8 ) === t5_levels() && $changes + 1 === t5_changes() && 1 === t5_count( 'workshop_kit_delivery', $p['order'] ), 'kit: repetir no descuenta ni audita otra vez' );
	t5_check( 'delivered' === $s['kits']->state( $p['token'], 77, 5 )['kit'], 'kit: el estado dice entregado' );

	// Corregir: el kit cambió después de entregar, pero se devuelve lo que se descontó (instantánea).
	$s['kits']->save( $p['w'], 'sat', array( array( 'product_id' => '103', 'quantity' => '5' ) ), 'nonce-ok' );
	$undo = $s['kits']->act( 'revert', $p['token'], 77, 5, 'csrf-ok' );
	t5_check( 'reverted' === $undo['status'] && array( 10, 10, 10 ) === t5_levels(), 'kit: corregir devuelve exactamente lo descontado: ' . implode( ',', t5_levels() ) );
	t5_check( 'not_delivered' === $s['kits']->act( 'revert', $p['token'], 77, 5, 'csrf-ok' )['status'] && array( 10, 10, 10 ) === t5_levels(), 'kit: corregir dos veces no devuelve dos veces' );
	t5_check( $r0 + 1 === t5_changes( 'workshop_kit', 'reverted' ) && 'reverted' === t5_row( 'workshop_kit_delivery', $p['order'] )['state'], 'kit: la corrección queda auditada' );
	$row = t5_row( 'workshop_kit_delivery', $p['order'] );
	t5_check( 77 === (int) $row['reverted_by'] && (int) $row['reverted_at'] > 0, 'kit: la corrección guarda quién y cuándo' );
	// Tras corregir se puede entregar de nuevo (con el kit vigente), una vez.
	$redo = $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' );
	t5_check( 'delivered' === $redo['status'] && 2 === $redo['times'] && array( 10, 10, 5 ) === t5_levels(), 'kit: nueva entrega tras corregir: ' . implode( ',', t5_levels() ) );
	t5_check( 'duplicate' === $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' )['status'] && array( 10, 10, 5 ) === t5_levels(), 'kit: y vuelve a ser una sola' );
	// Productos sin inventario gestionado: se entregan sin tocar nada, y corregir tampoco lo toca.
	$q = t5_ready( $s, 1 );
	t5_set_stock( 101, 7, false );
	$un = $s['kits']->act( 'deliver', $q['token'], 77, 5, 'csrf-ok' );
	t5_check( 'delivered' === $un['status'] && 7 === t5_stock( 101 ) && 9 === t5_stock( 201 ), 'kit: lo que no gestiona inventario no se descuenta' );
	t5_check( 'reverted' === $s['kits']->act( 'revert', $q['token'], 77, 5, 'csrf-ok' )['status'] && 7 === t5_stock( 101 ) && 10 === t5_stock( 201 ), 'kit: ni se devuelve' );
}

/** Fallos de la entrega: nada a medias. @param array<string,mixed> $s Pila. */
function t5_kit_adverse( array $s ): void {
	global $wpdb;
	$flags = $s['flags'];
	$p     = t5_ready( $s );
	$base  = t5_changes();
	$same  = static function ( string $why ) use ( $p, $base ): void {
		t5_check( array( 10, 10, 10 ) === t5_levels() && 0 === t5_count( 'workshop_kit_delivery', $p['order'] ) && $base === t5_changes(), 'kit adverso (' . $why . '): inventario, fila y auditoría intactos: ' . implode( ',', t5_levels() ) );
	};
	// Desafío y permiso.
	t5_check( 'csrf' === $s['kits']->act( 'deliver', $p['token'], 77, 5, 'malo' )['reason'] && 'csrf' === $s['kits']->act( 'revert', $p['token'], 77, 5, '' )['reason'], 'kit adverso: sin desafío válido' );
	$flags['may'] = false;
	t5_check( 'denied' === $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' )['status'] && 'denied' === $s['kits']->state( $p['token'], 77, 5 )['status'], 'kit adverso: sin permiso' );
	$flags['may'] = true;
	t5_check( 'off' === $s['kits']->act( 'borrar', $p['token'], 77, 5, 'csrf-ok' )['status'], 'kit adverso: una operación desconocida no hace nada' );
	$same( 'desafío y permiso' );
	// Sin asistencia.
	$n = t5_ready( $s, 2, false );
	t5_check( 'no_attendance' === $s['kits']->act( 'deliver', $n['token'], 77, 5, 'csrf-ok' )['status'] && 0 === t5_count( 'workshop_kit_delivery', $n['order'] ) && array( 10, 10, 10 ) === t5_levels(), 'kit adverso: sin asistencia no entrega' );
	$state = $s['kits']->state( $n['token'], 77, 5 );
	t5_check( ! $state['attended'] && 'pending' === $state['kit'], 'kit adverso: el estado sin asistencia' );
	// Sin kit curado.
	$w2 = t5_workshop( time() + 3600 );
	$o2 = t5_order( t5_thread(), array( array( $w2, 'sat', 1 ) ) );
	$k2 = (string) $s['check']->issue( $o2, (string) $s['books']->order( $o2 )['thread_id'], $w2, 'sat' );
	$s['check']->confirm( $k2, 77, 5 );
	t5_check( 'no_kit' === $s['kits']->act( 'deliver', $k2, 77, 5, 'csrf-ok' )['status'] && 'none' === $s['kits']->state( $k2, 77, 5 )['kit'], 'kit adverso: sesión sin kit' );
	// Producto desaparecido del catálogo (guardado por fuera de la pantalla).
	$wpdb->query( $wpdb->prepare( 'REPLACE INTO `' . t5_table( 'kits' ) . '` (workshop_id, slot_key, json) VALUES (%d, %s, %s)', $w2, 'sat', json_encode( array( array( 'ref' => 'k1', 'product_id' => 999, 'variation_id' => null, 'variant_key' => null, 'quantity' => 1, 'per_seat' => false ) ) ) ) );
	t5_check( 'unknown_product' === $s['kits']->act( 'deliver', $k2, 77, 5, 'csrf-ok' )['status'] && 0 === t5_count( 'workshop_kit_delivery', $o2 ), 'kit adverso: producto que la tienda ya no conoce' );
	// Inventario insuficiente: se deshace todo, incluso lo que ya se había descontado de las líneas anteriores.
	$base = t5_changes();
	t5_set_stock( 103, 1 );
	$out = $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' );
	t5_check( 'out_of_stock' === $out['status'] && array( 10, 10, 1 ) === t5_levels() && 0 === t5_count( 'workshop_kit_delivery', $p['order'] ) && $base === t5_changes(), 'kit adverso: sin inventario no entrega ni descuenta: ' . implode( ',', t5_levels() ) );
	t5_check( 'pending' === $s['kits']->state( $p['token'], 77, 5 )['kit'], 'kit adverso: sigue pendiente' );
	// Con pedidos pendientes admitidos, entrega aunque el nivel quede negativo; corregir lo devuelve.
	t5_set_stock( 103, 1, true, true );
	t5_check( 'delivered' === $s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' )['status'] && -1 === t5_stock( 103 ), 'kit adverso: con pedidos pendientes admitidos' );
	t5_check( 'reverted' === $s['kits']->act( 'revert', $p['token'], 77, 5, 'csrf-ok' )['status'] && 1 === t5_stock( 103 ), 'kit adverso: y se corrige' );
	// Interrupción a mitad del descuento: la transacción se deshace entera y reintentar funciona una vez.
	$q = t5_ready( $s );
	$GLOBALS['t5_stock_moves']      = 0;
	$GLOBALS['t5_stock_fail_after'] = 1;
	$broken                         = $s['kits']->act( 'deliver', $q['token'], 77, 5, 'csrf-ok' );
	$GLOBALS['t5_stock_fail_after'] = -1;
	t5_check( 'failed' === $broken['status'] && array( 10, 10, 10 ) === t5_levels() && 0 === t5_count( 'workshop_kit_delivery', $q['order'] ), 'kit adverso: una interrupción a mitad no descuenta nada: ' . implode( ',', t5_levels() ) );
	$ok = $s['kits']->act( 'deliver', $q['token'], 77, 5, 'csrf-ok' );
	t5_check( 'delivered' === $ok['status'] && 1 === $ok['times'] && array( 9, 8, 8 ) === t5_levels(), 'kit adverso: reintentar tras la interrupción entrega una vez' );
	// Interrupción en la corrección: sigue entregado y el inventario no cambia.
	$GLOBALS['t5_stock_moves']      = 0;
	$GLOBALS['t5_stock_fail_after'] = 1;
	$bad                            = $s['kits']->act( 'revert', $q['token'], 77, 5, 'csrf-ok' );
	$GLOBALS['t5_stock_fail_after'] = -1;
	t5_check( 'failed' === $bad['status'] && 'delivered' === t5_row( 'workshop_kit_delivery', $q['order'] )['state'] && array( 9, 8, 8 ) === t5_levels(), 'kit adverso: una interrupción al corregir no deja nada a medias' );
	t5_check( 'reverted' === $s['kits']->act( 'revert', $q['token'], 77, 5, 'csrf-ok' )['status'] && array( 10, 10, 10 ) === t5_levels(), 'kit adverso: reintentar la corrección' );
	// Producto sin fila de inventario (tienda caída): falla limpio.
	$wpdb->query( 'DELETE FROM `' . t5_table( 'stock' ) . '` WHERE id = 201' );
	$r = t5_ready( $s );
	$wpdb->query( 'DELETE FROM `' . t5_table( 'stock' ) . '` WHERE id = 201' );
	t5_check( 'failed' === $s['kits']->act( 'deliver', $r['token'], 77, 5, 'csrf-ok' )['status'] && 0 === t5_count( 'workshop_kit_delivery', $r['order'] ) && 10 === t5_stock( 101 ), 'kit adverso: producto sin existencias registradas' );
	t5_restock();
	// El kit no es la entrada al taller: no se puede curar así.
	t5_check( 'ticket' === $s['kits']->save( $p['w'], 'sat', array( array( 'product_id' => '900', 'quantity' => '1' ) ), 'nonce-ok' )['reason'], 'kit adverso: la entrada no es kit' );
}

// ------------------------------------------------------------------ escenarios: página

/** Todo el recorrido del personal por la página. @param array<string,mixed> $s Pila. */
function t5_page( array $s ): void {
	$flags  = $s['flags'];
	$page   = $s['page'];
	$p      = t5_ready( $s, 2, false );
	$token  = $p['token'];
	$origin = array(
		'origin'         => 'https://bsc.test',
		'sec-fetch-site' => 'same-origin',
	);
	$post   = static fn( string $action, string $csrf = 'csrf-ok' ): array => array(
		'code'   => $token,
		'csrf'   => $csrf,
		'action' => $action,
	);
	// Rutas.
	t5_check( '' === \BSC\Chat\Module::workshop_route_code( '/bsc-taller/' ) && '' === \BSC\Chat\Module::workshop_route_code( '/bsc-taller' ) && $token === \BSC\Chat\Module::workshop_route_code( '/bsc-taller/' . $token ) && null === \BSC\Chat\Module::workshop_route_code( '/otra/' . $token ) && null === \BSC\Chat\Module::workshop_route_code( '/bsc-taller/corto' ) && null === \BSC\Chat\Module::workshop_route_code( '/bsc-tallerx/' ), 'página: la ruta limpia y la ruta con código' );
	// El público ve el taller, nunca los botones.
	$flags['staff'] = array( 'user' => 0, 'team' => 0 );
	$view = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t5_check( 200 === $view['status'] && ! str_contains( $view['body'], '<form' ) && ! str_contains( $view['body'], 'kit' ) && ! str_contains( $view['body'], 'Entregar' ), 'página: el público no ve formularios de kit' );
	foreach ( array( 'attend', 'kit', 'kit_revert' ) as $action ) {
		$denied = $page->handle( 'POST', '', $post( $action ), $origin, 'c1' );
		t5_check( 403 === $denied['status'] && 0 === t5_count( 'workshop_attendance', $p['order'] ) && 0 === t5_count( 'workshop_kit_delivery', $p['order'] ), 'página: sin sesión de personal no se puede «' . $action . '»' );
	}
	// Personal: ve asistencia primero; el kit solo después de asistir.
	$flags['staff'] = array( 'user' => 77, 'team' => 5 );
	$g1 = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t5_check( str_contains( $g1['body'], 'Registrar asistencia' ) && ! str_contains( $g1['body'], 'Entregar kit' ), 'página: antes de asistir solo ofrece registrar' );
	t5_check( 409 === $page->handle( 'POST', '', $post( 'kit' ), $origin, 'c1' )['status'] && 0 === t5_count( 'workshop_kit_delivery', $p['order'] ) && array( 10, 10, 10 ) === t5_levels(), 'página: entregar sin asistencia no hace nada' );
	// Desafío y origen.
	t5_check( 403 === $page->handle( 'POST', '', $post( 'attend', 'x' ), $origin, 'c1' )['status'] && 403 === $page->handle( 'POST', '', $post( 'kit', 'x' ), $origin, 'c1' )['status'], 'página: desafío malo' );
	t5_check( 403 === $page->handle( 'POST', '', $post( 'kit' ), array( 'sec-fetch-site' => 'cross-site' ), 'c1' )['status'] && 403 === $page->handle( 'POST', '', $post( 'kit' ), array( 'origin' => 'https://malo.test' ), 'c1' )['status'], 'página: otro origen' );
	t5_check( 0 === t5_count( 'workshop_attendance', $p['order'] ), 'página: los rechazos no registran' );
	// Asistencia por la página (sin acción explícita también: compatible con TAL04).
	$a = $page->handle( 'POST', '', $post( 'attend' ), $origin, 'c1' );
	t5_check( 200 === $a['status'] && str_contains( $a['body'], 'Asistencia registrada' ), 'página: registra' );
	$a2 = $page->handle( 'POST', '', array( 'code' => $token, 'csrf' => 'csrf-ok' ), $origin, 'c1' );
	t5_check( 200 === $a2['status'] && str_contains( $a2['body'], 'ya estaba registrada' ) && 1 === t5_count( 'workshop_attendance', $p['order'] ), 'página: el segundo registro es duplicado' );
	$g2 = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t5_check( str_contains( $g2['body'], 'Asistencia registrada: 2' ) && str_contains( $g2['body'], 'Entregar kit' ) && ! str_contains( $g2['body'], 'Registrar asistencia' ), 'página: tras asistir ofrece entregar el kit' );
	// Kit.
	$k = $page->handle( 'POST', '', $post( 'kit' ), $origin, 'c1' );
	t5_check( 200 === $k['status'] && str_contains( $k['body'], 'Kit entregado.' ) && array( 9, 8, 8 ) === t5_levels(), 'página: entrega el kit' );
	$k2 = $page->handle( 'POST', '', $post( 'kit' ), $origin, 'c1' );
	t5_check( 200 === $k2['status'] && str_contains( $k2['body'], 'ya estaba entregado' ) && array( 9, 8, 8 ) === t5_levels(), 'página: segunda entrega, duplicado' );
	$g3 = $page->handle( 'GET', $token, array(), array(), 'c1' );
	t5_check( str_contains( $g3['body'], 'Kit entregado.' ) && str_contains( $g3['body'], 'Corregir entrega' ) && ! str_contains( $g3['body'], '>Entregar kit<' ), 'página: tras entregar ofrece corregir, no entregar' );
	foreach ( array( $g1, $g2, $g3, $k, $a ) as $reply ) {
		foreach ( array( 'Invitada', 'example.test', $p['thread'], 'Sérum' ) as $needle ) {
			t5_check( ! str_contains( $reply['body'], $needle ), 'página: no muestra «' . $needle . '»' );
		}
		t5_check( 'no-store, max-age=0' === $reply['headers']['Cache-Control'], 'página: sin caché' );
	}
	$u = $page->handle( 'POST', '', $post( 'kit_revert' ), $origin, 'c1' );
	t5_check( 200 === $u['status'] && str_contains( $u['body'], 'Entrega corregida' ) && array( 10, 10, 10 ) === t5_levels(), 'página: corrige' );
	t5_check( str_contains( $page->handle( 'POST', '', $post( 'kit_revert' ), $origin, 'c1' )['body'], 'no estaba entregado' ), 'página: corregir otra vez no hace nada' );
	// Sin kit en la sesión.
	$w2 = t5_workshop( time() + 3600 );
	$o2 = t5_order( t5_thread(), array( array( $w2, 'sat', 1 ) ) );
	$k3 = (string) $s['check']->issue( $o2, (string) $s['books']->order( $o2 )['thread_id'], $w2, 'sat' );
	$page->handle( 'POST', '', array( 'code' => $k3, 'csrf' => 'csrf-ok' ), $origin, 'c1' );
	$g4 = $page->handle( 'GET', $k3, array(), array(), 'c1' );
	t5_check( str_contains( $g4['body'], 'no tiene kit' ) && ! str_contains( $g4['body'], 'Entregar kit' ), 'página: sesión sin kit' );
	// Código inválido en POST de kit: 404 y nada escrito.
	t5_check( 404 === $page->handle( 'POST', '', array( 'code' => 'basura', 'csrf' => 'csrf-ok', 'action' => 'kit' ), $origin, 'c1' )['status'], 'página: código inválido en kit' );
	// Sin la entrega del kit conectada, la página sigue siendo la de TAL04.
	$bare = new WorkshopPage( $s['check'], static fn(): bool => true, static fn(): array => $flags['staff'], static fn(): string => 'csrf-ok', static fn( string $n ): bool => 'csrf-ok' === $n, static fn(): bool => true, 'https://bsc.test/bsc-taller/', 'https://bsc.test/c.css' );
	$bg = $bare->handle( 'GET', $token, array(), array(), 'c1' );
	t5_check( str_contains( $bg['body'], 'Registrar asistencia' ) && ! str_contains( $bg['body'], 'kit' ), 'página: sin kit conectado solo registra asistencia' );
}

// ------------------------------------------------------------------ escenarios: privacidad

/** Exportación y borrado de la titular, por la misma vía que usa WordPress. @param array<string,mixed> $s Pila. */
function t5_privacy( array $s ): void {
	$a  = t5_ready( $s );
	$s['kits']->act( 'deliver', $a['token'], 77, 5, 'csrf-ok' );
	$b  = t5_ready( $s, 1 );
	$s['kits']->act( 'deliver', $b['token'], 77, 5, 'csrf-ok' );
	$levels = t5_levels();
	$GLOBALS['t5_orders_by_email'] = array(
		'titular@example.test' => array( $a['order'] ),
		'otra@example.test'    => array( $b['order'] ),
		'nadie@example.test'   => array(),
	);
	$rows = t5_module( 'privacy_web_contacts', 'titular@example.test', false );
	$text = json_encode( $rows );
	t5_check( 2 === count( $rows ) && str_contains( $text, 'Asistencia a taller' ) && str_contains( $text, 'Kit de taller' ) && str_contains( $text, 'Taller de skincare' ), 'privacidad: exporta asistencia y kit de la titular: ' . $text );
	t5_check( ! str_contains( $text, (string) $b['order'] ) && ! str_contains( $text, $b['thread'] ), 'privacidad: no exporta lo de otra persona' );
	t5_check( ! str_contains( $text, 'staff' ) && ! str_contains( $text, 'personal' ), 'privacidad: no expone a quien marcó' );
	t5_check( array() === t5_module( 'privacy_web_contacts', 'nadie@example.test', false ) && array() === t5_module( 'privacy_web_contacts', 'no-es-correo', false ), 'privacidad: sin pedidos no hay nada' );
	$erased = t5_module( 'privacy_web_contacts', 'titular@example.test', true );
	t5_check( 2 === count( $erased ) && '' === $erased[0]['value'], 'privacidad: borra las dos filas' );
	t5_check( null !== t5_row( 'workshop_attendance', $a['order'] )['erased_at'] && null !== t5_row( 'workshop_kit_delivery', $a['order'] )['erased_at'], 'privacidad: queda marcado como borrado' );
	t5_check( array() === t5_module( 'privacy_web_contacts', 'titular@example.test', false ), 'privacidad: ya no se exporta' );
	t5_check( 2 === count( t5_module( 'privacy_web_contacts', 'otra@example.test', false ) ), 'privacidad: lo de otra persona sigue ahí' );
	t5_check( 0 === count( t5_module( 'privacy_web_contacts', 'titular@example.test', true ) ), 'privacidad: borrar otra vez no encuentra nada' );
	// El código ya usado no registra ni entrega de nuevo después del borrado.
	t5_check( 'duplicate' === $s['check']->confirm( $a['token'], 77, 5 )['status'] && 'duplicate' === $s['kits']->act( 'deliver', $a['token'], 77, 5, 'csrf-ok' )['status'] && $levels === t5_levels() && 1 === t5_count( 'workshop_attendance', $a['order'] ), 'privacidad: el borrado conserva la clave de deduplicación' );
	// Ningún dato personal en la tabla: solo pedido, taller, horario, cifras y tiempos.
	global $wpdb;
	$cols = $wpdb->get_col( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'' . $wpdb->prefix . 'bsc_chat_workshop_attendance\' ORDER BY ORDINAL_POSITION' );
	t5_check( array( 'order_id', 'workshop_id', 'slot_key', 'present', 'staff_id', 'marked_at', 'erased_at' ) === $cols, 'privacidad: columnas de la tabla de asistencia: ' . implode( ',', $cols ) );
}

// ------------------------------------------------------------------ escenarios: cableado y capas

/** Lo que `Module` cuelga, con la bandera y sin ella, y lo que ninguna otra capa puede tocar. @param array<string,mixed> $s Pila. */
function t5_wiring( array $s ): void {
	$on = static function ( string $mode, string $flag ): array {
		t5_reset_module( $mode, $flag );
		t5_module( 'connect_workshop_attendance' );
		t5_module( 'connect_workshop_attendance' );
		return array_map( static fn( array $hook ): string => $hook[0] . ':' . $hook[2], $GLOBALS['t5_hooks'] );
	};
	t5_check( array( 'template_redirect:0', 'admin_menu:31' ) === $on( 'simulation', '1' ), 'cableado: con la bandera cuelga la página y la pantalla, una vez' );
	t5_check( array() === $on( 'simulation', '0' ) && array() === $on( 'off', '1' ), 'cableado: apagado no cuelga nada' );
	$callbacks = array();
	t5_reset_module();
	t5_module( 'connect_workshop_attendance' );
	foreach ( $GLOBALS['t5_hooks'] as $hook ) {
		$callbacks[] = $hook[1];
	}
	t5_check( array( array( \BSC\Chat\Module::class, 'serve_workshop_page' ), array( \BSC\Chat\Module::class, 'workshop_admin_menu' ) ) === $callbacks, 'cableado: los ganchos apuntan a Module' );
	// Fuera de la ruta, la petición no se toca ni se construye nada.
	$_SERVER['REQUEST_URI'] = '/tienda/';
	ob_start();
	\BSC\Chat\Module::serve_workshop_page();
	t5_check( '' === ob_get_clean(), 'cableado: fuera de la ruta no responde' );
	unset( $_SERVER['REQUEST_URI'] );
	// La migración la acepta el descubridor real y es aditiva.
	$found = \BSC\Chat\Infrastructure\Db\Schema::discover_migrations( dirname( __DIR__, 2 ), array() );
	t5_check( ! isset( $found['rejected']['027_workshop_attendance.php'] ) && isset( $found['templates']['workshop_attendance'], $found['templates']['workshop_kit_delivery'] ), 'cableado: el descubridor acepta la migración 027' );
	$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/migrations/027_workshop_attendance.php' );
	t5_check( ! preg_match( '/\b(DROP|DELETE|TRUNCATE|ALTER|FOREIGN KEY)\b/i', $src ), 'cableado: la migración solo crea' );
	// Ninguna otra pieza (IA, asistente, campo de pruebas, rutas REST) toca la asistencia ni el kit.
	$allowed = array( 'Module.php', 'Admin/WorkshopKits.php', 'Http/WorkshopPage.php', 'Infrastructure/Db/Attendance.php', 'Application/Workshops/CheckIn.php' );
	$base    = dirname( __DIR__, 2 ) . '/src';
	$hits    = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$rel = str_replace( '\\', '/', substr( (string) $file, strlen( $base ) + 1 ) );
		if ( ! str_ends_with( $rel, '.php' ) || in_array( $rel, $allowed, true ) ) {
			continue;
		}
		if ( 1 === preg_match( '/(use\s+BSC\\\\Chat\\\\(Admin\\\\WorkshopKits|Http\\\\WorkshopPage|Infrastructure\\\\Db\\\\Attendance|Application\\\\Workshops\\\\CheckIn)|new\s+(CheckIn|WorkshopKits|WorkshopPage|Attendance)\b|workshop_attendance|workshop_kit_delivery|->deliver_kit|->revert_kit)/', (string) file_get_contents( (string) $file ) ) ) {
			$hits[] = $rel;
		}
	}
	t5_check( array() === $hits, 'cableado: nadie más nombra la asistencia ni el kit: ' . implode( ',', $hits ) );
	foreach ( glob( dirname( __DIR__, 2 ) . '/routes/*.php' ) as $route ) {
		t5_check( ! preg_match( '/workshop_attendance|workshop_kit|bsc-taller/i', (string) file_get_contents( $route ) ), 'cableado: ninguna ruta REST (donde actúa el asistente) toca la asistencia: ' . basename( $route ) );
	}
	$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
	t5_check( 1 === substr_count( $module, "add_action( 'template_redirect', array( self::class, 'serve_workshop_page' ), 0, 0 )" ) && 1 === substr_count( $module, 'self::connect_workshop_attendance();' ), 'cableado: Module engancha una sola vez' );
	t5_check( str_contains( $module, 'self::privacy_workshop_rows( $email, $erase )' ), 'cableado: el exportador y el borrador pasan por la misma función' );
}

// ------------------------------------------------------------------ carrera

/** Dos procesos a la vez sobre la misma plaza. @param string $prefix Prefijo. */
function t5_concurrent( string $prefix ): void {
	foreach ( array( 'attend', 'kit' ) as $kind ) {
		for ( $round = 0; $round < 5; ++$round ) {
			$s = t5_stack();
			$p    = t5_ready( $s, 2, 'kit' === $kind );
			$base = t5_changes_for( 'workshop_attendance' );
			$payload = array(
				'kind'  => $kind,
				'code'  => $p['token'],
				'staff' => 77,
				'team'  => 5,
			);
			$out = t5_race( $prefix, $payload, $payload );
			sort( $out );
			if ( 'attend' === $kind ) {
				t5_check( array( 'duplicate', 'recorded' ) === $out, 'carrera ' . $kind . ' ' . $round . ': una asistencia y un duplicado: ' . implode( ' | ', $out ) );
				t5_check( 1 === t5_count( 'workshop_attendance', $p['order'] ) && 1 === t5_changes_for( 'workshop_attendance' ) - $base, 'carrera attend ' . $round . ': una fila y una auditoría' );
			} else {
				t5_check( array( 'delivered', 'duplicate' ) === $out, 'carrera ' . $kind . ' ' . $round . ': una entrega y un duplicado: ' . implode( ' | ', $out ) );
				t5_check( array( 9, 8, 8 ) === t5_levels() && 1 === t5_count( 'workshop_kit_delivery', $p['order'] ), 'carrera kit ' . $round . ': descuento único: ' . implode( ',', t5_levels() ) );
				$row = t5_row( 'workshop_kit_delivery', $p['order'] );
				t5_check( 'delivered' === $row['state'] && 1 === (int) $row['times'], 'carrera kit ' . $round . ': una sola entrega' );
			}
		}
	}
	// Entregar y corregir a la vez nunca dejan el inventario fuera de las dos únicas cifras posibles.
	for ( $round = 0; $round < 3; ++$round ) {
		$s = t5_stack();
		$p = t5_ready( $s );
		$s['kits']->act( 'deliver', $p['token'], 77, 5, 'csrf-ok' );
		$out = t5_race( $prefix, array( 'kind' => 'revert', 'code' => $p['token'], 'staff' => 77, 'team' => 5 ), array( 'kind' => 'kit', 'code' => $p['token'], 'staff' => 77, 'team' => 5 ) );
		sort( $out );
		$row    = t5_row( 'workshop_kit_delivery', $p['order'] );
		$levels = t5_levels();
		t5_check( ( 'delivered' === $row['state'] && array( 9, 8, 8 ) === $levels ) || ( 'reverted' === $row['state'] && array( 10, 10, 10 ) === $levels ), 'carrera corregir+entregar ' . $round . ': estado coherente con el inventario (' . $row['state'] . ' ' . implode( ',', $levels ) . ' / ' . implode( ' | ', $out ) . ')' );
	}
	echo "TAL05 dos procesos a la vez (asistencia, kit y corrección).\n";
}

/** @param string $entity Entidad. */
function t5_changes_for( string $entity ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'bsc_chat_changes` WHERE entity = %s', $entity ) );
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
	fwrite( STDERR, "TAL05 requiere la configuración MySQL desechable autorizada y sodium.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "TAL05 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
try {
	t5_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	$wpdb = new Tal05Db( $conn, $prefix );
	if ( $is_child ) {
		$job = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		$s   = t5_stack();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t5_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'ready:' . $job['token'] . ':' . $job['n'], '1' ) );
		$deadline = microtime( true ) + 45;
		while ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT v FROM `' . t5_table( 'barrier' ) . '` WHERE k = %s', 'go:' . $job['token'] ) ) ) {
			t5_check( microtime( true ) < $deadline, 'Sin señal de salida.' );
			usleep( 1000 );
		}
		$result = match ( $job['kind'] ) {
			'attend' => $s['check']->confirm( (string) $job['code'], (int) $job['staff'], (int) $job['team'] )['status'],
			'kit' => $s['kits']->act( 'deliver', (string) $job['code'], (int) $job['staff'], (int) $job['team'], 'csrf-ok' )['status'],
			default => $s['kits']->act( 'revert', (string) $job['code'], (int) $job['staff'], (int) $job['team'], 'csrf-ok' )['status'],
		};
		$wpdb->query( $wpdb->prepare( 'INSERT INTO `' . t5_table( 'barrier' ) . '` (k, v) VALUES (%s, %s)', 'result:' . $job['token'] . ':' . $job['n'], $result ) );
	} else {
		t5_check( 0 === (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'Prefijo ocupado.' );
		$ddl = array(
			"CREATE TABLE `{$prefix}options` (option_name VARCHAR(191) NOT NULL PRIMARY KEY, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal05_posts` (id INT NOT NULL PRIMARY KEY, title VARCHAR(120) NOT NULL, status VARCHAR(20) NOT NULL, settings TEXT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal05_orders` (id INT NOT NULL PRIMARY KEY, thread VARCHAR(40) NOT NULL, team INT NOT NULL, paid TINYINT NOT NULL, status VARCHAR(20) NOT NULL, items TEXT NOT NULL, physical INT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal05_kits` (workshop_id INT NOT NULL, slot_key VARCHAR(36) NOT NULL, json TEXT NOT NULL, PRIMARY KEY (workshop_id, slot_key)) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal05_stock` (id INT NOT NULL PRIMARY KEY, qty INT NOT NULL, managed TINYINT NOT NULL, backorders TINYINT NOT NULL) ENGINE=InnoDB",
			"CREATE TABLE `{$prefix}tal05_barrier` (k VARCHAR(80) NOT NULL PRIMARY KEY, v VARCHAR(80) NOT NULL) ENGINE=InnoDB",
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
			t5_check( true === $conn->query( $sql ), 'create: ' . $conn->error );
		}
		// El esquema real del módulo, con la migración 027, dos veces: la segunda no cambia nada.
		$schema = new \BSC\Chat\Infrastructure\Db\Schema( $wpdb );
		$schema->migrate();
		t5_check( $schema->ready() && array() === $schema->rejected(), 'El esquema real queda listo con la migración 027.' );
		$digest = static fn(): string => hash( 'sha256', (string) json_encode( $conn->query( "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc_chat_workshop_%' ORDER BY TABLE_NAME, ORDINAL_POSITION" )->fetch_all() ) );
		$before = $digest();
		$wpdb->query( "INSERT INTO `{$prefix}bsc_chat_workshop_attendance` (order_id, workshop_id, slot_key, present, staff_id, marked_at) VALUES (1, 2, 'x', 1, 3, 4)" );
		$schema->migrate();
		t5_check( $before === $digest() && 1 === (int) $conn->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_workshop_attendance`" )->fetch_row()[0], 'Migrar otra vez es idempotente y conserva los datos.' );
		$wpdb->query( "DELETE FROM `{$prefix}bsc_chat_workshop_attendance`" );
		$pk = $conn->query( "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$prefix}bsc_chat_workshop_attendance' AND INDEX_NAME='PRIMARY'" )->fetch_row()[0];
		t5_check( 'order_id,workshop_id,slot_key' === $pk, 'El índice único de asistencia es (pedido, taller, horario).' );
		echo "TAL05 migración 027 aditiva e idempotente\n";
		$list = array(
			'attendance' => 't5_attendance',
			'adverse'    => 't5_adverse',
			'kit_normal' => 't5_kit_normal',
			'kit_adverse' => 't5_kit_adverse',
			'page'       => 't5_page',
			'privacy'    => 't5_privacy',
			'wiring'     => 't5_wiring',
		);
		foreach ( array( $list, array_reverse( $list, true ) ) as $pass => $scenarios ) {
			foreach ( $scenarios as $label => $function ) {
				// Cada escenario con una pila nueva: ningún estado en memoria cruza escenarios.
				$function( t5_stack() );
				echo 'TAL05 ' . $label . ( 0 === $pass ? '' : ' (invertido)' ) . "\n";
			}
		}
		t5_concurrent( $prefix );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'TAL05 FALLÓ: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( $owned && ! $is_child ) {
		$tables = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables ? $tables->fetch_all() : array() as $row ) {
			$conn->query( 'DROP TABLE `' . $row[0] . '`' );
		}
		$left = (int) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0];
		if ( 0 !== $left ) {
			fwrite( STDERR, "TAL05 dejó {$left} tablas.\n" );
			$exit = 1;
		}
	}
}
if ( 0 === $exit && ! $is_child ) {
	echo "TAL05 OK\n";
}
exit( $exit );
