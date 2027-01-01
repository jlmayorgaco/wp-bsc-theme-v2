<?php
/**
 * Autoservicio del pedido (NEG03): estado, cambio de dirección y reenvío del enlace de cobro.
 *
 * Sobre la base desechable, con la pila real de persistencia (ChatStore, UnitOfWork, AuditStore), los adaptadores reales
 * `Tracking` y `WooPaid` y dobles de WooCommerce. La identidad se lee de la fila real de `identities` (verificada y no
 * futura, igual que `Tracking::account`). Datos sintéticos, sin red. Cada escenario crea sus filas con identificadores
 * propios: la lista corre directa e invertida, y dos procesos compiten por el mismo pedido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\Tools\OrderTool;
use BSC\Chat\Application\Sales\ChangeAddress;
use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Application\Sales\ResendPayLink;
use BSC\Chat\Application\Sales\OrderRequest;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\MarkdownReplies;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\Tracking;
use BSC\Chat\Infrastructure\Store\WooPaid;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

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
require_once __DIR__ . '/../Fakes/FixedClock.php';

// ------------------------------------------------------------------ dobles de WordPress y WooCommerce

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Superficie mínima de wpdb sobre una conexión real. Registra cada sentencia. */
final class N3Db {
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
class_alias( N3Db::class, 'wpdb' );

/** Línea de envío del pedido. */
final class N3Shipping {
	/** @param string $id Método. */
	public function __construct( private string $id ) {}

	/** Método. */
	public function get_method_id(): string {
		return $this->id;
	}
}

/** Pedido de WooCommerce: solo lo que leen `Tracking` y `WooPaid`, más el enlace de cobro. */
class WC_Order {
	/** @var array<string,mixed> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	/** @var list<string> */
	public array $methods     = array( 'flat_rate' );
	public string $status     = 'processing';
	public int $customer      = 0;
	public bool $has_paid_at  = true;
	public int $saves         = 0;
	public int $url_reads     = 0;
	public string $key        = '';

	/** @param int $id Identificador. */
	public function __construct( public int $id = 0 ) {
		$this->key = 'wc_order_' . bin2hex( random_bytes( 6 ) );
	}

	/** Número visible. */
	public function get_order_number(): string {
		return (string) ( $this->meta['_number'] ?? $this->id );
	}

	/** Estado. */
	public function get_status(): string {
		return $this->status;
	}

	/** Cliente registrado, o cero. */
	public function get_customer_id(): int {
		return $this->customer;
	}

	/** Fecha de pago. */
	public function get_date_paid(): ?object {
		return $this->has_paid_at ? new DateTimeImmutable( 'now' ) : null;
	}

	/** @return list<N3Shipping> */
	public function get_shipping_methods(): array {
		return array_map( static fn( string $id ): N3Shipping => new N3Shipping( $id ), $this->methods );
	}

	/** Pasarela. */
	public function get_payment_method(): string {
		return 'wompi';
	}

	/** Moneda. */
	public function get_currency(): string {
		return 'COP';
	}

	/** Total. */
	public function get_total(): string {
		return '100000.00';
	}

	/** Transacción. */
	public function get_transaction_id(): string {
		return (string) ( $this->meta['_tx'] ?? '' );
	}

	/** Si admite cobro. */
	public function needs_payment(): bool {
		return in_array( $this->status, array( 'pending', 'failed' ), true );
	}

	/** Enlace de cobro: determinista, una función del pedido. */
	public function get_checkout_payment_url(): string {
		++$this->url_reads;
		return 'https://tienda.test/finalizar-compra/order-pay/' . $this->id . '/?pay_for_order=true&key=' . $this->key;
	}

	/** @param string $key Clave. @param bool $single Un valor. */
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}

	/** @param string $key Clave. @param string $value Valor. */
	public function update_meta_data( string $key, mixed $value ): void {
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
		++$this->saves;
		return $this->id;
	}

	/** Guarda solo metadatos. */
	public function save_meta_data(): void {
		++$this->saves;
	}

	/** Identificador. */
	public function get_id(): int {
		return $this->id;
	}

	/** Llave del pedido. */
	public function get_order_key(): string {
		return $this->key;
	}

	/** Correo de facturación. */
	public function get_billing_email(): string {
		return '';
	}

	/** Si está pagado. */
	public function is_paid(): bool {
		return $this->has_paid_at;
	}

	/** @param string|array<int,string> $status Estados. */
	public function has_status( string|array $status ): bool {
		return in_array( $this->status, (array) $status, true );
	}

	/** @param string $status Estado. @param string $note Nota. */
	public function update_status( string $status, string $note = '' ): bool {
		$this->status = $status;
		return true;
	}

	/** @param string $id Transacción. */
	public function payment_complete( string $id = '' ): bool {
		$this->status      = 'processing';
		$this->has_paid_at = true;
		$this->meta['_tx'] = $id;
		return true;
	}

	/** @param string $id Transacción. */
	public function set_transaction_id( string $id ): void {
		$this->meta['_tx'] = $id;
	}
}

/** Respuesta JSON de WordPress: en producción termina la petición; aquí se lanza para poder leerla. */
final class N3Json extends RuntimeException {
	/** @param bool $ok Éxito. @param array<string,mixed> $data Datos. */
	public function __construct( public bool $ok, public array $data ) {
		parent::__construct( $ok ? 'success' : 'error' );
	}
}

/** Error de WordPress. */
final class WP_Error {
	/** @param string $code Código. @param string $message Mensaje. */
	public function __construct( public string $code = '', public string $message = '' ) {}
}

/** Candado del tema: aquí ejecuta directo. */
final class BSC_DB_Lock {
	/** @param string $key Clave. @param callable $run Operación. */
	public static function run( string $key, callable $run ): mixed {
		return $run();
	}
}

/** Estado de abonos del tema. */
final class BSC_Showroom_Deposits {
	public const STATUS = 'abono-pendiente';
}

$GLOBALS['n3_hooks']   = array();
$GLOBALS['n3_actions'] = array();
$GLOBALS['n3_theme']   = '';

/** @param string $hook Gancho. */
function add_action( string $hook, mixed $callback = null, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['n3_hooks'][] = $hook;
	return true;
}

/** @param string $hook Gancho. */
function add_filter( string $hook, mixed $callback = null, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['n3_hooks'][] = $hook;
	return true;
}

/** @param string $hook Gancho. @param mixed ...$args Argumentos. */
function do_action( string $hook, mixed ...$args ): void {
	$GLOBALS['n3_actions'][] = array_merge( array( $hook ), $args );
}

/** Raíz del tema de la prueba: carpeta temporal con las clases pesadas vacías. */
function get_template_directory(): string {
	return $GLOBALS['n3_theme'];
}

/** @param string $a Acción. @param string $b Campo. */
function check_ajax_referer( string $a = '', string $b = '' ): bool {
	return true;
}

/** @param string $capability Capacidad. */
function current_user_can( string $capability ): bool {
	return true;
}

/** @param mixed $value Valor. */
function wp_unslash( mixed $value ): mixed {
	return $value;
}

/** @param string $value Valor. */
function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}

/** @param mixed $value Valor. */
function absint( mixed $value ): int {
	return abs( (int) $value );
}

/** @param string $url Enlace. @param int $component Parte. */
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

/** @param string $url Enlace. */
function esc_url_raw( string $url ): string {
	return $url;
}

/** @param string $value Texto. */
function wp_verify_nonce( string $nonce, string $action ): bool {
	return true;
}

/** @param string $message Mensaje. */
function wp_die( string $message = '' ): never {
	throw new RuntimeException( 'wp_die: ' . $message );
}

/** @param string $key Clave. */
function sanitize_key( string $key ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
}

/** Redirección que termina la petición. */
final class N3Redirect extends RuntimeException {
	/** @param string $url Destino. */
	public function __construct( public string $url ) {
		parent::__construct( 'redirect' );
	}
}

/** @param string $url Destino. */
function wp_safe_redirect( string $url ): bool {
	throw new N3Redirect( $url );
}

/** Referencia. */
function wp_get_referer(): string {
	return 'https://tienda.test/wp-admin/admin.php?page=bsc-orders&bsc_bulk_updated=9';
}

/** @param string $path Ruta. */
function admin_url( string $path = '' ): string {
	return 'https://tienda.test/wp-admin/' . $path;
}

/** @param array<int,string> $keys Claves. @param string $url Destino. */
function remove_query_arg( array $keys, string $url ): string {
	$parts = parse_url( $url );
	parse_str( $parts['query'] ?? '', $query );
	foreach ( $keys as $key ) {
		unset( $query[ $key ] );
	}
	return ( $parts['scheme'] . '://' . $parts['host'] . $parts['path'] ) . ( array() === $query ? '' : '?' . http_build_query( $query ) );
}

/** @param string $key Clave. @param mixed $value Valor. @param string $url Destino. */
function add_query_arg( string $key, mixed $value, string $url ): string {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . rawurlencode( (string) $value );
}

/** @param string $value Texto. */
function esc_html( string $value ): string {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}

/** Usuario actual. */
function wp_get_current_user(): object {
	return (object) array(
		'ID'           => 5,
		'display_name' => 'Ana Bodega',
	);
}

/** @param string $type Tipo. */
function current_time( string $type ): string {
	return '2026-12-19 12:00:00';
}

/** @param int $id Pedido. @param string $key Clave. @param mixed $value Valor. */
function update_post_meta( int $id, string $key, mixed $value ): bool {
	$GLOBALS['n3_orders'][ $id ]->meta[ $key ] = (string) $value;
	return true;
}

/** @param int $id Pedido. @param string $key Clave. @param bool $single Un valor. */
function get_post_meta( int $id, string $key, bool $single = true ): mixed {
	return $GLOBALS['n3_orders'][ $id ]->meta[ $key ] ?? '';
}

/** @param array<string,mixed> $data Datos. */
function wp_send_json_success( array $data = array() ): never {
	throw new N3Json( true, $data );
}

/** @param array<string,mixed> $data Datos. */
function wp_send_json_error( array $data = array() ): never {
	throw new N3Json( false, $data );
}

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	++$GLOBALS['n3_reads'];
	return $GLOBALS['n3_orders'][ $id ] ?? null;
}

/** Los ayudantes del tema que `bsc_wompi_reconcile_transaction` espera de `wompi-compat.php`. */
function bsc_update_order_from_wompi_transaction( WC_Order $order, object $transaction ): bool {
	$order->set_transaction_id( (string) $transaction->id );
	return true;
}

/** @param object|null $transaction Transacción. @param WC_Order $order Pedido. @param bool $require_approved Exige aprobada. */
function bsc_wompi_transaction_matches_order( ?object $transaction, WC_Order $order, bool $require_approved = true ): bool {
	return null !== $transaction;
}

$GLOBALS['n3_orders'] = array();
$GLOBALS['n3_reads']  = 0;

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function n3_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Réplica del catálogo compilado mientras el coordinador no registre `order-status` en `MarkdownReplies::MARKERS`.
 * Mismas reglas: clave conocida, marcadores permitidos, todos con valor, texto plano. Lee el `.md` fuente.
 */
final class N3Mirror implements ReplyComposer {
	/** Entrada que el coordinador añade a `MarkdownReplies::MARKERS` y al compilador. */
	public const PENDING = array( 'order-status' => array( 'order', 'tracking', 'url' ) );

	/** Sección que el catálogo no trae, para probar un catálogo incompleto. */
	public ?string $drop = null;
	/** Plantillas pedidas, para contar lecturas. */
	public int $renders = 0;

	/**
	 * @param ReplyComposer $real Compositor real.
	 * @param string        $root Raíz del módulo.
	 * @param bool          $wired Si el compositor real ya conoce la plantilla.
	 */
	public function __construct( private ReplyComposer $real, private string $root, private bool $wired ) {}

	/**
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		++$this->renders;
		if ( ( $this->wired && null === $this->drop ) || ! isset( self::PENDING[ $template ] ) ) {
			return $this->real->render( $template, $variables );
		}
		$text = (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' );
		if ( null !== $this->drop ) {
			$text = (string) preg_replace( '/^@@ ' . $this->drop . '\R.*?(?=^@@ |\z)/ms', '', $text );
		}
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::PENDING[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		foreach ( $found[1] as $name ) {
			if ( ! isset( $values[ '{{' . $name . '}}' ] ) ) {
				throw new InvalidArgumentException( 'missing_placeholder' );
			}
		}
		return trim( strtr( $text, $values ) );
	}
}

/**
 * Almacén de solicitudes de dirección del ensayo: el contrato que la capa de infraestructura debe cumplir. Cifra la
 * dirección con el identificador de la fila como contexto, guarda solo huellas con clave para comparar, retiene hasta
 * `expires_at` y deja que la clave única decida entre dos conexiones.
 */
final class N3Vault {
	/** Marca para forzar un fallo del almacén. */
	public bool $fail = false;

	/** @param N3Db $db Conexión. @param Encryption $crypto Cifrado. */
	public function __construct( private N3Db $db, private Encryption $crypto ) {}

	/** Las operaciones como las espera `ChangeAddress`. @return array<string,callable> */
	public function ops(): array {
		return array(
			'save'       => $this->save( ... ),
			'for_thread' => $this->for_thread( ... ),
			'purge'      => $this->purge( ... ),
			'resolve'    => $this->resolve( ... ),
		);
	}

	/** Tabla. */
	private function table(): string {
		return $this->db->prefix . 'bsc_chat_address_requests';
	}

	/** @param string $value Valor. @param string $scope Contexto. */
	private function fp( string $value, string $scope ): string {
		return bin2hex( $this->crypto->fingerprint( $value, $scope ) );
	}

