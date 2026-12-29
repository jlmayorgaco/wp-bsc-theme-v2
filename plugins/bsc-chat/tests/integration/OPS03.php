<?php
/**
 * Arranque supervisado del módulo sobre MySQL desechable y transporte simulado.
 *
 * Recorre el camino completo por los ganchos reales de Module: evento sintético, hilo,
 * sugerencia, traspaso, respuesta de la asesora y entrega a un transporte falso.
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
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Module;
use BSC\Chat\Ports\ChannelAdapter;

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']     = array();
$GLOBALS['routes']    = array();
$GLOBALS['queue']     = array();
$GLOBALS['scheduled'] = array();
$GLOBALS['as_pending'] = array();
$GLOBALS['as_calls'] = array();
$GLOBALS['unscheduled'] = array();
$GLOBALS['options'] = array();
$GLOBALS['menu']      = array();
$GLOBALS['styles']    = array();
$GLOBALS['scripts']   = array();
$GLOBALS['user']      = 7;
$GLOBALS['caps']      = array(
	7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ),
	8 => array( 'bsc_chat_read' ),
	9 => array(),
);

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function ops03_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
function ops03_hook_count(): int {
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
	return array( (object) array( 'ID' => 7, 'display_name' => 'Ana' ) );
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
	$GLOBALS['as_calls'][]         = $args[0];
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
final class Ops03Db {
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
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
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
class_alias( Ops03Db::class, 'wpdb' );

function ops03_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'OPS03: ' . $message . ' [' . ops03_jobs() . ']' );
	}
}
function ops03_jobs(): string {
	$db = $GLOBALS['wpdb'] ?? null;
	if ( ! $db instanceof Ops03Db ) {
		return '';
	}
	$rows = $db->get_results( "SELECT kind,state,COALESCE(last_reason,'') AS last_reason,COUNT(*) AS n FROM `{$db->prefix}bsc_chat_jobs` GROUP BY kind,state,last_reason" );
	return implode( ';', array_map( static fn( array $r ): string => $r['kind'] . ':' . $r['state'] . ':' . $r['last_reason'] . 'x' . $r['n'], $rows ) );
}
function ops03_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
/** Vacía la cola con el gancho real. Si el reloj de la base va por detrás, el barrido periódico reintenta. */
function ops03_drain(): void {
	for ( $round = 0; $round < 10; $round++ ) {
		$guard = 0;
		while ( $GLOBALS['queue'] && $guard++ < 200 ) {
			$id = array_shift( $GLOBALS['queue'] );
			unset( $GLOBALS['as_pending'][ 'bsc_chat_job|' . $id . '|bsc-chat' ] );
			ops03_do( 'bsc_chat_job', $id );
		}
		if ( 0 === ops03_count( 'jobs', "state='pending' AND kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','assistant.turn','message.send')" ) ) {
			return;
		}
		usleep( 300000 );
		ops03_do( 'bsc_chat_watchdog' );
	}
}
/** Llama a la ruta registrada y devuelve la respuesta o el error de WordPress. */
function ops03_call( string $method, string $path, array $body = array(), array $query = array(), ?string $thread = null, int $user = 7, string $nonce = 'valid', ?string $key = null ): WP_REST_Response|WP_Error {
	$GLOBALS['user'] = $user;
	$pattern         = str_replace( '{thread_id}', '(?P<thread_id>[0-9a-fA-F-]{36})', $path );
	$binding         = $GLOBALS['routes'][ $method . ' ' . $pattern ] ?? null;
	ops03_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$params  = null === $thread ? array() : array( 'thread_id' => $thread );
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . str_replace( '{thread_id}', $thread ?? '', $path ), $params, $body, $query, $nonce, $key ?? wp_generate_uuid4() );
	$allowed = $binding['permission_callback']( $request );
	return true === $allowed ? $binding['callback']( $request ) : $allowed;
}
function ops03_ok( WP_REST_Response|WP_Error $response, int $status = 200 ): array {
	ops03_check( $response instanceof WP_REST_Response && $status === $response->status, 'respuesta esperada ' . $status . ' y llegó ' . ( $response instanceof WP_Error ? $response->code : (string) $response->status ) );
	return is_array( $response->data ) ? $response->data : array();
}
function ops03_error( WP_REST_Response|WP_Error $response, string $code ): void {
	ops03_check( $response instanceof WP_Error && 'bsc_chat_' . $code === $response->code, 'error esperado ' . $code . ' y llegó ' . ( $response instanceof WP_Error ? $response->code : 'éxito' ) );
}
function ops03_event( string $account, string $event_id, string $text = 'Hola', string $sender = 'cliente-1' ): ChannelEvent {
	return new ChannelEvent( new InboundEvent( 'whatsapp', $account, $sender, $event_id, 'm-' . $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
}

// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "OPS03 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$empty  = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit   = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
	putenv( $variable );
}
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );

