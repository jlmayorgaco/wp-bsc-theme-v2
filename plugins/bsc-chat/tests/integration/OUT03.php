<?php
/**
 * Evitar duplicar contacto con correo (OUT03).
 *
 * Sobre la base desechable. La reserva (`ReserveContact` y su almacén) es la real; el tema (`emails/bsc-followup-emails.php` y
 * `inc/abandoned-cart.php`) se carga tal cual, con dobles de WordPress y de `wp_mail`. Las condiciones de la persona (permiso,
 * baja, compra, incidencia) viven en una tabla de ensayo que leen todos los procesos. Datos sintéticos, sin red. La lista corre
 * directa e invertida, y dos procesos reales compiten por el mismo carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Infrastructure\Store\ContactReservations;
use BSC\Chat\Ports\ContactFacts;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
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

// ------------------------------------------------------------------ dobles de WordPress

$GLOBALS['o3_hooks']     = array();
$GLOBALS['o3_opts']      = array();
$GLOBALS['o3_opt_cache'] = array();
$GLOBALS['o3_users']     = array();
$GLOBALS['o3_orders']    = array();
$GLOBALS['o3_mails']     = array();
$GLOBALS['o3_mail_mode'] = 'ok';
$GLOBALS['o3_on_send']   = null;

/** @param string $name Gancho. @param callable $fn Función. @param int $priority Prioridad. @param int $args Argumentos. */
function add_filter( string $name, callable $fn, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['o3_hooks'][ $name ][] = array( $priority, $fn, $args );
	return true;
}

/** @param string $name Gancho. @param callable $fn Función. @param int $priority Prioridad. @param int $args Argumentos. */
function add_action( string $name, callable $fn, int $priority = 10, int $args = 1 ): bool {
	return add_filter( $name, $fn, $priority, $args );
}

/** @param string $name Gancho. @param callable $fn Función. @param int $priority Prioridad. */
function remove_filter( string $name, callable $fn, int $priority = 10 ): bool {
	foreach ( $GLOBALS['o3_hooks'][ $name ] ?? array() as $i => $hook ) {
		if ( $hook[1] === $fn && $hook[0] === $priority ) {
			unset( $GLOBALS['o3_hooks'][ $name ][ $i ] );
			return true;
		}
	}
	return false;
}

/** @param string $name Gancho. @param callable $fn Función. @param int $priority Prioridad. */
function remove_action( string $name, callable $fn, int $priority = 10 ): bool {
	return remove_filter( $name, $fn, $priority );
}

/** @param string $name Gancho. */
function has_filter( string $name ): bool {
	return ! empty( $GLOBALS['o3_hooks'][ $name ] );
}

/** @param string $name Gancho. @param mixed $value Valor. @param mixed ...$rest Argumentos. */
function apply_filters( string $name, mixed $value, mixed ...$rest ): mixed {
	$hooks = $GLOBALS['o3_hooks'][ $name ] ?? array();
	usort( $hooks, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
	foreach ( $hooks as $hook ) {
		$value = ( $hook[1] )( ...array_slice( array_merge( array( $value ), $rest ), 0, $hook[2] ) );
	}
	return $value;
}

/** @param string $name Gancho. @param mixed ...$args Argumentos. */
function do_action( string $name, mixed ...$args ): void {
	$hooks = $GLOBALS['o3_hooks'][ $name ] ?? array();
	usort( $hooks, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
	foreach ( $hooks as $hook ) {
		( $hook[1] )( ...array_slice( $args, 0, $hook[2] ) );
	}
}

/** Opción con caché de objetos como WordPress: `o3_opts` es la base y `o3_opt_cache` la caché de este proceso. @param string $key Opción. @param mixed $default Valor por defecto. */
function get_option( string $key, mixed $default = false ): mixed {
	if ( array_key_exists( $key, $GLOBALS['o3_opt_cache'] ) ) {
		return $GLOBALS['o3_opt_cache'][ $key ];
	}
	if ( ! array_key_exists( $key, $GLOBALS['o3_opts'] ) ) {
		return $default;
	}
	$GLOBALS['o3_opt_cache'][ $key ] = $GLOBALS['o3_opts'][ $key ];
	return $GLOBALS['o3_opts'][ $key ];
}

/** @param string $key Opción. @param mixed $value Valor. @param mixed $autoload Autocarga. */
function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
	$GLOBALS['o3_opts'][ $key ]      = $value;
	$GLOBALS['o3_opt_cache'][ $key ] = $value;
	return true;
}

/** @param string $key Clave. @param string $group Grupo. */
function wp_cache_delete( string $key, string $group = '' ): bool {
	if ( 'options' === $group ) {
		unset( $GLOBALS['o3_opt_cache'][ $key ] );
	}
	return true;
}

/** Otro proceso escribe la opción: llega a la base pero no a la caché de este. @param string $key Opción. @param mixed $value Valor. */
function o3_external_write( string $key, mixed $value ): void {
	$GLOBALS['o3_opts'][ $key ] = $value;
}

/** @param string $field Campo. @param string $value Valor. @return WP_User|false */
function get_user_by( string $field, string $value ): WP_User|false {
	$id = $GLOBALS['o3_users'][ strtolower( $value ) ] ?? 0;
	return $id > 0 ? new WP_User( $id ) : false;
}

function wp_timezone(): DateTimeZone {
	return new DateTimeZone( 'UTC' );
}

/** @param string $text Texto. */
function sanitize_text_field( string $text ): string {
	return trim( $text );
}

/** Usuario de ensayo. */
class WP_User {
	/** @param int $ID Identificador. */
	public function __construct( public int $ID = 0 ) {}
}

/** @param mixed $value Valor. */
function absint( mixed $value ): int {
	return abs( (int) $value );
}

/** @param string $key Clave. */
function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( $key ) );
}

/** @param int $length Largo. @param bool $special Especiales. @param bool $extra Extra. */
function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string {
	return substr( bin2hex( random_bytes( 8 ) ), 0, $length );
}

/** @param mixed $thing Valor. */
function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}

/** Error de ensayo. */
class WP_Error {
	/** @param string $code Código. @param string $message Mensaje. */
	public function __construct( private string $code = '', private string $message = '' ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

/** Presencia de WooCommerce para las rutas de seguimiento. */
class WooCommerce {}

/** Cupón de ensayo: la API existe pero no genera códigos, o falla si se pide. */
class WC_Coupon {}

/** @param string $code Código. */
function wc_format_coupon_code( string $code ): string {
	if ( ! empty( $GLOBALS['o3_coupon_throw'] ) ) {
		throw new RuntimeException( 'coupon_api_down' );
	}
	return '';
}

/** @param string $code Código. */
function wc_get_coupon_id_by_code( string $code ): int {
	return 0;
}

/** Pedido de ensayo con lo que leen los seguimientos. */
class WC_Order {
	/** @param int $id Pedido. @param string $email Correo. @param int $user Cuenta. */
	public function __construct( public int $id = 0, public string $email = '', public int $user = 0 ) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_status(): string {
		return 'completed';
	}

	public function get_user_id(): int {
		return $this->user;
	}

	public function get_billing_email(): string {
		return $this->email;
	}

	public function get_billing_first_name(): string {
		return 'Ana';
	}

	public function get_date_created(): ?object {
		return null;
	}

	/** @param string $type Tipo. @return list<object> */
	public function get_items( string $type = '' ): array {
		return array(
			new class() {
				public function get_product_id(): int {
					return 1;
				}
			},
		);
	}

	/** @param string $key Clave. @param mixed $value Valor. */
	public function update_meta_data( string $key, mixed $value ): void {}

	public function save_meta_data(): void {}
}

/** Producto recomendable de ensayo. */
class WC_Product {
	public function get_id(): int {
		return 2;
	}

	public function get_status(): string {
		return 'publish';
	}

	public function is_purchasable(): bool {
		return true;
	}

	public function is_in_stock(): bool {
		return true;
	}

	public function get_image_id(): int {
		return 0;
	}

	public function get_name(): string {
		return 'Crema';
	}

	public function get_total_sales(): int {
		return 5;
	}
}

/** Catálogo de ensayo: un candidato en la misma categoría. */
class BSC_Growth_Plugin {
	/** @param array<string,mixed> $args Filtros. @return list<int> */
	public static function products( array $args ): array {
		return array( 2 );
	}
}

/** @param int $id Producto. */
function wc_get_product( int $id ): ?WC_Product {
	return 2 === $id ? new WC_Product() : null;
}

/** @param int $id Entrada. @param string $taxonomy Taxonomía. @param array<string,mixed> $args Opciones. @return list<string> */
function wp_get_post_terms( int $id, string $taxonomy, array $args = array() ): array {
	return array( 'cuidado' );
}

/** @param int $id Entrada. */
function get_permalink( int $id ): string {
	return 'https://bsc.test/?p=' . $id;
}

/** @param int $id Adjunto. @param string $size Tamaño. */
function wp_get_attachment_image_url( int $id, string $size = '' ): string {
	return '';
}

/** @param int $id Pedido. */
function wc_get_order( int $id ): ?WC_Order {
	return $GLOBALS['o3_orders'][ $id ] ?? null;
}

/** @param string $type Tipo. */
function current_time( string $type ): string|int {
	return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' );
}

/** @param string $scheme Esquema. */
function wp_salt( string $scheme = 'auth' ): string {
	return 'sal-de-ensayo-' . $scheme;
}

/** @param string $email Correo. */
function sanitize_email( string $email ): string {
	return trim( $email );
}

/** @param string $email Correo. */
function is_email( string $email ): bool {
	return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
}

/** @param mixed $data Datos. @param int $flags Opciones. @param int $depth Profundidad. */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** @param array<int,array<string,mixed>> $list Lista. @param string $field Campo. @return list<mixed> */
function wp_list_pluck( array $list, string $field ): array {
	return array_map( static fn( array $item ): mixed => $item[ $field ] ?? null, $list );
}

/** @param string $text Texto. */
function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}

/** @param string $path Ruta. */
function home_url( string $path = '' ): string {
	return 'https://bsc.test' . $path;
}

function wc_get_checkout_url(): string {
	return 'https://bsc.test/checkout/';
}

/** @param array<string,string> $args Parámetros. @param string $url URL. */
function add_query_arg( array $args, string $url ): string {
	return $url . '?' . http_build_query( $args );
}

/** Error de envío del doble de wp_mail. */
final class O3MailError {}

/** Doble de wp_mail: aplica el filtro de entrada como WordPress y se comporta según el modo. */
function wp_mail( string $to, string $subject, string $message, mixed $headers = '' ): bool {
	apply_filters( 'wp_mail', array( 'to' => $to ) );
	$mode = (string) $GLOBALS['o3_mail_mode'];
	if ( 'ok' === $mode ) {
		$GLOBALS['o3_mails'][] = $to;
		return true;
	}
	if ( 'fail_error' === $mode ) {
		do_action( 'wp_mail_failed', new O3MailError() );
		return false;
	}
	if ( 'throw_after' === $mode ) {
		$GLOBALS['o3_mails'][] = $to;
		throw new RuntimeException( 'after_send' );
	}
	return false; // fail_silent: ni éxito ni error. Ambiguo.
}

/** Doble de la plantilla: genera el cuerpo y llama a wp_mail. */
function bsc_send_email_from_template( string $to, string $subject, string $template, array $vars = array(), array $headers = array() ): bool {
	if ( is_callable( $GLOBALS['o3_on_send'] ) ) {
		( $GLOBALS['o3_on_send'] )( $to );
	}
	if ( 'throw_before' === $GLOBALS['o3_mail_mode'] ) {
		throw new RuntimeException( 'before_send' );
	}
	if ( 'no_body' === $GLOBALS['o3_mail_mode'] ) {
		return false; // La plantilla no generó cuerpo: nunca llegó a wp_mail.
	}
	return wp_mail( $to, $subject, 'cuerpo' );
}

$GLOBALS['o3_now'] = null;
add_filter( 'bsc_marketing_reminder_now', static fn( int $now ): int => is_int( $GLOBALS['o3_now'] ) ? $GLOBALS['o3_now'] : $now );
require_once __DIR__ . '/../../../../emails/bsc-followup-emails.php';
require_once __DIR__ . '/../../../../inc/abandoned-cart.php';

/** Superficie mínima de wpdb sobre una conexión real. */
final class Out03Db {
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