	/**
	 * Guarda la solicitud, la actualiza si es otra dirección del mismo pedido o la da por repetida.
	 *
	 * @param int               $order_id Pedido.
	 * @param string            $thread_id Hilo.
	 * @param int               $customer Clienta verificada.
	 * @param string            $address Dirección nueva.
	 * @param DateTimeImmutable $created Creación.
	 * @param DateTimeImmutable $expires Vencimiento (retención).
	 * @return array{outcome:string,id:int} `created`, `updated` o `duplicate`.
	 * @throws RuntimeException Si falla por otra causa.
	 */
	public function save( int $order_id, string $thread_id, int $customer, string $address, DateTimeImmutable $created, DateTimeImmutable $expires ): array {
		if ( $this->fail ) {
			throw new RuntimeException( 'almacén caído' );
		}
		$okey = $this->fp( (string) $order_id, 'address_request:order' );
		$afp  = $this->fp( $address, 'address_request:address' );
		$sql  = $this->db->prepare(
			"INSERT INTO `{$this->table()}` (order_fp,order_id,thread_id,customer_id,address_fp,cipher,created_at,expires_at) VALUES (UNHEX(%s),%d,%s,%d,UNHEX(%s),'',%d,%d)",
			$okey,
			$order_id,
			$thread_id,
			$customer,
			$afp,
			$created->getTimestamp(),
			$expires->getTimestamp()
		);
		if ( false === $this->db->query( $sql ) ) {
			if ( 1062 !== $this->db->connection->errno || ! str_contains( $this->db->connection->error, 'one_per_order' ) ) {
				throw new RuntimeException( 'address_store_failed: ' . $this->db->connection->error );
			}
			$mine = $this->db->get_row( "SELECT id,customer_id,HEX(address_fp) AS fp FROM `{$this->table()}` WHERE order_fp=UNHEX('{$okey}') FOR UPDATE" );
			if ( null === $mine || (int) $mine['customer_id'] !== $customer ) {
				throw new RuntimeException( 'address_store_conflict' );
			}
			$id = (int) $mine['id'];
			if ( strtolower( (string) $mine['fp'] ) === $afp ) {
				return array(
					'outcome' => 'duplicate',
					'id'      => $id,
				);
			}
			$up = $this->db->prepare( "UPDATE `{$this->table()}` SET address_fp=UNHEX(%s),thread_id=%s,created_at=%d,expires_at=%d WHERE id=%d", $afp, $thread_id, $created->getTimestamp(), $expires->getTimestamp(), $id );
			if ( false === $this->db->query( $up ) ) {
				throw new RuntimeException( 'address_store_failed' );
			}
			$this->seal( $id, $address );
			return array(
				'outcome' => 'updated',
				'id'      => $id,
			);
		}
		$id = (int) $this->db->connection->insert_id;
		$this->seal( $id, $address );
		return array(
			'outcome' => 'created',
			'id'      => $id,
		);
	}

	/** @param int $id Fila. @param string $address Dirección. */
	private function seal( int $id, string $address ): void {
		$cipher = $this->crypto->encrypt( (string) json_encode( array( 'address' => $address ) ), 'address_request:' . $id );
		if ( false === $this->db->query( $this->db->prepare( "UPDATE `{$this->table()}` SET cipher=%s WHERE id=%d", $cipher, $id ) ) ) {
			throw new RuntimeException( 'address_store_failed' );
		}
	}

	/**
	 * Solicitudes de un hilo, con la dirección descifrada.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $limit Tope.
	 * @return list<array{id:int,order_id:int,customer_id:int,address:string,created_at:string,expires_at:string}>
	 */
	public function for_thread( string $thread_id, int $limit, int $now ): array {
		$out = array();
		foreach ( $this->db->get_results( $this->db->prepare( "SELECT * FROM `{$this->table()}` WHERE thread_id=%s AND expires_at>%d ORDER BY id LIMIT %d", $thread_id, $now, $limit ) ) as $row ) {
			$data  = json_decode( $this->crypto->decrypt( (string) $row['cipher'], 'address_request:' . $row['id'] ), true );
			$out[] = array(
				'id'          => (int) $row['id'],
				'order_id'    => (int) $row['order_id'],
				'customer_id' => (int) $row['customer_id'],
				'address'     => (string) $data['address'],
				'created_at'  => gmdate( 'c', (int) $row['created_at'] ),
				'expires_at'  => gmdate( 'c', (int) $row['expires_at'] ),
			);
		}
		return $out;
	}

	/** @param int $now Ahora (Unix). @param int $limit Tope. */
	public function purge( int $now, int $limit ): array {
		$ids = array();
		foreach ( $this->db->get_results( $this->db->prepare( "SELECT id,order_id FROM `{$this->table()}` WHERE expires_at<=%d ORDER BY id LIMIT %d", $now, $limit ) ) as $row ) {
			if ( false !== $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE id=%d", (int) $row['id'] ) ) ) {
				$ids[] = (int) $row['order_id'];
			}
		}
		return $ids;
	}

	/** @param int $id Solicitud. @param string $thread_id Hilo. Devuelve el pedido, o cero. */
	public function resolve( int $id, string $thread_id ): int {
		$row = $this->db->get_row( $this->db->prepare( "SELECT order_id FROM `{$this->table()}` WHERE id=%d AND thread_id=%s FOR UPDATE", $id, $thread_id ) );
		if ( null === $row || false === $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE id=%d", $id ) ) ) {
			return 0;
		}
		return (int) $row['order_id'];
	}
}

/** Identificador de 36 caracteres, como los de la base. */
function n3_uuid(): string {
	$h = bin2hex( random_bytes( 16 ) );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
}

/** Instante fijo de la suite. */
function n3_now(): DateTimeImmutable {
	return new DateTimeImmutable( '2026-12-19T12:00:00', new DateTimeZone( 'UTC' ) );
}

/**
 * Secciones `@@ nombre` del `.md` fuente, sin sustituir marcadores.
 *
 * @param string $text Texto fuente.
 * @return array<string,string>
 */
function n3_sections( string $text ): array {
	preg_match_all( '/^@@ ([a-z_]+)\R(.*?)(?=^@@ |\z)/ms', $text, $found, PREG_SET_ORDER );
	$out = array();
	foreach ( $found as $section ) {
		$out[ $section[1] ] = trim( $section[2] );
	}
	return $out;
}

/**
 * Texto esperado de una sección con sus marcadores.
 *
 * @param array<string,string> $sections Secciones.
 * @param string               $name Sección.
 * @param array<string,string> $values Marcadores.
 */
function n3_say( array $sections, string $name, array $values = array() ): string {
	n3_check( isset( $sections[ $name ] ), 'Falta la sección ' . $name );
	$map = array();
	foreach ( $values as $key => $value ) {
		$map[ '{{' . $key . '}}' ] = $value;
	}
	return strtr( $sections[ $name ], $map );
}

// ------------------------------------------------------------------ pila y mundo

/**
 * Pila completa sobre una conexión.
 *
 * @param mysqli        $conn Conexión.
 * @param string        $prefix Prefijo.
 * @param ReplyComposer $copy Compositor de textos.
 * @return array<string,mixed>
 */
function n3_env( mysqli $conn, string $prefix, ReplyComposer $copy ): array {
	$db     = new N3Db( $conn, $prefix );
	$work   = new UnitOfWork( $db );
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$audit  = new AuditStore( $db, $work );
	$store  = new ChatStore( $db, $work, $crypto, $audit );
	$vault  = new N3Vault( $db, $crypto );
	$clock  = new FixedClock( n3_now() );
	$st     = (object) array(
		'enabled'   => true,
		'access'    => 'https://tienda.test/verificar-chat/',
		'payable'   => true,
		'pay_calls' => 0,
		'pay_url'   => null,
		'orders'    => 0,
		'customer'  => 0,
		'payable_n' => 0,
	);
	return array(
		'conn'     => $conn,
		'prefix'   => $prefix,
		'db'       => $db,
		'work'     => $work,
		'crypto'   => $crypto,
		'store'    => $store,
		'vault'    => $vault,
		'clock'    => $clock,
		'copy'     => $copy,
		'st'       => $st,
		'tracking' => new Tracking( $db, $work ),
		'paid'     => new WooPaid( $db, $work ),
	);
}

/**
 * Clienta verificada de un hilo: lo que hace `LinkThreads::recognise` para una identidad propia (CX04). Una identidad sin
 * verificar, con verificación futura o sin cliente no cuenta. Un vínculo por código no la hereda.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $thread Hilo.
 */
function n3_customer( array $env, string $thread ): ?int {
	++$env['st']->customer;
	$row = $env['db']->get_row(
		$env['db']->prepare(
			"SELECT i.customer_id FROM `{$env['prefix']}bsc_chat_identities` i INNER JOIN `{$env['prefix']}bsc_chat_threads` t ON t.identity_id=i.id WHERE t.id=%s AND i.customer_id IS NOT NULL AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6)",
			$thread
		)
	);
	return null === $row ? null : (int) $row['customer_id'];
}

/**
 * Los tres servicios sobre el entorno.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $thread Hilo cuya identidad se consulta (solo para `OrderTool`, que no recibe el hilo).
 * @return array<string,object>
 */
function n3_services( array $env, string $thread = '' ): array {
	$st       = $env['st'];
	$customer = static fn( string $t ): mixed => n3_customer( $env, $t );
	$access   = static fn(): ?string => $st->access;
	return array(
		'tool'   => new OrderTool(
			static fn(): bool => $st->enabled,
			static fn(): mixed => '' === $thread ? null : n3_customer( $env, $thread ),
			static function ( int $c ) use ( $st ): array {
				++$st->orders;
				$ids = array();
				foreach ( array_reverse( $GLOBALS['n3_orders'], true ) as $id => $order ) {
					if ( $order->customer === $c || ! empty( $st->leak ) ) {
						$ids[] = $id;
					}
				}
				return $ids;
			},
			$env['tracking'],
			$access,
			$env['copy']
		),
		'change' => new ChangeAddress(
			$env['store'],
			$env['work'],
			$env['clock'],
			$env['copy'],
			$env['tracking'],
			$env['vault']->ops(),
			$customer,
			static fn(): bool => $st->enabled,
			$access
		),
		'resend' => new ResendPayLink(
			$env['store'],
			$env['work'],
			$env['clock'],
			$env['copy'],
			$env['tracking'],
			$env['paid'],
			static fn(): bool => $st->enabled,
			$customer,
			static function ( int $id ) use ( $st ): bool {
				++$st->payable_n;
				return $st->payable;
			},
			static function ( int $id ) use ( $st ): mixed {
				++$st->pay_calls;
				if ( $st->pay_url instanceof Throwable ) {
					throw $st->pay_url;
				}
				return $st->pay_url ?? wc_get_order( $id )?->get_checkout_payment_url();
			},
			$access
		),
	);
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function n3_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $table Tabla lógica. */
function n3_t( array $env, string $table ): string {
	return '`' . $env['prefix'] . 'bsc_chat_' . $table . '`';
}

/**
 * Hilo con su identidad y, si se pide, un pedido.
 *
 * Opciones del hilo: `verified` (cliente verificado), `unverified` (cliente sin verificar), `future` (verificación futura),
 * `human`, `resolved`. Opciones del pedido: `order` (false para no crear), `customer`, `status`, `paid`, `code`, `link`,
 * `methods`, `delivered`, `meta`.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $opt Opciones.
 * @return array<string,mixed>
 */
function n3_world( array $env, array $opt = array() ): array {
	static $n = 0;
	++$n;
	$c        = $env['conn'];
	$store    = $env['store'];
	$identity = $store->identity( new Identity( 'whatsapp', 'acct', 'subject-' . bin2hex( random_bytes( 6 ) ) . '-' . $n ) );
	$thread   = $store->thread( $identity->id, 1 );
	$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, quiero saber de mi pedido', Delivery::Received ), $thread->version );
	$set      = static function ( string $sql ) use ( $c, $env, $identity ): void {
		n3_check( true === $c->query( 'UPDATE ' . n3_t( $env, 'identities' ) . ' SET ' . $sql . " WHERE id='{$identity->id}'" ), 'identidad: ' . $c->error );
	};
	if ( isset( $opt['verified'] ) ) {
		$set( 'customer_id=' . (int) $opt['verified'] . ',verified_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY)' );
	}
	if ( isset( $opt['unverified'] ) ) {
		$set( 'customer_id=' . (int) $opt['unverified'] );
	}
	if ( isset( $opt['future'] ) ) {
		$set( 'customer_id=' . (int) $opt['future'] . ',verified_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 DAY)' );
	}
	if ( ! empty( $opt['human'] ) ) {
		$store->save( $thread->take( 7 ), $thread->version );
	}
	if ( ! empty( $opt['resolved'] ) ) {
		$mine = $thread->take( 7 );
		$store->save( $mine, $thread->version );
		$store->save( $mine->resolve( n3_now() ), $mine->version );
	}
	$world = array(
		'thread' => $thread->id,
		'order'  => null,
		'id'     => 0,
	);
	if ( false === ( $opt['order'] ?? true ) ) {
		return $world;
	}
	$id              = random_int( 1000000, 900000000 );
	$order           = new WC_Order( $id );
	$order->customer = (int) ( $opt['customer'] ?? $opt['verified'] ?? 0 );
	$order->status   = (string) ( $opt['status'] ?? 'processing' );
	$order->methods  = $opt['methods'] ?? array( 'flat_rate' );
	$paid            = $opt['paid'] ?? ! in_array( $order->status, array( 'pending', 'failed', 'cancelled' ), true );
	$order->has_paid_at = (bool) $paid;
	if ( isset( $opt['code'] ) ) {
		$order->update_meta_data( '_bsc_tracking_code', $opt['code'] );
		$order->update_meta_data( '_bsc_tracking_link', $opt['link'] ?? 'https://www.servientrega.com/rastreo?guia=' . $opt['code'] );
	}
	if ( ! empty( $opt['delivered'] ) ) {
		$order->update_meta_data( Tracking::DELIVERY_META, '1766145600' );
	}
	foreach ( (array) ( $opt['meta'] ?? array() ) as $key => $value ) {
		$order->update_meta_data( (string) $key, (string) $value );
	}
	$GLOBALS['n3_orders'][ $id ] = $order;
	$world['order']              = $order;
	$world['id']                 = $id;
	return $world;
}

/** @param array<string,mixed> $env Entorno. @param string $thread Hilo. @return array<string,mixed>|null */
function n3_thread_row( array $env, string $thread ): ?array {
	$r = $env['conn']->query( 'SELECT state,reason FROM ' . n3_t( $env, 'threads' ) . " WHERE id='{$thread}'" );
	return $r instanceof mysqli_result ? ( $r->fetch_assoc() ?: null ) : null;
}

/** @param array<string,mixed> $env Entorno. @param string $thread Hilo. @return list<Message> Mensajes internos. */
function n3_internal( array $env, string $thread ): array {
	return array_values( array_filter( $env['store']->messages( $thread, 1, 0 ), static fn( Message $m ): bool => Delivery::Internal === $m->delivery ) );
}

/** @param array<string,mixed> $env Entorno. @param string $thread Hilo. @return int Mensajes del bot. */
function n3_bot( array $env, string $thread ): int {
	return count( array_filter( $env['store']->messages( $thread, 1, 0 ), static fn( Message $m ): bool => 'bot' === $m->author ) );
}

/** @param array<string,mixed> $env Entorno. */
function n3_requests( array $env ): int {
	return (int) n3_val( $env, 'SELECT COUNT(*) FROM ' . n3_t( $env, 'address_requests' ) );
}

/** @param array<string,mixed> $env Entorno. @return int Sentencias de escritura registradas desde la última marca. */
function n3_writes( array $env ): int {
	$n = 0;
	foreach ( array_slice( $env['db']->log, $env['mark'] ?? 0 ) as $sql ) {
		if ( ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $sql ) ) {
			++$n;
		}
	}
	return $n;
}

/** @param array<string,mixed> $env Entorno. @return array<string,mixed> Entorno con la marca de log y de lecturas. */
function n3_mark( array $env ): array {
	$env['mark']          = count( $env['db']->log );
	$GLOBALS['n3_reads']  = 0;
	$env['st']->orders    = 0;
	$env['st']->pay_calls = 0;
	$env['copy']->renders = 0;
	return $env;
}

/** Frases que prometen fecha o declaran entrega. */
const N3_PROMISES = '/(entregad|lleg[oó]\b|llegar|llegando|recibid|ya lo tienes|ma[ñn]ana|hoy mismo|\d+\s*(d[ií]as|horas)|el \d{1,2} de|habiles|h[aá]biles)/iu';

// ------------------------------------------------------------------ plantilla

/** @param string $template Texto de `order-status.md`. */
function n3_template( string $template ): void {
	n3_check( '' !== trim( $template ), 'order-status.md no está vacío.' );
	$sections = n3_sections( $template );
	$expected = array( 'login', 'none', 'head', 'charge_paid', 'charge_unpaid', 'prep_pending', 'prep_in_progress', 'prep_done', 'dispatch_none', 'dispatch_sent', 'delivery_unconfirmed', 'delivery_confirmed', 'pickup', 'cancelled', 'closed', 'not_found', 'unavailable', 'address_requested', 'address_updated', 'address_duplicate', 'address_dispatched', 'address_closed', 'address_invalid', 'link_ready', 'link_paid', 'link_closed', 'link_paying', 'link_paying_stale', 'team_note', 'team_note_preparing', 'team_note_updated', 'team_note_paying', 'order_note', 'order_note_resolved', 'order_note_expired' );
	n3_check( array() === array_diff( $expected, array_keys( $sections ) ) && array() === array_diff( array_keys( $sections ), $expected ), 'order-status.md: las secciones esperadas, ni más ni menos.' );
	n3_check( 0 === preg_match( '/\{\{(?!(?:order|tracking|url)\}\})/', $template ), 'order-status.md: solo los marcadores order, tracking y url.' );
	n3_check( 0 === preg_match( '/<|>/', $template ), 'order-status.md: sin etiquetas.' );
	$guard    = new GroundingGuard();
	$internal = array( 'team_note', 'team_note_preparing', 'team_note_updated', 'team_note_paying', 'order_note', 'order_note_resolved', 'order_note_expired' );
	foreach ( $sections as $name => $body ) {
		n3_check( 0 === preg_match( '/`|\[\[/', $body ), $name . ': sin comillas invertidas ni marcadores del guardia.' );
		n3_check( 0 === preg_match( N3_PROMISES, $body ), $name . ': no declara entrega ni promete fecha.' );
		if ( 'order_note' === $name ) {
			// Nota privada del pedido con el texto que fijó el equipo; no sale hacia la clienta, así que no pasa por el guardia de borradores.
			n3_check( 'Cambio de dirección solicitado por chat; ver conversación.' === $body, 'order_note: el texto acordado, sin «pendiente».' );
			continue;
		}
		if ( 'link_paying' === $name ) {
			// Texto de SALE04 tal cual (lo envía el servidor, nunca lo redacta el modelo): dice «pago», que el guardia rechaza en borradores.
			$sale04 = ( new ReflectionClassConstant( BSC\Chat\Infrastructure\Store\WooOrders::class, 'MESSAGES' ) )->getValue()[ BSC\Chat\Application\Sales\BindOrder::PAYING ];
			n3_check( $sale04 === $body, 'link_paying: igual que el mensaje PAYING de SALE04.' );
			continue;
		}
		$draft = str_replace( array( '{{order}}', '{{tracking}}', '{{url}}' ), array( '#1234', "transportadora, guía abc\nenlace", 'enlace' ), $body );
		// «Quedó registrada» es un estado: solo sale con el pedido y su estado entre los hechos del servidor (`order_number` y `order_state`).
		// «Está cancelado» también (IA34): `OrderTool` lo acompaña del estado `cancelled` del pedido.
		$states = array( 'address_requested' => 'registered', 'cancelled' => 'cancelled' );
		$facts  = isset( $states[ $name ] ) ? array( array( 'items' => array( array( 'ref' => 'o1', 'kind' => 'order', 'label' => 'Pedido', 'text' => 'Pedido #1234', 'order_number' => '1234', 'order_state' => array( $states[ $name ] ) ) ) ) ) : array();
		n3_check( 'cancelled' !== $name || ! $guard->check( $draft, array() )['ok'], 'cancelled: sin el pedido cancelado en los hechos, el estado no sale.' );
		n3_check( 'address_requested' !== $name || ! $guard->check( $draft, array() )['ok'], 'address_requested: sin el pedido en los hechos, el estado no sale.' );
		$check = $guard->check( $draft, $facts );
		n3_check( $check['ok'], 'GroundingGuard ' . $name . ': ' . implode( ',', $check['violations'] ) );
		n3_check( ! in_array( $name, $internal, true ) || ! str_contains( $body, '{{url}}' ), $name . ': el aviso interno no lleva enlaces.' );
	}
	n3_check( 1 === substr_count( $sections['link_ready'], '{{url}}' ) && 1 === substr_count( $sections['dispatch_sent'], '{{tracking}}' ), 'Un enlace de cobro y una guía.' );
	foreach ( array( 'address_requested', 'address_updated', 'address_duplicate', 'address_dispatched', 'address_closed', 'address_invalid', 'team_note', 'team_note_preparing', 'team_note_updated', 'team_note_paying', 'order_note', 'order_note_resolved', 'order_note_expired' ) as $name ) {
		n3_check( ! str_contains( $sections[ $name ], '{{address}}' ) && 0 === preg_match( '/\{\{(?:url|tracking)\}\}/', $sections[ $name ] ), $name . ': nunca lleva la dirección ni enlaces.' );
	}
	n3_check( 0 === preg_match( '/pendiente/i', $sections['order_note'] ) && str_contains( $sections['order_note'], 'ver conversación' ), 'La nota del pedido no dice «pendiente»: remite a la conversación.' );
	echo "NEG03 plantilla order-status.md.\n";
}

// ------------------------------------------------------------------ escenarios: OrderTool

/** @param array<string,mixed> $item Ítem. @return string Texto. */
function n3_item_text( array $item ): string {
	return (string) $item['text'];
}

/** Clienta verificada ve su pedido, con cobro, preparación, despacho y entrega por separado. */
function n3_tool_verified( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'code' => '123456789012' ) );
	$id       = $w['id'];
	$head     = n3_say( $sections, 'head', array( 'order' => '#' . $id ) );
	$track    = n3_say( $sections, 'dispatch_sent', array( 'tracking' => "Servientrega, guía 123456789012\nhttps://www.servientrega.com/rastreo?guia=123456789012" ) );
	$e        = n3_mark( $env );
	$res      = n3_services( $e, $w['thread'] )['tool']->run( array() );
	n3_check( 0 === n3_writes( $e ), 'La herramienta no escribe nada.' );
	n3_check( false === $res['empty'] && 'order' === $res['tool'] && 1.0 === $res['confidence'] && 1 === count( $res['items'] ), 'Un resultado con un pedido.' );
	$item = $res['items'][0];
	n3_check( 'o1' === $item['ref'] && 'order' === $item['kind'] && null === $item['price_cents'] && null === $item['url'] && null === $item['available'], 'Forma del ítem: referencia, clase, sin importe ni enlace.' );
	n3_check( implode( "\n", array( $head, $sections['charge_paid'], $sections['prep_pending'], $track, $sections['delivery_unconfirmed'] ) ) === $item['text'], 'Estado completo, solo con textos de plantilla: ' . $item['text'] );
	n3_check( 0 === preg_match( N3_PROMISES, $item['text'] ), 'No promete fecha ni declara entrega: ' . $item['text'] );
	echo "NEG03 herramienta: clienta verificada.\n";
}

