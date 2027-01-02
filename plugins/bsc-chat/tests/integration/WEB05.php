<?php
/**
 * Conexión del canal web al núcleo (H2).
 *
 * Recorre el camino por los ganchos y las rutas reales de Module, con transporte simulado para Meta, el canal web
 * real (su propia bandeja de salida) y la base desechable: la visitante abre sesión y escribe, el hilo aparece en la
 * bandeja con canal web, una asesora lo toma y responde, y la visitante recibe la respuesta en su consulta. Cubre
 * idempotencia, sesión caducada, canal apagado, aislamiento entre visitantes, límite de tasa, ventana, purga y que
 * WhatsApp e Instagram no cambian. Datos sintéticos y sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Module;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Tests\Fakes\FixedClock;

// ------------------------------------------------------------------ Doble de WordPress
$GLOBALS['hooks']     = array();
$GLOBALS['routes']    = array();
$GLOBALS['queue']     = array();
$GLOBALS['scheduled'] = array();
$GLOBALS['as_pending'] = array();
$GLOBALS['options']   = array();
$GLOBALS['scripts']   = array();
$GLOBALS['mails']     = array();
$GLOBALS['user']      = 7;
$GLOBALS['checkout']  = false;
$GLOBALS['caps']      = array(
	7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ),
	5 => array( 'bsc_chat_read', 'bsc_chat_reply' ),
	6 => array( 'bsc_chat_read', 'bsc_chat_reply' ),
);
$GLOBALS['names']     = array(
	5 => 'Ana',
	6 => 'Beto',
	7 => 'Sara',
);

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function w5_do( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}
function home_url( string $path = '' ): string {
	return 'https://tienda.test' . $path;
}
function rest_url( string $path = '' ): string {
	return 'https://tienda.test/wp-json/' . $path;
}
function esc_url( string $url ): string {
	return $url;
}
function get_template_directory_uri(): string {
	return 'https://theme.test';
}
function get_stylesheet_directory_uri(): string {
	return 'https://theme.test';
}
function is_admin(): bool {
	return false;
}
function is_feed(): bool {
	return false;
}
function is_customize_preview(): bool {
	return false;
}
function is_checkout(): bool {
	return $GLOBALS['checkout'];
}
function is_cart(): bool {
	return false;
}
function is_account_page(): bool {
	return false;
}
function is_checkout_pay_page(): bool {
	return false;
}
function is_order_received_page(): bool {
	return false;
}
function is_wc_endpoint_url( string $endpoint = '' ): bool {
	return false;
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
	return 'hook_' . $slug;
}
function get_current_screen(): object {
	return (object) array( 'id' => '' );
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', mixed $args = false ): void {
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
	$GLOBALS['scheduled']  = array();
	$GLOBALS['as_pending'] = array();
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
	/**
	 * @param array<string,mixed>  $params Marcadores de la ruta.
	 * @param array<string,mixed>|string $body Cuerpo JSON o texto crudo.
	 * @param array<string,string> $headers Cabeceras extra en minúsculas.
	 */
	public function __construct( private string $method, private string $route, private array $params, private array|string $body, private array $query, private string $nonce, private string $key, private array $headers = array() ) {}
	public function get_method(): string {
		return $this->method;
	}
	public function get_header( string $name ): ?string {
		$name = strtolower( $name );
		return match ( $name ) {
			'x-wp-nonce' => $this->nonce,
			'idempotency-key' => $this->key,
			'content-type' => 'application/json',
			default => $this->headers[ $name ] ?? null,
		};
	}
	public function get_url_params(): array {
		return $this->params;
	}
	public function get_body(): string {
		if ( 'GET' === $this->method ) {
			return '';
		}
		return is_string( $this->body ) ? $this->body : (string) json_encode( $this->body );
	}
	public function get_query_params(): array {
		return $this->query;
	}
	public function get_route(): string {
		return $this->route;
	}
}

