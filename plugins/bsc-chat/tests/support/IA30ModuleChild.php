<?php
/**
 * Recorrido de arranque de `Module` para IA30: lo lanza IA30.php en un proceso aparte.
 *
 * Arranca el módulo real con dobles de WordPress, la base MySQL desechable y el transporte simulado, y comprueba que
 * el turno que construye `Module` usa el asesor de rutina. Los dobles de WordPress se copian de IA25 (modo hijo).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Sales\RoutineAdvisor;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Module;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['hooks']       = array();
$GLOBALS['routes']      = array();
$GLOBALS['queue']       = array();
$GLOBALS['scheduled']   = array();
$GLOBALS['as_pending']  = array();
$GLOBALS['options']     = array();
$GLOBALS['user']        = 7;
$GLOBALS['caps']        = array( 7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ) );
function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function ia30m_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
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
	return 'hook_' . $slug;
}
function get_current_screen(): object {
	return (object) array( 'id' => '' );
}
function get_stylesheet_directory_uri(): string {
	return 'https://theme.test';
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	$key = $hook . '|' . $args[0] . '|' . $group;
	if ( $unique && isset( $GLOBALS['as_pending'][ $key ] ) ) {
		return 0;
	}
	$GLOBALS['as_pending'][ $key ] = true;
	$GLOBALS['queue'][]            = $args[0];
	return 1;
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}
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
final class IA30ModDb {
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
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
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
class_alias( IA30ModDb::class, 'wpdb' );

function ia30m_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA30/Module: ' . $message );
	}
}
function ia30m_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
function ia30m_drain(): void {
	for ( $round = 0; $round < 10; $round++ ) {
		$guard = 0;
		while ( $GLOBALS['queue'] && $guard++ < 200 ) {
			$id = array_shift( $GLOBALS['queue'] );
			unset( $GLOBALS['as_pending'][ 'bsc_chat_job|' . $id . '|bsc-chat' ] );
			ia30m_do( 'bsc_chat_job', $id );
		}
		if ( 0 === ia30m_count( 'jobs', "state='pending' AND kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','assistant.turn','message.send')" ) ) {
			return;
		}
		usleep( 300000 );
		ia30m_do( 'bsc_chat_watchdog' );
	}
}
function ia30m_call( string $method, string $path, array $body = array() ): WP_REST_Response|WP_Error {
	$binding = $GLOBALS['routes'][ $method . ' ' . $path ] ?? null;
	ia30m_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $path, array(), $body, array(), 'valid', wp_generate_uuid4() );
	$allowed = $binding['permission_callback']( $request );
	return true === $allowed ? $binding['callback']( $request ) : $allowed;
}
function ia30m_event( string $account, string $event_id, string $text, string $sender ): ChannelEvent {
	return new ChannelEvent( new InboundEvent( 'whatsapp', $account, $sender, $event_id, 'm-' . $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "IA30/Module requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit   = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
	putenv( $variable );
}
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
try {
	ia30m_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	$db              = new IA30ModDb( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;
	require dirname( __DIR__, 2 ) . '/index.php';
	Module::install();
	putenv( 'BSC_CHAT_ENABLED=1' );
	ia30m_do( 'after_setup_theme' );
	ia30m_check( 'supervised' === Module::mode(), 'modo supervisado: ' . Module::mode() );
	ia30m_do( 'rest_api_init' );
	// 1. El turno que construye Module lleva el asesor de rutina, con su compatibilidad y su guardado.
	$turn    = ( new ReflectionMethod( Module::class, 'process_turn' ) )->invoke( null );
	$advisor = ( new ReflectionProperty( $turn, 'advisor' ) )->getValue( $turn );
	ia30m_check( $advisor instanceof RoutineAdvisor, 'el ProcessTurn de Module no tiene asesor de rutina (recibe null)' );
	foreach ( array( 'compat', 'facts', 'keep' ) as $name ) {
		ia30m_check( null !== ( new ReflectionProperty( $advisor, $name ) )->getValue( $advisor ), 'el asesor de Module no tiene ' . $name );
	}

	// 2. Con la intención de explorar, el ProcessTurn de Module (el real, con su asesor) contesta la primera pregunta de la rutina
	// sobre un hilo guardado en la base desechable. Sin proveedor de IA las reglas locales no clasifican «explorar», así que se
	// entra por `respond()`, el paso donde el turno elige el asesor.
	$chat     = ( new ReflectionMethod( Module::class, 'chat' ) )->invoke( null );
	$identity = $chat->identity( new BSC\Chat\Domain\Inbox\Identity( 'whatsapp', 'cuenta-ia30', 'cliente-ia30' ) );
	$thread   = $chat->thread( (string) $identity->id, 1 );
	$respond  = new ReflectionMethod( $turn, 'respond' );
	$first    = RoutineQuestion::Goal->prompt();
	$text     = 'quiero armar una rutina para mi piel';
	$thread   = $chat->append( $thread->id, 1, new BSC\Chat\Domain\Inbox\Message( $thread->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $thread->version );
	$out      = $respond->invoke( $turn, Intent::Explore, new SafeContext( $text ), $thread, 'ia30-req-1', $text );
	ia30m_check( is_array( $out ) && is_string( $out[0] ) && str_contains( $out[0], $first ), 'el turno real no usó el asesor: ' . json_encode( $out, JSON_UNESCAPED_UNICODE ) );
	// La respuesta llega a la clienta, ella contesta y el turno sigue con la segunda pregunta: el estado sale del hilo real.
	$thread = $chat->append( $thread->id, 1, new BSC\Chat\Domain\Inbox\Message( $thread->sequence_no + 1, 'bot', 'text', $out[0], Delivery::Sent ), $thread->version );
	$thread = $chat->append( $thread->id, 1, new BSC\Chat\Domain\Inbox\Message( $thread->sequence_no + 1, 'customer', 'text', 'manchas', Delivery::Received ), $thread->version );
	$next   = $respond->invoke( $turn, Intent::Explore, new SafeContext( 'manchas' ), $thread, 'ia30-req-2', 'manchas' );
	ia30m_check( is_string( $next[0] ) && str_contains( $next[0], RoutineQuestion::Skin->prompt() ), 'el turno real no avanzó a la segunda pregunta: ' . json_encode( $next, JSON_UNESCAPED_UNICODE ) );
	echo "IA30/Module OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'IA30/Module falló: ' . get_class( $error ) . ' ' . $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
	foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
		$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
	}
}
exit( $exit );