/** Los cuatro estados son independientes: ninguno se deduce de otro. */
function n3_tool_stages( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$cases    = array(
		'sin cobro, sin nada'              => array( array( 'status' => 'pending', 'paid' => false ), array( 'charge_unpaid', 'prep_pending', 'dispatch_none', 'delivery_unconfirmed' ) ),
		'cobrado, en preparación'          => array( array( 'status' => 'preparing' ), array( 'charge_paid', 'prep_in_progress', 'dispatch_none', 'delivery_unconfirmed' ) ),
		'enviado sin guía válida'          => array( array( 'status' => 'shipped' ), array( 'charge_paid', 'prep_done', 'dispatch_none', 'delivery_unconfirmed' ) ),
		'completado sin guía no es entrega' => array( array( 'status' => 'completed' ), array( 'charge_paid', 'prep_done', 'dispatch_none', 'delivery_unconfirmed' ) ),
		'guía de dominio ajeno'            => array( array( 'status' => 'processing', 'code' => '123456789012', 'link' => 'https://www.ejemplo.test/rastreo' ), array( 'charge_paid', 'prep_pending', 'dispatch_none', 'delivery_unconfirmed' ) ),
		'con guía, sin entrega'            => array( array( 'status' => 'processing', 'code' => '123456789012' ), array( 'charge_paid', 'prep_pending', 'dispatch_sent', 'delivery_unconfirmed' ) ),
		'entrega confirmada por la clienta' => array( array( 'status' => 'completed', 'code' => '123456789012', 'delivered' => true ), array( 'charge_paid', 'prep_done', 'dispatch_sent', 'delivery_confirmed' ) ),
		'recogida en tienda'               => array( array( 'status' => 'processing', 'methods' => array( 'local_pickup' ) ), array( 'charge_paid', 'prep_pending', 'pickup' ) ),
		'sin línea de envío'               => array( array( 'status' => 'processing', 'methods' => array() ), array( 'charge_paid', 'prep_pending' ) ),
		'cancelado'                        => array( array( 'status' => 'cancelled', 'paid' => false ), array( 'cancelled' ) ),
		'reembolsado'                      => array( array( 'status' => 'refunded' ), array( 'closed' ) ),
		'fallido'                          => array( array( 'status' => 'failed', 'paid' => false ), array( 'charge_unpaid', 'prep_pending', 'dispatch_none', 'delivery_unconfirmed' ) ),
	);
	foreach ( $cases as $label => $case ) {
		$w   = n3_world( $env, array( 'verified' => 7 ) + $case[0] );
		$res = n3_services( $env, $w['thread'] )['tool']->run( array() );
		$exp = array( n3_say( $sections, 'head', array( 'order' => '#' . $w['id'] ) ) );
		foreach ( $case[1] as $name ) {
			$exp[] = n3_say( $sections, $name, 'dispatch_sent' === $name ? array( 'tracking' => "Servientrega, guía 123456789012\nhttps://www.servientrega.com/rastreo?guia=123456789012" ) : array() );
		}
		n3_check( 1 === count( $res['items'] ) && implode( "\n", $exp ) === $res['items'][0]['text'], $label . ': ' . ( $res['items'][0]['text'] ?? 'sin ítem' ) );
		unset( $GLOBALS['n3_orders'][ $w['id'] ] );
	}
	echo "NEG03 herramienta: cobro, preparación, despacho y entrega por separado.\n";
}

/** Sin verificar: ni el pedido ni su existencia, solo el acceso de verificación. */
function n3_tool_unverified( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$with     = n3_world( $env, array( 'unverified' => 7, 'status' => 'processing', 'customer' => 7, 'code' => '123456789012' ) );
	$e        = n3_mark( $env );
	$one      = n3_services( $e, $with['thread'] )['tool']->run( array() );
	n3_check( 0 === $GLOBALS['n3_reads'] && 0 === $e['st']->orders, 'Sin verificar no se lee ningún pedido ni se listan.' );
	n3_check( 0 === n3_writes( $e ), 'Sin escrituras.' );
	$none = n3_world( $env, array( 'order' => false ) );
	$two  = n3_services( $e, $none['thread'] )['tool']->run( array() );
	n3_check( $one === $two, 'Con y sin pedido la respuesta es idéntica (===).' );
	n3_check( false === $one['empty'] && 1 === count( $one['items'] ) && 'l1' === $one['items'][0]['ref'], 'Un solo ítem de acceso.' );
	n3_check( $sections['login'] === $one['items'][0]['text'] && 'https://tienda.test/verificar-chat/' === $one['items'][0]['url'], 'Texto de verificación y enlace de acceso.' );
	n3_check( ! str_contains( json_encode( $one ), (string) $with['id'] ) && ! str_contains( json_encode( $one ), 'servientrega' ), 'Nada del pedido en la respuesta.' );
	// Identidades que no cuentan: sin cliente, verificación futura, y el acceso ausente o inseguro no se muestra.
	$future = n3_world( $env, array( 'future' => 7, 'customer' => 7 ) );
	n3_check( $one === n3_services( $e, $future['thread'] )['tool']->run( array() ), 'Verificación futura equivale a no verificada.' );
	foreach ( array( null, 'http://tienda.test/v', 'javascript:alert(1)', "https://tienda.test/v\n", 'https://x.test/<b>', str_repeat( 'a', 400 ) ) as $access ) {
		$e['st']->access = $access;
		$res             = n3_services( $e, $none['thread'] )['tool']->run( array() );
		n3_check( null === $res['items'][0]['url'] && $sections['login'] === $res['items'][0]['text'], 'Acceso no válido: sin enlace, mismo texto.' );
	}
	$e['st']->access = 'https://tienda.test/verificar-chat/';
	echo "NEG03 herramienta: sin verificar, nada del pedido.\n";
}

/** Un vínculo por código no identifica: solo una cuenta verificada propia. */
function n3_tool_code_only( array $env ): void {
	// El hilo vinculado por código tiene una identidad web sin cliente; el hilo de la cuenta sí está verificado.
	$account = n3_world( $env, array( 'verified' => 7 ) );
	$linked  = n3_world( $env, array( 'order' => false ) );
	$e       = n3_mark( $env );
	$r       = n3_services( $e, $linked['thread'] )['tool']->run( array() );
	n3_check( 'l1' === $r['items'][0]['ref'] && 0 === $e['st']->orders && 0 === $GLOBALS['n3_reads'], 'El hilo vinculado por código es visitante: acceso de verificación y nada del pedido.' );
	$ok = n3_services( $e, $account['thread'] )['tool']->run( array() );
	n3_check( 'o1' === $ok['items'][0]['ref'], 'La cuenta verificada sí ve su pedido.' );
	$sv = n3_services( $e, $linked['thread'] );
	foreach ( array( $sv['change']->handle( $linked['thread'], 1, $account['id'], 'Calle 45 # 12-34, Bogotá' ), $sv['resend']->handle( $linked['thread'], 1, $account['id'] ) ) as $res ) {
		n3_check( 'refused' === $res['status'] && 'unverified' === $res['reason'], 'Cambio de dirección y reenvío también exigen la cuenta verificada.' );
	}
	n3_check( 0 === n3_requests( $env ) && 0 === count( $account['order']->notes ), 'Nada escrito.' );
	echo "NEG03 vínculo solo por código.\n";
}