	/** @param string $text Texto. */
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Out03Db::class, 'wpdb' );

/** Condiciones de la persona en una tabla compartida por todos los procesos del ensayo. */
final class Out03Facts implements ContactFacts {
	/**
	 * Lo que recibió cada lectura.
	 *
	 * @var list<array<int,mixed>>
	 */
	public static array $seen = array();

	/** @param Out03Db $db Base. */
	public function __construct( private Out03Db $db ) {}

	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. @return array<string,mixed> */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		$t = $this->db->prefix . 'out03_facts';
		self::$seen[] = array( $purpose, $person, $channel, $subject );
		$this->db->query( $this->db->prepare( "UPDATE `{$t}` SET n_reads=n_reads+1 WHERE person=%s", $person ) );
		$row = $this->db->get_row( $this->db->prepare( "SELECT authorized,withdrawn,purchase_at,issue_open,n_reads,withdraw_on_read FROM `{$t}` WHERE person=%s", $person ) );
		if ( null === $row ) {
			return array(
				'authorized' => false,
				'withdrawn'  => false,
				'purchased'  => false,
				'issue_open' => false,
			);
		}
		$late = (int) $row['withdraw_on_read'] > 0 && (int) $row['n_reads'] >= (int) $row['withdraw_on_read'];
		return array(
			'authorized' => 1 === (int) $row['authorized'],
			'withdrawn'  => $late || 1 === (int) $row['withdrawn'],
			'purchased'  => (int) $row['purchase_at'] > (int) ( $subject['origin_at'] ?? 0 ),
			'issue_open' => 1 === (int) $row['issue_open'],
		);
	}
}

/** Facts que devuelve valores que no son booleanos. */
final class Out03DirtyFacts implements ContactFacts {
	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. @return array<string,mixed> */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return array(
			'authorized' => 'yes',
			'withdrawn'  => 0,
			'purchased'  => null,
		);
	}
}

/** Facts que delega, pero lanza las primeras `$fail` veces. */
final class Out03FlakyFacts implements ContactFacts {
	/** @param ContactFacts $inner Lectura real. @param int $fail Lecturas que fallan. */
	public function __construct( private ContactFacts $inner, public int $fail = 1 ) {}

	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. @return array<string,mixed> */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		if ( $this->fail > 0 ) {
			--$this->fail;
			throw new RuntimeException( 'facts_down' );
		}
		return $this->inner->facts( $purpose, $person, $channel, $subject );
	}
}

/** Facts que falla. */
final class Out03BrokenFacts implements ContactFacts {
	/** @param string $purpose Motivo. @param string $person Persona. @param string $channel Canal. @param array<string,mixed> $subject Sujeto. @return array<string,mixed> */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		throw new RuntimeException( 'facts_down' );
	}
}

// ------------------------------------------------------------------ utilidades de la suite

/** @param bool $ok Condición esperada. @param string $message Diagnóstico. @throws RuntimeException Si falla. */
function o3_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Pila sobre una conexión.
 *
 * @param mysqli $conn Conexión.
 * @param string $prefix Prefijo.
 * @return array<string,mixed>
 */
function o3_env( mysqli $conn, string $prefix ): array {
	$db      = new Out03Db( $conn, $prefix );
	$store   = new ContactReservations( $db );
	$facts   = new Out03Facts( $db );
	$reserve = new ReserveContact( $store, $facts );
	return compact( 'conn', 'prefix', 'db', 'store', 'facts', 'reserve' );
}

/** @param array<string,mixed> $env Entorno. @param string $sql Consulta escalar. */
function o3_val( array $env, string $sql ): ?string {
	$r   = $env['conn']->query( $sql );
	$row = $r instanceof mysqli_result ? $r->fetch_row() : null;
	return null === $row || null === $row[0] ? null : (string) $row[0];
}

/** @param array<string,mixed> $env Entorno. @param string $state Estado, o vacío para todos. */
function o3_rows( array $env, string $state = '' ): int {
	$and = '' === $state ? '' : " AND state='" . $env['conn']->real_escape_string( $state ) . "'";
	return (int) o3_val( $env, "SELECT COUNT(*) FROM `{$env['prefix']}bsc_chat_events` WHERE kind LIKE 'contact.%'{$and}" );
}

/** Estado de la fila de reserva de un carrito. @param array<string,mixed> $env Entorno. @param string $ref Referencia. */
function o3_state( array $env, string $ref ): ?string {
	$key = ReserveContact::key( $ref );
	return o3_val( $env, "SELECT state FROM `{$env['prefix']}bsc_chat_events` WHERE dedupe_key=UNHEX('{$key}')" );
}

/**
 * Crea una persona sintética con sus condiciones.
 *
 * @param array<string,mixed> $env Entorno.
 * @param array<string,mixed> $set `authorized`, `withdrawn`, `purchased`, `issue_open`, `withdraw_on_read`; `none` omite la fila.
 * @return array{email:string,person:string,ref:string,subject:array<string,mixed>}
 */
function o3_person( array $env, array $set = array() ): array {
	static $n = 0;
	++$n;
	$email  = 'p' . $n . '-' . bin2hex( random_bytes( 3 ) ) . '@example.test';
	$subject = bsc_marketing_reminder_context( $email, time() - 10 * HOUR_IN_SECONDS );
	$person  = $subject['person'];
	if ( empty( $set['none'] ) ) {
		$env['conn']->query(
			sprintf(
				"INSERT INTO `%sout03_facts` (person,authorized,withdrawn,purchase_at,issue_open,withdraw_on_read) VALUES ('%s',%d,%d,%d,%d,%d)",
				$env['prefix'],
				$person,
				(int) ( $set['authorized'] ?? 1 ),
				(int) ( $set['withdrawn'] ?? 0 ),
				(int) ( $set['purchase_at'] ?? ( empty( $set['purchased'] ) ? 0 : time() ) ),
				(int) ( $set['issue_open'] ?? 0 ),
				(int) ( $set['withdraw_on_read'] ?? 0 )
			)
		);
	}
	return array(
		'email'  => $email,
		'person' => $person,
		'ref'     => bsc_marketing_reminder_ref( 'cart', $subject ),
		'subject' => $subject,
	);
}

/** @param array<string,mixed> $env Entorno. @param string $person Persona. @param string $column Columna. @param int $value Valor. */
function o3_set( array $env, string $person, string $column, int $value ): void {
	o3_check( in_array( $column, array( 'authorized', 'withdrawn', 'purchase_at', 'issue_open' ), true ), 'Columna inválida.' );
	$env['conn']->query( "UPDATE `{$env['prefix']}out03_facts` SET {$column}={$value} WHERE person='{$person}'" );
}

/** Conecta el módulo como lo hará Module: filtro y acción del tema atendidos por ReserveContact. @param ReserveContact $reserve Reserva. */
function o3_connect( ReserveContact $reserve ): void {
	add_filter(
		'bsc_cart_reminder_allowed',
		static function ( mixed $allowed, string $ref, string $channel, string $kind = '', array $subject = array() ) use ( $reserve ): bool|string {
			if ( true !== $allowed ) {
				return false;
			}
			$outcome = $reserve->reserve( $ref, $channel, $subject );
			return ReserveContact::RESERVED === $outcome ? true : $outcome;
		},
		10,
		5
	);
	add_action(
		'bsc_cart_reminder_outcome',
		static function ( string $ref, string $channel, string $outcome ) use ( $reserve ): void {
			$reserve->finish( $ref, $channel, $outcome );
		},
		10,
		3
	);
}

function o3_reset(): void {
	$GLOBALS['o3_hooks']     = array();
	$GLOBALS['o3_opts']      = array();
	$GLOBALS['o3_opt_cache'] = array();
	$GLOBALS['o3_users']     = array();
	$GLOBALS['o3_orders']    = array();
	$GLOBALS['o3_mails']     = array();
	$GLOBALS['o3_mail_mode'] = 'ok';
	$GLOBALS['o3_on_send']   = null;
	$GLOBALS['o3_now']       = null;
	$GLOBALS['o3_coupon_throw'] = false;
	add_filter( 'bsc_marketing_reminder_now', static fn( int $now ): int => is_int( $GLOBALS['o3_now'] ) ? $GLOBALS['o3_now'] : $now );
}

