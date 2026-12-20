<?php
/**
 * Conexión del Centro de control, el equipo, los avisos y las herramientas de la bandeja (H1).
 *
 * Recorre el camino por los ganchos y las rutas reales de Module, con transporte simulado y la base desechable:
 * un mensaje entra y queda en espera, avisa una sola vez a quien está en turno, el reparto lo asigna sin pisar una
 * toma manual y el Centro de control muestra la espera. La pausa detiene WhatsApp e Instagram. Cubre pospuestos,
 * etiquetas, el apagado sin residuos y las carreras con dos conexiones reales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\AutoAssign;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Db\InboxToolsStore;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Shift;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\NotifyStore;
use BSC\Chat\Infrastructure\Db\TeamStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Module;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']       = array();
$GLOBALS['routes']      = array();
$GLOBALS['queue']       = array();
$GLOBALS['scheduled']   = array();
$GLOBALS['as_pending']  = array();
$GLOBALS['unscheduled'] = array();
$GLOBALS['options']     = array();
$GLOBALS['menu']        = array();
$GLOBALS['styles']      = array();
$GLOBALS['scripts']     = array();
$GLOBALS['mails']       = array();
$GLOBALS['user']        = 7;
$GLOBALS['caps']        = array(
	7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ),
	5 => array( 'bsc_chat_read', 'bsc_chat_reply' ),
	6 => array( 'bsc_chat_read', 'bsc_chat_reply' ),
	8 => array( 'bsc_chat_read' ),
	9 => array(),
);
$GLOBALS['names']       = array(
	5 => 'Ana',
	6 => 'Beto',
	7 => 'Sara',
	8 => 'Leo',
);

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function ops07_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
function ops07_hook_count(): int {
	return array_sum( array_map( 'count', $GLOBALS['hooks'] ) );
}
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-4' . substr( $b, 13, 3 ) . '-a' . substr( $b, 17, 3 ) . '-' . substr( $b, 20, 12 );
}
function get_current_user_id(): int {
	return $GLOBALS['user'];
}
function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
	return $GLOBALS['user'];
}
function wp_verify_nonce( string $nonce, string $action ): bool {
	return 'valid' === $nonce && 'wp_rest' === $action;
}
function wp_get_session_token(): string {
	return 'token';
}
final class WP_Session_Tokens {
	public static function get_instance( int $user ): self {
		return new self();
	}
	public function verify( string $token ): bool {
		return 'token' === $token;
	}
}
function user_can( int $user, string $capability ): bool {
	return in_array( $capability, $GLOBALS['caps'][ $user ] ?? array(), true );
}
function current_user_can( string $capability ): bool {
	return user_can( $GLOBALS['user'], $capability );
}
function get_users( array $args ): array {
	$out = array();
	foreach ( $GLOBALS['names'] as $id => $name ) {
		if ( ! isset( $args['capability'] ) || user_can( $id, $args['capability'] ) ) {
			$out[] = (object) array(
				'ID'           => $id,
				'display_name' => $name,
			);
		}
	}
	return $out;
}
function get_userdata( int $id ): object|false {
	return isset( $GLOBALS['names'][ $id ] ) ? (object) array( 'user_email' => strtolower( $GLOBALS['names'][ $id ] ) . '@bsc.test' ) : false;
}
function admin_url( string $path = '' ): string {
	return 'https://tienda.test/wp-admin/' . $path;
}
function wp_mail( string $to, string $subject, string $message ): bool {
	$GLOBALS['mails'][] = array( $to, $subject, $message );
	return true;
}
function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['routes'][ $args['methods'] . ' ' . $route ] = $args;
}
function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string {
	$GLOBALS['menu'][ $slug ] = $capability;
	return 'hook_' . $slug;
}
function get_current_screen(): object {
	return (object) array( 'id' => $GLOBALS['screen'] ?? '' );
}
function get_stylesheet_directory_uri(): string {
	return 'https://theme.test';
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {
	$GLOBALS['styles'][ $handle ] = $src;
}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {
	$GLOBALS['scripts'][ $handle ] = $src;
}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	$key = $hook . '|' . $args[0] . '|' . $group;
	if ( $unique && isset( $GLOBALS['as_pending'][ $key ] ) ) {
		return 0;
	}
	$GLOBALS['as_pending'][ $key ] = true;
	$GLOBALS['queue'][]            = $args[0];
	return 1;
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
	$GLOBALS['unscheduled'][] = $group;
	$GLOBALS['scheduled']     = array();
	$GLOBALS['as_pending']    = array();
}
function get_option( string $name, mixed $default = false ): mixed {
	return $GLOBALS['options'][ $name ] ?? $default;
}
function update_option( string $name, mixed $value ): bool {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['options'][ $name ] );
	return true;
}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
	return isset( $GLOBALS['scheduled'][ $hook ] );
}
function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	$GLOBALS['scheduled'][ $hook ] = $interval;
	return 1;
}
/** Ninguna prueba puede salir a la red. */
function wp_remote_post(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_remote_request(): never {
	throw new RuntimeException( 'network_forbidden' );
}
final class WooCommerce {}
final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
}
final class WP_REST_Response {
	public function __construct( public mixed $data, public int $status, public array $headers = array() ) {}
}
final class WP_REST_Request {
	public function __construct( private string $method, private string $route, private array $params, private array $body, private array $query, private string $nonce, private string $key ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): string {
		return match ( strtolower( $name ) ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => '',
		};
	}
	public function get_url_params(): array {
		return $this->params;
	}
	public function get_body(): string {
		return 'GET' === $this->method ? '' : (string) json_encode( $this->body );
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return $this->route;
	}
}

/** Conexión real con la forma mínima de wpdb. */
final class Ops07Db {
	public string $last_error = '';
	public string $options;
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public function __construct( public mysqli $connection, public string $prefix ) {
		$this->options = $prefix . 'options';
	}
	public function suppress_errors( bool $value = true ): bool {
		return false;
	}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		) ?? '';
	}
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	/** Gancho de ensayo: corre una vez tras la lectura de etiquetas de un hilo. */
	public ?Closure $after_tag_read = null;
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		$rows             = $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
		if ( null !== $this->after_tag_read && str_starts_with( $sql, 'SELECT tag,label FROM' ) ) {
			$hook                 = $this->after_tag_read;
			$this->after_tag_read = null;
			$hook();
		}
		return $rows;
	}
	/** @return list<string> */
	public function get_col( string $sql ): array {
		return array_column( $this->get_results( $sql ), 'id' );
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Ops07Db::class, 'wpdb' );

function ops07_connect(): ?mysqli {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		return null;
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	return $connection instanceof mysqli ? $connection : null;
}

// ------------------------------------------------------------------ Modo hijo: un reclamo en un proceso propio
if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	require dirname( __DIR__, 2 ) . '/bootstrap.php';
	$link = ops07_connect();
	if ( null === $link || ! preg_match( '/^t[0-9a-f]{10}_$/D', (string) ( $argv[3] ?? '' ) ) ) {
		exit( 1 );
	}
	$child = new NotifyStore( new Ops07Db( $link, $argv[3] ), new Encryption( 'v1', array( 'v1' => str_repeat( 'k', 32 ) ), str_repeat( 'h', 32 ) ) );
	if ( 'subscribe' === ( $argv[2] ?? '' ) ) {
		while ( microtime( true ) < (float) $argv[6] ) {
			usleep( 200 );
		}
		fwrite( STDOUT, 'sub=' . ( $child->subscribe( (int) $argv[4], 'https://fcm.googleapis.com/fcm/send/c' . $argv[5], 'k', 'a', time() ) ? '1' : '0' ) . "\n" );
		exit( 0 );
	}
	// Todos los hijos esperan la misma hora de salida para chocar de verdad.
	while ( microtime( true ) < (float) $argv[6] ) {
		usleep( 200 );
	}
	fwrite( STDOUT, 'claim=' . ( $child->claim( $argv[4], (int) $argv[5], (int) $argv[7] ) ? '1' : '0' ) . "\n" );
	exit( 0 );
}