/** El pedido de otra clienta no aparece ni se distingue de uno inexistente. */
function n3_other_customer( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$mine     = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
	$theirs   = n3_world( $env, array( 'verified' => 8, 'status' => 'processing', 'code' => '123456789012' ) );
	$guest    = n3_world( $env, array( 'order' => false ) );
	$guest_o  = new WC_Order( 999000111 );
	$GLOBALS['n3_orders'][ $guest_o->id ] = $guest_o;
	$e        = n3_mark( $env );
	$sv       = n3_services( $e, $mine['thread'] );
	$res      = $sv['tool']->run( array() );
	n3_check( 1 === count( $res['items'] ) && str_contains( $res['items'][0]['text'], '#' . $mine['id'] ) && ! str_contains( json_encode( $res ), (string) $theirs['id'] ), 'Solo el suyo.' );
	// Una lectura de pedidos manipulada que devuelve el de otra: la segunda barrera lo descarta.
	$e['st']->leak = true;
	$leaky         = n3_services( $e, $mine['thread'] )['tool']->run( array() );
	$e['st']->leak = false;
	n3_check( 1 === count( $leaky['items'] ) && 'o1' === $leaky['items'][0]['ref'], 'Aunque la lectura traiga ajenos, solo queda el suyo.' );
	n3_check( ! str_contains( json_encode( $leaky ), (string) $theirs['id'] ) && ! str_contains( json_encode( $leaky ), '123456789012' ), 'El pedido de otra clienta no sale aunque la lectura lo traiga.' );
	// Cambio de dirección y reenvío: mismo texto que un pedido inexistente, sin escrituras.
	$ghost = array( 123456789, $theirs['id'], $guest_o->id );
	$texts = array();
	foreach ( $ghost as $order ) {
		$a = $sv['change']->handle( $mine['thread'], 1, $order, 'Calle 45 # 12-34, Bogotá' );
		$b = $sv['resend']->handle( $mine['thread'], 1, $order );
		n3_check( 'refused' === $a['status'] && 'not_found' === $a['reason'] && 'refused' === $b['status'] && 'not_found' === $b['reason'], 'Pedido ajeno o inexistente: no encontrado.' );
		$texts[] = array( $a, $b );
	}
	n3_check( $texts[0] === $texts[1] && $texts[1] === $texts[2], 'Ajeno, inexistente e invitado: respuestas idénticas.' );
	n3_check( $a['message'] === $sections['not_found'] && 0 === n3_requests( $env ) && array() === $theirs['order']->notes && 0 === $theirs['order']->url_reads, 'Nada escrito ni enlace leído.' );
	n3_check( 'bot' === n3_thread_row( $env, $mine['thread'] )['state'], 'El hilo no cambia.' );
	echo "NEG03 pedido de otra clienta.\n";
}

/** Argumentos ajenos, más de tres pedidos y datos manipulados. */
function n3_tool_edges( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7 ) );
	$tool     = n3_services( $env, $w['thread'] )['tool'];
	foreach ( array( array( 'order' => '1' ), array( 'customer' => '8' ), array( 'x' ) ) as $args ) {
		$threw = false;
		try {
			$tool->run( $args );
		} catch ( InvalidArgumentException $error ) {
			$threw = 'tool_args' === $error->getMessage();
		}
		n3_check( $threw, 'La herramienta no admite argumentos: la identidad nunca viene de lo que se escribe.' );
	}
	foreach ( array( 1, 2, 3 ) as $i ) {
		n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
	}
	$res = $tool->run( array() );
	n3_check( 3 === count( $res['items'] ) && array( 'o1', 'o2', 'o3' ) === array_column( $res['items'], 'ref' ), 'Como mucho tres pedidos, el más reciente primero.' );
	// Clienta verificada sin pedidos.
	$none = n3_world( $env, array( 'verified' => 9, 'order' => false ) );
	$r    = n3_services( $env, $none['thread'] )['tool']->run( array() );
	n3_check( 1 === count( $r['items'] ) && 'n1' === $r['items'][0]['ref'] && $sections['none'] === $r['items'][0]['text'], 'Sin pedidos: texto aprobado.' );
	// Número de pedido con marcado: se usa el identificador.
	$bad = n3_world( $env, array( 'verified' => 10, 'meta' => array( '_number' => '<b>12</b>' ) ) );
	$r   = n3_services( $env, $bad['thread'] )['tool']->run( array() );
	n3_check( 1 === count( $r['items'] ) && str_contains( $r['items'][0]['text'], '#' . $bad['id'] ) && ! str_contains( $r['items'][0]['text'], '<' ), 'Número con marcado: se usa el identificador del pedido.' );
	// Catálogo incompleto y lectura caída: vacío, el redactor se abstiene.
	$env['copy']->drop = 'head';
	$r                 = $tool->run( array() );
	$env['copy']->drop = null;
	n3_check( true === $r['empty'] && array() === $r['items'] && 0.0 === $r['confidence'], 'Plantilla ausente: vacío.' );
	$broken = new OrderTool(
		static fn(): bool => true,
		static fn(): mixed => 7,
		static function ( int $c ): array {
			throw new RuntimeException( 'lectura caída' );
		},
		$env['tracking'],
		static fn(): ?string => null,
		$env['copy']
	);
	$r = $broken->run( array() );
	n3_check( true === $r['empty'] && ! str_contains( json_encode( $r ), 'caída' ), 'Lectura caída: vacío, sin detalle.' );
	foreach ( array( 0, -1, '7', 7.0, true, null ) as $weird ) {
		$t = new OrderTool( static fn(): bool => true, static fn(): mixed => $weird, static fn( int $c ): array => array_keys( $GLOBALS['n3_orders'] ), $env['tracking'], static fn(): ?string => null, $env['copy'] );
		n3_check( 'l1' === $t->run( array() )['items'][0]['ref'], 'Identidad inválida equivale a no verificada.' );
	}
	echo "NEG03 herramienta: bordes.\n";
}

// ------------------------------------------------------------------ escenarios: ChangeAddress

const N3_ADDRESS = 'Carrera 15 # 82-30, apto 301, Chapinero, Bogotá';

/** Antes del despacho: solicitud para el equipo, cifrada y retenida; el pedido no cambia y el hilo pasa a una asesora. */
function n3_change_before( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
	$order    = $w['order'];
	$before   = array( $order->meta, $order->status, $order->customer, $order->methods );
	$now_ts   = n3_now()->getTimestamp();
	$e        = n3_mark( $env );
	$sv       = n3_services( $e );
	$r        = $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	n3_check( 'requested' === $r['status'] && '' === $r['reason'] && null === $r['access'], 'Solicitud registrada: ' . json_encode( $r ) );
	n3_check( n3_say( $sections, 'address_requested', array( 'order' => '#' . $w['id'] ) ) === $r['message'], 'Texto aprobado, con el pedido.' );
	n3_check( ! str_contains( $r['message'], 'Carrera' ) && 0 === preg_match( N3_PROMISES, $r['message'] ), 'No repite la dirección ni promete fecha.' );
	$row = n3_thread_row( $env, $w['thread'] );
	n3_check( 'waiting' === $row['state'] && 'address_change' === $row['reason'], 'El hilo pasa a espera con el motivo: ' . json_encode( $row ) );
	$notes = n3_internal( $env, $w['thread'] );
	n3_check( 1 === count( $notes ) && n3_say( $sections, 'team_note', array( 'order' => '#' . $w['id'] ) ) === $notes[0]->body, 'Un aviso interno al equipo, con el pedido.' );
	n3_check( ! str_contains( $notes[0]->body, 'Carrera' ) && 0 === n3_bot( $env, $w['thread'] ), 'El aviso no copia la dirección y no se manda nada a la clienta por el hilo.' );
	$meta = $order->meta;
	$mark = (string) ( $meta['_bsc_address_change_pending'] ?? '' );
	unset( $meta['_bsc_address_change_pending'] );
	n3_check( $before === array( $meta, $order->status, $order->customer, $order->methods ), 'El pedido no se toca salvo la marca: la dirección nunca se aplica sola.' );
	$request_id = (int) n3_val( $env, 'SELECT id FROM ' . n3_t( $env, 'address_requests' ) . ' WHERE order_id=' . $w['id'] );
	n3_check( $now_ts . '|' . $request_id === $mark && 1 === $order->saves && ! str_contains( $mark, 'Carrera' ), 'Marca de bodega con el instante y la solicitud, nunca la dirección: ' . $mark );
	n3_check( array( $sections['order_note'] ) === $order->notes && ! str_contains( $order->notes[0], 'Carrera' ), 'Una nota privada en el pedido, sin la dirección.' );
	// Guardada cifrada, con retención y solo para el equipo del hilo.
	$rows = $env['conn']->query( 'SELECT * FROM ' . n3_t( $env, 'address_requests' ) )->fetch_all( MYSQLI_ASSOC );
	n3_check( 1 === count( $rows ) && (int) $rows[0]['order_id'] === $w['id'] && '7' === $rows[0]['customer_id'] && $rows[0]['thread_id'] === $w['thread'], 'Una fila con pedido, clienta e hilo.' );
	n3_check( ! str_contains( (string) $rows[0]['cipher'], 'Carrera' ) && ! str_contains( (string) $rows[0]['cipher'], 'Bogot' ) && '' !== $rows[0]['cipher'], 'Cifrada: la dirección no está en claro.' );
	n3_check( (int) $rows[0]['expires_at'] === n3_now()->getTimestamp() + ChangeAddress::RETENTION_DAYS * 86400, 'Retención declarada.' );
	n3_check( N3_ADDRESS === json_decode( $env['crypto']->decrypt( (string) $rows[0]['cipher'], 'address_request:' . $rows[0]['id'] ), true )['address'], 'Se descifra con el contexto de su fila.' );
	$list = $sv['change']->requests_for_thread( $w['thread'], 1 );
	n3_check( 1 === count( $list ) && N3_ADDRESS === $list[0]['address'] && $w['id'] === $list[0]['order_id'], 'La asesora lee la solicitud completa.' );
	n3_check( array() === $sv['change']->requests_for_thread( $w['thread'], 2 ) && array() === $sv['change']->requests_for_thread( n3_uuid(), 1 ), 'Otro equipo o un hilo ajeno no ven nada.' );
	// Repetir lo mismo no duplica nada. Otra dirección actualiza la solicitud y avisa una vez más.
	$again = $sv['change']->handle( $w['thread'], 1, $w['id'], '  ' . N3_ADDRESS . '  ' );
	n3_check( 'duplicate' === $again['status'] && n3_say( $sections, 'address_duplicate', array( 'order' => '#' . $w['id'] ) ) === $again['message'], 'Repetición: duplicado.' );
	n3_check( 1 === n3_requests( $env ) && 1 === count( n3_internal( $env, $w['thread'] ) ) && 1 === count( $order->notes ), 'Sin otra fila, aviso ni nota.' );
	$upd = $sv['change']->handle( $w['thread'], 1, $w['id'], 'Calle 100 # 15-20, oficina 502, Bogotá' );
	n3_check( 'updated' === $upd['status'] && n3_say( $sections, 'address_updated', array( 'order' => '#' . $w['id'] ) ) === $upd['message'], 'Otra dirección actualiza.' );
	n3_check( $now_ts . '|' . $request_id === (string) $order->meta['_bsc_address_change_pending'] && 2 === $order->saves, 'La actualización renueva la marca, misma solicitud.' );
	n3_check( 1 === n3_requests( $env ) && 2 === count( n3_internal( $env, $w['thread'] ) ) && 'Calle 100 # 15-20, oficina 502, Bogotá' === $sv['change']->requests_for_thread( $w['thread'], 1 )[0]['address'], 'Una sola fila con la dirección vigente y un aviso más.' );
	n3_check( n3_say( $sections, 'team_note_updated', array( 'order' => '#' . $w['id'] ) ) === n3_internal( $env, $w['thread'] )[1]->body, 'Aviso de actualización.' );
	// Retención: lo vencido no se lista y la purga lo borra, retira la marca de bodega y lo deja anotado.
	n3_check( 0 === $sv['change']->purge() && 1 === n3_requests( $env ) && isset( $order->meta['_bsc_address_change_pending'] ), 'Vigente, se conserva.' );
	$e['clock']->set( n3_now()->modify( '+' . ( ChangeAddress::RETENTION_DAYS + 1 ) . ' days' ) );
	n3_check( array() === $sv['change']->requests_for_thread( $w['thread'], 1 ) && 1 === n3_requests( $env ), 'Vencida y aún no purgada: la asesora ya no la ve.' );
	n3_check( 1 === $sv['change']->purge() && 0 === n3_requests( $env ), 'Vencido, se borra.' );
	n3_check( ! isset( $order->meta['_bsc_address_change_pending'] ) && $sections['order_note_expired'] === $order->notes[ count( $order->notes ) - 1 ], 'La purga retira la marca y deja la nota de vencida.' );
	n3_check( 0 === $sv['change']->purge() && 2 === count( $order->notes ), 'Repetir la purga no repite nada.' );
	$e['clock']->set( n3_now() );
	echo "NEG03 cambio de dirección antes del despacho.\n";
}

/** Un pedido en preparación avisa a bodega; un hilo resuelto o con asesora se trata sin romper su estado. */
function n3_change_threads( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7, 'status' => 'preparing' ) );
	$r        = n3_services( $env )['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	n3_check( 'requested' === $r['status'], 'En preparación todavía se puede pedir.' );
	n3_check( n3_say( $sections, 'team_note_preparing', array( 'order' => '#' . $w['id'] ) ) === n3_internal( $env, $w['thread'] )[0]->body, 'Aviso con la advertencia de bodega.' );
	$human = n3_world( $env, array( 'verified' => 7, 'human' => true ) );
	$r     = n3_services( $env )['change']->handle( $human['thread'], 1, $human['id'], N3_ADDRESS );
	$row   = n3_thread_row( $env, $human['thread'] );
	n3_check( 'requested' === $r['status'] && 'human' === $row['state'] && 1 === count( n3_internal( $env, $human['thread'] ) ), 'Con una asesora activa conserva su estado y le deja el aviso.' );
	$done = n3_world( $env, array( 'verified' => 7, 'resolved' => true ) );
	$r    = n3_services( $env )['change']->handle( $done['thread'], 1, $done['id'], N3_ADDRESS );
	$row  = n3_thread_row( $env, $done['thread'] );
	n3_check( 'requested' === $r['status'] && 'waiting' === $row['state'] && 'address_change' === $row['reason'], 'Un hilo resuelto se reabre a espera: ' . json_encode( $row ) );
	foreach ( array( array( n3_uuid(), 1 ), array( $w['thread'], 2 ), array( $w['thread'], 0 ), array( '', 1 ), array( "x'--", 1 ) ) as $pair ) {
		$x = n3_services( $env )['change']->handle( $pair[0], $pair[1], $w['id'], N3_ADDRESS );
		n3_check( 'refused' === $x['status'] && 'no_thread' === $x['reason'] && n3_say( $sections, 'unavailable' ) === $x['message'], 'Hilo ajeno o de otro equipo.' );
	}
	echo "NEG03 cambio de dirección: hilos y bodega.\n";
}