/**
 * Siembra un carrito abandonado con retraso suficiente para el recordatorio.
 *
 * @param string $email Correo.
 * @param string $name Nombre de la fila.
 * @return array<string,mixed>
 */
function o3_cart( string $email, string $name = 'a' ): array {
	$old  = gmdate( 'Y-m-d H:i:s', time() - 10 * HOUR_IN_SECONDS );
	$row  = array(
		'cart_hash'    => md5( $email . $name ),
		'token'        => 'tok-' . $name,
		'email'        => $email,
		'name'         => 'Ana',
		'phone'        => '',
		'items'        => array(),
		'total_html'   => '$10',
		'created_at'   => $old,
		'updated_at'   => $old,
		'reminded_at'  => '',
		'recovered_at' => '',
		'converted_at' => '',
	);
	$rows = bsc_abandoned_cart_get_rows();
	update_option( 'bsc_abandoned_carts', array_merge( $rows, array( $row ) ) );
	return $row;
}

/** @param string $hash Hash del carrito. @return array<string,mixed>|null */
function o3_row( string $hash ): ?array {
	foreach ( bsc_abandoned_cart_get_rows() as $row ) {
		if ( ( $row['cart_hash'] ?? '' ) === $hash ) {
			return $row;
		}
	}
	return null;
}

// ------------------------------------------------------------------ escenarios

/** Camino normal con el módulo encendido: un correo, una reserva enviada y ningún segundo envío. */
function o3_normal( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$p   = o3_person( $env );
	$row = o3_cart( $p['email'] );
	o3_check( 1 === bsc_process_abandoned_carts(), 'Un recordatorio.' );
	o3_check( array( $p['email'] ) === $GLOBALS['o3_mails'], 'Un correo al destinatario.' );
	o3_check( '' !== (string) o3_row( $row['cart_hash'] )['reminded_at'], 'La fila queda recordada.' );
	o3_check( 'contact_sent' === o3_state( $env, $p['ref'] ), 'Reserva enviada.' );
	o3_check( 0 === bsc_process_abandoned_carts() && 1 === count( $GLOBALS['o3_mails'] ), 'La segunda pasada no reenvía.' );
	// El chat, en el mismo período, ya no puede contactar.
	o3_check( ReserveContact::ALREADY_SENT === $env['reserve']->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'El chat ve el motivo ya enviado.' );
	// Otro período no está bloqueado por este.
	$next = 'cart:' . $p['person'] . ':2099-W01';
	o3_check( ReserveContact::WEEKLY_LIMIT === $env['reserve']->reserve( $next, 'whatsapp', $p['subject'] ), 'Otro período, pero dentro de los 7 días: límite semanal.' );
	$key = ReserveContact::key( $p['ref'] );
	$env['conn']->query( "UPDATE `{$env['prefix']}bsc_chat_events` SET occurred_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 8 DAY) WHERE dedupe_key=UNHEX('{$key}')" );
	o3_check( ReserveContact::RESERVED === $env['reserve']->reserve( $next, 'whatsapp', $p['subject'] ), 'Pasados 7 días, otro período es otra reserva.' );
	$env['reserve']->finish( $next, 'whatsapp', 'released' );
	echo "OUT03 camino normal.\n";
}

/** Un retiro entre programar y enviar gana; también si ocurre entre la primera lectura y la reserva. */
function o3_withdrawal( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$p   = o3_person( $env );
	$row = o3_cart( $p['email'] );
	o3_set( $env, $p['person'], 'withdrawn', 1 ); // Después de programar, antes de enviar.
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'Sin correo tras la baja.' );
	o3_check( null === o3_state( $env, $p['ref'] ), 'La baja no deja reserva.' );
	o3_check( ReserveContact::WITHDRAWN === $env['reserve']->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'El chat tampoco contacta.' );
	o3_check( '' === (string) o3_row( $row['cart_hash'] )['reminded_at'], 'La fila no se marca como recordada.' );

	// La baja llega entre la primera lectura y la reserva: la segunda revisión la libera.
	$q = o3_person( $env, array( 'withdraw_on_read' => 2 ) );
	o3_check( ReserveContact::WITHDRAWN === $env['reserve']->reserve( $q['ref'], 'email', $q['subject'] ), 'La baja a mitad gana.' );
	o3_check( 'contact_released' === o3_state( $env, $q['ref'] ), 'La reserva se libera.' );
	o3_check( 'not_held' === $env['reserve']->finish( $q['ref'], 'email', 'sent' ), 'No queda nada que cerrar.' );
	echo "OUT03 retiro en mitad del proceso.\n";
}

/** Una compra posterior cancela el trabajo, y una fila convertida durante el barrido no se pisa. */
function o3_purchase( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$p = o3_person( $env, array( 'purchased' => 1 ) );
	o3_cart( $p['email'] );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'Compra: no se envía.' );
	o3_check( ReserveContact::PURCHASED === $env['reserve']->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'Compra: el chat tampoco.' );
	o3_check( null === o3_state( $env, $p['ref'] ), 'Compra: sin reserva.' );

	// Módulo apagado: la fila convertida durante el barrido se respeta y se conserva al guardar.
	o3_reset();
	$a  = o3_person( $env );
	$b  = o3_person( $env );
	$ra = o3_cart( $a['email'], 'a' );
	$rb = o3_cart( $b['email'], 'b' );
	$GLOBALS['o3_on_send'] = static function () use ( $rb ): void {
		// Otro proceso (el pago) escribe la opción: llega a la base, no a la caché de este proceso.
		$rows = $GLOBALS['o3_opts']['bsc_abandoned_carts'];
		foreach ( $rows as &$row ) {
			if ( $row['cart_hash'] === $rb['cart_hash'] ) {
				$row['converted_at'] = gmdate( 'Y-m-d H:i:s' );
			}
		}
		unset( $row );
		o3_external_write( 'bsc_abandoned_carts', $rows );
	};
	o3_check( 1 === bsc_process_abandoned_carts(), 'Solo se recuerda la primera.' );
	o3_check( array( $a['email'] ) === $GLOBALS['o3_mails'], 'La convertida no recibe correo.' );
	o3_check( '' !== (string) o3_row( $rb['cart_hash'] )['converted_at'], 'La conversión sobrevive al guardado.' );
	o3_check( '' !== (string) o3_row( $ra['cart_hash'] )['reminded_at'], 'La primera queda recordada.' );
	// Una compra anterior al carrito no cuenta como «compra posterior».
	o3_reset();
	o3_connect( $env['reserve'] );
	$old = o3_person( $env, array( 'purchase_at' => time() - 20 * HOUR_IN_SECONDS ) );
	o3_cart( $old['email'] );
	o3_check( 1 === bsc_process_abandoned_carts() && 'contact_sent' === o3_state( $env, $old['ref'] ), 'Una compra anterior al motivo no lo cancela.' );
	echo "OUT03 compra posterior.\n";
}

/** Sin autorización efectiva, con permiso ilegible o con incidencia abierta, el contacto comercial se bloquea. */
function o3_blocked( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$none = o3_person( $env, array( 'none' => true ) );
	o3_cart( $none['email'] );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'Sin permiso no hay correo.' );
	o3_check( ReserveContact::NO_AUTHORIZATION === $env['reserve']->reserve( $none['ref'], 'whatsapp', $none['subject'] ), 'Sin fila de permiso: bloqueo.' );
	$off = o3_person( $env, array( 'authorized' => 0 ) );
	o3_check( ReserveContact::NO_AUTHORIZATION === $env['reserve']->reserve( $off['ref'], 'email', $off['subject'] ), 'Permiso retirado: bloqueo.' );

	$dirty = new ReserveContact( $env['store'], new Out03DirtyFacts() );
	o3_check( ReserveContact::ERROR === $dirty->reserve( $none['ref'], 'email', $none['subject'] ), 'Valores no booleanos: error técnico, no permanente.' );
	$broken = new ReserveContact( $env['store'], new Out03BrokenFacts() );
	o3_check( ReserveContact::ERROR === $broken->reserve( $none['ref'], 'email', $none['subject'] ), 'Lectura fallida: error técnico, no permanente.' );
	o3_check( null === o3_state( $env, $none['ref'] ) && null === o3_state( $env, $off['ref'] ), 'Los bloqueos no dejan reserva.' );

	// Incidencia abierta (promotions_suspended de POS01): tampoco, aunque haya permiso.
	o3_reset();
	o3_connect( $env['reserve'] );
	$issue = o3_person( $env, array( 'issue_open' => 1 ) );
	o3_cart( $issue['email'] );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'Incidencia: no se envía.' );
	o3_check( ReserveContact::ISSUE_OPEN === $env['reserve']->reserve( $issue['ref'], 'whatsapp', $issue['subject'] ), 'Incidencia: el chat tampoco.' );
	o3_set( $env, $issue['person'], 'issue_open', 0 );
	o3_check( 1 === bsc_process_abandoned_carts(), 'Cerrada la incidencia, el correo sale.' );

	// Referencias inválidas.
	foreach ( array( '', 'cart', 'cart:xx:2026-W01', 'cart:' . $issue['person'] . ':2026-W99', 'Cart:' . $issue['person'] . ':2026-W01', 'x:' . $issue['person'] . ':2026-W01' ) as $bad ) {
		o3_check( ReserveContact::INVALID === $env['reserve']->reserve( $bad, 'email' ), 'Referencia inválida: ' . $bad );
	}
	o3_check( ReserveContact::INVALID === $env['reserve']->reserve( $issue['ref'], 'Correo;' ), 'Canal inválido.' );
	echo "OUT03 sin autorización, incidencia y referencias.\n";
}