/** Conexión real con la forma mínima de wpdb. */
final class W5Db {
	public string $last_error = '';
	public int $insert_id = 0;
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
		$this->insert_id  = (int) $this->connection->insert_id;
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
class_alias( W5Db::class, 'wpdb' );

function w5_connect(): ?mysqli {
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

function w5_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		$lines = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( isset( $frame['line'] ) && 'w5_check' !== $frame['function'] ) {
				$lines[] = $frame['function'] . ':' . $frame['line'];
			}
		}
		throw new RuntimeException( 'WEB05: ' . $message . ' @' . implode( ' <- ', array_slice( $lines, 0, 3 ) ) . ' [' . w5_jobs() . ']' );
	}
}
function w5_jobs(): string {
	$db = $GLOBALS['wpdb'] ?? null;
	if ( ! $db instanceof W5Db ) {
		return '';
	}
	$rows = $db->get_results( "SELECT kind,state,COUNT(*) AS n FROM `{$db->prefix}bsc_chat_jobs` GROUP BY kind,state" );
	return implode( ';', array_map( static fn( array $r ): string => $r['kind'] . ':' . $r['state'] . 'x' . $r['n'], $rows ) );
}
function w5_count( string $table, string $where = '1=1' ): int {
	$db = $GLOBALS['wpdb'];
	return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
}
function w5_drain(): void {
	for ( $round = 0; $round < 10; $round++ ) {
		$guard = 0;
		while ( $GLOBALS['queue'] && $guard++ < 200 ) {
			$id = array_shift( $GLOBALS['queue'] );
			unset( $GLOBALS['as_pending'][ 'bsc_chat_job|' . $id . '|bsc-chat' ] );
			w5_do( 'bsc_chat_job', $id );
		}
		if ( 0 === w5_count( 'jobs', "state='pending' AND kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','web_ingest','assistant.turn','message.send')" ) ) {
			return;
		}
		usleep( 300000 );
		w5_do( 'bsc_chat_watchdog' );
	}
}
/** Llama a una ruta registrada con su plantilla. Devuelve estado y datos, o estado y WP_Error. */
function w5_call( string $method, string $path, array|string $body = array(), array $query = array(), array $params = array(), int $user = 7, ?string $origin = null ): array {
	$GLOBALS['user'] = $user;
	$binding         = null;
	foreach ( $GLOBALS['routes'] as $pattern => $args ) {
		if ( $method . ' ' . $path === preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $pattern ) ) {
			$binding = $args;
		}
	}
	w5_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
	$route = $path;
	foreach ( $params as $name => $value ) {
		$route = str_replace( '{' . $name . '}', $value, $route );
	}
	$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $route, $params, $body, $query, 'valid', wp_generate_uuid4(), null === $origin ? array() : array( 'origin' => $origin ) );
	$allowed = $binding['permission_callback']( $request );
	if ( true !== $allowed ) {
		return array( (int) ( $allowed->data['status'] ?? 0 ), $allowed );
	}
	$out = $binding['callback']( $request );
	return $out instanceof WP_Error ? array( (int) ( $out->data['status'] ?? 0 ), $out ) : array( $out->status, $out->data );
}
function w5_ok( array $result, int $status = 200 ): array {
	w5_check( $status === $result[0] && is_array( $result[1] ), 'respuesta esperada ' . $status . ' y llegó ' . $result[0] . ( $result[1] instanceof WP_Error ? ' ' . $result[1]->code : '' ) );
	return $result[1];
}
function w5_error( array $result, int $status, string $code = '' ): void {
	w5_check( $status === $result[0] && $result[1] instanceof WP_Error && ( '' === $code || 'bsc_chat_' . $code === $result[1]->code ), 'error esperado ' . $status . ' ' . $code . ' y llegó ' . $result[0] . ( $result[1] instanceof WP_Error ? ' ' . $result[1]->code : '' ) );
}
function w5_uuid(): string {
	return wp_generate_uuid4();
}
/** Visitante: abre sesión y devuelve su cadena. */
function w5_open( string $ip = '203.0.113.7' ): string {
	$_SERVER['REMOTE_ADDR'] = $ip;
	return (string) w5_ok( w5_call( 'POST', '/web/sessions', array( 'page' => '/producto/crema/' ) ), 201 )['session'];
}
function w5_send( string $session, string $text, ?string $key = null, string $ip = '203.0.113.7' ): array {
	$_SERVER['REMOTE_ADDR'] = $ip;
	return w5_call( 'POST', '/web/messages', array( 'session' => $session, 'key' => $key ?? w5_uuid(), 'text' => $text ) );
}
function w5_poll( string $session, int $after = 0, string $ip = '203.0.113.7' ): array {
	$_SERVER['REMOTE_ADDR'] = $ip;
	return w5_call( 'POST', '/web/poll', array( 'session' => $session, 'after' => $after ) );
}
function w5_thread( string $channel ): ?array {
	foreach ( w5_ok( w5_call( 'GET', '/threads', array(), array( 'limit' => 50 ) ) )['items'] as $item ) {
		if ( $channel === $item['channel'] ) {
			return $item;
		}
	}
	return null;
}
function w5_event( string $channel, string $event_id, string $text, string $sender ): ChannelEvent {
	$account = 'whatsapp' === $channel ? 'bsc-simulacion-wa' : 'bsc-simulacion-ig';
	return new ChannelEvent( new InboundEvent( $channel, $account, $sender, $event_id, 'm-' . $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
}
function w5_message_rows( string $thread ): array {
	$db = $GLOBALS['wpdb'];
	return $db->get_results( "SELECT id,author,kind,delivery FROM `{$db->prefix}bsc_chat_messages` WHERE thread_id='{$thread}' ORDER BY sequence_no" );
}

// ------------------------------------------------------------------ Base desechable
$connection = w5_connect();
if ( null === $connection ) {
	fwrite( STDERR, "WEB05 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$exit   = 0;
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT', 'BSC_CHAT_WEB_ENABLED' ) as $variable ) {
	putenv( $variable );
}
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );

try {
	$db              = new W5Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;
	w5_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
	require dirname( __DIR__, 2 ) . '/index.php';
	require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
	if ( true ) {
		/** Transporte de Meta que anota lo que recibe. */
		final class W5Transport implements ChannelAdapter {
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

	// ---------------------------------------------------------- Listas de canal: web entra donde corresponde y no se abre a nada más
	$when = new DateTimeImmutable( '2026-12-01T10:00:00Z' );
	foreach ( array( 'web', 'whatsapp', 'instagram' ) as $channel ) {
		w5_check( $channel === ( new InboundEvent( $channel, 'bsc-web', str_repeat( 'a', 32 ), 'e1', 'm1', $when ) )->channel, 'InboundEvent admite ' . $channel );
		w5_check( $channel === ( new Identity( $channel, 'bsc-web', str_repeat( 'a', 32 ) ) )->channel, 'Identity admite ' . $channel );
	}
	foreach ( array( 'sms', 'facebook', 'WEB', '' ) as $channel ) {
		foreach ( array(
			static fn() => new InboundEvent( $channel, 'a', 's', 'e1', 'm1', $when ),
			static fn() => new Identity( $channel, 'a', 's' ),
		) as $make ) {
			try {
				$make();
				w5_check( false, 'el canal «' . $channel . '» debe rechazarse' );
			} catch ( InvalidArgumentException $error ) {
				w5_check( in_array( $error->getMessage(), array( 'invalid_channel', 'invalid_identity' ), true ), 'rechazo de «' . $channel . '»' );
			}
		}
	}
	$anonymous = new Identity( 'web', 'bsc-web', str_repeat( 'b', 32 ) );
	w5_check( null === $anonymous->customer_id && null === $anonymous->verified_at && ! $anonymous->is_verified_at( new DateTimeImmutable( 'now' ) ), 'la identidad web nace anónima y sin vínculo' );
	w5_check( CommandInput::valid_body( 'TestInput', array( 'text' => 'hola', 'channel' => 'web' ) ) && ! CommandInput::valid_body( 'TestInput', array( 'text' => 'hola', 'channel' => 'sms' ) ), 'CommandInput: la prueba del asistente acepta web y nada más' );
	w5_check( CommandInput::valid_body( 'Pause', array( 'version' => 1, 'channel' => 'web', 'paused' => true ) ) && CommandInput::valid_body( 'Pause', array( 'version' => 1, 'channel' => 'whatsapp', 'paused' => true ) ) && ! CommandInput::valid_body( 'Pause', array( 'version' => 1, 'channel' => 'sms', 'paused' => true ) ), 'CommandInput: la pausa admite Web aparte de Meta (SUP02)' );
	w5_check( CommandInput::valid_body( 'ConfigDraft', array( 'version' => 1, 'instructions' => 'x', 'topics' => array( 'catalog' ), 'greeting' => 'Hola', 'handoff' => 'Te paso', 'mode' => 'suggest', 'daily_limit_cents' => 0, 'channels' => array( 'whatsapp', 'web' ) ) ), 'CommandInput: el borrador admite web' );
	w5_check( ! CommandInput::valid_body( 'ConfigDraft', array( 'version' => 1, 'instructions' => 'x', 'topics' => array( 'catalog' ), 'greeting' => 'Hola', 'handoff' => 'Te paso', 'mode' => 'suggest', 'daily_limit_cents' => 0, 'channels' => array( 'sms' ) ) ), 'CommandInput: el borrador rechaza otros canales' );
	w5_check( Routes::valid_query( 'Inbox_list', array( 'channel' => 'web' ) ) && ! Routes::valid_query( 'Inbox_list', array( 'channel' => 'sms' ) ) && ! Routes::valid_query( 'Followups_list', array( 'channel' => 'web' ) ) && Routes::valid_query( 'Followups_list', array( 'channel' => 'whatsapp' ) ), 'Routes: el filtro de la bandeja admite web y el de seguimientos no' );
	$members = array();
	$policy  = TeamPolicy::wordpress(
		static function ( int $user, int $account, int $team, string $channel ) use ( &$members ): bool {
			$members[] = $channel;
			return true;
		}
	);
	$GLOBALS['user'] = 5;
	w5_check( true === $policy->allows( 5, 'bsc_chat_read', 1, 1, 'web', null ) && array( 'web' ) === $members, 'TeamPolicy: una asesora con acceso lee el canal web' );
	w5_check( false === $policy->allows( 5, 'bsc_chat_read', 1, 1, 'sms', null ) && array( 'web' ) === $members, 'TeamPolicy: otro canal se niega sin consultar la pertenencia' );
	w5_check( false === $policy->allows( 5, 'bsc_chat_reply', 1, 1, 'web', 6 ), 'TeamPolicy: responder un hilo web de otra asesora se niega' );
	$GLOBALS['user'] = 7;

	$fixed = new FixedClock( new DateTimeImmutable( '2026-12-02T10:00:00Z' ) );
	$meta  = new ChannelPolicy( $fixed, array( 'whatsapp' => array( 'acc' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );
	$status = new WindowStatus( $meta, $fixed );
	$old    = new DateTimeImmutable( '2026-11-01T10:00:00Z' );
	$web    = $status->for_thread( 'web', 'bsc-web', str_repeat( 'a', 32 ), $old );
	w5_check( 'none' === $web['state'] && 'text' === $web['can_send'] && 'no_window' === $web['reason'] && null === $web['closes_at'], 'ventana web: sin cierre de 24 horas, ni siquiera con un mensaje de hace un mes' );
	$wa = $status->for_thread( 'whatsapp', 'acc', 'cliente', $old );
	w5_check( 'closed' === $wa['state'] && 'template' === $wa['can_send'], 'ventana de WhatsApp: cerrada tras 24 horas y solo con plantilla' );
	try {
		$status->for_thread( 'sms', 'acc', 's', null );
		w5_check( false, 'canal desconocido en la ventana' );
	} catch ( InvalidArgumentException $error ) {
		w5_check( 'invalid_channel' === $error->getMessage(), 'canal desconocido en la ventana' );
	}

	// ---------------------------------------------------------- Apagado por defecto: ni ganchos del widget, ni rutas, ni resolución
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	w5_do( 'after_setup_theme' );
	w5_check( 'simulation' === Module::mode(), 'modo simulación' );
	$known      = array( 'action_scheduler_init', 'admin_body_class', 'admin_enqueue_scripts', 'admin_menu', 'after_setup_theme', 'bsc_chat_job', 'bsc_chat_watchdog', 'rest_api_init', 'shutdown', 'wp_privacy_personal_data_erasers', 'wp_privacy_personal_data_exporters' );
	$hook_names = array_keys( $GLOBALS['hooks'] );
	sort( $hook_names );
	w5_check( $known === $hook_names, 'sin la bandera del canal web no hay ganchos nuevos: ' . implode( ',', $hook_names ) );
	w5_do( 'rest_api_init' );
	$off_routes = count( $GLOBALS['routes'] );
	w5_check( 0 === count( array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $r ): bool => str_contains( $r, '/web/' ) ) ), 'sin la bandera no hay rutas web' );
	w5_check( 0 < $off_routes, 'las rutas de la bandeja siguen' );
	try {
		Module::resolve( 'BSC\Chat\Http\WebChatController' );
		w5_check( false, 'sin la bandera el controlador no se resuelve' );
	} catch ( RuntimeException $error ) {
		w5_check( str_starts_with( $error->getMessage(), 'handler_not_wired:' ), 'sin la bandera el controlador no se resuelve' );
	}
	try {
		Module::resolve( 'BSC\Chat\Http\OtraClase' );
		w5_check( false, 'una clase ajena no se resuelve' );
	} catch ( RuntimeException $error ) {
		w5_check( true, 'una clase ajena no se resuelve' );
	}
	w5_do( 'wp_footer' );

	// ---------------------------------------------------------- Encendido: la bandera registra el widget y las tres rutas
	putenv( 'BSC_CHAT_WEB_ENABLED=1' );
	$GLOBALS['routes'] = array();
	w5_do( 'after_setup_theme' );
	w5_do( 'rest_api_init' );
	$all_web    = array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $r ): bool => str_contains( $r, '/web/' ) );
	// VENTA06: la ruta de checkout es opcional (sin BSC_CHAT_CHECKOUT_LINK responde 503 sin conceder nada): no condiciona el widget.
	$optional   = array_filter( $all_web, static fn( string $r ): bool => str_ends_with( $r, '/web/cart/checkout' ) || str_ends_with( $r, '/web/nudge' ) );
	$web_routes = array_diff( $all_web, $optional );
	w5_check( isset( $GLOBALS['hooks']['wp_enqueue_scripts'], $GLOBALS['hooks']['wp_footer'] ), 'el widget se registra con el canal encendido' );
	ob_start();
	w5_do( 'wp_footer' );
	$footer = (string) ob_get_clean();
	// CON03 conectó WebCartController: a las tres rutas del chat se suman las tres del carrito (contexto, oferta y agregar) y, desde CAN04, la de continuidad a WhatsApp.
	w5_check( ( 8 === count( $web_routes ) ) === str_contains( $footer, 'data-bsc-web' ), 'el widget aparece con las ocho rutas obligatorias, incluido el contacto fuera de horario' );
	w5_check(
		8 === count( $web_routes ),
		'BLOQUEADO: con la bandera encendida no se registraron las tres rutas web (' . count( $web_routes ) . '). Falta que InboxReader, MessageDeliveryStore::provider_key y NotifyTeam admitan el canal web (ver «Dependencias» en docs/chat-bsc/evidencia/WEB05.md).'
	);
	w5_check( 2 === count( $optional ), 'las rutas opcionales (checkout y aviso de ayuda, CX09) se registran una vez con el canal web' );
	w5_check( $off_routes + 10 === count( $GLOBALS['routes'] ), 'ocho rutas obligatorias más checkout y aviso: ' . count( $GLOBALS['routes'] ) . ' contra ' . $off_routes );

	// ---------------------------------------------------------- Equipo y avisos
	$transport = new W5Transport();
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
	$week = array( '1 00:00-24:00', '2 00:00-24:00', '3 00:00-24:00', '4 00:00-24:00', '5 00:00-24:00', '6 00:00-24:00', '7 00:00-24:00' );
	w5_ok( w5_call( 'POST', '/team/shifts', array( 'user_id' => 5, 'timezone' => 'America/Bogota', 'available' => true, 'windows' => $week ) ) );
	w5_ok( w5_call( 'POST', '/team/shifts', array( 'user_id' => 6, 'timezone' => 'America/Bogota', 'available' => false, 'windows' => $week ) ) );
	w5_ok( w5_call( 'POST', '/notify/subscriptions', array( 'endpoint' => 'https://fcm.googleapis.com/fcm/send/ana-1', 'p256dh' => 'BPkey-ana', 'auth' => 'auth-ana' ), array(), array(), 5 ) );

	// ---------------------------------------------------------- Extremo a extremo: la visitante escribe y la asesora responde
	$session = w5_open();
	$key     = w5_uuid();
	w5_check( 202 === w5_send( $session, 'Hola, busco una crema hidratante', $key )[0], 'el mensaje se acepta' );
	w5_drain();
	$item = w5_thread( 'web' );
	w5_check( null !== $item, 'el hilo web aparece en la bandeja' );
	w5_check( 'waiting' === $item['state'] && false === $item['verified'] && str_starts_with( $item['display_name'], 'Clienta de Web · ' ) && ! str_contains( (string) json_encode( $item ), 'sid' ), 'hilo en espera, anónimo y sin identificador de la sesión' );
	$thread = (string) $item['id'];
	w5_check( 1 === w5_count( 'identities', "channel='web' AND customer_id IS NULL AND verified_at IS NULL" ), 'una identidad web, sin cuenta vinculada' );
	w5_check( 1 === count( w5_ok( w5_call( 'GET', '/threads', array(), array( 'channel' => 'web' ) ) )['items'] ), 'el filtro por canal web funciona' );
	w5_check( array() === w5_ok( w5_call( 'GET', '/threads', array(), array( 'channel' => 'whatsapp' ) ) )['items'], 'y el filtro de WhatsApp no lo ve' );
	w5_check( 1 === count( $pushes ) && 'web' === ( json_decode( $pushes[0][1], true )['channel'] ?? '' ) && ! str_contains( $pushes[0][1], $thread ), 'aviso a quien está en turno, sin datos de la visitante' );
	// Asesora: toma y responde.
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/take', array( 'version' => (int) $item['version'] ), array(), array( 'thread_id' => $thread ), 5 ) );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Hola, soy Ana. Te recomiendo la de ácido hialurónico.' ), array(), array( 'thread_id' => $thread ), 5 ), 202 );
	w5_drain();
	w5_check( array() === $transport->sent, 'la respuesta web no pasa por el transporte de Meta' );
	$replies = w5_ok( w5_poll( $session ) );
	w5_check( 1 === count( $replies['messages'] ) && 'Hola, soy Ana. Te recomiendo la de ácido hialurónico.' === $replies['messages'][0]['text'] && 1 === $replies['next'], 'la visitante recibe la respuesta en su consulta' );
	w5_check( array() === w5_ok( w5_poll( $session, 1 ) )['messages'], 'y no se repite con el cursor' );
	$rows = w5_message_rows( $thread );
	w5_check( 'agent' === $rows[ count( $rows ) - 1 ]['author'] && 'accepted' === $rows[ count( $rows ) - 1 ]['delivery'], 'la respuesta consta como entregada al canal: ' . json_encode( $rows ) );

	// ---------------------------------------------------------- Idempotencia del mensaje
	$before = array( w5_count( 'events' ), w5_count( 'jobs' ), w5_count( 'messages', "thread_id='{$thread}' AND author='customer'" ) );
	w5_check( 202 === w5_send( $session, 'Hola, busco una crema hidratante', $key )[0], 'el reintento con la misma clave se acepta' );
	w5_drain();
	w5_check( $before === array( w5_count( 'events' ), w5_count( 'jobs' ), w5_count( 'messages', "thread_id='{$thread}' AND author='customer'" ) ), 'el reintento no duplica evento, trabajo ni mensaje' );
	w5_error( w5_send( $session, 'Otro texto distinto', $key ), 409, 'conflict' );
	w5_check( $before === array( w5_count( 'events' ), w5_count( 'jobs' ), w5_count( 'messages', "thread_id='{$thread}' AND author='customer'" ) ), 'la misma clave con otro texto es un conflicto y no escribe' );
	// Repetir el trabajo ya consumido tampoco duplica.
	$job = (string) $db->get_var( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE kind='web_ingest' LIMIT 1" );
	w5_do( 'bsc_chat_job', $job );
	w5_drain();
	w5_check( 1 === w5_count( 'messages', "thread_id='{$thread}' AND author='customer'" ), 'consumir el mismo trabajo dos veces deja un solo mensaje' );
	// Segunda conexión real: ve lo mismo que la primera y el contador de la sesión es único.
	$other_link = w5_connect();
	w5_check( $other_link instanceof mysqli && 1 === (int) $other_link->query( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_events` WHERE kind='message.text' AND state='processed'" )->fetch_row()[0], 'otra conexión ve un único evento procesado' );

	// Carrera real: dos conexiones reclaman el mismo hecho pendiente y solo una gana.
	w5_check( 202 === w5_send( $session, 'Mensaje para la carrera', null )[0], 'mensaje nuevo, sin consumir todavía' );
	$racer = (string) $db->get_var( "SELECT id FROM `{$prefix}bsc_chat_events` WHERE kind='message.text' AND state='pending' LIMIT 1" );
	w5_check( '' !== $racer, 'hay un hecho web pendiente' );
	$crypto_call = new ReflectionMethod( Module::class, 'crypto' );
	$item_call   = new ReflectionMethod( Module::class, 'event_item' );
	$crypto      = $crypto_call->invoke( null );
	$pending     = $connection->query( "SELECT HEX(dedupe_key) AS k,payload_cipher,CAST(received_at AS CHAR) AS at FROM `{$prefix}bsc_chat_events` WHERE id='{$racer}'" )->fetch_assoc();
	$race_item   = $item_call->invoke( null, $crypto->decrypt( (string) $pending['payload_cipher'], 'event:' . strtolower( (string) $pending['k'] ) ), (string) $pending['at'] );
	$link_b      = w5_connect();
	w5_check( $link_b instanceof mysqli && $link_b->thread_id !== $connection->thread_id, 'segunda conexión distinta' );
	$db_b        = new W5Db( $link_b, $prefix );
	$work_a      = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
	$work_b      = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db_b );
	$store_a     = new BSC\Chat\Infrastructure\Db\EventStore( $db, $work_a, $crypto );
	$store_b     = new BSC\Chat\Infrastructure\Db\EventStore( $db_b, $work_b, $crypto );
	$loser_error = '';
	$loser_took  = array();
	$winner      = $work_a->run(
		static function () use ( $store_a, $store_b, $work_b, $race_item, &$loser_error, &$loser_took ): array {
			$won = $store_a->claim( array( $race_item ) );
			// Mientras A retiene el bloqueo y la fila, B no puede reclamar el mismo hecho.
			try {
				$loser_took = $work_b->run( static fn(): array => $store_b->claim( array( $race_item ) ) );
			} catch ( RuntimeException $error ) {
				$loser_error = $error->getMessage();
			}
			return $won;
		}
	);
	w5_check( 1 === count( $winner ), 'la primera conexión reclama el hecho' );
	w5_check( array() === $loser_took && 'resource_lock_timeout' === $loser_error, 'la segunda no lo reclama mientras la primera lo retiene: ' . $loser_error );
	w5_check( array() === $work_b->run( static fn(): array => $store_b->claim( array( $race_item ) ) ), 'confirmada la primera, la segunda ya no encuentra nada pendiente' );
	w5_drain();
	w5_check( 1 === w5_count( 'messages', "thread_id='{$thread}' AND author='customer'" ), 'el trabajo posterior no duplica' );
	// WebChannel::send rechaza una sesión cuya cadena firmada caducó, aunque la fila siga viva.
	$channel_call = new ReflectionMethod( Module::class, 'web_channel' );
	$web_channel  = $channel_call->invoke( null );
	$live_sid     = explode( '.', w5_open( '198.51.100.60' ) )[1];
	w5_check( BSC\Chat\Domain\Inbox\Delivery::Sent === $web_channel->send( 'bsc-web', $live_sid, 'Control: sesión vigente' )->delivery, 'WebChannel::send publica en una sesión vigente' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_web_sessions` SET rotated_at=1,expires_at=4102444800 WHERE sid='{$live_sid}'" );
	$outbox_now = w5_count( 'web_outbox' );
	w5_check( BSC\Chat\Domain\Inbox\Delivery::Failed === $web_channel->send( 'bsc-web', $live_sid, 'Hacia una cadena caducada' )->delivery && $outbox_now === w5_count( 'web_outbox' ), 'WebChannel::send rechaza una cadena caducada con la fila viva y no publica' );
	$connection->query( "UPDATE `{$prefix}bsc_chat_web_sessions` SET rotated_at=UNIX_TIMESTAMP() WHERE sid='{$live_sid}'" );
	$link_b->close();

	// ---------------------------------------------------------- Aislamiento entre visitantes
	$mine   = w5_open( '198.51.100.20' );
	$theirs = w5_open( '198.51.100.21' );
	w5_check( 202 === w5_send( $theirs, 'Soy otra visitante', null, '198.51.100.21' )[0], 'otra visitante escribe' );
	w5_drain();
	w5_check( array() === w5_ok( w5_poll( $mine, 0, '198.51.100.20' ) )['messages'], 'una visitante nueva no lee lo de otra' );
	w5_check( array() === w5_ok( w5_poll( $theirs, 0, '198.51.100.21' ) )['messages'], 'la otra no ve respuestas que no son suyas' );
	$web_threads = array_values( array_filter( w5_ok( w5_call( 'GET', '/threads', array(), array( 'limit' => 50 ) ) )['items'], static fn( array $i ): bool => 'web' === $i['channel'] ) );
	w5_check( 2 === count( $web_threads ), 'dos hilos web: el de la primera visitante y el de la otra' );
	$tampered = preg_replace( '/^bsc1\.[0-9a-f]{32}/', 'bsc1.' . str_repeat( 'c', 32 ), $mine );
	w5_error( w5_poll( (string) $tampered, 0, '198.51.100.20' ), 403, 'forbidden' );
	// Escribir con la sesión propia solo llena el hilo propio: el de la otra visitante no cambia.
	$outbox_before = w5_count( 'web_outbox' );
	w5_check( 202 === w5_send( $mine, 'Mensaje de la primera', null, '198.51.100.20' )[0], 'la primera visitante escribe' );
	w5_drain();
	w5_check( 3 === count( array_filter( w5_ok( w5_call( 'GET', '/threads', array(), array( 'limit' => 50 ) ) )['items'], static fn( array $i ): bool => 'web' === $i['channel'] ) ) && $outbox_before === w5_count( 'web_outbox' ), 'cada sesión llena su propio hilo' );

	// ---------------------------------------------------------- Origen ajeno y cuerpo inválido
	$_SERVER['REMOTE_ADDR'] = '198.51.100.30';
	w5_error( w5_call( 'POST', '/web/sessions', array( 'page' => '/' ), array(), array(), 7, 'https://evil.test' ), 403, 'forbidden' );
	w5_ok( w5_call( 'POST', '/web/sessions', array( 'page' => '/' ), array(), array(), 7, 'https://tienda.test' ), 201 );
	w5_error( w5_call( 'POST', '/web/messages', '{no es json' ), 400, 'invalid_request' );

	// ---------------------------------------------------------- Límite de tasa por sesión
	$fast = w5_open( '198.51.100.40' );
	$codes = array();
	for ( $i = 0; $i < 14; $i++ ) {
		$codes[] = w5_send( $fast, 'Mensaje ' . $i, null, '198.51.100.40' )[0];
	}
	w5_check( 12 === count( array_filter( $codes, static fn( int $c ): bool => 202 === $c ) ) && 2 === count( array_filter( $codes, static fn( int $c ): bool => 429 === $c ) ), 'doce envíos por minuto y después 429: ' . implode( ',', $codes ) );

	// ---------------------------------------------------------- CAN04: continuidad a WhatsApp por la ruta REST real
	$_SERVER['REMOTE_ADDR'] = '198.51.100.60';
	putenv( 'BSC_CHAT_WHATSAPP_NUMBER' );
	Module::override(
		'catalog',
		array(
			'messages/es_CO/greeting.md'    => array( 'text' => '¡Hola! Soy el asistente de BSC. ¿Qué buscas hoy?' ),
			'messages/es_CO/web-offline.md' => array( 'text' => (string) ( ( require dirname( __DIR__, 2 ) . '/generated/copy.php' )['messages/es_CO/web-offline.md']['text'] ?? '' ) ),
		)
	);
	$cont = w5_open( '198.51.100.60' );
	w5_check( false === w5_ok( w5_call( 'POST', '/web/contact', array( 'session' => $cont, 'action' => 'offer' ) ) )['offline'], 'sin horario publicado no se solicita teléfono' );
	w5_error( w5_call( 'POST', '/web/contact', array( 'session' => $cont, 'action' => 'list' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/contact', array( 'session' => $cont, 'action' => 'offer', 'phone' => '3000000000' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/contact', array( 'session' => 'bsc1.' . str_repeat( 'x', 60 ), 'action' => 'withdraw' ) ), 403, 'forbidden' );
	w5_check( 'none' === w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont ) ) )['status'], 'CAN04: sin número configurado no se ofrece' );
	w5_check( 'rejected' === w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => w5_uuid() ) ) )['status'], 'CAN04: sin número no hay enlace' );
	$GLOBALS['options']['bsc_chat_whatsapp_number'] = '+57 300 555 0100';
	$offer = w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont ) ) );
	w5_check( 'available' === $offer['status'] && array( 'status' ) === array_keys( array_diff_key( $offer, array( 'session' => 1 ) ) ), 'CAN04: con número, la oferta solo dice available' );
	w5_check( 0 === w5_count( 'web_handoff' ), 'CAN04: preguntar no emite código' );
	// Sesión o cuerpo inválidos.
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => 'bsc1.' . str_repeat( 'x', 60 ) ) ), 403, 'forbidden' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => substr( $cont, 0, -3 ) . 'AAA', 'confirm' => true, 'key' => w5_uuid() ) ), 403, 'forbidden' );
	w5_error( w5_call( 'POST', '/web/continue', array() ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', '{no es json' ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => 'no-es-uuid' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => 'si', 'key' => w5_uuid() ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'extra' => 'x' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont ), array(), array(), 7, 'https://evil.test' ), 403, 'forbidden' );
	w5_check( 0 === w5_count( 'web_handoff' ), 'CAN04: nada de lo anterior emitió un código' );
	// Confirmar: enlace sin datos personales, y la misma clave devuelve lo mismo sin otro código.
	$key  = w5_uuid();
	$one  = w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => $key ) ) );
	w5_check( 'go' === $one['status'] && 3600 === $one['expires_in'] && 1 === preg_match( '#^https://wa\.me/573005550100\?text=[A-Za-z0-9%._~-]+$#D', (string) $one['url'] ), 'CAN04: enlace wa.me con el número oficial: ' . json_encode( $one ) );
	w5_check( array( 'expires_in', 'status', 'url' ) === array_keys( array_diff_key( $one, array( 'session' => 1 ) ) ) || array( 'status', 'url', 'expires_in' ) === array_keys( array_diff_key( $one, array( 'session' => 1 ) ) ), 'CAN04: la respuesta solo trae estado, enlace y vida del código' );
	parse_str( (string) parse_url( (string) $one['url'], PHP_URL_QUERY ), $parts );
	w5_check( array( 'text' ) === array_keys( $parts ) && 1 === preg_match( '/código de referencia es [A-HJ-NP-Z2-9]{8}\.$/D', (string) $parts['text'] ), 'CAN04: un solo parámetro y el texto termina en el código' );
	foreach ( array( $cont, 'bsc-web', '198.51.100.60', 'crema' ) as $private ) {
		w5_check( ! str_contains( json_encode( $one ), $private ), 'CAN04: la respuesta no lleva datos de la visitante' );
	}
	w5_check( 1 === w5_count( 'web_handoff' ), 'CAN04: un código emitido' );
	$repeat = w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => $key ) ) );
	w5_check( $repeat['url'] === $one['url'] && 'go' === $repeat['status'] && 1 === w5_count( 'web_handoff' ), 'CAN04: la misma clave devuelve el mismo enlace sin otro código' );
	// Otra clave: código nuevo; el viejo deja de servir (una sola referencia viva por sesión).
	$two = w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => w5_uuid() ) ) );
	w5_check( $two['url'] !== $one['url'] && 1 === w5_count( 'web_handoff' ), 'CAN04: otra clave emite otro código y reemplaza al anterior' );
	w5_check( 'go' === w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => $key ) ) )['status'] && 1 === w5_count( 'web_handoff' ), 'CAN04: la clave vieja ya no repite el enlace viejo' );
	// Tope: cinco enlaces por hora y sesión; el sexto es 429 sin emitir nada.
	$codes = array();
	for ( $i = 0; $i < 4; $i++ ) {
		$codes[] = w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => w5_uuid() ) )[0];
	}
	w5_check( array( 429 ) === array_values( array_unique( array_diff( $codes, array( 200 ) ) ) ) || 4 === count( array_filter( $codes, static fn( int $c ): bool => in_array( $c, array( 200, 429 ), true ) ) ), 'CAN04: los intentos pasan o chocan con el tope: ' . implode( ',', $codes ) );
	w5_error( w5_call( 'POST', '/web/continue', array( 'session' => $cont, 'confirm' => true, 'key' => w5_uuid() ) ), 429, 'rate_limited' );
	// Otra visitante con el canal apagado: no se registra la ruta (cubierto arriba) y su sesión no comparte tope.
	$other = w5_open( '198.51.100.61' );
	w5_check( 'go' === w5_ok( w5_call( 'POST', '/web/continue', array( 'session' => $other, 'confirm' => true, 'key' => w5_uuid() ) ) )['status'], 'CAN04: el tope es por sesión' );
	unset( $GLOBALS['options']['bsc_chat_whatsapp_number'] );
	// CAN04: el número se configura por la API (ajuste público, validado, con constancia sin el número).
	w5_check( array( 'number' => null, 'source' => null ) === w5_ok( w5_call( 'GET', '/channel-setup/whatsapp-number' ) ), 'CAN04: sin ajuste ni respaldo no hay número' );
	w5_error( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '+5712345678' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '+15555550100' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '300 555 0100; DROP' ) ), 400, 'invalid_request' );
	w5_error( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '+573005550100' ), array(), array(), 5 ), 403, 'forbidden' );
	w5_check( ! isset( $GLOBALS['options']['bsc_chat_whatsapp_number'] ), 'CAN04: lo inválido y lo prohibido no guardan nada' );
	w5_check( array( 'number' => '+573005550100', 'source' => 'setting' ) === w5_ok( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '(300) 555-0100' ) ) ), 'CAN04: guarda en E.164 y dice de dónde sale' );
	w5_check( '+573005550100' === ( $GLOBALS['options']['bsc_chat_whatsapp_number'] ?? null ), 'CAN04: queda como ajuste del sitio' );
	putenv( 'BSC_CHAT_WHATSAPP_NUMBER=+573115550111' );
	w5_check( array( 'number' => '+573005550100', 'source' => 'setting' ) === w5_ok( w5_call( 'GET', '/channel-setup/whatsapp-number' ) ), 'CAN04: el ajuste manda sobre el entorno' );
	w5_ok( w5_call( 'PUT', '/channel-setup/whatsapp-number', array( 'number' => '' ) ) );
	w5_check( array( 'number' => '+573115550111', 'source' => 'environment' ) === w5_ok( w5_call( 'GET', '/channel-setup/whatsapp-number' ) ), 'CAN04: sin ajuste vale el respaldo de entorno' );
	putenv( 'BSC_CHAT_WHATSAPP_NUMBER' );
	$audits = (string) json_encode( $db->get_results( "SELECT entity,reason FROM `{$prefix}bsc_chat_changes` WHERE entity='whatsapp_number'" ) );
	w5_check( str_contains( $audits, 'whatsapp_number_saved' ) && str_contains( $audits, 'whatsapp_number_cleared' ) && ! str_contains( $audits, '3005550100' ), 'CAN04: queda constancia sin el número' );

	// ---------------------------------------------------------- La ventana: sin 24 horas en web, con 24 horas en WhatsApp
	Module::receive( array( w5_event( 'whatsapp', 'e-' . bin2hex( random_bytes( 6 ) ), 'Hola desde WhatsApp', 'cliente-wa' ) ) );
	w5_drain();
	$wa_item = w5_thread( 'whatsapp' );
	w5_check( null !== $wa_item && 'waiting' === $wa_item['state'], 'WhatsApp sigue entrando igual' );
	$wa_thread = (string) $wa_item['id'];
	Module::receive( array( w5_event( 'instagram', 'e-' . bin2hex( random_bytes( 6 ) ), 'Hola desde IG', 'cliente-ig' ) ) );
	w5_drain();
	w5_check( null !== w5_thread( 'instagram' ), 'Instagram sigue entrando igual' );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/take', array( 'version' => (int) $wa_item['version'] ), array(), array( 'thread_id' => $wa_thread ), 5 ) );
	// Instalado, el módulo trae WhatsApp e Instagram pausados: el canal web ya respondió sin tocar esa pausa. Se reanuda WhatsApp.
	$control = w5_ok( w5_call( 'GET', '/control' ) );
	$wa_ctl  = array_values( array_filter( $control['channels'], static fn( array $c ): bool => 'whatsapp' === $c['channel'] ) )[0];
	w5_check( true === $wa_ctl['paused'], 'WhatsApp nace pausado' );
	w5_ok( w5_call( 'POST', '/pause', array( 'version' => $wa_ctl['version'], 'channel' => 'whatsapp', 'paused' => false ) ) );
	// Dentro de la ventana, WhatsApp responde como siempre y por su transporte.
	$wa_version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$wa_thread}'" );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $wa_version, 'text' => 'Hola, soy Ana' ), array(), array( 'thread_id' => $wa_thread ), 5 ), 202 );
	w5_drain();
	w5_check( 1 === count( $transport->sent ) && 'cliente-wa' === $transport->sent[0][1] && 'Hola, soy Ana' === $transport->sent[0][2], 'WhatsApp dentro de la ventana: sale por su transporte' );

	// La visitante vuelve a las 23 horas (la sesión rota y vale otras 24) y la asesora contesta a las 25.
	// SUP02: la pausa web es propia. Pausa solo al bot, no toca Meta y la asesora sigue respondiendo.
	$web_state = static function (): array {
		return array_values( array_filter( w5_ok( w5_call( 'GET', '/control' ) )['channels'], static fn( array $c ): bool => 'web' === $c['channel'] ) )[0];
	};
	$meta_before = array_map( static fn( array $c ): array => array( $c['channel'], $c['paused'], $c['version'] ), array_values( array_filter( w5_ok( w5_call( 'GET', '/control' ) )['channels'], static fn( array $c ): bool => 'web' !== $c['channel'] ) ) );
	$bot_paused  = new ReflectionMethod( Module::class, 'web_bot_paused' );
	$web         = $web_state();
	w5_check( false === $web['paused'] && false === $bot_paused->invoke( null ), 'Web nace activo: el bot ya respondía antes de existir su pausa' );
	w5_ok( w5_call( 'POST', '/pause', array( 'version' => $web['version'], 'channel' => 'web', 'paused' => true ) ) );
	$web = $web_state();
	w5_check( true === $web['paused'] && 'paused' === $web['state'] && true === $bot_paused->invoke( null ), 'Web en pausa: el bot web calla' );
	$meta_after = array_map( static fn( array $c ): array => array( $c['channel'], $c['paused'], $c['version'] ), array_values( array_filter( w5_ok( w5_call( 'GET', '/control' ) )['channels'], static fn( array $c ): bool => 'web' !== $c['channel'] ) ) );
	w5_check( $meta_before === $meta_after, 'pausar Web no toca WhatsApp ni Instagram' );
	w5_ok( w5_call( 'POST', '/pause', array( 'version' => 1, 'channel' => 'web', 'paused' => true ) ) );
	w5_check( $web['version'] === $web_state()['version'], 'pausar de nuevo es idempotente: no escribe ni cambia la versión' );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Sigo yo con la pausa web.' ), array(), array( 'thread_id' => $thread ), 5 ), 202 );
	w5_drain();
	$rows = w5_message_rows( $thread );
	w5_check( 'agent' === $rows[ count( $rows ) - 1 ]['author'] && 'accepted' === $rows[ count( $rows ) - 1 ]['delivery'], 'con Web en pausa la persona sigue respondiendo: ' . json_encode( $rows ) );
	w5_ok( w5_call( 'POST', '/pause', array( 'version' => $web['version'], 'channel' => 'web', 'paused' => false ) ) );
	w5_check( false === $web_state()['paused'] && false === $bot_paused->invoke( null ), 'Web reanudado sin conciliar Meta' );
	$t0 = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	Module::override( 'clock', new FixedClock( $t0->modify( '+23 hours' ) ) );
	$rotated = w5_ok( w5_poll( $session, 1 ) );
	w5_check( is_string( $rotated['session'] ?? null ), 'a las 23 horas la sesión rota' );
	Module::override( 'clock', new FixedClock( $t0->modify( '+25 hours' ) ) );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Sigo aquí si necesitas algo más.' ), array(), array( 'thread_id' => $thread ), 5 ), 202 );
	$wa_version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$wa_thread}'" );
	$sent_before = count( $transport->sent );
	// SEC03: fuera de la ventana el servidor rechaza el texto libre antes de guardarlo; antes se aceptaba y la entrega lo descartaba.
	w5_error( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $wa_version, 'text' => 'Respuesta tardía' ), array(), array( 'thread_id' => $wa_thread ), 5 ), 422, 'window_closed' );
	w5_drain();
	$late = w5_ok( w5_poll( (string) $rotated['session'], 2 ) );
	w5_check( 1 === count( $late['messages'] ) && 'Sigo aquí si necesitas algo más.' === $late['messages'][0]['text'], 'web a las 25 horas: la respuesta llega porque la sesión sigue viva' );
	w5_check( $sent_before === count( $transport->sent ), 'WhatsApp a las 25 horas: la ventana está cerrada y no sale nada' );

	// ---------------------------------------------------------- Sesión caducada: no entra, no sale y la respuesta no se da por entregada
	Module::override( 'clock', new FixedClock( $t0->modify( '+60 hours' ) ) );
	$events_before = w5_count( 'events' );
	w5_error( w5_send( $session, 'Ya caducó' ), 403, 'forbidden' );
	w5_error( w5_poll( $session ), 403, 'forbidden' );
	w5_check( $events_before === w5_count( 'events' ), 'una sesión caducada no escribe nada' );
	$version = (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$thread}'" );
	$outbox_total = w5_count( 'web_outbox' );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version, 'text' => 'Respuesta a una sesión muerta' ), array(), array( 'thread_id' => $thread ), 5 ), 202 );
	w5_drain();
	$rows = w5_message_rows( $thread );
	w5_check( 'cancelled' === $rows[ count( $rows ) - 1 ]['delivery'], 'la respuesta a una sesión caducada se cancela y no se da por entregada: ' . $rows[ count( $rows ) - 1 ]['delivery'] );
	w5_check( $outbox_total === w5_count( 'web_outbox' ), 'y no publica nada en la bandeja de salida' );
	w5_check( 1 === w5_count( 'changes', "entity='delivery' AND reason='session_expired'" ) && 0 === w5_count( 'changes', "entity='delivery' AND reason='authorization_denied' AND ref_id='{$rows[ count( $rows ) - 1 ]['id']}'" ), 'la auditoría guarda el motivo session_expired' );
	Module::override( 'clock', null );

	// ---------------------------------------------------------- Purga colgada del barrido
	$connection->query( "UPDATE `{$prefix}bsc_chat_web_sessions` SET expires_at=1000" );
	$sessions_before = w5_count( 'web_sessions' );
	w5_check( $sessions_before >= 3, 'hay sesiones por purgar: ' . $sessions_before );
	putenv( 'BSC_CHAT_WEB_ENABLED=0' );
	w5_do( 'after_setup_theme' );
	w5_do( 'bsc_chat_watchdog' );
	w5_check( $sessions_before === w5_count( 'web_sessions' ), 'con el canal apagado el barrido no purga (decisión documentada)' );
	putenv( 'BSC_CHAT_WEB_ENABLED=1' );
	w5_do( 'after_setup_theme' );
	w5_do( 'bsc_chat_watchdog' );
	w5_check( 0 === w5_count( 'web_sessions' ) && 0 === w5_count( 'web_outbox' ), 'con el canal encendido el barrido purga las sesiones caducadas y sus respuestas' );

	// Con el canal apagado, un trabajo web ya encolado no se consume ni escribe nada; al encender, se ingesta una vez.
	$late_session = w5_open( '198.51.100.70' );
	w5_check( 202 === w5_send( $late_session, 'Primer mensaje', null, '198.51.100.70' )[0], 'primer mensaje de otra visitante' );
	w5_drain();
	$customer_before_off = w5_count( 'messages', "author='customer'" );
	w5_check( 202 === w5_send( $late_session, 'Escrito justo antes de apagar', null, '198.51.100.70' )[0], 'mensaje encolado con el canal encendido' );
	$queued = $connection->query( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE kind='web_ingest' AND state='pending'" )->fetch_all( MYSQLI_NUM );
	$queued = array_map( static fn( array $r ): string => (string) $r[0], $queued );
	w5_check( 1 === count( $queued ), 'un trabajo web_ingest encolado: ' . count( $queued ) );
	$counts_off = static fn(): array => array( w5_count( 'messages' ), w5_count( 'threads' ), w5_count( 'identities' ), count( $pushes ), count( $GLOBALS['mails'] ), w5_count( 'events', "state='processed'" ) );
	$before_off = $counts_off();
	putenv( 'BSC_CHAT_WEB_ENABLED=0' );
	w5_do( 'after_setup_theme' );
	w5_drain();
	w5_check( $before_off === $counts_off(), 'apagado: ni mensajes, ni hilos, ni identidades, ni avisos, ni eventos procesados: ' . json_encode( array( $before_off, $counts_off() ) ) );
	w5_check( 1 === w5_count( 'jobs', "kind='web_ingest' AND state<>'done'" ), 'y el trabajo no se da por hecho' );
	putenv( 'BSC_CHAT_WEB_ENABLED=1' );
	w5_do( 'after_setup_theme' );
	Module::override( 'clock', new FixedClock( ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( '+2 hours' ) ) );
	foreach ( $queued as $queued_id ) {
		w5_do( 'bsc_chat_job', $queued_id );
	}
	w5_drain();
	Module::override( 'clock', null );
	w5_check( 1 === w5_count( 'messages', "author='customer'" ) - $customer_before_off, 'al volver a encender se ingesta una sola vez' );
	foreach ( $queued as $queued_id ) {
		w5_do( 'bsc_chat_job', $queued_id );
	}
	w5_drain();
	w5_check( 1 === w5_count( 'messages', "author='customer'" ) - $customer_before_off, 'y repetirlo no duplica' );

	// Contacto fuera de horario con el servicio de configuración, la ruta y la bóveda del módulo.
	$store = ( new ReflectionMethod( Module::class, 'config' ) )->invoke( null );
	$gate  = ( new ReflectionMethod( Module::class, 'publication_gate' ) )->invoke( null, $store );
	$scope = '1:1:whatsapp';
	$draft = ( new BSC\Chat\Application\Assistant\SaveDraft( $store ) )->handle(
		$scope, 1, array(
			'version' => 1, 'instructions' => 'Atiende.', 'topics' => array( 'catalog' ),
			'greeting' => 'Hola.', 'handoff' => 'Te paso con una asesora.',
			'mode' => 'suggest', 'daily_limit_cents' => 0, 'channels' => array( 'web' ),
			'personality' => array(
				'tone' => 'close', 'emoji' => 'none', 'after_hours' => 'Ahora estamos fuera de horario.',
				'hours' => array( 'timezone' => 'America/Bogota', 'weekly' => array() ),
			),
		)
	);
	( new BSC\Chat\Application\Assistant\PublishConfig( $store, $gate ) )->handle( $scope, 1, $draft['version'], 1 );
	$session = w5_open( '198.51.100.51' );
	$call    = static fn( string $action, array $data = array() ): array => w5_ok( w5_call( 'POST', '/web/contact', array( 'session' => $session, 'action' => $action ) + $data ) );
	$offer   = $call( 'offer' );
	w5_check( true === $offer['offline'] && ! empty( $offer['consent'] ), 'la oferta muestra el consentimiento vigente cuando la tienda está cerrada' );
	$fields = array( 'phone' => '3005550100', 'preference' => 'call', 'consent_hash' => $offer['consent_hash'], 'consent_version' => $offer['consent_version'] );
	w5_check( 'consent_required' === $call( 'save', $fields )['reason'], 'no se asume consentimiento' );
	$fields['consent'] = true;
	w5_check( 'consent_stale' === $call( 'save', array( 'consent_hash' => str_repeat( '0', 64 ) ) + $fields )['reason'], 'cambio de texto exige volver a consentir' );
	$saved = $call( 'save', $fields );
	w5_check( 'saved' === $saved['status'] && ! str_contains( json_encode( $saved ), $fields['phone'] ), 'se guarda sin reflejar el número, estado ' . $saved['status'] . ' ' . $saved['reason'] );
	w5_check( 'duplicate' === $call( 'save', $fields )['status'], 'repetir no duplica el contacto' );
	$callback_thread = $db->get_var( "SELECT thread_id FROM `{$prefix}bsc_chat_web_contacts` ORDER BY id DESC LIMIT 1" );
	$params = array( 'thread_id' => $callback_thread );
	$detail = static fn( int $user ): array => w5_ok( w5_call( 'GET', '/threads/{thread_id}', array(), array(), $params, $user ) );
	$waiting = $detail( 7 );
	w5_check( 'waiting' === $waiting['state'] && ! isset( $waiting['callback'] ), 'el teléfono no se ve en espera' );
	w5_ok( w5_call( 'POST', '/threads/{thread_id}/take', array( 'version' => $waiting['version'] ), array(), $params, 5 ) );
	$visible = $detail( 5 )['callback'] ?? array();
	w5_check( str_ends_with( $visible['phone'] ?? '', $fields['phone'] ) && false === $visible['verified'] && 'call' === $visible['preference'], 'solo la responsable del hilo ve el contacto como no verificado' );
	w5_check( ! isset( $detail( 7 )['callback'] ), 'el permiso para asignar no basta para revelar el teléfono' );
	w5_check( ! str_contains( json_encode( w5_ok( w5_call( 'GET', '/threads', array(), array( 'limit' => 50 ), array(), 5 ) ) ), $fields['phone'] ), 'el número no viaja en la lista' );
	w5_check( 'saved' === $call( 'save', array( 'preference' => 'whatsapp' ) + $fields )['status'] && 'whatsapp' === $detail( 5 )['callback']['preference'], 'la misma persona puede cambiar su preferencia con autorización vigente' );
	w5_check( 'withdrawn' === $call( 'withdraw' )['status'] && 'nothing_to_withdraw' === $call( 'withdraw' )['reason'], 'la retirada elimina el contacto de la sesión' );
	w5_check( ! isset( $detail( 5 )['callback'] ), 'la próxima consulta deja de mostrar el número retirado' );

	// ---------------------------------------------------------- Canal apagado: nada registrado, nada escrito, el widget no aparece
	$fresh_session = w5_open( '198.51.100.50' );
	$GLOBALS['routes'] = array();
	putenv( 'BSC_CHAT_WEB_ENABLED=0' );
	w5_do( 'after_setup_theme' );
	w5_do( 'rest_api_init' );
	w5_check( 0 === count( array_filter( array_keys( $GLOBALS['routes'] ), static fn( string $r ): bool => str_contains( $r, '/web/' ) ) ), 'apagado: ninguna ruta web' );
	$writes = array( w5_count( 'events' ), w5_count( 'jobs' ), w5_count( 'web_sessions' ), w5_count( 'web_outbox' ), w5_count( 'web_rate' ), w5_count( 'messages' ) );
	// Una petición que llegó con las rutas ya registradas también se niega sin escribir.
	putenv( 'BSC_CHAT_WEB_ENABLED=1' );
	$GLOBALS['routes'] = array();
	w5_do( 'after_setup_theme' );
	w5_do( 'rest_api_init' );
	$live_routes = $GLOBALS['routes'];
	putenv( 'BSC_CHAT_WEB_ENABLED=0' );
	w5_do( 'after_setup_theme' );
	$GLOBALS['routes'] = $live_routes;
	$_SERVER['REMOTE_ADDR'] = '198.51.100.50';
	w5_error( w5_call( 'POST', '/web/messages', array( 'session' => $fresh_session, 'key' => w5_uuid(), 'text' => 'Hola' ) ), 403, 'forbidden' );
	w5_error( w5_call( 'POST', '/web/poll', array( 'session' => $fresh_session, 'after' => 0 ) ), 403, 'forbidden' );
	w5_error( w5_call( 'POST', '/web/sessions', array( 'page' => '/' ) ), 403, 'forbidden' );
	w5_check( $writes === array( w5_count( 'events' ), w5_count( 'jobs' ), w5_count( 'web_sessions' ), w5_count( 'web_outbox' ), w5_count( 'web_rate' ), w5_count( 'messages' ) ), 'apagado: no se escribe nada' );

	// ---------------------------------------------------------- WhatsApp e Instagram no cambian
	$GLOBALS['routes'] = array();
	w5_do( 'rest_api_init' );
	$control = w5_ok( w5_call( 'GET', '/control' ) );
	w5_check( array( 'whatsapp', 'instagram' ) === array_column( $control['channels'], 'channel' ), 'el Centro de control sigue con WhatsApp e Instagram' );
	w5_error( w5_call( 'POST', '/pause', array( 'version' => 1, 'channel' => 'sms', 'paused' => false ) ), 400, 'invalid_request' );
	try {
		Module::receive( array( new ChannelEvent( new InboundEvent( 'web', 'bsc-web', str_repeat( 'd', 32 ), 'e-x', 'm-x', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', 'Hola', true ) ) );
		w5_check( false, 'Module::receive no es la puerta del canal web' );
	} catch ( InvalidArgumentException $error ) {
		w5_check( 'unknown_account' === $error->getMessage(), 'Module::receive no es la puerta del canal web' );
	}

	// ---------------------------------------------------------- Un turno por canal llega a la misma bandeja sin mezclar identidades
	Module::override( 'clock', null );
	putenv( 'BSC_CHAT_WEB_ENABLED=1' );
	$GLOBALS['routes'] = array();
	w5_do( 'after_setup_theme' );
	w5_do( 'rest_api_init' );
	$transport = new W5Transport();
	Module::override( 'transport', $transport );
	$chat   = ( new ReflectionMethod( Module::class, 'chat' ) )->invoke( null );
	$same   = 'misma-persona';
	$said   = array( 'web' => 'Turno que entra por la web', 'whatsapp' => 'Turno que entra por WhatsApp', 'instagram' => 'Turno que entra por Instagram' );
	$known  = array_column( $db->get_results( "SELECT id FROM `{$prefix}bsc_chat_threads`" ), 'id' );
	$people = w5_count( 'identities' );
	$turns  = w5_count( 'jobs', "kind='assistant.turn'" );
	$visit  = w5_open( '203.0.113.90' );
	w5_check( 202 === w5_send( $visit, $said['web'], null, '203.0.113.90' )[0], 'turno web aceptado' );
	// El mismo identificador de remitente en los dos canales de Meta.
	$inbound = array(
		'whatsapp'  => w5_event( 'whatsapp', 'turno-' . bin2hex( random_bytes( 6 ) ), $said['whatsapp'], $same ),
		'instagram' => w5_event( 'instagram', 'turno-' . bin2hex( random_bytes( 6 ) ), $said['instagram'], $same ),
	);
	foreach ( $inbound as $event ) {
		Module::receive( array( $event ) );
	}
	w5_drain();
	$fresh = array_values( array_diff( array_column( $db->get_results( "SELECT id FROM `{$prefix}bsc_chat_threads`" ), 'id' ), $known ) );
	w5_check( 3 === count( $fresh ) && w5_count( 'identities' ) === $people + 3 && w5_count( 'jobs', "kind='assistant.turn'" ) === $turns + 3, 'tres canales: tres identidades, tres hilos y tres turnos' );
	$inbox = array_column( w5_ok( w5_call( 'GET', '/threads', array(), array( 'limit' => 50 ) ) )['items'], 'channel', 'id' );
	$mine  = array();
	foreach ( $fresh as $id ) {
		$bodies = array_map( static fn( $message ): string => $message->body, array_values( array_filter( $chat->messages( $id, 1, 0 ), static fn( $message ): bool => 'customer' === $message->author ) ) );
		$channel = (string) ( $inbox[ $id ] ?? '' );
		w5_check( isset( $said[ $channel ] ) && array( $said[ $channel ] ) === $bodies && 1 === w5_count( 'jobs', "kind='assistant.turn' AND thread_id='{$id}'" ), 'la bandeja muestra el canal correcto, con su único mensaje y su único turno: ' . $channel . ' ' . json_encode( $bodies ) );
		$mine[ $channel ] = $id;
	}
	w5_check( 3 === count( $mine ), 'los tres en la misma bandeja' );
	foreach ( $inbound as $event ) {
		Module::receive( array( $event ) );
	}
	w5_drain();
	w5_check( w5_count( 'jobs', "kind='assistant.turn'" ) === $turns + 3 && w5_count( 'messages', "author='customer' AND thread_id IN ('" . implode( "','", $mine ) . "')" ) === 3, 'repetir los eventos no añade mensaje ni turno' );
	// Cada respuesta de la asesora sale solo por el canal, la cuenta y el destinatario de su hilo.
	foreach ( w5_ok( w5_call( 'GET', '/control' ) )['channels'] as $control_row ) {
		if ( true === $control_row['paused'] ) {
			w5_ok( w5_call( 'POST', '/pause', array( 'version' => $control_row['version'], 'channel' => $control_row['channel'], 'paused' => false ) ) );
		}
	}
	foreach ( $mine as $channel => $id ) {
		$version = static fn(): int => (int) $db->get_var( "SELECT version FROM `{$prefix}bsc_chat_threads` WHERE id='{$id}'" );
		w5_ok( w5_call( 'POST', '/threads/{thread_id}/take', array( 'version' => $version() ), array(), array( 'thread_id' => $id ), 5 ) );
		w5_ok( w5_call( 'POST', '/threads/{thread_id}/messages', array( 'version' => $version(), 'text' => 'Respuesta para ' . $channel ), array(), array( 'thread_id' => $id ), 5 ), 202 );
		w5_drain();
	}
	$routed = $transport->sent;
	sort( $routed );
	w5_check( array( array( 'bsc-simulacion-ig', $same, 'Respuesta para instagram' ), array( 'bsc-simulacion-wa', $same, 'Respuesta para whatsapp' ) ) === $routed, 'cada salida de Meta va por su cuenta y con su texto: ' . json_encode( $routed ) );
	w5_check( array( 'Respuesta para web' ) === array_column( w5_ok( w5_poll( $visit, 0, '203.0.113.90' ) )['messages'], 'text' ), 'la visitante web recibe solo lo suyo' );
	echo "WEB05 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'WEB05 FALLÓ: ' . $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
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