/** Después del despacho no se admite y se explica. Nada se escribe. */
function n3_change_after( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$cases    = array(
		'con guía válida'           => array( 'status' => 'processing', 'code' => '123456789012' ),
		'estado enviado sin guía'   => array( 'status' => 'shipped' ),
		'estado completado'         => array( 'status' => 'completed' ),
		'entrega confirmada'        => array( 'status' => 'processing', 'delivered' => true ),
	);
	foreach ( $cases as $label => $opt ) {
		$w = n3_world( $env, array( 'verified' => 7 ) + $opt );
		$e = n3_mark( $env );
		$r = n3_services( $e )['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
		n3_check( 'refused' === $r['status'] && 'dispatched' === $r['reason'] && n3_say( $sections, 'address_dispatched', array( 'order' => '#' . $w['id'] ) ) === $r['message'], $label . ': ' . json_encode( $r ) );
		n3_check( 0 === n3_writes( $e ), $label . ': sin escrituras: ' . implode( ' || ', array_filter( array_slice( $e['db']->log, $e['mark'] ), static fn( string $s ): bool => ! preg_match( '/^\s*(SELECT|START TRANSACTION|COMMIT|ROLLBACK)/i', $s ) ) ) );
		n3_check( 0 === n3_requests( $env ) && array() === $w['order']->notes && 'bot' === n3_thread_row( $env, $w['thread'] )['state'] && array() === n3_internal( $env, $w['thread'] ), $label . ': nada escrito, hilo intacto.' );
		n3_check( 0 === preg_match( N3_PROMISES, $r['message'] ), $label . ': no promete fecha.' );
	}
	$cases = array(
		'cancelado'   => array( array( 'status' => 'cancelled', 'paid' => false ), 'closed', 'address_closed' ),
		'reembolsado' => array( array( 'status' => 'refunded' ), 'closed', 'address_closed' ),
		'recogida'    => array( array( 'status' => 'processing', 'methods' => array( 'local_pickup' ) ), 'pickup', 'pickup' ),
		'sin envío'   => array( array( 'status' => 'processing', 'methods' => array() ), 'closed', 'address_closed' ),
	);
	foreach ( $cases as $label => $case ) {
		$w = n3_world( $env, array( 'verified' => 7 ) + $case[0] );
		$r = n3_services( $env )['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
		n3_check( 'refused' === $r['status'] && $case[1] === $r['reason'] && n3_say( $sections, $case[2], array( 'order' => '#' . $w['id'] ) ) === $r['message'], $label . ': ' . json_encode( $r ) );
		n3_check( 0 === n3_requests( $env ) && array() === $w['order']->notes, $label . ': nada escrito.' );
	}
	echo "NEG03 cambio de dirección después del despacho y pedidos cerrados.\n";
}

/** Direcciones inválidas o con marcado no se guardan. */
function n3_change_invalid( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7 ) );
	$sv       = n3_services( $env );
	$bad      = array( '', '   ', 'x', 'Calle 1', 'Calle <b>45</b> # 12-34', str_repeat( 'Calle 45 ', 40 ), "Calle 45 # 12-34\x00 Bogotá", "Calle 45\n# 12-34 Bogotá {{url}}", 'visita https://malo.test/ ahora mismo', 'escríbeme a x@y.co por favor', '[[kb:t1r1]] Calle 45 # 12-34', 12345678, null, array( 'Calle 45 # 12-34' ), true );
	foreach ( $bad as $i => $address ) {
		$r = $sv['change']->handle( $w['thread'], 1, $w['id'], $address );
		n3_check( 'refused' === $r['status'] && 'invalid_address' === $r['reason'] && n3_say( $sections, 'address_invalid' ) === $r['message'], 'Dirección inválida #' . $i . ': ' . json_encode( $r ) );
	}
	n3_check( 0 === n3_requests( $env ) && array() === $w['order']->notes && 'bot' === n3_thread_row( $env, $w['thread'] )['state'], 'Nada guardado ni cambiado.' );
	foreach ( array( 0, -4, '12', 1.5, null ) as $order ) {
		$r = $sv['change']->handle( $w['thread'], 1, $order, N3_ADDRESS );
		n3_check( 'refused' === $r['status'] && 'not_found' === $r['reason'], 'Pedido inválido: no encontrado.' );
	}
	$ok = $sv['change']->handle( $w['thread'], 1, $w['id'], "  Carrera   15  #  82-30 \t Bogotá  " );
	n3_check( 'requested' === $ok['status'] && 'Carrera 15 # 82-30 Bogotá' === $sv['change']->requests_for_thread( $w['thread'], 1 )[0]['address'], 'Los espacios se normalizan antes de guardar.' );
	echo "NEG03 cambio de dirección: entradas inválidas.\n";
}

/** Fallos: almacén caído, catálogo incompleto y hilo que cambia entre la lectura y la escritura. */
function n3_change_failures( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7 ) );
	$sv       = n3_services( $env );
	$env['vault']->fail = true;
	$r                  = $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	$env['vault']->fail = false;
	n3_check( 'refused' === $r['status'] && 'busy' === $r['reason'] && n3_say( $sections, 'unavailable' ) === $r['message'] && ! str_contains( $r['message'], 'caído' ), 'Almacén caído: texto aprobado, sin detalle.' );
	n3_check( 0 === n3_requests( $env ) && 'bot' === n3_thread_row( $env, $w['thread'] )['state'] && array() === n3_internal( $env, $w['thread'] ) && array() === $w['order']->notes, 'Nada a medias: sin fila, sin cambio de hilo, sin aviso, sin nota.' );
	$env['copy']->drop = 'team_note';
	$r                 = $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	$env['copy']->drop = null;
	n3_check( 'refused' === $r['status'] && 'unavailable' === $r['reason'] && 0 === n3_requests( $env ) && 'bot' === n3_thread_row( $env, $w['thread'] )['state'], 'Catálogo incompleto: nada se guarda.' );
	// La identidad y el pedido que lanzan se leen como no verificada o no encontrado.
	$boom = new ChangeAddress( $env['store'], $env['work'], $env['clock'], $env['copy'], $env['tracking'], $env['vault']->ops(), static function ( string $t ): never {
		throw new RuntimeException( 'identidad caída' );
	}, static fn(): bool => true, static fn(): ?string => null );
	$r    = $boom->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	n3_check( 'refused' === $r['status'] && 'unverified' === $r['reason'] && null === $r['access'] && 0 === n3_requests( $env ), 'Identidad que lanza: no verificada.' );
	foreach ( array( 0, -1, '7', 7.0, true, null ) as $weird ) {
		$x = new ChangeAddress( $env['store'], $env['work'], $env['clock'], $env['copy'], $env['tracking'], $env['vault']->ops(), static fn( string $t ): mixed => $weird, static fn(): bool => true, static fn(): ?string => null );
		n3_check( 'unverified' === $x->handle( $w['thread'], 1, $w['id'], N3_ADDRESS )['reason'], 'Identidad inválida equivale a no verificada.' );
	}
	// Una asesora escribe justo entre la lectura y la escritura del hilo: se relee y termina bien.
	$racy = new class( $env['store'] ) implements BSC\Chat\Ports\ConversationStore {
		public int $times = 1;
		public int $bumps = 0;
		public function __construct( private BSC\Chat\Ports\ConversationStore $inner ) {}
		public function identity( Identity $identity ): Identity {
			return $this->inner->identity( $identity );
		}
		public function thread( string $identity_id, int $team_id ): Conversation {
			return $this->inner->thread( $identity_id, $team_id );
		}
		public function get( string $id, int $team_id ): ?Conversation {
			$read = $this->inner->get( $id, $team_id );
			if ( $this->times > 0 && null !== $read ) {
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
	};
	$race = new ChangeAddress( $racy, $env['work'], $env['clock'], $env['copy'], $env['tracking'], $env['vault']->ops(), static fn( string $t ): mixed => 7, static fn(): bool => true, static fn(): ?string => null );
	$r    = $race->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	n3_check( 'requested' === $r['status'] && 1 === $racy->bumps && 1 === n3_requests( $env ) && 'waiting' === n3_thread_row( $env, $w['thread'] )['state'], 'Hilo que cambia a la vez: se relee y queda una solicitud.' );
	echo "NEG03 cambio de dirección: fallos y competencia sobre el hilo.\n";
}

// ------------------------------------------------------------------ escenarios: ResendPayLink

/** Un pedido pendiente de esa clienta recibe su enlace de cobro, sin escribir nada ni crear otro. */
function n3_resend_pending( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$w        = n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
	$url      = 'https://tienda.test/finalizar-compra/order-pay/' . $w['id'] . '/?pay_for_order=true&key=' . $w['order']->key;
	$e        = n3_mark( $env );
	$r        = n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( 'sent' === $r['status'] && '' === $r['reason'] && null === $r['access'], 'Enlace listo: ' . json_encode( $r ) );
	n3_check( n3_say( $sections, 'link_ready', array( 'order' => '#' . $w['id'], 'url' => $url ) ) === $r['message'] && 1 === substr_count( $r['message'], 'https://' ), 'Texto aprobado con el enlace de cobro del pedido, una sola vez.' );
	n3_check( 0 === n3_writes( $e ) && array() === $w['order']->notes && 0 === $w['order']->saves, 'No escribe nada: ni filas, ni notas, ni estado.' );
	n3_check( 'bot' === n3_thread_row( $env, $w['thread'] )['state'] && 0 === n3_bot( $env, $w['thread'] ) && array() === n3_internal( $env, $w['thread'] ), 'El hilo no cambia: el mensaje lo entrega quien llama.' );
	n3_check( 1 === $e['st']->pay_calls && 0 === preg_match( N3_PROMISES, $r['message'] ), 'Una lectura del enlace; no promete fecha.' );
	// Falló el cobro: también se puede reintentar.
	$f = n3_world( $env, array( 'verified' => 7, 'status' => 'failed', 'paid' => false ) );
	n3_check( 'sent' === n3_services( $e )['resend']->handle( $f['thread'], 1, $f['id'] )['status'], 'Un cobro fallido admite reintento.' );
	echo "NEG03 reenvío del enlace de un pedido pendiente.\n";
}

/** Pagado, en verificación, cancelado, reembolsado o no cobrable: ni enlace ni lectura del enlace. */
function n3_resend_refused( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$cases    = array(
		'pagado y en proceso'                => array( array( 'status' => 'processing' ), 'paid', 'link_paid' ),
		'completado'                         => array( array( 'status' => 'completed' ), 'paid', 'link_paid' ),
		'en espera'                          => array( array( 'status' => 'on-hold', 'paid' => false ), 'paid', 'link_paid' ),
		'pendiente con fecha de pago'        => array( array( 'status' => 'pending', 'paid' => true ), 'paid', 'link_paid' ),
		'pendiente con transacción aprobada' => array( array( 'status' => 'pending', 'paid' => false, 'meta' => array( '_bsc_wompi_approved_id' => 'tx-1' ) ), 'paid', 'link_paid' ),
		'pendiente con revisión de cobro'    => array( array( 'status' => 'pending', 'paid' => false, 'meta' => array( '_bsc_payment_review_required' => '1' ) ), 'paid', 'link_paid' ),
		'cancelado'                          => array( array( 'status' => 'cancelled', 'paid' => false ), 'closed', 'link_closed' ),
		'reembolsado'                        => array( array( 'status' => 'refunded' ), 'closed', 'link_closed' ),
		'estado desconocido'                 => array( array( 'status' => 'abono-pendiente', 'paid' => false ), 'closed', 'link_closed' ),
	);
	foreach ( $cases as $label => $case ) {
		$w = n3_world( $env, array( 'verified' => 7 ) + $case[0] );
		$e = n3_mark( $env );
		$r = n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] );
		n3_check( 'refused' === $r['status'] && $case[1] === $r['reason'] && n3_say( $sections, $case[2], array( 'order' => '#' . $w['id'] ) ) === $r['message'], $label . ': ' . json_encode( $r ) );
		n3_check( 0 === $e['st']->pay_calls && 0 === $w['order']->url_reads && ! str_contains( $r['message'], 'https://' ) && 0 === n3_writes( $e ), $label . ': no se lee ni se muestra el enlace, no se escribe.' );
	}
	// El pedido pendiente que Woo ya no considera cobrable tampoco recibe enlace.
	$w                = n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
	$env['st']->payable = false;
	$r                = n3_services( $env )['resend']->handle( $w['thread'], 1, $w['id'] );
	$env['st']->payable = true;
	n3_check( 'refused' === $r['status'] && 'closed' === $r['reason'] && 0 === $w['order']->url_reads, 'Woo dice que no necesita cobro: sin enlace.' );
	// Un enlace que no es HTTPS, o ausente, no se envía.
	foreach ( array( false, 'http://tienda.test/p', 'javascript:alert(1)', "https://tienda.test/p\n", 'https://t.test/<b>', str_repeat( 'a', 600 ), 42 ) as $bad ) {
		$env['st']->pay_url = $bad;
		$r                  = n3_services( $env )['resend']->handle( $w['thread'], 1, $w['id'] );
		n3_check( 'refused' === $r['status'] && 'unavailable' === $r['reason'] && n3_say( $sections, 'unavailable' ) === $r['message'], 'Enlace no válido: no se envía.' );
	}
	// Una identidad que no sea un entero mayor que cero es «no verificada»: ni siquiera frente a un pedido de invitada (cliente cero).
	$guest = n3_world( $env, array( 'order' => true, 'customer' => 0, 'status' => 'pending', 'paid' => false ) );
	foreach ( array( 0, -1, '7', 7.0, true, null ) as $weird ) {
		$x = new ResendPayLink( $env['store'], $env['work'], $env['clock'], $env['copy'], $env['tracking'], $env['paid'], static fn(): bool => true, static fn( string $t ): mixed => $weird, static fn( int $id ): bool => true, static fn( int $id ): string => 'https://tienda.test/p', static fn(): ?string => null );
		n3_check( 'unverified' === $x->handle( $guest['thread'], 1, $guest['id'] )['reason'], 'Identidad inválida equivale a no verificada.' );
	}
	$env['st']->pay_url = new RuntimeException( 'woo caído' );
	$r                  = n3_services( $env )['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( 'unavailable' === $r['reason'] && ! str_contains( $r['message'], 'caído' ), 'Lectura del enlace caída: sin detalle.' );
	$env['st']->pay_url = null;
	echo "NEG03 reenvío: pedidos pagados, cancelados o ajenos.\n";
}