/** Resultado ambiguo o excepción tras enviar: conciliación, sin liberar. Un fallo claro libera. */
function o3_ambiguous( array $env ): void {
	foreach ( array( 'fail_silent', 'throw_after' ) as $mode ) {
		o3_reset();
		o3_connect( $env['reserve'] );
		$p   = o3_person( $env );
		$row = o3_cart( $p['email'] );
		$GLOBALS['o3_mail_mode'] = $mode;
		try {
			bsc_process_abandoned_carts();
			o3_check( 'fail_silent' === $mode, 'La excepción se propaga como hasta ahora.' );
		} catch ( RuntimeException $e ) {
			o3_check( 'throw_after' === $mode && 'after_send' === $e->getMessage(), 'Excepción esperada.' );
		}
		o3_check( 'contact_reconcile' === o3_state( $env, $p['ref'] ), $mode . ': la reserva pasa a conciliación.' );
		o3_check( '' === (string) o3_row( $row['cart_hash'] )['reminded_at'], $mode . ': la fila no declara envío.' );
		// Ni el correo ni el chat reenvían.
		$GLOBALS['o3_mail_mode'] = 'ok';
		$mails                   = count( $GLOBALS['o3_mails'] );
		bsc_process_abandoned_carts();
		o3_check( count( $GLOBALS['o3_mails'] ) === $mails, $mode . ': el correo no se repite.' );
		o3_check( ReserveContact::RECONCILE === $env['reserve']->reserve( $p['ref'], 'whatsapp', $p['subject'] ), $mode . ': el chat no contacta.' );
		o3_check( 'contact_reconcile' === o3_state( $env, $p['ref'] ), $mode . ': sigue en conciliación.' );
	}

	// Fallo claro (wp_mail avisó) o excepción antes de llamar a wp_mail: se libera y se puede reintentar.
	foreach ( array( 'fail_error', 'throw_before', 'no_body' ) as $mode ) {
		o3_reset();
		o3_connect( $env['reserve'] );
		$p = o3_person( $env );
		o3_cart( $p['email'] );
		$GLOBALS['o3_mail_mode'] = $mode;
		try {
			bsc_process_abandoned_carts();
		} catch ( RuntimeException $e ) {
			o3_check( 'throw_before' === $mode, 'Excepción solo en throw_before.' );
		}
		o3_check( 'contact_released' === o3_state( $env, $p['ref'] ), $mode . ': fallo claro libera.' );
		$GLOBALS['o3_mail_mode'] = 'ok';
		o3_check( 1 === bsc_process_abandoned_carts() && 'contact_sent' === o3_state( $env, $p['ref'] ), $mode . ': el reintento sale.' );
	}
	echo "OUT03 correo ambiguo.\n";
}

/** Dos titulares solapados: el segundo cede sin robar la reserva, y solo una liberación la devuelve. */
function o3_overlap( array $env ): void {
	o3_reset();
	$a = $env['reserve'];
	$b = o3_env( $env['conn'], $env['prefix'] )['reserve'];
	$p = o3_person( $env );
	o3_check( ReserveContact::RESERVED === $a->reserve( $p['ref'], 'email', $p['subject'] ), 'A reserva.' );
	o3_check( ReserveContact::TAKEN === $b->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'B cede mientras A la tiene.' );
	o3_check( ReserveContact::TAKEN === $b->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'B sigue cediendo.' );
	o3_check( 'not_held' === $b->finish( $p['ref'], 'whatsapp', 'sent' ), 'B no puede cerrar lo que no tiene.' );
	o3_check( 'contact_held' === o3_state( $env, $p['ref'] ), 'La reserva sigue siendo de A.' );
	o3_check( 'sent' === $a->finish( $p['ref'], 'email', 'sent' ), 'A cierra con éxito.' );
	o3_check( ReserveContact::ALREADY_SENT === $b->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'B ve el envío de A.' );
	// Liberada por fallo claro, otro canal puede tomarla; el primero ya no puede cerrarla.
	$q = o3_person( $env );
	o3_check( ReserveContact::RESERVED === $a->reserve( $q['ref'], 'email', $q['subject'] ), 'A reserva otra.' );
	o3_check( 'released' === $a->finish( $q['ref'], 'email', 'failed' ), 'A libera.' );
	o3_check( ReserveContact::RESERVED === $b->reserve( $q['ref'], 'whatsapp', $q['subject'] ), 'B la toma tras la liberación.' );
	o3_check( ReserveContact::TAKEN === $a->reserve( $q['ref'], 'email', $q['subject'] ), 'A ya no la tiene.' );
	o3_check( 'sent' === $b->finish( $q['ref'], 'whatsapp', 'sent' ) && 'contact_sent' === o3_state( $env, $q['ref'] ), 'B la consume.' );
	echo "OUT03 reservas solapadas.\n";
}

/** Reservas colgadas pasan a conciliación; las ajenas y las cerradas no se tocan. */
function o3_stale( array $env ): void {
	o3_reset();
	$p = o3_person( $env );
	$q = o3_person( $env );
	o3_check( ReserveContact::RESERVED === $env['reserve']->reserve( $p['ref'], 'email', $p['subject'] ), 'Reserva colgada.' );
	o3_check( ReserveContact::RESERVED === $env['reserve']->reserve( $q['ref'], 'email', $q['subject'] ), 'Reserva viva.' );
	$env['reserve']->finish( $q['ref'], 'email', 'sent' );
	o3_check( 0 === $env['reserve']->reconcile_stale( 900 ), 'Aún no vence.' );
	$key = ReserveContact::key( $p['ref'] );
	$env['conn']->query( "UPDATE `{$env['prefix']}bsc_chat_events` SET occurred_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 HOUR) WHERE dedupe_key=UNHEX('{$key}')" );
	o3_check( 1 === $env['reserve']->reconcile_stale( 900 ), 'La vencida pasa a conciliación.' );
	o3_check( 'contact_reconcile' === o3_state( $env, $p['ref'] ) && 'contact_sent' === o3_state( $env, $q['ref'] ), 'Solo la vencida cambió.' );
	o3_check( null === o3_val( $env, "SELECT expires_at FROM `{$env['prefix']}bsc_chat_events` WHERE dedupe_key=UNHEX('{$key}')" ), 'La conciliación no caduca sola.' );
	foreach ( array( 0, 59, 86401 ) as $bad ) {
		try {
			$env['reserve']->reconcile_stale( $bad );
			o3_check( false, 'Límite inválido ' . $bad );
		} catch ( InvalidArgumentException ) {
			unset( $bad );
		}
	}
	echo "OUT03 reservas vencidas.\n";
}

/** Los correos transaccionales nunca se suprimen, aunque el módulo niegue todo. */
function o3_transactional( array $env ): void {
	o3_reset();
	add_filter( 'bsc_cart_reminder_allowed', '__return_false_o3', 10, 3 );
	$sub = bsc_marketing_reminder_context( 'x@example.test', time() );
	foreach ( array( 'welcome', 'password_reset', 'password_changed', 'order', 'shipping', 'workshop' ) as $kind ) {
		o3_check( true === bsc_marketing_reminder_allowed( $kind, $sub ), 'Transaccional no suprimido: ' . $kind );
		o3_check( 'sent' === bsc_marketing_reminder_send( $kind, $sub, static fn(): bool => wp_mail( 'x@example.test', 's', 'm' ) ), 'Se envía: ' . $kind );
	}
	foreach ( array( 'cart', 'repurchase', 'inactive' ) as $kind ) {
		o3_check( false === bsc_marketing_reminder_allowed( $kind, $sub ), 'Comercial suprimido: ' . $kind );
	}
	o3_check( 'suppressed' === bsc_marketing_reminder_send( 'cart', $sub, static function (): bool {
		throw new LogicException( 'No debe enviar.' );
	} ), 'El comercial suprimido no llama al envío.' );
	// Un filtro que falla o que devuelve algo distinto de true también suprime lo comercial, nunca lo transaccional.
	o3_reset();
	add_filter( 'bsc_cart_reminder_allowed', static function (): bool {
		throw new RuntimeException( 'chat_down' );
	}, 10, 3 );
	o3_check( false === bsc_marketing_reminder_allowed( 'cart', $sub ) && true === bsc_marketing_reminder_allowed( 'welcome', $sub ), 'Filtro roto: comercial no, transaccional sí.' );
	o3_reset();
	add_filter( 'bsc_cart_reminder_allowed', static fn(): string => 'yes', 10, 3 );
	o3_check( false === bsc_marketing_reminder_allowed( 'cart', $sub ), 'Solo un true estricto permite.' );

	// Los caminos transaccionales del tema no pasan por la compuerta comercial.
	foreach ( array( 'bsc_handle_new_customer_welcome_email', 'bsc_customize_password_reset_email', 'bsc_customize_password_changed_email', 'bsc_maybe_send_shipping_email_for_order' ) as $fn ) {
		if ( ! function_exists( $fn ) ) {
			continue;
		}
		$ref = new ReflectionFunction( $fn );
		$src = implode( '', array_slice( (array) file( (string) $ref->getFileName() ), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1 ) );
		o3_check( ! str_contains( $src, 'bsc_marketing_reminder' ) && ! str_contains( $src, 'bsc_cart_reminder_allowed' ), $fn . ' no usa la compuerta.' );
	}
	// Y los comerciales sí.
	foreach ( array( 'bsc_process_repurchase_followup_emails', 'bsc_process_inactivity_followup_emails', 'bsc_process_abandoned_carts' ) as $fn ) {
		$ref = new ReflectionFunction( $fn );
		$src = implode( '', array_slice( (array) file( (string) $ref->getFileName() ), $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1 ) );
		o3_check( str_contains( $src, 'bsc_marketing_reminder_' ), $fn . ' usa la compuerta.' );
		if ( str_contains( $fn, 'followup' ) ) {
			o3_check( str_contains( $src, 'bsc_followup_postpone_suppressed' ), $fn . ' aparta de la cola lo suprimido.' );
		}
	}
	o3_check( 1 === substr_count( (string) file_get_contents( __DIR__ . '/../../../../emails/bsc-followup-emails.php' ), "apply_filters( 'bsc_cart_reminder_allowed'" ), 'El filtro se consulta en un solo lugar.' );
	echo "OUT03 transaccional no suprimido.\n";
}

/** @return bool */
function __return_false_o3(): bool {
	return false;
}