function ops07_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		$lines = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( isset( $frame['line'] ) && ! in_array( $frame['function'], array( 'ops07_check' ), true ) ) {
				$lines[] = $frame['function'] . ':' . $frame['line'];
			}
		}
		throw new RuntimeException( 'OPS07: ' . $message . ' @' . implode( ' <- ', array_slice( $lines, 0, 3 ) ) . ' [' . ops07_jobs() . ']' );
	}
}
function ops07_jobs(): string {
	$db = $GLOBALS['wpdb'] ?? null;
	if ( ! $db instanceof Ops07Db ) {
		return '';
	}
	$rows = $db->get_results( "SELECT kind,state,COUNT(*) AS n FROM `{$db->prefix}bsc_chat_jobs` GROUP BY kind,state" );
	return implode( ';', array_map( static fn( array $r ): string => $r['kind'] . ':' . $r['state'] . 'x' . $r['n'], $rows ) );
}
function ops07_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
function ops07_drain(): void {
	for ( $round = 0; $round < 10; $round++ ) {
		$guard = 0;
		while ( $GLOBALS['queue'] && $guard++ < 200 ) {
			$id = array_shift( $GLOBALS['queue'] );
			unset( $GLOBALS['as_pending'][ 'bsc_chat_job|' . $id . '|bsc-chat' ] );
			ops07_do( 'bsc_chat_job', $id );
		}
		if ( 0 === ops07_count( 'jobs', "state='pending' AND kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','assistant.turn','message.send')" ) ) {
			return;
		}
		usleep( 300000 );
		ops07_do( 'bsc_chat_watchdog' );
	}
}
/** Llama a la ruta registrada con su plantilla (`{thread_id}`, `{reply_id}`…) y devuelve la respuesta o el error. */
function ops07_call( string $method, string $path, array $body = array(), array $query = array(), array $params = array(), int $user = 7, string $nonce = 'valid', ?string $key = null ): WP_REST_Response|WP_Error {
	$GLOBALS['user'] = $user;
	$binding         = null;
	foreach ( $GLOBALS['routes'] as $pattern => $args ) {
		if ( $method . ' ' . $path === preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $pattern ) ) {
			$binding = $args;
		}
	}
	ops07_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$route   = $path;
	foreach ( $params as $name => $value ) {
		$route = str_replace( '{' . $name . '}', $value, $route );
	}
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $route, $params, $body, $query, $nonce, $key ?? wp_generate_uuid4() );
	$allowed = $binding['permission_callback']( $request );
	return true === $allowed ? $binding['callback']( $request ) : $allowed;
}
function ops07_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	ops07_check( $response instanceof WP_REST_Response && $status === $response->status, 'respuesta esperada ' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code : (string) $response->status ) );
	return is_array( $response->data ) ? $response->data : array();
}
function ops07_error( WP_REST_Response|WP_Error $response, string $code ): void {
	ops07_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code, 'error esperado ' . $code . ' y llegó ' . ( $response instanceof WP_Error ? $response->code : 'éxito' ) );
}
function ops07_event( string $channel, string $event_id, string $text, string $sender ): ChannelEvent {
	$account = 'whatsapp' === $channel ? 'bsc-simulacion-wa' : 'bsc-simulacion-ig';
	return new ChannelEvent( new InboundEvent( $channel, $account, $sender, $event_id, 'm-' . $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
}
/** Entra un mensaje y deja pasar la cola. Devuelve el hilo del remitente. */
function ops07_inbound( string $channel, string $sender, string $text = 'Hola' ): string {
	Module::receive( array( ops07_event( $channel, 'e-' . bin2hex( random_bytes( 6 ) ), $text, $sender ) ) );
	ops07_drain();
	$db = $GLOBALS['wpdb'];
	return (string) $db->get_var( "SELECT id FROM `{$db->prefix}bsc_chat_threads` ORDER BY last_activity_at DESC, id LIMIT 1" );
}
function ops07_thread_row( string $thread ): array {
	$db = $GLOBALS['wpdb'];
	return $db->get_row( "SELECT state,owner_id,version FROM `{$db->prefix}bsc_chat_threads` WHERE id='{$thread}'" ) ?? array();
}
function ops07_mails( string $starts = '' ): array {
	return array_values( array_filter( $GLOBALS['mails'], static fn( array $m ): bool => '' === $starts || str_starts_with( $m[1], $starts ) ) );
}

// ------------------------------------------------------------------ Base desechable
$connection = ops07_connect();
if ( null === $connection ) {
	fwrite( STDERR, "OPS07 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$other  = ops07_connect();
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit   = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
	putenv( $variable );
}
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );

/**
 * Reparto armado a mano sobre una conexión propia, con un gancho tras leer la cola y antes de reclamar.
 *
 * @param array<int,string> $people Personas del equipo.
 * @param list<array{int,string}> $notices Avisos de supervisión enviados.
 */
function ops07_assigner( Ops07Db $db, Encryption $crypto, array $people, ?Closure $after_read, array &$notices ): AutoAssign {
	$work  = new UnitOfWork( $db );
	$chat  = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
	$store = new TeamStore( $db );
	$clock = new class() implements Clock {
		public function now(): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		}
	};
	return new AutoAssign(
		$clock,
		$chat,
		$work,
		$store->shifts( ... ),
		$store->settings( ... ),
		static function ( int $team, int $limit ) use ( $store, &$after_read ): array {
			$rows = $store->waiting( $team, $limit );
			if ( null !== $after_read ) {
				$hook       = $after_read;
				$after_read = null;
				$hook();
			}
			return $rows;
		},
		$store->loads( ... ),
		static fn( int $agent, int $team, string $channel ): bool => true,
		$store->record_alert( ... ),
		static function ( int $team, string $thread, int $waited ) use ( &$notices ): void {
			$notices[] = array( $team, $thread );
		},
		$store->save_shift( ... ),
		$store->save_settings( ... ),
		static fn( int $team ): array => array_map( static fn( int $id, string $name ): array => array( 'user_id' => $id, 'name' => $name ), array_keys( $people ), $people )
	);
}

try {
	ops07_check( $GLOBALS['hooks'] === array(), 'sin ganchos antes de cargar' );
	$db              = new Ops07Db( $connection, $prefix );
	$db_other        = new Ops07Db( $other, $prefix );
	$GLOBALS['wpdb'] = $db;
	ops07_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	require dirname( __DIR__, 2 ) . '/index.php';
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	if ( true ) {
/** Transporte de canal que anota lo que recibe. */
	final class Ops07Transport implements ChannelAdapter {
		/** @var list<array{string,string,string}> */
		public array $sent = array();
		public function normalize( array $data ): InboundEvent {
			throw new LogicException( 'unused' );
		}
		public function send( string $account, string $sender, string $body ): DeliveryResult {
			$this->sent[] = array( $account, $sender, $body );
			return new DeliveryResult( Delivery::Sent, 'fake-' . count( $this->sent ) );
		}
	}
	}
	Module::install();
	ops07_check( ( new BSC\Chat\Infrastructure\Db\Schema( $db ) )->ready(), 'esquema listo con la migración 012' );
	foreach ( array( 'notify_prefs', 'notify_subs', 'notify_claims' ) as $table ) {
		ops07_check( 1 === (int) $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$prefix}bsc_chat_{$table}'" )->fetch_row()[0], 'tabla ' . $table );
	}
	Module::install();
	$tables = (int) $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc_chat_%'" )->fetch_row()[0];

	// ---------------------------------------------------------- Avisos: reclamo atómico con caducidad (dos conexiones reales)
	$store = new NotifyStore( $db, new Encryption( 'v1', array( 'v1' => random_bytes( 32 ) ), random_bytes( 32 ) ) );
	$now   = time();
	ops07_check( true === $store->claim( 'adm12:caso-1', 3600, $now ), 'el primer reclamo gana' );
	ops07_check( false === $store->claim( 'adm12:caso-1', 3600, $now + 10 ), 'el segundo, mientras vive, pierde' );
	ops07_check( false === ( new NotifyStore( $db_other ) )->claim( 'adm12:caso-1', 3600, $now + 20 ), 'otra conexión tampoco lo toma' );
	ops07_check( true === $store->claim( 'adm12:caso-1', 3600, $now + 3601 ), 'caducado, se puede reclamar otra vez' );
	$store->release( 'adm12:caso-1' );
	ops07_check( true === ( new NotifyStore( $db_other ) )->claim( 'adm12:caso-1', 3600, $now + 3602 ), 'liberado, otra conexión lo reclama' );
	ops07_check( false === $store->claim( '', 60, $now ) && false === $store->claim( str_repeat( 'x', 81 ), 60, $now ) && false === $store->claim( 'bad key', 60, $now ), 'claves inválidas' );
	ops07_check( 1 === $store->purge( $now + 99999 ) && 0 === ops07_count( 'notify_claims' ), 'purga de reclamos caducados' );

	$race = static function ( string $key, int $ttl, int $at ) use ( $prefix ): int {
		$start = microtime( true ) + 1.0;
		$procs = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$procs[] = proc_open( array( PHP_BINARY, __FILE__, '--child', 'claim', $prefix, $key, (string) $ttl, (string) $start, (string) $at ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
		}
		$won = 0;
		foreach ( $procs as $i => $proc ) {
			$won += substr_count( (string) stream_get_contents( $pipes[ $i ][1] ), 'claim=1' );
			proc_close( $proc );
		}
		return $won;
	};
	ops07_check( 1 === $race( 'adm12:carrera-1', 3600, $now ), 'seis procesos reclaman a la vez: gana uno solo' );
	ops07_check( 0 === $race( 'adm12:carrera-1', 3600, $now + 5 ), 'ninguno gana mientras vive' );
	ops07_check( 1 === $race( 'adm12:carrera-1', 3600, $now + 4000 ), 'caducado, seis procesos a la vez: gana uno solo' );

	// ---------------------------------------------------------- Preferencias y suscripciones
	ops07_check( array( 'enabled' => true, 'push' => true, 'mail' => true ) === $store->preferences( 5 ), 'sin fila, los avisos están activos' );
	$store->save_preferences( 5, true, false, true, $now );
	ops07_check( array( 'enabled' => true, 'push' => false, 'mail' => true ) === $store->preferences( 5 ), 'las preferencias se reemplazan' );
	$store->save_preferences( 5, true, true, true, $now );
	ops07_check( true === $store->subscribe( 5, 'https://fcm.googleapis.com/fcm/send/uno', 'k1', 'a1', $now ) && true === $store->subscribe( 5, 'https://fcm.googleapis.com/fcm/send/uno', 'k2', 'a2', $now ), 'suscribir dos veces el mismo endpoint' );
	ops07_check( array( 'https://fcm.googleapis.com/fcm/send/uno' ) === $store->endpoints( 5 ) && 1 === $store->subscriptions( 5 ), 'una sola suscripción' );
	for ( $i = 0; $i < 12; $i++ ) {
		$store->subscribe( 5, 'https://fcm.googleapis.com/fcm/send/n' . $i, 'k', 'a', $now );
	}
	ops07_check( NotifyStore::MAX_SUBSCRIPTIONS === $store->subscriptions( 5 ), 'tope de suscripciones por persona' );
	ops07_check( true === $store->unsubscribe( 5, 'https://fcm.googleapis.com/fcm/send/uno' ) && false === $store->unsubscribe( 5, 'https://fcm.googleapis.com/fcm/send/uno' ) && false === $store->unsubscribe( 6, 'https://fcm.googleapis.com/fcm/send/n0' ), 'retirar la propia y no la ajena' );
	foreach ( $store->endpoints( 5 ) as $endpoint ) {
		$store->unsubscribe( 5, $endpoint );
	}

	// ---------------------------------------------------------- Arranque, rutas y superficie
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	ops07_do( 'after_setup_theme' );
	ops07_check( 'simulation' === Module::mode(), 'modo simulación' );
	$known = array( 'action_scheduler_init', 'admin_body_class', 'admin_enqueue_scripts', 'admin_menu', 'after_setup_theme', 'bsc_chat_job', 'bsc_chat_watchdog', 'rest_api_init', 'shutdown', 'wp_privacy_personal_data_erasers', 'wp_privacy_personal_data_exporters' );
	$hook_names = array_keys( $GLOBALS['hooks'] );
	sort( $hook_names );
	ops07_check( $known === $hook_names, 'OPS07 no agrega ganchos: ' . implode( ',', $hook_names ) );
	ops07_do( 'rest_api_init' );
	$expected = array(
		'GET /control', 'GET /team', 'POST /team/shifts', 'POST /team/settings', 'POST /pause',
		'GET /quick-replies', 'POST /quick-replies', 'POST /quick-replies/{reply_id}/delete',
		'POST /threads/{thread_id}/snooze', 'POST /threads/{thread_id}/unsnooze', 'POST /threads/{thread_id}/tags',
		'GET /attachments/product', 'GET /attachments/coupon', 'GET /filters', 'POST /filters', 'POST /filters/delete',
		'GET /notify', 'POST /notify/preferences', 'POST /notify/subscriptions', 'POST /notify/subscriptions/delete',
	);
	$found    = array_map( static fn( string $key ): string => (string) preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $key ), array_keys( $GLOBALS['routes'] ) );
	foreach ( $expected as $route ) {
		ops07_check( in_array( $route, $found, true ), 'ruta conectada ' . $route );
	}
	ops07_check( ! array_filter( $found, static fn( string $r ): bool => str_contains( $r, 'webhooks' ) ), 'ningún webhook' );

	$transport = new Ops07Transport();
	$pushes    = array();
	Module::override( 'transport', $transport );
	Module::override( 'catalog', array( 'messages/es_CO/greeting.md' => array( 'text' => '¡Hola! Soy el asistente de BSC. ¿Qué buscas hoy?' ) ) );
	Module::override(
		'push',
		static function ( string $endpoint, string $json, int $ttl ) use ( &$pushes ): int {
			$pushes[] = array( $endpoint, $json );
			return 201;
		}
	);
	Module::override( 'mail', static fn( string $to, string $subject, string $body ): bool => wp_mail( $to, $subject, $body ) );

	// Adversos de acceso en las rutas nuevas.
	ops07_error( ops07_call( 'GET', '/control', array(), array(), array(), 7, '' ), 'unauthenticated' );
	ops07_error( ops07_call( 'GET', '/control', array(), array(), array(), 9 ), 'forbidden' );
	ops07_error( ops07_call( 'GET', '/team', array(), array(), array(), 8 ), 'forbidden' );
	ops07_error( ops07_call( 'POST', '/team/settings', array( 'auto_assign' => true, 'max_wait_seconds' => 60 ), array(), array(), 5 ), 'forbidden' );
	ops07_error( ops07_call( 'POST', '/team/settings', array( 'auto_assign' => true, 'max_wait_seconds' => 5 ), array(), array(), 7 ), 'invalid_request' );
	ops07_error( ops07_call( 'POST', '/pause', array( 'version' => 1, 'channel' => 'whatsapp', 'paused' => false ), array(), array(), 5 ), 'forbidden' );
	ops07_error( ops07_call( 'GET', '/notify', array(), array(), array(), 9 ), 'forbidden' );
	ops07_error( ops07_call( 'POST', '/quick-replies', array( 'shortcut' => 'saludo', 'body' => 'Hola' ), array(), array(), 5 ), 'forbidden' );

	// ---------------------------------------------------------- Equipo, horarios y avisos configurados por las rutas
	$week = array( '1 00:00-24:00', '2 00:00-24:00', '3 00:00-24:00', '4 00:00-24:00', '5 00:00-24:00', '6 00:00-24:00', '7 00:00-24:00' );
	ops07_ok( ops07_call( 'POST', '/team/shifts', array( 'user_id' => 5, 'timezone' => 'America/Bogota', 'available' => true, 'windows' => $week ) ) );
	ops07_ok( ops07_call( 'POST', '/team/shifts', array( 'user_id' => 6, 'timezone' => 'America/Bogota', 'available' => false, 'windows' => $week ) ) );
	ops07_error( ops07_call( 'POST', '/team/shifts', array( 'user_id' => 8, 'timezone' => 'America/Bogota', 'available' => true, 'windows' => $week ) ), 'invalid_request' );
	ops07_ok( ops07_call( 'POST', '/team/settings', array( 'auto_assign' => true, 'max_wait_seconds' => 60 ) ) );
	$roster = ops07_ok( ops07_call( 'GET', '/team' ) );
	$by_id  = array_column( $roster['members'], null, 'user_id' );
	ops07_check( true === $roster['settings']['auto_assign'] && true === $by_id[5]['on_duty'] && false === $by_id[6]['on_duty'] && 3 === count( $by_id ), 'el equipo guardado se lee igual' );
	$endpoint_ana  = 'https://fcm.googleapis.com/fcm/send/ana-1';
	$endpoint_beto = 'https://updates.push.services.mozilla.com/wpush/v2/beto-1';
	ops07_ok( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => $endpoint_ana, 'p256dh' => 'BPkey-ana', 'auth' => 'auth-ana' ), array(), array(), 5 ) );
	ops07_ok( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => $endpoint_beto, 'p256dh' => 'BPkey-beto', 'auth' => 'auth-beto' ), array(), array(), 6 ) );
	ops07_error( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => 'http://fcm.googleapis.com/x', 'p256dh' => 'k', 'auth' => 'a' ), array(), array(), 5 ), 'invalid_request' );
	$status = ops07_ok( ops07_call( 'GET', '/notify', array(), array(), array(), 5 ) );
	ops07_check( true === $status['enabled'] && 1 === $status['subscriptions'] && is_string( $status['worker_url'] ) && str_contains( $status['worker_url'], 'notify-worker.js?inbox=' ), 'estado de avisos con el worker y la bandeja' );

	// ---------------------------------------------------------- Recorrido de H1: entra, espera, avisa una vez
	$a = ops07_inbound( 'whatsapp', 'cliente-a' );
	ops07_check( 'waiting' === ops07_thread_row( $a )['state'], 'el mensaje deja el chat en espera' );
	ops07_check( 1 === count( $pushes ) && $pushes[0][0] === $endpoint_ana, 'un solo aviso, a quien está en turno: ' . count( $pushes ) );
	$payload = json_decode( $pushes[0][1], true );
	ops07_check( 'whatsapp' === $payload['channel'] && 'waiting' === $payload['reason'] && ! str_contains( $pushes[0][1], $a ) && ! str_contains( $pushes[0][1], 'cliente-a' ), 'el aviso no lleva hilo ni datos de la clienta' );
	Module::receive( array( ops07_event( 'whatsapp', 'e-repetido', 'Sigo aquí', 'cliente-a' ) ) );
	ops07_drain();
	ops07_check( 1 === count( $pushes ) && array() === ops07_mails( 'Chat en espera' ), 'otro mensaje del mismo chat no repite el aviso' );
	$b = ops07_inbound( 'instagram', 'cliente-b' );
	ops07_check( $b !== $a && 2 === count( $pushes ), 'otro chat sí avisa' );
	$c = ops07_inbound( 'whatsapp', 'cliente-c' );
	ops07_check( 3 === count( $pushes ) && array_unique( array_column( $pushes, 0 ) ) === array( $endpoint_ana ), 'solo Ana está en turno' );

	// Toma manual de Beto antes de que corra el reparto.
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/take', array( 'version' => (int) ops07_thread_row( $c )['version'] ), array(), array( 'thread_id' => $c ), 6 ) );
	ops07_check( 6 === (int) ops07_thread_row( $c )['owner_id'], 'Beto tomó el chat C' );

	// El Centro de control muestra la espera.
	$control = ops07_ok( ops07_call( 'GET', '/control' ) );
	ops07_check( 'simulation' === $control['mode'] && 2 === $control['attention']['waiting'] && 1 === $control['attention']['with_agent'] && is_int( $control['attention']['oldest_seconds'] ), 'el resumen muestra dos esperas y una atendida' );
	ops07_check( array( 'whatsapp', 'instagram' ) === array_column( $control['channels'], 'channel' ) && true === $control['can_pause'], 'ambos canales y permiso de pausa' );
	ops07_check( null !== $control['spend'] && 0 === $control['spend']['spent_micro'], 'el gasto de IA sale de la fuente real' );

	// El reparto asigna las esperas y no pisa la toma manual.
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( 5 === (int) ops07_thread_row( $a )['owner_id'] && 5 === (int) ops07_thread_row( $b )['owner_id'], 'el reparto asignó las dos esperas a Ana' );
	ops07_check( 6 === (int) ops07_thread_row( $c )['owner_id'], 'la toma manual quedó intacta' );
	$control = ops07_ok( ops07_call( 'GET', '/control' ) );
	ops07_check( 0 === $control['attention']['waiting'] && 3 === $control['attention']['with_agent'], 'sin esperas y tres atendidos' );
	ops07_check( 3 === count( $pushes ), 'asignar no avisa de nuevo' );

	// ---------------------------------------------------------- Pausa en ambos canales
	$versions = array_column( $control['channels'], 'version', 'channel' );
	ops07_check( true === $control['channels'][0]['paused'] && true === $control['channels'][1]['paused'], 'instalado con las salidas pausadas' );
	foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
		ops07_ok( ops07_call( 'POST', '/pause', array( 'version' => $versions[ $channel ], 'channel' => $channel, 'paused' => false ) ) );
	}
	$control = ops07_ok( ops07_call( 'GET', '/control' ) );
	ops07_check( false === $control['channels'][0]['paused'] && false === $control['channels'][1]['paused'], 'ambos canales reanudados' );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => (int) ops07_thread_row( $a )['version'], 'text' => 'Hola, soy Ana' ), array(), array( 'thread_id' => $a ), 5 ), 202 );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => (int) ops07_thread_row( $b )['version'], 'text' => 'Hola desde IG' ), array(), array( 'thread_id' => $b ), 5 ), 202 );
	ops07_drain();
	ops07_check( 2 === count( $transport->sent ), 'con el canal activo salen las dos respuestas' );
	$versions = array_column( ops07_ok( ops07_call( 'GET', '/control' ) )['channels'], 'version', 'channel' );
	foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
		ops07_ok( ops07_call( 'POST', '/pause', array( 'version' => $versions[ $channel ], 'channel' => $channel, 'paused' => true ) ) );
	}
	ops07_error( ops07_call( 'POST', '/pause', array( 'version' => 99, 'channel' => 'instagram', 'paused' => true ) ), 'conflict' );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => (int) ops07_thread_row( $a )['version'], 'text' => 'Otra más' ), array(), array( 'thread_id' => $a ), 5 ), 202 );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => (int) ops07_thread_row( $b )['version'], 'text' => 'Otra más IG' ), array(), array( 'thread_id' => $b ), 5 ), 202 );
	ops07_drain();
	ops07_check( 2 === count( $transport->sent ) && 2 === ops07_count( 'messages', "author='agent' AND delivery='cancelled'" ), 'pausados, ninguno de los dos canales envía' );

	// ---------------------------------------------------------- Aviso de supervisión por una espera larga
	ops07_ok( ops07_call( 'POST', '/team/shifts', array( 'user_id' => 5, 'timezone' => 'America/Bogota', 'available' => false, 'windows' => $week ) ) );
	ops07_ok( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => 'https://fcm.googleapis.com/fcm/send/sara-1', 'p256dh' => 'BPkey-sara', 'auth' => 'auth-sara' ), array(), array(), 7 ) );
	$d = ops07_inbound( 'whatsapp', 'cliente-d' );
	ops07_check( 'waiting' === ops07_thread_row( $d )['state'] && 3 === count( $pushes ), 'sin nadie en turno no hay aviso de turno' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET waiting_since = waiting_since - INTERVAL 10 MINUTE WHERE id='{$d}'" );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( null === ops07_thread_row( $d )['owner_id'], 'nadie en turno: sigue sin dueño' );
	ops07_check( 4 === count( $pushes ) && 'https://fcm.googleapis.com/fcm/send/sara-1' === $pushes[3][0], 'supervisión recibe el aviso de la espera larga' );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( 4 === count( $pushes ) && 1 === ops07_count( 'team_alerts', "thread_id='{$d}'" ), 'el aviso de la espera larga sale una sola vez' );

	// ---------------------------------------------------------- Pospuestos: salen de la lista y del reparto, y vuelven
	$list = static fn( int $user = 7 ): array => array_column( ops07_ok( ops07_call( 'GET', '/threads', array(), array( 'limit' => '50' ), array(), $user ) )['items'], 'id' );
	ops07_check( in_array( $d, $list(), true ), 'D aparece en la lista' );
	// Solo quien lo atiende pospone: D pasa un momento a Ana y vuelve a la espera con la posposición vigente.
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET owner_id = 5, state = 'human', waiting_since = NULL WHERE id='{$d}'" );
	$snoozed = ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/snooze', array( 'until' => time() + 7200 ), array(), array( 'thread_id' => $d ), 5 ) );
	ops07_check( $d === $snoozed['thread'], 'D pospuesto' );
	ops07_error( ops07_call( 'POST', '/threads/{thread_id}/snooze', array( 'until' => time() + 5 ), array(), array( 'thread_id' => $d ), 5 ), 'invalid_request' );
	ops07_error( ops07_call( 'POST', '/threads/{thread_id}/snooze', array( 'until' => time() + 7200 ), array(), array( 'thread_id' => $d ), 8 ), 'forbidden' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET owner_id = NULL, state = 'waiting', waiting_since = NOW(6), reason = 'customer_requested' WHERE id='{$d}'" );
	ops07_check( ! in_array( $d, $list(), true ), 'el pospuesto desaparece de la lista' );
	$control = ops07_ok( ops07_call( 'GET', '/control' ) );
	ops07_check( 0 === $control['attention']['waiting'], 'el pospuesto no cuenta como espera' );
	ops07_ok( ops07_call( 'POST', '/team/shifts', array( 'user_id' => 5, 'timezone' => 'America/Bogota', 'available' => true, 'windows' => $week ) ) );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_team_alerts`" );
	$before = count( $pushes );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( null === ops07_thread_row( $d )['owner_id'] && $before === count( $pushes ), 'el reparto no asigna ni avisa un pospuesto' );
	// Un mensaje de la clienta lo despierta.
	ops07_inbound( 'whatsapp', 'cliente-d', 'Ya volví' );
	ops07_check( in_array( $d, $list(), true ), 'un mensaje despierta el pospuesto' );
	ops07_check( 1 === ops07_count( 'snoozes', "thread_id='{$d}' AND wake_reason='message'" ), 'despertado por mensaje' );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( 5 === (int) ops07_thread_row( $d )['owner_id'], 'ya despierto, el reparto lo asigna' );
	// A su hora vuelve solo.
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/snooze', array( 'until' => time() + 7200 ), array(), array( 'thread_id' => $d ), 5 ) );
	ops07_check( ! in_array( $d, $list(), true ), 'pospuesto otra vez' );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( ! in_array( $d, $list(), true ), 'antes de su hora sigue oculto' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_snoozes` SET until_at = until_at - 9000 WHERE thread_id='{$d}'" );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( in_array( $d, $list(), true ) && 1 === ops07_count( 'snoozes', "thread_id='{$d}' AND wake_reason='time' AND woken_at IS NOT NULL" ), 'a su hora vuelve a la lista' );
	ops07_check( false === ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/unsnooze', array( 'confirm' => true ), array(), array( 'thread_id' => $d ), 5 ) )['resumed'], 'reanudar uno ya despierto no hace nada' );

	// ---------------------------------------------------------- Etiquetas y filtro por etiqueta
	$tags = ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/tags', array( 'action' => 'add', 'tag' => 'Envío tardío' ), array(), array( 'thread_id' => $a ), 5 ) )['tags'];
	ops07_check( array( array( 'tag' => 'envio tardio', 'label' => 'Envío tardío' ) ) === $tags, 'etiqueta guardada con clave plegada y texto visible' );
	ops07_check( $tags === ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/tags', array( 'action' => 'add', 'tag' => 'envio TARDIO' ), array(), array( 'thread_id' => $a ), 5 ) )['tags'], 'repetir la etiqueta no cambia nada' );
	ops07_error( ops07_call( 'POST', '/threads/{thread_id}/tags', array( 'action' => 'add', 'tag' => '<b>x</b>' ), array(), array( 'thread_id' => $a ), 5 ), 'invalid_request' );
	$reader = new ReflectionMethod( Module::class, 'reader' );
	$reader->setAccessible( true );
	$rows   = $reader->invoke( null, 7 )->threads( 1, 7, null, 'envio tardio' );
	ops07_check( array( $a ) === array_map( static fn( array $row ): string => $row['thread']->id, $rows ), 'la lista filtra por etiqueta' );
	ops07_check( count( $reader->invoke( null, 7 )->threads( 1, 7 ) ) > 1, 'sin etiqueta la lista trae todos' );
	ops07_check( array() === $reader->invoke( null, 7 )->threads( 1, 7, null, 'otra' ), 'etiqueta sin chats' );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/snooze', array( 'until' => time() + 7200 ), array(), array( 'thread_id' => $a ), 5 ) );
	ops07_check( array() === $reader->invoke( null, 7 )->threads( 1, 7, null, 'envio tardio' ), 'un pospuesto no sale ni filtrando' );
	ops07_check( 1 === count( $reader->invoke( null, 7 )->threads( 1, 7, $a ) ), 'el detalle de un pospuesto sigue disponible' );
	ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/unsnooze', array( 'confirm' => true ), array(), array( 'thread_id' => $a ), 5 ) );
	$tags = ops07_ok( ops07_call( 'POST', '/threads/{thread_id}/tags', array( 'action' => 'remove', 'tag' => 'Envío tardío' ), array(), array( 'thread_id' => $a ), 5 ) )['tags'];
	ops07_check( array() === $tags && 0 === ops07_count( 'thread_tags' ), 'etiqueta retirada' );

	// ---------------------------------------------------------- Respuestas rápidas, filtros y adjuntos
	$reply = ops07_ok( ops07_call( 'POST', '/quick-replies', array( 'shortcut' => '/saludo', 'body' => 'Hola, ¿en qué te ayudo?' ) ) );
	ops07_check( 1 === $reply['version'] && 'saludo' === $reply['shortcut'], 'respuesta rápida creada' );
	ops07_error( ops07_call( 'POST', '/quick-replies', array( 'shortcut' => 'saludo', 'body' => 'Otra' ) ), 'conflict' );
	$edited = ops07_ok( ops07_call( 'POST', '/quick-replies', array( 'shortcut' => 'saludo', 'body' => 'Hola de nuevo', 'id' => $reply['id'], 'version' => 1 ) ) );
	ops07_check( 2 === $edited['version'], 'edición con la versión vista' );
	ops07_error( ops07_call( 'POST', '/quick-replies', array( 'shortcut' => 'saludo', 'body' => 'Pisada', 'id' => $reply['id'], 'version' => 1 ) ), 'conflict' );
	ops07_check( 'Hola de nuevo' === ops07_ok( ops07_call( 'GET', '/quick-replies', array(), array( 'q' => '/sal' ), array(), 5 ) )['items'][0]['body'], 'el equipo ve la respuesta al escribir «/»' );
	ops07_check( array() === ops07_ok( ops07_call( 'GET', '/quick-replies', array(), array( 'q' => 'sal' ), array(), 5 ) )['items'], 'sin «/» no hay sugerencias' );
	ops07_check( true === ops07_ok( ops07_call( 'POST', '/quick-replies/{reply_id}/delete', array( 'confirm' => true ), array(), array( 'reply_id' => $reply['id'] ) ) )['deleted'], 'respuesta borrada' );
	ops07_check( false === ops07_ok( ops07_call( 'POST', '/quick-replies/{reply_id}/delete', array( 'confirm' => true ), array(), array( 'reply_id' => $reply['id'] ) ) )['deleted'], 'borrar de nuevo no existe' );
	$filters = ops07_ok( ops07_call( 'POST', '/filters', array( 'name' => 'Mis esperas', 'state' => 'waiting', 'mine' => true ), array(), array(), 5 ) )['items'];
	ops07_check( 'Mis esperas' === $filters[0]['name'] && array() === ops07_ok( ops07_call( 'GET', '/filters', array(), array(), array(), 6 ) )['items'], 'los filtros son de cada persona' );
	ops07_check( true === ops07_ok( ops07_call( 'POST', '/filters/delete', array( 'name' => 'mis esperas' ), array(), array(), 5 ) )['deleted'], 'filtro borrado sin distinguir mayúsculas' );
	ops07_error( ops07_call( 'GET', '/attachments/product', array(), array( 'product_id' => 999 ), array(), 5 ), 'not_found' );
	ops07_error( ops07_call( 'GET', '/attachments/coupon', array(), array( 'code' => 'NOEXISTE' ), array(), 5 ), 'not_found' );

	// ---------------------------------------------------------- Preferencias: silenciar y reactivar
	$muted = ops07_ok( ops07_call( 'POST', '/notify/preferences', array( 'enabled' => false, 'push' => true, 'mail' => true ), array(), array(), 5 ) );
	ops07_check( false === $muted['enabled'], 'avisos silenciados' );
	$before = count( $pushes );
	ops07_inbound( 'whatsapp', 'cliente-e' );
	ops07_check( $before === count( $pushes ), 'silenciada, Ana no recibe el aviso' );
	ops07_ok( ops07_call( 'POST', '/notify/preferences', array( 'enabled' => true, 'push' => true, 'mail' => true ), array(), array(), 5 ) );
	ops07_check( true === ops07_ok( ops07_call( 'POST', '/notify/subscriptions/delete', array( 'endpoint' => $endpoint_ana ), array(), array(), 5 ) )['removed'], 'suscripción retirada' );
	$before_mail = count( ops07_mails( 'Chat en espera' ) );
	ops07_inbound( 'whatsapp', 'cliente-f' );
	ops07_check( $before_mail + 1 === count( ops07_mails( 'Chat en espera' ) ) && 'ana@bsc.test' === ops07_mails( 'Chat en espera' )[ $before_mail ][0], 'sin push activo avisa por correo' );

	// ---------------------------------------------------------- Resumen diario: una sola vez por persona y día
	// Las pasadas anteriores usan el reloj real: desde las 07:00 en Bogotá ya pudieron enviar el resumen del día real.
	$GLOBALS['mails'] = array_values( array_filter( $GLOBALS['mails'], static fn( array $m ): bool => ! str_starts_with( $m[1], 'Resumen de chats' ) ) );
	$clock = new BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( '2031-03-10 13:00:00', new DateTimeZone( 'UTC' ) ) );
	Module::override( 'clock', $clock );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_do( 'bsc_chat_watchdog' );
	$digest = ops07_mails( 'Resumen de chats' );
	ops07_check( 1 === count( $digest ) && 'sara@bsc.test' === $digest[0][0] && str_contains( $digest[0][1], '2031-03-09' ), 'un resumen para quien monitorea, con el día local anterior' );
	$clock->set( new DateTimeImmutable( '2031-03-10 09:00:00', new DateTimeZone( 'UTC' ) ) );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( 1 === count( ops07_mails( 'Resumen de chats' ) ), 'de madrugada (04:00 en Bogotá) no sale otro' );
	$clock->set( new DateTimeImmutable( '2031-03-11 13:00:00', new DateTimeZone( 'UTC' ) ) );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( 2 === count( ops07_mails( 'Resumen de chats' ) ), 'al día siguiente sale el nuevo' );
	Module::override( 'clock', null );

	// ---------------------------------------------------------- Carreras con dos conexiones reales
	$key    = random_bytes( 32 );
	$crypto = new Encryption( 'v1', array( 'v1' => $key ), random_bytes( 32 ) );
	$notices = array();
	$people  = array( 5 => 'Ana', 6 => 'Beto' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL WHERE state='waiting'" );
	$shared = new TeamStore( $db );
	$shared->save_settings( 1, true, 60, 7, time() );
	$shared->save_shift( 1, Shift::from_strings( 5, 'America/Bogota', $week, true ), 7, time() );
	$shared->save_shift( 1, Shift::from_strings( 6, 'America/Bogota', $week, true ), 7, time() );

	// Dos pasadas de reparto: la segunda corre completa entre la lectura y los reclamos de la primera.
	$g = ops07_inbound( 'whatsapp', 'cliente-g' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE WHERE id='{$g}'" );
	$second  = ops07_assigner( $db_other, $crypto, $people, null, $notices );
	$result_b = null;
	$first   = ops07_assigner(
		$db,
		$crypto,
		$people,
		static function () use ( $second, &$result_b ): void {
			$result_b = $second->distribute( 1 );
		},
		$notices
	);
	$result_a = $first->distribute( 1 );
	ops07_check( 1 === count( $result_b['assigned'] ) && array() === $result_a['assigned'], 'dos pasadas: una sola asignación' );
	ops07_check( in_array( (int) ops07_thread_row( $g )['owner_id'], array( 5, 6 ), true ) && 1 === ops07_count( 'threads', "id='{$g}' AND state='human'" ), 'el chat tiene un solo dueño' );

	// Alertas simultáneas de una espera larga: un solo aviso.
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE WHERE id='{$g}'" );
	// Una pasada que perdió el reclamo contra otra puede haber registrado ya la alerta de este chat (regla de AutoAssign): se limpia para medir esta carrera.
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_team_alerts`" );
	$shared->save_settings( 1, false, 60, 7, time() );
	$notices = array();
	$second  = ops07_assigner( $db_other, $crypto, $people, null, $notices );
	$first   = ops07_assigner(
		$db,
		$crypto,
		$people,
		static function () use ( $second ): void {
			$second->distribute( 1 );
			$second->distribute( 1 );
		},
		$notices
	);
	$first->distribute( 1 );
	ops07_check( 1 === count( $notices ), 'dos pasadas, un solo aviso de supervisión: ' . count( $notices ) );

	// Toma manual entre la lectura y el reclamo.
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) WHERE id='{$g}'" );
	$shared->save_settings( 1, true, 900, 7, time() );
	$notices = array();
	$manual_work = new UnitOfWork( $db_other );
	$manual      = new ChatStore( $db_other, $manual_work, $crypto, new AuditStore( $db_other, $manual_work ) );
	$first   = ops07_assigner(
		$db,
		$crypto,
		$people,
		static function () use ( $manual, $manual_work, $g ): void {
			$manual_work->run_or_join(
				static function () use ( $manual, $g ): bool {
					$thread = $manual->get( $g, 1 );
					$manual->save( $thread->take( 6 ), $thread->version, 6 );
					return true;
				}
			);
		},
		$notices
	);
	$result = $first->distribute( 1 );
	ops07_check( array() === $result['assigned'] && 6 === (int) ops07_thread_row( $g )['owner_id'], 'la toma manual entre la lectura y el reclamo no se pisa' );

	// ---------------------------------------------------------- Revisión de OPS07: puntos corregidos
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL, resolved_at=UTC_TIMESTAMP(6) - INTERVAL 1 HOUR WHERE state IN ('waiting','human')" );
	$shared->save_settings( 1, false, 60, 7, time() );
	$delivered = static function () use ( &$pushes ): int {
		return count( $pushes ) + count( ops07_mails( 'Chat en espera' ) );
	};
	$supervision = static function () use ( &$pushes ): int {
		return count( array_filter( $pushes, static fn( array $p ): bool => str_contains( $p[0], 'sara-1' ) ) );
	};

	// 1. Cada episodio de espera avisa: resolver, nuevo mensaje a los 30 minutos y nuevo aviso (y nueva alerta de supervisión).
	$h = ops07_inbound( 'whatsapp', 'cliente-h' );
	$first_notice = $delivered();
	ops07_check( 'waiting' === ops07_thread_row( $h )['state'] && $first_notice > 0, 'el primer episodio avisa' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET waiting_since = UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE WHERE id='{$h}'" );
	$sara_before = $supervision();
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( $supervision() === $sara_before + 1, 'la alerta del primer episodio llega a supervisión' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL, resolved_at=UTC_TIMESTAMP(6) - INTERVAL 30 MINUTE WHERE id='{$h}'" );
	$before_again = $delivered();
	$again = ops07_inbound( 'whatsapp', 'cliente-h' );
	ops07_check( $again === $h && 'waiting' === ops07_thread_row( $h )['state'], 'el chat resuelto vuelve a esperar con otro mensaje' );
	ops07_check( $delivered() > $before_again, 'el segundo episodio, 30 minutos después, avisa otra vez' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET waiting_since = UTC_TIMESTAMP(6) - INTERVAL 11 MINUTE WHERE id='{$h}'" );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( $supervision() === $sara_before + 2, 'la alerta del segundo episodio también llega a supervisión' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL, resolved_at=UTC_TIMESTAMP(6) WHERE id='{$h}'" );

	// 6. Un chat de Instagram con espera larga también llega a supervisión.
	$ig = ops07_inbound( 'instagram', 'cliente-ig-largo' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET waiting_since = UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE WHERE id='{$ig}'" );
	$sara_before = $supervision();
	ops07_do( 'bsc_chat_watchdog' );
	ops07_check( $supervision() === $sara_before + 1, 'la alerta de una espera larga de Instagram llega a supervisión' );

	// 2. Solo se suscribe a los servicios de push permitidos (la misma regla de WebPush).
	foreach ( array( 'https://169.254.169.254/latest', 'https://127.0.0.1:8080/x', 'https://evil.example/push/1', 'https://fcm.googleapis.com:8443/x' ) as $bad ) {
		ops07_error( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => $bad, 'p256dh' => 'k', 'auth' => 'a' ), array(), array(), 8 ), 'invalid_request' );
	}
	ops07_ok( ops07_call( 'POST', '/notify/subscriptions', array( 'endpoint' => 'https://fcm.googleapis.com/fcm/send/leo-1', 'p256dh' => 'k', 'auth' => 'a' ), array(), array(), 8 ) );
	ops07_check( 1 === ops07_count( 'notify_subs', 'user_id=8' ), 'solo el endpoint válido quedó guardado' );

	// 3. La espera más antigua no depende de la zona horaria de la sesión.
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL, resolved_at=UTC_TIMESTAMP(6) WHERE state='waiting'" );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE, resolved_at=NULL WHERE id='{$g}'" );
	foreach ( array( "'-05:00'", "'+09:00'", "'SYSTEM'" ) as $zone ) {
		$connection->query( "SET time_zone={$zone}" );
		$oldest = ops07_ok( ops07_call( 'GET', '/control' ) )['attention']['oldest_seconds'];
		ops07_check( is_int( $oldest ) && $oldest >= 599 && $oldest <= 640, 'la espera más antigua (≈600 s) con la zona ' . $zone . ': ' . var_export( $oldest, true ) );
	}

	// 4. Liberar solo borra el reclamo propio: A caduca, B reclama y A libera tarde.
	$claim_a = new NotifyStore( $db );
	$claim_b = new NotifyStore( $db_other );
	$t0      = time();
	ops07_check( true === $claim_a->claim( 'adm12:tarde-1', 100, $t0 ), 'A reclama' );
	ops07_check( true === $claim_b->claim( 'adm12:tarde-1', 100, $t0 + 101 ), 'caducado, B reclama' );
	$claim_a->release( 'adm12:tarde-1' );
	ops07_check( true === $claim_b->holds( 'adm12:tarde-1', $t0 + 102 ), 'la liberación tardía de A no borra el reclamo de B' );
	$claim_b->release( 'adm12:tarde-1' );
	ops07_check( false === $claim_b->holds( 'adm12:tarde-1', $t0 + 102 ), 'B libera el suyo' );

	// 5. Etiquetas: dos altas concurrentes no se pisan y no superan el máximo.
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags`" );
	$tools_a = new InboxToolsStore( $db );
	$tools_b = new InboxToolsStore( $db_other );
	// Como en Module: la escritura de etiquetas corre dentro de la unidad de trabajo (se une a la del guardia).
	$work_a  = new UnitOfWork( $db );
	$work_b  = new UnitOfWork( $db_other );
	$tag_put = static function ( InboxToolsStore $store, UnitOfWork $work, string $thread, array $list ): void {
		$work->run_or_join(
			static function () use ( $store, $thread, $list ): bool {
				$store->put_thread_tags( $thread, 1, $list, time() );
				return true;
			}
		);
	};
	$tools_a->thread_tags( $g, 1 );
	$tools_b->thread_tags( $g, 1 );
	$tag_put( $tools_a, $work_a, $g, array( array( 'tag' => 'uno', 'label' => 'Uno' ) ) );
	$tag_put( $tools_b, $work_b, $g, array( array( 'tag' => 'dos', 'label' => 'Dos' ) ) );
	ops07_check( 2 === ops07_count( 'thread_tags', "thread_id='{$g}'" ), 'dos altas concurrentes conservan las dos etiquetas' );
	$full = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$full[] = array( 'tag' => 'rel' . chr( 97 + $i ), 'label' => 'Rel ' . $i );
	}
	$tools_a->thread_tags( $g, 1 );
	$tag_put( $tools_a, $work_a, $g, array_merge( $tools_a->thread_tags( $g, 1 ), $full ) );
	ops07_check( 8 === ops07_count( 'thread_tags', "thread_id='{$g}'" ), 'ocho etiquetas, el máximo' );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags` WHERE tag='rela'" );
	$base_a = $tools_a->thread_tags( $g, 1 );
	$base_b = $tools_b->thread_tags( $g, 1 );
	$tag_put( $tools_a, $work_a, $g, array_merge( $base_a, array( array( 'tag' => 'nueva-a', 'label' => 'Nueva A' ) ) ) );
	$rejected = '';
	try {
		$tag_put( $tools_b, $work_b, $g, array_merge( $base_b, array( array( 'tag' => 'nueva-b', 'label' => 'Nueva B' ) ) ) );
	} catch ( OperationRejected $error ) {
		$rejected = $error->reason;
	}
	ops07_check( 'limit_reached' === $rejected && 8 === ops07_count( 'thread_tags', "thread_id='{$g}'" ), 'dos altas concurrentes no superan el máximo' );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags`" );

	// 6a. El tope de dispositivos es atómico: seis procesos a la vez con ocho ya guardados dejan exactamente diez.
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_notify_subs` WHERE user_id=9" );
	for ( $i = 0; $i < 8; $i++ ) {
		( new NotifyStore( $db, new Encryption( 'v1', array( 'v1' => str_repeat( 'k', 32 ) ), str_repeat( 'h', 32 ) ) ) )->subscribe( 9, 'https://fcm.googleapis.com/fcm/send/pre' . $i, 'k', 'a', time() );
	}
	$start = microtime( true ) + 1.0;
	$procs = array();
	$pipes = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$procs[] = proc_open( array( PHP_BINARY, __FILE__, '--child', 'subscribe', $prefix, '9', (string) $i, (string) $start ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
	}
	$accepted = 0;
	foreach ( $procs as $i => $proc ) {
		$accepted += substr_count( (string) stream_get_contents( $pipes[ $i ][1] ), 'sub=1' );
		proc_close( $proc );
	}
	ops07_check( 2 === $accepted && 10 === ops07_count( 'notify_subs', 'user_id=9' ), 'seis suscripciones a la vez: caben dos y quedan diez: ' . $accepted . '/' . ops07_count( 'notify_subs', 'user_id=9' ) );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_notify_subs` WHERE user_id=9" );

	// Ronda 3. Etiquetas por la ruta real: un alta rechazada no deja el recibo de idempotencia a medias.
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags`" );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='human', owner_id=5, waiting_since=NULL WHERE id='{$g}'" );
	for ( $i = 0; $i < 7; $i++ ) {
		$connection->query( "INSERT INTO `{$prefix}bsc_chat_thread_tags` (thread_id,tag,label,team_id,created_at) VALUES ('{$g}','r{$i}','R{$i}',1,1)" );
	}
	$retry_key = wp_generate_uuid4();
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		// Entre la lectura de Tags y la escritura, otra persona llena el último lugar.
		$db->after_tag_read = static function () use ( $other, $prefix, $g ): void {
			$other->query( "INSERT IGNORE INTO `{$prefix}bsc_chat_thread_tags` (thread_id,tag,label,team_id,created_at) VALUES ('{$g}','ocupado','Ocupado',1,1)" );
		};
		ops07_error( ops07_call( 'POST', '/threads/{thread_id}/tags', array( 'action' => 'add', 'tag' => 'nueva' ), array(), array( 'thread_id' => $g ), 5, 'valid', $retry_key ), 'conflict' );
		$db->after_tag_read = null;
		ops07_check( 0 === ops07_count( 'events', "kind='http_command' AND state='pending'" ), 'el rechazo no deja el recibo en pending (intento ' . $attempt . ')' );
		$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags` WHERE tag='ocupado'" );
	}
	ops07_check( 7 === ops07_count( 'thread_tags', "thread_id='{$g}'" ), 'ninguna etiqueta de más tras los rechazos' );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags`" );

	// La marca del revisor: dentro de una transacción exterior, escribir etiquetas y volver atrás no confirma la exterior.
	$connection->query( "CREATE TABLE IF NOT EXISTS `{$prefix}ops07_marca` (n INT NOT NULL)" );
	$connection->query( "DELETE FROM `{$prefix}ops07_marca`" );
	$tools_m  = new InboxToolsStore( $db );
	$rejected = '';
	foreach ( array( 'alta', 'tope' ) as $case ) {
		if ( 'tope' === $case ) {
			for ( $i = 0; $i < 8; $i++ ) {
				$connection->query( "INSERT IGNORE INTO `{$prefix}bsc_chat_thread_tags` (thread_id,tag,label,team_id,created_at) VALUES ('{$g}','t{$i}','T{$i}',1,1)" );
			}
		}
		$connection->query( 'START TRANSACTION' );
		$connection->query( "INSERT INTO `{$prefix}ops07_marca` VALUES (1)" );
		$current = $tools_m->thread_tags( $g, 1 );
		try {
			$tools_m->put_thread_tags( $g, 1, array_merge( $current, array( array( 'tag' => 'zeta', 'label' => 'Zeta' ) ) ), time() );
		} catch ( OperationRejected $error ) {
			$rejected = $error->reason;
		}
		$connection->query( 'ROLLBACK' );
		ops07_check( 0 === (int) $connection->query( "SELECT COUNT(*) FROM `{$prefix}ops07_marca`" )->fetch_row()[0], 'la transacción exterior sigue abierta y se revierte (' . $case . ')' );
		ops07_check( 'tope' !== $case || 'limit_reached' === $rejected, 'con el tope, la escritura se rechaza' );
	}
	$connection->query( "DROP TABLE `{$prefix}ops07_marca`" );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_thread_tags`" );

	// Ronda 3. El bloqueo de suscripciones lleva hash con la base incluida y cabe en 64 caracteres; nombres distintos por sitio.
	$lock_a = NotifyStore::lock_name( str_repeat( 'p', 46 ) . '_bsc_chat_', 'sitio_a', 12345 );
	$lock_b = NotifyStore::lock_name( str_repeat( 'p', 46 ) . '_bsc_chat_', 'sitio_b', 12345 );
	ops07_check( strlen( $lock_a ) <= 64 && $lock_a !== $lock_b && $lock_a !== NotifyStore::lock_name( str_repeat( 'p', 46 ) . '_bsc_chat_', 'sitio_a', 12346 ), 'nombre de bloqueo acotado, por base y por persona' );

	// Ronda 3. Los reclamos recordados para liberar no crecen sin límite.
	$long = new NotifyStore( $db );
	for ( $i = 0; $i < 300; $i++ ) {
		$long->claim( 'adm12:largo-' . $i, 60, time() );
	}
	$held = new ReflectionProperty( NotifyStore::class, 'held' );
	$held->setAccessible( true );
	ops07_check( count( $held->getValue( $long ) ) <= 64, 'los reclamos recordados están acotados: ' . count( $held->getValue( $long ) ) );
	$connection->query( "DELETE FROM `{$prefix}bsc_chat_notify_claims`" );

	// 6b. La lista de la bandeja usa el reloj del módulo para los pospuestos.
	$tools = new InboxToolsStore( $db );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='human', owner_id=5, waiting_since=NULL WHERE id='{$g}'" );
	$tools->snooze( $g, 1, time() + 7200, 5, time() );
	$reader = new ReflectionMethod( Module::class, 'reader' );
	$reader->setAccessible( true );
	$ids = static fn(): array => array_map( static fn( array $row ): string => $row['thread']->id, $reader->invoke( null, 7 )->threads( 1, 7 ) );
	ops07_check( ! in_array( $g, $ids(), true ), 'con el reloj real el pospuesto no aparece' );
	Module::override( 'clock', new BSC\Chat\Tests\Fakes\FixedClock( new DateTimeImmutable( '2031-03-10 13:00:00', new DateTimeZone( 'UTC' ) ) ) );
	ops07_check( in_array( $g, $ids(), true ), 'con el reloj del módulo en el futuro el pospuesto ya volvió' );
	Module::override( 'clock', null );

	// 6d. Los pospuestos al frente de la cola no impiden repartir las esperas reales.
	$tools->release( $g, 1, 'manual', time(), null );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 2 HOUR WHERE id='{$g}'" );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 1 HOUR WHERE id='{$h}'" );
	$queue = $tools->waiting( 1, 1, time() );
	ops07_check( 1 === count( $queue ) && $queue[0]['id'] === $g, 'sin pospuestos la más antigua va primero' );
	$tools->snooze( $g, 1, time() + 7200, 5, time() );
	$queue = $tools->waiting( 1, 1, time() );
	ops07_check( 1 === count( $queue ) && $queue[0]['id'] === $h, 'con la más antigua pospuesta, la cola con límite 1 trae la siguiente real' );
	$tools->release( $g, 1, 'manual', time(), null );
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='resolved', owner_id=NULL, waiting_since=NULL, resolved_at=UTC_TIMESTAMP(6) WHERE state IN ('waiting','human')" );
	$shared->save_settings( 1, true, 900, 7, time() );

	// ---------------------------------------------------------- Apagar: sin superficie, trabajos ni avisos, y sin borrar datos
	$kept = array( ops07_count( 'threads' ), ops07_count( 'messages' ), ops07_count( 'events' ), ops07_count( 'team_shifts' ), ops07_count( 'notify_subs' ), ops07_count( 'snoozes' ) );
	putenv( 'BSC_CHAT_ENABLED=0' );
	ops07_do( 'after_setup_theme' );
	ops07_check( 'off' === Module::mode(), 'módulo apagado' );
	$GLOBALS['routes'] = array();
	$GLOBALS['queue']  = array();
	$push_calls        = count( $pushes );
	$mail_calls        = count( $GLOBALS['mails'] );
	$GLOBALS['user']   = 7;
	$connection->query( "UPDATE `{$prefix}bsc_chat_threads` SET state='waiting', reason='customer_requested', owner_id=NULL, waiting_since=UTC_TIMESTAMP(6) - INTERVAL 1 HOUR WHERE id='{$g}'" );
	ops07_do( 'rest_api_init' );
	ops07_do( 'bsc_chat_watchdog' );
	ops07_do( 'bsc_chat_job', wp_generate_uuid4() );
	ops07_do( 'shutdown' );
	ops07_check( array() === $GLOBALS['routes'], 'apagado: ninguna ruta, tampoco las nuevas' );
	ops07_check( null === ops07_thread_row( $g )['owner_id'] && 'waiting' === ops07_thread_row( $g )['state'], 'apagado: el reparto no corre' );
	ops07_check( $push_calls === count( $pushes ) && $mail_calls === count( $GLOBALS['mails'] ) && array() === $GLOBALS['queue'], 'apagado: ni avisos ni trabajos' );
	ops07_check( $kept === array( ops07_count( 'threads' ), ops07_count( 'messages' ), ops07_count( 'events' ), ops07_count( 'team_shifts' ), ops07_count( 'notify_subs' ), ops07_count( 'snoozes' ) ), 'apagar no borra datos' );
	ops07_check( $tables === (int) $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc_chat_%'" )->fetch_row()[0], 'las tablas siguen' );
	// Reactivar vuelve a conectar sin duplicar ganchos.
	putenv( 'BSC_CHAT_ENABLED=1' );
	ops07_do( 'after_setup_theme' );
	ops07_do( 'rest_api_init' );
	$names = array_keys( $GLOBALS['hooks'] );
	sort( $names );
	ops07_check( $known === $names && isset( $GLOBALS['routes']['GET /control'] ), 'reactivar: las rutas vuelven y no hay ganchos nuevos' );
	echo "OPS07 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'OPS07 FALLÓ: ' . $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	// Sin residuos: solo se borran las tablas de este prefijo.
	if ( isset( $connection ) && $connection instanceof mysqli && isset( $prefix ) && 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
}
exit( $exit );