/** Repetir no genera otro enlace: la respuesta es idéntica y no deja rastro. */
function n3_resend_repeat( array $env ): void {
	$w   = n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
	$e   = n3_mark( $env );
	$sv  = n3_services( $e );
	$one = $sv['resend']->handle( $w['thread'], 1, $w['id'] );
	for ( $i = 0; $i < 4; ++$i ) {
		n3_check( $one === $sv['resend']->handle( $w['thread'], 1, $w['id'] ), 'Repetición ' . $i . ': misma respuesta (===).' );
	}
	n3_check( 0 === n3_writes( $e ) && array() === $w['order']->notes && 0 === $w['order']->saves && 'bot' === n3_thread_row( $env, $w['thread'] )['state'], 'Cinco peticiones, cero escrituras.' );
	n3_check( 1 === preg_match( '/key=' . preg_quote( $w['order']->key, '/' ) . '/', $one['message'] ), 'Siempre la llave del propio pedido: no hay un segundo enlace vivo.' );
	// Pagado entre dos peticiones: la segunda ya no entrega el enlace.
	$w['order']->status      = 'processing';
	$w['order']->has_paid_at = true;
	$two                     = $sv['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( 'refused' === $two['status'] && 'paid' === $two['reason'] && ! str_contains( $two['message'], 'https://' ), 'Se revalida el estado en cada petición.' );
	echo "NEG03 reenvío repetido.\n";
}

// ------------------------------------------------------------------ ronda 2: cobro en curso y aviso a bodega

/** Un cobro asíncrono en curso no recibe otro enlace; pasadas 24 horas pasa a una asesora. */
function n3_resend_paying( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$now      = n3_now()->getTimestamp();
	$base     = array( 'verified' => 7, 'status' => 'pending', 'paid' => false );
	$pending  = static fn( int $age ): array => array( 'meta' => array( '_bsc_wompi_pending_id' => 'tx-1', '_bsc_wompi_pending_at' => (string) ( $now - $age ) ) );
	$paying   = n3_say( $sections, 'link_paying' );
	// Reciente y justo en el límite de 24 horas: se espera, igual que SALE04, sin leer el enlace ni escribir.
	foreach ( array( 60, 86400 ) as $age ) {
		$w = n3_world( $env, $base + $pending( $age ) );
		$e = n3_mark( $env );
		$r = n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] );
		n3_check( 'refused' === $r['status'] && 'paying' === $r['reason'] && $paying === $r['message'] && null === $r['access'], 'Cobro en curso hace ' . $age . ' s: ' . json_encode( $r ) );
		n3_check( 0 === $e['st']->pay_calls && 0 === $w['order']->url_reads && 0 === n3_writes( $e ) && 'bot' === n3_thread_row( $env, $w['thread'] )['state'] && array() === n3_internal( $env, $w['thread'] ), 'Sin enlace, sin escrituras, hilo intacto.' );
	}
	// Más de 24 horas: una asesora lo revisa; el enlace no se entrega y el aviso queda una sola vez.
	$w = n3_world( $env, $base + $pending( 86401 ) );
	$e = n3_mark( $env );
	$r = n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( 'refused' === $r['status'] && 'review' === $r['reason'] && n3_say( $sections, 'link_paying_stale', array( 'order' => '#' . $w['id'] ) ) === $r['message'], 'Cobro atascado: ' . json_encode( $r ) );
	n3_check( 0 === $e['st']->pay_calls && 0 === $w['order']->url_reads && 0 === preg_match( N3_PROMISES, $r['message'] ), 'No entrega el enlace ni promete fecha.' );
	$row = n3_thread_row( $env, $w['thread'] );
	n3_check( 'waiting' === $row['state'] && ResendPayLink::REASON === $row['reason'], 'El hilo pasa a espera: ' . json_encode( $row ) );
	$notes = n3_internal( $env, $w['thread'] );
	n3_check( 1 === count( $notes ) && n3_say( $sections, 'team_note_paying', array( 'order' => '#' . $w['id'] ) ) === $notes[0]->body && array() === $w['order']->notes && 0 === $w['order']->saves, 'Un aviso interno; el pedido no se toca.' );
	$again = n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( $again === $r && 1 === count( n3_internal( $env, $w['thread'] ) ), 'Repetir la petición no repite el aviso.' );
	// Con una asesora ya atendiendo no se cambia el hilo ni se duplica nada; uno resuelto se reabre.
	$human = n3_world( $env, $base + $pending( 90000 ) + array( 'human' => true ) );
	$r     = n3_services( $e )['resend']->handle( $human['thread'], 1, $human['id'] );
	n3_check( 'review' === $r['reason'] && 'human' === n3_thread_row( $env, $human['thread'] )['state'] && array() === n3_internal( $env, $human['thread'] ), 'Con asesora activa no se toca el hilo.' );
	$done = n3_world( $env, $base + $pending( 90000 ) + array( 'resolved' => true ) );
	$r    = n3_services( $e )['resend']->handle( $done['thread'], 1, $done['id'] );
	n3_check( 'review' === $r['reason'] && 'waiting' === n3_thread_row( $env, $done['thread'] )['state'] && 1 === count( n3_internal( $env, $done['thread'] ) ), 'Un hilo resuelto se reabre a espera.' );
	// El cobro confirmado gana a la marca de cobro en curso; una marca incompleta no cuenta.
	$paid = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) + $pending( 60 ) );
	n3_check( 'paid' === n3_services( $e )['resend']->handle( $paid['thread'], 1, $paid['id'] )['reason'], 'Pagado: manda el cobro confirmado.' );
	foreach ( array( array( '_bsc_wompi_pending_id' => 'tx-1' ), array( '_bsc_wompi_pending_at' => (string) $now ), array( '_bsc_wompi_pending_id' => 'tx-1', '_bsc_wompi_pending_at' => 'ayer' ) ) as $meta ) {
		$w = n3_world( $env, $base + array( 'meta' => $meta ) );
		n3_check( 'sent' === n3_services( $e )['resend']->handle( $w['thread'], 1, $w['id'] )['status'], 'Una marca incompleta no cuenta como cobro en curso.' );
	}
	// La identidad va primero: sin verificar no se lee el cobro.
	$anon = n3_world( $env, array_merge( $base, $pending( 60 ), array( 'unverified' => 7, 'verified' => null, 'customer' => 7 ) ) );
	$r    = n3_services( n3_mark( $env ) )['resend']->handle( $anon['thread'], 1, $anon['id'] );
	n3_check( 'unverified' === $r['reason'] && 0 === n3_internal_count( $env, $anon['thread'] ), 'Sin verificar, el cobro en curso no se revela: ' . json_encode( $r ) );
	echo "NEG03 cobro en curso: espera, pasa a una asesora a las 24 horas y no cambia lo demás.\n";
}

/** @param array<string,mixed> $env Entorno. @param string $thread Hilo. */
function n3_internal_count( array $env, string $thread ): int {
	return count( n3_internal( $env, $thread ) );
}

/** Aviso a bodega: la marca nace con la solicitud, no lleva la dirección y se retira al atenderla, vencer o validar. */
function n3_address_mark( array $env ): void {
	$sections = n3_sections( (string) file_get_contents( __DIR__ . '/../../messages/es_CO/order-status.md' ) );
	$now      = n3_now()->getTimestamp();
	$w        = n3_world( $env, array( 'verified' => 7 ) );
	$sv       = n3_services( $env );
	$r        = $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	n3_check( 'requested' === $r['status'], 'Solicitud: ' . json_encode( $r ) );
	$id = (int) n3_val( $env, 'SELECT id FROM ' . n3_t( $env, 'address_requests' ) . ' WHERE order_id=' . $w['id'] );
	n3_check( array( 'at' => $now, 'request' => $id ) === $env['tracking']->address_change( $w['id'] ), 'La marca lleva el instante y la solicitud.' );
	n3_check( 1 === $w['order']->saves && 1 === count( $w['order']->notes ) && 'Cambio de dirección solicitado por chat; ver conversación.' === $w['order']->notes[0], 'Una nota que remite a la conversación, sin decir «pendiente».' );
	foreach ( array_merge( array_values( $w['order']->meta ), $w['order']->notes ) as $value ) {
		n3_check( ! str_contains( (string) $value, 'Carrera' ) && ! str_contains( (string) $value, '45' ), 'Ni la marca ni la nota llevan la dirección.' );
	}
	// Otra clienta u otro hilo no pueden atender la solicitud.
	$other = n3_world( $env, array( 'verified' => 8, 'order' => false ) );
	n3_check( false === $sv['change']->resolve_request( $other['thread'], 1, $id ) && null !== $env['tracking']->address_change( $w['id'] ) && 1 === n3_requests( $env ), 'Otro hilo no la atiende.' );
	n3_check( false === $sv['change']->resolve_request( $w['thread'], 1, $id + 99 ) && false === $sv['change']->resolve_request( $w['thread'], 2, $id ) && false === $sv['change']->resolve_request( $w['thread'], 1, 0 ), 'Solicitud inexistente, equipo ajeno o cero: no atiende.' );
	// La asesora la atiende: sale la marca, queda la nota, la solicitud se borra. Repetir no hace nada más.
	n3_check( true === $sv['change']->resolve_request( $w['thread'], 1, $id ), 'Atendida.' );
	n3_check( null === $env['tracking']->address_change( $w['id'] ) && 0 === n3_requests( $env ) && 'La solicitud por chat para modificar la dirección quedó atendida.' === $w['order']->notes[1] && 2 === count( $w['order']->notes ), 'Marca fuera, nota y solicitud borrada.' );
	$saves = $w['order']->saves;
	n3_check( false === $sv['change']->resolve_request( $w['thread'], 1, $id ) && $saves === $w['order']->saves && 2 === count( $w['order']->notes ), 'Repetir no escribe.' );
	// Una solicitud nueva sobre el mismo pedido vuelve a avisar.
	n3_check( 'requested' === $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS )['status'] && null !== $env['tracking']->address_change( $w['id'] ), 'Tras atenderla, otra solicitud vuelve a marcar.' );
	// Apagado: no lee ni escribe la marca.
	$e = n3_mark( $env );
	$e['st']->enabled = false;
	$off = n3_world( $env, array( 'verified' => 7 ) );
	n3_check( 'off' === n3_services( $e )['change']->handle( $off['thread'], 1, $off['id'], N3_ADDRESS )['status'] && array() === $off['order']->meta && 0 === $off['order']->saves, 'Apagado: el pedido queda sin marca.' );
	$e['st']->enabled = true;
	// Una marca ajena o dañada no se interpreta.
	foreach ( array( '', 'x|1', '0|1', '5|0', '5|1|2', '-5|1' ) as $bad ) {
		$o = n3_world( $env, array( 'verified' => 7, 'meta' => array( '_bsc_address_change_pending' => $bad ) ) );
		n3_check( null === $env['tracking']->address_change( $o['id'] ), 'Marca inválida «' . $bad . '».' );
	}
	n3_check( null === $env['tracking']->address_change( 1 ) && false === $env['tracking']->mark_address_change( 1, $now, 3 ) && false === $env['tracking']->clear_address_change( 1 ), 'Pedido inexistente.' );
	n3_check( false === $env['tracking']->mark_address_change( $w['id'], 0, 3 ) && false === $env['tracking']->mark_address_change( $w['id'], $now, 0 ), 'Marca con datos inválidos.' );
	echo "NEG03 aviso a bodega: marca con instante y solicitud, retirada al atenderla.\n";
}