/** Con el módulo apagado el correo funciona igual que hoy y no toca la base del chat. */
function o3_module_off( array $env ): void {
	o3_reset();
	o3_check( ! has_filter( 'bsc_cart_reminder_allowed' ), 'Sin módulo no hay gancho.' );
	$p   = o3_person( $env, array( 'none' => true ) ); // Ni siquiera hay permiso del chat: no importa.
	$row = o3_cart( $p['email'] );
	$log = count( $env['db']->log );
	o3_check( true === bsc_marketing_reminder_allowed( 'cart', $p['subject'] ), 'Por defecto se permite.' );
	o3_check( 1 === bsc_process_abandoned_carts() && array( $p['email'] ) === $GLOBALS['o3_mails'], 'El recordatorio sale como hoy.' );
	o3_check( '' !== (string) o3_row( $row['cart_hash'] )['reminded_at'], 'La fila queda recordada.' );
	o3_check( count( $env['db']->log ) === $log && null === o3_state( $env, $p['ref'] ), 'Sin sentencias ni filas del chat.' );
	// Como hoy: un fallo se reintenta la hora siguiente.
	o3_reset();
	$q = o3_person( $env, array( 'none' => true ) );
	o3_cart( $q['email'] );
	$GLOBALS['o3_mail_mode'] = 'fail_silent';
	o3_check( 0 === bsc_process_abandoned_carts(), 'Fallo: cero enviados.' );
	$GLOBALS['o3_mail_mode'] = 'ok';
	o3_check( 1 === bsc_process_abandoned_carts(), 'Fallo: se reintenta.' );
	// La referencia del tema es la que entiende la reserva, para cada motivo comercial.
	foreach ( array( 'cart', 'repurchase', 'inactive' ) as $kind ) {
		o3_check( null !== ReserveContact::parse( bsc_marketing_reminder_ref( $kind, $q['subject'] ) ), 'Referencia analizable: ' . $kind );
	}
	echo "OUT03 módulo apagado.\n";
}

/** Una fila suprimida por el módulo no se reenvía por correo una semana después. */
function o3_suppressed_row( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$p   = o3_person( $env );
	$row = o3_cart( $p['email'] );
	// El chat ya contactó en este período.
	o3_check( ReserveContact::RESERVED === $env['reserve']->reserve( $p['ref'], 'whatsapp', $p['subject'] ), 'El chat reserva.' );
	$env['reserve']->finish( $p['ref'], 'whatsapp', 'sent' );
	$o3 = o3_env( $env['conn'], $env['prefix'] );
	o3_connect( $o3['reserve'] );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'El correo cede ante el chat.' );
	$fresh = o3_row( $row['cart_hash'] );
	o3_check( '' !== (string) ( $fresh['suppressed_at'] ?? '' ) && '' === (string) $fresh['reminded_at'], 'La fila anota la supresión.' );
	// Pasadas 24 h de la supresión, el correo ya no lo intenta.
	$rows = bsc_abandoned_cart_get_rows();
	$rows[0]['suppressed_at'] = gmdate( 'Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS );
	update_option( 'bsc_abandoned_carts', $rows );
	$before = count( $o3['db']->log );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'No reintenta tras 24 h.' );
	o3_check( count( $o3['db']->log ) === $before, 'Ni siquiera consulta la reserva.' );
	echo "OUT03 fila suprimida.\n";
}


/**
 * Siembra el estado de seguimiento de una persona (cola de inactividad) con su pedido.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $email Correo de la persona.
 * @param int                 $order Pedido.
 * @param string              $retry Instante UTC del próximo intento.
 */