try {
	ops03_check( $name === $connection->query( 'SELECT DATABASE()' )->fetch_row()[0], 'base inesperada' );
	ops03_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db = new Ops03Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;

	// ---------------------------------------------------------- Instalación explícita y arranque
	$entry = dirname( __DIR__, 2 ) . '/index.php';
	require $entry;
	// Solo el cargador de bootstrap.php resuelve las clases del módulo: ningún cargador de la prueba lo ayuda.
	ops03_check( ! class_exists( 'BSC\\Chat\\Domain\\Sales\\Money', false ), 'la clase aún no está cargada' );
	ops03_check( class_exists( 'BSC\\Chat\\Domain\\Sales\\Money' ), 'el cargador real resuelve una clase del módulo' );
	ops03_check( ! class_exists( 'BSC\\Chat\\..\\Module' ) && ! class_exists( 'BSC\\ChatX\\Module' ), 'el cargador rechaza nombres ajenos' );
	if ( true ) {
/** Transporte que solo anota lo que recibe. */
	final class Ops03Transport implements ChannelAdapter {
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
	ops03_check( 'off' === Module::mode(), 'el módulo no debe arrancar solo' );
	ops03_check( 1 === ops03_hook_count(), 'antes del arranque solo existe el gancho del tema' );
	Module::install();
	ops03_check( ( new BSC\Chat\Infrastructure\Db\Schema( $db ) )->ready(), 'esquema listo tras instalar' );
	$tables = (int) $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc_chat_%'" )->fetch_row()[0];

	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	ops03_do( 'after_setup_theme' );
	ops03_check( 'simulation' === Module::mode(), 'modo simulación' );
	foreach ( array( 'rest_api_init', 'action_scheduler_init', 'bsc_chat_job', 'bsc_chat_watchdog', 'shutdown', 'admin_menu', 'admin_enqueue_scripts' ) as $hook ) {
		ops03_check( 1 === count( $GLOBALS['hooks'][ $hook ] ?? array() ), 'gancho único ' . $hook );
	}

	// Recarga: ni el registro del tema ni el arranque duplican ganchos.
	$before = ops03_hook_count();
	Module::register();
	ops03_do( 'after_setup_theme' );
	ops03_check( $before === ops03_hook_count(), 'recarga sin doble registro' );
	ops03_do( 'action_scheduler_init' );
	ops03_do( 'action_scheduler_init' );
	ops03_check( array( 'bsc_chat_watchdog' => 60 ) === $GLOBALS['scheduled'], 'barrido programado una sola vez' );

	ops03_do( 'rest_api_init' );
	// 40 de los tickets anteriores, 8 de conocimiento (IA13), 3 de autonomía (ADM02) y 6 de guías (ADM18) conectadas por ADM19,
	// 4 de claves de proveedores (ADM20: estado, guardar, borrar y generar la clave de cifrado) y 12 de OPS04: campo de pruebas (3), activación de canales (1), auditoría (1), acciones adicionales (3) y seguimientos (4).
	ops03_check( isset( $GLOBALS['routes']['POST /connection-check/verify'] ), 'comprobación explícita de acceso' );
	ops03_check( 99 === count( $GLOBALS['routes'] ), 'rutas conectadas: ' . count( $GLOBALS['routes'] ) );
	foreach ( array_keys( $GLOBALS['routes'] ) as $route ) {
		ops03_check( ! str_contains( $route, 'webhooks' ), 'ningún webhook público al arrancar' );
	}
	$GLOBALS['user'] = 7;
	ops03_do( 'admin_menu' );
	// APP05: las pantallas PHP de la bandeja y el asistente se retiraron; la única entrada es la aplicación.
	ops03_check( array( 'bsc-chat' ) === array_keys( $GLOBALS['menu'] ), 'menú de la asesora: solo la aplicación' );
	$GLOBALS['screen'] = 'hook_bsc-chat';
	ops03_do( 'admin_enqueue_scripts' );
	ops03_check( isset( $GLOBALS['scripts']['bsc-chat-spa'] ), 'recursos solo en la aplicación' );
	$GLOBALS['scripts'] = array();
	$GLOBALS['screen']  = 'dashboard';
	ops03_do( 'admin_enqueue_scripts' );
	ops03_check( array() === $GLOBALS['scripts'], 'ningún recurso fuera de la aplicación' );

	$transport = new Ops03Transport();
	Module::override( 'transport', $transport );
	Module::override( 'catalog', array( 'messages/es_CO/greeting.md' => array( 'text' => '¡Hola! Soy el asistente de BSC. ¿Qué buscas hoy?' ) ) );
	$account = 'bsc-simulacion-wa';

	// ---------------------------------------------------------- Caso adverso previo: cuenta ajena
	try {
		Module::receive( array( ops03_event( 'cuenta-ajena', 'evt-ajeno' ) ) );
		throw new RuntimeException( 'cuenta ajena aceptada' );
	} catch ( InvalidArgumentException $error ) {
		ops03_check( 'unknown_account' === $error->getMessage() && 0 === ops03_count( 'events' ), 'cuenta ajena sin escrituras' );
	}

	// ---------------------------------------------------------- Evento → hilo → sugerencia → traspaso
	// Trabajos de otro consumidor (seguimiento) vencidos y más numerosos que el lote: no deben ocupar el barrido ni encolarse.
	for ( $i = 0; $i < 101; $i++ ) {
		$connection->query( "INSERT INTO `{$prefix}bsc_chat_jobs` (id,dedupe_key,kind,ref_id,state,due_at,created_at) VALUES ('" . wp_generate_uuid4() . "',UNHEX(SHA2('f{$i}',256)),'followup','" . wp_generate_uuid4() . "','pending',UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE,UTC_TIMESTAMP(6))" );
	}
	$first = ops03_event( $account, 'evt-1' );
	Module::receive( array( $first ) );
	Module::receive( array( $first ) );
	ops03_check( 1 === count( $GLOBALS['queue'] ), 'solo el trabajo propio se encola, no los 101 de seguimiento' );
	ops03_do( 'bsc_chat_watchdog' );
	ops03_do( 'bsc_chat_watchdog' );
	ops03_check( 1 === count( $GLOBALS['as_calls'] ), 'un pendiente ya encolado no se reencola en cada barrido' );
	ops03_drain();
	ops03_check( 101 === ops03_count( 'jobs', "kind='followup' AND state='pending'" ), 'los trabajos ajenos siguen intactos' );
	ops03_check( 1 === ops03_count( 'threads' ) && 1 === ops03_count( 'events', "kind='message.text'" ), 'un hilo y un evento aunque llegue repetido' );
	$thread = (string) $db->get_var( "SELECT id FROM `{$prefix}bsc_chat_threads`" );
	ops03_check( 'waiting' === $db->get_var( "SELECT state FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" ), 'traspaso a la asesora' );
	$rows = $db->get_results( "SELECT author,kind,delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id='{$thread}' ORDER BY sequence_no" );
	ops03_check( array( 'customer', 'system' ) === array_column( $rows, 'author' ) && 'internal' === $rows[1]['delivery'], 'la sugerencia queda interna: ' . json_encode( $rows ) );
	ops03_check( array() === $transport->sent, 'el bot no escribe al cliente en supervisión' );

	// ---------------------------------------------------------- Adversos de acceso
	ops03_error( ops03_call( 'GET', '/threads', array(), array(), null, 7, '' ), 'unauthenticated' );
	ops03_error( ops03_call( 'GET', '/threads', array(), array(), null, 9 ), 'forbidden' );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	ops03_error( ops03_call( 'POST', '/threads/{thread_id}/take', array( 'version' => $version ), array(), $thread, 8 ), 'forbidden' );
	ops03_check( count( ops03_ok( ops03_call( 'GET', '/threads', array(), array( 'limit' => '10' ) ) )['items'] ) === 1, 'la asesora ve el hilo' );

	// ---------------------------------------------------------- Respuesta de la asesora
	ops03_ok( ops03_call( 'POST', '/threads/{thread_id}/take', array( 'version' => $version ), array(), $thread ) );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	// Salidas pausadas al instalar: la respuesta se guarda pero no sale.
	ops03_ok( ops03_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Primera respuesta' ), array(), $thread ), 202 );
	ops03_drain();
	ops03_check( array() === $transport->sent, 'con salidas pausadas no hay transporte' );
	ops03_check( 1 === ops03_count( 'messages', "author='agent' AND delivery='cancelled'" ), 'la respuesta pausada queda cancelada' );
	$health = ops03_ok( ops03_call( 'GET', '/health' ) );
	ops03_check( true === $health['outbound_paused'], 'salidas pausadas por defecto' );
	ops03_ok( ops03_call( 'POST', '/pause', array( 'version' => 1, 'channel' => 'whatsapp', 'paused' => false ) ) );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	ops03_ok( ops03_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Hola, soy Ana de BSC.' ), array(), $thread ), 202 );
	ops03_drain();
	ops03_check( array( array( $account, 'cliente-1', 'Hola, soy Ana de BSC.' ) ) === $transport->sent, 'la respuesta llega al transporte falso exactamente una vez' );
	ops03_check( 1 === ops03_count( 'messages', "author='agent' AND delivery='accepted'" ), 'entrega registrada' );
	ops03_drain();
	ops03_check( 1 === count( $transport->sent ), 'repetir la cola no reenvía' );

	// ---------------------------------------------------------- Proveedor real: ningún transporte
	$before_threads = ops03_count( 'threads' );
	putenv( 'BSC_CHAT_SIMULATE=0' );
	putenv( 'BSC_CHAT_SUPERVISE=1' );
	putenv( 'BSC_CHAT_WHATSAPP_ACCOUNT=cuenta-real-1' );
	ops03_do( 'after_setup_theme' );
	ops03_check( 'supervised' === Module::mode(), 'modo supervisado' );
	try {
		Module::override( 'transport', $transport );
		throw new RuntimeException( 'sustitución permitida fuera de simulación' );
	} catch ( LogicException $error ) {
		ops03_check( 'override_not_allowed' === $error->getMessage(), 'sustituir solo en simulación' );
	}
	$GLOBALS['routes'] = array();
	ops03_do( 'rest_api_init' );
	ops03_check( isset( $GLOBALS['routes']['POST /connection-check/verify'] ), 'comprobación explícita de acceso' );
	ops03_check( 99 === count( $GLOBALS['routes'] ), 'rutas en supervisado' );
	Module::receive( array( ops03_event( 'cuenta-real-1', 'evt-real', 'Hola', 'cliente-2' ) ) );
	ops03_drain();
	ops03_check( $before_threads + 1 === ops03_count( 'threads' ), 'el canal real crea su hilo' );
	$real = (string) $db->get_var( "SELECT t.id FROM `{$prefix}bsc_chat_threads` t JOIN `{$prefix}bsc_chat_identities` i ON i.id=t.identity_id WHERE i.channel='whatsapp' AND t.id<>'{$thread}'" );
	// Con el catálogo real pero sin proveedor de IA el asistente no inventa texto: deriva sin sugerencia (solo queda un evento interno).
	ops03_check( 1 === ops03_count( 'messages', "thread_id='{$real}' AND author='customer'" ) && 0 === ops03_count( 'messages', "thread_id='{$real}' AND author IN ('bot','agent')" ), 'sin modelo real el asistente no inventa texto: deriva sin sugerencia' );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$real}'" );
	ops03_ok( ops03_call( 'POST', '/threads/{thread_id}/take', array( 'version' => $version ), array(), $real ) );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$real}'" );
	ops03_ok( ops03_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Respuesta real' ), array(), $real ), 202 );
	ops03_drain();
	ops03_check( 1 === count( $transport->sent ) && 1 === ops03_count( 'messages', "thread_id='{$real}' AND author='agent' AND delivery='cancelled'" ), 'sin transporte real la salida se cancela' );
	$status = ops03_ok( ops03_call( 'GET', '/channels' ) );
	ops03_check( false === ( $status['items'][0]['connected'] ?? null ), 'el canal real figura desconectado' );

	// ---------------------------------------------------------- Apagar: sin superficie y sin borrar datos
	$kept = array( ops03_count( 'threads' ), ops03_count( 'messages' ), ops03_count( 'events' ), ops03_count( 'jobs' ) );
	putenv( 'BSC_CHAT_ENABLED=0' );
	ops03_do( 'after_setup_theme' );
	ops03_check( 'off' === Module::mode(), 'módulo apagado' );
	$GLOBALS['scheduled'] = array( 'bsc_chat_watchdog' => 60 );
	$GLOBALS['routes'] = array();
	$GLOBALS['menu']   = array();
	$GLOBALS['styles'] = array();
	$GLOBALS['scripts'] = array();
	$GLOBALS['queue']  = array();
	$GLOBALS['screen'] = 'hook_bsc-chat';
	ops03_do( 'rest_api_init' );
	ops03_do( 'admin_menu' );
	ops03_do( 'admin_enqueue_scripts' );
	ops03_do( 'bsc_chat_job', wp_generate_uuid4() );
	ops03_do( 'bsc_chat_watchdog' );
	ops03_do( 'shutdown' );
	ops03_check( array() === $GLOBALS['routes'] && array() === $GLOBALS['menu'] && array() === $GLOBALS['scripts'] && array() === $GLOBALS['styles'] && array() === $GLOBALS['queue'], 'apagado: sin rutas, menú, recursos ni trabajos' );
	// Action Scheduler: al apagar se retira, una sola vez, lo que dejó el módulo. Los datos del chat no se tocan.
	ops03_do( 'action_scheduler_init' );
	ops03_do( 'action_scheduler_init' );
	ops03_check( array( 'bsc-chat' ) === $GLOBALS['unscheduled'] && array() === $GLOBALS['scheduled'] && '1' === ( $GLOBALS['options']['bsc_chat_retired'] ?? null ), 'apagado retira la cola una sola vez' );
	try {
		Module::receive( array( ops03_event( 'cuenta-real-1', 'evt-apagado' ) ) );
		throw new RuntimeException( 'recepción con el módulo apagado' );
	} catch ( RuntimeException $error ) {
		ops03_check( 'module_off' === $error->getMessage(), 'apagado rechaza la recepción' );
	}
	ops03_check( $kept === array( ops03_count( 'threads' ), ops03_count( 'messages' ), ops03_count( 'events' ), ops03_count( 'jobs' ) ), 'apagar no borra datos' );
	ops03_check( $tables === (int) $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE '{$prefix}bsc_chat_%'" )->fetch_row()[0], 'las tablas siguen' );

	// ---------------------------------------------------------- Dependencias ausentes: contenido, sin excepciones
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	ops03_do( 'after_setup_theme' );
	ops03_do( 'action_scheduler_init' );
	ops03_check( ! isset( $GLOBALS['options']['bsc_chat_retired'] ) && isset( $GLOBALS['scheduled']['bsc_chat_watchdog'] ), 'reactivar vuelve a programar y rearma el retiro' );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
	ops03_do( 'after_setup_theme' );
	ops03_do( 'rest_api_init' );
	ops03_do( 'bsc_chat_job', wp_generate_uuid4() );
	ops03_do( 'bsc_chat_watchdog' );
	// Sin clave de cifrado no hay panel. Solo quedan las 4 rutas de proveedores (ADM20), para generar la clave desde la pantalla.
	$only_providers = array() === array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $route ): bool => ! str_contains( $route, ' /providers' ) );
	ops03_check( 4 === count( $GLOBALS['routes'] ) && $only_providers && null !== Module::failure(), 'sin clave no hay rutas del panel, solo las de proveedores, y el fallo queda contenido' );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
	$GLOBALS['wpdb'] = new Ops03Db( $connection, $empty );
	$connection->query( "CREATE TABLE {$empty}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" );
	ops03_do( 'after_setup_theme' );
	$GLOBALS['routes'] = array();
	ops03_do( 'rest_api_init' );
	ops03_check( array() === $GLOBALS['routes'] && 'rest_unavailable' === Module::failure(), 'sin esquema no hay rutas' );
	try {
		Module::receive( array( ops03_event( 'bsc-simulacion-wa', 'evt-sin-esquema' ) ) );
		throw new RuntimeException( 'recepción sin esquema' );
	} catch ( RuntimeException $error ) {
		ops03_check( 'schema_unavailable' === $error->getMessage(), 'sin esquema la recepción falla de forma controlada' );
	}
	$GLOBALS['wpdb'] = $db;

	// Despliegue parcial: falta una clase del administrador. El arranque lo contiene y la tienda no se entera.
	$copy = sys_get_temp_dir() . '/ops03_' . bin2hex( random_bytes( 6 ) );
	$from = dirname( __DIR__, 2 );
	foreach ( array( 'src', 'migrations', 'routes', 'screens', 'index.php', 'bootstrap.php' ) as $item ) {
		if ( ! file_exists( $from . '/' . $item ) ) {
			continue;
		}
		if ( is_file( $from . '/' . $item ) ) {
			is_dir( $copy ) || mkdir( $copy, 0700, true );
			copy( $from . '/' . $item, $copy . '/' . $item );
			continue;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from . '/' . $item, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$target = $copy . '/' . $item . substr( $file->getPathname(), strlen( $from . '/' . $item ) );
			is_dir( dirname( $target ) ) || mkdir( dirname( $target ), 0700, true );
			copy( $file->getPathname(), $target );
		}
	}
	unlink( $copy . '/src/Admin/Menu.php' );
	$script = $copy . '/boot.php';
	file_put_contents(
		$script,
		"<?php\ndefine( 'ABSPATH', __DIR__ );\n\$h = array();\nfunction add_action( \$n, \$c, \$p = 10, \$a = 1 ) { \$GLOBALS['h'][ \$n ][] = \$c; return true; }\nfunction add_filter( \$n, \$c, \$p = 10, \$a = 1 ) { return add_action( \$n, \$c ); }\nfinal class WooCommerce {}\nrequire __DIR__ . '/index.php';\nputenv( 'BSC_CHAT_ENABLED=1' );\nputenv( 'BSC_CHAT_SIMULATE=1' );\nforeach ( \$GLOBALS['h']['after_setup_theme'] as \$c ) { \$c(); }\n\$GLOBALS['h']['after_setup_theme'] = array();\n// Ya contenido: otro arranque no debe lanzar y el modo sigue apagado.\necho BSC\\Chat\\Module::mode(), '|', BSC\\Chat\\Module::failure(), '|', count( \$GLOBALS['h'] ), \"\\n\";\n"
	);
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1' );
	ops03_check( "off|boot_unavailable|1" === trim( $out ), 'arranque contenido ante clase ausente: ' . trim( $out ) );
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $copy, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
		$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
	}
	rmdir( $copy );
	echo "OPS03 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'OPS03 FALLÓ: ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	// Sin residuos: solo se borran las tablas de este prefijo.
	foreach ( array( $prefix, $empty ) as $owned ) {
		if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $owned ) ) {
			$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$owned}'))='{$owned}'" );
			foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
				$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
			}
		}
	}
}
exit( $exit );