/** Los pedidos de una cola de bodega: la pantalla de Pedidos BSC avisa y no guarda la guía sin validar la dirección. */
function n3_orders_screen( array $env ): void {
	$dir = sys_get_temp_dir() . '/n3-theme-' . bin2hex( random_bytes( 4 ) );
	mkdir( $dir . '/admin', 0700, true );
	file_put_contents( $dir . '/admin/class-bsc-orders-table.php', "<?php\nif ( ! class_exists( 'BSC_Admin_Orders_Table' ) ) {\n\tclass BSC_Admin_Orders_Table {\n\t\tpublic const STATUS_OPTIONS = array( 'wc-processing' => 'Recibido', 'wc-shipped' => 'Enviado', 'wc-cancelled' => 'Cancelado', 'bsc-archived' => 'Archivado' );\n\t}\n}\n" );
	file_put_contents( $dir . '/admin/class-bsc-order-labels.php', "<?php\n" );
	$GLOBALS['n3_theme'] = $dir;
	ini_set( 'error_log', $dir . '/php.log' );
	try {
		$GLOBALS['n3_actions'] = array();
		require_once __DIR__ . '/../../../../admin/bsc-orders-page.php';
		$post = static function ( int $id, array $extra = array() ): array {
			$_POST = array_merge(
				array(
					'order_id'      => $id,
					'tracking_code' => '123456789012',
					'tracking_link' => 'https://www.servientrega.com/rastreo?guia=123456789012',
				),
				$extra
			);
			try {
				bsc_ajax_save_tracking();
			} catch ( N3Json $json ) {
				return array( $json->ok, $json->data );
			}
			throw new RuntimeException( 'La respuesta no terminó la petición.' );
		};
		$html = static function ( array $orders ): string {
			ob_start();
			bsc_orders_render_address_notice( $orders );
			return (string) ob_get_clean();
		};
		// Sin la marca (el chat apagado o sin solicitud) la pantalla se comporta como antes.
		$plain = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		n3_check( '' === $html( array( $plain['order'] ) ) && '' === $html( array() ), 'Sin marca no aparece ningún aviso.' );
		[ $ok, $data ] = $post( $plain['id'] );
		n3_check( true === $ok && 'shipped' === $plain['order']->status && '123456789012' === $plain['order']->meta['_bsc_tracking_code'] && ! array_key_exists( '_bsc_address_change_pending', $plain['order']->meta ) && array() === $plain['order']->notes, 'Sin marca la guía se guarda y el pedido pasa a enviado, sin notas nuevas.' );
		n3_check( array() === array_filter( $GLOBALS['n3_actions'], static fn( array $a ): bool => 'bsc_address_change_validated' === $a[0] ), 'Sin marca no se avisa al chat.' );
		// Con la marca.
		$marked = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'meta' => array( '_bsc_address_change_pending' => '1766145600|41' ) ) );
		$out    = $html( array( $plain['order'], $marked['order'], 'no es un pedido' ) );
		n3_check( str_contains( $out, 'Cambio de dirección pendiente: revisa el chat antes de despachar' ) && str_contains( $out, '#' . $marked['id'] ) && ! str_contains( $out, '#' . $plain['id'] ), 'El aviso nombra solo el pedido marcado.' );
		[ $ok, $data ] = $post( $marked['id'] );
		n3_check( false === $ok && 'address_change_pending' === $data['code'] && str_contains( $data['message'], 'revisa el chat antes de despachar' ), 'Con la marca la guía no se guarda y se pide confirmar.' );
		n3_check( 'processing' === $marked['order']->status && ! isset( $marked['order']->meta['_bsc_tracking_code'] ) && '1766145600|41' === $marked['order']->meta['_bsc_address_change_pending'] && array() === $marked['order']->notes && 0 === $marked['order']->saves, 'Nada cambió: ni guía, ni estado, ni marca.' );
		foreach ( array( '0', '', 'yes', 'true' ) as $not ) {
			[ $ok, $data ] = $post( $marked['id'], array( 'address_validated' => $not ) );
			n3_check( false === $ok && 'address_change_pending' === $data['code'] && ! isset( $marked['order']->meta['_bsc_tracking_code'] ), 'Solo «1» confirma («' . $not . '»).' );
		}
		// Sin código no hay despacho: borrar la guía no pide confirmar.
		[ $ok ] = $post( $marked['id'], array( 'tracking_code' => '', 'tracking_link' => '' ) );
		n3_check( true === $ok && isset( $marked['order']->meta['_bsc_address_change_pending'] ), 'Vaciar la guía no es despachar: pasa y conserva la marca.' );
		// Confirmación: la marca sale, queda el rastro y se avisa al chat.
		[ $ok, $data ] = $post( $marked['id'], array( 'address_validated' => '1' ) );
		n3_check( true === $ok && 'shipped' === $marked['order']->status && '123456789012' === $marked['order']->meta['_bsc_tracking_code'] && ! isset( $marked['order']->meta['_bsc_address_change_pending'] ), 'Confirmada: se guarda la guía y sale la marca.' );
		$audit = array_values( array_filter( $marked['order']->notes, static fn( string $n ): bool => str_contains( $n, 'Ya validé la dirección' ) ) );
		n3_check( 1 === count( $audit ) && str_contains( $audit[0], 'Ana Bodega' ) && str_contains( $audit[0], '41' ) && ! str_contains( $audit[0], 'Carrera' ), 'Queda la nota de auditoría con quién y qué solicitud.' );
		$hooks = array_values( array_filter( $GLOBALS['n3_actions'], static fn( array $a ): bool => 'bsc_address_change_validated' === $a[0] ) );
		n3_check( 1 === count( $hooks ) && array( 'bsc_address_change_validated', $marked['id'], 41 ) === $hooks[0], 'El chat se entera para cerrar la solicitud.' );
		// Una vez retirada la marca, guardar de nuevo no pide nada.
		[ $ok ] = $post( $marked['id'] );
		n3_check( true === $ok && 1 === count( array_filter( $marked['order']->notes, static fn( string $n ): bool => str_contains( $n, 'Ya validé la dirección' ) ) ), 'Sin marca, guardar otra vez no repite la auditoría.' );
		// El cambio de estado a «enviado» pide la misma confirmación, uno a uno.
		$status = static function ( int $id, string $to, array $extra = array() ): array {
			$_POST = array_merge( array( 'order_id' => $id, 'status' => $to ), $extra );
			try {
				bsc_ajax_update_order_status();
			} catch ( N3Json $json ) {
				return array( $json->ok, $json->data );
			}
			throw new RuntimeException( 'La respuesta no terminó la petición.' );
		};
		$s = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'meta' => array( '_bsc_address_change_pending' => '1766145600|52' ) ) );
		[ $ok, $data ] = $status( $s['id'], 'shipped' );
		n3_check( false === $ok && 'address_change_pending' === $data['code'] && 'processing' === $s['order']->status && isset( $s['order']->meta['_bsc_address_change_pending'] ) && array() === $s['order']->notes, 'Estado enviado con marca: no cambia y pide confirmar.' );
		[ $ok ] = $status( $s['id'], 'shipped', array( 'address_validated' => '0' ) );
		n3_check( false === $ok && 'processing' === $s['order']->status, 'Solo «1» confirma el estado.' );
		[ $ok ] = $status( $s['id'], 'cancelled' );
		n3_check( true === $ok && 'cancelled' === $s['order']->status && isset( $s['order']->meta['_bsc_address_change_pending'] ), 'Otros estados no se tocan: pasan y conservan la marca.' );
		$s['order']->status = 'processing';
		[ $ok ] = $status( $s['id'], 'shipped', array( 'address_validated' => '1' ) );
		$vals = array_values( array_filter( $s['order']->notes, static fn( string $n ): bool => str_contains( $n, 'Ya validé la dirección' ) ) );
		n3_check( true === $ok && 'shipped' === $s['order']->status && ! isset( $s['order']->meta['_bsc_address_change_pending'] ) && 1 === count( $vals ) && str_contains( $vals[0], '52' ), 'Confirmado: cambia el estado, sale la marca y queda la auditoría.' );
		$clean = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		[ $ok ] = $status( $clean['id'], 'shipped' );
		n3_check( true === $ok && 'shipped' === $clean['order']->status && array() === $clean['order']->notes, 'Sin marca el estado cambia como siempre, sin notas nuevas.' );
		// En lote: los marcados se omiten y se avisa cuáles; el resto cambia; otros estados no se tocan.
		$batch = static function ( array $ids, string $to ): string {
			$_GET  = array( 'page' => 'bsc-orders' );
			$_POST = array( 'bsc_bulk_action' => 'bulk_update_status', 'bsc_export_nonce' => 'x', 'bsc_bulk_status' => $to, 'order_ids' => $ids );
			try {
				bsc_handle_bulk_export();
			} catch ( N3Redirect $redirect ) {
				return $redirect->url;
			}
			throw new RuntimeException( 'El lote no redirigió.' );
		};
		$b1 = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		$b2 = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'meta' => array( '_bsc_address_change_pending' => '1766145600|61' ) ) );
		$b3 = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'meta' => array( '_bsc_address_change_pending' => '1766145600|62' ) ) );
		$url = $batch( array( $b1['id'], $b2['id'], $b3['id'] ), 'wc-shipped' );
		n3_check( 'shipped' === $b1['order']->status && 'processing' === $b2['order']->status && 'processing' === $b3['order']->status && isset( $b2['order']->meta['_bsc_address_change_pending'] ) && array() === $b2['order']->notes, 'Lote: el marcado queda sin cambiar y con su marca.' );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		n3_check( '1' === $q['bsc_bulk_updated'] && $b2['id'] . ',' . $b3['id'] === $q['bsc_bulk_address_skipped'], 'Lote: cuenta lo cambiado y nombra lo omitido: ' . $url );
		$url = $batch( array( $b2['id'] ), 'wc-cancelled' );
		n3_check( 'cancelled' === $b2['order']->status && ! str_contains( $url, 'skipped' ), 'Lote: otro estado cambia aunque exista la marca y no avisa.' );
		$c1 = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		$url = $batch( array( $c1['id'] ), 'wc-shipped' );
		n3_check( 'shipped' === $c1['order']->status && ! str_contains( $url, 'skipped' ) && array() === $c1['order']->notes, 'Lote sin marca: todo como siempre y sin avisos.' );
		ob_start();
		bsc_orders_render_skipped_notice( $b2['id'] . ',' . $b3['id'] . ',x<' );
		$notice = (string) ob_get_clean();
		n3_check( str_contains( $notice, 'Quedaron sin cambiar: #' . $b2['id'] . ', #' . $b3['id'] . '.' ) && ! str_contains( $notice, 'x' ), 'El aviso del lote nombra los pedidos omitidos.' );
		// Una marca dañada no bloquea el despacho.
		$broken = n3_world( $env, array( 'verified' => 7, 'status' => 'processing', 'meta' => array( '_bsc_address_change_pending' => 'basura' ) ) );
		[ $ok ] = $post( $broken['id'] );
		n3_check( true === $ok, 'Una marca ilegible no bloquea.' );
	} finally {
		$GLOBALS['n3_theme'] = '';
		foreach ( glob( $dir . '/*/*' ) ?: array() as $file ) {
			unlink( $file );
		}
		foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
			is_dir( $file ) ? rmdir( $file ) : unlink( $file );
		}
		rmdir( $dir );
	}
	echo "NEG03 pantalla de pedidos: aviso, guía bloqueada hasta validar la dirección y sin marca todo igual.\n";
}

/** Retención: lo vencido no se lista, la purga retira la marca y la nota queda. Cubierto en `change_after`; aquí, la ventana exacta. */
function n3_expiry_window( array $env ): void {
	$w  = n3_world( $env, array( 'verified' => 7 ) );
	$sv = n3_services( $env );
	$sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	$edge = n3_now()->modify( '+' . ChangeAddress::RETENTION_DAYS . ' days' );
	$env['clock']->set( $edge->modify( '-1 second' ) );
	n3_check( 1 === count( $sv['change']->requests_for_thread( $w['thread'], 1 ) ) && 0 === $sv['change']->purge(), 'Un segundo antes de vencer, vigente.' );
	$env['clock']->set( $edge );
	n3_check( array() === $sv['change']->requests_for_thread( $w['thread'], 1 ) && 1 === n3_requests( $env ), 'Al vencer ya no se lista, aunque la fila siga.' );
	n3_check( 1 === $sv['change']->purge() && 0 === n3_requests( $env ) && null === $env['tracking']->address_change( $w['id'] ), 'La purga borra la fila y retira la marca.' );
	n3_check( 'La solicitud por chat para modificar la dirección venció sin atenderse y se borró.' === $w['order']->notes[1], 'Queda la nota de vencida.' );
	$env['clock']->set( n3_now() );
	echo "NEG03 retención: ventana exacta de vencimiento.\n";
}