function o3_state_row( array $env, string $email, int $order, string $retry ): string {
	$GLOBALS['o3_orders'][ $order ] = new WC_Order( $order, $email, 0 );
	$key                            = 'email:' . md5( strtolower( $email ) );
	$old                            = gmdate( 'Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS );
	$future                         = gmdate( 'Y-m-d H:i:s', time() + 200 * DAY_IN_SECONDS );
	$past                           = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	$ok                             = $env['conn']->query(
		sprintf(
			"INSERT INTO `%sbsc_customer_followups` (contact_key,user_id,latest_order_id,last_purchase_at,repurchase_due_at,repurchase_retry_at,inactivity_due_at,inactivity_retry_at,updated_at) VALUES ('%s',0,%d,'%s','%s','%s','%s','%s','%s')",
			$env['prefix'],
			$key,
			$order,
			$old,
			$future,
			$future,
			$past,
			$retry,
			$old
		)
	);
	o3_check( true === $ok, 'Sembrar estado: ' . $env['conn']->error );
	return $key;
}

/** @param array<string,mixed> $env Entorno. @param string $key Clave de contacto. */
function o3_retry( array $env, string $key ): int {
	return (int) strtotime( (string) o3_val( $env, "SELECT inactivity_retry_at FROM `{$env['prefix']}bsc_customer_followups` WHERE contact_key='{$key}'" ) . ' UTC' );
}

/** 25 suprimidas más una autorizada: la cola no se atasca, ni con supresión permanente ni con temporal. */
function o3_queue( array $env ): void {
	$GLOBALS['wpdb'] = $env['db'];
	static $order    = 9000;
	foreach ( array(
		'permanent' => array( array( 'none' => true ), 29 * DAY_IN_SECONDS ),
		'temporary' => array( array( 'issue_open' => 1 ), 20 * HOUR_IN_SECONDS ),
	) as $label => $case ) {
		o3_reset();
		$env['conn']->query( "DELETE FROM `{$env['prefix']}bsc_customer_followups`" );
		update_option( 'bsc_followup_state_db_version', BSC_FOLLOWUP_STATE_DB_VERSION );
		o3_connect( $env['reserve'] );
		$keys = array();
		for ( $i = 0; $i < 25; ++$i ) {
			$p      = o3_person( $env, $case[0] );
			$keys[] = o3_state_row( $env, $p['email'], ++$order, gmdate( 'Y-m-d H:i:s', time() - 3000 + $i ) );
		}
		$auth   = o3_person( $env );
		$akey   = o3_state_row( $env, $auth['email'], ++$order, gmdate( 'Y-m-d H:i:s', time() - 60 ) );
		$before = o3_retry( $env, $akey );
		bsc_process_inactivity_followup_emails();
		foreach ( $keys as $key ) {
			o3_check( o3_retry( $env, $key ) >= time() + $case[1], $label . ': la suprimida se aparta de la cola.' );
		}
		o3_check( o3_retry( $env, $akey ) === $before && null === o3_state( $env, bsc_marketing_reminder_ref( 'inactive', $auth['subject'] ) ), $label . ': la autorizada espera su turno, intacta.' );
		bsc_process_inactivity_followup_emails();
		o3_check( o3_retry( $env, $akey ) > $before, $label . ': en la segunda pasada la autorizada se procesa.' );
		o3_check( 'contact_released' === o3_state( $env, bsc_marketing_reminder_ref( 'inactive', $auth['subject'] ) ), $label . ': y su reserva no queda abierta (el cupón no pudo crearse).' );
	}
	echo "OUT03 cola de seguimientos sin atascos.\n";
}


/**
 * Siembra el estado de una persona para la cola de recompra, vencida y con la inactividad a unos días de vencer.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $email Correo.
 * @param int                 $order Pedido.
 * @param string              $retry Instante UTC del próximo intento.
 * @param int                 $inactive_days Días que faltan para el correo de inactividad.
 */
function o3_repurchase_row( array $env, string $email, int $order, string $retry, int $inactive_days = 10 ): string {
	$GLOBALS['o3_orders'][ $order ] = new WC_Order( $order, $email, 0 );
	$key                            = 'email:' . md5( strtolower( $email ) );
	$ok                             = $env['conn']->query(
		sprintf(
			"INSERT INTO `%sbsc_customer_followups` (contact_key,user_id,latest_order_id,last_purchase_at,repurchase_due_at,repurchase_retry_at,inactivity_due_at,inactivity_retry_at,updated_at) VALUES ('%s',0,%d,'%s','%s','%s','%s','%s','%s')",
			$env['prefix'],
			$key,
			$order,
			gmdate( 'Y-m-d H:i:s', time() - 150 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			$retry,
			gmdate( 'Y-m-d H:i:s', time() + $inactive_days * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() + $inactive_days * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s' )
		)
	);
	o3_check( true === $ok, 'Sembrar recompra: ' . $env['conn']->error );
	return $key;
}

/** @param array<string,mixed> $env Entorno. @param string $key Clave de contacto. */
function o3_rep_retry( array $env, string $key ): int {
	return (int) strtotime( (string) o3_val( $env, "SELECT repurchase_retry_at FROM `{$env['prefix']}bsc_customer_followups` WHERE contact_key='{$key}'" ) . ' UTC' );
}

/** @param array<string,mixed> $env Entorno. @param string $key Clave de contacto. */
function o3_rep_sent( array $env, string $key ): bool {
	return null !== o3_val( $env, "SELECT repurchase_sent_at FROM `{$env['prefix']}bsc_customer_followups` WHERE contact_key='{$key}'" );
}

/** Recompra: 25 suprimidas más una autorizada, permanente y temporal; la autorizada sale y queda enviada. */
function o3_queue_repurchase( array $env ): void {
	$GLOBALS['wpdb'] = $env['db'];
	static $order    = 19000;
	foreach ( array(
		'permanent' => array( array( 'none' => true ), 29 * DAY_IN_SECONDS ),
		'temporary' => array( array( 'issue_open' => 1 ), 20 * HOUR_IN_SECONDS ),
	) as $label => $case ) {
		o3_reset();
		$env['conn']->query( "DELETE FROM `{$env['prefix']}bsc_customer_followups`" );
		update_option( 'bsc_followup_state_db_version', BSC_FOLLOWUP_STATE_DB_VERSION );
		o3_connect( $env['reserve'] );
		$keys = array();
		for ( $i = 0; $i < 25; ++$i ) {
			$p      = o3_person( $env, $case[0] );
			$keys[] = o3_repurchase_row( $env, $p['email'], ++$order, gmdate( 'Y-m-d H:i:s', time() - 3000 + $i ) );
		}
		$auth = o3_person( $env );
		$akey = o3_repurchase_row( $env, $auth['email'], ++$order, gmdate( 'Y-m-d H:i:s', time() - 60 ) );
		$ref  = bsc_marketing_reminder_ref( 'repurchase', $auth['subject'] );
		bsc_process_repurchase_followup_emails();
		foreach ( $keys as $key ) {
			o3_check( o3_rep_retry( $env, $key ) >= time() + $case[1], 'recompra ' . $label . ': la suprimida se aparta de la cola.' );
		}
		o3_check( ! o3_rep_sent( $env, $akey ) && array() === $GLOBALS['o3_mails'], 'recompra ' . $label . ': la autorizada espera su turno.' );
		o3_check( 1 === bsc_process_repurchase_followup_emails(), 'recompra ' . $label . ': en la segunda pasada se procesa.' );
		o3_check( array( $auth['email'] ) === $GLOBALS['o3_mails'] && o3_rep_sent( $env, $akey ) && 'contact_sent' === o3_state( $env, $ref ), 'recompra ' . $label . ': sale, queda enviada y la reserva se consume.' );
	}
	echo "OUT03 cola de recompra sin atascos.\n";
}

/** Un fallo técnico no es una baja: la recompra se aplaza un día, no un mes, y vuelve a salir antes de que venza la inactividad. */
function o3_technical_error( array $env ): void {
	$GLOBALS['wpdb'] = $env['db'];
	o3_reset();
	$env['conn']->query( "DELETE FROM `{$env['prefix']}bsc_customer_followups`" );
	update_option( 'bsc_followup_state_db_version', BSC_FOLLOWUP_STATE_DB_VERSION );
	$flaky = new Out03FlakyFacts( $env['facts'], 1 );
	o3_connect( new ReserveContact( $env['store'], $flaky ) );
	$p   = o3_person( $env );
	$ref = bsc_marketing_reminder_ref( 'repurchase', $p['subject'] );
	$key = o3_repurchase_row( $env, $p['email'], 29000 + random_int( 1, 900 ), gmdate( 'Y-m-d H:i:s', time() - 60 ), 10 );
	o3_check( 0 === bsc_process_repurchase_followup_emails() && array() === $GLOBALS['o3_mails'], 'Con la lectura caída no se envía.' );
	$retry = o3_rep_retry( $env, $key );
	o3_check( $retry > time() + 20 * HOUR_IN_SECONDS && $retry < time() + 26 * HOUR_IN_SECONDS, 'El fallo técnico se aplaza un día, no un mes.' );
	o3_check( null === o3_state( $env, $ref ) || 'contact_released' === o3_state( $env, $ref ), 'Sin reserva abierta.' );
	// Pasa el día: la lectura vuelve y la recompra sale, aún dentro de los 30 días de la inactividad.
	$env['conn']->query( "UPDATE `{$env['prefix']}bsc_customer_followups` SET repurchase_retry_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE contact_key='{$key}'" );
	o3_check( 1 === bsc_process_repurchase_followup_emails() && array( $p['email'] ) === $GLOBALS['o3_mails'], 'La recompra vuelve a salir.' );
	o3_check( o3_rep_sent( $env, $key ) && 'contact_sent' === o3_state( $env, $ref ), 'Queda enviada.' );
	// Un permiso ausente (esto sí es permanente) en las mismas condiciones no vuelve a salir hasta dentro de un mes.
	o3_reset();
	o3_connect( $env['reserve'] );
	$q    = o3_person( $env, array( 'none' => true ) );
	$qkey = o3_repurchase_row( $env, $q['email'], 29000 + random_int( 1000, 1900 ), gmdate( 'Y-m-d H:i:s', time() - 60 ), 10 );
	bsc_process_repurchase_followup_emails();
	o3_check( o3_rep_retry( $env, $qkey ) >= time() + 29 * DAY_IN_SECONDS, 'La falta de permiso sí es permanente.' );
	echo "OUT03 fallo técnico distinto de baja.\n";
}

/** El puerto recibe correo normalizado, cuenta, motivo e instante de origen; la persona es la cuenta antes que el correo. */
function o3_contract( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$mail  = 'mix' . bin2hex( random_bytes( 3 ) ) . '@example.test';
	$guest = bsc_marketing_reminder_context( '  ' . strtoupper( $mail ) . ' ', 1700000000 );
	o3_check( $mail === $guest['email'] && 0 === $guest['user_id'] && 1700000000 === $guest['origin_at'], 'Correo normalizado y origen.' );
	o3_check( $guest['person'] === bsc_marketing_reminder_person_key( $mail ) && array( $guest['person'] ) === $guest['aliases'], 'Invitada: la persona es el correo.' );
	$GLOBALS['o3_users'][ $mail ] = 77;
	$reg                                     = bsc_marketing_reminder_context( $mail, 1700000000, 0, 55 );
	o3_check( 77 === $reg['user_id'] && 55 === $reg['origin_order_id'], 'Cuenta hallada por el correo y pedido de origen.' );
	o3_check( $reg['person'] !== $guest['person'] && $reg['person'] === bsc_marketing_reminder_person_key( $mail, 77 ), 'Registrada: la persona es la cuenta.' );
	o3_check( in_array( $guest['person'], $reg['aliases'], true ) && $reg['aliases'][0] === $reg['person'], 'Los alias incluyen la clave de invitada.' );
	// Lo que llega al puerto.
	Out03Facts::$seen = array();
	foreach ( array( $guest, $reg ) as $subject ) {
		$env['conn']->query( sprintf( "INSERT INTO `%sout03_facts` (person,authorized,withdrawn,purchase_at,issue_open,withdraw_on_read) VALUES ('%s',1,0,0,0,0)", $env['prefix'], $subject['person'] ) );
	}
	$ref_g = bsc_marketing_reminder_ref( 'cart', $guest );
	o3_check( ReserveContact::RESERVED === $env['reserve']->reserve( $ref_g, 'email', $guest ), 'La invitada reserva.' );
	$seen = Out03Facts::$seen[0];
	o3_check( 'cart' === $seen[0] && $guest['person'] === $seen[1] && 'email' === $seen[2] && $mail === $seen[3]['email'] && 1700000000 === $seen[3]['origin_at'], 'El puerto recibe motivo, persona, canal, correo y origen.' );
	$env['reserve']->finish( $ref_g, 'email', 'sent' );
	// Invitada → registrada: otra persona para la reserva, pero el contacto reciente de la invitada cuenta.
	$ref_r = bsc_marketing_reminder_ref( 'cart', $reg );
	o3_check( ReserveContact::WEEKLY_LIMIT === $env['reserve']->reserve( $ref_r, 'whatsapp', $reg ), 'Registrada tras invitada: el alias detecta el contacto de la semana.' );
	o3_check( 77 === Out03Facts::$seen[ count( Out03Facts::$seen ) - 1 ][3]['user_id'], 'El puerto recibe la cuenta.' );
	// Sujeto sin origen o con alias mal formado: se bloquea.
	o3_check( ReserveContact::ERROR === $env['reserve']->reserve( $ref_r, 'whatsapp', array( 'email' => 'a@b.test', 'user_id' => 0, 'origin_at' => 0, 'aliases' => array() ) ), 'Sin instante de origen: error técnico.' );
	o3_check( ReserveContact::ERROR === $env['reserve']->reserve( $ref_r, 'whatsapp', array( 'email' => 'a@b.test', 'user_id' => 0, 'origin_at' => 5, 'aliases' => array( 'x' ) ) ), 'Alias mal formado: error técnico.' );
	echo "OUT03 contrato del puerto y persona.\n";
}

/** La referencia se calcula una vez: el cruce de la medianoche del domingo no separa la reserva de su cierre. */
function o3_midnight( array $env ): void {
	o3_reset();
	o3_connect( $env['reserve'] );
	$p   = o3_person( $env );
	$sun = gmmktime( 4, 59, 58, 1, 5, 2026 ); // Domingo 4 de enero de 2026, 23:59:58 en Bogotá (ISO 2026-W01).
	$GLOBALS['o3_now'] = $sun;
	$ref_sun           = bsc_marketing_reminder_ref( 'cart', $p['subject'] );
	o3_check( str_ends_with( $ref_sun, ':2026-W01' ), 'Domingo 23:59 es la semana 1.' );
	$GLOBALS['o3_now'] = $sun + 5;
	o3_check( str_ends_with( bsc_marketing_reminder_ref( 'cart', $p['subject'] ), ':2026-W02' ), 'Cinco segundos después es la semana 2.' );
	$GLOBALS['o3_now'] = $sun;
	$result            = bsc_marketing_reminder_send(
		'cart',
		$p['subject'],
		static function () use ( $p, $sun ): bool {
			$GLOBALS['o3_now'] = $sun + 5; // El reloj cruza la medianoche mientras se envía.
			return wp_mail( $p['email'], 's', 'm' );
		}
	);
	o3_check( 'sent' === $result, 'Se envía.' );
	$ref_mon = str_replace( '2026-W01', '2026-W02', $ref_sun );
	o3_check( 'contact_sent' === o3_state( $env, $ref_sun ), 'Se cierra la reserva de la semana en que se tomó.' );
	o3_check( null === o3_state( $env, $ref_mon ), 'No se toca ni se crea la de la semana siguiente.' );
	echo "OUT03 cruce de medianoche.\n";
}

/** Una promoción por persona en 7 días móviles, de cualquier motivo y canal. */
function o3_weekly( array $env ): void {
	o3_reset();
	$p   = o3_person( $env );
	$res = $env['reserve'];
	// Domingo 23:59 → lunes 00:01: otro período, pero a dos minutos del primero.
	$sun = $p['ref'];
	$mon = preg_replace( '/:\d{4}-W\d{2}$/', ':2099-W02', $sun );
	o3_check( ReserveContact::RESERVED === $res->reserve( $sun, 'email', $p['subject'] ), 'Carrito reservado.' );
	$res->finish( $sun, 'email', 'sent' );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $mon, 'whatsapp', $p['subject'] ), 'El lunes siguiente, mismo motivo: bloqueado.' );
	$rep = preg_replace( '/^cart:/', 'repurchase:', $mon );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $rep, 'whatsapp', $p['subject'] ), 'El lunes siguiente, otro motivo: bloqueado.' );
	o3_check( ! in_array( o3_state( $env, $mon ), array( 'contact_held', 'contact_sent' ), true ) && ! in_array( o3_state( $env, $rep ), array( 'contact_held', 'contact_sent' ), true ), 'Lo bloqueado no deja reserva abierta.' );
	// Carrito más recompra en la misma semana, por canales distintos.
	$q   = o3_person( $env );
	$rq  = preg_replace( '/^cart:/', 'repurchase:', $q['ref'] );
	o3_check( ReserveContact::RESERVED === $res->reserve( $q['ref'], 'email', $q['subject'] ), 'Carrito.' );
	$res->finish( $q['ref'], 'email', 'sent' );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $rq, 'email', $q['subject'] ), 'Recompra en la misma semana: bloqueada.' );
	// Borde de los 7 días móviles.
	$key = ReserveContact::key( $q['ref'] );
	$env['conn']->query( "UPDATE `{$env['prefix']}bsc_chat_events` SET occurred_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 167 HOUR) WHERE dedupe_key=UNHEX('{$key}')" );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $rq, 'email', $q['subject'] ), 'A 6 días 23 horas sigue bloqueada.' );
	$env['conn']->query( "UPDATE `{$env['prefix']}bsc_chat_events` SET occurred_at=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 169 HOUR) WHERE dedupe_key=UNHEX('{$key}')" );
	o3_check( ReserveContact::RESERVED === $res->reserve( $rq, 'email', $q['subject'] ), 'A 7 días 1 hora se libera.' );
	$res->finish( $rq, 'email', 'failed' );
	// Una reserva liberada no cuenta; una conciliación (pudo salir) sí; otra persona no se ve afectada.
	$r  = o3_person( $env );
	$rr = preg_replace( '/^cart:/', 'repurchase:', $r['ref'] );
	o3_check( ReserveContact::RESERVED === $res->reserve( $r['ref'], 'email', $r['subject'] ), 'Reserva.' );
	$res->finish( $r['ref'], 'email', 'failed' );
	o3_check( ReserveContact::RESERVED === $res->reserve( $rr, 'email', $r['subject'] ), 'Tras una liberación otro motivo puede.' );
	$res->finish( $rr, 'email', 'ambiguous' );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $r['ref'], 'whatsapp', $r['subject'] ), 'Una conciliación cuenta como contacto.' );
	// Dos motivos a la vez: ninguno pasa por encima del otro y el titular conserva lo suyo.
	$t  = o3_person( $env );
	$rt = preg_replace( '/^cart:/', 'repurchase:', $t['ref'] );
	o3_check( ReserveContact::RESERVED === $res->reserve( $t['ref'], 'email', $t['subject'] ), 'Primero reserva.' );
	o3_check( ReserveContact::WEEKLY_LIMIT === $res->reserve( $rt, 'whatsapp', $t['subject'] ), 'El segundo motivo cede y se libera.' );
	o3_check( 'contact_released' === o3_state( $env, $rt ) && 'contact_held' === o3_state( $env, $t['ref'] ), 'El primero conserva su reserva.' );
	o3_check( 'sent' === $res->finish( $t['ref'], 'email', 'sent' ), 'El primero cierra.' );
	echo "OUT03 límite de 7 días móviles.\n";
}