/** El flujo de pago del tema no cambia: solo aparecen las dos marcas del cobro en curso. */
function n3_wompi_flow( array $env ): void {
	require_once __DIR__ . '/../../../../inc/payments/wompi-security.php';
	$source = (string) file_get_contents( __DIR__ . '/../../../../inc/payments/wompi-security.php' );
	n3_check( ! str_contains( $source, 'BSC\\Chat' ) && ! str_contains( $source, 'bsc_chat' ) && ! str_contains( $source, 'bsc-chat' ), 'El tema no depende del módulo: la marca se escribe con o sin chat.' );
	$tx    = static fn( int $id, string $id_tx, string $status ): object => (object) array(
		'reference'       => (string) $id,
		'id'              => $id_tx,
		'status'          => $status,
		'amount_in_cents' => 10000000,
		'currency'        => 'COP',
	);
	$state = static fn( WC_Order $o ): array => array( $o->status, $o->meta['_tx'] ?? '', $o->has_paid_at, count( array_filter( (array) ( $o->meta['_bsc_wompi_events'] ?? array() ) ) ), $o->notes, $o->saves );
	$new   = static function (): WC_Order {
		$id                                = random_int( 1000000, 900000000 );
		$order                             = new WC_Order( $id );
		$order->status                     = 'pending';
		$order->has_paid_at                = false;
		$GLOBALS['n3_orders'][ $id ]       = $order;
		return $order;
	};
	$paid = new WooPaid( $env['db'], $env['work'] );
	// PENDING (PSE, Nequi, transferencia): solo marca; el pedido sigue pendiente, con un guardado y sin notas.
	$o = $new();
	n3_check( 0 === $paid->payment_in_progress( $o->id ), 'Sin Wompi no hay cobro en curso.' );
	n3_check( true === bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-1', 'PENDING' ) ), 'PENDING se concilia.' );
	n3_check( array( 'pending', '', false, 1, array(), 1 ) === $state( $o ), 'PENDING no cambia estado, pago, notas ni guardados: ' . json_encode( $state( $o ) ) );
	$at = (int) $o->meta['_bsc_wompi_pending_at'];
	n3_check( 'tx-1' === $o->meta['_bsc_wompi_pending_id'] && abs( time() - $at ) <= 5 && $at === $paid->payment_in_progress( $o->id ), 'PENDING deja el id y su instante, y el libro los lee.' );
	// El mismo evento otra vez: ni cambia el instante ni escribe.
	$saves = $o->saves;
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-1', 'PENDING' ) );
	n3_check( $saves === $o->saves && $at === (int) $o->meta['_bsc_wompi_pending_at'], 'El mismo PENDING repetido no escribe.' );
	// Un intento nuevo cambia el id.
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-2', 'PENDING' ) );
	n3_check( 'tx-2' === $o->meta['_bsc_wompi_pending_id'] && 'pending' === $o->status, 'Otro intento pendiente renueva la marca.' );
	// Un resultado tardío de otra transacción no borra el cobro en curso; otro PENDING no reinicia el reloj.
	$o = $new();
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-A', 'PENDING' ) );
	$first = (int) $o->meta['_bsc_wompi_pending_at'];
	$o->meta['_bsc_wompi_pending_at'] = $first - 5000;
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-B', 'PENDING' ) );
	n3_check( 'tx-B' === $o->meta['_bsc_wompi_pending_id'] && $first - 5000 === (int) $o->meta['_bsc_wompi_pending_at'], 'Otro PENDING cambia el id pero no reinicia el instante.' );
	n3_check( $first - 5000 === $paid->payment_in_progress( $o->id ), 'El libro lee el instante original.' );
	foreach ( array( 'DECLINED', 'ERROR', 'VOIDED' ) as $late ) {
		bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-A', $late ) );
		n3_check( 'tx-B' === ( $o->meta['_bsc_wompi_pending_id'] ?? '' ) && $first - 5000 === $paid->payment_in_progress( $o->id ), $late . ' tardío de A: la marca de B sigue.' );
	}
	$o = $new();
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-A', 'PENDING' ) );
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-B', 'DECLINED' ) );
	n3_check( 'tx-A' === ( $o->meta['_bsc_wompi_pending_id'] ?? '' ) && $paid->payment_in_progress( $o->id ) > 0, 'A pendiente y B rechazada: la marca de A sigue.' );
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-B', 'APPROVED' ) );
	n3_check( 0 === $paid->payment_in_progress( $o->id ) && 'processing' === $o->status, 'Una aprobación, de la transacción que sea, quita la marca.' );
	// Cualquier resultado la quita.
	foreach ( array( 'DECLINED' => 'failed', 'ERROR' => 'failed', 'VOIDED' => 'failed', 'APPROVED' => 'processing' ) as $final => $status ) {
		$o = $new();
		bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-a', 'PENDING' ) );
		n3_check( $paid->payment_in_progress( $o->id ) > 0, $final . ': antes, en curso.' );
		bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-a', $final ) );
		n3_check( 0 === $paid->payment_in_progress( $o->id ) && ! array_key_exists( '_bsc_wompi_pending_id', $o->meta ) && ! array_key_exists( '_bsc_wompi_pending_at', $o->meta ), $final . ': la marca sale.' );
		n3_check( $status === $o->status, $final . ': el estado es el de siempre (' . $o->status . ').' );
		if ( 'APPROVED' === $final ) {
			n3_check( 'tx-a' === $o->meta['_tx'] && true === $o->has_paid_at && 'tx-a' === $o->meta['_bsc_wompi_approved_id'] && array( 'Pago Wompi verificado. Transacción: tx-a' ) === $o->notes, 'APPROVED: pago, transacción y nota como siempre.' );
		} else {
			n3_check( array() === $o->notes && false === $o->has_paid_at, $final . ': sin notas ni pago.' );
		}
	}
	// Un PENDING que llega con el pedido ya pagado no lo marca como en curso.
	$o = $new();
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-p', 'APPROVED' ) );
	bsc_wompi_reconcile_transaction( $tx( $o->id, 'tx-p2', 'PENDING' ) );
	n3_check( 0 === $paid->payment_in_progress( $o->id ) && 'processing' === $o->status, 'Pagado: un PENDING tardío no deja marca.' );
	// El resto de las marcas del pedido son las de siempre.
	// CON04: el tema guarda además el monto aprobado, para que el chat lo compare con el total del pedido (SALE05).
	$extra = array_diff( array_keys( $o->meta ), array( '_tx', '_bsc_wompi_events', '_bsc_wompi_approved_id', '_bsc_wompi_approved_cents' ) );
	n3_check( array() === $extra, 'Ninguna marca extra tras un cobro aprobado: ' . implode( ',', $extra ) );
	n3_check( '10000000' === (string) ( $o->meta['_bsc_wompi_approved_cents'] ?? '' ), 'El monto aprobado queda guardado en centavos.' );
	// Marcas malformadas en el libro.
	foreach ( array( array( '', '99' ), array( 'tx', '' ), array( 'tx', '0' ), array( 'tx', '-3' ), array( 'tx', 'abc' ) ) as [ $i, $t ] ) {
		$m = $new();
		$m->meta['_bsc_wompi_pending_id'] = $i;
		$m->meta['_bsc_wompi_pending_at'] = $t;
		n3_check( 0 === $paid->payment_in_progress( $m->id ), 'Marca malformada «' . $i . '|' . $t . '».' );
	}
	n3_check( 0 === $paid->payment_in_progress( 1 ), 'Pedido inexistente.' );
	echo "NEG03 flujo de pago del tema: PENDING marca, cualquier resultado la quita y lo demás no cambia.\n";
}

// ------------------------------------------------------------------ módulo apagado

/** Apagado: ni lecturas, ni escrituras, ni sentencias; el interruptor se lee en cada llamada. */
function n3_off( array $env ): void {
	$w                = n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
	$env['st']->enabled = false;
	$e                = n3_mark( $env );
	$e['st']->customer = 0;
	$sv               = n3_services( $e, $w['thread'] );
	$tool             = $sv['tool']->run( array() );
	$change           = $sv['change']->handle( $w['thread'], 1, $w['id'], N3_ADDRESS );
	$resend           = $sv['resend']->handle( $w['thread'], 1, $w['id'] );
	n3_check( true === $tool['empty'] && array() === $tool['items'] && 0.0 === $tool['confidence'], 'Herramienta apagada: vacía.' );
	n3_check( 'off' === $change['status'] && '' === $change['message'] && 'off' === $resend['status'] && '' === $resend['message'], 'Cambio de dirección y reenvío apagados: sin texto.' );
	n3_check( 0 === $GLOBALS['n3_reads'] && 0 === $e['st']->orders && 0 === $e['st']->customer && 0 === $e['st']->pay_calls && 0 === $e['copy']->renders, 'Sin leer pedidos, identidad, enlaces ni plantillas.' );
	n3_check( count( $e['db']->log ) === $e['mark'] && 0 === n3_requests( $env ) && array() === $w['order']->notes, 'Sin una sola sentencia nueva (salvo el recuento de la prueba).' );
	$env['st']->enabled = true;
	n3_check( 'sent' === n3_services( $env )['resend']->handle( $w['thread'], 1, $w['id'] )['status'], 'Al encenderlo funciona sin reiniciar.' );
	echo "NEG03 módulo apagado.\n";
}

// ------------------------------------------------------------------ dos procesos

/**
 * Parte hija: reconstruye su pila, espera la señal y ejecuta la operación.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $job Trabajo serializado por el padre.
 */
function n3_child( array $env, array $job ): void {
	$order           = new WC_Order( (int) $job['id'] );
	$order->customer = (int) $job['customer'];
	$order->status   = (string) $job['status'];
	$order->key      = (string) $job['key'];
	$order->has_paid_at = (bool) $job['paid'];
	$GLOBALS['n3_orders'][ $order->id ] = $order;
	$sv = n3_services( $env, (string) $job['thread'] );
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		$r = 'address' === $job['op']
			? $sv['change']->handle( (string) $job['thread'], 1, (int) $job['id'], (string) $job['address'] )
			: $sv['resend']->handle( (string) $job['thread'], 1, (int) $job['id'] );
		fwrite( STDOUT, 'RESULT ' . $r['status'] . ' ' . $r['reason'] . ' ' . md5( $r['message'] ) . "\n" );
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Lanza dos hijos con el mismo trabajo, los sincroniza y recoge sus resultados.
 *
 * @param string              $prefix Prefijo.
 * @param array<string,mixed> $job Trabajo.
 * @param list<string>        $addresses Dirección de cada hijo.
 * @return list<string>
 */
function n3_race( string $prefix, array $job, array $addresses ): array {
	$procs = array();
	foreach ( $addresses as $address ) {
		$payload = json_encode( $job + array( 'address' => $address ), JSON_THROW_ON_ERROR );
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $payload ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		n3_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		$line = fgets( $p[1][1] );
		n3_check( "READY\n" === $line, 'El hijo no quedó listo: ' . trim( (string) $line ) );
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

/** @param array<string,mixed> $w Mundo. @param string $op Operación. @return array<string,mixed> */
function n3_job( array $w, string $op ): array {
	return array(
		'op'       => $op,
		'id'       => $w['id'],
		'thread'   => $w['thread'],
		'customer' => $w['order']->customer,
		'status'   => $w['order']->status,
		'key'      => $w['order']->key,
		'paid'     => $w['order']->has_paid_at,
	);
}

/** Dos procesos piden lo mismo a la vez: una solicitud, un duplicado, un aviso. Con otra dirección, una creada y una actualizada. */
function n3_concurrent( array $env, string $prefix ): void {
	for ( $round = 0; $round < 5; ++$round ) {
		$w   = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		$out = n3_race( $prefix, n3_job( $w, 'address' ), array( N3_ADDRESS, N3_ADDRESS ) );
		$req = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT requested ' ) ) );
		$dup = array_values( array_filter( $out, static fn( string $l ): bool => str_starts_with( $l, 'RESULT duplicate ' ) ) );
		n3_check( 1 === count( $req ) && 1 === count( $dup ), 'Dirección ronda ' . $round . ': una solicitud y un duplicado: ' . implode( ' | ', $out ) );
		n3_check( 1 === (int) n3_val( $env, 'SELECT COUNT(*) FROM ' . n3_t( $env, 'address_requests' ) . ' WHERE order_id=' . $w['id'] ) && 1 === count( n3_internal( $env, $w['thread'] ) ), 'Una fila y un aviso.' );
		n3_check( 'waiting' === n3_thread_row( $env, $w['thread'] )['state'], 'El hilo quedó en espera una sola vez.' );
	}
	for ( $round = 0; $round < 3; ++$round ) {
		$w   = n3_world( $env, array( 'verified' => 7, 'status' => 'processing' ) );
		$out = n3_race( $prefix, n3_job( $w, 'address' ), array( N3_ADDRESS, 'Calle 100 # 15-20, oficina 502, Bogotá' ) );
		$st  = array_map( static fn( string $l ): string => explode( ' ', $l )[1] ?? '', $out );
		sort( $st );
		n3_check( array( 'requested', 'updated' ) === $st, 'Otras direcciones ronda ' . $round . ': creada y actualizada: ' . implode( ' | ', $out ) );
		n3_check( 1 === (int) n3_val( $env, 'SELECT COUNT(*) FROM ' . n3_t( $env, 'address_requests' ) . ' WHERE order_id=' . $w['id'] ) && 2 === count( n3_internal( $env, $w['thread'] ) ), 'Una fila y dos avisos.' );
	}
	for ( $round = 0; $round < 3; ++$round ) {
		$w   = n3_world( $env, array( 'verified' => 7, 'status' => 'pending', 'paid' => false ) );
		$out = n3_race( $prefix, n3_job( $w, 'link' ), array( '', '' ) );
		n3_check( 2 === count( $out ) && $out[0] === $out[1] && str_starts_with( $out[0], 'RESULT sent ' ), 'Reenvío ronda ' . $round . ': dos respuestas idénticas: ' . implode( ' | ', $out ) );
		n3_check( 0 === (int) n3_val( $env, 'SELECT COUNT(*) FROM ' . n3_t( $env, 'address_requests' ) . ' WHERE order_id=' . $w['id'] ) && 'bot' === n3_thread_row( $env, $w['thread'] )['state'] && array() === n3_internal( $env, $w['thread'] ), 'Sin escrituras.' );
	}
	echo "NEG03 dos procesos a la vez.\n";
}

// ------------------------------------------------------------------ arranque

$root    = dirname( __DIR__, 2 );
$source  = (string) file_get_contents( $root . '/messages/es_CO/order-status.md' );
$markers = ( new ReflectionClassConstant( MarkdownReplies::class, 'MARKERS' ) )->getValue();
$wired   = isset( $markers['order-status'] );
$real    = new MarkdownReplies( array( 'messages/es_CO/order-status.md' => array( 'text' => $source ) ) );
$copy    = new N3Mirror( $real, $root, $wired );
if ( ! $wired && '--child' !== ( $argv[1] ?? '' ) ) {
	echo "NEG03 nota: MarkdownReplies::MARKERS aún no trae 'order-status'; se usó la réplica N3Mirror.\n";
}

n3_check( 'review' === OrderRequest::intent( 'Necesito cambiar mi pedido' ), 'Cambios requieren revisión.' );
n3_check( 'account' === OrderRequest::intent( '¿Ya estoy registrada?' ), 'Cuenta se verifica fuera del texto.' );
n3_check( 'paylink' === OrderRequest::intent( 'Reenvíame el enlace de Wompi del pedido #123' ), 'Reenvío solicitado.' );
n3_check( '' === OrderRequest::intent( 'No me envíes el link de pago' ), 'Negación.' );
n3_check( 123 === OrderRequest::number( 'Cambiar la dirección del pedido #123 a Calle 2' ), 'Referencia inequívoca.' );
n3_check( 0 === OrderRequest::number( 'pedido 123 o pedido 456' ) && 0 === OrderRequest::number( 'pedido 123 y 456' ), 'Varios pedidos.' );
n3_check( 0 === OrderRequest::number( 'pedido reciente' ), 'Sin referencia no se adivina el pedido.' );

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' )
	|| ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
	|| (int) $endpoint[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name )
	|| '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "NEG03 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "NEG03 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
$tables   = array( 'identities', 'threads', 'messages', 'reads', 'changes', 'address_requests' );
$ddl_addr = "CREATE TABLE {prefix}bsc_chat_address_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_fp BINARY(32) NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  address_fp BINARY(32) NOT NULL,
  cipher MEDIUMBLOB NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_order (order_fp),
  KEY by_thread (thread_id),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
try {
	n3_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		$payload = json_decode( (string) ( $argv[3] ?? '' ), true, 512, JSON_THROW_ON_ERROR );
		n3_child( n3_env( $conn, $prefix, $copy ), $payload );
	} else {
		n3_template( $source );
		n3_check( '0' === n3_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( $tables as $table ) {
			$sql = 'address_requests' === $table ? $ddl_addr : $ddl[ $table ];
			n3_check( true === $conn->query( strtr( $sql, array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_' . $table . ': ' . $conn->error );
			$owned = true;
		}
		$list = array(
			'tool_verified'   => 'n3_tool_verified',
			'tool_stages'     => 'n3_tool_stages',
			'tool_unverified' => 'n3_tool_unverified',
			'tool_code'       => 'n3_tool_code_only',
			'other_customer'  => 'n3_other_customer',
			'tool_edges'      => 'n3_tool_edges',
			'change_before'   => 'n3_change_before',
			'change_threads'  => 'n3_change_threads',
			'change_after'    => 'n3_change_after',
			'change_invalid'  => 'n3_change_invalid',
			'change_failures' => 'n3_change_failures',
			'resend_pending'  => 'n3_resend_pending',
			'resend_refused'  => 'n3_resend_refused',
			'resend_repeat'   => 'n3_resend_repeat',
			'resend_paying'   => 'n3_resend_paying',
			'address_mark'    => 'n3_address_mark',
			'expiry_window'   => 'n3_expiry_window',
			'orders_screen'   => 'n3_orders_screen',
			'wompi_flow'      => 'n3_wompi_flow',
			'off'             => 'n3_off',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$GLOBALS['n3_orders'] = array();
				n3_check( true === $conn->query( "DELETE FROM `{$prefix}bsc_chat_address_requests`" ), 'Vaciar solicitudes: ' . $conn->error );
				$env = n3_env( $conn, $prefix, $copy );
				try {
					$list[ $label ]( $env );
				} catch ( Throwable $error ) {
					throw new RuntimeException( ( 'rev' === $pass_name ? '[orden inverso] ' : '' ) . $label . ': ' . $error->getMessage(), 0, $error );
				}
			}
		}
		$GLOBALS['n3_orders'] = array();
		n3_concurrent( n3_env( $conn, $prefix, $copy ), $prefix );
		// Sin residuos: al borrar las tablas del prefijo no queda ninguna.
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$owned = false;
		n3_check( '0' === n3_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "NEG03 OK: estado del pedido, cambio de dirección antes y después del despacho, reenvío del enlace, pedidos de otra clienta, vínculo por código, módulo apagado, procesos a la vez y repetición sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'NEG03 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		foreach ( $tables as $table ) {
			$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
	}
	$conn->close();
}
exit( $exit );