/** La lectura de la opción borra la caché de objetos: lo escrito por otro proceso se ve. */
function o3_cache( array $env ): void {
	o3_reset();
	$p   = o3_person( $env, array( 'none' => true ) );
	$row = o3_cart( $p['email'] );
	$rows = bsc_abandoned_cart_get_rows(); // Llena la caché.
	$rows[0]['converted_at'] = gmdate( 'Y-m-d H:i:s' );
	o3_external_write( 'bsc_abandoned_carts', $rows ); // Otro proceso la convierte; esta caché no se entera.
	o3_check( '' === (string) bsc_abandoned_cart_get_rows()[0]['converted_at'], 'La caché del doble está desactualizada, como en WordPress.' );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'La relectura ve la conversión y no envía.' );
	o3_check( '' !== (string) o3_row( $row['cart_hash'] )['converted_at'], 'La conversión se conserva.' );
	// Y el parche tampoco pisa lo que otro escribió.
	o3_reset();
	$q  = o3_person( $env, array( 'none' => true ) );
	$rq = o3_cart( $q['email'] );
	bsc_abandoned_cart_get_rows();
	$rows                      = $GLOBALS['o3_opts']['bsc_abandoned_carts'];
	$rows[0]['recovered_at']   = '2030-01-01 00:00:00';
	o3_external_write( 'bsc_abandoned_carts', $rows );
	bsc_abandoned_cart_patch_row( $rq['cart_hash'], array( 'reminded_at' => '2030-01-02 00:00:00' ) );
	$fresh = $GLOBALS['o3_opts']['bsc_abandoned_carts'][0];
	o3_check( '2030-01-01 00:00:00' === $fresh['recovered_at'] && '2030-01-02 00:00:00' === $fresh['reminded_at'], 'El parche parte de lo último escrito.' );
	echo "OUT03 caché de opciones.\n";
}

/** Una excepción o un veto después de la compuerta no dejan la reserva abierta. */
function o3_orphan( array $env ): void {
	$GLOBALS['wpdb'] = $env['db'];
	o3_reset();
	o3_connect( $env['reserve'] );
	update_option( 'bsc_followup_state_db_version', BSC_FOLLOWUP_STATE_DB_VERSION );
	$env['conn']->query( "DELETE FROM `{$env['prefix']}bsc_customer_followups`" );
	$p = o3_person( $env );
	o3_state_row( $env, $p['email'], 9900 + random_int( 1, 90 ), gmdate( 'Y-m-d H:i:s', time() - 60 ) );
	$GLOBALS['o3_coupon_throw'] = true; // La API de cupones se cae después de la compuerta.
	try {
		bsc_process_inactivity_followup_emails();
		o3_check( false, 'La excepción debe propagarse.' );
	} catch ( RuntimeException $e ) {
		o3_check( 'coupon_api_down' === $e->getMessage(), 'Excepción esperada.' );
	}
	$ref = bsc_marketing_reminder_ref( 'inactive', $p['subject'] );
	o3_check( 'contact_released' === o3_state( $env, $ref ), 'La reserva no queda en contact_held.' );
	// Un resultado «aborted» explícito libera igual.
	$q   = o3_person( $env );
	$qr  = bsc_marketing_reminder_ref( 'cart', $q['subject'] );
	$dec = bsc_marketing_reminder_decision( 'cart', $q['subject'] );
	o3_check( true === $dec['allowed'] && 'contact_held' === o3_state( $env, $qr ), 'Compuerta abierta, reserva tomada.' );
	bsc_marketing_reminder_report( 'cart', $q['subject'], 'aborted', 'email', $dec['ref'] );
	o3_check( 'contact_released' === o3_state( $env, $qr ), 'aborted libera.' );
	echo "OUT03 reservas huérfanas.\n";
}

/** Limpieza: se purga lo viejo y lo incierto se resuelve conservadoramente, con rastro. */
function o3_retention( array $env ): void {
	o3_reset();
	$t    = "`{$env['prefix']}bsc_chat_events`";
	$rows = array(
		'rel91'  => array( 'contact_released', 91 ),
		'sent91' => array( 'contact_sent', 91 ),
		'sent80' => array( 'contact_sent', 80 ),
		'rel10'  => array( 'contact_released', 10 ),
		'rec31'  => array( 'contact_reconcile', 31 ),
		'rec29'  => array( 'contact_reconcile', 29 ),
		'held1'  => array( 'contact_held', 0 ),
	);
	$id = static fn( string $n ): string => "UNHEX(SHA2('o3ret-{$n}-" . $env['prefix'] . "',256))";
	foreach ( $rows as $name => $row ) {
		$ok = $env['conn']->query( sprintf( "INSERT INTO %s (id,dedupe_key,kind,state,received_at,occurred_at) VALUES (UUID(),%s,'contact.email','%s',UTC_TIMESTAMP(6),DATE_SUB(UTC_TIMESTAMP(6),INTERVAL %d DAY))", $t, $id( $name ), $row[0], $row[1] ) );
		o3_check( true === $ok, 'Sembrar ' . $name . ': ' . $env['conn']->error );
	}
	$state = static fn( string $n ): ?string => o3_val( $env, "SELECT state FROM {$t} WHERE dedupe_key=" . $id( $n ) );
	$audit = static fn( string $n ): int => (int) o3_val( $env, "SELECT COUNT(*) FROM {$t} WHERE dedupe_key=UNHEX(SHA2(CONCAT('resolved|',HEX(" . $id( $n ) . ")),256)) AND kind='contact.resolved'" );
	$env['reserve']->reconcile_stale( 900 );
	o3_check( null === $state( 'rel91' ) && null === $state( 'sent91' ), 'Se purga lo liberado y lo enviado de más de 90 días.' );
	o3_check( 'contact_sent' === $state( 'sent80' ) && 'contact_released' === $state( 'rel10' ), 'Lo reciente se conserva.' );
	o3_check( 'contact_sent' === $state( 'rec31' ) && 1 === $audit( 'rec31' ), 'La conciliación de 31 días se resuelve como enviada, con rastro.' );
	o3_check( 'contact_reconcile' === $state( 'rec29' ) && 0 === $audit( 'rec29' ), 'La de 29 días espera.' );
	o3_check( 'contact_held' === $state( 'held1' ), 'Lo abierto reciente no se toca.' );
	$env['reserve']->reconcile_stale( 900 );
	o3_check( 1 === $audit( 'rec31' ) && 'contact_sent' === $state( 'rec31' ), 'Repetir no duplica el rastro.' );
	$env['conn']->query( "DELETE FROM {$t} WHERE kind IN ('contact.email','contact.resolved') AND (dedupe_key=" . implode( ' OR dedupe_key=', array_map( $id, array_keys( $rows ) ) ) . " OR (kind='contact.resolved' AND dedupe_key=UNHEX(SHA2(CONCAT('resolved|',HEX(" . $id( 'rec31' ) . ")),256))))" );
	echo "OUT03 retención y resolución.\n";
}

/** Conexión condicional de Module: sin adaptador de evidencia no se engancha nada. */
function o3_wire( array $env, ?ContactFacts $facts ): void {
	if ( null === $facts ) {
		return;
	}
	o3_connect( new ReserveContact( $env['store'], $facts ) );
}

/** Módulo encendido sin adaptador: el correo de carrito sale exactamente como hoy. */
function o3_no_adapter( array $env ): void {
	o3_reset();
	o3_wire( $env, null );
	o3_check( ! has_filter( 'bsc_cart_reminder_allowed' ) && ! has_filter( 'bsc_cart_reminder_outcome' ), 'Sin adaptador no hay ganchos.' );
	$p   = o3_person( $env, array( 'none' => true ) );
	o3_cart( $p['email'] );
	$log = count( $env['db']->log );
	o3_check( 1 === bsc_process_abandoned_carts() && array( $p['email'] ) === $GLOBALS['o3_mails'], 'El correo de carrito sale.' );
	o3_check( count( $env['db']->log ) === $log && null === o3_state( $env, $p['ref'] ), 'Sin sentencias ni reservas.' );
	// Con adaptador, la misma persona sin permiso queda bloqueada.
	o3_reset();
	o3_wire( $env, $env['facts'] );
	o3_check( has_filter( 'bsc_cart_reminder_allowed' ), 'Con adaptador se engancha.' );
	$q = o3_person( $env, array( 'none' => true ) );
	o3_cart( $q['email'] );
	o3_check( 0 === bsc_process_abandoned_carts() && array() === $GLOBALS['o3_mails'], 'Con adaptador y sin permiso, bloqueado.' );
	echo "OUT03 módulo encendido sin adaptador.\n";
}

// ------------------------------------------------------------------ procesos a la vez

/**
 * Parte hija: reconstruye su pila, espera la señal y actúa como correo o como chat.
 *
 * @param array<string,mixed> $env Entorno.
 * @param string              $role `email` o `chat`.
 * @param string              $email Correo de la persona.
 */
function o3_child( array $env, string $role, string $email ): void {
	$subject = bsc_marketing_reminder_context( $email, time() - 10 * HOUR_IN_SECONDS );
	if ( 'email' === $role ) {
		o3_connect( $env['reserve'] );
	}
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	if ( "GO\n" !== fgets( STDIN ) ) {
		fwrite( STDOUT, "RESULT fail nogo\n" );
		return;
	}
	try {
		if ( 'email' === $role ) {
			fwrite( STDOUT, 'RESULT ' . bsc_marketing_reminder_send( 'cart', $subject, static fn(): bool => wp_mail( $email, 's', 'm' ) ) . "\n" );
		} else {
			$ref     = bsc_marketing_reminder_ref( 'cart', $subject );
			$outcome = $env['reserve']->reserve( $ref, 'whatsapp', $subject );
			if ( ReserveContact::RESERVED === $outcome ) {
				$env['reserve']->finish( $ref, 'whatsapp', 'sent' );
			}
			fwrite( STDOUT, 'RESULT chat-' . $outcome . "\n" );
		}
	} catch ( Throwable $error ) {
		fwrite( STDOUT, 'RESULT crash ' . get_class( $error ) . ': ' . str_replace( "\n", ' ', $error->getMessage() ) . "\n" );
	}
}

/**
 * Lanza dos hijos sobre la misma persona, los sincroniza y recoge sus resultados.
 *
 * @param string       $prefix Prefijo.
 * @param string       $email Correo.
 * @param list<string> $roles Papel de cada hijo.
 * @return list<string> Línea de resultado de cada uno.
 */
function o3_race( string $prefix, string $email, array $roles ): array {
	$procs = array();
	foreach ( $roles as $role ) {
		$pipes   = array();
		$process = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, $role, $email ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		o3_check( is_resource( $process ), 'No se pudo lanzar el hijo.' );
		$procs[] = array( $process, $pipes );
	}
	foreach ( $procs as $p ) {
		o3_check( "READY\n" === fgets( $p[1][1] ), 'El hijo no quedó listo.' );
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

/** Correo y chat a la vez sobre el mismo carrito: un ganador. También dos correos y dos chats. */
function o3_concurrent( array $env, string $prefix ): void {
	$pairs = array(
		array( 'email', 'chat' ),
		array( 'chat', 'email' ),
		array( 'email', 'email' ),
		array( 'chat', 'chat' ),
	);
	foreach ( $pairs as $i => $roles ) {
		for ( $round = 0; $round < 3; ++$round ) {
			$p   = o3_person( $env );
			$out = o3_race( $prefix, $p['email'], $roles );
			$won = array_values( array_filter( $out, static fn( string $l ): bool => 'RESULT sent' === $l || 'RESULT chat-' . ReserveContact::RESERVED === $l ) );
			$lbl = implode( '+', $roles ) . ' ronda ' . $round;
			o3_check( 1 === count( $won ), $lbl . ': un solo ganador: ' . implode( ' | ', $out ) );
			o3_check( '1' === o3_val( $env, "SELECT COUNT(*) FROM `{$env['prefix']}bsc_chat_events` WHERE dedupe_key=UNHEX('" . ReserveContact::key( $p['ref'] ) . "')" ), $lbl . ': una sola fila de reserva.' );
			o3_check( 'contact_sent' === o3_state( $env, $p['ref'] ), $lbl . ': estado enviado.' );
			$loser = array_values( array_diff_key( $out, array_intersect( $out, $won ) ) );
			o3_check( 1 === count( $loser ) && ( 'RESULT suppressed' === $loser[0] || 'RESULT blocked' === $loser[0] || 'RESULT chat-' . ReserveContact::TAKEN === $loser[0] || 'RESULT chat-' . ReserveContact::ALREADY_SENT === $loser[0] ), $lbl . ': el perdedor cede: ' . implode( ' | ', $out ) );
		}
	}
	echo "OUT03 dos procesos a la vez (correo y chat, 12 rondas).\n";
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
	fwrite( STDERR, "OUT03 requiere la configuración MySQL desechable autorizada.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "OUT03 no pudo conectar.\n" );
	exit( 1 );
}
$is_child = isset( $argv[1] ) && '--child' === $argv[1];
$prefix   = $is_child ? ( $argv[2] ?? '' ) : 't' . bin2hex( random_bytes( 5 ) ) . '_';
$owned    = false;
$exit     = 0;
try {
	o3_check( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ), 'Prefijo inválido.' );
	if ( $is_child ) {
		o3_child( o3_env( $conn, $prefix ), (string) ( $argv[3] ?? '' ), (string) ( $argv[4] ?? '' ) );
	} else {
		o3_check( '0' === o3_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado.' );
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		o3_check( true === $conn->query( strtr( $ddl['events'], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'create_events: ' . $conn->error );
		$owned = true;
		o3_check( true === $conn->query( "CREATE TABLE `{$prefix}out03_facts` (person CHAR(64) NOT NULL, authorized TINYINT NOT NULL, withdrawn TINYINT NOT NULL, purchase_at BIGINT NOT NULL, issue_open TINYINT NOT NULL, n_reads INT NOT NULL DEFAULT 0, withdraw_on_read INT NOT NULL DEFAULT 0, PRIMARY KEY (person)) ENGINE=InnoDB" ), 'create_facts: ' . $conn->error );
		o3_check( true === $conn->query( "CREATE TABLE `{$prefix}bsc_customer_followups` (contact_key VARCHAR(191) NOT NULL, user_id BIGINT UNSIGNED NOT NULL DEFAULT 0, latest_order_id BIGINT UNSIGNED NOT NULL, last_purchase_at DATETIME NOT NULL, repurchase_due_at DATETIME NOT NULL, repurchase_retry_at DATETIME NOT NULL, repurchase_sent_at DATETIME NULL, inactivity_due_at DATETIME NOT NULL, inactivity_retry_at DATETIME NOT NULL, inactivity_sent_at DATETIME NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (contact_key)) ENGINE=InnoDB" ), 'create_state: ' . $conn->error );
		$list = array(
			'normal'      => 'o3_normal',
			'withdrawal'  => 'o3_withdrawal',
			'purchase'    => 'o3_purchase',
			'blocked'     => 'o3_blocked',
			'ambiguous'   => 'o3_ambiguous',
			'overlap'     => 'o3_overlap',
			'stale'       => 'o3_stale',
			'queue'       => 'o3_queue',
			'queue_rep'   => 'o3_queue_repurchase',
			'tech_error'  => 'o3_technical_error',
			'contract'    => 'o3_contract',
			'midnight'    => 'o3_midnight',
			'weekly'      => 'o3_weekly',
			'cache'       => 'o3_cache',
			'orphan'      => 'o3_orphan',
			'retention'   => 'o3_retention',
			'noadapter'   => 'o3_no_adapter',
			'transact'    => 'o3_transactional',
			'off'         => 'o3_module_off',
			'suppressed'  => 'o3_suppressed_row',
		);
		foreach ( array( 'fwd', 'rev' ) as $pass_name ) {
			$names = 'fwd' === $pass_name ? array_keys( $list ) : array_reverse( array_keys( $list ) );
			foreach ( $names as $label ) {
				$list[ $label ]( o3_env( $conn, $prefix ) );
			}
		}
		o3_concurrent( o3_env( $conn, $prefix ), $prefix );
		// Sin residuos: al borrar las tablas del prefijo no queda ninguna.
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_events`" );
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}out03_facts`" );
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_customer_followups`" );
		$owned = false;
		o3_check( '0' === o3_val( array( 'conn' => $conn ), "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Quedaron tablas del ensayo.' );
		echo "OUT03 OK: camino normal y adverso, correo y chat a la vez, compra posterior, retiro en mitad, correo ambiguo, transaccional intacto, módulo apagado, sin autorización, incidencia y repetición sin residuos.\n";
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'OUT03 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	if ( ! $is_child && $owned ) {
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_events`" );
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}out03_facts`" );
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_customer_followups`" );
	}
	$conn->close();
}
exit( $exit );
